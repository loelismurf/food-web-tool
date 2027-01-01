// Admin-Bereich des ganzen Tools (nur Systemadmins): Crawler, Organisationen, Benutzer
import { S, app, $, $$, esc, api, modal, toast, bestaetigen, spinnerBtn, zeit } from './core.js';
import { statusPill, alter, lesezeichenKnopf, lesezeichenVerdrahten } from './preise.js';
import { sammlerUrl } from './sammler.js';

const TABS = [['crawler', 'Crawler'], ['orgs', 'Organisationen'], ['benutzer', 'Benutzer']];
const MODUS_TEXT = { server: 'Server-Sync', browser: 'Browser-Sync', '': 'von Hand' };
const SYNC_TEXT = { laeuft: 'läuft', pausiert: 'pausiert', fertig: 'fertig', abgebrochen: 'abgebrochen', gesperrt: 'gesperrt', fehler: 'Fehler' };

export async function zeigeAdmin(tab = 'crawler') {
  if (!TABS.some(([t]) => t === tab)) tab = 'crawler';
  app.className = '';
  app.innerHTML = `
    <div class="b-kopf"><div><h1>Admin</h1><div class="unter">Einstellungen für das ganze Tool. Organisationen verwalten ihre Mitglieder selbst unter «Organisation».</div></div></div>
    <nav class="tabs">${TABS.map(([t, n]) => `<a href="#/admin/${t}" class="${t === tab ? 'aktiv' : ''}">${n}</a>`).join('')}</nav>
    <div id="admin-inhalt"><div class="lade"><span class="spinner"></span></div></div>`;
  const ziel = $('#admin-inhalt');
  if (tab === 'crawler') await zeigeCrawler(ziel);
  else if (tab === 'orgs') await zeigeOrgs(ziel);
  else await zeigeBenutzer(ziel);
}

const aufSeite = () => location.hash.startsWith('#/admin/crawler') || location.hash === '#/admin' || location.hash === '#/admin/';

// ======================================================================= Crawler
let SCHRITT_LAEUFT = new Set(); // Laeden, fuer die dieser Tab gerade Sync-Schritte ausfuehrt

async function zeigeCrawler(ziel) {
  const d = await api('api/crawler.php?aktion=uebersicht');
  const c = d.cron;
  ziel.innerHTML = `
    <div class="hinweis info" style="margin-bottom:14px"><div>
      <b>Zeitplan:</b> ${c.letzter ? `letzter Cronlauf ${esc(zeit(c.letzter))}${c.letzter_text ? ` (${esc(c.letzter_text)})` : ''}` : 'cron.php ist noch nie gelaufen'}${c.letzter_sync ? ` · letzter Sync-Schritt ${esc(zeit(c.letzter_sync))}` : ''}.
      <div class="unter">Der tägliche Cronjob (<code>php cron.php</code>${c.token ? ' oder <code>cron.php?token=…</code>' : ''}) aktualisiert die Preise und arbeitet an laufenden Syncs weiter. Ein Server-Sync läuft ausserdem, solange diese Seite offen ist.
      Standard: ${d.standard.pause} s Pause zwischen Abrufen, ${d.standard.max_pro_lauf} Produktseiten pro Lauf, höchstens ${d.standard.max_seiten} Seiten pro Sync.</div>
    </div></div>
    <div id="crawler-liste">${d.shops.map((s) => `<section class="karte pad crawler-karte" data-shop="${esc(s.code)}" style="--f:${esc(s.farbe)}"></section>`).join('')}</div>`;
  for (const s of d.shops) shopKarteRendern(s);
  // Laufende Server-Syncs in diesem Tab weitertreiben
  for (const s of d.shops) if (s.sync?.status === 'laeuft' && s.sync.modus === 'server') syncTreiben(s.code);
}

