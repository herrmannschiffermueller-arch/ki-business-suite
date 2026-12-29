<?php
declare(strict_types=1);

/**
 * Rechnungen je Organisation: Entwurf → gestellt (offen, mit Nummer RE-00001-Jahr, unveränderlich) → bezahlt (bucht in die FIBU)
 * oder storniert. Bei doppelter Buchführung bucht schon das Stellen die Forderung (Forderungen an Erlöse/USt), der
 * Zahlungseingang dann Bank an Forderungen; bei der EÜR wird erst der Zahlungseingang gebucht (Zuflussprinzip).
 * Gestellte Rechnungen lassen sich mit PDF-Anhang über das Postfach der Organisation per E-Mail versenden.
 * Positionen mit Menge × Einzelpreis (netto) und Steuersatz; Kleinunternehmer ohne Umsatzsteuer.
 * Gutschriften (art = 'gutschrift', nur Plattform-Abrechnung) korrigieren eine gestellte Rechnung (bezug_id): Nummer aus
 * demselben Kreis, negative Beträge; zu einer offenen Rechnung sofort verrechnet, sonst offen bis zur Auszahlung.
 */
final class Rechnungen
{
    public const STATUS = ['entwurf' => 'Entwurf', 'offen' => 'Offen', 'bezahlt' => 'Bezahlt', 'storniert' => 'Storniert'];
    public const SAETZE = [19, 7, 0];
    /** Grund für 0 % Umsatzsteuer (E-Rechnung und PDF); Kleinunternehmer brauchen keinen. */
    public const UST0_GRUENDE = ['' => '– bitte wählen –', 'par4' => 'Steuerfrei nach § 4 UStG', 'reverse' => 'Reverse-Charge (§ 13b UStG)',
        'ig' => 'Innergemeinschaftliche Lieferung', 'ausfuhr' => 'Ausfuhr in ein Drittland', 'nicht_steuerbar' => 'Nicht steuerbar'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    private function org(): array
    {
        return (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new RuntimeException('Organisation fehlt.');
    }

    /**
     * Rechnungen der Organisation. Gutschriften sind nie offene Forderung: „offen“ und „ueberfaellig“ enthalten sie nicht.
     * Jede Zeile trägt offen_betrag (Cent): Brutto plus die damit verrechneten Gutschriften (negativ).
     */
    public function liste(string $status = '', string $suche = '', ?int $jahr = null, ?int $kontaktId = null): array
    {
        $sql = 'SELECT r.*, k.firma_id FROM kbs_rechnungen r LEFT JOIN kbs_kontakte k ON k.id = r.kontakt_id AND k.org_id = r.org_id WHERE r.org_id = ?';
        $p = [$this->orgId];
        if ($status === 'ueberfaellig') {
            $sql .= " AND r.status = 'offen' AND r.art = 'rechnung' AND r.faellig_am < CURDATE()";
        } elseif ($status === 'offen') {
            $sql .= " AND r.status = 'offen' AND r.art = 'rechnung'";
        } elseif (isset(self::STATUS[$status])) {
            $sql .= ' AND r.status = ?';
            $p[] = $status;
        }
        if ($jahr !== null) {
            $sql .= ' AND YEAR(r.datum) = ?';
            $p[] = $jahr;
        }
        if ($kontaktId !== null) {
            $sql .= ' AND (r.kontakt_id = ? OR k.firma_id = ?)';
            array_push($p, $kontaktId, $kontaktId);
        }
        $stmt = $this->pdo->prepare($sql . " ORDER BY FIELD(r.status, 'entwurf', 'offen', 'bezahlt', 'storniert'), r.datum DESC, r.id DESC");
        $stmt->execute($p);
        // Suche in PHP (verschlüsselte Spalten)
        $zeilen = array_values(array_filter($stmt->fetchAll(), fn($r) => Tresor::passt($suche, $r['nummer'], $r['empfaenger'], $r['betreff'])));
        $verrechnet = $this->verrechnetJeRechnung();
        foreach ($zeilen as &$z) {
            $z['offen_betrag'] = Geld::ausDb($z['brutto']) + ($verrechnet[(int)$z['id']] ?? 0);
        }
        unset($z);
        return $zeilen;
    }

    /** Bruttosumme (negativ, Cent) der mit der Rechnung verrechneten Gutschriften. */
    public function verrechnet(int $rechnungId): int
    {
        return $this->verrechnetJeRechnung()[$rechnungId] ?? 0;
    }

    /** Verrechnete Gutschriften je Ursprungsrechnung: [Rechnungs-ID => Bruttosumme (negativ, Cent)]. */
    private function verrechnetJeRechnung(): array
    {
        $stmt = $this->pdo->prepare("SELECT bezug_id, brutto FROM kbs_rechnungen WHERE org_id = ? AND art = 'gutschrift' AND verrechnet = 1 AND status <> 'storniert' AND bezug_id IS NOT NULL");
        $stmt->execute([$this->orgId]);
        $je = [];
        // Summen in PHP (die Beträge sind verschlüsselt)
        foreach ($stmt->fetchAll() as $g) {
            $je[(int)$g['bezug_id']] = ($je[(int)$g['bezug_id']] ?? 0) + Geld::ausDb($g['brutto']);
        }
        return $je;
    }

    /** Noch nicht gutgeschriebenes Netto (Cent) einer Rechnung: ihr Netto plus alle gestellten bzw. entworfenen, nicht stornierten Gutschriften. */
    private function restNetto(array $rechnung): int
    {
        $stmt = $this->pdo->prepare("SELECT netto FROM kbs_rechnungen WHERE org_id = ? AND art = 'gutschrift' AND bezug_id = ? AND status <> 'storniert'");
        $stmt->execute([$this->orgId, (int)$rechnung['id']]);
        return Geld::ausDb($rechnung['netto']) + array_sum(array_map(fn($g) => Geld::ausDb($g['netto']), $stmt->fetchAll()));
    }

    /**
     * Rechnungen, die für einen Auftrag stehen: gestellt, nicht storniert und nicht durch gestellte Gutschriften ganz aufgehoben.
     * @return list<array{id:int, kontakt_id:?int, chance_id:?int, datum:string, faellig_am:string, status:string}>
     */
    public function gueltige(): array
    {
        $stmt = $this->pdo->prepare("SELECT bezug_id, netto FROM kbs_rechnungen WHERE org_id = ? AND art = 'gutschrift' AND status IN ('offen','bezahlt') AND bezug_id IS NOT NULL");
        $stmt->execute([$this->orgId]);
        $gut = [];
        foreach ($stmt->fetchAll() as $g) {
            $gut[(int)$g['bezug_id']] = ($gut[(int)$g['bezug_id']] ?? 0) + Geld::ausDb($g['netto']);
        }
        $stmt = $this->pdo->prepare("SELECT id, kontakt_id, chance_id, datum, faellig_am, status, netto FROM kbs_rechnungen WHERE org_id = ? AND art = 'rechnung' AND status IN ('offen','bezahlt')");
        $stmt->execute([$this->orgId]);
        return array_values(array_filter($stmt->fetchAll(), fn(array $r) => !isset($gut[(int)$r['id']]) || Geld::ausDb($r['netto']) + $gut[(int)$r['id']] > 0));
    }

    /**
     * Legt eine Gutschrift (Rechnungskorrektur) zu einer gestellten Rechnung als Entwurf an: Kontakt und Steuersatz der
     * Ursprungsrechnung, eine Position mit Einzelpreis −$netto. Nur für die Plattform-Abrechnung, ohne Knopf in der App.
     */
    public function gutschriftAnlegen(int $rechnungId, int $netto, string $text, string $datum): int
    {
        $r = $this->nachId($rechnungId) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        if ($r['art'] === 'gutschrift') {
            throw new EingabeFehler('Zu einer Gutschrift gibt es keine Gutschrift.');
        }
        if ($r['status'] === 'entwurf') {
            throw new EingabeFehler('Eine Gutschrift gibt es nur zu gestellten Rechnungen.');
        }
        if ($r['status'] === 'storniert') {
            throw new EingabeFehler('Die Rechnung ist storniert.');
        }
        if ($netto <= 0) {
            throw new EingabeFehler('Der Betrag der Gutschrift muss größer als 0 sein.');
        }
        $rest = $this->restNetto($r);
        if ($netto > $rest) {
            throw new EingabeFehler('Die Gutschrift ist höher als der noch nicht gutgeschriebene Betrag der Rechnung (' . Geld::format($rest, true) . ' netto).');
        }
        // Steuersatz der Ursprungsrechnung (bei mehreren der höchste)
        $saetze = array_map('intval', array_column($r['positionen'], 'ust_satz'));
        $satz = $saetze === [] ? 19 : max($saetze);
        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            $id = $this->entwurfSpeichern(null, ['kontakt_id' => $r['kontakt_id'], 'datum' => $datum, 'faellig_am' => $datum,
                'betreff' => 'Gutschrift zur Rechnung ' . $r['nummer'] . ' vom ' . datumDe($r['datum']), 'leistungsdatum' => $r['leistungsdatum'],
                'einleitung' => 'wir schreiben Ihnen folgenden Betrag gut:'],
                [['text' => $text, 'menge' => '1', 'einheit' => 'pauschal', 'einzelpreis' => -$netto, 'ust_satz' => $satz]]);
            $this->pdo->prepare("UPDATE kbs_rechnungen SET art = 'gutschrift', bezug_id = ? WHERE id = ? AND org_id = ?")->execute([$rechnungId, $id, $this->orgId]);
            if ($eigene) {
                $this->pdo->commit();
            }
            return $id;
        } catch (Throwable $e) {
            if ($eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Status-Beschriftung: bei Gutschriften „Ausgezahlt“ bzw. „Verrechnet“ statt „Bezahlt“. */
    public static function statusText(array $r): string
    {
        if (($r['art'] ?? 'rechnung') === 'storno') {
            return 'Stornorechnung';
        }
        if (($r['art'] ?? 'rechnung') === 'gutschrift' && $r['status'] === 'bezahlt') {
            return (int)$r['verrechnet'] === 1 ? 'Verrechnet' : 'Ausgezahlt';
        }
        return self::STATUS[$r['status']] ?? $r['status'];
    }

    /** Ursprungsrechnung einer Gutschrift (null bei normalen Rechnungen). */
    public function bezug(array $r): ?array
    {
        return ($r['art'] ?? 'rechnung') !== 'rechnung' && $r['bezug_id'] !== null ? $this->nachId((int)$r['bezug_id']) : null;
    }

    /**
     * Vorzeichen für die Anzeige: Gutschrift und Stornorechnung sind gegenläufig gespeichert und werden positiv genannt.
     * Die Stornorechnung zu einer Gutschrift belastet wieder und ist deshalb schon positiv gespeichert.
     */
    public function vorzeichen(array $r): int
    {
        return match ($r['art'] ?? 'rechnung') {
            'gutschrift' => -1,
            'storno' => ($this->bezug($r)['art'] ?? 'rechnung') === 'gutschrift' ? 1 : -1,
            default => 1,
        };
    }

    /** Wird die Gutschrift verrechnet statt ausgezahlt? Beim Entwurf zählt, ob die Ursprungsrechnung noch offen ist. */
    public function gutschriftVerrechnet(array $r): bool
    {
        if ((int)$r['verrechnet'] === 1) {
            return true;
        }
        return $r['status'] === 'entwurf' && ($this->bezug($r)['status'] ?? '') === 'offen';
    }

    /** Schlusssatz einer Gutschrift: überwiesen oder mit der offenen Rechnung verrechnet. */
    public function gutschriftSchluss(array $r): string
    {
        return $this->gutschriftVerrechnet($r)
            ? 'Der Betrag wird mit der offenen Rechnung ' . ($this->bezug($r)['nummer'] ?? '') . ' verrechnet.'
            : 'Der Betrag wird Ihnen in den nächsten Tagen auf Ihr Konto überwiesen.';
    }

    /** Beträge einer Gutschrift (negativ gespeichert) als positive Summen für Buchung und Anzeige. */
    public static function betraege(array $summen): array
    {
        $positiv = ['netto' => -$summen['netto'], 'ust' => -$summen['ust'], 'brutto' => -$summen['brutto'], 'je_satz' => []];
        foreach ($summen['je_satz'] as $satz => $s) {
            $positiv['je_satz'][$satz] = ['netto' => -$s['netto'], 'ust' => -$s['ust']];
        }
        return $positiv;
    }

    /** Restliche Summen einer Rechnung je Steuersatz nach Abzug der verrechneten Gutschriften. */
    private function restSummen(array $r): array
    {
        $rest = $this->summenJeSatz($r);
        $stmt = $this->pdo->prepare("SELECT id FROM kbs_rechnungen WHERE org_id = ? AND art = 'gutschrift' AND verrechnet = 1 AND status <> 'storniert' AND bezug_id = ?");
        $stmt->execute([$this->orgId, (int)$r['id']]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $gid) {
            $g = $this->summenJeSatz($this->nachId((int)$gid));
            foreach ($g['je_satz'] as $satz => $s) {
                $rest['je_satz'][$satz] ??= ['netto' => 0, 'ust' => 0];
                $rest['je_satz'][$satz]['netto'] += $s['netto'];
                $rest['je_satz'][$satz]['ust'] += $s['ust'];
            }
            $rest['netto'] += $g['netto'];
            $rest['ust'] += $g['ust'];
            $rest['brutto'] += $g['brutto'];
        }
        return $rest;
    }

    /**
     * Dateiname des PDF bzw. der XRechnung: RE-00001-Kundenname-2026. Die Rechnungsnummer selbst bleibt RE-00001-2026. Umlaute
     * werden umschrieben, weil Mail- und Download-Wege sie sonst durch „_“ ersetzen. Ohne Nummer (Entwurf) „Entwurf-ID“.
     */
    public static function dateiname(array $r, string $endung = 'pdf'): string
    {
        $nummer = (string)($r['nummer'] ?? '');
        if ($nummer === '') {
            return 'Entwurf-' . (int)$r['id'] . '.' . $endung;
        }
        $zeile = (string)preg_replace('/^(Herrn?|Frau|Firma)\s+/u', '', trim(explode("\n", (string)($r['empfaenger'] ?? ''))[0]));
        $kunde = strtr($zeile,
            ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a']);
        $kunde = trim(substr((string)preg_replace('/[^A-Za-z0-9]+/', '-', $kunde), 0, 60), '-');
        if ($kunde !== '' && preg_match('/^(.+)-(\d{4})$/', $nummer, $m)) {
            $nummer = "{$m[1]}-{$kunde}-{$m[2]}";
        }
        return $nummer . '.' . $endung;
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_rechnungen WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $r = $stmt->fetch();
        if (!$r) {
            return null;
        }
        $pos = $this->pdo->prepare('SELECT * FROM kbs_rechnung_positionen WHERE rechnung_id = ? ORDER BY pos');
        $pos->execute([$id]);
        $r['positionen'] = $pos->fetchAll();
        return $r;
    }

    /**
     * Prüft Positionen und rechnet Summen. $positionen: [['text','menge','einheit','einzelpreis' (Text oder Cent), 'ust_satz']]
     * @return array{0: array, 1: array{netto:int, ust:int, brutto:int, je_satz: array<int, array{netto:int, ust:int}>}}
     */
    public function positionenPruefen(array $positionen, bool $kleinunternehmer): array
    {
        $saubere = [];
        $jeSatz = [];
        foreach (array_values($positionen) as $i => $p) {
            $text = trim((string)($p['text'] ?? ''));
            $mengeText = trim((string)($p['menge'] ?? ''));
            $preisText = is_int($p['einzelpreis'] ?? null) ? null : trim((string)($p['einzelpreis'] ?? ''));
            $preisLeer = $preisText === null ? (int)$p['einzelpreis'] === 0 : $preisText === '';
            if ($text === '' && $preisLeer) {
                continue; // leere Zeile aus dem Formular
            }
            $nr = $i + 1;
            if ($text === '' || mb_strlen($text) > 255) {
                throw new EingabeFehler("Position {$nr}: Bitte eine Bezeichnung angeben (höchstens 255 Zeichen).");
            }
            $menge = $mengeText === '' ? 1.0 : (float)str_replace(',', '.', str_replace('.', '', $mengeText));
            if (str_contains($mengeText, '.') && !str_contains($mengeText, ',')) {
                $menge = (float)$mengeText;
            }
            if ($menge <= 0 || $menge > 99999999) {
                throw new EingabeFehler("Position {$nr}: Die Menge muss größer als 0 sein.");
            }
            $menge = round($menge, 2);
            $preis = $preisText === null ? (int)$p['einzelpreis'] : Geld::parse($preisText === '' ? '0' : $preisText);
            $satz = $kleinunternehmer ? 0 : (int)($p['ust_satz'] ?? 19);
            if (!in_array($satz, self::SAETZE, true)) {
                throw new EingabeFehler("Position {$nr}: Der Steuersatz muss 19, 7 oder 0 % sein.");
            }
            $einheit = mb_substr(trim((string)($p['einheit'] ?? '')), 0, 20);
            $netto = (int)round($menge * $preis);
            $jeSatz[$satz] = ($jeSatz[$satz] ?? 0) + $netto;
            $saubere[] = ['text' => $text, 'menge' => $menge, 'einheit' => $einheit === '' ? 'Stk.' : $einheit, 'einzelpreis' => $preis, 'ust_satz' => $satz, 'netto' => $netto];
        }
        if ($saubere === []) {
            throw new EingabeFehler('Die Rechnung braucht mindestens eine Position.');
        }
        $summen = ['netto' => 0, 'ust' => 0, 'brutto' => 0, 'je_satz' => []];
        krsort($jeSatz);
        foreach ($jeSatz as $satz => $netto) {
            $ust = (int)round($netto * $satz / 100, 0, PHP_ROUND_HALF_UP);
            $summen['je_satz'][$satz] = ['netto' => $netto, 'ust' => $ust];
            $summen['netto'] += $netto;
            $summen['ust'] += $ust;
        }
        $summen['brutto'] = $summen['netto'] + $summen['ust'];
        if ($summen['brutto'] > Geld::MAX_CENT) {
            throw new EingabeFehler('Der Rechnungsbetrag ist zu groß.');
        }
        return [$saubere, $summen];
    }

    /** Hat die Rechnung Positionen mit 0 %, die einen Grund brauchen (also nicht beim Kleinunternehmer)? */
    private function braucht0Grund(array $r): bool
    {
        $org = $this->pdo->prepare('SELECT kleinunternehmer FROM kbs_organisationen WHERE id = ?');
        $org->execute([$this->orgId]);
        $pos = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_rechnung_positionen WHERE rechnung_id = ? AND ust_satz = 0');
        $pos->execute([(int)$r['id']]);
        return (int)$org->fetchColumn() !== 1 && (int)$pos->fetchColumn() > 0;
    }

    /** Summen einer gespeicherten Rechnung je Steuersatz. */
    public function summenJeSatz(array $r): array
    {
        return $this->positionenPruefen(array_map(fn($p) => ['text' => $p['text'], 'menge' => (string)$p['menge'], 'einheit' => $p['einheit'],
            'einzelpreis' => Geld::ausDb($p['einzelpreis']), 'ust_satz' => (int)$p['ust_satz']], $r['positionen']), false)[1];
    }

    /** Legt einen Entwurf an oder ändert ihn. $d: kontakt_id, datum, leistungsdatum, faellig_tage|faellig_am, betreff, einleitung, schluss. */
    public function entwurfSpeichern(?int $id, array $d, array $positionen): int
    {
        $org = $this->org();
        $ku = (int)$org['kleinunternehmer'] === 1;
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $kontakt = $kontakte->nachId((int)($d['kontakt_id'] ?? 0)) ?? throw new EingabeFehler('Bitte einen Empfänger aus den Kontakten wählen.');
        $datum = datumEingabe($d['datum'] ?? '', 'Rechnungsdatum', true);
        $faellig = datumEingabe($d['faellig_am'] ?? '', 'Fällig am') ?? date('Y-m-d', strtotime($datum . ' +' . max(0, min(365, (int)($d['faellig_tage'] ?? 14))) . ' days'));
        if ($faellig < $datum) {
            throw new EingabeFehler('Die Fälligkeit liegt vor dem Rechnungsdatum.');
        }
        $betreff = trim((string)($d['betreff'] ?? '')) ?: 'Rechnung';
        if (mb_strlen($betreff) > 190) {
            throw new EingabeFehler('Der Betreff ist zu lang.');
        }
        [$pos, $summen] = $this->positionenPruefen($positionen, $ku);
        // Leistungszeitraum: aus den Datumsfeldern, sonst aus dem Text (Projektzeiten, Plattform, Gutschrift, KI-Vorlage)
        $von = datumEingabe($d['leistung_von'] ?? '', 'Leistung von');
        $bis = datumEingabe($d['leistung_bis'] ?? '', 'Leistung bis');
        $leistungText = mb_substr(trim((string)($d['leistungsdatum'] ?? '')), 0, 60);
        if ($von === null && $bis !== null) {
            throw new EingabeFehler('Bitte zum Ende der Leistung auch „Leistung von“ angeben.');
        }
        if ($von !== null) {
            if ($bis !== null && $bis < $von) {
                throw new EingabeFehler('Das Ende der Leistung liegt vor ihrem Beginn.');
            }
            $leistungText = Leistungszeitraum::text($von, $bis);
        } else {
            [$von, $bis] = Leistungszeitraum::lesen($leistungText) ?? [null, null];
        }
        $grund = (string)($d['ust0_grund'] ?? '');
        if (!isset(self::UST0_GRUENDE[$grund])) {
            throw new EingabeFehler('Unbekannter Grund für 0 % Umsatzsteuer.');
        }
        $referenz = trim((string)($d['referenz'] ?? ''));
        if (mb_strlen($referenz) > 100) {
            throw new EingabeFehler('Die Bestellnummer / Referenz darf höchstens 100 Zeichen lang sein.');
        }
        $w = [
            'kontakt_id' => (int)$kontakt['id'], 'empfaenger' => implode("\n", $kontakte->anschrift($kontakt)), 'datum' => $datum,
            'leistungsdatum' => $leistungText, 'faellig_am' => $faellig, 'betreff' => $betreff,
            'leistung_von' => $von, 'leistung_bis' => $bis, 'referenz' => $referenz, 'ust0_grund' => $grund,
            'ust0_paragraf' => self::paragraf((string)($d['ust0_paragraf'] ?? '')),
            'einleitung' => mb_substr(trim((string)($d['einleitung'] ?? '')), 0, 3000), 'schluss' => mb_substr(trim((string)($d['schluss'] ?? '')), 0, 3000),
            'netto' => Geld::fuerDb($summen['netto']), 'ust' => Geld::fuerDb($summen['ust']), 'brutto' => Geld::fuerDb($summen['brutto']),
            'chance_id' => !empty($d['chance_id']) ? (int)$d['chance_id'] : null, 'projekt_id' => !empty($d['projekt_id']) ? (int)$d['projekt_id'] : null,
        ];
        $w = Tresor::werteZu($this->orgId, 'kbs_rechnungen', $w);
        if ($w['chance_id'] !== null) {
            (new Crm($this->pdo, $this->orgId))->nachId($w['chance_id']) ?? throw new EingabeFehler('Verkaufschance nicht gefunden.');
        }
        if ($w['projekt_id'] !== null) {
            (new Projekte($this->pdo, $this->orgId))->nachId($w['projekt_id']) ?? throw new EingabeFehler('Projekt nicht gefunden.');
        }
        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            if ($id === null) {
                $spalten = array_keys($w);
                $this->pdo->prepare('INSERT INTO kbs_rechnungen (org_id, status, ' . implode(', ', $spalten) . ") VALUES (?, 'entwurf', " . implode(', ', array_fill(0, count($spalten), '?')) . ')')
                    ->execute([$this->orgId, ...array_values($w)]);
                $id = (int)$this->pdo->lastInsertId();
            } else {
                $alt = $this->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
                if ($alt['status'] !== 'entwurf') {
                    throw new EingabeFehler('Gestellte Rechnungen können nicht mehr geändert werden.');
                }
                $setze = implode(', ', array_map(fn($s) => "$s = ?", array_keys($w)));
                $this->pdo->prepare("UPDATE kbs_rechnungen SET $setze WHERE id = ? AND org_id = ?")->execute([...array_values($w), $id, $this->orgId]);
                $this->pdo->prepare('DELETE FROM kbs_rechnung_positionen WHERE rechnung_id = ?')->execute([$id]);
            }
            $ins = $this->pdo->prepare('INSERT INTO kbs_rechnung_positionen (rechnung_id, pos, `text`, menge, einheit, einzelpreis, ust_satz) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($pos as $i => $p) {
                $ins->execute([$id, $i + 1, ...array_map(fn($v) => Tresor::zu($this->orgId, $v),
                    [$p['text'], number_format($p['menge'], 2, '.', ''), $p['einheit'], Geld::fuerDb($p['einzelpreis'])]), $p['ust_satz']]);
            }
            if ($eigene) {
                $this->pdo->commit();
            }
            return $id;
        } catch (Throwable $e) {
            if ($eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function entwurfLoeschen(int $id): void
    {
        $r = $this->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        if ($r['status'] !== 'entwurf') {
            throw new EingabeFehler('Nur Entwürfe können gelöscht werden; gestellte Rechnungen werden storniert.');
        }
        (new RechnungAnhaenge($this->pdo, $this->orgId))->rechnungLoeschen($id);
        $this->pdo->prepare('UPDATE kbs_zeiten SET abgerechnet_rechnung_id = NULL WHERE abgerechnet_rechnung_id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        $this->pdo->prepare('UPDATE kbs_crm_chancen SET rechnung_id = NULL WHERE rechnung_id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        $this->pdo->prepare('DELETE FROM kbs_rechnungen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /** Fehlende Absenderangaben für eine ordnungsgemäße Rechnung (§ 14 UStG). */
    public function fehlendeAngaben(): array
    {
        $o = $this->org();
        $fehlt = [];
        foreach (['name' => 'Name', 'strasse' => 'Straße', 'plz' => 'PLZ', 'ort' => 'Ort'] as $f => $n) {
            if (trim((string)$o[$f]) === '') {
                $fehlt[] = $n;
            }
        }
        if (trim($o['steuernummer']) === '' && trim($o['ust_id']) === '') {
            $fehlt[] = 'Steuernummer oder USt-IdNr.';
        }
        return $fehlt;
    }

    /**
     * Stellt die Rechnung: vergibt die Nummer und hält die gültige Vorlage fest, danach unveränderlich. Mit der App „Archiv“ wird das PDF in derselben
     * Transaktion archiviert (scheitert das, wird die Rechnung nicht gestellt).
     */
    public function stellen(int $id): string
    {
        $fehlt = $this->fehlendeAngaben();
        if ($fehlt !== []) {
            throw new EingabeFehler('Für eine ordnungsgemäße Rechnung fehlen Angaben deiner Organisation: ' . implode(', ', $fehlt) . '. Bitte unter Einstellungen → Organisation ergänzen.');
        }
        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM kbs_rechnungen WHERE id = ? AND org_id = ? FOR UPDATE');
            $stmt->execute([$id, $this->orgId]);
            $r = $stmt->fetch() ?: throw new EingabeFehler('Rechnung nicht gefunden.');
            if ($r['status'] !== 'entwurf') {
                throw new EingabeFehler('Die Rechnung ist bereits gestellt.');
            }
            $gutschrift = $r['art'] === 'gutschrift';
            $bezug = null;
            if ($gutschrift) {
                // Ursprungsrechnung sperren: ihr Status entscheidet über Verrechnung oder Auszahlung
                $b = $this->pdo->prepare("SELECT * FROM kbs_rechnungen WHERE id = ? AND org_id = ? AND art = 'rechnung' FOR UPDATE");
                $b->execute([(int)$r['bezug_id'], $this->orgId]);
                $bezug = $b->fetch() ?: throw new EingabeFehler('Die Ursprungsrechnung der Gutschrift fehlt.');
                if (!in_array($bezug['status'], ['offen', 'bezahlt'], true)) {
                    throw new EingabeFehler('Die Ursprungsrechnung ' . ($bezug['nummer'] ?? '') . ' ist ' . ($bezug['status'] === 'storniert' ? 'storniert' : 'nicht gestellt') . ' – die Gutschrift kann nicht gestellt werden.');
                }
            }
            if ((string)$r['ust0_grund'] === 'par4' && trim((string)$r['ust0_paragraf']) === '' && $this->braucht0Grund($r)) {
                throw new EingabeFehler('Bitte im Entwurf die Nummer zu § 4 UStG eintragen (Rechnung → Grund für 0 % Umsatzsteuer).');
            }
            // Empfängerzeilen beim Stellen neu setzen: PDF und E-Rechnung nennen dieselbe Anschrift
            if ($bezug !== null) {
                $empfaenger = (string)$bezug['empfaenger'];
            } else {
                $kontakte = new Kontakte($this->pdo, $this->orgId);
                $kontakt = !empty($r['kontakt_id']) ? $kontakte->nachId((int)$r['kontakt_id']) : null;
                $empfaenger = $kontakt !== null ? implode("\n", $kontakte->anschrift($kontakt)) : null;
            }
            if ($empfaenger !== null) {
                $this->pdo->prepare('UPDATE kbs_rechnungen SET empfaenger = ? WHERE id = ? AND org_id = ?')->execute([Tresor::zu($this->orgId, $empfaenger), $id, $this->orgId]);
            }
            $jahr = (int)substr($r['datum'], 0, 4);
            $nummer = sprintf('RE-%05d-%d', Zaehler::naechste($this->pdo, $this->orgId, 'rechnung', $jahr), $jahr);
            // Stand der Vorlage an der Rechnung festhalten: spätere Änderungen lassen sie unverändert
            $vorlage = $this->istPlattform($r) ? RechnungVorlage::standard() : (new RechnungVorlage($this->pdo, $this->orgId))->laden();
            $festgehalten = Tresor::zu($this->orgId, json_encode($vorlage, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $this->pdo->prepare("UPDATE kbs_rechnungen SET status = 'offen', nummer = ?, vorlage = ? WHERE id = ? AND org_id = ?")
                ->execute([$nummer, $festgehalten, $id, $this->orgId]);
            // E-Rechnung: Stammdatenstand vor dem PDF festhalten – PDF und XML nennen denselben Absender
            $eRechnung = new ERechnung($this->pdo, $this->orgId);
            $gestellt = $this->nachId($id);
            $eRechnung->festhalten($gestellt, $bezug);
            if ($eRechnung->erhaelt($gestellt) || ($bezug !== null && (string)($bezug['e_xml'] ?? '') !== '')) {
                $eRechnung->xml($id); // fehlen Angaben, wird die Rechnung nicht gestellt
            }
            // Doppelte Buchführung: Forderung zum Rechnungsdatum buchen (Forderungen an Erlöse mit Umsatzsteuer); bei einer
            // Gutschrift mit vertauschten Seiten (Erlöse und Umsatzsteuer an Forderungen, positive Beträge wie beim Storno)
            if ($this->fibuModus() === 'doppik') {
                $gestellt = $this->nachId($id);
                $jahre = new DpJahre($this->pdo, $this->orgId);
                if ($jahre->fuerDatum($r['datum']) === null) {
                    $jahre->anlegen((int)substr($r['datum'], 0, 4));
                }
                $summen = $this->summenJeSatz($gestellt);
                $summen = $gutschrift ? self::betraege($summen) : $summen;
                $rahmen = Kontenrahmen::vonOrg($this->org());
                $zeilen = [['konto' => Kontenrahmen::konto($rahmen, 'forderungen'), 'soll' => $summen['brutto']], ...$this->erloesZeilen($summen, $rahmen)];
                $dp = new DpBuchungen($this->pdo, $this->orgId);
                $text = mb_substr(($gutschrift ? 'Gutschrift ' : 'Rechnung ') . $nummer . ' – ' . strtok($gestellt['empfaenger'], "\n"), 0, 255);
                $buchung = $gutschrift ? $dp->buchenUmgekehrt($r['datum'], $text, $zeilen, $id, $nummer) : $dp->buchen($r['datum'], $text, $zeilen, $id, $nummer);
                $this->pdo->prepare('UPDATE kbs_rechnungen SET forderung_buchung_id = ? WHERE id = ? AND org_id = ?')->execute([$buchung, $id, $this->orgId]);
            }
            // Gutschrift zu einer offenen Rechnung: sofort mit ihr verrechnet; ist danach nichts mehr offen, gilt sie als bezahlt.
            // In der EÜR wird dabei nichts gebucht (Zuflussprinzip) – die spätere Zahlung bucht nur den Rest.
            if ($gutschrift && $bezug['status'] === 'offen') {
                $this->pdo->prepare("UPDATE kbs_rechnungen SET status = 'bezahlt', verrechnet = 1, bezahlt_am = ? WHERE id = ? AND org_id = ?")->execute([$r['datum'], $id, $this->orgId]);
                if ($this->restSummen($this->nachId((int)$bezug['id']))['brutto'] <= 0) {
                    $this->pdo->prepare("UPDATE kbs_rechnungen SET status = 'bezahlt', bezahlt_am = ? WHERE id = ? AND org_id = ?")->execute([$r['datum'], (int)$bezug['id'], $this->orgId]);
                }
            }
            Archiv::ablegenFallsAktiv($this->pdo, $this->orgId, $this->pdf($id), self::dateiname($this->nachId($id)), 'rechnungen', 'buchungsbeleg', 'rechnung', $id, $r['datum'],
                ['schlagwoerter' => ($gutschrift ? 'Gutschrift ' : 'Ausgangsrechnung ') . $nummer]);
            if ($eigene) {
                $this->pdo->commit();
            }
            return $nummer;
        } catch (Throwable $e) {
            if ($eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Website für das Rechnungs-PDF im Format „https://domainname“ (ohne Pfad und Schrägstrich am Ende), leer = ''. */
    public static function internetAdresse(?string $website): string
    {
        $w = trim((string)$website);
        if ($w === '') {
            return '';
        }
        $host = (string)preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $w);
        $host = (string)preg_replace('#[/?\#].*$#', '', $host);
        return $host !== '' ? 'https://' . mb_strtolower($host) : '';
    }

    /** FIBU-Modus der Organisation ('euer', 'doppik') oder null, wenn die FIBU abgeschaltet oder nicht eingerichtet ist. */
    public function fibuModus(): ?string
    {
        $org = $this->org();
        return Apps::an($org, 'fibu') && in_array($org['fibu_modus'], ['euer', 'doppik'], true) ? $org['fibu_modus'] : null;
    }

    /** Haben-Zeilen der Erlöse je Steuersatz (Beträge brutto mit Steuerschlüssel, ohne Steuer netto). */
    private function erloesZeilen(array $summen, string $rahmen): array
    {
        $zeilen = [];
        foreach ($summen['je_satz'] as $satz => $s) {
            $zeilen[] = match ($satz) {
                19 => ['konto' => Kontenrahmen::konto($rahmen, 'erloese19'), 'haben' => $s['netto'] + $s['ust'], 'ust' => 'ust19'],
                7 => ['konto' => Kontenrahmen::konto($rahmen, 'erloese7'), 'haben' => $s['netto'] + $s['ust'], 'ust' => 'ust7'],
                default => ['konto' => Kontenrahmen::konto($rahmen, 'erloese'), 'haben' => $s['netto']],
            };
        }
        return $zeilen;
    }

    /**
     * Vorschau der Forderungsbuchung beim Stellen (nur doppelte Buchführung, sonst []): Zeilen mit konto, bezeichnung,
     * soll, haben (Cent) – die Steuer ist schon auf das Steuerkonto aufgeteilt.
     */
    public function forderungVorschau(array $r): array
    {
        if ($this->fibuModus() !== 'doppik') {
            return [];
        }
        $rahmen = Kontenrahmen::vonOrg($this->org());
        $konten = new DpKonten($this->pdo, $this->orgId);
        $name = fn(string $nr) => (string)($konten->nachNummer($nr)['bezeichnung'] ?? '');
        $summen = $this->summenJeSatz($r);
        $nr = Kontenrahmen::konto($rahmen, 'forderungen');
        $zeilen = [['konto' => $nr, 'bezeichnung' => $name($nr), 'soll' => $summen['brutto'], 'haben' => 0]];
        foreach ($summen['je_satz'] as $satz => $s) {
            $nr = Kontenrahmen::konto($rahmen, match ($satz) { 19 => 'erloese19', 7 => 'erloese7', default => 'erloese' });
            $zeilen[] = ['konto' => $nr, 'bezeichnung' => $name($nr), 'soll' => 0, 'haben' => $s['netto']];
            if ($s['ust'] > 0) {
                $steuer = $konten->nachUstSchluessel($satz === 7 ? 'ust7' : 'ust19');
                $zeilen[] = ['konto' => (string)($steuer['nummer'] ?? ''), 'bezeichnung' => (string)($steuer['bezeichnung'] ?? 'Umsatzsteuer ' . $satz . ' %'), 'soll' => 0, 'haben' => $s['ust']];
            }
        }
        return $zeilen;
    }

    /**
     * Markiert eine offene Rechnung als bezahlt und bucht den Zahlungseingang in die FIBU:
     * EÜR – je Steuersatz eine Einnahme „Umsatzerlöse“ auf $euerKontoId; Doppik – Bank an Forderungen, wenn beim Stellen
     * die Forderung gebucht wurde, sonst (Rechnungen von vor dieser Umstellung) Bank an Erlöse mit Steuerschlüssel.
     * Ohne eingerichtete oder bei abgeschalteter FIBU wird nur der Status gesetzt. Mit verrechneten Gutschriften wird nur
     * der Rest gebucht. Bei einer Gutschrift bedeutet „bezahlt“ ausgezahlt (siehe gutschriftAuszahlen()).
     */
    public function bezahlt(int $id, string $datum, ?int $euerKontoId = null): void
    {
        $datum = datumEingabe($datum, 'Zahldatum', true);
        $org = $this->org();
        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM kbs_rechnungen WHERE id = ? AND org_id = ? FOR UPDATE');
            $stmt->execute([$id, $this->orgId]);
            $kopf = $stmt->fetch() ?: throw new EingabeFehler('Rechnung nicht gefunden.');
            if ($kopf['status'] !== 'offen') {
                throw new EingabeFehler($kopf['art'] === 'gutschrift' ? 'Nur offene Gutschriften können als ausgezahlt markiert werden.' : 'Nur offene Rechnungen können als bezahlt markiert werden.');
            }
            $r = $this->nachId($id);
            if ($r['art'] === 'gutschrift') {
                $this->gutschriftAuszahlen($r, $datum, $euerKontoId, $org);
            } else {
                $this->zahlungBuchen($r, $datum, $euerKontoId, $org);
            }
            $this->pdo->prepare("UPDATE kbs_rechnungen SET status = 'bezahlt', bezahlt_am = ? WHERE id = ? AND org_id = ?")->execute([$datum, $id, $this->orgId]);
            if ($eigene) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Konto für den Zahlungsverkehr in der EÜR: das gewählte, sonst das erste aktive Bankkonto. */
    private function euerKonto(Euer $euer, ?int $euerKontoId): array
    {
        $konto = $euerKontoId !== null ? $euer->konto($euerKontoId) : null;
        if ($konto === null) {
            $konten = array_values(array_filter($euer->konten(true), fn($k) => $k['art'] === 'bank')) ?: $euer->konten(true);
            $konto = $konten[0] ?? throw new EingabeFehler('In der EÜR gibt es kein aktives Konto für den Zahlungseingang.');
        }
        return $konto;
    }

    /**
     * Zahlungseingang einer Rechnung buchen. Mit verrechneten Gutschriften wird nur der Rest gebucht (je Steuersatz);
     * ist nichts mehr offen, wird nichts gebucht.
     */
    private function zahlungBuchen(array $r, string $datum, ?int $euerKontoId, array $org): void
    {
        $id = (int)$r['id'];
        $summen = $this->restSummen($r);
        if ($summen['brutto'] === 0 && array_filter($summen['je_satz'], fn($s) => $s['netto'] + $s['ust'] !== 0) === []) {
            return;
        }
        $text = 'Zahlung ' . $r['nummer'] . ' – ' . strtok($r['empfaenger'], "\n");
        // Ist die FIBU für die Organisation abgeschaltet (Plattform-Verwaltung), wird nur der Status gesetzt.
        $fibuModus = Apps::an($org, 'fibu') ? $org['fibu_modus'] : null;
        if ($fibuModus) {
            RechnungGebucht::vorZahlung($this->pdo, $this->orgId, $r, $summen['brutto'], $fibuModus);
        }
        if ($fibuModus === 'euer') {
            $euer = new Euer($this->pdo, $this->orgId);
            $konto = $this->euerKonto($euer, $euerKontoId);
            $kat = $euer->kategorieNachName('Umsatzerlöse', 'einnahme');
            $ku = (int)$org['kleinunternehmer'] === 1;
            foreach ($summen['je_satz'] as $satz => $s) {
                $betrag = $s['netto'] + $s['ust'];
                $d = ['datum' => $datum, 'typ' => 'einnahme', 'konto_id' => (int)$konto['id'], 'kategorie_id' => $kat, 'text' => mb_substr($text, 0, 255), 'ust_satz' => $satz];
                if ($betrag > 0) {
                    $euer->buchen($d + ['brutto' => $betrag], $ku, $id, $r['nummer']);
                } elseif ($betrag < 0) {
                    $euer->erloesminderung($d + ['brutto' => -$betrag], $ku, $id, $r['nummer']);
                }
            }
        } elseif ($fibuModus === 'doppik' && $summen['brutto'] !== 0) {
            $jahre = new DpJahre($this->pdo, $this->orgId);
            if ($jahre->fuerDatum($datum) === null) {
                $jahre->anlegen((int)substr($datum, 0, 4));
            }
            $rahmen = Kontenrahmen::vonOrg($org);
            $dp = new DpBuchungen($this->pdo, $this->orgId);
            if ($r['forderung_buchung_id'] !== null) {
                $betrag = abs($summen['brutto']);
                $zeilen = [['konto' => Kontenrahmen::konto($rahmen, 'bank'), 'soll' => $betrag], ['konto' => Kontenrahmen::konto($rahmen, 'forderungen'), 'haben' => $betrag]];
                $summen['brutto'] > 0 ? $dp->buchen($datum, mb_substr($text, 0, 255), $zeilen, $id, $r['nummer']) : $dp->buchenUmgekehrt($datum, mb_substr($text, 0, 255), $zeilen, $id, $r['nummer']);
            } else {
                $dp->buchen($datum, mb_substr($text, 0, 255), [['konto' => Kontenrahmen::konto($rahmen, 'bank'), 'soll' => $summen['brutto']], ...$this->erloesZeilen($summen, $rahmen)], $id, $r['nummer']);
            }
        }
    }

    /**
     * Auszahlung einer offenen Gutschrift buchen: EÜR je Steuersatz eine negative Einnahme „Umsatzerlöse“ (Erlösminderung);
     * Doppik Forderungen an Bank (die Erlösminderung wurde beim Stellen gebucht), ohne Forderungsbuchung Erlöse mit
     * Umsatzsteuer an Bank.
     */
    private function gutschriftAuszahlen(array $r, string $datum, ?int $euerKontoId, array $org): void
    {
        $id = (int)$r['id'];
        $summen = self::betraege($this->summenJeSatz($r));
        $text = mb_substr('Auszahlung Gutschrift ' . $r['nummer'] . ' – ' . strtok($r['empfaenger'], "\n"), 0, 255);
        $fibuModus = Apps::an($org, 'fibu') ? $org['fibu_modus'] : null;
        if ($fibuModus === 'euer') {
            $euer = new Euer($this->pdo, $this->orgId);
            $konto = $this->euerKonto($euer, $euerKontoId);
            $kat = $euer->kategorieNachName('Umsatzerlöse', 'einnahme');
            foreach ($summen['je_satz'] as $satz => $s) {
                if ($s['netto'] + $s['ust'] > 0) {
                    $euer->erloesminderung(['datum' => $datum, 'konto_id' => (int)$konto['id'], 'kategorie_id' => $kat, 'text' => $text,
                        'brutto' => $s['netto'] + $s['ust'], 'ust_satz' => $satz], (int)$org['kleinunternehmer'] === 1, $id, $r['nummer']);
                }
            }
        } elseif ($fibuModus === 'doppik') {
            $jahre = new DpJahre($this->pdo, $this->orgId);
            if ($jahre->fuerDatum($datum) === null) {
                $jahre->anlegen((int)substr($datum, 0, 4));
            }
            $rahmen = Kontenrahmen::vonOrg($org);
            $dp = new DpBuchungen($this->pdo, $this->orgId);
            if ($r['forderung_buchung_id'] !== null) {
                $dp->buchen($datum, $text, [['konto' => Kontenrahmen::konto($rahmen, 'forderungen'), 'soll' => $summen['brutto']],
                    ['konto' => Kontenrahmen::konto($rahmen, 'bank'), 'haben' => $summen['brutto']]], $id, $r['nummer']);
            } else {
                $dp->buchenUmgekehrt($datum, $text, [['konto' => Kontenrahmen::konto($rahmen, 'bank'), 'soll' => $summen['brutto']], ...$this->erloesZeilen($summen, $rahmen)], $id, $r['nummer']);
            }
        }
    }

    /** Aus „§ 4 Nr. 21 UStG“ bleibt „21“: Die Begründung setzt „§ 4 Nr.“ und „UStG“ selbst. */
    public static function paragraf(string $eingabe): string
    {
        return mb_substr((string)preg_replace('/^\s*(§\s*4(?!\d))?\s*(Nr\.?|Nummer)?\s*|\s*UStG\.?\s*$/iu', '', $eingabe), 0, 40);
    }

    /** IBAN, die auf der gestellten Rechnung steht (festgehaltener Stand), sonst $sonst. */
    public static function iban(array $r, string $sonst): string
    {
        $stand = (string)($r['e_stand'] ?? '') === '' ? [] : json_decode($r['e_stand'], true, 8, JSON_THROW_ON_ERROR);
        return trim((string)($stand['verkaeufer']['iban'] ?? '')) ?: trim($sonst);
    }

    /** Storniert; war die E-Rechnung schon herausgegeben, entsteht eine Stornorechnung (Rückgabe: ihre ID). */
    public function stornieren(int $id): ?int
    {
        $r = $this->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        if ($r['status'] !== 'offen') {
            throw new EingabeFehler($r['status'] === 'bezahlt'
                ? 'Bezahlte Rechnungen werden nicht storniert: Erstelle eine Gutschrift bzw. storniere die Buchung in der FIBU.'
                : 'Nur offene Rechnungen können storniert werden.');
        }
        if ($this->verrechnet($id) !== 0) {
            throw new EingabeFehler('Die Rechnung ist mit einer Gutschrift verrechnet und kann nicht storniert werden.');
        }
        $this->pdo->beginTransaction();
        try {
            // Doppelte Buchführung: die beim Stellen gebuchte Forderung stornieren
            if ($r['forderung_buchung_id'] !== null) {
                $dp = new DpBuchungen($this->pdo, $this->orgId);
                $buchung = $dp->buchung((int)$r['forderung_buchung_id']);
                if ($buchung !== null && !$buchung['storniert']) {
                    $dp->stornieren((int)$r['forderung_buchung_id']);
                }
            }
            $this->pdo->prepare("UPDATE kbs_rechnungen SET status = 'storniert' WHERE id = ? AND org_id = ?")->execute([$id, $this->orgId]);
            // e_geladen_am setzt jeder Versand mit XML und jedes Herunterladen; nur das PDF zu verschicken zählt nicht
            $herausgegeben = (string)($r['e_xml'] ?? '') !== '' && $r['e_geladen_am'] !== null;
            $storno = $herausgegeben ? $this->stornorechnungAnlegen($r) : null;
            $this->pdo->commit();
            return $storno;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Beleg zum Storno einer herausgegebenen E-Rechnung: eigene Nummer, Positionen gegenläufig, festgehaltene Daten der
     * Ursprungsrechnung. Entsteht nicht über stellen() und bucht nichts; der Status „storniert“ hält ihn aus Kennzahlen,
     * Controlling und offenen Posten heraus.
     */
    private function stornorechnungAnlegen(array $r): int
    {
        $heute = date('Y-m-d');
        $gegen = static fn(string $betrag): string => Geld::fuerDb(-Geld::ausDb($betrag));
        $w = [];
        foreach (['kontakt_id', 'projekt_id', 'chance_id', 'empfaenger', 'leistungsdatum', 'leistung_von', 'leistung_bis', 'vorlage', 'e_stand', 'referenz', 'ust0_grund', 'ust0_paragraf'] as $f) {
            $w[$f] = $r[$f];
        }
        $w = ['art' => 'storno', 'status' => 'storniert', 'bezug_id' => (int)$r['id'],
            'nummer' => sprintf('RE-%05d-%d', Zaehler::naechste($this->pdo, $this->orgId, 'rechnung', (int)date('Y')), (int)date('Y')),
            'datum' => $heute, 'faellig_am' => $heute, 'betreff' => 'Stornorechnung zur Rechnung ' . $r['nummer'] . ' vom ' . datumDe($r['datum']),
            'einleitung' => '', 'schluss' => '', 'netto' => $gegen($r['netto']), 'ust' => $gegen($r['ust']), 'brutto' => $gegen($r['brutto'])] + $w;
        // Ohne eigene Leistungsangabe gilt die der Ursprungsrechnung, also deren Datum
        if ((string)$w['leistungsdatum'] === '') {
            $w['leistung_von'] = $r['datum'];
            $w['leistungsdatum'] = datumDe($r['datum']);
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_rechnungen', $w);
        $spalten = array_keys($w);
        $this->pdo->prepare('INSERT INTO kbs_rechnungen (org_id, ' . implode(', ', $spalten) . ') VALUES (?, ' . implode(', ', array_fill(0, count($spalten), '?')) . ')')
            ->execute([$this->orgId, ...array_values($w)]);
        $id = (int)$this->pdo->lastInsertId();
        $ins = $this->pdo->prepare('INSERT INTO kbs_rechnung_positionen (rechnung_id, pos, `text`, menge, einheit, einzelpreis, ust_satz) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($r['positionen'] as $p) {
            $ins->execute([$id, $p['pos'], ...array_map(fn($v) => Tresor::zu($this->orgId, $v), [$p['text'], $p['menge'], $p['einheit'], $gegen($p['einzelpreis'])]), $p['ust_satz']]);
        }
        $nummer = $w['nummer'];
        (new ERechnung($this->pdo, $this->orgId))->xml($id);
        Archiv::ablegenFallsAktiv($this->pdo, $this->orgId, $this->pdf($id), self::dateiname($this->nachId($id)), 'rechnungen', 'buchungsbeleg', 'rechnung', $id, $heute,
            ['schlagwoerter' => 'Stornorechnung ' . $nummer]);
        return $id;
    }

    /** Platzhalter in Betreff und Text der Rechnungsmail – vor dem Stellen steht die Nummer noch nicht fest. */
    public const PLATZHALTER_NUMMER = '[Rechnungsnummer]';

    /**
     * Der Kontakt, dessen Rechnungsmail für diese Rechnung gilt, oder null. Die erste ausgefüllte gewinnt: Kontakt der Rechnung,
     * Ansprechpartner der Verkaufschance, deren Firma, Personen dieser Firma mit Rolle Rechnungskontakt (nach Name).
     */
    private function rechnungskontakt(Kontakte $kontakte, ?array $kontakt, ?array $ansprechpartner): ?array
    {
        // Eine Firma hat keine Rolle: ihre Rechnungsmail gilt ohne weiteres, die einer Person nur beim Rechnungskontakt
        $gilt = static fn(?array $k): bool => $k !== null && ($k['typ'] === 'firma' || ($k['kontakt_rolle'] ?? '') === 'rechnungskontakt') && trim((string)$k['rechnungsmail']) !== '';
        foreach ([$kontakt, $ansprechpartner] as $k) {
            if ($gilt($k)) {
                return $k;
            }
        }
        $basis = $kontakt ?? $ansprechpartner;
        if ($basis === null) {
            return null;
        }
        $firmaId = $basis['typ'] === 'firma' ? (int)$basis['id'] : (int)($basis['firma_id'] ?? 0);
        if ($firmaId === 0) {
            return null;
        }
        foreach ([$kontakte->nachId($firmaId), ...$kontakte->personenDerFirma($firmaId)] as $k) {
            if ($gilt($k)) {
                return $k;
            }
        }
        return null;
    }

    /**
     * Vorschlag für die Rechnungsmail: an (Rechnungsmail eines Rechnungskontakts, sonst E-Mail des Ansprechpartners der
     * Verkaufschance, sonst des Kontakts), an_name, betreff, text. Die Rechnungsnummer steht als Platzhalter drin, solange die Rechnung ein Entwurf ist.
     */
    public function mailVorgabe(array $r): array
    {
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $kontakt = !empty($r['kontakt_id']) ? $kontakte->nachId((int)$r['kontakt_id']) : null;
        $ap = null;
        if (!empty($r['chance_id'])) {
            $c = (new Crm($this->pdo, $this->orgId))->nachId((int)$r['chance_id']);
            $ap = !empty($c['ansprechpartner_id']) ? $kontakte->nachId((int)$c['ansprechpartner_id']) : null;
        }
        $empfaenger = $this->rechnungskontakt($kontakte, $kontakt, $ap);
        if ($empfaenger !== null) {
            $empfaenger['email'] = $empfaenger['rechnungsmail'];
        } else {
            $mitMail = static fn(?array $k): ?array => $k !== null && trim((string)$k['email']) !== '' ? $k : null;
            $empfaenger = $mitMail($ap) ?? $mitMail($kontakt);
        }
        $org = $this->org();
        $nummer = $r['nummer'] ?? self::PLATZHALTER_NUMMER;
        $istPerson = $empfaenger !== null && $empfaenger['typ'] === 'person' && trim((string)$empfaenger['nachname']) !== '';
        $anrede = !$istPerson ? 'Guten Tag,'
            : (match ((string)$empfaenger['anrede']) { 'Frau' => 'Sehr geehrte Frau ', 'Herr' => 'Sehr geehrter Herr ', default => 'Guten Tag ' }
                . (in_array((string)$empfaenger['anrede'], ['Frau', 'Herr'], true) ? $empfaenger['nachname'] : trim($empfaenger['vorname'] . ' ' . $empfaenger['nachname'])) . ',');
        $brutto = $this->summenJeSatz($r)['brutto'];
        if (($r['art'] ?? 'rechnung') === 'storno') {
            $bezug = $this->bezug($r);
            return [
                'an' => (string)($bezug['versendet_an'] ?? '') ?: ($empfaenger !== null ? trim((string)$empfaenger['email']) : ''),
                'an_name' => $empfaenger === null ? '' : ($empfaenger['typ'] === 'firma' ? (string)$empfaenger['firmenname'] : trim($empfaenger['vorname'] . ' ' . $empfaenger['nachname'])),
                'betreff' => 'Stornorechnung ' . $nummer . ' – ' . $org['name'],
                'text' => $anrede . "\n\nanbei erhalten Sie unsere Stornorechnung " . $nummer . ' vom ' . datumDe($r['datum']) . ' zu ' . ($bezug['nummer'] ?? '')
                    . ".\n\nDer genannte Beleg ist damit aufgehoben.",
            ];
        }
        if (($r['art'] ?? 'rechnung') === 'gutschrift') {
            return [
                'an' => $empfaenger !== null ? trim((string)$empfaenger['email']) : '',
                'an_name' => $empfaenger === null ? '' : ($empfaenger['typ'] === 'firma' ? (string)$empfaenger['firmenname'] : trim($empfaenger['vorname'] . ' ' . $empfaenger['nachname'])),
                'betreff' => 'Gutschrift ' . $nummer . ' – ' . $org['name'],
                'text' => $anrede . "\n\nanbei erhalten Sie unsere Gutschrift " . $nummer . ' vom ' . datumDe($r['datum']) . ' über ' . Geld::format(-$brutto, true) . ".\n\n"
                    . $this->gutschriftSchluss($r),
            ];
        }
        $zahlung ='Bitte überweisen Sie den Betrag bis zum ' . datumDe($r['faellig_am'])
            . (($iban = self::iban($r, (string)$org['iban'])) !== '' ? ' auf unser Konto IBAN ' . $iban : '') . '.';
        return [
            'an' => $empfaenger !== null ? trim((string)$empfaenger['email']) : '',
            'an_name' => $empfaenger === null ? '' : ($empfaenger['typ'] === 'firma' ? (string)$empfaenger['firmenname'] : trim($empfaenger['vorname'] . ' ' . $empfaenger['nachname'])),
            'betreff' => 'Rechnung ' . $nummer . ' – ' . $org['name'],
            'text' => $anrede . "\n\nanbei erhalten Sie unsere Rechnung " . $nummer . ' vom ' . datumDe($r['datum']) . ' über ' . Geld::format($brutto, true) . ".\n\n"
                . $zahlung . "\n\nVielen Dank für Ihren Auftrag.",
        ];
    }

    /** Darf das Dokument per E-Mail an den Kunden? Bezahlte Rechnungen nicht mehr; Gutschriften und Stornorechnungen schon. */
    public static function versendbar(array $r): bool
    {
        return $r['art'] === 'storno' || $r['status'] === 'offen' || ($r['status'] === 'bezahlt' && $r['art'] === 'gutschrift');
    }

    /**
     * Sendet eine gestellte Rechnung mit PDF-Anhang über das Postfach der Organisation, vermerkt Zeitpunkt und
     * Empfänger und legt bei einer Verkaufschance eine CRM-Aktivität an. Der Platzhalter [Rechnungsnummer] in Betreff
     * und Text wird durch die Nummer ersetzt.
     */
    public function perMailSenden(int $id, string $an, string $betreff, string $text, int $benutzerId, string $absenderName, ?array $anhangIds = null, ?bool $eRechnung = null): void
    {
        $r = $this->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        if (!in_array($r['status'], ['offen', 'bezahlt'], true) && $r['art'] !== 'storno') {
            throw new EingabeFehler('Nur gestellte Rechnungen können per E-Mail versendet werden.');
        }
        if (!self::versendbar($r)) {
            throw new EingabeFehler('Die Rechnung ' . $r['nummer'] . ' ist bezahlt und wird nicht mehr per E-Mail gesendet.');
        }
        $an = trim($an);
        if (!filter_var($an, FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Bitte eine gültige E-Mail-Adresse für den Versand angeben.');
        }
        $betreff = trim(str_replace(self::PLATZHALTER_NUMMER, (string)$r['nummer'], $betreff));
        $text = trim(str_replace(self::PLATZHALTER_NUMMER, (string)$r['nummer'], $text));
        if ($betreff === '' || mb_strlen($betreff) > 190) {
            throw new EingabeFehler('Bitte einen Betreff angeben (höchstens 190 Zeichen).');
        }
        if ($text === '' || mb_strlen($text) > 10000) {
            throw new EingabeFehler('Bitte einen Text für die E-Mail angeben (höchstens 10.000 Zeichen).');
        }
        $vorgabe = $this->mailVorgabe($r);
        // Das Rechnungs-PDF zuerst, dahinter die Anhänge der Rechnung (null = alle)
        $anhaenge = [['name' => self::dateiname($r), 'mime' => 'application/pdf', 'inhalt' => $this->pdf($id)],
            ...(new RechnungAnhaenge($this->pdo, $this->orgId))->fuerVersand($id, $anhangIds)];
        // E-Rechnung direkt hinter das PDF; fehlen Angaben (ERechnungFehlt), wird nichts gesendet. null = Einstellung am Kontakt
        $e = new ERechnung($this->pdo, $this->orgId);
        $eRechnung ??= $r['art'] === 'storno' || $e->erhaelt($r);
        if ($eRechnung) {
            array_splice($anhaenge, 1, 0, [['name' => $e->dateiname($r), 'mime' => 'application/xml', 'inhalt' => $e->xml($id)]]);
        }
        $summe = array_sum(array_map(static fn(array $a): int => strlen($a['inhalt']), $anhaenge));
        if ($summe > RechnungAnhaenge::MAX_MAIL_BYTES) {
            throw new EingabeFehler('Rechnung und Anhänge sind zusammen ' . Archiv::groesseText($summe) . ' groß, per E-Mail gehen höchstens '
                . (RechnungAnhaenge::MAX_MAIL_BYTES / 1048576) . ' MB. Bitte weniger Anhänge auswählen.');
        }
        MarketingMail::geschaeftlichSenden($this->org(), $absenderName, $an, strcasecmp($vorgabe['an'], $an) === 0 ? $vorgabe['an_name'] : '', $betreff, $text, $anhaenge, $benutzerId);
        $this->pdo->prepare('UPDATE kbs_rechnungen SET versendet_am = ?, versendet_an = ? WHERE id = ? AND org_id = ?')
            ->execute([date('Y-m-d H:i:s'), Tresor::zu($this->orgId, $an), $id, $this->orgId]);
        if ($eRechnung) {
            $e->geladen($id);
        }
        if (!empty($r['chance_id'])) {
            (new Crm($this->pdo, $this->orgId))->aktivitaetAnlegen(['chance_id' => (int)$r['chance_id'], 'art' => 'mail',
                'text' => 'Rechnung ' . $r['nummer'] . ' per E-Mail an ' . $an . ' gesendet.'], $benutzerId);
        }
    }

    /** Neuer Entwurf aus einer Verkaufschance (Position = Titel × Wert). */
    public function ausChance(int $chanceId): int
    {
        $crm = new Crm($this->pdo, $this->orgId);
        $c = $crm->nachId($chanceId) ?? throw new EingabeFehler('Verkaufschance nicht gefunden.');
        $c['kontakt_id'] = $c['kontakt_id'] ?: $c['ansprechpartner_id'];
        if (empty($c['kontakt_id'])) {
            throw new EingabeFehler('Die Verkaufschance hat keinen Kontakt – bitte zuerst einen Kontakt zuordnen.');
        }
        if ($c['rechnung_id'] !== null && $this->nachId((int)$c['rechnung_id']) !== null) {
            return (int)$c['rechnung_id'];
        }
        $id = $this->entwurfSpeichern(null, ['kontakt_id' => $c['kontakt_id'], 'datum' => date('Y-m-d'), 'betreff' => 'Rechnung: ' . mb_substr($c['titel'], 0, 170), 'chance_id' => $chanceId],
            [['text' => $c['titel'], 'menge' => '1', 'einheit' => 'pauschal', 'einzelpreis' => Geld::ausDb($c['wert']), 'ust_satz' => 19]]);
        $crm->setzeRechnung($chanceId, $id);
        return $id;
    }

    /** Neuer Entwurf aus den noch nicht abgerechneten Zeiten eines Projekts (Stunden × Stundensatz). */
    public function ausProjektzeiten(int $projektId): int
    {
        $proj = new Projekte($this->pdo, $this->orgId);
        $p = $proj->nachId($projektId) ?? throw new EingabeFehler('Projekt nicht gefunden.');
        if (empty($p['kontakt_id'])) {
            throw new EingabeFehler('Das Projekt hat keinen Kunden – bitte zuerst einen Kontakt zuordnen.');
        }
        $zeiten = $proj->offeneZeiten($projektId);
        if ($zeiten === []) {
            throw new EingabeFehler('Es gibt keine offenen Zeiten zum Abrechnen.');
        }
        $positionen = [];
        foreach ($zeiten as $z) {
            $positionen[] = ['text' => datumDe($z['datum']) . ($z['text'] !== '' ? ': ' . $z['text'] : ': ' . $p['name']), 'menge' => (string)$z['stunden'],
                'einheit' => 'Std.', 'einzelpreis' => Geld::ausDb($p['stundensatz']), 'ust_satz' => 19];
        }
        $this->pdo->beginTransaction();
        try {
            $id = $this->entwurfSpeichern(null, ['kontakt_id' => $p['kontakt_id'], 'datum' => date('Y-m-d'), 'betreff' => 'Rechnung Projekt ' . mb_substr($p['name'], 0, 160),
                'projekt_id' => $projektId, 'leistungsdatum' => datumDe($zeiten[0]['datum']) . ' – ' . datumDe(end($zeiten)['datum'])], $positionen);
            $ids = array_column($zeiten, 'id');
            $this->pdo->prepare('UPDATE kbs_zeiten SET abgerechnet_rechnung_id = ? WHERE org_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
                ->execute([$id, $this->orgId, ...$ids]);
            $this->pdo->commit();
            return $id;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Kennzahlen für das Dashboard. Offen ist nur der Rest nach verrechneten Gutschriften; Gutschriften selbst sind nie offen. */
    public function kennzahlen(): array
    {
        $stmt = $this->pdo->prepare('SELECT id, art, status, datum, faellig_am, netto, brutto FROM kbs_rechnungen WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $k = ['offen_anzahl' => 0, 'offen_summe' => 0, 'ueberfaellig_anzahl' => 0, 'ueberfaellig_summe' => 0, 'entwuerfe' => 0, 'umsatz_jahr' => 0];
        $heute = date('Y-m-d');
        $verrechnet = $this->verrechnetJeRechnung();
        // Summen in PHP (die Beträge sind verschlüsselt)
        foreach ($stmt->fetchAll() as $r) {
            if ($r['status'] === 'offen' && $r['art'] === 'rechnung') {
                $offen = Geld::ausDb($r['brutto']) + ($verrechnet[(int)$r['id']] ?? 0);
                $k['offen_anzahl']++;
                $k['offen_summe'] += $offen;
                if ($r['faellig_am'] < $heute) {
                    $k['ueberfaellig_anzahl']++;
                    $k['ueberfaellig_summe'] += $offen;
                }
            } elseif ($r['status'] === 'entwurf') {
                $k['entwuerfe']++;
            }
            if (in_array($r['status'], ['offen', 'bezahlt'], true) && substr($r['datum'], 0, 4) === date('Y')) {
                $k['umsatz_jahr'] += Geld::ausDb($r['netto']);
            }
        }
        return $k;
    }

    // ---------- PDF ----------

    /**
     * PDF der Rechnung. $vorlage null: bei Entwürfen die gespeicherte Rechnungsvorlage der Organisation, bei gestellten
     * Rechnungen der festgehaltene Stand (ohne einen solchen der Standard). Plattform-Abrechnung: immer der Standard.
     */
    public function pdf(int $id, ?array $vorlage = null): string
    {
        $r = $this->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        // Abrechnung der Plattform: immer die Standardvorlage. Sonst gilt die übergebene Vorlage, bei Entwürfen die
        // gespeicherte, bei gestellten Rechnungen die festgehaltene (ohne festgehaltenen Stand der Standard).
        $plattform = $this->istPlattform($r);
        $vorlage = match (true) {
            $plattform => RechnungVorlage::standard(),
            $vorlage !== null => $vorlage,
            $r['status'] === 'entwurf' => (new RechnungVorlage($this->pdo, $this->orgId))->laden(),
            default => RechnungVorlage::ausJson($r['vorlage'] ?? null),
        };
        return $this->zeichnen($r, $this->absender($r), $vorlage, $plattform);
    }

    /** Organisation für das PDF: Absenderangaben und Kleinunternehmer-Regelung so, wie sie beim Stellen galten. */
    private function absender(array $r): array
    {
        $org = $this->org();
        if ((string)($r['e_stand'] ?? '') === '') {
            return $org;
        }
        $stand = json_decode($r['e_stand'], true, 8, JSON_THROW_ON_ERROR);
        foreach (['name', 'strasse', 'plz', 'ort', 'ust_id', 'steuernummer', 'telefon', 'email', 'iban', 'bic', 'handelsregister', 'bank', 'website', 'geschaeftsfuehrung'] as $k) {
            $org[$k] = $stand['verkaeufer'][$k] ?? $org[$k];
        }
        $org['kleinunternehmer'] = $stand['kleinunternehmer'] ? 1 : 0;
        return $org;
    }

    /** Gehört die Rechnung (oder die Ursprungsrechnung der Gutschrift) zur Abrechnung der Plattform? */
    private function istPlattform(array $r): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM kbs_plattform_abrechnungen WHERE rechnung_id IN (?, ?) LIMIT 1');
        $stmt->execute([(int)$r['id'], (int)($r['bezug_id'] ?? 0)]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Muster-PDF mit erfundenem Empfänger und Positionen für die Vorschau einer Vorlage; speichert nichts. Unbekannte
     * Platzhalter der Vorlagentexte nennt ein Hinweis am Ende des Musters.
     */
    public function musterPdf(array $vorlage): string
    {
        $org = $this->org();
        $unbekannt = RechnungVorlage::unbekannte(($vorlage['betreff'] ?? '') . "\n" . ($vorlage['einleitung'] ?? '') . "\n" . ($vorlage['schluss'] ?? ''));
        $hinweis = $unbekannt === [] ? '' : 'Hinweis zur Vorschau – unbekannte Platzhalter: ' . implode(', ', $unbekannt) . '. Sie stehen unverändert auf der Rechnung.';
        $satz = (int)$org['kleinunternehmer'] === 1 ? 0 : 19;
        $position = fn(int $pos, string $text, string $menge, string $einheit, string $preis): array =>
            ['pos' => $pos, 'text' => $text, 'menge' => $menge, 'einheit' => $einheit, 'einzelpreis' => $preis, 'ust_satz' => $satz];
        return $this->zeichnen([
            'art' => 'rechnung', 'status' => 'offen', 'nummer' => 'RE-00001-' . date('Y'), 'bezug_id' => null,
            'datum' => date('Y-m-d'), 'faellig_am' => date('Y-m-d', strtotime('+14 days')), 'leistungsdatum' => '',
            'empfaenger' => "Beispiel AG\nMusterstraße 1\n12345 Musterstadt", 'betreff' => 'Rechnung', 'einleitung' => '', 'schluss' => '',
            'positionen' => [$position(1, 'Beratung', '3.00', 'Std.', '120.00'), $position(2, 'Schulungsunterlagen', '2.00', 'Stk.', '45.50')],
        ], $org, $vorlage, false, $hinweis);
    }

    private function zeichnen(array $r, array $org, array $vorlage, bool $plattform, string $hinweis = ''): string
    {
        $v = array_replace(RechnungVorlage::standard(), $vorlage);
        // Schriftfaktor auf Größen und Zeilenabstände; die Seitenränder bleiben
        $faktor = ['klein' => 0.9, 'gross' => 1.1][$v['schrift']] ?? 1.0;
        $g = fn(float $wert): float => round($wert * $faktor, 2);
        $gutschrift = $r['art'] === 'gutschrift';
        $storno = $r['art'] === 'storno';
        $korrektur = $gutschrift || $storno; // Bezug statt Fälligkeit, keine Vorlagentexte
        $vz = $this->vorzeichen($r);
        $summen = $vz < 0 ? self::betraege($this->summenJeSatz($r)) : $this->summenJeSatz($r);
        // Texte der Vorlage (nie bei Gutschriften); was in der Rechnung steht, geht vor
        $werte = ['{nummer}' => $r['nummer'] ?? 'ENTWURF', '{datum}' => datumDe($r['datum']), '{faellig}' => datumDe($r['faellig_am']),
            '{betrag}' => Geld::format($summen['brutto']) . ' €', '{empfaenger}' => trim(explode("\n", $r['empfaenger'])[0])];
        $vorlagenText = fn(string $schluessel): string => $korrektur ? '' : RechnungVorlage::einsetzen((string)$v[$schluessel], $werte);
        $farben = Themen::werte((string)$org['thema'], $org['thema_primaer'], $org['thema_akzent']);
        // Eigenes Briefpapier (nur mit lesbarer Datei für die erste Seite): Seitenhintergrund statt Kopfband und Logo,
        // freie Ränder oben und unten. Ohne bleibt alles wie in der Standardvorlage, auch die Fußzeile (Pflichtangaben).
        $briefpapier = new RechnungBriefpapier($this->pdo, $this->orgId);
        $papier = $plattform || $v['briefpapier_seite1'] === null ? null : $briefpapier->pfad((int)$v['briefpapier_seite1']);
        $papierFolge = $papier === null || $v['briefpapier_folge'] === null ? null : $briefpapier->pfad((int)$v['briefpapier_folge']);
        $mitFuss = $papier === null || $v['fusszeile'];
        $pt = 2.834645; // 1 mm in PDF-Punkten
        $oben = 842 - $v['rand_oben'] * $pt;
        $unten = $v['rand_unten'] * $pt;
        // Verschiebung des Kopfblocks (Absender, Empfänger, Rechnungsdaten, Betreff)
        $versatz = $papier === null ? 0.0 : $oben - 712;
        $pdf = new MinimalPdf();
        $pdf->addPage();
        if ($papier !== null) {
            $pdf->bild($papier, 0, 0, 595, 842);
        }
        $links = 56.0;
        $rechts = 539.0;

        // Kopfband in der Primärfarbe
        if ($v['kopfband'] && $papier === null) {
            $pdf->farbFlaeche(0, 806, 595, 36, $farben['primaer']);
            $pdf->farbFlaeche(0, 803, 595, 3, $farben['akzent']);
        }
        // Abrechnung der Plattform: tritt als „KI Business Suite“ mit deren Logo auf. Der rechtliche Name der
        // Betreiber-Organisation bleibt in der Fußzeile (Pflichtangabe auf Rechnungen).
        $kopfName = $plattform ? 'KI Business Suite' : $org['name'];
        $logo = $plattform ? __DIR__ . '/../assets/img/mail-logo.jpg' : Logo::pfad($org['logo_datei']);
        $logoGezeigt = false;
        if ($logo !== null && $v['logo'] !== 'aus' && $papier === null) {
            $info = @getimagesize($logo);
            if ($info !== false && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) && $info[0] * $info[1] <= 800000) {
                try {
                    $h = $plattform ? 56.0 : 46.0;  // KBS-Logo trägt Schrift und braucht mehr Höhe
                    $b = min(150.0, $h * $info[0] / $info[1]);
                    $h = $b * $info[1] / $info[0];
                    $pdf->bild($logo, $v['logo'] === 'links' ? $links : $rechts - $b, $plattform ? 736 : 742, $b, $h);
                    $logoGezeigt = true;
                } catch (Throwable) {
                    $logoGezeigt = false;
                }
            }
        }
        if ($v['kopfband'] && $papier === null) {
            $pdf->textFarbe(Themen::textFarbe($farben['primaer']));
            // Steht das Logo links, rückt der Name nach rechts
            if ($logoGezeigt && $v['logo'] === 'links') {
                $pdf->textRechts($kopfName, $rechts, 819, $g(12), true);
            } else {
                $pdf->text($kopfName, $links, 819, $g(12), true);
            }
            $pdf->textFarbe('#1f2430');
        }

        // Absenderzeile und Empfänger
        if ($v['absenderzeile']) {
            $pdf->textFarbe('#6b7280');
            $pdf->text(implode(' · ', array_filter([$kopfName, $org['strasse'], trim($org['plz'] . ' ' . $org['ort'])])), $links, 712 + $versatz, $g(7));
            $pdf->linie($links, 708 + $versatz, $links + 240, 708 + $versatz);
        }
        $pdf->textFarbe('#1f2430');
        $y = 694.0 + $versatz;
        foreach (explode("\n", $r['empfaenger']) as $zeile) {
            $pdf->text($zeile, $links, $y, $g(10.5));
            $y -= $g(14);
        }

        // Rechnungsdaten rechts (Gutschrift: eigene Überschriften, Bezug statt Fälligkeit, Beträge positiv)
        $bezug = $this->bezug($r);
        $daten = $korrektur ? [
            ($storno ? 'Stornonummer' : 'Gutschriftsnummer') => $r['nummer'] ?? 'ENTWURF',
            ($storno ? 'Stornodatum' : 'Gutschriftsdatum') => datumDe($r['datum']),
            'Zur Rechnung' => ($bezug['nummer'] ?? '') . ' vom ' . datumDe($bezug['datum'] ?? $r['datum']),
            'Leistungszeitraum' => $r['leistungsdatum'] !== '' ? $r['leistungsdatum'] : datumDe($r['datum']),
        ] : [
            'Rechnungsnummer' => $r['nummer'] ?? 'ENTWURF',
            'Rechnungsdatum' => datumDe($r['datum']),
            'Leistungszeitraum' => $r['leistungsdatum'] !== '' ? $r['leistungsdatum'] : datumDe($r['datum']),
            'Fällig am' => datumDe($r['faellig_am']),
        ];
        if ($org['ust_id'] !== '') {
            $daten['USt-IdNr.'] = $org['ust_id'];
        } elseif ($org['steuernummer'] !== '') {
            $daten['Steuernummer'] = $org['steuernummer'];
        }
        if ((string)($r['referenz'] ?? '') !== '') {
            $daten['Referenz'] = $r['referenz'];
        }
        $y = 700.0 + $versatz;
        foreach ($daten as $k => $wert) {
            $pdf->textFarbe('#6b7280');
            $pdf->text($k, 360, $y, $g(8.5));
            $pdf->textFarbe('#1f2430');
            $pdf->textRechts((string)$wert, $rechts, $y, $g(9), in_array($k, ['Rechnungsnummer', 'Gutschriftsnummer', 'Stornonummer'], true));
            $y -= $g(13);
        }

        // Tiefste Grundlinien: Positionen wie bisher; Einleitung, Summenblock und Schluss erst kurz vor der Fußzeilenlinie (y = 92),
        // damit eine Rechnung ohne Vorlage unverändert bleibt
        $grenzePositionen = 140.0;
        $grenzeText = 96.0;
        $seitenAnfang = 780.0;
        if ($papier !== null) {
            // Über der Fußzeile (Linie bei unten + 48) bzw. ohne sie über der Zeile der Seitenzahl
            $grenzePositionen = $grenzeText = $unten + ($mitFuss ? 96 : 14);
            $seitenAnfang = $oben - 16;
        }
        $neueSeite = function () use ($pdf, &$y, $papierFolge, $seitenAnfang): void {
            $pdf->addPage();
            if ($papierFolge !== null) {
                $pdf->bild($papierFolge, 0, 0, 595, 842);
            }
            $y = $seitenAnfang;
        };

        // Betreff und Einleitung; der Betreff der Vorlage ersetzt nur die Formularvorgabe „Rechnung“
        $y = 590.0 + $versatz;
        $betreff = $r['betreff'] === 'Rechnung' ? ($vorlagenText('betreff') ?: $r['betreff']) : $r['betreff'];
        $betreff = (string)preg_replace('/\s*\R\s*/u', ' ', $betreff);
        $titel = $r['status'] === 'entwurf' ? 'ENTWURF – ' . $betreff : $betreff;
        // Umbrechen erst, wenn die Zeile über den rechten Blattrand (595) liefe
        $titelBreite = $pdf->breiteFett($titel, $g(15));
        $titelZeilen = $links + $titelBreite > 595
            ? $pdf->umbrechen($titel, ($rechts - $links) * $pdf->breite($titel, $g(15)) / $titelBreite, $g(15)) : [$titel];
        $pdf->textFarbe($farben['primaer']);
        foreach ($titelZeilen as $i => $zeile) {
            $y -= $i > 0 ? $g(18) : 0;
            $pdf->text($zeile, $links, $y, $g(15), true);
        }
        $pdf->textFarbe('#1f2430');
        $y -= $g(22);
        $einleitung = $r['einleitung'] ?: ($vorlagenText('einleitung')
            ?: ($storno ? 'wir stornieren den folgenden Beleg:' : ($gutschrift ? 'wir schreiben Ihnen folgenden Betrag gut:' : 'vielen Dank für Ihren Auftrag. Wir berechnen Ihnen folgende Leistungen:')));
        foreach ($pdf->umbrechen($einleitung, $rechts - $links, $g(10)) as $zeile) {
            if ($y < $grenzeText) {
                $neueSeite();
            }
            $pdf->text($zeile, $links, $y, $g(10));
            $y -= $g(14);
        }

        // Positionstabelle
        $y -= $g(10);
        $textX = $v['spalte_pos'] ? $links + 30 : $links;
        $textBreite = $links + 250 - $textX;
        $mehrereSaetze = count(array_unique(array_column($r['positionen'], 'ust_satz'))) > 1;
        $positionen = [];
        foreach ($r['positionen'] as $p) {
            $positionen[] = [$p, $pdf->umbrechen($p['text'] . ($mehrereSaetze ? ' (' . (int)$p['ust_satz'] . ' %)' : ''), $textBreite, $g(9.5))];
        }
        // Tabellenkopf nicht in die Fußzeile setzen
        if ($y < $grenzeText) {
            $neueSeite();
        }
        $pdf->farbFlaeche($links - 4, $y - $g(5), $rechts - $links + 8, $g(18), Themen::mischen($farben['primaer'], '#ffffff', 0.9));
        if ($v['spalte_pos']) {
            $pdf->text('Pos.', $links, $y, $g(8.5), true);
        }
        $pdf->text('Bezeichnung', $textX, $y, $g(8.5), true);
        $pdf->textRechts('Menge', 400, $y, $g(8.5), true);
        $pdf->textRechts('Einzelpreis', 470, $y, $g(8.5), true);
        $pdf->textRechts('Betrag', $rechts, $y, $g(8.5), true);
        $y -= $g(20);
        $ku = (int)$org['kleinunternehmer'] === 1;
        foreach ($positionen as [$p, $zeilen]) {
            if ($y - $g(14) * count($zeilen) < $grenzePositionen) {
                $neueSeite();
            }
            if ($v['spalte_pos']) {
                $pdf->text((string)$p['pos'], $links, $y, $g(9.5));
            }
            foreach ($zeilen as $i => $z) {
                $pdf->text($z, $textX, $y - $g(13) * $i, $g(9.5));
            }
            $menge = rtrim(rtrim(number_format((float)$p['menge'], 2, ',', '.'), '0'), ',');
            $pdf->textRechts($v['spalte_einheit'] ? $menge . ' ' . $p['einheit'] : $menge, 400, $y, $g(9.5));
            $pdf->textRechts(Geld::format($vz * Geld::ausDb($p['einzelpreis'])) . ' €', 470, $y, $g(9.5));
            $pdf->textRechts(Geld::format($vz * (int)round((float)$p['menge'] * Geld::ausDb($p['einzelpreis']))) . ' €', $rechts, $y, $g(9.5));
            $y -= $g(13) * count($zeilen) + $g(6);
        }

        // Summenblock: bleibt zusammen auf einer Seite
        $summenZeilen = [['Summe netto', $summen['netto'], false]];
        if (!$ku) {
            foreach ($summen['je_satz'] as $satz => $s) {
                if ($satz > 0) {
                    $summenZeilen[] = ['zzgl. ' . $satz . ' % USt auf ' . Geld::format($s['netto']) . ' €', $s['ust'], false];
                }
            }
        }
        $summenZeilen[] = [$storno ? 'Stornobetrag' : ($gutschrift ? 'Gutschriftsbetrag' : 'Rechnungsbetrag'), $summen['brutto'], true];
        if ($y - $g(12) - $g(15) * (count($summenZeilen) - 1) < $grenzeText) {
            $neueSeite();
        }
        // Beschriftungen rücken nach links, wenn sie sonst in den Betrag liefen
        $summenX = 340.0;
        foreach ($summenZeilen as [$titel, $cent, $fett]) {
            $messen = fn(string $text): float => $fett ? $pdf->breiteFett($text, $g(9.5)) : $pdf->breite($text, $g(9.5));
            $beschriftung = $messen($titel);
            $betragBreite = $messen(Geld::format($cent) . ' €');
            if (340 + $beschriftung > $rechts - $betragBreite) {
                $summenX = min($summenX, floor($rechts - $betragBreite - $beschriftung - 6));
            }
        }
        $pdf->linie($summenX - 10, $y + 2, $rechts, $y + 2);
        $y -= $g(12);
        foreach ($summenZeilen as [$titel, $cent, $fett]) {
            if ($fett) {
                $pdf->farbFlaeche($summenX - 6, $y - $g(5), $rechts - $summenX + 10, $g(16), Themen::mischen($farben['akzent'], '#ffffff', 0.85));
            }
            $pdf->text($titel, $summenX, $y, $g(9.5), $fett);
            $pdf->textRechts(Geld::format($cent) . ' €', $rechts, $y, $g(9.5), $fett);
            $y -= $g(15);
        }

        // Schlusstext; die Hinweise zur Umsatzsteuer stehen auch hinter dem Text der Vorlage
        $y -= $g(14);
        $schluss = $r['schluss'] ?: ($vorlagenText('schluss') ?: ($storno ? 'Der genannte Beleg ist damit aufgehoben.' : ($gutschrift ? $this->gutschriftSchluss($r)
            : 'Bitte überweisen Sie den Rechnungsbetrag bis zum ' . datumDe($r['faellig_am']) . ' unter Angabe der Rechnungsnummer'
            . ($org['iban'] !== '' ? ' auf das ' . ($mitFuss ? 'unten ' : '') . 'genannte Konto.' : '.'))));
        if ($ku) {
            $schluss .= "\nGemäß § 19 UStG wird keine Umsatzsteuer berechnet.";
        } elseif (isset($summen['je_satz'][0])) {
            $grund = ERechnungXml::ust0Text((string)($r['ust0_grund'] ?? ''), (string)($r['ust0_paragraf'] ?? ''));
            $schluss .= "\n" . ($grund === null ? 'Positionen mit 0 % sind nicht steuerbar bzw. steuerfrei.' : $grund . (str_ends_with($grund, '.') ? '' : '.'));
        }
        foreach ($pdf->umbrechen($schluss, $rechts - $links, $g(10)) as $z) {
            if ($y < $grenzeText) {
                $neueSeite();
            }
            $pdf->text($z, $links, $y, $g(10));
            $y -= $g(14);
        }

        // Nur im Muster der Vorschau
        if ($hinweis !== '') {
            $y -= $g(14);
            $pdf->textFarbe('#b42318');
            foreach ($pdf->umbrechen($hinweis, $rechts - $links, $g(9)) as $z) {
                if ($y < $grenzeText) {
                    $neueSeite();
                }
                $pdf->text($z, $links, $y, $g(9));
                $y -= $g(13);
            }
        }

        // Fußzeile auf jeder Seite (mit Briefpapier über dem freien Rand, abschaltbar)
        $fuss = [
            [$org['name'], $org['strasse'], trim($org['plz'] . ' ' . $org['ort']), $org['geschaeftsfuehrung'] !== '' ? 'Vertreten durch ' . $org['geschaeftsfuehrung'] : ''],
            [trim($org['telefon']) !== '' ? 'Telefon: ' . trim($org['telefon']) : '', trim($org['email']) !== '' ? 'E-Mail: ' . trim($org['email']) : '',
                self::internetAdresse($org['website']) !== '' ? 'Internet: ' . self::internetAdresse($org['website']) : '', $org['handelsregister']],
            [$org['bank'], $org['iban'] !== '' ? 'IBAN ' . trim(chunk_split($org['iban'], 4, ' ')) : '', $org['bic'] !== '' ? 'BIC ' . $org['bic'] : '',
                $org['steuernummer'] !== '' ? 'St.-Nr. ' . $org['steuernummer'] : ''],
        ];
        for ($s = 0; $s < $pdf->seitenAnzahl(); $s++) {
            $pdf->waehleSeite($s);
            $pdf->textFarbe('#6b7280');
            if ($mitFuss) {
                $linie = $papier === null ? 92.0 : $unten + 48;
                $pdf->linie($links, $linie, $rechts, $linie);
            }
            foreach ($mitFuss ? $fuss : [] as $sp => $zeilen) {
                $yy = $papier === null ? 80.0 : $unten + 36;
                $umbrochen = [];
                foreach (array_filter($zeilen, fn($z) => trim((string)$z) !== '') as $angabe) {
                    array_push($umbrochen, ...$pdf->umbrechenAdresse((string)$angabe, 155, $g(7.5)));
                }
                // Mehr als vier Zeilen rücken enger, damit sie nicht in den freien Rand des Briefpapiers laufen
                $abstand = count($umbrochen) > 4 ? $g(9) : $g(10);
                foreach ($umbrochen as $z) {
                    $pdf->text($z, $links + $sp * 165, $yy, $g(7.5));
                    $yy -= $abstand;
                }
            }
            if ($pdf->seitenAnzahl() > 1) {
                $seite = 'Seite ' . ($s + 1) . ' von ' . $pdf->seitenAnzahl();
                if ($papier === null) {
                    $pdf->textRechts($seite, $rechts, 40, $g(7.5));
                } elseif ($mitFuss) {
                    // Unter der Fußzeile läge sie im freien Rand, deshalb über der Linie
                    $pdf->textRechts($seite, $rechts, $unten + 52, $g(7.5));
                } else {
                    // Eigene Zeile unter dem Text (Umbruchgrenze unten + 14)
                    $pdf->textRechts($seite, $rechts, $unten, $g(7.5));
                }
            }
        }
        return $pdf->alsString();
    }
}
