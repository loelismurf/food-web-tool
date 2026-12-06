// Sortiment-Sammler: Lesezeichen «Coop-Sortiment → Riko» und die Empfangsseite #/sammler in der App.
//
// Das Lesezeichen laeuft im Browser der Person auf www.coop.ch (dort, wo sie den Shop selbst offen hat). Es liest die
// Kategorieseiten des Lebensmittel-Sortiments seitenweise (200 Produkte pro Seite, 5 s Pause = Crawl-delay der
// robots.txt) und schickt die Produkte per postMessage an ein Riko-Fenster. Dieses speichert sie ueber die API
// (preise.php?aktion=import mit daten.teil=1) und ordnet am Schluss automatisch zu (aktion=sammler_abschluss).
// Kein Umgehen von Bot-Schutz: Bei 403/429 oder Captcha bricht der Sammler ab und versucht es nicht erneut.
import { app, esc, api } from './core.js';

// ======================================================================= Lesezeichen (laeuft auf coop.ch)
function sammlerQuelle(A) {
  const O = new URL(A).origin;
  if (!/(^|\.)coop\.ch$/.test(location.hostname)) { alert('Riko Menüplan: Dieses Lesezeichen funktioniert auf www.coop.ch. Bitte zuerst coop.ch öffnen.'); return; }
  if (window.__rikoSammler && document.body.contains(window.__rikoSammler)) { window.__rikoSammler.style.display = ''; return; }
  const PAUSE = 5000; // robots.txt: Crawl-delay 5
  const MAX_SEITEN = 80; // pro Kategorie (Schutz vor Endlosschleifen)
  const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
  const pause = (ms) => new Promise((r) => setTimeout(r, ms));
  const box = document.createElement('div');
  window.__rikoSammler = box;
  box.style.cssText = 'position:fixed;z-index:2147483647;right:16px;bottom:16px;width:360px;max-width:calc(100vw - 32px);max-height:85vh;overflow:auto;background:#fff;color:#1f2937;font:14px/1.45 system-ui,-apple-system,Segoe UI,sans-serif;border:1px solid #d1d5db;border-radius:12px;box-shadow:0 10px 40px rgba(0,0,0,.25);padding:14px 16px;text-align:left';
  document.body.appendChild(box);

  let w = null; let bereit = false; let stopp = false; let laeuft = false; let nr = 0;
  const warte = {};
  window.addEventListener('message', (e) => {
    if (e.origin !== O || !e.data || typeof e.data !== 'object') return;
    if (e.data.typ === 'riko-bereit') bereit = true;
    if (e.data.id && warte[e.data.id]) { warte[e.data.id](e.data); delete warte[e.data.id]; }
  });

  // Kategorien: aktuelle Seite (falls Kategorie) + Hauptkategorien des Lebensmittel-Sortiments
  const hier = /\/c\/m_\d+$/.test(location.pathname) ? { pfad: location.pathname, name: ((document.querySelector('h1') || {}).textContent || '').trim() || location.pathname } : null;
  const katAus = (doc) => {
    const m = new Map();
    doc.querySelectorAll('a[href*="/c/m_"]').forEach((a) => {
      const u = new URL(a.getAttribute('href'), location.href);
      if (!/^\/de\/lebensmittel\/[^/]+\/c\/m_\d+$/.test(u.pathname)) return;
      const t = (a.textContent || '').replace(/\s+/g, ' ').trim();
      if (!m.has(u.pathname)) m.set(u.pathname, '');
      if (t && !m.get(u.pathname) && !/^alle produkte$/i.test(t)) m.set(u.pathname, t.replace(/:$/, ''));
    });
    return [...m].map(([pfad, name]) => ({ pfad, name: name || pfad.split('/')[3] }));
  };

  function zeigeAuswahl(kat) {
    box.innerHTML = `<div style="display:flex;align-items:center;gap:8px;margin-bottom:8px"><b style="font-size:15px">Riko · Coop-Sortiment</b><span style="flex:1"></span><button data-x style="border:0;background:none;font-size:20px;cursor:pointer;color:#6b7280" title="Schliessen">×</button></div>
      <div style="color:#6b7280;font-size:12.5px;margin-bottom:8px">Liest die gewählten Kategorien Seite für Seite (200 Produkte pro Seite, 5 s Pause) und speichert Produkte und Preise in Riko. Dieses Tab offen lassen.</div>
      ${hier ? `<label style="display:flex;gap:6px;margin:4px 0;padding:6px 8px;background:#f3f4f6;border-radius:8px"><input type="radio" name="rk-art" value="hier"> <span>Nur diese Kategorie: <b>${esc(hier.name)}</b></span></label>
      <label style="display:flex;gap:6px;margin:4px 0;padding:6px 8px;background:#f3f4f6;border-radius:8px"><input type="radio" name="rk-art" value="alle" checked> <span>Ganzes Lebensmittel-Sortiment:</span></label>` : ''}
      <div data-liste style="margin:4px 0 10px ${hier ? '22px' : '0'}">${kat.map((k) => `<label style="display:flex;gap:6px;margin:2px 0"><input type="checkbox" data-pfad="${esc(k.pfad)}" data-name="${esc(k.name)}" ${/traiteur/.test(k.pfad) ? '' : 'checked'}> ${esc(k.name)}</label>`).join('') || '<i>Keine Kategorien gefunden.</i>'}</div>
      <button data-start style="background:#e2001a;color:#fff;border:0;border-radius:8px;padding:8px 14px;font-weight:600;cursor:pointer">Sammeln starten</button>`;
    box.querySelector('[data-x]').onclick = () => { box.remove(); };
    box.querySelector('[data-start]').onclick = () => {
      const art = (box.querySelector('[name="rk-art"]:checked') || {}).value || 'alle';
      const ziele = art === 'hier' ? [hier] : [...box.querySelectorAll('[data-pfad]:checked')].map((c) => ({ pfad: c.dataset.pfad, name: c.dataset.name }));
      if (!ziele.length) { alert('Bitte mindestens eine Kategorie wählen.'); return; }
      // Fenster jetzt oeffnen (Klick = Benutzeraktion, sonst blockiert der Popup-Blocker)
      w = window.open(A + '#/sammler', 'riko_sammler');
      if (!w) { alert('Riko Menüplan: Das Fenster wurde blockiert. Bitte Popups für coop.ch erlauben.'); return; }
      sammeln(ziele);
    };
  }

  function senden(daten) {
    return new Promise((ok, fehler) => {
      if (!w || w.closed) { fehler(new Error('Das Riko-Fenster wurde geschlossen.')); return; }
      const id = 'r' + (++nr) + '-' + Date.now();
      const t = setTimeout(() => { delete warte[id]; fehler(new Error('Riko antwortet nicht.')); }, 120000);
      warte[id] = (a) => { clearTimeout(t); if (a.fehler) fehler(new Error(a.fehler)); else ok(a); };
      w.postMessage(Object.assign({ id }, daten), O);
    });
  }

  async function seiteLesen(pfad, n) {
    const r = await fetch(pfad + '?page=' + n + '&pageSize=200', { credentials: 'same-origin', headers: { Accept: 'text/html' } });
    const h = await r.text();
    const hatDaten = h.includes('data-pagecontent-json');
    if (r.status === 403 || r.status === 429 || (!hatDaten && /captcha-delivery|geo\.captcha|datadome/i.test(h))) {
      const e = new Error('Coop hat die Abfrage gestoppt (Bot-Schutz). Bitte später nochmals versuchen – der Sammler versucht es bewusst nicht erneut.');
      e.gesperrt = true;
      throw e;
    }
    if (!r.ok) throw new Error('Coop antwortet mit Status ' + r.status);
    const d = new DOMParser().parseFromString(h, 'text/html');
    let el = [];
    const m = d.querySelector('meta[data-pagecontent-json]');
    if (m) {
      try {
        const j = JSON.parse(m.getAttribute('data-pagecontent-json'));
        (j.anchors || []).forEach((a) => { if (a.name === 'productTile' && a.json && Array.isArray(a.json.elements)) el = el.concat(a.json.elements); });
      } catch (e) { /* Seite ohne gueltiges JSON */ }
    }
    const produkte = el.filter((e) => e && e.id && e.title && /ProductTile/i.test(e.elementType || 'ProductTile')).map((e) => ({
      nr: String(e.id), name: e.title, marke: e.brand || '', href: e.href || '', menge: e.quantity || '', preis: e.price || null,
      grund: e.priceContext || '', kat: [].concat(e.udoCat || []).slice(1).join(' / '),
    }));
    return { produkte, weiter: !!d.querySelector('.pagination__next') };
  }

  async function sammeln(ziele) {
    laeuft = true; stopp = false;
    const z = { shop: 'coop', gestartet: new Date().toISOString(), seiten: 0, gelesen: 0, neu: 0, aktualisiert: 0, abgebrochen: false, meldung: '' };
    const gesehen = new Set();
    const log = [];
    const start = Date.now();
    const zeige = (status, fertig = false) => {
      const min = Math.round((Date.now() - start) / 60000);
      box.innerHTML = `<div style="display:flex;align-items:center;gap:8px;margin-bottom:8px"><b style="font-size:15px">Riko · Coop-Sortiment</b><span style="flex:1"></span>${fertig ? '<button data-x style="border:0;background:none;font-size:20px;cursor:pointer;color:#6b7280" title="Schliessen">×</button>' : ''}</div>
        <div style="font-size:22px;font-weight:700">${z.gelesen.toLocaleString('de-CH')} <span style="font-size:13px;font-weight:400;color:#6b7280">Produkte · ${z.neu} neu · ${z.seiten} Seiten · ${min} min</span></div>
        <div style="margin:6px 0 8px">${status}</div>
        <div style="font-size:12.5px;color:#4b5563;max-height:220px;overflow:auto">${log.map((l) => `<div>${l}</div>`).join('')}</div>
        ${fertig ? '' : '<button data-stopp style="margin-top:10px;background:#fff;border:1px solid #d1d5db;border-radius:8px;padding:6px 12px;cursor:pointer">Anhalten</button>'}`;
      const x = box.querySelector('[data-x]'); if (x) x.onclick = () => box.remove();
      const s = box.querySelector('[data-stopp]'); if (s) s.onclick = () => { stopp = true; s.disabled = true; s.textContent = 'Wird angehalten …'; };
    };
    try {
      // Auf das Riko-Fenster warten (dort evtl. zuerst anmelden)
      for (let i = 0; !bereit; i++) {
        if (w.closed) throw new Error('Das Riko-Fenster wurde geschlossen.');
        if (stopp || i > 900) throw new Error('Riko hat sich nicht gemeldet.');
        w.postMessage({ typ: 'riko-hallo' }, O);
        zeige(i < 4 ? 'Verbinde mit Riko …' : 'Warte auf Riko – bitte im Riko-Fenster anmelden.');
        await pause(1000);
      }
      let erste = true;
      for (const k of ziele) {
        let n = 1; let anzahl = 0;
        for (; n <= MAX_SEITEN && !stopp; n++) {
          if (!erste) await pause(PAUSE);
          erste = false;
          zeige(`<b>${esc(k.name)}</b> – Seite ${n} wird gelesen …`);
          const s = await seiteLesen(k.pfad, n);
          z.seiten++;
          const neue = s.produkte.filter((p) => !gesehen.has(p.nr) && p.preis);
          neue.forEach((p) => gesehen.add(p.nr));
          if (neue.length) {
            const a = await senden({ typ: 'riko-seite', url: location.origin + k.pfad + '?page=' + n, kategorie: k.name, seite: n, produkte: neue });
            z.gelesen += a.gelesen || 0; z.neu += a.neu || 0; z.aktualisiert += a.aktualisiert || 0;
            anzahl += a.gelesen || 0;
          }
          if (!s.weiter || !s.produkte.length) break;
        }
        log.unshift(`✓ ${esc(k.name)}: ${anzahl} Produkte (${Math.min(n, MAX_SEITEN)} Seite${n === 1 ? '' : 'n'})`);
        if (stopp) break;
      }
      if (stopp) { z.abgebrochen = true; z.meldung = 'angehalten'; }
    } catch (e) {
      z.abgebrochen = true; z.meldung = e.message;
      log.unshift(`<span style="color:#b91c1c">✗ ${esc(e.message)}</span>`);
    }
    laeuft = false;
    let schluss = '';
    if (w && !w.closed && bereit) {
      zeige('Ordne Produkte den Artikeln zu …');
      try { const a = await senden(Object.assign({ typ: 'riko-ende' }, z)); schluss = a.zugeordnet ? ` ${a.zugeordnet} Artikel automatisch zugeordnet.` : ''; }
      catch (e) { schluss = ' ' + esc(e.message); }
    }
    zeige(`<b>${z.abgebrochen ? 'Abgebrochen' : 'Fertig'}.</b>${schluss} Die Produkte sind in Riko unter «Preise».`, true);
  }

  window.addEventListener('beforeunload', (e) => { if (laeuft) { e.preventDefault(); e.returnValue = ''; } });
  box.innerHTML = '<b>Riko · Coop-Sortiment</b><div style="margin-top:6px">Kategorien werden geladen …</div>';
  const kat = katAus(document);
  if (kat.length >= 5) { zeigeAuswahl(kat); return; }
  fetch('/de/lebensmittel/c/supermarket', { credentials: 'same-origin' }).then((r) => r.text())
    .then((h) => zeigeAuswahl(katAus(new DOMParser().parseFromString(h, 'text/html'))))
    .catch(() => zeigeAuswahl(kat));
}

