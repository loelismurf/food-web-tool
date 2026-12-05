# Riko Menüplan

Menüplanung für Lager und Anlässe: Wochenplan mit konfigurierbaren Mahlzeiten-Zeilen (inkl. «Diverses» für Verbrauchsmaterial), Rezeptsammlung mit automatischer Mengenumrechnung, Rollen pro Plan, Export als CSV/JSON und optional nach Nextcloud.

## Voraussetzungen
- PHP 8.1+ mit `pdo_mysql`, `openssl`, `curl` (curl nur für Nextcloud), `dom` (nur für Nextcloud)
- MySQL 5.7+ / MariaDB 10.4+
- Apache mit `.htaccess` (mod_rewrite empfohlen)

## Installation (z.B. netcup)
1. Dateien hochladen (ohne `.git`, `.env`).
2. `.env.example` nach `.env` kopieren und ausfüllen: Datenbank, `ADMIN_USERNAME`, `ADMIN_PASSWORD` (min. 10 Zeichen), optional `APP_URL` und `NC_URL`.
3. `https://<domain>/install.php` aufrufen (Anmeldung mit DB-Benutzer und DB-Passwort aus der `.env`). Das Skript legt `APP_KEY`, die Tabellen und den Admin an. Man kann es gefahrlos mehrfach ausführen.
4. `install.php` vom Server löschen und `ADMIN_PASSWORD` aus der `.env` entfernen.
5. Als Admin anmelden und unter **Admin** Konten für das Team anlegen.

## Updates
Neue Dateien hochladen, `install.php` kurz wieder hochladen und aufrufen (spielt Schemaänderungen ein), danach wieder löschen.

## Nextcloud (optional)
Mit `NC_URL=https://cloud.example.ch` erscheint oben ein Nextcloud-Knopf. Jede Person verbindet ihr eigenes Konto (Login Flow v2, App-Passwort verschlüsselt gespeichert). Pro Plan wählt eine verantwortliche Person einen Ordner, und **Export → Nach Nextcloud** schreibt dort Menüplan-CSV und JSON hinein.
