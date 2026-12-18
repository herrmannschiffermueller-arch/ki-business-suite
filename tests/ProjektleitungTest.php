<?php
// Projektleitung: nur echte Personen (aktive Benutzer und Personal); Seitenkopf überschreibt keine Auswahllisten
$pdo = Db::get();

// Seitenkopf wird von den Seiten eingebunden: eine dort gesetzte Variable $benutzer würde deren Auswahlliste ersetzen
pruefe(!preg_match('/\$benutzer\b/', (string)file_get_contents(__DIR__ . '/../includes/kopf.php')), 'Der Seitenkopf verwendet die Variable $benutzer nicht');

[$o, $admin] = testOrg($pdo, 'leitung', 'euer');
$personal = new Personal($pdo, $o);
$basis = ['eintritt' => '2020-01-01', 'urlaubstage' => '30', 'wochenstunden' => '40', 'arbeitstage' => [1, 2, 3, 4, 5]];
$mia = $personal->mitarbeiterSpeichern(null, ['vorname' => 'Mia', 'nachname' => 'Werk'] + $basis);
$weg = $personal->mitarbeiterSpeichern(null, ['vorname' => 'Otto', 'nachname' => 'Weg', 'austritt' => '2021-12-31'] + $basis);
$doppelt = $personal->mitarbeiterSpeichern(null, ['vorname' => 'Ada', 'nachname' => 'Admin', 'benutzer_id' => $admin] + $basis);

$p = new Projekte($pdo, $o);
$auswahl = $p->leitungAuswahl();
pruefe(($auswahl[$admin] ?? '') === 'Admin leitung', 'Aktive Benutzer stehen in der Auswahl');
pruefe(($auswahl['m:' . $mia] ?? '') === 'Mia Werk (Personal)', 'Mitarbeiter ohne Benutzerkonto stehen in der Auswahl');
pruefe(!isset($auswahl['m:' . $weg]), 'Ausgeschiedene Mitarbeiter fehlen');
pruefe(!isset($auswahl['m:' . $doppelt]) && count($auswahl) === 2, 'Wer schon als Benutzer da ist, steht nicht doppelt drin');

$id = $p->speichern(null, ['name' => 'Umbau', 'leitung_id' => 'm:' . $mia]);
$x = $p->nachId($id);
pruefe($x['leitung'] === 'Mia Werk' && $x['leitung_id'] === null && (int)$x['leitung_mitarbeiter_id'] === $mia, 'Mitarbeiter als Projektleitung gespeichert und angezeigt');
pruefe(count($p->liste('', 'Mia Werk')) === 1, 'Die Suche findet das Projekt über die Projektleitung');
$p->speichern($id, ['name' => 'Umbau Halle']);
pruefe($p->nachId($id)['leitung'] === 'Mia Werk', 'Speichern ohne Angabe lässt die Projektleitung stehen');
$p->speichern($id, ['name' => 'Umbau Halle', 'leitung_id' => (string)$admin]);
$x = $p->nachId($id);
pruefe($x['leitung'] === 'Admin leitung' && $x['leitung_mitarbeiter_id'] === null, 'Wechsel auf einen Benutzer');
$p->speichern($id, ['name' => 'Umbau Halle', 'leitung_id' => '']);
$x = $p->nachId($id);
pruefe((string)($x['leitung'] ?? '') === '' && $x['leitung_id'] === null && $x['leitung_mitarbeiter_id'] === null, 'Projektleitung entfernt');

[$o2] = testOrg($pdo, 'leitung-2', 'euer');
erwarteFehler(fn() => (new Projekte($pdo, $o2))->speichern(null, ['name' => 'Fremd', 'leitung_id' => 'm:' . $mia]), 'Projektleitung', 'Mitarbeiter einer fremden Organisation abgelehnt');
erwarteFehler(fn() => $p->speichern(null, ['name' => 'Unsinn', 'leitung_id' => 'freigegeben_am']), 'Projektleitung', 'Unsinnige Auswahl abgelehnt');
