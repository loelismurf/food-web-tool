<?php
/**
 * Gemeinsame Basis aller Laden-Module (Crawler). Jedes Modul liegt in einer eigenen Datei
 * (includes/shops/<code>.php), erbt von ShopModul und ueberschreibt nur, was beim Laden anders ist:
 * URL-Muster, Artikelnummer, Kacheltext.
 *
 * Datenquellen eines Moduls (in dieser Reihenfolge):
 *  1. Crawler: oeffentliche Produkt- oder Listenseite per HTTP GET (ehrlicher User-Agent, robots.txt,
 *     Pause zwischen Abrufen). Gelesen werden schema.org-Daten (JSON-LD «Product») und Produktkacheln.
 *     Antwortet der Laden mit einer Sperre (403/429, Captcha, Bot-Schutz), bricht das Modul fuer
 *     diesen Lauf ab und meldet «gesperrt». Es gibt keine Umgehungsversuche.
 *  2. Browser-Import: Ein Lesezeichen liest die Seite, die man selbst im Browser geoeffnet hat,
 *     und gibt die Produktdaten an die App weiter (browser_parsen).
 *  3. Manuell: Preis von Hand erfassen.
 *
 * Ein Produkt ist ein Array:
 *  ['nummer', 'name', 'marke', 'url', 'packung_menge', 'packung_einheit' (g|ml|Stk), 'preis', 'gtin', 'kategorie']
 * Laeden mit Regionen (regionen()) duerfen zusaetzlich 'region_preise' liefern ([region => preis] fuer die
 * Regionen ausser der Standard-Region); 'preis' ist der Preis der Standard-Region (null = dort nicht erhaeltlich).
 */

declare(strict_types=1);

/** Der Laden hat den Abruf gesperrt (Bot-Schutz, Captcha, 403/429) oder robots.txt verbietet ihn. */
final class ShopGesperrt extends RuntimeException {}

/** Die Seite gibt es nicht (mehr). */
final class ShopNichtGefunden extends RuntimeException {}

abstract class ShopModul
{
    abstract public function code(): string;

    abstract public function name(): string;

    /** Farbe fuer die Anzeige */
    public function farbe(): string { return '#4b5563'; }

    /** Basis-URL des Ladens (fuer robots.txt und Hinweise) */
    abstract public function basis_url(): string;

    /** Artikelnummer aus einer Produkt-URL des Ladens, sonst null */
    abstract public function nummer_aus_url(string $url): ?string;

    /** Ist die URL eine Listen-/Kategorieseite dieses Ladens? */
    public function ist_liste(string $url): bool { return false; }

    /** URL einer Produktseite aus der Nummer (falls keine gespeicherte URL vorhanden) */
    abstract public function produkt_url(string $nummer): string;

    /**
     * Gibt es fuer diesen Laden das Lesezeichen «Sortiment → Riko», das alle Kategorieseiten im Browser liest?
     * Dann nimmt die App postMessage-Daten von dieser Herkunft (basis_url) an.
     */
    public function hat_sammler(): bool { return false; }

    /** Kann das Modul ueberhaupt automatisch abrufen? (eigen/manuell: nein) */
    public function kann_abrufen(): bool { return true; }

    /** Mindestpause zwischen zwei Abrufen in Sekunden (Crawl-delay der robots.txt); gilt auch bei kleinerer Einstellung */
    public function crawl_delay(): float { return 0.0; }

    /** Regionen mit eigenen Preisen (z.B. Migros-Genossenschaften): [code => Name]. Leer = ein Preis fuer alle. */
    public function regionen(): array { return []; }

    /** Region fuer Plaene und Vereine ohne eigene Wahl (ihr Preis steht in shop_produkte.preis) */
    public function standard_region(): ?string { return null; }

    /** Gehoert die URL zu diesem Laden? Nur https (kein javascript:, kein Port, keine Zugangsdaten), siehe shop_url_sicher() */
    public function erkennt(string $url): bool
    {
        if (!shop_url_sicher($url)) { return false; }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $basis = preg_replace('/^www\./', '', strtolower((string) parse_url($this->basis_url(), PHP_URL_HOST)));
        return $host === $basis || str_ends_with($host, '.' . $basis);
    }

    // ------------------------------------------------------------------ Crawler
    /** Ein Produkt abrufen. Wirft ShopGesperrt / ShopNichtGefunden / RuntimeException. */
    public function produkt_abrufen(string $nummer, ?string $url = null): array
    {
        // Gespeicherte Adresse nur verwenden, wenn sie zum Laden gehoert (sonst wuerde der Server fremde Adressen abrufen)
        $url = $url && $this->erkennt($url) ? $url : $this->produkt_url($nummer);
        $html = $this->seite_holen($url);
        $treffer = null;
        foreach ($this->html_parsen($html, $url) as $p) {
            if ($p['nummer'] === $nummer) { $treffer = $p; break; }
            $treffer ??= $p; // Produktseite ohne Nummer im JSON-LD: erstes Produkt
        }
        if (!$treffer || $treffer['preis'] === null) {
            throw new RuntimeException('Keine Produktdaten auf der Seite gefunden (Seite wird evtl. erst im Browser aufgebaut)');
        }
        $treffer['nummer'] = $nummer;
        $treffer['url'] = $url;
        return $treffer;
    }

