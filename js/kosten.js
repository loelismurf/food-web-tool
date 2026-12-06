// Plan-Tabs «Kosten» (pro Menue, pro Tag, Hochrechnung Lager) und «Bestellliste» (pro Laden)
import { $, $$, esc, api, toast, dPlus, datum, datumKurz, wochentag, zeit } from './core.js';
import { mengeText, zahlText } from './mengen.js';
import { shopsLaden, shopPill, chf, artikelZuordnenDialog, planShops, planShopsText } from './preise.js';

const tagText = (plan, t) => `${wochentag(dPlus(plan.start_datum, t))} ${datumKurz(dPlus(plan.start_datum, t))}`;
// Nur die Laeden des Plans (plus «Eigener Laden»)
const planLadenListe = (shops, plan) => { const nur = planShops(plan); return nur ? shops.filter((s) => nur.includes(s.code)) : shops; };
const ladenWahl = (shops, aktuell, mitGuenstigst) => `${mitGuenstigst ? `<option value="" ${!aktuell ? 'selected' : ''}>Günstigster Laden</option>` : ''}${shops.map((s) => `<option value="${esc(s.code)}" ${s.code === aktuell ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}`;

// ======================================================================= Kosten
export async function kostenRendern(P, kannPlanen) {
  const ziel = $('#plan-inhalt');
  const plan = P.daten.plan;
  ziel.innerHTML = '<div class="lade"><span class="spinner"></span></div>';
  const shops = planLadenListe(await shopsLaden(), plan);
  const laden = shops.some((s) => s.code === plan.laden) ? plan.laden : '';
  const k = await api(`api/kosten.php?aktion=kosten&id=${plan.id}&laden=${encodeURIComponent(laden)}`);
  const g = k.gesamt;
  const typName = (id) => P.daten.typen.find((t) => t.id === id)?.name || '';
  const sortTyp = Object.fromEntries(P.daten.typen.map((t, i) => [t.id, i]));
  const proTag = {};
  k.mahlzeiten.forEach((m) => { (proTag[m.tag] ||= []).push(m); });
  Object.values(proTag).forEach((l) => l.sort((a, b) => (sortTyp[a.typ_id] - sortTyp[b.typ_id]) || a.sort - b.sort));
  const abdeckungPz = Math.round(g.abdeckung * 100);
  const ca = (b) => (b ? '<span class="unter" title="Mengen teils umgerechnet (g↔ml, Stück) – ungefähr">ca. </span>' : '');

  ziel.innerHTML = `
    <div class="zeile-flex" style="margin-bottom:14px">
      <label class="unter">Preise von</label>
      <select class="eingabe" id="k-laden" style="width:auto">${ladenWahl(shops, laden, true)}</select>
      <span class="unter">Einkauf bei ${esc(planShopsText(plan))} (<a href="#/plan/${plan.id}/einstellungen">ändern</a>) · ${k.preisstand ? 'Preisstand ' + esc(zeit(k.preisstand)) : 'Noch keine Preise gespeichert'} · Migros-Region ${esc(k.region.name)} (<a href="#/plan/${plan.id}/einstellungen">ändern</a>) · <a href="#/preise">Preise verwalten</a></span>
    </div>
    <div class="kpi-raster">
      <div class="karte kpi-karte"><div class="t">Kosten geplant</div><div class="w">CHF ${chf(g.kosten)}</div><div class="unter">${g.zeilen_mit_preis} von ${g.zeilen} Mengen mit Preis</div></div>
      <div class="karte kpi-karte haupt"><div class="t">Hochrechnung Lager</div><div class="w">CHF ${chf(g.hochrechnung)}</div><div class="unter">${abdeckungPz < 100 ? `fehlende Preise geschätzt (${abdeckungPz}% bekannt)` : 'alle Preise bekannt'}${g.tage_ohne_eintrag ? ` · ${g.tage_ohne_eintrag} Tag(e) ohne Einträge hochgerechnet` : ''}</div></div>
      <div class="karte kpi-karte"><div class="t">pro Person und Tag</div><div class="w">CHF ${chf(g.hoch_pro_person_tag)}</div><div class="unter">${g.personentage} Personentage${g.pro_person_tag !== null ? ` · bekannt CHF ${chf(g.pro_person_tag)}` : ''}</div></div>
      <div class="karte kpi-karte"><div class="t">Preisabdeckung</div><div class="w">${abdeckungPz}%</div><div class="balken"><span style="width:${abdeckungPz}%"></span></div></div>
    </div>
    ${k.fehlend.length ? `<details class="karte pad fehlend-box" ${abdeckungPz < 80 ? 'open' : ''}><summary><b>${k.fehlend.length} Artikel ohne Preis</b> <span class="unter">– zuordnen, damit die Kosten vollständig werden</span></summary>
      <div class="ohne-liste" style="margin-top:10px">${k.fehlend.map((f) => `<button class="chip" data-zu="${f.artikel_id}" title="${esc(f.grund)}">${esc(f.name)} <span class="unter">${f.anzahl}× · ${esc(f.grund)}</span></button>`).join('')}</div></details>` : ''}
    <div class="karte tabelle-scroll" style="margin-top:14px"><table class="admin-tabelle kosten-tabelle">
      <thead><tr><th>Tag / Eintrag</th><th class="r">Personen</th><th class="r">Portionen</th><th class="r">Kosten CHF</th><th class="r">pro Portion / Person</th></tr></thead>
      <tbody>${k.tage.map((t) => `
        <tr class="tag-zeile ${t.geplant ? '' : 'leer-tag'}"><td><b>${esc(tagText(plan, t.tag))}</b></td><td class="r">${t.personen}</td><td></td><td class="r"><b>${chf(t.kosten)}</b></td><td class="r">${t.pro_person !== null ? chf(t.pro_person) + ' / Pers.' : '<span class="unter">nichts geplant</span>'}</td></tr>
        ${(proTag[t.tag] || []).map((m) => `<tr class="mz-zeile" data-mz="${m.id}"><td><span class="unter">${esc(typName(m.typ_id))}</span> ${esc(m.titel || '–')}${m.fehlend ? ` <span class="pill warn" title="Artikel ohne Preis">${m.fehlend} ohne Preis</span>` : ''}</td>
          <td class="r">${m.personen}</td><td class="r">${zahlText(m.portionen)}</td><td class="r">${ca(m.ungefaehr)}${chf(m.kosten)}</td><td class="r">${m.pro_portion !== null ? chf(m.pro_portion) : '–'}</td></tr>`).join('')}`).join('')}
      </tbody>
      <tfoot><tr><td><b>Total geplant</b></td><td></td><td></td><td class="r"><b>${chf(g.kosten)}</b></td><td></td></tr></tfoot>
    </table></div>
    <p class="unter">Kosten pro Eintrag sind anteilig (gebrauchte Menge × Preis pro Einheit). Was tatsächlich eingekauft wird (ganze Packungen), zeigt die <a href="#/plan/${plan.id}/bestellliste">Bestellliste</a>. Klick auf einen Eintrag zeigt die Zutaten.</p>`;

  $('#k-laden').onchange = async () => {
    const wert = $('#k-laden').value;
    plan.laden = wert || null;
    if (kannPlanen) { try { await api(`api/kosten.php?aktion=laden&id=${plan.id}`, { body: { laden: wert } }); } catch (e) { toast(e.message, 'fehler'); } }
    kostenRendern(P, kannPlanen);
  };
  $$('[data-zu]', ziel).forEach((b) => { b.onclick = async () => { await artikelZuordnenDialog({ id: Number(b.dataset.zu), name: b.firstChild.textContent.trim() }, plan); kostenRendern(P, kannPlanen); }; });
  $$('tr[data-mz]', ziel).forEach((tr) => {
    tr.onclick = () => {
      const offen = tr.nextElementSibling?.classList.contains('mz-detail');
      $$('.mz-detail', ziel).forEach((x) => x.remove());
      if (offen) return;
      const m = k.mahlzeiten.find((x) => x.id === Number(tr.dataset.mz));
      tr.insertAdjacentHTML('afterend', `<tr class="mz-detail"><td colspan="5"><table class="mengen-tabelle"><tbody>${m.zeilen.map((z) => `<tr>
          <td class="r">${esc(mengeText(z.menge, z.einheit))}</td><td>${esc(z.name)} <span class="unter">${esc(z.quelle)}</span></td>
          <td>${z.produkt ? `${shopPill(z.produkt.shop)} <span class="unter">${esc(z.produkt.name)} ${z.produkt.packung_menge ? esc(mengeText(z.produkt.packung_menge, z.produkt.packung_einheit)) : ''} à ${chf(z.produkt.preis)}</span>` : `<button class="btn klein" data-zu2="${z.artikel_id}" data-n="${esc(z.name)}">${esc(z.grund)} – zuordnen</button>`}</td>
          <td class="r">${z.kosten !== null ? (z.ungefaehr ? 'ca. ' : '') + chf(z.kosten) : '–'}</td></tr>`).join('')}</tbody></table></td></tr>`);
      $$('[data-zu2]', ziel).forEach((b) => { b.onclick = async (e) => { e.stopPropagation(); await artikelZuordnenDialog({ id: Number(b.dataset.zu2), name: b.dataset.n }, plan); kostenRendern(P, kannPlanen); }; });
    };
  });
}

// ======================================================================= Bestellliste
const BL = { laden: null, von: 0, bis: null };

export async function bestelllisteRendern(P) {
  const ziel = $('#plan-inhalt');
  const plan = P.daten.plan;
  ziel.innerHTML = '<div class="lade"><span class="spinner"></span></div>';
  const shops = planLadenListe(await shopsLaden(), plan);
  if (BL.planId !== plan.id) Object.assign(BL, { planId: plan.id, laden: plan.laden, von: 0, bis: plan.tage_anzahl - 1 });
  // Laden muss zum Plan gehoeren (Auswahl kann sich in den Einstellungen geaendert haben)
  if (!shops.some((s) => s.code === BL.laden)) BL.laden = (shops.find((s) => s.code !== 'eigen') || shops[0]).code;
  BL.bis = Math.min(BL.bis ?? plan.tage_anzahl - 1, plan.tage_anzahl - 1);
  const qs = `id=${plan.id}&laden=${encodeURIComponent(BL.laden)}&von=${BL.von}&bis=${BL.bis}`;
  const b = await api('api/kosten.php?aktion=bestellliste&' + qs);
  const tage = [...Array(plan.tage_anzahl).keys()];
  const gruppen = {};
  b.positionen.forEach((p) => { (gruppen[p.abteilung] ||= []).push(p); });

  ziel.innerHTML = `
    <div class="zeile-flex bl-filter" style="margin-bottom:14px">
      <select class="eingabe" id="bl-laden" style="width:auto">${ladenWahl(shops, BL.laden, false)}</select>
      <label class="unter">von</label><select class="eingabe" id="bl-von" style="width:auto">${tage.map((t) => `<option value="${t}" ${t === b.von ? 'selected' : ''}>${esc(tagText(plan, t))}</option>`).join('')}</select>
      <label class="unter">bis</label><select class="eingabe" id="bl-bis" style="width:auto">${tage.map((t) => `<option value="${t}" ${t === b.bis ? 'selected' : ''}>${esc(tagText(plan, t))}</option>`).join('')}</select>
      <span class="spacer"></span>
      <a class="btn" href="api/kosten.php?aktion=bestellliste&format=csv&${qs}">⬇ CSV</a>
      <button class="btn" id="bl-druck">Drucken</button>
    </div>
    <div class="druck-kopf"><h2>Bestellliste ${esc(b.laden.name)}${b.laden.code === 'migros' ? ' (' + esc(b.region.name) + ')' : ''} – ${esc(plan.name)}</h2><div>${esc(datum(b.von_datum))} – ${esc(datum(b.bis_datum))}</div></div>
    <div class="karte tabelle-scroll"><table class="admin-tabelle bestell-tabelle">
      <thead><tr><th></th><th>Artikel</th><th class="r">Bedarf</th><th>Produkt bei ${esc(b.laden.name)}</th><th class="r">Anzahl</th><th class="r">à CHF</th><th class="r">Total CHF</th></tr></thead>
      ${Object.entries(gruppen).map(([abt, liste]) => `<tbody><tr class="abt-zeile"><td colspan="7">${esc(abt)}</td></tr>${liste.map((p) => `<tr>
          <td><input type="checkbox" class="bl-check" aria-label="erledigt"></td>
          <td>${esc(p.name)}</td>
          <td class="r nowrap">${p.ungefaehr ? 'ca. ' : ''}${esc(p.bedarf_text)}${p.zusaetzlich.length ? `<div class="unter">+ ${esc(p.zusaetzlich.join(' + '))} (nicht umrechenbar)</div>` : ''}</td>
          <td>${esc(p.produkt.marke ? p.produkt.marke + ' ' : '')}${esc(p.produkt.name)}${p.produkt.url ? ` <a href="${esc(p.produkt.url)}" target="_blank" rel="noopener" class="unter">↗</a>` : ''}
            <div class="unter">${p.produkt.packung_menge ? esc(mengeText(p.produkt.packung_menge, p.produkt.packung_einheit)) + ' · ' : ''}Nr. ${esc(p.produkt.nummer)}${p.produkt.status !== 'ok' ? ' · Preis evtl. veraltet' : ''}</div></td>
          <td class="r"><b>${p.packungen}</b></td>
          <td class="r">${chf(p.produkt.preis)}</td>
          <td class="r">${chf(p.kosten)}</td></tr>`).join('')}</tbody>`).join('')}
      <tfoot><tr><td></td><td colspan="5"><b>Total ${esc(b.laden.name)}</b> <span class="unter">(ganze Packungen)</span></td><td class="r"><b>${chf(b.summe)}</b></td></tr></tfoot>
    </table></div>
    ${b.positionen.length === 0 ? '<p class="unter">Für diesen Laden und Zeitraum gibt es noch keine Artikel mit Produkt.</p>' : ''}
    ${b.ohne_produkt.length ? `<section class="karte pad" style="margin-top:14px">
      <h3 style="margin-top:0">Ohne Produkt bei ${esc(b.laden.name)} (${b.ohne_produkt.length})</h3>
      <p class="unter">Diese Artikel anderswo einkaufen oder hier ein Produkt zuordnen.</p>
      <table class="mengen-tabelle"><tbody>${b.ohne_produkt.map((o) => `<tr><td>${esc(o.name)}</td><td class="r">${esc(o.menge_text)}</td><td class="unter">${esc(o.grund)}</td>
        <td class="r keine-druck"><button class="btn klein" data-zu="${o.artikel_id}" data-n="${esc(o.name)}">Zuordnen</button></td></tr>`).join('')}</tbody></table>
    </section>` : ''}
    <p class="unter">Mengen aller Einträge im Zeitraum zusammengezählt und auf ganze Packungen aufgerundet${b.preisstand ? ` · ältester Preis vom ${esc(zeit(b.preisstand))}` : ''}.</p>`;

  $('#bl-laden').onchange = () => { BL.laden = $('#bl-laden').value; bestelllisteRendern(P); };
  $('#bl-von').onchange = () => { BL.von = Number($('#bl-von').value); BL.bis = Math.max(BL.von, BL.bis); bestelllisteRendern(P); };
  $('#bl-bis').onchange = () => { BL.bis = Number($('#bl-bis').value); BL.von = Math.min(BL.von, BL.bis); bestelllisteRendern(P); };
  $('#bl-druck').onclick = () => window.print();
  $$('[data-zu]', ziel).forEach((btn) => { btn.onclick = async () => { await artikelZuordnenDialog({ id: Number(btn.dataset.zu), name: btn.dataset.n }, plan); bestelllisteRendern(P); }; });
}
