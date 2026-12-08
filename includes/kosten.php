<?php
/**
 * Kosten und Bestellliste. Rechnet nur mit den lokal gespeicherten Preisen (shop_produkte).
 *
 * Mengen kommen aus derselben Berechnung wie der Wochenplan (includes/mengen.php).
 * Einheiten werden in Basiseinheiten umgerechnet: g, ml, Stk.
 *  - g <-> ml: Dichte 1 (Naeherung, als «ca.» markiert)
 *  - Stk <-> g/ml: ueber artikel.g_pro_stk (z.B. Zopf 500 g/Stk)
 *  - Pkg, Dose, Fl, Btl, Rolle, Bund, Glas, Becher, leer = Stk
 * Kosten pro Menue/Tag: anteilig (Menge x Preis pro Einheit). Bestellliste: ganze Packungen.
 *
 * Laden-Wahl: ein fester Laden (coop|migros|aldi|eigen) oder null = guenstigstes zugeordnetes Produkt.
 * Laeden des Plans (plaene.laeden, plan_laeden): Kosten und Bestellliste nehmen nur Produkte dieser Laeden
 * und von Hand erfasste Preise («eigen»); null = alle Laeden.
 * Innerhalb eines Ladens gilt ein «bevorzugtes» Produkt vor dem guenstigsten.
 * Migros-Produkte kosten in der Region des Plans (plan_migros_region: Plan ?? Verein ?? Standard): Standard-Region
 * = shop_produkte.preis, jede andere = shop_preise_region. Ohne Preis dort gelten sie als nicht erhaeltlich.
 */

declare(strict_types=1);

const EINHEIT_BASIS = [
    'g' => ['g', 1], 'gr' => ['g', 1], 'kg' => ['g', 1000], 'mg' => ['g', 0.001], 'prise' => ['g', 0.5], 'msp' => ['g', 0.5],
    'ml' => ['ml', 1], 'cl' => ['ml', 10], 'dl' => ['ml', 100], 'l' => ['ml', 1000], 'liter' => ['ml', 1000], 'el' => ['ml', 15], 'tl' => ['ml', 5], 'tasse' => ['ml', 200],
    'stk' => ['Stk', 1], 'stück' => ['Stk', 1], 'st' => ['Stk', 1], 'pkg' => ['Stk', 1], 'packung' => ['Stk', 1], 'dose' => ['Stk', 1], 'fl' => ['Stk', 1], 'flasche' => ['Stk', 1],
    'btl' => ['Stk', 1], 'beutel' => ['Stk', 1], 'rolle' => ['Stk', 1], 'bund' => ['Stk', 1], 'glas' => ['Stk', 1], 'becher' => ['Stk', 1], 'tafel' => ['Stk', 1], 'schale' => ['Stk', 1], '' => ['Stk', 1],
];

/** 'kg' -> ['g', 1000] ; unbekannt -> null */
function einheit_basis(string $einheit): ?array
{
    return EINHEIT_BASIS[mb_strtolower(trim($einheit))] ?? null;
}

/**
 * Menge in eine Basiseinheit umrechnen. -> [menge, ungefaehr(bool)] oder null (nicht umrechenbar)
 */
function menge_umrechnen(float $menge, string $einheit, string $ziel, ?float $gProStk): ?array
{
    $b = einheit_basis($einheit);
    if (!$b) { return null; }
    [$dim, $f] = $b;
    $m = $menge * $f;
    if ($dim === $ziel) { return [$m, false]; }
    $masse = ['g' => true, 'ml' => true];
    if (isset($masse[$dim]) && isset($masse[$ziel])) { return [$m, true]; }           // Dichte 1
    if ($dim === 'Stk' && isset($masse[$ziel]) && $gProStk) { return [$m * $gProStk, $ziel === 'ml']; }
    if ($ziel === 'Stk' && isset($masse[$dim]) && $gProStk) { return [$m / $gProStk, $dim === 'ml']; }
    return null;
}