    /** Alle Produkte einer Listen-/Kategorieseite */
    public function liste_abrufen(string $url): array
    {
        return $this->html_parsen($this->seite_holen($url), $url);
    }

    /** HTML -> Produkte (JSON-LD und Kacheln) */
    public function html_parsen(string $html, string $url): array
    {
        $produkte = [];
        foreach (shop_jsonld_produkte($html) as $ld) {
            $p = $this->produkt_aus_ld($ld, $url);
            if ($p) { $produkte[$p['nummer']] = $p; }
        }
        foreach (shop_html_kacheln($html, $url) as $k) {
            $p = $this->produkt_aus_kachel($k['href'], $k['text'], $k['label'] ?? '');
            if ($p && !isset($produkte[$p['nummer']])) { $produkte[$p['nummer']] = $p; }
        }
        return array_values($produkte);
    }

    // ------------------------------------------------------------------ Full Sync
    /**
     * Wie kommt der Full Sync an alle Produkte?
     *  'server'  = der Server liest Sitemaps und Kategorieseiten (in Schritten, Cron oder offener Admin-Tab)
     *  'browser' = die Seiten werden im eigenen Browser geoeffnet und mit dem Lesezeichen eingelesen
     *              (Bot-Schutz oder Preise erst im Browser). Der Server liest hoechstens die Sitemap.
     *  ''        = kein Sync (eigene Preise)
     */
    public function sync_modus(): string { return $this->kann_abrufen() ? 'server' : ''; }

    /** Einstiegspunkte des Full Syncs: [[url, art]], art = sitemap | liste */
    public function sync_start(): array { return []; }

    /** Darf die URL in die Warteschlange (z.B. nur deutsche Seiten)? */
    public function sync_url_erlaubt(string $url): bool { return $this->erkennt($url); }

    /** Reihenfolge in der Warteschlange: 0 = zuerst (Lebensmittel), 5 = normal, 9 = zuletzt */
    public function sync_prioritaet(string $url): int { return 5; }

    /** Browser-Sync, Modus «Automatisch» im Lesezeichen: 'fetch' (Produkte stehen im HTML) oder 'rahmen' (Seite im iframe aufbauen) */
    public function browser_lesen(): string { return 'rahmen'; }

    /**
     * Einstiegsseiten des Browser-Syncs als Rueckweg, wenn der Laden den Server sperrt: [url, ...].
     * Der Server ruft dafuer nichts ab (auch keine Sitemap). Leer = kein Browser-Sync fuer diesen Laden.
     */
    public function browser_start(): array { return []; }

    /** Darf ein vom Lesezeichen gemeldeter Link in die Warteschlange des Browser-Syncs? */
    public function browser_url_erlaubt(string $url): bool { return $this->ist_liste($url) && $this->sync_url_erlaubt($url); }

    /** Hinweis zum Browser-Sync fuer den Admin-Bereich */
    public function browser_hinweis(): string { return ''; }

    /** Kurzer Hinweis fuer den Admin-Bereich */
    public function sync_hinweis(): string { return ''; }

    /**
     * Eine URL des Syncs verarbeiten.
     * -> ['produkte' => [Produkt mit Preis ...], 'katalog' => [[nummer, name, url] ...], 'urls' => [[url, art] ...]]
     * katalog = Produkte ohne Preis (z.B. aus der Sitemap); sie werden nur neu angelegt, nie ueberschrieben.
     */
    public function sync_url(string $url, string $art): array
    {
        $inhalt = $this->seite_holen($url);
        if ($art === 'sitemap') { return $this->sitemap_lesen($inhalt); }
        return ['produkte' => $this->html_parsen($inhalt, $url), 'katalog' => [], 'urls' => $this->listen_links($inhalt, $url)];
    }

