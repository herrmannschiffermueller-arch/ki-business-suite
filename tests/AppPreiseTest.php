<?php
// Preisliste der Pakete, Auswahl bei der Registrierung, Gesamtkosten in den Mails, eigene Preise je Organisation
$pdo = Db::get();

pruefe(array_keys(Apps::preisPositionen()) === ['paket_finanzen', 'paket_vertrieb', 'paket_arbeit', 'paket_controlling', 'paket_wissen', 'paket_verein', 'archiv', 'finanzcontrolling', 'projektcontrolling', 'wissen'], 'Preise je Paket und je Zusatz');
pruefe(array_sum(Apps::preise($pdo)) === 0 && count(Apps::preise($pdo)) === 10, 'Ohne Preisliste kosten alle Pakete 0');
Apps::preiseSpeichern($pdo, ['paket_finanzen' => '49,00', 'paket_vertrieb' => '', 'paket_arbeit' => '1.234,56', 'paket_verein' => '29 €', 'archiv' => '9,5', 'fibu' => '5']);
$preise = Apps::preise($pdo);
pruefe($preise === ['paket_finanzen' => 4900, 'paket_vertrieb' => 0, 'paket_arbeit' => 123456, 'paket_controlling' => 0, 'paket_wissen' => 0, 'paket_verein' => 2900, 'archiv' => 950, 'finanzcontrolling' => 0, 'projektcontrolling' => 0, 'wissen' => 0],
    'Preise gespeichert (deutsche Schreibweise, leer = 0, Einzel-Apps ignoriert)');
erwarteFehler(fn() => Apps::preiseSpeichern($pdo, ['paket_finanzen' => 'neunundvierzig']), 'Paket Finanzen', 'Ungültiger Preis abgelehnt (mit Paketnamen)');
erwarteFehler(fn() => Apps::preiseSpeichern($pdo, ['paket_vertrieb' => '-5']), 'zwischen', 'Negativer Preis abgelehnt');
pruefe(Apps::preise($pdo)['paket_finanzen'] === 4900, 'Nach einem Fehler bleibt die Preisliste unverändert');
Apps::preiseSpeichern($pdo, ['paket_finanzen' => '49,00', 'paket_vertrieb' => '29,50', 'paket_arbeit' => '39,00', 'paket_verein' => '29,00', 'archiv' => '9,00']);
$preise = Apps::preise($pdo);

// Kosten
$k = Apps::kosten($preise, ['vertrieb', 'finanzen']);
pruefe($k['netto'] === 7850 && $k['ust'] === 1492 && $k['brutto'] === 9342, 'Summe netto, 19 % USt und brutto');
pruefe(array_column($k['apps'], 0) === ['paket_finanzen', 'paket_vertrieb'] && $k['apps'][0][1] === 'Paket Finanzen (FIBU, Archiv, Rechnungen, Lieferanten, Anfragen, Ausschreibungen, Bestellungen, Eingangsrechnungen, Verträge, Ausgaben)', 'Positionen je Paket mit Apps');
$kv = Apps::kosten($preise, ['verein', 'arbeit'], ['archiv']);
pruefe($kv['pakete'] === ['verein'] && $kv['zusatz'] === ['archiv'] && $kv['netto'] === 3800 && $kv['apps'][1][1] === 'Archiv (Zusatz)', 'Vereinsverwaltung mit Archiv-Zusatz');
pruefe(Apps::kosten($preise, ['finanzen'], ['archiv'])['netto'] === 4900, 'Zusatz nur zu seinem Paket berechnet');
$angaben = array_column(Apps::kostenAngaben($k), 1, 0);
pruefe($angaben['Gebuchte Pakete'] === "Paket Finanzen (FIBU, Archiv, Rechnungen, Lieferanten, Anfragen, Ausschreibungen, Bestellungen, Eingangsrechnungen, Verträge, Ausgaben): 49,00 €\nPaket Vertrieb (CRM, Kontakte, Marketing): 29,50 €", 'Mail-Angabe: Pakete mit Preis');
pruefe($angaben['Monatliche Kosten'] === "78,50 € zzgl. 19 % USt (14,92 €)\n= 93,42 € brutto pro Monat", 'Mail-Angabe: monatliche Kosten');

// Registrierung: Auswahl speichern, Kosten in beiden Mails
[$org, $benutzer] = testOrg($pdo, 'preise');
Apps::paketeSpeichern($pdo, $org, ...Apps::auswahlPruefen(['finanzen', 'arbeit']));
$o = (new Organisationen($pdo))->nachId($org);
pruefe(Apps::freigeschaltet($o) === ['fibu', 'archiv', 'rechnungen', 'lieferanten', 'anfragen', 'ausschreibungen', 'bestellungen', 'eingangsrechnungen', 'vertraege', 'ausgaben', 'projekte', 'agil', 'fahrtenbuch', 'personal'] && $o['apps_aus'] === 'crm,kontakte,marketing,mitglieder,finanzcontrolling,vertriebscontrolling,projektcontrolling,wissen',
    'Apps nicht gewählter Pakete sind abgeschaltet');
