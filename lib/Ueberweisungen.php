<?php
declare(strict_types=1);

/**
 * Überweisungen an Lieferanten: KBS bereitet nur vor, freigegeben und ausgeführt wird bei der Bank.
 * Solange zu einer Rechnung eine nicht verworfene Überweisung besteht, ist die Rechnung gesperrt (Eingangsrechnungen, Kontakte).
 * Nur Administratoren ändern etwas.
 */
final class Ueberweisungen
{
    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /**
     * Was überwiesen würde. Wirft, wenn die Rechnung nicht überwiesen werden kann.
     * @return array{empfaenger:string,iban:string,iban_quelle:string,abweichung:bool,betrag_cent:int,zweck:string,skonto_abgelaufen:bool,lastschrift:bool,schon_bezahlt:?string}
     */
    public function vorschau(int $rechnungId, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $r = (new Eingangsrechnungen($this->pdo, $this->orgId))->nachId($rechnungId) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        if ($r['status'] !== 'freigegeben') {
            throw new EingabeFehler('Nur freigegebene Rechnungen lassen sich überweisen.');
        }
        $eigene = self::ibanForm((string)((new Organisationen($this->pdo))->nachId($this->orgId)['iban'] ?? ''));
        if ($eigene === '') {
            throw new EingabeFehler('Bitte zuerst die IBAN eurer Organisation unter „Einstellungen“ eintragen.');
        }
        $kontakt = (new Kontakte($this->pdo, $this->orgId))->nachId((int)$r['kontakt_id']) ?? throw new EingabeFehler('Lieferant nicht gefunden.');
        $laut = self::ibanForm((string)$r['iban']);
        $lieferant = self::ibanForm((string)($kontakt['iban'] ?? ''));
        $iban = $laut !== '' ? $laut : $lieferant;
        if ($iban === '') {
            throw new EingabeFehler('Bitte eine IBAN an der Rechnung oder beim Lieferanten eintragen.');
        }
        if (!Organisationen::ibanGueltig($iban)) {
            throw new EingabeFehler('Die IBAN ist nicht gültig. Bitte prüfen.');
        }
        if ($iban === $eigene) {
            throw new EingabeFehler('Als Empfänger steht eure eigene IBAN. Bitte die IBAN des Lieferanten eintragen.');
        }
        $betrag = (int)$r['brutto_cent'] - Eingangsrechnungen::skonto($r, $heute);
        if ($betrag <= 0) {
            throw new EingabeFehler('Der Betrag ist 0 – da gibt es nichts zu überweisen.');
        }
        $bis = Eingangsrechnungen::skontoBis($r);
        // Nach dem Zurückspielen neu erfasst: Nummer und Zweck können abweichen, IBAN und Betrag bleiben
        $gleiche = array_filter($this->verwaisteBezahlte(), fn(array $w): bool => $w['iban'] === $iban && (int)$w['betrag_cent'] === $betrag);
        $nummer = trim((string)$r['rechnungsnummer']) !== '' ? trim((string)$r['rechnungsnummer']) : (string)$r['er_nummer'];
        return [
            'empfaenger' => mb_substr(trim((string)$r['firmenname']), 0, 70),
            'iban' => $iban,
            'iban_quelle' => $laut !== '' ? 'rechnung' : 'lieferant',
            'abweichung' => $laut !== '' && $lieferant !== '' && $laut !== $lieferant,
            'betrag_cent' => $betrag,
            'zweck' => mb_substr($nummer . ' vom ' . date('d.m.Y', strtotime((string)$r['datum'])), 0, 140),
            'skonto_abgelaufen' => $bis !== null && $bis < $heute,
            'lastschrift' => str_contains((string)$r['notiz'], 'Wird per Lastschrift eingezogen'),
            'schon_bezahlt' => $gleiche === [] ? null : (string)array_values($gleiche)[0]['ausgefuehrt_am'],
        ];
    }

