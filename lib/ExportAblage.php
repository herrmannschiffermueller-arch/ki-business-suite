<?php
declare(strict_types=1);

/**
 * Verschlüsselte Ablage der Exportdateien nach einer Kündigung (daten/kuendigungen/), bis die Organisation sie
 * heruntergeladen hat. Arbeitet blockweise, der Speicherverbrauch hängt nicht von der Dateigröße ab.
 *
 * Dateiformat:
 *   Kopf     „KBSX1\n“ (6 Bytes) + Salz (32 Bytes, je Datei neu)
 *   Blöcke   je Block Geheimtext (1 MiB, nur der letzte darf kürzer sein) + GCM-Prüfwert (16 Bytes);
 *            mindestens ein Block, auch bei leerer Datei
 *
 * AES-256-GCM, Schlüssel je Datei per HKDF-SHA256 aus APP_SCHLUESSEL und dem Salz. Die Nonce ist die Blocknummer
 * (unter jedem Schlüssel nur einmal). Zusatzdaten sind Kopf, Blocknummer und Endekennzeichen: Verändern, Vertauschen,
 * Abschneiden und Anhängen fallen auf.
 *
 * Alle Fehler sind RuntimeException.
 */
final class ExportAblage
{
    private const KENNUNG = "KBSX1\n";
    private const SALZ_BYTES = 32;
    private const KOPF_BYTES = 38;
    private const BLOCK_BYTES = 1048576;
    private const PRUEFWERT_BYTES = 16;

    private static ?string $basis = null;

    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    public static function basis(): string
    {
        return self::$basis ?? KBS_WURZEL . '/daten/kuendigungen';
    }

    /**
     * Der Ablageordner; legt ihn bei Bedarf an – immer hier, damit er gleich angelegt wird, ob der Webserver (Löschen,
     * Download) oder der Cron-Lauf zuerst kommt: Modus 0770 (Besitzer und Gruppe, nie alle), unabhängig von der umask.
     * Laufen Webserver und Cron unter verschiedenen Benutzern, müssen sie dieselbe Gruppe haben (siehe README).
     * @throws RuntimeException
     */
    public static function ordner(): string
    {
        $ordner = self::basis();
        if (!is_dir($ordner)) {
            if (!@mkdir($ordner, 0770, true) && !is_dir($ordner)) {
                throw new RuntimeException('Ablageordner für Exportdateien kann nicht angelegt werden.');
            }
            @chmod($ordner, 0770);
        }
        return $ordner;
    }

    /**
     * Legt eine verschlüsselte Kopie unter einem zufälligen Namen ab; die Quelldatei bleibt. Scheitert das, bleibt
     * keine (Teil-)Datei zurück.
     *
     * @return array{datei:string,sha256:string} Dateiname in der Ablage und SHA-256 des Klartexts
     */
    public static function ablegen(string $klarPfad): array
    {
        $quelle = @fopen($klarPfad, 'rb');
        if ($quelle === false) {
            throw new RuntimeException('Exportdatei kann nicht gelesen werden.');
        }
        $ziel = null;
        $teil = null;
        try {
            $ordner = self::ordner();
            $datei = bin2hex(random_bytes(16)) . '.bin';
            // Erst unter vorläufigem Namen schreiben: Ein gültiger Name bezeichnet immer eine vollständige Datei
            $teil = "$ordner/$datei.teil";
            $ziel = @fopen($teil, 'xb');
            if ($ziel === false) {
                throw new RuntimeException('Exportdatei kann nicht abgelegt werden.');
            }
            $salz = random_bytes(self::SALZ_BYTES);
            $kopf = self::KENNUNG . $salz;
            $schluessel = self::schluessel($salz);
            self::schreiben($ziel, $kopf);
            $summe = hash_init('sha256');
            $block = self::lesen($quelle, self::BLOCK_BYTES);
            for ($nr = 0; ; $nr++) {
                // Vorauslesen, damit der letzte Block als solcher gekennzeichnet wird
                $naechster = strlen($block) === self::BLOCK_BYTES ? self::lesen($quelle, self::BLOCK_BYTES) : '';
                $letzter = $naechster === '';
                hash_update($summe, $block);
                $pruefwert = '';
                $geheim = openssl_encrypt($block, 'aes-256-gcm', $schluessel, OPENSSL_RAW_DATA, self::nonce($nr), $pruefwert,
                    self::zusatz($kopf, $nr, $letzter), self::PRUEFWERT_BYTES);
                if ($geheim === false) {
                    throw new RuntimeException('Verschlüsselung der Exportdatei fehlgeschlagen.');
                }
                self::schreiben($ziel, $geheim);
                self::schreiben($ziel, $pruefwert);
                if ($letzter) {
                    break;
                }
                $block = $naechster;
            }
            $geschrieben = fflush($ziel);
            $geschrieben = fclose($ziel) && $geschrieben;
            $ziel = null;
            if (!$geschrieben || !@rename($teil, "$ordner/$datei")) {
                throw new RuntimeException('Exportdatei kann nicht abgelegt werden.');
            }
            return ['datei' => $datei, 'sha256' => hash_final($summe)];
        } catch (Throwable $e) {
            if (is_resource($ziel)) {
                fclose($ziel);
            }
            if ($teil !== null && is_file($teil)) {
                @unlink($teil);
            }
            throw $e;
        } finally {
            fclose($quelle);
        }
    }

