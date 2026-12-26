<?php
declare(strict_types=1);

/**
 * Pingen API v2 (https://api.pingen.com/documentation). OAuth2 Client Credentials; im Testmodus die Staging-Umgebung
 * mit eigenem Konto, dort wird nichts gedruckt. Kostenpflichtige Aufrufe tragen einen Idempotency-Key.
 */
final class Pingen implements Briefdienst
{
    private ?string $token = null;
    private int $sekunden = 0;

    public function __construct(private string $clientId, private string $clientSchluessel, private bool $test, private string $organisation = '')
    {
    }

    public function zeitlimit(int $sekunden): void
    {
        $this->sekunden = $sekunden;
    }

    public function name(): string
    {
        return 'Pingen';
    }

    public function versandarten(): array
    {
        return ['cheap' => 'Economy (2–3 Werktage)', 'fast' => 'Standardbrief (nächster Werktag)', 'registered' => 'Einschreiben Einwurf'];
    }

    public function pruefen(): string
    {
        $o = $this->lesen('/organisations/' . $this->organisationId())['attributes'] ?? [];
        $guthaben = isset($o['billing_balance']) ? ', Guthaben ' . number_format((float)$o['billing_balance'], 2, ',', '.') . ' ' . (string)($o['billing_currency'] ?? '') : '';
        return 'Verbunden mit „' . (string)($o['name'] ?? 'Pingen') . '“' . $guthaben . ($this->test ? ' (Testumgebung)' : '') . '.';
    }

    public function preis(int $seiten, array $optionen): ?array
    {
        // Eine Papierart je Seite (lieber zu hoch als zu niedrig); der Preis gilt für das Inland
        [$code, $antwort] = $this->aufruf('POST', '/organisations/' . $this->organisationId() . '/deliveries/letters/price-calculator',
            ['data' => ['type' => 'letter_price_calculator', 'attributes' => ['country' => 'DE', 'paper_types' => array_fill(0, max(1, $seiten), 'normal')]
                + self::druck($optionen)]]);
        if ($code === 202) {
            return null;
        }
        if ($code !== 200) {
            throw new EingabeFehler('Pingen: ' . self::meldung($code, $antwort));
        }
        $a = $antwort['data']['attributes'] ?? [];
        return isset($a['price']) && is_numeric($a['price']) ? ['betrag' => (float)$a['price'], 'waehrung' => (string)($a['currency'] ?? 'EUR')] : null;
    }

    public function uebergeben(string $pdf, string $dateiname, array $optionen, string $schluessel): array
    {
        // Bis zum Anlegen des Briefs ist nichts beauftragt
        $org = $this->organisationId();
        $ziel = $this->lesen('/file-upload')['attributes'] ?? [];
        $url = (string)($ziel['url'] ?? '');
        if (!str_starts_with($url, 'https://') || empty($ziel['url_signature'])) {
            throw new EingabeFehler('Pingen hat keine Adresse zum Hochladen genannt.');
        }
        try {
            // Ohne Authorization-Header: die Adresse ist schon signiert und gehört zum Speicherdienst
            [$code] = Konnektor::senden('PUT', $url, ['Content-Type: application/pdf'], $pdf);
        } catch (RuntimeException $ex) {
            throw new EingabeFehler('Pingen: Hochladen fehlgeschlagen. ' . $ex->getMessage());
        }
        if ($code < 200 || $code > 299) {
            throw new EingabeFehler('Pingen: Hochladen fehlgeschlagen (' . $code . ').');
        }
        $daten = ['data' => ['type' => 'letters', 'attributes' => ['file_original_name' => $dateiname, 'file_url' => $url,
            'file_url_signature' => (string)$ziel['url_signature'], 'address_position' => 'left', 'auto_send' => true] + self::druck($optionen)]];
        try {
            [$code, $antwort] = $this->anfrage('POST', "/organisations/$org/deliveries/letters", $daten, $schluessel);
        } catch (EingabeFehler $ex) {
            throw $ex; // kein Token: nichts gesendet
        } catch (RuntimeException $ex) {
            throw new BriefdienstUnklar('Pingen: ' . $ex->getMessage());
        }
        if ($code >= 400 && $code < 500) {
            throw new EingabeFehler('Pingen hat den Brief abgelehnt: ' . self::meldung($code, $antwort));
        }
        $id = (string)($antwort['data']['id'] ?? '');
        if ($code < 200 || $code > 299 || !self::istUuid($id)) {
            throw new BriefdienstUnklar('Pingen hat unklar geantwortet (' . $code . ').');
        }
        return ['id' => $id, 'status' => (string)($antwort['data']['attributes']['status'] ?? '')];
    }

    public function status(string $id): array
    {
        $a = $this->lesen($this->briefPfad($id))['attributes'] ?? [];
        $status = (string)($a['status'] ?? '');
        // Die Dokumentation listet die Werte nicht auf: Unbekanntes bleibt „übergeben“ und wird unverändert gezeigt
        $k = strtolower($status);
        $stufe = match (true) {
            str_contains($k, 'cancel') && !str_contains($k, 'cancelling') => 'storniert',
            str_contains($k, 'unprintable'), str_contains($k, 'undeliverable'), str_contains($k, 'rejected'), str_contains($k, 'invalid') => 'fehler',
            $k === 'sent', str_contains($k, 'delivered') => 'versendet',
            default => 'uebergeben',
        };
        $text = match (true) {
            str_contains($k, 'action_required') => 'wartet auf eine Entscheidung im Pingen-Konto (action_required)',
            str_contains($k, 'awaiting_credits') => 'wartet auf Guthaben im Pingen-Konto (awaiting_credits)',
            default => $status,
        };
        return ['stufe' => $stufe, 'status' => $text, 'sendung' => (string)($a['tracking_number'] ?? '')];
    }

