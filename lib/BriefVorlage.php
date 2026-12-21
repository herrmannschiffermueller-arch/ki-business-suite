<?php
declare(strict_types=1);

/**
 * Briefvorlage einer Organisation (Grußformel, Aufbau, Briefpapier): eine Zeile je Organisation in
 * kbs_brief_vorlagen als verschlüsseltes JSON. Ohne Eintrag gilt standard().
 */
final class BriefVorlage
{
    public const LOGO = ['rechts', 'links', 'aus'];
    public const SCHRIFT = ['klein', 'normal', 'gross'];
    private const SCHALTER = ['kopfband', 'absenderzeile', 'fusszeile', 'bankverbindung', 'fusszeile_bestaetigt'];
    /** Freie Ränder in mm: Schlüssel => [Bezeichnung, kleinster, größter Wert]. */
    private const RAENDER = ['rand_oben' => ['Der obere Rand', 20, 80], 'rand_unten' => ['Der untere Rand', 10, 60]];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    public static function standard(): array
    {
        return [
            'gruss' => 'Mit freundlichen Grüßen', 'kopfband' => true, 'absenderzeile' => true, 'fusszeile' => true,
            'bankverbindung' => false, 'fusszeile_bestaetigt' => false, 'logo' => 'rechts', 'schrift' => 'normal',
            'briefpapier_seite1' => null, 'briefpapier_folge' => null, 'rand_oben' => 45, 'rand_unten' => 35,
        ];
    }

    /**
     * Fehlende Schlüssel kommen aus standard(), unbekannte werden übergangen; ein abgewählter Schalter muss
     * ausdrücklich mitkommen ('' oder '0').
     * @throws EingabeFehler
     */
    public function pruefen(array $eingabe): array
    {
        $v = self::standard();
        foreach ($v as $schluessel => $vorgabe) {
            if (array_key_exists($schluessel, $eingabe)) {
                $v[$schluessel] = $this->wert($schluessel, $eingabe[$schluessel]);
            }
        }
        if (!$v['fusszeile'] && ($v['briefpapier_seite1'] === null || !$v['fusszeile_bestaetigt'])) {
            throw new EingabeFehler('Die Fußzeile lässt sich nur ausschalten, wenn ein Briefpapier für die erste Seite gewählt und bestätigt ist, '
                . 'dass die Firmenangaben darauf stehen.');
        }
        return $v;
    }

    private function wert(string $schluessel, mixed $wert): mixed
    {
        if ($schluessel === 'gruss') {
            $text = is_string($wert) ? trim($wert) : '';
            if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > 100 || str_contains($text, "\n")) {
                throw new EingabeFehler('Die Grußformel ist zu lang oder ungültig (höchstens 100 Zeichen, eine Zeile).');
            }
            return $text;
        }
        if (in_array($schluessel, self::SCHALTER, true)) {
            $an = filter_var($wert, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            return $an ?? throw new EingabeFehler('Ein Schalter der Briefvorlage hat einen ungültigen Wert.');
        }
        if (isset(self::RAENDER[$schluessel])) {
            [$bezeichnung, $min, $max] = self::RAENDER[$schluessel];
            $mm = is_bool($wert) ? false : filter_var($wert, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            return $mm !== false ? $mm : throw new EingabeFehler("$bezeichnung muss zwischen $min und $max mm liegen (ganze Zahl).");
        }
        if ($schluessel === 'logo') {
            return in_array($wert, self::LOGO, true) ? $wert : throw new EingabeFehler('Bitte für das Logo „rechts“, „links“ oder „aus“ wählen.');
        }
        if ($schluessel === 'schrift') {
            return in_array($wert, self::SCHRIFT, true) ? $wert : throw new EingabeFehler('Bitte als Schriftgröße „klein“, „normal“ oder „groß“ wählen.');
        }
        if ($wert === null || $wert === '') {
            return null;
        }
        $id = is_bool($wert) ? false : filter_var($wert, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false) {
            $stmt = $this->pdo->prepare('SELECT 1 FROM kbs_brief_papier WHERE id = ? AND org_id = ?');
            $stmt->execute([$id, $this->orgId]);
            if ($stmt->fetchColumn() !== false) {
                return $id;
            }
        }
        throw new EingabeFehler('Das gewählte Briefpapier wurde nicht gefunden.');
    }

    /** Die gespeicherte Vorlage, sonst der Standard. */
    public function laden(): array
    {
        $stmt = $this->pdo->prepare('SELECT vorlage FROM kbs_brief_vorlagen WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $gespeichert = json_decode((string)$stmt->fetchColumn(), true);
        $v = self::standard();
        return is_array($gespeichert) ? array_replace($v, array_intersect_key($gespeichert, $v)) : $v;
    }

    /** @throws EingabeFehler */
    public function speichern(array $eingabe): array
    {
        $v = $this->pruefen($eingabe);
        $json = Tresor::zu($this->orgId, json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->pdo->prepare('INSERT INTO kbs_brief_vorlagen (org_id, vorlage, geaendert_am) VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE vorlage = VALUES(vorlage), geaendert_am = NOW()')->execute([$this->orgId, $json]);
        return $v;
    }

    public function zuruecksetzen(): void
    {
        $this->pdo->prepare('DELETE FROM kbs_brief_vorlagen WHERE org_id = ?')->execute([$this->orgId]);
    }
}
