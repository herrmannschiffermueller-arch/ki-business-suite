<?php
declare(strict_types=1);

/**
 * Finanzcontrolling: Jahresbudget je Posten (EÜR-Kategorie „k:<id>“ bzw. Erlös-/Aufwandskonto „d:<nummer>“) und Monat,
 * Soll-Ist-Vergleich mit Hochrechnung, Liquiditätsvorschau über 13 Wochen, Kennzahlen und offene Posten.
 * Alle Beträge in Cent; Ist-Werte netto aus der FIBU. $org ist die Organisationszeile in der Sicht des Benutzers:
 * Quellen, auf die er kein Recht hat, bleiben außen vor.
 */
final class ControllingFinanz
{
    public const STUFEN = ['nicht fällig', '1–30 Tage', '31–60 Tage', '61–90 Tage', 'über 90 Tage'];
    public const WOCHEN = 13;
    public const POSTEN_ARTEN = ['rechnung' => 'Offene Rechnung', 'eingang' => 'Eingangsrechnung', 'gehalt' => 'Gehälter', 'vertrag' => 'Verträge'];

    private int $orgId;
    private bool $doppik;

    public function __construct(private PDO $pdo, private array $org)
    {
        $this->orgId = (int)$org['id'];
        $this->doppik = ($org['fibu_modus'] ?? 'euer') === 'doppik';
    }

    public static function jahrPruefen(int $jahr): int
    {
        if ($jahr < 2000 || $jahr > 2100) {
            throw new EingabeFehler('Das Jahr muss zwischen 2000 und 2100 liegen.');
        }
        return $jahr;
    }

    /** Standard für „bis Monat“: im laufenden Jahr der aktuelle Monat, sonst Dezember. */
    public static function standardMonat(int $jahr, ?string $heute = null): int
    {
        $heute ??= date('Y-m-d');
        return $jahr === (int)substr($heute, 0, 4) ? (int)substr($heute, 5, 2) : 12;
    }

    // ---------- Posten und Ist ----------

    private const AFA_POSTEN = 'AfA und Restbuchwerte';

    /** Alle Posten, für die geplant werden kann. @return list<array{ref:string, name:string, typ:string}> */
    public function planbar(): array
    {
        if ($this->doppik) {
            $liste = [];
            foreach ((new DpKonten($this->pdo, $this->orgId))->liste('', true) as $k) {
                if ($k['art'] === 'ertrag' || $k['art'] === 'aufwand') {
                    $liste[] = ['ref' => 'd:' . $k['nummer'], 'name' => $k['nummer'] . ' ' . $k['bezeichnung'], 'typ' => $k['art']];
                }
            }
            return $liste;
        }
        $liste = array_map(fn($k) => ['ref' => 'k:' . $k['id'], 'name' => (string)$k['name'], 'typ' => $k['typ'] === 'einnahme' ? 'ertrag' : 'aufwand'],
            array_values(array_filter((new Euer($this->pdo, $this->orgId))->kategorien(null, true),
                fn($k) => !Euer::istUstKategorie($k['typ'], $k['name']) && !Euer::istAnlageKategorie($k['typ'], $k['name']))));
        if (Anlagen::anzahl($this->pdo, $this->orgId) > 0) {
            $liste[] = ['ref' => 'a:afa', 'name' => self::AFA_POSTEN, 'typ' => 'aufwand'];
        }
        return $liste;
    }

