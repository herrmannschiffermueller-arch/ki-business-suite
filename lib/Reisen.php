<?php
declare(strict_types=1);

/**
 * App „Reisekosten“: Reisen, Posten und Belege einer Organisation.
 *
 * Mitglieder sehen und ändern nur eigene Reisen; Administratoren alle und erfassen auch für Personen ohne Anmeldung.
 * Ändern lässt sich eine Reise nur als Entwurf oder nach dem Zurückgeben. Texte und IBAN sind verschlüsselt (Tresor),
 * Beträge stehen als ganze Cent in der Datenbank. Einreichen und Freigabe: ReiseAblauf.
 */
final class Reisen
{
    public const PERSONENARTEN = ['arbeitnehmer' => 'Arbeitnehmer', 'unternehmer' => 'Unternehmer/Inhaber', 'sonstige' => 'Ehrenamtliche/Sonstige'];
    public const STATUS = ['entwurf' => 'Entwurf', 'eingereicht' => 'Eingereicht', 'zurueck' => 'Zurückgegeben', 'freigegeben' => 'Freigegeben', 'erledigt' => 'Erledigt'];
    public const STANDARD = ['km_pkw' => 30, 'km_motor' => 20, 'vma_8h' => 1400, 'vma_24h' => 2800, 'uebernachtung' => 2000, 'euer_konto_id' => null];
    public const UST_SAETZE = [7, 19];
    private const MAX_KM = 20000;
    private const GIBT_ES_NICHT = 'Diese Reise wurde nicht gefunden.';

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId, private bool $admin)
    {
    }

    // ---------- Einstellungen ----------

    /** @return array{km_pkw:int, km_motor:int, vma_8h:int, vma_24h:int, uebernachtung:int, euer_konto_id:?int} */
    public function einstellungen(): array
    {
        $stmt = $this->pdo->prepare('SELECT km_pkw, km_motor, vma_8h, vma_24h, uebernachtung, euer_konto_id FROM kbs_reise_einstellungen WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $z = $stmt->fetch();
        if (!$z) {
            return self::STANDARD;
        }
        $e = [];
        foreach (self::STANDARD as $feld => $standard) {
            $e[$feld] = $z[$feld] !== null ? (int)$z[$feld] : null;
        }
        return $e;
    }

    public function einstellungenSpeichern(array $d): void
    {
        $this->nurAdmin();
        $felder = ['km_pkw' => ['Kilometersatz Pkw', 500], 'km_motor' => ['Kilometersatz anderes Motorfahrzeug', 500], 'vma_8h' => ['Pauschale ab 8 Stunden', 20000],
            'vma_24h' => ['Pauschale für 24 Stunden', 20000], 'uebernachtung' => ['Übernachtungspauschale', 50000]];
        $werte = [];
        foreach ($felder as $feld => [$name, $max]) {
            $cent = self::betragAus($d[$feld] ?? '', $name);
            if ($cent > $max) {
                throw new EingabeFehler("„{$name}“ darf höchstens " . Geld::format($max) . ' € sein.');
            }
            $werte[] = $cent;
        }
        $konto = (int)($d['euer_konto_id'] ?? 0) ?: null;
        $this->pdo->prepare('INSERT INTO kbs_reise_einstellungen (org_id, km_pkw, km_motor, vma_8h, vma_24h, uebernachtung, euer_konto_id) VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE km_pkw = VALUES(km_pkw), km_motor = VALUES(km_motor), vma_8h = VALUES(vma_8h), vma_24h = VALUES(vma_24h),
                uebernachtung = VALUES(uebernachtung), euer_konto_id = VALUES(euer_konto_id)')
            ->execute([$this->orgId, ...$werte, $konto]);
    }

    // ---------- Reisen ----------

    public function nachId(int $id): ?array
    {
        $sql = 'SELECT * FROM kbs_reisen WHERE id = ? AND org_id = ?' . ($this->admin ? '' : ' AND benutzer_id = ?');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->admin ? [$id, $this->orgId] : [$id, $this->orgId, $this->benutzerId]);
        return $stmt->fetch() ?: null;
    }

    /** @param array{status?:string, von?:string, bis?:string} $filter von/bis beziehen sich auf das Reiseende */
    public function liste(array $filter = []): array
    {
        $wo = ['org_id = ?'];
        $werte = [$this->orgId];
        if (!$this->admin) {
            $wo[] = 'benutzer_id = ?';
            $werte[] = $this->benutzerId;
        }
        if (isset(self::STATUS[$filter['status'] ?? ''])) {
            $wo[] = 'status = ?';
            $werte[] = $filter['status'];
        }
        if (($filter['von'] ?? '') !== '') {
            $wo[] = 'ende >= ?';
            $werte[] = $filter['von'] . ' 00:00:00';
        }
        if (($filter['bis'] ?? '') !== '') {
            $wo[] = 'ende <= ?';
            $werte[] = $filter['bis'] . ' 23:59:59';
        }
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_reisen WHERE ' . implode(' AND ', $wo) . ' ORDER BY beginn DESC, id DESC');
        $stmt->execute($werte);
        return $stmt->fetchAll();
    }

    public function bearbeitbar(array $reise): bool
    {
        return in_array($reise['status'], ['entwurf', 'zurueck'], true) && ($this->admin || (int)$reise['benutzer_id'] === $this->benutzerId);
    }

    public function speichern(?int $id, array $d): int
    {
        $alt = $id !== null ? $this->offene($id) : null;
        $text = static function (string $feld, string $name) use ($d): string {
            $wert = trim((string)($d[$feld] ?? ''));
            if ($wert === '' || mb_strlen($wert) > 200) {
                throw new EingabeFehler("Bitte „{$name}“ angeben (höchstens 200 Zeichen).");
            }
            return $wert;
        };
        $anlass = $text('anlass', 'Anlass');
        $ziel = $text('ziel', 'Ziel');
        $beginn = self::zeitpunkt($d['beginn'] ?? '', 'Beginn');
        $ende = self::zeitpunkt($d['ende'] ?? '', 'Ende');
        if ($ende < $beginn) {
            throw new EingabeFehler('Das Ende liegt vor dem Beginn.');
        }
        $land = strtoupper(trim((string)($d['land'] ?? 'DE'))) ?: 'DE';
        if (!preg_match('/^[A-Z]{2}$/', $land)) {
            throw new EingabeFehler('Bitte das Land als Kürzel aus zwei Buchstaben angeben, z. B. AT.');
        }
        $person = $this->person($alt, $d);
        $ohneAuszahlung = empty($d['ohne_auszahlung']) ? 0 : 1;
        if ($ohneAuszahlung && $person['personenart'] !== 'unternehmer') {
            throw new EingabeFehler('„Ohne Auszahlung“ gibt es nur für Unternehmer/Inhaber.');
        }
        if ($alt !== null && $person['personenart'] !== 'arbeitnehmer' && $this->hatArt($id, 'uebernachtung_pauschale')) {
            throw new EingabeFehler('Die Übernachtungspauschale gibt es nur für Arbeitnehmer. Bitte zuerst diesen Posten löschen.');
        }
        $mahlzeit = static fn(string $feld): int => max(0, min(60, (int)($d[$feld] ?? 0)));
        $ausland = static function (string $feld, string $name) use ($d, $land): ?int {
            return $land === 'DE' || trim((string)($d[$feld] ?? '')) === '' ? null : self::betragAus($d[$feld], $name);
        };
        $werte = $person + [
            'anlass' => Tresor::zu($this->orgId, $anlass), 'ziel' => Tresor::zu($this->orgId, $ziel), 'beginn' => $beginn, 'ende' => $ende, 'land' => $land,
            'projekt_id' => $this->eigene('kbs_projekte', $d['projekt_id'] ?? null), 'kontakt_id' => $this->eigene('kbs_kontakte', $d['kontakt_id'] ?? null),
            'ohne_auszahlung' => $ohneAuszahlung, 'ohne_uebernachtung' => empty($d['ohne_uebernachtung']) ? 0 : 1,
            'fruehstueck' => $mahlzeit('fruehstueck'), 'mittag' => $mahlzeit('mittag'), 'abend' => $mahlzeit('abend'),
            'vma_8h_ausland' => $ausland('vma_8h_ausland', 'Auslandssatz ab 8 Stunden'), 'vma_24h_ausland' => $ausland('vma_24h_ausland', 'Auslandssatz für 24 Stunden'),
        ];
        $werte['person_name'] = Tresor::zu($this->orgId, $werte['person_name']);
        $werte['iban'] = Tresor::zu($this->orgId, $werte['iban']);
        if ($alt === null) {
            $werte += ['org_id' => $this->orgId, 'grund' => '', 'freigegeben_name' => '', 'erstellt_von' => $this->benutzerId];
            $this->pdo->prepare('INSERT INTO kbs_reisen (' . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')
                ->execute(array_values($werte));
            return (int)$this->pdo->lastInsertId();
        }
        $this->pdo->prepare('UPDATE kbs_reisen SET ' . implode(' = ?, ', array_keys($werte)) . ' = ? WHERE id = ? AND org_id = ?')
            ->execute([...array_values($werte), $id, $this->orgId]);
        $this->verpflegungNeu($id);
        return $id;
    }

    public function loeschen(int $id): void
    {
        $r = $this->nachId($id) ?? throw new EingabeFehler(self::GIBT_ES_NICHT);
        if ($r['status'] !== 'entwurf') {
            throw new EingabeFehler('Löschen lassen sich nur Entwürfe.');
        }
        if ((int)$r['vorschuss_cent'] > 0) {
            throw new EingabeFehler('Zu dieser Reise gibt es einen Vorschuss. Bitte den Vorschuss zuerst entfernen.');
        }
        if ($r['erstellt_von'] !== null ? (int)$r['erstellt_von'] !== $this->benutzerId : !$this->admin) {
            throw new EingabeFehler('Löschen kann den Entwurf nur, wer ihn angelegt hat.');
        }
        foreach ($this->posten($id) as $p) {
            $this->dateienLoeschen($p);
        }
        $this->pdo->prepare('DELETE FROM kbs_reisen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /** Vorschuss eintragen (Betrag 0 entfernt ihn). Er bekommt die Nummer, damit sie im Verwendungszweck stehen kann. */
    public function vorschussSpeichern(int $id, string $betrag, string $datum, int $kontoId): void
    {
        $this->nurAdmin();
        $cent = self::betragAus($betrag, 'Vorschuss');
        $tag = $cent > 0 ? self::datum($datum, 'Datum des Vorschusses') : null;
        $this->pdo->beginTransaction();
        try {
            // Zeile sperren, damit keine Freigabe dazwischenkommt
            $this->pdo->prepare('SELECT id FROM kbs_reisen WHERE id = ? AND org_id = ? FOR UPDATE')->execute([$id, $this->orgId]);
            $r = $this->nachId($id) ?? throw new EingabeFehler(self::GIBT_ES_NICHT);
            if (in_array($r['status'], ['freigegeben', 'erledigt'], true)) {
                throw new EingabeFehler('Nach der Freigabe lässt sich der Vorschuss nicht mehr ändern. Bitte zuerst die Freigabe aufheben.');
            }
            $this->pdo->prepare('UPDATE kbs_reisen SET vorschuss_cent = ?, vorschuss_datum = ?, vorschuss_konto_id = ? WHERE id = ? AND org_id = ?')
                ->execute([$cent, $tag, $cent > 0 && $kontoId > 0 ? $kontoId : null, $id, $this->orgId]);
            if ($cent > 0) {
                $this->nummerVergeben($id);
            }
            (new ReiseBuchung($this->pdo, $this->orgId))->vorschuss(['id' => $id]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Vergibt „RK-00001-Jahr“ (Jahr des Reiseendes), falls die Reise noch keine Nummer hat. */
    public function nummerVergeben(int $id): string
    {
        $stmt = $this->pdo->prepare('SELECT nummer, ende FROM kbs_reisen WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $r = $stmt->fetch() ?: throw new EingabeFehler(self::GIBT_ES_NICHT);
        if ($r['nummer'] !== null) {
            return (string)$r['nummer'];
        }
        $jahr = (int)substr((string)$r['ende'], 0, 4);
        $nummer = sprintf('RK-%05d-%d', Zaehler::naechste($this->pdo, $this->orgId, 'reise', $jahr), $jahr);
        $this->pdo->prepare('UPDATE kbs_reisen SET nummer = ? WHERE id = ? AND org_id = ? AND nummer IS NULL')->execute([$nummer, $id, $this->orgId]);
        return $nummer;
    }

    /**
     * Dreimonatsfrist (§ 9 Abs. 4a EStG): Dauert der Einsatz am selben Ziel länger als drei Monate, gibt es keine
     * Verpflegungspauschale mehr; nach mindestens vier Wochen Pause beginnt die Frist neu. Nur ein Hinweis, die Suite
     * kennt weder die Arbeitstage je Woche noch die genaue Tätigkeitsstätte.
     */
    public function dreimonatsHinweis(array $reise): ?string
    {
        $gleich = static fn(array $r): bool => $reise['benutzer_id'] !== null ? (int)$r['benutzer_id'] === (int)$reise['benutzer_id']
            : ($r['benutzer_id'] === null && mb_strtolower((string)$r['person_name']) === mb_strtolower((string)$reise['person_name']));
        $ziel = mb_strtolower(trim((string)$reise['ziel']));
        $beginn = (string)$reise['beginn'];
        $erster = $beginn;
        foreach ($this->liste() as $r) {
            // liste() ist nach Beginn absteigend sortiert: rückwärts die Kette ohne vier Wochen Pause verfolgen
            if ((string)$r['beginn'] < $erster && $gleich($r) && mb_strtolower(trim((string)$r['ziel'])) === $ziel
                && (new DateTimeImmutable(substr((string)$r['ende'], 0, 10)))->modify('+28 days')->format('Y-m-d') >= substr($erster, 0, 10)) {
                $erster = (string)$r['beginn'];
            }
        }
        $grenze = (new DateTimeImmutable(substr($erster, 0, 10)))->modify('+3 months')->format('Y-m-d');
        return substr((string)$reise['ende'], 0, 10) < $grenze ? null
            : 'Dreimonatsfrist: Zum Ziel „' . $reise['ziel'] . '“ gibt es seit dem ' . date('d.m.Y', strtotime($erster))
                . ' Reisen ohne vier Wochen Pause. Nach drei Monaten steht in der Regel keine Verpflegungspauschale mehr zu. Bitte prüfen.';
    }

    /** Kurze Reise über Mitternacht ohne Häkchen: Die Pauschale zählt dann An- und Abreisetag. */
    public function mitternachtHinweis(array $reise): ?string
    {
        [$von, $bis] = [strtotime((string)$reise['beginn']), strtotime((string)$reise['ende'])];
        return (int)$reise['ohne_uebernachtung'] === 1 || date('Y-m-d', $von) === date('Y-m-d', $bis) || $bis - $von >= 86400 ? null
            : 'Die Reise geht über Mitternacht und dauert weniger als 24 Stunden. Ohne Übernachtung bitte das Häkchen „ohne Übernachtung“ setzen, sonst werden zwei Tage gerechnet.';
    }

    // ---------- Posten ----------

    /** Posten einer sichtbaren Reise, jeweils mit 'steuer' (Satz => Cent) und 'belege' (id, name, mime, sha256). */
    public function posten(int $reiseId): array
    {
        if ($this->nachId($reiseId) === null) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_reise_posten WHERE reise_id = ? AND org_id = ? ORDER BY datum, id');
        $stmt->execute([$reiseId, $this->orgId]);
        $posten = $stmt->fetchAll();
        $belege = $this->pdo->prepare('SELECT id, name, mime, sha256 FROM kbs_reise_belege WHERE posten_id = ? AND org_id = ? ORDER BY id');
        foreach ($posten as &$p) {
            $p['steuer'] = self::steuerAus((string)$p['steuer']);
            $belege->execute([$p['id'], $this->orgId]);
            $p['belege'] = $belege->fetchAll();
        }
        return $posten;
    }

    public function postenSpeichern(int $reiseId, ?int $postenId, array $d): int
    {
        $reise = $this->offene($reiseId);
        $alt = null;
        if ($postenId !== null) {
            $alt = $this->einPosten($reiseId, $postenId);
            if ($alt['fahrt_id'] !== null) {
                throw new EingabeFehler('Dieser Posten stammt aus dem Fahrtenbuch. Bitte die Fahrt dort berichtigen, den Posten löschen und neu übernehmen.');
            }
        }
        $art = (string)($d['art'] ?? '');
        if (!isset(ReiseRechner::ARTEN[$art])) {
            throw new EingabeFehler('Bitte eine Kostenart wählen.');
        }
        $beschreibung = trim((string)($d['text'] ?? ''));
        if (mb_strlen($beschreibung) > 200) {
            throw new EingabeFehler('Die Beschreibung ist zu lang (höchstens 200 Zeichen).');
        }
        $w = ['art' => $art, 'menge' => 0, 'satz_cent' => 0, 'betrag_cent' => 0, 'steuer' => '', 'original_betrag' => null, 'waehrung' => 'EUR',
            'auslandsbeleg' => 0, 'firma_bezahlt' => 0];
        $steuerEingabe = array_filter((array)($d['steuer'] ?? []), fn($v) => trim((string)$v) !== '');
        $berechnet = in_array($art, ['km_pkw', 'km_motor', 'verpflegung', 'uebernachtung_pauschale'], true);
        if ($berechnet && $steuerEingabe !== []) {
            throw new EingabeFehler('Aus Kilometergeld und Pauschalen gibt es keine Vorsteuer.');
        }

        if ($art === 'km_pkw' || $art === 'km_motor') {
            $km = (int)($d['km'] ?? 0);
            if ($km < 1 || $km > self::MAX_KM) {
                throw new EingabeFehler('Bitte die gefahrenen Kilometer angeben (1 bis ' . self::MAX_KM . ').');
            }
            // Ein erfasster Posten behält seinen Satz, auch wenn die Einstellung sich ändert
            $satz = $alt !== null && $alt['art'] === $art ? (int)$alt['satz_cent'] : (int)$this->einstellungen()[$art];
            $w = ['menge' => $km, 'satz_cent' => $satz, 'betrag_cent' => $km * $satz] + $w;
            $datum = self::datum($d['datum'] ?? '', 'Datum');
        } elseif ($art === 'verpflegung') {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_reise_posten WHERE reise_id = ? AND org_id = ? AND art = 'verpflegung' AND id <> ?");
            $stmt->execute([$reiseId, $this->orgId, (int)$postenId]);
            if ((int)$stmt->fetchColumn() > 0) {
                throw new EingabeFehler('Die Verpflegungspauschale ist für diese Reise bereits erfasst.');
            }
            $betrag = $this->verpflegung($reise);
            if ($betrag <= 0) {
                throw new EingabeFehler('Für diese Reise ergibt sich keine Verpflegungspauschale (mehr als 8 Stunden Abwesenheit nötig).');
            }
            $w['betrag_cent'] = $betrag;
            $datum = substr((string)$reise['beginn'], 0, 10);
        } elseif ($art === 'uebernachtung_pauschale') {
            if ($reise['personenart'] !== 'arbeitnehmer') {
                throw new EingabeFehler('Die Übernachtungspauschale gibt es nur für Arbeitnehmer. Bitte nach Beleg abrechnen.');
            }
            $naechte = (int)($d['naechte'] ?? 0);
            $moeglich = (int)(new DateTimeImmutable(substr((string)$reise['beginn'], 0, 10)))->diff(new DateTimeImmutable(substr((string)$reise['ende'], 0, 10)))->days;
            if ($naechte < 1 || $naechte > $moeglich) {
                throw new EingabeFehler("Die Zahl der Übernachtungen muss zwischen 1 und $moeglich liegen (nach Beginn und Ende der Reise).");
            }
            $satz = $alt !== null && $alt['art'] === $art ? (int)$alt['satz_cent'] : (int)$this->einstellungen()['uebernachtung'];
            $w = ['menge' => $naechte, 'satz_cent' => $satz, 'betrag_cent' => $naechte * $satz] + $w;
            $datum = self::datum($d['datum'] ?? '', 'Datum');
        } else {
            $datum = self::datum($d['datum'] ?? '', 'Datum');
            $waehrung = strtoupper(trim((string)($d['waehrung'] ?? ''))) ?: 'EUR';
            if (!preg_match('/^[A-Z]{3}$/', $waehrung)) {
                throw new EingabeFehler('Bitte die Währung als Kürzel aus drei Buchstaben angeben, z. B. CHF.');
            }
            if ($waehrung !== 'EUR') {
                $w['original_betrag'] = self::betragAus($d['original_betrag'] ?? '', 'Betrag in ' . $waehrung, 100000000000000);
                if (trim((string)($d['betrag'] ?? '')) === '') {
                    throw new EingabeFehler('Bitte den tatsächlich abgebuchten Euro-Betrag angeben.');
                }
            }
            $betrag = self::betragAus($d['betrag'] ?? '', 'Euro-Betrag');
            if ($betrag <= 0 || $betrag > 100_000_00) {
                throw new EingabeFehler('Der Betrag muss größer als 0 und höchstens 100.000,00 € sein.');
            }
            $w['betrag_cent'] = $betrag;
            $w['waehrung'] = $waehrung;
            $w['auslandsbeleg'] = empty($d['auslandsbeleg']) ? 0 : 1;
            $w['firma_bezahlt'] = empty($d['firma_bezahlt']) ? 0 : 1;
            if ($steuerEingabe !== []) {
                if ($w['auslandsbeleg'] || $waehrung !== 'EUR') {
                    throw new EingabeFehler('Aus einem ausländischen Beleg gibt es keine Vorsteuer.');
                }
                if ($this->kleinunternehmer()) {
                    throw new EingabeFehler('Als Kleinunternehmer zieht ihr keine Vorsteuer. Bitte die Steuerfelder leer lassen.');
                }
                $w['steuer'] = json_encode(self::steuerEingabe($steuerEingabe, $betrag));
            }
        }
        $w += ['datum' => $datum, 'text' => Tresor::zu($this->orgId, $beschreibung),
            // Ein geänderter Posten ist neu zu prüfen: eine frühere Kürzung gilt nicht mehr
            'gekuerzt_cent' => null, 'gekuerzt_steuer' => null, 'kuerzung_grund' => ''];
        if ($postenId === null) {
            $w += ['org_id' => $this->orgId, 'reise_id' => $reiseId];
            $this->pdo->prepare('INSERT INTO kbs_reise_posten (' . implode(', ', array_keys($w)) . ') VALUES (' . implode(', ', array_fill(0, count($w), '?')) . ')')
                ->execute(array_values($w));
            return (int)$this->pdo->lastInsertId();
        }
        $this->pdo->prepare('UPDATE kbs_reise_posten SET ' . implode(' = ?, ', array_keys($w)) . ' = ? WHERE id = ? AND org_id = ?')
            ->execute([...array_values($w), $postenId, $this->orgId]);
        return $postenId;
    }

    public function postenLoeschen(int $reiseId, int $postenId): void
    {
        $this->offene($reiseId);
        $this->dateienLoeschen($this->einPosten($reiseId, $postenId));
        $this->pdo->prepare('DELETE FROM kbs_reise_posten WHERE id = ? AND org_id = ?')->execute([$postenId, $this->orgId]);
    }

    // ---------- Übernahme aus dem Fahrtenbuch ----------

    /**
     * Dienstfahrten der abgerechneten Person mit Privatfahrzeug, die noch nirgends abgerechnet sind.
     * „warnung“: alte Fahrt mit Kilometergeld ohne Buchung – vielleicht schon von Hand bezahlt.
     * @return list<array{id:int, datum:string, ziel:string, zweck:string, km:int, kennzeichen:string, warnung:bool}>
     */
    public function fahrtenZurAuswahl(int $reiseId): array
    {
        $reise = $this->offene($reiseId);
        $fb = new Fahrtenbuch($this->pdo, $this->orgId);
        $fahrer = [];
        $name = mb_strtolower(trim((string)$reise['person_name']));
        foreach ($fb->fahrerListe() as $f) {
            $eigener = $f['benutzer_id'] !== null
                ? (int)$f['benutzer_id'] === (int)$reise['benutzer_id']
                : mb_strtolower(trim((string)$f['name'])) === $name;
            if ($eigener) {
                $fahrer[] = (int)$f['id'];
            }
        }
        if ($fahrer === []) {
            return [];
        }
        $privat = [];
        foreach ($fb->fahrzeuge() as $f) {
            if ($f['halter'] === 'privat') {
                $privat[(int)$f['id']] = (string)$f['kennzeichen'];
            }
        }
        $stmt = $this->pdo->prepare("SELECT t.* FROM kbs_fahrten t WHERE t.org_id = ? AND t.art = 'dienst' AND t.buchungen = ''
            AND t.fahrer_id IN (" . implode(',', $fahrer) . ")
            AND NOT EXISTS (SELECT 1 FROM kbs_reise_posten p WHERE p.org_id = t.org_id AND p.fahrt_id = t.id)
            ORDER BY t.datum DESC, t.id DESC");
        $stmt->execute([$this->orgId]);
        $auswahl = [];
        foreach ($stmt->fetchAll() as $t) {
            if (isset($privat[(int)$t['fahrzeug_id']])) {
                $auswahl[] = ['id' => (int)$t['id'], 'datum' => (string)$t['datum'], 'ziel' => (string)$t['ziel'], 'zweck' => (string)$t['zweck'],
                    'km' => (int)$t['km_ende'] - (int)$t['km_start'], 'kennzeichen' => $privat[(int)$t['fahrzeug_id']], 'warnung' => (int)$t['fahrtkosten'] > 0];
            }
        }
        return $auswahl;
    }

    public function fahrtUebernehmen(int $reiseId, int $fahrtId): int
    {
        $fahrt = array_column($this->fahrtenZurAuswahl($reiseId), null, 'id')[$fahrtId]
            ?? throw new EingabeFehler('Diese Fahrt steht nicht zur Auswahl.');
        $id = $this->postenSpeichern($reiseId, null, ['art' => 'km_pkw', 'datum' => $fahrt['datum'], 'km' => $fahrt['km'], 'text' => mb_substr($fahrt['ziel'], 0, 200)]);
        $this->pdo->prepare('UPDATE kbs_reise_posten SET fahrt_id = ? WHERE id = ? AND org_id = ?')->execute([$fahrtId, $id, $this->orgId]);
        return $id;
    }

    // ---------- Belege ----------

    public function belegSpeichern(int $reiseId, int $postenId, string $inhalt, string $name): int
    {
        $this->offene($reiseId);
        $this->einPosten($reiseId, $postenId);
        return (new ReiseBelege($this->pdo, $this->orgId))->speichern($postenId, $inhalt, $name);
    }

    /** @return array{inhalt:string, name:string, mime:string} */
    public function belegLesen(int $reiseId, int $belegId): array
    {
        $this->belegDerReise($reiseId, $belegId);
        return (new ReiseBelege($this->pdo, $this->orgId))->lesen($belegId);
    }

    public function belegLoeschen(int $reiseId, int $belegId): void
    {
        $this->offene($reiseId);
        $this->belegDerReise($reiseId, $belegId);
        (new ReiseBelege($this->pdo, $this->orgId))->loeschen($belegId);
    }

    // ---------- Hilfen ----------

    private function belegDerReise(int $reiseId, int $belegId): void
    {
        foreach ($this->posten($reiseId) as $p) {
            if (in_array($belegId, array_map(fn($b) => (int)$b['id'], $p['belege']), true)) {
                return;
            }
        }
        throw new EingabeFehler('Dieser Beleg wurde nicht gefunden.');
    }

    private function dateienLoeschen(array $posten): void
    {
        $stmt = $this->pdo->prepare('SELECT id FROM kbs_reise_belege WHERE posten_id = ? AND org_id = ?');
        $stmt->execute([$posten['id'], $this->orgId]);
        $belege = new ReiseBelege($this->pdo, $this->orgId);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $belege->loeschen((int)$id);
        }
    }

    /** Die Reise, sofern sie sichtbar und noch änderbar ist. */
    private function offene(int $id): array
    {
        $r = $this->nachId($id) ?? throw new EingabeFehler(self::GIBT_ES_NICHT);
        if (!$this->bearbeitbar($r)) {
            throw new EingabeFehler('Diese Reise ist gesperrt: Sie ist eingereicht oder freigegeben.');
        }
        return $r;
    }

    private function einPosten(int $reiseId, int $postenId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_reise_posten WHERE id = ? AND reise_id = ? AND org_id = ?');
        $stmt->execute([$postenId, $reiseId, $this->orgId]);
        return $stmt->fetch() ?: throw new EingabeFehler('Diesen Posten gibt es nicht (mehr).');
    }

    private function hatArt(int $reiseId, string $art): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_reise_posten WHERE reise_id = ? AND org_id = ? AND art = ?');
        $stmt->execute([$reiseId, $this->orgId, $art]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private function verpflegung(array $reise): int
    {
        $e = $this->einstellungen();
        [$v8, $v24] = [(int)$e['vma_8h'], (int)$e['vma_24h']];
        if ($reise['land'] !== 'DE') {
            if ($reise['vma_8h_ausland'] === null || $reise['vma_24h_ausland'] === null) {
                throw new EingabeFehler('Bitte zuerst an der Reise die Tagessätze für das Ausland eintragen.');
            }
            [$v8, $v24] = [(int)$reise['vma_8h_ausland'], (int)$reise['vma_24h_ausland']];
        }
        return ReiseRechner::verpflegung((string)$reise['beginn'], (string)$reise['ende'], (bool)$reise['ohne_uebernachtung'],
            (int)$reise['fruehstueck'], (int)$reise['mittag'], (int)$reise['abend'], $v8, $v24);
    }

    /** Nach einer Änderung an der Reise: die Verpflegungspauschale folgt den neuen Zeiten. */
    private function verpflegungNeu(int $reiseId): void
    {
        $stmt = $this->pdo->prepare("SELECT id, betrag_cent FROM kbs_reise_posten WHERE reise_id = ? AND org_id = ? AND art = 'verpflegung'");
        $stmt->execute([$reiseId, $this->orgId]);
        $p = $stmt->fetch();
        if (!$p) {
            return;
        }
        $reise = $this->nachId($reiseId);
        $abroadOhneSatz = $reise['land'] !== 'DE' && ($reise['vma_8h_ausland'] === null || $reise['vma_24h_ausland'] === null);
        $neu = $abroadOhneSatz ? 0 : $this->verpflegung($reise);
        $this->pdo->prepare('UPDATE kbs_reise_posten SET datum = ? WHERE id = ? AND org_id = ?')->execute([substr((string)$reise['beginn'], 0, 10), $p['id'], $this->orgId]);
        if ($neu !== (int)$p['betrag_cent']) {
            $this->pdo->prepare("UPDATE kbs_reise_posten SET betrag_cent = ?, gekuerzt_cent = NULL, gekuerzt_steuer = NULL, kuerzung_grund = '' WHERE id = ? AND org_id = ?")
                ->execute([$neu, $p['id'], $this->orgId]);
        }
    }

    /** Wer abgerechnet wird: Mitglieder immer sich selbst, Administratoren wählen Benutzer, „Personal“ oder einen Namen. */
    private function person(?array $alt, array $d): array
    {
        $art = (string)($d['personenart'] ?? ($alt['personenart'] ?? 'arbeitnehmer'));
        if (!isset(self::PERSONENARTEN[$art])) {
            throw new EingabeFehler('Bitte die Personenart wählen.');
        }
        $benutzer = $alt !== null ? ($alt['benutzer_id'] !== null ? (int)$alt['benutzer_id'] : null) : $this->benutzerId;
        $mitarbeiter = $alt !== null && $alt['mitarbeiter_id'] !== null ? (int)$alt['mitarbeiter_id'] : null;
        $name = $alt['person_name'] ?? null;
        $iban = $alt['iban'] ?? '';
        if ($this->admin && (int)($d['mitarbeiter_id'] ?? 0) > 0) {
            $stmt = $this->pdo->prepare('SELECT vorname, nachname, benutzer_id FROM kbs_mitarbeiter WHERE id = ? AND org_id = ?');
            $stmt->execute([(int)$d['mitarbeiter_id'], $this->orgId]);
            $m = $stmt->fetch() ?: throw new EingabeFehler('Diese Person gibt es im Personal nicht.');
            $mitarbeiter = (int)$d['mitarbeiter_id'];
            $benutzer = $m['benutzer_id'] !== null ? (int)$m['benutzer_id'] : null;
            $name = trim($m['vorname'] . ' ' . $m['nachname']);
        } elseif ($this->admin && (int)($d['benutzer_id'] ?? 0) > 0) {
            $benutzer = (int)$d['benutzer_id'];
            $mitarbeiter = null;
            $name = $this->benutzerName($benutzer);
        } elseif ($this->admin && trim((string)($d['person_name'] ?? '')) !== ''
            // Das Formular schickt den Namen vorbelegt mit: unverändert heißt dieselbe Person
            && trim((string)$d['person_name']) !== ($name ?? $this->benutzerName($this->benutzerId))) {
            $name = mb_substr(trim((string)$d['person_name']), 0, 200);
            $benutzer = null;
            $mitarbeiter = null;
        }
        $name ??= $this->benutzerName((int)$benutzer);
        $neuePerson = $alt === null || $name !== $alt['person_name'];
        $gesendet = strtoupper(preg_replace('/\s+/', '', (string)($d['iban'] ?? '')) ?? '');
        // Wechselt die Person, gehört die mitgeschickte alte IBAN nicht mehr dazu
        if ($alt !== null && $neuePerson && $gesendet === $alt['iban']) {
            [$gesendet, $iban] = ['', ''];
        }
        if ($gesendet !== '') {
            $iban = $gesendet;
            if (!Organisationen::ibanGueltig($iban)) {
                throw new EingabeFehler('Die IBAN ist nicht gültig. Bitte prüfen.');
            }
        } elseif ($neuePerson || $iban === '') {
            $iban = $this->ibanVorschlag($benutzer, $mitarbeiter, (string)$name);
        }
        return ['benutzer_id' => $benutzer, 'mitarbeiter_id' => $mitarbeiter, 'person_name' => (string)$name, 'personenart' => $art, 'iban' => (string)$iban];
    }

    private function benutzerName(int $benutzerId): string
    {
        $stmt = $this->pdo->prepare('SELECT name FROM kbs_benutzer WHERE id = ? AND org_id = ?');
        $stmt->execute([$benutzerId, $this->orgId]);
        $name = $stmt->fetchColumn();
        return is_string($name) && $name !== '' ? $name : throw new EingabeFehler('Diesen Benutzer gibt es nicht.');
    }

    /** IBAN aus „Personal“, sonst von der letzten Reise derselben Person. */
    private function ibanVorschlag(?int $benutzerId, ?int $mitarbeiterId, string $name): string
    {
        if ($mitarbeiterId !== null || $benutzerId !== null) {
            $stmt = $this->pdo->prepare('SELECT iban FROM kbs_mitarbeiter WHERE org_id = ? AND ' . ($mitarbeiterId !== null ? 'id' : 'benutzer_id') . ' = ?');
            $stmt->execute([$this->orgId, $mitarbeiterId ?? $benutzerId]);
            $iban = strtoupper(preg_replace('/\s+/', '', (string)$stmt->fetchColumn()) ?? '');
            if ($iban !== '') {
                return $iban;
            }
        }
        $stmt = $this->pdo->prepare('SELECT benutzer_id, person_name, iban FROM kbs_reisen WHERE org_id = ? ORDER BY id DESC');
        $stmt->execute([$this->orgId]);
        foreach ($stmt->fetchAll() as $r) {
            $gleich = $benutzerId !== null ? (int)$r['benutzer_id'] === $benutzerId : $r['benutzer_id'] === null && $r['person_name'] === $name;
            if ($gleich && $r['iban'] !== '') {
                return (string)$r['iban'];
            }
        }
        return '';
    }

    /** ID eines Datensatzes dieser Organisation oder null (Projekt, Kunde). */
    private function eigene(string $tabelle, mixed $id): ?int
    {
        if ((int)$id <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM $tabelle WHERE id = ? AND org_id = ?");
        $stmt->execute([(int)$id, $this->orgId]);
        return (int)$stmt->fetchColumn() === 1 ? (int)$id : throw new EingabeFehler('Projekt oder Kunde wurde nicht gefunden.');
    }

    private function kleinunternehmer(): bool
    {
        $stmt = $this->pdo->prepare('SELECT kleinunternehmer FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$this->orgId]);
        return (int)$stmt->fetchColumn() === 1;
    }

    private function nurAdmin(): void
    {
        if (!$this->admin) {
            throw new EingabeFehler('Das kann nur ein Administrator.');
        }
    }

    /** @return array<int,int> Satz => Bruttoanteil in Cent */
    private static function steuerEingabe(array $eingabe, int $brutto): array
    {
        $steuer = [];
        foreach ($eingabe as $satz => $text) {
            if (!in_array((int)$satz, self::UST_SAETZE, true)) {
                throw new EingabeFehler('Der Steuersatz muss 7 oder 19 % sein.');
            }
            $anteil = self::betragAus($text, "Anteil zu $satz %");
            if ($anteil > 0) {
                $steuer[(int)$satz] = $anteil;
            }
        }
        if (array_sum($steuer) > $brutto) {
            throw new EingabeFehler('Die Anteile mit Umsatzsteuer übersteigen den Betrag des Belegs.');
        }
        ksort($steuer);
        return $steuer;
    }

    /** @return array<int,int> */
    public static function steuerAus(string $json): array
    {
        $roh = $json === '' ? [] : (json_decode($json, true) ?: []);
        $steuer = [];
        foreach ($roh as $satz => $cent) {
            $steuer[(int)$satz] = (int)$cent;
        }
        return $steuer;
    }

    private static function betragAus(mixed $text, string $name, int $hoechstens = 1000000000): int
    {
        try {
            $cent = Geld::parse(trim((string)$text) === '' ? 'x' : (string)$text);
        } catch (EingabeFehler) {
            throw new EingabeFehler("Bitte bei „{$name}“ einen Betrag angeben, z. B. 12,50.");
        }
        if ($cent > $hoechstens) {
            throw new EingabeFehler("Der Betrag bei „{$name}“ ist zu hoch.");
        }
        return $cent >= 0 ? $cent : throw new EingabeFehler("„{$name}“ darf nicht negativ sein.");
    }

    private static function datum(mixed $text, string $name): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$text);
        return $d !== false && $d->format('Y-m-d') === (string)$text ? (string)$text : throw new EingabeFehler("Bitte bei „{$name}“ ein gültiges Datum angeben.");
    }

    /** Aus „2026-03-02T07:00“ (Eingabefeld) oder „2026-03-02 07:00“ wird die Form der Datenbank. */
    private static function zeitpunkt(mixed $text, string $name): string
    {
        $t = str_replace('T', ' ', substr(trim((string)$text), 0, 16));
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $t);
        return $d !== false && $d->format('Y-m-d H:i') === $t ? $t . ':00' : throw new EingabeFehler("Bitte bei „{$name}“ Datum und Uhrzeit angeben.");
    }
}
