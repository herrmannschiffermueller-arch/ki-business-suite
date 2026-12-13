<?php
declare(strict_types=1);

// Mails der eigenen Organisation (KBS_EIGENE_ORG) im HSC-SA-Design (Kopfband, Signatur, Terminkasten). Tabellen und Inline-Styles,
// damit Outlook und Webmailer sie richtig zeigen. Entspricht Kommunikation::mailHtml() in hsc-fbd-apps.

final class HscMailDesign
{
    private const NAME = 'Herrmann Schiffermüller';
    private const ROLLE = 'Dozent, Trainer und KI-Berater';
    private const UNTERZEILE = 'Seminare · Trainings · KI-Beratung';
    private const TERMIN_URL = 'https://hsc-sa.de/kontakt.html';
    private const DATENSCHUTZ_URL = 'https://hsc-sa.de/impressum.html#grundsaetze';
    private const GRUSS = 'Mit freundlichen Grüßen';
    private const TELEFON = '+49 171 9467240';
    private const EMAIL = 'hsc@hsc-sa.de';
    private const WEB = 'hsc-sa.de';
    private const ADRESSE = 'Großharbacher Weg 1, 91541 Rothenburg';
    private const HINWEIS = [
        'Diese E-Mail enthält vertrauliche und/oder rechtlich geschützte Informationen. Wenn Sie nicht der rechtmäßige Empfänger sind oder diese E-Mail irrtümlich erhalten haben, informieren Sie bitte sofort den Absender und vernichten Sie diese E-Mail. Sie dürfen den Inhalt dieser E-Mail weder kopieren, verbreiten noch benutzen. Bitte beachten Sie zur Verarbeitung personenbezogener Daten unsere {Datenschutzerklärung}.',
        'This e-mail may contain confidential and/or privileged information. If you are not the intended recipient or have received this e-mail in error, please inform the sender immediately and destroy this e-mail. You must not copy, disclose or use its contents. Please observe our {Privacy Policy} for the processing of personal data.',
    ];

    // Regeln für schmale Bildschirme (Smartphone); Mailprogramme ohne Media Queries zeigen die breite Fassung.
    private const MOBIL_CSS = '<style>@media only screen and (max-width:480px){.hm-aussen{padding:12px!important}.hm-kopf{padding:18px 20px!important}.hm-logo{width:56px!important}.hm-logo img{width:56px!important;height:56px!important}.hm-name{font-size:18px!important;line-height:24px!important;padding-left:14px!important}.hm-uz{display:none!important}.hm-uz-mobil{display:block!important;max-height:none!important;overflow:visible!important}.hm-rand{padding-left:20px!important;padding-right:20px!important}.hm-text{padding-top:20px!important}.hm-text td{padding:20px 20px 4px!important}.hm-portrait{width:88px!important;padding-right:16px!important}.hm-portrait img{width:88px!important;height:88px!important}.hm-kasten{padding:20px!important}.hm-knopf-t{width:100%!important}.hm-knopf{display:block!important;padding:14px 20px!important;font-size:15px!important;text-align:center!important}}</style>';

    /** Eingebettete Bilder: Content-ID => Dateipfad */
    public static function bilder(): array
    {
        return [
            'hsc-logo' => KBS_WURZEL . '/assets/agentmail/mail-logo.png',
            'hsc-portrait' => KBS_WURZEL . '/assets/agentmail/mail-portrait.png',
        ];
    }

    // Gruß und Name stammen aus der Signatur der Vorlage; schreibt das Modell sie trotzdem, werden sie abgeschnitten.
    public static function ohneSchlussgruss(string $text, string $gruss = ''): string
    {
        $zeilen = explode("\n", rtrim(str_replace("\r\n", "\n", $text)));
        $muster = '/^(mit )?(freundliche[nr]?|herzliche[nr]?|beste[nr]?|viele|liebe|sonnige)\s+gr(ü|ue)ß?(e|en)\b|^(mfg|lg|vg)\b/iu';
        foreach ($zeilen as $n => $zeile) {
            if ($n > 0 && (preg_match($muster, trim($zeile)) || ($gruss !== '' && mb_strtolower(rtrim(trim($zeile), ',')) === mb_strtolower($gruss)))) {
                return rtrim(implode("\n", array_slice($zeilen, 0, $n)));
            }
        }
        return implode("\n", $zeilen);
    }

