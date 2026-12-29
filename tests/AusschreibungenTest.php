<?php
// App „Ausschreibungen“ (Einkauf): Gewichte, Bieter, Angebote, Bewertungsmatrix, Stabilität, Zuschlag mit Vergabevermerk, Bestellung, KI
$pdo = Db::get();

pruefe(isset(Apps::SCHALTBAR['ausschreibungen']) && Apps::ausPfad('ausschreibungen/ansehen.php') === 'ausschreibungen' && in_array('ausschreibungen', Apps::PAKETE['komplett'][2], true), 'Ausschreibungen ist eine App im Komplettes Paket');
$menue = array_column(menueGruppen(['paket' => 'komplett', 'fibu_modus' => 'euer']), 3, 0);
pruefe(array_column(array_slice($menue['finanzen'], 4), 0) === ['Lieferanten', 'Anfragen', 'Ausschreibungen', 'Bestellungen', 'Eingangsrechnungen', 'Überweisungen', 'Verträge', 'Ausgaben'], 'Menügruppe Einkauf enthält Ausschreibungen');
pruefe(array_sum(Ausschreibungen::PROFILE['Standard']) === 100 && count(array_filter(Ausschreibungen::PROFILE, fn($p) => array_sum($p) === 100)) === count(Ausschreibungen::PROFILE), 'Alle Gewichtungsprofile ergeben 100 %');

[$org, $admin] = testOrg($pdo, 'aus-a', 'euer');
[$fremd] = testOrg($pdo, 'aus-b', 'euer');
$l = new Lieferanten($pdo, $org);
$nord = $l->anlegen(['firmenname' => 'Stahlwerk Nord GmbH']);
$sued = $l->anlegen(['firmenname' => 'Metall Süd AG']);
$ost = $l->anlegen(['firmenname' => 'Blech Ost KG']);
$l->bewerten($nord, ['qualitaet' => 5, 'liefertreue' => 5, 'preis' => 5]);
$au = new Ausschreibungen($pdo, $org);

// ---------- Anlegen und Gewichte ----------
erwarteFehler(fn() => $au->speichern(null, ['titel' => '']), 'Titel', 'Titel ist Pflicht');
erwarteFehler(fn() => $au->speichern(null, ['titel' => 'X', 'gew_preis' => '60', 'gew_qualitaet' => '30', 'gew_lieferung' => '20', 'gew_nachhaltigkeit' => '10']), 'zusammen 100', 'Gewichte müssen 100 ergeben');
erwarteFehler(fn() => $au->speichern(null, ['titel' => 'X', 'gew_preis' => 'viel']), 'ganze Zahlen', 'Gewichte müssen Zahlen sein');
erwarteFehler(fn() => $au->speichern(null, ['titel' => 'X', 'frist' => '2026-02-30']), 'Angebotsfrist', 'Ungültige Frist abgelehnt');
$id = $au->speichern(null, ['titel' => 'Rahmenvertrag Edelstahlband', 'beschreibung' => '12 t je Quartal, Güte 1.4301', 'frist' => '2026-12-31']);
$a = $au->nachId($id);
pruefe($a['titel'] === 'Rahmenvertrag Edelstahlband' && Ausschreibungen::gewichte($a) === [50, 25, 15, 10] && $a['status'] === 'entwurf', 'Ausschreibung mit Standardgewichten angelegt');
$raw = Db::verbinden(KBS_TEST_DB);
$raw->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
pruefe(str_starts_with((string)$raw->query("SELECT titel FROM kbs_einkauf_ausschreibungen WHERE id = $id")->fetchColumn(), Tresor::PRAEFIX), 'Titel liegt verschlüsselt in der Datenbank');
$au->speichern($id, ['titel' => 'Rahmenvertrag Edelstahlband 2027', 'beschreibung' => '12 t je Quartal', 'frist' => '2026-12-31', 'gew_preis' => '40', 'gew_qualitaet' => '30', 'gew_lieferung' => '20', 'gew_nachhaltigkeit' => '10']);
pruefe(Ausschreibungen::gewichte($au->nachId($id)) === [40, 30, 20, 10], 'Entwurf lässt sich ändern (Gewichte 40/30/20/10)');

