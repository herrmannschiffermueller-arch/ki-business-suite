<?php
// Trefferregel der Bestandskunden-Vorschläge: wer, warum, in welcher Gruppe
require_once __DIR__ . '/bestandskunden-hilfe.php';
$pdo = Db::get();
[$o, $u] = testOrg($pdo, 'bk-regel');
[$o2, $u2] = testOrg($pdo, 'bk-regel-b');
$t = new BkTest($pdo, $o, $u);
$heute = '2026-12-27';
$soll = []; // Name => [Gruppe oder '', Datum]
$neu = function (string $name, string $gruppe, ?string $letzter = null, array $extra = [], bool $einwilligung = true) use ($t, &$soll): int {
    $soll[$name] = [$gruppe, $letzter];
    return $t->firma($name, $extra, $einwilligung);
};
$alt = '2025-01-15';

$t->rechnung($neu('Genau zwölf Monate', 'moeglich', '2025-12-27'), '2025-12-27');
$t->rechnung($neu('Ein Tag zu jung', ''), '2025-12-28');
$id = $neu('Zwei Personen', '');
$t->rechnung($t->person($id, 'Anna', 'anna@zwei.test', true), $alt);
$t->rechnung($t->person($id, 'Bert', 'bert@zwei.test', true), '2026-11-02');
$id = $neu('Nur Entwurf und Storno neu', 'moeglich', $alt);
$t->rechnung($id, $alt);
$t->rechnung($id, '2026-11-01', ['status' => 'entwurf']);
$t->rechnung($id, '2026-11-02', ['status' => 'storniert']);
$t->rechnung($id, '2026-11-03', ['art' => 'storno', 'netto' => '-100.00', 'status' => 'offen']);
$t->gutschrift($id, 0, '-10.00');
$id = $neu('Voll gutgeschrieben', 'moeglich', $alt);
$t->rechnung($id, $alt);
$r = $t->rechnung($id, '2026-11-01', ['status' => 'offen', 'faellig_am' => '2026-11-15']);
$t->gutschrift($id, $r, '-60.00');
$t->gutschrift($id, $r, '-40.00');
$id = $neu('Halb gutgeschrieben', '');
$t->gutschrift($id, $t->rechnung($id, '2026-11-01'), '-50.00');
$id = $neu('Gutschrift nur entworfen', '');
$t->gutschrift($id, $t->rechnung($id, '2026-11-01'), '-100.00', status: 'entwurf');
$neu('Nur Feld', 'moeglich', '2025-06-01', ['letzter_auftrag_am' => '2025-06-01']);
$t->rechnung($neu('Feld jünger als Rechnung', '', null, ['letzter_auftrag_am' => '2026-06-01']), $alt);
$t->chance($neu('Gewonnen ohne Rechnung', ''), 'gewonnen', '2026-11-05');
$t->chance($neu('Vor langer Zeit gewonnen', 'moeglich', '2025-01-20'), 'gewonnen', '2025-01-20');
$neu('Ohne jedes Datum', 'datum_fehlt');
$neu('Nur Lieferant', '', null, ['kunde' => 0, 'lieferant' => 1]);
$id = $neu('Chance offen', '');
$t->rechnung($id, $alt);
$t->chance($t->person($id, 'Offen', 'offen@chance.test'), 'angebot');
$id = $neu('Chance verloren', 'moeglich', $alt);
$t->rechnung($id, $alt);
$t->chance($id, 'verloren', '2026-11-05');
foreach (['geplant' => '', 'aktiv' => '', 'pausiert' => '', 'abgeschlossen' => 'moeglich'] as $status => $gruppe) {
    $id = $neu("Projekt $status", $gruppe, $gruppe === '' ? null : $alt);
    $t->rechnung($id, $alt);
    $t->projekt($id, $status);
}
$t->rechnung($neu('Überfällig', ''), $alt, ['status' => 'offen', 'faellig_am' => '2026-12-26']);
$t->rechnung($neu('Heute fällig', 'moeglich', $alt), $alt, ['status' => 'offen', 'faellig_am' => $heute]);
foreach (['Übersprungen Juli' => ['', '2026-07-01'], 'Übersprungen Juni' => ['moeglich', '2026-06-01']] as $name => [$gruppe, $am]) {
    $id = $neu($name, $gruppe, $gruppe === '' ? null : $alt);
    $t->rechnung($id, $alt);
    $pdo->prepare("INSERT INTO kbs_mkt_vorschlaege (org_id, kontakt_id, entscheidung, entschieden_am) VALUES (?, ?, 'uebersprungen', ?)")->execute([$o, $id, "$am 09:00:00"]);
}
$mk = new Marketing($pdo, $o);
$kampagne = $mk->kampagneSpeichern(null, ['name' => 'Juli', 'briefing' => 'x'], $u);
foreach (['Mail im Juli' => ['', '2026-07-01'], 'Mail im Juni' => ['moeglich', '2026-06-01']] as $name => [$gruppe, $am]) {
    $id = $neu($name, $gruppe, $gruppe === '' ? null : $alt);
    $t->rechnung($id, $alt);
    $mk->kontakteHinzufuegen($kampagne, [$id]);
    $pdo->prepare("UPDATE kbs_mkt_empfaenger SET status = 'gesendet', gesendet_am = ? WHERE kampagne_id = ? AND kontakt_id = ?")->execute(["$am 09:00:00", $kampagne, $id]);
}
$t->rechnung($neu('Status ungeklärt', 'klaeren', $alt, [], false), $alt);
$id = $neu('Widersprochen', '');
$t->rechnung($id, $alt);
$mk->sperren('widersprochen@kunde.test');
$ohneMail = $neu('Nur Rechnungsmail', 'klaeren', $alt, ['email' => '', 'rechnungsmail' => 'rechnung@kunde.test'], false);
$t->rechnung($ohneMail, $alt);
$ohneFirmenmail = $neu('Firma ohne Mail', 'moeglich', '2025-02-01', ['email' => '', 'letzter_auftrag_am' => '2025-02-01']);
$einzige = $t->person($ohneFirmenmail, 'Einzige', 'einzige@kunde.test', true);
$kollegin = $neu('Kollegin darf', 'moeglich', $alt, ['email' => ''], false);
$t->rechnung($t->person($kollegin, 'Unklar', 'unklar@kunde.test'), $alt);
$darf = $t->person($kollegin, 'Darf', 'darf@kunde.test', true);
$kollege = $neu('Kollege ungeklärt', 'klaeren', $alt, ['email' => ''], false);
$weg = $t->person($kollege, 'Weg', 'weg@kunde.test');
$t->rechnung($weg, $alt);
$mk->sperren('weg@kunde.test');
$bleibt = $t->person($kollege, 'Bleibt', 'bleibt@kunde.test');
$privat = $t->kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Paul', 'nachname' => 'Privat', 'email' => 'paul@privat.test', 'kunde' => 1]);
$soll['Paul Privat'] = ['klaeren', $alt];
$t->rechnung($privat, $alt);
$fremd = new BkTest($pdo, $o2, $u2);
$fremd->rechnung($fremd->firma('Fremder Kunde'), $alt);

