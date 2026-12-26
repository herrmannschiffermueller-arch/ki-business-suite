<?php
declare(strict_types=1);

/**
 * Geschäftsbrief als PDF nach DIN 5008 Form B (passend für das Fensterkuvert). Maße in mm ab Blattoberkante bzw.
 * linker Kante. Aussehen und Fußzeile kommen aus der Briefvorlage, die Unterschrift nur beim Verfasser selbst.
 *
 * Die Versandfassung für die Briefdienste ($versand) bettet die Schriften ein und hält die Sperrzonen von Pingen ein
 * (die strengeren der beiden Dienste): Seite 1 bleibt zwischen 20/40 und 109,5/87,5 mm bis auf die Anschrift frei,
 * ringsum 5 mm und unten links 15 mm. Deshalb ohne Kopfband, Absenderzeile und Faltmarken; Briefpapier wird beschnitten.
 */
final class BriefPdf
{
    private const PT = 2.834645; // 1 mm in PDF-Punkten
    public const SCHRIFTEN = 'assets/fonts/pdf';

    public static function dateiname(array $brief): string
    {
        return Archiv::sichererDateiname('Brief-' . $brief['datum'] . '-' . (trim($brief['betreff']) !== '' ? trim($brief['betreff']) : 'ohne Betreff') . '.pdf');
    }

    public static function erzeugen(PDO $pdo, array $org, array $brief, int $handelnder, bool $versand = false): string
    {
        $verfasser = (int)($brief['benutzer_id'] ?? 0);
        $name = '';
        if ($verfasser > 0) {
            $stmt = $pdo->prepare('SELECT name FROM kbs_benutzer WHERE id = ? AND org_id = ?');
            $stmt->execute([$verfasser, (int)$org['id']]);
            $name = (string)$stmt->fetchColumn();
        }
        $bild = !empty($brief['unterschrift']) && $verfasser === $handelnder ? Unterschrift::tempPfad($pdo, (int)$org['id'], $verfasser) : null;
        return self::zeichnen($pdo, $org, $brief, (new BriefVorlage($pdo, (int)$org['id']))->laden(), $name, $bild, $versand);
    }

    /** Musterbrief für die Vorschau der Briefvorlage, ohne Unterschriftbild. */
    public static function muster(PDO $pdo, array $org, array $vorlage): string
    {
        return self::zeichnen($pdo, $org, [
            'datum' => date('Y-m-d'), 'empfaenger' => "Musterfirma GmbH\nFrau Erika Mustermann\nMusterstraße 1\n12345 Musterstadt",
            'betreff' => 'Musterbrief zur Ansicht', 'anrede' => 'Sehr geehrte Frau Mustermann,',
            'text' => "so sieht ein Geschäftsbrief mit eurer Briefvorlage aus. Anschrift und Absenderzeile liegen im Fenster des Umschlags.\n\n"
                . 'Dieser Absatz zeigt Schriftgröße und Zeilenabstand.',
            'gruss' => '', 'ihr_zeichen' => 'EM-1', 'unser_zeichen' => 'XY-2', 'ansprechperson' => 'Max Beispiel', 'telefon' => (string)$org['telefon'],
        ], array_replace(BriefVorlage::standard(), $vorlage), 'Max Beispiel', null);
    }

