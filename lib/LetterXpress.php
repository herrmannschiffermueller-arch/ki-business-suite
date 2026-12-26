<?php
declare(strict_types=1);

/**
 * LetterXpress API v3 (https://www.letterxpress.de/storage/files/lxp-api_dokumentation.pdf, Stand Juli 2026).
 * Anmeldung mit Benutzername und API-Key im JSON-Body jeder Anfrage, auch bei GET. Im Testmodus landen Aufträge nur
 * in der Postbox.
 */
final class LetterXpress implements Briefdienst
{
    private const BASIS = 'https://api.letterxpress.de/v3';

    private int $sekunden = 0;

    public function __construct(private string $benutzer, private string $apiSchluessel, private bool $test)
    {
    }

    public function zeitlimit(int $sekunden): void
    {
        $this->sekunden = $sekunden;
    }

    public function name(): string
    {
        return 'LetterXpress';
    }

    public function versandarten(): array
    {
        return ['national' => 'Brief Inland', 'r1' => 'Einschreiben Einwurf (Inland)', 'r2' => 'Einschreiben (Inland)', 'international' => 'Brief ins Ausland'];
    }

    public function pruefen(): string
    {
        $d = $this->pflicht('GET', '/balance');
        return 'Verbunden. Guthaben: ' . number_format((float)($d['balance'] ?? 0), 2, ',', '.') . ' ' . (string)($d['currency'] ?? 'EUR')
            . ($this->test ? ' (Testmodus)' : '');
    }

    public function preis(int $seiten, array $optionen): ?array
    {
        $d = $this->pflicht('GET', '/price', $this->auftrag($optionen, ['pages' => $seiten]));
        return isset($d['price']) && is_numeric($d['price']) ? ['betrag' => (float)$d['price'], 'waehrung' => 'EUR'] : null;
    }

    public function uebergeben(string $pdf, string $dateiname, array $optionen, string $schluessel): array
    {
        $base64 = base64_encode($pdf);
        $auftrag = $this->auftrag($optionen);
        $auftrag['letter'] += ['base64_file' => $base64, 'base64_file_checksum' => md5($base64),
            'filename_original' => $dateiname, 'notice' => $schluessel];
        try {
            [$code, $antwort] = $this->anfrage('POST', '/printjobs', $auftrag);
        } catch (RuntimeException $ex) {
            throw new BriefdienstUnklar('LetterXpress: ' . $ex->getMessage());
        }
        if ($code >= 400 && $code < 500) {
            throw new EingabeFehler('LetterXpress hat den Auftrag abgelehnt: ' . self::meldung($code, $antwort));
        }
        $id = (string)($antwort['data']['id'] ?? '');
        if ($code < 200 || $code > 299 || !ctype_digit($id)) {
            throw new BriefdienstUnklar('LetterXpress hat unklar geantwortet (' . $code . ').');
        }
        return ['id' => $id, 'status' => self::statusText((string)($antwort['data']['status'] ?? 'queue'))];
    }

    public function status(string $id): array
    {
        $d = $this->pflicht('GET', '/printjobs/' . self::nummer($id));
        $status = (string)($d['status'] ?? '');
        return [
            'stufe' => match ($status) { 'done' => 'versendet', 'canceled' => 'storniert', default => 'uebergeben' },
            'status' => self::statusText($status),
            'sendung' => (string)($d['items'][0]['tracking_code'] ?? ''),
        ];
    }

    public function stornieren(string $id): bool
    {
        $nummer = self::nummer($id);
        try {
            [$code, $antwort] = $this->anfrage('DELETE', '/printjobs/' . $nummer);
        } catch (RuntimeException $ex) {
            throw new EingabeFehler('LetterXpress: ' . $ex->getMessage());
        }
        if ($code !== 200) {
            throw new EingabeFehler('LetterXpress konnte den Auftrag nicht löschen (das geht nur 15 Minuten lang): ' . self::meldung($code, $antwort));
        }
        return true;
    }

    public function finden(string $schluessel): ?string
    {
        $seite = 1;
        do {
            $d = $this->pflicht('GET', '/printjobs?page=' . $seite);
            foreach ($d['printjobs'] ?? [] as $auftrag) {
                if (($auftrag['notice'] ?? null) === $schluessel) {
                    return (string)$auftrag['id'];
                }
            }
        } while (++$seite <= min(20, (int)($d['pagination']['last_page'] ?? 1)));
        return null;
    }

    private static function statusText(string $status): string
    {
        return ['queue' => 'in der Warteschlange', 'hold' => 'angehalten', 'done' => 'verarbeitet', 'canceled' => 'storniert',
            'draft' => 'in der Postbox'][$status] ?? $status;
    }

    private function auftrag(array $o, array $zusatz = []): array
    {
        $einschreiben = in_array($o['versand'], ['r1', 'r2'], true);
        $letter = ['specification' => $zusatz + [
            'color' => !empty($o['farbe']) ? '4' : '1',
            'mode' => !empty($o['duplex']) ? 'duplex' : 'simplex',
            'shipping' => $o['versand'] === 'international' ? 'international' : 'national',
        ]];
        if ($einschreiben) {
            $letter['registered'] = $o['versand'];
        }
        return ['letter' => $letter];
    }

    private static function nummer(string $id): string
    {
        return ctype_digit($id) ? $id : throw new EingabeFehler('Unbekannte Auftragsnummer.');
    }

    /** @return array{0:int, 1:array} */
    private function anfrage(string $methode, string $pfad, array $daten = []): array
    {
        $body = json_encode(['auth' => ['username' => $this->benutzer, 'apikey' => $this->apiSchluessel, 'mode' => $this->test ? 'test' : 'live']] + $daten,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        [$code, , $roh] = Konnektor::senden($methode, self::BASIS . $pfad, ['Content-Type: application/json', 'Accept: application/json'], $body, 0, $this->sekunden);
        $antwort = json_decode((string)$roh, true);
        return [(int)$code, is_array($antwort) ? $antwort : []];
    }

    /** Lesender Aufruf: jeder Fehler ist ein EingabeFehler. */
    private function pflicht(string $methode, string $pfad, array $daten = []): array
    {
        try {
            [$code, $antwort] = $this->anfrage($methode, $pfad, $daten);
        } catch (RuntimeException $ex) {
            throw new EingabeFehler('LetterXpress: ' . $ex->getMessage());
        }
        if ($code !== 200 || !is_array($antwort['data'] ?? null)) {
            throw new EingabeFehler('LetterXpress: ' . self::meldung($code, $antwort));
        }
        return $antwort['data'];
    }

    private static function meldung(int $code, array $antwort): string
    {
        if ($code === 401 || $code === 403) {
            return 'Benutzername oder API-Key wurde abgelehnt.';
        }
        $text = trim((string)($antwort['message'] ?? ''));
        return ($text !== '' ? Konnektor::kuerze(mb_substr($text, 0, 200)) : 'Fehler') . ' (' . $code . ')';
    }
}
