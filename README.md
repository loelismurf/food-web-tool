# Riko Menüplan

Menüplanung für Lager und Anlässe: Wochenplan mit konfigurierbaren Mahlzeiten-Zeilen (inkl. «Diverses» für Verbrauchsmaterial), Rezeptsammlung mit automatischer Mengenumrechnung, Rollen pro Plan, Export als CSV/JSON und optional nach Nextcloud.

## Voraussetzungen
- PHP 8.1+ (8.1 und 8.2 bekommen keine Sicherheitsupdates mehr) mit `pdo_mysql`, `mbstring`, `openssl`, `curl` und `dom` (für Nextcloud, Rezept-Import und Preisabfrage)
- MySQL 5.7+ / MariaDB 10.4+
- Apache mit `.htaccess` (mod_rewrite empfohlen)

## Installation (z.B. netcup)
1. Dateien hochladen (ohne `.git`, `.env`).
2. `.env.example` nach `.env` kopieren und ausfüllen: Datenbank, `ADMIN_USERNAME`, `ADMIN_PASSWORD` (min. 10 Zeichen), optional `APP_URL` und `NC_URL`.
3. `https://<domain>/install.php` aufrufen (Anmeldung mit DB-Benutzer und DB-Passwort aus der `.env`). Das Skript legt `APP_KEY`, die Tabellen und den Admin an. Man kann es gefahrlos mehrfach ausführen.
4. `install.php` vom Server löschen und `ADMIN_PASSWORD` aus der `.env` entfernen.
5. Als Admin anmelden. `install.php` legt die erste Organisation an (Name aus `ORG_NAME`, Standard «Pfadi Riko») und macht den Admin zu ihrem Admin. Unter **Organisation** Konten für das Team anlegen.

## Organisationen und Rollen
- **Systemadmin** (`users.role = admin`): sieht alles, verwaltet unter **Admin** die Crawler, alle Organisationen und alle Konten.
- **Organisation**: hat eigene Mitglieder und Pläne. Ihre **Admins** nehmen Mitglieder auf, legen Konten an, setzen Passwörter (nur für Konten, die in ihrer Organisation angelegt wurden und allein zu ihren Organisationen gehören; selbst registrierte und MiData-Konten verwaltet die Person selbst oder ein Systemadmin) und wählen den Standardladen. In allen Plänen der Organisation sind sie «Verantwortlich».
- **Plan**: Verantwortlich, Mitglied oder Gast wie bisher. Ins Plan-Team kommen nur Mitglieder der Organisation.
- Rezepte, Artikel und Preise teilen sich alle Organisationen.

## Konten, Registrierung und MiData
- **Konto erstellen** (Login-Seite): Jede Person kann sich selbst ein Konto anlegen (`REGISTRIERUNG=1`, Standard). Ausschalten mit `REGISTRIERUNG=0`, dann legen nur Admins Konten an.
- **Mit MiData anmelden** (optional): erscheint, sobald `MIDATA_CLIENT_ID` und `MIDATA_CLIENT_SECRET` in der `.env` stehen. Beim ersten Login entsteht ein Konto ohne Passwort (`MIDATA_REGISTRIERUNG=0` = nur bereits verbundene Konten). Bestehende Konten verbinden MiData im Benutzermenü (oben rechts) und können sich danach auf beide Arten anmelden.
- Selbst erstellte Konten (Formular oder MiData) brauchen eine Organisation, bevor sie etwas sehen. Dafür gibt es vier Wege:
  - **Organisations-ID** (z.B. `ABCD-2345`, steht auf der Seite der Organisation): bei der Registrierung oder danach eingeben. Die Admins der Organisation nehmen die Anfrage unter **Organisation** an oder lehnen sie ab. Sie bekommen dazu eine E-Mail, wenn im Profil eine Adresse steht.
  - **Einladung**: Ein Org-Admin lädt den Benutzernamen ein (**Organisation → Mitglied hinzufügen**), die Person nimmt an. Systemadmins nehmen direkt auf.
  - **MiData**: Wer in einer verknüpften MiData-Gruppe ist, kommt beim Anmelden über MiData automatisch dazu (siehe unten).
  - **Selbst gründen**: Jede Person kann ohne Freischaltung eine Organisation gründen und ist dort Admin. Rezepte, Artikel und Preise teilen sich alle Organisationen, gründen heisst also auch: dort mitarbeiten können.
- Bei jeder neuen Registrierung (Formular oder MiData) geht eine **E-Mail an den Admin**: an `ADMIN_EMAIL` aus der `.env` (mehrere mit Komma), sonst an alle Systemadmins mit E-Mail im Profil. Absender ist `MAIL_FROM`, sonst `noreply@<Domain aus APP_URL>`. `install.php` zeigt die Empfänger an. Schlägt der Versand fehl, klappt die Registrierung trotzdem (Grund im Error-Log).

### Organisationen aus MiData zuordnen
1. `MIDATA_SCOPE=with_roles` in der `.env` setzen. Der Scope muss für die OAuth-Applikation freigegeben sein, sonst klappt die Anmeldung nicht. Mit `name` liefert MiData keine Gruppen.
2. Unter **Organisation → MiData-Gruppen** die Gruppen verknüpfen: Abteilung und jede Stufe einzeln (MiData nennt bei einer Rolle nur die Gruppe selbst, nicht die Abteilung darüber). Systemadmins geben die Gruppen-ID ein (Zahl aus der Adresse, `db.scout.ch/groups/123`), Org-Admins sehen Vorschläge aus ihren eigenen Leitungsgruppen und denen von Mitgliedern, die selbst beigetreten sind.
3. Wer sich über MiData anmeldet, wird Mitglied (nie Admin). Passive, Ehemalige und Selbstregistrierte zählen nicht. Wer entfernt wurde, kommt nicht automatisch zurück. Wer in MiData austritt, bleibt Mitglied, bis ihn ein Admin entfernt.

