<?php
declare(strict_types=1);

/**
 * E-Rechnung einer gestellten Rechnung: Beim Stellen wird der Stammdatenstand festgehalten (e_stand), das XML wird einmal
 * erzeugt, gespeichert, im Archiv abgelegt und danach nie mehr überschrieben.
 */
final class ERechnung
{
    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Gespeicherte Datei, sonst aus dem festgehaltenen Stand erzeugt. Fehlen Angaben: ERechnungFehlt. */
    public function xml(int $id): string
    {
        $rechnungen = new Rechnungen($this->pdo, $this->orgId);
        $r = $rechnungen->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        if ((string)($r['e_xml'] ?? '') !== '') {
            return $r['e_xml'];
        }
        if ($r['status'] === 'entwurf') {
            throw new EingabeFehler('Eine E-Rechnung gibt es erst zu einer gestellten Rechnung.');
        }
        if ((string)($r['e_stand'] ?? '') === '') {
            throw new EingabeFehler('Bitte zuerst die übernommenen Daten bestätigen.');
        }
        // Was beim Stellen noch leer war, darf inzwischen nachgetragen sein; Festgehaltenes bleibt
        $stand = json_decode($r['e_stand'], true, 8, JSON_THROW_ON_ERROR);
        // Gutschrift und Storno zu einer E-Rechnung nennen deren Daten, ohne spätere Ergänzungen
        if ($r['art'] === 'rechnung' || (string)($rechnungen->bezug($r)['e_xml'] ?? '') === '') {
            $stand = ERechnungDaten::ergaenzen($stand, $this->standHeute($r));
        }
        $beleg = $this->beleg($r, $stand);
        $fehlt = ERechnungDaten::fehlt($beleg);
        if ($fehlt !== []) {
            throw new ERechnungFehlt($fehlt);
        }
        $xml = ERechnungXml::erzeugen($beleg);

        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare('UPDATE kbs_rechnungen SET e_xml = ?, e_stand = ? WHERE id = ? AND org_id = ? AND e_xml IS NULL');
            $stmt->execute([Tresor::zu($this->orgId, $xml), $this->verschluesseln($stand), $id, $this->orgId]);
            if ($stmt->rowCount() === 1) {
                Archiv::ablegenFallsAktiv($this->pdo, $this->orgId, $xml, $this->dateiname($r), 'rechnungen', 'buchungsbeleg', 'rechnung', $id, $r['datum'],
                    ['schlagwoerter' => 'E-Rechnung ' . $r['nummer']]);
            } else {
                // Ein paralleler Aufruf war schneller: seine Datei gilt
                $s = $this->pdo->prepare('SELECT e_xml FROM kbs_rechnungen WHERE id = ? AND org_id = ? FOR UPDATE');
                $s->execute([$id, $this->orgId]);
                $xml = (string)$s->fetchColumn();
            }
            if ($eigene) {
                $this->pdo->commit();
            }
            return $xml;
        } catch (Throwable $e) {
            if ($eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Vermerkt, dass die E-Rechnung das Haus verlassen hat (versendet oder heruntergeladen). */
    public function geladen(int $id): void
    {
        $this->pdo->prepare('UPDATE kbs_rechnungen SET e_geladen_am = COALESCE(e_geladen_am, ?) WHERE id = ? AND org_id = ? AND e_xml IS NOT NULL')
            ->execute([date('Y-m-d H:i:s'), $id, $this->orgId]);
    }

    /** Was der E-Rechnung noch von Hand fehlt, solange es keine Datei gibt. */
    public function offen(array $r): array
    {
        $ohneDatei = (string)($r['e_xml'] ?? '') === '';
        $stand = (string)($r['e_stand'] ?? '') === '' ? $this->standHeute($r) : json_decode($r['e_stand'], true, 8, JSON_THROW_ON_ERROR);
        $mitNull = in_array(0, array_map(static fn(array $p) => (int)$p['ust_satz'], $r['positionen']), true);
        $grund = (string)$r['ust0_grund'];
        return [
            'brauchtGrund' => $ohneDatei && $mitNull && !$stand['kleinunternehmer'] && ($grund === '' || ($grund === 'par4' && trim((string)$r['ust0_paragraf']) === '')),
            'brauchtZeitraum' => $ohneDatei && empty($r['leistung_von']) && trim((string)$r['leistungsdatum']) !== '' && Leistungszeitraum::lesen((string)$r['leistungsdatum']) === null,
        ];
    }

    /**
     * Für vor dem Umstieg gestellte Rechnungen (ohne festgehaltenen Stand): die Daten, die übernommen würden. null, wenn es
     * den Stand schon gibt, der Kontakt fehlt oder seine Anschrift nicht mehr zur Rechnung passt.
     * @return null|array{stand:array,brauchtGrund:bool,brauchtZeitraum:bool}
     */
    public function vorschau(int $id): ?array
    {
        $r = (new Rechnungen($this->pdo, $this->orgId))->nachId($id);
        if ($r === null || $r['status'] === 'entwurf' || (string)($r['e_stand'] ?? '') !== '' || empty($r['kontakt_id'])) {
            return null;
        }
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $kontakt = $kontakte->nachId((int)$r['kontakt_id']);
        if ($kontakt === null || str_replace("\r", '', (string)$r['empfaenger']) !== implode("\n", $kontakte->anschrift($kontakt))) {
            return null;
        }
        return ['stand' => $this->standHeute($r)] + $this->offen($r);
    }

    /**
     * Übernommene Daten bestätigen bzw. noch fehlenden 0-%-Grund und Leistungszeitraum nachtragen und die Datei erzeugen.
     * Scheitert das Erzeugen, bleiben Grund und Zeitraum offen (eine falsche Wahl lässt sich so berichtigen).
     */
    public function bestaetigen(int $id, string $grund = '', string $paragraf = '', ?string $von = null, ?string $bis = null): void
    {
        $rechnungen = new Rechnungen($this->pdo, $this->orgId);
        $r = $rechnungen->nachId($id) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
        if ($r['status'] === 'entwurf') {
            throw new EingabeFehler('Bestätigen lässt sich nur bei gestellten Rechnungen.');
        }
        if ((string)($r['e_xml'] ?? '') !== '') {
            return;
        }
        $v = null;
        if ((string)($r['e_stand'] ?? '') === '') {
            $v = $this->vorschau($id) ?? throw new EingabeFehler('Die Anschrift des Kontakts passt nicht mehr zur Rechnung – zu ihr gibt es nur das PDF.');
        }
        if (!isset(Rechnungen::UST0_GRUENDE[$grund])) {
            throw new EingabeFehler('Unbekannter Grund für 0 % Umsatzsteuer.');
        }
        $von = datumEingabe($von ?? '', 'Leistung von');
        $bis = datumEingabe($bis ?? '', 'Leistung bis');
        if ($von !== null && $bis !== null && $bis < $von) {
            throw new EingabeFehler('Das Ende der Leistung liegt vor ihrem Beginn.');
        }
        $offen = $this->offen($r);

        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            // Stand erst zusammen mit der Datei festhalten: Scheitert das Erzeugen, bleiben die Daten änderbar
            if ($v !== null) {
                $this->pdo->prepare('UPDATE kbs_rechnungen SET e_stand = ? WHERE id = ? AND org_id = ? AND e_stand IS NULL')
                    ->execute([$this->verschluesseln($v['stand']), $id, $this->orgId]);
            }
            if ($offen['brauchtGrund'] && $grund !== '') {
                $this->pdo->prepare('UPDATE kbs_rechnungen SET ust0_grund = ?, ust0_paragraf = ? WHERE id = ? AND org_id = ?')
                    ->execute([$grund, Rechnungen::paragraf($paragraf), $id, $this->orgId]);
            }
            if ($offen['brauchtZeitraum'] && $von !== null) {
                $this->pdo->prepare('UPDATE kbs_rechnungen SET leistung_von = ?, leistung_bis = ? WHERE id = ? AND org_id = ?')->execute([$von, $bis, $id, $this->orgId]);
            }
            $this->xml($id);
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

    public function dateiname(array $r): string
    {
        return Rechnungen::dateiname($r, 'xml');
    }

    /** Absender- und Empfängerdaten, wie sie heute in den Stammdaten stehen. */
    public function standHeute(array $r): array
    {
        [$kontakt, $firma] = $this->empfaenger($r);
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$this->orgId]);
        $mail = (new Rechnungen($this->pdo, $this->orgId))->mailVorgabe($r)['an'];
        return ERechnungDaten::stand($stmt->fetch(), $kontakt, $firma, $mail);
    }

    /** Erhält der Empfänger der Rechnung E-Rechnungen? */
    public function erhaelt(array $r): bool
    {
        return ERechnungDaten::erhaelt(...$this->empfaenger($r));
    }

    /**
     * Beim Stellen (in dessen Transaktion): Stand festhalten; eine Gutschrift übernimmt Stand, 0-%-Grund, Leistungszeitraum
     * und Referenz von ihrer Rechnung.
     */
    public function festhalten(array $r, ?array $bezug): void
    {
        $uebernehmen = $bezug !== null && (string)($bezug['e_stand'] ?? '') !== '';
        $stand = $uebernehmen ? (string)Tresor::zu($this->orgId, $bezug['e_stand']) : $this->verschluesseln($this->standHeute($r));
        $this->pdo->prepare('UPDATE kbs_rechnungen SET e_stand = ? WHERE id = ? AND org_id = ?')->execute([$stand, (int)$r['id'], $this->orgId]);
        if ($bezug !== null) {
            $this->pdo->prepare('UPDATE kbs_rechnungen SET ust0_grund = ?, ust0_paragraf = ?, leistung_von = COALESCE(?, leistung_von),
                leistung_bis = IF(? IS NULL, leistung_bis, ?), referenz = ? WHERE id = ? AND org_id = ?')
                ->execute([(string)$bezug['ust0_grund'], (string)$bezug['ust0_paragraf'], $bezug['leistung_von'], $bezug['leistung_von'], $bezug['leistung_bis'],
                    Tresor::zu($this->orgId, $bezug['referenz']), (int)$r['id'], $this->orgId]);
        }
    }

    private function verschluesseln(array $stand): string
    {
        return (string)Tresor::zu($this->orgId, json_encode($stand, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return array{0:?array,1:?array} Kontakt der Rechnung und, bei Personen, seine Firma */
    private function empfaenger(array $r): array
    {
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $kontakt = !empty($r['kontakt_id']) ? $kontakte->nachId((int)$r['kontakt_id']) : null;
        $firma = $kontakt !== null && $kontakt['typ'] === 'person' && !empty($kontakt['firma_id']) ? $kontakte->nachId((int)$kontakt['firma_id']) : null;
        return [$kontakt, $firma];
    }

    /** Beleg für ERechnungDaten::fehlt() und ERechnungXml::erzeugen(). */
    private function beleg(array $r, array $stand): array
    {
        // Gutschrift und Storno sind in KBS gegenläufig gespeichert; die E-Rechnung nennt positive Beträge
        $rechnungen = new Rechnungen($this->pdo, $this->orgId);
        $vz = $rechnungen->vorzeichen($r);
        // Die Stornorechnung zu einer Gutschrift belastet wieder: Belegart 380 statt 381
        $art = $r['art'] === 'storno' && $vz === 1 ? 'rechnung' : $r['art'];
        [$von, $bis] = !empty($r['leistung_von']) ? [$r['leistung_von'], $r['leistung_bis']]
            : (Leistungszeitraum::lesen((string)$r['leistungsdatum']) ?? [null, null]);
        $bezug = $rechnungen->bezug($r);
        return $stand + [
            'nummer' => $r['nummer'], 'art' => $art, 'datum' => $r['datum'], 'faellig_am' => $r['faellig_am'],
            'leistungsdatum' => (string)$r['leistungsdatum'], 'leistung_von' => $von, 'leistung_bis' => $bis, 'referenz' => (string)$r['referenz'],
            'ust0' => ['grund' => (string)$r['ust0_grund'], 'paragraf' => (string)$r['ust0_paragraf']],
            'bezug' => $bezug === null ? null : ['nummer' => $bezug['nummer'], 'datum' => $bezug['datum']],
            'positionen' => array_map(fn(array $p) => ['text' => $p['text'], 'menge' => (float)$p['menge'], 'einheit' => $p['einheit'],
                'einzelpreis' => $vz * Geld::ausDb($p['einzelpreis']), 'ust_satz' => (int)$p['ust_satz']], $r['positionen']),
        ];
    }
}
