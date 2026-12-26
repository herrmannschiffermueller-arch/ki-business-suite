<?php
declare(strict_types=1);

/**
 * Buchungen der Reisekosten in die FIBU (nur mit freigeschalteter App). Jede Buchung steht als „zweck:id“ an der Reise,
 * damit sich ein einzelner Vorgang wieder stornieren lässt. Freigabe und Vorschuss laufen in der Transaktion des
 * Aufrufers; Erstattung und Rückzahlung öffnen selbst eine.
 *
 * Doppelte Buchführung: Aufwand und Vorsteuer gegen die Verbindlichkeit, ein Vorschuss wird als Forderung geführt und bei
 * der Freigabe verrechnet. EÜR: Ausgaben zum Geldfluss – der durch den Vorschuss gedeckte Teil bei der Freigabe, der Rest
 * bei der Erstattung.
 */
final class ReiseBuchung
{
    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Bucht den Vorschuss neu (eine frühere Buchung wird storniert). */
    public function vorschuss(array $reise): void
    {
        $reise = $this->reise((int)$reise['id']);
        $this->stornoZweck($reise, 'vorschuss');
        $modus = $this->modus();
        $cent = (int)$reise['vorschuss_cent'];
        if ($cent <= 0 || $modus === null) {
            return;
        }
        ReiseGebucht::vorZahlung($this->pdo, $this->orgId, (string)$reise['nummer'], $cent, $modus);
        if ($modus === 'doppik') {
            $id = $this->doppik((string)$reise['vorschuss_datum'], $this->text('Vorschuss', $reise), [
                ['konto' => $this->konto('forderung_personal', 'Forderungen gegen Personal', 'aktiv'), 'soll' => $cent],
                ['konto' => $this->bank($reise['vorschuss_konto_id']), 'haben' => $cent],
            ]);
            $this->merken((int)$reise['id'], 'doppik', ["vorschuss:$id"]);
        }
    }

    /** @return array{0:?string, 1:list<string>} Art der FIBU und die neuen Buchungen als „freigabe:id“ */
    public function freigabe(array $reise, array $posten): array
    {
        $modus = $this->modus();
        if ($modus === null) {
            return [null, []];
        }
        $posten = array_values(array_filter($posten, fn($p) => empty($p['firma_bezahlt']) && ReiseRechner::betrag($p) > 0));
        $gruppen = self::jeSatz($posten);
        $erstattbar = array_sum($gruppen);
        if ($erstattbar <= 0) {
            return [$modus, []];
        }
        $gedeckt = min((int)$reise['vorschuss_cent'], $erstattbar);
        $ids = [];
        if ($modus === 'doppik') {
            if ($gedeckt > 0 && !str_contains(',' . $reise['buchungen'], ',vorschuss:')) {
                throw new EingabeFehler('Der Vorschuss wurde nicht in der FIBU gebucht (die Buchführung wurde erst danach eingerichtet). Bitte den Vorschuss an der Reise erneut speichern und dann freigeben.');
            }
            $aufwand = $this->konto((int)($reise['personenart'] === 'unternehmer') ? 'reise_unternehmer' : 'reise_arbeitnehmer', 'Reisekosten', 'aufwand');
            [$haben, $bezeichnung] = $this->verbindlichkeit($reise);
            $zeilen = [];
            foreach ($gruppen as $satz => $brutto) {
                $zeilen[] = ['konto' => $aufwand, 'soll' => $brutto] + ($satz > 0 ? ['ust' => "vst$satz"] : []);
            }
            $gegen = $this->konto($haben, $bezeichnung, 'passiv');
            $zeilen[] = ['konto' => $gegen, 'haben' => $erstattbar];
            if ($gedeckt > 0) {
                $zeilen[] = ['konto' => $gegen, 'soll' => $gedeckt];
                $zeilen[] = ['konto' => $this->konto('forderung_personal', 'Forderungen gegen Personal', 'aktiv'), 'haben' => $gedeckt];
            }
            $ids[] = $this->doppik(substr((string)$reise['ende'], 0, 10), $this->text('Reisekosten', $reise), $zeilen);
        } elseif ((int)$reise['ohne_auszahlung'] === 1) {
            // Inhaber ohne Überweisung: Ausgabe am Tag der Auslage
            foreach ($posten as $p) {
                foreach (self::jeSatz([$p]) as $satz => $brutto) {
                    $ids[] = $this->euer((string)$p['datum'], 'Reisekosten', $reise, $brutto, $satz, null);
                }
            }
        } elseif ($gedeckt > 0) {
            foreach (ReiseRechner::steuerKuerzen($gruppen, $erstattbar, $gedeckt) as $satz => $brutto) {
                $ids[] = $this->euer((string)$reise['vorschuss_datum'], 'Reisekosten (Vorschuss)', $reise, $brutto, $satz, $reise['vorschuss_konto_id']);
            }
        }
        return [$modus, array_map(fn($id) => "freigabe:$id", $ids)];
    }