    public function stornieren(string $id): bool
    {
        [$code, $antwort] = $this->aufruf('PATCH', $this->briefPfad($id) . '/cancel');
        if ($code !== 202 && $code !== 200) {
            throw new EingabeFehler('Pingen konnte den Brief nicht stornieren (das geht nur bis zum Druckbeginn): ' . self::meldung($code, $antwort));
        }
        return false;
    }

    public function finden(string $schluessel): ?string
    {
        return null;
    }

    private static function druck(array $o): array
    {
        return ['delivery_product' => (string)$o['versand'], 'print_mode' => !empty($o['duplex']) ? 'duplex' : 'simplex',
            'print_spectrum' => !empty($o['farbe']) ? 'color' : 'grayscale'];
    }

    private static function istUuid(string $id): bool
    {
        return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $id);
    }

    private function briefPfad(string $id): string
    {
        if (!self::istUuid($id)) {
            throw new EingabeFehler('Unbekannte Briefnummer.');
        }
        return '/organisations/' . $this->organisationId() . '/deliveries/letters/' . $id;
    }

    /** Die eingetragene Organisations-ID, sonst die einzige des Zugangs. */
    private function organisationId(): string
    {
        if ($this->organisation === '') {
            $liste = $this->lesen('/organisations');
            if (count($liste) !== 1) {
                throw new EingabeFehler('Pingen: Bitte die Organisations-ID eintragen (der Zugang hat ' . count($liste) . ' Organisationen).');
            }
            $this->organisation = (string)($liste[0]['id'] ?? '');
        }
        return self::istUuid($this->organisation) ? $this->organisation : throw new EingabeFehler('Pingen: Die Organisations-ID ist ungültig.');
    }

    private function host(string $dienst): string
    {
        return 'https://' . $dienst . ($this->test ? '-staging' : '') . '.pingen.com';
    }

    private function token(): string
    {
        if ($this->token === null) {
            try {
                [$code, , $roh] = Konnektor::senden('POST', $this->host('identity') . '/auth/access-tokens', ['Content-Type: application/x-www-form-urlencoded'],
                    http_build_query(['grant_type' => 'client_credentials', 'client_id' => $this->clientId, 'client_secret' => $this->clientSchluessel,
                        'scope' => 'letter organisation_read'], '', '&'), 0, $this->sekunden);
            } catch (RuntimeException $ex) {
                throw new EingabeFehler('Pingen: ' . $ex->getMessage());
            }
            $token = json_decode((string)$roh, true)['access_token'] ?? '';
            if ($code !== 200 || !is_string($token) || $token === '') {
                throw new EingabeFehler('Pingen: Client-ID oder Clientschlüssel wurde abgelehnt (' . $code . ').');
            }
            $this->token = $token;
        }
        return $this->token;
    }

    /** @return array{0:int, 1:array} */
    private function anfrage(string $methode, string $pfad, ?array $daten = null, string $schluessel = ''): array
    {
        $kopf = ['Authorization: Bearer ' . $this->token(), 'Accept: application/vnd.api+json'];
        if ($daten !== null) {
            $kopf[] = 'Content-Type: application/vnd.api+json';
        }
        if ($schluessel !== '') {
            $kopf[] = 'Idempotency-Key: ' . $schluessel;
        }
        [$code, , $roh] = Konnektor::senden($methode, $this->host('api') . $pfad, $kopf,
            $daten === null ? null : json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 0, $this->sekunden);
        $antwort = json_decode((string)$roh, true);
        return [(int)$code, is_array($antwort) ? $antwort : []];
    }

    /** Aufruf ohne Kostenfolge: auch ein Netzfehler ist ein EingabeFehler. */
    private function aufruf(string $methode, string $pfad, ?array $daten = null): array
    {
        try {
            return $this->anfrage($methode, $pfad, $daten);
        } catch (EingabeFehler $ex) {
            throw $ex;
        } catch (RuntimeException $ex) {
            throw new EingabeFehler('Pingen: ' . $ex->getMessage());
        }
    }

    /** Lesender Aufruf: jeder Fehler ist ein EingabeFehler. */
    private function lesen(string $pfad): array
    {
        [$code, $antwort] = $this->aufruf('GET', $pfad);
        if ($code !== 200 || !is_array($antwort['data'] ?? null)) {
            throw new EingabeFehler('Pingen: ' . self::meldung($code, $antwort));
        }
        return $antwort['data'];
    }

    private static function meldung(int $code, array $antwort): string
    {
        $text = trim((string)($antwort['errors'][0]['title'] ?? $antwort['errors'][0]['detail'] ?? ''));
        return ($text !== '' ? mb_substr($text, 0, 200) : 'Fehler') . ' (' . $code . ')';
    }
}
