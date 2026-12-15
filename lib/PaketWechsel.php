<?php
declare(strict_types=1);

/**
 * Vorgemerkte Wechsel der Zahlungsweise (Plattform-Abrechnung): monatlich → jährlich gilt ab dem nächsten 1. (neue
 * Laufzeit), jährlich → monatlich ab dem Folgetag des Laufzeitendes. Das Paket ergibt sich aus der Rechtsform und wird
 * nicht vorgemerkt.
 *
 * Vorgemerkt wird in kbs_organisationen: zahlungsweise_neu ab zahlungsweise_ab. stand() sagt, was an einem Tag gilt;
 * anwenden() (täglicher Lauf) überträgt fällige Vormerkungen in die Spalten. Mit einer Kündigung verfällt ein
 * vorgemerkter Wechsel endgültig (Kuendigung::anlegen() leert ihn).
 * Daten sind Zeichenketten „JJJJ-MM-TT“.
 */
final class PaketWechsel
{
    /** Ein Tag nach allen Vormerkungen: stand($org, SPAETER) ist der geplante Stand. */
    public const SPAETER = '9999-12-31';

    /**
     * Die Organisationszeile mit den am $tag geltenden zahlungsweise, laufzeit_beginn und abrechnung_ab (angewendete
     * Vormerkungen sind darin geleert). $gekuendigt: Die Organisation hat eine offene Kündigung – dann bleibt ein
     * vorgemerkter Wechsel der Zahlungsweise unberücksichtigt.
     */
    public static function stand(array $org, string $tag, bool $gekuendigt = false): array
    {
        $zwAb = (string)($org['zahlungsweise_ab'] ?? '');
        $zwNeu = (string)($org['zahlungsweise_neu'] ?? '');
        if (!$gekuendigt && $zwAb !== '' && $tag >= $zwAb && isset(Apps::ZAHLUNGSWEISEN[$zwNeu])) {
            $org['zahlungsweise'] = $zwNeu;
            if ($zwNeu === 'jaehrlich') {
                $org['laufzeit_beginn'] = $zwAb;
            }
            $org['abrechnung_ab'] = max((string)($org['abrechnung_ab'] ?? ''), $zwAb);
            $org['zahlungsweise_neu'] = $org['zahlungsweise_ab'] = null;
        }
        return $org;
    }

    /** Der geplante Stand nach allen Vormerkungen (für Formulare und den Vergleich „unverändert“). */
    public static function geplant(array $org): array
    {
        return self::stand($org, self::SPAETER);
    }

    /**
     * Läuft der Vertrag am $heute (freigeschaltet oder gesperrt, nicht im Testzeitraum, Vertragsbeginn erreicht)?
     * Sonst gilt jede Änderung sofort.
     */
    public static function laufend(array $org, string $heute): bool
    {
        return in_array($org['freigabe_status'] ?? '', ['freigegeben', 'gesperrt'], true) && !Apps::imTestmodus($org)
            && Kuendigung::beginn($org) !== '' && Kuendigung::beginn($org) <= $heute;
    }

    /**
     * Ab wann ein heute vorgenommener Wechsel der Zahlungsweise gilt: monatlich der nächste 1.
     * (am 1. der des Folgemonats, der laufende Monat ist schon berechnet), jährlich der Folgetag des Laufzeitendes.
     */
    public static function ende(array $org, string $heute): string
    {
        $st = self::stand($org, $heute);
        if (Apps::zahlungsweise($st['zahlungsweise'] ?? null) !== 'jaehrlich') {
            return AbrechnungPlan::naechsterErster($heute);
        }
        $anker = (string)($st['laufzeit_beginn'] ?? '') ?: Kuendigung::beginn($org);
        return (new DateTimeImmutable(AbrechnungPlan::laufzeit($anker, $heute)['bis']))->modify('+1 day')->format('Y-m-d');
    }

