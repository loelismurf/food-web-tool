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
- **Tabellen**: `shop_produkte` (Packung in Basiseinheit g/ml/Stk), `shop_preise` (1 Preis pro Tag = Verlauf), `shop_listen` (Kategorieseiten, täglich gelesen), `artikel_produkte` (art auto|manuell|abgelehnt, `bevorzugt`, `punkte`), `shop_laeufe` (Log, 90 Tage). `plaene.laden` = Standardladen des Plans (NULL = günstigster), `artikel.g_pro_stk` für Stk↔g.
- **Harmonisierung** (`harmonie_*` in `preis_service.php`): Umlaute/Grössen/Marken weg, Stamm, Komposita: Wortende-Treffer 0.85 (Butterzopf ⊃ Zopf), Wortanfang 0.35 (Milchschokolade ≠ Milch). Wörter nach «mit/und/an/auf/in/nach» im Produktnamen zählen halb («Grittibänz mit Hagelzucker» ≠ Zucker). Schwelle `HARMONIE_SCHWELLE` 0.6. Abgelehnte Paare werden nie wieder automatisch zugeordnet. `auto_zuordnen()` läuft nach jedem Preislauf und beim Anlegen von Artikeln.
- **Kosten** (`includes/kosten.php`): Einheiten → Basis (`EINHEIT_BASIS`), g↔ml mit Dichte 1 (als «ca.» markiert). Produktwahl: fester Laden (bevorzugtes Produkt zuerst) oder günstigster pro Basiseinheit. Hochrechnung = bekannte Kosten ÷ Abdeckung × (alle Personentage ÷ geplante Personentage). Die Bestellliste rundet auf ganze Packungen. Die Mengen kommen aus `plan_mengenzeilen()` (gleiche Logik wie `mengen.php`).
- **Cron**: `cron.php` (CLI oder `?token=CRON_TOKEN`, Lock-Datei) → `preise_aktualisieren()`: zuerst Listen, dann zugeordnete Produkte mit Preis älter als 20 h, max. `PREISE_MAX_PRO_LAUF`.
- **Getestet** (lokal, Dez 2026): Parser-/Matching-Tests, Service-E2E in einer zurückgerollten Transaktion (Zuordnung, Umrechnung, Kosten, Hochrechnung, Bestellliste, CSV, Ablehnen, Browser-Import, Zusammenführen). Live: Aldi-Kategorieseite liefert 60 Produkte, Coop gesperrt, Migros über das Lesezeichen (31 Produkte von einer Produktseite). Die UI wurde im Browser geprüft (Preise, Zuordnungsdialog, Kosten-Tab, Bestellliste, Badges in Rezept und Menü-Dialog).

