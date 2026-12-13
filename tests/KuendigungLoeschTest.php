<?php
// Löschung nach der Kündigung: Bedingungen (loeschbar), endgültiges Löschen mit Organisations-ID, Verlängern und Stoppen,
// wöchentliche Erinnerung an den Betreiber, Plattform-Aktionen bei laufender Kündigung und das Löschprotokoll (3 Jahre)
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$plattform = new Plattform($pdo);
$k = new Kuendigung($pdo);
$pw = 'Geheim-Wort-1';
$post = [];
$scheitern = []; // Adressen, an die der Versand scheitern soll
Mail::$abfangen = function (string $an, array $m) use (&$post, &$scheitern): void {
    if (in_array($an, $scheitern, true)) {
        throw new RuntimeException('Postfach nicht erreichbar');
    }
    $post[] = [$an, $m];
};
$an = function (string $adresse) use (&$post): array {
    return array_values(array_filter($post, fn($p) => $p[0] === $adresse));
};
$betreiber = fn(): array => $an(Freigabe::empfaenger());
$status = fn(int $org): string => (string)$pdo->query("SELECT freigabe_status FROM kbs_organisationen WHERE id = $org")->fetchColumn();
$t = fn(string $zeit): int => (int)strtotime($zeit);
$roh = fn(int $id, string $spalte) => $pdo->query("SELECT $spalte FROM kbs_kuendigungen WHERE id = $id")->fetchColumn();
$zipDa = fn(?string $datei): bool => $datei !== null && is_file(ExportAblage::basis() . '/' . $datei);

// Laufende Kündigungen anderer Testdateien aus dem Weg (am Ende zurückgesetzt), damit nur die eigenen fällig werden
$fremde = $pdo->query('SELECT id, vertragsende FROM kbs_kuendigungen WHERE offen = 1')->fetchAll(PDO::FETCH_KEY_PAIR);
$pdo->exec("UPDATE kbs_kuendigungen SET vertragsende = '2099-12-31' WHERE offen = 1");
$anhangOrdner = sys_get_temp_dir() . '/kbs-loesch-anhang-test-' . getmypid();
RechnungAnhaenge::setzeBasis($anhangOrdner);

$meine = [];
/** Freigegebene Kunden-Organisation mit Paketen, gekündigt am 05.12.2026 zum 31.12.2026. @return array{0:int,1:int,2:string} */
$gekuendigt = function (string $kuerzel, bool $kuendigen = true) use ($pdo, $orgs, $k, $pw, &$meine): array {
    [$org, $adminId] = testOrg($pdo, $kuerzel, 'euer', ['ust_id' => 'DE123456789']);
    $meine[] = $org;
    $pdo->prepare("UPDATE kbs_organisationen SET freigegeben_am = '2026-01-10 09:00:00' WHERE id = ?")->execute([$org]);
    Apps::paketeSpeichern($pdo, $org, ['finanzen', 'vertrieb', 'arbeit']);
    $kennung = (string)$orgs->nachId($org)['kennung'];
    if ($kuendigen) {
        $k->kuendigen($org, ['id' => $adminId], $pw, $kennung, strtotime('2026-12-05 10:00:00'));
    }
    return [$org, $adminId, $kennung];
};

// Daten mit Dateien: Logo, Profilbild, gestellte Rechnung (Archiv), Rechnungsanhang, Personaldokument
$png = KBS_WURZEL . '/assets/img/favicon.png';
$pdf = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($pdf, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
$befuellen = function (int $org, int $ben, string $marke) use ($pdo, $png, $pdf, $anhangOrdner): array {
    $logo = Logo::speichern(['error' => UPLOAD_ERR_OK, 'tmp_name' => $png, 'size' => filesize($png)], false);
    (new Organisationen($pdo))->setzeLogo($org, $logo);
    Profilbild::hochladen($pdo, $org, $ben, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $png, 'size' => filesize($png)], false);
    $kontakt = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => "$marke Kunde AG", 'email' => "kunde@$marke.test"]);
    $re = new Rechnungen($pdo, $org);
    $rid = $re->entwurfSpeichern(null, ['kontakt_id' => $kontakt, 'datum' => '2026-11-02', 'betreff' => "$marke Beratung"],
        [['text' => "$marke Beratung", 'menge' => '1', 'einheit' => 'Std.', 'einzelpreis' => '100,00', 'ust_satz' => 19]]);
    $re->stellen($rid);
    (new RechnungAnhaenge($pdo, $org))->speichern($rid, '', $ben, "$marke Anhanginhalt", 'Nachweis.txt');
    $ma = (new Personal($pdo, $org))->mitarbeiterSpeichern(null, ['vorname' => 'Lena', 'nachname' => $marke, 'email' => "lena@$marke.test", 'eintritt' => '2026-10-01',
        'urlaubstage' => '30', 'wochenstunden' => '40', 'arbeitstage' => ['1', '2', '3', '4', '5'], 'gehalt' => '3.000,00']);
    $dok = PersonalDokument::hochladen($pdo, $org, $ma, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $pdf, 'size' => filesize($pdf)],
        ['titel' => 'Arbeitsvertrag', 'kategorie' => 'vertrag'], $ben, false);
    $bild = (string)$pdo->query("SELECT profilbild FROM kbs_benutzer WHERE id = $ben")->fetchColumn();
    return [
        'Logo' => Logo::ordner() . '/' . $logo,
        'Profilbild' => Profilbild::ordner() . '/' . $bild,
        'Personaldokument' => PersonalDokument::ordner() . '/' . PersonalDokument::dokument($pdo, $org, $dok)['datei'],
        'Archiv' => Archiv::basis() . '/' . $org,
        'Rechnungsanhänge' => $anhangOrdner . '/' . $org,
    ];
};

