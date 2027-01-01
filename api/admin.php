<?php
/**
 * Nur Systemadmins (Admin-Bereich «Benutzer»):
 * GET  ?aktion=users           -> alle Konten mit Organisationen
 * POST ?aktion=user_speichern  {id?, username, name, email, role, aktiv, passwort?, orgs?: [{id, rolle}]}
 * POST ?aktion=user_loeschen   {id}
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';
$admin = api_admin();

if ($aktion === 'users') {
    $orgs = [];
    foreach (db_alle('SELECT om.user_id, om.org_id, om.rolle, o.name FROM org_mitglieder om JOIN organisationen o ON o.id = om.org_id ORDER BY o.name') as $o) {
        $orgs[(int) $o['user_id']][] = ['id' => (int) $o['org_id'], 'name' => $o['name'], 'rolle' => $o['rolle']];
    }
    json_antwort(['users' => array_map(static fn ($u) => [
        'id' => (int) $u['id'], 'username' => $u['username'], 'name' => $u['display_name'], 'email' => $u['email'],
        'role' => $u['role'], 'aktiv' => (bool) $u['aktiv'], 'last_login' => $u['last_login'], 'plaene' => (int) $u['plaene'],
        'midata' => $u['midata_id'] !== null, 'herkunft' => $u['herkunft'], 'hat_passwort' => $u['password_hash'] !== '',
        'orgs' => $orgs[(int) $u['id']] ?? [],
    ], db_alle('SELECT u.*, (SELECT COUNT(*) FROM plan_mitglieder pm WHERE pm.user_id = u.id) AS plaene FROM users u ORDER BY u.display_name, u.username')),
        'alle_orgs' => array_map(static fn ($o) => ['id' => (int) $o['id'], 'name' => $o['name']], db_alle('SELECT id, name FROM organisationen ORDER BY name'))]);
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

    if (!$id && $pw === '') { fehler('Für neue Benutzer ist ein Passwort nötig'); }
    $orgs = null;
    if (isset($e['orgs']) && is_array($e['orgs'])) {
        $orgs = [];
        foreach ($e['orgs'] as $o) {
            $oid = (int) ($o['id'] ?? 0);
            if ($oid && db_wert('SELECT 1 FROM organisationen WHERE id = ?', [$oid])) { $orgs[$oid] = ($o['rolle'] ?? '') === 'admin' ? 'admin' : 'mitglied'; }
        }
    }
    $id = db_transaktion(static function () use ($id, $username, $name, $email, $role, $aktiv, $pw, $orgs) {
        if ($id) {
            db_exec('UPDATE users SET username = ?, display_name = ?, email = ?, role = ?, aktiv = ? WHERE id = ?', [$username, $name, $email, $role, $aktiv, $id]);
            if ($pw !== '') { passwort_setzen($id, $pw); }
        } else {
            db_exec('INSERT INTO users (username, password_hash, display_name, email, role, aktiv, created_at) VALUES (?,?,?,?,?,?,?)',
                [$username, password_hash($pw, PASSWORD_DEFAULT), $name, $email, $role, $aktiv, jetzt()]);
            $id = db_id();
        }
        if ($orgs !== null) {
            $betroffen = array_unique(array_merge(array_keys($orgs), array_map('intval', array_column(db_alle('SELECT org_id FROM org_mitglieder WHERE user_id = ?', [$id]), 'org_id'))));
            foreach ($betroffen as $oid) {
                if (!isset($orgs[$oid])) { org_austragen($oid, $id); continue; }
                if (!org_aufnehmen($oid, $id, $orgs[$oid], 'admin')) { db_exec('UPDATE org_mitglieder SET rolle = ? WHERE org_id = ? AND user_id = ?', [$orgs[$oid], $oid, $id]); }
            }
            // Vom Admin angelegtes Konto mit genau einer Organisation: deren Admins duerfen es verwalten
            if (count($orgs) === 1) { db_exec("UPDATE users SET konto_org_id = ? WHERE id = ? AND konto_org_id IS NULL AND herkunft = 'admin'", [array_key_first($orgs), $id]); }
            foreach ($betroffen as $oid) {
                if (!db_wert("SELECT 1 FROM org_mitglieder WHERE org_id = ? AND rolle = 'admin'", [$oid])) {
                    throw new AppFehler('«' . db_wert('SELECT name FROM organisationen WHERE id = ?', [$oid]) . '» hätte danach keinen Admin mehr');
                }
            }
        }
        return $id;
    });
    if ($pw !== '') { sitzung_behalten($id); } // eigenes Passwort geaendert: angemeldet bleiben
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
    $orgOhneAdmin = db_alle("SELECT o.name FROM organisationen o JOIN org_mitglieder om ON om.org_id = o.id AND om.user_id = ? AND om.rolle = 'admin'
                             WHERE NOT EXISTS (SELECT 1 FROM org_mitglieder x WHERE x.org_id = o.id AND x.rolle = 'admin' AND x.user_id <> ?)", [$id, $id]);
    if ($orgOhneAdmin) {
        fehler('Die Person ist einziger Admin von: ' . implode(', ', array_column($orgOhneAdmin, 'name')) . '. Zuerst eine andere Person zum Admin machen.', 409);
    }
    db_exec('DELETE FROM users WHERE id = ?', [$id]);
    verlauf(null, $admin['id'], 'user_geloescht', ['id' => $id]);
    json_antwort(['ok' => true]);
}

fehler('Unbekannte Aktion', 404);
