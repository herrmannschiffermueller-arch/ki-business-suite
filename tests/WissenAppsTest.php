<?php
// Wissensdatenbank: App, Paket „Wissen“ (frei kombinierbar, bei der Vereinsverwaltung als Zusatz), Preise, Menü
require_once __DIR__ . '/../includes/seitenleiste.php';
$pdo = Db::get();
[$org] = testOrg($pdo, 'wiss-apps');
$orgs = new Organisationen($pdo);

// ---------- App und Paket ----------
pruefe(isset(Apps::SCHALTBAR['wissen']) && Apps::SCHALTBAR['wissen'][0] === 'Wissensdatenbank', 'App Wissensdatenbank ist schaltbar');
pruefe(Apps::PAKETE['wissen'][0] === 'Wissen' && Apps::PAKETE['wissen'][2] === ['wissen'], 'Paket Wissen enthält nur die Wissensdatenbank');
pruefe(Apps::ausPfad('wissen/index.php') === 'wissen' && Apps::ausPfad('wissen/datei.php') === 'wissen', 'Seiten unter wissen/ gehören zur App');
pruefe(Apps::auswahlPruefen(['wissen'])[0] === ['wissen'], 'Paket Wissen ist allein buchbar');
pruefe(Apps::auswahlPruefen(['finanzen', 'wissen'])[0] === ['finanzen', 'wissen'], 'Paket Wissen ist mit Finanzen kombinierbar');
erwarteFehler(fn() => Apps::auswahlPruefen(['verein', 'wissen']), 'abschließend', 'Das Paket Wissen lässt sich nicht neben die Vereinsverwaltung stellen (dort nur als Zusatz)');
pruefe(Apps::auswahlPruefen(['verein'], ['wissen'])[1] === ['wissen'], 'Bei der Vereinsverwaltung ist Wissen als Zusatz buchbar');
pruefe(Apps::auswahlPruefen(['finanzen'], ['wissen'])[1] === [], 'Zu anderen Paketen gibt es keinen Zusatz Wissen');
pruefe(Apps::appsDerPakete(['wissen']) === ['wissen'] && Apps::appsDerPakete(['verein'], ['wissen']) === ['fibu', 'rechnungen', 'kontakte', 'projekte', 'personal', 'mitglieder', 'wissen'], 'Apps der Pakete');

$an = fn(array $pakete, array $zusatz = []) => Apps::an(['paket' => implode(',', $pakete), 'apps_aus' => Apps::wertAusAngehakt(Apps::appsDerPakete($pakete, $zusatz)), 'testzeitraum' => 0], 'wissen');
pruefe($an(['wissen']) && $an(['finanzen', 'wissen']) && $an(['verein'], ['wissen']), 'Mit Paket bzw. Zusatz freigeschaltet');
pruefe(!$an(['finanzen']) && !$an(['verein']), 'Ohne Paket gesperrt');
pruefe(!Apps::an(['paket' => 'wissen', 'apps_aus' => '', 'testzeitraum' => 0, 'benutzer_apps_aus' => 'wissen'], 'wissen'), 'Sperre für einen Benutzer gilt');
pruefe(!in_array('wissen', Apps::paketeAusApps(['paket' => null, 'apps_aus' => ''])[0], true), 'Das Paket wird nie aus früheren Einzel-Apps abgeleitet');
$test = ['paket' => null, 'apps_aus' => '', 'testzeitraum' => 1, 'freigegeben_am' => date('Y-m-d H:i:s')];
pruefe(Apps::an($test, 'wissen'), 'Im Testzeitraum an');

// ---------- Preise ----------
$positionen = Apps::preisPositionen();
pruefe(isset($positionen['paket_wissen'], $positionen['wissen']) && Apps::paketPreisSchluessel('wissen') === 'paket_wissen', 'Preise für Paket und Zusatz');
$preise = Apps::preise($pdo);
pruefe($preise['paket_wissen'] === 0 && $preise['wissen'] === 0, 'Startpreis 0');
Apps::preiseSpeichern($pdo, ['paket_wissen' => '9,00', 'wissen' => '12,50']);
$preise = Apps::preise($pdo);
pruefe($preise['paket_wissen'] === 900 && $preise['wissen'] === 1250, 'Preise gespeichert');
Apps::preiseSpeichern($pdo, array_fill_keys(array_keys($positionen), '0'));

// ---------- Speichern und Menü ----------
Apps::paketeSpeichern($pdo, $org, ['wissen']);
$o = $orgs->nachId($org);
pruefe(Apps::freigeschaltet($o) === ['wissen'], 'Nur Paket Wissen gebucht: nur diese App');
$gruppen = [];
foreach (menueGruppen($o) as [$schluessel, $text, , $eintraege]) {
    $gruppen[$schluessel] = [$text, array_column($eintraege, 1)];
}
pruefe(($gruppen['wissen'][0] ?? '') === 'Wissen' && ($gruppen['wissen'][1] ?? []) === ['wissen/index.php', 'wissen/pruefen.php'], 'Menügruppe Wissen mit zwei Einträgen');
$schluessel = array_keys($gruppen);
pruefe(array_search('wissen', $schluessel, true) === array_search('arbeit', $schluessel, true) + 1 && array_search('controlling', $schluessel, true) === array_search('wissen', $schluessel, true) + 1, 'Gruppe steht zwischen Arbeit und Controlling');
pruefe(isset(menueGruppen(['paket' => 'verein'] + $o)[array_search('wissen', array_column(menueGruppen(['paket' => 'verein'] + $o), 0), true)]), 'Auch bei der Vereinsverwaltung gibt es die Gruppe (für den Zusatz)');
pruefe(str_contains(seitenleisteSymbol('wissen'), '<path d="M') && seitenleisteSymbol('wissen') !== seitenleisteSymbol('unbekannt'), 'Eigenes Symbol in der Seitenleiste');
