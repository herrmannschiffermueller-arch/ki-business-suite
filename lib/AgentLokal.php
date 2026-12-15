<?php
declare(strict_types=1);

/**
 * Lokaler Modus des KI-Assistenten: beantwortet Fragen ohne KI-Modell – nichts verlässt den Server.
 * Aus der Frage werden Stichwörter gewonnen; je nach Stichwort zeigt er Übersichten (Rechnungen, Vertrieb, FIBU,
 * Projekte), durchsucht die Daten der Organisation (Suche), die eingebaute Hilfe (SuiteHilfe) sowie AGB und AVV (Rechtstexte).
 * Nutzt dieselben lesenden Werkzeuge wie der Agent mit KI-Modell (Agent::ausfuehren); schreibt nichts.
 */
final class AgentLokal
{
    /** Häufige Wörter ohne Suchwert (klein geschrieben). */
    private const FUELLWOERTER = ['der', 'die', 'das', 'den', 'dem', 'des', 'ein', 'eine', 'einen', 'einem', 'einer', 'eines', 'und', 'oder', 'aber',
        'ist', 'sind', 'war', 'waren', 'wird', 'werden', 'hat', 'haben', 'hatte', 'habe', 'gibt', 'gib', 'mir', 'mich', 'mein', 'meine', 'meinen',
        'meinem', 'meiner', 'uns', 'unser', 'unsere', 'unseren', 'wir', 'ich', 'du', 'sie', 'ihr', 'es', 'er', 'man', 'wie', 'was', 'wer', 'wen',
        'wem', 'wo', 'wann', 'warum', 'welche', 'welcher', 'welches', 'welchen', 'zum', 'zur', 'von', 'vom', 'mit', 'bei', 'für', 'fuer', 'auf',
        'aus', 'nach', 'über', 'ueber', 'unter', 'an', 'am', 'im', 'in', 'ins', 'zu', 'noch', 'schon', 'bitte', 'mal', 'alle', 'alles', 'gibt',
        'kann', 'können', 'koennen', 'soll', 'sollen', 'muss', 'zeige', 'zeig', 'such', 'suche', 'suchen', 'finde', 'finden', 'nicht', 'kein',
        'keine', 'auch', 'nur', 'so', 'sehr', 'viel', 'viele', 'hoch', 'steht', 'stehen', 'läuft', 'laeuft', 'diesem', 'dieses', 'diese', 'dieser',
        'offen', 'offene', 'offenen', 'stand', 'jahr', 'heute', 'aktuell', 'aktuelle', 'aktuellen', 'gerade', 'etwas', 'info', 'infos', 'informationen', 'wissen', 'denn', 'dann'];

    /** Themen mit Übersicht: Name => [Stichwort-Anfänge] */
    private const THEMEN = [
        'rechnungen' => ['rechnung', 'überfällig', 'ueberfaellig', 'unbezahlt', 'bezahlt', 'forderung', 'mahnung', 'offene posten'],
        'crm' => ['pipeline', 'vertrieb', 'verkaufschance', 'chance', 'crm', 'angebot', 'akquise', 'abschluss'],
        'fibu' => ['gewinn', 'umsatz', 'fibu', 'buchhaltung', 'einnahme', 'ausgabe', 'liquidität', 'liquiditaet', 'ergebnis', 'kontostand', 'guv', 'bilanz', 'eür', 'euer'],
        'projekte' => ['projekt', 'aufgabe', 'zeiterfassung', 'stunden'],
    ];

    /** Bedienungsfragen („Wie stelle ich …“, „Wo finde ich …“, „Hilfe“) – nicht „Wie steht …“ oder „Wie hoch ist …“. */
    private const HILFE = '/\b(?:(?:wie|wo)\s+(?:kann|könnte|stelle|lege|erstelle|mache|finde|richte|ändere|aendere|buche|lösche|loesche|lade|geht|funktioniert|bekomme|komme|wechsle|sehe)'
        . '|hilfe|anleitung|wie\s+funktioniert|was\s+ist\s+(?:der|die|das)\s+webagent)\b/u';

