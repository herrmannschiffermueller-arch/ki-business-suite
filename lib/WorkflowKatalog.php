<?php
declare(strict_types=1);

/**
 * Fester Katalog der eigenen Workflows: Auslöser (Ereignis oder Zeit), Schritte und Platzhalter je Bezug.
 * Nur was hier steht, darf eine Workflow-Definition verwenden.
 */
final class WorkflowKatalog
{
    /** Parameter: Schlüssel => [Standard, Minimum, Maximum]. */
    public const AUSLOESER = [
        'chance_gewonnen' => ['name' => 'Verkaufschance gewonnen', 'art' => 'ereignis', 'bezug' => 'chance', 'bereiche' => ['crm'], 'parameter' => []],
        'rechnung_bezahlt' => ['name' => 'Rechnung bezahlt', 'art' => 'ereignis', 'bezug' => 'rechnung', 'bereiche' => ['rechnungen'], 'parameter' => []],
        'rechnung_ueberfaellig' => ['name' => 'Rechnung überfällig', 'art' => 'zeit', 'bezug' => 'rechnung', 'bereiche' => ['rechnungen'], 'parameter' => []],
        'vertrag_kuendigungsfrist' => ['name' => 'Kündigungsfrist eines Vertrags rückt näher', 'art' => 'zeit', 'bezug' => 'vertrag', 'bereiche' => ['vertraege'],
            'parameter' => ['tage' => [30, 1, 365]]],
        'bestellung_lieferverzug' => ['name' => 'Bestellung im Lieferverzug', 'art' => 'zeit', 'bezug' => 'bestellung', 'bereiche' => ['bestellungen'], 'parameter' => []],
        'bestellung_freigegeben' => ['name' => 'Bestellung freigegeben', 'art' => 'ereignis', 'bezug' => 'bestellung', 'bereiche' => ['bestellungen'], 'parameter' => []],
        'eingangsrechnung_faellig' => ['name' => 'Eingangsrechnung wird fällig', 'art' => 'zeit', 'bezug' => 'eingangsrechnung', 'bereiche' => ['eingangsrechnungen'],
            'parameter' => ['tage' => [3, 0, 60]]],
        'skonto_frist' => ['name' => 'Skontofrist läuft ab', 'art' => 'zeit', 'bezug' => 'eingangsrechnung', 'bereiche' => ['eingangsrechnungen'],
            'parameter' => ['tage' => [2, 0, 30]]],
        'abgleich_abweichung' => ['name' => 'Abweichung beim 3-Wege-Abgleich', 'art' => 'zeit', 'bezug' => 'eingangsrechnung', 'bereiche' => ['eingangsrechnungen'], 'parameter' => []],
        // Wird beim Bestätigen einer Überweisung ausgelöst; Geld und Buchung sind Sache der Administratoren
        'eingangsrechnung_ueberwiesen' => ['name' => 'Eingangsrechnung überwiesen', 'art' => 'ereignis', 'bezug' => 'eingangsrechnung', 'bereiche' => ['eingangsrechnungen'], 'parameter' => [],
            'nur_admin' => true, 'bereich_fest' => true, 'ueberweisung' => true],
        'chance_verloren' => ['name' => 'Verkaufschance verloren', 'art' => 'ereignis', 'bezug' => 'chance', 'bereiche' => ['crm'], 'parameter' => []],
        'chance_phase_dauer' => ['name' => 'Chance steht lange in derselben Phase', 'art' => 'zeit', 'bezug' => 'chance', 'bereiche' => ['crm'],
            'parameter' => ['tage' => [30, 1, 365]], 'parameter_namen' => ['tage' => 'Tage in der Phase']],
        'chance_schritt_ueberfaellig' => ['name' => 'Nächster Schritt einer Chance überfällig', 'art' => 'zeit', 'bezug' => 'chance', 'bereiche' => ['crm'], 'parameter' => []],
        'aufgabe_ueberfaellig' => ['name' => 'Aufgabe überfällig', 'art' => 'zeit', 'bezug' => 'aufgabe', 'bereiche' => ['projekte'], 'parameter' => []],
        'projekt_abgeschlossen' => ['name' => 'Kundenprojekt abgeschlossen', 'art' => 'ereignis', 'bezug' => 'projekt', 'bereiche' => ['projekte'], 'parameter' => []],
        'projekt_ende_naht' => ['name' => 'Projektende rückt näher', 'art' => 'zeit', 'bezug' => 'projekt', 'bereiche' => ['projekte'], 'parameter' => ['tage' => [14, 1, 365]]],
        'projekt_ampel_rot' => ['name' => 'Projektampel auf Rot', 'art' => 'ereignis', 'bezug' => 'projekt', 'bereiche' => ['projekte'], 'parameter' => []],
        // Agile Projekte: Bezug ist das Projektdokument (Sprints stehen darin, nicht in eigenen Tabellen)
        'agil_sprint_ende' => ['name' => 'Sprintende rückt näher', 'art' => 'zeit', 'bezug' => 'agil_projekt', 'bereiche' => ['agil'], 'parameter' => ['tage' => [2, 0, 30]], 'ohne_kontakt' => true],
        'agil_sprint_ueberfaellig' => ['name' => 'Sprint überfällig', 'art' => 'zeit', 'bezug' => 'agil_projekt', 'bereiche' => ['agil'],
            'parameter' => ['tage' => [1, 0, 30]], 'parameter_namen' => ['tage' => 'Tage nach Sprintende'], 'ohne_kontakt' => true],
        'agil_ruht' => ['name' => 'Agiles Projekt ruht', 'art' => 'zeit', 'bezug' => 'agil_projekt', 'bereiche' => ['agil'],
            'parameter' => ['tage' => [30, 1, 365]], 'parameter_namen' => ['tage' => 'Tage ohne Änderung'], 'ohne_kontakt' => true],
        'meilenstein_ueberfaellig' => ['name' => 'Meilenstein überfällig', 'art' => 'zeit', 'bezug' => 'meilenstein', 'bereiche' => ['projekte'], 'parameter' => []],
        // Marketing: Bezug ist der Kampagnen-Empfänger bzw. die Kampagne
        'marketing_antwort' => ['name' => 'Antwort auf eine Kampagne erhalten', 'art' => 'ereignis', 'bezug' => 'mkt_empfaenger', 'bereiche' => ['marketing'], 'parameter' => []],
        'marketing_auswertung' => ['name' => 'Kampagne wurde vor einigen Tagen versendet', 'art' => 'zeit', 'bezug' => 'kampagne', 'bereiche' => ['marketing'],
            'parameter' => ['tage' => [7, 1, 90]], 'parameter_namen' => ['tage' => 'Tage nach Versand'], 'ohne_kontakt' => true],
        'marketing_abmeldung' => ['name' => 'Abmeldung von Marketing-Mails', 'art' => 'ereignis', 'bezug' => 'mkt_empfaenger', 'bereiche' => ['marketing'], 'parameter' => []],
        // Bezug ist die Organisation (Anlass je Monat). 'pilot': nur bei eingeschaltetem Pilotschalter (Bestandskunden::pilot())
        'marketing_bestandskunden' => ['name' => 'Kunden ohne aktuellen Auftrag', 'art' => 'zeit', 'bezug' => 'organisation', 'bereiche' => ['marketing'],
            'parameter' => ['monate' => [12, 3, 36], 'tag' => [1, 1, 28]], 'parameter_namen' => ['monate' => 'Monate ohne Auftrag', 'tag' => 'Tag im Monat'],
            'bereich_fest' => true, 'ohne_kontakt' => true, 'pilot' => true],
        // Personaldaten: Bereich fest, Läufe nur für Administratoren (die App Personal ist auch für die Selbstbedienung offen)
        // Personaldaten wie personal_frist: Bereich fest, Läufe nur für Administratoren. Ereignis beim Anlegen (Anlass leer = ein Lauf je Mitarbeiter)
        'mitarbeiter_angelegt' => ['name' => 'Mitarbeiter angelegt', 'art' => 'ereignis', 'bezug' => 'mitarbeiter', 'bereiche' => ['personal'], 'parameter' => [],
            'bereich_fest' => true, 'nur_admin' => true, 'ohne_kontakt' => true],
        'personal_frist' => ['name' => 'Probezeit oder Vertragsende rückt näher', 'art' => 'zeit', 'bezug' => 'mitarbeiter', 'bereiche' => ['personal'],
            'parameter' => ['tage' => [30, 1, 365]], 'bereich_fest' => true, 'nur_admin' => true, 'ohne_kontakt' => true],
        'personal_austritt' => ['name' => 'Austritt rückt näher', 'art' => 'zeit', 'bezug' => 'mitarbeiter', 'bereiche' => ['personal'],
            'parameter' => ['tage' => [14, 1, 365]], 'bereich_fest' => true, 'nur_admin' => true, 'ohne_kontakt' => true],
        'personal_krank' => ['name' => 'Lange Krankheit', 'art' => 'zeit', 'bezug' => 'mitarbeiter', 'bereiche' => ['personal'],
            'parameter' => ['tage' => [30, 1, 365]], 'parameter_namen' => ['tage' => 'Krankheitstage'], 'bereich_fest' => true, 'nur_admin' => true, 'ohne_kontakt' => true],
        // Fahrtenbuch: Bezug ist das Fahrzeug
        'fahrt_luecke' => ['name' => 'Fahrtenbuch lückenhaft', 'art' => 'zeit', 'bezug' => 'fahrzeug', 'bereiche' => ['fahrtenbuch'],
            'parameter' => ['tage' => [14, 1, 365]], 'parameter_namen' => ['tage' => 'Tage ohne Fahrt'], 'bereich_fest' => true, 'ohne_kontakt' => true],
        'fahrt_monat' => ['name' => 'Monatsabschluss Fahrtenbuch', 'art' => 'zeit', 'bezug' => 'fahrzeug', 'bereiche' => ['fahrtenbuch'],
            'parameter' => ['tag' => [1, 1, 28]], 'parameter_namen' => ['tag' => 'Tag im Monat'], 'bereich_fest' => true, 'ohne_kontakt' => true],
        'fahrt_km_sprung' => ['name' => 'Kilometerstand springt', 'art' => 'ereignis', 'bezug' => 'fahrzeug', 'bereiche' => ['fahrtenbuch'],
            'parameter' => ['km' => [5, 1, 1000]], 'parameter_namen' => ['km' => 'Kilometer Abweichung'], 'bereich_fest' => true, 'ohne_kontakt' => true],
        // FIBU: Bezug ist die Organisation (Anlass je Zeitraum bzw. Jahr)
        'fibu_ustva' => ['name' => 'USt-Voranmeldung rückt näher', 'art' => 'zeit', 'bezug' => 'organisation', 'bereiche' => ['fibu'],
            'parameter' => ['tage' => [5, 1, 60], 'monate' => [3, 1, 3], 'verschiebung' => [0, 0, 1]],
            'parameter_namen' => ['tage' => 'Tage vorher', 'monate' => 'Zeitraum in Monaten (1 = monatlich, 3 = vierteljährlich)', 'verschiebung' => 'Fristverschiebung in Monaten (Dauerfrist: 1)'],
            'bereich_fest' => true, 'ohne_kontakt' => true],
        'fibu_monat' => ['name' => 'Monatsabschluss Buchhaltung', 'art' => 'zeit', 'bezug' => 'organisation', 'bereiche' => ['fibu'],
            'parameter' => ['tag' => [5, 1, 28]], 'parameter_namen' => ['tag' => 'Tag im Monat'], 'bereich_fest' => true, 'ohne_kontakt' => true],
        'fibu_jahr' => ['name' => 'Geschäftsjahr abschließen', 'art' => 'zeit', 'bezug' => 'organisation', 'bereiche' => ['fibu'],
            'parameter' => ['tage' => [60, 1, 365]], 'parameter_namen' => ['tage' => 'Tage nach Jahresende'], 'bereich_fest' => true, 'ohne_kontakt' => true],
        // Archiv: Bezug ist die Organisation
        'archiv_frei' => ['name' => 'Aufbewahrungsfrist abgelaufen', 'art' => 'zeit', 'bezug' => 'organisation', 'bereiche' => ['archiv'],
            'parameter' => ['tag' => [1, 1, 28]], 'parameter_namen' => ['tag' => 'Tag im Monat'], 'bereich_fest' => true, 'ohne_kontakt' => true],
        'archiv_pruefung' => ['name' => 'Integritätsprüfung überfällig', 'art' => 'zeit', 'bezug' => 'organisation', 'bereiche' => ['archiv'],
            'parameter' => ['tage' => [90, 1, 365]], 'parameter_namen' => ['tage' => 'Tage seit Prüfung'], 'bereich_fest' => true, 'ohne_kontakt' => true],
        'archiv_fehler' => ['name' => 'Integritätsprüfung fehlerhaft', 'art' => 'ereignis', 'bezug' => 'organisation', 'bereiche' => ['archiv'],
            'parameter' => [], 'bereich_fest' => true, 'ohne_kontakt' => true],
        'personal_antrag_offen' => ['name' => 'Antrag liegt unentschieden', 'art' => 'zeit', 'bezug' => 'mitarbeiter', 'bereiche' => ['personal'],
            'parameter' => ['tage' => [3, 1, 30]], 'parameter_namen' => ['tage' => 'Tage seit Antrag'], 'bereich_fest' => true, 'nur_admin' => true, 'ohne_kontakt' => true],
    ];

