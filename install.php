<?php
/**
 * Installation / Migration (mehrfach gefahrlos ausfuehrbar):
 *  - erzeugt APP_KEY in der .env, falls leer
 *  - spielt schema.sql ein
 *  - legt den ersten Admin aus ADMIN_USERNAME / ADMIN_PASSWORD an (falls noch nicht vorhanden)
 *
 * Schutz: HTTP Basic Auth mit DB_USER / DB_PASS aus der .env.
 * CLI:    php install.php
 */

declare(strict_types=1);

define('KEIN_JSON_FEHLERHANDLER', true);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/konto_service.php';

$cli = PHP_SAPI === 'cli';
$meldungen = [];
$ok = true;

if (!$cli) {
    header('Content-Type: text/html; charset=utf-8');
    if (!is_file(APP_ROOT . '/.env')) {
        echo '<p>Bitte zuerst <code>.env.example</code> nach <code>.env</code> kopieren und ausfüllen.</p>';
        exit;
    }
    // Authorization-Header bei FastCGI (siehe .htaccess)
    if (empty($_SERVER['PHP_AUTH_USER']) && !empty($_SERVER['HTTP_AUTHORIZATION']) && str_starts_with($_SERVER['HTTP_AUTHORIZATION'], 'Basic ')) {
        [$_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']] = array_pad(explode(':', (string) base64_decode(substr($_SERVER['HTTP_AUTHORIZATION'], 6)), 2), 2, '');
    }
    $user = $_SERVER['PHP_AUTH_USER'] ?? '';
    $pass = $_SERVER['PHP_AUTH_PW'] ?? '';
    if ($user === '' || !hash_equals((string) env('DB_USER', ''), $user) || !hash_equals((string) env('DB_PASS', ''), $pass)) {
        header('WWW-Authenticate: Basic realm="Riko Menüplan Installation (DB-Benutzer/Passwort)"');
        http_response_code(401);
        echo 'Anmeldung mit DB-Benutzer und DB-Passwort aus der .env erforderlich.';
        exit;
    }
}

// ------------------------------------------------------------------ PHP-Version und Erweiterungen
$fehlend = array_values(array_filter(['pdo_mysql', 'mbstring', 'openssl', 'curl', 'dom'], static fn ($x) => !extension_loaded($x)));
if (PHP_VERSION_ID < 80100 || $fehlend) {
    $ok = false;
    $meldungen[] = ['fehler', 'PHP ' . PHP_VERSION . (PHP_VERSION_ID < 80100 ? ' ist zu alt (mindestens 8.1)' : '')
        . ($fehlend ? ': Es fehlen die Erweiterungen ' . implode(', ', $fehlend) . '. Bitte beim Hoster einschalten.' : '')];
} else {
    $meldungen[] = ['ok', 'PHP ' . PHP_VERSION . ' mit allen nötigen Erweiterungen'];
}

// ------------------------------------------------------------------ APP_KEY
if (env('APP_KEY') === null) {
    $pfad = APP_ROOT . '/.env';
    $key = base64_encode(random_bytes(32));
    $inhalt = is_file($pfad) ? (string) file_get_contents($pfad) : '';
    if (is_writable($pfad)) {
        $inhalt = preg_match('/^APP_KEY=.*$/m', $inhalt) ? preg_replace('/^APP_KEY=.*$/m', 'APP_KEY=' . $key, $inhalt) : rtrim($inhalt) . "\nAPP_KEY=$key\n";
        file_put_contents($pfad, $inhalt, LOCK_EX);
        $_ENV['APP_KEY'] = $key;
        $meldungen[] = ['ok', 'APP_KEY erzeugt und in .env gespeichert'];
    } else {
        $ok = false;
        $meldungen[] = ['fehler', ".env nicht beschreibbar – bitte manuell eintragen: APP_KEY=$key"];
    }
} else {
    $meldungen[] = ['ok', 'APP_KEY vorhanden'];
}

// ------------------------------------------------------------------ Schema
try {
    $sql = (string) file_get_contents(APP_ROOT . '/schema.sql');
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        db()->exec($stmt);
    }
    $meldungen[] = ['ok', 'Datenbankschema aktuell (' . count(db_alle('SHOW TABLES')) . ' Tabellen)'];
} catch (Throwable $e) {
    $ok = false;
    $meldungen[] = ['fehler', 'Datenbank: ' . $e->getMessage()];
}

