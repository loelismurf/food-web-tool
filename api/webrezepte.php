<?php
/**
 * Rezepte von Websites (Betty Bossi, Fooby, Swissmilk, Schweizer Brot): Suche und Import.
 * Logik in includes/webrezepte.php. Gespeichert wird ueber api/rezepte.php?aktion=speichern.
 *
 * GET  ?aktion=suche&q=&quelle=          -> {treffer:[{quelle, quelle_name, url, titel, bild, rezept_id}], anzahl:{quelle:n}, index:[status]}
 * GET  ?aktion=status                    -> {index:[{quelle, name, anzahl, aktualisiert_at, fehler, veraltet, auto}]}
 * POST ?aktion=index        {quelle, erzwingen?}  Sitemap neu laden (nur wenn veraltet; erzwingen nur Admins)
 * POST ?aktion=vorschau     {url}        -> {rezept: Entwurf mit zutaten[{menge, einheit, name, notiz, original, artikel_vorhanden}], vorhanden, warnungen}
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';
$u = api_user();
$e = eingabe();

switch ($aktion) {
    case 'suche':
        $quelle = (string) ($_GET['quelle'] ?? '');
        json_antwort(web_suche((string) ($_GET['q'] ?? ''), $quelle !== '' ? $quelle : null));

    case 'status':
        json_antwort(['index' => web_index_status()]);

    case 'index':
        nur_post();
        $erzwingen = !empty($e['erzwingen']);
        if ($erzwingen && !ist_admin($u)) { fehler('Nur für Administratoren', 403); }
        json_antwort(['status' => web_index_aktualisieren((string) ($e['quelle'] ?? ''), $erzwingen)]);

    case 'vorschau':
        nur_post();
        json_antwort(['rezept' => web_rezept_vorschau((string) ($e['url'] ?? ''))]);
}

fehler('Unbekannte Aktion', 404);
