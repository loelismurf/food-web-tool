// Planansicht: Wochenplan (Kalender), Einstellungen, Export
//
// Aufbau wie der eCamp-"Picasso": Tage als Spalten. Statt eines Zeitrasters gibt es pro Plan
// konfigurierbare Zeilen (Mahlzeiten + "Diverses"). Eintraege lassen sich per Drag & Drop
// verschieben (Ctrl/Alt = kopieren). Auf schmalen Bildschirmen: Liste pro Tag.
import {
  S, app, $, $$, esc, api, modal, toast, bestaetigen, spinnerBtn, klon, ncAktiv, ncVerbunden,
  dPlus, dParse, dDiff, datum, datumKurz, wochentag, zeit, zeitraum, kw, heuteIso, autocomplete, artikelAutocomplete, einheitenDatalist,
} from './core.js';
import { essenEffektiv, gruppenAnzahl, mengenSumme, mengeSkaliert, mengeText, rezeptPersonen, zahlLesen, zahlText } from './mengen.js';
import { ncVerbinden, ordnerWaehlen } from './nc.js';
import { kostenRendern, bestelllisteRendern } from './kosten.js';
import { preisBadges, shopsLaden, shopPill } from './preise.js';
import { webRezeptDialog } from './import.js';

const P = { id: null, daten: null, tab: 'wochenplan', geladenUm: 0, drag: null };
const ROLLEN_TEXT = { manager: 'Verantwortlich', mitglied: 'Mitglied', gast: 'Gast' };
const mobil = window.matchMedia('(max-width: 760px)');

const kannPlanen = () => ['manager', 'mitglied'].includes(P.daten.rolle);
const kannVerwalten = () => P.daten.rolle === 'manager';
const tagInfo = (t) => P.daten.tage.find((x) => x.tag === t) || null;
const datumVonTag = (t) => dPlus(P.daten.plan.start_datum, t);
const essenVon = (m) => essenEffektiv(m, tagInfo(m.tag), P.daten.gruppen);
const essenText = (e) => `${e.personen} Pers. · ${zahlText(e.portionen)} Port.`;
const typVon = (id) => P.daten.typen.find((t) => t.id === id);
// Uhrzeit einer Zelle (Tag x Zeile): abweichende Zeit des Tages, sonst Standard der Zeile
const zeitAbw = (t, typId) => P.daten.zeiten.find((z) => z.tag === t && z.typ_id === typId)?.zeit ?? null;
const zeitVon = (t, typ) => zeitAbw(t, typ.id) ?? typ.zeit ?? '';
function zeitLokal(t, typ, zeit) {
  P.daten.zeiten = P.daten.zeiten.filter((z) => !(z.tag === t && z.typ_id === typ.id));
  if (zeit && zeit !== typ.zeit) P.daten.zeiten.push({ tag: t, typ_id: typ.id, zeit });
}
const katVon = (id) => P.daten.kategorien.find((k) => k.id === id);
const tagText = (t, lang = false) => `${wochentag(datumVonTag(t), !lang)} ${lang ? datum(datumVonTag(t)) : datumKurz(datumVonTag(t))}`;

async function datenLaden() {
  P.daten = await api('api/plaene.php?aktion=laden&id=' + P.id);
  P.geladenUm = Date.now();
}

export async function zeigePlan(id, tab) {
  const neu = P.id !== id;
  P.id = id;
  P.tab = ['wochenplan', 'kosten', 'bestellliste', 'einstellungen', 'export'].includes(tab) ? tab : 'wochenplan';
  if (neu || !P.daten || Date.now() - P.geladenUm > 5000) {
    app.innerHTML = '<div class="lade"><span class="spinner"></span></div>';
    await datenLaden();
  }
  rahmenRendern();
}

// Daten auffrischen, wenn man zum Fenster zurueckkehrt (andere planen evtl. mit)
window.addEventListener('focus', async () => {
  if (!P.daten || !location.hash.startsWith('#/plan/' + P.id) || P.tab !== 'wochenplan') return;
  if ($('.modal-hg') || Date.now() - P.geladenUm < 30000) return;
  try { await datenLaden(); inhaltRendern(); } catch { /* still */ }
});
mobil.addEventListener('change', () => { if (P.daten && P.tab === 'wochenplan' && location.hash.startsWith('#/plan/')) inhaltRendern(); });

function rahmenRendern() {
  const p = P.daten.plan;
  app.className = P.tab === 'wochenplan' ? 'breit' : '';
  const tab = (k, t) => `<a href="#/plan/${p.id}${k === 'wochenplan' ? '' : '/' + k}" class="${P.tab === k ? 'aktiv' : ''}">${t}</a>`;
  app.innerHTML = `
    <div class="b-kopf">
      <div>
        <div class="unter"><a href="#/">Pläne</a> ›</div>
        <h1>${esc(p.name)}</h1>
        <div class="unter">${esc(zeitraum(p.start_datum, p.end_datum))} · ${p.tage_anzahl} Tage · ${p.personen} Personen · <span class="pill rolle-${esc(P.daten.rolle)}">${esc(ROLLEN_TEXT[P.daten.rolle])}</span></div>
      </div>
    </div>
    <nav class="tabs">${tab('wochenplan', 'Wochenplan')}${tab('kosten', 'Kosten')}${tab('bestellliste', 'Bestellliste')}${tab('einstellungen', 'Einstellungen')}${tab('export', 'Export')}</nav>
    <div id="plan-inhalt"></div>`;
  inhaltRendern();
}

function inhaltRendern() {
  if (P.tab === 'einstellungen') return einstellungenRendern();
  if (P.tab === 'export') return exportRendern();
  if (P.tab === 'kosten') return kostenRendern(P, kannPlanen()).catch((e) => { $('#plan-inhalt').innerHTML = `<div class="hinweis fehler">${esc(e.message)}</div>`; });
  if (P.tab === 'bestellliste') return bestelllisteRendern(P).catch((e) => { $('#plan-inhalt').innerHTML = `<div class="hinweis fehler">${esc(e.message)}</div>`; });
  return wochenplanRendern();
}

// ======================================================================= Wochenplan
const montag = (s) => dPlus(s, -((dParse(s).getUTCDay() + 6) % 7));

function wochen() {
  const p = P.daten.plan;
  const liste = [];
  for (let m = montag(p.start_datum); m <= p.end_datum; m = dPlus(m, 7)) liste.push(m);
  return liste;
}

function ansichtLesen() {
  let a = null;
  try { a = localStorage.getItem('wp-ansicht-' + P.id); } catch { /* egal */ }
  const w = wochen();
  if (a === 'alle' || w.includes(a)) return a;
  const heute = heuteIso();
  const p = P.daten.plan;
  return heute >= p.start_datum && heute <= p.end_datum ? montag(heute) : w[0];
}
function ansichtSetzen(a) {
  try { localStorage.setItem('wp-ansicht-' + P.id, a); } catch { /* egal */ }
  wochenplanRendern();
}

function sichtbareTage(ansicht) {
  const n = P.daten.plan.tage_anzahl;
  const alle = [...Array(n).keys()];
  if (ansicht === 'alle') return alle;
  const von = dDiff(P.daten.plan.start_datum, ansicht);
  return alle.filter((t) => t >= von && t < von + 7);
}

function wochenplanRendern() {
  const ziel = $('#plan-inhalt');
  const ansicht = ansichtLesen();
  const w = wochen();
  const wi = w.indexOf(ansicht);
  const tage = sichtbareTage(ansicht);
  const istMobil = mobil.matches;
  const kats = P.daten.kategorien;

  const wochenText = ansicht === 'alle'
    ? 'Alle Tage'
    : `KW ${kw(ansicht)} · ${datumKurz(datumVonTag(tage[0]))} – ${datumKurz(datumVonTag(tage[tage.length - 1]))}`;

  ziel.innerHTML = `
    <div class="wp-leiste">
      <div class="wp-nav">
        <button class="btn icon" id="w-zurueck" ${ansicht === 'alle' || wi <= 0 ? 'disabled' : ''} aria-label="Vorherige Woche">‹</button>
        <select class="eingabe wp-woche" id="w-wahl">
          ${w.map((m, i) => `<option value="${m}" ${m === ansicht ? 'selected' : ''}>Woche ${i + 1} · KW ${kw(m)}</option>`).join('')}
          <option value="alle" ${ansicht === 'alle' ? 'selected' : ''}>Alle Tage</option>
        </select>
        <button class="btn icon" id="w-vor" ${ansicht === 'alle' || wi >= w.length - 1 ? 'disabled' : ''} aria-label="Nächste Woche">›</button>
        <span class="wp-titel">${esc(wochenText)}</span>
      </div>
      <div class="wp-legende">
        ${kats.map((k) => `<span class="leg"><i style="background:${esc(k.farbe)}"></i>${esc(k.name)}</span>`).join('')}
      </div>
    </div>
    ${kannPlanen() && !istMobil ? '<p class="unter wp-tipp">Klick auf + oder doppelt in eine Zelle für einen neuen Eintrag. Einträge ziehen = verschieben, mit <kbd>Ctrl</kbd> ziehen = kopieren. Klick auf einen Tag: Personen pro Gruppe und Küchenteam.</p>' : ''}
    ${!kannPlanen() ? '<div class="hinweis info" style="margin-bottom:12px">Du hast für diesen Plan nur Leserechte.</div>' : ''}
    ${istMobil ? listeHtml(tage) : rasterHtml(tage)}`;

  $('#w-zurueck').onclick = () => ansichtSetzen(w[wi - 1]);
  $('#w-vor').onclick = () => ansichtSetzen(w[wi + 1]);
  $('#w-wahl').onchange = (e) => ansichtSetzen(e.target.value);
  kalenderVerdrahten($('#wp-kalender'));
}

