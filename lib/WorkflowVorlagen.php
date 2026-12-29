<?php
declare(strict_types=1);

/**
 * Vorlagen für eigene Workflows: Jede Organisation bekommt von jeder Vorlage genau einmal eine eigene, inaktive Kopie (Ausnahme: Vorlagen mit 'aktiv'),
 * die sie frei anpassen, einschalten oder löschen kann. Angelegt wird, sobald die nötige App freigeschaltet ist (beim Nachrüsten,
 * bei der Registrierung und beim Ändern der Pakete). Was einmal vergeben war (kbs_workflow_vorlagen_vergeben), kommt nie wieder,
 * auch nicht nach dem Löschen. Bestehende Kopien werden nie überschrieben. Die Vorlagen kommen ohne organisationsspezifische
 * Angaben aus (kein Empfänger, kein Projekt), gesendet wird erst beim Ausführen eines Laufs mit gesetztem Häkchen.
 */
final class WorkflowVorlagen
{
    /** Schlüssel => Definition (name, bereich, ausloeser, parameter, schritte) wie WorkflowDefinitionen::pruefen() sie erwartet. */
    public const VORLAGEN = [
        'chance_gewonnen' => [
            'name' => 'Projekt anlegen, wenn eine Verkaufschance gewonnen wird', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'parameter' => [],
            'schritte' => [['typ' => 'projekt_anlegen']],
        ],
        'rechnung_ueberfaellig' => [
            'name' => 'Zahlungserinnerung bei überfälliger Rechnung', 'bereich' => 'rechnungen', 'ausloeser' => 'rechnung_ueberfaellig', 'parameter' => [],
            'schritte' => [[
                'typ' => 'mail_senden', 'betreff' => 'Zahlungserinnerung zu Rechnung {nummer}',
                'text' => "Sehr geehrte Damen und Herren,\n\nunsere Rechnung {nummer} über {betrag} war am {faellig} zur Zahlung fällig. Nach unseren Unterlagen ist der Betrag noch nicht bei uns eingegangen.\n\nSollten Sie die Zahlung bereits veranlasst haben, betrachten Sie diese Erinnerung bitte als gegenstandslos. Andernfalls bitten wir Sie, den Betrag in den nächsten Tagen zu überweisen.\n\nBei Rückfragen melden Sie sich gern bei uns.",
            ]],
        ],
        'rechnung_bezahlt' => [
            'name' => 'Dank für die Zahlung einer Rechnung', 'bereich' => 'rechnungen', 'ausloeser' => 'rechnung_bezahlt', 'parameter' => [],
            'schritte' => [[
                'typ' => 'mail_senden', 'betreff' => 'Zahlungseingang zu Rechnung {nummer}',
                'text' => "Sehr geehrte Damen und Herren,\n\nvielen Dank für Ihre Zahlung. Der Betrag von {betrag} zu unserer Rechnung {nummer} ist bei uns eingegangen.\n\nWir freuen uns auf die weitere Zusammenarbeit.",
            ]],
        ],
        'chance_schritt_ueberfaellig' => [
            'name' => 'Nachfassen bei überfälligem nächstem Schritt', 'bereich' => 'crm', 'ausloeser' => 'chance_schritt_ueberfaellig', 'parameter' => [],
            'schritte' => [
                ['typ' => 'hinweis', 'text' => "Der nächste Schritt „{naechster_schritt}“ der Verkaufschance „{titel}“ ({firma}, {wert}) war für den {termin} geplant und ist überfällig. Bitte Kontakt aufnehmen und den Stand klären."],
                ['typ' => 'chance_schritt', 'text' => 'Nachfassen bei {firma}', 'tage' => '7'],
            ],
        ],
        'vertrag_kuendigungsfrist' => [
            'name' => 'Kündigungsfrist eines Vertrags beachten', 'bereich' => 'vertraege', 'ausloeser' => 'vertrag_kuendigungsfrist', 'parameter' => ['tage' => 30],
            'schritte' => [[
                'typ' => 'hinweis',
                'text' => "Die Kündigungsfrist des Vertrags „{titel}“ ({lieferant}) endet am {kuendigen_bis}. Bitte rechtzeitig entscheiden: verlängern, neu verhandeln oder kündigen.",
            ]],
        ],
        'eingangsrechnung_faellig' => [
            'name' => 'Eingangsrechnung wird fällig', 'bereich' => 'eingangsrechnungen', 'ausloeser' => 'eingangsrechnung_faellig', 'parameter' => ['tage' => 3],
            'schritte' => [[
                'typ' => 'hinweis',
                'text' => "Die Rechnung {nummer} von {lieferant} über {betrag} ist am {faellig} fällig. Bitte die Zahlung vorbereiten.",
            ]],
        ],
        'eingangsrechnung_ueberwiesen' => [
            'name' => 'Überwiesene Eingangsrechnung bezahlen und buchen', 'bereich' => 'eingangsrechnungen', 'ausloeser' => 'eingangsrechnung_ueberwiesen', 'parameter' => [], 'aktiv' => true,
            'schritte' => [['typ' => 'er_bezahlt'], ['typ' => 'er_buchen']],
        ],
        'skonto_frist' => [
            'name' => 'Skontofrist nutzen', 'bereich' => 'eingangsrechnungen', 'ausloeser' => 'skonto_frist', 'parameter' => ['tage' => 2],
            'schritte' => [[
                'typ' => 'hinweis',
                'text' => "Bei der Rechnung {nummer} von {lieferant} über {betrag} läuft die Skontofrist am {skonto_bis} ab ({skonto}). Wer bis dahin zahlt, spart den Skontobetrag.",
            ]],
        ],
        'projekt_abgeschlossen' => [
            'name' => 'Abschlussmail bei abgeschlossenem Kundenprojekt', 'bereich' => 'projekte', 'ausloeser' => 'projekt_abgeschlossen', 'parameter' => [],
            'schritte' => [[
                'typ' => 'mail_senden', 'betreff' => 'Abschluss des Projekts {name}',
                'text' => "Sehr geehrte Damen und Herren,\n\ndas Projekt {name} ist abgeschlossen. Wir danken Ihnen für das Vertrauen und die gute Zusammenarbeit.\n\nÜber eine kurze Rückmeldung, was Ihnen gefallen hat und was wir besser machen können, freuen wir uns sehr.\n\nFür weitere Vorhaben stehen wir Ihnen gern zur Verfügung.",
            ]],
        ],
        'bestellung_freigegeben' => [
            'name' => 'Bestellmail bei Freigabe einer Bestellung', 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_freigegeben', 'parameter' => [],
            'schritte' => [
                ['typ' => 'mail_senden', 'betreff' => 'Bestellung {nummer}',
                    'text' => "{anrede}\n\nhiermit bestellen wir verbindlich:\n\n{positionen}\n\nNettosumme: {summe}\n\nBitte bestätigen Sie die Bestellung mit verbindlichem Liefertermin und geben Sie unsere Bestellnummer {nummer} auf Lieferschein und Rechnung an."],
                ['typ' => 'bestellung_vermerkt'],
            ],
        ],
        'abgleich_abweichung' => [
            'name' => 'Rückfrage bei Abweichung im 3-Wege-Abgleich', 'bereich' => 'eingangsrechnungen', 'ausloeser' => 'abgleich_abweichung', 'parameter' => [],
            'schritte' => [
                ['typ' => 'hinweis', 'text' => "Bei der Rechnung {nummer} von {lieferant} über {betrag} weicht der Abgleich mit Bestellung und Wareneingang ab: {abweichung}"],
                ['typ' => 'mail_senden', 'betreff' => 'Rückfrage zu Ihrer Rechnung {nummer}',
                    'text' => "Sehr geehrte Damen und Herren,\n\nbei der Prüfung Ihrer Rechnung {nummer} über {betrag} ist uns eine Abweichung aufgefallen:\n\n{abweichung}\n\nBitte prüfen Sie den Sachverhalt und teilen Sie uns mit, wie wir weiter verfahren sollen. Bis zur Klärung halten wir die Zahlung zurück."],
            ],
        ],
        'agil_sprint_ende' => [
            'name' => 'Sprintende vorbereiten', 'bereich' => 'agil', 'ausloeser' => 'agil_sprint_ende', 'parameter' => ['tage' => 2],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Der Sprint {sprint} im Projekt {projekt} endet am {ende}. Ziel: {ziel}. Noch {offen} Stories offen. Bitte Review und Retrospektive einplanen."]],
        ],
        'agil_sprint_ueberfaellig' => [
            'name' => 'Überfälligen Sprint abschließen', 'bereich' => 'agil', 'ausloeser' => 'agil_sprint_ueberfaellig', 'parameter' => ['tage' => 1],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Der Sprint {sprint} im Projekt {projekt} war bis {ende} geplant und läuft noch ({offen} Stories offen). Bitte den Sprint abschließen oder klären, warum er noch läuft."]],
        ],
        'agil_ruht' => [
            'name' => 'Ruhendes agiles Projekt klären', 'bereich' => 'agil', 'ausloeser' => 'agil_ruht', 'parameter' => ['tage' => 30],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Das agile Projekt {projekt} wurde seit {tage} Tagen nicht mehr geändert (zuletzt am {letzte_aenderung}). Bitte klären, ob es noch läuft. Wenn nicht, bitte archivieren."]],
        ],
        'projekt_ende_naht' => [
            'name' => 'Projektabschluss vorbereiten', 'bereich' => 'projekte', 'ausloeser' => 'projekt_ende_naht', 'parameter' => ['tage' => 14],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Das Projekt „{name}“ endet am {ende}. Bitte den Abschluss vorbereiten: Abnahme einholen, offene Aufgaben schließen oder übergeben, Schlussrechnung und Zeiten prüfen, Erkenntnisse (Lessons Learned) festhalten."]],
        ],
        'projekt_ampel_rot' => [
            'name' => 'Projektampel rot: Gegenmaßnahmen festlegen', 'bereich' => 'projekte', 'ausloeser' => 'projekt_ampel_rot', 'parameter' => [],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Die Ampel „{ampel}“ des Projekts „{name}“ steht auf Rot. Bitte die Ursache klären, Gegenmaßnahmen festlegen und im Projekt festhalten."]],
        ],
        'aufgabe_ueberfaellig' => [
            'name' => 'Überfällige Aufgabe klären', 'bereich' => 'projekte', 'ausloeser' => 'aufgabe_ueberfaellig', 'parameter' => [],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Die Aufgabe „{titel}“ im Projekt „{projekt}“ (zuständig: {zustaendig}) war am {faellig} fällig und ist noch offen. Bitte klären: erledigt, neu terminieren oder neu zuordnen."]],
        ],
        'meilenstein_ueberfaellig' => [
            'name' => 'Überfälligen Meilenstein klären', 'bereich' => 'projekte', 'ausloeser' => 'meilenstein_ueberfaellig', 'parameter' => [],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Der Meilenstein „{titel}“ im Projekt „{projekt}“ war für den {termin} geplant und ist noch nicht erreicht. Bitte den Plantermin neu festlegen und die Ampel „Termine“ des Projekts prüfen."]],
        ],
        'chance_verloren' => [
            'name' => 'Verlorene Chance festhalten', 'bereich' => 'crm', 'ausloeser' => 'chance_verloren', 'parameter' => [],
            'schritte' => [
                ['typ' => 'hinweis', 'text' => "Die Verkaufschance „{titel}“ ({firma}, {wert}) ist verloren. Bitte den Grund festhalten: in der Chance notieren, woran es lag (Wettbewerber, Preis, Zeitpunkt, Bedarf)."],
                ['typ' => 'notiz_kontakt', 'text' => "Verkaufschance „{titel}“ ({wert}) verloren."],
            ],
        ],
        'chance_phase_dauer' => [
            'name' => 'Chance stockt in der Phase', 'bereich' => 'crm', 'ausloeser' => 'chance_phase_dauer', 'parameter' => ['tage' => 30],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Die Verkaufschance „{titel}“ ({firma}, {wert}) steht seit {tage} Tagen auf „{phase}“. Bitte nachfassen oder die Phase aktualisieren."]],
        ],
        // Früher fest eingebauter Ablauf; als einzige Vorlage gleich eingeschaltet, damit nach dem Gewinn weiter die Rechnung entsteht
        'chance_gewonnen_rechnung' => [
            'name' => 'Verkaufschance gewonnen → Rechnung', 'bereich' => 'rechnungen', 'ausloeser' => 'chance_gewonnen', 'parameter' => [], 'aktiv' => true,
            'schritte' => [['typ' => 'rechnung_aus_chance'], ['typ' => 'rechnung_stellen'], ['typ' => 'rechnung_senden']],
        ],
        'chance_gewonnen_dank' => [
            'name' => 'Dankesmail bei gewonnener Chance', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'parameter' => [],
            'schritte' => [[
                'typ' => 'mail_senden', 'betreff' => 'Vielen Dank für Ihr Vertrauen',
                'text' => "Sehr geehrte Damen und Herren,\n\nvielen Dank für Ihr Vertrauen und die Beauftragung („{titel}“). Wir freuen uns auf die Zusammenarbeit mit {firma} und melden uns zeitnah mit den nächsten Schritten.\n\nBei Rückfragen melden Sie sich gern bei uns.",
            ]],
        ],
        'marketing_antwort' => [
            'name' => 'Antwort auf Kampagne: Chance anlegen', 'bereich' => 'marketing', 'ausloeser' => 'marketing_antwort', 'parameter' => [],
            'schritte' => [
                ['typ' => 'hinweis', 'text' => "{name} hat auf die Kampagne „{kampagne}“ geantwortet. Bitte die Antwort lesen und entscheiden, ob daraus eine Verkaufschance wird."],
                ['typ' => 'chance_anlegen'],
            ],
        ],
        'marketing_auswertung' => [
            'name' => 'Kampagnen-Auswertung', 'bereich' => 'marketing', 'ausloeser' => 'marketing_auswertung', 'parameter' => ['tage' => 7],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Auswertung der Kampagne „{name}“ (versendet am {gesendet_am}): {auswertung}. Bitte Antworten nachfassen, Adressen mit Versandfehler prüfen und entscheiden, ob eine weitere Runde sinnvoll ist."]],
        ],
        // Nur im Piloten (WorkflowKatalog::imPaket()), dort gleich eingeschaltet
        'marketing_bestandskunden' => [
            'name' => 'Bestandskunden ansprechen', 'bereich' => 'marketing', 'ausloeser' => 'marketing_bestandskunden', 'parameter' => ['monate' => 12, 'tag' => 1], 'aktiv' => true,
            'schritte' => [['typ' => 'hinweis',
                'text' => '{anzahl} Kunden hatten seit {monate} Monaten keinen Auftrag. {erlaubt} dürft ihr anschreiben, {ungeklaert} sind noch zu klären.']],
        ],
        'marketing_abmeldung' => [
            'name' => 'Abmeldung dokumentieren', 'bereich' => 'marketing', 'ausloeser' => 'marketing_abmeldung', 'parameter' => [],
            'schritte' => [['typ' => 'hinweis',
                'text' => "{name} hat sich von den Marketing-Mails (Kampagne „{kampagne}“) abgemeldet. Die Adresse steht auf der Sperrliste und im Verlauf des Kontakts. Bitte prüfen, ob die Person auch in anderen Verteilern oder Systemen auszutragen ist."]],
        ],
        'personal_austritt' => [
            'name' => 'Offboarding bei Austritt', 'bereich' => 'personal', 'ausloeser' => 'personal_austritt', 'parameter' => ['tage' => 14],
            'schritte' => [['typ' => 'hinweis',
                'text' => "{name} scheidet am {termin} aus. Bitte vorbereiten: Zugänge und E-Mail-Adresse sperren, Arbeitsmittel zurücknehmen, Resturlaub und Überstunden abrechnen, Zeugnis vorbereiten, Unterlagen im Archiv ablegen."]],
        ],
        'personal_krank' => [
            'name' => 'Lange Krankheit: BEM prüfen', 'bereich' => 'personal', 'ausloeser' => 'personal_krank', 'parameter' => ['tage' => 30],
            'schritte' => [['typ' => 'hinweis',
                'text' => "{name} war in den letzten zwölf Monaten an {tage} Arbeitstagen krank gemeldet (Schwelle: {schwelle}). Bitte prüfen, ob ein Angebot zum Betrieblichen Eingliederungsmanagement (BEM) nötig ist, und das Vorgehen dokumentieren."]],
        ],
        'personal_antrag_offen' => [
            'name' => 'Unentschiedenen Antrag klären', 'bereich' => 'personal', 'ausloeser' => 'personal_antrag_offen', 'parameter' => ['tage' => 3],
            'schritte' => [['typ' => 'hinweis',
                'text' => "{name} hat am {beantragt_am} {art} beantragt ({zeitraum}). Der Antrag ist noch nicht entschieden. Bitte in der App „Personal“ genehmigen oder ablehnen."]],
        ],
        'fahrt_luecke' => [
            'name' => 'Fahrtenbuch nachtragen', 'bereich' => 'fahrtenbuch', 'ausloeser' => 'fahrt_luecke', 'parameter' => ['tage' => 14],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Für {fahrzeug} gibt es seit {tage} Tagen keine Fahrt im Fahrtenbuch (letzte Fahrt: {letzte_fahrt}). Bitte prüfen, ob Fahrten nachzutragen sind."]],
        ],
        'fahrt_monat' => [
            'name' => 'Fahrtenbuch-Monatsabschluss', 'bereich' => 'fahrtenbuch', 'ausloeser' => 'fahrt_monat', 'parameter' => ['tag' => 1],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Das Fahrtenbuch für {fahrzeug} im {monat} bitte abschließen: {fahrten} Fahrten, {km} Kilometer, davon {privat_anteil} privat. Bitte auf Vollständigkeit und Kilometerstände prüfen und die CSV exportieren."]],
        ],
        'fahrt_km_sprung' => [
            'name' => 'Lücke im Kilometerstand klären', 'bereich' => 'fahrtenbuch', 'ausloeser' => 'fahrt_km_sprung', 'parameter' => ['km' => 5],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Bei {fahrzeug} fehlen {luecke} Kilometer im Fahrtenbuch: Die vorige Fahrt endete bei {von} km, die Fahrt am {datum} startet bei {bis} km. Bitte fehlende Fahrten nachtragen."]],
        ],
        'fibu_ustva' => [
            'name' => 'USt-Voranmeldung vorbereiten', 'bereich' => 'fibu', 'ausloeser' => 'fibu_ustva', 'parameter' => ['tage' => 5, 'monate' => 3, 'verschiebung' => 0],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Die Umsatzsteuer-Voranmeldung für {zeitraum} ist bis {frist} abzugeben (in {tage} Tagen). {ust} Bitte Zahlen prüfen und abgeben. Hinweis: kein Steuerrat, bitte die Frist beim Finanzamt oder Steuerberater bestätigen."]],
        ],
        'fibu_monat' => [
            'name' => 'Monatsabschluss Buchhaltung', 'bereich' => 'fibu', 'ausloeser' => 'fibu_monat', 'parameter' => ['tag' => 5],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Der Monatsabschluss der Buchhaltung für {monat} steht an: {buchungen} Buchungen, Einnahmen {einnahmen}, Ausgaben {ausgaben}. Bitte Belege auf Vollständigkeit prüfen, das Bankkonto mit dem Kontoauszug abstimmen und offene Rechnungen klären."]],
        ],
        'fibu_jahr' => [
            'name' => 'Geschäftsjahr abschließen', 'bereich' => 'fibu', 'ausloeser' => 'fibu_jahr', 'parameter' => ['tage' => 60],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Das Geschäftsjahr {jahr} ist seit {tage} Tagen zu Ende, aber noch nicht gesperrt. Bitte Abschlussbuchungen prüfen (Abschreibungen, Rückstellungen, Abgrenzungen), die Auswertungen kontrollieren und das Jahr in der FIBU sperren."]],
        ],
        'archiv_frei' => [
            'name' => 'Aufbewahrungsfrist abgelaufen prüfen', 'bereich' => 'archiv', 'ausloeser' => 'archiv_frei', 'parameter' => ['tag' => 1],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Im Archiv sind {anzahl} Einträge ({speicher}) nach Ablauf ihrer Aufbewahrungsfrist frei zur Vernichtung. Bitte prüfen, ob sie vernichtet werden dürfen (keine laufende Prüfung, kein Rechtsstreit), und die Vernichtung mit Begründung im Archiv durchführen."]],
        ],
        'archiv_pruefung' => [
            'name' => 'Integritätsprüfung durchführen', 'bereich' => 'archiv', 'ausloeser' => 'archiv_pruefung', 'parameter' => ['tage' => 90],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Die letzte Integritätsprüfung des Archivs war am {letzte_pruefung} ({tage} Tage her). Bitte eine neue Prüfung durchführen, damit Veränderungen an Dateien und im Protokoll auffallen."]],
        ],
        'archiv_fehler' => [
            'name' => 'Fehler in der Integritätsprüfung klären', 'bereich' => 'archiv', 'ausloeser' => 'archiv_fehler', 'parameter' => [],
            'schritte' => [['typ' => 'hinweis',
                'text' => "Die Integritätsprüfung des Archivs hat {fehler} Fehler gefunden (Protokollkette: {kette}). Bitte die Details unter „Prüfung“ im Archiv ansehen, die betroffenen Einträge klären und den Vorfall dokumentieren."]],
        ],
        'mitarbeiter_angelegt' => [
            'name' => 'Onboarding bei neuem Mitarbeiter', 'bereich' => 'personal', 'ausloeser' => 'mitarbeiter_angelegt', 'parameter' => [],
            'schritte' => [['typ' => 'hinweis',
                'text' => "{name} tritt am {eintritt} ein. Bitte vorbereiten: Arbeitsvertrag und Unterlagen im Archiv ablegen, Zugänge und E-Mail-Adresse einrichten, Arbeitsmittel bereitstellen, Einweisung und Ansprechperson festlegen, Urlaubsanspruch und Arbeitstage im Stammsatz prüfen."]],
        ],
        'personal_frist' => [
            'name' => 'Probezeit oder Vertragsende vorbereiten', 'bereich' => 'personal', 'ausloeser' => 'personal_frist', 'parameter' => ['tage' => 30],
            'schritte' => [['typ' => 'hinweis',
                'text' => "{frist} von {name} endet am {termin}. Bei Probezeit: Feedbackgespräch führen und die Entscheidung über die Übernahme vorbereiten. Bei Vertragsende: Verlängerung oder Austritt klären. Bei Austritt: Zugänge sperren, Arbeitsmittel zurücknehmen, Resturlaub abrechnen, Zeugnis vorbereiten."]],
        ],
        'bestellung_lieferverzug' => [
            'name' => 'Nachfrage bei Lieferverzug', 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug', 'parameter' => [],
            'schritte' => [[
                'typ' => 'mail_senden', 'betreff' => 'Nachfrage zu Bestellung {nummer}',
                'text' => "{anrede}\n\nunsere Bestellung {nummer} sollte laut Zusage bis zum {liefertermin} geliefert werden. Bei uns ist die Ware bisher nicht vollständig eingegangen, die Lieferung ist seit {verzug_tage} Tagen überfällig.\n\nBitte teilen Sie uns mit, wann wir mit der Lieferung rechnen können.",
            ]],
        ],
    ];

