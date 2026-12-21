<?php
declare(strict_types=1);

/** CRM: Verkaufschancen mit Phasen (Pipeline) und Aktivitäten je Organisation. */
final class Crm
{
    /** Phase => [Bezeichnung, Vorgabe-Wahrscheinlichkeit in %] */
    public const PHASEN = [
        'neu' => ['Neu', 10],
        'qualifiziert' => ['Qualifiziert', 25],
        'angebot' => ['Angebot', 50],
        'verhandlung' => ['Verhandlung', 75],
        'bestaetigt' => ['Bestätigt', 90],
        'gewonnen' => ['Gewonnen', 100],
        'verloren' => ['Verloren', 0],
    ];
    public const OFFEN = ['neu', 'qualifiziert', 'angebot', 'verhandlung', 'bestaetigt'];
    /** Reise gebucht? */
    public const REISE = ['nein' => 'Nein', 'bahn' => 'Bahn', 'auto' => 'Auto', 'flugzeug' => 'Flugzeug'];
    public const LOKATIONEN = ['online' => 'Online', 'inhouse' => 'Inhouse', 'hotel' => 'Hotel', 'konferenzzentrum' => 'Konferenzzentrum', 'messe' => 'Messe'];
    public const AKTIVITAETEN = ['notiz' => 'Notiz', 'anruf' => 'Anruf', 'mail' => 'E-Mail', 'termin' => 'Termin'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    private const AUSWAHL = 'SELECT c.*, k.typ AS kontakt_typ, k.vorname, k.nachname, k.firmenname, f.firmenname AS kontakt_firma, b.name AS verantwortlich,
        a.vorname AS ap_vorname, a.nachname AS ap_nachname, a.kontakt_rolle AS ap_rolle
        FROM kbs_crm_chancen c
        LEFT JOIN kbs_kontakte k ON k.id = c.kontakt_id AND k.org_id = c.org_id
        LEFT JOIN kbs_kontakte f ON f.id = k.firma_id AND f.org_id = c.org_id
        LEFT JOIN kbs_kontakte a ON a.id = c.ansprechpartner_id AND a.org_id = c.org_id
        LEFT JOIN kbs_benutzer b ON b.id = c.verantwortlich_id AND b.org_id = c.org_id';

    /** Firma (bzw. Kontakt) der Chance, ohne Ansprechpartner. */
    public static function firmaName(array $c): string
    {
        if (empty($c['kontakt_id'])) {
            return '';
        }
        if ($c['kontakt_typ'] === 'firma') {
            return (string)$c['firmenname'];
        }
        return trim($c['vorname'] . ' ' . $c['nachname']) . ($c['kontakt_firma'] ? ' (' . $c['kontakt_firma'] . ')' : '');
    }

    public static function ansprechpartnerName(array $c): string
    {
        return empty($c['ansprechpartner_id']) ? '' : trim($c['ap_vorname'] . ' ' . $c['ap_nachname']);
    }

    /** Firma und Ansprechpartner, z. B. „Tomato Akademie GmbH · Eva Müller“. */
    public static function kontaktName(array $c): string
    {
        return implode(' · ', array_filter([self::firmaName($c), self::ansprechpartnerName($c)], fn($t) => $t !== ''));
    }

    /** Verkaufschancen, immer nach dem Startdatum (Start des Projekts) aufsteigend; ohne Startdatum zuletzt. */
    public function liste(string $suche = '', string $phase = '', ?int $kontaktId = null, string $jahr = ''): array
    {
        $sql = self::AUSWAHL . ' WHERE c.org_id = ?';
        $p = [$this->orgId];
        if (isset(self::PHASEN[$phase])) {
            $sql .= ' AND c.phase = ?';
            $p[] = $phase;
        } elseif ($phase === 'offen') {
            $sql .= " AND c.phase IN ('neu','qualifiziert','angebot','verhandlung','bestaetigt')";
        }
        if ($kontaktId !== null) {
            $sql .= ' AND (c.kontakt_id = ? OR k.firma_id = ? OR c.ansprechpartner_id = ?)';
            array_push($p, $kontaktId, $kontaktId, $kontaktId);
        }
        [$imJahr, $jahrWerte] = self::jahrBedingung($jahr, 'c.projektstart_am');
        $sql .= $imJahr;
        array_push($p, ...$jahrWerte);
        $stmt = $this->pdo->prepare($sql . ' ORDER BY (c.projektstart_am IS NULL), c.projektstart_am, (c.naechster_schritt_am IS NULL), c.naechster_schritt_am, c.geaendert_am DESC');
        $stmt->execute($p);
        // Suche in PHP (verschlüsselte Spalten)
        return array_values(array_filter($stmt->fetchAll(), fn($c) => Tresor::passt($suche, $c['titel'], $c['firmenname'], $c['nachname'], $c['kontakt_firma'], $c['ap_nachname'],
            trim($c['ap_vorname'] . ' ' . $c['ap_nachname']))));
    }

    /** Auswahl „Jahr“ aus einer Eingabe: vierstellig, „ohne“ (ohne Startdatum) oder '' für alle. */
    public static function jahrWert(mixed $wert): string
    {
        return is_string($wert) && ($wert === 'ohne' || preg_match('/^\d{4}$/D', $wert)) ? $wert : '';
    }

    /** @return array{0: string, 1: list<string>} SQL-Zusatz und Werte für das Jahr des Projektstarts */
    private static function jahrBedingung(string $jahr, string $spalte): array
    {
        return match (self::jahrWert($jahr)) {
            '' => ['', []],
            'ohne' => [" AND $spalte IS NULL", []],
            default => [" AND $spalte BETWEEN ? AND ?", ["$jahr-01-01", "$jahr-12-31"]],
        };
    }

    /** Vorhandene Jahre des Projektstarts, neuestes zuerst. */
    public function jahre(): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT YEAR(projektstart_am) AS jahr FROM kbs_crm_chancen WHERE org_id = ? AND projektstart_am IS NOT NULL ORDER BY jahr DESC');
        $stmt->execute([$this->orgId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare(self::AUSWAHL . ' WHERE c.id = ? AND c.org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Legt eine Chance an oder ändert sie. Ändern sich „Nächster Schritt“/„Fällig am“ oder die Notiz, wird die
     * bisherige Eingabe in kbs_crm_historie aufbewahrt ($benutzerId = wer sie ersetzt hat).
     */
    public function speichern(?int $id, array $d, ?int $benutzerId = null): int
    {
        $titel = trim((string)($d['titel'] ?? ''));
        if ($titel === '' || mb_strlen($titel) > 190) {
            throw new EingabeFehler('Bitte einen Titel angeben (höchstens 190 Zeichen).');
        }
        $phase = (string)($d['phase'] ?? 'neu');
        if (!isset(self::PHASEN[$phase])) {
            throw new EingabeFehler('Unbekannte Phase.');
        }
        // Kontakt = Firma, dazu optional ein Ansprechpartner (Person, gehört zur Firma, falls er einer zugeordnet ist).
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $kontaktId = null;
        if (!empty($d['kontakt_id'])) {
            $kontakt = $kontakte->nachId((int)$d['kontakt_id']) ?? throw new EingabeFehler('Die gewählte Firma existiert nicht.');
            $kontaktId = (int)$kontakt['id'];
        }
        $apId = null;
        if (!empty($d['ansprechpartner_id'])) {
            $ap = $kontakte->nachId((int)$d['ansprechpartner_id']);
            if ($ap === null || $ap['typ'] !== 'person') {
                throw new EingabeFehler('Der gewählte Ansprechpartner existiert nicht.');
            }
            $apId = (int)$ap['id'];
            if ($kontaktId === null && $ap['firma_id'] !== null) {
                $kontaktId = (int)$ap['firma_id'];
            } elseif ($kontaktId !== null && $ap['firma_id'] !== null && (int)$ap['firma_id'] !== $kontaktId) {
                throw new EingabeFehler('Der Ansprechpartner gehört nicht zur gewählten Firma.');
            }
        }
        $reise = (string)($d['reise'] ?? 'nein');
        if (!isset(self::REISE[$reise])) {
            throw new EingabeFehler('Unbekannte Angabe zur Reise.');
        }
        $lokation = (string)($d['lokation'] ?? '');
        if ($lokation !== '' && !isset(self::LOKATIONEN[$lokation])) {
            throw new EingabeFehler('Unbekannte Lokation.');
        }
        $verantwortlich = null;
        if (!empty($d['verantwortlich_id'])) {
            (new Benutzer($this->pdo, $this->orgId))->nachId((int)$d['verantwortlich_id']) ?? throw new EingabeFehler('Unbekannter Benutzer.');
            $verantwortlich = (int)$d['verantwortlich_id'];
        }
        $wert = trim((string)($d['wert'] ?? '')) === '' ? 0 : Geld::parse((string)$d['wert']);
        if ($wert < 0) {
            throw new EingabeFehler('Der Wert darf nicht negativ sein.');
        }
        $wkt = trim((string)($d['wahrscheinlichkeit'] ?? '')) === '' ? self::PHASEN[$phase][1] : (int)$d['wahrscheinlichkeit'];
        if ($wkt < 0 || $wkt > 100) {
            throw new EingabeFehler('Die Wahrscheinlichkeit muss zwischen 0 und 100 % liegen.');
        }
        $schritt = trim((string)($d['naechster_schritt'] ?? ''));
        if (mb_strlen($schritt) > 190) {
            throw new EingabeFehler('Der nächste Schritt ist zu lang.');
        }
        $w = [
            'titel' => $titel, 'kontakt_id' => $kontaktId, 'ansprechpartner_id' => $apId, 'phase' => $phase, 'wert' => Geld::fuerDb($wert), 'wahrscheinlichkeit' => $wkt,
            'erwartet_am' => datumEingabe($d['erwartet_am'] ?? '', 'Erwarteter Abschluss'),
            'projektstart_am' => datumEingabe($d['projektstart_am'] ?? '', 'Start des Projekts'),
            'naechster_schritt' => $schritt, 'naechster_schritt_am' => datumEingabe($d['naechster_schritt_am'] ?? '', 'Datum des nächsten Schritts'),
            'verantwortlich_id' => $verantwortlich, 'angebot_erstellt' => !empty($d['angebot_erstellt']) ? 1 : 0, 'unterlagen_erstellt' => !empty($d['unterlagen_erstellt']) ? 1 : 0, 'reise' => $reise, 'lokation' => $lokation,
            'unterkunft_gebucht' => !empty($d['unterkunft_gebucht']) ? 1 : 0, 'notiz' => mb_substr(trim((string)($d['notiz'] ?? '')), 0, 5000),
        ];
        $neu = $w;
        $w = Tresor::werteZu($this->orgId, 'kbs_crm_chancen', $w);
        if ($id === null) {
            $spalten = array_keys($w);
            $this->pdo->prepare('INSERT INTO kbs_crm_chancen (org_id, ' . implode(', ', $spalten) . ') VALUES (?, ' . implode(', ', array_fill(0, count($spalten), '?')) . ')')
                ->execute([$this->orgId, ...array_values($w)]);
            $neueId = (int)$this->pdo->lastInsertId();
            $this->phaseVermerken($neueId, null, $phase, $benutzerId);
            return $neueId;
        }
        $alt = $this->nachId($id) ?? throw new EingabeFehler('Verkaufschance nicht gefunden.');
        $this->pdo->beginTransaction();
        try {
            $setze = implode(', ', array_map(fn($s) => "$s = ?", array_keys($w)));
            $this->pdo->prepare("UPDATE kbs_crm_chancen SET $setze WHERE id = ? AND org_id = ?")->execute([...array_values($w), $id, $this->orgId]);
            if ($alt['phase'] !== $phase) {
                $this->phaseVermerken($id, $alt['phase'], $phase, $benutzerId);
            }
            $this->schrittVermerken($alt, $neu['naechster_schritt'], $neu['naechster_schritt_am'], $benutzerId);
            $altNotiz = trim((string)$alt['notiz']);
            if ($altNotiz !== '' && $altNotiz !== $neu['notiz']) {
                $this->historieAnlegen($id, 'notiz', $altNotiz, null, $benutzerId);
            }
            $this->pdo->commit();
        } catch (Throwable $ex) {
            $this->pdo->rollBack();
            throw $ex;
        }
        return $id;
    }

    /**
     * Setzt nur „Nächster Schritt“ und dessen Datum ($am: JJJJ-MM-TT oder leer). Der bisherige Stand kommt wie beim Bearbeiten
     * in die Historie.
     */
    public function naechsterSchrittSetzen(int $id, string $text, string $am, ?int $benutzerId): void
    {
        $text = trim($text);
        if (mb_strlen($text) > 190) {
            throw new EingabeFehler('Der nächste Schritt ist zu lang.');
        }
        $datum = datumEingabe($am, 'Datum des nächsten Schritts');
        $alt = $this->nachId($id) ?? throw new EingabeFehler('Verkaufschance nicht gefunden.');
        $w = Tresor::werteZu($this->orgId, 'kbs_crm_chancen', ['naechster_schritt' => $text, 'naechster_schritt_am' => $datum]);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE kbs_crm_chancen SET naechster_schritt = ?, naechster_schritt_am = ? WHERE id = ? AND org_id = ?')
                ->execute([$w['naechster_schritt'], $w['naechster_schritt_am'], $id, $this->orgId]);
            $this->schrittVermerken($alt, $text, $datum, $benutzerId);
            $this->pdo->commit();
        } catch (Throwable $ex) {
            $this->pdo->rollBack();
            throw $ex;
        }
    }

    /** CSV (Semikolon, UTF-8 mit BOM, für Excel) der Verkaufschancen aus liste(). */
    public static function csv(array $liste): string
    {
        $h = fopen('php://temp', 'r+');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, ['Titel', 'Kontakt', 'Phase', 'Wert netto', 'Lokation', 'Wahrscheinlichkeit (%)', 'Start', 'Ende', 'Nächster Schritt', 'Fällig am', 'Verantwortlich'], ';', '"', '');
        // Formel-Einschleusung verhindern: Werte, die mit = + - @ beginnen, bekommen ein Hochkomma
        $zelle = fn($wert) => is_string($wert) && preg_match('/^[=+\-@]/', $wert) ? "'" . $wert : $wert;
        foreach ($liste as $c) {
            fputcsv($h, array_map($zelle, [$c['titel'], self::kontaktName($c), self::PHASEN[$c['phase']][0] ?? $c['phase'], Geld::format(Geld::ausDb($c['wert']), false),
                self::LOKATIONEN[$c['lokation'] ?? ''] ?? '', (int)$c['wahrscheinlichkeit'], datumDe($c['projektstart_am']), datumDe($c['erwartet_am']), $c['naechster_schritt'], datumDe($c['naechster_schritt_am']),
                (string)$c['verantwortlich']]), ';', '"', '');
        }
        rewind($h);
        $csv = (string)stream_get_contents($h);
        fclose($h);
        return $csv;
    }

    /** PDF (A4 quer) der Verkaufschancen aus liste(), mit denselben Spalten wie die Liste und den Summen. */
    public static function pdf(array $liste, string $organisation, string $suche = '', string $jahr = ''): string
    {
        // Spalten: Überschrift => [Breite, rechtsbündig]
        $spalten = ['Titel' => [130, false], 'Kontakt' => [108, false], 'Phase' => [62, false], 'Wert' => [60, true], 'Lokation' => [70, false], 'Start' => [54, false], 'Ende' => [54, false],
            'Nächster Schritt' => [130, false], 'Verantwortlich' => [74, false]];
        $groesse = 8.5;
        $pdf = new MinimalPdf(true);
        $rechts = 50 + $pdf->contentWidth();
        $zeile = function (array $werte, bool $fett) use ($pdf, $spalten, $groesse): void {
            $teile = [];
            foreach (array_values($spalten) as $i => [$breite]) {
                $teile[] = $pdf->umbrechen((string)$werte[$i], $breite - 8, $groesse);
            }
            $hoehe = max(array_map('count', $teile));
            for ($n = 0; $n < $hoehe; $n++) {
                $x = 50.0;
                $zellen = [];
                foreach (array_values($spalten) as $i => [$breite, $rechtsbuendig]) {
                    $zellen[] = ['text' => $teile[$i][$n] ?? '', 'x' => $x, 'breite' => $breite - 8, 'align' => $rechtsbuendig ? 'right' : 'left', 'groesse' => $groesse, 'fett' => $fett];
                    $x += $breite;
                }
                $pdf->zeile($zellen, 11);
            }
        };
        $linie = function () use ($pdf, $rechts): void {
            $pdf->linie(50, $pdf->y() + 5, $rechts, $pdf->y() + 5);
            $pdf->moveDown(8);
        };
        $kopf = function () use ($zeile, $linie, $spalten): void {
            $zeile(array_keys($spalten), true);
            $linie();
        };

        $pdf->addPage();
        $pdf->heading('Verkaufschancen' . match ($jahr) { '' => '', 'ohne' => ' ohne Startdatum', default => ' ' . $jahr }, 17);
        $wert = $gewichtet = 0;
        foreach ($liste as $c) {
            $cent = Geld::ausDb($c['wert']);
            $wert += $cent;
            $gewichtet += (int)round($cent * (int)$c['wahrscheinlichkeit'] / 100);
        }
        $pdf->zeile([['text' => $organisation . ' · Stand ' . date('d.m.Y') . ($suche !== '' ? ' · Suche: ' . $suche : ''), 'x' => 50, 'breite' => 700, 'align' => 'left']], 15);
        $pdf->zeile([['text' => count($liste) . (count($liste) === 1 ? ' Verkaufschance' : ' Verkaufschancen') . ' · Wert ' . Geld::format($wert, true)
            . ' · gewichtet ' . Geld::format($gewichtet, true), 'x' => 50, 'breite' => 700, 'align' => 'left']], 22);
        if ($liste === []) {
            $pdf->zeile([['text' => 'Keine Verkaufschancen.', 'x' => 50, 'breite' => 700, 'align' => 'left']]);
            return $pdf->alsString();
        }
        $kopf();
        foreach ($liste as $c) {
            $werte = [(string)$c['titel'], self::kontaktName($c), self::PHASEN[$c['phase']][0] ?? $c['phase'], Geld::format(Geld::ausDb($c['wert']), true),
                self::LOKATIONEN[$c['lokation'] ?? ''] ?? '–', datumDe($c['projektstart_am']) ?: '–', datumDe($c['erwartet_am']) ?: '–', trim(datumDe($c['naechster_schritt_am']) . ' ' . $c['naechster_schritt']), (string)$c['verantwortlich']];
            $zeilen = 1;
            foreach (array_values($spalten) as $i => [$breite]) {
                $zeilen = max($zeilen, count($pdf->umbrechen($werte[$i], $breite - 8, $groesse)));
            }
            // Eine Chance wird nicht über zwei Seiten geteilt; auf der neuen Seite steht der Tabellenkopf wieder.
            if ($pdf->y() - $zeilen * 11 - 8 < 50) {
                $pdf->addPage();
                $kopf();
            }
            $zeile($werte, false);
            $linie();
        }
        for ($i = 0, $n = $pdf->seitenAnzahl(); $i < $n; $i++) {
            $pdf->waehleSeite($i);
            $pdf->textRechts('Seite ' . ($i + 1) . ' von ' . $n, $rechts, 28, 8);
        }
        return $pdf->alsString();
    }

    /** Dateiname der Exporte, durch die Organisations-ID eindeutig: verkaufschancen-KBS-123456-JJJJ-MM-TT.pdf */
    public static function exportName(array $org, string $endung, ?string $datum = null, string $jahr = ''): string
    {
        $auswahl = match ($jahr) { '' => '', 'ohne' => 'ohne-Startdatum-', default => $jahr . '-' };
        return 'verkaufschancen-' . $org['kennung'] . '-' . $auswahl . ($datum ?? date('Y-m-d')) . '.' . $endung;
    }

    // ---------- Historie (frühere Eingaben von „Nächster Schritt“ und „Notiz“) ----------

    private function historieAnlegen(int $chanceId, string $feld, string $text, ?string $faelligAm, ?int $benutzerId): void
    {
        $this->pdo->prepare('INSERT INTO kbs_crm_historie (org_id, chance_id, feld, `text`, faellig_am, benutzer_id, ersetzt_am) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $chanceId, $feld, Tresor::zu($this->orgId, $text), $faelligAm, $benutzerId, date('Y-m-d H:i:s')]);
    }

    /** Bewahrt den bisherigen nächsten Schritt der Chance $alt auf, wenn es einen gab und sich Text oder Datum ändern. */
    private function schrittVermerken(array $alt, string $text, ?string $am, ?int $benutzerId): void
    {
        $altSchritt = trim((string)$alt['naechster_schritt']);
        $altAm = $alt['naechster_schritt_am'] ?: null;
        if (($altSchritt !== '' || $altAm !== null) && ($altSchritt !== $text || $altAm !== $am)) {
            $this->historieAnlegen((int)$alt['id'], 'schritt', $altSchritt, $altAm, $benutzerId);
        }
    }

    /** Frühere Eingaben eines Feldes ('schritt' oder 'notiz'), neueste zuerst, mit Name dessen, der sie ersetzt hat. */
    public function historie(int $chanceId, string $feld): array
    {
        $stmt = $this->pdo->prepare('SELECT h.*, b.name AS benutzer FROM kbs_crm_historie h
            LEFT JOIN kbs_benutzer b ON b.id = h.benutzer_id AND b.org_id = h.org_id
            WHERE h.org_id = ? AND h.chance_id = ? AND h.feld = ? ORDER BY h.ersetzt_am DESC, h.id DESC');
        $stmt->execute([$this->orgId, $chanceId, $feld]);
        return $stmt->fetchAll();
    }

    /**
     * Phase ändern (z. B. per Ziehen im Board); Wahrscheinlichkeit folgt der Vorgabe der Phase.
     * Gibt true zurück, wenn die Chance damit neu gewonnen ist (Auslöser des Workflows „Chance gewonnen“).
     */
    public function setzePhase(int $id, string $phase, ?int $benutzerId = null): bool
    {
        if (!isset(self::PHASEN[$phase])) {
            throw new EingabeFehler('Unbekannte Phase.');
        }
        $alt = $this->nachId($id) ?? throw new EingabeFehler('Verkaufschance nicht gefunden.');
        $this->pdo->prepare('UPDATE kbs_crm_chancen SET phase = ?, wahrscheinlichkeit = ? WHERE id = ? AND org_id = ?')
            ->execute([$phase, self::PHASEN[$phase][1], $id, $this->orgId]);
        if ($alt['phase'] !== $phase) {
            $this->phaseVermerken($id, $alt['phase'], $phase, $benutzerId);
        }
        return $phase === 'gewonnen' && $alt['phase'] !== 'gewonnen';
    }

    /** Hält jeden Phasenwechsel fest (Grundlage für Verweildauer und Verkaufstrichter im Vertriebscontrolling). */
    private function phaseVermerken(int $chanceId, ?string $von, string $nach, ?int $benutzerId): void
    {
        $this->pdo->prepare('INSERT INTO kbs_crm_phasen (org_id, chance_id, von, nach, benutzer_id, zeitpunkt) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $chanceId, $von, $nach, $benutzerId, date('Y-m-d H:i:s')]);
    }

    /** Phasenwechsel einer Chance, älteste zuerst. */
    public function phasenProtokoll(int $chanceId): array
    {
        $stmt = $this->pdo->prepare('SELECT von, nach, benutzer_id, zeitpunkt FROM kbs_crm_phasen WHERE org_id = ? AND chance_id = ? ORDER BY zeitpunkt, id');
        $stmt->execute([$this->orgId, $chanceId]);
        return $stmt->fetchAll();
    }

    public function loeschen(int $id): void
    {
        $this->nachId($id) ?? throw new EingabeFehler('Verkaufschance nicht gefunden.');
        $this->pdo->prepare('DELETE FROM kbs_crm_chancen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    public function setzeRechnung(int $id, int $rechnungId): void
    {
        $this->pdo->prepare('UPDATE kbs_crm_chancen SET rechnung_id = ? WHERE id = ? AND org_id = ?')->execute([$rechnungId, $id, $this->orgId]);
    }

    /** Summe und gewichtete Summe je Phase. */
    public function pipeline(string $jahr = ''): array
    {
        [$imJahr, $jahrWerte] = self::jahrBedingung($jahr, 'projektstart_am');
        $stmt = $this->pdo->prepare('SELECT phase, wert, wahrscheinlichkeit FROM kbs_crm_chancen WHERE org_id = ?' . $imJahr);
        $stmt->execute([$this->orgId, ...$jahrWerte]);
        $p = [];
        foreach (self::PHASEN as $k => [$name]) {
            $p[$k] = ['name' => $name, 'anzahl' => 0, 'summe' => 0, 'gewichtet' => 0];
        }
        // Summen in PHP (die Werte sind verschlüsselt)
        foreach ($stmt->fetchAll() as $z) {
            $cent = Geld::ausDb($z['wert']);
            $p[$z['phase']]['anzahl']++;
            $p[$z['phase']]['summe'] += $cent;
            $p[$z['phase']]['gewichtet'] += (int)round($cent * (int)$z['wahrscheinlichkeit'] / 100);
        }
        return $p;
    }

    /** Offene Chancen mit nächstem Schritt: ausgewählt nach dessen Fälligkeit, angezeigt nach dem Startdatum aufsteigend. */
    public function naechsteSchritte(int $grenze = 6): array
    {
        $stmt = $this->pdo->prepare(self::AUSWAHL . " WHERE c.org_id = ? AND c.phase IN ('neu','qualifiziert','angebot','verhandlung','bestaetigt') AND c.naechster_schritt <> ''
            ORDER BY (c.naechster_schritt_am IS NULL), c.naechster_schritt_am LIMIT " . max(1, $grenze));
        $stmt->execute([$this->orgId]);
        $liste = $stmt->fetchAll();
        usort($liste, fn($a, $b) => [$a['projektstart_am'] === null, (string)$a['projektstart_am']] <=> [$b['projektstart_am'] === null, (string)$b['projektstart_am']]);
        return $liste;
    }

    // ---------- Unterlagen (liegen im Archiv) ----------

    /** Dokumentarten für Unterlagen einer Verkaufschance (Auswahl beim Hochladen). */
    public const UNTERLAGEN_ARTEN = ['geschaeftsbrief', 'vertrag', 'buchungsbeleg', 'sonstiges'];

    /**
     * Lädt eine Unterlage zur Verkaufschance hoch: Sie landet sofort unveränderlich im Archiv (Bezug „chance“,
     * Quelle „crm“) und wird im Verlauf vermerkt. Liegt derselbe Inhalt schon im Archiv, wird er nicht noch einmal
     * abgelegt. Braucht die App „Archiv“. $datei ist ein Eintrag aus $_FILES ($nurHochgeladen = false nur für Tests).
     * Rückgabe: Archiv-Eintrag plus 'neu' (false = lag schon im Archiv).
     */
    public function unterlageHochladen(int $chanceId, ?array $datei, string $dokumentart, int $benutzerId, bool $nurHochgeladen = true): array
    {
        $this->nachId($chanceId) ?? throw new EingabeFehler('Verkaufschance nicht gefunden.');
        if (!in_array($dokumentart, self::UNTERLAGEN_ARTEN, true)) {
            throw new EingabeFehler('Bitte eine Dokumentart wählen.');
        }
        $archiv = Archiv::fuerOrg($this->pdo, $this->orgId, $benutzerId)
            ?? throw new EingabeFehler('Unterlagen werden im Archiv abgelegt – dafür muss die App „Archiv“ freigeschaltet sein.');
        [$inhalt, $name] = Archiv::uploadLesen($datei, $nurHochgeladen);
        try {
            $ergebnis = $archiv->ablegenEinmal($inhalt, $name, 'crm', $dokumentart, 'chance', $chanceId, ['schlagwoerter' => 'Verkaufschance']);
        } catch (EingabeFehler $ex) {
            throw $ex;
        } catch (Throwable $ex) {
            throw new EingabeFehler('Die Datei konnte nicht im Archiv abgelegt werden: ' . $ex->getMessage());
        }
        $eintrag = $archiv->finden($ergebnis['id'], true) + ['neu' => $ergebnis['neu']];
        if ($ergebnis['neu']) {
            $this->aktivitaetAnlegen(['chance_id' => $chanceId, 'art' => 'notiz',
                'text' => 'Unterlage „' . $name . '“ hochgeladen und als ' . $eintrag['archivnummer'] . ' archiviert.'], $benutzerId);
        }
        return $eintrag;
    }

    /**
     * Wandelt $_FILES['datei'] (einzeln oder mehrfach mit name="datei[]") in eine Liste einzelner Dateien um;
     * nicht gewählte Felder fallen weg.
     */
    public static function dateienAusUpload(?array $feld): array
    {
        if ($feld === null || !isset($feld['name'])) {
            return [];
        }
        $liste = [];
        if (is_array($feld['name'])) {
            foreach (array_keys($feld['name']) as $i) {
                $liste[] = ['name' => $feld['name'][$i], 'tmp_name' => $feld['tmp_name'][$i] ?? '', 'error' => $feld['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $feld['size'][$i] ?? 0, 'type' => $feld['type'][$i] ?? ''];
            }
        } else {
            $liste[] = $feld;
        }
        return array_values(array_filter($liste, fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
    }

    /**
     * Speichert die Chance (neu: $id = null) und archiviert dabei die gewählten Unterlagen ($dateien aus
     * dateienAusUpload()). Dateien, Dokumentart und App „Archiv“ werden vorher geprüft – bei einem Fehler wird
     * nichts gespeichert. Rückgabe: ['id' => Chance, 'unterlagen' => Archiv-Einträge samt 'neu'].
     */
    public function speichernMitUnterlagen(?int $id, array $d, array $dateien, string $dokumentart, int $benutzerId, bool $nurHochgeladen = true): array
    {
        if ($dateien !== []) {
            if (!in_array($dokumentart, self::UNTERLAGEN_ARTEN, true)) {
                throw new EingabeFehler('Bitte eine Dokumentart für die Unterlagen wählen.');
            }
            Archiv::fuerOrg($this->pdo, $this->orgId, $benutzerId)
                ?? throw new EingabeFehler('Unterlagen werden im Archiv abgelegt – dafür muss die App „Archiv“ freigeschaltet sein.');
            foreach ($dateien as $datei) {
                Archiv::uploadLesen($datei, $nurHochgeladen);
            }
        }
        $id = $this->speichern($id, $d, $benutzerId);
        $unterlagen = [];
        foreach ($dateien as $datei) {
            $unterlagen[] = $this->unterlageHochladen($id, $datei, $dokumentart, $benutzerId, $nurHochgeladen);
        }
        return ['id' => $id, 'unterlagen' => $unterlagen];
    }

    /** Unterlagen der Verkaufschance aus dem Archiv (neueste zuerst); ohne App „Archiv“ leer. */
    public function unterlagen(int $chanceId): array
    {
        $archiv = Archiv::fuerOrg($this->pdo, $this->orgId);
        return $archiv !== null ? $archiv->zuBezug('chance', $chanceId) : [];
    }

    // ---------- Aktivitäten ----------

    public function aktivitaeten(?int $chanceId = null, ?int $kontaktId = null, int $grenze = 50): array
    {
        $sql = 'SELECT a.*, b.name AS benutzer, c.titel AS chance FROM kbs_crm_aktivitaeten a
                LEFT JOIN kbs_benutzer b ON b.id = a.benutzer_id LEFT JOIN kbs_crm_chancen c ON c.id = a.chance_id WHERE a.org_id = ?';
        $p = [$this->orgId];
        if ($chanceId !== null) {
            $sql .= ' AND a.chance_id = ?';
            $p[] = $chanceId;
        }
        if ($kontaktId !== null) {
            $sql .= ' AND (a.kontakt_id = ? OR c.kontakt_id = ?)';
            array_push($p, $kontaktId, $kontaktId);
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY a.zeitpunkt DESC, a.id DESC LIMIT ' . max(1, $grenze));
        $stmt->execute($p);
        return $stmt->fetchAll();
    }

    public function aktivitaetAnlegen(array $d, int $benutzerId): int
    {
        $text = trim((string)($d['text'] ?? ''));
        if ($text === '' || mb_strlen($text) > 5000) {
            throw new EingabeFehler('Bitte einen Text eingeben (höchstens 5000 Zeichen).');
        }
        $art = (string)($d['art'] ?? 'notiz');
        if (!isset(self::AKTIVITAETEN[$art])) {
            throw new EingabeFehler('Unbekannte Art.');
        }
        $chanceId = !empty($d['chance_id']) ? (int)$d['chance_id'] : null;
        $kontaktId = !empty($d['kontakt_id']) ? (int)$d['kontakt_id'] : null;
        if ($chanceId !== null) {
            $this->nachId($chanceId) ?? throw new EingabeFehler('Verkaufschance nicht gefunden.');
        }
        if ($kontaktId !== null) {
            (new Kontakte($this->pdo, $this->orgId))->nachId($kontaktId) ?? throw new EingabeFehler('Kontakt nicht gefunden.');
        }
        if ($chanceId === null && $kontaktId === null) {
            throw new EingabeFehler('Die Aktivität braucht eine Verkaufschance oder einen Kontakt.');
        }
        $this->pdo->prepare('INSERT INTO kbs_crm_aktivitaeten (org_id, chance_id, kontakt_id, art, `text`, zeitpunkt, benutzer_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $chanceId, $kontaktId, $art, Tresor::zu($this->orgId, $text), date('Y-m-d H:i:s'), $benutzerId]);
        return (int)$this->pdo->lastInsertId();
    }
}