    /** false, wenn die Erstattung schon vermerkt ist. */
    public function erstattung(int $id, string $datum, int $kontoId): bool
    {
        return $this->zusammen(function () use ($id, $datum, $kontoId): bool {
            $r = $this->sperren($id);
            if ($r['erstattet_am'] !== null) {
                return false;
            }
            [$gruppen, $summen] = $this->zahlbar($r);
            if ($r['status'] !== 'freigegeben' || $summen['auszahlung'] <= 0) {
                throw new EingabeFehler('Für diese Reise ist nichts zu erstatten.');
            }
            $this->datum($datum);
            $modus = $this->modus();
            $neu = [];
            if ($modus !== null) {
                $this->gleicheFibu($r, $modus);
                ReiseGebucht::vorZahlung($this->pdo, $this->orgId, (string)$r['nummer'], $summen['auszahlung'], $modus);
                if ($modus === 'doppik') {
                    [$haben, $bezeichnung] = $this->verbindlichkeit($r);
                    $neu[] = $this->doppik($datum, $this->text('Erstattung Reisekosten', $r), [
                        ['konto' => $this->konto($haben, $bezeichnung, 'passiv'), 'soll' => $summen['auszahlung']],
                        ['konto' => $this->bank($kontoId), 'haben' => $summen['auszahlung']],
                    ]);
                } else {
                    // Je Steuersatz der Teil, den der Vorschuss noch nicht gedeckt hat
                    $erstattbar = array_sum($gruppen);
                    $gedeckt = ReiseRechner::steuerKuerzen($gruppen, $erstattbar, min((int)$r['vorschuss_cent'], $erstattbar));
                    foreach ($gruppen as $satz => $brutto) {
                        $rest = $brutto - ($gedeckt[$satz] ?? 0);
                        if ($rest > 0) {
                            $neu[] = $this->euer($datum, 'Erstattung Reisekosten', $r, $rest, $satz, $kontoId);
                        }
                    }
                }
                $this->merken($id, $modus, array_map(fn($b) => "erstattung:$b", $neu));
            }
            $this->pdo->prepare("UPDATE kbs_reisen SET erstattet_am = ?, erstattet_konto_id = ?, status = 'erledigt' WHERE id = ? AND org_id = ?")
                ->execute([$datum, $kontoId ?: null, $id, $this->orgId]);
            return true;
        });
    }

    public function erstattungZuruecknehmen(int $id): void
    {
        $this->zusammen(function () use ($id): bool {
            $r = $this->sperren($id);
            if ($r['erstattet_am'] === null) {
                throw new EingabeFehler('Für diese Reise ist keine Erstattung vermerkt.');
            }
            $this->stornoZweck($r, 'erstattung');
            $this->pdo->prepare("UPDATE kbs_reisen SET erstattet_am = NULL, erstattet_konto_id = NULL, status = 'freigegeben' WHERE id = ? AND org_id = ?")
                ->execute([$id, $this->orgId]);
            return true;
        });
    }

    /** Überschuss eines Vorschusses kommt zurück. false, wenn der Eingang schon vermerkt ist. */
    public function rueckzahlung(int $id, string $datum, int $kontoId): bool
    {
        return $this->zusammen(function () use ($id, $datum, $kontoId): bool {
            $r = $this->sperren($id);
            if ($r['rueckzahlung_am'] !== null) {
                return false;
            }
            [, $summen] = $this->zahlbar($r);
            if ($r['status'] !== 'freigegeben' || $summen['rueckzahlung'] <= 0) {
                throw new EingabeFehler('Für diese Reise ist keine Rückzahlung offen.');
            }
            $this->datum($datum);
            $modus = $this->modus();
            if ($modus !== null) {
                $this->gleicheFibu($r, $modus);
                ReiseGebucht::vorZahlung($this->pdo, $this->orgId, (string)$r['nummer'], $summen['rueckzahlung'], $modus);
                if ($modus === 'doppik') {
                    $bid = $this->doppik($datum, $this->text('Rückzahlung Vorschuss', $r), [
                        ['konto' => $this->bank($kontoId), 'soll' => $summen['rueckzahlung']],
                        ['konto' => $this->konto('forderung_personal', 'Forderungen gegen Personal', 'aktiv'), 'haben' => $summen['rueckzahlung']],
                    ]);
                    $this->merken($id, $modus, ["rueckzahlung:$bid"]);
                }
            }
            $this->pdo->prepare("UPDATE kbs_reisen SET rueckzahlung_am = ?, status = 'erledigt' WHERE id = ? AND org_id = ?")->execute([$datum, $id, $this->orgId]);
            return true;
        });
    }

