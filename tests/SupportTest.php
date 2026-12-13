<?php
// Support: Prüfung der Eingaben, Mail an das Support-Postfach (Antwort an den Absender), Bestätigung, Begrenzung
$gesendet = [];
Mail::$abfangen = function (string $an, array $m, array $anhaenge) use (&$gesendet): void {
    $gesendet[] = ['an' => $an, 'm' => $m];
};

pruefe(Support::empfaenger() === (defined('SUPPORT_AN') && SUPPORT_AN !== '' ? SUPPORT_AN : 'kbs-support@hsc-sa.de'), 'Support-Postfach kbs-support@hsc-sa.de');
pruefe(Support::TELEFON === '0171 9467240' && Support::TELEFON_LINK === '+491719467240', 'Support-Telefon 0171 9467240');

$gut = ['thema' => 'fehler', 'betreff' => "Rechnung\nlässt sich nicht speichern", 'nachricht' => 'Beim Speichern erscheint eine Fehlermeldung.'];
erwarteFehler(fn() => Support::pruefen(['thema' => 'x'] + $gut), 'Thema', 'Unbekanntes Thema abgelehnt');
erwarteFehler(fn() => Support::pruefen(['betreff' => ''] + $gut), 'Betreff', 'Leerer Betreff abgelehnt');
erwarteFehler(fn() => Support::pruefen(['nachricht' => 'kurz'] + $gut), 'Anliegen', 'Zu kurze Nachricht abgelehnt');
erwarteFehler(fn() => Support::pruefen(['rueckruf' => '1', 'telefon' => 'abc'] + $gut), 'Telefonnummer', 'Rückruf ohne gültige Nummer abgelehnt');
$w = Support::pruefen($gut);
pruefe($w['betreff'] === 'Rechnung lässt sich nicht speichern' && $w['telefon'] === '', 'Zeilenumbruch im Betreff entfernt');
pruefe((bool)preg_match('/^SUP-\d{8}-[0-9A-F]{4}$/', Support::vorgangsnummer()), 'Vorgangsnummer SUP-JJJJMMTT-XXXX');

$absender = ['name' => 'Anna Admin', 'email' => 'anna@beispiel.test', 'rolle' => 'Administrator', 'organisation' => 'Beispiel GmbH', 'kennung' => 'KBS-123456'];
$nummer = Support::senden($absender, $gut + ['rueckruf' => '1', 'telefon' => '0981 12345']);
pruefe(count($gesendet) === 2, 'Zwei Mails: Support und Bestätigung');
$anfrage = $gesendet[0];
pruefe($anfrage['an'] === Support::empfaenger() && str_starts_with($anfrage['m']['betreff'], '[' . $nummer . '] Fehler melden: '), 'Anfrage an das Support-Postfach mit Vorgang und Thema im Betreff');
pruefe($anfrage['m']['antwort'] === 'anna@beispiel.test', 'Antworten gehen direkt an den Absender');
$text = MailVorlage::text($anfrage['m']);
pruefe(str_contains($text, 'Beispiel GmbH (KBS-123456)') && str_contains($text, 'Rückruf erbeten: 0981 12345') && str_contains($text, 'Beim Speichern'), 'Anfrage nennt Organisation, Rückrufnummer und Nachricht');
pruefe(str_contains(MailVorlage::html($anfrage['m']), 'cid:kbs-logo') && empty($anfrage['m']['stil']), 'Anfrage im Design der KI Business Suite');
$best = $gesendet[1];
pruefe($best['an'] === 'anna@beispiel.test' && str_contains($best['m']['betreff'], $nummer) && str_contains(MailVorlage::text($best['m']), Support::TELEFON), 'Bestätigung mit Vorgangsnummer und Telefonnummer');

// Plattform-Administrator ohne Organisation
$gesendet = [];
Support::senden(['name' => 'Herrmann', 'email' => 'h@beispiel.test', 'rolle' => 'Plattform-Administrator'], ['thema' => 'idee'] + $gut);
pruefe(!str_contains(MailVorlage::text($gesendet[0]['m']), 'Organisation:') && str_contains(MailVorlage::text($gesendet[0]['m']), 'Plattform-Administrator'), 'Anfrage eines Plattform-Administrators ohne Organisation');

// Höchstens 5 Anfragen je Stunde und Sitzung
$s = [];
$jetzt = 1800000000;
for ($i = 0; $i < Support::MAX_JE_STUNDE; $i++) {
    Support::erlaubt($s, true, $jetzt + $i);
}
pruefe(!Support::erlaubt($s, false, $jetzt + 10), 'Sechste Anfrage in der Stunde gesperrt');
pruefe(Support::erlaubt($s, false, $jetzt + 3700), 'Nach einer Stunde wieder erlaubt');

Mail::$abfangen = null;
