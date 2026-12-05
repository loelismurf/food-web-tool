<?php
/**
 * Rezepte von Websites: Import (Parser) und gemeinsame Suche ueber alle Quellen.
 *
 * Import: Rezeptseite laden, schema.org/Recipe aus JSON-LD lesen (Betty Bossi, Fooby, Schweizer Brot),
 * fehlende Felder aus Microdata ergaenzen (Swissmilk), Zutatenzeilen in Menge/Einheit/Name/Notiz zerlegen.
 * Ergebnis ist ein Entwurf im Format von rezept_speichern(); gespeichert wird erst nach Kontrolle im Dialog.
 *
 * Suche: Die Such-Endpunkte der Seiten sind per robots.txt fuer Automaten gesperrt, ihre Sitemaps dagegen
 * ausdruecklich freigegeben. Darum gibt es einen lokalen Index (web_rezepte) aus den Rezept-Sitemaps.
 * Die Titel stammen aus der URL (Umlaute geschaetzt); sobald jemand die Vorschau oeffnet, wird der echte
 * Titel gespeichert (titel_echt). Der Index wird pro Quelle neu geladen, wenn er aelter als WEB_INDEX_TAGE ist
 * (das Frontend stoesst das an, eine Quelle pro Anfrage, weil z.B. die Fooby-Sitemap ~40 s braucht).
 *
 * Geladen werden nur Adressen der Hosts in WEB_QUELLEN (kein offener Proxy, kein SSRF).
 */

declare(strict_types=1);

const WEB_INDEX_TAGE = 14;
const WEB_FEHLER_PAUSE_MIN = 60; // nach einem Fehler so lange nicht automatisch neu versuchen
const WEB_USER_AGENT = 'Mozilla/5.0 (compatible; RikoMenu/1.0; Rezeptimport)';

const WEB_QUELLEN = [
    'bettybossi' => [
        'name' => 'Betty Bossi',
        'hosts' => ['www.bettybossi.ch', 'bettybossi.ch'],
        'sitemaps' => ['https://www.bettybossi.ch/sitemap-recipe-de.xml'],
        'muster' => '~^https://www\.bettybossi\.ch/de/rezepte/rezept/(?<slug>[a-z0-9-]+?)-\d+/$~',
    ],
    'fooby' => [
        'name' => 'Fooby',
        'hosts' => ['fooby.ch', 'www.fooby.ch'],
        'sitemaps' => ['https://fooby.ch/sitemap.xml'],
        'muster' => '~^https://fooby\.ch/de/rezepte/(?<id>\d+)/(?<slug>[a-z0-9-]+)$~',
    ],
    'swissmilk' => [
        'name' => 'Swissmilk',
        'hosts' => ['www.swissmilk.ch', 'swissmilk.ch'],
        'sitemaps' => ['https://www.swissmilk.ch/de/image-sitemap.xml'],
        'muster' => '~^https://www\.swissmilk\.ch/de/rezepte-kochideen/rezepte/[A-Za-z0-9_]+/(?<slug>[a-z0-9-]+)/$~',
    ],
    'schweizerbrot' => [
        'name' => 'Schweizer Brot',
        'hosts' => ['schweizerbrot.ch', 'www.schweizerbrot.ch'],
        'sitemaps' => ['https://schweizerbrot.ch/bread_recipes-sitemap.xml'],
        'muster' => '~^https://schweizerbrot\.ch/rezept/(?<slug>[a-z0-9-]+)/$~',
    ],
];

// ================================================================== Laden
/** Quelle (Schluessel aus WEB_QUELLEN) fuer eine URL, sonst null. */
function web_quelle_fuer_url(string $url): ?string
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    foreach (WEB_QUELLEN as $k => $q) {
        if (in_array($host, $q['hosts'], true)) { return $k; }
    }
    return null;
}

/** Bereinigt eine eingegebene Rezept-URL (https, ohne Query/Fragment, kanonischer Host). */
function web_url_normalisieren(string $url): string
{
    $url = trim($url);
    if (!preg_match('~^https?://~i', $url)) { $url = 'https://' . ltrim($url, '/'); }
    $t = parse_url($url);
    if (!$t || empty($t['host'])) { throw new AppFehler('Ungültiger Link'); }
    $quelle = web_quelle_fuer_url($url);
    if ($quelle === null) {
        throw new AppFehler('Import geht nur von ' . implode(', ', array_column(WEB_QUELLEN, 'name')) . '.');
    }
    $host = WEB_QUELLEN[$quelle]['hosts'][0];
    $pfad = $t['path'] ?? '/';
    if ($quelle === 'fooby') { $pfad = preg_replace('~\.html$~', '', $pfad); }
    return 'https://' . $host . $pfad;
}

/**
 * GET auf eine erlaubte Adresse. Folgt Weiterleitungen selbst (nur zu erlaubten Hosts), begrenzt die Groesse.
 * @return string Antworttext
 */
function web_laden(string $url, int $maxBytes = 5_000_000, int $timeout = 20): string
{
    for ($hop = 0; $hop < 5; $hop++) {
        if (web_quelle_fuer_url($url) === null || !str_starts_with(strtolower($url), 'https://')) {
            throw new AppFehler('Weiterleitung auf eine nicht erlaubte Adresse', 502);
        }
        $body = '';
        $headers = [];
        $zuGross = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_ENCODING => '',
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => WEB_USER_AGENT,
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'Accept-Language: de-CH,de;q=0.9'],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $zeile) use (&$headers): int {
                $teile = explode(':', $zeile, 2);
                if (count($teile) === 2) { $headers[strtolower(trim($teile[0]))] = trim($teile[1]); }
                return strlen($zeile);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $stueck) use (&$body, &$zuGross, $maxBytes): int {
                $body .= $stueck;
                if (strlen($body) > $maxBytes) { $zuGross = true; return 0; }
                return strlen($stueck);
            },
        ]);
        $ok = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($zuGross) { throw new AppFehler('Die Seite ist zu gross', 502); }
        if ($ok === false) { throw new AppFehler('Seite nicht erreichbar: ' . $err, 502); }
        if ($status >= 300 && $status < 400 && !empty($headers['location'])) {
            $ziel = $headers['location'];
            if (str_starts_with($ziel, '/')) {
                $t = parse_url($url);
                $ziel = 'https://' . $t['host'] . $ziel;
            }
            $url = $ziel;
            continue;
        }
        if ($status === 404 || $status === 410) { throw new AppFehler('Seite nicht gefunden (wurde das Rezept entfernt?)', 404); }
        if ($status !== 200) { throw new AppFehler("Die Seite antwortet mit Status {$status}", 502); }
        return $body;
    }
    throw new AppFehler('Zu viele Weiterleitungen', 502);
}