function tagKopfHtml(t) {
  const d = datumVonTag(t);
  const ti = tagInfo(t);
  const heute = d === heuteIso();
  const essen = essenEffektiv(null, ti, P.daten.gruppen);
  const abweichend = ti && Object.keys(ti.gruppen || {}).length > 0;
  return `<div class="wp-tag-kopf ${heute ? 'heute' : ''} ${kannPlanen() ? 'klickbar' : ''}" data-tagkopf="${t}" title="${kannPlanen() ? 'Tag bearbeiten' : ''}">
    <div class="wt">${wochentag(d, false)} <span class="dt">${datumKurz(d)}</span></div>
    <div class="info"><span>Tag ${t + 1}</span><span class="${abweichend ? 'abw' : ''}" title="${esc(essenText(essen))}${abweichend ? ' (abweichend)' : ''}">👥 ${essen.personen}</span>${ti?.notiz ? `<span title="${esc(ti.notiz)}">📝</span>` : ''}</div>
    ${ti?.verantwortlich ? `<div class="vera" title="Küchenteam">🧑‍🍳 ${esc(ti.verantwortlich)}</div>` : ''}
  </div>`;
}

function zelleHtml(t, typ) {
  const eintraege = P.daten.mahlzeiten.filter((m) => m.tag === t && m.typ_id === typ.id).sort((a, b) => a.sort - b.sort || a.id - b.id);
  return `<div class="wp-zelle ${typ.art}" data-tag="${t}" data-typ="${typ.id}">
    ${zeitHtml(t, typ)}
    ${eintraege.map(karteHtml).join('')}
    ${kannPlanen() ? `<button class="wp-plus" data-neu title="Neuer Eintrag: ${esc(typ.name)}, ${esc(tagText(t))}">+</button>` : ''}
  </div>`;
}

function zeitHtml(t, typ) {
  if (typ.art !== 'mahlzeit') return '';
  const z = zeitVon(t, typ);
  const abw = zeitAbw(t, typ.id) !== null;
  const titel = abw ? `Zeit an diesem Tag (Standard ${typ.zeit || 'keine'})` : 'Zeit an diesem Tag ändern';
  if (!kannPlanen()) return z ? `<div class="wp-zeit-anz ${abw ? 'abw' : ''}" title="${esc(titel)}">🕐 ${esc(z)}</div>` : '';
  return `<label class="wp-zeit ${abw ? 'abw' : ''} ${z ? '' : 'leer'}" title="${esc(titel)}">🕐<input type="time" data-zeit value="${esc(z)}" aria-label="Zeit ${esc(typ.name)} ${esc(tagText(t))}"></label>`;
}

function artikelKurz(m, max = 3) {
  const namen = m.artikel.map((a) => a.name);
  return namen.slice(0, max).join(' · ') + (namen.length > max ? ` +${namen.length - max}` : '');
}

function karteHtml(m) {
  const kat = m.kategorie_id ? katVon(m.kategorie_id) : null;
  const titel = m.titel || m.rezepte.map((r) => r.name).join(', ') || artikelKurz(m) || '(ohne Titel)';
  const unter = [];
  if (m.titel && m.rezepte.length) unter.push(m.rezepte.map((r) => esc(r.name)).join(', '));
  if (m.artikel.length && (m.titel || m.rezepte.length)) unter.push(esc(artikelKurz(m)));
  const badges = [];
  if (m.personen !== null) badges.push(`<span title="Portionen manuell">🍽 ${zahlText(m.personen)}</span>`);
  else if (Object.keys(m.gruppen || {}).length) { const e = essenVon(m); badges.push(`<span title="Abweichende Gruppen: ${esc(essenText(e))}">👥 ${e.personen}</span>`); }
  if (m.notiz) badges.push(`<span title="${esc(m.notiz)}">📝</span>`);
  return `<div class="mz ${kat ? 'mit-kat' : ''}" data-id="${m.id}" ${kannPlanen() ? 'draggable="true"' : ''} style="${kat ? `--kat:${esc(kat.farbe)}` : ''}" tabindex="0">
    <div class="mz-titel">${esc(titel)}</div>
    ${unter.map((u) => `<div class="mz-unter">${u}</div>`).join('')}
    ${badges.length || kat ? `<div class="mz-fuss">${kat ? `<span class="mz-kat">${esc(kat.name)}</span>` : ''}${badges.join('')}</div>` : ''}
  </div>`;
}

function rasterHtml(tage) {
  const typen = P.daten.typen;
  return `<div class="wp-scroll"><div class="wp" id="wp-kalender" style="grid-template-columns: var(--wp-kopf) repeat(${tage.length}, minmax(var(--wp-spalte), 1fr))">
    <div class="wp-ecke"></div>
    ${tage.map(tagKopfHtml).join('')}
    ${typen.map((typ) => `
      <div class="wp-zeile-kopf ${typ.art}"><b>${esc(typ.name)}</b></div>
      ${tage.map((t) => zelleHtml(t, typ)).join('')}`).join('')}
  </div></div>`;
}

function listeHtml(tage) {
  return `<div class="wp-liste" id="wp-kalender">${tage.map((t) => `
    <div class="karte wp-tag">
      ${tagKopfHtml(t)}
      ${P.daten.typen.map((typ) => `<div class="wp-l-zeile ${typ.art}"><div class="wp-l-typ">${esc(typ.name)}</div>${zelleHtml(t, typ)}</div>`).join('')}
    </div>`).join('')}</div>`;
}

function mahlzeitenMergen(liste) {
  for (const m of liste) {
    const i = P.daten.mahlzeiten.findIndex((x) => x.id === m.id);
    if (i >= 0) P.daten.mahlzeiten[i] = m; else P.daten.mahlzeiten.push(m);
  }
}

function kalenderVerdrahten(k) {
  if (!k) return;
  k.addEventListener('click', (e) => {
    if (e.target.closest('.wp-zeit')) return;
    const neu = e.target.closest('[data-neu]');
    if (neu) { const z = neu.closest('.wp-zelle'); return mahlzeitDialog(null, Number(z.dataset.tag), Number(z.dataset.typ)); }
    const karte = e.target.closest('.mz');
    if (karte) return mahlzeitDialog(P.daten.mahlzeiten.find((m) => m.id === Number(karte.dataset.id)));
    const kopf = e.target.closest('[data-tagkopf]');
    if (kopf && kannPlanen()) return tagDialog(Number(kopf.dataset.tagkopf));
  });
  k.addEventListener('keydown', (e) => {
    const karte = e.target.closest('.mz');
    if (karte && e.key === 'Enter') mahlzeitDialog(P.daten.mahlzeiten.find((m) => m.id === Number(karte.dataset.id)));
  });
  if (!kannPlanen()) return;
  // Zeit pro Zelle: speichern beim Verlassen des Feldes (nicht bei jeder Ziffer)
  k.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('[data-zeit]')) e.target.blur(); });
  k.addEventListener('focusout', async (e) => {
    const inp = e.target.closest('[data-zeit]');
    if (!inp) return;
    const zelle = inp.closest('.wp-zelle');
    const t = Number(zelle.dataset.tag);
    const typ = typVon(Number(zelle.dataset.typ));
    if (inp.value === zeitVon(t, typ)) return;
    const label = inp.closest('.wp-zeit');
    try {
      const r = await api('api/plaene.php?aktion=zeit&id=' + P.id, { body: { tag: t, typ_id: typ.id, zeit: inp.value } });
      zeitLokal(t, typ, r.zeit.zeit);
      if (document.activeElement !== inp) inp.value = zeitVon(t, typ);
      label.classList.toggle('abw', r.zeit.zeit !== null);
      label.classList.toggle('leer', !zeitVon(t, typ));
      label.title = r.zeit.zeit ? `Zeit an diesem Tag (Standard ${typ.zeit || 'keine'})` : 'Zeit an diesem Tag ändern';
      toast(`${typ.name} ${tagText(t)}: ${r.zeit.zeit ? r.zeit.zeit : 'Standardzeit' + (typ.zeit ? ' ' + typ.zeit : '')}`, 'ok', 2000);
    } catch (err) { toast(err.message, 'fehler', 6000); inp.value = zeitVon(t, typ); }
  });
  k.addEventListener('dblclick', (e) => {
    const z = e.target.closest('.wp-zelle');
    if (z && !e.target.closest('.mz') && !e.target.closest('.wp-zeit')) mahlzeitDialog(null, Number(z.dataset.tag), Number(z.dataset.typ));
  });

  // ---------- Drag & Drop
  const aufraeumen = () => {
    $$('.drop-linie', k).forEach((l) => l.remove());
    $$('.wp-zelle.drueber', k).forEach((z) => z.classList.remove('drueber'));
  };
  const zielIndex = (zelle, y) => {
    const karten = $$('.mz', zelle).filter((c) => Number(c.dataset.id) !== P.drag?.id);
    const i = karten.findIndex((c) => { const r = c.getBoundingClientRect(); return y < r.top + r.height / 2; });
    return { index: i < 0 ? karten.length : i, vor: i < 0 ? null : karten[i] };
  };
  k.addEventListener('dragstart', (e) => {
    const karte = e.target.closest('.mz');
    if (!karte) return;
    P.drag = { id: Number(karte.dataset.id) };
    e.dataTransfer.effectAllowed = 'copyMove';
    e.dataTransfer.setData('text/plain', String(P.drag.id));
    setTimeout(() => karte.classList.add('zieht'), 0);
  });
  k.addEventListener('dragend', (e) => {
    e.target.closest('.mz')?.classList.remove('zieht');
    aufraeumen();
    P.drag = null;
  });
  k.addEventListener('dragover', (e) => {
    const zelle = e.target.closest('.wp-zelle');
    if (!zelle || !P.drag) return;
    e.preventDefault();
    const kopieren = e.ctrlKey || e.altKey || e.metaKey;
    e.dataTransfer.dropEffect = kopieren ? 'copy' : 'move';
    const { vor } = zielIndex(zelle, e.clientY);
    if (!zelle.classList.contains('drueber')) { aufraeumen(); zelle.classList.add('drueber'); }
    let linie = $('.drop-linie', zelle);
    if (!linie) { linie = document.createElement('div'); linie.className = 'drop-linie'; }
    linie.classList.toggle('kopie', kopieren);
    const vorEl = vor || $('.wp-plus', zelle);
    if (linie.nextSibling !== vorEl) zelle.insertBefore(linie, vorEl);
  });
  k.addEventListener('dragleave', (e) => {
    const zelle = e.target.closest('.wp-zelle');
    if (zelle && !zelle.contains(e.relatedTarget)) { zelle.classList.remove('drueber'); $('.drop-linie', zelle)?.remove(); }
  });
  k.addEventListener('drop', async (e) => {
    const zelle = e.target.closest('.wp-zelle');
    if (!zelle || !P.drag) return;
    e.preventDefault();
    const kopieren = e.ctrlKey || e.altKey || e.metaKey;
    const { index } = zielIndex(zelle, e.clientY);
    const tag = Number(zelle.dataset.tag);
    const typ = Number(zelle.dataset.typ);
    const m = P.daten.mahlzeiten.find((x) => x.id === P.drag.id);
    aufraeumen();
    P.drag = null;
    if (!m) return;
    if (!kopieren && m.tag === tag && m.typ_id === typ) {
      // Position unveraendert? (Index unter den uebrigen Eintraegen der Zelle)
      const bisher = P.daten.mahlzeiten.filter((x) => x.tag === tag && x.typ_id === typ && x.id !== m.id && (x.sort < m.sort || (x.sort === m.sort && x.id < m.id))).length;
      if (bisher === index) return;
    }
    await verschieben(m, tag, typ, index, kopieren);
  });
}