function shopKarteRendern(s) {
  const el = $(`.crawler-karte[data-shop="${s.code}"]`);
  if (!el) return;
  const e = s.einstellung;
  const z = s.zahlen || {};
  const sy = s.sync;
  const laufend = sy && ['laeuft', 'pausiert'].includes(sy.status);
  const zz = s.zaehler;
  const anteil = zz && zz.total ? Math.round((100 * (zz.total - zz.offen)) / zz.total) : 0;
  const treibt = SCHRITT_LAEUFT.has(s.code);
  // Der Laden sperrt den Server (Sync oder taeglicher Lauf): den Weg ueber den eigenen Browser anbieten
  const gesperrt = !laufend && (sy?.status === 'gesperrt' || s.lauf?.status === 'gesperrt') && (s.browser_sync || s.sammler);
  const browserKnopf = !laufend && s.browser_sync && s.sync_modus === 'server';
  // Browser-Sync: der Server tut nichts; er wartet, bis das Lesezeichen im Browser Seiten liefert
  const browserAktiv = sy && sy.schritt_at && Date.now() - new Date(sy.schritt_at.replace(' ', 'T') + 'Z') < 3 * 60000;
  const syncText = (st) => (sy && sy.modus === 'browser' && st === 'laeuft' ? (browserAktiv ? 'läuft im Browser' : 'wartet auf das Lesezeichen') : SYNC_TEXT[st] || st);

  el.innerHTML = `
    <div class="zeile-flex">
      <h2 style="margin:0">${esc(s.name)}</h2>
      <span class="pill">${esc(MODUS_TEXT[laufend ? sy.modus : s.sync_modus] ?? s.sync_modus)}</span>
      ${s.basis_url ? `<a class="unter" href="${esc(s.basis_url)}" target="_blank" rel="noopener">${esc(s.basis_url.replace('https://', ''))} ↗</a>` : ''}
      <span class="spacer"></span>
      ${s.automatisch ? `<label class="check" title="Täglich die Listen und zugeordnete Produkte abfragen (Cron)"><input type="checkbox" data-c="aktiv" ${e.aktiv ? 'checked' : ''}> Tägliche Preise</label>` : ''}
    </div>
    <div class="shop-zahlen vier">
      <div><b>${Number(z.produkte || 0).toLocaleString('de-CH')}</b><span>Produkte</span></div>
      <div><b>${Number(z.mit_preis || 0).toLocaleString('de-CH')}</b><span>mit Preis</span></div>
      ${s.automatisch ? `<div><b>${Number(z.aktuell || 0).toLocaleString('de-CH')}</b><span>Preis ≤ 2 Tage</span></div>
      <div><b>${s.listen}</b><span>Kategorien täglich</span></div>` : ''}
    </div>
    ${!s.automatisch ? '<p class="unter">Kein Crawler: Preise für Bäckerei, Metzgerei, Grosshandel … erfasst man unter «Preise» von Hand.</p>' : ''}
    ${s.sync_hinweis ? `<p class="unter">${esc(s.sync_hinweis)}</p>` : ''}
    ${s.sync_modus ? `<div class="sync-box">
      <div class="zeile-flex">
        <b>Full Sync</b>
        ${sy ? `${sy.modus === 'browser' && sy.status === 'laeuft' && !browserAktiv ? '<span class="pill warn">wartet</span>' : statusPill(sy.status === 'fertig' ? 'ok' : sy.status)} <span class="unter">${esc(syncText(sy.status))} · gestartet ${esc(zeit(sy.gestartet_at))}${sy.gestartet_von ? ' von ' + esc(sy.gestartet_von) : ''}</span>` : '<span class="unter">noch nie gelaufen</span>'}
        <span class="spacer"></span>
        ${laufend ? `
          ${sy.status === 'laeuft' ? '<button class="btn klein" data-c="pausieren">Pausieren</button>' : '<button class="btn klein primaer" data-c="fortsetzen">Fortsetzen</button>'}
          <button class="btn klein gefahr" data-c="abbrechen">Abbrechen</button>`
        : `${browserKnopf && !gesperrt ? '<button class="btn klein" data-c="starten_browser" title="Mit dem Lesezeichen im eigenen Browser, falls der Laden den Server sperrt">Im Browser lesen</button>' : ''}
          <button class="btn klein ${gesperrt ? '' : 'primaer'}" data-c="starten">${gesperrt ? 'Server nochmals versuchen' : 'Full Sync starten'}</button>`}
      </div>
      ${gesperrt ? gesperrtHinweis(s) : ''}
      ${sy ? `
        ${zz && zz.total ? `<div class="balken"><span style="width:${anteil}%"></span></div>` : ''}
        <div class="unter" style="margin-top:6px">${zz ? `${zz.total - zz.offen} von ${zz.total} Seiten` : ''} · ${sy.produkte_neu.toLocaleString('de-CH')} neue Produkte · ${sy.produkte_preis.toLocaleString('de-CH')} Preise${sy.seiten_fehler ? ` · ${sy.seiten_fehler} Fehler` : ''}${sy.schritt_at ? ` · zuletzt ${esc(zeit(sy.schritt_at))}` : ''}</div>
        ${sy.meldung ? `<div class="unter">${esc(sy.meldung)}</div>` : ''}
        ${laufend && sy.modus === 'server' ? `<div class="unter" style="margin-top:4px">${treibt ? '<span class="spinner"></span> Läuft in diesem Tab …' : sy.status === 'laeuft' ? 'Wartet auf den nächsten Cronlauf oder diese Seite.' : ''}</div>` : ''}
        ${laufend && sy.modus === 'browser' ? browserWarteschlange(s) : ''}
        ${s.fehler.length ? `<details class="shop-listen"><summary>Letzte Fehler (${s.fehler.length})</summary>${s.fehler.map((f) => `<div class="liste-zeile">${statusPill(f.status)} <a href="${esc(f.url)}" target="_blank" rel="noopener">${esc(f.url)}</a><div class="unter klein-text">${esc(f.meldung || '')}</div></div>`).join('')}</details>` : ''}
      ` : ''}
    </div>` : ''}
    <div class="zeile-flex" style="margin-top:12px">
      ${s.sync_modus === 'server' ? '<button class="btn klein" data-c="preise">Preise jetzt aktualisieren</button>' : ''}
      ${s.automatisch ? `<button class="btn klein" data-c="listen">Kategorien (${s.listen})</button>` : ''}
      ${sy ? '<button class="btn klein" data-c="urls">Warteschlange</button>' : ''}
      ${s.automatisch ? '<button class="btn klein" data-c="laeufe">Protokoll</button>' : ''}
      ${s.automatisch ? '<button class="btn klein" data-c="einstellungen">Einstellungen</button>' : ''}
      ${s.zugang_felder.length ? `<button class="btn klein" data-c="zugang">Zugangsdaten ${e.zugang_gesetzt ? (e.zugang_status === 'fehler' ? '⚠' : '✓') : ''}</button>` : ''}
      <span class="spacer"></span>
      <span class="unter">${s.lauf && s.sync_modus === 'server' ? `Letzter Preislauf ${esc(alter(s.lauf.gestartet_at))} ${statusPill(s.lauf.status)}` : ''}${s.browser_import ? `${s.lauf && s.sync_modus === 'server' ? ' · ' : ''}Letzter Lesezeichen-Import ${esc(alter(s.browser_import))}` : ''}</span>
    </div>`;
  lesezeichenVerdrahten(el);
  $$('[data-sammler-lz]', el).forEach((a) => {
    a.href = sammlerUrl();
    a.onclick = (ev) => { ev.preventDefault(); toast('Das Lesezeichen in die Lesezeichenleiste ziehen und dann auf coop.ch anklicken.', '', 6000); };
  });
  $$('[data-c]', el).forEach((b) => { b.onclick = (ev) => crawlerAktion(s, b.dataset.c, ev); });
  $$('[data-oeffnen]', el).forEach((b) => { b.onclick = () => window.open(b.dataset.oeffnen, 'riko_shop'); });
  $$('[data-skip]', el).forEach((b) => {
    b.onclick = async () => {
      await api('api/crawler.php?aktion=url_ueberspringen', { body: { id: Number(b.dataset.skip) } });
      shopKarteRendern(await api(`api/crawler.php?aktion=status&shop=${s.code}`));
    };
  });
}

