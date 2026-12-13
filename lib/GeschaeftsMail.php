<?php
declare(strict_types=1);

/**
 * Geschäftsmail im Stil der Organisation (Mails des KI-Assistenten, Rechnungen, Workflow-Mails): Logo, Farbe des Themas,
 * Grußformel der Organisation und persönliche Signatur. Marketing-Mails gestaltet weiterhin MarketingMail.
 */
final class GeschaeftsMail
{
    /**
     * @param int $benutzerId wessen Funktion und Telefon in der Signatur stehen (0 = nur die Organisation)
     * @param string $email Absenderadresse des eigenen Postfachs für die Signatur ('' = keine)
     * @return array{html:string, text:string, bilder:array<string,string>} bilder: Content-ID => Dateipfad
     */
    public static function bauen(array $org, int $benutzerId, string $absenderName, string $betreff, string $text, PDO $pdo, string $email = ''): array
    {
        $funktion = $telefon = '';
        if ($benutzerId > 0) {
            $stmt = $pdo->prepare('SELECT funktion, telefon FROM kbs_benutzer WHERE id = ? AND org_id = ?');
            $stmt->execute([$benutzerId, (int)$org['id']]);
            $b = $stmt->fetch() ?: [];
            $funktion = (string)($b['funktion'] ?? '');
            $telefon = (string)($b['telefon'] ?? '');
        }
        $telefon = $telefon !== '' ? $telefon : (string)($org['telefon'] ?? '');
        $signatur = array_values(array_filter([
            $absenderName, $funktion, (string)$org['name'],
            trim($org['strasse'] . ', ' . trim($org['plz'] . ' ' . $org['ort']), ', '),
            $telefon !== '' ? 'Tel. ' . $telefon : '', $email, (string)($org['website'] ?? ''),
        ], static fn(string $z): bool => trim($z) !== ''));
        $gruss = (string)($org['mail_gruss'] ?? '') ?: BenutzerPostfach::GRUSS;

        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES);
        $farbe = Themen::werte((string)($org['thema'] ?? 'hanse'), $org['thema_primaer'] ?? null, $org['thema_akzent'] ?? null)['primaer'];
        $logo = self::logo($org);
        $absaetze = '';
        foreach (preg_split('/\n{2,}/', trim(str_replace("\r\n", "\n", $text))) as $a) {
            $absaetze .= '<p style="margin:0 0 14px">' . nl2br($h($a)) . '</p>';
        }
        $sigHtml = implode('<br>', array_map(static fn(string $z, int $i): string => $i === 0 ? '<strong>' . $h($z) . '</strong>' : $h($z), $signatur, array_keys($signatur)));
        $html = '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . $h($betreff) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f4f5f7"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f4f5f7"><tr><td align="center" style="padding:24px 12px">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;border-top:4px solid ' . $farbe . '">'
            . ($logo !== null ? '<tr><td style="padding:24px 32px 0"><img src="cid:org-logo" height="48" alt="' . $h((string)$org['name']) . '" style="display:block;border:0;height:48px;width:auto;max-width:240px"></td></tr>' : '')
            . '<tr><td style="padding:28px 32px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#1f2430">' . $absaetze
            . '<p style="margin:22px 0 4px">' . $h($gruss) . '</p><p style="margin:0;color:#1f2430">' . $sigHtml . '</p></td></tr></table>'
            . '</td></tr></table></body></html>';

        return ['html' => $html, 'text' => trim($text) . "\n\n" . $gruss . "\n" . implode("\n", $signatur),
            'bilder' => $logo !== null ? ['org-logo' => $logo] : []];
    }

    /** Pfad des Logos zum Einbetten oder null. WebP zeigen manche Mailprogramme nicht an: dann als PNG. */
    private static function logo(array $org): ?string
    {
        $pfad = Logo::pfad($org['logo_datei'] ?? null);
        if ($pfad === null || !str_ends_with($pfad, '.webp')) {
            return $pfad;
        }
        if (!function_exists('imagecreatefromwebp') || ($bild = @imagecreatefromwebp($pfad)) === false) {
            return null;
        }
        imagesavealpha($bild, true);
        $png = sys_get_temp_dir() . '/kbs-logo-' . bin2hex(random_bytes(8)) . '.png';
        if (!imagepng($bild, $png)) {
            return null;
        }
        register_shutdown_function(static function () use ($png): void {
            @unlink($png);
        });
        return $png;
    }
}
