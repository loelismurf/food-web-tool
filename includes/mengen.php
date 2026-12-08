<?php
/**
 * Personen-, Portionen- und Mengenberechnung. MUSS identisch zu js/mengen.js bleiben.
 *
 * Anzahl einer Gruppe bei einer Mahlzeit: mahlzeit.gruppen[g] ?? tag.gruppen[g] ?? gruppe.anzahl
 * Personen  = Summe Anzahl
 * Portionen = Summe Anzahl x gruppe.faktor   (z.B. Woelfe 0.7, Pios 1.2)
 * Manuelle Portionen (mahlzeit.personen) ueberschreiben die Gruppen.
 * Rezeptzeile: zutat.menge x (rezept-Portionen ?? Portionen) / rezept.portionen
 * Zutaten: mahlzeit_rezept.zutaten (fuer diesen Eintrag angepasst) ?? Zutaten des Rezepts
 * Artikel: pro_person ? menge x Portionen : menge
 */

declare(strict_types=1);

/** $gruppen: [{id, faktor, anzahl}], $tag/$mahlzeit: ['gruppen' => [gid => anzahl]] -> ['personen' => int, 'portionen' => float] */
function essen_effektiv(?array $mahlzeit, ?array $tag, array $gruppen): array
{
    $personen = 0;
    $portionen = 0.0;
    foreach ($gruppen as $g) {
        $gid = (int) $g['id'];
        $n = $mahlzeit['gruppen'][$gid] ?? $tag['gruppen'][$gid] ?? (int) $g['anzahl'];
        $personen += (int) $n;
        $portionen += (int) $n * (float) $g['faktor'];
    }
    if ($mahlzeit !== null && isset($mahlzeit['personen']) && $mahlzeit['personen'] !== null) {
        $portionen = (float) $mahlzeit['personen'];
    }
    return ['personen' => $personen, 'portionen' => round($portionen, 2)];
}

function rezept_portionen(array $mahlzeitRezept, float $portionen): float
{
    return $mahlzeitRezept['personen'] !== null ? (float) $mahlzeitRezept['personen'] : $portionen;
}

/** Zutaten eines Rezepts in einem Eintrag: angepasste Liste ?? $rezeptZutaten */
function rezept_zutaten_effektiv(array $mahlzeitRezept, array $rezeptZutaten): array
{
    return isset($mahlzeitRezept['zutaten']) && is_array($mahlzeitRezept['zutaten']) ? $mahlzeitRezept['zutaten'] : $rezeptZutaten;
}

function menge_skaliert(?float $menge, float $portionen, int $rezeptPortionen): ?float
{
    if ($menge === null) { return null; }
    return $menge * $portionen / max(1, $rezeptPortionen);
}

/** Grosse Mengen in die naechstgroessere Einheit (g->kg, ml->l). */
function menge_normalisieren(?float $menge, string $einheit): array
{
    if ($menge !== null) {
        if ($einheit === 'g' && $menge >= 1000) { return [$menge / 1000, 'kg']; }
        if ($einheit === 'ml' && $menge >= 1000) { return [$menge / 1000, 'l']; }
        if ($einheit === 'dl' && $menge >= 10) { return [$menge / 10, 'l']; }
    }
    return [$menge, $einheit];
}

function zahl_text(float $z): string
{
    $dez = abs($z) < 10 ? 2 : (abs($z) < 100 ? 1 : 0);
    $s = number_format($z, $dez, '.', "'");
    if (str_contains($s, '.')) { $s = rtrim(rtrim($s, '0'), '.'); }
    return $s;
}

function menge_text(?float $menge, string $einheit): string
{
    [$m, $e] = menge_normalisieren($menge, $einheit);
    if ($m === null) { return $e; }
    return trim(zahl_text($m) . ' ' . $e);
}
