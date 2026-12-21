<?php
declare(strict_types=1);

/**
 * Anmeldung bei AWS mit Zugangskennung und Geheimschlüssel (Signature Version 4), ohne AWS-SDK.
 * Reine Funktion: Eingaben sind Anfrage, Zugang und Zeit, Ausgabe die Kopfzeilen für die Anfrage. Der Körper wird genau so
 * gehasht, wie er gesendet wird – deshalb muss der Aufrufer denselben String senden.
 */
final class AwsSigV4
{
    /**
     * @param array<string,string> $weitere zusätzliche Kopfzeilen, die mitsigniert werden (Name => Wert, Namen klein), z. B. content-type
     * @return string[] Kopfzeilen „name: wert“ (x-amz-date, ggf. x-amz-security-token, die weiteren und authorization); „host“ setzt curl selbst
     */
    public static function kopfzeilen(string $methode, string $url, string $koerper, string $region, string $dienst, string $kennung, string $geheim,
        ?int $zeit = null, array $weitere = [], ?string $sitzung = null): array
    {
        $teile = parse_url($url);
        $host = (string)($teile['host'] ?? '');
        $pfad = (string)($teile['path'] ?? '/');
        $datumZeit = gmdate('Ymd\THis\Z', $zeit ?? time());
        $datum = substr($datumZeit, 0, 8);

        $kopf = ['host' => $host, 'x-amz-date' => $datumZeit] + $weitere;
        if ($sitzung !== null && $sitzung !== '') {
            $kopf['x-amz-security-token'] = $sitzung;
        }
        ksort($kopf);
        $kanonKopf = '';
        foreach ($kopf as $name => $wert) {
            $kanonKopf .= $name . ':' . trim(preg_replace('/\s+/', ' ', (string)$wert)) . "\n";
        }
        $signiert = implode(';', array_keys($kopf));

        // Kanonischer Pfad: Außer bei S3 wird jedes Segment ein zweites Mal kodiert („:“ → %3A im Pfad → %253A hier)
        $segmente = array_map(fn($s) => rawurlencode($s), explode('/', $pfad === '' ? '/' : $pfad));
        $kanonPfad = implode('/', $segmente);

        $abfrage = [];
        foreach (array_filter(explode('&', (string)($teile['query'] ?? '')), fn($s) => $s !== '') as $paar) {
            [$n, $w] = array_pad(explode('=', $paar, 2), 2, '');
            $abfrage[] = [rawurlencode(rawurldecode($n)), rawurlencode(rawurldecode($w))];
        }
        sort($abfrage);
        $kanonAbfrage = implode('&', array_map(fn($p) => $p[0] . '=' . $p[1], $abfrage));

        $kanon = strtoupper($methode) . "\n" . $kanonPfad . "\n" . $kanonAbfrage . "\n" . $kanonKopf . "\n" . $signiert . "\n" . hash('sha256', $koerper);
        $bereich = $datum . '/' . $region . '/' . $dienst . '/aws4_request';
        $zuSignieren = "AWS4-HMAC-SHA256\n" . $datumZeit . "\n" . $bereich . "\n" . hash('sha256', $kanon);

        $schluessel = hash_hmac('sha256', 'aws4_request',
            hash_hmac('sha256', $dienst, hash_hmac('sha256', $region, hash_hmac('sha256', $datum, 'AWS4' . $geheim, true), true), true), true);
        $signatur = hash_hmac('sha256', $zuSignieren, $schluessel);

        $aus = [];
        foreach ($kopf as $name => $wert) {
            if ($name !== 'host') {
                $aus[] = $name . ': ' . $wert;
            }
        }
        $aus[] = 'authorization: AWS4-HMAC-SHA256 Credential=' . $kennung . '/' . $bereich . ', SignedHeaders=' . $signiert . ', Signature=' . $signatur;
        return $aus;
    }
}
