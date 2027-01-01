// Preise: Laeden, lokal gespeicherte Produkte, Harmonisierung (Artikel <-> Produkte), Browser-Import
import { S, app, $, $$, esc, api, modal, toast, bestaetigen, spinnerBtn, istAdmin, zeit, debounce } from './core.js';
import { mengeText, zahlText } from './mengen.js';
import { sammlerUrl } from './sammler.js';

export const chf = (z) => (z === null || z === undefined ? '–' : Number(z).toFixed(2));
const STATUS_TEXT = {
  ok: 'aktuell', neu: 'neu', gesperrt: 'gesperrt', keine_daten: 'keine Daten', fehler: 'Fehler', nicht_gefunden: 'nicht gefunden',
  teilweise: 'teilweise', laeuft: 'läuft', pausiert: 'pausiert', abgebrochen: 'abgebrochen', besetzt: 'besetzt', leer: 'leer', offen: 'offen', uebersprungen: 'übersprungen',
};
const QUELLE_TEXT = { crawler: 'Crawler', browser: 'Browser-Import', manuell: 'von Hand', sync: 'Katalog' };
let SHOPS = null; // [{code, name, farbe, automatisch}]

export async function shopsLaden() {
  if (!SHOPS) SHOPS = (await api('api/preise.php?aktion=shops')).shops;
  return SHOPS;
}
const shopVon = (code) => SHOPS?.find((s) => s.code === code) || { code, name: code, farbe: '#666' };
/** Laeden eines Plans inkl. «Eigener Laden» (von Hand erfasste Preise gelten immer); null = alle */
export const planShops = (plan) => (plan?.laeden ? [...plan.laeden, 'eigen'] : null);
export const planShopsText = (plan) => planShops(plan)?.map((c) => shopVon(c).name).join(', ') || 'alle Läden';
export const shopPill = (code) => { const s = shopVon(code); return `<span class="shop-pill" style="--f:${esc(s.farbe)}">${esc(s.name)}</span>`; };
const packungText = (p) => (p.packung_menge ? mengeText(p.packung_menge, p.packung_einheit) : '');
export const statusPill = (s) => `<span class="pill status-${esc(s || 'neu')}">${esc(STATUS_TEXT[s] || s || '–')}</span>`;
export const alter = (dt) => {
  if (!dt) return '';
  const tage = Math.floor((Date.now() - new Date(dt.replace(' ', 'T') + 'Z')) / 86400000);
  return tage <= 0 ? 'heute' : tage === 1 ? 'gestern' : `vor ${tage} Tagen`;
};
/** Grundpreis «CHF 0.85/100 g» */
function grundpreis(p) {
  if (!p.preis || !p.packung_menge) return '';
  if (p.packung_einheit === 'Stk') return `${chf(p.preis / p.packung_menge)}/Stk`;
  const basis = p.packung_menge >= 1000 ? 1000 : 100;
  return `${chf((p.preis / p.packung_menge) * basis)}/${basis === 1000 ? (p.packung_einheit === 'g' ? 'kg' : 'l') : '100 ' + p.packung_einheit}`;
}
const produktText = (p) => `${p.marke && !p.name.toLowerCase().includes(p.marke.toLowerCase()) ? esc(p.marke) + ' ' : ''}${esc(p.name)}`;
/** Produktname als Link zur Produktseite des Ladens (oeffnet der Browser der Person, kein Abruf durch den Server) */
export const produktLink = (p, text = produktText(p)) => (/^https:\/\//i.test(p.url || '')
  ? `<a class="produkt-link" href="${esc(p.url)}" target="_blank" rel="noopener noreferrer" title="Produkt beim Laden öffnen">${text} <span aria-hidden="true">↗</span></a>` : text);

