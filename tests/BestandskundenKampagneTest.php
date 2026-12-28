<?php
// Bestandskunden-Vorschlag annehmen, Versandsperre nach Werbestatus, Ergebnis, Datensicherung
require_once __DIR__ . '/bestandskunden-hilfe.php';
$pdo = Db::get();
[$o, $u] = testOrg($pdo, 'bk-kampagne');
[$o2, $u2] = testOrg($pdo, 'bk-kampagne-b');
$t = new BkTest($pdo, $o, $u);
$bk = new Bestandskunden($pdo, $o);
$mk = new Marketing($pdo, $o);
$heute = '2026-12-27';
$post = [];
MarketingMail::$abfangen = function (array $mail) use (&$post): void {
    $post[] = $mail['an'];
};
$namen = fn(string $gruppe = 'moeglich'): array => array_column($bk->treffer(12, $heute)[$gruppe], 'name');
$kampagnen = fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM kbs_mkt_kampagnen WHERE org_id = $o")->fetchColumn();
$entwuerfe = function (int $kampagne) use ($mk): void {
    foreach ($mk->empfaenger($kampagne, 'neu') as $e) {
        $mk->entwurfSpeichern((int)$e['id'], 'Betreff', 'Text');
    }
};
$sende = function (int $kampagne) use ($mk, &$post, $entwuerfe): array {
    $entwuerfe($kampagne);
    $post = [];
    $mk->versandStarten($kampagne, true);
    $mk->sendenSchritt($kampagne);
    return $post;
};
$zeile = fn(int $kampagne, int $kontakt): array => array_values(array_filter($mk->empfaenger($kampagne), fn($e) => (int)$e['kontakt_id'] === $kontakt))[0];
$ungeklaert = fn(int $kontakt) => $t->status->setzen($kontakt, 'mail', ['status' => 'ungeklaert'], $u);

$kunden = [];
foreach (['Alpha', 'Beta', 'Gamma', 'Delta', 'Rest'] as $name) {
    $kunden[$name] = $t->firma($name);
    $t->rechnung($kunden[$name], '2025-01-15');
}
$unklar = $t->firma('Unklar', [], false);
$t->rechnung($unklar, '2025-01-15');
$ohneErlaubnis = $t->person($kunden['Alpha'], 'Ohne', 'ohne@kunde.test');
$fremd = new BkTest($pdo, $o2, $u2);
$fremdId = $fremd->firma('Fremd');

// Annehmen: Ablehnungen legen nichts an
$nimm = fn(array $auswahl, string $anlass = 'bad', string $text = '') => $bk->annehmen($auswahl, $anlass, $text, 12, $u, $heute);
erwarteFehler(fn() => $nimm([]), 'Kunden', 'Ohne Auswahl abgelehnt');
erwarteFehler(fn() => $nimm([$kunden['Alpha'] => $kunden['Alpha']], 'gibtsnicht'), 'Anlass', 'Unbekannter Anlass abgelehnt');
erwarteFehler(fn() => $nimm([$kunden['Alpha'] => $kunden['Alpha']], 'neutral', '  '), 'Anlass', 'Eigener Anlass braucht einen Text');
erwarteFehler(fn() => $nimm([$kunden['Alpha'] => $kunden['Alpha'], $unklar => $unklar]), 'Unklar', 'Kunde mit ungeklärtem Status abgelehnt, mit Namen');
erwarteFehler(fn() => $nimm([$fremdId => $fremdId]), 'nicht mehr', 'Fremder Kunde abgelehnt');
erwarteFehler(fn() => $nimm([$kunden['Alpha'] => $kunden['Beta']]), 'Empfänger', 'Empfänger eines anderen Kunden abgelehnt');
erwarteFehler(fn() => $nimm([$kunden['Alpha'] => $ohneErlaubnis]), 'Empfänger', 'Person ohne Mailerlaubnis abgelehnt');
pruefe($kampagnen() === 0 && count($namen()) === 5, 'Nach den Ablehnungen gibt es keine Kampagne und alle Vorschläge noch');
(new Plattform($pdo))->pilotSetzen($o, false);
erwarteFehler(fn() => $nimm([$kunden['Alpha'] => $kunden['Alpha']]), 'nicht freigeschaltet', 'Ohne Pilot abgelehnt');
(new Plattform($pdo))->pilotSetzen($o, true);

