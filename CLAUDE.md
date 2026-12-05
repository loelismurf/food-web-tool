# Riko Menüplan – Kontext für KI-Sessions

Web-Tool für die Menüplanung von Lagern und Anlässen (Pfadi Riko). Gleicher Stack wie `../riko-budget` und `../Finanzen`: **netcup Shared Hosting**, PHP 8.1+, kein Composer, kein Node, keine Hintergrundprozesse, MySQL/MariaDB, Vanilla-JS-SPA (ES-Module, kein Build).

## Ausgangsauftrag (Dez 2026)
Wochenplanung fürs Essen. Als Vorbild dient der Wochenkalender von eCamp v3 («Picasso»). eCamp plant Aktivitäten, dieses Tool plant Essen. Entscheide des Users:
- Kalender: Tage als Spalten (wie eCamp), Zeilen sind **pro Plan konfigurierbare Mahlzeiten** plus Zeile(n) der Art **«Diverses»** für Verbrauchsmaterial pro Tag.
- v1: Menüplan und Rezepte mit Mengen. **Später**: Einkaufsliste, PDF-Menüplan.
- Login: nur lokale Accounts (kein MiData).
- Nextcloud: **optional** (nur aktiv, wenn `NC_URL` gesetzt ist), Code aus riko-budget übernommen.
- Schnittstelle: kommt später. Darum steckt die Logik in `includes/*_service.php` (ohne HTTP-Bezug), und der JSON-Export (`format: riko-menu-plan`) ist versioniert.

## Anlehnung an eCamp v3
eCamp: Camp → Period (start/end) → Day (dayOffset) · Activity + ScheduleEntry (startOffset/endOffset in Minuten, left/width) · Category (Farbe) · DayResponsible. Hier:
- `plaene` = Camp + Period (ein Datumsbereich, max. 120 Tage)
- Tage als **Offset** ab `start_datum` (`mahlzeiten.tag`, `tage.tag`). Verschiebt man das Startdatum, wandern die Einträge mit (`mitverschieben`, wie eCamp `moveScheduleEntries`). Mit `mitverschieben=false` bleiben sie auf ihrem Kalenderdatum (Offsets werden umgerechnet).
- `tage` = Küchenteam (Freitext, wie DayResponsibles) und Notiz. Die Spalte `tage.personen` wird nicht mehr verwendet (migriert nach `tag_gruppen`).
- `personengruppen` (pro Plan: name, `faktor` = Essfaktor, Standard-`anzahl`), z.B. Wölfe 0.7, Pfadis 1, Pios 1.2. `plaene.personen` = Σ Standardanzahl (nur Anzeige). Abweichungen gibt es pro Tag (`tag_gruppen`) und pro Eintrag (`mahlzeit_gruppen`), z.B. 0, wenn eine Gruppe auswärts isst.
- `mahlzeit_typen` = Zeilen (`art`: mahlzeit|diverses, optionale Zeit)
- `kategorien` = Farbe/Name wie eCamp-Category
- `mahlzeiten` = Eintrag in Zelle (Tag × Zeile), mehrere pro Zelle (`sort`), mit `mahlzeit_rezepte` (beliebig viele Rezepte pro Eintrag) und `mahlzeit_artikel`.
- Uhrzeit gehört zur **Zelle** (Tag × Zeile): `mahlzeit_typen.zeit` ist der Standard, `zellen_zeiten` hält abweichende Zeiten pro Tag (gilt für alle Einträge der Zelle, bleibt beim Verschieben von Einträgen in der Zelle). Im Wochenplan direkt in der Zelle editierbar (gespeichert beim Verlassen des Feldes, `aktion=zeit`); die Zeilenköpfe zeigen nur den Namen. `mahlzeiten.zeit` ist veraltet (migriert, immer NULL).
- Rollen `plan_mitglieder.rolle`: manager (UI «Verantwortlich»), mitglied, gast. Wie eCamp: manager/member/guest. Admins sehen alle Pläne als manager.

