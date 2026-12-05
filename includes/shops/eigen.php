<?php
/**
 * «Eigener Laden» – Produkte mit von Hand erfassten Preisen (Bäckerei, Metzgerei, Grosshandel, Bauernhof ...).
 * Kein Crawler. Die Artikelnummer wird automatisch vergeben.
 */

declare(strict_types=1);

final class ShopEigen extends ShopModul
{
    public function code(): string { return 'eigen'; }
    public function name(): string { return 'Eigener Laden'; }
    public function farbe(): string { return '#15803d'; }
    public function basis_url(): string { return ''; }
    public function kann_abrufen(): bool { return false; }
    public function erkennt(string $url): bool { return false; }
    public function nummer_aus_url(string $url): ?string { return null; }
    public function produkt_url(string $nummer): string { return ''; }
}

return new ShopEigen();