// ======================================================================= Lesezeichen (Browser-Import)
// Laeuft im Browser auf der Seite des Ladens, die man selbst geoeffnet hat. Es liest schema.org-Produkte,
// Produktkacheln, eingebettete Produktdaten (Coop) und Kategorie-Links und schickt sie per postMessage an das
// App-Fenster (nur an den Ursprung der App; ein direkter fetch zur App scheitert an der CSP der Laeden).
// Laeuft kein Browser-Sync, kann ihn ein Admin direkt im Lesezeichen starten («Ganzes Sortiment lesen», sync_start).
// Waehrend eines Browser-Syncs antwortet die App mit der naechsten Seite. «Automatisch» arbeitet dann die
// Warteschlange im selben Tab ab: Coop-Seiten per fetch (gleicher Ursprung, eigene Browser-Sitzung),
// Migros-Seiten (SPA) in einem kleinen iframe. Feste Pause zwischen den Seiten. Zeigt der Laden eine Pruefung
// (Captcha), haelt der Lauf an und die Person loest sie selbst.
function lesezeichenQuelle(A) {
  var O = new URL(A).origin;
  var w = window.open(A + '#/preisimport', 'riko_import');
  window.name = 'riko_shop';
  var alt = document.getElementById('riko-box');
  if (alt) alt.remove();
  var box = document.createElement('div');
  box.id = 'riko-box';
  // top/left/height/overflow ausdruecklich setzen: migros.ch klappt fremde div neben der App sonst zu (#application ~ div)
  box.style.cssText = 'position:fixed;z-index:2147483647;top:auto;left:auto;right:16px;bottom:16px;width:340px;height:auto;max-height:calc(100vh - 32px);overflow:auto;box-sizing:content-box;background:#fff;color:#1f2a24;border:2px solid #2f6b4f;border-radius:12px;padding:12px 14px;font:14px/1.45 system-ui,sans-serif;box-shadow:0 8px 30px rgba(0,0,0,.25);text-align:left';
  document.body.appendChild(box);
  var inhalt = document.createElement('div');
  box.appendChild(inhalt);
  var rahmenBox = null;
  var rahmen = null;
  var zu = function () { lauf.aktiv = false; box.remove(); };
  var knopf = function (k) {
    var x = document.createElement(k[3] ? 'select' : 'button');
    if (k[3]) {
      k[3].forEach(function (o) { var op = document.createElement('option'); op.value = o[0]; op.textContent = o[1]; x.appendChild(op); });
      x.value = String(k[4]);
      x.onchange = function () { k[1](x.value); };
      x.style.cssText = 'font:13px system-ui,sans-serif;padding:5px;border-radius:8px;border:1px solid #2f6b4f;margin:0;max-width:100%';
      return x;
    }
    x.type = 'button';
    x.textContent = k[0];
    x.style.cssText = 'font:600 13px system-ui,sans-serif;padding:6px 12px;border-radius:8px;border:1px solid #2f6b4f;cursor:pointer;margin:0';
    x.style.background = k[2] ? '#2f6b4f' : '#fff';
    x.style.color = k[2] ? '#fff' : '#2f6b4f';
    x.onclick = k[1];
    return x;
  };
  var zeige = function (text, knoepfe, klein) {
    inhalt.textContent = '';
    var b = document.createElement('b');
    b.textContent = '🛒 Riko Menüplan';
    inhalt.appendChild(b);
    var p = document.createElement('div');
    p.textContent = text;
    p.style.cssText = 'margin-top:4px;white-space:pre-line';
    inhalt.appendChild(p);
    if (klein) { var q = document.createElement('div'); q.textContent = klein; q.style.cssText = 'margin-top:4px;font-size:12px;color:#5b6b62;word-break:break-all'; inhalt.appendChild(q); }
    if (!knoepfe || !knoepfe.length) return;
    var z = document.createElement('div');
    z.style.cssText = 'margin-top:10px;display:flex;gap:8px;flex-wrap:wrap;align-items:center';
    knoepfe.forEach(function (k) { z.appendChild(knopf(k)); });
    inhalt.appendChild(z);
  };
  if (!w) { zeige('Das App-Fenster wurde blockiert. Bitte Popups für diese Seite erlauben und nochmals klicken.', [['Schliessen', zu]]); return; }
  var warte = function (ms) { return new Promise(function (r) { setTimeout(r, ms); }); };

  // Text einer Kachel: innerText, sonst Textknoten (content-visibility, geparste Dokumente ohne Layout)
  var kachelText = function (c) {
    var x = (c.innerText || '');
    if (/\n/.test(x) && /\d/.test(x)) return x.replace(/\s*\n\s*/g, ' | ');
    var tw = c.ownerDocument.createTreeWalker(c, 4);
    var tt = [];
    var tn;
    while ((tn = tw.nextNode())) {
      var pe = tn.parentElement;
      if (pe && /^(SCRIPT|STYLE|NOSCRIPT)$/.test(pe.tagName)) continue;
      var s = tn.nodeValue.replace(/\s+/g, ' ').trim();
      if (/[\w\d]/.test(s)) tt.push(s.replace(/,$/, ''));
    }
    return tt.join(' | ');
  };

  // Liest ein Dokument (die offene Seite, ein iframe oder per fetch geladenes HTML)
  var lesen = function (doc, url) {
    var abs = function (h) { try { return new URL(h, url).href.split('#')[0]; } catch (e) { return ''; } };
    var origin = new URL(url).origin;
    var ld = [];
    var P = function (y) {
      if (!y || typeof y !== 'object') return;
      if (Array.isArray(y)) { y.forEach(P); return; }
      if (y['@graph']) P(y['@graph']);
      var t = [].concat(y['@type'] || []).join(' ');
      if (/Product/.test(t)) {
        var o = y.offers || {};
        if (Array.isArray(o)) o = o[0] || {};
        if (o.offers) o = [].concat(o.offers)[0] || {};
        ld.push({ name: y.name, sku: y.sku, gtin: y.gtin || y.gtin13, brand: y.brand && (y.brand.name || y.brand), url: y.url && abs(y.url), price: o.price != null ? o.price : o.lowPrice, currency: o.priceCurrency });
      }
      if (t === 'ItemList') [].concat(y.itemListElement || []).forEach(function (e) { P(e.item || e); });
    };
    doc.querySelectorAll('script[type="application/ld+json"]').forEach(function (s) { try { P(JSON.parse(s.textContent)); } catch (e) { /* ungueltig */ } });
    // Eingebettete Produktdaten (Coop: data-pagecontent-json mit Kacheln id/href/title/brand/price/quantity)
    var Q = function (y, tiefe) {
      if (!y || typeof y !== 'object' || tiefe > 12) return;
      if (Array.isArray(y)) { y.forEach(function (e) { Q(e, tiefe + 1); }); return; }
      if (y.href && y.id && y.price != null && (y.title || y.name)) {
        ld.push({ name: y.title || y.name, sku: String(y.id), brand: typeof y.brand === 'string' ? y.brand : null, url: abs(y.href), price: y.price, size: y.quantity || y.priceContext || '' });
        return;
      }
      Object.keys(y).forEach(function (k) { Q(y[k], tiefe + 1); });
    };
    doc.querySelectorAll('[data-pagecontent-json]').forEach(function (e) { try { Q(JSON.parse(e.getAttribute('data-pagecontent-json')), 0); } catch (x) { /* ungueltig */ } });
    var k = [];
    var g = new Set();
    var l = new Set();
    doc.querySelectorAll('a[href]').forEach(function (a) {
      var h = abs(a.getAttribute('href'));
      if (!h) return;
      if (h.indexOf(origin) === 0 && /\/(c|k)\/[^/?]+|\/category\/[^?]+|[?&]page=\d+/.test(h)) l.add(h);
      if (g.has(h) || !/\/(p|product|produkt)\/[^?]*\d/.test(h)) return;
      var c = a.closest('article,li,[class*="tile"],[class*="product-card"]') || a;
      var x = kachelText(c).slice(0, 500);
      if (!/\d/.test(x)) return;
      g.add(h);
      k.push({ href: h, text: x, label: c.getAttribute('aria-label') || '' });
    });
    var pt = [].slice.call(doc.querySelectorAll('[class*="price"],[class*="weight"],[class*="quantity"]'), 0, 20).map(function (e) { return (e.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 100); }).filter(Boolean);
    return { v: 5, id: Math.random().toString(36).slice(2), url: url.split('#')[0], titel: doc.title, h1: ((doc.querySelector('h1') || {}).textContent || '').trim(),
      ld: ld.slice(0, 600), k: k.slice(0, 1000), l: Array.from(l).slice(0, 1500), preis_texte: pt };
  };

  // An die App schicken (wiederholt, bis sie antwortet) -> Antwort {anzahl, neu, sync, weiter, lesen, pause} | {fehler}
  var senden = function (d) {
    d.max_prio = lauf.maxPrio;
    d.auto = lauf.aktiv;
    return new Promise(function (fertig) {
      var ok = false;
      var versuche = 0;
      var h = function (e) {
        if (e.origin !== O || !e.data || !e.data.riko_antwort || e.data.riko_antwort.id !== d.id) return;
        ok = true;
        window.removeEventListener('message', h);
        fertig(e.data.riko_antwort);
      };
      window.addEventListener('message', h);
      var post = function () {
        if (ok) return;
        if (++versuche > 120 || w.closed) { window.removeEventListener('message', h); fertig({ fehler: w.closed ? 'Das App-Fenster wurde geschlossen.' : 'Die App antwortet nicht. Bist du dort angemeldet?' }); return; }
        try { w.postMessage({ riko_import: d }, O); } catch (e) { /* Fenster laedt noch */ }
        setTimeout(post, 500);
      };
      post();
    });
  };

  var Pruefung = function (url) { this.url = url; };
  var gleicherHost = function (u) { try { return new URL(u).host === location.host; } catch (e) { return false; } };

  // Seite per fetch (Coop: Produkte stehen im HTML)
  var perFetch = function (url) {
    return fetch(url, { credentials: 'same-origin' }).then(function (r) {
      if (r.status === 401 || r.status === 403 || r.status === 429) throw new Pruefung(url);
      if (r.status === 404 || r.status === 410) return { leer: 'Seite nicht gefunden (HTTP ' + r.status + ')' };
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.text().then(function (t) {
        if (t.length < 30000 && /captcha-delivery\.com\/captcha|geo\.captcha-delivery|cf-challenge|px-captcha/i.test(t)) throw new Pruefung(url);
        var d = lesen(new DOMParser().parseFromString(t, 'text/html'), r.url || url);
        d.url = url; // die Seite aus der Warteschlange gilt als erledigt, auch nach einer Umleitung
        return d;
      });
    });
  };

  // Seite im iframe (Migros: Produkte entstehen erst im Browser)
  var rahmenZeigen = function (gross) {
    if (!rahmenBox) {
      rahmenBox = document.createElement('div');
      rahmen = document.createElement('iframe');
      rahmenBox.appendChild(rahmen);
      box.appendChild(rahmenBox);
    }
    rahmenBox.style.cssText = gross ? 'margin-top:10px;width:310px;height:420px;overflow:auto;border:1px solid #ccc;border-radius:8px'
      : 'margin-top:10px;width:310px;height:207px;overflow:hidden;border:1px solid #ccc;border-radius:8px;position:relative';
    rahmen.style.cssText = gross ? 'width:100%;height:100%;border:0' : 'width:1200px;height:800px;border:0;transform:scale(.258);transform-origin:0 0;position:absolute;left:0;top:0';
    box.style.width = '340px';
  };
  var perRahmen = function (url) {
    rahmenZeigen(false);
    return new Promise(function (fertig, fehler) {
      var t0 = Date.now();
      var geladen = false;
      rahmen.onload = function () { geladen = true; };
      rahmen.src = url;
      var anzahl = -1;
      var gleich = 0;
      var schritt = function () {
        if (!lauf.aktiv) { fehler(new Error('gestoppt')); return; }
        var d = null;
        try { d = rahmen.contentDocument; void rahmen.contentWindow.location.href; } catch (e) { d = null; }
        if (geladen && !d) { fehler(new Pruefung(url)); return; }
        if (d && d.readyState === 'complete' && geladen) {
          if (d.querySelector('iframe[src*="captcha-delivery"],#px-captcha,#challenge-form')) { fehler(new Pruefung(url)); return; }
          var a = d.querySelectorAll('a[href]').length;
          if (a === anzahl && a > 20) gleich++; else { gleich = 0; anzahl = a; }
          if (gleich >= 3) { var e1 = lesen(d, rahmen.contentWindow.location.href); e1.url = url; fertig(e1); return; }
          try { rahmen.contentWindow.scrollBy(0, 1500); } catch (e) { /* egal */ }
        }
        if (Date.now() - t0 > 30000) {
          if (d && geladen) { var e1 = lesen(d, rahmen.contentWindow.location.href); e1.url = url; fertig(e1); return; }
          fehler(new Error('Zeitüberschreitung beim Laden'));
          return;
        }
        setTimeout(schritt, 700);
      };
      setTimeout(schritt, 1500);
    });
  };

  var PRIOS = [['0', 'Nur Lebensmittel'], ['3', 'Lebensmittel + Haushalt'], ['9', 'Alle Seiten']];
  var lauf = { aktiv: false, maxPrio: 0, seiten: 0, produkte: 0, neu: 0, start: 0, lesen: 'rahmen', pause: 2, weiter: null };
  var prioWahl = function () { return ['', function (v) { lauf.maxPrio = +v; }, false, PRIOS, lauf.maxPrio]; };

  var ergebnisText = function (a) {
    var t = '✓ ' + a.anzahl + ' Produkte übernommen (' + a.neu + ' neu).';
    if (a.sync) t += '\nSync: ' + a.sync.fertig + ' von ' + (a.sync.fertig + a.sync.offen) + ' Seiten.';
    return t;
  };
  var bereit = function (a, text) {
    lauf.weiter = a.weiter && gleicherHost(a.weiter) ? a.weiter : null;
    lauf.lesen = a.lesen === 'fetch' ? 'fetch' : 'rahmen';
    lauf.pause = Math.max(2, +a.pause || 2);
    var kn = [];
    if (lauf.weiter) {
      kn.push(['▶ Automatisch weiter', starten, true]);
      kn.push(['Nur nächste Seite', function () { location.href = lauf.weiter; }]);
      kn.push(prioWahl());
    } else if (a.sync && a.sync.offen) {
      text += '\nIm gewählten Bereich ist nichts mehr offen.';
      kn.push(prioWahl());
      kn.push(['Neu prüfen', function () { einzeln(); }]);
    } else if (a.sync) text += '\nDer Sync ist fertig.';
    else if (a.sync_moeglich) {
      text += '\nDas war nur diese eine Seite. Riko kann auch alle Kategorien nacheinander lesen.';
      kn.push(['▶ Ganzes Sortiment lesen', function () { einzeln(true); }, true]);
      kn.push(prioWahl());
    } else if (a.hinweis) text += '\n' + a.hinweis;
    kn.push(['Schliessen', zu]);
    zeige(text, kn, lauf.weiter ? 'Nächste: ' + lauf.weiter : '');
  };

  var starten = function () {
    if (!lauf.weiter) return;
    lauf.aktiv = true;
    lauf.seiten = 0; lauf.produkte = 0; lauf.neu = 0; lauf.start = Date.now();
    schleife(lauf.weiter);
  };
  var anhalten = function () { lauf.aktiv = false; };
  var schleife = function (url) {
    if (!lauf.aktiv) { zeige('Angehalten nach ' + lauf.seiten + ' Seiten (' + lauf.produkte + ' Produkte, ' + lauf.neu + ' neu).', [['▶ Fortsetzen', function () { lauf.aktiv = true; schleife(url); }, true], prioWahl(), ['Schliessen', zu]], 'Nächste: ' + url); return; }
    var min = Math.round((Date.now() - lauf.start) / 60000);
    zeige('Automatisch: Seite ' + (lauf.seiten + 1) + ' wird gelesen …\nBisher ' + lauf.seiten + ' Seiten, ' + lauf.produkte + ' Produkte (' + lauf.neu + ' neu), ' + min + ' min.\nDiesen Tab offen und im Vordergrund lassen.', [['⏸ Anhalten', anhalten]], url);
    var lesenFn = lauf.lesen === 'fetch' ? perFetch : perRahmen;
    lesenFn(url).then(function (d) {
      if (d && d.leer) return senden({ v: 5, id: Math.random().toString(36).slice(2), url: url, ld: [], k: [], l: [], fehler: d.leer });
      return senden(d);
    }, function (e) {
      if (e instanceof Pruefung) throw e;
      if (e && e.message === 'gestoppt') throw e;
      return senden({ v: 5, id: Math.random().toString(36).slice(2), url: url, ld: [], k: [], l: [], fehler: String(e && e.message || e) });
    }).then(function (a) {
      if (a.fehler) { lauf.aktiv = false; zeige('⚠ ' + a.fehler, [['▶ Nochmals versuchen', function () { lauf.aktiv = true; schleife(url); }, true], ['Schliessen', zu]]); return; }
      lauf.seiten++;
      lauf.produkte += a.anzahl || 0;
      lauf.neu += a.neu || 0;
      lauf.pause = Math.max(2, +a.pause || lauf.pause);
      var weiter = a.weiter && gleicherHost(a.weiter) ? a.weiter : null;
      if (weiter === url) { lauf.aktiv = false; zeige('⚠ Die App liefert dieselbe Seite nochmals. Bitte in der App unter Admin › Crawler die Warteschlange prüfen.', [['Schliessen', zu]], url); return; }
      if (!weiter) {
        lauf.aktiv = false;
        if (rahmenBox) { rahmenBox.remove(); rahmenBox = null; }
        zeige('✓ Fertig: ' + lauf.seiten + ' Seiten, ' + lauf.produkte + ' Produkte (' + lauf.neu + ' neu).' + (a.sync && a.sync.offen ? '\nAusserhalb des gewählten Bereichs sind noch ' + a.sync.offen + ' Seiten offen.' : '\nDer Sync ist fertig.'), [['Schliessen', zu]]);
        return;
      }
      warte(lauf.pause * 1000).then(function () { schleife(weiter); });
    }).catch(function (e) {
      if (e instanceof Pruefung) {
        lauf.aktiv = false;
        rahmenZeigen(true);
        rahmen.src = e.url;
        zeige('Der Laden zeigt eine Sicherheitsprüfung. Bitte im Fenster unten selbst lösen und dann fortsetzen. Der Lauf wartet so lange.', [['▶ Gelöst, fortsetzen', function () { lauf.aktiv = true; rahmenZeigen(false); schleife(e.url); }, true], ['Schliessen', zu]], e.url);
        return;
      }
      if (e && e.message === 'gestoppt') { schleife(url); return; }
      lauf.aktiv = false;
      zeige('⚠ ' + (e && e.message || e), [['Schliessen', zu]]);
    });
  };

  // Erste Seite: die offene Seite durchscrollen, bis keine neuen Links mehr nachladen (hoechstens 15 s), dann senden
  // alles = true: zuerst einen Browser-Sync starten und danach gleich automatisch weiterlesen
  var einzeln = function (alles) {
    zeige('Seite wird gelesen …');
    var anzahl = -1;
    var gleich = 0;
    var t0 = Date.now();
    var y0 = window.scrollY;
    var schritt = function () {
      var a = document.querySelectorAll('a[href]').length;
      if (a === anzahl) gleich++; else { gleich = 0; anzahl = a; }
      if (gleich >= 3 || Date.now() - t0 > 15000) {
        window.scrollTo(0, y0);
        var d = lesen(document, location.href);
        if (alles === true) d.sync_start = true;
        var n = Math.max(d.ld.length, d.k.length);
        zeige(n + ' Produkte gefunden – werden an die App übertragen …');
        senden(d).then(function (a) {
          if (a.fehler) { zeige('⚠ ' + a.fehler, [['Schliessen', zu]]); return; }
          bereit(a, ergebnisText(a));
          if (alles === true && lauf.weiter) starten();
        });
        return;
      }
      window.scrollBy(0, Math.max(400, window.innerHeight * 0.9));
      setTimeout(schritt, 600);
    };
    schritt();
  };
  // Knopf «Automatisch weiter» im Riko-Fenster: {riko_befehl: 'weiter' | 'alles'} (nur vom Ursprung der App, nur an die aktuelle Box)
  window.addEventListener('message', function (e) {
    if (e.origin !== O || !e.data || !e.data.riko_befehl || !box.isConnected) return;
    w.postMessage({ riko_befehl_ok: true }, O);
    if (lauf.aktiv) return;
    if (e.data.riko_befehl === 'alles') einzeln(true); else starten();
  });
  einzeln();
}
export function lesezeichenUrl() {
  const appUrl = location.origin + location.pathname;
  return 'javascript:' + encodeURIComponent(`(${lesezeichenQuelle.toString()})(${JSON.stringify(appUrl)});void 0`);
}

