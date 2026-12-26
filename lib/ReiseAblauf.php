<?php
declare(strict_types=1);

/**
 * Ablauf einer Reisekostenabrechnung: Entwurf → eingereicht → freigegeben → erledigt, dazu „zurückgegeben“.
 * Freigegeben wird nur der gesehene Stand (Prüfsumme). Status, Buchung und Ablage der Freigabe stehen in einer
 * gemeinsamen Transaktion, E-Mails gehen erst danach raus.
 */
final class ReiseAblauf
{
    private Reisen $reisen;

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId, private bool $admin)
    {
        $this->reisen = new Reisen($pdo, $orgId, $benutzerId, $admin);
    }

    /** Prüfsumme über alles, was freigegeben wird: Kopf, Posten, Beleg-IDs und Vorschuss. */
    public function stand(int $id): string
    {
        $r = $this->reise($id);
        $teile = [];
        foreach (['benutzer_id', 'person_name', 'personenart', 'iban', 'anlass', 'ziel', 'beginn', 'ende', 'land', 'projekt_id', 'kontakt_id', 'ohne_auszahlung',
            'ohne_uebernachtung', 'fruehstueck', 'mittag', 'abend', 'vorschuss_cent', 'vorschuss_datum'] as $feld) {
            $teile[] = (string)($r[$feld] ?? '');
        }
        foreach ($this->reisen->posten($id) as $p) {
            $teile[] = [$p['id'], $p['art'], $p['datum'], $p['text'], $p['menge'], $p['betrag_cent'], $p['gekuerzt_cent'], $p['gekuerzt_steuer'], $p['steuer'],
                $p['waehrung'], $p['original_betrag'], $p['firma_bezahlt'], $p['auslandsbeleg'], array_column($p['belege'], 'id')];
        }
        return hash('sha256', json_encode($teile, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    /** @return array{mailfehler: bool} */
    public function einreichen(int $id): array
    {
        $r = $this->reise($id);
        if (!$this->reisen->bearbeitbar($r)) {
            throw new EingabeFehler('Diese Reise ist bereits eingereicht oder freigegeben.');
        }
        if ($this->reisen->posten($id) === []) {
            throw new EingabeFehler('Bitte zuerst mindestens einen Posten erfassen.');
        }
        $this->fahrtenPruefen($id);
        $naechte = (int)(new DateTimeImmutable(substr((string)$r['beginn'], 0, 10)))->diff(new DateTimeImmutable(substr((string)$r['ende'], 0, 10)))->days;
        if (array_sum(array_column(array_filter($this->reisen->posten($id), fn($p) => $p['art'] === 'uebernachtung_pauschale'), 'menge')) > $naechte) {
            throw new EingabeFehler('Die Übernachtungspauschale zählt mehr Nächte, als die Reise hat. Bitte den Posten ändern oder löschen.');
        }
        $this->reisen->nummerVergeben($id);
        $stmt = $this->pdo->prepare("UPDATE kbs_reisen SET status = 'eingereicht', grund = '' WHERE id = ? AND org_id = ? AND status IN ('entwurf', 'zurueck')");
        $stmt->execute([$id, $this->orgId]);
        if ($stmt->rowCount() !== 1) {
            throw new EingabeFehler('Diese Reise ist bereits eingereicht.');
        }
        return ['mailfehler' => !$this->adminsBenachrichtigen($this->reise($id))];
    }

    /** Eine übernommene Fahrt darf sich seit der Übernahme nicht geändert haben, sonst stimmt der Posten nicht mehr. */
    private function fahrtenPruefen(int $reiseId): void
    {
        $stmt = $this->pdo->prepare("SELECT p.menge FROM kbs_reise_posten p
            LEFT JOIN kbs_fahrten t ON t.id = p.fahrt_id AND t.org_id = p.org_id LEFT JOIN kbs_fahrzeuge f ON f.id = t.fahrzeug_id
            WHERE p.reise_id = ? AND p.org_id = ? AND p.fahrt_id IS NOT NULL
              AND (t.id IS NULL OR t.art <> 'dienst' OR f.halter <> 'privat' OR t.km_ende - t.km_start <> p.menge)");
        $stmt->execute([$reiseId, $this->orgId]);
        if ($stmt->fetchColumn() !== false) {
            throw new EingabeFehler('Eine übernommene Fahrt wurde im Fahrtenbuch geändert oder gelöscht. Bitte den Kilometer-Posten löschen und die Fahrt neu übernehmen.');
        }
    }

    public function zurueckgeben(int $id, string $grund): void
    {
        $this->nurAdmin();
        $grund = self::grund($grund);
        $this->eingereichte($id);
        $stmt = $this->pdo->prepare("UPDATE kbs_reisen SET status = 'zurueck', grund = ? WHERE id = ? AND org_id = ? AND status = 'eingereicht'");
        $stmt->execute([Tresor::zu($this->orgId, $grund), $id, $this->orgId]);
        if ($stmt->rowCount() === 1) {
            $this->mitarbeiterBenachrichtigen($this->reise($id), 'Reisekosten zurückgegeben', 'deine Reisekostenabrechnung wurde zurückgegeben. Bitte ergänze sie und reiche sie erneut ein.', $grund);
        }
    }

    /** Kürzt einen Posten (auch auf 0). $steuer überschreibt die anteilig gekürzten Steueranteile, nie höher als ursprünglich. */
    public function kuerzen(int $id, int $postenId, string $betrag, string $grund, array $steuer = []): void
    {
        $this->nurAdmin();
        $grund = self::grund($grund);
        $this->pdo->beginTransaction();
        try {
            $this->sperren($id);
            $this->kuerzenGesperrt($id, $postenId, $betrag, $grund, $steuer);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    private function kuerzenGesperrt(int $id, int $postenId, string $betrag, string $grund, array $steuer): void
    {
        $this->eingereichte($id);
        $p = null;
        foreach ($this->reisen->posten($id) as $zeile) {
            if ((int)$zeile['id'] === $postenId) {
                $p = $zeile;
            }
        }
        if ($p === null) {
            throw new EingabeFehler('Diesen Posten gibt es nicht (mehr).');
        }
        try {
            $neu = Geld::parse($betrag);
        } catch (EingabeFehler) {
            throw new EingabeFehler('Bitte den anerkannten Betrag angeben, z. B. 12,50 oder 0.');
        }
        $alt = (int)$p['betrag_cent'];
        if ($neu < 0 || $neu > $alt) {
            throw new EingabeFehler('Der anerkannte Betrag darf höchstens ' . Geld::format($alt) . ' € sein.');
        }
        $eigene = [];
        foreach (array_filter($steuer, fn($v) => trim((string)$v) !== '') as $satz => $text) {
            $anteil = Geld::parse((string)$text);
            if ($anteil < 0 || $anteil > ($p['steuer'][(int)$satz] ?? 0)) {
                throw new EingabeFehler("Der Anteil zu $satz % darf höchstens " . Geld::format($p['steuer'][(int)$satz] ?? 0) . ' € sein.');
            }
            $eigene[(int)$satz] = $anteil;
        }
        if (array_sum($eigene) > $neu) {
            throw new EingabeFehler('Die Anteile mit Umsatzsteuer dürfen zusammen höchstens den anerkannten Betrag ergeben.');
        }
        $ungekuerzt = $neu === $alt && $eigene === [];
        $this->pdo->prepare('UPDATE kbs_reise_posten SET gekuerzt_cent = ?, gekuerzt_steuer = ?, kuerzung_grund = ? WHERE id = ? AND org_id = ?')
            ->execute([$ungekuerzt ? null : $neu, $eigene === [] ? null : json_encode($eigene), $ungekuerzt ? '' : Tresor::zu($this->orgId, $grund), $postenId, $this->orgId]);
    }

    /** false, wenn die Reise schon freigegeben war (Doppelklick). */
    public function freigeben(int $id, string $stand): bool
    {
        $this->nurAdmin();
        $neu = $this->zusammen(function (?Archiv $archiv) use ($id, $stand): bool {
            $r = $this->sperren($id);
            if (in_array($r['status'], ['freigegeben', 'erledigt'], true)) {
                return false;
            }
            if ($r['status'] !== 'eingereicht') {
                throw new EingabeFehler('Freigeben lässt sich nur eine eingereichte Reise.');
            }
            if (!hash_equals($this->stand($id), $stand)) {
                throw new EingabeFehler('Die Abrechnung wurde inzwischen geändert. Bitte noch einmal ansehen und dann freigeben.');
            }
            $posten = $this->reisen->posten($id);
            $summen = ReiseRechner::summen($posten, (int)$r['vorschuss_cent']);
            $erledigt = $summen['rueckzahlung'] === 0 && ($summen['auszahlung'] === 0 || (int)$r['ohne_auszahlung'] === 1);
            $stmt = $this->pdo->prepare('SELECT name FROM kbs_benutzer WHERE id = ? AND org_id = ?');
            $stmt->execute([$this->benutzerId, $this->orgId]);
            $this->pdo->prepare('UPDATE kbs_reisen SET status = ?, stand = ?, freigegeben_von = ?, freigegeben_am = ?, freigegeben_name = ?, selbst_freigegeben = ?, grund = \'\'
                    WHERE id = ? AND org_id = ?')
                ->execute([$erledigt ? 'erledigt' : 'freigegeben', $stand, $this->benutzerId, date('Y-m-d H:i:s'), Tresor::zu($this->orgId, (string)$stmt->fetchColumn()),
                    (int)$r['benutzer_id'] === $this->benutzerId ? 1 : 0, $id, $this->orgId]);
            // Buchung in derselben Transaktion: Scheitert sie, bleibt die Reise eingereicht
            [$art, $neu] = (new ReiseBuchung($this->pdo, $this->orgId))->freigabe($r, $posten);
            if ($art !== null) {
                $alle = implode(',', array_merge(array_filter(explode(',', (string)$r['buchungen'])), $neu));
                $this->pdo->prepare('UPDATE kbs_reisen SET buchung_art = ?, buchungen = ? WHERE id = ? AND org_id = ?')->execute([$art, $alle, $id, $this->orgId]);
            }
            if ($archiv !== null) {
                (new ReiseAblage($this->pdo, $this->orgId, $this->benutzerId))->ablegen($id, $archiv);
            }
            return true;
        });
        if ($neu) {
            $this->mitarbeiterBenachrichtigen($this->reise($id), 'Reisekosten freigegeben', 'deine Reisekostenabrechnung wurde freigegeben.');
        }
        return $neu;
    }

    /** Nimmt die Freigabe zurück, solange nichts erstattet ist: Die Reise ist danach wieder bearbeitbar. */
    public function aufheben(int $id, string $grund): void
    {
        $this->nurAdmin();
        $grund = self::grund($grund);
        $this->zusammen(function () use ($id, $grund): bool {
            $r = $this->sperren($id);
            if (!in_array($r['status'], ['freigegeben', 'erledigt'], true)) {
                throw new EingabeFehler('Diese Reise ist nicht freigegeben.');
            }
            if ($r['erstattet_am'] !== null || $r['rueckzahlung_am'] !== null) {
                throw new EingabeFehler('Bitte zuerst den Erstattungsvermerk zurücknehmen.');
            }
            (new ReiseBuchung($this->pdo, $this->orgId))->storno($r);
            $this->pdo->prepare("UPDATE kbs_reisen SET status = 'zurueck', grund = ?, stand = '', freigegeben_von = NULL, freigegeben_am = NULL, freigegeben_name = '', selbst_freigegeben = 0
                    WHERE id = ? AND org_id = ?")
                ->execute([Tresor::zu($this->orgId, $grund), $id, $this->orgId]);
            return true;
        });
        $this->mitarbeiterBenachrichtigen($this->reise($id), 'Freigabe der Reisekosten aufgehoben', 'die Freigabe deiner Reisekostenabrechnung wurde aufgehoben. Du kannst sie wieder bearbeiten und erneut einreichen.', $grund);
    }

    // ---------------------------------------------------------------- intern

    /** Eine gemeinsame Transaktion; mit Archiv-App räumt das Archiv bei Fehlern auch seine Dateien weg. */
    private function zusammen(callable $fn): bool
    {
        $archiv = Archiv::fuerOrg($this->pdo, $this->orgId, $this->benutzerId);
        if ($archiv !== null) {
            return $archiv->zusammen($fn);
        }
        $this->pdo->beginTransaction();
        try {
            $ergebnis = $fn(null);
            $this->pdo->commit();
            return $ergebnis;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Zeile sperren: ein zweiter Klick wartet, bis der erste fertig ist. */
    private function sperren(int $id): array
    {
        $this->pdo->prepare('SELECT id FROM kbs_reisen WHERE id = ? AND org_id = ? FOR UPDATE')->execute([$id, $this->orgId]);
        return $this->reise($id);
    }

    private function reise(int $id): array
    {
        return $this->reisen->nachId($id) ?? throw new EingabeFehler('Diese Reise wurde nicht gefunden.');
    }

    private function eingereichte(int $id): array
    {
        $r = $this->reise($id);
        return $r['status'] === 'eingereicht' ? $r : throw new EingabeFehler('Das geht nur, solange die Reise eingereicht ist.');
    }

    private function nurAdmin(): void
    {
        if (!$this->admin) {
            throw new EingabeFehler('Das kann nur ein Administrator.');
        }
    }

    private static function grund(string $grund): string
    {
        $grund = trim($grund);
        return $grund !== '' && mb_strlen($grund) <= 500 ? $grund : throw new EingabeFehler('Bitte eine Begründung angeben (höchstens 500 Zeichen).');
    }

    private function angaben(array $r): array
    {
        return [['Nummer', (string)$r['nummer']], ['Anlass', (string)$r['anlass']], ['Ziel', (string)$r['ziel']],
            ['Zeitraum', date('d.m.Y', strtotime((string)$r['beginn'])) . ' bis ' . date('d.m.Y', strtotime((string)$r['ende']))]];
    }

    private function mail(string $an, string $name, string $betreff, string $text, array $angaben, array $r): bool
    {
        $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? [];
        try {
            Mail::senden($an, $name, [
                'betreff' => $betreff . ' – ' . $org['name'],
                'anrede' => 'Guten Tag ' . $name . ',',
                'text' => $text,
                'angaben' => $angaben,
                'knopf' => ['text' => 'Abrechnung ansehen', 'url' => absoluteUrl('reisekosten/reise.php?id=' . (int)$r['id'])],
                'gruss' => 'Viele Grüße', 'absender' => 'Ihre KI Business Suite', 'von' => Mail::noreply(), 'stil' => MailVorlage::stilFuerOrg($org),
            ]);
            return true;
        } catch (Throwable $ex) {
            error_log('[KBS] Mail zu den Reisekosten für Organisation ' . $this->orgId . ' nicht verschickt: ' . $ex->getMessage());
            return false;
        }
    }

    /** Mail an alle aktiven Administratoren. Gibt false zurück, wenn keine einzige rausging. */
    private function adminsBenachrichtigen(array $r): bool
    {
        $stmt = $this->pdo->prepare("SELECT name, email FROM kbs_benutzer WHERE org_id = ? AND rolle = 'admin' AND aktiv = 1 ORDER BY id");
        $stmt->execute([$this->orgId]);
        $gesendet = false;
        foreach ($stmt->fetchAll() as $a) {
            if (trim((string)$a['email']) !== '') {
                $gesendet = $this->mail((string)$a['email'], (string)$a['name'], 'Reisekosten zur Freigabe', 'eine Reisekostenabrechnung wartet auf Ihre Prüfung.',
                    [['Person', (string)$r['person_name']], ...$this->angaben($r)], $r) || $gesendet;
            }
        }
        return $gesendet;
    }

    /** An den Benutzer, sonst an die Adresse aus „Personal“; ohne Adresse keine Mail. */
    private function mitarbeiterBenachrichtigen(array $r, string $betreff, string $text, string $grund = ''): void
    {
        $email = '';
        if ($r['benutzer_id'] !== null) {
            $stmt = $this->pdo->prepare('SELECT email FROM kbs_benutzer WHERE id = ? AND org_id = ?');
            $stmt->execute([$r['benutzer_id'], $this->orgId]);
            $email = trim((string)$stmt->fetchColumn());
        } elseif ($r['mitarbeiter_id'] !== null) {
            $stmt = $this->pdo->prepare('SELECT email FROM kbs_mitarbeiter WHERE id = ? AND org_id = ?');
            $stmt->execute([$r['mitarbeiter_id'], $this->orgId]);
            $email = trim((string)$stmt->fetchColumn());
        }
        if ($email !== '') {
            $this->mail($email, (string)$r['person_name'], $betreff, $text, [...$this->angaben($r), ...($grund !== '' ? [['Begründung', $grund]] : [])], $r);
        }
    }
}
