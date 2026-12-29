<?php
declare(strict_types=1);

/**
 * Werkzeuge des KI-Assistenten für Überweisungen. Er bereitet nur vor (ueberweisung_vorbereiten steht in Agent::SCHREIBEND);
 * freigegeben wird bei der Bank. Nur für Administratoren. Vom Modell zählt allein die ER-Nummer – IBAN und Betrag kommen
 * aus der Suite, und an das Modell geht die IBAN nur gekürzt.
 */
final class AgentUeberweisung
{
    public const NAMEN = ['ueberweisbare_rechnungen' => 'Überweisbare Rechnungen', 'ueberweisung_vorbereiten' => 'Überweisung vorbereiten'];

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId)
    {
    }

    public static function werkzeuge(): array
    {
        $objekt = static fn(array $p, array $pflicht) => ['type' => 'object', 'properties' => (object)$p, 'required' => $pflicht, 'additionalProperties' => false];
        return [
            ['name' => 'ueberweisbare_rechnungen', 'description' => 'Freigegebene Lieferantenrechnungen, für die noch keine Überweisung vorbereitet ist.', 'input_schema' => $objekt([], [])],
            ['name' => 'ueberweisung_vorbereiten', 'description' => 'Bereitet die Überweisung einer freigegebenen Lieferantenrechnung vor. Es wird kein Geld bewegt: Der Benutzer gibt sie anschließend selbst bei seiner Bank frei. '
                . 'Wird erst nach Zustimmung des Benutzers ausgeführt. IBAN und Betrag bestimmt die Suite.',
                'input_schema' => $objekt(['er_nummer' => ['type' => 'string', 'description' => 'Eigene Nummer der Eingangsrechnung (ER-…) aus ueberweisbare_rechnungen']], ['er_nummer'])],
        ];
    }

    /** Frage zur Zustimmung: nennt alles, was überwiesen würde. @throws EingabeFehler */
    public function beschreibung(string $name, array $e): string
    {
        $r = $this->rechnung($e);
        $v = (new Ueberweisungen($this->pdo, $this->orgId))->vorschau((int)$r['id']);
        return 'Überweisung vorbereiten für Rechnung ' . $r['er_nummer'] . ': Empfänger ' . $v['empfaenger'] . ', IBAN ' . trim(chunk_split($v['iban'], 4, ' '))
            . ', Betrag ' . Geld::format($v['betrag_cent'], true) . ', Verwendungszweck „' . $v['zweck'] . '“.'
            . ($v['iban_quelle'] === 'lieferant' ? ' Die IBAN stammt vom Lieferanten, auf der Rechnung steht keine.' : '')
            . ($v['abweichung'] ? ' Achtung: Die IBAN der Rechnung weicht von der beim Lieferanten ab. Bitte vor dem Zahlen nachprüfen.' : '')
            . ($v['schon_bezahlt'] !== null ? ' Achtung: Derselbe Betrag wurde schon an diese IBAN überwiesen, die Rechnung dazu fehlt. Bitte beim Konto prüfen.' : '')
            . ($v['skonto_abgelaufen'] ? ' Die Skontofrist ist abgelaufen.' : '')
            . ($v['lastschrift'] ? ' Achtung: Laut Rechnung wird per Lastschrift eingezogen – dann nicht überweisen.' : '')
            . ' Bezahlt wird erst, wenn ihr sie bei der Bank freigebt. Auf der Seite „Überweisungen“ gibt es dafür einen QR-Code zum Scannen oder eine SEPA-Datei.';
    }

    public function ausfuehren(string $name, array $e): string
    {
        $j = static fn($d): string => (string)json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $u = new Ueberweisungen($this->pdo, $this->orgId);
        $benutzer = $this->administrator();
        if ($name === 'ueberweisbare_rechnungen') {
            $liste = [];
            foreach (array_slice($u->vorbereitbar(), 0, 100) as $r) {
                $zeile = ['er_nummer' => $r['er_nummer'], 'lieferant' => $r['firmenname'], 'faellig' => $r['faellig']];
                try {
                    $v = $u->vorschau((int)$r['id']);
                    $zeile += ['betrag' => Geld::format($v['betrag_cent'], true), 'iban' => self::gekuerzt($v['iban']), 'lastschrift' => $v['lastschrift']];
                } catch (EingabeFehler $f) {
                    $zeile['hindernis'] = $f->getMessage();
                }
                $liste[] = $zeile;
            }
            return $j($liste ?: ['hinweis' => 'Keine freigegebene Rechnung ohne Überweisung.']);
        }
        // Nur was der Benutzer gesehen hat: Hat sich seit der Frage etwas geändert, wird neu gefragt
        if (($e['bestaetigt'] ?? '') !== $this->beschreibung($name, $e)) {
            throw new EingabeFehler('Die Angaben haben sich seit der Frage geändert. Es wurde nichts vorbereitet; bitte erneut vorschlagen, damit der Benutzer die neuen Angaben sieht.');
        }
        $r = $this->rechnung($e);
        $u->vorbereiten((int)$r['id'], $benutzer);
        $z = $u->fuerRechnung((int)$r['id']);
        return $j(['ok' => true, 'status' => 'vorbereitet, noch nicht bezahlt', 'betrag' => Geld::format((int)$z['betrag_cent'], true), 'iban' => self::gekuerzt((string)$z['iban']),
            'naechster_schritt' => 'Der Benutzer gibt die Überweisung auf der Seite „Überweisungen“ bei seiner Bank frei.', 'url' => url('eingangsrechnungen/ueberweisungen.php')]);
    }

    /** Was von den Angaben des Modells in die Freigabe übernommen wird, samt der gezeigten Frage. */
    public static function festlegen(array $e, string $beschreibung): array
    {
        return ['er_nummer' => (string)($e['er_nummer'] ?? ''), 'bestaetigt' => $beschreibung];
    }

    private function administrator(): array
    {
        $b = (new Benutzer($this->pdo, $this->orgId))->nachId($this->benutzerId);
        if (($b['rolle'] ?? '') !== 'admin') {
            throw new EingabeFehler('Überweisungen darf nur ein Administrator bearbeiten.');
        }
        return $b;
    }

    private function rechnung(array $e): array
    {
        $this->administrator();
        $nummer = mb_strtoupper(trim((string)($e['er_nummer'] ?? '')));
        foreach ((new Eingangsrechnungen($this->pdo, $this->orgId))->liste() as $r) {
            if ($nummer !== '' && mb_strtoupper((string)$r['er_nummer']) === $nummer) {
                return $r;
            }
        }
        throw new EingabeFehler('Diese Eingangsrechnung gibt es nicht.');
    }

    private static function gekuerzt(string $iban): string
    {
        return substr($iban, 0, 4) . '…' . substr($iban, -4);
    }
}
