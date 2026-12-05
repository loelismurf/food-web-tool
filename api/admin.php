<?php
/**
 * Nur Admins:
 * GET  ?aktion=users
 * POST ?aktion=user_speichern  {id?, username, name, email, role, aktiv, passwort?}
 * POST ?aktion=user_loeschen   {id}
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';
$admin = api_admin();

if ($aktion === 'users') {
    json_antwort(['users' => array_map(static fn ($u) => [
        'id' => (int) $u['id'], 'username' => $u['username'], 'name' => $u['display_name'], 'email' => $u['email'],
        'role' => $u['role'], 'aktiv' => (bool) $u['aktiv'], 'last_login' => $u['last_login'], 'plaene' => (int) $u['plaene'],
    ], db_alle('SELECT u.*, (SELECT COUNT(*) FROM plan_mitglieder pm WHERE pm.user_id = u.id) AS plaene FROM users u ORDER BY u.display_name, u.username'))]);
}

if ($aktion === 'user_speichern') {
    nur_post();
    $e = eingabe();
    $id = isset($e['id']) && $e['id'] ? (int) $e['id'] : null;
    $username = text_feld($e['username'] ?? '', 100, true, 'Benutzername');
    if (!preg_match('/^[A-Za-z0-9._@-]{2,100}$/', $username)) { fehler('Benutzername: nur Buchstaben, Ziffern und . _ @ -'); }
    $name = text_feld($e['name'] ?? '', 200, true, 'Name');
    $email = text_feld($e['email'] ?? '', 255, false, 'E-Mail');
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) { fehler('Ungültige E-Mail-Adresse'); }
    $role = ($e['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
    $aktiv = !array_key_exists('aktiv', $e) || !empty($e['aktiv']) ? 1 : 0;
    $pw = (string) ($e['passwort'] ?? '');
    if ($pw !== '' && mb_strlen($pw) < 10) { fehler('Das Passwort braucht mindestens 10 Zeichen'); }
    if (db_wert('SELECT 1 FROM users WHERE username = ? AND id <> ?', [$username, $id ?? 0])) { fehler('Benutzername ist bereits vergeben', 409); }
    if ($id === $admin['id'] && ($role !== 'admin' || !$aktiv)) { fehler('Du kannst dir die Admin-Rechte nicht selbst entziehen'); }

    if ($id) {
        db_exec('UPDATE users SET username = ?, display_name = ?, email = ?, role = ?, aktiv = ? WHERE id = ?', [$username, $name, $email, $role, $aktiv, $id]);
        if ($pw !== '') { db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $id]); }
    } else {
        if ($pw === '') { fehler('Für neue Benutzer ist ein Passwort nötig'); }
        db_exec('INSERT INTO users (username, password_hash, display_name, email, role, aktiv, created_at) VALUES (?,?,?,?,?,?,?)',
            [$username, password_hash($pw, PASSWORD_DEFAULT), $name, $email, $role, $aktiv, jetzt()]);
        $id = db_id();
    }
    verlauf(null, $admin['id'], 'user_gespeichert', ['id' => $id, 'username' => $username]);
    json_antwort(['ok' => true, 'id' => $id]);
}

if ($aktion === 'user_loeschen') {
    nur_post();
    $id = (int) (eingabe()['id'] ?? 0);
    if ($id === $admin['id']) { fehler('Du kannst dich nicht selbst löschen'); }
    // Plaene, in denen die Person die einzige verantwortliche ist, wuerden verwaisen
    $verwaist = db_alle("SELECT p.name FROM plaene p JOIN plan_mitglieder pm ON pm.plan_id = p.id AND pm.user_id = ? AND pm.rolle = 'manager'
                         WHERE NOT EXISTS (SELECT 1 FROM plan_mitglieder x WHERE x.plan_id = p.id AND x.rolle = 'manager' AND x.user_id <> ?)", [$id, $id]);
    if ($verwaist) {
        fehler('Die Person ist einzige Verantwortliche in: ' . implode(', ', array_column($verwaist, 'name')) . '. Zuerst eine andere Person als verantwortlich eintragen oder das Konto nur deaktivieren.', 409);
    }
    db_exec('DELETE FROM users WHERE id = ?', [$id]);
    verlauf(null, $admin['id'], 'user_geloescht', ['id' => $id]);
    json_antwort(['ok' => true]);
}

fehler('Unbekannte Aktion', 404);
