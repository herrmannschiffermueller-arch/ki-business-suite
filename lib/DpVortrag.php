<?php
declare(strict_types=1);

/**
 * Anfangsbestände der Doppelten Buchführung: überträgt die Endbestände eines Geschäftsjahres gegen Konto 9000 ins
 * Folgejahr, auch vorläufig, solange das alte Jahr noch offen ist.
 *
 * Gerechnet wird ohne eigenen Merker: Soll-Vortrag (Endbestände des alten Jahres) minus Ist-Vortrag (alle Buchungen des
 * Folgejahres, die Konto 9000 berühren, samt Stornos). Gebucht wird nur der Unterschied. Deshalb ist Wiederholen
 * gefahrlos, und von Hand gebuchte Eröffnungen zählen mit.
 *
 * Das Jahresergebnis wird nur im Vortrag dem Eigenkapital zugeschlagen, nie im alten Jahr umgebucht – dort würde es
 * GuV und Bilanz verfälschen.
 */
final class DpVortrag
{
    public const KONTO = '9000';

    public function __construct(private PDO $pdo, private array $org)
    {
    }

    private function orgId(): int
    {
        return (int)$this->org['id'];
    }

    /** Wird das Kapital je Inhaber geführt (Einzelunternehmen, Personengesellschaft)? Dann gehen die Privatkonten darin auf. */
    public function mitPrivatkonten(): bool
    {
        return in_array((string)($this->org['rechtsform'] ?? ''), ['Einzelunternehmen', 'Freiberufler', 'GbR', 'OHG', 'KG', 'GmbH & Co. KG', 'PartG'], true);
    }

    /** Mehrere Gesellschafter: Die Aufteilung auf einzelne Kapitalkonten bleibt Handarbeit. */
    public function mehrereGesellschafter(): bool
    {
        return in_array((string)($this->org['rechtsform'] ?? ''), ['GbR', 'OHG', 'KG', 'GmbH & Co. KG', 'PartG'], true);
    }

    /** Konto für das Jahresergebnis: das am Jahr gewählte, sonst nach Rechtsform und Vorzeichen. */
    public function ergebnisKonto(array $jahr, int $ergebnis): string
    {
        if (($jahr['ergebnis_konto'] ?? null) !== null) {
            return (string)$jahr['ergebnis_konto'];
        }
        $zweck = $this->mitPrivatkonten() ? 'kapital' : ($ergebnis >= 0 ? 'gewinnvortrag' : 'verlustvortrag');
        return Kontenrahmen::konto(Kontenrahmen::vonOrg($this->org), $zweck);
    }

    /** Wählbare Konten für das Jahresergebnis (Eigenkapital ohne Privatkonten). */
    public function eigenkapitalKonten(): array
    {
        return array_values(array_filter((new DpKonten($this->pdo, $this->orgId()))->liste('', true),
            fn($k) => $k['art'] === 'passiv' && $this->imEigenkapital((string)$k['nummer']) && !$this->istPrivat((string)$k['nummer'])));
    }

    /** Merkt das Konto für das Jahresergebnis; leer = nach Rechtsform. */
    public function setzeErgebnisKonto(array $jahr, string $nummer): void
    {
        $nummer = trim($nummer);
        if ($nummer !== '' && !in_array($nummer, array_column($this->eigenkapitalKonten(), 'nummer'), true)) {
            throw new EingabeFehler('Bitte ein aktives Eigenkapitalkonto wählen.');
        }
        if ((int)$jahr['gesperrt'] === 1) {
            throw new EingabeFehler('Das Geschäftsjahr ' . $jahr['jahr'] . ' ist gesperrt.');
        }
        $this->pdo->prepare('UPDATE kbs_dp_jahre SET ergebnis_konto = ? WHERE id = ? AND org_id = ?')->execute([$nummer === '' ? null : $nummer, $jahr['id'], $this->orgId()]);
    }

    private function imEigenkapital(string $nummer): bool
    {
        foreach (Kontenrahmen::passiva(Kontenrahmen::vonOrg($this->org))[0][1] as [$von, $bis]) {
            if (substr($nummer, 0, 4) >= $von && substr($nummer, 0, 4) <= $bis) {
                return true;
            }
        }
        return false;
    }

    private function istPrivat(string $nummer): bool
    {
        [$von, $bis] = Kontenrahmen::privat(Kontenrahmen::vonOrg($this->org));
        return substr($nummer, 0, 4) >= $von && substr($nummer, 0, 4) <= $bis;
    }

