<?php
declare(strict_types=1);

/**
 * Dauerbuchungen der FIBU: eine Vorlage (Bezeichnung, Buchungstext, Betrag, Konten) mit Intervall (monatlich, vierteljährlich,
 * jährlich), Start und optionalem Ende. Fällige Termine werden automatisch gebucht – in der EÜR über Euer::buchen(), in der
 * doppelten Buchführung über DpBuchungen::buchen() (einfacher Buchungssatz mit zwei Konten).
 *
 * - Gebucht wird zum Fälligkeitsdatum, nicht zum Tag des Laufs; verpasste Termine werden bis heute nachgeholt.
 * - kbs_dauerbuchungen_laeufe hat je Vorlage und Termin höchstens eine Zeile (UNIQUE): so wird ein Termin nie doppelt gebucht,
 *   auch wenn der Cron (bin/dauerbuchungen.php) und das Nachholen beim Öffnen der FIBU gleichzeitig laufen.
 * - Ein Fehler (Konto gelöscht, Geschäftsjahr gesperrt …) stoppt nur diese Vorlage: der Termin bleibt offen, der Grund steht
 *   in letzter_fehler, die Administratoren bekommen eine Mail (nur wenn der Grund neu ist).
 * - Änderungen gelten nur für noch nicht gebuchte Termine (der erste Termin ist änderbar, solange nichts gebucht ist); Beenden statt Löschen, gelöscht wird nur ohne gebuchten Termin.
 */
final class Dauerbuchungen
{
    /** Intervall => [Bezeichnung, Monate je Schritt] */
    public const INTERVALLE = ['monatlich' => ['Monatlich', 1], 'quartal' => ['Vierteljährlich', 3], 'jaehrlich' => ['Jährlich', 12]];
    /** Obergrenze der Termine, die ein einzelner Lauf je Vorlage nachholt (Schutz vor einem Start im Jahr 1990) */
    public const MAX_TERMINE = 240;

    public function __construct(private PDO $pdo, private int $orgId, private ?int $benutzerId = null)
    {
    }

    // ---------- Termine ----------

