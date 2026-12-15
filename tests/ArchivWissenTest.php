<?php
// Archiv für die Anhänge der Wissensdatenbank: Quelle „wissen“, Dokumentart ohne Frist, Ablage ohne Archiv-App,
// sofortige Vernichtung, Sichtbarkeit nur für Administratoren, Integrität
$pdo = Db::get();
$pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

// ---------- Konstanten ----------
pruefe(Archiv::QUELLEN['wissen'] === 'Wissen' && Archiv::BEZUG_TYPEN['wissen_artikel'] === 'Wissensartikel', 'Quelle und Bezugstyp vorhanden');
pruefe(Archiv::DOKUMENTARTEN['wissensunterlage']['name'] === 'Wissensunterlage' && Archiv::DOKUMENTARTEN['wissensunterlage']['jahre'] === null, 'Dokumentart ohne Aufbewahrungsfrist');
pruefe(Archiv::aufbewahrenBis('wissensunterlage', null, new DateTimeImmutable('2026-12-06')) === '2026-12-05', 'Frist endet am Vortag der Ablage: sofort frei');
pruefe(Archiv::aufbewahrenBis('buchungsbeleg', '2026-01-15', new DateTimeImmutable('2026-12-06')) === '2034-12-31', 'Bestehende Fristen unverändert');

// ---------- Ablage ohne Archiv-App ----------
$aus = fn(int $id, string $apps) => $pdo->prepare('UPDATE kbs_organisationen SET apps_aus = ? WHERE id = ?')->execute([$apps, $id]);
[$org, $admin] = testOrg($pdo, 'arch-wiss');
$aus($org, 'archiv');
pruefe(Archiv::fuerOrg($pdo, $org, $admin) === null, 'Ohne Archiv-App: nicht freigeschaltet');
$a = Archiv::fuerWissen($pdo, $org, $admin);
pruefe($a !== null, 'fuerWissen() liefert trotzdem das Archiv');
[$ohne] = testOrg($pdo, 'arch-ohne');
$aus($ohne, 'archiv,wissen');
pruefe(Archiv::fuerWissen($pdo, $ohne) === null, 'Ohne Archiv und ohne Wissen: kein Archiv');
[$fin] = testOrg($pdo, 'arch-fin');
Apps::paketeSpeichern($pdo, $fin, ['komplett']);
pruefe(Archiv::fuerWissen($pdo, $fin) !== null && Archiv::fuerOrg($pdo, $fin) !== null, 'Mit Komplettes Paket funktionieren beide');

[$artikel] = [(function () use ($pdo, $org) {
    $pdo->prepare("INSERT INTO kbs_wissen_kategorien (org_id, `name`, sichtbarkeit, sortierung, angelegt_am) VALUES (?, 'x', 'alle', 0, NOW())")->execute([$org]);
    $kat = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO kbs_wissen_artikel (org_id, nummer, kategorie_id, status, angelegt_am, geaendert_am) VALUES (?, 1, ?, 'entwurf', NOW(), NOW())")->execute([$org, $kat]);
    return (int)$pdo->lastInsertId();
})()];
pruefe($a->bezugPruefen('wissen_artikel', $artikel) && !$a->bezugPruefen('wissen_artikel', $artikel + 999), 'Bezug auf den Artikel der eigenen Organisation prüfbar');

$id = $a->ablegen($pdf, 'Anleitung.pdf', 'wissen', 'wissensunterlage', 'wissen_artikel', $artikel);
$e = $a->finden($id, true);
pruefe($e['quelle'] === 'wissen' && $e['dokumentart'] === 'wissensunterlage' && $e['bezug_typ'] === 'wissen_artikel' && (int)$e['bezug_id'] === $artikel, 'Abgelegt mit Quelle, Dokumentart und Bezug');
pruefe(Archiv::istFreiZurVernichtung($e), 'Sofort zur Vernichtung frei');
pruefe($a->inhalt($e) === $pdf, 'Inhalt lesbar');

// Manuelle Ablage darf die Fristlosigkeit nicht nutzen
erwarteFehler(fn() => $a->ablegen($pdf, 'x.pdf', 'manuell', 'wissensunterlage'), 'Wissensdatenbank', 'Dokumentart Wissensunterlage nur aus der Wissensdatenbank');

// ---------- Sichtbarkeit in der Archiv-App ----------
pruefe($a->suchen([], false)['gesamt'] === 0 && $a->finden($id, false) === null, 'Mitglieder sehen Wissensdateien im Archiv nicht');
pruefe($a->suchen([], true)['gesamt'] === 1 && $a->finden($id, true) !== null, 'Administratoren sehen sie');
pruefe(Archiv::filterAusRequest(['quelle' => 'wissen'])['quelle'] === 'wissen', 'Quelle „wissen“ als Filter erlaubt');

// ---------- Vernichten ----------
$pfad = $a->absoluterPfad($e['datei']);
pruefe(is_file($pfad), 'Datei liegt im Archiv');
$a->vernichten($id, 'Anhang aus der Wissensdatenbank entfernt');
$e2 = $a->finden($id, true);
pruefe(!is_file($pfad) && $e2['status'] === 'vernichtet' && $e2['sha256'] === hash('sha256', $pdf), 'Datei weg, Eintrag und Prüfsumme bleiben');
$prot = $a->protokollZu($id);
pruefe(in_array('vernichten', array_column($prot, 'aktion'), true), 'Protokoll hält die Vernichtung fest');
$pruef = $a->pruefen();
pruefe($pruef['kette_ok'] === true && $pruef['fehler'] === [], 'Integritätsprüfung bleibt grün');

// ---------- Bestehende Archiv-Regeln ----------
$id2 = $a->ablegen($pdf, 'Beleg.pdf', 'manuell', 'buchungsbeleg', null, null, date('Y-m-d'));
erwarteFehler(fn() => $a->vernichten($id2, 'zu früh'), 'Aufbewahrungsfrist', 'Belege bleiben bis zum Fristende gesperrt');
