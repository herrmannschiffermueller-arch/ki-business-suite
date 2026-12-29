<?php
declare(strict_types=1);

/** Kontakte (Personen und Firmen) je Organisation. */
final class Kontakte
{
    public const FELDER = [
        'anrede' => 20, 'vorname' => 80, 'nachname' => 80, 'firmenname' => 150, 'position' => 100, 'email' => 190, 'rechnungsmail' => 190, 'telefon' => 40,
        'mobil' => 40, 'fax' => 40, 'strasse' => 150, 'plz' => 10, 'ort' => 100, 'land' => 60, 'website' => 190, 'ust_id' => 20,
    ];
    /** Felder, die eine Person aus ihrer Firma übernimmt. */
    public const VON_FIRMA = ['strasse', 'plz', 'ort', 'land', 'website'];
    public const ANREDEN = ['', 'Frau', 'Herr', 'Divers'];
    /** Rolle einer Person (Spalte kontakt_rolle): Schlüssel => Bezeichnung. Firmen haben keine Rolle. */
    public const ROLLEN = [
        'rechnungskontakt' => 'Rechnungskontakt', 'geschaeftsfuehrer' => 'Geschäftsführung', 'teamleitung' => 'Teamleitung', 'einkauf' => 'Einkauf',
        'personal' => 'Personal', 'vertrieb' => 'Vertrieb', 'marketing' => 'Marketing', 'fuhrpark' => 'Fuhrpark', 'controlling' => 'Controlling',
        'projektmanagement' => 'Projektmanagement', 'andere' => 'Andere',
    ];
    /** Beziehung zur Organisation; eine Person mit Firma übernimmt sie von der Firma. */
    public const BEZIEHUNGEN = ['kunde', 'lieferant', 'partner'];