// Annehmen
$bk->ueberspringen([$kunden['Rest'], $fremdId], $u, $heute);
pruefe(!in_array('Rest', $namen(), true) && (int)$pdo->query("SELECT COUNT(*) FROM kbs_mkt_vorschlaege WHERE org_id = $o")->fetchColumn() === 1, 'Übersprungen: kein Vorschlag mehr, fremder Kunde ignoriert');
$auswahl = array_combine(array_slice(array_values($kunden), 0, 4), array_slice(array_values($kunden), 0, 4));
$kid = $nimm($auswahl);
$k = $mk->kampagne($kid);
pruefe($k['name'] === 'Bestandskunden: Badmodernisierung 12/2026' && $k['status'] === 'entwurf' && $k['anlass'] === 'bad', 'Kampagne in Vorbereitung mit Anlass');
pruefe($k['betreff_vorlage'] === 'Denken Sie über ein neues Bad nach?' && str_starts_with($k['text_vorlage'], '{anrede},') && trim($k['briefing']) !== '', 'Vorlage und Briefing gefüllt');
pruefe($k['followup_tage'] === null && (int)$k['tracking'] === 0 && array_unique(array_column($mk->empfaenger($kid), 'status')) === ['neu'] && count($mk->empfaenger($kid)) === 4, 'Kein Follow-up, kein Tracking, vier Empfänger ohne Entwurf');
pruefe($namen() === [], 'Angenommene Kunden werden nicht mehr vorgeschlagen');
erwarteFehler(fn() => $nimm($auswahl), 'nicht mehr', 'Zweiter Klick abgelehnt');
pruefe($kampagnen() === 1, 'Weiterhin genau eine Kampagne');
$mk->kampagneSpeichern($kid, ['name' => 'Umbenannt', 'briefing' => $k['briefing'], 'betreff_vorlage' => 'B', 'text_vorlage' => 'T', 'followup' => 1, 'followup_tage' => 3, 'followup_text' => 'Nachfrage', 'tracking' => 1], $u);
$k = $mk->kampagne($kid);
pruefe($k['name'] === 'Umbenannt' && $k['anlass'] === 'bad' && $k['followup_tage'] === null && (int)$k['tracking'] === 0, 'Follow-up und Tracking lassen sich bei einem Anlass nicht einschalten');
$mk->kampagneLoeschen($kid);
pruefe(count($namen()) === 4, 'Gelöschte Kampagne: Die Kunden werden wieder vorgeschlagen');
$neutral = $nimm([$kunden['Delta'] => $kunden['Delta']], 'neutral', "Wir haben jetzt\nauch Solaranlagen im Angebot");
pruefe(str_contains($mk->kampagne($neutral)['text_vorlage'], 'wieder melden. Wir haben jetzt auch Solaranlagen im Angebot. Wenn das'), 'Eigener Anlass steht als Satz im Text');

// Versand mit Anlass
$kid = $nimm(array_slice($auswahl, 0, 3, true));
$entwuerfe($kid);
$ungeklaert($kunden['Beta']);
$mk->sperren('gamma@kunde.test');
(new Plattform($pdo))->pilotSetzen($o, false);
pruefe($sende($kid) === ['alpha@kunde.test'], 'Mit Anlass geht die Mail nur an Erlaubte, auch wenn der Pilot inzwischen aus ist');
$beta = $zeile($kid, $kunden['Beta']);
pruefe($beta['status'] === 'ausgelassen' && str_contains((string)$beta['fehler'], 'Werbestatus ungeklärt'), 'Ungeklärt: ausgelassen mit Grund');
pruefe($zeile($kid, $kunden['Gamma'])['status'] === 'gesperrt', 'Abgemeldet: gesperrt');
pruefe($mk->kampagne($kid)['status'] === 'versendet', 'Die Kampagne ist trotzdem abgeschlossen');
(new Plattform($pdo))->pilotSetzen($o, true);

