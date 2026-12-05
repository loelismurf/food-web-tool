// Gemeinsame Helfer: Zustand, API, Modal, Toast, Datum, Autocomplete

export const S = {
  me: null,
  csrf: '',
  dirty: false, // ungespeicherte Aenderungen (Rezepteditor, Einstellungen)
};

export const app = document.getElementById('app');

export const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
export const $ = (sel, root = document) => root.querySelector(sel);
export const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
export const klon = (o) => JSON.parse(JSON.stringify(o));
export const istAdmin = () => !!S.me?.user?.admin;
export const ncAktiv = () => !!S.me?.konfig?.nc_aktiv;
export const ncVerbunden = () => !!S.me?.nextcloud?.verbunden;

export function toast(text, art = '', dauer = 4200) {
  const el = document.createElement('div');
  el.className = 'toast ' + art;
  el.textContent = text;
  $('#toasts').appendChild(el);
  setTimeout(() => el.remove(), dauer);
}

let meNeuLaden = null; // wird von app.js gesetzt (zirkulaere Imports vermeiden)
export function setzeMeNeuLaden(fn) { meNeuLaden = fn; }

export async function api(url, opt = {}) {
  const headers = { 'X-CSRF-Token': S.csrf, Accept: 'application/json' };
  let body;
  if (opt.body !== undefined) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(opt.body); }
  const r = await fetch(url, { method: opt.method || (body ? 'POST' : 'GET'), headers, body, credentials: 'same-origin' });
  let j = null;
  try { j = await r.json(); } catch { /* keine JSON-Antwort */ }
  if (!r.ok) {
    if (r.status === 401 && !url.includes('aktion=login')) { S.me = { ...S.me, user: null }; location.hash = '#/login'; }
    if (j?.csrf && meNeuLaden) { await meNeuLaden(); } // neues CSRF-Token, naechster Versuch klappt
    const e = new Error(j?.fehler || `Fehler ${r.status}`);
    e.status = r.status;
    e.daten = j;
    throw e;
  }
  return j;
}

// ---------------------------------------------------------------- Datum
export const WOCHENTAGE_KURZ = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
export const WOCHENTAGE = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];

/** 'YYYY-MM-DD' -> Date (UTC, Mitternacht) */
export const dParse = (s) => new Date(s + 'T00:00:00Z');
export const dIso = (d) => d.toISOString().slice(0, 10);
export const dPlus = (s, n) => { const d = dParse(s); d.setUTCDate(d.getUTCDate() + n); return dIso(d); };
export const dDiff = (a, b) => Math.round((dParse(b) - dParse(a)) / 86400000);
export const heuteIso = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };

export function datum(s) {
  if (!s) return '';
  const [y, m, t] = s.slice(0, 10).split('-');
  return `${t}.${m}.${y}`;
}
export function datumKurz(s) {
  const d = dParse(s);
  return `${d.getUTCDate()}.${d.getUTCMonth() + 1}.`;
}
export function wochentag(s, kurz = true) {
  return (kurz ? WOCHENTAGE_KURZ : WOCHENTAGE)[dParse(s).getUTCDay()];
}
export function zeit(dt) {
  if (!dt) return '';
  const d = new Date(dt.replace(' ', 'T') + 'Z');
  return d.toLocaleString('de-CH', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}
export function zeitraum(von, bis) {
  return datum(von) + (bis && bis !== von ? ' – ' + datum(bis) : '');
}
/** ISO-Kalenderwoche */
export function kw(s) {
  const d = dParse(s);
  const tag = (d.getUTCDay() + 6) % 7;
  d.setUTCDate(d.getUTCDate() - tag + 3);
  const ersterDo = new Date(Date.UTC(d.getUTCFullYear(), 0, 4));
  return 1 + Math.round(((d - ersterDo) / 86400000 - 3 + ((ersterDo.getUTCDay() + 6) % 7)) / 7);
}

// ---------------------------------------------------------------- UI-Bausteine
export function spinnerBtn(btn, an) {
  if (!btn) return;
  if (an) { btn.dataset.text = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> ' + btn.dataset.text; }
  else { btn.disabled = false; if (btn.dataset.text) btn.innerHTML = btn.dataset.text; }
}

/**
 * Modal. knoepfe: [{text, klasse, wert} | {text, klasse, aktion: async (el) => wert|false}]
 * aktion gibt false zurueck = offen lassen. Liefert {el, schliessen, versprechen}.
 */
export function modal({ titel, inhalt, breit = false, knoepfe = [], links = [] }) {
  const hg = document.createElement('div');
  hg.className = 'modal-hg';
  const knopf = (k, i) => `<button class="btn ${k.klasse || ''}" data-k="${i}">${k.text}</button>`;
  hg.innerHTML = `<div class="modal ${breit ? 'breit' : ''}" role="dialog" aria-modal="true">
    <div class="m-kopf"><h2>${titel}</h2><button class="mini" data-x aria-label="Schliessen">×</button></div>
    <div class="m-inhalt">${inhalt}</div>
    ${knoepfe.length || links.length ? `<div class="m-fuss">${links.map((k, i) => knopf(k, 'l' + i)).join('')}<span class="spacer"></span>${knoepfe.map((k, i) => knopf(k, i)).join('')}</div>` : ''}
  </div>`;
  document.body.appendChild(hg);
  document.body.classList.add('modal-offen');
  let aufloesen;
  const versprechen = new Promise((r) => { aufloesen = r; });
  const schliessen = (wert = null) => {
    hg.remove();
    if (!$('.modal-hg')) document.body.classList.remove('modal-offen');
    document.removeEventListener('keydown', taste);
    aufloesen(wert);
  };
  const taste = (e) => { if (e.key === 'Escape' && hg === $$('.modal-hg').pop() && !$('.ac-liste:not([hidden])', hg)) schliessen(null); };
  document.addEventListener('keydown', taste);
  hg.addEventListener('mousedown', (e) => { if (e.target === hg) schliessen(null); });
  $('[data-x]', hg).onclick = () => schliessen(null);
  const verdrahten = (k, sel) => {
    $(`[data-k="${sel}"]`, hg).onclick = async (e) => {
      if (!k.aktion) return schliessen(k.wert ?? sel);
      const btn = e.currentTarget;
      try {
        spinnerBtn(btn, true);
        const r = await k.aktion(hg);
        if (r !== false) schliessen(r ?? true);
      } catch (err) { toast(err.message, 'fehler', 6000); }
      finally { if (btn.isConnected) spinnerBtn(btn, false); }
    };
  };
  knoepfe.forEach((k, i) => verdrahten(k, i));
  links.forEach((k, i) => verdrahten(k, 'l' + i));
  setTimeout(() => $('[autofocus], input:not([type=hidden]):not([disabled]),select:not([disabled]),textarea:not([disabled])', hg)?.focus(), 30);
  return { el: hg, schliessen, versprechen };
}

export function bestaetigen(titel, text, ja = 'OK', klasse = 'primaer') {
  return modal({ titel: esc(titel), inhalt: `<p>${text}</p>`, knoepfe: [{ text: 'Abbrechen', wert: false }, { text: ja, klasse, wert: true }] }).versprechen;
}

export function debounce(fn, ms = 250) {
  let t;
  return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); };
}