    /**
     * Neue Zahlungsweise der Organisation. Plant zuerst die heute fälligen Zeiträume mit dem alten Stand
     * (PlattformAbrechnung::planen()), wendet fällige Vormerkungen an und merkt den Wechsel zum Ende vor (ende());
     * entspricht die Wahl dem jetzigen Stand, entfällt die Vormerkung. Vor dem Vertragsbeginn (wartend, Testzeitraum)
     * gilt alles sofort. Läuft schon eine Transaktion (Aufrufer mit gesperrter Organisation), arbeitet aendern() darin,
     * sonst in einer eigenen. Prüft keine Kündigung und lehnt eine unveränderte Wahl nicht ab (Sache des Aufrufers).
     *
     * @return array{zahlungsweiseAb:?string, sofort:bool, entfaellt:bool} zahlungsweiseAb = Tag des Wechsels,
     *         sofort = der Vertrag läuft noch nicht, entfaellt = die bestehende Vormerkung ist zurückgenommen
     */
    public static function aendern(PDO $pdo, int $orgId, string $zahlungsweise, ?string $heute = null): array
    {
        $zahlungsweise = Apps::zahlungsweise($zahlungsweise);
        $heute ??= date('Y-m-d');
        $eigene = !$pdo->inTransaction();
        if ($eigene) {
            $pdo->beginTransaction();
        }
        try {
            $erg = self::aendernGesperrt($pdo, $orgId, $zahlungsweise, $heute);
            if ($eigene) {
                $pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($eigene && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
        return $erg;
    }

    private static function aendernGesperrt(PDO $pdo, int $orgId, string $zahlungsweise, string $heute): array
    {
        $kuendigungen = new Kuendigung($pdo);
        $org = $kuendigungen->orgSperren($orgId);
        if (!self::laufend($org, $heute)) {
            Apps::zahlungsweiseSpeichern($pdo, $orgId, $zahlungsweise);
            self::vormerken($pdo, $orgId, null, null);
            return ['zahlungsweiseAb' => null, 'sofort' => true, 'entfaellt' => false];
        }
        (new PlattformAbrechnung($pdo))->planen($orgId, $heute); // heute fällige Zeiträume behalten den alten Stand
        if (self::anwendenFuer($pdo, $org, $heute)) {
            $org = $kuendigungen->orgSperren($orgId);
        }
        $vorgemerkt = (string)($org['zahlungsweise_ab'] ?? '') !== '';
        $ab = $zahlungsweise === Apps::zahlungsweise($org['zahlungsweise'] ?? null) ? null : self::ende($org, $heute);
        self::vormerken($pdo, $orgId, $ab === null ? null : $zahlungsweise, $ab);
        return ['zahlungsweiseAb' => $ab, 'sofort' => false, 'entfaellt' => $vorgemerkt && $ab === null];
    }

    private static function vormerken(PDO $pdo, int $orgId, ?string $zahlungsweise, ?string $ab): void
    {
        $pdo->prepare('UPDATE kbs_organisationen SET zahlungsweise_neu = ?, zahlungsweise_ab = ? WHERE id = ?')->execute([$zahlungsweise, $ab, $orgId]);
    }

    /**
     * Täglicher Lauf (vor der Abrechnung): überträgt alle bis $heute fälligen Vormerkungen in die Spalten der
     * Organisationen; bei offener Kündigung verfällt ein Wechsel der Zahlungsweise. Je Organisation eine Transaktion;
     * ein Fehler bei einer hält die anderen nicht auf (protokolliert). Gibt die Zahl der geänderten Organisationen zurück.
     */
    public static function anwenden(PDO $pdo, ?string $heute = null): int
    {
        $heute ??= date('Y-m-d');
        $stmt = $pdo->prepare('SELECT id FROM kbs_organisationen WHERE zahlungsweise_ab <= ? ORDER BY id');
        $stmt->execute([$heute]);
        $anzahl = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $pdo->beginTransaction();
            try {
                $org = (new Kuendigung($pdo))->orgSperren((int)$id);
                $anzahl += self::anwendenFuer($pdo, $org, $heute) ? 1 : 0;
                $pdo->commit();
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                KundeWerden::protokoll('Vorgemerkten Wechsel von Organisation ' . $id . ' nicht angewendet: ' . $ex->getMessage());
            }
        }
        return $anzahl;
    }

    /** Wendet die fälligen Vormerkungen einer (gesperrten) Organisation an; true = etwas geändert. */
    private static function anwendenFuer(PDO $pdo, array $org, string $heute): bool
    {
        $id = (int)$org['id'];
        $geaendert = false;
        $zwAb = (string)($org['zahlungsweise_ab'] ?? '');
        if ($zwAb !== '' && $zwAb <= $heute) {
            if ((new Kuendigung($pdo))->laufende($id) === null) {
                $st = self::stand($org, $heute);
                $pdo->prepare('UPDATE kbs_organisationen SET zahlungsweise = ?, laufzeit_beginn = ?, abrechnung_ab = ? WHERE id = ?')
                    ->execute([Apps::zahlungsweise($st['zahlungsweise'] ?? null), $st['laufzeit_beginn'] ?: null, $st['abrechnung_ab'] ?: null, $id]);
            }
            $pdo->prepare('UPDATE kbs_organisationen SET zahlungsweise_neu = NULL, zahlungsweise_ab = NULL WHERE id = ?')->execute([$id]);
            $geaendert = true;
        }
        return $geaendert;
    }
}
