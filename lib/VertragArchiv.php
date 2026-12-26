<?php
declare(strict_types=1);

/**
 * Verträge ins Archiv. Ein Administrator archiviert direkt; ein Mitglied stellt eine Anfrage (Warteschlange und E-Mail an
 * die Administratoren), außer die Organisation erlaubt Mitgliedern das eigenständige Archivieren. Abgelegt werden alle
 * Dateien des Vertrags und ein Deckblatt-PDF mit den Eckdaten. Der Vertrag selbst bleibt in der App.
 */
final class VertragArchiv
{
    private const GESPERRT = 'Nur ein Administrator kann Verträge archivieren oder Anfragen verwerfen.';

    private Vertraege $vertraege;
    private VertragDateien $dateien;

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId)
    {
        $this->vertraege = new Vertraege($pdo, $orgId);
        $this->dateien = new VertragDateien($pdo, $orgId);
    }

    /** Ist die App „Archiv“ für die Organisation freigeschaltet? */
    public function aktiv(): bool
    {
        return Archiv::fuerOrg($this->pdo, $this->orgId, $this->benutzerId) !== null;
    }

    public function darfSelbst(): bool
    {
        return $this->istAdmin() || (int)($this->organisation()['vertraege_archiv_mitglieder'] ?? 0) === 1;
    }

    /**
     * Prüfsumme über alles, was ins Archiv geht: Eckdaten, Vertragstext und die Dateien. Abgelegte Dateien ändern sich
     * nie, deshalb genügen ihre IDs.
     */
    public function stand(array $v): string
    {
        $teile = [];
        foreach (['kontakt_id', 'titel', 'beginn', 'ende', 'kuendigungsfrist_tage', 'verlaengerung_monate', 'volumen_cent', 'text'] as $feld) {
            $teile[] = (string)($v[$feld] ?? '');
        }
        $teile[] = array_column($this->dateien->liste((int)$v['id']), 'id');
        return hash('sha256', json_encode($teile, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    /** Wurde der Vertrag nach dem Archivieren geändert? */
    public function geaendert(array $v): bool
    {
        return $v['archiv_stand'] !== null && $v['archiv_stand'] !== $this->stand($v);
    }

    /** Liegt ein Deckblatt des Vertrags im Archiv? Ein Administrator kann Einträge auch vorzeitig vernichten. */
    public function deckblattAktiv(array $v): bool
    {
        return $this->deckblattEintrag($v) !== null;
    }

    /** Liegt der Vertrag genau in diesem Stand im Archiv? */
    public function aktuell(array $v): bool
    {
        return $this->deckblattAktiv($v) && !$this->geaendert($v);
    }

    /**
     * Stellt den Vertrag in die Warteschlange und benachrichtigt die Administratoren. „neu“ ist false, wenn schon eine
     * Anfrage offen ist oder der Vertrag unverändert im Archiv liegt.
     * @return array{neu: bool, mailfehler: bool}
     */
    public function anfragen(int $id): array
    {
        $this->archivPflicht();
        $this->benutzer();
        $v = $this->vertrag($id);
        if ($this->aktuell($v)) {
            return ['neu' => false, 'mailfehler' => false];
        }
        $stmt = $this->pdo->prepare('UPDATE kbs_einkauf_vertraege SET archiv_angefragt_von = ?, archiv_angefragt_am = ? WHERE id = ? AND org_id = ? AND archiv_angefragt_am IS NULL');
        $stmt->execute([$this->benutzerId, date('Y-m-d H:i:s'), $id, $this->orgId]);
        if ($stmt->rowCount() !== 1) {
            return ['neu' => false, 'mailfehler' => false];
        }
        return ['neu' => true, 'mailfehler' => !$this->adminsBenachrichtigen($v)];
    }

    /** Lehnt eine Anfrage ab; der Vertrag bleibt unverändert. */
    public function verwerfen(int $id): void
    {
        $this->adminPflicht();
        $this->anfrageEntfernen($id);
    }

    /**
     * Legt Dateien und Deckblatt ins Archiv. $stand ist der Stand, den die Person gesehen hat (stand()): Wurde der Vertrag
     * inzwischen geändert, wird nicht archiviert. Gibt false zurück, wenn genau dieser Stand schon im Archiv liegt.
     */
    public function archivieren(int $id, string $stand): bool
    {
        $archiv = $this->archivPflicht();
        if (!$this->darfSelbst()) {
            throw new EingabeFehler(self::GESPERRT);
        }
        return $archiv->zusammen(function (Archiv $archiv) use ($id, $stand): bool {
            // Zeile sperren: ein zweiter Klick wartet, bis der erste fertig ist
            $this->pdo->prepare('SELECT id FROM kbs_einkauf_vertraege WHERE id = ? AND org_id = ? FOR UPDATE')->execute([$id, $this->orgId]);
            $v = $this->vertrag($id);
            if (!hash_equals($this->stand($v), $stand)) {
                throw new EingabeFehler('Der Vertrag wurde inzwischen geändert. Bitte noch einmal ansehen und dann archivieren.');
            }
            if ($this->aktuell($v)) {
                $this->anfrageEntfernen($id);
                return false;
            }
            $ende = Vertraege::fristen($v)['ende'];
            $beleg = $ende !== null && $ende >= date('Y-m-d') ? $ende : null;
            $meta = ['schlagwoerter' => 'Vertrag, ' . $v['firmenname'], 'beschreibung' => (string)$v['titel']];

            $abgelegt = [];
            foreach ($archiv->zuBezug('vertrag', $id) as $e) {
                // Als entfernt vermerkte Einträge zählen nicht: eine wieder angehängte Datei wird neu abgelegt
                if ($e['status'] === 'aktiv' && $e['quelle_entfernt_am'] === null) {
                    $abgelegt[$e['sha256']] = true;
                }
            }
            $namen = [];
            foreach ($this->dateien->liste($id) as $d) {
                $datei = $this->dateien->lesen($d['id']);
                $namen[] = $datei['name'];
                $sha = hash('sha256', $datei['inhalt']);
                if (!isset($abgelegt[$sha])) {
                    $archiv->ablegen($datei['inhalt'], $datei['name'], 'vertraege', 'vertrag', 'vertrag', $id, $beleg, null, $meta);
                    $abgelegt[$sha] = true;
                }
                unset($datei);
            }
            $vorgaenger = $this->deckblattEintrag($v);
            // Schrägstriche gälten sonst als Ordner, vom Titel bliebe nur der Rest
            $neu = $archiv->ablegen($this->deckblatt($v, $namen), 'Vertrag ' . str_replace(['/', '\\'], '-', (string)$v['titel']) . '.pdf', 'vertraege', 'vertrag', 'vertrag', $id, $beleg,
                $vorgaenger !== null ? (int)$vorgaenger['id'] : null, $meta);
            $this->pdo->prepare('UPDATE kbs_einkauf_vertraege SET archiviert_am = ?, archiviert_von = ?, archiv_id = ?, archiv_stand = ?,
                    archiv_angefragt_von = NULL, archiv_angefragt_am = NULL WHERE id = ? AND org_id = ?')
                ->execute([date('Y-m-d H:i:s'), $this->benutzerId, $neu, $stand, $id, $this->orgId]);
            return true;
        });
    }

    /** Offene Anfragen, älteste zuerst. */
    public function offene(): array
    {
        $stmt = $this->pdo->prepare('SELECT v.*, k.firmenname, b.name AS anfrage_name FROM kbs_einkauf_vertraege v
            JOIN kbs_kontakte k ON k.id = v.kontakt_id AND k.org_id = v.org_id
            LEFT JOIN kbs_benutzer b ON b.id = v.archiv_angefragt_von AND b.org_id = v.org_id
            WHERE v.org_id = ? AND v.archiv_angefragt_am IS NOT NULL ORDER BY v.archiv_angefragt_am, v.id');
        $stmt->execute([$this->orgId]);
        return $stmt->fetchAll();
    }

    public function anzahlOffen(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_einkauf_vertraege WHERE org_id = ? AND archiv_angefragt_am IS NOT NULL');
        $stmt->execute([$this->orgId]);
        return (int)$stmt->fetchColumn();
    }

    // ---------------------------------------------------------------- intern

    private function deckblattEintrag(array $v): ?array
    {
        $e = $v['archiv_id'] !== null ? (new Archiv($this->pdo, $this->orgId))->finden((int)$v['archiv_id']) : null;
        return $e !== null && $e['status'] === 'aktiv' ? $e : null;
    }

    private function anfrageEntfernen(int $id): void
    {
        $this->pdo->prepare('UPDATE kbs_einkauf_vertraege SET archiv_angefragt_von = NULL, archiv_angefragt_am = NULL WHERE id = ? AND org_id = ?')
            ->execute([$id, $this->orgId]);
    }

    private function vertrag(int $id): array
    {
        return $this->vertraege->nachId($id) ?? throw new EingabeFehler('Vertrag nicht gefunden.');
    }

    private function benutzer(): array
    {
        return (new Benutzer($this->pdo, $this->orgId))->nachId($this->benutzerId) ?? throw new EingabeFehler('Benutzer nicht gefunden.');
    }

    private function istAdmin(): bool
    {
        return $this->benutzer()['rolle'] === 'admin';
    }

    private function adminPflicht(): void
    {
        if (!$this->istAdmin()) {
            throw new EingabeFehler(self::GESPERRT);
        }
    }

    private function archivPflicht(): Archiv
    {
        return Archiv::fuerOrg($this->pdo, $this->orgId, $this->benutzerId) ?? throw new EingabeFehler('Die App „Archiv“ ist nicht freigeschaltet.');
    }

    private function organisation(): array
    {
        return (new Organisationen($this->pdo))->nachId($this->orgId) ?? [];
    }

    /** Mail an alle aktiven Administratoren. Gibt false zurück, wenn keine einzige rausging. */
    private function adminsBenachrichtigen(array $v): bool
    {
        $org = $this->organisation();
        $anfragender = (string)$this->benutzer()['name'];
        $stmt = $this->pdo->prepare("SELECT name, email FROM kbs_benutzer WHERE org_id = ? AND rolle = 'admin' AND aktiv = 1 ORDER BY id");
        $stmt->execute([$this->orgId]);
        $gesendet = false;
        foreach ($stmt->fetchAll() as $admin) {
            if (trim((string)$admin['email']) === '') {
                continue;
            }
            try {
                Mail::senden((string)$admin['email'], (string)$admin['name'], [
                    'betreff' => 'Vertrag zum Archivieren freigeben – ' . $org['name'],
                    'anrede' => 'Guten Tag ' . $admin['name'] . ',',
                    'text' => 'ein Vertrag wartet auf Ihre Entscheidung: Er kann ins Archiv übernommen oder die Anfrage verworfen werden.',
                    'angaben' => [['Vertrag', (string)$v['titel']], ['Lieferant', (string)$v['firmenname']], ['Angefragt von', $anfragender]],
                    'knopf' => ['text' => 'Anfragen ansehen', 'url' => absoluteUrl('vertraege/freigabe.php')],
                    'gruss' => 'Viele Grüße', 'absender' => 'Ihre KI Business Suite', 'von' => Mail::noreply(), 'stil' => MailVorlage::stilFuerOrg($org),
                ]);
                $gesendet = true;
            } catch (Throwable $ex) {
                error_log('[KBS] Mail zur Vertragsarchivierung für Organisation ' . $this->orgId . ' nicht verschickt: ' . $ex->getMessage());
            }
        }
        return $gesendet;
    }

    /** Deckblatt: Eckdaten, Dateiliste und Vertragstext als PDF. */
    private function deckblatt(array $v, array $dateinamen): string
    {
        $pdf = new MinimalPdf();
        $pdf->addPage();
        $pdf->setzeY(780);
        $schreiben = function (string $text, float $groesse = 10.0, bool $fett = false) use ($pdf): void {
            foreach ($pdf->umbrechen($text, $pdf->contentWidth(), $groesse) as $zeile) {
                $pdf->ensureSpace($groesse * 1.45);
                $pdf->text($zeile, 50, $pdf->y(), $groesse, $fett);
                $pdf->moveDown($groesse * 1.45);
            }
        };
        $f = Vertraege::fristen($v);
        $datum = static fn(?string $d): string => $d !== null && $d !== '' ? date('d.m.Y', strtotime($d)) : '–';
        $schreiben((string)$v['titel'], 18, true);
        $schreiben((string)$this->organisation()['name'] . ' · Archiviert am ' . date('d.m.Y'), 9);
        $pdf->moveDown(12);
        foreach ([
            'Lieferant' => (string)$v['firmenname'],
            'Beginn' => $datum((string)$v['beginn']),
            'Laufzeit bis' => $f['ende'] !== null ? $datum($f['ende']) : 'unbefristet',
            'Kündigen bis' => $datum($f['kuendigen_bis']),
            'Kündigungsfrist' => (int)$v['kuendigungsfrist_tage'] . ' Tage vor Ende',
            'Verlängerung' => (int)$v['verlaengerung_monate'] > 0 ? 'automatisch um ' . (int)$v['verlaengerung_monate'] . ' Monate' : 'keine',
            'Volumen pro Jahr' => $v['volumen_cent'] !== null ? Geld::format((int)$v['volumen_cent']) . ' €' : '–',
        ] as $name => $wert) {
            $schreiben($name . ': ' . $wert);
        }
        $pdf->moveDown(12);
        $schreiben('Dateien', 12, true);
        foreach ($dateinamen === [] ? ['Keine Datei hinterlegt.'] : $dateinamen as $name) {
            $schreiben($name);
        }
        if (trim((string)$v['text']) !== '') {
            $pdf->moveDown(12);
            $schreiben('Vertragstext', 12, true);
            $schreiben((string)$v['text']);
        }
        return $pdf->alsString();
    }
}