async function verschieben(m, tag, typ, index, kopieren) {
  try {
    const r = await api('api/mahlzeiten.php?aktion=verschieben&plan_id=' + P.id, { body: { id: m.id, tag, typ_id: typ, index, kopieren } });
    mahlzeitenMergen(r.mahlzeiten);
    wochenplanRendern();
    if (kopieren) toast('Kopiert nach ' + typVon(typ).name + ', ' + tagText(tag), 'ok');
    const neu = $(`.mz[data-id="${r.ziel_id}"]`);
    if (neu) { neu.classList.add('blitz'); neu.scrollIntoView({ block: 'nearest', inline: 'nearest' }); }
  } catch (e) {
    toast(e.message, 'fehler', 6000);
    if (e.status === 404) { await datenLaden(); wochenplanRendern(); }
  }
}

// ---------------------------------------------------------------- Tag-Dialog
function tagDialog(t) {
  const ti = tagInfo(t) || {};
  modal({
    titel: esc(`${tagText(t, true)} · Tag ${t + 1}`),
    inhalt: `
      <div class="feld"><label>Personen an diesem Tag</label>
        ${gruppenFelder('t-g', ti.gruppen || {}, (g) => g.anzahl, false)}
        <span class="hilfe">Leer = Standardanzahl der Gruppe. Einzelne Mahlzeiten können nochmals abweichen.</span></div>
      <div class="feld"><label>Küchenteam / verantwortlich</label><input class="eingabe" id="t-vera" value="${esc(ti.verantwortlich || '')}" placeholder="z.B. Anna, Luca"></div>
      <div class="feld"><label>Notiz</label><textarea class="eingabe" id="t-notiz" rows="3" placeholder="z.B. Hike – Lunch mitgeben, Besuchstag …">${esc(ti.notiz || '')}</textarea></div>`,
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      {
        text: 'Speichern', klasse: 'primaer', aktion: async (el) => {
          const r = await api('api/plaene.php?aktion=tag&id=' + P.id, { body: { tag: t, gruppen: gruppenLesen('t-g', el), verantwortlich: $('#t-vera', el).value, notiz: $('#t-notiz', el).value } });
          P.daten.tage = P.daten.tage.filter((x) => x.tag !== t);
          if (Object.keys(r.tag.gruppen || {}).length || r.tag.verantwortlich || r.tag.notiz) P.daten.tage.push(r.tag);
          wochenplanRendern();
        },
      },
    ],
  });
}

// Eingabefelder "Anzahl pro Gruppe" (Platzhalter = geerbter Wert)
function gruppenFelder(praefix, werte, standard, dis) {
  return `<div class="gruppen-felder">${P.daten.gruppen.map((g) => `<label class="gruppe-feld">
      <span>${esc(g.name)} <small>×${zahlText(g.faktor)}</small></span>
      <input class="eingabe r" type="number" min="0" data-${praefix}="${g.id}" value="${werte[g.id] ?? ''}" placeholder="${standard(g)}" ${dis ? 'disabled' : ''}>
    </label>`).join('')}</div>`;
}
function gruppenLesen(praefix, el) {
  const erg = {};
  $$(`[data-${praefix}]`, el).forEach((i) => { if (i.value.trim() !== '') erg[i.getAttribute('data-' + praefix)] = Number(i.value); });
  return erg;
}

// ---------------------------------------------------------------- Mahlzeit-Dialog
const rezeptCache = new Map();
async function rezepteVorladen(ids) {
  const fehlend = [...new Set(ids)].filter((id) => !rezeptCache.has(id));
  if (!fehlend.length) return;
  const r = await api('api/rezepte.php?aktion=mehrere&ids=' + fehlend.join(','));
  for (const [id, rez] of Object.entries(r.rezepte)) rezeptCache.set(Number(id), rez);
}

