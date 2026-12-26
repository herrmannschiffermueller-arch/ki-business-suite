<?php
declare(strict_types=1);

/**
 * Auftragsverarbeitungsvereinbarung (AVV) nach Art. 28 DSGVO zur KI Business Suite, mit Anlagen
 * (1 Gegenstand und Daten, 2 technische und organisatorische Maßnahmen, 3 Unterauftragsverarbeiter).
 *
 * Die Datei AVV-KBS-2026.pdf im Wurzelverzeichnis wird hieraus erzeugt: php bin/agb-pdf.php (zusammen mit den AGB).
 * Sie ist Bestandteil des Vertrags (§ 13 AGB) und wird mit der Zustimmung bei der Registrierung abgeschlossen.
 * KI-Anbieter: Nutzt der Kunde eigene Zugänge (heutiger Stand, siehe KiAnbieter), ist Amazon Bedrock
 * sein eigener Auftragsverarbeiter; stellt der Anbieter die Zugänge, sind sie Unterauftragsverarbeiter (Anlage 3).
 * Dienste, die der Kunde selbst einschaltet oder verbindet (§ 5 Abs. 6 und 7), sind keine Unterauftragsverarbeiter: Kommt
 * ein Dienst hinzu (AgentBausteine::LISTE), gehört er in § 5 Abs. 6 und in Anlage 1.
 */
final class Avv
{
    public const DATEI = 'AVV-KBS-2026.pdf';
    public const STAND = '25. Dezember 2026';

