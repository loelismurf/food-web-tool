// Rezepte (Liste + Editor) und Artikelverwaltung
import { S, app, $, $$, esc, api, modal, toast, bestaetigen, spinnerBtn, istAdmin, zeit, debounce, artikelAutocomplete, einheitenDatalist, autocomplete } from './core.js';
import { mengeSkaliert, mengeText, zahlLesen } from './mengen.js';
import { webRezeptDialog } from './import.js';
import { preisBadges, artikelZuordnenDialog, chf, planShops, planShopsText, shopsLaden } from './preise.js';

// ======================================================================= Liste
export async function zeigeRezepte() {
  app.className = '';
  let q = '';
  try { q = sessionStorage.getItem('rezepte-q') || ''; } catch { /* egal */ }
  app.innerHTML = `
    <div class="b-kopf">
      <div><h1>Rezepte</h1><div class="unter">Gemeinsame Rezeptsammlung für alle Pläne. Mengen gelten für die angegebene Portionenzahl.</div></div>
      <div class="aktionen"><button class="btn" id="r-web" title="Betty Bossi, Fooby, Swissmilk, Schweizer Brot">Aus dem Web importieren …</button><a class="btn primaer" href="#/rezepte/neu">+ Neues Rezept</a></div>
    </div>
    <input class="eingabe suche" id="r-suche" placeholder="Suchen nach Name, Stichwort oder Zutat …" value="${esc(q)}">
    <div id="r-liste" style="margin-top:14px"><div class="lade"><span class="spinner"></span></div></div>`;
  const laden = async () => {
    q = $('#r-suche').value.trim();
    try { sessionStorage.setItem('rezepte-q', q); } catch { /* egal */ }
    const { rezepte } = await api('api/rezepte.php?aktion=liste&q=' + encodeURIComponent(q));
    const ziel = $('#r-liste');
    if (!ziel) return;
    ziel.innerHTML = rezepte.length ? `<div class="karte"><table class="admin-tabelle rezept-tabelle">
      <thead><tr><th>Rezept</th><th class="r">Portionen</th><th class="r">Zutaten</th><th class="r">Eingeplant</th><th>Geändert</th></tr></thead>
      <tbody>${rezepte.map((r) => `<tr data-href="#/rezepte/${r.id}">
        <td><a href="#/rezepte/${r.id}"><b>${esc(r.name)}</b></a>${r.tags ? `<div class="tags">${r.tags.split(',').map((t) => t.trim()).filter(Boolean).map((t) => `<span class="pill">${esc(t)}</span>`).join(' ')}</div>` : ''}</td>
        <td class="r">${r.portionen}</td><td class="r">${r.zutaten}</td><td class="r">${r.verwendet ? r.verwendet + '×' : '–'}</td>
        <td class="unter">${esc(zeit(r.updated_at))}</td></tr>`).join('')}</tbody></table></div>`
      : `<div class="karte leer">${q ? `Nichts gefunden. <button class="btn link" id="r-web-q">«${esc(q)}» im Web suchen</button>` : 'Noch keine Rezepte. <a href="#/rezepte/neu">Erstes Rezept anlegen</a> oder <button class="btn link" id="r-web-q">aus dem Web importieren</button>'}</div>`;
    $$('tr[data-href]', ziel).forEach((tr) => { tr.onclick = (e) => { if (!e.target.closest('a')) location.hash = tr.dataset.href; }; });
    if ($('#r-web-q', ziel)) $('#r-web-q', ziel).onclick = () => webImport(q);
  };
  const webImport = (start = '') => webRezeptDialog({ q: start, beiGespeichert: (r) => { location.hash = '#/rezepte/' + r.id; } });
  $('#r-web').onclick = () => webImport($('#r-suche').value.trim());
  $('#r-suche').oninput = debounce(laden, 250);
  await laden();
}

