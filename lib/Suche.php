<?php
declare(strict_types=1);

/**
 * Volltextsuche des KI-Assistenten in den Daten EINER Organisation: Kontakte, Verkaufschancen, CRM-Verlauf,
 * Projekte, Aufgaben, Rechnungen (samt Positionen) und Buchungstexte. Jede Abfrage filtert nach org_id.
 * Die Texte sind verschlüsselt (Tresor): SQL lädt die Zeilen der Organisation, gesucht wird in PHP.
 */
final class Suche
{
    private const JE_BEREICH = 10;

    /** $apps: freigeschaltete Apps (Apps::freigeschaltet); null = alle. Bereiche abgeschalteter Apps werden nicht durchsucht. */
    public function __construct(private PDO $pdo, private int $orgId, private ?array $apps = null)
    {
    }

    private function an(string ...$apps): bool
    {
        return $this->apps === null || array_intersect($apps, $this->apps) !== [];
    }

    private function zeilen(string $sql): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$this->orgId]);
        return $stmt->fetchAll();
    }

    private static function kurz(?string $text, int $max = 300): string
    {
        return mb_substr((string)$text, 0, $max);
    }

    /** @return array<string, list<array>> Treffer je Bereich (leere Bereiche entfallen). */
    public function suchen(string $begriff): array
    {
        $begriff = trim($begriff);
        if (mb_strlen($begriff) < 2) {
            throw new EingabeFehler('Bitte mindestens zwei Zeichen als Suchbegriff angeben.');
        }
        $treffer = [];
        $sammeln = function (string $bereich, array $zeilen, callable $texte, callable $ausgabe) use ($begriff, &$treffer): void {
            $gefunden = [];
            foreach ($zeilen as $z) {
                if (Tresor::passt($begriff, ...array_map('strval', $texte($z)))) {
                    $gefunden[] = $ausgabe($z);
                    if (count($gefunden) >= self::JE_BEREICH) {
                        break;
                    }
                }
            }
            if ($gefunden !== []) {
                $treffer[$bereich] = $gefunden;
            }
        };

        if ($this->an('kontakte')) {
            $kontakte = Tresor::sortieren($this->zeilen('SELECT * FROM kbs_kontakte WHERE org_id = ?'), fn($k) => $k['nachname'] . ' ' . $k['firmenname']);
            $sammeln('kontakte', $kontakte,
                fn($k) => [$k['vorname'], $k['nachname'], $k['firmenname'], $k['position'], $k['email'], $k['telefon'], $k['mobil'], $k['strasse'], $k['plz'], $k['ort'],
                    trim($k['vorname'] . ' ' . $k['nachname'])],
                fn($k) => ['id' => (int)$k['id'], 'typ' => $k['typ'], 'person' => trim($k['vorname'] . ' ' . $k['nachname']), 'firmenname' => $k['firmenname'],
                    'position' => $k['position'], 'email' => $k['email'], 'telefon' => $k['telefon'], 'ort' => $k['ort']]);
        }

        if ($this->an('crm')) {
            $sammeln('verkaufschancen', $this->zeilen('SELECT * FROM kbs_crm_chancen WHERE org_id = ? ORDER BY id DESC'),
                fn($c) => [$c['titel'], $c['naechster_schritt'], $c['notiz']],
                fn($c) => ['id' => (int)$c['id'], 'titel' => $c['titel'], 'phase' => $c['phase'], 'wert' => $c['wert'],
                    'naechster_schritt' => $c['naechster_schritt'], 'naechster_schritt_am' => $c['naechster_schritt_am']]);
        }

        // Der Verlauf (Notizen, Anrufe …) erscheint bei Kontakten und im CRM.
        if ($this->an('kontakte', 'crm')) {
            $sammeln('crm_verlauf', $this->zeilen('SELECT * FROM kbs_crm_aktivitaeten WHERE org_id = ? ORDER BY zeitpunkt DESC'),
                fn($a) => [$a['text']],
                fn($a) => ['id' => (int)$a['id'], 'art' => $a['art'], 'zeitpunkt' => $a['zeitpunkt'], 'kontakt_id' => $a['kontakt_id'],
                    'chance_id' => $a['chance_id'], 'text' => self::kurz($a['text'])]);
        }

        if ($this->an('projekte')) {
            $sammeln('projekte', $this->zeilen('SELECT * FROM kbs_projekte WHERE org_id = ? ORDER BY id DESC'),
                fn($p) => [$p['kuerzel'], $p['name'], $p['beschreibung'], $p['foerdergeber']],
                fn($p) => ['id' => (int)$p['id'], 'kuerzel' => $p['kuerzel'], 'name' => $p['name'], 'status' => $p['status'], 'phase' => $p['phase'],
                    'ampel' => $p['ampel_gesamt'], 'start' => $p['start'], 'ende' => $p['ende'], 'beschreibung' => self::kurz($p['beschreibung'])]);

            $sammeln('meilensteine', $this->zeilen('SELECT m.*, p.name AS projekt FROM kbs_ppm_meilensteine m JOIN kbs_projekte p ON p.id = m.projekt_id AND p.org_id = m.org_id
                    WHERE m.org_id = ? ORDER BY m.plan_datum'),
                fn($m) => [$m['titel']],
                fn($m) => ['id' => (int)$m['id'], 'projekt_id' => (int)$m['projekt_id'], 'titel' => $m['titel'], 'plan_datum' => $m['plan_datum'], 'status' => $m['status'], 'projekt' => $m['projekt']]);

            $sammeln('risiken', $this->zeilen('SELECT r.*, p.name AS projekt FROM kbs_ppm_risiken r JOIN kbs_projekte p ON p.id = r.projekt_id AND p.org_id = r.org_id
                    WHERE r.org_id = ? ORDER BY r.id DESC'),
                fn($r) => [$r['titel'], $r['massnahme']],
                fn($r) => ['id' => (int)$r['id'], 'projekt_id' => (int)$r['projekt_id'], 'titel' => $r['titel'], 'score' => (int)$r['wahrscheinlichkeit'] * (int)$r['auswirkung'],
                    'status' => $r['status'], 'massnahme' => self::kurz($r['massnahme']), 'projekt' => $r['projekt']]);

            $sammeln('aufgaben', $this->zeilen('SELECT a.*, p.name AS projekt FROM kbs_aufgaben a JOIN kbs_projekte p ON p.id = a.projekt_id AND p.org_id = a.org_id
                    WHERE a.org_id = ? ORDER BY a.id DESC'),
                fn($a) => [$a['titel'], $a['beschreibung']],
                fn($a) => ['id' => (int)$a['id'], 'titel' => $a['titel'], 'status' => $a['status'], 'faellig_am' => $a['faellig_am'], 'projekt' => $a['projekt']]);
        }

        if ($this->an('rechnungen')) {
            $rechnungen = $this->zeilen('SELECT * FROM kbs_rechnungen WHERE org_id = ? ORDER BY datum DESC, id DESC');
            $positionen = [];
            foreach ($this->zeilen('SELECT rp.rechnung_id, rp.`text` FROM kbs_rechnung_positionen rp JOIN kbs_rechnungen r ON r.id = rp.rechnung_id WHERE r.org_id = ?') as $rp) {
                $positionen[(int)$rp['rechnung_id']][] = $rp['text'];
        }
        $sammeln('rechnungen', $rechnungen,
            fn($r) => [$r['nummer'], $r['empfaenger'], $r['betreff'], $r['einleitung'], $r['schluss'], ...($positionen[(int)$r['id']] ?? [])],
            fn($r) => ['id' => (int)$r['id'], 'nummer' => $r['nummer'], 'status' => $r['status'], 'datum' => $r['datum'], 'brutto' => $r['brutto'],
                'betreff' => $r['betreff'], 'empfaenger' => strtok((string)$r['empfaenger'], "\n") ?: '']);
        }

        if ($this->an('fibu')) {
            $sammeln('buchungen_euer', $this->zeilen('SELECT belegnummer, datum, typ, `text`, brutto FROM kbs_euer_buchungen WHERE org_id = ? ORDER BY datum DESC, id DESC'),
                fn($b) => [$b['belegnummer'], $b['text']],
                fn($b) => $b);

            $sammeln('buchungen_doppik', $this->zeilen('SELECT belegnummer, datum, `text` FROM kbs_dp_buchungen WHERE org_id = ? ORDER BY datum DESC, id DESC'),
                fn($b) => [$b['belegnummer'], $b['text']],
                fn($b) => $b);
        }

        return $treffer;
    }
}
