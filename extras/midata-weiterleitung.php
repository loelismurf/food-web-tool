<?php
/**
 * MiData-Weiterleitung für Riko Menüplan (aus riko-budget übernommen)
 *
 * Wofür: Die MiData-OAuth-Applikation kennt nur eine Redirect-URI auf einer anderen Adresse
 * (z.B. der Hauptdomain https://pfadiriko.ch/oauth/menu.php) und lässt sich gerade nicht anpassen.
 * Diese Datei liegt GENAU unter dieser Adresse und reicht die Antwort von MiData (code/state bzw. error)
 * unverändert an den Menüplan weiter.
 *
 * Einrichtung:
 *  1. Datei auf dem anderen Server unter dem in MiData hinterlegten Pfad ablegen.
 *  2. In der .env des Menüplans: MIDATA_REDIRECT_URI=<genau die Redirect-URI aus MiData>
 *  3. ZIEL unten anpassen.
 *
 * Sicherheit: Das Ziel ist fest (keine offene Weiterleitung). Der Code allein nützt niemandem:
 * Der Menüplan prüft den state gegen die eigene Session und tauscht den Code nur mit dem Client-Secret ein.
 */

const ZIEL = 'https://food.pfadiriko.ch/oauth/midata.php';

$erlaubt = array_intersect_key($_GET, array_flip(['code', 'state', 'error', 'error_description']));
if (!$erlaubt) {
    http_response_code(400);
    exit('Ungültiger Aufruf');
}
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('Location: ' . ZIEL . '?' . http_build_query($erlaubt), true, 302);
exit;
