<?php
/**
 * Exporte eines Plans: Menüplan als CSV (Excel, Semikolon, UTF-8 mit BOM) und als JSON
 * (vollstaendige Daten inkl. verwendeter Rezepte; Grundlage fuer Backups und die spaetere Schnittstelle).
 * Optional werden beide Dateien in den Nextcloud-Ordner des Plans geschrieben.
 *
 * Spaeter hier ergaenzen: PDF-Menüplan und Einkaufsliste.
 */

declare(strict_types=1);

require_once __DIR__ . '/mengen.php';

const WOCHENTAGE = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
const EXPORT_FORMAT_VERSION = 1;

function export_daten(int $planId, array $user): array
{
    $d = plan_laden($planId, $user);
    $rezeptIds = [];
    foreach ($d['mahlzeiten'] as $m) {
        foreach ($m['rezepte'] as $r) { $rezeptIds[$r['rezept_id']] = true; }
    }
    $rezepte = [];
    foreach (array_keys($rezeptIds) as $rid) {
        $r = rezept_laden($rid);
        unset($r['version'], $r['erstellt_von'], $r['verwendet']);
        $rezepte[] = $r;
    }
    unset($d['rolle']);
    return ['format' => 'riko-menu-plan', 'version' => EXPORT_FORMAT_VERSION, 'exportiert_at' => gmdate('c')] + $d + ['rezepte' => $rezepte];
}

/**
 * CSV-Zeile schreiben (Semikolon). Texte, die Excel oder LibreOffice als Formel ausfuehren wuerden (= + - @ am
 * Anfang), bekommen ein Hochkomma davor. Zahlen bleiben unveraendert.
 */
function csv_zeile($f, array $felder): void
{
    fputcsv($f, array_map(static fn ($x) => is_string($x) && !is_numeric($x) && preg_match('/^[\s\x00]*[=+\-@＝＋－＠]/u', $x) ? "'" . $x : $x, $felder), ';', '"', '');
}

function export_json(array $daten): string
{
    return json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

function export_csv(array $daten): string
{
    $plan = $daten['plan'];
    $typen = array_column($daten['typen'], null, 'id');
    $kats = array_column($daten['kategorien'], null, 'id');
    $tage = array_column($daten['tage'], null, 'tag');
    $zeiten = [];
    foreach ($daten['zeiten'] as $z) { $zeiten[$z['tag'] . '-' . $z['typ_id']] = $z['zeit']; }
    $sortTyp = array_flip(array_column($daten['typen'], 'id'));
    $mahlzeiten = $daten['mahlzeiten'];
    usort($mahlzeiten, static fn ($a, $b) => [$a['tag'], $sortTyp[$a['typ_id']] ?? 0, $a['sort']] <=> [$b['tag'], $sortTyp[$b['typ_id']] ?? 0, $b['sort']]);

    $f = fopen('php://temp', 'w+');
    fwrite($f, "\xEF\xBB\xBF");
    $kopf = ['Datum', 'Wochentag', 'Tag', 'Zeile', 'Zeit', 'Titel', 'Kategorie', 'Personen', 'Portionen', 'Rezepte', 'Artikel', 'Notiz', 'Küche (Tag)'];
    $gruppen = $daten['gruppen'];
    $arr = static fn ($x) => $x === null ? null : (array) $x;
    csv_zeile($f, $kopf);
    foreach ($mahlzeiten as $m) {
        $tag = $tage[$m['tag']] ?? null;
        $datum = datum_plus($plan['start_datum'], $m['tag']);
        $essen = essen_effektiv(['gruppen' => $arr($m['gruppen']), 'personen' => $m['personen']], $tag ? ['gruppen' => $arr($tag['gruppen'])] : null, $gruppen);
        $pers = $essen['portionen'];
        $rez = array_map(static function ($r) use ($pers) {
            $p = rezept_portionen($r, $pers);
            $zusatz = array_filter([$p != $pers ? zahl_text($p) . ' Port.' : null, ($r['zutaten'] ?? null) !== null ? 'Zutaten angepasst' : null]);
            return $r['name'] . ($zusatz ? ' (' . implode(', ', $zusatz) . ')' : '');
        }, $m['rezepte']);
        $art = array_map(static function ($a) use ($pers) {
            $menge = $a['menge'] === null ? null : ($a['pro_person'] ? $a['menge'] * $pers : $a['menge']);
            $mt = menge_text($menge, $a['einheit']);
            return trim(($mt !== '' ? $mt . ' ' : '') . $a['name'] . ($a['notiz'] ? ' (' . $a['notiz'] . ')' : ''));
        }, $m['artikel']);
        csv_zeile($f, [
            date('d.m.Y', strtotime($datum)),
            WOCHENTAGE[(int) date('w', strtotime($datum))],
            $m['tag'] + 1,
            $typen[$m['typ_id']]['name'] ?? '',
            $zeiten[$m['tag'] . '-' . $m['typ_id']] ?? ($typen[$m['typ_id']]['zeit'] ?? ''),
            $m['titel'],
            $m['kategorie_id'] ? ($kats[$m['kategorie_id']]['name'] ?? '') : '',
            $essen['personen'],
            zahl_text($essen['portionen']),
            implode(', ', $rez),
            implode(', ', $art),
            $m['notiz'] ?? '',
            $tag['verantwortlich'] ?? '',
        ]);
    }
    rewind($f);
    $csv = stream_get_contents($f);
    fclose($f);
    return $csv;
}

function export_dateiname(array $plan, string $endung): string
{
    return nc_dateiname($plan['name'] . ' - Menüplan') . '.' . $endung;
}

/** Schreibt CSV und JSON in den Nextcloud-Ordner des Plans (mit den Rechten des handelnden Users). */
function export_nach_nextcloud(array $plan, array $user): array
{
    $zugriff = nc_plan_zugriff($plan, $user['id'], true);
    if ($zugriff['status'] !== 'ok' || !$zugriff['schreiben']) {
        $meldung = $zugriff['meldung'] ?? 'Keine Schreibrechte auf den Planordner in Nextcloud';
        db_exec('UPDATE plaene SET export_status = ?, export_meldung = ? WHERE id = ?', ['fehler', $meldung, $plan['id']]);
        return ['status' => 'fehler', 'meldung' => $meldung, 'nc' => $zugriff];
    }
    try {
        $v = nc_verbindung($user['id']);
        $daten = export_daten((int) $plan['id'], $user);
        $p = $daten['plan'];
        nc_hochladen($v, $zugriff['pfad'] . '/' . export_dateiname($p, 'csv'), export_csv($daten), 'text/csv; charset=utf-8');
        nc_hochladen($v, $zugriff['pfad'] . '/' . export_dateiname($p, 'json'), export_json($daten), 'application/json');
        $meldung = 'Menüplan nach Nextcloud exportiert (' . $zugriff['pfad'] . ')';
        db_exec('UPDATE plaene SET export_status = ?, export_meldung = ?, export_at = ? WHERE id = ?', ['ok', $meldung, jetzt(), $plan['id']]);
        verlauf((int) $plan['id'], $user['id'], 'export_nextcloud', $zugriff['pfad']);
        return ['status' => 'ok', 'meldung' => $meldung, 'export_at' => jetzt()];
    } catch (Throwable $e) {
        $meldung = 'Export fehlgeschlagen: ' . $e->getMessage();
        db_exec('UPDATE plaene SET export_status = ?, export_meldung = ? WHERE id = ?', ['fehler', $meldung, $plan['id']]);
        return ['status' => 'fehler', 'meldung' => $meldung];
    }
}
