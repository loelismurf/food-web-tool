<?php
/**
 * Organisationen: Mitglieder, Rollen und Einstellungen.
 *
 * Rollen in der Organisation: admin (verwaltet Mitglieder und Einstellungen, ist in allen Plaenen der
 * Organisation «Verantwortlich») und mitglied (legt Plaene an, plant mit, wenn eingeladen).
 * Systemadmins (users.role = 'admin') gelten in jeder Organisation als admin.
 * Eine Organisation hat immer mindestens einen Admin.
 */

declare(strict_types=1);

const ORG_ROLLEN = ['admin', 'mitglied'];

function org_rolle(int $orgId, array $user): ?string
{
    $r = db_wert('SELECT rolle FROM org_mitglieder WHERE org_id = ? AND user_id = ?', [$orgId, $user['id']]);
    if ($r) { return ist_admin($user) ? 'admin' : (string) $r; }
    return ist_admin($user) ? 'admin' : null;
}

/** Laedt die Organisation und prueft das Recht (mitglied|admin). */
function org_pruefen(int $orgId, array $user, string $recht = 'mitglied'): array
{
    $org = db_eins('SELECT * FROM organisationen WHERE id = ?', [$orgId]);
    if (!$org) { throw new AppFehler('Organisation nicht gefunden', 404); }
    $rolle = org_rolle($orgId, $user);
    if ($rolle === null) { throw new AppFehler('Kein Zugriff auf diese Organisation', 403); }
    if ($recht === 'admin' && $rolle !== 'admin') { throw new AppFehler('Nur Admins der Organisation dürfen das', 403); }
    $org['id'] = (int) $org['id'];
    $org['rolle'] = $rolle;
    return $org;
}

