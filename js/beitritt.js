// Organisation beitreten (Organisations-ID, Einladung) oder gruenden: Warteseite und #/org/neu
import { $, $$, esc, api, toast, spinnerBtn } from './core.js';

/**
 * Zeichnet die Bloecke in `ziel` (Daten von org.php?aktion=beitritt).
 * nachher(orgId|null): nach einer Aenderung; orgId = Organisation, zu der die Person jetzt gehoert.
 */
export async function beitrittZeichnen(ziel, nachher) {
  const d = await api('api/org.php?aktion=beitritt');
  const gruppen = d.midata_gruppen;
  ziel.innerHTML = `
    ${d.einladungen.map((a) => `<div class="hinweis info beitritt-zeile"><div><b>${esc(a.name)}</b> lädt dich ein${a.rolle === 'admin' ? ' (als Admin)' : ''}.<br><span class="unter">Deren Admins sehen dann deinen Namen und deine E-Mail-Adresse.</span></div>
      <div class="aktionen"><button class="btn klein primaer" data-annehmen="${a.org_id}">Annehmen</button><button class="btn klein" data-ablehnen="${a.org_id}">Ablehnen</button></div></div>`).join('')}
    ${d.anfragen.map((a) => `<div class="hinweis warn beitritt-zeile"><div>Anfrage an <b>${esc(a.name)}</b> ist offen. Ein Admin der Organisation muss sie annehmen.</div>
      <div class="aktionen"><button class="btn klein" data-zurueck="${a.org_id}">Zurückziehen</button></div></div>`).join('')}
    <form class="karte pad beitritt-block" id="bt-form">
      <h2>Organisation beitreten</h2>
      <div class="feld"><label for="bt-id">Organisations-ID</label>
        <div class="zeile-flex"><input class="eingabe" id="bt-id" placeholder="z.B. ABCD-2345" maxlength="20" autocomplete="off" required style="flex:1;min-width:140px"><button class="btn primaer" type="submit">Anfragen</button></div>
        <div class="hilfe">Die ID steht auf der Seite der Organisation. Frag jemanden, der schon dabei ist. Danach nimmt dich ein Admin der Organisation auf.</div></div>
    </form>
    <form class="karte pad beitritt-block" id="bg-form">
      <h2>Organisation gründen</h2>
      <div class="feld"><label for="bg-name">Name</label><input class="eingabe" id="bg-name" maxlength="200" required placeholder="z.B. Pfadi Musterdorf" value="${esc(gruppen.length === 1 ? gruppen[0].name : '')}">
        <div class="hilfe">Du wirst Admin und kannst sofort loslegen. Gibt es deine Organisation schon, tritt ihr besser bei.</div></div>
      ${gruppen.length ? `<div class="feld"><label>Mit MiData verknüpfen</label>
        ${gruppen.map((g) => `<label class="check"><input type="checkbox" data-gruppe="${g.id}" checked> ${esc(g.name || 'Gruppe ' + g.id)}</label>`).join('')}
        <div class="hilfe">Wer in einer dieser Gruppen ist und sich über MiData anmeldet, gehört automatisch zu deiner Organisation.</div></div>` : ''}
      <button class="btn" type="submit">Gründen</button>
    </form>`;

  const senden = async (btn, aktion, body, ok) => {
    spinnerBtn(btn, true);
    try { ok(await api('api/org.php?aktion=' + aktion, { body })); } catch (e) { toast(e.message, 'fehler', 7000); spinnerBtn(btn, false); }
  };
  $$('[data-annehmen]', ziel).forEach((b) => { b.onclick = () => senden(b, 'einladung', { org_id: Number(b.dataset.annehmen), annehmen: true }, () => { toast('Willkommen!', 'ok'); nachher(Number(b.dataset.annehmen)); }); });
  $$('[data-ablehnen]', ziel).forEach((b) => { b.onclick = () => senden(b, 'einladung', { org_id: Number(b.dataset.ablehnen), annehmen: false }, () => nachher(null)); });
  $$('[data-zurueck]', ziel).forEach((b) => { b.onclick = () => senden(b, 'anfrage_zurueck', { org_id: Number(b.dataset.zurueck) }, () => { toast('Anfrage zurückgezogen'); nachher(null); }); });
  $('#bt-form', ziel).onsubmit = (e) => {
    e.preventDefault();
    senden($('button[type=submit]', e.target), 'anfragen', { kennung: $('#bt-id', ziel).value }, (r) => {
      toast(r.aufgenommen ? `Du gehörst jetzt zu «${r.org}»` : `Anfrage an «${r.org}» geschickt`, 'ok');
      nachher(null);
    });
  };
  $('#bg-form', ziel).onsubmit = (e) => {
    e.preventDefault();
    const midata = $$('[data-gruppe]', ziel).filter((c) => c.checked).map((c) => Number(c.dataset.gruppe));
    senden($('button[type=submit]', e.target), 'erstellen', { name: $('#bg-name', ziel).value, midata }, (r) => { toast('Organisation gegründet', 'ok'); nachher(r.id); });
  };
}
