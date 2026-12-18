<?php
declare(strict_types=1);

/**
 * Anlagenverzeichnis und Abschreibungen der Doppelten Buchführung je Organisation.
 *
 * Das Verzeichnis ist die Quelle für den AfA-Plan: Restbuchwerte ergeben sich aus dem Plan, nicht aus den Kontosalden.
 * Gebucht wird je Anlage und Jahr eine Buchung (Soll AfA-Konto, Haben Anlagekonto). kbs_dp_anlagen_buchungen merkt sich,
 * was gebucht ist; eine im Journal stornierte Buchung zählt nicht mehr, das Jahr ist dann wieder offen.
 */
final class Anlagen
{
    public const METHODEN = ['linear' => 'Linear', 'degressiv' => 'Degressiv', 'gwg' => 'GWG (sofort)', 'sammel' => 'Sammelposten (5 Jahre)'];

    /** Degressive AfA ist nur für Anschaffungen in diesem Zeitraum erlaubt (höchstens 3 × linear und 30 %). */
    public const DEGRESSIV_VON = '2025-07-01';
    public const DEGRESSIV_BIS = '2027-12-31';

    /** Grenzen in Cent netto; Kleinunternehmer erfassen brutto, für sie gelten die Grenzen samt 19 %. */
    private const GWG_MAX = 80000;
    private const SAMMEL_AB = 25000;
    private const SAMMEL_MAX = 100000;

    private const VERLUSTKONTO = ['skr03' => ['2320', 'Verluste aus dem Abgang von Gegenständen des Anlagevermögens'], 'skr04' => ['6900', 'Verluste aus dem Abgang von Gegenständen des Anlagevermögens']];
    private const ERTRAGSKONTO = ['skr03' => ['2720', 'Erträge aus dem Abgang von Gegenständen des Anlagevermögens'], 'skr04' => ['4900', 'Erträge aus dem Abgang von Gegenständen des Anlagevermögens']];

    private const AFA_KONTEN = [
        'skr03' => ['immateriell' => '4822', 'sachanlagen' => '4830', 'gebaeude' => '4831', 'kfz' => '4832', 'gwg' => '4855', 'sammel' => '4862'],
        'skr04' => ['immateriell' => '6200', 'sachanlagen' => '6220', 'gebaeude' => '6221', 'kfz' => '6222', 'gwg' => '6260', 'sammel' => '6264'],
    ];
    private const AFA_NAMEN = [
        'immateriell' => 'Abschreibungen auf immaterielle Vermögensgegenstände', 'sachanlagen' => 'Abschreibungen auf Sachanlagen (ohne AfA auf Kfz und Gebäude)',
        'gebaeude' => 'Abschreibungen auf Gebäude', 'kfz' => 'Abschreibungen auf Kfz', 'gwg' => 'Sofortabschreibung geringwertiger Wirtschaftsgüter',
        'sammel' => 'Abschreibungen auf den Sammelposten Wirtschaftsgüter',
    ];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Höchste Kontonummer des Anlagevermögens im Kontenrahmen. */
    public static function anlageBis(string $rahmen): string
    {
        return $rahmen === 'skr03' ? '0599' : '0999';
    }

    // ---------- Rechnung ----------

    /**
     * AfA-Plan in Cent je Kalenderjahr. Mit $abgang endet er im Abgangsjahr mit den vollen Monaten vor dem Abgang;
     * GWG sind dann schon abgeschrieben, der Sammelposten läuft unverändert weiter.
     * @return array<int,int>
     */
    public static function plan(string $methode, int $betrag, string $datum, int $nd, ?string $abgang = null): array
    {
        $jahr = (int)substr($datum, 0, 4);
        $monat = (int)substr($datum, 5, 2);
        if ($methode === 'gwg') {
            return [$jahr => $betrag];
        }
        $plan = [];
        if ($methode === 'sammel') {
            $rest = $betrag;
            for ($i = 0; $i < 5; $i++) {
                $teil = $i === 4 ? $rest : (int)round($betrag / 5);
                $plan[$jahr + $i] = $teil;
                $rest -= $teil;
            }
            return $plan;
        }
        $rest = $betrag;
        $restMonate = $nd * 12;
        $satz = min(3 / $nd, 0.30);
        for ($j = $jahr; $restMonate > 0 && $rest > 0; $j++) {
            $monate = min($j === $jahr ? 13 - $monat : 12, $restMonate);
            if ($monate === $restMonate) {
                $teil = $rest;
            } elseif ($methode === 'degressiv') {
                $teil = (int)round(max($rest * $monate / $restMonate, $rest * $satz * $monate / 12));
            } else {
                $teil = (int)round($betrag * $monate / ($nd * 12));
            }
            $teil = min($teil, $rest);
            if ($abgang !== null && $j === (int)substr($abgang, 0, 4)) {
                $genutzt = max(0, (int)substr($abgang, 5, 2) - ($j === $jahr ? $monat : 1));
                $plan[$j] = (int)round($teil * min($genutzt, $monate) / $monate);
                return $plan;
            }
            $plan[$j] = $teil;
            $rest -= $teil;
            $restMonate -= $monate;
        }
        return $plan;
    }

