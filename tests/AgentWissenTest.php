<?php
// KI-Assistent: Werkzeug wissen_suchen (Rechte wie in der Oberfläche, App-Sperre, lokaler Modus, Hilfe)
$pdo = Db::get();
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'agent-wis');
Apps::paketeSpeichern($pdo, $org, ['wissen']);
[$ohne] = testOrg($pdo, 'agent-wis2');
Apps::paketeSpeichern($pdo, $ohne, ['finanzen']);
$mid = (new Benutzer($pdo, $org))->einladen(['name' => 'Mia Agent', 'email' => 'm@agent-wis.test', 'benutzername' => 'm-agent-wis'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$wA = new Wissen($pdo, $org, $admin);
$alle = $wA->kategorieSpeichern(null, 'Allgemein', 'alle');
$intern = $wA->kategorieSpeichern(null, 'Intern', 'admin');
$veroeff = function (int $kat, string $titel, string $text) use ($wA): int {
    $a = $wA->artikelAnlegen($kat, $titel, $text, '');
    $wA->veroeffentlichen($wA->artikel($a)['offene_fassung']['id']);
    return $a;
};
$aOffen = $veroeff($alle, 'Reklamation bearbeiten', 'Bei einer Reklamation den Kunden & Lieferanten sofort anrufen.');
$aGeheim = $veroeff($intern, 'Reklamation Geheimsache', 'Nur für Administratoren.');
$aAlt = $veroeff($alle, 'Reklamation alt', 'Veraltetes Vorgehen.');
$wA->ueberholtSetzen($aAlt);
$aEntwurf = $wA->artikelAnlegen($alle, 'Reklamation Entwurf', 'Noch nicht fertig.', '');

$agentA = new Agent($pdo, $org, $admin);
$agentM = new Agent($pdo, $org, $mid);
$namen = fn(array $w) => array_column($w, 'name');

// Werkzeugangebot
pruefe(in_array('wissen_suchen', $namen(Agent::werkzeuge()), true), 'Agent::werkzeuge() enthält wissen_suchen');
pruefe(in_array('wissen_suchen', $namen(Agent::werkzeugeFuer($orgs->nachId($org))), true), 'Mit App „Wissensdatenbank“ wird das Werkzeug angeboten');
pruefe(!in_array('wissen_suchen', $namen(Agent::werkzeugeFuer($orgs->nachId($ohne))), true), 'Ohne die App wird das Werkzeug nicht angeboten');
pruefe(!in_array('wissen_suchen', Agent::SCHREIBEND, true) && (Agent::WERKZEUG_NAMEN['wissen_suchen'] ?? '') === 'Wissen', 'Werkzeug ist lesend und heißt „Wissen“');
$w = array_values(array_filter(Agent::werkzeuge(), fn($x) => $x['name'] === 'wissen_suchen'))[0];
pruefe($w['strict'] === true && $w['input_schema']['additionalProperties'] === false && $w['input_schema']['required'] === ['begriff', 'kategorie'], 'Schema strikt mit begriff und kategorie');

// Ausführung nach den Rechten des Benutzers
$antwort = fn(Agent $a, array $e) => json_decode($a->ausfuehren('wissen_suchen', $e), true);
$m = $antwort($agentM, ['begriff' => 'reklamation', 'kategorie' => '']);
pruefe(count($m) === 1 && $m[0]['nummer'] === 'W-0001' && $m[0]['titel'] === 'Reklamation bearbeiten', 'Mitglied: nur veröffentlichte, nicht überholte Artikel aus sichtbaren Kategorien');
pruefe(array_keys($m[0]) === ['nummer', 'titel', 'kategorie', 'auszug', 'url'] && $m[0]['kategorie'] === 'Allgemein', 'Trefferfelder');
pruefe(!str_contains($m[0]['auszug'], '<mark>') && !str_contains($m[0]['auszug'], '&amp;') && str_contains($m[0]['auszug'], 'Kunden & Lieferanten sofort'), 'Auszug ist reiner Text ohne Markierung und HTML-Maskierung');
pruefe(str_contains($m[0]['url'], 'wissen/artikel.php') && str_contains($m[0]['url'], 'id=' . $aOffen), 'Link auf den Artikel');
$a = $antwort($agentA, ['begriff' => 'reklamation', 'kategorie' => '']);
pruefe(array_column($a, 'nummer') === ['W-0001'], 'Auch der Administrator bekommt über den KI-Assistenten nichts aus „nur Administratoren“ (Inhalte gehen an das KI-Modell), nie Entwürfe oder Überholtes');
pruefe(array_column($antwort($agentA, ['begriff' => 'reklamation', 'kategorie' => 'allgemein']), 'nummer') === ['W-0001'] && $antwort($agentA, ['begriff' => 'reklamation', 'kategorie' => 'intern']) === [], 'Kategorie (Name, Groß-/Kleinschreibung egal) schränkt ein; „Intern“ bleibt auch dem Administrator verschlossen');
pruefe(array_column($antwort($agentM, ['begriff' => 'reklamation', 'kategorie' => 'Intern']), 'nummer') === [], 'Mitglied sieht über den Kategorienamen nichts aus „nur Administratoren“');
pruefe($antwort($agentM, ['begriff' => 'gibtsnicht', 'kategorie' => '']) === [], 'Kein Treffer: leere Liste');
erwarteFehler(fn() => $agentM->ausfuehren('wissen_suchen', ['begriff' => 'a', 'kategorie' => '']), 'zwei Zeichen', 'Zu kurzer Begriff wird abgelehnt');
$fremd = new Agent($pdo, $ohne, $ohne ? (int)$pdo->query("SELECT id FROM kbs_benutzer WHERE org_id = $ohne LIMIT 1")->fetchColumn() : 0);
erwarteFehler(fn() => $fremd->ausfuehren('wissen_suchen', ['begriff' => 'reklamation', 'kategorie' => '']), 'nicht freigeschaltet', 'Ohne App wird das Werkzeug nicht ausgeführt');

// Hilfe
pruefe(SuiteHilfe::suchen('Wissensdatenbank Artikel Freigabe', []) !== [] && SuiteHilfe::suchen('Wissensdatenbank', [])[0]['thema'] === 'Wissensdatenbank', 'Hilfethema „Wissensdatenbank“');
pruefe(in_array('Wissensdatenbank', array_column(SuiteHilfe::suchen('Wissensdatenbank', $agentA->hilfeOhne()), 'thema'), true) && in_array('Wissensdatenbank', $fremd->hilfeOhne(), true)
    && !in_array('Wissensdatenbank', array_column(SuiteHilfe::suchen('Wissensdatenbank Artikel', $fremd->hilfeOhne()), 'thema'), true), 'Hilfe erscheint nicht, wenn die App gesperrt ist');

// Lokaler Modus
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'lokal' WHERE id = ?")->execute([$org]);
$r = (new Agent($pdo, $org, $mid))->frage('Wie läuft eine Reklamation ab?');
pruefe(str_contains($r['antwort'], 'W-0001') && str_contains($r['antwort'], 'Reklamation bearbeiten') && str_contains($r['antwort'], 'wissen/artikel.php') && in_array('Wissen', $r['werkzeuge'], true), 'Lokal: Treffer mit Nummer, Titel und Link');
pruefe(!str_contains($r['antwort'], 'Geheimsache') && !str_contains($r['antwort'], 'Entwurf'), 'Lokal: Mitglied sieht nichts Verborgenes');
$r = (new Agent($pdo, $org, $admin))->frage('Reklamation');
pruefe(!str_contains($r['antwort'], 'Geheimsache'), 'Lokal: auch der Administrator bekommt im KI-Assistenten nichts aus „nur Administratoren“');
