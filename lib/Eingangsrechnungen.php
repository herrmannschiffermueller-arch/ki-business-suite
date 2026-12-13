<?php
declare(strict_types=1);

/**
 * Einkauf, operativ: Eingangsrechnungen von Lieferanten. Beleg erfassen (Rechnungstext auslesen: KI über EinkaufAgent oder
 * regelbasiert mit auslesen()), prüfen (Dublette, Abweichung vom Angebot der Anfrage, ungewöhnlich hoher Betrag, Fälligkeit,
 * Skonto), freigeben, bezahlen und – mit EÜR – als Ausgabe in die FIBU buchen.
 */
final class Eingangsrechnungen
{
    public const STATUS = ['erfasst' => 'Erfasst', 'geprueft' => 'Geprüft', 'freigegeben' => 'Freigegeben', 'bezahlt' => 'Bezahlt'];
    public const STEUERSAETZE = [0, 7, 19];
    /** Zulässige Abweichung der Rechnung vom Angebot in Prozent. */
    public const TOLERANZ_ANGEBOT = 2.0;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    // ---------- Auslesen ----------

    /**
     * Liest Rechnungsnummer, Daten, Beträge, Steuersatz, Zahlungsziel und Skonto per Textmuster aus dem Rechnungstext.
     * Gefunden wird nur, was eindeutig dasteht; alles andere bleibt leer. @return array<string,string> Formularwerte
     */
    public static function auslesen(string $text): array
    {
        $e = [];
        $datum = fn(string $t) => preg_match('/(\d{1,2})\.(\d{1,2})\.(\d{4})/', $t, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])
            ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : '';
        if (preg_match('/(?:Rechnungs(?:nummer|nr\.?)|Rechnung\s*(?:Nr\.?|Nummer))\s*[:#]?\s*([A-Za-z0-9][A-Za-z0-9\-\/\.]{2,30})/iu', $text, $m)) {
            $e['rechnungsnummer'] = rtrim($m[1], '.');
        }
        if (preg_match('/Rechnungsdatum\s*[:]?\s*([0-9.]{8,10})/iu', $text, $m) && $datum($m[1]) !== '') {
            $e['datum'] = $datum($m[1]);
        }
        if (preg_match('/(?:fällig(?:\s+am)?|zahlbar\s+bis)\s*[:]?\s*([0-9.]{8,10})/iu', $text, $m) && $datum($m[1]) !== '') {
            $e['faellig'] = $datum($m[1]);
        }
        $betrag = fn(string $muster) => preg_match($muster, $text, $m) ? $m[1] : '';
        $netto = $betrag('/(?:Netto(?:betrag|summe)?|Zwischensumme)\s*[:]?\s*€?\s*([\d\.]+,\d{2})/iu');
        $brutto = $betrag('/(?:Brutto(?:betrag)?|Gesamtbetrag|Rechnungsbetrag|Endbetrag)\s*[:]?\s*€?\s*([\d\.]+,\d{2})/iu');
        if ($netto !== '') {
            $e['netto'] = $netto;
        }
        if ($brutto !== '') {
            $e['brutto'] = $brutto;
        }
        if (preg_match('/(\d{1,2})\s*%\s*(?:MwSt|USt|Umsatzsteuer)|(?:MwSt|USt|Umsatzsteuer)[^\d\n]{0,12}(\d{1,2})\s*%/iu', $text, $m)) {
            $satz = (int)($m[1] !== '' ? $m[1] : ($m[2] ?? 0));
            if (in_array($satz, self::STEUERSAETZE, true)) {
                $e['ust_satz'] = (string)$satz;
            }
        }
        if (preg_match('/(\d{1,2}(?:,\d)?)\s*%\s*Skonto[^\d]{0,40}(\d{1,3})\s*Tage/iu', $text, $m)) {
            $e['skonto_prozent'] = $m[1];
            $e['skonto_tage'] = $m[2];
        }
        if (!isset($e['faellig']) && isset($e['datum']) && preg_match('/(?:Zahlungsziel\s*[:]?\s*(\d{1,3})\s*Tage|(\d{1,3})\s*Tage\s*(?:rein\s*)?netto)/iu', $text, $m)) {
            $tage = (int)($m[1] !== '' ? $m[1] : $m[2]);
            $e['faellig'] = (new DateTimeImmutable($e['datum']))->modify("+{$tage} days")->format('Y-m-d');
        }
        return $e;
    }

    // ---------- Speichern ----------

    /** Prüft die Eingaben und gibt die Werte für die Datenbank zurück. */
    private function werte(array $d): array
    {
        (new Lieferanten($this->pdo, $this->orgId))->lieferant((int)($d['kontakt_id'] ?? 0)) ?? throw new EingabeFehler('Bitte einen Lieferanten wählen.');
        $nummer = trim((string)($d['rechnungsnummer'] ?? ''));
        if ($nummer === '' || mb_strlen($nummer) > 60) {
            throw new EingabeFehler('Bitte die Rechnungsnummer angeben (höchstens 60 Zeichen).');
        }
        $datum = fn(string $feld, string $name, bool $pflicht): ?string => (function () use ($d, $feld, $name, $pflicht) {
            $w = trim((string)($d[$feld] ?? ''));
            if ($w === '') {
                return $pflicht ? throw new EingabeFehler("Bitte {$name} angeben.") : null;
            }
            $dt = DateTime::createFromFormat('Y-m-d', $w);
            return $dt !== false && $dt->format('Y-m-d') === $w ? $w : throw new EingabeFehler("{$name} ist kein gültiges Datum.");
        })();
        $rdatum = $datum('datum', 'das Rechnungsdatum', true);
        $faellig = $datum('faellig', 'das Fälligkeitsdatum', false);
        $satz = (int)($d['ust_satz'] ?? 19);
        if (!in_array($satz, self::STEUERSAETZE, true)) {
            throw new EingabeFehler('Der Steuersatz muss 0, 7 oder 19 % sein.');
        }
        $netto = trim((string)($d['netto'] ?? '')) !== '' ? Geld::parse((string)$d['netto']) : null;
        $brutto = trim((string)($d['brutto'] ?? '')) !== '' ? Geld::parse((string)$d['brutto']) : null;
        if ($netto === null && $brutto === null) {
            throw new EingabeFehler('Bitte den Netto- oder Bruttobetrag angeben.');
        }
        $netto ??= (int)round($brutto / (1 + $satz / 100));
        $brutto ??= (int)round($netto * (1 + $satz / 100));
        if ($netto <= 0 || $brutto <= 0) {
            throw new EingabeFehler('Die Beträge müssen größer als 0 sein.');
        }
        if (abs((int)round($netto * (1 + $satz / 100)) - $brutto) > 2) {
            throw new EingabeFehler("Netto und Brutto passen nicht zu {$satz} % Umsatzsteuer – bitte die Beträge prüfen.");
        }
        $skProzent = str_replace(',', '.', trim((string)($d['skonto_prozent'] ?? '')));
        $skProzent = $skProzent === '' ? 0.0 : (is_numeric($skProzent) && (float)$skProzent >= 0 && (float)$skProzent <= 10 ? round((float)$skProzent, 1) : throw new EingabeFehler('Skonto in Prozent von 0 bis 10 angeben.'));
        $skTage = trim((string)($d['skonto_tage'] ?? '')) === '' ? 0 : (ctype_digit(trim((string)$d['skonto_tage'])) && (int)$d['skonto_tage'] <= 365 ? (int)$d['skonto_tage'] : throw new EingabeFehler('Skontotage von 0 bis 365 angeben.'));
        $angebot = (int)($d['angebot_id'] ?? 0);
        if ($angebot > 0 && (new Anfragen($this->pdo, $this->orgId))->angebot($angebot) === null) {
            throw new EingabeFehler('Das gewählte Angebot gibt es nicht.');
        }
        $bestellung = (int)($d['bestellung_id'] ?? 0);
        if ($bestellung > 0) {
            $b = (new Bestellungen($this->pdo, $this->orgId))->nachId($bestellung);
            if ($b === null || (int)$b['kontakt_id'] !== (int)$d['kontakt_id']) {
                throw new EingabeFehler('Die gewählte Bestellung gibt es bei diesem Lieferanten nicht.');
            }
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_eingangsrechnungen', [
            'rechnungsnummer' => $nummer, 'rohtext' => mb_substr(trim((string)($d['rohtext'] ?? '')), 0, 20000), 'notiz' => mb_substr(trim((string)($d['notiz'] ?? '')), 0, 2000)]);
        return [(int)$d['kontakt_id'], $angebot > 0 ? $angebot : null, $bestellung > 0 ? $bestellung : null, $w['rechnungsnummer'], $rdatum, $faellig, $netto, $satz, $brutto, $skProzent, $skTage, $w['rohtext'], $w['notiz']];
    }

    public function speichern(?int $id, array $d): int
    {
        $w = $this->werte($d);
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO kbs_einkauf_eingangsrechnungen (org_id, kontakt_id, angebot_id, bestellung_id, rechnungsnummer, datum, faellig, netto_cent, ust_satz, brutto_cent, skonto_prozent, skonto_tage, rohtext, notiz)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$this->orgId, ...$w]);
            return (int)$this->pdo->lastInsertId();
        }
        $r = $this->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        if ($r['status'] === 'bezahlt') {
            throw new EingabeFehler('Eine bezahlte Rechnung lässt sich nicht mehr ändern.');
        }
        // Nach einer Änderung muss die Rechnung neu geprüft werden
        $this->pdo->prepare("UPDATE kbs_einkauf_eingangsrechnungen SET kontakt_id = ?, angebot_id = ?, bestellung_id = ?, rechnungsnummer = ?, datum = ?, faellig = ?, netto_cent = ?, ust_satz = ?, brutto_cent = ?,
            skonto_prozent = ?, skonto_tage = ?, rohtext = ?, notiz = ?, status = 'erfasst' WHERE id = ? AND org_id = ?")->execute([...$w, $id, $this->orgId]);
        return $id;
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT r.*, k.firmenname FROM kbs_einkauf_eingangsrechnungen r JOIN kbs_kontakte k ON k.id = r.kontakt_id AND k.org_id = r.org_id WHERE r.id = ? AND r.org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Alle Rechnungen (neueste zuerst), optional nach Status. */
    public function liste(string $status = ''): array
    {
        $stmt = $this->pdo->prepare('SELECT r.*, k.firmenname FROM kbs_einkauf_eingangsrechnungen r JOIN kbs_kontakte k ON k.id = r.kontakt_id AND k.org_id = r.org_id WHERE r.org_id = ?'
            . (isset(self::STATUS[$status]) ? ' AND r.status = ' . $this->pdo->quote($status) : '') . ' ORDER BY r.datum DESC, r.id DESC');
        $stmt->execute([$this->orgId]);
        return $stmt->fetchAll();
    }

    public function loeschen(int $id): void
    {
        $r = $this->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        if ($r['status'] === 'bezahlt') {
            throw new EingabeFehler('Eine bezahlte Rechnung lässt sich nicht löschen.');
        }
        // Dateien der Rechnung (hochgeladene PDFs und Bilder) liegen auf der Platte und verschwinden nicht mit der Zeile
        $dateien = new EingangsrechnungDateien($this->pdo, $this->orgId);
        foreach ($dateien->liste($id) as $d) {
            $dateien->loeschen($d['id']);
        }
        $this->pdo->prepare('DELETE FROM kbs_einkauf_eingangsrechnungen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        Archiv::quelleEntferntFallsAktiv($this->pdo, $this->orgId, 'eingangsrechnung', $id, null, 'Eingangsrechnung gelöscht');
    }

    // ---------- Prüfung ----------

    /** Skonto-Betrag in Cent bei Zahlung am Stichtag (0, wenn kein Skonto vereinbart oder die Skontofrist vorbei ist). */
    public static function skonto(array $r, string $stichtag): int
    {
        if ((float)$r['skonto_prozent'] <= 0 || (int)$r['skonto_tage'] <= 0) {
            return 0;
        }
        $bis = (new DateTimeImmutable((string)$r['datum']))->modify('+' . (int)$r['skonto_tage'] . ' days')->format('Y-m-d');
        return $stichtag <= $bis ? (int)round((int)$r['brutto_cent'] * (float)$r['skonto_prozent'] / 100) : 0;
    }

    /** Letzter Tag, an dem Skonto abgezogen werden darf, sonst null. */
    public static function skontoBis(array $r): ?string
    {
        return (float)$r['skonto_prozent'] > 0 && (int)$r['skonto_tage'] > 0 ? (new DateTimeImmutable((string)$r['datum']))->modify('+' . (int)$r['skonto_tage'] . ' days')->format('Y-m-d') : null;
    }

    /**
     * Prüfbefunde einer Rechnung: Stufe „fehler“ sperrt die Freigabe (Dublette), „warnung“ ist zu beachten, „info“ ist ein Hinweis.
     * @return list<array{stufe:string, text:string}>
     */
    public function pruefung(int $id, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $r = $this->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        $befunde = [];
        $andere = array_filter($this->liste(), fn($x) => (int)$x['id'] !== $id && (int)$x['kontakt_id'] === (int)$r['kontakt_id']);
        foreach ($andere as $x) {
            if (Tresor::normal((string)$x['rechnungsnummer']) === Tresor::normal((string)$r['rechnungsnummer'])) {
                $befunde[] = ['stufe' => 'fehler', 'text' => 'Dublette: Diese Rechnungsnummer ist bei diesem Lieferanten schon erfasst (vom ' . date('d.m.Y', strtotime($x['datum'])) . ').'];
                break;
            }
        }
        foreach ($andere as $x) {
            if ((int)$x['brutto_cent'] === (int)$r['brutto_cent'] && $x['datum'] === $r['datum'] && !str_starts_with($befunde[0]['text'] ?? '', 'Dublette')) {
                $befunde[] = ['stufe' => 'warnung', 'text' => 'Möglicherweise doppelt: gleicher Betrag und gleiches Datum wie Rechnung ' . $x['rechnungsnummer'] . '.'];
                break;
            }
        }
        if ($r['angebot_id'] !== null) {
            $g = (new Anfragen($this->pdo, $this->orgId))->angebot((int)$r['angebot_id']);
            if ($g !== null && $g['preis_cent'] !== null) {
                $abw = ((int)$r['netto_cent'] - (int)$g['preis_cent']) * 100 / (int)$g['preis_cent'];
                if (abs($abw) > self::TOLERANZ_ANGEBOT) {
                    $befunde[] = ['stufe' => 'warnung', 'text' => 'Abweichung vom Angebot: Netto ' . Geld::format((int)$r['netto_cent']) . ' € gegen ' . Geld::format((int)$g['preis_cent']) . ' € ('
                        . ($abw >= 0 ? '+' : '') . number_format($abw, 1, ',', '') . ' %). Rückfrage beim Lieferanten.'];
                } else {
                    $befunde[] = ['stufe' => 'info', 'text' => 'Passt zum Angebot (Abweichung ' . number_format($abw, 1, ',', '') . ' %).'];
                }
            }
        }
        if ($r['bestellung_id'] !== null) {
            foreach ((new Bestellungen($this->pdo, $this->orgId))->abgleich((int)$r['bestellung_id'])['befunde'] as $b) {
                $befunde[] = ['stufe' => $b['stufe'], 'text' => '3-Wege-Abgleich: ' . $b['text']];
            }
        }
        $fruehere = array_filter($andere, fn($x) => $x['datum'] < $r['datum']);
        if (count($fruehere) >= 3) {
            $schnitt = array_sum(array_column($fruehere, 'brutto_cent')) / count($fruehere);
            if ($schnitt > 0 && (int)$r['brutto_cent'] > 2 * $schnitt) {
                $befunde[] = ['stufe' => 'warnung', 'text' => 'Ungewöhnlich hoher Betrag: mehr als das Doppelte des Durchschnitts früherer Rechnungen dieses Lieferanten (' . Geld::format((int)round($schnitt)) . ' €).'];
            }
        }
        if ($r['status'] !== 'bezahlt') {
            if ($r['faellig'] !== null && $r['faellig'] < $heute) {
                $befunde[] = ['stufe' => 'warnung', 'text' => 'Überfällig seit ' . date('d.m.Y', strtotime($r['faellig'])) . '.'];
            }
            $sk = self::skonto($r, $heute);
            if ($sk > 0) {
                $befunde[] = ['stufe' => 'info', 'text' => 'Skonto möglich: ' . Geld::format($sk) . ' € sparen bei Zahlung bis ' . date('d.m.Y', strtotime((string)self::skontoBis($r))) . '.'];
            }
        }
        return $befunde;
    }

    // ---------- Freigabe und Zahlung ----------

    public function statusSetzen(int $id, string $status): void
    {
        $r = $this->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        if (!in_array($status, ['erfasst', 'geprueft', 'freigegeben'], true)) {
            throw new EingabeFehler('Unbekannter Status.');
        }
        if ($r['status'] === 'bezahlt') {
            throw new EingabeFehler('Eine bezahlte Rechnung lässt sich nicht mehr ändern.');
        }
        if ($status !== 'erfasst') {
            foreach ($this->pruefung($id) as $b) {
                if ($b['stufe'] === 'fehler') {
                    throw new EingabeFehler('Nicht möglich: ' . $b['text']);
                }
            }
        }
        if ($status === 'freigegeben' && $r['status'] === 'erfasst') {
            throw new EingabeFehler('Die Rechnung muss zuerst geprüft werden.');
        }
        $this->pdo->prepare('UPDATE kbs_einkauf_eingangsrechnungen SET status = ? WHERE id = ? AND org_id = ?')->execute([$status, $id, $this->orgId]);
    }

    /**
     * Zahlung erfassen (nur freigegebene Rechnungen). Gezahlt wird der Rechnungsbetrag abzüglich Skonto, wenn die Skontofrist
     * eingehalten ist. Mit EÜR und angegebenem Konto und Kategorie wird die Ausgabe in die FIBU gebucht.
     * @return int Gezahlter Betrag in Cent
     */
    public function bezahlen(int $id, string $datum, ?int $kontoId = null, ?int $kategorieId = null, bool $euer = false): int
    {
        $r = $this->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        if ($r['status'] !== 'freigegeben') {
            throw new EingabeFehler('Bezahlt werden kann nur eine freigegebene Rechnung.');
        }
        $dt = DateTime::createFromFormat('Y-m-d', $datum);
        if ($dt === false || $dt->format('Y-m-d') !== $datum) {
            throw new EingabeFehler('Bitte ein gültiges Zahlungsdatum angeben.');
        }
        $betrag = (int)$r['brutto_cent'] - self::skonto($r, $datum);
        $buchung = null;
        if ($euer && $kontoId !== null && $kategorieId !== null) {
            $buchung = (new Euer($this->pdo, $this->orgId))->buchen(['datum' => $datum, 'typ' => 'ausgabe', 'konto_id' => $kontoId, 'kategorie_id' => $kategorieId,
                'text' => mb_substr('Eingangsrechnung ' . $r['rechnungsnummer'] . ' ' . $r['firmenname'], 0, 255), 'brutto' => $betrag, 'ust_satz' => (int)$r['ust_satz']]);
        }
        $this->pdo->prepare("UPDATE kbs_einkauf_eingangsrechnungen SET status = 'bezahlt', bezahlt_am = ?, bezahlt_cent = ?, euer_buchung_id = ? WHERE id = ? AND org_id = ?")
            ->execute([$datum, $betrag, $buchung, $id, $this->orgId]);
        return $betrag;
    }

    /** Kennzahlen für die Übersicht: offene Summe, überfällige Anzahl, mögliches Skonto heute. */
    public function kennzahlen(?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $offen = $ueberfaellig = $skonto = $n = 0;
        foreach ($this->liste() as $r) {
            if ($r['status'] === 'bezahlt') {
                continue;
            }
            $n++;
            $offen += (int)$r['brutto_cent'];
            $ueberfaellig += $r['faellig'] !== null && $r['faellig'] < $heute ? 1 : 0;
            $skonto += self::skonto($r, $heute);
        }
        return ['offen_anzahl' => $n, 'offen_cent' => $offen, 'ueberfaellig' => $ueberfaellig, 'skonto_cent' => $skonto];
    }
}