function mahlzeitDialog(m, tag, typId) {
  const neu = !m;
  const e = neu ? { tag, typ_id: typId, titel: '', kategorie_id: null, personen: null, gruppen: {}, notiz: '', rezepte: [], artikel: [] } : klon(m);
  const typ = typVon(e.typ_id);
  const diverses = typ.art === 'diverses';
  const nurLesen = !kannPlanen();
  const dis = nurLesen ? 'disabled' : '';
  const tagI = tagInfo(e.tag);

  const artikelZeile = (a = {}) => `<div class="zeile art-zeile">
      <input class="eingabe" data-f="name" value="${esc(a.name || '')}" placeholder="${diverses ? 'z.B. Brot, Abwaschmittel' : 'Artikel'}" ${dis}>
      <input class="eingabe r" data-f="menge" value="${a.menge ?? ''}" placeholder="Menge" inputmode="decimal" ${dis}>
      <input class="eingabe" data-f="einheit" value="${esc(a.einheit || '')}" placeholder="Einheit" list="dl-einheiten" ${dis}>
      <label class="check klein" title="Menge gilt pro Person"><input type="checkbox" data-f="pro_person" ${a.pro_person ? 'checked' : ''} ${dis}> p.P.</label>
      <input class="eingabe" data-f="notiz" value="${esc(a.notiz || '')}" placeholder="Notiz" ${dis}>
      <button class="preis-badge" hidden tabindex="-1"></button>
      ${nurLesen ? '' : '<button class="mini" data-weg title="Entfernen">×</button>'}
    </div>`;

  const rezepteAbschnitt = `
    <div class="abschnitt" id="m-rez-abschnitt">
      <div class="abschnitt-kopf"><h3>Rezepte</h3><span class="unter">mehrere möglich, z.B. Hauptgang, Beilage, Salat, Dessert – Mengen werden auf die Portionen umgerechnet</span></div>
      <div id="m-rezepte"></div>
      ${nurLesen ? '' : `<div class="zeile-flex" style="margin-top:6px"><input class="eingabe" id="m-rez-suche" placeholder="Rezept suchen und hinzufügen …" style="flex:1"><button class="btn klein" id="m-rez-web" title="Betty Bossi, Fooby, Swissmilk, Schweizer Brot">Aus dem Web …</button><a class="btn klein" href="#/rezepte/neu" target="_blank" rel="noopener">Neues Rezept ↗</a></div>`}
    </div>`;
  const artikelAbschnitt = `
    <div class="abschnitt">
      <div class="abschnitt-kopf"><h3>${diverses ? 'Artikel / Verbrauchsmaterial' : 'Zusätzliche Artikel'}</h3><span class="unter">${diverses ? 'z.B. Brot, Milch, Kaffee, Abfallsäcke' : 'ohne Rezept, z.B. Brot, Getränke'}</span></div>
      <div class="art-kopf zeile"><span>Artikel</span><span class="r">Menge</span><span>Einheit</span><span>p.P.</span><span>Notiz</span><span>Preis</span><span></span></div>
      <div id="m-artikel">${e.artikel.map(artikelZeile).join('')}</div>
      ${nurLesen ? '' : '<button class="btn klein" id="m-art-neu" style="margin-top:6px">+ Artikel</button>'}
    </div>`;

  const dlg = modal({
    breit: true,
    titel: `<span class="m-zelle">${esc(typ.name)}${zeitVon(e.tag, typ) ? ` <small>${esc(zeitVon(e.tag, typ))}</small>` : ''}</span> <small class="unter">${esc(tagText(e.tag, true))}</small>`,
    inhalt: `
      ${einheitenDatalist()}
      <div class="feld"><label>Titel</label><input class="eingabe" id="m-titel" value="${esc(e.titel)}" placeholder="${diverses ? 'optional, z.B. Tagesbedarf' : 'z.B. Spaghetti Bolognese (leer = Rezeptnamen)'}" ${dis}></div>
      <div class="raster-2">
        <div class="feld"><label>Kategorie</label><select class="eingabe" id="m-kat" ${dis}><option value="">–</option>${P.daten.kategorien.map((k) => `<option value="${k.id}" ${k.id === e.kategorie_id ? 'selected' : ''}>${esc(k.name)}</option>`).join('')}</select></div>
        <div class="feld"><label>Zeit an diesem Tag</label><input class="eingabe" type="time" id="m-zeit" value="${esc(zeitVon(e.tag, typ))}" ${dis}>
          <span class="hilfe">Gilt für alle Einträge dieser Zelle${typ.zeit ? ` · leer = Standard ${esc(typ.zeit)}` : ''}</span></div>
      </div>
      <details class="abschnitt" id="m-pers-box" ${Object.keys(e.gruppen || {}).length || e.personen !== null ? 'open' : ''}>
        <summary id="m-pers-sum"></summary>
        <p class="unter" style="margin:4px 0 8px">Leer = Anzahl des Tages. Z.B. 0 eintragen, wenn eine Gruppe auswärts isst.</p>
        ${gruppenFelder('m-g', e.gruppen || {}, (g) => gruppenAnzahl(g, null, tagI), nurLesen)}
        <div class="feld" style="margin:10px 0 0;max-width:260px"><label>Portionen manuell (überschreibt Gruppen)</label><input class="eingabe" type="number" min="0" id="m-pers" value="${e.personen ?? ''}" ${dis}></div>
      </details>
      ${diverses ? artikelAbschnitt + rezepteAbschnitt : rezepteAbschnitt + artikelAbschnitt}
      <details class="abschnitt" id="m-mengen-box"><summary>Mengenübersicht</summary><div id="m-mengen"></div></details>
      <div class="feld" style="margin-top:14px"><label>Notiz</label><textarea class="eingabe" id="m-notiz" rows="2" ${dis}>${esc(e.notiz || '')}</textarea></div>`,
    links: nurLesen || neu ? [] : [
      { text: 'Löschen', klasse: 'gefahr', aktion: () => loeschen() },
      { text: 'Verschieben / Kopieren …', aktion: () => verschiebenDialog() },
    ],
    knoepfe: nurLesen ? [{ text: 'Schliessen', klasse: 'primaer', wert: null }] : [
      { text: 'Abbrechen', wert: null },
      { text: 'Speichern', klasse: 'primaer', aktion: () => speichern() },
    ],
  });
  const el = dlg.el;

  // ---------- Rezepte
  // Pro Rezept lassen sich die Zutaten aufklappen und nur fuer diesen Eintrag anpassen (r.zutaten = Liste).
  // Das Rezept selbst bleibt unveraendert. Mengen gelten wie im Rezept fuer r.portionen.
  const zutatAnzeige = (z) => z.mengeRoh ?? (z.menge ?? '');
  const rezZutatZeile = (z, i, j) => `<div class="zeile mrz-zeile" data-ri="${i}" data-zi="${j}">
      <input class="eingabe r" data-f="menge" value="${esc(String(zutatAnzeige(z)))}" placeholder="Menge" inputmode="decimal" ${dis}>
      <input class="eingabe" data-f="einheit" value="${esc(z.einheit || '')}" placeholder="Einheit" list="dl-einheiten" ${dis}>
      <input class="eingabe" data-f="name" value="${esc(z.name || '')}" placeholder="Zutat" ${dis}>
      <input class="eingabe" data-f="notiz" value="${esc(z.notiz || '')}" placeholder="Notiz" ${dis}>
      <span class="skaliert r" data-sk></span>
      <button class="preis-badge" hidden tabindex="-1"></button>
      ${nurLesen ? '<span></span>' : '<button class="mini" data-zweg title="Entfernen" tabindex="-1">×</button>'}
    </div>`;
  const rezZutatenInhalt = (r, i) => {
    const rez = rezeptCache.get(r.rezept_id);
    if (Array.isArray(r.zutaten)) {
      return `<div class="rez-zut-hinweis unter">Nur für diesen Eintrag angepasst – das Rezept bleibt unverändert. Mengen für ${r.portionen} Portionen wie im Rezept, → = für diesen Eintrag.</div>
        ${r.zutaten.map((z, j) => rezZutatZeile(z, i, j)).join('') || '<div class="unter leer-klein">Keine Zutaten.</div>'}
        ${nurLesen ? '' : `<div class="zeile-flex" style="margin-top:4px"><button class="btn klein" data-zneu="${i}">+ Zutat</button>
          <button class="btn klein" data-zreset="${i}" title="Angepasste Zutaten verwerfen">Zutaten des Rezepts verwenden</button></div>`}`;
    }
    if (!rez) return '<div class="unter leer-klein">Zutaten werden geladen …</div>';
    return `<table class="mengen-tabelle rez-zut-tabelle"><tbody>${rez.zutaten.map((z) => `<tr>
        <td class="r">${esc(mengeText(z.menge, z.einheit))}</td><td>${esc(z.name)}${z.notiz ? ` <span class="unter">${esc(z.notiz)}</span>` : ''}</td>
        <td class="r skaliert" data-sk-rez="${i}" data-menge="${z.menge ?? ''}" data-einheit="${esc(z.einheit || '')}"></td></tr>`).join('') || '<tr><td class="unter">Keine Zutaten.</td></tr>'}</tbody></table>
      ${nurLesen ? '' : `<button class="btn klein" data-zanpassen="${i}" style="margin-top:4px" title="Kopiert die Zutaten in diesen Eintrag – das Rezept bleibt unverändert">Zutaten für diesen Eintrag anpassen</button>`}`;
  };
  // Skalierte Mengen (fuer die Portionen des Eintrags) neben den Zutaten nachfuehren, ohne neu zu zeichnen
  const skaliertAktualisieren = () => {
    const pers = aktuellePersonen();
    e.rezepte.forEach((r, i) => {
      const p = rezeptPersonen(r, pers);
      $$(`.mrz-zeile[data-ri="${i}"]`, el).forEach((zeile) => {
        const z = r.zutaten?.[Number(zeile.dataset.zi)];
        const m = z && !Number.isNaN(z.menge) ? mengeSkaliert(z.menge, p, r.portionen) : null;
        const sk = $('[data-sk]', zeile);
        sk.textContent = m === null ? '' : '→ ' + mengeText(m, z.einheit);
        sk.title = `für ${zahlText(p)} Portionen`;
      });
      $$(`[data-sk-rez="${i}"]`, el).forEach((td) => {
        const m = mengeSkaliert(td.dataset.menge === '' ? null : Number(td.dataset.menge), p, r.portionen);
        td.textContent = m === null ? '' : '→ ' + mengeText(m, td.dataset.einheit);
        td.title = `für ${zahlText(p)} Portionen`;
      });
    });
  };
  const rezepteRendern = () => {
    const pers = aktuellePersonen();
    $('#m-rezepte', el).innerHTML = e.rezepte.length ? e.rezepte.map((r, i) => `<div class="rez-block${r.offen ? ' offen' : ''}">
      <div class="zeile rez-zeile">
        <button class="mini rez-auf" data-rauf="${i}" title="${r.offen ? 'Zutaten zuklappen' : 'Zutaten zeigen und für diesen Eintrag anpassen'}" aria-expanded="${r.offen ? 'true' : 'false'}">${r.offen ? '▾' : '▸'}</button>
        <span class="rez-titel"><a href="#/rezepte/${r.rezept_id}/plan/${P.daten.plan.id}" target="_blank" rel="noopener" class="rez-name">${esc(r.name)}</a>
          ${Array.isArray(r.zutaten) ? '<span class="pill angepasst" title="Zutaten nur für diesen Eintrag angepasst">Zutaten angepasst</span>' : ''}</span>
        <span class="unter">Rezept für ${r.portionen}</span>
        <label class="unter">für <input class="eingabe r klein-zahl" type="number" min="0" data-rp="${i}" value="${r.personen ?? ''}" placeholder="${zahlText(pers)}" ${dis}> Port.</label>
        ${nurLesen ? '<span></span>' : `<button class="mini" data-rweg="${i}" title="Entfernen">×</button>`}
      </div>
      ${r.offen ? `<div class="rez-zutaten">${rezZutatenInhalt(r, i)}</div>` : ''}
    </div>`).join('') : '<div class="unter leer-klein">Noch kein Rezept.</div>';
    $$('[data-rp]', el).forEach((inp) => { inp.oninput = () => { const v = inp.value.trim(); e.rezepte[Number(inp.dataset.rp)].personen = v === '' ? null : Number(v); mengenRendern(); }; });
    $$('[data-rweg]', el).forEach((b) => {
      b.onclick = async () => {
        const r = e.rezepte[Number(b.dataset.rweg)];
        if (Array.isArray(r.zutaten) && !(await bestaetigen('Rezept entfernen', `«${esc(r.name)}» samt den angepassten Zutaten aus diesem Eintrag entfernen?`, 'Entfernen', 'gefahr'))) return;
        e.rezepte.splice(Number(b.dataset.rweg), 1);
        rezepteRendern(); mengenRendern();
      };
    });
    $$('[data-rauf]', el).forEach((b) => {
      b.onclick = async () => {
        const r = e.rezepte[Number(b.dataset.rauf)];
        r.offen = !r.offen;
        rezepteRendern();
        if (r.offen && !Array.isArray(r.zutaten) && !rezeptCache.has(r.rezept_id)) {
          try { await rezepteVorladen([r.rezept_id]); } catch { /* bleibt «wird geladen» */ }
          rezepteRendern();
        }
      };
    });
    $$('[data-zanpassen]', el).forEach((b) => {
      b.onclick = () => {
        const r = e.rezepte[Number(b.dataset.zanpassen)];
        const rez = rezeptCache.get(r.rezept_id);
        if (!rez) return;
        r.portionen = rez.portionen;
        r.zutaten = rez.zutaten.map((z) => ({ name: z.name, menge: z.menge, einheit: z.einheit || '', notiz: z.notiz || '', abteilung: z.abteilung || '' }));
        rezepteRendern(); mengenRendern();
      };
    });
    $$('[data-zreset]', el).forEach((b) => {
      b.onclick = async () => {
        const r = e.rezepte[Number(b.dataset.zreset)];
        if (!(await bestaetigen('Angepasste Zutaten verwerfen', `Für «${esc(r.name)}» wieder die Zutaten des Rezepts verwenden? Die Anpassungen in diesem Eintrag gehen verloren.`, 'Verwerfen', 'gefahr'))) return;
        r.zutaten = null;
        try { await rezepteVorladen([r.rezept_id]); } catch { /* Vorschau fehlt halt */ }
        rezepteRendern(); mengenRendern();
      };
    });
    $$('[data-zneu]', el).forEach((b) => {
      b.onclick = () => {
        const i = Number(b.dataset.zneu);
        e.rezepte[i].zutaten.push({ name: '', menge: null, einheit: '', notiz: '' });
        rezepteRendern();
        const z = $$(`.mrz-zeile[data-ri="${i}"]`, el).pop();
        $('[data-f=menge]', z)?.focus();
      };
    });
    if (!nurLesen) {
      $$('.mrz-zeile', el).forEach((zeile) => {
        const r = e.rezepte[Number(zeile.dataset.ri)];
        const z = r.zutaten[Number(zeile.dataset.zi)];
        const lesen = () => {
          z.mengeRoh = $('[data-f=menge]', zeile).value;
          z.menge = zahlLesen(z.mengeRoh);
          z.einheit = $('[data-f=einheit]', zeile).value.trim();
          z.name = $('[data-f=name]', zeile).value.trim();
          z.notiz = $('[data-f=notiz]', zeile).value.trim();
          mengenRendern();
        };
        $$('input', zeile).forEach((inp) => { inp.addEventListener('input', lesen); inp.addEventListener('change', lesen); });
        artikelAutocomplete($('[data-f=name]', zeile), $('[data-f=einheit]', zeile));
        $('[data-f=name]', zeile).addEventListener('change', () => preisBadges(el, '.mrz-zeile', P.daten.plan));
        $('[data-zweg]', zeile).onclick = () => { r.zutaten.splice(Number(zeile.dataset.zi), 1); rezepteRendern(); mengenRendern(); };
      });
    }
    skaliertAktualisieren();
    if ($('.mrz-zeile', el)) preisBadges(el, '.mrz-zeile', P.daten.plan);
  };
  const aktuellesEssen = () => essenEffektiv({ gruppen: gruppenLesen('m-g', el), personen: $('#m-pers', el).value.trim() }, tagI, P.daten.gruppen);
  const aktuellePersonen = () => aktuellesEssen().portionen;
  const persSummary = () => {
    const x = aktuellesEssen();
    const abw = Object.keys(gruppenLesen('m-g', el)).length || $('#m-pers', el).value.trim() !== '';
    $('#m-pers-sum', el).textContent = `Personen: ${essenText(x)}${abw ? ' (angepasst)' : ''}`;
  };

  // ---------- Artikel
  const artikelVerdrahten = (zeile) => {
    if (nurLesen) return;
    artikelAutocomplete($('[data-f=name]', zeile), $('[data-f=einheit]', zeile));
    $('[data-weg]', zeile).onclick = () => { zeile.remove(); mengenRendern(); };
    $('[data-f=name]', zeile).addEventListener('change', () => preisBadges(el, '.art-zeile', P.daten.plan));
    $$('input', zeile).forEach((i) => i.addEventListener('input', mengenRendern));
    $$('input', zeile).forEach((i) => i.addEventListener('change', mengenRendern));
  };
  const artikelLesen = (streng) => $$('.art-zeile', el).map((z) => {
    const menge = zahlLesen($('[data-f=menge]', z).value);
    if (streng && Number.isNaN(menge)) throw new Error(`Ungültige Menge bei «${$('[data-f=name]', z).value}»`);
    return {
      name: $('[data-f=name]', z).value.trim(),
      menge: Number.isNaN(menge) ? null : menge,
      einheit: $('[data-f=einheit]', z).value.trim(),
      pro_person: $('[data-f=pro_person]', z).checked,
      notiz: $('[data-f=notiz]', z).value.trim(),
    };
  }).filter((a) => a.name !== '');

  // ---------- Mengen
  const mengenRendern = () => {
    const pers = aktuellePersonen();
    const rezepte = Object.fromEntries([...rezeptCache.entries()]);
    const summe = mengenSumme({ rezepte: e.rezepte, artikel: artikelLesen(false) }, pers, rezepte);
    skaliertAktualisieren();
    $('#m-mengen-box summary', el).textContent = `Mengenübersicht für ${zahlText(pers)} Portionen (${summe.length} Artikel)`;
    $('#m-mengen', el).innerHTML = summe.length
      ? `<table class="mengen-tabelle"><tbody>${summe.map((s) => `<tr><td class="r">${esc(mengeText(s.menge, s.einheit))}</td><td>${esc(s.name)}</td><td class="unter">${esc(s.quellen.map((q) => (q === 'direkt' ? 'Artikel' : q)).join(', '))}</td></tr>`).join('')}</tbody></table>`
      : '<div class="unter leer-klein">Noch keine Mengen.</div>';
  };

  // ---------- Nutzdaten / Speichern
  const nutzdaten = (streng = true) => ({
    id: e.id, version: e.version, tag: e.tag, typ_id: e.typ_id,
    titel: $('#m-titel', el).value.trim(),
    kategorie_id: $('#m-kat', el).value ? Number($('#m-kat', el).value) : null,
    personen: $('#m-pers', el).value.trim() === '' ? null : Number($('#m-pers', el).value),
    zeit: $('#m-zeit', el).value || null,
    gruppen: gruppenLesen('m-g', el),
    notiz: $('#m-notiz', el).value.trim(),
    rezepte: e.rezepte.map((r) => ({
      rezept_id: r.rezept_id,
      personen: r.personen ?? null,
      zutaten: Array.isArray(r.zutaten) ? r.zutaten.filter((z) => z.name !== '').map((z) => {
        if (streng && Number.isNaN(z.menge)) throw new Error(`Ungültige Menge bei «${z.name}» (${r.name})`);
        return { name: z.name, menge: Number.isNaN(z.menge) ? null : z.menge, einheit: z.einheit || '', notiz: z.notiz || '' };
      }) : null,
    })),
    artikel: artikelLesen(streng),
  });
  const anfang = JSON.stringify(nutzdaten(false));
  const geaendert = () => JSON.stringify(nutzdaten(false)) !== anfang;

  async function speichern() {
    try {
      const r = await api('api/mahlzeiten.php?aktion=speichern&plan_id=' + P.id, { body: nutzdaten() });
      mahlzeitenMergen([r.mahlzeit]);
      zeitLokal(r.mahlzeit.tag, typVon(r.mahlzeit.typ_id), $('#m-zeit', el).value);
      wochenplanRendern();
      return r.mahlzeit;
    } catch (err) {
      if (err.daten?.konflikt || err.status === 404) {
        toast(err.message, 'fehler', 7000);
        await datenLaden();
        wochenplanRendern();
        return true; // Dialog schliessen
      }
      throw err;
    }
  }
  async function loeschen() {
    if (!(await bestaetigen('Eintrag löschen', `«${esc(m.titel || m.rezepte.map((r) => r.name).join(', ') || typ.name)}» am ${esc(tagText(m.tag, true))} löschen?`, 'Löschen', 'gefahr'))) return false;
    await api('api/mahlzeiten.php?aktion=loeschen&plan_id=' + P.id, { body: { id: m.id } });
    P.daten.mahlzeiten = P.daten.mahlzeiten.filter((x) => x.id !== m.id);
    wochenplanRendern();
    toast('Gelöscht');
  }
  async function verschiebenDialog() {
    const tage = [...Array(P.daten.plan.tage_anzahl).keys()];
    const wahl = await modal({
      titel: 'Verschieben oder kopieren',
      inhalt: `
        <div class="raster-2">
          <div class="feld"><label>Tag</label><select class="eingabe" id="v-tag">${tage.map((t) => `<option value="${t}" ${t === e.tag ? 'selected' : ''}>${esc(tagText(t, true))}</option>`).join('')}</select></div>
          <div class="feld"><label>Zeile</label><select class="eingabe" id="v-typ">${P.daten.typen.map((t) => `<option value="${t.id}" ${t.id === e.typ_id ? 'selected' : ''}>${esc(t.name)}</option>`).join('')}</select></div>
        </div>
        ${geaendert() ? '<p class="unter">Deine Änderungen werden vorher gespeichert.</p>' : ''}`,
      knoepfe: [
        { text: 'Abbrechen', wert: null },
        { text: 'Kopieren', aktion: (x) => ({ tag: Number($('#v-tag', x).value), typ: Number($('#v-typ', x).value), kopieren: true }) },
        { text: 'Verschieben', klasse: 'primaer', aktion: (x) => ({ tag: Number($('#v-tag', x).value), typ: Number($('#v-typ', x).value), kopieren: false }) },
      ],
    }).versprechen;
    if (!wahl) return false;
    let aktuell = m;
    if (geaendert()) aktuell = await speichern();
    if (aktuell === true) return true;
    await verschieben(aktuell, wahl.tag, wahl.typ, null, wahl.kopieren);
  }

  // ---------- Verdrahten
  $$('.art-zeile', el).forEach(artikelVerdrahten);
  rezepteRendern();
  if (!nurLesen) {
    const rezeptDazu = (r) => {
      e.rezepte.push({ rezept_id: r.id, name: r.name, portionen: r.portionen, personen: null });
      rezepteRendern();
    };
    // Import von Betty Bossi, Fooby usw.: gespeichertes Rezept direkt zum Eintrag hinzufuegen
    const webImport = (q = '') => webRezeptDialog({
      q, titel: 'Rezept aus dem Web hinzufügen', knopf: 'Speichern und hinzufügen',
      beiGespeichert: (r) => { rezeptCache.set(r.id, r); rezeptDazu(r); mengenRendern(); },
    });
    $('#m-rez-web', el).onclick = () => webImport($('#m-rez-suche', el).value.trim());
    autocomplete($('#m-rez-suche', el), async (q) => {
      const r = await api('api/rezepte.php?aktion=liste&q=' + encodeURIComponent(q));
      const lokal = r.rezepte.slice(0, 15).map((x) => ({ ...x, label: `${esc(x.name)} <span class="unter">für ${x.portionen}${x.tags ? ' · ' + esc(x.tags) : ''}</span>` }));
      return q.length >= 2 ? [...lokal, { web: true, label: `<span class="ac-web">🔎 «${esc(q)}» im Web suchen <span class="unter">Betty Bossi, Fooby, Swissmilk, Schweizer Brot</span></span>` }] : lokal;
    }, async (r) => {
      if (r.web) { const q = $('#m-rez-suche', el).value.trim(); $('#m-rez-suche', el).value = ''; webImport(q); return; }
      $('#m-rez-suche', el).value = '';
      rezeptDazu(r);
      toast(`«${r.name}» hinzugefügt – weiteres Rezept suchen oder speichern`, 'ok', 2500);
      try { await rezepteVorladen([r.id]); } catch { /* Vorschau fehlt halt */ }
      mengenRendern();
    }, { leerAnzeigen: true, minZeichen: 0 });
    $('#m-art-neu', el).onclick = () => {
      $('#m-artikel', el).insertAdjacentHTML('beforeend', artikelZeile({ pro_person: false }));
      const z = $$('.art-zeile', el).pop();
      artikelVerdrahten(z);
      $('[data-f=name]', z).focus();
    };
    $$('#m-pers, [data-m-g]', el).forEach((i) => i.addEventListener('input', () => { persSummary(); rezepteRendern(); mengenRendern(); }));
    if (diverses && !e.artikel.length) $('#m-art-neu', el).click();
  }
  persSummary();
  mengenRendern();
  preisBadges(el, '.art-zeile', P.daten.plan);
  rezepteVorladen(e.rezepte.map((r) => r.rezept_id)).then(mengenRendern).catch(() => {});
  if (neu) setTimeout(() => $('#m-titel', el).focus(), 40);
}

