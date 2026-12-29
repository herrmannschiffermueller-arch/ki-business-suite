<?php
declare(strict_types=1);

/**
 * Fester, für alle Organisationen gleicher Workflow „Rechnung hochladen“ (App „Eingangsrechnungen“): Wer unter Eingangsrechnungen
 * eine Rechnungsdatei hochlädt und die Frage „Vom KI-Assistenten auslesen und eintragen?“ mit Ja beantwortet, startet einen Lauf.
 * Die KI liest Eckdaten und Lieferantennamen aus der Datei (PDF oder Bild); der Lauf wird zur Kontrolle angezeigt. Erst „Workflow
 * ausführen“ trägt die Eingangsrechnung ein, ordnet ihr die Datei zu und legt sie – falls das Archiv gebucht ist – dort ab.
 *
 * - Je Datei gibt es genau einen Lauf (Bezug „er_datei“ = Datei-ID). Der Lauf liegt in kbs_workflow_laeufe/-schritte wie die übrigen.
 * - Scheitert das Auslesen, bleibt der Lauf offen und die Felder lassen sich von Hand füllen.
 * - Scheitert ein Schritt beim Ausführen, setzt „Erneut versuchen“ dort fort; Erledigtes (z. B. die eingetragene Rechnung) wird nicht wiederholt.
 * - Die KI-Werte (und später die Eingaben) liegen verschlüsselt in kbs_workflow_schritte.eingabe.
 */
final class WorkflowRechnungHochladen
{
    public const KEY = 'er_upload';
    public const BEZUG = 'er_datei';
    public const NAME = 'Rechnung hochladen → Eingangsrechnung';
    public const AUSLOESER = 'Rechnungsdatei unter Eingangsrechnungen hochgeladen und „Auslesen und eintragen“ gewählt';
    /** Schritt => Bezeichnung in Anzeige-Reihenfolge. */
    public const SCHRITTE = [
        'datei' => 'Rechnungsdatei gespeichert',
        'auslesen' => 'Von der KI ausgelesen',
        'lieferant' => 'Lieferant zugeordnet',
        'eintragen' => 'Eingangsrechnung eingetragen',
        'archiv' => 'Im Archiv abgelegt',
    ];
    /** Felder des Formulars der Kontrollansicht (wie Eingangsrechnungen::speichern). */
    public const FELDER = ['rechnungsnummer', 'datum', 'faellig', 'netto', 'ust_satz', 'brutto', 'skonto_prozent', 'skonto_tage', 'iban'];

    /** Nur für Tests: Modell-Attrappe statt des echten KI-Modells. */
    public static ?KiModell $testModell = null;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Darf die Organisation bzw. der Benutzer den Workflow nutzen? ($org mit Benutzerrechten) */
    public static function aktiv(array $org): bool
    {
        return Apps::an($org, 'eingangsrechnungen');
    }

