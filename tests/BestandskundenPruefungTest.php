<?php
// Funde der Schlussprüfung: Widerspruch und Einwilligung, Schreibweisen, Löschen, Pause, Zurückspielen
require_once __DIR__ . '/bestandskunden-hilfe.php';
$pdo = Db::get();
[$o, $u] = testOrg($pdo, 'bk-pruefung');
$t = new BkTest($pdo, $o, $u);
$w = $t->status;
$k = $t->kontakte;
$bk = new Bestandskunden($pdo, $o);
$mk = new Marketing($pdo, $o);
$heute = date('Y-m-d');
$alt = Bestandskunden::vorMonaten($heute, 20);
$beide = ['nummern' => ['telefon', 'mobil']];
$ja = fn(string $am): array => ['status' => 'einwilligung', 'quelle' => 'Formular', 'stand_am' => $am] + $beide;
$nein = fn(string $am): array => ['status' => 'widersprochen', 'quelle' => 'Anruf', 'stand_am' => $am];
$namen = fn(string $gruppe = 'moeglich'): array => array_column($bk->treffer(12, $heute)[$gruppe], 'name');
$zeilen = fn(string $kanal, string $adresse): int => (int)$pdo->query("SELECT COUNT(*) FROM kbs_mkt_werbestatus WHERE org_id = $o AND adresse_hash = '" . $w->hash($kanal, $adresse) . "'")->fetchColumn();
MarketingMail::$abfangen = function (array $mail): void {
};
$sende = function (int $kampagne) use ($mk): void {
    foreach ($mk->empfaenger($kampagne, 'neu') as $e) {
        $mk->entwurfSpeichern((int)$e['id'], 'Betreff', 'Text');
    }
    $mk->versandStarten($kampagne, true);
    $mk->sendenSchritt($kampagne);
};

// 1. Eine ältere Einwilligung hebt einen neueren Widerspruch nicht auf
$a = $t->firma('Anton', ['telefon' => '0981 500']);
$b = $t->firma('Berta', ['telefon' => '0981 501']);
$w->setzen($a, 'telefon', $nein('2026-12-01'), $u);
erwarteFehler(fn() => $w->setzen($a, 'telefon', $ja('2024-03-12'), $u), '01.12.2026', 'Einwilligung von vor dem Widerspruch abgelehnt, mit Datum');
$r = $w->sammelSetzen([$a, $b], 'telefon', $ja('2024-03-12'), $u);
pruefe($r['gesetzt'] === 1 && count($r['uebersprungen']) === 1 && !$w->anrufErlaubt('0981 500'), 'Sammelangabe überspringt den Widerspruch und meldet ihn');
$w->setzen($a, 'telefon', ['status' => 'ungeklaert'], $u);
erwarteFehler(fn() => $w->setzen($a, 'telefon', ['status' => 'mutmasslich', 'begruendung' => 'Wartung'] + $ja('2026-12-05'), $u), 'widersprochen', 'Umweg über „ungeklärt“ macht keine mutmaßliche Einwilligung möglich');
erwarteFehler(fn() => $w->setzen($a, 'telefon', $ja('2024-03-12'), $u), '01.12.2026', 'Umweg über „ungeklärt“ hilft auch der alten Einwilligung nicht');
$w->setzen($a, 'telefon', $ja('2026-12-05'), $u);
pruefe($w->anrufErlaubt('0981 500'), 'Neuere Einwilligung gilt');

// 2. Übliche Schreibweisen
foreach (['(+49) 981 123', '49 981 123', 'Tel. +49 981 123', "\u{00A0}+49 981 123", '+49 (0)981 123', '(0)981 123', '(0981) 123', '0049 981 123'] as $n) {
    pruefe(Werbestatus::nummer($n) === '0981123', "Nummer vereinheitlicht: $n");
}
pruefe(Werbestatus::nummer('4981') === '4981' && Werbestatus::nummer('0498112345') === '0498112345' && Werbestatus::nummer('+43 (0) 1 234') === '00431234', 'Kurze Nummer, Ortsvorwahl 049… und Ausland bleiben');

// 3. Löschen lässt eine zurückgenommene Erlaubnis nicht wieder aufleben
$firma = $t->firma('Cäsar', ['email' => 'info@caesar.test', 'telefon' => '0981 600']);
$t->rechnung($firma, $alt);
$w->setzen($firma, 'telefon', $ja('2024-01-01'), $u);
$person = $k->speichern(null, ['typ' => 'person', 'nachname' => 'Eck', 'email' => 'info@caesar.test', 'telefon' => '0981 600', 'firma_id' => $firma]);
$w->setzen($person, 'mail', ['status' => 'ungeklaert'], $u);
$w->setzen($person, 'telefon', $nein('2026-12-01'), $u);
$w->setzen($person, 'telefon', ['status' => 'ungeklaert'], $u);
$k->loeschen($person);
pruefe($w->status('mail', 'info@caesar.test') === 'ungeklaert' && !in_array('Cäsar', $namen(), true), 'Mail: zurückgenommene Einwilligung bleibt zurückgenommen');
pruefe($w->status('telefon', '0981 600') === 'ungeklaert', 'Telefon: ebenso');
erwarteFehler(fn() => $w->setzen($firma, 'telefon', ['status' => 'mutmasslich', 'begruendung' => 'Wartung'] + $ja('2026-12-05'), $u), 'widersprochen', 'Der Widerspruch der gelöschten Person gilt für die gemeinsame Nummer weiter');
$rest = $pdo->query("SELECT COUNT(*) FROM kbs_mkt_werbestatus WHERE org_id = $o AND (kontakt_id = $person OR (kontakt_id IS NULL AND adresse IS NOT NULL))")->fetchColumn();
pruefe((int)$rest === 0, 'Von der gelöschten Person bleibt kein Klartext');