// ======================================================================= Einstellungen
/** Auswahl der Migros-Genossenschaft; leer = wie der Verein */
function regionFeld(m, dis) {
  const regionen = Object.entries(m.regionen || {});
  return `<div class="feld"><label>Migros-Region (Genossenschaft)</label>
    <select class="eingabe" id="e-region" ${dis}><option value="">Wie Verein: ${esc(m.regionen[m.verein] || m.verein)}</option>
      ${regionen.map(([c, n]) => `<option value="${esc(c)}" ${m.region === c ? 'selected' : ''}>${esc(n)}</option>`).join('')}</select>
    <div class="hilfe">Bestimmt Sortiment und regionale Preise der Migros (Gemüse, Brot …) in Kosten und Bestellliste. Eine neue Region liest der Crawler beim nächsten Lauf mit.</div></div>`;
}

/** Laeden, in denen der Plan einkauft: alle angekreuzt = alle Laeden (auch kuenftige). «Eigener Laden» gilt immer. */
function laedenFeld() {
  return `<div class="feld"><label>Einkaufen bei</label>
    <div id="e-laeden"><span class="spinner"></span></div>
    <div class="hilfe">Kosten, Bestellliste und Produktzuordnung in diesem Plan zeigen nur Produkte dieser Läden. Von Hand erfasste Preise («Eigener Laden») stehen immer zur Verfügung.</div></div>`;
}
async function laedenFeldFuellen(p, dis) {
  const box = $('#e-laeden');
  let shops;
  try { shops = await shopsLaden(); } catch (e) { box.textContent = e.message; return; }
  if (!box.isConnected) return;
  box.innerHTML = `${shops.filter((s) => s.code !== 'eigen').map((s) => `<label class="check"><input type="checkbox" data-laden="${esc(s.code)}" ${!p.laeden || p.laeden.includes(s.code) ? 'checked' : ''} ${dis}> ${shopPill(s.code)}</label>`).join('')}
    <label class="check" title="Von Hand erfasste Preise gelten immer"><input type="checkbox" checked disabled> ${shopPill('eigen')}</label>`;
}
/** -> null (alle Laeden) oder Liste der Codes */
function laedenLesen() {
  const boxen = $$('#e-laeden [data-laden]');
  if (!boxen.length || boxen.every((b) => b.checked)) return null;
  return boxen.filter((b) => b.checked).map((b) => b.dataset.laden);
}

