<?php
declare(strict_types=1);

/**
 * Geführter Jahresabschluss der FIBU für EÜR und Doppelte Buchführung: Prüfliste, Abschließen (Doppik: Anfangsbestände
 * ins Folgejahr, EÜR: Abschreibung festschreiben), Sperre, PDF-Ablage und Wiederöffnen mit Grund.
 *
 * kbs_fibu_abschluesse ist das Protokoll beider Arten, der letzte Eintrag je Jahr gilt. Ein EÜR-Jahr ist genau dann
 * gesperrt, in der Doppik sperrt kbs_dp_jahre.gesperrt (auch Jahre, die vor dieser Funktion gesperrt wurden).
 * Festgeschriebene Abschreibungen (kbs_euer_anlagen_jahre) sind kein Jahresabschluss.
 */
final class Jahresabschluss
{
    public function __construct(private PDO $pdo, private array $org, private int $benutzerId)
    {
    }

    private function orgId(): int
    {
        return (int)$this->org['id'];
    }

    private function doppik(): bool
    {
        return ($this->org['fibu_modus'] ?? '') === 'doppik';
    }

    private function modus(): string
    {
        return $this->doppik() ? 'doppik' : 'euer';
    }

    /** Ist ein EÜR-Jahr abgeschlossen? $festhalten: Aufruf aus einer Buchung, die gegen einen gleichzeitigen Abschluss gesichert ist. */
    public static function euerGesperrt(PDO $pdo, int $orgId, int $jahr, bool $festhalten = false): bool
    {
        $stmt = $pdo->prepare("SELECT aktion FROM kbs_fibu_abschluesse WHERE org_id = ? AND modus = 'euer' AND jahr = ? ORDER BY id DESC LIMIT 1" . ($festhalten ? ' LOCK IN SHARE MODE' : ''));
        $stmt->execute([$orgId, $jahr]);
        return $stmt->fetchColumn() === 'abgeschlossen';
    }

    public static function euerMeldung(int $jahr): string
    {
        return "Das Jahr $jahr ist abgeschlossen und für Buchungen gesperrt. Ein Administrator kann es unter FIBU → Jahresabschluss wieder öffnen.";
    }

    /** Jahre mit Buchführung, neueste zuerst. @return list<int> */
    public function jahre(?string $heute = null): array
    {
        return (new FibuPdf($this->pdo, $this->org))->jahre($heute);
    }

