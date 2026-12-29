<?php
/**
 * GET  ?aktion=me             -> {user|null, orgs, csrf, konfig, nextcloud, meldung}
 *                                 meldung: {art: ok|fehler, text} aus dem MiData-Callback (einmalig)
 * POST ?aktion=login          {username, passwort}
 * POST ?aktion=registrieren   {username, name, email, passwort, website (Honigtopf, leer)}  -> angemeldet
 * POST ?aktion=logout
 * POST ?aktion=passwort       {alt, neu}   (alt entfällt, wenn das Konto noch kein Passwort hat)
 * POST ?aktion=profil         {name, email}
 * POST ?aktion=midata_trennen
 *
 * Anmelden und Verbinden über MiData: oauth/midata.php (Weiterleitung, kein JSON).
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';

function user_oeffentlich(array $u): array
{
    return ['id' => (int) $u['id'], 'username' => $u['username'], 'name' => $u['display_name'] ?: $u['username'], 'email' => $u['email'], 'admin' => ist_admin($u),
        'midata' => $u['midata_id'] !== null, 'hat_passwort' => $u['hat_passwort'], 'freigeschaltet' => user_freigeschaltet($u)];
}

/** Session nach erfolgreicher Anmeldung (neue Session-ID gegen Session Fixation) */
function anmelden(int $userId): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    db_exec('UPDATE users SET last_login = ? WHERE id = ?', [jetzt(), $userId]);
}

if ($aktion === 'me') {
    session_starten();
    $u = aktueller_user();
    $csrf = csrf_token();
    $meldung = $_SESSION['meldung'] ?? null;
    unset($_SESSION['meldung']);
    session_freigeben();
    $nc = null;
    if ($u && nc_aktiv()) {
        $row = db_eins('SELECT nc_user_id, created_at FROM nc_verbindungen WHERE user_id = ?', [$u['id']]);
        $nc = ['verbunden' => (bool) $row, 'user_id' => $row['nc_user_id'] ?? null, 'seit' => $row['created_at'] ?? null];
    }
    json_antwort([
        'user' => $u ? user_oeffentlich($u) : null,
        'orgs' => $u ? orgs_fuer_user($u) : [],
        'csrf' => $csrf,
        'nextcloud' => $nc,
        'meldung' => $meldung,
        'konfig' => [
            'registrierung' => registrierung_aktiv(),
            'midata' => midata_aktiv(),
            'midata_registrierung' => midata_registrierung_aktiv(),
            'app_name' => env('APP_NAME', 'Riko Menüplan'),
            'nc_aktiv' => nc_aktiv(),
            'nc_url' => nc_aktiv() ? env('NC_URL') : null,
            'abteilungen' => ABTEILUNGEN,
            'einheiten' => EINHEITEN,
        ],
    ]);
}

if ($aktion === 'login') {
    nur_post();
    session_starten();
    csrf_pruefen();
    $e = eingabe();
    $name = trim((string) ($e['username'] ?? ''));
    $pw = (string) ($e['passwort'] ?? '');
    $schluessel = 'u:' . mb_strtolower($name) . '|ip:' . ($_SERVER['REMOTE_ADDR'] ?? '');
    if (login_gesperrt($schluessel)) { fehler('Zu viele Fehlversuche. Bitte in ' . LOGIN_FENSTER_MIN . ' Minuten erneut versuchen.', 429); }
    $u = $name !== '' ? db_eins('SELECT * FROM users WHERE username = ?', [$name]) : null;
    if (!$u || !password_verify($pw, $u['password_hash'])) {
        login_fehlschlag($schluessel);
        fehler('Benutzername oder Passwort falsch', 401);
    }
    if (!(int) $u['aktiv']) { fehler('Dieses Konto ist deaktiviert', 403); }
    login_erfolg($schluessel);
    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
    }
    anmelden((int) $u['id']);
    json_antwort(['ok' => true]);
}

if ($aktion === 'registrieren') {
    nur_post();
    session_starten();
    csrf_pruefen();
    $e = eingabe();
    // Honigtopf: das Feld ist für Menschen unsichtbar, Bots füllen es aus
    if (trim((string) ($e['website'] ?? '')) !== '') { fehler('Registrierung fehlgeschlagen', 400); }
    $id = konto_registrieren($e, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    anmelden($id);
    json_antwort(['ok' => true]);
}

if ($aktion === 'logout') {
    nur_post();
    session_starten();
    csrf_pruefen();
    $_SESSION = [];
    session_destroy();
    json_antwort(['ok' => true]);
}

if ($aktion === 'passwort') {
    nur_post();
    $u = api_user(false, false);
    $e = eingabe();
    $row = db_eins('SELECT password_hash FROM users WHERE id = ?', [$u['id']]);
    // Konten nur mit MiData haben noch kein Passwort und legen eines ohne altes fest
    if ($row['password_hash'] !== '' && !password_verify((string) ($e['alt'] ?? ''), $row['password_hash'])) { fehler('Aktuelles Passwort ist falsch'); }
    $neu = passwort_pruefen($e['neu'] ?? '');
    db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($neu, PASSWORD_DEFAULT), $u['id']]);
    json_antwort(['ok' => true]);
}

if ($aktion === 'profil') {
    nur_post();
    $u = api_user(false, false);
    $e = eingabe();
    $email = email_pruefen($e['email'] ?? '');
    db_exec('UPDATE users SET display_name = ?, email = ? WHERE id = ?', [text_feld($e['name'] ?? '', 200, true, 'Name'), $email, $u['id']]);
    json_antwort(['ok' => true]);
}

if ($aktion === 'midata_trennen') {
    nur_post();
    midata_trennen(api_user(false, false));
    json_antwort(['ok' => true]);
}

fehler('Unbekannte Aktion', 404);