    private const BEREICHE = ['kontakte' => 'Kontakte', 'verkaufschancen' => 'Verkaufschancen', 'crm_verlauf' => 'CRM-Verlauf', 'projekte' => 'Projekte',
        'meilensteine' => 'Meilensteine', 'risiken' => 'Projektrisiken', 'aufgaben' => 'Aufgaben', 'rechnungen' => 'Rechnungen', 'buchungen_euer' => 'Buchungen', 'buchungen_doppik' => 'Buchungen'];

    public function __construct(private Agent $agent)
    {
    }

    /** Stichwörter einer Frage (ohne Füllwörter, mindestens drei Zeichen, höchstens vier). */
    public static function stichwoerter(string $frage): array
    {
        $woerter = preg_split('/[^\p{L}\p{N}@._&-]+/u', $frage) ?: [];
        $raus = [];
        foreach ($woerter as $w) {
            $w = trim($w, '.-_');
            $klein = mb_strtolower($w);
            if (mb_strlen($w) < 3 || in_array($klein, self::FUELLWOERTER, true) || isset($raus[$klein])) {
                continue;
            }
            $raus[$klein] = $w;
        }
        return array_slice(array_values($raus), 0, 4);
    }

    /** Welche Übersichten passen zur Frage? */
    public static function themen(string $frage): array
    {
        $f = mb_strtolower($frage);
        $treffer = [];
        foreach (self::THEMEN as $thema => $anfaenge) {
            foreach ($anfaenge as $a) {
                if (str_contains($f, $a)) {
                    $treffer[] = $thema;
                    break;
                }
            }
        }
        return $treffer;
    }

    /** @return array{antwort:string, werkzeuge:list<string>} */
    public function antworten(string $frage): array
    {
        $teile = [];
        $werkzeuge = [];
        $f = mb_strtolower(' ' . $frage . ' ');
        $themen = array_values(array_filter(self::themen($frage), fn($t) => $this->agent->appAn($t)));
        $istHilfe = preg_match(self::HILFE, $f) === 1;

        // Fragen zu AGB oder AVV beantworten die Vertragstexte selbst, nicht die Daten der Organisation.
        if (Rechtstexte::istFrage($frage)) {
            return ['antwort' => self::rechtstexte($frage), 'werkzeuge' => ['AGB und AVV']];
        }

        // Controlling-Auswertungen rechnet der lokale Modus nicht nach, er verweist auf die Seiten.
        if (!$istHilfe && preg_match('/controlling|soll.?ist|umsatzziel|nachkalkulation|endkostenprognose|liquiditätsvorschau|deckungsbeitrag/u', $f) === 1
            && ($bereiche = Agent::controllingBereiche($this->agent->org())) !== []) {
            return ['antwort' => 'Diese Auswertung steht in der Seitenleiste unter **Controlling**: ' . implode(', ', array_map(fn($b) => ControllingBericht::BEREICHE[$b][1], $bereiche))
                . '. Dort gibt es je Bereich auch den Bericht als PDF.', 'werkzeuge' => []];
        }

        // Bedienungsfragen („Wie stelle ich eine Rechnung?“) gehen an die Hilfe, nicht an die Zahlen.
        if ($istHilfe) {
            $hilfe = SuiteHilfe::suchen($frage, $this->agent->hilfeOhne());
            if ($hilfe !== []) {
                $werkzeuge[] = 'Hilfe zur Suite';
                foreach (array_slice($hilfe, 0, 2) as $h) {
                    $teile[] = '**' . $h['thema'] . '**' . "\n" . $h['text'];
                }
            }
        } else {
            foreach ($themen as $thema) {
                $teil = match ($thema) {
                    'rechnungen' => $this->rechnungen($f),
                    'crm' => $this->crm(),
                    'fibu' => $this->fibu(),
                    'projekte' => $this->projekte(),
                };
                if ($teil !== '') {
                    $teile[] = $teil;
                    $werkzeuge[] = Agent::WERKZEUG_NAMEN[['rechnungen' => 'rechnungen_liste', 'crm' => 'crm_uebersicht', 'fibu' => 'fibu_kennzahlen', 'projekte' => 'projekte_uebersicht'][$thema]];
                }
            }
        }

        // Volltextsuche nach den übrigen Stichwörtern (Wörter, die nur ein Thema benennen, zählen nicht)
        $begriffe = array_values(array_filter(self::stichwoerter($frage), fn($w) => self::themen($w) === [] || !in_array(self::themen($w)[0], $themen, true)));
        if (!$istHilfe && $begriffe !== []) {
            $werkzeuge[] = 'Suche';
            if (Apps::an($this->agent->org(), 'wissen')) {
                $werkzeuge[] = 'Wissen';
            }
            $treffer = $this->suchen($begriffe);
            if ($treffer !== '') {
                $teile[] = $treffer;
            } elseif ($themen === [] && ($recht = array_values(array_filter(Rechtstexte::suchen($frage, 1), fn($t) => $t['punkte'] >= Rechtstexte::DEUTLICH))) !== []) {
                // nichts in den Daten, aber ein deutlicher Treffer in AGB oder AVV (z. B. „Wie lange ist die Kündigungsfrist?“)
                $werkzeuge[] = 'AGB und AVV';
                $teile[] = self::rechtstexteListe($recht);
            } elseif ($themen === []) {
                $teile[] = 'In den Daten von „' . $this->agent->org()['name'] . '“ habe ich zu „' . implode('“, „', $begriffe) . '“ nichts gefunden.';
            }
        }

        if ($teile === []) {
            $hilfe = SuiteHilfe::suchen($frage, $this->agent->hilfeOhne());
            if (!$istHilfe && $hilfe !== [] && self::stichwoerter($frage) !== []) {
                $werkzeuge[] = 'Hilfe zur Suite';
                $teile[] = '**' . $hilfe[0]['thema'] . '**' . "\n" . $hilfe[0]['text'];
            } else {
                $teile[] = 'Dazu habe ich nichts gefunden. Im lokalen Modus suche ich nach Stichwörtern – zum Beispiel nach einem Namen, einer Firma, '
                    . 'einer Rechnungsnummer oder nach „offene Rechnungen“, „Pipeline“, „Gewinn“ oder „Projekte“.';
            }
        }
        return ['antwort' => implode("\n\n", $teile), 'werkzeuge' => array_values(array_unique($werkzeuge))];
    }

