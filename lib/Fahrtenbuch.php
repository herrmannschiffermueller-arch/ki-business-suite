<?php
declare(strict_types=1);

/**
 * App „Fahrtenbuch“: Fahrzeuge, Fahrer und Fahrten einer Organisation.
 *
 * - Privatfahrten werden nur protokolliert (keine Kosten, keine Buchung).
 * - Dienstfahrten mit einem Fahrzeug in Privatbesitz kosten gefahrene km × Kilometersatz (Standard 0,38 €/km, änderbar;
 *   jede Fahrt merkt sich den Satz, der beim Erfassen galt). Firmenwagen: keine Kilometerpauschale, Kosten über Belege.
 * - Reisekosten (Verpflegungsmehraufwand) je Dienstfahrt nach Wahl:
 *   „pauschal“ – nach Abwesenheit mit den Inlandspauschalen (mehr als 8 Stunden bzw. An- und Abreisetag 14 €, volle Tage 28 €,
 *   Sätze änderbar), gekürzt um gestellte Mahlzeiten (Frühstück 20 %, Mittag- und Abendessen je 40 % der Tagespauschale);
 *   „einzeln“ – Einzelnachweis, die Belege werden separat in der FIBU gebucht; „keine“.
 * - Ist die FIBU freigeschaltet, werden Kilometergeld und Pauschale automatisch gebucht: doppelte Buchführung
 *   Reisekosten Unternehmer bzw. Arbeitnehmer an Privateinlage bzw. Verbindlichkeiten aus Lohn und Gehalt,
 *   EÜR als Ausgabe „Reisekosten“ (ohne Umsatzsteuer). Beim Ändern oder Löschen werden die Buchungen storniert und neu gebucht.
 * Texte (Kennzeichen, Ziel, Zweck, Geschäftspartner, Fahrername) sind verschlüsselt (Tresor).
 */
final class Fahrtenbuch
{
    public const ARTEN = ['dienst' => 'Dienstfahrt', 'privat' => 'Privatfahrt'];
    public const HALTER = ['privat' => 'Privatfahrzeug (Kilometergeld)', 'betrieb' => 'Firmenwagen (Kosten über Belege)'];
    public const FAHRER_ARTEN = ['unternehmer' => 'Unternehmer/Inhaber', 'arbeitnehmer' => 'Arbeitnehmer'];
    public const REISEKOSTEN = ['pauschal' => 'Pauschalen nach Abwesenheit (Finanzamt)', 'einzeln' => 'Einzelnachweis (Belege separat buchen)', 'keine' => 'Keine Reisekosten'];
    public const STANDARD = ['km_satz' => 38, 'vma_8h' => 1400, 'vma_24h' => 2800, 'reisekosten' => 'pauschal', 'euer_konto_id' => null];
    /** Kürzung der Verpflegungspauschale für gestellte Mahlzeiten in Prozent der Pauschale für 24 Stunden. */
    public const KUERZUNG = ['fruehstueck' => 20, 'mittag' => 40, 'abend' => 40];
    public const MAX_KM_JE_FAHRT = 5000;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    // ---------- Einstellungen ----------

