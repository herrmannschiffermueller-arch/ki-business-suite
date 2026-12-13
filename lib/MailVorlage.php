<?php
declare(strict_types=1);

/**
 * Eigenes Mail-Design der KI Business Suite für Mails, die die Suite selbst versendet (Freigabe, Bestätigung).
 * Abgestimmt auf das Logo (assets/img/mail-logo.jpg, per CID eingebettet): weißer Kopf mit Logo, Farbband
 * Blau → Violett, Textblock, optional Angaben-Tabelle und Knopf, dunkler Fuß.
 * Tabellen-Layout mit Inline-Styles und bgcolor, damit auch Outlook die Mail richtig zeigt.
 *
 * Aufbau von $m: betreff, anrede, text (reiner Text, Absätze durch Leerzeile), angaben (Liste von [Bezeichnung, Wert]),
 * knopf (['text' => …, 'url' => …]), nachsatz (reiner Text), gruss, absender (Zeile unter dem Gruß),
 * antwort (optionale Reply-To-Adresse), von (optionale Absenderadresse statt SMTP_ABSENDER), cc (Liste von Adressen in Kopie); alle drei wertet Mail::senden() aus.
 *
 * Optional stil (MailVorlage::stilFuerOrg()): die Mail erscheint im Erscheinungsbild einer Organisation – ihr Logo
 * (oder ihr Name) im Kopf, Farbband, Knopf und Angaben in ihren Themenfarben, Fuß in ihrer Primärfarbe; im Fuß steht
 * immer „KI Business Suite“ mit dem Claim.
 */
final class MailVorlage
{
    /** Content-ID => Datei unter assets/img/ */
    public const BILDER = ['kbs-logo' => 'mail-logo.jpg'];

    public const BLAU = '#085ec6';
    public const VIOLETT = '#8b5cf6';
    public const TINTE = '#2c353f';
    public const LEISE = '#64707d';
    public const FLAECHE = '#f3f6fb';
    public const HINTERGRUND = '#e9eef5';
    public const NAVY = '#0c184b';

    /** Zeichen der Suite (Sechseck) für den kompakten Kopf im Stil einer Organisation. */
    public const ZEICHEN = ['kbs-zeichen' => 'apple-touch-icon.png'];

    /** Dateipfade der eingebetteten Bilder (Content-ID => Pfad): Logo der Suite bzw. mit Stil das Zeichen der Suite. */
    public static function bilder(array $m = []): array
    {
        return array_map(static fn(string $d): string => KBS_WURZEL . '/assets/img/' . $d, !empty($m['stil']) ? self::ZEICHEN : self::BILDER);
    }

    /**
     * Stil einer Organisation für $m['stil']: Name sowie Primär- und Akzentfarbe aus ihrem Thema.
     * @return array{name:string, primaer:string, akzent:string}
     */
    public static function stilFuerOrg(array $org): array
    {
        $t = Themen::werte((string)($org['thema'] ?? 'hanse'), $org['thema_primaer'] ?? null, $org['thema_akzent'] ?? null);
        return ['name' => (string)$org['name'], 'primaer' => $t['primaer'], 'akzent' => $t['akzent']];
    }

