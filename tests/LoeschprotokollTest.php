<?php
// Löschprotokoll der sofort gelöschten Testkonten und Konten ohne Pakete (kbs_loeschprotokoll), Aufbewahrung 3 Jahre
$pdo = Db::get();
$p = new Loeschprotokoll($pdo);
$pdo->exec('DELETE FROM kbs_loeschprotokoll');
$jetzt = strtotime('2026-12-07 10:00:00');
$org = ['id' => 900001, 'kennung' => 'KBS-900001', 'name' => 'Müller & Söhne', 'testzeitraum' => 1, 'freigegeben_am' => '2026-11-01 09:00:00'];

$p->eintragen($org, 'testkonto', 'betreiber.eins', $jetzt);
$z = $p->liste()[0];
pruefe($z['org_name'] === 'Müller & Söhne' && $z['kennung'] === 'KBS-900001' && $z['geloescht_durch'] === 'betreiber.eins'
    && $z['art'] === 'testkonto' && $z['test_bis'] === '2026-12-01 09:00:00' && $z['geloescht_am'] === '2026-12-07 10:00:00', 'Eintrag vollständig');
pruefe(!str_contains((string)$pdo->query('SELECT org_name FROM kbs_loeschprotokoll')->fetchColumn(), 'Müller'), 'Name verschlüsselt');
pruefe(!array_intersect(['admin_name', 'admin_email'], array_keys($z)), 'Keine Angaben zum Kunden-Administrator');
pruefe(in_array('kbs_loeschprotokoll', OrgExport::GLOBAL, true), 'Nicht Teil des Organisationsexports');

$p->eintragen(['id' => 900002, 'kennung' => 'KBS-900002', 'name' => 'Ohne Pakete', 'testzeitraum' => 0, 'freigegeben_am' => '2026-10-01 09:00:00'],
    'altbestand', 'betreiber.eins', $jetzt + 60);
pruefe($p->liste()[0]['kennung'] === 'KBS-900002' && $p->liste()[0]['test_bis'] === null, 'Neueste zuerst; ohne Test kein Testende');

pruefe($p->bereinigen(strtotime('2029-12-07 09:00:00')) === 0, 'Vor Ablauf von 3 Jahren bleibt der Eintrag');
// Laufende Kündigungen anderer Testdateien aus dem Weg, damit der Lauf in der Zukunft sie nicht beendet
$fremde = $pdo->query('SELECT id, vertragsende FROM kbs_kuendigungen WHERE offen = 1')->fetchAll(PDO::FETCH_KEY_PAIR);
$pdo->exec("UPDATE kbs_kuendigungen SET vertragsende = '2099-12-31' WHERE offen = 1");
pruefe((new Kuendigung($pdo))->lauf(strtotime('2029-12-08 05:00:00'))['protokoll'] >= 2 && $p->liste() === [], 'Der tägliche Lauf entfernt die Einträge nach 3 Jahren');
foreach ($fremde as $id => $ende) {
    $pdo->prepare('UPDATE kbs_kuendigungen SET vertragsende = ? WHERE id = ?')->execute([$ende, $id]);
}