    /** Plan einer gespeicherten Anlage. */
    public static function planVon(array $a, ?string $abgang = null): array
    {
        return self::plan($a['methode'], Geld::ausDb($a['betrag']), $a['datum'], (int)$a['nd'], $abgang ?? $a['abgang_am']);
    }

    /** Das übliche AfA-Konto zu Methode und Anlagekonto. */
    public static function afaKontoVorschlag(string $rahmen, string $methode, string $anlageKonto): string
    {
        return self::AFA_KONTEN[$rahmen][self::afaArt($rahmen, $methode, $anlageKonto)];
    }

    private static function afaArt(string $rahmen, string $methode, string $konto): string
    {
        if ($methode === 'gwg' || $methode === 'sammel') {
            return $methode;
        }
        [$immateriell, $gebaeude, $kfz] = $rahmen === 'skr03'
            ? [['0010', '0049'], ['0050', '0199'], ['0320', '0379']]
            : [['0100', '0199'], ['0200', '0399'], ['0520', '0569']];
        $in = fn(array $b) => $konto >= $b[0] && $konto <= $b[1];
        return match (true) {
            $in($immateriell) => 'immateriell',
            $in($gebaeude) => 'gebaeude',
            $in($kfz) => 'kfz',
            default => 'sachanlagen',
        };
    }

    // ---------- Lesen ----------