    /** Sitemap(-Index) -> weitere Sitemaps, Produkte (Katalog) und Listenseiten */
    public function sitemap_lesen(string $xml): array
    {
        $erg = ['produkte' => [], 'katalog' => [], 'urls' => []];
        $istIndex = (bool) preg_match('#<sitemapindex[\s>]#i', $xml);
        if (!preg_match_all('#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]]+?)\s*(?:\]\]>)?\s*</loc>#i', $xml, $m)) { return $erg; }
        foreach ($m[1] as $loc) {
            $url = html_entity_decode(trim($loc), ENT_QUOTES | ENT_XML1, 'UTF-8');
            if (!$this->sync_url_erlaubt($url)) { continue; }
            if ($istIndex || preg_match('#sitemap[^/]*\.xml(\.gz)?$#i', $url)) { $erg['urls'][] = [$url, 'sitemap']; continue; }
            $nr = $this->nummer_aus_url($url);
            if ($nr !== null) {
                $erg['katalog'][] = ['nummer' => $nr, 'name' => $this->name_aus_url($url) ?? ($this->name() . ' ' . $nr), 'url' => $url];
            } elseif ($this->ist_liste($url)) {
                $erg['urls'][] = [$url, 'liste'];
            }
        }
        return $erg;
    }

    /** Links auf weitere Listen-/Kategorieseiten (Navigation, Unterkategorien, Seitenumbruch) */
    public function listen_links(string $html, string $basisUrl): array
    {
        $erg = [];
        if (!preg_match_all('#href\s*=\s*["\']([^"\'\#]+)#i', $html, $m)) { return []; }
        foreach (array_unique($m[1]) as $href) {
            $url = shop_url_absolut(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $basisUrl);
            if ($this->ist_liste($url) && $this->sync_url_erlaubt($url)) { $erg[] = [$url, 'liste']; }
        }
        return $erg;
    }

