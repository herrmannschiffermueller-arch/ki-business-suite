<?php
declare(strict_types=1);

/** Organisationen (Mandanten): Registrierung, Stammdaten, Thema, FIBU-Modus. */
final class Organisationen
{
    public const RECHTSFORMEN = ['Einzelunternehmen', 'Freiberufler', 'GbR', 'GmbH', 'UG (haftungsbeschränkt)', 'GmbH & Co. KG',
        'KG', 'OHG', 'AG', 'PartG', 'e. V.', 'eG', 'Stiftung', 'Sonstige'];

    /** Feld => [Bezeichnung, Höchstlänge, Pflicht] */
    public const FELDER = [
        'name' => ['Name der Organisation', 150, true],
        'rechtsform' => ['Rechtsform', 60, false],
        'branche' => ['Branche', 100, false],
        'strasse' => ['Straße und Hausnummer', 150, true],
        'plz' => ['PLZ', 10, true],
        'ort' => ['Ort', 100, true],
        'land' => ['Land', 60, false],
        'telefon' => ['Telefon', 40, false],
        'email' => ['E-Mail', 190, true],
        'website' => ['Website', 190, false],
        'ust_id' => ['USt-IdNr.', 20, false],
        'steuernummer' => ['Steuernummer', 30, false],
        'finanzamt' => ['Finanzamt', 100, false],
        'steuerberater' => ['Steuerberater', 150, false],
        'handelsregister' => ['Handelsregister', 100, false],
        'geschaeftsfuehrung' => ['Geschäftsführung / Vorstand', 150, false],
        'bank' => ['Bank', 100, false],
        'iban' => ['IBAN', 34, false],
        'bic' => ['BIC', 11, false],
    ];

    /** Bezeichnung des Registerfelds: eingetragene Vereine stehen im Vereinsregister (live: assets/js/registrierung.js). */
    public static function registerBezeichnung(string $rechtsform): string
    {
        return $rechtsform === Apps::VEREIN_RECHTSFORM ? 'Vereinsregister' : self::FELDER['handelsregister'][0];
    }

    public function __construct(private PDO $pdo)
    {
    }

    /** Neue, noch nicht vergebene Organisations-ID im Format KBS-123456 (zufällig, nicht fortlaufend). */
    public static function kennungErzeugen(PDO $pdo): string
    {
        $pruefen = $pdo->prepare('SELECT COUNT(*) FROM kbs_organisationen WHERE kennung = ?');
        for ($versuch = 0; $versuch < 50; $versuch++) {
            $kennung = 'KBS-' . str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $pruefen->execute([$kennung]);
            if ((int)$pruefen->fetchColumn() === 0) {
                return $kennung;
            }
        }
        throw new RuntimeException('Es ließ sich keine freie Organisations-ID finden.');
    }

