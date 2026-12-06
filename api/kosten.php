<?php
/**
 * Kosten und Bestellliste eines Plans (rechnet mit den lokal gespeicherten Preisen).
 *
 * GET  ?aktion=kosten&id=&laden=                        -> pro Eintrag (Menue), pro Tag, Lager gesamt + Hochrechnung
 * GET  ?aktion=bestellliste&id=&laden=&von=&bis=        -> Bestellliste (von/bis = Tag-Offsets)
 * GET  ?aktion=bestellliste&...&format=csv              -> Datei-Download
 * POST ?aktion=laden&id=        {laden}                 Standard-Laden des Plans (planen); leer = guenstigster
 *
 * Kauft ein Plan nur in bestimmten Laeden ein (plaene.laeden), rechnen Kosten und Bestellliste nur mit deren
 * Produkten und den von Hand erfassten Preisen («Eigener Laden»).
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';
$u = api_user();
$id = (int) ($_GET['id'] ?? 0);
$e = eingabe();

switch ($aktion) {
    case 'kosten':
        $plan = plan_pruefen($id, $u, 'lesen');
        $laden = array_key_exists('laden', $_GET) ? (string) $_GET['laden'] : ($plan['laden'] ?? '');
        json_antwort(plan_kosten($id, $u, $laden ?: null));

    case 'bestellliste':
        $plan = plan_pruefen($id, $u, 'lesen');
        $laden = (string) ($_GET['laden'] ?? ($plan['laden'] ?? ''));
        $b = bestellliste($id, $u, $laden, (int) ($_GET['von'] ?? 0), (int) ($_GET['bis'] ?? 999));
        if (($_GET['format'] ?? '') === 'csv') {
            $name = nc_dateiname($plan['name'] . ' - Bestellliste ' . $b['laden']['name']) . '.csv';
            header('Content-Type: text/csv; charset=utf-8');
            header("Content-Disposition: attachment; filename=\"" . preg_replace('/[^A-Za-z0-9._-]/', '_', $name) . "\"; filename*=UTF-8''" . rawurlencode($name));
            header('Cache-Control: no-store');
            echo bestellliste_csv($b);
            exit;
        }
        json_antwort($b);

    case 'laden':
        nur_post();
        $plan = plan_pruefen($id, $u, 'planen');
        $laden = laden_pruefen((string) ($e['laden'] ?? ''));
        $erlaubt = plan_laeden($plan);
        if ($laden !== null && $erlaubt !== null && !in_array($laden, $erlaubt, true)) { fehler('Dieser Laden ist im Plan nicht ausgewählt'); }
        db_exec('UPDATE plaene SET laden = ? WHERE id = ?', [$laden, $id]);
        verlauf($id, $u['id'], 'laden_gesetzt', $laden ?? 'guenstigst');
        json_antwort(['laden' => $laden]);
}

fehler('Unbekannte Aktion', 404);
