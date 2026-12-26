<?php
declare(strict_types=1);

/**
 * Versand eines Geschäftsbriefs über einen Briefdienst. Erst vorbereiten (PDF festhalten, Preis holen), dann auf
 * Bestätigung genau diese Datei übergeben. Vor dem Aufruf wird die Zeile atomar auf „unklar“ gesetzt: Doppelklick,
 * Neuladen oder ein Abbruch führen nie zu einer zweiten Bestellung.
 */
final class BriefOnline
{
    /** So lange gilt eine Preisanzeige; verhindert auch das Senden alter Zeilen aus einer zurückgespielten Sicherung. */
    private const GUELTIG_SEKUNDEN = 3600;
    /** Alter in der Datenbank berechnet: Zeitzonen von PHP und MariaDB können abweichen. */
    private const SPALTEN = '*, TIMESTAMPDIFF(SECOND, erstellt_am, NOW()) AS alter_sek, TIMESTAMPDIFF(SECOND, geprueft_am, NOW()) AS geprueft_sek';

    private Briefe $briefe;

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId, private bool $istAdmin)
    {
        $this->briefe = new Briefe($pdo, $orgId, $benutzerId, $istAdmin);
    }

    /** Administratoren immer, Mitglieder nur mit Freigabe. */
    public static function darf(PDO $pdo, int $orgId, int $benutzerId): bool
    {
        $stmt = $pdo->prepare('SELECT rolle, brief_online FROM kbs_benutzer WHERE id = ? AND org_id = ? AND aktiv = 1');
        $stmt->execute([$benutzerId, $orgId]);
        $b = $stmt->fetch(PDO::FETCH_ASSOC);
        return $b !== false && ($b['rolle'] === 'admin' || (int)$b['brief_online'] === 1);
    }

    /** Versandzeilen eines sichtbaren Briefs über Briefdienste, neueste zuerst. */
    public function auftraege(int $briefId): array
    {
        if ($this->briefe->finden($briefId) === null) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT ' . self::SPALTEN . " FROM kbs_brief_versand WHERE brief_id = ? AND org_id = ? AND weg <> 'selbst' ORDER BY id DESC");
        $stmt->execute([$briefId, $this->orgId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Erzeugt die Versandfassung, holt den Preis und legt die Zeile „vorbereitet“ an.
     * @param array{versand?:string, farbe?:mixed, duplex?:mixed} $eingabe
     * @throws EingabeFehler
     */
    public function vorbereiten(int $briefId, array $org, string $dienst, array $eingabe): array
    {
        $this->rechtPflicht();
        $brief = $this->briefe->finden($briefId) ?? throw new EingabeFehler('Diesen Brief gibt es nicht.');
        $this->nichtsOffen($briefId);
        if (count(array_filter(explode("\n", (string)$brief['empfaenger']), static fn($z) => trim($z) !== '')) < 3) {
            throw new EingabeFehler('Für den Briefdienst braucht die Anschrift mindestens Name, Straße und Ort (drei Zeilen).');
        }
        $client = Briefdienste::fuer($this->pdo, $this->orgId, $dienst);
        $zugang = Briefdienste::zugang($this->pdo, $this->orgId, $dienst);
        $optionen = ['versand' => (string)($eingabe['versand'] ?? ''), 'farbe' => !empty($eingabe['farbe']), 'duplex' => !empty($eingabe['duplex'])];
        if (!isset($client->versandarten()[$optionen['versand']])) {
            throw new EingabeFehler('Bitte eine Versandart wählen.');
        }
        $pdf = BriefPdf::erzeugen($this->pdo, $org, $brief, $this->benutzerId, true);
        $sha = hash('sha256', $pdf);
        $seiten = max(1, (int)preg_match_all('~/Type /Page /~', $pdf));
        $preis = $client->preis($seiten, $optionen);

        $this->vorbereiteteEntfernen($briefId);
        $this->pdo->prepare("INSERT INTO kbs_brief_versand (org_id, brief_id, weg, versendet_am, datei, sha256, benutzer_id, erstellt_am, status, test, optionen, seiten, preis, waehrung, schluessel)
                VALUES (?, ?, ?, CURDATE(), ?, ?, ?, NOW(), 'vorbereitet', ?, ?, ?, ?, ?, ?)")
            ->execute([$this->orgId, $briefId, $dienst, Briefe::dateiAblegen($this->orgId, $pdf), $sha, $this->benutzerId, (int)!empty($zugang['test']),
                json_encode($optionen, JSON_THROW_ON_ERROR), $seiten, $preis['betrag'] ?? null, $preis !== null ? substr($preis['waehrung'], 0, 3) : null,
                bin2hex(random_bytes(16))]);
        return $this->zeile((int)$this->pdo->lastInsertId());
    }

    /** Das PDF eines Auftrags (die Vorschau zeigt genau die Datei, die gesendet wird). @throws EingabeFehler */
    public function pdf(int $versandId): string
    {
        $z = $this->zeile($versandId);
        $pfad = Briefe::ordner($this->orgId) . '/' . basename((string)$z['datei']);
        $pdf = is_file($pfad) ? Tresor::auf((string)file_get_contents($pfad)) : null;
        return is_string($pdf) && $pdf !== '' ? $pdf : throw new EingabeFehler('Die vorbereitete Fassung wurde auf dem Server nicht gefunden.');
    }

    /** Ob eine vorbereitete Zeile noch zum Brief passt. */
    public static function frisch(array $versand, array $brief): bool
    {
        return $versand['erstellt_am'] >= $brief['geaendert_am'] && (int)$versand['alter_sek'] < self::GUELTIG_SEKUNDEN;
    }

    /** Übergibt die vorbereitete Fassung an den Dienst. @throws EingabeFehler */
    public function senden(int $versandId): array
    {
        $this->rechtPflicht();
        $z = $this->zeile($versandId);
        if ((int)$z['benutzer_id'] !== $this->benutzerId) {
            throw new EingabeFehler('Diesen Versand hat jemand anderes vorbereitet. Bitte neu vorbereiten.');
        }
        $this->nichtsOffen((int)$z['brief_id']);
        $brief = $this->briefe->finden((int)$z['brief_id']);
        if (!self::frisch($z, $brief)) {
            throw new EingabeFehler('Die Preisanzeige ist abgelaufen oder der Brief wurde seitdem geändert. Bitte den Preis neu anzeigen lassen.');
        }
        $pdf = $this->pdf($versandId);
        $client = Briefdienste::fuer($this->pdo, $this->orgId, (string)$z['weg'], (bool)$z['test']);
        $claim = $this->pdo->prepare("UPDATE kbs_brief_versand SET status = 'unklar', versendet_am = CURDATE() WHERE id = ? AND org_id = ? AND status = 'vorbereitet'");
        $claim->execute([$versandId, $this->orgId]);
        if ($claim->rowCount() !== 1) {
            throw new EingabeFehler('Dieser Versand wurde schon ausgelöst.');
        }
        try {
            $ergebnis = $client->uebergeben($pdf, BriefPdf::dateiname($brief), (array)json_decode((string)$z['optionen'], true), (string)$z['schluessel']);
        } catch (EingabeFehler $ex) {
            $this->setzen($versandId, 'fehler', $ex->getMessage());
            throw $ex;
        } catch (Throwable $ex) {
            error_log('[KBS] Briefdienst ' . $z['weg'] . ', Versand ' . $versandId . ': ' . $ex->getMessage());
            throw new EingabeFehler('Unklar, ob ' . $client->name() . ' den Brief angenommen hat. Bitte nicht erneut senden, sondern zuerst „Status aktualisieren“ oder beim Dienst nachsehen.');
        }
        $this->pdo->prepare("UPDATE kbs_brief_versand SET status = 'uebergeben', extern_id = ?, extern_status = ? WHERE id = ? AND org_id = ?")
            ->execute([mb_substr($ergebnis['id'], 0, 80), mb_substr($ergebnis['status'], 0, 255), $versandId, $this->orgId]);
        $this->briefStatus((int)$z['brief_id']);
        return $this->zeile($versandId);
    }

    /** Fragt den Stand beim Dienst ab. @throws EingabeFehler */
    public function aktualisieren(int $versandId, int $zeitlimit = 0): array
    {
        $z = $this->zeile($versandId);
        if (!in_array($z['status'], ['unklar', 'uebergeben', 'versendet'], true)) {
            return $z;
        }
        $client = Briefdienste::fuer($this->pdo, $this->orgId, (string)$z['weg'], (bool)$z['test']);
        $client->zeitlimit($zeitlimit);
        $id = (string)($z['extern_id'] ?? '');
        if ($id === '') {
            if ($z['weg'] === 'pingen') {
                throw new EingabeFehler('Bei Pingen lässt sich das nicht automatisch prüfen. Bitte im Pingen-Konto nachsehen, ob der Brief dort liegt.');
            }
            $id = (string)$client->finden((string)$z['schluessel']);
            if ($id === '') {
                throw new EingabeFehler('Kein Auftrag bei ' . $client->name() . ' gefunden. Bitte dort nachsehen und den Versand danach als „nicht angekommen“ markieren.');
            }
            $this->pdo->prepare('UPDATE kbs_brief_versand SET extern_id = ? WHERE id = ? AND org_id = ?')->execute([$id, $versandId, $this->orgId]);
        }
        $s = $client->status($id);
        $this->pdo->prepare('UPDATE kbs_brief_versand SET status = ?, extern_status = ?, sendung = ?, geprueft_am = NOW() WHERE id = ? AND org_id = ?')
            ->execute([$s['stufe'], mb_substr($s['status'], 0, 255), mb_substr($s['sendung'], 0, 80) ?: null, $versandId, $this->orgId]);
        $this->briefStatus((int)$z['brief_id']);
        return $this->zeile($versandId);
    }

    /** Beim Öffnen von Brief oder Liste: offene Aufträge höchstens alle 15 Minuten abfragen; Fehler bleiben still. */
    public function offeneAktualisieren(?int $briefId = null): void
    {
        if ($briefId === null) {
            // Liste: höchstens drei fällige Aufträge sichtbarer Briefe je Aufruf
            $stmt = $this->pdo->prepare("SELECT v.* FROM kbs_brief_versand v JOIN kbs_briefe b ON b.id = v.brief_id
                WHERE v.org_id = ? AND v.status = 'uebergeben' AND (v.geprueft_am IS NULL OR v.geprueft_am < NOW() - INTERVAL 15 MINUTE)"
                . ($this->istAdmin ? '' : ' AND b.benutzer_id = ?') . ' ORDER BY v.geprueft_am LIMIT 3');
            $stmt->execute($this->istAdmin ? [$this->orgId] : [$this->orgId, $this->benutzerId]);
        }
        foreach ($briefId === null ? $stmt->fetchAll(PDO::FETCH_ASSOC) : $this->auftraege($briefId) as $z) {
            if ($z['status'] !== 'uebergeben' || (($z['geprueft_sek'] ?? null) !== null && (int)$z['geprueft_sek'] < 900)) {
                continue;
            }
            // Zeitpunkt zuerst setzen: ein nicht erreichbarer Dienst bremst nicht jeden Seitenaufruf
            $this->pdo->prepare('UPDATE kbs_brief_versand SET geprueft_am = NOW() WHERE id = ?')->execute([$z['id']]);
            try {
                $this->aktualisieren((int)$z['id'], 5);
            } catch (Throwable $ex) {
                error_log('[KBS] Briefdienst-Status, Versand ' . $z['id'] . ': ' . $ex->getMessage());
            }
        }
    }

    /** Storniert beim Dienst. @throws EingabeFehler */
    public function stornieren(int $versandId): bool
    {
        $this->rechtPflicht();
        $z = $this->zeile($versandId);
        if ($z['status'] !== 'uebergeben' || (string)$z['extern_id'] === '') {
            throw new EingabeFehler('Dieser Versand lässt sich nicht stornieren.');
        }
        $erledigt = Briefdienste::fuer($this->pdo, $this->orgId, (string)$z['weg'], (bool)$z['test'])->stornieren((string)$z['extern_id']);
        // Nur angefragt: der Brief bleibt gesperrt, bis die Statusabfrage den Storno bestätigt
        $this->setzen($versandId, $erledigt ? 'storniert' : 'uebergeben', $erledigt ? 'storniert' : 'Storno angefragt');
        $this->briefStatus((int)$z['brief_id']);
        return $erledigt;
    }

    /** Unklaren Versand aufgeben, nachdem beim Dienst nachgesehen wurde; gibt den Brief wieder frei. @throws EingabeFehler */
    public function nichtAngekommen(int $versandId): void
    {
        $this->rechtPflicht();
        if ($this->zeile($versandId)['status'] !== 'unklar') {
            throw new EingabeFehler('Nur unklare Aufträge lassen sich so abschließen.');
        }
        $this->setzen($versandId, 'fehler', 'beim Dienst nicht angekommen');
    }

    private function zeile(int $versandId): array
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::SPALTEN . ' FROM kbs_brief_versand WHERE id = ? AND org_id = ?');
        $stmt->execute([$versandId, $this->orgId]);
        $z = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($z === false || $this->briefe->finden((int)$z['brief_id']) === null) {
            throw new EingabeFehler('Diesen Versand gibt es nicht.');
        }
        return $z;
    }

    private function rechtPflicht(): void
    {
        if (!self::darf($this->pdo, $this->orgId, $this->benutzerId)) {
            throw new EingabeFehler('Für den Versand über Briefdienste fehlt dir die Freigabe (Einstellungen → Benutzer).');
        }
    }

    private function nichtsOffen(int $briefId): void
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_brief_versand WHERE brief_id = ? AND org_id = ? AND status = 'unklar' AND test = 0");
        $stmt->execute([$briefId, $this->orgId]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new EingabeFehler('Zu diesem Brief ist ein Versand unklar. Bitte erst dessen Status klären.');
        }
    }

    private function vorbereiteteEntfernen(int $briefId): void
    {
        $stmt = $this->pdo->prepare("SELECT id, datei FROM kbs_brief_versand WHERE brief_id = ? AND org_id = ? AND status = 'vorbereitet'");
        $stmt->execute([$briefId, $this->orgId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $z) {
            $this->pdo->prepare('DELETE FROM kbs_brief_versand WHERE id = ?')->execute([$z['id']]);
            @unlink(Briefe::ordner($this->orgId) . '/' . basename((string)$z['datei']));
        }
    }

    private function setzen(int $versandId, string $status, string $meldung): void
    {
        $this->pdo->prepare('UPDATE kbs_brief_versand SET status = ?, extern_status = ? WHERE id = ? AND org_id = ?')
            ->execute([$status, mb_substr($meldung, 0, 255), $versandId, $this->orgId]);
    }

    private function briefStatus(int $briefId): void
    {
        $this->pdo->prepare("UPDATE kbs_briefe SET status = IF(EXISTS(SELECT 1 FROM kbs_brief_versand v WHERE v.brief_id = kbs_briefe.id AND " . Briefe::ECHT . "), 'versendet', 'entwurf')
                WHERE id = ? AND org_id = ?")->execute([$briefId, $this->orgId]);
    }
}