## Organisationen, Admin-Bereich, Full Sync (Dez 2026)
- **Organisationen** (`organisationen`, `org_mitglieder` rolle admin|mitglied, `plaene.org_id`): Logik in `includes/org_service.php`, API `api/org.php`, UI `js/org.js` (`#/org/<id>`). Org-Admins sind in allen Plänen ihrer Org manager (`plan_rolle`). Ins Plan-Team und in die Benutzersuche kommen nur Org-Mitglieder. Eine Org hat immer mindestens einen Admin. Org-Admins dürfen nur Konten verwalten, die ausschliesslich in ihren Orgs sind und keine Systemadmins (`konto_verwaltbar`). `install.php` migriert: erste Org aus `ORG_NAME` mit allen Konten, Pläne ohne Org dorthin. Rezepte, Artikel und Preise bleiben global.
- **Admin-Bereich** `js/admin.js` (`#/admin/crawler|orgs|benutzer`), nur Systemadmins. Crawler-API: `api/crawler.php` (Preise aktualisieren, Listen speichern und löschen sind von `preise.php` hierher umgezogen).
- **Full Sync** (`includes/sync_service.php`, Tabellen `shop_syncs`, `shop_sync_urls` mit `prio`, `shop_einstellungen`, `app_status`): Warteschlange in der DB, abgearbeitet in Etappen von `cron.php` und vom offenen Admin-Tab (`sync_schritt`, ~20 s pro Anfrage). `GET_LOCK` pro Laden verhindert parallele Abrufe. Hooks im Shop-Modul: `sync_modus` (server|browser), `sync_start`, `sync_url_erlaubt`, `sync_prioritaet` (0 = zuerst, Lebensmittel), `sync_hinweis`, `sitemap_lesen`, `listen_links`, `name_aus_url`. `sync_url_normal` behält in der Query nur Seitenparameter.
  - Server-Sync (Aldi): Sitemap → Katalog (Name aus URL, ohne Preis), Kategorieseiten → Produkte mit Preis plus Links. Am Ende kommen die Kategorien als `shop_listen.quelle='sync'` in die tägliche Aktualisierung.
  - Browser-Sync (Migros, Coop): Der Server liest nur Sitemap bzw. Startseite. Das Lesezeichen (v3) liest die offene Seite, öffnet `#/preisimport` als Fenster `riko_import` und sendet per `postMessage` (wiederholt, bis die App mit `riko_antwort` antwortet; die App prüft den Ursprung gegen die Shop-Hosts). Ein direkter `fetch` zur App geht nicht: Die CSP der Läden (`connect-src`) blockiert ihn. `browser_import` → `sync_browser_seite` markiert die Seite (`ok|leer|fehler`), merkt neue Kategorie-Links und liefert `weiter` (nur bis `max_prio`), `lesen` und `pause`.
  - **«▶ Automatisch weiter»** im Lesezeichen arbeitet die Warteschlange im selben Tab ab, ohne Klicken pro Seite: `browser_lesen()` im Modul = `fetch` (Coop: Produkte stehen als `data-pagecontent-json` im HTML, gleicher Ursprung, eigene Browser-Sitzung) oder `rahmen` (Migros-SPA: Seite in einem kleinen iframe aufbauen, scrollen, lesen; ~5 s pro Seite). Bereich wählbar (nur Lebensmittel / + Haushalt / alles). Feste Pause (`shop_einstellung.pause`, mind. 2 s). Bei 401/403/429 oder Captcha (DataDome, PerimeterX, Cloudflare) hält der Lauf an und zeigt die Prüfung gross im Rahmen; die Person löst sie selbst. Gemeldet wird immer die URL aus der Warteschlange (auch nach Umleitung); liefert die App dieselbe Seite nochmals, stoppt der Lauf. Migros-Kacheln haben `content-visibility:auto`, darum liest das Lesezeichen bei leerem `innerText` die Textknoten. Lange Migros-Kategorien zeigen 100 Produkte und einen Link `?page=2`, der als eigene Seite in die Warteschlange kommt.
- **Zugangsdaten** pro Laden: `zugang_felder()` + `anmelden()` im Modul, gespeichert mit `verschluesseln()` in `shop_einstellungen.zugang`. Kein aktueller Laden braucht das (ein Login hilft nicht gegen DataDome).
- Getestet (lokal, Dez 2026): Aldi-Server-Sync komplett (196 Seiten, 2872 Produkte, 2589 mit Preis, 194 Kategorien täglich), Migros-Warteschlange aus der Sitemap (1332 Kategorien), Lesezeichen-Daten von einer echten Migros-Kategorie importiert (Weissmehl, 8 Produkte), Org-Rechte als Service-Test (24 Prüfungen, zurückgerollt), UI im Browser. Automatik (Dez 2026): Coop-Kategorie per `fetch` im Browser (28 Produkte mit Preis, Marke, Packung), Migros im iframe (Joghurts 100 Kacheln + `?page=2`, Eier 37), API mit `max_prio` und Fehlerseiten. Das Zusammenspiel der zwei Fenster (`window.open` + `postMessage`) und damit der ganze automatische Lauf konnte im eingebauten Browser nicht geprüft werden, weil er Popups als gleichen Tab öffnet.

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
- Lesezeichen-Popup, `postMessage` und «Automatisch weiter» in einem normalen Browser (Chrome, Firefox, Safari) end-to-end prüfen. Das Lesezeichen ist ~27 KB lang (Chrome/Firefox ok, Safari prüfen). Im Hintergrund-Tab drosselt der Browser die Timer stark.
- Drag & Drop funktioniert nur mit Maus. Auf Touch geht es über «Verschieben / Kopieren …» im Dialog.
