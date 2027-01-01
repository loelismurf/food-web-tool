<?php
/**
 * Eigene Konten: Registrierung ohne Admin und Anmeldung über MiData (hitobito OAuth, db.scout.ch).
 *
 * Konten entstehen auf drei Wegen (users.herkunft):
 *  - admin:       von einem System- oder Org-Admin angelegt (wie bisher)
 *  - registriert: selbst über das Formular (REGISTRIERUNG=1)
 *  - midata:      beim ersten Login über MiData (MIDATA_REGISTRIERUNG=1)
 * Selbst registrierte Konten können das Tool erst benutzen, wenn sie zu einer Organisation gehören
 * (user_freigeschaltet() in bootstrap.php; Wege dorthin: beitritt_service.php). Jedes Konto kann zusätzlich mit MiData verbunden
 * werden (users.midata_id) und hat optional ein Passwort (password_hash '' = nur MiData).
 */

declare(strict_types=1);

require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/beitritt_service.php';

const REGISTRIERUNG_MAX_PRO_STUNDE = 5;

function registrierung_aktiv(): bool
{
    return env('REGISTRIERUNG', '1') === '1';
}

// ------------------------------------------------------------------ Prüfungen
function benutzername_pruefen($wert): string
{
    $s = text_feld($wert, 100, true, 'Benutzername');
    if (!preg_match('/^[A-Za-z0-9._@-]{2,100}$/', $s)) { throw new AppFehler('Benutzername: 2 bis 100 Zeichen, nur Buchstaben, Ziffern und . _ @ -'); }
    return $s;
}

function passwort_pruefen($wert): string
{
    $pw = (string) ($wert ?? '');
    if (mb_strlen($pw) < 10) { throw new AppFehler('Das Passwort braucht mindestens 10 Zeichen'); }
    if (strlen($pw) > 1000) { throw new AppFehler('Das Passwort ist zu lang'); }
    return $pw;
}

/** Neues Passwort speichern. Beendet alle Sitzungen des Kontos (users.sitzung_version, siehe aktueller_user()). */
function passwort_setzen(int $userId, string $passwort): void
{
    db_exec('UPDATE users SET password_hash = ?, sitzung_version = sitzung_version + 1 WHERE id = ?', [password_hash($passwort, PASSWORD_DEFAULT), $userId]);
}

function email_pruefen($wert, bool $pflicht = false): ?string
{
    $email = text_feld($wert, 255, $pflicht, 'E-Mail');
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new AppFehler('Ungültige E-Mail-Adresse'); }
    return $email;
}

/** Freier Benutzername aus einem Namen («Zoé Müller» -> zoe.mueller, bei Bedarf zoe.mueller2 ...) */
function benutzername_vorschlag(string $basis): string
{
    $s = mb_strtolower(trim($basis));
    $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    $t = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) : false;
    if (is_string($t) && $t !== '') { $s = strtolower($t); }
    $s = preg_replace('/[^a-z0-9]+/', '.', $s);
    $s = trim(substr((string) $s, 0, 40), '.');
    if (strlen($s) < 2) { $s = 'pfadi'; }
    $name = $s;
    for ($i = 2; db_wert('SELECT 1 FROM users WHERE username = ?', [$name]); $i++) { $name = $s . $i; }
    return $name;
}

// ------------------------------------------------------------------ Meldung an die Admins
/**
 * E-Mail an die Admins, wenn sich jemand selbst ein Konto erstellt hat (Formular oder MiData).
 * Erst nach der Transaktion aufrufen. Fehler landen im Error-Log, die Registrierung bleibt gültig.
 */
