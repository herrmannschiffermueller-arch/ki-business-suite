<?php
declare(strict_types=1);

/**
 * Einkauf, strategisch: Lieferverträge mit Fristenüberwachung und Vertragsprüfung. Der Prüfkatalog erkennt wichtige Klauseln
 * im Vertragstext regelbasiert (Schlagwörter mit Fundstelle) und nennt fehlende; dazu liefert die KI (EinkaufAgent) eine
 * Analyse mit Zusammenfassung, Risiken und Verhandlungspunkten. Keine Rechtsberatung.
 */
final class Vertraege
{
    /** Klauseln des Prüfkatalogs: Schlüssel => [Name, Schlagwörter in Kleinbuchstaben, wichtig (fehlt sie, wird gewarnt)]. */
    public const KATALOG = [
        'kuendigung' => ['Kündigung', ['kündigung', 'kuendigung', 'kündigen', 'kuendigen'], true],
        'verlaengerung' => ['Automatische Verlängerung', ['verlängert sich', 'verlaengert sich', 'stillschweigend', 'automatisch verläng', 'automatisch verlaeng'], false],
        'preisanpassung' => ['Preisanpassung / Gleitklausel', ['preisanpassung', 'preisgleit', 'gleitklausel', 'preiserhöhung', 'preiserhoehung', 'indexierung'], false],
        'haftung' => ['Haftung', ['haftung', 'haftet', 'schadenersatz'], true],
        'gewaehrleistung' => ['Gewährleistung', ['gewährleistung', 'gewaehrleistung', 'mängel', 'maengel'], true],
        'zahlung' => ['Zahlungsbedingungen', ['zahlungsziel', 'skonto', 'zahlbar', 'zahlungsfrist'], true],
        'vertragsstrafe' => ['Vertragsstrafe', ['vertragsstrafe', 'konventionalstrafe', 'pönale', 'poenale'], false],
        'exklusiv' => ['Exklusivität / Mindestabnahme', ['exklusiv', 'alleinbezug', 'mindestabnahme', 'mindestmenge'], false],
        'geheimhaltung' => ['Geheimhaltung', ['geheimhaltung', 'vertraulich'], false],
        'gerichtsstand' => ['Gerichtsstand / anwendbares Recht', ['gerichtsstand', 'anwendbares recht', 'es gilt das recht'], true],
    ];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /**
     * Prüfkatalog über den Vertragstext. @return array{gefunden: list<array{name:string, fundstelle:string}>, fehlend: list<string>, hinweise: list<string>}
     */
    public static function pruefen(string $text): array
    {
        $klein = mb_strtolower($text);
        $gefunden = $fehlend = $hinweise = [];
        $treffer = [];
        foreach (self::KATALOG as $schluessel => [$name, $woerter, $wichtig]) {
            $pos = null;
            foreach ($woerter as $w) {
                $p = mb_strpos($klein, $w);
                if ($p !== false && ($pos === null || $p < $pos)) {
                    $pos = $p;
                }
            }
            if ($pos === null) {
                if ($wichtig) {
                    $fehlend[] = $name;
                }
                continue;
            }
            $treffer[$schluessel] = true;
            $auszug = trim(preg_replace('/\s+/', ' ', mb_substr($text, max(0, $pos - 30), 150)));
            $gefunden[] = ['name' => $name, 'fundstelle' => ($pos > 30 ? '…' : '') . $auszug . '…'];
        }
        if (isset($treffer['verlaengerung'])) {
            $hinweise[] = 'Automatische Verlängerung: Kündigungstermin im Kalender eintragen, sonst läuft der Vertrag weiter.';
        }
        if (isset($treffer['vertragsstrafe'])) {
            $hinweise[] = 'Vertragsstrafe: Höhe und Voraussetzungen prüfen, ggf. Obergrenze verhandeln.';
        }
        if (isset($treffer['exklusiv'])) {
            $hinweise[] = 'Exklusivität oder Mindestabnahme bindet dich: Folgen bei Mengenschwankungen prüfen.';
        }
        if (!isset($treffer['preisanpassung']) && $text !== '') {
            $hinweise[] = 'Keine Preisanpassungsklausel erkannt: bei langer Laufzeit Gleitklausel oder Preisbindung klären.';
        }
        return ['gefunden' => $gefunden, 'fehlend' => $fehlend, 'hinweise' => $hinweise];
    }

    /**
     * Fristen eines Vertrags zum Stichtag: nächstes Laufzeitende (bei automatischer Verlängerung fortgeschrieben), spätester Kündigungstag,
     * verbleibende Tage und Stufe (abgelaufen, kritisch bis 30 Tage, bald bis 90 Tage, ok, unbefristet).
     * @return array{ende: ?string, kuendigen_bis: ?string, tage: ?int, stufe: string}
     */
    public static function fristen(array $v, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        if ($v['ende'] === null || $v['ende'] === '') {
            return ['ende' => null, 'kuendigen_bis' => null, 'tage' => null, 'stufe' => 'unbefristet'];
        }
        $ende = new DateTimeImmutable((string)$v['ende']);
        $frist = (int)$v['kuendigungsfrist_tage'];
        $monate = (int)$v['verlaengerung_monate'];
        $kuendigen = $ende->modify("-{$frist} days");
        $h = new DateTimeImmutable($heute);
        if ($monate > 0) {
            while ($kuendigen < $h) {
                $ende = $ende->modify("+{$monate} months");
                $kuendigen = $ende->modify("-{$frist} days");
            }
        } else {
            // Ohne Verlängerung endet der Vertrag von selbst: maßgeblich ist das Ende (Folgevertrag rechtzeitig klären), keine Kündigung nötig
            $tage = (int)$h->diff($ende)->format('%r%a');
            $stufe = $tage < 0 ? 'abgelaufen' : ($tage <= 30 ? 'kritisch' : ($tage <= 90 ? 'bald' : 'ok'));
            return ['ende' => $ende->format('Y-m-d'), 'kuendigen_bis' => null, 'tage' => $tage, 'stufe' => $stufe];
        }
        $tage = (int)$h->diff($kuendigen)->format('%r%a');
        $stufe = $tage <= 30 ? 'kritisch' : ($tage <= 90 ? 'bald' : 'ok');
        return ['ende' => $ende->format('Y-m-d'), 'kuendigen_bis' => $kuendigen->format('Y-m-d'), 'tage' => $tage, 'stufe' => $stufe];
    }

