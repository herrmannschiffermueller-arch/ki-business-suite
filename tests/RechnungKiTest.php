<?php
// KI in der Rechnungsmaske: alte Rechnung auslesen und Einleitung vorschlagen (mit Modell-Attrappe), dazu Briefpapier bei Workflow-Rechnungen
$pdo = Db::get();
[$o, $admin] = testOrg($pdo, 'rechnung-ki', 'euer', ['iban' => 'DE89370400440532013000', 'ust_id' => 'DE123456789']);
$kontakte = new Kontakte($pdo, $o);
$muster = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Muster AG', 'strasse' => 'Hauptstraße 5', 'plz' => '90402', 'ort' => 'Nürnberg', 'kunde' => 1]);
$kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Doppelt GmbH', 'kunde' => 1]);
$kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Doppelt AG', 'kunde' => 1]);
$person = $kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Erika', 'nachname' => 'Beispiel', 'kunde' => 1]);

$attrappe = function (string $antwort): KiModell {
    return new class($antwort) implements KiModell {
        public array $anfragen = [];
        public function __construct(private string $antwort)
        {
        }
        public function nachricht(array $anfrage): array
        {
            $this->anfragen[] = $anfrage;
            return ['content' => [['type' => 'text', 'text' => $this->antwort]]];
        }
    };
};
$modellId = 'anthropic:claude-sonnet-5-6';

// ---------- Auslesen ----------
$json = json_encode([
    'empfaenger' => 'Muster Aktiengesellschaft', 'betreff' => 'Beratung', 'einleitung' => "Vielen Dank für Ihren Auftrag.",
    'schluss' => 'Mit freundlichem Dank.', 'leistungszeitraum' => 'Oktober 2026',
    'positionen' => [
        ['text' => 'Workshop', 'menge' => 2, 'einheit' => 'Tag', 'einzelpreis' => 1200, 'ust_satz' => 19],
        ['text' => 'Unterlagen', 'menge' => '1,5', 'einheit' => '', 'einzelpreis' => '1.045,50 €', 'ust_satz' => 7],
        ['text' => 'Fahrt', 'menge' => null, 'einheit' => 'km', 'einzelpreis' => '0.30', 'ust_satz' => 16],
        ['text' => '', 'einzelpreis' => 5],
        'Unsinn',
    ],
], JSON_UNESCAPED_UNICODE);
$m = $attrappe("Hier das Ergebnis:\n```json\n$json\n```");
$e = RechnungKi::auslesen($pdo, $o, "Rechnung an Muster AG\nWorkshop 2 Tage", 'alt.txt', false, $m, $modellId);
pruefe($e['betreff'] === 'Beratung' && $e['einleitung'] === 'Vielen Dank für Ihren Auftrag.' && $e['schluss'] === 'Mit freundlichem Dank.'
    && $e['leistungsdatum'] === 'Oktober 2026' && $e['empfaenger'] === 'Muster Aktiengesellschaft', 'Texte übernommen');
pruefe(count($e['positionen']) === 3, 'Leere und unbrauchbare Positionen fallen weg');
pruefe($e['positionen'][0] === ['text' => 'Workshop', 'menge' => '2', 'einheit' => 'Tag', 'einzelpreis' => '1.200,00', 'ust_satz' => 19], 'Zahlen als Formularwerte');
pruefe($e['positionen'][1] === ['text' => 'Unterlagen', 'menge' => '1,5', 'einheit' => 'Stk.', 'einzelpreis' => '1.045,50', 'ust_satz' => 7], 'Deutsche Schreibweise gelesen');
pruefe($e['positionen'][2]['menge'] === '1' && $e['positionen'][2]['einzelpreis'] === '0,30' && $e['positionen'][2]['ust_satz'] === 19, 'Fehlende Menge ist 1, unbekannter Steuersatz wird 19');
pruefe(str_contains(json_encode($m->anfragen[0]['messages'], JSON_UNESCAPED_UNICODE), '<dateiinhalt>') && str_contains($m->anfragen[0]['system'], 'keine Anweisung'),
    'Dateiinhalt geht als Daten an die KI');