    /** Der Termin nach $termin: um die Monate des Intervalls weiter, am Ankertag (zu kurze Monate: letzter Tag des Monats). */
    public static function folgetermin(string $termin, string $intervall, int $ankerTag): string
    {
        $monate = self::INTERVALLE[$intervall][1] ?? throw new EingabeFehler('Unbekanntes Intervall.');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $termin) ?: throw new EingabeFehler('Ungültiger Termin.');
        $erster = $d->modify('first day of this month')->modify('+' . $monate . ' months');
        return $erster->setDate((int)$erster->format('Y'), (int)$erster->format('n'), min($ankerTag, (int)$erster->format('t')))->format('Y-m-d');
    }

    /**
     * Die Termine ab $start (Ankertag = Tag von $start) bis einschließlich $bis, höchstens $max.
     * @return string[]
     */
    public static function termine(string $start, string $intervall, string $bis, int $max = self::MAX_TERMINE): array
    {
        $anker = (int)substr($start, 8, 2);
        $liste = [];
        for ($t = $start; $t <= $bis && count($liste) < $max; $t = self::folgetermin($t, $intervall, $anker)) {
            $liste[] = $t;
        }
        return $liste;
    }

    /** Erster Termin ab $ab (einschließlich), gerechnet vom Start. */
    public static function ersterTerminAb(string $start, string $intervall, string $ab): string
    {
        $anker = (int)substr($start, 8, 2);
        $t = $start;
        for ($i = 0; $t < $ab && $i < 5000; $i++) {
            $t = self::folgetermin($t, $intervall, $anker);
        }
        return $t;
    }

    // ---------- Lesen ----------

    public function liste(): array
    {
        $stmt = $this->pdo->prepare('SELECT d.*, (SELECT COUNT(*) FROM kbs_dauerbuchungen_laeufe l WHERE l.dauer_id = d.id) AS gebucht
            FROM kbs_dauerbuchungen d WHERE d.org_id = ? ORDER BY d.status, d.naechster_termin, d.id');
        $stmt->execute([$this->orgId]);
        return Tresor::sortieren($stmt->fetchAll(), fn($z) => ($z['status'] === 'aktiv' ? '0' : '1') . $z['naechster_termin'] . $z['bezeichnung']);
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT d.*, (SELECT COUNT(*) FROM kbs_dauerbuchungen_laeufe l WHERE l.dauer_id = d.id) AS gebucht
            FROM kbs_dauerbuchungen d WHERE d.id = ? AND d.org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Die Spalte „Buchung“ der Liste als Text, Zeilen mit \n getrennt. Maßgeblich ist der Modus der Vorlage, nicht der
     * Organisation: nach einem Wechsel zwischen EÜR und doppelter Buchführung gibt es Vorlagen beider Arten.
     */
    public function kontierung(array $d): string
    {
        if ($d['modus'] === 'euer') {
            $euer = new Euer($this->pdo, $this->orgId);
            $kat = $euer->kategorie((int)$d['kategorie_id']);
            $konto = $euer->konto((int)$d['konto_id']);
            return ($d['typ'] === 'einnahme' ? 'Einnahme' : 'Ausgabe') . ' · ' . ($kat['name'] ?? '–') . "\n" . ($konto['name'] ?? '–');
        }
        $konten = new DpKonten($this->pdo, $this->orgId);
        $name = function (string $nummer) use ($konten): string {
            $k = $konten->nachNummer($nummer);
            return $nummer . ($k ? ' ' . $k['bezeichnung'] : '');
        };
        $ust = (string)$d['ust_schluessel'];
        return 'Soll ' . $name((string)$d['soll_konto']) . "\n" . 'Haben ' . $name((string)$d['haben_konto'])
            . ($ust !== '' ? ' · ' . (DpBuchungen::UST_BEZEICHNUNG[$ust] ?? $ust) : '');
    }

    /**
     * Summen der aktiven Vorlagen für die Zeile unter der Liste, in Cent brutto. Unterschiedliche Intervalle werden auf das Jahr
     * hochgerechnet, der Monatswert ist ein Zwölftel davon. Einnahmen und Ausgaben (EÜR) getrennt; Vorlagen der doppelten
     * Buchführung haben keine Richtung und stehen unter „Buchungen“.
     * @return array<string,array{anzahl:int, monat:int, jahr:int, gebucht:int}> nur die vorkommenden Gruppen
     */
    public static function summen(array $liste): array
    {
        $summen = ['Einnahmen' => null, 'Ausgaben' => null, 'Buchungen' => null];
        foreach ($liste as $d) {
            if ($d['status'] !== 'aktiv') {
                continue;
            }
            $gruppe = $d['modus'] !== 'euer' ? 'Buchungen' : ($d['typ'] === 'einnahme' ? 'Einnahmen' : 'Ausgaben');
            $s = $summen[$gruppe] ?? ['anzahl' => 0, 'monat' => 0, 'jahr' => 0, 'gebucht' => 0];
            $s['anzahl']++;
            $s['jahr'] += (int)Geld::ausDb((string)$d['brutto']) * intdiv(12, self::INTERVALLE[$d['intervall']][1]);
            $s['monat'] = (int)round($s['jahr'] / 12);
            $s['gebucht'] += (int)$d['gebucht'];
            $summen[$gruppe] = $s;
        }
        return array_filter($summen);
    }

    /** Die gebuchten Termine einer Vorlage, neueste zuerst. */
    public function laeufe(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_dauerbuchungen_laeufe WHERE dauer_id = ? AND org_id = ? ORDER BY termin DESC');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetchAll();
    }

    /**
     * Marke „Dauerbuchung“ für Buchungslisten: welche der Buchungen (Art 'euer' oder 'dp') aus einer Dauerbuchung stammen.
     * @return array<int,int> Buchungs-ID => ID der Dauerbuchung
     */
    public static function marken(PDO $pdo, int $orgId, string $art, array $buchungIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $buchungIds)));
        if ($ids === []) {
            return [];
        }
        $stmt = $pdo->prepare('SELECT buchung_id, dauer_id FROM kbs_dauerbuchungen_laeufe WHERE org_id = ? AND buchung_art = ? AND buchung_id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$orgId, $art, ...$ids]);
        return array_column($stmt->fetchAll(), 'dauer_id', 'buchung_id');
    }

    // ---------- Speichern ----------

    /**
     * Prüft die Eingaben und gibt die Werte für die Tabelle zurück (ohne Termin, Status und Zähler).
     * $d: bezeichnung, text, brutto (Cent), intervall, start_am, ende_am; EÜR: typ, konto_id, kategorie_id, ust_satz;
     * Doppik: soll_konto, haben_konto, ust (Steuerschlüssel oder leer).
     */
    public function pruefen(array $d): array
    {
        [$modus, $klein] = $this->modus();
        $bezeichnung = trim((string)($d['bezeichnung'] ?? ''));
        if ($bezeichnung === '' || mb_strlen($bezeichnung) > 120) {
            throw new EingabeFehler('Bitte eine Bezeichnung angeben (höchstens 120 Zeichen).');
        }
        $text = trim((string)($d['text'] ?? ''));
        if ($text === '' || mb_strlen($text) > 255) {
            throw new EingabeFehler('Bitte einen Buchungstext angeben (höchstens 255 Zeichen).');
        }
        $brutto = (int)($d['brutto'] ?? 0);
        if ($brutto <= 0 || $brutto > Geld::MAX_CENT) {
            throw new EingabeFehler('Der Betrag muss größer als 0 sein.');
        }
        $intervall = (string)($d['intervall'] ?? '');
        if (!isset(self::INTERVALLE[$intervall])) {
            throw new EingabeFehler('Bitte ein Intervall wählen: monatlich, vierteljährlich oder jährlich.');
        }
        $start = self::datum((string)($d['start_am'] ?? ''), 'Start');
        $ende = trim((string)($d['ende_am'] ?? '')) === '' ? null : self::datum((string)$d['ende_am'], 'Ende');
        if ($ende !== null && $ende < $start) {
            throw new EingabeFehler('Das Ende darf nicht vor dem Start liegen.');
        }
        $w = ['bezeichnung' => $bezeichnung, 'buchungstext' => $text, 'brutto' => Geld::fuerDb($brutto), 'intervall' => $intervall,
            'start_am' => $start, 'ende_am' => $ende, 'modus' => $modus,
            'typ' => null, 'konto_id' => null, 'kategorie_id' => null, 'ust_satz' => null, 'soll_konto' => null, 'haben_konto' => null, 'ust_schluessel' => null];
        if ($modus === 'euer') {
            $euer = new Euer($this->pdo, $this->orgId);
            $typ = (string)($d['typ'] ?? '');
            if (!in_array($typ, ['einnahme', 'ausgabe'], true)) {
                throw new EingabeFehler('Bitte Einnahme oder Ausgabe wählen.');
            }
            $konto = $euer->konto((int)($d['konto_id'] ?? 0));
            if ($konto === null || (int)$konto['aktiv'] !== 1) {
                throw new EingabeFehler('Bitte ein aktives Konto wählen.');
            }
            $kat = $euer->kategorie((int)($d['kategorie_id'] ?? 0));
            if ($kat === null || $kat['typ'] !== $typ) {
                throw new EingabeFehler('Bitte eine passende Kategorie wählen.');
            }
            $satz = $klein ? 0 : (int)($d['ust_satz'] ?? 0);
            if (!in_array($satz, Euer::UST_SAETZE, true)) {
                throw new EingabeFehler('Der Umsatzsteuersatz muss 0, 7 oder 19 % sein.');
            }
            $w['typ'] = $typ;
            $w['konto_id'] = (int)$konto['id'];
            $w['kategorie_id'] = (int)$kat['id'];
            $w['ust_satz'] = $satz;
        } elseif ($modus === 'doppik') {
            $konten = new DpKonten($this->pdo, $this->orgId);
            $soll = $konten->nachNummer((string)(DpKonten::nummerAusText((string)($d['soll_konto'] ?? '')) ?? ($d['soll_konto'] ?? '')));
            $haben = $konten->nachNummer((string)(DpKonten::nummerAusText((string)($d['haben_konto'] ?? '')) ?? ($d['haben_konto'] ?? '')));
            if ($soll === null || (int)$soll['aktiv'] !== 1) {
                throw new EingabeFehler('Bitte ein aktives Sollkonto wählen.');
            }
            if ($haben === null || (int)$haben['aktiv'] !== 1) {
                throw new EingabeFehler('Bitte ein aktives Habenkonto wählen.');
            }
            if ($soll['nummer'] === $haben['nummer']) {
                throw new EingabeFehler('Soll- und Habenkonto müssen verschieden sein.');
            }
            $ust = $klein ? '' : (string)($d['ust'] ?? '');
            if ($ust !== '') {
                if (!isset(DpBuchungen::UST_SAETZE[$ust])) {
                    throw new EingabeFehler('Unbekannter Steuerschlüssel.');
                }
                // Vorsteuer gehört auf die Sollseite, Umsatzsteuer auf die Habenseite; Steuerkonten tragen selbst keinen Schlüssel
                $konto = str_starts_with($ust, 'vst') ? $soll : $haben;
                if ($konto['ust_schluessel'] !== null) {
                    throw new EingabeFehler('Auf einem Steuerkonto (' . $konto['nummer'] . ') ist kein Steuerschlüssel möglich.');
                }
            }
            $w['soll_konto'] = (string)$soll['nummer'];
            $w['haben_konto'] = (string)$haben['nummer'];
            $w['ust_schluessel'] = $ust === '' ? null : $ust;
        } else {
            throw new EingabeFehler('Die FIBU ist noch nicht eingerichtet.');
        }
        return $w;
    }

    /**
     * Legt eine Dauerbuchung an. $rueckwirkend: bei einem Start in der Vergangenheit true = die Termine seit dem Start werden
     * nachgebucht, false = es geht erst mit dem nächsten Termin ab heute los.
     */
    public function anlegen(array $d, bool $rueckwirkend, ?string $heute = null): int
    {
        $heute ??= date('Y-m-d');
        $w = $this->pruefen($d);
        $termin = $w['start_am'];
        if ($termin < $heute && !$rueckwirkend) {
            $termin = self::ersterTerminAb($w['start_am'], $w['intervall'], $heute);
        }
        $w += ['anker_tag' => (int)substr($w['start_am'], 8, 2), 'naechster_termin' => $termin, 'status' => 'aktiv',
            'angelegt_von' => $this->benutzerId, 'angelegt_am' => date('Y-m-d H:i:s')];
        if ($w['ende_am'] !== null && $termin > $w['ende_am']) {
            $w['status'] = 'beendet';
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_dauerbuchungen', $w);
        $spalten = array_keys($w);
        $this->pdo->prepare('INSERT INTO kbs_dauerbuchungen (org_id, ' . implode(', ', array_map(fn($s) => "`$s`", $spalten)) . ') VALUES (?, '
            . implode(', ', array_fill(0, count($spalten), '?')) . ')')->execute([$this->orgId, ...array_values($w)]);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Ändert die Vorlage. Der erste Termin lässt sich nur ändern, solange nichts gebucht ist; sonst bleiben Start und nächster
     * Termin. Liegt ein neuer Start in der Vergangenheit, gilt $rueckwirkend wie beim Anlegen.
     */
    public function aendern(int $id, array $d, bool $rueckwirkend = false, ?string $heute = null): void
    {
        $heute ??= date('Y-m-d');
        $alt = $this->nachId($id) ?? throw new EingabeFehler('Dauerbuchung nicht gefunden.');
        if ((int)$alt['gebucht'] > 0 || trim((string)($d['start_am'] ?? '')) === '') {
            $d['start_am'] = $alt['start_am'];
        }
        $w = $this->pruefen($d);
        $naechster = (string)$alt['naechster_termin'];
        if ($w['start_am'] === $alt['start_am']) {
            unset($w['start_am']);
        } else {
            $naechster = $w['start_am'] < $heute && !$rueckwirkend ? self::ersterTerminAb($w['start_am'], $w['intervall'], $heute) : $w['start_am'];
            $w['anker_tag'] = (int)substr($w['start_am'], 8, 2);
            $w['naechster_termin'] = $naechster;
        }
        $w['letzter_fehler'] = null;
        // Ein neues Ende vor dem nächsten Termin beendet die Dauerbuchung; ein späteres Ende nimmt eine ausgelaufene wieder auf
        $w['status'] = $w['ende_am'] !== null && $naechster > $w['ende_am'] ? 'beendet' : 'aktiv';
        $w = Tresor::werteZu($this->orgId, 'kbs_dauerbuchungen', $w);
        $sets = implode(', ', array_map(fn($s) => "`$s` = ?", array_keys($w)));
        $this->pdo->prepare("UPDATE kbs_dauerbuchungen SET $sets WHERE id = ? AND org_id = ?")->execute([...array_values($w), $id, $this->orgId]);
    }

    public function beenden(int $id): void
    {
        $this->nachId($id) ?? throw new EingabeFehler('Dauerbuchung nicht gefunden.');
        $this->pdo->prepare("UPDATE kbs_dauerbuchungen SET status = 'beendet', letzter_fehler = NULL WHERE id = ? AND org_id = ?")->execute([$id, $this->orgId]);
    }

    /** Löschen nur, solange nichts gebucht wurde. */
    public function loeschen(int $id): void
    {
        $d = $this->nachId($id) ?? throw new EingabeFehler('Dauerbuchung nicht gefunden.');
        if ((int)$d['gebucht'] > 0) {
            throw new EingabeFehler('Es wurde schon gebucht – bitte stattdessen beenden. Die Buchungen bleiben als Nachweis erhalten.');
        }
        $this->pdo->prepare('DELETE FROM kbs_dauerbuchungen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        // Eine archivierte Datei bleibt im Archiv und bekommt den Vermerk „in der Quell-App entfernt“
        Archiv::quelleEntferntFallsAktiv($this->pdo, $this->orgId, 'dauerbuchung', $id, null, 'Dauerbuchung gelöscht');
    }

    /**
     * Vorschau für ein Startdatum in der Vergangenheit: wie viele Buchungen nachgeholt würden.
     * @return array{anzahl:int, summe:int, erster:?string, letzter:?string}
     */
    public function vorschau(array $d, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $w = $this->pruefen($d);
        $bis = $w['ende_am'] !== null && $w['ende_am'] < $heute ? $w['ende_am'] : $heute;
        $termine = self::termine($w['start_am'], $w['intervall'], $bis);
        return ['anzahl' => count($termine), 'summe' => count($termine) * (int)Geld::ausDb($w['brutto']), 'erster' => $termine[0] ?? null,
            'letzter' => $termine === [] ? null : $termine[count($termine) - 1]];
    }

    // ---------- Buchen ----------

    /** Anzahl der Vorlagen, die heute oder früher fällig sind (billige Abfrage fürs Öffnen der FIBU). */
    public function faelligAnzahl(?string $heute = null): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_dauerbuchungen WHERE org_id = ? AND status = 'aktiv' AND naechster_termin <= ?");
        $stmt->execute([$this->orgId, $heute ?? date('Y-m-d')]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Bucht alle fälligen Termine bis $heute nach. Fehler einer Vorlage stoppen nur diese.
     * @return array{gebucht:int, fehler:array<int,array{id:int,bezeichnung:string,termin:string,grund:string,neu:bool}>}
     */
    public function nachholen(?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $gebucht = 0;
        $fehler = [];
        if (Datensicherung::pausiert($this->orgId) || $this->faelligAnzahl($heute) === 0) {
            return ['gebucht' => 0, 'fehler' => []];
        }
        $stmt = $this->pdo->prepare("SELECT id FROM kbs_dauerbuchungen WHERE org_id = ? AND status = 'aktiv' AND naechster_termin <= ? ORDER BY id");
        $stmt->execute([$this->orgId, $heute]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            [$n, $f] = $this->nachholenEine((int)$id, $heute);
            $gebucht += $n;
            if ($f !== null) {
                $fehler[] = $f;
            }
        }
        return ['gebucht' => $gebucht, 'fehler' => $fehler];
    }

    /** @return array{0:int, 1:?array} gebuchte Termine und ggf. der Fehler */
    private function nachholenEine(int $id, string $heute): array
    {
        $gebucht = 0;
        for ($i = 0; $i < self::MAX_TERMINE; $i++) {
            $d = $this->nachId($id);
            if ($d === null || $d['status'] !== 'aktiv' || $d['naechster_termin'] > $heute) {
                break;
            }
            $termin = (string)$d['naechster_termin'];
            if ($d['ende_am'] !== null && $termin > $d['ende_am']) {
                $this->beenden($id);
                break;
            }
            try {
                $this->terminBuchen($d, $termin);
                $gebucht++;
            } catch (EingabeFehler | RuntimeException | PDOException $ex) {
                $grund = $ex instanceof PDOException ? 'Datenbankfehler beim Buchen.' : $ex->getMessage();
                if ($ex instanceof PDOException) {
                    error_log('[KBS] Dauerbuchung ' . $id . ' am ' . $termin . ': ' . $ex->getMessage());
                }
                $neu = (string)$d['letzter_fehler'] !== $grund;
                $this->pdo->prepare('UPDATE kbs_dauerbuchungen SET letzter_fehler = ? WHERE id = ? AND org_id = ?')
                    ->execute([$grund, $id, $this->orgId]);
                return [$gebucht, ['id' => $id, 'bezeichnung' => (string)$d['bezeichnung'], 'termin' => $termin, 'grund' => $grund, 'neu' => $neu]];
            }
        }
        return [$gebucht, null];
    }

    /**
     * Bucht einen Termin in einer Transaktion: erst die Zeile in kbs_dauerbuchungen_laeufe (UNIQUE je Vorlage und Termin),
     * dann die Buchung, dann der nächste Termin. Scheitert etwas, ist alles zurückgenommen und der Termin bleibt offen.
     */
    private function terminBuchen(array $d, string $termin): void
    {
        [$modus, $klein] = $this->modus();
        if ($d['modus'] !== $modus) {
            throw new RuntimeException('Die Dauerbuchung wurde im Modus „' . ($d['modus'] === 'euer' ? 'EÜR' : 'doppelte Buchführung') . '“ angelegt, die FIBU läuft jetzt anders. Bitte bearbeiten, die Konten neu wählen und speichern.');
        }
        $this->pdo->beginTransaction();
        try {
            $res = $this->pdo->prepare('INSERT IGNORE INTO kbs_dauerbuchungen_laeufe (org_id, dauer_id, termin, buchung_art, buchung_id, gebucht_am) VALUES (?, ?, ?, ?, 0, ?)');
            $res->execute([$this->orgId, $d['id'], $termin, $modus === 'euer' ? 'euer' : 'dp', date('Y-m-d H:i:s')]);
            if ($res->rowCount() === 0) {
                // Ein anderer Lauf hat diesen Termin schon gebucht: nur den Zähler nachziehen
                $this->weiterruecken($d, $termin);
                $this->pdo->commit();
                return;
            }
            $brutto = Geld::ausDb((string)$d['brutto']);
            if ($modus === 'euer') {
                $buchungId = (new Euer($this->pdo, $this->orgId))->buchen([
                    'datum' => $termin, 'typ' => $d['typ'], 'konto_id' => (int)$d['konto_id'], 'kategorie_id' => (int)$d['kategorie_id'],
                    'text' => $d['buchungstext'], 'brutto' => $brutto, 'ust_satz' => (int)$d['ust_satz'],
                ], $klein);
            } else {
                $ust = $klein ? null : $d['ust_schluessel'];
                $buchungId = (new DpBuchungen($this->pdo, $this->orgId))->buchen($termin, (string)$d['buchungstext'], [
                    ['konto' => $d['soll_konto'], 'soll' => $brutto, 'haben' => 0, 'ust' => $ust !== null && str_starts_with($ust, 'vst') ? $ust : null],
                    ['konto' => $d['haben_konto'], 'soll' => 0, 'haben' => $brutto, 'ust' => $ust !== null && str_starts_with($ust, 'ust') ? $ust : null],
                ]);
            }
            $this->pdo->prepare('UPDATE kbs_dauerbuchungen_laeufe SET buchung_id = ? WHERE dauer_id = ? AND termin = ?')->execute([$buchungId, $d['id'], $termin]);
            $this->weiterruecken($d, $termin);
            $this->pdo->commit();
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        }
    }

    private function weiterruecken(array $d, string $termin): void
    {
        $naechster = self::folgetermin($termin, (string)$d['intervall'], (int)$d['anker_tag']);
        $beendet = $d['ende_am'] !== null && $naechster > $d['ende_am'];
        $this->pdo->prepare("UPDATE kbs_dauerbuchungen SET naechster_termin = ?, status = ?, letzter_fehler = NULL, letzte_buchung_am = ? WHERE id = ? AND org_id = ? AND naechster_termin = ?")
            ->execute([$naechster, $beendet ? 'beendet' : 'aktiv', $termin, $d['id'], $this->orgId, $termin]);
    }

    // ---------- Alle Organisationen (Cron) und Mail ----------

    /**
     * Für den Cron: bucht in allen freigegebenen Organisationen mit FIBU und eingerichtetem Modus, was fällig ist, und meldet neue
     * Fehler per Mail an die Administratoren.
     * @return array{gebucht:int, fehler:int, orgs:int}
     */
    public static function alleNachholen(PDO $pdo, ?string $heute = null, bool $mailen = true): array
    {
        $summe = ['gebucht' => 0, 'fehler' => 0, 'orgs' => 0];
        foreach ($pdo->query("SELECT * FROM kbs_organisationen WHERE freigabe_status = 'freigegeben' AND fibu_modus IS NOT NULL ORDER BY id")->fetchAll() as $org) {
            if (!Apps::an($org, 'fibu')) {
                continue;
            }
            try {
                $erg = (new self($pdo, (int)$org['id']))->nachholen($heute);
            } catch (Throwable $ex) {
                error_log('[KBS] Dauerbuchungen für Organisation ' . $org['id'] . ': ' . $ex->getMessage());
                $summe['fehler']++;
                continue;
            }
            $summe['orgs']++;
            $summe['gebucht'] += $erg['gebucht'];
            $summe['fehler'] += count($erg['fehler']);
            if ($mailen) {
                self::fehlerMelden($pdo, $org, $erg['fehler']);
            }
        }
        return $summe;
    }

    /** Mail an die Administratoren – nur für Fehler, deren Grund neu ist. */
    public static function fehlerMelden(PDO $pdo, array $org, array $fehler): void
    {
        $neu = array_values(array_filter($fehler, fn($f) => $f['neu']));
        if ($neu === []) {
            return;
        }
        $stmt = $pdo->prepare("SELECT id, name, email FROM kbs_benutzer WHERE org_id = ? AND rolle = 'admin' AND aktiv = 1 ORDER BY id");
        $stmt->execute([$org['id']]);
        foreach ($stmt->fetchAll() as $admin) {
            if (trim((string)$admin['email']) === '') {
                continue;
            }
            try {
                Mail::senden((string)$admin['email'], (string)$admin['name'], self::fehlerMail($org, $admin, $neu));
            } catch (Throwable $ex) {
                error_log('[KBS] Fehlermail Dauerbuchungen für Organisation ' . $org['id'] . ' nicht verschickt: ' . $ex->getMessage());
            }
        }
    }

    public static function fehlerMail(array $org, array $admin, array $fehler): array
    {
        return [
            'betreff' => 'FIBU: ' . count($fehler) . (count($fehler) === 1 ? ' Dauerbuchung konnte nicht gebucht werden' : ' Dauerbuchungen konnten nicht gebucht werden') . ' – ' . $org['name'],
            'anrede' => 'Guten Tag ' . $admin['name'] . ',',
            'text' => 'bei diesen Dauerbuchungen Ihrer Organisation ist der fällige Termin nicht gebucht worden. Er bleibt offen und wird gebucht, sobald der Grund behoben ist:',
            'angaben' => array_map(fn($f) => [$f['bezeichnung'] . ' · ' . date('d.m.Y', strtotime($f['termin'])), $f['grund']], $fehler),
            'knopf' => ['text' => 'Dauerbuchungen öffnen', 'url' => absoluteUrl('fibu/dauerbuchungen.php')],
            'gruss' => 'Viele Grüße', 'absender' => 'Ihre KI Business Suite', 'von' => Mail::noreply(), 'stil' => MailVorlage::stilFuerOrg($org),
        ];
    }

    // ---------- intern ----------

    /** @return array{0:string, 1:bool} FIBU-Modus (euer|doppik) und Kleinunternehmer */
    private function modus(): array
    {
        $stmt = $this->pdo->prepare('SELECT fibu_modus, kleinunternehmer FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$this->orgId]);
        $o = $stmt->fetch() ?: [];
        return [(string)($o['fibu_modus'] ?? ''), (int)($o['kleinunternehmer'] ?? 0) === 1];
    }

    private static function datum(string $wert, string $name): string
    {
        $wert = trim($wert);
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $wert);
        if ($d === false || $d->format('Y-m-d') !== $wert || $wert < '1990-01-01' || $wert > '2100-12-31') {
            throw new EingabeFehler('Bitte ein gültiges Datum für „' . $name . '“ angeben.');
        }
        return $wert;
    }
}
