<?php
declare(strict_types=1);

/**
 * Einkauf, strategisch: Ausschreibung. Anders als die einfache Anfrage mit festen Gewichten: Zuschlagskriterien Preis,
 * Qualität, Lieferung und Nachhaltigkeit werden vorab frei gewichtet (Summe 100), die Unterlagen schreibt die KI
 * (EinkaufAgent::ausschreibungsunterlagen()), die Auswertung ist eine nachvollziehbare Bewertungsmatrix mit Stabilitätsprüfung
 * über andere Gewichtungsprofile, der Zuschlag braucht bei Abweichung von der Rangliste eine Begründung (Vergabevermerk),
 * und aus dem Zuschlag entsteht der Bestellentwurf. Keine Rechtsberatung; gilt nicht für Vergaben nach Vergaberecht.
 *
 * Ablauf: entwurf → veroeffentlicht (Angebote erfassen) → ausgewertet → vergeben; abgebrochen jederzeit davor.
 */
final class Ausschreibungen
{
    public const STATUS = ['entwurf' => 'Entwurf', 'veroeffentlicht' => 'Veröffentlicht', 'ausgewertet' => 'Ausgewertet', 'vergeben' => 'Vergeben', 'abgebrochen' => 'Abgebrochen'];
    public const KRITERIEN = ['preis' => 'Preis', 'qualitaet' => 'Qualität', 'lieferung' => 'Lieferzeit', 'nachhaltigkeit' => 'Nachhaltigkeit'];
    /** Gewichtungsprofile für die Stabilitätsprüfung (Preis, Qualität, Lieferzeit, Nachhaltigkeit in Prozent). */
    public const PROFILE = ['Standard' => [50, 25, 15, 10], 'Preis zuerst' => [70, 15, 10, 5], 'Qualität zuerst' => [30, 45, 15, 10],
        'Schnelle Lieferung' => [35, 20, 40, 5], 'Nachhaltigkeit' => [35, 20, 10, 35]];
    /** Note, wenn weder eine Bewertung noch eine Lieferantennote vorliegt (neutral). */
    public const NEUTRAL = 3.0;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    // ---------- Ausschreibung ----------

