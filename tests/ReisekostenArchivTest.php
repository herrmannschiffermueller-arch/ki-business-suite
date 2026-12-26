<?php
// Reisekosten: PDF, Ablage ins Archiv mit Sichtbarkeit nur für Administratoren, CSV-Liste
declare(strict_types=1);
$pdo = Db::get();
Mail::$abfangen = fn() => null;
$belegOrdner = sys_get_temp_dir() . '/kbs-reise-archiv-test-' . getmypid();
ReiseBelege::setzeBasis($belegOrdner);
$daten = ['anlass' => 'Messe', 'ziel' => 'Nürnberg', 'beginn' => '2026-03-02T07:00', 'ende' => '2026-03-04T18:00', 'land' => 'DE', 'personenart' => 'unternehmer'];

[$org, $admin] = testOrg($pdo, 'rkarch', 'euer');
$reisen = new Reisen($pdo, $org, $admin, true);
$ablauf = new ReiseAblauf($pdo, $org, $admin, true);
$ablage = new ReiseAblage($pdo, $org, $admin);
$anlegen = function (string $marke) use ($reisen, $ablauf, $daten): array {
    $id = $reisen->speichern(null, $daten);
    $p = $reisen->postenSpeichern($id, null, ['art' => 'bahn', 'datum' => '2026-03-02', 'betrag' => '90,00', 'text' => '=1+1']);
    $reisen->belegSpeichern($id, $p, "%PDF-1.4\n%A $marke\n%%EOF\n", 'a.pdf');
    $reisen->belegSpeichern($id, $p, "%PDF-1.4\n%B $marke\n%%EOF\n", 'b.pdf');
    $ablauf->einreichen($id);
    return [$id, $p];
};
$eintraege = fn() => (int)$pdo->query("SELECT COUNT(*) FROM kbs_archiv WHERE org_id = $org AND quelle = 'reisekosten'")->fetchColumn();
$aufPlatte = function () use ($org): int {
    $ordner = Archiv::basis() . '/' . $org;
    return is_dir($ordner) ? count(array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ordner, FilesystemIterator::SKIP_DOTS))), fn($f) => $f->isFile())) : 0;
};

[$id, $pid] = $anlegen('eins');
$ablauf->kuerzen($id, $pid, '80,00', 'Sitzplatz nicht erstattet');
$ablauf->freigeben($id, $ablauf->stand($id));
$archiv = new Archiv($pdo, $org, $admin);
pruefe($eintraege() === 3, 'PDF und je Beleg ein Eintrag');
$alle = $archiv->zuBezug('reise', $id, true);
pruefe(count($alle) === 3 && $archiv->zuBezug('reise', $id, false) === [], 'Mitgliedersicht findet nichts');
pruefe($archiv->suchen(['quelle' => 'reisekosten'], false)['gesamt'] === 0 && $archiv->suchen(['quelle' => 'reisekosten'], true)['gesamt'] === 3, 'Archivsuche nur für Administratoren');
$pdfEintrag = $archiv->finden((int)$reisen->nachId($id)['archiv_id'], true);
pruefe($pdfEintrag !== null && $pdfEintrag['dokumentart'] === 'buchungsbeleg' && $pdfEintrag['aufbewahren_bis'] === '2034-12-31', 'Buchungsbeleg, acht Jahre');
$pdf = (string)$archiv->inhalt($pdfEintrag);
$in = fn(string $t) => str_contains($pdf, mb_convert_encoding($t, 'Windows-1252', 'UTF-8'));
pruefe($in($reisen->nachId($id)['nummer']) && $in('Sitzplatz nicht erstattet') && $in('selbst freigegeben') && $in('80,00') && $in('90,00'), 'PDF: Nummer, Kürzungsgrund, selbst freigegeben');

$ablauf->aufheben($id, 'neu');
$ablauf->einreichen($id);
$ablauf->freigeben($id, $ablauf->stand($id));
pruefe($eintraege() === 4 && (int)$reisen->nachId($id)['archiv_id'] !== (int)$pdfEintrag['id'], 'Neue PDF-Version, Belege nicht doppelt');

[$kaputt] = $anlegen('zwei');
$pfade = glob("$belegOrdner/$org/*.bin");
$letzter = $pdo->query("SELECT datei FROM kbs_reise_belege WHERE org_id = $org ORDER BY id DESC LIMIT 1")->fetchColumn();
rename("$belegOrdner/$org/$letzter", "$belegOrdner/$org/$letzter.weg");
$vorher = [$eintraege(), $aufPlatte()];
erwarteFehler(fn() => $ablauf->freigeben($kaputt, $ablauf->stand($kaputt)), 'Beleg', 'Fehlender Beleg bricht die Freigabe ab');
pruefe($reisen->nachId($kaputt)['status'] === 'eingereicht' && [$eintraege(), $aufPlatte()] === $vorher, 'Keine Einträge, keine Dateien, Status unverändert');
rename("$belegOrdner/$org/$letzter.weg", "$belegOrdner/$org/$letzter");

pruefe(Archiv::uploadGesperrt('reise') && Archiv::uploadGesperrt('vertrag') && !Archiv::uploadGesperrt('rechnung'), 'Kein freier Upload zur Reise');

$csv = $ablage->csv('2026-01-01', '2026-12-31');
pruefe(str_starts_with($csv, "\xEF\xBB\xBF") && str_contains($csv, 'Nummer;Person;') && str_contains($csv, '80,00') && substr_count(trim($csv), "\n") === 2, 'CSV mit BOM und Semikolon');
pruefe(trim($ablage->csv('2025-01-01', '2025-12-31'), "\xEF\xBB\xBF\r\n") !== '' && substr_count(trim($ablage->csv('2025-01-01', '2025-12-31')), "\n") === 0, 'Außerhalb des Zeitraums nur die Kopfzeile');

$pdo->exec("UPDATE kbs_organisationen SET apps_aus = 'archiv' WHERE id = $org");
[$ohne] = $anlegen('drei');
$vorher = $eintraege();
$ablauf->freigeben($ohne, $ablauf->stand($ohne));
pruefe($eintraege() === $vorher && $reisen->nachId($ohne)['status'] === 'freigegeben', 'Ohne Archiv-App kein Eintrag');
pruefe(str_starts_with($ablage->pdf($reisen->nachId($ohne), $reisen->posten($ohne)), '%PDF'), 'PDF auch ohne Archiv-App');

ReiseBelege::dateienDerOrganisationLoeschen($org);
@rmdir($belegOrdner);
ReiseBelege::setzeBasis(null);
Mail::$abfangen = null;
