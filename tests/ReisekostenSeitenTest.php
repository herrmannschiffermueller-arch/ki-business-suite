<?php
// Reisekosten: alle Seiten rendern, Rechte, abgeschaltete App und der Ablauf über die Formulare
declare(strict_types=1);
$pdo = Db::get();
Mail::$abfangen = fn() => null;
$belegOrdner = sys_get_temp_dir() . '/kbs-reise-seiten-test-' . getmypid();
ReiseBelege::setzeBasis($belegOrdner);

[$org, $admin] = testOrg($pdo, 'rkseite', 'euer');
$mitglied = (new Benutzer($pdo, $org))->einladen(['name' => 'Mia Mitglied', 'email' => 'mia@seite.test', 'benutzername' => 'miaseite'], 'mitglied',
    (new Organisationen($pdo))->nachId($org), 'u', fn() => null);

$pdo->exec("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben' WHERE id = $org");
$pdo->exec("UPDATE kbs_benutzer SET passwort_wechseln = 0 WHERE org_id = $org");

$seite = function (int $benutzer, string $pfad, array $get = [], array $post = []) use ($org, $belegOrdner): array {
    $auftrag = tempnam(sys_get_temp_dir(), 'kbs');
    file_put_contents($auftrag, json_encode(['db' => KBS_TEST_DB, 'benutzer' => $benutzer, 'org' => $org, 'seite' => $pfad, 'get' => $get, 'post' => $post, 'belege' => $belegOrdner]));
    $p = proc_open([PHP_BINARY, __DIR__ . '/seite-kind.php', $auftrag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $aus = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
    proc_close($p);
    unlink($auftrag);
    $teile = explode("\n@@STATUS ", $aus);
    return ['html' => $teile[0]] + (json_decode($teile[1] ?? '', true) ?: ['code' => 0, 'flash' => []]);
};
$sauber = fn(array $a) => $a['code'] === 200 && !preg_match('/(Fatal error|Warning:|Deprecated:|Notice:|Uncaught)/', $a['html']);
$zeige = function (array $a, string $name) use ($sauber): void {
    pruefe($sauber($a), $name);
    if (!$sauber($a)) {
        preg_match('/.{0,80}(Fatal error|Warning|Deprecated|Notice|Uncaught).{0,300}/s', $a['html'], $m);
        echo '    ' . $a['code'] . ' ' . implode(' | ', $a['flash']) . ' ' . ($m[0] ?? substr($a['html'], 0, 200)) . "\n";
    }
};
$wert = fn(string $sql) => $pdo->query($sql)->fetchColumn();

// ---------- Ablauf über die Formulare ----------
$kopf = ['aktion' => 'speichern', 'anlass' => 'Messe', 'ziel' => 'Nürnberg', 'beginn' => '2026-03-02T07:00', 'ende' => '2026-03-04T18:00', 'land' => 'DE',
    'personenart' => 'arbeitnehmer', 'iban' => 'DE89 3704 0044 0532 0130 00'];
$a = $seite($mitglied, 'reisekosten/reise.php');
$zeige($a, 'Neue Reise: Formular');
pruefe(preg_match('/name="anlass"[^>]*data-sprache="text"/', $a['html']) === 1 && preg_match('/name="ziel"[^>]*data-sprache="text"/', $a['html']) === 1
    && str_contains($a['html'], 'js/spracheingabe.js'), 'Anlass und Ziel mit Spracheingabe');
$seite($mitglied, 'reisekosten/reise.php', [], $kopf);
$id = (int)$wert("SELECT id FROM kbs_reisen WHERE org_id = $org");
pruefe($id > 0, 'Mitglied legt eine Reise an');
$a = $seite($mitglied, 'reisekosten/reise.php', [], ['aktion' => 'speichern', 'anlass' => 'Ohne Ziel', 'ziel' => '', 'beginn' => '', 'ende' => '', 'personenart' => 'arbeitnehmer']);
pruefe($sauber($a) && str_contains($a['html'], 'Ohne Ziel') && str_contains($a['html'], 'angeben'), 'Fehler: Eingaben bleiben stehen');

$zeige($seite($mitglied, 'reisekosten/posten.php', ['reise' => $id]), 'Neuer Posten: Formular');
$seite($mitglied, 'reisekosten/posten.php', ['reise' => $id], ['aktion' => 'speichern', 'art' => 'bahn', 'datum' => '2026-03-02', 'text' => 'ICE <hin>', 'betrag' => '89,90']);
$seite($mitglied, 'reisekosten/reise.php', ['id' => $id], ['aktion' => 'pauschale']);
$posten = (int)$wert("SELECT id FROM kbs_reise_posten WHERE org_id = $org AND art = 'bahn'");
pruefe($posten > 0 && (int)$wert("SELECT COUNT(*) FROM kbs_reise_posten WHERE org_id = $org") === 2, 'Posten und Pauschale erfasst');
(new Reisen($pdo, $org, $mitglied, false))->belegSpeichern($id, $posten, "%PDF-1.4\n%x\n%%EOF\n", 'ticket.pdf');
$beleg = (int)$wert("SELECT id FROM kbs_reise_belege WHERE org_id = $org");

$a = $seite($mitglied, 'reisekosten/reise.php', ['id' => $id]);
$zeige($a, 'Reise mit Posten');
pruefe(str_contains($a['html'], 'ICE &lt;hin&gt;') && str_contains($a['html'], 'ticket.pdf') && str_contains($a['html'], 'Einreichen'), 'Text maskiert, Beleg und Einreichen sichtbar');
$zeige($seite($mitglied, 'reisekosten/posten.php', ['reise' => $id, 'id' => $posten]), 'Posten bearbeiten');
$a = $seite($mitglied, 'reisekosten/beleg.php', ['reise' => $id, 'beleg' => $beleg]);
pruefe($a['code'] === 200 && str_starts_with($a['html'], '%PDF'), 'Eigener Beleg lässt sich laden');
$a = $seite($mitglied, 'reisekosten/pdf.php', ['id' => $id]);
pruefe($a['code'] === 200 && str_starts_with($a['html'], '%PDF'), 'PDF der eigenen Reise');

$seite($mitglied, 'reisekosten/reise.php', ['id' => $id], ['aktion' => 'einreichen']);
pruefe($wert("SELECT status FROM kbs_reisen WHERE id = $id") === 'eingereicht', 'Eingereicht');
$zeige($seite($mitglied, 'reisekosten/index.php'), 'Liste (Mitglied)');
$zeige($seite($mitglied, 'reisekosten/reise.php', ['id' => $id]), 'Eingereichte Reise: nur lesen');

$zeige($seite($admin, 'reisekosten/freigabe.php'), 'Freigabeliste');
$a = $seite($admin, 'reisekosten/freigabe.php', ['id' => $id]);
$zeige($a, 'Freigabe einer Reise');
preg_match('/name="stand" value="([a-f0-9]{64})"/', $a['html'], $m);
$seite($admin, 'reisekosten/freigabe.php', ['id' => $id], ['aktion' => 'kuerzen', 'posten' => $posten, 'betrag' => '80,00', 'grund' => 'Sitzplatz']);
$a = $seite($admin, 'reisekosten/freigabe.php', ['id' => $id], ['aktion' => 'freigeben', 'stand' => $m[1] ?? '']);
pruefe($wert("SELECT status FROM kbs_reisen WHERE id = $id") === 'eingereicht' && $a['flash'] !== [], 'Veralteter Stand wird nicht freigegeben');
$a = $seite($admin, 'reisekosten/freigabe.php', ['id' => $id]);
preg_match('/name="stand" value="([a-f0-9]{64})"/', $a['html'], $m);
$seite($admin, 'reisekosten/freigabe.php', ['id' => $id], ['aktion' => 'freigeben', 'stand' => $m[1] ?? '']);
pruefe($wert("SELECT status FROM kbs_reisen WHERE id = $id") === 'freigegeben', 'Freigegeben');

$nummer = (string)$wert("SELECT nummer FROM kbs_reisen WHERE id = $id");
$a = $seite($admin, 'reisekosten/erstattungen.php');
$zeige($a, 'Erstattungen');
pruefe(str_contains($a['html'], 'Mia Mitglied') && str_contains($a['html'], 'DE89 3704 0044 0532 0130 00') && str_contains($a['html'], '136,00') && str_contains($a['html'], $nummer),
    'Name, IBAN, Betrag und Verwendungszweck');
$seite($admin, 'reisekosten/erstattungen.php', [], ['aktion' => 'erstatten', 'id' => $id, 'datum' => '2026-03-20']);
pruefe($wert("SELECT status FROM kbs_reisen WHERE id = $id") === 'erledigt', 'Erstattung vermerkt');
$zeige($seite($admin, 'reisekosten/erstattungen.php'), 'Erstattungen mit Verlauf');
$zeige($seite($admin, 'reisekosten/index.php'), 'Liste (Admin)');
$zeige($seite($admin, 'reisekosten/reise.php', ['id' => $id]), 'Erledigte Reise (Admin)');
$zeige($seite($admin, 'reisekosten/reise.php'), 'Neue Reise (Admin)');
$a = $seite($admin, 'reisekosten/einstellungen.php');
$zeige($a, 'Einstellungen');
$seite($admin, 'reisekosten/einstellungen.php', [], ['km_pkw' => '0,35', 'km_motor' => '0,20', 'vma_8h' => '14,00', 'vma_24h' => '28,00', 'uebernachtung' => '20,00', 'euer_konto_id' => '0']);
pruefe((int)$wert("SELECT km_pkw FROM kbs_reise_einstellungen WHERE org_id = $org") === 35, 'Sätze gespeichert');
$a = $seite($admin, 'reisekosten/export.php', ['von' => '2026-01-01', 'bis' => '2026-12-31']);
pruefe($a['code'] === 200 && str_contains($a['html'], 'Nummer;Person') && str_contains($a['html'], $nummer), 'CSV-Export');

// ---------- Rechte ----------
foreach (['freigabe', 'erstattungen', 'export', 'einstellungen'] as $s) {
    $a = $seite($mitglied, "reisekosten/$s.php");
    pruefe($a['code'] === 403 && str_contains($a['html'], 'nur für Administratoren'), "Mitglied: $s.php gesperrt");
}
$fremd = (new Reisen($pdo, $org, $admin, true))->speichern(null, ['person_name' => 'Gast Fremd'] + $kopf);
$fp = (new Reisen($pdo, $org, $admin, true))->postenSpeichern($fremd, null, ['art' => 'bahn', 'datum' => '2026-03-02', 'betrag' => '1,00']);
$fb = (new Reisen($pdo, $org, $admin, true))->belegSpeichern($fremd, $fp, "%PDF-1.4\n%fremd\n%%EOF\n", 'g.pdf');
$a = $seite($mitglied, 'reisekosten/beleg.php', ['reise' => $fremd, 'beleg' => $fb]);
pruefe($a['code'] === 404 && !str_contains($a['html'], '%PDF'), 'Beleg einer fremden Reise: nicht gefunden');
foreach (['reise.php' => ['id' => $fremd], 'pdf.php' => ['id' => $fremd], 'posten.php' => ['reise' => $fremd]] as $s => $get) {
    $a = $seite($mitglied, "reisekosten/$s", $get);
    pruefe(!str_contains($a['html'], 'Gast Fremd') && !str_starts_with($a['html'], '%PDF') && ($a['code'] === 404 || $a['flash'] !== []), "Fremde Reise: $s zeigt nichts");
}

// ---------- Dreimonatsfrist ----------
$r = new Reisen($pdo, $org, $admin, true);
$reihe = [];
foreach (['2026-01-05', '2026-01-26', '2026-02-16', '2026-03-09', '2026-03-30', '2026-04-20'] as $tag) {
    $reihe[] = $r->speichern(null, ['person_name' => 'Dora Dauer', 'ziel' => 'Kassel', 'beginn' => $tag . 'T07:00', 'ende' => $tag . 'T18:00'] + $kopf);
}
pruefe($r->dreimonatsHinweis($r->nachId($reihe[1])) === null && $r->dreimonatsHinweis($r->nachId($reihe[5])) !== null, 'Gleiches Ziel über drei Monate: Hinweis');
$spaet = $r->speichern(null, ['person_name' => 'Dora Dauer', 'ziel' => 'Kassel', 'beginn' => '2026-06-15T07:00', 'ende' => '2026-06-15T18:00'] + $kopf);
pruefe($r->dreimonatsHinweis($r->nachId($spaet)) === null, 'Nach vier Wochen Pause beginnt die Frist neu');

// ---------- KI-Auslesen ----------
$a = $seite($mitglied, 'reisekosten/auslesen.php');
pruefe($a['code'] === 405, 'Auslesen nur per POST');
$a = $seite($mitglied, 'reisekosten/auslesen.php', [], ['aktion' => 'x']);
$j = json_decode(trim($a['html']), true);
pruefe($a['code'] === 422 && !empty($j['fehler']), 'Ohne Modell oder Datei: Meldung als JSON');

// ---------- Befunde: Freigabe zeigt die Eckdaten, fehlende Belege und Steueranteile ----------
$a2 = new Reisen($pdo, $org, $mitglied, false);
$bid = $a2->speichern(null, ['anlass' => 'Kurz', 'ziel' => 'Ulm', 'beginn' => '2026-04-02T20:00', 'ende' => '2026-04-03T02:00', 'personenart' => 'arbeitnehmer', 'fruehstueck' => '1']);
$bp = $a2->postenSpeichern($bid, null, ['art' => 'uebernachtung', 'datum' => '2026-04-02', 'betrag' => '126,00', 'steuer' => [7 => '107,00', 19 => '19,00']]);
(new ReiseAblauf($pdo, $org, $mitglied, false))->einreichen($bid);
$a = $seite($admin, 'reisekosten/freigabe.php', ['id' => $bid]);
foreach (['20:00', '02:00', 'Frühstücke', 'IBAN', 'über Mitternacht', 'Beleg fehlt', 'name="steuer[7]"', 'name="steuer[19]"'] as $teil) {
    pruefe($sauber($a) && str_contains($a['html'], $teil), "Freigabe zeigt: $teil");
}
$seite($admin, 'reisekosten/freigabe.php', ['id' => $bid], ['aktion' => 'kuerzen', 'posten' => $bp, 'betrag' => '107,00', 'grund' => 'Frühstück', 'steuer' => [7 => '107,00', 19 => '0']]);
pruefe($wert("SELECT gekuerzt_steuer FROM kbs_reise_posten WHERE id = $bp") === '{"7":10700,"19":0}', 'Steueranteile von Hand');
$a = $seite($admin, 'reisekosten/freigabe.php', ['id' => $bid]);
pruefe(str_contains($a['html'], 'anerkannt: 107,00 € mit 7 % USt'), 'Wirksame Anteile angezeigt');

// ---------- App abgeschaltet ----------
$pdo->exec("UPDATE kbs_organisationen SET apps_aus = 'reisekosten' WHERE id = $org");
foreach (['index', 'reise', 'posten', 'beleg', 'freigabe', 'erstattungen', 'pdf', 'export', 'einstellungen'] as $s) {
    $a = $seite($admin, "reisekosten/$s.php", ['id' => $id, 'reise' => $id, 'beleg' => $beleg]);
    pruefe(str_contains(implode(' ', $a['flash']), 'nicht freigeschaltet') && trim($a['html']) === '', "App aus: $s.php gesperrt");
}

ReiseBelege::dateienDerOrganisationLoeschen($org);
@rmdir($belegOrdner);
ReiseBelege::setzeBasis(null);
Mail::$abfangen = null;
