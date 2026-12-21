<?php
// CRM: Ausgabe nach Jahr (Start des Projekts) – Liste, Summen, PDF und Dateiname
$pdo = Db::get();
[$org] = testOrg($pdo, 'crm-jahr', 'euer');
[$fremdOrg] = testOrg($pdo, 'crm-jahr-fremd', 'euer');
$crm = new Crm($pdo, $org);
$neu = function (Crm $c, int $orgId, string $titel, string $start, string $wert) use ($pdo) {
    $firma = (new Kontakte($pdo, $orgId))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Jahr AG ' . $titel]);
    return $c->speichern(null, ['titel' => $titel, 'kontakt_id' => $firma, 'phase' => 'angebot', 'wert' => $wert, 'wahrscheinlichkeit' => '50', 'projektstart_am' => $start]);
};
$neu($crm, $org, 'Silvester', '2026-12-31', '100');
$neu($crm, $org, 'Neujahr', '2027-01-01', '200');
$neu($crm, $org, 'Offen', '', '400');
$neu(new Crm($pdo, $fremdOrg), $fremdOrg, 'Fremd', '2029-05-01', '800');
$titel = fn(string $jahr) => array_column($crm->liste('', '', null, $jahr), 'titel');

pruefe($titel('2026') === ['Silvester'], 'Jahr 2026 enthält nur den Start am 31.12.');
pruefe($titel('2027') === ['Neujahr'], 'Jahr 2027 enthält nur den Start am 01.01.');
pruefe($titel('ohne') === ['Offen'], '„ohne“ liefert Chancen ohne Startdatum');
pruefe($titel('') === ['Silvester', 'Neujahr', 'Offen'], 'Ohne Auswahl wie bisher alle');
pruefe($titel("2026' OR 1=1") === $titel(''), 'Ungültiger Wert zählt wie „alle“');
pruefe($crm->liste('Neujahr', '', null, '2026') === [], 'Suche und Jahr wirken zusammen');
pruefe($crm->jahre() === ['2027', '2026'], 'Jahre der eigenen Organisation, neuestes zuerst');
pruefe($crm->pipeline('2026')['angebot'] === ['name' => 'Angebot', 'anzahl' => 1, 'summe' => 10000, 'gewichtet' => 5000], 'Summen nur für das Jahr');
pruefe($crm->pipeline('ohne')['angebot']['summe'] === 40000, 'Summen ohne Startdatum');
pruefe($crm->pipeline()['angebot']['summe'] === 70000, 'Summen ohne Auswahl wie bisher');
pruefe(Crm::jahrWert('2027') === '2027' && Crm::jahrWert('ohne') === 'ohne' && Crm::jahrWert('27') === '' && Crm::jahrWert(['2027']) === '', 'Eingabewert wird geprüft');
pruefe(str_contains(Crm::pdf([], 'Probe', '', '2026'), 'Verkaufschancen 2026'), 'PDF-Überschrift nennt das Jahr');
pruefe(str_contains(Crm::pdf([], 'Probe', '', 'ohne'), 'Verkaufschancen ohne Startdatum'), 'PDF-Überschrift „ohne Startdatum“');
pruefe(Crm::exportName(['kennung' => 'KBS-1'], 'csv', '2026-12-20', '2027') === 'verkaufschancen-KBS-1-2027-2026-12-20.csv', 'Dateiname mit Jahr');
pruefe(Crm::exportName(['kennung' => 'KBS-1'], 'csv', '2026-12-20') === 'verkaufschancen-KBS-1-2026-12-20.csv', 'Dateiname ohne Auswahl wie bisher');
pruefe(Crm::exportName(['kennung' => 'KBS-1'], 'csv', '2026-12-20', 'ohne') === 'verkaufschancen-KBS-1-ohne-Startdatum-2026-12-20.csv', 'Dateiname ohne Startdatum');
