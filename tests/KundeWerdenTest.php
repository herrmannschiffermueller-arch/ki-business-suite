<?php
// Nach dem Testzeitraum: Erinnerung nach 31 Tagen, Auswahl von Paketen und Zahlungsweise, Rechnung per Mail
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$gesendet = [];
Mail::$abfangen = function (string $an, array $m, array $anhaenge) use (&$gesendet): void {
    $gesendet[] = ['an' => $an, 'm' => $m, 'anhaenge' => $anhaenge];
};
// Abrechnung ausdrücklich aus: beim Vertragsstart geht dann nur der Hinweis an den Betreiber (feste Zahl von Mails)
PlattformAbrechnung::$startFuerTests = '';

[$org] = testOrg($pdo, 'kundewerden');
Apps::testStarten($pdo, $org);
$jetzt = strtotime('2026-12-15 08:00:00');
$setzeFrei = fn(int $tageVorher) => $pdo->prepare('UPDATE kbs_organisationen SET freigegeben_am = ? WHERE id = ?')
    ->execute([date('Y-m-d H:i:s', $jetzt - $tageVorher * 86400), $org]);
$istFaellig = fn() => in_array($org, array_map(fn($o) => (int)$o['id'], KundeWerden::faellige($pdo, $jetzt)), true);

$setzeFrei(30);
pruefe(!$istFaellig(), 'Nach 30 Tagen noch keine Erinnerung');
$setzeFrei(31);
pruefe($istFaellig(), 'Nach 31 Tagen ist die Erinnerung fällig');

// Nicht freigegebene oder nicht im Test befindliche Organisationen bekommen keine
[$ohneTest] = testOrg($pdo, 'kundewerden2');
$pdo->prepare('UPDATE kbs_organisationen SET freigegeben_am = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', $jetzt - 40 * 86400), $ohneTest]);
pruefe(!in_array($ohneTest, array_map(fn($o) => (int)$o['id'], KundeWerden::faellige($pdo, $jetzt)), true), 'Ohne Testzeitraum keine Erinnerung');

$gesendet = [];
[$anzahlOk, $anzahlFehler] = KundeWerden::erinnern($pdo, 'https://beispiel.test/einstellungen/kunde-werden.php', $jetzt);
$an = array_column($gesendet, 'an');
pruefe($anzahlOk === 1 && $anzahlFehler === 0 && $an === ['admin@kundewerden.test'], 'Erinnerung an den Administrator verschickt');
$erinnerung = MailVorlage::text($gesendet[0]['m']);
pruefe(str_contains($erinnerung, 'Kunde werden') && str_contains($erinnerung, 'kunde-werden.php') && str_contains($erinnerung, 'Daten aus dem Testzeitraum'), 'Erinnerung mit Link und Hinweis auf erhaltene Daten');
pruefe(!$istFaellig(), 'Jede Organisation wird nur einmal erinnert');
$gesendet = [];
KundeWerden::erinnern($pdo, 'https://beispiel.test/x', $jetzt + 86400);
pruefe($gesendet === [], 'Zweiter Lauf schickt keine weitere Mail');

// Ungültige Auswahl ändert nichts
erwarteFehler(fn() => KundeWerden::abschliessen($pdo, $org, [], [], 'monatlich'), 'mindestens ein Paket', 'Ohne Paket kein Abschluss');
erwarteFehler(fn() => KundeWerden::abschliessen($pdo, $org, ['verein', 'finanzen'], [], 'monatlich'), 'abschließend', 'Vereinsverwaltung nicht mit anderen Paketen');
pruefe(Apps::imTestmodus($orgs->nachId($org)), 'Nach ungültiger Auswahl weiter im Testmodus');