    /** Lesbarer Name aus dem Adress-Teil (Platzhalter, bis Preis und echter Name kommen) */
    public function name_aus_url(string $url): ?string
    {
        $pfad = (string) parse_url($url, PHP_URL_PATH);
        $teile = array_values(array_filter(explode('/', $pfad), static fn ($t) => $t !== '' && !preg_match('/^\d+$/', $t) && !in_array($t, ['p', 'product', 'produkt', 'de', 'fr', 'it', 'en'], true)));
        if (!$teile) { return null; }
        $slug = preg_replace('/-?\d{6,}$/', '', urldecode(end($teile)));
        $name = trim(preg_replace('/\s+/', ' ', str_replace(['-', '_'], ' ', $slug)));
        return $name !== '' ? mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1) : null;
    }

    // ------------------------------------------------------------------ Zugangsdaten (optional)
    /**
     * Felder fuer ein Login beim Laden, z.B. [['name' => 'benutzer', 'label' => 'E-Mail'], ['name' => 'passwort', 'label' => 'Passwort', 'geheim' => true]].
     * Leer = der Laden braucht kein Login. Nur fuer Laeden, deren Preise erst nach dem Login sichtbar sind
     * (z.B. Grosshandel). Ein Login hebt keinen Bot-Schutz auf.
     */
    public function zugang_felder(): array { return []; }

    /** Zusaetzliche HTTP-Header (z.B. Cookie nach dem Login) fuer seite_holen() */
    protected array $http_header = [];

    /** Mit den gespeicherten Zugangsdaten anmelden (setzt $http_header). Wirft RuntimeException/ShopGesperrt. */
    public function anmelden(array $zugang): void
    {
        throw new RuntimeException($this->name() . ' bietet kein Login an');
    }

    /**
     * Seite per GET holen (mit $post: POST mit diesem Inhalt, z.B. JSON fuer eine Schnittstelle).
     * Sperren und Fehler als Exception; ShopGesperrt traegt den HTTP-Status als Code.
     */
    protected function seite_holen(string $url, ?string $post = null): string
    {
        if (!$this->erkennt($url)) { throw new RuntimeException('Diese Adresse gehört nicht zu ' . $this->name()); }
        if (!shop_robots_erlaubt($url)) {
            throw new ShopGesperrt('robots.txt des Ladens erlaubt diesen Abruf nicht');
        }
        $r = shop_http_anfrage($url, $this->http_header, $post);
        $body = $r['body'];
        $bot = stripos($body, 'captcha-delivery.com') !== false || stripos($body, 'datadome') !== false
            || stripos($body, '<TITLE>Access Denied</TITLE>') !== false || stripos($body, 'cf-challenge') !== false;
        if (in_array($r['status'], [401, 403, 429], true) || $bot) {
            throw new ShopGesperrt($this->name() . ' sperrt automatische Abrufe (HTTP ' . $r['status'] . ($bot ? ', Bot-Schutz' : '') . ')', $r['status']);
        }
        if (in_array($r['status'], [404, 410], true)) { throw new ShopNichtGefunden('Seite nicht gefunden (HTTP ' . $r['status'] . ')'); }
        if ($r['status'] < 200 || $r['status'] >= 300) { throw new RuntimeException('HTTP ' . $r['status']); }
        return $body;
    }

    // ------------------------------------------------------------------ Browser-Import
    /**
     * Daten aus dem Lesezeichen (js/preise.js, LESEZEICHEN) -> Produkte.
     * $d: {url, titel, ld:[{name, sku, gtin, brand, url, price, currency, size}], k:[{href, text, label}], h1, preis_texte:[...]}
     */
    public function browser_parsen(array $d): array
    {
        $url = (string) ($d['url'] ?? '');
        $produkte = [];
        foreach ((array) ($d['ld'] ?? []) as $ld) {
            if (!is_array($ld)) { continue; }
            $p = $this->produkt_aus_ld([
                'name' => $ld['name'] ?? null, 'sku' => $ld['sku'] ?? null, 'gtin' => $ld['gtin'] ?? null,
                'brand' => $ld['brand'] ?? null, 'url' => $ld['url'] ?? null,
                'offers' => ['price' => $ld['price'] ?? null, 'priceCurrency' => $ld['currency'] ?? 'CHF'],
            ], $url, is_string($ld['size'] ?? null) && $ld['size'] !== '' ? $ld['size'] : implode(' | ', array_map('strval', (array) ($d['preis_texte'] ?? []))));
            if ($p) { $produkte[$p['nummer']] = $p; }
        }
        // Produktseite ohne JSON-LD: Titel + Preistext der Seite
        $nr = $this->nummer_aus_url($url);
        if ($nr !== null && !isset($produkte[$nr]) && !empty($d['h1'])) {
            $text = implode(' | ', array_map('strval', (array) ($d['preis_texte'] ?? [])));
            $preis = shop_preis_aus_text($text);
            if ($preis !== null) {
                $name = shop_text((string) $d['h1'], 250);
                [$menge, $einheit] = shop_packung_parsen($text) ?? shop_packung_parsen($name) ?? [null, null];
                $produkte[$nr] = $this->produkt($nr, $name, null, $url, $preis, $menge, $einheit);
            }
        }
        foreach ((array) ($d['k'] ?? []) as $k) {
            if (!is_array($k)) { continue; }
            $p = $this->produkt_aus_kachel((string) ($k['href'] ?? ''), (string) ($k['text'] ?? ''), (string) ($k['label'] ?? ''));
            if ($p && !isset($produkte[$p['nummer']])) { $produkte[$p['nummer']] = $p; }
        }
        // Strukturierte Produkte (Sortiment-Sammler, z.B. Coop: Kachel-JSON der Kategorieseiten)
        foreach ((array) ($d['s'] ?? []) as $s) {
            if (!is_array($s)) { continue; }
            $p = $this->produkt_aus_struktur($s, $url);
            if ($p) { $produkte[$p['nummer']] = $p; }
        }
        return array_values($produkte);
    }

    /**
     * Ein strukturiertes Produkt: {nr, name, marke, href, menge («2.3kg», «6 x 1.5l»), preis, grund («0.26/100g»), kat}
     * Fehlt die Packungsgroesse, wird sie aus Preis und Grundpreis berechnet.
     */
    protected function produkt_aus_struktur(array $s, string $seitenUrl): ?array
    {
        $href = is_string($s['href'] ?? null) ? shop_url_absolut($s['href'], $this->basis_url()) : '';
        if ($href !== '' && !$this->erkennt($href)) { return null; }
        $nr = $href !== '' ? $this->nummer_aus_url($href) : null;
        $nr ??= preg_match('/^\d{4,20}$/', (string) ($s['nr'] ?? '')) ? (string) $s['nr'] : null;
        $name = shop_text((string) ($s['name'] ?? ''), 250);
        if ($nr === null || $name === '') { return null; }
        $preis = is_numeric($s['preis'] ?? null) && (float) $s['preis'] > 0 ? round((float) $s['preis'], 2) : null;
        $mengeText = shop_text((string) ($s['menge'] ?? ''), 60);
        [$menge, $einheit] = ($mengeText !== '' ? shop_packung_parsen($mengeText) : null) ?? shop_packung_parsen($name) ?? [null, null];
        if ($menge === null && $preis !== null) {
            [$menge, $einheit] = shop_packung_aus_grundpreis($preis, (string) ($s['grund'] ?? '')) ?? [null, null];
        }
        $marke = shop_text((string) ($s['marke'] ?? ''), 120);
        $p = $this->produkt($nr, $name, $marke !== '' ? $marke : null, $href !== '' ? $href : $this->produkt_url($nr), $preis, $menge, $einheit);
        $kat = shop_text((string) ($s['kat'] ?? ''), 250);
        $p['kategorie'] = $kat !== '' ? $kat : null;
        return $p;
    }

    // ------------------------------------------------------------------ Parser (ueberschreibbar)
    /** schema.org Product -> Produkt. $zusatz: weiterer Text (z.B. «3 Liter») fuer die Packungsgroesse */
    protected function produkt_aus_ld(array $ld, string $seitenUrl, string $zusatz = ''): ?array
    {
        $name = shop_text((string) ($ld['name'] ?? ''), 250);
        if ($name === '') { return null; }
        $url = is_string($ld['url'] ?? null) ? $ld['url'] : '';
        if (preg_match('#^(/|http://)#i', $url)) { $url = shop_url_absolut($url, $this->basis_url()); }
        if (!$this->erkennt($url)) { $url = $seitenUrl; } // fremde Adressen und javascript:-Links nicht uebernehmen
        $nr = $this->nummer_aus_url($url) ?? $this->nummer_aus_url($seitenUrl);
        if ($nr === null) { return null; }
        $angebot = $ld['offers'] ?? [];
        if (isset($angebot[0])) { $angebot = $angebot[0]; }
        if (isset($angebot['offers'][0])) { $angebot = $angebot['offers'][0]; }
        $preis = $angebot['price'] ?? $angebot['lowPrice'] ?? null;
        $preis = is_numeric($preis) && (float) $preis > 0 ? round((float) $preis, 2) : null;
        $marke = $ld['brand'] ?? null;
        if (is_array($marke)) { $marke = $marke['name'] ?? null; }
        [$menge, $einheit] = shop_packung_parsen($zusatz) ?? shop_packung_parsen($name) ?? [null, null];
        $p = $this->produkt($nr, $name, is_string($marke) ? $marke : null, $url, $preis, $menge, $einheit);
        $gtin = (string) ($ld['gtin'] ?? $ld['gtin13'] ?? '');
        $p['gtin'] = preg_match('/^\d{8,14}$/', $gtin) ? $gtin : null;
        return $p;
    }

    /** Produktkachel einer Listenseite (Link + sichtbarer Text, Teile mit « | » getrennt) */
    protected function produkt_aus_kachel(string $href, string $text, string $label = ''): ?array
    {
        $href = preg_replace('#^http://#i', 'https://', $href);
        $nr = $this->nummer_aus_url($href);
        if ($nr === null) { return null; }
        $preis = shop_preis_aus_text($text);
        if ($preis === null) { return null; }
        $name = $this->kachel_name($text, $label);
        if ($name === '') { return null; }
        [$menge, $einheit] = shop_packung_parsen($text) ?? shop_packung_parsen($name) ?? [null, null];
        return $this->produkt($nr, $name, null, $href, $preis, $menge, $einheit);
    }

    /** Name aus dem Kacheltext: aria-label, sonst laengster Teil ohne Preis/Menge */
    protected function kachel_name(string $text, string $label): string
    {
        if (trim($label) !== '') { return shop_text($label, 250); }
        $beste = '';
        foreach (array_map('trim', explode('|', $text)) as $teil) {
            if ($teil === '' || preg_match('/\d/', $teil) || mb_strlen($teil) < 3) { continue; }
            if (preg_match('/^(neu|aktion|bio|zur liste|in den warenkorb|zur einkaufsliste|statt)/i', $teil)) { continue; }
            if (mb_strlen($teil) > mb_strlen($beste)) { $beste = $teil; }
        }
        return shop_text($beste, 250);
    }

    protected function produkt(string $nr, string $name, ?string $marke, ?string $url, ?float $preis, ?float $menge, ?string $einheit): array
    {
        return [
            'nummer' => $nr, 'name' => $name, 'marke' => $marke !== null ? shop_text($marke, 120) : null, 'url' => $url,
            'packung_menge' => $menge, 'packung_einheit' => $einheit, 'preis' => $preis, 'gtin' => null, 'kategorie' => null,
        ];
    }

    /** Fuer die Oberflaeche */
    public function info(): array
    {
        return ['code' => $this->code(), 'name' => $this->name(), 'farbe' => $this->farbe(), 'basis_url' => $this->basis_url(), 'automatisch' => $this->kann_abrufen(),
            'sync_modus' => $this->sync_modus(), 'sync_hinweis' => $this->sync_hinweis(), 'zugang_felder' => $this->zugang_felder(), 'sammler' => $this->hat_sammler(),
            'browser_sync' => $this->sync_modus() === 'browser' || (bool) $this->browser_start(), 'browser_hinweis' => $this->browser_hinweis(),
            'regionen' => (object) $this->regionen(), 'standard_region' => $this->standard_region()];
    }
}

