<?php
/** Testhilfen für die Bestandskunden-Vorschläge: Kunden, Rechnungen, Chancen und Projekte ohne Umweg über die Formulare. */
final class BkTest
{
    public Kontakte $kontakte;
    public Werbestatus $status;
    private int $nr = 0;

    public function __construct(public PDO $pdo, public int $org, public int $benutzer)
    {
        $this->kontakte = new Kontakte($pdo, $org);
        $this->status = new Werbestatus($pdo, $org);
        (new Plattform($pdo))->pilotSetzen($org, true);
    }

    /** Firma (Kunde) mit E-Mail aus dem Namen; $extra überschreibt. Mit $einwilligung darf sie angeschrieben werden. */
    public function firma(string $name, array $extra = [], bool $einwilligung = true): int
    {
        $mail = strtolower((string)preg_replace('/[^A-Za-z0-9]/', '', $name)) . '@kunde.test';
        $id = $this->kontakte->speichern(null, $extra + ['typ' => 'firma', 'firmenname' => $name, 'email' => $mail, 'telefon' => '0981 ' . (1000 + ++$this->nr), 'kunde' => 1]);
        if ($einwilligung && ($extra['email'] ?? $mail) !== '') {
            $this->erlauben($id);
        }
        return $id;
    }

    public function person(int $firma, string $name, string $email, bool $einwilligung = false): int
    {
        $id = $this->kontakte->speichern(null, ['typ' => 'person', 'nachname' => $name, 'email' => $email, 'firma_id' => $firma]);
        if ($einwilligung) {
            $this->erlauben($id);
        }
        return $id;
    }

    public function erlauben(int $kontakt, string $kanal = 'mail'): void
    {
        $this->status->setzen($kontakt, $kanal, ['status' => 'einwilligung', 'quelle' => 'Test', 'stand_am' => '2024-01-01', 'nummern' => ['telefon', 'mobil']], $this->benutzer);
    }

    public function rechnung(int $kontakt, string $datum, array $extra = []): int
    {
        $w = $extra + ['status' => 'bezahlt', 'art' => 'rechnung', 'netto' => '100.00', 'bezug_id' => null, 'chance_id' => null, 'faellig_am' => $datum];
        $this->pdo->prepare("INSERT INTO kbs_rechnungen (org_id, kontakt_id, empfaenger, datum, leistungsdatum, faellig_am, status, art, bezug_id, betreff, netto, ust, brutto, chance_id)
            VALUES (?, ?, 'x', ?, '', ?, ?, ?, ?, 'x', ?, '0', ?, ?)")
            ->execute([$this->org, $kontakt, $datum, $w['faellig_am'], $w['status'], $w['art'], $w['bezug_id'], $w['netto'], $w['netto'], $w['chance_id']]);
        return (int)$this->pdo->lastInsertId();
    }

    public function gutschrift(int $kontakt, int $zu, string $netto, string $datum = '2026-11-20', string $status = 'offen'): int
    {
        return $this->rechnung($kontakt, $datum, ['art' => 'gutschrift', 'netto' => $netto, 'bezug_id' => $zu, 'status' => $status]);
    }

    /** Chance; bei „gewonnen“ mit Phasenwechsel am $am. */
    public function chance(int $kontakt, string $phase, ?string $am = null): int
    {
        $this->pdo->prepare("INSERT INTO kbs_crm_chancen (org_id, titel, wert, naechster_schritt, kontakt_id, phase) VALUES (?, 't', '1', '', ?, ?)")->execute([$this->org, $kontakt, $phase]);
        $id = (int)$this->pdo->lastInsertId();
        if ($am !== null) {
            $this->pdo->prepare('INSERT INTO kbs_crm_phasen (org_id, chance_id, von, nach, zeitpunkt) VALUES (?, ?, ?, ?, ?)')->execute([$this->org, $id, 'angebot', $phase, "$am 10:00:00"]);
        }
        return $id;
    }

    public function projekt(int $kontakt, string $status): void
    {
        $this->pdo->prepare("INSERT INTO kbs_projekte (org_id, `name`, budget, stundensatz, kontakt_id, status) VALUES (?, 'P', '0', '0', ?, ?)")->execute([$this->org, $kontakt, $status]);
    }
}
