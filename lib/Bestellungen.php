<?php
declare(strict_types=1);

/**
 * Einkauf, operativ: Bestellwesen. Bestellung mit Positionen an einen Lieferanten (auch aus einem erhaltenen Angebot der
 * Anfragen), Freigabe nach Wertgrenze (über FREIGABEGRENZE_CENT netto nur durch eine zweite Person, Vier-Augen-Prinzip),
 * Bestellmail (KI über EinkaufAgent oder Vorlage), Wareneingang je Position mit Teillieferungen, Lieferverzug und
 * 3-Wege-Abgleich (Bestellung – Wareneingang – Eingangsrechnung).
 *
 * Ablauf: entwurf → (zur_freigabe →) freigegeben → bestellt → teilgeliefert → geliefert; storniert nur ohne Wareneingang.
 */
final class Bestellungen
{
    public const STATUS = ['entwurf' => 'Entwurf', 'zur_freigabe' => 'Zur Freigabe', 'freigegeben' => 'Freigegeben', 'bestellt' => 'Bestellt',
        'teilgeliefert' => 'Teilgeliefert', 'geliefert' => 'Geliefert', 'storniert' => 'Storniert'];
    /** In diesen Ständen geht eine Mail an den Lieferanten (Bestellung oder Lieferverzug). */
    public const MAIL_STATUS = ['freigegeben', 'bestellt', 'teilgeliefert'];
    /** Bestellungen über diesem Nettowert (Cent) braucht eine zweite Person zur Freigabe. */
    public const FREIGABEGRENZE_CENT = 500000;
    /** Zulässige Abweichung der Rechnung vom Wert der gelieferten Ware in Prozent. */
    public const TOLERANZ_RECHNUNG = 2.0;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    // ---------- Hilfen ----------

