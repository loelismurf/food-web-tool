// Einstieg: Routing, Kopfzeile, Login, Planuebersicht, Benutzermenue, Admin
import { S, app, $, $$, esc, api, modal, toast, bestaetigen, spinnerBtn, istAdmin, ncAktiv, ncVerbunden, setzeMeNeuLaden, zeitraum, zeit, dDiff, dPlus, heuteIso } from './core.js';
import { ncVerbinden, ncInfo, setzeNcCallback } from './nc.js';
import { zeigePlan } from './plan.js';
import { zeigeRezepte, zeigeRezept, zeigeArtikel } from './rezepte.js';
import { zeigePreise, zeigeImport } from './preise.js';
import { zeigeSammler } from './sammler.js';

// ======================================================================= Start
async function ladeMe() {
  S.me = await api('api/auth.php?aktion=me');
  S.csrf = S.me.csrf;
  $('#app-name').textContent = S.me.konfig.app_name;
  document.title = S.me.konfig.app_name;
  kopfRendern();
}
setzeMeNeuLaden(ladeMe);
setzeNcCallback(async () => { await ladeMe(); route(); });

function kopfRendern() {
  const r = $('#kopf-rechts');
  const nav = $('#haupt-nav');
  const u = S.me?.user;
  if (!u) { r.innerHTML = ''; nav.innerHTML = ''; return; }
  const teil = location.hash.replace(/^#\/?/, '').split('/')[0] || 'plaene';
  const link = (h, t, k) => `<a href="#/${h}" class="${k === teil || (k === 'plaene' && teil === 'plan') ? 'aktiv' : ''}">${t}</a>`;
  nav.innerHTML = link('', 'Pläne', 'plaene') + link('rezepte', 'Rezepte', 'rezepte') + link('artikel', 'Artikel', 'artikel') + link('preise', 'Preise', 'preise') + (u.admin ? link('admin', 'Admin', 'admin') : '');
  r.innerHTML = `
    ${ncAktiv() ? `<button class="k-btn" id="k-nc" title="${ncVerbunden() ? 'Nextcloud: verbunden als ' + esc(S.me.nextcloud.user_id) : 'Nextcloud verbinden (optional)'}">
      <span class="nc-punkt ${ncVerbunden() ? 'ok' : ''}"></span><span class="lang">Nextcloud</span></button>` : ''}
    <button class="k-btn" id="k-user" title="${esc(u.name)}">👤<span class="lang"> ${esc(u.name)}</span></button>`;
  if ($('#k-nc')) $('#k-nc').onclick = () => (ncVerbunden() ? ncInfo() : ncVerbinden());
  $('#k-user').onclick = userMenu;
}

function userMenu() {
  const u = S.me.user;
  const m = modal({
    titel: esc(u.name),
    inhalt: `<p class="unter">Benutzername <code>${esc(u.username)}</code>${u.admin ? ' · Administrator' : ''}</p>
      <details><summary>Profil</summary><div class="abstand"></div>
        <div class="feld"><label>Name</label><input class="eingabe" id="p-name" value="${esc(u.name)}"></div>
        <div class="feld"><label>E-Mail (optional)</label><input class="eingabe" id="p-mail" type="email" value="${esc(u.email || '')}"></div>
        <button class="btn" id="p-btn">Profil speichern</button></details>
      <details><summary>Passwort ändern</summary><div class="abstand"></div>
        <div class="feld"><label>Aktuelles Passwort</label><input class="eingabe" type="password" id="pw-alt" autocomplete="current-password"></div>
        <div class="feld"><label>Neues Passwort (min. 10 Zeichen)</label><input class="eingabe" type="password" id="pw-neu" autocomplete="new-password"></div>
        <button class="btn" id="pw-btn">Passwort speichern</button></details>`,
    knoepfe: [{ text: 'Abmelden', klasse: 'gefahr', aktion: async () => { await api('api/auth.php?aktion=logout', { body: {} }); S.dirty = false; location.hash = '#/'; location.reload(); } }],
  });
  $('#pw-btn', m.el).onclick = async () => {
    try { await api('api/auth.php?aktion=passwort', { body: { alt: $('#pw-alt', m.el).value, neu: $('#pw-neu', m.el).value } }); toast('Passwort geändert', 'ok'); m.schliessen(); }
    catch (e) { toast(e.message, 'fehler'); }
  };
  $('#p-btn', m.el).onclick = async () => {
    try { await api('api/auth.php?aktion=profil', { body: { name: $('#p-name', m.el).value, email: $('#p-mail', m.el).value } }); await ladeMe(); toast('Profil gespeichert', 'ok'); m.schliessen(); }
    catch (e) { toast(e.message, 'fehler'); }
  };
}

// ======================================================================= Routing
let letzterHash = location.hash;
let ignoriereHash = false;
window.addEventListener('hashchange', () => {
  if (ignoriereHash) { ignoriereHash = false; return; }
  if (S.dirty && !confirm('Es gibt ungespeicherte Änderungen. Trotzdem verlassen?')) {
    ignoriereHash = true;
    location.hash = letzterHash;
    return;
  }
  S.dirty = false;
  letzterHash = location.hash;
  route();
});
window.addEventListener('beforeunload', (e) => { if (S.dirty) { e.preventDefault(); e.returnValue = ''; } });

export async function route() {
  const teile = location.hash.replace(/^#\/?/, '').split('/').filter(Boolean).map(decodeURIComponent);
  kopfRendern();
  if (!S.me?.user) { renderLogin(); return; }
  try {
    if (teile[0] === 'plan' && teile[1]) await zeigePlan(Number(teile[1]), teile[2] || 'wochenplan');
    else if (teile[0] === 'rezepte' && teile[1]) await zeigeRezept(teile[1] === 'neu' ? null : Number(teile[1]));
    else if (teile[0] === 'rezepte') await zeigeRezepte();
    else if (teile[0] === 'artikel') await zeigeArtikel();
    else if (teile[0] === 'preise') await zeigePreise();
    else if (teile[0] === 'preisimport' && teile[1]) await zeigeImport(teile[1]);
    else if (teile[0] === 'preisimport') location.hash = '#/preise';
    else if (teile[0] === 'sammler') await zeigeSammler();
    else if (teile[0] === 'admin' && istAdmin()) await zeigeAdmin();
    else await zeigeUebersicht();
  } catch (e) {
    app.innerHTML = `<div class="hinweis fehler">${esc(e.message)}</div><p><a href="#/">Zur Übersicht</a></p>`;
  }
}

// ======================================================================= Login
function renderLogin() {
  const k = S.me?.konfig || {};
  app.className = '';
  app.innerHTML = `<div class="login-wrap"><div class="karte">
    <svg class="logo" viewBox="0 0 32 32"><rect width="32" height="32" rx="8" fill="currentColor"/><path d="M9 7v7a3 3 0 0 0 3 3v8M12 7v6M15 7v7a3 3 0 0 1-3 3" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round"/><path d="M22 25V7c-2.5 1-4 4-4 8h4" fill="none" stroke="#bbdec8" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
    <h1>${esc(k.app_name || 'Riko Menüplan')}</h1>
    <p class="unter">Menüplanung für Lager und Anlässe – Mahlzeiten, Rezepte und Mengen im Wochenplan.</p>
    <form id="login-form" style="margin-top:22px;text-align:left">
      <div class="feld"><label for="l-user">Benutzername</label><input class="eingabe" id="l-user" autocomplete="username" required autofocus></div>
      <div class="feld"><label for="l-pw">Passwort</label><input class="eingabe" id="l-pw" type="password" autocomplete="current-password" required></div>
      <button class="btn primaer gross" style="width:100%" type="submit">Anmelden</button>
    </form>
    <p class="unter" style="margin:16px 0 0">Noch kein Konto? Ein Admin kann eines anlegen.</p>
  </div></div>`;
  $('#login-form').onsubmit = async (e) => {
    e.preventDefault();
    const btn = $('button[type=submit]', e.target);
    spinnerBtn(btn, true);
    try {
      await api('api/auth.php?aktion=login', { body: { username: $('#l-user').value, passwort: $('#l-pw').value } });
      await ladeMe();
      route();
    } catch (err) { toast(err.message, 'fehler'); spinnerBtn(btn, false); }
  };
}

// ======================================================================= Uebersicht
const ROLLEN_TEXT = { manager: 'Verantwortlich', mitglied: 'Mitglied', gast: 'Gast' };

async function zeigeUebersicht() {
  app.className = '';
  app.innerHTML = '<div class="lade"><span class="spinner"></span></div>';
  const { plaene } = await api('api/plaene.php?aktion=liste');
  const heute = heuteIso();
  const aktuell = plaene.filter((p) => p.end_datum >= heute);
  const vorbei = plaene.filter((p) => p.end_datum < heute);
  const karte = (p) => {
    const tage = dDiff(p.start_datum, p.end_datum) + 1;
    const laeuft = p.start_datum <= heute && p.end_datum >= heute;
    return `<a class="karte plan-karte" href="#/plan/${p.id}">
      <div class="zeile-flex">
        ${laeuft ? '<span class="pill laeuft">● läuft</span>' : ''}
        <span class="pill rolle-${esc(p.rolle)}">${esc(ROLLEN_TEXT[p.rolle] || 'Admin')}${p.mitglied ? '' : ' (Admin)'}</span>
      </div>
      <div class="titel">${esc(p.name)}</div>
      <div class="unter">${esc(zeitraum(p.start_datum, p.end_datum))} · ${tage} Tag${tage === 1 ? '' : 'e'}</div>
      <div class="kpis">
        <div class="kpi"><div class="t">Personen</div><div class="w">${p.personen}</div></div>
        <div class="kpi"><div class="t">Einträge</div><div class="w">${p.anzahl_mahlzeiten}</div></div>
      </div>
    </a>`;
  };
  app.innerHTML = `
    <div class="b-kopf">
      <div><h1>Menüpläne</h1><div class="unter">Lager und Anlässe, bei denen du mitplanst</div></div>
      <div class="aktionen"><button class="btn primaer" id="neu-btn">+ Neuer Plan</button></div>
    </div>
    ${plaene.length === 0 ? `<div class="karte leer"><p><b>Noch keine Pläne.</b></p><p>Lege einen Plan für dein Lager an. Danach planst du im Wochenplan die Mahlzeiten pro Tag.</p><button class="btn primaer" id="neu-btn-2">+ Ersten Plan anlegen</button></div>` : ''}
    ${aktuell.length ? `<div class="liste">${aktuell.map(karte).join('')}</div>` : ''}
    ${vorbei.length ? `<h3 class="abschnitt-titel">Vergangen</h3><div class="liste">${vorbei.map(karte).join('')}</div>` : ''}`;
  $('#neu-btn').onclick = neuerPlan;
  if ($('#neu-btn-2')) $('#neu-btn-2').onclick = neuerPlan;
}

function neuerPlan() {
  const start = heuteIso();
  modal({
    titel: 'Neuer Plan',
    inhalt: `
      <div class="feld"><label>Name</label><input class="eingabe" id="n-name" placeholder="z.B. Sommerlager 2027" autofocus></div>
      <div class="raster-3">
        <div class="feld"><label>Erster Tag</label><input class="eingabe" type="date" id="n-start" value="${start}"></div>
        <div class="feld"><label>Letzter Tag</label><input class="eingabe" type="date" id="n-ende" value="${dPlus(start, 6)}"></div>
        <div class="feld"><label>Personen</label><input class="eingabe" type="number" min="0" id="n-pers" value="20"></div>
      </div>
      <div class="feld"><label>Beschreibung (optional)</label><textarea class="eingabe" id="n-beschr" rows="2"></textarea></div>
      <label class="check"><input type="checkbox" id="n-kat" checked> Beispiel-Kategorien anlegen (Warm, Kalt, Vegi, Grill, Picknick)</label>
      <p class="unter">Zeilen im Wochenplan: Zmorge, Znüni, Zmittag, Zvieri, Znacht und Diverses. Anpassen kannst du sie danach in den Einstellungen.</p>`,
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      {
        text: 'Plan anlegen', klasse: 'primaer', aktion: async (el) => {
          const r = await api('api/plaene.php?aktion=erstellen', { body: {
            name: $('#n-name', el).value, start_datum: $('#n-start', el).value, end_datum: $('#n-ende', el).value,
            personen: $('#n-pers', el).value, beschreibung: $('#n-beschr', el).value, standard_kategorien: $('#n-kat', el).checked,
          } });
          location.hash = '#/plan/' + r.id;
        },
      },
    ],
  });
}

// ======================================================================= Admin
async function zeigeAdmin() {
  app.className = '';
  app.innerHTML = '<div class="lade"><span class="spinner"></span></div>';
  const { users } = await api('api/admin.php?aktion=users');
  app.innerHTML = `
    <div class="b-kopf"><div><h1>Benutzer</h1><div class="unter">Lokale Konten. Neue Personen legst du hier an und gibst ihnen das Passwort weiter.</div></div>
      <div class="aktionen"><button class="btn primaer" id="u-neu">+ Benutzer</button></div></div>
    <div class="karte tabelle-scroll"><table class="admin-tabelle">
      <thead><tr><th>Name</th><th>Benutzername</th><th>Rolle</th><th>Pläne</th><th>Letzter Login</th><th></th></tr></thead>
      <tbody>${users.map((u) => `<tr class="${u.aktiv ? '' : 'inaktiv'}">
        <td>${esc(u.name)}${u.email ? `<div class="unter">${esc(u.email)}</div>` : ''}</td>
        <td><code>${esc(u.username)}</code></td>
        <td>${u.role === 'admin' ? '<span class="pill rolle-manager">Admin</span>' : 'Benutzer'}${u.aktiv ? '' : ' <span class="pill warn">deaktiviert</span>'}</td>
        <td>${u.plaene}</td>
        <td>${u.last_login ? esc(zeit(u.last_login)) : '–'}</td>
        <td class="r"><button class="btn klein" data-u="${u.id}">Bearbeiten</button></td></tr>`).join('')}</tbody>
    </table></div>`;
  $('#u-neu').onclick = () => userDialog(null);
  $$('[data-u]').forEach((b) => { b.onclick = () => userDialog(users.find((u) => u.id === Number(b.dataset.u))); });
}

function userDialog(u) {
  const neu = !u;
  modal({
    titel: neu ? 'Neuer Benutzer' : esc(u.name || u.username),
    inhalt: `
      <div class="raster-2">
        <div class="feld"><label>Name</label><input class="eingabe" id="a-name" value="${esc(u?.name || '')}"></div>
        <div class="feld"><label>Benutzername</label><input class="eingabe" id="a-user" value="${esc(u?.username || '')}" autocomplete="off"></div>
      </div>
      <div class="feld"><label>E-Mail (optional)</label><input class="eingabe" id="a-mail" type="email" value="${esc(u?.email || '')}"></div>
      <div class="feld"><label>${neu ? 'Passwort (min. 10 Zeichen)' : 'Neues Passwort (leer = unverändert)'}</label>
        <div class="zeile-flex"><input class="eingabe" id="a-pw" type="text" autocomplete="new-password" style="flex:1"><button class="btn" id="a-gen" type="button">Erzeugen</button></div></div>
      <div class="zeile-flex">
        <label class="check"><input type="checkbox" id="a-admin" ${u?.role === 'admin' ? 'checked' : ''}> Administrator</label>
        <label class="check"><input type="checkbox" id="a-aktiv" ${!u || u.aktiv ? 'checked' : ''}> Aktiv</label>
      </div>`,
    links: neu ? [] : [{
      text: 'Löschen', klasse: 'gefahr', aktion: async () => {
        if (!(await bestaetigen('Benutzer löschen', `«${esc(u.username)}» endgültig löschen? Planmitgliedschaften gehen verloren. Alternativ nur deaktivieren.`, 'Löschen', 'gefahr'))) return false;
        await api('api/admin.php?aktion=user_loeschen', { body: { id: u.id } });
        toast('Benutzer gelöscht');
        zeigeAdmin();
      },
    }],
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      {
        text: 'Speichern', klasse: 'primaer', aktion: async (el) => {
          await api('api/admin.php?aktion=user_speichern', { body: {
            id: u?.id, name: $('#a-name', el).value, username: $('#a-user', el).value, email: $('#a-mail', el).value,
            passwort: $('#a-pw', el).value, role: $('#a-admin', el).checked ? 'admin' : 'user', aktiv: $('#a-aktiv', el).checked,
          } });
          toast('Gespeichert', 'ok');
          zeigeAdmin();
        },
      },
    ],
  });
  $('#a-gen').onclick = () => {
    const z = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    const a = new Uint32Array(14);
    crypto.getRandomValues(a);
    $('#a-pw').value = [...a].map((n) => z[n % z.length]).join('');
  };
}

// ======================================================================= Los
(async () => {
  try {
    await ladeMe();
  } catch (e) {
    app.innerHTML = `<div class="hinweis fehler">Server nicht erreichbar: ${esc(e.message)}</div>`;
    return;
  }
  route();
})();