// ------------------------------------------------------------------ Migrationen (mehrfach gefahrlos)
function spalte_fehlt(string $tabelle, string $spalte): bool
{
    return !db_wert('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$tabelle, $spalte]);
}

if ($ok) {
    try {
        // Dez 2026: eigene Zeit pro Eintrag (Zeit der Zeile ist nur noch Vorschlag)
        if (spalte_fehlt('mahlzeiten', 'zeit')) {
            db()->exec('ALTER TABLE mahlzeiten ADD COLUMN zeit VARCHAR(5) NULL AFTER sort');
            $meldungen[] = ['ok', 'Migration: Spalte mahlzeiten.zeit angelegt'];
        }
        // Dez 2026: Zeit gehoert zur Zelle (Tag x Zeile) statt zum Eintrag
        $n = db_exec('INSERT IGNORE INTO zellen_zeiten (plan_id, tag, typ_id, zeit)
                      SELECT m.plan_id, m.tag, m.typ_id, MIN(m.zeit) FROM mahlzeiten m JOIN mahlzeit_typen t ON t.id = m.typ_id
                      WHERE m.zeit IS NOT NULL AND (t.zeit IS NULL OR m.zeit <> t.zeit) GROUP BY m.plan_id, m.tag, m.typ_id');
        db_exec('UPDATE mahlzeiten SET zeit = NULL WHERE zeit IS NOT NULL');
        if ($n) { $meldungen[] = ['ok', "Migration: {$n} Zeit(en) in Zellen übernommen"]; }
        // Dez 2026: Personengruppen. Plaene ohne Gruppe erhalten «Teilnehmende» (Faktor 1),
        // bisherige Personenzahlen pro Tag (tage.personen) werden zu Tagesanzahlen dieser Gruppe.
        $ohne = db_alle('SELECT id, personen FROM plaene p WHERE NOT EXISTS (SELECT 1 FROM personengruppen g WHERE g.plan_id = p.id)');
        foreach ($ohne as $p) {
            db_exec('INSERT INTO personengruppen (plan_id, name, faktor, anzahl, sort) VALUES (?,?,?,?,0)', [$p['id'], 'Teilnehmende', 1, $p['personen']]);
            $gid = db_id();
            db_exec('INSERT INTO tag_gruppen (plan_id, tag, gruppe_id, anzahl) SELECT plan_id, tag, ?, personen FROM tage WHERE plan_id = ? AND personen IS NOT NULL', [$gid, $p['id']]);
            db_exec('UPDATE tage SET personen = NULL WHERE plan_id = ?', [$p['id']]);
        }
        if ($ohne) { $meldungen[] = ['ok', 'Migration: ' . count($ohne) . ' Plan/Pläne auf Personengruppen umgestellt']; }
        // Dez 2026: Preise. Standard-Laden pro Plan (null = guenstigster) und Gewicht pro Stueck fuer Umrechnungen
        if (spalte_fehlt('plaene', 'laden')) {
            db()->exec('ALTER TABLE plaene ADD COLUMN laden VARCHAR(20) NULL AFTER personen');
            $meldungen[] = ['ok', 'Migration: Spalte plaene.laden angelegt'];
        }
        if (spalte_fehlt('artikel', 'g_pro_stk')) {
            db()->exec('ALTER TABLE artikel ADD COLUMN g_pro_stk DECIMAL(10,3) NULL AFTER abteilung');
            $meldungen[] = ['ok', 'Migration: Spalte artikel.g_pro_stk angelegt'];
        }
        // Dez 2026: Listen stammen von Hand, aus dem Full Sync oder dem Browser
        if (spalte_fehlt('shop_listen', 'quelle')) {
            db()->exec("ALTER TABLE shop_listen ADD COLUMN quelle VARCHAR(10) NOT NULL DEFAULT 'manuell' AFTER name");
            $meldungen[] = ['ok', 'Migration: Spalte shop_listen.quelle angelegt'];
        }
        // Dez 2026: Reihenfolge der Sync-Warteschlange (Lebensmittel zuerst)
        if (spalte_fehlt('shop_sync_urls', 'prio')) {
            db()->exec('ALTER TABLE shop_sync_urls ADD COLUMN prio TINYINT UNSIGNED NOT NULL DEFAULT 5 AFTER art');
        }
        // Dez 2026: Organisationen. Plaene gehoeren einer Organisation.
        if (spalte_fehlt('plaene', 'org_id')) {
            db()->exec('ALTER TABLE plaene ADD COLUMN org_id INT UNSIGNED NULL AFTER id, ADD INDEX idx_plan_org (org_id),
                        ADD CONSTRAINT fk_plan_org FOREIGN KEY (org_id) REFERENCES organisationen(id)');
            $meldungen[] = ['ok', 'Migration: Spalte plaene.org_id angelegt'];
        }
        // Bestehende Installation: eine erste Organisation mit allen Benutzern und Plaenen.
        // Systemadmins werden dort Org-Admins.
        if (!db_wert('SELECT 1 FROM organisationen LIMIT 1') && db_wert('SELECT 1 FROM users LIMIT 1')) {
            db_exec('INSERT INTO organisationen (name, created_at) VALUES (?,?)', [env('ORG_NAME', 'Pfadi Riko'), jetzt()]);
            $oid = db_id();
            db_exec("INSERT IGNORE INTO org_mitglieder (org_id, user_id, rolle, created_at)
                     SELECT ?, id, IF(role = 'admin', 'admin', 'mitglied'), ? FROM users", [$oid, jetzt()]);
            $meldungen[] = ['ok', 'Migration: Organisation «' . env('ORG_NAME', 'Pfadi Riko') . '» mit allen Benutzern angelegt'];
        }
        $ohneOrg = (int) db_wert('SELECT COUNT(*) FROM plaene WHERE org_id IS NULL');
        if ($ohneOrg && ($oid = db_wert('SELECT MIN(id) FROM organisationen'))) {
            db_exec('UPDATE plaene SET org_id = ? WHERE org_id IS NULL', [$oid]);
            $meldungen[] = ['ok', "Migration: {$ohneOrg} Plan/Pläne der ersten Organisation zugeordnet"];
        }
        // Dez 2026: Migros-Region (Genossenschaft) pro Verein und Plan (Preise der Regionen: shop_preise_region)
        if (spalte_fehlt('organisationen', 'migros_region')) {
            db()->exec('ALTER TABLE organisationen ADD COLUMN migros_region VARCHAR(10) NULL AFTER laden');
            $meldungen[] = ['ok', 'Migration: Spalte organisationen.migros_region angelegt'];
        }
        if (spalte_fehlt('plaene', 'migros_region')) {
            db()->exec('ALTER TABLE plaene ADD COLUMN migros_region VARCHAR(10) NULL AFTER laden');
            $meldungen[] = ['ok', 'Migration: Spalte plaene.migros_region angelegt'];
        }
        // Dez 2026: Laeden, in denen ein Plan einkauft (Komma-Liste, NULL = alle; von Hand erfasste Preise gelten immer)
        if (spalte_fehlt('plaene', 'laeden')) {
            db()->exec('ALTER TABLE plaene ADD COLUMN laeden VARCHAR(200) NULL AFTER laden');
            $meldungen[] = ['ok', 'Migration: Spalte plaene.laeden angelegt'];
        }
        // Dez 2026: Zutaten eines Rezepts pro Eintrag anpassen (Zeilen in mahlzeit_rezept_zutaten)
        if (spalte_fehlt('mahlzeit_rezepte', 'angepasst')) {
            db()->exec('ALTER TABLE mahlzeit_rezepte ADD COLUMN angepasst TINYINT(1) NOT NULL DEFAULT 0 AFTER personen');
            $meldungen[] = ['ok', 'Migration: Spalte mahlzeit_rezepte.angepasst angelegt'];
        }
        // Dez 2026: Anmeldung über MiData (hitobito OAuth). password_hash '' = Konto ohne Passwort (nur MiData).
        if (spalte_fehlt('users', 'midata_id')) {
            db()->exec('ALTER TABLE users ADD COLUMN midata_id INT UNSIGNED NULL AFTER email, ADD UNIQUE INDEX uq_users_midata (midata_id)');
            $meldungen[] = ['ok', 'Migration: Spalte users.midata_id angelegt'];
        }
        if (spalte_fehlt('users', 'herkunft')) {
            db()->exec("ALTER TABLE users ADD COLUMN herkunft VARCHAR(12) NOT NULL DEFAULT 'admin' AFTER midata_id");
            $meldungen[] = ['ok', 'Migration: Spalte users.herkunft angelegt'];
        }
        // Dez 2026: Zaehler, der bei jedem Passwortwechsel steigt und damit alle anderen Sitzungen beendet
        if (spalte_fehlt('users', 'sitzung_version')) {
            db()->exec('ALTER TABLE users ADD COLUMN sitzung_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER password_hash');
            $meldungen[] = ['ok', 'Migration: Spalte users.sitzung_version angelegt'];
        }
        // Dez 2026: Organisation, in der das Konto angelegt wurde. Nur deren Admins duerfen sein Passwort setzen.
        // Bestehende, von Admins angelegte Konten mit genau einer Organisation behalten diese Verwaltung.
        if (spalte_fehlt('users', 'konto_org_id')) {
            db()->exec('ALTER TABLE users ADD COLUMN konto_org_id INT UNSIGNED NULL AFTER herkunft,
                        ADD CONSTRAINT fk_users_konto_org FOREIGN KEY (konto_org_id) REFERENCES organisationen(id) ON DELETE SET NULL');
            db_exec("UPDATE users u SET konto_org_id = (SELECT MIN(om.org_id) FROM org_mitglieder om WHERE om.user_id = u.id)
                     WHERE u.herkunft = 'admin' AND (SELECT COUNT(*) FROM org_mitglieder om WHERE om.user_id = u.id) = 1");
            $meldungen[] = ['ok', 'Migration: Spalte users.konto_org_id angelegt'];
        }
        // Jan 2027: Organisations-ID zum Weitergeben (Werte siehe unten) und wie ein Mitglied dazukam
        if (spalte_fehlt('organisationen', 'kennung')) {
            db()->exec('ALTER TABLE organisationen ADD COLUMN kennung CHAR(8) NULL AFTER name, ADD UNIQUE INDEX uq_org_kennung (kennung)');
            $meldungen[] = ['ok', 'Migration: Spalte organisationen.kennung angelegt'];
        }
        if (spalte_fehlt('org_mitglieder', 'quelle')) {
            db()->exec("ALTER TABLE org_mitglieder ADD COLUMN quelle VARCHAR(12) NOT NULL DEFAULT 'admin' AFTER rolle");
            $meldungen[] = ['ok', 'Migration: Spalte org_mitglieder.quelle angelegt'];
        }
    } catch (Throwable $e) {
        $ok = false;
        $meldungen[] = ['fehler', 'Migration: ' . $e->getMessage()];
    }
}

// ------------------------------------------------------------------ Admin
if ($ok) {
    $name = env('ADMIN_USERNAME', 'admin');
    $pw = env('ADMIN_PASSWORD');
    if (db_eins('SELECT id FROM users WHERE username = ?', [$name])) {
        $meldungen[] = ['ok', "Admin «{$name}» existiert"];
    } elseif ($pw === null || strlen($pw) < 10) {
        $ok = false;
        $meldungen[] = ['fehler', 'ADMIN_PASSWORD in .env fehlt oder ist kürzer als 10 Zeichen'];
    } else {
        db_exec('INSERT INTO users (username, password_hash, display_name, role, created_at) VALUES (?,?,?,?,?)',
            [$name, password_hash($pw, PASSWORD_DEFAULT), 'Administrator', 'admin', jetzt()]);
        $uid = db_id();
        // Neue Installation: erste Organisation mit dem Admin als Org-Admin
        if (!db_wert('SELECT 1 FROM organisationen LIMIT 1')) {
            db_exec('INSERT INTO organisationen (name, created_at) VALUES (?,?)', [env('ORG_NAME', 'Pfadi Riko'), jetzt()]);
            db_exec('INSERT INTO org_mitglieder (org_id, user_id, rolle, created_at) VALUES (?,?,?,?)', [db_id(), $uid, 'admin', jetzt()]);
        }
        $meldungen[] = ['ok', "Admin «{$name}» angelegt – ADMIN_PASSWORD kann nun aus der .env entfernt werden"];
    }
}

// ------------------------------------------------------------------ Organisations-IDs
if ($ok) {
    $ohneKennung = db_alle('SELECT id FROM organisationen WHERE kennung IS NULL');
    foreach ($ohneKennung as $o) { db_exec('UPDATE organisationen SET kennung = ? WHERE id = ?', [org_kennung_neu(), $o['id']]); }
    if ($ohneKennung) { $meldungen[] = ['ok', count($ohneKennung) . ' Organisation(en) mit Organisations-ID versehen']; }
}

// ------------------------------------------------------------------ E-Mail bei neuer Registrierung
if ($ok && (registrierung_aktiv() || midata_registrierung_aktiv())) {
    $an = admin_mail_adressen();
    $meldungen[] = $an
        ? ['ok', 'E-Mail bei neuer Registrierung an: ' . implode(', ', $an)]
        : ['fehler', 'Hinweis: Bei neuen Registrierungen geht keine E-Mail raus. ADMIN_EMAIL in der .env setzen oder als Systemadmin im Profil eine E-Mail eintragen.'];
}

// ------------------------------------------------------------------ MiData
if ($ok && midata_aktiv()) {
    $meldungen[] = env('APP_URL') === null && env('MIDATA_REDIRECT_URI') === null && $cli
        ? ['ok', 'MiData-Login aktiv. Redirect-URI: <APP_URL>/oauth/midata.php (APP_URL in der .env setzen)']
        : ['ok', 'MiData-Login aktiv, Redirect-URI: ' . midata_redirect_uri()];
    $meldungen[] = midata_scope() === 'with_roles'
        ? ['ok', 'MiData-Gruppen werden gelesen (Scope with_roles), Organisationen automatisch zugeordnet']
        : ['fehler', 'Hinweis: Mit MIDATA_SCOPE=' . midata_scope() . ' liefert MiData keine Gruppen. Für die automatische Zuordnung zu Organisationen braucht es MIDATA_SCOPE=with_roles (muss für die OAuth-Applikation freigegeben sein).'];
}

// ------------------------------------------------------------------ Ausgabe
if ($cli) {
    foreach ($meldungen as [$s, $m]) { echo ($s === 'ok' ? '[OK]     ' : '[FEHLER] ') . $m . PHP_EOL; }
    exit($ok ? 0 : 1);
}
echo '<!doctype html><meta charset="utf-8"><title>Installation</title><style>body{font:15px system-ui;max-width:720px;margin:40px auto;padding:0 16px}li{margin:6px 0}.ok{color:#15803d}.fehler{color:#b91c1c}</style>';
echo '<h1>Riko Menüplan – Installation</h1><ul>';
foreach ($meldungen as [$s, $m]) { echo '<li class="' . $s . '">' . ($s === 'ok' ? '✔ ' : '✖ ') . htmlspecialchars($m) . '</li>'; }
echo '</ul>';
echo $ok ? '<p><strong>Fertig.</strong> Bitte <code>install.php</code> jetzt vom Server löschen und <a href="index.html">zur App</a> wechseln.</p>' : '<p>Bitte Fehler beheben und Seite neu laden.</p>';