export function sammlerUrl() {
  const appUrl = location.origin + location.pathname;
  return 'javascript:' + encodeURIComponent(`(${sammlerQuelle.toString()})(${JSON.stringify(appUrl)});void 0`);
}

// ======================================================================= Empfang in der App (#/sammler)
let empfang = null; // Zustand der offenen Empfangsseite
let herkuenfte = null; // erlaubte Herkunft -> Shop-Code
let zuhoerer = false;
const leererEmpfang = () => ({ shop: null, seiten: 0, gelesen: 0, neu: 0, aktualisiert: 0, kategorien: {}, status: '', fertig: false, fehler: '' });

async function herkuenfteLaden() {
  if (herkuenfte) return herkuenfte;
  const { shops } = await api('api/preise.php?aktion=shops');
  herkuenfte = {};
  shops.filter((s) => s.sammler).forEach((s) => { try { herkuenfte[new URL(s.basis_url).origin] = s; } catch { /* ungueltig */ } });
  return herkuenfte;
}

async function nachricht(e) {
  const d = e.data;
  if (!empfang || !location.hash.startsWith('#/sammler') || !d || typeof d !== 'object' || typeof d.typ !== 'string') return;
  const shop = herkuenfte?.[e.origin];
  if (!shop) return;
  const antwort = (x) => { try { e.source.postMessage(x, e.origin); } catch { /* Fenster weg */ } };
  if (d.typ === 'riko-hallo') {
    antwort({ typ: 'riko-bereit' });
    // neuer Lauf (auch wenn das Fenster vom letzten Lauf noch offen ist)
    if (!empfang.shop || empfang.fertig) { empfang = leererEmpfang(); empfang.shop = shop; zeichnen(); }
    return;
  }
  if (!d.id) return;
  try {
    if (d.typ === 'riko-seite') {
      const produkte = Array.isArray(d.produkte) ? d.produkte.slice(0, 500) : [];
      const r = await api('api/preise.php?aktion=import', { body: { daten: { v: 2, url: String(d.url || shop.basis_url), s: produkte, teil: 1 } } });
      empfang.seiten++; empfang.gelesen += r.gelesen; empfang.neu += r.neu; empfang.aktualisiert += r.aktualisiert;
      const kat = String(d.kategorie || '–');
      empfang.kategorien[kat] = (empfang.kategorien[kat] || 0) + r.gelesen;
      empfang.status = `${kat}, Seite ${Number(d.seite) || '?'}`;
      antwort({ id: d.id, gelesen: r.gelesen, neu: r.neu, aktualisiert: r.aktualisiert });
    } else if (d.typ === 'riko-ende') {
      empfang.status = 'Ordne Produkte den Artikeln zu …';
      zeichnen();
      const r = await api('api/preise.php?aktion=sammler_abschluss', {
        body: { shop: shop.code, gestartet: d.gestartet, seiten: d.seiten, gelesen: d.gelesen, neu: d.neu, aktualisiert: d.aktualisiert, abgebrochen: !!d.abgebrochen, meldung: d.meldung || '' },
      });
      empfang.fertig = true; empfang.zugeordnet = r.zugeordnet; empfang.abgebrochen = !!d.abgebrochen; empfang.meldung = d.meldung || '';
      antwort({ id: d.id, zugeordnet: r.zugeordnet });
    }
  } catch (err) {
    empfang.fehler = err.message;
    antwort({ id: d.id, fehler: err.message });
  }
  zeichnen();
}