    /** Tag der Unterschrift des Anbieters (fest, damit er beim Neuerzeugen des PDFs nicht mitwandert). */
    public const UNTERSCHRIEBEN_AM = '18. Dezember 2026';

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
                '(3) Weisungen sind der Hauptvertrag, diese Vereinbarung sowie die Bedienung der Suite durch die Benutzer des Verantwortlichen. Nutzt ein Benutzer eine Funktion mit KI-Modell – etwa den KI-Assistenten, den E-Mail-Entwurf, die Texte im Marketing, die Unterstützung im Einkauf (Anfragen, Ausschreibungen, Bestellungen, Auslesen von Eingangsrechnungen, Einschätzungen zu Lieferanten, Verträgen und Ausgaben), den KI-Kommentar im Controlling, die Texterkennung der Wissensdatenbank, das Einlesen von Mitglieder- und Mitarbeiterlisten aus PDF, Fotos oder Dateien ohne Tabelle, das Beschriften von Archivdateien mit Schlagwörtern und Beschreibung oder Workflows mit KI-Schritt –, ist dies die Weisung, die dafür erforderlichen Daten an den KI-Anbieter zu übermitteln. Bei Abläufen, die ohne einzelne Anfrage laufen, etwa der automatischen Texterkennung oder der Prüfung von Web-Anfragen (Marketing), liegt die Weisung darin, dass ein Administrator sie einschaltet. Bei den Web-Anfragen umfasst sie auch, eine erkannte Anfrage ohne weitere Rückfrage als Kontakt und Verkaufschance anzulegen und dem Anfragenden sowie der zuständigen Person eine E-Mail zu senden. Richtet ein Administrator oder Benutzer die Verbindung zu einem Dienst nach § 5 Abs. 6 ein oder schaltet ein Administrator die Websuche ein, ist dies samt der anschließenden Nutzung durch die Benutzer die Weisung, die dafür erforderlichen Daten an diesen Dienst zu übermitteln und dort abzurufen. Weitere Weisungen erteilt der Verantwortliche in Textform.',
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
                '(5) KI-Anbieter mit eigenem Zugang des Kunden: Hinterlegt der Verantwortliche in der Suite einen eigenen Zugang (API-Schlüssel) zu einem KI-Anbieter, etwa Amazon Bedrock, Mistral AI, Anthropic oder OpenAI, besteht das Vertragsverhältnis unmittelbar zwischen dem Verantwortlichen und diesem Anbieter. Der KI-Anbieter ist dann Auftragsverarbeiter des Verantwortlichen und kein Unterauftragsverarbeiter des Anbieters; der Abschluss eines Auftragsverarbeitungsvertrags mit ihm, die Wahl der Region und des Tarifs liegen beim Verantwortlichen. Der Auftragsverarbeiter übermittelt die Anfragen nur auf Weisung nach § 2 Abs. 3 und speichert den Zugang verschlüsselt.',
                '(6) Dienste mit eigenem Zugang des Kunden: Der KI-Assistent und die Konnektoren lassen sich mit Gmail und Google-Diensten (Kalender, Meet, Drive, Docs, Sheets, Slides, Aufgaben, Kontakte, Formulare), Microsoft 365 (Teams, Outlook, OneDrive), Slack, Zoom, LinkedIn und ElevenLabs verbinden. Geschäftsbriefe lassen sich außerdem über die Briefdienste LetterXpress und Pingen (Sitz in der Schweiz) drucken und per Post verschicken; dabei erhält der gewählte Dienst den vollständigen Brief samt Anschrift. Der Verantwortliche nutzt dafür seine eigenen Konten, Apps oder Schlüssel; das Vertragsverhältnis besteht unmittelbar zwischen ihm und dem jeweiligen Dienst. Die Dienste sind keine Unterauftragsverarbeiter des Auftragsverarbeiters. Den Abschluss erforderlicher Verträge, etwa zur Auftragsverarbeitung, und die Prüfung, ob er die Dienste einsetzen darf, übernimmt der Verantwortliche. Zugangsdaten und Token speichert der Auftragsverarbeiter verschlüsselt.',
                '(7) Websuche: Schaltet ein Administrator des Verantwortlichen die Websuche ein, ruft der Server des Auftragsverarbeiters die Suchmaschine DuckDuckGo (Duck Duck Go, Inc., USA) und öffentliche Webseiten ab. Dabei gehen die Suchbegriffe, die das KI-Modell aus der Anfrage des Benutzers bildet, bzw. die Adressen der Seiten an deren Betreiber; diese sehen die IP-Adresse des Servers, nicht die des Benutzers. Die Suite weist das KI-Modell an, keine persönlichen oder vertraulichen Daten in Suchbegriffe zu schreiben, ausschließen lässt sich das nicht. DuckDuckGo und die Betreiber der Webseiten sind eigenständige Empfänger und keine Unterauftragsverarbeiter; ein Auftragsverarbeitungsvertrag mit ihnen besteht nicht. Arbeitet der KI-Assistent mit Claude direkt bei Anthropic (§ 5 Abs. 5), sucht anstelle von DuckDuckGo die Websuche von Anthropic (Anthropic, PBC, USA) im Rahmen des eigenen Zugangs des Verantwortlichen; öffentliche Webseiten kann weiterhin auch der Server des Auftragsverarbeiters abrufen. Ohne Einschalten findet keine Websuche statt; ein Administrator kann sie jederzeit ausschalten.',
            ],
            '§ 6 Ort der Verarbeitung und Drittländer' => [
                '(1) Der Auftragsverarbeiter und seine Unterauftragsverarbeiter verarbeiten die Daten in der Europäischen Union bzw. im Europäischen Wirtschaftsraum; ausgenommen sind die vom Verantwortlichen veranlassten Übermittlungen nach § 5 Abs. 5 bis 7. Hosting und Datenbank befinden sich in Rechenzentren der Hetzner Online GmbH in Deutschland.',
                '(2) Eine Übermittlung in ein Drittland erfolgt nur, wenn die Voraussetzungen der Art. 44 ff. DSGVO erfüllt sind. Soweit ein Unterauftragsverarbeiter einer Muttergesellschaft in einem Drittland angehört (Amazon Web Services), ist die Verarbeitung vertraglich auf die gewählte EU-Region beschränkt; ergänzend gelten die EU-Standardvertragsklauseln bzw. die Zertifizierung nach dem EU-US Data Privacy Framework.',
                '(3) KI-Anbieter mit eigenem Zugang des Verantwortlichen nach § 5 Abs. 5 (etwa Claude direkt bei Anthropic, die GPT-Modelle direkt bei OpenAI oder die Bildmodelle von Stability AI über Amazon Bedrock in der Region Oregon, USA), die Dienste nach § 5 Abs. 6 und die Websuche nach § 5 Abs. 7 können Daten in Drittländern verarbeiten, insbesondere in den USA. Der Verantwortliche setzt sie nur ein, wenn er zuvor geprüft hat, dass die Voraussetzungen der Art. 44 ff. DSGVO erfüllt sind.',
            ],
            '§ 7 Nachweise und Kontrollen' => [
                '(1) Der Auftragsverarbeiter weist die Einhaltung seiner Pflichten auf Anfrage in geeigneter Weise nach, vorrangig durch Selbstauskünfte, diese Vereinbarung samt Anlagen und Zertifikate seiner Unterauftragsverarbeiter (z. B. ISO/IEC 27001).',
                '(2) Darüber hinaus kann der Verantwortliche nach rechtzeitiger Anmeldung, in der Regel mit vier Wochen Vorlauf, während der üblichen Geschäftszeiten und ohne Störung des Betriebs Kontrollen durchführen oder durch einen zur Verschwiegenheit verpflichteten Prüfer durchführen lassen. Kontrollen in den Rechenzentren richten sich nach den Bedingungen der Unterauftragsverarbeiter. Der Aufwand für Kontrollen, die über eine jährliche Prüfung hinausgehen, kann angemessen berechnet werden.',
            ],
            '§ 8 Pflichten des Verantwortlichen' => [
                '(1) Der Verantwortliche informiert den Auftragsverarbeiter unverzüglich, wenn er Fehler oder Unregelmäßigkeiten bei der Verarbeitung feststellt.',
                '(2) Besondere Kategorien personenbezogener Daten (Art. 9 DSGVO) sind nur vorgesehen, soweit sie in der App Personal für das Beschäftigungsverhältnis anfallen: Krankheitszeiten ohne Angabe einer Diagnose, in den Lohnsteuerbeträgen enthaltene Kirchensteuer und Bescheinigungen in den Personaldokumenten. Der Verantwortliche stellt die Rechtsgrundlage dafür sicher (insbesondere Art. 9 Abs. 2 lit. b DSGVO), trägt keine Diagnosen in Freitextfelder ein und gewährt den Zugriff auf die App nur, soweit er erforderlich ist. Alle übrigen Daten nach Art. 9 sowie Daten über strafrechtliche Verurteilungen (Art. 10 DSGVO) sind für die Verarbeitung in der Suite nicht vorgesehen. Daten nach Art. 9 und 10 gibt der Verantwortliche nicht in Anfragen oder Funktionen mit KI-Modell ein.',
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
                'Art und Zweck der Verarbeitung: Bereitstellung der KI Business Suite als webbasierte Software zur Verwaltung von Kontakten, Kundenbeziehungen (CRM), Marketing, Rechnungen, Finanzbuchhaltung, Einkauf, Controlling, Projekten und agilen Projekten, Fahrtenbuch, Reisekosten, Personal, Mitgliedern, Archiv und Wissensdatenbank mit E-Mail-Kommunikation, Workflows, Werkzeugen wie Notizblock und To-Do-Liste und einem KI-Assistenten; dazu Speichern, Abrufen, Ändern, Auswerten, Exportieren, Übermitteln (nur auf Weisung, etwa an einen KI-Anbieter oder einen Dienst nach § 5 Abs. 6 und 7) und Löschen.',
                '## Kategorien personenbezogener Daten:',
                '• Kontakt- und Stammdaten: Name, Firma, Funktion, Anschrift, E-Mail-Adresse, Telefonnummern, Website',
                '• Vertrags-, Vorgangs- und Kommunikationsdaten: CRM-Vorgänge, Notizen, Angebote, Aufgaben',
                '• Rechnungs- und Buchhaltungsdaten: Rechnungen, Buchungen, Beträge, Steuerangaben, Bankverbindungen',
                '• Projektdaten: Projekte, Aufgaben, Zuständigkeiten, Zeitangaben',
                '• Personaldaten (App Personal): Personalnummer, Name, Geburtsdatum, Kontaktdaten, Bankverbindung, Position, Abteilung, Vertrags- und Arbeitszeitdaten, Gehalt, Lohnabrechnungen mit Steuern und Sozialversicherung, Urlaub und Abwesenheiten einschließlich Krankheit, Personaldokumente',
                '• Mitgliederdaten (Vereine): Mitgliedsnummer, Name, Anrede, Geburtsdatum, Kontaktdaten, Mitgliedsart, Ein- und Austritt, Beiträge, Bankverbindung und SEPA-Mandat',
                '• Fahrtenbuchdaten: Fahrer, Fahrzeuge, Fahrten mit Datum, Start, Ziel, Zweck und Geschäftspartner',
                '• Reisekostendaten: reisende Person (auch ohne eigenes Benutzerkonto), Anlass, Ziel, Zeiten, gestellte Mahlzeiten, Kosten mit Belegen, Bankverbindung für die Erstattung, Zuordnung zu Kunde und Projekt, Freigabe und Zahlungsvermerk. Beim Auslesen eines Belegs auf Weisung des Benutzers geht der Beleg an das KI-Modell der Organisation',
                '• Marketingdaten: Empfänger mit Name und E-Mail-Adresse, Texte, Zeitpunkte von Versand, Antwort und – bei Kampagnen mit Tracking – erster Öffnung, Sperrliste',
                '• Einkaufsdaten: Lieferanten und Ansprechpartner, Bewertungen, Anfragen, Angebote, Ausschreibungen und Bieter, Bestellungen, Wareneingänge, Eingangsrechnungen mit Belegen, Verträge',
                '• Dokumente und Inhalte: Archiv, Wissensdatenbank, Notizen mit Anhängen, To-dos, Workflow-Protokolle und Auswertungen im Controlling',
                '• Benutzerdaten: Name, E-Mail-Adresse, Benutzername, Passwort-Hash, Rolle, Profilbild, Anmeldezeitpunkte',
                '• Inhalte von Anfragen an den KI-Assistenten und dessen Antworten',
                '• Firmenpostfächer der Benutzer (nur wenn eingerichtet): Mailadresse und verschlüsselt gespeicherte Zugangsdaten, Funktion und Telefon für die Signatur sowie die Inhalte der E-Mails im Postfach des jeweiligen Benutzers. Die Suite speichert das Postfach nicht, sondern ruft Mails bei Bedarf ab, zeigt sie in der App Kommunikation an und versendet von dort; dasselbe gilt für das Postfach der Organisation, wenn dafür ein Eingangsserver hinterlegt ist, für Administratoren und freigegebene Benutzer. Beim KI-Entwurf gehen die beantwortete Mail und die Eingaben des Benutzers an das KI-Modell der Organisation. Auf Weisung des Benutzers sucht und liest zudem der KI-Assistent darin (im eigenen Firmenpostfach der Benutzer nur, wenn ein Administrator dies eingeschaltet hat), dabei gehen gelesene Mailinhalte an das gewählte KI-Modell. Gesendet oder in den Papierkorb verschoben wird nur nach Freigabe. Zitate aus Mails können im Verlauf des KI-Assistenten gespeichert werden',
                '• Web-Anfragen (nur wenn eingeschaltet): Die Suite prüft neue E-Mails im gewählten Postfach automatisch. Mails, in denen die Domain der Webseite und eines der Stichwörter vorkommen, gehen an das KI-Modell der Organisation. Von ihnen werden Absender, Betreff, ein Auszug der Mail sowie Name, Firma, E-Mail-Adresse und Anliegen der anfragenden Person gespeichert. Nicht ins CRM übernommene Einträge werden nach 90 Tagen gelöscht, bei übernommenen wird der Auszug geleert und im CRM geführt',
                '• Daten aus verbundenen Diensten (nur wenn eingerichtet): Mails, Termine, Chat- und Kanalnachrichten, Dateien und Dokumente, Kontakte, Aufgaben, Formulare, Besprechungsangaben, Aufzeichnungen und Transkripte sowie Beiträge und Kommentare, die der KI-Assistent auf Anfrage liest und an das gewählte KI-Modell gibt; was der Benutzer freigibt, wird dort gesendet, angelegt, geändert oder gelöscht',
                '• Suchbegriffe und aufgerufene Webadressen der Websuche sowie Texte, die mit ElevenLabs vorgelesen werden (nur wenn eingeschaltet bzw. eingerichtet)',
                '• Zugangsdaten und Token der verbundenen Dienste, verschlüsselt gespeichert',
                '• Besondere Kategorien personenbezogener Daten nur in dem in § 8 Abs. 2 genannten Umfang',
                '• technische Daten: IP-Adressen und Zeitpunkte in Server-Protokollen, Sitzungs-Cookies',
                'Kategorien betroffener Personen: Beschäftigte (auch ohne eigenes Benutzerkonto) und Beauftragte des Verantwortlichen, Benutzer, Mitglieder, Fahrer, Reisende, Empfänger von Marketing-Mails, Bieter, Kunden, Interessenten, Lieferanten, Geschäftspartner und deren Ansprechpartner sowie sonstige Personen, deren Daten der Verantwortliche in der Suite erfasst, sowie Absender, Empfänger und in E-Mails genannte Personen der Firmenpostfächer und Personen, deren Daten in verbundenen Diensten vorkommen (etwa Teilnehmer von Chats und Besprechungen oder Verfasser von Kommentaren).',
            ],
            'Anlage 2 – Technische und organisatorische Maßnahmen (Art. 32 DSGVO)' => [
                '## Vertraulichkeit',
                '• Zutritt und physische Sicherheit: Betrieb ausschließlich in Rechenzentren der Hetzner Online GmbH in Deutschland mit Zutrittskontrolle, Videoüberwachung und Zertifizierung nach ISO/IEC 27001.',
                '• Zugang: Anmeldung nur mit Organisations-ID, Benutzername und Passwort; Passwortregeln mit Mindestlänge; Speicherung der Passwörter nur als Hash (Argon2id); Captcha bei Registrierung; Abmeldung nach Leerlauf; geschützte Sitzungs-Cookies.',
                '• Zugriff: Rollenkonzept (Administrator, Benutzer) je Organisation; Apps wie Personal lassen sich für einzelne Benutzer sperren; der KI-Assistent hat kein Werkzeug für die Apps Personal, Mitglieder, Fahrtenbuch und Reisekosten und hängt keine Personalunterlagen aus dem Archiv an E-Mails an; in der App Reisekosten sehen Benutzer nur ihre eigenen Abrechnungen, Administratoren alle der Organisation; Buchungen in der Finanzbuchhaltung nennen Nummer, Person, Ziel und Betrag und sind für Benutzer mit Zugang zur FIBU sichtbar; Belege werden verschlüsselt gespeichert; Server-Zugang des Betreibers nur über verschlüsselte, persönliche Zugänge; Konfigurations-, Bibliotheks- und Datenverzeichnisse sind über den Webserver nicht abrufbar.',
                '• Trennung: Mandantentrennung – alle Daten sind einer Organisation zugeordnet und nur für deren Benutzer zugänglich; getrennte Test- und Produktivdatenbanken.',
                '• Verschlüsselung: Übertragung ausschließlich über TLS (HTTPS); schutzbedürftige Inhalte werden auf Feldebene mit AES-256-GCM verschlüsselt, mit einem eigenen Datenschlüssel je Organisation, der seinerseits mit einem außerhalb der Datenbank gehaltenen Hauptschlüssel verschlüsselt ist; API-Schlüssel für KI-Anbieter sowie Zugangsdaten und Token verbundener Dienste werden verschlüsselt gespeichert.',
                '## Integrität',
                '• Schutz vor Manipulation: authentifizierte Verschlüsselung, Schutz gegen Cross-Site-Request-Forgery bei allen Formularen, Prüfung von Eingaben und Uploads, Sicherheits-Header.',
                '• Eingabekontrolle: Zeitstempel und Zuordnung von Datensätzen zu Benutzern; Fehlerprotokoll ohne Inhaltsdaten.',
                '## Verfügbarkeit und Belastbarkeit',
                '• Regelmäßige Datensicherung von Datenbank und Dateien, getrennte Aufbewahrung des Hauptschlüssels; redundante Stromversorgung, Klimatisierung und Netzanbindung im Rechenzentrum.',
                '• Exportfunktion für den Verantwortlichen; zeitnahes Einspielen von Sicherheitsaktualisierungen.',
                '## Verfahren zur regelmäßigen Überprüfung',
                '• Automatisierte Tests vor jeder Veröffentlichung, Überprüfung der Maßnahmen bei wesentlichen Änderungen und mindestens jährlich; Datenschutz durch Technikgestaltung und datenschutzfreundliche Voreinstellungen (z. B. KI-Modelle nur nach ausdrücklicher Auswahl; Websuche und Zugriff des KI-Assistenten auf die Firmenpostfächer der Benutzer ausgeschaltet; verbundene Dienste erst nach Einrichtung; Senden, Ändern und Löschen über den KI-Assistenten nur nach Freigabe; Verarbeitung durch den Anbieter und seine Unterauftragsverarbeiter nur in der EU).',
            ],
            'Anlage 3 – Unterauftragsverarbeiter' => [
                '## 1. Hetzner Online GmbH, Industriestr. 25, 91710 Gunzenhausen, Deutschland',
                '• Leistung: Hosting von Webserver und Datenbank, Rechenzentrumsbetrieb, Datensicherung',
                '• Ort der Verarbeitung: Deutschland (Rechenzentren Nürnberg und Falkenstein)',
                '• Grundlage: Auftragsverarbeitungsvertrag nach Art. 28 DSGVO mit Hetzner; Zertifizierung nach ISO/IEC 27001',
                '## 2. Amazon Web Services EMEA SARL, 38 Avenue John F. Kennedy, L-1855 Luxemburg (Amazon Bedrock)',
                '• Leistung: Ausführung von KI-Modellen über Amazon Bedrock für den KI-Assistenten',
                '• Ort der Verarbeitung: Claude-Modelle über das EU-Inferenzprofil von AWS, das die Anfragen innerhalb der EU auf die Regionen Frankfurt, Stockholm, Mailand, Spanien, Irland und Paris verteilen kann (keine Verarbeitung außerhalb der EU); offene Modelle ausschließlich in der gewählten EU-Region (' . $regionen . ')',
                '• Grundlage: AWS-Auftragsverarbeitungsbedingungen (Data Processing Addendum) samt EU-Standardvertragsklauseln; nach Angaben von AWS werden Eingaben und Ausgaben nicht gespeichert, nicht zum Training von Modellen verwendet und nicht an den jeweiligen Modellanbieter weitergegeben',
                '• Nur Unterauftragsverarbeiter, soweit der Anbieter den Zugang zu Amazon Bedrock selbst bereitstellt; sonst gilt § 5 Abs. 5',
                'Weitere in der Suite auswählbare KI-Anbieter (z. B. Anthropic, OpenAI, die Bildmodelle von Stability AI über Amazon Bedrock in der Region us-west-2 oder ein eigener Server) werden ausschließlich mit eigenem Zugang des Verantwortlichen genutzt; für sie gilt § 5 Abs. 5. Für verbundene Dienste und die Websuche gelten § 5 Abs. 6 und 7; sie sind keine Unterauftragsverarbeiter.',
            ],
        ];
    }

    /**
     * Unterschriftsblock des Auftragsverarbeiters. Ohne AVV_UNTERSCHRIFT der heutige Anbieter; sonst der Name aus
     * RECHNUNG_BETREIBER, mit eigenem Unterschriftsbild (samt Datum) nur, wenn die Datei vorhanden ist.
     *
     * @return array{ueberschrift:string, zeilen:string[], name:string, datum:string, bild:string}
     */
    public static function unterschrift(): array
    {
        // Das Unterschriftsbild des heutigen Anbieters liegt nicht im öffentlichen Repository.
        $eigenes = __DIR__ . '/signatur/herrmann-schiffermueller.png';
        $da = is_file($eigenes);
        $block = [
            'ueberschrift' => 'Unterschrift des Auftragsverarbeiters',
            'zeilen' => ['Für den Auftragsverarbeiter (Anbieter der KI Business Suite):'],
            'name' => 'Herrmann Schiffermüller',
            'datum' => $da ? self::UNTERSCHRIEBEN_AM : '',
            'bild' => $da ? $eigenes : '',
        ];
        if (!defined('AVV_UNTERSCHRIFT')) {
            return $block;
        }
        $datei = (string)AVV_UNTERSCHRIFT;
        $bild = $datei !== '' && is_file(KBS_WURZEL . '/' . $datei) ? KBS_WURZEL . '/' . $datei : '';
        return [
            'name' => RegistrierungsRechnung::betreiber()['name'],
            'datum' => $bild !== '' && defined('AVV_UNTERSCHRIEBEN_AM') ? (string)AVV_UNTERSCHRIEBEN_AM : '',
            'bild' => $bild,
        ] + $block;
    }

    /** Das PDF als Zeichenkette. */
    public static function pdf(): string
    {
        return RechtsPdf::erzeugen('Auftragsverarbeitungsvereinbarung', 'Auftragsverarbeitungsvereinbarung',
            'nach Art. 28 DSGVO zur Nutzung der KI Business Suite', self::STAND, 'AVV KI Business Suite', self::abschnitte(), self::unterschrift());
    }
}