/** Lesezeichen-Knopf (zum Ziehen in die Lesezeichenleiste) */
export function lesezeichenKnopf() {
  return `<a class="btn lesezeichen" data-lesezeichen href="#" title="In die Lesezeichenleiste ziehen">🛒 Preis → Riko</a>`;
}
export function lesezeichenVerdrahten(root = document) {
  $$('[data-lesezeichen]', root).forEach((a) => {
    a.href = lesezeichenUrl();
    a.onclick = (e) => { e.preventDefault(); toast('Das Lesezeichen in die Lesezeichenleiste ziehen und dann auf der Seite des Ladens anklicken.', '', 6000); };
  });
}

function importDekodieren(b) {
  const s = b.replace(/-/g, '+').replace(/_/g, '/');
  const roh = atob(s + '='.repeat((4 - (s.length % 4)) % 4));
  return JSON.parse(decodeURIComponent(escape(roh)));
}

const hostVon = (u) => { try { return new URL(u).host; } catch { return ''; } };
/** Gehoert der Ursprung zu einem bekannten Laden? */
function shopFuerHost(host) {
  return SHOPS?.find((s) => {
    const b = hostVon(s.basis_url);
    return b && (host === b || host.endsWith('.' + b.replace(/^www\./, '')));
  });
}

// Antworten pro Import-ID (das Lesezeichen sendet wiederholt, bis die App antwortet)
const IMPORTE = new Map();
let LADEN_TAB = null; // {win, origin}: Tab mit dem Lesezeichen (letzter Import)
window.addEventListener('message', async (e) => {
  const d = e.data?.riko_import;
  if (!d || typeof d !== 'object' || typeof d.id !== 'string' || !e.source) return;
  if (!S.me) return; // App startet noch: das Lesezeichen versucht es erneut
  try { await shopsLaden(); } catch { return; }
  const host = hostVon(e.origin);
  if (!shopFuerHost(host) || hostVon(d.url) !== host) return; // nur Daten von der Seite eines Ladens
  const antworte = (a) => e.source.postMessage({ riko_antwort: { id: d.id, ...a } }, e.origin);
  if (!S.me.user) { antworte({ fehler: 'Bitte zuerst in der App anmelden und dann nochmals klicken.' }); return; }
  if (IMPORTE.has(d.id)) { const a = IMPORTE.get(d.id); if (a) antworte(a); return; }
  IMPORTE.set(d.id, null);
  LADEN_TAB = { win: e.source, origin: e.origin };
  const a = await importAusfuehren(d);
  IMPORTE.set(d.id, a);
  antworte(a);
});