/** Zeilen der Organisation je Tabelle (alle Tabellen aus OrgExport::tabellen()); Kindtabellen über die Eltern bzw. gemerkte IDs. */
$zeilen = function (int $org, array $kindIds = []) use ($pdo): array {
    $mitOrg = $pdo->query("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'org_id'")->fetchAll(PDO::FETCH_COLUMN);
    $aus = [];
    foreach ((new OrgExport($pdo, $org))->tabellen() as $tabelle) {
        if ($tabelle === 'kbs_organisationen') {
            $aus[$tabelle] = (int)$pdo->query("SELECT COUNT(*) FROM kbs_organisationen WHERE id = $org")->fetchColumn();
        } elseif (in_array($tabelle, $mitOrg, true)) {
            $aus[$tabelle] = (int)$pdo->query("SELECT COUNT(*) FROM `$tabelle` WHERE org_id = $org")->fetchColumn();
        } elseif (isset(OrgExport::UEBER_ELTERN[$tabelle])) {
            [$spalte, $eltern] = OrgExport::UEBER_ELTERN[$tabelle];
            $ids = $kindIds[$tabelle] ?? $pdo->query("SELECT id FROM `$tabelle` WHERE `$spalte` IN (SELECT id FROM `$eltern` WHERE org_id = $org)")->fetchAll(PDO::FETCH_COLUMN);
            $aus[$tabelle] = $ids === [] ? 0 : (int)$pdo->query("SELECT COUNT(*) FROM `$tabelle` WHERE id IN (" . implode(',', array_map('intval', $ids)) . ')')->fetchColumn();
        } else {
            $aus[$tabelle] = -1; // unbekannte Zuordnung: fällt im Vergleich auf
        }
    }
    return $aus;
};
$kindIds = function (int $org) use ($pdo): array {
    $aus = [];
    foreach (OrgExport::UEBER_ELTERN as $tabelle => [$spalte, $eltern]) {
        $aus[$tabelle] = $pdo->query("SELECT id FROM `$tabelle` WHERE `$spalte` IN (SELECT id FROM `$eltern` WHERE org_id = $org)")->fetchAll(PDO::FETCH_COLUMN);
    }
    return $aus;
};

// ---------- Aufbau: A (mit Dateien), B (zweite Organisation, nicht gekündigt), weitere Fälle ----------
[$orgA, $adminA, $kennA] = $gekuendigt('kd-a');
$dateienA = $befuellen($orgA, $adminA, 'kda');
[$orgB, $adminB, ] = $gekuendigt('kd-b', false);
$dateienB = $befuellen($orgB, $adminB, 'kdb');
[$orgW, , $kennW] = $gekuendigt('kd-w');   // wöchentliche Erinnerung
[$orgD, $adminD, $kennD] = $gekuendigt('kd-d');   // fehlende Dateien (Logo weg, die übrigen Dateien liegen vor)
$dateienD = $befuellen($orgD, $adminD, 'kdd');
unlink($dateienD['Logo']);
unset($dateienD['Logo']);
[$orgR, , $kennR] = $gekuendigt('kd-r');   // Abschluss des Eintrags scheitert nach dem Löschen, erneuter Versuch
[$orgV, , $kennV] = $gekuendigt('kd-v');   // Verlängerung scheitert, alter Link gilt weiter
[$orgN, $adminN, $kennN] = $gekuendigt('kd-n');   // Link nie zugestellt
$pdo->prepare('UPDATE kbs_benutzer SET aktiv = 0 WHERE id = ?')->execute([$adminN]);
[$orgC, , $kennC] = $gekuendigt('kd-c');   // beschädigter Export, danach alter Löschknopf
[$orgS, , $kennS] = $gekuendigt('kd-s');   // stoppen
[$orgP, , ] = $gekuendigt('kd-p');         // Plattform-Aktionen bei beendetem Vertrag
[$orgF, , $kennF] = $gekuendigt('kd-f');   // Export gescheitert
pruefe(is_dir($dateienA['Archiv']) && is_file($dateienA['Logo']) && is_file($dateienA['Profilbild']) && is_file($dateienA['Personaldokument'])
    && glob($dateienA['Rechnungsanhänge'] . '/*.bin') !== [], 'Vorbedingung: Archiv, Logo, Profilbild, Personaldokument und Rechnungsanhang liegen vor');

$k->lauf($t('2027-01-01 03:00:00'));
$kA = $k->laufende($orgA);
$kW = $k->laufende($orgW);
$kD = $k->laufende($orgD);
$kR = $k->laufende($orgR);
$kV = $k->laufende($orgV);
$kN = $k->laufende($orgN);
$kC = $k->laufende($orgC);
$kS = $k->laufende($orgS);
$kP = $k->laufende($orgP);
$kF = $k->laufende($orgF);
pruefe($kA['status'] === 'beendet' && $kA['export_datei'] !== null && $kA['link_gesendet_am'] !== null && $zipDa($kA['export_datei']), 'Vorbedingung: A beendet, Export und Link liegen vor');
pruefe(str_starts_with((string)$kD['export_fehler'], 'Fehlende Dateien: ') && $kN['link_gesendet_am'] === null && $kN['export_datei'] !== null,
    'Vorbedingung: D mit fehlenden Dateien, N ohne zugestellten Link');
