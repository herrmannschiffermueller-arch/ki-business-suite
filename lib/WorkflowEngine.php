<?php
declare(strict_types=1);

/**
 * Engine der eigenen Workflows (Definitionen aus WorkflowDefinitionen). Ein Auslöser legt je Definition, Bezug und Anlass (auslösender
 * Termin, sonst leer) höchstens einen Lauf an (Schlüssel uq_kbs_workflow_bezug); der Lauf trägt einen Schnappschuss der Definition, sodass spätere
 * Änderungen oder das Löschen der Definition ihn nicht berühren. Ausgeführt wird erst nach Prüfung („Workflow ausführen“),
 * Schritt für Schritt; ein Fehler stoppt den Lauf, erneutes Ausführen setzt bei den noch nicht erledigten Schritten fort.
 * Die Engine maskiert keinen Text – die Oberfläche maskiert beim Ausgeben mit e().
 * „Chance gewonnen → Rechnung“ ist eine eigene Definition (WorkflowVorlagen); Workflows führt nur noch die alten Läufe weiter.
 */
final class WorkflowEngine
{
    /** Schritt-Typen mit Eingabefeldern für eine E-Mail in der Laufansicht. */
    public const MAIL_TYPEN = ['mail_senden', 'rechnung_senden'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /**
     * Legt Lauf und Schritte (s1…sN, „geplant“) an. Gibt die ID zurück, null wenn es für (Definition, Bezug, Anlass) schon einen Lauf gibt
     * (egal in welchem Status) – ein Ereignis erzeugt nur einen Lauf.
     */
    public function ausloesen(array $definition, int $bezugId, ?int $benutzerId, string $anlass = ''): ?int
    {
        $ausloeser = WorkflowKatalog::ausloeser((string)($definition['ausloeser'] ?? '')) ?? throw new InvalidArgumentException('Unbekannter Auslöser.');
        $schritte = array_values((array)($definition['schritte'] ?? []));
        $typen = array_column($schritte, 'typ');
        // Wie beim früher fest eingebauten Ablauf: Wer die App „Rechnungen“ nicht nutzen darf, startet keinen Rechnungs-Workflow
        if (in_array('rechnung_aus_chance', $typen, true) && $benutzerId !== null) {
            $org = (new Organisationen($this->pdo))->nachId($this->orgId);
            if ($org === null || !Apps::an(Apps::mitBenutzer($org, (new Benutzer($this->pdo, $this->orgId))->nachId($benutzerId) ?? []), 'rechnungen')) {
                return null;
            }
        }
        // Hat die Chance noch einen Lauf aus der Zeit des fest eingebauten Ablaufs, führt dieser weiter
        if (in_array('rechnung_aus_chance', $typen, true) && (new Workflows($this->pdo, $this->orgId))->laufZuBezug('chance_gewonnen', $bezugId) !== null) {
            return null;
        }
        $schnappschuss = Tresor::werteZu($this->orgId, 'kbs_workflow_laeufe', [
            'definition_name' => (string)$definition['name'],
            'definition_json' => json_encode(['name' => (string)$definition['name'], 'bereich' => (string)$definition['bereich'], 'ausloeser' => (string)$definition['ausloeser'],
                'parameter' => (array)($definition['parameter'] ?? []), 'schritte' => $schritte], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
        ]);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT INTO kbs_workflow_laeufe (org_id, workflow, bezug_typ, bezug_id, anlass, status, ausgeloest_von, ausgeloest_am, definition_name, definition_json)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, 'def_' . (int)$definition['id'], $ausloeser['bezug'], $bezugId, $anlass, 'zu_pruefen', $benutzerId, date('Y-m-d H:i:s'),
                    $schnappschuss['definition_name'], $schnappschuss['definition_json']]);
            $laufId = (int)$this->pdo->lastInsertId();
            $neu = $this->pdo->prepare('INSERT INTO kbs_workflow_schritte (org_id, lauf_id, schritt, status) VALUES (?, ?, ?, ?)');
            foreach (array_keys($schritte) as $i) {
                $neu->execute([$this->orgId, $laufId, 's' . ($i + 1), 'geplant']);
            }
            $this->pdo->commit();
        } catch (PDOException $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ((int)($ex->errorInfo[1] ?? 0) === 1062) {
                return null; // Duplikat: für diesen Bezug gibt es schon einen Lauf
            }
            throw $ex;
        }
        $this->sofortSchritte($laufId, $schritte, (string)$ausloeser['bezug'], $bezugId, $benutzerId);
        return $laufId;
    }

    /** Führt die Schritte mit 'sofort' gleich beim Auslösen aus (sie verändern nichts Verbindliches). */
    private function sofortSchritte(int $laufId, array $schritte, string $bezugTyp, int $bezugId, ?int $benutzerId): void
    {
        foreach ($schritte as $i => $s) {
            if (empty(WorkflowKatalog::SCHRITTE[$s['typ'] ?? '']['sofort'])) {
                continue;
            }
            $nr = 's' . ($i + 1);
            try {
                $benutzer = $benutzerId === null ? [] : ((new Benutzer($this->pdo, $this->orgId))->nachId($benutzerId) ?? []);
                $r = $this->schritt($laufId, $nr, [], $s, ['typ' => $bezugTyp, 'id' => $bezugId], $benutzer, '', null);
                $this->setzeSchritt($laufId, $nr, 'erledigt', $r['meldung'], $r['verweis_typ'], $r['verweis_id']);
            } catch (Throwable $ex) {
                $this->setzeSchritt($laufId, $nr, 'fehler', $ex instanceof EingabeFehler ? $ex->getMessage() : 'Technischer Fehler beim Ausführen des Schritts.');
                $this->setzeLauf($laufId, 'fehler');
                return;
            }
        }
    }

    /** Neuester Lauf zur Verkaufschance, der eine Rechnung anlegt (mit 'id', 'status', 'definition'), sonst null. */
    public function rechnungsLauf(int $chanceId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT id, status, definition_json FROM kbs_workflow_laeufe WHERE org_id = ? AND bezug_typ = 'chance' AND bezug_id = ? AND workflow LIKE 'def\\_%' ORDER BY id DESC");
        $stmt->execute([$this->orgId, $chanceId]);
        foreach ($stmt->fetchAll() as $z) {
            $def = json_decode((string)$z['definition_json'], true);
            if (is_array($def) && in_array('rechnung_aus_chance', array_column((array)($def['schritte'] ?? []), 'typ'), true)) {
                return ['id' => (int)$z['id'], 'status' => (string)$z['status'], 'definition' => $def];
            }
        }
        return null;
    }

    /** Rechnung der Verkaufschance oder null. */
    public function chancenRechnung(int $chanceId): ?array
    {
        $rid = (new Crm($this->pdo, $this->orgId))->nachId($chanceId)['rechnung_id'] ?? null;
        return $rid === null ? null : (new Rechnungen($this->pdo, $this->orgId))->nachId((int)$rid);
    }

    /**
     * Schon angelegte Läufe einer Definition als Schlüssel „Bezug-ID|Anlass“. Der Cron überspringt sie, statt jedes Mal ein
     * Anlegen zu versuchen, das am eindeutigen Schlüssel scheitert.
     * @return array<string,true>
     */
    public function vorhandene(int $definitionId, string $bezug): array
    {
        $stmt = $this->pdo->prepare('SELECT bezug_id, anlass FROM kbs_workflow_laeufe WHERE org_id = ? AND workflow = ? AND bezug_typ = ?');
        $stmt->execute([$this->orgId, 'def_' . $definitionId, $bezug]);
        $aus = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $z) {
            $aus[$z[0] . '|' . $z[1]] = true;
        }
        return $aus;
    }

    /**
     * Lauf mit 'definition' (Schnappschuss), 'bezug' (bezugDaten, null wenn gelöscht), 'schritte' (Liste: typ, name, status, meldung, vorschau,
     * verweis_typ, verweis_id, zeitpunkt, eingabe), 'ausgeloest_name', 'ausgefuehrt_name'; null bei fremder Organisation und bei nicht-eigenen
     * Läufen.      * 'eingabe' gibt es nur beim Schritt „E-Mail senden“ (an, betreff, text, senden: gespeichert, sonst Vorschlag; dazu 'unklar', wenn offen
     * blieb, ob die Mail rausging), sonst null. Ohne $mitVorschau (Laufliste) bleiben 'vorschau' leer und 'eingabe' null.
     */
    public function lauf(int $id, bool $mitVorschau = true): ?array
    {
        $stmt = $this->pdo->prepare('SELECT l.*, a.name AS ausgeloest_name, f.name AS ausgefuehrt_name FROM kbs_workflow_laeufe l
            LEFT JOIN kbs_benutzer a ON a.id = l.ausgeloest_von LEFT JOIN kbs_benutzer f ON f.id = l.ausgefuehrt_von WHERE l.id = ? AND l.org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $l = $stmt->fetch();
        if (!$l || !str_starts_with((string)$l['workflow'], 'def_')) {
            return null;
        }
        $def = json_decode((string)$l['definition_json'], true);
        if (!is_array($def) || !is_array($def['schritte'] ?? null)) {
            return null;
        }
        $s = $this->pdo->prepare('SELECT * FROM kbs_workflow_schritte WHERE lauf_id = ? AND org_id = ?');
        $s->execute([$id, $this->orgId]);
        $vorhanden = [];
        foreach ($s->fetchAll() as $z) {
            $vorhanden[$z['schritt']] = $z;
        }
        $bezug = $l['bezug_typ'] === 'manuell'
            ? WorkflowKatalog::manuellDaten(WorkflowDefinitionen::ausloeserName($def), (int)$l['bezug_id'], (string)$l['ausgeloest_am'])
            : WorkflowKatalog::bezugDaten($this->pdo, $this->orgId, (string)$l['bezug_typ'], (int)$l['bezug_id'], (string)$l['anlass']);
        $l['definition'] = $def;
        $l['bezug'] = $bezug;
        $l['schritte'] = [];
        foreach (array_values($def['schritte']) as $i => $schritt) {
            $z = $vorhanden['s' . ($i + 1)] ?? ['status' => 'geplant', 'meldung' => null, 'verweis_typ' => null, 'verweis_id' => null, 'zeitpunkt' => null];
            $typ = (string)($schritt['typ'] ?? '');
            $l['schritte'][] = [
                'schritt' => 's' . ($i + 1), 'typ' => $typ, 'name' => WorkflowKatalog::SCHRITTE[$typ]['name'] ?? $typ,
                'status' => $z['status'], 'meldung' => $z['meldung'], 'verweis_typ' => $z['verweis_typ'], 'verweis_id' => $z['verweis_id'], 'zeitpunkt' => $z['zeitpunkt'],
                'vorschau' => !$mitVorschau ? '' : ($typ === 'rechnung_stellen' ? $this->stellenVorschau((int)$l['bezug_id']) : $this->vorschau($schritt, $bezug, (string)($def['ausloeser'] ?? ''))),
                'eingabe' => !$mitVorschau ? null : match ($typ) {
                    'mail_senden' => $this->mailEingabe($schritt, $z['eingabe'] ?? null, (string)$l['bezug_typ'], (int)$l['bezug_id'], $bezug),
                    'rechnung_senden' => $this->rechnungsMailEingabe($schritt, $z['eingabe'] ?? null, (int)$l['bezug_id'], $bezug),
                    'projekt_anlegen' => $this->projektEingabe($z['eingabe'] ?? null, (int)$l['bezug_id']),
                    'chance_anlegen' => $this->chanceEingabe($z['eingabe'] ?? null, $bezug),
                    'er_buchen' => $this->buchungsEingabe($z['eingabe'] ?? null, (int)$l['bezug_id']),
                    default => null,
                },
            ];
        }
        return $l;
    }

    /**
     * Darf der Benutzer ($orgMitBenutzer = Apps::mitBenutzer) den Lauf sehen und ausführen: Bereichs-App freigeschaltet und nicht gesperrt,
     * bei Auslösern mit 'nur_admin' (Personaldaten) zusätzlich Administrator.
     */
    public function sichtbar(array $lauf, array $orgMitBenutzer): bool
    {
        return self::erlaubt($lauf['definition'], $orgMitBenutzer);
    }

    private static function erlaubt(array $definition, array $orgMitBenutzer): bool
    {
        $nurAdmin = !empty(WorkflowKatalog::ausloeser((string)($definition['ausloeser'] ?? ''))['nur_admin']);
        return Apps::an($orgMitBenutzer, (string)($definition['bereich'] ?? '')) && (!$nurAdmin || ($orgMitBenutzer['benutzer_rolle'] ?? '') === 'admin');
    }

    /** Sichtbare Läufe (nur eigene Workflows), zu prüfende und Fehler zuerst; je Lauf mit 'name' (Definition) und 'bezug_titel'. */
    public function liste(array $orgMitBenutzer, int $grenze = 200): array
    {
        // Unsichtbare Läufe (Bereichs-App aus dem Schnappschuss) fallen schon hier heraus: kein Verbrauch des Limits, keine weiteren Abfragen
        $stmt = $this->pdo->prepare("SELECT id, definition_json FROM kbs_workflow_laeufe WHERE org_id = ? AND workflow LIKE 'def\\_%'
            ORDER BY FIELD(status, 'zu_pruefen', 'fehler', 'erledigt', 'verworfen'), ausgeloest_am DESC, id DESC");
        $stmt->execute([$this->orgId]);
        $liste = [];
        foreach ($stmt->fetchAll() as $z) {
            if (count($liste) >= max(1, $grenze)) {
                break;
            }
            $def = json_decode((string)$z['definition_json'], true);
            if (!is_array($def) || !self::erlaubt($def, $orgMitBenutzer)) {
                continue;
            }
            $l = $this->lauf((int)$z['id'], false);
            if ($l !== null && $this->sichtbar($l, $orgMitBenutzer)) {
                $l['name'] = (string)$l['definition']['name'];
                $l['bezug_titel'] = $l['bezug']['titel'] ?? '(gelöscht)';
                $liste[] = $l;
            }
        }
        return $liste;
    }

    /** Anzahl der sichtbaren eigenen Läufe, die auf Prüfung warten oder fehlgeschlagen sind (Dashboard). */
    public function anzahlOffen(array $orgMitBenutzer): int
    {
        $stmt = $this->pdo->prepare("SELECT definition_json FROM kbs_workflow_laeufe WHERE org_id = ? AND workflow LIKE 'def\\_%' AND status IN ('zu_pruefen', 'fehler')");
        $stmt->execute([$this->orgId]);
        $n = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $def = json_decode((string)$json, true);
            if (is_array($def) && self::erlaubt($def, $orgMitBenutzer)) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Eingaben der Mailschritte aus dem abgeschickten Formular der Laufansicht, passend für ausfuehren(). Bei abgeschlossenen oder
     * verworfenen Läufen leer: ausfuehren() meldet dann den Status, statt fehlende Angaben zu beklagen.
     */
    public static function eingabenAusFormular(array $lauf, array $roh): array
    {
        $eingaben = [];
        if (!in_array($lauf['status'], ['zu_pruefen', 'fehler'], true)) {
            return $eingaben;
        }
        foreach ($lauf['schritte'] as $s) {
            if ($s['typ'] === 'projekt_anlegen' && $s['status'] !== 'erledigt') {
                $p = is_array($roh[$s['schritt']] ?? null) ? $roh[$s['schritt']] : throw new EingabeFehler('Die Angaben zum Projekt fehlen. Bitte die Seite neu laden.');
                $eingaben[$s['schritt']] = ['name' => is_string($p['name'] ?? null) ? $p['name'] : '', 'budget' => is_string($p['budget'] ?? null) ? $p['budget'] : '',
                    'start' => is_string($p['start'] ?? null) ? $p['start'] : '', 'leitung_id' => is_string($p['leitung_id'] ?? null) ? $p['leitung_id'] : ''];
                continue;
            }
            if ($s['typ'] === 'chance_anlegen' && $s['status'] !== 'erledigt') {
                $p = is_array($roh[$s['schritt']] ?? null) ? $roh[$s['schritt']] : throw new EingabeFehler('Die Angaben zur Verkaufschance fehlen. Bitte die Seite neu laden.');
                $eingaben[$s['schritt']] = ['titel' => is_string($p['titel'] ?? null) ? $p['titel'] : '', 'wert' => is_string($p['wert'] ?? null) ? $p['wert'] : '',
                    'verantwortlich_id' => is_string($p['verantwortlich_id'] ?? null) ? $p['verantwortlich_id'] : ''];
                continue;
            }
            // Ohne Angaben gelten die gespeicherten bzw. vorgeschlagenen Konten; fehlt etwas, meldet es der Schritt
            if ($s['typ'] === 'er_buchen' && $s['status'] !== 'erledigt') {
                if (is_array($roh[$s['schritt']] ?? null)) {
                    $eingaben[$s['schritt']] = self::buchungsEingabeBereinigt($roh[$s['schritt']]);
                }
                continue;
            }
            if (!in_array($s['typ'], self::MAIL_TYPEN, true) || $s['status'] === 'erledigt') {
                continue;
            }
            $m = is_array($roh[$s['schritt']] ?? null) ? $roh[$s['schritt']] : throw new EingabeFehler('Die Angaben zu einer E-Mail fehlen. Bitte die Seite neu laden.');
            $feld = fn(string $k) => is_string($m[$k] ?? null) ? $m[$k] : '';
            $eingaben[$s['schritt']] = ['an' => $feld('an'), 'betreff' => $feld('betreff'), 'text' => $feld('text'), 'senden' => !empty($m['senden']),
                'unklar_gesehen' => $feld('unklar_gesehen')];
        }
        return $eingaben;
    }

    /**
     * Führt die noch nicht erledigten Schritte nacheinander aus. Scheitert einer, steht er und der Lauf auf „Fehler“ und es folgt kein
     * weiterer Schritt; der Lauf lässt sich erneut ausführen. Sichtbarkeit (Bereichs-App) prüft der Aufrufer mit sichtbar().
     * $eingaben je Mailschritt: ['s1' => ['an' => …, 'betreff' => …, 'text' => …, 'senden' => bool]]. Fehlt ein Schritt, gelten die
     * gespeicherten Eingaben, sonst der Vorschlag. Eingaben zu erledigten Schritten bleiben unbeachtet. Ist bei einem Mailschritt offen,
     * ob die Mail beim letzten Versuch rausging (eingabe['unklar']), wird nur mit 'senden' und passendem 'unklar_gesehen' erneut gesendet.
     */
    public function ausfuehren(int $laufId, array $benutzer, string $absenderName, array $eingaben = []): void
    {
        $this->lauf($laufId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        // Ein Lauf wird nur von einem Aufruf zugleich ausgeführt (Doppelklick, Wiederholung): Sperre je Lauf, Status danach neu prüfen.
        $name = 'kbs_wf_' . $this->pdo->query('SELECT DATABASE()')->fetchColumn() . '_' . $laufId;
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([$name]);
        if ((int)$stmt->fetchColumn() !== 1) {
            throw new EingabeFehler('Dieser Workflow wird gerade ausgeführt oder ist bereits abgeschlossen.');
        }
        try {
            $this->ausfuehrenGesperrt($laufId, $benutzer, $absenderName, $eingaben);
        } finally {
            $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    private function ausfuehrenGesperrt(int $laufId, array $benutzer, string $absenderName, array $eingaben): void
    {
        $lauf = $this->lauf($laufId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        if (!in_array($lauf['status'], ['zu_pruefen', 'fehler'], true)) {
            throw new EingabeFehler('Dieser Workflow ist bereits ' . Workflows::STATUS[$lauf['status']] . '.');
        }
        $offen = array_values(array_filter($lauf['schritte'], fn($s) => $s['status'] !== 'erledigt'));
        // Eingaben aller offenen Mailschritte festhalten, bevor der erste Schritt läuft: Nach einem Fehler stehen sie wieder in den Feldern
        foreach ($offen as &$o) {
            if ($o['typ'] === 'chance_anlegen') {
                $neu = $eingaben[$o['schritt']] ?? null;
                if (is_array($neu)) {
                    $o['eingabe'] = self::chanceEingabeBereinigt($neu);
                }
                continue;
            }
            if ($o['typ'] === 'er_buchen') {
                if (is_array($eingaben[$o['schritt']] ?? null)) {
                    $o['eingabe'] = self::buchungsEingabeBereinigt($eingaben[$o['schritt']]);
                }
                continue;
            }
            if ($o['typ'] === 'projekt_anlegen') {
                $neu = $eingaben[$o['schritt']] ?? null;
                if (is_array($neu)) {
                    $o['eingabe'] = self::projektEingabeBereinigt($neu);
                }
                continue;
            }
            if (!in_array($o['typ'], self::MAIL_TYPEN, true)) {
                continue;
            }
            $neu = $eingaben[$o['schritt']] ?? null;
            if (!is_array($neu)) {
                continue;
            }
            $unklar = (string)($o['eingabe']['unklar'] ?? '');
            $o['eingabe'] = self::eingabeBereinigt($neu);
            if ($unklar === '' || ($o['eingabe']['senden'] && ($neu['unklar_gesehen'] ?? '') === $unklar)) {
                continue;
            }
            if ($o['eingabe']['senden']) {
                // Häkchen aus einem Formular, das den Hinweis noch nicht zeigte (z. B. erneut abgeschickt)
                throw new EingabeFehler('Bei einer E-Mail ist unklar, ob sie beim letzten Versuch schon rausging. Bitte im Postfach prüfen und dann neu entscheiden.');
            }
            $o['eingabe']['unklar'] = $unklar;
        }
        unset($o);
        $this->pdo->prepare('UPDATE kbs_workflow_laeufe SET ausgefuehrt_von = ?, ausgefuehrt_am = ? WHERE id = ? AND org_id = ?')
            ->execute([isset($benutzer['id']) ? (int)$benutzer['id'] : null, date('Y-m-d H:i:s'), $laufId, $this->orgId]);
        foreach ($offen as $o) {
            if (in_array($o['typ'], [...self::MAIL_TYPEN, 'projekt_anlegen', 'chance_anlegen', 'er_buchen'], true)) {
                $this->setzeEingabe($laufId, $o['schritt'], $o['eingabe']);
            }
        }
        if ($lauf['bezug'] === null) {
            if ($offen !== []) {
                $this->setzeSchritt($laufId, $offen[0]['schritt'], 'fehler', 'Der Bezug existiert nicht mehr.');
            }
            $this->setzeLauf($laufId, 'fehler');
            return;
        }
        $bezug = $lauf['bezug'] + ['typ' => (string)$lauf['bezug_typ'], 'id' => (int)$lauf['bezug_id']];
        foreach ($offen as $schritt) {
            $def = $lauf['definition']['schritte'][(int)substr($schritt['schritt'], 1) - 1];
            try {
                $r = $this->schritt($laufId, $schritt['schritt'], $lauf['definition'], $def, $bezug, $benutzer, $absenderName, $schritt['eingabe']);
                $this->setzeSchritt($laufId, $schritt['schritt'], $r['status'] ?? 'erledigt', $r['meldung'], $r['verweis_typ'], $r['verweis_id']);
            } catch (Throwable $ex) {
                if (!$ex instanceof EingabeFehler) {
                    error_log('[KBS] Workflow-Schritt ' . $schritt['schritt'] . ' (Lauf ' . $laufId . ') gescheitert: ' . $ex->getMessage());
                }
                $this->setzeSchritt($laufId, $schritt['schritt'], 'fehler', $ex instanceof EingabeFehler ? $ex->getMessage() : 'Technischer Fehler beim Ausführen des Schritts.');
                $this->setzeLauf($laufId, 'fehler');
                return;
            }
        }
        $this->setzeLauf($laufId, 'erledigt');
    }

    /** Verwirft einen noch nicht ausgeführten Lauf. */
    public function verwerfen(int $laufId): void
    {
        $lauf = $this->lauf($laufId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        if (!in_array($lauf['status'], ['zu_pruefen', 'fehler'], true)) {
            throw new EingabeFehler('Nur Workflows, die noch nicht ausgeführt sind, lassen sich verwerfen.');
        }
        $this->setzeLauf($laufId, 'verworfen');
    }

    // ---------- intern ----------

    /** Text mit eingesetzten Platzhaltern (genau einmal); fehlt der Bezug, bleibt die Vorlage stehen. */
    private static function fuellen(string $text, ?array $bezug): string
    {
        if ($bezug === null) {
            return $text;
        }
        // Gespeicherte Bestell-Workflows beginnen noch mit der festen Anrede: durch die des Lieferanten ersetzen
        if (isset($bezug['werte']['{anrede}'])) {
            $text = (string)preg_replace('/^\s*Sehr geehrte Damen und Herren,/u', '{anrede}', $text);
        }
        return WorkflowKatalog::einsetzen($text, $bezug['werte']);
    }

    private static function inTagen(int $tage): string
    {
        return 'in ' . $tage . ($tage === 1 ? ' Tag' : ' Tagen');
    }

    /** Text ohne Zeilenumbrüche (für Betreffzeilen). */
    private static function einzeilig(string $text): string
    {
        return trim((string)preg_replace('/\s*\R\s*/u', ' ', $text));
    }

    /** Betreff mit eingesetzten Platzhaltern: eine Zeile, höchstens 190 Zeichen. */
    private static function betreffZeile(string $vorlage, ?array $bezug): string
    {
        return trim(mb_substr(self::einzeilig(self::fuellen($vorlage, $bezug)), 0, 190));
    }

    /**
     * Eingaben eines Mailschritts in der Form, in der sie gespeichert werden. Gekürzt wird erst ein Zeichen hinter der erlaubten Länge,
     * damit die Prüfung beim Senden zu lange Angaben noch ablehnt statt sie still abzuschneiden. Ohne 'senden' wird nicht gesendet.
     * @return array{an:string,betreff:string,text:string,senden:bool}
     */
    private static function eingabeBereinigt(array $e): array
    {
        $feld = fn(string $k) => is_string($e[$k] ?? null) ? $e[$k] : '';
        return [
            'an' => mb_substr(trim($feld('an')), 0, 321),
            'betreff' => mb_substr(self::einzeilig($feld('betreff')), 0, 191),
            'text' => mb_substr(trim(str_replace("\r\n", "\n", $feld('text'))), 0, 10001),
            'senden' => !empty($e['senden']),
        ];
    }

    /** Gespeicherte Eingaben eines Mailschritts, sonst der Vorschlag aus Vorlage und Bezug. */
    private function mailEingabe(array $schritt, ?string $gespeichert, string $bezugTyp, int $bezugId, ?array $bezug): array
    {
        $e = json_decode((string)$gespeichert, true);
        if (is_array($e)) {
            // Unverändert zurück: erneutes Kürzen oder Trimmen könnte eine zu lange Angabe doch noch durch die Prüfung bringen
            return ['an' => (string)($e['an'] ?? ''), 'betreff' => (string)($e['betreff'] ?? ''), 'text' => (string)($e['text'] ?? ''), 'senden' => !empty($e['senden'])]
                + (empty($e['unklar']) ? [] : ['unklar' => (string)$e['unklar']]);
        }
        return self::eingabeBereinigt([
            'an' => WorkflowKatalog::mailEmpfaenger($this->pdo, $this->orgId, $bezugTyp, $bezugId, $bezug),
            'betreff' => self::betreffZeile((string)($schritt['betreff'] ?? ''), $bezug),
            'text' => self::fuellen((string)($schritt['text'] ?? ''), $bezug),
            'senden' => true,
        ]);
    }

    /** Wie mailEingabe() für die Rechnungsmail: Empfänger und Standardtext kommen von der Rechnung der Chance. */
    private function rechnungsMailEingabe(array $schritt, ?string $gespeichert, int $chanceId, ?array $bezug): array
    {
        if (is_array(json_decode((string)$gespeichert, true))) {
            return $this->mailEingabe($schritt, $gespeichert, 'chance', $chanceId, $bezug);
        }
        $r = $this->chancenRechnung($chanceId);
        $v = $r === null ? ['an' => '', 'betreff' => '', 'text' => ''] : (new Rechnungen($this->pdo, $this->orgId))->mailVorgabe($r);
        $betreff = self::betreffZeile((string)($schritt['betreff'] ?? ''), $bezug);
        $text = self::fuellen((string)($schritt['text'] ?? ''), $bezug);
        return self::eingabeBereinigt(['an' => $v['an'], 'betreff' => $betreff !== '' ? $betreff : $v['betreff'], 'text' => $text !== '' ? $text : $v['text'], 'senden' => true]);
    }

    /** Was beim Stellen passiert, samt allem, was es verhindert: Nummer, Fälligkeit, Forderungsbuchung, Archiv. */
    private function stellenVorschau(int $chanceId): string
    {
        $r = $this->chancenRechnung($chanceId);
        if ($r === null) {
            return 'Achtung: Zur Chance gibt es noch keinen Rechnungsentwurf.';
        }
        if ($r['status'] !== 'entwurf') {
            return 'Die Rechnung ' . $r['nummer'] . ' ist schon gestellt.';
        }
        $rech = new Rechnungen($this->pdo, $this->orgId);
        $zeilen = [];
        $fehlt = $rech->fehlendeAngaben();
        if ($fehlt !== []) {
            $zeilen[] = 'Achtung: Für eine ordnungsgemäße Rechnung fehlen Angaben eurer Organisation: ' . implode(', ', $fehlt) . ' (Einstellungen → Organisation).';
        }
        if ($rech->fibuModus() === 'doppik') {
            $jahr = (new DpJahre($this->pdo, $this->orgId))->fuerDatum($r['datum']);
            if ($jahr !== null && (int)$jahr['gesperrt'] === 1) {
                $zeilen[] = 'Achtung: Das Geschäftsjahr ' . $jahr['jahr'] . ' ist gesperrt – die Forderung kann nicht gebucht werden.';
            }
        }
        $zeilen[] = 'Die Rechnung bekommt die nächste feste Nummer, Datum ' . datumDe($r['datum']) . ', fällig am ' . datumDe($r['faellig_am']) . '. Danach ist sie unveränderlich.';
        foreach ($rech->forderungVorschau($r) as $z) {
            $zeilen[] = 'Buchung ' . $z['konto'] . ' ' . $z['bezeichnung'] . ': ' . ($z['soll'] ? 'Soll ' . Geld::format($z['soll'], true) : 'Haben ' . Geld::format($z['haben'], true));
        }
        $unterlagen = count(array_filter((new Crm($this->pdo, $this->orgId))->unterlagen($chanceId), fn($u) => $u['status'] === 'aktiv'));
        if ($unterlagen > 0) {
            $zeilen[] = 'Unterlagen der Chance im Archiv: ' . $unterlagen . ' (werden nicht erneut abgelegt).';
        }
        return implode("\n", $zeilen);
    }

    /** @return array{meldung:string,verweis_typ:string,verweis_id:int} */
    private function rechnungStellen(array $bezug): array
    {
        $rech = new Rechnungen($this->pdo, $this->orgId);
        $r = $this->chancenRechnung($bezug['id']) ?? throw new EingabeFehler('Zur Chance gibt es keine Rechnung (mehr). Bitte an der Chance „Rechnung erstellen“ wählen.');
        $id = (int)$r['id'];
        if ($r['status'] === 'storniert') {
            throw new EingabeFehler('Die Rechnung ist storniert.');
        }
        if ($r['status'] !== 'entwurf') {
            return ['meldung' => 'Rechnung ' . $r['nummer'] . ' war bereits gestellt.', 'verweis_typ' => 'rechnung', 'verweis_id' => $id];
        }
        $nummer = $rech->stellen($id);
        $meldung = 'Rechnung ' . $nummer . ' gestellt, Fälligkeit ' . datumDe($r['faellig_am']) . '.';
        // Ab hier ist die Rechnung gestellt: Die Zusatzangaben dürfen den Schritt nicht mehr scheitern lassen
        try {
            if ($rech->nachId($id)['forderung_buchung_id'] !== null) {
                $meldung .= ' Forderung in der FIBU gebucht.';
            } elseif ($rech->fibuModus() === 'euer') {
                $meldung .= ' Gebucht wird beim Zahlungseingang (Zuflussprinzip).';
            }
            if (Archiv::fuerOrg($this->pdo, $this->orgId)?->zuBezug('rechnung', $id)) {
                $meldung .= ' PDF im Archiv abgelegt.';
            }
        } catch (Throwable $ex) {
            error_log('[KBS] Workflow: Angaben zur gestellten Rechnung ' . $id . ' gescheitert: ' . $ex->getMessage());
        }
        return ['meldung' => $meldung, 'verweis_typ' => 'rechnung', 'verweis_id' => $id];
    }

    /**
     * Eingaben des Schritts „Projekt anlegen“ in der Form, in der sie gespeichert werden. Gekürzt wird erst ein Zeichen hinter der
     * erlaubten Länge, damit die Prüfung beim Anlegen zu lange Angaben noch ablehnt. Leere Projektleitung = wer ausführt.
     * @return array{name:string,budget:string,start:string,leitung_id:string}
     */
    private static function projektEingabeBereinigt(array $e): array
    {
        $feld = fn(string $k) => is_string($e[$k] ?? null) ? $e[$k] : '';
        $leitung = trim($feld('leitung_id'));
        return ['name' => mb_substr(self::einzeilig($feld('name')), 0, 151), 'budget' => mb_substr(trim($feld('budget')), 0, 31),
            'start' => mb_substr(trim($feld('start')), 0, 11), 'leitung_id' => preg_match('/^\d{1,10}$/', $leitung) ? $leitung : ''];
    }

    /** Gespeicherte Eingaben des Schritts „Projekt anlegen“, sonst der Vorschlag aus der Verkaufschance (Titel, Wert, Projektstart). */
    private function projektEingabe(?string $gespeichert, int $chanceId): array
    {
        $e = json_decode((string)$gespeichert, true);
        if (is_array($e)) {
            return ['name' => (string)($e['name'] ?? ''), 'budget' => (string)($e['budget'] ?? ''), 'start' => (string)($e['start'] ?? ''), 'leitung_id' => (string)($e['leitung_id'] ?? '')];
        }
        $c = (new Crm($this->pdo, $this->orgId))->nachId($chanceId);
        return self::projektEingabeBereinigt(['name' => (string)($c['titel'] ?? ''), 'budget' => $c === null ? '' : Geld::format(Geld::ausDb($c['wert'])),
            'start' => (string)($c['projektstart_am'] ?? '') ?: date('Y-m-d'), 'leitung_id' => '']);
    }

    /**
     * Eingaben des Schritts „Verkaufschance anlegen“ in der Form, in der sie gespeichert werden (gekürzt erst ein Zeichen hinter der Grenze,
     * damit die Prüfung beim Anlegen zu lange Angaben noch ablehnt). Leere Verantwortliche = wer ausführt.
     * @return array{titel:string,wert:string,verantwortlich_id:string}
     */
    private static function chanceEingabeBereinigt(array $e): array
    {
        $feld = fn(string $k) => is_string($e[$k] ?? null) ? $e[$k] : '';
        $v = trim($feld('verantwortlich_id'));
        return ['titel' => mb_substr(self::einzeilig($feld('titel')), 0, 191), 'wert' => mb_substr(trim($feld('wert')), 0, 31),
            'verantwortlich_id' => preg_match('/^\d{1,10}$/', $v) ? $v : ''];
    }

    /** Gespeicherte Eingaben des Schritts „Verkaufschance anlegen“, sonst der Vorschlag „Kampagne – Empfänger“ ohne Wert. */
    private function chanceEingabe(?string $gespeichert, ?array $bezug): array
    {
        $e = json_decode((string)$gespeichert, true);
        if (is_array($e)) {
            return ['titel' => (string)($e['titel'] ?? ''), 'wert' => (string)($e['wert'] ?? ''), 'verantwortlich_id' => (string)($e['verantwortlich_id'] ?? '')];
        }
        $w = $bezug['werte'] ?? [];
        return self::chanceEingabeBereinigt(['titel' => mb_substr(trim(($w['{kampagne}'] ?? '') . ' – ' . ($w['{name}'] ?? ''), ' –'), 0, 190), 'wert' => '', 'verantwortlich_id' => '']);
    }

    /**
     * Legt zum Kampagnen-Empfänger eine Verkaufschance an. Hat ein früherer Lauf schon eine angelegt (und es besteht noch), entsteht keine zweite.
     * @return array{meldung:string,verweis_typ:string,verweis_id:int}
     */
    private function chanceAnlegen(array $bezug, array $eingabe, int $benutzerId): array
    {
        $crm = new Crm($this->pdo, $this->orgId);
        $da = $this->pdo->prepare("SELECT s.verweis_id FROM kbs_workflow_schritte s JOIN kbs_workflow_laeufe l ON l.id = s.lauf_id
            WHERE l.org_id = ? AND l.bezug_typ = 'mkt_empfaenger' AND l.bezug_id = ? AND s.verweis_typ = 'chance' AND s.status = 'erledigt' ORDER BY s.id");
        $da->execute([$this->orgId, $bezug['id']]);
        foreach ($da->fetchAll(PDO::FETCH_COLUMN) as $vorhanden) {
            $c = $crm->nachId((int)$vorhanden);
            if ($c !== null) {
                return ['meldung' => 'Der Empfänger hat schon eine Verkaufschance („' . $c['titel'] . '“); es wurde keine neue angelegt.', 'verweis_typ' => 'chance', 'verweis_id' => (int)$vorhanden];
            }
        }
        if ($bezug['kontakt_id'] === null) {
            throw new EingabeFehler('Der Empfänger ist kein Kontakt mehr – bitte die Verkaufschance im CRM anlegen.');
        }
        $verantwortlich = (int)($eingabe['verantwortlich_id'] ?? 0) ?: $benutzerId;
        $id = $crm->speichern(null, ['titel' => (string)($eingabe['titel'] ?? ''), 'kontakt_id' => (int)$bezug['kontakt_id'], 'phase' => 'neu', 'wert' => (string)($eingabe['wert'] ?? ''),
            'verantwortlich_id' => $verantwortlich > 0 ? $verantwortlich : null, 'notiz' => 'Aus einem Workflow zur Marketing-Kampagne.']);
        return ['meldung' => 'Verkaufschance angelegt: ' . (string)($crm->nachId($id)['titel'] ?? '') . '.', 'verweis_typ' => 'chance', 'verweis_id' => $id];
    }

    /** Angaben zum Schritt „In FIBU buchen“: je nach FIBU Konto und Kategorie oder Aufwands- und Geldkonto. @return array{konto:string,kategorie:string,aufwand:string,geld:string} */
    private static function buchungsEingabeBereinigt(array $e): array
    {
        $feld = fn(string $k) => is_scalar($e[$k] ?? null) ? mb_substr(trim((string)$e[$k]), 0, 20) : '';
        return ['konto' => $feld('konto'), 'kategorie' => $feld('kategorie'), 'aufwand' => $feld('aufwand'), 'geld' => $feld('geld')];
    }

    /** Gespeicherte Eingaben, sonst die zuletzt für diesen Lieferanten benutzten Konten. */
    private function buchungsEingabe(?string $gespeichert, int $rechnungId): array
    {
        $e = json_decode((string)$gespeichert, true);
        if (is_array($e)) {
            return self::buchungsEingabeBereinigt($e);
        }
        $r = (new Eingangsrechnungen($this->pdo, $this->orgId))->nachId($rechnungId);
        return self::buchungsEingabeBereinigt($r === null ? [] : (new Ueberweisungen($this->pdo, $this->orgId))->kontenVorschlag((int)$r['kontakt_id']));
    }

    /** @return array{meldung:string,verweis_typ:string,verweis_id:int,status?:string} */
    private function ueberweisungBuchen(array $bezug, array $eingabe, array $benutzer): array
    {
        $u = new Ueberweisungen($this->pdo, $this->orgId);
        $verweis = ['verweis_typ' => 'eingangsrechnung', 'verweis_id' => $bezug['id']];
        $gebucht = $u->buchen($bezug['id'], array_filter($eingabe, fn($w) => $w !== ''), $benutzer);
        if ($u->fibu() === '') {
            return ['meldung' => 'Ohne FIBU wird nicht gebucht.', 'status' => 'uebersprungen'] + $verweis;
        }
        return ['meldung' => $gebucht ? 'In der FIBU gebucht.' : 'Die Zahlung war schon gebucht.'] + $verweis;
    }

    private function benutzerName(int $id): string
    {
        return (string)((new Benutzer($this->pdo, $this->orgId))->nachId($id)['name'] ?? '(nicht mehr vorhanden)');
    }

    /** Steuersatz, mit dem der Rechnungsentwurf entsteht: Bei Kleinunternehmern setzt Rechnungen immer 0 %, egal was die Vorlage nennt. */
    private function ustVorschau(array $schritt): string
    {
        $org = (new Organisationen($this->pdo))->nachId($this->orgId);
        return (int)($org['kleinunternehmer'] ?? 0) === 1 ? '0 % (Kleinunternehmer)' : (int)($schritt['ust_satz'] ?? 19) . ' %';
    }

    /** @return list<string> Je gesetztem freiwilligen Feld des Schritts „Aufgabe anlegen“ eine Zeile für die Vorschau. */
    private function aufgabeFestlegungen(array $schritt): array
    {
        $zeilen = [];
        if (isset($schritt['faellig_tage'])) {
            $zeilen[] = 'Fällig ' . self::inTagen((int)$schritt['faellig_tage']);
        }
        if (isset($schritt['zustaendig_id'])) {
            $zeilen[] = 'Zuständig: ' . $this->benutzerName((int)$schritt['zustaendig_id']);
        }
        if (isset($schritt['prioritaet'])) {
            $zeilen[] = 'Priorität: ' . (Projekte::PRIORITAETEN[$schritt['prioritaet']] ?? $schritt['prioritaet']);
        }
        return $zeilen;
    }

    /**
     * Teammitglied, an das eine Benachrichtigung geht. Wirft, wenn es gelöscht oder inaktiv ist, bei Personaldaten kein Administrator mehr
     * ist oder keine E-Mail-Adresse hat.
     */
    private function empfaenger(array $schritt, string $ausloeser): array
    {
        $b = (new Benutzer($this->pdo, $this->orgId))->nachId((int)($schritt['empfaenger_id'] ?? 0))
            ?? throw new EingabeFehler('Der Empfänger ist nicht mehr aktiv (gelöscht).');
        $name = (string)$b['name'];
        if ((int)$b['aktiv'] !== 1) {
            throw new EingabeFehler('Der Empfänger ' . $name . ' ist nicht mehr aktiv.');
        }
        if (WorkflowKatalog::nurAdmins('benachrichtigung', 'empfaenger_id', WorkflowKatalog::ausloeser($ausloeser) ?? []) && $b['rolle'] !== 'admin') {
            throw new EingabeFehler($name . ' ist kein Administrator mehr. Benachrichtigungen zu Personaldaten gehen nur an Administratoren.');
        }
        if (!filter_var(trim((string)$b['email']), FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler($name . ' hat keine E-Mail-Adresse.');
        }
        return $b;
    }

    /** Zeile für die Vorschau, wenn die Benachrichtigung beim Ausführen am Empfänger scheitern würde, sonst leer. */
    private function empfaengerWarnung(array $schritt, string $ausloeser): string
    {
        try {
            $this->empfaenger($schritt, $ausloeser);
            return '';
        } catch (EingabeFehler $ex) {
            return "\nAchtung: " . $ex->getMessage();
        }
    }

    /** Vorschau eines Schritts für die Laufansicht: Text mit eingesetzten Platzhaltern und die Festlegungen der Vorlage. */
    private function vorschau(array $schritt, ?array $bezug, string $ausloeser = ''): string
    {
        $fuelle = fn(string $t) => self::fuellen($t, $bezug);
        return match ((string)($schritt['typ'] ?? '')) {
            'aufgabe' => implode("\n", [$fuelle((string)($schritt['titel'] ?? '')), ...$this->aufgabeFestlegungen($schritt)]),
            'mail_entwurf', 'mail_senden' => $fuelle((string)($schritt['betreff'] ?? '')) . "\n\n" . $fuelle((string)($schritt['text'] ?? '')),
            'benachrichtigung' => 'An: ' . $this->benutzerName((int)($schritt['empfaenger_id'] ?? 0)) . $this->empfaengerWarnung($schritt, $ausloeser) . "\nBetreff: " . self::betreffZeile((string)($schritt['betreff'] ?? ''), $bezug)
                . "\n\n" . $fuelle((string)($schritt['text'] ?? '')),
            'chance_schritt' => $fuelle((string)($schritt['text'] ?? '')) . "\n" . self::inTagen((int)($schritt['tage'] ?? 0)),
            'rechnung_aus_chance' => 'Legt beim Auslösen den Rechnungsentwurf aus der Verkaufschance an.',
            'er_bezahlt' => 'Setzt die Rechnung auf „bezahlt“ (Ausführungsdatum, überwiesener Betrag).',
            'er_buchen' => 'Bucht die Zahlung in der FIBU mit den gewählten Konten.',
            'bestellung_vermerkt' => 'Setzt die Bestellung auf „bestellt“, wenn in diesem Lauf eine E-Mail gesendet wurde.',
            'chance_anlegen' => 'Legt zum Empfänger eine Verkaufschance in der Phase „Neu“ an (Verantwortlich: wer ausführt, sofern nicht geändert).',
            'projekt_anlegen' => 'Legt aus der Verkaufschance ein Kundenprojekt an (Status „geplant“, Projektleitung: wer ausführt, sofern nicht geändert).',
            'rechnung_entwurf' => implode("\n", [
                'Betreff: ' . $fuelle((string)($schritt['betreff'] ?? '')),
                'Position: ' . $fuelle((string)($schritt['positionstext'] ?? '')),
                'Betrag: ' . (isset($schritt['betrag']) ? $schritt['betrag'] . ' € netto' : 'Wert der Chance'),
                'Umsatzsteuer: ' . $this->ustVorschau($schritt),
                'Zahlbar ' . self::inTagen((int)($schritt['faellig_tage'] ?? 14)),
            ]),
            default => $fuelle((string)($schritt['text'] ?? '')),
        };
    }

    /**
     * Führt einen Schritt aus. $eingabe: Angaben aus der Laufansicht (nur „E-Mail senden“). Ohne 'status' gilt der Schritt als erledigt.
     * @return array{meldung:string,verweis_typ:?string,verweis_id:?int,status?:string}
     */
    private function schritt(int $laufId, string $nr, array $def, array $schritt, array $bezug, array $benutzer, string $absender, ?array $eingabe): array
    {
        $typ = (string)($schritt['typ'] ?? '');
        $app = WorkflowKatalog::SCHRITTE[$typ]['app'] ?? null;
        if ($app !== null) {
            $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new EingabeFehler('Organisation nicht gefunden.');
            if (!Apps::an(Apps::mitBenutzer($org, $benutzer), $app)) {
                throw new EingabeFehler('Die App „' . (Apps::SCHALTBAR[$app][0] ?? $app) . '“ ist nicht freigeschaltet oder für Sie gesperrt.');
            }
        }
        $benutzerId = (int)($benutzer['id'] ?? 0);
        switch ($typ) {
            case 'hinweis':
                return ['meldung' => $this->vorschau($schritt, $bezug), 'verweis_typ' => null, 'verweis_id' => null];
            case 'notiz_kontakt':
                if ($bezug['kontakt_id'] === null) {
                    throw new EingabeFehler('Der Bezug hat keinen Kontakt.');
                }
                $text = $this->vorschau($schritt, $bezug);
                $id = (new Crm($this->pdo, $this->orgId))->aktivitaetAnlegen(['kontakt_id' => $bezug['kontakt_id'], 'art' => 'notiz', 'text' => $text], $benutzerId);
                return ['meldung' => 'Notiz angelegt: ' . $text, 'verweis_typ' => 'aktivitaet', 'verweis_id' => $id];
            case 'aufgabe':
                $titel = mb_substr(self::fuellen((string)($schritt['titel'] ?? ''), $bezug), 0, 190); // aufgabeSpeichern erlaubt höchstens 190 Zeichen
                // Ohne Angaben in der Vorlage: ohne Fälligkeit, zuständig ist, wer den Lauf ausführt, Priorität „normal“
                $zustaendig = $benutzerId;
                if (isset($schritt['zustaendig_id'])) {
                    $zustaendig = (int)$schritt['zustaendig_id'];
                    $b = (new Benutzer($this->pdo, $this->orgId))->nachId($zustaendig);
                    if ($b === null || (int)$b['aktiv'] !== 1) {
                        throw new EingabeFehler('Die zuständige Person' . ($b === null ? '' : ' ' . $b['name']) . ' ist nicht mehr aktiv' . ($b === null ? ' (gelöscht).' : '.'));
                    }
                }
                $faellig = isset($schritt['faellig_tage']) ? date('Y-m-d', strtotime('+' . (int)$schritt['faellig_tage'] . ' days')) : '';
                $id = (new Projekte($this->pdo, $this->orgId))->aufgabeSpeichern(null, ['projekt_id' => (int)($schritt['projekt_id'] ?? 0), 'titel' => $titel,
                    'faellig_am' => $faellig, 'prioritaet' => (string)($schritt['prioritaet'] ?? 'normal'), 'zustaendig_id' => $zustaendig]);
                return ['meldung' => 'Aufgabe angelegt: ' . $titel, 'verweis_typ' => 'aufgabe', 'verweis_id' => $id];
            case 'mail_entwurf':
                // Nur ein Entwurf als Schrittmeldung (Betreff, Leerzeile, Text); es wird nichts gesendet.
                return ['meldung' => $this->vorschau($schritt, $bezug), 'verweis_typ' => null, 'verweis_id' => null];
            case 'mail_senden':
                if ($bezug['typ'] === 'rechnung' && ($def['ausloeser'] ?? '') !== 'rechnung_bezahlt'
                    && ((new Rechnungen($this->pdo, $this->orgId))->nachId((int)$bezug['id'])['status'] ?? '') === 'bezahlt') {
                    // Zwischen Auslösen und Ausführen bezahlt (z. B. Zahlungserinnerung); nur der Dank für die Zahlung geht noch raus
                    return ['meldung' => 'Nicht gesendet: Die Rechnung ist inzwischen bezahlt.', 'verweis_typ' => 'rechnung', 'verweis_id' => (int)$bezug['id'], 'status' => 'uebersprungen'];
                }
                return $this->mailSenden($laufId, $nr, $eingabe ?? [], $bezug, $benutzer, $absender);
            case 'benachrichtigung':
                return $this->benachrichtigung($laufId, $def, $schritt, $bezug);
            case 'chance_schritt':
                return $this->chanceSchritt($schritt, $bezug, $benutzerId);
            case 'rechnung_entwurf':
                return $this->rechnungsentwurf($schritt, $bezug);
            case 'rechnung_aus_chance':
                $rid = (new Rechnungen($this->pdo, $this->orgId))->ausChance($bezug['id']);
                return ['meldung' => 'Entwurf liegt vor – Positionen und Empfänger lassen sich vor dem Ausführen bearbeiten.', 'verweis_typ' => 'rechnung', 'verweis_id' => $rid];
            case 'rechnung_stellen':
                return $this->rechnungStellen($bezug);
            case 'rechnung_senden':
                return $this->mailSenden($laufId, $nr, $eingabe ?? [], $bezug, $benutzer, $absender, true);
            case 'chance_anlegen':
                return $this->chanceAnlegen($bezug, $eingabe ?? [], $benutzerId);
            case 'projekt_anlegen':
                return $this->projektAnlegen($bezug, $eingabe ?? [], $benutzerId);
            case 'bestellung_vermerkt':
                return $this->bestellungVermerken($laufId, $def, $bezug);
            case 'er_bezahlt':
                $neu = (new Ueberweisungen($this->pdo, $this->orgId))->markieren($bezug['id']);
                return ['meldung' => $neu ? 'Rechnung als bezahlt markiert.' : 'Die Rechnung war schon als bezahlt markiert.', 'verweis_typ' => 'eingangsrechnung', 'verweis_id' => $bezug['id']];
            case 'er_buchen':
                return $this->ueberweisungBuchen($bezug, $eingabe ?? [], $benutzer);
        }
        throw new EingabeFehler('Der Schritt-Typ „' . (string)($schritt['typ'] ?? '') . '“ ist unbekannt.');
    }

    /**
     * Sendet die Mail eines Mailschritts an genau eine Adresse (vom Postfach des Handelnden, sonst der Organisation), ohne Anhänge;
     * mit $mitRechnung die Rechnung der Chance als PDF (samt ihren Anhängen).
     * @return array{meldung:string,verweis_typ:?string,verweis_id:?int,status?:string}
     */
    private function mailSenden(int $laufId, string $nr, array $eingabe, array $bezug, array $benutzer, string $absender, bool $mitRechnung = false): array
    {
        $r = null;
        if ($mitRechnung) {
            $r = $this->chancenRechnung($bezug['id']) ?? throw new EingabeFehler('Zur Chance gibt es keine Rechnung (mehr).');
            if ($r['versendet_am'] !== null) {
                return ['meldung' => 'Die Rechnung wurde schon am ' . date('d.m.Y', strtotime((string)$r['versendet_am'])) . ' an ' . $r['versendet_an'] . ' gesendet.', 'verweis_typ' => 'rechnung', 'verweis_id' => (int)$r['id']];
            }
        }
        if ($r !== null && $r['status'] === 'bezahlt') {
            return ['meldung' => 'Nicht gesendet: Die Rechnung ist schon bezahlt.', 'verweis_typ' => 'rechnung', 'verweis_id' => (int)$r['id'], 'status' => 'uebersprungen'];
        }
        if (empty($eingabe['senden'])) {
            $grund = isset($eingabe['unklar']) ? 'Nicht erneut gesendet: Beim letzten Versuch blieb offen, ob die Mail schon rausging. Bitte im Postfach prüfen.' : 'Nicht gesendet (Häkchen entfernt).';
            return ['meldung' => $grund, 'verweis_typ' => null, 'verweis_id' => null, 'status' => 'uebersprungen'];
        }
        $an = (string)($eingabe['an'] ?? '');
        if (!filter_var($an, FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Bitte genau eine gültige E-Mail-Adresse als Empfänger angeben.');
        }
        $betreff = (string)($eingabe['betreff'] ?? '');
        if ($betreff === '' || mb_strlen($betreff) > 190) {
            throw new EingabeFehler('Bitte einen Betreff angeben (höchstens 190 Zeichen).');
        }
        $text = (string)($eingabe['text'] ?? '');
        if (trim($text) === '' || mb_strlen($text) > 10000) {
            throw new EingabeFehler('Bitte einen Text für die E-Mail angeben (höchstens 10.000 Zeichen).');
        }
        $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new EingabeFehler('Organisation nicht gefunden.');
        // Vor dem Versand vermerken, dass der Ausgang offen ist, und das Häkchen entfernen: Bricht der Server ab oder lässt sich „erledigt“
        // nicht speichern, sendet „Erneut versuchen“ die Mail nicht ungefragt noch einmal. Ein gemeldeter Versandfehler nimmt das zurück.
        unset($eingabe['unklar']);
        $this->setzeEingabe($laufId, $nr, ['senden' => false, 'unklar' => bin2hex(random_bytes(8))] + $eingabe);
        try {
            if ($r !== null) {
                (new Rechnungen($this->pdo, $this->orgId))->perMailSenden((int)$r['id'], $an, $betreff, $text, (int)($benutzer['id'] ?? 0), $absender);
            } else {
                MarketingMail::geschaeftlichSenden($org, $absender, $an, '', $betreff, $text, [], (int)($benutzer['id'] ?? 0));
            }
        } catch (PDOException $ex) {
            throw $ex; // Datenbankfehler nach dem Versand: Der Ausgang bleibt als offen vermerkt
        } catch (EingabeFehler $ex) {
            $this->setzeEingabe($laufId, $nr, $eingabe);
            throw $ex; // z. B. kein Postfach eingerichtet: Die Meldung nennt schon den Weg in die Einstellungen
        } catch (RuntimeException $ex) {
            $this->setzeEingabe($laufId, $nr, $eingabe);
            error_log('[KBS] Workflow-E-Mail (Lauf ' . $laufId . ') nicht gesendet: ' . $ex->getMessage());
            throw new EingabeFehler('Die E-Mail konnte nicht gesendet werden: ' . $ex->getMessage());
        }
        // Ab hier ist die Mail raus: Nichts darf den Schritt mehr scheitern lassen, sonst würde „Erneut versuchen“ sie noch einmal senden
        if ($r !== null) { // den Verlaufseintrag an der Chance schreibt schon perMailSenden()
            $alsWas = (new ERechnung($this->pdo, $this->orgId))->erhaelt($r) ? 'PDF und XRechnung' : 'PDF';
            return ['meldung' => 'Rechnung als ' . $alsWas . ' an ' . $an . ' gesendet.', 'verweis_typ' => 'rechnung', 'verweis_id' => (int)$r['id']];
        }
        try {
            $this->mailImVerlauf($bezug, $benutzer, 'E-Mail an ' . $an . ' gesendet: ' . $betreff . "\n\n" . $text);
        } catch (Throwable $ex) {
            error_log('[KBS] Workflow-E-Mail (Lauf ' . $laufId . ') gesendet, Verlaufseintrag gescheitert: ' . $ex->getMessage());
        }
        return ['meldung' => 'E-Mail an ' . $an . ' gesendet: ' . $betreff, 'verweis_typ' => null, 'verweis_id' => null];
    }

    /** Verlaufseintrag „E-Mail“ an der Chance (App CRM), sonst am Kontakt des Bezugs (App Kontakte); ohne beides keiner. */
    private function mailImVerlauf(array $bezug, array $benutzer, string $text): void
    {
        $org = Apps::mitBenutzer((new Organisationen($this->pdo))->nachId($this->orgId) ?? [], $benutzer);
        if ($bezug['typ'] === 'chance' && Apps::an($org, 'crm')) {
            $ziel = ['chance_id' => $bezug['id']];
        } elseif ($bezug['kontakt_id'] !== null && Apps::an($org, 'kontakte')) {
            $ziel = ['kontakt_id' => $bezug['kontakt_id']];
        } else {
            return;
        }
        (new Crm($this->pdo, $this->orgId))->aktivitaetAnlegen($ziel + ['art' => 'mail', 'text' => mb_substr($text, 0, 5000)], (int)($benutzer['id'] ?? 0));
    }

    /**
     * Systemmail der Suite an ein Teammitglied mit Link zum Lauf. Empfänger und bei Personaldaten seine Rolle werden hier erneut geprüft.
     * @return array{meldung:string,verweis_typ:null,verweis_id:null}
     */
    private function benachrichtigung(int $laufId, array $def, array $schritt, array $bezug): array
    {
        $b = $this->empfaenger($schritt, (string)($def['ausloeser'] ?? ''));
        $name = (string)$b['name'];
        $email = trim((string)$b['email']);
        $betreff = self::betreffZeile((string)($schritt['betreff'] ?? ''), $bezug);
        $text = trim(self::fuellen((string)($schritt['text'] ?? ''), $bezug));
        if ($betreff === '' || $text === '') {
            throw new EingabeFehler('Betreff oder Nachricht sind nach dem Einsetzen der Platzhalter leer.');
        }
        $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new EingabeFehler('Organisation nicht gefunden.');
        try {
            Mail::senden($email, $name, [
                'betreff' => $betreff,
                'anrede' => 'Guten Tag ' . $name . ',',
                'text' => $text,
                'knopf' => ['text' => 'Workflow ansehen', 'url' => absoluteUrl('workflows/eigener-lauf.php', ['id' => $laufId])],
                'nachsatz' => 'Diese Benachrichtigung kommt aus einem Workflow der Organisation „' . $org['name'] . '“.',
                'gruss' => 'Viele Grüße',
                'absender' => 'Ihre KI Business Suite',
                'von' => Mail::noreply(),
            ]);
        } catch (RuntimeException $ex) {
            error_log('[KBS] Workflow-Benachrichtigung (Lauf ' . $laufId . ') nicht gesendet: ' . $ex->getMessage());
            throw new EingabeFehler('Die Benachrichtigung konnte nicht gesendet werden.');
        }
        return ['meldung' => 'Benachrichtigung an ' . $name . ' gesendet: ' . $betreff, 'verweis_typ' => null, 'verweis_id' => null];
    }

    /** @return array{meldung:string,verweis_typ:string,verweis_id:int} */
    private function chanceSchritt(array $schritt, array $bezug, int $benutzerId): array
    {
        $text = trim(mb_substr(self::fuellen((string)($schritt['text'] ?? ''), $bezug), 0, 190));
        if ($text === '') {
            throw new EingabeFehler('Der Text des nächsten Schritts ist nach dem Einsetzen der Platzhalter leer.');
        }
        $am = date('Y-m-d', strtotime('+' . (int)($schritt['tage'] ?? 0) . ' days'));
        $crm = new Crm($this->pdo, $this->orgId);
        $crm->naechsterSchrittSetzen($bezug['id'], $text, $am, $benutzerId ?: null);
        $meldung = 'Nächster Schritt gesetzt: ' . $text . ' (fällig am ' . datumDe($am) . ').';
        $phase = (string)($crm->nachId($bezug['id'])['phase'] ?? '');
        if (!in_array($phase, Crm::OFFEN, true)) {
            $meldung .= ' Hinweis: Die Chance steht auf „' . (Crm::PHASEN[$phase][0] ?? $phase) . '“. Der Schritt erscheint nicht in den offenen Listen (Board und nächste Schritte auf der Übersicht), und „Nächster Schritt überfällig“ greift dort nicht.';
        }
        return ['meldung' => $meldung, 'verweis_typ' => 'chance', 'verweis_id' => $bezug['id']];
    }

    /**
     * Vermerkt die Bestellung als „bestellt“, aber nur, wenn in diesem Lauf eine Mail tatsächlich gesendet wurde und sie noch „freigegeben“ ist.
     * @return array{meldung:string,verweis_typ:?string,verweis_id:?int,status?:string}
     */
    private function bestellungVermerken(int $laufId, array $def, array $bezug): array
    {
        $mailSchritte = [];
        foreach (array_values($def['schritte']) as $i => $s) {
            if (($s['typ'] ?? '') === 'mail_senden') {
                $mailSchritte[] = 's' . ($i + 1);
            }
        }
        $gesendet = false;
        if ($mailSchritte !== []) {
            $stmt = $this->pdo->prepare('SELECT schritt FROM kbs_workflow_schritte WHERE lauf_id = ? AND org_id = ? AND status = \'erledigt\'');
            $stmt->execute([$laufId, $this->orgId]);
            $gesendet = array_intersect($stmt->fetchAll(PDO::FETCH_COLUMN), $mailSchritte) !== [];
        }
        if (!$gesendet) {
            return ['meldung' => 'Nicht vermerkt, weil in diesem Lauf keine Mail gesendet wurde.', 'verweis_typ' => null, 'verweis_id' => null, 'status' => 'uebersprungen'];
        }
        $best = new Bestellungen($this->pdo, $this->orgId);
        $b = $best->nachId($bezug['id']) ?? throw new EingabeFehler('Bestellung nicht gefunden.');
        if ($b['status'] !== 'freigegeben') {
            return ['meldung' => 'Nicht vermerkt: Die Bestellung steht auf „' . (Bestellungen::STATUS[$b['status']] ?? $b['status']) . '“, nicht auf „Freigegeben“.',
                'verweis_typ' => 'bestellung', 'verweis_id' => $bezug['id'], 'status' => 'uebersprungen'];
        }
        $best->bestellt($bezug['id']);
        return ['meldung' => 'Bestellung ' . $b['nummer'] . ' als bestellt vermerkt.', 'verweis_typ' => 'bestellung', 'verweis_id' => $bezug['id']];
    }

    /**
     * Legt aus der Verkaufschance ein Kundenprojekt an. Hat ein früherer Lauf schon eines angelegt (und es besteht noch), entsteht kein zweites.
     * @return array{meldung:string,verweis_typ:string,verweis_id:int}
     */
    private function projektAnlegen(array $bezug, array $eingabe, int $benutzerId): array
    {
        $proj = new Projekte($this->pdo, $this->orgId);
        $da = $this->pdo->prepare("SELECT s.verweis_id FROM kbs_workflow_schritte s JOIN kbs_workflow_laeufe l ON l.id = s.lauf_id
            WHERE l.org_id = ? AND l.bezug_typ = 'chance' AND l.bezug_id = ? AND s.verweis_typ = 'projekt' AND s.status = 'erledigt' ORDER BY s.id");
        $da->execute([$this->orgId, $bezug['id']]);
        foreach ($da->fetchAll(PDO::FETCH_COLUMN) as $vorhanden) {
            $p = $proj->kurzinfo((int)$vorhanden);
            if ($p !== null) {
                return ['meldung' => 'Die Chance hat schon ein Projekt („' . $p['name'] . '“); es wurde kein neues angelegt.', 'verweis_typ' => 'projekt', 'verweis_id' => (int)$vorhanden];
            }
        }
        (new Crm($this->pdo, $this->orgId))->nachId($bezug['id']) ?? throw new EingabeFehler('Verkaufschance nicht gefunden.');
        $leitung = (int)($eingabe['leitung_id'] ?? 0) ?: $benutzerId;
        $id = $proj->speichern(null, ['name' => (string)($eingabe['name'] ?? ''), 'kontakt_id' => $bezug['kontakt_id'], 'projektart' => 'kunde', 'status' => 'geplant',
            'phase' => 'initiierung', 'prioritaet' => 'mittel', 'start' => (string)($eingabe['start'] ?? ''), 'budget' => (string)($eingabe['budget'] ?? ''),
            'stundensatz' => '0', 'leitung_id' => $leitung > 0 ? $leitung : '']);
        $neu = $proj->nachId($id);
        return ['meldung' => 'Projekt angelegt: ' . $neu['name'] . ' (' . $neu['kuerzel'] . ').', 'verweis_typ' => 'projekt', 'verweis_id' => $id];
    }

    /**
     * Legt einen Rechnungsentwurf mit einer Position an (gestellt wird von Hand). Je Verkaufschance bleibt es bei einer Rechnung.
     * @return array{meldung:string,verweis_typ:string,verweis_id:int}
     */
    private function rechnungsentwurf(array $schritt, array $bezug): array
    {
        $rech = new Rechnungen($this->pdo, $this->orgId);
        $crm = new Crm($this->pdo, $this->orgId);
        $chance = null;
        if ($bezug['typ'] === 'chance') {
            $chance = $crm->nachId($bezug['id']) ?? throw new EingabeFehler('Verkaufschance nicht gefunden.');
            $da = $chance['rechnung_id'] === null ? null : $rech->nachId((int)$chance['rechnung_id']);
            if ($da !== null) {
                return ['meldung' => 'Die Chance hat schon eine Rechnung (' . ($da['nummer'] ?: 'Entwurf') . '); es wurde keine neue angelegt.',
                    'verweis_typ' => 'rechnung', 'verweis_id' => (int)$da['id']];
            }
        }
        $kontaktId = $bezug['kontakt_id'] ?? $chance['ansprechpartner_id'] ?? null;
        if ($kontaktId === null) {
            throw new EingabeFehler('Der Bezug hat keinen Kontakt.');
        }
        $cent = isset($schritt['betrag']) ? Geld::parse((string)$schritt['betrag']) : Geld::ausDb($chance['wert'] ?? 0);
        if ($cent <= 0) {
            throw new EingabeFehler('Kein Betrag: Im Schritt ist keiner angegeben und die Verkaufschance hat keinen Wert.');
        }
        $betreff = mb_substr(self::fuellen((string)($schritt['betreff'] ?? ''), $bezug), 0, 190);
        $daten = ['kontakt_id' => (int)$kontaktId, 'datum' => date('Y-m-d'), 'betreff' => $betreff, 'chance_id' => $chance === null ? null : $bezug['id']];
        if (isset($schritt['faellig_tage'])) {
            $daten['faellig_tage'] = (int)$schritt['faellig_tage'];
        }
        // Entwurf und Verknüpfung gemeinsam: Sonst bliebe bei einem Fehler ein loser Entwurf liegen und „Erneut versuchen“ legte einen zweiten an
        $this->pdo->beginTransaction();
        try {
            $id = $rech->entwurfSpeichern(null, $daten, [['text' => mb_substr(self::fuellen((string)($schritt['positionstext'] ?? ''), $bezug), 0, 255),
                'menge' => '1', 'einheit' => 'pauschal', 'einzelpreis' => $cent, 'ust_satz' => (int)($schritt['ust_satz'] ?? 19)]]);
            if ($chance !== null) {
                $crm->setzeRechnung($bezug['id'], $id);
            }
            $this->pdo->commit();
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        }
        return ['meldung' => 'Rechnungsentwurf angelegt: ' . $rech->nachId($id)['betreff'] . ' (' . Geld::format($cent, true) . ' netto).',
            'verweis_typ' => 'rechnung', 'verweis_id' => $id];
    }

    private function setzeSchritt(int $laufId, string $schritt, string $status, string $meldung = '', ?string $verweisTyp = null, ?int $verweisId = null): void
    {
        $this->pdo->prepare('UPDATE kbs_workflow_schritte SET status = ?, meldung = ?, verweis_typ = ?, verweis_id = ?, zeitpunkt = ? WHERE lauf_id = ? AND schritt = ? AND org_id = ?')
            ->execute([$status, Tresor::zu($this->orgId, mb_substr($meldung, 0, 8000)), $verweisTyp, $verweisId, date('Y-m-d H:i:s'), $laufId, $schritt, $this->orgId]);
    }

    private function setzeEingabe(int $laufId, string $schritt, array $eingabe): void
    {
        $json = json_encode($eingabe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $this->pdo->prepare('UPDATE kbs_workflow_schritte SET eingabe = ? WHERE lauf_id = ? AND schritt = ? AND org_id = ?')
            ->execute([Tresor::zu($this->orgId, $json), $laufId, $schritt, $this->orgId]);
    }

    private function setzeLauf(int $laufId, string $status): void
    {
        $this->pdo->prepare('UPDATE kbs_workflow_laeufe SET status = ? WHERE id = ? AND org_id = ?')->execute([$status, $laufId, $this->orgId]);
    }
}
