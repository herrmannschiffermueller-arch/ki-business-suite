<?php
// Wissensdatenbank: KI-Texterkennung für Scans (Opt-in), Modi, Grenzen, Administrator-Kategorien, Protokoll
$pdo = Db::get();
$d = __DIR__ . '/dateien/wissen/';
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'wiss-ki');
Apps::paketeSpeichern($pdo, $org, ['wissen']);
$wA = new Wissen($pdo, $org, $admin);
$lies = fn(string $n) => (string)file_get_contents($d . $n);
$idx = new WissenIndex($pdo, $org);

if (!class_exists('WissenKiAttrappe')) {
    final class WissenKiAttrappe implements KiModell
    {
        public int $aufrufe = 0;
        public array $letzte = [];
        public function __construct(public string $antwort = 'Rechnung Sammelbestellung Büromaterial', public bool $fehler = false)
        {
        }
        public function nachricht(array $anfrage): array
        {
            $this->aufrufe++;
            $this->letzte = $anfrage;
            if ($this->fehler) {
                throw new EingabeFehler('Anbieter nicht erreichbar');
            }
            return ['content' => [['type' => 'text', 'text' => $this->antwort]], 'stop_reason' => 'end_turn'];
        }
    }
}

// ---------- Standard und Möglichkeit ----------
pruefe(WissenKi::modus($pdo, $org) === 'aus', 'Standard: aus');
$m = WissenKi::moeglich($pdo, $org);
pruefe($m['ok'] === false && str_contains($m['grund'], 'Anbieter'), 'Ohne eingerichteten Anbieter nicht möglich');
erwarteFehler(fn() => WissenKi::setzen($pdo, $org, 'automatisch'), 'Anbieter', 'Einschalten ohne Anbieter abgelehnt');
erwarteFehler(fn() => WissenKi::setzen($pdo, $org, 'quatsch'), 'ungültig', 'Unbekannter Modus abgelehnt');
WissenKi::setzen($pdo, $org, 'aus');

KiModelle::zugangSpeichern($pdo, $org, 'mistral', 'mistral-schluessel-123', ['mistral-small-latest']);
$m = WissenKi::moeglich($pdo, $org);
pruefe($m['ok'] === false && str_contains($m['grund'], 'Bilder'), 'Mistral als Standardmodell liest keine Bilder und PDFs');
erwarteFehler(fn() => WissenKi::setzen($pdo, $org, 'manuell'), 'Bilder', 'Einschalten mit nicht bildfähigem Modell abgelehnt');
KiModelle::zugangSpeichern($pdo, $org, 'bedrock', 'ABSKbedrock-schluessel-1', ['anthropic.claude-sonnet-5-5'], 'eu-west-1');
KiModelle::standardSetzen($pdo, $org, 'bedrock:anthropic.claude-sonnet-5-5');
pruefe(WissenKi::moeglich($pdo, $org)['ok'] === true, 'Claude über Bedrock als Standardmodell: möglich');
pruefe(KiModelle::liestDokumente('bedrock:anthropic.claude-sonnet-5-5') && KiModelle::liestDokumente('anthropic:claude-opus-5-5') && !KiModelle::liestDokumente('mistral:mistral-small-latest') && !KiModelle::liestDokumente('unsinn'), 'Kennzeichen „liest Bilder und PDFs“: Claude ja, übrige nein');

