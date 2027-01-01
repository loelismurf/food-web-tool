<?php
/**
 * Wie Personen zu einer Organisation kommen (org_mitglieder.quelle):
 *  - gruendung:  selbst gegründet (jedes Konto darf das, ohne Freischaltung) -> Admin der neuen Organisation
 *  - anfrage:    Organisations-ID angegeben (bei der Registrierung oder später), ein Org-Admin hat zugestimmt
 *  - einladung:  ein Org-Admin hat den Benutzernamen eingeladen, die Person hat angenommen
 *  - midata:     automatisch, weil eine ihrer MiData-Gruppen mit der Organisation verknüpft ist
 *  - admin:      von einem Systemadmin aufgenommen oder Konto in der Organisation angelegt
 *
 * Abgelehnte und entfernte Personen stehen mit status 'gesperrt' in org_anfragen: keine neue Anfrage und
 * keine automatische Zuordnung, bis ein Admin sie einlädt oder aufnimmt.
 */

declare(strict_types=1);

require_once __DIR__ . '/mail.php';

const KENNUNG_ZEICHEN = '23456789ABCDEFGHJKMNPQRSTUVWXYZ'; // ohne 0/O, 1/I/L
const ORG_GRUENDEN_MAX_PRO_TAG = 3;
const ANFRAGEN_MAX_PRO_STUNDE = 10;
const EINLADUNGEN_MAX_PRO_STUNDE = 30;

/** Bremse über login_versuche (Zeilen bleiben 24 h): zählt den Versuch und bricht ab, wenn es zu viele sind */
function aktion_bremsen(string $schluessel, int $max, int $sekunden, string $meldung): void
{
    $n = (int) db_wert('SELECT COUNT(*) FROM login_versuche WHERE schluessel = ? AND zeit > ?', [$schluessel, gmdate('Y-m-d H:i:s', time() - $sekunden)]);
    if ($n >= $max) { throw new AppFehler($meldung, 429); }
    db_exec('INSERT INTO login_versuche (schluessel, zeit) VALUES (?,?)', [$schluessel, jetzt()]);
}

// ------------------------------------------------------------------ Organisations-ID
/** Neue, freie Organisations-ID (8 Zeichen, zufällig; angezeigt als ABCD-EFGH) */
function org_kennung_neu(): string
{
    do {
        $k = '';
        for ($i = 0; $i < 8; $i++) { $k .= KENNUNG_ZEICHEN[random_int(0, strlen(KENNUNG_ZEICHEN) - 1)]; }
    } while (db_wert('SELECT 1 FROM organisationen WHERE kennung = ?', [$k]));
    return $k;
}

function org_kennung_anzeige(?string $k): ?string
{
    return $k === null ? null : substr($k, 0, 4) . '-' . substr($k, 4);
}

/** Organisation zu einer eingetippten Organisations-ID (Gross/Klein, Leerzeichen und Striche egal) */
function org_per_kennung($wert): array
{
    $k = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', is_scalar($wert) ? (string) $wert : ''));
    $org = strlen($k) === 8 ? db_eins('SELECT id, name FROM organisationen WHERE kennung = ?', [$k]) : null;
    if (!$org) { throw new AppFehler('Es gibt keine Organisation mit dieser ID. Bitte nochmals prüfen (8 Zeichen, z.B. ABCD-2345).', 404); }
    return ['id' => (int) $org['id'], 'name' => $org['name']];
}

