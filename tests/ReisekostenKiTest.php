<?php
// Reisekosten: Beleg mit KI auslesen (mit Attrappe statt echtem Modell); gespeichert wird dabei nichts
declare(strict_types=1);
$pdo = Db::get();
[$org] = testOrg($pdo, 'rkki', 'euer');
$attrappe = fn(string $antwort) => new class($antwort) implements KiModell {
    public array $anfrage = [];
    public function __construct(private string $antwort) {}
    public function nachricht(array $anfrage): array
    {
        $this->anfrage = $anfrage;
        return ['content' => [['type' => 'text', 'text' => $this->antwort]]];
    }
};
$claude = 'anthropic:claude-test';
$lesen = fn(string $antwort, bool $klein = false, string $name = 'beleg.txt', ?string $modell = null)
    => ReiseKi::auslesen($pdo, $org, "Ticket 89,90 EUR", $name, $klein, $attrappe($antwort), $modell ?? $claude);
$json = '{"datum":"2026-03-02","betrag":89.9,"waehrung":"EUR","steuer_7":0,"steuer_19":89.9,"aussteller":"Deutsche Bahn","art":"bahn"}';
$x = $lesen("Hier:\n$json");
pruefe($x === ['datum' => '2026-03-02', 'betrag' => '89,90', 'waehrung' => 'EUR', 'steuer' => [19 => '89,90'], 'aussteller' => 'Deutsche Bahn', 'art' => 'bahn'], 'Felder gefüllt');
pruefe($lesen(str_replace('"bahn"', '"km_pkw"', $json))['art'] === '' && $lesen(str_replace('"bahn"', '"quatsch"', $json))['art'] === '', 'Unbekannte oder berechnete Art bleibt leer');
$f = $lesen(str_replace('"EUR"', '"CHF"', $json));
pruefe($f['waehrung'] === 'CHF' && $f['steuer'] === [] && $f['betrag'] === '89,90', 'Fremdwährung ohne Vorsteuer');
pruefe($lesen($json, true)['steuer'] === [], 'Kleinunternehmer ohne Vorsteuer');
pruefe($lesen(str_replace('2026-03-02', '31.02.2026', $json))['datum'] === '', 'Ungültiges Datum bleibt leer');
pruefe($lesen(str_replace('"steuer_19":89.9', '"steuer_19":500', $json))['steuer'] === [], 'Steueranteile über dem Betrag werden verworfen');
erwarteFehler(fn() => $lesen('keine Ahnung'), 'nicht lesen', 'Unbrauchbare Antwort');
erwarteFehler(fn() => $lesen($json, false, 'foto.jpg', 'mistral:mistral-large'), 'Claude-Modell', 'Foto braucht ein Claude-Modell');
erwarteFehler(fn() => $lesen($json, false, 'makro.exe'), 'Dateiformat', 'Falsches Format');
erwarteFehler(fn() => ReiseKi::auslesen($pdo, $org, 'x', 'beleg.txt', false), 'KI', 'Ohne eingerichtetes Modell');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_reise_belege WHERE org_id = $org")->fetchColumn() === 0, 'Nichts gespeichert');
