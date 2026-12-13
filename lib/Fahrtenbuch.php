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

    /** @return array{km_satz:int, vma_8h:int, vma_24h:int, reisekosten:string, euer_konto_id:?int} */
    public function einstellungen(): array
    {
        $stmt = $this->pdo->prepare('SELECT km_satz, vma_8h, vma_24h, reisekosten, euer_konto_id FROM kbs_fahrt_einstellungen WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $z = $stmt->fetch();
        if (!$z) {
            return self::STANDARD;
        }
        return ['km_satz' => (int)$z['km_satz'], 'vma_8h' => (int)$z['vma_8h'], 'vma_24h' => (int)$z['vma_24h'], 'reisekosten' => (string)$z['reisekosten'],
            'euer_konto_id' => $z['euer_konto_id'] !== null ? (int)$z['euer_konto_id'] : null];
    }

    /** Speichert Kilometersatz („0,38“), Pauschalen („14,00“, „28,00“), Standard der Reisekosten und das EÜR-Konto. */
    public function einstellungenSpeichern(array $d): void
    {
        $betrag = function (string $feld, string $name, int $max) use ($d): int {
            $text = trim((string)($d[$feld] ?? ''));
            try {
                $cent = Geld::parse($text === '' ? 'x' : $text);
            } catch (EingabeFehler) {
                throw new EingabeFehler("Bitte bei „{$name}“ einen Betrag angeben, z. B. " . ($feld === 'km_satz' ? '0,38' : '14,00') . '.');
            }
            if ($cent < 0 || $cent > $max) {
                throw new EingabeFehler("„{$name}“ muss zwischen 0,00 und " . Geld::format($max) . ' € liegen.');
            }
            return $cent;
        };
        $km = $betrag('km_satz', 'Kosten je km', 500);
        $v8 = $betrag('vma_8h', 'Pauschale ab 8 Stunden', 20000);
        $v24 = $betrag('vma_24h', 'Pauschale für 24 Stunden', 20000);
        $modus = (string)($d['reisekosten'] ?? 'pauschal');
        if (!in_array($modus, ['pauschal', 'einzeln'], true)) {
            throw new EingabeFehler('Bitte wählen, wie Reisekosten standardmäßig abgerechnet werden.');
        }
        $konto = (int)($d['euer_konto_id'] ?? 0);
        if ($konto > 0 && (new Euer($this->pdo, $this->orgId))->konto($konto) === null) {
            throw new EingabeFehler('Das gewählte Konto der EÜR gibt es nicht.');
        }
        $this->pdo->prepare('INSERT INTO kbs_fahrt_einstellungen (org_id, km_satz, vma_8h, vma_24h, reisekosten, euer_konto_id) VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE km_satz = VALUES(km_satz), vma_8h = VALUES(vma_8h), vma_24h = VALUES(vma_24h), reisekosten = VALUES(reisekosten), euer_konto_id = VALUES(euer_konto_id)')
            ->execute([$this->orgId, $km, $v8, $v24, $modus, $konto > 0 ? $konto : null]);
    }

    /** Kilometersatz als Text, z. B. „0,38 €“. */
    public static function satzText(int $cent): string
    {
        return Geld::format($cent, true);
    }

    // ---------- Fahrzeuge und Fahrer ----------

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
     * start_ort, ziel, zweck, partner, abfahrt, rueckkehr, ohne_uebernachtung, fruehstueck, mittag, abend, reisekosten.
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
                'reisekosten' => 'keine', 'fahrtkosten' => 0, 'verpflegung' => 0];
        $e = $this->einstellungen();
        $w['km_satz'] = $alt !== null ? (int)$alt['km_satz'] : $e['km_satz'];
        if ($art === 'privat') {
            return $w + ['fahrer_art' => $fa['art']];
        }
        if ($texte['ziel'] === '' || $texte['zweck'] === '') {
            throw new EingabeFehler('Für eine Dienstfahrt bitte Ziel und Zweck angeben (Pflicht für das Finanzamt).');
        }
        $w['fahrtkosten'] = $fz['halter'] === 'privat' ? ($kmEnde - $kmStart) * $w['km_satz'] : 0;
        $reisekosten = (string)($d['reisekosten'] ?? $e['reisekosten']);
        if (!isset(self::REISEKOSTEN[$reisekosten])) {
            throw new EingabeFehler('Bitte wählen, wie die Reisekosten abgerechnet werden.');
        }
        $w['reisekosten'] = $reisekosten;
        $w['abfahrt'] = self::zeitpunkt((string)($d['abfahrt'] ?? ''), 'die Abfahrt');
        $w['rueckkehr'] = self::zeitpunkt((string)($d['rueckkehr'] ?? ''), 'die Rückkehr');
        if ($reisekosten === 'pauschal' && ($w['abfahrt'] === null || $w['rueckkehr'] === null)) {
            throw new EingabeFehler('Für die Pauschalen bitte Abfahrt und Rückkehr mit Uhrzeit angeben.');
        }
        if ($w['abfahrt'] !== null && $w['rueckkehr'] !== null) {
            if ($w['rueckkehr'] <= $w['abfahrt']) {
                throw new EingabeFehler('Die Rückkehr muss nach der Abfahrt liegen.');
            }
            if (substr($w['abfahrt'], 0, 10) !== $datum) {
                throw new EingabeFehler('Die Abfahrt muss am Tag der Fahrt liegen.');
            }
            if ((new DateTimeImmutable($w['rueckkehr']))->getTimestamp() - (new DateTimeImmutable($w['abfahrt']))->getTimestamp() > 92 * 86400) {
                throw new EingabeFehler('Eine Dienstreise darf hier höchstens 3 Monate dauern.');
            }
        }
        $w['ohne_uebernachtung'] = !empty($d['ohne_uebernachtung']) ? 1 : 0;
        foreach (['fruehstueck', 'mittag', 'abend'] as $m) {
            $n = trim((string)($d[$m] ?? '0'));
            if (!preg_match('/^\d{1,2}$/', $n === '' ? '0' : $n)) {
                throw new EingabeFehler('Bitte die Zahl der gestellten Mahlzeiten als ganze Zahl angeben.');
            }
            $w[$m] = (int)$n;
        }
        if ($reisekosten === 'pauschal') {
            $w['verpflegung'] = self::verpflegung($w['abfahrt'], $w['rueckkehr'], $w['ohne_uebernachtung'] === 1, $w['fruehstueck'], $w['mittag'], $w['abend'], $e['vma_8h'], $e['vma_24h']);
        }
        return $w + ['fahrer_art' => $fa['art']];
    }

    /** Legt eine Fahrt an oder ändert sie; bucht Dienstfahrten in die FIBU (bei Änderung Storno und Neubuchung). */
    public function speichern(?int $id, array $d, ?int $benutzerId = null): int
    {
        $alt = $id !== null ? ($this->fahrt($id) ?? throw new EingabeFehler('Fahrt nicht gefunden.')) : null;
        $w = $this->pruefen($d, $alt);
        $fahrerArt = $w['fahrer_art'];
        unset($w['fahrer_art']);
        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            $texte = Tresor::werteZu($this->orgId, 'kbs_fahrten', array_intersect_key($w, array_flip(['start_ort', 'ziel', 'zweck', 'partner'])));
            $zeile = array_merge($w, $texte);
            if ($alt === null) {
                $spalten = [...array_keys($zeile), 'erstellt_von'];
                $this->pdo->prepare('INSERT INTO kbs_fahrten (org_id, ' . implode(', ', $spalten) . ') VALUES (?, ' . implode(', ', array_fill(0, count($spalten), '?')) . ')')
                    ->execute([$this->orgId, ...array_values($zeile), $benutzerId]);
                $id = (int)$this->pdo->lastInsertId();
            } else {
                $setze = implode(', ', array_map(fn($s) => "$s = ?", array_keys($zeile)));
                $this->pdo->prepare("UPDATE kbs_fahrten SET $setze WHERE id = ? AND org_id = ?")->execute([...array_values($zeile), $id, $this->orgId]);
            }
            $neu = $this->buchungsZeilen($w, $fahrerArt);
            $bisher = $alt !== null ? $this->buchungsZeilen($alt, $this->fahrer((int)$alt['fahrer_id'])['art'] ?? 'arbeitnehmer') : null;
            if ($alt === null || $neu !== $bisher || $alt['buchungen'] === '' && $neu !== []) {
                if ($alt !== null) {
                    $this->stornieren($alt);
                }
                [$buchungArt, $ids] = $this->buchen((int)$id, $w, $fahrerArt, $neu);
                $this->pdo->prepare('UPDATE kbs_fahrten SET buchung_art = ?, buchungen = ? WHERE id = ? AND org_id = ?')
                    ->execute([$buchungArt, implode(',', $ids), $id, $this->orgId]);
            }
            if ($eigene) {
                $this->pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        }
        return (int)$id;
    }

    /** Löscht eine Fahrt; ihre FIBU-Buchungen werden storniert. */
    public function loeschen(int $id): void
    {
        $alt = $this->fahrt($id) ?? throw new EingabeFehler('Fahrt nicht gefunden.');
        $this->pdo->beginTransaction();
        try {
            $this->stornieren($alt);
            $this->pdo->prepare('DELETE FROM kbs_fahrten WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
            $this->pdo->commit();
        } catch (Throwable $ex) {
            $this->pdo->rollBack();
            throw $ex;
        }
    }

    /**
     * Was gebucht wird: [['zweck' => 'fahrt'|'verpflegung', 'betrag' => Cent, 'text' => …], …] – nur Dienstfahrten,
     * Verpflegung nur bei Pauschalen. Dient auch dem Vergleich, ob sich beim Ändern etwas an der Buchung ändert.
     */
    private function buchungsZeilen(array $w, string $fahrerArt): array
    {
        if ($w['art'] !== 'dienst') {
            return [];
        }
        $km = (int)$w['km_ende'] - (int)$w['km_start'];
        $ziel = mb_substr(trim((string)$w['ziel']), 0, 120);
        $z = [];
        if ((int)$w['fahrtkosten'] > 0) {
            $z[] = ['zweck' => 'fahrt', 'betrag' => (int)$w['fahrtkosten'], 'datum' => $w['datum'], 'art' => $fahrerArt,
                'text' => "Fahrtkosten {$ziel}: {$km} km × " . Geld::format((int)$w['km_satz']) . ' €'];
        }
        if ($w['reisekosten'] === 'pauschal' && (int)$w['verpflegung'] > 0) {
            $z[] = ['zweck' => 'verpflegung', 'betrag' => (int)$w['verpflegung'], 'datum' => $w['datum'], 'art' => $fahrerArt,
                'text' => "Verpflegungsmehraufwand {$ziel} (Pauschale)"];
        }
        return $z;
    }

    /** Bucht die Zeilen in die FIBU der Organisation (falls freigeschaltet). @return array{0:?string, 1:list<int>} */
    private function buchen(int $fahrtId, array $w, string $fahrerArt, array $zeilen): array
    {
        $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new RuntimeException('Organisation fehlt.');
        $modus = Apps::an($org, 'fibu') ? ($org['fibu_modus'] ?? null) : null;
        if ($zeilen === [] || $modus === null) {
            return [null, []];
        }
        $text = fn(string $t) => mb_substr('Fahrtenbuch: ' . $t, 0, 255);
        if ($modus === 'euer') {
            $euer = new Euer($this->pdo, $this->orgId);
            $e = $this->einstellungen();
            $konto = $e['euer_konto_id'] !== null ? $euer->konto($e['euer_konto_id']) : null;
            if ($konto === null || (int)$konto['aktiv'] !== 1) {
                $aktive = $euer->konten(true);
                $konto = array_values(array_filter($aktive, fn($k) => $k['art'] === 'bank'))[0] ?? $aktive[0]
                    ?? throw new EingabeFehler('In der EÜR gibt es kein aktives Konto für die Reisekosten. Bitte zuerst in der FIBU ein Konto anlegen.');
            }
            $kat = $euer->kategorieNachName('Reisekosten', 'ausgabe');
            $ids = [];
            foreach ($zeilen as $z) {
                $ids[] = $euer->buchen(['datum' => $z['datum'], 'typ' => 'ausgabe', 'konto_id' => (int)$konto['id'], 'kategorie_id' => $kat,
                    'text' => $text($z['text']), 'brutto' => $z['betrag'], 'ust_satz' => 0]);
            }
            return ['euer', $ids];
        }
        $jahre = new DpJahre($this->pdo, $this->orgId);
        if ($jahre->fuerDatum($w['datum']) === null) {
            $jahre->anlegen((int)substr($w['datum'], 0, 4));
        }
        $rahmen = Kontenrahmen::vonOrg($org);
        $unternehmer = $fahrerArt === 'unternehmer';
        $soll = Kontenrahmen::konto($rahmen, $unternehmer ? 'reise_unternehmer' : 'reise_arbeitnehmer');
        $haben = Kontenrahmen::konto($rahmen, $unternehmer ? 'privateinlage' : 'verb_lohn');
        $buchungsZeilen = array_map(fn($z) => ['konto' => $soll, 'soll' => $z['betrag']], $zeilen);
        $buchungsZeilen[] = ['konto' => $haben, 'haben' => array_sum(array_column($zeilen, 'betrag'))];
        $bText = implode(' + ', array_map(fn($z) => $z['zweck'] === 'fahrt' ? 'Kilometergeld' : 'Verpflegungspauschale', $zeilen)) . ' ' . mb_substr(trim((string)$w['ziel']), 0, 120);
        $id = (new DpBuchungen($this->pdo, $this->orgId))->buchen($w['datum'], $text($bText), $buchungsZeilen);
        return ['doppik', [$id]];
    }

    /** Storniert die FIBU-Buchungen einer Fahrt (schon von Hand stornierte werden übersprungen). */
    private function stornieren(array $fahrt): void
    {
        $ids = array_filter(array_map('intval', explode(',', (string)$fahrt['buchungen'])));
        foreach ($ids as $bid) {
            try {
                if ($fahrt['buchung_art'] === 'euer') {
                    (new Euer($this->pdo, $this->orgId))->stornieren($bid);
                } elseif ($fahrt['buchung_art'] === 'doppik') {
                    (new DpBuchungen($this->pdo, $this->orgId))->stornieren($bid);
                }
            } catch (EingabeFehler $ex) {
                if (!str_contains($ex->getMessage(), 'bereits storniert') && !str_contains($ex->getMessage(), 'nicht gefunden')) {
                    throw $ex;
                }
            }
        }
        if ($ids !== []) {
            $this->pdo->prepare("UPDATE kbs_fahrten SET buchung_art = NULL, buchungen = '' WHERE id = ? AND org_id = ?")->execute([$fahrt['id'], $this->orgId]);
        }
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
