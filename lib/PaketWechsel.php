<?php
declare(strict_types=1);

/**
 * Vorgemerkte Wechsel von Paketen und Zahlungsweise (Plattform-Abrechnung). Dazugebuchtes gilt sofort (Jahreskunden
 * bekommen eine anteilige Zusatzrechnung, PlattformAbrechnung::zusatzPlanen()); Abbestelltes bleibt bis zum Ende des
 * Zeitraums nutzbar (monatlich bis zum Monatsende, jährlich bis zum Laufzeitende) und fällt dann weg. Ein Wechsel der
 * Zahlungsweise gilt monatlich → jährlich ab dem nächsten 1. (neue Laufzeit), jährlich → monatlich ab dem Folgetag des
 * Laufzeitendes. Ein Wechsel von oder zur Vereinsverwaltung gilt als Ganzes erst zum Ende, ohne Zusatzrechnung.
 *
 * Vorgemerkt wird in kbs_organisationen: paket_neu/apps_aus_neu ab pakete_ab, zahlungsweise_neu ab zahlungsweise_ab.
 * stand() sagt, was an einem Tag gilt; anwenden() (täglicher Lauf) überträgt fällige Vormerkungen in die Spalten.
 * Mit einer Kündigung verfällt ein vorgemerkter Wechsel der Zahlungsweise endgültig (Kuendigung::anlegen() leert ihn),
 * vorgemerkte Abbestellungen gelten weiter.
 * Daten sind Zeichenketten „JJJJ-MM-TT“.
 */
final class PaketWechsel
{
    /** Ein Tag nach allen Vormerkungen: stand($org, SPAETER) ist der geplante Stand. */
    public const SPAETER = '9999-12-31';

