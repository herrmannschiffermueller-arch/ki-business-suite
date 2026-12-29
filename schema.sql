-- KI Business Suite: Tabellen (Präfix kbs_). Jede fachliche Tabelle trägt org_id (Mandant).
-- Persönliche, Finanz- und Projektdaten stehen verschlüsselt in TEXT-Spalten (AES-256-GCM, Schlüssel je Organisation,
-- siehe lib/Tresor.php). Suchen, Sortieren und Summieren über diese Spalten geschieht in PHP.
-- Wird von bin/db-aufbauen.php ausgeführt; alle Anweisungen sind wiederholbar (IF NOT EXISTS).

CREATE TABLE IF NOT EXISTS kbs_organisationen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kennung CHAR(10) NULL DEFAULT NULL,  -- Organisations-ID „KBS-123456“, nötig bei der Anmeldung
  `name` TEXT NOT NULL,
  `rechtsform` TEXT NOT NULL,
  `branche` TEXT NOT NULL,
  `strasse` TEXT NOT NULL,
  `plz` TEXT NOT NULL,
  `ort` TEXT NOT NULL,
  `land` TEXT NOT NULL,
  `telefon` TEXT NOT NULL,
  `email` TEXT NOT NULL,
  `website` TEXT NOT NULL,
  `ust_id` TEXT NOT NULL,
  `steuernummer` TEXT NOT NULL,
  `finanzamt` TEXT NULL DEFAULT NULL,
  `steuerberater` TEXT NULL DEFAULT NULL,
  `handelsregister` TEXT NOT NULL,
  `geschaeftsfuehrung` TEXT NOT NULL,
  `bank` TEXT NOT NULL,
  `iban` TEXT NOT NULL,
  `bic` TEXT NOT NULL,
  kleinunternehmer TINYINT(1) NOT NULL DEFAULT 0,
  logo_datei VARCHAR(80) NULL DEFAULT NULL,
  thema VARCHAR(20) NOT NULL DEFAULT 'hanse',
  thema_primaer CHAR(7) NULL DEFAULT NULL,
  thema_akzent CHAR(7) NULL DEFAULT NULL,
  fibu_modus ENUM('euer','doppik') NULL DEFAULT NULL,
  kontenrahmen ENUM('skr03','skr04') NOT NULL DEFAULT 'skr04',
  agent_anbieter VARCHAR(20) NULL DEFAULT NULL,
  agent_url VARCHAR(255) NULL DEFAULT NULL,
  agent_schluessel TEXT NULL DEFAULT NULL,
  agent_modell VARCHAR(180) NOT NULL DEFAULT '',  -- Standardmodell des KI-Assistenten als „anbieter:modell“ (KiModelle), Zugänge in kbs_agent_zugaenge
  agent_modus ENUM('lokal','ki') NOT NULL DEFAULT 'lokal',
  agent_bausteine VARCHAR(100) NOT NULL DEFAULT '',  -- vom Administrator der Organisation eingeschaltet: „websuche“, „mail“ (AgentBausteine::SCHALTER)
  apps_aus VARCHAR(500) NOT NULL DEFAULT '',  -- vom Plattform-Admin abgeschaltete Apps, z. B. „fibu,agil“ (leer = alle an)
  app_preise TEXT NULL DEFAULT NULL,  -- eigene Monatspreise der Organisation in Cent als JSON, z. B. {"fibu":3900} (fehlt = Preisliste)
  testzeitraum TINYINT(1) NOT NULL DEFAULT 0,  -- 1 = kostenloser Testzeitraum (30 Tage ab Freigabe, alle Apps), endet mit Speichern der Apps in der Plattform-Verwaltung
  zahlungsweise ENUM('monatlich','jaehrlich') NOT NULL DEFAULT 'monatlich',  -- bei der Registrierung gewählt, jährlich = 12 Monate im Voraus
  paket VARCHAR(60) NULL DEFAULT NULL,  -- gebuchtes Paket (Apps::PAKETE): „komplett“ oder „verein“
  max_benutzer SMALLINT UNSIGNED NOT NULL DEFAULT 20,  -- höchstens so viele aktive Benutzer (Plattform-Verwaltung, Benutzer::maxBenutzer())
  test_erinnert_am DATETIME NULL DEFAULT NULL,
  mkt_smtp TEXT NULL DEFAULT NULL,  -- Postfach für Marketing-Mails (JSON, mit Krypto verschlüsselt, MarketingMail::postfach)  -- Mail „Kunde werden?“ nach dem Testzeitraum verschickt (KundeWerden)
  freigabe_status ENUM('wartend','freigegeben','gesperrt','beendet') NOT NULL DEFAULT 'freigegeben',  -- beendet = Vertrag nach Kündigung ausgelaufen
  freigabe_schluessel CHAR(64) NULL DEFAULT NULL,
  freigegeben_am DATETIME NULL DEFAULT NULL,
  vertrag_beginn DATE NULL DEFAULT NULL,  -- Wechsel vom Test zum Kunden (Apps::testBeenden), leer = Tag der Freischaltung
  abrechnung_kontakt_id INT UNSIGNED NULL DEFAULT NULL,  -- Kontakt dieser Organisation beim Betreiber (andere Organisation, daher ohne Fremdschlüssel)
  laufzeit_beginn DATE NULL DEFAULT NULL,  -- Anker der Jahreslaufzeit, leer = Vertragsbeginn
  abrechnung_ab DATE NULL DEFAULT NULL,  -- frühester Tag der Abrechnung dieser Organisation (zusätzlich zu ABRECHNUNG_AB)
  zahlungsweise_neu ENUM('monatlich','jaehrlich') NULL DEFAULT NULL,  -- vorgemerkter Wechsel der Zahlungsweise
  zahlungsweise_ab DATE NULL DEFAULT NULL,
  daten_schluessel TEXT NULL DEFAULT NULL,
  mail_unterzeile VARCHAR(120) NULL DEFAULT NULL,  -- Zeile im Kopfband der Mails (GeschaeftsMail)
  mail_hinweis TEXT NULL DEFAULT NULL,  -- Vertraulichkeitshinweis der Mails: NULL = Standardtext, leer = keiner
  datenschutz_url VARCHAR(255) NULL DEFAULT NULL,
  termin_url VARCHAR(255) NULL DEFAULT NULL,  -- Terminlink, wenn die sendende Person keinen eigenen hat
  mail_web_zusatz VARCHAR(255) NULL DEFAULT NULL,  -- Web-Adresse in der Mailsignatur statt der Website
  assistent_beendet_am DATETIME NULL DEFAULT NULL,  -- Einrichtungsassistent beendet (abgewählt oder alles erledigt)
  mkt_pilot TINYINT(1) NOT NULL DEFAULT 0,  -- 1 = Bestandskunden-Vorschläge im Marketing (Plattform-Verwaltung, lib/Bestandskunden.php)
  assistent_ohne VARCHAR(100) NOT NULL DEFAULT '',  -- abgehakte Schritte, z. B. „kalender,ki“
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_organisationen_kennung (kennung)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_benutzer (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzername VARCHAR(60) NOT NULL,
  `name` TEXT NOT NULL,
  `email` TEXT NOT NULL,
  passwort_hash VARCHAR(255) NOT NULL,
  neues_passwort_hash VARCHAR(255) NULL DEFAULT NULL,  -- per Mail angefordertes Passwort („Passwort ändern?“), bis zur ersten Anmeldung damit
  neues_passwort_bis DATETIME NULL DEFAULT NULL,
  passwort_wechseln TINYINT(1) NOT NULL DEFAULT 0,  -- 1 = Erstpasswort aus der Willkommensmail, nach der Anmeldung eigenes Passwort Pflicht
  apps_gesperrt VARCHAR(255) NOT NULL DEFAULT '',  -- Apps, die dieser Benutzer nicht nutzen darf (Komma-Liste, nur für Rolle „Mitglied“, leer = alle Apps der Organisation)
  apps_frei VARCHAR(255) NOT NULL DEFAULT '',      -- Controlling-Bereiche, die für die Rolle „Mitglied“ freigegeben sind (Apps::NUR_FREIGABE)
  postfach_org TINYINT(1) NOT NULL DEFAULT 0,      -- 1 = darf in „Kommunikation“ das Postfach der Organisation nutzen (Administratoren immer)
  brief_online TINYINT(1) NOT NULL DEFAULT 0,      -- 1 = darf Geschäftsbriefe über einen Briefdienst senden (Administratoren immer)
  profilbild VARCHAR(80) NULL DEFAULT NULL,
  unterschrift VARCHAR(80) NULL DEFAULT NULL,  -- verschlüsseltes Unterschriftbild für Geschäftsbriefe
  agent_modell VARCHAR(180) NULL DEFAULT NULL,  -- im KI-Assistenten gewähltes Modell („anbieter:modell“), sonst Standard der Organisation
  mail_adresse TEXT NULL,  -- Adresse des Firmenpostfachs (sonst Vorschlag aus dem Namen)
  funktion TEXT NULL,      -- Funktion und Durchwahl für die Mailsignatur
  telefon TEXT NULL,
  termin_url TEXT NULL,    -- eigener Terminlink in der Mailsignatur
  bild_in_mail TINYINT(1) NOT NULL DEFAULT 0,  -- 1 = Profilbild erscheint in den eigenen Mails (schaltet nur die Person selbst)
  rolle ENUM('admin','mitglied') NOT NULL DEFAULT 'mitglied',
  aktiv TINYINT(1) NOT NULL DEFAULT 1,
  letzte_anmeldung DATETIME NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_benutzer_org_name (org_id, benutzername),  -- Benutzernamen sind je Organisation eindeutig
  KEY idx_kbs_benutzer_org (org_id),
  CONSTRAINT fk_kbs_benutzer_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Plattform-Administratoren (Betreiber der Suite): gehören zu keiner Organisation, geben Organisationen frei,
-- sperren und löschen sie (plattform/index.php). Anmeldung ohne Organisations-ID, Benutzernamen unter ihnen eindeutig.
CREATE TABLE IF NOT EXISTS kbs_plattform_admins (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  benutzername VARCHAR(60) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  passwort_hash VARCHAR(255) NOT NULL,
  aktiv TINYINT(1) NOT NULL DEFAULT 1,
  letzte_anmeldung DATETIME NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_plattform_admins_name (benutzername)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_anmeldeversuche (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  schluessel VARCHAR(190) NOT NULL,
  zeit DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_versuche (schluessel, zeit)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_captcha_verbraucht (
  signatur CHAR(64) NOT NULL,
  ablauf DATETIME NOT NULL,
  PRIMARY KEY (signatur),
  KEY idx_kbs_captcha_ablauf (ablauf)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fortlaufende Nummern je Organisation, Bereich und Jahr (Belege, Rechnungen)
CREATE TABLE IF NOT EXISTS kbs_zaehler (
  org_id INT UNSIGNED NOT NULL,
  bereich VARCHAR(20) NOT NULL,
  jahr SMALLINT UNSIGNED NOT NULL,
  letzte_nummer INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (org_id, bereich, jahr),
  CONSTRAINT fk_kbs_zaehler_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Kontakte ----------
CREATE TABLE IF NOT EXISTS kbs_kontakte (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  typ ENUM('person','firma') NOT NULL,
  firma_id INT UNSIGNED NULL DEFAULT NULL,
  `anrede` TEXT NOT NULL,
  `vorname` TEXT NOT NULL,
  `nachname` TEXT NOT NULL,
  `firmenname` TEXT NOT NULL,
  `position` TEXT NOT NULL,
  kontakt_rolle VARCHAR(20) NOT NULL DEFAULT '',
  `email` TEXT NOT NULL,
  `rechnungsmail` TEXT NULL,                  -- nur bei Rolle Rechnungskontakt: dorthin gehen Rechnungen
  `telefon` TEXT NOT NULL,
  `mobil` TEXT NOT NULL,
  `fax` TEXT NULL,
  `strasse` TEXT NOT NULL,
  `plz` TEXT NOT NULL,
  `ort` TEXT NOT NULL,
  `land` TEXT NOT NULL,
  `website` TEXT NOT NULL,
  `ust_id` TEXT NOT NULL,
  `kontaktperson` TEXT NULL,                  -- Ansprechpartner eines Lieferanten, so wie er in der Anrede steht
  `iban` TEXT NULL,                           -- Bankverbindung eines Lieferanten für Überweisungen
  kunde TINYINT(1) NOT NULL DEFAULT 0,
  lieferant TINYINT(1) NOT NULL DEFAULT 0,
  partner TINYINT(1) NOT NULL DEFAULT 0,
  lieferantennummer VARCHAR(20) NULL DEFAULT NULL,
  `notiz` TEXT NULL,
  erechnung TINYINT(1) NOT NULL DEFAULT 0,        -- erhält E-Rechnungen (Firma oder Person ohne Firma)
  `leitweg_id` TEXT NULL,                     -- Behörden: Leitweg-ID, schaltet die E-Rechnung ein
  letzter_auftrag_am DATE NULL DEFAULT NULL,  -- von Hand oder per Import, für Aufträge außerhalb der Suite
  foto VARCHAR(40) NULL DEFAULT NULL,         -- Dateiname des Fotos/Logos unter daten/kontaktfotos (verschlüsselt abgelegt)
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_kontakte_org (org_id, typ),
  KEY idx_kbs_kontakte_firma (firma_id),
  UNIQUE KEY uq_kbs_kontakte_liefnr (org_id, lieferantennummer),
  CONSTRAINT fk_kbs_kontakte_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_kontakte_firma FOREIGN KEY (firma_id) REFERENCES kbs_kontakte (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- CRM ----------
CREATE TABLE IF NOT EXISTS kbs_crm_chancen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `titel` TEXT NOT NULL,
  kontakt_id INT UNSIGNED NULL DEFAULT NULL,
  ansprechpartner_id INT UNSIGNED NULL DEFAULT NULL,
  phase ENUM('neu','qualifiziert','angebot','verhandlung','bestaetigt','gewonnen','verloren') NOT NULL DEFAULT 'neu',
  `wert` TEXT NOT NULL,
  wahrscheinlichkeit TINYINT UNSIGNED NOT NULL DEFAULT 10,
  erwartet_am DATE NULL DEFAULT NULL,
  projektstart_am DATE NULL DEFAULT NULL,
  `naechster_schritt` TEXT NOT NULL,
  naechster_schritt_am DATE NULL DEFAULT NULL,
  verantwortlich_id INT UNSIGNED NULL DEFAULT NULL,
  angebot_erstellt TINYINT(1) NOT NULL DEFAULT 0,
  unterlagen_erstellt TINYINT(1) NOT NULL DEFAULT 0,
  reise ENUM('nein','bahn','auto','flugzeug') NOT NULL DEFAULT 'nein',
  lokation VARCHAR(20) NOT NULL DEFAULT '',   -- online, inhouse, hotel, konferenzzentrum, messe oder leer
  unterkunft_gebucht TINYINT(1) NOT NULL DEFAULT 0,
  `notiz` TEXT NULL,
  rechnung_id INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_chancen_org (org_id, phase),
  CONSTRAINT fk_kbs_chancen_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_chancen_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_chancen_ansprechpartner FOREIGN KEY (ansprechpartner_id) REFERENCES kbs_kontakte (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_chancen_benutzer FOREIGN KEY (verantwortlich_id) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Frühere Eingaben von „Nächster Schritt“ (samt Fälligkeit) und „Notiz“ einer Verkaufschance (Text verschlüsselt)
CREATE TABLE IF NOT EXISTS kbs_crm_historie (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  chance_id INT UNSIGNED NOT NULL,
  feld ENUM('schritt','notiz') NOT NULL,
  `text` TEXT NOT NULL,
  faellig_am DATE NULL DEFAULT NULL,
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  ersetzt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_crm_historie_chance (org_id, chance_id, feld),
  CONSTRAINT fk_kbs_crm_historie_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_crm_historie_chance FOREIGN KEY (chance_id) REFERENCES kbs_crm_chancen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_crm_historie_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_crm_aktivitaeten (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  chance_id INT UNSIGNED NULL DEFAULT NULL,
  kontakt_id INT UNSIGNED NULL DEFAULT NULL,
  art ENUM('notiz','anruf','mail','termin') NOT NULL DEFAULT 'notiz',
  `text` TEXT NOT NULL,
  zeitpunkt DATETIME NOT NULL,
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_akt_org (org_id, zeitpunkt),
  KEY idx_kbs_akt_chance (chance_id),
  KEY idx_kbs_akt_kontakt (kontakt_id),
  CONSTRAINT fk_kbs_akt_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_akt_chance FOREIGN KEY (chance_id) REFERENCES kbs_crm_chancen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_akt_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_akt_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Projekte (Projekt- und Portfoliomanagement, übernommen aus hsc-ppm) ----------
-- Geschäftsfelder (Bereiche) mit ihrer Kapazität in FTE für die Ressourcenplanung
CREATE TABLE IF NOT EXISTS kbs_ppm_bereiche (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  kapazitaet_fte DECIMAL(5,1) NOT NULL DEFAULT 0,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_ppm_bereiche_org (org_id),
  CONSTRAINT fk_kbs_ppm_bereiche_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- bereich_id und leitung_id ohne Fremdschlüssel (beim Nachrüsten bestehender Tabellen ergänzt); Projekte setzt sie beim Löschen zurück.
CREATE TABLE IF NOT EXISTS kbs_projekte (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  kuerzel VARCHAR(20) NULL DEFAULT NULL,
  `name` TEXT NOT NULL,
  kontakt_id INT UNSIGNED NULL DEFAULT NULL,
  bereich_id INT UNSIGNED NULL DEFAULT NULL,
  leitung_id INT UNSIGNED NULL DEFAULT NULL,
  leitung_mitarbeiter_id INT UNSIGNED NULL DEFAULT NULL,  -- Projektleitung aus dem Personal ohne Benutzerkonto
  projektart ENUM('kunde','intern','gefoerdert') NOT NULL DEFAULT 'kunde',
  `foerdergeber` TEXT NULL,
  status ENUM('geplant','aktiv','pausiert','abgeschlossen') NOT NULL DEFAULT 'geplant',
  phase ENUM('initiierung','planung','durchfuehrung','abschluss') NOT NULL DEFAULT 'planung',
  prioritaet ENUM('hoch','mittel','niedrig') NOT NULL DEFAULT 'mittel',
  start DATE NULL DEFAULT NULL,
  ende DATE NULL DEFAULT NULL,
  `budget` TEXT NOT NULL,
  `kosten_ist` TEXT NULL,
  `stundensatz` TEXT NOT NULL,
  fortschritt TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ampel_gesamt ENUM('gruen','gelb','rot') NOT NULL DEFAULT 'gruen',
  ampel_termine ENUM('gruen','gelb','rot') NOT NULL DEFAULT 'gruen',
  ampel_kosten ENUM('gruen','gelb','rot') NOT NULL DEFAULT 'gruen',
  ampel_qualitaet ENUM('gruen','gelb','rot') NOT NULL DEFAULT 'gruen',
  bedeutung TINYINT UNSIGNED NOT NULL DEFAULT 3,
  risiko TINYINT UNSIGNED NOT NULL DEFAULT 3,
  `beschreibung` TEXT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  geaendert_am TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_projekte_kuerzel (org_id, kuerzel),
  KEY idx_kbs_projekte_org (org_id, status),
  CONSTRAINT fk_kbs_projekte_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_projekte_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_aufgaben (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  projekt_id INT UNSIGNED NOT NULL,
  `titel` TEXT NOT NULL,
  `beschreibung` TEXT NULL,
  status ENUM('offen','in_arbeit','abnahme','erledigt') NOT NULL DEFAULT 'offen',
  prioritaet ENUM('niedrig','normal','hoch') NOT NULL DEFAULT 'normal',
  beginn_am DATE NULL DEFAULT NULL,
  faellig_am DATE NULL DEFAULT NULL,  -- Ende der Aufgabe, zugleich die Frist
  zustaendig_id INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_aufgaben_projekt (projekt_id, status),
  KEY idx_kbs_aufgaben_org (org_id),
  CONSTRAINT fk_kbs_aufgaben_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_aufgaben_projekt FOREIGN KEY (projekt_id) REFERENCES kbs_projekte (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_aufgaben_benutzer FOREIGN KEY (zustaendig_id) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_zeiten (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  projekt_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  datum DATE NOT NULL,
  `stunden` TEXT NOT NULL,
  `text` TEXT NOT NULL,
  abgerechnet_rechnung_id INT UNSIGNED NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_zeiten_projekt (projekt_id, datum),
  KEY idx_kbs_zeiten_org (org_id),
  CONSTRAINT fk_kbs_zeiten_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_zeiten_projekt FOREIGN KEY (projekt_id) REFERENCES kbs_projekte (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_zeiten_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Meilensteine, Risiken und Ressourcen klassischer Projekte (PPM)
CREATE TABLE IF NOT EXISTS kbs_ppm_meilensteine (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  projekt_id INT UNSIGNED NOT NULL,
  `titel` TEXT NOT NULL,
  plan_datum DATE NOT NULL,
  ist_datum DATE NULL DEFAULT NULL,
  status ENUM('offen','erreicht','verschoben') NOT NULL DEFAULT 'offen',
  PRIMARY KEY (id),
  KEY idx_kbs_ppm_ms_projekt (projekt_id, plan_datum),
  KEY idx_kbs_ppm_ms_org (org_id, status, plan_datum),
  CONSTRAINT fk_kbs_ppm_ms_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_ppm_ms_projekt FOREIGN KEY (projekt_id) REFERENCES kbs_projekte (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_ppm_risiken (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  projekt_id INT UNSIGNED NOT NULL,
  `titel` TEXT NOT NULL,
  wahrscheinlichkeit TINYINT UNSIGNED NOT NULL DEFAULT 3,
  auswirkung TINYINT UNSIGNED NOT NULL DEFAULT 3,
  `massnahme` TEXT NULL,
  status ENUM('offen','geschlossen') NOT NULL DEFAULT 'offen',
  PRIMARY KEY (id),
  KEY idx_kbs_ppm_ri_projekt (projekt_id),
  KEY idx_kbs_ppm_ri_org (org_id, status),
  CONSTRAINT fk_kbs_ppm_ri_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_ppm_ri_projekt FOREIGN KEY (projekt_id) REFERENCES kbs_projekte (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Geplanter Personalbedarf je Projekt, Geschäftsfeld und Quartal („2027-Q1“) in FTE
CREATE TABLE IF NOT EXISTS kbs_ppm_ressourcen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  projekt_id INT UNSIGNED NOT NULL,
  bereich_id INT UNSIGNED NOT NULL,
  quartal CHAR(7) NOT NULL,
  fte DECIMAL(4,1) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_ppm_ressource (projekt_id, bereich_id, quartal),
  KEY idx_kbs_ppm_re_org (org_id, quartal),
  CONSTRAINT fk_kbs_ppm_re_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_ppm_re_projekt FOREIGN KEY (projekt_id) REFERENCES kbs_projekte (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_ppm_re_bereich FOREIGN KEY (bereich_id) REFERENCES kbs_ppm_bereiche (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Agile Projekte (Scrum, Nexus, Kanban): ganzer Projektstand als verschlüsseltes JSON-Dokument
CREATE TABLE IF NOT EXISTS kbs_agil_projekte (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  typ ENUM('scrum','nexus','kanban') NOT NULL,
  `daten` MEDIUMTEXT NOT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  archiviert TINYINT(1) NOT NULL DEFAULT 0,
  erstellt_von INT UNSIGNED NULL DEFAULT NULL,
  geaendert_von INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am DATETIME NOT NULL,
  geaendert_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_agil_org (org_id, archiviert, geaendert_am),
  CONSTRAINT fk_kbs_agil_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_agil_erstellt FOREIGN KEY (erstellt_von) REFERENCES kbs_benutzer (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_agil_geaendert FOREIGN KEY (geaendert_von) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Rechnungen ----------
CREATE TABLE IF NOT EXISTS kbs_rechnungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  nummer VARCHAR(20) NULL DEFAULT NULL,
  kontakt_id INT UNSIGNED NULL DEFAULT NULL,
  `empfaenger` TEXT NOT NULL,
  datum DATE NOT NULL,
  `leistungsdatum` TEXT NOT NULL,
  faellig_am DATE NOT NULL,
  status ENUM('entwurf','offen','bezahlt','storniert') NOT NULL DEFAULT 'entwurf',
  art ENUM('rechnung','gutschrift','storno') NOT NULL DEFAULT 'rechnung',  -- Gutschrift = Rechnungskorrektur zur Rechnung bezug_id
  bezug_id INT UNSIGNED NULL DEFAULT NULL,
  verrechnet TINYINT(1) NOT NULL DEFAULT 0,  -- Gutschrift mit der offenen Ursprungsrechnung verrechnet statt ausgezahlt
  `betreff` TEXT NOT NULL,
  `einleitung` TEXT NULL,
  `schluss` TEXT NULL,
  `netto` TEXT NOT NULL,
  `ust` TEXT NOT NULL,
  `brutto` TEXT NOT NULL,
  bezahlt_am DATE NULL DEFAULT NULL,
  forderung_buchung_id INT UNSIGNED NULL DEFAULT NULL,  -- doppelte Buchführung: Buchung „Forderungen an Erlöse“ beim Stellen
  versendet_am DATETIME NULL DEFAULT NULL,
  `versendet_an` TEXT NULL,
  `vorlage` MEDIUMTEXT NULL,  -- beim Stellen festgehaltene Rechnungsvorlage (JSON, verschlüsselt)
  `e_stand` MEDIUMTEXT NULL,  -- beim Stellen festgehaltene Absender- und Empfängerdaten (JSON, verschlüsselt)
  `e_xml` MEDIUMTEXT NULL,    -- E-Rechnung (XRechnung), einmal erzeugt und dann unverändert (verschlüsselt)
  e_geladen_am DATETIME NULL DEFAULT NULL,
  leistung_von DATE NULL DEFAULT NULL,
  leistung_bis DATE NULL DEFAULT NULL,
  `referenz` TEXT NULL,       -- Bestellnummer / Referenz des Kunden
  ust0_grund VARCHAR(20) NOT NULL DEFAULT '',
  ust0_paragraf VARCHAR(40) NOT NULL DEFAULT '',
  chance_id INT UNSIGNED NULL DEFAULT NULL,
  projekt_id INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_rechnungen_nummer (org_id, nummer),
  KEY idx_kbs_rechnungen_status (org_id, status),
  CONSTRAINT fk_kbs_rechnungen_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_rechnungen_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_rechnungen_chance FOREIGN KEY (chance_id) REFERENCES kbs_crm_chancen (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_rechnungen_projekt FOREIGN KEY (projekt_id) REFERENCES kbs_projekte (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_rechnung_positionen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  rechnung_id INT UNSIGNED NOT NULL,
  pos SMALLINT UNSIGNED NOT NULL,
  `text` TEXT NOT NULL,
  `menge` TEXT NOT NULL,
  `einheit` TEXT NOT NULL,
  `einzelpreis` TEXT NOT NULL,
  ust_satz TINYINT UNSIGNED NOT NULL DEFAULT 19,
  PRIMARY KEY (id),
  KEY idx_kbs_positionen_rechnung (rechnung_id, pos),
  CONSTRAINT fk_kbs_positionen_rechnung FOREIGN KEY (rechnung_id) REFERENCES kbs_rechnungen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dateianhänge an Rechnungen: Dateien verschlüsselt unter daten/rechnung-anhaenge/ (RechnungAnhaenge).
-- Ohne rechnung_id hängen sie am Formular-Schlüssel einer noch nicht gespeicherten Rechnung und verfallen nach einem Tag.
CREATE TABLE IF NOT EXISTS kbs_rechnung_anhaenge (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  rechnung_id INT UNSIGNED NULL DEFAULT NULL,
  formular CHAR(32) NOT NULL DEFAULT '',
  benutzer_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  groesse INT UNSIGNED NOT NULL,
  datei CHAR(36) NOT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_r_anhang (org_id, rechnung_id),
  CONSTRAINT fk_kbs_r_anhang_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_r_anhang_rechnung FOREIGN KEY (rechnung_id) REFERENCES kbs_rechnungen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rechnungsvorlage je Organisation (RechnungVorlage): Einstellungen als verschlüsseltes JSON
CREATE TABLE IF NOT EXISTS kbs_rechnung_vorlagen (
  org_id INT UNSIGNED NOT NULL,
  `vorlage` MEDIUMTEXT NOT NULL,
  geaendert_am DATETIME NOT NULL,
  PRIMARY KEY (org_id),
  CONSTRAINT fk_kbs_rechnung_vorlage_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Briefpapier für Rechnungen: Dateien unter daten/briefpapier/<Organisation>/
CREATE TABLE IF NOT EXISTS kbs_rechnung_briefpapier (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  datei VARCHAR(40) NOT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_rechnung_briefpapier_org (org_id),
  CONSTRAINT fk_kbs_rechnung_briefpapier_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- FIBU: EÜR ----------
CREATE TABLE IF NOT EXISTS kbs_euer_konten (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  art ENUM('bank','kasse') NOT NULL DEFAULT 'bank',
  `anfangsbestand` TEXT NOT NULL,
  aktiv TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  KEY idx_kbs_euer_konten_org (org_id),
  CONSTRAINT fk_kbs_euer_konten_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_euer_kategorien (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  typ ENUM('einnahme','ausgabe') NOT NULL,
  konto VARCHAR(5) NULL DEFAULT NULL,
  aktiv TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_euer_kat (org_id, typ, name),
  CONSTRAINT fk_kbs_euer_kat_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_euer_buchungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  belegnummer VARCHAR(20) NOT NULL,
  datum DATE NOT NULL,
  typ ENUM('einnahme','ausgabe') NOT NULL,
  konto_id INT UNSIGNED NOT NULL,
  kategorie_id INT UNSIGNED NOT NULL,
  `text` TEXT NOT NULL,
  `brutto` TEXT NOT NULL,
  ust_satz TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `netto` TEXT NOT NULL,
  `ust` TEXT NOT NULL,
  rechnung_id INT UNSIGNED NULL DEFAULT NULL,
  storno_von_id INT UNSIGNED NULL DEFAULT NULL,
  umbuchung_id INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_euer_beleg (org_id, belegnummer),
  UNIQUE KEY uq_kbs_euer_storno (storno_von_id),
  KEY idx_kbs_euer_buchungen_datum (org_id, datum),
  CONSTRAINT fk_kbs_euer_b_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_euer_b_konto FOREIGN KEY (konto_id) REFERENCES kbs_euer_konten (id),
  CONSTRAINT fk_kbs_euer_b_kat FOREIGN KEY (kategorie_id) REFERENCES kbs_euer_kategorien (id),
  CONSTRAINT fk_kbs_euer_b_rechnung FOREIGN KEY (rechnung_id) REFERENCES kbs_rechnungen (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- FIBU: Doppelte Buchführung (SKR03 oder SKR04, siehe Kontenrahmen) ----------
CREATE TABLE IF NOT EXISTS kbs_dp_konten (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  nummer VARCHAR(5) NOT NULL,
  bezeichnung VARCHAR(255) NOT NULL,
  klasse TINYINT UNSIGNED NOT NULL,
  art ENUM('aktiv','passiv','aufwand','ertrag','neutral') NOT NULL,
  ust_schluessel ENUM('vst19','vst7','ust19','ust7') NULL DEFAULT NULL,
  aktiv TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_dp_konten_nummer (org_id, nummer),
  UNIQUE KEY uq_kbs_dp_konten_ust (org_id, ust_schluessel),
  CONSTRAINT fk_kbs_dp_konten_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_dp_jahre (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  jahr SMALLINT UNSIGNED NOT NULL,
  von DATE NOT NULL,
  bis DATE NOT NULL,
  gesperrt TINYINT(1) NOT NULL DEFAULT 0,
  ergebnis_konto VARCHAR(5) NULL DEFAULT NULL,  -- Eigenkapitalkonto für das Jahresergebnis im Vortrag, NULL = nach Rechtsform
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_dp_jahre (org_id, jahr),
  CONSTRAINT fk_kbs_dp_jahre_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_dp_buchungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  jahr_id INT UNSIGNED NOT NULL,
  belegnummer VARCHAR(20) NOT NULL,
  datum DATE NOT NULL,
  `text` TEXT NOT NULL,
  storno_von_id INT UNSIGNED NULL DEFAULT NULL,
  rechnung_id INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_dp_beleg (org_id, belegnummer),
  UNIQUE KEY uq_kbs_dp_storno (storno_von_id),
  KEY idx_kbs_dp_jahr_datum (jahr_id, datum),
  CONSTRAINT fk_kbs_dp_b_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_dp_b_jahr FOREIGN KEY (jahr_id) REFERENCES kbs_dp_jahre (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_dp_b_storno FOREIGN KEY (storno_von_id) REFERENCES kbs_dp_buchungen (id),
  CONSTRAINT fk_kbs_dp_b_rechnung FOREIGN KEY (rechnung_id) REFERENCES kbs_rechnungen (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_dp_zeilen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  buchung_id INT UNSIGNED NOT NULL,
  konto_id INT UNSIGNED NOT NULL,
  `soll` TEXT NOT NULL,
  `haben` TEXT NOT NULL,
  ust_schluessel ENUM('vst19','vst7','ust19','ust7') NULL DEFAULT NULL,
  automatisch TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_kbs_dp_zeilen_buchung (buchung_id),
  KEY idx_kbs_dp_zeilen_konto (konto_id),
  CONSTRAINT fk_kbs_dp_z_buchung FOREIGN KEY (buchung_id) REFERENCES kbs_dp_buchungen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_dp_z_konto FOREIGN KEY (konto_id) REFERENCES kbs_dp_konten (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- KI-Assistent ----------
CREATE TABLE IF NOT EXISTS kbs_agent_nachrichten (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  rolle ENUM('user','assistant') NOT NULL,
  inhalt MEDIUMTEXT NOT NULL,
  kreis VARCHAR(10) NOT NULL DEFAULT '', -- getrennter Gesprächskreis reiner Chat-Anbieter (Bildmodelle)
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_agent_n (org_id, benutzer_id, id),
  CONSTRAINT fk_kbs_agent_n_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_agent_n_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- KI-Zugänge einer Organisation: je Anbieter Schlüssel (Krypto), Region/Adresse und freigegebene Modelle (JSON-Liste).
-- Mehrere Anbieter gleichzeitig; die Benutzer wählen das Modell im KI-Assistenten (KiModelle).
CREATE TABLE IF NOT EXISTS kbs_agent_zugaenge (
  org_id INT UNSIGNED NOT NULL,
  anbieter VARCHAR(20) NOT NULL,
  url VARCHAR(255) NULL DEFAULT NULL,
  schluessel TEXT NOT NULL,
  aws_zugang TEXT NULL DEFAULT NULL,  -- nur Bedrock: Zugangskennung und Geheimschlüssel (JSON, Krypto) für Claude und Bilder über bedrock-runtime (AwsSigV4)
  modelle TEXT NOT NULL,
  abgelehnt TINYINT(1) NOT NULL DEFAULT 0,  -- 1 = der Anbieter lehnt den Schlüssel ab (KiPruefung): nicht zur Auswahl
  pruefen_ab DATETIME NULL DEFAULT NULL,  -- nächste Schlüsselprüfung (NULL = bei der nächsten Gelegenheit)
  bestaetigt_am DATETIME NULL DEFAULT NULL,  -- eigene Verantwortung bestätigt (KiAnbieter::EIGENE_VERANTWORTUNG)
  bestaetigt_von INT UNSIGNED NULL DEFAULT NULL,  -- Benutzer, ohne Fremdschlüssel, damit der Nachweis nach dem Löschen der Person bleibt
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (org_id, anbieter),
  CONSTRAINT fk_kbs_agent_z_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_agent_freigaben (
  token CHAR(32) NOT NULL,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  aktion VARCHAR(40) NOT NULL,
  parameter MEDIUMTEXT NOT NULL,
  tool_use_id VARCHAR(80) NOT NULL,
  status ENUM('offen','ausgefuehrt','abgelehnt') NOT NULL DEFAULT 'offen',
  ablauf DATETIME NOT NULL,
  PRIMARY KEY (token),
  KEY idx_kbs_agent_f (org_id, benutzer_id),
  CONSTRAINT fk_kbs_agent_f_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preisliste der Apps (Plattform-Verwaltung): monatlich netto in Cent, gilt für alle Organisationen
-- Einstellungen der Plattform (ohne Organisation), z. B. abrechnung_ab = Start der Abrechnung
CREATE TABLE IF NOT EXISTS kbs_plattform_einstellungen (
  schluessel VARCHAR(40) NOT NULL,
  wert VARCHAR(100) NOT NULL,
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (schluessel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_app_preise (
  app VARCHAR(20) NOT NULL,
  preis_cent INT UNSIGNED NOT NULL DEFAULT 0,
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (app)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Marketing (E-Mail-Reachouts per KI-Agent, lib/Marketing.php) ----------
CREATE TABLE IF NOT EXISTS kbs_mkt_kampagnen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  `briefing` TEXT NOT NULL,                 -- Auftrag an den KI-Agenten (Ziel, Angebot, Tonfall)
  `betreff_vorlage` TEXT NOT NULL,          -- Vorlage mit Platzhaltern (lokaler Modus ohne KI)
  `text_vorlage` TEXT NOT NULL,
  `followup_betreff` TEXT NOT NULL,
  `followup_text` TEXT NOT NULL,
  followup_tage SMALLINT UNSIGNED NULL DEFAULT NULL,  -- NULL = kein Follow-up
  tracking TINYINT(1) NOT NULL DEFAULT 0,   -- Öffnungen zählen (nur mit Einwilligung der Empfänger)
  status ENUM('entwurf','versand','versendet') NOT NULL DEFAULT 'entwurf',
  anlass VARCHAR(40) NOT NULL DEFAULT '',   -- Schlüssel aus MarketingAnlaesse, leer = gewöhnliche Kampagne
  erstellt_von INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am DATETIME NOT NULL,
  gesendet_am DATETIME NULL DEFAULT NULL,
  abgleich_am DATETIME NULL DEFAULT NULL,   -- „Wer hat sich schon gemeldet?“ vor der Anrufliste beantwortet
  PRIMARY KEY (id),
  KEY idx_kbs_mkt_k_org (org_id, status),
  CONSTRAINT fk_kbs_mkt_k_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_mkt_empfaenger (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  kampagne_id INT UNSIGNED NOT NULL,
  kontakt_id INT UNSIGNED NULL DEFAULT NULL,
  `email` TEXT NOT NULL,
  `name` TEXT NOT NULL,
  `betreff` TEXT NOT NULL,
  `text` TEXT NOT NULL,
  status ENUM('neu','entwurf','ausgelassen','gesendet','fehler','gesperrt') NOT NULL DEFAULT 'neu',
  token CHAR(32) NOT NULL,                  -- für Abmeldelink und Zählpixel
  `fehler` TEXT NULL,
  gesendet_am DATETIME NULL DEFAULT NULL,
  geoeffnet_am DATETIME NULL DEFAULT NULL,
  geantwortet_am DATETIME NULL DEFAULT NULL,
  followup_am DATETIME NULL DEFAULT NULL,
  chance_id INT UNSIGNED NULL DEFAULT NULL,  -- aus dieser Mail entstandene Verkaufschance
  anruf ENUM('erreicht','nicht_erreicht','chance','keine_anrufe') NULL DEFAULT NULL,
  anruf_am DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_mkt_e_token (token),
  KEY idx_kbs_mkt_e_k (org_id, kampagne_id, status),
  CONSTRAINT fk_kbs_mkt_e_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_mkt_e_k FOREIGN KEY (kampagne_id) REFERENCES kbs_mkt_kampagnen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_mkt_e_chance FOREIGN KEY (chance_id) REFERENCES kbs_crm_chancen (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_mkt_e_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_mkt_sperrliste (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  email_hash CHAR(64) NOT NULL,             -- HMAC der kleingeschriebenen Adresse (Abgleich ohne Entschlüsseln)
  `email` TEXT NOT NULL,
  grund ENUM('abgemeldet','manuell') NOT NULL DEFAULT 'abgemeldet',
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_mkt_s (org_id, email_hash),
  CONSTRAINT fk_kbs_mkt_s_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Werbestatus je Adresse und Kanal (lib/Werbestatus.php): Es wird nur angehängt, der letzte Eintrag gilt. kontakt_id
-- bewusst ohne Fremdschlüssel: Ein Widerspruch gilt der Adresse und überlebt den Kontakt.
CREATE TABLE IF NOT EXISTS kbs_mkt_werbestatus (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  kanal ENUM('mail','telefon') NOT NULL,
  adresse_hash CHAR(64) NOT NULL,           -- HMAC der Mailadresse bzw. der vereinheitlichten Nummer
  kontakt_id INT UNSIGNED NULL DEFAULT NULL,
  `adresse` TEXT NULL,
  status ENUM('ungeklaert','einwilligung','bestandskunde','mutmasslich','widersprochen') NOT NULL,
  `quelle` TEXT NOT NULL,
  `begruendung` TEXT NOT NULL,
  stand_am DATE NOT NULL,                   -- seit wann der Status gilt, z. B. Tag der Einwilligung
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_mkt_w (org_id, kanal, adresse_hash, id),
  KEY idx_kbs_mkt_w_kontakt (org_id, kontakt_id),
  CONSTRAINT fk_kbs_mkt_w_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Entscheidungen über vorgeschlagene Bestandskunden (lib/Bestandskunden.php): lösen die Pause bis zum nächsten Vorschlag aus
CREATE TABLE IF NOT EXISTS kbs_mkt_vorschlaege (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  kontakt_id INT UNSIGNED NOT NULL,         -- der Kunde: Firma oder Person ohne Firma
  entscheidung ENUM('angenommen','uebersprungen','angeschrieben') NOT NULL,
  entschieden_am DATETIME NOT NULL,
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  kampagne_id INT UNSIGNED NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_mkt_v (org_id, kontakt_id, entschieden_am),
  CONSTRAINT fk_kbs_mkt_v_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_mkt_v_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_mkt_v_kampagne FOREIGN KEY (kampagne_id) REFERENCES kbs_mkt_kampagnen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Mitglieder (Vereinsverwaltung, lib/Mitglieder.php) ----------
CREATE TABLE IF NOT EXISTS kbs_mitglieder (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  nummer VARCHAR(20) NOT NULL,              -- Mitgliedsnummer, eindeutig je Organisation (leer = nächste freie Zahl)
  `anrede` TEXT NOT NULL,
  `vorname` TEXT NOT NULL,
  `nachname` TEXT NOT NULL,
  `geburtsdatum` TEXT NOT NULL,             -- TT.MM.JJJJ (verschlüsselt)
  `email` TEXT NOT NULL,
  `telefon` TEXT NOT NULL,
  `strasse` TEXT NOT NULL,
  `plz` TEXT NOT NULL,
  `ort` TEXT NOT NULL,
  art ENUM('aktiv','passiv','jugend','ehren','foerder') NOT NULL DEFAULT 'aktiv',
  eintritt DATE NULL DEFAULT NULL,
  austritt DATE NULL DEFAULT NULL,          -- gesetzt = ausgetreten (ab diesem Tag)
  `beitrag` TEXT NOT NULL,                  -- Beitrag in Cent je Zahlung (verschlüsselt)
  turnus ENUM('monatlich','vierteljaehrlich','halbjaehrlich','jaehrlich') NOT NULL DEFAULT 'jaehrlich',
  zahlart ENUM('lastschrift','ueberweisung','bar') NOT NULL DEFAULT 'ueberweisung',
  `iban` TEXT NOT NULL,
  `mandat` TEXT NOT NULL,                   -- SEPA-Mandatsreferenz
  `notiz` TEXT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_mitglieder_nummer (org_id, nummer),
  CONSTRAINT fk_kbs_mitglieder_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Standardbeiträge je Mitgliedsart (Einstellungen → Mitgliedsbeiträge, lib/Mitglieder.php) ----------
CREATE TABLE IF NOT EXISTS kbs_mitglieder_beitraege (
  org_id INT UNSIGNED NOT NULL,
  art ENUM('aktiv','passiv','jugend','ehren','foerder') NOT NULL,
  beitrag INT UNSIGNED NOT NULL DEFAULT 0,   -- Standardbeitrag in Cent je Zahlung
  turnus ENUM('monatlich','vierteljaehrlich','halbjaehrlich','jaehrlich') NOT NULL DEFAULT 'jaehrlich',
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (org_id, art),
  CONSTRAINT fk_kbs_mitglieder_beitraege_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Fahrtenbuch (lib/Fahrtenbuch.php) ----------
-- Einstellungen je Organisation: Kilometersatz und Verpflegungspauschalen in Cent, Standard für Reisekosten, EÜR-Konto
CREATE TABLE IF NOT EXISTS kbs_fahrt_einstellungen (
  org_id INT UNSIGNED NOT NULL,
  km_satz INT UNSIGNED NOT NULL DEFAULT 38,          -- Cent je gefahrenem Kilometer (Dienstfahrt mit Privatfahrzeug)
  vma_8h INT UNSIGNED NOT NULL DEFAULT 1400,         -- Verpflegungspauschale: mehr als 8 Stunden bzw. An- und Abreisetag
  vma_24h INT UNSIGNED NOT NULL DEFAULT 2800,        -- Verpflegungspauschale: volle 24 Stunden
  reisekosten ENUM('pauschal','einzeln') NOT NULL DEFAULT 'pauschal',
  euer_konto_id INT UNSIGNED NULL DEFAULT NULL,      -- Konto der EÜR für die Erstattung (leer = erstes Bankkonto)
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (org_id),
  CONSTRAINT fk_kbs_fahrt_e_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_fahrzeuge (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `kennzeichen` TEXT NOT NULL,
  `bezeichnung` TEXT NOT NULL,
  halter ENUM('privat','betrieb') NOT NULL DEFAULT 'privat',  -- privat = Kilometergeld je Dienstfahrt, betrieb = Kosten über Belege
  km_anfang INT UNSIGNED NOT NULL DEFAULT 0,
  aktiv TINYINT(1) NOT NULL DEFAULT 1,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_fahrzeuge_org (org_id),
  CONSTRAINT fk_kbs_fahrzeuge_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_fahrer (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  art ENUM('unternehmer','arbeitnehmer') NOT NULL DEFAULT 'arbeitnehmer',  -- bestimmt die Konten der Buchung
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  aktiv TINYINT(1) NOT NULL DEFAULT 1,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_fahrer_org (org_id),
  CONSTRAINT fk_kbs_fahrer_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_fahrten (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  datum DATE NOT NULL,
  fahrzeug_id INT UNSIGNED NOT NULL,
  fahrer_id INT UNSIGNED NOT NULL,
  art ENUM('dienst','privat') NOT NULL DEFAULT 'dienst',
  km_start INT UNSIGNED NOT NULL,
  km_ende INT UNSIGNED NOT NULL,
  `start_ort` TEXT NOT NULL,
  `ziel` TEXT NOT NULL,
  `zweck` TEXT NOT NULL,
  `partner` TEXT NOT NULL,                 -- besuchter Geschäftspartner
  abfahrt DATETIME NULL DEFAULT NULL,       -- Abwesenheit für die Verpflegungspauschale (nur Dienstfahrten)
  rueckkehr DATETIME NULL DEFAULT NULL,
  ohne_uebernachtung TINYINT(1) NOT NULL DEFAULT 0,  -- über Mitternacht ohne Übernachtung = eintägig
  fruehstueck TINYINT UNSIGNED NOT NULL DEFAULT 0,   -- gestellte Mahlzeiten (Anzahl) kürzen die Pauschale
  mittag TINYINT UNSIGNED NOT NULL DEFAULT 0,
  abend TINYINT UNSIGNED NOT NULL DEFAULT 0,
  reisekosten ENUM('pauschal','einzeln','keine') NOT NULL DEFAULT 'pauschal',
  km_satz INT UNSIGNED NOT NULL DEFAULT 0,  -- Satz in Cent zum Zeitpunkt der Erfassung
  fahrtkosten INT UNSIGNED NOT NULL DEFAULT 0,
  verpflegung INT UNSIGNED NOT NULL DEFAULT 0,
  buchung_art ENUM('euer','doppik') NULL DEFAULT NULL,
  buchungen VARCHAR(100) NOT NULL DEFAULT '',  -- IDs der FIBU-Buchungen (Komma-Liste), werden bei Änderung storniert
  erstellt_von INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_fahrten_org (org_id, datum),
  KEY idx_kbs_fahrten_fahrzeug (fahrzeug_id, km_ende),
  CONSTRAINT fk_kbs_fahrten_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_fahrten_fahrzeug FOREIGN KEY (fahrzeug_id) REFERENCES kbs_fahrzeuge (id),
  CONSTRAINT fk_kbs_fahrten_fahrer FOREIGN KEY (fahrer_id) REFERENCES kbs_fahrer (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Personal (lib/Personal.php, lib/PersonalDokument.php) ----------
-- Einstellungen je Organisation: Bundesland (gesetzliche Feiertage), Standard-Urlaubstage, EÜR-Konto der Lohnzahlung, Fristvorlauf
CREATE TABLE IF NOT EXISTS kbs_personal_einstellungen (
  org_id INT UNSIGNED NOT NULL,
  bundesland CHAR(2) NOT NULL DEFAULT 'BY',
  urlaubstage TINYINT UNSIGNED NOT NULL DEFAULT 30,
  euer_konto_id INT UNSIGNED NULL DEFAULT NULL,      -- Konto der EÜR für die Lohnzahlung (leer = erstes Bankkonto)
  frist_tage SMALLINT UNSIGNED NOT NULL DEFAULT 30,  -- Vorlauf für Erinnerungen an Fristen
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (org_id),
  CONSTRAINT fk_kbs_personal_e_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_mitarbeiter (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  personalnummer VARCHAR(20) NOT NULL DEFAULT '',
  `vorname` TEXT NOT NULL,
  `nachname` TEXT NOT NULL,
  geburtsdatum DATE NULL DEFAULT NULL,        -- im Klartext für die Geburtstagserinnerung
  `email` TEXT NOT NULL,
  `telefon` TEXT NOT NULL,
  `strasse` TEXT NOT NULL,
  `plz` TEXT NOT NULL,
  `ort` TEXT NOT NULL,
  `iban` TEXT NOT NULL,
  `position` TEXT NOT NULL,
  `abteilung` TEXT NOT NULL,
  vertragsart ENUM('unbefristet','befristet','minijob','werkstudent','azubi','praktikum') NOT NULL DEFAULT 'unbefristet',
  wochenstunden DECIMAL(4,1) NOT NULL DEFAULT 40.0,
  arbeitstage VARCHAR(13) NOT NULL DEFAULT '1,2,3,4,5',  -- Arbeitstage der Woche (ISO: 1 = Montag … 7 = Sonntag)
  urlaubstage TINYINT UNSIGNED NOT NULL DEFAULT 30,       -- Jahresurlaub bei vollem Jahr
  eintritt DATE NOT NULL,
  probezeit_bis DATE NULL DEFAULT NULL,
  vertrag_bis DATE NULL DEFAULT NULL,
  austritt DATE NULL DEFAULT NULL,
  `gehalt` TEXT NOT NULL,                     -- Bruttogehalt monatlich in Cent (verschlüsselt), Vorschlag für den Lohnlauf
  benutzer_id INT UNSIGNED NULL DEFAULT NULL, -- verknüpfter Benutzer der Suite (Selbstbedienung)
  `notiz` TEXT NOT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_mitarbeiter_org (org_id),
  CONSTRAINT fk_kbs_mitarbeiter_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_abwesenheiten (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  mitarbeiter_id INT UNSIGNED NOT NULL,
  art ENUM('urlaub','krank','kind_krank','sonderurlaub','fortbildung','unbezahlt','ueberstunden') NOT NULL DEFAULT 'urlaub',
  von DATE NOT NULL,
  bis DATE NOT NULL,
  halb_beginn TINYINT(1) NOT NULL DEFAULT 0,  -- erster Tag nur halb
  halb_ende TINYINT(1) NOT NULL DEFAULT 0,    -- letzter Tag nur halb
  tage DECIMAL(5,1) NOT NULL DEFAULT 0,       -- Arbeitstage (ohne freie Wochentage und Feiertage)
  status ENUM('beantragt','genehmigt','abgelehnt','storniert') NOT NULL DEFAULT 'beantragt',
  `bemerkung` TEXT NOT NULL,
  `antwort` TEXT NOT NULL,
  beantragt_von INT UNSIGNED NULL DEFAULT NULL,
  entschieden_von INT UNSIGNED NULL DEFAULT NULL,
  entschieden_am DATETIME NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_abwesenheiten_org (org_id, von),
  KEY idx_kbs_abwesenheiten_ma (mitarbeiter_id, von),
  CONSTRAINT fk_kbs_abwesenheiten_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_abwesenheiten_ma FOREIGN KEY (mitarbeiter_id) REFERENCES kbs_mitarbeiter (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Monatliche Lohnwerte aus der (externen) Lohnabrechnung, Beträge in Cent verschlüsselt; Buchung in die FIBU
CREATE TABLE IF NOT EXISTS kbs_lohnlaeufe (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  mitarbeiter_id INT UNSIGNED NOT NULL,
  monat CHAR(7) NOT NULL,                     -- JJJJ-MM
  `brutto` TEXT NOT NULL,
  `lohnsteuer` TEXT NOT NULL,                 -- Lohnsteuer inkl. Solidaritätszuschlag und Kirchensteuer
  `sv_an` TEXT NOT NULL,                      -- Sozialversicherung Arbeitnehmeranteil
  `sv_ag` TEXT NOT NULL,                      -- Sozialversicherung Arbeitgeberanteil
  `netto` TEXT NOT NULL,
  buchung_art ENUM('euer','doppik') NULL DEFAULT NULL,
  buchungen VARCHAR(100) NOT NULL DEFAULT '',
  erstellt_von INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_lohnlaeufe (org_id, mitarbeiter_id, monat),
  KEY idx_kbs_lohnlaeufe_ma (mitarbeiter_id),
  CONSTRAINT fk_kbs_lohnlaeufe_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_lohnlaeufe_ma FOREIGN KEY (mitarbeiter_id) REFERENCES kbs_mitarbeiter (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Personaldokumente: Datei verschlüsselt unter daten/personal/<datei>
CREATE TABLE IF NOT EXISTS kbs_personal_dokumente (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  mitarbeiter_id INT UNSIGNED NOT NULL,
  `titel` TEXT NOT NULL,
  kategorie ENUM('vertrag','zeugnis','bescheinigung','sonstiges') NOT NULL DEFAULT 'sonstiges',
  datei CHAR(36) NOT NULL,
  mime VARCHAR(40) NOT NULL,
  groesse INT UNSIGNED NOT NULL DEFAULT 0,
  gueltig_bis DATE NULL DEFAULT NULL,         -- Frist (z. B. Aufenthaltstitel, Gesundheitszeugnis)
  sichtbar TINYINT(1) NOT NULL DEFAULT 0,     -- für den Mitarbeiter selbst sichtbar
  hochgeladen_von INT UNSIGNED NULL DEFAULT NULL,
  hochgeladen_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_personal_dok_org (org_id),
  CONSTRAINT fk_kbs_personal_dok_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_personal_dok_ma FOREIGN KEY (mitarbeiter_id) REFERENCES kbs_mitarbeiter (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bereits verschickte Fristerinnerungen (jede Frist nur einmal)
CREATE TABLE IF NOT EXISTS kbs_personal_erinnert (
  org_id INT UNSIGNED NOT NULL,
  schluessel VARCHAR(80) NOT NULL,
  erinnert_am DATETIME NOT NULL,
  PRIMARY KEY (org_id, schluessel),
  CONSTRAINT fk_kbs_personal_erinnert_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- App „Archiv“: revisionssichere Ablage aller Dateien der Organisation (Belege, Rechnungen, Personaldokumente, Importe).
-- Datei verschlüsselt unter daten/archiv/<datei>, Dateiname/Schlagwörter/Beschreibung verschlüsselt (Tresor).
-- Archivnummer AR-000001-<Jahr> über kbs_zaehler (Bereich „archiv“). Einträge werden nie gelöscht, nur „vernichtet“.
CREATE TABLE IF NOT EXISTS kbs_archiv (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  archivnummer VARCHAR(20) NOT NULL,
  `dateiname` TEXT NOT NULL,
  datei VARCHAR(80) NOT NULL,                 -- <org>/JJJJ/MM/<32 hex>.bin unter daten/archiv
  mime VARCHAR(100) NOT NULL,
  groesse INT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,                   -- Prüfsumme des Originalinhalts
  quelle VARCHAR(20) NOT NULL,
  bezug_typ VARCHAR(20) NULL DEFAULT NULL,
  bezug_id INT UNSIGNED NULL DEFAULT NULL,
  dokumentart VARCHAR(30) NOT NULL,
  belegdatum DATE NULL DEFAULT NULL,
  `schlagwoerter` TEXT NULL,
  `beschreibung` TEXT NULL,
  vorgaenger_id INT UNSIGNED NULL DEFAULT NULL,
  aufbewahren_bis DATE NOT NULL,
  status ENUM('aktiv','vernichtet') NOT NULL DEFAULT 'aktiv',
  quelle_entfernt_am DATETIME NULL DEFAULT NULL,
  angelegt_am DATETIME NOT NULL,
  angelegt_von INT UNSIGNED NULL DEFAULT NULL, -- bewusst ohne Fremdschlüssel: Angaben im Archiv ändern sich nicht
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_archiv_nummer (org_id, archivnummer),
  KEY idx_kbs_archiv_bezug (org_id, bezug_typ, bezug_id),
  KEY idx_kbs_archiv_angelegt (org_id, angelegt_am),
  KEY idx_kbs_archiv_vorgaenger (vorgaenger_id),
  CONSTRAINT fk_kbs_archiv_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Protokoll des Archivs: nur anhängen; je Organisation per SHA-256 verkettet (über den Klartext der Angaben)
CREATE TABLE IF NOT EXISTS kbs_archiv_protokoll (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  zeitpunkt CHAR(26) NOT NULL,                -- JJJJ-MM-TT hh:mm:ss.uuuuuu, genau so gehasht
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  aktion VARCHAR(30) NOT NULL,
  archiv_id INT UNSIGNED NULL DEFAULT NULL,
  `details` MEDIUMTEXT NOT NULL,
  hash_vorher CHAR(64) NOT NULL,
  hash CHAR(64) NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_archiv_prot_archiv (org_id, archiv_id),
  KEY idx_kbs_archiv_prot_aktion (org_id, aktion),
  CONSTRAINT fk_kbs_archiv_prot_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kettenkopf je Organisation: Hash der letzten Protokollzeile, gesperrt bei jeder neuen Zeile
CREATE TABLE IF NOT EXISTS kbs_archiv_kette (
  org_id INT UNSIGNED NOT NULL,
  letzter_hash CHAR(64) NOT NULL,
  PRIMARY KEY (org_id),
  CONSTRAINT fk_kbs_archiv_kette_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Dauerbuchungen (FIBU) ----------
-- Vorlage mit Intervall; fällige Termine werden automatisch in die EÜR bzw. die doppelte Buchführung gebucht (lib/Dauerbuchungen.php).
-- Bezeichnung, Buchungstext und Betrag verschlüsselt (Tresor). Je Vorlage und Termin höchstens ein Lauf (UNIQUE) – keine Doppelbuchung.
CREATE TABLE IF NOT EXISTS kbs_dauerbuchungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `bezeichnung` TEXT NOT NULL,
  `buchungstext` TEXT NOT NULL,
  `brutto` TEXT NOT NULL,
  modus ENUM('euer','doppik') NOT NULL,
  intervall ENUM('monatlich','quartal','jaehrlich') NOT NULL,
  start_am DATE NOT NULL,
  ende_am DATE NULL DEFAULT NULL,
  anker_tag TINYINT UNSIGNED NOT NULL,         -- Tag des Starts: der 31. wird in kurzen Monaten zum letzten Tag
  naechster_termin DATE NOT NULL,
  status ENUM('aktiv','beendet') NOT NULL DEFAULT 'aktiv',
  typ ENUM('einnahme','ausgabe') NULL DEFAULT NULL,      -- EÜR
  konto_id INT UNSIGNED NULL DEFAULT NULL,
  kategorie_id INT UNSIGNED NULL DEFAULT NULL,
  ust_satz TINYINT UNSIGNED NULL DEFAULT NULL,
  soll_konto VARCHAR(20) NULL DEFAULT NULL,              -- Doppik: Kontonummern
  haben_konto VARCHAR(20) NULL DEFAULT NULL,
  ust_schluessel VARCHAR(10) NULL DEFAULT NULL,
  `letzter_fehler` TEXT NULL,
  letzte_buchung_am DATE NULL DEFAULT NULL,
  angelegt_von INT UNSIGNED NULL DEFAULT NULL,
  angelegt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_dauer_faellig (org_id, status, naechster_termin),
  CONSTRAINT fk_kbs_dauer_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_dauerbuchungen_laeufe (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  dauer_id INT UNSIGNED NOT NULL,
  termin DATE NOT NULL,
  buchung_art ENUM('euer','dp') NOT NULL,
  buchung_id INT UNSIGNED NOT NULL DEFAULT 0,
  gebucht_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_dauer_lauf (dauer_id, termin),
  KEY idx_kbs_dauer_lauf_buchung (org_id, buchung_art, buchung_id),
  CONSTRAINT fk_kbs_dauer_lauf_dauer FOREIGN KEY (dauer_id) REFERENCES kbs_dauerbuchungen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_dauer_lauf_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Workflows ----------
-- Ein Lauf je Auslöser und Bezug (z. B. Verkaufschance gewonnen → Rechnung); erst geprüft, dann ausgeführt
CREATE TABLE IF NOT EXISTS kbs_workflow_laeufe (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  workflow VARCHAR(40) NOT NULL,
  bezug_typ VARCHAR(20) NOT NULL,
  bezug_id INT UNSIGNED NOT NULL,
  anlass VARCHAR(20) NOT NULL DEFAULT '',  -- auslösender Termin, leer wenn es je Bezug nur einen Lauf gibt
  status ENUM('zu_pruefen','erledigt','fehler','verworfen') NOT NULL DEFAULT 'zu_pruefen',
  ausgeloest_von INT UNSIGNED NULL DEFAULT NULL,
  ausgeloest_am DATETIME NOT NULL,
  ausgefuehrt_von INT UNSIGNED NULL DEFAULT NULL,
  ausgefuehrt_am DATETIME NULL DEFAULT NULL,
  `definition_name` TEXT NULL,  -- eigene Workflows: Schnappschuss der Definition (verschlüsselt)
  `definition_json` TEXT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_workflow_bezug (org_id, workflow, bezug_typ, bezug_id, anlass),
  KEY idx_kbs_workflow_status (org_id, status),
  CONSTRAINT fk_kbs_workflow_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_workflow_ausgeloest FOREIGN KEY (ausgeloest_von) REFERENCES kbs_benutzer (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_workflow_ausgefuehrt FOREIGN KEY (ausgefuehrt_von) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ergebnis je Schritt eines Laufs (Meldung und Eingaben aus der Laufansicht verschlüsselt, Verweis z. B. auf Rechnung, Buchung oder Archiv-Eintrag)
CREATE TABLE IF NOT EXISTS kbs_workflow_schritte (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  lauf_id INT UNSIGNED NOT NULL,
  schritt VARCHAR(20) NOT NULL,
  status ENUM('geplant','erledigt','uebersprungen','fehler') NOT NULL DEFAULT 'geplant',
  `meldung` TEXT NULL,
  `eingabe` MEDIUMTEXT NULL,
  verweis_typ VARCHAR(20) NULL DEFAULT NULL,
  verweis_id INT UNSIGNED NULL DEFAULT NULL,
  zeitpunkt DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_workflow_schritt (lauf_id, schritt),
  CONSTRAINT fk_kbs_workflow_s_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_workflow_s_lauf FOREIGN KEY (lauf_id) REFERENCES kbs_workflow_laeufe (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Einkauf: Lieferanten ----------
-- Bewertungen von Lieferanten (Firmen in kbs_kontakte mit Rolle Lieferant): Noten 1 (schlecht) bis 5 (sehr gut)
CREATE TABLE IF NOT EXISTS kbs_lieferanten_bewertungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  kontakt_id INT UNSIGNED NOT NULL,
  datum DATE NOT NULL,
  qualitaet TINYINT UNSIGNED NOT NULL,
  liefertreue TINYINT UNSIGNED NOT NULL,
  preis TINYINT UNSIGNED NOT NULL,
  bemerkung TEXT NOT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_lief_bew (org_id, kontakt_id, datum),
  CONSTRAINT fk_kbs_lief_bew_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_lief_bew_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bewertungen der Debitoren (Noten 1 bis 5), Bemerkung verschlüsselt
CREATE TABLE IF NOT EXISTS kbs_debitoren_bewertungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  kontakt_id INT UNSIGNED NOT NULL,
  datum DATE NOT NULL,
  zahlung TINYINT UNSIGNED NOT NULL,
  umsatz TINYINT UNSIGNED NOT NULL,
  zusammenarbeit TINYINT UNSIGNED NOT NULL,
  `bemerkung` TEXT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_deb_bew (org_id, kontakt_id, datum),
  CONSTRAINT fk_kbs_deb_bew_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_deb_bew_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Einkauf: Anfragen und Angebotsvergleich ----------
-- Bedarf, zu dem Angebote bei mehreren Lieferanten angefragt werden (Titel und Beschreibung verschlüsselt)
CREATE TABLE IF NOT EXISTS kbs_einkauf_anfragen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `titel` TEXT NOT NULL,
  `bedarf` TEXT NULL,
  menge VARCHAR(60) NOT NULL DEFAULT '',
  frist DATE NULL DEFAULT NULL,
  status ENUM('offen','vergeben','abgebrochen') NOT NULL DEFAULT 'offen',
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_einkauf_anfragen_org (org_id, status),
  CONSTRAINT fk_kbs_einkauf_anfragen_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Anfrage an einen Lieferanten: Mailentwurf, Stand und – nach Eingang – das Angebot (Preis in Cent)
CREATE TABLE IF NOT EXISTS kbs_einkauf_angebote (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  anfrage_id INT UNSIGNED NOT NULL,
  kontakt_id INT UNSIGNED NOT NULL,
  `entwurf_betreff` TEXT NULL,
  `entwurf_text` TEXT NULL,
  status ENUM('entwurf','angefragt','angebot','abgesagt') NOT NULL DEFAULT 'entwurf',
  preis_cent BIGINT UNSIGNED NULL DEFAULT NULL,
  lieferzeit_tage SMALLINT UNSIGNED NULL DEFAULT NULL,
  zahlungsziel_tage SMALLINT UNSIGNED NULL DEFAULT NULL,
  `notiz` TEXT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_einkauf_angebot (anfrage_id, kontakt_id),
  CONSTRAINT fk_kbs_einkauf_angebot_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_angebot_anfrage FOREIGN KEY (anfrage_id) REFERENCES kbs_einkauf_anfragen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_angebot_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Einkauf: Verträge ----------
-- Lieferverträge mit Laufzeit, Kündigungsfrist und optionaler automatischer Verlängerung (Titel, Vertragstext und KI-Analyse verschlüsselt)
CREATE TABLE IF NOT EXISTS kbs_einkauf_vertraege (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  kontakt_id INT UNSIGNED NOT NULL,
  `titel` TEXT NOT NULL,
  beginn DATE NOT NULL,
  ende DATE NULL DEFAULT NULL,
  kuendigungsfrist_tage SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  verlaengerung_monate SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  volumen_cent BIGINT UNSIGNED NULL DEFAULT NULL,
  `text` TEXT NULL,
  `analyse` TEXT NULL,
  -- Archiv: offene Anfrage (angefragt_*) und Stand des Vertrags beim letzten Archivieren
  archiv_angefragt_von INT UNSIGNED NULL DEFAULT NULL,
  archiv_angefragt_am DATETIME NULL DEFAULT NULL,
  archiviert_am DATETIME NULL DEFAULT NULL,
  archiviert_von INT UNSIGNED NULL DEFAULT NULL,
  archiv_id INT UNSIGNED NULL DEFAULT NULL,
  archiv_stand CHAR(64) NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_einkauf_vertraege (org_id, ende),
  CONSTRAINT fk_kbs_einkauf_vertrag_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_vertrag_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Einkauf: Eingangsrechnungen ----------
-- Rechnungen von Lieferanten: Prüfung (Dublette, Abweichung vom Angebot), Skonto, Freigabe, Zahlung und Buchung in die EÜR
CREATE TABLE IF NOT EXISTS kbs_einkauf_eingangsrechnungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  kontakt_id INT UNSIGNED NOT NULL,
  angebot_id INT UNSIGNED NULL DEFAULT NULL,
  er_nummer VARCHAR(20) NULL DEFAULT NULL,      -- eigene Nummer ER-00001-Jahr (automatisch)
  `rechnungsnummer` TEXT NOT NULL,              -- Nummer des Lieferanten (darf leer sein)
  datum DATE NOT NULL,
  faellig DATE NULL DEFAULT NULL,
  netto_cent BIGINT UNSIGNED NOT NULL,
  ust_satz TINYINT UNSIGNED NOT NULL DEFAULT 19,
  brutto_cent BIGINT UNSIGNED NOT NULL,
  steuer TEXT NULL,
  skonto_prozent DECIMAL(4,1) NOT NULL DEFAULT 0,
  skonto_tage SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('erfasst','geprueft','freigegeben','bezahlt') NOT NULL DEFAULT 'erfasst',
  bezahlt_am DATE NULL DEFAULT NULL,
  bezahlt_cent BIGINT UNSIGNED NULL DEFAULT NULL,
  euer_buchung_id INT UNSIGNED NULL DEFAULT NULL,
  dp_buchung_id INT UNSIGNED NULL DEFAULT NULL,
  `rohtext` TEXT NULL,
  `notiz` TEXT NULL,
  `iban` TEXT NULL,                             -- Konto des Zahlungsempfängers laut Rechnung
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_einkauf_er_nummer (org_id, er_nummer),
  KEY idx_kbs_einkauf_er (org_id, status, faellig),
  CONSTRAINT fk_kbs_einkauf_er_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_er_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_er_angebot FOREIGN KEY (angebot_id) REFERENCES kbs_einkauf_angebote (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_einkauf_er_buchung FOREIGN KEY (euer_buchung_id) REFERENCES kbs_euer_buchungen (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dateien zu Eingangsrechnungen (PDF, Foto, Scan): verschlüsselt unter daten/eingangsrechnung-dateien/ (EingangsrechnungDateien).
-- Ohne rechnung_id wartet die Datei auf den Workflow „Rechnung hochladen“ bzw. das Erfassungsformular (verwaist nach einem Tag gelöscht).
CREATE TABLE IF NOT EXISTS kbs_einkauf_er_dateien (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  rechnung_id INT UNSIGNED NULL DEFAULT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  mime VARCHAR(60) NOT NULL,
  groesse INT UNSIGNED NOT NULL,
  datei CHAR(36) NOT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_er_datei (org_id, rechnung_id),
  CONSTRAINT fk_kbs_er_datei_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_er_datei_rechnung FOREIGN KEY (rechnung_id) REFERENCES kbs_einkauf_eingangsrechnungen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Überweisungen an Lieferanten: Betrag, IBAN, Empfänger und Zweck sind beim Vorbereiten festgeschrieben. Bewusst ohne
-- Fremdschlüssel auf Rechnung und Benutzer: nach einem Zurückspielen bleiben Zeilen ohne Rechnung sichtbar (Schutz vor Doppelzahlung).
CREATE TABLE IF NOT EXISTS kbs_einkauf_ueberweisungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  rechnung_id INT UNSIGNED NOT NULL,
  datei_id INT UNSIGNED NULL DEFAULT NULL,
  betrag_cent BIGINT UNSIGNED NOT NULL,
  `iban` TEXT NOT NULL,
  `empfaenger` TEXT NOT NULL,
  `zweck` TEXT NOT NULL,
  iban_quelle ENUM('rechnung','lieferant') NOT NULL,
  weg ENUM('qr','datei') NULL DEFAULT NULL,
  status ENUM('offen','ausgefuehrt','verworfen') NOT NULL DEFAULT 'offen',
  angelegt_von INT UNSIGNED NOT NULL,
  angelegt_am DATETIME NOT NULL,
  ausgefuehrt_am DATE NULL DEFAULT NULL,
  bestaetigt_von INT UNSIGNED NULL DEFAULT NULL,
  gebucht_am DATETIME NULL DEFAULT NULL,
  konten VARCHAR(100) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_ueberweisung (org_id, rechnung_id),
  CONSTRAINT fk_kbs_ueberweisung_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_einkauf_ueberweisungsdateien (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  msg_id VARCHAR(35) NOT NULL,
  `inhalt` MEDIUMTEXT NOT NULL,
  erstellt_am DATETIME NOT NULL,
  erstellt_von INT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_ueberweisungsdatei (org_id),
  CONSTRAINT fk_kbs_ueberweisungsdatei_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Einkauf: Bestellwesen ----------
-- Bestellung an einen Lieferanten (Vier-Augen-Freigabe über der Wertgrenze), Positionen und Wareneingänge
CREATE TABLE IF NOT EXISTS kbs_einkauf_bestellungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  kontakt_id INT UNSIGNED NOT NULL,
  angebot_id INT UNSIGNED NULL DEFAULT NULL,
  nummer VARCHAR(20) NOT NULL,
  datum DATE NOT NULL,
  liefertermin DATE NULL DEFAULT NULL,
  status ENUM('entwurf','zur_freigabe','freigegeben','bestellt','teilgeliefert','geliefert','storniert') NOT NULL DEFAULT 'entwurf',
  erstellt_von INT UNSIGNED NULL DEFAULT NULL,
  freigegeben_von INT UNSIGNED NULL DEFAULT NULL,
  `bemerkung` TEXT NULL,
  `mail_betreff` TEXT NULL,
  `mail_text` TEXT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_einkauf_bestellung (org_id, nummer),
  KEY idx_kbs_einkauf_bestellung_status (org_id, status),
  CONSTRAINT fk_kbs_einkauf_best_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_best_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_best_angebot FOREIGN KEY (angebot_id) REFERENCES kbs_einkauf_angebote (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_einkauf_best_von FOREIGN KEY (erstellt_von) REFERENCES kbs_benutzer (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_einkauf_best_frei FOREIGN KEY (freigegeben_von) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_einkauf_bestellpositionen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  bestellung_id INT UNSIGNED NOT NULL,
  pos TINYINT UNSIGNED NOT NULL,
  `bezeichnung` TEXT NOT NULL,
  menge DECIMAL(12,3) NOT NULL,
  einheit VARCHAR(12) NOT NULL DEFAULT 'Stk',
  preis_cent BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_einkauf_pos (bestellung_id, pos),
  CONSTRAINT fk_kbs_einkauf_pos_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_pos_best FOREIGN KEY (bestellung_id) REFERENCES kbs_einkauf_bestellungen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_einkauf_wareneingaenge (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  bestellung_id INT UNSIGNED NOT NULL,
  position_id INT UNSIGNED NOT NULL,
  datum DATE NOT NULL,
  menge DECIMAL(12,3) NOT NULL,
  `notiz` TEXT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_einkauf_we (bestellung_id, position_id),
  CONSTRAINT fk_kbs_einkauf_we_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_we_best FOREIGN KEY (bestellung_id) REFERENCES kbs_einkauf_bestellungen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_we_pos FOREIGN KEY (position_id) REFERENCES kbs_einkauf_bestellpositionen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Einkauf: Ausschreibungen ----------
-- Ausschreibung mit frei gewichteten Zuschlagskriterien (Summe 100), Unterlagen und Vergabebegründung verschlüsselt
CREATE TABLE IF NOT EXISTS kbs_einkauf_ausschreibungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `titel` TEXT NOT NULL,
  `beschreibung` TEXT NULL,
  `unterlagen` TEXT NULL,
  frist DATE NULL DEFAULT NULL,
  status ENUM('entwurf','veroeffentlicht','ausgewertet','vergeben','abgebrochen') NOT NULL DEFAULT 'entwurf',
  gew_preis TINYINT UNSIGNED NOT NULL DEFAULT 50,
  gew_qualitaet TINYINT UNSIGNED NOT NULL DEFAULT 25,
  gew_lieferung TINYINT UNSIGNED NOT NULL DEFAULT 15,
  gew_nachhaltigkeit TINYINT UNSIGNED NOT NULL DEFAULT 10,
  zuschlag_bieter_id INT UNSIGNED NULL DEFAULT NULL,
  `begruendung` TEXT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_einkauf_ausschr (org_id, status),
  CONSTRAINT fk_kbs_einkauf_ausschr_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eingeladener Bieter mit Angebot; Qualität und Nachhaltigkeit bewertet der Einkäufer (Noten 1 bis 5)
CREATE TABLE IF NOT EXISTS kbs_einkauf_bieter (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  ausschreibung_id INT UNSIGNED NOT NULL,
  kontakt_id INT UNSIGNED NOT NULL,
  status ENUM('eingeladen','angebot','abgesagt') NOT NULL DEFAULT 'eingeladen',
  preis_cent BIGINT UNSIGNED NULL DEFAULT NULL,
  lieferzeit_tage SMALLINT UNSIGNED NULL DEFAULT NULL,
  note_qualitaet TINYINT UNSIGNED NULL DEFAULT NULL,
  note_nachhaltigkeit TINYINT UNSIGNED NULL DEFAULT NULL,
  `notiz` TEXT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_einkauf_bieter (ausschreibung_id, kontakt_id),
  CONSTRAINT fk_kbs_einkauf_bieter_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_bieter_aus FOREIGN KEY (ausschreibung_id) REFERENCES kbs_einkauf_ausschreibungen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_einkauf_bieter_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Eigene Workflows ----------
-- Vom Administrator angelegte Workflow-Definition: Auslöser, Parameter und Schritte aus festem Katalog (Name und Schritte verschlüsselt)
CREATE TABLE IF NOT EXISTS kbs_workflow_definitionen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  bereich VARCHAR(30) NOT NULL,
  ausloeser VARCHAR(40) NOT NULL,
  `parameter` TEXT NULL,
  `schritte` TEXT NOT NULL,
  aktiv TINYINT(1) NOT NULL DEFAULT 0,
  erstellt_von INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_wfdef_aktiv (org_id, ausloeser, aktiv),
  CONSTRAINT fk_kbs_wfdef_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_wfdef_von FOREIGN KEY (erstellt_von) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Im KI-Assistenten hochgeladene Mailanhänge: Dateien verschlüsselt unter daten/agent-uploads/, höchstens einen Tag (AgentUpload)
CREATE TABLE IF NOT EXISTS kbs_agent_uploads (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  name TEXT NOT NULL,
  groesse INT UNSIGNED NOT NULL,
  datei CHAR(36) NOT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_agent_up (org_id, benutzer_id),
  CONSTRAINT fk_kbs_agent_up_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_agent_up_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Persönliche Zugänge des KI-Assistenten: höchstens ein Besitzer je Organisation, daten = JSON mit Krypto verschlüsselt (AgentBausteine)
CREATE TABLE IF NOT EXISTS kbs_agent_persoenlich (
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  daten TEXT NOT NULL,
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (org_id),
  CONSTRAINT fk_kbs_agent_p_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_agent_p_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bilder des KI-Assistenten (Stability über Bedrock): Dateien verschlüsselt unter daten/agent-medien/, höchstens einen Tag (AgentMedien)
CREATE TABLE IF NOT EXISTS kbs_agent_medien (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  art VARCHAR(10) NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'fertig',
  datei CHAR(36) NULL DEFAULT NULL,
  daten TEXT NOT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_agent_medien (org_id, benutzer_id),
  CONSTRAINT fk_kbs_agent_medien_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_agent_medien_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Controlling: Budget je Jahr (Freigabe sperrt), Monatswerte je EÜR-Kategorie („k:<id>“) bzw. Sachkonto („d:<nummer>“)
CREATE TABLE IF NOT EXISTS kbs_ctl_budgets (
  org_id INT UNSIGNED NOT NULL,
  jahr SMALLINT UNSIGNED NOT NULL,
  freigegeben_am DATETIME NULL DEFAULT NULL,
  freigegeben_von INT UNSIGNED NULL DEFAULT NULL,
  PRIMARY KEY (org_id, jahr),
  CONSTRAINT fk_kbs_ctl_b_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_ctl_budget_werte (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  jahr SMALLINT UNSIGNED NOT NULL,
  posten VARCHAR(20) NOT NULL,
  monat TINYINT UNSIGNED NOT NULL,
  `betrag` TEXT NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_ctl_bw (org_id, jahr, posten, monat),
  CONSTRAINT fk_kbs_ctl_bw_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Umsatzziele je Monat; benutzer_id 0 = Ziel der Firma
CREATE TABLE IF NOT EXISTS kbs_ctl_ziele (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  jahr SMALLINT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL DEFAULT 0,
  monat TINYINT UNSIGNED NOT NULL,
  `betrag` TEXT NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_ctl_z (org_id, jahr, benutzer_id, monat),
  CONSTRAINT fk_kbs_ctl_z_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_crm_phasen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  chance_id INT UNSIGNED NOT NULL,
  von VARCHAR(20) NULL DEFAULT NULL,
  nach VARCHAR(20) NOT NULL,
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  zeitpunkt DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_crm_phasen (org_id, chance_id),
  CONSTRAINT fk_kbs_crm_ph_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_crm_ph_chance FOREIGN KEY (chance_id) REFERENCES kbs_crm_chancen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_crm_ph_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Interne Kostensätze je Stunde; benutzer_id 0 = Standardsatz der Organisation
CREATE TABLE IF NOT EXISTS kbs_ctl_kostensaetze (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL DEFAULT 0,
  `satz` TEXT NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_ctl_k (org_id, benutzer_id),
  CONSTRAINT fk_kbs_ctl_k_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_ctl_einstellungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  zuschlag SMALLINT UNSIGNED NOT NULL DEFAULT 21,   -- Lohnnebenkosten in Prozent (Kostensatz-Vorschlag, Liquiditätsvorschau)
  `mindestbestand` TEXT NOT NULL,                   -- Warnschwelle der Liquiditätsvorschau in Cent
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_ctl_e (org_id),
  CONSTRAINT fk_kbs_ctl_e_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_ctl_projektplaene (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  projekt_id INT UNSIGNED NOT NULL,
  `planerloes` TEXT NOT NULL,
  `planstunden` TEXT NOT NULL,
  `plansachkosten` TEXT NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_ctl_pp (projekt_id),
  KEY idx_kbs_ctl_pp (org_id),
  CONSTRAINT fk_kbs_ctl_pp_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_ctl_pp_projekt FOREIGN KEY (projekt_id) REFERENCES kbs_projekte (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kündigungen: führt den Vorgang bis zur Löschung und bleibt danach als Löschprotokoll. Bewusst ohne Fremdschlüssel zur
-- Organisation. Personenbezogene Angaben sind mit dem App-Schlüssel verschlüsselt (Krypto), nicht mit dem Datenschlüssel
-- der Organisation, denn der wird mitgelöscht.
CREATE TABLE IF NOT EXISTS kbs_kuendigungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  organisation_id INT UNSIGNED NOT NULL,
  offen TINYINT NULL DEFAULT 1,  -- 1 solange der Vorgang läuft, danach NULL
  status ENUM('gekuendigt','beendet','geloescht','zurueckgenommen') NOT NULL DEFAULT 'gekuendigt',
  vorher_gesperrt TINYINT(1) NOT NULL DEFAULT 0,  -- war die Organisation beim Vertragsende gesperrt?
  kennung TEXT NOT NULL,
  org_name TEXT NOT NULL,
  admin_name TEXT NOT NULL,
  admin_email TEXT NOT NULL,
  pakete VARCHAR(255) NOT NULL DEFAULT '',
  preis_cent INT UNSIGNED NOT NULL DEFAULT 0,
  zahlungsweise ENUM('monatlich','jaehrlich') NOT NULL DEFAULT 'monatlich',
  wechsel_entfallen ENUM('monatlich','jaehrlich') NULL DEFAULT NULL,  -- mit der Kündigung entfallener vorgemerkter Wechsel der Zahlungsweise
  wechsel_entfallen_ab DATE NULL DEFAULT NULL,  -- dessen Stichtag
  pause_bis DATE NULL DEFAULT NULL,  -- Löschung gestoppt am: Die Zeit nach dem Vertragsende bis hierher wird nicht berechnet
  erfasst_durch ENUM('kunde','betreiber') NOT NULL,
  eingang DATE NOT NULL,
  vertragsende DATE NOT NULL,  -- letzter nutzbarer Tag
  begruendung TEXT NULL,  -- bei vom Betreiber angepasstem Vertragsende
  gekuendigt_am DATETIME NOT NULL,
  zurueckgenommen_am DATETIME NULL DEFAULT NULL,
  export_am DATETIME NULL DEFAULT NULL,
  export_datei VARCHAR(190) NULL DEFAULT NULL,
  export_sha256 CHAR(64) NULL DEFAULT NULL,
  export_fehler TEXT NULL,
  link_hash CHAR(64) NULL DEFAULT NULL,
  link_schluessel TEXT NULL,
  link_bis DATETIME NULL DEFAULT NULL,
  link_gesendet_am DATETIME NULL DEFAULT NULL,
  link_erinnert_am DATETIME NULL DEFAULT NULL,
  link_verlaengert_am DATETIME NULL DEFAULT NULL,  -- Verlängerung angestoßen, noch nicht zugestellt
  downloads TEXT NULL,  -- Zeitpunkte als JSON
  loeschung_erinnert_am DATETIME NULL DEFAULT NULL,
  freigegeben_am DATETIME NULL DEFAULT NULL,
  geloescht_am DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_kuendigungen_offen (organisation_id, offen),
  KEY idx_kbs_kuendigungen_link (link_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Löschprotokoll der sofort gelöschten Testkonten und Konten ohne Pakete (Loeschprotokoll). Ohne Fremdschlüssel; der Name
-- der Organisation ist mit dem App-Schlüssel verschlüsselt, Angaben zum Kunden-Administrator werden nicht gespeichert.
CREATE TABLE IF NOT EXISTS kbs_loeschprotokoll (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  organisation_id INT UNSIGNED NOT NULL,
  kennung VARCHAR(40) NOT NULL,
  org_name TEXT NOT NULL,
  art ENUM('testkonto','altbestand','manuell') NOT NULL,
  test_bis DATETIME NULL DEFAULT NULL,
  geloescht_am DATETIME NOT NULL,
  geloescht_durch VARCHAR(60) NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- App „Wissensdatenbank“: Kategorien, Artikel mit Fassungen (Entwurf → Freigabe), Anhänge im Archiv, Verweise,
-- Suchindex aus gehashten Wörtern (kein Klartext), Einstellungen und Protokoll. Texte verschlüsselt (Tresor).
CREATE TABLE IF NOT EXISTS kbs_wissen_kategorien (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  sichtbarkeit ENUM('alle','admin','app') NOT NULL DEFAULT 'alle',
  sichtbar_app VARCHAR(30) NULL DEFAULT NULL,   -- bei „app“: Schlüssel der App, deren Nutzer die Kategorie sehen (Apps::SCHALTBAR)
  sortierung INT NOT NULL DEFAULT 0,
  angelegt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_wissen_kat_org (org_id),
  CONSTRAINT fk_kbs_wissen_kat_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_wissen_artikel (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  nummer INT UNSIGNED NOT NULL,                 -- fortlaufend je Organisation, angezeigt als W-0001
  kategorie_id INT UNSIGNED NOT NULL,
  status ENUM('entwurf','veroeffentlicht','ueberholt') NOT NULL DEFAULT 'entwurf',
  veroeffentlichte_fassung_id INT UNSIGNED NULL DEFAULT NULL,
  offene_fassung_id INT UNSIGNED NULL DEFAULT NULL,
  autor_id INT UNSIGNED NULL DEFAULT NULL,
  pruefer_id INT UNSIGNED NULL DEFAULT NULL,
  pruef_monate TINYINT UNSIGNED NOT NULL DEFAULT 0,
  naechste_pruefung DATE NULL DEFAULT NULL,
  angelegt_am DATETIME NOT NULL,
  geaendert_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_wissen_artikel_nummer (org_id, nummer),
  KEY idx_kbs_wissen_artikel_kat (org_id, kategorie_id),
  KEY idx_kbs_wissen_artikel_pruefung (org_id, naechste_pruefung),
  CONSTRAINT fk_kbs_wissen_artikel_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_wissen_fassungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  artikel_id INT UNSIGNED NOT NULL,
  nummer INT UNSIGNED NOT NULL,                 -- Fassungsnummer je Artikel
  zustand ENUM('entwurf','vorgelegt','veroeffentlicht','ersetzt','verworfen') NOT NULL DEFAULT 'entwurf',
  `titel` TEXT NOT NULL,
  `text` MEDIUMTEXT NOT NULL,
  `schlagwoerter` TEXT NULL,
  `notiz` TEXT NULL,
  `rueckgabegrund` TEXT NULL,
  stand INT UNSIGNED NOT NULL DEFAULT 1,        -- Zähler für „inzwischen geändert“ (Zeitstempel sind nur sekundengenau)
  autor_id INT UNSIGNED NULL DEFAULT NULL,
  angelegt_am DATETIME NOT NULL,
  geaendert_am DATETIME NOT NULL,
  veroeffentlicht_am DATETIME NULL DEFAULT NULL,
  veroeffentlicht_von INT UNSIGNED NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_wissen_fassung_nummer (artikel_id, nummer),
  KEY idx_kbs_wissen_fassung_org (org_id, zustand),
  CONSTRAINT fk_kbs_wissen_fassung_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_wissen_anhaenge (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  fassung_id INT UNSIGNED NOT NULL,
  archiv_id INT UNSIGNED NOT NULL,
  reihenfolge INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_kbs_wissen_anhang_fassung (fassung_id),
  KEY idx_kbs_wissen_anhang_archiv (org_id, archiv_id),
  CONSTRAINT fk_kbs_wissen_anhang_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_wissen_verweise (
  org_id INT UNSIGNED NOT NULL,
  fassung_id INT UNSIGNED NOT NULL,
  ziel_artikel_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (fassung_id, ziel_artikel_id),
  KEY idx_kbs_wissen_verweis_ziel (org_id, ziel_artikel_id),
  CONSTRAINT fk_kbs_wissen_verweis_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Suchindex: je Fassung gehashte Wörter (HMAC mit dem Schlüssel der Organisation, 12 Byte), kein Klartext
CREATE TABLE IF NOT EXISTS kbs_wissen_index (
  org_id INT UNSIGNED NOT NULL,
  fassung_id INT UNSIGNED NOT NULL,
  herkunft ENUM('titel','schlagwort','text','anhang') NOT NULL,
  anhang_id INT UNSIGNED NOT NULL DEFAULT 0,
  token BINARY(12) NOT NULL,
  gewicht TINYINT UNSIGNED NOT NULL,
  KEY idx_kbs_wissen_index_token (org_id, token),
  KEY idx_kbs_wissen_index_fassung (fassung_id),
  CONSTRAINT fk_kbs_wissen_index_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_wissen_einstellungen (
  org_id INT UNSIGNED NOT NULL,
  ki_erkennung ENUM('aus','manuell','automatisch') NOT NULL DEFAULT 'aus',
  ki_antwort TINYINT(1) NOT NULL DEFAULT 0,       -- 1 = Antworten der Dokumentensuche formuliert das KI-Modell (Textstellen gehen dorthin)
  PRIMARY KEY (org_id),
  CONSTRAINT fk_kbs_wissen_einst_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dokumentensuche: hochgeladene Dokumente (Datei liegt im Archiv), ihre Abschnitte (Text verschlüsselt) und der Abschnittsindex
CREATE TABLE IF NOT EXISTS kbs_wissen_dokumente (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  kategorie_id INT UNSIGNED NOT NULL,
  archiv_id INT UNSIGNED NOT NULL,
  eigene_datei TINYINT(1) NOT NULL DEFAULT 1,   -- 1 = Datei wurde für die Dokumentensuche abgelegt, 0 = Verweis auf einen Archiveintrag
  status ENUM('wartet','wird_gelesen','fertig','fehler') NOT NULL DEFAULT 'wartet',
  `meldung` TEXT NULL,
  seiten INT UNSIGNED NOT NULL DEFAULT 0,
  abschnitte INT UNSIGNED NOT NULL DEFAULT 0,
  bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,     -- Abschnittstext plus Index, zählt für das Limit der Organisation
  angelegt_am DATETIME NOT NULL,
  angelegt_von INT UNSIGNED NULL DEFAULT NULL,
  gelesen_am DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_wissen_dok_archiv (org_id, archiv_id),
  KEY idx_kbs_wissen_dok_status (org_id, status),
  KEY idx_kbs_wissen_dok_kategorie (org_id, kategorie_id),
  CONSTRAINT fk_kbs_wissen_dok_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_wissen_abschnitte (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  quelle ENUM('dokument','artikel') NOT NULL DEFAULT 'dokument',
  dokument_id INT UNSIGNED NULL DEFAULT NULL,
  fassung_id INT UNSIGNED NULL DEFAULT NULL,    -- bei Artikeln: die veröffentlichte Fassung
  nummer INT UNSIGNED NOT NULL,                 -- Reihenfolge innerhalb von Dokument oder Fassung
  seite INT UNSIGNED NULL DEFAULT NULL,
  `text` MEDIUMTEXT NOT NULL,                   -- verschlüsselt (Tresor)
  PRIMARY KEY (id),
  KEY idx_kbs_wissen_abs_dok (dokument_id, nummer),
  KEY idx_kbs_wissen_abs_fassung (fassung_id, nummer),
  KEY idx_kbs_wissen_abs_org (org_id),
  CONSTRAINT fk_kbs_wissen_abs_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- wie kbs_wissen_index: gehashte Wörter (HMAC mit dem Schlüssel der Organisation, 12 Byte), kein Klartext
CREATE TABLE IF NOT EXISTS kbs_wissen_abschnitt_index (
  org_id INT UNSIGNED NOT NULL,
  abschnitt_id INT UNSIGNED NOT NULL,
  token BINARY(12) NOT NULL,
  gewicht TINYINT UNSIGNED NOT NULL,
  KEY idx_kbs_wissen_absix_token (org_id, token),
  KEY idx_kbs_wissen_absix_abschnitt (abschnitt_id),
  CONSTRAINT fk_kbs_wissen_absix_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Protokoll der Wissensdatenbank (bleibt nach dem Löschen eines Artikels, nur mit Artikelnummer)
CREATE TABLE IF NOT EXISTS kbs_wissen_protokoll (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  artikel_nummer INT UNSIGNED NULL DEFAULT NULL,
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  aktion VARCHAR(30) NOT NULL,
  `details` TEXT NULL,
  zeit DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_wissen_prot_artikel (org_id, artikel_nummer),
  CONSTRAINT fk_kbs_wissen_prot_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Firmenpostfach je Benutzer: nur das Passwort (mit Krypto verschlüsselt), siehe BenutzerPostfach.
CREATE TABLE IF NOT EXISTS kbs_mail_zugaenge (
  benutzer_id INT UNSIGNED NOT NULL,
  org_id INT UNSIGNED NOT NULL,
  passwort TEXT NOT NULL,
  geprueft_am DATETIME NOT NULL,
  PRIMARY KEY (benutzer_id),
  KEY idx_kbs_mail_zugaenge_org (org_id),
  CONSTRAINT fk_kbs_mail_zug_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_mail_zug_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Konnektoren (Slack, Zoom …): die App der Organisation beim Anbieter, angelegt von einem Admin; daten mit Krypto
-- verschlüsselt (Client-ID, Clientschlüssel, Rahmen). Siehe Konnektor.
CREATE TABLE IF NOT EXISTS kbs_konnektor_apps (
  org_id INT UNSIGNED NOT NULL,
  dienst VARCHAR(20) NOT NULL,
  daten TEXT NOT NULL,
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (org_id, dienst),
  CONSTRAINT fk_kbs_kon_app_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Konnektoren: die Verbindung eines Benutzers mit seinem eigenen Konto beim Anbieter; daten mit Krypto verschlüsselt
-- (Zugriffs- und Erneuerungs-Token, Kontoname).
CREATE TABLE IF NOT EXISTS kbs_konnektor_verbindungen (
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  dienst VARCHAR(20) NOT NULL,
  daten TEXT NOT NULL,
  verbunden_am DATETIME NOT NULL,
  PRIMARY KEY (org_id, benutzer_id, dienst),
  KEY idx_kbs_kon_verb_benutzer (benutzer_id),
  CONSTRAINT fk_kbs_kon_verb_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_kon_verb_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Welche Workflow-Vorlagen einer Organisation schon einmal angelegt wurden (auch nach dem Löschen), damit sie nicht wiederkehren
CREATE TABLE IF NOT EXISTS kbs_workflow_vorlagen_vergeben (
  org_id INT UNSIGNED NOT NULL,
  schluessel VARCHAR(40) NOT NULL,
  angelegt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (org_id, schluessel),
  CONSTRAINT fk_kbs_wfvorl_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Laufprotokoll der Plattform-Abrechnung (Rechnungen und Gutschriften des Betreibers an seine Klienten).
-- kunde_org_id heißt bewusst nicht org_id (sonst zählte der Datenexport die Tabelle zur Organisation) und hat keinen
-- Fremdschlüssel: die Zeile überlebt das Löschen der Organisation, Zuordnung dann über org_kennung.
CREATE TABLE IF NOT EXISTS kbs_plattform_abrechnungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kunde_org_id INT UNSIGNED NOT NULL,
  org_kennung CHAR(10) NOT NULL DEFAULT '',
  art ENUM('monat','jahr','gutschrift') NOT NULL,
  schluessel VARCHAR(80) NOT NULL,  -- eindeutig je Organisation, z. B. „monat:2027-01-01“
  zeitraum_von DATE NOT NULL,
  zeitraum_bis DATE NOT NULL,
  monate TINYINT NOT NULL DEFAULT 0,
  positionen TEXT NULL,  -- beim Planen eingefroren, JSON [[Preis-Schlüssel, Bezeichnung, Cent je Monat], …], bei Gutschriften [[erstattung, Text, Gesamtbetrag in Cent]]
  netto_cent INT NOT NULL DEFAULT 0,
  rechnung_id INT UNSIGNED NULL DEFAULT NULL,  -- Rechnung bzw. Gutschrift in der Betreiber-Organisation
  bezug_rechnung_id INT UNSIGNED NULL DEFAULT NULL,  -- bei Gutschriften die Ursprungsrechnung
  status ENUM('offen','erstellt','versendet','fehler','entfaellt') NOT NULL DEFAULT 'offen',
  versuche TINYINT NOT NULL DEFAULT 0,
  fehlermeldung VARCHAR(500) NULL DEFAULT NULL,
  versendet_am DATETIME NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_plattform_abr_schluessel (kunde_org_id, schluessel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Workflow Stichwort im Posteingang (lib/PosteingangWorkflow.php): Regeln je Postfach und ihre Treffer
CREATE TABLE IF NOT EXISTS kbs_posteingang_regeln (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  postfach ENUM('firma','eigen') NOT NULL,
  besitzer_id INT UNSIGNED NULL DEFAULT NULL,  -- nur beim eigenen Postfach
  erstellt_von INT UNSIGNED NULL DEFAULT NULL,
  `name` TEXT NOT NULL,
  begriffe TEXT NOT NULL,
  absender TEXT NULL,
  empfaenger TEXT NOT NULL,
  betreff TEXT NOT NULL,
  `text` TEXT NOT NULL,
  aktiv TINYINT(1) NOT NULL DEFAULT 0,
  uid_gueltig BIGINT UNSIGNED NOT NULL DEFAULT 0,
  letzte_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,  -- bis zu dieser Mail ist geprüft
  geprueft_am DATETIME NULL DEFAULT NULL,
  fehler TEXT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_pe_regeln (org_id, aktiv),
  CONSTRAINT fk_kbs_pe_regeln_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_pe_regeln_besitzer FOREIGN KEY (besitzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_pe_regeln_von FOREIGN KEY (erstellt_von) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_posteingang_treffer (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  regel_id INT UNSIGNED NOT NULL,
  uid_gueltig BIGINT UNSIGNED NOT NULL,
  uid BIGINT UNSIGNED NOT NULL,
  absender TEXT NULL,
  betreff TEXT NULL,
  suchwort TEXT NULL,
  status ENUM('offen','gesendet','fehler','uebersprungen') NOT NULL DEFAULT 'offen',
  meldung TEXT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  gesendet_am DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_pe_treffer (regel_id, uid_gueltig, uid),
  KEY idx_kbs_pe_treffer_org (org_id, status),
  CONSTRAINT fk_kbs_pe_treffer_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_pe_treffer_regel FOREIGN KEY (regel_id) REFERENCES kbs_posteingang_regeln (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Notizblock (Werkzeuge): private Notizen je Benutzer; Titel, Text und Schlagwörter verschlüsselt
CREATE TABLE IF NOT EXISTS kbs_notizen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  titel TEXT NOT NULL,
  `text` MEDIUMTEXT NOT NULL,
  schlagwoerter TEXT NOT NULL,
  angeheftet TINYINT(1) NOT NULL DEFAULT 0,
  ki_verborgen TINYINT(1) NOT NULL DEFAULT 0,
  erinnerung_am DATE NULL DEFAULT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  erstellt_am DATETIME NOT NULL,
  geaendert_am DATETIME NOT NULL,
  geloescht_am DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_notizen_benutzer (org_id, benutzer_id, geloescht_am),
  CONSTRAINT fk_kbs_notizen_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_notizen_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_notiz_anhaenge (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  notiz_id INT UNSIGNED NOT NULL,
  name TEXT NOT NULL,
  groesse INT UNSIGNED NOT NULL,
  datei CHAR(36) NOT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_notiz_anhaenge (notiz_id),
  CONSTRAINT fk_kbs_notiz_anhaenge_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_notiz_anhaenge_notiz FOREIGN KEY (notiz_id) REFERENCES kbs_notizen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- To-Do-Liste (Werkzeuge): private Aufgaben je Benutzer; Titel und Notiz verschlüsselt. Mit aufgabe_id: eigene Angaben
-- zu einer Projektaufgabe (Titel und Fälligkeit kommen dann aus kbs_aufgaben)
CREATE TABLE IF NOT EXISTS kbs_todos (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  aufgabe_id INT UNSIGNED NULL DEFAULT NULL,
  titel TEXT NOT NULL,
  notiz TEXT NOT NULL,
  faellig_am DATE NULL DEFAULT NULL,
  wichtig TINYINT(1) NOT NULL DEFAULT 0,
  dringend TINYINT(1) NULL DEFAULT NULL,
  dauer_min SMALLINT UNSIGNED NULL DEFAULT NULL,
  wiederholung VARCHAR(12) NOT NULL DEFAULT '',
  wiederholung_tag TINYINT UNSIGNED NULL DEFAULT NULL,
  erledigt_am DATETIME NULL DEFAULT NULL,
  geplant_am DATE NULL DEFAULT NULL,
  plan_pos INT UNSIGNED NOT NULL DEFAULT 0,
  pomodoros INT UNSIGNED NOT NULL DEFAULT 0,
  minuten INT UNSIGNED NOT NULL DEFAULT 0,
  minuten_offen INT UNSIGNED NOT NULL DEFAULT 0,
  erstellt_am DATETIME NOT NULL,
  geaendert_am DATETIME NOT NULL,
  geloescht_am DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_todos_aufgabe (benutzer_id, aufgabe_id),
  KEY idx_kbs_todos_benutzer (org_id, benutzer_id, geloescht_am, erledigt_am),
  CONSTRAINT fk_kbs_todos_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_todos_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_todos_aufgabe FOREIGN KEY (aufgabe_id) REFERENCES kbs_aufgaben (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Persönliche Einstellungen der To-Do-Liste und der laufende Pomodoro
CREATE TABLE IF NOT EXISTS kbs_todo_einstellungen (
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  arbeitsminuten SMALLINT UNSIGNED NOT NULL DEFAULT 480,
  pomodoro TINYINT UNSIGNED NOT NULL DEFAULT 25,
  kurz TINYINT UNSIGNED NOT NULL DEFAULT 5,
  lang TINYINT UNSIGNED NOT NULL DEFAULT 15,
  takt TINYINT UNSIGNED NOT NULL DEFAULT 4,
  runde INT UNSIGNED NOT NULL DEFAULT 0,
  laeuft_phase VARCHAR(8) NOT NULL DEFAULT '',
  laeuft_bis DATETIME NULL DEFAULT NULL,
  laeuft_minuten TINYINT UNSIGNED NOT NULL DEFAULT 0,
  laeuft_ref VARCHAR(20) NOT NULL DEFAULT '',
  PRIMARY KEY (org_id, benutzer_id),
  CONSTRAINT fk_kbs_todo_einst_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_todo_einst_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- FIBU: Anlagenverzeichnis und Abschreibungen (Doppik, lib/Anlagen.php) ----------
-- Bezeichnung und Beträge verschlüsselt (Tresor). Je Anlage, Jahr und Art höchstens ein Eintrag (UNIQUE) – keine Doppelbuchung.
CREATE TABLE IF NOT EXISTS kbs_dp_anlagen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  nummer VARCHAR(20) NOT NULL,
  `bezeichnung` TEXT NOT NULL,
  `betrag` TEXT NOT NULL,                      -- Anschaffungskosten
  datum DATE NOT NULL,                         -- Anschaffung
  methode ENUM('linear','degressiv','gwg','sammel') NOT NULL,
  nd TINYINT UNSIGNED NOT NULL,                -- Nutzungsdauer in Jahren
  anlage_konto VARCHAR(5) NOT NULL,
  afa_konto VARCHAR(5) NOT NULL,
  abgang_am DATE NULL DEFAULT NULL,
  euer_erloes_id INT UNSIGNED NULL DEFAULT NULL,   -- EÜR: Buchung des Verkaufserlöses
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_dp_anlagen_nummer (org_id, nummer),
  CONSTRAINT fk_kbs_dp_anlagen_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_dp_anlagen_buchungen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  anlage_id INT UNSIGNED NOT NULL,
  jahr SMALLINT UNSIGNED NOT NULL,
  art ENUM('afa','abgang','erloes') NOT NULL,
  buchung_id INT UNSIGNED NOT NULL,
  `betrag` TEXT NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_dp_anlagen_b (anlage_id, jahr, art),
  KEY idx_kbs_dp_anlagen_b_buchung (buchung_id),
  CONSTRAINT fk_kbs_dp_anlagen_b_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_dp_anlagen_b_anlage FOREIGN KEY (anlage_id) REFERENCES kbs_dp_anlagen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_dp_anlagen_b_buchung FOREIGN KEY (buchung_id) REFERENCES kbs_dp_buchungen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- EÜR: festgeschriebene Jahre; solange ein Jahr hier steht, lässt sich seine AfA nicht mehr ändern.
CREATE TABLE IF NOT EXISTS kbs_euer_anlagen_jahre (
  org_id INT UNSIGNED NOT NULL,
  jahr SMALLINT UNSIGNED NOT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (org_id, jahr),
  CONSTRAINT fk_kbs_euer_anlagen_jahre_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jahresabschlüsse beider Buchführungsarten als Protokoll: Der letzte Eintrag je Jahr gilt. EÜR-Jahre sind gesperrt, solange er
-- „abgeschlossen“ ist. In der doppelten Buchführung sperrt weiterhin kbs_dp_jahre.gesperrt.
CREATE TABLE IF NOT EXISTS kbs_fibu_abschluesse (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  modus ENUM('euer','doppik') NOT NULL,
  jahr SMALLINT UNSIGNED NOT NULL,
  aktion ENUM('abgeschlossen','geoeffnet') NOT NULL,
  `grund` TEXT NOT NULL,                       -- Pflicht beim Wiederöffnen
  archiv_ids VARCHAR(60) NOT NULL DEFAULT '',  -- abgelegte PDFs (Finanzamt, Steuerberater)
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_fibu_abschluesse (org_id, modus, jahr, id),
  CONSTRAINT fk_kbs_fibu_abschluesse_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_fibu_abschluesse_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Übersicht „Meine Woche“: je Benutzer der gewählte Kalender; Adresse und Zwischenspeicher verschlüsselt.
CREATE TABLE IF NOT EXISTS kbs_kalender (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  quelle ENUM('ical','google','outlook') NOT NULL DEFAULT 'ical',
  `adresse` TEXT NULL,
  `zwischenspeicher` MEDIUMTEXT NULL,
  stand DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_kalender_benutzer (org_id, benutzer_id),
  CONSTRAINT fk_kbs_kalender_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_kalender_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_einkauf_aus_dateien (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  ausschreibung_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  mime VARCHAR(100) NOT NULL,
  groesse INT UNSIGNED NOT NULL,
  datei CHAR(36) NOT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_aus_datei (org_id, ausschreibung_id),
  CONSTRAINT fk_kbs_aus_datei_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_aus_datei_aus FOREIGN KEY (ausschreibung_id) REFERENCES kbs_einkauf_ausschreibungen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_einkauf_anf_dateien (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  anfrage_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  mime VARCHAR(100) NOT NULL,
  groesse INT UNSIGNED NOT NULL,
  datei CHAR(36) NOT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_anf_datei (org_id, anfrage_id),
  CONSTRAINT fk_kbs_anf_datei_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_anf_datei_anf FOREIGN KEY (anfrage_id) REFERENCES kbs_einkauf_anfragen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_einkauf_best_dateien (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  bestellung_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  mime VARCHAR(100) NOT NULL,
  groesse INT UNSIGNED NOT NULL,
  datei CHAR(36) NOT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_best_datei (org_id, bestellung_id),
  CONSTRAINT fk_kbs_best_datei_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_best_datei_best FOREIGN KEY (bestellung_id) REFERENCES kbs_einkauf_bestellungen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_einkauf_vertrag_dateien (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  vertrag_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  mime VARCHAR(100) NOT NULL,
  groesse INT UNSIGNED NOT NULL,
  datei CHAR(36) NOT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_vertrag_datei (org_id, vertrag_id),
  CONSTRAINT fk_kbs_vertrag_datei_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_vertrag_datei_vertrag FOREIGN KEY (vertrag_id) REFERENCES kbs_einkauf_vertraege (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Geschäftsbriefe (Kommunikation) ----------
-- Inhalt (Empfänger, Betreff, Text …) als verschlüsseltes JSON in daten
CREATE TABLE IF NOT EXISTS kbs_briefe (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,  -- Verfasser
  kontakt_id INT UNSIGNED NULL DEFAULT NULL,
  datum DATE NOT NULL,
  status ENUM('entwurf','versendet') NOT NULL DEFAULT 'entwurf',
  daten MEDIUMTEXT NOT NULL,
  archiv_id INT UNSIGNED NULL DEFAULT NULL,    -- zuletzt angelegter Archiveintrag
  erstellt_am DATETIME NOT NULL,
  geaendert_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_briefe_org (org_id, benutzer_id),
  CONSTRAINT fk_kbs_briefe_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_briefe_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_briefe_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Versendete Fassungen: PDF verschlüsselt unter daten/briefe/<Organisation>/
CREATE TABLE IF NOT EXISTS kbs_brief_versand (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  brief_id INT UNSIGNED NOT NULL,
  weg ENUM('selbst','letterxpress','pingen') NOT NULL DEFAULT 'selbst',
  versendet_am DATE NOT NULL,
  datei VARCHAR(80) NOT NULL,
  sha256 CHAR(64) NOT NULL,
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am DATETIME NOT NULL,
  -- Briefdienste: vorbereitet = Preis gezeigt, noch nichts beauftragt, unklar = Ausgang beim Dienst offen
  status ENUM('vorbereitet','unklar','uebergeben','versendet','storniert','fehler') NOT NULL DEFAULT 'versendet',
  test TINYINT(1) NOT NULL DEFAULT 0,
  extern_id VARCHAR(80) NULL DEFAULT NULL,
  extern_status VARCHAR(255) NULL DEFAULT NULL,
  sendung VARCHAR(80) NULL DEFAULT NULL,       -- Sendungsnummer
  optionen VARCHAR(200) NULL DEFAULT NULL,
  seiten SMALLINT UNSIGNED NULL DEFAULT NULL,
  preis DECIMAL(8,2) NULL DEFAULT NULL,
  waehrung CHAR(3) NULL DEFAULT NULL,
  schluessel CHAR(32) NULL DEFAULT NULL,       -- Kennzeichen des Auftrags beim Dienst
  geprueft_am DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_brief_versand (org_id, brief_id),
  CONSTRAINT fk_kbs_brief_versand_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_brief_versand_brief FOREIGN KEY (brief_id) REFERENCES kbs_briefe (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_brief_vorlagen (
  org_id INT UNSIGNED NOT NULL,
  `vorlage` MEDIUMTEXT NOT NULL,
  geaendert_am DATETIME NOT NULL,
  PRIMARY KEY (org_id),
  CONSTRAINT fk_kbs_brief_vorlage_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Briefpapier für Geschäftsbriefe: Dateien unter daten/brief-papier/<Organisation>/
CREATE TABLE IF NOT EXISTS kbs_brief_papier (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  datei VARCHAR(40) NOT NULL,
  erstellt_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_brief_papier_org (org_id),
  CONSTRAINT fk_kbs_brief_papier_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabellenkalkulation (Werkzeuge): private Tabellen je Benutzer, optional lesend für die Organisation freigegeben; Name und Inhalt (JSON) verschlüsselt
CREATE TABLE IF NOT EXISTS kbs_tabellen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  inhalt MEDIUMTEXT NOT NULL,
  freigegeben TINYINT(1) NOT NULL DEFAULT 0,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  erstellt_am DATETIME NOT NULL,
  geaendert_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_tabellen_benutzer (org_id, benutzer_id),
  KEY idx_kbs_tabellen_freigabe (org_id, freigegeben),
  CONSTRAINT fk_kbs_tabellen_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_tabellen_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dokumente (Werkzeuge): private Schriftstücke je Benutzer, optional lesend für die Organisation freigegeben; Name und Inhalt (HTML) verschlüsselt
CREATE TABLE IF NOT EXISTS kbs_dokumente (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  inhalt MEDIUMTEXT NOT NULL,
  freigegeben TINYINT(1) NOT NULL DEFAULT 0,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  erstellt_am DATETIME NOT NULL,
  geaendert_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_dokumente_benutzer (org_id, benutzer_id),
  KEY idx_kbs_dokumente_freigabe (org_id, freigegeben),
  CONSTRAINT fk_kbs_dokumente_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_dokumente_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Web-Anfragen (lib/WebAnfragen.php): überwachte Webseiten und die daraus erkannten Anfragen
CREATE TABLE IF NOT EXISTS kbs_mkt_webseiten (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  url TEXT NOT NULL,
  domain TEXT NOT NULL,
  postfach ENUM('firma','eigen') NOT NULL,
  besitzer_id INT UNSIGNED NULL DEFAULT NULL,  -- nur beim eigenen Postfach
  verantwortlich_id INT UNSIGNED NULL DEFAULT NULL,
  begriffe TEXT NOT NULL,
  betreff TEXT NOT NULL,
  `text` TEXT NOT NULL,
  aktiv TINYINT(1) NOT NULL DEFAULT 0,
  uid_gueltig BIGINT UNSIGNED NOT NULL DEFAULT 0,
  letzte_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,  -- bis zu dieser Mail ist geprüft
  geprueft_am DATETIME NULL DEFAULT NULL,
  fehler TEXT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_mkt_webseiten (org_id, aktiv),
  CONSTRAINT fk_kbs_mkt_webseiten_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_mkt_webseiten_besitzer FOREIGN KEY (besitzer_id) REFERENCES kbs_benutzer (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_mkt_webseiten_zustaendig FOREIGN KEY (verantwortlich_id) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_mkt_webanfragen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  webseite_id INT UNSIGNED NOT NULL,
  uid_gueltig BIGINT UNSIGNED NOT NULL,
  uid BIGINT UNSIGNED NOT NULL,
  absender TEXT NULL,
  betreff TEXT NULL,
  auszug TEXT NULL,
  vorname TEXT NULL,
  nachname TEXT NULL,
  firma TEXT NULL,
  email TEXT NULL,
  email_hash CHAR(64) NULL DEFAULT NULL,  -- für „eine Bestätigung je Adresse in 24 Stunden“
  anliegen TEXT NULL,
  status ENUM('neu','pruefen','uebernommen','verworfen') NOT NULL DEFAULT 'neu',
  automatisch TINYINT(1) NOT NULL DEFAULT 0,
  chance_id INT UNSIGNED NULL DEFAULT NULL,
  bestaetigung ENUM('keine','gesendet','fehler') NOT NULL DEFAULT 'keine',
  bestaetigt_am DATETIME NULL DEFAULT NULL,
  meldung TEXT NULL,
  erstellt_am DATETIME NOT NULL,
  bearbeitet_am DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kbs_mkt_webanfragen (webseite_id, uid_gueltig, uid),
  KEY idx_kbs_mkt_webanfragen_org (org_id, status),
  KEY idx_kbs_mkt_webanfragen_hash (org_id, email_hash),
  CONSTRAINT fk_kbs_mkt_webanfragen_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_mkt_webanfragen_seite FOREIGN KEY (webseite_id) REFERENCES kbs_mkt_webseiten (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_mkt_webanfragen_chance FOREIGN KEY (chance_id) REFERENCES kbs_crm_chancen (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Werkzeug „Kalender“: Termine je Benutzer (ohne Besitzer nur nach dem Zurückspielen einer alten Sicherung).
-- Titel, Ort und Notiz verschlüsselt (Tresor). ende_am ist ausschließlich; ausfall = ausgefallene Tage, mit Komma getrennt.
CREATE TABLE IF NOT EXISTS kbs_termine (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  kontakt_id INT UNSIGNED NULL DEFAULT NULL,
  start_am DATETIME NOT NULL,
  ende_am DATETIME NOT NULL,
  ganztags TINYINT(1) NOT NULL DEFAULT 0,
  serie VARCHAR(20) NOT NULL DEFAULT '',
  serie_bis DATE NULL DEFAULT NULL,
  ausfall TEXT NOT NULL,
  freigegeben TINYINT(1) NOT NULL DEFAULT 0,
  erinnerung VARCHAR(2) NOT NULL DEFAULT '',
  uebertragen TINYINT(1) NOT NULL DEFAULT 0,
  `titel` TEXT NOT NULL,
  `ort` TEXT NOT NULL,
  `notiz` TEXT NOT NULL,
  erstellt_am DATETIME NOT NULL,
  geaendert_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_termine_org (org_id, start_am),
  KEY idx_kbs_termine_benutzer (org_id, benutzer_id),
  CONSTRAINT fk_kbs_termine_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_termine_benutzer FOREIGN KEY (benutzer_id) REFERENCES kbs_benutzer (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_termine_kontakt FOREIGN KEY (kontakt_id) REFERENCES kbs_kontakte (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verschickte Terminerinnerungen, je Vorkommen (Startzeit) einmal
CREATE TABLE IF NOT EXISTS kbs_termin_erinnert (
  org_id INT UNSIGNED NOT NULL,
  termin_id INT UNSIGNED NOT NULL,
  beginn DATETIME NOT NULL,
  erinnert_am DATETIME NOT NULL,
  PRIMARY KEY (termin_id, beginn),
  KEY idx_kbs_termin_erinnert_org (org_id),
  CONSTRAINT fk_kbs_termin_erinnert_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Reisekosten (lib/Reisen.php, lib/ReiseBelege.php) ----------
-- Einstellungen je Organisation: Sätze in Cent und das EÜR-Konto der Erstattung
CREATE TABLE IF NOT EXISTS kbs_reise_einstellungen (
  org_id INT UNSIGNED NOT NULL,
  km_pkw INT UNSIGNED NOT NULL DEFAULT 30,
  km_motor INT UNSIGNED NOT NULL DEFAULT 20,
  vma_8h INT UNSIGNED NOT NULL DEFAULT 1400,
  vma_24h INT UNSIGNED NOT NULL DEFAULT 2800,
  uebernachtung INT UNSIGNED NOT NULL DEFAULT 2000,
  euer_konto_id INT UNSIGNED NULL DEFAULT NULL,
  geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (org_id),
  CONSTRAINT fk_kbs_reise_e_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- benutzer_id ohne Fremdschlüssel: Abrechnungen bleiben, wenn der Benutzer gelöscht wird (Name steht an der Reise)
CREATE TABLE IF NOT EXISTS kbs_reisen (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  nummer VARCHAR(20) NULL DEFAULT NULL,
  benutzer_id INT UNSIGNED NULL DEFAULT NULL,
  mitarbeiter_id INT UNSIGNED NULL DEFAULT NULL,
  person_name TEXT NOT NULL,
  personenart ENUM('unternehmer','arbeitnehmer','sonstige') NOT NULL DEFAULT 'arbeitnehmer',
  iban TEXT NOT NULL,
  anlass TEXT NOT NULL,
  ziel TEXT NOT NULL,
  beginn DATETIME NOT NULL,
  ende DATETIME NOT NULL,
  land CHAR(2) NOT NULL DEFAULT 'DE',
  projekt_id INT UNSIGNED NULL DEFAULT NULL,
  kontakt_id INT UNSIGNED NULL DEFAULT NULL,
  ohne_auszahlung TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('entwurf','eingereicht','zurueck','freigegeben','erledigt') NOT NULL DEFAULT 'entwurf',
  grund TEXT NOT NULL,                        -- Begründung beim Zurückgeben oder Aufheben
  ohne_uebernachtung TINYINT(1) NOT NULL DEFAULT 0,
  fruehstueck TINYINT UNSIGNED NOT NULL DEFAULT 0,
  mittag TINYINT UNSIGNED NOT NULL DEFAULT 0,
  abend TINYINT UNSIGNED NOT NULL DEFAULT 0,
  vma_8h_ausland INT UNSIGNED NULL DEFAULT NULL,
  vma_24h_ausland INT UNSIGNED NULL DEFAULT NULL,
  stand CHAR(64) NOT NULL DEFAULT '',          -- Prüfsumme des freigegebenen Stands
  vorschuss_cent INT UNSIGNED NOT NULL DEFAULT 0,
  vorschuss_datum DATE NULL DEFAULT NULL,
  vorschuss_konto_id INT UNSIGNED NULL DEFAULT NULL,
  freigegeben_von INT UNSIGNED NULL DEFAULT NULL,
  freigegeben_am DATETIME NULL DEFAULT NULL,
  freigegeben_name TEXT NOT NULL,              -- bleibt, auch wenn der Admin später gelöscht wird
  selbst_freigegeben TINYINT(1) NOT NULL DEFAULT 0,
  erstattet_am DATE NULL DEFAULT NULL,
  erstattet_konto_id INT UNSIGNED NULL DEFAULT NULL,
  rueckzahlung_am DATE NULL DEFAULT NULL,
  buchung_art ENUM('euer','doppik') NULL DEFAULT NULL,
  buchungen VARCHAR(2000) NOT NULL DEFAULT '', -- zweck:id der FIBU-Buchungen (Komma-Liste)
  archiv_id INT UNSIGNED NULL DEFAULT NULL,
  erstellt_von INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kbs_reisen_org (org_id, status),
  KEY idx_kbs_reisen_person (org_id, benutzer_id),
  UNIQUE KEY uq_kbs_reisen_nummer (org_id, nummer),
  CONSTRAINT fk_kbs_reisen_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_reise_posten (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  reise_id INT UNSIGNED NOT NULL,
  art VARCHAR(30) NOT NULL,
  datum DATE NOT NULL,
  text TEXT NOT NULL,
  menge INT UNSIGNED NOT NULL DEFAULT 0,       -- Kilometer bzw. Nächte
  satz_cent INT UNSIGNED NOT NULL DEFAULT 0,   -- Satz zum Zeitpunkt der Erfassung
  betrag_cent INT UNSIGNED NOT NULL DEFAULT 0,
  gekuerzt_cent INT UNSIGNED NULL DEFAULT NULL,
  gekuerzt_steuer VARCHAR(255) NULL DEFAULT NULL, -- vom Admin überschriebene Anteile, sonst anteilig
  kuerzung_grund TEXT NOT NULL,
  steuer VARCHAR(255) NOT NULL DEFAULT '',     -- JSON: Steuersatz => Bruttoanteil in Cent
  original_betrag BIGINT UNSIGNED NULL DEFAULT NULL,
  waehrung CHAR(3) NOT NULL DEFAULT 'EUR',
  auslandsbeleg TINYINT(1) NOT NULL DEFAULT 0,
  firma_bezahlt TINYINT(1) NOT NULL DEFAULT 0,
  fahrt_id INT UNSIGNED NULL DEFAULT NULL,     -- übernommene Fahrt aus dem Fahrtenbuch
  PRIMARY KEY (id),
  KEY idx_kbs_reise_p_reise (reise_id),
  UNIQUE KEY uq_kbs_reise_p_fahrt (org_id, fahrt_id),
  CONSTRAINT fk_kbs_reise_p_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_reise_p_reise FOREIGN KEY (reise_id) REFERENCES kbs_reisen (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kbs_reise_belege (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  posten_id INT UNSIGNED NOT NULL,
  datei VARCHAR(120) NOT NULL,
  name TEXT NOT NULL,
  mime VARCHAR(100) NOT NULL,
  sha256 CHAR(64) NOT NULL,
  groesse INT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_reise_b_posten (posten_id),
  CONSTRAINT fk_kbs_reise_b_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_reise_b_posten FOREIGN KEY (posten_id) REFERENCES kbs_reise_posten (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
