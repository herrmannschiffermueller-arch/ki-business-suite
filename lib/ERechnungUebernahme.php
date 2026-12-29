<?php
declare(strict_types=1);

/**
 * Macht aus einer gelesenen E-Rechnung (ERechnungLeser) die Werte des Formulars „Rechnung erfassen“ und findet oder legt
 * den Lieferanten an. Die Angaben stammen von Fremden: Sie werden auf die Feldlängen begrenzt, und alles, was beim
 * Speichern von der Datei abweichen würde, wird als Hinweis genannt oder abgelehnt.
 */
final class ERechnungUebernahme
{
    private const LAENDER = ['DE' => 'Deutschland', 'AT' => 'Österreich', 'CH' => 'Schweiz', 'BE' => 'Belgien', 'CN' => 'China', 'DK' => 'Dänemark', 'FR' => 'Frankreich',
        'GB' => 'Großbritannien', 'IE' => 'Irland', 'IT' => 'Italien', 'LI' => 'Liechtenstein', 'LU' => 'Luxemburg', 'NL' => 'Niederlande', 'PL' => 'Polen',
        'SE' => 'Schweden', 'ES' => 'Spanien', 'CZ' => 'Tschechien', 'US' => 'USA'];
    private const TOLERANZ = 2;
    /** So viele Bytes XML liest die Mailansicht je Mail höchstens ganz, um zu entscheiden, welche Anhänge den Knopf bekommen. */
    public const PRUEF_BYTES = 1048576;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /**
     * Prüft den Inhalt einer Datei. null: keine E-Rechnung. Sonst entweder die gelesene Rechnung oder der Grund,
     * aus dem sie nicht übernommen wird.
     * @return array{rechnung:?array, ablehnung:string}|null
     */
    public static function erkennen(string $inhalt): ?array
    {
        try {
            $rechnung = ERechnungLeser::lesen($inhalt);
            if ($rechnung === null) {
                return null;
            }
            self::zeilenPruefen($rechnung);
            return ['rechnung' => $rechnung, 'ablehnung' => ''];
        } catch (ERechnungAbgelehnt $e) {
            $grund = $e->getMessage();
            // Gutschriften kann die Suite nicht speichern, deshalb dort kein Rat zum Erfassen. Der Grund kann Text aus der Datei enthalten.
            return ['rechnung' => null, 'ablehnung' => self::kurz($grund) . (str_contains($grund, 'Gutschrift') ? '' : ' Bitte die Angaben von Hand eintragen.')];
        }
    }

    /**
     * Bekommt der Mailanhang den Knopf „Als Eingangsrechnung übernehmen“? Ja für PDF und für E-Rechnungen als XML, auch
     * solche, die abgelehnt werden. Name und gemeldeter Typ stammen vom Absender; entschieden wird nach dem Inhalt.
     * $budget begrenzt je Mail, wie viel XML ganz gelesen wird. Ist es verbraucht, genügt der Namensraum der E-Rechnung;
     * geprüft wird dann beim Übernehmen.
     * @param array{name:string, inhalt:string} $anhang
     */
    public static function anhangMoeglich(array $anhang, ?int &$budget = null): bool
    {
        $budget ??= self::PRUEF_BYTES;
        $inhalt = $anhang['inhalt'];
        if ($inhalt === '' || strlen($inhalt) > EingangsrechnungDateien::MAX_BYTES) {
            return false;
        }
        $mime = Archiv::mimeTyp($inhalt, Archiv::sichererDateiname($anhang['name']));
        if ($mime === 'application/pdf') {
            return true;
        }
        if (!EingangsrechnungDateien::istXml($mime) || (!str_contains($inhalt, 'CrossIndustryInvoice:100') && !str_contains($inhalt, 'urn:oasis:names:specification:ubl:schema:xsd:'))) {
            return false;
        }
        if (strlen($inhalt) > $budget) {
            return true;
        }
        $budget -= strlen($inhalt);
        return self::erkennen($inhalt) !== null;
    }

