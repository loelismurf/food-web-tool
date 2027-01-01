<?php
/**
 * Fachlogik Plaene (Lager/Anlaesse), Tage, Mahlzeit-Typen, Kategorien, Mitglieder.
 * Unabhaengig von HTTP: wirft AppFehler, gibt Arrays zurueck. Wird von api/*.php benutzt
 * und soll spaeter auch von einer externen Schnittstelle (Token-API) benutzt werden.
 *
 * Tage werden wie in eCamp als Offset ab start_datum gespeichert (tag 0 = erster Tag).
 */

declare(strict_types=1);

const PLAN_MAX_TAGE = 120;

const ROLLEN = ['manager', 'mitglied', 'gast'];
const ROLLE_RANG = ['gast' => 1, 'mitglied' => 2, 'manager' => 3];
const RECHT_RANG = ['lesen' => 1, 'planen' => 2, 'verwalten' => 3];

/** Standard-Zeilen fuer neue Plaene: [name, art, zeit] */
const STANDARD_TYPEN = [
    ['Zmorge', 'mahlzeit', '07:30'],
    ['Znüni', 'mahlzeit', '10:00'],
    ['Zmittag', 'mahlzeit', '12:00'],
    ['Zvieri', 'mahlzeit', '16:00'],
    ['Znacht', 'mahlzeit', '18:30'],
    ['Diverses', 'diverses', null],
];

const STANDARD_KATEGORIEN = [
    ['Warm', '#c2410c'],
    ['Kalt', '#0369a1'],
    ['Vegi', '#15803d'],
    ['Grill', '#7c2d12'],
    ['Picknick', '#a16207'],
];

// ------------------------------------------------------------------ Datum
function tage_zwischen(string $von, string $bis): int
{
    $a = new DateTimeImmutable($von, new DateTimeZone('UTC'));
    $b = new DateTimeImmutable($bis, new DateTimeZone('UTC'));
    return (int) $a->diff($b)->format('%r%a');
}

function datum_plus(string $datum, int $tage): string
{
    return (new DateTimeImmutable($datum, new DateTimeZone('UTC')))->modify(($tage >= 0 ? '+' : '') . $tage . ' day')->format('Y-m-d');
}

function plan_tage_anzahl(array $plan): int
{
    return tage_zwischen($plan['start_datum'], $plan['end_datum']) + 1;
}

// ------------------------------------------------------------------ Rechte
/** Rolle im Plan: Mitgliedschaft, sonst Admin der Organisation des Plans oder Systemadmin = manager */
function plan_rolle(int $planId, array $user): ?string
{
    $r = db_wert('SELECT rolle FROM plan_mitglieder WHERE plan_id = ? AND user_id = ?', [$planId, $user['id']]);
    if ($r === 'manager' || ist_admin($user)) { return 'manager'; }
    $orgAdmin = db_wert("SELECT 1 FROM plaene p JOIN org_mitglieder om ON om.org_id = p.org_id AND om.user_id = ? AND om.rolle = 'admin' WHERE p.id = ?", [$user['id'], $planId]);
    if ($orgAdmin) { return 'manager'; }
    return $r ? (string) $r : null;
}

/** Laedt den Plan und prueft das Recht (lesen|planen|verwalten). */
function plan_pruefen(int $planId, array $user, string $recht = 'lesen'): array
{
    $plan = db_eins('SELECT * FROM plaene WHERE id = ?', [$planId]);
    if (!$plan) { throw new AppFehler('Plan nicht gefunden', 404); }
    $rolle = plan_rolle($planId, $user);
    if ($rolle === null) { throw new AppFehler('Kein Zugriff auf diesen Plan', 403); }
    if (ROLLE_RANG[$rolle] < RECHT_RANG[$recht]) {
        throw new AppFehler($recht === 'verwalten' ? 'Nur Plan-Verantwortliche dürfen das' : 'Du hast nur Leserechte für diesen Plan', 403);
    }
    $plan['id'] = (int) $plan['id'];
    $plan['personen'] = (int) $plan['personen'];
    $plan['rolle'] = $rolle;
    return $plan;
}

function plan_geaendert(int $planId): void
{
    db_exec('UPDATE plaene SET geaendert_at = ?, updated_at = ? WHERE id = ?', [jetzt(), jetzt(), $planId]);
}

// ------------------------------------------------------------------ Liste / Laden
/**
 * Plaene, in denen die Person Mitglied ist, dazu alle Plaene ihrer Organisationen, in denen sie Admin ist
 * (Systemadmins: alle). mitglied = false heisst: Zugriff nur ueber die Admin-Rolle.
 */