    private static function zeichnen(PDO $pdo, array $org, array $brief, array $v, string $verfasser, ?string $unterschrift, bool $versand = false): string
    {
        $mm = fn(float $wert): float => $wert * self::PT;
        $oben = fn(float $wert): float => 842 - $wert * self::PT;
        $faktor = ['klein' => 0.9, 'gross' => 1.1][$v['schrift']] ?? 1.0;
        $g = fn(float $wert): float => round($wert * $faktor, 2);
        $farben = Themen::werte((string)$org['thema'], $org['thema_primaer'], $org['thema_akzent']);
        $ablage = new BriefPapier($pdo, (int)$org['id']);
        $papier = $v['briefpapier_seite1'] === null ? null : $ablage->pfad((int)$v['briefpapier_seite1']);
        $papierFolge = $papier === null || $v['briefpapier_folge'] === null ? null : $ablage->pfad((int)$v['briefpapier_folge']);
        $mitFuss = $papier === null || $v['fusszeile'];
        $linienY = $papier === null ? 92.0 : $v['rand_unten'] * self::PT + 48;
        $grenze = $mitFuss ? $linienY + 16 : $v['rand_unten'] * self::PT;
        $links = $mm(25);
        $rechts = $mm(190);
        $breite = $rechts - $links;

        $pdf = new MinimalPdf();
        if ($versand) {
            $pdf->schriftenEinbetten(KBS_WURZEL . '/' . self::SCHRIFTEN);
        }
        $pdf->addPage();
        // Versandfassung: Briefpapier nur innerhalb der Ränder, auf Seite 1 nicht in der Sperrzone
        $blatt = function (string $bild, bool $erste) use ($pdf, $versand, $mm, $oben): void {
            if ($versand) {
                $pdf->beschneidenBeginn([
                    [$mm(5), $mm(5), 595 - $mm(10), 842 - $mm(10)],
                    [$mm(5), $mm(5), $mm(10), $mm(10)],
                    ...($erste ? [[$mm(20), $oben(87.5), $mm(89.5), $mm(47.5)]] : []),
                ]);
            }
            $pdf->bild($bild, 0, 0, 595, 842);
            if ($versand) {
                $pdf->beschneidenEnde();
            }
        };
        if ($papier !== null) {
            $blatt($papier, true);
        } else {
            if ($v['kopfband'] && !$versand) {
                $pdf->farbFlaeche(0, 806, 595, 36, $farben['primaer']);
                $pdf->farbFlaeche(0, 803, 595, 3, $farben['akzent']);
            }
            $logo = $v['logo'] === 'aus' ? null : Logo::pfad($org['logo_datei']);
            $logoLinks = false;
            $info = $logo !== null ? @getimagesize($logo) : false;
            if ($info !== false && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) && $info[0] * $info[1] <= 800000) {
                try {
                    $b = min(150.0, 46.0 * $info[0] / $info[1]);
                    $h = $b * $info[1] / $info[0];
                    $pdf->bild($logo, $v['logo'] === 'links' ? $links : $rechts - $b, 742, $b, $h);
                    $logoLinks = $v['logo'] === 'links';
                } catch (Throwable) {
                    $logoLinks = false;
                }
            }
            if ($v['kopfband']) {
                $pdf->textFarbe($versand ? '#1f2430' : Themen::textFarbe($farben['primaer']));
                $hoehe = $versand ? 808 : 819;
                $logoLinks ? $pdf->textRechts((string)$org['name'], $rechts, $hoehe, $g(12), true) : $pdf->text((string)$org['name'], $links, $hoehe, $g(12), true);
            }
        }

        if ($v['absenderzeile'] && !$versand) {
            $pdf->textFarbe('#6b7280');
            // Passt die Zeile nicht ins Fenster: kleiner setzen, notfalls kürzen
            $absender = implode(' · ', array_filter([$org['name'], $org['strasse'], trim($org['plz'] . ' ' . $org['ort'])]));
            $groesse = max(5.5, min(7.0, 7.0 * Briefe::ANSCHRIFT_BREITE / max(1.0, $pdf->breite($absender, 7))));
            while ($pdf->breite($absender, $groesse) > Briefe::ANSCHRIFT_BREITE) {
                $absender = rtrim(mb_substr($absender, 0, -2)) . '…';
            }
            $pdf->text($absender, $links, $oben(60), $groesse);
            $pdf->linie($links, $oben(61.2), $links + $mm(80), $oben(61.2));
        }
        $pdf->textFarbe('#1f2430');
        foreach (explode("\n", (string)$brief['empfaenger']) as $i => $zeile) {
            // In der Versandfassung höher: sechs Zeilen müssen über 85,5 mm enden
            $pdf->text($zeile, $links, $oben(($versand ? 63.5 : 66.5) + 4.23 * $i), Briefe::ANSCHRIFT_GROESSE);
        }

        $yInfo = $oben(53);
        foreach (['ihr_zeichen' => 'Ihr Zeichen', 'unser_zeichen' => 'Unser Zeichen', 'ansprechperson' => 'Ansprechperson', 'telefon' => 'Telefon', 'datum' => 'Datum'] as $s => $titel) {
            $wert = $s === 'datum' ? datumDe($brief['datum']) : trim((string)($brief[$s] ?? ''));
            if ($wert === '') {
                continue;
            }
            foreach ($pdf->umbrechen("$titel: $wert", $rechts - $mm(125), 9) as $z) {
                $pdf->text($z, $mm(125), $yInfo, 9);
                $yInfo -= 12;
            }
        }