/**
 * Autocomplete an einem Input.
 * quelle(q) -> Promise<[{label (HTML), wert, ...}]>; beiWahl(eintrag) wird beim Auswaehlen aufgerufen.
 * optionen.minZeichen, optionen.leerAnzeigen (Liste auch bei leerem Feld)
 */
export function autocomplete(input, quelle, beiWahl, optionen = {}) {
  const min = optionen.minZeichen ?? 1;
  const wrap = document.createElement('div');
  wrap.className = 'ac-wrap';
  input.parentNode.insertBefore(wrap, input);
  wrap.appendChild(input);
  const liste = document.createElement('div');
  liste.className = 'ac-liste';
  liste.hidden = true;
  wrap.appendChild(liste);
  input.setAttribute('autocomplete', 'off');
  let eintraege = [];
  let aktiv = -1;
  let anfrage = 0;

  const zeigen = () => {
    liste.innerHTML = eintraege.map((e, i) => `<div class="ac-eintrag ${i === aktiv ? 'aktiv' : ''}" data-i="${i}">${e.label}</div>`).join('');
    liste.hidden = eintraege.length === 0;
  };
  const waehlen = (i) => {
    const e = eintraege[i];
    if (!e) return;
    liste.hidden = true;
    eintraege = [];
    beiWahl(e);
  };
  const laden = debounce(async () => {
    const q = input.value.trim();
    if (q.length < min && !optionen.leerAnzeigen) { eintraege = []; zeigen(); return; }
    const nr = ++anfrage;
    try {
      const r = await quelle(q);
      if (nr !== anfrage || document.activeElement !== input) return;
      eintraege = r;
      aktiv = r.length ? 0 : -1;
      zeigen();
    } catch { /* still */ }
  }, 180);

  input.addEventListener('input', laden);
  input.addEventListener('focus', () => { if (optionen.leerAnzeigen || input.value.trim().length >= min) laden(); });
  input.addEventListener('blur', () => setTimeout(() => { liste.hidden = true; }, 150));
  input.addEventListener('keydown', (e) => {
    if (liste.hidden) return;
    if (e.key === 'ArrowDown') { e.preventDefault(); aktiv = Math.min(aktiv + 1, eintraege.length - 1); zeigen(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); aktiv = Math.max(aktiv - 1, 0); zeigen(); }
    else if (e.key === 'Enter' && aktiv >= 0) { e.preventDefault(); waehlen(aktiv); }
    else if (e.key === 'Escape') { e.stopPropagation(); liste.hidden = true; }
  });
  liste.addEventListener('mousedown', (e) => {
    const el = e.target.closest('[data-i]');
    if (el) { e.preventDefault(); waehlen(Number(el.dataset.i)); }
  });
}

/** Autocomplete fuer Artikelnamen (fuellt optional ein Einheitenfeld, wenn leer). */
export function artikelAutocomplete(input, einheitInput) {
  autocomplete(input, async (q) => {
    const r = await api('api/rezepte.php?aktion=artikel_suche&q=' + encodeURIComponent(q));
    return r.artikel.map((a) => ({ ...a, label: `${esc(a.name)}${a.einheit ? ` <span class="unter">${esc(a.einheit)}</span>` : ''}${a.abteilung ? ` <span class="ac-neben">${esc(a.abteilung)}</span>` : ''}` }));
  }, (a) => {
    input.value = a.name;
    if (einheitInput && !einheitInput.value && a.einheit) einheitInput.value = a.einheit;
    input.dispatchEvent(new Event('change', { bubbles: true }));
    (einheitInput?.closest('.zeile, tr')?.querySelector('[data-f=menge]') || einheitInput)?.focus();
  });
}

/** <datalist> mit den Standard-Einheiten (einmal pro Seite). */
export function einheitenDatalist() {
  return `<datalist id="dl-einheiten">${(S.me?.konfig?.einheiten || []).map((e) => `<option value="${esc(e)}">`).join('')}</datalist>`;
}
