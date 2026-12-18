<?php
// Dokumentensuche: Datenexport nimmt Dokumente samt Archivdatei mit (Abschnitte und Index nicht); Löschen einer Organisation
// (Plattform-Verwaltung, Kündigung, Sofort-Löschung) entfernt Dokumente, Abschnitte, Index und Archivdateien; Löschprotokoll ohne Inhalte
$pdo = Db::get();
$pw = 'Geheim-Wort-1';
$pl = new Plattform($pdo);

$entpacken = static function (string $pfad): string {
    $roh = (string)file_get_contents($pfad);
    $alles = '';
    for ($i = 0; substr($roh, $i, 4) === "PK\x03\x04";) {
        $k = unpack('Vsig/vv/vf/vm/vt/vd/Vcrc/Vc/Vu/vn/ve', substr($roh, $i, 30));
        $daten = substr($roh, $i + 30 + $k['n'] + $k['e'], $k['c']);
        $alles .= $k['m'] === 8 ? (string)gzinflate($daten) : $daten;
        $i += 30 + $k['n'] + $k['e'] + $k['c'];
    }
    return $alles;
};
$datei = function (string $name, string $inhalt): array {
    $tmp = tempnam(sys_get_temp_dir(), 'kbsdok');
    file_put_contents($tmp, $inhalt);
    return ['name' => $name, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($inhalt)];
};
/** Organisation mit einem gelesenen Dokument und einem veröffentlichten Artikel. */
$aufbauen = function (string $kuerzel, string $marke) use ($pdo, $datei): array {
    [$org, $admin] = testOrg($pdo, $kuerzel);
    Apps::paketeSpeichern($pdo, $org, ['komplett']);
    $w = new Wissen($pdo, $org, $admin);
    $kat = $w->kategorieSpeichern(null, 'Allgemein', 'alle');
    $d = new WissenDokumente($pdo, $org, $admin);
    $id = $d->hinzufuegen($kat, $datei('anweisung.txt', 'Die Anweisung mit der Marke ' . $marke . ' gilt für alle Standorte.'), false);
    $art = $w->artikelAnlegen($kat, 'Hausordnung', 'Artikeltext mit ' . $marke . '.', '');
    $w->veroeffentlichen($w->artikel($art)['offene_fassung']['id']);
    $d->verarbeiten();
    $pfad = Archiv::fuerWissen($pdo, $org, $admin)->absoluterPfad((string)$pdo->query('SELECT a.datei FROM kbs_wissen_dokumente d JOIN kbs_archiv a ON a.id = d.archiv_id WHERE d.id = ' . $id)->fetchColumn());
    return [$org, $admin, $id, (string)$pfad];
};
$anzahl = fn(string $tabelle, int $org) => (int)$pdo->query("SELECT COUNT(*) FROM $tabelle WHERE org_id = $org")->fetchColumn();

[$orgA, $adminA, $idA, $dateiA] = $aufbauen('wdl-a', 'Zebramarke');
[$orgB, , , $dateiB] = $aufbauen('wdl-b', 'Giraffenmarke');
pruefe($anzahl('kbs_wissen_dokumente', $orgA) === 1 && $anzahl('kbs_wissen_abschnitte', $orgA) >= 2 && $anzahl('kbs_wissen_abschnitt_index', $orgA) > 5 && is_file($dateiA), 'Ausgangslage: Dokument, Abschnitte, Index und Archivdatei');

// ---------- Datenexport ----------
$e = OrgExport::fuerAdministrator($pdo, $orgA, $adminA, $pw);
$inhalt = $entpacken($e['pfad']);
pruefe(str_contains($inhalt, 'kbs_wissen_dokumente') && str_contains($inhalt, 'anweisung.txt'), 'Export enthält die Dokumente (Tabelle und Dateiname)');
pruefe(str_contains($inhalt, 'Die Anweisung mit der Marke Zebramarke gilt für alle Standorte.'), 'Export enthält die Archivdatei des Dokuments im Klartext');
pruefe(!str_contains($inhalt, 'kbs_wissen_abschnitt') && !str_contains($inhalt, 'Giraffenmarke'), 'Export enthält weder Abschnitte noch Index noch Daten anderer Organisationen');
@unlink($e['pfad']);
pruefe(!in_array('kbs_wissen_dokumente', OrgExport::GLOBAL, true) && in_array('kbs_wissen_dokumente', (new OrgExport($pdo, $orgA))->tabellen(), true)
    && !array_intersect(['kbs_wissen_abschnitte', 'kbs_wissen_abschnitt_index'], (new OrgExport($pdo, $orgA))->tabellen()), 'Tabellenliste des Exports');

// ---------- Löschen der Organisation ----------
$pdo->exec('DELETE FROM kbs_loeschprotokoll');
$pl->loeschen($orgA);
pruefe($anzahl('kbs_wissen_dokumente', $orgA) === 0 && $anzahl('kbs_wissen_abschnitte', $orgA) === 0 && $anzahl('kbs_wissen_abschnitt_index', $orgA) === 0, 'Löschen: Dokumente, Abschnitte und Index der Organisation entfallen');
pruefe(!is_file($dateiA), 'Löschen: Archivdatei des Dokuments entfernt');
pruefe($anzahl('kbs_wissen_dokumente', $orgB) === 1 && $anzahl('kbs_wissen_abschnitte', $orgB) >= 2 && is_file($dateiB), 'Andere Organisation bleibt unberührt');
$protokollText = json_encode($pdo->query('SELECT * FROM kbs_loeschprotokoll')->fetchAll(), JSON_UNESCAPED_UNICODE);
pruefe(!str_contains($protokollText, 'Zebramarke') && !str_contains($protokollText, 'anweisung.txt') && !str_contains($protokollText, 'Hausordnung'), 'Löschprotokoll ohne Dokumentnamen und Inhalte');

// ---------- Sofort-Löschung (Konto ohne Pakete) ----------
Apps::paketeSpeichern($pdo, $orgB, []);
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben', testzeitraum = 0, freigegeben_am = '2026-10-01 09:00:00' WHERE id = ?")->execute([$orgB]);
$ergebnis = $pl->sofortLoeschen($orgB, 'LÖSCHEN', 'betreiber.eins', strtotime('2026-12-07 10:00:00'));
pruefe($pl->organisation($orgB) === null && $anzahl('kbs_wissen_dokumente', $orgB) === 0 && $anzahl('kbs_wissen_abschnitte', $orgB) === 0 && $anzahl('kbs_wissen_abschnitt_index', $orgB) === 0 && !is_file($dateiB),
    'Sofort-Löschung: Dokumente, Abschnitte, Index und Archivdatei entfernt');