// andere Kampagnen
$andere = fn(string $name, bool $followup = false): int => $mk->kampagneSpeichern(null, ['name' => $name, 'followup' => $followup ? 1 : 0, 'followup_tage' => 1, 'followup_text' => 'Nachfrage'], $u);
$k2 = $andere('Messe', true);
$mk->kontakteHinzufuegen($k2, [$unklar]);
$mk->csvImportieren($k2, [['email' => 'csv@kunde.test', 'nachname' => 'Csv']]);
$csv = (int)array_values(array_filter($mk->empfaenger($k2), fn($e) => $e['email'] === 'csv@kunde.test'))[0]['kontakt_id'];
$entwuerfe($k2);
// Widerspruch nur im Werbestatus, wie nach dem Zurückspielen eines Standes ohne Sperreintrag
$nurStatus = function (string $email) use ($pdo, $o, $t): void {
    (new Werbestatus($pdo, $o))->ausSperrliste($email, 'widersprochen', 'Test');
};
$nurStatus('csv@kunde.test');
pruefe($sende($k2) === ['unklar@kunde.test'], 'Andere Kampagne im Piloten: ungeklärt geht hinaus, widersprochen nicht');
pruefe($zeile($k2, $csv)['status'] === 'gesperrt', 'Widersprochener CSV-Kontakt ist gesperrt');
$pdo->exec("UPDATE kbs_mkt_empfaenger SET status = 'fehler' WHERE kampagne_id = $k2 AND kontakt_id = $csv");
$mk->fehlerWiederholen($k2);
$post = [];
$mk->sendenSchritt($k2);
pruefe($post === [], 'Auch „Fehler wiederholen“ sendet nicht an Widersprochene');
$nurStatus('unklar@kunde.test');
Marketing::followupsSenden($pdo, time() + 2 * 86400);
pruefe($post === [], 'Auch das Follow-up geht nicht an Widersprochene');
$ohnePilot = new Marketing($pdo, $o2);
$k3 = $ohnePilot->kampagneSpeichern(null, ['name' => 'Ohne Pilot'], $u2);
(new Plattform($pdo))->pilotSetzen($o2, false);
$p3 = $fremd->person($fremdId, 'Normal', 'normal@fremd.test');
$ohnePilot->kontakteHinzufuegen($k3, [$p3]);
$ohnePilot->entwurfSpeichern((int)$ohnePilot->empfaenger($k3)[0]['id'], 'B', 'T');
$ohnePilot->versandStarten($k3, true);
$ohnePilot->sendenSchritt($k3);
pruefe($post === ['normal@fremd.test'], 'Ohne Pilot bleibt der Versand unverändert');

// Ergebnis
$alpha = (int)$zeile($kid, $kunden['Alpha'])['id'];
$c1 = $mk->chanceAnlegen($alpha, $u);
pruefe((int)$mk->empfaengerNachId($alpha)['chance_id'] === $c1, 'Verkaufschance ist mit dem Empfänger verknüpft');
$c2 = $t->chance($kunden['Beta'], 'neu');
$pdo->exec("UPDATE kbs_mkt_empfaenger SET chance_id = $c2 WHERE kampagne_id = $kid AND kontakt_id = {$kunden['Beta']}");
$t->rechnung($kunden['Alpha'], '2027-01-10', ['status' => 'entwurf', 'chance_id' => $c1]);
pruefe($bk->ergebnis($kid)['auftraege'] === 0, 'Rechnungsentwurf ist noch kein Folgeauftrag');
$t->rechnung($kunden['Alpha'], '2027-01-10', ['status' => 'offen', 'chance_id' => $c1]);
$t->rechnung($kunden['Alpha'], '2027-02-10', ['status' => 'offen', 'chance_id' => $c1]);
$t->rechnung($kunden['Beta'], '2027-01-10', ['status' => 'storniert', 'chance_id' => $c2]);
$erg = $bk->ergebnis($kid);
pruefe($erg['chancen'] === 2 && $erg['auftraege'] === 1 && $erg['angenommen'] === 3, 'Ergebnis: 3 angenommen, 2 Chancen, 1 Folgeauftrag – ' . json_encode($erg));
pruefe($bk->ergebnis($neutral)['uebersprungen'] === 1 && $erg['uebersprungen'] === 0, 'Übersprungene zählen bei der nächsten Kampagne, nicht doppelt');

// Zurückspielen eines Standes von vor dem Versand
$spaet = $t->firma('Spät');
$t->rechnung($spaet, '2025-01-15');
$sicherung = new Datensicherung($pdo, $o);
$datei = $sicherung->sichern('Admin')['datei'];
$kid = $nimm([$spaet => $spaet]);
$sende($kid);
$sicherung->zurueckspielen($datei, 'Admin', $u);
Datensicherung::fortsetzen($o);
pruefe($mk->kampagne($kid) === null && $t->kontakte->nachId($spaet) !== null && !in_array('Spät', $namen(), true), 'Nach dem Zurückspielen wird ein angeschriebener Kunde nicht erneut vorgeschlagen');
MarketingMail::$abfangen = null;