/** Dem Lesezeichen im Tab des Ladens sagen, dass es automatisch weiterlesen soll, und den Tab nach vorne holen */
function ladenTabStarten(befehl, name, btn) {
  const t = LADEN_TAB;
  const fehlt = () => { spinnerBtn(btn, false); toast(`Der Tab von ${name} antwortet nicht. Bitte dort das Lesezeichen nochmals anklicken.`, 'fehler', 9000); };
  if (!t || t.win.closed) { fehlt(); return; }
  spinnerBtn(btn, true);
  let ok = false;
  const h = (e) => {
    if (e.source !== t.win || e.origin !== t.origin || !e.data?.riko_befehl_ok) return;
    ok = true;
    window.removeEventListener('message', h);
    const el = $('#imp-auto-text');
    if (el) el.innerHTML = `<b>Läuft automatisch im Tab von ${esc(name)}.</b> Falls er nicht von selbst nach vorne kommt, bitte dorthin wechseln: Im Hintergrund liest er nur langsam.`;
  };
  window.addEventListener('message', h);
  t.win.postMessage({ riko_befehl: befehl }, t.origin);
  // focus() wechselt in Chrome den Tab nicht, window.open mit dem Namen aus dem Lesezeichen schon (leere Adresse = nicht neu laden)
  try { const x = window.open('', 'riko_shop'); if (x && x !== t.win) x.close(); } catch { /* Browser erlaubt es nicht */ }
  setTimeout(() => { if (!ok) { window.removeEventListener('message', h); fehlt(); } }, 5000);
}

/** Route #/preisimport: wartet auf das Lesezeichen. Alte Lesezeichen (Daten im Link) erst nach Bestaetigung. */
export async function zeigeImport(code) {
  app.className = '';
  if (code) {
    let daten;
    try { daten = importDekodieren(code); } catch { app.innerHTML = '<div class="hinweis fehler">Die Importdaten sind unvollständig. Bitte das Lesezeichen erneut anklicken.</div>'; return; }
    history.replaceState(null, '', '#/preisimport'); // lange Adresse nicht im Verlauf behalten
    app.innerHTML = `<div class="b-kopf"><div><div class="unter"><a href="#/preise">Preise</a> ›</div><h1>Browser-Import</h1></div></div>
      <div class="karte pad"><p>Produkte von <b>${esc(hostVon(daten.url) || '?')}</b> übernehmen?</p>
      <p class="unter">Dieses Lesezeichen ist veraltet. Bitte unter «Preise» das neue Lesezeichen in die Leiste ziehen.</p>
      <button class="btn primaer" id="imp-ok">Übernehmen</button></div>`;
    $('#imp-ok').onclick = () => importAusfuehren(daten);
    return;
  }
  app.innerHTML = `<div class="b-kopf"><div><div class="unter"><a href="#/preise">Preise</a> ›</div><h1>Browser-Import</h1>
      <div class="unter">Dieses Fenster empfängt die Produkte vom Lesezeichen «Preis → Riko».</div></div></div>
    <div class="karte pad"><p><span class="spinner"></span> Warte auf das Lesezeichen …</p>
      <p class="unter">Seite eines Ladens öffnen, warten bis die Preise sichtbar sind, dann das Lesezeichen anklicken.</p>
      <div class="zeile-flex">${lesezeichenKnopf()}<span class="unter">← in die Lesezeichenleiste ziehen</span></div></div>`;
  lesezeichenVerdrahten(app);
}

