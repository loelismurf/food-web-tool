// Nextcloud (optional): verbinden (Login Flow v2), Info/Trennen, Ordnerauswahl. Aus riko-budget uebernommen.
import { S, $, $$, esc, api, modal, toast, zeit } from './core.js';

let nachAenderung = async () => {};
export function setzeNcCallback(fn) { nachAenderung = fn; }

export async function ncVerbinden() {
  const fenster = window.open('', 'nc_login', 'width=540,height=760');
  let start;
  try {
    start = await api('api/nextcloud.php?aktion=verbinden_start', { body: {} });
  } catch (e) { fenster?.close(); toast(e.message, 'fehler'); return false; }
  if (fenster) fenster.location = start.login_url;
  let abbruch = false;
  const m = modal({
    titel: 'Nextcloud verbinden',
    inhalt: `<p>Melde dich im geöffneten Fenster bei <b>${esc(S.me.konfig.nc_url.replace(/^https?:\/\//, ''))}</b> an und bestätige den Zugriff.</p>
      <p class="unter">Kein Fenster? <a href="${esc(start.login_url)}" target="nc_login" rel="noopener">Hier öffnen</a></p>
      <p><span class="spinner"></span> Warte auf Bestätigung …</p>
      <p class="unter">Das Tool erhält ein App-Passwort, das du jederzeit in Nextcloud unter <i>Einstellungen → Sicherheit</i> widerrufen kannst. Es gelten deine Nextcloud-Rechte.</p>`,
    knoepfe: [{ text: 'Abbrechen', wert: null }],
  });
  m.versprechen.then(() => { abbruch = true; });
  const bis = Date.now() + 15 * 60 * 1000;
  while (!abbruch && Date.now() < bis) {
    await new Promise((r) => setTimeout(r, 2500));
    if (abbruch) break;
    try {
      const p = await api('api/nextcloud.php?aktion=verbinden_poll', { body: {} });
      if (p.verbunden) {
        m.schliessen(true);
        try { fenster?.close(); } catch { /* egal */ }
        toast('Nextcloud verbunden als ' + p.user_id, 'ok');
        await nachAenderung();
        return true;
      }
    } catch (e) { m.schliessen(); toast(e.message, 'fehler'); return false; }
  }
  return false;
}

export function ncInfo() {
  const nc = S.me.nextcloud;
  modal({
    titel: 'Nextcloud',
    inhalt: `<p>Verbunden mit <b>${esc(S.me.konfig.nc_url)}</b> als <code>${esc(nc.user_id)}</code> (seit ${esc(zeit(nc.seit))}).</p>
      <p class="unter">Exporte werden mit deinen Nextcloud-Rechten in den Ordner des Plans geschrieben.</p>`,
    knoepfe: [
      { text: 'Verbindung trennen', klasse: 'gefahr', aktion: async () => { await api('api/nextcloud.php?aktion=trennen', { body: {} }); toast('Nextcloud getrennt'); await nachAenderung(); } },
      { text: 'Schliessen', klasse: 'primaer', wert: null },
    ],
  });
}

export function ordnerWaehlen({ titel = 'Nextcloud-Ordner wählen', start = null, hinweis = '', knopf = 'Diesen Ordner wählen', schreibenNoetig = true } = {}) {
  let aktuell = null;
  const m = modal({
    titel,
    breit: true,
    inhalt: `${hinweis ? `<p class="unter">${hinweis}</p>` : ''}
      <div class="ordner-pfad" id="o-pfad"></div>
      <div class="ordner-liste" id="o-liste"><div class="lade"><span class="spinner"></span></div></div>
      <div class="zeile-flex" style="margin-top:10px">
        <input class="eingabe" id="o-neu" placeholder="Neuer Unterordner, z.B. «Sommerlager 2027»" style="flex:1;min-width:200px">
        <button class="btn" id="o-neu-btn">Ordner erstellen</button>
      </div>
      <p class="unter" id="o-info" style="margin-bottom:0"></p>`,
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      { text: knopf, klasse: 'primaer', aktion: () => { if (!aktuell) return false; if (schreibenNoetig && !aktuell.schreiben) { toast('Keine Schreibrechte in diesem Ordner', 'fehler'); return false; } return aktuell; } },
    ],
  });
  const waehlenBtn = $('.m-fuss .primaer', m.el);
  async function laden(pfad) {
    $('#o-liste', m.el).innerHTML = '<div class="lade"><span class="spinner"></span></div>';
    try {
      const r = await api('api/nextcloud.php?aktion=ordner&pfad=' + encodeURIComponent(pfad ?? ''));
      aktuell = r;
      const teile = r.pfad.split('/').filter(Boolean);
      let acc = '';
      $('#o-pfad', m.el).innerHTML = '<button data-p="/">🏠 Dateien</button>' + teile.map((t) => { acc += '/' + t; return `<span>›</span><button data-p="${esc(acc)}">${esc(t)}</button>`; }).join('');
      $('#o-liste', m.el).innerHTML = r.ordner.length
        ? r.ordner.map((o) => `<div class="ordner-eintrag" data-p="${esc(o.pfad)}"><span class="ic">📁</span><span>${esc(o.name)}</span>${o.geteilt ? '<span class="pill">geteilt</span>' : ''}<span class="lock">${o.schreiben ? '' : '🔒 nur lesen'}</span></div>`).join('')
        : `<div class="leer" style="padding:24px">Keine Unterordner${r.dateien ? ` (${r.dateien} Dateien)` : ''}</div>`;
      $$('[data-p]', m.el).forEach((el) => { el.onclick = () => laden(el.dataset.p); });
      $('#o-info', m.el).innerHTML = r.schreiben ? `Gewählt: <b>${esc(r.pfad)}</b>` : `<span style="color:var(--rot)">🔒 In «${esc(r.pfad)}» hast du keine Schreibrechte.</span>`;
      waehlenBtn.disabled = schreibenNoetig && !r.schreiben;
      $('#o-neu-btn', m.el).disabled = !r.schreiben;
    } catch (e) {
      $('#o-liste', m.el).innerHTML = `<div class="hinweis fehler" style="margin:10px">${esc(e.message)}</div>`;
      if (e.daten?.nc_neu_verbinden) { m.schliessen(); ncVerbinden(); }
    }
  }
  $('#o-neu-btn', m.el).onclick = async () => {
    const name = $('#o-neu', m.el).value.trim();
    if (!name) return;
    try {
      const r = await api('api/nextcloud.php?aktion=ordner_anlegen', { body: { pfad: aktuell.pfad, name } });
      $('#o-neu', m.el).value = '';
      laden(r.pfad);
    } catch (e) { toast(e.message, 'fehler'); }
  };
  laden(start);
  return m.versprechen;
}