    public function liste(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_dp_anlagen WHERE org_id = ? ORDER BY datum, id');
        $stmt->execute([$this->orgId]);
        return $stmt->fetchAll();
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_dp_anlagen WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public static function anzahl(PDO $pdo, int $orgId): int
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM kbs_dp_anlagen WHERE org_id = ?');
        $stmt->execute([$orgId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Gültige (nicht stornierte) Buchungen einer Anlage.
     * @return list<array{jahr:int, art:string, betrag:int, buchung_id:int, belegnummer:string}>
     */
    public function buchungen(int $anlageId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.jahr, a.art, a.betrag, a.buchung_id, b.belegnummer FROM kbs_dp_anlagen_buchungen a
             JOIN kbs_dp_buchungen b ON b.id = a.buchung_id
             WHERE a.anlage_id = ? AND a.org_id = ? AND NOT EXISTS (SELECT 1 FROM kbs_dp_buchungen s WHERE s.storno_von_id = a.buchung_id)
             ORDER BY a.jahr, a.id'
        );
        $stmt->execute([$anlageId, $this->orgId]);
        return array_map(fn($z) => ['jahr' => (int)$z['jahr'], 'art' => $z['art'], 'betrag' => Geld::ausDb($z['betrag']),
            'buchung_id' => (int)$z['buchung_id'], 'belegnummer' => $z['belegnummer']], $stmt->fetchAll());
    }

    private function afaGebucht(int $anlageId, int $jahr): bool
    {
        foreach ($this->buchungen($anlageId) as $b) {
            if ($b['art'] === 'afa' && $b['jahr'] === $jahr) {
                return true;
            }
        }
        return false;
    }

    /** Noch nicht gebuchte AfA eines Jahres. @return list<array{anlage:array, betrag:int}> */
    public function vorschau(int $jahr): array
    {
        $aus = [];
        foreach ($this->liste() as $a) {
            $betrag = self::planVon($a)[$jahr] ?? 0;
            if ($betrag > 0 && !$this->afaGebucht((int)$a['id'], $jahr)) {
                $aus[] = ['anlage' => $a, 'betrag' => $betrag];
            }
        }
        return $aus;
    }

    /** Frühere Jahre mit offenem (nicht gesperrtem) Geschäftsjahr, in denen noch AfA fehlt. @return list<int> */
    public function offeneJahreVor(int $jahr): array
    {
        $offen = [];
        foreach ((new DpJahre($this->pdo, $this->orgId))->liste() as $j) {
            if ((int)$j['jahr'] < $jahr && (int)$j['gesperrt'] === 0 && $this->vorschau((int)$j['jahr']) !== []) {
                $offen[] = (int)$j['jahr'];
            }
        }
        sort($offen);
        return $offen;
    }

    /**
     * Anlagenspiegel eines Jahres (Cent) nach Plan: AfA vor dem Jahr, AfA im Jahr, Abgang (Restbuchwert), Restbuchwert.
     * Vor der Anschaffung und nach dem Abgangsjahr erscheint eine Anlage nicht.
     */
    public function spiegel(int $jahr): array
    {
        $aus = [];
        foreach ($this->liste() as $a) {
            $abgangJahr = $a['abgang_am'] !== null ? (int)substr($a['abgang_am'], 0, 4) : null;
            // Der Sammelposten bleibt auch nach dem Abgang im Verzeichnis, bis er abgeschrieben ist
            $weg = $abgangJahr !== null && $a['methode'] !== 'sammel';
            if ((int)substr($a['datum'], 0, 4) > $jahr || ($weg && $abgangJahr < $jahr)) {
                continue;
            }
            $ak = Geld::ausDb($a['betrag']);
            $vorher = $imJahr = 0;
            foreach (self::planVon($a) as $j => $teil) {
                if ($j < $jahr) {
                    $vorher += $teil;
                } elseif ($j === $jahr) {
                    $imJahr = $teil;
                }
            }
            $abgang = $weg && $abgangJahr === $jahr ? $ak - $vorher - $imJahr : 0;
            $aus[] = ['anlage' => $a, 'ak' => $ak, 'afa_vorher' => $vorher, 'afa' => $imJahr, 'abgang' => $abgang, 'rest' => $ak - $vorher - $imJahr - $abgang,
                'gebucht' => $this->afaGebucht((int)$a['id'], $jahr)];
        }
        return $aus;
    }

    // ---------- Speichern ----------

    /** $d: bezeichnung, datum, betrag (Cent), methode, nd (Jahre), anlage_konto, afa_konto (leer = Vorschlag). */
    private function pruefen(array $d, int $id = 0): array
    {
        $bezeichnung = trim((string)($d['bezeichnung'] ?? ''));
        if ($bezeichnung === '' || mb_strlen($bezeichnung) > 120) {
            throw new EingabeFehler('Bitte eine Bezeichnung angeben (höchstens 120 Zeichen).');
        }
        $datum = (string)($d['datum'] ?? '');
        $t = DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
        if ($t === false || $t->format('Y-m-d') !== $datum || $datum < '1990-01-01' || $datum > '2100-12-31') {
            throw new EingabeFehler('Bitte ein gültiges Anschaffungsdatum angeben.');
        }
        $betrag = (int)($d['betrag'] ?? 0);
        if ($betrag <= 0 || $betrag > Geld::MAX_CENT) {
            throw new EingabeFehler('Die Anschaffungskosten müssen größer als 0 sein.');
        }
        $methode = (string)($d['methode'] ?? '');
        if (!isset(self::METHODEN[$methode])) {
            throw new EingabeFehler('Bitte eine Abschreibungsart wählen.');
        }
        $faktor = $this->grenzfaktor();
        if ($methode === 'gwg') {
            if ($betrag > self::GWG_MAX * $faktor) {
                throw new EingabeFehler('Geringwertige Wirtschaftsgüter dürfen höchstens ' . Geld::format((int)round(self::GWG_MAX * $faktor), true) . ' kosten (800 € netto).');
            }
            $nd = 1;
        } elseif ($methode === 'sammel') {
            if ($betrag <= self::SAMMEL_AB * $faktor || $betrag > self::SAMMEL_MAX * $faktor) {
                throw new EingabeFehler('In den Sammelposten gehören nur Güter über 250 € bis 1.000 € netto.');
            }
            $nd = 5;
        } else {
            $nd = (int)($d['nd'] ?? 0);
            if ($nd < 1 || $nd > 100) {
                throw new EingabeFehler('Bitte eine Nutzungsdauer von 1 bis 100 Jahren angeben.');
            }
        }
        if ($methode === 'degressiv' && ($datum < self::DEGRESSIV_VON || $datum > self::DEGRESSIV_BIS)) {
            throw new EingabeFehler('Degressive AfA gibt es nur für bewegliche Güter, die vom 01.07.2025 bis 31.12.2027 angeschafft wurden.');
        }
        $this->pruefeWahlrecht($methode, $betrag, (int)substr($datum, 0, 4), $id);

        $konten = new DpKonten($this->pdo, $this->orgId);
        $rahmen = Kontenrahmen::fuerOrgId($this->pdo, $this->orgId);
        $anlage = $konten->nachNummer($this->nummer($d['anlage_konto'] ?? ''));
        if ($anlage === null || (int)$anlage['aktiv'] !== 1 || $anlage['art'] !== 'aktiv' || $anlage['nummer'] > self::anlageBis($rahmen)) {
            throw new EingabeFehler('Bitte ein aktives Anlagekonto wählen (Anlagevermögen, Konten 0000–' . self::anlageBis($rahmen) . ').');
        }
        $nummer = $this->nummer($d['afa_konto'] ?? '');
        if ($nummer === '') {
            $art = self::afaArt($rahmen, $methode, $anlage['nummer']);
            $nummer = $this->konto(self::AFA_KONTEN[$rahmen][$art], self::AFA_NAMEN[$art], 'aufwand');
        }
        $afa = $konten->nachNummer($nummer);
        if ($afa === null || (int)$afa['aktiv'] !== 1 || $afa['art'] !== 'aufwand') {
            throw new EingabeFehler('Bitte ein aktives Aufwandskonto für die AfA wählen.');
        }
        return ['bezeichnung' => $bezeichnung, 'datum' => $datum, 'betrag' => Geld::fuerDb($betrag), 'methode' => $methode, 'nd' => $nd,
            'anlage_konto' => $anlage['nummer'], 'afa_konto' => $afa['nummer']];
    }

    /** Je Anschaffungsjahr entweder Sammelposten oder GWG über 250 € – nicht beides. */
    private function pruefeWahlrecht(string $methode, int $betrag, int $jahr, int $id): void
    {
        $ab = self::SAMMEL_AB * $this->grenzfaktor();
        $gwg = fn(string $m, int $cent) => $m === 'gwg' && $cent > $ab;
        if ($methode !== 'sammel' && !$gwg($methode, $betrag)) {
            return;
        }
        foreach ($this->liste() as $a) {
            if ((int)$a['id'] === $id || (int)substr($a['datum'], 0, 4) !== $jahr) {
                continue;
            }
            if (($methode === 'sammel' && $gwg($a['methode'], Geld::ausDb($a['betrag']))) || ($methode !== 'sammel' && $a['methode'] === 'sammel')) {
                throw new EingabeFehler("Für $jahr gilt das Wahlrecht einheitlich: entweder Sammelposten oder GWG über 250 € – „{$a['bezeichnung']}“ ist schon anders erfasst.");
            }
        }
    }

    private function grenzfaktor(): float
    {
        $stmt = $this->pdo->prepare('SELECT kleinunternehmer FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$this->orgId]);
        return (int)$stmt->fetchColumn() === 1 ? 1.19 : 1.0;
    }

    private function nummer(mixed $eingabe): string
    {
        $text = trim((string)$eingabe);
        return DpKonten::nummerAusText($text) ?? $text;
    }

    /** Legt ein Standardkonto an, falls der Kontenplan der Organisation es noch nicht hat. */
    private function konto(string $nummer, string $name, string $art): string
    {
        $konten = new DpKonten($this->pdo, $this->orgId);
        if ($konten->nachNummer($nummer) === null) {
            $konten->anlegen($nummer, $name, $art);
        }
        return $nummer;
    }

    public function anlegen(array $d): int
    {
        $w = $this->pruefen($d);
        $w['nummer'] = sprintf('AN-%04d', Zaehler::naechste($this->pdo, $this->orgId, 'dp_anlage', 0));
        $w = Tresor::werteZu($this->orgId, 'kbs_dp_anlagen', $w);
        $spalten = array_keys($w);
        $this->pdo->prepare('INSERT INTO kbs_dp_anlagen (org_id, ' . implode(', ', $spalten) . ') VALUES (?, ' . implode(', ', array_fill(0, count($spalten), '?')) . ')')
            ->execute([$this->orgId, ...array_values($w)]);
        return (int)$this->pdo->lastInsertId();
    }

    public function aendern(int $id, array $d): void
    {
        $this->unberuehrt($id);
        $w = Tresor::werteZu($this->orgId, 'kbs_dp_anlagen', $this->pruefen($d, $id));
        $sets = implode(', ', array_map(fn($s) => "$s = ?", array_keys($w)));
        $this->pdo->prepare("UPDATE kbs_dp_anlagen SET $sets WHERE id = ? AND org_id = ?")->execute([...array_values($w), $id, $this->orgId]);
    }

    public function loeschen(int $id): void
    {
        $this->unberuehrt($id);
        $this->pdo->prepare('DELETE FROM kbs_dp_anlagen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    private function unberuehrt(int $id): void
    {
        $a = $this->nachId($id) ?? throw new EingabeFehler('Anlage nicht gefunden.');
        if ($this->buchungen($id) !== [] || $a['abgang_am'] !== null) {
            throw new EingabeFehler('Zu dieser Anlage ist schon etwas gebucht. Bitte zuerst im Journal stornieren bzw. den Abgang zurücknehmen.');
        }
    }

    // ---------- Buchen ----------

    /** Bucht die offene AfA eines Jahres zum 31.12. und gibt die Anzahl der Buchungen zurück. */
    public function buchen(int $jahr): int
    {
        return $this->inTransaktion(function () use ($jahr): int {
            $offen = $this->vorschau($jahr);
            foreach ($offen as ['anlage' => $a, 'betrag' => $betrag]) {
                $this->afaBuchen($a, $jahr, $betrag, "$jahr-12-31");
            }
            return count($offen);
        });
    }

    /**
     * Abgang (Verkauf, Verschrottung): AfA bis zum Vormonat, Restbuchwert als Verlust ausbuchen, auf Wunsch den
     * Verkaufserlös (brutto) gegen ein Geldkonto buchen. Beim Sammelposten bleibt der Pool, es zählt nur der Erlös.
     */
    public function abgang(int $id, string $datum, int $erloes = 0, string $geldkonto = ''): void
    {
        $this->inTransaktion(function () use ($id, $datum, $erloes, $geldkonto): void {
            $a = $this->nachId($id) ?? throw new EingabeFehler('Anlage nicht gefunden.');
            if ($a['abgang_am'] !== null) {
                throw new EingabeFehler('Der Abgang ist schon erfasst.');
            }
            $t = DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
            if ($t === false || $t->format('Y-m-d') !== $datum || $datum < $a['datum']) {
                throw new EingabeFehler('Bitte ein Abgangsdatum ab der Anschaffung angeben.');
            }
            if ($erloes < 0 || $erloes > Geld::MAX_CENT) {
                throw new EingabeFehler('Der Verkaufserlös ist ungültig.');
            }
            $jahr = (int)$t->format('Y');
            $rahmen = Kontenrahmen::fuerOrgId($this->pdo, $this->orgId);
            $buchungen = new DpBuchungen($this->pdo, $this->orgId);
            $name = $a['bezeichnung'] . ' (' . $a['nummer'] . ')';
            if ($a['methode'] !== 'sammel') {
                foreach ($this->buchungen($id) as $b) {
                    if ($b['art'] === 'afa' && $b['jahr'] >= $jahr) {
                        throw new EingabeFehler("Die AfA {$b['jahr']} ist bereits gebucht ({$b['belegnummer']}). Bitte diese Buchung zuerst im Journal stornieren.");
                    }
                }
                $plan = self::planVon($a, $datum);
                if (($plan[$jahr] ?? 0) > 0) {
                    $this->afaBuchen($a, $jahr, $plan[$jahr], $datum);
                }
                $rest = Geld::ausDb($a['betrag']) - array_sum(array_filter($plan, fn($j) => $j <= $jahr, ARRAY_FILTER_USE_KEY));
                if ($rest > 0) {
                    $verlust = $this->konto(...[...self::VERLUSTKONTO[$rahmen], 'aufwand']);
                    $bid = $buchungen->buchen($datum, mb_substr("Anlagenabgang: $name", 0, 255),
                        [['konto' => $verlust, 'soll' => $rest, 'haben' => 0], ['konto' => $a['anlage_konto'], 'soll' => 0, 'haben' => $rest]]);
                    $this->merken($id, $jahr, 'abgang', $bid, $rest);
                }
            }
            if ($erloes > 0) {
                $klein = $this->grenzfaktor() > 1;
                $ertrag = $this->konto(...[...self::ERTRAGSKONTO[$rahmen], 'ertrag']);
                $bid = $buchungen->buchen($datum, mb_substr("Verkauf Anlage: $name", 0, 255), [
                    ['konto' => $this->nummer($geldkonto), 'soll' => $erloes, 'haben' => 0],
                    ['konto' => $ertrag, 'soll' => 0, 'haben' => $erloes, 'ust' => $klein ? '' : 'ust19'],
                ]);
                $this->merken($id, $jahr, 'erloes', $bid, $erloes);
            }
            $this->pdo->prepare('UPDATE kbs_dp_anlagen SET abgang_am = ? WHERE id = ? AND org_id = ?')->execute([$datum, $id, $this->orgId]);
        });
    }

    /** Nimmt den Abgang zurück: seine Buchungen werden storniert. */
    public function abgangZuruecknehmen(int $id): void
    {
        $this->inTransaktion(function () use ($id): void {
            $a = $this->nachId($id) ?? throw new EingabeFehler('Anlage nicht gefunden.');
            if ($a['abgang_am'] === null) {
                throw new EingabeFehler('Für diese Anlage ist kein Abgang erfasst.');
            }
            $jahr = (int)substr($a['abgang_am'], 0, 4);
            $buchungen = new DpBuchungen($this->pdo, $this->orgId);
            foreach ($this->buchungen($id) as $b) {
                $gehoertDazu = $b['art'] !== 'afa' || $a['methode'] !== 'sammel';
                if ($b['jahr'] === $jahr && $gehoertDazu) {
                    $buchungen->stornieren($b['buchung_id']);
                }
            }
            $this->pdo->prepare('UPDATE kbs_dp_anlagen SET abgang_am = NULL WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        });
    }

    private function afaBuchen(array $a, int $jahr, int $betrag, string $datum): void
    {
        $bid = (new DpBuchungen($this->pdo, $this->orgId))->buchen($datum, mb_substr("AfA $jahr: {$a['bezeichnung']} ({$a['nummer']})", 0, 255),
            [['konto' => $a['afa_konto'], 'soll' => $betrag, 'haben' => 0], ['konto' => $a['anlage_konto'], 'soll' => 0, 'haben' => $betrag]]);
        $this->merken((int)$a['id'], $jahr, 'afa', $bid, $betrag);
    }

    private function merken(int $anlageId, int $jahr, string $art, int $buchungId, int $betrag): void
    {
        // Ein früherer, stornierter Eintrag macht Platz; ein gültiger verletzt den eindeutigen Schlüssel (kein Doppelbuchen)
        $this->pdo->prepare('DELETE FROM kbs_dp_anlagen_buchungen WHERE anlage_id = ? AND org_id = ? AND jahr = ? AND art = ?
            AND EXISTS (SELECT 1 FROM kbs_dp_buchungen s WHERE s.storno_von_id = kbs_dp_anlagen_buchungen.buchung_id)')
            ->execute([$anlageId, $this->orgId, $jahr, $art]);
        $this->pdo->prepare('INSERT INTO kbs_dp_anlagen_buchungen (org_id, anlage_id, jahr, art, buchung_id, betrag) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $anlageId, $jahr, $art, $buchungId, Tresor::zu($this->orgId, Geld::fuerDb($betrag))]);
    }

    private function inTransaktion(callable $f): mixed
    {
        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            $ergebnis = $f();
            if ($eigene) {
                $this->pdo->commit();
            }
            return $ergebnis;
        } catch (Throwable $e) {
            if ($eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e instanceof PDOException && $e->getCode() === '23000') {
                throw new EingabeFehler('Das wurde gerade schon gebucht. Bitte die Seite neu laden.');
            }
            throw $e;
        }
    }
}