    public function speichern(?int $id, array $d): int
    {
        (new Lieferanten($this->pdo, $this->orgId))->lieferant((int)($d['kontakt_id'] ?? 0)) ?? throw new EingabeFehler('Bitte einen Lieferanten wählen.');
        $titel = trim((string)($d['titel'] ?? ''));
        if ($titel === '' || mb_strlen($titel) > 150) {
            throw new EingabeFehler('Bitte einen Titel angeben (höchstens 150 Zeichen).');
        }
        $datum = function (string $feld, string $name, bool $pflicht) use ($d): ?string {
            $w = trim((string)($d[$feld] ?? ''));
            if ($w === '') {
                return $pflicht ? throw new EingabeFehler("Bitte {$name} angeben.") : null;
            }
            $dt = DateTime::createFromFormat('Y-m-d', $w);
            return $dt !== false && $dt->format('Y-m-d') === $w ? $w : throw new EingabeFehler("{$name} ist kein gültiges Datum.");
        };
        $beginn = $datum('beginn', 'den Vertragsbeginn', true);
        $ende = $datum('ende', 'das Vertragsende', false);
        if ($ende !== null && $ende < $beginn) {
            throw new EingabeFehler('Das Vertragsende liegt vor dem Beginn.');
        }
        $zahl = function (string $feld, string $name, int $max) use ($d): int {
            $w = trim((string)($d[$feld] ?? ''));
            if ($w === '') {
                return 0;
            }
            return ctype_digit($w) && (int)$w <= $max ? (int)$w : throw new EingabeFehler("Bitte {$name} als Zahl von 0 bis {$max} angeben.");
        };
        $volumen = trim((string)($d['volumen'] ?? '')) !== '' ? Geld::parse((string)$d['volumen']) : null;
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_vertraege', ['titel' => $titel, 'text' => mb_substr(trim((string)($d['text'] ?? '')), 0, 60000)]);
        $werte = [(int)$d['kontakt_id'], $w['titel'], $beginn, $ende, $zahl('kuendigungsfrist', 'die Kündigungsfrist in Tagen', 730), $zahl('verlaengerung', 'die Verlängerung in Monaten', 120), $volumen, $w['text']];
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO kbs_einkauf_vertraege (org_id, kontakt_id, titel, beginn, ende, kuendigungsfrist_tage, verlaengerung_monate, volumen_cent, text) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, ...$werte]);
            return (int)$this->pdo->lastInsertId();
        }
        $this->nachId($id) ?? throw new EingabeFehler('Vertrag nicht gefunden.');
        $this->pdo->prepare('UPDATE kbs_einkauf_vertraege SET kontakt_id = ?, titel = ?, beginn = ?, ende = ?, kuendigungsfrist_tage = ?, verlaengerung_monate = ?, volumen_cent = ?, text = ? WHERE id = ? AND org_id = ?')
            ->execute([...$werte, $id, $this->orgId]);
        return $id;
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT v.*, k.firmenname FROM kbs_einkauf_vertraege v JOIN kbs_kontakte k ON k.id = v.kontakt_id AND k.org_id = v.org_id WHERE v.id = ? AND v.org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Alle Verträge mit Fristen, dringendste zuerst (unbefristete zuletzt). */
    public function liste(?string $heute = null): array
    {
        $stmt = $this->pdo->prepare('SELECT v.*, k.firmenname FROM kbs_einkauf_vertraege v JOIN kbs_kontakte k ON k.id = v.kontakt_id AND k.org_id = v.org_id WHERE v.org_id = ?');
        $stmt->execute([$this->orgId]);
        $liste = [];
        foreach ($stmt->fetchAll() as $v) {
            $liste[] = $v + ['fristen' => self::fristen($v, $heute)];
        }
        $rang = ['kritisch' => 0, 'bald' => 1, 'ok' => 2, 'abgelaufen' => 3, 'unbefristet' => 4];
        usort($liste, fn($a, $b) => $rang[$a['fristen']['stufe']] <=> $rang[$b['fristen']['stufe']] ?: ($a['fristen']['tage'] ?? 99999) <=> ($b['fristen']['tage'] ?? 99999));
        return $liste;
    }

    public function loeschen(int $id): void
    {
        (new VertragDateien($this->pdo, $this->orgId))->alleLoeschen($id);
        $this->pdo->prepare('DELETE FROM kbs_einkauf_vertraege WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    public function analyseSpeichern(int $id, string $analyse): void
    {
        $this->nachId($id) ?? throw new EingabeFehler('Vertrag nicht gefunden.');
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_vertraege', ['analyse' => mb_substr($analyse, 0, 10000)]);
        $this->pdo->prepare('UPDATE kbs_einkauf_vertraege SET analyse = ? WHERE id = ? AND org_id = ?')->execute([$w['analyse'], $id, $this->orgId]);
    }
}
