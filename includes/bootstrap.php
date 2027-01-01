<?php
/**
 * Gemeinsamer Einstieg fuer alle PHP-Endpunkte:
 * .env laden, Fehlerbehandlung, Session, DB, JSON-Antworten, Auth, CSRF, Verschluesselung, HTTP.
 */

declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

// ---------------------------------------------------------------- .env
function env_laden(string $pfad): void
{
    if (!is_file($pfad)) { return; }
    foreach (file($pfad, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $zeile) {
        $zeile = trim($zeile);
        if ($zeile === '' || $zeile[0] === '#' || !str_contains($zeile, '=')) { continue; }
        [$k, $v] = explode('=', $zeile, 2);
        $k = trim($k);
        $v = trim($v);
        if (strlen($v) >= 2 && $v[0] === $v[-1] && ($v[0] === '"' || $v[0] === "'")) { $v = substr($v, 1, -1); }
        if ($k !== '') { $_ENV[$k] = $v; }
    }
}

function env(string $k, ?string $default = null): ?string
{
    $v = $_ENV[$k] ?? getenv($k);
    return ($v === false || $v === null || $v === '') ? $default : (string) $v;
}

env_laden(APP_ROOT . '/.env');

// ---------------------------------------------------------------- Fehler / JSON
/** Fachlicher Fehler aus der Service-Schicht (wird als JSON-Fehler mit Status ausgegeben). */
final class AppFehler extends RuntimeException
{
    public function __construct(string $meldung, int $status = 400, public array $extra = [])
    {
        parent::__construct($meldung, $status);
    }
}

function json_antwort($daten, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function fehler(string $meldung, int $status = 400, array $extra = []): never
{
    json_antwort(['fehler' => $meldung] + $extra, $status);
}

function eingabe(): array
{
    static $daten = null;
    if ($daten !== null) { return $daten; }
    $roh = file_get_contents('php://input');
    $json = $roh ? json_decode($roh, true) : null;
    $daten = is_array($json) ? $json : $_POST;
    return $daten;
}

function methode(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

function nur_post(): void
{
    if (methode() !== 'POST') { fehler('Nur POST erlaubt', 405); }
}

function app_debug(): bool
{
    return env('APP_DEBUG', '0') === '1';
}

if (!defined('KEIN_JSON_FEHLERHANDLER')) {
    set_exception_handler(static function (Throwable $e): void {
        if ($e instanceof AppFehler) {
            if (!headers_sent()) {
                http_response_code($e->getCode() ?: 400);
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode(['fehler' => $e->getMessage()] + $e->extra, JSON_UNESCAPED_UNICODE);
            return;
        }
        error_log('[riko-menu] ' . $e);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        // 42S22 = Spalte fehlt, 42S02 = Tabelle fehlt: Dateien sind neuer als die Datenbank
        if (!app_debug() && $e instanceof PDOException && in_array((string) $e->getCode(), ['42S22', '42S02'], true)) {
            echo json_encode(['fehler' => 'Die Datenbank ist nicht aktuell. Ein Admin muss install.php einmal aufrufen.'], JSON_UNESCAPED_UNICODE);
            return;
        }
        echo json_encode(['fehler' => app_debug() ? $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() : 'Interner Fehler'], JSON_UNESCAPED_UNICODE);
    });
}

// ---------------------------------------------------------------- DB
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            env('DB_HOST', 'localhost'),
            env('DB_PORT', '3306'),
            env('DB_NAME', '')
        );
        $pdo = new PDO($dsn, env('DB_USER', ''), env('DB_PASS', ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}

function db_eins(string $sql, array $p = []): ?array
{
    $st = db()->prepare($sql);
    $st->execute($p);
    $r = $st->fetch();
    return $r === false ? null : $r;
}

function db_alle(string $sql, array $p = []): array
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st->fetchAll();
}

function db_wert(string $sql, array $p = [])
{
    $st = db()->prepare($sql);
    $st->execute($p);
    $r = $st->fetchColumn();
    return $r === false ? null : $r;
}

function db_exec(string $sql, array $p = []): int
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st->rowCount();
}

function db_id(): int
{
    return (int) db()->lastInsertId();
}

/** Fuehrt $fn in einer Transaktion aus (verschachtelt = laeuft in der aeusseren mit). */
function db_transaktion(callable $fn)
{
    $pdo = db();
    if ($pdo->inTransaction()) { return $fn(); }
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** IN-Liste "?,?,?" fuer n Werte (mindestens einer, sonst "NULL"). */
function db_in(array $werte): string
{
    return $werte ? implode(',', array_fill(0, count($werte), '?')) : 'NULL';
}

function jetzt(): string
{
    return gmdate('Y-m-d H:i:s');
}

/**
 * Absolute URL in der App. APP_URL aus der .env, sonst aus der Anfrage abgeleitet
 * (Ordner api/ und oauth/ werden abgeschnitten).
 */
function app_url(string $pfad = ''): string
{
    $basis = env('APP_URL');
    if ($basis === null) {
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        $dir = preg_replace('#/(api|oauth)$#', '', $dir);
        $basis = (anfrage_ist_https() ? 'https' : 'http') . '://' . $host . $dir;
    }
    return rtrim($basis, '/') . '/' . ltrim($pfad, '/');
}

// ---------------------------------------------------------------- Session
function anfrage_ist_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function session_starten(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) { return; }
    // "secure" nach der tatsaechlichen Verbindung: ein Secure-Cookie auf http verwirft der Browser.
    session_name(env('SESSION_NAME', 'rikomenu'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => anfrage_ist_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $pfad = session_save_path();
    $ordner = $pfad !== '' ? preg_replace('/^.*;/', '', $pfad) : sys_get_temp_dir();
    if (!is_dir($ordner) || !is_writable($ordner)) {
        $eigen = APP_ROOT . '/tmp/sessions';
        if (!is_dir($eigen)) { @mkdir($eigen, 0700, true); }
        if (is_writable($eigen)) { session_save_path($eigen); }
    }
    session_start();
}

/** Session nach erfolgreicher Anmeldung (neue Session-ID gegen Session Fixation) */
function sitzung_anmelden(int $userId): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    $_SESSION['sv'] = (int) db_wert('SELECT sitzung_version FROM users WHERE id = ?', [$userId]);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/**
 * Nach passwort_setzen(): Ist $userId die angemeldete Person, bleibt diese Sitzung gueltig (mit neuer Session-ID).
 * Alle anderen Sitzungen des Kontos sind durch die neue sitzung_version beendet.
 */
function sitzung_behalten(int $userId): void
{
    if ((int) ($_SESSION['user_id'] ?? 0) !== $userId) { return; }
    session_starten();
    session_regenerate_id(true);
    $_SESSION['sv'] = (int) db_wert('SELECT sitzung_version FROM users WHERE id = ?', [$userId]);
    session_freigeben();
}

/** Session-Sperre frueh freigeben (parallele Requests blockieren sich sonst). */
function session_freigeben(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
}

// ---------------------------------------------------------------- CSRF
function csrf_token(): string
{
    session_starten();
    if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }
    return $_SESSION['csrf'];
}

function csrf_pruefen(): void
{
    if (in_array(methode(), ['GET', 'HEAD', 'OPTIONS'], true)) { return; }
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    if (empty($_SESSION['csrf'])) {
        fehler(
            'Sitzung nicht gefunden. Bitte Seite neu laden' . (anfrage_ist_https() ? '' : ' und über https:// aufrufen') . ' – und Cookies für diese Seite erlauben.',
            403,
            ['csrf' => true, 'keine_session' => true]
        );
    }
    if (!hash_equals($_SESSION['csrf'], (string) $token)) {
        fehler('Sitzung abgelaufen - bitte Aktion wiederholen', 403, ['csrf' => true]);
    }
}

// ---------------------------------------------------------------- Auth
function aktueller_user(): ?array
{
    static $user = false;
    if ($user !== false) { return $user; }
    session_starten();
    $id = (int) ($_SESSION['user_id'] ?? 0);
    $user = $id ? db_eins("SELECT id, username, display_name, email, role, aktiv, midata_id, herkunft, sitzung_version, password_hash <> '' AS hat_passwort,
                                  EXISTS (SELECT 1 FROM org_mitglieder om WHERE om.user_id = users.id) AS hat_org
                           FROM users WHERE id = ?", [$id]) : null;
    if ($user && !(int) $user['aktiv']) { $user = null; }
    // Passwort seit dem Login geaendert: Sitzung ist beendet (Sitzungen von frueher ohne 'sv' gelten als Version 1)
    if ($user && (int) $user['sitzung_version'] !== (int) ($_SESSION['sv'] ?? 1)) { $user = null; }
    if ($user) {
        $user['id'] = (int) $user['id'];
        $user['midata_id'] = $user['midata_id'] === null ? null : (int) $user['midata_id'];
        $user['hat_passwort'] = (bool) $user['hat_passwort'];
        $user['hat_org'] = (bool) $user['hat_org'];
    }
    return $user;
}

/**
 * Darf die Person das Tool benutzen? Selbst registrierte Konten (Formular oder MiData) sind erst
 * freigeschaltet, wenn sie zu einer Organisation gehoeren (aufgenommen oder selbst gegruendet). Bis dahin
 * gehen nur Anmelden, Profil, Passwort (auth.php) und Beitreten oder Gruenden (org.php). Systemadmins brauchen keine Organisation.
 */
function user_freigeschaltet(array $u): bool
{
    return ist_admin($u) || !empty($u['hat_org']);
}

/**
 * Fuer API-Endpunkte: eingeloggt + CSRF; gibt User zurueck, Session danach freigegeben.
 * $orgNoetig = false nur fuer das eigene Konto (auth.php) und den Beitritt (org.php).
 */
function api_user(bool $sessionOffenLassen = false, bool $orgNoetig = true): array
{
    session_starten();
    $u = aktueller_user();
    if (!$u) { fehler('Nicht angemeldet', 401); }
    csrf_pruefen();
    if ($orgNoetig && !user_freigeschaltet($u)) {
        fehler('Dein Konto ist noch keiner Organisation zugeordnet. Tritt einer bei oder gründe eine.', 403, ['keine_org' => true]);
    }
    if (!$sessionOffenLassen) { session_freigeben(); }
    return $u;
}

function api_admin(bool $sessionOffenLassen = false): array
{
    $u = api_user($sessionOffenLassen);
    if (!ist_admin($u)) { fehler('Nur für Administratoren', 403); }
    return $u;
}

function ist_admin(array $u): bool
{
    return ($u['role'] ?? '') === 'admin';
}

function verlauf(?int $planId, ?int $userId, string $aktion, $details = null): void
{
    db_exec(
        'INSERT INTO verlauf (plan_id, user_id, aktion, details, created_at) VALUES (?,?,?,?,?)',
        [$planId, $userId, $aktion, is_string($details) || $details === null ? $details : json_encode($details, JSON_UNESCAPED_UNICODE), jetzt()]
    );
}

// ---------------------------------------------------------------- Login-Bremse
const LOGIN_MAX_VERSUCHE = 8;
const LOGIN_MAX_PRO_IP = 40; // ueber alle Benutzernamen; grosszuegig, weil sich ein Lager oft eine Adresse teilt
const LOGIN_FENSTER_MIN = 15;

/** Adresse der Anfrage fuer die Bremsen. IPv6: nur das /64-Netz, sonst waere jede Anfrage eine neue Adresse. */
function anfrage_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $b = @inet_pton($ip);
    if ($b === false || strlen($b) !== 16) { return $ip; }
    if (str_starts_with($b, str_repeat("\0", 10) . "\xff\xff")) { return (string) inet_ntop(substr($b, 12)); } // IPv4 in IPv6
    return inet_ntop(substr($b, 0, 8) . str_repeat("\0", 8)) . '/64';
}

function login_gesperrt(string $schluessel, int $max = LOGIN_MAX_VERSUCHE): bool
{
    db_exec('DELETE FROM login_versuche WHERE zeit < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
    $n = (int) db_wert('SELECT COUNT(*) FROM login_versuche WHERE schluessel = ? AND zeit > ?', [$schluessel, gmdate('Y-m-d H:i:s', time() - LOGIN_FENSTER_MIN * 60)]);
    return $n >= $max;
}

function login_fehlschlag(string $schluessel): void
{
    db_exec('INSERT INTO login_versuche (schluessel, zeit) VALUES (?,?)', [$schluessel, jetzt()]);
}

function login_erfolg(string $schluessel): void
{
    db_exec('DELETE FROM login_versuche WHERE schluessel = ?', [$schluessel]);
}

// ---------------------------------------------------------------- Verschluesselung (Nextcloud-App-Passwoerter)
function app_schluessel(): string
{
    $roh = base64_decode(env('APP_KEY', ''), true);
    if ($roh === false || strlen($roh) < 32) {
        throw new RuntimeException('APP_KEY fehlt oder ist ungültig (.env) - install.php ausführen');
    }
    return substr($roh, 0, 32);
}

function verschluesseln(string $klar): string
{
    $iv = random_bytes(12);
    $tag = '';
    $c = openssl_encrypt($klar, 'aes-256-gcm', app_schluessel(), OPENSSL_RAW_DATA, $iv, $tag);
    return 'v1:' . base64_encode($iv . $tag . $c);
}

function entschluesseln(string $geheim): string
{
    if (!str_starts_with($geheim, 'v1:')) { throw new RuntimeException('Unbekanntes Format'); }
    $roh = base64_decode(substr($geheim, 3), true);
    $klar = openssl_decrypt(substr($roh, 28), 'aes-256-gcm', app_schluessel(), OPENSSL_RAW_DATA, substr($roh, 0, 12), substr($roh, 12, 16));
    if ($klar === false) { throw new RuntimeException('Entschlüsselung fehlgeschlagen (APP_KEY geändert?)'); }
    return $klar;
}

// ---------------------------------------------------------------- HTTP (cURL, fuer Nextcloud)
/**
 * Einfacher HTTP-Client. Gibt ['status'=>int, 'body'=>string, 'headers'=>array] zurueck.
 * $optionen: headers (array), body (string), auth ([user, pass]), timeout (int)
 */
function http_anfrage(string $methode, string $url, array $optionen = []): array
{
    $ch = curl_init($url);
    $headers = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $methode,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => $optionen['timeout'] ?? 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'riko-menu/1.0',
        CURLOPT_HTTPHEADER => $optionen['headers'] ?? [],
        CURLOPT_HEADERFUNCTION => static function ($ch, string $zeile) use (&$headers): int {
            $teile = explode(':', $zeile, 2);
            if (count($teile) === 2) { $headers[strtolower(trim($teile[0]))] = trim($teile[1]); }
            return strlen($zeile);
        },
    ]);
    if (isset($optionen['auth'])) {
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        curl_setopt($ch, CURLOPT_USERPWD, $optionen['auth'][0] . ':' . $optionen['auth'][1]);
    }
    if (array_key_exists('body', $optionen)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $optionen['body']);
    }
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false) {
        throw new RuntimeException('Verbindung fehlgeschlagen: ' . $err);
    }
    return ['status' => $status, 'body' => is_string($body) ? $body : '', 'headers' => $headers];
}

