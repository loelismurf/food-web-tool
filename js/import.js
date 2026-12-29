// Rezepte von Websites: gemeinsame Suche (Betty Bossi, Fooby, Swissmilk, Schweizer Brot) und Import mit Vorschau.
// Backend: api/webrezepte.php (Suche, Index, Vorschau); gespeichert wird ueber api/rezepte.php?aktion=speichern.
import { $, $$, esc, api, modal, toast, debounce, istAdmin, artikelAutocomplete, einheitenDatalist, zeit } from './core.js';
import { zahlLesen } from './mengen.js';

const LINK = /^(https?:\/\/)?(www\.)?(bettybossi|fooby|swissmilk|schweizerbrot)\.ch\/\S+$/i;
const istLink = (s) => LINK.test(s.trim()) || /^https?:\/\/\S+$/i.test(s.trim());

// Index-Aktualisierung laeuft hoechstens einmal gleichzeitig (auch ueber mehrere Dialoge)
let indexLauf = null;
let indexAktuell = ''; // Name der Quelle, die gerade geladen wird
const indexHoerer = new Set();

function indexAktualisieren(status, erzwingen = false) {
  const offen = status.filter((s) => erzwingen || s.auto);
  if (!offen.length || indexLauf) return indexLauf;
  const fehler = [];
  indexLauf = (async () => {
    for (const s of offen) {
      indexAktuell = s.name;
      indexHoerer.forEach((f) => f());
      try { await api('api/webrezepte.php?aktion=index', { body: { quelle: s.quelle, erzwingen } }); }
      catch (e) { fehler.push(e.message); }
      indexAktuell = '';
      indexHoerer.forEach((f) => f(true));
    }
    if (fehler.length) toast('Suchindex: ' + fehler.join(' · '), 'fehler', 8000);
  })().finally(() => { indexLauf = null; indexHoerer.forEach((f) => f(true)); });
  return indexLauf;
}

/**
 * Dialog «Rezept aus dem Web».
 * q: Startsuche oder Link; knopf: Text des Speichern-Knopfs;
 * beiGespeichert(rezept): mit dem gespeicherten (oder schon vorhandenen) Rezept aus api/rezepte.php
 */