// ------------------------------------------------------------------ Aufnehmen und austragen
/** Nimmt die Person auf und erledigt Anfrage, Einladung oder Sperre. -> false, wenn sie schon Mitglied war */
function org_aufnehmen(int $orgId, int $userId, string $rolle, string $quelle): bool
{
    return db_transaktion(static function () use ($orgId, $userId, $rolle, $quelle) {
        $neu = db_exec('INSERT IGNORE INTO org_mitglieder (org_id, user_id, rolle, quelle, created_at) VALUES (?,?,?,?,?)', [$orgId, $userId, $rolle, $quelle, jetzt()]) > 0;
        db_exec('DELETE FROM org_anfragen WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
        return $neu;
    });
}

/** Entfernt die Person und merkt sich das (sonst käme sie beim nächsten MiData-Login automatisch zurück) */
function org_austragen(int $orgId, int $userId): void
{
    if (db_exec('DELETE FROM org_mitglieder WHERE org_id = ? AND user_id = ?', [$orgId, $userId])) { org_sperren($orgId, $userId); }
}

function org_sperren(int $orgId, int $userId): void
{
    db_exec("INSERT INTO org_anfragen (org_id, user_id, status, created_at) VALUES (?,?,'gesperrt',?) ON DUPLICATE KEY UPDATE status = 'gesperrt', rolle = 'mitglied'", [$orgId, $userId, jetzt()]);
}

// ------------------------------------------------------------------ Anfragen (Person -> Organisation)
/** -> ['org' => Name, 'aufgenommen' => bool] (sofort aufgenommen, wenn schon eine Einladung wartet) */
function org_anfragen(array $user, $kennung): array
{
    aktion_bremsen('anfrage|u:' . $user['id'], ANFRAGEN_MAX_PRO_STUNDE, 3600, 'Zu viele Anfragen. Bitte später nochmals versuchen.');
    $org = org_per_kennung($kennung);
    if (db_wert('SELECT 1 FROM org_mitglieder WHERE org_id = ? AND user_id = ?', [$org['id'], $user['id']])) {
        throw new AppFehler("Du gehörst schon zu «{$org['name']}»", 409);
    }
    $alt = db_eins('SELECT status, rolle FROM org_anfragen WHERE org_id = ? AND user_id = ?', [$org['id'], $user['id']]);
    if (($alt['status'] ?? '') === 'offen') { throw new AppFehler("Deine Anfrage an «{$org['name']}» ist schon offen", 409); }
    if (($alt['status'] ?? '') === 'gesperrt') {
        throw new AppFehler("«{$org['name']}» hat dich abgelehnt oder entfernt. Ein Admin der Organisation kann dich mit deinem Benutzernamen wieder einladen.", 403);
    }
    if ($alt) {
        einladung_beantworten($user, $org['id'], true);
        return ['org' => $org['name'], 'aufgenommen' => true];
    }
    org_anfrage_speichern($org['id'], (int) $user['id']);
    org_anfrage_melden($org['id'], (int) $user['id']);
    return ['org' => $org['name'], 'aufgenommen' => false];
}

function org_anfrage_speichern(int $orgId, int $userId): void
{
    db_exec("INSERT IGNORE INTO org_anfragen (org_id, user_id, status, created_at) VALUES (?,?,'offen',?)", [$orgId, $userId, jetzt()]);
    verlauf(null, $userId, 'org_anfrage', ['org' => $orgId]);
}

function org_anfrage_zurueckziehen(array $user, int $orgId): void
{
    db_exec("DELETE FROM org_anfragen WHERE org_id = ? AND user_id = ? AND status = 'offen'", [$orgId, $user['id']]);
}

/** Org-Admin nimmt an oder lehnt ab; lehnt er eine eigene Einladung «ab», ist sie zurückgezogen */
function org_anfrage_entscheiden(array $org, array $user, int $userId, bool $annehmen): void
{
    db_transaktion(static function () use ($org, $user, $userId, $annehmen) {
        $status = db_wert('SELECT status FROM org_anfragen WHERE org_id = ? AND user_id = ? FOR UPDATE', [$org['id'], $userId]);
        if ($status === 'eingeladen' && !$annehmen) {
            db_exec('DELETE FROM org_anfragen WHERE org_id = ? AND user_id = ?', [$org['id'], $userId]);
        } elseif ($status === 'offen') {
            if ($annehmen) { org_aufnehmen($org['id'], $userId, 'mitglied', 'anfrage'); } else { org_sperren($org['id'], $userId); }
        } else {
            throw new AppFehler('Diese Anfrage gibt es nicht mehr', 404);
        }
        verlauf(null, $user['id'], $annehmen ? 'org_anfrage_angenommen' : 'org_anfrage_abgelehnt', ['org' => $org['id'], 'user_id' => $userId]);
    });
}

/** E-Mail an die Admins der Organisation. Fehler landen im Error-Log, die Anfrage bleibt gültig. */
function org_anfrage_melden(int $orgId, int $userId): void
{
    try {
        $an = array_column(db_alle("SELECT DISTINCT u.email FROM org_mitglieder om JOIN users u ON u.id = om.user_id
                                    WHERE om.org_id = ? AND om.rolle = 'admin' AND u.aktiv = 1 AND u.email IS NOT NULL", [$orgId]), 'email');
        $an = array_values(array_filter($an, static fn ($a) => (bool) filter_var($a, FILTER_VALIDATE_EMAIL)));
        if (!$an) { return; }
        $org = mail_einzeilig((string) db_wert('SELECT name FROM organisationen WHERE id = ?', [$orgId]));
        $u = db_eins('SELECT username, display_name FROM users WHERE id = ?', [$userId]);
        $zeilen = [
            "Jemand möchte zu «{$org}»:",
            '',
            'Name: ' . mail_einzeilig($u['display_name']),
            'Benutzername: ' . $u['username'],
            '',
            'Annehmen oder ablehnen kannst du die Anfrage unter «Organisation».',
        ];
        // Link nur mit APP_URL: aus der Anfrage abgeleitet könnte ihn der Host-Header fälschen
        if (env('APP_URL') !== null) { array_push($zeilen, '', app_url('index.html#/org/' . $orgId)); }
        mail_senden($an, "Anfrage für {$org}: {$u['username']}", implode("\r\n", $zeilen) . "\r\n");
    } catch (Throwable $e) {
        error_log('[riko-menu] Meldung zur Anfrage: ' . $e);
    }
}

// ------------------------------------------------------------------ Einladungen (Organisation -> Person)
/**
 * Lädt ein bestehendes Konto ein. Aufgenommen ist es erst, wenn die Person annimmt: Org-Admin wird jede Person,
 * die eine Organisation gründet, und Mitglieder zeigen Name und E-Mail. -> true, wenn die Person schon selbst
 * angefragt hat und damit sofort dabei ist.
 */
function org_einladen(array $org, array $user, string $username, string $rolle): bool
{
    aktion_bremsen('einladung|u:' . $user['id'], EINLADUNGEN_MAX_PRO_STUNDE, 3600, 'Zu viele Einladungen. Bitte später nochmals versuchen.');
    $uid = (int) db_wert('SELECT id FROM users WHERE username = ?', [$username]);
    if (!$uid) { throw new AppFehler("Es gibt kein Konto mit dem Benutzernamen «{$username}». Neue Personen über «Neues Konto» anlegen oder ihnen die Organisations-ID geben.", 404); }
    if (db_wert('SELECT 1 FROM org_mitglieder WHERE org_id = ? AND user_id = ?', [$org['id'], $uid])) { throw new AppFehler("«{$username}» ist schon Mitglied", 409); }
    return db_transaktion(static function () use ($org, $user, $uid, $rolle) {
        $status = db_wert('SELECT status FROM org_anfragen WHERE org_id = ? AND user_id = ? FOR UPDATE', [$org['id'], $uid]);
        if ($status === 'offen') {
            org_aufnehmen($org['id'], $uid, $rolle, 'anfrage');
        } else {
            db_exec("INSERT INTO org_anfragen (org_id, user_id, status, rolle, created_at) VALUES (?,?,'eingeladen',?,?)
                     ON DUPLICATE KEY UPDATE status = 'eingeladen', rolle = VALUES(rolle), created_at = VALUES(created_at)", [$org['id'], $uid, $rolle, jetzt()]);
        }
        verlauf(null, $user['id'], $status === 'offen' ? 'org_anfrage_angenommen' : 'org_einladung', ['org' => $org['id'], 'user_id' => $uid, 'rolle' => $rolle]);
        return $status === 'offen';
    });
}

function einladung_beantworten(array $user, int $orgId, bool $annehmen): void
{
    db_transaktion(static function () use ($user, $orgId, $annehmen) {
        $rolle = db_wert("SELECT rolle FROM org_anfragen WHERE org_id = ? AND user_id = ? AND status = 'eingeladen' FOR UPDATE", [$orgId, $user['id']]);
        if (!$rolle) { throw new AppFehler('Diese Einladung gibt es nicht mehr', 404); }
        if ($annehmen) { org_aufnehmen($orgId, (int) $user['id'], (string) $rolle, 'einladung'); }
        else { db_exec('DELETE FROM org_anfragen WHERE org_id = ? AND user_id = ?', [$orgId, $user['id']]); }
        verlauf(null, (int) $user['id'], $annehmen ? 'org_einladung_angenommen' : 'org_einladung_abgelehnt', ['org' => $orgId]);
    });
}

// ------------------------------------------------------------------ Ansichten
/** Für «Organisation beitreten oder gründen» und die Warteseite */
function beitritt_laden(array $user): array
{
    $zeilen = db_alle("SELECT a.org_id, a.status, a.rolle, o.name FROM org_anfragen a JOIN organisationen o ON o.id = a.org_id
                       WHERE a.user_id = ? AND a.status IN ('offen', 'eingeladen') ORDER BY o.name", [$user['id']]);
    $mit = static fn (string $status) => array_values(array_map(
        static fn ($z) => ['org_id' => (int) $z['org_id'], 'name' => $z['name'], 'rolle' => $z['rolle']],
        array_filter($zeilen, static fn ($z) => $z['status'] === $status)
    ));
    return ['anfragen' => $mit('offen'), 'einladungen' => $mit('eingeladen'), 'midata_gruppen' => midata_freie_gruppen((int) $user['id'])];
}

/** Offene Anfragen und Einladungen einer Organisation. Von Eingeladenen nur der Benutzername, sie haben noch nicht zugestimmt. */
function org_anfragen_liste(int $orgId): array
{
    return array_map(static function ($a) {
        $r = ['user_id' => (int) $a['user_id'], 'username' => $a['username'], 'status' => $a['status'], 'created_at' => $a['created_at']];
        if ($a['status'] === 'offen') {
            $r += ['name' => $a['display_name'] ?: $a['username'], 'email' => $a['email'],
                'gruppen' => array_column(db_alle('SELECT name FROM user_midata_gruppen WHERE user_id = ? ORDER BY name', [$a['user_id']]), 'name')];
        }
        return $r;
    }, db_alle("SELECT a.user_id, a.status, a.created_at, u.username, u.display_name, u.email FROM org_anfragen a JOIN users u ON u.id = a.user_id
                WHERE a.org_id = ? AND a.status IN ('offen', 'eingeladen') AND u.aktiv = 1 ORDER BY a.status DESC, a.created_at", [$orgId]));
}

// ------------------------------------------------------------------ MiData-Gruppen
/**
 * Gruppen aus dem MiData-Profil (Scope with_roles) -> [gruppe_id => ['name', 'leitung']], null ohne Rollen im Profil.
 * Passive Rollen und Selbstregistrierte zählen nicht: In MiData kann sich je nach Abteilung jede Person selbst registrieren.
 */
function midata_gruppen_aus_profil(array $profil): ?array
{
    if (!isset($profil['roles']) || !is_array($profil['roles'])) { return null; }
    $gruppen = [];
    foreach ($profil['roles'] as $r) {
        if (!is_array($r) || !ctype_digit((string) ($r['group_id'] ?? '')) || (int) $r['group_id'] < 1) { continue; }
        $klasse = $r['role_class'] ?? $r['role'] ?? '';
        $klasse = is_string($klasse) ? $klasse : '';
        if (preg_match('/::(Passivmitglied|Ehrenmitglied|Selbstregistriert)$|^Group::Ehemalige/', $klasse)) { continue; }
        $id = (int) $r['group_id'];
        $rechte = array_filter(is_array($r['permissions'] ?? null) ? $r['permissions'] : [], 'is_string');
        $leitung = (bool) preg_grep('/^(admin|layer_.+|group(_and_below)?_full)$/', $rechte);
        $gruppen[$id] = [
            'name' => mb_substr(mail_einzeilig(is_string($r['group_name'] ?? null) ? $r['group_name'] : ''), 0, 200),
            'leitung' => $leitung || ($gruppen[$id]['leitung'] ?? false),
        ];
    }
    return $gruppen;
}

/** Nach jedem MiData-Login: Gruppen speichern und die Person ihren Organisationen zuordnen. -> Namen der neuen Organisationen */
function midata_gruppen_abgleichen(int $userId, array $profil): array
{
    $gruppen = midata_gruppen_aus_profil($profil);
    if ($gruppen === null) { return []; }
    return db_transaktion(static function () use ($userId, $gruppen) {
        db_exec('DELETE FROM user_midata_gruppen WHERE user_id = ?', [$userId]);
        foreach ($gruppen as $id => $g) {
            db_exec('INSERT INTO user_midata_gruppen (user_id, gruppe_id, name, leitung) VALUES (?,?,?,?)', [$userId, $id, $g['name'], $g['leitung'] ? 1 : 0]);
            if ($g['name'] !== '') { db_exec('UPDATE org_midata_gruppen SET name = ? WHERE gruppe_id = ?', [$g['name'], $id]); }
        }
        return array_values(array_unique(array_column(midata_zuordnen('g.user_id', $userId), 'name')));
    });
}

/** Nimmt alle passenden Personen auf, die noch nicht Mitglied und nicht gesperrt sind. $spalte: g.user_id oder og.gruppe_id */
function midata_zuordnen(string $spalte, int $wert): array
{
    $treffer = db_alle("SELECT DISTINCT og.org_id, g.user_id, o.name
                        FROM user_midata_gruppen g JOIN org_midata_gruppen og ON og.gruppe_id = g.gruppe_id
                        JOIN organisationen o ON o.id = og.org_id JOIN users u ON u.id = g.user_id AND u.aktiv = 1
                        WHERE {$spalte} = ?
                          AND NOT EXISTS (SELECT 1 FROM org_mitglieder om WHERE om.org_id = og.org_id AND om.user_id = g.user_id)
                          AND NOT EXISTS (SELECT 1 FROM org_anfragen a WHERE a.org_id = og.org_id AND a.user_id = g.user_id AND a.status = 'gesperrt')", [$wert]);
    foreach ($treffer as $t) {
        org_aufnehmen((int) $t['org_id'], (int) $t['user_id'], 'mitglied', 'midata');
        verlauf(null, (int) $t['user_id'], 'org_midata_zugeordnet', ['org' => (int) $t['org_id']]);
    }
    return $treffer;
}

/** Gruppen, in denen die Person leitet und die noch keine Organisation haben -> [{id, name}] */
function midata_freie_gruppen(int $userId): array
{
    return array_map(static fn ($g) => ['id' => (int) $g['gruppe_id'], 'name' => $g['name']],
        db_alle('SELECT gruppe_id, name FROM user_midata_gruppen g WHERE user_id = ? AND leitung = 1
                 AND NOT EXISTS (SELECT 1 FROM org_midata_gruppen og WHERE og.gruppe_id = g.gruppe_id) ORDER BY name', [$userId]));
}

/**
 * Gruppen, die $user mit der Organisation verknüpfen darf: eigene Leitungsgruppen und die von Mitgliedern, die
 * selbst beigetreten sind. Ohne diesen Beleg könnte jemand eine fremde Abteilung an seine Organisation binden
 * und deren Leute samt E-Mail-Adressen automatisch zu sich holen.
 */
function org_midata_vorschlaege(int $orgId, array $user): array
{
    return array_map(static fn ($g) => ['id' => (int) $g['gruppe_id'], 'name' => $g['name']],
        db_alle("SELECT g.gruppe_id, MAX(g.name) AS name FROM user_midata_gruppen g
                 WHERE g.leitung = 1
                   AND (g.user_id = ? OR EXISTS (SELECT 1 FROM org_mitglieder om WHERE om.org_id = ? AND om.user_id = g.user_id AND om.quelle <> 'admin'))
                   AND NOT EXISTS (SELECT 1 FROM org_midata_gruppen og WHERE og.gruppe_id = g.gruppe_id)
                 GROUP BY g.gruppe_id ORDER BY name", [$user['id'], $orgId]));
}

function org_midata_gruppen(int $orgId): array
{
    return array_map(static fn ($g) => ['id' => (int) $g['gruppe_id'], 'name' => $g['name']],
        db_alle('SELECT gruppe_id, name FROM org_midata_gruppen WHERE org_id = ? ORDER BY name, gruppe_id', [$orgId]));
}

/** Verknüpft eine Gruppe und nimmt bekannte Personen daraus gleich auf. Systemadmins dürfen jede Gruppen-ID. -> Anzahl Aufgenommene */
function org_midata_verknuepfen(array $org, array $user, $gruppeId): int
{
    $gid = int_feld($gruppeId, 1, 4294967295, false, 'MiData-Gruppen-ID');
    $andere = db_eins('SELECT o.id, o.name FROM org_midata_gruppen og JOIN organisationen o ON o.id = og.org_id WHERE og.gruppe_id = ?', [$gid]);
    if ($andere) {
        throw new AppFehler((int) $andere['id'] === $org['id'] ? 'Diese Gruppe ist schon verknüpft'
            : 'Diese Gruppe ist mit einer anderen Organisation verknüpft' . (ist_admin($user) ? " («{$andere['name']}»). Dort zuerst lösen." : '. Ein Systemadmin kann das ändern.'), 409);
    }
    if (!ist_admin($user) && !in_array($gid, array_column(org_midata_vorschlaege($org['id'], $user), 'id'), true)) {
        throw new AppFehler('Verknüpfen kannst du nur Gruppen, in denen du oder ein selbst beigetretenes Mitglied laut MiData leitet', 403);
    }
    return db_transaktion(static function () use ($org, $user, $gid) {
        $name = (string) db_wert("SELECT MAX(name) FROM user_midata_gruppen WHERE gruppe_id = ?", [$gid]);
        db_exec('INSERT INTO org_midata_gruppen (gruppe_id, org_id, name, created_at) VALUES (?,?,?,?)', [$gid, $org['id'], $name, jetzt()]);
        verlauf(null, $user['id'], 'org_midata_verknuepft', ['org' => $org['id'], 'gruppe' => $gid]);
        return count(midata_zuordnen('og.gruppe_id', $gid));
    });
}

/** Löst die Verknüpfung; wer schon aufgenommen ist, bleibt Mitglied */
function org_midata_loesen(array $org, array $user, int $gruppeId): void
{
    db_exec('DELETE FROM org_midata_gruppen WHERE org_id = ? AND gruppe_id = ?', [$org['id'], $gruppeId]);
    verlauf(null, $user['id'], 'org_midata_geloest', ['org' => $org['id'], 'gruppe' => $gruppeId]);
}
