<?php
declare(strict_types=1);

/**
 * Mails rund um die Kündigung im Design der Suite (Aufbau für Mail::senden). $k ist eine Kündigung wie aus
 * Kuendigung::nachId(), also mit entschlüsselten Personenangaben.
 */
final class KuendigungMail
{
    /** An den Administrator: die Kündigung ist eingegangen, mit Vertragsende und dem weiteren Ablauf. */
    public static function bestaetigung(array $k, bool $gesperrt = false): array
    {
        $ende = Kuendigung::datumText($k['vertragsende']);
        $link = 'per E-Mail einen Link, über den Sie Ihre Daten als ZIP-Datei herunterladen können; er gilt 30 Tage. '
            . 'Danach werden die Daten Ihrer Organisation gelöscht.';
        return self::anKunde($k, 'Ihre Kündigung der KI Business Suite zum ' . $ende,
            ($k['erfasst_durch'] === 'betreiber' ? 'wir haben die Kündigung Ihrer Organisation „' . $k['org_name'] . '“ erfasst.'
                : 'hiermit bestätigen wir die Kündigung Ihrer Organisation „' . $k['org_name'] . '“.')
                . ($gesperrt
                    ? ' Der Vertrag endet am ' . $ende . '. Ihre Organisation ist gesperrt; eine Anmeldung ist nicht möglich.'
                        . "\n\nNach dem Vertragsende erhalten Sie " . $link
                    : ' Der Vertrag endet am ' . $ende . '; bis einschließlich dieses Tages können Sie die KI Business Suite wie gewohnt nutzen.'
                        . "\n\nNach dem Vertragsende wird die Anmeldung gesperrt. Sie erhalten dann " . $link)
                . (($wechsel = self::wechselEntfallen($k)) !== '' ? "\n\n" . $wechsel : ''),
            $gesperrt ? 'Bei Fragen erreichen Sie uns unter ' . Freigabe::empfaenger() . '.'
                : 'Möchten Sie doch weitermachen? Ein Administrator kann die Kündigung bis einschließlich ' . $ende
                    . ' unter Einstellungen → „Apps & Kosten“ zurücknehmen. Bei Fragen erreichen Sie uns unter ' . Freigabe::empfaenger() . '.');
    }

    /**
     * Satz zum vorgemerkten Wechsel der Zahlungsweise, der mit der Kündigung $k entfallen ist (wechsel_entfallen,
     * wechsel_entfallen_ab); '' ohne. Steht in Kündigungsbestätigung, Rücknahme-Mail und Rückmeldung der Rücknahme.
     */
    public static function wechselEntfallen(array $k): string
    {
        $neu = (string)($k['wechsel_entfallen'] ?? '');
        $ab = (string)($k['wechsel_entfallen_ab'] ?? '');
        if (!isset(Apps::ZAHLUNGSWEISEN[$neu]) || $ab === '') {
            return '';
        }
        return 'Der vorgemerkte Wechsel auf ' . ($neu === 'jaehrlich' ? 'jährliche' : 'monatliche') . ' Zahlungsweise zum ' . Kuendigung::datumText($ab)
            . ' ist mit der Kündigung entfallen; bitte bei Bedarf neu vormerken.';
    }

    /**
     * An den Administrator: die Kündigung ist zurückgenommen – vor dem Vertragsende oder vom Betreiber danach
     * („Löschung stoppen“, Zeile dann mit export_am: Export und Link gelöscht). $gesperrt: die Organisation bleibt gesperrt.
     */
    public static function ruecknahme(array $k, bool $gesperrt = false): array
    {
        $gestoppt = $k['export_am'] !== null || ($k['downloads'] ?? null) !== null;
        $exportWeg = 'Der Datenexport wurde gelöscht, der Download-Link aus unserer früheren E-Mail gilt nicht mehr.';
        if ($gesperrt) {
            $zustand = "\n\nIhre Organisation bleibt gesperrt; eine Anmeldung ist nicht möglich." . ($gestoppt ? ' ' . $exportWeg : '');
        } else {
            $zustand = $gestoppt ? "\n\nIhre Organisation ist wieder freigeschaltet: Sie und alle Benutzer Ihrer Organisation können sich wieder anmelden. " . $exportWeg : '';
        }
        return self::anKunde($k, 'Ihre Kündigung der KI Business Suite wurde zurückgenommen',
            'die Kündigung Ihrer Organisation „' . $k['org_name'] . '“ zum ' . Kuendigung::datumText($k['vertragsende'])
                . ' wurde zurückgenommen. Ihr Vertrag läuft unverändert weiter; Ihre Daten bleiben erhalten.' . $zustand
                . (($wechsel = self::wechselEntfallen($k)) !== '' ? "\n\n" . $wechsel : ''),
            'Haben Sie die Rücknahme nicht veranlasst? Dann wenden Sie sich bitte an ' . Freigabe::empfaenger() . '.');
    }

