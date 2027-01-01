// Einstieg: Routing, Kopfzeile, Login, Planuebersicht, Benutzermenue
import { S, app, $, esc, api, modal, toast, spinnerBtn, istAdmin, ncAktiv, ncVerbunden, setzeMeNeuLaden, zeitraum, dDiff, dPlus, heuteIso } from './core.js';
import { ncVerbinden, ncInfo, setzeNcCallback } from './nc.js';
import { zeigePlan } from './plan.js';
import { zeigeRezepte, zeigeRezept, zeigeArtikel } from './rezepte.js';
import { zeigePreise, zeigeImport } from './preise.js';
import { zeigeSammler } from './sammler.js';
import { zeigeAdmin } from './admin.js';
import { zeigeOrg, zeigeOrgNeu } from './org.js';
import { beitrittZeichnen } from './beitritt.js';

// ======================================================================= Start
async function ladeMe() {
  S.me = await api('api/auth.php?aktion=me');
  S.csrf = S.me.csrf;
  if (S.me.meldung) S.meldung = S.me.meldung; // einmalig aus dem MiData-Callback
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
  if (!u.freigeschaltet) {
    nav.innerHTML = '';
    r.innerHTML = `<button class="k-btn" id="k-user" title="${esc(u.name)}">👤<span class="lang"> ${esc(u.name)}</span></button>`;
    $('#k-user').onclick = userMenu;
    return;
  }
  const teil = location.hash.replace(/^#\/?/, '').split('/')[0] || 'plaene';
  const link = (h, t, k) => `<a href="#/${h}" class="${k === teil || (k === 'plaene' && teil === 'plan') ? 'aktiv' : ''}">${t}</a>`;
  const eigene = (S.me.orgs || []).filter((o) => o.mitglied);
  const offen = eigene.reduce((n, o) => n + o.anfragen, 0) + S.me.einladungen;
  const orgLink = eigene.length ? link(eigene.length === 1 && !S.me.einladungen ? 'org/' + eigene[0].id : 'org', `Organisation${offen ? ` <span class="nav-zahl" title="Offene Anfragen und Einladungen">${offen}</span>` : ''}`, 'org') : '';
  nav.innerHTML = link('', 'Pläne', 'plaene') + link('rezepte', 'Rezepte', 'rezepte') + link('artikel', 'Artikel', 'artikel') + link('preise', 'Preise', 'preise')
    + orgLink + (u.admin ? link('admin', 'Admin', 'admin') : '');
  r.innerHTML = `
    ${ncAktiv() ? `<button class="k-btn" id="k-nc" title="${ncVerbunden() ? 'Nextcloud: verbunden als ' + esc(S.me.nextcloud.user_id) : 'Nextcloud verbinden (optional)'}">
      <span class="nc-punkt ${ncVerbunden() ? 'ok' : ''}"></span><span class="lang">Nextcloud</span></button>` : ''}
    <button class="k-btn" id="k-user" title="${esc(u.name)}">👤<span class="lang"> ${esc(u.name)}</span></button>`;
  if ($('#k-nc')) $('#k-nc').onclick = () => (ncVerbunden() ? ncInfo() : ncVerbinden());
  $('#k-user').onclick = userMenu;
}

function userMenu() {
  const u = S.me.user;
  const k = S.me.konfig;
  const midata = k.midata || u.midata ? `<details ${u.midata ? '' : 'open'}><summary>MiData</summary><div class="abstand"></div>
        ${u.midata
    ? `<p>Dein Konto ist mit MiData verbunden. Du kannst dich über MiData anmelden.</p>
          ${u.hat_passwort ? '<button class="btn" id="md-trennen">Verbindung trennen</button>' : '<p class="unter">Trennen geht erst, wenn du ein Passwort festgelegt hast.</p>'}`
    : `<p>Verbinde dein Konto mit MiData, dann meldest du dich mit deinem MiData-Login an (ohne eigenes Passwort).</p>
          <a class="btn" href="oauth/midata.php?aktion=verbinden">Mit MiData verbinden</a>`}</details>` : '';
  const m = modal({
    titel: esc(u.name),
    inhalt: `<p class="unter">Benutzername <code>${esc(u.username)}</code>${u.admin ? ' · Systemadmin' : ''}${u.midata ? ' · mit MiData verbunden' : ''}</p>
      ${(S.me.orgs || []).filter((o) => o.mitglied).length ? `<p class="unter">${S.me.orgs.filter((o) => o.mitglied).map((o) => `<a href="#/org/${o.id}">${esc(o.name)}</a> (${o.rolle === 'admin' ? 'Admin' : 'Mitglied'})`).join(' · ')}</p>` : ''}
      ${u.freigeschaltet ? '<p class="unter"><a href="#/org/neu" id="u-org">Organisation beitreten oder gründen</a></p>' : ''}
      <details><summary>Profil</summary><div class="abstand"></div>
        <div class="feld"><label>Name</label><input class="eingabe" id="p-name" value="${esc(u.name)}"></div>
        <div class="feld"><label>E-Mail (optional)</label><input class="eingabe" id="p-mail" type="email" value="${esc(u.email || '')}"></div>
        <button class="btn" id="p-btn">Profil speichern</button></details>
      ${midata}
      <details><summary>${u.hat_passwort ? 'Passwort ändern' : 'Passwort festlegen'}</summary><div class="abstand"></div>
        ${u.hat_passwort ? '<div class="feld"><label>Aktuelles Passwort</label><input class="eingabe" type="password" id="pw-alt" autocomplete="current-password"></div>'
    : '<p class="unter">Dein Konto hat noch kein Passwort. Mit einem Passwort meldest du dich auch ohne MiData an (Benutzername oben).</p>'}
        <div class="feld"><label>Neues Passwort (min. 10 Zeichen)</label><input class="eingabe" type="password" id="pw-neu" autocomplete="new-password"></div>
        <button class="btn" id="pw-btn">Passwort speichern</button></details>`,
    knoepfe: [{ text: 'Abmelden', klasse: 'gefahr', aktion: async () => { await api('api/auth.php?aktion=logout', { body: {} }); S.dirty = false; location.hash = '#/'; location.reload(); } }],
  });
  if ($('#u-org', m.el)) $('#u-org', m.el).addEventListener('click', () => m.schliessen());
  $('#pw-btn', m.el).onclick = async () => {
    try { await api('api/auth.php?aktion=passwort', { body: { alt: $('#pw-alt', m.el)?.value ?? '', neu: $('#pw-neu', m.el).value } }); await ladeMe(); toast('Passwort gespeichert', 'ok'); m.schliessen(); }
    catch (e) { toast(e.message, 'fehler'); }
  };
  if ($('#md-trennen', m.el)) {
    $('#md-trennen', m.el).onclick = async () => {
      if (!confirm('MiData-Verbindung trennen? Danach meldest du dich nur noch mit Benutzername und Passwort an.')) return;
      try { await api('api/auth.php?aktion=midata_trennen', { body: {} }); await ladeMe(); toast('MiData getrennt', 'ok'); m.schliessen(); }
      catch (e) { toast(e.message, 'fehler'); }
    };
  }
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
  if (!S.me?.user) {
    if (teile[0] === 'registrieren' && S.me?.konfig?.registrierung) renderRegistrieren();
    else renderLogin();
    return;
  }
  if (S.meldung) { toast(S.meldung.text, S.meldung.art === 'ok' ? 'ok' : 'fehler', 7000); S.meldung = null; }
  if (!S.me.user.freigeschaltet) { renderWarten(); return; }
  try {
    if (teile[0] === 'plan' && teile[1]) await zeigePlan(Number(teile[1]), teile[2] || 'wochenplan');
    else if (teile[0] === 'rezepte' && teile[1]) await zeigeRezept(teile[1] === 'neu' ? null : Number(teile[1]), teile[2] === 'plan' ? Number(teile[3]) : null);
    else if (teile[0] === 'rezepte') await zeigeRezepte();
    else if (teile[0] === 'artikel') await zeigeArtikel();
    else if (teile[0] === 'preise') await zeigePreise();
    else if (teile[0] === 'preisimport') await zeigeImport(teile[1] || null);
    else if (teile[0] === 'sammler') await zeigeSammler();
    else if (teile[0] === 'org' && teile[1] === 'neu') await zeigeOrgNeu(ladeMe);
    else if (teile[0] === 'org') await zeigeOrg(teile[1] ? Number(teile[1]) : null, ladeMe);
    else if (teile[0] === 'admin' && istAdmin()) await zeigeAdmin(teile[1] || 'crawler');
    else await zeigeUebersicht();
  } catch (e) {
    app.innerHTML = `<div class="hinweis fehler">${esc(e.message)}</div><p><a href="#/">Zur Übersicht</a></p>`;
  }
}

// ======================================================================= Login
const LOGO = '<svg class="logo" viewBox="0 0 32 32"><rect width="32" height="32" rx="8" fill="currentColor"/><path d="M9 7v7a3 3 0 0 0 3 3v8M12 7v6M15 7v7a3 3 0 0 1-3 3" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round"/><path d="M22 25V7c-2.5 1-4 4-4 8h4" fill="none" stroke="#bbdec8" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

function meldungBox() {
  const m = S.meldung;
  S.meldung = null;
  return m ? `<div class="hinweis ${m.art === 'ok' ? 'ok' : 'fehler'}" style="text-align:left;margin-top:16px">${esc(m.text)}</div>` : '';
}

function renderLogin() {
  const k = S.me?.konfig || {};
  if (location.hash.replace(/^#\/?/, '') === 'registrieren') history.replaceState(null, '', '#/'); // Registrierung aus
  app.className = '';
  app.innerHTML = `<div class="login-wrap"><div class="karte">
    ${LOGO}
    <h1>${esc(k.app_name || 'Riko Menüplan')}</h1>
    <p class="unter">Menüplanung für Lager und Anlässe – Mahlzeiten, Rezepte und Mengen im Wochenplan.</p>
    ${meldungBox()}
    ${k.midata ? `<a class="btn primaer gross" style="width:100%;margin-top:22px" href="oauth/midata.php">Mit MiData anmelden</a>
      <div class="login-oder">oder mit Benutzername</div>` : ''}
    <form id="login-form" style="margin-top:${k.midata ? '0' : '22px'};text-align:left">
      <div class="feld"><label for="l-user">Benutzername</label><input class="eingabe" id="l-user" autocomplete="username" required ${k.midata ? '' : 'autofocus'}></div>
      <div class="feld"><label for="l-pw">Passwort</label><input class="eingabe" id="l-pw" type="password" autocomplete="current-password" required></div>
      <button class="btn ${k.midata ? '' : 'primaer'} gross" style="width:100%" type="submit">Anmelden</button>
    </form>
    <p class="unter" style="margin:16px 0 0">${k.registrierung ? 'Noch kein Konto? <a href="#/registrieren">Konto erstellen</a>' : 'Noch kein Konto? Ein Admin kann eines anlegen.'}
      ${k.midata_registrierung ? '<br>Mit MiData entsteht beim ersten Anmelden automatisch ein Konto.' : ''}</p>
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

function renderRegistrieren() {
  const k = S.me?.konfig || {};
  app.className = '';
  app.innerHTML = `<div class="login-wrap"><div class="karte">
    ${LOGO}
    <h1>Konto erstellen</h1>
    <p class="unter">Mit der Organisations-ID deiner Abteilung fragst du gleich an, ob du mitplanen darfst. Ohne ID kannst du danach selbst eine Organisation gründen.</p>
    ${k.midata ? `<a class="btn gross" style="width:100%;margin-top:18px" href="oauth/midata.php">${k.midata_registrierung ? 'Mit MiData registrieren' : 'Mit MiData anmelden'}</a>
      <div class="login-oder">oder mit Benutzername und Passwort</div>` : ''}
    <form id="reg-form" style="margin-top:${k.midata ? '0' : '22px'};text-align:left" autocomplete="on">
      <div class="feld"><label for="r-name">Name (Pfadiname oder Vor- und Nachname)</label><input class="eingabe" id="r-name" autocomplete="name" required maxlength="200" autofocus></div>
      <div class="feld"><label for="r-user">Benutzername</label><input class="eingabe" id="r-user" autocomplete="username" required minlength="2" maxlength="100" pattern="[A-Za-z0-9._@\\-]+">
        <div class="hilfe">Buchstaben, Ziffern und . _ @ - (ohne Leerzeichen)</div></div>
      <div class="feld"><label for="r-mail">E-Mail (optional)</label><input class="eingabe" id="r-mail" type="email" autocomplete="email" maxlength="255"></div>
      <div class="feld"><label for="r-pw">Passwort (min. 10 Zeichen)</label><input class="eingabe" id="r-pw" type="password" autocomplete="new-password" required minlength="10"></div>
      <div class="feld"><label for="r-pw2">Passwort wiederholen</label><input class="eingabe" id="r-pw2" type="password" autocomplete="new-password" required minlength="10"></div>
      <div class="feld"><label for="r-org">Organisations-ID (optional)</label><input class="eingabe" id="r-org" autocomplete="off" maxlength="20" placeholder="z.B. ABCD-2345">
        <div class="hilfe">Bekommst du von jemandem, der schon dabei ist. Die Admins der Organisation schalten dich dann frei.</div></div>
      <div class="feld" style="position:absolute;left:-5000px" aria-hidden="true"><label for="r-web">Website</label><input id="r-web" tabindex="-1" autocomplete="off"></div>
      <button class="btn primaer gross" style="width:100%" type="submit">Konto erstellen</button>
    </form>
    <p class="unter" style="margin:16px 0 0">Schon ein Konto? <a href="#/">Anmelden</a></p>
  </div></div>`;
  // Benutzername aus dem Namen vorschlagen, bis man ihn selbst ändert
  let eigenerName = false;
  $('#r-user').oninput = () => { eigenerName = true; };
  $('#r-name').oninput = () => {
    if (eigenerName) return;
    $('#r-user').value = $('#r-name').value.toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue')
      .normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '.').replace(/^\.+|\.+$/g, '').slice(0, 40);
  };
  $('#reg-form').onsubmit = async (e) => {
    e.preventDefault();
    if ($('#r-pw').value !== $('#r-pw2').value) { toast('Die Passwörter stimmen nicht überein', 'fehler'); return; }
    const btn = $('button[type=submit]', e.target);
    spinnerBtn(btn, true);
    try {
      await api('api/auth.php?aktion=registrieren', { body: {
        name: $('#r-name').value, username: $('#r-user').value, email: $('#r-mail').value, passwort: $('#r-pw').value, organisation: $('#r-org').value, website: $('#r-web').value,
      } });
      await ladeMe();
      history.replaceState(null, '', '#/');
      route();
    } catch (err) { toast(err.message, 'fehler'); spinnerBtn(btn, false); }
  };
}

/** Konto ohne Organisation: beitreten, Einladung annehmen oder gruenden */
async function renderWarten() {
  const u = S.me.user;
  app.className = '';
  app.innerHTML = `<div class="beitritt">
    <div class="beitritt-kopf">${LOGO}
      <h1>Willkommen, ${esc(u.name)}!</h1>
      <p>Dein Konto ist bereit. Zum Planen brauchst du noch eine Organisation, z.B. deine Abteilung. Ihre Admins können dich auch einladen, dein Benutzername ist <code>${esc(u.username)}</code>.</p>
      <div class="zeile-flex" style="justify-content:center"><button class="btn" id="w-pruefen">Nochmals prüfen</button><button class="btn" id="w-konto">Mein Konto</button></div>
    </div>
    <div id="w-beitritt"><div class="lade"><span class="spinner"></span></div></div>
  </div>`;
  const pruefen = async () => { await ladeMe(); route(); };
  $('#w-pruefen').onclick = async () => {
    await pruefen();
    toast(S.me.user?.freigeschaltet ? 'Du bist aufgenommen' : 'Noch nicht aufgenommen', S.me.user?.freigeschaltet ? 'ok' : '');
  };
  $('#w-konto').onclick = userMenu;
  try { await beitrittZeichnen($('#w-beitritt'), pruefen); }
  catch (e) { if ($('#w-beitritt')) $('#w-beitritt').innerHTML = `<div class="hinweis fehler">${esc(e.message)}</div>`; }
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
  const mehrereOrgs = new Set(plaene.map((p) => p.org_id)).size > 1 || (S.me.orgs || []).filter((o) => o.mitglied).length > 1;
  const karte = (p) => {
    const tage = dDiff(p.start_datum, p.end_datum) + 1;
    const laeuft = p.start_datum <= heute && p.end_datum >= heute;
    return `<a class="karte plan-karte" href="#/plan/${p.id}">
      <div class="zeile-flex">
        ${laeuft ? '<span class="pill laeuft">● läuft</span>' : ''}
        <span class="pill rolle-${esc(p.rolle)}">${esc(ROLLEN_TEXT[p.rolle] || 'Admin')}${p.mitglied ? '' : ' (Admin)'}</span>
        ${mehrereOrgs && p.org_name ? `<span class="pill">${esc(p.org_name)}</span>` : ''}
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
  let orgs = (S.me.orgs || []).filter((o) => o.mitglied);
  if (!orgs.length && istAdmin()) orgs = S.me.orgs || [];
  if (!orgs.length) { toast('Du gehörst zu keiner Organisation. Tritt zuerst einer bei oder gründe eine.', 'fehler', 7000); location.hash = '#/org/neu'; return; }
  modal({
    titel: 'Neuer Plan',
    inhalt: `
      ${orgs.length > 1 ? `<div class="feld"><label>Organisation</label><select class="eingabe" id="n-org">${orgs.map((o) => `<option value="${o.id}">${esc(o.name)}</option>`).join('')}</select></div>` : ''}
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
            org_id: $('#n-org', el) ? Number($('#n-org', el).value) : orgs[0].id, name: $('#n-name', el).value, start_datum: $('#n-start', el).value, end_datum: $('#n-ende', el).value,
            personen: $('#n-pers', el).value, beschreibung: $('#n-beschr', el).value, standard_kategorien: $('#n-kat', el).checked,
          } });
          location.hash = '#/plan/' + r.id;
        },
      },
    ],
  });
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