/** Daten speichern, Ergebnis anzeigen. -> Antwort fuer das Lesezeichen {anzahl, neu, sync, weiter} | {fehler} */
async function importAusfuehren(daten) {
  if (!location.hash.startsWith('#/preisimport')) { history.replaceState(null, '', '#/preisimport'); }
  app.className = '';
  app.innerHTML = '<div class="lade"><span class="spinner"></span> Produkte werden übernommen …</div>';
  await shopsLaden();
  try {
    if (daten.sync_start && istAdmin()) {
      const code = shopFuerHost(hostVon(daten.url))?.code;
      // 409 = es laeuft schon einer: dann einfach dort weitermachen
      try { await api('api/crawler.php?aktion=sync_starten', { body: { shop: code, modus: 'browser' } }); } catch (e) { if (e.status !== 409) throw e; }
    }
    const r = await api('api/preise.php?aktion=import', { body: { daten } });
    SHOPS = null;
    await shopsLaden();
    const s = r.sync;
    // Kein Browser-Sync aktiv: anbieten, das ganze Sortiment zu lesen (nur Admins duerfen ihn starten)
    const info = SHOPS.find((x) => x.code === r.shop.code);
    const frei = !s && info?.browser_sync;
    const belegt = frei && ['laeuft', 'pausiert'].includes(info.sync?.status);
    const moeglich = !!frei && !belegt && istAdmin();
    const hinweis = belegt ? 'Gerade läuft ein Server-Sync. Bitte ihn unter Admin › Crawler zuerst beenden, um alle Seiten im Browser zu lesen.'
      : frei && !istAdmin() ? 'Alle Seiten automatisch lesen können nur Admins von Riko.' : '';
    const alt = (daten.v || 0) < 5;
    const auto = !alt && !!(s?.weiter || moeglich);
    const autoText = s ? 'Automatisch weiter' : 'Ganzes Sortiment lesen';
    app.innerHTML = `
      <div class="b-kopf"><div><div class="unter"><a href="#/preise">Preise</a> ›</div><h1>Browser-Import</h1>
        <div class="unter">${shopPill(r.shop.code)} ${esc(daten.titel || daten.url)}</div></div>
        <div class="aktionen"><a class="btn" href="#/preise">Zur Preisübersicht</a></div></div>
      <div class="hinweis ok" style="margin-bottom:14px"><div><b>${r.produkte.length} Produkt${r.produkte.length === 1 ? '' : 'e'} gespeichert</b> (${r.neu} neu, ${r.aktualisiert} aktualisiert)${r.zugeordnet ? ` · ${r.zugeordnet} automatisch Artikeln zugeordnet` : ''}.
        <div class="unter">${s?.weiter || moeglich ? '' : 'Weitere Seiten: Seite des Ladens öffnen und das Lesezeichen erneut anklicken.'}${hinweis ? ` ${esc(hinweis)}` : ''}</div></div></div>
      ${auto ? `<div class="hinweis info" style="margin-bottom:14px"><div id="imp-auto-text">${daten.auto ? `<b>Läuft automatisch im Tab von ${esc(r.shop.name)}.</b> Jenen Tab im Vordergrund lassen und dieses Fenster nicht schliessen.`
        : `<button class="btn primaer" id="imp-auto">▶ ${autoText}</button><div class="unter" style="margin-top:6px">Liest die Kategorien nacheinander im Tab von ${esc(r.shop.name)}, vorerst nur Lebensmittel. Anderen Bereich wählen: dort in der Riko-Box unten rechts. Beide Fenster offen lassen.</div>`}</div></div>` : ''}
      ${alt ? `<div class="hinweis warn" style="margin-bottom:14px"><div><b>Dein Lesezeichen ist veraltet.</b> Bitte das alte löschen und dieses in die Lesezeichenleiste ziehen, sonst fehlen die Knöpfe für das automatische Lesen: ${lesezeichenKnopf()}</div></div>` : ''}
      ${s ? `<section class="karte pad" style="margin-bottom:14px">
        <div class="zeile-flex"><h2 style="margin:0">Browser-Sync ${esc(r.shop.name)}</h2><span class="spacer"></span><span class="unter">${s.fertig} von ${s.fertig + s.offen} Seiten</span></div>
        <div class="balken"><span style="width:${Math.round((100 * s.fertig) / Math.max(1, s.fertig + s.offen))}%"></span></div>
        ${s.weiter ? `<p class="unter">Nächste Seite: ${esc(s.weiter)}</p>${daten.auto ? '' : `<button class="btn ${auto ? 'klein' : 'primaer'}" id="imp-weiter">${auto ? 'Nur nächste Seite öffnen' : 'Nächste Seite öffnen →'}</button>`}` : '<p><b>Der Sync ist fertig.</b></p>'}
      </section>` : ''}
      <div class="karte tabelle-scroll">${r.produkte.length ? produktTabelle(r.produkte) : '<div class="leer">Keine Produkte auf dieser Seite (nur Kategorie-Links).</div>'}</div>`;
    produktTabelleVerdrahten(app, r.produkte);
    lesezeichenVerdrahten(app);
    if ($('#imp-auto')) $('#imp-auto').onclick = (e) => ladenTabStarten(s ? 'weiter' : 'alles', r.shop.name, e.currentTarget);
    if ($('#imp-weiter')) $('#imp-weiter').onclick = () => window.open(s.weiter, 'riko_shop');
    return { anzahl: r.produkte.length, neu: r.neu, sync: s ? { fertig: s.fertig, offen: s.offen } : null, weiter: s?.weiter || null, lesen: s?.lesen || null, pause: s?.pause || null, sync_moeglich: moeglich, hinweis };
  } catch (e) {
    app.innerHTML = `<div class="hinweis fehler">${esc(e.message)}</div><p><a href="#/preise">Zur Preisübersicht</a></p>`;
    return { fehler: e.message };
  }
}

// ======================================================================= Seite «Preise»
const SYNC_TEXT = { laeuft: 'Sync läuft', pausiert: 'Sync pausiert', fertig: 'Sync fertig', abgebrochen: 'Sync abgebrochen', gesperrt: 'Sync gesperrt', fehler: 'Sync-Fehler' };