// ====================================================================== Helfer
function shop_text(string $s, int $max): string
{
    $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    return mb_substr($s, 0, $max);
}

function shop_user_agent(): string
{
    $url = env('APP_URL');
    return 'riko-menu/1.0 (Preisabfrage fuer Lagerplanung' . ($url ? '; +' . $url : '') . ')';
}

/** Standard-Header, ersetzt durch gleichnamige eigene Header (z.B. «Accept: application/json») */
function shop_header_mischen(array $standard, array $eigene): array
{
    $name = static fn (string $h): string => strtolower(trim(explode(':', $h, 2)[0]));
    $belegt = array_map($name, $eigene);
    return array_merge(array_values(array_filter($standard, static fn ($h) => !in_array($name($h), $belegt, true))), $eigene);
}

/** Adresse, die die App bei einem Laden abruft oder verlinkt: https, Standardport, ohne Zugangsdaten und Sonderzeichen */
function shop_url_sicher(string $url): bool
{
    if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) { return false; }
    $t = parse_url($url);
    return is_array($t) && strtolower($t['scheme'] ?? '') === 'https' && ($t['host'] ?? '') !== ''
        && !isset($t['user']) && !isset($t['pass']) && ($t['port'] ?? 443) === 443;
}

/** Bleibt eine Weiterleitung beim selben Laden (gleiche Domain oder Unterdomain)? */
function shop_gleiche_domain(string $von, string $nach): bool
{
    $basis = preg_replace('/^www\./', '', strtolower((string) parse_url($von, PHP_URL_HOST)));
    $host = strtolower((string) parse_url($nach, PHP_URL_HOST));
    return $basis !== '' && ($host === $basis || str_ends_with($host, '.' . $basis));
}

