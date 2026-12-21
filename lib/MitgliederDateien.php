<?php
declare(strict_types=1);

/**
 * Mitgliederlisten aus CSV, Excel (XLSX), Word (DOCX), PDF und Fotos (PNG, JPG). Tabellen mit erkennbarer Kopfzeile
 * (CSV, XLSX, DOCX) liest die Suite selbst, ohne KI – die Daten bleiben im Haus. PDF, Bilder und Office-Dateien ohne
 * solche Tabelle liest ein KI-Modell (MitgliederKi). Alle Wege liefern die Zeilen von MitgliederImport::lesen().
 * XLSX und DOCX werden ohne Composer und ohne ZipArchive gelesen (WissenText::zipLesen).
 */
final class MitgliederDateien
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    /** Größere Fotos nehmen die KI-Anbieter nicht an; sie werden vorher verkleinert. */
    private const MAX_BILD_BYTES = 3500000;
    private const BILD_KANTE = 2400;
    public const ENDUNGEN = '.csv,.txt,.xlsx,.docx,.pdf,.png,.jpg,.jpeg';

    /**
     * @return array{zeilen: list<array<string,string>>, spalten: list<string>, quelle: string, modell: string, hinweis: string}
     * quelle: „csv“, „tabelle“ oder „ki“. $modellId leer = Standardmodell; $client ersetzt den Client (Tests).
     * @throws EingabeFehler mit verständlicher Meldung
     */
    public static function lesen(PDO $pdo, int $orgId, string $inhalt, string $name, string $modellId = '', ?KiModell $client = null): array
    {
        $e = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($inhalt === '') {
            throw new EingabeFehler('Die Datei ist leer.');
        }
        if (strlen($inhalt) > self::MAX_BYTES) {
            throw new EingabeFehler('Die Datei ist zu groß (höchstens ' . (self::MAX_BYTES / 1048576) . ' MB).');
        }
        $ki = fn(array $bloecke): array => MitgliederKi::lesen($pdo, $orgId, $bloecke, $modellId, $client) + ['quelle' => 'ki', 'hinweis' => ''];
        switch ($e) {
            case 'csv':
            case 'txt':
                return MitgliederImport::lesen($inhalt) + ['quelle' => 'csv', 'modell' => '', 'hinweis' => ''];
            case 'xlsx':
            case 'docx':
                $datei = $e === 'xlsx' ? self::xlsx($inhalt) : self::docx($inhalt);
                $gelesen = self::ausTabellen($datei['tabellen'], $e === 'xlsx' ? 'Tabellenblätter' : 'Tabellen');
                if ($gelesen !== null) {
                    return $gelesen + ['quelle' => 'tabelle', 'modell' => ''];
                }
                if (trim($datei['text']) === '') {
                    throw new EingabeFehler('Die Datei enthält keinen Text und keine Tabelle.');
                }
                return $ki(MitgliederKi::textBloecke($datei['text']));
            case 'pdf':
                if (!str_contains(substr($inhalt, 0, 1024), '%PDF-')) {
                    throw new EingabeFehler('Die Datei ist keine lesbare PDF-Datei.');
                }
                $text = WissenText::auslesen($inhalt, 'application/pdf', 'datei.pdf');
                return $ki($text !== null ? MitgliederKi::textBloecke($text) : MitgliederKi::dateiBloecke('application/pdf', $inhalt));
            case 'png':
            case 'jpg':
            case 'jpeg':
                [$mime, $daten] = self::bild($inhalt);
                return $ki(MitgliederKi::dateiBloecke($mime, $daten));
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
                if (MitgliederImport::kopfFelder($felder) !== []) {
                    $kopf = $nr;
                    break;
                }
            }
            $daten = $kopf === null ? 0 : count(array_filter(array_keys($t['zeilen']), fn($nr) => $nr > $kopf));
            if ($daten === 0 || ($erste !== null && MitgliederImport::kopfFelder($t['zeilen'][$kopf]) !== $erste)) {
                $ausgelassen += $t['zeilen'] === [] ? 0 : 1;
                continue;
            }
            $erste ??= MitgliederImport::kopfFelder($t['zeilen'][$kopf]);
            $g = MitgliederImport::ausTabelle($t['zeilen'], $kopf);
            array_push($zeilen, ...$g['zeilen']);
            $spalten = $g['spalten'];
            $namen[] = $t['name'];
            if (count($zeilen) > MitgliederImport::MAX_ZEILEN) {
                throw new EingabeFehler('Die Datei hat mehr als ' . MitgliederImport::MAX_ZEILEN . ' Mitglieder – bitte aufteilen.');
            }
        }
        if ($zeilen === []) {
            return null;
        }
        $hinweis = $ausgelassen === 0 ? '' : 'Nicht übernommen: ' . $ausgelassen . ' weitere ' . $art . ' ohne passende Kopfzeile. Übernommen wurde: ' . implode(', ', $namen) . '.';
        return ['zeilen' => $zeilen, 'spalten' => $spalten, 'hinweis' => $hinweis];
    }

    private static function xmlText(string $xml): string
    {
        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    // ---------- Excel ----------

    /** Sichtbare Tabellenblätter mit den Zellen an ihrer Spalte (leere Zellen fehlen in der Datei). Auch von PersonalDateien genutzt. */
    public static function xlsx(string $inhalt): array
    {
        $d = WissenText::zipLesen($inhalt, null, '#^xl/(workbook\.xml|_rels/workbook\.xml\.rels|sharedStrings\.xml|styles\.xml|worksheets/[^/]+\.xml)$#');
        if ($d === null || !isset($d['xl/workbook.xml'], $d['xl/_rels/workbook.xml.rels'])) {
            throw new EingabeFehler('Die Excel-Datei lässt sich nicht lesen. Sie ist beschädigt, mit einem Kennwort geschützt, zu groß oder keine XLSX-Datei.');
        }
        // Manche Programme schreiben die Elemente mit Namensraum-Vorsatz (<x:row>)
        $d = array_map(fn($x) => (string)preg_replace('#<(/?)[A-Za-z]\w*:#', '<$1', $x), $d);
        $texte = [];
        preg_match_all('#<si\b[^>]*?(?:/>|>(.*?)</si>)#s', $d['xl/sharedStrings.xml'] ?? '', $m);
        foreach ($m[1] as $si) {
            preg_match_all('#<t\b[^>]*(?<!/)>(.*?)</t>#s', (string)preg_replace('#<rPh\b.*?</rPh>#s', '', $si), $t);
            $texte[] = self::xmlText(implode('', $t[1]));
        }
        $formate = self::formate($d['xl/styles.xml'] ?? '');
        $basis = preg_match('#<workbookPr\b[^>]*date1904="(1|true)"#', $d['xl/workbook.xml']) ? '1904-01-01' : '1899-12-30';
        $ziele = [];
        preg_match_all('#<Relationship\b[^>]*>#', $d['xl/_rels/workbook.xml.rels'], $rels);
        foreach ($rels[0] as $r) {
            if (preg_match('#\bId="([^"]+)"#', $r, $id) && preg_match('#\bTarget="([^"]+)"#', $r, $ziel)) {
                $ziele[$id[1]] = str_starts_with($ziel[1], '/') ? ltrim($ziel[1], '/') : 'xl/' . $ziel[1];
            }
        }
        $tabellen = [];
        $alles = [];
        preg_match_all('#<sheet\b[^>]*>#', $d['xl/workbook.xml'], $blaetter);
        foreach ($blaetter[0] as $blatt) {
            if (preg_match('#\bstate="(hidden|veryHidden)"#', $blatt) || !preg_match('#\br:id="([^"]+)"#', $blatt, $id)) {
                continue;
            }
            $name = preg_match('#\bname="([^"]*)"#', $blatt, $n) ? self::xmlText($n[1]) : '';
            $zeilen = [];
            $nr = 0;
            preg_match_all('#<row\b([^>]*?)(?:/>|>(.*?)</row>)#s', $d[$ziele[$id[1]] ?? ''] ?? '', $reihen, PREG_SET_ORDER);
            foreach ($reihen as $reihe) {
                $nr = preg_match('#\br="(\d+)"#', $reihe[1], $r) ? (int)$r[1] : $nr + 1;
                preg_match_all('#<c\b([^>]*?)(?:/>|>(.*?)</c>)#s', $reihe[2] ?? '', $zellen, PREG_SET_ORDER);
                $felder = [];
                $spalte = -1;
                foreach ($zellen as $z) {
                    $spalte = preg_match('#\br="([A-Z]{1,3})\d+"#', $z[1], $s) ? self::spalte($s[1]) : $spalte + 1;
                    if ($spalte <= 200) {
                        $felder[$spalte] = self::zellwert($z[1], $z[2] ?? '', $texte, $formate, $basis);
                    }
                }
                if (implode('', $felder) === '') {
                    continue;
                }
                $voll = array_replace(array_fill(0, max(array_keys($felder)) + 1, ''), $felder);
                $zeilen[$nr] = $voll;
                $alles[] = implode("\t", $voll);
                if (count($zeilen) > MitgliederImport::MAX_ZEILEN + 20) {
                    throw new EingabeFehler('Die Datei hat mehr als ' . MitgliederImport::MAX_ZEILEN . ' Mitglieder – bitte aufteilen.');
                }
            }
            $tabellen[] = ['name' => $name, 'zeilen' => $zeilen];
        }
        return ['tabellen' => $tabellen, 'text' => implode("\n", $alles)];
    }

    private static function spalte(string $buchstaben): int
    {
        $n = 0;
        foreach (str_split($buchstaben) as $b) {
            $n = $n * 26 + ord($b) - 64;
        }
        return $n - 1;
    }

    /** Zellformat je Stilnummer: „datum“, ein Format aus führenden Nullen („00000“ für Postleitzahlen) oder ''. */
    private static function formate(string $styles): array
    {
        $eigene = [];
        preg_match_all('#<numFmt\b[^>]*>#', $styles, $m);
        foreach ($m[0] as $f) {
            if (preg_match('#\bnumFmtId="(\d+)"#', $f, $id) && preg_match('#\bformatCode="([^"]*)"#', $f, $code)) {
                $eigene[(int)$id[1]] = self::xmlText($code[1]);
            }
        }
        if (!preg_match('#<cellXfs\b[^>]*>(.*?)</cellXfs>#s', $styles, $xfs)) {
            return [];
        }
        $aus = [];
        preg_match_all('#<xf\b[^>]*>#', $xfs[1], $m);
        foreach ($m[0] as $xf) {
            $id = preg_match('#\bnumFmtId="(\d+)"#', $xf, $n) ? (int)$n[1] : 0;
            $code = $eigene[$id] ?? '';
            $nackt = (string)preg_replace('#"[^"]*"|\[[^\]]*\]|\\\\.#', '', $code);
            $aus[] = match (true) {
                ($id >= 14 && $id <= 17) || $id === 22 || preg_match('/[dy]/i', $nackt) === 1 => 'datum',
                preg_match('/^0{2,}$/', $code) === 1 => $code,
                default => '',
            };
        }
        return $aus;
    }

    private static function zellwert(string $attribute, string $inneres, array $texte, array $formate, string $basis): string
    {
        $typ = preg_match('#\bt="(\w+)"#', $attribute, $t) ? $t[1] : 'n';
        if ($typ === 'inlineStr') {
            preg_match_all('#<t\b[^>]*(?<!/)>(.*?)</t>#s', $inneres, $m);
            return trim(self::xmlText(implode('', $m[1])));
        }
        if (!preg_match('#<v\b[^>]*>(.*?)</v>#s', $inneres, $v)) {
            return '';
        }
        $wert = self::xmlText($v[1]);
        if ($typ === 's') {
            return trim($texte[(int)$wert] ?? '');
        }
        if ($typ !== 'n' || !is_numeric($wert)) {
            return $typ === 'e' ? '' : trim($wert);
        }
        $format = $formate[preg_match('#\bs="(\d+)"#', $attribute, $s) ? (int)$s[1] : 0] ?? '';
        $zahl = (float)$wert;
        if ($format === 'datum' && $zahl >= 1 && $zahl < 100000) {
            return (new DateTimeImmutable($basis))->modify('+' . (int)floor($zahl) . ' days')->format('d.m.Y');
        }
        if (floor($zahl) === $zahl && abs($zahl) < 1e15) {
            $ganz = number_format($zahl, 0, '', '');
            return $format !== '' && $format !== 'datum' ? str_pad($ganz, strlen($format), '0', STR_PAD_LEFT) : $ganz;
        }
        // Komma als Dezimaltrennzeichen, ohne die Rundungsreste der Fließkommazahl
        return str_replace('.', ',', rtrim(rtrim(number_format($zahl, 6, '.', ''), '0'), '.'));
    }

    // ---------- Word ----------

    /** Tabellen und Text einer DOCX-Datei (auch von PersonalDateien genutzt). */
    public static function docx(string $inhalt): array
    {
        $xml = WissenText::zipLesen($inhalt, ['word/document.xml'])['word/document.xml'] ?? null;
        if ($xml === null) {
            throw new EingabeFehler('Die Word-Datei lässt sich nicht lesen. Sie ist beschädigt, mit einem Kennwort geschützt, zu groß oder keine DOCX-Datei.');
        }
        $xml = (string)preg_replace('#<w:instrText[^>]*>.*?</w:instrText>#s', '', $xml);
        $absatzText = static function (string $absatz): string {
            preg_match_all('#<w:t\b[^>]*(?<!/)>(.*?)</w:t>|<w:(?:tab|br)\s*/>#s', $absatz, $m, PREG_SET_ORDER);
            return trim(implode('', array_map(fn($t) => isset($t[1]) ? self::xmlText($t[1]) : ' ', $m)));
        };
        $zellen = static function (string $reihe) use ($absatzText): array {
            preg_match_all('#<w:tc>(.*?)</w:tc>#s', $reihe, $m);
            $felder = [];
            foreach ($m[1] as $zelle) {
                $felder[] = implode(' ', array_filter(array_map($absatzText, explode('</w:p>', $zelle)), fn($a) => $a !== ''));
                // Verbundene Zellen belegen mehrere Spalten
                if (preg_match('#<w:gridSpan w:val="(\d+)"#', $zelle, $g)) {
                    array_push($felder, ...array_fill(0, max(0, min(50, (int)$g[1]) - 1), ''));
                }
            }
            return $felder;
        };
        $tabellen = [];
        preg_match_all('#<w:tbl>(.*?)</w:tbl>#s', $xml, $tbl);
        foreach ($tbl[1] as $i => $tabelle) {
            preg_match_all('#<w:tr\b[^>]*>(.*?)</w:tr>#s', $tabelle, $reihen);
            $zeilen = [];
            foreach ($reihen[1] as $nr => $reihe) {
                $felder = $zellen($reihe);
                if (implode('', $felder) !== '') {
                    $zeilen[$nr + 1] = $felder;
                }
            }
            $tabellen[] = ['name' => 'Tabelle ' . ($i + 1), 'zeilen' => $zeilen];
        }
        // Text für die KI: Tabellenzeilen bleiben Zeilen, Zellen durch Tabulator getrennt
        $flach = (string)preg_replace_callback('#<w:tr\b[^>]*>(.*?)</w:tr>#s',
            fn(array $r): string => '<w:p><w:t>' . htmlspecialchars(implode("\t", $zellen($r[1])), ENT_XML1) . '</w:t></w:p>', $xml);
        $text = implode("\n", array_filter(array_map($absatzText, explode('</w:p>', $flach)), fn($z) => $z !== ''));
        return ['tabellen' => $tabellen, 'text' => $text];
    }

    // ---------- Fotos ----------

    /** Prüft das Bild und verkleinert zu große Fotos (auch von PersonalDateien genutzt). @return array{0:string,1:string} Typ und Inhalt */
    public static function bild(string $inhalt): array
    {
        $info = @getimagesizefromstring($inhalt);
        $mime = (string)($info['mime'] ?? '');
        if (!in_array($mime, ['image/png', 'image/jpeg'], true)) {
            throw new EingabeFehler('Die Datei ist kein lesbares PNG- oder JPG-Bild.');
        }
        if (strlen($inhalt) <= self::MAX_BILD_BYTES && max($info[0], $info[1]) <= 8000) {
            return [$mime, $inhalt];
        }
        $zuGross = new EingabeFehler('Das Bild ist für die KI zu groß. Bitte auf höchstens 3 MB verkleinern.');
        // Sehr große Bildflächen würden beim Entpacken den Speicher sprengen
        if (!function_exists('imagecreatefromstring') || $info[0] * $info[1] > 30_000_000) {
            throw $zuGross;
        }
        $bild = @imagecreatefromstring($inhalt);
        if ($bild === false) {
            throw $zuGross;
        }
        // Hochkant-Fotos vom Handy stehen oft nur laut EXIF richtig herum
        $drehung = 0;
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($inhalt));
            $drehung = [3 => 180, 6 => -90, 8 => 90][(int)($exif['Orientation'] ?? 0)] ?? 0;
        }
        $faktor = min(1, self::BILD_KANTE / max($info[0], $info[1]));
        $klein = imagescale($bild, max(1, (int)round($info[0] * $faktor)), max(1, (int)round($info[1] * $faktor)));
        if ($klein !== false && $drehung !== 0) {
            $klein = imagerotate($klein, $drehung, 0);
        }
        ob_start();
        $ok = $klein !== false && imagejpeg($klein, null, 85);
        $daten = (string)ob_get_clean();
        if (!$ok || $daten === '' || strlen($daten) > self::MAX_BILD_BYTES) {
            throw $zuGross;
        }
        return ['image/jpeg', $daten];
    }
}
