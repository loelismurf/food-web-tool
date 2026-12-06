<?php
/**
 * Rezepte und Artikel (global fuer alle angemeldeten Personen).
 *
 * GET  ?aktion=liste&q=
 * GET  ?aktion=laden&id=&plan=           plan: Rezept aus einem Plan geoeffnet -> plan {id, name, laeden} fuer die Preise
 * GET  ?aktion=mehrere&ids=1,2,3          -> {rezepte:{id: rezept}} (fuer Mengenvorschau)
 * POST ?aktion=speichern                  {id?, version?, name, portionen, zubereitung, quelle, tags, zutaten:[{name, menge, einheit, notiz}]}
 * POST ?aktion=loeschen                   {id}
 * POST ?aktion=kopieren                   {id}
 *
 * GET  ?aktion=artikel_suche&q=
 * GET  ?aktion=artikel_liste
 * POST ?aktion=artikel_speichern          {id?, name, einheit, abteilung}
 * POST ?aktion=artikel_loeschen           {id}
 * POST ?aktion=artikel_zusammenfuehren    {von, nach}
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';
$u = api_user();
$e = eingabe();

switch ($aktion) {
    case 'liste':
        json_antwort(['rezepte' => rezepte_liste((string) ($_GET['q'] ?? ''))]);

    case 'laden':
        $plan = empty($_GET['plan']) ? null : plan_pruefen((int) $_GET['plan'], $u, 'lesen');
        json_antwort(['rezept' => rezept_laden((int) ($_GET['id'] ?? 0)),
            'plan' => $plan ? ['id' => (int) $plan['id'], 'name' => $plan['name'], 'laeden' => plan_laeden_auswahl($plan)] : null]);

    case 'mehrere':
        $ids = array_slice(array_unique(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? ''))))), 0, 50);
        $erg = [];
        foreach ($ids as $rid) {
            try { $erg[$rid] = rezept_laden($rid); } catch (AppFehler $ex) { /* geloescht: auslassen */ }
        }
        json_antwort(['rezepte' => (object) $erg]);

    case 'speichern':
        nur_post();
        json_antwort(['rezept' => rezept_speichern($u, $e)]);

    case 'loeschen':
        nur_post();
        rezept_loeschen($u, (int) ($e['id'] ?? 0));
        json_antwort(['ok' => true]);

    case 'kopieren':
        nur_post();
        json_antwort(['rezept' => rezept_kopieren($u, (int) ($e['id'] ?? 0))]);

    case 'artikel_suche':
        json_antwort(['artikel' => artikel_suchen((string) ($_GET['q'] ?? ''))]);

    case 'artikel_liste':
        json_antwort(['artikel' => artikel_liste()]);

    case 'artikel_speichern':
        nur_post();
        json_antwort(['artikel' => artikel_speichern($e)]);

    case 'artikel_loeschen':
        nur_post();
        artikel_loeschen((int) ($e['id'] ?? 0));
        json_antwort(['ok' => true]);

    case 'artikel_zusammenfuehren':
        nur_post();
        artikel_zusammenfuehren((int) ($e['von'] ?? 0), (int) ($e['nach'] ?? 0));
        json_antwort(['ok' => true]);
}

fehler('Unbekannte Aktion', 404);
