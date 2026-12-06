<?php
/**
 * Preise und Laeden (global fuer alle angemeldeten Personen; Laeufe und Listen nur Admins).
 *
 * GET  ?aktion=shops                               -> Laeden mit Status, letzter Lauf, Listen
 * GET  ?aktion=produkte&q=&shop=&ohne=1            -> lokal gespeicherte Produkte
 * GET  ?aktion=produkt&id=                         -> Produkt + Preisverlauf
 * POST ?aktion=produkt_url        {url, artikel_id?}             Produkt ueber Laden-URL hinzufuegen (und abrufen)
 * POST ?aktion=produkt_speichern  {id?, shop, name, marke, preis, packung_menge, packung_einheit, url, artikel_id?}
 * POST ?aktion=produkt_abrufen    {id}                           sofort beim Laden abrufen
 * POST ?aktion=produkt_loeschen   {id}                           (Admin)
 * POST ?aktion=import             {daten, artikel_id?}           Browser-Import (Lesezeichen; daten.teil=1: Seite eines Sortiment-Sammlers)
 * POST ?aktion=sammler_abschluss  {shop, gestartet, seiten, gelesen, neu, aktualisiert, abgebrochen?, meldung?}
 * GET  ?aktion=zuordnung&artikel_id=&q=            -> Zuordnungen + Vorschlaege
 * POST ?aktion=zuordnen           {artikel_id | artikel_name, produkt_id, art: manuell|abgelehnt|entfernen, bevorzugt?}
 * POST ?aktion=auto_zuordnen      {artikel_id?}
 * POST ?aktion=g_pro_stk          {artikel_id, g_pro_stk}
 * GET  ?aktion=status&namen=a|b|c                  -> Preisstatus je Artikelname
 * GET  ?aktion=ohne_zuordnung                      -> Artikel ohne Produkt
 * GET  ?aktion=laeufe                              -> letzte Aktualisierungen
 * POST ?aktion=aktualisieren      {shops?}                       Lauf jetzt starten (Admin, max. 50 s)
 * POST ?aktion=liste_speichern    {id?, url, name, aktiv}        (Admin)
 * POST ?aktion=liste_loeschen     {id}                           (Admin)
 * GET  ?aktion=rezept_kosten&id=&laden=
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';
$u = api_user();
$e = eingabe();

/** artikel_id aus id oder Name (legt den Artikel bei Bedarf an) */
function artikel_aus_eingabe(array $e): int
{
    if (!empty($e['artikel_id'])) { return (int) $e['artikel_id']; }
    $name = trim((string) ($e['artikel_name'] ?? ''));
    if ($name === '') { throw new AppFehler('Artikel fehlt'); }
    return artikel_id_fuer($name, (string) ($e['einheit'] ?? ''));
}

