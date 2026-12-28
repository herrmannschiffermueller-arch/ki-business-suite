<?php
/**
 * Kampagne „Bestandskunden ansprechen“: Kunden ohne aktuellen Auftrag vorschlagen, daraus eine Kampagne machen und nach
 * sieben Tagen eine Anrufliste. Nur für Pilotbetriebe (Schalter in der Plattform-Verwaltung).
 */
final class Bestandskunden
{
    /** möglich = darf angeschrieben werden, klaeren = Werbestatus oder E-Mail fehlt, datum_fehlt = Kunde ohne bekannten Auftrag */
    public const GRUPPEN = ['moeglich', 'klaeren', 'datum_fehlt'];
    public const MONATE_STANDARD = 12;
    public const MONATE_MIN = 3;
    public const MONATE_MAX = 36;
    /** So lange nach einer Mail oder „Überspringen“ kein neuer Vorschlag */
    public const PAUSE_MONATE = 6;
    public const ANRUF_NACH_TAGEN = 7;
    public const ANRUF = ['erreicht' => 'Erreicht', 'nicht_erreicht' => 'Nicht erreicht', 'chance' => 'Verkaufschance', 'keine_anrufe' => 'Möchte keine Anrufe'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Pilotschalter an und Marketing im Paket (für den angemeldeten Benutzer: nicht gesperrt). */
    public static function pilot(array $org): bool
    {
        return (int)($org['mkt_pilot'] ?? 0) === 1 && Apps::an($org, 'marketing');
    }

    /** Zeitraum aus dem Monats-Workflow, sonst der Standard. */
    public function monateVorgabe(): int
    {
        foreach ((new WorkflowDefinitionen($this->pdo, $this->orgId))->liste() as $d) {
            if ($d['ausloeser'] === 'marketing_bestandskunden') {
                return max(self::MONATE_MIN, min(self::MONATE_MAX, (int)($d['parameter']['monate'] ?? self::MONATE_STANDARD)));
            }
        }
        return self::MONATE_STANDARD;
    }

    /** Datum vor so vielen Monaten; am Monatsende der letzte Tag des Zielmonats. */
    public static function vorMonaten(string $datum, int $monate): string
    {
        $d = new DateTimeImmutable($datum);
        $ziel = $d->modify('first day of this month')->modify("-$monate months");
        return $ziel->format('Y-m-') . sprintf('%02d', min((int)$d->format('d'), (int)$ziel->format('t')));
    }

    /**
     * Kunden ohne Auftrag seit $monate Monaten, je Kunde (Firma samt ihren Personen oder Person ohne Firma) ein Eintrag.
     *
     * Letzter Auftrag = jüngstes Datum aus gültigen Rechnungen, dem Feld „Letzter Auftrag am“ und gewonnenen Verkaufschancen.
     * Nicht vorgeschlagen: offene Verkaufschance, nicht abgeschlossenes Projekt, überfällige Rechnung, Marketing-Mail oder
     * Entscheidung über einen Vorschlag in den letzten sechs Monaten, Widerspruch.
     *
     * @return array{moeglich:list<array>, klaeren:list<array>, datum_fehlt:list<array>} je Eintrag kunde_id, name, empfaenger_id,
     *   empfaenger, email, status, letzter, grund, personen (wählbare Empfänger: Kontakt-ID => „Name (E-Mail)“)
     */
    public function treffer(int $monate, string $heute): array
    {
        if ($monate < self::MONATE_MIN || $monate > self::MONATE_MAX) {
            throw new EingabeFehler('Bitte ' . self::MONATE_MIN . ' bis ' . self::MONATE_MAX . ' Monate wählen.');
        }
        $grenze = self::vorMonaten($heute, $monate);
        ['kontakte' => $kontakte, 'gruppen' => $gruppen, 'letzter' => $letzter, 'aus' => $aus] = $this->auftragslage($heute);
        $kunde = fn(?int $id): int => isset($kontakte[(int)$id]) ? (int)($kontakte[(int)$id]['firma_id'] ?: $id) : 0;
        $pause = self::vorMonaten($heute, self::PAUSE_MONATE) . ' 23:59:59';
        foreach ([
            ["SELECT kontakt_id FROM kbs_projekte WHERE org_id = ? AND status <> 'abgeschlossen' AND kontakt_id IS NOT NULL", []],
            ["SELECT kontakt_id FROM kbs_mkt_vorschlaege WHERE org_id = ? AND entschieden_am > ? AND (entscheidung <> 'angenommen' OR kampagne_id IS NULL)", [$pause]],
            // Angenommen zählt, solange die Mail noch hinausgehen kann; wer entfernt oder ausgelassen wurde, ist danach wieder dabei
            ["SELECT e.kontakt_id FROM kbs_mkt_empfaenger e JOIN kbs_mkt_kampagnen k ON k.id = e.kampagne_id AND k.org_id = e.org_id
                WHERE e.org_id = ? AND k.anlass <> '' AND k.erstellt_am > ? AND e.kontakt_id IS NOT NULL
                AND (e.status IN ('neu','entwurf','fehler') OR (e.status = 'ausgelassen' AND k.status = 'entwurf'))", [$pause]],
            ['SELECT kontakt_id FROM kbs_mkt_empfaenger WHERE org_id = ? AND kontakt_id IS NOT NULL AND GREATEST(gesendet_am, COALESCE(followup_am, gesendet_am)) > ?', [$pause]],
        ] as [$sql, $werte]) {
            foreach ($this->zeilen($sql, $werte) as $z) {
                $aus[$kunde((int)$z['kontakt_id'])] = true;
            }
        }
        // Teilen sich zwei Kunden ein Postfach, bekommt es nur eine Mail: Diese Adressen sind für alle Kunden belegt
        $belegt = [];
        foreach ($this->zeilen("SELECT e.email FROM kbs_mkt_empfaenger e JOIN kbs_mkt_kampagnen k ON k.id = e.kampagne_id AND k.org_id = e.org_id
                WHERE e.org_id = ? AND (GREATEST(e.gesendet_am, COALESCE(e.followup_am, e.gesendet_am)) > ?
                OR (k.anlass <> '' AND k.erstellt_am > ? AND e.status IN ('neu','entwurf','fehler')))", [$pause, $pause]) as $z) {
            $belegt[mb_strtolower(trim((string)$z['email']))] = true;
        }

        $status = (new Werbestatus($this->pdo, $this->orgId))->statusListe('mail', array_values(array_unique(array_filter(array_map(fn(array $k) => trim((string)$k['email']), $kontakte)))));
        $erg = array_fill_keys(self::GRUPPEN, []);
        foreach ($gruppen as $kundeId => $ids) {
            $daten = array_intersect_key($letzter, array_flip($ids));
            $datum = $daten === [] ? null : max($daten);
            if (isset($aus[$kundeId]) || ($datum !== null && $datum > $grenze) || ($datum === null && array_filter($ids, fn(int $id) => (int)$kontakte[$id]['kunde'] === 1) === [])) {
                continue;
            }
            // Reihenfolge der Empfänger: Kontakt mit dem jüngsten Auftrag, Firma, übrige nach Name
            $rang = fn(int $id): array => [$datum !== null && ($daten[$id] ?? '') === $datum ? 0 : 1, $kontakte[$id]['typ'] === 'firma' ? 0 : 1, mb_strtolower(Kontakte::name($kontakte[$id]))];
            usort($ids, fn(int $a, int $b) => $rang($a) <=> $rang($b));
            $mitMail = array_values(array_filter($ids, fn(int $id) => trim((string)$kontakte[$id]['email']) !== ''));
            $frei = array_values(array_filter($mitMail, fn(int $id) => !isset($belegt[mb_strtolower(trim((string)$kontakte[$id]['email']))])));
            if ($mitMail !== [] && $frei === []) {
                continue;
            }
            $mitMail = $frei;
            $je = fn(callable $passt): array => array_values(array_filter($mitMail, fn(int $id) => $passt($status[trim((string)$kontakte[$id]['email'])])));
            $erlaubt = $je(fn(string $s) => !in_array($s, ['ungeklaert', 'widersprochen'], true));
            $offen = $je(fn(string $s) => $s === 'ungeklaert');
            if ($mitMail !== [] && $erlaubt === [] && $offen === []) {
                continue; // alle haben widersprochen
            }
            $wahl = $erlaubt ?: $offen;
            $empf = $wahl === [] ? null : $kontakte[$wahl[0]];
            [$gruppe, $grund] = match (true) {
                $datum === null => ['datum_fehlt', 'kein Auftrag bekannt'],
                $empf === null => ['klaeren', 'E-Mail fehlt'],
                $erlaubt === [] => ['klaeren', 'Werbestatus ungeklärt'],
                default => ['moeglich', 'letzter Auftrag ' . datumDe($datum)],
            };
            $erg[$gruppe][] = ['kunde_id' => $kundeId, 'name' => Kontakte::name($kontakte[$kundeId] ?? $kontakte[$ids[0]]),
                'empfaenger_id' => $empf === null ? null : (int)$empf['id'], 'empfaenger' => $empf === null ? '' : Kontakte::name($empf),
                'email' => $empf === null ? '' : trim((string)$empf['email']), 'status' => $empf === null ? 'ungeklaert' : $status[trim((string)$empf['email'])],
                'letzter' => $datum, 'grund' => $grund,
                'personen' => array_combine($wahl, array_map(fn(int $id) => Kontakte::name($kontakte[$id]) . ' (' . trim((string)$kontakte[$id]['email']) . ')', $wahl))];
        }
        foreach ($erg as &$liste) {
            usort($liste, fn(array $a, array $b) => [$b['letzter'] ?? '', mb_strtolower($a['name'])] <=> [$a['letzter'] ?? '', mb_strtolower($b['name'])]);
        }
        unset($liste);
        return $erg;
    }

    /**
     * Kontakte, ihre Kunden (Firma samt Personen), das jüngste Auftragsdatum je Kontakt und die Kunden mit offener Chance oder überfälliger Rechnung.
     * @return array{kontakte:array<int, array>, gruppen:array<int, list<int>>, letzter:array<int, string>, aus:array<int, bool>}
     */
    private function auftragslage(string $heute): array
    {
        $kontakte = [];
        $gruppen = []; // Kunden-ID => Kontakt-IDs, die Firma zuerst
        foreach ($this->zeilen('SELECT id, typ, firma_id, anrede, vorname, nachname, firmenname, email, kunde, letzter_auftrag_am FROM kbs_kontakte WHERE org_id = ? ORDER BY (firma_id IS NOT NULL), id') as $k) {
            $kontakte[(int)$k['id']] = $k;
            $gruppen[(int)($k['firma_id'] ?: $k['id'])][] = (int)$k['id'];
        }
        $kunde = fn(?int $id): int => isset($kontakte[(int)$id]) ? (int)($kontakte[(int)$id]['firma_id'] ?: $id) : 0;

        // Jüngster Auftrag je Kontakt, dazu die Ausschlüsse je Kunde
        $letzter = array_filter(array_map(fn(array $k) => $k['letzter_auftrag_am'], $kontakte));
        $merke = function (?int $id, string $datum) use (&$letzter): void {
            $letzter[(int)$id] = max($letzter[(int)$id] ?? '', $datum);
        };
        $aus = [];
        foreach ((new Rechnungen($this->pdo, $this->orgId))->gueltige() as $r) {
            $merke($r['kontakt_id'], $r['datum']);
            if ($r['status'] === 'offen' && $r['faellig_am'] < $heute) {
                $aus[$kunde($r['kontakt_id'])] = true;
            }
        }
        foreach ($this->zeilen("SELECT c.kontakt_id, c.ansprechpartner_id, c.phase, COALESCE((SELECT DATE(MAX(p.zeitpunkt)) FROM kbs_crm_phasen p
                WHERE p.chance_id = c.id AND p.nach = 'gewonnen'), DATE(c.geaendert_am)) AS am FROM kbs_crm_chancen c WHERE c.org_id = ? AND c.phase <> 'verloren'") as $c) {
            foreach (array_filter([$c['kontakt_id'], $c['ansprechpartner_id']]) as $id) {
                if ($c['phase'] === 'gewonnen') {
                    $merke((int)$id, $c['am']);
                } else {
                    $aus[$kunde((int)$id)] = true;
                }
            }
        }
        return ['kontakte' => $kontakte, 'gruppen' => $gruppen, 'letzter' => $letzter, 'aus' => $aus];
    }

    /**
     * Jüngster bekannter Auftrag des Kunden, zu dem der Kontakt gehört.
     * @param list<int> $kontaktIds
     * @return array<int, ?string> Kontakt => Datum
     */
    public function letzteAuftraege(array $kontaktIds, string $heute): array
    {
        ['kontakte' => $kontakte, 'gruppen' => $gruppen, 'letzter' => $letzter] = $this->auftragslage($heute);
        $erg = [];
        foreach ($kontaktIds as $id) {
            $kunde = (int)(($kontakte[$id]['firma_id'] ?? null) ?: $id);
            $daten = array_intersect_key($letzter, array_flip($gruppen[$kunde] ?? []));
            $erg[$id] = $daten === [] ? null : max($daten);
        }
        return $erg;
    }

    // ---------- Entscheidungen ----------

    /**
     * Vorschlag annehmen: legt eine Kampagne in Vorbereitung an (Entwürfe und Freigabe wie immer) und löst die Pause der Kunden aus.
     * Prüft alles gegen die aktuellen Treffer; stimmt etwas nicht, entsteht nichts.
     *
     * @param array<int, int> $auswahl Kunde => Empfänger (Kontakt-IDs)
     * @return int Kampagne
     */
    public function annehmen(array $auswahl, string $anlass, string $anlassText, int $monate, int $benutzerId, string $heute): int
    {
        $a = MarketingAnlaesse::nach($anlass) ?? throw new EingabeFehler('Bitte einen Anlass wählen.');
        $text = $a['text'];
        if ($anlass === 'neutral') {
            $anlassText = trim((string)preg_replace('/\s+/u', ' ', $anlassText));
            if ($anlassText === '' || mb_strlen($anlassText) > 500) {
                throw new EingabeFehler('Bitte den eigenen Anlass in einem Satz eintragen (höchstens 500 Zeichen).');
            }
            $text = str_replace(MarketingAnlaesse::LUECKE, $anlassText . (preg_match('/[.!?]$/u', $anlassText) ? '' : '.'), $text);
        }
        if ($auswahl === [] || count($auswahl) > Marketing::MAX_EMPFAENGER) {
            throw new EingabeFehler('Bitte 1 bis ' . Marketing::MAX_EMPFAENGER . ' Kunden auswählen.');
        }
        $this->pdo->beginTransaction();
        try {
            // Sperre zuerst: Ein zweiter Klick wartet hier und sieht danach die Entscheidung des ersten
            $stmt = $this->pdo->prepare('SELECT id FROM kbs_organisationen WHERE id = ? FOR UPDATE');
            $stmt->execute([$this->orgId]);
            $stmt->fetchAll();
            if (!self::pilot((new Organisationen($this->pdo))->nachId($this->orgId) ?? [])) {
                throw new EingabeFehler('Bestandskunden-Vorschläge sind für eure Organisation nicht freigeschaltet.');
            }
            $treffer = $this->treffer($monate, $heute);
            $moeglich = array_column($treffer['moeglich'], null, 'kunde_id');
            $klaeren = array_column($treffer['klaeren'], null, 'kunde_id');
            foreach ($auswahl as $kunde => $empfaenger) {
                if (isset($klaeren[$kunde])) {
                    throw new EingabeFehler('„' . $klaeren[$kunde]['name'] . '“: ' . $klaeren[$kunde]['grund'] . '. Bitte zuerst klären.');
                }
                if (!isset($moeglich[$kunde])) {
                    throw new EingabeFehler('Mindestens ein ausgewählter Kunde wird nicht mehr vorgeschlagen. Bitte die Vorschläge neu laden.');
                }
                if (!isset($moeglich[$kunde]['personen'][(int)$empfaenger])) {
                    throw new EingabeFehler('„' . $moeglich[$kunde]['name'] . '“: Bitte einen Empfänger wählen, der Werbung per E-Mail bekommen darf.');
                }
            }
            $m = new Marketing($this->pdo, $this->orgId);
            $id = $m->kampagneSpeichern(null, ['name' => 'Bestandskunden: ' . $a['name'] . ' ' . (new DateTimeImmutable($heute))->format('m/Y'),
                'briefing' => 'Kunden, die seit mindestens ' . $monate . ' Monaten keinen Auftrag erteilt haben, wieder ansprechen. Anlass: ' . ($anlass === 'neutral' ? $anlassText : $a['name']) . '. Freundlich, kurz und ohne Druck.',
                'betreff_vorlage' => $a['betreff'], 'text_vorlage' => $text], $benutzerId);
            $jetzt = $heute . ' ' . date('H:i:s');
            $this->pdo->prepare('UPDATE kbs_mkt_kampagnen SET anlass = ?, erstellt_am = ? WHERE id = ? AND org_id = ?')->execute([$anlass, $jetzt, $id, $this->orgId]);
            $m->kontakteHinzufuegen($id, array_map('intval', array_values($auswahl)));
            $this->vermerken(array_map('intval', array_keys($auswahl)), 'angenommen', $jetzt, $benutzerId, $id);
            $this->pdo->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Kunden in den nächsten sechs Monaten nicht mehr vorschlagen. Gibt zurück, wie viele es waren. */
    public function ueberspringen(array $kundeIds, int $benutzerId, string $heute): int
    {
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $ids = array_values(array_filter(array_unique(array_map('intval', $kundeIds)), fn(int $id) => $kontakte->nachId($id) !== null));
        $this->vermerken($ids, 'uebersprungen', $heute . ' ' . date('H:i:s'), $benutzerId, null);
        return count($ids);
    }

    /** Mail an diesen Kontakt ist hinaus: Die Pause des Kunden übersteht das Löschen der Person und das Zurückspielen einer Sicherung. */
    public function angeschrieben(int $kontaktId, string $am): void
    {
        $k = (new Kontakte($this->pdo, $this->orgId))->nachId($kontaktId);
        if ($k !== null) {
            $this->vermerken([(int)($k['firma_id'] ?: $k['id'])], 'angeschrieben', $am, 0, null);
        }
    }

    private function vermerken(array $kundeIds, string $entscheidung, string $am, int $benutzerId, ?int $kampagneId): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO kbs_mkt_vorschlaege (org_id, kontakt_id, entscheidung, entschieden_am, benutzer_id, kampagne_id) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($kundeIds as $id) {
            $stmt->execute([$this->orgId, $id, $entscheidung, $am, $benutzerId ?: null, $kampagneId]);
        }
    }

    /**
     * Was hat die Kampagne gebracht? Folgeauftrag = Verkaufschance aus der Kampagne mit gestellter, nicht aufgehobener Rechnung.
     * Übersprungene zählen zur nächsten Kampagne nach der Entscheidung.
     * @return array{angenommen:int, uebersprungen:int, chancen:int, auftraege:int}
     */
    public function ergebnis(int $kampagneId): array
    {
        $zahl = fn(string $sql, array $w): int => (int)array_values($this->zeilen($sql, $w)[0])[0];
        $chancen = array_map('intval', array_column($this->zeilen('SELECT DISTINCT chance_id FROM kbs_mkt_empfaenger WHERE org_id = ? AND kampagne_id = ? AND chance_id IS NOT NULL', [$kampagneId]), 'chance_id'));
        $mitRechnung = array_map('intval', array_column((new Rechnungen($this->pdo, $this->orgId))->gueltige(), 'chance_id'));
        return [
            'angenommen' => $zahl("SELECT COUNT(*) FROM kbs_mkt_vorschlaege WHERE org_id = ? AND kampagne_id = ? AND entscheidung = 'angenommen'", [$kampagneId]),
            'uebersprungen' => $zahl("SELECT COUNT(*) FROM kbs_mkt_vorschlaege v JOIN kbs_mkt_kampagnen k ON k.org_id = v.org_id
                WHERE v.org_id = ? AND k.id = ? AND v.entscheidung = 'uebersprungen' AND v.entschieden_am <= k.erstellt_am
                AND v.entschieden_am > COALESCE((SELECT MAX(x.erstellt_am) FROM kbs_mkt_kampagnen x WHERE x.org_id = k.org_id AND x.anlass <> '' AND x.id < k.id), '1000-01-01')", [$kampagneId]),
            'chancen' => count($chancen),
            'auftraege' => count(array_intersect($chancen, $mitRechnung)),
        ];
    }

    // ---------- Anrufliste ----------

    /** Kampagne aus einem Vorschlag (mit Anlass) oder Eingabefehler. */
    private function anlassKampagne(int $id): array
    {
        $k = (new Marketing($this->pdo, $this->orgId))->kampagne($id);
        return $k !== null && $k['anlass'] !== '' ? $k : throw new EingabeFehler('Kampagne nicht gefunden.');
    }

    /**
     * Versendete Kampagnen aus Vorschlägen, bei denen nach sieben Tagen etwas zu tun ist: abgleichen, wer sich gemeldet hat, oder anrufen.
     * @return list<array<string, mixed>>
     */
    public function anruflisteFaellig(string $heute): array
    {
        $grenze = (new DateTimeImmutable($heute))->modify('-' . self::ANRUF_NACH_TAGEN . ' days')->format('Y-m-d') . ' 23:59:59';
        $kampagnen = $this->zeilen("SELECT * FROM kbs_mkt_kampagnen k WHERE org_id = ? AND anlass <> '' AND status = 'versendet' AND gesendet_am <= ?
            AND EXISTS (SELECT 1 FROM kbs_mkt_empfaenger e WHERE e.kampagne_id = k.id AND e.status = 'gesendet') ORDER BY gesendet_am, id", [$grenze]);
        return array_values(array_filter($kampagnen, fn(array $k) => $k['abgleich_am'] === null || $this->anrufliste((int)$k['id']) !== []));
    }

    /**
     * „Wer hat sich schon gemeldet?“ – vermerkt die Antworten und gibt danach die Anrufliste frei.
     * @param array<int|string> $gemeldeteEmpfaenger
     * @return list<int> neu vermerkte Empfänger (für den Workflow „Antwort auf eine Kampagne“)
     */
    public function abgleich(int $kampagneId, array $gemeldeteEmpfaenger, int $benutzerId): array
    {
        $this->anlassKampagne($kampagneId);
        $m = new Marketing($this->pdo, $this->orgId);
        $eigene = array_map('intval', array_column($m->empfaenger($kampagneId, 'gesendet'), 'id'));
        $neu = array_values(array_filter(array_intersect($eigene, array_map('intval', $gemeldeteEmpfaenger)), fn(int $id) => $m->antwortErhalten($id, $benutzerId)));
        $this->pdo->prepare('UPDATE kbs_mkt_kampagnen SET abgleich_am = ? WHERE id = ? AND org_id = ?')->execute([date('Y-m-d H:i:s'), $kampagneId, $this->orgId]);
        return $neu;
    }

    /**
     * Wen dürfen wir anrufen? Gesendet, ohne Antwort und Abmeldung, noch nicht erledigt und mit erlaubter Nummer. Leer vor dem Abgleich.
     * @return list<array{id:int, name:string, kontakt_id:int, nummer:string, anruf:?string, anruf_am:?string}>
     */
    public function anrufliste(int $kampagneId): array
    {
        $empfaenger = $this->zeilen("SELECT e.* FROM kbs_mkt_empfaenger e JOIN kbs_mkt_kampagnen k ON k.id = e.kampagne_id AND k.org_id = e.org_id
            WHERE e.org_id = ? AND k.id = ? AND k.anlass <> '' AND k.abgleich_am IS NOT NULL AND e.status = 'gesendet' AND e.geantwortet_am IS NULL
            AND e.kontakt_id IS NOT NULL AND (e.anruf IS NULL OR e.anruf = 'nicht_erreicht') ORDER BY e.id", [$kampagneId]);
        if ($empfaenger === []) {
            return [];
        }
        $gesperrt = (new Marketing($this->pdo, $this->orgId))->gesperrteAus(array_column($empfaenger, 'email'));
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $werbestatus = new Werbestatus($this->pdo, $this->orgId);
        $liste = [];
        foreach ($empfaenger as $e) {
            $kontakt = $kontakte->nachId((int)$e['kontakt_id']);
            $nummer = $kontakt === null || in_array($e['email'], $gesperrt, true) ? null : $werbestatus->anrufNummer($kontakt);
            if ($nummer !== null) {
                $liste[] = ['id' => (int)$e['id'], 'name' => (string)$e['name'], 'kontakt_id' => (int)$e['kontakt_id'], 'nummer' => $nummer,
                    'anruf' => $e['anruf'], 'anruf_am' => $e['anruf_am']];
            }
        }
        return $liste;
    }

    /** Ergebnis eines Anrufs (Schlüssel aus ANRUF). „Keine Anrufe“ gilt als Widerspruch für alle Nummern des Kontakts. */
    public function anrufVermerken(int $empfaengerId, string $ergebnis, int $benutzerId): void
    {
        if (!isset(self::ANRUF[$ergebnis])) {
            throw new EingabeFehler('Bitte ein Ergebnis des Anrufs wählen.');
        }
        $m = new Marketing($this->pdo, $this->orgId);
        $this->pdo->beginTransaction();
        try {
            // Sperre: Ein doppelter Klick auf „Verkaufschance“ wartet und sieht dann die vorhandene
            $stmt = $this->pdo->prepare('SELECT id FROM kbs_mkt_empfaenger WHERE id = ? AND org_id = ? FOR UPDATE');
            $stmt->execute([$empfaengerId, $this->orgId]);
            $stmt->fetchAll();
            $e = $m->empfaengerNachId($empfaengerId) ?? throw new EingabeFehler('Empfänger nicht gefunden.');
            $this->anlassKampagne((int)$e['kampagne_id']);
            if ($e['status'] !== 'gesendet' || !$e['kontakt_id']) {
                throw new EingabeFehler('Zu diesem Empfänger lässt sich kein Anruf vermerken.');
            }
            if ($ergebnis === 'chance' && $e['chance_id'] !== null) {
                $this->pdo->commit();
                return;
            }
            if ($ergebnis === 'chance') {
                $m->chanceAnlegen($empfaengerId, $benutzerId);
            } elseif ($ergebnis === 'keine_anrufe') {
                (new Werbestatus($this->pdo, $this->orgId))->setzen((int)$e['kontakt_id'], 'telefon',
                    ['status' => 'widersprochen', 'quelle' => 'Im Telefonat gesagt', 'stand_am' => date('Y-m-d')], $benutzerId);
            }
            $this->pdo->prepare('UPDATE kbs_mkt_empfaenger SET anruf = ?, anruf_am = ? WHERE id = ? AND org_id = ?')->execute([$ergebnis, date('Y-m-d H:i:s'), $empfaengerId, $this->orgId]);
            (new Crm($this->pdo, $this->orgId))->aktivitaetAnlegen(['art' => 'anruf', 'kontakt_id' => (int)$e['kontakt_id'], 'text' => 'Anruf nach der Marketing-Mail: ' . self::ANRUF[$ergebnis] . '.'], $benutzerId);
            $this->pdo->commit();
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        }
    }

    private function zeilen(string $sql, array $werte = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$this->orgId, ...$werte]);
        return $stmt->fetchAll();
    }
}