    public static function html(string $betreff, string $text): string
    {
        $h = static fn(string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $tinte = '#1a2238'; $textFarbe = '#2b3247'; $leise = '#5a6378'; $linie = '#d8dce4';
        $wein = '#8c1c22'; $papier = '#f5f6f8'; $bandLeise = '#aeb5c6';
        $titel = "'Schibsted Grotesk','Segoe UI',Arial,sans-serif";
        $serif = "Literata,Georgia,'Times New Roman',serif";
        $link = static fn(string $href, string $inhalt): string => '<a href="' . $h($href) . '" style="color:' . $wein . ';text-decoration:none;">' . $inhalt . '</a>';

        $inhalt = self::ohneSchlussgruss($text);
        $absaetze = '';
        foreach (preg_split('/\n\s*\n/', str_replace("\r\n", "\n", $inhalt)) as $absatz) {
            if (trim($absatz) !== '') {
                $absaetze .= '<p style="margin:0 0 18px;">' . nl2br($h(trim($absatz)), false) . '</p>';
            }
        }
        $vorschau = $h(mb_substr(trim((string) preg_replace('/\s+/', ' ', $inhalt)), 0, 140));

        $kontakt = [
            ['Telefon', $link('tel:' . preg_replace('/[^0-9+]/', '', self::TELEFON), $h(self::TELEFON))],
            ['E-Mail', $link('mailto:' . self::EMAIL, $h(self::EMAIL))],
            ['Web', $link('https://' . self::WEB, $h(self::WEB))],
            ['Adresse', '<span style="color:' . $textFarbe . ';">' . $h(self::ADRESSE) . '</span>'],
        ];
        $kontaktZeilen = '';
        foreach ($kontakt as [$bezeichnung, $zelle]) {
            $kontaktZeilen .= '<tr><td style="padding:3px 14px 3px 0;font-family:' . $titel . ';font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:' . $wein . ';white-space:nowrap;vertical-align:top;">' . $bezeichnung . '</td>'
                . '<td style="padding:3px 0;font-family:' . $titel . ';font-size:14px;line-height:20px;">' . $zelle . '</td></tr>';
        }
        $hinweis = '';
        foreach (self::HINWEIS as $absatz) {
            $absatz = (string) preg_replace_callback('/\{([^}]+)\}/', static fn(array $t): string => '<a href="' . $h(self::DATENSCHUTZ_URL) . '" style="color:' . $leise . ';text-decoration:underline;">' . $t[1] . '</a>', $h($absatz));
            $hinweis .= '<p style="margin:0 0 10px;">' . $absatz . '</p>';
        }
        $name = $h(self::NAME);

        return '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light"><title>' . $h($betreff) . '</title>' . self::MOBIL_CSS . '</head>'
            . '<body style="margin:0;padding:0;background:' . $papier . ';">'
            . '<div style="display:none;max-height:0;overflow:hidden;">' . $vorschau . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . $papier . ';"><tr><td align="center" class="hm-aussen" style="padding:24px 12px;">'
            . '<table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:640px;background:#ffffff;border:1px solid ' . $linie . ';border-radius:14px;border-collapse:separate;">'
            // Kopfband
            . '<tr><td bgcolor="' . $tinte . '" style="background:' . $tinte . ';border-radius:13px 13px 0 0;padding:22px 32px;" class="hm-kopf">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
            . '<td width="72" class="hm-logo" style="vertical-align:middle;"><img src="cid:hsc-logo" width="72" height="72" alt="Dozent und KI-Beratung" style="display:block;border:0;width:72px;height:72px;"></td>'
            . '<td style="vertical-align:middle;padding-left:16px;font-family:' . $titel . ';font-size:20px;line-height:26px;font-weight:700;color:#ffffff;" class="hm-name">' . $name
            . '<div class="hm-uz-mobil" style="display:none;max-height:0;overflow:hidden;mso-hide:all;margin-top:3px;font-size:12px;line-height:17px;font-weight:400;color:' . $bandLeise . ';">' . $h(self::UNTERZEILE) . '</div></td>'
            . '<td align="right" class="hm-uz" style="vertical-align:middle;font-family:' . $titel . ';font-size:13px;color:' . $bandLeise . ';">' . $h(self::UNTERZEILE) . '</td>'
            . '</tr></table></td></tr>'
            // Text
            . '<tr><td class="hm-rand hm-text" style="padding:32px 36px 16px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="' . $papier . '" style="background:' . $papier . ';border-radius:10px;border-collapse:separate;"><tr>'
            . '<td style="padding:24px 26px 6px;font-family:' . $serif . ';font-size:16px;line-height:26px;color:' . $textFarbe . ';">' . $absaetze . '</td>'
            . '</tr></table></td></tr>'
            // Signatur
            . '<tr><td class="hm-rand" style="padding:8px 36px 8px;">'
            . '<p style="margin:0 0 18px;font-family:' . $serif . ';font-size:16px;line-height:26px;color:' . $textFarbe . ';">' . $h(self::GRUSS) . '</p>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
            . '<td width="120" class="hm-portrait" style="vertical-align:top;padding-right:24px;"><img src="cid:hsc-portrait" width="120" height="120" alt="' . $name . '" style="display:block;border:0;width:120px;height:120px;"></td>'
            . '<td style="vertical-align:top;">'
            . '<div style="margin-top:4px;font-family:' . $titel . ';font-size:17px;font-weight:700;color:' . $tinte . ';">' . $name . '</div>'
            . '<div style="margin:2px 0 12px;font-family:' . $titel . ';font-size:14px;color:' . $leise . ';">' . $h(self::ROLLE) . '</div>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0">' . $kontaktZeilen . '</table>'
            . '</td></tr></table></td></tr>'
            // Gesprächstermin
            . '<tr><td class="hm-rand" style="padding:28px 36px 8px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="' . $papier . '" style="background:' . $papier . ';border:1px solid ' . $linie . ';border-left:4px solid ' . $wein . ';border-radius:10px;border-collapse:separate;"><tr><td class="hm-kasten" style="padding:24px 26px;">'
            . '<div style="font-family:' . $titel . ';font-size:11px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:' . $wein . ';">Persönlicher Gesprächstermin</div>'
            . '<div style="margin-top:10px;font-family:' . $titel . ';font-size:19px;line-height:26px;font-weight:700;color:' . $tinte . ';">Termin mit ' . $name . ' vereinbaren</div>'
            . '<div style="margin-top:8px;font-family:' . $serif . ';font-size:15px;line-height:24px;color:' . $leise . ';">Wenn Sie ein Anliegen gern persönlich besprechen möchten, vereinbaren Sie einfach einen Gesprächstermin. Wählen Sie dafür einen freien Termin, der Ihnen passt.</div>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" class="hm-knopf-t" style="margin-top:18px;"><tr><td bgcolor="' . $tinte . '" style="background:' . $tinte . ';border-radius:8px;">'
            . '<a href="' . $h(self::TERMIN_URL) . '" class="hm-knopf" style="display:inline-block;padding:13px 26px;font-family:' . $titel . ';font-size:14px;font-weight:700;color:#ffffff;text-decoration:none;">Termin wählen</a>'
            . '</td></tr></table></td></tr></table></td></tr>'
            // Vertraulichkeitshinweis
            . '<tr><td class="hm-rand" style="padding:24px 36px 30px;">'
            . '<div style="border-top:1px solid ' . $linie . ';padding-top:18px;font-family:' . $titel . ';font-size:11px;line-height:17px;color:' . $leise . ';">' . $hinweis . '</div>'
            . '</td></tr></table></td></tr></table></body></html>';
    }

    // Textfassung für Mailprogramme ohne HTML.
    public static function text(string $text): string
    {
        $hinweis = implode("\n\n", array_map(static fn(string $a): string => str_replace(['{', '}'], '', $a), self::HINWEIS));
        return self::ohneSchlussgruss($text) . "\n\n" . self::GRUSS . "\n" . self::NAME . "\n\n"
            . "-- \n" . self::NAME . "\n" . self::ROLLE . "\nTel. " . self::TELEFON . "\n" . self::EMAIL . "\n" . self::WEB . "\n" . self::ADRESSE . "\n\n"
            . $hinweis;
    }
}