switch ($aktion) {
    case 'shops':
        json_antwort(['shops' => shops_uebersicht(), 'cron' => ['token' => env('CRON_TOKEN') !== null, 'letzter' => db_wert("SELECT MAX(gestartet_at) FROM shop_laeufe WHERE art = 'cron'")]]);

    case 'produkte':
        json_antwort(['produkte' => produkte_suchen((string) ($_GET['q'] ?? ''), ($_GET['shop'] ?? '') ?: null, (int) ($_GET['limit'] ?? 100), !empty($_GET['ohne']))]);

    case 'produkt':
        $id = (int) ($_GET['id'] ?? 0);
        json_antwort(['produkt' => produkt_laden($id), 'verlauf' => preisverlauf($id),
            'artikel' => db_alle("SELECT a.id, a.name, ap.art FROM artikel_produkte ap JOIN artikel a ON a.id = ap.artikel_id WHERE ap.produkt_id = ? AND ap.art <> 'abgelehnt' ORDER BY a.name", [$id])]);

    case 'produkt_url':
        nur_post();
        $r = produkt_aus_url((string) ($e['url'] ?? ''), text_feld($e['name'] ?? '', 250));
        if (!empty($e['artikel_id']) || !empty($e['artikel_name'])) { zuordnung_setzen(artikel_aus_eingabe($e), $r['produkt']['id'], 'manuell'); }
        json_antwort($r);

    case 'produkt_speichern':
        nur_post();
        $p = produkt_manuell_speichern($e);
        if (!empty($e['artikel_id']) || !empty($e['artikel_name'])) { zuordnung_setzen(artikel_aus_eingabe($e), $p['id'], 'manuell'); }
        json_antwort(['produkt' => $p]);

    case 'produkt_abrufen':
        nur_post();
        json_antwort(produkt_neu_abrufen((int) ($e['id'] ?? 0)));

    case 'produkt_loeschen':
        nur_post();
        if (!ist_admin($u)) { fehler('Nur für Administratoren', 403); }
        produkt_loeschen((int) ($e['id'] ?? 0));
        json_antwort(['ok' => true]);

    case 'import':
        nur_post();
        $daten = $e['daten'] ?? null;
        if (!is_array($daten)) { fehler('Keine Daten'); }
        $aid = !empty($e['artikel_id']) ? (int) $e['artikel_id'] : null;
        json_antwort(browser_import($daten, $aid));

    case 'sammler_abschluss':
        nur_post();
        json_antwort(sammler_abschluss($e));

    case 'zuordnung':
        json_antwort(artikel_zuordnung((int) ($_GET['artikel_id'] ?? 0), ($_GET['q'] ?? '') !== '' ? (string) $_GET['q'] : null));

    case 'zuordnen':
        nur_post();
        $aid = artikel_aus_eingabe($e);
        zuordnung_setzen($aid, (int) ($e['produkt_id'] ?? 0), (string) ($e['art'] ?? 'manuell'), !empty($e['bevorzugt']));
        json_antwort(artikel_zuordnung($aid));

    case 'auto_zuordnen':
        nur_post();
        json_antwort(['neu' => auto_zuordnen(!empty($e['artikel_id']) ? (int) $e['artikel_id'] : null)]);

    case 'g_pro_stk':
        nur_post();
        artikel_g_pro_stk_setzen((int) ($e['artikel_id'] ?? 0), $e['g_pro_stk'] ?? null);
        json_antwort(['ok' => true]);

    case 'status':
        json_antwort(['status' => (object) artikel_preisstatus(explode('|', (string) ($_GET['namen'] ?? '')))]);

    case 'ohne_zuordnung':
        json_antwort(['artikel' => artikel_ohne_zuordnung()]);

    case 'laeufe':
        json_antwort(['laeufe' => array_map('lauf_zeile', db_alle('SELECT * FROM shop_laeufe ORDER BY id DESC LIMIT 60'))]);

    case 'aktualisieren':
        nur_post();
        if (!ist_admin($u)) { fehler('Nur für Administratoren', 403); }
        @set_time_limit(90);
        $shops = isset($e['shops']) ? array_values(array_filter((array) $e['shops'], 'is_string')) : null;
        json_antwort(['ergebnis' => preise_aktualisieren(['art' => 'manuell', 'max_sekunden' => 50] + ($shops ? ['shops' => $shops] : []))]);

    case 'liste_speichern':
        nur_post();
        if (!ist_admin($u)) { fehler('Nur für Administratoren', 403); }
        json_antwort(['liste' => liste_speichern($e)]);

    case 'liste_loeschen':
        nur_post();
        if (!ist_admin($u)) { fehler('Nur für Administratoren', 403); }
        liste_loeschen((int) ($e['id'] ?? 0));
        json_antwort(['ok' => true]);

    case 'rezept_kosten':
        json_antwort(rezept_kosten((int) ($_GET['id'] ?? 0), ($_GET['laden'] ?? '') ?: null));
}

fehler('Unbekannte Aktion', 404);