    /**
     * Auslöser, die im Paket der Organisation eintreten können: ohne jene, deren Apps es dort gar nicht gibt
     * (Vereinsverwaltung: CRM, Marketing, Einkauf, Fahrtenbuch, agile Projekte – siehe Apps::paketOhne()).
     * @return array<string, array<string, mixed>>
     */
    public static function imPaket(array $org): array
    {
        $ohne = Apps::paketOhne($org['paket'] ?? null);
        return array_filter(self::AUSLOESER, fn($a) => array_diff($a['bereiche'], $ohne) !== [] && (empty($a['pilot']) || Bestandskunden::pilot($org)));
    }

    /**
     * Eigener Auslöser: Der Administrator gibt ihm einen Namen (parameter['name']), gestartet wird per Knopf. Er hat keinen Bezug
     * und steht deshalb nicht in AUSLOESER (kein Ereignis, kein Cron, kein Vorschlag durch den KI-Assistenten). 'bereiche' = Vorauswahl.
     */
    public const MANUELL = ['name' => 'Eigener Auslöser (Start per Knopf)', 'art' => 'manuell', 'bezug' => 'manuell', 'bereiche' => ['crm'], 'parameter' => [], 'ohne_kontakt' => true];
    public const MAX_AUSLOESERNAME = 80;

    /** Eintrag zu einem Auslöser-Schlüssel (fest eingebaut oder „manuell“), sonst null. */
    public static function ausloeser(string $schluessel): ?array
    {
        return $schluessel === 'manuell' ? self::MANUELL : (self::AUSLOESER[$schluessel] ?? null);
    }

