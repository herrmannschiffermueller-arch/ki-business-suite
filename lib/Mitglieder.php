<?php
declare(strict_types=1);

/**
 * Mitgliederverwaltung für Vereine (App „Mitglieder“, Teil des Pakets „Vereinsverwaltung“).
 * Je Mitglied: Mitgliedsnummer, Person, Anschrift, Mitgliedsart, Eintritt/Austritt, Beitrag mit Turnus und Zahlart (SEPA).
 * Personenbezogene Spalten und der Beitrag sind verschlüsselt (Tresor); Suchen, Sortieren und Summieren in PHP.
 */
final class Mitglieder
{
    public const FELDER = [
        'anrede' => 20, 'vorname' => 80, 'nachname' => 80, 'email' => 190, 'telefon' => 40,
        'strasse' => 150, 'plz' => 10, 'ort' => 100, 'iban' => 34, 'mandat' => 35,
    ];
    public const ANREDEN = ['', 'Frau', 'Herr', 'Divers'];
    public const ARTEN = ['aktiv' => 'Aktives Mitglied', 'passiv' => 'Passives Mitglied', 'jugend' => 'Jugendmitglied',
        'ehren' => 'Ehrenmitglied', 'foerder' => 'Fördermitglied'];
    /** Turnus => [Bezeichnung, Zahlungen pro Jahr] */
    public const TURNUS = ['monatlich' => ['monatlich', 12], 'vierteljaehrlich' => ['vierteljährlich', 4],
        'halbjaehrlich' => ['halbjährlich', 2], 'jaehrlich' => ['jährlich', 1]];
    public const ZAHLARTEN = ['ueberweisung' => 'Überweisung', 'lastschrift' => 'SEPA-Lastschrift', 'bar' => 'Bar'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    public static function name(array $m): string
    {
        return trim($m['vorname'] . ' ' . $m['nachname']);
    }

    /** Ist das Mitglied am Stichtag (Standard heute) ausgetreten? */
    public static function ausgetreten(array $m, ?string $stichtag = null): bool
    {
        return !empty($m['austritt']) && (string)$m['austritt'] <= ($stichtag ?? date('Y-m-d'));
    }

    /** Beitrag hochgerechnet auf ein Jahr in Cent. */
    public static function jahresbeitrag(array $m): int
    {
        return (int)$m['beitrag'] * (self::TURNUS[$m['turnus']][1] ?? 1);
    }

    /**
     * Mitglieder der Organisation; $status: '' alle, 'aktuell' (nicht ausgetreten), 'ausgetreten'; $art: Schlüssel aus ARTEN.
     */
    public function liste(string $suche = '', string $status = 'aktuell', string $art = ''): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_mitglieder WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $treffer = array_filter($stmt->fetchAll(), function (array $m) use ($suche, $status, $art): bool {
            if ($status === 'aktuell' && self::ausgetreten($m)) {
                return false;
            }
            if ($status === 'ausgetreten' && !self::ausgetreten($m)) {
                return false;
            }
            if ($art !== '' && $m['art'] !== $art) {
                return false;
            }
            return Tresor::passt($suche, $m['nummer'], $m['vorname'], $m['nachname'], self::name($m), $m['email'], $m['ort']);
        });
        return Tresor::sortieren(array_values($treffer), fn($m) => $m['nachname'] . ' ' . $m['vorname'] . ' ' . $m['nummer']);
    }

