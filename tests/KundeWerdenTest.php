<?php
// Nach dem Testzeitraum: Erinnerung nach 31 Tagen, Wahl der Zahlungsweise (Paket nach Rechtsform), Mails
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

// Abschluss: Paket der Rechtsform freigeschaltet, Zahlungsweise gespeichert, Mail an den Admin, Nachricht an den Betreiber
Apps::preiseSpeichern($pdo, ['paket_komplett' => '30,00']);
$gesendet = [];
$kosten = KundeWerden::abschliessen($pdo, $org, 'jaehrlich');
$o = $orgs->nachId($org);
pruefe(!Apps::imTestmodus($o) && Apps::freigeschaltet($o) === Apps::PAKETE['komplett'][2] && $o['paket'] === 'komplett',
    'Testzeitraum beendet, Apps des Kompletten Pakets freigeschaltet');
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

erwarteFehler(fn() => KundeWerden::abschliessen($pdo, $org, 'monatlich'), 'nicht (mehr) im Testzeitraum', 'Zweiter Abschluss nicht möglich');

// Kunde ändert die Zahlungsweise selbst (Apps & Kosten): Wechsel zum Laufzeitende (Vertragsbeginn 15.12.2026,
// Änderung am 15.03.2027 → Stichtag 15.12.2027); Mail an den Betreiber im Stil der Organisation
$pdo->prepare("UPDATE kbs_organisationen SET vertrag_beginn = '2026-12-15' WHERE id = ?")->execute([$org]);
$admin = KundeWerden::admin($pdo, $org);
erwarteFehler(fn() => KundeWerden::zahlungsweiseAendern($pdo, $org, 'jaehrlich', $admin), 'unverändert', 'Unveränderte Zahlungsweise wird abgelehnt');

$pdo->prepare("UPDATE kbs_organisationen SET thema = 'fjord' WHERE id = ?")->execute([$org]);
$gesendet = [];
$erg = KundeWerden::zahlungsweiseAendern($pdo, $org, 'monatlich', $admin, '2027-03-15');
$o = $orgs->nachId($org);
pruefe($o['zahlungsweise'] === 'jaehrlich' && $o['zahlungsweise_neu'] === 'monatlich' && $o['zahlungsweise_ab'] === '2027-12-15'
    && $erg['wechsel']['zahlungsweiseAb'] === '2027-12-15', 'Wechsel auf monatlich zum Folgetag des Laufzeitendes vorgemerkt');
pruefe(KundeWerden::wechselText($erg['wechsel']) === 'Die Zahlungsweise wechselt zum 15.12.2027.', 'Rückmeldung nennt den Stichtag');
pruefe(count($gesendet) === 1 && $gesendet[0]['an'] === 'kbs-admin@hsc-sa.de', 'Genau eine Mail an den Betreiber (kbs-admin@hsc-sa.de)');
$mail = $gesendet[0]['m'];
$text = MailVorlage::text($mail);
pruefe(str_contains($text, 'Admin kundewerden') && str_contains($text, 'Zahlungsweise ab 15.12.2027: Jährliche Zahlungsweise → Monatliche Zahlungsweise')
    && str_contains($text, 'Die Zahlungsweise wechselt zum 15.12.2027.'), 'Mail nennt Zahlungsweise mit Datum und Administrator');
pruefe(($mail['stil']['primaer'] ?? '') === Themen::THEMEN['fjord']['primaer'] && $mail['absender'] === 'Administrator - KI Business Suite', 'Mail im Stil der Organisation (Themenfarbe), Gruß vom Administrator');
pruefe($mail['betreff'] === 'Die Zahlungsweise in der KI Business Suite wurde geändert: ' . $admin['name'] . ' – ' . $o['name'] && $mail['von'] === 'noreply@hsc-sa.de', 'Betreff nennt Administrator und Organisation, Absender noreply@hsc-sa.de');
pruefe(Mail::cc($mail) === [$admin['email']], 'Der ändernde Administrator steht in Kopie');
pruefe(Mail::cc(['cc' => ['a@example.de', 'kein-mail', 'a@example.de', '']]) === ['a@example.de'], 'Cc nur gültige Adressen, ohne Doppelte');
$html = MailVorlage::html($mail);
pruefe(str_contains($html, Themen::THEMEN['fjord']['primaer']) && str_contains($html, '>KI Business Suite</p>') && !str_contains($html, 'Zur Plattform-Verwaltung') && !str_contains($html, 'jederzeit anpassen') && !str_contains($html, 'cid:kbs-logo')
    && str_contains($html, 'cid:kbs-zeichen') && str_contains($html, '>KI Business Suite</p></td>'), 'HTML in den Farben der Organisation, Kopf mit Zeichen und „KI Business Suite“');
$logoName = Logo::speichern(['tmp_name' => KBS_WURZEL . '/assets/img/favicon.png', 'error' => UPLOAD_ERR_OK, 'name' => 'logo.png'], false);
$mitLogo = KundeWerden::aenderungMail(array_merge($o, ['logo_datei' => $logoName]), $admin, $erg['vorher'], $erg['nachher'], $erg['wechsel']);
pruefe(array_keys(MailVorlage::bilder($mitLogo)) === ['kbs-zeichen'] && !str_contains(MailVorlage::html($mitLogo), 'org-logo')
    && !str_contains(MailVorlage::html($mitLogo), htmlspecialchars((string)$o['name']) . '</p></td>'), 'Auch mit Logo der Organisation steht im Kopf nur die KI Business Suite');
Logo::loeschen($logoName);

// Rücknahme vor dem Stichtag
$gesendet = [];
$erg = KundeWerden::zahlungsweiseAendern($pdo, $org, 'jaehrlich', $admin, '2027-03-20');
$o = $orgs->nachId($org);
pruefe($o['zahlungsweise_neu'] === null && $o['zahlungsweise_ab'] === null && KundeWerden::wechselText($erg['wechsel']) === 'Die vorgemerkte Änderung entfällt.', 'Rücknahme: keine Vormerkung mehr');
pruefe(str_contains(MailVorlage::text($gesendet[0]['m']), '(vorgemerkter Wechsel zurückgenommen)'), 'Mail zur Rücknahme');
pruefe(str_contains(MailVorlage::text(['betreff' => 'x', 'text' => 'y']), 'KI Business Suite – Intelligente') && str_contains(MailVorlage::html(['betreff' => 'x', 'text' => 'y']), 'cid:kbs-logo'), 'Mails ohne Stil behalten das Design der Suite');
[$imTest] = testOrg($pdo, 'kundewerden3');
Apps::testStarten($pdo, $imTest);
erwarteFehler(fn() => KundeWerden::zahlungsweiseAendern($pdo, $imTest, 'monatlich', $admin), 'Kunde werden', 'Im Testzeitraum geht es über „Kunde werden“');

Mail::$abfangen = null;
PlattformAbrechnung::$startFuerTests = null;
