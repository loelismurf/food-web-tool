# Riko Menüplan

Menüplanung für Lager und Anlässe: Wochenplan mit konfigurierbaren Mahlzeiten-Zeilen (inkl. «Diverses» für Verbrauchsmaterial), Rezeptsammlung mit automatischer Mengenumrechnung, Rollen pro Plan, Export als CSV/JSON und optional nach Nextcloud.

## Voraussetzungen
- PHP 8.1+ mit `pdo_mysql`, `openssl`, `curl` und `dom` (für Nextcloud, Rezept-Import und Preisabfrage)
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

## Preise, Kosten und Bestellliste
Unter **Preise** werden Produkte von Coop, Migros, Aldi und eigene Preise (z.B. Metzgerei, Bauernhof) lokal gespeichert, mit Preisverlauf. Die Artikel aus Rezepten und Menüs werden automatisch Produkten zugeordnet (z.B. «Zopf» → Butterzopf bei mehreren Läden). Findet die Automatik nichts, ordnet man im Rezept, im Menü-Dialog oder in der Artikelliste über das Preis-Kästchen von Hand zu oder erfasst einen eigenen Preis.

Im Plan gibt es dann:
- **Kosten**: Lager total, pro Tag, pro Menü und pro Portion, plus eine Hochrechnung für Artikel ohne Preis und Tage ohne Einträge.
- **Bestellliste**: pro Laden und Zeitraum, aufgerundet auf ganze Packungen, auch als CSV und zum Drucken.

### Tägliche Aktualisierung (Cronjob)
netcup CCP → Cronjobs → «PHP-Skript», täglich (z.B. 04:30):

    php /pfad/zur/app/cron.php

Wenn nur URL-Aufrufe möglich sind: In der `.env` `CRON_TOKEN` setzen und `https://<domain>/cron.php?token=<CRON_TOKEN>` aufrufen lassen. `PREISE_MAX_PRO_LAUF` (Standard 150) begrenzt die Abrufe pro Lauf, `PREISE_PAUSE` (Sekunden, Standard 2) ist die Pause zwischen den Abrufen. Admins können unter **Preise** auch «Jetzt aktualisieren» drücken.

### Grenzen der Läden
Die Abfrage meldet sich ehrlich als `riko-menu/1.0` an, hält sich an die robots.txt und umgeht keinen Bot-Schutz.
- **Aldi**: Produkt- und Kategorieseiten lassen sich direkt lesen. Unter **Preise → Listen** eingetragene Kategorieseiten werden täglich ganz eingelesen.
- **Coop**: Die Seiten sind mit einem Captcha (DataDome) geschützt. Der automatische Abruf endet mit «gesperrt».
- **Migros**: Die Preise lädt die Seite erst im Browser nach. Der Server sieht keine Preise.

Für Coop und Migros gibt es das Lesezeichen **«Preis → Riko»** (unter **Preise**, in die Lesezeichenleiste ziehen). Man öffnet die Produkt- oder Kategorieseite im eigenen Browser und klickt das Lesezeichen. Die App übernimmt dann alle Produkte mit Preis von dieser Seite.