        $y = $oben(103.5);
        $neueSeite = function () use ($pdf, &$y, $papierFolge, $oben, $v, $blatt): void {
            $pdf->addPage();
            if ($papierFolge !== null) {
                $blatt($papierFolge, false);
            }
            $pdf->textFarbe('#1f2430');
            $y = $oben($v['rand_oben']);
        };
        $schreiben = function (string $text, bool $fett = false, float $anteil = 1.0) use ($pdf, &$y, $neueSeite, $grenze, $links, $breite, $g): void {
            foreach ($pdf->umbrechen($text, $breite * $anteil, $g(10.5)) as $z) {
                if ($y < $grenze) {
                    $neueSeite();
                }
                $pdf->text($z, $links, $y, $g(10.5), $fett);
                $y -= $g(14);
            }
        };
        if (trim((string)$brief['betreff']) !== '') {
            $schreiben(trim((string)$brief['betreff']), true, 0.9);
            $y -= $g(14);
        }
        if (trim((string)$brief['anrede']) !== '') {
            $schreiben(trim((string)$brief['anrede']));
            $y -= $g(14);
        }
        if (!Formattext::istFormat((string)$brief['text'])) {
            $schreiben((string)$brief['text']);
        } else {
            // Formatierter Text: Absatz, Überschrift (fett, größer) und Zitat (kursiv, eingerückt) mit Ausrichtung
            foreach (Formattext::bloecke((string)$brief['text']) as $nr => $block) {
                $einzug = $block['art'] === 'zitat' ? $mm(8) : 0;
                $gr = $block['art'] === 'h2' ? $g(12.5) : $g(10.5);
                $zeile = $block['art'] === 'h2' ? $g(16) : $g(14);
                $runs = $block['art'] === 'zitat' ? array_map(static fn(array $r): array => isset($r['br']) ? $r : ['i' => true] + $r, $block['runs']) : $block['runs'];
                if ($nr > 0) {
                    $y -= $block['art'] === 'h2' ? $g(18) : $g(14);
                }
                foreach ($pdf->umbrechenLaeufe($runs, $breite - $einzug, $gr, $block['art'] === 'h2') as $z) {
                    if ($y < $grenze) {
                        $neueSeite();
                    }
                    $pdf->zeichneStuecke($z, $links + $einzug, $breite - $einzug, $y, $gr, $block['a']);
                    $y -= $zeile;
                }
            }
        }

        // Gruß, Platz für die Unterschrift und Name bleiben auf einer Seite
        $platz = $mm(18);
        if ($y - $g(14) - $platz - $g(14) < $grenze) {
            $neueSeite();
        } else {
            $y -= $g(14);
        }
        $pdf->text(trim((string)$brief['gruss']) !== '' ? trim((string)$brief['gruss']) : (string)$v['gruss'], $links, $y, $g(10.5));
        if ($unterschrift !== null && ($info = @getimagesize($unterschrift)) !== false) {
            $b = min($mm(60), $mm(18) * $info[0] / $info[1]);
            $h = $b * $info[1] / $info[0];
            try {
                $pdf->bild($unterschrift, $links, $y - $g(4) - $h, $b, $h);
            } catch (Throwable $ex) {
                error_log('[KBS] Geschäftsbrief, Unterschriftbild: ' . $ex->getMessage());
            }
        }
        $y -= $platz + $g(14);
        if ($verfasser !== '') {
            $pdf->text($verfasser, $links, $y, $g(10.5));
        }

        $fuss = [
            [$org['name'], $org['strasse'], trim($org['plz'] . ' ' . $org['ort']), $org['geschaeftsfuehrung'] !== '' ? 'Vertreten durch ' . $org['geschaeftsfuehrung'] : ''],
            [trim($org['telefon']) !== '' ? 'Telefon: ' . trim($org['telefon']) : '', trim($org['email']) !== '' ? 'E-Mail: ' . trim($org['email']) : '',
                Rechnungen::internetAdresse($org['website']) !== '' ? 'Internet: ' . Rechnungen::internetAdresse($org['website']) : '', $org['handelsregister']],
            [...($v['bankverbindung'] ? [$org['bank'], $org['iban'] !== '' ? 'IBAN ' . trim(chunk_split($org['iban'], 4, ' ')) : '', $org['bic'] !== '' ? 'BIC ' . $org['bic'] : ''] : []),
                $org['steuernummer'] !== '' ? 'St.-Nr. ' . $org['steuernummer'] : ''],
        ];
        for ($s = 0; $s < $pdf->seitenAnzahl(); $s++) {
            $pdf->waehleSeite($s);
            $pdf->textFarbe('#6b7280');
            foreach ($versand ? [] : [105, 148.5, 210] as $marke) {
                $pdf->linie($mm(3), $oben($marke), $mm(7), $oben($marke));
            }
            if ($mitFuss) {
                $pdf->linie($links, $linienY, $rechts, $linienY);
                foreach ($fuss as $sp => $zeilen) {
                    $yy = $linienY - 12;
                    foreach (array_filter($zeilen, fn($z) => trim((string)$z) !== '') as $angabe) {
                        foreach ($pdf->umbrechenAdresse((string)$angabe, $sp < 2 ? 150 : 145, $g(7.5)) as $z) {
                            $pdf->text($z, $links + $sp * 160, $yy, $g(7.5));
                            $yy -= $g(9);
                        }
                    }
                }
            }
            if ($pdf->seitenAnzahl() > 1) {
                $pdf->textRechts('Seite ' . ($s + 1) . ' von ' . $pdf->seitenAnzahl(), $rechts, $mitFuss ? $linienY + 5 : 24, $g(7.5));
            }
        }
        return $pdf->alsString();
    }
}