function registrierung_melden(int $userId): void
{
    try {
        $an = admin_mail_adressen();
        if (!$an) {
            error_log('[riko-menu] Neue Registrierung, aber keine Admin-Adresse (ADMIN_EMAIL in der .env oder E-Mail im Profil eines Systemadmins)');
            return;
        }
        $u = db_eins('SELECT username, display_name, email, herkunft FROM users WHERE id = ?', [$userId]);
        $zeilen = [
            'Es hat sich jemand neu registriert:',
            '',
            'Name: ' . mail_einzeilig($u['display_name']),
            'Benutzername: ' . $u['username'],
            'E-Mail: ' . ($u['email'] !== null ? mail_einzeilig($u['email']) : '(keine Angabe)'),
            'Registriert über: ' . ($u['herkunft'] === 'midata' ? 'MiData' : 'Formular'),
            'Organisation: ' . registrierung_org_text($userId),
            'Zeit: ' . (new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))->format('d.m.Y H:i'),
        ];
        // Link nur mit APP_URL: aus der Anfrage abgeleitet könnte ihn der Host-Header fälschen
        if (env('APP_URL') !== null) { array_push($zeilen, '', app_url('index.html#/admin/benutzer')); }
        mail_senden($an, 'Neue Registrierung: ' . $u['username'], implode("\r\n", $zeilen) . "\r\n");
    } catch (Throwable $e) {
        error_log('[riko-menu] Meldung zur Registrierung: ' . $e);
    }
}

/** Für die E-Mail: zu welcher Organisation das neue Konto gehört oder gehören möchte */
function registrierung_org_text(int $userId): string
{
    $namen = static fn (array $z) => implode(', ', array_map(static fn ($o) => mail_einzeilig($o['name']), $z));
    $dabei = db_alle('SELECT o.name FROM org_mitglieder om JOIN organisationen o ON o.id = om.org_id WHERE om.user_id = ?', [$userId]);
    if ($dabei) { return $namen($dabei) . ' (über MiData automatisch zugeordnet)'; }
    $offen = db_alle("SELECT o.name FROM org_anfragen a JOIN organisationen o ON o.id = a.org_id WHERE a.user_id = ? AND a.status = 'offen'", [$userId]);
    if ($offen) { return $namen($offen) . ' (Anfrage offen, die Admins der Organisation entscheiden)'; }
    return 'noch keine (die Person kann mit einer Organisations-ID anfragen oder selbst eine gründen)';
}

// ------------------------------------------------------------------ Registrierung (Formular)
/**
 * Legt ein Konto an (herkunft 'registriert'). $d: username, name, email, passwort, organisation (optional:
 * Organisations-ID, daraus wird eine offene Anfrage an deren Admins).
 * Bremse: höchstens REGISTRIERUNG_MAX_PRO_STUNDE neue Konten pro IP und Stunde.
 */
function konto_registrieren(array $d, string $ip): int
{
    if (!registrierung_aktiv()) { throw new AppFehler('Die Registrierung ist ausgeschaltet. Ein Admin kann dir ein Konto anlegen.', 403); }
    $schluessel = 'registrierung|ip:' . $ip;
    $n = (int) db_wert('SELECT COUNT(*) FROM login_versuche WHERE schluessel = ? AND zeit > ?', [$schluessel, gmdate('Y-m-d H:i:s', time() - 3600)]);
    if ($n >= REGISTRIERUNG_MAX_PRO_STUNDE) { throw new AppFehler('Zu viele neue Konten von dieser Adresse. Bitte später nochmals versuchen.', 429); }

    $username = benutzername_pruefen($d['username'] ?? '');
    $name = text_feld($d['name'] ?? '', 200, true, 'Name');
    $email = email_pruefen($d['email'] ?? '');
    $pw = passwort_pruefen($d['passwort'] ?? '');
    if (db_wert('SELECT 1 FROM users WHERE username = ?', [$username])) { throw new AppFehler('Dieser Benutzername ist bereits vergeben', 409); }
    $kennung = text_feld($d['organisation'] ?? '', 50, false, 'Organisations-ID');
    $org = $kennung !== null ? org_per_kennung($kennung) : null;

    $id = db_transaktion(static function () use ($username, $name, $email, $pw, $schluessel, $org) {
        db_exec("INSERT INTO users (username, password_hash, display_name, email, role, aktiv, herkunft, created_at) VALUES (?,?,?,?,'user',1,'registriert',?)",
            [$username, password_hash($pw, PASSWORD_DEFAULT), $name, $email, jetzt()]);
        $id = db_id();
        db_exec('INSERT INTO login_versuche (schluessel, zeit) VALUES (?,?)', [$schluessel, jetzt()]);
        verlauf(null, $id, 'registriert', ['username' => $username]);
        if ($org) { org_anfrage_speichern($org['id'], $id); }
        return $id;
    });
    registrierung_melden($id);
    if ($org) { org_anfrage_melden($org['id'], $id); }
    return $id;
}

