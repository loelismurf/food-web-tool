<?php
/**
 * Preise: Laden-Module, lokaler Produktspeicher, taegliche Aktualisierung, Browser-Import,
 * Harmonisierung (Artikel <-> Produkte der Laeden).
 *
 * Alles laeuft gegen den lokalen Speicher (shop_produkte, shop_preise). Nur preise_aktualisieren()
 * und produkt_neu_abrufen() greifen auf die Laeden zu.
 */

declare(strict_types=1);

require_once __DIR__ . '/shops/basis.php';

/** Reihenfolge = Anzeige. Neues Modul: Datei in includes/shops/ anlegen und hier eintragen. */
const SHOP_MODULE = ['coop', 'migros', 'aldi', 'eigen'];

// ------------------------------------------------------------------ Module
/** @return ShopModul[] code => Modul */
function shop_module(): array
{
    static $module = null;
    if ($module === null) {
        $module = [];
        foreach (SHOP_MODULE as $code) { $module[$code] = require __DIR__ . '/shops/' . $code . '.php'; }
    }
    return $module;
}

function shop_modul(string $code): ShopModul
{
    $m = shop_module()[$code] ?? null;
    if (!$m) { throw new AppFehler('Unbekannter Laden «' . $code . '»'); }
    return $m;
}

// ------------------------------------------------------------------ Regionen (Migros-Genossenschaften)
/** Gueltige Region fuer Vereine/Plaene oder null (leer = erben). Wirft AppFehler bei unbekanntem Code. */
function migros_region_pruefen($wert): ?string
{
    $wert = is_string($wert) ? strtolower(trim($wert)) : '';
    if ($wert === '') { return null; }
    if (!array_key_exists($wert, shop_modul('migros')->regionen())) { throw new AppFehler('Unbekannte Migros-Region «' . mb_substr($wert, 0, 20) . '»'); }
    return $wert;
}

