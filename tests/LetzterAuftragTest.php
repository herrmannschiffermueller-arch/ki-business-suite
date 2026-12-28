<?php
// Kontaktfeld „Letzter Auftrag am“: speichern, prüfen, per Import setzen und bei vorhandenen Kontakten nachtragen
$pdo = Db::get();
[$o] = testOrg($pdo, 'letzter-auftrag');
$k = new Kontakte($pdo, $o);
$firma = ['typ' => 'firma', 'firmenname' => 'Datum GmbH', 'telefon' => '0981 1', 'kunde' => 1];
$datum = fn(int $id): ?string => $k->nachId($id)['letzter_auftrag_am'];

$id = $k->speichern(null, $firma + ['letzter_auftrag_am' => '2025-10-14']);
pruefe($datum($id) === '2025-10-14', 'Datum gespeichert');
$k->speichern($id, $firma);
pruefe($datum($id) === '2025-10-14', 'Ohne den Schlüssel bleibt das Datum stehen');
$k->speichern($id, $firma + ['letzter_auftrag_am' => '']);
pruefe($datum($id) === null, 'Leeres Feld löscht das Datum');
erwarteFehler(fn() => $k->speichern($id, $firma + ['letzter_auftrag_am' => date('Y-m-d', strtotime('+2 days'))]), 'Zukunft', 'Datum in der Zukunft abgelehnt');
erwarteFehler(fn() => $k->speichern($id, $firma + ['letzter_auftrag_am' => '2025-02-30']), 'Datum', 'Unmögliches Datum abgelehnt');

foreach (['14.10.2025' => '2025-10-14', '4.1.2025' => '2025-01-04', '2025-10-14' => '2025-10-14', '2025-10-14 00:00:00' => '2025-10-14', '30.02.2025' => null, 'gestern' => null, '10/14/2025' => null, '14.10.25' => '2025-10-14', '31.02.25' => null] as $text => $soll) {
    pruefe(KontakteImport::datum((string)$text) === $soll, "Importdatum „{$text}“");
}
foreach (['Letzter Auftrag', 'Letzter Auftrag am', 'Letzte Rechnung'] as $kopf) {
    pruefe(KontakteImport::lesen("Firma;$kopf\nA;14.10.2025\n")['spalten'] === ['firmenname', 'letzter_auftrag_am'], "Spalte „{$kopf}“ erkannt");
}
foreach ([KontakteImport::VORLAGE, KontakteImport::VORLAGE_FIRMEN, KontakteImport::VORLAGE_PERSONEN] as $v) {
    $kopf = explode(';', explode("\r\n", $v)[0]);
    $gleich = array_filter(explode("\r\n", trim($v)), fn($z) => count(explode(';', $z)) !== count($kopf)) === [];
    pruefe(in_array('Letzter Auftrag', $kopf, true) && $gleich, 'Vorlage hat die Spalte, alle Zeilen gleich lang');
}
pruefe(in_array('letzter_auftrag_am', KontakteKi::FELDER, true), 'Auch der KI-Import liefert das Datum');

// Import: neu, vorhanden mit älterem Datum, vorhanden mit jüngerem Datum, unlesbar, doppelt in der Datei
$alt = $k->speichern(null, ['typ' => 'firma', 'firmenname' => 'Alt GmbH', 'telefon' => '0981 2', 'ort' => 'Ansbach', 'letzter_auftrag_am' => '2024-01-01']);
$jung = $k->speichern(null, ['typ' => 'firma', 'firmenname' => 'Jung GmbH', 'letzter_auftrag_am' => '2026-05-01']);
$csv = "Art;Firma;Telefon;Ort;Letzter Auftrag\n"
    . "Firma;Neu GmbH;;;14.10.2025\n"
    . "Firma;Alt GmbH;999;Woanders;03.03.2025\n"
    . "Firma;Jung GmbH;;;03.03.2025\n"
    . "Firma;Kaputt GmbH;;;irgendwann\n"
    . "Firma;Datum GmbH;;;05.05.2025\n"
    . "Firma;Neu GmbH;;;20.11.2025\n"
    . "Firma;Alt GmbH;;;04.04.2025\n"
    . "Firma;Nummer GmbH;;;RE-2025-001\n"
    . "Firma;Morgen GmbH;;;" . date('d.m.Y', strtotime('+40 days')) . "\n";
$p = KontakteImport::pruefen($k, KontakteImport::lesen($csv)['zeilen'], 'firma');
pruefe(array_column($p, 'status') === ['ok', 'datum', 'vorhanden', 'ok', 'datum', 'vorhanden', 'vorhanden', 'ok', 'ok'], 'Status je Zeile: ' . implode(',', array_column($p, 'status')));
pruefe(str_contains($p[3]['grund'], 'irgendwann'), 'Unlesbares Datum wird genannt');
pruefe($p[3]['werte']['letzter_auftrag_am'] === '' && $p[7]['werte']['letzter_auftrag_am'] === '' && $p[8]['werte']['letzter_auftrag_am'] === '', 'Unlesbar oder in der Zukunft: Der Kontakt kommt trotzdem, ohne Datum');
pruefe(KontakteImport::importieren($pdo, $k, $p) === 4, 'Nur neue Kontakte zählen als angelegt');
$neu = array_values(array_filter($k->liste('Neu', 'firma'), fn($f) => $f['firmenname'] === 'Neu GmbH'));
pruefe(count($neu) === 1 && $neu[0]['letzter_auftrag_am'] === '2025-11-20', 'Mehrere Zeilen zum selben Kunden: das jüngste Datum zählt');
pruefe($datum($alt) === '2025-04-04' && $datum($id) === '2025-05-05', 'Vorhandene Kontakte bekommen das jüngere Datum');
$a = $k->nachId($alt);
pruefe($a['telefon'] === '0981 2' && $a['ort'] === 'Ansbach', 'Andere Angaben des vorhandenen Kontakts bleiben');
pruefe($datum($jung) === '2026-05-01', 'Ein jüngeres Datum wird nicht überschrieben');
