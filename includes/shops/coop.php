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
 * und liest die Kategorieseiten (.../c/m_XXXX?page=N&pageSize=200). Die Produkte stehen dort als JSON im Attribut
 * <meta data-pagecontent-json> (anchors[name=productTile].json.elements: id, title, brand, quantity, price,
 * priceContext, udoCat). Pause 5 s pro Seite (Crawl-delay der robots.txt), Abbruch bei 403/429/Captcha.
 */

declare(strict_types=1);

final class ShopCoop extends ShopModul
{
    public function code(): string { return 'coop'; }
    public function name(): string { return 'Coop'; }
    public function farbe(): string { return '#e2001a'; }
    public function basis_url(): string { return 'https://www.coop.ch'; }
    public function hat_sammler(): bool { return true; }
    /** Der Server wird von DataDome gesperrt: kein Cron-Abruf, Preise nur ueber den Sammler/das Lesezeichen */
    public function kann_abrufen(): bool { return false; }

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
}

return new ShopCoop();
