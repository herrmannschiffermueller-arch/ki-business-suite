<?php
// Bestandskunden-Seiten: nur im Piloten, CSRF, maskierte Namen und der Weg vom Vorschlag bis zum Anrufergebnis über die Formulare
require_once __DIR__ . '/bestandskunden-hilfe.php';
$pdo = Db::get();
[$o, $u] = testOrg($pdo, 'bk-seiten');
$pdo->exec("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben', branche = " . $pdo->quote(Tresor::zu($o, 'Handwerk – Sanitär/Heizung')) . " WHERE id = $o");
if ((new Organisationen($pdo))->nachId($o)['branche'] !== 'Handwerk – Sanitär/Heizung') {
    $pdo->exec("UPDATE kbs_organisationen SET branche = 'Handwerk – Sanitär/Heizung' WHERE id = $o");
}
$pdo->exec("UPDATE kbs_benutzer SET passwort_wechseln = 0 WHERE org_id = $o");

$seite = function (string $pfad, array $get = [], array $post = []) use ($o, $u): array {
    $auftrag = tempnam(sys_get_temp_dir(), 'kbs');
    file_put_contents($auftrag, json_encode(['db' => KBS_TEST_DB, 'benutzer' => $u, 'org' => $o, 'seite' => $pfad, 'get' => $get, 'post' => $post, 'belege' => sys_get_temp_dir()]));
    $p = proc_open([PHP_BINARY, __DIR__ . '/seite-kind.php', $auftrag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $aus = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
    proc_close($p);
    unlink($auftrag);
    $teile = explode("\n@@STATUS ", $aus);
    return ['html' => $teile[0]] + (json_decode($teile[1] ?? '', true) ?: ['code' => 0, 'flash' => []]);
};
$zeige = function (array $a, string $name, array $enthaelt = [], array $fehlt = []): void {
    $text = html_entity_decode($a['html']);
    $mangel = array_merge(array_filter($enthaelt, fn($t) => !str_contains($text, $t)), array_map(fn($t) => 'zu viel: ' . $t, array_filter($fehlt, fn($t) => str_contains($text, $t))));
    $sauber = $a['code'] === 200 && !preg_match('/(Fatal error|Warning:|Deprecated:|Notice:|Uncaught)/', $a['html']);
    pruefe($sauber && $mangel === [], $name);
    if (!$sauber || $mangel !== []) {
        preg_match('/(Fatal error|Warning|Deprecated|Notice|Uncaught).{0,300}/s', $a['html'], $m);
        echo '    ' . $a['code'] . ' ' . implode(' | ', [...$a['flash'], ...$mangel]) . ' ' . ($m[0] ?? '') . "\n";
    }
};
$wert = fn(string $sql) => $pdo->query($sql)->fetchColumn();

// ---------- Ohne Pilot ----------
$t = new BkTest($pdo, $o, $u);
$name = '<b>Alpha & Söhne</b>';
$alpha = $t->firma($name, ['email' => 'alpha@kunde.test']);
$t->rechnung($alpha, '2025-01-15');
$beta = $t->firma('Beta', [], false);
$t->rechnung($beta, '2025-02-15');
$gamma = $t->firma('Gamma');
$ohneMail = $t->firma('Ohne Mail', ['email' => ''], false);
$t->rechnung($ohneMail, '2025-01-15');
$t->erlauben($alpha, 'telefon');
(new Plattform($pdo))->pilotSetzen($o, false);
foreach (['marketing/vorschlaege.php', 'marketing/anrufliste.php', 'kontakte/werbestatus.php'] as $pfad) {
    pruefe($seite($pfad, ['ids' => [$alpha]])['code'] === 303, "Ohne Pilot leitet $pfad um");
}
$zeige($seite('marketing/index.php'), 'Ohne Pilot: kein Reiter', [], ['marketing/vorschlaege.php']);
$zeige($seite('kontakte/ansehen.php', ['id' => $alpha]), 'Ohne Pilot: kein Werbestatus am Kontakt', [], ['Werbestatus']);
$zeige($seite('marketing/kampagne.php'), 'Normale Kampagne behält Follow-up und Zählpixel', ['name="followup"', 'name="tracking"']);
(new Plattform($pdo))->pilotSetzen($o, true);

// ---------- Vorschläge ----------
$zeige($seite('marketing/index.php'), 'Pilot: Reiter „Vorschläge“', ['marketing/vorschlaege.php']);
$a = $seite('marketing/vorschlaege.php');
$zeige($a, 'Vorschläge mit drei Gruppen und Anlässen', ['Anschreiben möglich', 'Erst klären', 'Datum fehlt', 'letzter Auftrag 15.01.2025', 'Werbestatus ungeklärt', 'E-Mail fehlt', 'Badmodernisierung', 'neues Bad', 'Eigener Anlass'], ['Winterreifen']);
pruefe(str_contains($a['html'], '&lt;b&gt;Alpha &amp; Söhne&lt;/b&gt;') && !str_contains($a['html'], '<b>Alpha'), 'Name maskiert');
$zeige($seite('marketing/vorschlaege.php', ['monate' => 99]), 'Ungültiger Zeitraum: Meldung', ['3 bis 36 Monate']);
pruefe($seite('marketing/vorschlaege.php', [], ['csrf' => 'falsch', 'aktion' => 'annehmen', 'kunden' => [$alpha]])['code'] === 400, 'Ohne gültiges Formular-Token abgelehnt');
$seite('marketing/vorschlaege.php', [], ['aktion' => 'datum', 'datum' => [$gamma => '2025-03-01'], 'monate' => 12]);
pruefe($t->kontakte->nachId($gamma)['letzter_auftrag_am'] === '2025-03-01', 'Datum nachgetragen');
$zeige($seite('marketing/vorschlaege.php', [], ['aktion' => 'datum', 'datum' => [$gamma => '2999-01-01'], 'monate' => 12]), 'Datum in der Zukunft: Meldung mit Namen', ['Gamma', 'Zukunft']);
$a = $seite('marketing/vorschlaege.php', [], ['ueberspringen' => $gamma, 'monate' => 12]);
pruefe($a['code'] === 303 && $wert("SELECT entscheidung FROM kbs_mkt_vorschlaege WHERE org_id = $o AND kontakt_id = $gamma") === 'uebersprungen', 'Überspringen');
$zeige($seite('marketing/vorschlaege.php', ['monate' => 36]), 'Leerer Zustand nennt den Zeitraum', ['in den letzten 36 Monaten']);
$zeige($seite('marketing/vorschlaege.php', [], ['aktion' => 'annehmen', 'monate' => 12, 'kunden' => [$alpha], 'empfaenger' => [$alpha => $alpha], 'anlass' => 'neutral', 'anlass_text' => '']), 'Eigener Anlass ohne Text: Fehler auf der Seite', ['eigenen Anlass']);

// ---------- Werbestatus ----------
$a = $seite('kontakte/werbestatus.php', [], ['ids' => [$alpha, $beta], 'kanal' => 'mail', 'zurueck' => 'vorschlaege']);
$zeige($a, 'Sammelbearbeitung nennt alle Namen', [$name, 'Beta', 'Adresse aus einem Verkauf erhalten', 'gilt für jeden']);
pruefe(!preg_match('/name="bestaetigt\[\]"[^>]*checked/', $a['html']), 'Voraussetzungen sind nicht vorbelegt');
$zeige($seite('kontakte/werbestatus.php', [], ['aktion' => 'speichern', 'ids' => [$beta], 'kanal' => 'mail', 'status' => 'bestandskunde', 'quelle' => 'Auftrag 2025', 'stand_am' => '2025-02-15', 'bestaetigt' => ['verkauf']]),
    'Fehlende Voraussetzung: Fehler, Eingaben bleiben', ['alle vier Voraussetzungen', 'Auftrag 2025']);
$a = $seite('kontakte/werbestatus.php', [], ['aktion' => 'speichern', 'ids' => [$beta], 'kanal' => 'mail', 'status' => 'einwilligung', 'quelle' => 'Formular <Messe>', 'stand_am' => '2025-02-15', 'zurueck' => 'vorschlaege']);
pruefe($a['code'] === 303 && $t->status->status('mail', 'beta@kunde.test') === 'einwilligung', 'Status gespeichert');
$zeige($seite('kontakte/werbestatus.php', ['ids' => [$beta]]), 'Verlauf mit Quelle', ['Formular <Messe>', '15.02.2025']);
$zeige($seite('kontakte/ansehen.php', ['id' => $beta]), 'Kontakt zeigt den Werbestatus', ['Werbestatus', 'Einwilligung', 'ungeklärt']);
$zeige($seite('kontakte/bearbeiten.php', ['id' => $gamma]), 'Kontakt bearbeiten: Letzter Auftrag am', ['name="letzter_auftrag_am"', '2025-03-01']);
pruefe($seite('kontakte/werbestatus.php', ['ids' => [999999]])['code'] === 303, 'Unbekannter Kontakt leitet um');

// ---------- Kampagne ----------
$a = $seite('marketing/vorschlaege.php', [], ['aktion' => 'annehmen', 'monate' => 12, 'kunden' => [$alpha, $beta], 'empfaenger' => [$alpha => $alpha, $beta => $beta], 'anlass' => 'bad']);
$kid = (int)$wert("SELECT MAX(id) FROM kbs_mkt_kampagnen WHERE org_id = $o");
pruefe($a['code'] === 303 && $kid > 0, 'Kampagne aus den Vorschlägen angelegt');
$t->status->setzen($beta, 'mail', ['status' => 'ungeklaert'], $u);
$zeige($seite('marketing/kampagne.php', ['id' => $kid]), 'Kampagne mit Anlass: ohne Follow-up, mit Statusmarke und Warnung', ['Badmodernisierung', 'ungeklärt', 'Einwilligung', 'werden nicht angeschrieben'], ['name="followup"', 'name="tracking"', 'data-mkt-vorlage']);
$mk = new Marketing($pdo, $o);
foreach ($mk->empfaenger($kid) as $e) {
    $mk->entwurfSpeichern((int)$e['id'], 'Neues Bad', 'Text');
}
MarketingMail::$abfangen = static function (array $mail): void {
};
$mk->versandStarten($kid, true);
$mk->sendenSchritt($kid);
MarketingMail::$abfangen = null;
$zeige($seite('marketing/anrufliste.php', ['kampagne' => $kid]), 'Vor dem siebten Tag nur ein Hinweis', ['ab dem'], ['name="gemeldet[]"']);
$zeige($seite('index.php'), 'Übersicht: noch kein Hinweis', [], ['Anrufliste']);
$pdo->exec("UPDATE kbs_mkt_kampagnen SET gesendet_am = NOW() - INTERVAL 8 DAY WHERE id = $kid");
$zeige($seite('index.php'), 'Übersicht: Anrufliste fällig', ['Anrufliste für „Bestandskunden: Badmodernisierung']);
$zeige($seite('marketing/kampagne.php', ['id' => $kid]), 'Versendete Kampagne zeigt Ergebnis und Anrufliste', ['Verkaufschancen', 'Folgeaufträge', 'marketing/anrufliste.php']);
$zeige($seite('marketing/anrufliste.php'), 'Anrufliste ohne Auswahl: fällige Kampagnen', ['Badmodernisierung']);

// ---------- Anrufliste ----------
$zeige($seite('marketing/anrufliste.php', ['kampagne' => $kid]), 'Zuerst: Wer hat sich schon gemeldet?', ['Wer hat sich schon gemeldet?', 'name="gemeldet[]"'], ['href="tel:']);
$a = $seite('marketing/anrufliste.php', ['kampagne' => $kid], ['aktion' => 'abgleich', 'gemeldet' => []]);
pruefe($a['code'] === 303, 'Abgleich ohne Meldungen');
$zeige($seite('marketing/anrufliste.php', ['kampagne' => $kid]), 'Anrufliste mit Nummer, Auftrag und Ergebnissen', ['href="tel:0981', '15.01.2025', 'Neues Bad', 'Erreicht', 'Nicht erreicht', 'Möchte keine Anrufe']);
$emp = (int)$wert("SELECT id FROM kbs_mkt_empfaenger WHERE kampagne_id = $kid AND kontakt_id = $alpha");
$a = $seite('marketing/anrufliste.php', ['kampagne' => $kid], ['aktion' => 'anruf', 'empfaenger' => $emp, 'ergebnis' => 'erreicht']);
pruefe($a['code'] === 303 && $wert("SELECT anruf FROM kbs_mkt_empfaenger WHERE id = $emp") === 'erreicht', 'Ergebnis gespeichert');
$zeige($seite('marketing/anrufliste.php', ['kampagne' => $kid]), 'Fertig: leerer Zustand', ['Niemand mehr anzurufen'], ['href="tel:']);
