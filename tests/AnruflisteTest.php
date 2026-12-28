<?php
// Sieben Tage nach dem Versand: erst abgleichen, wer sich gemeldet hat, dann anrufen, wo es erlaubt ist
require_once __DIR__ . '/bestandskunden-hilfe.php';
$pdo = Db::get();
[$o, $u] = testOrg($pdo, 'bk-anruf');
[$o2, $u2] = testOrg($pdo, 'bk-anruf-b');
$t = new BkTest($pdo, $o, $u);
$bk = new Bestandskunden($pdo, $o);
$mk = new Marketing($pdo, $o);
MarketingMail::$abfangen = static function (array $mail): void {
};

$ids = [];
foreach (['Alpha', 'Beta', 'Gamma', 'Delta', 'Ohne Telefonerlaubnis', 'Abgemeldet', 'Nicht gesendet'] as $name) {
    $ids[$name] = $t->firma($name, ['mobil' => '0170 55' . (100 + count($ids))]);
    $t->rechnung($ids[$name], '2025-01-15');
    if ($name !== 'Ohne Telefonerlaubnis') {
        $t->erlauben($ids[$name], 'telefon');
    }
}
$kid = $bk->annehmen(array_combine($ids, $ids), 'bad', '', 12, $u, '2026-12-01');
foreach ($mk->empfaenger($kid) as $e) {
    $mk->entwurfSpeichern((int)$e['id'], 'B', 'T', (int)$e['kontakt_id'] === $ids['Nicht gesendet']);
}
$mk->versandStarten($kid, true);
$mk->sendenSchritt($kid);
$pdo->exec("UPDATE kbs_mkt_kampagnen SET gesendet_am = '2026-12-01 15:00:00' WHERE id = $kid");
$emp = array_column($mk->empfaenger($kid), 'id', 'kontakt_id');
$namen = fn(int $k): array => array_column($bk->anrufliste($k), 'name');
$faellig = fn(string $heute): array => array_map('intval', array_column($bk->anruflisteFaellig($heute), 'id'));

// Fälligkeit und Abgleich
pruefe($faellig('2026-12-07') === [], 'Tag 6: noch nicht fällig');
pruefe($faellig('2026-12-08') === [$kid], 'Tag 7: fällig');
pruefe($bk->anrufliste($kid) === [], 'Vor dem Abgleich bleibt die Liste leer');
$fremd = new Bestandskunden($pdo, $o2);
erwarteFehler(fn() => $fremd->abgleich($kid, [], $u2), 'nicht gefunden', 'Fremde Kampagne lässt sich nicht abgleichen');
$andere = $mk->kampagneSpeichern(null, ['name' => 'Messe'], $u);
erwarteFehler(fn() => $bk->abgleich($andere, [], $u), 'nicht gefunden', 'Kampagne ohne Anlass hat keine Anrufliste');
$messe = $mk->kontakteHinzufuegen($andere, [$ids['Beta']]);
$fremderEmpfaenger = (int)$mk->empfaenger($andere)[0]['id'];
$mk->sperren('abgemeldet@kunde.test');
$neu = $bk->abgleich($kid, [(int)$emp[$ids['Alpha']], (int)$emp[$ids['Nicht gesendet']], $fremderEmpfaenger], $u);
pruefe($neu === [(int)$emp[$ids['Alpha']]], 'Abgleich vermerkt nur gesendete Empfänger dieser Kampagne');
pruefe($bk->abgleich($kid, [(int)$emp[$ids['Alpha']]], $u) === [], 'Zweiter Abgleich meldet dieselbe Antwort nicht noch einmal');
pruefe($namen($kid) === ['Beta', 'Gamma', 'Delta'], 'Anrufen: gesendet, ohne Antwort, nicht abgemeldet, mit Telefonerlaubnis – ' . json_encode($namen($kid), JSON_UNESCAPED_UNICODE));
$beta = $bk->anrufliste($kid)[0];
pruefe(str_starts_with($beta['nummer'], '0981') && $beta['kontakt_id'] === $ids['Beta'] && $beta['anruf'] === null, 'Eintrag nennt Nummer und Kontakt');
pruefe($fremd->anrufliste($kid) === [], 'Fremde Organisation sieht nichts');

// Ergebnisse
$ruf = fn(string $name, string $ergebnis) => $bk->anrufVermerken((int)$emp[$ids[$name]], $ergebnis, $u);
erwarteFehler(fn() => $ruf('Beta', 'quatsch'), 'Ergebnis', 'Unbekanntes Ergebnis abgelehnt');
erwarteFehler(fn() => $fremd->anrufVermerken((int)$emp[$ids['Beta']], 'erreicht', $u2), 'nicht gefunden', 'Fremder Empfänger abgelehnt');
erwarteFehler(fn() => $ruf('Nicht gesendet', 'erreicht'), 'kein Anruf', 'Ohne gesendete Mail kein Anrufergebnis');
$ruf('Beta', 'nicht_erreicht');
pruefe($namen($kid) === ['Beta', 'Gamma', 'Delta'] && $bk->anrufliste($kid)[0]['anruf'] === 'nicht_erreicht', '„Nicht erreicht“ bleibt in der Liste');
$ruf('Beta', 'erreicht');
pruefe($namen($kid) === ['Gamma', 'Delta'], '„Erreicht“ ist erledigt');
$akt = (new Crm($pdo, $o))->aktivitaeten(null, $ids['Beta']);
pruefe(count(array_filter($akt, fn($a) => $a['art'] === 'anruf')) === 2, 'Anrufe stehen im Verlauf des Kontakts');
$ruf('Gamma', 'keine_anrufe');
$gamma = $t->kontakte->nachId($ids['Gamma']);
pruefe($t->status->status('telefon', $gamma['telefon']) === 'widersprochen' && $t->status->status('telefon', $gamma['mobil']) === 'widersprochen', '„Keine Anrufe“ gilt für beide Nummern');
pruefe($namen($kid) === ['Delta'], 'Danach steht der Kontakt in keiner Liste mehr');
$chancen = fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM kbs_crm_chancen WHERE org_id = $o")->fetchColumn();
$ruf('Delta', 'chance');
$ruf('Delta', 'chance');
pruefe($chancen() === 1 && $mk->empfaengerNachId((int)$emp[$ids['Delta']])['chance_id'] !== null, 'Verkaufschance entsteht genau einmal');
pruefe($namen($kid) === [] && $faellig('2026-12-20') === [], 'Alles erledigt: nicht mehr fällig');
MarketingMail::$abfangen = null;
