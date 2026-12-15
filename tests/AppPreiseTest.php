<?php
// Preisliste der Pakete, Auswahl bei der Registrierung, Gesamtkosten in den Mails, eigene Preise je Organisation
$pdo = Db::get();

pruefe(array_keys(Apps::preisPositionen()) === ['paket_komplett', 'paket_verein'], 'Ein Preis je Paket');
pruefe(array_sum(Apps::preise($pdo)) === 0 && count(Apps::preise($pdo)) === 2, 'Ohne Preisliste kosten beide Pakete 0');
Apps::preiseSpeichern($pdo, ['paket_komplett' => '1.234,56', 'paket_verein' => '29 €', 'fibu' => '5']);
pruefe(Apps::preise($pdo) === ['paket_komplett' => 123456, 'paket_verein' => 2900], 'Preise gespeichert (deutsche Schreibweise, Einzel-Apps ignoriert)');
erwarteFehler(fn() => Apps::preiseSpeichern($pdo, ['paket_komplett' => 'neunundvierzig']), 'Komplettes Paket', 'Ungültiger Preis abgelehnt (mit Paketnamen)');
erwarteFehler(fn() => Apps::preiseSpeichern($pdo, ['paket_verein' => '-5']), 'zwischen', 'Negativer Preis abgelehnt');
pruefe(Apps::preise($pdo)['paket_komplett'] === 123456, 'Nach einem Fehler bleibt die Preisliste unverändert');
Apps::preiseSpeichern($pdo, ['paket_komplett' => '78,50', 'paket_verein' => '29,00']);
$preise = Apps::preise($pdo);

// Kosten
$mitApps = 'Komplettes Paket (' . implode(', ', Apps::namen(Apps::PAKETE['komplett'][2])) . ')';
$k = Apps::kosten($preise, ['komplett']);
pruefe($k['netto'] === 7850 && $k['ust'] === 1492 && $k['brutto'] === 9342, 'Summe netto, 19 % USt und brutto');
pruefe(array_column($k['apps'], 0) === ['paket_komplett'] && $k['apps'][0][1] === $mitApps, 'Position des Pakets mit Apps');
$angaben = array_column(Apps::kostenAngaben($k), 1, 0);
pruefe($angaben['Gebuchtes Paket'] === "$mitApps: 78,50 €", 'Mail-Angabe: Paket mit Preis');
pruefe($angaben['Monatliche Kosten'] === "78,50 € zzgl. 19 % USt (14,92 €)\n= 93,42 € brutto pro Monat", 'Mail-Angabe: monatliche Kosten');

// Registrierung: Auswahl speichern, Kosten in beiden Mails
[$org, $benutzer] = testOrg($pdo, 'preise');
Apps::paketeSpeichern($pdo, $org, Apps::auswahlPruefen(['komplett']));
$o = (new Organisationen($pdo))->nachId($org);
pruefe(Apps::freigeschaltet($o) === Apps::PAKETE['komplett'][2] && $o['apps_aus'] === 'mitglieder', 'Mitglieder gibt es nur mit der Vereinsverwaltung');
$kosten = Apps::kostenFuerOrg($preise, $o);
$admin = ['name' => 'Admin preise', 'email' => 'admin@preise.test', 'benutzername' => 'admin-preise'];
$betreiber = MailVorlage::text(Freigabe::anfrageMail($o, $admin, 'https://beispiel.test/freigabe.php', $kosten));
$klient = MailVorlage::text(Freigabe::eingangMail($o, $admin, 'https://beispiel.test/anmelden.php', $kosten));
pruefe(str_contains($betreiber, 'Komplettes Paket (FIBU') && str_contains($betreiber, '78,50 € zzgl. 19 % USt (14,92 €)') && str_contains($betreiber, '93,42 € brutto'), 'Betreiber-Mail nennt Paket und Gesamtkosten');
pruefe(str_contains($klient, 'Komplettes Paket') && str_contains($klient, '93,42 € brutto pro Monat'), 'Mail an den neuen Klienten nennt Paket und Gesamtkosten');
pruefe(str_contains(MailVorlage::html(Freigabe::eingangMail($o, $admin, 'https://beispiel.test/anmelden.php', $kosten)), '78,50'), 'Kosten auch in der HTML-Fassung');

// Spätere Änderung durch den Plattform-Admin: neue Kosten in der Mail
$p = new Plattform($pdo);
$po = $p->organisation($org);
$m = MailVorlage::text(Plattform::appsMail($po, $po['admin'], Apps::freigeschaltet($o), Apps::appsDerPakete(['verein']), 'https://beispiel.test/anmelden.php', Apps::kosten($preise, ['verein'])));
pruefe(str_contains($m, '29,00 € zzgl. 19 % USt') && str_contains($m, 'Paket Vereinsverwaltung'), 'Mail nennt die neuen Gesamtkosten');

// Preisliste gehört zu keiner Organisation (Export bricht nicht ab)
pruefe(in_array('kbs_app_preise', OrgExport::GLOBAL, true), 'kbs_app_preise ist eine globale Tabelle im Export');

// Eigene Preise je Organisation (Plattform-Verwaltung): leer = Preisliste
[$org2] = testOrg($pdo, 'orgpreise');
$o2 = (new Organisationen($pdo))->nachId($org2);
pruefe(Apps::orgPreise($o2) === [] && Apps::preiseFuer($preise, $o2) === $preise, 'Ohne eigene Preise gilt die Preisliste');
[$vorher, $nachher] = Apps::orgPreiseSpeichern($pdo, $org2, ['paket_komplett' => '39,00', 'paket_verein' => '', 'fibu' => '1']);
pruefe($vorher === [] && $nachher === ['paket_komplett' => 3900], 'Eigene Preise gespeichert (leer = Preisliste)');
$o2 = (new Organisationen($pdo))->nachId($org2);
$geltend = Apps::preiseFuer($preise, $o2);
pruefe($geltend['paket_komplett'] === 3900 && $geltend['paket_verein'] === 2900, 'Geltende Preise: eigener Preis vor Preisliste');
pruefe(Apps::kosten($geltend, ['komplett'])['netto'] === 3900, 'Kosten mit eigenen Preisen');
erwarteFehler(fn() => Apps::orgPreiseSpeichern($pdo, $org2, ['paket_komplett' => 'abc']), 'Komplettes Paket', 'Ungültiger eigener Preis abgelehnt');
pruefe(Apps::orgPreise((new Organisationen($pdo))->nachId($org2))['paket_komplett'] === 3900, 'Nach einem Fehler bleiben die eigenen Preise unverändert');
pruefe((new Plattform($pdo))->organisationen() !== [] && array_key_exists('app_preise', (new Plattform($pdo))->organisationen()[0]), 'Plattform-Liste liefert app_preise');
$mail = MailVorlage::text(Plattform::appsMail($o2, ['name' => 'Admin'], ['fibu'], ['fibu'], 'https://beispiel.test/anmelden.php', Apps::kosten($geltend, ['komplett'])));
pruefe(str_contains($mail, 'monatlichen Preise Ihrer Apps') && str_contains($mail, "$mitApps: 39,00 €"), 'Mail bei geänderten Preisen nennt den eigenen Preis');
Apps::orgPreiseSpeichern($pdo, $org2, []);
pruefe(Apps::orgPreise((new Organisationen($pdo))->nachId($org2)) === [], 'Alle Felder leer = wieder Preisliste');
