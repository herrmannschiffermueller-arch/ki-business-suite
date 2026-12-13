<?php
declare(strict_types=1);

/**
 * Anhänge für Mails des KI-Assistenten. Das Modell nennt nur Referenzen; Name, Größe und Inhalt ermittelt der Server –
 * für die Freigabe im Browser und noch einmal beim Versand:
 *
 *   upload:<ID>                       im KI-Assistenten hochgeladene Datei (AgentUpload)
 *   archiv:<ID>                       Eintrag im Archiv der Organisation (App „Archiv“, ohne Personalunterlagen)
 *   mail:<Postfach>:<Mail-ID>:<Nr>    Anhang einer vorhandenen Mail
 *   drive:<Datei-ID>                  Datei aus dem verbundenen Google Drive
 *
 * Inhalte von Anhängen gehen nie an das KI-Modell.
 */
final class AgentAnhaenge
{
    public const MAX_ANZAHL = 5;
    public const MAX_BYTES = AgentUpload::MAX_BYTES;
    private const MAX_ARCHIVTREFFER = 15;

    private array $org;

    public function __construct(array $org, private int $benutzerId, private PDO $pdo, private array $konten)
    {
        // Sicht des Benutzers: Für ihn gesperrte Apps (Archiv) zählen als abgeschaltet.
        $b = (new Benutzer($pdo, (int)$org['id']))->nachId($benutzerId);
        $this->org = $b !== null ? Apps::mitBenutzer($org, $b) : $org;
    }

    /** Für den Besitzer der Postfächer, sonst Fehler. */
    public static function fuer(array $org, int $benutzerId, PDO $pdo): self
    {
        if (Agent::lokal($org) || !AgentBausteine::darf($org, $benutzerId, 'mail', $pdo)) {
            throw new EingabeFehler('Die Postfächer sind für diesen Benutzer nicht freigeschaltet.');
        }
        return new self($org, $benutzerId, $pdo, AgentBausteine::postfaecher($org, $benutzerId, $pdo));
    }

    /** Ein Anhang einer Mail zum Herunterladen im Browser. @return array{name:string, inhalt:string, typ:string} */
    public static function ausMail(array $org, int $benutzerId, PDO $pdo, string $postfach, int $id, int $nr): array
    {
        return self::fuer($org, $benutzerId, $pdo)->mailAnhang($postfach, $id, $nr);
    }

    private function mailAnhang(string $postfach, int $id, int $nr): array
    {
        $konto = $this->konten[$postfach] ?? throw new EingabeFehler('Das Postfach „' . mb_substr($postfach, 0, 20) . '“ gibt es nicht.');
        try {
            $mail = Postfachzugriff::holeMail($konto, $id, true);
        } catch (EingabeFehler $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new EingabeFehler($e->getMessage());
        }
        if ($mail['unvollstaendig']) {
            throw new EingabeFehler('Die Mail ist zu groß, um ihre Anhänge zu laden.');
        }
        return $mail['anhaenge'][$nr - 1] ?? throw new EingabeFehler('Diesen Anhang gibt es in der Mail nicht.');
    }

    private function archiv(): ?Archiv
    {
        return Apps::an($this->org, 'archiv') ? new Archiv($this->pdo, (int)$this->org['id'], $this->benutzerId) : null;
    }

    private function ausArchiv(int $id): array
    {
        $archiv = $this->archiv() ?? throw new EingabeFehler('Die App „Archiv“ ist nicht freigeschaltet.');
        $eintrag = $archiv->finden($id);
        $inhalt = $eintrag !== null ? $archiv->inhalt($eintrag) : null;
        if ($inhalt === null) {
            throw new EingabeFehler('Diesen Eintrag gibt es im Archiv nicht.');
        }
        return ['name' => Archiv::sichererDateiname((string)$eintrag['dateiname']), 'inhalt' => $inhalt, 'typ' => (string)$eintrag['mime']];
    }