function einstellungenRendern() {
  const ziel = $('#plan-inhalt');
  const p = P.daten.plan;
  const v = kannVerwalten();
  const dis = v ? '' : 'disabled';
  ziel.innerHTML = `
    ${!v ? '<div class="hinweis info" style="margin-bottom:16px">Nur Plan-Verantwortliche können die Einstellungen ändern.</div>' : ''}
    <div class="einst-raster">
      <section class="karte pad">
        <h2>Plan</h2>
        <div class="feld"><label>Name</label><input class="eingabe" id="e-name" value="${esc(p.name)}" ${dis}></div>
        <div class="raster-3">
          <div class="feld"><label>Erster Tag</label><input class="eingabe" type="date" id="e-start" value="${p.start_datum}" ${dis}></div>
          <div class="feld"><label>Letzter Tag</label><input class="eingabe" type="date" id="e-ende" value="${p.end_datum}" ${dis}></div>
          <div class="feld"><label>Personen</label><input class="eingabe" value="${p.personen} (aus Gruppen)" disabled></div>
        </div>
        <div class="feld versteckt" id="e-verschieben">
          <label>Startdatum geändert – was passiert mit den geplanten Einträgen?</label>
          <label class="check"><input type="radio" name="e-mv" value="1" checked> mitverschieben (Tag 1 bleibt Tag 1)</label>
          <label class="check"><input type="radio" name="e-mv" value="0"> auf ihrem Kalenderdatum lassen</label>
        </div>
        <div class="feld"><label>Beschreibung</label><textarea class="eingabe" id="e-beschr" rows="3" ${dis}>${esc(p.beschreibung || '')}</textarea></div>
        ${laedenFeld()}
        ${regionFeld(P.daten.migros, dis)}
        ${v ? '<button class="btn primaer" id="e-plan-btn">Speichern</button>' : ''}
      </section>

      <section class="karte pad">
        <h2>Personengruppen</h2>
        <p class="unter">Pro Gruppe Anzahl und <b>Essfaktor</b> (1 = normale Portion). Portionen = Anzahl × Faktor. Pro Tag und pro Mahlzeit kann die Anzahl abweichen.</p>
        <div class="zeile gr-kopf"><span>Gruppe</span><span class="r">Anzahl</span><span class="r">Faktor</span><span class="r">Portionen</span><span></span></div>
        <div id="e-gruppen"></div>
        <div class="unter" id="e-gr-total" style="margin:6px 0"></div>
        ${v ? '<div class="zeile-flex" style="margin-top:10px"><button class="btn klein" id="e-gr-neu">+ Gruppe</button><button class="btn klein" id="e-gr-stufen" title="Wölfe, Pfadis, Pios, Leitung mit Vorschlagsfaktoren">Pfadi-Stufen einfügen</button><span class="spacer"></span><button class="btn primaer" id="e-gr-btn">Gruppen speichern</button></div>' : ''}
      </section>

      <section class="karte pad">
        <h2>Zeilen im Wochenplan</h2>
        <p class="unter">Mahlzeiten und «Diverses»-Zeilen für Verbrauchsmaterial. Reihenfolge mit ↑↓. Die Zeit ist nur der Standard – pro Tag lässt sie sich direkt im Wochenplan ändern.</p>
        <div id="e-typen"></div>
        ${v ? '<div class="zeile-flex" style="margin-top:10px"><button class="btn klein" id="e-typ-neu">+ Zeile</button><span class="spacer"></span><button class="btn primaer" id="e-typen-btn">Zeilen speichern</button></div>' : ''}
      </section>

      <section class="karte pad">
        <h2>Kategorien</h2>
        <p class="unter">Farbige Markierung der Einträge, z.B. Vegi, Grill, Picknick.</p>
        <div id="e-kats"></div>
        ${v ? '<div class="zeile-flex" style="margin-top:10px"><button class="btn klein" id="e-kat-neu">+ Kategorie</button><span class="spacer"></span><button class="btn primaer" id="e-kats-btn">Kategorien speichern</button></div>' : ''}
      </section>

      <section class="karte pad">
        <h2>Mitglieder</h2>
        <p class="unter"><b>Verantwortlich</b>: alles inkl. Einstellungen · <b>Mitglied</b>: planen · <b>Gast</b>: nur lesen</p>
        <div id="e-mitglieder"></div>
        ${v ? '<div class="zeile-flex" style="margin-top:10px"><input class="eingabe" id="e-mg-suche" placeholder="Person suchen (Name oder Benutzername) …" style="flex:1;min-width:200px"></div>' : ''}
      </section>

      ${ncAktiv() ? `<section class="karte pad"><h2>Nextcloud-Ordner</h2><div id="e-nc"><div class="lade"><span class="spinner"></span></div></div></section>` : ''}

      <section class="karte pad">
        <h2>Plan kopieren oder löschen</h2>
        <p class="unter">Eine Kopie übernimmt Zeilen, Kategorien, Tagesangaben und alle Einträge – praktisch fürs nächste Lager.</p>
        <div class="zeile-flex">
          <button class="btn" id="e-kopieren">Plan kopieren …</button>
          ${v ? '<button class="btn gefahr" id="e-loeschen">Plan löschen …</button>' : `<button class="btn gefahr" id="e-austreten">Plan verlassen</button>`}
        </div>
      </section>
    </div>`;

  // ---------- Plan
  laedenFeldFuellen(p, dis);
  if (v) {
    $('#e-start').oninput = () => $('#e-verschieben').classList.toggle('versteckt', $('#e-start').value === p.start_datum);
    $('#e-plan-btn').onclick = async (ev) => {
      const btn = ev.currentTarget;
      const daten = {
        name: $('#e-name').value, start_datum: $('#e-start').value, end_datum: $('#e-ende').value,
        beschreibung: $('#e-beschr').value, mitverschieben: ($('input[name=e-mv]:checked')?.value ?? '1') === '1',
        migros_region: $('#e-region').value,
      };
      if ($('#e-laeden [data-laden]')) daten.laeden = laedenLesen();
      spinnerBtn(btn, true);
      try {
        try {
          P.daten = await api('api/plaene.php?aktion=speichern&id=' + P.id, { body: daten });
        } catch (err) {
          if (err.status !== 409 || !err.daten?.ausserhalb) throw err;
          if (!(await bestaetigen('Einträge ausserhalb', esc(err.message) + ' Trotzdem speichern?', 'Speichern und löschen', 'gefahr'))) return;
          P.daten = await api('api/plaene.php?aktion=speichern&id=' + P.id, { body: { ...daten, erzwingen: true } });
        }
        P.geladenUm = Date.now();
        toast('Plan gespeichert', 'ok');
        rahmenRendern();
      } catch (err) { toast(err.message, 'fehler', 6000); }
      finally { if (btn.isConnected) spinnerBtn(btn, false); }
    };
  }

  // ---------- Personengruppen
  let gruppen = klon(P.daten.gruppen);
  const gruppenRendern = () => {
    $('#e-gruppen').innerHTML = gruppen.map((g, i) => `<div class="zeile gr-zeile" data-i="${i}">
      <input class="eingabe" data-f="name" value="${esc(g.name)}" placeholder="z.B. Wölfe" ${dis}>
      <input class="eingabe r" data-f="anzahl" type="number" min="0" value="${g.anzahl}" ${dis}>
      <input class="eingabe r" data-f="faktor" type="number" min="0.05" max="10" step="0.05" value="${g.faktor}" ${dis}>
      <span class="r gr-port">${zahlText((Number(g.anzahl) || 0) * (Number(g.faktor) || 0))}</span>
      ${v ? '<button class="mini" data-weg title="Entfernen">×</button>' : '<span></span>'}
    </div>`).join('');
    const total = gruppen.reduce((s2, g) => s2 + (Number(g.anzahl) || 0), 0);
    const port = gruppen.reduce((s2, g) => s2 + (Number(g.anzahl) || 0) * (Number(g.faktor) || 0), 0);
    $('#e-gr-total').textContent = `Total ${total} Personen · ${zahlText(port)} Portionen (Standard pro Mahlzeit)`;
    $$('.gr-zeile').forEach((z) => {
      const i = Number(z.dataset.i);
      $$('[data-f]', z).forEach((f) => { f.oninput = () => { gruppen[i][f.dataset.f] = f.value; $('.gr-port', z).textContent = zahlText((Number(gruppen[i].anzahl) || 0) * (Number(gruppen[i].faktor) || 0)); const t2 = gruppen.reduce((s2, g) => s2 + (Number(g.anzahl) || 0), 0); const p2 = gruppen.reduce((s2, g) => s2 + (Number(g.anzahl) || 0) * (Number(g.faktor) || 0), 0); $('#e-gr-total').textContent = `Total ${t2} Personen · ${zahlText(p2)} Portionen (Standard pro Mahlzeit)`; }; });
      if (v) $('[data-weg]', z).onclick = () => { gruppen.splice(i, 1); gruppenRendern(); };
    });
  };
  gruppenRendern();
  if (v) {
    $('#e-gr-neu').onclick = () => { gruppen.push({ name: '', anzahl: 0, faktor: 1 }); gruppenRendern(); $$('.gr-zeile [data-f=name]').pop().focus(); };
    $('#e-gr-stufen').onclick = () => {
      const vorschlag = [['Wölfe', 0.7], ['Pfadis', 1], ['Pios', 1.2], ['Leitung', 1.2]];
      const namen = new Set(gruppen.map((g) => g.name.toLowerCase()));
      // eine leere Standardgruppe "Teilnehmende" ersetzen
      if (gruppen.length === 1 && gruppen[0].name === 'Teilnehmende' && !Number(gruppen[0].anzahl)) gruppen = [];
      for (const [name, faktor] of vorschlag) if (!namen.has(name.toLowerCase())) gruppen.push({ name, anzahl: 0, faktor });
      gruppenRendern();
      toast('Faktoren sind Vorschläge – bitte Anzahl eintragen und Faktoren prüfen', '', 5000);
    };
    $('#e-gr-btn').onclick = async (ev) => {
      const btn = ev.currentTarget;
      spinnerBtn(btn, true);
      try {
        const r = await api('api/plaene.php?aktion=gruppen&id=' + P.id, { body: { gruppen: gruppen.map((g) => ({ id: g.id, name: g.name, anzahl: g.anzahl, faktor: g.faktor })) } });
        await datenLaden(); // entfernte Gruppen verschwinden auch an Tagen/Eintraegen
        gruppen = klon(P.daten.gruppen);
        P.daten.plan = r.plan;
        rahmenRendern();
        toast('Personengruppen gespeichert', 'ok');
      } catch (err) { toast(err.message, 'fehler', 6000); spinnerBtn(btn, false); }
    };
  }

  // ---------- Zeilen
  let typen = klon(P.daten.typen);
  const typenRendern = () => {
    $('#e-typen').innerHTML = typen.map((t, i) => `<div class="zeile typ-zeile" data-i="${i}">
      <input class="eingabe" data-f="name" value="${esc(t.name)}" placeholder="Name" ${dis}>
      <select class="eingabe" data-f="art" ${dis}><option value="mahlzeit" ${t.art === 'mahlzeit' ? 'selected' : ''}>Mahlzeit</option><option value="diverses" ${t.art === 'diverses' ? 'selected' : ''}>Diverses</option></select>
      <input class="eingabe" data-f="zeit" type="time" title="Standardzeit" value="${esc(t.zeit || '')}" ${dis}>
      ${v ? `<button class="mini" data-hoch ${i === 0 ? 'disabled' : ''} title="Nach oben">↑</button><button class="mini" data-runter ${i === typen.length - 1 ? 'disabled' : ''} title="Nach unten">↓</button><button class="mini" data-weg title="Entfernen">×</button>` : ''}
    </div>`).join('');
    $$('.typ-zeile').forEach((z) => {
      const i = Number(z.dataset.i);
      $$('[data-f]', z).forEach((f) => { f.oninput = () => { typen[i][f.dataset.f] = f.value; }; });
      if (!v) return;
      $('[data-hoch]', z).onclick = () => { [typen[i - 1], typen[i]] = [typen[i], typen[i - 1]]; typenRendern(); };
      $('[data-runter]', z).onclick = () => { [typen[i + 1], typen[i]] = [typen[i], typen[i + 1]]; typenRendern(); };
      $('[data-weg]', z).onclick = () => { typen.splice(i, 1); typenRendern(); };
    });
  };
  typenRendern();
  if (v) {
    $('#e-typ-neu').onclick = () => { typen.push({ name: '', art: 'mahlzeit', zeit: '' }); typenRendern(); $$('.typ-zeile [data-f=name]').pop().focus(); };
    $('#e-typen-btn').onclick = async (ev) => {
      const btn = ev.currentTarget;
      const body = { typen: typen.map((t) => ({ id: t.id, name: t.name, art: t.art, zeit: t.zeit })) };
      spinnerBtn(btn, true);
      try {
        let r;
        try { r = await api('api/plaene.php?aktion=zeilen&id=' + P.id, { body }); }
        catch (err) {
          if (err.status !== 409) throw err;
          if (!(await bestaetigen('Zeilen entfernen', esc(err.message), 'Entfernen und Einträge löschen', 'gefahr'))) return;
          r = await api('api/plaene.php?aktion=zeilen&id=' + P.id, { body: { ...body, erzwingen: true } });
        }
        await datenLaden();
        typen = klon(P.daten.typen);
        typenRendern();
        toast('Zeilen gespeichert', 'ok');
      } catch (err) { toast(err.message, 'fehler', 6000); }
      finally { if (btn.isConnected) spinnerBtn(btn, false); }
    };
  }

  // ---------- Kategorien
  let kats = klon(P.daten.kategorien);
  const katsRendern = () => {
    $('#e-kats').innerHTML = kats.length ? kats.map((k, i) => `<div class="zeile kat-zeile" data-i="${i}">
      <input type="color" data-f="farbe" value="${esc(k.farbe)}" ${dis}>
      <input class="eingabe" data-f="name" value="${esc(k.name)}" placeholder="Name" ${dis}>
      ${v ? '<button class="mini" data-weg title="Entfernen">×</button>' : ''}
    </div>`).join('') : '<div class="unter leer-klein">Keine Kategorien.</div>';
    $$('.kat-zeile').forEach((z) => {
      const i = Number(z.dataset.i);
      $$('[data-f]', z).forEach((f) => { f.oninput = () => { kats[i][f.dataset.f] = f.value; }; });
      if (v) $('[data-weg]', z).onclick = () => { kats.splice(i, 1); katsRendern(); };
    });
  };
  katsRendern();
  if (v) {
    const farben = ['#c2410c', '#0369a1', '#15803d', '#7c3aed', '#a16207', '#be185d', '#0f766e', '#4b5563'];
    $('#e-kat-neu').onclick = () => { kats.push({ name: '', farbe: farben[kats.length % farben.length] }); katsRendern(); $$('.kat-zeile [data-f=name]').pop().focus(); };
    $('#e-kats-btn').onclick = async (ev) => {
      const btn = ev.currentTarget;
      spinnerBtn(btn, true);
      try {
        const r = await api('api/plaene.php?aktion=kategorien&id=' + P.id, { body: { kategorien: kats } });
        P.daten.kategorien = r.kategorien;
        await datenLaden(); // entfernte Kategorien verschwinden auch an den Eintraegen
        kats = klon(P.daten.kategorien);
        katsRendern();
        toast('Kategorien gespeichert', 'ok');
      } catch (err) { toast(err.message, 'fehler', 6000); }
      finally { if (btn.isConnected) spinnerBtn(btn, false); }
    };
  }

  // ---------- Mitglieder
  const mitgliederRendern = () => {
    $('#e-mitglieder').innerHTML = P.daten.mitglieder.map((m) => `<div class="zeile mg-zeile">
      <span><b>${esc(m.name)}</b> <span class="unter">${esc(m.username)}</span>${m.user_id === S.me.user.id ? ' <span class="pill">du</span>' : ''}</span>
      ${v ? `<select class="eingabe" data-rolle="${m.user_id}">${Object.entries(ROLLEN_TEXT).map(([k, t]) => `<option value="${k}" ${k === m.rolle ? 'selected' : ''}>${t}</option>`).join('')}</select>
             <button class="mini" data-mweg="${m.user_id}" title="Entfernen">×</button>` : `<span class="pill rolle-${esc(m.rolle)}">${esc(ROLLEN_TEXT[m.rolle])}</span>`}
    </div>`).join('');
    $$('[data-rolle]').forEach((s) => {
      s.onchange = async () => {
        try { P.daten.mitglieder = (await api('api/plaene.php?aktion=mitglied&id=' + P.id, { body: { user_id: Number(s.dataset.rolle), rolle: s.value } })).mitglieder; toast('Rolle geändert', 'ok'); }
        catch (err) { toast(err.message, 'fehler', 6000); }
        mitgliederRendern();
      };
    });
    $$('[data-mweg]').forEach((b) => {
      b.onclick = async () => {
        const uid = Number(b.dataset.mweg);
        if (!(await bestaetigen('Mitglied entfernen', `${esc(P.daten.mitglieder.find((m) => m.user_id === uid)?.name)} aus dem Plan entfernen?`, 'Entfernen', 'gefahr'))) return;
        try {
          P.daten.mitglieder = (await api('api/plaene.php?aktion=mitglied_entfernen&id=' + P.id, { body: { user_id: uid } })).mitglieder;
          if (uid === S.me.user.id && !S.me.user.admin) { location.hash = '#/'; return; }
        } catch (err) { toast(err.message, 'fehler', 6000); }
        mitgliederRendern();
      };
    });
  };
  mitgliederRendern();
  if (v) {
    autocomplete($('#e-mg-suche'), async (q) => {
      const r = await api(`api/plaene.php?aktion=benutzer_suche&id=${P.id}&q=${encodeURIComponent(q)}`);
      const schon = new Set(P.daten.mitglieder.map((m) => m.user_id));
      return r.benutzer.filter((b) => !schon.has(b.id)).map((b) => ({ ...b, label: `${esc(b.name)} <span class="unter">${esc(b.username)}</span>` }));
    }, async (b) => {
      $('#e-mg-suche').value = '';
      try {
        P.daten.mitglieder = (await api('api/plaene.php?aktion=mitglied&id=' + P.id, { body: { user_id: b.id, rolle: 'mitglied' } })).mitglieder;
        toast(b.name + ' hinzugefügt', 'ok');
        mitgliederRendern();
      } catch (err) { toast(err.message, 'fehler'); }
    }, { minZeichen: 2 });
  }

  // ---------- Nextcloud
  if (ncAktiv()) ncAbschnitt($('#e-nc'));

  // ---------- Kopieren / Loeschen
  $('#e-kopieren').onclick = () => {
    modal({
      titel: 'Plan kopieren',
      inhalt: `<div class="feld"><label>Name der Kopie</label><input class="eingabe" id="k-name" value="${esc(p.name + ' (Kopie)')}"></div>
        <div class="feld"><label>Erster Tag der Kopie</label><input class="eingabe" type="date" id="k-start" value="${p.start_datum}">
        <span class="hilfe">Die Kopie hat gleich viele Tage (${p.tage_anzahl}); alle Einträge wandern mit.</span></div>`,
      knoepfe: [
        { text: 'Abbrechen', wert: null },
        { text: 'Kopieren', klasse: 'primaer', aktion: async (el) => {
          const r = await api('api/plaene.php?aktion=kopieren&id=' + P.id, { body: { name: $('#k-name', el).value, start_datum: $('#k-start', el).value } });
          toast('Kopie erstellt', 'ok');
          location.hash = '#/plan/' + r.id;
        } },
      ],
    });
  };
  if ($('#e-loeschen')) {
    $('#e-loeschen').onclick = async () => {
      if (!(await bestaetigen('Plan löschen', `«${esc(p.name)}» mit allen ${P.daten.mahlzeiten.length} Einträgen endgültig löschen? Rezepte bleiben erhalten.`, 'Endgültig löschen', 'gefahr'))) return;
      try { await api('api/plaene.php?aktion=loeschen&id=' + P.id, { body: {} }); P.daten = null; toast('Plan gelöscht'); location.hash = '#/'; }
      catch (err) { toast(err.message, 'fehler'); }
    };
  }
  if ($('#e-austreten')) {
    $('#e-austreten').onclick = async () => {
      if (!(await bestaetigen('Plan verlassen', 'Du verlierst den Zugriff auf diesen Plan, bis dich jemand wieder hinzufügt.', 'Verlassen', 'gefahr'))) return;
      try { await api('api/plaene.php?aktion=mitglied_entfernen&id=' + P.id, { body: { user_id: S.me.user.id } }); P.daten = null; location.hash = '#/'; }
      catch (err) { toast(err.message, 'fehler', 6000); }
    };
  }
}

