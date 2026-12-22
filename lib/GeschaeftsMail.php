<?php
declare(strict_types=1);

/**
 * Die Mail-Vorlage aller Organisationen für alles, was in ihrem Namen nach außen geht (Kommunikation, KI-Assistent,
 * Workflows, Rechnungen, Kampagnen): Kopfband mit Logo, Textblock, Signatur der sendenden Person, Terminkasten und
 * Vertraulichkeitshinweis. Tabellen und Inline-Styles, damit Outlook und Webmailer sie richtig zeigen.
 * Was fehlt (Logo, Bild, Terminlink, Datenschutz-Adresse …), entfällt.
 */
final class GeschaeftsMail
{
    /** Vorbelegung des Vertraulichkeitshinweises; {Wörter} in Klammern werden zum Link auf die Datenschutz-Adresse. */
    public const HINWEIS_STANDARD = "Diese E-Mail enthält vertrauliche und/oder rechtlich geschützte Informationen. Wenn Sie nicht der rechtmäßige Empfänger sind oder diese E-Mail irrtümlich erhalten haben, informieren Sie bitte sofort den Absender und vernichten Sie diese E-Mail. Sie dürfen den Inhalt dieser E-Mail weder kopieren, verbreiten noch benutzen. Bitte beachten Sie zur Verarbeitung personenbezogener Daten unsere {Datenschutzerklärung}.\n\n"
        . 'This e-mail may contain confidential and/or privileged information. If you are not the intended recipient or have received this e-mail in error, please inform the sender immediately and destroy this e-mail. You must not copy, disclose or use its contents. Please observe our {Privacy Policy} for the processing of personal data.';

    private const TITEL = "'Schibsted Grotesk','Segoe UI',Arial,sans-serif";
    private const SERIF = "Literata,Georgia,'Times New Roman',serif";

    // Regeln für schmale Bildschirme (Smartphone); Mailprogramme ohne Media Queries zeigen die breite Fassung.
    private const MOBIL_CSS = '<style>@media only screen and (max-width:480px){.hm-aussen{padding:12px!important}.hm-kopf{padding:18px 20px!important}.hm-name{font-size:18px!important;line-height:24px!important}.hm-uz{display:none!important}.hm-uz-mobil{display:block!important;max-height:none!important;overflow:visible!important}.hm-rand{padding-left:20px!important;padding-right:20px!important}.hm-text{padding-top:20px!important}.hm-text td{padding:20px 20px 4px!important}.hm-portrait{width:80px!important;padding-right:16px!important}.hm-portrait img{width:80px!important;height:80px!important}.hm-kasten{padding:20px!important}.hm-knopf-t{width:100%!important}.hm-knopf{display:block!important;text-align:center!important}.hm-kontakt td{display:block!important;padding:0!important}.hm-kontakt tr{display:block!important;padding:4px 0!important}}</style>';

    /** @var array<string,?string> je Anfrage erzeugte Bilddateien (Kampagnen bauen viele Mails nacheinander) */
    private static array $bilddateien = [];

