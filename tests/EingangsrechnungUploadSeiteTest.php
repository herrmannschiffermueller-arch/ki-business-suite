<?php
// „Rechnung erfassen“ bietet den Datei-Upload selbst an; er geht an „Rechnung hochladen“ (E-Rechnung, KI-Frage)
$pdo = Db::get();
[$o, $u] = testOrg($pdo, 'er-upload', 'euer');
$pdo->exec("UPDATE kbs_benutzer SET passwort_wechseln = 0 WHERE org_id = $o");

$seite = function (array $get = []) use ($o, $u): string {
    $auftrag = tempnam(sys_get_temp_dir(), 'kbs');
    file_put_contents($auftrag, json_encode(['db' => KBS_TEST_DB, 'benutzer' => $u, 'org' => $o, 'seite' => 'eingangsrechnungen/bearbeiten.php', 'get' => $get, 'post' => [], 'belege' => sys_get_temp_dir()]));
    $p = proc_open([PHP_BINARY, __DIR__ . '/seite-kind.php', $auftrag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $aus = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
    proc_close($p);
    unlink($auftrag);
    pruefe(str_contains($aus, '@@STATUS {"code":200') && !preg_match('/(Fatal error|Warning:|Deprecated:|Notice:|Uncaught)/', $aus), 'Seite ohne Fehler');
    return $aus;
};
$upload = fn(string $html): bool => str_contains($html, 'type="file"') && str_contains($html, 'enctype="multipart/form-data"')
    && preg_match('#<form[^>]+action="[^"]*eingangsrechnungen/hochladen\.php"#', $html) === 1 && str_contains($html, 'value="hochladen"');

pruefe($upload($seite()), 'Neue Rechnung, noch ohne Lieferanten: Datei-Upload vorhanden');
$lid = (new Lieferanten($pdo, $o))->anlegen(['firmenname' => 'Upload GmbH']);
$html = $seite();
pruefe($upload($html) && str_contains($html, 'id="f-rohtext"'), 'Mit Lieferanten: Upload und Formular');
$datei = (new EingangsrechnungDateien($pdo, $o))->speichern($u, '%PDF-1.4 test', 'r.pdf');
pruefe(!str_contains($seite(['datei' => $datei]), 'type="file"'), 'Schon hochgeladen: kein zweiter Upload');
$id = (new Eingangsrechnungen($pdo, $o))->speichern(null, ['kontakt_id' => $lid, 'rechnungsnummer' => 'U-1', 'datum' => date('Y-m-d'), 'netto' => '10,00', 'ust_satz' => '19']);
pruefe(!str_contains($seite(['id' => $id]), 'type="file"'), 'Beim Bearbeiten: kein Upload');