export async function zeigePreise() {
  app.className = '';
  app.innerHTML = '<div class="lade"><span class="spinner"></span></div>';
  SHOPS = null;
  const [{ shops, cron }, { artikel: ohne }] = await Promise.all([api('api/preise.php?aktion=shops'), api('api/preise.php?aktion=ohne_zuordnung')]);
  SHOPS = shops;
  const admin = istAdmin();
  const lauf = (l) => (l ? `<div class="unter">Letzte Aktualisierung ${esc(zeit(l.gestartet_at))}: ${statusPill(l.status)}</div>` : '<div class="unter">Noch keine automatische Aktualisierung</div>');
  app.innerHTML = `
    <div class="b-kopf">
      <div><h1>Preise</h1><div class="unter">Produkte und Preise der Läden. Alles ist lokal gespeichert; Kosten und Bestelllisten rechnen nur damit.</div></div>
      <div class="aktionen">
        <button class="btn" id="pr-url">+ Produkt per Link</button>
        <button class="btn" id="pr-eigen">+ Eigener Preis</button>
        ${admin ? '<a class="btn primaer" href="#/admin/crawler">Crawler verwalten</a>' : ''}
      </div>
    </div>
    <div class="shop-raster">${shops.map((s) => `
      <section class="karte pad shop-karte" style="--f:${esc(s.farbe)}">
        <div class="zeile-flex"><h2 style="margin:0">${esc(s.name)}</h2><span class="spacer"></span>${!s.automatisch ? '<span class="pill">von Hand</span>' : s.sync_modus === 'browser' ? '<span class="pill">per Lesezeichen</span>' : s.aktiv ? '<span class="pill">täglich automatisch</span>' : '<span class="pill warn">pausiert</span>'}</div>
        <div class="shop-zahlen"><div><b>${s.produkte}</b><span>Produkte</span></div><div><b>${s.mit_preis}</b><span>mit Preis</span></div><div><b>${s.zugeordnet}</b><span>zugeordnet</span></div></div>
        ${s.sammler && s.sync_modus !== 'server' ? `<div class="unter">${s.lauf ? `Letzter Sammler-Lauf ${esc(zeit(s.lauf.gestartet_at))}: ${statusPill(s.lauf.status)} ${s.lauf.geprueft} Produkte` : 'Noch nie gesammelt'}</div>
          <p class="unter" style="margin:8px 0 6px">${esc(s.name)} sperrt Abrufe vom Server. Das ganze Sortiment liest das Lesezeichen in deinem Browser: ${esc(new URL(s.basis_url).host)} öffnen, Lesezeichen anklicken, «Sammeln starten».</p>
          <div class="zeile-flex"><a class="btn lesezeichen" data-sammler-lz href="#" title="In die Lesezeichenleiste ziehen">🛒 ${esc(s.name)}-Sortiment → Riko</a><span class="unter">← in die Lesezeichenleiste ziehen</span></div>
          <div class="unter" style="margin-top:6px"><a href="#/sammler">📄 Datei vom Lesezeichen importieren</a></div>`
        : s.automatisch ? (s.sync_modus === 'server' ? lauf(s.lauf) : `<div class="unter">${esc(s.sync_hinweis)}</div>`) : '<div class="unter">Preise für Bäckerei, Metzgerei, Grosshandel … von Hand erfassen.</div>'}
        ${s.sync ? `<div class="unter">${statusPill(s.sync.status === 'fertig' ? 'ok' : s.sync.status)} ${esc(SYNC_TEXT[s.sync.status] || s.sync.status)}${s.sync.beendet_at ? ' ' + esc(alter(s.sync.beendet_at)) : ''}</div>` : ''}
        ${s.sammler && s.sync_modus === 'server' ? `<details class="unter" style="margin-top:6px"><summary>Falls der Server gesperrt wird: Lesezeichen</summary>
          <div class="zeile-flex" style="margin-top:6px"><a class="btn lesezeichen klein" data-sammler-lz href="#" title="In die Lesezeichenleiste ziehen">🛒 ${esc(s.name)}-Sortiment → Riko</a><a href="#/sammler">📄 Datei importieren</a></div></details>` : ''}
      </section>`).join('')}
    </div>
    <section class="karte pad" style="margin-top:16px">
      <h2>Lesezeichen «Preis → Riko»</h2>
      <p class="unter">Manche Läden sperren automatische Abrufe oder bauen die Seite erst im Browser auf (Migros). Dann hilft das Lesezeichen: Seite des Ladens im eigenen Browser öffnen (Produkt- oder Kategorieseite), Lesezeichen anklicken – die Produkte mit Preis landen hier.</p>
      <div class="zeile-flex">${lesezeichenKnopf()}
        <span class="unter">← in die Lesezeichenleiste ziehen (Ctrl+Shift+B blendet sie ein)</span></div>
      <p class="unter">${cron.letzter ? `Letzter automatischer Lauf: ${esc(zeit(cron.letzter))}.` : 'Der tägliche Lauf (cron.php) ist noch nie gelaufen.'}${admin ? ' Crawler, Full Sync und Zeitplan: <a href="#/admin/crawler">Admin › Crawler</a>.' : ''}</p>
    </section>
    ${ohne.length ? `<section class="karte pad" style="margin-top:16px">
      <div class="zeile-flex"><h2 style="margin:0">Artikel ohne Produkt (${ohne.length})</h2><span class="spacer"></span><button class="btn klein" id="pr-auto">Automatisch zuordnen</button></div>
      <p class="unter">Für diese Artikel ist noch kein Produkt eines Ladens hinterlegt – ihre Kosten fehlen. Meistverwendete zuerst.</p>
      <div class="ohne-liste">${ohne.slice(0, 60).map((a) => `<button class="chip" data-zuordnen="${a.id}">${esc(a.name)}${a.verwendet ? ` <span class="unter">${a.verwendet}×</span>` : ''}</button>`).join('')}</div>
    </section>` : ''}
    <section style="margin-top:16px">
      <div class="zeile-flex" style="margin-bottom:10px">
        <input class="eingabe suche" id="pr-q" placeholder="Produkte suchen …" style="flex:1">
        <select class="eingabe" id="pr-shop" style="width:auto"><option value="">Alle Läden</option>${shops.map((s) => `<option value="${esc(s.code)}">${esc(s.name)}</option>`).join('')}</select>
        <label class="check"><input type="checkbox" id="pr-ohne"> nur ohne Artikel</label>
      </div>
      <div class="karte tabelle-scroll" id="pr-tabelle"><div class="lade"><span class="spinner"></span></div></div>
    </section>`;

  lesezeichenVerdrahten(app);
  $$('[data-sammler-lz]').forEach((a) => {
    a.href = sammlerUrl();
    a.onclick = (e) => { e.preventDefault(); toast('Das Lesezeichen in die Lesezeichenleiste ziehen und dann auf coop.ch anklicken. Es liest alle Kategorien Seite für Seite (bis 500 Produkte pro Abruf, 5 s Pause) und speichert sie hier.', '', 8000); };
  });
  $('#pr-url').onclick = () => produktPerUrl().then((p) => p && zeigePreise());
  $('#pr-eigen').onclick = () => produktDialog(null).then((p) => p && zeigePreise());
  if ($('#pr-auto')) {
    $('#pr-auto').onclick = async () => {
      const r = await api('api/preise.php?aktion=auto_zuordnen', { body: {} });
      toast(r.neu ? `${r.neu} Zuordnungen gefunden` : 'Keine neuen Treffer – bitte von Hand zuordnen', r.neu ? 'ok' : '');
      zeigePreise();
    };
  }
  $$('[data-zuordnen]').forEach((b) => {
    b.onclick = async () => { await artikelZuordnenDialog({ id: Number(b.dataset.zuordnen), name: b.firstChild.textContent }); zeigePreise(); };
  });

  const laden = debounce(async () => {
    const q = $('#pr-q').value.trim();
    const r = await api(`api/preise.php?aktion=produkte&limit=300&q=${encodeURIComponent(q)}&shop=${encodeURIComponent($('#pr-shop').value)}${$('#pr-ohne').checked ? '&ohne=1' : ''}`);
    $('#pr-tabelle').innerHTML = r.produkte.length ? produktTabelle(r.produkte, true) : '<div class="leer">Keine Produkte gefunden.</div>';
    produktTabelleVerdrahten($('#pr-tabelle'), r.produkte, laden);
  }, 200);
  $('#pr-q').oninput = laden;
  $('#pr-shop').onchange = laden;
  $('#pr-ohne').onchange = laden;
  laden();
}

function produktTabelle(produkte, mitArtikel = false) {
  return `<table class="admin-tabelle produkt-tabelle">
    <thead><tr><th>Laden</th><th>Produkt</th><th class="r">Packung</th><th class="r">Preis</th><th>Stand</th>${mitArtikel ? '<th>Artikel</th>' : ''}</tr></thead>
    <tbody>${produkte.map((p) => `<tr data-produkt="${p.id}">
      <td>${shopPill(p.shop)}</td>
      <td>${produktLink(p)}<div class="unter">${esc(p.nummer)}</div></td>
      <td class="r nowrap">${esc(packungText(p))}<div class="unter">${esc(grundpreis(p))}</div></td>
      <td class="r nowrap"><b>${chf(p.preis)}</b></td>
      <td>${p.status !== 'ok' ? statusPill(p.status) + ' ' : ''}<span class="unter">${p.preis_at ? esc(alter(p.preis_at)) + ' · ' + esc(QUELLE_TEXT[p.quelle] || p.quelle) : ''}</span></td>
      ${mitArtikel ? `<td>${p.artikel ? esc(p.artikel) : '<span class="unter">–</span>'}</td>` : ''}
    </tr>`).join('')}</tbody></table>`;
}

function produktTabelleVerdrahten(root, produkte, nachher) {
  $$('tr[data-produkt]', root).forEach((tr) => {
    tr.onclick = async (e) => {
      if (e.target.closest('a')) return;
      const p = produkte.find((x) => x.id === Number(tr.dataset.produkt));
      if (await produktDialog(p)) nachher?.();
    };
  });
}

// ======================================================================= Produkt-Dialoge
/** Produkt ueber Link eines Ladens hinzufuegen. ziel: {artikel_id|artikel_name} ordnet direkt zu. -> Produkt|null */
export async function produktPerUrl(ziel = {}) {
  await shopsLaden();
  return modal({
    titel: 'Produkt per Link',
    inhalt: `<div class="feld"><label>Link zur Produktseite</label><input class="eingabe" id="pu-url" placeholder="https://www.coop.ch/de/…/p/6495669" autofocus></div>
      <p class="unter">Coop (…/p/Nummer), Migros (…/product/Nummer) oder Aldi (…/produkt/…-Nummer). Der Preis wird sofort abgefragt; sperrt der Laden das, bleibt das Produkt gespeichert und der Preis kommt per Lesezeichen oder von Hand.</p>`,
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      {
        text: 'Hinzufügen', klasse: 'primaer', aktion: async (el) => {
          const r = await api('api/preise.php?aktion=produkt_url', { body: { url: $('#pu-url', el).value, ...ziel } });
          if (r.abruf === 'ok') toast(`✓ ${r.produkt.name}: CHF ${chf(r.produkt.preis)}`, 'ok');
          else toast(`Gespeichert, aber kein Preis abrufbar: ${r.meldung}. Preis bitte per Lesezeichen oder von Hand ergänzen.`, '', 9000);
          return r.produkt;
        },
      },
    ],
  }).versprechen;
}