    /** Listenfilter in Menü und Kontaktliste: Kennung (?rolle=) => Name der Liste. */
    public const LISTEN = ['kunde' => 'Debitoren', 'lieferant' => 'Kreditoren', 'partner' => 'Partner', 'sonstige' => 'Sonstige'];
    /** Auswahl „Zuordnung“ im Formular. Gespeichert wird in den Kennzeichen kunde (Debitor), lieferant (Kreditor) und partner. */
    public const ZUORDNUNGEN = ['debitor' => 'Debitor (Kunde)', 'kreditor' => 'Kreditor (Lieferant)', 'beide' => 'Debitor und Kreditor', 'partner' => 'Partner', 'sonstige' => 'Sonstige'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** @return array{kunde:int, lieferant:int, partner:int} Kennzeichen zur Zuordnung; $zugleichPartner zählt nur bei Debitor und Kreditor. */
    public static function kennzeichen(string $zuordnung, bool $zugleichPartner): array
    {
        $kunde = in_array($zuordnung, ['debitor', 'beide'], true);
        $lieferant = in_array($zuordnung, ['kreditor', 'beide'], true);
        return ['kunde' => (int)$kunde, 'lieferant' => (int)$lieferant, 'partner' => (int)($zuordnung === 'partner' || (($kunde || $lieferant) && $zugleichPartner))];
    }

    public static function zuordnung(array $k): string
    {
        return match (true) {
            !empty($k['kunde']) && !empty($k['lieferant']) => 'beide',
            !empty($k['kunde']) => 'debitor',
            !empty($k['lieferant']) => 'kreditor',
            !empty($k['partner']) => 'partner',
            default => 'sonstige',
        };
    }

    /** Schilder „Debitor“, „Kreditor“, „Partner“ eines Kontakts. */
    public static function schilder(array $k): string
    {
        return implode(' ', array_filter([
            !empty($k['kunde']) ? '<span class="badge badge-akzent">Debitor</span>' : '',
            !empty($k['lieferant']) ? '<span class="badge">Kreditor</span>' : '',
            !empty($k['partner']) ? '<span class="badge">Partner</span>' : '',
        ]));
    }

    /** Darf der Kontakt selbst bewertet werden? Personen mit Firma zeigen die Bewertung der Firma. */
    public static function bewertbarerKontakt(array $k): bool
    {
        return $k['typ'] === 'firma' || empty($k['firma_id']);
    }

    public static function name(array $k): string
    {
        if ($k['typ'] === 'firma') {
            return (string)$k['firmenname'];
        }
        return trim($k['vorname'] . ' ' . $k['nachname']);
    }

    public static function rolleName(array $k): string
    {
        return self::ROLLEN[$k['kontakt_rolle'] ?? ''] ?? '';
    }

    /** Anschrift als Zeilen (für Rechnungen). */
    public function anschrift(array $k): array
    {
        $zeilen = [];
        if ($k['typ'] === 'person' && $k['firma_id']) {
            $firma = $this->nachId((int)$k['firma_id']);
            if ($firma) {
                $zeilen[] = $firma['firmenname'];
                $k['strasse'] = $k['strasse'] ?: $firma['strasse'];
                $k['plz'] = $k['plz'] ?: $firma['plz'];
                $k['ort'] = $k['ort'] ?: $firma['ort'];
                $k['land'] = $k['land'] ?: $firma['land'];
            }
        }
        $zeilen[] = $k['typ'] === 'person' ? trim($k['anrede'] . ' ' . $k['vorname'] . ' ' . $k['nachname']) : $k['firmenname'];
        if ($k['strasse'] !== '') {
            $zeilen[] = $k['strasse'];
        }
        $ort = trim($k['plz'] . ' ' . $k['ort']);
        if ($ort !== '') {
            $zeilen[] = $ort;
        }
        $land = Laender::land((string)$k['land']);
        if ($land !== '' && $land !== 'Deutschland') {
            $zeilen[] = $land;
        }
        return array_values(array_filter($zeilen, fn($z) => trim($z) !== ''));
    }

    public function liste(string $suche = '', string $typ = '', string $rolle = '', int $grenze = 500): array
    {
        $sql = 'SELECT k.*, f.firmenname AS firma_name, f.ort AS firma_ort FROM kbs_kontakte k LEFT JOIN kbs_kontakte f ON f.id = k.firma_id AND f.org_id = k.org_id WHERE k.org_id = ?';
        $p = [$this->orgId];
        if (in_array($typ, ['person', 'firma'], true)) {
            $sql .= ' AND k.typ = ?';
            $p[] = $typ;
        }
        $sql .= self::rollenFilter($rolle);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($p);
        // Suche und Sortierung in PHP (die Spalten sind verschlüsselt)
        $treffer = array_filter($stmt->fetchAll(), fn($k) => Tresor::passt($suche, $k['vorname'], $k['nachname'], $k['firmenname'], $k['email'], $k['ort'], (string)$k['lieferantennummer'],
            $k['firma_name'], trim($k['vorname'] . ' ' . $k['nachname'])));
        $sortiert = Tresor::sortieren(array_values($treffer), fn($k) => ($k['firmenname'] !== '' ? $k['firmenname'] : $k['nachname']) . ' ' . $k['vorname']);
        return array_slice($sortiert, 0, max(1, $grenze));
    }

    /** SQL-Bedingung (Tabelle k) zu einer Liste aus LISTEN, sonst leer. */
    private static function rollenFilter(string $rolle): string
    {
        return match ($rolle) {
            'kunde' => ' AND k.kunde = 1',
            'lieferant' => ' AND k.lieferant = 1',
            'partner' => ' AND k.partner = 1',
            'sonstige' => ' AND k.kunde = 0 AND k.lieferant = 0 AND k.partner = 0',
            default => '',
        };
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_kontakte WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Für Auswahllisten: id => Anzeigename (Personen mit Firma).
     * $nurKunden beschränkt auf Debitoren (Kennzeichen „kunde“); der Kontakt $behalten bleibt trotzdem wählbar.
     */
    public function auswahl(?string $typ = null, bool $nurKunden = false, int $behalten = 0): array
    {
        $liste = [];
        foreach ($this->kunden($typ ?? '', $nurKunden, $behalten) as $k) {
            $liste[(int)$k['id']] = self::name($k) . ($k['typ'] === 'person' && $k['firma_name'] ? ' (' . $k['firma_name'] . ')' : '');
        }
        asort($liste, SORT_NATURAL | SORT_FLAG_CASE);
        return $liste;
    }

    /** Für die Auswahl eines Ansprechpartners: alle Personen mit id, Name, Firma und Rolle. */
    public function personen(bool $nurKunden = false, int $behalten = 0): array
    {
        $liste = [];
        foreach ($this->kunden('person', $nurKunden, $behalten) as $k) {
            $liste[] = ['id' => (int)$k['id'], 'name' => self::name($k), 'firma_id' => $k['firma_id'] !== null ? (int)$k['firma_id'] : null,
                'rolle' => self::rolleName($k), 'position' => (string)$k['position']];
        }
        usort($liste, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return $liste;
    }

    private function kunden(string $typ, bool $nurKunden, int $behalten): array
    {
        return array_filter($this->liste('', $typ, '', 5000), fn($k) => !$nurKunden || $k['kunde'] || (int)$k['id'] === $behalten);
    }

    public function personenDerFirma(int $firmaId): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM kbs_kontakte WHERE org_id = ? AND firma_id = ? AND typ = 'person'");
        $stmt->execute([$this->orgId, $firmaId]);
        return Tresor::sortieren($stmt->fetchAll(), fn($k) => $k['nachname'] . ' ' . $k['vorname']);
    }

    /** Prüft die Eingaben eines Kontakts (ohne Datenbank, ohne Firmenzuordnung); wirft EingabeFehler. Gibt Art und bereinigte Felder zurück. */
    public function pruefen(array $d): array
    {
        $typ = (string)($d['typ'] ?? 'person');
        if (!in_array($typ, ['person', 'firma'], true)) {
            throw new EingabeFehler('Unbekannte Kontaktart.');
        }
        $w = [];
        foreach (self::FELDER as $feld => $max) {
            $wert = trim((string)($d[$feld] ?? ''));
            if (mb_strlen($wert) > $max) {
                throw new EingabeFehler("Das Feld „{$feld}“ ist zu lang (höchstens {$max} Zeichen).");
            }
            $w[$feld] = $wert;
        }
        if ($typ === 'person' && $w['nachname'] === '') {
            throw new EingabeFehler('Bitte einen Nachnamen angeben.');
        }
        if ($typ === 'firma' && $w['firmenname'] === '') {
            throw new EingabeFehler('Bitte den Firmennamen angeben.');
        }
        if (!in_array($w['anrede'], self::ANREDEN, true)) {
            $w['anrede'] = '';
        }
        if ($w['email'] !== '' && !filter_var($w['email'], FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Die E-Mail-Adresse ist ungültig.');
        }
        if ($w['rechnungsmail'] !== '' && !filter_var($w['rechnungsmail'], FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Die Rechnungsmail ist keine gültige E-Mail-Adresse.');
        }
        if ($w['website'] !== '' && !preg_match('#^https?://#i', $w['website'])) {
            $w['website'] = 'https://' . $w['website'];
        }
        return [$typ, $w];
    }

    /** „Letzter Auftrag am“ (JJJJ-MM-TT, leer = keines); nicht in der Zukunft. */
    public static function auftragsdatum(string $wert): ?string
    {
        $datum = datumEingabe($wert, 'Datum des letzten Auftrags');
        if ($datum !== null && $datum > date('Y-m-d')) {
            throw new EingabeFehler('Das Datum des letzten Auftrags darf nicht in der Zukunft liegen.');
        }
        return $datum;
    }

    /** Datum nachtragen, ohne andere Angaben anzufassen; ein jüngeres bleibt stehen. */
    public function auftragVermerken(int $id, string $datum): bool
    {
        $stmt = $this->pdo->prepare('UPDATE kbs_kontakte SET letzter_auftrag_am = ? WHERE id = ? AND org_id = ? AND (letzter_auftrag_am IS NULL OR letzter_auftrag_am < ?)');
        $datum = self::auftragsdatum($datum);
        $stmt->execute([$datum, $id, $this->orgId, $datum]);
        return $stmt->rowCount() > 0;
    }

    public function speichern(?int $id, array $d): int
    {
        [$typ, $w] = $this->pruefen($d);
        // Personen einer Firma haben keine eigene Anschrift und Website – beides kommt aus der Firma.
        if ($typ === 'person' && !empty($d['firma_id'])) {
            foreach (self::VON_FIRMA as $feld) {
                $w[$feld] = '';
            }
        } elseif ($w['land'] === '') {
            $w['land'] = 'Deutschland';
        }
        $firmaId = $firma = null;
        if ($typ === 'person' && !empty($d['firma_id'])) {
            $firma = $this->nachId((int)$d['firma_id']);
            if ($firma === null || $firma['typ'] !== 'firma') {
                throw new EingabeFehler('Die gewählte Firma gibt es nicht.');
            }
            $firmaId = (int)$firma['id'];
        }
        $rolle = $typ === 'firma' ? '' : (string)($d['kontakt_rolle'] ?? '');
        if ($rolle !== '' && !isset(self::ROLLEN[$rolle])) {
            throw new EingabeFehler('Unbekannte Rolle.');
        }
        $w['typ'] = $typ;
        $w['firma_id'] = $firmaId;
        $w['kontakt_rolle'] = $rolle;
        // Die Rechnungsmail gehört zur Firma oder zum Rechnungskontakt: sonst bliebe eine unsichtbare Adresse wirksam
        if ($typ === 'person' && $rolle !== 'rechnungskontakt') {
            $w['rechnungsmail'] = '';
        }
        $w['kunde'] = !empty($d['kunde']) ? 1 : 0;
        $w['lieferant'] = !empty($d['lieferant']) ? 1 : 0;
        $w['partner'] = !empty($d['partner']) ? 1 : 0;
        if ($firma !== null) {
            foreach (self::BEZIEHUNGEN as $feld) {
                $w[$feld] = (int)$firma[$feld];
            }
        }
        $w['notiz'] = mb_substr(trim((string)($d['notiz'] ?? '')), 0, 5000);
        // Nur setzen, wenn das Formular das Feld kennt – andere Wege (Kontakte, Import) lassen den Wert stehen
        if (array_key_exists('kontaktperson', $d)) {
            $w['kontaktperson'] = mb_substr(trim((string)$d['kontaktperson']), 0, 100);
        }
        // E-Rechnung: ebenfalls nur, wenn der Schlüssel da ist (ein Formular übergibt das Häkchen deshalb als 0 oder 1)
        if (array_key_exists('erechnung', $d)) {
            $w['erechnung'] = !empty($d['erechnung']) ? 1 : 0;
        }
        if (array_key_exists('iban', $d)) {
            $w['iban'] = Eingangsrechnungen::ibanBereinigen((string)$d['iban']);
        }
        if (array_key_exists('leitweg_id', $d)) {
            $w['leitweg_id'] = mb_substr(trim((string)$d['leitweg_id']), 0, 46);
        }
        if (array_key_exists('letzter_auftrag_am', $d)) {
            $w['letzter_auftrag_am'] = self::auftragsdatum((string)$d['letzter_auftrag_am']);
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_kontakte', $w);
        $alt = $id === null ? null : ($this->nachId($id) ?? throw new EingabeFehler('Kontakt nicht gefunden.'));
        // Lieferantennummer „LI-0001-2026“: einmal beim ersten Mal als Lieferant, je Organisation und Jahr aufsteigend.
        // Von Hand ändern lässt sie sich nur über Lieferanten::bearbeiten(); solche Nummern überspringt die Automatik.
        if ($w['lieferant'] === 1 && $firmaId === null && (int)($alt['lieferant'] ?? 0) === 0 && (string)($alt['lieferantennummer'] ?? '') === '') {
            $jahr = (int)date('Y');
            do {
                $w['lieferantennummer'] = sprintf('LI-%04d-%d', Zaehler::naechste($this->pdo, $this->orgId, 'lieferant', $jahr), $jahr);
            } while ($this->nummerVergeben($w['lieferantennummer']));
        }

        if ($id === null) {
            $spalten = array_keys($w);
            $this->pdo->prepare('INSERT INTO kbs_kontakte (org_id, ' . implode(', ', $spalten) . ') VALUES (?, ' . implode(', ', array_fill(0, count($spalten), '?')) . ')')
                ->execute([$this->orgId, ...array_values($w)]);
            return (int)$this->pdo->lastInsertId();
        }
        if ($firmaId === $id) {
            throw new EingabeFehler('Ein Kontakt kann nicht zu sich selbst gehören.');
        }
        $setze = implode(', ', array_map(fn($s) => "$s = ?", array_keys($w)));
        $this->pdo->prepare("UPDATE kbs_kontakte SET $setze WHERE id = ? AND org_id = ?")->execute([...array_values($w), $id, $this->orgId]);
        if ($typ === 'firma') {
            $this->pdo->prepare("UPDATE kbs_kontakte SET kunde = ?, lieferant = ?, partner = ? WHERE org_id = ? AND firma_id = ? AND typ = 'person'")
                ->execute([$w['kunde'], $w['lieferant'], $w['partner'], $this->orgId, $id]);
        }
        return $id;
    }

    /** Trägt schon ein anderer Kontakt der Organisation diese Lieferantennummer? */
    public function nummerVergeben(string $nummer, int $ausser = 0): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM kbs_kontakte WHERE org_id = ? AND lieferantennummer = ? AND id <> ?');
        $stmt->execute([$this->orgId, $nummer, $ausser]);
        return (bool)$stmt->fetchColumn();
    }

    public function loeschen(int $id): void
    {
        $kontakt = $this->nachId($id) ?? throw new EingabeFehler('Kontakt nicht gefunden.');
        // Vor jeder Änderung: Das Löschen nähme die Rechnungen mit, zu denen noch Geld unterwegs sein kann
        $offen = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_einkauf_ueberweisungen u JOIN kbs_einkauf_eingangsrechnungen r ON r.id = u.rechnung_id AND r.org_id = u.org_id
            WHERE r.kontakt_id = ? AND u.org_id = ? AND u.status <> 'verworfen'");
        $offen->execute([$id, $this->orgId]);
        if ((int)$offen->fetchColumn() > 0) {
            throw new EingabeFehler('Zu einer Rechnung dieses Lieferanten gibt es eine Überweisung. Er lässt sich nicht löschen.');
        }
        KontaktFoto::entfernen($this->pdo, $this->orgId, $id); // Foto-Datei mit löschen
        // Seine Verträge löscht die Datenbank mit; im Archiv wird das erst nach gelungenem Löschen vermerkt
        $vertraege = $this->pdo->prepare('SELECT id FROM kbs_einkauf_vertraege WHERE kontakt_id = ? AND org_id = ?');
        $vertraege->execute([$id, $this->orgId]);
        $vertraege = $vertraege->fetchAll(PDO::FETCH_COLUMN);
        $this->pdo->prepare('DELETE FROM kbs_kontakte WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        (new Werbestatus($this->pdo, $this->orgId))->kontaktGeloescht($kontakt);
        foreach ($vertraege as $vertragId) {
            Archiv::quelleEntferntFallsAktiv($this->pdo, $this->orgId, 'vertrag', (int)$vertragId, null, 'Lieferant gelöscht');
        }
    }

    public function anzahl(string $rolle = ''): array
    {
        $stmt = $this->pdo->prepare('SELECT typ, COUNT(*) AS n FROM kbs_kontakte k WHERE org_id = ?' . self::rollenFilter($rolle) . ' GROUP BY typ');
        $stmt->execute([$this->orgId]);
        $a = ['person' => 0, 'firma' => 0];
        foreach ($stmt->fetchAll() as $z) {
            $a[$z['typ']] = (int)$z['n'];
        }
        return $a;
    }
}