    /** An einen Administrator ($k['admin_name'] = Empfänger): Die Daten der Organisation sind gelöscht. */
    public static function geloescht(array $k): array
    {
        $m = self::anKunde($k, 'Ihre Daten in der KI Business Suite wurden gelöscht',
            'nach dem Ende Ihres Vertrags haben wir die Organisation „' . $k['org_name'] . '“ mit allen Benutzern, Daten und Dateien '
                . 'aus der KI Business Suite gelöscht, ebenso den Datenexport. Eine Anmeldung oder ein Download ist nicht mehr möglich.',
            'Für Ihre gesetzlichen Aufbewahrungspflichten nutzen Sie bitte die heruntergeladene ZIP-Datei. '
                . 'Bei Fragen erreichen Sie uns unter ' . Freigabe::empfaenger() . '. Vielen Dank, dass Sie die KI Business Suite genutzt haben.');
        $m['angaben'][] = ['Gelöscht am', self::zeitText($k['geloescht_am'])];
        return $m;
    }

    /** An den Betreiber: Die Organisation ist gelöscht (Protokoll). $ohneKunde: keine Bestätigung an den Kunden möglich. */
    public static function geloeschtBetreiber(array $k, bool $ohneKunde = false): array
    {
        return self::anBetreiber('Organisation gelöscht: ' . $k['org_name'],
            'die Organisation „' . $k['org_name'] . '“ ist mit allen Daten, Dateien und dem Datenexport gelöscht. '
                . 'Der Eintrag im Löschprotokoll bleibt ' . Kuendigung::PROTOKOLL_JAHRE . ' Jahre erhalten.'
                . ($ohneKunde ? ' Eine Bestätigung an den Kunden war nicht möglich: Es ist kein Administrator mit E-Mail-Adresse bekannt.' : ''),
            self::protokollAngaben($k));
    }

    /** An den Betreiber: Die Löschung ist fällig (wöchentlich, bis gelöscht oder gestoppt ist). */
    public static function loeschungFaellig(array $k, int $jetzt): array
    {
        $bestaetigen = Kuendigung::bestaetigungen($k);
        return self::anBetreiber('Löschung fällig: ' . $k['org_name'],
            'die Daten der Organisation „' . $k['org_name'] . '“ (' . $k['kennung'] . ') können gelöscht werden: Der Vertrag endete am '
                . Kuendigung::datumText($k['vertragsende']) . ', der Export liegt geprüft vor und der Download-Link ist abgelaufen. '
                . 'Bitte in der Plattform-Verwaltung unter „Anstehende Löschungen“ „Endgültig löschen“ wählen (mit Eingabe der Organisations-ID) '
                . '– oder den Link verlängern bzw. die Löschung stoppen. Diese Erinnerung kommt wöchentlich, bis das erledigt ist.'
                . ($bestaetigen !== [] ? "\n\nVor dem Löschen ausdrücklich zu bestätigen: " . implode(' ', $bestaetigen) : ''),
            self::protokollAngaben($k));
    }