/** GET mit ehrlichem User-Agent. -> ['status', 'body', 'header'] */
function shop_http_get(string $url, array $header = []): array
{
    return shop_http_anfrage($url, $header);
}

/**
 * GET (oder POST, wenn $post gesetzt ist) mit ehrlichem User-Agent. Folgt hoechstens 3 Weiterleitungen und nur
 * innerhalb derselben Domain (kein Umweg auf fremde oder interne Adressen).
 * -> ['status', 'body', 'header' => [name klein => wert]]
 */
function shop_http_anfrage(string $url, array $header = [], ?string $post = null): array
{
    $start = $url;
    for ($hop = 0; ; $hop++) {
        $r = shop_http_einzeln($url, $header, $post);
        $ziel = $r['header']['location'] ?? '';
        if (!in_array($r['status'], [301, 302, 303, 307, 308], true) || $ziel === '') { return $r; }
        if ($hop >= 3) { throw new RuntimeException('Zu viele Weiterleitungen'); }
        $ziel = str_starts_with($ziel, '//') ? 'https:' . $ziel : shop_url_absolut($ziel, $url);
        if (!shop_url_sicher($ziel) || !shop_gleiche_domain($start, $ziel)) { throw new RuntimeException('Weiterleitung auf eine fremde Adresse'); }
        if ($r['status'] < 307) { $post = null; } // wie im Browser: 301-303 gehen als GET weiter
        $url = $ziel;
    }
}

/** Ein einzelner Abruf ohne Weiterleitungen */
function shop_http_einzeln(string $url, array $header, ?string $post): array
{
    if (!shop_url_sicher($url)) { throw new RuntimeException('Nur https-Adressen'); }
    $antwortHeader = [];
    $ch = curl_init($url);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    }
    curl_setopt_array($ch, [
        CURLOPT_HEADERFUNCTION => static function ($ch, string $zeile) use (&$antwortHeader): int {
            $teile = explode(':', $zeile, 2);
            if (count($teile) === 2) { $antwortHeader[strtolower(trim($teile[0]))] = trim($teile[1]); }
            return strlen($zeile);
        },
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => shop_user_agent(),
        CURLOPT_HTTPHEADER => shop_header_mischen(['Accept: text/html,application/xhtml+xml,application/xml', 'Accept-Language: de-CH,de;q=0.9'], $header),
    ]);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false) { throw new RuntimeException('Verbindung fehlgeschlagen: ' . $err); }
    return ['status' => $status, 'body' => (string) $body, 'header' => $antwortHeader];
}

/** Einfache robots.txt-Pruefung (User-agent: * und riko-menu; Disallow-Praefixe, Allow geht vor). Cache pro Lauf. */
function shop_robots_erlaubt(string $url): bool
{
    static $cache = [];
    $teile = parse_url($url);
    $host = strtolower($teile['host'] ?? '');
    if ($host === '') { return false; }
    if (!array_key_exists($host, $cache)) {
        $regeln = null;
        try {
            $r = shop_http_get('https://' . $host . '/robots.txt');
            if ($r['status'] === 200) { $regeln = shop_robots_regeln($r['body']); }
        } catch (Throwable $e) { /* keine robots.txt erreichbar: Abruf der Seite entscheidet */ }
        $cache[$host] = $regeln ?? ['allow' => [], 'disallow' => []];
    }
    $pfad = ($teile['path'] ?? '/') . (isset($teile['query']) ? '?' . $teile['query'] : '');
    $treffer = static function (array $muster) use ($pfad): int {
        $laenge = -1;
        foreach ($muster as $m) {
            $re = '#^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($m, '#')) . '#';
            if (preg_match($re, $pfad)) { $laenge = max($laenge, strlen($m)); }
        }
        return $laenge;
    };
    $d = $treffer($cache[$host]['disallow']);
    return $d < 0 || $treffer($cache[$host]['allow']) >= $d;
}