$bmN = array_values(array_filter($betreiber(), fn($p) => str_contains($p[1]['betreff'], 'Export fertig') && str_contains($p[1]['betreff'], 'kd-n')));
$textN = MailVorlage::text($bmN[0][1]);
pruefe(str_contains($textN, 'kein aktiver Administrator') && !str_contains($textN, 'wieder aktivieren') && str_contains($textN, 'Plattform-Verwaltung'),
    'Betreiber-Mail ohne aktiven Administrator verspricht keine Reaktivierung, nennt die Möglichkeiten der Plattform-Verwaltung');

// ---------- Bedingungen ----------
pruefe(Kuendigung::loeschbar($kA, $t('2026-12-31 12:00:00')) !== null, 'Nicht löschbar am Vertragsende');
$g = (string)Kuendigung::loeschbar($kA, $t('2027-01-29 23:00:00'));
pruefe(str_contains($g, '30.01.2027'), 'Nicht löschbar vor Tag 30 nach dem Vertragsende – nennt den frühesten Tag');
$g = (string)Kuendigung::loeschbar($kA, $t('2027-01-30 12:00:00'));
pruefe(str_contains($g, 'Link') && str_contains($g, '31.01.2027'), 'Nicht löschbar, solange der Download-Link gilt');
pruefe(Kuendigung::loeschbar($kA, $t('2027-01-31 04:00:00')) === null, 'Löschbar nach Tag 30 und Ablauf des Links');
$gekuendigtZeile = array_merge($kA, ['status' => 'gekuendigt']);
pruefe(Kuendigung::loeschbar($gekuendigtZeile, $t('2027-06-01 12:00:00')) !== null, 'Nicht löschbar vor dem Export (noch gekündigt)');
$fDatei = $kF['export_datei'];
$pdo->prepare("UPDATE kbs_kuendigungen SET export_datei = NULL, export_sha256 = NULL, export_fehler = 'Export gescheitert am 01.01.2027, 03:00 Uhr: Test' WHERE id = ?")->execute([$kF['id']]);
ExportAblage::entfernen($fDatei);
$kF = $k->nachId((int)$kF['id']);
$g = (string)Kuendigung::loeschbar($kF, $t('2027-06-01 12:00:00'));
pruefe(str_contains($g, 'Export'), 'Nicht löschbar ohne Export (Export gescheitert)');
erwarteFehler(fn() => $k->loeschen((int)$kF['id'], $kennF, $t('2027-06-01 12:00:00')), 'Export', 'Löschen ohne Export abgelehnt');
pruefe($orgs->nachId($orgF) !== null && $k->nachId((int)$kF['id'])['status'] === 'beendet', 'Ohne Export bleibt alles erhalten');
erwarteFehler(fn() => $k->verlaengern((int)$kF['id'], $t('2027-02-01 12:00:00')), 'Export', 'Ohne Export lässt sich nichts verlängern');

// ---------- Wöchentliche Erinnerung an den Betreiber (ab dem Tag, an dem gelöscht werden kann) ----------
$pdo->prepare("UPDATE kbs_kuendigungen SET link_bis = '2027-01-29 23:00:00' WHERE id = ?")->execute([$kW['id']]);
$faellig = function (string $zeit) use ($k, $t, &$post, $betreiber): array {
    $post = [];
    $r = $k->lauf($t($zeit));
    return [$r, array_values(array_filter($betreiber(), fn($p) => str_contains($p[1]['betreff'], 'Test kd-w GmbH') && str_contains($p[1]['betreff'], 'Löschung')))];
};
[, $m] = $faellig('2027-01-29 23:30:00');
pruefe($m === [], 'Tag 29: keine Erinnerung');
[$r, $m] = $faellig('2027-01-30 03:00:00');
pruefe(count($m) === 1 && $r['faellig'] >= 1, 'Tag 30: Erinnerung an den Betreiber');
$text = MailVorlage::text($m[0][1]);
pruefe(str_contains($text, $kennW) && str_contains($text, 'Endgültig löschen') && str_contains($text, 'Plattform-Verwaltung'), 'Erinnerung nennt Organisation und den Weg');
$anstehend = array_column($k->anstehende($t('2027-01-30 04:00:00')), null, 'id');
pruefe(($anstehend[$kW['id']]['ueberfaellig'] ?? null) === true && ($anstehend[$kA['id']]['ueberfaellig'] ?? null) === false, 'Liste anstehender Löschungen markiert „überfällig“');
[, $m] = $faellig('2027-01-31 03:00:00');
pruefe($m === [], 'Tag 31: keine zweite Erinnerung');
[, $m] = $faellig('2027-02-05 03:00:00');
pruefe($m === [], 'Tag 36: keine Erinnerung');
[, $m] = $faellig('2027-02-06 02:00:00');
pruefe(count($m) === 1, 'Tag 37: wieder eine Erinnerung');
$scheitern = [Freigabe::empfaenger()];
[$r, ] = $faellig('2027-02-13 03:00:00');
$scheitern = [];
pruefe($r['fehler'] >= 1 && str_starts_with((string)$k->nachId((int)$kW['id'])['loeschung_erinnert_am'], '2027-02-06'), 'Gescheiterte Erinnerung wird nicht vermerkt');
[, $m] = $faellig('2027-02-14 03:00:00');
pruefe(count($m) === 1, 'Nächster Lauf holt die gescheiterte Erinnerung nach');