    /**
     * @param array<string,string> $bildQuellen Content-ID => Quelle (z. B. data:-URL für die Vorschau); sonst cid:…
     */
    public static function html(array $m, array $bildQuellen = []): string
    {
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $schrift = "font-family:'Segoe UI',Helvetica,Arial,sans-serif;";
        $stil = !empty($m['stil']) ? $m['stil'] : null;
        // Farben: Design der Suite oder Themenfarben der Organisation
        $farbe = $stil ? (string)$stil['primaer'] : self::BLAU;
        $knopfText = $stil ? Themen::textFarbe($farbe) : '#ffffff';
        $flaeche = $stil ? Themen::mischen($farbe, '#ffffff', 0.94) : self::FLAECHE;
        $hintergrund = $stil ? Themen::mischen($farbe, '#ffffff', 0.9) : self::HINTERGRUND;
        $band = $stil ? [$farbe, Themen::mischen($farbe, (string)$stil['akzent'], 0.5), (string)$stil['akzent']] : ['#19c6e8', '#2563eb', self::VIOLETT];
        $fuss = $stil ? $farbe : self::NAVY;
        $fussText = $stil ? Themen::textFarbe($fuss) : '#ffffff';
        $fussLeise = $stil ? Themen::mischen($fuss, $fussText, 0.72) : '#c5cee0';
        $fussZeile = $stil ? Themen::mischen($fuss, $fussText, 0.6) : '#a9b6d3';
        if ($stil === null) {
            $kopf = '<img class="kbs-logo" src="' . $h($bildQuellen['kbs-logo'] ?? 'cid:kbs-logo') . '" width="230" alt="KI Business Suite – Intelligente und automatisierte Lösungen für Unternehmen" style="display:block;width:230px;max-width:100%;height:auto;border:0;">';
        } else {
            // Kompakter Kopf: Zeichen der Suite klein neben „KI Business Suite“; feste Pixelmaße, weil manche Programme
            // (z. B. Thunderbird) width:auto ignorieren und das Bild sonst in voller Breite zeigen.
            $kopf = '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
                . '<td valign="middle" style="padding-right:12px;"><img src="' . $h($bildQuellen['kbs-zeichen'] ?? 'cid:kbs-zeichen') . '" width="44" height="44" alt="" style="display:block;width:44px;height:44px;border:0;"></td>'
                . '<td valign="middle"><p style="margin:0;' . $schrift . 'font-size:19px;font-weight:700;line-height:1.3;color:' . self::NAVY . ';">KI Business Suite</p></td>'
                . '</tr></table>';
        }
        $absaetze = static function (string $text) use ($h, $schrift): string {
            $aus = '';
            foreach (preg_split('/\n\s*\n/', trim($text)) ?: [] as $absatz) {
                if (trim($absatz) !== '') {
                    $aus .= '<p style="margin:0 0 16px;' . $schrift . 'font-size:15px;line-height:1.6;color:' . self::TINTE . ';">'
                        . nl2br($h(trim($absatz)), false) . '</p>';
                }
            }
            return $aus;
        };

        $angaben = '';
        if (!empty($m['angaben'])) {
            $zeilen = '';
            foreach ($m['angaben'] as [$bez, $wert]) {
                $zeilen .= '<tr><td valign="top" style="padding:6px 12px 6px 0;' . $schrift . 'font-size:13px;line-height:1.5;color:' . self::LEISE . ';white-space:nowrap;">' . $h((string)$bez) . '</td>'
                    . '<td valign="top" style="padding:6px 0;' . $schrift . 'font-size:14px;line-height:1.5;color:' . self::TINTE . ';">' . nl2br($h((string)$wert), false) . '</td></tr>';
            }
            $angaben = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="' . $flaeche . '" style="background:' . $flaeche . ';border-left:4px solid ' . $farbe . ';border-radius:6px;margin:4px 0 20px;">'
                . '<tr><td style="padding:12px 18px;"><table role="presentation" cellpadding="0" cellspacing="0" border="0">' . $zeilen . '</table></td></tr></table>';
        }

        $knopf = '';
        if (!empty($m['knopf']['url'])) {
            $url = $h((string)$m['knopf']['url']);
            $knopf = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 12px;"><tr>'
                . '<td bgcolor="' . $farbe . '" style="background:' . $farbe . ';border-radius:8px;">'
                . '<a href="' . $url . '" style="display:inline-block;padding:13px 26px;' . $schrift . 'font-size:15px;font-weight:600;color:' . $knopfText . ';text-decoration:none;border-radius:8px;">'
                . $h((string)$m['knopf']['text']) . '</a></td></tr></table>'
                . '<p style="margin:0 0 20px;' . $schrift . 'font-size:12px;line-height:1.5;color:' . self::LEISE . ';">Falls der Knopf nicht funktioniert, diesen Link im Browser öffnen:<br>'
                . '<a href="' . $url . '" style="color:' . $farbe . ';word-break:break-all;">' . $url . '</a></p>';
        }

        $gruss = trim((string)($m['gruss'] ?? ''));
        $absender = trim((string)($m['absender'] ?? 'Ihre KI Business Suite'));
        $web = absoluteUrl('');
        $webAnzeige = preg_replace('#^https?://#', '', rtrim($web, '/'));

        return '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light"><title>' . $h((string)$m['betreff']) . '</title>'
            . '<style>@media (max-width:480px){.kbs-rand{padding-left:20px!important;padding-right:20px!important}.kbs-logo{width:200px!important}}</style></head>'
            . '<body style="margin:0;padding:0;background:' . $hintergrund . ';">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="' . $hintergrund . '" style="background:' . $hintergrund . ';"><tr><td align="center" style="padding:28px 12px;">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="width:100%;max-width:600px;background:#ffffff;border-radius:12px;overflow:hidden;">'
            // Kopf mit Logo
            . ($stil ? '<tr><td class="kbs-rand" align="left" bgcolor="#ffffff" style="padding:20px 40px 16px;">' . $kopf . '</td></tr>'
                : '<tr><td align="center" bgcolor="#ffffff" style="padding:30px 24px 22px;">' . $kopf . '</td></tr>')
            // Farbband Cyan → Blau → Violett (drei Felder, damit es auch ohne Verlauf wirkt)
            . '<tr><td style="font-size:0;line-height:0;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
            . '<td height="4" width="34%" bgcolor="' . $band[0] . '" style="background:' . $band[0] . ';font-size:0;line-height:0;">&nbsp;</td>'
            . '<td height="4" width="33%" bgcolor="' . $band[1] . '" style="background:' . $band[1] . ';font-size:0;line-height:0;">&nbsp;</td>'
            . '<td height="4" width="33%" bgcolor="' . $band[2] . '" style="background:' . $band[2] . ';font-size:0;line-height:0;">&nbsp;</td>'
            . '</tr></table></td></tr>'
            // Inhalt
            . '<tr><td class="kbs-rand" style="padding:32px 40px 12px;">'
            . (trim((string)($m['anrede'] ?? '')) !== '' ? '<p style="margin:0 0 16px;' . $schrift . 'font-size:15px;line-height:1.6;color:' . self::TINTE . ';">' . $h(trim((string)$m['anrede'])) . '</p>' : '')
            . $absaetze((string)($m['text'] ?? '')) . $angaben . $knopf . $absaetze((string)($m['nachsatz'] ?? ''))
            . ($gruss !== '' ? '<p style="margin:8px 0 0;' . $schrift . 'font-size:15px;line-height:1.6;color:' . self::TINTE . ';">' . $h($gruss) . '<br><strong style="color:' . self::TINTE . ';">' . $h($absender) . '</strong></p>' : '')
            . '</td></tr>'
            . '<tr><td style="padding:20px 40px 0;" class="kbs-rand"></td></tr>'
            // Fuß
            . '<tr><td bgcolor="' . $fuss . '" class="kbs-rand" style="background:' . $fuss . ';padding:22px 40px;">'
            . '<p style="margin:0;' . $schrift . 'font-size:14px;font-weight:600;color:' . $fussText . ';">KI Business Suite</p>'
            . '<p style="margin:2px 0 10px;' . $schrift . 'font-size:11px;letter-spacing:1px;text-transform:uppercase;color:' . $fussZeile . ';">Intelligente und automatisierte Lösungen für Unternehmen</p>'
            . '<p style="margin:0;' . $schrift . 'font-size:12px;line-height:1.5;color:' . $fussLeise . ';"><a href="' . $h($web) . '" style="color:' . $fussLeise . ';text-decoration:underline;">' . $h((string)$webAnzeige) . '</a>'
            . ' · Diese Nachricht wurde automatisch versendet.</p>'
            . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    /** Textfassung derselben Mail. */
    public static function text(array $m): string
    {
        $t = [];
        if (trim((string)($m['anrede'] ?? '')) !== '') {
            $t[] = trim((string)$m['anrede']);
        }
        if (trim((string)($m['text'] ?? '')) !== '') {
            $t[] = trim((string)$m['text']);
        }
        if (!empty($m['angaben'])) {
            $t[] = implode("\n", array_map(static fn(array $z): string => $z[0] . ': ' . $z[1], $m['angaben']));
        }
        if (!empty($m['knopf']['url'])) {
            $t[] = $m['knopf']['text'] . ":\n" . $m['knopf']['url'];
        }
        if (trim((string)($m['nachsatz'] ?? '')) !== '') {
            $t[] = trim((string)$m['nachsatz']);
        }
        if (trim((string)($m['gruss'] ?? '')) !== '') {
            $t[] = trim((string)$m['gruss']) . "\n" . trim((string)($m['absender'] ?? 'Ihre KI Business Suite'));
        }
        $t[] = "-- \nKI Business Suite – Intelligente und automatisierte Lösungen für Unternehmen\n" . absoluteUrl('') . "\nDiese Nachricht wurde automatisch versendet.";
        return implode("\n\n", $t) . "\n";
    }
}
