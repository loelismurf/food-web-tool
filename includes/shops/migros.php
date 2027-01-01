<?php
/**
 * Migros (migros.ch). Produkt-URL: /de/product/<migrosId>, z.B. https://www.migros.ch/de/product/103322300000
 * Listen: Kategorieseiten (/de/category/<slug>[/<slug> ...]) und Angebote.
 *
 * Die Webseite wird erst im Browser aufgebaut (Angular); das HTML enthaelt keine Preise. Die Daten holt die
 * Seite von der Schnittstelle der Webseite (Stand Dez 2026, nicht offiziell dokumentiert):
 *  - Gast-Token: GET /authentication/public/v1/api/guest?authorizationNotRequired=true -> Header «leshopch».
 *    Jede Besucherin bekommt so einen anonymen Token, ohne Schluessel aus dem JavaScript. Entscheid des Users
 *    (Dez 2026): erlaubt, solange er mit dem ehrlichen User-Agent von Riko kommt. Laeuft er ab (401), wird er
 *    einmal neu geholt; ein zweites 401 gilt als Sperre.
 *  - Kategorie aus dem Adress-Teil: GET /product-display/public/v1/categories-breadcrumb?slug=<pfad>
 *    (ganzer Pfad, z.B. pasta-wurzmittel-konserven/gewurze-saucen) -> id.
 *  - Produkte einer Kategorie samt Unterkategorien: POST /product-display/public/web/v1/products/category/<id>/search
 *    {from, limit <= 1000} -> productIds (uid), numberOfProducts.
 *  - Produktkarten: POST /product-display/public/v4/product-cards {offerFilter, productFilter: {uids|migrosIds}},
 *    hoechstens 500 pro Abruf. Felder: uid, migrosId, title («Marke · Name»), brand, gtins, breadcrumb,
 *    offer.quantity («3l», «6 x 1.5l»), offer.price.effectiveValue
 *    (regulaerer Preis; Aktionen stehen separat in offer.promotionPrice und werden nicht genommen),
 *    offer.price.unitPrice (Grundpreis).
 *
 * Regionen = Genossenschaften (regionen()). Suche und Karten bekommen die Genossenschaft als regionId/region:
 * Die Suche liefert deren Sortiment, die Karten deren Preise. Mit «national» fehlt bei regionalen Produkten
 * (Gemuese, Brot ...) der Preis; mit einer Genossenschaft melden alle Karten offer.type STANDARD, und auch
 * gewoehnliche Produkte koennen anders kosten (Dez 2026, Fruechte Aare/Ostschweiz: 9 von 407 Preisen anders,
 * 57 nur in Aare, 36 nur in Ostschweiz). Darum liest der Crawler jede Region vollstaendig:
 * Standard-Region MIGROS_GENOSSENSCHAFT (gmaa) -> shop_produkte.preis, jede weitere Region, die ein Verein oder
 * Plan gewaehlt hat (migros_regionen_in_gebrauch) -> 'region_preise' -> shop_preise_region. Pro Region und
 * Kategorieseite 1 Suche + 2 Kartenabrufe. Die Kosten nehmen den Preis der Region des Plans.
 * robots.txt sperrt diese Pfade nicht und hat keinen Crawl-delay. Riko haelt trotzdem 1 s zwischen zwei Abrufen
 * ein (plus die Pause des Syncs zwischen den Seiten). Bei 403/429 oder Bot-Schutz: «gesperrt», kein Umgehen;
 * dann bleibt der Browser-Sync mit dem Lesezeichen (browser_start): Die Person liest die Hauptkategorien im eigenen
 * Browser, 100 Produkte pro Seite, Folgeseiten ueber die Links «?page=N».
 *
 * Full Sync «server»: Sitemap -> nur Hauptkategorien (Lebensmittel und Haushalt), pro Kategorie 1000 Produkte
 * pro Seite (Folgeseite «?from=1000»). Eine Seite = 1 Suche + 2 Kartenabrufe. Die Seiten kommen danach als
 * Listen in die taegliche Aktualisierung. Gespeicherte Kategorieseiten der Webseite («?page=N», 100 pro Seite)
 * liest liste_abrufen() ebenfalls ueber die Schnittstelle.
 */