function sammlerKnopf(s) {
  return `<div class="zeile-flex" style="margin-top:6px"><a class="btn lesezeichen" data-sammler-lz href="#" title="In die Lesezeichenleiste ziehen">🛒 ${esc(s.name)}-Sortiment → Riko</a><span class="unter">← in die Lesezeichenleiste ziehen</span></div>`;
}

/** Server gesperrt: Lesezeichen und Browser-Sync (Migros) bzw. Sammler (Coop) */
function gesperrtHinweis(s) {
  return `<div class="hinweis info" style="margin:10px 0 0"><div><b>${esc(s.name)} sperrt den Server von Riko, nicht deinen Browser.</b> Darum kannst du die Seiten selbst öffnen. Lies das Sortiment mit dem Lesezeichen in deinem Browser ein:
    ${s.browser_sync ? `<ol style="margin:6px 0;padding-left:20px">
        <li>Lesezeichen in die Lesezeichenleiste ziehen: ${lesezeichenKnopf()}</li>
        <li><button class="btn klein primaer" data-c="starten_browser">Im Browser lesen</button> legt die Liste der Seiten an und zeigt die nächsten Schritte.</li>
      </ol>` : ''}
    ${s.sammler ? `${sammlerKnopf(s)}<div class="unter">Dann ${esc(s.basis_url.replace('https://', ''))} öffnen, das Lesezeichen anklicken und «Sammeln starten» wählen.</div>` : ''}</div></div>`;
}

