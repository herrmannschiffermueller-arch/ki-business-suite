<?php
// Dokumentensuche: Text in Abschnitte schneiden (Absätze, Sätze, Seiten, Überlappung) und Abschnittsindex je Organisation
$pdo = Db::get();
$max = WissenDokumente::ABSCHNITT_MAX + WissenDokumente::UEBERLAPPUNG + 1;

// ---------- Schneiden ----------
pruefe(WissenDokumente::abschnitte('') === [] && WissenDokumente::abschnitte("  \n\n \t ") === [], 'Leerer Text ergibt keine Abschnitte');
$kurz = WissenDokumente::abschnitte("Erster Absatz.\n\nZweiter Absatz.");
pruefe(count($kurz) === 1 && $kurz[0]['nummer'] === 1 && $kurz[0]['seite'] === null && str_contains($kurz[0]['text'], 'Erster') && str_contains($kurz[0]['text'], 'Zweiter'), 'Kurzer Text: ein Abschnitt ohne Seitenzahl');

$seiten = WissenDokumente::abschnitte("Einleitung\fKündigungsfrist drei Monate\f\fAnhang");
pruefe(array_column($seiten, 'seite') === [1, 2, 4] && array_column($seiten, 'nummer') === [1, 2, 3], 'Seiten: leere Seiten zählen mit, Nummern laufen durch');
pruefe(str_contains($seiten[1]['text'], 'Kündigungsfrist') && !str_contains($seiten[1]['text'], 'Einleitung'), 'Seiten: ein Abschnitt reicht nie über eine Seite');

$absaetze = [];
for ($i = 1; $i <= 60; $i++) {
    $absaetze[] = "Absatz $i: " . str_repeat("Der Kunde meldet die Reklamation $i per Mail. ", 3);
}
$lang = WissenDokumente::abschnitte(implode("\n\n", $absaetze));
pruefe(count($lang) > 5 && count($lang) < 40, 'Langer Text: mehrere Abschnitte (' . count($lang) . ')');
pruefe(count(array_filter($lang, fn($a) => mb_strlen($a['text']) > $max)) === 0, 'Langer Text: kein Abschnitt über ' . $max . ' Zeichen');
pruefe(array_column($lang, 'nummer') === range(1, count($lang)), 'Langer Text: Nummern lückenlos');
$alles = implode("\n", array_column($lang, 'text'));
$fehlt = 0;
for ($i = 1; $i <= 60; $i++) {
    $fehlt += str_contains($alles, "Absatz $i:") ? 0 : 1;
}
pruefe($fehlt === 0, 'Langer Text: kein Absatz geht verloren');
$ueber = 0;
for ($i = 1; $i < count($lang); $i++) {
    $ende = mb_substr($lang[$i - 1]['text'], -WissenDokumente::UEBERLAPPUNG);
    $anfang = mb_substr($lang[$i]['text'], 0, 30);
    $ueber += str_contains($ende, trim($anfang)) || str_contains($lang[$i - 1]['text'], trim(mb_substr($anfang, 0, 15))) ? 1 : 0;
}
pruefe($ueber === count($lang) - 1, 'Langer Text: jeder Folgeabschnitt beginnt mit Text vom Ende des vorigen');

$riese = WissenDokumente::abschnitte(str_repeat('wort ', 3000));
pruefe(count($riese) >= 12 && count(array_filter($riese, fn($a) => mb_strlen($a['text']) > $max)) === 0, 'Absatz ohne Satzzeichen: an Wortgrenzen geteilt');
$wortloser = WissenDokumente::abschnitte(str_repeat('ä', 3000));
pruefe(count($wortloser) >= 3 && array_sum(array_map(fn($a) => mb_strlen($a['text']), $wortloser)) >= 3000, 'Ein Wort ohne Leerzeichen: mitten im Wort geteilt, nichts geht verloren');
pruefe(count(array_filter($wortloser, fn($a) => !mb_check_encoding($a['text'], 'UTF-8'))) === 0, 'Umlaute werden nie zerschnitten');
$kaputt = WissenDokumente::abschnitte("Gültig \xC3 kaputt \xFF Rest");
pruefe(count($kaputt) === 1 && mb_check_encoding($kaputt[0]['text'], 'UTF-8') && str_contains($kaputt[0]['text'], 'Rest'), 'Ungültiges UTF-8 wird bereinigt');
$tabelle = WissenDokumente::abschnitte(implode("\n", array_map(fn($i) => "Zeile $i\tWert $i\tNotiz " . str_repeat('x', 50), range(1, 100))));
pruefe(count($tabelle) >= 3 && str_contains(implode("\n", array_column($tabelle, 'text')), 'Zeile 100'), 'Tabellenzeilen ohne Leerzeile: in Abschnitte zerlegt, nichts geht verloren');
$riesig = WissenDokumente::abschnitte(implode("\n\n", array_fill(0, 3000, str_repeat('Satz mit Inhalt. ', 62))));
pruefe(count($riesig) === WissenDokumente::MAX_ABSCHNITTE, 'Höchstens ' . WissenDokumente::MAX_ABSCHNITTE . ' Abschnitte je Dokument');

