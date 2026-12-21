<?php
// Geschäftsbrief: als versendet markieren und ins Archiv legen
$pdo = Db::get();
[$o, $adminId] = testOrg($pdo, 'briefversand');
$orgs = new Organisationen($pdo);
$org = $orgs->nachId($o);
$anna = (new Benutzer($pdo, $o))->einladen(['name' => 'Anna Autor', 'email' => 'anna@briefversand.test', 'benutzername' => 'anna'], 'mitglied', $org, 'u', fn() => null);
$pdo->prepare("UPDATE kbs_benutzer SET apps_gesperrt = 'archiv' WHERE id = ?")->execute([$anna]);
$briefe = new Briefe($pdo, $o, $anna, false);
$archiv = Archiv::fuerOrg($pdo, $o, $anna);
pruefe($archiv !== null, 'Organisation hat das Archiv');
$eingabe = ['empfaenger' => "Muster AG\nWeg 1\n90402 Nürnberg", 'betreff' => 'Angebot', 'anrede' => 'Guten Tag,', 'text' => 'Erste Fassung.', 'datum' => '2026-03-02'];
$id = $briefe->speichern(null, $eingabe);
$zeilen = fn() => (int)$pdo->query("SELECT COUNT(*) FROM kbs_brief_versand WHERE brief_id = $id")->fetchColumn();

pruefe($briefe->versandPdf($id) === null, 'Vor dem Versand keine gespeicherte Fassung');
erwarteFehler(fn() => $briefe->versendetMarkieren($id, '2026-13-01', $org), 'Versanddatum', 'Ungültiges Versanddatum');
$briefe->versendetMarkieren($id, '2026-03-03', $org);
$versendet = $briefe->versandPdf($id);
pruefe($briefe->finden($id)['status'] === 'versendet' && $zeilen() === 1 && str_starts_with((string)$versendet, '%PDF'), 'Als versendet markiert, PDF gespeichert');
$datei = Briefe::ordner($o) . '/' . $pdo->query("SELECT datei FROM kbs_brief_versand WHERE brief_id = $id")->fetchColumn();
pruefe(is_file($datei) && !str_starts_with((string)file_get_contents($datei), '%PDF'), 'PDF liegt verschlüsselt auf der Platte');
$briefe->versendetMarkieren($id, '2026-03-03', $org);
pruefe($zeilen() === 1, 'Doppelklick: keine zweite Versandzeile');
$briefe->speichern($id, ['text' => 'Zweite Fassung.'] + $eingabe);
pruefe($briefe->versandPdf($id) === $versendet, 'Ändern lässt die versendete Fassung unberührt');

$erster = $briefe->archivieren($id, $org);
$e1 = $archiv->finden($erster, true);
pruefe($e1['sha256'] === hash('sha256', $versendet) && $e1['bezug_typ'] === 'brief' && (int)$e1['bezug_id'] === $id && $e1['dokumentart'] === 'geschaeftsbrief'
    && $briefe->finden($id)['archiv_id'] === $erster, 'Archiviert wird die versendete Fassung');
erwarteFehler(fn() => $briefe->archivieren($id, $org), 'schon im Archiv', 'Gleiche Fassung nicht doppelt');
$briefe->versendetMarkieren($id, '2026-03-05', $org);
$zweiter = $briefe->archivieren($id, $org);
pruefe($zweiter !== $erster && (int)$archiv->finden($zweiter, true)['vorgaenger_id'] === $erster, 'Neuer Versand wird neue Version');
pruefe((new Briefe($pdo, $o, $adminId, true))->liste()[0]['versendet_am'] === '2026-03-05', 'Liste zeigt das letzte Versanddatum');

$entwurf = $briefe->speichern(null, ['betreff' => 'Nur Entwurf'] + $eingabe);
$nr = $briefe->archivieren($entwurf, $org);
pruefe($archiv->finden($nr, true)['sha256'] === hash('sha256', BriefPdf::erzeugen($pdo, $org, $briefe->finden($entwurf), $anna)), 'Nie versendet: aktueller Stand');
$briefe->loeschen($entwurf);
pruefe($briefe->finden($entwurf) === null && $archiv->finden($nr, true) !== null, 'Entwurf löschen: Archiveintrag bleibt');

$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = 'archiv' WHERE id = ?")->execute([$o]);
erwarteFehler(fn() => $briefe->archivieren($id, $orgs->nachId($o)), 'Archiv', 'Ohne Archiv-App Fehler');
Briefe::dateienDerOrganisationLoeschen($o);
pruefe(!is_file($datei), 'Löschen der Organisation entfernt die PDFs');
