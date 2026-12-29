<?php
declare(strict_types=1);

/**
 * Workflow „Stichwort im Posteingang“: Taucht eines der Suchwörter in Betreff oder Text einer neu eingegangenen Mail auf,
 * entsteht ein Treffer mit der fertigen Nachricht an eine feste Adresse. Gesendet wird erst, wenn ein Berechtigter sie auf der
 * Seite angesehen und freigegeben hat (Entwurf docs/superpowers/specs/2026-12-12-kbs-posteingang-workflow-design.md, Freigabe seit
 * 2026-12-29). Geprüft wird per Cron (bin/workflow-posteingang.php).
 *
 * Rechte wie am Postfach: Regeln für das eigene Firmenpostfach ('eigen') sieht und ändert nur ihr Besitzer, Regeln für das
 * Postfach der Organisation ('firma') jeder, der dieses Postfach lesen darf (Administratoren und freigegebene Benutzer).
 */
final class PosteingangWorkflow
{
    public const POSTFAECHER = ['firma' => 'Postfach der Organisation', 'eigen' => 'Mein Firmenpostfach'];
    public const PLATZHALTER = ['{absender}' => 'Absender der gefundenen Mail', '{betreff}' => 'deren Betreff',
        '{datum}' => 'Eingangsdatum', '{suchwort}' => 'gefundener Begriff'];
    public const STATUS = ['offen' => 'wartet auf Freigabe', 'gesendet' => 'gesendet', 'fehler' => 'Fehler', 'uebersprungen' => 'verworfen'];
    public const JE_TAG = 20;
    public const MAX_BEGRIFFE = 20;
    private const JE_LAUF = 200;
    private const MAIL_BYTES = 200_000;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    // ---------- Rechte ----------