// Abschluss: Pakete freigeschaltet, Zahlungsweise gespeichert, Rechnung an den Admin, Nachricht an den Betreiber
Apps::preiseSpeichern($pdo, ['paket_finanzen' => '20,00', 'paket_vertrieb' => '10,00']);
$gesendet = [];
$kosten = KundeWerden::abschliessen($pdo, $org, ['finanzen', 'vertrieb'], [], 'jaehrlich');
$o = $orgs->nachId($org);
pruefe(!Apps::imTestmodus($o) && Apps::freigeschaltet($o) === ['fibu', 'archiv', 'rechnungen', 'lieferanten', 'anfragen', 'ausschreibungen', 'bestellungen', 'eingangsrechnungen', 'vertraege', 'ausgaben', 'crm', 'kontakte', 'marketing'] && $o['paket'] === 'finanzen,vertrieb',
    'Testzeitraum beendet, Apps der gewählten Pakete freigeschaltet');
pruefe($o['zahlungsweise'] === 'jaehrlich', 'Zahlungsweise gespeichert');
pruefe(Apps::abrechnung($kosten)['brutto'] === 40698, 'Jahresbetrag 12 × 30,00 € − 5 % = 342,00 € + 19 % USt = 406,98 €');
pruefe(count($gesendet) === 3, 'Drei Mails: Administrator, Betreiber und Hinweis zur ausgeschalteten Abrechnung');
$kunde = $gesendet[0];
pruefe($kunde['an'] === 'admin@kundewerden.test', 'Willkommensmail an den Administrator');
pruefe($kunde['anhaenge'] === [] && !str_contains($kunde['m']['betreff'], 'Rechnung'), 'Willkommensmail ohne Rechnung im Anhang');
$text = MailVorlage::text($kunde['m']);
pruefe(str_contains($text, '406,98') && str_contains($text, 'jährlich') && str_contains($text, 'Die erste Rechnung erhalten Sie in wenigen Augenblicken per E-Mail.')
    && !str_contains($text, 'Anhang') && !str_contains($text, 'KBS-RE-'), 'Willkommensmail nennt Betrag, Zahlungsweise und wann die erste Rechnung kommt');
pruefe($gesendet[1]['an'] === Freigabe::empfaenger() && str_starts_with($gesendet[1]['m']['betreff'], 'Neuer Kunde') && str_contains(MailVorlage::text($gesendet[1]['m']), 'ist jetzt Kunde')
    && !str_contains(MailVorlage::text($gesendet[1]['m']), 'KBS-RE-'), 'Betreiber wird benachrichtigt');
pruefe($gesendet[2]['an'] === Freigabe::empfaenger() && str_contains($gesendet[2]['m']['betreff'], 'Abrechnung nicht eingeschaltet'), 'Vertragsstart bei ausgeschalteter Abrechnung: Hinweis an den Betreiber');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_plattform_abrechnungen WHERE kunde_org_id = $org")->fetchColumn() === 0, 'Bei ausgeschalteter Abrechnung keine Abrechnungszeile');
$kostenMonat = array_replace($kosten, ['zahlungsweise' => 'monatlich']);
$monatlichText = MailVorlage::text(KundeWerden::willkommenMail($o, ['name' => 'A'], $kostenMonat, '2026-12-15'));
pruefe(str_contains($monatlichText, 'Der angebrochene Monat ist kostenfrei; die erste Rechnung erhalten Sie am 1. des Folgemonats.'), 'Willkommensmail monatlich am 15.: erste Rechnung am 1. des Folgemonats');
$ersterText = MailVorlage::text(KundeWerden::willkommenMail($o, ['name' => 'A'], $kostenMonat, '2026-12-01'));
pruefe(str_contains($ersterText, 'Die erste Rechnung erhalten Sie in wenigen Augenblicken per E-Mail.') && !str_contains($ersterText, 'kostenfrei'), 'Willkommensmail monatlich am 1.: erste Rechnung sofort');
$admK = ['name' => 'A', 'email' => 'a@kundewerden.test'];
pruefe(str_contains(MailVorlage::text(KundeWerden::betreiberMail($o, $admK, $kostenMonat, '2026-12-15')), 'die erste Monatsrechnung folgt am 1. des Folgemonats')
    && str_contains(MailVorlage::text(KundeWerden::betreiberMail($o, $admK, $kostenMonat, '2026-12-01')), 'die erste Monatsrechnung erstellt die Plattform-Abrechnung sofort'),
    'Betreiber-Mail monatlich: am 15. ab dem 1. des Folgemonats, am 1. sofort');

