<?php
declare(strict_types=1);

/**
 * Web-Anfragen (App Marketing): Formular-Mails einer Kunden-Webseite im Postfach erkennen, mit KI einstufen, als Kontakt und
 * Verkaufschance ins CRM eintragen, dem Anfragenden den Eingang bestätigen und die zuständige Person benachrichtigen.
 * Entwurf: docs/superpowers/specs/2026-12-23-kbs-web-anfragen-design.md. Geprüft wird per Cron (bin/web-anfragen.php).
 *
 * Rechte: Webseiten richten nur Administratoren ein. Die Anfragen sehen und bearbeiten sie und die zuständige Person.
 */
final class WebAnfragen
{
    public const BEGRIFFE = ['Angebot', 'Preis', 'Service', 'Katalog', 'Broschüre', 'Kosten'];
    public const BETREFF = 'Ihre Anfrage ist angekommen';
    public const TEXT = "Guten Tag {name},\n\nvielen Dank für Ihre Anfrage. Sie ist bei uns angekommen, und wir melden uns umgehend bei Ihnen.\n\nFreundliche Grüße";
    public const PLATZHALTER = ['{name}' => 'Name des Anfragenden', '{website}' => 'Domain der Webseite'];
    public const STATUS = ['neu' => 'wird geprüft', 'pruefen' => 'bitte prüfen', 'uebernommen' => 'im CRM', 'verworfen' => 'verworfen'];
    public const BETREFF_INTERN = '[Web-Anfrage]';
    /** Höchstens so viele automatische Übernahmen je Webseite und Tag. */
    public const JE_TAG = 20;
    public const AUFBEWAHREN_TAGE = 90;
    private const JE_LAUF = 100;
    private const MAIL_BYTES = 200_000;
    private const AUSZUG_ZEICHEN = 6000;
    private const SYSTEMADRESSEN = ['noreply', 'no-reply', 'wordpress', 'mailer-daemon', 'postmaster'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    // ---------- Webseiten ----------

    private function organisation(): array
    {
        return (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new EingabeFehler('Organisation nicht gefunden.');
    }

    private function benutzer(int $id): ?array
    {
        $b = (new Benutzer($this->pdo, $this->orgId))->nachId($id);
        return $b !== null && (int)$b['aktiv'] === 1 ? $b : null;
    }

    private function istAdmin(int $benutzerId): bool
    {
        return ($this->benutzer($benutzerId)['rolle'] ?? '') === 'admin';
    }

    private function nurAdmin(int $benutzerId): void
    {
        if (!$this->istAdmin($benutzerId)) {
            throw new EingabeFehler('Web-Anfragen richtet nur ein Administrator ein.');
        }
    }

    /** Postfächer, die ein Administrator überwachen kann: Schlüssel => Konto. */
    public function konten(int $benutzerId): array
    {
        return $this->istAdmin($benutzerId) ? Kommunikation::konten($this->organisation(), $benutzerId, $this->pdo) : [];
    }

    public function webseite(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_mkt_webseiten WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function darfSehen(int $benutzerId, int $webseiteId): bool
    {
        $w = $this->webseite($webseiteId);
        return $w !== null && $this->benutzer($benutzerId) !== null && ($this->istAdmin($benutzerId) || (int)$w['verantwortlich_id'] === $benutzerId);
    }

    /** Alle Webseiten, die der Benutzer sehen darf. */
    public function webseiten(int $benutzerId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_mkt_webseiten WHERE org_id = ? ORDER BY id');
        $stmt->execute([$this->orgId]);
        return array_values(array_filter($stmt->fetchAll(), fn($w) => $this->darfSehen($benutzerId, (int)$w['id'])));
    }

    /** Domain ohne „www.“ aus einer Adresse wie „https://www.muster.de/kontakt“ oder „muster.de“; null, wenn keine darin steht. */
    public static function domain(string $url): ?string
    {
        $url = trim($url);
        $host = (string)parse_url(preg_match('#^https?://#i', $url) ? $url : 'https://' . $url, PHP_URL_HOST);
        $host = preg_replace('/^www\./', '', mb_strtolower(rtrim($host, '.'))) ?? '';
        return preg_match('/^(?:[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?\.)+[\p{L}]{2,}$/u', $host) ? $host : null;
    }

    /** Legt eine Webseite an (ausgeschaltet) oder ändert sie. Wechselt dabei das Postfach, wird sie ausgeschaltet. */
    public function speichern(?int $id, array $d, int $benutzerId): int
    {
        $this->nurAdmin($benutzerId);
        $alt = $id === null ? null : ($this->webseite($id) ?? throw new EingabeFehler('Webseite nicht gefunden.'));
        $url = trim((string)($d['url'] ?? ''));
        $domain = self::domain($url);
        if ($domain === null || mb_strlen($url) > 200) {
            throw new EingabeFehler('Bitte die Adresse der Webseite angeben, zum Beispiel www.muster.de.');
        }
        $postfach = (string)($d['postfach'] ?? '');
        $this->konten($benutzerId)[$postfach] ?? throw new EingabeFehler('Dieses Postfach steht Ihnen nicht zur Verfügung.');
        $verantwortlich = (int)($d['verantwortlich_id'] ?? 0);
        if ($this->benutzer($verantwortlich) === null) {
            throw new EingabeFehler('Bitte eine zuständige Person wählen.');
        }
        $begriffe = PosteingangWorkflow::begriffe((string)($d['begriffe'] ?? ''));
        if ($begriffe === [] || count($begriffe) > PosteingangWorkflow::MAX_BEGRIFFE) {
            throw new EingabeFehler('Bitte 1 bis ' . PosteingangWorkflow::MAX_BEGRIFFE . ' Stichwörter angeben, durch Komma getrennt.');
        }
        foreach ($begriffe as $b) {
            if (mb_strlen($b) < 2 || mb_strlen($b) > 100) {
                throw new EingabeFehler('Jedes Stichwort braucht 2 bis 100 Zeichen.');
            }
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
        $w = Tresor::werteZu($this->orgId, 'kbs_mkt_webseiten', ['url' => $url, 'domain' => $domain, 'begriffe' => implode("\n", $begriffe), 'betreff' => $betreff, 'text' => $text]);
        $besitzer = $postfach === 'eigen' ? $benutzerId : null;
        if ($alt === null) {
            $this->pdo->prepare('INSERT INTO kbs_mkt_webseiten (org_id, url, domain, postfach, besitzer_id, verantwortlich_id, begriffe, betreff, `text`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $w['url'], $w['domain'], $postfach, $besitzer, $verantwortlich, $w['begriffe'], $w['betreff'], $w['text']]);
            return (int)$this->pdo->lastInsertId();
        }
        $gleich = $alt['postfach'] === $postfach && (int)($alt['besitzer_id'] ?? 0) === (int)($besitzer ?? 0);
        $this->pdo->prepare('UPDATE kbs_mkt_webseiten SET url = ?, domain = ?, postfach = ?, besitzer_id = ?, verantwortlich_id = ?, begriffe = ?, betreff = ?, `text` = ?, aktiv = ?
            WHERE id = ? AND org_id = ?')
            ->execute([$w['url'], $w['domain'], $postfach, $besitzer, $verantwortlich, $w['begriffe'], $w['betreff'], $w['text'], $gleich ? (int)$alt['aktiv'] : 0, $id, $this->orgId]);
        return (int)$id;
    }

    /** Einschalten merkt sich den jetzigen Stand des Posteingangs: Nur was danach ankommt, zählt. */
    public function schalten(int $id, bool $aktiv, int $benutzerId): void
    {
        $this->nurAdmin($benutzerId);
        $w = $this->webseite($id) ?? throw new EingabeFehler('Webseite nicht gefunden.');
        if (!$aktiv) {
            $this->pdo->prepare('UPDATE kbs_mkt_webseiten SET aktiv = 0 WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
            return;
        }
        $konto = $this->kontoDer($w) ?? throw new EingabeFehler('Das Postfach ist nicht (mehr) eingerichtet.');
        try {
            $stand = Postfachzugriff::mitPostfach($konto, fn(Imap $imap) => self::stand($imap));
        } catch (RuntimeException $ex) {
            throw new EingabeFehler('Das Postfach lässt sich nicht lesen: ' . $ex->getMessage());
        }
        $this->pdo->prepare('UPDATE kbs_mkt_webseiten SET aktiv = 1, uid_gueltig = ?, letzte_uid = ?, fehler = NULL WHERE id = ? AND org_id = ?')
            ->execute([$stand['gueltig'], $stand['naechste'] - 1, $id, $this->orgId]);
    }

    public function loeschen(int $id, int $benutzerId): void
    {
        $this->nurAdmin($benutzerId);
        $this->pdo->prepare('DELETE FROM kbs_mkt_webseiten WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /**
     * Zeigt, welche der letzten Mails im Posteingang erkannt würden. Liest nur: keine KI, kein Eintrag, kein Versand.
     * @return list<array{absender:string, betreff:string, stichwort:string}>
     */
    public function testen(int $id, int $benutzerId): array
    {
        $this->nurAdmin($benutzerId);
        $w = $this->webseite($id) ?? throw new EingabeFehler('Webseite nicht gefunden.');
        $konto = $this->kontoDer($w) ?? throw new EingabeFehler('Das Postfach ist nicht (mehr) eingerichtet.');
        try {
            return Postfachzugriff::mitPostfach($konto, function (Imap $imap) use ($w): array {
                $uids = $imap->uidSuche(['ALL']);
                sort($uids);
                $erkannt = [];
                foreach (array_reverse(array_slice($uids, -50)) as $uid) {
                    $roh = $imap->uidHole([$uid], self::MAIL_BYTES)[$uid] ?? null;
                    $m = $roh === null ? null : self::vorfilter(Mime::parse($roh), $w);
                    if ($m !== null) {
                        $erkannt[] = ['absender' => $m['absender'], 'betreff' => $m['betreff'], 'stichwort' => $m['stichwort']];
                    }
                }
                return $erkannt;
            });
        } catch (RuntimeException $ex) {
            throw new EingabeFehler('Das Postfach lässt sich nicht lesen: ' . $ex->getMessage());
        }
    }

    // ---------- Anfragen ----------

    /** Die neuesten Anfragen der für den Benutzer sichtbaren Webseiten, zu prüfende zuerst; je Zeile mit 'domain'. */
    public function anfragen(int $benutzerId, int $grenze = 100): array
    {
        $domains = array_column($this->webseiten($benutzerId), 'domain', 'id');
        if ($domains === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_mkt_webanfragen WHERE org_id = ? AND webseite_id IN (' . implode(',', array_map('intval', array_keys($domains))) . ")
            ORDER BY status = 'pruefen' DESC, id DESC LIMIT " . max(1, $grenze));
        $stmt->execute([$this->orgId]);
        return array_map(static fn(array $z): array => $z + ['domain' => (string)$domains[$z['webseite_id']]], $stmt->fetchAll());
    }

    private function zeile(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_mkt_webanfragen WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** @return array{0:array,1:array} Zeile und Webseite, wenn der Benutzer sie bearbeiten darf */
    private function meine(int $anfrageId, int $benutzerId): array
    {
        $z = $this->zeile($anfrageId);
        if ($z === null || !$this->darfSehen($benutzerId, (int)$z['webseite_id'])) {
            throw new EingabeFehler('Anfrage nicht gefunden.');
        }
        return [$z, $this->webseite((int)$z['webseite_id'])];
    }

    /** Übernimmt eine geprüfte Anfrage ins CRM. $d: vorname, nachname, firma, email, bestaetigen. */
    public function uebernehmen(int $anfrageId, array $d, int $benutzerId, ?int $jetzt = null): void
    {
        [$z, $w] = $this->meine($anfrageId, $benutzerId);
        $angaben = [];
        foreach (['vorname' => 100, 'nachname' => 100, 'firma' => 150, 'email' => 200] as $feld => $max) {
            $angaben[$feld] = mb_substr(trim((string)($d[$feld] ?? '')), 0, $max);
        }
        if ($angaben['nachname'] === '') {
            throw new EingabeFehler('Bitte einen Nachnamen angeben.');
        }
        if (!Kommunikation::gueltig($angaben['email'])) {
            throw new EingabeFehler('Bitte eine gültige E-Mail-Adresse angeben.');
        }
        $jetzt ??= time();
        $this->eintragen($z, $w, $angaben + ['anliegen' => (string)$z['anliegen']], false, $jetzt);
        if (!empty($d['bestaetigen'])) {
            $this->bestaetigen($anfrageId, $w, $angaben, $jetzt);
        }
    }

    public function verwerfen(int $anfrageId, int $benutzerId): void
    {
        $this->meine($anfrageId, $benutzerId);
        $this->pdo->prepare("UPDATE kbs_mkt_webanfragen SET status = 'verworfen' WHERE id = ? AND org_id = ? AND status = 'pruefen'")->execute([$anfrageId, $this->orgId]);
    }

    public function erneutSenden(int $anfrageId, int $benutzerId, ?int $jetzt = null): void
    {
        [$z, $w] = $this->meine($anfrageId, $benutzerId);
        if ($z['status'] !== 'uebernommen' || $z['bestaetigung'] !== 'fehler') {
            throw new EingabeFehler('Nur fehlgeschlagene Bestätigungen lassen sich erneut senden.');
        }
        $fehler = $this->bestaetigen($anfrageId, $w, ['vorname' => (string)$z['vorname'], 'nachname' => (string)$z['nachname'], 'email' => (string)$z['email']], $jetzt ?? time());
        if ($fehler !== null) {
            throw new EingabeFehler('Nicht gesendet: ' . $fehler);
        }
    }

    // ---------- Lauf ----------

    /**
     * Prüft alle eingeschalteten Webseiten aller freigegebenen Organisationen (Cron). Überlappende Läufe schließt eine Sperre aus.
     * $ki ersetzt das Modell der Organisation (Tests).
     * @return array{webseiten:int, uebernommen:int, fehler:int}
     */
    public static function lauf(PDO $pdo, ?int $jetzt = null, ?KiModell $ki = null): array
    {
        $erg = ['webseiten' => 0, 'uebernommen' => 0, 'fehler' => 0];
        if ((int)$pdo->query("SELECT GET_LOCK(CONCAT('kbs_webanfragen_', DATABASE()), 0)")->fetchColumn() !== 1) {
            return $erg;
        }
        $jetzt ??= time();
        try {
            $seiten = $pdo->query("SELECT w.id, w.org_id FROM kbs_mkt_webseiten w JOIN kbs_organisationen o ON o.id = w.org_id
                WHERE o.freigabe_status = 'freigegeben' ORDER BY w.org_id, w.id")->fetchAll();
            foreach ($seiten as $s) {
                if (Datensicherung::pausiert((int)$s['org_id'])) {
                    continue;
                }
                $selbst = new self($pdo, (int)$s['org_id']);
                try {
                    $selbst->aufraeumen((int)$s['id'], $jetzt);
                    $w = $selbst->webseite((int)$s['id']);
                    if ($w === null || (int)$w['aktiv'] !== 1) {
                        continue;
                    }
                    $org = $selbst->organisation();
                    if (!Apps::an($org, 'marketing') || !Apps::an($org, 'crm')) {
                        continue;
                    }
                    $erg['webseiten']++;
                    $erg['uebernommen'] += $selbst->pruefeWebseite($w, $jetzt, $ki);
                } catch (Throwable $ex) { // ein kaputtes Postfach darf die anderen nicht stoppen
                    $erg['fehler']++;
                    $selbst->vermerken((int)$s['id'], $ex->getMessage(), $jetzt);
                    error_log('[KBS] Web-Anfragen ' . (int)$s['id'] . ' gescheitert: ' . $ex->getMessage());
                }
            }
        } finally {
            $pdo->query("SELECT RELEASE_LOCK(CONCAT('kbs_webanfragen_', DATABASE()))")->fetchColumn();
        }
        return $erg;
    }

    private function aufraeumen(int $webseiteId, int $jetzt): void
    {
        $this->pdo->prepare("DELETE FROM kbs_mkt_webanfragen WHERE webseite_id = ? AND org_id = ? AND status <> 'uebernommen' AND erstellt_am < ?")
            ->execute([$webseiteId, $this->orgId, date('Y-m-d H:i:s', $jetzt - self::AUFBEWAHREN_TAGE * 86400)]);
    }

    private function vermerken(int $id, ?string $fehler, int $jetzt): void
    {
        $this->pdo->prepare('UPDATE kbs_mkt_webseiten SET geprueft_am = ?, fehler = ? WHERE id = ? AND org_id = ?')
            ->execute([date('Y-m-d H:i:s', $jetzt), $fehler === null ? null : Tresor::zu($this->orgId, mb_substr($fehler, 0, 300)), $id, $this->orgId]);
    }

    /** @return int Zahl der automatisch übernommenen Anfragen */
    private function pruefeWebseite(array $w, int $jetzt, ?KiModell $ki): int
    {
        $konto = $this->kontoDer($w) ?? throw new RuntimeException('Das Postfach ist nicht (mehr) eingerichtet.');
        $unlesbar = $this->lesen($w, $konto, $jetzt);
        $this->vermerken((int)$w['id'], $unlesbar > 0 ? "$unlesbar Mail(s) ließen sich nicht auswerten und wurden übergangen." : null, $jetzt);
        $stmt = $this->pdo->prepare("SELECT * FROM kbs_mkt_webanfragen WHERE webseite_id = ? AND org_id = ? AND status = 'neu' ORDER BY id");
        $stmt->execute([$w['id'], $this->orgId]);
        $uebernommen = 0;
        foreach ($stmt->fetchAll() as $z) {
            $uebernommen += $this->verarbeiten($z, $w, $jetzt, $ki) ? 1 : 0;
        }
        return $uebernommen;
    }

    /** Liest die neuen Mails (ohne sie als gelesen zu markieren). @return int Mails, die sich nicht auswerten ließen */
    private function lesen(array $w, array $konto, int $jetzt): int
    {
        return Postfachzugriff::mitPostfach($konto, function (Imap $imap) use ($w, $jetzt): int {
            $stand = self::stand($imap);
            $merken = $this->pdo->prepare('UPDATE kbs_mkt_webseiten SET uid_gueltig = ?, letzte_uid = ? WHERE id = ? AND org_id = ?');
            // Der Server hat die Nummern neu vergeben: ab jetzt weiterzählen, nichts Altes erneut melden
            if ((int)$w['uid_gueltig'] !== $stand['gueltig']) {
                $merken->execute([$stand['gueltig'], $stand['naechste'] - 1, $w['id'], $this->orgId]);
                return 0;
            }
            $letzte = (int)$w['letzte_uid'];
            $uids = array_slice(array_values(array_filter($imap->uidSuche(['UID', ($letzte + 1) . ':*']), static fn(int $u): bool => $u > $letzte)), 0, self::JE_LAUF);
            $neu = $this->pdo->prepare('INSERT IGNORE INTO kbs_mkt_webanfragen (org_id, webseite_id, uid_gueltig, uid, absender, betreff, auszug, erstellt_am) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $unlesbar = 0;
            foreach ($uids as $uid) {
                $roh = $imap->uidHole([$uid], self::MAIL_BYTES)[$uid] ?? null; // Verbindungsfehler: beim nächsten Lauf nachholen
                try {
                    if ($roh === null) {
                        throw new RuntimeException('keine Daten');
                    }
                    $m = self::vorfilter(Mime::parse($roh), $w);
                    if ($m !== null) {
                        $v = Tresor::werteZu($this->orgId, 'kbs_mkt_webanfragen', ['absender' => mb_substr($m['absender'], 0, 200), 'betreff' => mb_substr($m['betreff'], 0, 200), 'auszug' => $m['auszug']]);
                        $neu->execute([$this->orgId, $w['id'], $stand['gueltig'], $uid, $v['absender'], $v['betreff'], $v['auszug'], date('Y-m-d H:i:s', $jetzt)]);
                    }
                } catch (PDOException $ex) {
                    throw $ex;
                } catch (Throwable $ex) {
                    $unlesbar++;
                    error_log('[KBS] Web-Anfragen ' . (int)$w['id'] . ': Mail ' . $uid . ' übergangen: ' . $ex->getMessage());
                }
                $merken->execute([$stand['gueltig'], $uid, $w['id'], $this->orgId]);
            }
            return $unlesbar;
        });
    }

    /**
     * Kommt die Mail als Formular-Anfrage der Webseite in Frage (Domain und Stichwort, keine Antwort, nichts Automatisches)?
     * @return array{absender:string, betreff:string, stichwort:string, auszug:string}|null
     */
    private static function vorfilter(array $m, array $w): ?array
    {
        $kopf = $m['kopf'];
        $betreff = Mime::dekodiereKopf((string)($kopf['subject'] ?? ''));
        if (str_starts_with($betreff, self::BETREFF_INTERN) || !empty($kopf['in-reply-to']) || !empty($kopf['references'])
            || str_starts_with(strtolower(trim((string)($kopf['auto-submitted'] ?? ''))), 'auto-replied')) {
            return null;
        }
        $von = Mime::dekodiereKopf((string)($kopf['from'] ?? ''));
        $text = $betreff . "\n" . Mime::lesbarerText($m);
        $auszug = "Von: $von\n" . (empty($kopf['reply-to']) ? '' : 'Antwort an: ' . Mime::dekodiereKopf((string)$kopf['reply-to']) . "\n") . "Betreff: $text";
        $domain = preg_quote((string)$w['domain'], '/');
        if (!preg_match('/(?<![\p{L}\p{N}-])' . $domain . '(?![\p{L}\p{N}-]|\.[\p{L}\p{N}])/iu', $auszug)) {
            return null;
        }
        foreach (PosteingangWorkflow::begriffe((string)$w['begriffe']) as $b) {
            if (mb_stripos($text, $b) !== false) {
                return ['absender' => Kommunikation::adressen((string)($kopf['from'] ?? ''))[0]['adresse'] ?? '', 'betreff' => $betreff,
                    'stichwort' => $b, 'auszug' => mb_substr($auszug, 0, self::AUSZUG_ZEICHEN)];
            }
        }
        return null;
    }

    /** Stuft eine neue Anfrage ein und trägt sie ein. @return bool automatisch übernommen */
    private function verarbeiten(array $z, array $w, int $jetzt, ?KiModell $ki): bool
    {
        $id = (int)$z['id'];
        $angaben = null;
        $grund = '';
        try {
            $modellName = 'test';
            if ($ki === null) {
                $moeglich = KontakteKi::moeglich($this->pdo, $this->orgId);
                if (!$moeglich['ok']) {
                    throw new EingabeFehler($moeglich['grund']);
                }
                $ki = KiModelle::client($this->orgId, $moeglich['modell'], $this->pdo);
                $modellName = KiModelle::modellName($moeglich['modell']);
            }
            $angaben = WebAnfrageKi::pruefen($ki, $modellName, (string)$z['auszug']);
        } catch (Throwable $ex) {
            $grund = 'Die KI konnte nicht prüfen: ' . mb_substr($ex->getMessage(), 0, 200);
        }
        if ($angaben !== null && $angaben['einstufung'] === 'nein') {
            $this->setze($id, ['status' => 'verworfen', 'meldung' => 'Laut KI keine Kaufanfrage.']);
            return false;
        }
        if ($angaben !== null) {
            $grund = match (true) {
                $angaben['einstufung'] !== 'ja' => 'Die KI ist unsicher, ob das eine Kaufanfrage ist.',
                !$this->adressePasst($angaben['email'], (string)$z['auszug'], $w) => 'Die E-Mail-Adresse des Anfragenden ließ sich nicht sicher erkennen.',
                $angaben['nachname'] === '' => 'Der Name ließ sich nicht erkennen.',
                $this->heuteAutomatisch((int)$w['id'], $jetzt) >= self::JE_TAG => 'Obergrenze von ' . self::JE_TAG . ' automatischen Einträgen am Tag erreicht.',
                default => '',
            };
            $this->setze($id, ['vorname' => $angaben['vorname'], 'nachname' => $angaben['nachname'], 'firma' => $angaben['firma'],
                'email' => $angaben['email'], 'anliegen' => $angaben['anliegen']]);
        }
        if ($grund === '') {
            $verantwortlich = null;
            try {
                $verantwortlich = $this->eintragen($z, $w, $angaben, true, $jetzt);
            } catch (Throwable $ex) {
                error_log('[KBS] Web-Anfragen: Anfrage ' . $id . ' nicht eingetragen: ' . $ex->getMessage());
                $grund = 'Nicht automatisch eingetragen' . ($ex instanceof EingabeFehler ? ': ' . $ex->getMessage() : '.');
            }
            if ($verantwortlich !== null) {
                $this->bestaetigen($id, $w, $angaben, $jetzt);
                $this->benachrichtigen($id, $w, $verantwortlich, $angaben);
                return true;
            }
        }
        $this->setze($id, ['status' => 'pruefen', 'meldung' => $grund]);
        $this->benachrichtigen($id, $w, (int)$w['verantwortlich_id'], null);
        return false;
    }

    /** Die Adresse muss wörtlich in der Mail stehen und darf weder das Postfach selbst noch eine Systemadresse sein. */
    private function adressePasst(string $email, string $auszug, array $w): bool
    {
        if (!Kommunikation::gueltig($email) || mb_stripos($auszug, $email) === false) {
            return false;
        }
        $lokal = mb_strtolower((string)strstr($email, '@', true));
        foreach (self::SYSTEMADRESSEN as $s) {
            if (str_starts_with($lokal, $s)) {
                return false;
            }
        }
        return strcasecmp($email, (string)($this->kontoDer($w)['adresse'] ?? '')) !== 0;
    }

    private function heuteAutomatisch(int $webseiteId, int $jetzt): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_mkt_webanfragen WHERE webseite_id = ? AND org_id = ? AND automatisch = 1 AND bearbeitet_am >= ?');
        $stmt->execute([$webseiteId, $this->orgId, date('Y-m-d 00:00:00', $jetzt)]);
        return (int)$stmt->fetchColumn();
    }

    /** Setzt Spalten einer Anfrage; Personendaten werden verschlüsselt. */
    private function setze(int $id, array $werte): void
    {
        $werte = Tresor::werteZu($this->orgId, 'kbs_mkt_webanfragen', $werte);
        $setze = implode(', ', array_map(static fn(string $s): string => "`$s` = ?", array_keys($werte)));
        $this->pdo->prepare("UPDATE kbs_mkt_webanfragen SET $setze WHERE id = ? AND org_id = ?")->execute([...array_values($werte), $id, $this->orgId]);
    }

    /**
     * Kontakt und Verkaufschance, alles in einer Transaktion. Die Anfrage wird zuerst für diesen Vorgang belegt, damit
     * sie nie zweimal eingetragen wird. @return int zuständige Person der Chance
     */
    private function eintragen(array $z, array $w, array $angaben, bool $automatisch, int $jetzt): int
    {
        $this->pdo->beginTransaction();
        try {
            $belegt = $this->pdo->prepare("UPDATE kbs_mkt_webanfragen SET status = 'uebernommen', automatisch = ?, bearbeitet_am = ?, meldung = NULL
                WHERE id = ? AND org_id = ? AND status IN ('neu','pruefen','verworfen')");
            $belegt->execute([$automatisch ? 1 : 0, date('Y-m-d H:i:s', $jetzt), $z['id'], $this->orgId]);
            if ($belegt->rowCount() !== 1) {
                throw new EingabeFehler('Diese Anfrage ist schon übernommen.');
            }
            $crm = new Crm($this->pdo, $this->orgId);
            $kontakte = new Kontakte($this->pdo, $this->orgId);
            $kontaktId = Kommunikation::kontaktZuAdressen($this->pdo, $this->orgId, [$angaben['email']])
                ?? $this->kontaktAnlegen($kontakte, $angaben, (string)$w['domain']);
            $kontakt = $kontakte->nachId($kontaktId);
            // Ist die zuständige Person deaktiviert oder gelöscht, übernimmt der erste Administrator
            $zustaendig = $this->benutzer((int)$w['verantwortlich_id']) !== null ? (int)$w['verantwortlich_id']
                : (int)($this->ersterAdmin()['id'] ?? throw new EingabeFehler('Es gibt keinen aktiven Benutzer, der zuständig sein kann.'));
            $anfrage = 'Anfrage über ' . $w['domain'] . ($angaben['anliegen'] !== '' ? ': ' . $angaben['anliegen'] : '')
                . "\n\n" . mb_substr((string)$z['auszug'], 0, 3000);

            $offen = $this->pdo->prepare('SELECT id, verantwortlich_id FROM kbs_crm_chancen WHERE org_id = ? AND phase IN (\'' . implode("','", Crm::OFFEN) . '\')
                AND (ansprechpartner_id = ? OR kontakt_id = ?) ORDER BY geaendert_am DESC, id DESC LIMIT 1');
            $offen->execute([$this->orgId, $kontaktId, $kontaktId]);
            $chance = $offen->fetch();
            if ($chance) {
                $chanceId = (int)$chance['id'];
                $crm->aktivitaetAnlegen(['art' => 'mail', 'chance_id' => $chanceId, 'text' => mb_substr($anfrage, 0, 5000)], $zustaendig);
                if ($chance['verantwortlich_id'] !== null && $this->benutzer((int)$chance['verantwortlich_id']) !== null) {
                    $zustaendig = (int)$chance['verantwortlich_id'];
                }
            } else {
                $person = $kontakt['typ'] === 'person';
                $name = trim($angaben['vorname'] . ' ' . $angaben['nachname']);
                $chanceId = $crm->speichern(null, ['titel' => mb_substr('Web-Anfrage ' . $w['domain'] . ' – ' . $name, 0, 190), 'phase' => 'neu',
                    'kontakt_id' => $person ? $kontakt['firma_id'] : $kontaktId, 'ansprechpartner_id' => $person ? $kontaktId : null,
                    'verantwortlich_id' => $zustaendig, 'naechster_schritt' => 'Zurückmelden', 'naechster_schritt_am' => date('Y-m-d', $jetzt), 'notiz' => $anfrage], $zustaendig);
            }
            // Der Mailauszug steht jetzt im CRM
            $this->setze((int)$z['id'], ['chance_id' => $chanceId, 'vorname' => $angaben['vorname'], 'nachname' => $angaben['nachname'], 'firma' => $angaben['firma'],
                'email' => $angaben['email'], 'auszug' => '']);
            $this->pdo->commit();
            return $zustaendig;
        } catch (Throwable $ex) {
            $this->pdo->rollBack();
            throw $ex;
        }
    }

    /** Neuer Kontakt aus den Angaben der Anfrage; eine gleichnamige Firma wird verwendet, nie geändert. */
    private function kontaktAnlegen(Kontakte $kontakte, array $angaben, string $domain): int
    {
        $firmaId = null;
        if ($angaben['firma'] !== '') {
            foreach ($kontakte->liste($angaben['firma'], 'firma', '', 5000) as $f) {
                if (mb_strtolower(trim((string)$f['firmenname'])) === mb_strtolower($angaben['firma'])) {
                    $firmaId = (int)$f['id'];
                    break;
                }
            }
            $firmaId ??= $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => $angaben['firma']]);
        }
        return $kontakte->speichern(null, ['typ' => 'person', 'vorname' => $angaben['vorname'], 'nachname' => $angaben['nachname'],
            'email' => $angaben['email'], 'firma_id' => $firmaId, 'notiz' => 'Aus einer Web-Anfrage über ' . $domain . '.']);
    }

    // ---------- Mails ----------

    /**
     * Der Name für die Anrede – nur, wenn er wie ein Name aussieht. Er stammt aus dem Formular und geht an eine Adresse, die
     * dort ebenfalls frei eingetragen wurde: Sonst ließe sich darüber beliebiger Text an Dritte schicken.
     */
    public static function anredeName(string $vorname, string $nachname): string
    {
        $name = trim($vorname . ' ' . $nachname);
        $wort = "(?:(?:Dr|Prof|Dipl|Ing)\.|[\p{L}](?:[\p{L}'’-]*[\p{L}])?|[\p{L}]\.)";
        return mb_strlen($name) <= 60 && preg_match("/^{$wort}(?: {$wort}){0,4}$/u", $name) ? $name : '';
    }

    /** Bestätigung an den Anfragenden. @return string|null Grund, warum nichts gesendet wurde */
    private function bestaetigen(int $anfrageId, array $w, array $angaben, int $jetzt): ?string
    {
        $email = (string)$angaben['email'];
        $hash = Krypto::hmac('webanfrage|' . $this->orgId . '|' . mb_strtolower($email));
        $schon = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_mkt_webanfragen WHERE org_id = ? AND email_hash = ? AND id <> ? AND bestaetigung = 'gesendet' AND bestaetigt_am > ?");
        $schon->execute([$this->orgId, $hash, $anfrageId, date('Y-m-d H:i:s', $jetzt - 86400)]);
        if ((int)$schon->fetchColumn() > 0) {
            $meldung = 'Keine zweite Bestätigung an diese Adresse innerhalb von 24 Stunden.';
            $this->setze($anfrageId, ['bestaetigung' => 'keine', 'meldung' => $meldung]);
            return $meldung;
        }
        // Vor dem Versand als unklar vermerken: Bricht der Lauf mittendrin ab, geht die Mail nicht zweimal raus
        $this->setze($anfrageId, ['bestaetigung' => 'fehler', 'email_hash' => $hash, 'meldung' => 'Versand begonnen, Ergebnis unbekannt – bitte vor dem erneuten Senden im Ordner „Gesendet“ nachsehen.']);
        $werte = ['{name}' => self::anredeName((string)$angaben['vorname'], (string)$angaben['nachname']), '{website}' => (string)$w['domain']];
        $einsetzen = static fn(string $t): string => (string)preg_replace('/[ \t]+(?=[,!.:])/', '', strtr($t, $werte));
        try {
            $this->senden($w, (int)$w['verantwortlich_id'], $email, $einsetzen((string)$w['betreff']), $einsetzen((string)$w['text']));
        } catch (Throwable $ex) {
            $meldung = mb_substr($ex->getMessage(), 0, 300);
            $this->setze($anfrageId, ['meldung' => $meldung]);
            return $meldung;
        }
        $this->setze($anfrageId, ['bestaetigung' => 'gesendet', 'bestaetigt_am' => date('Y-m-d H:i:s', $jetzt), 'meldung' => null]);
        return null;
    }

    /** Nachricht an die zuständige Person. $angaben null: Die Anfrage wartet auf Prüfung. Ein Fehler hält nichts auf. */
    private function benachrichtigen(int $anfrageId, array $w, int $empfaengerId, ?array $angaben): void
    {
        $b = $this->benutzer($empfaengerId) ?? $this->ersterAdmin();
        if ($b === null || !Kommunikation::gueltig((string)$b['email'])) {
            return;
        }
        if ($angaben === null) {
            $betreff = self::BETREFF_INTERN . ' Bitte prüfen: Anfrage über ' . $w['domain'];
            $text = 'Guten Tag ' . $b['name'] . ",\n\nüber " . $w['domain'] . ' ist eine Anfrage eingegangen, die KBS nicht sicher einordnen kann. Bitte unter Marketing → Web-Anfragen übernehmen oder verwerfen.'
                . "\n\n" . absoluteUrl('marketing/web-anfragen.php');
        } else {
            $z = $this->zeile($anfrageId);
            $betreff = self::BETREFF_INTERN . ' Neue Anfrage über ' . $w['domain'];
            $text = 'Guten Tag ' . $b['name'] . ",\n\neine neue Anfrage steht im CRM. Bitte zurückmelden.\n\nName: " . trim($angaben['vorname'] . ' ' . $angaben['nachname'])
                . ($angaben['firma'] !== '' ? "\nFirma: " . $angaben['firma'] : '') . "\nE-Mail: " . $angaben['email']
                . ($z !== null && $z['chance_id'] ? "\n\n" . absoluteUrl('crm/ansehen.php', ['id' => (int)$z['chance_id']]) : '');
        }
        try {
            $this->senden($w, $empfaengerId, (string)$b['email'], $betreff, $text);
        } catch (Throwable $ex) {
            error_log('[KBS] Web-Anfragen: Benachrichtigung zur Anfrage ' . $anfrageId . ' nicht gesendet: ' . $ex->getMessage());
        }
    }

    private function senden(array $w, int $absenderId, string $an, string $betreff, string $text): void
    {
        $konto = $this->kontoDer($w) ?? throw new RuntimeException('Das Postfach ist nicht (mehr) eingerichtet.');
        $absender = $this->benutzer($absenderId) ?? $this->ersterAdmin() ?? throw new RuntimeException('Kein Benutzer für den Versand.');
        $nachricht = Kommunikation::nachricht($this->organisation(), $absender, $konto, ['an' => $an, 'betreff' => $betreff, 'text' => $text], null, $this->pdo);
        $nachricht['mail']['automatisch'] = true;
        Kommunikation::senden($konto, $nachricht);
    }

    // ---------- Postfach ----------

    private function ersterAdmin(): ?array
    {
        foreach ((new Benutzer($this->pdo, $this->orgId))->liste() as $b) {
            if ((int)$b['aktiv'] === 1 && $b['rolle'] === 'admin') {
                return $b;
            }
        }
        return null;
    }

    private function kontoDer(array $w): ?array
    {
        $b = $w['postfach'] === 'eigen' ? $this->benutzer((int)$w['besitzer_id']) : $this->ersterAdmin();
        return $b === null ? null : (Kommunikation::konten($this->organisation(), (int)$b['id'], $this->pdo)[$w['postfach']] ?? null);
    }

    /** @return array{gueltig:int, naechste:int} */
    private static function stand(Imap $imap): array
    {
        $stand = $imap->stand('INBOX');
        if ($stand['naechste'] < 1) { // Server ohne UIDNEXT
            $uids = $imap->uidSuche(['ALL']);
            $stand['naechste'] = ($uids === [] ? 0 : max($uids)) + 1;
        }
        return $stand;
    }
}