// ------------------------------------------------------------------ MiData (Konfiguration)
function midata_aktiv(): bool
{
    return env('MIDATA_CLIENT_ID') !== null && env('MIDATA_CLIENT_SECRET') !== null;
}

/** Neue Konten beim ersten MiData-Login anlegen? (sonst nur bestehende, verbundene Konten) */
function midata_registrierung_aktiv(): bool
{
    return midata_aktiv() && env('MIDATA_REGISTRIERUNG', '1') === '1';
}

function midata_url(string $pfad): string
{
    return rtrim(env('MIDATA_URL', 'https://db.scout.ch'), '/') . $pfad;
}

/**
 * Der eine Scope für Login und Profilabfrage (MIDATA_SCOPE, Standard name). Es wird immer nur ein Scope
 * verlangt. hitobito liefert das Profil nur mit email, name oder with_roles, und X-Scope muss dem Scope
 * des Logins entsprechen (sonst HTTP 403). Stehen mehrere in der .env, gilt der erste passende.
 */
function midata_scope(): string
{
    $liste = preg_split('/[\s,]+/', (string) env('MIDATA_SCOPE', 'name'), -1, PREG_SPLIT_NO_EMPTY);
    $gueltig = array_values(array_intersect($liste, ['name', 'with_roles', 'email']));
    return $gueltig[0] ?? 'name';
}

/** Verständliche Meldung, wenn MiData Token oder Profil verweigert (ohne geheime Werte) */
function midata_fehlertext(string $schritt, int $status, $antwort): string
{
    $code = is_array($antwort) && is_string($antwort['error'] ?? null) ? mb_substr($antwort['error'], 0, 80) : '';
    $grund = match (true) {
        $code === 'invalid_client' => 'Client-ID oder Client-Secret stimmen nicht (MIDATA_CLIENT_ID, MIDATA_CLIENT_SECRET und MIDATA_URL in der .env prüfen).',
        $code === 'invalid_grant' => 'Der Anmeldecode ist abgelaufen oder die Redirect-URI stimmt nicht überein.',
        str_starts_with($code, 'invalid scope') || $code === 'invalid_scope' || ($schritt === 'Profil' && $status === 403)
            => 'Der Scope «' . midata_scope() . '» ist für diese Applikation nicht freigegeben (MIDATA_SCOPE in der .env prüfen).',
        default => 'Unerwartete Antwort von MiData.',
    };
    return "Anmeldung über MiData fehlgeschlagen ({$schritt}, HTTP {$status}" . ($code !== '' ? ", {$code}" : '') . '): ' . $grund;
}

/** Diese Adresse muss in der OAuth-Applikation von MiData eingetragen sein. */
function midata_redirect_uri(): string
{
    return env('MIDATA_REDIRECT_URI') ?? app_url('oauth/midata.php');
}

// ------------------------------------------------------------------ MiData (Konten)
/** Anzeigename aus dem MiData-Profil: Pfadiname, sonst Vor- und Nachname */
function midata_anzeigename(array $profil): string
{
    $pfadiname = trim((string) ($profil['nickname'] ?? ''));
    $voll = trim(((string) ($profil['first_name'] ?? '')) . ' ' . ((string) ($profil['last_name'] ?? '')));
    $n = $pfadiname !== '' ? $pfadiname : ($voll !== '' ? $voll : 'MiData #' . (int) $profil['id']);
    return mb_substr($n, 0, 200);
}

