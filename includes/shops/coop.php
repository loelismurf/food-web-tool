<?php
/**
 * Coop (coop.ch). Produkt-URL: .../p/<Artikelnummer>, z.B.
 * https://www.coop.ch/de/lebensmittel/fruechte-gemuese/fruechte/bananen/naturaplan-bio-fairtrade-bananen-ca/p/6495669
 * Listen: Kategorieseiten (.../c/<id>) und Suchseiten.
 *
 * Stand Dez 2026: coop.ch schuetzt alle Seiten mit DataDome (Captcha / Geraetecheck). Der Crawler
 * meldet dann «gesperrt»; Preise kommen ueber den Browser-Import oder manuell.
 *
 * Sortiment-Sammler (Lesezeichen «Coop-Sortiment → Riko», js/sammler.js): laeuft im Browser der Person auf coop.ch
 * und liest die Kategorieseiten (.../c/m_XXXX?page=N&pageSize=4000; Coop liefert hoechstens ~500 pro Seite). Die Produkte stehen dort als JSON im Attribut
 * <meta data-pagecontent-json> (anchors[name=productTile].json.elements: id, title, brand, quantity, price,
 * priceContext, udoCat). Pause 5 s pro Seite (Crawl-delay der robots.txt), Abbruch bei 403/429/Captcha.
 * Full Sync (Browser): Auch Sitemap und robots.txt sind gesperrt. Die Warteschlange beginnt bei der
 * Startseite; jede eingelesene Seite meldet ihre Kategorie-Links (…/c/…) und fuellt die Warteschlange.
 */

declare(strict_types=1);

final class ShopCoop extends ShopModul
{
    public function code(): string { return 'coop'; }
    public function name(): string { return 'Coop'; }
    public function farbe(): string { return '#e2001a'; }
    public function basis_url(): string { return 'https://www.coop.ch'; }
    public function hat_sammler(): bool { return true; }

    public function nummer_aus_url(string $url): ?string
    {
        if (!$this->erkennt($url)) { return null; }
        return preg_match('~/p/(\d{4,})(?:[/?#]|$)~', $url, $m) ? $m[1] : null;
    }

    public function ist_liste(string $url): bool
    {
        return $this->erkennt($url) && $this->nummer_aus_url($url) === null && (bool) preg_match('#/(c/|search|suche)#', $url);
    }

    public function produkt_url(string $nummer): string
    {
        return 'https://www.coop.ch/de/p/' . rawurlencode($nummer);
    }

    public function sync_modus(): string { return 'browser'; }

    public function sync_start(): array
    {
        return [['https://www.coop.ch/de/lebensmittel/c/supermarket', 'liste'], ['https://www.coop.ch/de/', 'liste']];
    }

    public function sync_url_erlaubt(string $url): bool
    {
        $pfad = (string) parse_url($url, PHP_URL_PATH);
        return $this->erkennt($url) && (bool) preg_match('#^/de(/|$)#', $pfad) && !preg_match('#/(search|suche)#', $url)
            && !preg_match('#/(mein-coop|weinwissen|winefinder|mondovino-club|meine-weine)/#', $pfad);
    }

    /** Lebensmittel zuerst, Haushalt/Verbrauchsmaterial danach, der Rest (Wein, Kosmetik, Tierwelt ...) am Schluss */
    public function sync_prioritaet(string $url): int
    {
        $pfad = (string) parse_url($url, PHP_URL_PATH);
        if (str_contains($pfad, '/lebensmittel/')) { return 0; }
        if (preg_match('#/haushalt-tier/(c/|haushalt-kueche|reinigung-putzen|waschen-textilpflege|toiletten-haushaltpapier|buero-papeterie|elektroartikel-batterien)#', $pfad)) { return 3; }
        return 8;
    }

    /** Die Kategorieseiten enthalten die Produkte samt Preis im HTML (data-pagecontent-json) */
    public function browser_lesen(): string { return 'fetch'; }

    public function sync_hinweis(): string
    {
        return 'Coop schützt alle Seiten mit DataDome (auch Sitemap und robots.txt). Der Sync läuft darum im eigenen Browser: eine Coop-Seite öffnen, Lesezeichen klicken, «Automatisch weiter». Das Lesezeichen lädt die Kategorien dann selbst nacheinander und findet dabei neue Kategorien.';
    }
}

return new ShopCoop();