    /**
     * @param int $benutzerId wessen Signatur unter der Mail steht (0 = nur die Organisation)
     * @param string $absenderName Name in der Signatur ('' = Name des Benutzers, ohne Benutzer der der Organisation)
     * @param string $email Absenderadresse des eigenen Postfachs für die Signatur ('' = E-Mail der Organisation)
     * @param ?string $abmelden Abmeldelink (nur Kampagnen)
     * @param ?string $pixel Zählpixel (nur Kampagnen)
     * @return array{html:string, text:string, bilder:array<string,string>} bilder: Content-ID => Dateipfad
     */
    public static function bauen(array $org, int $benutzerId, string $absenderName, string $betreff, string $text, PDO $pdo, string $email = '', ?string $abmelden = null, ?string $pixel = null): array
    {
        $b = [];
        if ($benutzerId > 0) {
            $stmt = $pdo->prepare('SELECT name, funktion, telefon, termin_url, bild_in_mail FROM kbs_benutzer WHERE id = ? AND org_id = ?');
            $stmt->execute([$benutzerId, (int)$org['id']]);
            $b = $stmt->fetch() ?: [];
        }
        $feld = static fn(array $z, string $k): string => trim((string)($z[$k] ?? ''));
        $orgName = $feld($org, 'name');
        $name = trim($absenderName) !== '' ? trim($absenderName) : ($feld($b, 'name') ?: $orgName);
        $funktion = $feld($b, 'funktion');
        $telefon = $feld($b, 'telefon') ?: $feld($org, 'telefon');
        $email = trim($email) !== '' ? trim($email) : $feld($org, 'email');
        $web = $feld($org, 'website');
        $webKurz = (string)preg_replace('#^https?://|/$#i', '', $web);
        // Angezeigt wird die Adresse mit https://, so steht sie auch im Link.
        $webVoll = $webKurz === '' ? '' : (preg_match('#^https?://#i', $web) ? rtrim($web, '/') : 'https://' . $webKurz);
        $webZusatz = self::nurWeb($feld($org, 'mail_web_zusatz'));
        $adresse = trim($feld($org, 'strasse') . ', ' . trim($feld($org, 'plz') . ' ' . $feld($org, 'ort')), ', ');
        $unterzeile = $feld($org, 'mail_unterzeile');
        $gruss = $feld($org, 'mail_gruss') ?: BenutzerPostfach::GRUSS;
        $termin = self::nurWeb($feld($b, 'termin_url')) ?: self::nurWeb($feld($org, 'termin_url'));
        $datenschutz = self::nurWeb($feld($org, 'datenschutz_url'));
        $hinweise = self::hinweise($org, $datenschutz !== '');

        $farben = Themen::werte((string)($org['thema'] ?? 'hanse'), $org['thema_primaer'] ?? null, $org['thema_akzent'] ?? null);
        $tinte = $farben['primaer'];
        $papier = '#f5f6f8';
        $textFarbe = '#2b3247';
        $leise = '#5a6378';
        $linie = '#d8dce4';
        $akzent = Themen::lesbar($farben['akzent'], $papier);
        $bandLeise = Themen::mischen($tinte, '#ffffff', 0.72);
        if (Themen::kontrast($bandLeise, $tinte) < 4.5) {
            $bandLeise = '#ffffff';
        }
        $titel = self::TITEL;
        $serif = self::SERIF;
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $link = static fn(string $href, string $inhalt): string => '<a href="' . $h($href) . '" style="color:' . $akzent . ';text-decoration:none;">' . $h($inhalt) . '</a>';

        $absaetze = '';
        if (Formattext::istFormat($text)) {
            // Formatierter Text (Editor): Schlussgruß am Ende abschneiden, dann je Block mit Inline-Styles ausgeben
            $bloecke = Formattext::bloecke($text);
            $klar = implode("\n\n", array_map([Formattext::class, 'blockText'], $bloecke));
            $inhalt = self::ohneSchlussgruss($klar, $gruss);
            while ($bloecke !== [] && implode("\n\n", array_map([Formattext::class, 'blockText'], $bloecke)) !== $inhalt) {
                array_pop($bloecke);
            }
            $absaetze = Formattext::zuMailHtml($bloecke, [
                'p' => 'margin:0 0 18px;',
                'h2' => 'margin:6px 0 14px;font-family:' . $titel . ';font-size:21px;line-height:28px;font-weight:700;color:' . $tinte . ';',
                'zitat' => 'margin:0 0 18px;padding:2px 0 2px 14px;border-left:3px solid ' . $linie . ';color:' . $leise . ';',
            ]);
        } else {
            $inhalt = self::ohneSchlussgruss($text, $gruss);
            foreach (preg_split('/\n\s*\n/', str_replace("\r\n", "\n", $inhalt)) as $absatz) {
                if (trim($absatz) !== '') {
                    $absaetze .= '<p style="margin:0 0 18px;">' . nl2br($h(trim($absatz)), false) . '</p>';
                }
            }
        }
        $vorschau = $h(mb_substr(trim((string)preg_replace('/\s+/', ' ', $inhalt)), 0, 140));

        $bilder = [];
        $logoZelle = '';
        if (($logo = self::logo($org)) !== null) {
            $bilder['org-logo'] = $logo['pfad'];
            $bild = '<img src="cid:org-logo" width="' . $logo['breite'] . '" height="' . $logo['hoehe'] . '" alt="' . $h($orgName) . '" style="display:block;border:0;width:' . $logo['breite'] . 'px;min-width:' . $logo['breite'] . 'px;max-width:none;height:' . $logo['hoehe'] . 'px;">';
            // Freigestellte Logos (dunkel auf durchsichtig) wären auf dem Kopfband unsichtbar: dann auf weißer Kachel.
            if ($logo['kachel']) {
                $bild = '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td bgcolor="#ffffff" style="background:#ffffff;border-radius:8px;padding:6px;">' . $bild . '</td></tr></table>';
            }
            $logoZelle = '<td width="' . ($logo['breite'] + ($logo['kachel'] ? 12 : 0)) . '" style="vertical-align:middle;padding-right:16px;">' . $bild . '</td>';
        }
        $portrait = '';
        if (!empty($b['bild_in_mail']) && ($foto = self::foto($pdo, (int)$org['id'], $benutzerId)) !== null) {
            $bilder['absender-bild'] = $foto;
            $portrait = '<td width="120" class="hm-portrait" style="vertical-align:top;padding-right:24px;"><img src="cid:absender-bild" width="120" height="120" alt="' . $h($name) . '" style="display:block;border:0;width:120px;max-width:none;height:120px;border-radius:60px;"></td>';
        }

        $kontakt = array_filter([
            'Telefon' => $telefon !== '' ? $link('tel:' . preg_replace('/[^0-9+]/', '', $telefon), $telefon) : '',
            'E-Mail' => $email !== '' ? $link('mailto:' . $email, $email) : '',
            // Eine in der Mail-Gestaltung eingetragene Web-Adresse ersetzt die Website der Organisation.
            'Web' => $webZusatz !== '' ? $link($webZusatz, $webZusatz)
                : ($webVoll !== '' ? (self::nurWeb($webVoll) !== '' ? $link($webVoll, $webVoll) : $h($webKurz)) : ''),
            'Adresse' => $adresse !== '' ? '<span style="color:' . $textFarbe . ';">' . $h($adresse) . '</span>' : '',
        ]);
        $kontaktZeilen = '';
        foreach ($kontakt as $bezeichnung => $zelle) {
            $kontaktZeilen .= '<tr><td style="padding:3px 14px 3px 0;font-family:' . $titel . ';font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:' . $akzent . ';white-space:nowrap;vertical-align:top;">' . $bezeichnung . '</td>'
                . '<td style="padding:3px 0;font-family:' . $titel . ';font-size:14px;line-height:20px;">' . $zelle . '</td></tr>';
        }

        $kasten = '';
        if ($termin !== '') {
            $kasten = '<tr><td class="hm-rand" style="padding:28px 36px 8px;">'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="' . $papier . '" style="background:' . $papier . ';border:1px solid ' . $linie . ';border-left:4px solid ' . $akzent . ';border-radius:10px;border-collapse:separate;"><tr><td class="hm-kasten" style="padding:24px 26px;">'
                . '<div style="font-family:' . $titel . ';font-size:11px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:' . $akzent . ';">Persönlicher Gesprächstermin</div>'
                . '<div style="margin-top:10px;font-family:' . $titel . ';font-size:19px;line-height:26px;font-weight:700;color:' . $tinte . ';">Termin mit ' . $h($name) . ' vereinbaren</div>'
                . '<div style="margin-top:8px;font-family:' . $serif . ';font-size:15px;line-height:24px;color:' . $leise . ';">Wenn Sie ein Anliegen gern persönlich besprechen möchten, vereinbaren Sie einfach einen Gesprächstermin. Wählen Sie dafür einen freien Termin, der Ihnen passt.</div>'
                . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" class="hm-knopf-t" style="margin-top:18px;"><tr><td bgcolor="' . $tinte . '" style="background:' . $tinte . ';border-radius:8px;">'
                . '<a href="' . $h($termin) . '" class="hm-knopf" style="display:inline-block;padding:13px 26px;font-family:' . $titel . ';font-size:14px;font-weight:700;color:#ffffff;text-decoration:none;">Termin wählen</a>'
                . '</td></tr></table></td></tr></table></td></tr>';
        }

        $hinweis = '';
        foreach ($hinweise as $absatz) {
            $absatz = nl2br($h($absatz), false);
            if ($datenschutz !== '') {
                $absatz = (string)preg_replace_callback('/\{([^{}]+)\}/u', static fn(array $t): string => '<a href="' . $h($datenschutz) . '" style="color:' . $leise . ';text-decoration:underline;">' . $t[1] . '</a>', $absatz);
            }
            $hinweis .= '<p style="margin:0 0 10px;">' . $absatz . '</p>';
        }
        $abmeldeZeile = $abmelden === null ? '' : '<p style="margin:0 0 10px;">Sie erhalten diese E-Mail von ' . $h($orgName) . '. <a href="' . $h($abmelden) . '" style="color:' . $leise . ';text-decoration:underline;">Keine weiteren E-Mails erhalten (abmelden)</a></p>';
        $fuss = $hinweis . $abmeldeZeile;

        $uzMobil = $unterzeile === '' ? '' : '<div class="hm-uz-mobil" style="display:none;max-height:0;overflow:hidden;mso-hide:all;margin-top:3px;font-size:12px;line-height:17px;font-weight:400;color:' . $bandLeise . ';">' . $h($unterzeile) . '</div>';
        $uzBreit = $unterzeile === '' ? '' : '<td align="right" class="hm-uz" style="vertical-align:middle;padding-left:16px;font-family:' . $titel . ';font-size:13px;color:' . $bandLeise . ';">' . $h($unterzeile) . '</td>';

        $html = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light"><title>' . $h($betreff) . '</title>' . self::MOBIL_CSS . '</head>'
            . '<body style="margin:0;padding:0;background:' . $papier . ';">'
            . '<div style="display:none;max-height:0;overflow:hidden;">' . $vorschau . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . $papier . ';"><tr><td align="center" class="hm-aussen" style="padding:24px 12px;">'
            . '<table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:640px;background:#ffffff;border:1px solid ' . $linie . ';border-radius:14px;border-collapse:separate;text-align:left;">'
            // Kopfband
            . '<tr><td bgcolor="' . $tinte . '" style="background:' . $tinte . ';border-radius:13px 13px 0 0;padding:22px 32px;" class="hm-kopf">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>' . $logoZelle
            . '<td style="vertical-align:middle;font-family:' . $titel . ';font-size:20px;line-height:26px;font-weight:700;color:#ffffff;" class="hm-name">' . $h($orgName) . $uzMobil . '</td>' . $uzBreit
            . '</tr></table></td></tr>'
            // Text
            . '<tr><td class="hm-rand hm-text" style="padding:32px 36px 16px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="' . $papier . '" style="background:' . $papier . ';border-radius:10px;border-collapse:separate;"><tr>'
            . '<td style="padding:24px 26px 6px;font-family:' . $serif . ';font-size:16px;line-height:26px;color:' . $textFarbe . ';overflow-wrap:anywhere;">' . $absaetze . '</td>'
            . '</tr></table></td></tr>'
            // Signatur
            . '<tr><td class="hm-rand" style="padding:8px 36px 8px;">'
            . '<p style="margin:0 0 18px;font-family:' . $serif . ';font-size:16px;line-height:26px;color:' . $textFarbe . ';">' . $h($gruss) . '</p>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>' . $portrait
            . '<td style="vertical-align:top;">'
            . '<div style="margin-top:4px;font-family:' . $titel . ';font-size:17px;font-weight:700;color:' . $tinte . ';">' . $h($name) . '</div>'
            . ($funktion !== '' ? '<div style="margin:2px 0 0;font-family:' . $titel . ';font-size:14px;color:' . $leise . ';">' . $h($funktion) . '</div>' : '')
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" class="hm-kontakt" style="margin-top:12px;">' . $kontaktZeilen . '</table>'
            . '</td></tr></table></td></tr>'
            . $kasten
            // Vertraulichkeitshinweis und Abmeldung
            . '<tr><td class="hm-rand" style="padding:24px 36px 30px;">'
            . ($fuss !== '' ? '<div style="border-top:1px solid ' . $linie . ';padding-top:18px;font-family:' . $titel . ';font-size:11px;line-height:17px;color:' . $leise . ';">' . $fuss . '</div>' : '')
            . ($pixel !== null ? '<img src="' . $h($pixel) . '" width="1" height="1" alt="" style="display:block;border:0;">' : '')
            . '</td></tr></table></td></tr></table></body></html>';

        $signatur = array_filter([
            $name, $funktion, $name !== $orgName ? $orgName : '',
            $telefon !== '' ? 'Tel. ' . $telefon : '', $email, $web, $adresse,
        ], static fn(string $z): bool => $z !== '');
        $textFassung = $inhalt . "\n\n" . $gruss . "\n" . $name . "\n\n-- \n" . implode("\n", $signatur);
        if ($termin !== '') {
            $textFassung .= "\n\nTermin mit " . $name . " vereinbaren: " . $termin;
        }
        if ($hinweise !== []) {
            $textFassung .= "\n\n" . str_replace(['{', '}'], '', implode("\n\n", $hinweise));
            if ($datenschutz !== '' && preg_match('/\{[^{}]+\}/u', implode("\n", $hinweise))) {
                $textFassung .= "\nDatenschutzerklärung: " . $datenschutz;
            }
        }
        if ($abmelden !== null) {
            $textFassung .= "\n\n--\nSie erhalten diese E-Mail von " . $orgName . '. Keine weiteren E-Mails erhalten: ' . $abmelden;
        }

        return ['html' => $html, 'text' => $textFassung, 'bilder' => $bilder];
    }