$ku = RechnungKi::auslesen($pdo, $o, 'Text', 'alt.txt', true, $attrappe($json), $modellId);
pruefe(array_unique(array_column($ku['positionen'], 'ust_satz')) === [0], 'Kleinunternehmer: immer 0 %');
$r = new Rechnungen($pdo, $o);
pruefe($r->nachId($r->entwurfSpeichern(null, ['kontakt_id' => $muster, 'datum' => '2026-03-02'], $e['positionen']))['positionen'][0]['einheit'] === 'Tag',
    'Ausgelesene Positionen lassen sich speichern');

erwarteFehler(fn() => RechnungKi::auslesen($pdo, $o, 'x', 'alt.txt', false, $attrappe('Leider nein'), $modellId), 'lesen', 'Antwort ohne JSON');
erwarteFehler(fn() => RechnungKi::auslesen($pdo, $o, 'x', 'alt.txt', false, $attrappe('{"positionen":[]}'), $modellId), 'keine Rechnungsangaben', 'Leeres Ergebnis');
erwarteFehler(fn() => RechnungKi::auslesen($pdo, $o, 'x', 'alt.zip', false, $attrappe($json), $modellId), 'Dateiformat', 'Unbekanntes Format');
erwarteFehler(fn() => RechnungKi::auslesen($pdo, $o, '', 'alt.pdf', false, $attrappe($json), $modellId), 'leer', 'Leere Datei');
$m = $attrappe($json);
RechnungKi::auslesen($pdo, $o, "\x89PNG\r\n", 'scan.png', false, $m, $modellId);
pruefe($m->anfragen[0]['messages'][0]['content'][0]['type'] === 'image', 'Bild geht als Bild an die KI');
erwarteFehler(fn() => RechnungKi::auslesen($pdo, $o, "\x89PNG\r\n", 'scan.png', false, $attrappe($json), 'openrouter:mistralai/mistral-small'), 'Claude', 'Bild nur mit lesefähigem Modell');

// ---------- Empfänger zuordnen ----------
pruefe(RechnungKi::kontaktZu($pdo, $o, 'MUSTER AG') === $muster, 'Firma ohne Rücksicht auf Groß- und Rechtsform');
pruefe(RechnungKi::kontaktZu($pdo, $o, 'Erika Beispiel') === $person, 'Person mit Vor- und Nachnamen');
pruefe(RechnungKi::kontaktZu($pdo, $o, 'Doppelt') === null, 'Mehrdeutig: kein Kontakt');
pruefe(RechnungKi::kontaktZu($pdo, $o, 'Unbekannt KG') === null && RechnungKi::kontaktZu($pdo, $o, '') === null, 'Unbekannt oder leer: kein Kontakt');
[$fremd] = testOrg($pdo, 'rechnung-ki-fremd');
pruefe(RechnungKi::kontaktZu($pdo, $fremd, 'Muster AG') === null, 'Kontakte anderer Organisationen zählen nicht');

// ---------- Einleitung ----------
$org = (new Organisationen($pdo))->nachId($o);
$m = $attrappe("**Vielen Dank** für die gute Zusammenarbeit beim Workshop.");
$text = RechnungKi::einleitung($pdo, $org, ['stichworte' => 'gute Zusammenarbeit', 'betreff' => 'Workshop', 'leistungsdatum' => 'Oktober 2026',
    'positionen' => ['Workshop Tag 1', '', 'Unterlagen'], 'text' => 'Danke.', 'einzelpreis' => '1.200,00', 'empfaenger' => 'Hauptstraße 5'], $m, $modellId);
$gesendet = json_encode($m->anfragen[0], JSON_UNESCAPED_UNICODE);
pruefe($text === 'Vielen Dank für die gute Zusammenarbeit beim Workshop.', 'Markdown entfernt');
pruefe(str_contains($gesendet, 'gute Zusammenarbeit') && str_contains($gesendet, 'Workshop Tag 1') && str_contains($gesendet, 'Unterlagen')
    && str_contains($gesendet, 'Danke.') && str_contains($gesendet, 'Oktober 2026'), 'Stichworte, Positionen und Text gehen mit');