declare(strict_types=1);

final class ShopMigros extends ShopModul
{
    public function code(): string { return 'migros'; }
    public function name(): string { return 'Migros'; }
    public function farbe(): string { return '#ff6600'; }
    public function basis_url(): string { return 'https://www.migros.ch'; }

    private const API = 'https://www.migros.ch';
    private const SEITE = 1000;      // Produkt-IDs pro Suche (mehr lehnt Migros ab)
    private const SEITE_WEB = 100;   // Produkte pro Seite auf der Webseite («?page=N»)
    private const KARTEN = 500;      // Produktkarten pro Abruf (mehr lehnt Migros ab)
    private const API_PAUSE = 1.0;   // Sekunden zwischen zwei eigenen Abrufen
    private const MAX_PRIO_SYNC = 3; // Full Sync: Lebensmittel (0) und Haushalt (3)
    /** Genossenschaften; regionale Produkte haben nur mit einer davon einen Preis («national» liefert ~10 % ohne Preis) */
    private const GENOSSENSCHAFTEN = [
        'gmaa' => 'Aare (Bern, Aargau, Solothurn)', 'gmzh' => 'Zürich', 'gmos' => 'Ostschweiz', 'gmlu' => 'Luzern (Zentralschweiz)',
        'gmbs' => 'Basel', 'gmge' => 'Genf', 'gmnf' => 'Neuenburg-Freiburg', 'gmvd' => 'Waadt', 'gmvs' => 'Wallis', 'gmti' => 'Tessin',
    ];
    private const STANDARD_REGION = 'gmaa';
    /** Hauptkategorien: Lebensmittel (Prio 0) und Haushalt (Prio 3) */
    private const LEBENSMITTEL = ['fruchte-gemuse', 'brot-backwaren-fruhstuck', 'milchprodukte-eier-frische-ferti', 'fleisch-fisch', 'pasta-wurzmittel-konserven',
        'tiefkuhlprodukte', 'getranke-kaffee-tee', 'snacks-sussigkeiten'];
    private const HAUSHALT = ['reinigung-waschepflege-haushalt', 'kuche-wohnbereich', 'papeterie-buro-elektronikzubehor', 'spiele-hobbys-partybedarf'];

    private ?string $token = null;
    private float $letzterAbruf = 0.0;
    /** Kategorie-Pfad -> id */
    private array $kategorien = [];

    // ------------------------------------------------------------------ Regionen
    public function regionen(): array { return self::GENOSSENSCHAFTEN; }

    /** MIGROS_GENOSSENSCHAFT aus der .env, sonst Aare */
    public function standard_region(): string
    {
        $g = strtolower(trim((string) env('MIGROS_GENOSSENSCHAFT', self::STANDARD_REGION)));
        return isset(self::GENOSSENSCHAFTEN[$g]) ? $g : self::STANDARD_REGION;
    }

    /** Regionen, die der Crawler liest: Standard zuerst, dann die von Vereinen und Plaenen gewaehlten */
    public function regionen_aktiv(): array
    {
        $r = [$this->standard_region()];
        if (function_exists('migros_regionen_in_gebrauch')) {
            foreach (migros_regionen_in_gebrauch() as $x) { if (isset(self::GENOSSENSCHAFTEN[$x])) { $r[] = $x; } }
        }
        return array_values(array_unique($r));
    }

    // ------------------------------------------------------------------ Schnittstelle

    private function drosseln(): void
    {
        $warte = self::API_PAUSE - (microtime(true) - $this->letzterAbruf);
        if ($this->letzterAbruf > 0 && $warte > 0) { usleep((int) ($warte * 1e6)); }
        $this->letzterAbruf = microtime(true);
    }