    /**
     * Legt den Mailanhang als freie Rechnungsdatei ab und gibt ihre ID zurück. Bilder gibt es auf diesem Weg nicht.
     * @param array{name:string, inhalt:string} $anhang
     */
    public function anhangAblegen(array $anhang, int $benutzerId): int
    {
        if (strlen($anhang['inhalt']) > EingangsrechnungDateien::MAX_BYTES) {
            throw new EingabeFehler(EingangsrechnungDateien::zuGross());
        }
        // Ohne Budget: Ob das XML wirklich eine E-Rechnung ist, prüft speichern()
        $ohneBudget = 0;
        if (!self::anhangMoeglich($anhang, $ohneBudget)) {
            throw new EingabeFehler('Dieser Anhang ist weder ein PDF noch eine E-Rechnung (XML).');
        }
        return (new EingangsrechnungDateien($this->pdo, $this->orgId))->speichern($benutzerId, $anhang['inhalt'], Archiv::sichererDateiname($anhang['name']));
    }

    /** Werte für Eingangsrechnungen::speichern(); kontakt_id ist der gefundene Kontakt oder 0. */
    public function formular(array $rechnung): array
    {
        [$w, $hinweise] = self::auswerten($rechnung);
        $bedingungen = $rechnung['bedingungen'];
        if ($w['skonto_prozent'] !== '') {
            $bedingungen = (string)preg_replace('/^[ \t]*#SKONTO#.*$/m', '', $bedingungen);
        }
        // Die Notiz ist ein einzeiliges Feld. Hinweise und IBAN stehen vorn, damit die Längengrenze sie nie trifft.
        $teile = $hinweise;
        foreach ([
            'IBAN' => mb_substr(self::zeile($rechnung['iban']), 0, 42),
            'Verwendungszweck' => mb_substr(self::zeile($rechnung['zweck']), 0, 140),
            'Leistungsdatum' => $rechnung['leistung'] !== '' ? date('d.m.Y', strtotime($rechnung['leistung'])) : '',
            'Zahlungsbedingungen' => self::zeile($bedingungen),
        ] as $name => $wert) {
            if ($wert !== '') {
                $teile[] = "$name: $wert";
            }
        }
        return ['kontakt_id' => $this->lieferantFinden($rechnung['lieferant']) ?? 0] + $w + [
            'iban' => (new Eingangsrechnungen($this->pdo, $this->orgId))->fremdeIban((string)$rechnung['iban']),
            'rohtext' => mb_substr(Eingangsrechnungen::ohnePraefix(implode("\n", $rechnung['positionen'])), 0, 20000),
            'notiz' => mb_substr(implode(' · ', $teile), 0, 2000),
        ];
    }

    /** Was vor dem Speichern zu prüfen ist (auch Teil der Notiz). @return list<string> */
    public function hinweise(array $rechnung): array
    {
        return self::auswerten($rechnung)[1];
    }

    /**
     * Firmenkontakt zum Lieferanten der Rechnung, mit oder ohne Lieferantenrolle: zuerst über die USt-ID, sonst über den
     * Namen. Gleiche Namen mit verschiedenen USt-IDs sind verschiedene Firmen.
     */
    public function lieferantFinden(array $lieferant): ?int
    {
        $firmen = $this->firmen();
        $ustId = self::kennung($lieferant['ust_id']);
        if ($ustId !== '') {
            foreach ($firmen as $f) {
                if (self::kennung((string)$f['ust_id']) === $ustId) {
                    return (int)$f['id'];
                }
            }
        }
        $name = WorkflowRechnungHochladen::normal($lieferant['name']);
        if ($name !== '') {
            foreach ($firmen as $f) {
                // Eine abweichende USt-ID beim Kontakt: eine andere Firma
                if (WorkflowRechnungHochladen::normal((string)$f['firmenname']) === $name && ($ustId === '' || self::kennung((string)$f['ust_id']) === '')) {
                    return (int)$f['id'];
                }
            }
        }
        return null;
    }

    /**
     * Kein Treffer, aber Firmenkontakte mit gleichem Namen und anderer USt-ID: Ein neuer Lieferant wäre dann vielleicht
     * eine Dublette. @return list<array{id:int, name:string, ust_id:string, lieferant:bool}>
     */
    public function namensvettern(array $lieferant): array
    {
        $name = WorkflowRechnungHochladen::normal($lieferant['name']);
        if ($name === '' || self::kennung($lieferant['ust_id']) === '' || $this->lieferantFinden($lieferant) !== null) {
            return [];
        }
        $gleich = array_filter($this->firmen(), fn($f) => WorkflowRechnungHochladen::normal((string)$f['firmenname']) === $name);
        return array_values(array_map(fn($f) => ['id' => (int)$f['id'], 'name' => (string)$f['firmenname'], 'ust_id' => (string)$f['ust_id'], 'lieferant' => (int)$f['lieferant'] === 1], $gleich));
    }