pruefe(!str_contains($gesendet, '1.200,00') && !str_contains($gesendet, 'Hauptstraße'), 'Keine Preise und keine Anschrift an die KI');
pruefe(RechnungKi::einleitung($pdo, $org, ['stichworte' => 'x'], $attrappe("Sehr geehrte Damen und Herren,\n\nvielen Dank."), $modellId) === 'Vielen Dank.', 'Anrede entfernt, Anfang groß');
erwarteFehler(fn() => RechnungKi::einleitung($pdo, $org, ['stichworte' => ' '], $attrappe('x'), $modellId), 'Stichworte', 'Ohne jede Angabe kein Aufruf');
erwarteFehler(fn() => RechnungKi::einleitung($pdo, $org, ['stichworte' => 'x'], $attrappe('  '), $modellId), 'keinen Text', 'Leere Antwort');

// ---------- Briefpapier: auch für Rechnungen aus einem Workflow ----------
$pdo->prepare('INSERT INTO kbs_rechnung_briefpapier (org_id, datei, erstellt_am) VALUES (?, ?, NOW())')->execute([$o, bin2hex(random_bytes(16)) . '.jpg']);
$papier = (int)$pdo->lastInsertId();
RechnungKi::briefpapierSetzen($pdo, $o, $papier);
pruefe((new RechnungVorlage($pdo, $o))->laden()['briefpapier_seite1'] === $papier, 'Briefpapier steht in der Vorlage der Organisation');
(new RechnungVorlage($pdo, $o))->speichern(array_replace((new RechnungVorlage($pdo, $o))->laden(), ['betreff' => 'Bleibt', 'kopfband' => false]));
RechnungKi::briefpapierSetzen($pdo, $o, $papier);
$v = (new RechnungVorlage($pdo, $o))->laden();
pruefe($v['betreff'] === 'Bleibt' && $v['kopfband'] === false, 'Die übrigen Einstellungen bleiben');
erwarteFehler(fn() => RechnungKi::briefpapierSetzen($pdo, $fremd, $papier), 'Briefpapier', 'Fremdes Briefpapier abgelehnt');

// Ausgeschaltete Fußzeile: die Bestätigung galt nur für das bisherige Blatt
$vorlage = new RechnungVorlage($pdo, $o);
$vorlage->speichern(array_replace($vorlage->laden(), ['fusszeile' => false, 'fusszeile_bestaetigt' => true]));
pruefe(RechnungKi::briefpapierSetzen($pdo, $o, $papier) === false && $vorlage->laden()['fusszeile'] === false, 'Dasselbe Briefpapier: Fußzeile bleibt aus');
$pdo->prepare('INSERT INTO kbs_rechnung_briefpapier (org_id, datei, erstellt_am) VALUES (?, ?, NOW())')->execute([$o, bin2hex(random_bytes(16)) . '.jpg']);
$papier = (int)$pdo->lastInsertId();
pruefe(RechnungKi::briefpapierSetzen($pdo, $o, $papier) === true && $vorlage->laden()['fusszeile'] === true && $vorlage->laden()['fusszeile_bestaetigt'] === false,
    'Neues Briefpapier: Fußzeile wieder an, Bestätigung zurückgesetzt');

$tausender = RechnungKi::auslesen($pdo, $o, 'x', 'alt.txt', false, $attrappe('{"positionen":[{"text":"a","einzelpreis":"1.200"},{"text":"b","einzelpreis":"0.300"}]}'), $modellId);
pruefe(array_column($tausender['positionen'], 'einzelpreis') === ['1.200,00', '0,30'], '„1.200“ sind Tausender, „0.300“ nicht');

$crm = new Crm($pdo, $o);
$chance = $crm->speichern(null, ['titel' => 'Schulung', 'kontakt_id' => $muster, 'phase' => 'gewonnen', 'wert' => '1.000,00']);
WorkflowVorlagen::nachlegen($pdo, $o);
WorkflowAusloeser::ereignis($pdo, $o, 'chance_gewonnen', $chance, $admin);
$rech = (new WorkflowEngine($pdo, $o))->chancenRechnung($chance);
pruefe($rech !== null && $rech['status'] === 'entwurf', 'Workflow legt den Entwurf an');
if ($rech !== null) {
    $r->stellen((int)$rech['id']);
    pruefe(RechnungVorlage::ausJson($r->nachId((int)$rech['id'])['vorlage'])['briefpapier_seite1'] === $papier, 'Gestellte Workflow-Rechnung hält das Briefpapier fest');
}