    /**
     * Unterschiede zwischen den Endbeständen des Jahres und den schon gebuchten Anfangsbeständen des Folgejahres.
     * Beträge in Cent, Soll positiv. „offen“ enthält nur Konten mit Unterschied.
     * @return array{zeilen:list<array>, offen:int, gebucht:bool, ergebnis:int, ergebnis_konto:string}
     */
    public function stand(array $jahr): array
    {
        $konten = new DpKonten($this->pdo, $this->orgId());
        $soll = [];
        $ergebnis = 0;
        foreach ((new DpAuswertung($this->pdo, $this->orgId()))->susa((int)$jahr['id'])['zeilen'] as $z) {
            if ($z['art'] === 'ertrag' || $z['art'] === 'aufwand') {
                $ergebnis -= $z['saldo'];
            } elseif ($z['art'] !== 'neutral') {
                $soll[$z['nummer']] = $z['saldo'];
            }
        }
        $ziel = $this->ergebnisKonto($jahr, $ergebnis);
        $soll[$ziel] = ($soll[$ziel] ?? 0) - $ergebnis;
        if ($this->mitPrivatkonten()) {
            foreach ($soll as $nummer => $saldo) {
                if ($this->istPrivat((string)$nummer) && (string)$nummer !== $ziel) {
                    $soll[$ziel] += $saldo;
                    $soll[$nummer] = 0;
                }
            }
        }
        $folge = (new DpJahre($this->pdo, $this->orgId()))->nachJahr((int)$jahr['jahr'] + 1);
        [$ist, $gebucht] = $folge === null ? [[], false] : $this->gebucht((int)$folge['id']);

        $zeilen = [];
        $offen = 0;
        $nummern = array_map('strval', array_keys($soll + $ist));
        sort($nummern, SORT_STRING);
        foreach ($nummern as $nummer) {
            $s = $soll[$nummer] ?? 0;
            $i = $ist[$nummer] ?? 0;
            if ($s === 0 && $i === 0) {
                continue;
            }
            $k = $konten->nachNummer($nummer);
            $zeilen[] = ['nummer' => $nummer, 'konto_id' => $k === null ? null : (int)$k['id'], 'bezeichnung' => $k['bezeichnung'] ?? 'Konto fehlt im Kontenplan',
                'soll' => $s, 'ist' => $i, 'differenz' => $s - $i];
            $offen += $s === $i ? 0 : 1;
        }
        return ['zeilen' => $zeilen, 'offen' => $offen, 'gebucht' => $gebucht, 'ergebnis' => $ergebnis, 'ergebnis_konto' => $ziel];
    }

    /** Schon gebuchte Anfangsbestände je Bestandskonto. @return array{0: array<string,int>, 1: bool} */
    private function gebucht(int $jahrId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT k.nummer, k.art, z.soll, z.haben FROM kbs_dp_zeilen z JOIN kbs_dp_buchungen b ON b.id = z.buchung_id JOIN kbs_dp_konten k ON k.id = z.konto_id
             WHERE b.jahr_id = ? AND b.org_id = ? AND EXISTS (SELECT 1 FROM kbs_dp_zeilen v JOIN kbs_dp_konten vk ON vk.id = v.konto_id WHERE v.buchung_id = b.id AND vk.nummer = '" . self::KONTO . "')"
        );
        $stmt->execute([$jahrId, $this->orgId()]);
        $ist = [];
        $zeilen = $stmt->fetchAll();
        foreach ($zeilen as $z) {
            if ($z['art'] === 'aktiv' || $z['art'] === 'passiv') {
                $ist[$z['nummer']] = ($ist[$z['nummer']] ?? 0) + Geld::ausDb($z['soll']) - Geld::ausDb($z['haben']);
            }
        }
        return [$ist, array_filter($ist) !== []];
    }

    /**
     * Bucht die Unterschiede zum 01.01. des Folgejahres (das bei Bedarf angelegt wird). Getrennt nach Soll und Haben, damit
     * jede Buchung eine Zeile auf 9000 hat: Daran erkennen Kassenbuch und liquide Mittel den Anfangsbestand.
     * @return int Anzahl der Konten mit Unterschied
     */
    public function buchen(int $jahrId): int
    {
        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            $jahre = new DpJahre($this->pdo, $this->orgId());
            $jahre->sperren(); // zuerst, damit zwei gleichzeitige Übernahmen nicht beide denselben Unterschied sehen
            $jahr = $jahre->nachId($jahrId) ?? throw new EingabeFehler('Geschäftsjahr nicht gefunden.');
            $neu = (int)$jahr['jahr'] + 1;
            if ($jahre->nachJahr($neu) === null) {
                $jahre->anlegen($neu);
            }
            $stand = $this->stand($jahr);
            if ($stand['offen'] > 0) {
                if ((int)$jahre->nachJahr($neu)['gesperrt'] === 1) {
                    throw new EingabeFehler("Das Geschäftsjahr $neu ist gesperrt, die Anfangsbestände lassen sich nicht ändern.");
                }
                $konto9000 = (new DpKonten($this->pdo, $this->orgId()))->nachNummer(self::KONTO) ?? throw new EingabeFehler('Im Kontenplan fehlt das Konto 9000 (Saldenvorträge).');
                $nachbuchung = $stand['gebucht'] ? ' (Anpassung)' : '';
                foreach (['soll' => 'haben', 'haben' => 'soll'] as $seite => $gegen) {
                    $zeilen = [];
                    foreach ($stand['zeilen'] as $z) {
                        if ($z['differenz'] === 0 || ($z['differenz'] > 0) !== ($seite === 'soll')) {
                            continue;
                        }
                        if ($z['konto_id'] === null) {
                            throw new EingabeFehler('Im Kontenplan fehlt das Konto ' . $z['nummer'] . '. Bitte anlegen oder ein anderes Konto für das Jahresergebnis wählen.');
                        }
                        $zeilen[] = ['konto_id' => $z['konto_id'], $seite => abs($z['differenz']), $gegen => 0];
                    }
                    if ($zeilen !== []) {
                        $zeilen[] = ['konto_id' => (int)$konto9000['id'], $seite => 0, $gegen => array_sum(array_column($zeilen, $seite))];
                        (new DpBuchungen($this->pdo, $this->orgId()))->vortragen("$neu-01-01", 'Anfangsbestände aus ' . $jahr['jahr'] . $nachbuchung, $zeilen);
                    }
                }
            }
            if ($eigene) {
                $this->pdo->commit();
            }
            return $stand['offen'];
        } catch (Throwable $e) {
            if ($eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