    /** Menge aus Eingabe („1,5“, „12“) als Zahl mit höchstens drei Nachkommastellen. */
    public static function menge(string $text): float
    {
        $t = trim($text);
        if (str_contains($t, ',')) {
            $t = str_replace(',', '.', str_replace('.', '', $t));
        } elseif (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $t)) {
            $t = str_replace('.', '', $t);
        }
        if (!preg_match('/^\d+(?:\.\d{1,3})?$/', $t) || (float)$t <= 0 || (float)$t > 999999) {
            throw new EingabeFehler('„' . trim($text) . '“ ist keine gültige Menge (größer als 0, z. B. 12 oder 2,5).');
        }
        return round((float)$t, 3);
    }

    /** Zeilenwert in Cent: Menge mal Einzelpreis. */
    public static function zeilenwert(float $menge, int $preisCent): int
    {
        return (int)round($menge * $preisCent);
    }

    // ---------- Anlegen und Ändern ----------

    /**
     * Neue Bestellung (Entwurf) oder Änderung eines Entwurfs. $d: kontakt_id, liefertermin, bemerkung, angebot_id und
     * positionen = Liste aus bezeichnung, menge, einheit, preis (Netto je Einheit, z. B. „12,50“); leere Zeilen werden übergangen.
     */
    public function speichern(?int $id, array $d, ?int $benutzerId = null): int
    {
        (new Lieferanten($this->pdo, $this->orgId))->lieferant((int)($d['kontakt_id'] ?? 0)) ?? throw new EingabeFehler('Bitte einen Lieferanten wählen.');
        $termin = trim((string)($d['liefertermin'] ?? ''));
        if ($termin !== '') {
            $dt = DateTime::createFromFormat('Y-m-d', $termin);
            if ($dt === false || $dt->format('Y-m-d') !== $termin) {
                throw new EingabeFehler('Der Liefertermin ist kein gültiges Datum.');
            }
        }
        $angebot = (int)($d['angebot_id'] ?? 0);
        if ($angebot > 0 && (new Anfragen($this->pdo, $this->orgId))->angebot($angebot) === null) {
            throw new EingabeFehler('Das gewählte Angebot gibt es nicht.');
        }
        $zeilen = [];
        foreach ((array)($d['positionen'] ?? []) as $p) {
            $bez = trim((string)($p['bezeichnung'] ?? ''));
            if ($bez === '' && trim((string)($p['menge'] ?? '')) === '' && trim((string)($p['preis'] ?? '')) === '') {
                continue;
            }
            if ($bez === '' || mb_strlen($bez) > 200) {
                throw new EingabeFehler('Jede Position braucht eine Bezeichnung (höchstens 200 Zeichen).');
            }
            $preis = Geld::parse((string)($p['preis'] ?? ''));
            if ($preis <= 0) {
                throw new EingabeFehler("Der Preis der Position „{$bez}“ muss größer als 0 sein.");
            }
            $zeilen[] = [$bez, self::menge((string)($p['menge'] ?? '')), mb_substr(trim((string)($p['einheit'] ?? '')) ?: 'Stk', 0, 12), $preis];
        }
        if ($zeilen === []) {
            throw new EingabeFehler('Bitte mindestens eine Position erfassen.');
        }
        if (count($zeilen) > 100) {
            throw new EingabeFehler('Eine Bestellung kann höchstens 100 Positionen haben.');
        }
        $bem = Tresor::werteZu($this->orgId, 'kbs_einkauf_bestellungen', ['bemerkung' => mb_substr(trim((string)($d['bemerkung'] ?? '')), 0, 2000)]);
        $this->pdo->beginTransaction();
        try {
            if ($id === null) {
                $jahr = (int)date('Y');
                $nummer = sprintf('BE-%04d-%d', Zaehler::naechste($this->pdo, $this->orgId, 'bestellung', $jahr), $jahr);
                $this->pdo->prepare('INSERT INTO kbs_einkauf_bestellungen (org_id, kontakt_id, angebot_id, nummer, datum, liefertermin, erstellt_von, bemerkung) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$this->orgId, (int)$d['kontakt_id'], $angebot > 0 ? $angebot : null, $nummer, date('Y-m-d'), $termin !== '' ? $termin : null, $benutzerId, $bem['bemerkung']]);
                $id = (int)$this->pdo->lastInsertId();
            } else {
                $b = $this->nachId($id) ?? throw new EingabeFehler('Bestellung nicht gefunden.');
                if ($b['status'] !== 'entwurf') {
                    throw new EingabeFehler('Nur ein Entwurf lässt sich ändern.');
                }
                $this->pdo->prepare('UPDATE kbs_einkauf_bestellungen SET kontakt_id = ?, angebot_id = ?, liefertermin = ?, bemerkung = ? WHERE id = ? AND org_id = ?')
                    ->execute([(int)$d['kontakt_id'], $angebot > 0 ? $angebot : null, $termin !== '' ? $termin : null, $bem['bemerkung'], $id, $this->orgId]);
                $this->pdo->prepare('DELETE FROM kbs_einkauf_bestellpositionen WHERE bestellung_id = ? AND org_id = ?')->execute([$id, $this->orgId]);
            }
            $ins = $this->pdo->prepare('INSERT INTO kbs_einkauf_bestellpositionen (org_id, bestellung_id, pos, bezeichnung, menge, einheit, preis_cent) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($zeilen as $i => [$bez, $menge, $einheit, $preis]) {
                $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_bestellpositionen', ['bezeichnung' => $bez]);
                $ins->execute([$this->orgId, $id, $i + 1, $w['bezeichnung'], $menge, $einheit, $preis]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    /** Bestellung (Entwurf) aus einem erhaltenen Angebot der Anfragen: eine Position mit dem Angebotspreis. */
    public function ausAngebot(int $angebotId, ?int $benutzerId = null): int
    {
        $anf = new Anfragen($this->pdo, $this->orgId);
        $g = $anf->angebot($angebotId) ?? throw new EingabeFehler('Angebot nicht gefunden.');
        if ($g['status'] !== 'angebot' || $g['preis_cent'] === null) {
            throw new EingabeFehler('Zu diesem Eintrag gibt es noch kein erfasstes Angebot.');
        }
        $a = $anf->nachId((int)$g['anfrage_id']);
        return $this->speichern(null, ['kontakt_id' => $g['kontakt_id'], 'angebot_id' => $angebotId,
            'positionen' => [['bezeichnung' => (string)$a['titel'], 'menge' => '1', 'einheit' => 'Pos.', 'preis' => Geld::format((int)$g['preis_cent'])]],
            'liefertermin' => date('Y-m-d', strtotime('+' . (int)$g['lieferzeit_tage'] . ' days'))], $benutzerId);
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT b.*, k.firmenname, k.email, k.anrede, k.kontaktperson FROM kbs_einkauf_bestellungen b JOIN kbs_kontakte k ON k.id = b.kontakt_id AND k.org_id = b.org_id WHERE b.id = ? AND b.org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Positionen mit bestellter, gelieferter und offener Menge sowie Zeilenwert. */
    public function positionen(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT p.*, COALESCE((SELECT SUM(w.menge) FROM kbs_einkauf_wareneingaenge w WHERE w.position_id = p.id), 0) AS geliefert
            FROM kbs_einkauf_bestellpositionen p WHERE p.bestellung_id = ? AND p.org_id = ? ORDER BY p.pos');
        $stmt->execute([$id, $this->orgId]);
        $liste = [];
        foreach ($stmt->fetchAll() as $p) {
            $menge = (float)$p['menge'];
            $geliefert = (float)$p['geliefert'];
            $liste[] = $p + ['offen' => max(0.0, round($menge - $geliefert, 3)), 'wert' => self::zeilenwert($menge, (int)$p['preis_cent']),
                'geliefert_wert' => self::zeilenwert($geliefert, (int)$p['preis_cent'])];
        }
        return $liste;
    }

    /** Nettowert der Bestellung in Cent. */
    public function summe(int $id): int
    {
        return array_sum(array_column($this->positionen($id), 'wert'));
    }

    public function wareneingaenge(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT w.*, p.pos, p.bezeichnung, p.einheit FROM kbs_einkauf_wareneingaenge w JOIN kbs_einkauf_bestellpositionen p ON p.id = w.position_id
            WHERE w.bestellung_id = ? AND w.org_id = ? ORDER BY w.datum DESC, w.id DESC');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetchAll();
    }

    /** Alle Bestellungen (neueste zuerst) mit Nettowert und Verzugstagen, optional nach Status. */
    public function liste(string $status = '', ?string $heute = null): array
    {
        $stmt = $this->pdo->prepare('SELECT b.*, k.firmenname FROM kbs_einkauf_bestellungen b JOIN kbs_kontakte k ON k.id = b.kontakt_id AND k.org_id = b.org_id WHERE b.org_id = ?'
            . (isset(self::STATUS[$status]) ? ' AND b.status = ' . $this->pdo->quote($status) : '') . ' ORDER BY b.id DESC');
        $stmt->execute([$this->orgId]);
        $liste = [];
        foreach ($stmt->fetchAll() as $b) {
            $liste[] = $b + ['summe' => $this->summe((int)$b['id']), 'verzug' => self::verzug($b, $heute)];
        }
        return $liste;
    }

    /** Tage Lieferverzug (bestellt oder teilgeliefert, Liefertermin vorbei), sonst 0. */
    public static function verzug(array $b, ?string $heute = null): int
    {
        $heute ??= date('Y-m-d');
        if (!in_array($b['status'], ['bestellt', 'teilgeliefert'], true) || $b['liefertermin'] === null || $b['liefertermin'] >= $heute) {
            return 0;
        }
        return (int)(new DateTimeImmutable((string)$b['liefertermin']))->diff(new DateTimeImmutable($heute))->format('%a');
    }

    // ---------- Freigabe und Bestellung ----------

    private function hole(int $id, array $erlaubt, string $meldung): array
    {
        $b = $this->nachId($id) ?? throw new EingabeFehler('Bestellung nicht gefunden.');
        if (!in_array($b['status'], $erlaubt, true)) {
            throw new EingabeFehler($meldung);
        }
        return $b;
    }

    private function setzen(int $id, string $status, array $extra = []): void
    {
        $set = 'status = ?' . implode('', array_map(fn($k) => ", $k = ?", array_keys($extra)));
        $this->pdo->prepare("UPDATE kbs_einkauf_bestellungen SET $set WHERE id = ? AND org_id = ?")->execute([$status, ...array_values($extra), $id, $this->orgId]);
    }

    /** Entwurf abschicken: bis zur Wertgrenze direkt freigegeben, darüber „zur Freigabe“. Gibt den neuen Status zurück. */
    public function anfordern(int $id): string
    {
        $this->hole($id, ['entwurf'], 'Nur ein Entwurf lässt sich zur Freigabe geben.');
        $neu = $this->summe($id) > self::FREIGABEGRENZE_CENT ? 'zur_freigabe' : 'freigegeben';
        $this->setzen($id, $neu, $neu === 'freigegeben' ? ['freigegeben_von' => null] : []);
        return $neu;
    }

    /**
     * Freigabe einer Bestellung über der Wertgrenze. Vier-Augen-Prinzip: nicht durch die Person, die sie erstellt hat –
     * außer die Organisation hat nur einen Benutzer.
     */
    public function freigeben(int $id, int $benutzerId): void
    {
        $b = $this->hole($id, ['zur_freigabe'], 'Diese Bestellung wartet nicht auf Freigabe.');
        if ((int)$b['erstellt_von'] === $benutzerId) {
            $n = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_benutzer WHERE org_id = ?');
            $n->execute([$this->orgId]);
            if ((int)$n->fetchColumn() > 1) {
                throw new EingabeFehler('Vier-Augen-Prinzip: Eine andere Person muss die Bestellung freigeben.');
            }
        }
        $this->setzen($id, 'freigegeben', ['freigegeben_von' => $benutzerId]);
    }

    public function zurueckweisen(int $id): void
    {
        $this->hole($id, ['zur_freigabe'], 'Diese Bestellung wartet nicht auf Freigabe.');
        $this->setzen($id, 'entwurf');
    }

    /** Als bestellt vermerken (die Mail wurde an den Lieferanten gesendet). */
    public function bestellt(int $id): void
    {
        $this->hole($id, ['freigegeben'], 'Bestellt werden kann nur eine freigegebene Bestellung.');
        $this->setzen($id, 'bestellt');
    }

    public function stornieren(int $id): void
    {
        $b = $this->hole($id, ['entwurf', 'zur_freigabe', 'freigegeben', 'bestellt', 'teilgeliefert', 'geliefert'], 'Diese Bestellung lässt sich nicht mehr stornieren.');
        if ($this->wareneingaenge($id) !== []) {
            throw new EingabeFehler('Es ist schon Ware eingegangen – die Bestellung lässt sich nicht mehr stornieren.');
        }
        $this->setzen($id, 'storniert');
    }

    public function loeschen(int $id): void
    {
        $this->hole($id, ['entwurf', 'storniert'], 'Nur Entwürfe und stornierte Bestellungen lassen sich löschen.');
        (new BestellungDateien($this->pdo, $this->orgId))->alleLoeschen($id);
        $this->pdo->prepare('DELETE FROM kbs_einkauf_bestellungen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    // ---------- Mail ----------

    /** Positionen als nummerierte Zeilen („1. Band – 10 kg à 5,00 € netto“), z. B. für die Bestellmail. */
    public static function positionenText(array $positionen): string
    {
        $z = [];
        foreach ($positionen as $p) {
            $z[] = $p['pos'] . '. ' . $p['bezeichnung'] . ' – ' . rtrim(rtrim(number_format((float)$p['menge'], 3, ',', ''), '0'), ',') . ' ' . $p['einheit'] . ' à ' . Geld::format((int)$p['preis_cent']) . ' € netto';
        }
        return implode("\n", $z);
    }

    /**
     * Stellt sicher, dass die Bestellpositionen samt Nettosumme im Mailtext stehen: an der Stelle „{positionen}“, sonst vor der
     * Grußformel (alles danach fällt beim Versand weg), sonst am Ende. Stehen schon alle Positionen mit Menge da, bleibt der Text.
     */
    public static function mitPositionen(string $text, array $positionen): string
    {
        $text = str_replace("\r\n", "\n", trim($text));
        $fehlt = false;
        foreach ($positionen as $p) {
            $menge = rtrim(rtrim(number_format((float)$p['menge'], 3, ',', ''), '0'), ',') . ' ' . $p['einheit'];
            $fehlt = $fehlt || mb_stripos($text, (string)$p['bezeichnung']) === false || mb_stripos($text, $menge) === false;
        }
        if (!$fehlt) {
            return trim(str_replace('{positionen}', '', $text));
        }
        $block = self::positionenText($positionen) . "\n\nNettosumme: " . Geld::format(array_sum(array_column($positionen, 'wert'))) . ' €';
        if (str_contains($text, '{positionen}')) {
            return str_replace('{positionen}', $block, $text);
        }
        if (preg_match('/^\s*(vielen dank und |mit )?(freundlichen?|viele|beste|herzliche) grü(ß|ss)e/imu', $text, $m, PREG_OFFSET_CAPTURE)) {
            return trim(rtrim(substr($text, 0, $m[0][1])) . "\n\n" . $block . "\n\n" . ltrim(substr($text, $m[0][1])));
        }
        return trim($text . "\n\n" . $block);
    }

    /**
     * Text für den Versand an den Lieferanten: Bestellmails bekommen die Positionen. Erinnerungen bei Lieferverzug und
     * Nachfragen nach einer Teillieferung bleiben, wie sie sind (sonst läse sich die volle Liste wie eine zweite Bestellung).
     */
    public static function versandText(array $b, array $positionen, string $text): string
    {
        return self::verzug($b) > 0 || $b['status'] === 'teilgeliefert' ? $text : self::mitPositionen($text, $positionen);
    }

    /**
     * Gespeicherte Mail versandfertig machen. Ohne gespeicherten Text kommt die Vorlage (Bestellung oder Lieferverzug),
     * damit nie eine nackte oder leere Mail entsteht. @return array{betreff:string, text:string}
     */
    public static function versandMail(array $b, array $positionen, string $absender): array
    {
        $betreff = trim((string)($b['mail_betreff'] ?? ''));
        $text = trim((string)($b['mail_text'] ?? ''));
        $tage = self::verzug($b);
        if ($text === '' && ($tage > 0 || $b['status'] !== 'teilgeliefert')) {
            $vorlage = $tage > 0 ? self::verzugVorlage($b, $tage, $absender) : self::mailVorlage($b, $positionen, $absender);
            return ['betreff' => $betreff !== '' ? $betreff : $vorlage['betreff'], 'text' => $vorlage['text']];
        }
        return ['betreff' => $betreff, 'text' => self::versandText($b, $positionen, $text)];
    }

    /** Bestellmail ohne KI aus fester Vorlage.@return array{betreff:string, text:string} */
    public static function mailVorlage(array $b, array $positionen, string $absender): array
    {
        $z = [Lieferanten::anrede($b), '', 'hiermit bestellen wir verbindlich:', '', self::positionenText($positionen), ''];
        $z[] = 'Nettosumme: ' . Geld::format(array_sum(array_column($positionen, 'wert'))) . ' €';
        if ($b['liefertermin']) {
            $z[] = 'Gewünschter Liefertermin: ' . date('d.m.Y', strtotime((string)$b['liefertermin']));
        }
        $z[] = '';
        $z[] = 'Bitte bestätigen Sie die Bestellung mit Liefertermin und geben Sie unsere Bestellnummer ' . $b['nummer'] . ' auf Lieferschein und Rechnung an.';
        $z[] = '';
        $z[] = 'Freundliche Grüße';
        $z[] = $absender;
        return ['betreff' => 'Bestellung ' . $b['nummer'], 'text' => implode("\n", $z)];
    }

    /** Erinnerung bei Lieferverzug ohne KI. @return array{betreff:string, text:string} */
    public static function verzugVorlage(array $b, int $tage, string $absender): array
    {
        return ['betreff' => 'Lieferverzug: Bestellung ' . $b['nummer'], 'text' => Lieferanten::anrede($b) . "\n\nunsere Bestellung " . $b['nummer'] . ' sollte bis zum ' . date('d.m.Y', strtotime((string)$b['liefertermin']))
            . " geliefert werden. Die Ware ist bisher nicht (vollständig) bei uns eingegangen; der Termin ist seit {$tage} Tagen überschritten.\n\nBitte nennen Sie uns umgehend den verbindlichen Liefertermin.\n\nFreundliche Grüße\n{$absender}"];
    }

    public function mailSpeichern(int $id, string $betreff, string $text): void
    {
        $this->nachId($id) ?? throw new EingabeFehler('Bestellung nicht gefunden.');
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_bestellungen', ['mail_betreff' => mb_substr(trim($betreff), 0, 200), 'mail_text' => mb_substr(trim($text), 0, 10000)]);
        $this->pdo->prepare('UPDATE kbs_einkauf_bestellungen SET mail_betreff = ?, mail_text = ? WHERE id = ? AND org_id = ?')->execute([$w['mail_betreff'], $w['mail_text'], $id, $this->orgId]);
    }

    // ---------- Wareneingang ----------

    /**
     * Wareneingang erfassen. $mengen: Position-ID => eingegangene Menge (leer = nichts). Höchstens die offene Menge; danach ist die
     * Bestellung teilgeliefert oder geliefert.
     * @return string neuer Status
     */
    public function wareneingang(int $id, array $mengen, string $datum, string $notiz = ''): string
    {
        $this->hole($id, ['bestellt', 'teilgeliefert'], 'Wareneingang gibt es nur zu bestellten Bestellungen.');
        $dt = DateTime::createFromFormat('Y-m-d', $datum);
        if ($dt === false || $dt->format('Y-m-d') !== $datum) {
            throw new EingabeFehler('Bitte ein gültiges Datum für den Wareneingang angeben.');
        }
        $pos = array_column($this->positionen($id), null, 'id');
        $buchen = [];
        foreach ($mengen as $pid => $text) {
            if (trim((string)$text) === '') {
                continue;
            }
            $p = $pos[(int)$pid] ?? throw new EingabeFehler('Unbekannte Position.');
            $m = self::menge((string)$text);
            if ($m > $p['offen'] + 0.0005) {
                throw new EingabeFehler('Position ' . $p['pos'] . ': Es sind nur noch ' . rtrim(rtrim(number_format($p['offen'], 3, ',', ''), '0'), ',') . ' ' . $p['einheit'] . ' offen.');
            }
            $buchen[(int)$pid] = $m;
        }
        if ($buchen === []) {
            throw new EingabeFehler('Bitte mindestens eine eingegangene Menge angeben.');
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_wareneingaenge', ['notiz' => mb_substr(trim($notiz), 0, 500)]);
        $ins = $this->pdo->prepare('INSERT INTO kbs_einkauf_wareneingaenge (org_id, bestellung_id, position_id, datum, menge, notiz) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($buchen as $pid => $m) {
            $ins->execute([$this->orgId, $id, $pid, $datum, $m, $w['notiz']]);
        }
        $alleDa = true;
        foreach ($this->positionen($id) as $p) {
            $alleDa = $alleDa && $p['offen'] <= 0.0005;
        }
        $status = $alleDa ? 'geliefert' : 'teilgeliefert';
        $this->setzen($id, $status);
        return $status;
    }

    // ---------- 3-Wege-Abgleich ----------

    /**
     * Abgleich Bestellung – Wareneingang – Eingangsrechnung: Nettowerte der Bestellung, der gelieferten Ware und der verbuchten
     * Rechnungen (ohne Stufe „fehler“ geprüft wird in Eingangsrechnungen) sowie Befunde.
     * @return array{bestellt:int, geliefert:int, berechnet:int, befunde:list<array{stufe:string,text:string}>}
     */
    public function abgleich(int $id): array
    {
        $b = $this->nachId($id) ?? throw new EingabeFehler('Bestellung nicht gefunden.');
        $pos = $this->positionen($id);
        $bestellt = array_sum(array_column($pos, 'wert'));
        $geliefert = array_sum(array_column($pos, 'geliefert_wert'));
        $stmt = $this->pdo->prepare('SELECT SUM(netto_cent) FROM kbs_einkauf_eingangsrechnungen WHERE bestellung_id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $berechnet = (int)$stmt->fetchColumn();
        $anzahl = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_einkauf_eingangsrechnungen WHERE bestellung_id = ? AND org_id = ?');
        $anzahl->execute([$id, $this->orgId]);
        $befunde = [];
        if ((int)$anzahl->fetchColumn() > 0) {
            if ($geliefert === 0) {
                $befunde[] = ['stufe' => 'warnung', 'art' => 'ohne_ware', 'text' => 'Es liegt eine Rechnung vor, aber es ist noch keine Ware eingegangen. Vor der Zahlung den Wareneingang klären.'];
            } elseif ($berechnet > $geliefert * (1 + self::TOLERANZ_RECHNUNG / 100)) {
                $befunde[] = ['stufe' => 'warnung', 'art' => 'mehr_berechnet', 'text' => 'Es wird mehr berechnet (' . Geld::format($berechnet) . ' €) als geliefert wurde (' . Geld::format($geliefert) . ' €). Differenz ' . Geld::format($berechnet - $geliefert) . ' € klären.'];
            } elseif ($berechnet > $bestellt * (1 + self::TOLERANZ_RECHNUNG / 100)) {
                $befunde[] = ['stufe' => 'warnung', 'art' => 'ueber_bestellwert', 'text' => 'Die Rechnungen übersteigen den Bestellwert (' . Geld::format($bestellt) . ' €).'];
            } else {
                $befunde[] = ['stufe' => 'info', 'text' => 'Rechnung, Wareneingang und Bestellung stimmen überein (Toleranz ' . number_format(self::TOLERANZ_RECHNUNG, 0) . ' %).'];
            }
        }
        if (self::verzug($b) > 0) {
            $befunde[] = ['stufe' => 'warnung', 'text' => 'Lieferverzug seit ' . self::verzug($b) . ' Tagen (Liefertermin ' . date('d.m.Y', strtotime((string)$b['liefertermin'])) . ').'];
        }
        return ['bestellt' => $bestellt, 'geliefert' => $geliefert, 'berechnet' => $berechnet, 'befunde' => $befunde];
    }
}
