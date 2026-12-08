// Personen-, Portionen- und Mengenberechnung. MUSS identisch zu includes/mengen.php bleiben.
//
// Anzahl einer Gruppe bei einer Mahlzeit: mahlzeit.gruppen[g] ?? tag.gruppen[g] ?? gruppe.anzahl
// Personen  = Summe Anzahl
// Portionen = Summe Anzahl x gruppe.faktor   (z.B. Woelfe 0.7, Pios 1.2)
// Manuelle Portionen (mahlzeit.personen) ueberschreiben die Gruppen.
// Rezeptzeile: zutat.menge x (rezept-Portionen ?? Portionen) / rezept.portionen
// Zutaten: mahlzeitRezept.zutaten (fuer diesen Eintrag angepasst) ?? Zutaten des Rezepts
// Artikel: pro_person ? menge x Portionen : menge

const gesetzt = (v) => v !== null && v !== undefined && v !== '';

/** Anzahl einer Gruppe (Mahlzeit ?? Tag ?? Standard) */
export function gruppenAnzahl(g, mahlzeit, tag) {
  const m = mahlzeit?.gruppen?.[g.id];
  if (gesetzt(m)) return Number(m);
  const t = tag?.gruppen?.[g.id];
  if (gesetzt(t)) return Number(t);
  return Number(g.anzahl) || 0;
}

/** -> {personen, portionen} */
export function essenEffektiv(mahlzeit, tag, gruppen) {
  let personen = 0;
  let portionen = 0;
  for (const g of gruppen) {
    const n = gruppenAnzahl(g, mahlzeit, tag);
    personen += n;
    portionen += n * Number(g.faktor);
  }
  if (mahlzeit && gesetzt(mahlzeit.personen)) portionen = Number(mahlzeit.personen);
  return { personen, portionen: Math.round(portionen * 100) / 100 };
}

export function rezeptPersonen(mahlzeitRezept, personen) {
  return mahlzeitRezept.personen !== null && mahlzeitRezept.personen !== undefined && mahlzeitRezept.personen !== '' ? Number(mahlzeitRezept.personen) : personen;
}

/** Zutaten eines Rezepts in einem Eintrag: angepasste Liste ?? rezeptZutaten */
export function rezeptZutatenEffektiv(mahlzeitRezept, rezeptZutaten) {
  return Array.isArray(mahlzeitRezept.zutaten) ? mahlzeitRezept.zutaten : (rezeptZutaten || []);
}

export function mengeSkaliert(menge, personen, portionen) {
  if (menge === null || menge === undefined || menge === '') return null;
  return Number(menge) * personen / Math.max(1, Number(portionen) || 1);
}

export function mengeNormalisieren(menge, einheit) {
  if (menge !== null && menge !== undefined) {
    if (einheit === 'g' && menge >= 1000) return [menge / 1000, 'kg'];
    if (einheit === 'ml' && menge >= 1000) return [menge / 1000, 'l'];
    if (einheit === 'dl' && menge >= 10) return [menge / 10, 'l'];
  }
  return [menge, einheit];
}

export function zahlText(z) {
  const a = Math.abs(z);
  const dez = a < 10 ? 2 : a < 100 ? 1 : 0;
  let s = z.toFixed(dez);
  if (s.includes('.')) s = s.replace(/0+$/, '').replace(/\.$/, '');
  const [ganz, rest] = s.split('.');
  const g = ganz.replace(/\B(?=(\d{3})+(?!\d))/g, "'");
  return rest ? `${g}.${rest}` : g;
}

export function mengeText(menge, einheit) {
  const [m, e] = mengeNormalisieren(menge, einheit || '');
  if (m === null || m === undefined) return e || '';
  return `${zahlText(m)} ${e || ''}`.trim();
}

/** Eingabe "1'250,5" -> 1250.5 ; leer -> null ; ungueltig -> NaN */
export function zahlLesen(s) {
  const t = String(s ?? '').trim().replace(/['\s]/g, '').replace(',', '.');
  if (t === '') return null;
  return /^\d*\.?\d+$/.test(t) ? Number(t) : NaN;
}

/**
 * Summiert alle Mengen einer Mahlzeit (Rezepte + Artikel) je Artikel und Einheit.
 * rezepte: {rezept_id: {portionen, zutaten:[{name, menge, einheit, abteilung}]}}
 * mahlzeit.rezepte[i].zutaten (falls Liste) ersetzt die Zutaten des Rezepts
 * Rueckgabe: [{name, einheit, menge|null, abteilung, quellen:[...]}]
 */
export function mengenSumme(mahlzeit, personen, rezepte) {
  const map = new Map();
  const add = (name, einheit, menge, abteilung, quelle) => {
    if (!name) return;
    const k = name.toLowerCase() + '|' + (einheit || '');
    const e = map.get(k) || { name, einheit: einheit || '', menge: null, abteilung: abteilung || '', quellen: [] };
    if (menge !== null && menge !== undefined && !Number.isNaN(menge)) e.menge = (e.menge || 0) + menge;
    if (!e.quellen.includes(quelle)) e.quellen.push(quelle);
    map.set(k, e);
  };
  for (const mr of mahlzeit.rezepte || []) {
    const r = rezepte[mr.rezept_id];
    if (!r && !Array.isArray(mr.zutaten)) continue;
    const p = rezeptPersonen(mr, personen);
    const portionen = r ? r.portionen : mr.portionen;
    const name = r ? r.name : mr.name;
    for (const z of rezeptZutatenEffektiv(mr, r?.zutaten)) add(z.name, z.einheit, mengeSkaliert(z.menge, p, portionen), z.abteilung, name);
  }
  for (const a of mahlzeit.artikel || []) {
    const m = a.menge === null || a.menge === undefined || a.menge === '' ? null : Number(a.menge) * (a.pro_person ? personen : 1);
    add(a.name, a.einheit, m, a.abteilung, 'direkt');
  }
  return [...map.values()].sort((a, b) => a.name.localeCompare(b.name, 'de'));
}