    /**
     * An einen Administrator ($k['admin_name'] = Name des Empfängers): Der Vertrag ist beendet, die Daten liegen über
     * $url bereit (Link mit Schlüssel, gültig bis link_bis).
     */
    public static function link(array $k, string $url): array
    {
        $bis = date('d.m.Y', strtotime((string)$k['link_bis']));
        $m = self::anKunde($k, 'Ihre Daten aus der KI Business Suite zum Herunterladen',
            'der Vertrag Ihrer Organisation „' . $k['org_name'] . '“ über die KI Business Suite endete am '
                . Kuendigung::datumText($k['vertragsende']) . '; die Anmeldung ist seitdem gesperrt.'
                . "\n\nIhre Daten stehen jetzt als ZIP-Datei zum Herunterladen bereit: alle Tabellen als SQL und CSV (für Excel), "
                . 'Ihre Rechnungen als PDF und alle hochgeladenen Dateien. Der Link gilt bis einschließlich ' . $bis . '. '
                . 'Zum Herunterladen melden Sie sich auf der Seite mit Ihrem Benutzernamen und Passwort als Administrator an.'
                . (str_starts_with((string)$k['export_fehler'], 'Fehlende Dateien: ')
                    ? "\n\nEinige hochgeladene Dateien ließen sich nicht exportieren; welche, steht in der Datei LIESMICH.txt im ZIP." : ''),
            'Nach Ablauf des Links werden die Daten Ihrer Organisation gelöscht. Bitte laden Sie die Datei rechtzeitig herunter '
                . 'und bewahren Sie sie sicher auf – für Ihre gesetzlichen Aufbewahrungspflichten sind Sie selbst verantwortlich. '
                . 'Bei Fragen erreichen Sie uns unter ' . Freigabe::empfaenger() . '.');
        $m['knopf'] = ['text' => 'Daten herunterladen', 'url' => $url];
        return $m;
    }

    /** An einen Administrator ($k['admin_name']): Erinnerung ERINNERUNG_TAGE vor Ablauf des Links, mit demselben Link. */
    public static function erinnerung(array $k, string $url): array
    {
        $bis = date('d.m.Y', strtotime((string)$k['link_bis']));
        $m = self::anKunde($k, 'Erinnerung: Ihr Download-Link läuft am ' . $bis . ' ab',
            'der Link zum Herunterladen der Daten Ihrer Organisation „' . $k['org_name'] . '“ gilt nur noch bis einschließlich '
                . $bis . '. Danach werden die Daten gelöscht und lassen sich nicht mehr herunterladen.'
                . "\n\nZum Herunterladen melden Sie sich auf der Seite mit Ihrem Benutzernamen und Passwort als Administrator an. "
                . 'Haben Sie die Datei bereits heruntergeladen und sicher abgelegt, ist nichts weiter zu tun.',
            'Haben Sie Ihr Passwort vergessen? Über „Passwort ändern?“ auf der Download-Seite bekommen Sie ein neues. '
                . 'Bei Fragen erreichen Sie uns unter ' . Freigabe::empfaenger() . '.');
        $m['knopf'] = ['text' => 'Daten herunterladen', 'url' => $url];
        return $m;
    }

    /** An einen Administrator ($k['admin_name']): Die Daten wurden heruntergeladen – von $wer zum Zeitpunkt $zeit. */
    public static function download(array $k, string $wer, int $zeit): array
    {
        $m = self::anKunde($k, 'Ihre Daten aus der KI Business Suite wurden heruntergeladen',
            'die Daten Ihrer Organisation „' . $k['org_name'] . '“ wurden am ' . date('d.m.Y', $zeit) . ' um ' . date('H:i', $zeit)
                . ' Uhr heruntergeladen, angemeldet als ' . $wer . '. Diese Nachricht bekommen alle Administratoren Ihrer Organisation bei jedem Download.',
            'Waren Sie das nicht oder wissen Sie nicht, wer die Daten heruntergeladen hat? Dann wenden Sie sich bitte sofort an '
                . Freigabe::empfaenger() . '.');
        $m['angaben'][] = ['Link gültig bis', date('d.m.Y', strtotime((string)$k['link_bis']))];
        return $m;
    }

    /** An den Betreiber: Der Kunde hat seine Daten zum ersten Mal heruntergeladen. */
    public static function ersterDownload(array $k, string $wer, int $zeit): array
    {
        $angaben = self::betreiberAngaben($k);
        $angaben[] = ['Erster Download', date('d.m.Y, H:i', $zeit) . ' Uhr durch ' . $wer];
        $angaben[] = ['Link gültig bis', date('d.m.Y', strtotime((string)$k['link_bis']))];
        return self::anBetreiber('Erster Download der Daten: ' . $k['org_name'],
            'die Organisation „' . $k['org_name'] . '“ hat ihren Datenexport zum ersten Mal heruntergeladen. '
                . 'Gelöscht werden kann sie, sobald der Link abgelaufen ist und mindestens 30 Tage seit dem Vertragsende vergangen sind.',
            $angaben);
    }

