<?php
declare(strict_types=1);

/**
 * Darf eine Adresse für Werbung genutzt werden? Je Organisation, Kanal (Mail, Telefon) und Adresse.
 *
 * Es wird nur angehängt, der letzte Eintrag gilt; so bleibt nachvollziehbar, seit wann und woher eine Erlaubnis kommt. Der Status
 * hängt an der Adresse, nicht am Kontakt: Eine neue Mailadresse ist ungeklärt, ein Widerspruch gilt für jeden Kontakt mit dieser
 * Nummer. Für Mail führt die Sperrliste (Abmeldungen). Datensicherungen spielen diese Tabelle nicht zurück.
 */
final class Werbestatus
{
    public const KANAELE = ['mail' => 'E-Mail', 'telefon' => 'Telefon'];
    public const STATUS = ['ungeklaert' => 'ungeklärt', 'einwilligung' => 'Einwilligung', 'bestandskunde' => 'Bestandskunde',
        'mutmasslich' => 'mutmaßliche Einwilligung', 'widersprochen' => 'widersprochen'];
    /** Mögliche Status je Kanal. */
    public const JE_KANAL = ['mail' => ['ungeklaert', 'einwilligung', 'bestandskunde', 'widersprochen'],
        'telefon' => ['ungeklaert', 'einwilligung', 'mutmasslich', 'widersprochen']];
    /** Werbung an Bestandskunden ohne Einwilligung (§ 7 Abs. 3 UWG): alle vier Punkte müssen einzeln bestätigt sein. */
    public const VORAUSSETZUNGEN = [
        'verkauf' => 'Adresse aus einem Verkauf erhalten',
        'aehnlich' => 'Werbung nur für eigene ähnliche Waren oder Leistungen',
        'kein_widerspruch' => 'Die Person hat nicht widersprochen',
        'hinweis' => 'Hinweis auf das Widerspruchsrecht bei der Erhebung und in jeder Mail',
    ];
    private const ERLAUBT = ['einwilligung', 'bestandskunde', 'mutmasslich'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Nummer nur aus Ziffern, deutsche Vorwahl als 0 („+49 (0) 981 / 123“ → „0981123“). */
    public static function nummer(string $telefon): string
    {
        $n = (string)preg_replace('/^[^0-9+]+/', '', $telefon); // „Tel. “, „(“, geschützte Leerzeichen
        if (preg_match('/^(\+|00|49)/', $n)) {
            $n = str_replace('(0)', '', $n);
        }
        $n = (string)preg_replace('/\D/', '', (string)preg_replace('/^\+/', '00', $n));
        if (str_starts_with($n, '49') && strlen($n) >= 8) {
            $n = '00' . $n; // „49 981 …“ ohne Plus; eine Vorwahl beginnt sonst immer mit 0
        }
        return str_starts_with($n, '0049') ? '0' . ltrim(substr($n, 4), '0') : $n;
    }

    private static function norm(string $kanal, string $adresse): string
    {
        return $kanal === 'telefon' ? self::nummer($adresse) : mb_strtolower(trim($adresse));
    }

    public function hash(string $kanal, string $adresse): string
    {
        return Krypto::hmac('werbestatus|' . $this->orgId . '|' . $kanal . '|' . self::norm($kanal, $adresse));
    }

    // ---------- Lesen ----------

    public function status(string $kanal, string $adresse): string
    {
        return $this->statusListe($kanal, [$adresse])[$adresse];
    }

    /**
     * Status mehrerer Adressen mit einer Abfrage.
     * @param list<string> $adressen
     * @return array<string, string> Adresse => Status
     */
    public function statusListe(string $kanal, array $adressen): array
    {
        $erg = [];
        $hashes = [];
        foreach ($adressen as $a) {
            $erg[$a] = 'ungeklaert';
            if (self::norm($kanal, (string)$a) !== '') {
                $hashes[$a] = $this->hash($kanal, (string)$a);
            }
        }
        foreach (array_chunk(array_values(array_unique($hashes)), 500) as $teil) {
            $stmt = $this->pdo->prepare('SELECT adresse_hash, status FROM kbs_mkt_werbestatus WHERE id IN (
                SELECT MAX(id) FROM kbs_mkt_werbestatus WHERE org_id = ? AND kanal = ? AND adresse_hash IN (' . implode(',', array_fill(0, count($teil), '?')) . ') GROUP BY adresse_hash)');
            $stmt->execute([$this->orgId, $kanal, ...$teil]);
            $status = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($hashes as $a => $h) {
                $erg[$a] = $status[$h] ?? $erg[$a];
            }
        }
        if ($kanal === 'mail') {
            foreach ((new Marketing($this->pdo, $this->orgId))->gesperrteAus(array_map('strval', array_keys($hashes))) as $a) {
                $erg[$a] = 'widersprochen';
            }
        }
        return $erg;
    }

    public function mailErlaubt(string $email): bool
    {
        return in_array($this->status('mail', $email), self::ERLAUBT, true);
    }

    public function anrufErlaubt(string $telefon): bool
    {
        return in_array($this->status('telefon', $telefon), self::ERLAUBT, true);
    }

    /** Nummer, unter der ein Kontakt angerufen werden darf: Festnetz vor Mobil; keine, sobald eine der Nummern widersprochen ist. */
    public function anrufNummer(array $kontakt): ?string
    {
        $nummern = array_values(array_filter([trim((string)($kontakt['telefon'] ?? '')), trim((string)($kontakt['mobil'] ?? ''))], fn(string $n) => self::nummer($n) !== ''));
        $status = $this->statusListe('telefon', $nummern);
        if (in_array('widersprochen', $status, true)) {
            return null;
        }
        foreach ($nummern as $n) {
            if (in_array($status[$n], self::ERLAUBT, true)) {
                return $n;
            }
        }
        return null;
    }

    /** Alle Einträge zu einer Adresse, neueste zuerst. */
    public function verlauf(string $kanal, string $adresse): array
    {
        if (self::norm($kanal, $adresse) === '') {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT w.*, b.name AS benutzer FROM kbs_mkt_werbestatus w LEFT JOIN kbs_benutzer b ON b.id = w.benutzer_id AND b.org_id = w.org_id
            WHERE w.org_id = ? AND w.kanal = ? AND w.adresse_hash = ? ORDER BY w.id DESC');
        $stmt->execute([$this->orgId, $kanal, $this->hash($kanal, $adresse)]);
        return $stmt->fetchAll();
    }

    /** Tag des letzten Widerspruchs, den keine spätere Einwilligung aufgehoben hat; „ungeklärt“ danach ändert daran nichts. */
    private function widerspruchSeit(string $kanal, string $adresse): ?string
    {
        foreach ($this->verlauf($kanal, $adresse) as $z) {
            if (in_array($z['status'], ['widersprochen', 'einwilligung'], true)) {
                return $z['status'] === 'widersprochen' ? (string)$z['stand_am'] : null;
            }
        }
        return null;
    }

    // ---------- Schreiben ----------

    /**
     * Prüft die Angaben, die nicht vom Kontakt abhängen.
     * @return array{status:string, quelle:string, begruendung:string, stand_am:string, nummern:list<string>}
     */
    private function pruefen(string $kanal, array $d): array
    {
        $status = (string)($d['status'] ?? '');
        if (!isset(self::KANAELE[$kanal], self::STATUS[$status])) {
            throw new EingabeFehler('Bitte einen Status wählen.');
        }
        if (!in_array($status, self::JE_KANAL[$kanal], true)) {
            throw new EingabeFehler($status === 'mutmasslich' ? 'Eine mutmaßliche Einwilligung gibt es nur für Werbung per Telefon.' : 'Die Ausnahme für Bestandskunden gilt nur für Werbung per E-Mail.');
        }
        $quelle = trim((string)($d['quelle'] ?? ''));
        $begruendung = trim((string)($d['begruendung'] ?? ''));
        if ($status !== 'ungeklaert' && $quelle === '') {
            throw new EingabeFehler('Bitte die Quelle angeben, z. B. „Auftrag vom 2. Mai 2024“ oder „Formular auf der Messe“.');
        }
        if (mb_strlen($quelle) > 500 || mb_strlen($begruendung) > 2000) {
            throw new EingabeFehler('Quelle (500 Zeichen) oder Begründung (2000 Zeichen) ist zu lang.');
        }
        $stand = datumEingabe((string)($d['stand_am'] ?? ''), 'Datum', $status !== 'ungeklaert') ?? date('Y-m-d');
        if ($stand > date('Y-m-d')) {
            throw new EingabeFehler('Das Datum darf nicht in der Zukunft liegen.');
        }
        if ($status === 'bestandskunde' && array_diff(array_keys(self::VORAUSSETZUNGEN), (array)($d['bestaetigt'] ?? [])) !== []) {
            throw new EingabeFehler('„Bestandskunde“ geht nur, wenn alle vier Voraussetzungen erfüllt sind. Sonst braucht ihr eine Einwilligung.');
        }
        if ($status === 'mutmasslich' && $begruendung === '') {
            throw new EingabeFehler('Bitte eine Begründung angeben: Warum ist anzunehmen, dass der Betrieb den Anruf wünscht?');
        }
        $nummern = array_values(array_intersect(['telefon', 'mobil'], (array)($d['nummern'] ?? [])));
        if ($kanal === 'telefon' && in_array($status, self::ERLAUBT, true) && $nummern === []) {
            throw new EingabeFehler('Bitte angeben, für welche Nummer die Erlaubnis gilt (Festnetz, Mobil).');
        }
        if ($nummern === [] || !in_array($status, self::ERLAUBT, true)) {
            $nummern = ['telefon', 'mobil'];
        }
        return ['status' => $status, 'quelle' => $quelle, 'begruendung' => $begruendung, 'stand_am' => $stand, 'nummern' => $nummern];
    }

    /** @param array{status:string, quelle?:string, stand_am?:string, begruendung?:string, bestaetigt?:list<string>, nummern?:list<string>} $d */
    public function setzen(int $kontaktId, string $kanal, array $d, int $benutzerId): void
    {
        $w = $this->pruefen($kanal, $d);
        $k = (new Kontakte($this->pdo, $this->orgId))->nachId($kontaktId) ?? throw new EingabeFehler('Kontakt nicht gefunden.');
        $felder = $kanal === 'mail' ? ['email'] : $w['nummern'];
        $adressen = [];
        foreach ($felder as $f) {
            if (self::norm($kanal, (string)$k[$f]) !== '') {
                $adressen[self::norm($kanal, (string)$k[$f])] = trim((string)$k[$f]);
            }
        }
        if ($adressen === []) {
            throw new EingabeFehler($kanal === 'mail' ? 'Beim Kontakt fehlt die E-Mail-Adresse.' : 'Beim Kontakt fehlt die Nummer.');
        }
        $status = $w['status'];
        if ($status === 'mutmasslich' && $k['typ'] !== 'firma' && empty($k['firma_id'])) {
            throw new EingabeFehler('Eine Person ohne Firma gilt als Verbraucher: Werbeanrufe brauchen hier eine ausdrückliche Einwilligung.');
        }
        if ($kanal === 'mail' && $status !== 'widersprochen' && (new Marketing($this->pdo, $this->orgId))->gesperrt((string)$k['email'])) {
            throw new EingabeFehler('Die Adresse steht auf der Sperrliste. Bitte die Sperre zuerst dort aufheben.');
        }
        if ($kanal === 'telefon' && in_array($status, self::ERLAUBT, true)) {
            $jetzt = $this->statusListe('telefon', array_values(array_filter([(string)$k['telefon'], (string)$k['mobil']], fn(string $n) => self::nummer($n) !== '')));
            foreach ($jetzt as $nummer => $alt) {
                $seit = $this->widerspruchSeit('telefon', (string)$nummer);
                if ($seit !== null && $status === 'mutmasslich') {
                    throw new EingabeFehler('Der Kontakt hat Werbeanrufen widersprochen. Danach zählt nur eine ausdrückliche Einwilligung.');
                }
                if ($seit !== null && $w['stand_am'] < $seit) {
                    throw new EingabeFehler('Der Kontakt hat Werbeanrufen am ' . datumDe($seit) . ' widersprochen. Es zählt nur eine Einwilligung, die danach erteilt wurde.');
                }
                if ($alt === 'widersprochen' && !isset($adressen[self::nummer((string)$nummer)])) {
                    throw new EingabeFehler('Für die andere Nummer des Kontakts gilt noch ein Widerspruch. Bitte die Einwilligung für beide Nummern eintragen.');
                }
            }
        }
        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            foreach ($adressen as $adresse) {
                $this->anhaengen($kanal, $adresse, $w, $kontaktId, $benutzerId);
            }
            if ($kanal === 'mail' && $status === 'widersprochen') {
                (new Marketing($this->pdo, $this->orgId))->sperren((string)$k['email'], 'manuell');
            }
            if ($eigene) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Dieselbe Angabe für mehrere Kontakte. Kontakte, bei denen sie nicht geht, werden mit Grund gemeldet.
     * @param list<int> $kontaktIds
     * @return array{gesetzt:int, uebersprungen:list<string>}
     */
    public function sammelSetzen(array $kontaktIds, string $kanal, array $d, int $benutzerId): array
    {
        $this->pruefen($kanal, $d);
        if ($kontaktIds === []) {
            throw new EingabeFehler('Bitte mindestens einen Kontakt wählen.');
        }
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $erg = ['gesetzt' => 0, 'uebersprungen' => []];
        foreach (array_unique(array_map('intval', $kontaktIds)) as $id) {
            try {
                $this->setzen($id, $kanal, $d, $benutzerId);
                $erg['gesetzt']++;
            } catch (EingabeFehler $e) {
                $k = $kontakte->nachId($id);
                $erg['uebersprungen'][] = ($k ? Kontakte::name($k) : 'Kontakt ' . $id) . ': ' . $e->getMessage();
            }
        }
        return $erg;
    }

    /** Eintrag aus der Sperrliste (Abmeldung, Sperre von Hand oder aufgehoben); ohne Wiederholung desselben Status. */
    public function ausSperrliste(string $email, string $status, string $quelle): void
    {
        $letzter = $this->verlauf('mail', $email)[0]['status'] ?? '';
        if ($letzter !== $status) {
            $this->anhaengen('mail', $email, ['status' => $status, 'quelle' => $quelle, 'begruendung' => '', 'stand_am' => date('Y-m-d')], null, null);
        }
    }

    private function anhaengen(string $kanal, string $adresse, array $w, ?int $kontaktId, ?int $benutzerId): void
    {
        $this->pdo->prepare('INSERT INTO kbs_mkt_werbestatus (org_id, kanal, adresse_hash, kontakt_id, adresse, status, quelle, begruendung, stand_am, benutzer_id, erstellt_am)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$this->orgId, $kanal, $this->hash($kanal, $adresse), $kontaktId, Tresor::zu($this->orgId, $adresse),
            $w['status'], Tresor::zu($this->orgId, $w['quelle']), Tresor::zu($this->orgId, $w['begruendung']), $w['stand_am'], $benutzerId ?: null, date('Y-m-d H:i:s')]);
    }

    /** Hashes aller Adressen dieser Kontakte. @return array<string, true> */
    private function hashes(array $kontakte): array
    {
        $erg = [];
        foreach ($kontakte as $k) {
            foreach (['email' => 'mail', 'telefon' => 'telefon', 'mobil' => 'telefon'] as $feld => $kanal) {
                if (self::norm($kanal, (string)$k[$feld]) !== '') {
                    $erg[$this->hash($kanal, (string)$k[$feld])] = true;
                }
            }
        }
        return $erg;
    }

    /**
     * Kontakt gelöscht: Seine Einträge verschwinden samt denen aus der Sperrliste, ein geltender Widerspruch bleibt als Hash ohne
     * Klartext. Nutzt ein anderer Kontakt dieselbe Adresse, bleiben auch zurückgenommene Erlaubnisse als Hash stehen, sonst lebte
     * eine ältere Einwilligung wieder auf.
     */
    public function kontaktGeloescht(array $kontakt): void
    {
        $id = (int)$kontakt['id'];
        $stmt = $this->pdo->prepare('SELECT DISTINCT adresse_hash FROM kbs_mkt_werbestatus WHERE org_id = ? AND kontakt_id = ?');
        $stmt->execute([$this->orgId, $id]);
        $betroffen = array_unique([...$stmt->fetchAll(PDO::FETCH_COLUMN), ...array_keys($this->hashes([$kontakt]))]);
        if ($betroffen === []) {
            return;
        }
        $stmt = $this->pdo->prepare('SELECT DISTINCT adresse_hash FROM kbs_mkt_werbestatus WHERE org_id = ? AND adresse_hash IN (' . implode(',', array_fill(0, count($betroffen), '?')) . ')');
        $stmt->execute([$this->orgId, ...array_values($betroffen)]);
        $betroffen = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($betroffen === []) {
            return; // der Regelfall ohne Werbestatus: nicht erst alle Kontakte lesen
        }
        $stmt = $this->pdo->prepare('SELECT email, telefon, mobil FROM kbs_kontakte WHERE org_id = ? AND id <> ?');
        $stmt->execute([$this->orgId, $id]);
        $andere = $this->hashes($stmt->fetchAll());
        $lesen = $this->pdo->prepare('SELECT id, kontakt_id, status FROM kbs_mkt_werbestatus WHERE org_id = ? AND adresse_hash = ? ORDER BY id DESC');
        $anonym = $this->pdo->prepare("UPDATE kbs_mkt_werbestatus SET kontakt_id = NULL, adresse = NULL, quelle = '', begruendung = '', benutzer_id = NULL WHERE id = ?");
        $weg = $this->pdo->prepare('DELETE FROM kbs_mkt_werbestatus WHERE id = ?');
        foreach ($betroffen as $hash) {
            $lesen->execute([$this->orgId, $hash]);
            $zeilen = $lesen->fetchAll();
            $geteilt = isset($andere[$hash]) || array_filter($zeilen, fn(array $z) => $z['kontakt_id'] !== null && (int)$z['kontakt_id'] !== $id) !== [];
            foreach ($zeilen as $i => $z) {
                $eigene = (int)$z['kontakt_id'] === $id;
                if ($geteilt && !$eigene) {
                    continue;
                }
                $behalten = $geteilt ? !in_array($z['status'], self::ERLAUBT, true) : $i === 0 && $z['status'] === 'widersprochen';
                ($behalten ? $anonym : $weg)->execute([(int)$z['id']]);
            }
        }
    }
}