    /**
     * Die Organisationszeile mit den am $tag geltenden paket, apps_aus, zahlungsweise, laufzeit_beginn und abrechnung_ab
     * (angewendete Vormerkungen sind darin geleert). $gekuendigt: Die Organisation hat eine offene Kündigung – dann
     * bleibt ein vorgemerkter Wechsel der Zahlungsweise unberücksichtigt.
     */
    public static function stand(array $org, string $tag, bool $gekuendigt = false): array
    {
        $ab = (string)($org['pakete_ab'] ?? '');
        if ($ab !== '' && $tag >= $ab) {
            $org['paket'] = $org['paket_neu'] ?? null;
            $org['apps_aus'] = (string)($org['apps_aus_neu'] ?? '');
            $org['paket_neu'] = $org['apps_aus_neu'] = $org['pakete_ab'] = null;
        }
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
     * Ab wann eine heute vorgenommene Abbestellung bzw. ein Wechsel der Zahlungsweise gilt: monatlich der nächste 1.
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
     * Neue Auswahl (Pakete, Zusatz, Zahlungsweise) der Organisation. Plant zuerst die heute fälligen Zeiträume mit dem
     * alten Stand (PlattformAbrechnung::planen()) und wendet fällige Vormerkungen an. Dazugebuchtes gilt sofort
     * (paket/apps_aus = bisher ∪ neu), Abbestelltes und ein Wechsel der Zahlungsweise werden zum Ende vorgemerkt (ende());
     * entspricht die Auswahl dem jetzigen Stand, entfällt die Vormerkung. Ist die Vereinigung keine gültige Auswahl
     * (Wechsel von oder zur Vereinsverwaltung), wird der ganze Wechsel vorgemerkt. Jahreskunden bekommen für Neues eine
     * Zusatzrechnung (PlattformAbrechnung::zusatzPlanen()). Vor dem Vertragsbeginn (wartend, Testzeitraum) gilt alles sofort.
     *
     * Läuft schon eine Transaktion (Aufrufer mit gesperrter Organisation), arbeitet aendern() darin und legt die
     * Zusatzzeilen nur an – der Aufrufer ruft nach dem Commit PlattformAbrechnung::nachholen() auf. Sonst eigene
     * Transaktion, danach nachholen(). Prüft keine Kündigung und lehnt eine unveränderte Auswahl nicht ab (Sache des Aufrufers).
     *
     * @return array{ab:?string, zahlungsweiseAb:?string, neu:list<string>, sofort:bool, entfaellt:bool, zurueck:list<string>,
     *         zahlungsweiseEntfaellt:bool} zurueck = Bezeichnungen der Positionen, deren Vormerkung zurückgenommen ist,
     *         zahlungsweiseEntfaellt = der vorgemerkte Wechsel der Zahlungsweise ist zurückgenommen, ab = Tag der
     *         vorgemerkten Abbestellung, zahlungsweiseAb = Tag des Wechsels der Zahlungsweise, neu = Preis-Schlüssel, die
     *         sofort dazukommen, sofort = der Vertrag läuft noch nicht, alles gilt gleich, entfaellt = eine bestehende
     *         Vormerkung ist ersatzlos zurückgenommen
     * @throws EingabeFehler bei ungültiger Auswahl (dann ändert sich nichts)
     */
    public static function aendern(PDO $pdo, int $orgId, array $pakete, array $zusatz, string $zahlungsweise, ?string $heute = null): array
    {
        [$pakete, $zusatz] = Apps::auswahlPruefen($pakete, $zusatz);
        $zahlungsweise = Apps::zahlungsweise($zahlungsweise);
        $heute ??= date('Y-m-d');
        $eigene = !$pdo->inTransaction();
        if ($eigene) {
            $pdo->beginTransaction();
        }
        try {
            $erg = self::aendernGesperrt($pdo, $orgId, $pakete, $zusatz, $zahlungsweise, $heute);
            if ($eigene) {
                $pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($eigene && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
        if ($eigene && $erg['neu'] !== []) {
            PlattformAbrechnung::nachholen($pdo, $orgId, $heute);
        }
        return $erg;
    }

    private static function aendernGesperrt(PDO $pdo, int $orgId, array $pakete, array $zusatz, string $zahlungsweise, string $heute): array
    {
        $kuendigungen = new Kuendigung($pdo);
        $org = $kuendigungen->orgSperren($orgId);
        $leer = ['ab' => null, 'zahlungsweiseAb' => null, 'neu' => [], 'sofort' => true, 'entfaellt' => false, 'zurueck' => [], 'zahlungsweiseEntfaellt' => false];
        if (!self::laufend($org, $heute)) {
            Apps::paketeSpeichern($pdo, $orgId, $pakete, $zusatz);
            Apps::zahlungsweiseSpeichern($pdo, $orgId, $zahlungsweise);
            self::vormerken($pdo, $orgId, null, null, null);
            return $leer;
        }
        $abrechnung = new PlattformAbrechnung($pdo);
        $abrechnung->planen($orgId, $heute); // heute fällige Zeiträume behalten den alten Stand
        if (self::anwendenFuer($pdo, $org, $heute)) {
            $org = $kuendigungen->orgSperren($orgId);
        }
        $ende = self::ende($org, $heute);
        $vorgemerkt = (string)($org['pakete_ab'] ?? '') !== '' || (string)($org['zahlungsweise_ab'] ?? '') !== '';
        $zahlungsweiseVorgemerkt = (string)($org['zahlungsweise_ab'] ?? '') !== '';
        $altPakete = Apps::pakete($org['paket'] ?? null);
        $altZusatz = Apps::gebuchterZusatz($org);

        // Dazu sofort: bisher ∪ neu, sofern das eine gültige Auswahl ist
        try {
            [$vPakete, $vZusatz] = Apps::auswahlPruefen(array_merge($altPakete, $pakete), array_merge($altZusatz, $zusatz));
        } catch (EingabeFehler) {
            [$vPakete, $vZusatz] = [$altPakete, $altZusatz];
        }
        $neu = array_values(array_diff(array_column(Apps::kosten([], $vPakete, $vZusatz)['apps'], 0), array_column(Apps::kosten([], $altPakete, $altZusatz)['apps'], 0)));
        if ($neu !== []) {
            Apps::paketeSpeichern($pdo, $orgId, $vPakete, $vZusatz);
        }
        $ab = null;
        if (self::gleich($pakete, $zusatz, $vPakete, $vZusatz)) {
            self::vormerken($pdo, $orgId, null, null, null);
        } else {
            $ab = $ende;
            self::vormerken($pdo, $orgId, implode(',', $pakete), Apps::wertAusAngehakt(Apps::appsDerPakete($pakete, $zusatz)), $ab);
        }

        $zahlungsweiseAb = $zahlungsweise === Apps::zahlungsweise($org['zahlungsweise'] ?? null) ? null : $ende;
        $pdo->prepare('UPDATE kbs_organisationen SET zahlungsweise_neu = ?, zahlungsweise_ab = ? WHERE id = ?')
            ->execute([$zahlungsweiseAb === null ? null : $zahlungsweise, $zahlungsweiseAb, $orgId]);

        if ($neu !== []) {
            $abrechnung->zusatzPlanen($orgId, $neu, $heute); // in der Transaktion nur angelegt, ausgeführt von nachholen()
        }
        // Zurückgenommene Vormerkungen: Abbestelltes, das wieder gewählt ist, und künftig Neues, das nicht mehr gewählt ist
        $namen = static fn(array $p, array $z): array => array_column(Apps::kosten([], $p, $z)['apps'], 1, 0);
        $jetzt = $namen($altPakete, $altZusatz);
        $zurueck = [];
        if ((string)($org['pakete_ab'] ?? '') !== '') {
            $geplant = self::geplant($org);
            $vorher = $namen(Apps::pakete($geplant['paket'] ?? null), Apps::gebuchterZusatz($geplant));
            $ziel = $namen($pakete, $zusatz);
            $zurueck = array_values(array_intersect_key(array_diff_key($jetzt, $vorher), $ziel)
                + array_diff_key($vorher, $jetzt, $ziel, $namen($vPakete, $vZusatz)));
        }
        return ['ab' => $ab, 'zahlungsweiseAb' => $zahlungsweiseAb, 'neu' => $neu, 'sofort' => false,
            'entfaellt' => $vorgemerkt && $ab === null && $zahlungsweiseAb === null, 'zurueck' => $zurueck,
            'zahlungsweiseEntfaellt' => $zahlungsweiseVorgemerkt && $zahlungsweiseAb === null];
    }

    /** Gleiche Pakete und gleicher Zusatz (Reihenfolge egal)? */
    private static function gleich(array $pakete, array $zusatz, array $pakete2, array $zusatz2): bool
    {
        $sortiert = static function (array $l): array {
            $l = array_values(array_unique(array_map('strval', $l)));
            sort($l);
            return $l;
        };
        return $sortiert($pakete) === $sortiert($pakete2) && $sortiert($zusatz) === $sortiert($zusatz2);
    }

    private static function vormerken(PDO $pdo, int $orgId, ?string $paket, ?string $appsAus, ?string $ab): void
    {
        $pdo->prepare('UPDATE kbs_organisationen SET paket_neu = ?, apps_aus_neu = ?, pakete_ab = ? WHERE id = ?')->execute([$paket, $appsAus, $ab, $orgId]);
    }

    /**
     * Täglicher Lauf (vor der Abrechnung): überträgt alle bis $heute fälligen Vormerkungen in die Spalten der
     * Organisationen; bei offener Kündigung verfällt ein Wechsel der Zahlungsweise. Je Organisation eine Transaktion;
     * ein Fehler bei einer hält die anderen nicht auf (protokolliert). Gibt die Zahl der geänderten Organisationen zurück.
     */
    public static function anwenden(PDO $pdo, ?string $heute = null): int
    {
        $heute ??= date('Y-m-d');
        $stmt = $pdo->prepare('SELECT id FROM kbs_organisationen WHERE pakete_ab <= ? OR zahlungsweise_ab <= ? ORDER BY id');
        $stmt->execute([$heute, $heute]);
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
        $ab = (string)($org['pakete_ab'] ?? '');
        if ($ab !== '' && $ab <= $heute) {
            $ziel = ['paket' => $org['paket_neu'] ?? null, 'apps_aus' => (string)($org['apps_aus_neu'] ?? '')];
            if (Apps::pakete($ziel['paket']) !== []) {
                Apps::paketeSpeichern($pdo, $id, Apps::pakete($ziel['paket']), Apps::gebuchterZusatz($ziel));
            }
            self::vormerken($pdo, $id, null, null, null);
            $geaendert = true;
        }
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
