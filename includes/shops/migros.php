<?php
/**
 * Migros (migros.ch). Produkt-URL: /de/product/<Artikelnummer>, z.B. https://www.migros.ch/de/product/103322300000
 * Listen: Kategorieseiten (/de/category/...) und Angebote.
 *
 * Stand Dez 2026: Die Seite wird erst im Browser aufgebaut (Angular); das HTML fuer einfache Abrufe
 * enthaelt keine Preise. Das JSON-LD («Product» mit Preis, GTIN) entsteht im Browser und wird vom
 * Browser-Import gelesen. Die Packungsgroesse steht neben dem Preis («3 Liter»).
 * Full Sync (Browser): Der Server liest nur die Sitemap (Kategorien, keine Produkte). Die Kategorien
 * werden im eigenen Browser geoeffnet und mit dem Lesezeichen eingelesen.
 */

declare(strict_types=1);

final class ShopMigros extends ShopModul
{
    public function code(): string { return 'migros'; }
    public function name(): string { return 'Migros'; }
    public function farbe(): string { return '#ff6600'; }
    public function basis_url(): string { return 'https://www.migros.ch'; }

    public function nummer_aus_url(string $url): ?string
    {
        if (!$this->erkennt($url)) { return null; }
        return preg_match('~/product/(\d{6,})(?:[/?#]|$)~', $url, $m) ? $m[1] : null;
    }

    public function ist_liste(string $url): bool
    {
        return $this->erkennt($url) && (bool) preg_match('#/(category|offers|search)(/|\?|$)#', $url);
    }

    public function produkt_url(string $nummer): string
    {
        return 'https://www.migros.ch/de/product/' . rawurlencode($nummer);
    }

    public function sync_modus(): string { return 'browser'; }

    public function sync_start(): array
    {
        return [['https://www.migros.ch/sitemap.xml', 'sitemap']];
    }

    /** Nur deutsche Kategorieseiten (nicht die leere Wurzel /de/category/) */
    public function sync_url_erlaubt(string $url): bool
    {
        $pfad = (string) parse_url($url, PHP_URL_PATH);
        return $this->erkennt($url) && (bool) preg_match('#^/de(/|$)#', $pfad) && !preg_match('#/category/?$#', $pfad);
    }

    /** Lebensmittel zuerst, Haushalt/Verbrauchsmaterial danach, der Rest (Kosmetik, Kleider ...) am Schluss */
    public function sync_prioritaet(string $url): int
    {
        $haupt = explode('/', (string) parse_url($url, PHP_URL_PATH))[3] ?? '';
        if (in_array($haupt, ['fruchte-gemuse', 'brot-backwaren-fruhstuck', 'milchprodukte-eier-frische-ferti', 'fleisch-fisch', 'pasta-wurzmittel-konserven',
            'tiefkuhlprodukte', 'getranke-kaffee-tee', 'snacks-sussigkeiten'], true)) { return 0; }
        if (in_array($haupt, ['reinigung-waschepflege-haushalt', 'kuche-wohnbereich', 'papeterie-buro-elektronikzubehor', 'spiele-hobbys-partybedarf'], true)) { return 3; }
        return 8;
    }

    public function sync_hinweis(): string
    {
        return 'Migros baut die Seiten erst im Browser auf. Der Server liest nur die Kategorien aus der Sitemap. Die Produkte mit Preis kommen über das Lesezeichen: eine Migros-Seite öffnen, Lesezeichen klicken, «Automatisch weiter». Es baut die Kategorien dann nacheinander in einem kleinen Fenster auf.';
    }

    /** Migros-Kacheln: «4 Franken 95, | M-Classic | Schweizer Rapsöl | 1 l | 4.95» – Marke separat */
    protected function produkt_aus_kachel(string $href, string $text, string $label = ''): ?array
    {
        $p = parent::produkt_aus_kachel($href, preg_replace(['/(\d+|ein)\s*Franken\s*\d*,?/iu', '/\d+\s*Rappen\s*pro\s*[^|]*/u'], ' ', $text), $label);
        if ($p && $p['marke'] === null && preg_match('/^(M-Classic|M-Budget|Migros Bio|Bio|Anna\'s Best|Léger|Sélection|Migros Daily|V-Love|Alnatura|Aproz|Frey|Farmer|Délifit)\s+(.+)$/u', $p['name'], $m)) {
            $p['marke'] = $m[1];
        }
        return $p;
    }
}

return new ShopMigros();