// 4. Einträge aus der Sperrliste verschwinden mit dem Kontakt
$d = $t->firma('Dora', ['email' => 'dora@dora.test'], false);
$mk->sperren('dora@dora.test');
$mk->entsperren((int)$mk->sperrliste()[0]['id']);
pruefe($zeilen('mail', 'dora@dora.test') === 2, 'Sperren und Aufheben stehen im Verlauf');
$k->loeschen($d);
pruefe($zeilen('mail', 'dora@dora.test') === 0, 'Kontakt gelöscht: Auch die Einträge aus der Sperrliste sind weg');

// 6. Wer keine Mail bekommt, pausiert nicht
$drei = [];
foreach (['Emil', 'Fritz', 'Gustav', 'Heinrich'] as $n) {
    $drei[$n] = $t->firma($n);
    $t->rechnung($drei[$n], $alt);
}
$kid = $bk->annehmen(array_combine($drei, $drei), 'bad', '', 12, $u, $heute);
$zeile = fn(string $n): array => array_values(array_filter($mk->empfaenger($kid), fn($e) => (int)$e['kontakt_id'] === $drei[$n]))[0];
$mk->empfaengerEntfernen((int)$zeile('Fritz')['id']);
pruefe($namen() === ['Fritz'], 'Aus der Kampagne entfernt: wird wieder vorgeschlagen');
$mk->entwurfSpeichern((int)$zeile('Gustav')['id'], 'B', 'T', true);
pruefe($namen() === ['Fritz'], 'Ausgelassen, Kampagne noch in Vorbereitung: noch nicht, sonst entstünden zwei Kampagnen');
$mk->entwurfSpeichern((int)$zeile('Heinrich')['id'], 'B', 'T');
$w->setzen($drei['Heinrich'], 'mail', ['status' => 'ungeklaert'], $u);
$sende($kid);
$t->erlauben($drei['Heinrich']);
$l = $namen();
sort($l);
pruefe($l === ['Fritz', 'Gustav', 'Heinrich'], 'Nach dem Versand pausiert nur, wer eine Mail bekommen hat: ' . implode(',', $l));
$p = $t->person($drei['Fritz'], 'Kurz', 'kurz@fritz.test', true);
$kid = $bk->annehmen([$drei['Fritz'] => $p], 'bad', '', 12, $u, $heute);
$sende($kid);
$k->loeschen($p);
pruefe(!in_array('Fritz', $namen(), true), 'Angeschriebene Person gelöscht: Die Firma pausiert weiter');

// Zwei Kunden mit derselben Mailadresse: ein Postfach, eine Mail
$zwilling = [];
foreach (['Karl Bau', 'Karl Immobilien'] as $n) {
    $zwilling[] = $t->firma($n, ['email' => 'Post@karl.test']);
    $t->rechnung(end($zwilling), $alt);
}
$kid = $bk->annehmen(array_combine($zwilling, $zwilling), 'bad', '', 12, $u, $heute);
pruefe(count($mk->empfaenger($kid)) === 1 && preg_grep('/^Karl/', $namen()) === [], 'Gleiche Adresse: Der zweite Kunde wird während der Vorbereitung nicht vorgeschlagen');
$sende($kid);
pruefe(preg_grep('/^Karl/', $namen()) === [], 'Auch nach dem Versand nicht');
erwarteFehler(fn() => $mk->kampagneSpeichern($bk->annehmen([$drei['Gustav'] => $drei['Gustav']], 'neutral', 'Neu im Ort.', 12, $u, $heute), ['name' => 'X', 'briefing' => 'B', 'betreff_vorlage' => 'B', 'text_vorlage' => ' '], $u), 'Text', 'Mit Anlass lässt sich der Text nicht leeren');

// 7. Zurückspielen: Pause nach gewöhnlicher Kampagne und Monatsprüfung bleiben
[$o2, $u2] = testOrg($pdo, 'bk-pruefung-b');
$sicherung = new Datensicherung($pdo, $o2);
$ohnePilot = $sicherung->sichern('Admin')['datei'];
$t2 = new BkTest($pdo, $o2, $u2);
$ida = $t2->firma('Ida');
$t2->rechnung($ida, $alt);
$mk2 = new Marketing($pdo, $o2);
$datei = $sicherung->sichern('Admin')['datei'];
$kid = $mk2->kampagneSpeichern(null, ['name' => 'Messe'], $u2);
$mk2->kontakteHinzufuegen($kid, [$ida]);
$mk2->entwurfSpeichern((int)$mk2->empfaenger($kid)[0]['id'], 'B', 'T');
$mk2->versandStarten($kid, true);
$mk2->sendenSchritt($kid);
$sicherung->zurueckspielen($datei, 'Admin', $u2);
Datensicherung::fortsetzen($o2);
$l = (new Bestandskunden($pdo, $o2))->treffer(12, $heute);
pruefe($t2->kontakte->nachId($ida) !== null && $l['moeglich'] === [], 'Nach gewöhnlicher Kampagne und Zurückspielen: Kunde pausiert weiter');
$sicherung->zurueckspielen($ohnePilot, 'Admin', $u2);
Datensicherung::fortsetzen($o2);
$wf = array_values(array_filter((new WorkflowDefinitionen($pdo, $o2))->liste(), fn($d) => $d['ausloeser'] === 'marketing_bestandskunden'));
pruefe(Datensicherung::pausiert($o2) === false && count($wf) === 1 && (int)$wf[0]['aktiv'] === 1, 'Stand von vor dem Piloten zurückgespielt: Die Monatsprüfung ist noch da und an');
MarketingMail::$abfangen = null;
