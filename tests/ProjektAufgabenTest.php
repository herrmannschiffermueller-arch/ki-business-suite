<?php
// Projektaufgaben: Phase „Abnahme“, Beginn und Ende (faellig_am ist das Ende und bleibt die Frist für Überfälligkeit, Kalender und Workflows)
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'aufgaben', 'euer');
$p = new Projekte($pdo, $org);
$projekt = $p->speichern(null, ['name' => 'Fassade']);

pruefe(array_keys(Projekte::AUFGABEN_STATUS) === ['offen', 'in_arbeit', 'abnahme', 'erledigt'], 'Abnahme steht zwischen „In Arbeit“ und „Erledigt“');
$id = $p->aufgabeSpeichern(null, ['projekt_id' => $projekt, 'titel' => 'Planung', 'beginn_am' => '2026-12-28', 'faellig_am' => '2027-01-08', 'zustaendig_id' => $admin]);
$a = $p->aufgabe($id);
pruefe($a['beginn_am'] === '2026-12-28' && $a['faellig_am'] === '2027-01-08', 'Beginn und Ende gespeichert');
$p->aufgabeStatus($id, 'abnahme');
pruefe($p->aufgabe($id)['status'] === 'abnahme' && count($p->aufgaben($projekt, null, true)) === 1, 'In Abnahme gilt die Aufgabe noch als offen');
pruefe((int)$p->nachId($projekt)['erledigt'] === 0, 'In Abnahme zählt sie nicht als erledigt');

$basis = ['projekt_id' => $projekt, 'titel' => 'Planung', 'status' => 'abnahme'];
erwarteFehler(fn() => $p->aufgabeSpeichern($id, ['beginn_am' => '2027-01-09', 'faellig_am' => '2027-01-08'] + $basis), 'Ende', 'Ende vor dem Beginn abgelehnt');
$p->aufgabeSpeichern($id, ['beginn_am' => '2027-01-08', 'faellig_am' => '2027-01-08'] + $basis);
pruefe($p->aufgabe($id)['beginn_am'] === '2027-01-08', 'Beginn und Ende am selben Tag');
$p->aufgabeSpeichern($id, ['faellig_am' => '2027-01-10'] + $basis);
pruefe($p->aufgabe($id)['beginn_am'] === '2027-01-08', 'Ohne Angabe bleibt der Beginn erhalten');
$p->aufgabeSpeichern($id, ['beginn_am' => '', 'faellig_am' => ''] + $basis);
$a = $p->aufgabe($id);
pruefe($a['beginn_am'] === null && $a['faellig_am'] === null, 'Beide Angaben lassen sich leeren');

foreach (array_keys(Projekte::AUFGABEN_STATUS) as $status) {
    $p->aufgabeSpeichern($id, ['status' => $status] + $basis);
    pruefe($p->aufgabe($id)['status'] === $status, "Status „{$status}“ über das Formular gesetzt");
}
erwarteFehler(fn() => $p->aufgabeSpeichern($id, ['status' => 'fertig'] + $basis), 'Ungültiger Status', 'Unbekannter Status abgelehnt');

pruefe(Projekte::zeitraum(['beginn_am' => '2026-12-28', 'faellig_am' => '2027-01-08']) === '28.12.2026 – 08.01.2027', 'Anzeige mit Beginn und Ende');
pruefe(Projekte::zeitraum(['beginn_am' => '2026-12-28', 'faellig_am' => '2026-12-28']) === '28.12.2026', 'Anzeige für einen Tag');
pruefe(Projekte::zeitraum(['beginn_am' => '2026-12-28', 'faellig_am' => null]) === 'ab 28.12.2026' && Projekte::zeitraum(['beginn_am' => null, 'faellig_am' => '2027-01-08']) === 'bis 08.01.2027'
    && Projekte::zeitraum(['beginn_am' => null, 'faellig_am' => null]) === '', 'Anzeige mit nur einer oder keiner Angabe');