    /** Antwort auf eine Frage zu AGB oder AVV: passende Paragraphen im Wortlaut, ohne Suchwort das Inhaltsverzeichnis. */
    public static function rechtstexte(string $frage): string
    {
        $treffer = Rechtstexte::suchen($frage, 2);
        if ($treffer !== []) {
            return self::rechtstexteListe($treffer);
        }
        $teile = [];
        foreach (Rechtstexte::dokumente($frage) as $dok) {
            $teile[] = '**' . Rechtstexte::fundort($dok) . '**' . "

" . implode("
", array_map(fn($t) => '- ' . $t, Rechtstexte::inhalt($dok)));
        }
        $teile[] = 'Frag gezielt nach einem Thema, z. B. „Kündigung in den AGB“, „Haftung“ oder „Unterauftragsverarbeiter in der AVV“ – dann zeige ich den Wortlaut. '
            . 'Die PDFs sind bei der Registrierung und unter Einstellungen → Apps & Kosten verlinkt.';
        return implode("

", $teile);
    }

    /** Paragraphen im Wortlaut mit Quelle. */
    private static function rechtstexteListe(array $treffer): string
    {
        $teile = array_map(fn($t) => '**' . $t['dokument'] . ' – ' . $t['paragraph'] . '**' . "
" . $t['text'], $treffer);
        $dateien = array_values(array_unique(array_column($treffer, 'datei')));
        $teile[] = 'Quelle: ' . implode(' und ', $dateien) . ' (verlinkt bei der Registrierung und unter Einstellungen → Apps & Kosten). Verbindlich ist der Wortlaut des Dokuments.';
        return implode("

", $teile);
    }

    private function werkzeug(string $name, array $eingabe): array
    {
        return json_decode($this->agent->ausfuehren($name, $eingabe), true) ?: [];
    }

    private function rechnungen(string $frage): string
    {
        $status = str_contains($frage, 'überfällig') || str_contains($frage, 'ueberfaellig') ? 'ueberfaellig'
            : (str_contains($frage, 'bezahlt') && !str_contains($frage, 'unbezahlt') && !str_contains($frage, 'nicht bezahlt') ? 'bezahlt' : 'offen');
        $d = $this->werkzeug('rechnungen_liste', ['status' => $status]);
        $kz = $d['kennzahlen'] ?? [];
        $kopf = '**Rechnungen** – offen: ' . ($kz['offen'] ?? '–') . ', davon überfällig: ' . ($kz['ueberfaellig'] ?? '–')
            . ', Umsatz netto in diesem Jahr: ' . ($kz['umsatz_netto_dieses_jahr'] ?? '–') . '.';
        $liste = array_slice($d['rechnungen'] ?? [], 0, 10);
        if ($liste === []) {
            return $kopf . "\n" . ['ueberfaellig' => 'Keine überfälligen Rechnungen.', 'bezahlt' => 'Keine bezahlten Rechnungen.', 'offen' => 'Keine offenen Rechnungen.'][$status];
        }
        $titel = ['ueberfaellig' => 'Überfällig', 'bezahlt' => 'Bezahlt', 'offen' => 'Offen'][$status];
        return $kopf . "\n\n" . $titel . ':' . "\n\n" . implode("\n", array_map(fn($r) => '- **' . $r['nummer'] . '** ' . $r['empfaenger'] . ' – ' . $r['brutto']
            . ($r['faellig'] !== '' ? ', fällig ' . $r['faellig'] : '') . ' (' . $r['status'] . ')', $liste));
    }

    private function crm(): string
    {
        $d = $this->werkzeug('crm_uebersicht', ['phase' => 'offen']);
        $phasen = array_values(array_filter($d['pipeline'] ?? [], fn($p) => $p['anzahl'] > 0 && !in_array($p['phase'], ['Gewonnen', 'Verloren'], true)));
        if ($phasen === []) {
            return '**Vertrieb** – keine offenen Verkaufschancen.';
        }
        $text = '**Vertrieb** – offene Verkaufschancen je Phase:' . "\n\n" . implode("\n", array_map(fn($p) => '- ' . $p['phase'] . ': ' . $p['anzahl'] . ' Chance(n), '
            . $p['summe'] . ' (gewichtet ' . $p['gewichtet'] . ')', $phasen));
        $schritte = array_slice(array_filter($d['chancen'] ?? [], fn($c) => trim((string)$c['naechster_schritt']) !== ''), 0, 5);
        if ($schritte !== []) {
            $text .= "\n\n" . 'Nächste Schritte:' . "\n\n" . implode("\n", array_map(fn($c) => '- ' . $c['titel'] . ($c['kontakt'] ? ' (' . $c['kontakt'] . ')' : '') . ': '
                . $c['naechster_schritt'] . ($c['faellig'] !== '' ? ' – ' . $c['faellig'] : ''), $schritte));
        }
        return $text;
    }

    private function fibu(): string
    {
        $d = $this->werkzeug('fibu_kennzahlen', ['jahr' => (int)date('Y')]);
        if (isset($d['hinweis'])) {
            return '**FIBU** – ' . $d['hinweis'];
        }
        if (($d['art'] ?? '') === 'EÜR') {
            return '**FIBU ' . $d['jahr'] . ' (EÜR)**' . "\n\n" . implode("\n", [
                '- Einnahmen netto: ' . $d['einnahmen_netto'], '- Ausgaben netto: ' . $d['ausgaben_netto'], '- Gewinn: **' . $d['gewinn'] . '**',
                '- Umsatzsteuer-Zahllast: ' . $d['umsatzsteuer_zahllast'],
                ...array_map(fn($k) => '- Kontostand ' . array_key_first($k) . ': ' . reset($k), $d['kontostaende'] ?? []),
            ]);
        }
        return '**FIBU ' . $d['jahr'] . ' (doppelte Buchführung)**' . "\n\n" . implode("\n", [
            '- Erträge: ' . $d['ertraege'], '- Aufwendungen: ' . $d['aufwendungen'], '- Ergebnis: **' . $d['ergebnis'] . '**',
            '- Bilanzsumme: ' . $d['bilanzsumme_aktiva'], '- Liquide Mittel: ' . $d['liquide_mittel'], '- Umsatzsteuer-Zahllast: ' . $d['umsatzsteuer_zahllast'],
        ]);
    }

    private function projekte(): string
    {
        $d = array_slice($this->werkzeug('projekte_uebersicht', ['nur_laufende' => true]), 0, 10);
        if ($d === []) {
            return '**Projekte** – keine laufenden Projekte.';
        }
        return '**Laufende Projekte**' . "\n\n" . implode("\n", array_map(fn($p) => '- **' . $p['name'] . '** (' . $p['kunde'] . ', ' . $p['status'] . '): '
            . $p['aufgaben_erledigt'] . ' Aufgaben erledigt, ' . str_replace('.', ',', (string)$p['stunden']) . ' Std. erfasst'
            . ($p['offene_aufgaben'] !== [] ? '; offen u. a. „' . $p['offene_aufgaben'][0]['titel'] . '“' . ($p['offene_aufgaben'][0]['faellig'] !== '' ? ' (fällig ' . $p['offene_aufgaben'][0]['faellig'] . ')' : '') : ''), $d));
    }

    /** Volltextsuche je Stichwort, Treffer je Bereich zusammengeführt. */
    private function suchen(array $begriffe): string
    {
        $alle = [];
        foreach ($begriffe as $b) {
            $treffer = $this->werkzeug('organisation_durchsuchen', ['begriff' => $b]);
            if (isset($treffer['hinweis'])) {
                continue;
            }
            foreach ($treffer as $bereich => $liste) {
                foreach ($liste as $z) {
                    $alle[$bereich][json_encode($z)] = $z;
                }
            }
        }
        $wissen = implode("\n\n", array_filter([$this->wissen($begriffe), $this->notizen($begriffe), $this->todos($begriffe)]));
        if ($alle === []) {
            return $wissen;
        }
        $euro = fn($w) => Geld::format(Geld::ausDb($w), true);
        $teile = ['Gefunden zu „' . implode('“, „', $begriffe) . '“:'];
        foreach (self::BEREICHE as $bereich => $titel) {
            if (empty($alle[$bereich])) {
                continue;
            }
            $zeilen = array_map(fn($z) => '- ' . match ($bereich) {
                'kontakte' => '**' . (trim((string)$z['firmenname']) !== '' && $z['typ'] === 'firma' ? $z['firmenname'] : $z['person']) . '**'
                    . self::dazu([$z['typ'] === 'person' ? $z['firmenname'] : '', $z['position'], $z['ort'], $z['email'], $z['telefon']]),
                'verkaufschancen' => '**' . $z['titel'] . '**' . self::dazu([Crm::PHASEN[$z['phase']][0] ?? $z['phase'], $euro($z['wert']),
                    $z['naechster_schritt'] ? 'nächster Schritt: ' . $z['naechster_schritt'] : '']),
                'crm_verlauf' => datumDe(substr((string)$z['zeitpunkt'], 0, 10)) . ' (' . $z['art'] . '): ' . kurz((string)$z['text'], 140),
                'projekte' => '**' . trim($z['kuerzel'] . ' ' . $z['name']) . '**' . self::dazu([Projekte::STATUS[$z['status']] ?? $z['status'],
                    Projekte::PHASEN[$z['phase']] ?? '', 'Ampel ' . (Projekte::AMPELN[$z['ampel']] ?? $z['ampel']), kurz((string)$z['beschreibung'], 100)]),
                'meilensteine' => '**' . $z['titel'] . '**' . self::dazu(['Projekt ' . $z['projekt'], 'geplant ' . datumDe($z['plan_datum']),
                    ProjektPlanung::MEILENSTEIN_STATUS[$z['status']] ?? $z['status']]),
                'risiken' => '**' . $z['titel'] . '**' . self::dazu(['Projekt ' . $z['projekt'], 'Score ' . $z['score'], ProjektPlanung::RISIKO_STATUS[$z['status']] ?? $z['status'],
                    $z['massnahme'] ? 'Maßnahme: ' . $z['massnahme'] : '']),
                'aufgaben' => '**' . $z['titel'] . '**' . self::dazu(['Projekt ' . $z['projekt'], $z['faellig_am'] ? 'fällig ' . datumDe($z['faellig_am']) : '']),
                'rechnungen' => '**' . ($z['nummer'] ?: 'Entwurf') . '** ' . $z['empfaenger'] . self::dazu([$euro($z['brutto']), Rechnungen::STATUS[$z['status']] ?? $z['status'], datumDe($z['datum'])]),
                default => datumDe((string)$z['datum']) . ' ' . $z['belegnummer'] . ': ' . $z['text'] . (isset($z['brutto']) ? ' (' . $euro($z['brutto']) . ')' : ''),
            }, array_values($alle[$bereich]));
            $teile[] = '**' . $titel . '**' . "\n\n" . implode("\n", array_slice($zeilen, 0, 8));
        }
        if ($wissen !== '') {
            $teile[] = $wissen;
        }
        return implode("\n\n", $teile);
    }

    /** Treffer aus der Wissensdatenbank (nur mit freigeschalteter App, nach den Rechten des Benutzers). */
    private function wissen(array $begriffe): string
    {
        if (!Apps::an($this->agent->org(), 'wissen')) {
            return '';
        }
        $alle = [];
        foreach ($begriffe as $b) {
            try {
                $treffer = $this->werkzeug('wissen_suchen', ['begriff' => $b, 'kategorie' => '']);
            } catch (EingabeFehler) {
                continue;
            }
            foreach ($treffer as $t) {
                $alle[$t['nummer']] ??= $t;
            }
        }
        if ($alle === []) {
            return '';
        }
        return '**Wissensdatenbank**' . "\n\n" . implode("\n", array_map(fn($t) => '- [' . $t['nummer'] . ' ' . $t['titel'] . '](' . $t['url'] . ')'
            . self::dazu([$t['kategorie'], kurz((string)$t['auszug'], 140)]), array_slice(array_values($alle), 0, 5)));
    }

    /** Treffer aus dem eigenen Notizblock (ohne die vom Benutzer ausgenommenen Notizen). */
    private function notizen(array $begriffe): string
    {
        $alle = [];
        foreach ($begriffe as $b) {
            $treffer = $this->werkzeug('notizen_suchen', ['begriff' => $b]);
            if (isset($treffer['hinweis'])) {
                continue;
            }
            foreach ($treffer as $t) {
                $alle[$t['url']] ??= $t;
            }
        }
        if ($alle === []) {
            return '';
        }
        return '**Deine Notizen**' . "\n\n" . implode("\n", array_map(fn($t) => '- [' . str_replace(['[', ']'], ['(', ')'], $t['titel']) . '](' . $t['url'] . ')'
            . self::dazu([kurz((string)$t['text'], 140)]), array_slice(array_values($alle), 0, 5)));
    }

    /** Treffer aus der eigenen To-Do-Liste. */
    private function todos(array $begriffe): string
    {
        $alle = [];
        foreach ($begriffe as $b) {
            $treffer = $this->werkzeug('todos_suchen', ['begriff' => $b]);
            if (isset($treffer['hinweis'])) {
                continue;
            }
            foreach ($treffer as $t) {
                $alle[$t['url']] ??= $t;
            }
        }
        if ($alle === []) {
            return '';
        }
        return '**Deine To-Do-Liste**' . "\n\n" . implode("\n", array_map(fn($t) => '- [' . str_replace(['[', ']'], ['(', ')'], $t['titel']) . '](' . $t['url'] . ')'
            . self::dazu([$t['faellig'] !== '' ? 'fällig ' . $t['faellig'] : '', $t['eisenhower']]), array_slice(array_values($alle), 0, 5)));
    }

    private static function dazu(array $angaben): string
    {
        $angaben = array_filter(array_map(fn($a) => trim((string)$a), $angaben), fn($a) => $a !== '');
        return $angaben === [] ? '' : ' – ' . implode(', ', $angaben);
    }
}
