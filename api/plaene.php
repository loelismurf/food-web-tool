<?php
/**
 * Plaene (Lager/Anlaesse) und alles, was am Plan haengt.
 *
 * GET  ?aktion=liste
 * GET  ?aktion=laden&id=
 * POST ?aktion=erstellen          {org_id?, name, beschreibung, start_datum, end_datum, personen, standard_kategorien}
 * POST ?aktion=speichern&id=      {name, ..., mitverschieben?, erzwingen?}      (verwalten)
 * POST ?aktion=loeschen&id=                                                     (verwalten)
 * POST ?aktion=kopieren&id=       {name, start_datum}
 * POST ?aktion=zeilen&id=         {typen:[{id?,name,art,zeit}], erzwingen?}      (verwalten)
 * POST ?aktion=kategorien&id=     {kategorien:[{id?,name,farbe}]}               (verwalten)
 * POST ?aktion=gruppen&id=        {gruppen:[{id?,name,faktor,anzahl}]}          (verwalten)
 * POST ?aktion=zeit&id=           {tag, typ_id, zeit}   Zeit einer Zelle, leer = Zeit der Zeile (planen)
 * POST ?aktion=tag&id=            {tag, gruppen:{gid:anzahl}, verantwortlich, notiz} (planen)
 * GET  ?aktion=benutzer_suche&id=&q=                                            (verwalten)
 * POST ?aktion=mitglied&id=       {user_id, rolle}                              (verwalten)
 * POST ?aktion=mitglied_entfernen&id= {user_id}                                 (verwalten)
 * GET  ?aktion=export&id=&format=csv|json   -> Datei-Download
 * GET  ?aktion=nc_status&id=                -> Zugriff auf den Nextcloud-Ordner
 * POST ?aktion=nc_ordner&id=      {fileid, pfad} | {fileid:null}                (verwalten)
 * POST ?aktion=nc_export&id=                                                    (planen)
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';
$u = api_user();
$id = (int) ($_GET['id'] ?? 0);
$e = eingabe();

switch ($aktion) {
    case 'liste':
        json_antwort(['plaene' => plaene_liste($u)]);

    case 'laden':
        json_antwort(plan_laden($id, $u));

    case 'erstellen':
        nur_post();
        json_antwort(['id' => plan_erstellen($u, $e)]);

    case 'speichern':
        nur_post();
        plan_meta_speichern(plan_pruefen($id, $u, 'verwalten'), $u, $e);
        json_antwort(plan_laden($id, $u));

    case 'loeschen':
        nur_post();
        plan_loeschen(plan_pruefen($id, $u, 'verwalten'), $u);
        json_antwort(['ok' => true]);

    case 'kopieren':
        nur_post();
        json_antwort(['id' => plan_kopieren(plan_pruefen($id, $u, 'lesen'), $u, $e)]);

    case 'zeilen':
        nur_post();
        json_antwort(['typen' => typen_speichern(plan_pruefen($id, $u, 'verwalten'), $u, (array) ($e['typen'] ?? []), !empty($e['erzwingen']))]);

    case 'kategorien':
        nur_post();
        json_antwort(['kategorien' => kategorien_speichern(plan_pruefen($id, $u, 'verwalten'), $u, (array) ($e['kategorien'] ?? []))]);

    case 'gruppen':
        nur_post();
        json_antwort(['gruppen' => gruppen_speichern(plan_pruefen($id, $u, 'verwalten'), $u, (array) ($e['gruppen'] ?? [])), 'plan' => plan_oeffentlich(plan_pruefen($id, $u, 'lesen'))]);

    case 'zeit':
        nur_post();
        json_antwort(['zeit' => zelle_zeit_setzen(plan_pruefen($id, $u, 'planen'), $e)]);

    case 'tag':
        nur_post();
        json_antwort(['tag' => tag_speichern(plan_pruefen($id, $u, 'planen'), $u, $e)]);

    case 'benutzer_suche':
        json_antwort(['benutzer' => benutzer_suchen((string) ($_GET['q'] ?? ''), plan_pruefen($id, $u, 'verwalten'))]);

    case 'mitglied':
        nur_post();
        json_antwort(['mitglieder' => mitglied_speichern(plan_pruefen($id, $u, 'verwalten'), $u, $e)]);

    case 'mitglied_entfernen':
        nur_post();
        $plan = plan_pruefen($id, $u, 'lesen');
        $uid = (int) ($e['user_id'] ?? 0);
        // Austreten darf man selbst, andere entfernen nur Verantwortliche
        if ($uid !== $u['id'] && $plan['rolle'] !== 'manager') { fehler('Nur Plan-Verantwortliche dürfen Mitglieder entfernen', 403); }
        json_antwort(['mitglieder' => mitglied_entfernen($plan, $u, $uid)]);

    case 'export':
        $plan = plan_pruefen($id, $u, 'lesen');
        $daten = export_daten($id, $u);
        $format = ($_GET['format'] ?? 'csv') === 'json' ? 'json' : 'csv';
        $name = export_dateiname($daten['plan'], $format);
        header('Content-Type: ' . ($format === 'json' ? 'application/json' : 'text/csv') . '; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"" . preg_replace('/[^A-Za-z0-9._-]/', '_', $name) . "\"; filename*=UTF-8''" . rawurlencode($name));
        header('Cache-Control: no-store');
        echo $format === 'json' ? export_json($daten) : export_csv($daten);
        exit;

    case 'nc_status':
        $plan = plan_pruefen($id, $u, 'lesen');
        if (!nc_aktiv()) { json_antwort(['status' => 'inaktiv']); }
        json_antwort(nc_plan_zugriff($plan, $u['id'], !empty($_GET['frisch'])));

    case 'nc_ordner':
        nur_post();
        $plan = plan_pruefen($id, $u, 'verwalten');
        if (!nc_aktiv()) { fehler('Nextcloud ist nicht konfiguriert', 404); }
        $fileid = $e['fileid'] ?? null;
        if ($fileid === null || $fileid === '') {
            db_exec('UPDATE plaene SET nc_fileid = NULL, nc_pfad = NULL, export_status = NULL, export_meldung = NULL WHERE id = ?', [$id]);
        } else {
            if (!ctype_digit((string) $fileid)) { fehler('Ungültiger Ordner'); }
            $v = nc_verbindung($u['id']);
            if (!$v) { fehler('Nextcloud ist nicht verbunden', 409); }
            $pfad = nc_pfad_normalisieren((string) ($e['pfad'] ?? '/'));
            $info = nc_propfind($v, $pfad, 0);
            if (!$info || $info[0]['fileid'] !== (string) $fileid || !$info[0]['ordner']) { fehler('Ordner nicht gefunden', 404); }
            db_exec('UPDATE plaene SET nc_fileid = ?, nc_pfad = ? WHERE id = ?', [(string) $fileid, $pfad, $id]);
        }
        nc_cache_leeren($id);
        verlauf($id, $u['id'], 'nc_ordner', $e['pfad'] ?? null);
        json_antwort(['plan' => plan_oeffentlich(plan_pruefen($id, $u, 'lesen'))]);

    case 'nc_export':
        nur_post();
        $plan = plan_pruefen($id, $u, 'planen');
        if (!nc_aktiv()) { fehler('Nextcloud ist nicht konfiguriert', 404); }
        $r = export_nach_nextcloud($plan, $u);
        $planNeu = plan_oeffentlich(plan_pruefen($id, $u, 'lesen'));
        if ($r['status'] !== 'ok') { fehler($r['meldung'], 502, ['plan' => $planNeu]); }
        json_antwort($r + ['plan' => $planNeu]);
}

fehler('Unbekannte Aktion', 404);
