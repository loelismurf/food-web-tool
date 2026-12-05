<?php
/**
 * GET  ?aktion=me        -> {user|null, orgs, csrf, konfig, nextcloud}
 * POST ?aktion=login     {username, passwort}
 * POST ?aktion=logout
 * POST ?aktion=passwort  {alt, neu}
 * POST ?aktion=profil    {name, email}
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';

function user_oeffentlich(array $u): array
{
    return ['id' => (int) $u['id'], 'username' => $u['username'], 'name' => $u['display_name'] ?: $u['username'], 'email' => $u['email'], 'admin' => ist_admin($u)];
}

if ($aktion === 'me') {
    session_starten();
    $u = aktueller_user();
    $csrf = csrf_token();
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
        'konfig' => [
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
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $u['id'];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    db_exec('UPDATE users SET last_login = ? WHERE id = ?', [jetzt(), $u['id']]);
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
    $u = api_user();
    $e = eingabe();
    $row = db_eins('SELECT password_hash FROM users WHERE id = ?', [$u['id']]);
    if (!password_verify((string) ($e['alt'] ?? ''), $row['password_hash'])) { fehler('Aktuelles Passwort ist falsch'); }
    $neu = (string) ($e['neu'] ?? '');
    if (mb_strlen($neu) < 10) { fehler('Das neue Passwort braucht mindestens 10 Zeichen'); }
    db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($neu, PASSWORD_DEFAULT), $u['id']]);
    json_antwort(['ok' => true]);
}

if ($aktion === 'profil') {
    nur_post();
    $u = api_user();
    $e = eingabe();
    $email = text_feld($e['email'] ?? '', 255, false, 'E-Mail');
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) { fehler('Ungültige E-Mail-Adresse'); }
    db_exec('UPDATE users SET display_name = ?, email = ? WHERE id = ?', [text_feld($e['name'] ?? '', 200, true, 'Name'), $email, $u['id']]);
    json_antwort(['ok' => true]);
}

fehler('Unbekannte Aktion', 404);
