<?php
// Controlling: Paket, Voraussetzungen, Freigabe je Benutzer, Menü und CRM-Phasenprotokoll
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'ctlg');
$orgs = new Organisationen($pdo);
$ben = new Benutzer($pdo, $org);
$drei = ['finanzcontrolling', 'vertriebscontrolling', 'projektcontrolling'];

// ---------- Paket ----------
pruefe(Apps::PAKETE['controlling'][2] === $drei && array_keys(Apps::PAKETE) === ['finanzen', 'vertrieb', 'arbeit', 'controlling', 'wissen', 'verein'], 'Paket Controlling mit drei Bereichen');
erwarteFehler(fn() => Apps::auswahlPruefen(['controlling']), 'Finanzen', 'Controlling nur zusammen mit Finanzen');
erwarteFehler(fn() => Apps::auswahlPruefen(['vertrieb', 'controlling']), 'Finanzen', 'Auch nicht nur mit Vertrieb');
pruefe(Apps::auswahlPruefen(['controlling', 'finanzen'])[0] === ['finanzen', 'controlling'], 'Mit Finanzen buchbar');
pruefe(Apps::auswahlPruefen(['verein'], ['finanzcontrolling', 'projektcontrolling', 'vertriebscontrolling'])[1] === ['finanzcontrolling', 'projektcontrolling'], 'Vereine: Finanz- und Projektcontrolling als Zusatz');
pruefe(isset(Apps::preisPositionen()['paket_controlling'], Apps::preisPositionen()['finanzcontrolling'], Apps::preisPositionen()['projektcontrolling']), 'Preise für Paket und Zusätze');

$an = fn(array $pakete, array $zusatz = []) => array_values(array_intersect($drei, Apps::freigeschaltet(['paket' => implode(',', $pakete), 'apps_aus' => Apps::wertAusAngehakt(Apps::appsDerPakete($pakete, $zusatz))])));
pruefe($an(['finanzen', 'controlling']) === ['finanzcontrolling'], 'Nur Finanzen + Controlling: nur Finanzcontrolling');
pruefe($an(['finanzen', 'vertrieb', 'controlling']) === ['finanzcontrolling', 'vertriebscontrolling'], 'Mit Vertrieb zusätzlich Vertriebscontrolling');
pruefe($an(['finanzen', 'vertrieb', 'arbeit', 'controlling']) === $drei, 'Alle drei mit allen Paketen');
pruefe($an(['finanzen', 'vertrieb', 'arbeit']) === [], 'Ohne Paket Controlling keiner');
pruefe($an(['verein']) === [] && $an(['verein'], ['finanzcontrolling', 'projektcontrolling']) === ['finanzcontrolling', 'projektcontrolling'], 'Verein nur mit Zusatz');
$test = ['paket' => null, 'apps_aus' => '', 'testzeitraum' => 1, 'freigegeben_am' => date('Y-m-d H:i:s')];
pruefe(array_values(array_intersect($drei, Apps::freigeschaltet($test))) === $drei, 'Im Testzeitraum alle drei');

