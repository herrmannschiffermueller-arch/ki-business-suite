<?php
declare(strict_types=1);

/**
 * LinkedIn-Werkzeug des KI-Assistenten (Baustein „linkedin“) mit dem eigenen LinkedIn-Konto des Benutzers (Konnektor):
 * nur ein Beitrag im eigenen Profil (Text, optional ein Bild), erst nach Freigabe im Browser. Lesen erlaubt LinkedIn
 * ohne Partnerprogramm nicht.
 *
 * Das Bild stammt aus der Bildablage des KI-Assistenten (AgentMedien: hochgeladenes Startbild oder zuletzt erzeugtes
 * Bild, nur Organisation des Betreibers). Die Nummer steht in der Freigabe; gepostet wird genau dieses Bild.
 */
final class AgentLinkedIn
{
    public const NAMEN = ['linkedin_posten' => 'LinkedIn-Beitrag'];
    private const API = 'https://api.linkedin.com/rest/';
    /** Monatsversion der LinkedIn-API (JJJJMM); LinkedIn unterstützt jede etwa ein Jahr lang. */
    public const VERSION = '202611';
    /** Upload-Adressen für Bilder liegen auf linkedin.com. */
    private const UPLOAD_HOSTS = ['www.linkedin.com', 'api.linkedin.com', '.linkedin.com'];
    private const MAX_TEXT = 3000;
    private const BILDTYPEN = ['image/png', 'image/jpeg'];

    private function __construct(private PDO $pdo, private array $org, private int $benutzerId)
    {
    }

    /** null, wenn dieser Benutzer LinkedIn gerade nicht nutzen darf oder nicht verbunden ist. */
    public static function fuer(array $org, int $benutzerId, PDO $pdo): ?self
    {
        return Agent::lokal($org) || !Konnektor::darf($org, $benutzerId, 'linkedin', $pdo) ? null : new self($pdo, $org, $benutzerId);
    }

    /** Bildablage des Benutzers (nur wo Bild und Video verfügbar sind), sonst null. */
    private function medien(): ?AgentMedien
    {
        return isset(KiModelle::zugaenge((int)$this->org['id'], $this->pdo)['venice']) ? new AgentMedien($this->pdo, $this->org, $this->benutzerId, new VeniceMedien('')) : null;
    }

    public function definitionen(): array
    {
        $bild = $this->medien()?->startbild();
        $hinweis = $bild !== null
            ? " Ein Bild hängst du mit bild_nr an; aktuell verfügbar ist Nr. {$bild['id']} ({$bild['name']}). Nur PNG oder JPEG."
            : ' Ein Bild ist gerade nicht verfügbar – poste nur Text.';
        return [
            ['name' => 'linkedin_posten', 'description' => 'Veröffentlicht einen Beitrag im eigenen LinkedIn-Profil des Benutzers (sichtbar für alle). '
                . 'Läuft erst nach Freigabe im Browser, wo der Benutzer Text und Bild sieht. Kein Posten auf Unternehmensseiten, kein Lesen von Beiträgen.' . $hinweis,
                'input_schema' => ['type' => 'object', 'properties' => (object)[
                    'text' => ['type' => 'string', 'description' => 'Text des Beitrags (höchstens ' . self::MAX_TEXT . ' Zeichen).'],
                    'bild_nr' => ['type' => 'integer', 'description' => 'Nummer des Bildes aus der Bildablage (optional).'],
                ], 'required' => ['text'], 'additionalProperties' => false]],
        ];
    }

