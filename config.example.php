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
const FREIGABE_AN = 'kbs-admin@example.org';
// Empfänger der Mail „App-Auswahl geändert“ und der Support-Anfragen
const AENDERUNG_AN = 'kbs-admin@example.org';
const SUPPORT_AN = 'support@example.org';
// Telefonnummer des Supports; '' = keine Telefonnummer anzeigen
const SUPPORT_TELEFON = '';
// Link am Logo der Anmeldeseite; '' = kein Link
const WEBSEITE_URL = '';
// Unterschrift unter der AVV: PNG relativ zum Ordner der Suite ('' = leere Unterschriftszeile) und Datum dazu
const AVV_UNTERSCHRIFT = '';
const AVV_UNTERSCHRIEBEN_AM = '';
// Öffentliche Adresse für Links in Mails (ohne Schrägstrich am Ende). Auf dem Server Pflicht – auch die Crons
// (z. B. bin/kuendigungen.php mit dem Download-Link nach dem Vertragsende) bauen ihre Links daraus.
const OEFFENTLICHE_URL = '';   // z. B. 'https://example.org/ki-business-suite'

// Mails der Suite (eigenes Design, lib/MailVorlage.php) werden über lib/Mailversand.php und lib/PHPMailer/ verschickt.
// 'datei' = lokal nichts senden, Mails als HTML nach daten/test-mails/; 'mail' = PHP mail() des Webspace;
// 'smtp' = über den SMTP-Server unten; 'auto' = erst SMTP, bei fehlender Verbindung mail().
const MAIL_MODUS = 'datei';
const SMTP_HOST = '';
const SMTP_PORT = 587;
const SMTP_SICHERHEIT = 'tls';
const SMTP_USER = '';
const SMTP_PASS = '';
const SMTP_ABSENDER = '';        // z. B. info@example.org
const SMTP_ABSENDER_NAME = '';   // z. B. KI Business Suite
// Absender der Betreiber-Mail „App-Auswahl geändert“ sowie der Eingangs- und Bestätigungsmail an den Klienten; der SMTP-Zugang muss mit dieser Adresse senden dürfen
const MAIL_ABSENDER_NOREPLY = 'noreply@example.org';

// Anbieterangaben für AGB, AVV und Plattform-Rechnungen (Name, Anschrift, Bankverbindung). Ist die Konstante
// definiert, gelten genau diese Angaben. Die Rechnungen der Plattform-Abrechnung tragen die Angaben der
// Betreiber-Organisation (Einstellungen → Organisation).
const RECHNUNG_BETREIBER = [
    'name' => 'Muster Betreiber GmbH',
    'strasse' => '',
    'plz_ort' => '',
    'email' => '',
    'steuernummer' => '',
    'ust_id' => '',
    'kontoinhaber' => '',
    'iban' => '',
    'bic' => '',
    'bank' => '',
];

// Plattform-Abrechnung (Rechnungen an die Kunden-Organisationen): Start als Datum „JJJJ-MM-TT“. Ohne diese Angabe
// entsteht keine Rechnung; Zeiträume vor dem Datum werden nie berechnet. Datum = Tag des Uploads.
// const ABRECHNUNG_AB = 'JJJJ-MM-TT';   // Nicht nötig: eingeschaltet wird in der Plattform-Verwaltung unter „Abrechnung“
