<?php
// CSV-Export der EÜR-Buchungen bzw. des Journals (Doppik) eines Jahres – Semikolon, UTF-8 mit BOM (für Excel).
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht();

$jahr = fibuJahr();
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="fibu-' . $jahr . '.csv"');
$aus = fopen('php://output', 'w');
fwrite($aus, "\xEF\xBB\xBF");
$zelle = fn($wert) => is_string($wert) && preg_match('/^[=+\-@]/', $wert) ? "'" . $wert : $wert; // Formel-Einschleusung verhindern

if ($modus === 'euer') {
    fputcsv($aus, ['Datum', 'Beleg', 'Art', 'Text', 'Kategorie', 'Sachkonto (' . Kontenrahmen::name($kontenrahmen) . ')', 'Konto', 'Netto', 'USt-Satz', 'USt', 'Brutto'], ';');
    foreach (array_reverse((new Euer(db(), $orgId))->liste($jahr, '', '', 100000)) as $b) {
        fputcsv($aus, array_map($zelle, [datumDe($b['datum']), $b['belegnummer'], $b['typ'] === 'einnahme' ? 'Einnahme' : 'Ausgabe', $b['text'], $b['kategorie'], (string)($b['sachkonto'] ?? ''), $b['konto'],
            Geld::format(Geld::ausDb($b['netto'])), $b['ust_satz'] . ' %', Geld::format(Geld::ausDb($b['ust'])), Geld::format(Geld::ausDb($b['brutto']))]), ';');
    }
} else {
    $j = (new DpJahre(db(), $orgId))->nachJahr($jahr);
    fputcsv($aus, ['Datum', 'Beleg', 'Text', 'Konto', 'Bezeichnung', 'Soll', 'Haben', 'Steuerschlüssel'], ';');
    if ($j !== null) {
        foreach (array_reverse((new DpBuchungen(db(), $orgId))->journal((int)$j['id'])) as $b) {
            foreach ($b['zeilen'] as $z) {
                fputcsv($aus, array_map($zelle, [datumDe($b['datum']), $b['belegnummer'], $b['text'], $z['nummer'], $z['bezeichnung'],
                    $z['soll'] ? Geld::format($z['soll']) : '', $z['haben'] ? Geld::format($z['haben']) : '', $z['ust_schluessel'] ?? '']), ';');
            }
        }
    }
}
fclose($aus);