// ---------- Verlängern: neuer Ablauf, neue Mail, wieder eine Erinnerung ----------
$k->lauf($t('2027-01-25 03:00:00'));
pruefe($k->nachId((int)$kA['id'])['link_erinnert_am'] !== null, 'Vorbedingung: Erinnerung vor Linkablauf verschickt');
$post = [];
$k->verlaengern((int)$kA['id'], $t('2027-01-30 12:00:00'));
$kA2 = $k->nachId((int)$kA['id']);
pruefe($kA2['link_bis'] === '2027-03-01 12:00:00' && $kA2['link_erinnert_am'] === null && $kA2['link_gesendet_am'] === '2027-01-30 12:00:00'
    && $kA2['link_hash'] === $kA['link_hash'], 'Verlängert: 30 Tage ab jetzt, derselbe Link, Erinnerung wieder offen');
$mA = $an('admin@kd-a.test');
pruefe(count($mA) === 1 && str_contains($mA[0][1]['knopf']['url'], $kA['link_schluessel']) && str_contains(MailVorlage::text($mA[0][1]), '01.03.2027'),
    'Neue Link-Mail mit dem neuen Ablaufdatum');
$g = (string)Kuendigung::loeschbar($kA2, $t('2027-02-15 12:00:00'));
pruefe(str_contains($g, 'Link') && str_contains($g, '01.03.2027'), 'Nicht löschbar, solange der verlängerte Link gilt');
$post = [];
$k->lauf($t('2027-02-23 03:00:00'));
pruefe(count(array_filter($an('admin@kd-a.test'), fn($p) => str_contains($p[1]['betreff'], 'Erinnerung'))) === 1, 'Im verlängerten Zeitraum wieder eine Erinnerung');

// Verlängern, aber die Mail scheitert: der bisherige Link gilt unverändert weiter, der nächste Lauf holt die Zustellung nach
$scheitern = ['admin@kd-v.test'];
$text = $k->verlaengern((int)$kV['id'], $t('2027-01-20 12:00:00'));
$kV2 = $k->nachId((int)$kV['id']);
pruefe($kV2['link_gesendet_am'] === $kV['link_gesendet_am'] && $kV2['link_bis'] === $kV['link_bis'] && $kV2['link_verlaengert_am'] === '2027-01-20 12:00:00'
    && str_contains($text, 'bisherige Link'), 'Verlängerung nicht zugestellt: bisheriger Link und Ablauf unverändert, Verlängerung vorgemerkt');
$dl = $k->abholen((string)$kV['link_schluessel'], 'admin-kd-v', $pw, '10.8.1.1', $t('2027-01-21 12:00:00'));
pruefe($dl['datei'] === $kV['export_datei'], 'Der bisherige Link funktioniert weiter');
$scheitern = [];
$post = [];
$k->lauf($t('2027-01-22 03:00:00'));
$kV2 = $k->nachId((int)$kV['id']);
pruefe($kV2['link_gesendet_am'] === '2027-01-22 03:00:00' && $kV2['link_bis'] === '2027-02-21 03:00:00' && $kV2['link_verlaengert_am'] === null
    && count(array_filter($an('admin@kd-v.test'), fn($p) => str_contains(MailVorlage::text($p[1]), '21.02.2027'))) === 1, 'Nächster Lauf stellt die Verlängerung zu, der Link gilt ab dann 30 Tage');

// Verlängern nach Ablauf, die Mail scheitert: nicht löschbar, solange die Zustellung versucht wird; danach nur mit Bestätigung
$scheitern = ['admin@kd-c.test'];
$post = [];
$k->verlaengern((int)$kC['id'], $t('2027-02-02 12:00:00'));
$kC2 = $k->nachId((int)$kC['id']);
$g = (string)Kuendigung::loeschbar($kC2, $t('2027-02-03 12:00:00'));
pruefe($kC2['link_verlaengert_am'] === '2027-02-02 12:00:00' && str_contains($g, 'Verlängerung') && str_contains($g, '04.03.2027'), 'Mail gescheitert: Verlängerung vorgemerkt, nicht löschbar');
pruefe(Kuendigung::loeschbar($kC2, $t('2027-03-05 12:00:00')) === null && isset(Kuendigung::bestaetigungen($kC2)['nicht_zugestellt']),
    'Bleibt die Zustellung aus: später löschbar, nur mit Bestätigung „nie zugestellt“');
$scheitern = [];
$k->lauf($t('2027-02-03 03:00:00'));
$kC2 = $k->nachId((int)$kC['id']);
pruefe($kC2['link_gesendet_am'] === '2027-02-03 03:00:00' && $kC2['link_bis'] === '2027-03-05 03:00:00' && count($an('admin@kd-c.test')) === 1,
    'Nächster Lauf stellt den Link zu, er gilt ab dann 30 Tage');

// ---------- Endgültig löschen ----------
$jetzt = $t('2027-03-02 10:00:00');
erwarteFehler(fn() => $k->loeschen((int)$kA['id'], 'KBS-000000', $jetzt), 'Organisations-ID', 'Falsche Organisations-ID: nichts gelöscht');
erwarteFehler(fn() => $k->loeschen((int)$kA['id'], '', $jetzt), 'Organisations-ID', 'Leere Organisations-ID: nichts gelöscht');
erwarteFehler(fn() => $k->loeschen((int)$kA['id'], $kennA, $t('2027-02-20 10:00:00')), 'Link', 'Mit gültigem (verlängertem) Link: nichts gelöscht');
$zweite = Db::verbinden(TEST_DB_NAME);
pruefe((int)$zweite->query("SELECT GET_LOCK('" . Kuendigung::sperrName($pdo, (int)$kA['id']) . "', 0)")->fetchColumn() === 1, 'Zweite Verbindung hält die Sperre der Kündigung');
erwarteFehler(fn() => $k->loeschen((int)$kA['id'], $kennA, $jetzt), 'gerade', 'Während ein anderer Vorgang (Lauf, Download) die Kündigung bearbeitet, wird nicht gelöscht');
$zweite->query("SELECT RELEASE_LOCK('" . Kuendigung::sperrName($pdo, (int)$kA['id']) . "')");
$zweite = null;
pruefe($orgs->nachId($orgA) !== null && $k->nachId((int)$kA['id'])['status'] === 'beendet', 'Bis hierher ist nichts gelöscht');
pruefe(str_contains(Kuendigung::sperrName($pdo, 7), TEST_DB_NAME) && strlen(Kuendigung::sperrName($pdo, 7)) <= 64, 'Name der Sperre enthält die Datenbank (GET_LOCK gilt serverweit)');

