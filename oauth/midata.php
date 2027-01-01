<?php
/**
 * Anmeldung über MiData (hitobito OAuth 2, db.scout.ch). Optional: nur aktiv mit MIDATA_CLIENT_ID und
 * MIDATA_CLIENT_SECRET in der .env. Doku: hitobito/doc/developer/people/oauth.md
 *
 *  oauth/midata.php                  -> Weiterleitung zu MiData (Anmelden; neues Konto, falls erlaubt)
 *  oauth/midata.php?aktion=verbinden -> Weiterleitung zu MiData (angemeldetes Konto mit MiData verbinden)
 *  oauth/midata.php?code=&state=     -> Callback: Token holen, Profil laden (X-Scope), anmelden bzw. verbinden
 *
 * Redirect-URI in der MiData-Applikation: <APP_URL>/oauth/midata.php (oder MIDATA_REDIRECT_URI).
 * Danach geht es immer zurück zur App (index.html). Meldungen stehen in $_SESSION['meldung'] und
 * kommen einmalig über auth.php?aktion=me ins Frontend. Tokens werden nicht gespeichert.
 */

declare(strict_types=1);

define('KEIN_JSON_FEHLERHANDLER', true);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/konto_service.php';

session_starten();

function zurueck(string $art, ?string $text = null): never
{
    if ($text !== null) { $_SESSION['meldung'] = ['art' => $art, 'text' => $text]; }
    header('Cache-Control: no-store');
    header('Location: ' . app_url('index.html#/'));
    exit;
}

function zugeordnet_text(array $orgs): string
{
    return $orgs ? ' Du gehörst jetzt zu ' . implode(', ', array_map(static fn ($n) => "«{$n}»", $orgs)) . '.' : '';
}

set_exception_handler(static function (Throwable $e): void {
    if ($e instanceof AppFehler) { zurueck('fehler', $e->getMessage()); }
    error_log('[riko-menu] MiData: ' . $e);
    // 42S22 = Spalte fehlt, 42S02 = Tabelle fehlt: Dateien sind neuer als die Datenbank
    if ($e instanceof PDOException && in_array((string) $e->getCode(), ['42S22', '42S02'], true)) {
        zurueck('fehler', 'Die Datenbank ist nicht aktuell. Ein Admin muss install.php einmal aufrufen.');
    }
    zurueck('fehler', 'Anmeldung über MiData fehlgeschlagen' . (app_debug() ? ': ' . $e->getMessage() : '. Bitte später nochmals versuchen.'));
});

if (!midata_aktiv()) {
    zurueck('fehler', 'Die Anmeldung über MiData ist nicht eingerichtet.');
}

// ------------------------------------------------------------------ Schritt 1: Weiterleitung zu MiData
if (!isset($_GET['code']) && !isset($_GET['error'])) {
    $verbinden = ($_GET['aktion'] ?? '') === 'verbinden';
    if ($verbinden && !aktueller_user()) { zurueck('fehler', 'Bitte zuerst anmelden.'); }
    $_SESSION['oauth'] = ['state' => bin2hex(random_bytes(16)), 'modus' => $verbinden ? 'verbinden' : 'login', 'zeit' => time()];
    header('Cache-Control: no-store');
    header('Location: ' . midata_url('/oauth/authorize') . '?' . http_build_query([
        'response_type' => 'code',
        'client_id' => env('MIDATA_CLIENT_ID'),
        'redirect_uri' => midata_redirect_uri(),
        'scope' => midata_scope(),
        'state' => $_SESSION['oauth']['state'],
    ]));
    exit;
}

// ------------------------------------------------------------------ Schritt 2: Callback
$oauth = $_SESSION['oauth'] ?? null;
unset($_SESSION['oauth']);
if (isset($_GET['error'])) {
    zurueck('fehler', ($_GET['error'] === 'access_denied') ? 'Anmeldung über MiData abgebrochen.'
        : 'MiData meldet einen Fehler: ' . mb_substr((string) ($_GET['error_description'] ?? $_GET['error']), 0, 200));
}
if (!is_array($oauth) || !hash_equals($oauth['state'], (string) ($_GET['state'] ?? '')) || time() - (int) $oauth['zeit'] > 900) {
    zurueck('fehler', 'Die Anmeldung über MiData ist abgelaufen oder ungültig. Bitte nochmals versuchen.');
}

$r = http_anfrage('POST', midata_url('/oauth/token'), [
    'headers' => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
    'body' => http_build_query([
        'grant_type' => 'authorization_code',
        'code' => (string) $_GET['code'],
        'redirect_uri' => midata_redirect_uri(),
        'client_id' => env('MIDATA_CLIENT_ID'),
        'client_secret' => env('MIDATA_CLIENT_SECRET'),
    ]),
]);
$token = json_decode($r['body'], true);
if ($r['status'] !== 200 || !is_array($token) || empty($token['access_token'])) {
    $text = midata_fehlertext('Token', $r['status'], $token);
    error_log('[riko-menu] ' . $text);
    zurueck('fehler', $text);
}

$r = http_anfrage('GET', midata_url('/oauth/profile'), [
    'headers' => [
        'Authorization: Bearer ' . $token['access_token'],
        'X-Scope: ' . midata_scope(),
        'Accept: application/json',
    ],
]);
$profil = json_decode($r['body'], true);
if ($r['status'] !== 200 || !is_array($profil) || empty($profil['id']) || !ctype_digit((string) $profil['id'])) {
    $text = midata_fehlertext('Profil', $r['status'], $profil);
    error_log('[riko-menu] ' . $text);
    zurueck('fehler', $text);
}

if ($oauth['modus'] === 'verbinden') {
    $u = aktueller_user();
    if (!$u) { zurueck('fehler', 'Deine Sitzung ist abgelaufen. Bitte anmelden und nochmals verbinden.'); }
    $orgs = midata_verbinden($u, $profil);
    zurueck('ok', 'MiData ist verbunden. Du kannst dich jetzt auch über MiData anmelden.' . zugeordnet_text($orgs));
}

$konto = midata_konto_fuer_login($profil);
sitzung_anmelden($konto['id']);
$text = trim(($konto['neu'] ? 'Willkommen! Dein Konto wurde mit MiData angelegt.' : '') . zugeordnet_text($konto['orgs']));
zurueck('ok', $text !== '' ? $text : null);