    /** Anonymer Gast-Token der Webseite (Header «leshopch») */
    private function gast_token(): string
    {
        if ($this->token !== null) { return $this->token; }
        $url = self::API . '/authentication/public/v1/api/guest?authorizationNotRequired=true';
        if (!shop_robots_erlaubt($url)) { throw new ShopGesperrt('robots.txt des Ladens erlaubt diesen Abruf nicht'); }
        $this->drosseln();
        $r = shop_http_anfrage($url, ['Accept: application/json']);
        $bot = stripos($r['body'], 'cf-challenge') !== false || stripos($r['body'], 'captcha') !== false;
        if (in_array($r['status'], [401, 403, 429], true) || $bot) {
            throw new ShopGesperrt('Migros gibt keinen Gast-Zugang (HTTP ' . $r['status'] . ($bot ? ', Bot-Schutz' : '') . ')', $r['status']);
        }
        $t = (string) ($r['header']['leshopch'] ?? '');
        if ($r['status'] !== 200 || !preg_match('/^[A-Za-z0-9._-]{20,4000}$/', $t)) {
            throw new RuntimeException('Migros-Schnittstelle: kein Gast-Token erhalten (HTTP ' . $r['status'] . ')');
        }
        return $this->token = $t;
    }

    /** JSON der Schnittstelle (GET, mit $json POST). Sperren -> ShopGesperrt, 404 -> ShopNichtGefunden */
    private function api(string $pfad, ?array $json = null): array
    {
        for ($erneuert = false; ; $erneuert = true) {
            $alt = $this->http_header;
            $this->http_header = array_merge($alt, ['Accept: application/json', 'leshopch: ' . $this->gast_token(), 'migros-language: de'],
                $json !== null ? ['Content-Type: application/json'] : []);
            try {
                $this->drosseln();
                $body = $this->seite_holen(self::API . $pfad, $json !== null ? json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null);
            } catch (ShopGesperrt $e) {
                // Gast-Token abgelaufen: einmal neu holen (wie die Webseite), danach gilt die Sperre
                if ($e->getCode() === 401 && !$erneuert) { $this->token = null; continue; }
                throw $e;
            } finally {
                $this->http_header = $alt;
            }
            $j = json_decode($body, true);
            if (!is_array($j)) { throw new RuntimeException('Migros-Schnittstelle: keine gültige Antwort'); }
            return $j;
        }
    }

    /** Kategorie-Pfad aus einer Kategorieseite (/de/category/a/b) oder null */
    private function kategorie_pfad(string $url): ?string
    {
        if (!$this->erkennt($url)) { return null; }
        $pfad = (string) parse_url($url, PHP_URL_PATH);
        return preg_match('#^/de/category/([a-z0-9-]+(?:/[a-z0-9-]+)*)/?$#', $pfad, $m) ? $m[1] : null;
    }

    private function kategorie_id(string $pfad): int
    {
        if (!isset($this->kategorien[$pfad])) {
            $j = $this->api('/product-display/public/v1/categories-breadcrumb?' . http_build_query(['slug' => $pfad]));
            $id = (int) ($j['id'] ?? 0);
            if ($id <= 0) { throw new ShopNichtGefunden('Migros-Kategorie «' . $pfad . '» nicht gefunden'); }
            $this->kategorien[$pfad] = $id;
        }
        return $this->kategorien[$pfad];
    }

    /** Produktkarten zu uids oder migrosIds in einer Region (500 pro Abruf) -> rohe Karten */
    private function karten(array $ids, string $feld, string $region): array
    {
        $karten = [];
        foreach (array_chunk(array_values($ids), self::KARTEN) as $teil) {
            $j = $this->api('/product-display/public/v4/product-cards', [
                'offerFilter' => ['region' => $region, 'storeType' => 'OFFLINE'],
                'productFilter' => [$feld => $teil],
            ]);
            foreach ($j as $k) { if (is_array($k)) { $karten[] = $k; } }
        }
        return $karten;
    }