function zeichnen() {
  if (!empfang || !location.hash.startsWith('#/sammler')) return;
  const e = empfang;
  const kat = Object.entries(e.kategorien);
  app.innerHTML = `
    <div class="b-kopf"><div><div class="unter"><a href="#/preise">Preise</a> ›</div><h1>Sortiment-Sammler${e.shop ? ' · ' + esc(e.shop.name) : ''}</h1>
      <div class="unter">${e.shop ? 'Verbunden. Die Produkte kommen Seite für Seite aus dem Tab des Ladens.' : 'Warte auf das Lesezeichen im Tab des Ladens …'}</div></div>
      <div class="aktionen"><a class="btn${e.fertig ? ' primaer' : ''}" href="#/preise">Zur Preisübersicht</a></div></div>
    ${e.fertig ? `<div class="hinweis ${e.abgebrochen ? 'warn' : 'ok'}" style="margin-bottom:14px"><div><b>${e.abgebrochen ? 'Abgebrochen' : 'Fertig'}:</b> ${e.gelesen} Produkte gespeichert (${e.neu} neu, ${e.aktualisiert} aktualisiert)${e.zugeordnet ? ` · ${e.zugeordnet} automatisch Artikeln zugeordnet` : ''}.${e.meldung ? `<div class="unter">${esc(e.meldung)}</div>` : ''}</div></div>` : ''}
    ${e.fehler ? `<div class="hinweis fehler" style="margin-bottom:14px">${esc(e.fehler)}</div>` : ''}
    <section class="karte pad">
      <div class="shop-zahlen"><div><b>${e.gelesen}</b><span>Produkte</span></div><div><b>${e.neu}</b><span>neu</span></div><div><b>${e.seiten}</b><span>Seiten</span></div></div>
      ${!e.fertig && e.status ? `<p class="unter"><span class="spinner"></span> ${esc(e.status)}</p>` : ''}
      ${kat.length ? `<table class="mengen-tabelle" style="margin-top:10px"><thead><tr><th>Kategorie</th><th class="r">Produkte</th></tr></thead><tbody>${kat.map(([k, n]) => `<tr><td>${esc(k)}</td><td class="r">${n}</td></tr>`).join('')}</tbody></table>` : ''}
      ${!e.shop ? '<p class="unter">Dieses Fenster öffnet sich, wenn auf coop.ch im Lesezeichen «Coop-Sortiment → Riko» auf «Sammeln starten» geklickt wird. Bitte offen lassen, bis der Sammler fertig ist.</p>' : ''}
    </section>`;
}

/** Route #/sammler */
export async function zeigeSammler() {
  app.className = '';
  await herkuenfteLaden();
  empfang = leererEmpfang();
  if (!zuhoerer) { window.addEventListener('message', nachricht); zuhoerer = true; }
  zeichnen();
}
