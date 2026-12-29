<?php
declare(strict_types=1);
// Die Klasse der Bibliothek heißt QRCode, die Datei QrCode.php: Auf dem Server (Groß-/Kleinschreibung) findet der Autoloader sie nicht
require_once __DIR__ . '/QrCode.php';

/** GiroCode nach EPC069-12: der QR-Code, mit dem eine Banking-App eine SEPA-Überweisung vorausfüllt. */
final class GiroCode
{
    /** Vorgabe: höchstens QR-Version 13 mit Fehlerkorrektur M – das sind 331 Byte. */
    private const MAX_VERSION = 13;
    private const MAX_BYTE = 331;
    private const MAX_CENT = 99999999999;
    private const RAND = 4;

    public static function text(string $name, string $iban, int $betragCent, string $zweck): string
    {
        if ($betragCent < 1 || $betragCent > self::MAX_CENT) {
            throw new EingabeFehler('Ein GiroCode geht von 0,01 € bis höchstens 999.999.999,99 €.');
        }
        $zeile = static fn(string $s, int $zeichen): string => mb_substr(trim((string)preg_replace('/\p{Cc}+/u', ' ', $s)), 0, $zeichen);
        $name = $zeile($name, 70);
        $zweck = $zeile($zweck, 140);
        $betrag = 'EUR' . intdiv($betragCent, 100) . '.' . str_pad((string)($betragCent % 100), 2, '0', STR_PAD_LEFT);
        while (true) {
            $text = implode("\n", ['BCD', '002', '1', 'SCT', '', $name, $iban, $betrag, '', '', $zweck]);
            if (strlen($text) <= self::MAX_BYTE || $name . $zweck === '') {
                return $text;
            }
            // Zu lang: erst den Zweck kürzen, dann den Namen
            if ($zweck !== '') {
                $zweck = mb_substr($zweck, 0, -1);
            } else {
                $name = mb_substr($name, 0, -1);
            }
        }
    }

    /** Das QR-Bild als SVG (ohne GD). */
    public static function svg(string $text): string
    {
        $qr = new QRCode();
        $qr->setErrorCorrectLevel(QR_ERROR_CORRECT_LEVEL_M);
        $qr->addData($text, QR_MODE_8BIT_BYTE);
        $qr->setTypeNumber(self::version(strlen($text)));
        $qr->make();
        $n = $qr->getModuleCount();
        $pfad = '';
        for ($z = 0; $z < $n; $z++) {
            for ($s = 0; $s < $n; $s++) {
                if ($qr->isDark($z, $s)) {
                    $pfad .= 'M' . ($s + self::RAND) . ' ' . ($z + self::RAND) . 'h1v1h-1z';
                }
            }
        }
        $breite = $n + 2 * self::RAND;
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $breite . ' ' . $breite . '" shape-rendering="crispEdges" role="img" aria-label="GiroCode zum Scannen mit der Banking-App">'
            . '<rect width="' . $breite . '" height="' . $breite . '" fill="#fff"/><path fill="#000" d="' . $pfad . '"/></svg>';
    }

    /** Kleinste QR-Version, in die so viele Byte passen. Die Tabelle der Bibliothek endet bei Version 10, deshalb aus den Blöcken gerechnet. */
    private static function version(int $byte): int
    {
        for ($v = 1; $v <= self::MAX_VERSION; $v++) {
            $worte = array_sum(array_map(static fn($b) => $b->getDataCount(), QRRSBlock::getRSBlocks($v, QR_ERROR_CORRECT_LEVEL_M)));
            // 4 Bit Modus, 8 bzw. ab Version 10 16 Bit Längenangabe
            if (4 + ($v < 10 ? 8 : 16) + 8 * $byte <= 8 * $worte) {
                return $v;
            }
        }
        throw new EingabeFehler('Der Text ist für einen GiroCode zu lang.');
    }
}