// ================================================================== Texthelfer
/** Unicode NFC (Schweizer Brot liefert z.B. «u + ¨» statt «ü»); ohne intl mit Ersatztabelle. */
function web_nfc(string $s): string
{
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($s, Normalizer::FORM_C);
        return $n === false ? $s : $n;
    }
    if (!preg_match('/[\x{0300}-\x{036F}]/u', $s)) { return $s; }
    static $tabelle = null;
    if ($tabelle === null) {
        $tabelle = [];
        $kombi = ["\u{0308}" => ['a' => 'ä', 'o' => 'ö', 'u' => 'ü', 'A' => 'Ä', 'O' => 'Ö', 'U' => 'Ü', 'e' => 'ë', 'i' => 'ï'],
                  "\u{0301}" => ['e' => 'é', 'a' => 'á', 'o' => 'ó', 'E' => 'É', 'i' => 'í', 'u' => 'ú'],
                  "\u{0300}" => ['e' => 'è', 'a' => 'à', 'o' => 'ò', 'E' => 'È', 'A' => 'À', 'u' => 'ù'],
                  "\u{0302}" => ['e' => 'ê', 'a' => 'â', 'o' => 'ô', 'i' => 'î', 'u' => 'û'],
                  "\u{0327}" => ['c' => 'ç', 'C' => 'Ç'],
                  "\u{0303}" => ['n' => 'ñ', 'a' => 'ã', 'o' => 'õ']];
        foreach ($kombi as $zeichen => $paare) {
            foreach ($paare as $basis => $fertig) { $tabelle[$basis . $zeichen] = $fertig; }
        }
    }
    return preg_replace('/[\x{0300}-\x{036F}]/u', '', strtr($s, $tabelle));
}

/** HTML/Entities entfernen, Leerraum zusammenfassen. $zeilen = Zeilenumbrueche behalten. */
function web_text($wert, bool $zeilen = false): string
{
    if (is_array($wert)) {
        $wert = implode($zeilen ? "\n" : ', ', array_filter(array_map(static fn ($x) => is_scalar($x) ? (string) $x : '', $wert)));
    }
    $s = (string) $wert;
    $s = preg_replace('~<\s*(br|/p|/li|/div|/h\d)\b[^>]*>~i', "\n", $s);
    $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = web_nfc(str_replace(["\u{00A0}", "\u{2009}", "\u{202F}", "\u{00AD}"], [' ', ' ', ' ', ''], $s));
    if ($zeilen) {
        $s = preg_replace('/[ \t\r\f\v]+/u', ' ', $s);
        $s = preg_replace('/ *\n */u', "\n", $s);
        return trim(preg_replace('/\n{3,}/u', "\n\n", $s));
    }
    return trim(preg_replace('/\s+/u', ' ', $s));
}

function web_kuerzen(?string $s, int $max): string
{
    $s = trim((string) $s);
    return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s;
}