## Architektur
- `includes/bootstrap.php`: .env, Session, DB-Helfer (`db_eins/db_alle/db_wert/db_exec/db_transaktion/db_in`), CSRF über `X-CSRF-Token`, Auth, Login-Bremse (8 Fehlversuche / 15 min pro Benutzername+IP), AES-GCM für Nextcloud-App-Passwörter, Validierungshelfer. `AppFehler($meldung, $status, $extra)` wird vom Exception-Handler als JSON-Fehler ausgegeben.
- `includes/plan_service.php`, `mahlzeit_service.php`, `rezept_service.php`: Fachlogik (Rechte über `plan_pruefen($id, $user, 'lesen'|'planen'|'verwalten')`).
- `includes/mengen.php` und `js/mengen.js`: **identische** Berechnung (Anzahl je Gruppe: Mahlzeit ?? Tag ?? Gruppe; Personen = Σ Anzahl, Portionen = Σ Anzahl × Faktor; `mahlzeiten.personen` = manuelle Portionen, überschreibt die Gruppen; `mahlzeit_rezepte.personen` = Portionen nur für dieses Rezept; Skalierung `menge * portionen / rezept.portionen`, Artikel `pro_person` × Portionen; Anzeige g→kg, ml/dl→l, Zahlen 1'234.5). Änderungen immer in beiden nachziehen.
- `includes/export.php`: CSV (Semikolon, UTF-8 mit BOM) und JSON. Optional nach Nextcloud in den Planordner (`<Plan> - Menüplan.csv/.json`). Neue Exporte (Einkaufsliste, PDF) gehören hierher.
- `includes/nextcloud.php`: aus riko-budget (Login Flow v2, WebDAV, Ordner über `oc:fileid`, Pfad-Cache `plan_nc_pfade`).
- `api/*.php`: dünne JSON-Endpunkte mit `?aktion=...` (Doku oben in jeder Datei).
- Frontend: `js/app.js` (Routing, Login, Übersicht, Admin), `js/plan.js` (Wochenplan, Dialoge, Einstellungen, Export), `js/rezepte.js` (Rezepte, Artikel), `js/nc.js`, `js/core.js` (api, modal, autocomplete), `js/mengen.js`.
- Artikel (`artikel`) = Zutaten **und** Verbrauchsmaterial, global, Name eindeutig (case-insensitiv). Sie werden beim Speichern von Rezepten oder Mahlzeiten über den Namen aufgelöst oder neu angelegt (`artikel_id_fuer`). `abteilung` ist für die spätere Einkaufsliste da.

## Rezepte aus dem Web (Dez 2026)
- `includes/webrezepte.php`, `api/webrezepte.php`, `js/import.js`. Quellen: Betty Bossi, Fooby, Swissmilk, Schweizer Brot (`WEB_QUELLEN`). Geladen werden nur diese Hosts (Schutz vor SSRF).
- Import: JSON-LD `Recipe`, fehlende Felder aus Microdata (Swissmilk). Zutatenzeilen werden zerlegt (`web_zutat_zerlegen`). Die Vorschau ist bearbeitbar, gespeichert wird über `rezepte.php?aktion=speichern` mit `quelle` = URL.
- Suche: Die Suchfunktionen der Websites sind in deren robots.txt gesperrt. Darum gibt es einen lokalen Index `web_rezepte` aus den Sitemaps (Titel aus der URL, echter Titel nach der Vorschau). Das Frontend lädt den Index alle 14 Tage neu, eine Quelle pro Anfrage. Die Fooby-Sitemap braucht ~40 s.
- Der direkte Zugriff auf die Algolia-API von Betty Bossi (Schlüssel aus deren JavaScript) ist bewusst nicht eingebaut.

## Regeln
- Optimistic Locking: `rezepte.version`, `mahlzeiten.version`. Ein Konflikt gibt 409 `{konflikt:true}` zurück.
- Löschschutz: Rezepte und Artikel, die noch verwendet werden, lassen sich nicht löschen (409). Für Duplikate gibt es «Artikel zusammenführen». Zeilen mit Einträgen und Verkürzen des Zeitraums gibt 409, ausser mit `erzwingen`.
- Ein Plan hat immer mindestens einen manager.
- Schemaänderungen nur additiv in `schema.sql`. Spaltenänderungen als ALTER in `install.php`.
- `.env` nie committen. `APP_KEY` nie ändern (Nextcloud-App-Passwörter).
- UI-Texte auf Deutsch (Schweiz, «ss» statt «ß»).

## Test (lokal, Docker)
- `rm-db` (mariadb:11) und `rm-app` (php:8.2-apache mit pdo_mysql, Projektordner gemountet, Port 8095), Netzwerk `rm-net`. `.env` mit `DB_HOST=rm-db`.
- `docker exec rm-app php /var/www/html/install.php` (unter Git Bash `MSYS_NO_PATHCONV=1` setzen).
- In der ersten Session lief ein API-End-to-End-Test (87 Prüfungen: Auth, CSRF, Rechte, Konflikte, Verschieben/Kopieren, Zeitraum ändern, Mengen im CSV, Login-Bremse) als Wegwerfskript im Scratchpad, nicht im Repo. Die UI wurde in Chrome geprüft (Kalender, Drag & Drop, Dialog, Mengen, Rezepteditor, Einstellungen, Handy-Liste).
- **Nextcloud nicht gegen einen echten Server getestet**, nur die Fehlerpfade (kein Ordner, Server nicht erreichbar).

## Offene Punkte / Ideen
- Einkaufsliste (Tage wählen → Mengen je Artikel+Einheit summieren, nach Abteilung) – `mengenSumme()` in `js/mengen.js` ist die Basis.
- PDF-Menüplan (eigener PDF-Writer wie in riko-budget `includes/pdf.php`).
- Schnittstelle (Token-API auf die Service-Schicht, evtl. eCamp-Import der Perioden).
- Drag & Drop funktioniert nur mit Maus. Auf Touch geht es über «Verschieben / Kopieren …» im Dialog.
