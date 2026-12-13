<?php
// Kostenloser Testzeitraum bei der Registrierung: 30 Tage ab Freigabe alle Apps, danach gesperrt, endet mit Auswahl der Apps
$pdo = Db::get();
$orgs = new Organisationen($pdo);

[$org] = testOrg($pdo, 'testzeit');
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = 'crm,personal', freigegeben_am = NULL WHERE id = ?")->execute([$org]);
Apps::testStarten($pdo, $org);
$o = $orgs->nachId($org);
pruefe(Apps::imTestmodus($o) && $o['apps_aus'] === '', 'Testzeitraum gewählt: alle Apps an');
pruefe(Apps::testBis($o) === null && !Apps::testAbgelaufen($o), 'Vor der Freigabe läuft der Testzeitraum noch nicht ab');
pruefe(Apps::freigeschaltet($o) === array_keys(array_diff_key(Apps::SCHALTBAR, Apps::NUR_IM_PAKET)), 'Im Testzeitraum sind alle Apps freigeschaltet (Mitglieder nur mit Vereinsverwaltung)');

$frei = strtotime('2026-11-01 10:00:00');
$pdo->prepare('UPDATE kbs_organisationen SET freigegeben_am = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', $frei), $org]);
$o = $orgs->nachId($org);
pruefe(Apps::testBis($o) === $frei + 30 * 86400 && Apps::testBisText($o) === '01.12.2026', 'Ende 30 Tage nach der Freigabe');
pruefe(Apps::testTageRest($o, $frei + 86400) === 29 && Apps::testTageRest($o, $frei + 30 * 86400 - 60) === 1, 'Verbleibende Tage');
pruefe(!Apps::testAbgelaufen($o, $frei + 29 * 86400) && Apps::testAbgelaufen($o, $frei + 30 * 86400), 'Ablauf nach 30 Tagen');

// Abgelaufen: alle schaltbaren Apps gesperrt, Übersicht und Einstellungen bleiben
$pdo->prepare('UPDATE kbs_organisationen SET freigegeben_am = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 31 * 86400), $org]);
$o = $orgs->nachId($org);
pruefe(Apps::testAbgelaufen($o) && Apps::freigeschaltet($o) === [], 'Nach Ablauf sind alle Apps gesperrt');
pruefe(Apps::an($o, 'start') && Apps::an($o, 'einstellungen'), 'Übersicht und Einstellungen bleiben');
pruefe(Apps::testTageRest($o) === 0, 'Nach Ablauf 0 Tage');

// Plattform-Administrator legt die Pakete fest: Testzeitraum endet
Apps::testBeenden($pdo, $org);
Apps::paketeSpeichern($pdo, $org, ['finanzen']);
$o = $orgs->nachId($org);
pruefe(!Apps::imTestmodus($o) && Apps::freigeschaltet($o) === ['fibu', 'archiv', 'rechnungen', 'lieferanten', 'anfragen', 'ausschreibungen', 'bestellungen', 'eingangsrechnungen', 'vertraege', 'ausgaben'], 'Nach dem Festlegen gelten die Apps der gewählten Pakete');
pruefe(Apps::testBis($o) === null, 'Ohne Testzeitraum kein Ende');

// Auth liefert die Spalten für die zentrale Sperre
$spalten = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kbs_organisationen' AND COLUMN_NAME = 'testzeitraum'")->fetchColumn();
pruefe((int)$spalten === 1, 'Spalte testzeitraum vorhanden');

// Mails
$admin = ['name' => 'Admin Test', 'email' => 'admin@testzeit.test', 'benutzername' => 'admin-testzeit'];
Apps::testStarten($pdo, $org);
$pdo->prepare('UPDATE kbs_organisationen SET freigegeben_am = NULL WHERE id = ?')->execute([$org]);
$o = $orgs->nachId($org);
$kosten = Apps::kostenFuerOrg(Apps::preise($pdo), $o) + ['test' => true];
$betreiber = MailVorlage::text(Freigabe::anfrageMail($o, $admin, 'https://beispiel.test/freigabe.php', $kosten));
$eingang = MailVorlage::text(Freigabe::eingangMail($o, $admin, 'https://beispiel.test/anmelden.php', $kosten));
pruefe(str_contains($betreiber, '30 Tage kostenlos') && !str_contains($betreiber, 'Monatliche Kosten'), 'Betreiber-Mail nennt den Testzeitraum statt Kosten');
pruefe(str_contains($eingang, '30 Tage kostenlos'), 'Eingangs-Mail nennt den Testzeitraum');
$bestaetigung = MailVorlage::text(Freigabe::bestaetigungMail($o, $admin, 'https://beispiel.test/anmelden.php'));
pruefe(str_contains($bestaetigung, 'bis ' . date('d.m.Y', time() + 30 * 86400)), 'Freischalt-Mail nennt das Ende des Testzeitraums');
erwarteFehler(fn() => Apps::auswahlPruefen([]), 'Paket', 'Ohne Paket und ohne Testzeitraum keine Registrierung');
// Testzeitraum mit vorgemerkter Vereinsverwaltung: nur deren Apps, andere Pakete werden nicht vorgemerkt
Apps::testStarten($pdo, $org, ['finanzen']);
pruefe($orgs->nachId($org)['paket'] === null, 'Finanzen, Vertrieb und Arbeit werden im Test nicht vorgemerkt');
Apps::testStarten($pdo, $org, ['verein']);
$o = $orgs->nachId($org);
pruefe($o['paket'] === 'verein' && Apps::an($o, 'mitglieder') && !Apps::an($o, 'crm') && !Apps::an($o, 'archiv'), 'Test mit Vereinsverwaltung: nur deren Apps, ohne Archiv');
