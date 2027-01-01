<?php
/**
 * Crawler-Steuerung (Admin-Bereich): Einstellungen pro Laden, Zugangsdaten und Full Sync.
 *
 * Full Sync = alle Produkte eines Ladens finden. Es gibt keine Hintergrundprozesse (Shared Hosting):
 * Die Warteschlange liegt in shop_sync_urls und wird in Schritten abgearbeitet, von cron.php und,
 * solange der Admin-Bereich offen ist, vom Browser (sync_schritt). Eine DB-Sperre pro Laden (GET_LOCK)
 * verhindert, dass zwei Schritte gleichzeitig beim selben Laden abrufen.
 *
 * Modus «server»: Sitemaps (Katalog ohne Preis, Name aus der URL) und Kategorieseiten (Produkte mit Preis,
 *   Links auf weitere Kategorien und Folgeseiten). Am Ende werden die Kategorieseiten als Listen fuer die
 *   taegliche Preisaktualisierung eingetragen.
 * Modus «browser» (auch als Rueckweg, wenn ein Laden mit Server-Sync den Server sperrt: browser_start() im Modul):
 *   Der Server liest hoechstens die Sitemap. Die Listenseiten in der Warteschlange oeffnet
 *   man im eigenen Browser und liest sie mit dem Lesezeichen ein (browser_import -> sync_browser_seite).
 *   Kein Abruf ueber den Server, kein Umgehen von Bot-Schutz.
 */

declare(strict_types=1);

const SYNC_STATUS_LAUFEND = ['laeuft', 'pausiert'];

// ------------------------------------------------------------------ Statuswerte
function app_status_setzen(string $schluessel, ?string $wert): void
{
    db_exec('INSERT INTO app_status (schluessel, wert, geaendert_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE wert = VALUES(wert), geaendert_at = VALUES(geaendert_at)',
        [$schluessel, $wert === null ? null : mb_substr($wert, 0, 1000), jetzt()]);
}

/** -> ['wert', 'geaendert_at'] | null */
function app_status(string $schluessel): ?array
{
    return db_eins('SELECT wert, geaendert_at FROM app_status WHERE schluessel = ?', [$schluessel]);
}

// ------------------------------------------------------------------ Einstellungen pro Laden
/**
 * Ohne gespeicherte Einstellung fragt nur ein Laden mit Server-Sync taeglich Preise ab. Bei Laeden mit
 * Browser-Sync (Bot-Schutz, Preise erst im Browser) bekommt der Server ohnehin keine Preise.
 */
function shop_einstellung(string $shop): array
{
    $z = db_eins('SELECT * FROM shop_einstellungen WHERE shop = ?', [$shop]);
    $m = shop_module()[$shop] ?? null;
    return [
        'aktiv' => $z ? (bool) $z['aktiv'] : ($m && $m->sync_modus() === 'server'),
        'pause' => $z && $z['pause'] !== null ? (float) $z['pause'] : (float) env('PREISE_PAUSE', '2'),
        'pause_eigen' => $z && $z['pause'] !== null,
        'max_pro_lauf' => $z && $z['max_pro_lauf'] !== null ? (int) $z['max_pro_lauf'] : (int) env('PREISE_MAX_PRO_LAUF', '150'),
        'max_eigen' => $z && $z['max_pro_lauf'] !== null,
        'zugang_gesetzt' => $z && $z['zugang'] !== null,
        'zugang_status' => $z['zugang_status'] ?? null,
        'zugang_meldung' => $z['zugang_meldung'] ?? null,
        'zugang_at' => $z['zugang_at'] ?? null,
    ];
}

function shop_einstellung_speichern(string $shop, array $d): array
{
    shop_modul($shop);
    $pause = ($d['pause'] ?? '') === '' || $d['pause'] === null ? null : menge_feld($d['pause']);
    if ($pause !== null && ($pause < 0.5 || $pause > 60)) { throw new AppFehler('Die Pause muss zwischen 0.5 und 60 Sekunden liegen'); }
    $max = int_feld($d['max_pro_lauf'] ?? null, 1, 5000, true, 'Produkte pro Lauf');
    db_exec('INSERT INTO shop_einstellungen (shop, aktiv, pause, max_pro_lauf, updated_at) VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE aktiv = VALUES(aktiv), pause = VALUES(pause), max_pro_lauf = VALUES(max_pro_lauf), updated_at = VALUES(updated_at)',
        [$shop, empty($d['aktiv']) ? 0 : 1, $pause, $max, jetzt()]);
    return shop_einstellung($shop);
}