function plaene_liste(array $user): array
{
    $sql = "SELECT p.id, p.org_id, o.name AS org_name, p.name, p.beschreibung, p.start_datum, p.end_datum, p.personen, p.updated_at, pm.rolle,
                   (SELECT COUNT(*) FROM mahlzeiten m WHERE m.plan_id = p.id) AS anzahl_mahlzeiten,
                   EXISTS(SELECT 1 FROM org_mitglieder om WHERE om.org_id = p.org_id AND om.user_id = ? AND om.rolle = 'admin') AS org_admin
            FROM plaene p LEFT JOIN plan_mitglieder pm ON pm.plan_id = p.id AND pm.user_id = ? LEFT JOIN organisationen o ON o.id = p.org_id";
    $sql .= ist_admin($user) ? '' : " WHERE pm.user_id IS NOT NULL OR EXISTS(SELECT 1 FROM org_mitglieder om WHERE om.org_id = p.org_id AND om.user_id = ? AND om.rolle = 'admin')";
    $sql .= ' ORDER BY p.start_datum DESC, p.id DESC';
    $par = ist_admin($user) ? [$user['id'], $user['id']] : [$user['id'], $user['id'], $user['id']];
    return array_map(static function ($p) use ($user) {
        $mitglied = $p['rolle'] !== null;
        $istManager = ist_admin($user) || (int) $p['org_admin'];
        return [
            'id' => (int) $p['id'], 'org_id' => $p['org_id'] === null ? null : (int) $p['org_id'], 'org_name' => $p['org_name'],
            'name' => $p['name'], 'beschreibung' => $p['beschreibung'], 'start_datum' => $p['start_datum'], 'end_datum' => $p['end_datum'],
            'personen' => (int) $p['personen'], 'updated_at' => $p['updated_at'], 'anzahl_mahlzeiten' => (int) $p['anzahl_mahlzeiten'],
            'rolle' => $istManager ? 'manager' : $p['rolle'], 'mitglied' => $mitglied,
        ];
    }, db_alle($sql, $par));
}

function plan_oeffentlich(array $plan): array
{
    return [
        'id' => (int) $plan['id'],
        'org_id' => isset($plan['org_id']) ? (int) $plan['org_id'] : null,
        'org_name' => isset($plan['org_id']) ? db_wert('SELECT name FROM organisationen WHERE id = ?', [$plan['org_id']]) : null,
        'name' => $plan['name'],
        'beschreibung' => $plan['beschreibung'],
        'start_datum' => $plan['start_datum'],
        'end_datum' => $plan['end_datum'],
        'tage_anzahl' => plan_tage_anzahl($plan),
        'personen' => (int) $plan['personen'],
        'laden' => $plan['laden'] ?? null,
        'laeden' => plan_laeden_auswahl($plan),
        'migros_region' => $plan['migros_region'] ?? null,
        'nc_ordner' => $plan['nc_fileid'] ? ['fileid' => $plan['nc_fileid'], 'pfad' => $plan['nc_pfad']] : null,
        'export_status' => $plan['export_status'],
        'export_meldung' => $plan['export_meldung'],
        'export_at' => $plan['export_at'],
        'geaendert_at' => $plan['geaendert_at'],
    ];
}

/** Kompletter Plan fuer den Wochenkalender. */
function plan_laden(int $planId, array $user): array
{
    $plan = plan_pruefen($planId, $user, 'lesen');
    return [
        'plan' => plan_oeffentlich($plan),
        'rolle' => $plan['rolle'],
        'typen' => typen_liste($planId),
        'kategorien' => kategorien_liste($planId),
        'gruppen' => gruppen_liste($planId),
        'tage' => tage_liste($planId),
        'zeiten' => zeiten_liste($planId),
        'mahlzeiten' => mahlzeiten_laden($planId),
        'mitglieder' => mitglieder_liste($planId),
        // Migros-Region: eigene Wahl des Plans, sonst die des Vereins (bzw. Standard)
        'migros' => [
            'region' => $plan['migros_region'] ?? null,
            'verein' => plan_migros_region(['org_id' => $plan['org_id'] ?? null]),
            'effektiv' => plan_migros_region($plan),
            'regionen' => (object) shop_modul('migros')->regionen(),
        ],
    ];
}

function typen_liste(int $planId): array
{
    return array_map(static fn ($t) => ['id' => (int) $t['id'], 'name' => $t['name'], 'art' => $t['art'], 'zeit' => $t['zeit'], 'sort' => (int) $t['sort']],
        db_alle('SELECT * FROM mahlzeit_typen WHERE plan_id = ? ORDER BY sort, id', [$planId]));
}

function kategorien_liste(int $planId): array
{
    return array_map(static fn ($k) => ['id' => (int) $k['id'], 'name' => $k['name'], 'farbe' => $k['farbe'], 'sort' => (int) $k['sort']],
        db_alle('SELECT * FROM kategorien WHERE plan_id = ? ORDER BY sort, id', [$planId]));
}

function gruppen_liste(int $planId): array
{
    return array_map(static fn ($g) => ['id' => (int) $g['id'], 'name' => $g['name'], 'faktor' => (float) $g['faktor'], 'anzahl' => (int) $g['anzahl'], 'sort' => (int) $g['sort']],
        db_alle('SELECT * FROM personengruppen WHERE plan_id = ? ORDER BY sort, id', [$planId]));
}

