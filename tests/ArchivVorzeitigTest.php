<?php
// Archiv: vorzeitige Vernichtung (Testbelege) – Begründung Pflicht, Kette und Prüfung bleiben gültig
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'arch-vz', 'euer');
$a = Archiv::fuerOrg($pdo, $org, $adminId);
$pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
$bleibt = $a->ablegen($pdf . '1', 'Echt.pdf', 'manuell', 'buchungsbeleg');
$test = $a->ablegen($pdf . '2', 'RE-0001-2026.pdf', 'manuell', 'buchungsbeleg');
$pfad = Archiv::basis() . '/' . $a->finden($test)['datei'];

erwarteFehler(fn() => $a->vernichten($test, 'zu früh'), 'läuft noch bis', 'Normal: vor Fristende abgelehnt');
erwarteFehler(fn() => $a->vernichten($test, 'kurz', null, true), 'mindestens 10 Zeichen', 'Vorzeitig: zu kurze Begründung abgelehnt');
erwarteFehler(fn() => $a->vernichten($test, '  ', null, true), 'Begründung', 'Vorzeitig: ohne Begründung abgelehnt');
pruefe($a->finden($test)['status'] === 'aktiv' && is_file($pfad), 'Nach den Ablehnungen unverändert');

$a->vernichten($test, 'Testbeleg, keine echte Rechnung', null, true);
$e = $a->finden($test);
pruefe($e['status'] === 'vernichtet' && !is_file($pfad) && $a->inhalt($e) === null, 'Vorzeitig vernichtet: Datei weg, Eintrag bleibt');
$letzte = array_values(array_filter($a->protokollZu($test), fn($p) => $p['aktion'] === 'vernichten'))[0] ?? null;
$d = $letzte !== null ? json_decode((string)$letzte['details'], true) : [];
pruefe(($d['vorzeitig'] ?? false) === true && ($d['begruendung'] ?? '') === 'Testbeleg, keine echte Rechnung' && ($d['sha256'] ?? '') === $e['sha256'], 'Protokoll: vorzeitig, Begründung und Prüfsumme');
erwarteFehler(fn() => $a->vernichten($test, 'Testbeleg, nochmal', null, true), 'bereits vernichtet', 'Nicht zweimal vernichten');

$p = $a->pruefen();
pruefe($p['kette_ok'] && $p['fehler'] === [] && $p['dateien_geprueft'] === 1, 'Integritätsprüfung ohne Befund, der andere Beleg bleibt geprüft');
pruefe($a->finden($bleibt)['status'] === 'aktiv' && $a->suchen(['status' => 'aktiv'])['gesamt'] === 1 && $a->suchen(['status' => 'vernichtet'])['gesamt'] === 1, 'Filter: aktiv blendet den vernichteten Eintrag aus');

// Nach Fristende bleibt das Protokoll ohne „vorzeitig“
$spaet = $a->ablegen($pdf . '3', 'Alt.pdf', 'manuell', 'buchungsbeleg');
$a->vernichten($spaet, 'Frist abgelaufen', '2099-01-01', true);
$ds = json_decode((string)array_values(array_filter($a->protokollZu($spaet), fn($p) => $p['aktion'] === 'vernichten'))[0]['details'], true);
pruefe(!isset($ds['vorzeitig']), 'Nach Fristende: kein Vermerk „vorzeitig“');
