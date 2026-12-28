<?php
// Bestandskunden-Vorschläge: Tabellen, Schutz in der Datensicherung, Pilotschalter
$pdo = Db::get();
[$orgId] = testOrg($pdo, 'bk-schema', 'euer');
[$vereinId] = testOrg($pdo, 'bk-schema-verein', 'euer', ['rechtsform' => 'e. V.']);
$pdo->exec("UPDATE kbs_organisationen SET paket = 'verein' WHERE id = $vereinId");
$orgs = new Organisationen($pdo);

foreach (['kbs_mkt_werbestatus', 'kbs_mkt_vorschlaege'] as $t) {
    pruefe(in_array($t, Datensicherung::GESCHUETZT, true) && !in_array($t, Datensicherung::SICHERN, true), "$t ist in der Datensicherung geschützt");
    $weg = $pdo->query("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = '$t'
        AND REFERENCED_TABLE_NAME = 'kbs_organisationen'")->fetchColumn();
    pruefe($weg === 'CASCADE', "$t verschwindet mit der Organisation");
}
pruefe((Tresor::SPALTEN['kbs_mkt_werbestatus'] ?? null) === ['adresse', 'quelle', 'begruendung'], 'Adresse, Quelle und Begründung verschlüsselt');

pruefe(!Bestandskunden::pilot($orgs->nachId($orgId)), 'Pilot ist ab Werk aus');
$plattform = new Plattform($pdo);
$plattform->pilotSetzen($orgId, true);
$plattform->pilotSetzen($vereinId, true);
pruefe(Bestandskunden::pilot($orgs->nachId($orgId)), 'Pilot eingeschaltet');
pruefe(!Bestandskunden::pilot($orgs->nachId($vereinId)), 'Verein: Pilot bleibt aus, Marketing fehlt im Paket');
$plattform->pilotSetzen($orgId, false);
pruefe(!Bestandskunden::pilot($orgs->nachId($orgId)), 'Pilot wieder ausgeschaltet');