    /**
     * Abgelaufene Jahre, die noch abzuschließen sind, ältestes zuerst. EÜR: nur Jahre mit Buchungen. Jahre, aus denen nur
     * Anlagen des Vorgängerprogramms im Verzeichnis stehen, hat die Suite nicht geführt.
     * @return list<int>
     */
    public function offeneJahre(?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $jahre = $this->jahre($heute);
        if (!$this->doppik()) {
            $stmt = $this->pdo->prepare('SELECT DISTINCT YEAR(datum) FROM kbs_euer_buchungen WHERE org_id = ?');
            $stmt->execute([$this->orgId()]);
            $jahre = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        $jahre = array_filter($jahre, fn($j) => "$j-12-31" < $heute && !$this->istAbgeschlossen($j));
        sort($jahre);
        return $jahre;
    }

    public function istAbgeschlossen(int $jahr): bool
    {
        if (!$this->doppik()) {
            return self::euerGesperrt($this->pdo, $this->orgId(), $jahr);
        }
        return (int)((new DpJahre($this->pdo, $this->orgId()))->nachJahr($jahr)['gesperrt'] ?? 0) === 1;
    }

    /** Einträge eines Jahres, neueste zuerst, mit dem Namen des Benutzers. */
    public function protokoll(int $jahr): array
    {
        $stmt = $this->pdo->prepare('SELECT a.*, b.name AS benutzer FROM kbs_fibu_abschluesse a LEFT JOIN kbs_benutzer b ON b.id = a.benutzer_id
            WHERE a.org_id = ? AND a.modus = ? AND a.jahr = ? ORDER BY a.id DESC');
        $stmt->execute([$this->orgId(), $this->modus(), $jahr]);
        return $stmt->fetchAll();
    }

    // ---------- Prüfliste ----------

    /**
     * Was vor dem Abschluss zu klären ist. stufe: blockiert (verhindert den Abschluss), hinweis (bitte ansehen), ok.
     * @return list<array{stufe:string, titel:string, text:string, link:?array{0:string, 1:array, 2:string}}>
     */
    public function pruefliste(int $jahr, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $ende = "$jahr-12-31";
        $liste = [];
        $punkt = static function (string $stufe, string $titel, string $text = '', ?array $link = null) use (&$liste): void {
            $liste[] = ['stufe' => $stufe, 'titel' => $titel, 'text' => $text, 'link' => $link];
        };

        $heute > $ende ? $punkt('ok', 'Das Jahr ist abgelaufen')
            : $punkt('blockiert', 'Das Jahr läuft noch', 'Abschließen geht ab dem 01.01.' . ($jahr + 1) . '.');

        $offen = array_filter($this->offeneJahre($heute), fn($j) => $j < $jahr);
        $offen === [] ? $punkt('ok', 'Frühere Jahre sind abgeschlossen')
            : $punkt('blockiert', 'Das Jahr ' . min($offen) . ' ist noch offen', 'Jahre werden der Reihe nach abgeschlossen, das älteste zuerst.',
                ['fibu/abschluss.php', ['jahr' => min($offen)], min($offen) . ' öffnen']);

        $faellig = (new Dauerbuchungen($this->pdo, $this->orgId()))->faelligAnzahl(min($heute, $ende));
        $faellig === 0 ? $punkt('ok', 'Alle fälligen Dauerbuchungen sind gebucht')
            : $punkt('blockiert', $faellig === 1 ? 'Eine Dauerbuchung ist noch fällig' : "$faellig Dauerbuchungen sind noch fällig", 'Der Grund steht bei der Dauerbuchung.',
                ['fibu/dauerbuchungen.php', [], 'Dauerbuchungen ansehen']);

        $this->doppik() ? $this->pruefeDoppik($jahr, $punkt) : $this->pruefeEuer($jahr, $punkt);

        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_rechnungen WHERE org_id = ? AND status = 'entwurf' AND datum BETWEEN ? AND ?");
        $stmt->execute([$this->orgId(), "$jahr-01-01", $ende]);
        $n = (int)$stmt->fetchColumn();
        if ($n > 0) {
            $punkt('hinweis', $n === 1 ? "Ein Rechnungsentwurf trägt ein Datum aus $jahr" : "$n Rechnungsentwürfe tragen ein Datum aus $jahr", 'Noch stellen oder mit neuem Datum speichern.',
                ['rechnungen/index.php', [], 'Rechnungen ansehen']);
        }
        $kasse = new Kassenbuch($this->pdo, $this->org);
        foreach ($kasse->kassen() as $id => $name) {
            if ($kasse->lies($jahr, (int)$id)['negativ']) {
                $punkt('hinweis', "Kasse „{$name}“ war im Minus", 'Eine Kasse kann nicht unter null fallen. Meist fehlt eine Einlage oder ein Datum stimmt nicht.',
                    ['fibu/kassenbuch.php', ['jahr' => $jahr, 'kasse' => $id], 'Kassenbuch ansehen']);
            }
        }
        return $liste;
    }

    private function pruefeDoppik(int $jahr, callable $punkt): void
    {
        $jahre = new DpJahre($this->pdo, $this->orgId());
        $j = $jahre->nachJahr($jahr) ?? throw new EingabeFehler("Für das Jahr $jahr gibt es kein Geschäftsjahr.");
        $vorjahr = $jahre->nachJahr($jahr - 1);
        if ($vorjahr !== null) {
            (new DpVortrag($this->pdo, $this->org))->stand($vorjahr)['offen'] === 0 ? $punkt('ok', 'Anfangsbestände stimmen mit ' . ($jahr - 1) . ' überein')
                : $punkt('blockiert', 'Die Anfangsbestände aus ' . ($jahr - 1) . ' fehlen oder sind veraltet', '',
                    ['fibu/abschluss.php', ['jahr' => $jahr - 1], 'Anfangsbestände übernehmen']);
        }
        $differenz = (new DpAuswertung($this->pdo, $this->orgId()))->bilanz((int)$j['id'])['differenz'];
        $differenz === 0 ? $punkt('ok', 'Die Bilanz ist ausgeglichen')
            : $punkt('blockiert', 'Aktiva und Passiva weichen um ' . Geld::format(abs($differenz), true) . ' ab', 'Meist fehlt eine Eröffnungsbuchung gegen Konto 9000.',
                ['fibu/bilanz.php', ['jahr' => $jahr], 'Bilanz ansehen']);

        $afa = count((new Anlagen($this->pdo, $this->orgId()))->vorschau($jahr));
        $afa === 0 ? $punkt('ok', 'Die Abschreibungen sind gebucht')
            : $punkt('blockiert', $afa === 1 ? 'Eine Abschreibung ist noch nicht gebucht' : "$afa Abschreibungen sind noch nicht gebucht", '',
                ['fibu/anlagen.php', ['jahr' => $jahr], 'Abschreibungen buchen']);

        $stmt = $this->pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(brutto_cent), 0) AS summe FROM kbs_einkauf_eingangsrechnungen
            WHERE org_id = ? AND datum BETWEEN ? AND ? AND (status <> 'bezahlt' OR bezahlt_am > ?)");
        $stmt->execute([$this->orgId(), "$jahr-01-01", "$jahr-12-31", "$jahr-12-31"]);
        $er = $stmt->fetch();
        if ((int)$er['n'] > 0) {
            $punkt('hinweis', ((int)$er['n'] === 1 ? 'Eine Eingangsrechnung war' : $er['n'] . ' Eingangsrechnungen waren') . ' am 31.12. unbezahlt (' . Geld::format((int)$er['summe'], true) . ')',
                'Die Suite bucht sie erst bei Zahlung. Damit der Aufwand ins richtige Jahr kommt, zum 31.12. „Aufwand und Vorsteuer an Verbindlichkeiten“ buchen. '
                . 'Die Zahlung dann ohne Buchung nur vermerken und von Hand „Verbindlichkeiten an Bank“ buchen.',
                ['eingangsrechnungen/index.php', [], 'Eingangsrechnungen ansehen']);
        }
        $punkt('hinweis', 'Rückstellungen, Abgrenzungen und Umsatzsteuer', 'Prüft die Suite nicht. Abschlussbuchungen des Steuerberaters vor dem Abschluss zum 31.12. erfassen.',
            ['fibu/dp-buchen.php', [], 'Buchung erfassen']);
    }

    private function pruefeEuer(int $jahr, callable $punkt): void
    {
        $anlagen = new Anlagen($this->pdo, $this->orgId());
        $d = $anlagen->abstimmung($jahr);
        $d === null ? $punkt('ok', 'Anlagenkäufe und Verzeichnis stimmen überein')
            : $punkt('blockiert', 'Anlagenkäufe und Verzeichnis weichen ab', 'Als „' . Fibu::ANLAGE_KATEGORIE . '“ sind ' . Geld::format($d['gebucht'], true)
                . ' netto gebucht, im Verzeichnis stehen ' . Geld::format($d['erfasst'], true) . '.', ['fibu/anlagen.php', ['jahr' => $jahr], 'Anlagen ansehen']);
        $a = (new Euer($this->pdo, $this->orgId()))->auswertung($jahr);
        if (($a['umsatzsteuer'] !== 0 || $a['vorsteuer'] !== 0) && $a['ust_gezahlt'] === 0 && $a['ust_erstattet'] === 0) {
            $punkt('hinweis', 'Keine Umsatzsteuer-Zahlung ans Finanzamt gebucht', 'Falls du gezahlt hast: als „' . Fibu::UST_KATEGORIEN['ausgabe'] . '“ buchen.',
                ['fibu/buchen.php', [], 'Buchung erfassen']);
        }
    }

    // ---------- Abschließen und Wiederöffnen ----------

    public function abschliessen(int $jahr, ?string $heute = null): void
    {
        $this->adminPflicht();
        $this->inTransaktion(function () use ($jahr, $heute): void {
            $this->festhalten();
            if (!in_array($jahr, $this->jahre($heute), true)) {
                throw new EingabeFehler("Für das Jahr $jahr gibt es keine Buchführung.");
            }
            if ($this->istAbgeschlossen($jahr)) {
                throw new EingabeFehler("Das Jahr $jahr ist schon abgeschlossen.");
            }
            $gruende = array_column(array_filter($this->pruefliste($jahr, $heute), fn($p) => $p['stufe'] === 'blockiert'), 'titel');
            if ($gruende !== []) {
                throw new EingabeFehler("Das Jahr $jahr lässt sich noch nicht abschließen: " . implode('. ', $gruende) . '.');
            }
            if ($this->doppik()) {
                $jahre = new DpJahre($this->pdo, $this->orgId());
                $id = (int)$jahre->nachJahr($jahr)['id'];
                (new DpVortrag($this->pdo, $this->org))->buchen($id);
                $jahre->setzeSperre($id, true);
            } else {
                (new Anlagen($this->pdo, $this->orgId()))->festschreiben($jahr, $heute);
            }
            $this->protokollieren($jahr, 'abgeschlossen', '');
        });
    }

    public function oeffnen(int $jahr, string $grund): void
    {
        $this->adminPflicht();
        $grund = trim($grund);
        if ($grund === '' || mb_strlen($grund) > 500) {
            throw new EingabeFehler('Bitte einen Grund angeben (höchstens 500 Zeichen).');
        }
        $this->inTransaktion(function () use ($jahr, $grund): void {
            $this->festhalten();
            if (!$this->istAbgeschlossen($jahr)) {
                throw new EingabeFehler("Das Jahr $jahr ist nicht abgeschlossen.");
            }
            $spaeter = array_filter($this->jahre(), fn($j) => $j > $jahr && $this->istAbgeschlossen($j));
            if ($spaeter !== []) {
                throw new EingabeFehler('Das Jahr ' . max($spaeter) . ' ist auch abgeschlossen. Bitte zuerst dieses wieder öffnen.');
            }
            if ($this->doppik()) {
                $jahre = new DpJahre($this->pdo, $this->orgId());
                $jahre->setzeSperre((int)$jahre->nachJahr($jahr)['id'], false);
            }
            $this->protokollieren($jahr, 'geoeffnet', $grund);
        });
    }

    /**
     * Legt beide PDFs des abgeschlossenen Jahres ins Archiv. Erst nach dem Abschluss, sonst trügen sie „Vorläufig“. Scheitert
     * die Ablage, bleibt das Jahr abgeschlossen und der Aufruf lässt sich wiederholen.
     * @return list<int> Archiv-IDs
     */
    public function ablegen(int $jahr, Archiv $archiv): array
    {
        $eintrag = $this->protokoll($jahr)[0] ?? null;
        if ($eintrag === null || $eintrag['aktion'] !== 'abgeschlossen') {
            throw new EingabeFehler("Das Jahr $jahr ist nicht über den Jahresabschluss abgeschlossen.");
        }
        $ids = $eintrag['archiv_ids'] === '' ? [] : array_map('intval', explode(',', $eintrag['archiv_ids']));
        $export = new FibuPdf($this->pdo, $this->org);
        foreach (array_slice(array_keys(FibuPdf::VARIANTEN), count($ids)) as $variante) {
            $ids[] = $archiv->ablegen($export->pdf($jahr, $variante), $export->dateiname($jahr, $variante), 'fibu', 'jahresabschluss', null, null, "$jahr-12-31", null, [
                'schlagwoerter' => ($this->doppik() ? 'Jahresabschluss ' : 'EÜR ') . $jahr . ', ' . FibuPdf::VARIANTEN[$variante],
                'beschreibung' => 'Jahresabschluss der FIBU für ' . FibuPdf::VARIANTEN[$variante],
            ]);
            // Nach jeder Datei merken: ein zweiter Versuch legt nur die fehlende ab
            $this->pdo->prepare('UPDATE kbs_fibu_abschluesse SET archiv_ids = ? WHERE id = ? AND org_id = ?')->execute([implode(',', $ids), $eintrag['id'], $this->orgId()]);
        }
        return $ids;
    }

    /** Sind beide PDFs zum letzten Abschluss abgelegt? */
    public static function abgelegt(?array $eintrag): bool
    {
        return $eintrag !== null && count(array_filter(explode(',', (string)$eintrag['archiv_ids']))) === count(FibuPdf::VARIANTEN);
    }

    private function protokollieren(int $jahr, string $aktion, string $grund): void
    {
        $this->pdo->prepare('INSERT INTO kbs_fibu_abschluesse (org_id, modus, jahr, aktion, grund, benutzer_id, erstellt_am) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId(), $this->modus(), $jahr, $aktion, Tresor::zu($this->orgId(), $grund), $this->benutzerId, date('Y-m-d H:i:s')]);
    }

    /** Lässt gleichzeitige Buchungen warten: Sie halten dieselben Zeilen lesend fest (DpBuchungen, Euer). */
    private function festhalten(): void
    {
        if ($this->doppik()) {
            (new DpJahre($this->pdo, $this->orgId()))->sperren();
        } else {
            $this->pdo->prepare('SELECT id FROM kbs_organisationen WHERE id = ? FOR UPDATE')->execute([$this->orgId()]);
        }
    }

    private function adminPflicht(): void
    {
        if (((new Benutzer($this->pdo, $this->orgId()))->nachId($this->benutzerId)['rolle'] ?? '') !== 'admin') {
            throw new EingabeFehler('Ein Jahr abschließen oder wieder öffnen kann nur ein Administrator.');
        }
    }

    private function inTransaktion(callable $f): void
    {
        $this->pdo->beginTransaction();
        try {
            $f();
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