    /** Bezug eines Starts per Knopf: Er verweist auf keinen Datensatz, nur auf Name, laufende Nummer und Zeitpunkt. */
    public static function manuellDaten(string $name, int $nr, string $zeitpunkt): array
    {
        return ['titel' => 'Manueller Start ' . $nr, 'werte' => ['{ausloeser}' => $name, '{lauf}' => (string)$nr, '{datum}' => date('d.m.Y', strtotime($zeitpunkt))],
            'kontakt_id' => null, 'link' => url('workflows/index.php')];
    }

    /** Beschriftungen der Auslöser-Parameter. */
    public const PARAMETER_NAMEN = ['tage' => 'Tage vorher'];

    /** Beschriftung eines Parameters bei diesem Auslöser (er kann sie überschreiben, z. B. „Tage nach Versand“). */
    public static function parameterName(string $ausloeser, string $parameter): string
    {
        return self::AUSLOESER[$ausloeser]['parameter_namen'][$parameter] ?? self::PARAMETER_NAMEN[$parameter] ?? $parameter;
    }

    /**
     * Schritte: Schlüssel => Name, Felder (nur diese Felder werden gespeichert), Beschriftungen, Höchstlänge je Textfeld und
     * benötigte App (null = keine). Dazu je nach Schritt:
     * 'arten': Feld => 'projekt' | 'benutzer' | 'prioritaet' | 'tage' | 'betrag' | 'ust'; nicht genannte Felder sind Text mit Platzhaltern.
     * 'optional': freiwillige Felder (leer = nicht gespeichert), alle übrigen sind Pflicht. 'optional_bei': Feld => Bezüge, bei denen
     * es freiwillig ist. 'hilfe': Feld => Hinweis im Editor.
     * 'bezuege': nur bei Auslösern mit diesem Bezug (fehlt = bei allen). 'braucht_kontakt': nicht bei Auslösern 'ohne_kontakt'.
     * 'vertraulich': Benutzer-Felder, die bei Auslösern 'nur_admin' (Personaldaten) nur Administratoren zulassen.
     * 'ohne_agent': Der KI-Assistent schlägt den Schritt nicht vor.
     */
    public const SCHRITTE = [
        'hinweis' => ['name' => 'Hinweis', 'felder' => ['text'], 'labels' => ['text' => 'Text'], 'max' => ['text' => 2000], 'app' => null],
        'notiz_kontakt' => ['name' => 'Notiz am Kontakt', 'felder' => ['text'], 'labels' => ['text' => 'Notiztext'], 'max' => ['text' => 2000], 'app' => 'kontakte',
            'braucht_kontakt' => true],
        'aufgabe' => ['name' => 'Aufgabe anlegen', 'felder' => ['projekt_id', 'titel', 'faellig_tage', 'zustaendig_id', 'prioritaet'],
            'labels' => ['projekt_id' => 'Projekt', 'titel' => 'Titel der Aufgabe', 'faellig_tage' => 'Fällig in Tagen', 'zustaendig_id' => 'Zuständig', 'prioritaet' => 'Priorität'],
            'arten' => ['projekt_id' => 'projekt', 'faellig_tage' => 'tage', 'zustaendig_id' => 'benutzer', 'prioritaet' => 'prioritaet'],
            'optional' => ['faellig_tage', 'zustaendig_id', 'prioritaet'], 'max' => ['titel' => 150], 'app' => 'projekte'],
        'mail_entwurf' => ['name' => 'E-Mail-Entwurf (wird nicht gesendet)', 'felder' => ['betreff', 'text'], 'labels' => ['betreff' => 'Betreff', 'text' => 'Text der Mail'],
            'max' => ['betreff' => 200, 'text' => 5000], 'app' => null],
        'mail_senden' => ['name' => 'E-Mail senden', 'felder' => ['betreff', 'text'], 'labels' => ['betreff' => 'Betreff', 'text' => 'Text der Mail'],
            'hilfe' => ['text' => 'Gesendet wird erst beim Ausführen eines Laufs über das Postfach eurer Organisation. Empfänger, Betreff und Text lassen sich dort noch ändern, Gruß und Signatur hängt die Mail an.'],
            'max' => ['betreff' => 190, 'text' => 5000], 'app' => null],
        'benachrichtigung' => ['name' => 'Interne Benachrichtigung', 'felder' => ['empfaenger_id', 'betreff', 'text'],
            'labels' => ['empfaenger_id' => 'Empfänger', 'betreff' => 'Betreff', 'text' => 'Nachricht'], 'arten' => ['empfaenger_id' => 'benutzer'],
            'vertraulich' => ['empfaenger_id'], 'max' => ['betreff' => 190, 'text' => 2000], 'app' => null, 'ohne_agent' => true],
        'chance_schritt' => ['name' => 'Nächsten Schritt an der Chance setzen', 'felder' => ['text', 'tage'], 'labels' => ['text' => 'Nächster Schritt', 'tage' => 'Fällig in Tagen'],
            'arten' => ['tage' => 'tage'], 'max' => ['text' => 190], 'bezuege' => ['chance'], 'app' => 'crm'],
        // Ohne Felder: vermerkt die Bestellung nur, wenn in diesem Lauf eine Mail tatsächlich gesendet wurde
        'bestellung_vermerkt' => ['name' => 'Als bestellt vermerken', 'felder' => [], 'labels' => [], 'max' => [], 'bezuege' => ['bestellung'], 'app' => 'bestellungen',
            'beschreibung' => 'Setzt die Bestellung auf „bestellt“, aber nur, wenn in diesem Lauf eine E-Mail tatsächlich gesendet wurde (sonst wird der Schritt übersprungen). Gehört hinter den Schritt „E-Mail senden“.'],
        // Ohne Felder in der Definition: Name, Budget, Start und Projektleitung stehen erst in der Laufansicht (vorbelegt aus der Chance)
        'projekt_anlegen' => ['name' => 'Projekt anlegen', 'felder' => [], 'labels' => [], 'max' => [], 'bezuege' => ['chance'], 'app' => 'projekte',
            'beschreibung' => 'Legt aus der Verkaufschance ein Kundenprojekt an (Status „geplant“). Name, Budget, Start und Projektleitung lassen sich im Lauf vor dem Ausführen ändern; hat die Chance schon ein Projekt, entsteht kein zweites.'],
        'chance_anlegen' => ['name' => 'Verkaufschance anlegen', 'felder' => [], 'labels' => [], 'max' => [], 'bezuege' => ['mkt_empfaenger'], 'app' => 'crm',
            'beschreibung' => 'Legt zum Empfänger (Kontakt) eine Verkaufschance in der Phase „Neu“ an. Titel, Wert und Verantwortliche lassen sich im Lauf vor dem Ausführen ändern; hat der Empfänger schon eine Chance aus einem Workflow, entsteht keine zweite.'],
        'er_bezahlt' => ['name' => 'Als bezahlt markieren', 'felder' => [], 'labels' => [], 'max' => [], 'bezuege' => ['eingangsrechnung'], 'app' => 'eingangsrechnungen', 'sofort' => true,
            'nur_bei' => 'ueberweisung', 'ohne_agent' => true,
            'beschreibung' => 'Setzt die überwiesene Rechnung gleich beim Auslösen auf „bezahlt“, mit Ausführungsdatum und überwiesenem Betrag.'],
        'er_buchen' => ['name' => 'In FIBU buchen', 'felder' => [], 'labels' => [], 'max' => [], 'bezuege' => ['eingangsrechnung'], 'app' => 'eingangsrechnungen',
            'nur_bei' => 'ueberweisung', 'ohne_agent' => true,
            'beschreibung' => 'Bucht die Zahlung in der FIBU. Die Konten werden im Lauf gewählt, gebucht wird erst mit „Workflow ausführen“.'],
        // Die drei Rechnungsschritte arbeiten mit der Rechnung der Verkaufschance. 'sofort': läuft schon beim Auslösen, damit
        // der Entwurf vor „Workflow ausführen“ geprüft und bearbeitet werden kann
        'rechnung_aus_chance' => ['name' => 'Rechnungsentwurf aus der Chance anlegen', 'felder' => [], 'labels' => [], 'max' => [], 'bezuege' => ['chance'], 'app' => 'rechnungen', 'sofort' => true,
            'beschreibung' => 'Legt schon beim Auslösen den Rechnungsentwurf aus der Verkaufschance an (Position = Titel und Wert), damit er sich vor dem Ausführen prüfen und bearbeiten lässt. Hat die Chance schon eine Rechnung, wird diese verwendet.'],
        'rechnung_stellen' => ['name' => 'Rechnung stellen', 'felder' => [], 'labels' => [], 'max' => [], 'bezuege' => ['chance'], 'app' => 'rechnungen',
            'beschreibung' => 'Stellt die Rechnung der Chance (feste Nummer, danach unveränderlich). Bei doppelter Buchführung wird dabei die Forderung gebucht, mit der App „Archiv“ das PDF abgelegt.'],
        'rechnung_senden' => ['name' => 'Rechnung per E-Mail senden (PDF)', 'felder' => ['betreff', 'text'], 'labels' => ['betreff' => 'Betreff', 'text' => 'Text der Mail'],
            'optional' => ['betreff', 'text'], 'max' => ['betreff' => 190, 'text' => 5000], 'bezuege' => ['chance'], 'app' => 'rechnungen',
            'hilfe' => ['text' => 'Leer = Standardtext der Rechnungsmail. [Rechnungsnummer] wird durch die Nummer ersetzt, das PDF hängt an. Gesendet wird erst beim Ausführen eines Laufs.']],
        'rechnung_entwurf' => ['name' => 'Rechnungsentwurf anlegen', 'felder' => ['betreff', 'positionstext', 'betrag', 'ust_satz', 'faellig_tage'],
            'labels' => ['betreff' => 'Betreff', 'positionstext' => 'Positionstext', 'betrag' => 'Betrag netto (€)', 'ust_satz' => 'Umsatzsteuer', 'faellig_tage' => 'Zahlbar in Tagen'],
            'arten' => ['betrag' => 'betrag', 'ust_satz' => 'ust', 'faellig_tage' => 'tage'], 'optional' => ['faellig_tage'], 'optional_bei' => ['betrag' => ['chance']],
            'hilfe' => ['faellig_tage' => 'Leer = 14 Tage.'], 'max' => ['betreff' => 190, 'positionstext' => 255],
            'bezuege' => ['chance', 'rechnung', 'aufgabe', 'meilenstein'], 'braucht_kontakt' => true, 'app' => 'rechnungen'],
    ];

