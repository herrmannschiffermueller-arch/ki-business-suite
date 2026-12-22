<?php
declare(strict_types=1);

/**
 * Workflows je Organisation: Ein Auslöser (z. B. Verkaufschance auf „Gewonnen“ gesetzt) legt einen Lauf an, der zur
 * Kontrolle angezeigt wird. Ausgeführt wird erst nach „Workflow ausführen“; danach steht das Ergebnis jedes
 * Schritts (erledigt, übersprungen mit Grund, Fehler) mit Verweis auf Rechnung, Buchung oder Archiv-Eintrag im Lauf.
 *
 * - Je Auslöser und Bezug gibt es höchstens einen Lauf (ein erneuter Gewinn derselben Chance legt keinen zweiten an).
 * - Alle Schritte sind wiederholbar: Nach einem Fehler setzt „Erneut versuchen“ dort fort, Erledigtes bleibt erledigt.
 * - Neue Workflows: Eintrag in DEFINITIONEN und Schrittlogik in ausfuehren() bzw. pruefen().
 */
final class Workflows
{
    /** Workflow => Name, Bezugstyp, Schritte in Anzeige-Reihenfolge (Schlüssel => Bezeichnung). */
    public const DEFINITIONEN = [
        'chance_gewonnen' => [
            'name' => 'Verkaufschance gewonnen → Rechnung',
            'ausloeser' => 'Verkaufschance auf „Gewonnen“ (100 %) gesetzt',
            'bezug' => 'chance',
            'schritte' => [
                'entwurf' => 'Rechnungsentwurf erstellt',
                'stellen' => 'Rechnung gestellt',
                'buchen' => 'In der FIBU gebucht',
                'mail' => 'Per E-Mail an den Kunden versendet',
                'archiv' => 'Im Archiv abgelegt',
            ],
        ],
    ];