$vorherA = $zeilen($orgA);
$kinderA = $kindIds($orgA);
$vorherB = $zeilen($orgB);
pruefe(array_sum($vorherA) > 10 && $vorherA['kbs_rechnung_positionen'] > 0 && !in_array(-1, $vorherA, true), 'Vorbedingung: A hat Zeilen in vielen Tabellen');
$post = [];
$k->loeschen((int)$kA['id'], strtolower(str_replace('KBS-', '', $kennA)), $jetzt);
$nachA = $zeilen($orgA, $kinderA);
pruefe(array_filter($nachA) === [], 'Keine Zeile der Organisation mehr in irgendeiner Tabelle'
    . (array_filter($nachA) !== [] ? ' – übrig: ' . implode(', ', array_keys(array_filter($nachA))) : ''));
$uebrig = array_filter($dateienA, fn($p) => file_exists($p) && (!is_dir($p) || (glob($p . '/*') ?: []) !== []));
pruefe($uebrig === [], 'Keine Datei der Organisation mehr (Archiv, Logo, Profilbild, Personal, Rechnungsanhänge)' . ($uebrig !== [] ? ' – übrig: ' . implode(', ', array_keys($uebrig)) : ''));
pruefe(!$zipDa($kA['export_datei']), 'Das ZIP ist gelöscht');
pruefe($zeilen($orgB) === $vorherB && array_filter($dateienB, fn($p) => !file_exists($p)) === [], 'Zweite Organisation vollständig erhalten (Zeilen und Dateien)');
$p = $k->nachId((int)$kA['id']);
pruefe($p['status'] === 'geloescht' && $p['offen'] === null && $p['geloescht_am'] === '2027-03-02 10:00:00' && $p['freigegeben_am'] === '2027-03-02 10:00:00',
    'Protokollzeile „geloescht“ mit Freigabe und Löschung');
pruefe($p['org_name'] === 'Test kd-a GmbH' && $p['admin_email'] === 'admin@kd-a.test' && $p['export_sha256'] === $kA['export_sha256'] && $p['export_datei'] === null
    && $p['link_hash'] === null && $p['link_schluessel'] === null, 'Protokoll: Name entschlüsselbar, Prüfsumme bleibt, Link vernichtet');
pruefe(str_starts_with((string)$roh((int)$kA['id'], 'org_name'), 'v1:'), 'Name im Protokoll verschlüsselt gespeichert');
$mK = $an('admin@kd-a.test');
pruefe(count($mK) === 1 && str_contains($mK[0][1]['betreff'], 'gelöscht') && str_contains(MailVorlage::text($mK[0][1]), 'Sie')
    && str_contains(MailVorlage::text($mK[0][1]), $kennA) && !str_contains(MailVorlage::text($mK[0][1]), ' du '), 'Löschbestätigung an den Kunden (Sie-Form)');
$mB = array_values(array_filter($betreiber(), fn($x) => str_contains($x[1]['betreff'], 'Test kd-a GmbH')));
pruefe(count($mB) === 1 && str_contains($mB[0][1]['betreff'], 'gelöscht') && str_contains(MailVorlage::text($mB[0][1]), $kA['export_sha256']),
    'Löschbestätigung an den Betreiber mit Prüfsumme');
erwarteFehler(fn() => $k->loeschen((int)$kA['id'], $kennA, $jetzt), '', 'Zweiter Klick: nichts passiert');
erwarteFehler(fn() => (new Auth($pdo))->pruefen('admin-kd-a', $pw, '10.8.0.9', null, $kennA), '', 'Keine Anmeldung mehr');
$proto = array_column($k->protokoll(), null, 'id');
pruefe(isset($proto[$kA['id']]) && $proto[$kA['id']]['org_name'] === 'Test kd-a GmbH' && $proto[$kA['id']]['status'] === 'geloescht', 'Löschprotokoll enthält den Eintrag');

