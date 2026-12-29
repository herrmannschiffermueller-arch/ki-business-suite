<?php
declare(strict_types=1);

/**
 * Einkauf, operativ: Eingangsrechnungen von Lieferanten. Beleg erfassen (Rechnungstext auslesen: KI über EinkaufAgent oder
 * regelbasiert mit auslesen()), prüfen (Dublette, Abweichung vom Angebot der Anfrage, ungewöhnlich hoher Betrag, Fälligkeit,
 * Skonto), freigeben, bezahlen und – mit EÜR – als Ausgabe in die FIBU buchen.
 */
final class Eingangsrechnungen
{
    /** Länge der IBAN je Land (SEPA-Raum), damit der folgende BIC nicht mitgelesen wird. */
    private const IBAN_LAENGEN = ['AT' => 20, 'BE' => 16, 'BG' => 22, 'CH' => 21, 'CY' => 28, 'CZ' => 24, 'DE' => 22, 'DK' => 18, 'EE' => 20, 'ES' => 24, 'FI' => 18,
        'FR' => 27, 'GB' => 22, 'GR' => 27, 'HR' => 21, 'HU' => 28, 'IE' => 22, 'IS' => 26, 'IT' => 27, 'LI' => 21, 'LT' => 20, 'LU' => 20, 'LV' => 21, 'MT' => 31,
        'NL' => 18, 'NO' => 15, 'PL' => 28, 'PT' => 25, 'RO' => 24, 'SE' => 24, 'SI' => 19, 'SK' => 24];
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
        // Auf „IBAN“ folgt oft gleich der BIC: von hinten kürzen, bis die Prüfziffer stimmt
        if (preg_match_all('/IBAN\s*[:]?\s*([A-Z]{2}\d{2}(?:[ \t]?[A-Z0-9]){11,40})/i', $text, $treffer)) {
            foreach ($treffer[1] as $kandidat) {
                $iban = strtoupper((string)preg_replace('/\s+/', '', $kandidat));
                // Bekannte Länder haben eine feste Länge; sonst könnte ein längeres Stück zufällig die Prüfziffer erfüllen
                $laenge = self::IBAN_LAENGEN[substr($iban, 0, 2)] ?? null;
                for ($n = $laenge ?? min(34, strlen($iban)); $n >= ($laenge ?? 15); $n--) {
                    if (strlen($iban) >= $n && Organisationen::ibanGueltig(substr($iban, 0, $n))) {
                        $e['iban'] = substr($iban, 0, $n);
                        break 2;
                    }
                }
            }
        }
        return $e;
    }

    /** IBAN ohne Leerzeichen in Großbuchstaben; leer ist erlaubt, eine falsche Prüfziffer nicht. */
    public static function ibanBereinigen(string $iban): string
    {
        $iban = strtoupper((string)preg_replace('/\s+/', '', $iban));
        if ($iban !== '' && !Organisationen::ibanGueltig($iban)) {
            throw new EingabeFehler('Die IBAN ist nicht gültig. Bitte prüfen.');
        }
        return $iban;
    }

    /** Eine ausgelesene IBAN, sofern sie gültig ist und nicht die eigene (die steht z. B. beim Lastschrifteinzug auf Rechnungen), sonst ''. */
    public function fremdeIban(string $iban): string
    {
        $iban = strtoupper((string)preg_replace('/\s+/', '', $iban));
        $eigene = (string)((new Organisationen($this->pdo))->nachId($this->orgId)['iban'] ?? '');
        return Organisationen::ibanGueltig($iban) && $iban !== strtoupper((string)preg_replace('/\s+/', '', $eigene)) ? $iban : '';
    }

    // ---------- Speichern ----------

    /**
     * Beträge aus den Eingaben: Ist eines der Felder je Steuersatz (netto_19, brutto_19, netto_7, brutto_7, netto_0) gefüllt,
     * gelten diese, sonst netto, ust_satz und brutto. Jede Zeile wird gegen ihren Satz geprüft; zusätzlich eingetippte
     * Einzelbeträge müssen zur Summe der Zeilen passen, damit nie unbemerkt etwas wegfällt.
     * @return array{0:int, 1:int, 2:int, 3:?string} Netto, Satz (bei mehreren der mit dem größten Netto), Brutto, Spalte steuer
     */
    private function betraege(array $d): array
    {
        $wert = fn(string $feld): ?int => trim((string)($d[$feld] ?? '')) !== '' ? Geld::parse((string)$d[$feld]) : null;
        $zeile = function (int $satz, ?int $netto, ?int $brutto): array {
            $netto ??= (int)round($brutto / (1 + $satz / 100));
            $brutto ??= (int)round($netto * (1 + $satz / 100));
            if ($netto <= 0 || $brutto <= 0) {
                throw new EingabeFehler("Die Beträge müssen größer als 0 ({$satz} %) sein.");
            }
            if (abs((int)round($netto * (1 + $satz / 100)) - $brutto) > 2) {
                throw new EingabeFehler("Netto und Brutto passen nicht zu {$satz} % Umsatzsteuer – bitte die Beträge prüfen.");
            }
            return [$satz, $netto, $brutto - $netto];
        };
        $zeilen = [];
        foreach ([19, 7, 0] as $s) {
            [$netto, $brutto] = [$wert("netto_$s"), $s > 0 ? $wert("brutto_$s") : null];
            if ($netto !== null || $brutto !== null) {
                $zeilen[] = $zeile($s, $netto, $brutto);
            }
        }
        $mitZeilen = $zeilen !== [];
        if (!$mitZeilen) {
            $satz = (int)($d['ust_satz'] ?? 19);
            if (!in_array($satz, self::STEUERSAETZE, true)) {
                throw new EingabeFehler('Der Steuersatz muss 0, 7 oder 19 % sein.');
            }
            [$netto, $brutto] = [$wert('netto'), $wert('brutto')];
            if ($netto === null && $brutto === null) {
                throw new EingabeFehler('Bitte den Netto- oder Bruttobetrag angeben.');
            }
            $zeilen[] = $zeile($satz, $netto, $brutto);
        }
        $haupt = $zeilen[0];
        foreach ($zeilen as $z) {
            if ($z[1] > $haupt[1]) {
                $haupt = $z;
            }
        }
        $netto = array_sum(array_column($zeilen, 1));
        $brutto = $netto + array_sum(array_column($zeilen, 2));
        foreach ($mitZeilen ? ['Netto' => $netto, 'Brutto' => $brutto] : [] as $name => $summe) {
            $einzeln = $wert(strtolower($name));
            if ($einzeln !== null && abs($einzeln - $summe) > 2) {
                throw new EingabeFehler("Oben steht {$name} " . Geld::format($einzeln) . ' €, die Zeilen je Steuersatz ergeben ' . Geld::format($summe)
                    . ' € – bitte eine der beiden Gruppen leeren.');
            }
        }
        return [$netto, $haupt[0], $brutto, count($zeilen) > 1 ? json_encode($zeilen) : null];
    }

    /** Steuerzeilen einer gespeicherten Rechnung; bei nur einem Satz genau eine. @return list<array{0:int, 1:int, 2:int}> [Satz, Netto, Steuer] in Cent */
    public static function steuerzeilen(array $r): array
    {
        return ($r['steuer'] ?? null) !== null
            ? json_decode((string)$r['steuer'], true, flags: JSON_THROW_ON_ERROR)
            : [[(int)$r['ust_satz'], (int)$r['netto_cent'], (int)$r['brutto_cent'] - (int)$r['netto_cent']]];
    }

    /**
     * Verteilt den gezahlten Betrag auf die Sätze: Brutto je Satz, bei Skonto anteilig gekürzt, der Rundungsrest auf die
     * größte Zeile. Die Summe ist genau $betrag; Anteile von 0 entfallen, denn sie lassen sich nicht buchen.
     * @param list<array{0:int, 1:int, 2:int}> $zeilen wie steuerzeilen() @return list<array{0:int, 1:int}> [Satz, Brutto] in Cent
     */
    public static function aufteilen(array $zeilen, int $betrag): array
    {
        if (count($zeilen) === 1) {
            return [[(int)$zeilen[0][0], $betrag]];
        }
        $brutto = array_map(fn($z) => $z[1] + $z[2], $zeilen);
        $summe = array_sum($brutto);
        $anteile = array_map(fn($b) => (int)round($b * $betrag / $summe), $brutto);
        $anteile[array_search(max($brutto), $brutto, true)] += $betrag - array_sum($anteile);
        $teile = [];
        foreach ($zeilen as $i => $z) {
            if ($anteile[$i] !== 0) {
                $teile[] = [(int)$z[0], $anteile[$i]];
            }
        }
        return $teile;
    }

    /**
     * Ein Text, der wie ein verschlüsselter Wert beginnt, bliebe beim Speichern unverschlüsselt und ließe sich nie mehr
     * lesen (Tresor). Texte von Fremden bekommen deshalb ein Leerzeichen in das Kennzeichen.
     */
    public static function ohnePraefix(string $text): string
    {
        return (string)preg_replace('/^([\s\x00\x0B]*)' . preg_quote(Tresor::PRAEFIX, '/') . '/', '$1kbs1 :', $text);
    }

    /** Prüft die Eingaben und gibt die Werte für die Datenbank zurück. */
    private function werte(array $d): array
    {
        (new Lieferanten($this->pdo, $this->orgId))->lieferant((int)($d['kontakt_id'] ?? 0)) ?? throw new EingabeFehler('Bitte einen Lieferanten wählen.');
        $nummer = self::ohnePraefix(trim((string)($d['rechnungsnummer'] ?? '')));
        if (mb_strlen($nummer) > 60) {
            throw new EingabeFehler('Die Rechnungsnummer des Lieferanten darf höchstens 60 Zeichen lang sein.');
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
        [$netto, $satz, $brutto, $steuer] = $this->betraege($d);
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
        $text = fn(string $feld, int $zeichen): string => mb_substr(self::ohnePraefix(trim((string)($d[$feld] ?? ''))), 0, $zeichen);
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_eingangsrechnungen', [
            // Zusätzlich nach Bytes: verschlüsselt (Base64) passen in die TEXT-Spalte nur rund 49.000 Bytes
            'rechnungsnummer' => $nummer, 'rohtext' => mb_strcut($text('rohtext', 20000), 0, 45000, 'UTF-8'), 'notiz' => $text('notiz', 2000)]);
        return [(int)$d['kontakt_id'], $angebot > 0 ? $angebot : null, $bestellung > 0 ? $bestellung : null, $w['rechnungsnummer'], $rdatum, $faellig, $netto, $satz, $brutto, $steuer, $skProzent, $skTage, $w['rohtext'], $w['notiz']];
    }

    /** Nächste eigene Nummer ER-00001-Jahr; je Organisation und Jahr fortlaufend, gelöschte Nummern werden nicht neu vergeben. */
    public static function naechsteNummer(PDO $pdo, int $orgId, int $jahr): string
    {
        return sprintf('ER-%05d-%d', Zaehler::naechste($pdo, $orgId, 'eingangsrechnung', $jahr), $jahr);
    }

    /** Legt eine Rechnung an ($id = null, vergibt dabei die ER-Nummer mit dem Jahr des Rechnungsdatums) oder ändert sie; die ER-Nummer bleibt. */
    public function speichern(?int $id, array $d): int
    {
        $w = $this->werte($d);
        // Nur setzen, wenn der Aufrufer das Feld kennt: andere Wege lassen die IBAN stehen
        $iban = array_key_exists('iban', $d) ? self::ibanBereinigen((string)$d['iban']) : null;
        $ibanSetzen = function (int $rechnung) use ($iban): void {
            if ($iban !== null) {
                $this->pdo->prepare('UPDATE kbs_einkauf_eingangsrechnungen SET iban = ? WHERE id = ? AND org_id = ?')
                    ->execute([Tresor::zu($this->orgId, $iban), $rechnung, $this->orgId]);
            }
        };
        if ($id === null) {
            return $this->transaktion(function () use ($w, $ibanSetzen): int {
                $nummer = self::naechsteNummer($this->pdo, $this->orgId, (int)substr($w[4], 0, 4));
                $this->pdo->prepare('INSERT INTO kbs_einkauf_eingangsrechnungen (org_id, er_nummer, kontakt_id, angebot_id, bestellung_id, rechnungsnummer, datum, faellig, netto_cent, ust_satz, brutto_cent, steuer, skonto_prozent, skonto_tage, rohtext, notiz)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$this->orgId, $nummer, ...$w]);
                $neu = (int)$this->pdo->lastInsertId();
                $ibanSetzen($neu);
                return $neu;
            });
        }
        return $this->transaktion(function () use ($id, $w, $ibanSetzen): int {
            if ($this->gesperrt($id)['status'] === 'bezahlt') {
                throw new EingabeFehler('Eine bezahlte Rechnung lässt sich nicht mehr ändern.');
            }
            $this->ohneUeberweisung($id);
            // Nach einer Änderung muss die Rechnung neu geprüft werden
            $this->pdo->prepare("UPDATE kbs_einkauf_eingangsrechnungen SET kontakt_id = ?, angebot_id = ?, bestellung_id = ?, rechnungsnummer = ?, datum = ?, faellig = ?, netto_cent = ?, ust_satz = ?, brutto_cent = ?, steuer = ?,
                skonto_prozent = ?, skonto_tage = ?, rohtext = ?, notiz = ?, status = 'erfasst' WHERE id = ? AND org_id = ?")->execute([...$w, $id, $this->orgId]);
            $ibanSetzen($id);
            return $id;
        });
    }

    /**
     * Führt $f in einer Transaktion aus; läuft schon eine, gehört sie dem Aufrufer und bleibt offen.
     */
    private function transaktion(callable $f): mixed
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
            throw $e;
        }
    }

    /**
     * Sperrt die Rechnung bis zum Ende der Transaktion und gibt ihren jetzt gültigen Stand zurück. Wer etwas ändert oder
     * bezahlt, entscheidet nur auf dieser Zeile: Ein vorher gelesener Stand kann durch eine gleichzeitige Anfrage überholt sein.
     * Die Sperre kommt vor jedem anderen Lesen, sonst sähen spätere Abfragen der Transaktion noch den alten Stand.
     */
    public function gesperrt(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_einkauf_eingangsrechnungen WHERE id = ? AND org_id = ? FOR UPDATE');
        $stmt->execute([$id, $this->orgId]);
        $zeile = $stmt->fetch() ?: throw new EingabeFehler('Rechnung nicht gefunden.');
        $mitLieferant = $this->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        return array_merge($mitLieferant, $zeile);
    }

    /** Solange eine Überweisung vorbereitet oder ausgeführt ist, bleiben die Angaben der Rechnung, wie sie überwiesen werden. */
    private function ohneUeberweisung(int $id): void
    {
        if ((new Ueberweisungen($this->pdo, $this->orgId))->fuerRechnung($id) !== null) {
            throw new EingabeFehler('Zu dieser Rechnung gibt es eine Überweisung. Bitte unter „Überweisungen“ erst bestätigen oder verwerfen.');
        }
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
        $this->transaktion(function () use ($id): void {
            if ($this->gesperrt($id)['status'] === 'bezahlt') {
                throw new EingabeFehler('Eine bezahlte Rechnung lässt sich nicht löschen.');
            }
            $this->ohneUeberweisung($id);
            // Dateien der Rechnung (hochgeladene PDFs und Bilder) liegen auf der Platte und verschwinden nicht mit der Zeile
            $dateien = new EingangsrechnungDateien($this->pdo, $this->orgId);
            foreach ($dateien->liste($id) as $d) {
                $dateien->loeschen($d['id']);
            }
            $this->pdo->prepare('DELETE FROM kbs_einkauf_eingangsrechnungen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        });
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
        $nummer = Tresor::normal((string)$r['rechnungsnummer']);
        if ($nummer === '') {
            $befunde[] = ['stufe' => 'info', 'text' => 'Ohne Rechnungsnummer des Lieferanten: Ob die Rechnung schon erfasst ist, lässt sich nur an Betrag und Datum erkennen.'];
        }
        foreach ($nummer !== '' ? $andere : [] as $x) {
            if (Tresor::normal((string)$x['rechnungsnummer']) === $nummer) {
                $befunde[] = ['stufe' => 'fehler', 'text' => 'Dublette: Diese Rechnungsnummer ist bei diesem Lieferanten schon erfasst (vom ' . date('d.m.Y', strtotime($x['datum'])) . ').'];
                break;
            }
        }
        foreach ($andere as $x) {
            if ((int)$x['brutto_cent'] === (int)$r['brutto_cent'] && $x['datum'] === $r['datum'] && !str_starts_with($befunde[0]['text'] ?? '', 'Dublette')) {
                $befunde[] = ['stufe' => 'warnung', 'text' => 'Möglicherweise doppelt: gleicher Betrag und gleiches Datum wie Rechnung ' . $x['er_nummer'] . ($x['rechnungsnummer'] !== '' ? ' (Lieferant: ' . $x['rechnungsnummer'] . ')' : '') . '.'];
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
        if (!in_array($status, ['erfasst', 'geprueft', 'freigegeben'], true)) {
            throw new EingabeFehler('Unbekannter Status.');
        }
        $this->transaktion(function () use ($id, $status): void {
            $r = $this->gesperrt($id);
            $this->ohneUeberweisung($id);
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
        });
    }

    /**
     * Zahlung erfassen. Gezahlt wird der Rechnungsbetrag abzüglich Skonto, wenn die Skontofrist eingehalten ist.
     * Normalerweise nur für freigegebene Rechnungen; $direkt (Knopf „Rechnung bezahlt“) gilt selbst als Freigabe,
     * eine Dublette bleibt aber gesperrt. In die FIBU gebucht wird mit EÜR ($euer mit Konto und Kategorie) oder mit
     * doppelter Buchführung ($doppik = ['aufwand' => Kontonummer, 'geld' => Kontonummer]: Aufwand an Bank oder Kasse).
     * Bei mehreren Steuersätzen wird die Vorsteuer je Satz gebucht: in der EÜR eine Buchung je Satz (euer_buchung_id ist
     * die erste, Belegnummern ER-…, ER-…-2), in der doppelten Buchführung eine Buchung mit je einer Aufwandszeile; Kleinunternehmer buchen eine Summe.
     * @return int Gezahlter Betrag in Cent
     */
    public function bezahlen(int $id, string $datum, ?int $kontoId = null, ?int $kategorieId = null, bool $euer = false, bool $direkt = false, ?array $doppik = null): int
    {
        $dt = DateTime::createFromFormat('Y-m-d', $datum);
        if ($dt === false || $dt->format('Y-m-d') !== $datum) {
            throw new EingabeFehler('Bitte ein gültiges Zahlungsdatum angeben.');
        }
        return $this->transaktion(function () use ($id, $datum, $kontoId, $kategorieId, $euer, $direkt, $doppik): int {
            $r = $this->gesperrt($id); // zugleich Schutz gegen doppelt abgeschickte Formulare
            $this->ohneUeberweisung($id);
            if ($r['status'] === 'bezahlt') {
                throw new EingabeFehler('Die Rechnung ist schon bezahlt.');
            }
            if ($r['status'] !== 'freigegeben') {
                if (!$direkt) {
                    throw new EingabeFehler('Bezahlt werden kann nur eine freigegebene Rechnung.');
                }
                foreach ($this->pruefung($id) as $b) {
                    if ($b['stufe'] === 'fehler') {
                        throw new EingabeFehler('Nicht möglich: ' . $b['text']);
                    }
                }
            }
            $betrag = (int)$r['brutto_cent'] - self::skonto($r, $datum);
            [$buchung, $dpBuchung] = $this->zahlungBuchen($r, $datum, $betrag, $euer && $kontoId !== null && $kategorieId !== null ? [$kontoId, $kategorieId] : null, $doppik);
            $this->pdo->prepare("UPDATE kbs_einkauf_eingangsrechnungen SET status = 'bezahlt', bezahlt_am = ?, bezahlt_cent = ?, euer_buchung_id = ?, dp_buchung_id = ? WHERE id = ? AND org_id = ?")
                ->execute([$datum, $betrag, $buchung, $dpBuchung, $id, $this->orgId]);

            return $betrag;
        });
    }

    /**
     * Legt die FIBU-Buchung(en) zu einer Zahlung an. $euer = [Konto, Kategorie] oder $doppik = ['aufwand', 'geld']; ohne beides
     * entsteht keine Buchung. @return array{0:?int, 1:?int} id der EÜR- bzw. Doppik-Buchung
     */
    private function zahlungBuchen(array $r, string $datum, int $betrag, ?array $euer, ?array $doppik): array
    {
        $text = mb_substr('Eingangsrechnung ' . ($r['rechnungsnummer'] !== '' ? $r['rechnungsnummer'] : $r['er_nummer']) . ' ' . $r['firmenname'], 0, 255);
        $ku = $this->pdo->prepare('SELECT kleinunternehmer FROM kbs_organisationen WHERE id = ?');
        $ku->execute([$this->orgId]);
        $kleinunternehmer = (int)$ku->fetchColumn() === 1;
        $teile = $kleinunternehmer ? [[0, $betrag]] : self::aufteilen(self::steuerzeilen($r), $betrag);

        $buchung = $dpBuchung = null;
        if ($euer !== null) {
            [$kontoId, $kategorieId] = $euer;
            $fibu = new Euer($this->pdo, $this->orgId);
            foreach ($teile as [$satz, $anteil]) {
                // Teilbuchungen unterscheiden: der Satz steht am Ende, auch wenn der Text dafür gekürzt werden muss
                $zusatz = count($teile) > 1 ? " ($satz %)" : '';
                $neu = $fibu->buchen(['datum' => $datum, 'typ' => 'ausgabe', 'konto_id' => $kontoId, 'kategorie_id' => $kategorieId,
                    'text' => mb_substr($text, 0, 255 - mb_strlen($zusatz)) . $zusatz, 'brutto' => $anteil, 'ust_satz' => $satz], $kleinunternehmer, null, $r['er_nummer']);
                $buchung ??= $neu;
            }
        } elseif ($doppik !== null) {
            $dpBuchung = $this->doppikBuchen($datum, $text, $teile, (string)($doppik['aufwand'] ?? ''), (string)($doppik['geld'] ?? ''), $r['er_nummer']);
        }
        return [$buchung, $dpBuchung];
    }

    /** Vermerkt die Zahlung, ohne zu buchen (bestätigte Überweisung). */
    public function markieren(int $id, string $datum, int $betragCent): void
    {
        $this->transaktion(function () use ($id, $datum, $betragCent): void {
            if ($this->gesperrt($id)['status'] === 'bezahlt') {
                throw new EingabeFehler('Die Rechnung ist schon bezahlt.');
            }
            $this->pdo->prepare("UPDATE kbs_einkauf_eingangsrechnungen SET status = 'bezahlt', bezahlt_am = ?, bezahlt_cent = ? WHERE id = ? AND org_id = ?")
                ->execute([$datum, $betragCent, $id, $this->orgId]);
        });
    }

    /** Holt die FIBU-Buchung zu einer schon als bezahlt vermerkten Rechnung nach. @param array $konten ['konto','kategorie'] oder ['aufwand','geld'] */
    public function buchenBezahlte(int $id, array $konten): void
    {
        $this->transaktion(function () use ($id, $konten): void {
            $r = $this->gesperrt($id);
            if ($r['status'] !== 'bezahlt' || $r['euer_buchung_id'] !== null || $r['dp_buchung_id'] !== null) {
                throw new EingabeFehler('Zu dieser Rechnung ist keine Buchung offen.');
            }
            $euer = !empty($konten['konto']) && !empty($konten['kategorie']) ? [(int)$konten['konto'], (int)$konten['kategorie']] : null;
            $doppik = !empty($konten['aufwand']) && !empty($konten['geld']) ? $konten : null;
            if ($euer === null && $doppik === null) {
                throw new EingabeFehler('Bitte Konto und Kategorie für die Buchung wählen.');
            }
            [$buchung, $dpBuchung] = $this->zahlungBuchen($r, (string)$r['bezahlt_am'], (int)$r['bezahlt_cent'], $euer, $doppik);
            $this->pdo->prepare('UPDATE kbs_einkauf_eingangsrechnungen SET euer_buchung_id = ?, dp_buchung_id = ? WHERE id = ? AND org_id = ?')
                ->execute([$buchung, $dpBuchung, $id, $this->orgId]);
        });
    }

    /** Aufwandskonten und Bank-/Kassenkonten für die Zahlungsbuchung in der doppelten Buchführung. @return array{aufwand:list<array>, geld:list<array>} */
    public function zahlungsKonten(): array
    {
        [$von, $bis] = Kontenrahmen::liquide(Kontenrahmen::fuerOrgId($this->pdo, $this->orgId));
        $aus = ['aufwand' => [], 'geld' => []];
        foreach ((new DpKonten($this->pdo, $this->orgId))->liste('', true) as $k) {
            if ($k['ust_schluessel'] !== null) {
                continue;
            }
            if ($k['art'] === 'aufwand') {
                $aus['aufwand'][] = $k;
            } elseif ($k['nummer'] >= $von && $k['nummer'] <= $bis) {
                $aus['geld'][] = $k;
            }
        }
        return $aus;
    }

    /** Ein Buchungssatz: je Steuersatz eine Aufwandszeile, gegen eine Geldzeile. @param list<array{0:int, 1:int}> $teile wie aufteilen() */
    private function doppikBuchen(string $datum, string $text, array $teile, string $aufwand, string $geld, ?string $beleg): int
    {
        $konten = $this->zahlungsKonten();
        if (!in_array($aufwand, array_column($konten['aufwand'], 'nummer'), true)) {
            throw new EingabeFehler('Bitte ein Aufwandskonto wählen.');
        }
        if (!in_array($geld, array_column($konten['geld'], 'nummer'), true)) {
            throw new EingabeFehler('Bitte ein Bank- oder Kassenkonto wählen.');
        }
        $zeilen = array_map(fn($t) => ['konto' => $aufwand, 'soll' => $t[1], 'ust' => $t[0] > 0 ? 'vst' . $t[0] : null], $teile);
        $zeilen[] = ['konto' => $geld, 'haben' => array_sum(array_column($teile, 1))];
        return (new DpBuchungen($this->pdo, $this->orgId))->buchen($datum, $text, $zeilen, null, $beleg);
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