    public const STATUS = ['zu_pruefen' => 'zu prüfen', 'erledigt' => 'erledigt', 'fehler' => 'Fehler', 'verworfen' => 'verworfen'];
    public const SCHRITT_STATUS = ['geplant' => 'geplant', 'erledigt' => 'erledigt', 'uebersprungen' => 'übersprungen', 'fehler' => 'Fehler'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Darf der Workflow „Chance gewonnen“ für diese Organisation bzw. diesen Benutzer laufen? ($org mit Benutzerrechten) */
    public static function chanceGewonnenAktiv(array $org): bool
    {
        return Apps::an($org, 'crm') && Apps::an($org, 'rechnungen');
    }

    /**
     * Auslöser: legt den Lauf an und erstellt gleich den Rechnungsentwurf (harmlos, damit er in der Kontrollansicht
     * gezeigt und bearbeitet werden kann). Gibt die ID des anzuzeigenden Laufs zurück – auch die eines bestehenden,
     * noch nicht ausgeführten Laufs –, null wenn der Lauf schon erledigt oder verworfen ist.
     */
    public function ausloesen(string $workflow, int $bezugId, int $benutzerId): ?int
    {
        $def = self::DEFINITIONEN[$workflow] ?? throw new InvalidArgumentException('Unbekannter Workflow.');
        $stmt = $this->pdo->prepare('SELECT id, status FROM kbs_workflow_laeufe WHERE org_id = ? AND workflow = ? AND bezug_typ = ? AND bezug_id = ?');
        $stmt->execute([$this->orgId, $workflow, $def['bezug'], $bezugId]);
        if ($da = $stmt->fetch()) {
            return in_array($da['status'], ['zu_pruefen', 'fehler'], true) ? (int)$da['id'] : null;
        }
        $this->pdo->prepare('INSERT INTO kbs_workflow_laeufe (org_id, workflow, bezug_typ, bezug_id, status, ausgeloest_von, ausgeloest_am) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $workflow, $def['bezug'], $bezugId, 'zu_pruefen', $benutzerId, date('Y-m-d H:i:s')]);
        $laufId = (int)$this->pdo->lastInsertId();
        $neu = $this->pdo->prepare('INSERT INTO kbs_workflow_schritte (org_id, lauf_id, schritt, status) VALUES (?, ?, ?, ?)');
        foreach (array_keys($def['schritte']) as $schritt) {
            $neu->execute([$this->orgId, $laufId, $schritt, 'geplant']);
        }
        if (!$this->entwurf($laufId, $bezugId)) {
            $this->setzeLauf($laufId, 'fehler');
        }
        return $laufId;
    }

    /** Lauf mit Schritten (Schlüssel = Schritt, in Anzeige-Reihenfolge), Name des Workflows und Benutzernamen; sonst null. */
    public function lauf(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT l.*, a.name AS ausgeloest_name, f.name AS ausgefuehrt_name FROM kbs_workflow_laeufe l
            LEFT JOIN kbs_benutzer a ON a.id = l.ausgeloest_von LEFT JOIN kbs_benutzer f ON f.id = l.ausgefuehrt_von WHERE l.id = ? AND l.org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $l = $stmt->fetch();
        if (!$l || !isset(self::DEFINITIONEN[$l['workflow']])) {
            return null;
        }
        $s = $this->pdo->prepare('SELECT * FROM kbs_workflow_schritte WHERE lauf_id = ? AND org_id = ?');
        $s->execute([$id, $this->orgId]);
        $vorhanden = [];
        foreach ($s->fetchAll() as $z) {
            $vorhanden[$z['schritt']] = $z;
        }
        $l['definition'] = self::DEFINITIONEN[$l['workflow']];
        $l['schritte'] = [];
        foreach ($l['definition']['schritte'] as $schritt => $name) {
            $l['schritte'][$schritt] = ($vorhanden[$schritt] ?? ['schritt' => $schritt, 'status' => 'geplant', 'meldung' => null, 'verweis_typ' => null, 'verweis_id' => null, 'zeitpunkt' => null])
                + ['name' => $name];
        }
        return $l;
    }

    /** Alle Läufe, die zu prüfenden und fehlgeschlagenen zuerst; je Lauf mit 'bezug_titel' (Titel der Chance). */
    public function liste(int $grenze = 200): array
    {
        $stmt = $this->pdo->prepare("SELECT l.*, a.name AS ausgeloest_name FROM kbs_workflow_laeufe l LEFT JOIN kbs_benutzer a ON a.id = l.ausgeloest_von
            WHERE l.org_id = ? AND l.workflow = 'chance_gewonnen' ORDER BY FIELD(l.status, 'zu_pruefen', 'fehler', 'erledigt', 'verworfen'), l.ausgeloest_am DESC, l.id DESC LIMIT " . max(1, $grenze));
        $stmt->execute([$this->orgId]);
        $crm = new Crm($this->pdo, $this->orgId);
        return array_map(function (array $l) use ($crm) {
            $c = $l['bezug_typ'] === 'chance' ? $crm->nachId((int)$l['bezug_id']) : null;
            $l['bezug_titel'] = $c !== null ? $c['titel'] . (Crm::firmaName($c) !== '' ? ' · ' . Crm::firmaName($c) : '') : '(gelöscht)';
            $l['name'] = self::DEFINITIONEN[$l['workflow']]['name'] ?? $l['workflow'];
            return $l;
        }, $stmt->fetchAll());
    }

    /** ID und Status des Laufs zu einem Bezug (z. B. einer Verkaufschance) oder null. */
    public function laufZuBezug(string $workflow, int $bezugId): ?array
    {
        $def = self::DEFINITIONEN[$workflow] ?? throw new InvalidArgumentException('Unbekannter Workflow.');
        $stmt = $this->pdo->prepare('SELECT id, status FROM kbs_workflow_laeufe WHERE org_id = ? AND workflow = ? AND bezug_typ = ? AND bezug_id = ?');
        $stmt->execute([$this->orgId, $workflow, $def['bezug'], $bezugId]);
        return $stmt->fetch() ?: null;
    }

    /** Anzahl der Läufe, die auf Prüfung warten oder fehlgeschlagen sind (Hinweis auf dem Dashboard und im Menü). */
    public function anzahlOffen(): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = ? AND status IN ('zu_pruefen', 'fehler') AND workflow NOT LIKE 'def\\_%'");
        $stmt->execute([$this->orgId]);
        return (int)$stmt->fetchColumn();
    }

    /** Rechnung des Laufs (aus dem Schritt „entwurf“ bzw. der Verkaufschance) oder null. */
    public function rechnung(array $lauf): ?array
    {
        $id = $lauf['schritte']['entwurf']['verweis_id'] ?? null;
        if ($id === null && $lauf['bezug_typ'] === 'chance') {
            $id = (new Crm($this->pdo, $this->orgId))->nachId((int)$lauf['bezug_id'])['rechnung_id'] ?? null;
        }
        return $id !== null ? (new Rechnungen($this->pdo, $this->orgId))->nachId((int)$id) : null;
    }

    /**
     * Vorschau und Prüfpunkte für die Kontrollansicht: 'rechnung', 'sperren' (Liste von Meldungen, die die Ausführung
     * verhindern), 'buchung' (Zeilen der Forderungsbuchung, leer ohne doppelte Buchführung), 'fibu' (Modus oder null),
     * 'archiv' (App an?), 'unterlagen' (im CRM hochgeladene Unterlagen der Chance – liegen schon im Archiv und werden
     * nicht erneut abgelegt), 'mail' (Vorgabe an, an_name, betreff, text), 'mail_hinweis' (warum kein Versand möglich ist, sonst '').
     */
    public function pruefen(array $lauf, int $benutzerId = 0): array
    {
        $rech = new Rechnungen($this->pdo, $this->orgId);
        $r = $this->rechnung($lauf);
        $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new RuntimeException('Organisation fehlt.');
        $sperren = [];
        if ($r === null) {
            $sperren[] = $lauf['schritte']['entwurf']['meldung'] ?: 'Es gibt noch keinen Rechnungsentwurf.';
        } elseif ($r['status'] === 'storniert') {
            $sperren[] = 'Die Rechnung ist storniert.';
        } elseif ($r['status'] === 'entwurf') {
            $fehlt = $rech->fehlendeAngaben();
            if ($fehlt !== []) {
                $sperren[] = 'Für eine ordnungsgemäße Rechnung fehlen Angaben eurer Organisation: ' . implode(', ', $fehlt) . ' (Einstellungen → Organisation).';
            }
            if ($rech->fibuModus() === 'doppik') {
                $jahr = (new DpJahre($this->pdo, $this->orgId))->fuerDatum($r['datum']);
                if ($jahr !== null && (int)$jahr['gesperrt'] === 1) {
                    $sperren[] = 'Das Geschäftsjahr ' . $jahr['jahr'] . ' ist gesperrt – die Forderung kann nicht gebucht werden.';
                }
            }
        }
        $mail = $r !== null ? $rech->mailVorgabe($r) : ['an' => '', 'an_name' => '', 'betreff' => '', 'text' => ''];
        $mailHinweis = '';
        if ($r !== null && $r['versendet_am'] === null) {
            if (MarketingMail::absenderFuer($org, $benutzerId) === null && MarketingMail::$abfangen === null && !MarketingMail::dateiModus()) {
                $mailHinweis = 'Es ist noch kein Postfach eurer Organisation eingerichtet (Einstellungen → Postfach). Ohne Postfach läuft der Workflow nur ohne E-Mail.';
            } elseif ($mail['an'] === '') {
                $mailHinweis = 'Beim Kontakt bzw. Ansprechpartner ist keine E-Mail-Adresse hinterlegt – bitte unten eintragen oder ohne E-Mail ausführen.';
            }
        }
        return [
            'rechnung' => $r, 'sperren' => $sperren, 'fibu' => $rech->fibuModus(),
            'buchung' => $r !== null && $r['status'] === 'entwurf' ? $rech->forderungVorschau($r) : [],
            'archiv' => Apps::an($org, 'archiv'), 'unterlagen' => $this->unterlagen($lauf), 'mail' => $mail, 'mail_hinweis' => $mailHinweis,
        ];
    }

    /**
     * Führt den Lauf aus. $e: mit_mail (bool), an, betreff, text. Eingaben werden vorab geprüft – ist etwas falsch,
     * passiert nichts (EingabeFehler). Scheitert ein Schritt, steht der Lauf auf „Fehler“ und lässt sich erneut ausführen.
     */
    public function ausfuehren(int $laufId, array $e, int $benutzerId, string $absenderName): void
    {
        $lauf = $this->lauf($laufId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        if (!in_array($lauf['status'], ['zu_pruefen', 'fehler'], true)) {
            throw new EingabeFehler('Dieser Workflow ist bereits ' . self::STATUS[$lauf['status']] . '.');
        }
        $pruefung = $this->pruefen($lauf, $benutzerId);
        if ($pruefung['sperren'] !== [] && $lauf['schritte']['entwurf']['status'] !== 'fehler') {
            throw new EingabeFehler(implode(' ', $pruefung['sperren']));
        }
        $rech = new Rechnungen($this->pdo, $this->orgId);
        $mitMail = !empty($e['mit_mail']);
        $r = $pruefung['rechnung'];
        if ($mitMail && ($r === null || $r['versendet_am'] === null)) {
            if (!filter_var(trim((string)($e['an'] ?? '')), FILTER_VALIDATE_EMAIL)) {
                throw new EingabeFehler('Bitte eine gültige E-Mail-Adresse für den Versand angeben oder ohne E-Mail ausführen.');
            }
            $org = (new Organisationen($this->pdo))->nachId($this->orgId);
            if (MarketingMail::absenderFuer($org, $benutzerId) === null) {
                MarketingMail::konfig($org); // wirft ohne Postfach
            }
        }
        $this->pdo->prepare('UPDATE kbs_workflow_laeufe SET ausgefuehrt_von = ?, ausgefuehrt_am = ? WHERE id = ? AND org_id = ?')
            ->execute([$benutzerId, date('Y-m-d H:i:s'), $laufId, $this->orgId]);

        // 1. Entwurf (nur, wenn er beim Auslösen gescheitert ist)
        if ($lauf['schritte']['entwurf']['status'] !== 'erledigt' && !$this->entwurf($laufId, (int)$lauf['bezug_id'])) {
            $this->setzeLauf($laufId, 'fehler');
            return;
        }
        $lauf = $this->lauf($laufId);
        $r = $this->rechnung($lauf) ?? throw new EingabeFehler('Die Rechnung des Workflows wurde gelöscht.');
        $id = (int)$r['id'];

        // 2. Stellen (bucht bei doppelter Buchführung die Forderung und legt das PDF im Archiv ab – eine Transaktion)
        if ($r['status'] === 'entwurf') {
            try {
                $nummer = $rech->stellen($id);
                $this->setzeSchritt($laufId, 'stellen', 'erledigt', 'Rechnung ' . $nummer . ' gestellt, Fälligkeit ' . datumDe($r['faellig_am']) . '.', 'rechnung', $id);
            } catch (Throwable $ex) {
                $this->setzeSchritt($laufId, 'stellen', 'fehler', $this->meldung($ex), 'rechnung', $id);
                $this->setzeLauf($laufId, 'fehler');
                return;
            }
            $r = $rech->nachId($id);
        } elseif ($r['status'] === 'storniert') {
            $this->setzeSchritt($laufId, 'stellen', 'fehler', 'Die Rechnung ist storniert.', 'rechnung', $id);
            $this->setzeLauf($laufId, 'fehler');
            return;
        } elseif ($lauf['schritte']['stellen']['status'] !== 'erledigt') {
            $this->setzeSchritt($laufId, 'stellen', 'erledigt', 'Rechnung ' . $r['nummer'] . ' war bereits gestellt.', 'rechnung', $id);
        }

        // 3. Buchen
        $modus = $rech->fibuModus();
        if ($r['forderung_buchung_id'] !== null) {
            $b = (new DpBuchungen($this->pdo, $this->orgId))->buchung((int)$r['forderung_buchung_id']);
            $this->setzeSchritt($laufId, 'buchen', 'erledigt', 'Forderung gebucht' . ($b !== null ? ' (Beleg ' . $b['belegnummer'] . ' vom ' . datumDe($b['datum']) . ')' : '') . '; beim Zahlungseingang folgt Bank an Forderungen.',
                'dp_buchung', (int)$r['forderung_buchung_id']);
        } else {
            $this->setzeSchritt($laufId, 'buchen', 'uebersprungen', match ($modus) {
                'euer' => 'Einnahmen-Überschuss-Rechnung: Gebucht wird beim Zahlungseingang (Zuflussprinzip).',
                'doppik' => 'Die Rechnung war schon vor der Forderungsbuchung gestellt – gebucht wird beim Zahlungseingang.',
                default => 'Die FIBU ist nicht eingerichtet oder nicht freigeschaltet.',
            });
        }

        // 4. Archiv: Das Rechnungs-PDF wurde beim Stellen abgelegt (genau einmal). Unterlagen, die im CRM zur Chance
        // hochgeladen wurden, liegen schon seit dem Upload im Archiv und werden nicht noch einmal abgelegt.
        $archiv = Archiv::fuerOrg($this->pdo, $this->orgId);
        $eintraege = $archiv !== null ? $archiv->zuBezug('rechnung', $id) : [];
        $schonDa = count($this->unterlagen($lauf));
        $unterlagenText = $schonDa === 0 ? '' : ' ' . ($schonDa === 1 ? 'Eine Unterlage der Verkaufschance lag' : $schonDa . ' Unterlagen der Verkaufschance lagen')
            . ' schon seit dem Upload im CRM im Archiv und ' . ($schonDa === 1 ? 'wurde' : 'wurden') . ' nicht erneut abgelegt.';
        if ($archiv === null) {
            $this->setzeSchritt($laufId, 'archiv', 'uebersprungen', 'Die App „Archiv“ ist für eure Organisation nicht freigeschaltet.');
        } elseif (($pdfs = array_values(array_filter($eintraege, fn($e) => str_ends_with($e['dateiname'], '.pdf')))) === []) {
            $this->setzeSchritt($laufId, 'archiv', 'uebersprungen', 'Die Rechnung wurde gestellt, bevor das Archiv freigeschaltet war.');
        } else {
            $this->setzeSchritt($laufId, 'archiv', 'erledigt', $pdfs[0]['dateiname'] . ' revisionssicher abgelegt.' . $unterlagenText, 'archiv', (int)$pdfs[0]['id']);
        }

        // 5. E-Mail
        if ($r['versendet_am'] !== null) {
            $this->setzeSchritt($laufId, 'mail', 'erledigt', 'Am ' . date('d.m.Y \u\m H:i', strtotime($r['versendet_am'])) . ' Uhr an ' . $r['versendet_an'] . ' gesendet.', 'rechnung', $id);
        } elseif (!$mitMail) {
            $this->setzeSchritt($laufId, 'mail', 'uebersprungen', 'Ohne E-Mail ausgeführt – die Rechnung lässt sich jederzeit in „Rechnungen“ per E-Mail senden.');
        } else {
            try {
                $an = trim((string)$e['an']);
                $rech->perMailSenden($id, $an, (string)($e['betreff'] ?? ''), (string)($e['text'] ?? ''), $benutzerId, $absenderName);
                // Ohne Angabe sendet perMailSenden() nach der Einstellung am Kontakt
                $anhang = (new ERechnung($this->pdo, $this->orgId))->erhaelt($r) ? $r['nummer'] . ' als PDF und XRechnung' : $r['nummer'] . '.pdf';
                $this->setzeSchritt($laufId, 'mail', 'erledigt', 'Mit ' . $anhang . ' im Anhang an ' . $an . ' gesendet.', 'rechnung', $id);
            } catch (Throwable $ex) {
                $this->setzeSchritt($laufId, 'mail', 'fehler', $this->meldung($ex));
                $this->setzeLauf($laufId, 'fehler');
                return;
            }
        }
        $this->setzeLauf($laufId, 'erledigt');
    }

    /** Verwirft einen noch nicht ausgeführten Lauf; der Rechnungsentwurf bleibt erhalten. */
    public function verwerfen(int $laufId): void
    {
        $lauf = $this->lauf($laufId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        if (!in_array($lauf['status'], ['zu_pruefen', 'fehler'], true)) {
            throw new EingabeFehler('Nur Workflows, die noch nicht ausgeführt sind, lassen sich verwerfen.');
        }
        $this->setzeLauf($laufId, 'verworfen');
    }

    // ---------- intern ----------

    /** Im CRM hochgeladene Unterlagen der Verkaufschance des Laufs (Archiv-Einträge, aktiv), sonst []. */
    private function unterlagen(array $lauf): array
    {
        if ($lauf['bezug_typ'] !== 'chance') {
            return [];
        }
        return array_values(array_filter((new Crm($this->pdo, $this->orgId))->unterlagen((int)$lauf['bezug_id']), fn($u) => $u['status'] === 'aktiv'));
    }

    /** Schritt „entwurf“: Rechnungsentwurf aus der Verkaufschance; true bei Erfolg. */
    private function entwurf(int $laufId, int $chanceId): bool
    {
        try {
            $rid = (new Rechnungen($this->pdo, $this->orgId))->ausChance($chanceId);
            $this->setzeSchritt($laufId, 'entwurf', 'erledigt', 'Entwurf aus der Verkaufschance angelegt – Positionen und Empfänger lassen sich vor dem Ausführen bearbeiten.', 'rechnung', $rid);
            return true;
        } catch (Throwable $ex) {
            $this->setzeSchritt($laufId, 'entwurf', 'fehler', $this->meldung($ex));
            return false;
        }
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
