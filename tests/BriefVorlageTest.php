<?php
// Briefvorlage der Geschäftsbriefe und getrenntes Briefpapier
$pdo = Db::get();
[$o] = testOrg($pdo, 'briefvorlage');
[$fremd] = testOrg($pdo, 'briefvorlage-fremd');
$v = new BriefVorlage($pdo, $o);

pruefe(BriefVorlage::standard() === ['gruss' => 'Mit freundlichen Grüßen', 'kopfband' => true, 'absenderzeile' => true, 'fusszeile' => true,
    'bankverbindung' => false, 'fusszeile_bestaetigt' => false, 'logo' => 'rechts', 'schrift' => 'normal', 'briefpapier_seite1' => null,
    'briefpapier_folge' => null, 'rand_oben' => 45, 'rand_unten' => 35], 'Standardwerte der Briefvorlage');
pruefe($v->laden() === BriefVorlage::standard(), 'Ohne Eintrag gilt der Standard');

$gespeichert = $v->speichern(['gruss' => 'Herzliche Grüße aus Rothenburg', 'bankverbindung' => '1', 'logo' => 'links', 'rand_oben' => '50']);
pruefe($v->laden() === $gespeichert && $gespeichert['bankverbindung'] === true && $gespeichert['rand_oben'] === 50, 'Speichern und Laden');
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
$roh = (string)$pdo->query("SELECT vorlage FROM kbs_brief_vorlagen WHERE org_id = $o")->fetchColumn();
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TresorStatement::class]);
pruefe($roh !== '' && !str_contains($roh, 'Rothenburg'), 'Vorlage liegt verschlüsselt in der Datenbank');

erwarteFehler(fn() => $v->speichern(['fusszeile' => '']), 'Fußzeile', 'Fußzeile nicht ohne bestätigtes Briefpapier abschaltbar');
erwarteFehler(fn() => $v->speichern(['gruss' => str_repeat('a', 101)]), 'Grußformel', 'Grußformel höchstens 100 Zeichen');
erwarteFehler(fn() => $v->speichern(['rand_unten' => '5']), 'mm', 'Unterer Rand hat eine Untergrenze');
$pdo->prepare('INSERT INTO kbs_brief_papier (org_id, datei, erstellt_am) VALUES (?, ?, NOW())')->execute([$fremd, str_repeat('a', 32) . '.jpg']);
$fremdesPapier = (int)$pdo->lastInsertId();
erwarteFehler(fn() => $v->speichern(['briefpapier_seite1' => (string)$fremdesPapier]), 'nicht gefunden', 'Fremdes Briefpapier wird abgelehnt');
$v->zuruecksetzen();
pruefe($v->laden() === BriefVorlage::standard(), 'Zurücksetzen');

pruefe(BriefPapier::ordner(1) !== RechnungBriefpapier::ordner(1), 'Briefpapier der Briefe liegt in einem eigenen Ordner');
pruefe(BriefPapier::ordner($o) !== '' && !str_starts_with(BriefPapier::ordner($o), KBS_WURZEL), 'Tests schreiben nicht nach daten/brief-papier');
$bild = __DIR__ . '/dateien/briefpapier/gueltig.jpg';
$papier = new BriefPapier($pdo, $o);
$id = (int)$papier->speichern(['tmp_name' => $bild, 'error' => UPLOAD_ERR_OK], false);
pruefe($id > 0 && is_file((string)$papier->pfad($id)), 'Briefpapier speichern und wiederfinden');
pruefe((new RechnungBriefpapier($pdo, $o))->pfad($id) === null, 'Rechnungen sehen das Briefpapier der Briefe nicht');
pruefe((int)$v->speichern(['briefpapier_seite1' => (string)$id])['briefpapier_seite1'] === $id, 'Eigenes Briefpapier wählbar');
BriefPapier::dateienDerOrganisationLoeschen($o);
pruefe($papier->pfad($id) === null, 'Löschen der Organisation entfernt die Dateien');
