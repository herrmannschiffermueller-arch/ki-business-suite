<?php
declare(strict_types=1);

/**
 * Schreibt ZIP-Dateien ohne die Erweiterung zip (ZipArchive fehlt auf manchen Webspaces), nur mit zlib.
 * Einträge werden mit Deflate gepackt (sonst ungepackt gespeichert), Dateinamen in UTF-8 (Bit 11).
 * Ohne ZIP64: Höchstens 65.534 Einträge und 4 GiB. Wer darüber hinausgeht, bekommt eine RuntimeException –
 * sonst entstünde unbemerkt ein kaputtes ZIP.
 */
final class ZipSchreiber
{
    /** 0xFFFF und alles über 0xFFFFFFFF passt nicht in die Felder des Formats (0xFFFF hieße „ZIP64“). */
    private const MAX_EINTRAEGE = 0xFFFE;
    private const MAX_BYTES = 0xFFFFFFFF;

    /** @var resource */
    private $datei;
    private array $verzeichnis = [];
    private int $position = 0;
    private bool $geschlossen = false;

    public function __construct(private string $pfad)
    {
        $f = fopen($pfad, 'wb');
        if ($f === false) {
            throw new RuntimeException('ZIP-Datei lässt sich nicht anlegen: ' . $pfad);
        }
        $this->datei = $f;
    }