    /**
     * Entschlüsselt eine abgelegte Datei und übergibt den Klartext in Stücken zu höchstens 1 MiB an $schreiben.
     * Jeder Block ist geprüft, bevor er übergeben wird. Eine abgeschnittene oder verlängerte Datei fällt vor dem
     * ersten Byte auf (der letzte Block wird zuerst geprüft). Eine Veränderung weiter vorn zeigt sich erst beim
     * betroffenen Block: Wirft die Methode, ist das bereits Ausgegebene unvollständig und zu verwerfen.
     *
     * @param callable(string):void $schreiben dessen Ausnahmen werden unverändert durchgereicht
     */
    public static function ausgeben(string $datei, callable $schreiben): void
    {
        $pfad = self::pfad($datei);
        $h = is_file($pfad) ? @fopen($pfad, 'rb') : false;
        if ($h === false) {
            throw new RuntimeException('Exportdatei nicht gefunden.');
        }
        try {
            $kopf = self::lesen($h, self::KOPF_BYTES);
            if (strlen($kopf) !== self::KOPF_BYTES || !str_starts_with($kopf, self::KENNUNG)) {
                throw self::beschaedigt();
            }
            $schluessel = self::schluessel(substr($kopf, strlen(self::KENNUNG)));
            $satz = self::BLOCK_BYTES + self::PRUEFWERT_BYTES;
            $rumpf = (int)(fstat($h)['size'] ?? 0) - self::KOPF_BYTES;
            $anzahl = intdiv($rumpf + $satz - 1, $satz);
            $rest = $rumpf - ($anzahl - 1) * $satz;
            if ($rumpf < self::PRUEFWERT_BYTES || $rest < self::PRUEFWERT_BYTES) {
                throw self::beschaedigt();
            }
            $block = static function (int $nr) use ($h, $kopf, $schluessel, $satz, $anzahl, $rest): string {
                $letzter = $nr === $anzahl - 1;
                $laenge = $letzter ? $rest : $satz;
                if (fseek($h, self::KOPF_BYTES + $nr * $satz) !== 0) {
                    throw self::beschaedigt();
                }
                $roh = self::lesen($h, $laenge);
                if (strlen($roh) !== $laenge) {
                    throw self::beschaedigt();
                }
                $klar = openssl_decrypt(substr($roh, 0, -self::PRUEFWERT_BYTES), 'aes-256-gcm', $schluessel, OPENSSL_RAW_DATA,
                    self::nonce($nr), substr($roh, -self::PRUEFWERT_BYTES), self::zusatz($kopf, $nr, $letzter));
                if ($klar === false) {
                    throw self::beschaedigt();
                }
                return $klar;
            };
            $block($anzahl - 1);
            for ($nr = 0; $nr < $anzahl; $nr++) {
                $klar = $block($nr);
                if ($klar !== '') {
                    $schreiben($klar);
                }
                unset($klar);
            }
        } finally {
            fclose($h);
        }
    }

    /** Ist die Datei vorhanden, unverändert und ihr Klartext der mit dieser SHA-256-Prüfsumme? */
    public static function pruefen(string $datei, string $sha256): bool
    {
        $summe = hash_init('sha256');
        try {
            self::ausgeben($datei, static function (string $block) use ($summe): void {
                hash_update($summe, $block);
            });
        } catch (RuntimeException) {
            return false;
        }
        return hash_equals($sha256, hash_final($summe));
    }

    /** Löscht eine abgelegte Datei; null und bereits fehlende Dateien sind kein Fehler. */
    public static function entfernen(?string $datei): void
    {
        if ($datei === null) {
            return;
        }
        $pfad = self::pfad($datei);
        if (is_file($pfad) && !@unlink($pfad) && is_file($pfad)) {
            throw new RuntimeException('Exportdatei kann nicht gelöscht werden.');
        }
    }

    /** Absoluter Pfad; nur Namen der Form „<32 hex>.bin“. */
    private static function pfad(string $datei): string
    {
        if (!preg_match('/^[a-f0-9]{32}\.bin$/D', $datei)) {
            throw new RuntimeException('Ungültiger Dateiname einer Exportdatei.');
        }
        return self::basis() . '/' . $datei;
    }

    private static function schluessel(string $salz): string
    {
        return hash_hkdf('sha256', APP_SCHLUESSEL, 32, 'kbs-export-ablage|v1', $salz);
    }

    private static function nonce(int $nr): string
    {
        return "\0\0\0\0" . pack('J', $nr);
    }

    private static function zusatz(string $kopf, int $nr, bool $letzter): string
    {
        return $kopf . pack('J', $nr) . ($letzter ? "\x01" : "\x00");
    }

    private static function beschaedigt(): RuntimeException
    {
        return new RuntimeException('Exportdatei ist beschädigt oder wurde verändert.');
    }

    /**
     * Liest $laenge Bytes, weniger nur am Dateiende.
     *
     * @param resource $h
     */
    private static function lesen($h, int $laenge): string
    {
        $daten = '';
        while (strlen($daten) < $laenge && !feof($h)) {
            $stueck = @fread($h, $laenge - strlen($daten));
            if ($stueck === false || ($stueck === '' && !feof($h))) {
                throw new RuntimeException('Lesefehler bei einer Exportdatei.');
            }
            $daten .= $stueck;
        }
        return $daten;
    }

    /** @param resource $h */
    private static function schreiben($h, string $daten): void
    {
        if (@fwrite($h, $daten) !== strlen($daten)) {
            throw new RuntimeException('Exportdatei kann nicht geschrieben werden (Speicherplatz?).');
        }
    }
}