    /** Neue Ausschreibung (Entwurf) oder Änderung eines Entwurfs. */
    public function speichern(?int $id, array $d): int
    {
        $titel = trim((string)($d['titel'] ?? ''));
        if ($titel === '' || mb_strlen($titel) > 150) {
            throw new EingabeFehler('Bitte einen Titel angeben (höchstens 150 Zeichen).');
        }
        $frist = trim((string)($d['frist'] ?? ''));
        if ($frist !== '') {
            $dt = DateTime::createFromFormat('Y-m-d', $frist);
            if ($dt === false || $dt->format('Y-m-d') !== $frist) {
                throw new EingabeFehler('Die Angebotsfrist ist kein gültiges Datum.');
            }
        }
        $g = [];
        foreach (array_keys(self::KRITERIEN) as $i => $k) {
            $w = trim((string)($d['gew_' . $k] ?? self::PROFILE['Standard'][$i]));
            if (!ctype_digit($w) || (int)$w > 100) {
                throw new EingabeFehler('Die Gewichte müssen ganze Zahlen von 0 bis 100 sein.');
            }
            $g[$k] = (int)$w;
        }
        if (array_sum($g) !== 100) {
            throw new EingabeFehler('Die Gewichte der Zuschlagskriterien müssen zusammen 100 % ergeben (jetzt ' . array_sum($g) . ' %).');
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_ausschreibungen', ['titel' => $titel, 'beschreibung' => mb_substr(trim((string)($d['beschreibung'] ?? '')), 0, 5000)]);
        $werte = [$w['titel'], $w['beschreibung'], $frist !== '' ? $frist : null, $g['preis'], $g['qualitaet'], $g['lieferung'], $g['nachhaltigkeit']];
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO kbs_einkauf_ausschreibungen (org_id, titel, beschreibung, frist, gew_preis, gew_qualitaet, gew_lieferung, gew_nachhaltigkeit) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, ...$werte]);
            return (int)$this->pdo->lastInsertId();
        }
        $a = $this->nachId($id) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        if ($a['status'] !== 'entwurf') {
            throw new EingabeFehler('Nach der Veröffentlichung lassen sich Gewichte und Beschreibung nicht mehr ändern – das wäre unfair gegenüber den Bietern.');
        }
        $this->pdo->prepare('UPDATE kbs_einkauf_ausschreibungen SET titel = ?, beschreibung = ?, frist = ?, gew_preis = ?, gew_qualitaet = ?, gew_lieferung = ?, gew_nachhaltigkeit = ? WHERE id = ? AND org_id = ?')
            ->execute([...$werte, $id, $this->orgId]);
        return $id;
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_einkauf_ausschreibungen WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Gewichte einer Ausschreibung als Liste [Preis, Qualität, Lieferzeit, Nachhaltigkeit]. */
    public static function gewichte(array $a): array
    {
        return [(int)$a['gew_preis'], (int)$a['gew_qualitaet'], (int)$a['gew_lieferung'], (int)$a['gew_nachhaltigkeit']];
    }

    public function liste(): array
    {
        $stmt = $this->pdo->prepare("SELECT a.*, COUNT(b.id) AS bieter, COALESCE(SUM(b.status = 'angebot'), 0) AS angebote
            FROM kbs_einkauf_ausschreibungen a LEFT JOIN kbs_einkauf_bieter b ON b.ausschreibung_id = a.id WHERE a.org_id = ? GROUP BY a.id ORDER BY a.id DESC");
        $stmt->execute([$this->orgId]);
        return $stmt->fetchAll();
    }

    public function unterlagenSpeichern(int $id, string $text): void
    {
        $a = $this->nachId($id) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        if ($a['status'] !== 'entwurf') {
            throw new EingabeFehler('Nach der Veröffentlichung lassen sich die Unterlagen nicht mehr ändern.');
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_ausschreibungen', ['unterlagen' => mb_substr(trim($text), 0, 20000)]);
        $this->pdo->prepare('UPDATE kbs_einkauf_ausschreibungen SET unterlagen = ? WHERE id = ? AND org_id = ?')->execute([$w['unterlagen'], $id, $this->orgId]);
    }

    /** Unterlagen ohne KI: Gerüst aus Titel, Beschreibung, Frist und Zuschlagskriterien. */
    public static function unterlagenVorlage(array $a): string
    {
        [$p, $q, $l, $n] = self::gewichte($a);
        return "Ausschreibung: {$a['titel']}\n\n1. Gegenstand und Leistungsbeschreibung\n" . (trim((string)$a['beschreibung']) !== '' ? trim((string)$a['beschreibung']) : '(bitte ergänzen)')
            . "\n\n2. Anforderungen an das Angebot\nBitte nennen Sie Gesamtpreis netto, Lieferzeit in Tagen, Zahlungsbedingungen, Gültigkeit des Angebots sowie Nachweise zu Qualität (z. B. Zertifikate, Referenzen) und Nachhaltigkeit.\n\n"
            . "3. Zuschlagskriterien\nPreis {$p} %, Qualität {$q} %, Lieferzeit {$l} %, Nachhaltigkeit {$n} %. Den Zuschlag erhält das Angebot mit der höchsten Gesamtpunktzahl.\n\n4. Ablauf\nAngebotsfrist: "
            . ($a['frist'] ? date('d.m.Y', strtotime((string)$a['frist'])) : '(bitte ergänzen)') . ". Rückfragen bitte schriftlich. Alle Bieter erhalten dieselben Informationen.";
    }

    /** Veröffentlichen: ab jetzt sind Gewichte und Unterlagen fest; mindestens zwei Bieter nötig. */
    public function veroeffentlichen(int $id): void
    {
        $a = $this->nachId($id) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        if ($a['status'] !== 'entwurf') {
            throw new EingabeFehler('Diese Ausschreibung ist schon veröffentlicht.');
        }
        if (count($this->bieter($id)) < 2) {
            throw new EingabeFehler('Bitte mindestens zwei Bieter einladen, sonst gibt es keinen Wettbewerb.');
        }
        $this->setzen($id, 'veroeffentlicht');
    }

    private function setzen(int $id, string $status, array $extra = []): void
    {
        $set = 'status = ?' . implode('', array_map(fn($k) => ", $k = ?", array_keys($extra)));
        $this->pdo->prepare("UPDATE kbs_einkauf_ausschreibungen SET $set WHERE id = ? AND org_id = ?")->execute([$status, ...array_values($extra), $id, $this->orgId]);
    }

    public function loeschen(int $id): void
    {
        $a = $this->nachId($id) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        if (!in_array($a['status'], ['entwurf', 'abgebrochen'], true)) {
            throw new EingabeFehler('Nur Entwürfe und abgebrochene Ausschreibungen lassen sich löschen.');
        }
        (new AusschreibungDateien($this->pdo, $this->orgId))->alleLoeschen($id);
        $this->pdo->prepare('DELETE FROM kbs_einkauf_ausschreibungen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    public function abbrechen(int $id, string $grund): void
    {
        $a = $this->nachId($id) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        if (!in_array($a['status'], ['entwurf', 'veroeffentlicht', 'ausgewertet'], true)) {
            throw new EingabeFehler('Diese Ausschreibung lässt sich nicht mehr abbrechen.');
        }
        if (mb_strlen(trim($grund)) < 10 && $a['status'] !== 'entwurf') {
            throw new EingabeFehler('Bitte den Abbruch kurz begründen (mindestens 10 Zeichen).');
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_ausschreibungen', ['begruendung' => mb_substr(trim($grund), 0, 5000)]);
        $this->setzen($id, 'abgebrochen', ['begruendung' => $w['begruendung']]);
    }

    // ---------- Bieter und Angebote ----------

    public function bieterHinzufuegen(int $id, int $kontaktId): int
    {
        $a = $this->nachId($id) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        if ($a['status'] !== 'entwurf') {
            throw new EingabeFehler('Bieter lassen sich nur im Entwurf einladen.');
        }
        (new Lieferanten($this->pdo, $this->orgId))->lieferant($kontaktId) ?? throw new EingabeFehler('Lieferant nicht gefunden.');
        $da = $this->pdo->prepare('SELECT 1 FROM kbs_einkauf_bieter WHERE ausschreibung_id = ? AND kontakt_id = ? AND org_id = ?');
        $da->execute([$id, $kontaktId, $this->orgId]);
        if ($da->fetchColumn()) {
            throw new EingabeFehler('Dieser Lieferant ist schon eingeladen.');
        }
        $this->pdo->prepare('INSERT INTO kbs_einkauf_bieter (org_id, ausschreibung_id, kontakt_id) VALUES (?, ?, ?)')->execute([$this->orgId, $id, $kontaktId]);
        return (int)$this->pdo->lastInsertId();
    }

    public function bieterEntfernen(int $bieterId): void
    {
        $b = $this->bieterNachId($bieterId) ?? throw new EingabeFehler('Bieter nicht gefunden.');
        if (($this->nachId((int)$b['ausschreibung_id'])['status'] ?? '') !== 'entwurf') {
            throw new EingabeFehler('Nach der Veröffentlichung lassen sich Bieter nicht mehr entfernen.');
        }
        $this->pdo->prepare('DELETE FROM kbs_einkauf_bieter WHERE id = ? AND org_id = ?')->execute([$bieterId, $this->orgId]);
    }

    public function bieterNachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_einkauf_bieter WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Bieter einer Ausschreibung mit Namen und Lieferantennote (aus der App Lieferanten). */
    public function bieter(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT b.*, k.firmenname FROM kbs_einkauf_bieter b JOIN kbs_kontakte k ON k.id = b.kontakt_id AND k.org_id = b.org_id WHERE b.ausschreibung_id = ? AND b.org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $noten = [];
        foreach ((new Lieferanten($this->pdo, $this->orgId))->liste() as $l) {
            $noten[$l['id']] = $l['note'];
        }
        $liste = array_map(fn($b) => $b + ['lieferantennote' => $noten[(int)$b['kontakt_id']] ?? null], $stmt->fetchAll());
        return Tresor::sortieren($liste, fn($b) => (string)$b['firmenname']);
    }

    /**
     * Angebot eines Bieters erfassen (nur in der veröffentlichten Ausschreibung): Preis, Lieferzeit in Tagen sowie die
     * Noten 1 bis 5 für Qualität und Nachhaltigkeit nach Muster, Zertifikaten und Referenzen (leer = Lieferantenbewertung bzw. neutral).
     */
    public function angebotErfassen(int $bieterId, array $d): void
    {
        $b = $this->bieterNachId($bieterId) ?? throw new EingabeFehler('Bieter nicht gefunden.');
        if (($this->nachId((int)$b['ausschreibung_id'])['status'] ?? '') !== 'veroeffentlicht') {
            throw new EingabeFehler('Angebote lassen sich nur in einer veröffentlichten Ausschreibung erfassen.');
        }
        $preis = Geld::parse((string)($d['preis'] ?? ''));
        if ($preis <= 0) {
            throw new EingabeFehler('Bitte einen Preis über 0 € angeben.');
        }
        $tage = trim((string)($d['lieferzeit'] ?? ''));
        if ($tage === '' || !ctype_digit($tage) || (int)$tage > 999) {
            throw new EingabeFehler('Bitte die Lieferzeit in Tagen angeben (0 bis 999).');
        }
        $note = function (string $feld, string $name) use ($d): ?int {
            $w = trim((string)($d[$feld] ?? ''));
            if ($w === '') {
                return null;
            }
            return ctype_digit($w) && (int)$w >= 1 && (int)$w <= 5 ? (int)$w : throw new EingabeFehler("Die Note für {$name} muss von 1 bis 5 sein.");
        };
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_bieter', ['notiz' => mb_substr(trim((string)($d['notiz'] ?? '')), 0, 2000)]);
        $this->pdo->prepare("UPDATE kbs_einkauf_bieter SET status = 'angebot', preis_cent = ?, lieferzeit_tage = ?, note_qualitaet = ?, note_nachhaltigkeit = ?, notiz = ? WHERE id = ? AND org_id = ?")
            ->execute([$preis, (int)$tage, $note('qualitaet', 'Qualität'), $note('nachhaltigkeit', 'Nachhaltigkeit'), $w['notiz'], $bieterId, $this->orgId]);
    }

    public function absagen(int $bieterId): void
    {
        $b = $this->bieterNachId($bieterId) ?? throw new EingabeFehler('Bieter nicht gefunden.');
        if (($this->nachId((int)$b['ausschreibung_id'])['status'] ?? '') !== 'veroeffentlicht') {
            throw new EingabeFehler('Nur in einer veröffentlichten Ausschreibung möglich.');
        }
        $this->pdo->prepare("UPDATE kbs_einkauf_bieter SET status = 'abgesagt', preis_cent = NULL, lieferzeit_tage = NULL WHERE id = ? AND org_id = ?")->execute([$bieterId, $this->orgId]);
    }

    // ---------- Auswertung ----------

    /**
     * Bewertungsmatrix: Punkte 0 bis 100 je Kriterium (Preis: niedrigster Preis geteilt durch Preis; Lieferzeit ebenso; Qualität und
     * Nachhaltigkeit: Note 1 bis 5 linear auf 0 bis 100), gewichtete Gesamtpunkte, Rang, Stabilität über die Profile und Empfehlung.
     * Qualität ohne Note des Einkäufers kommt aus der Lieferantenbewertung, sonst neutral (3,0); Nachhaltigkeit ohne Note neutral.
     * @return array{rangliste: list<array>, empfehlung: string, stabil: int, profile: int, ohne_angebot: list<string>}
     */
    public function auswertung(int $id, ?array $gewichte = null): array
    {
        $a = $this->nachId($id) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        $gewichte ??= self::gewichte($a);
        $alle = $this->bieter($id);
        $gueltig = array_values(array_filter($alle, fn($b) => $b['status'] === 'angebot' && $b['preis_cent'] !== null));
        $ohne = array_values(array_map(fn($b) => (string)$b['firmenname'], array_filter($alle, fn($b) => $b['status'] !== 'angebot')));
        if ($gueltig === []) {
            return ['rangliste' => [], 'empfehlung' => 'Noch kein Angebot erfasst.', 'stabil' => 0, 'profile' => 0, 'ohne_angebot' => $ohne];
        }
        $minPreis = min(array_map(fn($b) => (int)$b['preis_cent'], $gueltig));
        $minZeit = max(1, min(array_map(fn($b) => (int)$b['lieferzeit_tage'], $gueltig)));
        $zeilen = [];
        foreach ($gueltig as $b) {
            $q = $b['note_qualitaet'] !== null ? (float)$b['note_qualitaet'] : ($b['lieferantennote'] ?? self::NEUTRAL);
            $n = $b['note_nachhaltigkeit'] !== null ? (float)$b['note_nachhaltigkeit'] : self::NEUTRAL;
            $teile = ['preis' => $minPreis / (int)$b['preis_cent'] * 100, 'qualitaet' => ($q - 1) / 4 * 100,
                'lieferung' => $minZeit / max(1, (int)$b['lieferzeit_tage']) * 100, 'nachhaltigkeit' => ($n - 1) / 4 * 100];
            $zeilen[] = $b + ['teile' => $teile, 'q_quelle' => $b['note_qualitaet'] !== null ? 'Einkäufer' : ($b['lieferantennote'] !== null ? 'Lieferantenbewertung' : 'neutral'),
                'n_quelle' => $b['note_nachhaltigkeit'] !== null ? 'Einkäufer' : 'neutral', 'q_note' => $q, 'n_note' => $n];
        }
        $punkte = fn(array $z, array $g) => $z['teile']['preis'] * $g[0] / 100 + $z['teile']['qualitaet'] * $g[1] / 100 + $z['teile']['lieferung'] * $g[2] / 100 + $z['teile']['nachhaltigkeit'] * $g[3] / 100;
        foreach ($zeilen as &$z) {
            $z['punkte'] = round($punkte($z, $gewichte), 1);
        }
        unset($z);
        usort($zeilen, fn($x, $y) => $y['punkte'] <=> $x['punkte'] ?: (int)$x['preis_cent'] <=> (int)$y['preis_cent']);
        foreach ($zeilen as $i => &$z) {
            $z['rang'] = $i + 1;
        }
        unset($z);
        // Stabilität: Wie oft liegt der Erste auch unter den anderen Gewichtungsprofilen vorn?
        $stabil = 0;
        foreach (self::PROFILE as $p) {
            $beste = $zeilen;
            usort($beste, fn($x, $y) => $punkte($y, $p) <=> $punkte($x, $p) ?: (int)$x['preis_cent'] <=> (int)$y['preis_cent']);
            $stabil += (int)$beste[0]['id'] === (int)$zeilen[0]['id'] ? 1 : 0;
        }
        $e = $zeilen[0];
        $text = 'Empfehlung: ' . $e['firmenname'] . ' mit ' . number_format($e['punkte'], 1, ',', '') . ' von 100 Punkten (' . Geld::format((int)$e['preis_cent']) . ' €, ' . (int)$e['lieferzeit_tage'] . ' Tage).';
        if (isset($zeilen[1])) {
            $z2 = $zeilen[1];
            $abstand = $e['punkte'] - $z2['punkte'];
            $text .= ' Vorsprung vor ' . $z2['firmenname'] . ': ' . number_format($abstand, 1, ',', '') . ' Punkte' . ($abstand < 3 ? ' – knapp, die Entscheidung hängt von der Gewichtung ab.' : '.');
            if ((int)$z2['preis_cent'] < (int)$e['preis_cent']) {
                $text .= ' ' . $z2['firmenname'] . ' ist günstiger; ein Preisgespräch mit ' . $e['firmenname'] . ' (Ziel: ' . Geld::format((int)$z2['preis_cent']) . ' €) lohnt sich.';
            }
        } else {
            $text .= ' Nur ein Angebot – ein Zuschlag ohne Wettbewerb sollte begründet werden.';
        }
        $text .= ' Stabilität: Platz 1 in ' . $stabil . ' von ' . count(self::PROFILE) . ' Gewichtungsprofilen.';
        return ['rangliste' => $zeilen, 'empfehlung' => $text, 'stabil' => $stabil, 'profile' => count(self::PROFILE), 'ohne_angebot' => $ohne];
    }

    /** Auswertung festhalten: ab jetzt sind keine Angebote mehr änderbar; mindestens zwei Angebote nötig. */
    public function auswerten(int $id): void
    {
        $a = $this->nachId($id) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        if ($a['status'] !== 'veroeffentlicht') {
            throw new EingabeFehler('Ausgewertet wird eine veröffentlichte Ausschreibung.');
        }
        if (count($this->auswertung($id)['rangliste']) < 2) {
            throw new EingabeFehler('Für die Auswertung braucht es mindestens zwei Angebote. Sonst die Ausschreibung abbrechen oder weitere Angebote einholen.');
        }
        $this->setzen($id, 'ausgewertet');
    }

    // ---------- Zuschlag ----------

    /**
     * Zuschlag an einen Bieter mit Angebot. Weicht er vom Ersten der Rangliste ab oder gibt es nur ein Angebot, ist eine
     * Begründung (Vergabevermerk, mindestens 20 Zeichen) Pflicht.
     */
    public function vergeben(int $id, int $bieterId, string $begruendung = ''): void
    {
        $a = $this->nachId($id) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        if ($a['status'] !== 'ausgewertet') {
            throw new EingabeFehler('Der Zuschlag folgt nach der Auswertung.');
        }
        $b = $this->bieterNachId($bieterId);
        if ($b === null || (int)$b['ausschreibung_id'] !== $id || $b['status'] !== 'angebot') {
            throw new EingabeFehler('Der Zuschlag geht nur an einen Bieter mit Angebot.');
        }
        $erster = $this->auswertung($id)['rangliste'][0] ?? null;
        $abweichung = $erster !== null && (int)$erster['id'] !== $bieterId;
        if ($abweichung && mb_strlen(trim($begruendung)) < 20) {
            throw new EingabeFehler('Der Zuschlag weicht von der Rangliste ab – bitte im Vergabevermerk begründen (mindestens 20 Zeichen).');
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_ausschreibungen', ['begruendung' => mb_substr(trim($begruendung), 0, 5000)]);
        $this->setzen($id, 'vergeben', ['zuschlag_bieter_id' => $bieterId, 'begruendung' => $w['begruendung']]);
    }

    /** Vergabevermerk ohne KI aus Ergebnis der Auswertung. */
    public function vermerkVorlage(int $id): string
    {
        $a = $this->nachId($id) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        $ausw = $this->auswertung($id);
        $z = ['Vergabevermerk zur Ausschreibung „' . $a['titel'] . '“ vom ' . date('d.m.Y') . '.', '', 'Zuschlagskriterien: Preis ' . $a['gew_preis'] . ' %, Qualität ' . $a['gew_qualitaet'] . ' %, Lieferzeit ' . $a['gew_lieferung'] . ' %, Nachhaltigkeit ' . $a['gew_nachhaltigkeit'] . ' %.', ''];
        foreach ($ausw['rangliste'] as $r) {
            $z[] = $r['rang'] . '. ' . $r['firmenname'] . ': ' . number_format($r['punkte'], 1, ',', '') . ' Punkte, ' . Geld::format((int)$r['preis_cent']) . ' €, ' . (int)$r['lieferzeit_tage'] . ' Tage';
        }
        $z[] = '';
        $z[] = $ausw['empfehlung'];
        return implode("\n", $z);
    }

    /** Bestellentwurf aus dem Zuschlag (eine Position mit dem Angebotspreis). Gibt die Bestell-ID zurück. */
    public function bestellungAnlegen(int $id, ?int $benutzerId = null): int
    {
        $a = $this->nachId($id) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        if ($a['status'] !== 'vergeben' || $a['zuschlag_bieter_id'] === null) {
            throw new EingabeFehler('Eine Bestellung gibt es erst nach dem Zuschlag.');
        }
        $b = $this->bieterNachId((int)$a['zuschlag_bieter_id']) ?? throw new EingabeFehler('Bieter nicht gefunden.');
        return (new Bestellungen($this->pdo, $this->orgId))->speichern(null, ['kontakt_id' => $b['kontakt_id'],
            'positionen' => [['bezeichnung' => (string)$a['titel'], 'menge' => '1', 'einheit' => 'Pos.', 'preis' => Geld::format((int)$b['preis_cent'])]],
            'liefertermin' => date('Y-m-d', strtotime('+' . (int)$b['lieferzeit_tage'] . ' days')), 'bemerkung' => 'Zuschlag der Ausschreibung „' . $a['titel'] . '“'], $benutzerId);
    }
}
