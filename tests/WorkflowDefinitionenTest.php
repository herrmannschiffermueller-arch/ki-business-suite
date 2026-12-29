<?php
// Eigene Workflows: Katalog (Auslöser, Schritte, Platzhalter), Prüfung und Speichern der Definitionen, Administrator-Recht, Mandantentrennung
$pdo = Db::get();

// ---------- Katalog ----------
pruefe(array_keys(WorkflowKatalog::AUSLOESER) === ['chance_gewonnen', 'rechnung_bezahlt', 'rechnung_ueberfaellig', 'vertrag_kuendigungsfrist', 'bestellung_lieferverzug', 'bestellung_freigegeben',
    'eingangsrechnung_faellig', 'skonto_frist', 'abgleich_abweichung', 'eingangsrechnung_ueberwiesen', 'chance_verloren', 'chance_phase_dauer', 'chance_schritt_ueberfaellig',
    'aufgabe_ueberfaellig', 'projekt_abgeschlossen', 'projekt_ende_naht', 'projekt_ampel_rot', 'agil_sprint_ende', 'agil_sprint_ueberfaellig',
    'agil_ruht', 'meilenstein_ueberfaellig', 'marketing_antwort', 'marketing_auswertung', 'marketing_abmeldung', 'marketing_bestandskunden', 'mitarbeiter_angelegt',
    'personal_frist', 'personal_austritt', 'personal_krank', 'fahrt_luecke', 'fahrt_monat', 'fahrt_km_sprung',
    'fibu_ustva', 'fibu_monat', 'fibu_jahr', 'archiv_frei', 'archiv_pruefung', 'archiv_fehler',
    'personal_antrag_offen']
    && array_keys(WorkflowKatalog::platzhalter('rechnung')) === ['{nummer}', '{empfaenger}', '{betrag}', '{faellig}', '{bezahlt_am}']
    && array_keys(WorkflowKatalog::platzhalter('chance')) === ['{titel}', '{firma}', '{wert}', '{naechster_schritt}', '{termin}', '{phase}', '{tage}']
    && array_keys(WorkflowKatalog::platzhalter('vertrag')) === ['{titel}', '{lieferant}', '{kuendigen_bis}']
    && array_keys(WorkflowKatalog::platzhalter('bestellung')) === ['{anrede}', '{nummer}', '{lieferant}', '{liefertermin}', '{verzug_tage}', '{positionen}', '{summe}']
    && array_keys(WorkflowKatalog::platzhalter('eingangsrechnung')) === ['{nummer}', '{er_nummer}', '{lieferant}', '{betrag}', '{faellig}', '{skonto_bis}', '{skonto}', '{abweichung}'],
    'Katalog: Auslöser und Platzhalter je Bezug');
pruefe(WorkflowKatalog::AUSLOESER['vertrag_kuendigungsfrist']['parameter']['tage'] === [30, 1, 365] && WorkflowKatalog::AUSLOESER['eingangsrechnung_faellig']['parameter']['tage'] === [3, 0, 60]
    && WorkflowKatalog::SCHRITTE['hinweis']['felder'] === ['text'], 'Katalog: Parameter und Schritt hinweis');
pruefe(WorkflowKatalog::einsetzen('Hallo {titel}', ['{titel}' => 'X {betrag}', '{betrag}' => '5']) === 'Hallo X {betrag}', 'Einsetzen einmalig, ohne erneute Auswertung');