    /** Suche in einer Kategorie und Region -> [uids, Anzahl total] */
    private function suche(int $kategorie, string $region, int $from, int $limit): array
    {
        $s = $this->api('/product-display/public/web/v1/products/category/' . $kategorie . '/search', [
            'regionId' => $region, 'language' => 'de', 'sortFields' => [], 'sortOrder' => 'asc',
            'from' => $from, 'limit' => $limit, 'filters' => new stdClass(), 'enabledSponsoredProducts' => false,
        ]);
        $ids = array_values(array_map('intval', array_filter((array) ($s['productIds'] ?? []), static fn ($x) => is_int($x) || (is_string($x) && ctype_digit($x)))));
        return [$ids, (int) ($s['numberOfProducts'] ?? 0)];
    }

    /** Karte aus $region in die Produktliste uebernehmen: Standard-Region -> preis, sonst region_preise[$region] */
    private function produkt_mischen(array &$produkte, array $k, string $region): void
    {
        $p = $this->karte_produkt($k);
        if (!$p) { return; }
        $p['region_preise'] = [];
        if ($region !== $this->standard_region()) {
            if ($p['preis'] !== null) { $p['region_preise'][$region] = $p['preis']; }
            $p['preis'] = null;
        }
        $nr = $p['nummer'];
        if (!isset($produkte[$nr])) {
            $produkte[$nr] = $p;
        } else {
            $produkte[$nr]['region_preise'] += $p['region_preise'];
            $produkte[$nr]['preis'] ??= $p['preis'];
        }
    }

    /** Produktkarte -> Produkt-Array der App (Preis der Region der Karte) */
    private function karte_produkt(array $k): ?array
    {
        $nr = (string) ($k['migrosId'] ?? '');
        if (!preg_match('/^\d{6,20}$/', $nr)) { return null; }
        $titel = is_string($k['title'] ?? null) ? str_replace('·', ' ', $k['title']) : (string) ($k['name'] ?? ''); // «M-Classic · HOLL-Rapsöl»
        $name = shop_text($titel, 250);
        if ($name === '') { return null; }
        $o = is_array($k['offer'] ?? null) ? $k['offer'] : [];
        $pr = is_array($o['price'] ?? null) ? $o['price'] : [];
        $wert = $pr['effectiveValue'] ?? $pr['advertisedValue'] ?? null; // regulaerer Preis (Aktion: promotionPrice)
        $preis = ($o['displayPrice'] ?? true) !== false && is_numeric($wert) && (float) $wert > 0 ? round((float) $wert, 2) : null;
        $menge = is_string($o['quantity'] ?? null) ? $o['quantity'] : '';
        $pack = ($menge !== '' ? shop_packung_parsen($menge) : null) ?? shop_packung_parsen($name);
        if (!$pack && $preis !== null && isset($pr['unitPrice']['value'], $pr['unitPrice']['unit']) && is_numeric($pr['unitPrice']['value'])) {
            $pack = shop_packung_aus_grundpreis($preis, $pr['unitPrice']['value'] . '/' . $pr['unitPrice']['unit']);
        }
        $kat = [];
        foreach ((array) ($k['breadcrumb'] ?? []) as $b) {
            if (is_array($b) && is_string($b['name'] ?? null) && trim($b['name']) !== '') { $kat[] = trim($b['name']); }
        }
        $gtin = (string) (((array) ($k['gtins'] ?? []))[0] ?? '');
        $url = is_string($k['productUrls'] ?? null) && $this->nummer_aus_url($k['productUrls']) === $nr ? $k['productUrls'] : $this->produkt_url($nr);
        $p = $this->produkt($nr, $name, is_string($k['brand'] ?? null) && $k['brand'] !== '' ? $k['brand'] : null, $url, $preis, $pack[0] ?? null, $pack[1] ?? null);
        $p['gtin'] = preg_match('/^\d{8,14}$/', $gtin) ? $gtin : null;
        $p['kategorie'] = $kat ? mb_substr(implode(' / ', $kat), 0, 250) : null;
        return $p;
    }

