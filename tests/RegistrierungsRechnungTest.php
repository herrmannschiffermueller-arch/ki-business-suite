<?php
// Registrierung ohne Rechnung: Die erste Rechnung kommt mit dem Vertragsstart (PlattformAbrechnung), die Eingangsmail
// sagt nur, wann. Rechnungssteller und Zahlungsziel stehen weiter in RegistrierungsRechnung (AGB, Plattform-Abrechnung).
$pdo = Db::get();

[$org] = testOrg($pdo, 'rechnungreg');
$o = (new Organisationen($pdo))->nachId($org);
$admin = ['name' => 'Admin Rechnung', 'email' => 'admin@rechnungreg.test', 'benutzername' => 'admin-rechnungreg'];
$preise = ['paket_finanzen' => 6800, 'paket_vertrieb' => 2950, 'paket_arbeit' => 0, 'paket_verein' => 0, 'archiv' => 0];
$kosten = Apps::kosten($preise, ['finanzen', 'vertrieb']);

$b = RegistrierungsRechnung::betreiber();
pruefe($b['iban'] === 'DE03765600600008940649' && $b['kontoinhaber'] === 'Herrmann Schiffermüller', 'IBAN und Kontoinhaber');
pruefe(RegistrierungsRechnung::ibanText($b['iban']) === 'DE03 7656 0060 0008 9406 49', 'IBAN in Vierergruppen');
pruefe(RegistrierungsRechnung::ZAHLUNGSZIEL_TAGE === 14, 'Zahlungsziel 14 Tage');
pruefe(!method_exists('RegistrierungsRechnung', 'pdf') && !method_exists('RegistrierungsRechnung', 'nummer') && !method_exists('RegistrierungsRechnung', 'mailAngaben'),
    'Keine Registrierungsrechnung mehr (PDF, Nummer und Mailangaben entfallen)');

$jahrSatz = 'Die erste Rechnung erhalten Sie mit der Freischaltung per E-Mail.';
$monatSatz = 'Beginnt Ihr Vertrag am 1. eines Monats, erhalten Sie die erste Rechnung mit der Freischaltung; sonst ist der angebrochene Monat kostenfrei und die erste Rechnung kommt am 1. des Folgemonats.';
$kj = $kosten + ['zahlungsweise' => 'jaehrlich'];
$km = $kosten + ['zahlungsweise' => 'monatlich'];
$tj = MailVorlage::text(Freigabe::eingangMail($o, $admin, 'https://beispiel.test/anmelden.php', $kj));
pruefe(str_contains($tj, $jahrSatz) && !str_contains($tj, 'Anhang') && !str_contains($tj, 'KBS-RE-') && !str_contains($tj, 'Bitte überweisen'), 'Mail jährlich: erste Rechnung mit der Freischaltung, kein Anhang');
pruefe(str_contains($tj, 'jährlich, 12 Monate im Voraus') && str_contains($tj, '1.322,69 € brutto pro Jahr'), 'Mail jährlich: Jahresbetrag nach 5 % Rabatt');
$tm = MailVorlage::text(Freigabe::eingangMail($o, $admin, 'https://beispiel.test/anmelden.php', $km));
pruefe(str_contains($tm, $monatSatz) && !str_contains($tm, $jahrSatz) && !str_contains($tm, 'Anhang') && str_contains($tm, 'Zahlungsweise: monatlich') && !str_contains($tm, 'pro Jahr'),
    'Mail monatlich: Freischaltung am 1. sofort, sonst angebrochener Monat kostenfrei und erste Rechnung am 1. des Folgemonats');
$ohne = MailVorlage::text(Freigabe::eingangMail($o, $admin, 'https://beispiel.test/anmelden.php', $kosten + ['test' => true]));
pruefe(!str_contains($ohne, 'erste Rechnung') && str_contains($ohne, 'Testzeitraum'), 'Im Testzeitraum kein Hinweis auf eine Rechnung');
$null = MailVorlage::text(Freigabe::eingangMail($o, $admin, 'https://beispiel.test/anmelden.php', Apps::kosten($preise, ['arbeit']) + ['zahlungsweise' => 'jaehrlich']));
pruefe(!str_contains($null, 'erste Rechnung'), 'Bei 0,00 € kein Hinweis auf eine Rechnung');
$sofort = 'Die erste Rechnung erhalten Sie in wenigen Augenblicken per E-Mail.';
pruefe(PlattformAbrechnung::ersteRechnungSatz($kj, true, '2026-12-15') === $sofort && PlattformAbrechnung::ersteRechnungSatz(null) === '', 'Satz zur ersten Rechnung bei „Kunde werden“ jährlich: sofort');
pruefe(PlattformAbrechnung::ersteRechnungSatz($km, true, '2026-12-01') === $sofort, '„Kunde werden“ monatlich am 1.: erste Rechnung sofort');
pruefe(PlattformAbrechnung::ersteRechnungSatz($km, true, '2026-12-15') === 'Der angebrochene Monat ist kostenfrei; die erste Rechnung erhalten Sie am 1. des Folgemonats.',
    '„Kunde werden“ monatlich am 15.: angebrochener Monat kostenfrei, erste Rechnung am 1. des Folgemonats');
pruefe(PlattformAbrechnung::amErsten('2027-03-01') && !PlattformAbrechnung::amErsten('2027-03-10'), 'Monatserster erkannt');

// Versand: Anhänge werden weiterhin übergeben (z. B. von der Plattform-Abrechnung)
$gesendet = [];
Mail::$abfangen = function (string $an, array $mail, array $anhaenge = []) use (&$gesendet) { $gesendet[] = $anhaenge; };
Mail::senden('admin@rechnungreg.test', 'Admin', ['betreff' => 'x', 'text' => 'y'], [['name' => 'Rechnung.pdf', 'mime' => 'application/pdf', 'inhalt' => '%PDF-test']]);
Mail::$abfangen = null;
pruefe(($gesendet[0][0]['name'] ?? '') === 'Rechnung.pdf' && ($gesendet[0][0]['inhalt'] ?? '') === '%PDF-test', 'Anhang geht mit der Mail hinaus');

// Zahlungsweise: monatlich (Standard) oder jährlich (12 Monate im Voraus, 5 % Rabatt auf den Nettobetrag)
pruefe(Apps::zahlungsweise('jaehrlich') === 'jaehrlich' && Apps::zahlungsweise('quartal') === 'monatlich' && Apps::zahlungsweise(null) === 'monatlich', 'Zahlungsweise geprüft, Standard monatlich');
$mon = Apps::abrechnung($km);
$jahr = Apps::abrechnung($kj);
pruefe($mon['monate'] === 1 && $mon['rabatt'] === 0 && $mon['netto'] === 9750 && $mon['brutto'] === 11603, 'Monatlich: Betrag für einen Monat, ohne Rabatt');
pruefe($jahr['monate'] === 12 && $jahr['rabatt'] === 5850 && $jahr['netto'] === 111150 && $jahr['ust'] === 21119 && $jahr['brutto'] === 132269,
    'Jährlich: 12 Monate, 5 % Rabatt (58,50 €), netto 1.111,50 €, USt 211,19 €, brutto 1.322,69 €');
Apps::zahlungsweiseSpeichern($pdo, $org, 'jaehrlich');
pruefe((new Organisationen($pdo))->nachId($org)['zahlungsweise'] === 'jaehrlich', 'Zahlungsweise gespeichert');
