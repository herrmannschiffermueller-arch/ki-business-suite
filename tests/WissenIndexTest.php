<?php
// Wissensdatenbank: Token-Index (gehashte Wörter, Rangfolge, Präfixe, Anhänge, Zustände, Mandanten)
$pdo = Db::get();
[$org] = testOrg($pdo, 'wiss-idx');
[$org2] = testOrg($pdo, 'wiss-idx2');

// ---------- tokens() ----------
$t = WissenIndex::tokens('Reklamation bearbeiten');
pruefe(in_array('reklamation', $t, true) && in_array('bearbeiten', $t, true) && in_array('p:rekl', $t, true) && in_array('p:reklam', $t, true) && !in_array('p:reklama', $t, true), 'Wörter und Präfixe (3 bis 6 Zeichen)');
$u = WissenIndex::tokens('Ärzte ß Überblick');
pruefe(in_array('arzte', $u, true) && in_array('ss', $u, true) && in_array('uberblick', $u, true), 'Umlaute und ß werden normalisiert');
pruefe(!in_array('und', WissenIndex::tokens('Wir und die Ärzte')) && !in_array('die', WissenIndex::tokens('Wir und die Ärzte')), 'Stoppwörter fehlen');
pruefe(!in_array('a', WissenIndex::tokens('a b cd')) && in_array('cd', WissenIndex::tokens('a b cd')), 'Wörter unter zwei Zeichen fehlen');
$viele = implode(' ', array_map(fn($i) => 'wort' . $i . 'x', range(1, 6000)));
pruefe(count(WissenIndex::tokens($viele)) === 5000, 'Höchstens 5000 Token');
pruefe(count(array_unique(WissenIndex::tokens('haus haus haus'))) === count(WissenIndex::tokens('haus haus haus')), 'Token sind eindeutig');

// ---------- hash() ----------
$h1 = WissenIndex::hash($org, 'reklamation');
pruefe(strlen($h1) === 12 && $h1 === WissenIndex::hash($org, 'reklamation') && $h1 !== WissenIndex::hash($org2, 'reklamation') && $h1 !== WissenIndex::hash($org, 'beschwerde'), 'Hash: 12 Byte, stabil, je Organisation und Wort verschieden');

// ---------- Aufbau und Suche ----------
$kat = (function () use ($pdo, $org) {
    $pdo->prepare("INSERT INTO kbs_wissen_kategorien (org_id, `name`, sichtbarkeit, sortierung, angelegt_am) VALUES (?, 'x', 'alle', 0, NOW())")->execute([$org]);
    return (int)$pdo->lastInsertId();
})();
$nr = 0;
$neu = function (string $zustand = 'veroeffentlicht', ?int $autor = null, int $o = null) use ($pdo, $org, $kat, &$nr): array {
    $o ??= $org;
    $nr++;
    $pdo->prepare("INSERT INTO kbs_wissen_artikel (org_id, nummer, kategorie_id, status, angelegt_am, geaendert_am) VALUES (?, ?, ?, 'veroeffentlicht', NOW(), NOW())")->execute([$o, $nr, $kat]);
    $a = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO kbs_wissen_fassungen (org_id, artikel_id, nummer, zustand, `titel`, `text`, autor_id, angelegt_am, geaendert_am) VALUES (?, ?, 1, ?, '', '', ?, NOW(), NOW())")->execute([$o, $a, $zustand, $autor]);
    return [$a, (int)$pdo->lastInsertId()];
};
$idx = new WissenIndex($pdo, $org);
[$aA, $fA] = $neu();
[$aB, $fB] = $neu();
[$aC, $fC] = $neu();
$idx->aufbauen($fA, ['titel' => 'Reklamation Ablauf', 'schlagwoerter' => 'beschwerde', 'text' => 'So bearbeitest du eine Beschwerde', 'anhaenge' => []]);
$idx->aufbauen($fB, ['titel' => 'Allgemeines', 'schlagwoerter' => '', 'text' => 'Eine Reklamation kommt hier nur im Text vor', 'anhaenge' => []]);
$idx->aufbauen($fC, ['titel' => 'Formulare', 'schlagwoerter' => '', 'text' => '', 'anhaenge' => [77 => 'Rückerstattung Formular']]);

