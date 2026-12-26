<?php
declare(strict_types=1);

/**
 * Unterlagen einer Reisekostenabrechnung: PDF, Ablage ins Archiv (nur für Administratoren sichtbar) und die CSV-Liste
 * für das Steuerbüro.
 */
final class ReiseAblage
{
    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId)
    {
    }

    /**
     * Legt PDF und Belege ab. $archiv ist die Instanz aus Archiv::zusammen(), damit bei einem Fehler auch die schon
     * geschriebenen Dateien verschwinden. Schon abgelegte Belege kommen nicht doppelt, das PDF wird zur neuen Version.
     */
    public function ablegen(int $reiseId, Archiv $archiv): int
    {
        $reisen = new Reisen($this->pdo, $this->orgId, $this->benutzerId, true);
        $r = $reisen->nachId($reiseId) ?? throw new EingabeFehler('Diese Reise wurde nicht gefunden.');
        $posten = $reisen->posten($reiseId);
        $beleg = substr((string)$r['ende'], 0, 10);
        $meta = ['schlagwoerter' => 'Reisekosten, ' . $r['person_name'], 'beschreibung' => $r['nummer'] . ' ' . $r['anlass']];

        $abgelegt = [];
        foreach ($archiv->zuBezug('reise', $reiseId, true) as $e) {
            if ($e['status'] === 'aktiv') {
                $abgelegt[$e['sha256']] = true;
            }
        }
        $belege = new ReiseBelege($this->pdo, $this->orgId);
        foreach ($posten as $p) {
            foreach ($p['belege'] as $b) {
                if (isset($abgelegt[$b['sha256']])) {
                    continue;
                }
                try {
                    $datei = $belege->lesen((int)$b['id']);
                } catch (EingabeFehler) {
                    throw new EingabeFehler('Der Beleg „' . $b['name'] . '“ lässt sich nicht lesen. Bitte neu hochladen und dann freigeben.');
                }
                $archiv->ablegen($datei['inhalt'], $datei['name'], 'reisekosten', 'buchungsbeleg', 'reise', $reiseId, $beleg, null, $meta);
                $abgelegt[$b['sha256']] = true;
            }
        }
        $alt = $r['archiv_id'] !== null ? $archiv->finden((int)$r['archiv_id'], true) : null;
        $neu = $archiv->ablegen($this->pdf($r, $posten), 'Reisekosten ' . $r['nummer'] . '.pdf', 'reisekosten', 'buchungsbeleg', 'reise', $reiseId, $beleg,
            $alt !== null && $alt['status'] === 'aktiv' ? (int)$alt['id'] : null, $meta);
        $this->pdo->prepare('UPDATE kbs_reisen SET archiv_id = ? WHERE id = ? AND org_id = ?')->execute([$neu, $reiseId, $this->orgId]);
        return $neu;
    }

    /** $posten wie aus Reisen::posten(). */
    public function pdf(array $reise, array $posten): string
    {
        $pdf = new MinimalPdf();
        $pdf->addPage();
        $pdf->setzeY(780);
        $schreiben = function (string $text, float $groesse = 10.0, bool $fett = false) use ($pdf): void {
            foreach ($pdf->umbrechen($text, $pdf->contentWidth(), $groesse) as $zeile) {
                $pdf->ensureSpace($groesse * 1.45);
                $pdf->text($zeile, 50, $pdf->y(), $groesse, $fett);
                $pdf->moveDown($groesse * 1.45);
            }
        };
        $zeit = static fn(string $z): string => date('d.m.Y, H:i', strtotime($z)) . ' Uhr';
        $euro = static fn(int $cent): string => Geld::format($cent) . ' €';
        $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? [];

        $schreiben('Reisekostenabrechnung ' . ($reise['nummer'] ?? '(Entwurf)'), 18, true);
        $schreiben((string)($org['name'] ?? ''), 9);
        $pdf->moveDown(12);
        foreach ([
            'Person' => $reise['person_name'] . ' (' . Reisen::PERSONENARTEN[$reise['personenart']] . ')',
            'Anlass' => (string)$reise['anlass'],
            'Ziel' => $reise['ziel'] . ($reise['land'] !== 'DE' ? ' (' . $reise['land'] . ')' : ''),
            'Beginn' => $zeit((string)$reise['beginn']),
            'Ende' => $zeit((string)$reise['ende']),
        ] as $name => $wert) {
            $schreiben($name . ': ' . $wert);
        }
        $pdf->moveDown(12);
        $schreiben('Posten', 12, true);
        foreach ($posten as $p) {
            $zeile = date('d.m.Y', strtotime((string)$p['datum'])) . '  ' . ReiseRechner::ARTEN[$p['art']] . ($p['text'] !== '' ? ': ' . $p['text'] : '');
            if ((int)$p['menge'] > 0) {
                $zeile .= ' (' . (int)$p['menge'] . ' × ' . $euro((int)$p['satz_cent']) . ')';
            }
            $schreiben($zeile . '  –  ' . $euro((int)$p['betrag_cent']));
            if ($p['gekuerzt_cent'] !== null) {
                $schreiben('      Gekürzt auf ' . $euro((int)$p['gekuerzt_cent']) . ': ' . $p['kuerzung_grund'], 9);
            }
            foreach (ReiseRechner::steuer($p) as $satz => $brutto) {
                $schreiben("      Davon mit $satz % Umsatzsteuer: " . $euro($brutto), 9);
            }
            if ($p['original_betrag'] !== null) {
                $schreiben('      Beleg in ' . $p['waehrung'] . ': ' . Geld::format((int)$p['original_betrag']), 9);
            }
            if ((int)$p['firma_bezahlt'] === 1) {
                $schreiben('      Von der Firma bezahlt, wird nicht erstattet.', 9);
            }
        }
        $summen = ReiseRechner::summen($posten, (int)$reise['vorschuss_cent']);
        $pdf->moveDown(12);
        $schreiben('Gesamtkosten: ' . $euro($summen['gesamt']));
        if ($summen['firma'] > 0) {
            $schreiben('Davon von der Firma bezahlt: ' . $euro($summen['firma']));
        }
        if ((int)$reise['vorschuss_cent'] > 0) {
            $schreiben('Vorschuss: ' . $euro((int)$reise['vorschuss_cent']));
        }
        if ($summen['rueckzahlung'] > 0) {
            $schreiben('Rückzahlung an die Firma: ' . $euro($summen['rueckzahlung']), 11, true);
        } elseif ((int)$reise['ohne_auszahlung'] === 1) {
            $schreiben('Keine Auszahlung (vom Inhaber selbst getragen).', 11, true);
        } else {
            $schreiben('Auszuzahlen: ' . $euro($summen['auszahlung']), 11, true);
        }
        if ($reise['freigegeben_am'] !== null) {
            $pdf->moveDown(12);
            $schreiben('Freigegeben am ' . date('d.m.Y', strtotime((string)$reise['freigegeben_am'])) . ' von ' . $reise['freigegeben_name']
                . ((int)$reise['selbst_freigegeben'] === 1 ? ' (selbst freigegeben)' : ''));
        }
        return $pdf->alsString();
    }

    /** Alle eingereichten und freigegebenen Abrechnungen, deren Reise im Zeitraum endet. */
    public function csv(string $von, string $bis): string
    {
        $reisen = new Reisen($this->pdo, $this->orgId, $this->benutzerId, true);
        $aus = fopen('php://temp', 'r+');
        fputcsv($aus, ['Nummer', 'Person', 'Personenart', 'Anlass', 'Ziel', 'Beginn', 'Ende', 'Status', 'Gesamt', 'Von der Firma bezahlt', 'Vorschuss',
            'Auszahlung', 'Rückzahlung', 'Freigegeben am', 'Erstattet am'], ';', '"', '');
        $datum = static fn(?string $d): string => $d !== null ? date('d.m.Y', strtotime($d)) : '';
        foreach (array_reverse($reisen->liste(['von' => $von, 'bis' => $bis])) as $r) {
            if ($r['status'] === 'entwurf') {
                continue;
            }
            $s = ReiseRechner::summen($reisen->posten((int)$r['id']), (int)$r['vorschuss_cent']);
            $felder = [(string)$r['nummer'], $r['person_name'], Reisen::PERSONENARTEN[$r['personenart']], $r['anlass'], $r['ziel'], $datum($r['beginn']), $datum($r['ende']),
                Reisen::STATUS[$r['status']], Geld::format($s['gesamt']), Geld::format($s['firma']), Geld::format((int)$r['vorschuss_cent']),
                Geld::format((int)$r['ohne_auszahlung'] === 1 ? 0 : $s['auszahlung']), Geld::format($s['rueckzahlung']), $datum($r['freigegeben_am']), $datum($r['erstattet_am'])];
            // Tabellenprogramme sollen Eingaben wie „=…“ nicht als Formel ausführen
            fputcsv($aus, array_map(fn($f) => preg_match('/^[=+\-@\t]/', (string)$f) ? "'" . $f : $f, $felder), ';', '"', '');
        }
        rewind($aus);
        return "\xEF\xBB\xBF" . stream_get_contents($aus);
    }
}