function shop_robots_regeln(string $txt): array
{
    $gruppen = [];
    $agenten = [];
    $neueGruppe = true;
    foreach (preg_split('/\r?\n/', $txt) as $zeile) {
        $zeile = trim(preg_replace('/#.*/', '', $zeile));
        if (!str_contains($zeile, ':')) { continue; }
        [$k, $v] = array_map('trim', explode(':', $zeile, 2));
        $k = strtolower($k);
        if ($k === 'user-agent') {
            if ($neueGruppe) { $agenten = []; }
            $agenten[] = strtolower($v);
            $neueGruppe = false;
            continue;
        }
        $neueGruppe = true;
        if (($k === 'disallow' || $k === 'allow') && $v !== '') {
            foreach ($agenten as $a) { $gruppen[$a][$k][] = $v; }
        }
    }
    $g = $gruppen['riko-menu'] ?? $gruppen['*'] ?? [];
    return ['allow' => $g['allow'] ?? [], 'disallow' => $g['disallow'] ?? []];
}

/** Alle schema.org-Produkte aus <script type="application/ld+json"> */
function shop_jsonld_produkte(string $html): array
{
    $erg = [];
    if (!preg_match_all('#<script[^>]+application/ld\+json[^>]*>(.*?)</script>#is', $html, $m)) { return []; }
    $sammeln = static function ($x) use (&$sammeln, &$erg): void {
        if (!is_array($x)) { return; }
        if (array_is_list($x)) { foreach ($x as $y) { $sammeln($y); } return; }
        if (isset($x['@graph'])) { $sammeln($x['@graph']); }
        $typ = $x['@type'] ?? '';
        if ((is_string($typ) && str_contains($typ, 'Product')) || (is_array($typ) && in_array('Product', $typ, true))) { $erg[] = $x; }
        if (($x['@type'] ?? '') === 'ItemList') {
            foreach ((array) ($x['itemListElement'] ?? []) as $el) { $sammeln($el['item'] ?? $el); }
        }
    };
    foreach ($m[1] as $json) {
        $sammeln(json_decode(trim(html_entity_decode($json, ENT_QUOTES | ENT_HTML5, 'UTF-8')), true));
    }
    return $erg;
}

/** Produktkacheln aus HTML: Links auf Produktseiten mit dem Text ihrer Kachel (serverseitig, falls die Seite fertig gerendert kommt) */
function shop_html_kacheln(string $html, string $basisUrl): array
{
    if (!str_contains($html, 'product') && !str_contains($html, 'produkt')) { return []; }
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    $xp = new DOMXPath($doc);
    $erg = [];
    $gesehen = [];
    foreach ($xp->query('//a[@href]') as $a) {
        /** @var DOMElement $a */
        $href = shop_url_absolut($a->getAttribute('href'), $basisUrl);
        if (isset($gesehen[$href]) || !preg_match('~/(p|product|produkt)/[^?#]*\d~', $href)) { continue; }
        $kachel = $a;
        for ($i = 0; $i < 6 && $kachel->parentNode instanceof DOMElement; $i++) {
            $kachel = $kachel->parentNode;
            $tag = strtolower($kachel->nodeName);
            $klasse = strtolower($kachel->getAttribute('class'));
            if ($tag === 'article' || $tag === 'li' || str_contains($klasse, 'tile') || str_contains($klasse, 'product-card')) { break; }
        }
        $teile = [];
        foreach ($xp->query('.//text()', $kachel) as $t) {
            $s = trim($t->nodeValue);
            if ($s !== '') { $teile[] = $s; }
        }
        $text = implode(' | ', $teile);
        if (!preg_match('/\d/', $text)) { continue; }
        $gesehen[$href] = true;
        $erg[] = ['href' => $href, 'text' => mb_substr($text, 0, 600), 'label' => $kachel instanceof DOMElement ? $kachel->getAttribute('aria-label') : ''];
    }
    return $erg;
}

function shop_url_absolut(string $href, string $basis): string
{
    if (preg_match('#^https?://#i', $href)) { return preg_replace('#^http://#i', 'https://', $href); }
    $b = parse_url($basis);
    $root = ($b['scheme'] ?? 'https') . '://' . ($b['host'] ?? '');
    return str_starts_with($href, '/') ? $root . $href : $root . '/' . ltrim($href, './');
}

/**
 * Preis aus sichtbarem Text, z.B. «PANETTERIA | Kaisersemmel | 65 g | (CHF 0.85/100 g) | CHF 0.55» -> 0.55.
 * Grundpreise («/100 g»), Klammern und «statt»-Preise werden ignoriert.
 */