function browserWarteschlange(s) {
  const n = s.naechste;
  return `<div class="browser-sync">
    <p class="unter" style="margin:8px 0 4px">${esc(s.name)} lässt keine Abrufe vom Server zu. Diese Warteschlange arbeitet darum <b>dein Browser</b> ab, und zwar erst, wenn du das Lesezeichen startest:</p>
    <ol class="unter" style="margin:0 0 8px;padding-left:20px">
      <li>Das Lesezeichen «Preis → Riko» unten <b>neu</b> in die Lesezeichenleiste ziehen (ältere Versionen kennen den Sync nicht).</li>
      <li>«Erste offene Seite öffnen →» klicken. ${esc(s.name)} öffnet sich in einem neuen Tab.</li>
      <li>Dort das Lesezeichen anklicken, warten, bis das Riko-Fenster erscheint, und <b>«▶ Automatisch weiter»</b> wählen.</li>
      <li>Den Tab offen lassen. Der Fortschritt erscheint hier. Bei einer Sicherheitsprüfung hält der Lauf an, bis du sie selbst gelöst hast.</li>
    </ol>
    ${s.sammler ? `<div class="hinweis info" style="margin-bottom:8px"><div>Einfacher für ${esc(s.name)}: Das Lesezeichen <b>«${esc(s.name)}-Sortiment → Riko»</b> liest das ganze Lebensmittel-Sortiment direkt (Kategorien wählen, «Sammeln starten»), ohne Warteschlange.
      ${sammlerKnopf(s)}</div></div>` : ''}
    ${s.browser_hinweis ? `<p class="unter" style="margin:0 0 8px">${esc(s.browser_hinweis)}</p>` : ''}
    <div class="zeile-flex" style="margin-bottom:8px">${lesezeichenKnopf()}${n.length ? `<button class="btn klein primaer" data-oeffnen="${esc(n[0].url)}">Erste offene Seite öffnen →</button>` : ''}<span class="unter">${s.zaehler.browser_offen} offen</span></div>
    ${n.length ? `<div class="warteschlange">${n.slice(0, 12).map((u) => `<div class="liste-zeile zeile-flex"><span style="flex:1;min-width:0">${esc(u.name)} <span class="unter klein-text">${esc(u.url.replace(/^https:\/\/[^/]+/, ''))}</span></span>
      <button class="btn klein" data-oeffnen="${esc(u.url)}">Öffnen</button><button class="mini" data-skip="${u.id}" title="Überspringen">⤼</button></div>`).join('')}</div>` : ''}
  </div>`;
}

async function crawlerAktion(s, c, ev) {
  const btn = ev.currentTarget;
  const neu = (r) => { shopKarteRendern(r); return r; };
  try {
    if (c === 'aktiv') {
      neu(await api('api/crawler.php?aktion=einstellungen', { body: { shop: s.code, aktiv: btn.checked, pause: s.einstellung.pause_eigen ? s.einstellung.pause : '', max_pro_lauf: s.einstellung.max_eigen ? s.einstellung.max_pro_lauf : '' } }));
      toast(btn.checked ? 'Tägliche Preisaktualisierung an' : 'Tägliche Preisaktualisierung pausiert', 'ok');
    } else if (c === 'starten') {
      const text = s.sync_modus === 'server'
        ? `Der Server liest alle Produkte von ${esc(s.name)} (Sitemap und Kategorieseiten, ${s.einstellung.pause} s Pause zwischen Abrufen). Das dauert je nach Laden 10–30 Minuten und läuft in Schritten: solange diese Seite offen ist und bei jedem Cronlauf.`
        : `Die Warteschlange mit den Seiten von ${esc(s.name)} wird angelegt. Die Seiten öffnest du danach im eigenen Browser und liest sie mit dem Lesezeichen ein.`;
      if (!(await bestaetigen('Full Sync starten', text, 'Starten'))) return;
      spinnerBtn(btn, true);
      const r = neu(await api('api/crawler.php?aktion=sync_starten', { body: { shop: s.code } }));
      syncTreiben(r.code, true);
    } else if (c === 'starten_browser') {
      spinnerBtn(btn, true);
      neu(await api('api/crawler.php?aktion=sync_starten', { body: { shop: s.code, modus: 'browser' } }));
    } else if (['pausieren', 'fortsetzen', 'abbrechen'].includes(c)) {
      if (c === 'abbrechen' && !(await bestaetigen('Sync abbrechen', 'Den Sync beenden? Bereits gefundene Produkte bleiben gespeichert.', 'Sync beenden', 'gefahr'))) return;
      const r = neu(await api('api/crawler.php?aktion=sync_steuern', { body: { shop: s.code, aktion: c } }));
      if (c === 'fortsetzen') syncTreiben(r.code, true);
    } else if (c === 'preise') {
      spinnerBtn(btn, true);
      const r = await api('api/crawler.php?aktion=preise', { body: { shop: s.code } });
      const z = r.ergebnis[s.code];
      toast(z ? `${s.name}: ${z.status}, ${z.geprueft} geprüft, ${z.aktualisiert} aktualisiert${z.meldung ? ' – ' + z.meldung : ''}` : 'Nichts zu tun', z?.status === 'ok' ? 'ok' : '', 9000);
      neu(await api(`api/crawler.php?aktion=status&shop=${s.code}`));
    } else if (c === 'listen') await listenDialog(s);
    else if (c === 'urls') await urlsDialog(s);
    else if (c === 'laeufe') await laeufeDialog(s);
    else if (c === 'einstellungen') await einstellungenDialog(s);
    else if (c === 'zugang') await zugangDialog(s);
  } catch (e) {
    toast(e.message, 'fehler', 7000);
    spinnerBtn(btn, false);
  }
}