    /** Ist-Werte eines Jahres: [ref => [name, typ, ist => [1..12 => Cent]]]. */
    private function ist(int $jahr): array
    {
        $liste = [];
        $zeitraum = [$this->orgId, "$jahr-01-01", "$jahr-12-31"];
        if ($this->doppik) {
            $stmt = $this->pdo->prepare('SELECT MONTH(b.datum) AS m, k.nummer, k.bezeichnung, k.art, z.soll, z.haben
                FROM kbs_dp_zeilen z JOIN kbs_dp_buchungen b ON b.id = z.buchung_id JOIN kbs_dp_konten k ON k.id = z.konto_id
                WHERE b.org_id = ? AND b.datum BETWEEN ? AND ? AND k.art IN (\'ertrag\', \'aufwand\')');
            $stmt->execute($zeitraum);
            foreach ($stmt->fetchAll() as $z) {
                $ref = 'd:' . $z['nummer'];
                $liste[$ref] ??= ['name' => $z['nummer'] . ' ' . $z['bezeichnung'], 'typ' => $z['art'], 'ist' => array_fill(1, 12, 0)];
                $wert = Geld::ausDb($z['haben']) - Geld::ausDb($z['soll']);
                $liste[$ref]['ist'][(int)$z['m']] += $z['art'] === 'ertrag' ? $wert : -$wert;
            }
            return $liste;
        }
        $stmt = $this->pdo->prepare('SELECT MONTH(b.datum) AS m, b.typ, b.netto, c.id, c.name FROM kbs_euer_buchungen b
            JOIN kbs_euer_kategorien c ON c.id = b.kategorie_id WHERE b.org_id = ? AND b.datum BETWEEN ? AND ? AND b.umbuchung_id IS NULL');
        $stmt->execute($zeitraum);
        foreach ($stmt->fetchAll() as $z) {
            if (Euer::istUstKategorie($z['typ'], (string)$z['name']) || Euer::istAnlageKategorie($z['typ'], (string)$z['name'])) {
                continue;
            }
            $ref = 'k:' . $z['id'];
            $liste[$ref] ??= ['name' => (string)$z['name'], 'typ' => $z['typ'] === 'einnahme' ? 'ertrag' : 'aufwand', 'ist' => array_fill(1, 12, 0)];
            $liste[$ref]['ist'][(int)$z['m']] += Geld::ausDb($z['netto']);
        }
        $anlagen = (new Anlagen($this->pdo, $this->orgId))->euerPosten($jahr);
        if ($anlagen['afa'] !== 0 || $anlagen['restbuchwert'] !== 0) {
            $ist = array_fill(1, 12, 0);
            $ist[12] += $anlagen['afa'];
            foreach ($anlagen['restMonate'] as $m => $cent) {
                $ist[$m] += $cent;
            }
            $liste['a:afa'] = ['name' => self::AFA_POSTEN, 'typ' => 'aufwand', 'ist' => $ist];
        }
        return $liste;
    }

    /**
     * Posten eines Jahres, für die es Ist- oder Planwerte gibt: Erträge zuerst, dann nach Name.
     * @return list<array{ref:string, name:string, typ:string, ist:array<int,int>}>
     */
    public function posten(int $jahr): array
    {
        $ist = $this->ist($jahr);
        $planbar = array_column($this->planbar(), null, 'ref');
        foreach (array_keys($this->budget($jahr)) as $ref) {
            if (!isset($ist[$ref])) {
                $p = $planbar[$ref] ?? ['name' => 'Posten ' . substr($ref, 2) . ' (stillgelegt)', 'typ' => 'aufwand'];
                $ist[$ref] = ['name' => $p['name'], 'typ' => $p['typ'], 'ist' => array_fill(1, 12, 0)];
            }
        }
        $liste = [];
        foreach ($ist as $ref => $p) {
            $liste[] = ['ref' => (string)$ref] + $p;
        }
        usort($liste, fn($a, $b) => [$a['typ'] !== 'ertrag', mb_strtolower($a['name'])] <=> [$b['typ'] !== 'ertrag', mb_strtolower($b['name'])]);
        return $liste;
    }

    // ---------- Budget ----------

    /** @return array<string, array<int,int>> [ref => [1..12 => Cent]] */
    public function budget(int $jahr): array
    {
        $stmt = $this->pdo->prepare('SELECT posten, monat, betrag FROM kbs_ctl_budget_werte WHERE org_id = ? AND jahr = ? ORDER BY posten, monat');
        $stmt->execute([$this->orgId, $jahr]);
        $b = [];
        foreach ($stmt->fetchAll() as $z) {
            $b[$z['posten']] ??= array_fill(1, 12, 0);
            $b[$z['posten']][(int)$z['monat']] = Geld::ausDb($z['betrag']);
        }
        return $b;
    }

    /** @return array{freigegeben:bool, am:?string, von:?string} */
    public function status(int $jahr): array
    {
        $stmt = $this->pdo->prepare('SELECT s.freigegeben_am, b.name FROM kbs_ctl_budgets s
            LEFT JOIN kbs_benutzer b ON b.id = s.freigegeben_von AND b.org_id = s.org_id WHERE s.org_id = ? AND s.jahr = ?');
        $stmt->execute([$this->orgId, $jahr]);
        $z = $stmt->fetch();
        $frei = $z && $z['freigegeben_am'] !== null;
        return ['freigegeben' => (bool)$frei, 'am' => $frei ? $z['freigegeben_am'] : null, 'von' => $frei ? $z['name'] : null];
    }

    private function offenPflicht(int $jahr): void
    {
        self::jahrPruefen($jahr);
        if ($this->status($jahr)['freigegeben']) {
            throw new EingabeFehler("Das Budget {$jahr} ist freigegeben. Zum Ändern zuerst die Freigabe aufheben.");
        }
    }

    private static function betrag(string $text, string $name): int
    {
        if (trim($text) === '') {
            return 0;
        }
        $c = Geld::parse($text);
        if ($c < 0 || $c > Geld::MAX_CENT) {
            throw new EingabeFehler("{$name}: Planwerte dürfen nicht negativ sein.");
        }
        return $c;
    }

    /** Verteilt einen Jahreswert gleichmäßig auf zwölf Monate; der Rest landet im Dezember. @return array<int,int> */
    public static function verteilen(int $summe): array
    {
        $m = array_fill(1, 12, intdiv($summe, 12));
        $m[12] += $summe - intdiv($summe, 12) * 12;
        return $m;
    }

    /**
     * Monatswerte aus einer Formularzeile ['jahr' => Text, 'monate' => [1..12 => Text]]: Geänderte Monatswerte zählen;
     * sind die Monate gegenüber $alt unverändert, wird ein geänderter Jahreswert verteilt. @return array<int,int>
     */
    public static function planmonate(array $e, array $alt, string $name): array
    {
        $monate = [];
        for ($m = 1; $m <= 12; $m++) {
            $monate[$m] = self::betrag((string)($e['monate'][$m] ?? ''), $name);
        }
        $jahresText = trim((string)($e['jahr'] ?? ''));
        if ($jahresText !== '') {
            $summe = self::betrag($jahresText, $name);
            if ($monate === $alt && $summe !== array_sum($alt)) {
                return self::verteilen($summe);
            }
        }
        return $monate;
    }

    /** Speichert Planwerte aus dem Formular: [ref => Formularzeile, siehe planmonate()]. Nur Nullen = Planung entfernen. */
    public function budgetSpeichern(int $jahr, array $eingaben): void
    {
        $this->offenPflicht($jahr);
        $bisher = $this->budget($jahr);
        $bekannt = array_column($this->planbar(), 'name', 'ref');
        $neu = [];
        foreach ($eingaben as $ref => $e) {
            $ref = (string)$ref;
            if (!isset($bekannt[$ref]) && !isset($bisher[$ref])) {
                throw new EingabeFehler('Diesen Posten gibt es nicht (mehr). Bitte die Seite neu laden.');
            }
            $alt = $bisher[$ref] ?? array_fill(1, 12, 0);
            $monate = self::planmonate((array)$e, $alt, $bekannt[$ref] ?? $ref);
            if ($monate !== $alt) {
                $neu[$ref] = $monate;
            }
        }
        $this->schreiben($jahr, $neu);
    }

    private function schreiben(int $jahr, array $werte): void
    {
        if ($werte === []) {
            return;
        }
        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        $weg = $this->pdo->prepare('DELETE FROM kbs_ctl_budget_werte WHERE org_id = ? AND jahr = ? AND posten = ?');
        $neu = $this->pdo->prepare('INSERT INTO kbs_ctl_budget_werte (org_id, jahr, posten, monat, betrag) VALUES (?, ?, ?, ?, ?)');
        foreach ($werte as $ref => $monate) {
            $weg->execute([$this->orgId, $jahr, $ref]);
            if (array_sum($monate) === 0) {
                continue;
            }
            foreach ($monate as $m => $c) {
                $neu->execute([$this->orgId, $jahr, $ref, $m, Tresor::zu($this->orgId, Geld::fuerDb($c))]);
            }
        }
        if ($eigene) {
            $this->pdo->commit();
        }
    }

    /** Übernimmt das Ist des Vorjahres (mit Auf- oder Abschlag in Prozent) für Posten ohne Planwert. Gibt die Anzahl zurück. */
    public function vorjahrUebernehmen(int $jahr, string $prozent): int
    {
        $this->offenPflicht($jahr);
        $p = str_replace(',', '.', trim($prozent));
        $p = $p === '' ? '0' : $p;
        if (!is_numeric($p) || (float)$p < -90 || (float)$p > 500) {
            throw new EingabeFehler('Der Auf- oder Abschlag muss zwischen -90 und 500 % liegen.');
        }
        $vorhanden = $this->budget($jahr);
        $planbar = array_column($this->planbar(), null, 'ref');
        $neu = [];
        foreach ($this->ist($jahr - 1) as $ref => $z) {
            if (isset($vorhanden[$ref]) || !isset($planbar[$ref])) {
                continue;
            }
            $monate = array_map(fn($c) => max(0, (int)round($c * (100 + (float)$p) / 100)), $z['ist']);
            if (array_sum($monate) > 0) {
                $neu[$ref] = $monate;
            }
        }
        $this->schreiben($jahr, $neu);
        return count($neu);
    }

    public function freigeben(int $jahr, int $benutzerId): void
    {
        $this->offenPflicht($jahr);
        if ($this->budget($jahr) === []) {
            throw new EingabeFehler("Für {$jahr} gibt es noch keine Planwerte.");
        }
        $this->pdo->prepare('INSERT INTO kbs_ctl_budgets (org_id, jahr, freigegeben_am, freigegeben_von) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE freigegeben_am = VALUES(freigegeben_am), freigegeben_von = VALUES(freigegeben_von)')
            ->execute([$this->orgId, $jahr, date('Y-m-d H:i:s'), $benutzerId]);
    }

    public function freigabeAufheben(int $jahr): void
    {
        $this->pdo->prepare('UPDATE kbs_ctl_budgets SET freigegeben_am = NULL, freigegeben_von = NULL WHERE org_id = ? AND jahr = ?')
            ->execute([$this->orgId, $jahr]);
    }

    // ---------- Soll-Ist ----------

    /**
     * Soll-Ist-Vergleich bis zum Monat $bis mit Hochrechnung (Ist bisher + Plan der restlichen Monate).
     * @return array{zeilen:list<array>, summen:array<string,array<string,int>>, bis:int}
     */
    public function sollIst(int $jahr, int $bis): array
    {
        $bis = max(1, min(12, $bis));
        $budget = $this->budget($jahr);
        $leer = ['plan_bis' => 0, 'ist_bis' => 0, 'plan_jahr' => 0, 'prognose' => 0];
        $summen = ['ertrag' => $leer, 'aufwand' => $leer];
        $zeilen = [];
        foreach ($this->posten($jahr) as $p) {
            $plan = $budget[$p['ref']] ?? array_fill(1, 12, 0);
            $z = ['ref' => $p['ref'], 'name' => $p['name'], 'typ' => $p['typ'], 'geplant' => isset($budget[$p['ref']]),
                'plan_bis' => array_sum(array_slice($plan, 0, $bis)), 'ist_bis' => array_sum(array_slice($p['ist'], 0, $bis)), 'plan_jahr' => array_sum($plan)];
            $z['prognose'] = $z['ist_bis'] + $z['plan_jahr'] - $z['plan_bis'];
            $z['abw'] = $z['ist_bis'] - $z['plan_bis'];
            $z['abw_prozent'] = $z['plan_bis'] > 0 ? round($z['abw'] * 100 / $z['plan_bis'], 1) : null;
            $z['gut'] = $p['typ'] === 'ertrag' ? $z['abw'] >= 0 : $z['abw'] <= 0;
            foreach (array_keys($leer) as $k) {
                $summen[$p['typ']][$k] += $z[$k];
            }
            $zeilen[] = $z;
        }
        foreach (array_keys($leer) as $k) {
            $summen['ergebnis'][$k] = $summen['ertrag'][$k] - $summen['aufwand'][$k];
        }
        return ['zeilen' => $zeilen, 'summen' => $summen, 'bis' => $bis];
    }

    /** Plan und Ist des Ergebnisses je Monat (für das Diagramm). @return array<int, array{plan:int, ist:int}> */
    public function monatsverlauf(int $jahr, string $typ = 'aufwand'): array
    {
        $budget = $this->budget($jahr);
        $m = array_fill(1, 12, ['plan' => 0, 'ist' => 0]);
        foreach ($this->posten($jahr) as $p) {
            if ($p['typ'] !== $typ) {
                continue;
            }
            for ($i = 1; $i <= 12; $i++) {
                $m[$i]['ist'] += $p['ist'][$i];
                $m[$i]['plan'] += $budget[$p['ref']][$i] ?? 0;
            }
        }
        return $m;
    }

    // ---------- Liquidität ----------

    public function kontostand(): int
    {
        return $this->doppik ? (new DpAuswertung($this->pdo, $this->orgId))->liquiditaet() : (new Euer($this->pdo, $this->orgId))->liquiditaet();
    }

    /**
     * Vorschau über 13 Wochen ab $heute aus offenen Rechnungen, unbezahlten Eingangsrechnungen, Gehältern und
     * (abwählbar) Verträgen. Überfälliges zählt sofort.
     * @return array{start:int, mindestbestand:int, posten:list<array>, wochen:list<array>, fehlt:list<string>}
     */
    public function liquiditaet(array $org, ?string $heute = null, bool $vertraege = true): array
    {
        $heute ??= date('Y-m-d');
        $tag = new DateTimeImmutable($heute);
        $ende = $tag->modify('+' . (self::WOCHEN * 7 - 1) . ' days')->format('Y-m-d');
        $einstellungen = (new ControllingEinstellungen($this->pdo, $this->orgId))->lesen();
        $posten = [];
        $fehlt = [];
        $neu = function (string $datum, string $art, string $name, int $betrag, bool $ueberfaellig = false) use (&$posten, $heute, $ende): void {
            if ($betrag !== 0 && $datum <= $ende) {
                $posten[] = ['datum' => max($datum, $heute), 'art' => $art, 'name' => $name, 'betrag' => $betrag, 'ueberfaellig' => $ueberfaellig];
            }
        };

        if (Apps::an($org, 'rechnungen')) {
            foreach ((new Rechnungen($this->pdo, $this->orgId))->liste('offen') as $r) {
                // offen ist nur der Rest nach verrechneten Gutschriften (Gutschriften selbst liefert liste('offen') nicht)
                $neu($r['faellig_am'], 'rechnung', trim(($r['nummer'] ?? '') . ' ' . self::kunde($r)), $r['offen_betrag'], $r['faellig_am'] < $heute);
            }
        } else {
            $fehlt[] = 'Rechnungen';
        }

        if (Apps::an($org, 'eingangsrechnungen')) {
            foreach ((new Eingangsrechnungen($this->pdo, $this->orgId))->liste() as $r) {
                if ($r['status'] === 'bezahlt') {
                    continue;
                }
                $faellig = $r['faellig'] ?? (new DateTimeImmutable($r['datum']))->modify('+14 days')->format('Y-m-d');
                $neu($faellig, 'eingang', trim($r['firmenname'] . ' ' . $r['er_nummer']), -(int)$r['brutto_cent'], $faellig < $heute);
            }
        } else {
            $fehlt[] = 'Eingangsrechnungen';
        }

        // Monate, die der Vorschauzeitraum berührt
        $monate = [];
        for ($m = $tag->modify('first day of this month'); $m->format('Y-m-d') <= $ende; $m = $m->modify('+1 month')) {
            $monate[] = $m;
        }

        if (Apps::an($org, 'personal')) {
            $personal = new Personal($this->pdo, $this->orgId);
            $leute = $personal->mitarbeiterListe('');
            foreach ($monate as $m) {
                $zahltag = $m->modify('last day of this month')->format('Y-m-d');
                $gebucht = [];
                foreach ($personal->lohnliste($m->format('Y-m')) as $l) {
                    if (($l['buchung_art'] ?? null) !== null && $l['buchung_art'] !== '') {
                        $gebucht[(int)$l['mitarbeiter_id']] = true;
                    }
                }
                $summe = 0;
                foreach ($leute as $p) {
                    $dabei = ($p['eintritt'] === null || $p['eintritt'] <= $zahltag) && ($p['austritt'] === null || $p['austritt'] >= $m->format('Y-m-d'));
                    if ($dabei && !isset($gebucht[(int)$p['id']])) {
                        $summe += (int)round(Personal::gehalt($p) * (100 + $einstellungen['zuschlag']) / 100);
                    }
                }
                $neu($zahltag, 'gehalt', 'Gehälter ' . Ausgaben::MONAT[(int)$m->format('n')], -$summe);
            }
        } else {
            $fehlt[] = 'Personal (Gehälter)';
        }

        if (!Apps::an($org, 'vertraege')) {
            $fehlt[] = 'Verträge';
        } elseif ($vertraege) {
            $liste = (new Vertraege($this->pdo, $this->orgId))->liste($heute);
            foreach ($monate as $m) {
                $erster = $m->format('Y-m-d');
                if ($erster < $heute) {
                    continue;
                }
                $summe = 0;
                foreach ($liste as $v) {
                    $laeuft = $v['beginn'] <= $erster && ($v['ende'] === null || $v['ende'] >= $erster || (int)$v['verlaengerung_monate'] > 0);
                    if ($laeuft) {
                        $summe += (int)round((int)($v['volumen_cent'] ?? 0) / 12);
                    }
                }
                $neu($erster, 'vertrag', 'Verträge ' . Ausgaben::MONAT[(int)$m->format('n')] . ' (ein Zwölftel des Jahresvolumens)', -$summe);
            }
        }

        usort($posten, fn($a, $b) => [$a['datum'], $a['art']] <=> [$b['datum'], $b['art']]);
        $start = $this->kontostand();
        $saldo = $start;
        $wochen = [];
        for ($i = 0; $i < self::WOCHEN; $i++) {
            $von = $tag->modify('+' . ($i * 7) . ' days')->format('Y-m-d');
            $bis = $tag->modify('+' . ($i * 7 + 6) . ' days')->format('Y-m-d');
            $ein = $aus = 0;
            foreach ($posten as $p) {
                if ($p['datum'] >= $von && $p['datum'] <= $bis) {
                    $p['betrag'] > 0 ? $ein += $p['betrag'] : $aus -= $p['betrag'];
                }
            }
            $saldo += $ein - $aus;
            $wochen[] = ['von' => $von, 'bis' => $bis, 'ein' => $ein, 'aus' => $aus, 'saldo' => $saldo, 'warnung' => $saldo < $einstellungen['mindestbestand']];
        }
        return ['start' => $start, 'mindestbestand' => $einstellungen['mindestbestand'], 'posten' => $posten, 'wochen' => $wochen, 'fehlt' => $fehlt];
    }

    // ---------- Kennzahlen ----------

    /** Kennzahlen Januar bis $bis mit demselben Zeitraum des Vorjahres. */
    public function kennzahlen(int $jahr, int $bis): array
    {
        $bis = max(1, min(12, $bis));
        $summen = function (array $ist) use ($bis): array {
            $s = ['ertrag' => 0, 'aufwand' => 0];
            foreach ($ist as $p) {
                $s[$p['typ']] += array_sum(array_slice($p['ist'], 0, $bis));
            }
            return $s + ['ergebnis' => $s['ertrag'] - $s['aufwand']];
        };
        $ist = $this->ist($jahr);
        $s = $summen($ist);
        $monate = array_fill(1, 12, ['einnahmen' => 0, 'ausgaben' => 0]);
        $kosten = [];
        foreach ($ist as $p) {
            for ($m = 1; $m <= 12; $m++) {
                $monate[$m][$p['typ'] === 'ertrag' ? 'einnahmen' : 'ausgaben'] += $p['ist'][$m];
            }
            $betrag = array_sum(array_slice($p['ist'], 0, $bis));
            if ($p['typ'] === 'aufwand' && $betrag > 0) {
                $kosten[] = ['name' => $p['name'], 'betrag' => $betrag, 'anteil' => $s['ertrag'] > 0 ? round($betrag * 100 / $s['ertrag'], 1) : null];
            }
        }
        usort($kosten, fn($a, $b) => $b['betrag'] <=> $a['betrag']);
        $liquide = $this->kontostand();
        return $s + [
            'rendite' => $s['ertrag'] > 0 ? round($s['ergebnis'] * 100 / $s['ertrag'], 1) : null,
            'vorjahr' => $summen($this->ist($jahr - 1)),
            'monate' => $monate,
            'top' => array_slice($kosten, 0, 5),
            'liquide' => $liquide,
            'reichweite' => $s['aufwand'] > 0 ? round(max(0, $liquide) / ($s['aufwand'] / $bis), 1) : null,
            'bis' => $bis,
        ];
    }

    // ---------- Offene Posten ----------

    /** Name des Rechnungsempfängers (erste Zeile der Anschrift). */
    public static function kunde(array $rechnung): string
    {
        return trim(strtok((string)$rechnung['empfaenger'], "\n") ?: '');
    }

    /**
     * Altersstruktur der offenen Rechnungen zum Stichtag, je Kunde, dazu Zahlungsdauer und Verzug der in den zwölf Monaten
     * davor bezahlten Rechnungen (Mittelwerte in Tagen).
     */
    public function offenePosten(?string $stichtag = null): array
    {
        $stichtag ??= date('Y-m-d');
        $tag = new DateTimeImmutable($stichtag);
        $abstand = fn(string $von, string $bis): int => (int)(new DateTimeImmutable($von))->diff(new DateTimeImmutable($bis))->format('%r%a');
        $stufen = array_fill_keys(self::STUFEN, 0);
        $kunden = [];
        $summe = $ueber = 0;
        $dauer = $verzug = [];
        $jahrDavor = $tag->modify('-1 year')->format('Y-m-d');
        foreach ((new Rechnungen($this->pdo, $this->orgId))->liste() as $r) {
            if ($r['art'] === 'gutschrift') {
                continue; // Gutschriften sind weder Forderung noch Zahlungseingang
            }
            if ($r['status'] === 'bezahlt' && $r['bezahlt_am'] !== null && $r['bezahlt_am'] >= $jahrDavor && $r['bezahlt_am'] <= $stichtag) {
                $dauer[] = $abstand($r['datum'], $r['bezahlt_am']);
                $verzug[] = max(0, $abstand($r['faellig_am'], $r['bezahlt_am']));
            }
            if ($r['status'] !== 'offen') {
                continue;
            }
            $betrag = $r['offen_betrag'];
            $tage = $abstand($r['faellig_am'], $stichtag);
            $stufe = self::STUFEN[$tage <= 0 ? 0 : ($tage <= 30 ? 1 : ($tage <= 60 ? 2 : ($tage <= 90 ? 3 : 4)))];
            $stufen[$stufe] += $betrag;
            $summe += $betrag;
            $name = self::kunde($r);
            $schluessel = $r['kontakt_id'] !== null ? 'k' . $r['kontakt_id'] : 'n' . mb_strtolower($name);
            $kunden[$schluessel] ??= ['name' => $name, 'offen' => 0, 'ueberfaellig' => 0, 'anzahl' => 0, 'max_tage' => 0, 'rechnungen' => []];
            $kunden[$schluessel]['offen'] += $betrag;
            $kunden[$schluessel]['anzahl']++;
            $kunden[$schluessel]['max_tage'] = max($kunden[$schluessel]['max_tage'], $tage);
            $kunden[$schluessel]['rechnungen'][] = ['id' => (int)$r['id'], 'nummer' => (string)$r['nummer'], 'faellig' => $r['faellig_am'], 'betrag' => $betrag, 'tage' => max(0, $tage)];
            if ($tage > 0) {
                $kunden[$schluessel]['ueberfaellig'] += $betrag;
                $ueber += $betrag;
            }
        }
        $kunden = array_values($kunden);
        usort($kunden, fn($a, $b) => [$b['ueberfaellig'], $b['offen']] <=> [$a['ueberfaellig'], $a['offen']]);
        $mittel = fn(array $w): ?int => $w === [] ? null : (int)round(array_sum($w) / count($w));
        return ['stichtag' => $stichtag, 'summe' => $summe, 'ueberfaellig' => $ueber, 'stufen' => $stufen, 'kunden' => $kunden,
            'zahlungsdauer' => $mittel($dauer), 'verzug' => $mittel($verzug), 'bezahlt_anzahl' => count($dauer)];
    }

    // ---------- Vergleichswerte für die Simulation ----------

    /** Verzug (Tage nach Fälligkeit, nie negativ) der in den zwölf Monaten vor dem Stichtag bezahlten Rechnungen. @return list<int> */
    public function zahlungsverzuege(?string $stichtag = null): array
    {
        $stichtag ??= date('Y-m-d');
        $davor = (new DateTimeImmutable($stichtag))->modify('-1 year')->format('Y-m-d');
        $verzug = [];
        foreach ((new Rechnungen($this->pdo, $this->orgId))->liste() as $r) {
            if ($r['art'] === 'rechnung' && $r['status'] === 'bezahlt' && $r['bezahlt_am'] !== null && $r['bezahlt_am'] >= $davor && $r['bezahlt_am'] <= $stichtag) {
                $verzug[] = max(0, (int)(new DateTimeImmutable($r['faellig_am']))->diff(new DateTimeImmutable($r['bezahlt_am']))->format('%r%a'));
            }
        }
        return $verzug;
    }

    /**
     * Anteil der Rechnungen der zwölf Monate vor dem Stichtag (offen oder bezahlt), die noch offen und über 90 Tage überfällig sind.
     * @return array{anteil:float, n:int}
     */
    public function ausfallquote(?string $stichtag = null): array
    {
        $stichtag ??= date('Y-m-d');
        $tag = new DateTimeImmutable($stichtag);
        $davor = $tag->modify('-1 year')->format('Y-m-d');
        $grenze = $tag->modify('-90 days')->format('Y-m-d');
        $n = $faul = 0;
        foreach ((new Rechnungen($this->pdo, $this->orgId))->liste() as $r) {
            if ($r['art'] === 'gutschrift' || !in_array($r['status'], ['offen', 'bezahlt'], true) || $r['datum'] < $davor || $r['datum'] > $stichtag) {
                continue;
            }
            $n++;
            if ($r['status'] === 'offen' && $r['faellig_am'] < $grenze) {
                $faul++;
            }
        }
        return ['anteil' => $n > 0 ? $faul / $n : 0.0, 'n' => $n];
    }

    /**
     * Relative Abweichung (Ist − Budget) ÷ Budget der Aufwände je abgeschlossenem Monat mit Budget: im Jahr $jahr bis zum Vormonat
     * des Stichtags, im Jahr davor alle zwölf Monate.
     * @return list<float>
     */
    public function budgetAbweichungen(int $jahr, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $abweichungen = [];
        foreach ([$jahr, $jahr - 1] as $j) {
            $fertig = $j < (int)substr($heute, 0, 4) ? 12 : ($j === (int)substr($heute, 0, 4) ? (int)substr($heute, 5, 2) - 1 : 0);
            if ($fertig < 1) {
                continue;
            }
            $budget = $this->budget($j);
            $aufwand = array_filter($this->posten($j), fn($p) => $p['typ'] === 'aufwand');
            for ($m = 1; $m <= $fertig; $m++) {
                $soll = $ist = 0;
                foreach ($aufwand as $p) {
                    $soll += $budget[$p['ref']][$m] ?? 0;
                    $ist += $p['ist'][$m];
                }
                if ($soll > 0) {
                    $abweichungen[] = ($ist - $soll) / $soll;
                }
            }
        }
        return $abweichungen;
    }
}