/** Packung eines Produkts in Basiseinheit; ohne Angabe 1 Stk */
function produkt_packung(array $p): array
{
    if ($p['packung_menge'] !== null && $p['packung_menge'] > 0 && in_array($p['packung_einheit'], ['g', 'ml', 'Stk'], true)) {
        return [(float) $p['packung_menge'], $p['packung_einheit'], true];
    }
    return [1.0, 'Stk', false];
}

/**
 * Produkte pro Artikel (zugeordnet, mit Preis): [artikel_id => [produkt + bevorzugt]].
 * $region: Migros-Region (null = Standard); Migros-Produkte bekommen den Preis dieser Region.
 * $shops: nur Produkte dieser Laeden (null = alle).
 */
function kosten_produkte(array $artikelIds, ?string $region = null, ?array $shops = null): array
{
    if (!$artikelIds) { return []; }
    $std = (string) shop_modul('migros')->standard_region();
    $anders = $region !== null && $region !== $std ? 1 : 0; // 1 = Migros-Preise aus shop_preise_region
    $erg = [];
    foreach (db_alle("SELECT ap.artikel_id, ap.bevorzugt, p.*, rp.preis AS region_preis, rp.preis_at AS region_preis_at
                      FROM artikel_produkte ap JOIN shop_produkte p ON p.id = ap.produkt_id
                      LEFT JOIN shop_preise_region rp ON rp.produkt_id = p.id AND rp.region = ?
                      WHERE ap.art <> 'abgelehnt' AND IF(p.shop = 'migros' AND ? = 1, rp.preis, p.preis) IS NOT NULL
                        AND ap.artikel_id IN (" . db_in($artikelIds) . ')' . ($shops !== null ? ' AND p.shop IN (' . db_in($shops) . ')' : ''),
                     array_merge([$region ?? $std, $anders], array_values($artikelIds), $shops ?? [])) as $z) {
        if ($anders && $z['shop'] === 'migros') { $z['preis'] = $z['region_preis']; $z['preis_at'] = $z['region_preis_at']; }
        $erg[(int) $z['artikel_id']][] = produkt_zeile($z) + ['bevorzugt' => (bool) $z['bevorzugt']];
    }
    return $erg;
}

/** Region fuer die Anzeige: {code, name} */
function region_info(string $region): array
{
    return ['code' => $region, 'name' => shop_modul('migros')->regionen()[$region] ?? $region];
}

/**
 * Bestes Produkt fuer eine Menge eines Artikels.
 * -> ['produkt', 'menge_basis' (in Packungseinheit), 'preis_pro_basis', 'ungefaehr'] oder null
 */
function kosten_produkt_waehlen(array $produkte, ?string $laden, float $menge, string $einheit, ?float $gProStk): ?array
{
    $beste = null;
    foreach ($produkte as $p) {
        if ($laden !== null && $p['shop'] !== $laden) { continue; }
        [$pm, $pe, $packungBekannt] = produkt_packung($p);
        $u = menge_umrechnen($menge, $einheit, $pe, $gProStk);
        if ($u === null) { continue; }
        $proBasis = $p['preis'] / $pm;
        $kandidat = ['produkt' => $p, 'menge_basis' => $u[0], 'preis_pro_basis' => $proBasis, 'ungefaehr' => $u[1] || !$packungBekannt];
        // bevorzugt (nur innerhalb eines festen Ladens) vor guenstigst
        $rang = [$laden !== null && $p['bevorzugt'] ? 0 : 1, $proBasis];
        if ($beste === null || $rang < $beste['rang']) { $beste = $kandidat + ['rang' => $rang]; }
    }
    if ($beste) { unset($beste['rang']); }
    return $beste;
}

/**
 * Alle Mengenzeilen eines Plans: [{mahlzeit_id, tag, artikel_id, name, abteilung, menge, einheit}]
 * (Rezepte skaliert, angepasste Zutaten statt Rezeptzutaten, direkte Artikel pro Person oder fix) – wie js/mengen.js mengenSumme()
 */
function plan_mengenzeilen(array $daten): array
{
    $tage = array_column($daten['tage'], null, 'tag');
    $arr = static fn ($x) => $x === null ? null : (array) $x;
    $rezeptIds = [];
    foreach ($daten['mahlzeiten'] as $m) { foreach ($m['rezepte'] as $r) { $rezeptIds[$r['rezept_id']] = true; } }
    $zutaten = rezept_zutaten(array_keys($rezeptIds));
    $zeilen = [];
    foreach ($daten['mahlzeiten'] as $m) {
        $tag = $tage[$m['tag']] ?? null;
        $essen = essen_effektiv(['gruppen' => $arr($m['gruppen']), 'personen' => $m['personen']], $tag ? ['gruppen' => $arr($tag['gruppen'])] : null, $daten['gruppen']);
        $pers = $essen['portionen'];
        foreach ($m['rezepte'] as $r) {
            $p = rezept_portionen($r, $pers);
            foreach (rezept_zutaten_effektiv($r, $zutaten[$r['rezept_id']] ?? []) as $z) {
                $zeilen[] = ['mahlzeit_id' => $m['id'], 'tag' => $m['tag'], 'artikel_id' => $z['artikel_id'], 'name' => $z['name'], 'abteilung' => $z['abteilung'],
                    'menge' => menge_skaliert($z['menge'], $p, $r['portionen']), 'einheit' => $z['einheit'], 'quelle' => $r['name']];
            }
        }
        foreach ($m['artikel'] as $a) {
            $zeilen[] = ['mahlzeit_id' => $m['id'], 'tag' => $m['tag'], 'artikel_id' => $a['artikel_id'], 'name' => $a['name'], 'abteilung' => $a['abteilung'],
                'menge' => $a['menge'] === null ? null : ($a['pro_person'] ? $a['menge'] * $pers : $a['menge']), 'einheit' => $a['einheit'], 'quelle' => 'Artikel'];
        }
    }
    return $zeilen;
}

function artikel_umrechnungen(array $ids): array
{
    if (!$ids) { return []; }
    $erg = [];
    foreach (db_alle('SELECT id, g_pro_stk FROM artikel WHERE id IN (' . db_in($ids) . ')', array_values($ids)) as $a) {
        $erg[(int) $a['id']] = $a['g_pro_stk'] === null ? null : (float) $a['g_pro_stk'];
    }
    return $erg;
}

function laden_pruefen(?string $laden): ?string
{
    if ($laden === null || $laden === '' || $laden === 'guenstigst') { return null; }
    shop_modul($laden);
    return $laden;
}

/** Personentage = Summe ueber alle Tage der Personen des Tages (Gruppen: Tag ?? Standard) */
function plan_personen_pro_tag(array $daten): array
{
    $tage = array_column($daten['tage'], null, 'tag');
    $erg = [];
    for ($t = 0; $t < $daten['plan']['tage_anzahl']; $t++) {
        $g = isset($tage[$t]) ? (array) $tage[$t]['gruppen'] : [];
        $erg[$t] = essen_effektiv(null, ['gruppen' => $g], $daten['gruppen'])['personen'];
    }
    return $erg;
}

/**
 * Kostenrechnung eines Plans: pro Eintrag (Menue), pro Tag, Lager gesamt mit Hochrechnung.
 */
function plan_kosten(int $planId, array $user, ?string $laden): array
{
    $laden = laden_pruefen($laden);
    $daten = plan_laden($planId, $user);
    $plan = plan_pruefen($planId, $user, 'lesen');
    $region = plan_migros_region($plan);
    $erlaubt = plan_laeden($plan);
    if ($laden !== null && $erlaubt !== null && !in_array($laden, $erlaubt, true)) { $laden = null; }
    $zeilen = plan_mengenzeilen($daten);
    $aids = array_values(array_unique(array_column($zeilen, 'artikel_id')));
    $produkte = kosten_produkte($aids, $region, $erlaubt);
    $gProStk = artikel_umrechnungen($aids);

    $proMahlzeit = [];
    $fehlend = [];
    $gesamt = 0.0;
    $mitMenge = 0;
    $mitPreis = 0;
    foreach ($zeilen as $z) {
        $mid = $z['mahlzeit_id'];
        $proMahlzeit[$mid] ??= ['kosten' => 0.0, 'zeilen' => [], 'fehlend' => 0, 'ungefaehr' => false];
        $zeile = ['artikel_id' => $z['artikel_id'], 'name' => $z['name'], 'menge' => $z['menge'] === null ? null : round($z['menge'], 3), 'einheit' => $z['einheit'], 'quelle' => $z['quelle'], 'kosten' => null, 'produkt' => null, 'grund' => null];
        if ($z['menge'] === null) {
            $zeile['grund'] = 'keine Menge';
        } else {
            $mitMenge++;
            $wahl = kosten_produkt_waehlen($produkte[$z['artikel_id']] ?? [], $laden, $z['menge'], $z['einheit'], $gProStk[$z['artikel_id']] ?? null);
            if ($wahl) {
                $k = $wahl['menge_basis'] * $wahl['preis_pro_basis'];
                $zeile['kosten'] = round($k, 4);
                $zeile['produkt'] = ['id' => $wahl['produkt']['id'], 'shop' => $wahl['produkt']['shop'], 'name' => $wahl['produkt']['name'], 'preis' => $wahl['produkt']['preis'],
                    'packung_menge' => $wahl['produkt']['packung_menge'], 'packung_einheit' => $wahl['produkt']['packung_einheit']];
                $zeile['ungefaehr'] = $wahl['ungefaehr'];
                $proMahlzeit[$mid]['kosten'] += $k;
                $proMahlzeit[$mid]['ungefaehr'] = $proMahlzeit[$mid]['ungefaehr'] || $wahl['ungefaehr'];
                $gesamt += $k;
                $mitPreis++;
            } else {
                $hat = !empty($produkte[$z['artikel_id']]);
                $zeile['grund'] = !$hat ? ($erlaubt !== null ? 'kein Produkt in den Läden des Plans' : 'kein Produkt zugeordnet') : ($laden !== null && !array_filter($produkte[$z['artikel_id']], static fn ($p) => $p['shop'] === $laden) ? 'nicht bei ' . shop_modul($laden)->name() : 'Einheit nicht umrechenbar');
                $proMahlzeit[$mid]['fehlend']++;
                $f = &$fehlend[$z['artikel_id']];
                $f ??= ['artikel_id' => $z['artikel_id'], 'name' => $z['name'], 'grund' => $zeile['grund'], 'einheiten' => [], 'anzahl' => 0];
                $f['anzahl']++;
                $f['einheiten'][$z['einheit']] = true;
                unset($f);
            }
        }
        $proMahlzeit[$mid]['zeilen'][] = $zeile;
    }

    $tage = array_column($daten['tage'], null, 'tag');
    $arr = static fn ($x) => $x === null ? null : (array) $x;
    $mahlzeiten = [];
    $proTag = [];
    foreach ($daten['mahlzeiten'] as $m) {
        $tag = $tage[$m['tag']] ?? null;
        $essen = essen_effektiv(['gruppen' => $arr($m['gruppen']), 'personen' => $m['personen']], $tag ? ['gruppen' => $arr($tag['gruppen'])] : null, $daten['gruppen']);
        $k = $proMahlzeit[$m['id']] ?? ['kosten' => 0.0, 'zeilen' => [], 'fehlend' => 0, 'ungefaehr' => false];
        $mahlzeiten[] = [
            'id' => $m['id'], 'tag' => $m['tag'], 'typ_id' => $m['typ_id'], 'sort' => $m['sort'],
            'titel' => $m['titel'] !== '' ? $m['titel'] : implode(', ', array_column($m['rezepte'], 'name')),
            'portionen' => $essen['portionen'], 'personen' => $essen['personen'],
            'kosten' => round($k['kosten'], 2),
            'pro_portion' => $essen['portionen'] > 0 ? round($k['kosten'] / $essen['portionen'], 2) : null,
            'fehlend' => $k['fehlend'], 'ungefaehr' => $k['ungefaehr'], 'zeilen' => $k['zeilen'],
        ];
        $proTag[$m['tag']] = ($proTag[$m['tag']] ?? 0) + $k['kosten'];
    }
    $personenTag = plan_personen_pro_tag($daten);
    $tageListe = [];
    $personentageGeplant = 0;
    foreach ($personenTag as $t => $pers) {
        $hatEintraege = isset($proTag[$t]);
        if ($hatEintraege) { $personentageGeplant += $pers; }
        $tageListe[] = ['tag' => $t, 'datum' => datum_plus($daten['plan']['start_datum'], $t), 'kosten' => round($proTag[$t] ?? 0, 2), 'personen' => $pers,
            'pro_person' => $pers > 0 && $hatEintraege ? round(($proTag[$t] ?? 0) / $pers, 2) : null, 'geplant' => $hatEintraege];
    }
    $personentage = array_sum($personenTag);
    $abdeckung = $mitMenge > 0 ? $mitPreis / $mitMenge : 0.0;
    // Hochrechnung: fehlende Preise im Verhaeltnis der Abdeckung, ungeplante Tage ueber die Personentage
    $hoch = $abdeckung > 0 ? $gesamt / $abdeckung : 0.0;
    if ($personentageGeplant > 0 && $personentage > $personentageGeplant) { $hoch *= $personentage / $personentageGeplant; }
    usort($fehlend, static fn ($a, $b) => $b['anzahl'] <=> $a['anzahl']);
    return [
        'laden' => $laden,
        'laeden' => $erlaubt,
        'region' => region_info($region),
        'gesamt' => [
            'kosten' => round($gesamt, 2),
            'hochrechnung' => round($hoch, 2),
            'abdeckung' => round($abdeckung, 3),
            'zeilen' => $mitMenge,
            'zeilen_mit_preis' => $mitPreis,
            'personentage' => $personentage,
            'personentage_geplant' => $personentageGeplant,
            'pro_person_tag' => $personentageGeplant > 0 ? round($gesamt / $personentageGeplant, 2) : null,
            'hoch_pro_person_tag' => $personentage > 0 ? round($hoch / $personentage, 2) : null,
            'tage_ohne_eintrag' => count(array_filter($tageListe, static fn ($t) => !$t['geplant'])),
        ],
        'tage' => $tageListe,
        'mahlzeiten' => $mahlzeiten,
        'fehlend' => array_map(static function ($f) { $f['einheiten'] = array_keys($f['einheiten']); return $f; }, array_values($fehlend)),
        'preisstand' => db_wert('SELECT MAX(preis_at) FROM shop_produkte'),
    ];
}

/**
 * Bestellliste fuer einen Laden und einen Tagesbereich (Offsets von..bis inkl.):
 * Mengen je Artikel zusammenzaehlen, auf ganze Packungen aufrunden, mit Preis.
 */
function bestellliste(int $planId, array $user, string $laden, int $von, int $bis): array
{
    $laden = laden_pruefen($laden);
    if ($laden === null) { throw new AppFehler('Bitte einen Laden wählen'); }
    $daten = plan_laden($planId, $user);
    $plan = plan_pruefen($planId, $user, 'lesen');
    $region = plan_migros_region($plan);
    $erlaubt = plan_laeden($plan);
    if ($erlaubt !== null && !in_array($laden, $erlaubt, true)) { throw new AppFehler('Dieser Laden ist im Plan nicht ausgewählt'); }
    $max = $daten['plan']['tage_anzahl'] - 1;
    $von = max(0, min($max, $von));
    $bis = max($von, min($max, $bis));
    $zeilen = array_values(array_filter(plan_mengenzeilen($daten), static fn ($z) => $z['tag'] >= $von && $z['tag'] <= $bis));
    $aids = array_values(array_unique(array_column($zeilen, 'artikel_id')));
    $produkte = kosten_produkte($aids, $region, $erlaubt);
    $gProStk = artikel_umrechnungen($aids);

    // Pro Artikel: Summe in der Packungseinheit des gewaehlten Produkts
    $proArtikel = [];
    foreach ($zeilen as $z) {
        $a = &$proArtikel[$z['artikel_id']];
        $a ??= ['artikel_id' => $z['artikel_id'], 'name' => $z['name'], 'abteilung' => $z['abteilung'], 'zeilen' => []];
        $a['zeilen'][] = $z;
        unset($a);
    }
    $positionen = [];
    $ohne = [];
    $summe = 0.0;
    foreach ($proArtikel as $aid => $a) {
        // Produkt waehlen anhand der ersten Zeile mit Menge
        $erste = null;
        foreach ($a['zeilen'] as $z) { if ($z['menge'] !== null) { $erste = $z; break; } }
        $wahl = $erste ? kosten_produkt_waehlen($produkte[$aid] ?? [], $laden, $erste['menge'], $erste['einheit'], $gProStk[$aid] ?? null) : null;
        $mengenText = kosten_mengen_text($a['zeilen']);
        if (!$wahl) {
            $hat = array_filter($produkte[$aid] ?? [], static fn ($p) => $p['shop'] === $laden);
            $ohne[] = ['artikel_id' => $aid, 'name' => $a['name'], 'abteilung' => $a['abteilung'], 'menge_text' => $mengenText,
                'grund' => $erste === null ? 'keine Menge' : ($hat ? 'Einheit nicht umrechenbar' : 'kein Produkt bei ' . shop_modul($laden)->name())];
            continue;
        }
        $p = $wahl['produkt'];
        [$pm, $pe] = produkt_packung($p);
        $bedarf = 0.0;
        $nichtUmrechenbar = [];
        $ungefaehr = $wahl['ungefaehr'];
        foreach ($a['zeilen'] as $z) {
            if ($z['menge'] === null) { continue; }
            $u = menge_umrechnen($z['menge'], $z['einheit'], $pe, $gProStk[$aid] ?? null);
            if ($u === null) { $nichtUmrechenbar[] = menge_text($z['menge'], $z['einheit']); continue; }
            $bedarf += $u[0];
            $ungefaehr = $ungefaehr || $u[1];
        }
        $packungen = (int) max(1, ceil($bedarf / $pm - 1e-6));
        $kosten = $packungen * $p['preis'];
        $summe += $kosten;
        $positionen[] = [
            'artikel_id' => $aid, 'name' => $a['name'], 'abteilung' => $a['abteilung'] ?: 'Ohne Abteilung',
            'bedarf' => round($bedarf, 3), 'bedarf_einheit' => $pe, 'bedarf_text' => menge_text($bedarf, $pe), 'menge_text' => $mengenText,
            'packungen' => $packungen, 'kosten' => round($kosten, 2), 'anteilig' => round($bedarf * $p['preis'] / $pm, 2),
            'ungefaehr' => $ungefaehr, 'zusaetzlich' => $nichtUmrechenbar,
            'produkt' => ['id' => $p['id'], 'name' => $p['name'], 'marke' => $p['marke'], 'nummer' => $p['nummer'], 'url' => $p['url'], 'preis' => $p['preis'],
                'packung_menge' => $p['packung_menge'], 'packung_einheit' => $p['packung_einheit'], 'preis_at' => $p['preis_at'], 'status' => $p['status']],
        ];
    }
    $abtSort = array_flip(ABTEILUNGEN);
    usort($positionen, static fn ($x, $y) => [$abtSort[$x['abteilung']] ?? 99, $x['name']] <=> [$abtSort[$y['abteilung']] ?? 99, $y['name']]);
    usort($ohne, static fn ($x, $y) => strcmp($x['name'], $y['name']));
    return [
        'plan' => $daten['plan'],
        'laden' => shop_modul($laden)->info(),
        'region' => region_info($region),
        'von' => $von, 'bis' => $bis,
        'von_datum' => datum_plus($daten['plan']['start_datum'], $von), 'bis_datum' => datum_plus($daten['plan']['start_datum'], $bis),
        'positionen' => $positionen,
        'ohne_produkt' => $ohne,
        'summe' => round($summe, 2),
        'preisstand' => $positionen ? min(array_map(static fn ($p) => $p['produkt']['preis_at'] ?? '9999', $positionen)) : null,
    ];
}

/** Mengen gleicher Einheit zusammenfassen: «2.4 kg + 3 Stk» */
function kosten_mengen_text(array $zeilen): string
{
    $s = [];
    foreach ($zeilen as $z) {
        if ($z['menge'] === null) { continue; }
        $b = einheit_basis($z['einheit']);
        $k = $b ? $b[0] : $z['einheit'];
        $s[$k] = ($s[$k] ?? 0) + ($b ? $z['menge'] * $b[1] : $z['menge']);
    }
    $teile = [];
    foreach ($s as $e => $m) { $teile[] = menge_text($m, $e); }
    return implode(' + ', $teile);
}

function bestellliste_csv(array $b): string
{
    $f = fopen('php://temp', 'w+');
    fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, ['Abteilung', 'Artikel', 'Bedarf', 'Produkt', 'Marke', 'Artikelnummer', 'Packung', 'Anzahl', 'Preis/Packung', 'Total CHF', 'Link'], ';', '"', '');
    foreach ($b['positionen'] as $p) {
        $pr = $p['produkt'];
        fputcsv($f, [$p['abteilung'], $p['name'], ($p['ungefaehr'] ? 'ca. ' : '') . $p['bedarf_text'] . ($p['zusaetzlich'] ? ' + ' . implode(' + ', $p['zusaetzlich']) : ''),
            $pr['name'], $pr['marke'] ?? '', $pr['nummer'], $pr['packung_menge'] !== null ? menge_text($pr['packung_menge'], $pr['packung_einheit']) : '',
            $p['packungen'], number_format((float) $pr['preis'], 2, '.', ''), number_format($p['kosten'], 2, '.', ''), $pr['url'] ?? ''], ';', '"', '');
    }
    fputcsv($f, ['', 'Total', '', '', '', '', '', '', '', number_format($b['summe'], 2, '.', ''), ''], ';', '"', '');
    if ($b['ohne_produkt']) {
        fputcsv($f, [], ';', '"', '');
        fputcsv($f, ['Ohne Produkt bei ' . $b['laden']['name']], ';', '"', '');
        foreach ($b['ohne_produkt'] as $o) { fputcsv($f, [$o['abteilung'], $o['name'], $o['menge_text'], $o['grund']], ';', '"', ''); }
    }
    rewind($f);
    $csv = stream_get_contents($f);
    fclose($f);
    return $csv;
}

