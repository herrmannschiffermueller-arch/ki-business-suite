<?php
declare(strict_types=1);

/**
 * Prüft, ob die hinterlegten API-Schlüssel noch gelten. Abgelehnte Zugänge (HTTP 401/403) stehen nicht zur Auswahl.
 * Die Abfragen kosten nichts: die Modellliste des Anbieters bzw. – wo diese öffentlich ist oder fehlt – eine leere
 * Anfrage, die der Anbieter nach der Anmeldung als unvollständig zurückweist. Netz- und Serverfehler ändern nichts.
 * Das Ergebnis gilt 12 Stunden, ein abgelehnter oder unklarer Stand wird nach 5 Minuten erneut geprüft.
 */
final class KiPruefung
{
    private const GUELTIG = 12 * 3600;
    private const WIEDERHOLEN = 300;

    /**
     * Prüft alle fälligen Zugänge der Organisation.
     * @param (callable(string $methode, string $url, string[] $kopf, ?string $koerper, ?string $ip): int)|null $transport liefert den HTTP-Status (0 = nicht erreichbar)
     * @param ?string $nur diesen Anbieter sofort prüfen, auch wenn er noch nicht fällig ist
     */
    public static function pruefen(PDO $pdo, int $orgId, ?callable $transport = null, ?string $nur = null, ?int $jetzt = null): void
    {
        $transport ??= [self::class, 'senden'];
        $jetzt ??= time();
        $zugaenge = KiModelle::zugaenge($orgId, $pdo);
        $stmt = $pdo->prepare('SELECT anbieter, schluessel, pruefen_ab FROM kbs_agent_zugaenge WHERE org_id = ?');
        $stmt->execute([$orgId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $zeile) {
            $anbieter = (string)$zeile['anbieter'];
            $z = $zugaenge[$anbieter] ?? null;
            if ($z === null || $z['schluessel'] === null || ($nur !== null ? $anbieter !== $nur : strtotime((string)$zeile['pruefen_ab']) > $jetzt)) {
                continue;
            }
            $status = self::status($anbieter, (string)$z['url'], $z['schluessel'], $transport);
            $abgelehnt = in_array($status, [401, 403], true) ? 1 : null;
            // Angenommen: Modellliste (200) oder leere Anfrage, die erst an ihrem Inhalt scheitert (400, 422)
            if ($status === 200 || (in_array($anbieter, ['bedrock'], true) && in_array($status, [400, 422], true))) {
                $abgelehnt = 0;
            }
            $naechste = date('Y-m-d H:i:s', $jetzt + ($abgelehnt === 0 ? self::GUELTIG : self::WIEDERHOLEN));
            // Nur für denselben Schlüssel: Wurde er inzwischen ersetzt, zählt dieses Ergebnis nicht
            $pdo->prepare('UPDATE kbs_agent_zugaenge SET abgelehnt = COALESCE(?, abgelehnt), pruefen_ab = ?, geaendert_am = geaendert_am WHERE org_id = ? AND anbieter = ? AND schluessel = ?')
                ->execute([$abgelehnt, $naechste, $orgId, $anbieter, $zeile['schluessel']]);
        }
    }

    private static function status(string $anbieter, string $url, string $schluessel, callable $transport): int
    {
        $bearer = ['authorization: Bearer ' . $schluessel];
        $leer = [...$bearer, 'content-type: application/json'];
        $ip = null;
        try {
            return match ($anbieter) {
                'anthropic' => $transport('GET', 'https://api.anthropic.com/v1/models', ['x-api-key: ' . $schluessel, 'anthropic-version: 2023-06-01'], null, null),
                // Der Bearer-Schlüssel gilt für bedrock-mantle (offene Modelle); bedrock-runtime kann die Organisation per Richtlinie sperren
                'bedrock' => $transport('POST', KiAnbieter::bedrockOffenUrl($url) . '/chat/completions', $leer, '{}', null),
                'openrouter' => $transport('GET', KiAnbieter::url('openrouter') . '/key', $bearer, null, null),
                'eigen' => (static function () use ($url, $bearer, $transport): int {
                    $p = KiAnbieter::eigeneUrlPruefen($url);
                    return $transport('GET', $p['url'] . '/models', $bearer, null, $p['ip']);
                })(),
                default => $transport('GET', KiAnbieter::url($anbieter) . '/models', $bearer, null, $ip),
            };
        } catch (EingabeFehler) {
            return 0; // z. B. der eigene Server lässt sich gerade nicht auflösen
        }
    }

    /** Echter HTTP-Aufruf (nur https, ohne Weiterleitungen, kurze Fristen: die Seite wartet darauf). */
    private static function senden(string $methode, string $url, array $kopf, ?string $koerper, ?string $ip): int
    {
        $ch = curl_init($url);
        $optionen = [
            CURLOPT_CUSTOMREQUEST => $methode,
            CURLOPT_HTTPHEADER => $kopf,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 6,
        ];
        if ($koerper !== null) {
            $optionen[CURLOPT_POSTFIELDS] = $koerper;
        }
        if ($ip !== null) {
            $optionen[CURLOPT_RESOLVE] = [parse_url($url, PHP_URL_HOST) . ':443:' . $ip];
        }
        curl_setopt_array($ch, $optionen);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $ok === false ? 0 : $status;
    }
}