$bk = new Bestandskunden($pdo, $o);
$treffer = $bk->treffer(12, $heute);
$ist = [];
foreach ($treffer as $gruppe => $liste) {
    foreach ($liste as $z) {
        pruefe(!isset($ist[$z['name']]), "{$z['name']} steht nur einmal in der Liste");
        $ist[$z['name']] = $z + ['gruppe' => $gruppe];
    }
}
pruefe(array_keys($treffer) === Bestandskunden::GRUPPEN, 'Drei Gruppen');
foreach ($soll as $name => [$gruppe, $letzter]) {
    pruefe(($ist[$name]['gruppe'] ?? '') === $gruppe && ($ist[$name]['letzter'] ?? null) === $letzter,
        "$name: " . ($gruppe ?: 'nicht vorgeschlagen') . (($ist[$name]['gruppe'] ?? '') !== $gruppe || ($ist[$name]['letzter'] ?? null) !== $letzter ? ' – ist: ' . ($ist[$name]['gruppe'] ?? 'nichts') . ' ' . ($ist[$name]['letzter'] ?? '') : ''));
}
pruefe(array_diff(array_keys($ist), array_keys($soll)) === [], 'Keine weiteren Treffer, auch keine der anderen Organisation');
pruefe($ist['Genau zwölf Monate']['grund'] === 'letzter Auftrag 27.12.2025', 'Begründung nennt das Datum');
pruefe($ist['Nur Rechnungsmail']['grund'] === 'E-Mail fehlt' && $ist['Nur Rechnungsmail']['empfaenger_id'] === null, 'Rechnungsmail wird nie für Werbung genutzt');
pruefe($ist['Status ungeklärt']['grund'] === 'Werbestatus ungeklärt', 'Ungeklärt wird begründet');
pruefe($ist['Firma ohne Mail']['empfaenger_id'] === $einzige, 'Firma ohne E-Mail: Empfänger ist die Person');
pruefe($ist['Kollegin darf']['empfaenger_id'] === $darf && $ist['Kollegin darf']['email'] === 'darf@kunde.test' && array_keys($ist['Kollegin darf']['personen']) === [$darf], 'Wer Mail erlaubt hat, geht vor; nur Erlaubte stehen zur Auswahl');
pruefe($ist['Kollege ungeklärt']['empfaenger_id'] === $bleibt, 'Widersprochene Person wird übergangen');
erwarteFehler(fn() => $bk->treffer(2, $heute), 'Monate', 'Unter 3 Monaten abgelehnt');
erwarteFehler(fn() => $bk->treffer(37, $heute), 'Monate', 'Über 36 Monaten abgelehnt');
pruefe(Bestandskunden::vorMonaten('2026-08-31', 6) === '2026-02-28', 'Monatsende: sechs Monate vor dem 31. August ist der 28. Februar');