    /** Eingabe einer Organisations-ID vereinheitlichen („kbs 123456“, „123456“ → „KBS-123456“); ungültig → ''. */
    public static function kennungNormalisieren(string $eingabe): string
    {
        $k = strtoupper(preg_replace('/[\s_]+/', '', $eingabe) ?? '');
        if (preg_match('/^(?:KBS-?)?(\d{6})$/', $k, $m)) {
            return 'KBS-' . $m[1];
        }
        return '';
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Prüft und bereinigt Stammdaten und Thema. Gibt die Werte für die Datenbank zurück. $brancheBisher ist die schon
     * gespeicherte Branche: ein früher frei eingetragener Wert darf so bleiben.
     * @throws EingabeFehler
     */
    public static function pruefen(array $eingabe, string $brancheBisher = ''): array
    {
        $werte = [];
        foreach (self::FELDER as $feld => [$bezeichnung, $max, $pflicht]) {
            $w = trim((string)($eingabe[$feld] ?? ''));
            if ($pflicht && $w === '') {
                throw new EingabeFehler("Bitte „{$bezeichnung}“ ausfüllen.");
            }
            if (mb_strlen($w) > $max) {
                throw new EingabeFehler("„{$bezeichnung}“ darf höchstens {$max} Zeichen lang sein.");
            }
            $werte[$feld] = $w;
        }
        if ($werte['land'] === '') {
            $werte['land'] = 'Deutschland';
        }
        if ($werte['rechtsform'] !== '' && !in_array($werte['rechtsform'], self::RECHTSFORMEN, true)) {
            throw new EingabeFehler('Bitte eine Rechtsform aus der Liste wählen.');
        }
        if ($werte['branche'] !== '' && $werte['branche'] !== $brancheBisher && !in_array($werte['branche'], Branchen::werte(), true)) {
            throw new EingabeFehler('Bitte eine Branche aus der Liste wählen.');
        }
        if (!filter_var($werte['email'], FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Die E-Mail-Adresse der Organisation ist ungültig.');
        }
        if ($werte['website'] !== '' && !preg_match('#^https?://#i', $werte['website'])) {
            $werte['website'] = 'https://' . $werte['website'];
        }
        if ($werte['website'] !== '' && !filter_var($werte['website'], FILTER_VALIDATE_URL)) {
            throw new EingabeFehler('Die Website-Adresse ist ungültig.');
        }
        $werte['iban'] = strtoupper(str_replace(' ', '', $werte['iban']));
        if ($werte['iban'] !== '' && !self::ibanGueltig($werte['iban'])) {
            throw new EingabeFehler('Die IBAN ist ungültig (Prüfsumme stimmt nicht).');
        }
        $werte['bic'] = strtoupper(str_replace(' ', '', $werte['bic']));
        if ($werte['bic'] !== '' && !preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $werte['bic'])) {
            throw new EingabeFehler('Die BIC ist ungültig.');
        }
        $werte['ust_id'] = strtoupper(str_replace(' ', '', $werte['ust_id']));
        if ($werte['ust_id'] !== '' && !preg_match('/^[A-Z]{2}[A-Z0-9]{2,13}$/', $werte['ust_id'])) {
            throw new EingabeFehler('Die USt-IdNr. ist ungültig (Beispiel: DE123456789).');
        }
        $werte['kleinunternehmer'] = !empty($eingabe['kleinunternehmer']) ? 1 : 0;

        $thema = (string)($eingabe['thema'] ?? 'hanse');
        if (!isset(Themen::THEMEN[$thema])) {
            throw new EingabeFehler('Bitte ein Farbthema wählen.');
        }
        $werte['thema'] = $thema;
        $werte['thema_primaer'] = null;
        $werte['thema_akzent'] = null;
        if ($thema === 'logo') {
            $p = strtolower(trim((string)($eingabe['thema_primaer'] ?? '')));
            $a = strtolower(trim((string)($eingabe['thema_akzent'] ?? '')));
            if (!Themen::istHex($p) || !Themen::istHex($a)) {
                throw new EingabeFehler('Für das Thema „Aus dem Logo“ bitte ein Logo hochladen, damit die Farben ermittelt werden können.');
            }
            $werte['thema_primaer'] = $p;
            $werte['thema_akzent'] = $a;
        }
        return $werte;
    }

    public static function ibanGueltig(string $iban): bool
    {
        if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $iban)) {
            return false;
        }
        $umgestellt = substr($iban, 4) . substr($iban, 0, 4);
        $ziffern = '';
        foreach (str_split($umgestellt) as $z) {
            $ziffern .= ctype_alpha($z) ? (string)(ord($z) - 55) : $z;
        }
        $rest = 0;
        foreach (str_split($ziffern, 7) as $teil) {
            $rest = (int)(($rest . $teil)) % 97;
        }
        return $rest === 1;
    }

    /**
     * Registriert eine Organisation samt Administrator in einer Transaktion.
     * Mit $freigabeNoetig wartet sie auf die Freigabe (Selbstregistrierung, siehe Freigabe).
     * @return array{0:int,1:int} [org_id, benutzer_id]
     */
    public function registrieren(array $eingabe, array $admin, ?string $logoDatei = null, bool $freigabeNoetig = false): array
    {
        $werte = self::pruefen($eingabe);
        $fibu = (string)($eingabe['fibu_modus'] ?? '');
        $werte['fibu_modus'] = in_array($fibu, ['euer', 'doppik'], true) ? $fibu : null;
        $werte['kontenrahmen'] = Kontenrahmen::pruefen($eingabe['kontenrahmen'] ?? null) ?? Kontenrahmen::STANDARD;
        Benutzer::pruefeNeu($admin);

        $this->pdo->beginTransaction();
        try {
            $werte['logo_datei'] = $logoDatei;
            $werte['freigabe_status'] = $freigabeNoetig ? 'wartend' : 'freigegeben';
            $werte['kennung'] = self::kennungErzeugen($this->pdo);
            // Erst mit leeren Stammdaten anlegen (der Datenschlüssel braucht die Kennung), dann verschlüsselt eintragen.
            $leer = array_merge($werte, array_fill_keys(Tresor::SPALTEN['kbs_organisationen'], ''));
            $spalten = array_keys($leer);
            $sql = 'INSERT INTO kbs_organisationen (' . implode(', ', $spalten) . ') VALUES (' . implode(', ', array_fill(0, count($spalten), '?')) . ')';
            $this->pdo->prepare($sql)->execute(array_values($leer));
            $orgId = (int)$this->pdo->lastInsertId();
            $this->stammdatenSchreiben($orgId, $werte);
            $benutzerId = (new Benutzer($this->pdo, $orgId))->anlegen($admin, 'admin');
            if ($werte['fibu_modus'] !== null) {
                Fibu::einrichten($this->pdo, $orgId, $werte['fibu_modus'], $werte['kontenrahmen']);
            }
            $this->pdo->commit();
            return [$orgId, $benutzerId];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function aendern(int $orgId, array $eingabe): void
    {
        $this->stammdatenSchreiben($orgId, self::pruefen($eingabe, trim((string)($this->nachId($orgId)['branche'] ?? ''))));
    }

    private function stammdatenSchreiben(int $orgId, array $werte): void
    {
        $werte = Tresor::werteZu($orgId, 'kbs_organisationen', array_intersect_key($werte, array_flip([...array_keys(self::FELDER),
            'kleinunternehmer', 'thema', 'thema_primaer', 'thema_akzent'])));
        $setze = implode(', ', array_map(fn($s) => "`$s` = ?", array_keys($werte)));
        $this->pdo->prepare("UPDATE kbs_organisationen SET $setze WHERE id = ?")->execute([...array_values($werte), $orgId]);
    }

    /**
     * Angaben für die Mail-Vorlage (GeschaeftsMail). Der Vertraulichkeitshinweis wird nur gespeichert, wenn er vom
     * Standardtext abweicht (NULL = Standard, '' = bewusst keiner).
     */
    public function mailDesignSpeichern(int $orgId, array $d): void
    {
        $unterzeile = trim((string)preg_replace('/\s+/u', ' ', (string)($d['mail_unterzeile'] ?? '')));
        if (mb_strlen($unterzeile) > 120) {
            throw new EingabeFehler('Die Unterzeile darf höchstens 120 Zeichen haben.');
        }
        $hinweis = trim(str_replace("\r\n", "\n", (string)($d['mail_hinweis'] ?? '')));
        if (mb_strlen($hinweis) > 4000) {
            throw new EingabeFehler('Der Vertraulichkeitshinweis darf höchstens 4000 Zeichen haben.');
        }
        $datenschutz = GeschaeftsMail::linkPruefen((string)($d['datenschutz_url'] ?? ''), 'Datenschutz-Adresse');
        $termin = GeschaeftsMail::linkPruefen((string)($d['termin_url'] ?? ''), 'Terminlink');
        $webZusatz = GeschaeftsMail::linkPruefen((string)($d['mail_web_zusatz'] ?? ''), 'Web-Adresse in der Signatur');
        $this->pdo->prepare('UPDATE kbs_organisationen SET mail_unterzeile = ?, mail_hinweis = ?, datenschutz_url = ?, termin_url = ?, mail_web_zusatz = ? WHERE id = ?')
            ->execute([$unterzeile ?: null, $hinweis === GeschaeftsMail::HINWEIS_STANDARD ? null : $hinweis, $datenschutz ?: null, $termin ?: null, $webZusatz ?: null, $orgId]);
    }

    /** Dürfen Mitglieder Verträge ohne Freigabe eines Administrators archivieren? */
    public function vertraegeArchivSetzen(int $orgId, bool $mitglieder): void
    {
        $this->pdo->prepare('UPDATE kbs_organisationen SET vertraege_archiv_mitglieder = ? WHERE id = ?')->execute([(int)$mitglieder, $orgId]);
    }

    public function setzeLogo(int $orgId, ?string $datei): void
    {
        $this->pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([$datei, $orgId]);
    }
}
