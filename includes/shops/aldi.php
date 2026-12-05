<?php
/**
 * Aldi Suisse (aldi-suisse.ch). Produkt-URL: /de/produkt/<slug>-<Artikelnummer>, z.B.
 * https://www.aldi-suisse.ch/de/produkt/panetteria-kaisersemmel-000000000000100932
 * Listen: Kategorieseiten /de/produkte/.../k/<id>, z.B.
 * https://www.aldi-suisse.ch/de/produkte/brot-backwaren/frische-backwaren-panetteria-/k/158816141843303902
 *
 * Kacheltext: «PANETTERIA | Kaisersemmel | 65 g | (CHF 0.85/100 g) | CHF 0.55»
 * Produktseiten haben JSON-LD «Product» mit Preis.
 * Full Sync (Server): Sitemap /de/sitemap_products.xml (~2900 Produkte, Name aus der URL) und alle
 * Kategorieseiten aus der Navigation inkl. Seitenumbruch (?page=2, laut robots.txt erlaubt) mit Preisen.
 * Stand Dez 2026: Akamai sperrt manche Clients (z.B. curl auf der Kommandozeile) mit 403, PHP-cURL geht.
 */

declare(strict_types=1);

final class ShopAldi extends ShopModul
{
    public function code(): string { return 'aldi'; }
    public function name(): string { return 'Aldi'; }
    public function farbe(): string { return '#00005f'; }
    public function basis_url(): string { return 'https://www.aldi-suisse.ch'; }

    public function nummer_aus_url(string $url): ?string
    {
        if (!$this->erkennt($url)) { return null; }
        return preg_match('~/produkt/[^/?#]*?-?(\d{6,})(?:[/?#]|$)~', $url, $m) ? $m[1] : null;
    }

    public function ist_liste(string $url): bool
    {
        return $this->erkennt($url) && (bool) preg_match('#/k/\d+|/suche|/search#', $url);
    }

    public function produkt_url(string $nummer): string
    {
        return 'https://www.aldi-suisse.ch/de/produkt/' . rawurlencode($nummer);
    }

    public function sync_start(): array
    {
        return [['https://www.aldi-suisse.ch/de/sitemap_products.xml', 'sitemap'], ['https://www.aldi-suisse.ch/de/produkte', 'liste']];
    }

    /** Nur deutsche Seiten, keine Suche */
    public function sync_url_erlaubt(string $url): bool
    {
        $pfad = (string) parse_url($url, PHP_URL_PATH);
        return $this->erkennt($url) && (bool) preg_match('#^/de(/|$)#', $pfad) && !preg_match('#/(suche|search)#', $url);
    }

    public function sync_hinweis(): string
    {
        return 'Liest die Produkt-Sitemap und alle Kategorieseiten mit Seitenumbruch. Die Kategorien werden danach täglich aktualisiert.';
    }

    /** Erster Teil in Grossbuchstaben = Marke, zweiter = Produktname */
    protected function produkt_aus_kachel(string $href, string $text, string $label = ''): ?array
    {
        $p = parent::produkt_aus_kachel($href, $text, '');
        if (!$p) { return null; }
        $teile = array_values(array_filter(array_map('trim', explode('|', $text)), static fn ($t) => $t !== '' && !preg_match('/^(neu|aktion|zur liste hinzufügen)$/iu', $t)));
        if (count($teile) >= 2 && preg_match('/^[\p{Lu}\d\s&\'\.-]+$/u', $teile[0]) && !preg_match('/\d/', $teile[1])) {
            $p['marke'] = shop_text($teile[0], 120);
            $p['name'] = shop_text($teile[1], 250);
        }
        return $p;
    }
}

return new ShopAldi();