$ids = fn(array $r) => array_column($r, 'fassung_id');
$r = $idx->suchen('reklamation');
pruefe($ids($r) === [$fA, $fB] && $r[0]['punkte'] > $r[1]['punkte'] && $r[0]['artikel_id'] === $aA, 'Titeltreffer rangiert vor Texttreffer');
pruefe(array_keys($r[0]) === ['fassung_id', 'artikel_id', 'kategorie_id', 'artikel_status', 'punkte', 'anhang_ids'] && $r[0]['kategorie_id'] === $kat && $r[0]['artikel_status'] === 'veroeffentlicht', 'Treffer nennen Artikel, Kategorie und Status');
pruefe($ids($idx->suchen('RekLam')) === [$fA, $fB], 'Präfix und Schreibweise egal');
pruefe($ids($idx->suchen('Reklamation Beschwerde')) === [$fA], 'Mehrere Wörter: UND');
pruefe($ids($idx->suchen('beschwerde')) === [$fA], 'Schlagwort gefunden');
pruefe($idx->suchen('gibtsnicht') === [], 'Kein Treffer');
$an = $idx->suchen('rückerstattung');
pruefe($ids($an) === [$fC] && $an[0]['anhang_ids'] === [77] && $ids($idx->suchen('ruckerstattung')) === [$fC], 'Anhangstext gefunden, mit Anhang-ID');
pruefe($idx->suchen('reklamation')[0]['anhang_ids'] === [], 'Ohne Anhangstreffer keine Anhang-IDs');

// Erneutes Aufbauen ersetzt
$idx->aufbauen($fA, ['titel' => 'Neu', 'schlagwoerter' => '', 'text' => 'ohne das Wort', 'anhaenge' => []]);
pruefe($ids($idx->suchen('reklamation')) === [$fB], 'Neuaufbau ersetzt den alten Index');
$zahl = fn(int $f) => (int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_index WHERE fassung_id = $f")->fetchColumn();
$vorher = $zahl($fA);
$idx->aufbauen($fA, ['titel' => 'Neu', 'schlagwoerter' => '', 'text' => 'ohne das Wort', 'anhaenge' => []]);
pruefe($zahl($fA) === $vorher && $vorher > 0, 'Zweimal aufbauen verdoppelt nichts');
$idx->entfernen($fA);
pruefe($zahl($fA) === 0, 'Entfernen leert den Index der Fassung');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_index WHERE herkunft = 'titel' AND token = " . $pdo->quote(WissenIndex::hash($org, 'neu')))->fetchColumn() === 0, 'Kein Klartext, nur Hashes in der Tabelle');

// Zustände und Autor
[$aD, $fD] = $neu('entwurf', 42);
$idx->aufbauen($fD, ['titel' => 'Entwurf Reklamation', 'schlagwoerter' => '', 'text' => '', 'anhaenge' => []]);
pruefe(!in_array($fD, $ids($idx->suchen('reklamation')), true), 'Entwürfe standardmäßig nicht gefunden');
pruefe(in_array($fD, $ids($idx->suchen('reklamation', ['veroeffentlicht', 'entwurf'])), true), 'Mit Zustand „entwurf“ gefunden');
pruefe(!in_array($fD, $ids($idx->suchen('reklamation', ['veroeffentlicht', 'entwurf'], 7)), true) && in_array($fD, $ids($idx->suchen('reklamation', ['veroeffentlicht', 'entwurf'], 42)), true),
    'Entwürfe nur des angegebenen Autors');
pruefe(in_array($fB, $ids($idx->suchen('reklamation', ['veroeffentlicht', 'entwurf'], 7)), true), 'Veröffentlichtes bleibt unabhängig vom Autor sichtbar');

// Mandanten
pruefe((new WissenIndex($pdo, $org2))->suchen('reklamation') === [], 'Andere Organisation findet nichts');

// Eingaben
foreach (['100%', "'; DROP TABLE kbs_wissen_index; --", 'Straße', '_', str_repeat('a', 300), '"anführung"', '%%%%x%%%%'] as $b) {
    try {
        $idx->suchen($b);
        pruefe(true, 'Begriff ohne Fehler: ' . mb_substr($b, 0, 20));
    } catch (EingabeFehler $e) {
        pruefe(true, 'Begriff sauber abgelehnt: ' . mb_substr($b, 0, 20));
    }
}
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_index")->fetchColumn() > 0, 'Tabelle nach Einschleusungsversuch noch da');
erwarteFehler(fn() => $idx->suchen('a'), 'zwei Zeichen', 'Ein Zeichen ist zu kurz');
erwarteFehler(fn() => $idx->suchen('   '), 'zwei Zeichen', 'Leerer Begriff abgelehnt');
erwarteFehler(fn() => $idx->suchen('und die'), 'Suchbegriff', 'Nur Stoppwörter abgelehnt');

// ---------- aufbauenText lässt die Anhänge stehen ----------
$idx->aufbauenText($fC, ['titel' => 'Formulare neu', 'schlagwoerter' => '', 'text' => 'frischer Text']);
pruefe($ids($idx->suchen('rückerstattung')) === [$fC] && $ids($idx->suchen('frischer')) === [$fC] && $idx->suchen('formulare')[0]['fassung_id'] === $fC, 'aufbauenText ersetzt Titel, Schlagwörter und Text, nicht die Anhänge');
$idx->aufbauenText($fC, ['titel' => 'Formulare neu', 'schlagwoerter' => '', 'text' => '']);
pruefe($idx->suchen('frischer') === [], 'Alter Text ist nach aufbauenText weg');