erwarteFehler(fn() => KundeWerden::abschliessen($pdo, $org, ['finanzen'], [], 'monatlich'), 'nicht (mehr) im Testzeitraum', 'Zweiter Abschluss nicht möglich');

// Kunde ändert Pakete und Zahlungsweise selbst (Apps & Kosten): Neues sofort, Abbestelltes und Zahlungsweise zum
// Laufzeitende (Vertragsbeginn 15.12.2026, Änderung am 15.03.2027 → Stichtag 15.12.2027); Mail an den Betreiber im Stil der Organisation
$pdo->prepare("UPDATE kbs_organisationen SET vertrag_beginn = '2026-12-15' WHERE id = ?")->execute([$org]);
$admin = KundeWerden::admin($pdo, $org);
Apps::preiseSpeichern($pdo, ['paket_finanzen' => '20,00', 'paket_vertrieb' => '10,00', 'paket_arbeit' => '40,00', 'paket_verein' => '25,00', 'archiv' => '5,00']);
erwarteFehler(fn() => KundeWerden::appsAendern($pdo, $org, ['vertrieb', 'finanzen'], [], 'jaehrlich', $admin), 'unverändert', 'Unveränderte Auswahl wird abgelehnt');
erwarteFehler(fn() => KundeWerden::appsAendern($pdo, $org, ['verein', 'arbeit'], [], 'jaehrlich', $admin), 'abschließend', 'Vereinsverwaltung nur allein');
erwarteFehler(fn() => KundeWerden::appsAendern($pdo, $org, [], [], 'jaehrlich', $admin), 'mindestens ein Paket', 'Ohne Paket keine Änderung');
pruefe($orgs->nachId($org)['paket'] === 'finanzen,vertrieb', 'Nach abgelehnter Änderung bleibt die Auswahl');

$pdo->prepare("UPDATE kbs_organisationen SET thema = 'fjord' WHERE id = ?")->execute([$org]);
$gesendet = [];
$erg = KundeWerden::appsAendern($pdo, $org, ['finanzen', 'vertrieb', 'arbeit'], [], 'monatlich', $admin, '2027-03-15');
$o = $orgs->nachId($org);
pruefe(in_array('personal', Apps::freigeschaltet($o), true) && $o['paket'] === 'finanzen,vertrieb,arbeit', 'Neues Paket gilt sofort');
pruefe($o['zahlungsweise'] === 'jaehrlich' && $o['zahlungsweise_neu'] === 'monatlich' && $o['zahlungsweise_ab'] === '2027-12-15'
    && $erg['wechsel']['zahlungsweiseAb'] === '2027-12-15' && $erg['wechsel']['neu'] === ['paket_arbeit'], 'Wechsel auf monatlich zum Folgetag des Laufzeitendes vorgemerkt');
pruefe(KundeWerden::wechselText($erg['wechsel']) === 'Neu gebuchte Pakete gelten ab sofort. Die Zahlungsweise wechselt zum 15.12.2027.', 'Rückmeldung nennt Sofortiges und Vorgemerktes');
pruefe($erg['vorher']['netto'] === 3000 && $erg['nachher']['netto'] === 7000, 'Kosten vorher 30,00 €, nachher 70,00 € netto');
pruefe(str_contains(MailVorlage::text(KundeWerden::aenderungMail($orgs->nachId($org), $admin, $erg['vorher'], $erg['nachher'], $erg['wechsel'])),
    'sofern volle Monate bis zum Laufzeitende verbleiben'), 'Betreiber-Mail: Zusatzrechnung nur, sofern volle Monate verbleiben');
