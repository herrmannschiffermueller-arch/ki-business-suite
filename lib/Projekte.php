<?php
declare(strict_types=1);

/**
 * Projekte je Organisation: Stammdaten und Portfolio-Bewertung (aus hsc-ppm: Kürzel, Geschäftsfeld, Leitung, Phase,
 * Ampeln, strategische Bedeutung, Risiko), dazu Aufgaben (Board) und Zeiterfassung. Meilensteine, Risiken und
 * Ressourcen stehen in ProjektPlanung, die Auswertung über alle Projekte in Portfolio.
 */
final class Projekte
{
    public const STATUS = ['geplant' => 'Geplant', 'aktiv' => 'Aktiv', 'pausiert' => 'Pausiert', 'abgeschlossen' => 'Abgeschlossen'];
    public const AUFGABEN_STATUS = ['offen' => 'Offen', 'in_arbeit' => 'In Arbeit', 'abnahme' => 'Abnahme', 'erledigt' => 'Erledigt'];
    public const PRIORITAETEN = ['niedrig' => 'Niedrig', 'normal' => 'Normal', 'hoch' => 'Hoch'];

    // Portfolio (PPM)
    public const PHASEN = ['initiierung' => 'Initiierung', 'planung' => 'Planung', 'durchfuehrung' => 'Durchführung', 'abschluss' => 'Abschluss'];
    public const PROJEKT_PRIORITAETEN = ['hoch' => 'Hoch', 'mittel' => 'Mittel', 'niedrig' => 'Niedrig'];
    public const PROJEKTARTEN = ['kunde' => 'Kundenprojekt', 'intern' => 'Internes Projekt', 'gefoerdert' => 'Gefördertes Projekt'];
    public const AMPELN = ['gruen' => 'Grün', 'gelb' => 'Gelb', 'rot' => 'Rot'];
    public const AMPEL_FELDER = ['ampel_gesamt' => 'Gesamt', 'ampel_termine' => 'Termine', 'ampel_kosten' => 'Kosten', 'ampel_qualitaet' => 'Qualität'];
    public const SKALA = [1 => '1 – sehr gering', 2 => '2 – gering', 3 => '3 – mittel', 4 => '4 – hoch', 5 => '5 – sehr hoch'];
    /** Sortierungen der Projektliste: Schlüssel => Bezeichnung */
    public const SORTIERUNGEN = ['kuerzel' => 'Kürzel', 'name' => 'Name', 'bereich' => 'Geschäftsfeld', 'phase' => 'Phase', 'ende' => 'Ende',
        'budget' => 'Budget', 'fortschritt' => 'Fortschritt', 'ampel' => 'Ampel'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    private const AUSWAHL = "SELECT p.*, k.typ AS kontakt_typ, k.vorname, k.nachname, k.firmenname, b.name AS bereich, u.name AS leitung, ma.vorname AS ma_vorname, ma.nachname AS ma_nachname,
            (SELECT COUNT(*) FROM kbs_aufgaben a WHERE a.projekt_id = p.id) AS aufgaben,
            (SELECT COUNT(*) FROM kbs_aufgaben a WHERE a.projekt_id = p.id AND a.status = 'erledigt') AS erledigt
        FROM kbs_projekte p LEFT JOIN kbs_kontakte k ON k.id = p.kontakt_id AND k.org_id = p.org_id
        LEFT JOIN kbs_ppm_bereiche b ON b.id = p.bereich_id AND b.org_id = p.org_id
        LEFT JOIN kbs_benutzer u ON u.id = p.leitung_id AND u.org_id = p.org_id
        LEFT JOIN kbs_mitarbeiter ma ON ma.id = p.leitung_mitarbeiter_id AND ma.org_id = p.org_id";

    /**
     * Ergänzt je Projekt die erfassten Stunden (in PHP summiert, die Stunden sind verschlüsselt) sowie in Cent:
     * aufwand_cent (Stunden × Stundensatz), budget_cent, kosten_ist_cent (Sach- und Fremdkosten) und ist_cent (Summe).
     */
    private function mitStunden(array $projekte): array
    {
        if ($projekte === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT projekt_id, stunden FROM kbs_zeiten WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $summe = [];
        foreach ($stmt->fetchAll() as $z) {
            $summe[(int)$z['projekt_id']] = ($summe[(int)$z['projekt_id']] ?? 0) + Geld::ausDb($z['stunden']);
        }
        foreach ($projekte as &$p) {
            $stundenHundertstel = $summe[(int)$p['id']] ?? 0;
            $p['stunden'] = Geld::fuerDb($stundenHundertstel);
            $p['aufwand_cent'] = (int)round($stundenHundertstel / 100 * Geld::ausDb($p['stundensatz']));
            $p['budget_cent'] = Geld::ausDb($p['budget']);
            $p['kosten_ist_cent'] = Geld::ausDb($p['kosten_ist']);
            $p['ist_cent'] = $p['kosten_ist_cent'] + $p['aufwand_cent'];
            $p['kunde'] = $p['kontakt_id'] ? ($p['kontakt_typ'] === 'firma' ? (string)$p['firmenname'] : trim($p['vorname'] . ' ' . $p['nachname'])) : '';
        }
        return $projekte;
    }

    /** Projektleitung aus dem Personal: deren Name steht wie der eines Benutzers unter „leitung“. */
    private static function mitLeitung(array $z): array
    {
        if ($z['leitung'] === null && $z['ma_nachname'] !== null) {
            $z['leitung'] = trim($z['ma_vorname'] . ' ' . $z['ma_nachname']);
        }
        return $z;
    }

    /**
     * Wer Projektleitung sein kann: aktive Benutzer (Schlüssel = Benutzer-ID) und, wenn die App „Personal“ freigeschaltet ist,
     * aktive Mitarbeiter ohne aktives Benutzerkonto (Schlüssel „m:“ + Mitarbeiter-ID). Nach Name sortiert.
     * @return array<int|string,string>
     */
    public function leitungAuswahl(): array
    {
        $liste = [];
        foreach ((new Benutzer($this->pdo, $this->orgId))->liste() as $b) {
            if ((int)$b['aktiv'] === 1) {
                $liste[(int)$b['id']] = (string)$b['name'];
            }
        }
        $org = (new Organisationen($this->pdo))->nachId($this->orgId);
        if ($org !== null && Apps::an($org, 'personal')) {
            foreach ((new Personal($this->pdo, $this->orgId))->mitarbeiterListe('aktiv') as $m) {
                if (!isset($liste[(int)$m['benutzer_id']])) {
                    $liste['m:' . $m['id']] = Personal::name($m) . ' (Personal)';
                }
            }
        }
        natcasesort($liste);
        return $liste;
    }

    /**
     * Projekte der Organisation. $status: Schlüssel aus STATUS, „laufend“ (nicht abgeschlossen) oder leer/„alle“.
     * $filter: bereich (ID), phase, ampel, projektart, sort (Schlüssel aus SORTIERUNGEN), richtung (asc|desc).
     */
    public function liste(string $status = '', string $suche = '', ?int $kontaktId = null, array $filter = []): array
    {
        $sql = self::AUSWAHL . ' WHERE p.org_id = ?';
        $p = [$this->orgId];
        if (isset(self::STATUS[$status])) {
            $sql .= ' AND p.status = ?';
            $p[] = $status;
        } elseif ($status === 'laufend') {
            $sql .= " AND p.status IN ('geplant','aktiv','pausiert')";
        }
        if ($kontaktId !== null) {
            $sql .= ' AND (p.kontakt_id = ? OR k.firma_id = ?)';
            array_push($p, $kontaktId, $kontaktId);
        }
        if ((int)($filter['bereich'] ?? 0) > 0) {
            $sql .= ' AND p.bereich_id = ?';
            $p[] = (int)$filter['bereich'];
        }
        foreach (['phase' => self::PHASEN, 'ampel' => self::AMPELN, 'projektart' => self::PROJEKTARTEN] as $feld => $erlaubt) {
            $wert = (string)($filter[$feld] ?? '');
            if (isset($erlaubt[$wert])) {
                $sql .= ' AND p.' . ($feld === 'ampel' ? 'ampel_gesamt' : $feld) . ' = ?';
                $p[] = $wert;
            }
        }
        $stmt = $this->pdo->prepare($sql . " ORDER BY FIELD(p.status, 'aktiv', 'geplant', 'pausiert', 'abgeschlossen'), (p.ende IS NULL), p.ende, p.id");
        $stmt->execute($p);
        // Suche in PHP (verschlüsselte Spalten)
        $treffer = array_filter(array_map(self::mitLeitung(...), $stmt->fetchAll()), fn($z) => Tresor::passt($suche, $z['kuerzel'], $z['name'], $z['firmenname'], $z['nachname'], $z['leitung']));
        $liste = $this->mitStunden(array_values($treffer));
        $sort = (string)($filter['sort'] ?? '');
        return isset(self::SORTIERUNGEN[$sort]) ? self::sortiert($liste, $sort, ($filter['richtung'] ?? 'asc') === 'desc') : $liste;
    }

    /** Sortiert in PHP (Namen und Beträge sind verschlüsselt). */
    private static function sortiert(array $liste, string $sort, bool $absteigend): array
    {
        $rang = ['ampel' => ['rot' => 0, 'gelb' => 1, 'gruen' => 2], 'phase' => array_flip(array_keys(self::PHASEN))];
        $wert = match ($sort) {
            'budget' => fn($p) => $p['budget_cent'],
            'fortschritt' => fn($p) => (int)$p['fortschritt'],
            'ampel' => fn($p) => $rang['ampel'][$p['ampel_gesamt']] ?? 9,
            'phase' => fn($p) => $rang['phase'][$p['phase']] ?? 9,
            'ende' => fn($p) => $p['ende'] ?? '9999-12-31',
            default => null,
        };
        if ($wert === null) {
            $liste = Tresor::sortieren($liste, fn($p) => (string)($p[$sort] ?? ''));
        } else {
            usort($liste, fn($a, $b) => ($wert($a) <=> $wert($b)) ?: strnatcasecmp((string)$a['kuerzel'], (string)$b['kuerzel']));
        }
        return $absteigend ? array_reverse($liste) : $liste;
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare(self::AUSWAHL . ' WHERE p.id = ? AND p.org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $p = $stmt->fetch();
        return $p ? $this->mitStunden([self::mitLeitung($p)])[0] : null;
    }

    /** Nur Name und Kontakt eines Projekts, ohne Stunden und Kosten (für Listen mit vielen Verweisen). */
    public function kurzinfo(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, kontakt_id FROM kbs_projekte WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Nächstes freies Kürzel der Form P-001. */
    public function naechstesKuerzel(): string
    {
        $stmt = $this->pdo->prepare("SELECT kuerzel FROM kbs_projekte WHERE org_id = ? AND kuerzel LIKE 'P-%'");
        $stmt->execute([$this->orgId]);
        $max = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $k) {
            if (preg_match('/^P-(\d+)$/', (string)$k, $m)) {
                $max = max($max, (int)$m[1]);
            }
        }
        return sprintf('P-%03d', $max + 1);
    }

    /**
     * Legt ein Projekt an oder ändert es. Beim Ändern gelten fehlende Felder als unverändert.
     * Beträge im Eingabeformat („1.234,56“), Daten als JJJJ-MM-TT.
     */
    public function speichern(?int $id, array $d): int
    {
        $alt = null;
        if ($id !== null) {
            $alt = $this->nachId($id) ?? throw new EingabeFehler('Projekt nicht gefunden.');
        }
        $hat = fn(string $f) => array_key_exists($f, $d);
        $wert = fn(string $f, mixed $vorgabe) => $hat($f) ? (is_string($d[$f]) ? trim($d[$f]) : $d[$f]) : ($alt[$f] ?? $vorgabe);

        $name = (string)$wert('name', '');
        if ($name === '' || mb_strlen($name) > 150) {
            throw new EingabeFehler('Bitte einen Projektnamen angeben (höchstens 150 Zeichen).');
        }
        $kuerzel = mb_strtoupper((string)$wert('kuerzel', ''));
        if ($kuerzel === '') {
            $kuerzel = $this->naechstesKuerzel();
        } elseif (!preg_match('/^[A-Z0-9][A-Z0-9.\-]{0,19}$/', $kuerzel)) {
            throw new EingabeFehler('Das Kürzel darf höchstens 20 Zeichen lang sein und nur Großbuchstaben, Ziffern, Punkt und Bindestrich enthalten.');
        }
        $doppelt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_projekte WHERE org_id = ? AND kuerzel = ? AND id <> ?');
        $doppelt->execute([$this->orgId, $kuerzel, $id ?? 0]);
        if ((int)$doppelt->fetchColumn() > 0) {
            throw new EingabeFehler("Das Kürzel „{$kuerzel}“ ist schon vergeben.");
        }
        $auswahl = function (string $f, array $erlaubt, string $vorgabe, string $bezeichnung) use ($wert): string {
            $w = (string)$wert($f, $vorgabe);
            return isset($erlaubt[$w]) ? $w : throw new EingabeFehler("Bitte einen gültigen Wert für „{$bezeichnung}“ wählen.");
        };
        $status = $auswahl('status', self::STATUS, 'geplant', 'Status');
        $phase = $auswahl('phase', self::PHASEN, 'planung', 'Phase');
        $prio = $auswahl('prioritaet', self::PROJEKT_PRIORITAETEN, 'mittel', 'Priorität');
        $art = $auswahl('projektart', self::PROJEKTARTEN, 'kunde', 'Projektart');
        $ampeln = [];
        foreach (self::AMPEL_FELDER as $f => $bez) {
            $ampeln[$f] = $auswahl($f, self::AMPELN, 'gruen', 'Ampel ' . $bez);
        }
        $skala = function (string $f, string $bezeichnung) use ($wert): int {
            $w = (string)$wert($f, 3);
            return preg_match('/^[1-5]$/', $w) ? (int)$w : throw new EingabeFehler("„{$bezeichnung}“ muss zwischen 1 und 5 liegen.");
        };
        $bedeutung = $skala('bedeutung', 'Strategische Bedeutung');
        $risiko = $skala('risiko', 'Risiko');
        $fortschritt = (string)$wert('fortschritt', 0);
        if (!preg_match('/^\d{1,3}$/', $fortschritt) || (int)$fortschritt > 100) {
            throw new EingabeFehler('Der Fortschritt muss eine ganze Zahl von 0 bis 100 sein.');
        }

        $kontaktId = (int)$wert('kontakt_id', 0) ?: null;
        if ($kontaktId !== null) {
            (new Kontakte($this->pdo, $this->orgId))->nachId($kontaktId) ?? throw new EingabeFehler('Der gewählte Kontakt existiert nicht.');
        }
        $bereichId = (int)$wert('bereich_id', 0) ?: null;
        if ($bereichId !== null) {
            (new ProjektPlanung($this->pdo, $this->orgId))->bereich($bereichId) ?? throw new EingabeFehler('Das gewählte Geschäftsfeld existiert nicht.');
        }
        // Projektleitung: Benutzer-ID oder „m:“ + Mitarbeiter-ID (siehe leitungAuswahl())
        $leitungId = (int)($alt['leitung_id'] ?? 0) ?: null;
        $mitarbeiterId = (int)($alt['leitung_mitarbeiter_id'] ?? 0) ?: null;
        if ($hat('leitung_id')) {
            $wahl = trim((string)$d['leitung_id']);
            $leitungId = $mitarbeiterId = null;
            $fremd = 'Die gewählte Projektleitung gehört nicht zur Organisation.';
            if (preg_match('/^m:(\d+)$/', $wahl, $treffer)) {
                $mitarbeiterId = (int)((new Personal($this->pdo, $this->orgId))->mitarbeiter((int)$treffer[1])['id'] ?? throw new EingabeFehler($fremd));
            } elseif ($wahl !== '' && $wahl !== '0') {
                $leitungId = (int)((ctype_digit($wahl) ? (new Benutzer($this->pdo, $this->orgId))->nachId((int)$wahl) : null)['id'] ?? throw new EingabeFehler($fremd));
            }
        }
        $foerdergeber = (string)$wert('foerdergeber', '');
        if (mb_strlen($foerdergeber) > 120) {
            throw new EingabeFehler('Fördergeber bzw. Auftraggeber: höchstens 120 Zeichen.');
        }

        $start = $hat('start') ? datumEingabe((string)$d['start'], 'Start') : ($alt['start'] ?? null);
        $ende = $hat('ende') ? datumEingabe((string)$d['ende'], 'Ende') : ($alt['ende'] ?? null);
        if ($start !== null && $ende !== null && $ende < $start) {
            throw new EingabeFehler('Das Ende liegt vor dem Start.');
        }
        $betrag = function (string $f, string $bezeichnung) use ($hat, $d, $alt): int {
            if (!$hat($f)) {
                return Geld::ausDb($alt[$f] ?? 0);
            }
            $c = trim((string)$d[$f]) === '' ? 0 : Geld::parse((string)$d[$f]);
            return $c >= 0 ? $c : throw new EingabeFehler("„{$bezeichnung}“ darf nicht negativ sein.");
        };
        $budget = $betrag('budget', 'Budget');
        $kostenIst = $betrag('kosten_ist', 'Sach- und Fremdkosten');
        $satz = $betrag('stundensatz', 'Stundensatz');

        $w = ['kuerzel' => $kuerzel, 'name' => $name, 'kontakt_id' => $kontaktId, 'bereich_id' => $bereichId, 'leitung_id' => $leitungId, 'leitung_mitarbeiter_id' => $mitarbeiterId,
            'projektart' => $art, 'foerdergeber' => $foerdergeber === '' ? null : $foerdergeber, 'status' => $status, 'phase' => $phase,
            'prioritaet' => $prio, 'start' => $start, 'ende' => $ende, 'budget' => Geld::fuerDb($budget), 'kosten_ist' => Geld::fuerDb($kostenIst),
            'stundensatz' => Geld::fuerDb($satz), 'fortschritt' => (int)$fortschritt, 'bedeutung' => $bedeutung, 'risiko' => $risiko,
            'beschreibung' => mb_substr((string)$wert('beschreibung', ''), 0, 10000)] + $ampeln;
        $w = Tresor::werteZu($this->orgId, 'kbs_projekte', $w);
        if ($id === null) {
            $spalten = array_keys($w);
            $this->pdo->prepare('INSERT INTO kbs_projekte (org_id, ' . implode(', ', $spalten) . ') VALUES (?, ' . implode(', ', array_fill(0, count($spalten), '?')) . ')')
                ->execute([$this->orgId, ...array_values($w)]);
            return (int)$this->pdo->lastInsertId();
        }
        $setze = implode(', ', array_map(fn($s) => "$s = ?", array_keys($w)));
        $this->pdo->prepare("UPDATE kbs_projekte SET $setze, geaendert_am = NOW() WHERE id = ? AND org_id = ?")->execute([...array_values($w), $id, $this->orgId]);
        return $id;
    }

    public function loeschen(int $id): void
    {
        $this->nachId($id) ?? throw new EingabeFehler('Projekt nicht gefunden.');
        $this->pdo->prepare('DELETE FROM kbs_projekte WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    // ---------- Aufgaben ----------

    public function aufgaben(?int $projektId = null, ?int $zustaendigId = null, bool $nurOffene = false): array
    {
        $sql = 'SELECT a.*, b.name AS zustaendig, p.name AS projekt FROM kbs_aufgaben a JOIN kbs_projekte p ON p.id = a.projekt_id
                LEFT JOIN kbs_benutzer b ON b.id = a.zustaendig_id WHERE a.org_id = ?';
        $p = [$this->orgId];
        if ($projektId !== null) {
            $sql .= ' AND a.projekt_id = ?';
            $p[] = $projektId;
        }
        if ($zustaendigId !== null) {
            $sql .= ' AND a.zustaendig_id = ?';
            $p[] = $zustaendigId;
        }
        if ($nurOffene) {
            $sql .= " AND a.status <> 'erledigt'";
        }
        $stmt = $this->pdo->prepare($sql . " ORDER BY FIELD(a.prioritaet, 'hoch', 'normal', 'niedrig'), (a.faellig_am IS NULL), a.faellig_am, a.id");
        $stmt->execute($p);
        return $stmt->fetchAll();
    }

    public function aufgabe(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_aufgaben WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Zeitraum einer Aufgabe für die Anzeige: „28.12.2026 – 08.01.2027“, „ab …“, „bis …“ oder leer. */
    public static function zeitraum(array $a): string
    {
        [$von, $bis] = [$a['beginn_am'] ?? null, $a['faellig_am'] ?? null];
        return match (true) {
            !$von && !$bis => '',
            !$von => 'bis ' . datumDe($bis),
            !$bis => 'ab ' . datumDe($von),
            $von === $bis => datumDe($bis),
            default => datumDe($von) . ' – ' . datumDe($bis),
        };
    }

    /** Legt eine Aufgabe an oder ändert sie. faellig_am ist das Ende; fehlt beginn_am in $d, bleibt der gespeicherte Beginn. */
    public function aufgabeSpeichern(?int $id, array $d): int
    {
        $titel = trim((string)($d['titel'] ?? ''));
        if ($titel === '' || mb_strlen($titel) > 190) {
            throw new EingabeFehler('Bitte einen Aufgabentitel angeben (höchstens 190 Zeichen).');
        }
        $projekt = $this->nachId((int)($d['projekt_id'] ?? 0)) ?? throw new EingabeFehler('Projekt nicht gefunden.');
        $status = (string)($d['status'] ?? 'offen');
        $prio = (string)($d['prioritaet'] ?? 'normal');
        if (!isset(self::AUFGABEN_STATUS[$status]) || !isset(self::PRIORITAETEN[$prio])) {
            throw new EingabeFehler('Ungültiger Status oder Priorität.');
        }
        $zustaendig = null;
        if (!empty($d['zustaendig_id'])) {
            (new Benutzer($this->pdo, $this->orgId))->nachId((int)$d['zustaendig_id']) ?? throw new EingabeFehler('Unbekannter Benutzer.');
            $zustaendig = (int)$d['zustaendig_id'];
        }
        $alt = $id === null ? null : ($this->aufgabe($id) ?? throw new EingabeFehler('Aufgabe nicht gefunden.'));
        $beginn = array_key_exists('beginn_am', $d) ? datumEingabe($d['beginn_am'] ?? '', 'Beginn') : ($alt['beginn_am'] ?? null);
        $ende = datumEingabe($d['faellig_am'] ?? '', 'Ende');
        if ($beginn !== null && $ende !== null && $ende < $beginn) {
            throw new EingabeFehler('Das Ende der Aufgabe liegt vor dem Beginn.');
        }
        $w = ['projekt_id' => (int)$projekt['id'], 'titel' => $titel, 'beschreibung' => mb_substr(trim((string)($d['beschreibung'] ?? '')), 0, 5000),
            'status' => $status, 'prioritaet' => $prio, 'beginn_am' => $beginn, 'faellig_am' => $ende, 'zustaendig_id' => $zustaendig];
        $w = Tresor::werteZu($this->orgId, 'kbs_aufgaben', $w);
        if ($id === null) {
            $spalten = array_keys($w);
            $this->pdo->prepare('INSERT INTO kbs_aufgaben (org_id, ' . implode(', ', $spalten) . ') VALUES (?, ' . implode(', ', array_fill(0, count($spalten), '?')) . ')')
                ->execute([$this->orgId, ...array_values($w)]);
            return (int)$this->pdo->lastInsertId();
        }
        $setze = implode(', ', array_map(fn($s) => "$s = ?", array_keys($w)));
        $this->pdo->prepare("UPDATE kbs_aufgaben SET $setze WHERE id = ? AND org_id = ?")->execute([...array_values($w), $id, $this->orgId]);
        return $id;
    }

    public function aufgabeStatus(int $id, string $status): void
    {
        if (!isset(self::AUFGABEN_STATUS[$status])) {
            throw new EingabeFehler('Unbekannter Status.');
        }
        $this->aufgabe($id) ?? throw new EingabeFehler('Aufgabe nicht gefunden.');
        $this->pdo->prepare('UPDATE kbs_aufgaben SET status = ? WHERE id = ? AND org_id = ?')->execute([$status, $id, $this->orgId]);
    }

    public function aufgabeLoeschen(int $id): void
    {
        $this->aufgabe($id) ?? throw new EingabeFehler('Aufgabe nicht gefunden.');
        $this->pdo->prepare('DELETE FROM kbs_aufgaben WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    // ---------- Zeiten ----------

    public function zeiten(int $projektId): array
    {
        $stmt = $this->pdo->prepare('SELECT z.*, b.name AS benutzer FROM kbs_zeiten z LEFT JOIN kbs_benutzer b ON b.id = z.benutzer_id
            WHERE z.org_id = ? AND z.projekt_id = ? ORDER BY z.datum DESC, z.id DESC');
        $stmt->execute([$this->orgId, $projektId]);
        return $stmt->fetchAll();
    }

    public function zeitErfassen(int $projektId, int $benutzerId, string $datum, string $stunden, string $text): int
    {
        $this->nachId($projektId) ?? throw new EingabeFehler('Projekt nicht gefunden.');
        $datum = datumEingabe($datum, 'Datum', true);
        $h = (float)str_replace(',', '.', trim($stunden));
        if (!preg_match('/^\d{1,3}([.,]\d{1,2})?$/', trim($stunden)) || $h <= 0 || $h > 24) {
            throw new EingabeFehler('Die Stunden müssen zwischen 0,01 und 24 liegen (z. B. 1,5).');
        }
        $text = trim($text);
        if (mb_strlen($text) > 255) {
            throw new EingabeFehler('Die Beschreibung ist zu lang (höchstens 255 Zeichen).');
        }
        $this->pdo->prepare('INSERT INTO kbs_zeiten (org_id, projekt_id, benutzer_id, datum, stunden, `text`) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $projektId, $benutzerId, $datum, Tresor::zu($this->orgId, number_format($h, 2, '.', '')), Tresor::zu($this->orgId, $text)]);
        return (int)$this->pdo->lastInsertId();
    }

    public function zeitLoeschen(int $id): void
    {
        $stmt = $this->pdo->prepare('SELECT abgerechnet_rechnung_id FROM kbs_zeiten WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $z = $stmt->fetch() ?: throw new EingabeFehler('Zeiteintrag nicht gefunden.');
        if ($z['abgerechnet_rechnung_id'] !== null) {
            throw new EingabeFehler('Bereits abgerechnete Zeiten können nicht gelöscht werden.');
        }
        $this->pdo->prepare('DELETE FROM kbs_zeiten WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    public function offeneZeiten(int $projektId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_zeiten WHERE org_id = ? AND projekt_id = ? AND abgerechnet_rechnung_id IS NULL ORDER BY datum, id');
        $stmt->execute([$this->orgId, $projektId]);
        return $stmt->fetchAll();
    }
}