// ---------- Index ----------
[$org, $admin] = testOrg($pdo, 'wiss-ab');
[$org2, $admin2] = testOrg($pdo, 'wiss-ab2');
$neu = function (int $o, string $text) use ($pdo): int {
    $pdo->prepare("INSERT INTO kbs_wissen_abschnitte (org_id, quelle, nummer, `text`) VALUES (?, 'dokument', 1, ?)")->execute([$o, Tresor::zu($o, $text)]);
    return (int)$pdo->lastInsertId();
};
$text = 'Die Kündigungsfrist beträgt drei Monate zum Quartalsende.';
$a1 = $neu($org, $text);
$a2 = $neu($org2, $text);
$d1 = new WissenDokumente($pdo, $org, $admin);
$d2 = new WissenDokumente($pdo, $org2, $admin2);
$bytes = $d1->abschnittIndexieren($a1, $text);
$d2->abschnittIndexieren($a2, $text);
$zahl = (int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_abschnitt_index WHERE abschnitt_id = $a1 AND org_id = $org")->fetchColumn();
pruefe($zahl > 5 && $bytes === $zahl * WissenDokumente::BYTES_JE_INDEXZEILE, 'Index: Token eingetragen, Bytes geschätzt');
$hash1 = $pdo->query("SELECT HEX(token) FROM kbs_wissen_abschnitt_index WHERE abschnitt_id = $a1 AND org_id = $org ORDER BY token")->fetchAll(PDO::FETCH_COLUMN);
$hash2 = $pdo->query("SELECT HEX(token) FROM kbs_wissen_abschnitt_index WHERE abschnitt_id = $a2 AND org_id = $org2 ORDER BY token")->fetchAll(PDO::FETCH_COLUMN);
pruefe($hash1 !== [] && count($hash1) === count($hash2) && array_intersect($hash1, $hash2) === [], 'Index: derselbe Text ergibt je Organisation andere Hashes');
$klar = strtoupper(bin2hex('kuendigungsfrist'));
pruefe(count(array_filter($hash1, fn($h) => str_contains($h, $klar))) === 0, 'Index: kein Klartext');
// CONCAT verhindert das automatische Entschlüsseln beim Lesen (TresorStatement)
$roh = (string)$pdo->query("SELECT CONCAT('#', `text`) FROM kbs_wissen_abschnitte WHERE id = $a1")->fetchColumn();
pruefe(Tresor::istVerschluesselt(substr($roh, 1)) && !str_contains($roh, 'Kündigungsfrist'), 'Abschnittstext liegt verschlüsselt');
$d1->abschnittIndexieren($a1, $text);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_abschnitt_index WHERE abschnitt_id = $a1 AND org_id = $org")->fetchColumn() === $zahl, 'Neu indexieren ersetzt, verdoppelt nicht');
erwarteFehler(fn() => $d1->abschnittIndexieren($a2, $text), 'nicht gefunden', 'Abschnitt einer anderen Organisation lässt sich nicht indexieren');
$pdo->prepare('DELETE FROM kbs_organisationen WHERE id = ?')->execute([$org2]);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_abschnitt_index WHERE org_id = $org2")->fetchColumn() === 0
    && (int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_abschnitte WHERE org_id = $org2")->fetchColumn() === 0, 'Löschen der Organisation löscht Abschnitte und Index');