async function ncAbschnitt(ziel) {
  const p = P.daten.plan;
  const v = kannVerwalten();
  if (!ncVerbunden()) {
    ziel.innerHTML = `<p class="unter">Optional: Exporte landen automatisch in einem Nextcloud-Ordner, den das ganze Team sieht.${p.nc_ordner ? ` Gewählter Ordner: <b>${esc(p.nc_ordner.pfad)}</b>.` : ''}</p>
      <button class="btn" id="nc-verb">Nextcloud verbinden</button>`;
    $('#nc-verb').onclick = () => ncVerbinden();
    return;
  }
  let st = { status: 'kein_ordner' };
  if (p.nc_ordner) {
    try { st = await api('api/plaene.php?aktion=nc_status&id=' + P.id); } catch (e) { st = { status: 'fehler', meldung: e.message }; }
  }
  if (!ziel.isConnected) return;
  const text = {
    ok: `Ordner: <b>${esc(st.pfad)}</b> ${st.schreiben ? '<span class="pill schreiben">✎ Schreiben</span>' : '<span class="pill lesen">👁 nur lesen</span>'}`,
    kein_ordner: 'Noch kein Ordner gewählt.',
    kein_zugriff: `Du hast keinen Zugriff auf den gewählten Ordner${p.nc_ordner ? ` (bei der Person, die ihn gewählt hat: ${esc(p.nc_ordner.pfad)})` : ''}.`,
    keine_verbindung: 'Nextcloud ist nicht verbunden.',
    fehler: esc(st.meldung || 'Fehler'),
  }[st.status] || esc(st.meldung || '');
  ziel.innerHTML = `<p>${text}</p>
    ${v ? `<div class="zeile-flex"><button class="btn" id="nc-wahl">${p.nc_ordner ? 'Ordner ändern …' : 'Ordner wählen …'}</button>${p.nc_ordner ? '<button class="btn gefahr" id="nc-weg">Zuordnung entfernen</button>' : ''}</div>` : ''}`;
  if (!v) return;
  $('#nc-wahl').onclick = async () => {
    const o = await ordnerWaehlen({ start: st.pfad || null, hinweis: 'Wähle einen Ordner, den das Küchen- oder Leitungsteam sieht. Dorthin schreibt der Export den Menüplan (CSV und JSON).' });
    if (!o) return;
    try {
      const r = await api('api/plaene.php?aktion=nc_ordner&id=' + P.id, { body: { fileid: o.fileid, pfad: o.pfad } });
      P.daten.plan = r.plan;
      toast('Ordner gewählt', 'ok');
      ncAbschnitt(ziel);
    } catch (e) { toast(e.message, 'fehler'); }
  };
  if ($('#nc-weg')) {
    $('#nc-weg').onclick = async () => {
      const r = await api('api/plaene.php?aktion=nc_ordner&id=' + P.id, { body: { fileid: null } });
      P.daten.plan = r.plan;
      ncAbschnitt(ziel);
    };
  }
}