/** Server-Sync in Schritten von ~20 s weitertreiben, solange die Seite offen ist */
async function syncTreiben(code, sofort = false) {
  if (SCHRITT_LAEUFT.has(code)) return;
  SCHRITT_LAEUFT.add(code);
  try {
    let r = sofort ? await api(`api/crawler.php?aktion=status&shop=${code}`) : null;
    if (r) shopKarteRendern(r);
    while (aufSeite()) {
      r = await api('api/crawler.php?aktion=sync_schritt', { body: { shop: code } });
      if (!aufSeite()) break;
      if (r.sync?.status !== 'laeuft' || r.sync.modus !== 'server') { SCHRITT_LAEUFT.delete(code); shopKarteRendern(r); break; }
      shopKarteRendern(r);
      // Cron oder anderer Tab arbeitet gerade: kurz warten
      if (r.schritt?.status === 'besetzt') await new Promise((ok) => setTimeout(ok, 5000));
    }
  } catch (e) {
    toast(`Sync ${code}: ${e.message}`, 'fehler', 7000);
  } finally {
    SCHRITT_LAEUFT.delete(code);
  }
}

async function listenDialog(s) {
  const laden = async () => (await api(`api/crawler.php?aktion=listen&shop=${s.code}`)).listen;
  let listen = await laden();
  const QUELLE = { manuell: 'von Hand', sync: 'Sync', browser: 'Browser' };
  const m = modal({
    titel: `Kategorien ${esc(s.name)}`,
    breit: true,
    inhalt: `<p class="unter">Listen- und Kategorieseiten, die täglich gelesen werden (liefern viele Preise auf einmal). Der Full Sync trägt sie automatisch ein.</p>
      <div class="zeile-flex" style="margin-bottom:10px"><input class="eingabe" id="li-url" placeholder="${esc(s.basis_url)}/…" style="flex:1"><button class="btn" id="li-neu">Hinzufügen</button></div>
      <div id="li-tabelle" class="tabelle-scroll"></div>`,
    knoepfe: [{ text: 'Schliessen', wert: null }],
  });
  const rendern = () => {
    $('#li-tabelle', m.el).innerHTML = listen.length ? `<table class="admin-tabelle"><thead><tr><th></th><th>Seite</th><th>Quelle</th><th>Status</th><th class="r">Produkte</th><th></th></tr></thead><tbody>
      ${listen.map((l) => `<tr class="${l.aktiv ? '' : 'inaktiv'}"><td><input type="checkbox" data-li-aktiv="${l.id}" ${l.aktiv ? 'checked' : ''} title="täglich lesen"></td>
        <td><a href="${esc(l.url)}" target="_blank" rel="noopener">${esc(l.name || l.url)}</a>${l.meldung ? `<div class="unter klein-text">${esc(l.meldung)}</div>` : ''}</td>
        <td>${esc(QUELLE[l.quelle] || l.quelle)}</td><td>${l.status ? statusPill(l.status) : ''} <span class="unter">${esc(alter(l.geprueft_at))}</span></td><td class="r">${l.produkte}</td>
        <td><button class="mini" data-li-weg="${l.id}" title="Entfernen">×</button></td></tr>`).join('')}</tbody></table>` : '<div class="leer">Noch keine Kategorien. Ein Full Sync trägt sie ein.</div>';
    $$('[data-li-aktiv]', m.el).forEach((c) => {
      c.onchange = async () => {
        const l = listen.find((x) => x.id === Number(c.dataset.liAktiv));
        try { await api('api/crawler.php?aktion=liste_speichern', { body: { id: l.id, url: l.url, name: l.name, aktiv: c.checked } }); l.aktiv = c.checked; }
        catch (e) { toast(e.message, 'fehler'); c.checked = !c.checked; }
      };
    });
    $$('[data-li-weg]', m.el).forEach((b) => {
      b.onclick = async () => { await api('api/crawler.php?aktion=liste_loeschen', { body: { id: Number(b.dataset.liWeg) } }); listen = await laden(); rendern(); };
    });
  };
  rendern();
  $('#li-neu', m.el).onclick = async () => {
    try { await api('api/crawler.php?aktion=liste_speichern', { body: { url: $('#li-url', m.el).value } }); $('#li-url', m.el).value = ''; listen = await laden(); rendern(); toast('Hinzugefügt – wird beim nächsten Lauf gelesen', 'ok'); }
    catch (e) { toast(e.message, 'fehler', 6000); }
  };
  await m.versprechen;
  shopKarteRendern(await api(`api/crawler.php?aktion=status&shop=${s.code}`));
}

