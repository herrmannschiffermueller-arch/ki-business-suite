<?php
declare(strict_types=1);

/**
 * Allgemeine Geschäftsbedingungen der KI Business Suite (SaaS auf einem Webserver von Hetzner).
 *
 * Die Datei AGB-KBS-2026.pdf im Wurzelverzeichnis wird hieraus erzeugt: php bin/agb-pdf.php
 * Die Registrierung verlangt die Zustimmung (Checkbox „agb“ in registrieren.php).
 * Anbieterangaben kommen aus RegistrierungsRechnung::betreiber() (RECHNUNG_BETREIBER in config.php).
 */
final class Agb
{
    public const DATEI = 'AGB-KBS-2026.pdf';
    public const STAND = '25. Dezember 2026';

    /**
     * Paragraphen: Überschrift => Absätze.
     *
     * @return array<string, string[]>
     */
    public static function paragraphen(): array
    {
        $tage = Apps::TEST_TAGE;
        $ziel = RegistrierungsRechnung::ZAHLUNGSZIEL_TAGE;
        $ust = Apps::UST_SATZ;
        $rabatt = AbrechnungPlan::RABATT_PROZENT;
        return [
            '§ 1 Geltungsbereich' => [
                '(1) Diese Allgemeinen Geschäftsbedingungen (AGB) gelten für alle Verträge über die Nutzung der webbasierten Software „KI Business Suite“ (im Folgenden „Suite“) zwischen dem Anbieter (siehe § 17) und der registrierenden Organisation (im Folgenden „Kunde“).',
                '(2) Das Angebot richtet sich ausschließlich an Unternehmer im Sinne des § 14 BGB, juristische Personen des öffentlichen Rechts, öffentlich-rechtliche Sondervermögen sowie Vereine und sonstige Organisationen, die die Suite für ihre geschäftliche oder satzungsgemäße Tätigkeit nutzen. Verbraucher im Sinne des § 13 BGB sind von der Nutzung ausgeschlossen.',
                '(3) Abweichende, entgegenstehende oder ergänzende Geschäftsbedingungen des Kunden werden nicht Vertragsbestandteil, auch wenn der Anbieter ihnen nicht ausdrücklich widerspricht.',
            ],
            '§ 2 Vertragsgegenstand' => [
                '(1) Der Anbieter stellt dem Kunden die Suite als Software as a Service (SaaS) über das Internet zur Nutzung im Webbrowser bereit. Eine Überlassung der Software zur Installation beim Kunden findet nicht statt.',
                '(2) Die Suite besteht aus der stets enthaltenen Übersicht mit Einstellungen, der Kommunikation (E-Mail und Konnektoren) und dem KI-Assistenten den Werkzeugen Taschenrechner, Notizblock und To-Do-Liste sowie aus Apps, die als Paket gebucht werden. Jede Organisation hat genau ein Paket, das sich nach ihrer Rechtsform richtet: Eingetragene Vereine erhalten das Paket Vereinsverwaltung (Mitglieder, FIBU, Archiv, Kontakte, Projekte, Rechnungen, Reisekosten, Personal, Finanzcontrolling, Projektcontrolling und Wissensdatenbank), alle anderen Organisationen das Paket „Komplettes Paket“ (Finanzbuchhaltung FIBU, Archiv, Rechnungen, Einkauf mit Lieferanten, Anfragen, Ausschreibungen, Bestellungen, Eingangsrechnungen, Verträgen und Ausgaben, CRM, Kontakte, Marketing, Projekte einschließlich agiler Projekte, Fahrtenbuch, Reisekosten, Personal, Finanz-, Vertriebs- und Projektcontrolling sowie Wissensdatenbank). Einzelne Apps sind weder gesondert buchbar noch abbestellbar. Der genaue Funktionsumfang ergibt sich aus der bei der Registrierung angezeigten Leistungsbeschreibung und Auswahl.',
                '(3) Die Suite und alle Kundendaten werden auf Servern der Hetzner Online GmbH, Industriestr. 25, 91710 Gunzenhausen, in Rechenzentren in Deutschland betrieben. Der Anbieter darf den Hosting-Dienstleister wechseln, sofern Datenschutz- und Sicherheitsniveau gleichwertig bleiben und die Daten in der Europäischen Union verarbeitet werden.',
                '(4) Der Anbieter entwickelt die Suite laufend weiter. Er darf Funktionen ändern, ergänzen oder durch gleichwertige ersetzen, soweit dies für den Kunden zumutbar ist und der vertraglich vereinbarte Kern des gebuchten Pakets erhalten bleibt.',
            ],
            '§ 3 Registrierung und Vertragsschluss' => [
                '(1) Mit dem Absenden des Registrierungsformulars gibt der Kunde ein verbindliches Angebot zum Abschluss eines Nutzungsvertrags über das angezeigte Paket bzw. den kostenlosen Testzeitraum ab. Voraussetzung ist die Zustimmung zu diesen AGB.',
                '(2) Der Vertrag kommt zustande, wenn der Anbieter die Organisation freischaltet; der Kunde erhält darüber eine E-Mail. Ein Anspruch auf Freischaltung besteht nicht.',
                '(3) Die registrierende Person versichert, zur Vertretung der Organisation berechtigt zu sein, und wird ihr erster Administrator. Die Angaben bei der Registrierung müssen vollständig und wahr sein und sind bei Änderungen in den Einstellungen zu aktualisieren.',
                '(4) Jede Organisation erhält eine Organisations-ID, die zusammen mit Benutzername und Passwort zur Anmeldung dient.',
            ],
            '§ 4 Kostenloser Testzeitraum' => [
                '(1) Wählt der Kunde bei der Registrierung den kostenlosen Testzeitraum, kann er alle Apps seines Pakets ' . $tage . ' Tage ab der Freischaltung unentgeltlich nutzen. Der Testzeitraum endet automatisch, ohne dass es einer Kündigung bedarf; Kosten entstehen nicht.',
                '(2) Nach Ablauf des Testzeitraums werden die Apps gesperrt, bis der Kunde das Paket kostenpflichtig bucht. Übersicht, Einstellungen und die erfassten Daten bleiben bis zur Löschung erhalten. Der Kunde sichert seine Daten während des Testzeitraums selbst über die Exportfunktion. Nach Ablauf des Testzeitraums kann der Anbieter die Organisation mit allen Daten ohne weitere Frist löschen, wenn kein Paket gebucht wurde.',
                '(3) Für die unentgeltliche Nutzung haftet der Anbieter nur für Vorsatz, grobe Fahrlässigkeit und arglistig verschwiegene Mängel sowie nach § 15 Abs. 1.',
            ],
            '§ 5 Leistungsumfang und Verfügbarkeit' => [
                '(1) Der Anbieter bemüht sich um eine Verfügbarkeit der Suite von 98 % im Jahresmittel am Übergabepunkt, dem Ausgang des Rechenzentrums ins Internet. Ausgenommen sind angekündigte Wartungsarbeiten, die nach Möglichkeit außerhalb der üblichen Geschäftszeiten stattfinden, sowie Störungen, die der Anbieter nicht zu vertreten hat, etwa höhere Gewalt, Störungen des Internets oder Angriffe Dritter.',
                '(2) Der Anbieter sichert die Daten der Suite regelmäßig. Die Sicherung dient der Wiederherstellung des Gesamtsystems und ersetzt keine eigene Datensicherung des Kunden (§ 6 Abs. 4).',
                '(3) Für die Internetverbindung, den Webbrowser und die Endgeräte des Kunden ist der Kunde selbst verantwortlich.',
            ],
            '§ 6 Pflichten des Kunden' => [
                '(1) Der Kunde hält Organisations-ID, Benutzernamen und Passwörter geheim und schützt sie vor dem Zugriff Dritter. Bei Verdacht auf Missbrauch ändert er die Passwörter unverzüglich und informiert den Anbieter.',
                '(2) Der Kunde legt Benutzer nur für Personen an, die für ihn tätig sind, und ist für deren Handeln in der Suite verantwortlich.',
                '(3) Der Kunde speichert und verarbeitet in der Suite nur Inhalte, zu deren Verarbeitung er berechtigt ist. Rechtswidrige Inhalte, Schadsoftware, automatisierte Massenabfragen sowie Versuche, Sicherheitsmechanismen zu umgehen oder die Suite übermäßig zu belasten, sind untersagt.',
                '(4) Der Kunde sichert seine Daten in angemessenen Abständen selbst, insbesondere über die Exportfunktion der Suite.',
                '(5) Verstößt der Kunde erheblich gegen diese Pflichten, darf der Anbieter den Zugang vorübergehend sperren, soweit dies zur Abwehr von Schäden erforderlich ist. Der Kunde wird darüber unverzüglich informiert.',
            ],
            '§ 7 KI-Funktionen und Fachinhalte' => [
                '(1) Der KI-Assistent und einzelne Apps, etwa Marketing, bieten Funktionen mit künstlicher Intelligenz. Deren Ergebnisse werden automatisiert erzeugt, können unvollständig oder fehlerhaft sein und sind vom Kunden vor jeder Verwendung zu prüfen.',
                '(2) Nutzt der Kunde ein externes KI-Modell, hinterlegt er dafür einen eigenen Zugang bei einem Anbieter seiner Wahl. Die Daten, die der Kunde an das Modell richtet, werden auf seine Veranlassung an diesen Anbieter übermittelt; für dessen Vertrag, Kosten und Datenverarbeitung ist der Kunde selbst verantwortlich. Hinterlegte Schlüssel werden verschlüsselt gespeichert.',
                '(3) Die Suite, insbesondere FIBU und Rechnungen, ist ein Werkzeug und ersetzt keine Steuer-, Rechts- oder Unternehmensberatung. Für die Richtigkeit der Buchungen, die Einhaltung steuer- und handelsrechtlicher Pflichten (einschließlich GoBD und Aufbewahrungsfristen) sowie für Meldungen an Behörden bleibt der Kunde verantwortlich.',
                '(4) Der Kunde kann die Suite mit Diensten Dritter verbinden, etwa Gmail und Google-Diensten, Microsoft 365, Slack, Zoom, LinkedIn und ElevenLabs sowie mit den Briefdiensten LetterXpress und Pingen (Sitz in der Schweiz), die Geschäftsbriefe drucken und per Post verschicken. Er nutzt dafür eigene Konten, Apps oder Schlüssel; für Vertrag, Kosten, Nutzungsbedingungen und Datenverarbeitung des jeweiligen Dienstes ist er selbst verantwortlich. Die Websuche des KI-Assistenten nutzt DuckDuckGo ohne eigenes Konto und ist erst verfügbar, wenn ein Administrator des Kunden sie einschaltet. Verfügbarkeit, Funktionen und Schnittstellen dieser Dienste kann der Anbieter nicht beeinflussen; fällt eine Schnittstelle weg oder ändert sie sich, darf er die betroffene Funktion anpassen oder einstellen. § 15 bleibt unberührt.',
            ],
            '§ 8 Preise und Zahlung' => [
                '(1) Es gelten die bei der Registrierung bzw. bei einer späteren Buchung angezeigten Preise des Pakets je Monat; der KI-Assistent ist ohne gesondertes Entgelt enthalten. Alle Preise verstehen sich netto zuzüglich der gesetzlichen Umsatzsteuer (derzeit ' . $ust . ' %).',
                '(2) Der Kunde wählt eine monatliche oder jährliche Zahlungsweise. Bei monatlicher Zahlungsweise wird das Entgelt je Kalendermonat am 1. im Voraus berechnet. Beginnt der Vertrag am 1. eines Monats, erhält der Kunde die erste Rechnung sofort; andernfalls ist der angebrochene erste Monat unentgeltlich und die erste Rechnung folgt am 1. des Folgemonats. Bei jährlicher Zahlungsweise wird das Entgelt für zwölf Monate im Voraus berechnet, erstmals bei Vertragsbeginn und danach an jedem Jahrestag; auf den Nettobetrag jeder Rechnung bei jährlicher Zahlungsweise gewährt der Anbieter einen Rabatt von ' . $rabatt . ' %. Vertragsbeginn ist der Tag der Freischaltung, nach einem Testzeitraum der Tag, an dem das Paket gebucht wird und der Testzeitraum damit endet.',
                '(3) Rechnungen sind innerhalb von ' . $ziel . ' Tagen ab Rechnungsdatum ohne Abzug auf das in der Rechnung genannte Konto zu zahlen. Der Kunde ist mit elektronischen Rechnungen (z. B. als PDF per E-Mail) einverstanden.',
                '(4) Gerät der Kunde mit der Zahlung in Verzug, darf der Anbieter nach erfolgloser Mahnung mit einer Frist von mindestens zehn Tagen das kostenpflichtige Paket bis zum Ausgleich sperren. Die Daten bleiben dabei erhalten. Weitergehende gesetzliche Ansprüche bleiben unberührt.',
                '(5) Beim Wechsel von monatlicher zu jährlicher Zahlungsweise beginnt am 1. des Folgemonats eine neue Laufzeit von zwölf Monaten; die Jahresrechnung wird an diesem Tag erstellt. Ein Wechsel von jährlicher zu monatlicher Zahlungsweise wird erst zum Ende der laufenden Laufzeit wirksam. Solange eine Kündigung läuft, lässt sich die Zahlungsweise nicht ändern; ein vorgemerkter Wechsel der Zahlungsweise entfällt dann.',
            ],
            '§ 9 Preisänderungen' => [
                '(1) Der Anbieter darf die Preise mit einer Ankündigungsfrist von mindestens sechs Wochen zum Beginn eines neuen Abrechnungszeitraums ändern. Die Ankündigung erfolgt in Textform, in der Regel per E-Mail an den Administrator.',
                '(2) Bei einer Preiserhöhung kann der Kunde den Vertrag zum Zeitpunkt des Wirksamwerdens der Erhöhung kündigen. Auf dieses Recht weist der Anbieter in der Ankündigung hin.',
            ],
            '§ 10 Laufzeit und Kündigung' => [
                '(1) Bei monatlicher Zahlungsweise läuft der Vertrag auf unbestimmte Zeit und kann von beiden Seiten mit einer Frist von 14 Tagen zum Ende eines Kalendermonats gekündigt werden.',
                '(2) Bei jährlicher Zahlungsweise beträgt die Laufzeit zwölf Monate ab Vertragsbeginn (§ 8 Abs. 2) bzw. ab Beginn der jährlichen Zahlung, wenn der Kunde zu ihr wechselt. Sie verlängert sich jeweils um weitere zwölf Monate, wenn sie nicht mit einer Frist von einem Monat zum Ende der Laufzeit gekündigt wird. Nach der ersten Laufzeit kann der Kunde den verlängerten Vertrag jederzeit mit einer Frist von einem Monat kündigen. Im Voraus berechnete Entgelte für volle Monate nach dem Vertragsende werden zum berechneten Preis anteilig durch eine Gutschrift erstattet; angebrochene Monate werden nicht erstattet. Ist die zugrunde liegende Rechnung noch offen, wird die Gutschrift mit ihr verrechnet und nur ein darüber hinausgehender Betrag ausgezahlt.',
                '(3) Das Recht zur außerordentlichen Kündigung aus wichtigem Grund bleibt unberührt. Ein wichtiger Grund liegt für den Anbieter insbesondere vor, wenn der Kunde mit der Zahlung von mehr als zwei Monatsentgelten in Verzug ist oder schwerwiegend gegen § 6 verstößt.',
                '(4) Kündigungen bedürfen der Textform (z. B. E-Mail).',
            ],
            '§ 11 Nutzungsrechte' => [
                '(1) Der Kunde erhält für die Dauer des Vertrags das nicht ausschließliche, nicht übertragbare Recht, die Apps des gebuchten Pakets und den KI-Assistenten für seine eigenen Zwecke durch seine Benutzer bestimmungsgemäß zu nutzen.',
                '(2) Alle Rechte an der Suite, ihrem Quellcode, ihrer Gestaltung und Dokumentation verbleiben beim Anbieter. Eine Vervielfältigung, Bearbeitung, Weitergabe an Dritte oder Untervermietung ist nicht gestattet.',
            ],
            '§ 12 Daten des Kunden, Export und Löschung' => [
                '(1) Die vom Kunden in die Suite eingegebenen Daten bleiben Eigentum des Kunden. Der Anbieter verwendet sie ausschließlich zur Erbringung der vertraglichen Leistungen.',
                '(2) Der Kunde kann seine Daten während der Vertragslaufzeit jederzeit über die Exportfunktion in gängigen Formaten herunterladen.',
                '(3) Nach Vertragsende bleiben die Daten 30 Tage gespeichert, damit der Kunde sie exportieren kann. Danach werden sie einschließlich der Benutzerkonten gelöscht, soweit keine gesetzlichen Aufbewahrungspflichten des Anbieters entgegenstehen. Für eigene Aufbewahrungspflichten muss der Kunde seine Daten vor der Löschung exportieren. Für einen abgelaufenen Testzeitraum ohne gebuchtes Paket gilt abweichend § 4 Abs. 2.',
            ],
            '§ 13 Datenschutz und Auftragsverarbeitung' => [
                '(1) Soweit der Kunde in der Suite personenbezogene Daten verarbeitet, ist er Verantwortlicher im Sinne der DSGVO; der Anbieter verarbeitet diese Daten als Auftragsverarbeiter ausschließlich nach Weisung des Kunden. Einzelheiten regelt die Auftragsverarbeitungsvereinbarung nach Art. 28 DSGVO („' . Avv::DATEI . '“), die Bestandteil des Vertrags ist und mit der Zustimmung zu diesen AGB bei der Registrierung abgeschlossen wird. In Datenschutzfragen geht sie diesen AGB vor.',
                '(2) Der Kunde stimmt dem Einsatz der in Anlage 3 der Auftragsverarbeitungsvereinbarung genannten Unterauftragsverarbeiter zu, insbesondere der Hetzner Online GmbH für Hosting und Rechenzentrumsbetrieb in Deutschland sowie – soweit der Anbieter KI-Modelle selbst bereitstellt – der Amazon Web Services EMEA SARL (Amazon Bedrock, EU-Region). Über einen Wechsel oder weitere Unterauftragsverarbeiter informiert der Anbieter vorab; der Kunde kann widersprechen. Dienste, die der Kunde selbst verbindet oder einschaltet (§ 7 Abs. 4), sind keine Unterauftragsverarbeiter.',
                '(3) Der Anbieter trifft angemessene technische und organisatorische Maßnahmen, unter anderem verschlüsselte Übertragung (TLS), Verschlüsselung besonders schutzbedürftiger Daten, Trennung der Daten je Organisation, Zugriffsbeschränkungen und regelmäßige Datensicherungen.',
                '(4) Die Daten der registrierenden Person und der Organisation verarbeitet der Anbieter zur Vertragsdurchführung und Abrechnung (Art. 6 Abs. 1 lit. b DSGVO).',
            ],
            '§ 14 Mängel' => [
                '(1) Der Anbieter erhält die Suite während der Vertragslaufzeit in einem zum vertragsgemäßen Gebrauch geeigneten Zustand. Der Kunde meldet Mängel unverzüglich und möglichst nachvollziehbar in Textform.',
                '(2) Der Anbieter beseitigt gemeldete Mängel in angemessener Frist, nach seiner Wahl auch durch Umgehungslösungen. Gelingt dies nicht, kann der Kunde das Entgelt angemessen mindern oder bei erheblichen Mängeln den Vertrag außerordentlich kündigen.',
                '(3) Die verschuldensunabhängige Haftung für bereits bei Vertragsschluss vorhandene Mängel (§ 536a Abs. 1 Alt. 1 BGB) ist ausgeschlossen.',
            ],
            '§ 15 Haftung' => [
                '(1) Der Anbieter haftet unbeschränkt bei Vorsatz und grober Fahrlässigkeit, für Schäden aus der Verletzung des Lebens, des Körpers oder der Gesundheit, nach dem Produkthaftungsgesetz sowie im Umfang einer übernommenen Garantie.',
                '(2) Bei leicht fahrlässiger Verletzung wesentlicher Vertragspflichten, deren Erfüllung die ordnungsgemäße Durchführung des Vertrags überhaupt erst ermöglicht und auf deren Einhaltung der Kunde regelmäßig vertrauen darf (Kardinalpflichten), ist die Haftung auf den vertragstypischen, vorhersehbaren Schaden begrenzt, höchstens auf die vom Kunden in den letzten zwölf Monaten vor dem Schadensereignis gezahlten Entgelte.',
                '(3) Im Übrigen ist die Haftung für leichte Fahrlässigkeit ausgeschlossen.',
                '(4) Für den Verlust von Daten haftet der Anbieter nur in Höhe des Aufwands, der bei regelmäßiger Datensicherung durch den Kunden (§ 6 Abs. 4) zur Wiederherstellung erforderlich gewesen wäre.',
                '(5) Die vorstehenden Beschränkungen gelten auch zugunsten der Erfüllungsgehilfen des Anbieters.',
            ],
            '§ 16 Änderungen dieser AGB' => [
                '(1) Der Anbieter darf diese AGB mit Wirkung für die Zukunft ändern, soweit dies aus triftigem Grund erforderlich ist, etwa wegen geänderter Rechtslage, Rechtsprechung oder neuer Funktionen, und das Verhältnis von Leistung und Gegenleistung nicht zum Nachteil des Kunden verschoben wird.',
                '(2) Änderungen werden dem Kunden mindestens sechs Wochen vor ihrem Wirksamwerden in Textform mitgeteilt. Widerspricht der Kunde nicht innerhalb dieser Frist in Textform, gelten die Änderungen als angenommen. Auf die Frist und die Folgen des Schweigens weist der Anbieter in der Mitteilung gesondert hin. Im Fall des Widerspruchs können beide Parteien den Vertrag zum Zeitpunkt des Wirksamwerdens kündigen.',
            ],
            '§ 17 Anbieter und Schlussbestimmungen' => [
                '(1) Anbieter der Suite ist ' . self::anbieterText() . '.',
                '(2) Es gilt das Recht der Bundesrepublik Deutschland unter Ausschluss des UN-Kaufrechts.',
                '(3) Ist der Kunde Kaufmann, juristische Person des öffentlichen Rechts oder öffentlich-rechtliches Sondervermögen, ist ausschließlicher Gerichtsstand für alle Streitigkeiten aus diesem Vertrag der Sitz des Anbieters.',
                '(4) Erklärungen nach diesem Vertrag können in Textform abgegeben werden, soweit nicht ausdrücklich etwas anderes bestimmt ist.',
                '(5) Sollten einzelne Bestimmungen dieser AGB unwirksam sein oder werden, bleibt die Wirksamkeit der übrigen Bestimmungen unberührt. An die Stelle der unwirksamen Bestimmung tritt die gesetzliche Regelung.',
            ],
        ];
    }

    /** Anbieter in einem Satz, aus RECHNUNG_BETREIBER (Name, Anschrift, E-Mail). */
    public static function anbieterText(): string
    {
        $b = RegistrierungsRechnung::betreiber();
        $teile = array_filter([$b['name'], $b['strasse'], $b['plz_ort']], fn($t) => trim($t) !== '');
        $text = implode(', ', $teile);
        if ($b['email'] !== '') {
            $text .= ' (E-Mail: ' . $b['email'] . ')';
        }
        return $text;
    }

    /** Das PDF als Zeichenkette. */
    public static function pdf(): string
    {
        return RechtsPdf::erzeugen('Allgemeine Geschäftsbedingungen', 'Allgemeine Geschäftsbedingungen',
            'für die Nutzung der KI Business Suite (Software as a Service)', self::STAND, 'AGB KI Business Suite', self::paragraphen());
    }
}
