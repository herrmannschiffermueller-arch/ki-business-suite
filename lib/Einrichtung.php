<?php
declare(strict_types=1);

/**
 * Einrichtungsassistent: Schritte, Erledigt-Logik und Stand je Organisation. Ein Schritt ist erledigt, wenn die Angabe
 * vorhanden ist (egal, wo sie eingetragen wurde) oder wenn er mit „Brauche ich nicht“ abgehakt wurde.
 */
final class Einrichtung
{
    public const SCHRITTE = ['organisation' => 'Organisation', 'design' => 'Erscheinungsbild', 'fibu' => 'Buchführung',
        'email' => 'E-Mail', 'kalender' => 'Kalender', 'ki' => 'KI-Zugang'];
    /** Schritte, die es nur mit freigeschalteter App gibt (Schritt => App). Der KI-Assistent ist immer freigeschaltet. */
    private const NUR_MIT_APP = ['fibu' => 'fibu'];

    /** Die Felder, die ein Schritt an den Stammdaten ändern darf. */
    public const FELDER = ['organisation' => ['strasse', 'plz', 'ort', 'steuernummer', 'ust_id', 'iban'],
        'design' => ['thema', 'thema_primaer', 'thema_akzent']];

    /** Anbieter im Schritt „KI-Zugang“ (Kennung aus KiAnbieter => kurzer Name); der eigene Server nur in den Einstellungen. */
    public const KI_ANBIETER = ['bedrock' => 'Amazon Bedrock', 'mistral' => 'Mistral', 'anthropic' => 'Claude', 'openai' => 'GPT'];

    /** Vorausgewählte Bedrock-Modelle (Modell-IDs). */
    public const KI_VORAUSWAHL = [];

