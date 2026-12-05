<?php
/**
 * Taegliche Preisaktualisierung.
 *
 * CLI (empfohlen, netcup: CCP > Cronjobs, «PHP-Skript», taeglich z.B. 04:30):
 *     php /pfad/zur/app/cron.php
 * HTTP (falls nur URL-Aufrufe moeglich sind; CRON_TOKEN in der .env setzen):
 *     https://menu.example.ch/cron.php?token=<CRON_TOKEN>
 *
 * Liest pro Laden die aktiven Listenseiten und alle zugeordneten Produkte, deren Preis aelter als 20 h ist.
 * Sperrt ein Laden den Abruf, wird er fuer diesen Lauf uebersprungen (Status «gesperrt» in der App).
 * Danach arbeitet er an laufenden Full Syncs weiter (Admin › Crawler), solange Zeit bleibt.
 * Fuer einen Full Sync lohnt sich ein zusaetzlicher, haeufigerer Cronjob (z.B. stuendlich): Er tut nichts,
 * wenn keine Preise faellig sind und kein Sync laeuft.
 */

declare(strict_types=1);

define('KEIN_JSON_FEHLERHANDLER', true);
require __DIR__ . '/includes/app.php';

$cli = PHP_SAPI === 'cli';
if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    $token = env('CRON_TOKEN');
    if ($token === null || !hash_equals($token, (string) ($_GET['token'] ?? ''))) {
        http_response_code(403);
        echo "Kein Zugriff\n";
        exit;
    }
}

// Nicht doppelt laufen lassen
$sperre = fopen(sys_get_temp_dir() . '/riko-menu-preise-' . md5(APP_ROOT) . '.lock', 'c');
if (!$sperre || !flock($sperre, LOCK_EX | LOCK_NB)) {
    echo "Läuft bereits\n";
    exit(0);
}

@set_time_limit($cli ? 1800 : 120);
ignore_user_abort(true);
$start = microtime(true);
$maxSek = $cli ? 1500 : 100;
$protokoll = $cli ? static function (string $s): void { echo gmdate('H:i:s') . ' ' . $s . PHP_EOL; } : null;
$erg = preise_aktualisieren([
    'art' => 'cron',
    'max_sekunden' => $maxSek,
    'protokoll' => $protokoll,
]);
$rest = $maxSek - (microtime(true) - $start);
$syncs = $rest > 10 ? sync_schritt(null, $rest, $protokoll) : [];
foreach ($erg as $shop => $z) {
    if ($shop === '_zuordnung') { echo "Neue automatische Zuordnungen: {$z['neu']}\n"; continue; }
    echo sprintf("%-8s %-10s geprüft %d, aktualisiert %d, Fehler %d%s\n", $shop, $z['status'], $z['geprueft'], $z['aktualisiert'], $z['fehler'], $z['meldung'] ? ' – ' . $z['meldung'] : '');
}
foreach ($syncs as $shop => $z) {
    echo sprintf("Sync %-8s %-10s %d Seiten%s\n", $shop, $z['status'], $z['seiten'], $z['meldung'] ? ' – ' . $z['meldung'] : '');
}
$geprueft = array_sum(array_map(static fn ($z) => (int) ($z['geprueft'] ?? 0), array_filter($erg, 'is_array')));
app_status_setzen('cron_letzter', sprintf('%d Listen/Produkte geprüft, %d Sync-Seiten, %d s', $geprueft, array_sum(array_column($syncs, 'seiten')), (int) (microtime(true) - $start)));
flock($sperre, LOCK_UN);