// ======================================================================= Editor
/** planId: Rezept aus einem Plan geoeffnet (#/rezepte/<id>/plan/<planId>) -> Preise nur aus den Laeden des Plans */
export async function zeigeRezept(id, planId = null) {
  app.className = '';
  app.innerHTML = '<div class="lade"><span class="spinner"></span></div>';
  const geladen = id ? await api('api/rezepte.php?aktion=laden&id=' + id + (planId ? '&plan=' + planId : '')) : null;
  const r = geladen ? geladen.rezept
    : { id: null, name: '', portionen: 10, zubereitung: '', quelle: '', tags: '', zutaten: [], verwendet: 0 };
  const plan = geladen?.plan || null;
  if (plan) await shopsLaden(); // Namen der Laeden fuer den Hinweis
  const nurShops = planShops(plan);
  const darfLoeschen = r.id && (istAdmin() || r.erstellt_von === S.me.user.id);

  const zutatZeile = (z = {}) => `<div class="zeile zut-zeile">
    <span class="griff" title="Ziehen zum Sortieren" draggable="true">⋮⋮</span>
    <input class="eingabe r" data-f="menge" value="${z.menge ?? ''}" placeholder="Menge" inputmode="decimal">
    <input class="eingabe" data-f="einheit" value="${esc(z.einheit || '')}" placeholder="Einheit" list="dl-einheiten">
    <input class="eingabe" data-f="name" value="${esc(z.name || '')}" placeholder="Zutat">
    <input class="eingabe" data-f="notiz" value="${esc(z.notiz || '')}" placeholder="Notiz, z.B. gehackt">
    <span class="skaliert r"></span>
    <button class="preis-badge" hidden tabindex="-1"></button>
    <button class="mini" data-weg title="Entfernen" tabindex="-1">×</button>
  </div>`;

  app.innerHTML = `
    ${einheitenDatalist()}
    <div class="b-kopf">
      <div><div class="unter"><a href="#/rezepte">Rezepte</a> ›</div><h1>${r.id ? esc(r.name) : 'Neues Rezept'}</h1>
        ${r.id ? `<div class="unter">${r.verwendet ? `in ${r.verwendet} Einträgen eingeplant · ` : ''}zuletzt geändert ${esc(zeit(r.updated_at))}${r.geaendert_name ? ' von ' + esc(r.geaendert_name) : ''}</div>` : ''}</div>
      <div class="aktionen">
        ${r.id ? '<button class="btn" id="z-kopie">Kopieren</button>' : ''}
        ${darfLoeschen ? '<button class="btn gefahr" id="z-loeschen">Löschen</button>' : ''}
        <button class="btn primaer" id="z-speichern">Speichern</button>
      </div>
    </div>
    <div class="rezept-raster">
      <section class="karte pad">
        <div class="feld"><label>Name</label><input class="eingabe" id="z-name" value="${esc(r.name)}" placeholder="z.B. Älplermagronen"></div>
        <div class="raster-2">
          <div class="feld"><label>Mengen gelten für (Portionen)</label><input class="eingabe" type="number" min="1" id="z-portionen" value="${r.portionen}"></div>
          <div class="feld"><label>Stichworte (kommagetrennt)</label><input class="eingabe" id="z-tags" value="${esc(r.tags || '')}" placeholder="vegi, Feuer, schnell"></div>
        </div>
        <div class="abschnitt-kopf"><h3>Zutaten</h3>
          <label class="unter">Vorschau für <input class="eingabe r klein-zahl" type="number" min="1" id="z-vorschau" placeholder="—"> Personen</label></div>
        <div id="z-zutaten">${(r.zutaten.length ? r.zutaten : [{}, {}, {}]).map(zutatZeile).join('')}</div>
        <button class="btn klein" id="z-neu" style="margin-top:8px">+ Zutat</button>
        <div class="rezept-kosten unter" id="z-kosten"></div>
        ${plan ? `<div class="hinweis info" style="margin-top:10px">Preise für den Plan «${esc(plan.name)}»${nurShops ? `: nur <b>${esc(planShopsText(plan))}</b>` : ''} (<a href="#/plan/${plan.id}/einstellungen">Läden ändern</a> · <a href="#/rezepte/${r.id}">alle Läden zeigen</a>)</div>` : ''}
        <p class="unter" style="margin-bottom:0">Tipp: Enter in der letzten Zeile fügt eine neue hinzu. Neue Zutaten werden automatisch als Artikel angelegt. «CHF» zeigt, ob ein Produkt mit Preis zugeordnet ist (Klick = zuordnen).</p>
      </section>
      <section class="karte pad">
        <div class="feld"><label>Zubereitung</label><textarea class="eingabe" id="z-zubereitung" rows="14" placeholder="1. Wasser aufsetzen …">${esc(r.zubereitung || '')}</textarea></div>
        <div class="feld"><label>Quelle (optional)</label><input class="eingabe" id="z-quelle" value="${esc(r.quelle || '')}" placeholder="Buch, Link …"></div>
      </section>
    </div>`;

  const liste = $('#z-zutaten');
  const markieren = () => { S.dirty = true; };
  const vorschau = () => {
    const pers = Number($('#z-vorschau').value) || 0;
    const portionen = Number($('#z-portionen').value) || 1;
    $$('.zut-zeile', liste).forEach((z) => {
      const m = zahlLesen($('[data-f=menge]', z).value);
      $('.skaliert', z).textContent = pers && m !== null && !Number.isNaN(m) ? '→ ' + mengeText(mengeSkaliert(m, pers, portionen), $('[data-f=einheit]', z).value.trim()) : '';
    });
  };
  const badges = debounce(() => preisBadges(liste, '.zut-zeile', plan).then(kostenZeigen), 400);
  const kostenZeigen = async () => {
    if (!r.id || S.dirty) { $('#z-kosten').textContent = ''; return; }
    try {
      const k = await api('api/preise.php?aktion=rezept_kosten&id=' + r.id + (plan ? '&plan=' + plan.id : ''));
      $('#z-kosten').innerHTML = k.kosten > 0 || k.fehlend
        ? `Kosten ca. <b>CHF ${chf(k.kosten)}</b> für ${k.portionen} Portionen (CHF ${chf(k.pro_portion)} pro Portion, ${nurShops ? 'günstigster Laden des Plans' : 'günstigster Laden'})${k.fehlend ? ` · ${k.fehlend} Zutat(en) ohne Preis` : ''}`
        : '';
    } catch { /* ohne Kosten */ }
  };
  const zeileVerdrahten = (z) => {
    artikelAutocomplete($('[data-f=name]', z), $('[data-f=einheit]', z));
    $('[data-f=name]', z).addEventListener('change', badges);
    $('[data-weg]', z).onclick = () => { z.remove(); markieren(); };
    $$('input', z).forEach((i) => i.addEventListener('input', () => { markieren(); vorschau(); }));
    $('[data-f=notiz]', z).addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && z === $$('.zut-zeile', liste).pop()) { e.preventDefault(); neueZeile(); }
    });
  };
  const neueZeile = () => {
    liste.insertAdjacentHTML('beforeend', zutatZeile());
    const z = $$('.zut-zeile', liste).pop();
    zeileVerdrahten(z);
    $('[data-f=menge]', z).focus();
  };
  $$('.zut-zeile', liste).forEach(zeileVerdrahten);
  badges();
  $('#z-neu').onclick = neueZeile;
  $$('input, textarea', app).forEach((i) => { if (!i.closest('.zut-zeile') && i.id !== 'z-vorschau') i.addEventListener('input', markieren); });
  $('#z-vorschau').oninput = vorschau;
  $('#z-portionen').addEventListener('input', vorschau);

  // Sortieren per Drag & Drop am Griff
  let gezogen = null;
  liste.addEventListener('dragstart', (e) => { const g = e.target.closest('.griff'); if (!g) return; gezogen = g.closest('.zut-zeile'); e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', ''); gezogen.classList.add('zieht'); });
  liste.addEventListener('dragover', (e) => {
    if (!gezogen) return;
    e.preventDefault();
    const ziel = e.target.closest('.zut-zeile');
    if (!ziel || ziel === gezogen) return;
    const r2 = ziel.getBoundingClientRect();
    liste.insertBefore(gezogen, e.clientY < r2.top + r2.height / 2 ? ziel : ziel.nextSibling);
  });
  liste.addEventListener('dragend', () => { if (gezogen) { gezogen.classList.remove('zieht'); gezogen = null; markieren(); } });

  const speichern = async () => {
    const btn = $('#z-speichern');
    const zutaten = $$('.zut-zeile', liste).map((z) => ({
      name: $('[data-f=name]', z).value.trim(), menge: $('[data-f=menge]', z).value.trim(),
      einheit: $('[data-f=einheit]', z).value.trim(), notiz: $('[data-f=notiz]', z).value.trim(),
    })).filter((z) => z.name !== '' || z.menge !== '');
    const ohneName = zutaten.find((z) => z.name === '');
    if (ohneName) { toast('Bei einer Zutat fehlt der Name', 'fehler'); return; }
    spinnerBtn(btn, true);
    try {
      const res = await api('api/rezepte.php?aktion=speichern', { body: {
        id: r.id, version: r.version, name: $('#z-name').value, portionen: $('#z-portionen').value, tags: $('#z-tags').value,
        zubereitung: $('#z-zubereitung').value, quelle: $('#z-quelle').value, zutaten,
      } });
      S.dirty = false;
      toast('Rezept gespeichert', 'ok');
      if (!r.id) location.hash = '#/rezepte/' + res.rezept.id; else zeigeRezept(res.rezept.id, plan?.id || null);
    } catch (e) {
      toast(e.message, 'fehler', 7000);
      spinnerBtn(btn, false);
    }
  };
  $('#z-speichern').onclick = speichern;
  app.onkeydown = (e) => { if ((e.ctrlKey || e.metaKey) && e.key === 's' && $('#z-speichern')) { e.preventDefault(); speichern(); } };
  if ($('#z-kopie')) {
    $('#z-kopie').onclick = async () => {
      if (S.dirty) { toast('Bitte zuerst speichern', 'fehler'); return; }
      const res = await api('api/rezepte.php?aktion=kopieren', { body: { id: r.id } });
      toast('Kopie erstellt', 'ok');
      location.hash = '#/rezepte/' + res.rezept.id;
    };
  }
  if ($('#z-loeschen')) {
    $('#z-loeschen').onclick = async () => {
      if (!(await bestaetigen('Rezept löschen', `«${esc(r.name)}» endgültig löschen?`, 'Löschen', 'gefahr'))) return;
      try { await api('api/rezepte.php?aktion=loeschen', { body: { id: r.id } }); S.dirty = false; toast('Rezept gelöscht'); location.hash = '#/rezepte'; }
      catch (e) { toast(e.message, 'fehler', 7000); }
    };
  }
  if (!r.id) $('#z-name').focus();
}

// ======================================================================= Artikel
export async function zeigeArtikel() {
  app.className = '';
  app.innerHTML = '<div class="lade"><span class="spinner"></span></div>';
  let { artikel } = await api('api/rezepte.php?aktion=artikel_liste');
  const abteilungen = S.me.konfig.abteilungen;
  app.innerHTML = `
    ${einheitenDatalist()}
    <div class="b-kopf">
      <div><h1>Artikel</h1><div class="unter">Zutaten und Verbrauchsmaterial. Die Abteilung braucht die spätere Einkaufsliste zum Gruppieren.</div></div>
      <div class="aktionen"><button class="btn primaer" id="a-neu">+ Artikel</button></div>
    </div>
    <div class="zeile-flex" style="margin-bottom:14px">
      <input class="eingabe suche" id="a-suche" placeholder="Filtern …" style="flex:1">
      <select class="eingabe" id="a-filter" style="width:auto"><option value="">Alle Abteilungen</option><option value="-">Ohne Abteilung</option>${abteilungen.map((a) => `<option>${esc(a)}</option>`).join('')}</select>
    </div>
    <div class="karte tabelle-scroll"><table class="admin-tabelle artikel-tabelle">
      <thead><tr><th>Name</th><th>Einheit</th><th>Abteilung</th><th class="r">Verwendet</th><th>Produkte</th><th></th></tr></thead>
      <tbody id="a-body"></tbody></table></div>`;

  const rendern = () => {
    const q = $('#a-suche').value.trim().toLowerCase();
    const f = $('#a-filter').value;
    const sicht = artikel.filter((a) => (!q || a.name.toLowerCase().includes(q)) && (!f || (f === '-' ? !a.abteilung : a.abteilung === f)));
    $('#a-body').innerHTML = sicht.length ? sicht.map((a) => `<tr data-id="${a.id}">
      <td><input class="eingabe" data-f="name" value="${esc(a.name)}"></td>
      <td><input class="eingabe einheit" data-f="einheit" value="${esc(a.einheit)}" list="dl-einheiten"></td>
      <td><select class="eingabe" data-f="abteilung"><option value="">–</option>${abteilungen.map((x) => `<option ${x === a.abteilung ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select></td>
      <td class="r">${a.verwendet || '–'}</td>
      <td><button class="preis-badge ${a.zuordnungen ? 'ok' : 'fehlt'}" data-zuordnen title="Produkte der Läden zuordnen">${a.zuordnungen ? a.zuordnungen + ' Prod.' : 'CHF ?'}</button></td>
      <td class="r nowrap"><button class="btn klein" data-merge title="Mit anderem Artikel zusammenführen">Zusammenführen</button> <button class="mini" data-weg title="Löschen">×</button></td>
    </tr>`).join('') : '<tr><td colspan="6" class="leer">Keine Artikel.</td></tr>';
  };
  rendern();
  $('#a-suche').oninput = rendern;
  $('#a-filter').onchange = rendern;

  const tbody = $('#a-body');
  tbody.addEventListener('change', async (e) => {
    const tr = e.target.closest('tr[data-id]');
    if (!tr) return;
    const a = artikel.find((x) => x.id === Number(tr.dataset.id));
    const neu = { id: a.id, name: $('[data-f=name]', tr).value, einheit: $('[data-f=einheit]', tr).value, abteilung: $('[data-f=abteilung]', tr).value };
    try {
      const r = await api('api/rezepte.php?aktion=artikel_speichern', { body: neu });
      Object.assign(a, r.artikel);
      tr.classList.add('gespeichert');
      setTimeout(() => tr.classList.remove('gespeichert'), 900);
    } catch (err) {
      toast(err.message, 'fehler', 6000);
      $('[data-f=name]', tr).value = a.name;
    }
  });
  tbody.addEventListener('click', async (e) => {
    const tr = e.target.closest('tr[data-id]');
    if (!tr) return;
    const a = artikel.find((x) => x.id === Number(tr.dataset.id));
    if (e.target.closest('[data-weg]')) {
      if (!(await bestaetigen('Artikel löschen', `«${esc(a.name)}» löschen?`, 'Löschen', 'gefahr'))) return;
      try { await api('api/rezepte.php?aktion=artikel_loeschen', { body: { id: a.id } }); artikel = artikel.filter((x) => x.id !== a.id); rendern(); }
      catch (err) { toast(err.message, 'fehler', 6000); }
    }
    if (e.target.closest('[data-merge]')) zusammenfuehren(a);
    if (e.target.closest('[data-zuordnen]')) {
      await artikelZuordnenDialog({ id: a.id, name: a.name });
      const r = await api('api/rezepte.php?aktion=artikel_liste');
      artikel = r.artikel;
      rendern();
    }
  });

  function zusammenfuehren(a) {
    let ziel = null;
    const m = modal({
      titel: 'Artikel zusammenführen',
      inhalt: `<p>Alle Verwendungen von <b>${esc(a.name)}</b> (${a.verwendet}×) gehen auf den gewählten Artikel über. «${esc(a.name)}» wird danach gelöscht.</p>
        <div class="feld"><label>Zusammenführen mit</label><input class="eingabe" id="mg-ziel" placeholder="Artikel suchen …"></div>
        <p class="unter">Achtung: Mengen und Einheiten in den Rezepten bleiben unverändert.</p>`,
      knoepfe: [
        { text: 'Abbrechen', wert: null },
        { text: 'Zusammenführen', klasse: 'primaer', aktion: async () => {
          if (!ziel) { toast('Bitte einen Artikel aus der Liste wählen', 'fehler'); return false; }
          await api('api/rezepte.php?aktion=artikel_zusammenfuehren', { body: { von: a.id, nach: ziel.id } });
          toast(`«${a.name}» → «${ziel.name}»`, 'ok');
          zeigeArtikel();
        } },
      ],
    });
    autocomplete($('#mg-ziel', m.el), async (q) => {
      const r = await api('api/rezepte.php?aktion=artikel_suche&q=' + encodeURIComponent(q));
      return r.artikel.filter((x) => x.id !== a.id).map((x) => ({ ...x, label: esc(x.name) }));
    }, (x) => { ziel = x; $('#mg-ziel', m.el).value = x.name; });
  }

  $('#a-neu').onclick = () => {
    modal({
      titel: 'Neuer Artikel',
      inhalt: `<div class="feld"><label>Name</label><input class="eingabe" id="an-name"></div>
        <div class="raster-2"><div class="feld"><label>Einheit</label><input class="eingabe" id="an-einheit" list="dl-einheiten"></div>
        <div class="feld"><label>Abteilung</label><select class="eingabe" id="an-abt"><option value="">–</option>${abteilungen.map((x) => `<option>${esc(x)}</option>`).join('')}</select></div></div>`,
      knoepfe: [
        { text: 'Abbrechen', wert: null },
        { text: 'Anlegen', klasse: 'primaer', aktion: async (el) => {
          const r = await api('api/rezepte.php?aktion=artikel_speichern', { body: { name: $('#an-name', el).value, einheit: $('#an-einheit', el).value, abteilung: $('#an-abt', el).value } });
          artikel.push({ ...r.artikel, verwendet: 0 });
          artikel.sort((x, y) => x.name.localeCompare(y.name, 'de'));
          rendern();
        } },
      ],
    });
  };
}
