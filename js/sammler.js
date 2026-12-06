// Sortiment-Sammler: Lesezeichen «Coop-Sortiment → Riko» und die Empfangsseite #/sammler in der App.
//
// Das Lesezeichen laeuft im Browser der Person auf www.coop.ch (dort, wo sie den Shop selbst offen hat). Es liest die
// Kategorieseiten des Lebensmittel-Sortiments seitenweise (pageSize=4000; Coop liefert hoechstens ~500 Produkte pro
// Seite, der Rest kommt ueber page=2 ff.; 5 s Pause = Crawl-delay der robots.txt) und sammelt die Produkte im Tab.
// Das Sammeln haengt nicht von Riko ab:
//  - Ist ein Riko-Fenster verbunden (postMessage), werden die Seiten laufend uebertragen und dort ueber die API
//    gespeichert (preise.php?aktion=import mit daten.teil=1); am Schluss aktion=sammler_abschluss (Log, Zuordnung).
//  - Sonst (Popup blockiert, nicht angemeldet, Fenster zu) bleibt alles im Tab und laesst sich am Schluss als Datei
//    (format riko-sortiment) speichern; die Empfangsseite #/sammler importiert sie.
// Kein Umgehen von Bot-Schutz: Bei 403/429 oder Captcha haelt der Sammler an und zeigt die Pruefung im Tab. Die Person
// loest sie selbst; erst auf ihren Klick «Weiter sammeln» wird dieselbe Seite nochmals gelesen (kein automatischer Retry).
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
  const knopf = (attr, text, haupt) => `<button ${attr} style="margin:8px 6px 0 0;${haupt ? 'background:#e2001a;color:#fff;border:0' : 'background:#fff;color:#1f2937;border:1px solid #d1d5db'};border-radius:8px;padding:7px 12px;font:600 13px system-ui,sans-serif;cursor:pointer">${text}</button>`;
  const box = document.createElement('div');
  window.__rikoSammler = box;
  box.style.cssText = 'position:fixed;z-index:2147483647;right:16px;bottom:16px;width:370px;max-width:calc(100vw - 32px);max-height:85vh;overflow:auto;background:#fff;color:#1f2937;font:14px/1.45 system-ui,-apple-system,Segoe UI,sans-serif;border:1px solid #d1d5db;border-radius:12px;box-shadow:0 10px 40px rgba(0,0,0,.25);padding:14px 16px;text-align:left';
  document.body.appendChild(box);

  // ---- Verbindung zu Riko (optional: das Sammeln laeuft auch ohne)
  let w = null; let bereit = false; let nr = 0; let sendet = false;
  const warte = {};
  const offen = []; // gelesene Seiten, die Riko noch nicht bestaetigt hat
  const z = { shop: 'coop', gestartet: new Date().toISOString(), seiten: 0, gesammelt: 0, gelesen: 0, neu: 0, aktualisiert: 0, abgebrochen: false, meldung: '' };
  const alle = [];
  window.addEventListener('message', (e) => {
    if (e.origin !== O || !e.data || typeof e.data !== 'object') return;
    if (e.data.typ === 'riko-bereit') { bereit = true; liefern(); }
    if (e.data.id && warte[e.data.id]) { warte[e.data.id](e.data); delete warte[e.data.id]; }
  });
  const offenesFenster = () => w && !w.closed;
  function fensterOeffnen() { // nur aus einem Klick heraus aufrufen (Popup-Blocker)
    try { w = window.open(A + '#/sammler', 'riko_sammler'); } catch (e) { w = null; }
    bereit = false;
    return !!w;
  }
  (function ping() { // im Hintergrund verbinden, solange ein Fenster offen ist
    if (offenesFenster() && !bereit) { try { w.postMessage({ typ: 'riko-hallo' }, O); } catch (e) { /* laedt noch */ } }
    setTimeout(ping, 1000);
  })();
  function senden(daten, ms) {
    return new Promise((ok, fehler) => {
      if (!offenesFenster() || !bereit) { fehler(new Error('nicht verbunden')); return; }
      const id = 'r' + (++nr) + '-' + Date.now();
      const t = setTimeout(() => { delete warte[id]; fehler(new Error('Riko antwortet nicht.')); }, ms || 60000);
      warte[id] = (a) => { clearTimeout(t); if (a.fehler) fehler(new Error(a.fehler)); else ok(a); };
      w.postMessage(Object.assign({ id }, daten), O);
    });
  }
  async function liefern() { // offene Seiten der Reihe nach an Riko; Fehler = spaeter nochmals
    if (sendet) return;
    sendet = true;
    try {
      while (offen.length && bereit && offenesFenster()) {
        const a = await senden(offen[0]);
        offen.shift();
        z.gelesen += a.gelesen || 0; z.neu += a.neu || 0; z.aktualisiert += a.aktualisiert || 0;
        if (zeigeAktuell) zeigeAktuell();
      }
    } catch (e) { bereit = false; } finally { sendet = false; }
  }
  const rikoText = () => (offenesFenster() && bereit ? `<span style="color:#15803d">● Riko verbunden</span> – ${z.gelesen.toLocaleString('de-CH')} gespeichert, ${z.neu} neu${offen.length ? `, ${offen.length} Seite(n) unterwegs` : ''}`
    : offenesFenster() ? '<span style="color:#b45309">● Warte auf Riko</span> – im Riko-Fenster ggf. anmelden. Gesammelt wird trotzdem.'
      : '<span style="color:#6b7280">● Ohne Riko-Fenster</span> – gesammelt wird trotzdem; am Schluss als Datei speichern.');

  // ---- Kategorien: aktuelle Seite (falls Kategorie) + Hauptkategorien des Lebensmittel-Sortiments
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
  const kopf = (zu) => `<div style="display:flex;align-items:center;gap:8px;margin-bottom:8px"><b style="font-size:15px">Riko · Coop-Sortiment</b><span style="flex:1"></span>${zu ? '<button data-x style="border:0;background:none;font-size:20px;cursor:pointer;color:#6b7280" title="Schliessen">×</button>' : ''}</div>`;

  function zeigeAuswahl(kat) {
    box.innerHTML = `${kopf(true)}
      <div style="color:#6b7280;font-size:12.5px;margin-bottom:8px">Liest die gewählten Kategorien in diesem Tab, bis 500 Produkte pro Abruf, 5 s Pause (das ganze Sortiment dauert wenige Minuten). Ein Riko-Fenster speichert laufend mit; geht es nicht auf, speicherst du am Schluss eine Datei und importierst sie in Riko.</div>
      ${hier ? `<label style="display:flex;gap:6px;margin:4px 0;padding:6px 8px;background:#f3f4f6;border-radius:8px"><input type="radio" name="rk-art" value="hier"> <span>Nur diese Kategorie: <b>${esc(hier.name)}</b></span></label>
      <label style="display:flex;gap:6px;margin:4px 0;padding:6px 8px;background:#f3f4f6;border-radius:8px"><input type="radio" name="rk-art" value="alle" checked> <span>Ganzes Lebensmittel-Sortiment:</span></label>` : ''}
      <div style="margin:4px 0 6px ${hier ? '22px' : '0'}">${kat.map((k) => `<label style="display:flex;gap:6px;margin:2px 0"><input type="checkbox" data-pfad="${esc(k.pfad)}" data-name="${esc(k.name)}" ${/traiteur/.test(k.pfad) ? '' : 'checked'}> ${esc(k.name)}</label>`).join('') || '<i>Keine Kategorien gefunden.</i>'}</div>
      ${knopf('data-start', 'Sammeln starten', true)}`;
    box.querySelector('[data-x]').onclick = () => box.remove();
    box.querySelector('[data-start]').onclick = () => {
      const art = (box.querySelector('[name="rk-art"]:checked') || {}).value || 'alle';
      const ziele = art === 'hier' ? [hier] : [...box.querySelectorAll('[data-pfad]:checked')].map((c) => ({ pfad: c.dataset.pfad, name: c.dataset.name }));
      if (!ziele.length) { alert('Bitte mindestens eine Kategorie wählen.'); return; }
      fensterOeffnen(); // darf scheitern
      sammeln(ziele);
    };
  }

  async function seiteLesen(pfad, n) {
    const r = await fetch(pfad + '?page=' + n + '&pageSize=4000', { credentials: 'same-origin', headers: { Accept: 'text/html' } });
    const h = await r.text();
    const hatDaten = h.includes('data-pagecontent-json');
    if (r.status === 403 || r.status === 429 || (!hatDaten && /captcha-delivery|geo\.captcha|datadome/i.test(h))) {
      const f = new Error('Coop zeigt eine Sicherheitsprüfung (Bot-Schutz). Bisher Gesammeltes bleibt erhalten.');
      f.sperre = true;
      throw f;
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

  function dateiSpeichern() {
    const daten = { format: 'riko-sortiment', v: 1, shop: 'coop', quelle: location.origin, gestartet: z.gestartet, gespeichert: new Date().toISOString(), seiten: z.seiten, produkte: alle };
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([JSON.stringify(daten)], { type: 'application/json' }));
    a.download = 'coop-sortiment-' + new Date().toISOString().slice(0, 10) + '.json';
    document.body.appendChild(a);
    a.click();
    setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 5000);
  }

  let zeigeAktuell = null;
  let pruefung = null; // { url, ok, gezeigt } solange eine Sicherheitspruefung auf die Person wartet

  // Pruefung im Tab zeigen; die Person loest sie selbst. -> true = weiter sammeln, false = beenden
  function pruefungZeigen(url) {
    return new Promise((ok) => { pruefung = { url, ok, gezeigt: false }; zeigeAktuell(); });
  }

  function pruefungZeichnen() {
    box.style.width = '480px';
    box.innerHTML = `${kopf(false)}
      <div style="font-size:15px;font-weight:700;color:#b45309">Coop möchte prüfen, ob du ein Mensch bist</div>
      <div style="margin:6px 0;font-size:13px">Löse die Prüfung unten selbst (oder öffne die Seite in einem neuen Tab und löse sie dort). Danach auf <b>«Weiter sammeln»</b> klicken – es geht an derselben Stelle weiter. Gesammelt: ${z.gesammelt.toLocaleString('de-CH')} Produkte.</div>
      <iframe src="${esc(pruefung.url)}" style="width:100%;height:420px;border:1px solid #d1d5db;border-radius:8px;background:#fff"></iframe>
      <div style="font-size:12.5px;margin-top:4px"><a href="${esc(pruefung.url)}" target="_blank" rel="noopener">Seite in neuem Tab öffnen ↗</a></div>
      ${knopf('data-weiter', 'Weiter sammeln', true)}${knopf('data-ende', 'Beenden')}`;
    const fertig = (weiter) => { const p = pruefung; pruefung = null; box.style.width = '370px'; p.ok(weiter); };
    box.querySelector('[data-weiter]').onclick = () => fertig(true);
    box.querySelector('[data-ende]').onclick = () => fertig(false);
  }

  async function sammeln(ziele) {
    let stopp = false; let status = ''; const log = []; const start = Date.now();
    const gesehen = new Set();
    let laeuft = true;
    window.addEventListener('beforeunload', (e) => { if (laeuft) { e.preventDefault(); e.returnValue = ''; } });
    zeigeAktuell = () => {
      if (!laeuft) return;
      if (pruefung) { if (!pruefung.gezeigt) { pruefung.gezeigt = true; pruefungZeichnen(); } return; }
      const min = Math.round((Date.now() - start) / 60000);
      box.innerHTML = `${kopf(false)}
        <div style="font-size:22px;font-weight:700">${z.gesammelt.toLocaleString('de-CH')} <span style="font-size:13px;font-weight:400;color:#6b7280">Produkte gesammelt · ${z.seiten} Seiten · ${min} min</span></div>
        <div style="margin:6px 0">${status}</div>
        <div style="font-size:12.5px;margin-bottom:6px">${rikoText()}</div>
        <div style="font-size:12.5px;color:#4b5563;max-height:200px;overflow:auto">${log.map((l) => `<div>${l}</div>`).join('')}</div>
        ${knopf('data-stopp', 'Anhalten')}`;
      box.querySelector('[data-stopp]').onclick = (ev) => { stopp = true; ev.target.disabled = true; ev.target.textContent = 'Wird angehalten …'; };
    };
    const takt = setInterval(() => zeigeAktuell && zeigeAktuell(), 2000);
    try {
      let erste = true;
      for (const k of ziele) {
        let n = 1; let anzahl = 0;
        for (; n <= MAX_SEITEN && !stopp; n++) {
          if (!erste) await pause(PAUSE);
          erste = false;
          if (stopp) break;
          status = `<b>${esc(k.name)}</b> – Seite ${n} wird gelesen …`;
          zeigeAktuell();
          let s;
          for (;;) {
            try { s = await seiteLesen(k.pfad, n); break; } catch (e) {
              // Sicherheitspruefung: anhalten, Person loest sie selbst; nur auf ihren Klick dieselbe Seite nochmals
              if (!e.sperre || !(await pruefungZeigen(location.origin + k.pfad + '?page=' + n + '&pageSize=4000'))) throw e;
              status = `<b>${esc(k.name)}</b> – Seite ${n} wird nach der Prüfung nochmals gelesen …`;
              zeigeAktuell();
            }
          }
          z.seiten++;
          const neue = s.produkte.filter((p) => !gesehen.has(p.nr) && p.preis);
          neue.forEach((p) => { gesehen.add(p.nr); alle.push(p); });
          z.gesammelt = alle.length;
          anzahl += neue.length;
          // in Portionen an Riko (der Import nimmt hoechstens 1000 Produkte pro Anfrage)
          for (let i = 0; i < neue.length; i += 250) {
            offen.push({ typ: 'riko-seite', url: location.origin + k.pfad + '?page=' + n, kategorie: k.name, seite: n, produkte: neue.slice(i, i + 250) });
          }
          if (neue.length) liefern();
          if (!s.weiter || !s.produkte.length) break;
        }
        log.unshift(`✓ ${esc(k.name)}: ${anzahl} Produkte`);
        if (stopp) break;
      }
      if (stopp) { z.abgebrochen = true; z.meldung = 'angehalten'; }
    } catch (e) {
      z.abgebrochen = true; z.meldung = e.message;
      log.unshift(`<span style="color:#b91c1c">✗ ${esc(e.message)}</span>`);
    }
    clearInterval(takt);
    // Rest an Riko (bis 20 s warten, falls die Verbindung gerade steht oder aufgebaut wird)
    status = 'Übertrage den Rest an Riko …';
    for (let i = 0; i < 20 && offen.length && offenesFenster(); i++) { await liefern(); if (offen.length) await pause(1000); }
    laeuft = false;
    abschluss(log);
  }

  async function abschluss(log) {
    let zugeordnet = '';
    if (!offen.length && offenesFenster() && bereit && z.gelesen) {
      try { const a = await senden(Object.assign({ typ: 'riko-ende' }, z), 300000); if (a.zugeordnet) zugeordnet = ` ${a.zugeordnet} Artikel automatisch zugeordnet.`; } catch (e) { /* Riko meldet es selbst */ }
    }
    const alleInRiko = !offen.length && z.gelesen > 0;
    box.innerHTML = `${kopf(true)}
      <div style="font-size:22px;font-weight:700">${z.gesammelt.toLocaleString('de-CH')} <span style="font-size:13px;font-weight:400;color:#6b7280">Produkte gesammelt · ${z.seiten} Seiten</span></div>
      <div style="margin:6px 0"><b>${z.abgebrochen ? 'Abgebrochen' : 'Fertig'}.</b> ${alleInRiko ? `Alles in Riko gespeichert (${z.neu} neu).${zugeordnet}` : z.gesammelt ? `<span style="color:#b45309">${offen.length ? offen.reduce((s, x) => s + x.produkte.length, 0) + ' Produkte sind' : 'Die Produkte sind'} noch nicht in Riko.</span> Speichere die Datei und importiere sie in Riko unter «Preise › Coop › Datei importieren» – oder verbinde Riko erneut.` : ''}</div>
      <div style="font-size:12.5px;color:#4b5563;max-height:160px;overflow:auto">${log.map((l) => `<div>${l}</div>`).join('')}</div>
      ${z.gesammelt ? knopf('data-datei', '⬇ Als Datei speichern', !alleInRiko) : ''}
      ${offen.length ? knopf('data-riko', 'Riko öffnen und übertragen', false) : ''}`;
    box.querySelector('[data-x]').onclick = () => box.remove();
    const d = box.querySelector('[data-datei]'); if (d) d.onclick = dateiSpeichern;
    const r = box.querySelector('[data-riko]');
    if (r) {
      r.onclick = async () => {
        if (!offenesFenster()) fensterOeffnen();
        r.disabled = true; r.textContent = 'Verbinde …';
        for (let i = 0; i < 60 && offen.length; i++) { await liefern(); if (offen.length) await pause(1000); }
        abschluss(log);
      };
    }
  }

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
      <div class="unter">${e.datei ? 'Import aus einer Datei des Lesezeichens.' : e.shop ? 'Verbunden. Die Produkte kommen Seite für Seite aus dem Tab des Ladens.' : 'Warte auf das Lesezeichen im Tab des Ladens …'}</div></div>
      <div class="aktionen"><a class="btn${e.fertig ? ' primaer' : ''}" href="#/preise">Zur Preisübersicht</a></div></div>
    ${e.fertig ? `<div class="hinweis ${e.abgebrochen ? 'warn' : 'ok'}" style="margin-bottom:14px"><div><b>${e.abgebrochen ? 'Abgebrochen' : 'Fertig'}:</b> ${e.gelesen} Produkte gespeichert (${e.neu} neu, ${e.aktualisiert} aktualisiert)${e.zugeordnet ? ` · ${e.zugeordnet} automatisch Artikeln zugeordnet` : ''}.${e.meldung ? `<div class="unter">${esc(e.meldung)}</div>` : ''}</div></div>` : ''}
    ${e.fehler ? `<div class="hinweis fehler" style="margin-bottom:14px">${esc(e.fehler)}</div>` : ''}
    <section class="karte pad">
      <div class="shop-zahlen"><div><b>${e.gelesen}</b><span>Produkte</span></div><div><b>${e.neu}</b><span>neu</span></div><div><b>${e.seiten}</b><span>Seiten</span></div></div>
      ${!e.fertig && e.status ? `<p class="unter"><span class="spinner"></span> ${esc(e.status)}</p>` : ''}
      ${kat.length ? `<table class="mengen-tabelle" style="margin-top:10px"><thead><tr><th>Kategorie</th><th class="r">Produkte</th></tr></thead><tbody>${kat.map(([k, n]) => `<tr><td>${esc(k)}</td><td class="r">${n}</td></tr>`).join('')}</tbody></table>` : ''}
      ${!e.shop ? '<p class="unter">Dieses Fenster öffnet sich, wenn auf coop.ch im Lesezeichen «Coop-Sortiment → Riko» auf «Sammeln starten» geklickt wird. Bitte offen lassen, bis der Sammler fertig ist.</p>' : ''}
    </section>
    ${!e.shop || e.fertig ? `<section class="karte pad" style="margin-top:14px">
      <h2 style="margin-top:0">Datei importieren</h2>
      <p class="unter">Hat sich dieses Fenster nicht verbunden (Popup blockiert, nicht angemeldet), speichert das Lesezeichen am Schluss eine Datei <code>coop-sortiment-….json</code>. Diese hier auswählen.</p>
      <input type="file" id="sm-datei" accept=".json,application/json">
    </section>` : ''}`;
  const f = document.getElementById('sm-datei');
  if (f) f.onchange = () => { if (f.files[0]) dateiImport(f.files[0]); };
}

/** Datei des Lesezeichens (format riko-sortiment) in Portionen speichern */
async function dateiImport(datei) {
  let d;
  try { d = JSON.parse(await datei.text()); } catch { empfang.fehler = 'Die Datei ist kein gültiges JSON.'; zeichnen(); return; }
  const shop = Object.values(herkuenfte || {}).find((s) => s.code === d?.shop);
  if (d?.format !== 'riko-sortiment' || !Array.isArray(d.produkte) || !shop) { empfang.fehler = 'Das ist keine Datei des Lesezeichens «Coop-Sortiment → Riko».'; zeichnen(); return; }
  empfang = leererEmpfang();
  empfang.shop = shop;
  empfang.datei = true;
  const name = 'Datei ' + datei.name;
  const GROESSE = 200;
  try {
    for (let i = 0; i < d.produkte.length; i += GROESSE) {
      empfang.status = `Importiere ${Math.min(i + GROESSE, d.produkte.length)} von ${d.produkte.length} …`;
      zeichnen();
      const r = await api('api/preise.php?aktion=import', { body: { daten: { v: 2, url: new URL(shop.basis_url).origin + '/de/lebensmittel/c/supermarket', s: d.produkte.slice(i, i + GROESSE), teil: 1 } } });
      empfang.seiten++; empfang.gelesen += r.gelesen; empfang.neu += r.neu; empfang.aktualisiert += r.aktualisiert;
      empfang.kategorien[name] = (empfang.kategorien[name] || 0) + r.gelesen;
    }
    empfang.status = 'Ordne Produkte den Artikeln zu …';
    zeichnen();
    const r = await api('api/preise.php?aktion=sammler_abschluss', {
      body: { shop: shop.code, gestartet: d.gestartet, seiten: Number(d.seiten) || 0, gelesen: empfang.gelesen, neu: empfang.neu, aktualisiert: empfang.aktualisiert, meldung: 'aus Datei' },
    });
    empfang.fertig = true; empfang.zugeordnet = r.zugeordnet; empfang.meldung = `Aus der Datei ${datei.name}.`;
  } catch (err) {
    empfang.fehler = err.message;
  }
  zeichnen();
}

/** Route #/sammler */
export async function zeigeSammler() {
  app.className = '';
  await herkuenfteLaden();
  empfang = leererEmpfang();
  if (!zuhoerer) { window.addEventListener('message', nachricht); zuhoerer = true; }
  zeichnen();
}
