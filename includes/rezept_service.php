<?php
/**
 * Fachlogik Rezepte und Artikel (global, fuer alle angemeldeten Personen).
 * Artikel = Zutaten und Verbrauchsmaterial; sie werden ueber den Namen aufgeloest
 * und bei Bedarf automatisch angelegt.
 */

declare(strict_types=1);

const ABTEILUNGEN = [
    'Gemüse & Früchte', 'Brot & Backwaren', 'Milchprodukte & Eier', 'Fleisch & Fisch', 'Teigwaren, Reis & Getreide',
    'Konserven & Vorrat', 'Gewürze, Saucen & Öl', 'Süsses & Snacks', 'Getränke', 'Tiefkühl', 'Verbrauchsmaterial', 'Diverses',
];

const EINHEITEN = ['g', 'kg', 'ml', 'dl', 'l', 'Stk', 'EL', 'TL', 'Prise', 'Bund', 'Pkg', 'Dose', 'Fl', 'Btl', 'Rolle'];

// ------------------------------------------------------------------ Artikel
function artikel_zeile(array $a): array
{
    return ['id' => (int) $a['id'], 'name' => $a['name'], 'einheit' => $a['einheit'], 'abteilung' => $a['abteilung'],
            'g_pro_stk' => isset($a['g_pro_stk']) ? (float) $a['g_pro_stk'] : null];
}

/** Sucht einen Artikel ueber den Namen (Gross/Klein egal) oder legt ihn an. */
function artikel_id_fuer(string $name, string $einheit = ''): int
{
    $name = text_feld(preg_replace('/\s+/u', ' ', $name), 150, true, 'Artikelname');
    $id = db_wert('SELECT id FROM artikel WHERE name = ?', [$name]);
    if ($id) { return (int) $id; }
    db_exec('INSERT INTO artikel (name, einheit, abteilung, created_at) VALUES (?,?,?,?)', [$name, mb_substr($einheit, 0, 20), '', jetzt()]);
    $id = db_id();
    auto_zuordnen($id); // Harmonisierung: passende Produkte der Laeden suchen
    return $id;
}

function artikel_suchen(string $q, int $limit = 20): array
{
    $q = trim($q);
    if ($q === '') { return []; }
    $esc = str_replace(['%', '_'], ['\\%', '\\_'], $q);
    return array_map('artikel_zeile', db_alle(
        'SELECT * FROM artikel WHERE name LIKE ? ORDER BY (name LIKE ?) DESC, CHAR_LENGTH(name), name LIMIT ' . max(1, min(50, $limit)),
        ['%' . $esc . '%', $esc . '%']
    ));
}