    /**
     * Gruß und Name stammen aus der Signatur der Vorlage; stehen sie auch am Ende des Textes (vom Modell oder von Hand),
     * werden sie abgeschnitten. Nur dort: Nach der Grußzeile dürfen höchstens vier kurze Zeilen folgen.
     */
    public static function ohneSchlussgruss(string $text, string $gruss = ''): string
    {
        $zeilen = explode("\n", rtrim(str_replace("\r\n", "\n", $text)));
        $muster = '/^(mit )?(freundliche[nr]?|herzliche[nr]?|beste[nr]?|viele|liebe|sonnige)\s+gr(ü|ue)ß?(e|en)\b|^(mfg|lg|vg)\b/iu';
        foreach ($zeilen as $n => $zeile) {
            $z = trim($zeile);
            if ($n === 0 || mb_strlen($z) > 60 || !(preg_match($muster, $z) || ($gruss !== '' && mb_strtolower(rtrim($z, ',')) === mb_strtolower(rtrim($gruss, ','))))) {
                continue;
            }
            $rest = array_filter(array_map('trim', array_slice($zeilen, $n + 1)), static fn(string $r): bool => $r !== '');
            if (count($rest) <= 4 && ($rest === [] || max(array_map('mb_strlen', $rest)) <= 60)) {
                return rtrim(implode("\n", array_slice($zeilen, 0, $n)));
            }
        }
        return implode("\n", $zeilen);
    }