pruefe(substr_count(MailVorlage::text(KundeWerden::aenderungMail($orgs->nachId($org), $admin, $erg['vorher'], $erg['nachher'], $erg['wechsel'])),
    'bis zum Laufzeitende') === 1, 'Betreiber-Mail nennt das Laufzeitende nur einmal');
pruefe(KundeWerden::differenzText(3000, 7000) === '+ 40,00 € pro Monat netto (Mehrkosten)' && KundeWerden::differenzText(7000, 3000) === '− 40,00 € pro Monat netto (Ersparnis)'
    && KundeWerden::differenzText(100, 100) === 'unverändert', 'Differenz als Text');
pruefe(count($gesendet) === 1 && $gesendet[0]['an'] === 'kbs-admin@hsc-sa.de', 'Genau eine Mail an den Betreiber (kbs-admin@hsc-sa.de)');
$mail = $gesendet[0]['m'];
$text = MailVorlage::text($mail);
pruefe(str_contains($text, 'Neu: ab sofort: Paket Arbeit (Projekte, Agile Projekte, Fahrtenbuch, Personal)') && str_contains($text, '+ 40,00 €') && str_contains($text, 'Admin kundewerden')
    && str_contains($text, 'Zahlungsweise ab 15.12.2027: Jährliche Zahlungsweise → Monatliche Zahlungsweise'), 'Mail nennt neue Apps (ab sofort), Differenz, Zahlungsweise mit Datum und Administrator');
pruefe(($mail['stil']['primaer'] ?? '') === Themen::THEMEN['fjord']['primaer'] && $mail['absender'] === 'Administrator - KI Business Suite', 'Mail im Stil der Organisation (Themenfarbe), Gruß vom Administrator');
pruefe($mail['betreff'] === 'Die Auswahl von Paketen in der KI Business Suite wurde geändert: ' . $admin['name'] . ' – ' . $o['name'] && $mail['von'] === 'noreply@hsc-sa.de', 'Betreff nennt Administrator und Organisation, Absender noreply@hsc-sa.de');
pruefe(Mail::cc($mail) === [$admin['email']], 'Der ändernde Administrator steht in Kopie');
pruefe(str_contains($mail['text'], 'Neu gebuchte Pakete gelten ab sofort; bei jährlicher Zahlungsweise werden sie anteilig') && str_contains($mail['text'], 'Die Zahlungsweise wechselt zum 15.12.2027.')
    && !str_contains($mail['text'], '01. des nächsten Monats'), 'Mail nennt die tatsächlichen Daten statt des 1. des nächsten Monats');
pruefe(Mail::cc(['cc' => ['a@example.de', 'kein-mail', 'a@example.de', '']]) === ['a@example.de'], 'Cc nur gültige Adressen, ohne Doppelte');
$html = MailVorlage::html($mail);
pruefe(str_contains($html, Themen::THEMEN['fjord']['primaer']) && str_contains($html, '>KI Business Suite</p>') && !str_contains($html, 'Zur Plattform-Verwaltung') && !str_contains($html, 'jederzeit anpassen') && !str_contains($html, 'cid:kbs-logo')
    && str_contains($html, 'cid:kbs-zeichen') && str_contains($html, '>KI Business Suite</p></td>'), 'HTML in den Farben der Organisation, Kopf mit Zeichen und „KI Business Suite“');
$logoName = Logo::speichern(['tmp_name' => KBS_WURZEL . '/assets/img/favicon.png', 'error' => UPLOAD_ERR_OK, 'name' => 'logo.png'], false);
$mitLogo = KundeWerden::aenderungMail(array_merge($o, ['logo_datei' => $logoName]), $admin, $erg['vorher'], $erg['nachher']);
pruefe(array_keys(MailVorlage::bilder($mitLogo)) === ['kbs-zeichen'] && !str_contains(MailVorlage::html($mitLogo), 'org-logo')
    && !str_contains(MailVorlage::html($mitLogo), htmlspecialchars((string)$o['name']) . '</p></td>'), 'Auch mit Logo der Organisation steht im Kopf nur die KI Business Suite');
