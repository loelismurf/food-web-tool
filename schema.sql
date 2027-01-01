-- Riko Menüplan - Datenbankschema (MySQL/MariaDB, utf8mb4)
-- Wird von install.php eingespielt (mehrfach gefahrlos ausfuehrbar). Aenderungen nur additiv.

CREATE TABLE IF NOT EXISTS users (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username        VARCHAR(100) NOT NULL UNIQUE,
    password_hash   VARCHAR(255) NOT NULL,
    display_name    VARCHAR(200) NOT NULL DEFAULT '',
    email           VARCHAR(255) NULL,
    role            ENUM('user','admin') NOT NULL DEFAULT 'user',
    aktiv           TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login      DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fehlgeschlagene Logins (Bremse gegen Passwort-Raten)
CREATE TABLE IF NOT EXISTS login_versuche (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    schluessel      VARCHAR(190) NOT NULL,
    zeit            DATETIME NOT NULL,
    INDEX idx_lv (schluessel, zeit)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nextcloud-Verbindung pro User (optional; App-Passwort aus Login Flow v2, verschluesselt)
CREATE TABLE IF NOT EXISTS nc_verbindungen (
    user_id         INT UNSIGNED PRIMARY KEY,
    nc_login        VARCHAR(255) NOT NULL,
    nc_user_id      VARCHAR(255) NOT NULL,
    app_passwort    TEXT NOT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ncv_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Plan = Lager/Anlass mit Datumsbereich (entspricht Camp + Period in eCamp)
CREATE TABLE IF NOT EXISTS plaene (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(200) NOT NULL,
    beschreibung    TEXT NULL,
    start_datum     DATE NOT NULL,
    end_datum       DATE NOT NULL,
    personen        INT UNSIGNED NOT NULL DEFAULT 0,
    nc_fileid       VARCHAR(64) NULL,
    nc_pfad         VARCHAR(1000) NULL,
    export_status   VARCHAR(20) NULL,
    export_meldung  TEXT NULL,
    export_at       DATETIME NULL,
    geaendert_at    DATETIME NULL,
    erstellt_von    INT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_plan_user FOREIGN KEY (erstellt_von) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rollen wie eCamp: manager (alles), mitglied (planen), gast (lesen)
CREATE TABLE IF NOT EXISTS plan_mitglieder (
    plan_id         INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    rolle           ENUM('manager','mitglied','gast') NOT NULL DEFAULT 'mitglied',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (plan_id, user_id),
    CONSTRAINT fk_pm_plan FOREIGN KEY (plan_id) REFERENCES plaene(id) ON DELETE CASCADE,
    CONSTRAINT fk_pm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Aufgeloester Nextcloud-Pfad des Planordners pro User (geteilte Ordner liegen ueberall anders)
CREATE TABLE IF NOT EXISTS plan_nc_pfade (
    plan_id         INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    pfad            VARCHAR(1000) NULL,
    rechte          VARCHAR(20) NULL,
    geprueft_at     DATETIME NOT NULL,
    PRIMARY KEY (plan_id, user_id),
    CONSTRAINT fk_pnp_plan FOREIGN KEY (plan_id) REFERENCES plaene(id) ON DELETE CASCADE,
    CONSTRAINT fk_pnp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Zeilen im Wochenplan (Zmorge, Zmittag, ..., Diverses). Pro Plan frei konfigurierbar.
CREATE TABLE IF NOT EXISTS mahlzeit_typen (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_id         INT UNSIGNED NOT NULL,
    name            VARCHAR(80) NOT NULL,
    art             ENUM('mahlzeit','diverses') NOT NULL DEFAULT 'mahlzeit',
    zeit            VARCHAR(5) NULL,
    sort            INT NOT NULL DEFAULT 0,
    CONSTRAINT fk_mt_plan FOREIGN KEY (plan_id) REFERENCES plaene(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kategorien mit Farbe (wie eCamp-Kategorien), z.B. Vegi, Grill, Picknick
CREATE TABLE IF NOT EXISTS kategorien (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_id         INT UNSIGNED NOT NULL,
    name            VARCHAR(80) NOT NULL,
    farbe           VARCHAR(7) NOT NULL DEFAULT '#4b8b6f',
    sort            INT NOT NULL DEFAULT 0,
    CONSTRAINT fk_kat_plan FOREIGN KEY (plan_id) REFERENCES plaene(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Angaben pro Tag. tag = Offset ab start_datum (0 = erster Tag), wie dayOffset in eCamp.
CREATE TABLE IF NOT EXISTS tage (
    plan_id         INT UNSIGNED NOT NULL,
    tag             INT NOT NULL,
    personen        INT UNSIGNED NULL,
    verantwortlich  VARCHAR(200) NULL,
    notiz           TEXT NULL,
    PRIMARY KEY (plan_id, tag),
    CONSTRAINT fk_tag_plan FOREIGN KEY (plan_id) REFERENCES plaene(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Artikel = Zutaten und Verbrauchsmaterial (global). Abteilung fuer die spaetere Einkaufsliste.
CREATE TABLE IF NOT EXISTS artikel (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(150) NOT NULL UNIQUE,
    einheit         VARCHAR(20) NOT NULL DEFAULT '',
    abteilung       VARCHAR(60) NOT NULL DEFAULT '',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rezepte (global). Zutatenmengen gelten fuer "portionen" Personen.
CREATE TABLE IF NOT EXISTS rezepte (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(200) NOT NULL,
    portionen       INT UNSIGNED NOT NULL DEFAULT 10,
    zubereitung     TEXT NULL,
    quelle          VARCHAR(500) NULL,
    tags            VARCHAR(300) NULL,
    version         INT UNSIGNED NOT NULL DEFAULT 1,
    erstellt_von    INT UNSIGNED NULL,
    geaendert_von   INT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_rez_user FOREIGN KEY (erstellt_von) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_rez_user2 FOREIGN KEY (geaendert_von) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rezept_zutaten (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rezept_id       INT UNSIGNED NOT NULL,
    artikel_id      INT UNSIGNED NOT NULL,
    menge           DECIMAL(12,3) NULL,
    einheit         VARCHAR(20) NOT NULL DEFAULT '',
    notiz           VARCHAR(200) NULL,
    sort            INT NOT NULL DEFAULT 0,
    CONSTRAINT fk_rz_rezept FOREIGN KEY (rezept_id) REFERENCES rezepte(id) ON DELETE CASCADE,
    CONSTRAINT fk_rz_artikel FOREIGN KEY (artikel_id) REFERENCES artikel(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eintrag in einer Zelle (Tag x Mahlzeit-Typ), entspricht ScheduleEntry/Activity in eCamp
CREATE TABLE IF NOT EXISTS mahlzeiten (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_id         INT UNSIGNED NOT NULL,
    tag             INT NOT NULL,
    typ_id          INT UNSIGNED NOT NULL,
    sort            INT NOT NULL DEFAULT 0,
    titel           VARCHAR(200) NOT NULL DEFAULT '',
    kategorie_id    INT UNSIGNED NULL,
    personen        INT UNSIGNED NULL,
    notiz           TEXT NULL,
    version         INT UNSIGNED NOT NULL DEFAULT 1,
    geaendert_von   INT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_mz_zelle (plan_id, tag, typ_id),
    CONSTRAINT fk_mz_plan FOREIGN KEY (plan_id) REFERENCES plaene(id) ON DELETE CASCADE,
    CONSTRAINT fk_mz_typ FOREIGN KEY (typ_id) REFERENCES mahlzeit_typen(id) ON DELETE CASCADE,
    CONSTRAINT fk_mz_kat FOREIGN KEY (kategorie_id) REFERENCES kategorien(id) ON DELETE SET NULL,
    CONSTRAINT fk_mz_user FOREIGN KEY (geaendert_von) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mahlzeit_rezepte (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    mahlzeit_id     INT UNSIGNED NOT NULL,
    rezept_id       INT UNSIGNED NOT NULL,
    personen        INT UNSIGNED NULL,
    sort            INT NOT NULL DEFAULT 0,
    CONSTRAINT fk_mr_mz FOREIGN KEY (mahlzeit_id) REFERENCES mahlzeiten(id) ON DELETE CASCADE,
    CONSTRAINT fk_mr_rez FOREIGN KEY (rezept_id) REFERENCES rezepte(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Zutaten eines Rezepts, nur fuer diesen Eintrag angepasst (mahlzeit_rezepte.angepasst = 1).
-- Ersetzen die Zutaten des Rezepts vollstaendig; Mengen gelten wie im Rezept fuer rezepte.portionen.
CREATE TABLE IF NOT EXISTS mahlzeit_rezept_zutaten (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    mahlzeit_rezept_id  INT UNSIGNED NOT NULL,
    artikel_id          INT UNSIGNED NOT NULL,
    menge               DECIMAL(12,3) NULL,
    einheit             VARCHAR(20) NOT NULL DEFAULT '',
    notiz               VARCHAR(200) NULL,
    sort                INT NOT NULL DEFAULT 0,
    CONSTRAINT fk_mrz_mr FOREIGN KEY (mahlzeit_rezept_id) REFERENCES mahlzeit_rezepte(id) ON DELETE CASCADE,
    CONSTRAINT fk_mrz_art FOREIGN KEY (artikel_id) REFERENCES artikel(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Direkt zugeordnete Artikel (v.a. fuer "Diverses": Verbrauchsmaterial, Brot, Getraenke ...)
CREATE TABLE IF NOT EXISTS mahlzeit_artikel (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    mahlzeit_id     INT UNSIGNED NOT NULL,
    artikel_id      INT UNSIGNED NOT NULL,
    menge           DECIMAL(12,3) NULL,
    einheit         VARCHAR(20) NOT NULL DEFAULT '',
    pro_person      TINYINT(1) NOT NULL DEFAULT 0,
    notiz           VARCHAR(200) NULL,
    sort            INT NOT NULL DEFAULT 0,
    CONSTRAINT fk_ma_mz FOREIGN KEY (mahlzeit_id) REFERENCES mahlzeiten(id) ON DELETE CASCADE,
    CONSTRAINT fk_ma_art FOREIGN KEY (artikel_id) REFERENCES artikel(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS verlauf (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_id         INT UNSIGNED NULL,
    user_id         INT UNSIGNED NULL,
    aktion          VARCHAR(50) NOT NULL,
    details         TEXT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_verlauf_plan (plan_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Personengruppen pro Plan (z.B. Wölfe, Pfadis, Pios, Leitung). faktor = Essmenge relativ zu 1 Portion.
-- Portionen einer Mahlzeit = Summe(anzahl x faktor) ueber alle Gruppen.
CREATE TABLE IF NOT EXISTS personengruppen (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_id         INT UNSIGNED NOT NULL,
    name            VARCHAR(80) NOT NULL,
    faktor          DECIMAL(4,2) NOT NULL DEFAULT 1.00,
    anzahl          INT UNSIGNED NOT NULL DEFAULT 0,
    sort            INT NOT NULL DEFAULT 0,
    CONSTRAINT fk_pg_plan FOREIGN KEY (plan_id) REFERENCES plaene(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Abweichende Anzahl einer Gruppe an einem Tag (ersetzt tage.personen)
CREATE TABLE IF NOT EXISTS tag_gruppen (
    plan_id         INT UNSIGNED NOT NULL,
    tag             INT NOT NULL,
    gruppe_id       INT UNSIGNED NOT NULL,
    anzahl          INT UNSIGNED NOT NULL,
    PRIMARY KEY (gruppe_id, tag),
    INDEX idx_tg_plan (plan_id, tag),
    CONSTRAINT fk_tg_plan FOREIGN KEY (plan_id) REFERENCES plaene(id) ON DELETE CASCADE,
    CONSTRAINT fk_tg_gruppe FOREIGN KEY (gruppe_id) REFERENCES personengruppen(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Abweichende Anzahl einer Gruppe bei einer einzelnen Mahlzeit (z.B. Pios essen auswaerts = 0)
CREATE TABLE IF NOT EXISTS mahlzeit_gruppen (
    mahlzeit_id     INT UNSIGNED NOT NULL,
    gruppe_id       INT UNSIGNED NOT NULL,
    anzahl          INT UNSIGNED NOT NULL,
    PRIMARY KEY (mahlzeit_id, gruppe_id),
    CONSTRAINT fk_mg_mz FOREIGN KEY (mahlzeit_id) REFERENCES mahlzeiten(id) ON DELETE CASCADE,
    CONSTRAINT fk_mg_gruppe FOREIGN KEY (gruppe_id) REFERENCES personengruppen(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Uhrzeit einer Zelle (Tag x Zeile), wenn sie vom Standard der Zeile (mahlzeit_typen.zeit) abweicht.
-- Gilt fuer alle Eintraege der Zelle. (mahlzeiten.zeit wird nicht mehr verwendet.)
CREATE TABLE IF NOT EXISTS zellen_zeiten (
    plan_id         INT UNSIGNED NOT NULL,
    tag             SMALLINT NOT NULL,
    typ_id          INT UNSIGNED NOT NULL,
    zeit            VARCHAR(5) NOT NULL,
    PRIMARY KEY (typ_id, tag),
    INDEX idx_zz_plan (plan_id, tag),
    CONSTRAINT fk_zz_plan FOREIGN KEY (plan_id) REFERENCES plaene(id) ON DELETE CASCADE,
    CONSTRAINT fk_zz_typ FOREIGN KEY (typ_id) REFERENCES mahlzeit_typen(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- Preise / Laeden (Dez 2026). Alle Daten der Crawler werden lokal gespeichert;
-- Kosten und Bestelllisten rechnen nur mit diesen gespeicherten Preisen.
-- =====================================================================

-- Produkte der Laeden (Cache). shop = Code des Moduls (coop, migros, aldi, eigen).
-- packung_einheit ist immer eine Basiseinheit: g | ml | Stk.
CREATE TABLE IF NOT EXISTS shop_produkte (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    shop            VARCHAR(20) NOT NULL,
    nummer          VARCHAR(60) NOT NULL,
    name            VARCHAR(250) NOT NULL,
    marke           VARCHAR(120) NULL,
    url             VARCHAR(1000) NULL,
    packung_menge   DECIMAL(12,3) NULL,
    packung_einheit VARCHAR(10) NULL,
    preis           DECIMAL(10,2) NULL,
    preis_at        DATETIME NULL,
    quelle          VARCHAR(20) NOT NULL DEFAULT 'crawler',
    gtin            VARCHAR(20) NULL,
    kategorie       VARCHAR(250) NULL,
    status          VARCHAR(20) NOT NULL DEFAULT 'neu',
    meldung         VARCHAR(500) NULL,
    geprueft_at     DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sp_nummer (shop, nummer),
    INDEX idx_sp_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preisverlauf: ein Preis pro Produkt und Tag
CREATE TABLE IF NOT EXISTS shop_preise (
    produkt_id      INT UNSIGNED NOT NULL,
    datum           DATE NOT NULL,
    preis           DECIMAL(10,2) NOT NULL,
    quelle          VARCHAR(20) NOT NULL DEFAULT 'crawler',
    PRIMARY KEY (produkt_id, datum),
    CONSTRAINT fk_spr_produkt FOREIGN KEY (produkt_id) REFERENCES shop_produkte(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preise pro Region (Migros-Genossenschaften) ausser der Standard-Region (deren Preis steht in shop_produkte).
-- Region eines Plans: plaene.migros_region ?? organisationen.migros_region ?? Standard des Moduls
-- (MIGROS_GENOSSENSCHAFT, gmaa). Ohne Zeile ist das Produkt in der Region nicht erhaeltlich.
CREATE TABLE IF NOT EXISTS shop_preise_region (
    produkt_id      INT UNSIGNED NOT NULL,
    region          VARCHAR(10) NOT NULL,
    preis           DECIMAL(10,2) NOT NULL,
    preis_at        DATETIME NOT NULL,
    PRIMARY KEY (produkt_id, region),
    CONSTRAINT fk_spreg_produkt FOREIGN KEY (produkt_id) REFERENCES shop_produkte(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Listen-/Kategorieseiten, die der Crawler taeglich liest (liefern viele Produkte auf einmal)
CREATE TABLE IF NOT EXISTS shop_listen (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    shop            VARCHAR(20) NOT NULL,
    url             VARCHAR(1000) NOT NULL,
    name            VARCHAR(200) NOT NULL DEFAULT '',
    aktiv           TINYINT(1) NOT NULL DEFAULT 1,
    status          VARCHAR(20) NULL,
    meldung         VARCHAR(500) NULL,
    produkte        INT UNSIGNED NOT NULL DEFAULT 0,
    geprueft_at     DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Harmonisierung: ein Artikel (z.B. «Zopf») zeigt auf Produkte verschiedener Laeden.
-- art: auto (vom Abgleich), manuell (von Hand), abgelehnt (Vorschlag verworfen, wird nicht neu gesetzt)
CREATE TABLE IF NOT EXISTS artikel_produkte (
    artikel_id      INT UNSIGNED NOT NULL,
    produkt_id      INT UNSIGNED NOT NULL,
    art             ENUM('auto','manuell','abgelehnt') NOT NULL DEFAULT 'auto',
    bevorzugt       TINYINT(1) NOT NULL DEFAULT 0,
    punkte          DECIMAL(4,3) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (artikel_id, produkt_id),
    INDEX idx_ap_produkt (produkt_id),
    CONSTRAINT fk_ap_artikel FOREIGN KEY (artikel_id) REFERENCES artikel(id) ON DELETE CASCADE,
    CONSTRAINT fk_ap_produkt FOREIGN KEY (produkt_id) REFERENCES shop_produkte(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Protokoll der Aktualisierungen (Cron, manuell, Browser-Import)
CREATE TABLE IF NOT EXISTS shop_laeufe (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    shop            VARCHAR(20) NOT NULL,
    art             VARCHAR(20) NOT NULL DEFAULT 'cron',
    gestartet_at    DATETIME NOT NULL,
    beendet_at      DATETIME NULL,
    geprueft        INT UNSIGNED NOT NULL DEFAULT 0,
    aktualisiert    INT UNSIGNED NOT NULL DEFAULT 0,
    fehler          INT UNSIGNED NOT NULL DEFAULT 0,
    status          VARCHAR(20) NULL,
    meldung         VARCHAR(1000) NULL,
    INDEX idx_sl_shop (shop, gestartet_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Suchindex fuer Rezepte von Websites (aus deren Sitemaps, siehe includes/webrezepte.php).
-- titel stammt aus der URL, bis jemand die Vorschau oeffnet (dann echter Titel, titel_echt = 1).
CREATE TABLE IF NOT EXISTS web_rezepte (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    quelle          VARCHAR(20) NOT NULL,
    url             VARCHAR(500) NOT NULL,
    url_hash        CHAR(40) NOT NULL,
    titel           VARCHAR(250) NOT NULL,
    titel_echt      TINYINT(1) NOT NULL DEFAULT 0,
    suchtext        VARCHAR(1000) NOT NULL,
    bild            VARCHAR(500) NULL,
    lauf            INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uq_wr_url (url_hash),
    INDEX idx_wr_quelle (quelle, lauf)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stand des Suchindex pro Website
CREATE TABLE IF NOT EXISTS web_quellen (
    quelle          VARCHAR(20) PRIMARY KEY,
    aktualisiert_at DATETIME NULL,
    versuch_at      DATETIME NULL,
    anzahl          INT UNSIGNED NOT NULL DEFAULT 0,
    fehler          VARCHAR(500) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- Organisationen (Dez 2026). Eine Organisation (z.B. eine Pfadi-Abteilung) hat Mitglieder
-- und Plaene. Org-Admins verwalten Mitglieder und Einstellungen ihrer Organisation und sind
-- in allen Plaenen der Organisation «Verantwortlich». Rezepte, Artikel und Preise bleiben global.
-- Systemadmins (users.role = 'admin') verwalten das ganze Tool (Organisationen, Benutzer, Crawler).
-- =====================================================================
CREATE TABLE IF NOT EXISTS organisationen (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(200) NOT NULL,
    laden           VARCHAR(20) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS org_mitglieder (
    org_id          INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    rolle           ENUM('admin','mitglied') NOT NULL DEFAULT 'mitglied',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (org_id, user_id),
    INDEX idx_om_user (user_id),
    CONSTRAINT fk_om_org FOREIGN KEY (org_id) REFERENCES organisationen(id) ON DELETE CASCADE,
    CONSTRAINT fk_om_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Beitritt zu Organisationen (Jan 2027). Spalten per Migration: organisationen.kennung (Organisations-ID
-- zum Weitergeben), org_mitglieder.quelle (admin|gruendung|anfrage|einladung|midata: wie jemand dazukam).
-- status: offen = Anfrage der Person, eingeladen = Einladung der Organisation (rolle gilt beim Annehmen),
--         gesperrt = abgelehnt oder entfernt (keine neue Anfrage, keine automatische Zuordnung ueber MiData)
CREATE TABLE IF NOT EXISTS org_anfragen (
    org_id          INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    status          VARCHAR(12) NOT NULL DEFAULT 'offen',
    rolle           ENUM('admin','mitglied') NOT NULL DEFAULT 'mitglied',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (org_id, user_id),
    INDEX idx_oa_user (user_id),
    CONSTRAINT fk_oa_org FOREIGN KEY (org_id) REFERENCES organisationen(id) ON DELETE CASCADE,
    CONSTRAINT fk_oa_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MiData-Gruppen (hitobito), deren Mitglieder automatisch in die Organisation kommen
CREATE TABLE IF NOT EXISTS org_midata_gruppen (
    gruppe_id       INT UNSIGNED PRIMARY KEY,
    org_id          INT UNSIGNED NOT NULL,
    name            VARCHAR(200) NOT NULL DEFAULT '',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_omg_org (org_id),
    CONSTRAINT fk_omg_org FOREIGN KEY (org_id) REFERENCES organisationen(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Gruppen einer Person laut MiData, Stand letzter MiData-Login (ohne passive Rollen).
-- leitung = 1: Rolle mit Leitungsrechten, darf die Gruppe mit einer Organisation verknuepfen
CREATE TABLE IF NOT EXISTS user_midata_gruppen (
    user_id         INT UNSIGNED NOT NULL,
    gruppe_id       INT UNSIGNED NOT NULL,
    name            VARCHAR(200) NOT NULL DEFAULT '',
    leitung         TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, gruppe_id),
    INDEX idx_umg_gruppe (gruppe_id),
    CONSTRAINT fk_umg_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- Crawler-Steuerung (Dez 2026, Admin-Bereich)
-- =====================================================================

-- Einstellungen pro Laden. Leere Werte = Standard aus der .env (PREISE_PAUSE, PREISE_MAX_PRO_LAUF).
-- zugang: Zugangsdaten (JSON, verschluesselt mit APP_KEY), nur fuer Laden-Module, die ein Login anbieten.
CREATE TABLE IF NOT EXISTS shop_einstellungen (
    shop            VARCHAR(20) PRIMARY KEY,
    aktiv           TINYINT(1) NOT NULL DEFAULT 1,
    pause           DECIMAL(5,2) NULL,
    max_pro_lauf    INT UNSIGNED NULL,
    zugang          TEXT NULL,
    zugang_status   VARCHAR(20) NULL,
    zugang_meldung  VARCHAR(500) NULL,
    zugang_at       DATETIME NULL,
    updated_at      DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Full Sync: alle Produkte eines Ladens suchen. modus server = der Server liest Sitemaps und
-- Kategorieseiten in Schritten (Cron oder offener Admin-Tab); modus browser = die Seiten werden im
-- eigenen Browser geoeffnet und mit dem Lesezeichen eingelesen (Laeden mit Bot-Schutz oder ohne
-- serverseitige Preise). status: laeuft | pausiert | fertig | abgebrochen | gesperrt | fehler
CREATE TABLE IF NOT EXISTS shop_syncs (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    shop            VARCHAR(20) NOT NULL,
    modus           VARCHAR(10) NOT NULL DEFAULT 'server',
    status          VARCHAR(20) NOT NULL DEFAULT 'laeuft',
    gestartet_von   INT UNSIGNED NULL,
    gestartet_at    DATETIME NOT NULL,
    schritt_at      DATETIME NULL,
    beendet_at      DATETIME NULL,
    seiten_fertig   INT UNSIGNED NOT NULL DEFAULT 0,
    seiten_fehler   INT UNSIGNED NOT NULL DEFAULT 0,
    produkte_neu    INT UNSIGNED NOT NULL DEFAULT 0,
    produkte_preis  INT UNSIGNED NOT NULL DEFAULT 0,
    meldung         VARCHAR(1000) NULL,
    INDEX idx_ss_shop (shop, id),
    CONSTRAINT fk_ss_user FOREIGN KEY (gestartet_von) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Warteschlange eines Syncs. art: sitemap | liste | produkt
-- status: offen | ok | leer | fehler | gesperrt | uebersprungen
CREATE TABLE IF NOT EXISTS shop_sync_urls (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sync_id         INT UNSIGNED NOT NULL,
    url             VARCHAR(1000) NOT NULL,
    url_hash        CHAR(40) NOT NULL,
    art             VARCHAR(10) NOT NULL,
    prio            TINYINT UNSIGNED NOT NULL DEFAULT 5,
    status          VARCHAR(20) NOT NULL DEFAULT 'offen',
    produkte        INT UNSIGNED NOT NULL DEFAULT 0,
    meldung         VARCHAR(500) NULL,
    erledigt_at     DATETIME NULL,
    UNIQUE KEY uq_ssu (sync_id, url_hash),
    INDEX idx_ssu_offen (sync_id, status, art, id),
    CONSTRAINT fk_ssu_sync FOREIGN KEY (sync_id) REFERENCES shop_syncs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kleine Statuswerte der App (z.B. letzter Cronlauf)
CREATE TABLE IF NOT EXISTS app_status (
    schluessel      VARCHAR(50) PRIMARY KEY,
    wert            VARCHAR(1000) NULL,
    geaendert_at    DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