async function urlsDialog(s) {
  const m = modal({
    titel: `Warteschlange ${esc(s.name)}`,
    breit: true,
    inhalt: `<div class="zeile-flex" style="margin-bottom:10px"><select class="eingabe" id="u-status" style="width:auto">
        <option value="">Alle</option><option value="offen">offen</option><option value="ok">ok</option><option value="leer">leer</option><option value="fehler">Fehler</option><option value="gesperrt">gesperrt</option><option value="uebersprungen">übersprungen</option>
      </select><span class="unter">Neuester Sync, höchstens 300 Seiten</span></div><div id="u-tabelle" class="tabelle-scroll"></div>`,
    knoepfe: [{ text: 'Schliessen', wert: null }],
  });
  const laden = async () => {
    const { urls } = await api(`api/crawler.php?aktion=urls&shop=${s.code}&status=${$('#u-status', m.el).value}`);
    $('#u-tabelle', m.el).innerHTML = urls.length ? `<table class="admin-tabelle"><thead><tr><th>Art</th><th>Seite</th><th>Status</th><th class="r">Produkte</th></tr></thead><tbody>
      ${urls.map((u) => `<tr><td>${esc(u.art)}</td><td style="word-break:break-all"><a href="${esc(u.url)}" target="_blank" rel="noopener">${esc(u.url.replace(/^https:\/\/[^/]+/, ''))}</a>${u.meldung ? `<div class="unter klein-text">${esc(u.meldung)}</div>` : ''}</td>
        <td>${statusPill(u.status)}</td><td class="r">${u.produkte}</td></tr>`).join('')}</tbody></table>` : '<div class="leer">Keine Seiten.</div>';
  };
  $('#u-status', m.el).onchange = laden;
  await laden();
}

async function laeufeDialog(s) {
  const { laeufe } = await api(`api/crawler.php?aktion=laeufe&shop=${s.code}`);
  const ART = { cron: 'Cron', manuell: 'von Hand', browser: 'Lesezeichen' };
  modal({
    titel: `Protokoll ${esc(s.name)}`,
    breit: true,
    inhalt: laeufe.length ? `<div class="tabelle-scroll"><table class="admin-tabelle"><thead><tr><th>Zeit</th><th>Art</th><th>Status</th><th class="r">geprüft</th><th class="r">aktualisiert</th><th class="r">Fehler</th></tr></thead><tbody>
      ${laeufe.map((l) => `<tr><td class="nowrap">${esc(zeit(l.gestartet_at))}</td><td>${esc(ART[l.art] || l.art)}</td><td>${statusPill(l.status)}${l.meldung ? `<div class="unter klein-text">${esc(l.meldung)}</div>` : ''}</td>
        <td class="r">${l.geprueft}</td><td class="r">${l.aktualisiert}</td><td class="r">${l.fehler}</td></tr>`).join('')}</tbody></table></div>` : '<div class="leer">Noch keine Läufe.</div>',
    knoepfe: [{ text: 'Schliessen', wert: null }],
  });
}

async function einstellungenDialog(s) {
  const e = s.einstellung;
  const r = await modal({
    titel: `Einstellungen ${esc(s.name)}`,
    inhalt: `
      <label class="check"><input type="checkbox" id="e-aktiv" ${e.aktiv ? 'checked' : ''}> Täglich Preise aktualisieren (Cron)</label>
      <div class="raster-2" style="margin-top:12px">
        <div class="feld"><label>Pause zwischen Abrufen (Sekunden)</label><input class="eingabe" id="e-pause" inputmode="decimal" value="${e.pause_eigen ? e.pause : ''}" placeholder="Standard ${e.pause_eigen ? '' : e.pause}"></div>
        <div class="feld"><label>Produktseiten pro Lauf</label><input class="eingabe" id="e-max" inputmode="numeric" value="${e.max_eigen ? e.max_pro_lauf : ''}" placeholder="Standard ${e.max_eigen ? '' : e.max_pro_lauf}"></div>
      </div>
      <p class="unter">Leer = Standard aus der .env. Die Pause schont den Laden: mindestens 0.5 s, empfohlen 2 s.</p>`,
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      { text: 'Speichern', klasse: 'primaer', aktion: async (el) => api('api/crawler.php?aktion=einstellungen', { body: { shop: s.code, aktiv: $('#e-aktiv', el).checked, pause: $('#e-pause', el).value, max_pro_lauf: $('#e-max', el).value } }) },
    ],
  }).versprechen;
  if (r) { shopKarteRendern(r); toast('Gespeichert', 'ok'); }
}