export function webRezeptDialog({ q = '', titel = 'Rezept aus dem Web', knopf = 'Rezept speichern', beiGespeichert } = {}) {
  let quelleFilter = '';
  let status = [];
  let treffer = [];
  let anfrage = 0;
  let entwurf = null; // Vorschau-Daten

  const dlg = modal({
    breit: true,
    titel: esc(titel),
    inhalt: `
      ${einheitenDatalist()}
      <div id="wr-suche-bereich">
        <input class="eingabe" id="wr-q" value="${esc(q)}" placeholder="Rezept suchen, z.B. Älplermagronen – oder Link einfügen" autofocus>
        <div class="wr-quellen" id="wr-quellen"></div>
        <div id="wr-index" class="wr-index"></div>
        <div id="wr-treffer"></div>
      </div>
      <div id="wr-vorschau" hidden></div>`,
    links: [{ text: '← Zur Suche', aktion: () => { zurSuche(); return false; } }],
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      { text: knopf, klasse: 'primaer', aktion: () => speichern() },
    ],
  });
  const el = dlg.el;
  // Bilder, die nicht laden, ausblenden (kein onerror-Attribut: die Content-Security-Policy verbietet Inline-Scripts)
  el.addEventListener('error', (e) => { if (e.target.tagName === 'IMG') e.target.remove(); }, true);
  const knopfSpeichern = $('[data-k="1"]', el);
  const knopfZurueck = $('[data-k="l0"]', el);
  const sucheEl = $('#wr-q', el);
  const modus = (vorschau) => {
    $('#wr-suche-bereich', el).hidden = vorschau;
    $('#wr-vorschau', el).hidden = !vorschau;
    knopfSpeichern.hidden = !vorschau;
    knopfZurueck.hidden = !vorschau;
  };
  modus(false);

  // ------------------------------------------------------------ Suche
  const quellenRendern = (anzahl) => {
    const summe = Object.values(anzahl || {}).reduce((a, b) => a + b, 0);
    const chip = (k, name, n) => `<button class="wr-chip ${quelleFilter === k ? 'aktiv' : ''}" data-q="${k}" ${k && !n ? 'disabled' : ''}>${esc(name)} <span>${n.toLocaleString('de-CH')}</span></button>`;
    $('#wr-quellen', el).innerHTML = anzahl
      ? chip('', 'Alle', summe) + status.map((s) => chip(s.quelle, s.name, anzahl[s.quelle] || 0)).join('')
      : '';
  };
  const indexRendern = () => {
    const ziel = $('#wr-index', el);
    if (!ziel) return;
    const leer = status.length && status.every((s) => !s.anzahl);
    const fehler = status.filter((s) => s.fehler);
    let html = '';
    if (indexLauf) {
      html = `<div class="hinweis info"><span class="spinner"></span> <span>Suchindex wird ${leer ? 'aufgebaut' : 'aktualisiert'}: <b>${esc(indexAktuell || '…')}</b>. Das kann bei Fooby rund eine Minute dauern – die Treffer erscheinen laufend.</span></div>`;
    } else if (leer) {
      html = '<div class="hinweis warn">Der Suchindex ist noch leer.</div>';
    }
    const stand = status.filter((s) => s.aktualisiert_at).map((s) => s.aktualisiert_at).sort()[0];
    html += `<details class="wr-index-details"><summary>Durchsucht: ${status.map((s) => `${esc(s.name)} ${s.anzahl.toLocaleString('de-CH')}`).join(' · ')}${stand ? ` · Stand ${esc(zeit(stand).slice(0, 10))}` : ''}</summary>
      <p class="unter">Die Suche läuft über einen eigenen Index aus den Rezept-Sitemaps der Websites (deren Suchfunktionen sind für Programme gesperrt).
      Er wird alle 14 Tage automatisch erneuert. Titel stammen aus der Webadresse; der genaue Titel erscheint in der Vorschau.</p>
      ${fehler.map((s) => `<p class="unter" style="color:var(--rot)">${esc(s.name)}: ${esc(s.fehler)}</p>`).join('')}
      ${istAdmin() ? `<button class="btn klein" id="wr-neu" ${indexLauf ? 'disabled' : ''}>Index jetzt neu laden</button>` : ''}
    </details>`;
    ziel.innerHTML = html;
    const neu = $('#wr-neu', ziel);
    if (neu) neu.onclick = () => { indexAktualisieren(status, true); indexRendern(); };
  };
  const trefferRendern = (meldung) => {
    const ziel = $('#wr-treffer', el);
    if (meldung) { ziel.innerHTML = `<div class="unter leer-klein">${meldung}</div>`; return; }
    ziel.innerHTML = treffer.length ? `<div class="wr-liste">${treffer.map((t, i) => `
      <div class="wr-karte" data-i="${i}" tabindex="0" role="button">
        <span class="wr-bild q-${esc(t.quelle)}">${t.bild ? `<img src="${esc(t.bild)}" alt="" loading="lazy" referrerpolicy="no-referrer">` : ''}<i>${esc(t.titel.slice(0, 1))}</i></span>
        <span class="wr-text"><b>${esc(t.titel)}</b>
          <span class="wr-meta"><span class="wr-q q-${esc(t.quelle)}">${esc(t.quelle_name)}</span>${t.rezept_id ? '<span class="pill schreiben">schon in der Sammlung</span>' : ''}</span></span>
        <a class="wr-extern" href="${esc(t.url)}" target="_blank" rel="noopener noreferrer" title="Auf ${esc(t.quelle_name)} öffnen">↗</a>
      </div>`).join('')}</div>`
      : '<div class="unter leer-klein">Nichts gefunden. Andere Schreibweise oder weniger Wörter versuchen.</div>';
  };

  const suchen = async () => {
    const text = sucheEl.value.trim();
    const nr = ++anfrage;
    if (istLink(text)) {
      quellenRendern(null);
      $('#wr-treffer', el).innerHTML = `<div class="wr-liste"><div class="wr-karte" data-link tabindex="0" role="button">
        <span class="wr-bild"><i>↓</i></span><span class="wr-text"><b>Rezept von diesem Link übernehmen</b><span class="wr-meta">${esc(text)}</span></span></div></div>`;
      return;
    }
    if (text.length < 2) {
      quellenRendern(null);
      if (!status.length) status = (await api('api/webrezepte.php?aktion=status')).index;
      if (nr !== anfrage) return;
      indexRendern();
      trefferRendern('Suchbegriff eingeben – gesucht wird gleichzeitig auf ' + (status.map((s) => esc(s.name)).join(', ') || 'allen Websites') + '. Oder einen Rezept-Link einfügen.');
      return;
    }
    try {
      const r = await api(`api/webrezepte.php?aktion=suche&q=${encodeURIComponent(text)}${quelleFilter ? '&quelle=' + quelleFilter : ''}`);
      if (nr !== anfrage) return;
      status = r.index;
      treffer = r.treffer;
      quellenRendern(r.anzahl);
      indexRendern();
      trefferRendern();
      if (status.some((s) => s.auto)) indexAktualisieren(status);
    } catch (e) {
      if (nr === anfrage) trefferRendern(esc(e.message));
    }
  };

  // Index-Fortschritt: Anzeige und nach jeder fertigen Quelle neu suchen
  const hoerer = (fertig) => {
    if (!el.isConnected) { indexHoerer.delete(hoerer); return; }
    indexRendern();
    if (fertig && !$('#wr-suche-bereich', el).hidden) suchen();
  };
  indexHoerer.add(hoerer);
  dlg.versprechen.then(() => indexHoerer.delete(hoerer));

  sucheEl.addEventListener('input', debounce(suchen, 220));
  sucheEl.addEventListener('paste', () => setTimeout(() => { if (istLink(sucheEl.value)) vorschau(sucheEl.value.trim()); }, 0));
  sucheEl.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    if (istLink(sucheEl.value)) vorschau(sucheEl.value.trim());
    else if (treffer[0]) vorschau(treffer[0].url);
  });
  $('#wr-quellen', el).addEventListener('click', (e) => {
    const b = e.target.closest('[data-q]');
    if (!b) return;
    quelleFilter = b.dataset.q;
    suchen();
  });
  const karteWaehlen = (k) => {
    if (k.dataset.link !== undefined) vorschau(sucheEl.value.trim());
    else vorschau(treffer[Number(k.dataset.i)].url);
  };
  $('#wr-treffer', el).addEventListener('click', (e) => {
    if (e.target.closest('.wr-extern')) return;
    const k = e.target.closest('.wr-karte');
    if (k) karteWaehlen(k);
  });
  $('#wr-treffer', el).addEventListener('keydown', (e) => {
    const k = e.target.closest('.wr-karte');
    if (k && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); karteWaehlen(k); }
  });

  function zurSuche() {
    modus(false);
    entwurf = null;
    sucheEl.focus();
  }

  // ------------------------------------------------------------ Vorschau
  const zutatZeile = (z = {}) => `<div class="zeile wv-zeile" title="${z.original ? esc('Original: ' + z.original) : ''}">
      <input class="eingabe r" data-f="menge" value="${z.menge ?? ''}" placeholder="Menge" inputmode="decimal">
      <input class="eingabe" data-f="einheit" value="${esc(z.einheit || '')}" placeholder="Einheit" list="dl-einheiten">
      <span class="wv-name"><input class="eingabe" data-f="name" value="${esc(z.name || '')}" placeholder="Zutat"><span class="pill neu" ${z.artikel_vorhanden ? 'hidden' : ''} title="Wird als neuer Artikel angelegt">neu</span></span>
      <input class="eingabe" data-f="notiz" value="${esc(z.notiz || '')}" placeholder="Notiz">
      <button class="mini" data-weg title="Entfernen" tabindex="-1">×</button>
      ${z.original ? `<div class="wv-original">${esc(z.original)}</div>` : ''}
    </div>`;

  const zeileVerdrahten = (z) => {
    const name = $('[data-f=name]', z);
    const pill = $('.pill.neu', z);
    artikelAutocomplete(name, $('[data-f=einheit]', z));
    $('[data-weg]', z).onclick = () => z.remove();
    // «neu» nur anzeigen, wenn es den Artikel (gleicher Name) noch nicht gibt
    name.addEventListener('change', async () => {
      const n = name.value.trim();
      if (!n) { pill.hidden = true; return; }
      try {
        const r = await api('api/rezepte.php?aktion=artikel_suche&q=' + encodeURIComponent(n));
        pill.hidden = r.artikel.some((a) => a.name.toLowerCase() === n.toLowerCase());
      } catch { /* egal */ }
    });
  };

  async function vorschau(url) {
    modus(true);
    knopfSpeichern.disabled = true;
    const ziel = $('#wr-vorschau', el);
    ziel.innerHTML = '<div class="lade"><span class="spinner"></span> Rezept wird geladen …</div>';
    let r;
    try {
      r = (await api('api/webrezepte.php?aktion=vorschau', { body: { url } })).rezept;
    } catch (e) {
      ziel.innerHTML = `<div class="hinweis fehler">${esc(e.message)}</div>
        <p class="unter">Link: <a href="${esc(url)}" target="_blank" rel="noopener noreferrer">${esc(url)}</a></p>`;
      return;
    }
    if ($('#wr-vorschau', el).hidden) return; // inzwischen zurueck zur Suche
    entwurf = r;
    knopfSpeichern.disabled = false;
    ziel.innerHTML = `
      <div class="wv-kopf">
        ${r.bild ? `<img class="wv-bild" src="${esc(r.bild)}" alt="" referrerpolicy="no-referrer">` : ''}
        <div class="wv-kopf-text">
          <div class="feld"><label>Name</label><input class="eingabe" id="wv-name" value="${esc(r.name)}"></div>
          <div class="unter">Quelle: <a href="${esc(r.quelle)}" target="_blank" rel="noopener noreferrer">${esc(r.quelle_name)} ↗</a></div>
        </div>
      </div>
      ${r.vorhanden ? `<div class="hinweis info"><span>Dieses Rezept ist schon in der Sammlung: <b>${esc(r.vorhanden.name)}</b></span>
        <div class="aktionen"><button class="btn klein" id="wv-vorhanden">Vorhandenes verwenden</button></div></div>` : ''}
      ${r.warnungen.map((w) => `<div class="hinweis warn">${esc(w)}</div>`).join('')}
      <div class="raster-2" style="margin-top:12px">
        <div class="feld"><label>Mengen gelten für (Portionen)</label><input class="eingabe" type="number" min="1" id="wv-portionen" value="${r.portionen}">
          ${r.portionen_text ? `<span class="hilfe">Angabe auf der Website: «${esc(r.portionen_text)}»</span>` : ''}</div>
        <div class="feld"><label>Stichworte</label><input class="eingabe" id="wv-tags" value="${esc(r.tags)}"></div>
      </div>
      <div class="abschnitt-kopf"><h3>Zutaten</h3>
        <span class="unter">Bitte kurz prüfen. <span class="pill neu">neu</span> = wird als neuer Artikel angelegt – mit einem bestehenden Artikel ersetzen, wenn es ihn schon unter anderem Namen gibt.</span>
        <label class="check klein"><input type="checkbox" id="wv-orig"> Originaltext</label></div>
      <div class="wv-kopf-zeile zeile"><span class="r">Menge</span><span>Einheit</span><span>Zutat</span><span>Notiz</span><span></span></div>
      <div id="wv-zutaten">${r.zutaten.map(zutatZeile).join('')}</div>
      <button class="btn klein" id="wv-neu" style="margin-top:6px">+ Zutat</button>
      <div class="feld" style="margin-top:14px"><label>Zubereitung</label><textarea class="eingabe" id="wv-zub" rows="8">${esc(r.zubereitung)}</textarea></div>`;
    $$('.wv-zeile', ziel).forEach(zeileVerdrahten);
    $('#wv-neu', ziel).onclick = () => {
      $('#wv-zutaten', ziel).insertAdjacentHTML('beforeend', zutatZeile({ artikel_vorhanden: true }));
      const z = $$('.wv-zeile', ziel).pop();
      zeileVerdrahten(z);
      $('[data-f=menge]', z).focus();
    };
    $('#wv-orig', ziel).onchange = (e) => $('#wv-zutaten', ziel).classList.toggle('mit-original', e.target.checked);
    if ($('#wv-vorhanden', ziel)) {
      $('#wv-vorhanden', ziel).onclick = async () => {
        try {
          const { rezept } = await api('api/rezepte.php?aktion=laden&id=' + r.vorhanden.id);
          await beiGespeichert?.(rezept);
          dlg.schliessen(rezept);
        } catch (e) { toast(e.message, 'fehler', 6000); }
      };
    }
  }

  async function speichern() {
    if (!entwurf) return false;
    const ziel = $('#wr-vorschau', el);
    const zutaten = [];
    for (const z of $$('.wv-zeile', ziel)) {
      const name = $('[data-f=name]', z).value.trim();
      const mengeText = $('[data-f=menge]', z).value.trim();
      if (!name && !mengeText) continue;
      if (!name) { toast('Bei einer Zutat fehlt der Name', 'fehler'); $('[data-f=name]', z).focus(); return false; }
      const menge = zahlLesen(mengeText);
      if (Number.isNaN(menge)) { toast(`Ungültige Menge bei «${name}»`, 'fehler'); $('[data-f=menge]', z).focus(); return false; }
      zutaten.push({ name, menge, einheit: $('[data-f=einheit]', z).value.trim(), notiz: $('[data-f=notiz]', z).value.trim() });
    }
    const { rezept } = await api('api/rezepte.php?aktion=speichern', { body: {
      name: $('#wv-name', ziel).value, portionen: $('#wv-portionen', ziel).value, tags: $('#wv-tags', ziel).value,
      zubereitung: $('#wv-zub', ziel).value, quelle: entwurf.quelle, zutaten,
    } });
    toast(`«${rezept.name}» importiert`, 'ok');
    await beiGespeichert?.(rezept);
    return rezept;
  }

  if (q && istLink(q)) vorschau(q.trim());
  else suchen();
  return dlg;
}
