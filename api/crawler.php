<?php
/**
 * Crawler-Steuerung (nur Systemadmins, Admin-Bereich «Crawler»).
 *
 * GET  ?aktion=uebersicht                        -> Laeden mit Zahlen, Einstellungen, Sync-Status, letzten Laeufen; Cron
 * GET  ?aktion=status&shop=                      -> Sync-Status eines Ladens (zum Nachfragen waehrend des Syncs)
 * GET  ?aktion=urls&shop=&status=                -> Warteschlange des neuesten Syncs
 * GET  ?aktion=listen&shop=                      -> Listen (Kategorieseiten) fuer die taegliche Aktualisierung
 * GET  ?aktion=laeufe&shop=                      -> letzte Preisaktualisierungen
 * POST ?aktion=sync_starten      {shop, modus?}   modus 'browser' = im eigenen Browser lesen (Lesezeichen), wenn der Server gesperrt ist
 * POST ?aktion=sync_schritt      {shop}          arbeitet ~20 s an einem laufenden Server-Sync
 * POST ?aktion=sync_steuern      {shop, aktion: pausieren|fortsetzen|abbrechen}
 * POST ?aktion=url_ueberspringen {id}
 * POST ?aktion=einstellungen     {shop, aktiv, pause, max_pro_lauf}
 * POST ?aktion=zugang            {shop, werte: {feld: wert}}
 * POST ?aktion=zugang_loeschen   {shop}
 * POST ?aktion=zugang_testen     {shop}
 * POST ?aktion=preise            {shop?}         Preisaktualisierung jetzt (max. 50 s)
 * POST ?aktion=liste_speichern   {id?, url, name, aktiv}
 * POST ?aktion=liste_loeschen    {id}
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';
$u = api_admin();
$e = eingabe();
$shop = (string) ($e['shop'] ?? $_GET['shop'] ?? '');

function crawler_laden(string $code): array
{
    $m = shop_modul($code);
    return $m->info() + [
        'einstellung' => shop_einstellung($code),
        'zugang' => $m->zugang_felder() ? shop_zugang_anzeige($code) : null,
        'zahlen' => db_eins("SELECT COUNT(*) AS produkte, COALESCE(SUM(preis IS NOT NULL), 0) AS mit_preis,
                                    COALESCE(SUM(preis_at > NOW() - INTERVAL 2 DAY), 0) AS aktuell, MAX(preis_at) AS letzter_preis
                             FROM shop_produkte WHERE shop = ?", [$code]),
        'listen' => (int) db_wert('SELECT COUNT(*) FROM shop_listen WHERE shop = ? AND aktiv = 1', [$code]),
        'lauf' => ($l = db_eins("SELECT * FROM shop_laeufe WHERE shop = ? AND art <> 'browser' ORDER BY id DESC LIMIT 1", [$code])) ? lauf_zeile($l) : null,
        'browser_import' => db_wert("SELECT MAX(gestartet_at) FROM shop_laeufe WHERE shop = ? AND art = 'browser'", [$code]),
    ] + sync_status($code);
}

switch ($aktion) {
    case 'uebersicht':
        json_antwort([
            'shops' => array_map('crawler_laden', array_keys(shop_module())),
            'cron' => [
                'token' => env('CRON_TOKEN') !== null,
                'letzter' => app_status('cron_letzter')['geaendert_at'] ?? db_wert("SELECT MAX(gestartet_at) FROM shop_laeufe WHERE art = 'cron'"),
                'letzter_text' => app_status('cron_letzter')['wert'] ?? null,
                'letzter_sync' => db_wert("SELECT MAX(schritt_at) FROM shop_syncs"),
            ],
            'standard' => ['pause' => (float) env('PREISE_PAUSE', '2'), 'max_pro_lauf' => (int) env('PREISE_MAX_PRO_LAUF', '150'), 'max_seiten' => (int) env('SYNC_MAX_SEITEN', '5000')],
        ]);

    case 'status':
        shop_modul($shop);
        json_antwort(crawler_laden($shop));

    case 'urls':
        shop_modul($shop);
        json_antwort(['urls' => sync_urls($shop, ($_GET['status'] ?? '') ?: null, (int) ($_GET['limit'] ?? 300))]);

    case 'listen':
        json_antwort(['listen' => array_map('liste_zeile', db_alle('SELECT * FROM shop_listen WHERE shop = ? ORDER BY aktiv DESC, name, id', [$shop]))]);

    case 'laeufe':
        json_antwort(['laeufe' => array_map('lauf_zeile', db_alle('SELECT * FROM shop_laeufe' . ($shop !== '' ? ' WHERE shop = ?' : '') . ' ORDER BY id DESC LIMIT 40', $shop !== '' ? [$shop] : []))]);

    case 'sync_starten':
        nur_post();
        sync_starten($shop, $u, isset($e['modus']) ? (string) $e['modus'] : null);
        json_antwort(crawler_laden($shop));

    case 'sync_schritt':
        nur_post();
        shop_modul($shop);
        @set_time_limit(60);
        ignore_user_abort(true);
        $r = sync_schritt($shop, 20);
        json_antwort(['schritt' => $r[$shop] ?? null] + crawler_laden($shop));

    case 'sync_steuern':
        nur_post();
        sync_steuern($shop, (string) ($e['aktion'] ?? ''), $u);
        json_antwort(crawler_laden($shop));

    case 'url_ueberspringen':
        nur_post();
        sync_url_ueberspringen((int) ($e['id'] ?? 0));
        json_antwort(['ok' => true]);

    case 'einstellungen':
        nur_post();
        shop_einstellung_speichern($shop, $e);
        verlauf(null, $u['id'], 'crawler_einstellungen', ['shop' => $shop]);
        json_antwort(crawler_laden($shop));

    case 'zugang':
        nur_post();
        shop_zugang_speichern($shop, (array) ($e['werte'] ?? []));
        verlauf(null, $u['id'], 'crawler_zugang', ['shop' => $shop]);
        json_antwort(crawler_laden($shop));

    case 'zugang_loeschen':
        nur_post();
        shop_modul($shop);
        shop_zugang_loeschen($shop);
        verlauf(null, $u['id'], 'crawler_zugang_geloescht', ['shop' => $shop]);
        json_antwort(crawler_laden($shop));

    case 'zugang_testen':
        nur_post();
        $r = shop_zugang_testen($shop);
        json_antwort(['ok' => $r['ok'], 'meldung' => $r['meldung']] + crawler_laden($shop));

    case 'preise':
        nur_post();
        @set_time_limit(90);
        if ($shop !== '') { shop_modul($shop); }
        json_antwort(['ergebnis' => preise_aktualisieren(['art' => 'manuell', 'max_sekunden' => 50] + ($shop !== '' ? ['shops' => [$shop]] : []))]);

    case 'liste_speichern':
        nur_post();
        json_antwort(['liste' => liste_speichern($e)]);

    case 'liste_loeschen':
        nur_post();
        liste_loeschen((int) ($e['id'] ?? 0));
        json_antwort(['ok' => true]);
}

fehler('Unbekannte Aktion', 404);