async function zugangDialog(s) {
  const e = s.einstellung;
  const felder = s.zugang_felder;
  const r = await modal({
    titel: `Zugangsdaten ${esc(s.name)}`,
    inhalt: `<p class="unter">Nur für Läden, deren Preise erst nach dem Login sichtbar sind. Die Daten werden verschlüsselt gespeichert und nur für die Abrufe dieses Ladens verwendet. Ein Login umgeht keinen Bot-Schutz.</p>
      ${felder.map((f) => `<div class="feld"><label>${esc(f.label || f.name)}</label><input class="eingabe" data-z="${esc(f.name)}" type="${f.geheim ? 'password' : 'text'}" autocomplete="off"
        value="${esc(s.zugang?.[f.name] || '')}" placeholder="${f.geheim && e.zugang_gesetzt ? 'gespeichert – leer lassen = unverändert' : ''}"></div>`).join('')}
      ${e.zugang_gesetzt ? `<p class="unter">Status: ${e.zugang_status ? statusPill(e.zugang_status) : '–'} ${e.zugang_meldung ? esc(e.zugang_meldung) : ''} ${e.zugang_at ? esc(zeit(e.zugang_at)) : ''}</p>` : ''}`,
    links: e.zugang_gesetzt ? [{ text: 'Löschen', klasse: 'gefahr', aktion: async () => api('api/crawler.php?aktion=zugang_loeschen', { body: { shop: s.code } }) },
      { text: 'Anmeldung testen', aktion: async () => { const t = await api('api/crawler.php?aktion=zugang_testen', { body: { shop: s.code } }); toast(t.meldung, t.ok ? 'ok' : 'fehler', 7000); return t; } }] : [],
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      { text: 'Speichern', klasse: 'primaer', aktion: async (el) => {
        const werte = {};
        $$('[data-z]', el).forEach((i) => { werte[i.dataset.z] = i.value; });
        return api('api/crawler.php?aktion=zugang', { body: { shop: s.code, werte } });
      } },
    ],
  }).versprechen;
  if (r) shopKarteRendern(r);
}

// ======================================================================= Organisationen
async function zeigeOrgs(ziel) {
  const [{ orgs }, { users }] = await Promise.all([api('api/org.php?aktion=liste'), api('api/admin.php?aktion=users')]);
  ziel.innerHTML = `
    <div class="zeile-flex" style="margin-bottom:12px"><p class="unter" style="margin:0;flex:1">Jede Organisation hat eigene Mitglieder und Pläne. Ihre Admins verwalten Mitglieder und Einstellungen selbst. Rezepte, Artikel und Preise teilen sich alle.</p>
      <button class="btn primaer" id="o-neu">+ Organisation</button></div>
    <div class="karte tabelle-scroll"><table class="admin-tabelle">
      <thead><tr><th>Name</th><th>Admins</th><th class="r">Mitglieder</th><th class="r">Pläne</th><th></th></tr></thead>
      <tbody>${orgs.map((o) => `<tr><td><a href="#/org/${o.id}"><b>${esc(o.name)}</b></a></td><td>${esc(o.admins.join(', ') || '–')}</td>
        <td class="r">${o.mitglieder}</td><td class="r">${o.plaene}</td><td class="r"><a class="btn klein" href="#/org/${o.id}">Verwalten</a></td></tr>`).join('')}</tbody>
    </table></div>`;
  $('#o-neu').onclick = async () => {
    const id = await modal({
      titel: 'Neue Organisation',
      inhalt: `<div class="feld"><label>Name</label><input class="eingabe" id="on-name" placeholder="z.B. Pfadi Musterdorf" autofocus></div>
        <div class="feld"><label>Erster Admin</label><select class="eingabe" id="on-admin">${users.filter((u) => u.aktiv).map((u) => `<option value="${u.id}" ${u.id === S.me.user.id ? 'selected' : ''}>${esc(u.name || u.username)} (${esc(u.username)})</option>`).join('')}</select>
        <div class="hilfe">Diese Person kann danach weitere Mitglieder aufnehmen und Konten anlegen.</div></div>`,
      knoepfe: [{ text: 'Abbrechen', wert: null }, { text: 'Anlegen', klasse: 'primaer', aktion: async (el) => (await api('api/org.php?aktion=erstellen', { body: { name: $('#on-name', el).value, admin_user_id: $('#on-admin', el).value } })).id }],
    }).versprechen;
    if (id) { toast('Organisation angelegt', 'ok'); location.hash = '#/org/' + id; }
  };
}

// ======================================================================= Benutzer
async function zeigeBenutzer(ziel) {
  const { users, alle_orgs: alleOrgs } = await api('api/admin.php?aktion=users');
  ziel.innerHTML = `
    <div class="zeile-flex" style="margin-bottom:12px"><p class="unter" style="margin:0;flex:1">Alle Konten. Systemadmins verwalten das ganze Tool; Konten für eine Organisation legen auch deren Admins an. Selbst registrierte Konten treten einer Organisation bei oder gründen eine.</p>
      <button class="btn primaer" id="u-neu">+ Benutzer</button></div>
    <div class="karte tabelle-scroll"><table class="admin-tabelle">
      <thead><tr><th>Name</th><th>Benutzername</th><th>Rolle</th><th>Organisationen</th><th>Pläne</th><th>Letzter Login</th><th></th></tr></thead>
      <tbody>${users.map((u) => `<tr class="${u.aktiv ? '' : 'inaktiv'}">
        <td>${esc(u.name)}${u.email ? `<div class="unter">${esc(u.email)}</div>` : ''}</td>
        <td><code>${esc(u.username)}</code>${u.midata ? ' <span class="pill">MiData</span>' : ''}${u.herkunft !== 'admin' ? `<div class="unter">${u.herkunft === 'midata' ? 'über MiData registriert' : 'selbst registriert'}</div>` : ''}</td>
        <td>${u.role === 'admin' ? '<span class="pill rolle-manager">Systemadmin</span>' : 'Benutzer'}${u.aktiv ? '' : ' <span class="pill warn">deaktiviert</span>'}</td>
        <td>${u.orgs.map((o) => `${esc(o.name)}${o.rolle === 'admin' ? ' <span class="pill rolle-mitglied">Admin</span>' : ''}`).join('<br>') || (u.role === 'admin' ? '<span class="unter">–</span>' : '<span class="pill warn">ohne Organisation</span>')}</td>
        <td>${u.plaene}</td>
        <td>${u.last_login ? esc(zeit(u.last_login)) : '–'}</td>
        <td class="r"><button class="btn klein" data-u="${u.id}">Bearbeiten</button></td></tr>`).join('')}</tbody>
    </table></div>`;
  $('#u-neu').onclick = () => userDialog(null, alleOrgs, ziel);
  $$('[data-u]', ziel).forEach((b) => { b.onclick = () => userDialog(users.find((u) => u.id === Number(b.dataset.u)), alleOrgs, ziel); });
}

