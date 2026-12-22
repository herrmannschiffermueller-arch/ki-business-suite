<?php
// Beispieldateien für den KoSIT-Validator (Spec §8), ohne Datenbank: php tests/xrechnung-beispiele.php <Ordner>
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

$ordner = $argv[1] ?? '';
if ($ordner === '' || (!is_dir($ordner) && !mkdir($ordner, 0700, true))) {
    fwrite(STDERR, "Aufruf: php tests/xrechnung-beispiele.php <Ordner>\n");
    exit(2);
}
$pos = fn(int $satz, int $preis = 10000, string $text = 'Beratung', string $einheit = 'Std.', float $menge = 2.0): array
    => ['text' => $text, 'menge' => $menge, 'einheit' => $einheit, 'einzelpreis' => $preis, 'ust_satz' => $satz];
$beleg = fn(array $x = []): array => array_replace([
    'nummer' => 'RE-0001-2026', 'art' => 'rechnung', 'datum' => '2026-12-22', 'faellig_am' => '2027-01-05',
    'leistung_von' => '2026-12-01', 'leistung_bis' => '2026-12-15', 'referenz' => '', 'leitweg_id' => '', 'kleinunternehmer' => false,
    'ust0' => ['grund' => '', 'paragraf' => ''], 'bezug' => null, 'positionen' => [$pos(19)],
    'verkaeufer' => ['name' => 'Muster GmbH', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'land' => 'DE',
        'ust_id' => 'DE123456789', 'steuernummer' => '123/456/78901', 'kontakt' => 'Erika Muster', 'telefon' => '09861 1234',
        'email' => 'info@muster.test', 'iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX', 'handelsregister' => 'HRB 1'],
    'kaeufer' => ['name' => 'Kunde AG', 'zusatz' => 'Einkauf', 'strasse' => 'Platz 2', 'plz' => '10115', 'ort' => 'Berlin', 'land' => 'DE',
        'ust_id' => 'DE987654321', 'email' => 'rechnung@kunde.test'],
], $x);
$ausland = fn(string $land, string $ustId): array => ['name' => 'Client SA', 'zusatz' => '', 'strasse' => 'Rue 1', 'plz' => '1000',
    'ort' => 'Ville', 'land' => $land, 'ust_id' => $ustId, 'email' => 'billing@client.test'];
$bezug = ['nummer' => 'RE-0001-2026', 'datum' => '2026-12-01'];
$null = fn(string $grund, array $x = []): array => $beleg(['ust0' => ['grund' => $grund, 'paragraf' => '22'], 'positionen' => [$pos(0)]] + $x);

$faelle = [
    'ust19' => $beleg(),
    'ust7' => $beleg(['positionen' => [$pos(7, 2500, 'Buch', 'Stk.', 3.0)]]),
    'gemischt' => $beleg(['positionen' => [$pos(19), $pos(7, 2500, 'Buch', 'Stk.', 3.0)]]),
    'ust0-par4' => $null('par4'),
    'ust0-reverse' => $null('reverse', ['kaeufer' => $ausland('FR', 'FR12345678901')]),
    'ust0-ig' => $null('ig', ['kaeufer' => $ausland('AT', 'ATU12345678')]),
    'ust0-ausfuhr' => $null('ausfuhr', ['kaeufer' => $ausland('CH', '')]),
    'ust0-nicht-steuerbar' => $null('nicht_steuerbar'),
    'kleinunternehmer' => $beleg(['kleinunternehmer' => true, 'positionen' => [$pos(0)],
        'verkaeufer' => ['ust_id' => ''] + $beleg()['verkaeufer']]),
    'ohne-handelsregister' => $beleg(['kleinunternehmer' => true, 'positionen' => [$pos(0)],
        'verkaeufer' => ['ust_id' => '', 'handelsregister' => ''] + $beleg()['verkaeufer']]),
    'nicht-steuerbar-ohne-hr' => $null('nicht_steuerbar', ['verkaeufer' => ['handelsregister' => '', 'steuernummer' => ''] + $beleg()['verkaeufer']]),
    'rabatt' => $beleg(['positionen' => [$pos(19, 3000, 'Paket', 'Monate', 12.0), $pos(19, -1800, 'Rabatt', 'pauschal', 1.0)]]),
    'gutschrift' => $beleg(['art' => 'gutschrift', 'nummer' => 'GS-0001-2026', 'bezug' => $bezug]),
    'storno' => $beleg(['art' => 'storno', 'nummer' => 'ST-0001-2026', 'bezug' => $bezug]),
    'storno-gutschrift' => $beleg(['nummer' => 'ST-0002-2026', 'bezug' => ['nummer' => 'GS-0001-2026', 'datum' => '2026-12-05']]),
    'behoerde' => $beleg(['leitweg_id' => '991-12345-67', 'leistung_bis' => null]),
];
foreach ($faelle as $name => $fall) {
    file_put_contents($ordner . '/' . $name . '.xml', ERechnungXml::erzeugen($fall));
}
echo count($faelle) . " Dateien in $ordner\n";
