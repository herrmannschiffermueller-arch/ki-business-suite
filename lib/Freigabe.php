<?php
declare(strict_types=1);

/**
 * Freigabe neuer Registrierungen: Eine selbst registrierte Organisation wartet, bis der Betreiber sie über den
 * Link aus der Freigabe-Mail genehmigt. Bis dahin kann sich niemand aus ihr anmelden. Ablehnen löscht sie.
 * In der Datenbank steht nur der SHA-256-Hash des Freigabe-Schlüssels.
 */
final class Freigabe
{
    public const STANDARD_EMPFAENGER = 'kbs-admin@hsc-sa.de';

    public static function empfaenger(): string
    {
        return defined('FREIGABE_AN') && (string)FREIGABE_AN !== '' ? (string)FREIGABE_AN : self::STANDARD_EMPFAENGER;
    }

    /** Erzeugt den Freigabe-Schlüssel für eine wartende Organisation und gibt ihn (einmalig) zurück. */
    public static function schluesselErzeugen(PDO $pdo, int $orgId): string
    {
        $schluessel = bin2hex(random_bytes(32));
        $pdo->prepare("UPDATE kbs_organisationen SET freigabe_schluessel = ? WHERE id = ? AND freigabe_status = 'wartend'")
            ->execute([hash('sha256', $schluessel), $orgId]);
        return $schluessel;
    }

    /** Die wartende Organisation zu Kennung und Schlüssel samt erstem Administrator, sonst null. */
    public static function finden(PDO $pdo, int $orgId, string $schluessel): ?array
    {
        if ($orgId <= 0 || !preg_match('/^[0-9a-f]{64}$/', $schluessel)) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT * FROM kbs_organisationen WHERE id = ? AND freigabe_status = 'wartend' AND freigabe_schluessel IS NOT NULL");
        $stmt->execute([$orgId]);
        $org = $stmt->fetch();
        if (!$org || !hash_equals((string)$org['freigabe_schluessel'], hash('sha256', $schluessel))) {
            return null;
        }
        $a = $pdo->prepare("SELECT id, name, email, benutzername FROM kbs_benutzer WHERE org_id = ? AND rolle = 'admin' ORDER BY id LIMIT 1");
        $a->execute([$orgId]);
        $org['admin'] = $a->fetch() ?: ['name' => '', 'email' => '', 'benutzername' => ''];
        return $org;
    }

    /** Genehmigt die Organisation. Gibt sie zurück oder null, wenn der Link ungültig oder schon benutzt ist. */
    public static function genehmigen(PDO $pdo, int $orgId, string $schluessel): ?array
    {
        $org = self::finden($pdo, $orgId, $schluessel);
        if ($org === null) {
            return null;
        }
        $pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben', freigabe_schluessel = NULL, freigegeben_am = ? WHERE id = ? AND freigabe_status = 'wartend'")
            ->execute([date('Y-m-d H:i:s'), $orgId]);
        return $org;
    }

    /** Lehnt ab und löscht die Organisation samt Benutzern. Gibt sie zurück (für Logo und Meldung) oder null. */
    public static function ablehnen(PDO $pdo, int $orgId, string $schluessel): ?array
    {
        $org = self::finden($pdo, $orgId, $schluessel);
        if ($org === null) {
            return null;
        }
        $pdo->prepare("DELETE FROM kbs_organisationen WHERE id = ? AND freigabe_status = 'wartend'")->execute([$orgId]);
        return $org;
    }

    /** Mail an den Betreiber mit den Angaben und dem Link zur Freigabeseite. */
    public static function anfrageMail(array $org, array $admin, string $link, ?array $kosten = null): array
    {
        return [
            'betreff' => 'Neue Registrierung in der KI Business Suite: ' . $org['name'],
            'anrede' => 'Hallo Herrmann,',
            'text' => 'in der KI Business Suite hat sich eine neue Organisation registriert und wartet auf deine Freigabe. '
                . 'Bis dahin kann sich niemand aus ihr anmelden.',
            'angaben' => [
                ['Organisation', $org['name'] . ($org['rechtsform'] !== '' ? ' (' . $org['rechtsform'] . ')' : '')],
                ['Organisations-ID', (string)$org['kennung']],
                ['Branche', $org['branche'] !== '' ? $org['branche'] : '–'],
                ['Anschrift', trim($org['strasse'] . ', ' . trim($org['plz'] . ' ' . $org['ort']), ', ')],
                ['E-Mail', (string)$org['email']],
                ['Website', $org['website'] !== '' ? $org['website'] : '–'],
                ['Administrator', $admin['name'] . ' <' . $admin['email'] . '>' . "\nBenutzername „" . $admin['benutzername'] . '“'],
                ['AGB und AVV', 'bei der Registrierung verbindlich akzeptiert (AGB Stand ' . Agb::STAND . ', AVV Stand ' . Avv::STAND . ')'],
                ...($kosten !== null ? Apps::kostenAngaben($kosten) : []),
            ],
            'knopf' => ['text' => 'Registrierung prüfen', 'url' => $link],
            'nachsatz' => 'Auf der Freigabeseite kannst du die Registrierung genehmigen oder ablehnen. Ablehnen löscht die Organisation. Der Link gilt nur einmal.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Deine KI Business Suite',
        ];
    }