    /**
     * Ein aus der Liste gewählter Namensvetter ohne Lieferantenrolle bekommt sie. Jede andere ID bleibt unberührt:
     * Geprüft wird gegen die neu ermittelten Namensvettern der eigenen Organisation.
     */
    public function vetterUebernehmen(array $lieferant, int $id): void
    {
        foreach ($this->namensvettern($lieferant) as $v) {
            if ($v['id'] === $id && !$v['lieferant']) {
                $this->rolleVergeben($id);
            }
        }
    }

    /** Text aus der Datei für Hinweise, gekürzt. */
    public static function kurz(string $text): string
    {
        return mb_strlen($text) > 200 ? mb_substr($text, 0, 199) . '…' : $text;
    }

    /** Alle Firmenkontakte der Organisation, Lieferanten zuerst, damit sie bei mehreren Treffern gewinnen. */
    private function firmen(): array
    {
        $firmen = (new Kontakte($this->pdo, $this->orgId))->liste('', 'firma', '', 5000);
        usort($firmen, fn($a, $b) => (int)$b['lieferant'] <=> (int)$a['lieferant']);
        return $firmen;
    }

    private static function kennung(string $ustId): string
    {
        return strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $ustId));
    }

    /** Der gefundene Kontakt bekommt die Rolle Lieferant, sonst wird ein Lieferant angelegt. Gibt die Kontakt-ID zurück. */
    public function lieferantUebernehmen(array $lieferant): int
    {
        $id = $this->lieferantFinden($lieferant);
        if ($id === null) {
            return (new Lieferanten($this->pdo, $this->orgId))->anlegen($this->stammdaten($lieferant));
        }
        $this->rolleVergeben($id);
        return $id;
    }

    private function rolleVergeben(int $id): void
    {
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $alt = $kontakte->nachId($id);
        if ((int)$alt['lieferant'] !== 1) {
            $kontakte->speichern($id, array_merge($alt, ['lieferant' => 1]));
        }
    }

    /**
     * Kontaktfelder für einen neuen Lieferanten. Namen und Anschrift werden gekürzt; was gekürzt falsch wäre (PLZ,
     * USt-ID, E-Mail), steht stattdessen in der Notiz des Kontakts.
     */
    public function stammdaten(array $lieferant): array
    {
        if (self::zeile($lieferant['name']) === '') {
            throw new EingabeFehler('Die Datei nennt keinen Namen des Lieferanten – bitte den Lieferanten selbst anlegen.');
        }
        $d = $notiz = [];
        foreach (['firmenname' => 'name', 'strasse' => 'strasse', 'ort' => 'ort'] as $feld => $quelle) {
            $d[$feld] = trim(mb_substr(self::zeile($lieferant[$quelle]), 0, Kontakte::FELDER[$feld]));
        }
        foreach (['plz' => 'PLZ', 'ust_id' => 'USt-ID', 'email' => 'E-Mail'] as $feld => $name) {
            $wert = self::zeile($lieferant[$feld]);
            if (mb_strlen($wert) > Kontakte::FELDER[$feld] || ($feld === 'email' && $wert !== '' && !filter_var($wert, FILTER_VALIDATE_EMAIL))) {
                $notiz[] = "$name laut Rechnung: " . self::kurz($wert);
                $wert = '';
            }
            $d[$feld] = $wert;
        }
        // Unbekannte Länderkürzel bleiben stehen: ein leeres Land würde zu „Deutschland“
        $land = self::zeile($lieferant['land']);
        $d['land'] = self::LAENDER[strtoupper($land)] ?? mb_substr($land, 0, Kontakte::FELDER['land']);
        if (self::zeile($lieferant['steuernummer']) !== '') {
            $notiz[] = 'Steuernummer: ' . self::kurz(self::zeile($lieferant['steuernummer']));
        }
        $d['notiz'] = implode("\n", $notiz);
        return $d;
    }

    /** Jede Zeile muss zu ihrem Satz passen, sonst würde beim Speichern Steuer verändert oder verloren gehen. */
    private static function zeilenPruefen(array $rechnung): void
    {
        foreach ($rechnung['steuer'] as $z) {
            if (abs((int)round($z['netto'] * $z['satz'] / 100) - $z['ust']) > self::TOLERANZ) {
                throw new ERechnungAbgelehnt("Der Steuerbetrag zu {$z['satz']} % passt nicht zum Nettobetrag.");
            }
        }
    }

    /** @return array{0:array<string,string>, 1:list<string>} Formularwerte und Hinweise */
    private static function auswerten(array $r): array
    {
        self::zeilenPruefen($r);
        $hinweise = $r['hinweise'];
        $nummer = self::zeile($r['nummer']);
        if (mb_strlen($nummer) > 60) {
            $hinweise[] = 'Die Rechnungsnummer ist länger als 60 Zeichen und wurde gekürzt.';
        }
        if ($r['datum'] === '') {
            $hinweise[] = 'Die Datei nennt kein Rechnungsdatum – bitte eintragen.';
        }
        $w = ['rechnungsnummer' => mb_substr($nummer, 0, 60), 'datum' => $r['datum'], 'faellig' => $r['faellig'],
            'netto' => '', 'ust_satz' => (string)$r['steuer'][0]['satz'], 'brutto' => '',
            'netto_19' => '', 'brutto_19' => '', 'netto_7' => '', 'brutto_7' => '', 'netto_0' => '', 'skonto_prozent' => '', 'skonto_tage' => ''];

        // Brutto je Zeile aus der Datei. Weicht der Rechnungsbetrag um Rundungscent ab, bekommt ihn die größte besteuerte
        // Zeile, soweit sie dann noch zu ihrem Satz passt.
        $zeilen = [];
        foreach ($r['steuer'] as $z) {
            $zeilen[] = ['satz' => $z['satz'], 'netto' => $z['netto'], 'brutto' => $z['netto'] + $z['ust'], 'ust' => $z['ust']];
        }
        $rest = $r['brutto'] - array_sum(array_column($zeilen, 'brutto'));
        $ziel = null;
        foreach ($zeilen as $i => $z) {
            if (($z['satz'] > 0 || count($zeilen) === 1) && ($ziel === null || $z['netto'] > $zeilen[$ziel]['netto'])) {
                $ziel = $i;
            }
        }
        if ($rest !== 0 && $ziel !== null) {
            $z = $zeilen[$ziel];
            if (abs((int)round($z['netto'] * (1 + $z['satz'] / 100)) - ($z['brutto'] + $rest)) <= self::TOLERANZ) {
                $zeilen[$ziel]['brutto'] += $rest;
            }
        }

        $gespeichert = 0;
        foreach ($zeilen as $z) {
            // Zu 0 % gibt es bei mehreren Sätzen nur das Feld für den Betrag
            $brutto = $z['satz'] === 0 && count($zeilen) > 1 ? $z['netto'] : $z['brutto'];
            $gespeichert += $brutto;
            if ($brutto - $z['netto'] !== $z['ust']) {
                $hinweise[] = "Rundungscent: Die Steuer zu {$z['satz']} % ist laut Datei " . Geld::format($z['ust']) . ' €, gespeichert werden '
                    . Geld::format($brutto - $z['netto']) . ' €.';
            }
            if (count($zeilen) === 1) {
                $w['netto'] = Geld::format($z['netto']);
                $w['brutto'] = Geld::format($brutto);
            } else {
                $w["netto_{$z['satz']}"] = Geld::format($z['netto']);
                if ($z['satz'] > 0) {
                    $w["brutto_{$z['satz']}"] = Geld::format($brutto);
                }
            }
        }
        if ($gespeichert !== $r['brutto']) {
            $hinweise[] = 'Rundungscent: Der Rechnungsbetrag laut Datei ist ' . Geld::format($r['brutto']) . ' €, gespeichert werden '
                . Geld::format($gespeichert) . ' € – bitte vor dem Bezahlen prüfen.';
        }

        // Nur, was das Formular auch speichern kann; sonst bleiben die Bedingungen als Text in der Notiz
        $sk = $r['skonto'];
        if ($sk !== null && $sk['prozent'] <= 10 && $sk['tage'] >= 1 && $sk['tage'] <= 365) {
            $w['skonto_prozent'] = str_replace('.', ',', (string)$sk['prozent']);
            $w['skonto_tage'] = (string)$sk['tage'];
        }
        return [$w, $hinweise];
    }

    /** Text aus der Datei in einer Zeile. */
    private static function zeile(string $text): string
    {
        return Eingangsrechnungen::ohnePraefix(trim((string)preg_replace('/\s+/u', ' ', $text)));
    }
}
