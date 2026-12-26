<?php
declare(strict_types=1);

/**
 * Projektcontrolling: interne Kostensätze je Benutzer (0 = Standard), optionale Planwerte je Projekt (Erlös, Stunden,
 * Sachkosten), Nachkalkulation mit Deckungsbeitrag, Endkostenprognose nach der Fertigstellungswert-Methode, nicht
 * abgerechnete Leistungen und Auslastung. Beträge in Cent, Stunden als Dezimalzahl. Der Stundensatz am Projekt bleibt
 * der Verkaufspreis; für Kosten zählt der interne Satz.
 */
final class ControllingProjekt
{
    /** Ab diesem Verhältnis von erwarteten zu geplanten Kosten wird gewarnt. */
    public const WARNUNG = 1.1;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    private function benutzerNamen(): array
    {
        return array_column((new Benutzer($this->pdo, $this->orgId))->liste(), 'name', 'id');
    }

    // ---------- Kostensätze ----------

    /** @return array<int,int> [Benutzer-ID (0 = Standard) => Cent je Stunde] */
    public function kostensaetze(): array
    {
        $stmt = $this->pdo->prepare('SELECT benutzer_id, satz FROM kbs_ctl_kostensaetze WHERE org_id = ? ORDER BY benutzer_id');
        $stmt->execute([$this->orgId]);
        $s = [];
        foreach ($stmt->fetchAll() as $z) {
            $s[(int)$z['benutzer_id']] = Geld::ausDb($z['satz']);
        }
        return $s;
    }

    public function satz(int $benutzerId): int
    {
        $s = $this->kostensaetze();
        return $s[$benutzerId] ?? $s[0] ?? 0;
    }

    /** Eingaben [Benutzer-ID => Betrag als Text]; leer entfernt den Satz. */
    public function kostensaetzeSpeichern(array $eingaben): void
    {
        $namen = $this->benutzerNamen();
        $neu = [];
        foreach ($eingaben as $id => $text) {
            $id = (int)$id;
            if ($id !== 0 && !isset($namen[$id])) {
                throw new EingabeFehler('Unbekannter Benutzer.');
            }
            $text = trim((string)$text);
            $c = $text === '' ? null : Geld::parse($text);
            if ($c !== null && ($c < 0 || $c > 10000000)) {
                throw new EingabeFehler('Ein Kostensatz darf nicht negativ und höchstens 100.000 € sein.');
            }
            $neu[$id] = $c;
        }
        $weg = $this->pdo->prepare('DELETE FROM kbs_ctl_kostensaetze WHERE org_id = ? AND benutzer_id = ?');
        $ein = $this->pdo->prepare('INSERT INTO kbs_ctl_kostensaetze (org_id, benutzer_id, satz) VALUES (?, ?, ?)');
        $this->pdo->beginTransaction();
        foreach ($neu as $id => $c) {
            $weg->execute([$this->orgId, $id]);
            if ($c !== null) {
                $ein->execute([$this->orgId, $id, Tresor::zu($this->orgId, Geld::fuerDb($c))]);
            }
        }
        $this->pdo->commit();
    }

    /**
     * Vorschlag je Benutzer mit verknüpftem Mitarbeiter: Monatsgehalt plus Zuschlag je Arbeitsstunde im Monatsmittel.
     * Nur mit Zugriff auf die Personal-App. @return array<int,int> [Benutzer-ID => Cent]
     */
    public function vorschlaege(array $org): array
    {
        if (!Apps::an($org, 'personal')) {
            return [];
        }
        $zuschlag = (new ControllingEinstellungen($this->pdo, $this->orgId))->lesen()['zuschlag'];
        $v = [];
        foreach ((new Personal($this->pdo, $this->orgId))->mitarbeiterListe('aktiv') as $m) {
            $stunden = (float)$m['wochenstunden'] * 52 / 12;
            if ($m['benutzer_id'] !== null && $stunden > 0 && Personal::gehalt($m) > 0) {
                $v[(int)$m['benutzer_id']] = (int)round(Personal::gehalt($m) * (100 + $zuschlag) / 100 / $stunden);
            }
        }
        return $v;
    }

    // ---------- Planwerte je Projekt ----------

    private static function planZeile(array $z): array
    {
        $cent = fn(string $w) => $w === '' ? null : Geld::ausDb($w);
        return ['planerloes' => $cent((string)$z['planerloes']), 'planstunden' => (string)$z['planstunden'] === '' ? null : (float)$z['planstunden'],
            'plansachkosten' => $cent((string)$z['plansachkosten'])];
    }