    /** Was vor dem Bezahlen einer offenen Überweisung zu beachten ist. @param array $z Zeile aus offene() @return list<string> */
    public function hinweise(array $z, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $r = (new Eingangsrechnungen($this->pdo, $this->orgId))->nachId((int)$z['rechnung_id']);
        if ($r === null) {
            return [];
        }
        $hinweise = [];
        // Die Lieferanten-IBAN darf jeder ändern, ohne neue Freigabe: deshalb immer offenlegen
        if (self::ibanForm((string)$r['iban']) === '') {
            $jetzt = self::ibanForm((string)((new Kontakte($this->pdo, $this->orgId))->nachId((int)$r['kontakt_id'])['iban'] ?? ''));
            $hinweise[] = $jetzt === (string)$z['iban']
                ? 'Die IBAN stammt vom Lieferanten, auf der Rechnung steht keine. Bitte vor dem Zahlen nachprüfen.'
                : 'Die IBAN beim Lieferanten wurde seit dem Vorbereiten geändert. Bitte nachprüfen, welche stimmt, und die Überweisung gegebenenfalls verwerfen und neu vorbereiten.';
        }
        $bis = Eingangsrechnungen::skontoBis($r);
        if ($bis !== null && $bis < $heute && (int)$z['betrag_cent'] < (int)$r['brutto_cent']) {
            $hinweise[] = 'Die Skontofrist ist am ' . date('d.m.Y', strtotime($bis)) . ' abgelaufen, der Betrag ist noch mit Skonto berechnet. Bitte verwerfen und neu vorbereiten.';
        }
        return $hinweise;
    }

    /** Bezahlte Überweisungen, deren Rechnung es nicht (mehr) gibt. @return list<array> */
    public function verwaisteBezahlte(): array
    {
        return $this->zeilen("u.status = 'ausgefuehrt' AND r.id IS NULL");
    }

