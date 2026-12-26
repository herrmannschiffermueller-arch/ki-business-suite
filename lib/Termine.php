<?php
declare(strict_types=1);

/**
 * Kalender der Suite (Werkzeuge): Termine je Benutzer, auf Wunsch für die Organisation freigegeben. Alle Regeln zu Rechten,
 * Serien und Sichtbarkeit liegen hier; Seiten, „Meine Woche“, Cron, Export und KI-Assistent nutzen nur diese Klasse.
 *
 * Sichtbar sind eigene und freigegebene Termine, private fremde nie (auch nicht für Administratoren). Ändern darf der
 * Besitzer, bei freigegebenen auch der Administrator. Zeiten sind Ortszeit; `ende_am` ist ausschließlich. Titel, Ort und
 * Notiz sind verschlüsselt.
 */
final class Termine
{
    public const SERIEN = ['' => 'keine', 'taeglich' => 'täglich', 'woechentlich' => 'wöchentlich', 'zweiwoechentlich' => 'alle zwei Wochen', 'monatlich' => 'monatlich', 'jaehrlich' => 'jährlich'];
    public const ERINNERUNGEN = ['' => 'keine', '1h' => '1 Stunde vorher', '1t' => '1 Tag vorher'];
    public const MONATE = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    public const WOCHENTAGE = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
    public const MAX_JE_BENUTZER = 5000;
    public const MAX_TITEL = 200;
    public const MAX_NOTIZ = 5000;
    private const GIBT_ES_NICHT = 'Diesen Termin gibt es nicht (mehr).';
    /** Längste Dauer einer Periode in Tagen; damit springt die Serienrechnung sicher nicht zu weit. */
    private const PERIODE = ['taeglich' => 1, 'woechentlich' => 7, 'zweiwoechentlich' => 14, 'monatlich' => 31, 'jaehrlich' => 366];

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId, private bool $istAdmin)
    {
    }

    // ---------- Lesen ----------

    /** Ein sichtbarer Termin (Stammdatensatz). @throws EingabeFehler */
    public function laden(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_termine WHERE id = ? AND org_id = ? AND (benutzer_id = ? OR freigegeben = 1)');
        $stmt->execute([$id, $this->orgId, $this->benutzerId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new EingabeFehler(self::GIBT_ES_NICHT);
    }

    /** Alle sichtbaren Stammdatensätze. @return list<array> */
    public function sichtbare(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_termine WHERE org_id = ? AND (benutzer_id = ? OR freigegeben = 1) ORDER BY start_am, id');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Sichtbare Vorkommen im Zeitraum [$von, $bis): Termin-Spalten samt 'start' und 'ende', nach Beginn und Titel. @return list<array> */
    public function zeitraum(DateTimeImmutable $von, DateTimeImmutable $bis): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM kbs_termine WHERE org_id = ? AND (benutzer_id = ? OR freigegeben = 1) AND start_am < ?
            AND (serie <> '' OR ende_am > ? OR start_am >= ?)");
        $stmt->execute([$this->orgId, $this->benutzerId, $bis->format('Y-m-d H:i:s'), $von->format('Y-m-d H:i:s'), $von->format('Y-m-d H:i:s')]);
        $liste = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
            foreach (self::vorkommen($t, $von, $bis) as [$start, $ende]) {
                $liste[] = $t + ['start' => $start, 'ende' => $ende];
            }
        }
        usort($liste, static fn(array $a, array $b): int => [$a['start'], mb_strtolower($a['titel']), $a['id']] <=> [$b['start'], mb_strtolower($b['titel']), $b['id']]);
        return $liste;
    }

    /** Sichtbare Termine eines Kontakts: kommende zuerst (nächster oben), danach die vergangenen (jüngster oben). @return list<array> */
    public function fuerKontakt(int $kontaktId): array
    {
        $heute = new DateTimeImmutable('today');
        $kommend = $vorbei = [];
        foreach ($this->sichtbare() as $t) {
            if ((int)($t['kontakt_id'] ?? 0) !== $kontaktId) {
                continue;
            }
            $naechstes = self::vorkommen($t, $heute, $heute->modify('+2 years'))[0][0] ?? null;
            if ($naechstes !== null) {
                $kommend[] = $t + ['start' => $naechstes];
            } else {
                $vorbei[] = $t + ['start' => new DateTimeImmutable($t['start_am'])];
            }
        }
        usort($kommend, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
        usort($vorbei, static fn(array $a, array $b): int => $b['start'] <=> $a['start']);
        return [...$kommend, ...$vorbei];
    }

    public function darfAendern(array $t): bool
    {
        return (int)($t['benutzer_id'] ?? 0) === $this->benutzerId || ($this->istAdmin && (int)$t['freigegeben'] === 1);
    }

    /**
     * Beginn und Ende aller Vorkommen, die den Zeitraum [$von, $bis) berühren. Gerechnet wird in Kalenderschritten, die
     * Uhrzeit bleibt also über die Zeitumstellung gleich.
     *
     * @return list<array{0:DateTimeImmutable, 1:DateTimeImmutable}>
     */
    public static function vorkommen(array $t, DateTimeImmutable $von, DateTimeImmutable $bis): array
    {
        $start = new DateTimeImmutable($t['start_am']);
        $ende = new DateTimeImmutable($t['ende_am']);
        $tage = (int)$start->setTime(0, 0)->diff($ende->setTime(0, 0))->days;
        $serie = (string)$t['serie'];
        $endeZu = static fn(DateTimeImmutable $s): DateTimeImmutable => $s->modify("+$tage days")->setTime((int)$ende->format('H'), (int)$ende->format('i'));
        $beruehrt = static fn(DateTimeImmutable $s, DateTimeImmutable $e): bool => $s < $bis && ($e > $von || $s >= $von);
        if ($serie === '') {
            return $beruehrt($start, $ende) ? [[$start, $ende]] : [];
        }
        $ausfall = array_flip(array_filter(explode(',', (string)($t['ausfall'] ?? ''))));
        $schritt = static function (int $n) use ($start, $serie): DateTimeImmutable {
            if ($serie === 'monatlich' || $serie === 'jaehrlich') {
                // Fehlt der Tag (31. im April, 29.02.), gilt der letzte Tag des Monats
                $monat = $start->modify('first day of this month')->modify('+' . ($serie === 'monatlich' ? $n : 12 * $n) . ' months');
                return $monat->setDate((int)$monat->format('Y'), (int)$monat->format('n'), min((int)$start->format('j'), (int)$monat->format('t')));
            }
            return $start->modify('+' . $n * self::PERIODE[$serie] . ' days');
        };
        // In die Nähe des Zeitraums springen; die längste Periode als Teiler schätzt eher zu früh als zu spät
        $n = $von > $start ? max(0, intdiv((int)$start->diff($von)->days - $tage, self::PERIODE[$serie]) - 1) : 0;
        $liste = [];
        for (; ($s = $schritt($n)) < $bis; $n++) {
            $tag = $s->format('Y-m-d');
            if (!empty($t['serie_bis']) && $tag > $t['serie_bis']) {
                break;
            }
            $e = $endeZu($s);
            if (!isset($ausfall[$tag]) && $beruehrt($s, $e)) {
                $liste[] = [$s, $e];
            }
        }
        return $liste;
    }

    // ---------- Ändern ----------

    /** Legt an ($id = null) oder ändert. Felder wie im Formular. @return int ID @throws EingabeFehler */
    public function speichern(?int $id, array $d): int
    {
        $alt = null;
        if ($id !== null) {
            $alt = $this->aenderbar($id);
        }
        $w = $this->pruefen($d);
        $eigener = $alt === null || (int)($alt['benutzer_id'] ?? 0) === $this->benutzerId;
        // Nur der Besitzer nimmt eine Freigabe zurück
        $w['freigegeben'] = $eigener ? (int)!empty($d['freigegeben']) : 1;
        // Speichert der (neue) Besitzer selbst, gilt seine Wahl der Erinnerung
        if ($alt !== null && $eigener) {
            $w['uebertragen'] = 0;
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_termine', $w);
        $w['geaendert_am'] = date('Y-m-d H:i:s');
        if ($alt === null) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_termine WHERE org_id = ? AND benutzer_id = ?');
            $stmt->execute([$this->orgId, $this->benutzerId]);
            if ((int)$stmt->fetchColumn() >= self::MAX_JE_BENUTZER) {
                throw new EingabeFehler('Du hast schon ' . self::MAX_JE_BENUTZER . ' Termine. Bitte lösche zuerst alte.');
            }
            $w += ['org_id' => $this->orgId, 'benutzer_id' => $this->benutzerId, 'ausfall' => '', 'erstellt_am' => $w['geaendert_am']];
            $this->pdo->prepare('INSERT INTO kbs_termine (' . implode(', ', array_keys($w)) . ') VALUES (' . implode(', ', array_fill(0, count($w), '?')) . ')')
                ->execute(array_values($w));
            return (int)$this->pdo->lastInsertId();
        }
        // Ausfalltage sind Daten: nur ein neues Beginndatum oder eine andere Wiederholung macht sie ungültig
        if (substr($alt['start_am'], 0, 10) !== substr($w['start_am'], 0, 10) || $alt['serie'] !== $w['serie']) {
            $w['ausfall'] = '';
        }
        $this->pdo->prepare('UPDATE kbs_termine SET ' . implode(', ', array_map(static fn(string $s): string => "$s = ?", array_keys($w))) . ' WHERE id = ? AND org_id = ?')
            ->execute([...array_values($w), $id, $this->orgId]);
        return $id;
    }

    public function loeschen(int $id): void
    {
        $this->aenderbar($id);
        $this->pdo->prepare('DELETE FROM kbs_termine WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        $this->pdo->prepare('DELETE FROM kbs_termin_erinnert WHERE termin_id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /** Lässt einen einzelnen Tag einer Serie ausfallen. @throws EingabeFehler */
    public function ausfallen(int $id, string $datum): void
    {
        $t = $this->aenderbar($id);
        if ($t['serie'] === '') {
            throw new EingabeFehler('Einzelne Tage können nur bei einer Serie ausfallen.');
        }
        $tag = self::datum($datum);
        $findet = $tag !== null && array_filter(self::vorkommen($t, $tag, $tag->modify('+1 day')), static fn(array $v): bool => $v[0]->format('Y-m-d') === $datum) !== [];
        if (!$findet) {
            throw new EingabeFehler('An diesem Tag findet der Termin nicht statt.');
        }
        $liste = [...array_filter(explode(',', (string)$t['ausfall'])), $datum];
        sort($liste);
        $this->pdo->prepare('UPDATE kbs_termine SET ausfall = ?, geaendert_am = ? WHERE id = ? AND org_id = ?')
            ->execute([implode(',', $liste), date('Y-m-d H:i:s'), $id, $this->orgId]);
    }

    /** Beim Löschen eines Benutzers: freigegebene Termine gehen an den Nachfolger (ohne Erinnerung), private werden gelöscht. */
    public static function benutzerLoeschen(PDO $pdo, int $orgId, int $benutzerId, int $nachfolgerId): void
    {
        $pdo->prepare("UPDATE kbs_termine SET benutzer_id = ?, uebertragen = 1, erinnerung = '' WHERE org_id = ? AND benutzer_id = ? AND freigegeben = 1")
            ->execute([$nachfolgerId, $orgId, $benutzerId]);
        $pdo->prepare('DELETE FROM kbs_termine WHERE org_id = ? AND benutzer_id = ?')->execute([$orgId, $benutzerId]);
    }

    /**
     * Zeitraum einer Ansicht (monat, woche, tag) um $datum; ein leeres oder unlesbares Datum meint $heute.
     *
     * @return array{von:DateTimeImmutable, bis:DateTimeImmutable, datum:DateTimeImmutable, titel:string, zurueck:string, weiter:string}
     */
    public static function ansichtZeitraum(string $ansicht, ?string $datum, ?string $heute = null): array
    {
        $tag = self::datum($datum) ?? new DateTimeImmutable($heute ?? 'today');
        $montag = static fn(DateTimeImmutable $t): DateTimeImmutable => $t->modify('-' . ((int)$t->format('N') - 1) . ' days');
        $monat = static fn(DateTimeImmutable $t): string => self::MONATE[(int)$t->format('n') - 1];
        if ($ansicht === 'tag') {
            [$von, $bis, $zurueck, $weiter] = [$tag, $tag->modify('+1 day'), $tag->modify('-1 day'), $tag->modify('+1 day')];
            $titel = self::WOCHENTAGE[(int)$tag->format('N') - 1] . ', ' . $tag->format('j') . '. ' . $monat($tag) . ' ' . $tag->format('Y');
        } elseif ($ansicht === 'woche') {
            $von = $montag($tag);
            [$bis, $zurueck, $weiter] = [$von->modify('+7 days'), $von->modify('-7 days'), $von->modify('+7 days')];
            $ende = $von->modify('+6 days');
            $titel = $von->format('j') . '.' . ($von->format('n') !== $ende->format('n') ? ' ' . $monat($von) : '') . ' bis ' . $ende->format('j') . '. ' . $monat($ende) . ' ' . $ende->format('Y');
        } else {
            $erster = $tag->modify('first day of this month');
            $letzter = $tag->modify('last day of this month');
            [$von, $bis] = [$montag($erster), $montag($letzter)->modify('+7 days')];
            [$zurueck, $weiter] = [$erster->modify('-1 month'), $erster->modify('+1 month')];
            $titel = $monat($erster) . ' ' . $erster->format('Y');
        }
        return ['von' => $von, 'bis' => $bis, 'datum' => $tag, 'titel' => $titel, 'zurueck' => $zurueck->format('Y-m-d'), 'weiter' => $weiter->format('Y-m-d')];
    }

    /** Ob ein Vorkommen den Tag (00:00) berührt. */
    public static function amTag(array $v, DateTimeImmutable $tag): bool
    {
        return $v['start'] < $tag->modify('+1 day') && ($v['ende'] > $tag || $v['start'] >= $tag);
    }

    /**
     * Ein Tag im Stundenraster: Ganztägiges oben, der Rest als Blöcke in Minuten ab 00:00. Blöcke, die sich überschneiden,
     * teilen sich die Breite in Spalten.
     *
     * @return array{ganztags:list<array>, bloecke:list<array{v:array, von:int, bis:int, spalte:int, spalten:int}>}
     */
    public static function raster(array $vorkommen, DateTimeImmutable $tag): array
    {
        $morgen = $tag->modify('+1 day');
        $minute = static fn(DateTimeImmutable $z): int => (int)$z->format('H') * 60 + (int)$z->format('i');
        $ganztags = $bloecke = [];
        foreach ($vorkommen as $v) {
            if (!self::amTag($v, $tag)) {
                continue;
            }
            if ((int)$v['ganztags'] === 1 || ($v['start'] <= $tag && $v['ende'] >= $morgen)) {
                $ganztags[] = $v;
                continue;
            }
            // Mindestens 30 Minuten hoch, damit man den Block lesen und antippen kann
            $von = min($v['start'] < $tag ? 0 : $minute($v['start']), 1410);
            $bis = max($v['ende'] >= $morgen ? 1440 : $minute($v['ende']), $von + 30);
            $bloecke[] = ['v' => $v, 'von' => $von, 'bis' => $bis, 'spalte' => 0, 'spalten' => 1];
        }
        usort($bloecke, static fn(array $a, array $b): int => [$a['von'], $a['bis']] <=> [$b['von'], $b['bis']]);
        $gruppe = $enden = [];
        $abschliessen = static function () use (&$bloecke, &$gruppe, &$enden): void {
            foreach ($gruppe as $i) {
                $bloecke[$i]['spalten'] = count($enden);
            }
            $gruppe = $enden = [];
        };
        foreach ($bloecke as $i => $b) {
            if ($enden !== [] && $b['von'] >= max($enden)) {
                $abschliessen();
            }
            for ($s = 0; isset($enden[$s]) && $enden[$s] > $b['von']; $s++) {
            }
            $enden[$s] = $b['bis'];
            $bloecke[$i]['spalte'] = $s;
            $gruppe[] = $i;
        }
        $abschliessen();
        return ['ganztags' => $ganztags, 'bloecke' => $bloecke];
    }

    /** Ein Datum JJJJ-MM-TT zwischen 2000 und 2099, sonst null. */
    public static function datum(?string $wert): ?DateTimeImmutable
    {
        $d = $wert !== null && preg_match('/^20\d\d-\d\d-\d\d$/D', $wert) ? DateTimeImmutable::createFromFormat('!Y-m-d', $wert) : false;
        return $d !== false && $d->format('Y-m-d') === $wert ? $d : null;
    }

    private function aenderbar(int $id): array
    {
        $t = $this->laden($id);
        if (!$this->darfAendern($t)) {
            throw new EingabeFehler('Diesen Termin kannst du nicht ändern. Das kann, wer ihn angelegt hat, oder ein Administrator.');
        }
        return $t;
    }

    /** Geprüfte Spaltenwerte (unverschlüsselt). */
    private function pruefen(array $d): array
    {
        $text = static fn(string $k): string => is_string($d[$k] ?? null) ? trim(str_replace("\r\n", "\n", $d[$k])) : '';
        // Titel und Ort sind einzeilig (Mailbetreff, iCal)
        $zeile = static fn(string $k): string => trim((string)preg_replace('/\s+/u', ' ', $text($k)));
        $titel = $zeile('titel');
        if ($titel === '' || mb_strlen($titel) > self::MAX_TITEL) {
            throw new EingabeFehler('Bitte einen Titel mit höchstens ' . self::MAX_TITEL . ' Zeichen angeben.');
        }
        $ganztags = !empty($d['ganztags']);
        $zeitpunkt = static function (string $datum, string $zeit) use ($ganztags): DateTimeImmutable {
            $tag = self::datum($datum) ?? throw new EingabeFehler('Bitte ein gültiges Datum angeben.');
            if ($ganztags) {
                return $tag;
            }
            if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/D', $zeit, $m)) {
                throw new EingabeFehler('Bitte eine Uhrzeit angeben oder „ganztägig“ wählen.');
            }
            return $tag->setTime((int)$m[1], (int)$m[2]);
        };
        $start = $zeitpunkt($text('beginn_datum'), $text('beginn_zeit'));
        $ende = $zeitpunkt($text('ende_datum') ?: $text('beginn_datum'), $text('ende_zeit') ?: $text('beginn_zeit'));
        if ($ganztags) {
            $ende = $ende->modify('+1 day');
        }
        if ($ende < $start || ($ganztags && $ende <= $start)) {
            throw new EingabeFehler('Das Ende liegt vor dem Beginn.');
        }
        if ($start->diff($ende)->days > 366) {
            throw new EingabeFehler('Ein Termin kann höchstens ein Jahr dauern; das Ende liegt zu spät.');
        }
        $serie = $text('serie');
        if (!isset(self::SERIEN[$serie])) {
            throw new EingabeFehler('Unbekannte Wiederholung.');
        }
        // Länger als der Abstand hieße: die Vorkommen überlappen und füllen den Kalender
        $hoechstens = ['taeglich' => 1, 'woechentlich' => 7, 'zweiwoechentlich' => 14, 'monatlich' => 28, 'jaehrlich' => 365][$serie] ?? null;
        if ($hoechstens !== null && $ende > $start->modify("+$hoechstens days")) {
            throw new EingabeFehler('Bei dieser Wiederholung darf ein Termin höchstens ' . $hoechstens . ($hoechstens === 1 ? ' Tag' : ' Tage')
                . ' dauern. Soll die Wiederholung an einem bestimmten Tag enden, trage ihn bei „Wiederholen bis“ ein.');
        }
        $serieBis = null;
        if ($serie !== '' && $text('serie_bis') !== '') {
            $serieBis = self::datum($text('serie_bis'));
            if ($serieBis === null || $serieBis < $start->setTime(0, 0)) {
                throw new EingabeFehler('Das Ende der Wiederholung liegt vor dem Beginn oder ist kein Datum.');
            }
            $serieBis = $serieBis->format('Y-m-d');
        }
        $erinnerung = $text('erinnerung');
        if (!isset(self::ERINNERUNGEN[$erinnerung])) {
            throw new EingabeFehler('Unbekannte Erinnerung.');
        }
        $kontakt = (int)($d['kontakt_id'] ?? 0) ?: null;
        if ($kontakt !== null) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_kontakte WHERE id = ? AND org_id = ?');
            $stmt->execute([$kontakt, $this->orgId]);
            if ((int)$stmt->fetchColumn() === 0) {
                throw new EingabeFehler('Diesen Kontakt gibt es nicht (mehr).');
            }
        }
        return [
            'start_am' => $start->format('Y-m-d H:i:s'), 'ende_am' => $ende->format('Y-m-d H:i:s'), 'ganztags' => (int)$ganztags,
            'serie' => $serie, 'serie_bis' => $serieBis, 'erinnerung' => $ganztags && $erinnerung === '1h' ? '1t' : $erinnerung, 'kontakt_id' => $kontakt,
            'titel' => $titel, 'ort' => mb_substr($zeile('ort'), 0, self::MAX_TITEL), 'notiz' => mb_substr($text('notiz'), 0, self::MAX_NOTIZ),
        ];
    }
}