function userDialog(u, alleOrgs, ziel) {
  const neu = !u;
  const mitglied = (oid) => u?.orgs.find((o) => o.id === oid);
  const m = modal({
    titel: neu ? 'Neuer Benutzer' : esc(u.name || u.username),
    inhalt: `
      <div class="raster-2">
        <div class="feld"><label>Name</label><input class="eingabe" id="a-name" value="${esc(u?.name || '')}"></div>
        <div class="feld"><label>Benutzername</label><input class="eingabe" id="a-user" value="${esc(u?.username || '')}" autocomplete="off"></div>
      </div>
      <div class="feld"><label>E-Mail (optional)</label><input class="eingabe" id="a-mail" type="email" value="${esc(u?.email || '')}"></div>
      <div class="feld"><label>${neu ? 'Passwort (min. 10 Zeichen)' : u.hat_passwort ? 'Neues Passwort (leer = unverändert)' : 'Passwort (leer = keines, Anmeldung nur über MiData)'}</label>
        <div class="zeile-flex"><input class="eingabe" id="a-pw" type="text" autocomplete="new-password" style="flex:1"><button class="btn" id="a-gen" type="button">Erzeugen</button></div></div>
      <div class="zeile-flex">
        <label class="check"><input type="checkbox" id="a-admin" ${u?.role === 'admin' ? 'checked' : ''}> Systemadmin (ganzes Tool)</label>
        <label class="check"><input type="checkbox" id="a-aktiv" ${!u || u.aktiv ? 'checked' : ''}> Aktiv</label>
      </div>
      <div class="feld" style="margin-top:12px"><label>Organisationen</label>
        ${alleOrgs.map((o) => `<div class="zeile-flex org-wahl"><label class="check" style="flex:1"><input type="checkbox" data-org="${o.id}" ${mitglied(o.id) || (neu && alleOrgs.length === 1) ? 'checked' : ''}> ${esc(o.name)}</label>
          <select class="eingabe" data-org-rolle="${o.id}" style="width:auto"><option value="mitglied">Mitglied</option><option value="admin" ${mitglied(o.id)?.rolle === 'admin' ? 'selected' : ''}>Admin</option></select></div>`).join('')}</div>`,
    links: neu ? [] : [{
      text: 'Löschen', klasse: 'gefahr', aktion: async () => {
        if (!(await bestaetigen('Benutzer löschen', `«${esc(u.username)}» endgültig löschen? Plan- und Organisationsmitgliedschaften gehen verloren. Alternativ nur deaktivieren.`, 'Löschen', 'gefahr'))) return false;
        await api('api/admin.php?aktion=user_loeschen', { body: { id: u.id } });
        toast('Benutzer gelöscht');
        zeigeBenutzer(ziel);
      },
    }],
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      {
        text: 'Speichern', klasse: 'primaer', aktion: async (el) => {
          const orgs = $$('[data-org]', el).filter((c) => c.checked).map((c) => ({ id: Number(c.dataset.org), rolle: $(`[data-org-rolle="${c.dataset.org}"]`, el).value }));
          await api('api/admin.php?aktion=user_speichern', { body: {
            id: u?.id, name: $('#a-name', el).value, username: $('#a-user', el).value, email: $('#a-mail', el).value,
            passwort: $('#a-pw', el).value, role: $('#a-admin', el).checked ? 'admin' : 'user', aktiv: $('#a-aktiv', el).checked, orgs,
          } });
          toast('Gespeichert', 'ok');
          zeigeBenutzer(ziel);
        },
      },
    ],
  });
  $('#a-gen', m.el).onclick = () => { $('#a-pw', m.el).value = passwortErzeugen(); };
}

export function passwortErzeugen() {
  const z = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  const a = new Uint32Array(14);
  crypto.getRandomValues(a);
  return [...a].map((n) => z[n % z.length]).join('');
}
