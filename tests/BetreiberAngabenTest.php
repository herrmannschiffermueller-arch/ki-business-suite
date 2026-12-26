<?php
// Betreiberangaben aus der Konfiguration: ohne Konstanten wie bisher, mit Konstanten genau deren Wert.
declare(strict_types=1);

require_once __DIR__ . '/konstanten-hilfe.php';

$zeige = 'echo implode("|", [Support::telefon(), Support::telefonLink(), webseiteUrl(), Support::empfaenger()]);';
pruefe(kbsMitKonstanten([], $zeige) === '0171 9467240|+491719467240|https://hsc-sa.de/kbs-webseite/|kbs-support@hsc-sa.de', 'Ohne Konstanten wie bisher');
pruefe(kbsMitKonstanten(['SUPPORT_TELEFON' => '', 'WEBSEITE_URL' => '', 'SUPPORT_AN' => 'hilfe@example.org'], $zeige) === '|||hilfe@example.org', 'Leer definiert: kein Telefon, keine Webseite');
pruefe(kbsMitKonstanten(['SUPPORT_TELEFON' => '0981 / 12 34', 'WEBSEITE_URL' => 'https://example.org/'], $zeige) === '0981 / 12 34|09811234|https://example.org/|kbs-support@hsc-sa.de', 'Eigene Nummer: Wählfolge ohne Trennzeichen');

$beispiel = (string)file_get_contents(KBS_WURZEL . '/config.example.php');
pruefe(!str_contains($beispiel, 'hsc-sa.de') && !str_contains($beispiel, 'Schifferm') && !str_contains($beispiel, 'DE03 7656'), 'config.example.php ohne Angaben des heutigen Betreibers');
foreach (['FREIGABE_AN', 'AENDERUNG_AN', 'SUPPORT_AN', 'MAIL_ABSENDER_NOREPLY'] as $k) {
    pruefe(preg_match("/^const {$k} = '[a-z-]+@example\\.org';/m", $beispiel) === 1, "config.example.php: {$k} aktiv mit example.org");
}

// Die Hilfe des KI-Assistenten nennt dieselben Angaben
$hilfe = 'echo json_encode(SuiteHilfe::suchen("support telefon hotline"), JSON_UNESCAPED_UNICODE);';
$text = kbsMitKonstanten([], $hilfe);
pruefe(str_contains($text, 'Telefon: 0171 9467240, E-Mail: kbs-support@hsc-sa.de'), 'Hilfe ohne Konstanten wie bisher');
$text = kbsMitKonstanten(['SUPPORT_TELEFON' => '', 'SUPPORT_AN' => 'hilfe@example.org'], $hilfe);
pruefe(str_contains($text, 'E-Mail: hilfe@example.org') && !str_contains($text, '9467240') && !str_contains($text, '{support}'), 'Hilfe mit eigener Adresse, ohne Telefon');