/**
 * Konto für einen MiData-Login: verbundenes Konto, sonst neu anlegen (falls erlaubt).
 * Ein bestehendes Konto mit derselben E-Mail wird bewusst NICHT automatisch verbunden
 * (sonst könnte jemand mit passender E-Mail in MiData ein fremdes Konto übernehmen).
 * Gleicht bei jedem Login die MiData-Gruppen ab. -> ['id' => int, 'neu' => bool, 'orgs' => neu zugeordnete Organisationen]
 */
function midata_konto_fuer_login(array $profil): array
{
    $mid = (int) $profil['id'];
    $u = db_eins('SELECT id, aktiv FROM users WHERE midata_id = ?', [$mid]);
    if ($u) {
        if (!(int) $u['aktiv']) { throw new AppFehler('Dieses Konto ist deaktiviert', 403); }
        db_exec('UPDATE users SET last_login = ? WHERE id = ?', [jetzt(), $u['id']]);
        return ['id' => (int) $u['id'], 'neu' => false, 'orgs' => midata_gruppen_abgleichen((int) $u['id'], $profil)];
    }
    $email = isset($profil['email']) && filter_var($profil['email'], FILTER_VALIDATE_EMAIL) ? (string) $profil['email'] : null;
    if ($email !== null && db_wert('SELECT 1 FROM users WHERE email = ?', [$email])) {
        throw new AppFehler('Es gibt schon ein Konto mit deiner E-Mail-Adresse. Melde dich mit Benutzername und Passwort an und verbinde MiData danach im Benutzermenü (oben rechts).', 409);
    }
    if (!midata_registrierung_aktiv()) {
        throw new AppFehler('Mit diesem MiData-Konto ist kein Konto verbunden. Melde dich mit Benutzername und Passwort an und verbinde MiData im Benutzermenü.', 403);
    }
    $name = midata_anzeigename($profil);
    $basis = trim((string) ($profil['nickname'] ?? '')) !== '' ? (string) $profil['nickname']
        : trim(((string) ($profil['first_name'] ?? '')) . ' ' . ((string) ($profil['last_name'] ?? '')));
    $id = db_transaktion(static function () use ($mid, $name, $basis, $email) {
        $username = benutzername_vorschlag($basis);
        db_exec("INSERT INTO users (username, password_hash, display_name, email, midata_id, role, aktiv, herkunft, created_at, last_login) VALUES (?,'',?,?,?,'user',1,'midata',?,?)",
            [$username, $name, $email, $mid, jetzt(), jetzt()]);
        $id = db_id();
        verlauf(null, $id, 'registriert', ['username' => $username, 'midata_id' => $mid]);
        return $id;
    });
    $orgs = midata_gruppen_abgleichen($id, $profil);
    registrierung_melden($id);
    return ['id' => $id, 'neu' => true, 'orgs' => $orgs];
}

/** Bestehendes Konto mit einem MiData-Konto verbinden. -> Namen der neu zugeordneten Organisationen */
function midata_verbinden(array $user, array $profil): array
{
    $mid = (int) $profil['id'];
    $anderes = db_eins('SELECT id, username FROM users WHERE midata_id = ?', [$mid]);
    if ($anderes && (int) $anderes['id'] !== (int) $user['id']) {
        throw new AppFehler("Dieses MiData-Konto ist schon mit dem Konto «{$anderes['username']}» verbunden.", 409);
    }
    db_exec('UPDATE users SET midata_id = ? WHERE id = ?', [$mid, $user['id']]);
    verlauf(null, (int) $user['id'], 'midata_verbunden', ['midata_id' => $mid]);
    return midata_gruppen_abgleichen((int) $user['id'], $profil);
}

function midata_trennen(array $user): void
{
    if (empty($user['hat_passwort'])) {
        throw new AppFehler('Lege zuerst ein Passwort fest. Ohne MiData und ohne Passwort könntest du dich nicht mehr anmelden.');
    }
    db_exec('UPDATE users SET midata_id = NULL WHERE id = ?', [$user['id']]);
    db_exec('DELETE FROM user_midata_gruppen WHERE user_id = ?', [$user['id']]);
    verlauf(null, (int) $user['id'], 'midata_getrennt', null);
}