/** Produkt bearbeiten / neues eigenes Produkt. ziel: {artikel_id|artikel_name, name}, nurShops: Ladenauswahl begrenzen -> Produkt|true|null */
export async function produktDialog(p, ziel = {}, nurShops = null) {
  await shopsLaden();
  const neu = !p;
  const d = p || { shop: 'eigen', name: ziel.name || '', marke: '', preis: null, packung_menge: null, packung_einheit: 'g', url: '' };
  const verlauf = neu ? null : await api('api/preise.php?aktion=produkt&id=' + p.id);
  const m = modal({
    titel: neu ? 'Eigener Preis' : `${shopPill(d.shop)} ${esc(d.name)}`,
    inhalt: `
      ${neu ? `<div class="feld"><label>Laden</label><select class="eingabe" id="pd-shop">${SHOPS.filter((s) => !nurShops || nurShops.includes(s.code)).map((s) => `<option value="${esc(s.code)}" ${s.code === d.shop ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select>
        <span class="hilfe">«Eigener Laden» für Bäckerei, Metzgerei, Grosshandel … Für Coop/Migros/Aldi besser «Produkt per Link».</span></div>` : ''}
      ${!neu && d.url ? `<p style="margin:0 0 12px">${produktLink(d, `Produkt bei ${esc(shopVon(d.shop).name)} öffnen`)}</p>` : ''}
      ${!neu && d.status !== 'ok' && d.meldung ? `<div class="hinweis warn" style="margin-bottom:12px">${statusPill(d.status)} ${esc(d.meldung)}</div>` : ''}
      <div class="raster-2">
        <div class="feld"><label>Produktname</label><input class="eingabe" id="pd-name" value="${esc(d.name)}"></div>
        <div class="feld"><label>Marke (optional)</label><input class="eingabe" id="pd-marke" value="${esc(d.marke || '')}"></div>
      </div>
      <div class="raster-3">
        <div class="feld"><label>Preis CHF</label><input class="eingabe r" id="pd-preis" inputmode="decimal" value="${d.preis ?? ''}"></div>
        <div class="feld"><label>Packungsgrösse</label><input class="eingabe r" id="pd-menge" inputmode="decimal" value="${d.packung_menge ?? ''}"></div>
        <div class="feld"><label>Einheit</label><select class="eingabe" id="pd-einheit">${['g', 'ml', 'Stk'].map((e) => `<option ${e === (d.packung_einheit || 'g') ? 'selected' : ''}>${e}</option>`).join('')}</select></div>
      </div>
      <div class="feld"><label>Link (optional)</label><input class="eingabe" id="pd-url" value="${esc(d.url || '')}" placeholder="https://…"></div>
      ${verlauf ? `<p class="unter">Nr. ${esc(d.nummer)} · ${d.preis_at ? 'Preis vom ' + esc(zeit(d.preis_at)) + ' (' + esc(QUELLE_TEXT[d.quelle] || d.quelle) + ')' : 'noch kein Preis'}${verlauf.artikel.length ? ' · zugeordnet zu ' + verlauf.artikel.map((a) => esc(a.name)).join(', ') : ''}</p>
        ${verlauf.verlauf.length > 1 ? `<details><summary>Preisverlauf (${verlauf.verlauf.length})</summary><table class="mengen-tabelle"><tbody>${verlauf.verlauf.map((v) => `<tr><td>${esc(v.datum)}</td><td class="r">${chf(v.preis)}</td><td class="unter">${esc(QUELLE_TEXT[v.quelle] || v.quelle)}</td></tr>`).join('')}</tbody></table></details>` : ''}` : ''}`,
    links: neu ? [] : [
      ...(istAdmin() ? [{ text: 'Löschen', klasse: 'gefahr', aktion: async () => {
        if (!(await bestaetigen('Produkt löschen', `«${esc(d.name)}» samt Preisverlauf und Zuordnungen löschen?`, 'Löschen', 'gefahr'))) return false;
        await api('api/preise.php?aktion=produkt_loeschen', { body: { id: d.id } });
        return true;
      } }] : []),
      ...(SHOPS.find((s) => s.code === d.shop)?.automatisch ? [{ text: 'Jetzt abrufen', aktion: async () => {
        const r = await api('api/preise.php?aktion=produkt_abrufen', { body: { id: d.id } });
        toast(r.abruf === 'ok' ? `✓ CHF ${chf(r.produkt.preis)}` : r.meldung, r.abruf === 'ok' ? 'ok' : 'fehler', 7000);
        return r.abruf === 'ok' ? r.produkt : false;
      } }] : []),
    ],
    knoepfe: [
      { text: 'Abbrechen', wert: null },
      {
        text: 'Speichern', klasse: 'primaer', aktion: async (el) => {
          const r = await api('api/preise.php?aktion=produkt_speichern', { body: {
            id: d.id, shop: neu ? $('#pd-shop', el).value : d.shop, name: $('#pd-name', el).value, marke: $('#pd-marke', el).value,
            preis: $('#pd-preis', el).value, packung_menge: $('#pd-menge', el).value, packung_einheit: $('#pd-einheit', el).value, url: $('#pd-url', el).value, ...ziel,
          } });
          toast('Gespeichert', 'ok');
          return r.produkt;
        },
      },
    ],
  });
  return m.versprechen;
}

// ======================================================================= Zuordnung (Harmonisierung)
/**
 * Dialog: welche Produkte gehoeren zu diesem Artikel? a: {id} oder {name} (legt den Artikel beim ersten Zuordnen an).
 * plan: {id, laeden} – zeigt nur Produkte der Laeden dieses Plans (und von Hand erfasste Preise).
 * Promise wird beim Schliessen aufgeloest.
 */
export async function artikelZuordnenDialog(a, plan = null) {
  await shopsLaden();
  const nurShops = planShops(plan);
  const pq = nurShops ? '&plan=' + plan.id : '';
  let artikelId = a.id || null;
  let daten = artikelId ? await api('api/preise.php?aktion=zuordnung&artikel_id=' + artikelId + pq) : null;
  let suche = '';
  const ziel = () => (artikelId ? { artikel_id: artikelId } : { artikel_name: a.name, einheit: a.einheit || '' });
  const name = daten?.artikel.name || a.name;
  const m = modal({
    breit: true,
    titel: `Produkte für «${esc(name)}»`,
    inhalt: `<p class="unter" style="margin-top:0">Ein Artikel kann pro Laden ein oder mehrere Produkte haben. Die Kostenrechnung nimmt das bevorzugte (★), sonst das günstigste.</p>
      ${nurShops ? `<div class="hinweis info" style="margin-bottom:12px">Dieser Plan kauft bei <b>${esc(planShopsText(plan))}</b> ein – nur deren Produkte und von Hand erfasste Preise stehen zur Verfügung (<a href="#/plan/${plan.id}/einstellungen">ändern</a>).</div>` : ''}
      <div id="za-inhalt"></div>`,
    knoepfe: [{ text: 'Fertig', klasse: 'primaer', wert: true }],
  });
  const el = m.el;

  async function neuLaden() {
    if (artikelId) daten = await api(`api/preise.php?aktion=zuordnung&artikel_id=${artikelId}${suche ? '&q=' + encodeURIComponent(suche) : ''}${pq}`);
    rendern();
  }
  async function zuordnen(produktId, art, bevorzugt = false) {
    daten = await api('api/preise.php?aktion=zuordnen', { body: { ...ziel(), produkt_id: produktId, art, bevorzugt, plan: nurShops ? plan.id : null } });
    artikelId = daten.artikel.id;
    if (suche) await neuLaden(); else rendern();
  }
  function rendern() {
    const zu = daten?.zuordnungen || [];
    const vor = daten?.vorschlaege || [];
    $('#za-inhalt', el).innerHTML = `
      <h3>Zugeordnet</h3>
      ${zu.length ? `<div class="za-liste">${zu.map((p) => `<div class="za-zeile">
          ${shopPill(p.shop)}
          <div class="za-name">${produktLink(p)}<div class="unter">${esc(packungText(p))}${grundpreis(p) ? ' · ' + esc(grundpreis(p)) : ''} · ${p.art === 'auto' ? 'automatisch' : 'von Hand'}${p.status !== 'ok' ? ' · ' + statusPill(p.status) : ''}</div></div>
          <b class="nowrap">${chf(p.preis)}</b>
          <button class="mini stern ${p.bevorzugt ? 'an' : ''}" data-stern="${p.id}" title="Bevorzugt in diesem Laden">★</button>
          <button class="mini" data-prod="${p.id}" title="Preis bearbeiten">✎</button>
          <button class="mini" data-weg="${p.id}" data-art="${p.art}" title="${p.art === 'auto' ? 'Falscher Treffer – ablehnen' : 'Entfernen'}">×</button>
        </div>`).join('')}</div>` : `<div class="unter leer-klein">Noch kein Produkt${nurShops ? ' in den Läden des Plans' : ''} – die Kosten dieses Artikels fehlen.</div>`}
      ${daten?.andere ? `<div class="unter" style="margin-top:6px">${daten.andere} weitere Zuordnung(en) bei anderen Läden ausgeblendet.</div>` : ''}
      <div class="raster-2" style="margin-top:10px">
        <div class="feld"><label>Gewicht pro Stück (g, optional)</label><input class="eingabe r" id="za-gstk" inputmode="decimal" value="${daten?.artikel.g_pro_stk ?? ''}" placeholder="z.B. 500 für einen Zopf" ${artikelId ? '' : 'disabled'}>
          <span class="hilfe">Rechnet «Stk» im Rezept in g/ml der Packung um (und umgekehrt).</span></div>
      </div>
      <h3>Vorschläge aus dem Preisspeicher</h3>
      <input class="eingabe" id="za-suche" placeholder="Anders suchen, z.B. «Butterzopf» …" value="${esc(suche)}">
      <div class="za-liste" style="margin-top:8px">${vor.length ? vor.map((p) => `<div class="za-zeile">
          ${shopPill(p.shop)}
          <div class="za-name">${produktLink(p)}<div class="unter">${esc(packungText(p))}${grundpreis(p) ? ' · ' + esc(grundpreis(p)) : ''} · Übereinstimmung ${Math.round(p.punkte * 100)}%</div></div>
          <b class="nowrap">${chf(p.preis)}</b>
          <button class="btn klein" data-dazu="${p.id}">Zuordnen</button>
        </div>`).join('') : '<div class="unter leer-klein">Keine passenden Produkte im Speicher. Produkt per Link hinzufügen, mit dem Lesezeichen eine Seite des Ladens importieren oder den Preis von Hand erfassen.</div>'}</div>
      <div class="zeile-flex" style="margin-top:12px">
        <button class="btn klein" id="za-url">+ Produkt per Link</button>
        <button class="btn klein" id="za-eigen">+ Eigener Preis</button>
      </div>`;
    $$('[data-dazu]', el).forEach((b) => { b.onclick = () => zuordnen(Number(b.dataset.dazu), 'manuell').catch((e) => toast(e.message, 'fehler')); });
    $$('[data-weg]', el).forEach((b) => { b.onclick = () => zuordnen(Number(b.dataset.weg), b.dataset.art === 'auto' ? 'abgelehnt' : 'entfernen').catch((e) => toast(e.message, 'fehler')); });
    $$('[data-stern]', el).forEach((b) => { b.onclick = () => zuordnen(Number(b.dataset.stern), 'manuell', !b.classList.contains('an')).catch((e) => toast(e.message, 'fehler')); });
    $$('[data-prod]', el).forEach((b) => { b.onclick = async () => { const p = zu.find((x) => x.id === Number(b.dataset.prod)); if (await produktDialog(p)) await neuLaden(); }; });
    const s = $('#za-suche', el);
    s.oninput = debounce(async () => {
      suche = s.value.trim();
      if (!artikelId) {
        // Artikel existiert noch nicht: Produkte direkt suchen
        const r = await api('api/preise.php?aktion=produkte&limit=30&q=' + encodeURIComponent(suche || a.name) + pq);
        daten = { ...(daten || {}), zuordnungen: daten?.zuordnungen || [], vorschlaege: r.produkte.map((p) => ({ ...p, punkte: 1 })) };
        rendern();
      } else { await neuLaden(); }
      const s2 = $('#za-suche', el); s2.focus(); s2.setSelectionRange(s2.value.length, s2.value.length);
    }, 300);
    const g = $('#za-gstk', el);
    g.onchange = async () => {
      try { await api('api/preise.php?aktion=g_pro_stk', { body: { artikel_id: artikelId, g_pro_stk: g.value } }); toast('Gewicht pro Stück gespeichert', 'ok', 2000); }
      catch (e) { toast(e.message, 'fehler'); }
    };
    $('#za-url', el).onclick = async () => {
      const p = await produktPerUrl(ziel());
      if (p) { if (!artikelId) await artikelNachZuordnungFinden(); await neuLaden(); }
    };
    $('#za-eigen', el).onclick = async () => {
      const p = await produktDialog(null, { ...ziel(), name }, nurShops);
      if (p) { if (!artikelId) await artikelNachZuordnungFinden(); await neuLaden(); }
    };
  }
  async function artikelNachZuordnungFinden() {
    const r = await api('api/preise.php?aktion=status&namen=' + encodeURIComponent(a.name));
    artikelId = r.status[a.name.toLowerCase()]?.artikel_id || null;
  }
  if (!daten) {
    // Artikel noch unbekannt (neue Zutat): Status nachschlagen, sonst Vorschlaege per Produktsuche
    await artikelNachZuordnungFinden();
    if (artikelId) daten = await api('api/preise.php?aktion=zuordnung&artikel_id=' + artikelId + pq);
    else daten = { artikel: { name: a.name }, zuordnungen: [], vorschlaege: (await api('api/preise.php?aktion=produkte&limit=30&q=' + encodeURIComponent(a.name) + pq)).produkte.map((p) => ({ ...p, punkte: 1 })) };
  }
  rendern();
  return m.versprechen;
}

// ======================================================================= Preis-Badges in Zeilen (Rezept, Mahlzeit)
/**
 * Fuegt in jede Zeile (zeilenSel) einen Knopf mit dem Preisstatus ein (Platzhalter .preis-badge muss existieren).
 * Klick oeffnet die Zuordnung. Wird nach Aenderungen erneut aufgerufen.
 * plan: {id, laeden} – nur Produkte der Laeden dieses Plans zaehlen.
 */
export async function preisBadges(root, zeilenSel, plan = null) {
  const pq = planShops(plan) ? '&plan=' + plan.id : '';
  const zeilen = $$(zeilenSel, root);
  const namen = [...new Set(zeilen.map((z) => $('[data-f=name]', z)?.value.trim()).filter(Boolean))];
  let status = {};
  if (namen.length) {
    try { status = (await api('api/preise.php?aktion=status&namen=' + encodeURIComponent(namen.join('|')) + pq)).status; } catch { return; }
  }
  zeilen.forEach((z) => {
    const b = $('.preis-badge', z);
    if (!b) return;
    const name = $('[data-f=name]', z)?.value.trim();
    const s = name ? status[name.toLowerCase()] : null;
    b.hidden = !name;
    if (!s || !s.zuordnungen) {
      b.className = 'preis-badge fehlt';
      b.textContent = 'CHF ?';
      b.title = `Kein Produkt/Preis${pq ? ' in den Läden des Plans' : ''} – klicken zum Zuordnen`;
    } else {
      const g = s.produkte.find((p) => p.preis !== null);
      b.className = 'preis-badge ' + (s.mit_preis ? 'ok' : 'fehlt');
      b.textContent = s.mit_preis ? 'CHF ✓' : 'CHF ?';
      b.title = s.produkte.map((p) => `${shopVon(p.shop).name}: ${p.name} ${p.packung_menge ? mengeText(p.packung_menge, p.packung_einheit) : ''} – ${chf(p.preis)}`).join('\n') + (g ? '' : '\nnoch ohne Preis');
    }
    b.onclick = async (e) => {
      e.preventDefault();
      await artikelZuordnenDialog({ id: s?.artikel_id || null, name, einheit: $('[data-f=einheit]', z)?.value.trim() }, plan);
      preisBadges(root, zeilenSel, plan);
    };
  });
}

export { zahlText };
