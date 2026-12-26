<?php
declare(strict_types=1);

/**
 * Zugänge der Organisation zu den Briefdiensten (verschlüsselt in kbs_konnektor_apps). Bewusst nicht in
 * Konnektor::DIENSTE: keine Anmeldung je Benutzer und kein Werkzeug des KI-Assistenten.
 */
final class Briefdienste
{
    public const DIENSTE = ['letterxpress' => 'LetterXpress', 'pingen' => 'Pingen'];
    /** Felder je Dienst: Schlüssel => [Bezeichnung, geheim, Pflicht]. */
    public const FELDER = [
        'letterxpress' => ['benutzer' => ['Benutzername', false, true], 'schluessel' => ['API-Key', true, true]],
        'pingen' => ['client_id' => ['Client-ID', false, true], 'schluessel' => ['Clientschlüssel', true, true],
            'organisation' => ['Organisations-ID (nur bei mehreren Organisationen)', false, false]],
    ];

    public static function dienst(mixed $kennung): ?string
    {
        return is_string($kennung) && isset(self::DIENSTE[$kennung]) ? $kennung : null;
    }

    /** @return ?array<string, mixed> */
    public static function zugang(PDO $pdo, int $orgId, string $dienst): ?array
    {
        return Konnektor::app($pdo, $orgId, $dienst);
    }

    /** @return array<string, string> eingerichtete Dienste: Kennung => Name (mit „Test“) */
    public static function eingerichtet(PDO $pdo, int $orgId): array
    {
        $liste = [];
        foreach (self::DIENSTE as $kennung => $name) {
            $z = self::zugang($pdo, $orgId, $kennung);
            if ($z !== null) {
                $liste[$kennung] = $name . (!empty($z['test']) ? ' (Testmodus)' : '');
            }
        }
        return $liste;
    }

    /** Der Dienst mit dem Zugang der Organisation. $test überschreibt den Modus (für bestehende Aufträge). */
    public static function fuer(PDO $pdo, int $orgId, string $dienst, ?bool $test = null): Briefdienst
    {
        $dienst = self::dienst($dienst) ?? throw new EingabeFehler('Unbekannter Briefdienst.');
        $z = self::zugang($pdo, $orgId, $dienst) ?? throw new EingabeFehler(self::DIENSTE[$dienst] . ' ist nicht eingerichtet (Kommunikation → Konnektoren).');
        $test ??= !empty($z['test']);
        return $dienst === 'letterxpress'
            ? new LetterXpress((string)$z['benutzer'], (string)$z['schluessel'], $test)
            : new Pingen((string)$z['client_id'], (string)$z['schluessel'], $test, (string)($z['organisation'] ?? ''));
    }

    /** Speichert den Zugang (geheime Felder leer = behalten). Nur Administratoren. */
    public static function speichern(PDO $pdo, int $orgId, int $benutzerId, string $dienst, array $d): void
    {
        self::admin($pdo, $orgId, $benutzerId);
        $dienst = self::dienst($dienst) ?? throw new EingabeFehler('Unbekannter Briefdienst.');
        $alt = self::zugang($pdo, $orgId, $dienst) ?? [];
        $neu = ['test' => !empty($d['test'])];
        foreach (self::FELDER[$dienst] as $feld => [$titel, $geheim, $pflicht]) {
            $wert = trim((string)($d[$feld] ?? ''));
            if ($wert === '' && $geheim) {
                $wert = (string)($alt[$feld] ?? '');
            }
            if (($pflicht && $wert === '') || mb_strlen($wert) > 300 || preg_match('/[\x00-\x1f\x7f]/', $wert)) {
                throw new EingabeFehler('Bitte prüfen: ' . $titel . ' (' . self::DIENSTE[$dienst] . ').');
            }
            $neu[$feld] = $wert;
        }
        $pdo->prepare('INSERT INTO kbs_konnektor_apps (org_id, dienst, daten) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE daten = VALUES(daten)')
            ->execute([$orgId, $dienst, Krypto::verschluesseln(json_encode($neu, JSON_UNESCAPED_UNICODE))]);
    }

    public static function entfernen(PDO $pdo, int $orgId, int $benutzerId, string $dienst): void
    {
        self::admin($pdo, $orgId, $benutzerId);
        $pdo->prepare('DELETE FROM kbs_konnektor_apps WHERE org_id = ? AND dienst = ?')->execute([$orgId, self::dienst($dienst) ?? '']);
    }

    private static function admin(PDO $pdo, int $orgId, int $benutzerId): void
    {
        if (((new Benutzer($pdo, $orgId))->nachId($benutzerId)['rolle'] ?? '') !== 'admin') {
            throw new EingabeFehler('Nur ein Administrator der Organisation kann Briefdienste einrichten.');
        }
    }
}