function artikel_liste(): array
{
    return array_map(static function ($a) {
        $z = artikel_zeile($a);
        $z['verwendet'] = (int) $a['verwendet'];
        $z['zuordnungen'] = (int) $a['zuordnungen'];
        return $z;
    }, db_alle("SELECT a.*, (SELECT COUNT(*) FROM rezept_zutaten rz WHERE rz.artikel_id = a.id) + (SELECT COUNT(*) FROM mahlzeit_artikel ma WHERE ma.artikel_id = a.id) + (SELECT COUNT(*) FROM mahlzeit_rezept_zutaten mrz WHERE mrz.artikel_id = a.id) AS verwendet,
                       (SELECT COUNT(*) FROM artikel_produkte ap WHERE ap.artikel_id = a.id AND ap.art <> 'abgelehnt') AS zuordnungen
                FROM artikel a ORDER BY a.name"));
}

function artikel_speichern(array $d): array
{
    $abteilung = trim((string) ($d['abteilung'] ?? ''));
    if ($abteilung !== '' && !in_array($abteilung, ABTEILUNGEN, true)) { throw new AppFehler('Unbekannte Abteilung'); }
    $name = text_feld(preg_replace('/\s+/u', ' ', (string) ($d['name'] ?? '')), 150, true, 'Name');
    $einheit = (string) text_feld($d['einheit'] ?? '', 20);
    $id = isset($d['id']) ? (int) $d['id'] : 0;
    $doppelt = db_wert('SELECT id FROM artikel WHERE name = ? AND id <> ?', [$name, $id]);
    if ($doppelt) { throw new AppFehler("Es gibt bereits einen Artikel «{$name}» – Artikel stattdessen zusammenführen", 409); }
    if ($id) {
        if (!db_exec('UPDATE artikel SET name = ?, einheit = ?, abteilung = ? WHERE id = ?', [$name, $einheit, $abteilung, $id])
            && !db_wert('SELECT 1 FROM artikel WHERE id = ?', [$id])) {
            throw new AppFehler('Artikel nicht gefunden', 404);
        }
    } else {
        db_exec('INSERT INTO artikel (name, einheit, abteilung, created_at) VALUES (?,?,?,?)', [$name, $einheit, $abteilung, jetzt()]);
        $id = db_id();
        auto_zuordnen($id);
    }
    if (array_key_exists('g_pro_stk', $d)) { artikel_g_pro_stk_setzen($id, $d['g_pro_stk']); }
    return artikel_zeile(db_eins('SELECT * FROM artikel WHERE id = ?', [$id]));
}

function artikel_loeschen(int $id): void
{
    $n = (int) db_wert('SELECT (SELECT COUNT(*) FROM rezept_zutaten WHERE artikel_id = ?) + (SELECT COUNT(*) FROM mahlzeit_artikel WHERE artikel_id = ?) + (SELECT COUNT(*) FROM mahlzeit_rezept_zutaten WHERE artikel_id = ?)', [$id, $id, $id]);
    if ($n > 0) { throw new AppFehler("Der Artikel wird noch {$n}× verwendet. Stattdessen mit einem anderen Artikel zusammenführen.", 409); }
    db_exec('DELETE FROM artikel WHERE id = ?', [$id]);
}

/** Alle Verwendungen von $vonId auf $nachId umhaengen und $vonId loeschen. */
function artikel_zusammenfuehren(int $vonId, int $nachId): void
{
    if ($vonId === $nachId) { throw new AppFehler('Bitte zwei verschiedene Artikel wählen'); }
    if ((int) db_wert('SELECT COUNT(*) FROM artikel WHERE id IN (?,?)', [$vonId, $nachId]) !== 2) { throw new AppFehler('Artikel nicht gefunden', 404); }
    db_transaktion(static function () use ($vonId, $nachId) {
        db_exec('UPDATE rezept_zutaten SET artikel_id = ? WHERE artikel_id = ?', [$nachId, $vonId]);
        db_exec('UPDATE mahlzeit_artikel SET artikel_id = ? WHERE artikel_id = ?', [$nachId, $vonId]);
        db_exec('UPDATE mahlzeit_rezept_zutaten SET artikel_id = ? WHERE artikel_id = ?', [$nachId, $vonId]);
        db_exec('UPDATE IGNORE artikel_produkte SET artikel_id = ? WHERE artikel_id = ?', [$nachId, $vonId]);
        db_exec('UPDATE artikel SET g_pro_stk = COALESCE(g_pro_stk, (SELECT g FROM (SELECT g_pro_stk AS g FROM artikel WHERE id = ?) x)) WHERE id = ?', [$vonId, $nachId]);
        db_exec('DELETE FROM artikel WHERE id = ?', [$vonId]);
    });
}

// ------------------------------------------------------------------ Rezepte
function rezepte_liste(string $q = ''): array
{
    $where = '';
    $p = [];
    if (trim($q) !== '') {
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim($q)) . '%';
        $where = 'WHERE r.name LIKE ? OR r.tags LIKE ? OR EXISTS (SELECT 1 FROM rezept_zutaten rz JOIN artikel a ON a.id = rz.artikel_id WHERE rz.rezept_id = r.id AND a.name LIKE ?)';
        $p = [$like, $like, $like];
    }
    return array_map(static fn ($r) => [
        'id' => (int) $r['id'],
        'name' => $r['name'],
        'portionen' => (int) $r['portionen'],
        'tags' => $r['tags'],
        'zutaten' => (int) $r['zutaten'],
        'verwendet' => (int) $r['verwendet'],
        'updated_at' => $r['updated_at'],
    ], db_alle("SELECT r.id, r.name, r.portionen, r.tags, r.updated_at,
                       (SELECT COUNT(*) FROM rezept_zutaten rz WHERE rz.rezept_id = r.id) AS zutaten,
                       (SELECT COUNT(*) FROM mahlzeit_rezepte mr WHERE mr.rezept_id = r.id) AS verwendet
                FROM rezepte r $where ORDER BY r.name LIMIT 500", $p));
}

function rezept_laden(int $id): array
{
    $r = db_eins('SELECT r.*, u1.display_name AS erstellt_name, u2.display_name AS geaendert_name FROM rezepte r
                  LEFT JOIN users u1 ON u1.id = r.erstellt_von LEFT JOIN users u2 ON u2.id = r.geaendert_von WHERE r.id = ?', [$id]);
    if (!$r) { throw new AppFehler('Rezept nicht gefunden', 404); }
    return [
        'id' => (int) $r['id'],
        'name' => $r['name'],
        'portionen' => (int) $r['portionen'],
        'zubereitung' => $r['zubereitung'],
        'quelle' => $r['quelle'],
        'tags' => $r['tags'],
        'version' => (int) $r['version'],
        'erstellt_von' => $r['erstellt_von'] === null ? null : (int) $r['erstellt_von'],
        'erstellt_name' => $r['erstellt_name'],
        'geaendert_name' => $r['geaendert_name'],
        'updated_at' => $r['updated_at'],
        'verwendet' => (int) db_wert('SELECT COUNT(*) FROM mahlzeit_rezepte WHERE rezept_id = ?', [$id]),
        'zutaten' => rezept_zutaten([$id])[$id] ?? [],
    ];
}

/** Zutaten mehrerer Rezepte: [rezept_id => [zutat, ...]] */
function rezept_zutaten(array $ids): array
{
    if (!$ids) { return []; }
    $erg = [];
    foreach (db_alle('SELECT rz.*, a.name, a.abteilung FROM rezept_zutaten rz JOIN artikel a ON a.id = rz.artikel_id
                      WHERE rz.rezept_id IN (' . db_in($ids) . ') ORDER BY rz.rezept_id, rz.sort, rz.id', array_values($ids)) as $z) {
        $erg[(int) $z['rezept_id']][] = [
            'artikel_id' => (int) $z['artikel_id'],
            'name' => $z['name'],
            'abteilung' => $z['abteilung'],
            'menge' => $z['menge'] === null ? null : (float) $z['menge'],
            'einheit' => $z['einheit'],
            'notiz' => $z['notiz'],
        ];
    }
    return $erg;
}

function rezept_speichern(array $user, array $d): array
{
    $id = isset($d['id']) && $d['id'] ? (int) $d['id'] : null;
    $name = text_feld($d['name'] ?? '', 200, true, 'Rezeptname');
    $portionen = int_feld($d['portionen'] ?? null, 1, 10000, false, 'Portionen');
    $zutaten = [];
    foreach (array_values((array) ($d['zutaten'] ?? [])) as $i => $z) {
        $artikel = trim((string) ($z['name'] ?? ''));
        if ($artikel === '') { continue; }
        $zutaten[] = [
            'artikel' => $artikel,
            'menge' => menge_feld($z['menge'] ?? null),
            'einheit' => (string) text_feld($z['einheit'] ?? '', 20, false, 'Einheit'),
            'notiz' => text_feld($z['notiz'] ?? '', 200, false, 'Notiz'),
        ];
    }
    if (count($zutaten) > 200) { throw new AppFehler('Zu viele Zutaten'); }

    return db_transaktion(static function () use ($user, $d, $id, $name, $portionen, $zutaten) {
        $felder = [$name, $portionen, text_feld($d['zubereitung'] ?? '', 50000), text_feld($d['quelle'] ?? '', 500, false, 'Quelle'), text_feld($d['tags'] ?? '', 300, false, 'Stichworte')];
        if ($id) {
            $version = int_feld($d['version'] ?? null, 1, PHP_INT_MAX, false, 'Version');
            $n = db_exec('UPDATE rezepte SET name = ?, portionen = ?, zubereitung = ?, quelle = ?, tags = ?, version = version + 1, geaendert_von = ?, updated_at = ? WHERE id = ? AND version = ?',
                array_merge($felder, [$user['id'], jetzt(), $id, $version]));
            if ($n === 0) {
                if (!db_wert('SELECT 1 FROM rezepte WHERE id = ?', [$id])) { throw new AppFehler('Rezept nicht gefunden', 404); }
                throw new AppFehler('Das Rezept wurde inzwischen von jemand anderem geändert. Bitte neu laden.', 409, ['konflikt' => true]);
            }
            db_exec('DELETE FROM rezept_zutaten WHERE rezept_id = ?', [$id]);
        } else {
            db_exec('INSERT INTO rezepte (name, portionen, zubereitung, quelle, tags, erstellt_von, geaendert_von, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)',
                array_merge($felder, [$user['id'], $user['id'], jetzt(), jetzt()]));
            $id = db_id();
        }
        foreach ($zutaten as $i => $z) {
            db_exec('INSERT INTO rezept_zutaten (rezept_id, artikel_id, menge, einheit, notiz, sort) VALUES (?,?,?,?,?,?)',
                [$id, artikel_id_fuer($z['artikel'], $z['einheit']), $z['menge'], $z['einheit'], $z['notiz'], $i]);
        }
        // Plaene, die das Rezept verwenden, gelten als geaendert (Mengen im Export)
        db_exec('UPDATE plaene SET geaendert_at = ? WHERE id IN (SELECT m.plan_id FROM mahlzeit_rezepte mr JOIN mahlzeiten m ON m.id = mr.mahlzeit_id WHERE mr.rezept_id = ?)', [jetzt(), $id]);
        return rezept_laden($id);
    });
}

function rezept_loeschen(array $user, int $id): void
{
    $r = db_eins('SELECT id, name, erstellt_von FROM rezepte WHERE id = ?', [$id]);
    if (!$r) { throw new AppFehler('Rezept nicht gefunden', 404); }
    if (!ist_admin($user) && (int) $r['erstellt_von'] !== $user['id']) { throw new AppFehler('Nur wer das Rezept erstellt hat (oder ein Admin) darf es löschen', 403); }
    $n = (int) db_wert('SELECT COUNT(*) FROM mahlzeit_rezepte WHERE rezept_id = ?', [$id]);
    if ($n > 0) { throw new AppFehler("Das Rezept ist noch in {$n} Mahlzeit(en) eingeplant und kann nicht gelöscht werden.", 409); }
    db_exec('DELETE FROM rezepte WHERE id = ?', [$id]);
    verlauf(null, $user['id'], 'rezept_geloescht', $r['name']);
}

function rezept_kopieren(array $user, int $id): array
{
    $r = rezept_laden($id);
    $r['id'] = null;
    $r['name'] = mb_substr($r['name'] . ' (Kopie)', 0, 200);
    return rezept_speichern($user, $r);
}
