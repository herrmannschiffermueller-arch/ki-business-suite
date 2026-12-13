<?php
declare(strict_types=1);

/**
 * Benutzerliste bei der Anmeldung, nur auf bekannten Geräten: Nach einer erfolgreichen Anmeldung bekommt der Browser den signierten
 * Cookie „kbs_geraet“ mit Einträgen „Organisation.Benutzer.Ablauf.Signatur“, getrennt durch „~“. Die Organisations-ID allein verrät
 * keine Namen; wird der gemerkte Benutzer deaktiviert, sieht sein Gerät nichts mehr.
 */
final class BekannteGeraete
{
    public const COOKIE = 'kbs_geraet';
    public const TAGE = 180;
    public const MAX = 5;

    private static function signatur(string $daten): string
    {
        return Krypto::hmac('geraet|' . $daten);
    }

    /** @return array<int,array{benutzer:int,roh:string}> Gültige Einträge je Organisation in der Reihenfolge des Cookies. */
    private static function eintraege(string $cookie, int $jetzt): array
    {
        $aus = [];
        foreach (array_slice(explode('~', substr($cookie, 0, 2000)), 0, self::MAX) as $roh) {
            if (preg_match('/^(\d{1,10})\.(\d{1,10})\.(\d{1,12})\.([0-9a-f]{64})$/D', $roh, $m)
                && (int)$m[3] >= $jetzt && hash_equals(self::signatur($m[1] . '.' . $m[2] . '.' . $m[3]), $m[4])) {
                $aus[(int)$m[1]] ??= ['benutzer' => (int)$m[2], 'roh' => $roh];
            }
        }
        return $aus;
    }

    /** Neuer Cookie-Wert nach einer Anmeldung: diese Organisation vorn, dahinter bis zu MAX - 1 weitere gültige. */
    public static function merken(string $cookie, int $orgId, int $benutzerId, ?int $jetzt = null): string
    {
        $jetzt ??= time();
        $daten = $orgId . '.' . $benutzerId . '.' . ($jetzt + self::TAGE * 86400);
        $andere = self::eintraege($cookie, $jetzt);
        unset($andere[$orgId]);
        return implode('~', array_slice([$daten . '.' . self::signatur($daten), ...array_column($andere, 'roh')], 0, self::MAX));
    }

    /** Schreibt den Cookie im Browser (nur Organisationsbenutzer). */
    public static function setzen(int $orgId, int $benutzerId): void
    {
        setcookie(self::COOKIE, self::merken((string)($_COOKIE[self::COOKIE] ?? ''), $orgId, $benutzerId), [
            'expires' => time() + self::TAGE * 86400, 'path' => (basisUrl() === '' ? '/' : basisUrl() . '/'),
            'secure' => istHttps(), 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }

    /**
     * Aktive Benutzer der Organisation, wenn dieses Gerät sie kennt und die Organisation freigeschaltet ist; sonst leer – ohne zu
     * verraten, woran es liegt.
     * @return list<array{benutzername:string,name:string}>
     */
    public static function benutzerListe(PDO $pdo, string $kennung, string $cookie, ?int $jetzt = null): array
    {
        $kennung = Organisationen::kennungNormalisieren($kennung);
        $bekannt = self::eintraege($cookie, $jetzt ?? time());
        if ($kennung === '' || $bekannt === []) {
            return [];
        }
        $stmt = $pdo->prepare("SELECT id FROM kbs_organisationen WHERE kennung = ? AND freigabe_status = 'freigegeben'");
        $stmt->execute([$kennung]);
        $orgId = (int)$stmt->fetchColumn();
        if (!isset($bekannt[$orgId])) {
            return [];
        }
        $benutzer = new Benutzer($pdo, $orgId);
        if ((int)($benutzer->nachId($bekannt[$orgId]['benutzer'])['aktiv'] ?? 0) !== 1) {
            return [];
        }
        $liste = [];
        foreach ($benutzer->liste() as $b) {
            if ((int)$b['aktiv'] === 1) {
                $liste[] = ['benutzername' => (string)$b['benutzername'], 'name' => (string)$b['name']];
            }
        }
        return $liste;
    }
}
