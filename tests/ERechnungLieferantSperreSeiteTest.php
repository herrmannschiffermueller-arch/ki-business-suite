<?php
// E-Rechnung in „Rechnung erfassen“: Wer die App „Lieferanten“ nicht nutzen darf, legt darüber keinen Lieferanten an
$pdo = Db::get();
[$org, $u] = testOrg($pdo, 'er-sperre', 'euer');
$pdo->exec("UPDATE kbs_benutzer SET passwort_wechseln = 0, rolle = 'mitglied' WHERE id = $u");
$xml = (string)file_get_contents(__DIR__ . '/daten/ubl-gemischt.xml');
$rechnung = ERechnungUebernahme::erkennen($xml)['rechnung'];
$name = $rechnung['lieferant']['name'];
$datei = (new EingangsrechnungDateien($pdo, $org))->speichern($u, $xml, 'r.xml');
$kontakte = new Kontakte($pdo, $org);
$lieferanten = new Lieferanten($pdo, $org);

$seite = function (array $post) use ($org, $u, $datei): string {
    $auftrag = tempnam(sys_get_temp_dir(), 'kbs');
    file_put_contents($auftrag, json_encode(['db' => KBS_TEST_DB, 'benutzer' => $u, 'org' => $org, 'seite' => 'eingangsrechnungen/bearbeiten.php', 'get' => ['datei' => $datei], 'post' => $post, 'belege' => sys_get_temp_dir()]));
    $p = proc_open([PHP_BINARY, __DIR__ . '/seite-kind.php', $auftrag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $aus = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
    proc_close($p);
    unlink($auftrag);
    pruefe(!preg_match('/(Fatal error|Warning:|Deprecated:|Notice:|Uncaught)/', $aus), 'Seite ohne Fehler');
    return $aus;
};
$felder = ['datei' => $datei, 'kontakt_id' => '0', 'rechnungsnummer' => 'E-1', 'datum' => '2026-12-01', 'netto' => '100,00', 'ust_satz' => '19'];
$rechnungen = fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM kbs_einkauf_eingangsrechnungen WHERE org_id = $org")->fetchColumn();
$firmen = fn(): int => count($kontakte->liste('', 'firma', '', 5000));

pruefe(str_contains($seite([]), 'name="lieferant_neu"'), 'Mit App „Lieferanten“: Häkchen zum Anlegen');
$pdo->exec("UPDATE kbs_benutzer SET apps_gesperrt = 'lieferanten' WHERE id = $u");
$html = $seite([]);
pruefe(!str_contains($html, 'name="lieferant_neu"') && !str_contains($html, 'lieferanten/bearbeiten.php') && str_contains($html, 'name="kontakt_id"'), 'Gesperrt: kein Häkchen, kein Link zum Anlegen, Auswahl bleibt');
$aus = $seite($felder + ['lieferant_neu' => '1']);
pruefe($firmen() === 0 && $rechnungen() === 0 && str_contains($aus, 'nicht freigeschaltet'), 'Gesperrt: Abgeschicktes Häkchen legt nichts an');

// Ein Kunde gleichen Namens bekommt die Rolle Lieferant nicht
$kunde = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => $name, 'kunde' => 1, 'lieferant' => 0]);
$seite(array_merge($felder, ['kontakt_id' => (string)$kunde, 'lieferant_neu' => '1']));
pruefe($lieferanten->lieferant($kunde) === null && $rechnungen() === 0, 'Gesperrt: Ein Kunde wird nicht zum Lieferanten');

// Vorhandene Lieferanten bleiben nutzbar
$lid = $lieferanten->anlegen(['firmenname' => 'Vorhanden GmbH']);
$seite(array_merge($felder, ['kontakt_id' => (string)$lid]));
pruefe($rechnungen() === 1, 'Gesperrt: Mit vorhandenem Lieferanten wird gespeichert');
EingangsrechnungDateien::dateienDerOrganisationLoeschen($org);
