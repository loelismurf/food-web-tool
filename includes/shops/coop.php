<?php
/**
 * Coop (coop.ch). Produkt-URL: .../p/<Artikelnummer>, z.B.
 * https://www.coop.ch/de/lebensmittel/fruechte-gemuese/fruechte/bananen/naturaplan-bio-fairtrade-bananen-ca/p/6495669
 * Listen: Kategorieseiten (.../c/<id>) und Suchseiten.
 *
 * Server-Abruf (Stand Dez 2026): Die Webseiten von coop.ch sind mit DataDome geschuetzt (403 fuer den Server).
 * Die Schnittstelle der Coop-App (https://www.coop.ch/rest/v2/coopathome, SAP Commerce OCC) ist es nicht und
 * antwortet auch auf den ehrlichen User-Agent von Riko (keine Tarnung als App oder Browser). robots.txt sperrt
 * /rest/ nicht; Crawl-delay 5 s gilt trotzdem. Sie ist nicht offiziell dokumentiert und kann sich aendern.
 *  - Sortiment: /products/category/supermarket?currentPage=N&pageSize=500&language=de (alle Lebensmittel,
 *    ~11'500 Produkte, hoechstens 500 pro Seite -> ~24 Abrufe). Full Sync «server» beginnt dort und haengt
 *    die Folgeseiten an; am Ende kommen die Seiten als Listen in die taegliche Aktualisierung.
 *  - Einzelprodukt: /products/<Artikelnummer>?language=de (404 = gibt es nicht mehr).
 *  - Felder: code, title, price.value, content + contentUnit (Packung), basePrice/baseCapacity/basePriceUnit
 *    (Grundpreis), originText (Marke), ean, categoryPathForTracking.
 * Sperrt Coop die Schnittstelle einmal, meldet der Crawler «gesperrt» (kein Umgehen); dann bleiben die Wege
 * im Browser:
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
    public function crawl_delay(): float { return 5.0; }

    private const API = 'https://www.coop.ch/rest/v2/coopathome';
    private const API_SEITE = 500; // mehr liefert Coop nicht pro Seite

    /** URL der Schnittstelle? (Produkte einer Kategorie) */
    private function ist_api_liste(string $url): bool
    {
        return $this->erkennt($url) && (bool) preg_match('#^/rest/v2/coopathome/products/category/[A-Za-z0-9_]+$#', (string) parse_url($url, PHP_URL_PATH));
    }

    /** JSON der Schnittstelle holen (ehrlicher User-Agent, robots.txt, Sperren -> ShopGesperrt) */
    private function api_json(string $url): array
    {
        $alt = $this->http_header;
        $this->http_header = array_merge($alt, ['Accept: application/json']);
        try {
            $body = $this->seite_holen($url);
        } finally {
            $this->http_header = $alt;
        }
        $j = json_decode($body, true);
        if (!is_array($j)) { throw new RuntimeException('Coop-Schnittstelle: keine gültige Antwort'); }
        return $j;
    }

    /** Kategorie-Seite der Schnittstelle: gespeicherte URL (nur currentPage) + Seitengroesse und Sprache */
    private function api_liste(string $url): array
    {
        $teile = explode('?', $url, 2);
        parse_str($teile[1] ?? '', $q);
        $seite = max(0, (int) ($q['currentPage'] ?? 0));
        $j = $this->api_json($teile[0] . '?' . http_build_query(['currentPage' => $seite, 'pageSize' => self::API_SEITE, 'language' => 'de']));
        $produkte = [];
        foreach ((array) ($j['products'] ?? []) as $p) {
            $x = is_array($p) ? $this->api_produkt($p) : null;
            if ($x) { $produkte[$x['nummer']] = $x; }
        }
        $total = (int) ($j['pagination']['totalPages'] ?? 0);
        $weiter = $seite + 1 < $total && $produkte ? $teile[0] . '?currentPage=' . ($seite + 1) : null;
        return [array_values($produkte), $weiter];
    }

    /** Produkt der Schnittstelle -> Produkt-Array der App */
    private function api_produkt(array $p): ?array
    {
        $nr = (string) ($p['code'] ?? '');
        $name = trim((string) ($p['title'] ?? $p['name'] ?? ''));
        if (!preg_match('/^\d{4,20}$/', $nr) || $name === '') { return null; }
        $preis = isset($p['price']['value']) && is_numeric($p['price']['value']) && $p['price']['value'] > 0 ? (float) $p['price']['value'] : null;
        $pack = null;
        if (isset($p['content']) && is_scalar($p['content']) && isset($p['contentUnit']) && is_string($p['contentUnit'])) {
            $pack = shop_packung_parsen($p['content'] . ' ' . $p['contentUnit']);
        }
        $pack ??= shop_packung_parsen($name);
        if (!$pack && $preis !== null && isset($p['basePrice']['value'], $p['basePriceUnit']) && is_numeric($p['basePrice']['value'])) {
            $pack = shop_packung_aus_grundpreis($preis, $p['basePrice']['value'] . '/' . ($p['baseCapacity'] ?? '') . (string) $p['basePriceUnit']);
        }
        $kat = preg_replace('#^lebensmittel/#', '', (string) ($p['categoryPathForTracking'] ?? ''));
        $ean = isset($p['ean']) && preg_match('/^\d{8,14}$/', (string) $p['ean']) ? (string) $p['ean'] : null;
        return [
            'nummer' => $nr, 'name' => shop_text($name, 250), 'marke' => shop_text((string) ($p['originText'] ?? ''), 120) ?: null,
            'url' => $this->produkt_url($nr), 'packung_menge' => $pack[0] ?? null, 'packung_einheit' => $pack[1] ?? null,
            'preis' => $preis, 'gtin' => $ean, 'kategorie' => $kat !== '' ? mb_substr(str_replace('/', ' / ', $kat), 0, 250) : null,
        ];
    }

    public function produkt_abrufen(string $nummer, ?string $url = null): array
    {
        $p = $this->api_produkt($this->api_json(self::API . '/products/' . rawurlencode($nummer) . '?language=de'));
        if (!$p || $p['preis'] === null) { throw new RuntimeException('Keine Produktdaten von der Coop-Schnittstelle (Produkt evtl. nicht mehr online)'); }
        return $p;
    }

    public function liste_abrufen(string $url): array
    {
        return $this->ist_api_liste($url) ? $this->api_liste($url)[0] : parent::liste_abrufen($url);
    }

    public function sync_url(string $url, string $art): array
    {
        if (!$this->ist_api_liste($url)) { return parent::sync_url($url, $art); }
        [$produkte, $weiter] = $this->api_liste($url);
        return ['produkte' => $produkte, 'katalog' => [], 'urls' => $weiter ? [[$weiter, 'liste']] : []];
    }

    public function nummer_aus_url(string $url): ?string
    {
        if (!$this->erkennt($url)) { return null; }
        return preg_match('~/p/(\d{4,})(?:[/?#]|$)~', $url, $m) ? $m[1] : null;
    }

    public function ist_liste(string $url): bool
    {
        return $this->ist_api_liste($url) || ($this->erkennt($url) && $this->nummer_aus_url($url) === null && (bool) preg_match('#/(c/|search|suche)#', $url));
    }

    public function produkt_url(string $nummer): string
    {
        return 'https://www.coop.ch/de/p/' . rawurlencode($nummer);
    }

    public function sync_modus(): string { return 'server'; }

    /** Alle Lebensmittel ueber die Schnittstelle der App (Folgeseiten haengt sync_url an) */
    public function sync_start(): array
    {
        return [[self::API . '/products/category/supermarket?currentPage=0', 'liste']];
    }

    public function sync_url_erlaubt(string $url): bool
    {
        if ($this->ist_api_liste($url)) { return true; }
        $pfad = (string) parse_url($url, PHP_URL_PATH);
        return $this->erkennt($url) && (bool) preg_match('#^/de(/|$)#', $pfad) && !preg_match('#/(search|suche)#', $url)
            && !preg_match('#/(mein-coop|weinwissen|winefinder|mondovino-club|meine-weine)/#', $pfad);
    }

    /** Lebensmittel zuerst, Haushalt/Verbrauchsmaterial danach, der Rest (Wein, Kosmetik, Tierwelt ...) am Schluss */
    public function sync_prioritaet(string $url): int
    {
        $pfad = (string) parse_url($url, PHP_URL_PATH);
        if ($this->ist_api_liste($url) || str_contains($pfad, '/lebensmittel/')) { return 0; }
        if (preg_match('#/haushalt-tier/(c/|haushalt-kueche|reinigung-putzen|waschen-textilpflege|toiletten-haushaltpapier|buero-papeterie|elektroartikel-batterien)#', $pfad)) { return 3; }
        return 8;
    }

    /** Die Kategorieseiten enthalten die Produkte samt Preis im HTML (data-pagecontent-json) */
    public function browser_lesen(): string { return 'fetch'; }

    public function sync_hinweis(): string
    {
        return 'Der Server liest das ganze Lebensmittel-Sortiment über die Schnittstelle der Coop-App (rund 11\'500 Produkte, 500 pro Abruf, 5 s Pause, also etwa 3 Minuten). Danach aktualisiert der tägliche Lauf die Preise. Die Webseiten selbst sind mit DataDome geschützt; sperrt Coop einmal auch die Schnittstelle, bleibt das Lesezeichen «Coop-Sortiment → Riko».';
    }
}

return new ShopCoop();
