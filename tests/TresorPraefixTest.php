<?php
// Eingaben, die wie Geheimtext aussehen („kbs1:…“), sind Text: speicherbar, unverändert oder entschärft lesbar, nie ein Fehler
$pdo = Db::get();
$roh = Db::verbinden(KBS_TEST_DB);
$roh->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);

[$org] = testOrg($pdo, 'praefix', 'euer');
[$andere] = testOrg($pdo, 'praefix-zwei', 'euer');
$kurz = 'kbs1:x';
$falsch = "kbs1:$org:" . base64_encode(random_bytes(40));
$fremdesFormat = 'kbs1:abc:' . str_repeat('A', 60);
$versuch = function (callable $f): string {
    try {
        return (string)$f();
    } catch (Throwable $e) {
        return 'FEHLER: ' . $e->getMessage();
    }
};

// Verschlüsselte Spalte (Kontakt), erneut gelesen über die Liste
$kontakte = new Kontakte($pdo, $org);
foreach (['kurzes' => $kurz, 'nachgebildetes' => $falsch] as $art => $wert) {
    $ort = $versuch(function () use ($kontakte, $wert): string {
        $id = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => "Firma $wert", 'ort' => $wert]);
        $kontakte->liste();
        return (string)$kontakte->nachId($id)['ort'];
    });
    pruefe($ort === $wert || $ort === 'kbs1;' . substr($wert, 5), "Kontakt: $art Präfix bleibt lesbar ($ort)");
}

// Unverschlüsselte Spalte (Name eines Geldkontos)
foreach (['kurzem' => $kurz, 'nachgebildetem' => $falsch, 'unsinnigem' => $fremdesFormat] as $art => $wert) {
    $gelesen = $versuch(function () use ($pdo, $org, $wert): string {
        $pdo->prepare('UPDATE kbs_euer_konten SET name = ? WHERE org_id = ? ORDER BY id LIMIT 1')->execute([$wert, $org]);
        return implode('|', array_column((new Euer($pdo, $org))->konten(), 'name'));
    });
    pruefe(!str_starts_with($gelesen, 'FEHLER'), "Geldkonto mit $art Präfix: die Kontenliste bleibt lesbar");
}

// Notiz: liest Titel und Text ein zweites Mal durch den Tresor
$notiz = $versuch(function () use ($pdo, $org, $kurz, $falsch): string {
    $benutzer = (int)$pdo->query("SELECT id FROM kbs_benutzer WHERE org_id = $org LIMIT 1")->fetchColumn();
    $notizen = new Notizen($pdo, $org, $benutzer);
    $id = $notizen->anlegen();
    $notizen->speichern($id, ['titel' => $kurz, 'text' => $falsch], (int)$notizen->laden($id)['version']);
    $n = $notizen->laden($id);
    return $n['titel'] . '|' . $n['text'];
});
pruefe(!str_starts_with($notiz, 'FEHLER'), "Notiz mit Präfix bleibt lesbar ($notiz)");

// Der Tresor selbst
$echt = Tresor::zu($org, 'Hallo');
pruefe(Tresor::zu($org, $echt) === $echt, 'Echter Geheimtext der Organisation wird nicht doppelt verschlüsselt');
$fremd = Tresor::zu($andere, 'Geheim der anderen');
pruefe($versuch(fn() => Tresor::auf(Tresor::zu($org, $fremd))) !== 'Geheim der anderen', 'Geheimtext einer anderen Organisation wird nicht durchgereicht');
pruefe(Tresor::auf($kurz) === $kurz && Tresor::auf($fremdesFormat) === $fremdesFormat, 'Was kein Geheimtext sein kann, kommt unverändert zurück');
$kaputt = substr($echt, 0, -6) . (substr($echt, -6, 1) === 'A' ? 'B' : 'A') . substr($echt, -5);
pruefe(str_starts_with($versuch(fn() => Tresor::auf($kaputt)), 'FEHLER'), 'Veränderter Geheimtext fällt weiterhin auf');
$datei = Tresor::zu($org, $kurz . "\nZeile zwei");
pruefe($datei !== $kurz . "\nZeile zwei" && Tresor::auf($datei) === $kurz . "\nZeile zwei", 'Text mit Präfix wird verschlüsselt und unverändert wieder gelesen');