/** Tagesangaben: [{tag, gruppen: {gid: anzahl}, verantwortlich, notiz}] (nur Tage mit Angaben) */
function tage_liste(int $planId): array
{
    $tage = [];
    foreach (db_alle('SELECT * FROM tage WHERE plan_id = ?', [$planId]) as $t) {
        $tage[(int) $t['tag']] = ['tag' => (int) $t['tag'], 'gruppen' => [], 'verantwortlich' => $t['verantwortlich'], 'notiz' => $t['notiz']];
    }
    foreach (db_alle('SELECT tag, gruppe_id, anzahl FROM tag_gruppen WHERE plan_id = ?', [$planId]) as $g) {
        $t = (int) $g['tag'];
        $tage[$t] ??= ['tag' => $t, 'gruppen' => [], 'verantwortlich' => null, 'notiz' => null];
        $tage[$t]['gruppen'][(int) $g['gruppe_id']] = (int) $g['anzahl'];
    }
    ksort($tage);
    return array_map(static function ($t) { $t['gruppen'] = (object) $t['gruppen']; return $t; }, array_values($tage));
}

function mitglieder_liste(int $planId): array
{
    return array_map(static fn ($m) => ['user_id' => (int) $m['user_id'], 'name' => $m['display_name'] ?: $m['username'], 'username' => $m['username'], 'rolle' => $m['rolle']],
        db_alle('SELECT pm.user_id, pm.rolle, u.username, u.display_name FROM plan_mitglieder pm JOIN users u ON u.id = pm.user_id
                 WHERE pm.plan_id = ? ORDER BY FIELD(pm.rolle, ?, ?, ?), u.display_name', [$planId, 'manager', 'mitglied', 'gast']));
}

// ------------------------------------------------------------------ Erstellen / Bearbeiten
function plan_daten_pruefen(array $d): array
{
    $name = text_feld($d['name'] ?? '', 200, true, 'Name');
    $start = datum_feld($d['start_datum'] ?? '', 'Startdatum');
    $ende = datum_feld($d['end_datum'] ?? '', 'Enddatum');
    $anzahl = tage_zwischen($start, $ende) + 1;
    if ($anzahl < 1) { throw new AppFehler('Das Enddatum liegt vor dem Startdatum'); }
    if ($anzahl > PLAN_MAX_TAGE) { throw new AppFehler('Ein Plan darf höchstens ' . PLAN_MAX_TAGE . ' Tage umfassen'); }
    return [
        'name' => $name,
        'beschreibung' => text_feld($d['beschreibung'] ?? '', 5000),
        'start_datum' => $start,
        'end_datum' => $ende,
        'personen' => int_feld($d['personen'] ?? 0, 0, 100000, true, 'Personenzahl') ?? 0,
    ];
}

/** Organisation fuer einen neuen Plan: angegeben (muss Mitglied sein) oder die einzige der Person */
function plan_org_waehlen(array $user, $orgId): array
{
    if ($orgId !== null && $orgId !== '' && $orgId !== 0) { return org_pruefen((int) $orgId, $user, 'mitglied'); }
    $orgs = array_values(array_filter(orgs_fuer_user($user), static fn ($o) => $o['mitglied']));
    if (!$orgs && ist_admin($user)) { $orgs = orgs_fuer_user($user); }
    if (!$orgs) { throw new AppFehler('Du gehörst zu keiner Organisation. Tritt zuerst einer bei oder gründe eine.', 403); }
    if (count($orgs) > 1) { throw new AppFehler('Bitte die Organisation wählen'); }
    return org_pruefen($orgs[0]['id'], $user, 'mitglied');
}

function plan_erstellen(array $user, array $d): int
{
    $p = plan_daten_pruefen($d);
    $org = plan_org_waehlen($user, $d['org_id'] ?? null);
    return db_transaktion(static function () use ($user, $p, $d, $org) {
        db_exec('INSERT INTO plaene (org_id, name, beschreibung, start_datum, end_datum, personen, laden, erstellt_von, created_at, updated_at, geaendert_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$org['id'], $p['name'], $p['beschreibung'], $p['start_datum'], $p['end_datum'], $p['personen'], $org['laden'], $user['id'], jetzt(), jetzt(), jetzt()]);
        $id = db_id();
        db_exec('INSERT INTO plan_mitglieder (plan_id, user_id, rolle, created_at) VALUES (?,?,?,?)', [$id, $user['id'], 'manager', jetzt()]);
        db_exec('INSERT INTO personengruppen (plan_id, name, faktor, anzahl, sort) VALUES (?,?,?,?,0)', [$id, 'Teilnehmende', 1, $p['personen']]);
        foreach (STANDARD_TYPEN as $i => [$name, $art, $zeit]) {
            db_exec('INSERT INTO mahlzeit_typen (plan_id, name, art, zeit, sort) VALUES (?,?,?,?,?)', [$id, $name, $art, $zeit, $i]);
        }
        if (!empty($d['standard_kategorien'])) {
            foreach (STANDARD_KATEGORIEN as $i => [$name, $farbe]) {
                db_exec('INSERT INTO kategorien (plan_id, name, farbe, sort) VALUES (?,?,?,?)', [$id, $name, $farbe, $i]);
            }
        }
        verlauf($id, $user['id'], 'plan_erstellt', $p['name']);
        return $id;
    });
}

/**
 * Metadaten speichern. Aendert sich das Startdatum, wandern die Mahlzeiten standardmaessig mit
 * (wie eCamp moveScheduleEntries). Mit mitverschieben=false bleiben sie auf ihrem Kalenderdatum.
 * Mahlzeiten ausserhalb des neuen Bereichs: 409, ausser erzwingen=true (dann geloescht).
 */
function plan_meta_speichern(array $plan, array $user, array $d): void
{
    $p = plan_daten_pruefen($d);
    $mitverschieben = !array_key_exists('mitverschieben', $d) || !empty($d['mitverschieben']);
    $verschiebung = $mitverschieben ? 0 : tage_zwischen($plan['start_datum'], $p['start_datum']);
    $anzahl = tage_zwischen($p['start_datum'], $p['end_datum']) + 1;

    db_transaktion(static function () use ($plan, $user, $p, $d, $verschiebung, $anzahl) {
        $id = (int) $plan['id'];
        $ausserhalb = (int) db_wert('SELECT COUNT(*) FROM mahlzeiten WHERE plan_id = ? AND (tag - ? < 0 OR tag - ? >= ?)', [$id, $verschiebung, $verschiebung, $anzahl]);
        if ($ausserhalb > 0 && empty($d['erzwingen'])) {
            throw new AppFehler("$ausserhalb Mahlzeit(en) lägen ausserhalb des neuen Zeitraums und würden gelöscht.", 409, ['ausserhalb' => $ausserhalb]);
        }
        if ($ausserhalb > 0) {
            db_exec('DELETE FROM mahlzeiten WHERE plan_id = ? AND (tag - ? < 0 OR tag - ? >= ?)', [$id, $verschiebung, $verschiebung, $anzahl]);
        }
        foreach (['tage', 'tag_gruppen', 'zellen_zeiten'] as $tab) {
            db_exec("DELETE FROM $tab WHERE plan_id = ? AND (tag - ? < 0 OR tag - ? >= ?)", [$id, $verschiebung, $verschiebung, $anzahl]);
            if ($verschiebung !== 0) {
                // Zweistufig, damit der Primaerschluessel waehrend des Updates nicht kollidiert
                db_exec("UPDATE $tab SET tag = tag + 100000 WHERE plan_id = ?", [$id]);
                db_exec("UPDATE $tab SET tag = tag - 100000 - ? WHERE plan_id = ?", [$verschiebung, $id]);
            }
        }
        if ($verschiebung !== 0) { db_exec('UPDATE mahlzeiten SET tag = tag - ? WHERE plan_id = ?', [$verschiebung, $id]); }
        db_exec('UPDATE plaene SET name = ?, beschreibung = ?, start_datum = ?, end_datum = ?, updated_at = ?, geaendert_at = ? WHERE id = ?',
            [$p['name'], $p['beschreibung'], $p['start_datum'], $p['end_datum'], jetzt(), jetzt(), $id]);
        if (array_key_exists('migros_region', $d)) {
            $region = migros_region_pruefen($d['migros_region']);
            db_exec('UPDATE plaene SET migros_region = ? WHERE id = ?', [$region, $id]);
            if ($region !== null) { migros_region_vormerken($region); }
            $p['migros_region'] = $region;
        }
        if (array_key_exists('laeden', $d)) {
            $laeden = laeden_pruefen($d['laeden']);
            // Der Standardladen («Preise von») muss zu den Laeden des Plans gehoeren, sonst: guenstigster
            $laden = $plan['laden'] ?? null;
            if ($laeden !== null && $laden !== null && $laden !== 'eigen' && !in_array($laden, $laeden, true)) { $laden = null; }
            db_exec('UPDATE plaene SET laeden = ?, laden = ? WHERE id = ?', [$laeden === null ? null : implode(',', $laeden), $laden, $id]);
            $p['laeden'] = $laeden;
        }
        verlauf($id, $user['id'], 'plan_bearbeitet', $p);
    });
}

function plan_loeschen(array $plan, array $user): void
{
    db_exec('DELETE FROM plaene WHERE id = ?', [$plan['id']]);
    verlauf(null, $user['id'], 'plan_geloescht', ['id' => $plan['id'], 'name' => $plan['name']]);
}

/** Kopie mit allen Zeilen, Kategorien, Tagesangaben und Mahlzeiten. Neues Startdatum optional. */
function plan_kopieren(array $plan, array $user, array $d): int
{
    $name = text_feld($d['name'] ?? '', 200, true, 'Name');
    $start = isset($d['start_datum']) && $d['start_datum'] !== '' ? datum_feld($d['start_datum'], 'Startdatum') : $plan['start_datum'];
    $ende = datum_plus($start, plan_tage_anzahl($plan) - 1);
    $alt = (int) $plan['id'];

    return db_transaktion(static function () use ($plan, $user, $name, $start, $ende, $alt) {
        db_exec('INSERT INTO plaene (org_id, name, beschreibung, start_datum, end_datum, personen, laden, laeden, migros_region, erstellt_von, created_at, updated_at, geaendert_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$plan['org_id'], $name, $plan['beschreibung'], $start, $ende, $plan['personen'], $plan['laden'] ?? null, $plan['laeden'] ?? null, $plan['migros_region'] ?? null, $user['id'], jetzt(), jetzt(), jetzt()]);
        $neu = db_id();
        db_exec('INSERT INTO plan_mitglieder (plan_id, user_id, rolle, created_at) VALUES (?,?,?,?)', [$neu, $user['id'], 'manager', jetzt()]);

        $typMap = [];
        foreach (db_alle('SELECT * FROM mahlzeit_typen WHERE plan_id = ?', [$alt]) as $t) {
            db_exec('INSERT INTO mahlzeit_typen (plan_id, name, art, zeit, sort) VALUES (?,?,?,?,?)', [$neu, $t['name'], $t['art'], $t['zeit'], $t['sort']]);
            $typMap[$t['id']] = db_id();
        }
        $katMap = [];
        foreach (db_alle('SELECT * FROM kategorien WHERE plan_id = ?', [$alt]) as $k) {
            db_exec('INSERT INTO kategorien (plan_id, name, farbe, sort) VALUES (?,?,?,?)', [$neu, $k['name'], $k['farbe'], $k['sort']]);
            $katMap[$k['id']] = db_id();
        }
        $gruppenMap = [];
        foreach (db_alle('SELECT * FROM personengruppen WHERE plan_id = ?', [$alt]) as $g) {
            db_exec('INSERT INTO personengruppen (plan_id, name, faktor, anzahl, sort) VALUES (?,?,?,?,?)', [$neu, $g['name'], $g['faktor'], $g['anzahl'], $g['sort']]);
            $gruppenMap[(int) $g['id']] = db_id();
            db_exec('INSERT INTO tag_gruppen (plan_id, tag, gruppe_id, anzahl) SELECT ?, tag, ?, anzahl FROM tag_gruppen WHERE gruppe_id = ?', [$neu, $gruppenMap[(int) $g['id']], $g['id']]);
        }
        db_exec('INSERT INTO tage (plan_id, tag, personen, verantwortlich, notiz) SELECT ?, tag, personen, verantwortlich, notiz FROM tage WHERE plan_id = ?', [$neu, $alt]);
        foreach (db_alle('SELECT * FROM zellen_zeiten WHERE plan_id = ?', [$alt]) as $z) {
            db_exec('INSERT INTO zellen_zeiten (plan_id, tag, typ_id, zeit) VALUES (?,?,?,?)', [$neu, $z['tag'], $typMap[$z['typ_id']], $z['zeit']]);
        }
        foreach (db_alle('SELECT * FROM mahlzeiten WHERE plan_id = ?', [$alt]) as $m) {
            mahlzeit_duplizieren((int) $m['id'], $neu, (int) $m['tag'], $typMap[$m['typ_id']], (int) $m['sort'], $m['kategorie_id'] ? $katMap[$m['kategorie_id']] : null, $user, $gruppenMap);
        }
        verlauf($neu, $user['id'], 'plan_kopiert', ['von' => $alt]);
        return $neu;
    });
}

// ------------------------------------------------------------------ Zeilen (Mahlzeit-Typen)
/**
 * Ersetzt die Zeilenliste. Eintraege mit id werden aktualisiert, ohne id neu angelegt,
 * fehlende geloescht (mit Mahlzeiten nur bei erzwingen=true, sonst 409).
 */
function typen_speichern(array $plan, array $user, array $liste, bool $erzwingen): array
{
    $id = (int) $plan['id'];
    if (!$liste) { throw new AppFehler('Es braucht mindestens eine Zeile'); }
    if (count($liste) > 20) { throw new AppFehler('Höchstens 20 Zeilen'); }
    $bestehend = array_column(typen_liste($id), null, 'id');
    $behalten = [];
    $saubere = [];
    foreach (array_values($liste) as $i => $t) {
        $tid = isset($t['id']) && $t['id'] !== '' ? (int) $t['id'] : null;
        if ($tid !== null && !isset($bestehend[$tid])) { throw new AppFehler('Unbekannte Zeile'); }
        $zeit = trim((string) ($t['zeit'] ?? ''));
        if ($zeit !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $zeit)) { throw new AppFehler("Ungültige Zeit «{$zeit}» (Format HH:MM)"); }
        $saubere[] = [
            'id' => $tid,
            'name' => text_feld($t['name'] ?? '', 80, true, 'Zeilenname'),
            'art' => ($t['art'] ?? '') === 'diverses' ? 'diverses' : 'mahlzeit',
            'zeit' => $zeit === '' ? null : $zeit,
            'sort' => $i,
        ];
        if ($tid !== null) { $behalten[] = $tid; }
    }
    $weg = array_values(array_diff(array_keys($bestehend), $behalten));
    if ($weg) {
        $n = (int) db_wert('SELECT COUNT(*) FROM mahlzeiten WHERE typ_id IN (' . db_in($weg) . ')', $weg);
        if ($n > 0 && !$erzwingen) {
            $namen = implode(', ', array_map(static fn ($w) => '«' . $bestehend[$w]['name'] . '»', $weg));
            throw new AppFehler("In $namen sind noch $n Einträge geplant. Beim Entfernen werden sie gelöscht.", 409, ['betroffen' => $n]);
        }
    }
    db_transaktion(static function () use ($id, $saubere, $weg, $user) {
        if ($weg) { db_exec('DELETE FROM mahlzeit_typen WHERE plan_id = ? AND id IN (' . db_in($weg) . ')', array_merge([$id], $weg)); }
        foreach ($saubere as $t) {
            if ($t['id']) {
                db_exec('UPDATE mahlzeit_typen SET name = ?, art = ?, zeit = ?, sort = ? WHERE id = ? AND plan_id = ?', [$t['name'], $t['art'], $t['zeit'], $t['sort'], $t['id'], $id]);
            } else {
                db_exec('INSERT INTO mahlzeit_typen (plan_id, name, art, zeit, sort) VALUES (?,?,?,?,?)', [$id, $t['name'], $t['art'], $t['zeit'], $t['sort']]);
            }
        }
        plan_geaendert($id);
        verlauf($id, $user['id'], 'zeilen_gespeichert', array_column($saubere, 'name'));
    });
    return typen_liste($id);
}

// ------------------------------------------------------------------ Kategorien
function kategorien_speichern(array $plan, array $user, array $liste): array
{
    $id = (int) $plan['id'];
    if (count($liste) > 30) { throw new AppFehler('Höchstens 30 Kategorien'); }
    $bestehend = array_column(kategorien_liste($id), null, 'id');
    $behalten = [];
    $saubere = [];
    foreach (array_values($liste) as $i => $k) {
        $kid = isset($k['id']) && $k['id'] !== '' ? (int) $k['id'] : null;
        if ($kid !== null && !isset($bestehend[$kid])) { throw new AppFehler('Unbekannte Kategorie'); }
        $saubere[] = ['id' => $kid, 'name' => text_feld($k['name'] ?? '', 80, true, 'Kategoriename'), 'farbe' => farbe_feld($k['farbe'] ?? ''), 'sort' => $i];
        if ($kid !== null) { $behalten[] = $kid; }
    }
    $weg = array_values(array_diff(array_keys($bestehend), $behalten));
    db_transaktion(static function () use ($id, $saubere, $weg, $user) {
        if ($weg) { db_exec('DELETE FROM kategorien WHERE plan_id = ? AND id IN (' . db_in($weg) . ')', array_merge([$id], $weg)); }
        foreach ($saubere as $k) {
            if ($k['id']) {
                db_exec('UPDATE kategorien SET name = ?, farbe = ?, sort = ? WHERE id = ? AND plan_id = ?', [$k['name'], $k['farbe'], $k['sort'], $k['id'], $id]);
            } else {
                db_exec('INSERT INTO kategorien (plan_id, name, farbe, sort) VALUES (?,?,?,?)', [$id, $k['name'], $k['farbe'], $k['sort']]);
            }
        }
        plan_geaendert($id);
        verlauf($id, $user['id'], 'kategorien_gespeichert', array_column($saubere, 'name'));
    });
    return kategorien_liste($id);
}

// ------------------------------------------------------------------ Tage
function tag_speichern(array $plan, array $user, array $d): array
{
    $id = (int) $plan['id'];
    $tag = int_feld($d['tag'] ?? null, 0, plan_tage_anzahl($plan) - 1, false, 'Tag');
    $verantwortlich = text_feld($d['verantwortlich'] ?? '', 200);
    $notiz = text_feld($d['notiz'] ?? '', 5000);
    $gruppen = gruppen_anzahlen_pruefen($id, (array) ($d['gruppen'] ?? []));
    db_transaktion(static function () use ($id, $tag, $verantwortlich, $notiz, $gruppen) {
        if ($verantwortlich === null && $notiz === null) {
            db_exec('DELETE FROM tage WHERE plan_id = ? AND tag = ?', [$id, $tag]);
        } else {
            db_exec('INSERT INTO tage (plan_id, tag, personen, verantwortlich, notiz) VALUES (?,?,NULL,?,?)
                     ON DUPLICATE KEY UPDATE verantwortlich = VALUES(verantwortlich), notiz = VALUES(notiz)',
                [$id, $tag, $verantwortlich, $notiz]);
        }
        db_exec('DELETE FROM tag_gruppen WHERE plan_id = ? AND tag = ?', [$id, $tag]);
        foreach ($gruppen as $gid => $n) {
            db_exec('INSERT INTO tag_gruppen (plan_id, tag, gruppe_id, anzahl) VALUES (?,?,?,?)', [$id, $tag, $gid, $n]);
        }
        plan_geaendert($id);
    });
    foreach (tage_liste($id) as $t) {
        if ($t['tag'] === $tag) { return $t; }
    }
    return ['tag' => $tag, 'gruppen' => (object) [], 'verantwortlich' => null, 'notiz' => null];
}

// ------------------------------------------------------------------ Zeiten pro Zelle (Tag x Zeile)
/** [{tag, typ_id, zeit}] nur abweichende Zeiten; sonst gilt mahlzeit_typen.zeit */
function zeiten_liste(int $planId): array
{
    return array_map(static fn ($z) => ['tag' => (int) $z['tag'], 'typ_id' => (int) $z['typ_id'], 'zeit' => $z['zeit']],
        db_alle('SELECT tag, typ_id, zeit FROM zellen_zeiten WHERE plan_id = ? ORDER BY tag, typ_id', [$planId]));
}

/** Zeit einer Zelle setzen. Leer oder gleich wie die Zeile = Standard (Eintrag wird entfernt). */
function zelle_zeit_setzen(array $plan, array $d): array
{
    $id = (int) $plan['id'];
    $tag = int_feld($d['tag'] ?? null, 0, plan_tage_anzahl($plan) - 1, false, 'Tag');
    $typ = db_eins('SELECT * FROM mahlzeit_typen WHERE id = ? AND plan_id = ?', [(int) ($d['typ_id'] ?? 0), $id]);
    if (!$typ) { throw new AppFehler('Unbekannte Zeile'); }
    $zeit = trim((string) ($d['zeit'] ?? ''));
    if ($zeit !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $zeit)) { throw new AppFehler("Ungültige Zeit «{$zeit}» (Format HH:MM)"); }
    if ($zeit === '' || $zeit === $typ['zeit']) {
        db_exec('DELETE FROM zellen_zeiten WHERE typ_id = ? AND tag = ?', [$typ['id'], $tag]);
        $zeit = null;
    } else {
        db_exec('INSERT INTO zellen_zeiten (plan_id, tag, typ_id, zeit) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE zeit = VALUES(zeit)', [$id, $tag, $typ['id'], $zeit]);
    }
    plan_geaendert($id);
    return ['tag' => $tag, 'typ_id' => (int) $typ['id'], 'zeit' => $zeit];
}

/** {gid: anzahl|null|''} -> [gid => int] nur gesetzte Werte, Gruppen muessen zum Plan gehoeren */
function gruppen_anzahlen_pruefen(int $planId, array $eingabe): array
{
    $gueltig = array_column(gruppen_liste($planId), 'name', 'id');
    $erg = [];
    foreach ($eingabe as $gid => $n) {
        if ($n === null || $n === '') { continue; }
        if (!isset($gueltig[(int) $gid])) { throw new AppFehler('Unbekannte Personengruppe'); }
        $erg[(int) $gid] = int_feld($n, 0, 100000, false, 'Anzahl ' . $gueltig[(int) $gid]);
    }
    return $erg;
}

// ------------------------------------------------------------------ Personengruppen
/** Ersetzt die Gruppenliste (wie Zeilen). Mindestens eine Gruppe. plaene.personen = Summe Anzahl. */
function gruppen_speichern(array $plan, array $user, array $liste): array
{
    $id = (int) $plan['id'];
    if (!$liste) { throw new AppFehler('Es braucht mindestens eine Personengruppe'); }
    if (count($liste) > 20) { throw new AppFehler('Höchstens 20 Personengruppen'); }
    $bestehend = array_column(gruppen_liste($id), null, 'id');
    $behalten = [];
    $saubere = [];
    foreach (array_values($liste) as $i => $g) {
        $gid = isset($g['id']) && $g['id'] !== '' ? (int) $g['id'] : null;
        if ($gid !== null && !isset($bestehend[$gid])) { throw new AppFehler('Unbekannte Personengruppe'); }
        $name = text_feld($g['name'] ?? '', 80, true, 'Gruppenname');
        $faktor = menge_feld($g['faktor'] ?? 1);
        if ($faktor === null || $faktor <= 0 || $faktor > 10) { throw new AppFehler("Faktor bei «{$name}» muss zwischen 0.01 und 10 liegen"); }
        $saubere[] = ['id' => $gid, 'name' => $name, 'faktor' => round($faktor, 2), 'anzahl' => int_feld($g['anzahl'] ?? 0, 0, 100000, false, "Anzahl {$name}"), 'sort' => $i];
        if ($gid !== null) { $behalten[] = $gid; }
    }
    $weg = array_values(array_diff(array_keys($bestehend), $behalten));
    db_transaktion(static function () use ($id, $saubere, $weg, $user) {
        if ($weg) { db_exec('DELETE FROM personengruppen WHERE plan_id = ? AND id IN (' . db_in($weg) . ')', array_merge([$id], $weg)); }
        foreach ($saubere as $g) {
            if ($g['id']) {
                db_exec('UPDATE personengruppen SET name = ?, faktor = ?, anzahl = ?, sort = ? WHERE id = ? AND plan_id = ?', [$g['name'], $g['faktor'], $g['anzahl'], $g['sort'], $g['id'], $id]);
            } else {
                db_exec('INSERT INTO personengruppen (plan_id, name, faktor, anzahl, sort) VALUES (?,?,?,?,?)', [$id, $g['name'], $g['faktor'], $g['anzahl'], $g['sort']]);
            }
        }
        db_exec('UPDATE plaene SET personen = ? WHERE id = ?', [array_sum(array_column($saubere, 'anzahl')), $id]);
        plan_geaendert($id);
        verlauf($id, $user['id'], 'gruppen_gespeichert', array_map(static fn ($g) => $g['name'] . ' ' . $g['anzahl'] . '×' . $g['faktor'], $saubere));
    });
    return gruppen_liste($id);
}

// ------------------------------------------------------------------ Mitglieder
/** Personen fuer die Mitgliederliste eines Plans: nur Mitglieder der Organisation des Plans */
function benutzer_suchen(string $q, ?array $plan = null): array
{
    $q = trim($q);
    if (mb_strlen($q) < 2) { return []; }
    $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
    $org = $plan['org_id'] ?? null;
    return array_map(static fn ($u) => ['id' => (int) $u['id'], 'name' => $u['display_name'] ?: $u['username'], 'username' => $u['username']],
        db_alle('SELECT id, username, display_name FROM users u WHERE aktiv = 1 AND (username LIKE ? OR display_name LIKE ?)'
            . ($org ? ' AND EXISTS (SELECT 1 FROM org_mitglieder om WHERE om.user_id = u.id AND om.org_id = ?)' : '') . ' ORDER BY display_name LIMIT 15',
            $org ? [$like, $like, $org] : [$like, $like]));
}

function mitglied_speichern(array $plan, array $user, array $d): array
{
    $id = (int) $plan['id'];
    $uid = int_feld($d['user_id'] ?? null, 1, PHP_INT_MAX, false, 'Benutzer');
    $rolle = (string) ($d['rolle'] ?? 'mitglied');
    if (!in_array($rolle, ROLLEN, true)) { throw new AppFehler('Ungültige Rolle'); }
    if (!db_wert('SELECT 1 FROM users WHERE id = ? AND aktiv = 1', [$uid])) { throw new AppFehler('Benutzer nicht gefunden', 404); }
    if (!empty($plan['org_id']) && !db_wert('SELECT 1 FROM org_mitglieder WHERE org_id = ? AND user_id = ?', [$plan['org_id'], $uid])
        && !db_wert('SELECT 1 FROM plan_mitglieder WHERE plan_id = ? AND user_id = ?', [$id, $uid])) {
        throw new AppFehler('Die Person gehört nicht zur Organisation dieses Plans. Ein Admin der Organisation kann sie aufnehmen.', 403);
    }
    db_transaktion(static function () use ($id, $uid, $rolle, $user) {
        db_exec('INSERT INTO plan_mitglieder (plan_id, user_id, rolle, created_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE rolle = VALUES(rolle)', [$id, $uid, $rolle, jetzt()]);
        mindestens_ein_manager($id);
        verlauf($id, $user['id'], 'mitglied_gespeichert', ['user_id' => $uid, 'rolle' => $rolle]);
    });
    return mitglieder_liste($id);
}

function mitglied_entfernen(array $plan, array $user, int $uid): array
{
    $id = (int) $plan['id'];
    db_transaktion(static function () use ($id, $uid, $user) {
        db_exec('DELETE FROM plan_mitglieder WHERE plan_id = ? AND user_id = ?', [$id, $uid]);
        mindestens_ein_manager($id);
        verlauf($id, $user['id'], 'mitglied_entfernt', ['user_id' => $uid]);
    });
    return mitglieder_liste($id);
}

function mindestens_ein_manager(int $planId): void
{
    if (!db_wert('SELECT 1 FROM plan_mitglieder WHERE plan_id = ? AND rolle = ?', [$planId, 'manager'])) {
        throw new AppFehler('Ein Plan braucht mindestens eine verantwortliche Person (Rolle «Verantwortlich»)');
    }
}