/**
 * Kosten eines Rezepts fuer seine Portionen (fuer den Rezepteditor).
 * $plan (aus plan_pruefen): nur die Laeden und die Migros-Region dieses Plans, wie in plan_kosten.
 */
function rezept_kosten(int $rezeptId, ?string $laden, ?array $plan = null): array
{
    $laden = laden_pruefen($laden);
    $r = rezept_laden($rezeptId);
    $aids = array_values(array_unique(array_column($r['zutaten'], 'artikel_id')));
    $erlaubt = $plan ? plan_laeden($plan) : null;
    if ($laden !== null && $erlaubt !== null && !in_array($laden, $erlaubt, true)) { $laden = null; }
    $produkte = kosten_produkte($aids, $plan ? plan_migros_region($plan) : null, $erlaubt);
    $gProStk = artikel_umrechnungen($aids);
    $summe = 0.0;
    $zeilen = [];
    $fehlend = 0;
    foreach ($r['zutaten'] as $z) {
        $wahl = $z['menge'] !== null ? kosten_produkt_waehlen($produkte[$z['artikel_id']] ?? [], $laden, (float) $z['menge'], $z['einheit'], $gProStk[$z['artikel_id']] ?? null) : null;
        $k = $wahl ? $wahl['menge_basis'] * $wahl['preis_pro_basis'] : null;
        if ($k !== null) { $summe += $k; } elseif ($z['menge'] !== null) { $fehlend++; }
        $zeilen[] = ['artikel_id' => $z['artikel_id'], 'name' => $z['name'], 'kosten' => $k === null ? null : round($k, 2),
            'produkt' => $wahl ? ['shop' => $wahl['produkt']['shop'], 'name' => $wahl['produkt']['name'], 'preis' => $wahl['produkt']['preis']] : null];
    }
    return ['kosten' => round($summe, 2), 'pro_portion' => round($summe / max(1, $r['portionen']), 2), 'portionen' => $r['portionen'], 'fehlend' => $fehlend, 'zeilen' => $zeilen];
}