    public function rueckzahlungZuruecknehmen(int $id): void
    {
        $this->zusammen(function () use ($id): bool {
            $r = $this->sperren($id);
            if ($r['rueckzahlung_am'] === null) {
                throw new EingabeFehler('Für diese Reise ist keine Rückzahlung vermerkt.');
            }
            $this->stornoZweck($r, 'rueckzahlung');
            $this->pdo->prepare("UPDATE kbs_reisen SET rueckzahlung_am = NULL, status = 'freigegeben' WHERE id = ? AND org_id = ?")->execute([$id, $this->orgId]);
            return true;
        });
    }

    /** Storniert die Buchungen der Freigabe (beim Aufheben). */
    public function storno(array $reise): void
    {
        $this->stornoZweck($this->reise((int)$reise['id']), 'freigabe');
    }

    // ---------------------------------------------------------------- intern

    /** Die Zahlung baut auf der Buchung der Freigabe auf: ohne sie (FIBU erst später eingerichtet) wäre nur die Hälfte gebucht. */
    private function gleicheFibu(array $r, string $modus): void
    {
        if ($r['buchung_art'] !== $modus) {
            throw new EingabeFehler('Diese Abrechnung wurde freigegeben, bevor die Buchführung so eingerichtet war. Bitte die Freigabe aufheben und neu freigeben, dann vermerken.');
        }
    }

    /** @return array<int,int> Steuersatz (0 = ohne) => Bruttobetrag */
    private static function jeSatz(array $posten): array
    {
        $gruppen = [];
        foreach ($posten as $p) {
            $steuer = ReiseRechner::steuer($p);
            foreach ($steuer as $satz => $anteil) {
                $gruppen[$satz] = ($gruppen[$satz] ?? 0) + $anteil;
            }
            $ohne = ReiseRechner::betrag($p) - array_sum($steuer);
            if ($ohne > 0) {
                $gruppen[0] = ($gruppen[0] ?? 0) + $ohne;
            }
        }
        ksort($gruppen);
        return array_filter($gruppen);
    }

