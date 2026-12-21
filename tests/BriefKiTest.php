<?php
// KI-Entwurf für Geschäftsbriefe: Betreff und Text getrennt
$pdo = Db::get();
[$o] = testOrg($pdo, 'briefki');
$org = (new Organisationen($pdo))->nachId($o);
$modell = new class implements KiModell {
    public string $antwort = '';
    public array $anfrage = [];
    public function nachricht(array $anfrage): array
    {
        $this->anfrage = $anfrage;
        return ['content' => [['type' => 'text', 'text' => $this->antwort]], 'stop_reason' => 'end_turn'];
    }
};
$modell->antwort = "Betreff: Angebot Wartung\n\ngern bieten wir die Wartung an.\n\nMit freundlichen Grüßen\nKI";
$e = BriefKi::entwurf($pdo, $org, 'Wartung anbieten', 'Alt', '', $modell);
pruefe($e === ['betreff' => 'Angebot Wartung', 'text' => 'gern bieten wir die Wartung an.'], 'Betreff und Text getrennt, Gruß entfernt');
pruefe($modell->anfrage['tools'] === [] && str_contains($modell->anfrage['messages'][0]['content'][0]['text'], 'Wartung anbieten'), 'Stichworte gehen ans Modell, keine Werkzeuge');
$modell->antwort = 'nur der Text.';
pruefe(BriefKi::entwurf($pdo, $org, 'x', 'Bleibt', '', $modell) === ['betreff' => 'Bleibt', 'text' => 'nur der Text.'], 'Ohne Betreffzeile bleibt der Betreff');
erwarteFehler(fn() => BriefKi::entwurf($pdo, $org, ' ', '', '', $modell), 'Stichworte', 'Ohne Angaben kein Entwurf');
$modell->antwort = '';
erwarteFehler(fn() => BriefKi::entwurf($pdo, $org, 'x', '', '', $modell), 'keinen Text', 'Leere Antwort ist ein Fehler');