$kosten = Apps::kostenFuerOrg($preise, $o);
$admin = ['name' => 'Admin preise', 'email' => 'admin@preise.test', 'benutzername' => 'admin-preise'];
$betreiber = MailVorlage::text(Freigabe::anfrageMail($o, $admin, 'https://beispiel.test/freigabe.php', $kosten));
$klient = MailVorlage::text(Freigabe::eingangMail($o, $admin, 'https://beispiel.test/anmelden.php', $kosten));
pruefe(str_contains($betreiber, 'Paket Arbeit (Projekte, Agile Projekte, Fahrtenbuch, Personal): 39,00 €') && str_contains($betreiber, '88,00 € zzgl. 19 % USt (16,72 €)')
    && str_contains($betreiber, '104,72 € brutto'), 'Betreiber-Mail nennt Pakete und Gesamtkosten');
pruefe(str_contains($klient, 'Paket Finanzen') && str_contains($klient, '104,72 € brutto pro Monat'), 'Mail an den neuen Klienten nennt Pakete und Gesamtkosten');
pruefe(str_contains(MailVorlage::html(Freigabe::eingangMail($o, $admin, 'https://beispiel.test/anmelden.php', $kosten)), '88,00'), 'Kosten auch in der HTML-Fassung');

// Spätere Änderung durch den Plattform-Admin: neue Kosten in der Mail
$p = new Plattform($pdo);
$po = $p->organisation($org);
$m = MailVorlage::text(Plattform::appsMail($po, $po['admin'], Apps::freigeschaltet($o), Apps::appsDerPakete(['vertrieb']), 'https://beispiel.test/anmelden.php', Apps::kosten($preise, ['vertrieb'])));
pruefe(str_contains($m, '29,50 € zzgl. 19 % USt') && str_contains($m, 'Paket Vertrieb'), 'Mail nennt die neuen Gesamtkosten');

// Preisliste gehört zu keiner Organisation (Export bricht nicht ab)
pruefe(in_array('kbs_app_preise', OrgExport::GLOBAL, true), 'kbs_app_preise ist eine globale Tabelle im Export');

// Eigene Preise je Organisation (Plattform-Verwaltung): leer = Preisliste
[$org2] = testOrg($pdo, 'orgpreise');
$o2 = (new Organisationen($pdo))->nachId($org2);
pruefe(Apps::orgPreise($o2) === [] && Apps::preiseFuer($preise, $o2) === $preise, 'Ohne eigene Preise gilt die Preisliste');
[$vorher, $nachher] = Apps::orgPreiseSpeichern($pdo, $org2, ['paket_finanzen' => '39,00', 'paket_vertrieb' => '', 'archiv' => '0', 'fibu' => '1']);
pruefe($vorher === [] && $nachher === ['paket_finanzen' => 3900, 'archiv' => 0], 'Eigene Preise gespeichert (leer = Preisliste, 0 erlaubt)');
$o2 = (new Organisationen($pdo))->nachId($org2);
$geltend = Apps::preiseFuer($preise, $o2);
pruefe($geltend['paket_finanzen'] === 3900 && $geltend['paket_vertrieb'] === 2950 && $geltend['archiv'] === 0, 'Geltende Preise: eigener Preis vor Preisliste');
pruefe(Apps::kosten($geltend, ['finanzen', 'vertrieb'])['netto'] === 6850, 'Kosten mit eigenen Preisen');
erwarteFehler(fn() => Apps::orgPreiseSpeichern($pdo, $org2, ['paket_finanzen' => 'abc']), 'Paket Finanzen', 'Ungültiger eigener Preis abgelehnt');
pruefe(Apps::orgPreise((new Organisationen($pdo))->nachId($org2))['paket_finanzen'] === 3900, 'Nach einem Fehler bleiben die eigenen Preise unverändert');
pruefe((new Plattform($pdo))->organisationen() !== [] && array_key_exists('app_preise', (new Plattform($pdo))->organisationen()[0]), 'Plattform-Liste liefert app_preise');
$mail = MailVorlage::text(Plattform::appsMail($o2, ['name' => 'Admin'], ['fibu'], ['fibu'], 'https://beispiel.test/anmelden.php', Apps::kosten($geltend, ['finanzen'])));
pruefe(str_contains($mail, 'monatlichen Preise Ihrer Apps') && str_contains($mail, 'Paket Finanzen (FIBU, Archiv, Rechnungen, Lieferanten, Anfragen, Ausschreibungen, Bestellungen, Eingangsrechnungen, Verträge, Ausgaben): 39,00 €'), 'Mail bei geänderten Preisen nennt den eigenen Preis');
Apps::orgPreiseSpeichern($pdo, $org2, []);
pruefe(Apps::orgPreise((new Organisationen($pdo))->nachId($org2)) === [], 'Alle Felder leer = wieder Preisliste');
