// Organisation: Mitglieder, Rollen und Einstellungen (Org-Admins), Uebersicht fuer Mitglieder
import { S, app, $, $$, esc, api, modal, toast, bestaetigen, istAdmin, zeit, zeitraum } from './core.js';
import { shopsLaden } from './preise.js';
import { passwortErzeugen } from './admin.js';
import { beitrittZeichnen } from './beitritt.js';

const ROLLE_TEXT = { admin: 'Admin', mitglied: 'Mitglied' };

/** #/org/neu: weitere Organisation beitreten oder gruenden */
export async function zeigeOrgNeu(neuLaden) {
  app.className = '';
  app.innerHTML = '<div class="beitritt"><div class="b-kopf"><div><h1>Organisation beitreten oder gründen</h1></div></div><div id="o-beitritt"><div class="lade"><span class="spinner"></span></div></div></div>';
  await beitrittZeichnen($('#o-beitritt'), async (orgId) => {
    await neuLaden?.();
    if (orgId) location.hash = '#/org/' + orgId; else zeigeOrgNeu(neuLaden);
  });
}

/** #/org (Liste oder direkt die einzige) und #/org/<id> */
export async function zeigeOrg(id, neuLaden) {
  app.className = '';
  if (!id) {
    const orgs = S.me.orgs || [];
    if (orgs.length === 1 && !S.me.einladungen) { location.replace('#/org/' + orgs[0].id); return; }
    app.innerHTML = `<div class="b-kopf"><div><h1>Organisationen</h1><div class="unter">Organisationen, zu denen du gehörst</div></div><div class="aktionen"><a class="btn" href="#/org/neu">Beitreten oder gründen</a></div></div>
      ${S.me.einladungen ? `<div class="hinweis info beitritt-zeile"><div>Du hast ${S.me.einladungen === 1 ? 'eine Einladung' : S.me.einladungen + ' Einladungen'}.</div><div class="aktionen"><a class="btn klein" href="#/org/neu">Ansehen</a></div></div>` : ''}
      ${orgs.length ? `<div class="liste">${orgs.map((o) => `<a class="karte plan-karte" href="#/org/${o.id}"><div class="zeile-flex"><span class="pill rolle-${o.rolle === 'admin' ? 'manager' : 'mitglied'}">${esc(ROLLE_TEXT[o.rolle] || 'Systemadmin')}</span></div><div class="titel">${esc(o.name)}</div>${o.anfragen ? `<div class="unter">${o.anfragen} offene Anfrage${o.anfragen === 1 ? '' : 'n'}</div>` : ''}</a>`).join('')}</div>`
        : '<div class="karte leer"><p>Du gehörst noch zu keiner Organisation.</p></div>'}`;
    return;
  }
  app.innerHTML = '<div class="lade"><span class="spinner"></span></div>';
  const [d, shops] = await Promise.all([api(`api/org.php?aktion=laden&id=${id}`), shopsLaden()]);
  const admin = d.rolle === 'admin';
  const o = d.org;
  const migros = shops.find((s) => s.code === 'migros') || {};
  const ich = S.me.user.id;
  app.innerHTML = `
    <div class="b-kopf">
      <div>${istAdmin() ? '<div class="unter"><a href="#/admin/orgs">Admin › Organisationen</a> ›</div>' : ''}<h1>${esc(o.name)}</h1>
        <div class="unter">${admin ? 'Du bist Admin: Mitglieder aufnehmen, Konten anlegen, Rollen und Einstellungen.' : 'Mitglieder und Pläne der Organisation.'}</div></div>
      <div class="aktionen">${admin ? '<button class="btn" id="o-konto">+ Neues Konto</button><button class="btn primaer" id="o-mitglied">+ Mitglied hinzufügen</button>' : ''}</div>
    </div>
    <section class="karte pad org-id">
      <div><div class="unter">Organisations-ID</div><code id="o-kennung">${esc(o.kennung || '–')}</code></div>
      <button class="btn" id="o-kopieren">Kopieren</button>
      <p class="unter">Gib sie neuen Leuten weiter. Sie geben sie beim Registrieren an, danach ${admin ? 'nimmst du sie hier auf' : 'nimmt ein Admin sie auf'}.</p>
    </section>
    ${admin && d.anfragen.length ? `<section class="karte tabelle-scroll" style="margin-bottom:16px">
      <table class="admin-tabelle"><thead><tr><th>Anfragen und Einladungen</th><th>Benutzername</th><th>Seit</th><th></th></tr></thead>
      <tbody>${d.anfragen.map((a) => `<tr>
        <td>${a.status === 'offen' ? `<b>${esc(a.name)}</b>${a.email ? `<div class="unter">${esc(a.email)}</div>` : ''}${a.gruppen.length ? `<div class="unter">MiData: ${esc(a.gruppen.join(', '))}</div>` : ''}` : '<span class="pill">eingeladen</span>'}</td>
        <td><code>${esc(a.username)}</code></td><td>${esc(zeit(a.created_at))}</td>
        <td class="r nowrap">${a.status === 'offen' ? `<button class="btn klein primaer" data-ja="${a.user_id}">Aufnehmen</button> <button class="btn klein" data-nein="${a.user_id}">Ablehnen</button>` : `<button class="btn klein" data-nein="${a.user_id}">Zurückziehen</button>`}</td></tr>`).join('')}</tbody></table>
    </section>` : ''}
    ${admin ? `<section class="karte pad" style="margin-bottom:16px">
      <h2>Einstellungen</h2>
      <div class="raster-2">
        <div class="feld"><label>Name</label><input class="eingabe" id="o-name" value="${esc(o.name)}"></div>
        <div class="feld"><label>Standardladen für neue Pläne</label><select class="eingabe" id="o-laden"><option value="">Günstigster Laden</option>
          ${shops.map((s) => `<option value="${esc(s.code)}" ${o.laden === s.code ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select>
          <div class="hilfe">Gilt für Kosten und Bestellliste; jeder Plan kann es in seinen Einstellungen ändern.</div></div>
        <div class="feld"><label>Migros-Region (Genossenschaft)</label><select class="eingabe" id="o-region">
          <option value="">Standard: ${esc(migros.regionen?.[migros.standard_region] || migros.standard_region || '')}</option>
          ${Object.entries(migros.regionen || {}).map(([c, n]) => `<option value="${esc(c)}" ${o.migros_region === c ? 'selected' : ''}>${esc(n)}</option>`).join('')}</select>
          <div class="hilfe">Sortiment und regionale Preise der Migros für alle Pläne des Vereins; ein Plan kann eine eigene Region wählen.</div></div>
      </div>
      <div class="zeile-flex"><button class="btn primaer" id="o-speichern">Speichern</button><span class="spacer"></span>
        ${istAdmin() ? '<button class="btn gefahr" id="o-loeschen">Organisation löschen</button>' : ''}</div>
    </section>
    ${S.me.konfig.midata || d.midata.gruppen.length ? `<section class="karte pad" style="margin-bottom:16px">
      <h2>MiData-Gruppen</h2>
      <p class="unter">Wer in einer verknüpften Gruppe ist und sich über MiData anmeldet, gehört automatisch zu dieser Organisation (als Mitglied). Gruppen wie «Wölfe» oder «Pfadi» zählen einzeln, nicht über die Abteilung.</p>
      ${d.midata.gruppen.map((g) => `<div class="zeile-flex org-wahl"><span style="flex:1">${esc(g.name || 'Gruppe')} <span class="unter">(${g.id})</span></span><button class="btn klein" data-md-weg="${g.id}">Lösen</button></div>`).join('') || '<p>Noch keine Gruppe verknüpft.</p>'}
      ${d.midata.vorschlaege.length ? `<h3>Vorschläge</h3>${d.midata.vorschlaege.map((g) => `<div class="zeile-flex org-wahl"><span style="flex:1">${esc(g.name || 'Gruppe')} <span class="unter">(${g.id})</span></span><button class="btn klein" data-md-neu="${g.id}">Verknüpfen</button></div>`).join('')}` : '<p class="unter">Vorschläge erscheinen hier, sobald du oder ein Mitglied, das selbst beigetreten ist, sich über MiData anmeldet und dort eine Gruppe leitet.</p>'}
      ${istAdmin() ? '<div class="feld" style="margin-top:12px"><label for="o-md-id">Gruppen-ID aus MiData (nur Systemadmins)</label><div class="zeile-flex"><input class="eingabe" id="o-md-id" inputmode="numeric" placeholder="Zahl aus der Adresse, z.B. db.scout.ch/groups/123" style="flex:1;min-width:140px"><button class="btn" id="o-md-btn">Verknüpfen</button></div></div>' : ''}
    </section>` : ''}` : ''}
    <section class="karte tabelle-scroll" style="margin-bottom:16px">
      <table class="admin-tabelle"><thead><tr><th>Name</th><th>Benutzername</th><th>Rolle</th>${admin ? '<th>Pläne</th><th>Letzter Login</th><th></th>' : ''}</tr></thead>
      <tbody>${d.mitglieder.map((m) => `<tr class="${m.aktiv === false ? 'inaktiv' : ''}">
        <td>${esc(m.name)}${m.email ? `<div class="unter">${esc(m.email)}</div>` : ''}</td>
        <td><code>${esc(m.username)}</code></td>
        <td>${admin ? `<select class="eingabe" data-rolle="${m.user_id}" style="width:auto">${Object.entries(ROLLE_TEXT).map(([r, t]) => `<option value="${r}" ${m.rolle === r ? 'selected' : ''}>${t}</option>`).join('')}</select>` : esc(ROLLE_TEXT[m.rolle])}
          ${m.systemadmin ? ' <span class="pill rolle-manager">Systemadmin</span>' : ''}${m.aktiv === false ? ' <span class="pill warn">deaktiviert</span>' : ''}</td>
        ${admin ? `<td>${m.plaene}</td><td>${m.last_login ? esc(zeit(m.last_login)) : '–'}</td>
          <td class="r nowrap">${m.user_id !== ich ? `<button class="btn klein" data-konto="${m.user_id}">Konto</button> <button class="btn klein" data-weg="${m.user_id}">Entfernen</button>` : '<span class="unter">du</span>'}</td>` : ''}
      </tr>`).join('')}</tbody></table>
    </section>
    <h3 class="abschnitt-titel">Pläne der Organisation</h3>
    ${d.plaene.length ? `<div class="karte tabelle-scroll"><table class="admin-tabelle"><tbody>${d.plaene.map((p) => `<tr><td><a href="#/plan/${p.id}">${esc(p.name)}</a></td><td class="unter">${esc(zeitraum(p.start_datum, p.end_datum))}</td></tr>`).join('')}</tbody></table></div>` : '<p class="unter">Noch keine Pläne.</p>'}`;

  const nachher = async () => { await neuLaden?.(); zeigeOrg(id, neuLaden); };
  $('#o-kopieren').onclick = async () => {
    try { await navigator.clipboard.writeText(o.kennung); toast('Organisations-ID kopiert', 'ok'); }
    catch { getSelection().selectAllChildren($('#o-kennung')); toast('Bitte von Hand kopieren (Ctrl+C)'); }
  };
  if (!admin) return;

  const senden = async (aktion, body, text) => {
    try { const r = await api(`api/org.php?aktion=${aktion}&id=${id}`, { body }); toast(text(r), 'ok'); } catch (e) { toast(e.message, 'fehler', 7000); }
    nachher();
  };
  const verknuepfen = (gid) => senden('midata_gruppe', { gruppe_id: gid }, (r) => 'Gruppe verknüpft' + (r.aufgenommen ? `, ${r.aufgenommen} Person${r.aufgenommen === 1 ? '' : 'en'} aufgenommen` : ''));
  $$('[data-ja]').forEach((b) => { b.onclick = () => senden('entscheiden', { user_id: Number(b.dataset.ja), annehmen: true }, () => 'Aufgenommen'); });
  $$('[data-nein]').forEach((b) => { b.onclick = () => senden('entscheiden', { user_id: Number(b.dataset.nein), annehmen: false }, () => 'Erledigt'); });
  $$('[data-md-neu]').forEach((b) => { b.onclick = () => verknuepfen(Number(b.dataset.mdNeu)); });
  $$('[data-md-weg]').forEach((b) => { b.onclick = () => senden('midata_gruppe', { gruppe_id: Number(b.dataset.mdWeg), loesen: true }, () => 'Verknüpfung gelöst, die Mitglieder bleiben'); });
  if ($('#o-md-btn')) $('#o-md-btn').onclick = () => verknuepfen($('#o-md-id').value.trim());

  $('#o-speichern').onclick = async () => {
    try { await api(`api/org.php?aktion=speichern&id=${id}`, { body: { name: $('#o-name').value, laden: $('#o-laden').value, migros_region: $('#o-region').value } }); toast('Gespeichert', 'ok'); nachher(); }
    catch (e) { toast(e.message, 'fehler'); }
  };
  if ($('#o-loeschen')) {
    $('#o-loeschen').onclick = async () => {
      if (!(await bestaetigen('Organisation löschen', `«${esc(o.name)}» löschen? Die Mitgliedschaften gehen verloren, die Konten bleiben. Geht nur ohne Pläne.`, 'Löschen', 'gefahr'))) return;
      try { await api(`api/org.php?aktion=loeschen&id=${id}`, { body: {} }); toast('Organisation gelöscht'); await neuLaden?.(); location.hash = '#/admin/orgs'; }
      catch (e) { toast(e.message, 'fehler', 7000); }
    };
  }
  $$('[data-rolle]').forEach((sel) => {
    sel.onchange = async () => {
      try { await api(`api/org.php?aktion=mitglied&id=${id}`, { body: { user_id: Number(sel.dataset.rolle), rolle: sel.value } }); toast('Rolle geändert', 'ok'); nachher(); }
      catch (e) { toast(e.message, 'fehler', 6000); nachher(); }
    };
  });
  $$('[data-weg]').forEach((b) => {
    b.onclick = async () => {
      const m = d.mitglieder.find((x) => x.user_id === Number(b.dataset.weg));
      if (!(await bestaetigen('Mitglied entfernen', `«${esc(m.name)}» aus der Organisation entfernen? Auch über MiData kommt die Person danach nicht mehr automatisch dazu. Das Konto bleibt bestehen, ebenso Mitgliedschaften in einzelnen Plänen.`, 'Entfernen', 'gefahr'))) return;
      try { await api(`api/org.php?aktion=mitglied_entfernen&id=${id}`, { body: { user_id: m.user_id } }); nachher(); }
      catch (e) { toast(e.message, 'fehler', 6000); }
    };
  });
  $$('[data-konto]').forEach((b) => { b.onclick = () => kontoDialog(id, d.mitglieder.find((x) => x.user_id === Number(b.dataset.konto))).then((r) => r && nachher()); });
  $('#o-mitglied').onclick = async () => {
    const r = await modal({
      titel: 'Mitglied hinzufügen',
      inhalt: `<div class="feld"><label>Benutzername eines bestehenden Kontos</label><input class="eingabe" id="om-user" autocomplete="off" autofocus></div>
        <div class="feld"><label>Rolle</label><select class="eingabe" id="om-rolle"><option value="mitglied">Mitglied</option><option value="admin">Admin</option></select></div>
        <p class="unter">${istAdmin() ? 'Als Systemadmin nimmst du die Person direkt auf.' : 'Die Person bekommt eine Einladung und sieht sie, sobald sie sich anmeldet.'} Neue Leute registrieren sich am einfachsten selbst mit der Organisations-ID.</p>`,
      knoepfe: [{ text: 'Abbrechen', wert: null }, { text: 'Hinzufügen', klasse: 'primaer', aktion: async (el) => api(`api/org.php?aktion=mitglied&id=${id}`, { body: { username: $('#om-user', el).value, rolle: $('#om-rolle', el).value } }) }],
    }).versprechen;
    if (r) { toast(r.eingeladen ? 'Eingeladen' : 'Mitglied hinzugefügt', 'ok'); nachher(); }
  };
  $('#o-konto').onclick = async () => {
    const m = modal({
      titel: 'Neues Konto',
      inhalt: `<div class="raster-2">
          <div class="feld"><label>Name</label><input class="eingabe" id="ok-name" autofocus></div>
          <div class="feld"><label>Benutzername</label><input class="eingabe" id="ok-user" autocomplete="off"></div></div>
        <div class="feld"><label>E-Mail (optional)</label><input class="eingabe" id="ok-mail" type="email"></div>
        <div class="feld"><label>Passwort (min. 10 Zeichen)</label><div class="zeile-flex"><input class="eingabe" id="ok-pw" type="text" autocomplete="new-password" style="flex:1"><button class="btn" id="ok-gen" type="button">Erzeugen</button></div>
          <div class="hilfe">Gib das Passwort der Person weiter. Sie kann es danach selbst ändern.</div></div>
        <div class="feld"><label>Rolle</label><select class="eingabe" id="ok-rolle"><option value="mitglied">Mitglied</option><option value="admin">Admin</option></select></div>`,
      knoepfe: [{ text: 'Abbrechen', wert: null }, { text: 'Anlegen', klasse: 'primaer', aktion: async (el) => api(`api/org.php?aktion=konto_neu&id=${id}`, { body: {
        name: $('#ok-name', el).value, username: $('#ok-user', el).value, email: $('#ok-mail', el).value, passwort: $('#ok-pw', el).value, rolle: $('#ok-rolle', el).value,
      } }) }],
    });
    $('#ok-gen', m.el).onclick = () => { $('#ok-pw', m.el).value = passwortErzeugen(); };
    if (await m.versprechen) { toast('Konto angelegt', 'ok'); nachher(); }
  };
}

function kontoDialog(orgId, m) {
  const dlg = modal({
    titel: esc(m.name),
    inhalt: !m.verwaltbar
      ? `<p class="unter">${m.systemadmin ? 'Dieses Konto ist Systemadmin.' : m.andere_orgs > 0 ? 'Dieses Konto gehört auch zu einer anderen Organisation.' : 'Dieses Konto wurde nicht in deiner Organisation angelegt (z.B. selbst registriert oder über MiData).'}
        Name und Passwort ändert die Person selbst im Benutzermenü. Hat sie das Passwort vergessen, hilft ein Systemadmin.</p>`
      : `<div class="feld"><label>Name</label><input class="eingabe" id="kd-name" value="${esc(m.name)}"></div>
        <div class="feld"><label>Neues Passwort (leer = unverändert)</label><div class="zeile-flex"><input class="eingabe" id="kd-pw" type="text" autocomplete="new-password" style="flex:1"><button class="btn" id="kd-gen" type="button">Erzeugen</button></div></div>
        <label class="check"><input type="checkbox" id="kd-aktiv" ${m.aktiv ? 'checked' : ''}> Konto aktiv (deaktivierte Konten können sich nicht anmelden)</label>`,
    knoepfe: !m.verwaltbar ? [{ text: 'Schliessen', wert: null }] : [
      { text: 'Abbrechen', wert: null },
      { text: 'Speichern', klasse: 'primaer', aktion: async (el) => api(`api/org.php?aktion=konto&id=${orgId}`, { body: { user_id: m.user_id, name: $('#kd-name', el).value, passwort: $('#kd-pw', el).value, aktiv: $('#kd-aktiv', el).checked } }) },
    ],
  });
  if ($('#kd-gen', dlg.el)) $('#kd-gen', dlg.el).onclick = () => { $('#kd-pw', dlg.el).value = passwortErzeugen(); };
  return dlg.versprechen;
}