/** Regionen, die Vereine oder Plaene gewaehlt haben (der Crawler liest sie zusaetzlich zur Standard-Region) */
function migros_regionen_in_gebrauch(): array
{
    $r = array_column(db_alle('SELECT migros_region AS r FROM organisationen WHERE migros_region IS NOT NULL
                               UNION SELECT migros_region FROM plaene WHERE migros_region IS NOT NULL'), 'r');
    sort($r);
    return $r;
}

/**
 * Neu gewaehlte Region: Gibt es noch keine Preise dafuer, werden die Migros-Listen sofort faellig,
 * damit der naechste Lauf (Cron) die Region mitliest und nicht erst nach 20 h.
 */
function migros_region_vormerken(string $region): void
{
    if ($region === shop_modul('migros')->standard_region()) { return; }
    if (db_wert('SELECT 1 FROM shop_preise_region WHERE region = ? LIMIT 1', [$region])) { return; }
    db_exec("UPDATE shop_listen SET geprueft_at = NULL WHERE shop = 'migros' AND aktiv = 1");
}

/** Region eines Plans: Plan ?? Verein ?? Standard */
function plan_migros_region(array $plan): string
{
    $r = $plan['migros_region'] ?? null;
    if (!$r && !empty($plan['org_id'])) { $r = db_wert('SELECT migros_region FROM organisationen WHERE id = ?', [$plan['org_id']]); }
    $regionen = shop_modul('migros')->regionen();
    return $r && isset($regionen[$r]) ? $r : (string) shop_modul('migros')->standard_region();
}

/**
 * Laeden, in denen ein Plan einkauft (plaene.laeden). Eingabe: Liste von Codes oder null = alle Laeden.
 * 'eigen' (von Hand erfasste Preise) gilt immer und wird nicht gespeichert. -> Codes in SHOP_MODULE-Reihenfolge | null
 */
function laeden_pruefen($wert): ?array
{
    if ($wert === null) { return null; }
    if (!is_array($wert)) { throw new AppFehler('Läden ungültig'); }
    $codes = [];
    foreach ($wert as $c) {
        $c = trim((string) $c);
        if ($c === '' || $c === 'eigen') { continue; }
        shop_modul($c);
        $codes[$c] = true;
    }
    return array_values(array_filter(SHOP_MODULE, static fn ($c) => isset($codes[$c])));
}

/** Auswahl eines Plans ohne 'eigen' (Anzeige/Einstellungen): null = alle Laeden */
function plan_laeden_auswahl(array $plan): ?array
{
    $wert = $plan['laeden'] ?? null;
    if ($wert === null) { return null; }
    $set = array_flip(array_filter(explode(',', (string) $wert)));
    return array_values(array_filter(SHOP_MODULE, static fn ($c) => $c !== 'eigen' && isset($set[$c])));
}

/** Erlaubte Laeden eines Plans inkl. 'eigen' (Filter fuer Produkte): null = alle Laeden */
function plan_laeden(array $plan): ?array
{
    $a = plan_laeden_auswahl($plan);
    return $a === null ? null : array_merge($a, ['eigen']);
}

function shop_fuer_url(string $url): ?ShopModul
{
    foreach (shop_module() as $m) {
        if ($m->erkennt($url)) { return $m; }
    }
    return null;
}

/** Laeden mit Status fuer die Oberflaeche */
function shops_uebersicht(): array
{
    $zahlen = [];
    foreach (db_alle("SELECT shop, COUNT(*) AS n, SUM(preis IS NOT NULL) AS mit_preis,
                             SUM(EXISTS(SELECT 1 FROM artikel_produkte ap WHERE ap.produkt_id = p.id AND ap.art <> 'abgelehnt')) AS zugeordnet,
                             MAX(preis_at) AS letzter_preis
                      FROM shop_produkte p GROUP BY shop") as $z) {
        $zahlen[$z['shop']] = $z;
    }
    $erg = [];
    foreach (shop_module() as $code => $m) {
        // Laeden mit Sammler (ohne Server-Abruf): letzter Sammler-Lauf, sonst letzter Crawler-Lauf
        $lauf = $m->hat_sammler() && $m->sync_modus() !== 'server'
            ? db_eins("SELECT * FROM shop_laeufe WHERE shop = ? AND art = 'browser' AND meldung LIKE 'Sortiment-Sammler%' ORDER BY id DESC LIMIT 1", [$code])
            : db_eins('SELECT * FROM shop_laeufe WHERE shop = ? AND art <> ? ORDER BY id DESC LIMIT 1', [$code, 'browser']);
        $erg[] = $m->info() + [
            'produkte' => (int) ($zahlen[$code]['n'] ?? 0),
            'mit_preis' => (int) ($zahlen[$code]['mit_preis'] ?? 0),
            'zugeordnet' => (int) ($zahlen[$code]['zugeordnet'] ?? 0),
            'letzter_preis' => $zahlen[$code]['letzter_preis'] ?? null,
            'lauf' => $lauf ? lauf_zeile($lauf) : null,
            'listen_anzahl' => (int) db_wert('SELECT COUNT(*) FROM shop_listen WHERE shop = ? AND aktiv = 1', [$code]),
            'aktiv' => shop_einstellung($code)['aktiv'],
            'sync' => sync_zeile(sync_neuester($code)),
        ];
    }
    return $erg;
}

function lauf_zeile(array $l): array
{
    return ['id' => (int) $l['id'], 'shop' => $l['shop'], 'art' => $l['art'], 'gestartet_at' => $l['gestartet_at'], 'beendet_at' => $l['beendet_at'],
        'geprueft' => (int) $l['geprueft'], 'aktualisiert' => (int) $l['aktualisiert'], 'fehler' => (int) $l['fehler'], 'status' => $l['status'], 'meldung' => $l['meldung']];
}

function liste_zeile(array $l): array
{
    return ['id' => (int) $l['id'], 'shop' => $l['shop'], 'url' => $l['url'], 'name' => $l['name'], 'quelle' => $l['quelle'] ?? 'manuell', 'aktiv' => (bool) $l['aktiv'],
        'status' => $l['status'], 'meldung' => $l['meldung'], 'produkte' => (int) $l['produkte'], 'geprueft_at' => $l['geprueft_at']];
}

// ------------------------------------------------------------------ Produkte (lokaler Speicher)
function produkt_zeile(array $p): array
{
    $m = shop_module()[$p['shop']] ?? null;
    return [
        'id' => (int) $p['id'],
        'shop' => $p['shop'],
        'shop_name' => $m ? $m->name() : $p['shop'],
        'nummer' => $p['nummer'],
        'name' => $p['name'],
        'marke' => $p['marke'],
        'url' => $p['url'] !== null && preg_match('#^https://#i', $p['url']) ? $p['url'] : null, // nie andere Schemas (javascript:) verlinken
        'packung_menge' => $p['packung_menge'] === null ? null : (float) $p['packung_menge'],
        'packung_einheit' => $p['packung_einheit'],
        'preis' => $p['preis'] === null ? null : (float) $p['preis'],
        'preis_at' => $p['preis_at'],
        'quelle' => $p['quelle'],
        'status' => $p['status'],
        'meldung' => $p['meldung'],
        'geprueft_at' => $p['geprueft_at'],
    ];
}

function produkt_laden(int $id): array
{
    $p = db_eins('SELECT * FROM shop_produkte WHERE id = ?', [$id]);
    if (!$p) { throw new AppFehler('Produkt nicht gefunden', 404); }
    return produkt_zeile($p);
}

/** $shops: nur Produkte dieser Laeden (Laeden eines Plans), null = alle */
function produkte_suchen(string $q, ?string $shop = null, int $limit = 50, bool $nurOhneZuordnung = false, ?array $shops = null): array
{
    $where = [];
    $p = [];
    if (trim($q) !== '') {
        foreach (preg_split('/\s+/u', trim($q)) as $wort) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $wort) . '%';
            $where[] = '(p.name LIKE ? OR p.marke LIKE ? OR p.nummer = ?)';
            array_push($p, $like, $like, $wort);
        }
    }
    if ($shop) { $where[] = 'p.shop = ?'; $p[] = $shop; }
    if ($shops !== null) { $where[] = 'p.shop IN (' . db_in($shops) . ')'; array_push($p, ...$shops); }
    if ($nurOhneZuordnung) { $where[] = "NOT EXISTS (SELECT 1 FROM artikel_produkte ap WHERE ap.produkt_id = p.id AND ap.art <> 'abgelehnt')"; }
    $zeilen = db_alle('SELECT p.*, (SELECT GROUP_CONCAT(a.name ORDER BY a.name SEPARATOR \', \') FROM artikel_produkte ap JOIN artikel a ON a.id = ap.artikel_id
                               WHERE ap.produkt_id = p.id AND ap.art <> \'abgelehnt\') AS artikel_namen
                       FROM shop_produkte p' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . '
                       ORDER BY p.name LIMIT ' . max(1, min(500, $limit)), $p);
    return array_map(static fn ($z) => produkt_zeile($z) + ['artikel' => $z['artikel_namen']], $zeilen);
}

/**
 * Produkt einfuegen oder aktualisieren (Schluessel shop+nummer). Leere Felder ueberschreiben nichts.
 * Mit Preis: preis_at = jetzt, Eintrag im Preisverlauf (ein Wert pro Tag).
 * Regionen (Migros): 'region_preise' [region => preis] landen in shop_preise_region. Ein Produkt nur mit
 * Regionspreisen (in der Standard-Region nicht erhaeltlich) hat preis NULL.
 */
function produkt_ablegen(string $shop, array $d, string $quelle): int
{
    $nummer = mb_substr(trim((string) ($d['nummer'] ?? '')), 0, 60);
    if ($nummer === '') { throw new AppFehler('Artikelnummer fehlt'); }
    $name = shop_text((string) ($d['name'] ?? ''), 250);
    $preis = isset($d['preis']) && $d['preis'] !== null && $d['preis'] !== '' ? round((float) $d['preis'], 2) : null;
    if ($preis !== null && ($preis <= 0 || $preis > 100000)) { throw new AppFehler('Ungültiger Preis'); }
    $einheit = in_array($d['packung_einheit'] ?? null, ['g', 'ml', 'Stk'], true) ? $d['packung_einheit'] : null;
    $menge = isset($d['packung_menge']) && $d['packung_menge'] !== null && $d['packung_menge'] !== '' ? (float) $d['packung_menge'] : null;
    if ($menge !== null && ($menge <= 0 || $menge > 10000000)) { $menge = null; }
    if ($menge === null) { $einheit = null; }
    $regionPreise = [];
    foreach ((array) ($d['region_preise'] ?? []) as $region => $rp) {
        if (is_numeric($rp) && $rp > 0 && $rp <= 100000 && preg_match('/^[a-z0-9_-]{1,10}$/', (string) $region)) { $regionPreise[(string) $region] = round((float) $rp, 2); }
    }
    $mitPreis = $preis !== null || $regionPreise;

    $alt = db_eins('SELECT id FROM shop_produkte WHERE shop = ? AND nummer = ?', [$shop, $nummer]);
    $jetzt = jetzt();
    if ($alt) {
        $id = (int) $alt['id'];
        $set = ['quelle = ?', 'geprueft_at = ?'];
        $p = [$quelle, $jetzt];
        foreach (['name' => $name !== '' ? $name : null, 'marke' => $d['marke'] ?? null, 'url' => $d['url'] ?? null, 'gtin' => $d['gtin'] ?? null, 'kategorie' => $d['kategorie'] ?? null] as $k => $v) {
            if ($v !== null && $v !== '') { $set[] = "$k = ?"; $p[] = $k === 'url' ? mb_substr((string) $v, 0, 1000) : $v; }
        }
        if ($menge !== null) { $set[] = 'packung_menge = ?'; $set[] = 'packung_einheit = ?'; array_push($p, $menge, $einheit); }
        if ($preis !== null) { $set[] = 'preis = ?'; $set[] = 'preis_at = ?'; array_push($p, $preis, $jetzt); }
        if ($mitPreis) { $set[] = "status = 'ok'"; $set[] = 'meldung = NULL'; }
        $p[] = $id;
        db_exec('UPDATE shop_produkte SET ' . implode(', ', $set) . ' WHERE id = ?', $p);
    } else {
        if ($name === '') { throw new AppFehler('Produktname fehlt'); }
        db_exec('INSERT INTO shop_produkte (shop, nummer, name, marke, url, packung_menge, packung_einheit, preis, preis_at, quelle, gtin, kategorie, status, geprueft_at, created_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$shop, $nummer, $name, $d['marke'] ?? null, isset($d['url']) ? mb_substr((string) $d['url'], 0, 1000) : null, $menge, $einheit, $preis,
             $preis !== null ? $jetzt : null, $quelle, $d['gtin'] ?? null, $d['kategorie'] ?? null, $mitPreis ? 'ok' : 'neu', $jetzt, $jetzt]);
        $id = db_id();
    }
    if ($preis !== null) {
        db_exec('INSERT INTO shop_preise (produkt_id, datum, preis, quelle) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE preis = VALUES(preis), quelle = VALUES(quelle)',
            [$id, gmdate('Y-m-d'), $preis, $quelle]);
    }
    foreach ($regionPreise as $region => $rp) {
        db_exec('INSERT INTO shop_preise_region (produkt_id, region, preis, preis_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE preis = VALUES(preis), preis_at = VALUES(preis_at)',
            [$id, $region, $rp, $jetzt]);
    }
    return $id;
}

/** Manuell erfasstes / korrigiertes Produkt (jeder Laden; «eigen» vergibt die Nummer selbst) */
function produkt_manuell_speichern(array $d): array
{
    $id = isset($d['id']) && $d['id'] ? (int) $d['id'] : null;
    $shop = (string) ($d['shop'] ?? 'eigen');
    shop_modul($shop);
    $name = text_feld($d['name'] ?? '', 250, true, 'Produktname');
    $preis = menge_feld($d['preis'] ?? null);
    $menge = menge_feld($d['packung_menge'] ?? null);
    $einheit = (string) ($d['packung_einheit'] ?? '');
    if ($menge !== null && !in_array($einheit, ['g', 'ml', 'Stk'], true)) { throw new AppFehler('Packungseinheit muss g, ml oder Stk sein'); }
    $url = text_feld($d['url'] ?? '', 1000);
    if ($url !== null && !preg_match('#^https://#i', $url)) { throw new AppFehler('Die URL muss mit https:// beginnen'); }

    if ($id) {
        $alt = produkt_laden($id);
        $nummer = $alt['nummer'];
        $shop = $alt['shop'];
    }
    // Adressen von Laeden ruft der Crawler ab: nur Adressen dieses Ladens. «Eigener Laden» wird nie abgerufen.
    if ($url !== null && shop_modul($shop)->kann_abrufen() && !shop_modul($shop)->erkennt($url)) {
        throw new AppFehler('Diese Adresse gehört nicht zu ' . shop_modul($shop)->name() . '. Für andere Läden «Eigener Laden» wählen.');
    }
    if (!$id) {
        $nummer = trim((string) ($d['nummer'] ?? ''));
        if ($nummer === '' && $url !== null) { $nummer = (string) shop_modul($shop)->nummer_aus_url($url); }
        if ($nummer === '') { $nummer = 'M' . strtoupper(bin2hex(random_bytes(5))); }
        if (db_wert('SELECT 1 FROM shop_produkte WHERE shop = ? AND nummer = ?', [$shop, $nummer])) {
            throw new AppFehler('Dieses Produkt gibt es schon (gleiche Artikelnummer)', 409);
        }
    }
    $nid = db_transaktion(static function () use ($shop, $nummer, $name, $preis, $menge, $einheit, $url, $d, $id) {
        $nid = produkt_ablegen($shop, ['nummer' => $nummer, 'name' => $name, 'marke' => text_feld($d['marke'] ?? '', 120), 'url' => $url,
            'preis' => $preis, 'packung_menge' => $menge, 'packung_einheit' => $einheit], 'manuell');
        if ($id) {
            // Name/Packung duerfen beim Korrigieren auch geleert werden
            db_exec('UPDATE shop_produkte SET name = ?, packung_menge = ?, packung_einheit = ?, url = ? WHERE id = ?', [$name, $menge, $menge === null ? null : $einheit, $url, $nid]);
        }
        return $nid;
    });
    return produkt_laden($nid);
}

function produkt_loeschen(int $id): void
{
    db_exec('DELETE FROM shop_produkte WHERE id = ?', [$id]);
}

/**
 * Produkt ueber eine Laden-URL hinzufuegen: Laden und Nummer erkennen, sofort abrufen versuchen.
 * Ist der Abruf gesperrt, wird das Produkt mit Status «gesperrt» trotzdem angelegt (Preis dann per Browser-Import oder von Hand).
 */
function produkt_aus_url(string $url, ?string $nameFallback = null): array
{
    $url = preg_replace('#^http://#i', 'https://', trim($url));
    $m = shop_fuer_url($url);
    if (!$m) { throw new AppFehler('Diese Adresse gehört zu keinem bekannten Laden (Coop, Migros, Aldi)'); }
    $nr = $m->nummer_aus_url($url);
    if ($nr === null) {
        throw new AppFehler($m->ist_liste($url) ? 'Das ist eine Listen-/Kategorieseite. Diese bitte unter «Listen» eintragen oder mit dem Lesezeichen importieren.' : 'In dieser Adresse steht keine Artikelnummer');
    }
    $vorhanden = db_eins('SELECT id FROM shop_produkte WHERE shop = ? AND nummer = ?', [$m->code(), $nr]);
    $id = $vorhanden ? (int) $vorhanden['id'] : null;
    if (!$id) {
        // Platzhaltername aus dem URL-Teil vor /p/ (Coop) bzw. dem Slug (Aldi); wird beim ersten Abruf/Import ersetzt
        $slug = preg_match('~/([^/]{4,})/p/~', $url, $x) ? $x[1] : (preg_match('~/produkt/(.+)-\d{6,}~', $url, $x) ? $x[1] : '');
        $name = $nameFallback ?: ($slug !== '' ? ucfirst(str_replace('-', ' ', $slug)) : $m->name() . ' ' . $nr);
        db_exec('INSERT INTO shop_produkte (shop, nummer, name, url, quelle, status, created_at) VALUES (?,?,?,?,?,?,?)', [$m->code(), $nr, mb_substr($name, 0, 250), mb_substr($url, 0, 1000), 'crawler', 'neu', jetzt()]);
        $id = db_id();
    }
    $erg = produkt_neu_abrufen($id);
    return $erg + ['neu' => !$vorhanden];
}

/** Ein Produkt sofort beim Laden abrufen. -> ['produkt' => ..., 'abruf' => ok|gesperrt|fehler, 'meldung'] */
function produkt_neu_abrufen(int $id): array
{
    $p = db_eins('SELECT * FROM shop_produkte WHERE id = ?', [$id]);
    if (!$p) { throw new AppFehler('Produkt nicht gefunden', 404); }
    $m = shop_modul($p['shop']);
    if (!$m->kann_abrufen()) { return ['produkt' => produkt_zeile($p), 'abruf' => 'manuell', 'meldung' => 'Preis wird von Hand gepflegt']; }
    try {
        shop_modul_bereit($m);
    } catch (Throwable $e) {
        return ['produkt' => produkt_zeile($p), 'abruf' => 'fehler', 'meldung' => 'Anmeldung beim Laden fehlgeschlagen: ' . $e->getMessage()];
    }
    [$status, $meldung] = produkt_abruf_ausfuehren($m, $p);
    return ['produkt' => produkt_laden($id), 'abruf' => $status, 'meldung' => $meldung];
}

/** -> [status, meldung]; schreibt Ergebnis in shop_produkte */
function produkt_abruf_ausfuehren(ShopModul $m, array $p): array
{
    try {
        $d = $m->produkt_abrufen($p['nummer'], $p['url'] ?: null);
        produkt_ablegen($m->code(), $d, 'crawler');
        return ['ok', null];
    } catch (ShopGesperrt $e) {
        $s = ['gesperrt', $e->getMessage()];
    } catch (ShopNichtGefunden $e) {
        $s = ['nicht_gefunden', $e->getMessage()];
    } catch (Throwable $e) {
        $s = [$e instanceof RuntimeException && str_starts_with($e->getMessage(), 'Keine Produktdaten') ? 'keine_daten' : 'fehler', mb_substr($e->getMessage(), 0, 500)];
    }
    db_exec('UPDATE shop_produkte SET status = ?, meldung = ?, geprueft_at = ? WHERE id = ?', [$s[0], $s[1], jetzt(), $p['id']]);
    return $s;
}

// ------------------------------------------------------------------ Listen (Kategorieseiten)
function liste_speichern(array $d): array
{
    $url = text_feld($d['url'] ?? '', 1000, true, 'URL');
    $m = shop_fuer_url($url);
    if (!$m) { throw new AppFehler('Diese Adresse gehört zu keinem bekannten Laden'); }
    if ($m->nummer_aus_url($url) !== null) { throw new AppFehler('Das ist eine Produktseite. Produkte bitte unter «Produkt hinzufügen» eintragen.'); }
    $name = text_feld($d['name'] ?? '', 200) ?? '';
    $id = isset($d['id']) && $d['id'] ? (int) $d['id'] : null;
    if ($id) {
        db_exec('UPDATE shop_listen SET url = ?, name = ?, aktiv = ?, shop = ? WHERE id = ?', [$url, $name, empty($d['aktiv']) ? 0 : 1, $m->code(), $id]);
    } else {
        db_exec('INSERT INTO shop_listen (shop, url, name, quelle, aktiv, created_at) VALUES (?,?,?,?,1,?)', [$m->code(), $url, $name, 'manuell', jetzt()]);
        $id = db_id();
    }
    return liste_zeile(db_eins('SELECT * FROM shop_listen WHERE id = ?', [$id]));
}

function liste_loeschen(int $id): void
{
    db_exec('DELETE FROM shop_listen WHERE id = ?', [$id]);
}

// ------------------------------------------------------------------ Taegliche Aktualisierung
/**
 * Fuer jeden Laden: aktive Listen lesen, danach zugeordnete Produkte, deren Preis aelter als 20 h ist.
 * Sperrt ein Laden, wird er fuer diesen Lauf nicht weiter abgefragt. Laeden, die im Admin-Bereich
 * ausgeschaltet sind, werden nur mit $o['shops'] (manuell) abgefragt.
 * $o: art (cron|manuell), max_sekunden, max_pro_shop, pause, shops (Codes), protokoll (callable)
 */
function preise_aktualisieren(array $o = []): array
{
    $start = microtime(true);
    $maxSek = (int) ($o['max_sekunden'] ?? 50);
    $log = $o['protokoll'] ?? static function (string $s): void {};
    $zeitUm = static fn () => microtime(true) - $start > $maxSek;
    $ergebnis = [];

    foreach (shop_module() as $code => $m) {
        if (!$m->kann_abrufen() || (isset($o['shops']) && !in_array($code, $o['shops'], true))) { continue; }
        if (!isset($o['shops']) && !shop_einstellung($code)['aktiv']) { continue; }
        $r = shop_gesperrt_ausfuehren($code, static fn () => preise_aktualisieren_laden($m, $o, $start, $maxSek, $log));
        $ergebnis[$code] = $r ?? ['geprueft' => 0, 'aktualisiert' => 0, 'fehler' => 0, 'status' => 'besetzt', 'meldung' => 'Ein Sync fragt diesen Laden gerade ab'];
        if ($zeitUm()) { break; }
    }
    $ergebnis['_zuordnung'] = ['neu' => auto_zuordnen()];
    db_exec('DELETE FROM shop_laeufe WHERE gestartet_at < ?', [gmdate('Y-m-d H:i:s', time() - 90 * 86400)]);
    return $ergebnis;
}

function preise_aktualisieren_laden(ShopModul $m, array $o, float $start, int $maxSek, callable $log): array
{
    $code = $m->code();
    $einst = shop_einstellung($code);
    $maxPro = (int) ($o['max_pro_shop'] ?? $einst['max_pro_lauf']);
    $pause = max((float) ($o['pause'] ?? $einst['pause']), $m->crawl_delay());
    $zeitUm = static fn () => microtime(true) - $start > $maxSek;
    $faellig = gmdate('Y-m-d H:i:s', time() - 20 * 3600);
    db_exec('INSERT INTO shop_laeufe (shop, art, gestartet_at, status) VALUES (?,?,?,?)', [$code, $o['art'] ?? 'cron', jetzt(), 'laeuft']);
    $laufId = db_id();
    $z = ['geprueft' => 0, 'aktualisiert' => 0, 'fehler' => 0];
    $status = 'ok';
    $meldung = null;
    $erster = true;
    $warten = static function () use (&$erster, $pause): void { if (!$erster && $pause > 0) { usleep((int) ($pause * 1e6)); } $erster = false; };

    try {
        shop_modul_bereit($m);
        // 1. Listen
        foreach (db_alle('SELECT * FROM shop_listen WHERE shop = ? AND aktiv = 1 AND (geprueft_at IS NULL OR geprueft_at < ?) ORDER BY geprueft_at', [$code, $faellig]) as $l) {
            if ($zeitUm()) { $status = 'teilweise'; break; }
            $warten();
            $z['geprueft']++;
            try {
                $produkte = $m->liste_abrufen($l['url']);
                foreach ($produkte as $p) { produkt_ablegen($code, $p, 'crawler'); }
                $z['aktualisiert'] += count($produkte);
                db_exec('UPDATE shop_listen SET status = ?, meldung = ?, produkte = ?, geprueft_at = ? WHERE id = ?',
                    [$produkte ? 'ok' : 'keine_daten', $produkte ? null : 'Keine Produkte auf der Seite gefunden', count($produkte), jetzt(), $l['id']]);
                $log("$code Liste {$l['id']}: " . count($produkte) . ' Produkte');
            } catch (ShopGesperrt $e) {
                db_exec('UPDATE shop_listen SET status = ?, meldung = ?, geprueft_at = ? WHERE id = ?', ['gesperrt', $e->getMessage(), jetzt(), $l['id']]);
                throw $e;
            } catch (Throwable $e) {
                $z['fehler']++;
                // Vom Sync gefundene Kategorie gibt es nicht mehr: nicht weiter taeglich abfragen
                $weg = $e instanceof ShopNichtGefunden && ($l['quelle'] ?? '') === 'sync';
                db_exec('UPDATE shop_listen SET status = ?, meldung = ?, geprueft_at = ?, aktiv = IF(?, 0, aktiv) WHERE id = ?',
                    [$weg ? 'nicht_gefunden' : 'fehler', mb_substr($e->getMessage(), 0, 500), jetzt(), $weg ? 1 : 0, $l['id']]);
            }
        }
        // 2. Zugeordnete Produkte mit faelligem Preis
        $faelligeProdukte = db_alle("SELECT p.* FROM shop_produkte p WHERE p.shop = ?
                AND EXISTS (SELECT 1 FROM artikel_produkte ap WHERE ap.produkt_id = p.id AND ap.art <> 'abgelehnt')
                AND (p.preis_at IS NULL OR p.preis_at < ?) AND (p.geprueft_at IS NULL OR p.geprueft_at < ?) AND p.status <> 'nicht_gefunden'
                ORDER BY p.geprueft_at IS NOT NULL, p.geprueft_at LIMIT " . max(1, $maxPro), [$code, $faellig, $faellig]);
        foreach ($faelligeProdukte as $p) {
            if ($zeitUm()) { $status = 'teilweise'; break; }
            $warten();
            $z['geprueft']++;
            [$s, $msg] = produkt_abruf_ausfuehren($m, $p);
            if ($s === 'ok') { $z['aktualisiert']++; }
            elseif ($s === 'gesperrt') { throw new ShopGesperrt((string) $msg); }
            else { $z['fehler']++; $meldung = $msg; }
            $log("$code {$p['nummer']}: $s");
        }
        if ($z['geprueft'] === 0) { $meldung = 'Nichts fällig'; }
        elseif ($z['fehler'] && !$z['aktualisiert']) { $status = 'fehler'; }
    } catch (ShopGesperrt $e) {
        $status = 'gesperrt';
        $meldung = $e->getMessage() . '. Preise bitte mit dem Lesezeichen (Browser-Import) oder von Hand aktualisieren.';
        // Alle faelligen, zugeordneten Produkte dieses Ladens kennzeichnen
        db_exec("UPDATE shop_produkte p SET status = 'gesperrt', meldung = ?, geprueft_at = ? WHERE p.shop = ? AND (p.preis_at IS NULL OR p.preis_at < ?)
                 AND EXISTS (SELECT 1 FROM artikel_produkte ap WHERE ap.produkt_id = p.id AND ap.art <> 'abgelehnt')", [mb_substr($e->getMessage(), 0, 500), jetzt(), $code, $faellig]);
        $log("$code gesperrt: " . $e->getMessage());
    } catch (Throwable $e) {
        $status = 'fehler';
        $meldung = mb_substr($e->getMessage(), 0, 1000);
    }
    if ($z['geprueft'] === 0 && $status === 'ok' && ($o['art'] ?? 'cron') === 'cron') {
        // Haeufiger Cron ohne faellige Preise: kein Eintrag im Protokoll
        db_exec('DELETE FROM shop_laeufe WHERE id = ?', [$laufId]);
        return $z + ['status' => $status, 'meldung' => $meldung];
    }
    db_exec('UPDATE shop_laeufe SET beendet_at = ?, geprueft = ?, aktualisiert = ?, fehler = ?, status = ?, meldung = ? WHERE id = ?',
        [jetzt(), $z['geprueft'], $z['aktualisiert'], $z['fehler'], $status, $meldung !== null ? mb_substr($meldung, 0, 1000) : null, $laufId]);
    return $z + ['status' => $status, 'meldung' => $meldung];
}

// ------------------------------------------------------------------ Browser-Import
/**
 * Daten vom Lesezeichen speichern. -> {shop, produkte:[...], neu, aktualisiert, zugeordnet, sync}
 * $d['l']: Links der Seite (Kategorien, Folgeseiten) fuer den Browser-Sync.
 * Laeuft fuer den Laden ein Browser-Sync, ist auch eine Seite ohne Produkte ok (z.B. Startseite mit Kategorien).
 */
function browser_import(array $d, ?int $artikelId = null): array
{
    $url = (string) ($d['url'] ?? '');
    $m = shop_fuer_url($url);
    if (!$m) { throw new AppFehler('Die Seite gehört zu keinem bekannten Laden: ' . mb_substr($url, 0, 120)); }
    $teil = !empty($d['teil']); // Teil eines Sortiment-Sammlers: kein Log, keine Zuordnung (kommt mit sammler_abschluss)
    $produkte = $m->browser_parsen($d);
    $browserSync = ($s = sync_laufend($m->code())) && $s['modus'] === 'browser';
    if (!$produkte) {
        if ($teil) { return ['shop' => $m->info(), 'neu' => 0, 'aktualisiert' => 0, 'gelesen' => 0]; }
        if (!$browserSync) { throw new AppFehler('Auf dieser Seite wurden keine Produkte mit Preis gefunden. Bitte eine Produkt- oder Kategorieseite öffnen und warten, bis die Preise sichtbar sind.'); }
    }
    if (count($produkte) > 1000) { $produkte = array_slice($produkte, 0, 1000); }
    $ids = [];
    $neu = 0;
    db_transaktion(static function () use ($m, $produkte, $teil, &$ids, &$neu) {
        foreach ($produkte as $p) {
            if (!db_wert('SELECT 1 FROM shop_produkte WHERE shop = ? AND nummer = ?', [$m->code(), $p['nummer']])) { $neu++; }
            $ids[] = produkt_ablegen($m->code(), $p, 'browser');
        }
        if ($produkte && !$teil) {
            db_exec('INSERT INTO shop_laeufe (shop, art, gestartet_at, beendet_at, geprueft, aktualisiert, status, meldung) VALUES (?,?,?,?,?,?,?,?)',
                [$m->code(), 'browser', jetzt(), jetzt(), count($produkte), count($produkte), 'ok', 'Browser-Import']);
        }
    });
    if ($teil) {
        return ['shop' => $m->info(), 'neu' => $neu, 'aktualisiert' => count($ids) - $neu, 'gelesen' => count($ids)];
    }
    if ($artikelId && count($ids) === 1) { zuordnung_setzen($artikelId, $ids[0], 'manuell'); }
    $links = array_values(array_filter((array) ($d['l'] ?? []), 'is_string'));
    $mitPreis = count(array_filter($produkte, static fn ($p) => $p['preis'] !== null));
    $fehler = isset($d['fehler']) && is_string($d['fehler']) && $d['fehler'] !== '' ? $d['fehler'] : null;
    $sync = sync_browser_seite($m, $url, $links, count($produkte), $neu, $mitPreis, (int) ($d['max_prio'] ?? 9), $fehler);
    $zugeordnet = $produkte ? auto_zuordnen() : 0;
    return [
        'shop' => $m->info(),
        'produkte' => array_map('produkt_laden', $ids),
        'neu' => $neu,
        'aktualisiert' => count($ids) - $neu,
        'zugeordnet' => $zugeordnet,
        'sync' => $sync,
    ];
}

/**
 * Abschluss eines Sortiment-Sammlers (Lesezeichen «Sortiment → Riko»): ein Eintrag im Log, dann automatisch zuordnen.
 * $z: {shop, gestartet (ISO), seiten, gelesen, neu, aktualisiert, abgebrochen?, meldung?}
 */
function sammler_abschluss(array $z): array
{
    $m = shop_modul((string) ($z['shop'] ?? ''));
    $zahl = static fn ($k) => max(0, min(1000000, (int) ($z[$k] ?? 0)));
    $start = strtotime((string) ($z['gestartet'] ?? '')) ?: time();
    $status = !empty($z['abgebrochen']) ? 'teilweise' : 'ok';
    $meldung = 'Sortiment-Sammler: ' . $zahl('seiten') . ' Seiten, ' . $zahl('neu') . ' neu' . (!empty($z['meldung']) ? ' – ' . shop_text((string) $z['meldung'], 300) : '');
    db_exec('INSERT INTO shop_laeufe (shop, art, gestartet_at, beendet_at, geprueft, aktualisiert, status, meldung) VALUES (?,?,?,?,?,?,?,?)',
        [$m->code(), 'browser', gmdate('Y-m-d H:i:s', $start), jetzt(), $zahl('gelesen'), $zahl('gelesen'), $status, mb_substr($meldung, 0, 500)]);
    return ['zugeordnet' => auto_zuordnen()];
}

// ------------------------------------------------------------------ Harmonisierung
/** Woerter ohne Aussage fuer den Abgleich (Marken, Label, Fuellwoerter) */
const HARMONIE_STOPP = [
    'bio', 'fairtrade', 'ca', 'm', 'classic', 'budget', 'naturaplan', 'prix', 'garantie', 'qualite', 'qualité', 'coop', 'migros', 'aldi', 'suisse',
    'betty', 'bossi', 'karma', 'panetteria', 'nature', 'suisse', 'swiss', 'schweizer', 'schweiz', 'ch', 'de', 'la', 'le', 'les', 'du', 'und', 'mit', 'im', 'in', 'aus', 'fuer', 'für',
    'the', 'and', 'daily', 'selection', 'sélection', 'fine', 'food', 'alnatura', 'demeter', 'knospe', 'ip', 'gourmet', 'premium', 'xxl', 'mini', 'maxi', 'pack', 'multipack',
    'retail', 'denner', 'excellence', 'happy', 'harvest', 'farmer', 'farming', 'milfina', 'cucina', 'nobile', 'golden', 'bridge', 'wonnemeyer', 'gartenkrone', 'aro', 'anna', 'annas', 'best',
    'stk', 'stück', 'stueck', 'g', 'kg', 'ml', 'l', 'dl', 'cl', 'liter', 'x', 'neu', 'aktion',
];

function harmonie_normal(string $s): string
{
    $s = mb_strtolower($s);
    $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'â' => 'a', 'ç' => 'c', 'ô' => 'o', 'î' => 'i', 'ß' => 'ss', '’' => '', "'" => '']);
    $s = preg_replace('/\d+([.,]\d+)?\s*(x\s*\d+([.,]\d+)?)?\s*(kg|g|mg|ml|cl|dl|l|liter|stk|stueck|st)?\b/u', ' ', $s);
    return trim(preg_replace('/[^a-z]+/', ' ', $s));
}

function harmonie_stamm(string $w): string
{
    foreach (['chen', 'en', 'er', 'n', 'e', 's'] as $endung) {
        if (strlen($w) > strlen($endung) + 3 && str_ends_with($w, $endung)) { return substr($w, 0, -strlen($endung)); }
    }
    return $w;
}

/** -> Liste von Wortstaemmen ($mitStopp: auch Stoppwoerter, fuer zerlegte Komposita) */
function harmonie_woerter(string $name, bool $mitStopp = false): array
{
    static $stopp = null;
    $stopp ??= array_flip(array_map('harmonie_normal', HARMONIE_STOPP));
    $erg = [];
    foreach (explode(' ', harmonie_normal($name)) as $w) {
        if (strlen($w) < 2 || (!$mitStopp && isset($stopp[$w]))) { continue; }
        $erg[] = harmonie_stamm($w);
    }
    return array_values(array_unique($erg));
}

/**
 * Wie gut passt ein Produktname zum Artikelnamen? 0..1
 * Jedes Wort des Artikels muss im Produkt vorkommen (genau, oder als Ende eines zusammengesetzten Worts:
 * «Zopf» in «Butterzopf»; am Wortanfang zaehlt es nur schwach). Je weniger Zusatzwoerter das Produkt hat, desto besser.
 * Ein zusammengesetztes Artikelwort zaehlt fast voll, wenn das Produkt beide Teile getrennt fuehrt
 * («Naturejoghurt» = «Joghurt Nature»); $produktAlle sind dafuer die Woerter des Produkts samt Stoppwoertern.
 */
function harmonie_punkte(array $artikelWoerter, array $produktWoerter, array $produktAlle = []): float
{
    if (!$artikelWoerter || !$produktWoerter) { return 0.0; }
    $summe = 0.0;
    foreach ($artikelWoerter as $a) {
        $best = 0.0;
        foreach ($produktWoerter as $p) {
            if ($p === $a) { $best = 1.0; break; }
            // Deutsches Kompositum: der Kern steht hinten («Butterzopf» ist ein Zopf, «Milchschokolade» keine Milch)
            if (strlen($a) >= 4 && str_ends_with($p, $a)) { $best = max($best, 0.85); }
            elseif (strlen($a) >= 4 && str_starts_with($p, $a)) { $best = max($best, 0.35); }
            elseif (strlen($p) >= 4 && str_ends_with($a, $p)) {
                // Artikel «Naturejoghurt», Produkt «Joghurt Nature»: steht der vordere Teil auch im Produkt, ist es dasselbe
                $rest = substr($a, 0, -strlen($p));
                $best = max($best, strlen($rest) >= 3 && array_intersect([$rest, harmonie_stamm($rest)], $produktAlle) ? 0.95 : 0.3);
            }
        }
        if ($best === 0.0) { return 0.0; }
        $summe += $best;
    }
    $treffer = $summe / count($artikelWoerter);
    $genauigkeit = sqrt(count($artikelWoerter) / max(count($artikelWoerter), count($produktWoerter)));
    return round($treffer * (0.55 + 0.45 * $genauigkeit), 3);
}

const HARMONIE_SCHWELLE = 0.6;

/**
 * Punkte fuer einen Produktnamen. Was nach «mit», «und», «an» … steht, beschreibt nur eine Zutat
 * («Grittibänz mit Hagelzucker» ist kein Zucker): Treffer dort zaehlen halb und bleiben unter der Schwelle.
 */
function harmonie_produkt_punkte(array $artikelWoerter, string $produktName): float
{
    $teile = preg_split('/\s+(?:mit|und|an|auf|in|nach|avec|et|&)\s+/iu', $produktName, 2);
    $kopf = harmonie_punkte($artikelWoerter, harmonie_woerter($teile[0]), harmonie_woerter($teile[0], true));
    if (count($teile) === 1) { return $kopf; }
    return max($kopf, round(harmonie_punkte($artikelWoerter, harmonie_woerter($produktName), harmonie_woerter($produktName, true)) * 0.5, 3));
}

/** Kandidaten fuer einen Artikel: [{produkt..., punkte}] absteigend */
function harmonie_kandidaten(string $artikelName, ?string $shop = null, int $limit = 10, ?string $suchtext = null, ?array $shops = null): array
{
    $woerter = harmonie_woerter($suchtext ?? $artikelName);
    if (!$woerter) { return []; }
    // Vorfilter in SQL ueber das laengste Wort (Stamm, ohne Umlaute -> beide Schreibweisen)
    usort($woerter, static fn ($a, $b) => strlen($b) <=> strlen($a));
    $kern = substr($woerter[0], 0, max(3, min(6, strlen($woerter[0]))));
    $kerne = [$kern];
    // Kompositum im Artikel («Naturjoghurt»): das Produkt fuehrt den hinteren Teil oft als eigenes Wort («Joghurt Nature»)
    if (strlen($woerter[0]) > 8) { $kerne[] = substr($woerter[0], -6); }
    $varianten = [];
    foreach ($kerne as $k) { array_push($varianten, $k, strtr($k, ['ae' => 'ä', 'oe' => 'ö', 'ue' => 'ü'])); }
    $varianten = array_values(array_unique($varianten));
    $where = implode(' OR ', array_fill(0, count($varianten), 'name LIKE ?'));
    $p = array_map(static fn ($v) => '%' . $v . '%', $varianten);
    if ($shop) { $p[] = $shop; }
    if ($shops !== null) { array_push($p, ...$shops); }
    $zeilen = db_alle("SELECT * FROM shop_produkte WHERE ($where)" . ($shop ? ' AND shop = ?' : '') . ($shops !== null ? ' AND shop IN (' . db_in($shops) . ')' : '') . ' LIMIT 2000', $p);
    $erg = [];
    foreach ($zeilen as $z) {
        $punkte = harmonie_produkt_punkte($woerter, $z['name']);
        if ($punkte > 0) { $erg[] = produkt_zeile($z) + ['punkte' => $punkte]; }
    }
    // gleich gute Treffer: mit Preis vor ohne, dann der guenstigere pro Basiseinheit
    $proEinheit = static fn ($z) => $z['preis'] !== null && $z['packung_menge'] > 0 ? $z['preis'] / $z['packung_menge'] : INF;
    usort($erg, static fn ($a, $b) => [$b['punkte'], $a['preis'] === null ? 1 : 0, $proEinheit($a)] <=> [$a['punkte'], $b['preis'] === null ? 1 : 0, $proEinheit($b)]);
    return array_slice($erg, 0, $limit);
}

/**
 * Automatischer Abgleich: fuer jeden Artikel (oder nur $artikelId) und jeden Laden ohne Zuordnung
 * das beste Produkt ueber der Schwelle zuordnen (art=auto). Abgelehnte Paare werden nie neu gesetzt.
 * -> Anzahl neuer Zuordnungen
 */
function auto_zuordnen(?int $artikelId = null): int
{
    $artikel = $artikelId ? db_alle('SELECT id, name FROM artikel WHERE id = ?', [$artikelId]) : db_alle('SELECT id, name FROM artikel');
    if (!$artikel || !db_wert('SELECT 1 FROM shop_produkte LIMIT 1')) { return 0; }
    $vorhanden = [];
    foreach (db_alle('SELECT ap.artikel_id, ap.produkt_id, ap.art, p.shop FROM artikel_produkte ap JOIN shop_produkte p ON p.id = ap.produkt_id') as $z) {
        if ($z['art'] === 'abgelehnt') { $vorhanden['x'][$z['artikel_id']][$z['produkt_id']] = true; }
        else { $vorhanden['s'][$z['artikel_id']][$z['shop']] = true; }
    }
    $neu = 0;
    foreach ($artikel as $a) {
        $aid = (int) $a['id'];
        $kandidaten = harmonie_kandidaten($a['name'], null, 200);
        $proShop = [];
        foreach ($kandidaten as $k) {
            if ($k['punkte'] < HARMONIE_SCHWELLE || isset($vorhanden['s'][$aid][$k['shop']]) || isset($vorhanden['x'][$aid][$k['id']]) || isset($proShop[$k['shop']])) { continue; }
            $proShop[$k['shop']] = $k;
        }
        foreach ($proShop as $shop => $k) {
            db_exec('INSERT IGNORE INTO artikel_produkte (artikel_id, produkt_id, art, punkte, created_at) VALUES (?,?,?,?,?)', [$aid, $k['id'], 'auto', $k['punkte'], jetzt()]);
            $neu++;
        }
    }
    return $neu;
}

/**
 * Zuordnungen eines Artikels + Vorschlaege pro Laden.
 * $shops: nur diese Laeden zeigen (Laeden eines Plans); 'andere' zaehlt die ausgeblendeten Zuordnungen.
 */
function artikel_zuordnung(int $artikelId, ?string $suchtext = null, ?array $shops = null): array
{
    $a = db_eins('SELECT * FROM artikel WHERE id = ?', [$artikelId]);
    if (!$a) { throw new AppFehler('Artikel nicht gefunden', 404); }
    $zuordnungen = array_map(static fn ($z) => produkt_zeile($z) + ['art' => $z['art'], 'bevorzugt' => (bool) $z['bevorzugt'], 'punkte' => $z['punkte'] === null ? null : (float) $z['punkte']],
        db_alle('SELECT p.*, ap.art, ap.bevorzugt, ap.punkte FROM artikel_produkte ap JOIN shop_produkte p ON p.id = ap.produkt_id WHERE ap.artikel_id = ? ORDER BY FIELD(p.shop, ' . db_in(SHOP_MODULE) . '), ap.bevorzugt DESC, p.name',
            array_merge([$artikelId], SHOP_MODULE)));
    $vergeben = array_column($zuordnungen, 'id');
    $vorschlaege = array_values(array_filter(harmonie_kandidaten($a['name'], null, 30, $suchtext, $shops), static fn ($k) => !in_array($k['id'], $vergeben, true)));
    $andere = 0;
    if ($shops !== null) {
        $andere = count(array_filter($zuordnungen, static fn ($z) => $z['art'] !== 'abgelehnt' && !in_array($z['shop'], $shops, true)));
        $zuordnungen = array_values(array_filter($zuordnungen, static fn ($z) => in_array($z['shop'], $shops, true)));
    }
    return [
        'laeden' => $shops,
        'andere' => $andere,
        'artikel' => artikel_zeile($a) + ['g_pro_stk' => $a['g_pro_stk'] === null ? null : (float) $a['g_pro_stk']],
        'zuordnungen' => array_values(array_filter($zuordnungen, static fn ($z) => $z['art'] !== 'abgelehnt')),
        'abgelehnt' => array_values(array_filter($zuordnungen, static fn ($z) => $z['art'] === 'abgelehnt')),
        'vorschlaege' => $vorschlaege,
    ];
}

/** art: manuell | abgelehnt | (entfernen -> loeschen) */
function zuordnung_setzen(int $artikelId, int $produktId, string $art, bool $bevorzugt = false): void
{
    if (!db_wert('SELECT 1 FROM artikel WHERE id = ?', [$artikelId])) { throw new AppFehler('Artikel nicht gefunden', 404); }
    $shop = db_wert('SELECT shop FROM shop_produkte WHERE id = ?', [$produktId]);
    if (!$shop) { throw new AppFehler('Produkt nicht gefunden', 404); }
    db_transaktion(static function () use ($artikelId, $produktId, $art, $bevorzugt, $shop) {
        if ($art === 'entfernen') {
            db_exec('DELETE FROM artikel_produkte WHERE artikel_id = ? AND produkt_id = ?', [$artikelId, $produktId]);
            return;
        }
        if (!in_array($art, ['manuell', 'abgelehnt'], true)) { throw new AppFehler('Ungültige Zuordnung'); }
        if ($bevorzugt) {
            db_exec('UPDATE artikel_produkte ap JOIN shop_produkte p ON p.id = ap.produkt_id SET ap.bevorzugt = 0 WHERE ap.artikel_id = ? AND p.shop = ?', [$artikelId, $shop]);
        }
        db_exec('INSERT INTO artikel_produkte (artikel_id, produkt_id, art, bevorzugt, created_at) VALUES (?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE art = VALUES(art), bevorzugt = VALUES(bevorzugt)', [$artikelId, $produktId, $art, $art === 'manuell' && $bevorzugt ? 1 : 0, jetzt()]);
    });
}

function artikel_g_pro_stk_setzen(int $artikelId, $wert): void
{
    $g = menge_feld($wert);
    if ($g !== null && ($g <= 0 || $g > 100000)) { throw new AppFehler('Gewicht pro Stück ungültig'); }
    db_exec('UPDATE artikel SET g_pro_stk = ? WHERE id = ?', [$g, $artikelId]);
}

/**
 * Preisstatus fuer Artikelnamen (Rezept-/Mahlzeitdialog): name => {artikel_id, zuordnungen, guenstigst: {shop, name, preis, packung}}
 * $shops: nur Produkte dieser Laeden (Mahlzeitdialog eines Plans), null = alle
 */
function artikel_preisstatus(array $namen, ?array $shops = null): array
{
    $namen = array_slice(array_values(array_unique(array_filter(array_map(static fn ($n) => trim((string) $n), $namen)))), 0, 300);
    if (!$namen) { return []; }
    $artikel = db_alle('SELECT id, name FROM artikel WHERE name IN (' . db_in($namen) . ')', $namen);
    $erg = [];
    foreach ($namen as $n) { $erg[mb_strtolower($n)] = ['artikel_id' => null, 'zuordnungen' => 0, 'produkte' => []]; }
    if (!$artikel) { return $erg; }
    $ids = array_map(static fn ($a) => (int) $a['id'], $artikel);
    $prod = [];
    foreach (db_alle("SELECT ap.artikel_id, p.* FROM artikel_produkte ap JOIN shop_produkte p ON p.id = ap.produkt_id
                      WHERE ap.art <> 'abgelehnt' AND ap.artikel_id IN (" . db_in($ids) . ')'
                      . ($shops !== null ? ' AND p.shop IN (' . db_in($shops) . ')' : '') . ' ORDER BY p.preis IS NULL, p.preis', array_merge($ids, $shops ?? [])) as $z) {
        $prod[(int) $z['artikel_id']][] = produkt_zeile($z);
    }
    foreach ($artikel as $a) {
        $p = $prod[(int) $a['id']] ?? [];
        $erg[mb_strtolower($a['name'])] = ['artikel_id' => (int) $a['id'], 'zuordnungen' => count($p), 'mit_preis' => count(array_filter($p, static fn ($x) => $x['preis'] !== null)), 'produkte' => $p];
    }
    return $erg;
}

/** Artikel ohne Zuordnung (fuer die Uebersicht), meistverwendete zuerst */
function artikel_ohne_zuordnung(int $limit = 200): array
{
    return array_map(static fn ($a) => ['id' => (int) $a['id'], 'name' => $a['name'], 'einheit' => $a['einheit'], 'abteilung' => $a['abteilung'], 'verwendet' => (int) $a['verwendet']],
        db_alle("SELECT a.*, (SELECT COUNT(*) FROM rezept_zutaten rz WHERE rz.artikel_id = a.id) + (SELECT COUNT(*) FROM mahlzeit_artikel ma WHERE ma.artikel_id = a.id) + (SELECT COUNT(*) FROM mahlzeit_rezept_zutaten mrz WHERE mrz.artikel_id = a.id) AS verwendet
                 FROM artikel a WHERE NOT EXISTS (SELECT 1 FROM artikel_produkte ap WHERE ap.artikel_id = a.id AND ap.art <> 'abgelehnt')
                 ORDER BY verwendet DESC, a.name LIMIT " . max(1, min(1000, $limit))));
}

function preisverlauf(int $produktId): array
{
    return array_map(static fn ($z) => ['datum' => $z['datum'], 'preis' => (float) $z['preis'], 'quelle' => $z['quelle']],
        db_alle('SELECT datum, preis, quelle FROM shop_preise WHERE produkt_id = ? ORDER BY datum DESC LIMIT 365', [$produktId]));
}
