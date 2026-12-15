<?php
// Wissensdatenbank: App, Zugehörigkeit zu beiden Paketen, Menü
require_once __DIR__ . '/../includes/seitenleiste.php';
$pdo = Db::get();
[$org] = testOrg($pdo, 'wiss-apps');
$orgs = new Organisationen($pdo);

// ---------- App und Paket ----------
pruefe(isset(Apps::SCHALTBAR['wissen']) && Apps::SCHALTBAR['wissen'][0] === 'Wissensdatenbank', 'App Wissensdatenbank ist schaltbar');
pruefe(in_array('wissen', Apps::PAKETE['komplett'][2], true) && in_array('wissen', Apps::PAKETE['verein'][2], true), 'Wissensdatenbank gehört zu beiden Paketen');
pruefe(Apps::ausPfad('wissen/index.php') === 'wissen' && Apps::ausPfad('wissen/datei.php') === 'wissen', 'Seiten unter wissen/ gehören zur App');
pruefe(!Apps::an(['paket' => 'komplett', 'apps_aus' => '', 'testzeitraum' => 0, 'benutzer_apps_aus' => 'wissen'], 'wissen'), 'Sperre für einen Benutzer gilt');
$test = ['paket' => null, 'apps_aus' => '', 'testzeitraum' => 1, 'freigegeben_am' => date('Y-m-d H:i:s')];
pruefe(Apps::an($test, 'wissen'), 'Im Testzeitraum an');

// ---------- Speichern und Menü ----------
Apps::paketeSpeichern($pdo, $org, ['komplett']);
$o = $orgs->nachId($org);
pruefe(in_array('wissen', Apps::freigeschaltet($o), true), 'Mit dem Paket freigeschaltet');
$gruppen = [];
foreach (menueGruppen($o) as [$schluessel, $text, , $eintraege]) {
    $gruppen[$schluessel] = [$text, array_column($eintraege, 1)];
}
pruefe(($gruppen['wissen'][0] ?? '') === 'Wissen' && ($gruppen['wissen'][1] ?? []) === ['wissen/index.php', 'wissen/pruefen.php', 'archiv/index.php'], 'Menügruppe Wissen mit Datenbank, Zu prüfen und Archiv');
$schluessel = array_keys($gruppen);
pruefe(array_search('wissen', $schluessel, true) === array_search('arbeit', $schluessel, true) + 1 && array_search('controlling', $schluessel, true) === array_search('wissen', $schluessel, true) + 1, 'Gruppe steht zwischen Arbeit und Controlling');
pruefe(isset(menueGruppen(['paket' => 'verein'] + $o)[array_search('wissen', array_column(menueGruppen(['paket' => 'verein'] + $o), 0), true)]), 'Auch bei der Vereinsverwaltung gibt es die Gruppe (für den Zusatz)');
pruefe(str_contains(seitenleisteSymbol('wissen'), '<path d="M') && seitenleisteSymbol('wissen') !== seitenleisteSymbol('unbekannt'), 'Eigenes Symbol in der Seitenleiste');
