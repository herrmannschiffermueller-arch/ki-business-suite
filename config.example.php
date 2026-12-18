<?php
// Vorlage: nach config.php kopieren und anpassen. config.php wird nie committet.
declare(strict_types=1);

// Datenbank: lokal XAMPP, auf dem Server meine_datenbank (Hetzner, Präfix kbs_)
const DB_HOST = '127.0.0.1';
const DB_NAME = 'ki_business_suite';
const DB_USER = 'root';
const DB_PASS = '';

// Verbindung per TLS verschlüsseln: Pflicht für meine_datenbank von außerhalb des Hetzner-Netzes, empfohlen auch auf dem Server.
// DB_SSL_CA optional: Pfad zur CA-Datei, dann wird auch das Serverzertifikat geprüft.
const DB_SSL = false;
const DB_SSL_CA = '';

// Testdatenbank (wird von tests/run.php jedes Mal neu aufgebaut, nie die echte Datenbank eintragen)
const TEST_DB_NAME = 'ki_business_suite_test';

// Organisations-ID der eigenen Organisation des Betreibers (steht in der Plattform-Verwaltung bei der Organisation).
// Nach jedem Neuaufbau der Datenbank neu eintragen. Ohne Eintrag gilt KBS-631218.
// const KBS_EIGENE_ORG = 'KBS-000000';

// Geheimer Schlüssel (64 Hex-Zeichen) für Captcha-Signaturen und die Verschlüsselung der KI-Schlüssel.
// Erzeugen: php -r "echo bin2hex(random_bytes(32));"   Nach dem Einsatz nicht mehr ändern!
const APP_SCHLUESSEL = 'bitte-ersetzen';

// Hauptschlüssel für die Verschlüsselung aller Daten der Organisationen (AES-256-GCM, siehe lib/Tresor.php),
// 64 Hex-Zeichen, eigener Wert (nicht APP_SCHLUESSEL). Erzeugen: php -r "echo bin2hex(random_bytes(32));"
// WICHTIG: Ohne diesen Schlüssel sind die Daten verloren. Getrennt von der Datenbank sicher aufbewahren
// (z. B. Passwortmanager) und nach dem ersten Einsatz nie mehr ändern.
const DATEN_SCHLUESSEL = 'bitte-ersetzen';

// Basis-URL ohne Schrägstrich am Ende, z. B. '/ki-business-suite'. null = automatisch ermitteln.
const BASIS_URL = null;

// Schwierigkeit des Captchas (größte Zufallszahl der Rechenaufgabe; 50000 ≈ 0,2–1 s im Browser)
const CAPTCHA_MAX = 50000;

// Freigabe neuer Registrierungen: Die Mail mit dem Freigabe-Link geht an FREIGABE_AN.
const FREIGABE_AN = 'kbs-admin@hsc-sa.de';
// Öffentliche Adresse für Links in Mails (ohne Schrägstrich am Ende). Auf dem Server Pflicht – auch die Crons
// (z. B. bin/kuendigungen.php mit dem Download-Link nach dem Vertragsende) bauen ihre Links daraus.
const OEFFENTLICHE_URL = '';   // z. B. 'https://hsc-sa.de/ki-business-suite'

// Mails der Suite (eigenes Design, lib/MailVorlage.php) werden über Mailversand/PHPMailer der hsc-fbd-apps verschickt.
const HSC_APPS_PFAD = __DIR__ . '/../hsc-fbd-apps';
// 'datei' = lokal nichts senden, Mails als HTML nach daten/test-mails/; 'mail' = PHP mail() des Webspace;
// 'smtp' = über den SMTP-Server unten; 'auto' = erst SMTP, bei fehlender Verbindung mail().
const MAIL_MODUS = 'datei';
const SMTP_HOST = '';
const SMTP_PORT = 587;
const SMTP_SICHERHEIT = 'tls';
const SMTP_USER = '';
const SMTP_PASS = '';
const SMTP_ABSENDER = '';        // z. B. ki-beratung@hsc-sa.de
const SMTP_ABSENDER_NAME = '';   // z. B. KI Business Suite
// Absender der Betreiber-Mail „App-Auswahl geändert“ sowie der Eingangs- und Bestätigungsmail an den Klienten (ohne Angabe noreply@hsc-sa.de); der SMTP-Zugang muss mit dieser Adresse senden dürfen
// const MAIL_ABSENDER_NOREPLY = 'noreply@hsc-sa.de';
// Empfänger der Mail „App-Auswahl geändert“ (ohne Angabe kbs-admin@hsc-sa.de)
// const AENDERUNG_AN = 'kbs-admin@hsc-sa.de';

// Anbieterangaben für die AGB (Name, Anschrift, Bankverbindung). Leere Angaben nehmen die Vorgaben aus
// lib/RegistrierungsRechnung.php (Name, Kontoinhaber, IBAN). Die Rechnungen der Plattform-Abrechnung tragen die
// Angaben der Betreiber-Organisation (Einstellungen → Organisation).
const RECHNUNG_BETREIBER = [
    'name' => 'Herrmann Schiffermüller',
    'strasse' => '',
    'plz_ort' => '',
    'email' => '',
    'steuernummer' => '',
    'ust_id' => '',
    'kontoinhaber' => 'Herrmann Schiffermüller',
    'iban' => 'DE03 7656 0060 0008 9406 49',
    'bic' => '',
    'bank' => '',
];

// Plattform-Abrechnung (Rechnungen an die Kunden-Organisationen): Start als Datum „JJJJ-MM-TT“. Ohne diese Angabe
// entsteht keine Rechnung; Zeiträume vor dem Datum werden nie berechnet. Datum = Tag des Uploads.
// const ABRECHNUNG_AB = 'JJJJ-MM-TT';   // Nicht nötig: eingeschaltet wird in der Plattform-Verwaltung unter „Abrechnung“