// ---------- Fehlende Dateien: ausdrückliche Bestätigung; Löschen scheitert: nichts abgeschlossen, ZIP bleibt ----------
$jetzt = $t('2027-02-01 10:00:00');
pruefe(Kuendigung::loeschbar($kD, $jetzt) === null && array_keys(Kuendigung::bestaetigungen($kD)) === ['fehlende_dateien'], 'D: löschbar, braucht Bestätigung der fehlenden Dateien');
erwarteFehler(fn() => $k->loeschen((int)$kD['id'], $kennD, $jetzt), 'Logo der Organisation', 'Ohne Bestätigung der fehlenden Dateien: nichts gelöscht');
$pdo->exec("CREATE TRIGGER kbs_test_kein_loeschen BEFORE DELETE ON kbs_organisationen FOR EACH ROW BEGIN
    IF OLD.id = $orgD THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test: Löschen verweigert'; END IF; END");
$gescheitert = false;
try {
    $k->loeschen((int)$kD['id'], $kennD, $jetzt, ['fehlende_dateien']);
} catch (Throwable) {
    $gescheitert = true;
} finally {
    $pdo->exec('DROP TRIGGER IF EXISTS kbs_test_kein_loeschen');
}
$kD2 = $k->nachId((int)$kD['id']);
pruefe($gescheitert && $orgs->nachId($orgD) !== null && $kD2['status'] === 'beendet' && (int)$kD2['offen'] === 1 && $kD2['geloescht_am'] === null
    && ExportAblage::pruefen((string)$kD2['export_datei'], (string)$kD2['export_sha256']), 'Löschen der Organisation scheitert: Kündigung offen, ZIP unversehrt');
pruefe(is_file($dateienD['Profilbild']) && is_file($dateienD['Personaldokument']) && is_dir($dateienD['Archiv']) && glob($dateienD['Archiv'] . '/*') !== []
    && glob($dateienD['Rechnungsanhänge'] . '/*.bin') !== [], 'Löschen der Organisation scheitert: alle Dateien der Organisation liegen noch vor');
$scheitern = ['admin@kd-d.test', Freigabe::empfaenger()];
$k->loeschen((int)$kD['id'], $kennD, $jetzt, ['fehlende_dateien']);
$scheitern = [];
$kD2 = $k->nachId((int)$kD['id']);
pruefe($orgs->nachId($orgD) === null && $kD2['status'] === 'geloescht' && !$zipDa($kD['export_datei']), 'Mit Bestätigung gelöscht; gescheiterte Mails ändern daran nichts');
pruefe(!is_file($dateienD['Profilbild']) && !is_file($dateienD['Personaldokument']) && !is_dir($dateienD['Archiv']) && glob($dateienD['Rechnungsanhänge'] . '/*.bin') === [],
    'Nach dem Löschen sind auch die Dateien weg');

// ---------- Abschluss des Eintrags scheitert nach dem Löschen der Daten: erneuter Versuch schließt ab ----------
$pdo->exec("CREATE TRIGGER kbs_test_kein_abschluss BEFORE UPDATE ON kbs_kuendigungen FOR EACH ROW BEGIN
    IF OLD.id = {$kR['id']} AND NEW.status = 'geloescht' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test: Abschluss verweigert'; END IF; END");
$post = [];
$gescheitert = false;
try {
    $k->loeschen((int)$kR['id'], $kennR, $jetzt);
} catch (Throwable) {
    $gescheitert = true;
} finally {
    $pdo->exec('DROP TRIGGER IF EXISTS kbs_test_kein_abschluss');
}
$kR2 = $k->nachId((int)$kR['id']);
$geloeschtMails = fn(): array => array_values(array_filter($post, fn($x) => str_contains($x[1]['betreff'], 'gelöscht')));
pruefe($gescheitert && $orgs->nachId($orgR) === null && $kR2['status'] === 'beendet' && (int)$kR2['offen'] === 1 && $zipDa($kR['export_datei'])
    && $geloeschtMails() === [], 'Abschluss scheitert nach dem Löschen: Eintrag noch offen, ZIP da, keine Löschbestätigung verschickt');
$k->loeschen((int)$kR['id'], $kennR, $jetzt);
$kR2 = $k->nachId((int)$kR['id']);
pruefe($kR2['status'] === 'geloescht' && $kR2['offen'] === null && $kR2['link_hash'] === null && $kR2['export_datei'] === null && !$zipDa($kR['export_datei']),
    'Erneuter Versuch ohne Organisation: Eintrag abgeschlossen, Link vernichtet, ZIP entfernt');
$mR = $an('admin@kd-r.test');
pruefe(count($mR) === 1 && str_contains($mR[0][1]['betreff'], 'gelöscht')
    && count(array_filter($betreiber(), fn($x) => str_contains($x[1]['betreff'], 'Test kd-r GmbH') && str_contains($x[1]['betreff'], 'gelöscht'))) === 1,
    'Löschbestätigungen genau einmal, erst nach dem Abschluss');
erwarteFehler(fn() => $k->loeschen((int)$kR['id'], $kennR, $jetzt), 'bereits gelöscht', 'Danach: bereits gelöscht');

// ---------- Link nie zugestellt: ausdrückliche Bestätigung ----------
pruefe(Kuendigung::loeschbar($kN, $jetzt) === null && array_keys(Kuendigung::bestaetigungen($kN)) === ['nicht_zugestellt'], 'N: löschbar, braucht Bestätigung „nie zugestellt“');
erwarteFehler(fn() => $k->loeschen((int)$kN['id'], $kennN, $jetzt), 'nie zugestellt', 'Ohne Bestätigung: nichts gelöscht');
$k->loeschen((int)$kN['id'], $kennN, $jetzt, ['nicht_zugestellt']);
pruefe($orgs->nachId($orgN) === null && $k->nachId((int)$kN['id'])['status'] === 'geloescht', 'Mit Bestätigung gelöscht');

// ---------- Beschädigter Export: nicht gelöscht; danach alter Löschknopf ----------
$jetzt = $t('2027-03-10 10:00:00');
$pfadC = ExportAblage::basis() . '/' . $kC['export_datei'];
$inhalt = (string)file_get_contents($pfadC);
file_put_contents($pfadC, substr_replace($inhalt, chr(ord($inhalt[100]) ^ 1), 100, 1));
erwarteFehler(fn() => $k->loeschen((int)$kC['id'], $kennC, $jetzt), 'beschädigt', 'Beschädigtes ZIP: nichts gelöscht');
pruefe($orgs->nachId($orgC) !== null && $k->nachId((int)$kC['id'])['status'] === 'beendet', 'Organisation und Kündigung bleiben');
$zweite = Db::verbinden(TEST_DB_NAME);
$zweite->query("SELECT GET_LOCK('" . Kuendigung::sperrName($pdo, (int)$kC['id']) . "', 0)");
erwarteFehler(fn() => $plattform->loeschen($orgC), 'gerade', 'Löschen wartet nicht auf einen laufenden Vorgang');
$zweite->query("SELECT RELEASE_LOCK('" . Kuendigung::sperrName($pdo, (int)$kC['id']) . "')");
$zweite = null;
pruefe($orgs->nachId($orgC) !== null, 'Dabei nichts gelöscht');
$plattform->loeschen($orgC, $jetzt);
$kC3 = $k->nachId((int)$kC['id']);
pruefe($orgs->nachId($orgC) === null && $kC3['status'] === 'geloescht' && $kC3['offen'] === null && $kC3['geloescht_am'] === '2027-03-10 10:00:00'
    && !is_file($pfadC) && $kC3['export_datei'] === null && $kC3['link_hash'] === null, 'Alter Löschknopf bei laufender Kündigung: Protokoll abgeschlossen, ZIP entfernt');

// ---------- Stoppen und wieder freischalten ----------
$jetzt = $t('2027-01-10 10:00:00');
$tokenS = (string)$kS['link_schluessel'];
$datei = $k->abholen($tokenS, 'admin-kd-s', $pw, '10.8.0.1', $jetzt);
pruefe($datei['datei'] === $kS['export_datei'], 'Vorbedingung: Download über den Link klappt');
erwarteFehler(fn() => (new Auth($pdo))->pruefen('admin-kd-s', $pw, '10.8.0.2', null, $kennS), 'beendet', 'Vorbedingung: Anmeldung gesperrt');
$post = [];
$k->stoppen((int)$kS['id'], $jetzt);
$kS2 = $k->nachId((int)$kS['id']);
pruefe($status($orgS) === 'freigegeben' && $kS2['status'] === 'zurueckgenommen' && $kS2['offen'] === null && $kS2['zurueckgenommen_am'] === '2027-01-10 10:00:00',
    'Gestoppt: Organisation freigegeben, Kündigung zurückgenommen');
pruefe(!$zipDa($kS['export_datei']) && $kS2['export_datei'] === null && $kS2['link_hash'] === null && $kS2['link_schluessel'] === null, 'Export und Link vernichtet, keine Datei');
erwarteFehler(fn() => $k->abholen($tokenS, 'admin-kd-s', $pw, '10.8.0.3', $jetzt + 60), Auth::DOWNLOAD_FEHLER, 'Alter Link funktioniert nicht mehr');
pruefe((int)(new Auth($pdo))->pruefen('admin-kd-s', $pw, '10.8.0.4', null, $kennS)['org_id'] === $orgS, 'Anmeldung geht wieder');
$mS = $an('admin@kd-s.test');
pruefe(count($mS) === 1 && str_contains($mS[0][1]['betreff'], 'zurückgenommen') && str_contains(MailVorlage::text($mS[0][1]), 'wieder anmelden')
    && str_contains(MailVorlage::text($mS[0][1]), 'gelöscht'), 'Mail an den Kunden: wieder freigeschaltet, Export gelöscht');
pruefe(count(array_filter($betreiber(), fn($x) => str_contains($x[1]['betreff'], 'Test kd-s GmbH'))) === 1, 'Nachricht an den Betreiber');
erwarteFehler(fn() => $k->stoppen((int)$kS['id'], $jetzt), '', 'Zweites Stoppen: nichts passiert');
pruefe($k->laufende($orgS) === null && $k->moeglich($orgs->nachId($orgS)) === null, 'Danach kann wieder gekündigt werden');

// ---------- Plattform: Freischalten, Sperren und Pakete bei laufender Kündigung ----------
pruefe($plattform->freigeben($orgP) === null && $plattform->sperren($orgP) === null && $status($orgP) === 'beendet', '„Freischalten“ und „Sperren“ lehnen „beendet“ ab');
pruefe(isset(Plattform::STATUS['beendet']) && $plattform->zaehlen()['beendet'] >= 1, 'Status „beendet“ hat einen Filter');
$geaendert = false;
erwarteFehler(fn() => $plattform->ohneLaufendeKuendigung($orgP, function () use (&$geaendert) { $geaendert = true; }), 'Kündigung', 'Pakete speichern bei beendetem Vertrag abgelehnt');
[$orgG, , ] = $gekuendigt('kd-g'); // gekündigt, Vertragsende noch nicht erreicht
erwarteFehler(fn() => $plattform->ohneLaufendeKuendigung($orgG, function () use (&$geaendert) { $geaendert = true; }), 'Kündigung', 'Pakete speichern bei laufender Kündigung abgelehnt');
pruefe(!$geaendert && $plattform->ohneLaufendeKuendigung($orgB, fn() => 'gespeichert') === 'gespeichert', 'Ohne Kündigung wird gespeichert');
$kG = $k->laufende($orgG);
erwarteFehler(fn() => $plattform->sofortLoeschen($orgG, 'LÖSCHEN', 'betreiber', $t('2026-12-20 10:00:00')), 'Anstehende Löschungen', 'Verwaltung bei laufender Kündigung: kein Sofort-Löschen');
pruefe($orgs->nachId($orgG) !== null && $k->laufende($orgG)['status'] === 'gekuendigt', 'Dabei nichts gelöscht');
$plattform->loeschen($orgG, $t('2026-12-20 10:00:00'));
$kG2 = $k->nachId((int)$kG['id']);
pruefe($orgs->nachId($orgG) === null && $kG2['status'] === 'geloescht' && $kG2['offen'] === null && $kG2['geloescht_am'] === '2026-12-20 10:00:00',
    'Löschen vor dem Vertragsende schließt die Kündigung ab');
$plattform->loeschen($orgP);
pruefe(!$zipDa($kP['export_datei']) && $k->nachId((int)$kP['id'])['status'] === 'geloescht', 'Löschen nach dem Vertragsende: ZIP entfernt');

// ---------- Begründung verschlüsselt (auch ältere Zeilen im Klartext lesbar) ----------
[$orgE, , ] = $gekuendigt('kd-e', false);
$kE = $k->erfassen($orgE, '2026-12-05', '2027-02-28', 'Kulanz nach Telefonat mit Frau Öztürk', $t('2026-12-05 11:00:00'));
pruefe($kE['begruendung'] === 'Kulanz nach Telefonat mit Frau Öztürk' && str_starts_with((string)$roh((int)$kE['id'], 'begruendung'), 'v1:')
    && !str_contains((string)$roh((int)$kE['id'], 'begruendung'), 'Öztürk'), 'Begründung verschlüsselt gespeichert, entschlüsselt gelesen');
$pdo->prepare("UPDATE kbs_kuendigungen SET begruendung = 'Alte Begründung im Klartext' WHERE id = ?")->execute([$kE['id']]);
pruefe($k->nachId((int)$kE['id'])['begruendung'] === 'Alte Begründung im Klartext', 'Ältere Begründung im Klartext bleibt lesbar');
$k->zuruecknehmen($orgE, null, '', $t('2026-12-06 10:00:00'));

// ---------- Aufbewahrung: 3 Jahre nach Löschung bzw. Rücknahme entfernt der Lauf die Zeile, kein ZIP bleibt ----------
// Liegengebliebene Exportdatei eines abgeschlossenen Vorgangs (z. B. Datei war gesperrt): der Lauf entfernt sie
$tmp = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($tmp, 'Rest');
$rest = ExportAblage::ablegen($tmp)['datei'];
unlink($tmp);
$pdo->prepare('UPDATE kbs_kuendigungen SET export_datei = ? WHERE id = ?')->execute([$rest, $kN['id']]);
$k->lauf($t('2027-03-11 10:00:00'));
pruefe(!$zipDa($rest) && $k->nachId((int)$kN['id'])['export_datei'] === null, 'Liegengebliebenes ZIP eines abgeschlossenen Vorgangs wird entfernt');
pruefe($k->nachId((int)$kA['id']) !== null && $k->nachId((int)$kS['id']) !== null, 'Vorbedingung: Protokollzeilen vorhanden');
$k->lauf($t('2030-01-09 10:00:00'));
pruefe($k->nachId((int)$kS['id']) !== null && $k->nachId((int)$kA['id']) !== null, 'Knapp 3 Jahre: Zeilen bleiben');
$r = $k->lauf($t('2030-01-11 10:00:00'));
pruefe($k->nachId((int)$kS['id']) === null && $k->nachId((int)$kA['id']) !== null && $r['protokoll'] >= 1, '3 Jahre nach der Rücknahme: Zeile entfernt');
$k->lauf($t('2030-03-01 10:00:00'));
pruefe($k->nachId((int)$kA['id']) !== null, 'Knapp 3 Jahre nach der Löschung: Zeile bleibt');
$k->lauf($t('2030-03-03 10:00:00'));
pruefe($k->nachId((int)$kA['id']) === null && $k->nachId((int)$kN['id']) === null, '3 Jahre nach der Löschung: Zeilen entfernt');

// ---------- Teildateien: unverschlüsselte ZIP-Reste nach 2 Stunden, verschlüsselte nach einem Tag ----------
$jetzt = time();
$zipTeil = ExportAblage::basis() . '/' . str_repeat('f', 32) . '.zip.teil';
$binTeil = ExportAblage::basis() . '/' . str_repeat('9', 32) . '.bin.teil';
foreach ([$zipTeil, $binTeil] as $d) {
    file_put_contents($d, 'x');
    touch($d, $jetzt - 3 * 3600);
}
$k->lauf($jetzt);
pruefe(!is_file($zipTeil) && is_file($binTeil), 'Unverschlüsselter ZIP-Rest nach 3 Stunden entfernt, verschlüsselte Teildatei bleibt bis zu einem Tag');
@unlink($binTeil);

// Aufräumen: eigene Organisationen samt Kündigungen und Exporten entfernen (der Status „beendet“ stört spätere Tests)
foreach ($meine as $id) {
    if ($orgs->nachId($id) !== null) {
        $plattform->loeschen($id);
    }
    foreach ($pdo->query("SELECT export_datei FROM kbs_kuendigungen WHERE organisation_id = $id")->fetchAll(PDO::FETCH_COLUMN) as $d) {
        ExportAblage::entfernen($d);
    }
    $pdo->prepare('DELETE FROM kbs_kuendigungen WHERE organisation_id = ?')->execute([$id]);
}
foreach ($fremde as $id => $ende) {
    $pdo->prepare('UPDATE kbs_kuendigungen SET vertragsende = ? WHERE id = ?')->execute([$ende, $id]);
}
@unlink($pdf);
RechnungAnhaenge::setzeBasis(null);
@rmdir($anhangOrdner);
Mail::$abfangen = null;