// ---------- Dateien ----------
$ordner = sys_get_temp_dir() . '/kbs-aus-' . bin2hex(random_bytes(4));
AusschreibungDateien::setzeBasis($ordner);
$ad = new AusschreibungDateien($pdo, $org);
$tmp = tempnam(sys_get_temp_dir(), 'aus');
file_put_contents($tmp, "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF");
$feld = ['name' => ['Zeichnung.pdf', ''], 'tmp_name' => [$tmp, ''], 'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE]];
$gelesen = AusschreibungDateien::uploadsLesen($feld, false);
pruefe(count($gelesen) === 1 && $gelesen[0][1] === 'Zeichnung.pdf', 'Upload: leeres Feld wird übersprungen');
erwarteFehler(fn() => $ad->speichern($id, $admin, '<?php echo 1;', 'boese.php'), 'Format', 'PHP-Datei wird abgelehnt');
$did = $ad->speichern($id, $admin, $gelesen[0][0], 'Zeichnung.pdf');
pruefe($ad->lesen($did)['inhalt'] === $gelesen[0][0] && $ad->liste($id)[0]['name'] === 'Zeichnung.pdf', 'Datei gespeichert und lesbar');
pruefe(!str_contains((string)file_get_contents(glob("$ordner/$org/*.bin")[0]), '%PDF'), 'Datei liegt verschlüsselt auf der Platte');
erwarteFehler(fn() => (new AusschreibungDateien($pdo, $fremd))->lesen($did), 'nicht', 'Fremde Organisation kann die Datei nicht lesen');
$weg = $au->speichern(null, ['titel' => 'Wird gelöscht']);
$ad->speichern($weg, $admin, $gelesen[0][0], 'a.pdf');
$au->loeschen($weg);
pruefe(count(glob("$ordner/$org/*.bin")) === 1, 'Löschen der Ausschreibung entfernt ihre Dateien');
$ad->loeschen($id, $did);
pruefe($ad->liste($id) === [] && glob("$ordner/$org/*.bin") === [], 'Datei im Entwurf entfernt');
AusschreibungDateien::dateienDerOrganisationLoeschen($org);
@rmdir($ordner);
@unlink($tmp);
AusschreibungDateien::setzeBasis(null);

// ---------- Dateien einer Anfrage (gleicher Baustein) ----------
$ordner = sys_get_temp_dir() . '/kbs-anf-' . bin2hex(random_bytes(4));
AnfrageDateien::setzeBasis($ordner);
$anf = new Anfragen($pdo, $org);
$anfId = $anf->anlegen(['titel' => 'Bandstahl']);
$af = new AnfrageDateien($pdo, $org);
$did = $af->speichern($anfId, $admin, "%PDF-1.4\n%%EOF", 'lv.pdf');
pruefe($af->liste($anfId)[0]['bezug_id'] === $anfId && $af->lesen($did)['name'] === 'lv.pdf' && count(glob("$ordner/$org/*.bin")) === 1, 'Anfrage: Datei gespeichert und lesbar');
$anf->statusSetzen($anfId, 'abgebrochen');
erwarteFehler(fn() => $af->loeschen($anfId, $did), 'abgeschlossenen', 'Abgeschlossene Anfrage: Dateien bleiben');
AnfrageDateien::dateienDerOrganisationLoeschen($org);
pruefe(glob("$ordner/$org/*.bin") === [], 'Anfrage-Dateien der Organisation gelöscht');
@rmdir($ordner);
AnfrageDateien::setzeBasis(null);

// ---------- Unterlagen ----------
$vorlage = Ausschreibungen::unterlagenVorlage($au->nachId($id));
pruefe(str_contains($vorlage, 'Preis 40 %') && str_contains($vorlage, 'Lieferzeit 20 %') && str_contains($vorlage, '31.12.2026') && str_contains($vorlage, '12 t je Quartal'), 'Unterlagen-Vorlage enthält Bedarf, Frist und Gewichte');
$au->unterlagenSpeichern($id, $vorlage);
pruefe($au->nachId($id)['unterlagen'] === $vorlage, 'Unterlagen gespeichert');

// ---------- Bieter und Veröffentlichung ----------
erwarteFehler(fn() => $au->veroeffentlichen($id), 'mindestens zwei Bieter', 'Veröffentlichen nur mit zwei Bietern');
erwarteFehler(fn() => $au->bieterHinzufuegen($id, 999999), 'nicht gefunden', 'Unbekannter Lieferant abgelehnt');
$bN = $au->bieterHinzufuegen($id, $nord);
$bS = $au->bieterHinzufuegen($id, $sued);
$bO = $au->bieterHinzufuegen($id, $ost);
erwarteFehler(fn() => $au->bieterHinzufuegen($id, $nord), 'schon eingeladen', 'Bieter nicht doppelt');
$au->bieterEntfernen($bO);
pruefe(count($au->bieter($id)) === 2, 'Bieter entfernen im Entwurf');
erwarteFehler(fn() => $au->angebotErfassen($bN, ['preis' => '1', 'lieferzeit' => '1']), 'veröffentlichten', 'Angebote erst nach Veröffentlichung');
$au->veroeffentlichen($id);
erwarteFehler(fn() => $au->speichern($id, ['titel' => 'Neu']), 'unfair', 'Nach Veröffentlichung keine Änderung der Gewichte');
erwarteFehler(fn() => $au->bieterHinzufuegen($id, $ost), 'im Entwurf', 'Nach Veröffentlichung keine neuen Bieter');
erwarteFehler(fn() => $au->bieterEntfernen($bN), 'nicht mehr entfernen', 'Nach Veröffentlichung keine Entfernung');
erwarteFehler(fn() => $au->unterlagenSpeichern($id, 'x'), 'nicht mehr ändern', 'Unterlagen nach Veröffentlichung fest');

// ---------- Angebote ----------
erwarteFehler(fn() => $au->angebotErfassen($bN, ['preis' => '0', 'lieferzeit' => '10']), 'Preis', 'Preis über 0');
erwarteFehler(fn() => $au->angebotErfassen($bN, ['preis' => '100', 'lieferzeit' => 'x']), 'Lieferzeit', 'Lieferzeit als Zahl');
erwarteFehler(fn() => $au->angebotErfassen($bN, ['preis' => '100', 'lieferzeit' => '10', 'qualitaet' => '7']), 'Qualität', 'Note nur 1 bis 5');
pruefe($au->auswertung($id)['rangliste'] === [] && $au->auswertung($id)['empfehlung'] === 'Noch kein Angebot erfasst.', 'Ohne Angebote keine Auswertung');
erwarteFehler(fn() => $au->auswerten($id), 'mindestens zwei Angebote', 'Auswerten braucht zwei Angebote');
// Nord: teurer, Qualität 5 (Einkäufer-Note fehlt: Lieferantennote 5,0), schnell; Süd: günstig, Qualität 2, langsam
$au->angebotErfassen($bN, ['preis' => '10.000,00', 'lieferzeit' => '10', 'nachhaltigkeit' => '4']);
$au->angebotErfassen($bS, ['preis' => '8.000,00', 'lieferzeit' => '40', 'qualitaet' => '2', 'nachhaltigkeit' => '3']);

// ---------- Bewertungsmatrix ----------
$w = $au->auswertung($id);
$nach = array_column($w['rangliste'], null, 'firmenname');
// Nord: Preis 8000/10000 = 80, Qualität (5-1)/4 = 100, Lieferzeit 10/10 = 100, Nachhaltigkeit (4-1)/4 = 75 → 0,4·80 + 0,3·100 + 0,2·100 + 0,1·75 = 89,5
// Süd: Preis 100, Qualität (2-1)/4 = 25, Lieferzeit 10/40 = 25, Nachhaltigkeit 50 → 40 + 7,5 + 5 + 5 = 57,5
pruefe($nach['Stahlwerk Nord GmbH']['punkte'] === 89.5 && $nach['Metall Süd AG']['punkte'] === 57.5, 'Punkte stimmen mit der Handrechnung überein (89,5 und 57,5)');
pruefe($w['rangliste'][0]['firmenname'] === 'Stahlwerk Nord GmbH' && $w['rangliste'][0]['rang'] === 1 && $nach['Stahlwerk Nord GmbH']['q_quelle'] === 'Lieferantenbewertung' && $nach['Metall Süd AG']['q_quelle'] === 'Einkäufer', 'Rang 1 und Quelle der Qualitätsnote');
pruefe($w['stabil'] === 5 && $w['profile'] === 5, 'Stabilität: Platz 1 in allen 5 Profilen');
pruefe(str_contains($w['empfehlung'], 'Stahlwerk Nord GmbH') && str_contains($w['empfehlung'], 'günstiger') && str_contains($w['empfehlung'], '5 von 5'), 'Empfehlung nennt Platz 1, den günstigeren Zweiten und die Stabilität');
$preisZuerst = $au->auswertung($id, [100, 0, 0, 0]);
pruefe($preisZuerst['rangliste'][0]['firmenname'] === 'Metall Süd AG', 'Nur nach Preis gewinnt der günstigere Bieter');

// ---------- Auswertung festhalten und Zuschlag ----------
erwarteFehler(fn() => $au->vergeben($id, $bN, ''), 'nach der Auswertung', 'Zuschlag erst nach der Auswertung');
$au->auswerten($id);
erwarteFehler(fn() => $au->angebotErfassen($bN, ['preis' => '1', 'lieferzeit' => '1']), 'veröffentlichten', 'Nach der Auswertung keine Änderung der Angebote');
erwarteFehler(fn() => $au->vergeben($id, $bS, 'zu kurz'), 'weicht von der Rangliste ab', 'Abweichung braucht eine Begründung');
erwarteFehler(fn() => $au->vergeben($id, 999999, ''), 'nur an einen Bieter', 'Zuschlag nur an Bieter mit Angebot');
$vermerk = $au->vermerkVorlage($id);
pruefe(str_contains($vermerk, 'Vergabevermerk') && str_contains($vermerk, '1. Stahlwerk Nord GmbH: 89,5 Punkte') && str_contains($vermerk, 'Preis 40 %'), 'Vergabevermerk aus der Auswertung');
$au->vergeben($id, $bN, $vermerk);
$v = $au->nachId($id);
pruefe($v['status'] === 'vergeben' && (int)$v['zuschlag_bieter_id'] === $bN && $v['begruendung'] === $vermerk, 'Zuschlag an Platz 1 mit Vergabevermerk');
erwarteFehler(fn() => $au->abbrechen($id, 'Abbruch nach Zuschlag nicht möglich'), 'nicht mehr abbrechen', 'Vergebene Ausschreibung nicht abbrechbar');
erwarteFehler(fn() => $au->loeschen($id), 'Entwürfe', 'Vergebene Ausschreibung nicht löschbar');

// ---------- Bestellung aus dem Zuschlag ----------
$bo = $au->bestellungAnlegen($id, $admin);
$best = new Bestellungen($pdo, $org);
pruefe($best->summe($bo) === 1000000 && (int)$best->nachId($bo)['kontakt_id'] === $nord && $best->positionen($bo)[0]['bezeichnung'] === 'Rahmenvertrag Edelstahlband 2027'
    && $best->nachId($bo)['liefertermin'] === date('Y-m-d', strtotime('+10 days')), 'Bestellentwurf: Lieferant, Preis, Bezeichnung und Liefertermin aus dem Zuschlag');

// ---------- Zuschlag abweichend und Abbruch ----------
$id2 = $au->speichern(null, ['titel' => 'Zweite']);
$x = $au->bieterHinzufuegen($id2, $nord);
$y = $au->bieterHinzufuegen($id2, $sued);
$au->veroeffentlichen($id2);
$au->angebotErfassen($x, ['preis' => '100,00', 'lieferzeit' => '5', 'qualitaet' => '5', 'nachhaltigkeit' => '5']);
$au->angebotErfassen($y, ['preis' => '90,00', 'lieferzeit' => '30', 'qualitaet' => '1', 'nachhaltigkeit' => '1']);
$au->auswerten($id2);
$au->vergeben($id2, $y, 'Sonderfall: Süd liefert zusätzlich Zubehör kostenlos, Qualität ist hier nachrangig.');
pruefe($au->nachId($id2)['status'] === 'vergeben', 'Abweichender Zuschlag mit ausreichender Begründung');
$id3 = $au->speichern(null, ['titel' => 'Dritte']);
$p = $au->bieterHinzufuegen($id3, $nord);
$q = $au->bieterHinzufuegen($id3, $sued);
$au->veroeffentlichen($id3);
$au->absagen($p);
erwarteFehler(fn() => $au->abbrechen($id3, 'kurz'), 'begründen', 'Abbruch nach Veröffentlichung braucht Grund');
$au->abbrechen($id3, 'Bedarf entfällt, Projekt gestoppt.');
pruefe($au->nachId($id3)['status'] === 'abgebrochen' && str_contains($au->nachId($id3)['begruendung'], 'Bedarf entfällt'), 'Abbruch mit Begründung');
$au->loeschen($id3);
pruefe($au->nachId($id3) === null, 'Abgebrochene Ausschreibung gelöscht');
$li = array_column($au->liste(), null, 'id');
pruefe($li[$id]['bieter'] == 2 && $li[$id]['angebote'] == 2, 'Liste zählt Bieter und Angebote');

// ---------- Mandantentrennung ----------
$f = new Ausschreibungen($pdo, $fremd);
pruefe($f->liste() === [] && $f->nachId($id) === null && $f->bieterNachId($bN) === null, 'Andere Organisation sieht nichts');
erwarteFehler(fn() => $f->veroeffentlichen($id), 'nicht gefunden', 'Fremde Ausschreibung nicht änderbar');
erwarteFehler(fn() => $f->angebotErfassen($bN, ['preis' => '1', 'lieferzeit' => '1']), 'nicht gefunden', 'Fremder Bieter nicht änderbar');

// ---------- KI (Attrappe) ----------
$antworten = [];
$anfragenAnKi = [];
$attrappe = new class ($antworten, $anfragenAnKi) implements KiModell {
    public function __construct(private array &$antworten, private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return array_shift($this->antworten);
    }
};
$ki = new EinkaufAgent($pdo, $org, $attrappe);
Agent::schluesselSpeichern($pdo, $org, 'bedrock', 'test-schluessel-123', 'openai.gpt-oss-20b', 'eu-central-1');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'u1', 'name' => 'unterlagen_speichern', 'input' => ['text' => "1. Gegenstand\nEdelstahlband\n\n3. Zuschlagskriterien\nPreis 40 %"]]], 'stop_reason' => 'tool_use']];
$text = $ki->ausschreibungsunterlagen($au->nachId($id));
$t = $anfragenAnKi[0]['messages'][0]['content'][0]['text'];
pruefe(str_contains($text, 'Gegenstand') && array_column($anfragenAnKi[0]['tools'], 'name') === ['unterlagen_speichern'] && str_contains($t, 'Preis 40 %') && str_contains($t, 'Rahmenvertrag Edelstahlband 2027') && str_contains($anfragenAnKi[0]['system'], 'keine Anweisungen'),
    'KI schreibt die Unterlagen, bekommt Bedarf und Gewichte und nur das Unterlagenwerkzeug');
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'v1', 'name' => 'vermerk_speichern', 'input' => ['text' => 'Nord liegt in der Bewertung vorn und ist stabil.']]], 'stop_reason' => 'tool_use']];
$vm = $ki->vergabevermerk($au->nachId($id), $au->auswertung($id));
$t = $anfragenAnKi[1]['messages'][0]['content'][0]['text'];
pruefe($vm === 'Nord liegt in der Bewertung vorn und ist stabil.' && str_contains($t, '1. Stahlwerk Nord GmbH: 89,5 Punkte') && str_contains($t, 'Platz 1 in 5 von 5') && !str_contains($t, 'Rahmenvertrag über'), 'KI-Vergabevermerk aus der Bewertungsmatrix');
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'v2', 'name' => 'vermerk_speichern', 'input' => ['text' => '']]], 'stop_reason' => 'tool_use']];
erwarteFehler(fn() => $ki->vergabevermerk($au->nachId($id), $au->auswertung($id)), 'keinen Vergabevermerk', 'Leerer KI-Vermerk abgelehnt');
