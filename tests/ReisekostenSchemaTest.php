<?php
// Reisekosten: App in beiden Paketen, Tabellen, Nachrüsten bei Bestandskunden, Einordnung in Sicherung und Export
declare(strict_types=1);
$pdo = Db::get();
$tabellen = ['kbs_reisen', 'kbs_reise_posten', 'kbs_reise_belege', 'kbs_reise_einstellungen'];

pruefe(in_array('reisekosten', Apps::PAKETE['komplett'][2], true) && in_array('reisekosten', Apps::PAKETE['verein'][2], true), 'Reisekosten in beiden Paketen');
pruefe(isset(Apps::SCHALTBAR['reisekosten']) && Apps::braucht('reisekosten') === [], 'Schaltbare App ohne Voraussetzungen');

[$ohne] = testOrg($pdo, 'rkohne', 'euer');
[$mit] = testOrg($pdo, 'rkmit', 'euer');
$pdo->exec("UPDATE kbs_organisationen SET paket = NULL, apps_aus = '' WHERE id = $ohne");
Apps::paketeSpeichern($pdo, $mit, ['komplett']);
$pdo->exec('DROP TABLE kbs_reise_belege, kbs_reise_posten, kbs_reise_einstellungen, kbs_reisen');
Db::nachruesten($pdo);
$aus = fn(int $o) => explode(',', (string)$pdo->query("SELECT apps_aus FROM kbs_organisationen WHERE id = $o")->fetchColumn());
pruefe(in_array('reisekosten', $aus($ohne), true), 'Bestandskunde ohne Paket: App abgeschaltet');
pruefe(!in_array('reisekosten', $aus($mit), true), 'Bestandskunde mit Paket: App an');
Db::nachruesten($pdo);
pruefe(count(array_keys($aus($ohne), 'reisekosten', true)) === 1, 'Zweites Nachrüsten trägt nichts doppelt ein');

foreach ($tabellen as $t) {
    pruefe(in_array($t, Datensicherung::SICHERN, true), "$t wird gesichert");
}
pruefe(Tresor::SPALTEN['kbs_reisen'] === ['person_name', 'iban', 'anlass', 'ziel', 'grund', 'freigegeben_name'], 'Persönliche Angaben der Reise verschlüsselt');
pruefe(Db::SCHEMA_STAND === '2026-12-29-ueberweisungen-3', 'Schema-Stand angehoben');
