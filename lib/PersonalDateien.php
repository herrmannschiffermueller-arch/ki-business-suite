<?php
declare(strict_types=1);

/**
 * Mitarbeiterlisten aus CSV, Excel (XLSX), Word (DOCX), PDF und Fotos (PNG, JPG). Tabellen mit erkennbarer Kopfzeile
 * (CSV, XLSX, DOCX) liest die Suite selbst, ohne KI – die Daten bleiben im Haus. PDF, Bilder und Office-Dateien ohne
 * solche Tabelle liest ein KI-Modell (PersonalKi). Alle Wege liefern die Zeilen von PersonalImport::lesen().
 * Excel, Word und Bilder werden mit den Lesern von MitgliederDateien gelesen (ohne Composer und ohne ZipArchive).
 */
final class PersonalDateien
{
    public const MAX_BYTES = MitgliederDateien::MAX_BYTES;
    public const ENDUNGEN = MitgliederDateien::ENDUNGEN;

    /**
     * @return array{zeilen: list<array<string,string>>, spalten: list<string>, quelle: string, modell: string, hinweis: string}
     * quelle: „csv“, „tabelle“ oder „ki“. $modellId leer = Standardmodell; $client ersetzt den Client (Tests).
     * @throws EingabeFehler mit verständlicher Meldung
     */
    public static function lesen(PDO $pdo, int $orgId, string $inhalt, string $name, string $modellId = '', ?KiModell $client = null): array
    {
        try {
            return self::lesenOhneUmbenennen($pdo, $orgId, $inhalt, $name, $modellId, $client);
        } catch (EingabeFehler $ex) {
            // Die gemeinsamen Leser nennen die Grenze „Mitglieder“; hier geht es um Mitarbeiter
            throw new EingabeFehler(str_replace(['Mitglieder', 'Mitglied'], ['Mitarbeiter', 'Mitarbeiter'], $ex->getMessage()));
        }
    }

    private static function lesenOhneUmbenennen(PDO $pdo, int $orgId, string $inhalt, string $name, string $modellId, ?KiModell $client): array
    {
        $e = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($inhalt === '') {
            throw new EingabeFehler('Die Datei ist leer.');
        }
        if (strlen($inhalt) > self::MAX_BYTES) {
            throw new EingabeFehler('Die Datei ist zu groß (höchstens ' . (self::MAX_BYTES / 1048576) . ' MB).');
        }
        $ki = fn(array $bloecke): array => PersonalKi::lesen($pdo, $orgId, $bloecke, $modellId, $client) + ['quelle' => 'ki', 'hinweis' => ''];
        switch ($e) {
            case 'csv':
            case 'txt':
                return PersonalImport::lesen($inhalt) + ['quelle' => 'csv', 'modell' => '', 'hinweis' => ''];
            case 'xlsx':
            case 'docx':
                $datei = $e === 'xlsx' ? MitgliederDateien::xlsx($inhalt) : MitgliederDateien::docx($inhalt);
                $gelesen = self::ausTabellen($datei['tabellen'], $e === 'xlsx' ? 'Tabellenblätter' : 'Tabellen');
                if ($gelesen !== null) {
                    return $gelesen + ['quelle' => 'tabelle', 'modell' => ''];
                }
                if (trim($datei['text']) === '') {
                    throw new EingabeFehler('Die Datei enthält keinen Text und keine Tabelle.');
                }
                return $ki(PersonalKi::textBloecke($datei['text']));
            case 'pdf':
                if (!str_contains(substr($inhalt, 0, 1024), '%PDF-')) {
                    throw new EingabeFehler('Die Datei ist keine lesbare PDF-Datei.');
                }
                $text = WissenText::auslesen($inhalt, 'application/pdf', 'datei.pdf');
                return $ki($text !== null ? PersonalKi::textBloecke($text) : PersonalKi::dateiBloecke('application/pdf', $inhalt));
            case 'png':
            case 'jpg':
            case 'jpeg':
                [$mime, $daten] = MitgliederDateien::bild($inhalt);
                return $ki(PersonalKi::dateiBloecke($mime, $daten));
            default:
                $tipp = in_array($e, ['doc', 'xls', 'ods', 'odt', 'numbers', 'pages'], true) ? ' Bitte die Datei als XLSX, DOCX, CSV oder PDF speichern.' : '';
                throw new EingabeFehler('Das Dateiformat „' . ($e !== '' ? '.' . $e : 'ohne Endung') . '“ lässt sich nicht importieren.' . $tipp
                    . ' Möglich sind CSV, XLSX, DOCX, PDF, PNG und JPG.');
        }
    }

    /**
     * Erste Tabelle mit erkennbarer Kopfzeile (in den ersten 10 Zeilen); weitere mit derselben Kopfzeile werden angehängt.
     * Alles andere wird nicht übernommen und im Hinweis genannt. null = keine Tabelle mit Kopfzeile und Daten.
     * @param list<array{name:string, zeilen:array<int,list<string>>}> $tabellen
     */
    private static function ausTabellen(array $tabellen, string $art): ?array
    {
        $erste = null;
        $zeilen = [];
        $spalten = [];
        $namen = [];
        $ausgelassen = 0;
        foreach ($tabellen as $t) {
            $kopf = null;
            foreach (array_slice($t['zeilen'], 0, 10, true) as $nr => $felder) {
                if (PersonalImport::kopfFelder($felder) !== []) {
                    $kopf = $nr;
                    break;
                }
            }
            $daten = $kopf === null ? 0 : count(array_filter(array_keys($t['zeilen']), fn($nr) => $nr > $kopf));
            if ($daten === 0 || ($erste !== null && PersonalImport::kopfFelder($t['zeilen'][$kopf]) !== $erste)) {
                $ausgelassen += $t['zeilen'] === [] ? 0 : 1;
                continue;
            }
            $erste ??= PersonalImport::kopfFelder($t['zeilen'][$kopf]);
            $g = PersonalImport::ausTabelle($t['zeilen'], $kopf);
            array_push($zeilen, ...$g['zeilen']);
            $spalten = $g['spalten'];
            $namen[] = $t['name'];
            if (count($zeilen) > PersonalImport::MAX_ZEILEN) {
                throw new EingabeFehler('Die Datei hat mehr als ' . PersonalImport::MAX_ZEILEN . ' Mitarbeiter – bitte aufteilen.');
            }
        }
        if ($zeilen === []) {
            return null;
        }
        $hinweis = $ausgelassen === 0 ? '' : 'Nicht übernommen: ' . $ausgelassen . ' weitere ' . $art . ' ohne passende Kopfzeile. Übernommen wurde: ' . implode(', ', $namen) . '.';
        return ['zeilen' => $zeilen, 'spalten' => $spalten, 'hinweis' => $hinweis];
    }
}