// ======================================================================= Export
function exportRendern() {
  const ziel = $('#plan-inhalt');
  const p = P.daten.plan;
  const ungespeichert = p.export_at && p.geaendert_at && p.geaendert_at > p.export_at;
  ziel.innerHTML = `
    <div class="einst-raster">
      <section class="karte pad">
        <h2>Herunterladen</h2>
        <p class="unter">Der Menüplan als Tabelle (CSV, öffnet in Excel) oder als vollständige Daten (JSON, inkl. Rezepte – z.B. als Backup oder für eine spätere Schnittstelle).</p>
        <div class="zeile-flex">
          <a class="btn primaer" href="api/plaene.php?aktion=export&format=csv&id=${p.id}">⬇ Menüplan (CSV)</a>
          <a class="btn" href="api/plaene.php?aktion=export&format=json&id=${p.id}">⬇ Daten (JSON)</a>
        </div>
      </section>
      ${ncAktiv() ? `<section class="karte pad">
        <h2>Nach Nextcloud</h2>
        ${p.nc_ordner ? `<p class="unter">Schreibt CSV und JSON in <b>${esc(p.nc_ordner.pfad)}</b>. Bestehende Dateien werden überschrieben.</p>` : '<p class="unter">Zuerst unter <a href="#/plan/' + p.id + '/einstellungen">Einstellungen</a> einen Nextcloud-Ordner wählen.</p>'}
        ${p.export_status ? `<div class="hinweis ${p.export_status === 'ok' ? 'ok' : 'fehler'}" style="margin-bottom:12px"><div>${esc(p.export_meldung || '')}${p.export_at ? `<div class="unter">Letzter erfolgreicher Export: ${esc(zeit(p.export_at))}</div>` : ''}</div></div>` : ''}
        ${ungespeichert ? '<div class="hinweis warn" style="margin-bottom:12px">Der Plan wurde seit dem letzten Export geändert.</div>' : ''}
        ${!ncVerbunden() ? '<button class="btn" id="x-nc-verb">Nextcloud verbinden</button>' : `<button class="btn primaer" id="x-nc" ${p.nc_ordner && kannPlanen() ? '' : 'disabled'}>Jetzt nach Nextcloud exportieren</button>`}
      </section>` : ''}
      <section class="karte pad gedimmt">
        <h2>Bald</h2>
        <ul class="bald">
          <li><b>Einkaufsliste</b> – Mengen über frei wählbare Tage zusammenrechnen, nach Abteilung gruppiert</li>
          <li><b>Menüplan als PDF</b> – zum Aufhängen im Lager</li>
        </ul>
        <p class="unter">Die Artikel haben schon eine Abteilung (unter <a href="#/artikel">Artikel</a> pflegen), damit die Einkaufsliste später sauber gruppiert.</p>
      </section>
    </div>`;
  if ($('#x-nc-verb')) $('#x-nc-verb').onclick = () => ncVerbinden();
  if ($('#x-nc')) {
    $('#x-nc').onclick = async (ev) => {
      const btn = ev.currentTarget;
      spinnerBtn(btn, true);
      try {
        const r = await api('api/plaene.php?aktion=nc_export&id=' + P.id, { body: {} });
        P.daten.plan = r.plan;
        toast('✓ ' + r.meldung, 'ok');
      } catch (e) {
        if (e.daten?.plan) P.daten.plan = e.daten.plan;
        toast(e.message, 'fehler', 7000);
      }
      exportRendern();
    };
  }
}