// ------------------------------------------------------------------ Zugangsdaten (optional, pro Laden)
/** Werte speichern (verschluesselt). Leere geheime Felder behalten den alten Wert. */
function shop_zugang_speichern(string $shop, array $werte): array
{
    $m = shop_modul($shop);
    $felder = $m->zugang_felder();
    if (!$felder) { throw new AppFehler($m->name() . ' braucht kein Login'); }
    $alt = shop_zugang_laden($shop) ?? [];
    $neu = [];
    foreach ($felder as $f) {
        $v = trim((string) ($werte[$f['name']] ?? ''));
        if ($v === '' && !empty($f['geheim'])) { $v = (string) ($alt[$f['name']] ?? ''); }
        if ($v === '') { throw new AppFehler(($f['label'] ?? $f['name']) . ' fehlt'); }
        if (mb_strlen($v) > 500) { throw new AppFehler(($f['label'] ?? $f['name']) . ' ist zu lang'); }
        $neu[$f['name']] = $v;
    }
    db_exec("INSERT INTO shop_einstellungen (shop, zugang, zugang_status, zugang_meldung, zugang_at, updated_at) VALUES (?,?,'ungeprueft',NULL,NULL,?)
             ON DUPLICATE KEY UPDATE zugang = VALUES(zugang), zugang_status = 'ungeprueft', zugang_meldung = NULL, zugang_at = NULL, updated_at = VALUES(updated_at)",
        [$shop, verschluesseln(json_encode($neu, JSON_UNESCAPED_UNICODE)), jetzt()]);
    return shop_einstellung($shop);
}

function shop_zugang_loeschen(string $shop): void
{
    db_exec('UPDATE shop_einstellungen SET zugang = NULL, zugang_status = NULL, zugang_meldung = NULL, zugang_at = NULL WHERE shop = ?', [$shop]);
}

function shop_zugang_laden(string $shop): ?array
{
    $z = db_wert('SELECT zugang FROM shop_einstellungen WHERE shop = ?', [$shop]);
    if (!$z) { return null; }
    $d = json_decode(entschluesseln((string) $z), true);
    return is_array($d) ? $d : null;
}

/** Nicht-geheime Felder fuer das Formular (Passwoerter verlassen den Server nie) */
function shop_zugang_anzeige(string $shop): array
{
    $werte = shop_zugang_laden($shop) ?? [];
    $erg = [];
    foreach (shop_modul($shop)->zugang_felder() as $f) {
        $erg[$f['name']] = !empty($f['geheim']) ? '' : (string) ($werte[$f['name']] ?? '');
    }
    return $erg;
}

/** Vor dem Abrufen: mit gespeicherten Zugangsdaten anmelden (einmal pro Anfrage). */
function shop_modul_bereit(ShopModul $m): void
{
    static $erledigt = [];
    if (isset($erledigt[$m->code()]) || !$m->zugang_felder()) { return; }
    $zugang = shop_zugang_laden($m->code());
    $erledigt[$m->code()] = true;
    if ($zugang === null) { return; }
    try {
        $m->anmelden($zugang);
        db_exec("UPDATE shop_einstellungen SET zugang_status = 'ok', zugang_meldung = NULL, zugang_at = ? WHERE shop = ?", [jetzt(), $m->code()]);
    } catch (Throwable $e) {
        db_exec("UPDATE shop_einstellungen SET zugang_status = 'fehler', zugang_meldung = ?, zugang_at = ? WHERE shop = ?", [mb_substr($e->getMessage(), 0, 500), jetzt(), $m->code()]);
        throw $e;
    }
}

