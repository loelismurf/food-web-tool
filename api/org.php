<?php
/**
 * Organisationen.
 *
 * GET  ?aktion=liste                       -> eigene Organisationen (Systemadmins: alle, mit Zahlen)
 * GET  ?aktion=laden&id=                   -> Organisation, Mitglieder, Plaene              (Mitglied)
 * POST ?aktion=speichern&id=     {name, laden}                                               (Org-Admin)
 * POST ?aktion=mitglied&id=      {username, rolle: admin|mitglied} aufnehmen; {user_id, rolle} Rolle eines Mitglieds (Org-Admin)
 * POST ?aktion=mitglied_entfernen&id= {user_id}                                              (Org-Admin)
 * POST ?aktion=konto_neu&id=     {username, name, email, passwort, rolle}                    (Org-Admin)
 * POST ?aktion=konto&id=         {user_id, passwort?, aktiv?, name?}                         (Org-Admin, nur in der Organisation angelegte Konten)
 * POST ?aktion=erstellen         {name, admin_user_id?}                                      (Systemadmin)
 * POST ?aktion=loeschen&id=                                                                  (Systemadmin, nur ohne Plaene)
 */

declare(strict_types=1);

require __DIR__ . '/../includes/app.php';

$aktion = $_GET['aktion'] ?? '';
$u = api_user();
$id = (int) ($_GET['id'] ?? 0);
$e = eingabe();

switch ($aktion) {
    case 'liste':
        $orgs = orgs_fuer_user($u);
        foreach ($orgs as &$o) {
            $o['mitglieder'] = (int) db_wert('SELECT COUNT(*) FROM org_mitglieder WHERE org_id = ?', [$o['id']]);
            $o['plaene'] = (int) db_wert('SELECT COUNT(*) FROM plaene WHERE org_id = ?', [$o['id']]);
            $o['admins'] = array_column(db_alle("SELECT COALESCE(NULLIF(u.display_name, ''), u.username) AS n FROM org_mitglieder om JOIN users u ON u.id = om.user_id
                                                 WHERE om.org_id = ? AND om.rolle = 'admin' ORDER BY n", [$o['id']]), 'n');
        }
        unset($o);
        json_antwort(['orgs' => $orgs]);

    case 'laden':
        json_antwort(org_laden($id, $u));

    case 'speichern':
        nur_post();
        org_speichern(org_pruefen($id, $u, 'admin'), $u, $e);
        json_antwort(org_laden($id, $u));

    case 'mitglied':
        nur_post();
        json_antwort(['mitglieder' => org_mitglied_speichern(org_pruefen($id, $u, 'admin'), $u, $e)]);

    case 'mitglied_entfernen':
        nur_post();
        json_antwort(['mitglieder' => org_mitglied_entfernen(org_pruefen($id, $u, 'admin'), $u, (int) ($e['user_id'] ?? 0))]);

    case 'konto_neu':
        nur_post();
        json_antwort(['mitglieder' => org_konto_anlegen(org_pruefen($id, $u, 'admin'), $u, $e)]);

    case 'konto':
        nur_post();
        json_antwort(['mitglieder' => org_konto_bearbeiten(org_pruefen($id, $u, 'admin'), $u, (int) ($e['user_id'] ?? 0), $e)]);

    case 'erstellen':
        nur_post();
        if (!ist_admin($u)) { fehler('Nur für Systemadmins', 403); }
        json_antwort(['id' => org_erstellen($u, $e)]);

    case 'loeschen':
        nur_post();
        if (!ist_admin($u)) { fehler('Nur für Systemadmins', 403); }
        org_loeschen(org_pruefen($id, $u, 'admin'), $u);
        json_antwort(['ok' => true]);
}

fehler('Unbekannte Aktion', 404);