// ---------------------------------------------------------------- Validierung
function text_feld($wert, int $max, bool $pflicht = false, string $name = 'Feld'): ?string
{
    $s = trim((string) ($wert ?? ''));
    if ($s === '') {
        if ($pflicht) { throw new AppFehler("$name darf nicht leer sein"); }
        return null;
    }
    if (mb_strlen($s) > $max) { throw new AppFehler("$name ist zu lang (max. $max Zeichen)"); }
    return $s;
}

function int_feld($wert, int $min = 0, int $max = 100000, bool $nullErlaubt = true, string $name = 'Zahl'): ?int
{
    if ($wert === null || $wert === '') {
        if ($nullErlaubt) { return null; }
        throw new AppFehler("$name fehlt");
    }
    if (!is_numeric($wert) || (int) $wert != $wert) { throw new AppFehler("$name ist keine ganze Zahl"); }
    $i = (int) $wert;
    if ($i < $min || $i > $max) { throw new AppFehler("$name muss zwischen $min und $max liegen"); }
    return $i;
}

function menge_feld($wert): ?float
{
    if ($wert === null || $wert === '') { return null; }
    $s = str_replace([',', "'", ' '], ['.', '', ''], (string) $wert);
    if (!is_numeric($s)) { throw new AppFehler("Ungültige Menge «{$wert}»"); }
    $f = round((float) $s, 3);
    if ($f < 0 || $f > 999999999) { throw new AppFehler("Ungültige Menge «{$wert}»"); }
    return $f;
}

function datum_feld($wert, string $name = 'Datum'): string
{
    $s = (string) ($wert ?? '');
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s, new DateTimeZone('UTC'));
    if (!$d || $d->format('Y-m-d') !== $s) { throw new AppFehler("$name ist ungültig"); }
    return $s;
}

function farbe_feld($wert): string
{
    $s = strtolower(trim((string) $wert));
    return preg_match('/^#[0-9a-f]{6}$/', $s) ? $s : '#4b8b6f';
}