    public const NICHT_GETESTET = 'Nicht getestet, weil der Test zu lange gedauert hat.';
    private const FRIST_JE_MODELL = 20;
    private const FRIST_GESAMT = 90;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    private function org(): array
    {
        return (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new RuntimeException('Organisation fehlt.');
    }

    /** @return array<string,array{name:string,erledigt:bool}> nur Schritte freigeschalteter Apps */
    public function schritte(): array
    {
        $org = $this->org();
        $ohne = $this->abgehakt($org);
        $schritte = [];
        foreach (self::SCHRITTE as $kennung => $name) {
            if (isset(self::NUR_MIT_APP[$kennung]) && !Apps::an($org, self::NUR_MIT_APP[$kennung])) {
                continue;
            }
            $schritte[$kennung] = ['name' => $name, 'erledigt' => in_array($kennung, $ohne, true) || $this->vorhanden($kennung, $org)];
        }
        return $schritte;
    }

    /** Der erste offene Schritt, mit $nach der erste offene dahinter; null, wenn keiner mehr offen ist. */
    public function offen(?string $nach = null): ?string
    {
        $schritte = $this->schritte();
        if ($nach !== null) {
            $reihe = array_keys(self::SCHRITTE);
            $ab = array_search($nach, $reihe, true);
            $schritte = array_intersect_key($schritte, array_flip(array_slice($reihe, $ab === false ? 0 : $ab + 1)));
        }
        foreach ($schritte as $kennung => $s) {
            if (!$s['erledigt']) {
                return $kennung;
            }
        }
        return null;
    }

    /** Der gewünschte Schritt, wenn es ihn für diese Organisation gibt, sonst der erste offene. */
    public function waehlen(?string $wunsch): ?string
    {
        return $wunsch !== null && isset($this->schritte()[$wunsch]) ? $wunsch : $this->offen();
    }

    /** „Brauche ich nicht“. Die Angaben der Organisation lassen sich nicht wegklicken. */
    public function ohne(string $schritt): void
    {
        if ($schritt === 'organisation') {
            throw new EingabeFehler('Den Schritt „Organisation“ braucht jede Organisation.');
        }
        $this->merken($schritt);
    }

    /** Der Schritt, für den ein POST ausgeführt werden darf: nur ein ausdrücklich genannter, sichtbarer. */
    public function gueltig(?string $wunsch): ?string
    {
        return $wunsch !== null && isset($this->schritte()[$wunsch]) ? $wunsch : null;
    }

    /** Sind die Spalten schon nachgerüstet? Vorher (Upload ohne lib/Db.php) erscheint der Assistent nirgends. */
    public static function bereit(array $org): bool
    {
        return array_key_exists('assistent_beendet_am', $org) && array_key_exists('assistent_ohne', $org);
    }

    /** Die Organisation nutzt nur den Kalender der Suite (Werkzeuge → Kalender): Der Schritt ist damit erledigt. */
    public function suiteKalender(): void
    {
        $this->merken('kalender');
    }

    /** Gibt den Google Kalender für die Suite frei (falls gesperrt) und verwendet ihn für „Meine Woche“. */
    public function googleKalender(int $benutzerId): void
    {
        AgentBausteine::googleFreigeben($this->pdo, $this->orgId, $benutzerId, 'calendar', true);
        // Neu laden: Das Angebot hängt von der eben geänderten Freigabe ab
        (new Kalender($this->pdo, $this->org(), $benutzerId, true))->speichern(['quelle' => 'google']);
    }

    /** Hakt einen Schritt dauerhaft ab (auch „Erscheinungsbild“ nach dem Speichern, weil es dafür keine eigene Spur gibt). */
    public function merken(string $schritt): void
    {
        if (!isset(self::SCHRITTE[$schritt])) {
            throw new EingabeFehler('Diesen Schritt gibt es nicht.');
        }
        $liste = array_unique([...$this->abgehakt($this->org()), $schritt]);
        $this->pdo->prepare('UPDATE kbs_organisationen SET assistent_ohne = ? WHERE id = ?')->execute([implode(',', $liste), $this->orgId]);
    }

    /** „Ohne Assistent einrichten“ oder alles erledigt: Er erscheint nicht mehr von selbst. */
    public function beenden(): void
    {
        $this->pdo->prepare('UPDATE kbs_organisationen SET assistent_beendet_am = NOW() WHERE id = ? AND assistent_beendet_am IS NULL')->execute([$this->orgId]);
    }

    /**
     * Speichert das Teilformular eines Schritts. Organisationen::aendern() schreibt immer alle Stammdaten, deshalb
     * kommen die übrigen Felder aus dem gespeicherten Stand.
     */
    public function stammdaten(string $schritt, array $eingabe): void
    {
        $felder = self::FELDER[$schritt] ?? throw new EingabeFehler('Dieser Schritt ändert keine Stammdaten.');
        (new Organisationen($this->pdo))->aendern($this->orgId, array_merge($this->org(), array_intersect_key($eingabe, array_flip($felder))));
    }

    /**
     * Das eigene Postfach des Administrators. Die Mailserver der Domain werden nur angelegt, wenn es noch keine gibt:
     * Jede Änderung daran löscht die Passwörter aller Benutzer.
     * @param array $d adresse, passwort, imap_host, smtp_host, smtp_port, sicherheit
     */
    public function eigenesPostfach(int $benutzerId, array $d): string
    {
        $postfach = new BenutzerPostfach($this->pdo, $this->orgId);
        $adresse = mb_strtolower(trim((string)($d['adresse'] ?? '')));
        if (!filter_var($adresse, FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Bitte deine E-Mail-Adresse angeben.');
        }
        // Alles oder nichts: Scheitert Adresse oder Anmeldung, bleibt kein halb eingerichteter Mailserver stehen
        $this->pdo->beginTransaction();
        try {
            if ($postfach->server() === null) {
                $postfach->serverSpeichern(['domain' => substr((string)strrchr($adresse, '@'), 1)] + $d);
            }
            $postfach->adresseSetzen($benutzerId, $adresse);
            $passwort = trim((string)($d['passwort'] ?? ''));
            // Funktion und Telefon der Signatur mitgeben, sonst leert speichern() sie
            $hinweis = $passwort === '' ? '' : $postfach->speichern($benutzerId, ['passwort' => $passwort] + $postfach->angaben($benutzerId));
            $this->pdo->commit();
            return $hinweis;
        } catch (Throwable $ex) {
            $this->pdo->rollBack();
            throw $ex;
        }
    }

    /** @return string[] Vorauswahl ohne Bildmodelle und ohne Modelle, die in der Region nicht laufen */
    public static function vorauswahl(string $region, array $liste = self::KI_VORAUSWAHL): array
    {
        return array_values(array_filter($liste, static fn(string $m): bool => !isset(KiAnbieter::STABILITY_MODELLE[$m])
            && (!isset(KiAnbieter::BEDROCK_OFFEN[$m]) || in_array($region, KiAnbieter::BEDROCK_OFFEN[$m][1], true))));
    }

    /**
     * Speichert den Zugang zu einem Anbieter (KI_ANBIETER; die Region gilt nur für Bedrock), prüft den Schlüssel und ruft die gewählten Sprachmodelle kurz auf. Antwortet eines,
     * arbeitet der KI-Assistent danach mit KI-Modell. Ein schon genutztes Standardmodell bleibt, solange es nicht
     * gescheitert ist. Bildmodelle werden nicht aufgerufen (Kosten).
     * @param ?int $bestaetigtVon siehe KiModelle::zugangSpeichern()
     * @return array<string,?string> Modell => null (antwortet), Fehlermeldung oder NICHT_GETESTET
     */
    public function kiEinrichten(string $region, string $schluessel, array $modelle, ?callable $klient = null, ?callable $pruefung = null, ?callable $uhr = null,
        string $anbieter = 'bedrock', ?int $bestaetigtVon = null): array
    {
        if (!isset(self::KI_ANBIETER[$anbieter])) {
            throw new EingabeFehler('Bitte einen KI-Anbieter aus der Liste wählen.');
        }
        $sprach = array_values(array_filter($modelle, static fn(mixed $m): bool => is_string($m) && !isset(KiAnbieter::STABILITY_MODELLE[$m])));
        if ($sprach === []) {
            throw new EingabeFehler('Bitte mindestens ein Modell ankreuzen.');
        }
        // Vor dem Speichern lesen: zugangSpeichern() kann das Standardmodell ändern
        $vorher = $this->org();
        $bisher = $vorher['agent_modus'] === 'ki' ? (string)$vorher['agent_modell'] : '';
        KiModelle::zugangSpeichern($this->pdo, $this->orgId, $anbieter, $schluessel, $modelle, $region, null, null, $bestaetigtVon);
        // Nur die jetzige Prüfung zählt: Ein früheres „abgelehnt“ darf einen neuen Versuch nicht blockieren
        $this->pdo->prepare('UPDATE kbs_agent_zugaenge SET abgelehnt = 0, geaendert_am = geaendert_am WHERE org_id = ? AND anbieter = ?')->execute([$this->orgId, $anbieter]);
        KiPruefung::pruefen($this->pdo, $this->orgId, $pruefung, $anbieter);
        if (KiModelle::zugaenge($this->orgId, $this->pdo)[$anbieter]['abgelehnt']) {
            throw new EingabeFehler($anbieter === 'bedrock' ? 'Amazon Bedrock hat den Schlüssel abgelehnt. Bitte Schlüssel und Region prüfen.'
                : self::KI_ANBIETER[$anbieter] . ' hat den Schlüssel abgelehnt. Bitte den Schlüssel prüfen.');
        }
        $modell = $klient !== null ? $klient() : KiModelle::anbieterClient($this->orgId, $anbieter, $this->pdo, self::FRIST_JE_MODELL);
        $uhr ??= 'time';
        $ende = $uhr() + self::FRIST_GESAMT;
        $ergebnis = [];
        foreach ($sprach as $m) {
            if ($uhr() >= $ende) {
                $ergebnis[$m] = self::NICHT_GETESTET;
                continue;
            }
            try {
                $modell->nachricht(['model' => $m, 'system' => 'Du beantwortest einen kurzen Verbindungstest.', 'tools' => [], 'messages' => [['role' => 'user', 'content' => 'Antworte nur mit OK.']]]);
                $ergebnis[$m] = null;
            } catch (EingabeFehler | RuntimeException $ex) {
                $ergebnis[$m] = $ex->getMessage();
            }
        }
        $erstes = array_search(null, $ergebnis, true);
        [$bisherAnbieter, $name] = explode(':', $bisher, 2) + [1 => ''];
        $gescheitert = $bisherAnbieter === $anbieter && is_string($ergebnis[$name] ?? null) && $ergebnis[$name] !== self::NICHT_GETESTET;
        if ($bisher !== '' && !$gescheitert && in_array($bisher, KiModelle::standardIds($this->orgId, $this->pdo), true)) {
            KiModelle::standardSetzen($this->pdo, $this->orgId, $bisher);
        } elseif ($erstes !== false) {
            KiModelle::standardSetzen($this->pdo, $this->orgId, KiModelle::id($anbieter, $erstes));
        }
        if ($erstes !== false) {
            Agent::modusSetzen($this->pdo, $this->orgId, 'ki');
        }
        return $ergebnis;
    }

    /**
     * Ziel nach der Anmeldung bei Google oder Microsoft. Aus der Sitzung zählt nur der feste Wert „assistent“,
     * sonst gilt $standard; der Wert wird dabei verbraucht.
     */
    public static function ruecksprungZiel(array &$sitzung, string $standard): string
    {
        $ziel = $sitzung['kbs_oauth_ziel'] ?? null;
        unset($sitzung['kbs_oauth_ziel']);
        return $ziel === 'assistent' ? url('einrichtung.php', ['schritt' => 'kalender']) : $standard;
    }

    /** Wohin nach der Anmeldung? Nur Administratoren werden in den Assistenten geführt. */
    public function zielNachAnmeldung(array $benutzer): string
    {
        if (($benutzer['rolle'] ?? '') !== 'admin' || !empty($benutzer['plattform_admin'])) {
            return 'index.php';
        }
        $org = $this->org();
        // Ohne die Spalte (lib/Db.php noch nicht hochgeladen) gibt es keinen Assistenten
        if (!self::bereit($org) || $org['assistent_beendet_am'] !== null || Apps::testAbgelaufen($org)) {
            return 'index.php';
        }
        if ($this->offen() === null) {
            $this->beenden();
            return 'index.php';
        }
        return 'einrichtung.php';
    }

    /** @return string[] */
    private function abgehakt(array $org): array
    {
        return array_values(array_filter(explode(',', (string)($org['assistent_ohne'] ?? ''))));
    }

    private function vorhanden(string $schritt, array $org): bool
    {
        return match ($schritt) {
            'organisation' => $this->angabenVollstaendig($org),
            'design' => (string)($org['logo_datei'] ?? '') !== '',
            'fibu' => $org['fibu_modus'] !== null,
            'email' => MarketingMail::postfach($org) !== null,
            'kalender' => $this->kalenderGewaehlt(),
            'ki' => KiModelle::bereit($this->orgId, $this->pdo),
        };
    }

    /** Anschrift; Steuernummer und IBAN zählen nur, wenn die Organisation Rechnungen schreibt. */
    private function angabenVollstaendig(array $org): bool
    {
        if (Apps::an($org, 'rechnungen')) {
            return (new Rechnungen($this->pdo, $this->orgId))->fehlendeAngaben() === [] && trim((string)$org['iban']) !== '';
        }
        foreach (['name', 'strasse', 'plz', 'ort'] as $feld) {
            if (trim((string)$org[$feld]) === '') {
                return false;
            }
        }
        return true;
    }

    private function kalenderGewaehlt(): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_kalender WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        return (int)$stmt->fetchColumn() > 0;
    }
}