    /** Schreibt Betrag, IBAN, Empfänger und Zweck fest und sperrt damit die Rechnung. Gibt die id zurück. */
    public function vorbereiten(int $rechnungId, array $benutzer, ?string $heute = null): int
    {
        $this->adminPflicht($benutzer);
        return $this->transaktion(function () use ($rechnungId, $benutzer, $heute): int {
            (new Eingangsrechnungen($this->pdo, $this->orgId))->gesperrt($rechnungId);
            if ($this->fuerRechnung($rechnungId) !== null) {
                throw new EingabeFehler('Für diese Rechnung gibt es schon eine Überweisung.');
            }
            $v = $this->vorschau($rechnungId, $heute);
            foreach ($this->zeilen("u.status <> 'verworfen' AND r.id IS NULL") as $waise) {
                if ($waise['iban'] === $v['iban'] && $waise['zweck'] === $v['zweck']) {
                    if ($waise['status'] === 'ausgefuehrt') {
                        throw new EingabeFehler('Diese Rechnung wurde am ' . date('d.m.Y', strtotime((string)$waise['ausgefuehrt_am'])) . ' schon bezahlt. '
                            . 'Bitte nicht noch einmal überweisen, sondern an der Rechnung „Rechnung bezahlt“ wählen.');
                    }
                    throw new EingabeFehler('Zu dieser IBAN und diesem Verwendungszweck gibt es schon eine Überweisung, deren Rechnung fehlt. '
                        . 'Bitte erst beim Konto prüfen und die alte Überweisung verwerfen.');
                }
            }
            $werte = Tresor::werteZu($this->orgId, 'kbs_einkauf_ueberweisungen', ['iban' => $v['iban'], 'empfaenger' => $v['empfaenger'], 'zweck' => $v['zweck']]);
            $this->pdo->prepare('INSERT INTO kbs_einkauf_ueberweisungen (org_id, rechnung_id, betrag_cent, iban, empfaenger, zweck, iban_quelle, angelegt_von, angelegt_am) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $rechnungId, $v['betrag_cent'], $werte['iban'], $werte['empfaenger'], $werte['zweck'], $v['iban_quelle'], (int)$benutzer['id'], date('Y-m-d H:i:s')]);
            return (int)$this->pdo->lastInsertId();
        });
    }

    /**
     * Nimmt eine offene Überweisung zurück; die Rechnung ist danach wieder frei. Steckt sie in einer Datei, von der noch nichts
     * bestätigt ist, fällt die ganze Datei mit allen Posten: Sonst könnte die alte Datei noch eingereicht werden.
     */
    public function verwerfen(int $id, array $benutzer): void
    {
        $this->adminPflicht($benutzer);
        $this->transaktion(function () use ($id): void {
            $stmt = $this->pdo->prepare('SELECT datei_id FROM kbs_einkauf_ueberweisungen WHERE id = ? AND org_id = ?');
            $stmt->execute([$id, $this->orgId]);
            $datei = $stmt->fetchColumn();
            if ($datei === false) {
                throw new EingabeFehler('Überweisung nicht gefunden.');
            }
            $ids = [$id];
            if ($datei !== null) {
                $stmt = $this->pdo->prepare('SELECT id FROM kbs_einkauf_ueberweisungen WHERE datei_id = ? AND org_id = ?');
                $stmt->execute([$datei, $this->orgId]);
                $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            }
            $zeilen = array_column($this->sperren($ids), null, 'id');
            // Erst die Sperre zeigt den gültigen Stand: Ist inzwischen eine Datei dazugekommen, fiele sonst nur dieser eine Posten
            if ((int)$zeilen[$id]['datei_id'] !== (int)$datei) {
                throw new EingabeFehler('Die Überweisung wurde gerade geändert. Bitte die Seite neu laden.');
            }
            if ($zeilen[$id]['status'] !== 'offen') {
                throw new EingabeFehler('Nur eine offene Überweisung lässt sich verwerfen.');
            }
            $eingereicht = array_filter($zeilen, fn(array $z): bool => $z['status'] === 'ausgefuehrt') !== [];
            $stmt = $this->pdo->prepare("UPDATE kbs_einkauf_ueberweisungen SET status = 'verworfen' WHERE id = ? AND org_id = ? AND status = 'offen'");
            foreach ($eingereicht ? [$id] : array_keys($zeilen) as $uid) {
                $stmt->execute([$uid, $this->orgId]);
            }
        });
    }

    /** Zeigt den GiroCode einer offenen Überweisung und vermerkt den Weg. */
    public function qr(int $id, array $benutzer): string
    {
        $this->adminPflicht($benutzer);
        return $this->transaktion(function () use ($id): string {
            $stmt = $this->pdo->prepare('SELECT * FROM kbs_einkauf_ueberweisungen WHERE id = ? AND org_id = ? FOR UPDATE');
            $stmt->execute([$id, $this->orgId]);
            $u = $stmt->fetch() ?: throw new EingabeFehler('Überweisung nicht gefunden.');
            if ($u['status'] !== 'offen') {
                throw new EingabeFehler('Diese Überweisung ist nicht mehr offen.');
            }
            // Ein Weg je Überweisung, sonst wird leicht doppelt bezahlt
            if ($u['weg'] === 'datei') {
                throw new EingabeFehler('Diese Überweisung steht schon in einer SEPA-Datei. Für den QR-Code bitte verwerfen und neu vorbereiten – und die Datei nicht mehr bei der Bank einreichen.');
            }
            $svg = GiroCode::svg(GiroCode::text((string)$u['empfaenger'], (string)$u['iban'], (int)$u['betrag_cent'], (string)$u['zweck']));
            $this->pdo->prepare("UPDATE kbs_einkauf_ueberweisungen SET weg = 'qr' WHERE id = ? AND org_id = ?")->execute([$id, $this->orgId]);
            return $svg;
        });
    }

    /** Eine SEPA-Datei über offene Überweisungen: ganz oder gar nicht. Gibt die id der Datei zurück. */
    public function dateiAnlegen(array $ids, array $benutzer): int
    {
        $this->adminPflicht($benutzer);
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            throw new EingabeFehler('Bitte mindestens eine Überweisung auswählen.');
        }
        return $this->transaktion(function () use ($ids, $benutzer): int {
            $zeilen = $this->sperren($ids);
            foreach ($zeilen as $z) {
                if ($z['status'] !== 'offen') {
                    throw new EingabeFehler('Eine der Überweisungen ist nicht mehr offen.');
                }
                // Ein Weg je Überweisung, sonst wird leicht doppelt bezahlt
                if ($z['weg'] !== null) {
                    throw new EingabeFehler($z['weg'] === 'qr'
                        ? 'Für eine der Überweisungen wurde schon der QR-Code angezeigt. Für die Datei bitte verwerfen und neu vorbereiten – falls du den Code noch nicht gescannt und gesendet hast.'
                        : 'Eine der Überweisungen steht schon in einer SEPA-Datei.');
                }
                if ((new Eingangsrechnungen($this->pdo, $this->orgId))->nachId((int)$z['rechnung_id']) === null) {
                    throw new EingabeFehler('Zu einer der Überweisungen fehlt die Rechnung. Bitte beim Konto prüfen und sie verwerfen.');
                }
            }
            $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? [];
            $iban = self::ibanForm((string)($org['iban'] ?? ''));
            if (!Organisationen::ibanGueltig($iban)) {
                throw new EingabeFehler('Bitte zuerst eine gültige IBAN eurer Organisation unter „Einstellungen“ eintragen.');
            }
            $bic = strtoupper((string)preg_replace('/\s+/', '', (string)($org['bic'] ?? '')));
            $posten = array_map(fn(array $z): array => ['id' => (int)$z['id'], 'er_nummer' => (string)$z['er_nummer'], 'empfaenger' => (string)$z['empfaenger'],
                'iban' => (string)$z['iban'], 'betrag_cent' => (int)$z['betrag_cent'], 'zweck' => (string)$z['zweck']], $zeilen);
            $msgId = 'KBS-' . $this->orgId . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
            $xml = SepaDatei::xml($msgId, date('Y-m-d\TH:i:s'), ['name' => (string)($org['name'] ?? ''), 'iban' => $iban,
                'bic' => preg_match('/^[A-Z0-9]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic) === 1 ? $bic : ''], date('Y-m-d'), $posten);
            $werte = Tresor::werteZu($this->orgId, 'kbs_einkauf_ueberweisungsdateien', ['inhalt' => $xml]);
            $this->pdo->prepare('INSERT INTO kbs_einkauf_ueberweisungsdateien (org_id, msg_id, inhalt, erstellt_am, erstellt_von) VALUES (?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $msgId, $werte['inhalt'], date('Y-m-d H:i:s'), (int)$benutzer['id']]);
            $datei = (int)$this->pdo->lastInsertId();
            $stmt = $this->pdo->prepare("UPDATE kbs_einkauf_ueberweisungen SET weg = 'datei', datei_id = ? WHERE id = ? AND org_id = ?");
            foreach ($zeilen as $z) {
                $stmt->execute([$datei, $z['id'], $this->orgId]);
            }
            return $datei;
        });
    }

    /** Die Datei unverändert. Nach einer Bestätigung oder dem Verwerfen gibt es sie nicht mehr, damit sie niemand ein zweites Mal einreicht. @return array{name:string,xml:string} */
    public function dateiInhalt(int $dateiId, array $benutzer): array
    {
        $this->adminPflicht($benutzer);
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_einkauf_ueberweisungsdateien WHERE id = ? AND org_id = ?');
        $stmt->execute([$dateiId, $this->orgId]);
        $datei = $stmt->fetch() ?: throw new EingabeFehler('Datei nicht gefunden.');
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_einkauf_ueberweisungen WHERE datei_id = ? AND org_id = ? AND status <> 'offen'");
        $stmt->execute([$dateiId, $this->orgId]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new EingabeFehler('Diese Datei lässt sich nicht mehr laden: Sie wurde verworfen oder gilt als eingereicht.');
        }
        return ['name' => 'sepa-' . $datei['msg_id'] . '.xml', 'xml' => (string)$datei['inhalt']];
    }

    /** Sperrt erst die Rechnungen, dann die Überweisungen (immer in dieser Reihenfolge, je nach ID). @return list<array> */
    private function sperren(array $ids): array
    {
        $marken = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT rechnung_id FROM kbs_einkauf_ueberweisungen WHERE org_id = ? AND id IN ($marken) ORDER BY rechnung_id");
        $stmt->execute([$this->orgId, ...$ids]);
        $er = new Eingangsrechnungen($this->pdo, $this->orgId);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rechnung) {
            if ($er->nachId((int)$rechnung) !== null) {
                $er->gesperrt((int)$rechnung);
            }
        }
        $stmt = $this->pdo->prepare("SELECT u.*, r.er_nummer FROM kbs_einkauf_ueberweisungen u LEFT JOIN kbs_einkauf_eingangsrechnungen r ON r.id = u.rechnung_id AND r.org_id = u.org_id
            WHERE u.org_id = ? AND u.id IN ($marken) ORDER BY u.id FOR UPDATE");
        $stmt->execute([$this->orgId, ...$ids]);
        $zeilen = $stmt->fetchAll();
        if (count($zeilen) !== count($ids)) {
            throw new EingabeFehler('Überweisung nicht gefunden.');
        }
        return $zeilen;
    }

    /** Die Überweisung ist bei der Bank ausgeführt: vermerken, Rechnung als bezahlt markieren und (mit Konten) buchen. */
    public function bestaetigen(int $id, string $datum, array $benutzer, ?array $konten, ?string $heute = null): void
    {
        $this->adminPflicht($benutzer);
        $heute ??= date('Y-m-d');
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
        if ($dt === false || $dt->format('Y-m-d') !== $datum || $datum > $heute) {
            throw new EingabeFehler('Bitte das Ausführungsdatum angeben (nicht in der Zukunft).');
        }
        $rechnung = $this->transaktion(function () use ($id, $datum, $benutzer): ?int {
            $stmt = $this->pdo->prepare('SELECT rechnung_id FROM kbs_einkauf_ueberweisungen WHERE id = ? AND org_id = ?');
            $stmt->execute([$id, $this->orgId]);
            $rechnung = $stmt->fetchColumn();
            if ($rechnung === false) {
                throw new EingabeFehler('Überweisung nicht gefunden.');
            }
            $er = new Eingangsrechnungen($this->pdo, $this->orgId);
            $da = $er->nachId((int)$rechnung) !== null;
            if ($da) {
                $er->gesperrt((int)$rechnung);
            }
            $stmt = $this->pdo->prepare('SELECT status FROM kbs_einkauf_ueberweisungen WHERE id = ? AND org_id = ? FOR UPDATE');
            $stmt->execute([$id, $this->orgId]);
            if ($stmt->fetchColumn() !== 'offen') {
                throw new EingabeFehler('Diese Überweisung ist nicht mehr offen.');
            }
            $this->pdo->prepare("UPDATE kbs_einkauf_ueberweisungen SET status = 'ausgefuehrt', ausgefuehrt_am = ?, bestaetigt_von = ? WHERE id = ? AND org_id = ?")
                ->execute([$datum, (int)$benutzer['id'], $id, $this->orgId]);
            return $da ? (int)$rechnung : null;
        });
        if ($rechnung === null) {
            return; // ohne Rechnung gibt es nichts zu markieren oder zu buchen
        }
        // Erst festhalten, dass das Geld unterwegs ist; ein Fehler beim Buchen darf das nicht zurücknehmen.
        // Der Workflow markiert gleich beim Auslösen; ist er aus oder scheitert er, holt markieren() das nach
        WorkflowAusloeser::ereignis($this->pdo, $this->orgId, 'eingangsrechnung_ueberwiesen', $rechnung, (int)$benutzer['id']);
        $this->markieren($rechnung);
        if ($this->fibu() === '') {
            $this->alsErledigt($id);
        } elseif ($konten !== null) {
            $this->buchen($rechnung, $konten, $benutzer);
        } elseif ($this->brauchtKonten()) {
            throw new EingabeFehler('Die Überweisung ist als ausgeführt vermerkt. Für die Buchung fehlen Konto und Kategorie – bitte unter „Noch nicht gebucht“ nachholen.');
        }
    }

    /** Markiert die Rechnung zur ausgeführten Überweisung als bezahlt. false, wenn sie es schon ist. */
    public function markieren(int $rechnungId): bool
    {
        return $this->transaktion(function () use ($rechnungId): bool {
            $er = new Eingangsrechnungen($this->pdo, $this->orgId);
            $r = $er->gesperrt($rechnungId);
            $u = $this->ausgefuehrte($rechnungId);
            if ($r['status'] === 'bezahlt') {
                return false;
            }
            $er->markieren($rechnungId, (string)$u['ausgefuehrt_am'], (int)$u['betrag_cent']);
            return true;
        });
    }

    /** Markiert und bucht; false, wenn schon erledigt. Ohne FIBU wird nur markiert. */
    public function buchen(int $rechnungId, array $konten, array $benutzer): bool
    {
        $this->adminPflicht($benutzer);
        return $this->transaktion(function () use ($rechnungId, $konten): bool {
            $er = new Eingangsrechnungen($this->pdo, $this->orgId);
            $r = $er->gesperrt($rechnungId);
            $u = $this->ausgefuehrte($rechnungId);
            if ($u['gebucht_am'] !== null && $r['status'] === 'bezahlt') {
                return false;
            }
            $markiert = $this->markieren($rechnungId);
            $r = $er->gesperrt($rechnungId);
            $gebucht = $r['euer_buchung_id'] !== null || $r['dp_buchung_id'] !== null;
            if ($this->fibu() !== '' && !$gebucht) {
                $er->buchenBezahlte($rechnungId, $konten);
                $this->pdo->prepare('UPDATE kbs_einkauf_ueberweisungen SET konten = ? WHERE id = ? AND org_id = ?')
                    ->execute([json_encode($konten), $u['id'], $this->orgId]);
                $markiert = true;
            }
            $this->alsErledigt((int)$u['id']);
            return $markiert;
        });
    }

    /** Ob beim Bestätigen Konten abgefragt werden müssen. */
    public function brauchtKonten(): bool
    {
        if ($this->fibu() === '') {
            return false;
        }
        if (Datensicherung::pausiert($this->orgId)) {
            return true; // angehaltene Automatisierungen erzeugen keinen Lauf
        }
        foreach ((new WorkflowDefinitionen($this->pdo, $this->orgId))->aktiveFuerAusloeser('eingangsrechnung_ueberwiesen') as $d) {
            if (in_array('er_buchen', array_column((array)$d['schritte'], 'typ'), true)) {
                return false; // die Konten werden im Lauf gewählt
            }
        }
        return true;
    }

    /** Ausgeführte Überweisungen, deren Rechnung noch nicht als bezahlt und gebucht gilt. @return list<array> */
    public function ungebuchte(): array
    {
        return $this->zeilen("u.status = 'ausgefuehrt' AND r.id IS NOT NULL AND (u.gebucht_am IS NULL OR r.status <> 'bezahlt')");
    }

    /** Zuletzt für diesen Lieferanten benutzte Konten, sonst leer. */
    public function kontenVorschlag(int $kontaktId): array
    {
        $stmt = $this->pdo->prepare('SELECT u.konten FROM kbs_einkauf_ueberweisungen u JOIN kbs_einkauf_eingangsrechnungen r ON r.id = u.rechnung_id AND r.org_id = u.org_id
            WHERE u.org_id = ? AND r.kontakt_id = ? AND u.konten IS NOT NULL ORDER BY u.gebucht_am DESC, u.id DESC LIMIT 1');
        $stmt->execute([$this->orgId, $kontaktId]);
        return json_decode((string)$stmt->fetchColumn(), true) ?: [];
    }

    private function ausgefuehrte(int $rechnungId): array
    {
        $u = $this->fuerRechnung($rechnungId);
        if ($u === null || $u['status'] !== 'ausgefuehrt') {
            throw new EingabeFehler('Zu dieser Rechnung gibt es keine ausgeführte Überweisung.');
        }
        return $u;
    }

    private function alsErledigt(int $id): void
    {
        $this->pdo->prepare('UPDATE kbs_einkauf_ueberweisungen SET gebucht_am = ? WHERE id = ? AND org_id = ?')->execute([date('Y-m-d H:i:s'), $id, $this->orgId]);
    }

    /** 'euer', 'doppik' oder '' (ohne FIBU). */
    public function fibu(): string
    {
        $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? [];
        $modus = (string)($org['fibu_modus'] ?? '');
        return in_array($modus, ['euer', 'doppik'], true) && Apps::an($org, 'fibu') ? $modus : '';
    }

    /** Die nicht verworfene Überweisung einer Rechnung oder null. */
    public function fuerRechnung(int $rechnungId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM kbs_einkauf_ueberweisungen WHERE rechnung_id = ? AND org_id = ? AND status <> 'verworfen' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$rechnungId, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Offene Überweisungen, neueste zuerst; verwaist = die Rechnung gibt es nicht mehr. @return list<array> */
    public function offene(): array
    {
        return $this->zeilen("u.status = 'offen'");
    }

    /** Freigegebene Rechnungen ohne Überweisung. @return list<array> */
    public function vorbereitbar(): array
    {
        return array_values(array_filter((new Eingangsrechnungen($this->pdo, $this->orgId))->liste('freigegeben'),
            fn(array $r): bool => $this->fuerRechnung((int)$r['id']) === null));
    }

    /** @param string $wo feste Bedingung aus dieser Klasse, nie Eingaben @return list<array> */
    private function zeilen(string $wo): array
    {
        $stmt = $this->pdo->prepare('SELECT u.*, r.er_nummer, r.status AS rechnung_status, r.id IS NULL AS verwaist FROM kbs_einkauf_ueberweisungen u '
            . "LEFT JOIN kbs_einkauf_eingangsrechnungen r ON r.id = u.rechnung_id AND r.org_id = u.org_id WHERE u.org_id = ? AND $wo ORDER BY u.id DESC");
        $stmt->execute([$this->orgId]);
        return array_map(fn(array $z): array => ['verwaist' => (bool)$z['verwaist']] + $z, $stmt->fetchAll());
    }

    private static function ibanForm(string $iban): string
    {
        return strtoupper((string)preg_replace('/\s+/', '', $iban));
    }

    private function adminPflicht(array $benutzer): void
    {
        if (($benutzer['rolle'] ?? '') !== 'admin') {
            throw new EingabeFehler('Überweisungen darf nur ein Administrator bearbeiten.');
        }
    }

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
}