    /** @return array<int, array{planerloes:?int, planstunden:?float, plansachkosten:?int}> [Projekt-ID => Plan] */
    private function plaene(): array
    {
        $stmt = $this->pdo->prepare('SELECT projekt_id, planerloes, planstunden, plansachkosten FROM kbs_ctl_projektplaene WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $p = [];
        foreach ($stmt->fetchAll() as $z) {
            $p[(int)$z['projekt_id']] = self::planZeile($z);
        }
        return $p;
    }

    public function plan(int $projektId): ?array
    {
        return $this->plaene()[$projektId] ?? null;
    }

    public function planSpeichern(int $projektId, array $d): void
    {
        (new Projekte($this->pdo, $this->orgId))->nachId($projektId) ?? throw new EingabeFehler('Projekt nicht gefunden.');
        $betrag = function (string $feld, string $name) use ($d): string {
            $t = trim((string)($d[$feld] ?? ''));
            if ($t === '') {
                return '';
            }
            $c = Geld::parse($t);
            if ($c < 0 || $c > Geld::MAX_CENT) {
                throw new EingabeFehler("{$name} darf nicht negativ sein.");
            }
            return Geld::fuerDb($c);
        };
        $erloes = $betrag('planerloes', 'Planerlös');
        $sach = $betrag('plansachkosten', 'Plan-Sachkosten');
        $stunden = str_replace(',', '.', trim((string)($d['planstunden'] ?? '')));
        if ($stunden !== '' && (!preg_match('/^\d{1,6}(\.\d{1,2})?$/D', $stunden))) {
            throw new EingabeFehler('Die Planstunden müssen eine Zahl sein (z. B. 120 oder 7,5).');
        }
        $this->pdo->prepare('DELETE FROM kbs_ctl_projektplaene WHERE org_id = ? AND projekt_id = ?')->execute([$this->orgId, $projektId]);
        if ($erloes . $sach . $stunden === '') {
            return;
        }
        $this->pdo->prepare('INSERT INTO kbs_ctl_projektplaene (org_id, projekt_id, planerloes, planstunden, plansachkosten) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $projektId, Tresor::zu($this->orgId, $erloes), Tresor::zu($this->orgId, $stunden), Tresor::zu($this->orgId, $sach)]);
    }

    // ---------- Nachkalkulation ----------

    /** Stunden (in Hundertsteln) je Projekt und Benutzer. */
    private function stundenJeProjekt(): array
    {
        $stmt = $this->pdo->prepare('SELECT projekt_id, benutzer_id, stunden FROM kbs_zeiten WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $s = [];
        foreach ($stmt->fetchAll() as $z) {
            $p = (int)$z['projekt_id'];
            $b = (int)($z['benutzer_id'] ?? 0);
            $s[$p][$b] = ($s[$p][$b] ?? 0) + Geld::ausDb($z['stunden']);
        }
        return $s;
    }

    /**
     * Nachkalkulation aller Projekte: Erlös (gestellte Rechnungen netto), Stundenkosten zum internen Satz, Sachkosten
     * laut Projekt, Deckungsbeitrag und – wenn geplant – Planwerte (Plankosten = Planstunden × Standardsatz + Sachkosten).
     */
    public function nachkalkulation(string $status = ''): array
    {
        $saetze = $this->kostensaetze();
        $standard = $saetze[0] ?? 0;
        $stunden = $this->stundenJeProjekt();
        $plaene = $this->plaene();
        $reisen = $this->reisekostenJeProjekt();
        $stmt = $this->pdo->prepare("SELECT projekt_id, netto FROM kbs_rechnungen WHERE org_id = ? AND projekt_id IS NOT NULL AND status IN ('offen', 'bezahlt')");
        $stmt->execute([$this->orgId]);
        $erloese = [];
        foreach ($stmt->fetchAll() as $r) {
            $erloese[(int)$r['projekt_id']] = ($erloese[(int)$r['projekt_id']] ?? 0) + Geld::ausDb($r['netto']);
        }
        $zeilen = [];
        $summe = ['erloes' => 0, 'stundenkosten' => 0, 'sachkosten' => 0, 'reisekosten' => 0, 'db' => 0];
        $ohneSatz = false;
        foreach ((new Projekte($this->pdo, $this->orgId))->liste($status) as $p) {
            $id = (int)$p['id'];
            $h = 0;
            $kosten = 0.0;
            $fehlt = false;
            foreach ($stunden[$id] ?? [] as $b => $hundertstel) {
                $satz = $saetze[$b] ?? $standard;
                $fehlt = $fehlt || ($satz === 0 && !isset($saetze[$b]) && !isset($saetze[0]));
                $h += $hundertstel;
                $kosten += $hundertstel / 100 * $satz;
            }
            $plan = $plaene[$id] ?? null;
            $z = ['id' => $id, 'kuerzel' => (string)$p['kuerzel'], 'name' => (string)$p['name'], 'kunde' => $p['kunde'], 'status' => $p['status'], 'projektart' => $p['projektart'],
                'erloes' => $erloese[$id] ?? 0, 'stunden' => (float)($h / 100), 'stundenkosten' => (int)round($kosten), 'sachkosten' => $p['kosten_ist_cent'],
                'reisekosten' => $reisen[$id] ?? 0,
                'plan' => $plan, 'plankosten' => null, 'planerloes' => $plan['planerloes'] ?? null, 'plan_db' => null, 'ohne_satz' => $fehlt];
            $z['db'] = $z['erloes'] - $z['stundenkosten'] - $z['sachkosten'] - $z['reisekosten'];
            $z['marge'] = $z['erloes'] > 0 ? round($z['db'] * 100 / $z['erloes'], 1) : null;
            if ($plan !== null && ($plan['planstunden'] !== null || $plan['plansachkosten'] !== null)) {
                $z['plankosten'] = (int)round(($plan['planstunden'] ?? 0) * $standard) + ($plan['plansachkosten'] ?? 0);
            }
            if ($z['planerloes'] !== null && $z['plankosten'] !== null) {
                $z['plan_db'] = $z['planerloes'] - $z['plankosten'];
            }
            foreach (array_keys($summe) as $k) {
                $summe[$k] += $z[$k];
            }
            $ohneSatz = $ohneSatz || $fehlt;
            $zeilen[] = $z;
        }
        return ['zeilen' => $zeilen, 'summe' => $summe, 'ohne_satz' => $ohneSatz];
    }

    /** Reisekosten freigegebener Abrechnungen je Projekt, netto in Cent (auch von der Firma bezahlte Posten). @return array<int,int> */
    private function reisekostenJeProjekt(): array
    {
        $stmt = $this->pdo->prepare("SELECT r.projekt_id, p.betrag_cent, p.gekuerzt_cent, p.steuer, p.gekuerzt_steuer FROM kbs_reise_posten p
            JOIN kbs_reisen r ON r.id = p.reise_id AND r.org_id = p.org_id
            WHERE p.org_id = ? AND r.projekt_id IS NOT NULL AND r.status IN ('freigegeben', 'erledigt')");
        $stmt->execute([$this->orgId]);
        $summen = [];
        foreach ($stmt->fetchAll() as $p) {
            $netto = ReiseRechner::betrag($p);
            foreach (ReiseRechner::steuer($p) as $satz => $brutto) {
                $netto -= (int)round($brutto * $satz / (100 + $satz));
            }
            $summen[(int)$p['projekt_id']] = ($summen[(int)$p['projekt_id']] ?? 0) + $netto;
        }
        return $summen;
    }

    // ---------- Endkostenprognose ----------

    /**
     * Fertigstellungswert-Methode für nicht abgeschlossene Projekte: Plankosten (sonst Projektbudget) × Fortschritt ist der
     * Fertigstellungswert; Ist-Kosten geteilt durch den Fortschritt ergeben die erwarteten Endkosten.
     */
    public function prognose(?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $projekte = array_column((new Projekte($this->pdo, $this->orgId))->liste('laufend'), null, 'id');
        $zeilen = [];
        $ohne = [];
        foreach ($this->nachkalkulation('laufend')['zeilen'] as $z) {
            $p = $projekte[$z['id']];
            $bac = $z['plankosten'] ?? $p['budget_cent'];
            if ($bac <= 0) {
                $ohne[] = ['id' => $z['id'], 'name' => $z['name'], 'ist' => $z['stundenkosten'] + $z['sachkosten'] + $z['reisekosten']];
                continue;
            }
            $fortschritt = max(0, min(100, (int)$p['fortschritt']));
            $ist = $z['stundenkosten'] + $z['sachkosten'] + $z['reisekosten'];
            $ev = (int)round($bac * $fortschritt / 100);
            $eac = $fortschritt > 0 ? (int)round($ist * 100 / $fortschritt) : null;
            $soll = null;
            if (!empty($p['start']) && !empty($p['ende']) && $p['ende'] > $p['start']) {
                $tag = fn(string $d) => (new DateTimeImmutable($d))->getTimestamp();
                $soll = (int)round(max(0, min(1, ($tag($heute) - $tag($p['start'])) / ($tag($p['ende']) - $tag($p['start'])))) * 100);
            }
            $planstunden = $z['plan']['planstunden'] ?? null;
            $zeilen[] = ['id' => $z['id'], 'kuerzel' => $z['kuerzel'], 'name' => $z['name'], 'fortschritt' => $fortschritt, 'bac' => $bac, 'aus_budget' => $z['plankosten'] === null,
                'ev' => $ev, 'ist' => $ist, 'eac' => $eac, 'abweichung' => $eac === null ? null : $eac - $bac,
                'cpi' => $ist > 0 ? round($ev / $ist, 2) : null, 'soll_fortschritt' => $soll, 'spi' => $soll > 0 ? round($fortschritt / $soll, 2) : null,
                'stundenquote' => $planstunden > 0 ? (int)round($z['stunden'] * 100 / $planstunden) : null,
                'warnung' => ($eac !== null && $eac > $bac * self::WARNUNG) || ($eac === null && $ist > $bac)];
        }
        usort($zeilen, fn($a, $b) => [$b['warnung'], $b['abweichung'] ?? 0] <=> [$a['warnung'], $a['abweichung'] ?? 0]);
        return ['zeilen' => $zeilen, 'ohne' => $ohne];
    }

    /**
     * Eingaben der Projektsimulation: die laufenden Projekte mit Plankosten oder Budget (wie prognose()) samt Start und Ende, dazu
     * als Vergleichswerte die relative Abweichung der Ist-Kosten von den Plankosten abgeschlossener Projekte.
     * @return array{projekte:list<array>, kosten_abweichung:list<float>}
     */
    public function simulationEingaben(?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $daten = array_column((new Projekte($this->pdo, $this->orgId))->liste('laufend'), null, 'id');
        $projekte = [];
        foreach ($this->prognose($heute)['zeilen'] as $z) {
            $p = $daten[$z['id']] ?? [];
            $projekte[] = ['id' => $z['id'], 'kuerzel' => $z['kuerzel'], 'name' => $z['name'], 'bac' => $z['bac'], 'ist' => $z['ist'], 'ev' => $z['ev'], 'cpi' => $z['cpi'],
                'fortschritt' => $z['fortschritt'], 'start' => !empty($p['start']) ? (string)$p['start'] : null, 'ende' => !empty($p['ende']) ? (string)$p['ende'] : null];
        }
        $abweichung = [];
        foreach ($this->nachkalkulation('abgeschlossen')['zeilen'] as $z) {
            if (($z['plankosten'] ?? 0) > 0) {
                $abweichung[] = ($z['stundenkosten'] + $z['sachkosten']) / $z['plankosten'] - 1;
            }
        }
        return ['projekte' => $projekte, 'kosten_abweichung' => $abweichung];
    }

    // ---------- Nicht abgerechnete Leistungen ----------

    /** Offene Zeiten der Kundenprojekte, bewertet mit dem Stundensatz (Verkaufspreis) des Projekts. */
    public function offeneLeistungen(): array
    {
        $proj = new Projekte($this->pdo, $this->orgId);
        $zeilen = [];
        foreach ($proj->liste('') as $p) {
            if ($p['projektart'] !== 'kunde') {
                continue;
            }
            $zeiten = $proj->offeneZeiten((int)$p['id']);
            if ($zeiten === []) {
                continue;
            }
            $hundertstel = array_sum(array_map(fn($z) => Geld::ausDb($z['stunden']), $zeiten));
            $satz = Geld::ausDb($p['stundensatz']);
            $zeilen[] = ['id' => (int)$p['id'], 'kuerzel' => (string)$p['kuerzel'], 'name' => (string)$p['name'], 'kunde' => $p['kunde'], 'stunden' => (float)($hundertstel / 100),
                'satz' => $satz, 'betrag' => (int)round($hundertstel / 100 * $satz), 'aelteste' => $zeiten[0]['datum'], 'anzahl' => count($zeiten)];
        }
        usort($zeilen, fn($a, $b) => $b['betrag'] <=> $a['betrag']);
        return ['zeilen' => $zeilen, 'summe' => array_sum(array_column($zeilen, 'betrag')), 'stunden' => (float)array_sum(array_column($zeilen, 'stunden'))];
    }

    // ---------- Auslastung ----------

    /** Arbeitszeit eines Mitarbeiters in einem Monat in Stunden (ohne Feiertage und genehmigte Abwesenheiten). */
    private static function kapazitaet(array $m, array $abwesend, string $erster, string $letzter, string $land): float
    {
        $von = max($erster, (string)($m['eintritt'] ?? $erster));
        $bis = min($letzter, (string)($m['austritt'] ?? $letzter));
        $woche = Personal::arbeitstageListe((string)$m['arbeitstage']);
        if ($von > $bis || $woche === []) {
            return 0.0;
        }
        $tage = Personal::arbeitstage($von, $bis, $woche, $land);
        foreach ($abwesend as $a) {
            $av = max($von, $a['von']);
            $ab = min($bis, $a['bis']);
            if ($av <= $ab) {
                $tage -= Personal::arbeitstage($av, $ab, $woche, $land, $av === $a['von'] && (int)$a['halb_beginn'] === 1, $ab === $a['bis'] && (int)$a['halb_ende'] === 1);
            }
        }
        return round(max(0, $tage) * (float)$m['wochenstunden'] / count($woche), 2);
    }

    /**
     * Erfasste Projektstunden je Benutzer und Monat bis $bis; Kapazität aus dem Personalstamm (nur mit Zugriff auf die
     * Personal-App). „Abrechenbar“ ist der Anteil der Stunden auf Kundenprojekten.
     */
    public function auslastung(array $org, int $jahr, int $bis): array
    {
        $bis = max(1, min(12, $bis));
        $stmt = $this->pdo->prepare('SELECT z.benutzer_id, z.datum, z.stunden, p.projektart FROM kbs_zeiten z JOIN kbs_projekte p ON p.id = z.projekt_id AND p.org_id = z.org_id
            WHERE z.org_id = ? AND z.datum BETWEEN ? AND ?');
        $stmt->execute([$this->orgId, "$jahr-01-01", (new DateTimeImmutable(sprintf('%04d-%02d-01', $jahr, $bis)))->format('Y-m-t')]);
        $ist = [];
        $kunde = [];
        foreach ($stmt->fetchAll() as $z) {
            $b = (int)($z['benutzer_id'] ?? 0);
            $m = (int)substr($z['datum'], 5, 2);
            $h = Geld::ausDb($z['stunden']);
            $ist[$b][$m] = ($ist[$b][$m] ?? 0) + $h;
            if ($z['projektart'] === 'kunde') {
                $kunde[$b] = ($kunde[$b] ?? 0) + $h;
            }
        }
        $kap = [];
        $personal = Apps::an($org, 'personal');
        if ($personal) {
            $pers = new Personal($this->pdo, $this->orgId);
            $land = $pers->einstellungen()['bundesland'];
            foreach ($pers->mitarbeiterListe('') as $m) {
                if ($m['benutzer_id'] === null) {
                    continue;
                }
                $abwesend = $pers->abwesenheiten((int)$m['id'], 'genehmigt', "$jahr-01-01", "$jahr-12-31");
                $werte = [];
                for ($i = 1; $i <= $bis; $i++) {
                    $erster = sprintf('%04d-%02d-01', $jahr, $i);
                    $werte[$i] = self::kapazitaet($m, $abwesend, $erster, (new DateTimeImmutable($erster))->format('Y-m-t'), $land);
                }
                if (array_sum($werte) > 0) {
                    $kap[(int)$m['benutzer_id']] = $werte;
                }
            }
        }
        $namen = $this->benutzerNamen();
        $zeilen = [];
        foreach (array_unique([...array_keys($ist), ...array_keys($kap)]) as $b) {
            $monate = [];
            for ($i = 1; $i <= $bis; $i++) {
                $monate[$i] = ['stunden' => (float)(($ist[$b][$i] ?? 0) / 100), 'kapazitaet' => isset($kap[$b]) ? (float)$kap[$b][$i] : null];
            }
            $summe = array_sum($ist[$b] ?? []);
            $k = isset($kap[$b]) ? (float)array_sum($kap[$b]) : null;
            $zeilen[] = ['benutzer_id' => (int)$b, 'name' => (string)($namen[$b] ?? 'Ohne Benutzer'), 'monate' => $monate, 'stunden' => (float)($summe / 100), 'kapazitaet' => $k,
                'auslastung' => $k > 0 ? round($summe / 100 * 100 / $k, 1) : null, 'abrechenbar' => $summe > 0 ? round(($kunde[$b] ?? 0) * 100 / $summe, 1) : null];
        }
        usort($zeilen, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return ['zeilen' => $zeilen, 'personal' => $personal, 'bis' => $bis];
    }
}