    /** @return array{text:string, bild:?array{id:int, inhalt:string, typ:string, name:string}} */
    private function beitrag(array $e): array
    {
        $text = is_string($e['text'] ?? null) ? trim($e['text']) : '';
        if ($text === '' || mb_strlen($text) > self::MAX_TEXT) {
            throw new EingabeFehler('Der Text fehlt oder ist länger als ' . self::MAX_TEXT . ' Zeichen.');
        }
        $bild = null;
        if (isset($e['bild_nr']) && $e['bild_nr'] !== '' && $e['bild_nr'] !== null) {
            $nr = filter_var($e['bild_nr'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $medien = $this->medien();
            $info = $nr !== false && $medien !== null ? $medien->info($nr) : null;
            if ($info === null || !in_array($info['art'], ['bild', 'startbild'], true) || $info['status'] !== 'fertig') {
                throw new EingabeFehler('Dieses Bild gibt es nicht (mehr). Bitte ohne Bild posten oder ein neues Bild hochladen.');
            }
            $datei = $medien->datei($nr);
            if (!in_array($datei['typ'], self::BILDTYPEN, true)) {
                throw new EingabeFehler('LinkedIn nimmt hier nur PNG- oder JPEG-Bilder.');
            }
            $bild = ['id' => $nr] + $datei;
        }
        return ['text' => $text, 'bild' => $bild];
    }

    /** Vollständige Beschreibung für die Freigabe. */
    public function beschreibung(string $name, array $e): string
    {
        $b = $this->beitrag($e);
        return "Beitrag im eigenen LinkedIn-Profil (öffentlich)\n"
            . ($b['bild'] !== null ? "Bild: Nr. {$b['bild']['id']} ({$b['bild']['name']})\n" : '')
            . "\nText:\n{$b['text']}";
    }

    /** @return array{0:int, 1:array} */
    private function aufruf(string $methode, string $url, ?array $inhalt, string $zugriff): array
    {
        $kopf = ['authorization: Bearer ' . $zugriff, 'accept: application/json', 'linkedin-version: ' . self::VERSION, 'x-restli-protocol-version: 2.0.0'];
        try {
            [$status, , $body] = Konnektor::senden($methode, $url, $inhalt !== null ? [...$kopf, 'content-type: application/json'] : $kopf,
                $inhalt !== null ? json_encode($inhalt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null);
        } catch (RuntimeException $ex) {
            throw new EingabeFehler('LinkedIn: ' . $ex->getMessage());
        }
        $j = json_decode($body, true);
        $j = is_array($j) ? $j : [];
        if ($status === 401) {
            throw new EingabeFehler(Konnektor::erneuernHinweis('linkedin'));
        }
        if ($status === 429) {
            throw new EingabeFehler('LinkedIn bremst gerade (zu viele Abrufe). Bitte später noch einmal.');
        }
        if ($status >= 400) {
            $meldung = mb_substr((string)($j['message'] ?? $status), 0, 200);
            throw new EingabeFehler('LinkedIn meldet: ' . $meldung . ($status === 403 ? ' (der App fehlt das Produkt „Share on LinkedIn“ oder das Recht w_member_social)' : '')
                . (($j['code'] ?? '') === 'NONEXISTENT_VERSION' || str_contains($meldung, 'version') ? ' – die API-Version ' . self::VERSION . ' ist veraltet, bitte AgentLinkedIn::VERSION anheben.' : ''));
        }
        return [$status, $j];
    }

    public function ausfuehren(string $name, array $e): string
    {
        if ($name !== 'linkedin_posten') {
            throw new EingabeFehler("Unbekanntes Werkzeug „{$name}“.");
        }
        $b = $this->beitrag($e);
        $zugriff = Konnektor::zugriffstoken($this->pdo, (int)$this->org['id'], $this->benutzerId, 'linkedin');
        [, $ich] = $this->aufruf('GET', 'https://api.linkedin.com/v2/userinfo', null, $zugriff);
        $sub = (string)($ich['sub'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $sub)) {
            throw new EingabeFehler('LinkedIn hat das eigene Profil nicht genannt. Bitte unter Kommunikation → Konnektoren neu verbinden.');
        }
        $autor = 'urn:li:person:' . $sub;
        $beitrag = [
            'author' => $autor,
            'commentary' => self::geschuetzt($b['text']),
            'visibility' => 'PUBLIC',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
        ];
        if ($b['bild'] !== null) {
            [, $start] = $this->aufruf('POST', self::API . 'images?action=initializeUpload', ['initializeUploadRequest' => ['owner' => $autor]], $zugriff);
            $ziel = (string)($start['value']['uploadUrl'] ?? '');
            $urn = (string)($start['value']['image'] ?? '');
            if ($ziel === '' || !str_starts_with($urn, 'urn:li:image:')) {
                throw new EingabeFehler('LinkedIn hat keinen Platz für das Bild bereitgestellt.');
            }
            Konnektor::pruefeUrl($ziel, self::UPLOAD_HOSTS);
            try {
                [$status] = Konnektor::senden('PUT', $ziel, ['authorization: Bearer ' . $zugriff, 'content-type: application/octet-stream'], $b['bild']['inhalt']);
            } catch (RuntimeException $ex) {
                throw new EingabeFehler('LinkedIn: ' . $ex->getMessage());
            }
            if ($status >= 400) {
                throw new EingabeFehler("LinkedIn hat das Bild nicht angenommen (Status {$status}).");
            }
            $beitrag['content'] = ['media' => ['id' => $urn]];
        }
        $this->aufruf('POST', self::API . 'posts', $beitrag, $zugriff);
        return 'Auf LinkedIn veröffentlicht (eigenes Profil' . ($b['bild'] !== null ? ', mit Bild' : '') . ').';
    }

    /**
     * Der Beitragstext ist bei LinkedIn „little text“: Klammern und einige Zeichen haben eine Bedeutung und werden sonst
     * verschluckt. Sie werden deshalb mit Backslash geschützt.
     */
    public static function geschuetzt(string $text): string
    {
        return (string)preg_replace('/([\\\\|{}@\[\]()<>#*_~])/u', '\\\\$1', $text);
    }
}