    /**
     * Legt für die Organisation alle Vorlagen an, die noch nie vergeben waren und deren App freigeschaltet ist.
     * @return list<string> Schlüssel der neu angelegten Vorlagen
     */
    public static function nachlegen(PDO $pdo, int $orgId): array
    {
        $org = (new Organisationen($pdo))->nachId($orgId);
        if ($org === null) {
            return [];
        }
        $stmt = $pdo->prepare('SELECT schluessel FROM kbs_workflow_vorlagen_vergeben WHERE org_id = ?');
        $stmt->execute([$orgId]);
        $vergeben = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $definitionen = new WorkflowDefinitionen($pdo, $orgId);
        // Eingeschaltete Workflows, deren Auslöser es im Paket nicht gibt (früher im Verein angelegt): ausschalten, nicht löschen
        $passend = WorkflowKatalog::imPaket($org);
        foreach ($definitionen->liste() as $d) {
            if ((int)$d['aktiv'] === 1 && $d['ausloeser'] !== 'manuell' && !isset($passend[$d['ausloeser']])) {
                $definitionen->aktivSetzen((int)$d['id'], false, ['rolle' => 'admin']);
            }
        }
        $neu = [];
        foreach (self::VORLAGEN as $schluessel => $vorlage) {
            if (in_array($schluessel, $vergeben, true) || !Apps::an($org, $vorlage['bereich']) || !isset(WorkflowKatalog::imPaket($org)[$vorlage['ausloeser']])) {
                continue;
            }
            try {
                $id = $definitionen->speichern(null, $vorlage, ['rolle' => 'admin']);
                if (!empty($vorlage['aktiv'])) {
                    $definitionen->aktivSetzen($id, true, ['rolle' => 'admin']);
                }
            } catch (EingabeFehler) {
                continue; // z. B. eine für diese Organisation nicht freigeschaltete App im Schritt: beim nächsten Mal erneut versuchen
            }
            $pdo->prepare('INSERT IGNORE INTO kbs_workflow_vorlagen_vergeben (org_id, schluessel) VALUES (?, ?)')->execute([$orgId, $schluessel]);
            $neu[] = $schluessel;
        }
        return $neu;
    }

    /** Wie nachlegen() für alle Organisationen (beim Nachrüsten der Datenbank). */
    public static function allenNachlegen(PDO $pdo): void
    {
        foreach ($pdo->query('SELECT id FROM kbs_organisationen ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $orgId) {
            self::nachlegen($pdo, (int)$orgId);
        }
    }
}
