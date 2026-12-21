<?php
declare(strict_types=1);

/**
 * Rechnungsvorlage einer Organisation (Texte, Aufbau, Briefpapier): eine Zeile je Organisation in
 * kbs_rechnung_vorlagen, als verschlüsseltes JSON. Ohne Eintrag gilt standard() – das ist die unveränderte Rechnung.
 * Pflichtangaben einer Rechnung haben hier keinen Schalter.
 */
final class RechnungVorlage
{
    public const PLATZHALTER = ['{nummer}', '{datum}', '{faellig}', '{betrag}', '{empfaenger}'];
    public const LOGO = ['rechts', 'links', 'aus'];
    public const SCHRIFT = ['klein', 'normal', 'gross'];

    /** Texte: Schlüssel => [Bezeichnung, höchstens Zeichen]. */
    private const TEXTE = ['betreff' => ['Der Betreff', 190], 'einleitung' => ['Die Einleitung', 2000], 'schluss' => ['Der Schlusstext', 2000]];
    private const SCHALTER = ['kopfband', 'absenderzeile', 'fusszeile', 'spalte_pos', 'spalte_einheit', 'fusszeile_bestaetigt'];
    /** Freie Ränder in mm: Schlüssel => [Bezeichnung, kleinster, größter Wert]. */
    private const RAENDER = ['rand_oben' => ['Der obere Rand', 20, 80], 'rand_unten' => ['Der untere Rand', 10, 60]];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    public static function standard(): array
    {
        return [
            'betreff' => '', 'einleitung' => '', 'schluss' => '',
            'kopfband' => true, 'absenderzeile' => true, 'fusszeile' => true, 'spalte_pos' => true, 'spalte_einheit' => true,
            'fusszeile_bestaetigt' => false, 'logo' => 'rechts', 'schrift' => 'normal',
            'briefpapier_seite1' => null, 'briefpapier_folge' => null, 'rand_oben' => 45, 'rand_unten' => 35,
        ];
    }

    /**
     * Prüft Eingaben (z. B. aus dem Formular) und liefert die vollständige Vorlage. Fehlende Schlüssel kommen aus
     * standard() – nicht aus der gespeicherten Vorlage –, unbekannte werden übergangen. Ein abgewählter Schalter muss
     * deshalb ausdrücklich mitkommen ('' oder '0').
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
                . 'dass Firmenangaben und Bankverbindung darauf stehen.');
        }
        return $v;
    }

    /** Prüft einen einzelnen Wert und bringt ihn in den richtigen Typ. @throws EingabeFehler */
    private function wert(string $schluessel, mixed $wert): mixed
    {
        if (isset(self::TEXTE[$schluessel])) {
            [$bezeichnung, $max] = self::TEXTE[$schluessel];
            if ($wert !== null && !is_string($wert)) {
                throw new EingabeFehler("$bezeichnung ist ungültig.");
            }
            $text = trim(str_replace(["\r\n", "\r"], "\n", (string)$wert));
            if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > $max) {
                throw new EingabeFehler("$bezeichnung ist zu lang oder ungültig (höchstens $max Zeichen).");
            }
            return $text;
        }
        if (in_array($schluessel, self::SCHALTER, true)) {
            $an = filter_var($wert, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            return $an ?? throw new EingabeFehler('Ein Schalter der Rechnungsvorlage hat einen ungültigen Wert.');
        }
        if (isset(self::RAENDER[$schluessel])) {
            [$bezeichnung, $min, $max] = self::RAENDER[$schluessel];
            $mm = filter_var($wert, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            if ($mm === false || is_bool($wert)) {
                throw new EingabeFehler("$bezeichnung muss zwischen $min und $max mm liegen (ganze Zahl).");
            }
            return $mm;
        }
        if ($schluessel === 'logo') {
            return in_array($wert, self::LOGO, true) ? $wert : throw new EingabeFehler('Bitte für das Logo „rechts“, „links“ oder „aus“ wählen.');
        }
        if ($schluessel === 'schrift') {
            return in_array($wert, self::SCHRIFT, true) ? $wert : throw new EingabeFehler('Bitte als Schriftgröße „klein“, „normal“ oder „groß“ wählen.');
        }
        return $this->briefpapier($wert);
    }

    /** ID eines Briefpapiers dieser Organisation; leer = keines. @throws EingabeFehler */
    private function briefpapier(mixed $wert): ?int
    {
        if ($wert === null || $wert === '') {
            return null;
        }
        $id = is_bool($wert) ? false : filter_var($wert, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false) {
            $stmt = $this->pdo->prepare('SELECT 1 FROM kbs_rechnung_briefpapier WHERE id = ? AND org_id = ?');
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
        $stmt = $this->pdo->prepare('SELECT vorlage FROM kbs_rechnung_vorlagen WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        return self::ausJson((string)$stmt->fetchColumn());
    }

    /**
     * Liest einen gespeicherten oder an einer Rechnung festgehaltenen Stand und ergänzt ihn aus standard(). Ohne
     * erneute Prüfung, damit auch ein älterer Stand lesbar bleibt; leer oder unlesbar gilt der Standard.
     */
    public static function ausJson(?string $json): array
    {
        $gespeichert = json_decode((string)$json, true);
        $v = self::standard();
        foreach ($v as $schluessel => $vorgabe) {
            if (is_array($gespeichert) && array_key_exists($schluessel, $gespeichert)) {
                $v[$schluessel] = $gespeichert[$schluessel];
            }
        }
        return $v;
    }

    /** Prüft und speichert; liefert die gespeicherte Vorlage. @throws EingabeFehler */
    public function speichern(array $eingabe): array
    {
        $v = $this->pruefen($eingabe);
        $json = Tresor::zu($this->orgId, json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->pdo->prepare('INSERT INTO kbs_rechnung_vorlagen (org_id, vorlage, geaendert_am) VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE vorlage = VALUES(vorlage), geaendert_am = NOW()')->execute([$this->orgId, $json]);
        return $v;
    }

    public function zuruecksetzen(): void
    {
        $this->pdo->prepare('DELETE FROM kbs_rechnung_vorlagen WHERE org_id = ?')->execute([$this->orgId]);
    }

    /** Ersetzt Platzhalter durch die Werte (Schlüssel wie „{nummer}“); Unbekanntes bleibt stehen. */
    public static function einsetzen(string $text, array $werte): string
    {
        return strtr($text, $werte);
    }

    /** @return string[] Angaben in geschweiften Klammern, die kein Platzhalter sind */
    public static function unbekannte(string $text): array
    {
        preg_match_all('/\{[^{}\r\n]*\}/', $text, $treffer);
        return array_values(array_unique(array_diff($treffer[0], self::PLATZHALTER)));
    }
}