    /** An den Betreiber: Export liegt vor. $zustellung beschreibt, ob und an wen der Link ging. */
    public static function exportFertig(array $k, string $zustellung): array
    {
        $fehlend = str_starts_with((string)$k['export_fehler'], 'Fehlende Dateien: ')
            ? substr((string)$k['export_fehler'], strlen('Fehlende Dateien: ')) : '';
        $angaben = self::betreiberAngaben($k);
        $angaben[] = ['Export', date('d.m.Y, H:i', strtotime((string)$k['export_am'])) . ' Uhr, geprüft'];
        $angaben[] = ['Prüfsumme (SHA-256)', (string)$k['export_sha256']];
        $angaben[] = ['Link gültig bis', date('d.m.Y', strtotime((string)$k['link_bis']))];
        if ($fehlend !== '') {
            $angaben[] = ['Fehlende Dateien', $fehlend];
        }
        return self::anBetreiber('Export fertig, Vertrag beendet: ' . $k['org_name'],
            'der Vertrag der Organisation „' . $k['org_name'] . '“ ist zum ' . Kuendigung::datumText($k['vertragsende'])
                . ' beendet, die Anmeldung gesperrt. Der Datenexport liegt geprüft und verschlüsselt bereit. ' . $zustellung
                . ($fehlend !== '' ? "\n\nACHTUNG: Einige verzeichnete Dateien ließen sich nicht lesen und fehlen im Export (siehe Angaben). "
                    . 'Vor der Löschung ist das ausdrücklich zu bestätigen.' : ''),
            $angaben);
    }

    /** An den Betreiber: Der Export ist gescheitert; die Organisation ist trotzdem gesperrt, der nächste Lauf versucht es erneut. */
    public static function exportGescheitert(array $k, string $fehler): array
    {
        $angaben = self::betreiberAngaben($k);
        $angaben[] = ['Fehler', $fehler];
        return self::anBetreiber('Export gescheitert: ' . $k['org_name'],
            'der Datenexport der Organisation „' . $k['org_name'] . '“ nach dem Vertragsende ('
                . Kuendigung::datumText($k['vertragsende']) . ') ist gescheitert. Die Anmeldung ist trotzdem gesperrt; '
                . 'der Kunde hat noch keinen Download-Link bekommen, und löschen lässt sich die Organisation erst mit geprüftem Export. '
                . 'Der nächste tägliche Lauf versucht den Export erneut. Details stehen auch in daten/fehler.log.',
            $angaben);
    }

    /** An den Betreiber. $anlass: „kuendigung“, „ruecknahme“ oder „gestoppt“ (Löschung nach dem Vertragsende gestoppt). */
    public static function betreiber(string $anlass, array $k, string $hinweis = ''): array
    {
        $ende = Kuendigung::datumText($k['vertragsende']);
        [$betreff, $text] = match ($anlass) {
            'kuendigung' => ['Kündigung zum ' . $ende . ': ' . $k['org_name'],
                'die Organisation „' . $k['org_name'] . '“ hat ihren Vertrag über die KI Business Suite zum ' . $ende . ' gekündigt'
                    . ($k['erfasst_durch'] === 'betreiber' ? ' (in der Plattform-Verwaltung erfasst).' : ' (in der Suite durch den Administrator).')],
            'ruecknahme' => ['Kündigung zurückgenommen: ' . $k['org_name'],
                'die Kündigung der Organisation „' . $k['org_name'] . '“ zum ' . $ende . ' wurde zurückgenommen. Der Vertrag läuft weiter.'],
            'gestoppt' => [((int)$k['vorher_gesperrt'] === 1 ? 'Löschung gestoppt, bleibt gesperrt: ' : 'Löschung gestoppt, wieder freigeschaltet: ') . $k['org_name'],
                'die Löschung der Organisation „' . $k['org_name'] . '“ wurde gestoppt (Vertragsende war der ' . $ende . '). '
                    . ((int)$k['vorher_gesperrt'] === 1 ? 'Die Organisation bleibt gesperrt' : 'Die Organisation ist wieder freigeschaltet')
                    . ', der Vertrag läuft weiter; Export und Download-Link sind gelöscht.'],
            default => throw new InvalidArgumentException('Unbekannter Anlass: ' . $anlass),
        };
        return self::anBetreiber($betreff, $text . ($hinweis !== '' ? "\n\n" . $hinweis : ''), self::betreiberAngaben($k));
    }