function shop_zugang_testen(string $shop): array
{
    $m = shop_modul($shop);
    $zugang = shop_zugang_laden($shop);
    if ($zugang === null) { throw new AppFehler('Keine Zugangsdaten gespeichert'); }
    try {
        shop_modul_bereit($m);
    } catch (Throwable $e) {
        return ['ok' => false, 'meldung' => $e->getMessage()] + shop_einstellung($shop);
    }
    return ['ok' => true, 'meldung' => 'Anmeldung erfolgreich'] + shop_einstellung($shop);
}

// ------------------------------------------------------------------ Sperre pro Laden
/** Fuehrt $fn nur aus, wenn gerade kein anderer Lauf diesen Laden abfragt. -> Ergebnis oder null (besetzt) */
function shop_gesperrt_ausfuehren(string $shop, callable $fn)
{
    $name = 'rikomenu_' . substr(md5(APP_ROOT), 0, 12) . '_' . $shop;
    if (!(int) db_wert('SELECT GET_LOCK(?, 0)', [$name])) { return null; }
    try {
        return $fn();
    } finally {
        db_wert('SELECT RELEASE_LOCK(?)', [$name]);
    }
}

// ------------------------------------------------------------------ Full Sync
function sync_zeile(?array $s): ?array
{
    if (!$s) { return null; }
    return [
        'id' => (int) $s['id'], 'shop' => $s['shop'], 'modus' => $s['modus'], 'status' => $s['status'],
        'gestartet_at' => $s['gestartet_at'], 'schritt_at' => $s['schritt_at'], 'beendet_at' => $s['beendet_at'],
        'gestartet_von' => $s['gestartet_von_name'] ?? null,
        'seiten_fertig' => (int) $s['seiten_fertig'], 'seiten_fehler' => (int) $s['seiten_fehler'],
        'produkte_neu' => (int) $s['produkte_neu'], 'produkte_preis' => (int) $s['produkte_preis'], 'meldung' => $s['meldung'],
    ];
}