    /** Höchstwert für Felder der Art 'tage' (ab 0). */
    public const MAX_TAGE = 365;

    /** Passt der Schritt zu diesem Auslöser (Eintrag aus ausloeser())? Maßgeblich sind sein Bezug und 'ohne_kontakt'. */
    public static function passt(string $typ, array $ausloeser): bool
    {
        $schritt = self::SCHRITTE[$typ] ?? null;
        return $schritt !== null
            && !(!empty($schritt['braucht_kontakt']) && !empty($ausloeser['ohne_kontakt']))
            && (!isset($schritt['nur_bei']) || !empty($ausloeser[$schritt['nur_bei']]))
            && (!isset($schritt['bezuege']) || in_array($ausloeser['bezug'] ?? '', $schritt['bezuege'], true));
    }

    /** Darf dieses Benutzer-Feld des Schritts bei diesem Auslöser (Eintrag aus ausloeser()) nur Administratoren nennen? */
    public static function nurAdmins(string $typ, string $feld, array $ausloeser): bool
    {
        return !empty($ausloeser['nur_admin']) && in_array($feld, self::SCHRITTE[$typ]['vertraulich'] ?? [], true);
    }

    /** @return list<string> Freiwillige Felder des Schritts bei diesem Auslöser (Eintrag aus ausloeser()). */
    public static function optionaleFelder(string $typ, array $ausloeser): array
    {
        $schritt = self::SCHRITTE[$typ] ?? [];
        $bedingt = array_filter($schritt['optional_bei'] ?? [], fn($bezuege) => in_array($ausloeser['bezug'] ?? '', $bezuege, true));
        return [...($schritt['optional'] ?? []), ...array_keys($bedingt)];
    }

    private const PLATZHALTER = [
        'chance' => ['{titel}' => 'Titel der Chance', '{firma}' => 'Firma', '{wert}' => 'Wert', '{naechster_schritt}' => 'Nächster Schritt', '{termin}' => 'Termin',
            '{phase}' => 'Phase', '{tage}' => 'Tage in der Phase'],
        'rechnung' => ['{nummer}' => 'Rechnungsnummer', '{empfaenger}' => 'Empfänger', '{betrag}' => 'Betrag', '{faellig}' => 'Fällig am', '{bezahlt_am}' => 'Bezahlt am'],
        'vertrag' => ['{titel}' => 'Titel des Vertrags', '{lieferant}' => 'Lieferant', '{kuendigen_bis}' => 'Kündigen bis'],
        'bestellung' => ['{anrede}' => 'Briefanrede', '{nummer}' => 'Bestellnummer', '{lieferant}' => 'Lieferant', '{liefertermin}' => 'Liefertermin', '{verzug_tage}' => 'Tage Verzug',
            '{positionen}' => 'Positionen (Liste)', '{summe}' => 'Nettosumme'],
        'eingangsrechnung' => ['{nummer}' => 'Rechnungsnummer des Lieferanten', '{er_nummer}' => 'Eigene Nummer (ER-…)', '{lieferant}' => 'Lieferant', '{betrag}' => 'Betrag', '{faellig}' => 'Fällig am',
            '{skonto_bis}' => 'Skonto bis', '{skonto}' => 'Skontobetrag', '{abweichung}' => 'Abweichung im Abgleich'],
        'aufgabe' => ['{titel}' => 'Titel der Aufgabe', '{projekt}' => 'Projekt', '{faellig}' => 'Fällig am', '{zustaendig}' => 'Zuständig'],
        'projekt' => ['{name}' => 'Projektname', '{kontakt}' => 'Kontakt (Auftraggeber)', '{ende}' => 'Projektende', '{ampel}' => 'Ampel auf Rot (z. B. Kosten)'],
        'meilenstein' => ['{titel}' => 'Titel des Meilensteins', '{projekt}' => 'Projekt', '{termin}' => 'Plantermin'],
        'fahrzeug' => ['{fahrzeug}' => 'Fahrzeug', '{letzte_fahrt}' => 'Datum der letzten Fahrt', '{tage}' => 'Tage ohne Fahrt', '{monat}' => 'Monat des Abschlusses',
            '{fahrten}' => 'Zahl der Fahrten im Monat', '{km}' => 'Kilometer im Monat', '{privat_anteil}' => 'Anteil der Privatfahrten', '{luecke}' => 'Fehlende Kilometer',
            '{von}' => 'Kilometerstand davor', '{bis}' => 'Kilometerstand beim Start', '{datum}' => 'Datum der Fahrt'],
        'organisation' => ['{zeitraum}' => 'Zeitraum der Voranmeldung', '{frist}' => 'Abgabefrist', '{tage}' => 'Tage bis zur Frist bzw. seit Jahresende', '{ust}' => 'Umsatzsteuer-Zahllast',
            '{monat}' => 'Monat des Abschlusses', '{buchungen}' => 'Zahl der Buchungen', '{einnahmen}' => 'Einnahmen (netto)', '{ausgaben}' => 'Ausgaben (netto)', '{jahr}' => 'Geschäftsjahr',
            '{anzahl}' => 'Zahl der Einträge', '{speicher}' => 'Größe der Einträge', '{letzte_pruefung}' => 'Letzte Integritätsprüfung', '{fehler}' => 'Zahl der Fehler der Prüfung',
            '{kette}' => 'Zustand der Protokollkette', '{monate}' => 'Monate ohne Auftrag', '{erlaubt}' => 'Kunden mit Werbeerlaubnis', '{ungeklaert}' => 'Kunden mit offenen Angaben'],
        'agil_projekt' => ['{projekt}' => 'Name des Projekts', '{sprint}' => 'Nummer des Sprints', '{ziel}' => 'Sprintziel', '{ende}' => 'Sprintende',
            '{offen}' => 'Offene Stories im Sprint', '{tage}' => 'Tage ohne Änderung', '{letzte_aenderung}' => 'Letzte Änderung'],
        'mkt_empfaenger' => ['{name}' => 'Name des Empfängers', '{kampagne}' => 'Name der Kampagne'],
        'kampagne' => ['{name}' => 'Name der Kampagne', '{gesendet_am}' => 'Versendet am', '{auswertung}' => 'Auswertung (Zahlen)'],
        'mitarbeiter' => ['{name}' => 'Name', '{frist}' => 'Art der Frist', '{termin}' => 'Termin', '{eintritt}' => 'Eintrittsdatum',
            '{tage}' => 'Krankheitstage (zwölf Monate)', '{schwelle}' => 'Schwelle der Krankheitstage', '{art}' => 'Art des Antrags', '{zeitraum}' => 'Zeitraum des Antrags',
            '{beantragt_am}' => 'Beantragt am'],
        'manuell' => ['{ausloeser}' => 'Name des Auslösers', '{datum}' => 'Startdatum', '{lauf}' => 'Nummer des Starts'],
    ];

