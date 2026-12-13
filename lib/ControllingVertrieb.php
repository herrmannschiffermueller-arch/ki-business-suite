<?php
declare(strict_types=1);

/**
 * Vertriebscontrolling: monatliche Umsatzziele (Firma = Benutzer 0, optional je Benutzer), gemessen am Netto-Umsatz der
 * gestellten Rechnungen; Auftragseingang aus gewonnenen Chancen; Prognose aus der gewichteten Pipeline; Verkaufstrichter
 * aus dem Phasenprotokoll und ABC-Analyse der Kunden. Beträge in Cent.
 */
final class ControllingVertrieb
{
    /** Ab so vielen Tagen ohne Phasenwechsel gilt eine offene Chance als liegen geblieben. */
    public const LIEGT_TAGE = 30;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    private function benutzerNamen(): array
    {
        return array_column((new Benutzer($this->pdo, $this->orgId))->liste(), 'name', 'id');
    }

    private static function leer(): array
    {
        return array_fill(1, 12, 0);
    }

    // ---------- Ist ----------

    /** Gestellte Rechnungen (offen oder bezahlt) eines Jahres. */
    private function rechnungen(int $jahr): array
    {
        $stmt = $this->pdo->prepare("SELECT r.id, r.datum, r.netto, r.empfaenger, r.kontakt_id, r.chance_id, c.verantwortlich_id
            FROM kbs_rechnungen r LEFT JOIN kbs_crm_chancen c ON c.id = r.chance_id AND c.org_id = r.org_id
            WHERE r.org_id = ? AND r.status IN ('offen', 'bezahlt') AND r.datum BETWEEN ? AND ? ORDER BY r.datum, r.id");
        $stmt->execute([$this->orgId, "$jahr-01-01", "$jahr-12-31"]);
        return $stmt->fetchAll();
    }

    /**
     * Netto-Rechnungsumsatz je Monat: gesamt und je Verantwortlichem der zugehörigen Chance (0 = nicht zugeordnet).
     * @return array{firma:array<int,int>, je:array<int, array<int,int>>}
     */
    public function umsatz(int $jahr): array
    {
        $firma = self::leer();
        $je = [];
        foreach ($this->rechnungen($jahr) as $r) {
            $m = (int)substr($r['datum'], 5, 2);
            $wer = (int)($r['verantwortlich_id'] ?? 0);
            $betrag = Geld::ausDb($r['netto']);
            $firma[$m] += $betrag;
            $je[$wer] ??= self::leer();
            $je[$wer][$m] += $betrag;
        }
        return ['firma' => $firma, 'je' => $je];
    }

    /** Wert der im Jahr gewonnenen Chancen je Monat (Datum laut Phasenprotokoll, sonst letzte Änderung). */
    public function auftragseingang(int $jahr): array
    {
        $stmt = $this->pdo->prepare("SELECT c.wert, c.verantwortlich_id, COALESCE(
                (SELECT MAX(p.zeitpunkt) FROM kbs_crm_phasen p WHERE p.chance_id = c.id AND p.org_id = c.org_id AND p.nach = 'gewonnen'), c.geaendert_am) AS am
            FROM kbs_crm_chancen c WHERE c.org_id = ? AND c.phase = 'gewonnen'");
        $stmt->execute([$this->orgId]);
        $firma = self::leer();
        $je = [];
        foreach ($stmt->fetchAll() as $c) {
            if ((int)substr((string)$c['am'], 0, 4) !== $jahr) {
                continue;
            }
            $m = (int)substr((string)$c['am'], 5, 2);
            $wer = (int)($c['verantwortlich_id'] ?? 0);
            $betrag = Geld::ausDb($c['wert']);
            $firma[$m] += $betrag;
            $je[$wer] ??= self::leer();
            $je[$wer][$m] += $betrag;
        }
        return ['firma' => $firma, 'je' => $je];
    }

    // ---------- Ziele ----------

    /** @return array<int, array<int,int>> [Benutzer-ID (0 = Firma) => [1..12 => Cent]] */
    public function ziele(int $jahr): array
    {
        $stmt = $this->pdo->prepare('SELECT benutzer_id, monat, betrag FROM kbs_ctl_ziele WHERE org_id = ? AND jahr = ? ORDER BY benutzer_id, monat');
        $stmt->execute([$this->orgId, $jahr]);
        $z = [];
        foreach ($stmt->fetchAll() as $r) {
            $z[(int)$r['benutzer_id']] ??= self::leer();
            $z[(int)$r['benutzer_id']][(int)$r['monat']] = Geld::ausDb($r['betrag']);
        }
        return $z;
    }

    /** Eingaben [Benutzer-ID => Formularzeile, siehe ControllingFinanz::planmonate()]. */
    public function zieleSpeichern(int $jahr, array $eingaben): void
    {
        ControllingFinanz::jahrPruefen($jahr);
        $bisher = $this->ziele($jahr);
        $namen = $this->benutzerNamen();
        $neu = [];
        foreach ($eingaben as $id => $e) {
            $id = (int)$id;
            if ($id !== 0 && !isset($namen[$id])) {
                throw new EingabeFehler('Unbekannter Benutzer.');
            }
            $alt = $bisher[$id] ?? self::leer();
            $monate = ControllingFinanz::planmonate((array)$e, $alt, $id === 0 ? 'Firma' : (string)$namen[$id]);
            if ($monate !== $alt) {
                $neu[$id] = $monate;
            }
        }
        $weg = $this->pdo->prepare('DELETE FROM kbs_ctl_ziele WHERE org_id = ? AND jahr = ? AND benutzer_id = ?');
        $ein = $this->pdo->prepare('INSERT INTO kbs_ctl_ziele (org_id, jahr, benutzer_id, monat, betrag) VALUES (?, ?, ?, ?, ?)');
        $this->pdo->beginTransaction();
        foreach ($neu as $id => $monate) {
            $weg->execute([$this->orgId, $jahr, $id]);
            if (array_sum($monate) === 0) {
                continue;
            }
            foreach ($monate as $m => $c) {
                $ein->execute([$this->orgId, $jahr, $id, $m, Tresor::zu($this->orgId, Geld::fuerDb($c))]);
            }
        }
        $this->pdo->commit();
    }

    /** Ziel und Ist bis zum Monat $bis, für die Firma und je Person (nur mit Ziel, Umsatz oder Auftragseingang). */
    public function zielerreichung(int $jahr, int $bis): array
    {
        $bis = max(1, min(12, $bis));
        $ziele = $this->ziele($jahr);
        $umsatz = $this->umsatz($jahr);
        $auftrag = $this->auftragseingang($jahr);
        $namen = $this->benutzerNamen();
        $zeile = function (int $id, string $name, array $ziel, array $ist, array $ae) use ($bis): array {
            $zielBis = array_sum(array_slice($ziel, 0, $bis));
            $istBis = array_sum(array_slice($ist, 0, $bis));
            return ['benutzer_id' => $id, 'name' => $name, 'ziel_bis' => $zielBis, 'ist_bis' => $istBis, 'ziel_jahr' => array_sum($ziel), 'ist_jahr' => array_sum($ist),
                'quote' => $zielBis > 0 ? round($istBis * 100 / $zielBis, 1) : null, 'auftrag_bis' => array_sum(array_slice($ae, 0, $bis))];
        };
        $firma = $zeile(0, 'Firma gesamt', $ziele[0] ?? self::leer(), $umsatz['firma'], $auftrag['firma']);
        $ids = array_unique([...array_keys($ziele), ...array_keys($umsatz['je']), ...array_keys($auftrag['je'])]);
        $zeilen = [];
        $summePersonen = 0;
        foreach ($ids as $id) {
            $z = $zeile((int)$id, $id === 0 ? 'Nicht zugeordnet' : (string)($namen[$id] ?? 'Ehemaliger Benutzer'), $id === 0 ? self::leer() : ($ziele[$id] ?? self::leer()),
                $umsatz['je'][$id] ?? self::leer(), $auftrag['je'][$id] ?? self::leer());
            $summePersonen += $z['ziel_jahr'];
            $zeilen[] = $z;
        }
        usort($zeilen, fn($a, $b) => [$a['benutzer_id'] === 0, -$a['ist_bis']] <=> [$b['benutzer_id'] === 0, -$b['ist_bis']]);
        $monate = [];
        for ($m = 1; $m <= 12; $m++) {
            $monate[$m] = ['ziel' => $ziele[0][$m] ?? 0, 'ist' => $umsatz['firma'][$m]];
        }
        return ['firma' => $firma, 'zeilen' => $zeilen, 'summe_personen' => $summePersonen, 'monate' => $monate, 'bis' => $bis];
    }

    // ---------- Pipeline ----------

    /** Offene Chancen mit gewichtetem Wert und Tagen seit dem letzten Phasenwechsel. */
    private function offeneChancen(string $heute): array
    {
        $stmt = $this->pdo->prepare('SELECT chance_id, MAX(zeitpunkt) FROM kbs_crm_phasen WHERE org_id = ? GROUP BY chance_id');
        $stmt->execute([$this->orgId]);
        $seit = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $liste = [];
        foreach ((new Crm($this->pdo, $this->orgId))->liste('', 'offen') as $c) {
            $wert = Geld::ausDb($c['wert']);
            $stand = substr((string)($seit[$c['id']] ?? $c['geaendert_am']), 0, 10);
            $liste[] = ['id' => (int)$c['id'], 'titel' => (string)$c['titel'], 'kunde' => Crm::firmaName($c), 'phase' => $c['phase'], 'wert' => $wert,
                'wahrscheinlichkeit' => (int)$c['wahrscheinlichkeit'], 'gewichtet' => (int)round($wert * (int)$c['wahrscheinlichkeit'] / 100),
                'erwartet_am' => $c['erwartet_am'], 'schritt' => (string)$c['naechster_schritt'], 'schritt_am' => $c['naechster_schritt_am'],
                'verantwortlich' => (string)($c['verantwortlich'] ?? ''), 'tage' => max(0, (int)(new DateTimeImmutable($stand))->diff(new DateTimeImmutable($heute))->format('%r%a'))];
        }
        return $liste;
    }

    /** Chancen, zu denen schon eine gestellte Rechnung existiert (Schlüssel = Chance-ID). @return array<int,int> */
    private function abgerechneteChancen(): array
    {
        $stmt = $this->pdo->prepare("SELECT DISTINCT chance_id FROM kbs_rechnungen WHERE org_id = ? AND chance_id IS NOT NULL AND status IN ('offen', 'bezahlt')");
        $stmt->execute([$this->orgId]);
        return array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Jahresprognose: Ist-Umsatz plus gewichtete offene Chancen nach erwartetem Abschluss. Überfällige Termine zählen im
     * laufenden Monat; Chancen ohne Termin stehen gesondert; bereits abgerechnete Chancen zählen nicht doppelt.
     */
    public function prognose(int $jahr, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $umsatz = $this->umsatz($jahr);
        $abgerechnet = $this->abgerechneteChancen();
        $monate = [];
        for ($m = 1; $m <= 12; $m++) {
            $monate[$m] = ['ist' => $umsatz['firma'][$m], 'pipeline' => 0];
        }
        $chancen = [];
        $ohne = ['anzahl' => 0, 'wert' => 0, 'gewichtet' => 0];
        foreach ($this->offeneChancen($heute) as $c) {
            if (isset($abgerechnet[$c['id']])) {
                continue;
            }
            if ($c['erwartet_am'] === null) {
                $ohne['anzahl']++;
                $ohne['wert'] += $c['wert'];
                $ohne['gewichtet'] += $c['gewichtet'];
                continue;
            }
            $wann = max($c['erwartet_am'], $heute);
            if ((int)substr($wann, 0, 4) !== $jahr) {
                continue;
            }
            $monate[(int)substr($wann, 5, 2)]['pipeline'] += $c['gewichtet'];
            $chancen[] = $c + ['ueberfaellig' => $c['erwartet_am'] < $heute];
        }
        usort($chancen, fn($a, $b) => $b['gewichtet'] <=> $a['gewichtet']);
        $ist = array_sum($umsatz['firma']);
        $pipeline = array_sum(array_column($monate, 'pipeline'));
        $ziel = array_sum($this->ziele($jahr)[0] ?? self::leer());
        return ['ist' => $ist, 'pipeline' => $pipeline, 'prognose' => $ist + $pipeline, 'ziel' => $ziel,
            'deckung' => $ziel > 0 ? round(($ist + $pipeline) * 100 / $ziel, 1) : null, 'monate' => $monate, 'chancen' => $chancen, 'ohne_datum' => $ohne];
    }

    /**
     * Eingaben der Umsatzsimulation: Ist-Umsatz, Jahresziel, die einrechenbaren offenen Chancen (Filter wie in prognose():
     * nicht abgerechnet, mit Termin, Termin im Jahr, überfällige Termine zählen ab heute) und Vergleichswerte zur Schätzung
     * der Streuungen: Tage zwischen erwartetem und tatsächlichem Gewinn gewonnener Chancen sowie die relative Abweichung
     * zwischen Rechnungsnetto und Chancenwert.
     * @return array{ist:int, ist_monate:array<int,int>, ziel:int, chancen:list<array>, termin_tage:list<int>, wert_abweichung:list<float>}
     */
    public function simulationEingaben(int $jahr, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $umsatz = $this->umsatz($jahr);
        $abgerechnet = $this->abgerechneteChancen();
        $chancen = [];
        foreach ($this->offeneChancen($heute) as $c) {
            if (isset($abgerechnet[$c['id']]) || $c['erwartet_am'] === null) {
                continue;
            }
            $wann = max($c['erwartet_am'], $heute);
            if ((int)substr($wann, 0, 4) !== $jahr) {
                continue;
            }
            $chancen[] = ['id' => $c['id'], 'titel' => $c['titel'], 'kunde' => $c['kunde'], 'wert' => $c['wert'], 'wahrscheinlichkeit' => $c['wahrscheinlichkeit'], 'erwartet_am' => $wann];
        }
        $stmt = $this->pdo->prepare("SELECT c.erwartet_am, COALESCE(
                (SELECT MAX(p.zeitpunkt) FROM kbs_crm_phasen p WHERE p.chance_id = c.id AND p.org_id = c.org_id AND p.nach = 'gewonnen'), c.geaendert_am) AS am
            FROM kbs_crm_chancen c WHERE c.org_id = ? AND c.phase = 'gewonnen' AND c.erwartet_am IS NOT NULL");
        $stmt->execute([$this->orgId]);
        $tage = [];
        foreach ($stmt->fetchAll() as $c) {
            $tage[] = (int)(new DateTimeImmutable($c['erwartet_am']))->diff(new DateTimeImmutable(substr((string)$c['am'], 0, 10)))->format('%r%a');
        }
        $stmt = $this->pdo->prepare("SELECT c.id, c.wert, r.netto FROM kbs_crm_chancen c JOIN kbs_rechnungen r ON r.chance_id = c.id AND r.org_id = c.org_id
            WHERE c.org_id = ? AND c.phase = 'gewonnen' AND r.status IN ('offen', 'bezahlt')");
        $stmt->execute([$this->orgId]);
        $je = [];
        foreach ($stmt->fetchAll() as $z) {
            $je[(int)$z['id']] ??= ['wert' => Geld::ausDb($z['wert']), 'netto' => 0];
            $je[(int)$z['id']]['netto'] += Geld::ausDb($z['netto']);
        }
        $abweichung = [];
        foreach ($je as $z) {
            if ($z['wert'] > 0) {
                $abweichung[] = $z['netto'] / $z['wert'] - 1;
            }
        }
        return ['ist' => array_sum($umsatz['firma']), 'ist_monate' => $umsatz['firma'], 'ziel' => array_sum($this->ziele($jahr)[0] ?? self::leer()),
            'chancen' => $chancen, 'termin_tage' => $tage, 'wert_abweichung' => $abweichung];
    }

    /**
     * Verkaufstrichter: offene Chancen je Phase mit mittlerer Verweildauer (abgeschlossene Aufenthalte laut Protokoll),
     * Abschlussquote der im Jahr entschiedenen Chancen, liegen gebliebene Chancen und überfällige nächste Schritte.
     */
    public function trichter(int $jahr, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $offen = $this->offeneChancen($heute);
        $stmt = $this->pdo->prepare('SELECT chance_id, nach, zeitpunkt FROM kbs_crm_phasen WHERE org_id = ? ORDER BY chance_id, zeitpunkt, id');
        $stmt->execute([$this->orgId]);
        $dauer = [];
        $vorher = null;
        foreach ($stmt->fetchAll() as $z) {
            if ($vorher !== null && $vorher['chance_id'] === $z['chance_id']) {
                $dauer[$vorher['nach']][] = (new DateTimeImmutable($vorher['zeitpunkt']))->diff(new DateTimeImmutable($z['zeitpunkt']))->days;
            }
            $vorher = $z;
        }
        $phasen = [];
        foreach (Crm::OFFEN as $p) {
            $hier = array_filter($offen, fn($c) => $c['phase'] === $p);
            $phasen[] = ['phase' => $p, 'name' => Crm::PHASEN[$p][0], 'anzahl' => count($hier), 'wert' => array_sum(array_column($hier, 'wert')),
                'gewichtet' => array_sum(array_column($hier, 'gewichtet')), 'tage' => isset($dauer[$p]) ? (int)round(array_sum($dauer[$p]) / count($dauer[$p])) : null];
        }
        $stmt = $this->pdo->prepare("SELECT c.phase, c.wert, COALESCE(
                (SELECT MAX(p.zeitpunkt) FROM kbs_crm_phasen p WHERE p.chance_id = c.id AND p.org_id = c.org_id AND p.nach = c.phase), c.geaendert_am) AS am
            FROM kbs_crm_chancen c WHERE c.org_id = ? AND c.phase IN ('gewonnen', 'verloren')");
        $stmt->execute([$this->orgId]);
        $n = ['gewonnen' => 0, 'verloren' => 0];
        $w = ['gewonnen' => 0, 'verloren' => 0];
        foreach ($stmt->fetchAll() as $c) {
            if ((int)substr((string)$c['am'], 0, 4) === $jahr) {
                $n[$c['phase']]++;
                $w[$c['phase']] += Geld::ausDb($c['wert']);
            }
        }
        $liegen = array_values(array_filter($offen, fn($c) => $c['tage'] > self::LIEGT_TAGE));
        usort($liegen, fn($a, $b) => $b['tage'] <=> $a['tage']);
        $schritte = array_values(array_filter($offen, fn($c) => $c['schritt_am'] !== null && $c['schritt_am'] < $heute));
        usort($schritte, fn($a, $b) => $a['schritt_am'] <=> $b['schritt_am']);
        return ['phasen' => $phasen, 'gewonnen' => $n['gewonnen'], 'verloren' => $n['verloren'], 'gewonnen_wert' => $w['gewonnen'], 'verloren_wert' => $w['verloren'],
            'quote' => array_sum($n) > 0 ? round($n['gewonnen'] * 100 / array_sum($n), 1) : null,
            'quote_wert' => array_sum($w) > 0 ? round($w['gewonnen'] * 100 / array_sum($w), 1) : null,
            'liegen' => $liegen, 'schritte' => $schritte];
    }

    // ---------- Kunden ----------

    private function jeKunde(int $jahr): array
    {
        $liste = [];
        foreach ($this->rechnungen($jahr) as $r) {
            $name = ControllingFinanz::kunde($r);
            $s = $r['kontakt_id'] !== null ? 'k' . $r['kontakt_id'] : 'n' . mb_strtolower($name);
            $liste[$s] ??= ['name' => $name, 'kontakt_id' => $r['kontakt_id'] !== null ? (int)$r['kontakt_id'] : null, 'umsatz' => 0, 'anzahl' => 0, 'letzte' => ''];
            $liste[$s]['name'] = $name;
            $liste[$s]['umsatz'] += Geld::ausDb($r['netto']);
            $liste[$s]['anzahl']++;
            $liste[$s]['letzte'] = $r['datum'];
        }
        return $liste;
    }

    /** ABC-Analyse (A bis 80 % des Umsatzes, B bis 95 %, C Rest), Vorjahresvergleich, Konzentration und ausgebliebene Kunden. */
    public function kunden(int $jahr): array
    {
        $jetzt = $this->jeKunde($jahr);
        $davor = $this->jeKunde($jahr - 1);
        uasort($jetzt, fn($a, $b) => $b['umsatz'] <=> $a['umsatz']);
        $summe = array_sum(array_column($jetzt, 'umsatz'));
        $kumuliert = 0;
        $liste = [];
        foreach ($jetzt as $s => $k) {
            $vor = $summe > 0 ? $kumuliert * 100 / $summe : 100;
            $kumuliert += $k['umsatz'];
            $v = $davor[$s]['umsatz'] ?? 0;
            $liste[] = $k + ['klasse' => $vor < 80 ? 'A' : ($vor < 95 ? 'B' : 'C'), 'anteil' => $summe > 0 ? round($k['umsatz'] * 100 / $summe, 1) : 0.0,
                'vorjahr' => $v, 'veraenderung' => $v > 0 ? round(($k['umsatz'] - $v) * 100 / $v, 1) : null];
        }
        $verloren = [];
        foreach (array_diff_key($davor, $jetzt) as $k) {
            $verloren[] = ['name' => $k['name'], 'vorjahr' => $k['umsatz'], 'letzte' => $k['letzte']];
        }
        usort($verloren, fn($a, $b) => $b['vorjahr'] <=> $a['vorjahr']);
        $anteil = fn(int $n) => $summe > 0 ? round(array_sum(array_column(array_slice($liste, 0, $n), 'umsatz')) * 100 / $summe, 1) : null;
        return ['summe' => $summe, 'vorjahr' => array_sum(array_column($davor, 'umsatz')), 'kunden' => $liste, 'verloren' => $verloren, 'top1' => $anteil(1), 'top3' => $anteil(3)];
    }
}