    /**
     * Startet den Lauf für eine hochgeladene Datei und liest sie mit der KI aus (auch wenn das scheitert: Der Lauf entsteht trotzdem).
     * Gibt die Lauf-ID zurück, bei einer schon verarbeiteten Datei die des bestehenden offenen Laufs.
     */
    public function ausloesen(int $dateiId, int $benutzerId): int
    {
        $dateien = new EingangsrechnungDateien($this->pdo, $this->orgId);
        $datei = $dateien->info($dateiId);
        if ($datei === null || $datei['rechnung_id'] !== null) {
            throw new EingabeFehler('Diese Rechnungsdatei gibt es nicht mehr oder sie ist schon eingetragen.');
        }
        if (EingangsrechnungDateien::istXml($datei['mime'])) {
            throw new EingabeFehler('Eine XML-Datei liest die KI nicht; die Angaben der E-Rechnung stehen schon darin.');
        }
        $stmt = $this->pdo->prepare('SELECT id FROM kbs_workflow_laeufe WHERE org_id = ? AND workflow = ? AND bezug_typ = ? AND bezug_id = ?');
        $stmt->execute([$this->orgId, self::KEY, self::BEZUG, $dateiId]);
        if ($da = $stmt->fetchColumn()) {
            return (int)$da;
        }
        $this->pdo->prepare('INSERT INTO kbs_workflow_laeufe (org_id, workflow, bezug_typ, bezug_id, status, ausgeloest_von, ausgeloest_am) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, self::KEY, self::BEZUG, $dateiId, 'zu_pruefen', $benutzerId, date('Y-m-d H:i:s')]);
        $laufId = (int)$this->pdo->lastInsertId();
        $neu = $this->pdo->prepare('INSERT INTO kbs_workflow_schritte (org_id, lauf_id, schritt, status) VALUES (?, ?, ?, ?)');
        foreach (array_keys(self::SCHRITTE) as $schritt) {
            $neu->execute([$this->orgId, $laufId, $schritt, 'geplant']);
        }
        $this->setzeSchritt($laufId, 'datei', 'erledigt', '„' . $datei['name'] . '“ (' . Archiv::groesseText($datei['groesse']) . ') verschlüsselt gespeichert.', 'datei', $dateiId);
        $this->auslesen($laufId, $dateiId);
        return $laufId;
    }

    /** Liest die Datei mit der KI aus und merkt die Werte im Schritt „auslesen“; Fehler stehen im Schritt, der Lauf bleibt offen. */
    public function auslesen(int $laufId, int $dateiId): void
    {
        try {
            $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new RuntimeException('Organisation fehlt.');
            if (!EinkaufAgent::verfuegbar($org)) {
                throw new EingabeFehler('Der KI-Assistent ist nicht eingeschaltet (Einstellungen → KI-Assistent → „Mit KI-Modell“).');
            }
            $datei = (new EingangsrechnungDateien($this->pdo, $this->orgId))->lesen($dateiId);
            $agent = new EinkaufAgent($this->pdo, $this->orgId, self::$testModell);
            $werte = $agent->rechnungDateiAuslesen($datei['inhalt'], $datei['mime']);
            if ($werte === []) {
                throw new EingabeFehler('Aus der Datei konnten keine Angaben gelesen werden.');
            }
            $gelesen = implode(', ', array_keys($werte));
            $this->speichereWerte($laufId, $werte);
            $this->setzeSchritt($laufId, 'auslesen', 'erledigt', 'Gelesen: ' . $gelesen . '. Bitte alle Werte prüfen.');
        } catch (Throwable $ex) {
            $this->setzeSchritt($laufId, 'auslesen', 'fehler', $this->meldung($ex) . ' Die Felder lassen sich von Hand ausfüllen.');
            return;
        }
        // Unbekannter Lieferant: seine Stammdaten lesen, damit er sich per Klick anlegen lässt. Erst nach dem Speichern oben,
        // damit ein abgebrochener zweiter Aufruf die Rechnungswerte nicht mitnimmt.
        if ($this->lieferanten($werte['lieferant'] ?? '')['vorschlag'] === 0) {
            try {
                $werte['lieferant_daten'] = $agent->lieferantDateiAuslesen($datei['inhalt'], $datei['mime']);
                $this->speichereWerte($laufId, $werte);
            } catch (Throwable) {
                // Die Rechnungswerte bleiben; angelegt wird dann nur mit dem gelesenen Namen
            }
        }
    }

    /**
     * Lauf mit Schritten (Schlüssel = Schritt, in Anzeige-Reihenfolge), Datei, 'werte' (von der KI gelesen, sonst leer),
     * 'eingegeben' (zuletzt abgeschickte Eingaben) und dem Lieferanten-Vorschlag; sonst null.
     */
    public function lauf(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT l.*, a.name AS ausgeloest_name, f.name AS ausgefuehrt_name FROM kbs_workflow_laeufe l
            LEFT JOIN kbs_benutzer a ON a.id = l.ausgeloest_von LEFT JOIN kbs_benutzer f ON f.id = l.ausgefuehrt_von WHERE l.id = ? AND l.org_id = ? AND l.workflow = ?');
        $stmt->execute([$id, $this->orgId, self::KEY]);
        $l = $stmt->fetch();
        if (!$l) {
            return null;
        }
        $s = $this->pdo->prepare('SELECT * FROM kbs_workflow_schritte WHERE lauf_id = ? AND org_id = ?');
        $s->execute([$id, $this->orgId]);
        $vorhanden = [];
        foreach ($s->fetchAll() as $z) {
            $vorhanden[$z['schritt']] = $z;
        }
        $l['schritte'] = [];
        foreach (self::SCHRITTE as $schritt => $name) {
            $z = $vorhanden[$schritt] ?? ['schritt' => $schritt, 'status' => 'geplant', 'meldung' => null, 'eingabe' => null, 'verweis_typ' => null, 'verweis_id' => null, 'zeitpunkt' => null];
            $z['meldung'] = $z['meldung'] !== null ? (string)Tresor::auf($z['meldung']) : '';
            $l['schritte'][$schritt] = $z + ['name' => $name];
        }
        $l['werte'] = $this->json($l['schritte']['auslesen']['eingabe']);
        $l['eingegeben'] = $this->json($l['schritte']['eintragen']['eingabe']);
        $l['datei'] = (new EingangsrechnungDateien($this->pdo, $this->orgId))->info((int)$l['bezug_id']);
        return $l;
    }

    /** Läufe der Organisation für die Übersicht (zu prüfende und fehlgeschlagene zuerst), je mit 'bezug_titel' (Dateiname). */
    public function liste(int $grenze = 200): array
    {
        $stmt = $this->pdo->prepare("SELECT l.*, a.name AS ausgeloest_name FROM kbs_workflow_laeufe l LEFT JOIN kbs_benutzer a ON a.id = l.ausgeloest_von
            WHERE l.org_id = ? AND l.workflow = ? ORDER BY FIELD(l.status, 'zu_pruefen', 'fehler', 'erledigt', 'verworfen'), l.ausgeloest_am DESC, l.id DESC LIMIT " . max(1, $grenze));
        $stmt->execute([$this->orgId, self::KEY]);
        $dateien = new EingangsrechnungDateien($this->pdo, $this->orgId);
        return array_map(function (array $l) use ($dateien) {
            $d = $dateien->info((int)$l['bezug_id']);
            $l['bezug_titel'] = $d !== null ? $d['name'] : '(Datei nicht mehr vorhanden)';
            $l['name'] = self::NAME;
            return $l;
        }, $stmt->fetchAll());
    }

    /** Stammdaten für einen neuen Lieferanten, wie die KI sie gelesen hat; ohne Namen ein leeres Array. @return array<string,string> */
    public static function lieferantAngaben(array $werte): array
    {
        $daten = is_array($werte['lieferant_daten'] ?? null) ? $werte['lieferant_daten'] : [];
        $daten['firmenname'] = trim((string)($daten['firmenname'] ?? $werte['lieferant'] ?? ''));
        return $daten['firmenname'] !== '' ? $daten : [];
    }

    /**
     * Legt den von der KI gelesenen Lieferanten an und wählt ihn im Lauf vor; einen vorhandenen Kontakt (USt-ID oder Name)
     * macht es nur zum Lieferanten. $e: die abgeschickten Rechnungsfelder, damit Korrekturen erhalten bleiben. Gibt die Kontakt-ID zurück.
     */
    public function lieferantAnlegen(int $laufId, array $e): int
    {
        $lauf = $this->lauf($laufId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        if (!in_array($lauf['status'], ['zu_pruefen', 'fehler'], true) || $lauf['schritte']['eintragen']['status'] === 'erledigt'
            || $lauf['datei'] === null || $lauf['datei']['rechnung_id'] !== null) {
            throw new EingabeFehler('Zu diesem Workflow lässt sich kein Lieferant mehr anlegen.');
        }
        // Die Stammdaten kommen aus dem gespeicherten Lauf, nie aus dem Formular
        $daten = self::lieferantAngaben($lauf['werte']) ?: throw new EingabeFehler('Die KI hat keinen Lieferanten gelesen – bitte selbst anlegen.');
        $uebernahme = new ERechnungUebernahme($this->pdo, $this->orgId);
        $suche = ['name' => $daten['firmenname'], 'ust_id' => $daten['ust_id'] ?? ''];
        $id = $uebernahme->lieferantFinden($suche) !== null
            ? $uebernahme->lieferantUebernehmen($suche)
            : (new Lieferanten($this->pdo, $this->orgId))->anlegen($daten);
        $eingabe = ['kontakt_id' => $id];
        foreach (self::FELDER as $f) {
            $eingabe[$f] = trim((string)($e[$f] ?? $lauf['werte'][$f] ?? ''));
        }
        $this->speichereEingabe($laufId, $eingabe);
        return $id;
    }

    /** Lieferanten zur Auswahl (ID => Name) und der am besten passende zum von der KI gelesenen Namen (0 = keiner). @return array{auswahl:array<int,string>, vorschlag:int} */
    public function lieferanten(string $gelesen): array
    {
        $auswahl = [];
        $beste = 0;
        $suche = self::normal($gelesen);
        foreach ((new Lieferanten($this->pdo, $this->orgId))->liste() as $l) {
            $auswahl[(int)$l['id']] = (string)$l['name'];
            $n = self::normal((string)$l['name']);
            if ($suche !== '' && $n !== '' && ($n === $suche || (min(strlen($n), strlen($suche)) >= 5 && (str_contains($suche, $n) || str_contains($n, $suche))))) {
                $beste = $beste === 0 || $n === $suche ? (int)$l['id'] : $beste;
            }
        }
        return ['auswahl' => $auswahl, 'vorschlag' => $beste];
    }

    /** Firmenname zum Vergleichen: klein, ohne Rechtsform und Satzzeichen. */
    public static function normal(string $name): string
    {
        $n = mb_strtolower($name);
        $n = preg_replace('/\b(gmbh\s*&\s*co\.?\s*kg|gmbh|ug|haftungsbeschränkt|ag|kg|ohg|gbr|e\.?\s?k\.?|e\.?\s?v\.?|se|mbh|ltd|inc|llc)\b/u', ' ', $n) ?? $n;
        return trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $n));
    }

    /**
     * Führt den Lauf aus. $e: kontakt_id, rechnungsnummer, datum, faellig, netto, ust_satz, brutto, skonto_prozent, skonto_tage.
     * Die Eingaben prüft Eingangsrechnungen::speichern() vor jeder Änderung – ist etwas falsch, passiert nichts (EingabeFehler).
     */
    public function ausfuehren(int $laufId, array $e, int $benutzerId): void
    {
        $lauf = $this->lauf($laufId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        if (!in_array($lauf['status'], ['zu_pruefen', 'fehler'], true)) {
            throw new EingabeFehler('Dieser Workflow ist bereits ' . Workflows::STATUS[$lauf['status']] . '.');
        }
        $dateien = new EingangsrechnungDateien($this->pdo, $this->orgId);
        $dateiId = (int)$lauf['bezug_id'];
        $er = new Eingangsrechnungen($this->pdo, $this->orgId);
        $eintragen = $lauf['schritte']['eintragen'];
        $rechnungId = $eintragen['status'] === 'erledigt' ? (int)$eintragen['verweis_id'] : 0;

        if ($rechnungId === 0) {
            $eingabe = ['kontakt_id' => (int)($e['kontakt_id'] ?? 0)];
            foreach (self::FELDER as $f) {
                $eingabe[$f] = trim((string)($e[$f] ?? ''));
            }
            $eingabe['notiz'] = 'Aus hochgeladener Datei ' . ($lauf['datei']['name'] ?? '') . ' (Workflow „Rechnung hochladen“)';
            $this->pdo->beginTransaction();
            try {
                // Prüft alles, bevor etwas geschrieben wird; ein EingabeFehler lässt den Lauf unverändert offen
                $rechnungId = $er->speichern(null, $eingabe);
                if (!$dateien->zuordnen($dateiId, $rechnungId)) {
                    throw new EingabeFehler('Die Rechnungsdatei gibt es nicht mehr oder sie gehört schon zu einer Rechnung.');
                }
                $this->pdo->commit();
            } catch (Throwable $ex) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $this->speichereEingabe($laufId, $eingabe);
                throw $ex instanceof EingabeFehler ? $ex : new EingabeFehler('Technischer Fehler: ' . $ex->getMessage());
            }
            $this->speichereEingabe($laufId, $eingabe);
            $this->pdo->prepare('UPDATE kbs_workflow_laeufe SET ausgefuehrt_von = ?, ausgefuehrt_am = ? WHERE id = ? AND org_id = ?')
                ->execute([$benutzerId, date('Y-m-d H:i:s'), $laufId, $this->orgId]);
            $liefName = (new Lieferanten($this->pdo, $this->orgId))->lieferant((int)$eingabe['kontakt_id'])['firmenname'] ?? '';
            if ($lauf['schritte']['auslesen']['status'] !== 'erledigt') {
                $this->setzeSchritt($laufId, 'auslesen', 'uebersprungen', 'Die Angaben wurden von Hand eingetragen.');
            }
            $this->setzeSchritt($laufId, 'lieferant', 'erledigt', 'Lieferant „' . $liefName . '“ gewählt.', 'kontakt', (int)$eingabe['kontakt_id']);
            $this->setzeSchritt($laufId, 'eintragen', 'erledigt', 'Rechnung ' . ($er->nachId($rechnungId)['er_nummer'] ?? '') . ' mit Status „Erfasst“ angelegt – die Prüfung (Dublette, Angebot) steht in der Rechnung.', 'er', $rechnungId);
        }

        // Archiv: nur mit freigeschalteter App; dieselbe Datei wird nicht zweimal abgelegt
        $r = $er->nachId($rechnungId);
        $archiv = Archiv::fuerOrg($this->pdo, $this->orgId);
        if ($archiv === null) {
            $this->setzeSchritt($laufId, 'archiv', 'uebersprungen', 'Die App „Archiv“ ist für die Organisation nicht freigeschaltet – die Datei liegt verschlüsselt an der Rechnung.');
        } elseif ($lauf['schritte']['archiv']['status'] !== 'erledigt') {
            try {
                $datei = $dateien->lesen($dateiId);
                $vorhanden = $archiv->mitInhalt($datei['inhalt']);
                if ($vorhanden !== null) {
                    $this->setzeSchritt($laufId, 'archiv', 'erledigt', $datei['name'] . ' lag schon im Archiv und wurde nicht erneut abgelegt.', 'archiv', (int)$vorhanden['id']);
                } else {
                    $id = $archiv->ablegen($datei['inhalt'], $datei['name'], 'eingangsrechnungen', 'buchungsbeleg', 'eingangsrechnung', $rechnungId, $r['datum'] ?? null);
                    $this->setzeSchritt($laufId, 'archiv', 'erledigt', $datei['name'] . ' revisionssicher abgelegt (Dokumentart Buchungsbeleg).', 'archiv', $id);
                }
            } catch (Throwable $ex) {
                $this->setzeSchritt($laufId, 'archiv', 'fehler', $this->meldung($ex), 'er', $rechnungId);
                $this->setzeLauf($laufId, 'fehler');
                return;
            }
        }
        $this->setzeLauf($laufId, 'erledigt');
    }

    /** Verwirft einen noch nicht ausgeführten Lauf; die hochgeladene Datei wird gelöscht. */
    public function verwerfen(int $laufId): void
    {
        $lauf = $this->lauf($laufId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        if (!in_array($lauf['status'], ['zu_pruefen', 'fehler'], true) || $lauf['schritte']['eintragen']['status'] === 'erledigt') {
            throw new EingabeFehler('Nur Workflows, die noch nicht ausgeführt sind, lassen sich verwerfen.');
        }
        $this->setzeLauf($laufId, 'verworfen');
        if ($lauf['datei'] !== null && $lauf['datei']['rechnung_id'] === null) {
            (new EingangsrechnungDateien($this->pdo, $this->orgId))->loeschen((int)$lauf['datei']['id']);
        }
    }

    // ---------- intern ----------

    private function json(?string $roh): array
    {
        $klar = $roh !== null && $roh !== '' ? Tresor::auf($roh) : '';
        $d = is_string($klar) && $klar !== '' ? json_decode($klar, true) : null;
        return is_array($d) ? $d : [];
    }

    /** Die von der KI gelesenen Werte im Schritt „auslesen“, verschlüsselt. */
    private function speichereWerte(int $laufId, array $werte): void
    {
        $this->pdo->prepare('UPDATE kbs_workflow_schritte SET eingabe = ? WHERE lauf_id = ? AND schritt = ? AND org_id = ?')
            ->execute([Tresor::zu($this->orgId, json_encode($werte, JSON_UNESCAPED_UNICODE)), $laufId, 'auslesen', $this->orgId]);
    }

    private function speichereEingabe(int $laufId, array $eingabe): void
    {
        $this->pdo->prepare('UPDATE kbs_workflow_schritte SET eingabe = ? WHERE lauf_id = ? AND schritt = ? AND org_id = ?')
            ->execute([Tresor::zu($this->orgId, json_encode($eingabe, JSON_UNESCAPED_UNICODE)), $laufId, 'eintragen', $this->orgId]);
    }

    private function meldung(Throwable $ex): string
    {
        return $ex instanceof EingabeFehler ? $ex->getMessage() : 'Technischer Fehler: ' . $ex->getMessage();
    }

    private function setzeSchritt(int $laufId, string $schritt, string $status, string $meldung = '', ?string $verweisTyp = null, ?int $verweisId = null): void
    {
        $this->pdo->prepare('UPDATE kbs_workflow_schritte SET status = ?, meldung = ?, verweis_typ = ?, verweis_id = ?, zeitpunkt = ? WHERE lauf_id = ? AND schritt = ? AND org_id = ?')
            ->execute([$status, Tresor::zu($this->orgId, mb_substr($meldung, 0, 2000)), $verweisTyp, $verweisId, date('Y-m-d H:i:s'), $laufId, $schritt, $this->orgId]);
    }

    private function setzeLauf(int $laufId, string $status): void
    {
        $this->pdo->prepare('UPDATE kbs_workflow_laeufe SET status = ? WHERE id = ? AND org_id = ?')->execute([$status, $laufId, $this->orgId]);
    }
}