function shop_preis_aus_text(string $text): ?float
{
    $t = preg_replace('/\([^)]*\)/u', ' ', $text);
    $t = preg_replace('/(statt|anstatt|vorher|bisher|uvp)\s*:?\s*(chf|fr\.?)?\s*\d+[.,]\d{2}/iu', ' ', $t);
    $t = preg_replace('/\d+[.,]\d{1,2}\s*(chf)?\s*\/\s*\d*\s*[a-zA-Zäöü]+/u', ' ', $t);
    $t = preg_replace('/(chf|fr\.?)\s*\d+[.,]\d{1,2}\s*\/\s*\d*\s*[a-zA-Zäöü]+/iu', ' ', $t);
    if (preg_match('/(?:CHF|Fr\.)\s*(\d{1,4})[.,](\d{2}|-{1,2})(?!\d)/iu', $t, $m)) {
        return round((float) ($m[1] . '.' . (ctype_digit($m[2]) ? $m[2] : '00')), 2);
    }
    if (preg_match('/(?<![\d.,])(\d{1,4})[.,](\d{2})(?![\d%]|\s*(?:%|g|kg|ml|l|cl|dl)\b)/iu', $t, $m)) {
        return round((float) ($m[1] . '.' . $m[2]), 2);
    }
    // Ganze Franken: «3.–» / «3.-»
    if (preg_match('/(?<![\d.,])(\d{1,4})\.[–-]{1,2}(?!\d)/u', $t, $m)) {
        return (float) $m[1];
    }
    return null;
}

/**
 * Packungsgroesse aus Preis und Grundpreis: 2.60 bei «0.26/100g» -> [1000, 'g']. Auf eine sinnvolle Groesse gerundet.
 */
function shop_packung_aus_grundpreis(float $preis, string $grund): ?array
{
    if (!preg_match('~(\d+(?:[.,]\d+)?)\s*/\s*(\d*(?:[.,]\d+)?)\s*([a-zA-Zäöü]+)~u', $grund, $m)) { return null; }
    $gp = (float) str_replace(',', '.', $m[1]);
    if ($gp <= 0) { return null; }
    $bezug = shop_packung_parsen(($m[2] !== '' ? $m[2] : '1') . ' ' . $m[3]);
    if (!$bezug) { return null; }
    $menge = $preis / $gp * $bezug[0];
    $menge = $bezug[1] === 'Stk' ? round($menge) : ($menge >= 100 ? round($menge / 5) * 5 : round($menge));
    return $menge > 0 ? [(float) $menge, $bezug[1]] : null;
}

/**
 * Packungsgroesse aus Text -> [menge, basiseinheit (g|ml|Stk)] oder null.
 * «3 Liter», «3l», «500g», «1.5 kg», «6 x 1.5 l», «4x125g», «10 Stück», «ca. 1 kg»
 */
function shop_packung_parsen(string $text): ?array
{
    $t = str_replace(',', '.', mb_strtolower($text));
    $einheiten = ['kg' => ['g', 1000], 'g' => ['g', 1], 'gr' => ['g', 1], 'mg' => ['g', 0.001], 'l' => ['ml', 1000], 'liter' => ['ml', 1000], 'lt' => ['ml', 1000],
        'dl' => ['ml', 100], 'cl' => ['ml', 10], 'ml' => ['ml', 1], 'stück' => ['Stk', 1], 'stk' => ['Stk', 1], 'stk.' => ['Stk', 1], 'st' => ['Stk', 1], 'pce' => ['Stk', 1], 'pcs' => ['Stk', 1], 'rollen' => ['Stk', 1], 'beutel' => ['Stk', 1], 'eier' => ['Stk', 1], 'bund' => ['Stk', 1], 'bd' => ['Stk', 1]];
    $muster = implode('|', array_map(static fn ($e) => preg_quote($e, '/'), array_keys($einheiten)));
    // Vielfache «6 x 1.5 l»
    if (preg_match('/(\d+)\s*[x×]\s*(\d+(?:\.\d+)?)\s*(' . $muster . ')(?![a-zäöü])/u', $t, $m)) {
        [$basis, $f] = $einheiten[$m[3]];
        return [round((float) $m[1] * (float) $m[2] * $f, 3), $basis];
    }
    // Grundpreis-Angaben («/100 g») nicht als Packung lesen
    $t = preg_replace('/\/\s*\d*\s*(' . $muster . ')/u', ' ', $t);
    if (preg_match('/(?<![\d.])(\d+(?:\.\d+)?)\s*(' . $muster . ')(?![a-zäöü])/u', $t, $m)) {
        [$basis, $f] = $einheiten[$m[2]];
        $menge = round((float) $m[1] * $f, 3);
        return $menge > 0 ? [$menge, $basis] : null;
    }
    return null;
}