    /** Mail an den Administrator direkt nach der Registrierung: Eingang bestätigt, Organisations-ID für die Anmeldung. */
    public static function eingangMail(array $org, array $admin, string $anmeldeLink, ?array $kosten = null): array
    {
        $ersteRechnung = PlattformAbrechnung::ersteRechnungSatz($kosten);
        return [
            'betreff' => 'Ihre Registrierung bei der KI Business Suite – Organisations-ID ' . $org['kennung'],
            'anrede' => 'Guten Tag ' . $admin['name'] . ',',
            'text' => 'vielen Dank für die Registrierung der Organisation „' . $org['name'] . '“ in der KI Business Suite. '
                . 'Wir prüfen die Angaben und schalten die Organisation frei; Sie bekommen dann eine weitere E-Mail.'
                . "\n\nBei der Registrierung haben Sie die Allgemeinen Geschäftsbedingungen (AGB, Stand " . Agb::STAND . ') und die '
                . 'Auftragsverarbeitungsvereinbarung nach Art. 28 DSGVO (AVV, Stand ' . Avv::STAND . ') für Ihre Organisation verbindlich akzeptiert.'
                . "\n\nBitte bewahren Sie diese E-Mail auf: Zur Anmeldung brauchen Sie neben Benutzername und Passwort die Organisations-ID."
                . ($ersteRechnung !== '' ? "\n\n" . $ersteRechnung : ''),
            'angaben' => [
                ['Organisations-ID', (string)$org['kennung']],
                ['Organisation', (string)$org['name']],
                ['Benutzername', (string)$admin['benutzername']],
                ...($kosten !== null ? Apps::kostenAngaben($kosten) : []),
            ],
            'knopf' => ['text' => 'Zur Anmeldung', 'url' => $anmeldeLink],
            'nachsatz' => 'Ihr Passwort steht aus Sicherheitsgründen nicht in dieser E-Mail. Weitere Benutzer Ihrer Organisation melden sich mit derselben Organisations-ID an.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }

    /** Mail an den Administrator der Organisation, sobald sie freigeschaltet ist. */
    public static function bestaetigungMail(array $org, array $admin, string $anmeldeLink): array
    {
        return [
            'betreff' => 'Ihre Organisation ist freigeschaltet – KI Business Suite',
            'anrede' => 'Guten Tag ' . $admin['name'] . ',',
            'text' => 'Ihre Organisation „' . $org['name'] . '“ ist in der KI Business Suite freigeschaltet. '
                . 'Sie können sich ab sofort anmelden.'
                . "\n\nBei der Registrierung haben Sie die Allgemeinen Geschäftsbedingungen (AGB) und die Auftragsverarbeitungsvereinbarung "
                . 'nach Art. 28 DSGVO (AVV) für Ihre Organisation verbindlich akzeptiert.',
            'angaben' => [
                ['Organisation', (string)$org['name']],
                ['Organisations-ID', (string)$org['kennung']],
                ['Benutzername', (string)$admin['benutzername']],
                ...(Apps::imTestmodus($org) ? [['Testzeitraum', 'bis ' . Apps::testBisText($org) . ' kostenlos, ' . Apps::testUmfang($org['paket'] ?? null) . ' freigeschaltet']] : []),
            ],
            'knopf' => ['text' => 'Jetzt anmelden', 'url' => $anmeldeLink],
            'nachsatz' => 'Zur Anmeldung brauchen Sie die Organisations-ID, Ihren Benutzernamen und Ihr Passwort. Nach der Anmeldung führt Sie die Übersicht durch die ersten Schritte: Angaben der Organisation vervollständigen, '
                . 'Buchführung wählen und den ersten Kontakt anlegen.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }
}