    public function fahrzeuge(bool $nurAktive = false): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_fahrzeuge WHERE org_id = ?' . ($nurAktive ? ' AND aktiv = 1' : ''));
        $stmt->execute([$this->orgId]);
        return Tresor::sortieren($stmt->fetchAll(), fn($f) => (1 - (int)$f['aktiv']) . ' ' . $f['kennzeichen']);
    }

    public function fahrzeug(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_fahrzeuge WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function fahrzeugSpeichern(?int $id, array $d): int
    {
        $alt = $id !== null ? ($this->fahrzeug($id) ?? throw new EingabeFehler('Fahrzeug nicht gefunden.')) : null;
        $kennzeichen = mb_strtoupper(trim((string)($d['kennzeichen'] ?? '')));
        if ($kennzeichen === '' || mb_strlen($kennzeichen) > 20) {
            throw new EingabeFehler('Bitte das Kennzeichen angeben (höchstens 20 Zeichen).');
        }
        $bezeichnung = trim((string)($d['bezeichnung'] ?? ''));
        if (mb_strlen($bezeichnung) > 100) {
            throw new EingabeFehler('Die Bezeichnung ist zu lang (höchstens 100 Zeichen).');
        }
        $halter = (string)($d['halter'] ?? 'privat');
        if (!isset(self::HALTER[$halter])) {
            throw new EingabeFehler('Bitte wählen, ob es ein Privatfahrzeug oder ein Firmenwagen ist.');
        }
        $kmText = trim((string)($d['km_anfang'] ?? '0'));
        if (!preg_match('/^\d{1,7}$/', str_replace('.', '', $kmText === '' ? '0' : $kmText))) {
            throw new EingabeFehler('Bitte den Kilometerstand als ganze Zahl angeben.');
        }
        $km = (int)str_replace('.', '', $kmText === '' ? '0' : $kmText);
        $w = Tresor::werteZu($this->orgId, 'kbs_fahrzeuge', ['kennzeichen' => $kennzeichen, 'bezeichnung' => $bezeichnung]);
        $aktiv = $alt === null ? 1 : (!empty($d['aktiv']) ? 1 : 0);
        if ($alt === null) {
            $this->pdo->prepare('INSERT INTO kbs_fahrzeuge (org_id, kennzeichen, bezeichnung, halter, km_anfang, aktiv) VALUES (?, ?, ?, ?, ?, 1)')
                ->execute([$this->orgId, $w['kennzeichen'], $w['bezeichnung'], $halter, $km]);
            return (int)$this->pdo->lastInsertId();
        }
        $this->pdo->prepare('UPDATE kbs_fahrzeuge SET kennzeichen = ?, bezeichnung = ?, halter = ?, km_anfang = ?, aktiv = ? WHERE id = ? AND org_id = ?')
            ->execute([$w['kennzeichen'], $w['bezeichnung'], $halter, $km, $aktiv, $id, $this->orgId]);
        return (int)$id;
    }

    public static function fahrzeugName(array $f): string
    {
        return trim($f['kennzeichen'] . ($f['bezeichnung'] !== '' ? ' · ' . $f['bezeichnung'] : ''));
    }

    public function fahrerListe(bool $nurAktive = false): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_fahrer WHERE org_id = ?' . ($nurAktive ? ' AND aktiv = 1' : ''));
        $stmt->execute([$this->orgId]);
        return Tresor::sortieren($stmt->fetchAll(), fn($f) => (1 - (int)$f['aktiv']) . ' ' . $f['name']);
    }

    public function fahrer(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_fahrer WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function fahrerSpeichern(?int $id, array $d): int
    {
        $alt = $id !== null ? ($this->fahrer($id) ?? throw new EingabeFehler('Fahrer nicht gefunden.')) : null;
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new EingabeFehler('Bitte den Namen des Fahrers angeben (höchstens 120 Zeichen).');
        }
        $art = (string)($d['art'] ?? 'arbeitnehmer');
        if (!isset(self::FAHRER_ARTEN[$art])) {
            throw new EingabeFehler('Bitte wählen, ob der Fahrer Unternehmer oder Arbeitnehmer ist.');
        }
        $benutzerId = (int)($d['benutzer_id'] ?? 0);
        if ($benutzerId > 0 && (new Benutzer($this->pdo, $this->orgId))->nachId($benutzerId) === null) {
            throw new EingabeFehler('Den gewählten Benutzer gibt es nicht.');
        }
        $aktiv = $alt === null ? 1 : (!empty($d['aktiv']) ? 1 : 0);
        if ($alt === null) {
            $this->pdo->prepare('INSERT INTO kbs_fahrer (org_id, name, art, benutzer_id, aktiv) VALUES (?, ?, ?, ?, 1)')
                ->execute([$this->orgId, Tresor::zu($this->orgId, $name), $art, $benutzerId > 0 ? $benutzerId : null]);
            return (int)$this->pdo->lastInsertId();
        }
        $this->pdo->prepare('UPDATE kbs_fahrer SET name = ?, art = ?, benutzer_id = ?, aktiv = ? WHERE id = ? AND org_id = ?')
            ->execute([Tresor::zu($this->orgId, $name), $art, $benutzerId > 0 ? $benutzerId : null, $aktiv, $id, $this->orgId]);
        return (int)$id;
    }

    /** Fahrer, der zum Benutzer gehört (für die Vorbelegung neuer Fahrten). */
    public function fahrerVonBenutzer(int $benutzerId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_fahrer WHERE org_id = ? AND benutzer_id = ? AND aktiv = 1 LIMIT 1');
        $stmt->execute([$this->orgId, $benutzerId]);
        return $stmt->fetch() ?: null;
    }

    /** Letzter erfasster Kilometerstand des Fahrzeugs (sonst der Anfangsstand) – Vorschlag für „km Beginn“. */
    public function letzterKmStand(int $fahrzeugId, int $ohneFahrtId = 0): int
    {
        $stmt = $this->pdo->prepare('SELECT MAX(km_ende) FROM kbs_fahrten WHERE org_id = ? AND fahrzeug_id = ? AND id <> ?');
        $stmt->execute([$this->orgId, $fahrzeugId, $ohneFahrtId]);
        $max = $stmt->fetchColumn();
        $f = $this->fahrzeug($fahrzeugId);
        return max((int)($f['km_anfang'] ?? 0), $max !== null && $max !== false ? (int)$max : 0);
    }

    // ---------- Auswertungen für Workflows ----------

    /** Datum der letzten Fahrt eines Fahrzeugs (JJJJ-MM-TT) oder null. */
    public function letzteFahrtDatum(int $fahrzeugId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT MAX(datum) FROM kbs_fahrten WHERE org_id = ? AND fahrzeug_id = ?');
        $stmt->execute([$this->orgId, $fahrzeugId]);
        $d = $stmt->fetchColumn();
        return $d === false || $d === null ? null : (string)$d;
    }

    /** Fahrten, Kilometer und Privatkilometer eines Fahrzeugs im Monat ($monat = JJJJ-MM). */
    public function monatsSumme(int $fahrzeugId, string $monat): array
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*), COALESCE(SUM(km_ende - km_start), 0), COALESCE(SUM(CASE WHEN art = 'privat' THEN km_ende - km_start ELSE 0 END), 0)
            FROM kbs_fahrten WHERE org_id = ? AND fahrzeug_id = ? AND datum BETWEEN ? AND ?");
        $stmt->execute([$this->orgId, $fahrzeugId, $monat . '-01', date('Y-m-t', strtotime($monat . '-01'))]);
        [$n, $km, $privat] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
        return ['fahrten' => $n, 'km' => $km, 'privat_km' => $privat];
    }

    /**
     * Lücke im Kilometerstand vor einer Fahrt: Start der Fahrt minus der höchste Endstand der Fahrten des Fahrzeugs, die bei oder vor diesem Start enden
     * (mindestens der Anfangsstand des Fahrzeugs). Liefert [Stand davor, Lücke in Kilometern] oder null.
     * @return array{0:int,1:int}|null
     */
    public function kmLuecke(array $fahrt): ?array
    {
        $stmt = $this->pdo->prepare('SELECT MAX(km_ende) FROM kbs_fahrten WHERE org_id = ? AND fahrzeug_id = ? AND id <> ? AND km_ende <= ?');
        $stmt->execute([$this->orgId, (int)$fahrt['fahrzeug_id'], (int)$fahrt['id'], (int)$fahrt['km_start']]);
        $max = $stmt->fetchColumn();
        $f = $this->fahrzeug((int)$fahrt['fahrzeug_id']);
        if ($f === null) {
            return null;
        }
        $davor = max((int)$f['km_anfang'], $max !== null && $max !== false ? (int)$max : 0);
        return [$davor, (int)$fahrt['km_start'] - $davor];
    }

    // ---------- Berechnung ----------

    /**
     * Verpflegungsmehraufwand in Cent nach Abwesenheit (Inland):
     * am selben Tag (oder über Mitternacht ohne Übernachtung, höchstens 24 Stunden) mehr als 8 Stunden = $vma8;
     * mehrtägig An- und Abreisetag je $vma8, jeder volle Zwischentag $vma24. Gestellte Mahlzeiten kürzen um
     * 20 % (Frühstück) bzw. 40 % (Mittag-, Abendessen) von $vma24; nie unter 0.
     */
    public static function verpflegung(string $abfahrt, string $rueckkehr, bool $ohneUebernachtung, int $fruehstueck, int $mittag, int $abend, int $vma8, int $vma24): int
    {
        $a = new DateTimeImmutable($abfahrt);
        $r = new DateTimeImmutable($rueckkehr);
        $sekunden = $r->getTimestamp() - $a->getTimestamp();
        if ($sekunden <= 0) {
            return 0;
        }
        $tage = (int)(new DateTimeImmutable($a->format('Y-m-d')))->diff(new DateTimeImmutable($r->format('Y-m-d')))->days;
        if ($tage === 0 || ($ohneUebernachtung && $sekunden <= 86400)) {
            $betrag = $sekunden > 8 * 3600 ? $vma8 : 0;
        } else {
            $betrag = 2 * $vma8 + max(0, $tage - 1) * $vma24;
        }
        $kuerzung = $fruehstueck * intdiv($vma24 * self::KUERZUNG['fruehstueck'], 100)
            + ($mittag * intdiv($vma24 * self::KUERZUNG['mittag'], 100)) + ($abend * intdiv($vma24 * self::KUERZUNG['abend'], 100));
        return max(0, $betrag - $kuerzung);
    }

    /** Abwesenheit als Text, z. B. „9 Std. 30 Min.“ oder „3 Tage (2 Übernachtungen)“. */
    public static function abwesenheitText(?string $abfahrt, ?string $rueckkehr): string
    {
        if ($abfahrt === null || $rueckkehr === null || $abfahrt === '' || $rueckkehr === '') {
            return '';
        }
        $a = new DateTimeImmutable($abfahrt);
        $r = new DateTimeImmutable($rueckkehr);
        $min = intdiv(max(0, $r->getTimestamp() - $a->getTimestamp()), 60);
        $tage = (int)(new DateTimeImmutable($a->format('Y-m-d')))->diff(new DateTimeImmutable($r->format('Y-m-d')))->days;
        $dauer = intdiv($min, 60) . ' Std.' . ($min % 60 > 0 ? ' ' . ($min % 60) . ' Min.' : '');
        return $tage > 0 ? ($tage + 1) . ' Tage, ' . $dauer : $dauer;
    }

    // ---------- Fahrten ----------

    /** Fahrten eines Jahres (optional Monat, Fahrzeug, Fahrer, Art), neueste zuerst, mit Kennzeichen und Fahrername. */
    public function liste(int $jahr, int $monat = 0, int $fahrzeugId = 0, int $fahrerId = 0, string $art = ''): array
    {
        $sql = 'SELECT t.*, z.kennzeichen, z.bezeichnung AS fahrzeug_bezeichnung, z.halter, f.name AS fahrer_name, f.art AS fahrer_art
            FROM kbs_fahrten t JOIN kbs_fahrzeuge z ON z.id = t.fahrzeug_id JOIN kbs_fahrer f ON f.id = t.fahrer_id
            WHERE t.org_id = ? AND YEAR(t.datum) = ?';
        $p = [$this->orgId, $jahr];
        if ($monat >= 1 && $monat <= 12) {
            $sql .= ' AND MONTH(t.datum) = ?';
            $p[] = $monat;
        }
        if ($fahrzeugId > 0) {
            $sql .= ' AND t.fahrzeug_id = ?';
            $p[] = $fahrzeugId;
        }
        if ($fahrerId > 0) {
            $sql .= ' AND t.fahrer_id = ?';
            $p[] = $fahrerId;
        }
        if (isset(self::ARTEN[$art])) {
            $sql .= ' AND t.art = ?';
            $p[] = $art;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY t.datum DESC, t.km_start DESC, t.id DESC');
        $stmt->execute($p);
        return $stmt->fetchAll();
    }

    public function fahrt(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_fahrten WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Summen einer Liste: km dienstlich/privat, Kilometergeld, Verpflegung (nur pauschal), Anzahl. */
    public static function summen(array $fahrten): array
    {
        $s = ['anzahl' => count($fahrten), 'km_dienst' => 0, 'km_privat' => 0, 'fahrtkosten' => 0, 'verpflegung' => 0];
        foreach ($fahrten as $t) {
            $km = (int)$t['km_ende'] - (int)$t['km_start'];
            $s[$t['art'] === 'dienst' ? 'km_dienst' : 'km_privat'] += $km;
            $s['fahrtkosten'] += (int)$t['fahrtkosten'];
            $s['verpflegung'] += $t['reisekosten'] === 'pauschal' ? (int)$t['verpflegung'] : 0;
        }
        return $s;
    }

    /** Datum/Uhrzeit aus „2026-11-27T08:30“, „2026-11-27 08:30“ oder „27.11.2026 08:30“; leer = null. */
    private static function zeitpunkt(string $wert, string $name): ?string
    {
        $wert = trim(str_replace('T', ' ', $wert));
        if ($wert === '') {
            return null;
        }
        foreach (['Y-m-d H:i', 'Y-m-d H:i:s', 'd.m.Y H:i'] as $format) {
            $d = DateTimeImmutable::createFromFormat('!' . $format, $wert);
            if ($d !== false && $d->format($format) === $wert) {
                return $d->format('Y-m-d H:i:s');
            }
        }
        throw new EingabeFehler("Bitte {$name} mit Datum und Uhrzeit angeben.");
    }

    /**
     * Prüft und berechnet eine Fahrt (ohne Datenbank-Schreiben). $d: datum, fahrzeug_id, fahrer_id, art, km_start, km_ende,
     * start_ort, ziel, zweck, partner.
     */
    public function pruefen(array $d, ?array $alt = null): array
    {
        $datum = datumEingabe((string)($d['datum'] ?? ''), 'Datum', true);
        $fz = $this->fahrzeug((int)($d['fahrzeug_id'] ?? 0)) ?? throw new EingabeFehler('Bitte ein Fahrzeug wählen.');
        $fa = $this->fahrer((int)($d['fahrer_id'] ?? 0)) ?? throw new EingabeFehler('Bitte einen Fahrer wählen.');
        if ($alt === null && ((int)$fz['aktiv'] !== 1 || (int)$fa['aktiv'] !== 1)) {
            throw new EingabeFehler('Fahrzeug und Fahrer müssen aktiv sein.');
        }
        $art = (string)($d['art'] ?? 'dienst');
        if (!isset(self::ARTEN[$art])) {
            throw new EingabeFehler('Bitte Dienst- oder Privatfahrt wählen.');
        }
        $kmZahl = function (string $feld, string $name) use ($d): int {
            $t = str_replace(['.', ' '], '', trim((string)($d[$feld] ?? '')));
            if (!preg_match('/^\d{1,7}$/', $t)) {
                throw new EingabeFehler("Bitte den Kilometerstand „{$name}“ als ganze Zahl angeben.");
            }
            return (int)$t;
        };
        $kmStart = $kmZahl('km_start', 'Beginn');
        $kmEnde = $kmZahl('km_ende', 'Ende');
        if ($kmEnde <= $kmStart) {
            throw new EingabeFehler('Der Kilometerstand am Ende muss größer sein als am Beginn.');
        }
        if ($kmEnde - $kmStart > self::MAX_KM_JE_FAHRT) {
            throw new EingabeFehler('Mehr als ' . number_format(self::MAX_KM_JE_FAHRT, 0, ',', '.') . ' km für eine Fahrt? Bitte die Kilometerstände prüfen.');
        }
        $texte = [];
        foreach (['start_ort' => ['Start', 150], 'ziel' => ['Ziel', 150], 'zweck' => ['Zweck', 255], 'partner' => ['Geschäftspartner', 150]] as $feld => [$name, $max]) {
            $texte[$feld] = trim((string)($d[$feld] ?? ''));
            if (mb_strlen($texte[$feld]) > $max) {
                throw new EingabeFehler("„{$name}“ ist zu lang (höchstens {$max} Zeichen).");
            }
        }
        $w = ['datum' => $datum, 'fahrzeug_id' => (int)$fz['id'], 'fahrer_id' => (int)$fa['id'], 'art' => $art, 'km_start' => $kmStart, 'km_ende' => $kmEnde]
            + $texte + ['abfahrt' => null, 'rueckkehr' => null, 'ohne_uebernachtung' => 0, 'fruehstueck' => 0, 'mittag' => 0, 'abend' => 0,
                'reisekosten' => 'keine', 'fahrtkosten' => 0, 'verpflegung' => 0, 'km_satz' => 0];
        if ($art === 'dienst' && ($texte['ziel'] === '' || $texte['zweck'] === '')) {
            throw new EingabeFehler('Für eine Dienstfahrt bitte Ziel und Zweck angeben (Pflicht für das Finanzamt).');
        }
        // Altbestand: Beträge früherer Fahrten bleiben stehen, neue Fahrten haben keine (Abrechnung in „Reisekosten“)
        if ($alt !== null && $art === 'dienst' && $alt['art'] === 'dienst') {
            foreach (['abfahrt', 'rueckkehr', 'ohne_uebernachtung', 'fruehstueck', 'mittag', 'abend', 'reisekosten', 'fahrtkosten', 'verpflegung', 'km_satz'] as $feld) {
                $w[$feld] = $alt[$feld];
            }
        }
        return $w + ['fahrer_art' => $fa['art']];
    }

    /** Warum die Fahrt nicht mehr geändert oder gelöscht werden darf, sonst null. */
    public function gesperrt(array $fahrt): ?string
    {
        if ((string)$fahrt['buchungen'] !== '') {
            return 'Diese Fahrt ist bereits abgerechnet (in der FIBU gebucht) und lässt sich nicht mehr ändern oder löschen.';
        }
        $stmt = $this->pdo->prepare("SELECT r.nummer FROM kbs_reise_posten p JOIN kbs_reisen r ON r.id = p.reise_id
            WHERE p.org_id = ? AND p.fahrt_id = ? AND r.status IN ('eingereicht', 'freigegeben', 'erledigt')");
        $stmt->execute([$this->orgId, $fahrt['id']]);
        $nummer = $stmt->fetchColumn();
        return $nummer === false ? null : 'Diese Fahrt ist bereits abgerechnet: Sie gehört zur Reisekostenabrechnung ' . $nummer . '.';
    }

    /** Legt eine Fahrt an oder ändert sie. Die Kosten rechnet und bucht die App „Reisekosten“. */
    public function speichern(?int $id, array $d, ?int $benutzerId = null): int
    {
        $alt = $id !== null ? ($this->fahrt($id) ?? throw new EingabeFehler('Fahrt nicht gefunden.')) : null;
        if ($alt !== null && ($grund = $this->gesperrt($alt)) !== null) {
            throw new EingabeFehler($grund);
        }
        $w = $this->pruefen($d, $alt);
        unset($w['fahrer_art']);
        $zeile = array_merge($w, Tresor::werteZu($this->orgId, 'kbs_fahrten', array_intersect_key($w, array_flip(['start_ort', 'ziel', 'zweck', 'partner']))));
        if ($alt === null) {
            $spalten = [...array_keys($zeile), 'erstellt_von'];
            $this->pdo->prepare('INSERT INTO kbs_fahrten (org_id, ' . implode(', ', $spalten) . ') VALUES (?, ' . implode(', ', array_fill(0, count($spalten), '?')) . ')')
                ->execute([$this->orgId, ...array_values($zeile), $benutzerId]);
            return (int)$this->pdo->lastInsertId();
        }
        $setze = implode(', ', array_map(fn($s) => "$s = ?", array_keys($zeile)));
        $this->pdo->prepare("UPDATE kbs_fahrten SET $setze WHERE id = ? AND org_id = ?")->execute([...array_values($zeile), $id, $this->orgId]);
        return $id;
    }

    public function loeschen(int $id): void
    {
        $alt = $this->fahrt($id) ?? throw new EingabeFehler('Fahrt nicht gefunden.');
        if (($grund = $this->gesperrt($alt)) !== null) {
            throw new EingabeFehler($grund);
        }
        $this->pdo->prepare('DELETE FROM kbs_fahrten WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /** CSV für Excel/Finanzamt (Semikolon, UTF-8 mit BOM, Schutz vor Formel-Einschleusung). */
    public static function csv(array $fahrten): string
    {
        $f = fopen('php://temp', 'r+');
        fwrite($f, "\xEF\xBB\xBF");
        $sicher = fn($v) => is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $v : $v;
        fputcsv($f, ['Datum', 'Fahrzeug', 'Fahrer', 'Art', 'km Beginn', 'km Ende', 'km', 'Start', 'Ziel', 'Zweck', 'Geschäftspartner',
            'Abfahrt', 'Rückkehr', 'Reisekosten', 'Satz je km', 'Kilometergeld', 'Verpflegung'], ';', '"', '');
        foreach ($fahrten as $t) {
            fputcsv($f, array_map($sicher, [date('d.m.Y', strtotime($t['datum'])), $t['kennzeichen'], $t['fahrer_name'], self::ARTEN[$t['art']] ?? $t['art'],
                (string)$t['km_start'], (string)$t['km_ende'], (string)((int)$t['km_ende'] - (int)$t['km_start']), $t['start_ort'], $t['ziel'], $t['zweck'], $t['partner'],
                $t['abfahrt'] ? date('d.m.Y H:i', strtotime($t['abfahrt'])) : '', $t['rueckkehr'] ? date('d.m.Y H:i', strtotime($t['rueckkehr'])) : '',
                $t['art'] === 'dienst' ? (self::REISEKOSTEN[$t['reisekosten']] ?? '') : '', Geld::format((int)$t['km_satz']),
                Geld::format((int)$t['fahrtkosten']), Geld::format($t['reisekosten'] === 'pauschal' ? (int)$t['verpflegung'] : 0)]), ';', '"', '');
        }
        rewind($f);
        return (string)stream_get_contents($f);
    }
}
