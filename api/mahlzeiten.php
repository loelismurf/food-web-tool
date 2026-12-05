<?php
/**
 * Eintraege im Wochenplan. Alle Aktionen brauchen plan_id (Query) und das Recht "planen".
 *
 * POST ?aktion=speichern&plan_id=    {id?, version?, tag, typ_id, titel, kategorie_id, personen, notiz, rezepte[], artikel[]}
 * POST ?aktion=verschieben&plan_id=  {id, tag, typ_id, index?, kopieren?}
 * POST ?aktion=loeschen&plan_id=     {id}
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';
$u = api_user();
nur_post();
$plan = plan_pruefen((int) ($_GET['plan_id'] ?? 0), $u, 'planen');
$e = eingabe();

switch ($aktion) {
    case 'speichern':
        json_antwort(['mahlzeit' => mahlzeit_speichern($plan, $u, $e)]);

    case 'verschieben':
        json_antwort(mahlzeit_verschieben($plan, $u, $e));

    case 'loeschen':
        mahlzeit_loeschen($plan, $u, (int) ($e['id'] ?? 0));
        json_antwort(['ok' => true]);
}

fehler('Unbekannte Aktion', 404);