// ---------- erkennen(): Anfrage an das Modell ----------
$k = new WissenKiAttrappe();
$text = WissenKi::erkennen($pdo, $org, $lies('scan.png'), 'image/png', $k);
$block = $k->letzte['messages'][0]['content'][0] ?? [];
pruefe($text === 'Rechnung Sammelbestellung Büromaterial' && $block['type'] === 'image' && $block['source']['type'] === 'base64' && $block['source']['media_type'] === 'image/png' && $block['source']['data'] === base64_encode($lies('scan.png')), 'Bild als Bildblock gesendet, Antworttext kommt zurück');
$k = new WissenKiAttrappe();
WissenKi::erkennen($pdo, $org, $lies('probe.pdf'), 'application/pdf', $k);
pruefe(($k->letzte['messages'][0]['content'][0]['type'] ?? '') === 'document' && $k->letzte['messages'][0]['content'][0]['source']['media_type'] === 'application/pdf' && ($k->letzte['tools'] ?? []) === [], 'PDF als Dokumentblock, ohne Werkzeuge');
$k = new WissenKiAttrappe();
pruefe(WissenKi::erkennen($pdo, $org, 'abc', 'text/plain', $k) === null && $k->aufrufe === 0, 'Textdateien gehen nie an die KI');
pruefe(WissenKi::erkennen($pdo, $org, str_repeat('a', 11 * 1024 * 1024), 'image/png', $k) === null && $k->aufrufe === 0, 'Zu große Dateien gehen nicht an die KI');
pruefe(WissenKi::erkennen($pdo, $org, $lies('scan.png'), 'image/png', new WissenKiAttrappe('', false)) === null, 'Leere Antwort: null');
pruefe(WissenKi::erkennen($pdo, $org, $lies('scan.png'), 'image/png', new WissenKiAttrappe('x', true)) === null, 'Fehler des Anbieters: null, keine Ausnahme');
// Die echte Bedrock-Klasse reicht Bild- und Dokumentblöcke unverändert durch
$gesendet = null;
$bedrock = new BedrockClaude('eu-west-1', 'schluessel', function (string $methode, string $url, ?array $daten) use (&$gesendet): array {
    $gesendet = $daten;
    return ['status' => 200, 'body' => json_encode(['content' => [['type' => 'text', 'text' => 'Erkannter Text']], 'stop_reason' => 'end_turn'])];
});
pruefe(WissenKi::erkennen($pdo, $org, $lies('scan.png'), 'image/png', $bedrock) === 'Erkannter Text' && $gesendet['messages'][0]['content'][0]['type'] === 'image', 'BedrockClaude sendet den Bildblock');
$gesendet = null;
$anthropic = new AnthropicClaude('schluessel', function (array $kopf, array $daten) use (&$gesendet): array {
    $gesendet = $daten;
    return ['status' => 200, 'body' => json_encode(['content' => [['type' => 'text', 'text' => 'Erkannter Text']], 'stop_reason' => 'end_turn'])];
});
pruefe(WissenKi::erkennen($pdo, $org, $lies('probe.pdf'), 'application/pdf', $anthropic) === 'Erkannter Text' && $gesendet['messages'][0]['content'][0]['type'] === 'document', 'AnthropicClaude sendet den Dokumentblock');

// ---------- Modus aus ----------
$kat = $wA->kategorieSpeichern(null, 'Allgemein', 'alle');
$intern = $wA->kategorieSpeichern(null, 'Intern', 'admin');
$neuerEntwurf = function (int $kategorie) use ($wA): int {
    $a = $wA->artikelAnlegen($kategorie, 'Scans', 'Text', '');
    return $wA->artikel($a)['offene_fassung']['id'];
};
$kA = new WissenKiAttrappe();
$wA->kiModellSetzen($kA);
$f = $neuerEntwurf($kat);
$wA->anhangInhaltHinzufuegen($f, $lies('scan.png'), 'scan.png');
pruefe($kA->aufrufe === 0 && $idx->suchen('sammelbestellung', ['entwurf']) === [], 'Modus aus: kein Aufruf, nichts im Index');
$scan = $wA->anhaenge($f)[0]['id'];
erwarteFehler(fn() => $wA->anhangErkennen($f, $scan), 'ausgeschaltet', 'Manuelles Erkennen bei „aus“ abgelehnt');

