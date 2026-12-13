<?php
// Wissensdatenbank: Befunde der Abschlussprüfung (Wettlauf beim Hochladen, Verwerfen mit Anhang, Löschen nach Archiv-Vernichtung, Nummern)
$pdo = Db::get();
$d = __DIR__ . '/dateien/wissen/';
[$org, $admin] = testOrg($pdo, 'wiss-rev');
Apps::paketeSpeichern($pdo, $org, ['wissen']);
$w = new Wissen($pdo, $org, $admin);
$kat = $w->kategorieSpeichern(null, 'Allgemein', 'alle');
$lies = fn(string $n) => (string)file_get_contents($d . $n);
$aktiv = fn() => (int)$pdo->query("SELECT COUNT(*) FROM kbs_archiv WHERE org_id = $org AND quelle = 'wissen' AND status = 'aktiv'")->fetchColumn();
$zustand = fn(int $f) => (string)$pdo->query("SELECT zustand FROM kbs_wissen_fassungen WHERE id = $f")->fetchColumn();

// 1) Wettlauf: Die Fassung wird veröffentlicht, während der Anhang noch ausgelesen wird
KiModelle::zugangSpeichern($pdo, $org, 'bedrock', 'ABSKbedrock-schluessel-1', ['anthropic.claude-sonnet-5-5'], 'eu-west-1');
KiModelle::standardSetzen($pdo, $org, 'bedrock:anthropic.claude-sonnet-5-5');
WissenKi::setzen($pdo, $org, 'automatisch');
$a1 = $w->artikelAnlegen($kat, 'Wettlauf', 'Text', '');
$f1 = $w->artikel($a1)['offene_fassung']['id'];
$veroeffentlichender = new class ($w, $f1) implements KiModell {
    public function __construct(private Wissen $w, private int $f)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->w->veroeffentlichen($this->f);
        return ['content' => [['type' => 'text', 'text' => 'Gescannter Text']], 'stop_reason' => 'end_turn'];
    }
};
$w->kiModellSetzen($veroeffentlichender);
erwarteFehler(fn() => $w->anhangInhaltHinzufuegen($f1, $lies('scan.png'), 'scan.png'), 'Entwurf', 'Anhang an eine inzwischen veröffentlichte Fassung wird abgelehnt');
$w->kiModellSetzen(null);
pruefe($zustand($f1) === 'veroeffentlicht' && $w->anhaenge($f1) === [] && $aktiv() === 0, 'Veröffentlichte Fassung bleibt veröffentlicht, die abgelegte Datei ist wieder vernichtet');
WissenKi::setzen($pdo, $org, 'aus');

// 2) Verwerfen eines nie veröffentlichten Artikels vernichtet seine Anhänge im Archiv
$a2 = $w->artikelAnlegen($kat, 'Wird verworfen', 'Text', '');
$f2 = $w->artikel($a2)['offene_fassung']['id'];
$w->anhangInhaltHinzufuegen($f2, $lies('probe.txt'), 'eins.txt');
$w->anhangInhaltHinzufuegen($f2, $lies('probe.csv'), 'zwei.csv');
pruefe($aktiv() === 2, 'Vor dem Verwerfen: zwei Anhänge im Archiv');
$w->verwerfen($f2);
pruefe($aktiv() === 0, 'Verwerfen vernichtet die Archiv-Dateien der Anhänge');

// 3) Löschen, obwohl ein Anhang schon in der Archiv-App vernichtet wurde
$a3 = $w->artikelAnlegen($kat, 'Wird gelöscht', 'Text', '');
$f3 = $w->artikel($a3)['offene_fassung']['id'];
$id1 = $w->anhangInhaltHinzufuegen($f3, $lies('probe.txt'), 'eins.txt');
$id2 = $w->anhangInhaltHinzufuegen($f3, $lies('probe.csv'), 'zwei.csv');
$w->veroeffentlichen($f3);
Archiv::fuerWissen($pdo, $org, $admin)->vernichten($id1, 'Aufräumen im Archiv');
$w->loeschen($a3);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_artikel WHERE id = $a3")->fetchColumn() === 0 && $aktiv() === 0, 'Löschen klappt auch, wenn ein Anhang schon vernichtet ist');
$a3b = $w->artikelAnlegen($kat, 'Anhang schon weg', 'Text', '');
$f3b = $w->artikel($a3b)['offene_fassung']['id'];
$id3 = $w->anhangInhaltHinzufuegen($f3b, $lies('probe.txt'), 'drei.txt');
Archiv::fuerWissen($pdo, $org, $admin)->vernichten($id3, 'Aufräumen im Archiv');
$w->anhangEntfernen($f3b, $id3);
pruefe($w->anhaenge($f3b) === [], 'Anhang entfernen klappt auch, wenn die Archiv-Datei schon vernichtet ist');

// 4) Nummern werden nicht wiederverwendet
$n = fn(int $a) => (int)$pdo->query("SELECT nummer FROM kbs_wissen_artikel WHERE id = $a")->fetchColumn();
$x = $w->artikelAnlegen($kat, 'Nummer eins', 'Text', '');
$y = $w->artikelAnlegen($kat, 'Nummer zwei', 'Text', '');
$hoechste = $n($y);
$w->loeschen($y);
$z = $w->artikelAnlegen($kat, 'Nummer drei', 'Text', '');
pruefe($n($z) === $hoechste + 1, 'Nach dem Löschen des jüngsten Artikels bekommt der nächste eine neue Nummer');
$v = $w->artikelAnlegen($kat, 'Wird verworfen', 'Text', '');
$vn = $n($v);
$w->verwerfen($w->artikel($v)['offene_fassung']['id']);
pruefe($n($w->artikelAnlegen($kat, 'Danach', 'Text', '')) === $vn + 1, 'Auch nach dem Verwerfen eines ersten Entwurfs wird die Nummer nicht noch einmal vergeben');