Logo::loeschen($logoName);

// Wechsel zur Vereinsverwaltung: als Ganzes zum Laufzeitende; im Testzeitraum ist die Seite nicht zuständig
$gesendet = [];
$erg = KundeWerden::appsAendern($pdo, $org, ['verein'], ['archiv'], 'monatlich', $admin, '2027-03-15');
$o = $orgs->nachId($org);
$abText = MailVorlage::text($gesendet[0]['m']);
pruefe($erg['nachher']['netto'] === 3000 && str_contains($abText, 'Abbestellt zum 15.12.2027: Paket Finanzen') && str_contains($abText, 'Neu zum 15.12.2027: Paket Vereinsverwaltung') && str_contains($abText, 'Archiv (Zusatz)'),
    'Wechsel zur Vereinsverwaltung mit Archiv: 30,00 € netto, Mail nennt Abbestelltes und Neues mit Datum');
pruefe($erg['wechsel']['ab'] === '2027-12-15' && $erg['wechsel']['neu'] === [] && !Apps::an($o, 'mitglieder') && Apps::an($o, 'crm') && $o['paket_neu'] === 'verein',
    'Bis zum Stichtag bleibt alles wie bisher');
$st = PaketWechsel::stand($o, '2027-12-15');
pruefe(Apps::an($st, 'mitglieder') && Apps::an($st, 'archiv') && !Apps::an($st, 'crm'), 'Ab dem Stichtag: Vereinsverwaltung mit Archiv');
erwarteFehler(fn() => KundeWerden::appsAendern($pdo, $org, ['verein'], ['archiv'], 'monatlich', $admin, '2027-03-16'), 'unverändert', 'Unverändert gegenüber dem vorgemerkten Stand');
$gesendet = [];
$erg = KundeWerden::appsAendern($pdo, $org, ['finanzen', 'vertrieb', 'arbeit'], [], 'jaehrlich', $admin, '2027-03-20');
$o = $orgs->nachId($org);
$zText = MailVorlage::text($gesendet[0]['m']);
pruefe($o['paket_neu'] === null && $o['pakete_ab'] === null && $o['zahlungsweise_neu'] === null && $erg['wechsel']['neu'] === [], 'Rücknahme: keine Vormerkung mehr');
pruefe(KundeWerden::wechselText($erg['wechsel']) === 'Die vorgemerkte Änderung entfällt.', 'Rückmeldung bei Rücknahme: die vorgemerkte Änderung entfällt');
pruefe(str_contains($zText, 'Vormerkung zurückgenommen: Paket Vereinsverwaltung') && str_contains($zText, 'Abbestellung zurückgenommen: Paket Finanzen')
    && str_contains($zText, '(vorgemerkter Wechsel zurückgenommen)') && !str_contains($zText, 'Abbestellt'), 'Mail zur Rücknahme');
pruefe(str_contains(MailVorlage::text(['betreff' => 'x', 'text' => 'y']), 'KI Business Suite – Intelligente') && str_contains(MailVorlage::html(['betreff' => 'x', 'text' => 'y']), 'cid:kbs-logo'), 'Mails ohne Stil behalten das Design der Suite');
[$imTest] = testOrg($pdo, 'kundewerden3');
Apps::testStarten($pdo, $imTest);
erwarteFehler(fn() => KundeWerden::appsAendern($pdo, $imTest, ['finanzen'], [], 'monatlich', $admin), 'Kunde werden', 'Im Testzeitraum geht es über „Kunde werden“');

Mail::$abfangen = null;
PlattformAbrechnung::$startFuerTests = null;