// ---------- Freigabe je Benutzer ----------
$mid = $ben->einladen(['name' => 'Vera Vertrieb', 'email' => 'vera@ctlg.test', 'benutzername' => 'vera-ctlg'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$sicht = fn(int $id) => array_values(array_intersect($drei, Apps::freigeschaltet(Apps::mitBenutzer($orgs->nachId($org), $ben->nachId($id)))));
pruefe($sicht($admin) === $drei, 'Administrator sieht alles');
pruefe($sicht($mid) === [], 'Mitglied zunächst nichts');
$orgApps = Apps::freigeschaltet($orgs->nachId($org));
$angaben = fn(array $apps) => ['name' => 'Vera Vertrieb', 'email' => 'vera@ctlg.test', 'benutzername' => 'vera-ctlg', 'apps' => $apps];
$ben->aendern($mid, $angaben(['crm', 'rechnungen', 'vertriebscontrolling']), $orgApps);
pruefe($sicht($mid) === ['vertriebscontrolling'], 'Freigabe je Bereich');
$ben->aendern($mid, $angaben(['crm', 'vertriebscontrolling', 'finanzcontrolling']), $orgApps);
pruefe($sicht($mid) === [], 'Ohne Quell-App kein Bereich');
$auth = $ben->nachId($mid);
pruefe(array_key_exists('apps_frei', $auth) && str_contains($auth['apps_frei'], 'finanzcontrolling'), 'Freigaben gespeichert');
$ben->aendern($mid, $angaben(['crm', 'rechnungen']), $orgApps);
pruefe($ben->nachId($mid)['apps_frei'] === '', 'Freigabe zurückgenommen');

// ---------- Menü ----------
$gruppen = [];
foreach (menueGruppen($orgs->nachId($org)) as [$schluessel, , , $eintraege]) {
    $gruppen[$schluessel] = array_column($eintraege, 2);
}
pruefe(($gruppen['controlling'] ?? null) === $drei, 'Menükategorie Controlling mit drei Einträgen');
$verein = array_column(menueGruppen(['paket' => 'verein'] + $orgs->nachId($org)), 0);
pruefe(in_array('controlling', $verein, true), 'Auch bei Vereinen eigene Kategorie');

// ---------- CRM-Phasenprotokoll ----------
$crm = new Crm($pdo, $org);
$c = $crm->speichern(null, ['titel' => 'Protokollchance', 'phase' => 'neu', 'wert' => '1.000,00'], $admin);
$crm->setzePhase($c, 'angebot', $admin);
$crm->setzePhase($c, 'angebot', $admin);
$crm->speichern($c, ['titel' => 'Protokollchance', 'phase' => 'gewonnen', 'wert' => '1.000,00'], $admin);
$crm->speichern($c, ['titel' => 'Neuer Titel', 'phase' => 'gewonnen', 'wert' => '1.000,00'], $admin);
$log = $crm->phasenProtokoll($c);
pruefe(array_map(fn($z) => [$z['von'], $z['nach']], $log) === [[null, 'neu'], ['neu', 'angebot'], ['angebot', 'gewonnen']], 'Jeder Wechsel genau einmal');
pruefe((int)$log[1]['benutzer_id'] === $admin, 'Mit Benutzer');
$crm->loeschen($c);
pruefe($crm->phasenProtokoll($c) === [], 'Mit der Chance gelöscht');

// ---------- Reiter „Simulation“ und gemeinsame Regler ----------
require_once __DIR__ . '/../includes/controlling.php';
foreach (['finanzcontrolling', 'vertriebscontrolling', 'projektcontrolling'] as $bereichApp) {
    $adressen = array_column(ctlReiter($bereichApp, true), 1);
    $sim = array_search("{$bereichApp}/simulation.php", $adressen, true);
    $ber = array_search("{$bereichApp}/bericht.php", $adressen, true);
    pruefe($sim !== false && $ber !== false && $sim === $ber - 1, "$bereichApp: Reiter „Simulation“ steht direkt vor „Bericht“");
}
$opt = Simulation::optionen([]);
$regler = ctlSimulationRegler($opt, 'Umsatzziel', 1200000, true);
pruefe(str_contains($regler, 'name="laeufe"') && str_contains($regler, 'name="faktor"') && str_contains($regler, 'name="start"') && str_contains($regler, 'name="schwelle"'), 'Regler: Läufe, Unsicherheit, Startwert und Schwelle');
pruefe(str_contains($regler, '1.000') && str_contains($regler, '5.000') && str_contains($regler, '10.000') && str_contains($regler, 'Neu würfeln') && str_contains($regler, 'Umsatzziel'), 'Regler: alle drei Laufzahlen, „Neu würfeln“, Name der Schwelle');
pruefe(!str_contains(ctlSimulationRegler($opt, 'Mindestbestand', null, false), 'name="schwelle"'), 'Regler: ohne Schwelle kein Schwellenfeld');
pruefe(str_contains(ctlSimulationRegler(Simulation::optionen(['laeufe' => '10000']), 'x', null, false), 'value="10000" selected'), 'Regler: gewählte Laufzahl ist vorausgewählt');
pruefe(str_contains(ctlSimulationHinweis(), 'Es ist keine Garantie.'), 'Hinweistext der Simulation');
$tabelle = ctlSimulationAnnahmen([['name' => 'Termin <b>x</b>', 'wert' => '± 21 Tage', 'aus_daten' => false], ['name' => 'Wert', 'wert' => '± 8 %', 'aus_daten' => true]]);
pruefe(!str_contains($tabelle, '<b>x</b>') && str_contains($tabelle, 'Standardannahme') && str_contains($tabelle, 'aus Ihren Daten'), 'Annahmen: HTML maskiert, Herkunft gekennzeichnet');
pruefe(ctlWahrscheinlichkeit(0.624) === '62 %' && ctlWahrscheinlichkeit(null) === '–' && ctlWahrscheinlichkeit(1.0) === '100 %', 'Wahrscheinlichkeit als ganze Prozent');
pruefe(ctlWahrscheinlichkeit(0.004) === '< 1 %' && ctlWahrscheinlichkeit(0.996) === '> 99 %', 'Wahrscheinlichkeit: Randwerte nie fälschlich 0 oder 100 %');

// ---------- Zugriff auf die Simulationsseiten: wie bei den Nachbarseiten über den Ordner ----------
foreach (['finanzcontrolling', 'vertriebscontrolling', 'projektcontrolling'] as $bereichApp) {
    pruefe(Apps::ausPfad("$bereichApp/simulation.php") === $bereichApp && Apps::ausPfad("$bereichApp/simulation.php") === Apps::ausPfad("$bereichApp/bericht.php"), "$bereichApp/simulation.php unterliegt derselben App-Freigabe wie der Bericht");
    pruefe(is_file(__DIR__ . "/../$bereichApp/simulation.php") && str_contains((string)file_get_contents(__DIR__ . "/../$bereichApp/simulation.php"), 'anmeldungPflicht()'), "$bereichApp/simulation.php verlangt die Anmeldung");
}
$ohneFreigabe = Apps::mitBenutzer($orgs->nachId($org), $ben->nachId($mid));
pruefe(!Apps::an($ohneFreigabe, 'vertriebscontrolling'), 'Mitglied ohne Freigabe: Simulation des Vertriebscontrollings gesperrt');
pruefe(Apps::an(Apps::mitBenutzer($orgs->nachId($org), $ben->nachId($admin)), 'vertriebscontrolling'), 'Administrator: Simulation erreichbar');
$ben->aendern($mid, $angaben(['crm', 'rechnungen', 'vertriebscontrolling']), $orgApps);
pruefe(Apps::an(Apps::mitBenutzer($orgs->nachId($org), $ben->nachId($mid)), 'vertriebscontrolling'), 'Freigegebenes Mitglied: Simulation erreichbar');
pruefe(!in_array('vertriebscontrolling', Apps::freigeschaltet(['paket' => 'finanzen', 'apps_aus' => 'crm,vertriebscontrolling'] + $orgs->nachId($org)), true), 'Organisation ohne CRM: Simulation nicht erreichbar');