    private function organisation(): array
    {
        return (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new EingabeFehler('Organisation nicht gefunden.');
    }

    /** Postfächer, für die der Benutzer Regeln anlegen darf: Schlüssel => Konto (wie Kommunikation::konten). */
    public function konten(int $benutzerId): array
    {
        return Kommunikation::konten($this->organisation(), $benutzerId, $this->pdo);
    }

    private function darf(array $regel, int $benutzerId): bool
    {
        if ($regel['postfach'] === 'eigen') {
            return (int)$regel['besitzer_id'] === $benutzerId;
        }
        $b = (new Benutzer($this->pdo, $this->orgId))->nachId($benutzerId);
        return $b !== null && (int)$b['aktiv'] === 1 && ($b['rolle'] === 'admin' || (int)$b['postfach_org'] === 1);
    }

    // ---------- Regeln ----------

    /** Die Regel, wenn der Benutzer sie sehen darf, sonst null. */
    public function regel(int $id, int $benutzerId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_posteingang_regeln WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $r = $stmt->fetch();
        return $r && $this->darf($r, $benutzerId) ? $r : null;
    }

    /** Alle Regeln, die der Benutzer sehen darf. */
    public function regeln(int $benutzerId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_posteingang_regeln WHERE org_id = ? ORDER BY id');
        $stmt->execute([$this->orgId]);
        return array_values(array_filter($stmt->fetchAll(), fn($r) => $this->darf($r, $benutzerId)));
    }

    /** @return list<string> Suchbegriffe aus einer durch Komma oder Zeilen getrennten Eingabe, jeder einmal. */
    public static function begriffe(string $eingabe): array
    {
        $liste = [];
        foreach (preg_split('/[,\r\n]+/', $eingabe) ?: [] as $teil) {
            $teil = trim((string)preg_replace('/\s+/u', ' ', $teil));
            if ($teil !== '') {
                $liste[mb_strtolower($teil)] = $teil;
            }
        }
        return array_values($liste);
    }

    /** Legt eine Regel an (ausgeschaltet) oder ändert sie. Wechselt dabei das Postfach, wird sie ausgeschaltet. */
    public function speichern(?int $id, array $d, int $benutzerId): int
    {
        $alt = null;
        if ($id !== null) {
            $alt = $this->regel($id, $benutzerId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        }
        $postfach = (string)($d['postfach'] ?? '');
        $konto = $this->konten($benutzerId)[$postfach] ?? throw new EingabeFehler('Dieses Postfach steht Ihnen nicht zur Verfügung.');
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new EingabeFehler('Bitte einen Namen angeben (höchstens 100 Zeichen).');
        }
        $begriffe = self::begriffe((string)($d['begriffe'] ?? ''));
        if ($begriffe === [] || count($begriffe) > self::MAX_BEGRIFFE) {
            throw new EingabeFehler('Bitte 1 bis ' . self::MAX_BEGRIFFE . ' Suchbegriffe angeben, durch Komma getrennt.');
        }
        foreach ($begriffe as $b) {
            if (mb_strlen($b) < 2 || mb_strlen($b) > 100) {
                throw new EingabeFehler('Jeder Suchbegriff braucht 2 bis 100 Zeichen.');
            }
        }
        $absender = trim((string)($d['absender'] ?? ''));
        if (mb_strlen($absender) > 150) {
            throw new EingabeFehler('Der Absender-Filter darf höchstens 150 Zeichen lang sein.');
        }
        $empfaenger = trim((string)($d['empfaenger'] ?? ''));
        if (!Kommunikation::gueltig($empfaenger)) {
            throw new EingabeFehler('Bitte genau eine gültige Empfänger-Adresse angeben.');
        }
        if (strcasecmp($empfaenger, (string)$konto['adresse']) === 0) {
            throw new EingabeFehler('Empfänger darf nicht das überwachte Postfach selbst sein.');
        }
        $betreff = trim((string)($d['betreff'] ?? ''));
        if ($betreff === '' || mb_strlen($betreff) > 200 || preg_match('/[\r\n]/', $betreff)) {
            throw new EingabeFehler('Bitte einen Betreff angeben (eine Zeile, höchstens 200 Zeichen).');
        }
        $text = trim(str_replace("\r\n", "\n", (string)($d['text'] ?? '')));
        if ($text === '' || mb_strlen($text) > 2000) {
            throw new EingabeFehler('Bitte einen Text schreiben (höchstens 2000 Zeichen).');
        }
        preg_match_all('/\{[A-Za-z0-9_]+\}/', $betreff . ' ' . $text, $treffer);
        foreach ($treffer[0] as $ph) {
            if (!isset(self::PLATZHALTER[$ph])) {
                throw new EingabeFehler("Den Platzhalter {$ph} gibt es nicht (möglich: " . implode(' ', array_keys(self::PLATZHALTER)) . ').');
            }
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_posteingang_regeln', ['name' => $name, 'begriffe' => implode("\n", $begriffe),
            'absender' => $absender, 'empfaenger' => $empfaenger, 'betreff' => $betreff, 'text' => $text]);
        $besitzer = $postfach === 'eigen' ? $benutzerId : null;
        if ($alt === null) {
            $this->pdo->prepare('INSERT INTO kbs_posteingang_regeln (org_id, postfach, besitzer_id, erstellt_von, `name`, begriffe, absender, empfaenger, betreff, `text`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $postfach, $besitzer, $benutzerId, $w['name'], $w['begriffe'], $w['absender'], $w['empfaenger'], $w['betreff'], $w['text']]);
            return (int)$this->pdo->lastInsertId();
        }
        $aktiv = $alt['postfach'] === $postfach ? (int)$alt['aktiv'] : 0;
        $this->pdo->prepare('UPDATE kbs_posteingang_regeln SET postfach = ?, besitzer_id = ?, aktiv = ?, `name` = ?, begriffe = ?, absender = ?, empfaenger = ?,
            betreff = ?, `text` = ? WHERE id = ? AND org_id = ?')
            ->execute([$postfach, $besitzer, $aktiv, $w['name'], $w['begriffe'], $w['absender'], $w['empfaenger'], $w['betreff'], $w['text'], $id, $this->orgId]);
        return (int)$id;
    }

    /** Einschalten merkt sich den jetzigen Stand des Posteingangs: Nur was danach ankommt, zählt. */
    public function schalten(int $id, bool $aktiv, int $benutzerId): void
    {
        $r = $this->regel($id, $benutzerId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        if (!$aktiv) {
            $this->pdo->prepare('UPDATE kbs_posteingang_regeln SET aktiv = 0 WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
            return;
        }
        $konto = $this->kontoDerRegel($r) ?? throw new EingabeFehler('Das Postfach ist nicht (mehr) eingerichtet.');
        try {
            $stand = Postfachzugriff::mitPostfach($konto, fn(Imap $imap) => self::postfachStand($imap));
        } catch (RuntimeException $ex) {
            throw new EingabeFehler('Das Postfach lässt sich nicht lesen: ' . $ex->getMessage());
        }
        $this->pdo->prepare('UPDATE kbs_posteingang_regeln SET aktiv = 1, uid_gueltig = ?, letzte_uid = ?, fehler = NULL WHERE id = ? AND org_id = ?')
            ->execute([$stand['gueltig'], $stand['naechste'] - 1, $id, $this->orgId]);
    }

    public function loeschen(int $id, int $benutzerId): void
    {
        $this->regel($id, $benutzerId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        $this->pdo->prepare('DELETE FROM kbs_posteingang_regeln WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    // ---------- Treffer ----------

    /** Die neuesten Treffer der für den Benutzer sichtbaren Regeln, Fehler zuerst; je Treffer mit 'regel_name'. */
    public function treffer(int $benutzerId, int $grenze = 100): array
    {
        $namen = array_column($this->regeln($benutzerId), 'name', 'id');
        if ($namen === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_posteingang_treffer WHERE org_id = ? AND regel_id IN (' . implode(',', array_map('intval', array_keys($namen))) . ")
            ORDER BY status = 'offen' DESC, status = 'fehler' DESC, id DESC LIMIT " . max(1, $grenze));
        $stmt->execute([$this->orgId]);
        return array_map(static fn(array $t): array => $t + ['regel_name' => (string)$namen[$t['regel_id']]], $stmt->fetchAll());
    }

    /** Wartende Treffer der für den Benutzer sichtbaren Regeln. */
    public function anzahlOffen(int $benutzerId): int
    {
        $ids = array_map('intval', array_column($this->regeln($benutzerId), 'id'));
        if ($ids === []) {
            return 0;
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_posteingang_treffer WHERE org_id = ? AND status = \'offen\' AND regel_id IN (' . implode(',', $ids) . ')');
        $stmt->execute([$this->orgId]);
        return (int)$stmt->fetchColumn();
    }

    /** Die Nachricht, wie sie bei Freigabe rausgeht. @return array{an:string, betreff:string, text:string} */
    public function vorschau(int $trefferId, int $benutzerId): array
    {
        [$r, $t] = $this->trefferMitRegel($trefferId, $benutzerId);
        return $this->inhalt($r, $t);
    }

    /** Sendet die Nachricht eines wartenden Treffers. */
    public function freigeben(int $trefferId, int $benutzerId, ?string $heute = null): void
    {
        [$r, $t] = $this->trefferMitRegel($trefferId, $benutzerId);
        $heute ??= date('Y-m-d');
        if ($this->heuteGesendet((int)$r['id'], $heute) >= self::JE_TAG) {
            throw new EingabeFehler('Obergrenze von ' . self::JE_TAG . ' Nachrichten am Tag erreicht – morgen wieder freigeben.');
        }
        // Den Treffer beanspruchen: Ein doppelter Klick sendet nicht zweimal
        $this->beanspruchen($trefferId, 'fehler', 'Versand begonnen, Ergebnis unbekannt – bitte vor dem erneuten Senden im Ordner „Gesendet“ nachsehen.');
        $fehler = $this->senden($r, $t, $heute);
        if ($fehler !== null) {
            throw new EingabeFehler('Nicht gesendet: ' . $fehler);
        }
    }

    public function verwerfen(int $trefferId, int $benutzerId): void
    {
        $this->trefferMitRegel($trefferId, $benutzerId);
        $this->beanspruchen($trefferId, 'uebersprungen', 'Von Hand verworfen.');
    }

    private function beanspruchen(int $trefferId, string $status, string $meldung): void
    {
        $stmt = $this->pdo->prepare("UPDATE kbs_posteingang_treffer SET status = ?, meldung = ? WHERE id = ? AND org_id = ? AND status = 'offen'");
        $stmt->execute([$status, Tresor::zu($this->orgId, $meldung), $trefferId, $this->orgId]);
        if ($stmt->rowCount() !== 1) {
            throw new EingabeFehler('Dieser Treffer wartet nicht mehr auf Freigabe.');
        }
    }

    /** @return array{0:array,1:array} Regel und Treffer, wenn der Benutzer beide sehen darf */
    private function trefferMitRegel(int $trefferId, int $benutzerId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_posteingang_treffer WHERE id = ? AND org_id = ?');
        $stmt->execute([$trefferId, $this->orgId]);
        $t = $stmt->fetch();
        $r = $t ? $this->regel((int)$t['regel_id'], $benutzerId) : null;
        if (!$t || $r === null) {
            throw new EingabeFehler('Treffer nicht gefunden.');
        }
        return [$r, $t];
    }

    public function erneutSenden(int $trefferId, int $benutzerId, ?string $heute = null): void
    {
        [$r, $t] = $this->trefferMitRegel($trefferId, $benutzerId);
        if ($t['status'] !== 'fehler') {
            throw new EingabeFehler('Nur fehlgeschlagene Nachrichten lassen sich erneut senden.');
        }
        $fehler = $this->senden($r, $t, $heute ?? date('Y-m-d'));
        if ($fehler !== null) {
            throw new EingabeFehler('Wieder nicht gesendet: ' . $fehler);
        }
    }

    // ---------- Prüfen und Senden ----------

    /**
     * Prüft alle eingeschalteten Regeln aller freigegebenen Organisationen (Cron) und legt Treffer an; gesendet wird nichts.
     * Überlappende Läufe schließt eine Sperre aus. @return array{regeln:int, neu:int, fehler:int}
     */
    public static function lauf(PDO $pdo, ?string $heute = null): array
    {
        $erg = ['regeln' => 0, 'neu' => 0, 'fehler' => 0];
        if ((int)$pdo->query("SELECT GET_LOCK(CONCAT('kbs_posteingang_', DATABASE()), 0)")->fetchColumn() !== 1) {
            return $erg;
        }
        try {
            $regeln = $pdo->query("SELECT r.id, r.org_id FROM kbs_posteingang_regeln r JOIN kbs_organisationen o ON o.id = r.org_id
                WHERE r.aktiv = 1 AND o.freigabe_status = 'freigegeben' ORDER BY r.org_id, r.id")->fetchAll();
            foreach ($regeln as $z) {
                if (Datensicherung::pausiert((int)$z['org_id'])) {
                    continue;
                }
                $erg['regeln']++;
                try {
                    [$neu, $fehler] = (new self($pdo, (int)$z['org_id']))->pruefeRegel((int)$z['id']);
                    $erg['neu'] += $neu;
                    $erg['fehler'] += $fehler;
                } catch (Throwable $ex) { // ein kaputtes Postfach darf die anderen nicht stoppen
                    $erg['fehler']++;
                    error_log('[KBS] Posteingang-Workflow ' . (int)$z['id'] . ' gescheitert: ' . $ex->getMessage());
                }
            }
        } finally {
            $pdo->query("SELECT RELEASE_LOCK(CONCAT('kbs_posteingang_', DATABASE()))")->fetchColumn();
        }
        return $erg;
    }

    /** @return array{0:int,1:int} neue Treffer und Fehler */
    private function pruefeRegel(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_posteingang_regeln WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $r = $stmt->fetch();
        if (!$r) {
            return [0, 0];
        }
        $konto = $this->kontoDerRegel($r);
        $zaehlen = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_posteingang_treffer WHERE regel_id = ? AND org_id = ?');
        $zaehlen->execute([$id, $this->orgId]);
        $vorher = (int)$zaehlen->fetchColumn();
        try {
            if ($konto === null) {
                throw new RuntimeException('Das Postfach ist nicht (mehr) eingerichtet.');
            }
            $unlesbar = $this->lesen($r, $konto);
        } catch (Throwable $ex) {
            $this->vermerken($id, $ex->getMessage());
            return [0, 1];
        }
        $this->vermerken($id, $unlesbar > 0 ? "$unlesbar Mail(s) ließen sich nicht auswerten und wurden übergangen." : null);
        $zaehlen->execute([$id, $this->orgId]);
        return [(int)$zaehlen->fetchColumn() - $vorher, 0];
    }

    /**
     * Liest die neuen Mails des Posteingangs (ohne sie als gelesen zu markieren) und legt je passender Mail einen Treffer an.
     * @return int Anzahl der Mails, die sich nicht auswerten ließen (sie werden übergangen)
     */
    private function lesen(array $r, array $konto): int
    {
        $begriffe = self::begriffe((string)$r['begriffe']);
        $filter = mb_strtolower((string)$r['absender']);
        $eigene = mb_strtolower((string)$konto['adresse']);
        return Postfachzugriff::mitPostfach($konto, function (Imap $imap) use ($r, $begriffe, $filter, $eigene): int {
            $stand = self::postfachStand($imap);
            $merken = $this->pdo->prepare('UPDATE kbs_posteingang_regeln SET uid_gueltig = ?, letzte_uid = ? WHERE id = ? AND org_id = ?');
            // Der Server hat die Nummern neu vergeben: ab jetzt weiterzählen, nichts Altes erneut melden
            if ((int)$r['uid_gueltig'] !== $stand['gueltig']) {
                $merken->execute([$stand['gueltig'], $stand['naechste'] - 1, $r['id'], $this->orgId]);
                return 0;
            }
            $letzte = (int)$r['letzte_uid'];
            // „n:*“ liefert bei IMAP auch die letzte vorhandene Mail, wenn sie kleiner als n ist
            $uids = array_slice(array_values(array_filter($imap->uidSuche(['UID', ($letzte + 1) . ':*']), static fn(int $u): bool => $u > $letzte)), 0, self::JE_LAUF);
            $neu = $this->pdo->prepare('INSERT IGNORE INTO kbs_posteingang_treffer (org_id, regel_id, uid_gueltig, uid, absender, betreff, suchwort) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $unlesbar = 0;
            foreach ($uids as $uid) {
                $roh = $imap->uidHole([$uid], self::MAIL_BYTES)[$uid] ?? null; // Verbindungsfehler: beim nächsten Lauf nachholen
                try {
                    if ($roh === null) {
                        throw new RuntimeException('keine Daten');
                    }
                    $m = Mime::parse($roh);
                    $von = Kommunikation::adressen((string)($m['kopf']['from'] ?? ''))[0]['adresse'] ?? '';
                    $betreff = Mime::dekodiereKopf((string)($m['kopf']['subject'] ?? ''));
                    $automatisch = strtolower(trim((string)($m['kopf']['auto-submitted'] ?? 'no')));
                    $inhalt = $betreff . "\n" . Mime::lesbarerText($m);
                    $gefunden = null;
                    foreach ($begriffe as $b) {
                        if (mb_stripos($inhalt, $b) !== false) {
                            $gefunden = $b;
                            break;
                        }
                    }
                    // Automatische Antworten und Mails vom Postfach selbst zählen nicht (sonst Endlosschleife)
                    if ($gefunden !== null && $automatisch === 'no' && mb_strtolower($von) !== $eigene
                        && ($filter === '' || str_contains(mb_strtolower($von), $filter))) {
                        $w = Tresor::werteZu($this->orgId, 'kbs_posteingang_treffer',
                            ['absender' => mb_substr($von, 0, 200), 'betreff' => mb_substr($betreff, 0, 200), 'suchwort' => $gefunden]);
                        $neu->execute([$this->orgId, $r['id'], $stand['gueltig'], $uid, $w['absender'], $w['betreff'], $w['suchwort']]);
                    }
                } catch (PDOException $ex) {
                    throw $ex;
                } catch (Throwable $ex) {
                    $unlesbar++;
                    error_log('[KBS] Posteingang-Workflow ' . (int)$r['id'] . ': Mail ' . $uid . ' übergangen: ' . $ex->getMessage());
                }
                $merken->execute([$stand['gueltig'], $uid, $r['id'], $this->orgId]);
            }
            return $unlesbar;
        });
    }

    /** @return array{gueltig:int, naechste:int} */
    private static function postfachStand(Imap $imap): array
    {
        $stand = $imap->stand('INBOX');
        if ($stand['naechste'] < 1) { // Server ohne UIDNEXT
            $uids = $imap->uidSuche(['ALL']);
            $stand['naechste'] = ($uids === [] ? 0 : max($uids)) + 1;
        }
        return $stand;
    }

    private function kontoDerRegel(array $r): ?array
    {
        $org = $this->organisation();
        if ($r['postfach'] === 'eigen') {
            return Kommunikation::konten($org, (int)$r['besitzer_id'], $this->pdo)['eigen'] ?? null;
        }
        $admin = $this->absenderBenutzer($r);
        return $admin === null ? null : (Kommunikation::konten($org, (int)$admin['id'], $this->pdo)['firma'] ?? null);
    }

    /** Für Zugang und Signatur: der Besitzer, beim Postfach der Organisation der erste aktive Administrator. */
    private function absenderBenutzer(array $r): ?array
    {
        $benutzer = new Benutzer($this->pdo, $this->orgId);
        if ($r['postfach'] === 'eigen') {
            return $benutzer->nachId((int)$r['besitzer_id']);
        }
        foreach ($benutzer->liste() as $b) {
            if ((int)$b['aktiv'] === 1 && $b['rolle'] === 'admin') {
                return $b;
            }
        }
        return null;
    }

    /** Sendet die Nachricht zu einem Treffer; null bei Erfolg, sonst die Fehlermeldung (steht auch am Treffer). */
    private function senden(array $r, array $t, string $heute): ?string
    {
        // Vor dem Versand als unklar vermerken: Bricht der Lauf mittendrin ab, geht die Mail nicht zweimal raus
        $this->setze((int)$t['id'], 'fehler', 'Versand begonnen, Ergebnis unbekannt – bitte vor dem erneuten Senden im Ordner „Gesendet“ nachsehen.');
        try {
            $konto = $this->kontoDerRegel($r) ?? throw new RuntimeException('Das Postfach ist nicht (mehr) eingerichtet.');
            $benutzer = $this->absenderBenutzer($r) ?? throw new RuntimeException('Kein Benutzer für den Versand.');
            $nachricht = Kommunikation::nachricht($this->organisation(), $benutzer, $konto,
                $this->inhalt($r, $t), null, $this->pdo);
            $nachricht['mail']['automatisch'] = true;
            Kommunikation::senden($konto, $nachricht);
        } catch (Throwable $ex) {
            $meldung = mb_substr($ex->getMessage(), 0, 300);
            $this->setze((int)$t['id'], 'fehler', $meldung);
            return $meldung;
        }
        $this->pdo->prepare("UPDATE kbs_posteingang_treffer SET status = 'gesendet', meldung = NULL, gesendet_am = ? WHERE id = ? AND org_id = ?")
            ->execute([$heute . ' ' . date('H:i:s'), $t['id'], $this->orgId]);
        return null;
    }

    /** @return array{an:string, betreff:string, text:string} */
    private function inhalt(array $r, array $t): array
    {
        $werte = ['{absender}' => (string)$t['absender'], '{betreff}' => (string)$t['betreff'],
            '{datum}' => date('d.m.Y', strtotime((string)$t['erstellt_am'])), '{suchwort}' => (string)$t['suchwort']];
        return ['an' => (string)$r['empfaenger'],
            'betreff' => mb_substr(trim((string)preg_replace('/[\r\n\x00-\x1f]+/', ' ', strtr((string)$r['betreff'], $werte))), 0, 250),
            'text' => strtr((string)$r['text'], $werte)];
    }

    private function heuteGesendet(int $regelId, string $heute): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_posteingang_treffer WHERE regel_id = ? AND org_id = ? AND status = 'gesendet' AND DATE(gesendet_am) = ?");
        $stmt->execute([$regelId, $this->orgId, $heute]);
        return (int)$stmt->fetchColumn();
    }

    private function setze(int $trefferId, string $status, string $meldung): void
    {
        $this->pdo->prepare('UPDATE kbs_posteingang_treffer SET status = ?, meldung = ? WHERE id = ? AND org_id = ?')
            ->execute([$status, Tresor::zu($this->orgId, $meldung), $trefferId, $this->orgId]);
    }

    private function vermerken(int $regelId, ?string $fehler): void
    {
        $this->pdo->prepare('UPDATE kbs_posteingang_regeln SET fehler = ?, geprueft_am = ? WHERE id = ? AND org_id = ?')
            ->execute([$fehler === null ? null : Tresor::zu($this->orgId, mb_substr($fehler, 0, 300)), date('Y-m-d H:i:s'), $regelId, $this->orgId]);
    }
}
