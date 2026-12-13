<?php
declare(strict_types=1);

/**
 * Auftragsverarbeitungsvereinbarung (AVV) nach Art. 28 DSGVO zur KI Business Suite, mit Anlagen
 * (1 Gegenstand und Daten, 2 technische und organisatorische Maßnahmen, 3 Unterauftragsverarbeiter).
 *
 * Die Datei AVV-KBS-2026.pdf im Wurzelverzeichnis wird hieraus erzeugt: php bin/agb-pdf.php (zusammen mit den AGB).
 * Sie ist Bestandteil des Vertrags (§ 13 AGB) und wird mit der Zustimmung bei der Registrierung abgeschlossen.
 * KI-Anbieter: Nutzt der Kunde eigene Zugänge (heutiger Stand, siehe KiAnbieter), sind Amazon Bedrock und Mistral
 * seine eigenen Auftragsverarbeiter; stellt der Anbieter die Zugänge, sind sie Unterauftragsverarbeiter (Anlage 3).
 */
final class Avv
{
    public const DATEI = 'AVV-KBS-2026.pdf';
    public const STAND = 'Dezember 2026';

    /** @return array<string, string[]> Überschrift => Absätze („• “ = Aufzählung, „## “ = fette Zwischenzeile) */
    public static function abschnitte(): array
    {
        $anbieter = Agb::anbieterText();
        $regionen = implode(' oder ', array_values(KiAnbieter::BEDROCK_REGIONEN));
        return [
            'Vertragsparteien' => [
                'Diese Vereinbarung wird geschlossen zwischen der Organisation, die sich für die KI Business Suite registriert (im Folgenden „Verantwortlicher“ oder „Kunde“), und ' . $anbieter . ' als Betreiber der KI Business Suite (im Folgenden „Auftragsverarbeiter“ oder „Anbieter“).',
                'Sie konkretisiert die datenschutzrechtlichen Pflichten der Parteien aus dem Nutzungsvertrag nach den Allgemeinen Geschäftsbedingungen (' . Agb::DATEI . ', im Folgenden „Hauptvertrag“) und wird mit der Zustimmung zu den AGB bei der Registrierung abgeschlossen.',
            ],
            '§ 1 Gegenstand und Dauer' => [
                '(1) Gegenstand ist die Verarbeitung personenbezogener Daten durch den Auftragsverarbeiter im Auftrag des Verantwortlichen beim Betrieb der KI Business Suite als Software as a Service. Art, Zweck, Datenarten und Betroffene ergeben sich aus Anlage 1.',
                '(2) Die Vereinbarung gilt für die Dauer des Hauptvertrags und darüber hinaus, solange der Auftragsverarbeiter personenbezogene Daten des Verantwortlichen verarbeitet (insbesondere bis zur Löschung nach § 10).',
            ],
            '§ 2 Verantwortlichkeit und Weisungen' => [
                '(1) Der Verantwortliche ist für die Rechtmäßigkeit der Verarbeitung und die Wahrung der Betroffenenrechte verantwortlich (Art. 4 Nr. 7 DSGVO). Er entscheidet, welche Daten er in die Suite eingibt.',
                '(2) Der Auftragsverarbeiter verarbeitet die Daten ausschließlich auf dokumentierte Weisung des Verantwortlichen, es sei denn, er ist durch das Recht der Union oder eines Mitgliedstaats zur Verarbeitung verpflichtet; in diesem Fall teilt er dem Verantwortlichen diese Anforderungen vorab mit, sofern das Recht dies nicht verbietet.',
                '(3) Weisungen sind der Hauptvertrag, diese Vereinbarung sowie die Bedienung der Suite durch die Benutzer des Verantwortlichen. Wählt ein Benutzer im KI-Assistenten ein KI-Modell und sendet eine Anfrage, ist dies die Weisung, die Anfrage samt der darin enthaltenen Daten an den gewählten KI-Anbieter zu übermitteln. Weitere Weisungen erteilt der Verantwortliche in Textform.',
                '(4) Ist der Auftragsverarbeiter der Ansicht, dass eine Weisung gegen Datenschutzvorschriften verstößt, weist er den Verantwortlichen unverzüglich darauf hin und darf die Ausführung bis zur Bestätigung oder Änderung aussetzen.',
            ],
            '§ 3 Pflichten des Auftragsverarbeiters' => [
                '(1) Der Auftragsverarbeiter verarbeitet die Daten nur im Rahmen dieser Vereinbarung und nicht für eigene Zwecke, insbesondere nicht zum Training von KI-Modellen, für Werbung oder zur Weitergabe an Dritte.',
                '(2) Er verpflichtet alle Personen, die Zugang zu den Daten haben, zur Vertraulichkeit, soweit sie nicht einer gesetzlichen Verschwiegenheitspflicht unterliegen (Art. 28 Abs. 3 lit. b DSGVO).',
                '(3) Er trifft die technischen und organisatorischen Maßnahmen nach Art. 32 DSGVO gemäß Anlage 2. Er darf sie an den Stand der Technik anpassen, sofern das Schutzniveau nicht unterschritten wird.',
                '(4) Er unterstützt den Verantwortlichen im Rahmen des Zumutbaren bei der Erfüllung der Betroffenenrechte (Art. 12 bis 23 DSGVO), bei Datenschutz-Folgenabschätzungen und vorherigen Konsultationen (Art. 35, 36 DSGVO) sowie bei den Pflichten nach Art. 32 bis 34 DSGVO. Auskunft, Berichtigung, Export und Löschung kann der Verantwortliche weitgehend selbst in der Suite vornehmen.',
                '(5) Wenden sich Betroffene unmittelbar an den Auftragsverarbeiter, leitet er das Anliegen unverzüglich an den Verantwortlichen weiter.',
                '(6) Ein Datenschutzbeauftragter ist beim Auftragsverarbeiter derzeit nicht zu benennen. Ansprechpartner für den Datenschutz ist der Anbieter unter den in den Vertragsparteien genannten Kontaktdaten.',
            ],
            '§ 4 Verletzungen des Schutzes personenbezogener Daten' => [
                '(1) Der Auftragsverarbeiter meldet dem Verantwortlichen eine ihm bekannt gewordene Verletzung des Schutzes personenbezogener Daten unverzüglich, möglichst innerhalb von 48 Stunden, per E-Mail an den Administrator der Organisation.',
                '(2) Die Meldung enthält, soweit bekannt, die Art der Verletzung, die Kategorien und ungefähre Zahl der Betroffenen und Datensätze, die wahrscheinlichen Folgen sowie die ergriffenen und vorgeschlagenen Maßnahmen. Informationen können schrittweise nachgereicht werden.',
                '(3) Die Meldung an die Aufsichtsbehörde und die Benachrichtigung der Betroffenen obliegen dem Verantwortlichen; der Auftragsverarbeiter unterstützt ihn dabei.',
            ],
            '§ 5 Unterauftragsverarbeiter' => [
                '(1) Der Verantwortliche erteilt die allgemeine Genehmigung zum Einsatz weiterer Auftragsverarbeiter (Unterauftragsverarbeiter). Bei Vertragsschluss sind die in Anlage 3 genannten Unterauftragsverarbeiter genehmigt.',
                '(2) Der Auftragsverarbeiter informiert den Verantwortlichen mindestens vier Wochen vorab in Textform über jede beabsichtigte Hinzuziehung oder Ersetzung. Der Verantwortliche kann innerhalb dieser Frist aus wichtigem datenschutzrechtlichem Grund widersprechen. Können sich die Parteien nicht einigen, darf der Verantwortliche den Hauptvertrag zum Zeitpunkt der Änderung kündigen.',
                '(3) Der Auftragsverarbeiter erlegt jedem Unterauftragsverarbeiter vertraglich dieselben Datenschutzpflichten auf, die in dieser Vereinbarung festgelegt sind (Art. 28 Abs. 4 DSGVO), und haftet für dessen Einhaltung.',
                '(4) Keine Unterauftragsverhältnisse sind Nebenleistungen wie Telekommunikation, Post- und Transportdienste oder die Wartung der Hardware durch den Rechenzentrumsbetreiber, soweit dabei kein Zugriff auf die Daten vorgesehen ist.',
                '(5) KI-Anbieter mit eigenem Zugang des Kunden: Hinterlegt der Verantwortliche in der Suite einen eigenen Zugang (API-Schlüssel) zu einem KI-Anbieter, etwa Amazon Bedrock oder Mistral AI, besteht das Vertragsverhältnis unmittelbar zwischen dem Verantwortlichen und diesem Anbieter. Der KI-Anbieter ist dann Auftragsverarbeiter des Verantwortlichen und kein Unterauftragsverarbeiter des Anbieters; der Abschluss eines Auftragsverarbeitungsvertrags mit ihm, die Wahl der Region und des Tarifs liegen beim Verantwortlichen. Der Auftragsverarbeiter übermittelt die Anfragen nur auf Weisung nach § 2 Abs. 3 und speichert den Zugang verschlüsselt.',
            ],
            '§ 6 Ort der Verarbeitung und Drittländer' => [
                '(1) Die Daten werden ausschließlich in der Europäischen Union bzw. im Europäischen Wirtschaftsraum verarbeitet; Hosting und Datenbank befinden sich in Rechenzentren der Hetzner Online GmbH in Deutschland.',
                '(2) Eine Übermittlung in ein Drittland erfolgt nur, wenn die Voraussetzungen der Art. 44 ff. DSGVO erfüllt sind. Soweit ein Unterauftragsverarbeiter einer Muttergesellschaft in einem Drittland angehört (Amazon Web Services), ist die Verarbeitung vertraglich auf die gewählte EU-Region beschränkt; ergänzend gelten die EU-Standardvertragsklauseln bzw. die Zertifizierung nach dem EU-US Data Privacy Framework.',
            ],
            '§ 7 Nachweise und Kontrollen' => [
                '(1) Der Auftragsverarbeiter weist die Einhaltung seiner Pflichten auf Anfrage in geeigneter Weise nach, vorrangig durch Selbstauskünfte, diese Vereinbarung samt Anlagen und Zertifikate seiner Unterauftragsverarbeiter (z. B. ISO/IEC 27001).',
                '(2) Darüber hinaus kann der Verantwortliche nach rechtzeitiger Anmeldung, in der Regel mit vier Wochen Vorlauf, während der üblichen Geschäftszeiten und ohne Störung des Betriebs Kontrollen durchführen oder durch einen zur Verschwiegenheit verpflichteten Prüfer durchführen lassen. Kontrollen in den Rechenzentren richten sich nach den Bedingungen der Unterauftragsverarbeiter. Der Aufwand für Kontrollen, die über eine jährliche Prüfung hinausgehen, kann angemessen berechnet werden.',
            ],
            '§ 8 Pflichten des Verantwortlichen' => [
                '(1) Der Verantwortliche informiert den Auftragsverarbeiter unverzüglich, wenn er Fehler oder Unregelmäßigkeiten bei der Verarbeitung feststellt.',
                '(2) Besondere Kategorien personenbezogener Daten (Art. 9 DSGVO) sowie Daten über strafrechtliche Verurteilungen (Art. 10 DSGVO) sind für die Verarbeitung in der Suite nicht vorgesehen. Der Verantwortliche gibt solche Daten insbesondere nicht in Anfragen an KI-Modelle ein.',
                '(3) Der Verantwortliche verwaltet die Zugänge seiner Benutzer, vergibt Rollen nach dem Erforderlichkeitsprinzip und sichert seine Daten über die Exportfunktion.',
            ],
            '§ 9 Haftung' => [
                'Für die Haftung gegenüber Betroffenen gilt Art. 82 DSGVO. Im Verhältnis der Parteien zueinander gelten die Haftungsregeln des Hauptvertrags, soweit nicht zwingend etwas anderes bestimmt ist.',
            ],
            '§ 10 Rückgabe und Löschung' => [
                '(1) Der Verantwortliche kann seine Daten während der Vertragslaufzeit jederzeit über die Exportfunktion abrufen.',
                '(2) Nach Ende des Hauptvertrags bleiben die Daten 30 Tage für den Export gespeichert. Danach löscht der Auftragsverarbeiter sie einschließlich der Benutzerkonten und des Datenschlüssels der Organisation, soweit nicht eine Pflicht zur Speicherung nach Unionsrecht oder dem Recht eines Mitgliedstaats besteht. Auf Anfrage bestätigt er die Löschung in Textform. Abweichend davon darf er die Daten eines abgelaufenen kostenlosen Testzeitraums ohne gebuchte Pakete ohne weitere Frist löschen.',
                '(3) Kopien in Datensicherungen werden im regulären Sicherungsturnus überschrieben. Da der Datenschlüssel der Organisation mit gelöscht wird, sind verschlüsselte Inhalte in diesen Sicherungen nicht mehr lesbar.',
            ],
            '§ 11 Schlussbestimmungen' => [
                '(1) Im Fall von Widersprüchen geht diese Vereinbarung in Fragen des Datenschutzes dem Hauptvertrag und den AGB vor.',
                '(2) Änderungen und Ergänzungen dieser Vereinbarung bedürfen der Textform. Für Änderungen durch den Anbieter gilt § 16 der AGB entsprechend.',
                '(3) Sollten einzelne Bestimmungen unwirksam sein, bleibt die Wirksamkeit der übrigen unberührt. Es gilt das Recht der Bundesrepublik Deutschland.',
            ],
            'Anlage 1 – Gegenstand, Zweck, Daten und Betroffene' => [
                'Art und Zweck der Verarbeitung: Bereitstellung der KI Business Suite als webbasierte Software zur Verwaltung von Kontakten, Kundenbeziehungen (CRM), Rechnungen, Finanzbuchhaltung, Projekten und agilen Projekten sowie eines KI-Assistenten; dazu Speichern, Abrufen, Ändern, Auswerten, Exportieren, Übermitteln (nur auf Weisung, etwa an einen KI-Anbieter) und Löschen.',
                '## Kategorien personenbezogener Daten:',
                '• Kontakt- und Stammdaten: Name, Firma, Funktion, Anschrift, E-Mail-Adresse, Telefonnummern, Website',
                '• Vertrags-, Vorgangs- und Kommunikationsdaten: CRM-Vorgänge, Notizen, Angebote, Aufgaben',
                '• Rechnungs- und Buchhaltungsdaten: Rechnungen, Buchungen, Beträge, Steuerangaben, Bankverbindungen',
                '• Projektdaten: Projekte, Aufgaben, Zuständigkeiten, Zeitangaben',
                '• Benutzerdaten: Name, E-Mail-Adresse, Benutzername, Passwort-Hash, Rolle, Profilbild, Anmeldezeitpunkte',
                '• Inhalte von Anfragen an den KI-Assistenten und dessen Antworten',
                '• Firmenpostfächer der Benutzer (nur wenn eingerichtet): Mailadresse und verschlüsselt gespeicherte Zugangsdaten, Funktion und Telefon für die Signatur sowie die Inhalte der E-Mails im Postfach des jeweiligen Benutzers. Die Suite speichert das Postfach nicht, sondern ruft Mails bei Bedarf ab, zeigt sie in der App Kommunikation an und versendet von dort; dasselbe gilt für das Postfach der Organisation, wenn dafür ein Eingangsserver hinterlegt ist, für Administratoren und freigegebene Benutzer. Beim KI-Entwurf gehen die beantwortete Mail und die Eingaben des Benutzers an das KI-Modell der Organisation. Auf Weisung des Benutzers sucht und liest zudem der KI-Assistent darin (Baustein „Postfächer“), dabei gehen gelesene Mailinhalte an das gewählte KI-Modell. Gesendet oder in den Papierkorb verschoben wird nur nach Freigabe. Zitate aus Mails können im Verlauf des KI-Assistenten gespeichert werden',
                '• technische Daten: IP-Adressen und Zeitpunkte in Server-Protokollen, Sitzungs-Cookies',
                'Kategorien betroffener Personen: Beschäftigte und Beauftragte des Verantwortlichen (Benutzer), Kunden, Interessenten, Lieferanten, Geschäftspartner und deren Ansprechpartner sowie sonstige Personen, deren Daten der Verantwortliche in der Suite erfasst, sowie Absender, Empfänger und in E-Mails genannte Personen der Firmenpostfächer.',
            ],
            'Anlage 2 – Technische und organisatorische Maßnahmen (Art. 32 DSGVO)' => [
                '## Vertraulichkeit',
                '• Zutritt und physische Sicherheit: Betrieb ausschließlich in Rechenzentren der Hetzner Online GmbH in Deutschland mit Zutrittskontrolle, Videoüberwachung und Zertifizierung nach ISO/IEC 27001.',
                '• Zugang: Anmeldung nur mit Organisations-ID, Benutzername und Passwort; Passwortregeln mit Mindestlänge; Speicherung der Passwörter nur als Hash (Argon2id); Captcha bei Registrierung; Abmeldung nach Leerlauf; geschützte Sitzungs-Cookies.',
                '• Zugriff: Rollenkonzept (Administrator, Benutzer) je Organisation; Server-Zugang des Betreibers nur über verschlüsselte, persönliche Zugänge; Konfigurations-, Bibliotheks- und Datenverzeichnisse sind über den Webserver nicht abrufbar.',
                '• Trennung: Mandantentrennung – alle Daten sind einer Organisation zugeordnet und nur für deren Benutzer zugänglich; getrennte Test- und Produktivdatenbanken.',
                '• Verschlüsselung: Übertragung ausschließlich über TLS (HTTPS); schutzbedürftige Inhalte werden auf Feldebene mit AES-256-GCM verschlüsselt, mit einem eigenen Datenschlüssel je Organisation, der seinerseits mit einem außerhalb der Datenbank gehaltenen Hauptschlüssel verschlüsselt ist; API-Schlüssel für KI-Anbieter werden verschlüsselt gespeichert.',
                '## Integrität',
                '• Schutz vor Manipulation: authentifizierte Verschlüsselung, Schutz gegen Cross-Site-Request-Forgery bei allen Formularen, Prüfung von Eingaben und Uploads, Sicherheits-Header.',
                '• Eingabekontrolle: Zeitstempel und Zuordnung von Datensätzen zu Benutzern; Fehlerprotokoll ohne Inhaltsdaten.',
                '## Verfügbarkeit und Belastbarkeit',
                '• Regelmäßige Datensicherung von Datenbank und Dateien, getrennte Aufbewahrung des Hauptschlüssels; redundante Stromversorgung, Klimatisierung und Netzanbindung im Rechenzentrum.',
                '• Exportfunktion für den Verantwortlichen; zeitnahes Einspielen von Sicherheitsaktualisierungen.',
                '## Verfahren zur regelmäßigen Überprüfung',
                '• Automatisierte Tests vor jeder Veröffentlichung, Überprüfung der Maßnahmen bei wesentlichen Änderungen und mindestens jährlich; Datenschutz durch Technikgestaltung und datenschutzfreundliche Voreinstellungen (z. B. KI-Modelle nur nach ausdrücklicher Auswahl, Verarbeitung nur in der EU).',
            ],
            'Anlage 3 – Unterauftragsverarbeiter' => [
                '## 1. Hetzner Online GmbH, Industriestr. 25, 91710 Gunzenhausen, Deutschland',
                '• Leistung: Hosting von Webserver und Datenbank, Rechenzentrumsbetrieb, Datensicherung',
                '• Ort der Verarbeitung: Deutschland (Rechenzentren Nürnberg und Falkenstein)',
                '• Grundlage: Auftragsverarbeitungsvertrag nach Art. 28 DSGVO mit Hetzner; Zertifizierung nach ISO/IEC 27001',
                '## 2. Amazon Web Services EMEA SARL, 38 Avenue John F. Kennedy, L-1855 Luxemburg (Amazon Bedrock)',
                '• Leistung: Ausführung der KI-Modelle „Claude“ von Anthropic über Amazon Bedrock für den KI-Assistenten',
                '• Ort der Verarbeitung: ausschließlich die gewählte EU-Region ' . $regionen . '; keine regionsübergreifende Weiterleitung',
                '• Grundlage: AWS-Auftragsverarbeitungsbedingungen (Data Processing Addendum) samt EU-Standardvertragsklauseln; nach Angaben von AWS werden Eingaben und Ausgaben nicht gespeichert, nicht zum Training von Modellen verwendet und nicht an den Modellanbieter Anthropic weitergegeben',
                '• Nur Unterauftragsverarbeiter, soweit der Anbieter den Zugang zu Amazon Bedrock selbst bereitstellt; sonst gilt § 5 Abs. 5',
                '## 3. Mistral AI SAS, Paris, Frankreich',
                '• Leistung: Ausführung von KI-Modellen von Mistral AI für den KI-Assistenten',
                '• Ort der Verarbeitung: EU-Endpunkt (api.eu.mistral.ai), Verarbeitung in der EU',
                '• Grundlage: Auftragsverarbeitungsvereinbarung (Data Processing Agreement) von Mistral AI; Nutzung nur mit kostenpflichtigem Tarif, bei dem Eingaben nicht zum Training verwendet werden; die von Mistral AI eingesetzten weiteren Unterauftragsverarbeiter ergeben sich aus deren jeweils aktueller Liste',
                '• Nur Unterauftragsverarbeiter, soweit der Anbieter den Zugang zu Mistral AI selbst bereitstellt; sonst gilt § 5 Abs. 5',
                'Weitere in der Suite auswählbare KI-Anbieter (z. B. IONOS, STACKIT, Scaleway, OVHcloud oder ein eigener Server) werden ausschließlich mit eigenem Zugang des Verantwortlichen genutzt; für sie gilt § 5 Abs. 5.',
            ],
        ];
    }

    /** Das PDF als Zeichenkette. */
    public static function pdf(): string
    {
        return RechtsPdf::erzeugen('Auftragsverarbeitungsvereinbarung', 'Auftragsverarbeitungsvereinbarung',
            'nach Art. 28 DSGVO zur Nutzung der KI Business Suite', self::STAND, 'AVV KI Business Suite', self::abschnitte());
    }
}