    /**
     * Kategorieseite ueber die Schnittstelle -> [Produkte, Folgeseite|null].
     * «?from=N»: 1000 Produkte ab N (Sync). «?page=N»: wie die Webseite, 100 pro Seite (gespeicherte Listen).
     */
    private function api_liste(string $url, string $pfad): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $webSeite = isset($q['page']) && is_string($q['page']) && (int) $q['page'] > 0;
        $from = $webSeite ? ((int) $q['page'] - 1) * self::SEITE_WEB : max(0, (int) ($q['from'] ?? 0));
        $limit = $webSeite ? self::SEITE_WEB : self::SEITE;
        $kategorie = $this->kategorie_id($pfad);
        $produkte = [];
        $weiter = false;
        foreach ($this->regionen_aktiv() as $region) {
            [$ids, $total] = $this->suche($kategorie, $region, $from, $limit);
            $weiter = $weiter || ($ids && $from + $limit < $total);
            foreach ($ids ? $this->karten($ids, 'uids', $region) : [] as $k) { $this->produkt_mischen($produkte, $k, $region); }
        }
        $naechste = !$webSeite && $weiter ? 'https://www.migros.ch/de/category/' . $pfad . '?from=' . ($from + $limit) : null;
        return [array_values($produkte), $naechste];
    }

    // ------------------------------------------------------------------ Crawler
    public function produkt_abrufen(string $nummer, ?string $url = null): array
    {
        if (!preg_match('/^\d{6,20}$/', $nummer)) { throw new RuntimeException('Keine Produktdaten: ungültige Migros-Nummer'); }
        $produkte = [];
        foreach ($this->regionen_aktiv() as $region) {
            foreach ($this->karten([$nummer], 'migrosIds', $region) as $k) { $this->produkt_mischen($produkte, $k, $region); }
        }
        $p = $produkte[$nummer] ?? null;
        if (!$p) { throw new ShopNichtGefunden('Produkt nicht mehr im Migros-Sortiment'); }
        if ($p['preis'] === null && !$p['region_preise']) { throw new RuntimeException('Keine Produktdaten: Migros zeigt für dieses Produkt keinen Preis'); }
        return $p;
    }

    public function liste_abrufen(string $url): array
    {
        $pfad = $this->kategorie_pfad($url);
        return $pfad !== null ? $this->api_liste($url, $pfad)[0] : parent::liste_abrufen($url);
    }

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

    // ------------------------------------------------------------------ Full Sync
    public function sync_modus(): string { return 'server'; }

    public function sync_start(): array
    {
        return [['https://www.migros.ch/sitemap.xml', 'sitemap']];
    }

    public function sync_url(string $url, string $art): array
    {
        $pfad = $art === 'liste' ? $this->kategorie_pfad($url) : null;
        if ($pfad === null) { return parent::sync_url($url, $art); }
        [$produkte, $weiter] = $this->api_liste($url, $pfad);
        return ['produkte' => $produkte, 'katalog' => [], 'urls' => $weiter ? [[$weiter, 'liste']] : []];
    }

    /** Aus der Sitemap nur die Hauptkategorien (Lebensmittel, Haushalt); die Suche liefert die Unterkategorien mit */
    public function sitemap_lesen(string $xml): array
    {
        $erg = parent::sitemap_lesen($xml);
        $erg['katalog'] = [];
        $erg['urls'] = array_values(array_filter($erg['urls'], function (array $u): bool {
            $pfad = $this->kategorie_pfad($u[0]);
            return $u[1] === 'liste' && $pfad !== null && !str_contains($pfad, '/') && $this->sync_prioritaet($u[0]) <= self::MAX_PRIO_SYNC;
        }));
        return $erg;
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
        if (in_array($haupt, self::LEBENSMITTEL, true)) { return 0; }
        if (in_array($haupt, self::HAUSHALT, true)) { return 3; }
        return 8;
    }

    /** Browser-Sync: feste Hauptkategorien, denn bei einer Sperre bekommt der Server auch die Sitemap nicht */
    public function browser_start(): array
    {
        return array_map(static fn ($k) => 'https://www.migros.ch/de/category/' . $k, array_merge(self::LEBENSMITTEL, self::HAUSHALT));
    }

    /** Nur Hauptkategorien und ihre Folgeseiten: Sie enthalten alle Produkte der Unterkategorien. «?page=1» = Einstiegsseite. */
    public function browser_url_erlaubt(string $url): bool
    {
        $pfad = $this->kategorie_pfad($url);
        if ($pfad === null || str_contains($pfad, '/') || $this->sync_prioritaet($url) > self::MAX_PRIO_SYNC) { return false; }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        return ($q['page'] ?? '') !== '1';
    }

    public function browser_hinweis(): string
    {
        return 'Wichtig: Auf migros.ch zuerst oben «Region wählen» und «' . self::GENOSSENSCHAFTEN[$this->standard_region()]
            . '» einstellen. Ohne Region fehlen regionale Preise (vor allem Früchte und Gemüse), und Riko speichert alles als Preise dieser Standard-Region.'
            . ' Andere Regionen und die tägliche Aktualisierung gehen nur über den Server.';
    }

    public function sync_hinweis(): string
    {
        $namen = array_map(fn ($r) => self::GENOSSENSCHAFTEN[$r] . ($r === $this->standard_region() ? ' (Standard)' : ''), $this->regionen_aktiv());
        return 'Der Server liest Lebensmittel und Haushalt über die Schnittstelle der Migros-Webseite (anonymer Gast-Zugang, rund 15\'000 Produkte, 1000 pro Seite, 1 s zwischen den Abrufen, also etwa 2 Minuten, jede weitere Region gleich viel dazu). Regionen: ' . implode(', ', $namen) . '. Weitere Regionen kommen dazu, sobald ein Verein oder Plan sie wählt; ihre Preise kommen mit dem nächsten täglichen Lauf. Genommen wird der reguläre Preis, nicht der Aktionspreis. Sperrt Migros den Server, geht es mit «Im Browser lesen» und dem Lesezeichen weiter.';
    }

    /** Migros-Kacheln (Lesezeichen): «4 Franken 95, | M-Classic | Schweizer Rapsöl | 1 l | 4.95» – Marke separat */
    protected function produkt_aus_kachel(string $href, string $text, string $label = ''): ?array
    {
        $p = parent::produkt_aus_kachel($href, preg_replace(['/(\d+|ein)\s*Franken\s*\d*,?/iu', '/\d+\s*Rappen\s*pro\s*[^|]*/u', '/\bab\s*\d+\s*(Stück|Stk)\b\.?/iu'], ' ', $text), $label);
        if ($p && $p['marke'] === null && preg_match('/^(M-Classic|M-Budget|Migros Bio|Bio|Anna\'s Best|Léger|Sélection|Migros Daily|V-Love|Alnatura|Aproz|Frey|Farmer|Délifit)\s+(.+)$/u', $p['name'], $m)) {
            $p['marke'] = $m[1];
        }
        // Aktion: wie der Server den regulaeren Preis nehmen («2.65 | statt | 3.95», auch «Ab 2 Stück»)
        if ($p && preg_match('/\bstatt\b[\s|]*(\d{1,4})[.,](\d{2})(?!\d)/iu', $text, $m)) { $p['preis'] = round((float) ($m[1] . '.' . $m[2]), 2); }
        return $p;
    }
}

return new ShopMigros();