function sync_neuester(string $shop): ?array
{
    return db_eins('SELECT s.*, COALESCE(NULLIF(u.display_name, \'\'), u.username) AS gestartet_von_name FROM shop_syncs s
                    LEFT JOIN users u ON u.id = s.gestartet_von WHERE s.shop = ? ORDER BY s.id DESC LIMIT 1', [$shop]);
}

function sync_laufend(string $shop): ?array
{
    $s = sync_neuester($shop);
    return $s && in_array($s['status'], SYNC_STATUS_LAUFEND, true) ? $s : null;
}

/** Arten, die der Server selbst abruft */
function sync_server_arten(string $modus): array
{
    return $modus === 'server' ? ['sitemap', 'liste', 'produkt'] : ['sitemap'];
}

/** URL vereinheitlichen: ohne #-Teil, ohne leere Abfrage */
function sync_url_normal(string $url): string
{
    $url = trim(preg_replace('/#.*$/', '', $url));
    // Nur Seitenparameter behalten (Migros haengt z.B. ?context=ecommerce an dieselbe Kategorie)
    $teile = explode('?', $url, 2);
    if (count($teile) === 2) {
        parse_str($teile[1], $q);
        $q = array_filter($q, static fn ($v, $k) => is_string($v) && preg_match('/^(page|p|seite|currentpage|pagenumber|from)$/i', (string) $k), ARRAY_FILTER_USE_BOTH);
        ksort($q);
        $url = $teile[0] . ($q ? '?' . http_build_query($q) : '');
    }
    return $url;
}

function sync_url_merken(int $syncId, string $url, string $art, int $prio = 5): bool
{
    static $anzahl = [];
    $url = sync_url_normal($url);
    if ($url === '' || strlen($url) > 1000 || !preg_match('#^https://#i', $url)) { return false; }
    $anzahl[$syncId] ??= (int) db_wert('SELECT COUNT(*) FROM shop_sync_urls WHERE sync_id = ?', [$syncId]);
    if ($anzahl[$syncId] >= (int) env('SYNC_MAX_SEITEN', '5000')) { return false; }
    $neu = db_exec('INSERT IGNORE INTO shop_sync_urls (sync_id, url, url_hash, art, prio) VALUES (?,?,?,?,?)', [$syncId, $url, sha1($url), $art, max(0, min(9, $prio))]) === 1;
    if ($neu) { $anzahl[$syncId]++; }
    return $neu;
}

/** $modus: null = Modus des Ladens; 'browser' = im eigenen Browser lesen, auch wenn der Laden sonst ueber den Server laeuft */
function sync_starten(string $shop, array $user, ?string $modus = null): array
{
    $m = shop_modul($shop);
    $standard = $m->sync_modus();
    if ($standard === '') { throw new AppFehler('Für ' . $m->name() . ' gibt es keinen Sync (Preise von Hand)'); }
    $modus ??= $standard;
    if ($modus === $standard) {
        $start = $m->sync_start();
    } elseif ($modus === 'browser' && $m->browser_start()) {
        $start = array_map(static fn ($url) => [$url, 'liste'], $m->browser_start());
    } else {
        throw new AppFehler('Diesen Sync gibt es für ' . $m->name() . ' nicht');
    }
    if (sync_laufend($shop)) { throw new AppFehler('Für ' . $m->name() . ' läuft bereits ein Sync', 409); }
    db_transaktion(static function () use ($m, $modus, $start, $user) {
        db_exec('INSERT INTO shop_syncs (shop, modus, status, gestartet_von, gestartet_at) VALUES (?,?,?,?,?)', [$m->code(), $modus, 'laeuft', $user['id'], jetzt()]);
        $id = db_id();
        foreach ($start as [$url, $art]) { sync_url_merken($id, $url, $art, $art === 'sitemap' ? 0 : $m->sync_prioritaet($url)); }
        verlauf(null, $user['id'], 'sync_gestartet', ['shop' => $m->code(), 'modus' => $modus]);
    });
    return sync_status($shop);
}

/** aktion: pausieren | fortsetzen | abbrechen */
function sync_steuern(string $shop, string $aktion, array $user): array
{
    $s = sync_laufend($shop);
    if (!$s) { throw new AppFehler('Es läuft kein Sync', 404); }
    $neu = ['pausieren' => 'pausiert', 'fortsetzen' => 'laeuft', 'abbrechen' => 'abgebrochen'][$aktion] ?? null;
    if ($neu === null) { throw new AppFehler('Unbekannte Aktion'); }
    db_exec('UPDATE shop_syncs SET status = ?, beendet_at = ? WHERE id = ?', [$neu, $neu === 'abgebrochen' ? jetzt() : null, $s['id']]);
    verlauf(null, $user['id'], 'sync_' . $aktion, ['shop' => $shop, 'sync' => (int) $s['id']]);
    return sync_status($shop);
}

/**
 * Offene Server-URLs abarbeiten, hoechstens $maxSek Sekunden. $shop null = alle laufenden Syncs.
 * -> [shop => {seiten, status, meldung}] (status «besetzt», wenn gerade ein anderer Lauf den Laden abfragt)
 */
function sync_schritt(?string $shop, float $maxSek, ?callable $log = null): array
{
    $start = microtime(true);
    $erg = [];
    $syncs = db_alle("SELECT * FROM shop_syncs WHERE status = 'laeuft'" . ($shop ? ' AND shop = ?' : '') . ' ORDER BY id', $shop ? [$shop] : []);
    foreach ($syncs as $s) {
        $rest = $maxSek - (microtime(true) - $start);
        if ($rest < 2) { break; }
        $r = shop_gesperrt_ausfuehren($s['shop'], static fn () => sync_abarbeiten($s, $rest, $log));
        $erg[$s['shop']] = $r ?? ['seiten' => 0, 'status' => 'besetzt', 'meldung' => 'Ein anderer Lauf fragt diesen Laden gerade ab'];
    }
    return $erg;
}

function sync_abarbeiten(array $s, float $maxSek, ?callable $log): array
{
    $start = microtime(true);
    $id = (int) $s['id'];
    $m = shop_modul($s['shop']);
    $pause = max(shop_einstellung($s['shop'])['pause'], $m->crawl_delay());
    $arten = sync_server_arten($s['modus']);
    $n = 0;
    $log ??= static function (string $x): void {};
    try {
        shop_modul_bereit($m);
    } catch (Throwable $e) {
        db_exec("UPDATE shop_syncs SET status = 'fehler', meldung = ?, beendet_at = ? WHERE id = ?", ['Anmeldung fehlgeschlagen: ' . mb_substr($e->getMessage(), 0, 900), jetzt(), $id]);
        return ['seiten' => 0, 'status' => 'fehler', 'meldung' => $e->getMessage()];
    }
    // Pause auch ueber Etappen hinweg einhalten (letzter Abruf = schritt_at)
    if ($pause > 0 && $s['schritt_at']) {
        $seit = time() - (int) strtotime($s['schritt_at'] . ' UTC');
        if ($seit >= 0 && $seit < $pause) { usleep((int) (($pause - $seit) * 1e6)); }
    }
    // Abrufe brauchen bis ~25 s: nur anfangen, wenn sicher Zeit bleibt
    while (microtime(true) - $start < $maxSek - min(25.0, $maxSek / 2)) {
        if ($n > 0 && db_wert('SELECT status FROM shop_syncs WHERE id = ?', [$id]) !== 'laeuft') { break; }
        $u = db_eins('SELECT * FROM shop_sync_urls WHERE sync_id = ? AND status = ? AND art IN (' . db_in($arten) . ")
                      ORDER BY FIELD(art, 'sitemap', 'liste', 'produkt'), prio, id LIMIT 1", array_merge([$id, 'offen'], $arten));
        if (!$u) { break; }
        if ($n > 0 && $pause > 0) { usleep((int) ($pause * 1e6)); }
        $n++;
        try {
            $r = $m->sync_url($u['url'], $u['art']);
            [$neu, $mitPreis] = sync_ergebnis_ablegen($id, $m, $r);
            $anzahl = count($r['produkte'] ?? []) + count($r['katalog'] ?? []);
            $leer = $anzahl === 0 && !($r['urls'] ?? []);
            db_exec('UPDATE shop_sync_urls SET status = ?, produkte = ?, meldung = ?, erledigt_at = ? WHERE id = ?',
                [$leer ? 'leer' : 'ok', $anzahl, $leer ? 'Keine Produkte und keine Links gefunden' : null, jetzt(), $u['id']]);
            db_exec('UPDATE shop_syncs SET seiten_fertig = seiten_fertig + 1, produkte_neu = produkte_neu + ?, produkte_preis = produkte_preis + ?, schritt_at = ? WHERE id = ?',
                [$neu, $mitPreis, jetzt(), $id]);
            $log("{$m->code()} {$u['art']} {$u['url']}: {$anzahl} Produkte, " . count($r['urls'] ?? []) . ' Links');
        } catch (ShopGesperrt $e) {
            db_exec('UPDATE shop_sync_urls SET status = ?, meldung = ?, erledigt_at = ? WHERE id = ?', ['gesperrt', mb_substr($e->getMessage(), 0, 500), jetzt(), $u['id']]);
            db_exec("UPDATE shop_syncs SET status = 'gesperrt', meldung = ?, beendet_at = ?, schritt_at = ? WHERE id = ?",
                [mb_substr($e->getMessage() . ($m->browser_start() || $m->hat_sammler() ? '. Gesperrt ist der Server von Riko, nicht dein Browser: weiter mit dem Lesezeichen.' : ''), 0, 1000), jetzt(), jetzt(), $id]);
            $log("{$m->code()} gesperrt: " . $e->getMessage());
            return ['seiten' => $n, 'status' => 'gesperrt', 'meldung' => $e->getMessage()];
        } catch (Throwable $e) {
            db_exec('UPDATE shop_sync_urls SET status = ?, meldung = ?, erledigt_at = ? WHERE id = ?', ['fehler', mb_substr($e->getMessage(), 0, 500), jetzt(), $u['id']]);
            db_exec('UPDATE shop_syncs SET seiten_fertig = seiten_fertig + 1, seiten_fehler = seiten_fehler + 1, schritt_at = ? WHERE id = ?', [jetzt(), $id]);
            $log("{$m->code()} Fehler {$u['url']}: " . $e->getMessage());
        }
    }
    $status = sync_abschliessen_wenn_fertig($id);
    return ['seiten' => $n, 'status' => $status, 'meldung' => null];
}

/** Ergebnis einer Seite speichern -> [neue Produkte, Produkte mit Preis] */
function sync_ergebnis_ablegen(int $syncId, ShopModul $m, array $r): array
{
    return db_transaktion(static function () use ($syncId, $m, $r) {
        $neu = 0;
        $mitPreis = 0;
        foreach ($r['katalog'] ?? [] as $k) {
            if (produkt_katalog($m->code(), $k)) { $neu++; }
        }
        foreach ($r['produkte'] ?? [] as $p) {
            if (!db_wert('SELECT 1 FROM shop_produkte WHERE shop = ? AND nummer = ?', [$m->code(), $p['nummer']])) { $neu++; }
            produkt_ablegen($m->code(), $p, 'crawler');
            if ($p['preis'] !== null || !empty($p['region_preise'])) { $mitPreis++; }
        }
        foreach ($r['urls'] ?? [] as [$url, $art]) { sync_url_merken($syncId, $url, $art, $art === 'sitemap' ? 0 : $m->sync_prioritaet($url)); }
        return [$neu, $mitPreis];
    });
}

/**
 * Produkt ohne Preis in den Katalog aufnehmen (z.B. aus der Sitemap). Bestehende Produkte bleiben unveraendert.
 * -> true, wenn neu
 */
function produkt_katalog(string $shop, array $k): bool
{
    $nummer = mb_substr(trim((string) ($k['nummer'] ?? '')), 0, 60);
    $name = shop_text((string) ($k['name'] ?? ''), 250);
    if ($nummer === '' || $name === '') { return false; }
    return db_exec('INSERT IGNORE INTO shop_produkte (shop, nummer, name, url, quelle, status, created_at) VALUES (?,?,?,?,?,?,?)',
        [$shop, $nummer, $name, isset($k['url']) ? mb_substr((string) $k['url'], 0, 1000) : null, 'sync', 'neu', jetzt()]) === 1;
}

/** Sync beenden, wenn nichts mehr offen ist. -> aktueller Status */
function sync_abschliessen_wenn_fertig(int $id): string
{
    $s = db_eins('SELECT * FROM shop_syncs WHERE id = ?', [$id]);
    if (!$s || $s['status'] !== 'laeuft') { return $s['status'] ?? 'weg'; }
    if (db_wert('SELECT 1 FROM shop_sync_urls WHERE sync_id = ? AND status = ? LIMIT 1', [$id, 'offen'])) { return 'laeuft'; }
    $listen = 0;
    if ($s['modus'] === 'server') {
        // Kategorieseiten mit Produkten -> taegliche Preisaktualisierung
        foreach (db_alle("SELECT url, produkte FROM shop_sync_urls WHERE sync_id = ? AND art = 'liste' AND status = 'ok' AND produkte > 0", [$id]) as $u) {
            if (!db_wert('SELECT 1 FROM shop_listen WHERE shop = ? AND url = ?', [$s['shop'], $u['url']])) {
                db_exec('INSERT INTO shop_listen (shop, url, name, quelle, aktiv, status, produkte, geprueft_at, created_at) VALUES (?,?,?,?,1,?,?,?,?)',
                    [$s['shop'], $u['url'], liste_name_aus_url($u['url']), 'sync', 'ok', $u['produkte'], jetzt(), jetzt()]);
                $listen++;
            }
        }
    }
    $zugeordnet = auto_zuordnen();
    $meldung = sprintf('Fertig: %d Seiten, %d neue Produkte, %d Preise%s%s.', $s['seiten_fertig'], $s['produkte_neu'], $s['produkte_preis'],
        $listen ? ", {$listen} Kategorien für die tägliche Aktualisierung" : '', $zugeordnet ? ", {$zugeordnet} neue Zuordnungen" : '');
    db_exec("UPDATE shop_syncs SET status = 'fertig', beendet_at = ?, meldung = ? WHERE id = ?", [jetzt(), $meldung, $id]);
    return 'fertig';
}

function liste_name_aus_url(string $url): string
{
    $pfad = (string) parse_url($url, PHP_URL_PATH);
    $teile = array_values(array_filter(explode('/', $pfad), static fn ($t) => $t !== '' && !preg_match('/^(\d+|[a-z]_?\d+|de|fr|it|en|k|c|category|produkte)$/i', $t)));
    $name = $teile ? ucfirst(str_replace('-', ' ', urldecode(end($teile)))) : $url;
    if (preg_match('/[?&]page=(\d+)/', $url, $m)) { $name .= ' (Seite ' . $m[1] . ')'; }
    elseif (preg_match('/[?&]currentPage=(\d+)/', $url, $m)) { $name .= ' (Seite ' . ((int) $m[1] + 1) . ')'; } // zaehlt ab 0
    elseif (preg_match('/[?&]from=(\d+)/', $url, $m) && $m[1] !== '0') { $name .= ' (ab Produkt ' . ((int) $m[1] + 1) . ')'; } // Migros-Schnittstelle
    return mb_substr(trim($name), 0, 200);
}

/** Status fuer den Admin-Bereich: neuester Sync, Zaehler der Warteschlange, naechste Browser-Seiten */
function sync_status(string $shop): array
{
    $s = sync_neuester($shop);
    $erg = ['sync' => sync_zeile($s), 'zaehler' => null, 'naechste' => [], 'fehler' => []];
    if (!$s) { return $erg; }
    $id = (int) $s['id'];
    $arten = sync_server_arten($s['modus']);
    $z = ['total' => 0, 'offen' => 0, 'server_offen' => 0, 'browser_offen' => 0, 'ok' => 0, 'leer' => 0, 'fehler' => 0, 'uebersprungen' => 0, 'gesperrt' => 0];
    foreach (db_alle('SELECT art, status, COUNT(*) AS n FROM shop_sync_urls WHERE sync_id = ? GROUP BY art, status', [$id]) as $r) {
        $n = (int) $r['n'];
        $z['total'] += $n;
        $z[$r['status']] = ($z[$r['status']] ?? 0) + $n;
        if ($r['status'] === 'offen') { $z[in_array($r['art'], $arten, true) ? 'server_offen' : 'browser_offen'] += $n; }
    }
    $erg['zaehler'] = $z;
    if ($s['modus'] === 'browser') {
        $erg['naechste'] = array_map(static fn ($u) => ['id' => (int) $u['id'], 'url' => $u['url'], 'name' => liste_name_aus_url($u['url'])],
            db_alle("SELECT id, url FROM shop_sync_urls WHERE sync_id = ? AND status = 'offen' AND art = 'liste' ORDER BY prio, id LIMIT 30", [$id]));
    }
    $erg['fehler'] = array_map(static fn ($u) => ['url' => $u['url'], 'status' => $u['status'], 'meldung' => $u['meldung'], 'at' => $u['erledigt_at']],
        db_alle("SELECT url, status, meldung, erledigt_at FROM shop_sync_urls WHERE sync_id = ? AND status IN ('fehler','gesperrt') ORDER BY erledigt_at DESC LIMIT 10", [$id]));
    return $erg;
}

/** Warteschlange durchsehen (Admin) */
function sync_urls(string $shop, ?string $status, int $limit = 200): array
{
    $s = sync_neuester($shop);
    if (!$s) { return []; }
    $p = [(int) $s['id']];
    $w = '';
    if ($status) { $w = ' AND status = ?'; $p[] = $status; }
    return array_map(static fn ($u) => ['id' => (int) $u['id'], 'url' => $u['url'], 'art' => $u['art'], 'status' => $u['status'], 'produkte' => (int) $u['produkte'], 'meldung' => $u['meldung'], 'at' => $u['erledigt_at']],
        db_alle('SELECT * FROM shop_sync_urls WHERE sync_id = ?' . $w . " ORDER BY status = 'offen' DESC, prio, id LIMIT " . max(1, min(1000, $limit)), $p));
}

function sync_url_ueberspringen(int $urlId): void
{
    $u = db_eins('SELECT * FROM shop_sync_urls WHERE id = ?', [$urlId]);
    if (!$u) { throw new AppFehler('Seite nicht gefunden', 404); }
    db_exec("UPDATE shop_sync_urls SET status = 'uebersprungen', erledigt_at = ? WHERE id = ? AND status = 'offen'", [jetzt(), $urlId]);
    sync_abschliessen_wenn_fertig((int) $u['sync_id']);
}

/**
 * Browser-Import waehrend eines Browser-Syncs: Seite als erledigt markieren, gefundene Kategorie-Links
 * in die Warteschlange, naechste offene Seite liefern. -> null (kein Browser-Sync) | {id, fertig, offen, weiter}
 */
/**
 * Eine Seite des Browser-Syncs ist gelesen (Lesezeichen). $maxPrio: nur Seiten bis zu dieser Prioritaet vorschlagen
 * (0 = Lebensmittel). $fehler: die Seite liess sich im Browser nicht lesen.
 * -> {id, status, fertig, offen, weiter, lesen: fetch|rahmen, pause} | null (kein Browser-Sync)
 */
function sync_browser_seite(ShopModul $m, string $url, array $links, int $anzahl, int $neu, int $mitPreis, int $maxPrio = 9, ?string $fehler = null): ?array
{
    $s = sync_laufend($m->code());
    if (!$s || $s['modus'] !== 'browser') { return null; }
    $id = (int) $s['id'];
    $url = sync_url_normal($url);
    $hash = sha1($url);
    $status = $fehler !== null ? 'fehler' : ($anzahl ? 'ok' : 'leer');
    $meldung = $fehler !== null ? mb_substr($fehler, 0, 250) : null;
    db_transaktion(static function () use ($id, $m, $url, $hash, $links, $anzahl, $neu, $mitPreis, $status, $meldung, $fehler) {
        if (!db_exec("UPDATE shop_sync_urls SET status = ?, produkte = ?, meldung = ?, erledigt_at = ? WHERE sync_id = ? AND url_hash = ?", [$status, $anzahl, $meldung, jetzt(), $id, $hash])) {
            db_exec('INSERT IGNORE INTO shop_sync_urls (sync_id, url, url_hash, art, prio, status, produkte, meldung, erledigt_at) VALUES (?,?,?,?,?,?,?,?,?)',
                [$id, mb_substr($url, 0, 1000), $hash, 'liste', $m->sync_prioritaet($url), $status, $anzahl, $meldung, jetzt()]);
        }
        foreach (array_slice($links, 0, 2000) as $l) {
            if (is_string($l) && $m->browser_url_erlaubt($l)) { sync_url_merken($id, $l, 'liste', $m->sync_prioritaet($l)); }
        }
        db_exec('UPDATE shop_syncs SET seiten_fertig = seiten_fertig + ?, seiten_fehler = seiten_fehler + ?, produkte_neu = produkte_neu + ?, produkte_preis = produkte_preis + ?, schritt_at = ? WHERE id = ?',
            [$fehler === null ? 1 : 0, $fehler === null ? 0 : 1, $neu, $mitPreis, jetzt(), $id]);
    });
    $status = sync_abschliessen_wenn_fertig($id);
    $weiter = db_eins("SELECT id, url FROM shop_sync_urls WHERE sync_id = ? AND status = 'offen' AND art = 'liste' AND prio <= ? ORDER BY prio, id LIMIT 1", [$id, max(0, min(9, $maxPrio))]);
    $z = db_eins("SELECT SUM(status <> 'offen') AS fertig, SUM(status = 'offen') AS offen FROM shop_sync_urls WHERE sync_id = ?", [$id]);
    return ['id' => $id, 'status' => $status, 'fertig' => (int) $z['fertig'], 'offen' => (int) $z['offen'], 'weiter' => $weiter['url'] ?? null,
        'lesen' => $m->browser_lesen(), 'pause' => max(2.0, (float) shop_einstellung($m->code())['pause'])];
}