/** Organisationen der Person (Systemadmins: alle) -> [{id, name, rolle, mitglied, anfragen}]; anfragen = offene, nur fuer Admins */
function orgs_fuer_user(array $user): array
{
    $sql = 'SELECT o.id, o.name, o.laden, o.migros_region, om.rolle,
                   (SELECT COUNT(*) FROM org_anfragen a JOIN users x ON x.id = a.user_id AND x.aktiv = 1 WHERE a.org_id = o.id AND a.status = \'offen\') AS offen
            FROM organisationen o LEFT JOIN org_mitglieder om ON om.org_id = o.id AND om.user_id = ?'
        . (ist_admin($user) ? '' : ' WHERE om.user_id IS NOT NULL') . ' ORDER BY o.name, o.id';
    return array_map(static fn ($o) => ['id' => (int) $o['id'], 'name' => $o['name'], 'laden' => $o['laden'],
        'rolle' => ist_admin($user) ? 'admin' : $o['rolle'], 'mitglied' => $o['rolle'] !== null,
        'anfragen' => ist_admin($user) || $o['rolle'] === 'admin' ? (int) $o['offen'] : 0], db_alle($sql, [$user['id']]));
}

/** IDs der Organisationen, in denen die Person Admin ist (ohne Systemadmin-Sonderrecht) */
function org_admin_ids(array $user): array
{
    return array_map('intval', array_column(db_alle("SELECT org_id FROM org_mitglieder WHERE user_id = ? AND rolle = 'admin'", [$user['id']]), 'org_id'));
}

/** Mitglieder; verwaltbar = $user darf Passwort, Status und Name des Kontos aendern */
function org_mitglieder_liste(int $orgId, array $user): array
{
    return array_map(static fn ($m) => [
        'user_id' => (int) $m['id'], 'username' => $m['username'], 'name' => $m['display_name'] ?: $m['username'], 'email' => $m['email'],
        'rolle' => $m['rolle'], 'aktiv' => (bool) $m['aktiv'], 'systemadmin' => $m['role'] === 'admin', 'last_login' => $m['last_login'],
        'plaene' => (int) $m['plaene'], 'andere_orgs' => (int) $m['andere_orgs'],
        'verwaltbar' => konto_verwaltbar($user, (int) $m['id']),
    ], db_alle('SELECT u.id, u.username, u.display_name, u.email, u.role, u.aktiv, u.last_login, om.rolle,
                       (SELECT COUNT(*) FROM plan_mitglieder pm JOIN plaene p ON p.id = pm.plan_id WHERE pm.user_id = u.id AND p.org_id = om.org_id) AS plaene,
                       (SELECT COUNT(*) FROM org_mitglieder x WHERE x.user_id = u.id AND x.org_id <> om.org_id) AS andere_orgs
                FROM org_mitglieder om JOIN users u ON u.id = om.user_id WHERE om.org_id = ?
                ORDER BY FIELD(om.rolle, \'admin\', \'mitglied\'), u.display_name, u.username', [$orgId]));
}

function org_laden(int $orgId, array $user): array
{
    $org = org_pruefen($orgId, $user);
    $admin = $org['rolle'] === 'admin';
    return [
        'org' => ['id' => $org['id'], 'name' => $org['name'], 'kennung' => org_kennung_anzeige($org['kennung']), 'laden' => $org['laden'], 'migros_region' => $org['migros_region'] ?? null, 'created_at' => $org['created_at']],
        'rolle' => $org['rolle'],
        'anfragen' => $admin ? org_anfragen_liste($orgId) : [],
        'midata' => $admin ? ['gruppen' => org_midata_gruppen($orgId), 'vorschlaege' => org_midata_vorschlaege($orgId, $user)] : null,
        'mitglieder' => $admin ? org_mitglieder_liste($orgId, $user) : array_map(static fn ($m) => array_intersect_key($m, array_flip(['user_id', 'name', 'username', 'rolle'])), org_mitglieder_liste($orgId, $user)),
        'plaene' => array_map(static fn ($p) => ['id' => (int) $p['id'], 'name' => $p['name'], 'start_datum' => $p['start_datum'], 'end_datum' => $p['end_datum']],
            db_alle('SELECT id, name, start_datum, end_datum FROM plaene WHERE org_id = ? ORDER BY start_datum DESC', [$orgId])),
    ];
}

// ------------------------------------------------------------------ Einstellungen
function org_speichern(array $org, array $user, array $d): void
{
    $name = text_feld($d['name'] ?? '', 200, true, 'Name');
    $laden = ($d['laden'] ?? '') === '' ? null : (string) $d['laden'];
    if ($laden !== null) { shop_modul($laden); }
    db_exec('UPDATE organisationen SET name = ?, laden = ? WHERE id = ?', [$name, $laden, $org['id']]);
    if (array_key_exists('migros_region', $d)) {
        $region = migros_region_pruefen($d['migros_region']);
        db_exec('UPDATE organisationen SET migros_region = ? WHERE id = ?', [$region, $org['id']]);
        if ($region !== null) { migros_region_vormerken($region); }
    }
    verlauf(null, $user['id'], 'org_gespeichert', ['org' => $org['id'], 'name' => $name]);
}

/**
 * Jede Person darf gruenden (ohne Freischaltung) und wird Admin. Systemadmins koennen mit admin_user_id eine andere
 * Person einsetzen. midata: IDs eigener Leitungsgruppen, die gleich verknuepft werden (ungueltige werden ignoriert).
 */
function org_erstellen(array $user, array $d): int
{
    $name = text_feld($d['name'] ?? '', 200, true, 'Name');
    if (!ist_admin($user)) {
        unset($d['admin_user_id']);
        aktion_bremsen('gruendung|u:' . $user['id'], ORG_GRUENDEN_MAX_PRO_TAG, 86400, 'Du hast heute schon ' . ORG_GRUENDEN_MAX_PRO_TAG . ' Organisationen gegründet. Bitte morgen nochmals versuchen.');
    }
    return db_transaktion(static function () use ($user, $name, $d) {
        db_exec('INSERT INTO organisationen (name, kennung, created_at) VALUES (?,?,?)', [$name, org_kennung_neu(), jetzt()]);
        $id = db_id();
        $adminId = !empty($d['admin_user_id']) ? (int) $d['admin_user_id'] : (int) $user['id'];
        if (!db_wert('SELECT 1 FROM users WHERE id = ?', [$adminId])) { throw new AppFehler('Benutzer nicht gefunden', 404); }
        org_aufnehmen($id, $adminId, 'admin', $adminId === (int) $user['id'] ? 'gruendung' : 'admin');
        verlauf(null, $user['id'], 'org_erstellt', ['org' => $id, 'name' => $name]);
        $wahl = array_map('intval', array_filter((array) ($d['midata'] ?? []), 'is_scalar'));
        foreach (array_intersect(array_column(midata_freie_gruppen((int) $user['id']), 'id'), $wahl) as $gid) {
            org_midata_verknuepfen(['id' => $id], $user, $gid);
        }
        return $id;
    });
}

/** Nur Systemadmins; nur ohne Plaene */
function org_loeschen(array $org, array $user): void
{
    $n = (int) db_wert('SELECT COUNT(*) FROM plaene WHERE org_id = ?', [$org['id']]);
    if ($n) { throw new AppFehler("Die Organisation hat noch {$n} Plan/Pläne. Diese zuerst löschen oder einer anderen Organisation zuordnen.", 409); }
    db_exec('DELETE FROM organisationen WHERE id = ?', [$org['id']]);
    verlauf(null, $user['id'], 'org_geloescht', ['org' => $org['id'], 'name' => $org['name']]);
}

// ------------------------------------------------------------------ Mitglieder
function org_mindestens_ein_admin(int $orgId): void
{
    if (!db_wert("SELECT 1 FROM org_mitglieder WHERE org_id = ? AND rolle = 'admin'", [$orgId])) {
        throw new AppFehler('Eine Organisation braucht mindestens einen Admin');
    }
}

/**
 * Bestehende Person per Benutzername einladen (Systemadmins nehmen direkt auf) oder per user_id die Rolle eines
 * Mitglieds aendern. Aufnehmen per user_id geht nur fuer Systemadmins: Sonst liessen sich ueber die fortlaufenden
 * IDs Namen und E-Mail-Adressen aller Konten auslesen. -> eingeladen = true: wartet auf die Zusage der Person
 */
function org_mitglied_speichern(array $org, array $user, array $d): array
{
    $rolle = (string) ($d['rolle'] ?? 'mitglied');
    if (!in_array($rolle, ORG_ROLLEN, true)) { throw new AppFehler('Ungültige Rolle'); }
    if (!empty($d['user_id'])) {
        $uid = (int) $d['user_id'];
        $bekannt = ist_admin($user) ? db_wert('SELECT 1 FROM users WHERE id = ?', [$uid])
            : db_wert('SELECT 1 FROM org_mitglieder WHERE org_id = ? AND user_id = ?', [$org['id'], $uid]);
        if (!$bekannt) { throw new AppFehler('Benutzer nicht gefunden', 404); }
    } else {
        $name = trim((string) ($d['username'] ?? ''));
        if (!ist_admin($user)) {
            $dabei = org_einladen($org, $user, $name, $rolle);
            return ['mitglieder' => org_mitglieder_liste($org['id'], $user), 'eingeladen' => !$dabei];
        }
        $uid = (int) db_wert('SELECT id FROM users WHERE username = ?', [$name]);
        if (!$uid) { throw new AppFehler("Es gibt kein Konto mit dem Benutzernamen «{$name}». Neue Personen über «Neues Konto» anlegen.", 404); }
    }
    db_transaktion(static function () use ($org, $user, $uid, $rolle) {
        if (!org_aufnehmen($org['id'], $uid, $rolle, 'admin')) { db_exec('UPDATE org_mitglieder SET rolle = ? WHERE org_id = ? AND user_id = ?', [$rolle, $org['id'], $uid]); }
        org_mindestens_ein_admin($org['id']);
        verlauf(null, $user['id'], 'org_mitglied', ['org' => $org['id'], 'user_id' => $uid, 'rolle' => $rolle]);
    });
    return ['mitglieder' => org_mitglieder_liste($org['id'], $user), 'eingeladen' => false];
}

function org_mitglied_entfernen(array $org, array $user, int $uid): array
{
    db_transaktion(static function () use ($org, $user, $uid) {
        org_austragen($org['id'], $uid);
        org_mindestens_ein_admin($org['id']);
        verlauf(null, $user['id'], 'org_mitglied_entfernt', ['org' => $org['id'], 'user_id' => $uid]);
    });
    return org_mitglieder_liste($org['id'], $user);
}

/** Neues lokales Konto direkt in der Organisation anlegen */
function org_konto_anlegen(array $org, array $user, array $d): array
{
    $username = text_feld($d['username'] ?? '', 100, true, 'Benutzername');
    if (!preg_match('/^[A-Za-z0-9._@-]{2,100}$/', $username)) { throw new AppFehler('Benutzername: nur Buchstaben, Ziffern und . _ @ -'); }
    $name = text_feld($d['name'] ?? '', 200, true, 'Name');
    $email = text_feld($d['email'] ?? '', 255, false, 'E-Mail');
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new AppFehler('Ungültige E-Mail-Adresse'); }
    $pw = (string) ($d['passwort'] ?? '');
    if (mb_strlen($pw) < 10) { throw new AppFehler('Das Passwort braucht mindestens 10 Zeichen'); }
    $rolle = in_array($d['rolle'] ?? '', ORG_ROLLEN, true) ? $d['rolle'] : 'mitglied';
    if (db_wert('SELECT 1 FROM users WHERE username = ?', [$username])) {
        throw new AppFehler('Dieser Benutzername ist bereits vergeben. Bestehende Konten über «Mitglied hinzufügen» aufnehmen.', 409);
    }
    db_transaktion(static function () use ($org, $user, $username, $name, $email, $pw, $rolle) {
        db_exec('INSERT INTO users (username, password_hash, display_name, email, role, aktiv, konto_org_id, created_at) VALUES (?,?,?,?,?,1,?,?)',
            [$username, password_hash($pw, PASSWORD_DEFAULT), $name, $email, 'user', $org['id'], jetzt()]);
        $uid = db_id();
        org_aufnehmen($org['id'], $uid, $rolle, 'admin');
        verlauf(null, $user['id'], 'org_konto_angelegt', ['org' => $org['id'], 'user_id' => $uid, 'username' => $username]);
    });
    return org_mitglieder_liste($org['id'], $user);
}

/**
 * Darf $user das Konto $uid verwalten (Passwort, aktiv, Name)? Systemadmins immer. Org-Admins nur fuer Konten,
 * die in einer ihrer Organisationen angelegt wurden (users.konto_org_id) und ausschliesslich in Organisationen
 * sind, in denen sie selbst Admin sind (und keine Systemadmins). Selbst erstellte Konten (Registrierung, MiData)
 * gehoeren der Person: Wer sie aufnimmt, darf ihr Passwort nicht setzen, sonst liessen sie sich uebernehmen.
 */
function konto_verwaltbar(array $user, int $uid): bool
{
    if (ist_admin($user)) { return true; }
    if ($uid === (int) $user['id']) { return false; }
    $konto = db_eins('SELECT role, konto_org_id FROM users WHERE id = ?', [$uid]);
    $eigene = org_admin_ids($user);
    if (!$konto || $konto['role'] === 'admin' || !in_array((int) $konto['konto_org_id'], $eigene, true)) { return false; }
    $orgs = array_map('intval', array_column(db_alle('SELECT org_id FROM org_mitglieder WHERE user_id = ?', [$uid]), 'org_id'));
    return $orgs && !array_diff($orgs, $eigene);
}

function org_konto_bearbeiten(array $org, array $user, int $uid, array $d): array
{
    if (!db_wert('SELECT 1 FROM org_mitglieder WHERE org_id = ? AND user_id = ?', [$org['id'], $uid])) { throw new AppFehler('Die Person ist nicht in dieser Organisation', 404); }
    if (!konto_verwaltbar($user, $uid)) {
        throw new AppFehler('Dieses Konto hat die Person selbst erstellt, oder es gehört auch zu einer anderen Organisation. Passwort und Status ändert die Person selbst oder ein Systemadmin.', 403);
    }
    if (array_key_exists('passwort', $d) && (string) $d['passwort'] !== '') {
        if (mb_strlen((string) $d['passwort']) < 10) { throw new AppFehler('Das Passwort braucht mindestens 10 Zeichen'); }
        passwort_setzen($uid, (string) $d['passwort']);
        sitzung_behalten($uid);
    }
    if (array_key_exists('aktiv', $d)) {
        db_exec('UPDATE users SET aktiv = ? WHERE id = ?', [empty($d['aktiv']) ? 0 : 1, $uid]);
    }
    if (array_key_exists('name', $d)) {
        db_exec('UPDATE users SET display_name = ? WHERE id = ?', [text_feld($d['name'], 200, true, 'Name'), $uid]);
    }
    verlauf(null, $user['id'], 'org_konto_bearbeitet', ['org' => $org['id'], 'user_id' => $uid]);
    return org_mitglieder_liste($org['id'], $user);
}
