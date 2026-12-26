<?php
declare(strict_types=1);

/**
 * PDF-Export der FIBU je Jahr in zwei Varianten: „finanzamt“ (EÜR mit Überleitung bzw. Bilanz und GuV) und
 * „steuerberater“ (dazu Buchungsliste bzw. Summen- und Saldenliste, Journal, Anlagenspiegel und Umsatzsteuer).
 * Die Zahlen kommen aus Euer, DpAuswertung und Anlagen; hier wird nur dargestellt. Nichts wird gekürzt.
 */
final class FibuPdf
{
    public const VARIANTEN = ['finanzamt' => 'Finanzamt', 'steuerberater' => 'Steuerberater'];

    private const LINKS = 50.0;
    private const BREITE = 495.0;
    private const UNTEN = 50.0;

    private MinimalPdf $pdf;
    private int $orgId;

    public function __construct(private PDO $pdo, private array $org)
    {
        $this->orgId = (int)$org['id'];
    }

    private function doppik(): bool
    {
        return ($this->org['fibu_modus'] ?? '') === 'doppik';
    }

    /** Jahre, für die sich ein PDF erzeugen lässt, neueste zuerst. */
    public function jahre(?string $heute = null): array
    {
        if ($this->doppik()) {
            return array_map(fn($j) => (int)$j['jahr'], (new DpJahre($this->pdo, $this->orgId))->liste());
        }
        $stmt = $this->pdo->prepare('SELECT DISTINCT YEAR(datum) FROM kbs_euer_buchungen WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $jahre = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $jetzt = (int)substr($heute ?? date('Y-m-d'), 0, 4);
        $jahre = array_values(array_unique([...$jahre, $jetzt, ...(new Anlagen($this->pdo, $this->orgId))->euerJahre($jetzt)]));
        rsort($jahre);
        return $jahre;
    }

    /** Ein Jahr ist vorläufig, bis es abgeschlossen ist (Doppik: Geschäftsjahr gesperrt, EÜR: Jahresabschluss). */
    public function vorlaeufig(int $jahr, ?string $heute = null): bool
    {
        if ($this->doppik()) {
            return (int)$this->geschaeftsjahr($jahr)['gesperrt'] !== 1;
        }
        return !Jahresabschluss::euerGesperrt($this->pdo, $this->orgId, $jahr);
    }

    /** Was vor dem Export geprüft werden sollte. Nichts davon sperrt den Export. */
    public function hinweise(int $jahr, ?string $heute = null): array
    {
        $h = [];
        if (trim((string)($this->org['steuernummer'] ?? '')) === '') {
            $h[] = 'Die Steuernummer fehlt (Einstellungen → Organisation).';
        }
        if (trim((string)($this->org['finanzamt'] ?? '')) === '') {
            $h[] = 'Das Finanzamt ist nicht eingetragen (Einstellungen → Organisation).';
        }
        if ($this->vorlaeufig($jahr, $heute)) {
            $h[] = $this->doppik()
                ? "Das Geschäftsjahr $jahr ist nicht abgeschlossen (FIBU → Jahresabschluss): Das PDF wird als „Vorläufig“ gekennzeichnet."
                : "Das Jahr $jahr ist nicht abgeschlossen (FIBU → Jahresabschluss): Das PDF wird als „Vorläufig“ gekennzeichnet.";
        }
        if ($this->doppik()) {
            $j = $this->geschaeftsjahr($jahr);
            $differenz = (new DpAuswertung($this->pdo, $this->orgId))->bilanz((int)$j['id'])['differenz'];
            if ($differenz !== 0) {
                $h[] = 'Aktiva und Passiva weichen um ' . Geld::format($differenz, true) . ' ab.';
            }
            if ($this->afaOffen($jahr)) {
                $h[] = "Für $jahr ist noch nicht die gesamte Abschreibung gebucht (FIBU → Anlagen).";
            }
        } else {
            $a = (new Euer($this->pdo, $this->orgId))->auswertung($jahr);
            if (($a['umsatzsteuer'] !== 0 || $a['vorsteuer'] !== 0) && $a['ust_gezahlt'] === 0 && $a['ust_erstattet'] === 0) {
                $h[] = 'Es gibt Umsatzsteuer, aber keine Zahlung ans Finanzamt. Falls du gezahlt hast: als „' . Fibu::UST_KATEGORIEN['ausgabe'] . '“ buchen.';
            }
            $anlagen = new Anlagen($this->pdo, $this->orgId);
            $d = $anlagen->abstimmung($jahr);
            if ($d !== null) {
                $h[] = "Anlagen $jahr: Als „" . Fibu::ANLAGE_KATEGORIE . '“ sind ' . Geld::format($d['gebucht'], true) . ' netto gebucht, im Verzeichnis stehen '
                    . Geld::format($d['erfasst'], true) . ' Anschaffungskosten.';
            }
            if ($a['afa'] !== 0 && $jahr < (int)substr($heute ?? date('Y-m-d'), 0, 4) && !in_array($jahr, $anlagen->festgeschrieben(), true)) {
                $h[] = "Die AfA $jahr ist noch nicht festgeschrieben (FIBU → Anlagen).";
            }
        }
        return $h;
    }

    public function dateiname(int $jahr, string $variante): string
    {
        return ($this->doppik() ? 'Jahresabschluss' : 'EUER') . '-' . $jahr . '-' . self::VARIANTEN[$this->variante($variante)] . '.pdf';
    }

    public function pdf(int $jahr, string $variante, ?string $heute = null): string
    {
        $variante = $this->variante($variante);
        if (!in_array($jahr, $this->jahre($heute), true)) {
            throw new EingabeFehler("Für das Jahr $jahr gibt es keine Buchführung.");
        }
        $heute ??= date('Y-m-d');
        $berater = $variante === 'steuerberater';
        $titel = $this->doppik() ? "Jahresabschluss $jahr" : "Einnahmen-Überschuss-Rechnung $jahr";
        $this->pdf = new MinimalPdf();
        $this->pdf->addPage();
        $this->deckblatt($titel, $variante, $jahr, $heute);
        $this->doppik() ? $this->doppikTeil($jahr, $berater) : $this->euerTeil($jahr, $berater);

        $stand = $this->vorlaeufig($jahr, $heute) ? 'Vorläufig – Stand vom ' . self::datum($heute) : '';
        $hoehe = 842.0;
        for ($i = 0, $n = $this->pdf->seitenAnzahl(); $i < $n; $i++) {
            $this->pdf->waehleSeite($i);
            if ($stand !== '') {
                $this->pdf->text($stand, self::LINKS + self::BREITE - $this->pdf->breiteFett($stand, 10), $hoehe - 34, 10, true);
            }
            $this->pdf->text($this->sauber((string)$this->org['name'] . ' · ' . $titel), self::LINKS, 28, 8);
            $this->pdf->textRechts('Seite ' . ($i + 1) . ' von ' . $n, self::LINKS + self::BREITE, 28, 8);
        }
        return $this->pdf->alsString();
    }

    // ---------- Teile ----------

    private function deckblatt(string $titel, string $variante, int $jahr, string $heute): void
    {
        $o = $this->org;
        $this->pdf->moveDown(20);
        $this->pdf->heading($titel, 18);
        $this->absatz('Ausfertigung für: ' . self::VARIANTEN[$variante]);
        $this->pdf->moveDown(6);
        $this->pdf->hr();
        $angaben = [
            'Unternehmen' => (string)$o['name'],
            'Rechtsform' => (string)($o['rechtsform'] ?? ''),
            'Anschrift' => trim($o['strasse'] . ', ' . $o['plz'] . ' ' . $o['ort'], ', '),
            'Steuernummer' => (string)($o['steuernummer'] ?? '') ?: 'nicht eingetragen',
            'USt-IdNr.' => (string)($o['ust_id'] ?? ''),
            'Finanzamt' => (string)($o['finanzamt'] ?? ''),
            'Steuerberater' => (string)($o['steuerberater'] ?? ''),
            'Erstellt am' => self::datum($heute),
        ];
        if ($this->doppik()) {
            $j = $this->geschaeftsjahr($jahr);
            $angaben['Zeitraum'] = self::datum($j['von']) . ' bis ' . self::datum($j['bis']);
            $angaben['Kontenrahmen'] = Kontenrahmen::name(Kontenrahmen::vonOrg($o));
        } elseif (!empty($o['kleinunternehmer'])) {
            $angaben['Umsatzsteuer'] = 'Kleinunternehmer nach § 19 UStG';
        }
        foreach (array_filter($angaben, fn($w) => $w !== '') as $name => $wert) {
            $this->zeile([[$name, 130, 'left'], [$wert, 365, 'left']], 10);
        }
        $this->pdf->hr();
        $this->absatz('Diese Unterlage ersetzt nicht die elektronische Übermittlung an das Finanzamt ('
            . ($this->doppik() ? 'E-Bilanz' : 'Anlage EÜR über ELSTER') . ').', 9);
    }

    private function euerTeil(int $jahr, bool $berater): void
    {
        $euer = new Euer($this->pdo, $this->orgId);
        $a = $euer->auswertung($jahr);
        foreach (['einnahmen' => ['Betriebseinnahmen (netto)', 'summe_einnahmen'], 'ausgaben' => ['Betriebsausgaben (netto)', 'summe_ausgaben']] as $k => [$name, $summe]) {
            $zeilen = array_map(fn($z) => [(string)($z['konto'] ?? ''), $z['name'], self::betrag($z['netto'])], $a[$k]);
            $this->tabelle($name, [['Konto', 50, 'left'], ['Kategorie', 345, 'left'], ['Betrag €', 100, 'right']],
                $zeilen ?: [['', 'Keine Buchungen.', '']], [['', 'Summe', self::betrag($a[$summe])]]);
        }
        $rechnung = [
            ['Betriebseinnahmen netto', self::betrag($a['summe_einnahmen'])],
            ['abzüglich Betriebsausgaben netto', self::betrag($a['summe_ausgaben'])],
        ];
        $this->tabelle('Ergebnis (netto)', [['Position', 395, 'left'], ['Betrag €', 100, 'right']], $rechnung,
            [[$a['gewinn'] >= 0 ? 'Gewinn netto' : 'Verlust netto', self::betrag($a['gewinn'])]]);

        $mitUst = empty($this->org['kleinunternehmer'])
            || array_filter([$a['umsatzsteuer'], $a['vorsteuer'], $a['ust_gezahlt'], $a['ust_erstattet']]) !== [];
        $anlagenZeilen = array_filter([
            'zuzüglich Absetzung für Abnutzung (AfA)' => $a['afa'],
            'zuzüglich Restbuchwert abgegangener Anlagen' => $a['restbuchwert'],
            'abzüglich Anschaffungen Anlagevermögen (netto)' => $a['anschaffungen'],
        ]);
        if ($mitUst || $anlagenZeilen !== []) {
            $this->tabelle($anlagenZeilen === [] ? 'Überleitung zum Ergebnis mit Umsatzsteuer' : 'Überleitung zum Zahlungsüberschuss', [['Position', 395, 'left'], ['Betrag €', 100, 'right']], [
                [$a['gewinn'] >= 0 ? 'Gewinn netto' : 'Verlust netto', self::betrag($a['gewinn'])],
                ['zuzüglich vereinnahmte Umsatzsteuer', self::betrag($a['umsatzsteuer'])],
                ['abzüglich gezahlte Vorsteuer', self::betrag($a['vorsteuer'])],
                ['abzüglich an das Finanzamt gezahlte Umsatzsteuer', self::betrag($a['ust_gezahlt'])],
                ['zuzüglich vom Finanzamt erstattete Umsatzsteuer', self::betrag($a['ust_erstattet'])],
                ...array_map(fn($name, $cent) => [$name, self::betrag($cent)], array_keys($anlagenZeilen), $anlagenZeilen),
            ], [[$a['gewinn_brutto'] >= 0 ? 'Gewinn nach Überleitung' : 'Verlust nach Überleitung', self::betrag($a['gewinn_brutto'])]]);
        }
        $this->absatz('Ermittelt nach dem Buchungsdatum (Zufluss und Abfluss). Anschaffungen von Anlagevermögen wirken über die '
            . 'Abschreibung nach dem Anlagenverzeichnis (§ 4 Abs. 3 EStG).', 9);
        if ((new Anlagen($this->pdo, $this->orgId))->spiegel($jahr) !== []) {
            $this->anlagenspiegel($jahr);
        }

        if (!$berater) {
            return;
        }
        $buchungen = array_reverse($euer->liste($jahr, '', '', PHP_INT_MAX));
        $zeilen = array_map(fn($b) => [
            self::datum($b['datum']), $b['belegnummer'], $b['text'], trim(($b['sachkonto'] ?? '') . ' ' . $b['kategorie']), $b['ust_satz'] . ' %',
            self::betrag(Geld::ausDb($b['netto'])), self::betrag(Geld::ausDb($b['ust'])), self::betrag(Geld::ausDb($b['brutto'])),
        ], $buchungen);
        // Ausgaben tragen ein Minus, damit die Richtung in der Liste erkennbar ist
        foreach ($buchungen as $i => $b) {
            if ($b['typ'] === 'ausgabe') {
                foreach ([5, 6, 7] as $s) {
                    $feld = ['5' => 'netto', '6' => 'ust', '7' => 'brutto'][$s];
                    $zeilen[$i][$s] = self::betrag(-Geld::ausDb($b[$feld]));
                }
            }
        }
        $this->tabelle('Buchungsliste (' . count($zeilen) . ' Buchungen, Ausgaben mit Minus)', [['Datum', 45, 'left'], ['Beleg', 58, 'left'], ['Text', 122, 'left'],
            ['Kategorie', 92, 'left'], ['USt', 26, 'right'], ['Netto €', 52, 'right'], ['USt €', 44, 'right'], ['Brutto €', 56, 'right']], $zeilen, [], 7.5);
        $this->euerUst($jahr);
    }

    /** Umsatzsteuer je Satz und je Quartal aus den EÜR-Buchungen (ohne Zahlungen an das Finanzamt und Erstattungen). */
    private function euerUst(int $jahr): void
    {
        $saetze = [];
        $quartale = array_fill(1, 4, ['ust' => 0, 'vst' => 0]);
        foreach ((new Euer($this->pdo, $this->orgId))->liste($jahr, '', '', PHP_INT_MAX) as $b) {
            if ($b['umbuchung_id'] !== null || Euer::istUstKategorie($b['typ'], $b['kategorie'])) {
                continue;
            }
            $satz = (int)$b['ust_satz'];
            $saetze[$satz] ??= ['einnahme' => 0, 'ust' => 0, 'ausgabe' => 0, 'vst' => 0];
            $saetze[$satz][$b['typ']] += Geld::ausDb($b['netto']);
            $art = $b['typ'] === 'einnahme' ? 'ust' : 'vst';
            $saetze[$satz][$art] += Geld::ausDb($b['ust']);
            $quartale[(int)ceil((int)substr($b['datum'], 5, 2) / 3)][$art] += Geld::ausDb($b['ust']);
        }
        krsort($saetze);
        $this->tabelle('Umsatzsteuer je Steuersatz', [['Satz', 75, 'left'], ['Einnahmen netto €', 105, 'right'], ['Umsatzsteuer €', 105, 'right'],
            ['Ausgaben netto €', 105, 'right'], ['Vorsteuer €', 105, 'right']],
            array_map(fn($satz, $w) => [$satz . ' %', self::betrag($w['einnahme']), self::betrag($w['ust']), self::betrag($w['ausgabe']), self::betrag($w['vst'])],
                array_keys($saetze), $saetze) ?: [['Keine Buchungen.', '', '', '', '']]);
        $this->quartale($quartale);
    }

    /** @param array<int,array{ust:int,vst:int}> $quartale */
    private function quartale(array $quartale): void
    {
        $zeilen = [];
        $ust = $vst = 0;
        foreach ($quartale as $q => $w) {
            $zeilen[] = [$q . '. Quartal', self::betrag($w['ust']), self::betrag($w['vst']), self::betrag($w['ust'] - $w['vst'])];
            $ust += $w['ust'];
            $vst += $w['vst'];
        }
        $this->tabelle('Umsatzsteuer je Quartal', [['Zeitraum', 180, 'left'], ['Umsatzsteuer €', 105, 'right'], ['Vorsteuer €', 105, 'right'], ['Zahllast €', 105, 'right']],
            $zeilen, [['Jahr', self::betrag($ust), self::betrag($vst), self::betrag($ust - $vst)]]);
    }

    private function doppikTeil(int $jahr, bool $berater): void
    {
        $j = $this->geschaeftsjahr($jahr);
        $jahrId = (int)$j['id'];
        $aus = new DpAuswertung($this->pdo, $this->orgId);

        $b = $aus->bilanz($jahrId);
        if ($b['differenz'] !== 0) {
            $this->absatz('Achtung: Aktiva und Passiva weichen um ' . Geld::format($b['differenz'], true) . ' ab.', 11, true);
        }
        foreach (['aktiva' => 'Aktiva', 'passiva' => 'Passiva'] as $seite => $name) {
            $zeilen = [];
            $fett = [];
            foreach ($b[$seite] as $gruppe) {
                $fett[] = count($zeilen);
                $zeilen[] = [$gruppe['titel'], self::betrag($gruppe['summe'])];
                foreach ($gruppe['konten'] as $k) {
                    $zeilen[] = ['     ' . trim($k['nummer'] . ' ' . $k['bezeichnung']), self::betrag($k['betrag'])];
                }
            }
            $this->tabelle("Bilanz zum " . self::datum($j['bis']) . ": $name", [['Position', 395, 'left'], ['Betrag €', 100, 'right']],
                $zeilen, [["Summe $name", self::betrag($b[$seite . '_summe'])]], 9, $fett);
        }

        $g = $aus->guv($jahrId);
        $zeilen = [];
        $fett = [];
        foreach ($g['gruppen'] as $gruppe) {
            if ($gruppe['summe'] === 0 && $gruppe['konten'] === []) {
                continue;
            }
            $fett[] = count($zeilen);
            $zeilen[] = [($gruppe['art'] === 'aufwand' ? 'abzüglich ' : '') . $gruppe['titel'], self::betrag($gruppe['summe'])];
            foreach ($gruppe['konten'] as $k) {
                $zeilen[] = ['     ' . $k['nummer'] . ' ' . $k['bezeichnung'], self::betrag($k['betrag'])];
            }
        }
        $this->tabelle('Gewinn- und Verlustrechnung', [['Position', 395, 'left'], ['Betrag €', 100, 'right']], $zeilen ?: [['Keine Buchungen.', '']],
            [[$g['ergebnis'] >= 0 ? 'Jahresüberschuss' : 'Jahresfehlbetrag', self::betrag($g['ergebnis'])]], 9, $fett);

        if (!$berater) {
            return;
        }
        $susa = $aus->susa($jahrId);
        $this->tabelle('Summen- und Saldenliste', [['Konto', 40, 'left'], ['Bezeichnung', 200, 'left'], ['Soll €', 85, 'right'], ['Haben €', 85, 'right'], ['Saldo €', 85, 'right']],
            array_map(fn($z) => [$z['nummer'], $z['bezeichnung'], self::betrag($z['soll']), self::betrag($z['haben']), self::betrag($z['saldo'])], $susa['zeilen']),
            [['', 'Summe', self::betrag($susa['soll']), self::betrag($susa['haben']), '']]);

        $zeilen = [];
        $bloecke = [];
        $buchungen = array_reverse((new DpBuchungen($this->pdo, $this->orgId))->journal($jahrId));
        foreach ($buchungen as $bu) {
            $bloecke[count($zeilen)] = count($bu['zeilen']);
            foreach ($bu['zeilen'] as $i => $z) {
                $zeilen[] = [$i === 0 ? self::datum($bu['datum']) : '', $i === 0 ? $bu['belegnummer'] : '', $i === 0 ? $bu['text'] : '',
                    $z['nummer'] . ' ' . $z['bezeichnung'], $z['soll'] ? self::betrag($z['soll']) : '', $z['haben'] ? self::betrag($z['haben']) : ''];
            }
        }
        $this->tabelle('Journal (' . count($buchungen) . ' Buchungen)', [['Datum', 45, 'left'], ['Beleg', 60, 'left'], ['Text', 110, 'left'],
            ['Konto', 170, 'left'], ['Soll €', 55, 'right'], ['Haben €', 55, 'right']], $zeilen ?: [['', '', 'Keine Buchungen.', '', '', '']], [], 7.5, [], $bloecke);

        $this->anlagenspiegel($jahr);
        $this->doppikUst($aus, $jahrId, $jahr);
    }

    private function anlagenspiegel(int $jahr): void
    {
        $spiegel = (new Anlagen($this->pdo, $this->orgId))->spiegel($jahr);
        $summe = ['ak' => 0, 'afa_vorher' => 0, 'afa' => 0, 'abgang' => 0, 'rest' => 0];
        $zeilen = [];
        $offen = false;
        foreach ($spiegel as $z) {
            foreach (array_keys($summe) as $k) {
                $summe[$k] += $z[$k];
            }
            $fehlt = $this->doppik() && $z['afa'] !== 0 && !$z['gebucht']; // die EÜR bucht die AfA nicht
            $offen = $offen || $fehlt;
            $zeilen[] = [$z['anlage']['bezeichnung'], self::datum($z['anlage']['datum']), self::betrag($z['ak']), self::betrag($z['afa_vorher']),
                self::betrag($z['afa']) . ($fehlt ? ' *' : ''), self::betrag($z['abgang']), self::betrag($z['rest'])];
        }
        $this->tabelle('Anlagenspiegel', [['Anlage', 132, 'left'], ['Datum', 58, 'left'], ['AK/HK €', 65, 'right'], ['AfA Vorjahre €', 62, 'right'],
            ['AfA Jahr €', 62, 'right'], ['Abgang €', 56, 'right'], ['Restwert €', 60, 'right']], $zeilen ?: [['Keine Anlagen.', '', '', '', '', '', '']],
            $zeilen ? [['Summe', '', ...array_map(self::betrag(...), array_values($summe))]] : [], 8);
        if ($offen) {
            $this->absatz('* Diese Abschreibung ist nach Plan gerechnet, aber noch nicht gebucht. Bilanz und GuV enthalten sie nicht.', 9);
        }
    }

    private function doppikUst(DpAuswertung $aus, int $jahrId, int $jahr): void
    {
        $j = $this->geschaeftsjahr($jahr);
        $ganz = $aus->ustva($jahrId, $j['von'], $j['bis']);
        $namen = ['ust19' => 'Umsätze 19 %', 'ust7' => 'Umsätze 7 %', 'vst19' => 'Vorsteuer 19 %', 'vst7' => 'Vorsteuer 7 %'];
        $this->tabelle('Umsatzsteuer je Steuerschlüssel', [['Posten', 275, 'left'], ['Bemessungsgrundlage €', 110, 'right'], ['Steuer €', 110, 'right']],
            array_map(fn($s, $p) => [$namen[$s] ?? $s, self::betrag($p['bemessung']), self::betrag($p['steuer'])], array_keys($ganz['posten']), $ganz['posten']));
        $quartale = [];
        foreach ([1, 2, 3, 4] as $q) {
            [$von, $bis] = DpAuswertung::zeitraum($jahr, 'quartal', $q);
            $u = $aus->ustva($jahrId, $von, $bis);
            $quartale[$q] = ['ust' => $u['ust_summe'], 'vst' => $u['vst_summe']];
        }
        $this->quartale($quartale);
        $this->absatz('Grundlage sind Buchungen mit Steuerschlüssel. Direkt auf Steuerkonten gebuchte Beträge zählen nicht.', 9);
    }

    // ---------- Helfer ----------

    private function variante(string $variante): string
    {
        if (!isset(self::VARIANTEN[$variante])) {
            throw new EingabeFehler('Bitte Finanzamt oder Steuerberater wählen.');
        }
        return $variante;
    }

    private function geschaeftsjahr(int $jahr): array
    {
        return (new DpJahre($this->pdo, $this->orgId))->nachJahr($jahr) ?? throw new EingabeFehler("Für das Jahr $jahr gibt es kein Geschäftsjahr.");
    }

    private function afaOffen(int $jahr): bool
    {
        foreach ((new Anlagen($this->pdo, $this->orgId))->spiegel($jahr) as $z) {
            if ($z['afa'] !== 0 && !$z['gebucht']) {
                return true;
            }
        }
        return false;
    }

    private static function datum(string $iso): string
    {
        return (new DateTimeImmutable($iso))->format('d.m.Y');
    }

    private static function betrag(int $cent): string
    {
        return Geld::format($cent);
    }

    /** Das PDF kennt nur Windows-1252: Minuszeichen und Pfeile ersetzen, damit sie nicht verloren gehen. */
    private function sauber(string $text): string
    {
        return strtr($text, ["\u{2212}" => '-', "\u{2192}" => '>', "\t" => ' ', "\r" => ' ', "\n" => ' ']);
    }

    private function absatz(string $text, float $groesse = 10, bool $fett = false): void
    {
        foreach ($this->pdf->umbrechen($this->sauber($text), self::BREITE - ($fett ? 40 : 0), $groesse) as $z) {
            $this->pdf->zeile([['text' => $z, 'x' => self::LINKS, 'breite' => self::BREITE, 'align' => 'left', 'groesse' => $groesse, 'fett' => $fett]], $groesse + 4);
        }
    }

    /**
     * Eine Tabellenzeile; lange Texte werden umbrochen, nie gekürzt.
     * @param list<array{0:string,1:float|int,2:string}> $zellen Text, Breite, Ausrichtung
     */
    private function zeile(array $zellen, float $groesse, bool $fett = false): void
    {
        [$teile, $anzahl] = $this->umbrocheneZellen($zellen, $groesse, $fett);
        for ($n = 0; $n < $anzahl; $n++) {
            $x = self::LINKS;
            $aus = [];
            foreach ($zellen as $i => [, $breite, $richtung]) {
                $teil = $teile[$i][$n] ?? '';
                // MinimalPdf richtet nach der normalen Schriftbreite aus; fette Schrift ist breiter und ragte sonst über den Rand
                $mehr = $fett ? $this->pdf->breiteFett($teil, $groesse) - $this->pdf->breite($teil, $groesse) : 0;
                $aus[] = ['text' => $teil, 'x' => $x, 'breite' => $richtung === 'right' ? $breite - $mehr : $breite - 4, 'align' => $richtung,
                    'groesse' => $groesse, 'fett' => $fett];
                $x += $breite;
            }
            $this->pdf->zeile($aus, $groesse + 4);
        }
    }

    private function umbrocheneZellen(array $zellen, float $groesse, bool $fett): array
    {
        $teile = [];
        $anzahl = 1;
        foreach ($zellen as [$text, $breite, $richtung]) {
            $text = $this->sauber((string)$text);
            // Führende Leerzeichen rücken Konten unter ihre Gruppe ein
            $einzug = $richtung === 'left' ? substr($text, 0, strspn($text, ' ')) : '';
            // Beträge bleiben in einer Zeile; fette Schrift ist breiter, deshalb etwas früher umbrechen
            $zeilen = $richtung === 'right' ? [$text] : $this->pdf->umbrechen($text, ($breite - 6) * ($fett ? 0.9 : 1) - $this->pdf->breite($einzug, $groesse), $groesse);
            $teile[] = array_map(fn($z) => $einzug . $z, $zeilen ?: ['']);
            $anzahl = max($anzahl, count($zeilen));
        }
        return [$teile, $anzahl];
    }

    /**
     * Überschrift, Kopfzeile, Zeilen und Summen. Bei einem Seitenwechsel wird die Kopfzeile wiederholt.
     * @param list<array{0:string,1:int,2:string}> $spalten Titel, Breite, Ausrichtung
     * @param list<int> $fett Nummern fett gesetzter Zeilen
     * @param array<int,int> $bloecke erste Zeile => Zeilenzahl, die zusammen auf eine Seite gehören (eine Buchung im Journal)
     */
    private function tabelle(string $titel, array $spalten, array $zeilen, array $summen = [], float $groesse = 9, array $fett = [], array $bloecke = []): void
    {
        $zellen = fn(array $werte) => array_map(fn($w, $s) => [(string)$w, $s[1], $s[2]], array_values($werte), $spalten);
        $kopf = function () use ($zellen, $spalten, $groesse): void {
            $this->zeile($zellen(array_column($spalten, 0)), $groesse, true);
            $this->pdf->linie(self::LINKS, $this->pdf->y() + $groesse + 1, self::LINKS + self::BREITE, $this->pdf->y() + $groesse + 1);
            $this->pdf->moveDown(3);
        };
        $this->pdf->ensureSpace(90);
        $this->pdf->moveDown(14);
        $this->pdf->heading($titel, 12);
        $kopf();
        $alle = array_merge(
            array_map(fn($i, $z) => [$z, in_array($i, $fett, true), false], array_keys($zeilen), array_values($zeilen)),
            array_map(fn($z) => [$z, true, true], $summen),
        );
        $hoeheVon = fn(array $zeile) => $this->umbrocheneZellen($zellen($zeile[0]), $groesse, $zeile[1])[1] * ($groesse + 4) + ($zeile[2] ? 4 : 0);
        foreach ($alle as $n => [$werte, $istFett, $istSumme]) {
            $z = $zellen($werte);
            $hoehe = array_sum(array_map($hoeheVon, array_slice($alle, $n, $bloecke[$n] ?? 1)));
            if ($this->pdf->y() - $hoehe < self::UNTEN && $this->pdf->y() < 700) {
                $this->pdf->addPage();
                $kopf();
            }
            if ($istSumme) {
                $this->pdf->linie(self::LINKS, $this->pdf->y() + $groesse + 1, self::LINKS + self::BREITE, $this->pdf->y() + $groesse + 1);
                $this->pdf->moveDown(3);
            }
            $this->zeile($z, $groesse, $istFett);
        }
    }
}