    /**
     * Eingabe eines Links: ohne Schema wird https:// ergänzt, andere Schemata („javascript:“ …) werden abgelehnt.
     * Leer bleibt leer.
     */
    public static function linkPruefen(string $eingabe, string $bezeichnung): string
    {
        $u = trim($eingabe);
        if ($u === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $u)) {
            $u = preg_match('#^[a-z][a-z0-9+.-]*:#i', $u) ? '' : 'https://' . $u;
        }
        if (mb_strlen($u) > 255 || self::nurWeb($u) === '' || !filter_var($u, FILTER_VALIDATE_URL) || !str_contains((string)parse_url($u, PHP_URL_HOST), '.')) {
            throw new EingabeFehler("„{$bezeichnung}“ ist keine gültige Web-Adresse (Beispiel: https://beispiel.de/termin).");
        }
        return $u;
    }

    /** Nur http(s)-Adressen kommen als Link in eine Mail. */
    private static function nurWeb(string $u): string
    {
        return preg_match('#^https?://[^\s"<>]+$#i', $u) ? $u : '';
    }

    /**
     * Absätze des Vertraulichkeitshinweises. Ohne Datenschutz-Adresse entfallen die Sätze, die darauf verweisen.
     * @return string[]
     */
    private static function hinweise(array $org, bool $mitLink): array
    {
        $roh = ($org['mail_hinweis'] ?? null) === null ? self::HINWEIS_STANDARD : (string)$org['mail_hinweis'];
        $absaetze = [];
        foreach (preg_split('/\n\s*\n/', str_replace("\r\n", "\n", $roh)) as $absatz) {
            $absatz = trim($absatz);
            if (!$mitLink && $absatz !== '') {
                $saetze = preg_split('/(?<=[.!?])\s+/u', $absatz);
                $absatz = implode(' ', array_filter($saetze, static fn(string $s): bool => !preg_match('/\{[^{}]+\}/u', $s)));
            }
            if ($absatz !== '') {
                $absaetze[] = $absatz;
            }
        }
        return $absaetze;
    }

    /**
     * Logo zum Einbetten: höchstens 72 × 160 Pixel, Seitenverhältnis erhalten (Outlook braucht feste Maße).
     * WebP zeigen manche Mailprogramme nicht an: dann als PNG.
     * @return ?array{pfad:string, breite:int, hoehe:int, kachel:bool}
     */
    private static function logo(array $org): ?array
    {
        $pfad = Logo::pfad($org['logo_datei'] ?? null);
        $masse = $pfad !== null ? @getimagesize($pfad) : false;
        if ($masse === false || $masse[0] < 1 || $masse[1] < 1) {
            return null;
        }
        [$b, $h] = [$masse[0], $masse[1]];
        $hoehe = 64;
        $breite = (int)max(1, round($b * $hoehe / $h));
        if ($breite > 160) {
            $breite = 160;
            $hoehe = (int)max(1, round($h * $breite / $b));
        }
        $bild = null;
        $art = $masse[2];
        if (function_exists('imagecreatefromstring') && $art !== IMAGETYPE_JPEG) {
            $bild = @imagecreatefromstring((string)file_get_contents($pfad)) ?: null;
        }
        $kachel = $art !== IMAGETYPE_JPEG && ($bild === null || self::freigestellt($bild));
        if (str_ends_with($pfad, '.webp')) {
            $pfad = self::$bilddateien[$pfad] ??= $bild !== null ? self::alsPng($bild) : null;
            if ($pfad === null) {
                return null;
            }
        }
        return ['pfad' => $pfad, 'breite' => $breite, 'hoehe' => $hoehe, 'kachel' => $kachel];
    }

    /** Durchsichtig auch in der Mitte einer Kante – nur abgerundete Ecken (App-Symbol) brauchen keine Kachel. */
    private static function freigestellt(GdImage $bild): bool
    {
        [$r, $u] = [imagesx($bild) - 1, imagesy($bild) - 1];
        foreach ([[intdiv($r, 2), 0], [intdiv($r, 2), $u], [0, intdiv($u, 2)], [$r, intdiv($u, 2)]] as [$x, $y]) {
            if (imagecolorsforindex($bild, imagecolorat($bild, $x, $y))['alpha'] > 20) {
                return true;
            }
        }
        return false;
    }

    /** Profilbild der Person als rundes PNG (Outlook kennt kein border-radius), oder null. */
    private static function foto(PDO $pdo, int $orgId, int $benutzerId): ?string
    {
        $geladen = Profilbild::laden($pdo, $orgId, $benutzerId);
        if ($geladen === null) {
            return null;
        }
        [$daten, $mime] = $geladen;
        $schluessel = 'foto-' . md5($daten);
        if (array_key_exists($schluessel, self::$bilddateien)) {
            return self::$bilddateien[$schluessel];
        }
        $quelle = function_exists('imagecreatefromstring') ? @imagecreatefromstring($daten) : false;
        if ($quelle === false) {
            // Ohne GD: das Original mitschicken, sofern Mailprogramme das Format kennen.
            return self::$bilddateien[$schluessel] = $mime === 'image/webp' ? null : self::tempDatei($daten, $mime === 'image/png' ? 'png' : 'jpg');
        }
        $kante = 240;
        $seite = min(imagesx($quelle), imagesy($quelle));
        $rund = imagecreatetruecolor($kante, $kante);
        imagealphablending($rund, false);
        imagesavealpha($rund, true);
        imagecopyresampled($rund, $quelle, 0, 0, intdiv(imagesx($quelle) - $seite, 2), intdiv(imagesy($quelle) - $seite, 2), $kante, $kante, $seite, $seite);
        $r = $kante / 2;
        for ($y = 0; $y < $kante; $y++) {
            for ($x = 0; $x < $kante; $x++) {
                // Anteil des Pixels innerhalb des Kreises (weicher Rand)
                $innen = max(0.0, min(1.0, $r - hypot($x + 0.5 - $r, $y + 0.5 - $r)));
                if ($innen < 1.0) {
                    $f = imagecolorat($rund, $x, $y);
                    imagesetpixel($rund, $x, $y, imagecolorallocatealpha($rund, ($f >> 16) & 255, ($f >> 8) & 255, $f & 255, (int)round(127 * (1 - $innen))));
                }
            }
        }
        return self::$bilddateien[$schluessel] = self::alsPng($rund);
    }

    private static function alsPng(GdImage $bild): ?string
    {
        imagesavealpha($bild, true);
        ob_start();
        $ok = imagepng($bild);
        $daten = (string)ob_get_clean();
        return $ok ? self::tempDatei($daten, 'png') : null;
    }

    /**
     * Datei zum Einbetten in die Mail; wird am Ende der Anfrage gelöscht. Manche Webspaces sperren das
     * System-Temp-Verzeichnis, dann unter daten/ (von außen nicht erreichbar).
     */
    private static function tempDatei(string $daten, string $endung): ?string
    {
        $name = '/kbs-bild-' . bin2hex(random_bytes(8)) . '.' . $endung;
        foreach ([sys_get_temp_dir(), KBS_WURZEL . '/daten/tmp'] as $ordner) {
            if (!is_dir($ordner)) {
                @mkdir($ordner, 0775, true);
            }
            $pfad = $ordner . $name;
            if (@file_put_contents($pfad, $daten) !== false) {
                register_shutdown_function(static function () use ($pfad): void {
                    @unlink($pfad);
                });
                return $pfad;
            }
        }
        error_log('[KBS] Bild für die Mail ließ sich nicht zwischenspeichern.');
        return null;
    }
}
