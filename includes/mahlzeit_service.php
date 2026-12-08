<?php
/**
 * Fachlogik Mahlzeiten (Eintraege im Wochenplan: Tag x Zeile).
 * Ein Eintrag hat Titel, Kategorie, optional abweichende Personenzahl, Rezepte und direkte Artikel.
 * Pro Rezept koennen die Zutaten nur fuer diesen Eintrag angepasst werden (mahlzeit_rezepte.angepasst,
 * mahlzeit_rezept_zutaten). Sie ersetzen dann die Zutaten des Rezepts; das Rezept selbst bleibt unveraendert.
 * Personen/Portionen ueber Personengruppen (mahlzeit_gruppen ?? tag_gruppen ?? Gruppe), siehe includes/mengen.php.
 * Uhrzeit gehoert zur Zelle (zellen_zeiten), nicht zum Eintrag. mahlzeit_speichern setzt sie optional mit (zeit).
 */

declare(strict_types=1);

/** Mahlzeiten eines Plans (optional nur bestimmte IDs) inkl. Rezepte und Artikel. */
function mahlzeiten_laden(int $planId, ?array $ids = null): array
{
    $sql = 'SELECT * FROM mahlzeiten WHERE plan_id = ?';
    $p = [$planId];
    if ($ids !== null) {
        if (!$ids) { return []; }
        $sql .= ' AND id IN (' . db_in($ids) . ')';
        $p = array_merge($p, array_values($ids));
    }
    $zeilen = db_alle($sql . ' ORDER BY tag, typ_id, sort, id', $p);
    if (!$zeilen) { return []; }
    $mids = array_map(static fn ($m) => (int) $m['id'], $zeilen);

    $mrZeilen = db_alle('SELECT mr.*, r.name, r.portionen FROM mahlzeit_rezepte mr JOIN rezepte r ON r.id = mr.rezept_id
                         WHERE mr.mahlzeit_id IN (' . db_in($mids) . ') ORDER BY mr.sort, mr.id', $mids);
    $eigene = [];
    $mrIds = array_map(static fn ($r) => (int) $r['id'], array_filter($mrZeilen, static fn ($r) => (int) $r['angepasst'] === 1));
    if ($mrIds) {
        foreach (db_alle('SELECT z.*, a.name, a.abteilung FROM mahlzeit_rezept_zutaten z JOIN artikel a ON a.id = z.artikel_id
                          WHERE z.mahlzeit_rezept_id IN (' . db_in($mrIds) . ') ORDER BY z.sort, z.id', $mrIds) as $z) {
            $eigene[(int) $z['mahlzeit_rezept_id']][] = [
                'artikel_id' => (int) $z['artikel_id'],
                'name' => $z['name'],
                'abteilung' => $z['abteilung'],
                'menge' => $z['menge'] === null ? null : (float) $z['menge'],
                'einheit' => $z['einheit'],
                'notiz' => $z['notiz'],
            ];
        }
    }
    $rezepte = [];
    foreach ($mrZeilen as $r) {
        $rezepte[(int) $r['mahlzeit_id']][] = [
            'rezept_id' => (int) $r['rezept_id'],
            'name' => $r['name'],
            'portionen' => (int) $r['portionen'],
            'personen' => $r['personen'] === null ? null : (int) $r['personen'],
            // null = Zutaten des Rezepts; Liste = nur fuer diesen Eintrag angepasst (Mengen fuer rezept.portionen)
            'zutaten' => (int) $r['angepasst'] === 1 ? ($eigene[(int) $r['id']] ?? []) : null,
        ];
    }
    $artikel = [];
    foreach (db_alle('SELECT ma.*, a.name, a.abteilung FROM mahlzeit_artikel ma JOIN artikel a ON a.id = ma.artikel_id
                      WHERE ma.mahlzeit_id IN (' . db_in($mids) . ') ORDER BY ma.sort, ma.id', $mids) as $a) {
        $artikel[(int) $a['mahlzeit_id']][] = [
            'artikel_id' => (int) $a['artikel_id'],
            'name' => $a['name'],
            'abteilung' => $a['abteilung'],
            'menge' => $a['menge'] === null ? null : (float) $a['menge'],
            'einheit' => $a['einheit'],
            'pro_person' => (bool) $a['pro_person'],
            'notiz' => $a['notiz'],
        ];
    }
    $gruppen = [];
    foreach (db_alle('SELECT * FROM mahlzeit_gruppen WHERE mahlzeit_id IN (' . db_in($mids) . ')', $mids) as $g) {
        $gruppen[(int) $g['mahlzeit_id']][(int) $g['gruppe_id']] = (int) $g['anzahl'];
    }
    return array_map(static fn ($m) => [
        'id' => (int) $m['id'],
        'tag' => (int) $m['tag'],
        'typ_id' => (int) $m['typ_id'],
        'sort' => (int) $m['sort'],
        'gruppen' => (object) ($gruppen[(int) $m['id']] ?? []),
        'titel' => $m['titel'],
        'kategorie_id' => $m['kategorie_id'] === null ? null : (int) $m['kategorie_id'],
        'personen' => $m['personen'] === null ? null : (int) $m['personen'],
        'notiz' => $m['notiz'],
        'version' => (int) $m['version'],
        'rezepte' => $rezepte[(int) $m['id']] ?? [],
        'artikel' => $artikel[(int) $m['id']] ?? [],
    ], $zeilen);
}

function mahlzeit_eine(int $planId, int $id): array
{
    $m = mahlzeiten_laden($planId, [$id]);
    if (!$m) { throw new AppFehler('Eintrag nicht gefunden', 404); }
    return $m[0];
}

function zelle_pruefen(array $plan, $tag, $typId): array
{
    $tag = int_feld($tag, 0, plan_tage_anzahl($plan) - 1, false, 'Tag');
    $typId = int_feld($typId, 1, PHP_INT_MAX, false, 'Zeile');
    if (!db_wert('SELECT 1 FROM mahlzeit_typen WHERE id = ? AND plan_id = ?', [$typId, $plan['id']])) { throw new AppFehler('Unbekannte Zeile'); }
    return [$tag, $typId];
}

/** Neu anlegen (ohne id) oder aktualisieren (mit id + version, optimistisches Locking). */
function mahlzeit_speichern(array $plan, array $user, array $d): array
{
    $planId = (int) $plan['id'];
    $id = isset($d['id']) && $d['id'] ? (int) $d['id'] : null;
    [$tag, $typId] = zelle_pruefen($plan, $d['tag'] ?? null, $d['typ_id'] ?? null);
    $kat = int_feld($d['kategorie_id'] ?? null, 1, PHP_INT_MAX, true, 'Kategorie');
    if ($kat !== null && !db_wert('SELECT 1 FROM kategorien WHERE id = ? AND plan_id = ?', [$kat, $planId])) { throw new AppFehler('Unbekannte Kategorie'); }
    $gruppen = gruppen_anzahlen_pruefen($planId, (array) ($d['gruppen'] ?? []));
    $felder = [
        'zeit' => null, // Spalte veraltet, Zeit liegt in zellen_zeiten
        'titel' => (string) text_feld($d['titel'] ?? '', 200, false, 'Titel'),
        'kategorie_id' => $kat,
        'personen' => int_feld($d['personen'] ?? null, 0, 100000, true, 'Personenzahl'),
        'notiz' => text_feld($d['notiz'] ?? '', 10000, false, 'Notiz'),
    ];
    $rezepte = [];
    foreach (array_values((array) ($d['rezepte'] ?? [])) as $r) {
        $rid = int_feld($r['rezept_id'] ?? null, 1, PHP_INT_MAX, false, 'Rezept');
        if (!db_wert('SELECT 1 FROM rezepte WHERE id = ?', [$rid])) { throw new AppFehler('Ein gewähltes Rezept existiert nicht mehr'); }
        $zutaten = null;
        if (isset($r['zutaten']) && is_array($r['zutaten'])) {
            $zutaten = [];
            foreach (array_values($r['zutaten']) as $z) {
                $name = trim((string) ($z['name'] ?? ''));
                if ($name === '') { continue; }
                $zutaten[] = [
                    'name' => $name,
                    'menge' => menge_feld($z['menge'] ?? null),
                    'einheit' => (string) text_feld($z['einheit'] ?? '', 20, false, 'Einheit'),
                    'notiz' => text_feld($z['notiz'] ?? '', 200, false, 'Notiz'),
                ];
            }
            if (count($zutaten) > 200) { throw new AppFehler('Zu viele Zutaten in einem Rezept'); }
        }
        $rezepte[] = ['rezept_id' => $rid, 'personen' => int_feld($r['personen'] ?? null, 0, 100000, true, 'Personenzahl Rezept'), 'zutaten' => $zutaten];
    }
    $artikel = [];
    foreach (array_values((array) ($d['artikel'] ?? [])) as $a) {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') { continue; }
        $artikel[] = [
            'name' => $name,
            'menge' => menge_feld($a['menge'] ?? null),
            'einheit' => (string) text_feld($a['einheit'] ?? '', 20, false, 'Einheit'),
            'pro_person' => !empty($a['pro_person']) ? 1 : 0,
            'notiz' => text_feld($a['notiz'] ?? '', 200, false, 'Notiz'),
        ];
    }
    if (count($rezepte) > 30 || count($artikel) > 200) { throw new AppFehler('Zu viele Rezepte oder Artikel in einem Eintrag'); }
    if ($felder['titel'] === '' && !$rezepte && !$artikel) { throw new AppFehler('Bitte einen Titel, ein Rezept oder einen Artikel angeben'); }

    $id = db_transaktion(static function () use ($plan, $planId, $user, $d, $id, $tag, $typId, $felder, $rezepte, $artikel, $gruppen) {
        if (array_key_exists('zeit', $d)) { zelle_zeit_setzen($plan, ['tag' => $tag, 'typ_id' => $typId, 'zeit' => $d['zeit']]); }
        if ($id) {
            $version = int_feld($d['version'] ?? null, 1, PHP_INT_MAX, false, 'Version');
            $alt = db_eins('SELECT tag, typ_id FROM mahlzeiten WHERE id = ? AND plan_id = ?', [$id, $planId]);
            if (!$alt) { throw new AppFehler('Eintrag nicht gefunden (inzwischen gelöscht?)', 404); }
            $sortSql = ((int) $alt['tag'] !== $tag || (int) $alt['typ_id'] !== $typId) ? ', sort = ' . zelle_naechster_sort($planId, $tag, $typId) : '';
            $n = db_exec("UPDATE mahlzeiten SET tag = ?, typ_id = ?, zeit = ?, titel = ?, kategorie_id = ?, personen = ?, notiz = ?, version = version + 1, geaendert_von = ?, updated_at = ? $sortSql
                          WHERE id = ? AND plan_id = ? AND version = ?",
                [$tag, $typId, $felder['zeit'], $felder['titel'], $felder['kategorie_id'], $felder['personen'], $felder['notiz'], $user['id'], jetzt(), $id, $planId, $version]);
            if ($n === 0) { throw new AppFehler('Der Eintrag wurde inzwischen von jemand anderem geändert. Bitte neu laden.', 409, ['konflikt' => true]); }
            db_exec('DELETE FROM mahlzeit_rezepte WHERE mahlzeit_id = ?', [$id]);
            db_exec('DELETE FROM mahlzeit_artikel WHERE mahlzeit_id = ?', [$id]);
            db_exec('DELETE FROM mahlzeit_gruppen WHERE mahlzeit_id = ?', [$id]);
        } else {
            db_exec('INSERT INTO mahlzeiten (plan_id, tag, typ_id, sort, zeit, titel, kategorie_id, personen, notiz, geaendert_von, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                [$planId, $tag, $typId, zelle_naechster_sort($planId, $tag, $typId), $felder['zeit'], $felder['titel'], $felder['kategorie_id'], $felder['personen'], $felder['notiz'], $user['id'], jetzt(), jetzt()]);
            $id = db_id();
        }
        foreach ($gruppen as $gid => $n) {
            db_exec('INSERT INTO mahlzeit_gruppen (mahlzeit_id, gruppe_id, anzahl) VALUES (?,?,?)', [$id, $gid, $n]);
        }
        foreach ($rezepte as $i => $r) {
            db_exec('INSERT INTO mahlzeit_rezepte (mahlzeit_id, rezept_id, personen, angepasst, sort) VALUES (?,?,?,?,?)',
                [$id, $r['rezept_id'], $r['personen'], $r['zutaten'] === null ? 0 : 1, $i]);
            if ($r['zutaten'] !== null) {
                $mrId = db_id();
                foreach ($r['zutaten'] as $j => $z) {
                    db_exec('INSERT INTO mahlzeit_rezept_zutaten (mahlzeit_rezept_id, artikel_id, menge, einheit, notiz, sort) VALUES (?,?,?,?,?,?)',
                        [$mrId, artikel_id_fuer($z['name'], $z['einheit']), $z['menge'], $z['einheit'], $z['notiz'], $j]);
                }
            }
        }
        foreach ($artikel as $i => $a) {
            db_exec('INSERT INTO mahlzeit_artikel (mahlzeit_id, artikel_id, menge, einheit, pro_person, notiz, sort) VALUES (?,?,?,?,?,?,?)',
                [$id, artikel_id_fuer($a['name'], $a['einheit']), $a['menge'], $a['einheit'], $a['pro_person'], $a['notiz'], $i]);
        }
        plan_geaendert($planId);
        return $id;
    });
    return mahlzeit_eine($planId, $id);
}

function zelle_naechster_sort(int $planId, int $tag, int $typId): int
{
    return (int) db_wert('SELECT COALESCE(MAX(sort), -1) + 1 FROM mahlzeiten WHERE plan_id = ? AND tag = ? AND typ_id = ?', [$planId, $tag, $typId]);
}

/**
 * Verschiebt (oder kopiert) einen Eintrag in eine Zelle an Position $index (null = ans Ende).
 * Gibt die geaenderten Eintraege der Zielzelle (und bei Verschieben der Quellzelle) zurueck.
 */
function mahlzeit_verschieben(array $plan, array $user, array $d): array
{
    $planId = (int) $plan['id'];
    $id = int_feld($d['id'] ?? null, 1, PHP_INT_MAX, false, 'Eintrag');
    [$tag, $typId] = zelle_pruefen($plan, $d['tag'] ?? null, $d['typ_id'] ?? null);
    $index = int_feld($d['index'] ?? null, 0, 10000, true, 'Position');
    $kopieren = !empty($d['kopieren']);
    $quelle = db_eins('SELECT * FROM mahlzeiten WHERE id = ? AND plan_id = ?', [$id, $planId]);
    if (!$quelle) { throw new AppFehler('Eintrag nicht gefunden (inzwischen gelöscht?)', 404); }

    $geaendert = db_transaktion(static function () use ($planId, $user, $id, $tag, $typId, $index, $kopieren, $quelle) {
        if ($kopieren) {
            $zielId = mahlzeit_duplizieren($id, $planId, $tag, $typId, zelle_naechster_sort($planId, $tag, $typId), $quelle['kategorie_id'] === null ? null : (int) $quelle['kategorie_id'], $user);
        } else {
            $zielId = $id;
            db_exec('UPDATE mahlzeiten SET tag = ?, typ_id = ?, sort = ?, version = version + 1, geaendert_von = ?, updated_at = ? WHERE id = ?',
                [$tag, $typId, 1000000, $user['id'], jetzt(), $id]);
        }
        // Zielzelle neu durchnummerieren, verschobener Eintrag an $index
        $ids = array_map('intval', array_column(db_alle('SELECT id FROM mahlzeiten WHERE plan_id = ? AND tag = ? AND typ_id = ? AND id <> ? ORDER BY sort, id', [$planId, $tag, $typId, $zielId]), 'id'));
        array_splice($ids, $index === null ? count($ids) : min($index, count($ids)), 0, [$zielId]);
        foreach ($ids as $i => $mid) { db_exec('UPDATE mahlzeiten SET sort = ? WHERE id = ?', [$i, $mid]); }
        if (!$kopieren && ((int) $quelle['tag'] !== $tag || (int) $quelle['typ_id'] !== $typId)) {
            $alt = array_map('intval', array_column(db_alle('SELECT id FROM mahlzeiten WHERE plan_id = ? AND tag = ? AND typ_id = ? ORDER BY sort, id', [$planId, $quelle['tag'], $quelle['typ_id']]), 'id'));
            foreach ($alt as $i => $mid) { db_exec('UPDATE mahlzeiten SET sort = ? WHERE id = ?', [$i, $mid]); }
            $ids = array_merge($ids, $alt);
        }
        plan_geaendert($planId);
        return ['ids' => $ids, 'ziel_id' => $zielId];
    });
    return ['mahlzeiten' => mahlzeiten_laden($planId, $geaendert['ids']), 'ziel_id' => $geaendert['ziel_id']];
}

/**
 * Kopiert einen Eintrag samt Rezepten (mit angepassten Zutaten), Artikeln und Gruppenanzahlen (auch in einen anderen Plan).
 * $gruppenMap: alte -> neue Gruppen-ID (null = gleicher Plan). Gibt neue ID zurueck.
 */
function mahlzeit_duplizieren(int $id, int $zielPlan, int $tag, int $typId, int $sort, ?int $kategorieId, array $user, ?array $gruppenMap = null): int
{
    $m = db_eins('SELECT * FROM mahlzeiten WHERE id = ?', [$id]);
    db_exec('INSERT INTO mahlzeiten (plan_id, tag, typ_id, sort, zeit, titel, kategorie_id, personen, notiz, geaendert_von, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
        [$zielPlan, $tag, $typId, $sort, $m['zeit'], $m['titel'], $kategorieId, $m['personen'], $m['notiz'], $user['id'], jetzt(), jetzt()]);
    $neu = db_id();
    foreach (db_alle('SELECT gruppe_id, anzahl FROM mahlzeit_gruppen WHERE mahlzeit_id = ?', [$id]) as $g) {
        $gid = $gruppenMap === null ? (int) $g['gruppe_id'] : ($gruppenMap[(int) $g['gruppe_id']] ?? null);
        if ($gid) { db_exec('INSERT INTO mahlzeit_gruppen (mahlzeit_id, gruppe_id, anzahl) VALUES (?,?,?)', [$neu, $gid, $g['anzahl']]); }
    }
    foreach (db_alle('SELECT * FROM mahlzeit_rezepte WHERE mahlzeit_id = ? ORDER BY sort, id', [$id]) as $mr) {
        db_exec('INSERT INTO mahlzeit_rezepte (mahlzeit_id, rezept_id, personen, angepasst, sort) VALUES (?,?,?,?,?)',
            [$neu, $mr['rezept_id'], $mr['personen'], $mr['angepasst'], $mr['sort']]);
        if ((int) $mr['angepasst'] === 1) {
            db_exec('INSERT INTO mahlzeit_rezept_zutaten (mahlzeit_rezept_id, artikel_id, menge, einheit, notiz, sort)
                     SELECT ?, artikel_id, menge, einheit, notiz, sort FROM mahlzeit_rezept_zutaten WHERE mahlzeit_rezept_id = ?', [db_id(), $mr['id']]);
        }
    }
    db_exec('INSERT INTO mahlzeit_artikel (mahlzeit_id, artikel_id, menge, einheit, pro_person, notiz, sort) SELECT ?, artikel_id, menge, einheit, pro_person, notiz, sort FROM mahlzeit_artikel WHERE mahlzeit_id = ?', [$neu, $id]);
    return $neu;
}

function mahlzeit_loeschen(array $plan, array $user, int $id): void
{
    $n = db_exec('DELETE FROM mahlzeiten WHERE id = ? AND plan_id = ?', [$id, $plan['id']]);
    if ($n === 0) { throw new AppFehler('Eintrag nicht gefunden', 404); }
    plan_geaendert((int) $plan['id']);
}