    /**
     * Standardbeiträge je Mitgliedsart (Einstellungen → Mitgliedsbeiträge): Art => [beitrag (Cent je Zahlung), turnus].
     * Arten ohne Eintrag fehlen. Werden bei neuen Mitgliedern vorgeschlagen bzw. eingesetzt, wenn kein Beitrag angegeben ist.
     * @return array<string, array{beitrag:int, turnus:string}>
     */
    public function standardBeitraege(): array
    {
        $stmt = $this->pdo->prepare('SELECT art, beitrag, turnus FROM kbs_mitglieder_beitraege WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $aus = [];
        foreach ($stmt->fetchAll() as $z) {
            if (isset(self::ARTEN[$z['art']])) {
                $aus[$z['art']] = ['beitrag' => (int)$z['beitrag'], 'turnus' => (string)$z['turnus']];
            }
        }
        return array_intersect_key(array_merge(self::ARTEN, $aus), $aus);
    }

    /**
     * Speichert die Standardbeiträge: $beitraege = Art => Betrag als Text („12,50“, leer = kein Standard), $turnusse = Art => Turnus.
     * Prüft erst alle Arten, dann wird gespeichert (alles oder nichts). Wirft EingabeFehler.
     */
    public function standardBeitraegeSpeichern(array $beitraege, array $turnusse): void
    {
        $neu = [];
        foreach (self::ARTEN as $art => $name) {
            $text = trim((string)($beitraege[$art] ?? ''));
            $turnus = (string)($turnusse[$art] ?? 'jaehrlich');
            if (!isset(self::TURNUS[$turnus])) {
                throw new EingabeFehler("Unbekannter Turnus bei „{$name}“.");
            }
            if ($text === '') {
                continue;
            }
            try {
                $cent = Geld::parse($text);
            } catch (EingabeFehler) {
                throw new EingabeFehler("„{$text}“ ist bei „{$name}“ kein gültiger Betrag (Beispiel: 12,50).");
            }
            if ($cent < 0 || $cent > 99999999) {
                throw new EingabeFehler("Der Beitrag bei „{$name}“ muss zwischen 0 und 999.999,99 € liegen.");
            }
            $neu[$art] = [$cent, $turnus];
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM kbs_mitglieder_beitraege WHERE org_id = ?')->execute([$this->orgId]);
            $ins = $this->pdo->prepare('INSERT INTO kbs_mitglieder_beitraege (org_id, art, beitrag, turnus) VALUES (?, ?, ?, ?)');
            foreach ($neu as $art => [$cent, $turnus]) {
                $ins->execute([$this->orgId, $art, $cent, $turnus]);
            }
            $this->pdo->commit();
        } catch (Throwable $ex) {
            $this->pdo->rollBack();
            throw $ex;
        }
    }

    /** Ohne angegebenen Beitrag: Standardbeitrag und -turnus der Mitgliedsart einsetzen (für neue Mitglieder und den Import). */
    public function mitStandardbeitrag(array $d): array
    {
        $std = $this->standardBeitraege()[(string)($d['art'] ?? 'aktiv')] ?? null;
        if ($std !== null && trim((string)($d['beitrag'] ?? '')) === '') {
            $d['beitrag'] = Geld::format($std['beitrag']);
            $d['turnus'] = $std['turnus'];
        }
        return $d;
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_mitglieder WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Nächste freie Mitgliedsnummer: größte Zahl + 1 (Nummern mit Buchstaben zählen nicht mit). */
    public function naechsteNummer(): string
    {
        $stmt = $this->pdo->prepare('SELECT nummer FROM kbs_mitglieder WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $max = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $n) {
            if (ctype_digit((string)$n)) {
                $max = max($max, (int)$n);
            }
        }
        return (string)($max + 1);
    }

    /** Datum aus „TT.MM.JJJJ“ oder „JJJJ-MM-TT“ als JJJJ-MM-TT; leer = null. */
    private static function datum(string $wert, string $bezeichnung): ?string
    {
        $wert = trim($wert);
        if ($wert === '') {
            return null;
        }
        foreach (['Y-m-d', 'd.m.Y', 'j.n.Y'] as $format) {
            $d = DateTimeImmutable::createFromFormat('!' . $format, $wert);
            if ($d !== false && $d->format($format) === $wert) {
                return $d->format('Y-m-d');
            }
        }
        throw new EingabeFehler("Bitte {$bezeichnung} als Datum angeben, z. B. 01.03.2024.");
    }

    /**
     * Prüft und bereinigt die Angaben eines Mitglieds (ohne Datenbank): Felder, Datumsangaben (JJJJ-MM-TT), Art, Turnus,
     * Zahlart, Beitrag in Cent, Mitgliedsnummer (leer erlaubt). Wirft EingabeFehler. Auch für den CSV-Import.
     * @return array<string, string|int|null>
     */
    public static function werte(array $d): array
    {
        $w = [];
        foreach (self::FELDER as $feld => $max) {
            $wert = trim((string)($d[$feld] ?? ''));
            if (mb_strlen($wert) > $max) {
                throw new EingabeFehler("Das Feld „{$feld}“ ist zu lang (höchstens {$max} Zeichen).");
            }
            $w[$feld] = $wert;
        }
        if ($w['nachname'] === '') {
            throw new EingabeFehler('Bitte einen Nachnamen angeben.');
        }
        if (!in_array($w['anrede'], self::ANREDEN, true)) {
            $w['anrede'] = '';
        }
        if ($w['email'] !== '' && !filter_var($w['email'], FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Die E-Mail-Adresse ist ungültig.');
        }
        $w['iban'] = strtoupper((string)preg_replace('/\s+/', '', $w['iban']));
        if ($w['iban'] !== '' && !preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $w['iban'])) {
            throw new EingabeFehler('Die IBAN ist ungültig.');
        }
        $geburt = self::datum((string)($d['geburtsdatum'] ?? ''), 'das Geburtsdatum');
        $w['geburtsdatum'] = $geburt !== null ? date('d.m.Y', (int)strtotime($geburt)) : '';
        $eintritt = self::datum((string)($d['eintritt'] ?? ''), 'den Eintritt');
        $austritt = self::datum((string)($d['austritt'] ?? ''), 'den Austritt');
        if ($eintritt !== null && $austritt !== null && $austritt < $eintritt) {
            throw new EingabeFehler('Der Austritt kann nicht vor dem Eintritt liegen.');
        }
        $art = (string)($d['art'] ?? 'aktiv');
        $turnus = (string)($d['turnus'] ?? 'jaehrlich');
        $zahlart = (string)($d['zahlart'] ?? 'ueberweisung');
        if (!isset(self::ARTEN[$art]) || !isset(self::TURNUS[$turnus]) || !isset(self::ZAHLARTEN[$zahlart])) {
            throw new EingabeFehler('Unbekannte Mitgliedsart, Turnus oder Zahlart.');
        }
        if ($zahlart === 'lastschrift' && ($w['iban'] === '' || $w['mandat'] === '')) {
            throw new EingabeFehler('Für die SEPA-Lastschrift bitte IBAN und Mandatsreferenz angeben.');
        }
        $beitragText = trim((string)($d['beitrag'] ?? ''));
        $beitrag = $beitragText === '' ? 0 : Geld::parse($beitragText);
        if ($beitrag < 0 || $beitrag > 99999999) {
            throw new EingabeFehler('Der Beitrag muss zwischen 0 und 999.999,99 € liegen.');
        }
        $nummer = trim((string)($d['nummer'] ?? ''));
        if ($nummer !== '' && (mb_strlen($nummer) > 20 || !preg_match('/^[\p{L}\p{N}\-\/._]+$/u', $nummer))) {
            throw new EingabeFehler('Die Mitgliedsnummer darf höchstens 20 Zeichen haben (Buchstaben, Ziffern, - / . _).');
        }
        return $w + ['beitrag' => $beitrag, 'notiz' => mb_substr(trim((string)($d['notiz'] ?? '')), 0, 5000), 'nummer' => $nummer,
            'art' => $art, 'turnus' => $turnus, 'zahlart' => $zahlart, 'eintritt' => $eintritt, 'austritt' => $austritt];
    }

    /** Ist die Mitgliedsnummer schon vergeben (außer an $ohneId)? */
    public function nummerVergeben(string $nummer, int $ohneId = 0): bool
    {
        $stmt = $this->pdo->prepare('SELECT id FROM kbs_mitglieder WHERE org_id = ? AND nummer = ? AND id <> ?');
        $stmt->execute([$this->orgId, $nummer, $ohneId]);
        return $stmt->fetchColumn() !== false;
    }

    public function speichern(?int $id, array $d): int
    {
        $alt = $id !== null ? ($this->nachId($id) ?? throw new EingabeFehler('Mitglied nicht gefunden.')) : null;
        $v = self::werte($alt === null ? $this->mitStandardbeitrag($d) : $d);
        $nummer = $v['nummer'] !== '' ? (string)$v['nummer'] : ($alt['nummer'] ?? $this->naechsteNummer());
        if ($this->nummerVergeben($nummer, $id ?? 0)) {
            throw new EingabeFehler("Die Mitgliedsnummer „{$nummer}“ ist schon vergeben.");
        }
        $w = array_intersect_key($v, self::FELDER + ['geburtsdatum' => 1, 'notiz' => 1]);
        $w['beitrag'] = (string)$v['beitrag'];
        $w = Tresor::werteZu($this->orgId, 'kbs_mitglieder', $w);
        $w += ['nummer' => $nummer, 'art' => $v['art'], 'turnus' => $v['turnus'], 'zahlart' => $v['zahlart'], 'eintritt' => $v['eintritt'], 'austritt' => $v['austritt']];

        if ($alt === null) {
            $spalten = array_keys($w);
            $this->pdo->prepare('INSERT INTO kbs_mitglieder (org_id, ' . implode(', ', $spalten) . ') VALUES (?, ' . implode(', ', array_fill(0, count($spalten), '?')) . ')')
                ->execute([$this->orgId, ...array_values($w)]);
            return (int)$this->pdo->lastInsertId();
        }
        $setze = implode(', ', array_map(fn($s) => "$s = ?", array_keys($w)));
        $this->pdo->prepare("UPDATE kbs_mitglieder SET $setze WHERE id = ? AND org_id = ?")->execute([...array_values($w), $id, $this->orgId]);
        return (int)$id;
    }

    public function loeschen(int $id): void
    {
        $this->nachId($id) ?? throw new EingabeFehler('Mitglied nicht gefunden.');
        $this->pdo->prepare('DELETE FROM kbs_mitglieder WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /**
     * Kennzahlen der aktuellen (nicht ausgetretenen) Mitglieder: Anzahl gesamt und je Art, Beiträge pro Jahr, Lastschriften.
     * @return array{anzahl:int, je_art:array<string,int>, beitraege_jahr:int, lastschrift:int, ausgetreten:int}
     */
    public function kennzahlen(): array
    {
        $alle = $this->liste('', '');
        $z = ['anzahl' => 0, 'je_art' => array_fill_keys(array_keys(self::ARTEN), 0), 'beitraege_jahr' => 0, 'lastschrift' => 0, 'ausgetreten' => 0];
        foreach ($alle as $m) {
            if (self::ausgetreten($m)) {
                $z['ausgetreten']++;
                continue;
            }
            $z['anzahl']++;
            $z['je_art'][$m['art']]++;
            $z['beitraege_jahr'] += self::jahresbeitrag($m);
            $z['lastschrift'] += $m['zahlart'] === 'lastschrift' ? 1 : 0;
        }
        return $z;
    }

    /** CSV (Semikolon, UTF-8 mit BOM) der Mitglieder aus liste(). */
    public static function csv(array $liste): string
    {
        $h = fopen('php://temp', 'r+');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, ['Mitgliedsnummer', 'Anrede', 'Vorname', 'Nachname', 'Geburtsdatum', 'E-Mail', 'Telefon', 'Straße', 'PLZ', 'Ort',
            'Mitgliedsart', 'Eintritt', 'Austritt', 'Beitrag', 'Turnus', 'Beitrag pro Jahr', 'Zahlart', 'IBAN', 'Mandatsreferenz'], ';', '"', '');
        // Formel-Einschleusung verhindern: Werte, die mit = + - @ beginnen, bekommen ein Hochkomma
        $zelle = fn($wert) => is_string($wert) && preg_match('/^[=+\-@]/', $wert) ? "'" . $wert : $wert;
        foreach ($liste as $m) {
            fputcsv($h, array_map($zelle, [$m['nummer'], $m['anrede'], $m['vorname'], $m['nachname'], $m['geburtsdatum'], $m['email'], $m['telefon'],
                $m['strasse'], $m['plz'], $m['ort'], self::ARTEN[$m['art']] ?? $m['art'],
                $m['eintritt'] ? date('d.m.Y', (int)strtotime((string)$m['eintritt'])) : '', $m['austritt'] ? date('d.m.Y', (int)strtotime((string)$m['austritt'])) : '',
                Geld::format((int)$m['beitrag']), self::TURNUS[$m['turnus']][0] ?? '', Geld::format(self::jahresbeitrag($m)),
                self::ZAHLARTEN[$m['zahlart']] ?? '', $m['iban'], $m['mandat']]), ';', '"', '');
        }
        rewind($h);
        $csv = (string)stream_get_contents($h);
        fclose($h);
        return $csv;
    }
}