    public function hinzufuegen(string $name, string $inhalt, ?int $zeit = null): void
    {
        $name = ltrim(str_replace('\\', '/', $name), '/');
        if ($name === '' || str_contains($name, '..')) {
            throw new InvalidArgumentException('Ungültiger Name im ZIP: ' . $name);
        }
        if (count($this->verzeichnis) >= self::MAX_EINTRAEGE) {
            throw new RuntimeException('Das ZIP würde zu viele Einträge bekommen (höchstens 65.534).');
        }
        [$dosZeit, $dosDatum] = self::dosZeit($zeit ?? time());
        $crc = crc32($inhalt);
        $gepackt = function_exists('gzdeflate') ? gzdeflate($inhalt, 6) : false;
        $methode = 8;
        if ($gepackt === false || strlen($gepackt) >= strlen($inhalt)) {
            $gepackt = $inhalt;
            $methode = 0;
        }
        self::groessePruefen($name, strlen($inhalt), strlen($gepackt));
        $flags = 0x0800; // Dateiname in UTF-8
        $kopf = pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, $methode, $dosZeit, $dosDatum, $crc, strlen($gepackt), strlen($inhalt), strlen($name), 0);
        $this->platzPruefen(strlen($kopf . $name) + strlen($gepackt)); // vorab, damit kein halber Eintrag entsteht
        $this->schreiben($kopf . $name);
        $this->schreiben($gepackt);
        $this->verzeichnis[] = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 0x031E, 20, $flags, $methode, $dosZeit, $dosDatum, $crc,
            strlen($gepackt), strlen($inhalt), strlen($name), 0, 0, 0, 0, 0100644 << 16, $this->position - strlen($kopf . $name) - strlen($gepackt)) . $name;
    }

    public function schliessen(): void
    {
        if ($this->geschlossen) {
            return;
        }
        $this->geschlossen = true;
        try {
            $start = $this->position;
            $zentral = implode('', $this->verzeichnis);
            $this->schreiben($zentral);
            $n = count($this->verzeichnis);
            $this->schreiben(pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($zentral), $start, 0));
        } finally {
            fclose($this->datei); // auch nach einem Fehler, damit sich die Datei löschen lässt
        }
    }

    /**
     * Liest ein ZIP dieses Formats vollständig und prüft es: Endsatz und Inhaltsverzeichnis lesbar, je Eintrag lokaler
     * Kopf passend zum Verzeichnis, Inhalt entpackbar, Prüfsumme (CRC-32) und Größe stimmen, keine doppelten Namen.
     * Liest blockweise, der Speicherbedarf hängt nicht von der Größe der Einträge ab. Gibt die Namen in der Reihenfolge
     * des Verzeichnisses zurück. @throws RuntimeException wenn die Datei fehlt, beschädigt oder ungewohnt aufgebaut ist
     */
    public static function eintraege(string $pfad): array
    {
        $f = @fopen($pfad, 'rb');
        if ($f === false) {
            throw new RuntimeException('ZIP-Datei lässt sich nicht lesen.');
        }
        try {
            $kaputt = static fn(string $was): RuntimeException => new RuntimeException('ZIP-Datei beschädigt: ' . $was . '.');
            $groesse = (int)fstat($f)['size'];
            // Endsatz (22 Bytes, Kommentar ist hier immer leer) am Dateiende
            if ($groesse < 22 || fseek($f, $groesse - 22) !== 0) {
                throw $kaputt('zu kurz');
            }
            $ende = unpack('Vsig/vdisk/vdiskvz/vanzahlhier/vanzahl/Vvzgroesse/Vvzstart/vkommentar', self::genau($f, 22));
            if ($ende['sig'] !== 0x06054b50 || $ende['disk'] !== 0 || $ende['diskvz'] !== 0 || $ende['anzahlhier'] !== $ende['anzahl']
                || $ende['kommentar'] !== 0 || $ende['vzstart'] + $ende['vzgroesse'] !== $groesse - 22) {
                throw $kaputt('Endsatz');
            }
            fseek($f, $ende['vzstart']);
            $vz = self::genau($f, $ende['vzgroesse']);
            $namen = [];
            $pos = 0;
            $datenEnde = 0;
            for ($i = 0; $i < $ende['anzahl']; $i++) {
                if ($pos + 46 > strlen($vz)) {
                    throw $kaputt('Inhaltsverzeichnis');
                }
                $e = unpack('Vsig/vvon/vbraucht/vflags/vmethode/vzeit/vdatum/Vcrc/Vgepackt/Vroh/vnamelen/vextralen/vkommentarlen/vdisk/vintern/Vextern/Vstart', $vz, $pos);
                $name = substr($vz, $pos + 46, $e['namelen']);
                $pos += 46 + $e['namelen'] + $e['extralen'] + $e['kommentarlen'];
                if ($e['sig'] !== 0x02014b50 || strlen($name) !== $e['namelen'] || $pos > strlen($vz) || ($e['flags'] & 0x0009) !== 0
                    || !in_array($e['methode'], [0, 8], true) || $e['start'] !== $datenEnde) {
                    throw $kaputt('Eintrag ' . ($i + 1) . ' im Inhaltsverzeichnis');
                }
                if ($name === '' || isset($namen[$name])) {
                    throw $kaputt('leerer oder doppelter Name');
                }
                $namen[$name] = true;
                // Lokaler Kopf muss dem Verzeichnis entsprechen
                fseek($f, $e['start']);
                $l = unpack('Vsig/vbraucht/vflags/vmethode/vzeit/vdatum/Vcrc/Vgepackt/Vroh/vnamelen/vextralen', self::genau($f, 30));
                $lName = self::genau($f, $l['namelen']);
                self::genau($f, $l['extralen']);
                if ($l['sig'] !== 0x04034b50 || $lName !== $name || $l['flags'] !== $e['flags'] || $l['methode'] !== $e['methode']
                    || $l['crc'] !== $e['crc'] || $l['gepackt'] !== $e['gepackt'] || $l['roh'] !== $e['roh']) {
                    throw $kaputt('lokaler Kopf von „' . $name . '“');
                }
                $datenEnde = $e['start'] + 30 + $l['namelen'] + $l['extralen'] + $e['gepackt'];
                if ($datenEnde > $ende['vzstart']) {
                    throw $kaputt('Inhalt von „' . $name . '“');
                }
                self::inhaltPruefen($f, $e['methode'], $e['gepackt'], $e['roh'], $e['crc'], $name);
            }
            if ($pos !== strlen($vz) || $datenEnde !== $ende['vzstart']) {
                throw $kaputt('Inhaltsverzeichnis');
            }
            return array_keys($namen);
        } finally {
            fclose($f);
        }
    }

    /** Entpackt einen Eintrag ab der aktuellen Position blockweise und vergleicht Prüfsumme und Größe. */
    private static function inhaltPruefen($f, int $methode, int $gepackt, int $roh, int $crc, string $name): void
    {
        $fehler = new RuntimeException('ZIP-Datei beschädigt: Inhalt von „' . $name . '“.');
        $summe = hash_init('crc32b');
        $laenge = 0;
        $inflate = $methode === 8 ? inflate_init(ZLIB_ENCODING_RAW) : null;
        $rest = $gepackt;
        while ($rest > 0) {
            $stueck = self::genau($f, min($rest, 65536));
            $rest -= strlen($stueck);
            if ($inflate !== null) {
                $stueck = @inflate_add($inflate, $stueck, $rest === 0 ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
                if ($stueck === false) {
                    throw $fehler;
                }
            }
            hash_update($summe, $stueck);
            $laenge += strlen($stueck);
            if ($laenge > $roh) {
                throw $fehler;
            }
        }
        if ($inflate !== null && ($gepackt === 0 || inflate_get_status($inflate) !== ZLIB_STREAM_END)) {
            throw $fehler;
        }
        if ($laenge !== $roh || hash_final($summe) !== sprintf('%08x', $crc)) {
            throw $fehler;
        }
    }

    /** Liest genau $n Bytes oder wirft. */
    private static function genau($f, int $n): string
    {
        if ($n === 0) {
            return '';
        }
        $daten = '';
        while (strlen($daten) < $n && !feof($f)) {
            $teil = fread($f, $n - strlen($daten));
            if ($teil === false || $teil === '') {
                break;
            }
            $daten .= $teil;
        }
        if (strlen($daten) !== $n) {
            throw new RuntimeException('ZIP-Datei beschädigt: unerwartetes Dateiende.');
        }
        return $daten;
    }

    private static function groessePruefen(string $name, int $roh, int $gepackt): void
    {
        if ($roh > self::MAX_BYTES || $gepackt > self::MAX_BYTES) {
            throw new RuntimeException('Der Eintrag „' . $name . '“ ist für das ZIP zu groß (höchstens 4 GiB).');
        }
    }

    private function platzPruefen(int $bytes): void
    {
        if ($this->position + $bytes > self::MAX_BYTES) {
            throw new RuntimeException('Das ZIP würde zu groß (höchstens 4 GiB).');
        }
    }

    private function schreiben(string $daten): void
    {
        $this->platzPruefen(strlen($daten));
        if (fwrite($this->datei, $daten) !== strlen($daten)) {
            throw new RuntimeException('ZIP-Datei lässt sich nicht schreiben.');
        }
        $this->position += strlen($daten);
    }

    /** @return array{0:int,1:int} Uhrzeit und Datum im DOS-Format (lokale Zeit). */
    private static function dosZeit(int $t): array
    {
        $d = getdate($t);
        $jahr = max(1980, $d['year']);
        return [($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2), (($jahr - 1980) << 9) | ($d['mon'] << 5) | $d['mday']];
    }
}