/** Kleinbuchstaben ohne Akzente; $umlautE: ä -> ae (sonst ä -> a). */
function web_ascii(string $s, bool $umlautE = true): string
{
    $s = mb_strtolower(web_nfc($s));
    $s = strtr($s, $umlautE ? ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue'] : ['ä' => 'a', 'ö' => 'o', 'ü' => 'u']);
    $s = strtr($s, ['ß' => 'ss', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'á' => 'a', 'ô' => 'o', 'ó' => 'o', 'ò' => 'o',
                    'î' => 'i', 'ï' => 'i', 'í' => 'i', 'û' => 'u', 'ù' => 'u', 'ú' => 'u', 'ç' => 'c', 'ñ' => 'n', 'œ' => 'oe', 'æ' => 'ae']);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}

/** ISO-8601-Dauer (PT1H20M) oder Minuten -> «1 Std. 20 Min.» */
function web_dauer($wert): string
{
    if (is_numeric($wert)) {
        $min = (int) $wert;
    } elseif (is_string($wert) && preg_match('/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?/i', trim($wert), $m) && trim($wert) !== 'P' && trim($wert) !== 'PT') {
        $min = (int) ($m[1] ?? 0) * 1440 + (int) ($m[2] ?? 0) * 60 + (int) ($m[3] ?? 0);
    } else {
        return '';
    }
    if ($min <= 0) { return ''; }
    $h = intdiv($min, 60);
    $r = $min % 60;
    return trim(($h ? $h . ' Std. ' : '') . ($r ? $r . ' Min.' : ''));
}

// ================================================================== Strukturierte Daten
/** Sucht rekursiv einen Knoten mit @type Recipe (auch in @graph, Listen, mainEntity). */
function web_rezept_knoten($j, int $tiefe = 0): ?array
{
    if (!is_array($j) || $tiefe > 6) { return null; }
    $typ = $j['@type'] ?? null;
    if ($typ === 'Recipe' || (is_array($typ) && in_array('Recipe', $typ, true))) { return $j; }
    foreach (['@graph', 'mainEntity', 'mainEntityOfPage'] as $k) {
        if (isset($j[$k]) && ($r = web_rezept_knoten($j[$k], $tiefe + 1))) { return $r; }
    }
    if (array_is_list($j)) {
        foreach ($j as $x) {
            if ($r = web_rezept_knoten($x, $tiefe + 1)) { return $r; }
        }
    }
    return null;
}

function web_jsonld_rezept(string $html): ?array
{
    if (!preg_match_all('~<script[^>]*application/ld\+json[^>]*>(.*?)</script>~is', $html, $m)) { return null; }
    foreach ($m[1] as $roh) {
        $roh = trim(preg_replace('~^\s*(<!--|<!\[CDATA\[)|(-->|\]\]>)\s*$~', '', $roh));
        // Rohe Zeilenumbrueche in Strings (kommt vor) machen das JSON ungueltig
        $j = json_decode(preg_replace('/[\x00-\x1F]+/', ' ', $roh), true);
        if ($r = web_rezept_knoten($j)) { return $r; }
    }
    return null;
}

/** Text eines DOM-Knotens; Tabellenzellen, Listenpunkte usw. werden durch Leerzeichen getrennt. */
function web_dom_text(DOMNode $n): string
{
    $s = '';
    foreach ($n->childNodes as $k) {
        if ($k instanceof DOMText) {
            $s .= $k->data;
        } elseif ($k instanceof DOMElement) {
            if (in_array(strtolower($k->tagName), ['script', 'style', 'button', 'template'], true)) { continue; }
            $block = in_array(strtolower($k->tagName), ['td', 'th', 'tr', 'li', 'p', 'div', 'br', 'dd', 'dt', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true);
            $s .= ($block ? ' ' : '') . web_dom_text($k) . ($block ? ' ' : '');
        }
    }
    return $s;
}

function web_dom_wert(DOMElement $e): string
{
    foreach (['content', 'datetime'] as $a) {
        if ($e->hasAttribute($a)) { return web_text($e->getAttribute($a)); }
    }
    if (in_array(strtolower($e->tagName), ['img', 'source'], true)) { return $e->getAttribute('src'); }
    return web_text(web_dom_text($e));
}

/** schema.org/Recipe aus Microdata (itemprop) in dieselbe Form wie JSON-LD bringen. */
function web_microdata_rezept(string $html): ?array
{
    if (!str_contains($html, 'schema.org/Recipe')) { return null; }
    $alt = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    libxml_use_internal_errors($alt);
    $xp = new DOMXPath($doc);
    $wurzel = $xp->query("//*[@itemscope][contains(@itemtype, 'schema.org/Recipe')]")->item(0);
    if (!$wurzel) { return null; }
    // Nur Eigenschaften des Rezepts selbst, nicht z.B. author/name eines verschachtelten Elements
    $vomRezept = static function (DOMElement $e) use ($wurzel): bool {
        for ($p = $e->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
            if ($p->hasAttribute('itemscope')) { return $p->isSameNode($wurzel); }
        }
        return false;
    };
    $alle = static fn (string $prop) => array_values(array_filter(iterator_to_array($xp->query(".//*[@itemprop='{$prop}']", $wurzel)), $vomRezept));
    $erstes = static function (string $prop) use ($alle): ?string {
        foreach ($alle($prop) as $e) {
            $v = web_dom_wert($e);
            if ($v !== '') { return $v; }
        }
        return null;
    };
    $r = ['@type' => 'Recipe'];
    foreach (['name', 'recipeYield', 'description', 'keywords', 'recipeCategory', 'prepTime', 'totalTime', 'image'] as $p) {
        if (($v = $erstes($p)) !== null) { $r[$p] = $v; }
    }
    $zutaten = array_map('web_dom_wert', array_merge($alle('recipeIngredient'), $alle('ingredients')));
    if ($zutaten) { $r['recipeIngredient'] = array_values(array_filter($zutaten, static fn ($z) => $z !== '')); }
    $schritte = [];
    foreach ($alle('recipeInstructions') as $e) {
        $texte = iterator_to_array($xp->query(".//*[@itemprop='text']", $e));
        $schritte[] = $texte ? implode(' ', array_map('web_dom_wert', $texte)) : web_dom_wert($e);
    }
    if ($schritte) { $r['recipeInstructions'] = array_values(array_filter($schritte, static fn ($s) => $s !== '')); }
    return $r;
}

/** Zubereitungsschritte (String, Liste, HowToStep, HowToSection) als nummerierter Text. */
function web_schritte($wert): string
{
    $zeilen = [];
    $nr = 0;
    $lauf = static function ($x) use (&$lauf, &$zeilen, &$nr): void {
        if (is_string($x)) {
            $t = web_text($x, true);
            if ($t === '') { return; }
            // Ein einzelner langer Text mit Zeilen: jede Zeile ein Schritt
            foreach (preg_split('/\n+/', $t) as $z) {
                $z = trim(preg_replace('/^\d+[.)]\s*/', '', trim($z)));
                if ($z !== '') { $zeilen[] = (++$nr) . '. ' . $z; }
            }
            return;
        }
        if (!is_array($x)) { return; }
        $typ = $x['@type'] ?? null;
        if ($typ === 'HowToSection' || (isset($x['itemListElement']) && !isset($x['text']))) {
            $name = web_text($x['name'] ?? '');
            if ($name !== '') { $zeilen[] = ($zeilen ? "\n" : '') . $name . ':'; }
            $lauf($x['itemListElement'] ?? []);
            return;
        }
        if (isset($x['text']) || isset($x['name'])) {
            $text = web_text($x['text'] ?? '', true);
            $name = web_text($x['name'] ?? '');
            if ($text === '') { $text = $name; $name = ''; }
            if ($text === '') { return; }
            $text = preg_replace('/\s*\n\s*/', ' ', $text);
            $mitName = $name !== '' && !preg_match('/^(Schritt|Step|Étape)\s*\d+$/iu', $name) && !str_starts_with($text, $name);
            $zeilen[] = (++$nr) . '. ' . ($mitName ? $name . ': ' : '') . $text;
            return;
        }
        foreach ($x as $y) { $lauf($y); }
    };
    $lauf($wert);
    return implode("\n", $zeilen);
}

/** recipeYield -> [Portionen|null, Originaltext] */
function web_portionen($wert): array
{
    $texte = array_values(array_filter(array_map(static fn ($x) => web_text($x), is_array($wert) ? $wert : [$wert]), static fn ($x) => $x !== ''));
    if (!$texte) { return [null, '']; }
    usort($texte, static fn ($a, $b) => strlen($b) <=> strlen($a)); // «4 Personen» vor «4»
    $text = $texte[0];
    if (preg_match('/(\d+)(?:\s*[-–]\s*(\d+))?/', $text, $m)) {
        return [max(1, (int) ($m[2] ?? $m[1])), $text];
    }
    return [null, $text];
}

// ================================================================== Zutatenzeilen
const WEB_EINHEITEN = [
    'g' => 'g', 'gr' => 'g', 'gramm' => 'g', 'kg' => 'kg', 'kilo' => 'kg', 'mg' => 'mg',
    'ml' => 'ml', 'cl' => 'cl', 'dl' => 'dl', 'l' => 'l', 'lt' => 'l', 'liter' => 'l',
    'el' => 'EL', 'essl' => 'EL', 'esslöffel' => 'EL', 'tl' => 'TL', 'teel' => 'TL', 'teelöffel' => 'TL',
    'msp' => 'Msp', 'messerspitze' => 'Msp', 'messerspitzen' => 'Msp',
    'prise' => 'Prise', 'prisen' => 'Prise', 'bund' => 'Bund', 'bd' => 'Bund',
    'pkg' => 'Pkg', 'pck' => 'Pkg', 'packung' => 'Pkg', 'packungen' => 'Pkg', 'päckli' => 'Pkg', 'päckchen' => 'Pkg',
    'btl' => 'Btl', 'beutel' => 'Btl', 'dose' => 'Dose', 'dosen' => 'Dose', 'büchse' => 'Dose', 'büchsen' => 'Dose',
    'fl' => 'Fl', 'flasche' => 'Fl', 'flaschen' => 'Fl', 'rolle' => 'Rolle', 'rollen' => 'Rolle',
    'stk' => 'Stk', 'st' => 'Stk', 'stück' => 'Stk', 'stücke' => 'Stk',
    'becher' => 'Becher', 'glas' => 'Glas', 'gläser' => 'Glas', 'tasse' => 'Tasse', 'tassen' => 'Tasse',
    'scheibe' => 'Scheibe', 'scheiben' => 'Scheibe', 'zehe' => 'Zehe', 'zehen' => 'Zehe', 'stange' => 'Stange', 'stangen' => 'Stange',
    'zweig' => 'Zweig', 'zweige' => 'Zweig', 'zweiglein' => 'Zweig', 'handvoll' => 'Handvoll', 'blatt' => 'Blatt', 'blätter' => 'Blatt',
    'würfel' => 'Würfel', 'tropfen' => 'Tropfen', 'schuss' => 'Schuss', 'kugel' => 'Kugel', 'kugeln' => 'Kugel',
];

const WEB_BRUECHE = ['½' => 0.5, '¼' => 0.25, '¾' => 0.75, '⅓' => 1 / 3, '⅔' => 2 / 3, '⅛' => 0.125, '⅜' => 0.375, '⅝' => 0.625, '⅞' => 0.875];

/** «1 ½», «1/2», «0,5», «1'000» -> Zahl */
function web_zahl(string $s): ?float
{
    $s = trim(str_replace(["'", '’'], '', $s));
    $bruch = 0.0;
    foreach (WEB_BRUECHE as $z => $w) {
        if (str_contains($s, $z)) { $bruch = $w; $s = trim(str_replace($z, '', $s)); }
    }
    if ($s === '') { return $bruch ?: null; }
    if (preg_match('~^(\d+)\s+(\d+)\s*/\s*(\d+)$~', $s, $m) && (int) $m[3] > 0) { return (int) $m[1] + (int) $m[2] / (int) $m[3]; }
    if (preg_match('~^(\d+)\s*/\s*(\d+)$~', $s, $m) && (int) $m[2] > 0) { return (int) $m[1] / (int) $m[2]; }
    if (is_numeric(str_replace(',', '.', $s))) { return (float) str_replace(',', '.', $s) + $bruch; }
    return null;
}

/**
 * Zerlegt eine Zutatenzeile, z.B. «8 dl - 1 L Gemüsebouillon», «20 g Salz (1EL)», «Wenig Pfeffer».
 * @return array{menge: ?float, einheit: string, name: string, notiz: string, original: string}
 */
function web_zutat_zerlegen(string $zeile): array
{
    $original = web_text($zeile);
    $rest = $original;
    $notizen = [];
    $menge = null;
    $einheit = '';

    $ZAHL = "(?:\d+\s*[½¼¾⅓⅔⅛⅜⅝⅞]|\d+\s+\d+\s*/\s*\d+|\d+\s*/\s*\d+|\d{1,3}(?:['’]\d{3})+(?:[.,]\d+)?|\d+(?:[.,]\d+)?|[½¼¾⅓⅔⅛⅜⅝⅞])";
    $einheitLesen = static function (string &$text): string {
        if (preg_match('/^(\p{L}+)\.?(?=[\s,(]|$)/u', $text, $m)) {
            $k = mb_strtolower($m[1]);
            if (isset(WEB_EINHEITEN[$k])) {
                $text = ltrim(mb_substr($text, mb_strlen($m[0])));
                return WEB_EINHEITEN[$k];
            }
        }
        return '';
    };

    // Ungefaehr-Angaben vorne: «ca.», «etwa»
    if (preg_match('/^(ca\.?|circa|etwa|rund|knapp|max\.?)\s+/iu', $rest, $m)) {
        $notizen[] = mb_strtolower(rtrim($m[1], '.')) === 'max' ? 'max.' : 'ca.';
        $rest = mb_substr($rest, mb_strlen($m[0]));
    }
    if (preg_match("~^({$ZAHL})\s*~u", $rest, $m)) {
        $menge = web_zahl($m[1]);
        $rest = mb_substr($rest, mb_strlen($m[0]));
        $einheit = $einheitLesen($rest);
        // Bereich: «1-2», «8 dl - 1 L» -> obere Grenze (lieber etwas mehr)
        if (preg_match("~^[-–]\s*({$ZAHL})\s*~u", $rest, $b)) {
            $bis = web_zahl($b[1]);
            $rest2 = mb_substr($rest, mb_strlen($b[0]));
            $einheit2 = $einheitLesen($rest2);
            if ($bis !== null && $bis >= 0) {
                $notizen[] = trim(mb_substr($original, 0, mb_strlen($original) - mb_strlen($rest2)));
                $menge = $bis;
                $einheit = $einheit2 !== '' ? $einheit2 : $einheit;
                $rest = $rest2;
            }
        }
    } else {
        // «Wenig Salz», «einige Tropfen Zitronensaft», «Nach Belieben Brot»
        // auch zwei hintereinander: «Evtl. wenig Gemüsebouillon»
        for ($i = 0; $i < 2 && preg_match('/^(wenig|etwas|einige|ein paar|evtl\.?|eventuell|nach belieben|n\.\s?b\.|frisch gemahlener|frisch gemahlen)\s+/iu', $rest, $m); $i++) {
            $q = mb_strtolower(mb_substr($m[1], 0, 1)) . mb_substr($m[1], 1); // «Nach Belieben» -> «nach Belieben»
            $rest = mb_substr($rest, mb_strlen($m[0]));
            $e = $einheitLesen($rest);
            $notizen[] = $q . ($e !== '' ? ' ' . $e : '');
        }
    }
    if ($einheit === 'cl' && $menge !== null) { $menge *= 10; $einheit = 'ml'; }

    // Alles nach dem ersten Komma (ausserhalb von Klammern) -> Notiz
    $name = $rest;
    $nachKomma = '';
    $tiefe = 0;
    foreach (mb_str_split($rest) as $i => $c) {
        if ($c === '(') { $tiefe++; } elseif ($c === ')') { $tiefe = max(0, $tiefe - 1); }
        elseif ($c === ',' && $tiefe === 0) {
            $name = mb_substr($rest, 0, $i);
            $nachKomma = trim(mb_substr($rest, $i + 1));
            break;
        }
    }
    // Klammern im Namen -> Notiz
    if (preg_match_all('/\s*\(([^()]*)\)/u', $name, $k)) {
        foreach ($k[1] as $inhalt) { if (trim($inhalt) !== '') { $notizen[] = trim($inhalt); } }
        $name = preg_replace('/\s*\([^()]*\)/u', '', $name);
    }
    // «Butter zum Dünsten», «Mehl für die Arbeitsfläche» -> Zweck in die Notiz
    if (preg_match('/\s+((?:zum|zur|für)\s+.+)$/u', $name, $m)) {
        $notizen[] = $m[1];
        $name = mb_substr($name, 0, mb_strlen($name) - mb_strlen($m[0]));
    }
    // Groessenangabe vorne -> Notiz («1 kleines Rüebli»)
    if (preg_match('/^(kleine[nrs]?|grosse[nrs]?|mittelgrosse[nrs]?|mittlere[nrs]?|gehäufte[nrs]?|gestrichene[nrs]?|reife[nrs]?)\s+(?=\p{L})/iu', $name, $m)) {
        $notizen[] = mb_strtolower($m[1]);
        $name = mb_substr($name, mb_strlen($m[0]));
    }
    if ($nachKomma !== '') { $notizen[] = $nachKomma; }
    $name = trim($name, " \t.;:-");
    if ($name === '') {
        $name = $original;
        $notizen = [];
        $menge = null;
        $einheit = '';
    }
    return [
        'menge' => $menge === null ? null : round($menge, 3),
        'einheit' => $einheit,
        'name' => web_kuerzen($name, 150),
        'notiz' => web_kuerzen(implode(', ', array_unique($notizen)), 200),
        'original' => $original,
    ];
}

// ================================================================== Import (Vorschau)
/**
 * Laedt eine Rezeptseite und liefert einen Entwurf (wird nicht gespeichert).
 * @return array{name, portionen, portionen_text, portionen_sicher, tags, zubereitung, quelle, quelle_name, bild, zutaten, vorhanden, warnungen}
 */
function web_rezept_vorschau(string $url): array
{
    $url = web_url_normalisieren($url);
    $quelle = web_quelle_fuer_url($url);
    $html = web_laden($url);
    $r = web_jsonld_rezept($html) ?? [];
    $md = web_microdata_rezept($html) ?? [];
    foreach ($md as $k => $v) {
        if (empty($r[$k])) { $r[$k] = $v; }
    }
    if (empty($r['recipeIngredient']) && empty($r['ingredients'])) {
        throw new AppFehler('Auf dieser Seite wurde kein Rezept mit Zutaten gefunden.', 422);
    }
    $warnungen = [];

    $name = web_kuerzen(web_text($r['name'] ?? ''), 200);
    if ($name === '' && preg_match('~<title>(.*?)</title>~is', $html, $m)) { $name = web_kuerzen(web_text($m[1]), 200); }
    // «Butterzopf – klassisches Zopf-Rezept» -> «Butterzopf»
    $name = preg_replace('/\s+[–|]\s+.*(Rezept|Schweizer Brot|Tipps).*$/iu', '', $name);

    [$portionen, $portionenText] = web_portionen($r['recipeYield'] ?? ($r['yield'] ?? null));
    // Fooby: recipeYield «12», genauer steht es in nutrition.servingSize («12 Stücke», «4 Personen»)
    $groesse = is_array($r['nutrition'] ?? null) ? web_text($r['nutrition']['servingSize'] ?? '') : '';
    if ($portionen !== null && preg_match('/^\d+$/', $portionenText) && preg_match('/^' . $portionen . '\s+\p{L}/u', $groesse)) {
        $portionenText = $groesse;
    }
    if ($portionen === null) {
        $text = web_text($html);
        if (preg_match('/\bf(?:ü|u)r\s+(\d{1,3})\s+(Personen|Portionen|Pers\.)/iu', $text, $m)) {
            $portionen = (int) $m[1];
            $portionenText = $m[0];
        }
    }
    $sicher = $portionen !== null && (bool) preg_match('/person|portion|pers\.|port\./iu', $portionenText);
    if ($portionen === null) {
        $portionen = 4;
        $warnungen[] = 'Keine Portionenangabe gefunden – bitte die Portionenzahl prüfen.';
    } elseif (!$sicher) {
        $warnungen[] = "Die Seite gibt «{$portionenText}» an. Bitte prüfen, für wie viele Personen die Mengen reichen.";
    }
    $portionen = min(10000, max(1, $portionen));

    $zutaten = [];
    foreach ((array) ($r['recipeIngredient'] ?? $r['ingredients']) as $zeile) {
        $zeile = web_text(is_scalar($zeile) ? (string) $zeile : '');
        if ($zeile === '') { continue; }
        // «(oder Fertig-Tortillas, 8 Stück)» gehoert zur Zutat davor
        if (preg_match('/^\((.*)\)$/u', $zeile, $m) && $zutaten) {
            $v = &$zutaten[count($zutaten) - 1];
            $v['notiz'] = web_kuerzen(trim($v['notiz'] . ($v['notiz'] !== '' ? ', ' : '') . $m[1]), 200);
            $v['original'] .= ' ' . $zeile;
            unset($v);
            continue;
        }
        // «Salz, Pfeffer, Muskatnuss» (ohne Menge, nur kurze Namen) -> einzelne Zutaten
        $teile = array_map('trim', explode(',', $zeile));
        if (count($teile) > 1 && !preg_match('/\d/', $zeile)
            && count(array_filter($teile, static fn ($t) => preg_match('/^\p{Lu}[\p{L}-]*(\s\p{L}+){0,2}$/u', $t))) === count($teile)) {
            foreach ($teile as $t) { $zutaten[] = web_zutat_zerlegen($t); }
            continue;
        }
        $zutaten[] = web_zutat_zerlegen($zeile);
    }
    $zutaten = array_slice($zutaten, 0, 200);
    if ($zutaten) {
        $namen = array_unique(array_map(static fn ($z) => $z['name'], $zutaten));
        $vorhanden = array_map('mb_strtolower', db_alle_spalte('SELECT name FROM artikel WHERE name IN (' . db_in($namen) . ')', array_values($namen)));
        foreach ($zutaten as &$z) { $z['artikel_vorhanden'] = in_array(mb_strtolower($z['name']), $vorhanden, true); }
        unset($z);
    }

    $kopf = [];
    if ($d = web_dauer($r['prepTime'] ?? '')) { $kopf[] = 'Vorbereiten: ' . $d; }
    if ($d = web_dauer($r['cookTime'] ?? '')) { $kopf[] = 'Kochen/Backen: ' . $d; }
    if ($d = web_dauer($r['totalTime'] ?? '')) { $kopf[] = 'Total: ' . $d; }
    $schritte = web_schritte($r['recipeInstructions'] ?? []);
    if ($schritte === '') { $warnungen[] = 'Keine Zubereitung gefunden.'; }
    $zubereitung = trim(($kopf ? implode(' · ', $kopf) . "\n\n" : '') . $schritte);

    $tags = [];
    foreach (['recipeCategory', 'keywords', 'recipeCuisine'] as $k) {
        $wert = $r[$k] ?? '';
        foreach (is_array($wert) ? $wert : explode(',', (string) $wert) as $t) {
            $t = web_text(is_scalar($t) ? (string) $t : '');
            if ($t === '' || mb_strlen($t) > 40 || in_array(mb_strtolower($t), ['faq', 'rezepte', 'rezept'], true)) { continue; }
            $tags[mb_strtolower($t)] = $t;
        }
    }
    $tagText = '';
    foreach (array_slice(array_values($tags), 0, 8) as $t) {
        if (mb_strlen($tagText . ', ' . $t) > 300) { break; }
        $tagText .= ($tagText === '' ? '' : ', ') . $t;
    }

    $bild = $r['image'] ?? null;
    if (is_array($bild)) { $bild = $bild['url'] ?? ($bild[0]['url'] ?? ($bild[0] ?? null)); }
    $bild = is_string($bild) && str_starts_with($bild, 'https://') ? $bild : null;

    // Index: echten Titel merken
    if ($name !== '') {
        $slug = preg_match(WEB_QUELLEN[$quelle]['muster'], $url, $t) ? $t['slug'] : '';
        db_exec('UPDATE web_rezepte SET titel = ?, titel_echt = 1, suchtext = ? WHERE url_hash = ?', [web_kuerzen($name, 250), web_suchtext($name, $slug), sha1($url)]);
    }
    $alt = db_eins('SELECT id, name FROM rezepte WHERE quelle = ? ORDER BY id LIMIT 1', [$url]);

    return [
        'name' => $name,
        'portionen' => $portionen,
        'portionen_text' => $portionenText,
        'portionen_sicher' => $sicher,
        'tags' => $tagText,
        'zubereitung' => web_kuerzen($zubereitung, 50000),
        'quelle' => $url,
        'quelle_name' => WEB_QUELLEN[$quelle]['name'],
        'bild' => $bild,
        'zutaten' => $zutaten,
        'vorhanden' => $alt ? ['id' => (int) $alt['id'], 'name' => $alt['name']] : null,
        'warnungen' => $warnungen,
    ];
}

function db_alle_spalte(string $sql, array $p = []): array
{
    return array_map(static fn ($z) => reset($z), db_alle($sql, $p));
}

// ================================================================== Suchindex
const WEB_KLEINWOERTER = ['mit', 'und', 'an', 'auf', 'im', 'in', 'vom', 'von', 'der', 'die', 'das', 'den', 'dem', 'des', 'zu', 'zum', 'zur',
    'aus', 'ohne', 'oder', 'für', 'nach', 'am', 'ans', 'ins', 'à', 'a', 'al', 'alla', 'all', 'e', 'la', 'le', 'les', 'de', 'di', 'du', 'del',
    'della', 'en', 'et', 'au', 'aux', 'con'];
const WEB_KEINE_UMLAUTE = ['fondue', 'fondues', 'barbecue', 'blue', 'true', 'paella', 'paellas', 'caesar', 'israel', 'israeli', 'michael', 'raphael', 'noel', 'aloe', 'poet'];

/** Umlaute in URL-Woertern schaetzen: «kuerbis» -> «kürbis», aber «sauerteig», «baguette», «boeuf» bleiben. */
function web_umlaute(string $w): string
{
    if (in_array($w, WEB_KEINE_UMLAUTE, true)) { return $w; }
    $w = preg_replace('/(?<![aeqgc])ue/', 'ü', $w);
    $w = preg_replace('/oe(?!u)/', 'ö', $w);
    $w = str_replace('ae', 'ä', $w);
    return $w;
}

function web_titel_aus_slug(string $slug): string
{
    $woerter = array_values(array_filter(explode('-', strtolower($slug)), static fn ($w) => $w !== ''));
    foreach ($woerter as $i => &$w) {
        $w = web_umlaute($w);
        if ($w === 'fuer') { $w = 'für'; }
        if ($i === 0 || !in_array($w, WEB_KLEINWOERTER, true)) { $w = mb_strtoupper(mb_substr($w, 0, 1)) . mb_substr($w, 1); }
    }
    unset($w);
    return web_kuerzen(implode(' ', $woerter), 250);
}

/**
 * Betty Bossi laesst Umlaute in URLs weg («kurbissuppe»). Woerter mit Umlaut aus den Titeln der anderen
 * Quellen dienen als Woerterbuch («kurbissuppe» -> «kürbissuppe»). Laeuft nach jeder Index-Aktualisierung.
 */
function web_umlaute_lernen(): int
{
    $wb = [];
    foreach (db_alle("SELECT titel FROM web_rezepte WHERE quelle <> 'bettybossi' AND titel REGEXP '[äöüÄÖÜ]'") as $z) {
        foreach (preg_split('/\s+/u', mb_strtolower($z['titel'])) as $w) {
            if (preg_match('/[äöü]/u', $w) && preg_match('/^\p{L}+$/u', $w)) { $wb[web_ascii($w, false)][$w] = ($wb[web_ascii($w, false)][$w] ?? 0) + 1; }
        }
    }
    if (!$wb) { return 0; }
    $n = 0;
    foreach (db_alle("SELECT id, url, titel FROM web_rezepte WHERE quelle = 'bettybossi' AND titel_echt = 0") as $z) {
        $neu = implode(' ', array_map(static function ($w) use ($wb) {
            $k = mb_strtolower($w);
            if (!isset($wb[$k])) { return $w; }
            arsort($wb[$k]);
            $ersatz = array_key_first($wb[$k]);
            return mb_strtoupper(mb_substr($w, 0, 1)) === mb_substr($w, 0, 1) ? mb_strtoupper(mb_substr($ersatz, 0, 1)) . mb_substr($ersatz, 1) : $ersatz;
        }, explode(' ', $z['titel'])));
        if ($neu !== $z['titel']) {
            $slug = preg_match(WEB_QUELLEN['bettybossi']['muster'], $z['url'], $t) ? $t['slug'] : '';
            db_exec('UPDATE web_rezepte SET titel = ?, suchtext = ? WHERE id = ?', [$neu, web_suchtext($neu, $slug), $z['id']]);
            $n++;
        }
    }
    return $n;
}

/** Suchtext: Titel mit ä->ae und ä->a plus Woerter aus der URL (alles klein, ohne Akzente). */
function web_suchtext(string $titel, string $slug): string
{
    $woerter = array_merge(explode(' ', web_ascii($titel, true)), explode(' ', web_ascii($titel, false)), explode('-', strtolower($slug)));
    return mb_substr(' ' . implode(' ', array_unique(array_filter($woerter, static fn ($w) => $w !== ''))) . ' ', 0, 1000);
}

function web_bild_klein(string $quelle, array $treffer, ?string $bild): ?string
{
    if ($quelle === 'fooby' && !empty($treffer['id'])) {
        return 'https://recipecontent.fooby.ch/rezeptbilder/rms_data/' . $treffer['id'] . '/1_1_192_192.jpeg';
    }
    if ($quelle === 'bettybossi' && $bild && str_starts_with($bild, 'https://media.bettybossi.ch/')) {
        return preg_replace('~-S\d+$~', '-S300', $bild);
    }
    return null; // Swissmilk/Schweizer Brot liefern nur Originalgroessen
}

/** Stand des Index pro Quelle. */
function web_index_status(): array
{
    $db = [];
    foreach (db_alle('SELECT * FROM web_quellen') as $z) { $db[$z['quelle']] = $z; }
    $erg = [];
    foreach (WEB_QUELLEN as $k => $q) {
        $z = $db[$k] ?? null;
        $alt = !$z || !$z['aktualisiert_at'] || strtotime($z['aktualisiert_at'] . ' UTC') < time() - WEB_INDEX_TAGE * 86400;
        $pause = $z && $z['versuch_at'] && $z['fehler'] && strtotime($z['versuch_at'] . ' UTC') > time() - WEB_FEHLER_PAUSE_MIN * 60;
        $erg[] = [
            'quelle' => $k,
            'name' => $q['name'],
            'anzahl' => $z ? (int) $z['anzahl'] : 0,
            'aktualisiert_at' => $z['aktualisiert_at'] ?? null,
            'fehler' => $z['fehler'] ?? null,
            'veraltet' => $alt,
            'auto' => $alt && !$pause, // Frontend soll aktualisieren
        ];
    }
    return $erg;
}

/** Laedt die Sitemap(s) einer Quelle neu. Gibt den neuen Status der Quelle zurueck. */
function web_index_aktualisieren(string $quelle, bool $erzwingen = false): array
{
    if (!isset(WEB_QUELLEN[$quelle])) { throw new AppFehler('Unbekannte Quelle', 404); }
    $statusVon = static fn () => array_values(array_filter(web_index_status(), static fn ($s) => $s['quelle'] === $quelle))[0];
    $s = $statusVon();
    if (!$erzwingen && !$s['auto']) { return $s + ['uebersprungen' => true]; }
    if (!db_wert('SELECT GET_LOCK(?, 0)', ['riko_webindex_' . $quelle])) { return $s + ['laeuft' => true]; }
    @set_time_limit(240);
    $q = WEB_QUELLEN[$quelle];
    try {
        $eintraege = [];
        foreach ($q['sitemaps'] as $sm) {
            $xml = web_laden($sm, 40_000_000, 180);
            preg_match_all('~<url>(.*?)</url>~s', $xml, $urls);
            foreach ($urls[1] as $block) {
                if (!preg_match('~<loc>\s*([^<]+?)\s*</loc>~', $block, $m)) { continue; }
                $url = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                if (!preg_match($q['muster'], $url, $t)) { continue; }
                $bild = preg_match('~<image:loc>\s*([^<]+?)\s*</image:loc>~', $block, $b) ? html_entity_decode($b[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : null;
                $titel = web_titel_aus_slug($t['slug']);
                $eintraege[sha1($url)] = [$quelle, mb_substr($url, 0, 500), sha1($url), $titel, web_suchtext($titel, $t['slug']), web_bild_klein($quelle, $t, $bild)];
            }
            unset($xml, $urls);
        }
        if (!$eintraege) { throw new AppFehler('In der Sitemap wurden keine Rezepte gefunden (Aufbau der Seite geändert?)', 502); }
        $lauf = time();
        db_transaktion(static function () use ($eintraege, $lauf, $quelle) {
            foreach (array_chunk(array_values($eintraege), 400) as $stueck) {
                $p = [];
                foreach ($stueck as $e) { array_push($p, ...$e); $p[] = $lauf; }
                db_exec('INSERT INTO web_rezepte (quelle, url, url_hash, titel, suchtext, bild, lauf) VALUES ' . implode(',', array_fill(0, count($stueck), '(?,?,?,?,?,?,?)')) . '
                         ON DUPLICATE KEY UPDATE bild = VALUES(bild), lauf = VALUES(lauf),
                           suchtext = IF(titel_echt = 1, suchtext, VALUES(suchtext)), titel = IF(titel_echt = 1, titel, VALUES(titel))', $p);
            }
            db_exec('DELETE FROM web_rezepte WHERE quelle = ? AND lauf <> ?', [$quelle, $lauf]);
            web_umlaute_lernen();
            db_exec('INSERT INTO web_quellen (quelle, aktualisiert_at, versuch_at, anzahl, fehler) VALUES (?,?,?,?,NULL)
                     ON DUPLICATE KEY UPDATE aktualisiert_at = VALUES(aktualisiert_at), versuch_at = VALUES(versuch_at), anzahl = VALUES(anzahl), fehler = NULL',
                [$quelle, jetzt(), jetzt(), count($eintraege)]);
        });
    } catch (Throwable $e) {
        $meldung = $e instanceof AppFehler ? $e->getMessage() : 'Interner Fehler';
        if (!$e instanceof AppFehler) { error_log('[riko-menu] Webindex ' . $quelle . ': ' . $e); }
        db_exec('INSERT INTO web_quellen (quelle, versuch_at, fehler) VALUES (?,?,?) ON DUPLICATE KEY UPDATE versuch_at = VALUES(versuch_at), fehler = VALUES(fehler)',
            [$quelle, jetzt(), mb_substr($meldung, 0, 500)]);
        throw new AppFehler($q['name'] . ': ' . $meldung, 502);
    } finally {
        db_wert('SELECT RELEASE_LOCK(?)', ['riko_webindex_' . $quelle]);
    }
    return $statusVon();
}

/**
 * Suchwoerter: klein, ohne Akzente. Pro Wort die Schreibweisen mit ä->a und ä->ae, weil der Suchtext
 * beide enthaelt, Betty-Bossi-URLs Umlaute aber ganz weglassen («gemusegratin»).
 * @return list<list<string>> pro Wort die Varianten
 */
function web_suchwoerter(string $q): array
{
    $erg = [];
    foreach (array_unique(explode(' ', web_ascii($q, false))) as $w) {
        if (strlen($w) < 2) { continue; }
        $ohneE = in_array($w, WEB_KEINE_UMLAUTE, true) ? $w : preg_replace(['/(?<![aeqgc])ue/', '/oe(?!u)/', '/ae/'], ['u', 'o', 'a'], $w);
        $erg[] = array_values(array_unique([$w, $ohneE]));
    }
    return array_slice($erg, 0, 6);
}

/**
 * Sucht in allen Quellen. Bewertet Wortanfang/ganzes Wort/kurze Titel und mischt die Quellen,
 * damit oben Vorschlaege von allen Seiten stehen.
 */
function web_suche(string $q, ?string $nurQuelle = null, int $limit = 40): array
{
    $woerter = web_suchwoerter($q);
    $status = web_index_status();
    if (!$woerter) { return ['treffer' => [], 'anzahl' => (object) [], 'index' => $status]; }
    $bed = [];
    $p = [];
    foreach ($woerter as $varianten) {
        $bed[] = '(' . implode(' OR ', array_fill(0, count($varianten), 'suchtext LIKE ?')) . ')';
        foreach ($varianten as $v) { $p[] = '%' . $v . '%'; }
    }
    $where = implode(' AND ', $bed);
    $anzahl = [];
    foreach (db_alle("SELECT quelle, COUNT(*) AS n FROM web_rezepte WHERE $where GROUP BY quelle", $p) as $z) { $anzahl[$z['quelle']] = (int) $z['n']; }
    if ($nurQuelle !== null && isset(WEB_QUELLEN[$nurQuelle])) {
        $where .= ' AND quelle = ?';
        $p[] = $nurQuelle;
    }
    $zeilen = db_alle("SELECT quelle, url, titel, titel_echt, bild, suchtext FROM web_rezepte WHERE $where LIMIT 3000", $p);

    foreach ($zeilen as &$z) {
        $titelWoerter = array_merge(explode(' ', web_ascii($z['titel'], true)), explode(' ', web_ascii($z['titel'], false)));
        $erstes = [$titelWoerter[0] ?? '', explode(' ', web_ascii($z['titel'], false))[0] ?? ''];
        $punkte = 0.0;
        foreach ($woerter as $varianten) {
            $beste = 0;
            foreach ($varianten as $w) {
                if (in_array($w, $titelWoerter, true)) { $beste = max($beste, 5); }
                elseif (str_contains($z['suchtext'], ' ' . $w)) { $beste = max($beste, 3); }
                if (str_starts_with($erstes[0], $w) || str_starts_with($erstes[1], $w)) { $beste += 2; break; }
            }
            $punkte += $beste;
        }
        $z['punkte'] = $punkte - mb_strlen($z['titel']) / 40 + ($z['titel_echt'] ? 0.3 : 0);
    }
    unset($z);
    usort($zeilen, static fn ($a, $b) => $b['punkte'] <=> $a['punkte']);
    // Quellen mischen: jeder weitere Treffer derselben Quelle zaehlt etwas weniger
    $proQuelle = [];
    foreach ($zeilen as &$z) {
        $n = $proQuelle[$z['quelle']] = ($proQuelle[$z['quelle']] ?? 0) + 1;
        $z['punkte'] -= ($n - 1) * 0.9;
    }
    unset($z);
    usort($zeilen, static fn ($a, $b) => $b['punkte'] <=> $a['punkte']);
    $zeilen = array_slice($zeilen, 0, max(1, min(100, $limit)));

    $importiert = [];
    if ($zeilen) {
        $urls = array_column($zeilen, 'url');
        foreach (db_alle('SELECT id, quelle FROM rezepte WHERE quelle IN (' . db_in($urls) . ')', $urls) as $r) { $importiert[$r['quelle']] = (int) $r['id']; }
    }
    return [
        'treffer' => array_map(static fn ($z) => [
            'quelle' => $z['quelle'],
            'quelle_name' => WEB_QUELLEN[$z['quelle']]['name'] ?? $z['quelle'],
            'url' => $z['url'],
            'titel' => $z['titel'],
            'bild' => $z['bild'],
            'rezept_id' => $importiert[$z['url']] ?? null,
        ], $zeilen),
        'anzahl' => (object) $anzahl,
        'index' => $status,
    ];
}
