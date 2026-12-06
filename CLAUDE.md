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

## Preise und Kosten (Dez 2026)
- **Shop-Module** `includes/shops/<code>.php` (coop, migros, aldi, eigen): Jedes Modul erbt von `ShopModul` (`basis.php`) und endet mit `return new ShopXy();`. Die Registry ist `SHOP_MODULE` in `preis_service.php`. Ein neuer Laden = neue Datei + Eintrag in `SHOP_MODULE`. Die Basis liefert HTTP (nur https, ehrlicher UA, robots.txt, Pause `PREISE_PAUSE`), JSON-LD- und Kachel-Parser und den Packungsparser.
- **Kein Umgehen von Bot-Schutz**: 401/403/429 bzw. Captcha (DataDome, Akamai, Cloudflare) → `ShopGesperrt` → Status «gesperrt», kein Retry. Coop ist gesperrt (DataDome), Migros liefert serverseitig keine Preise (SPA). Ein Zugriff auf die internen APIs (Migros Gast-Token, Algolia o.ä.) ist bewusst nicht eingebaut. Für diese Läden gibt es das Lesezeichen «Preis → Riko» (`js/preise.js`, `lesezeichenQuelle`): Es liest JSON-LD und Kacheln im Browser der Person und öffnet `#/preisimport/<base64url>`. `browser_import()` speichert die Daten.
- **Coop-Sortiment-Sammler** (`js/sammler.js`, Dez 2026): Lesezeichen «Coop-Sortiment → Riko». Es läuft im Browser der Person auf coop.ch, liest die 10 Hauptkategorien von `/de/lebensmittel/c/supermarket` (oder nur die offene Kategorie) mit `?page=N&pageSize=200` und nimmt die Produkte aus `<meta data-pagecontent-json>` (`anchors[name=productTile].json.elements`: id, title, brand, quantity, price, priceContext, udoCat). 5 s Pause pro Seite (Crawl-delay der robots.txt; `?sort=` am Anfang ist dort gesperrt, darum ohne sort). Bei 403/429/Captcha bricht es ab, ohne erneuten Versuch. Die Daten gehen per `postMessage` an das Fenster `#/sammler` der App (nur von Herkünften mit `hat_sammler()`), das jede Seite über `preise.php?aktion=import` mit `daten.teil=1` speichert (kein Log, keine Zuordnung) und am Schluss `aktion=sammler_abschluss` aufruft (ein Log-Eintrag, `auto_zuordnen()`). Parser: `produkt_aus_struktur()` in `basis.php`. Fehlt die Packung, wird sie aus Preis ÷ Grundpreis berechnet (`shop_packung_aus_grundpreis`). Stand Dez 2026: Früchte & Gemüse = 598 Produkte in 3 Abrufen. Der eingebaute Browser der Desktop-App öffnet keine Popups, darum wurde der Ablauf dort in zwei Hälften getestet (Lesen auf coop.ch, Empfang mit simulierten Nachrichten).
- **Tabellen**: `shop_produkte` (Packung in Basiseinheit g/ml/Stk), `shop_preise` (1 Preis pro Tag = Verlauf), `shop_listen` (Kategorieseiten, täglich gelesen), `artikel_produkte` (art auto|manuell|abgelehnt, `bevorzugt`, `punkte`), `shop_laeufe` (Log, 90 Tage). `plaene.laden` = Standardladen des Plans (NULL = günstigster), `artikel.g_pro_stk` für Stk↔g.
- **Harmonisierung** (`harmonie_*` in `preis_service.php`): Umlaute/Grössen/Marken weg, Stamm, Komposita: Wortende-Treffer 0.85 (Butterzopf ⊃ Zopf), Wortanfang 0.35 (Milchschokolade ≠ Milch). Wörter nach «mit/und/an/auf/in/nach» im Produktnamen zählen halb («Grittibänz mit Hagelzucker» ≠ Zucker). Schwelle `HARMONIE_SCHWELLE` 0.6. Abgelehnte Paare werden nie wieder automatisch zugeordnet. `auto_zuordnen()` läuft nach jedem Preislauf und beim Anlegen von Artikeln.
- **Kosten** (`includes/kosten.php`): Einheiten → Basis (`EINHEIT_BASIS`), g↔ml mit Dichte 1 (als «ca.» markiert). Produktwahl: fester Laden (bevorzugtes Produkt zuerst) oder günstigster pro Basiseinheit. Hochrechnung = bekannte Kosten ÷ Abdeckung × (alle Personentage ÷ geplante Personentage). Die Bestellliste rundet auf ganze Packungen. Die Mengen kommen aus `plan_mengenzeilen()` (gleiche Logik wie `mengen.php`).
- **Cron**: `cron.php` (CLI oder `?token=CRON_TOKEN`, Lock-Datei) → `preise_aktualisieren()`: zuerst Listen, dann zugeordnete Produkte mit Preis älter als 20 h, max. `PREISE_MAX_PRO_LAUF`.
- **Getestet** (lokal, Dez 2026): Parser-/Matching-Tests, Service-E2E in einer zurückgerollten Transaktion (Zuordnung, Umrechnung, Kosten, Hochrechnung, Bestellliste, CSV, Ablehnen, Browser-Import, Zusammenführen). Live: Aldi-Kategorieseite liefert 60 Produkte, Coop gesperrt, Migros über das Lesezeichen (31 Produkte von einer Produktseite). Die UI wurde im Browser geprüft (Preise, Zuordnungsdialog, Kosten-Tab, Bestellliste, Badges in Rezept und Menü-Dialog).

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
- Einkaufsliste: Die Bestellliste pro Laden (`bestellliste()` in `kosten.php`) gibt es. Offen ist eine reine Mengenliste ohne Produkte/Preise.
- PDF-Menüplan (eigener PDF-Writer wie in riko-budget `includes/pdf.php`).
- Schnittstelle (Token-API auf die Service-Schicht, evtl. eCamp-Import der Perioden).
- Drag & Drop funktioniert nur mit Maus. Auf Touch geht es über «Verschieben / Kopieren …» im Dialog.