    /** @return array{0: array<int,int>, 1: array} Beträge je Satz und die Summen der Reise */
    private function zahlbar(array $r): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_reise_posten WHERE reise_id = ? AND org_id = ? ORDER BY datum, id');
        $stmt->execute([$r['id'], $this->orgId]);
        $posten = $stmt->fetchAll();
        $summen = ReiseRechner::summen($posten, (int)$r['vorschuss_cent']);
        if ((int)$r['ohne_auszahlung'] === 1) {
            $summen['auszahlung'] = 0;
        }
        return [self::jeSatz(array_values(array_filter($posten, fn($p) => empty($p['firma_bezahlt'])))), $summen];
    }

    private function modus(): ?string
    {
        $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new RuntimeException('Organisation fehlt.');
        return Apps::an($org, 'fibu') ? (($org['fibu_modus'] ?? '') ?: null) : null;
    }

    /** @return array{0:string, 1:string} Schlüssel im Kontenrahmen und Bezeichnung */
    private function verbindlichkeit(array $r): array
    {
        if ((int)$r['ohne_auszahlung'] === 1) {
            return ['privateinlage', 'Privateinlagen'];
        }
        return $r['personenart'] === 'arbeitnehmer' ? ['verb_lohn', 'Verbindlichkeiten aus Lohn und Gehalt'] : ['verb_reise', 'Sonstige Verbindlichkeiten'];
    }

    /** Kontonummer zum Schlüssel; fehlt das Konto im Kontenplan, wird es angelegt. */
    private function konto(string $schluessel, string $bezeichnung, string $art): string
    {
        $nummer = Kontenrahmen::konto(Kontenrahmen::fuerOrgId($this->pdo, $this->orgId), $schluessel);
        $konten = new DpKonten($this->pdo, $this->orgId);
        if ($konten->nachNummer($nummer) === null) {
            $konten->anlegen($nummer, $bezeichnung, $art);
        }
        return $nummer;
    }

    /** Geldkonto der doppelten Buchführung: das gewählte, sonst die Bank des Kontenrahmens. */
    private function bank(mixed $kontoId): string
    {
        if ((int)$kontoId > 0) {
            $k = (new DpKonten($this->pdo, $this->orgId))->nachId((int)$kontoId);
            return $k !== null && $k['art'] === 'aktiv' ? (string)$k['nummer'] : throw new EingabeFehler('Bitte ein Bank- oder Kassenkonto wählen.');
        }
        return $this->konto('bank', 'Bank', 'aktiv');
    }

    /** Ist das Wunschdatum in einem gesperrten Geschäftsjahr, wird heute gebucht; ein fehlendes Jahr wird angelegt. */
    private function doppik(string $datum, string $text, array $zeilen): int
    {
        $jahre = new DpJahre($this->pdo, $this->orgId);
        $jahr = $jahre->fuerDatum($datum);
        if ($jahr !== null && (int)$jahr['gesperrt'] === 1) {
            $datum = date('Y-m-d');
            $jahr = $jahre->fuerDatum($datum);
        }
        if ($jahr === null) {
            $jahre->anlegen((int)substr($datum, 0, 4));
        }
        try {
            return (new DpBuchungen($this->pdo, $this->orgId))->buchen($datum, $text, $zeilen, null, null, true);
        } catch (EingabeFehler $ex) {
            throw str_contains($ex->getMessage(), 'gesperrt')
                ? new EingabeFehler($ex->getMessage() . ' Bitte unter FIBU → Geschäftsjahre entsperren und den Vorgang wiederholen.') : $ex;
        }
    }

    private function euer(string $datum, string $was, array $r, int $brutto, int $satz, mixed $kontoId): int
    {
        $euer = new Euer($this->pdo, $this->orgId);
        $kontoId = (int)$kontoId ?: (int)($this->einstellungen()['euer_konto_id'] ?? 0);
        $konto = $kontoId > 0 ? $euer->konto($kontoId) : null;
        if ($konto === null || (int)$konto['aktiv'] !== 1) {
            $aktive = $euer->konten(true);
            $konto = array_values(array_filter($aktive, fn($k) => $k['art'] === 'bank'))[0] ?? $aktive[0]
                ?? throw new EingabeFehler('In der EÜR gibt es kein aktives Konto für die Reisekosten. Bitte zuerst in der FIBU ein Konto anlegen.');
        }
        return $euer->buchen(['datum' => $datum, 'typ' => 'ausgabe', 'konto_id' => (int)$konto['id'], 'kategorie_id' => $euer->kategorieNachName('Reisekosten', 'ausgabe'),
            'text' => $this->text($was, $r), 'brutto' => $brutto, 'ust_satz' => $satz], false, null, null, true);
    }

    private function einstellungen(): array
    {
        return (new Reisen($this->pdo, $this->orgId, 0, true))->einstellungen();
    }

    private function text(string $was, array $r): string
    {
        return mb_substr("$was {$r['nummer']} {$r['person_name']}: {$r['ziel']}", 0, 255);
    }

    private function datum(string $datum): void
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
        if ($d === false || $d->format('Y-m-d') !== $datum) {
            throw new EingabeFehler('Bitte ein gültiges Datum angeben.');
        }
    }

    private function merken(int $id, string $art, array $neu): void
    {
        $r = $this->reise($id);
        $alle = array_merge(array_filter(explode(',', (string)$r['buchungen'])), $neu);
        $this->pdo->prepare('UPDATE kbs_reisen SET buchung_art = ?, buchungen = ? WHERE id = ? AND org_id = ?')->execute([$art, implode(',', $alle), $id, $this->orgId]);
    }

    private function stornoZweck(array $r, string $zweck): void
    {
        $bleiben = [];
        foreach (array_filter(explode(',', (string)$r['buchungen'])) as $eintrag) {
            [$z, $bid] = explode(':', $eintrag, 2);
            if ($z !== $zweck) {
                $bleiben[] = $eintrag;
                continue;
            }
            try {
                if ($r['buchung_art'] === 'euer') {
                    $euer = new Euer($this->pdo, $this->orgId);
                    // Die EÜR hat keine gesperrten Jahre: Das Storno steht am Tag der Buchung, damit kein Jahr doppelt zählt
                    $euer->stornieren((int)$bid, (string)($euer->buchung((int)$bid)['datum'] ?? date('Y-m-d')));
                } else {
                    (new DpBuchungen($this->pdo, $this->orgId))->stornieren((int)$bid);
                }
            } catch (EingabeFehler $ex) {
                // Schon von Hand storniert: nichts mehr zu tun
                if (!str_contains($ex->getMessage(), 'bereits storniert') && !str_contains($ex->getMessage(), 'nicht gefunden')) {
                    throw $ex;
                }
            }
        }
        $this->pdo->prepare('UPDATE kbs_reisen SET buchungen = ? WHERE id = ? AND org_id = ?')->execute([implode(',', $bleiben), $r['id'], $this->orgId]);
    }

    private function reise(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_reisen WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: throw new EingabeFehler('Diese Reise wurde nicht gefunden.');
    }

    private function sperren(int $id): array
    {
        $this->pdo->prepare('SELECT id FROM kbs_reisen WHERE id = ? AND org_id = ? FOR UPDATE')->execute([$id, $this->orgId]);
        return $this->reise($id);
    }

    private function zusammen(callable $fn): bool
    {
        if ($this->pdo->inTransaction()) {
            return $fn();
        }
        $this->pdo->beginTransaction();
        try {
            $ergebnis = $fn();
            $this->pdo->commit();
            return $ergebnis;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