    /** Zulässige Platzhalter eines Bezugs: {schlüssel} => Beschriftung (leer bei unbekanntem Bezug). */
    public static function platzhalter(string $bezug): array
    {
        return self::PLATZHALTER[$bezug] ?? [];
    }

    /**
     * Daten eines Bezugs für Platzhalter und Anzeige oder null, wenn er (in dieser Organisation) nicht existiert.
     * 'werte': {platzhalter} => Text (Beträge „1.234,56 €“, Daten „TT.MM.JJJJ“, ohne HTML-Maskierung); 'kontakt_id': Kontakt des Bezugs.
     * @return array{titel:string,werte:array<string,string>,kontakt_id:?int,link:string}|null
     */
    public static function bezugDaten(PDO $pdo, int $orgId, string $bezug, int $id, string $anlass = ''): ?array
    {
        $datum = fn($d) => $d === null || $d === '' ? '' : date('d.m.Y', strtotime((string)$d));
        $kontakt = fn($k) => $k === null || $k === '' ? null : (int)$k;
        // Der Termin, der den Lauf ausgelöst hat, bleibt stehen, auch wenn er inzwischen verschoben oder gelöscht wurde
        $termin = fn($d) => $datum($anlass !== '' ? $anlass : $d);
        switch ($bezug) {
            case 'chance':
                $c = (new Crm($pdo, $orgId))->nachId($id);
                // Anlass „p<Nr>:JJJJ-MM-TT“ (Nr = Stelle der Phase in Crm::OFFEN ab 1; Auslöser „Chance steht lange in derselben Phase“): Phase und Tage seit dem Wechsel
                $inPhase = preg_match('/^p([1-5]):(\d{4}-\d{2}-\d{2})$/', $anlass, $pm) === 1;
                $pm[1] = $inPhase ? Crm::OFFEN[(int)$pm[1] - 1] : '';
                return $c === null ? null : ['titel' => 'Verkaufschance „' . $c['titel'] . '“',
                    'werte' => ['{titel}' => (string)$c['titel'], '{firma}' => Crm::firmaName($c), '{wert}' => Geld::format(Geld::ausDb($c['wert']), true),
                        '{naechster_schritt}' => (string)$c['naechster_schritt'], '{termin}' => $inPhase ? $datum($c['naechster_schritt_am']) : $termin($c['naechster_schritt_am']),
                        '{phase}' => Crm::PHASEN[$inPhase ? $pm[1] : (string)$c['phase']][0] ?? '',
                        '{tage}' => $inPhase ? (string)max(0, (int)floor((strtotime(date('Y-m-d')) - strtotime($pm[2])) / 86400)) : ''],
                    'kontakt_id' => $kontakt($c['kontakt_id']), 'link' => url('crm/ansehen.php', ['id' => $id])];
            case 'rechnung':
                $rechnungen = new Rechnungen($pdo, $orgId);
                $r = $rechnungen->nachId($id);
                // Betrag nach verrechneten Gutschriften (der tatsächlich offene bzw. gezahlte Betrag)
                return $r === null ? null : ['titel' => 'Rechnung ' . ($r['nummer'] ?: '(Entwurf)'),
                    'werte' => ['{nummer}' => (string)$r['nummer'], '{empfaenger}' => (string)$r['empfaenger'],
                        '{betrag}' => Geld::format(Geld::ausDb($r['brutto']) + $rechnungen->verrechnet($id), true),
                        '{faellig}' => $datum($r['faellig_am']), '{bezahlt_am}' => $datum($r['bezahlt_am'])],
                    'kontakt_id' => $kontakt($r['kontakt_id']), 'link' => url('rechnungen/ansehen.php', ['id' => $id])];
            case 'vertrag':
                $v = (new Vertraege($pdo, $orgId))->nachId($id);
                return $v === null ? null : ['titel' => 'Vertrag „' . $v['titel'] . '“',
                    'werte' => ['{titel}' => (string)$v['titel'], '{lieferant}' => (string)$v['firmenname'], '{kuendigen_bis}' => $datum(Vertraege::fristen($v)['kuendigen_bis'])],
                    'kontakt_id' => $kontakt($v['kontakt_id']), 'link' => url('vertraege/ansehen.php', ['id' => $id])];
            case 'bestellung':
                $bestellungen = new Bestellungen($pdo, $orgId);
                $b = $bestellungen->nachId($id);
                $positionen = $b === null ? [] : $bestellungen->positionen($id);
                return $b === null ? null : ['titel' => 'Bestellung ' . $b['nummer'],
                    'werte' => ['{anrede}' => Lieferanten::anrede($b), '{nummer}' => (string)$b['nummer'], '{lieferant}' => (string)$b['firmenname'], '{liefertermin}' => $datum($b['liefertermin']),
                        '{verzug_tage}' => (string)Bestellungen::verzug($b), '{positionen}' => Bestellungen::positionenText($positionen),
                        '{summe}' => Geld::format(array_sum(array_column($positionen, 'wert')), true)],
                    'kontakt_id' => $kontakt($b['kontakt_id']), 'link' => url('bestellungen/ansehen.php', ['id' => $id])];
            case 'eingangsrechnung':
                $e = (new Eingangsrechnungen($pdo, $orgId))->nachId($id);
                $bis = $e === null ? null : Eingangsrechnungen::skontoBis($e);
                // Der Anlass ist hier ein Datum (Skontofrist) oder die Art der Abgleichs-Abweichung; nur ein Datum gehört zum Skonto
                $skontoAnlass = preg_match('/^\d{4}-\d{2}-\d{2}$/', $anlass) ? $anlass : '';
                if ($skontoAnlass === '' && $bis !== null && $bis < date('Y-m-d')) {
                    $bis = null; // abgelaufen: kein Abzug mehr nennen (Läufe der Skontofrist zeigen weiter ihren Termin)
                }
                // Befund des 3-Wege-Abgleichs: bei Läufen der Abweichung die Art aus dem Anlass, sonst jede Warnung mit Art
                $abweichung = '';
                if ($e !== null && $e['bestellung_id'] !== null) {
                    foreach ((new Bestellungen($pdo, $orgId))->abgleich((int)$e['bestellung_id'])['befunde'] as $befund) {
                        if (isset($befund['art']) && ($anlass === '' || $anlass === $befund['art'])) {
                            $abweichung = $befund['text'];
                            break;
                        }
                    }
                }
                return $e === null ? null : ['titel' => 'Eingangsrechnung ' . $e['er_nummer'],
                    // {nummer} steht auch in Mails an den Lieferanten: seine Nummer, nur ersatzweise die eigene
                    'werte' => ['{nummer}' => (string)($e['rechnungsnummer'] !== '' ? $e['rechnungsnummer'] : $e['er_nummer']), '{er_nummer}' => (string)$e['er_nummer'], '{lieferant}' => (string)$e['firmenname'], '{betrag}' => Geld::format((int)$e['brutto_cent'], true),
                        '{faellig}' => $datum($e['faellig']), '{skonto_bis}' => $datum($skontoAnlass !== '' ? $skontoAnlass : $bis), '{skonto}' => $bis === null ? '' : Geld::format(Eingangsrechnungen::skonto($e, $bis), true), '{abweichung}' => $abweichung],
                    'kontakt_id' => $kontakt($e['kontakt_id']), 'link' => url('eingangsrechnungen/ansehen.php', ['id' => $id])];
            case 'aufgabe':
                $a = (new Projekte($pdo, $orgId))->aufgabe($id);
                $p = $a === null ? null : (new Projekte($pdo, $orgId))->kurzinfo((int)$a['projekt_id']);
                if ($p === null) {
                    return null;
                }
                $wer = $a['zustaendig_id'] === null ? null : (new Benutzer($pdo, $orgId))->nachId((int)$a['zustaendig_id']);
                return ['titel' => 'Aufgabe „' . $a['titel'] . '“',
                    'werte' => ['{titel}' => (string)$a['titel'], '{projekt}' => (string)$p['name'], '{faellig}' => $termin($a['faellig_am']), '{zustaendig}' => (string)($wer['name'] ?? '')],
                    'kontakt_id' => $kontakt($p['kontakt_id']), 'link' => url('projekte/ansehen.php', ['id' => (int)$p['id']])];
            case 'projekt':
                $p = (new Projekte($pdo, $orgId))->nachId($id);
                if ($p === null) {
                    return null;
                }
                $k = $p['kontakt_id'] === null ? null : (new Kontakte($pdo, $orgId))->nachId((int)$p['kontakt_id']);
                return ['titel' => 'Projekt „' . $p['name'] . '“',
                    'werte' => ['{name}' => (string)$p['name'], '{kontakt}' => $k === null ? '' : Kontakte::name($k), '{ende}' => $datum($p['ende']),
                        // Anlass „<g|t|k|q>:JJJJ-MM-TT“ (Auslöser „Projektampel auf Rot“): Gesamt, Termine, Kosten, Qualität
                        '{ampel}' => preg_match('/^([gtkq]):\d{4}-\d{2}-\d{2}$/', $anlass, $am) === 1
                            ? (['g' => 'Gesamt', 't' => 'Termine', 'k' => 'Kosten', 'q' => 'Qualität'][$am[1]]) : ''],
                    'kontakt_id' => $kontakt($p['kontakt_id']), 'link' => url('projekte/ansehen.php', ['id' => $id])];
            case 'meilenstein':
                $m = (new ProjektPlanung($pdo, $orgId))->meilenstein($id);
                $p = $m === null ? null : (new Projekte($pdo, $orgId))->kurzinfo((int)$m['projekt_id']);
                if ($p === null) {
                    return null;
                }
                return ['titel' => 'Meilenstein „' . $m['titel'] . '“',
                    'werte' => ['{titel}' => (string)$m['titel'], '{projekt}' => (string)$p['name'], '{termin}' => $termin($m['plan_datum'])],
                    'kontakt_id' => $kontakt($p['kontakt_id']), 'link' => url('projekte/ansehen.php', ['id' => (int)$p['id']])];
            case 'fahrzeug':
                $fb = new Fahrtenbuch($pdo, $orgId);
                $fz = $fb->fahrzeug($id);
                if ($fz === null) {
                    return null;
                }
                $name = Fahrtenbuch::fahrzeugName($fz);
                $leer = ['{fahrzeug}' => $name, '{letzte_fahrt}' => '', '{tage}' => '', '{monat}' => '', '{fahrten}' => '', '{km}' => '', '{privat_anteil}' => '',
                    '{luecke}' => '', '{von}' => '', '{bis}' => '', '{datum}' => ''];
                $zahl = fn(int $n) => number_format($n, 0, ',', '.');
                $link = url('fahrtenbuch/fahrzeuge.php');
                // Anlass „m<JJJJ-MM>“ (Monatsabschluss)
                if (preg_match('/^m(\d{4})-(\d{2})$/', $anlass, $mm) === 1) {
                    $monate = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
                    $s = $fb->monatsSumme($id, $mm[1] . '-' . $mm[2]);
                    $anteil = $s['km'] > 0 ? (int)round($s['privat_km'] * 100 / $s['km']) : 0;
                    return ['titel' => 'Fahrtenbuch ' . $name . ' ' . ($monate[(int)$mm[2]] ?? $mm[2]) . ' ' . $mm[1],
                        'werte' => ['{monat}' => ($monate[(int)$mm[2]] ?? $mm[2]) . ' ' . $mm[1], '{fahrten}' => (string)$s['fahrten'], '{km}' => $zahl($s['km']),
                            '{privat_anteil}' => $anteil . ' %'] + $leer, 'kontakt_id' => null, 'link' => $link];
                }
                // Anlass „f<Fahrt-ID>“ (Kilometerstand springt)
                if (preg_match('/^f(\d{1,10})$/', $anlass, $fm) === 1) {
                    $fa = $fb->fahrt((int)$fm[1]);
                    if ($fa === null || (int)$fa['fahrzeug_id'] !== $id) {
                        return null;
                    }
                    [$davor, $luecke] = $fb->kmLuecke($fa) ?? [0, 0];
                    return ['titel' => 'Kilometerstand ' . $name . ' am ' . $datum($fa['datum']),
                        'werte' => ['{luecke}' => $zahl(max(0, $luecke)), '{von}' => $zahl($davor), '{bis}' => $zahl((int)$fa['km_start']), '{datum}' => $datum($fa['datum'])] + $leer,
                        'kontakt_id' => null, 'link' => $link];
                }
                // Anlass JJJJ-MM-TT: Datum der letzten Fahrt (bzw. Anlage des Fahrzeugs) für „Fahrtenbuch lückenhaft“
                $letzte = preg_match('/^\d{4}-\d{2}-\d{2}$/', $anlass) === 1 ? $anlass : ($fb->letzteFahrtDatum($id) ?? substr((string)$fz['erstellt_am'], 0, 10));
                return ['titel' => 'Fahrtenbuch ' . $name,
                    'werte' => ['{letzte_fahrt}' => $datum($letzte), '{tage}' => (string)max(0, (int)floor((strtotime(date('Y-m-d')) - strtotime($letzte)) / 86400))] + $leer,
                    'kontakt_id' => null, 'link' => $link];
            case 'organisation':
                $org = (new Organisationen($pdo))->nachId($orgId);
                if ($org === null || $id !== $orgId) {
                    return null;
                }
                $modus = (string)($org['fibu_modus'] ?? '');
                $leer = ['{zeitraum}' => '', '{frist}' => '', '{tage}' => '', '{ust}' => '', '{monat}' => '', '{buchungen}' => '', '{einnahmen}' => '', '{ausgaben}' => '', '{jahr}' => '',
                    '{anzahl}' => '', '{speicher}' => '', '{letzte_pruefung}' => '', '{fehler}' => '', '{kette}' => '', '{monate}' => '', '{erlaubt}' => '', '{ungeklaert}' => ''];
                $heuteTs = strtotime(date('Y-m-d'));
                $monate = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
                // Anlass „uq<JJJJ>-<Quartal>“ bzw. „um<JJJJ>-<MM>“ (mit „v1“ bei Dauerfristverlängerung): Umsatzsteuer-Voranmeldung
                if (preg_match('/^u([qm])(\d{4})-(\d{1,2})(v1)?$/', $anlass, $um) === 1) {
                    $nr = (int)$um[3];
                    $j = (int)$um[2];
                    $monatlich = $um[1] === 'm';
                    if ($nr < 1 || $nr > ($monatlich ? 12 : 4)) {
                        return null;
                    }
                    $ersterMonat = $monatlich ? $nr : ($nr - 1) * 3 + 1;
                    $von = sprintf('%04d-%02d-01', $j, $ersterMonat);
                    $bis = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $j, $monatlich ? $nr : $nr * 3)));
                    $verschiebung = isset($um[4]) ? 1 : 0; // „v1“ im Anlass: Dauerfristverlängerung
                    $frist = date('Y-m-10', strtotime(date('Y-m-01', strtotime($bis)) . ' +' . (1 + max(0, min(1, $verschiebung))) . ' months'));
                    $zahl = $modus === '' ? 0 : Fibu::ustZahllast($pdo, $orgId, $modus, $von, $bis);
                    return ['titel' => 'USt-Voranmeldung ' . ($monatlich ? $monate[$nr] . ' ' . $j : $nr . '. Quartal ' . $j),
                        'werte' => ['{zeitraum}' => $monatlich ? $monate[$nr] . ' ' . $j : $nr . '. Quartal ' . $j, '{frist}' => $datum($frist),
                            '{tage}' => (string)max(0, (int)floor((strtotime($frist) - $heuteTs) / 86400)),
                            '{ust}' => ($zahl >= 0 ? 'Zahllast' : 'Erstattung') . ' laut ' . ($modus === 'euer' ? 'EÜR-Buchungen' : 'FIBU') . ': ' . Geld::format(abs($zahl), true) . '.'] + $leer,
                        'kontakt_id' => null, 'link' => url($modus === 'euer' ? 'fibu/euer.php' : 'fibu/ustva.php')];
                }
                // Anlass „m<JJJJ-MM>“: Monatsabschluss der Buchhaltung
                if (preg_match('/^m(\d{4})-(\d{2})$/', $anlass, $mm) === 1 && (int)$mm[2] >= 1 && (int)$mm[2] <= 12) {
                    $s = $modus === '' ? ['buchungen' => 0, 'einnahmen' => 0, 'ausgaben' => 0] : Fibu::monatsSumme($pdo, $orgId, $modus, $mm[1] . '-' . $mm[2]);
                    $name = $monate[(int)$mm[2]] . ' ' . $mm[1];
                    return ['titel' => 'Monatsabschluss Buchhaltung ' . $name,
                        'werte' => ['{monat}' => $name, '{buchungen}' => (string)$s['buchungen'], '{einnahmen}' => Geld::format($s['einnahmen'], true),
                            '{ausgaben}' => Geld::format($s['ausgaben'], true)] + $leer, 'kontakt_id' => null, 'link' => url('fibu/index.php')];
                }
                // Anlass „b<JJJJ-MM>:<Monate>“: Bestandskunden ohne Auftrag (aktueller Stand, nicht der vom Auslösen)
                if (preg_match('/^b\d{4}-\d{2}:(\d{1,2})$/', $anlass, $bk) === 1) {
                    $t = (new Bestandskunden($pdo, $orgId))->treffer(max(Bestandskunden::MONATE_MIN, min(Bestandskunden::MONATE_MAX, (int)$bk[1])), date('Y-m-d'));
                    $erlaubt = count($t['moeglich']);
                    $offen = count($t['klaeren']);
                    return ['titel' => 'Kunden ohne aktuellen Auftrag', 'werte' => ['{anzahl}' => (string)($erlaubt + $offen), '{monate}' => $bk[1], '{erlaubt}' => (string)$erlaubt,
                        '{ungeklaert}' => (string)$offen] + $leer, 'kontakt_id' => null, 'link' => url('marketing/vorschlaege.php', ['monate' => (int)$bk[1]])];
                }
                // Anlass „v<JJJJ-MM>“ (Archiv: Einträge frei zur Vernichtung), „p<Datum>“ (Prüfung überfällig), „f<Datum>“ (Prüfung fehlerhaft)
                if (preg_match('/^([vpf])(\d{4}-\d{2}(?:-\d{2})?)$/', $anlass, $ar) === 1) {
                    $archiv = Archiv::fuerOrg($pdo, $orgId);
                    if ($archiv === null) {
                        return null;
                    }
                    if ($ar[1] === 'v') {
                        $f = $archiv->freiZurVernichtung();
                        return ['titel' => 'Archiv: Aufbewahrungsfrist abgelaufen', 'werte' => ['{anzahl}' => (string)$f['anzahl'], '{speicher}' => Archiv::groesseText($f['bytes'])] + $leer,
                            'kontakt_id' => null, 'link' => url('archiv/index.php')];
                    }
                    if ($ar[1] === 'p') {
                        $letzte = $archiv->letztePruefung();
                        return ['titel' => 'Archiv: Integritätsprüfung überfällig',
                            'werte' => ['{letzte_pruefung}' => $letzte === null ? 'noch nie' : $datum(substr($letzte['zeitpunkt'], 0, 10)),
                                '{tage}' => (string)max(0, (int)floor((strtotime(date('Y-m-d')) - strtotime(substr($ar[2], 0, 10))) / 86400))] + $leer,
                            'kontakt_id' => null, 'link' => url('archiv/pruefung.php')];
                    }
                    $fehler = 0;
                    $kette = true;
                    foreach ($archiv->pruefungenAm(substr($ar[2], 0, 10)) as $d) { // die schlechteste Prüfung des Tages
                        $fehler = max($fehler, (int)($d['fehler'] ?? 0));
                        $kette = $kette && !empty($d['kette_ok']);
                    }
                    return ['titel' => 'Archiv: Integritätsprüfung fehlerhaft', 'werte' => ['{fehler}' => (string)$fehler, '{kette}' => $kette ? 'in Ordnung' : 'unterbrochen'] + $leer,
                        'kontakt_id' => null, 'link' => url('archiv/pruefung.php')];
                }
                // Anlass „j<Jahr>“: Geschäftsjahr der Doppik
                if (preg_match('/^j(\d{4})$/', $anlass, $jm) === 1) {
                    $jahr = (new DpJahre($pdo, $orgId))->nachJahr((int)$jm[1]);
                    if ($jahr === null) {
                        return null;
                    }
                    return ['titel' => 'Geschäftsjahr ' . $jm[1] . ' abschließen',
                        'werte' => ['{jahr}' => $jm[1], '{tage}' => (string)max(0, (int)floor(($heuteTs - strtotime((string)$jahr['bis'])) / 86400))] + $leer,
                        'kontakt_id' => null, 'link' => url('fibu/abschluss.php', ['jahr' => (int)$jm[1]])];
                }
                return null;
            case 'agil_projekt':
                $ap = (new AgilProjekte($pdo, $orgId))->laden($id);
                if ($ap === null) {
                    return null;
                }
                // Anlass „s<Nr>“ (Sprint-Auslöser) oder JJJJ-MM-TT (Datum der letzten Änderung, „Projekt ruht“); sonst der aktive Sprint
                $sp = AgilProjekte::sprintAus((array)$ap['daten'], preg_match('/^s(\d{1,5})$/', $anlass, $am) === 1 ? (int)$am[1] : 0);
                $letzte = preg_match('/^\d{4}-\d{2}-\d{2}$/', $anlass) === 1 ? $anlass : substr((string)$ap['geaendert_am'], 0, 10);
                return ['titel' => 'Agiles Projekt „' . $ap['name'] . '“' . ($sp !== null && preg_match('/^s\d/', $anlass) === 1 ? ', Sprint ' . $sp['nr'] : ''),
                    'werte' => ['{projekt}' => (string)$ap['name'], '{sprint}' => $sp === null ? '' : (string)$sp['nr'], '{ziel}' => $sp === null ? '' : $sp['ziel'],
                        '{ende}' => $sp === null ? '' : $datum($sp['ende']), '{offen}' => $sp === null ? '' : (string)$sp['offen'],
                        '{tage}' => (string)max(0, (int)floor((strtotime(date('Y-m-d')) - strtotime($letzte)) / 86400)), '{letzte_aenderung}' => $datum($letzte)],
                    'kontakt_id' => null, 'link' => url('projekte/agil/index.php') . '#p=' . $id];
            case 'mkt_empfaenger':
                $mk = new Marketing($pdo, $orgId);
                $e = $mk->empfaengerNachId($id);
                $k = $e === null ? null : $mk->kampagne((int)$e['kampagne_id']);
                if ($e === null || $k === null) {
                    return null;
                }
                return ['titel' => 'Empfänger ' . $e['name'] . ' (Kampagne „' . $k['name'] . '“)', 'werte' => ['{name}' => (string)$e['name'], '{kampagne}' => (string)$k['name']],
                    'kontakt_id' => $kontakt($e['kontakt_id']), 'link' => url('marketing/kampagne.php', ['id' => (int)$k['id']])];
            case 'kampagne':
                $mk = new Marketing($pdo, $orgId);
                $k = $mk->kampagne($id);
                return $k === null ? null : ['titel' => 'Kampagne „' . $k['name'] . '“',
                    'werte' => ['{name}' => (string)$k['name'], '{gesendet_am}' => $datum($k['gesendet_am']), '{auswertung}' => $mk->auswertung($k)],
                    'kontakt_id' => null, 'link' => url('marketing/kampagne.php', ['id' => $id])];
            case 'mitarbeiter':
                $m = (new Personal($pdo, $orgId))->mitarbeiter($id);
                if ($m === null) {
                    return null;
                }
                $name = Personal::name($m);
                if ($anlass === '') { // Lauf zu „Mitarbeiter angelegt“: keine Frist
                    return ['titel' => 'Neuer Mitarbeiter ' . $name, 'werte' => ['{name}' => $name, '{frist}' => '', '{termin}' => '', '{eintritt}' => $datum($m['eintritt'])],
                        'kontakt_id' => null, 'link' => url('personal/mitarbeiter.php', ['id' => $id])];
                }
                $leer = ['{name}' => $name, '{frist}' => '', '{termin}' => '', '{eintritt}' => $datum($m['eintritt']), '{tage}' => '', '{schwelle}' => '', '{art}' => '', '{zeitraum}' => '',
                    '{beantragt_am}' => ''];
                $link = url('personal/mitarbeiter.php', ['id' => $id]);
                // Anlass „k<Schwelle>:JJJJ-MM-TT“ (Auslöser „Lange Krankheit“): Beginn des Eintrags, der die Schwelle erreicht hat
                if (preg_match('/^k(\d{1,3}):(\d{4}-\d{2}-\d{2})$/', $anlass, $km) === 1) {
                    return ['titel' => 'Lange Krankheit von ' . $name, 'werte' => ['{tage}' => (fn(float $t) => fmod($t, 1.0) === 0.0 ? (string)(int)$t : number_format($t, 1, ',', ''))((new Personal($pdo, $orgId))->krankSumme($id, $km[2])), '{schwelle}' => $km[1],
                        '{termin}' => $datum($km[2])] + $leer, 'kontakt_id' => null, 'link' => $link];
                }
                // Anlass „a<ID>“ (Auslöser „Antrag liegt unentschieden“): die Abwesenheit
                if (preg_match('/^a(\d{1,10})$/', $anlass, $am2) === 1) {
                    $ab = (new Personal($pdo, $orgId))->abwesenheit((int)$am2[1]);
                    if ($ab === null || (int)$ab['mitarbeiter_id'] !== $id) {
                        return null;
                    }
                    $zeitraum = $datum($ab['von']) . ($ab['bis'] !== $ab['von'] ? ' bis ' . $datum($ab['bis']) : '');
                    return ['titel' => 'Antrag von ' . $name, 'werte' => ['{art}' => Personal::ARTEN[$ab['art']] ?? (string)$ab['art'], '{zeitraum}' => $zeitraum,
                        '{beantragt_am}' => $datum(substr((string)$ab['erstellt_am'], 0, 10))] + $leer, 'kontakt_id' => null, 'link' => url('personal/abwesenheiten.php')];
                }
                // Anlass „probe:JJJJ-MM-TT“, „ende:JJJJ-MM-TT“ bzw. „aus:JJJJ-MM-TT“ (Austritt)
                [$art, $am] = array_pad(explode(':', $anlass, 2), 2, '');
                $frist = $art === 'ende' ? 'Vertragsende' : ($art === 'aus' ? 'Austritt' : 'Probezeit');
                return ['titel' => $frist . ' von ' . $name, 'werte' => ['{frist}' => $frist, '{termin}' => $datum($am)] + $leer, 'kontakt_id' => null, 'link' => $link];
        }
        return null;
    }

    /**
     * Vorschlag für den Empfänger einer Kundenmail: bei Verkaufschancen der Ansprechpartner, sonst der Kontakt; bei Rechnungen wie beim
     * Rechnungsversand; sonst der Kontakt des Bezugs ($bezug aus bezugDaten()). Leer, wenn keine Adresse hinterlegt ist.
     */
    public static function mailEmpfaenger(PDO $pdo, int $orgId, string $bezugTyp, int $bezugId, ?array $bezug): string
    {
        if ($bezug === null) {
            return '';
        }
        if ($bezugTyp === 'rechnung') {
            $rechnungen = new Rechnungen($pdo, $orgId);
            $r = $rechnungen->nachId($bezugId);
            return $r === null ? '' : $rechnungen->mailVorgabe($r)['an'];
        }
        $ids = [$bezug['kontakt_id'] ?? null];
        if ($bezugTyp === 'chance') {
            array_unshift($ids, (new Crm($pdo, $orgId))->nachId($bezugId)['ansprechpartner_id'] ?? null);
        }
        $kontakte = new Kontakte($pdo, $orgId);
        foreach (array_filter($ids) as $id) {
            $email = trim((string)($kontakte->nachId((int)$id)['email'] ?? ''));
            if ($email !== '') {
                return $email;
            }
        }
        return '';
    }

    /** Setzt die Werte für bekannte Platzhalter ein, genau einmal: eingesetzte Werte werden nicht erneut ausgewertet. */
    public static function einsetzen(string $text, array $werte): string
    {
        return strtr($text, array_map('strval', $werte));
    }
}