    /**
     * Löst Referenzen auf.
     *
     * @return list<array{ref:string, name:string, inhalt:string, typ:string, herkunft:string}>
     */
    public function aufloesen(array $referenzen): array
    {
        if (count($referenzen) > self::MAX_ANZAHL) {
            throw new EingabeFehler('Höchstens ' . self::MAX_ANZAHL . ' Anhänge sind erlaubt.');
        }
        $aus = [];
        $summe = 0;
        foreach ($referenzen as $ref) {
            $ref = is_string($ref) ? trim($ref) : '';
            if (preg_match('/^upload:(\d{1,10})$/D', $ref, $m)) {
                $d = AgentUpload::lesen($this->pdo, (int)$this->org['id'], $this->benutzerId, (int)$m[1]);
                $d += ['typ' => Archiv::mimeTyp($d['inhalt'], $d['name'])];
                $herkunft = 'hochgeladen';
            } elseif (preg_match('/^archiv:(\d{1,10})$/D', $ref, $m)) {
                $d = $this->ausArchiv((int)$m[1]);
                $herkunft = 'aus dem Archiv';
            } elseif (preg_match('/^mail:([a-z]{1,10}):(\d{1,18}):(\d{1,2})$/D', $ref, $m)) {
                $d = $this->mailAnhang($m[1], (int)$m[2], (int)$m[3]);
                $herkunft = 'aus einer Mail';
            } elseif (preg_match('/^drive:([A-Za-z0-9_-]{10,200})$/D', $ref, $m)) {
                $google = AgentGoogle::fuer($this->org, $this->benutzerId, $this->pdo) ?? throw new EingabeFehler('Google ist nicht verbunden.');
                $d = $google->datei($m[1], self::MAX_BYTES);
                $herkunft = 'aus Google Drive';
            } else {
                throw new EingabeFehler('Die Anhang-Angabe „' . mb_substr($ref, 0, 60) . '“ ist unbekannt.');
            }
            $summe += strlen($d['inhalt']);
            if ($summe > self::MAX_BYTES) {
                throw new EingabeFehler('Die Anhänge dürfen zusammen höchstens ' . (self::MAX_BYTES / 1048576) . ' MB groß sein.');
            }
            $aus[] = ['ref' => $ref, 'name' => Mime::reinerName($d['name']), 'inhalt' => $d['inhalt'], 'typ' => $d['typ'], 'herkunft' => $herkunft];
        }
        return $aus;
    }

    /** Nach dem Versand: hochgeladene Dateien löschen, die Entnahme aus dem Archiv protokollieren. */
    public function verbraucht(array $anhaenge, array $empfaenger): void
    {
        foreach ($anhaenge as $a) {
            [$art, $id] = explode(':', $a['ref']) + [1 => ''];
            if ($art === 'upload') {
                AgentUpload::loeschen($this->pdo, (int)$this->org['id'], $this->benutzerId, (int)$id);
            } elseif ($art === 'archiv') {
                $this->archiv()?->protokollieren('herunterladen', (int)$id, ['zweck' => 'Mailanhang im KI-Assistenten', 'an' => implode(', ', $empfaenger)]);
            }
        }
    }

    /** Hochgeladene Dateien als Zeilen „upload:<ID> — Name (Größe)“ oder ''. */
    public function uploadZeilen(): string
    {
        return implode("\n", array_map(static fn(array $u): string => "- upload:{$u['id']} — {$u['name']} (" . Archiv::groesseText($u['groesse']) . ')',
            AgentUpload::liste($this->pdo, (int)$this->org['id'], $this->benutzerId)));
    }

    /** Für das Modell: was sich anhängen lässt (hochgeladene Dateien und Treffer im Archiv). */
    public function verzeichnis(string $suche): string
    {
        $uploads = $this->uploadZeilen();
        $text = "Hochgeladene Dateien:\n" . ($uploads !== '' ? $uploads : '- keine');
        $archiv = $this->archiv();
        if ($archiv === null) {
            return $text . "\n\nDas Archiv ist nicht freigeschaltet.";
        }
        $treffer = $archiv->suchen(['q' => mb_substr(trim($suche), 0, 100), 'status' => 'aktiv'], false, 1, self::MAX_ARCHIVTREFFER);
        $zeilen = array_map(static fn(array $e): string => "- archiv:{$e['id']} — " . Archiv::sichererDateiname((string)$e['dateiname'])
            . ' (' . Archiv::groesseText((int)$e['groesse']) . ", {$e['archivnummer']}, " . substr((string)$e['angelegt_am'], 0, 10) . ')', $treffer['eintraege']);
        return $text . "\n\nArchiv (" . $treffer['gesamt'] . " Treffer, neueste zuerst):\n" . ($zeilen !== [] ? implode("\n", $zeilen) : '- keine');
    }
}