// ---------- Modus manuell ----------
WissenKi::setzen($pdo, $org, 'manuell');
$f2 = $neuerEntwurf($kat);
$wA->anhangInhaltHinzufuegen($f2, $lies('scan.png'), 'scan2.png');
pruefe($kA->aufrufe === 0, 'Manuell: beim Hochladen kein Aufruf');
$scan2 = $wA->anhaenge($f2)[0]['id'];
pruefe($wA->anhangErkennen($f2, $scan2) === true && $kA->aufrufe === 1, 'Manuell: auf Knopfdruck erkannt');
$treffer = $idx->suchen('sammelbestellung', ['entwurf']);
pruefe(count($treffer) === 1 && $treffer[0]['fassung_id'] === $f2 && $treffer[0]['anhang_ids'] === [$scan2], 'Erkannter Text ist im Index, Treffer nennt den Anhang');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_fassungen WHERE `text` LIKE '%ammelbestellung%' OR `notiz` LIKE '%ammelbestellung%'")->fetchColumn() === 0, 'Erkannter Text wird nirgends gespeichert');
pruefe(in_array('ki_erkennung', array_column($wA->protokoll((int)$pdo->query("SELECT artikel_id FROM kbs_wissen_fassungen WHERE id = $f2")->fetchColumn()), 'aktion'), true), 'Protokoll „ki_erkennung“');
$prot = $pdo->query("SELECT `details` FROM kbs_wissen_protokoll WHERE org_id = $org AND aktion = 'ki_erkennung' LIMIT 1")->fetchColumn();
pruefe(!str_contains((string)$prot, 'Sammelbestellung') && str_contains((string)$prot, 'bedrock'), 'Protokoll nennt Modell, aber nie den Inhalt');

// ---------- Modus automatisch ----------
WissenKi::setzen($pdo, $org, 'automatisch');
$f3 = $neuerEntwurf($kat);
$aufrufe = $kA->aufrufe;
$wA->anhangInhaltHinzufuegen($f3, $lies('scan.png'), 'scan3.png');
pruefe($kA->aufrufe === $aufrufe + 1 && count($idx->suchen('buromaterial', ['entwurf'])) === 2, 'Automatisch: Scan wird beim Hochladen erkannt');
$aufrufe = $kA->aufrufe;
$wA->anhangInhaltHinzufuegen($f3, $lies('probe.pdf'), 'text.pdf');
$wA->anhangInhaltHinzufuegen($f3, $lies('probe.docx'), 'text.docx');
pruefe($kA->aufrufe === $aufrufe, 'Dateien mit auslesbarem Text gehen nie an die KI');

// ---------- Administrator-Kategorie ----------
$fI = $neuerEntwurf($intern);
$aufrufe = $kA->aufrufe;
$wA->anhangInhaltHinzufuegen($fI, $lies('scan.png'), 'geheim.png');
pruefe($kA->aufrufe === $aufrufe, 'Kategorie „nur Administratoren“: automatisch nie an die KI');
$scanI = $wA->anhaenge($fI)[0]['id'];
erwarteFehler(fn() => $wA->anhangErkennen($fI, $scanI), 'Administratoren', 'Auch manuell nie');
pruefe($kA->aufrufe === $aufrufe, 'Attrappe wurde nicht aufgerufen');

// ---------- Fehler des Anbieters machen den Upload nicht ungültig ----------
$wA->kiModellSetzen(new WissenKiAttrappe('x', true));
$f4 = $neuerEntwurf($kat);
$id4 = $wA->anhangInhaltHinzufuegen($f4, $lies('scan.png'), 'fehler.png');
pruefe(array_column($wA->anhaenge($f4), 'id') === [$id4], 'Fehler der KI: Anhang trotzdem angelegt');
pruefe($wA->anhangErkennen($f4, $id4) === false, 'Manuell bei Fehler: false statt Ausnahme');

// ---------- Rechte ----------
$ben = new Benutzer($pdo, $org);
$m1 = $ben->einladen(['name' => 'Mia Eins', 'email' => 'm1@wiss-ki.test', 'benutzername' => 'm1-wiss-ki'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$w1 = new Wissen($pdo, $org, $m1);
$w1->kiModellSetzen($kA);
$f5 = $w1->artikel($w1->artikelAnlegen($kat, 'Von Mia', 'Text', ''))['offene_fassung']['id'];
$aufrufe = $kA->aufrufe;
$w1->anhangInhaltHinzufuegen($f5, $lies('scan.png'), 'mia.png');
pruefe($kA->aufrufe === $aufrufe + 1, 'Auch Mitglieder lösen im Modus automatisch die Erkennung aus (Kosten trägt die Organisation)');
erwarteFehler(fn() => $w1->anhangErkennen($f4, $id4), 'nicht gefunden', 'Fremden Entwurf kann ein Mitglied nicht erkennen lassen');