// ---------- Speichern ----------
[$org, $adminId] = testOrg($pdo, 'wd-a');
[$orgB] = testOrg($pdo, 'wd-b');
$orgs = new Organisationen($pdo);
$ben = new Benutzer($pdo, $org);
$admin = $ben->nachId($adminId);
$mitId = $ben->einladen(['name' => 'Mia Mitglied', 'email' => 'mia@wd.test', 'benutzername' => 'mia-wd'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$mitglied = $ben->nachId($mitId);
$wd = new WorkflowDefinitionen($pdo, $org);
$gueltig = ['name' => 'Verzug melden', 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug',
    'schritte' => [['typ' => 'hinweis', 'text' => '{nummer} ist {verzug_tage} Tage überfällig', 'fremd' => 'wird abgeschnitten']]];
$id = $wd->speichern(null, $gueltig, $admin);
$def = $wd->nachId($id);
pruefe($id > 0 && (int)$def['aktiv'] === 0, 'Gültige Definition wird gespeichert, inaktiv');
pruefe($def['name'] === 'Verzug melden' && $def['schritte'] === [['typ' => 'hinweis', 'text' => '{nummer} ist {verzug_tage} Tage überfällig']] && $def['parameter'] === [],
    'Schritttext unverändert, fremde Felder abgeschnitten');
$roh = Db::verbinden(KBS_TEST_DB);
$roh->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
$rohZeile = $roh->query('SELECT name, schritte FROM kbs_workflow_definitionen WHERE id = ' . (int)$id)->fetch(PDO::FETCH_NUM);
pruefe(str_starts_with((string)$rohZeile[0], Tresor::PRAEFIX) && str_starts_with((string)$rohZeile[1], Tresor::PRAEFIX), 'Name und Schritte liegen verschlüsselt in der Datenbank');

$p = fn(array $ueber) => array_replace_recursive($gueltig, $ueber);
erwarteFehler(fn() => $wd->pruefen($p(['ausloeser' => 'gibt_es_nicht'])), 'Auslöser', 'Unbekannter Auslöser abgelehnt');
erwarteFehler(fn() => $wd->pruefen($p(['bereich' => 'start'])), 'Bereich', 'Unbekannter Bereich abgelehnt');
erwarteFehler(fn() => $wd->pruefen(['schritte' => [['typ' => 'loeschen']]] + $gueltig), 'Schritt', 'Unbekannter Schritt-Typ abgelehnt');
erwarteFehler(fn() => $wd->pruefen(['schritte' => [['typ' => 'hinweis', 'text' => 'Betrag {betrag}']]] + $gueltig), '{betrag}', 'Platzhalter eines anderen Bezugs abgelehnt');
erwarteFehler(fn() => $wd->pruefen(['schritte' => []] + $gueltig), 'Schritt', 'Leere Schrittliste abgelehnt');
erwarteFehler(fn() => $wd->pruefen(['schritte' => array_fill(0, 11, ['typ' => 'hinweis', 'text' => 'x'])] + $gueltig), 'höchstens 10', 'Mehr als 10 Schritte abgelehnt');
erwarteFehler(fn() => $wd->pruefen(['name' => ''] + $gueltig), 'Name', 'Leerer Name abgelehnt');
erwarteFehler(fn() => $wd->pruefen(['name' => str_repeat('n', 101)] + $gueltig), 'Name', 'Zu langer Name abgelehnt');
erwarteFehler(fn() => $wd->pruefen(['bereich' => 'vertraege', 'ausloeser' => 'vertrag_kuendigungsfrist', 'parameter' => ['tage' => 0]] + $gueltig), 'Tage', 'Parameter unter dem Minimum abgelehnt');
erwarteFehler(fn() => $wd->pruefen(['schritte' => [['typ' => 'hinweis', 'text' => str_repeat('t', 2001)]]] + $gueltig), '2000', 'Text über 2000 Zeichen abgelehnt');
$vertrag = $wd->pruefen(['bereich' => 'vertraege', 'ausloeser' => 'vertrag_kuendigungsfrist', 'schritte' => [['typ' => 'hinweis', 'text' => '{titel}']]] + $gueltig);
pruefe($vertrag['parameter'] === ['tage' => 30], 'Fehlender Parameter bekommt den Standard');
pruefe($wd->pruefen(['name' => '  Verzug  '] + $gueltig)['name'] === 'Verzug', 'Name wird beschnitten');

// ---------- Rechte ----------
erwarteFehler(fn() => $wd->speichern(null, $gueltig, $mitglied), 'Nur Administratoren', 'Mitglied darf nicht speichern');
erwarteFehler(fn() => $wd->aktivSetzen($id, true, $mitglied), 'Nur Administratoren', 'Mitglied darf nicht einschalten');
erwarteFehler(fn() => $wd->loeschen($id, $mitglied), 'Nur Administratoren', 'Mitglied darf nicht löschen');

// ---------- Ein/Aus, Löschen ----------
$wd->aktivSetzen($id, true, $admin);
pruefe(in_array($id, array_map(fn($d) => (int)$d['id'], $wd->aktiveFuerAusloeser('bestellung_lieferverzug')), true) && $wd->aktiveFuerAusloeser('rechnung_ueberfaellig') === [], 'Eingeschaltet: aktiv für den Auslöser');
$wd->speichern($id, ['name' => 'Neu benannt'] + $gueltig, $admin);
pruefe($wd->nachId($id)['name'] === 'Neu benannt' && (int)$wd->nachId($id)['aktiv'] === 1, 'Ändern behält den Ein/Aus-Zustand');
$wd->aktivSetzen($id, false, $admin);
pruefe($wd->aktiveFuerAusloeser('bestellung_lieferverzug') === [], 'Ausgeschaltet: nicht mehr aktiv');
pruefe(count($wd->liste()) === 1, 'Liste enthält die Definition');

// ---------- Mandantentrennung ----------
$wdB = new WorkflowDefinitionen($pdo, $orgB);
pruefe($wdB->nachId($id) === null && $wdB->liste() === [], 'Mandantentrennung: andere Organisation sieht nichts');
$wd->aktivSetzen($id, true, $admin);
pruefe($wdB->aktiveFuerAusloeser('bestellung_lieferverzug') === [], 'Mandantentrennung: aktive Definitionen nicht organisationsübergreifend');
erwarteFehler(fn() => $wdB->speichern($id, $gueltig, $admin), 'nicht gefunden', 'Andere Organisation kann nicht ändern');
$wd->loeschen($id, $admin);
pruefe($wd->liste() === [] && $wd->nachId($id) === null, 'Gelöscht: nicht mehr in der Liste');

// ---------- Projektauswahl des Editors (Schritt „Aufgabe anlegen“) ----------
$projA = (new Projekte($pdo, $org))->speichern(null, ['name' => 'Editor-Projekt A', 'status' => 'aktiv']);
$projB = (new Projekte($pdo, $orgB))->speichern(null, ['name' => 'Fremdes Projekt B', 'status' => 'aktiv']);
$optA = $wd->projektOptionen();
pruefe(isset($optA[$projA]) && str_contains($optA[$projA], 'Editor-Projekt A') && !isset($optA[$projB]) && $optA[''] === 'Projekt wählen …', 'Projektauswahl enthält die Projekte der Organisation, keine fremden');
$optGone = $wd->projektOptionen(987654);
pruefe(str_contains($optGone[987654] ?? '', 'nicht mehr vorhanden') && str_contains($optGone[987654], '987654'), 'Nicht mehr vorhandenes Projekt bleibt als markierter Eintrag sichtbar');
[$orgOhne] = testOrg($pdo, 'wd-p');
Apps::paketeSpeichern($pdo, $orgOhne, ['komplett']);
pruefe(array_keys((new WorkflowDefinitionen($pdo, $orgOhne))->projektOptionen()) === [''], 'Ohne App „Projekte“ keine Projekte zur Auswahl');

// Ungültiges UTF-8 wird ersetzt, nie false gespeichert
$idUtf = $wd->speichern(null, ['name' => "Utf\xB1Name", 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug', 'parameter' => [],
    'schritte' => [['typ' => 'hinweis', 'text' => "Text \xB1 {nummer}"]]], $admin);
$utf = $wd->nachId($idUtf);
pruefe($utf !== null && $utf['name'] === "Utf\xB1Name" && str_contains($utf['schritte'][0]['text'], "\u{FFFD}") && $utf['schritte'][0]['typ'] === 'hinweis', 'Definition mit ungültigem UTF-8: Zeichen ersetzt, Schritte lesbar');