    private static function betreiberAngaben(array $k): array
    {
        $angaben = self::angaben($k);
        $angaben[] = ['Administrator', $k['admin_email'] === '' ? 'kein aktiver Administrator hinterlegt' : $k['admin_name'] . ' <' . $k['admin_email'] . '>'];
        $angaben[] = ['Monatlicher Preis', Apps::preisText((int)$k['preis_cent']) . ' netto'];
        $angaben[] = ['Zahlungsweise', Apps::ZAHLUNGSWEISEN[$k['zahlungsweise']]];
        if ((string)$k['begruendung'] !== '') {
            $angaben[] = ['Begründung zum Vertragsende', (string)$k['begruendung']];
        }
        return $angaben;
    }

    /** Angaben des Löschprotokolls (Spec § 8) für die Betreiber-Mails. */
    private static function protokollAngaben(array $k): array
    {
        $angaben = self::betreiberAngaben($k);
        $downloads = json_decode((string)$k['downloads'], true);
        $downloads = is_array($downloads) ? $downloads : [];
        $angaben[] = ['Gekündigt am', self::zeitText($k['gekuendigt_am'])];
        $angaben[] = ['Export', $k['export_am'] === null ? '–' : self::zeitText($k['export_am'])];
        $angaben[] = ['Prüfsumme (SHA-256)', (string)($k['export_sha256'] ?? '–')];
        if (str_starts_with((string)$k['export_fehler'], Kuendigung::FEHLENDE_DATEIEN)) {
            $angaben[] = ['Fehlende Dateien', substr((string)$k['export_fehler'], strlen(Kuendigung::FEHLENDE_DATEIEN))];
        }
        $angaben[] = ['Link zugestellt', $k['link_gesendet_am'] === null ? 'nie' : self::zeitText($k['link_gesendet_am'])];
        $angaben[] = ['Downloads', $downloads === [] ? 'keine' : implode(', ', array_map(self::zeitText(...), $downloads))];
        if ($k['geloescht_am'] !== null) {
            $angaben[] = ['Freigabe', self::zeitText($k['freigegeben_am'])];
            $angaben[] = ['Gelöscht am', self::zeitText($k['geloescht_am'])];
        }
        return $angaben;
    }

    private static function zeitText(?string $zeit): string
    {
        return $zeit === null ? '–' : date('d.m.Y, H:i', strtotime($zeit)) . ' Uhr';
    }

    private static function anBetreiber(string $betreff, string $text, array $angaben): array
    {
        return [
            'betreff' => $betreff,
            'anrede' => 'Guten Tag,',
            'text' => $text,
            'angaben' => $angaben,
            'knopf' => ['text' => 'Zur Plattform-Verwaltung', 'url' => absoluteUrl('plattform/index.php')],
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }

    private static function anKunde(array $k, string $betreff, string $text, string $nachsatz): array
    {
        return [
            'betreff' => $betreff,
            'anrede' => 'Guten Tag ' . $k['admin_name'] . ',',
            'text' => $text,
            'angaben' => self::angaben($k),
            'nachsatz' => $nachsatz,
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }

    private static function angaben(array $k): array
    {
        return [
            ['Organisation', $k['org_name']],
            ['Organisations-ID', (string)$k['kennung']],
            ['Gekündigte Pakete', implode(', ', array_map(Apps::paketText(...), Apps::pakete($k['pakete'])))],
            ['Eingang der Kündigung', Kuendigung::datumText($k['eingang'])],
            ['Vertragsende', Kuendigung::datumText($k['vertragsende'])],
        ];
    }
}