### MiData einrichten
1. Beim Verband (PBS) eine OAuth-Applikation für db.scout.ch beantragen. Angaben: Redirect-URI `https://<domain>/oauth/midata.php` (genau so, `APP_URL` in der `.env` muss dazu passen) und Scope `with_roles` (oder `name`, dann ohne automatische Zuordnung).
2. Die erhaltene Client-ID und das Secret als `MIDATA_CLIENT_ID` und `MIDATA_CLIENT_SECRET` in die `.env` eintragen. `install.php` zeigt die Redirect-URI zur Kontrolle an.
3. Liegt die in MiData eingetragene Redirect-URI auf einer anderen Adresse: `extras/midata-weiterleitung.php` dort ablegen und `MIDATA_REDIRECT_URI` setzen (Anleitung in der Datei).

## Updates
Neue Dateien hochladen, `install.php` kurz wieder hochladen und aufrufen (spielt Schemaänderungen ein), danach wieder löschen. Bis dahin meldet das Tool, dass die Datenbank nicht aktuell ist.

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

Wenn nur URL-Aufrufe möglich sind: In der `.env` `CRON_TOKEN` setzen und `https://<domain>/cron.php?token=<CRON_TOKEN>` aufrufen lassen. `PREISE_MAX_PRO_LAUF` (Standard 150) begrenzt die Abrufe pro Lauf, `PREISE_PAUSE` (Sekunden, Standard 2) ist die Pause zwischen den Abrufen. Beides lässt sich unter **Admin → Crawler → Einstellungen** pro Laden überschreiben. Während eines Full Syncs lohnt sich ein zusätzlicher stündlicher Cronjob; er tut nichts, wenn nichts ansteht.

### Admin → Crawler (nur Systemadmins)
Pro Laden: Zahlen, tägliche Preise an/aus, Preise jetzt aktualisieren, Kategorien, Protokoll, Einstellungen und, falls ein Laden eine Anmeldung braucht, **Zugangsdaten** (verschlüsselt gespeichert).

**Full Sync** liest alle Produkte eines Ladens ein. Er läuft in Etappen (keine Hintergrundprozesse auf netcup): solange die Admin-Seite offen ist und bei jedem Cronjob. Die Warteschlange steht in der Datenbank. Man kann pausieren, fortsetzen, abbrechen und einzelne Seiten überspringen. `SYNC_MAX_SEITEN` (Standard 5000) begrenzt die Seiten pro Sync.
- **Server-Sync (Aldi)**: Produkt-Sitemap plus alle Kategorieseiten mit Seitenumbruch. Am Schluss werden die Kategorien in die tägliche Aktualisierung aufgenommen.
- **Server-Sync (Migros, Coop)**: über die Schnittstellen der Läden. Sperrt ein Laden den Server (HTTP 403, oft nur die Adresse des Webhosters), zeigt die Karte das passende Lesezeichen.
- **Browser-Sync (Migros, wenn der Server gesperrt ist)**: **«Im Browser lesen»** legt die Hauptkategorien als Warteschlange an, ohne Abruf vom Server. Auf migros.ch zuerst die Region wählen, sonst fehlen regionale Preise. Man öffnet eine Seite des Ladens im eigenen Browser, klickt das Lesezeichen und dann **«▶ Automatisch weiter»**: Das Lesezeichen arbeitet die Warteschlange selbst ab (die Seiten werden in einem kleinen Fenster aufgebaut), wahlweise nur Lebensmittel oder mit Haushalt, mit fester Pause zwischen den Seiten. Den Tab dabei offen und im Vordergrund lassen. Zeigt der Laden eine Sicherheitsprüfung, hält der Lauf an, bis man sie selbst gelöst hat. «Nur nächste Seite» geht weiterhin von Hand.

### Grenzen der Läden
Die Abfrage meldet sich ehrlich als `riko-menu/1.0` an, hält sich an die robots.txt und umgeht keinen Bot-Schutz.
- **Aldi**: Produkt- und Kategorieseiten lassen sich direkt lesen. Unter **Preise → Listen** eingetragene Kategorieseiten werden täglich ganz eingelesen.
- **Coop**: Die Seiten sind mit einem Captcha (DataDome) geschützt. Der automatische Abruf endet mit «gesperrt».
- **Migros**: Die Preise lädt die Seite erst im Browser nach. Der Server sieht keine Preise.

Für Coop und Migros gibt es das Lesezeichen **«Preis → Riko»** (unter **Preise** oder **Admin → Crawler**, in die Lesezeichenleiste ziehen). Man öffnet die Produkt- oder Kategorieseite im eigenen Browser und klickt das Lesezeichen. Es scrollt die Seite durch, damit alle Produkte laden, öffnet die App in einem zweiten Fenster und übergibt die Daten per `postMessage`. Die App muss dort angemeldet sein, und der Browser muss Popups von der Shop-Seite erlauben. Ein Login bei Coop oder Migros hilft gegen den Bot-Schutz nicht; darum gibt es dort keine Zugangsdaten. Die Shops lassen sich nicht in die App einbetten (iframe), darum läuft alles im eigenen Browserfenster.
