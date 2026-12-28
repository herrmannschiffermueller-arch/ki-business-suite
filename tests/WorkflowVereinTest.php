<?php
// Workflows im Paket Vereinsverwaltung: Menüpunkt vorhanden, nur Auslöser und Vorlagen, deren App es im Paket gibt
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wf-verein');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
Apps::paketeSpeichern($pdo, $org, ['verein']);
$zeile = (new Organisationen($pdo))->nachId($org);
$wd = new WorkflowDefinitionen($pdo, $org);

pruefe(in_array('workflows', array_column(menueGruppen($zeile), 0), true), 'Verein: Menüpunkt Workflows vorhanden');

$namen = array_keys(WorkflowKatalog::imPaket($zeile));
pruefe(array_intersect(['rechnung_ueberfaellig', 'projekt_abgeschlossen', 'mitarbeiter_angelegt', 'fibu_monat', 'archiv_frei'], $namen) === ['rechnung_ueberfaellig', 'projekt_abgeschlossen', 'mitarbeiter_angelegt', 'fibu_monat', 'archiv_frei']
    && array_intersect(['chance_gewonnen', 'vertrag_kuendigungsfrist', 'marketing_antwort', 'fahrt_luecke', 'agil_ruht'], $namen) === [], 'Verein: nur Auslöser der Apps im Paket');
pruefe(count(WorkflowKatalog::imPaket(['paket' => 'komplett', 'mkt_pilot' => 1])) === count(WorkflowKatalog::AUSLOESER)
    && !isset(WorkflowKatalog::imPaket(['paket' => 'komplett'])['marketing_bestandskunden']), 'Komplettes Paket: alle Auslöser, der des Piloten nur mit Schalter');

$def = $wd->liste();
pruefe($def !== [] && array_diff(array_column($def, 'ausloeser'), $namen) === [], 'Verein: Vorlagen nur mit passenden Auslösern');

$scheitert = function (array $d) use ($wd, $admin): bool {
    try {
        $wd->speichern(null, $d, $admin);
        return false;
    } catch (EingabeFehler) {
        return true;
    }
};
$hinweis = [['typ' => 'hinweis', 'text' => 'x']];
pruefe($scheitert(['name' => 'A', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'schritte' => $hinweis]), 'Verein: CRM-Auslöser wird abgelehnt');
pruefe($scheitert(['name' => 'B', 'bereich' => 'crm', 'ausloeser' => 'manuell', 'parameter' => ['name' => 'Los'], 'schritte' => $hinweis]), 'Verein: Bereich CRM wird abgelehnt');
pruefe(!$scheitert(['name' => 'C', 'bereich' => 'projekte', 'ausloeser' => 'manuell', 'parameter' => ['name' => 'Los'], 'schritte' => $hinweis]), 'Verein: eigener Auslöser mit Bereich Projekte');

// Altbestand: eingeschalteter Workflow mit Auslöser außerhalb des Pakets wird ausgeschaltet, nicht gelöscht
$alt = $wd->speichern(null, ['name' => 'Alt', 'bereich' => 'rechnungen', 'ausloeser' => 'rechnung_bezahlt', 'schritte' => $hinweis], $admin);
$pdo->prepare("UPDATE kbs_workflow_definitionen SET ausloeser = 'chance_gewonnen', aktiv = 1 WHERE id = ?")->execute([$alt]);
$bleibt = $wd->speichern(null, ['name' => 'Bleibt', 'bereich' => 'rechnungen', 'ausloeser' => 'rechnung_bezahlt', 'schritte' => $hinweis], $admin);
$wd->aktivSetzen($bleibt, true, $admin);
WorkflowVorlagen::nachlegen($pdo, $org);
pruefe($wd->nachId($alt) !== null && (int)$wd->nachId($alt)['aktiv'] === 0 && (int)$wd->nachId($bleibt)['aktiv'] === 1, 'Verein: alter CRM-Workflow ist ausgeschaltet, passende bleiben an');

$enum = fn(array $o) => array_values(array_filter(Agent::werkzeugeFuer($o), fn($w) => $w['name'] === 'workflow_vorschlagen'))[0]['input_schema']['properties']->ausloeser['enum'];
pruefe($enum($zeile) === array_keys(WorkflowKatalog::imPaket($zeile)), 'Verein: KI-Assistent bietet nur passende Auslöser an');
