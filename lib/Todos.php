<?php
declare(strict_types=1);

/**
 * To-Do-Liste (Werkzeuge): private Aufgaben je Benutzer mit Eisenhower, ALPEN-Tagesplan und Pomodoro. JEDE Abfrage
 * filtert nach Organisation UND Benutzer. Titel und Notiz sind verschlüsselt. Projektaufgaben, für die der Benutzer
 * zuständig ist, erscheinen mit ($projekte = App „Projekte“ für ihn an); ihre eigenen Angaben (wichtig, Dauer, Plan,
 * Pomodoros) stehen in einer Zusatzzeile mit aufgabe_id, Titel und Fälligkeit kommen immer aus dem Projekt.
 * Kennung einer Aufgabe nach außen: „e<id>“ (eigene) oder „p<aufgabe_id>“ (Projekt).
 */
final class Todos
{
    public const MAX_AUFGABEN = 2000;
    public const MAX_TITEL = 200;
    public const MAX_NOTIZ = 5000;
    public const PAPIERKORB_TAGE = 30;
    public const DRINGEND_TAGE = 2;
    public const PUFFER_PROZENT = 60;
    public const WIEDERHOLUNGEN = ['' => 'keine', 'taeglich' => 'täglich', 'woechentlich' => 'wöchentlich', 'monatlich' => 'monatlich', 'jaehrlich' => 'jährlich'];
    /** Eisenhower-Felder: [Überschrift, Erklärung] */
    public const QUADRANTEN = [1 => ['Sofort erledigen', 'wichtig und dringend'], 2 => ['Planen', 'wichtig, nicht dringend'],
        3 => ['Delegieren', 'dringend, nicht wichtig'], 4 => ['Verwerfen', 'weder wichtig noch dringend']];
    public const PHASEN = ['arbeit' => 'Arbeit', 'pause' => 'Kurze Pause', 'lang' => 'Lange Pause'];
    public const VORGABEN = ['arbeitsminuten' => 480, 'pomodoro' => 25, 'kurz' => 5, 'lang' => 15, 'takt' => 4];
    private const GIBT_ES_NICHT = 'Diese Aufgabe gibt es nicht (mehr).';

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId, private bool $projekte = false)
    {
    }

    // ---------- Lesen ----------

    /** Offene (oder mit $erledigte die erledigten) Aufgaben, Fällige zuerst. @return list<array> */
    public function liste(bool $erledigte = false): array
    {
        $liste = array_values(array_filter($this->alle(), static fn(array $a): bool => $a['erledigt'] === $erledigte));
        usort($liste, static fn(array $a, array $b): int => $erledigte
            ? [$b['erledigt_am'] ?? '', $b['ref']] <=> [$a['erledigt_am'] ?? '', $a['ref']]
            : [$a['faellig_am'] === null, $a['faellig_am'], !$a['wichtig'], $a['ref']] <=> [$b['faellig_am'] === null, $b['faellig_am'], !$b['wichtig'], $b['ref']]);
        return $liste;
    }

    /** @return array<int, list<array>> offene Aufgaben je Eisenhower-Feld 1–4 */
    public function matrix(): array
    {
        $felder = [1 => [], 2 => [], 3 => [], 4 => []];
        foreach ($this->liste() as $a) {
            $felder[$a['quadrant']][] = $a;
        }
        return $felder;
    }

    /**
     * ALPEN-Tagesplan: die für $datum geplanten Aufgaben, Unerledigtes von früher, die übrigen offenen und die
     * Pufferrechnung (60 % der Arbeitszeit verplanbar).
     */
    public function plan(string $datum): array
    {
        $plan = $frueher = $frei = [];
        foreach ($this->alle() as $a) {
            if ($a['geplant_am'] === $datum) {
                $plan[] = $a;
            } elseif (!$a['erledigt'] && $a['geplant_am'] !== null && $a['geplant_am'] < $datum) {
                $frueher[] = $a;
            } elseif (!$a['erledigt']) {
                $frei[] = $a;
            }
        }
        usort($plan, static fn(array $a, array $b): int => [$a['plan_pos'], $a['ref']] <=> [$b['plan_pos'], $b['ref']]);
        $verplant = array_sum(array_map(static fn(array $a): int => (int)$a['dauer_min'], $plan));
        $arbeit = $this->einstellungen()['arbeitsminuten'];
        return ['plan' => $plan, 'frueher' => $frueher, 'frei' => $frei, 'verplant' => $verplant, 'arbeit' => $arbeit,
            'grenze' => intdiv($arbeit * self::PUFFER_PROZENT, 100), 'ohne_dauer' => count(array_filter($plan, static fn(array $a): bool => $a['dauer_min'] === null)),
            'erledigt' => count(array_filter($plan, static fn(array $a): bool => $a['erledigt']))];
    }

    /** @throws EingabeFehler */
    public function laden(string $ref): array
    {
        [$art, $id] = self::teile($ref);
        if ($art === 'p') {
            $p = $this->projektAufgabe($id);
            $stmt = $this->pdo->prepare('SELECT * FROM kbs_todos WHERE org_id = ? AND benutzer_id = ? AND aufgabe_id = ?');
            $stmt->execute([$this->orgId, $this->benutzerId, $id]);
            return self::ausProjekt($p, $stmt->fetch(PDO::FETCH_ASSOC) ?: null);
        }
        return self::ausEigener($this->zeile($id));
    }

    /** Fällige und überfällige offene Aufgaben, ohne Entschlüsseln (läuft auf jeder Seite). */
    public function faelligAnzahl(bool $mitProjekten = true): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_todos WHERE org_id = ? AND benutzer_id = ? AND aufgabe_id IS NULL AND geloescht_am IS NULL AND erledigt_am IS NULL AND faellig_am <= ?');
        $stmt->execute([$this->orgId, $this->benutzerId, date('Y-m-d')]);
        $anzahl = (int)$stmt->fetchColumn();
        if ($mitProjekten && $this->projekte) {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_aufgaben WHERE org_id = ? AND zustaendig_id = ? AND status <> 'erledigt' AND faellig_am <= ?");
            $stmt->execute([$this->orgId, $this->benutzerId, date('Y-m-d')]);
            $anzahl += (int)$stmt->fetchColumn();
        }
        return $anzahl;
    }

    /** Für den KI-Assistenten: offene Aufgaben, deren Titel oder Notiz jedes Wort enthält, höchstens 30. */
    public function fuerAssistent(string $begriff = ''): array
    {
        $woerter = preg_split('/\s+/u', mb_strtolower(trim($begriff)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $treffer = array_filter($this->liste(), static function (array $a) use ($woerter): bool {
            $heuhaufen = mb_strtolower($a['titel'] . "\n" . $a['notiz']);
            return array_filter($woerter, static fn(string $w): bool => !str_contains($heuhaufen, $w)) === [];
        });
        return array_map(static fn(array $a): array => ['titel' => $a['titel'], 'notiz' => mb_substr($a['notiz'], 0, 1000), 'faellig' => datumDe($a['faellig_am']),
            'eisenhower' => self::QUADRANTEN[$a['quadrant']][0], 'dauer_minuten' => $a['dauer_min'], 'heute_geplant' => $a['geplant_am'] === date('Y-m-d'),
            'projekt' => $a['projekt'], 'url' => url('todos/index.php', ['id' => $a['ref']])], array_slice(array_values($treffer), 0, 30));
    }

    // ---------- Ändern ----------

    /** Neue eigene Aufgabe. @return string Kennung @throws EingabeFehler */
    public function anlegen(array $daten): string
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_todos WHERE org_id = ? AND benutzer_id = ? AND aufgabe_id IS NULL');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        if ((int)$stmt->fetchColumn() >= self::MAX_AUFGABEN) {
            throw new EingabeFehler('Du hast schon ' . self::MAX_AUFGABEN . ' Aufgaben (samt erledigten und Papierkorb). Bitte räume zuerst auf.');
        }
        $spalten = $this->eigeneFelder($daten + ['titel' => ''], null);
        $spalten += ['titel' => null, 'notiz' => Tresor::zu($this->orgId, '')];
        $spalten['org_id'] = $this->orgId;
        $spalten['benutzer_id'] = $this->benutzerId;
        $spalten['erstellt_am'] = $spalten['geaendert_am'] = date('Y-m-d H:i:s');
        $this->einfuegen($spalten);
        return 'e' . $this->pdo->lastInsertId();
    }

    /** Ändert die übergebenen Felder; bei Projektaufgaben nur „wichtig“ und „dauer_min“. @throws EingabeFehler */
    public function speichern(string $ref, array $daten): void
    {
        $a = $this->laden($ref);
        if ($a['projekt'] !== null) {
            $spalten = self::gemeinsameFelder($daten);
        } else {
            if ($a['geloescht_am'] !== null) {
                throw new EingabeFehler('Die Aufgabe liegt im Papierkorb. Stelle sie zuerst wieder her.');
            }
            $spalten = $this->eigeneFelder($daten, $a);
        }
        $this->setzen($ref, $spalten);
    }

    /** Verschiebt in ein Eisenhower-Feld. „dringend“ wird nur übersteuert, wenn es von der Fälligkeit abweicht. */
    public function quadrant(string $ref, int $q): void
    {
        if (!isset(self::QUADRANTEN[$q])) {
            throw new EingabeFehler('Unbekanntes Feld.');
        }
        $a = $this->laden($ref);
        $dringend = $q === 1 || $q === 3;
        $this->setzen($ref, ['wichtig' => $q <= 2 ? 1 : 0, 'dringend' => $dringend === self::dringendAutomatisch($a['faellig_am']) ? null : (int)$dringend]);
    }

    /** Abhaken oder wieder öffnen. Beim Abhaken einer wiederkehrenden Aufgabe entsteht genau einmal die nächste. */
    public function erledigen(string $ref, bool $erledigt = true): void
    {
        $a = $this->laden($ref);
        if ($a['projekt'] !== null) {
            (new Projekte($this->pdo, $this->orgId))->aufgabeStatus(self::teile($ref)[1], $erledigt ? 'erledigt' : 'offen');
            return;
        }
        if ($a['geloescht_am'] !== null) {
            throw new EingabeFehler(self::GIBT_ES_NICHT);
        }
        $id = self::teile($ref)[1];
        if (!$erledigt) {
            $this->setzen($ref, ['erledigt_am' => null]);
            return;
        }
        $z = $this->zeile($id);
        $stmt = $this->pdo->prepare("UPDATE kbs_todos SET erledigt_am = ?, wiederholung = '', geaendert_am = ? WHERE id = ? AND org_id = ? AND benutzer_id = ? AND erledigt_am IS NULL");
        $stmt->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $id, $this->orgId, $this->benutzerId]);
        if ($stmt->rowCount() === 1 && $z['wiederholung'] !== '' && $z['faellig_am'] !== null) {
            $this->einfuegen(['org_id' => $this->orgId, 'benutzer_id' => $this->benutzerId,
                'titel' => Tresor::zu($this->orgId, $a['titel']), 'notiz' => Tresor::zu($this->orgId, $a['notiz']),
                'faellig_am' => self::naechsteFaelligkeit((string)$z['faellig_am'], (string)$z['wiederholung'], (int)$z['wiederholung_tag'], date('Y-m-d')),
                'wichtig' => (int)$z['wichtig'], 'dauer_min' => $z['dauer_min'], 'wiederholung' => $z['wiederholung'], 'wiederholung_tag' => $z['wiederholung_tag'],
                'erstellt_am' => date('Y-m-d H:i:s'), 'geaendert_am' => date('Y-m-d H:i:s')]);
        }
    }

    /** Nächster Termin im Rhythmus, immer nach $heute. $tag hält bei monatlich/jährlich den ursprünglichen Monatstag. */
    public static function naechsteFaelligkeit(string $faellig, string $art, int $tag, string $heute): string
    {
        $d = new DateTimeImmutable($faellig);
        do {
            if ($art === 'taeglich' || $art === 'woechentlich') {
                $d = $d->modify($art === 'taeglich' ? '+1 day' : '+7 days');
            } else {
                $erster = $d->modify('first day of this month')->modify($art === 'monatlich' ? '+1 month' : '+1 year');
                $d = $erster->setDate((int)$erster->format('Y'), (int)$erster->format('n'), min($tag ?: (int)$d->format('j'), (int)$erster->format('t')));
            }
        } while ($d->format('Y-m-d') <= $heute);
        return $d->format('Y-m-d');
    }

    /** In den Tagesplan von $datum (ans Ende) oder mit null heraus. */
    public function planen(string $ref, ?string $datum): void
    {
        $a = $this->laden($ref);
        if ($a['geloescht_am'] !== null) {
            throw new EingabeFehler(self::GIBT_ES_NICHT);
        }
        if ($datum === null) {
            $this->setzen($ref, ['geplant_am' => null, 'plan_pos' => 0]);
            return;
        }
        if ($a['geplant_am'] === $datum) {
            return;
        }
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(plan_pos), 0) FROM kbs_todos WHERE org_id = ? AND benutzer_id = ? AND geplant_am = ?');
        $stmt->execute([$this->orgId, $this->benutzerId, $datum]);
        $this->setzen($ref, ['geplant_am' => datumEingabe($datum, 'Tag', true), 'plan_pos' => (int)$stmt->fetchColumn() + 1]);
    }

    /** Im Tagesplan um eine Stelle nach oben (-1) oder unten (+1). */
    public function verschieben(string $ref, int $richtung): void
    {
        $a = $this->laden($ref);
        if ($a['geplant_am'] === null) {
            return;
        }
        $refs = array_column($this->plan($a['geplant_am'])['plan'], 'ref');
        $i = array_search($a['ref'], $refs, true);
        $j = $i === false ? -1 : $i + ($richtung < 0 ? -1 : 1);
        if (!isset($refs[$j])) {
            return;
        }
        [$refs[$i], $refs[$j]] = [$refs[$j], $refs[$i]];
        foreach ($refs as $pos => $r) {
            $this->setzen($r, ['plan_pos' => $pos + 1]);
        }
    }

    // ---------- Papierkorb (nur eigene Aufgaben) ----------

    /** @return list<array> */
    public function papierkorb(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_todos WHERE org_id = ? AND benutzer_id = ? AND aufgabe_id IS NULL AND geloescht_am IS NOT NULL ORDER BY geloescht_am DESC, id DESC');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        return array_map(self::ausEigener(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function loeschen(string $ref): void
    {
        $this->eigene($ref);
        $this->setzen($ref, ['geloescht_am' => date('Y-m-d H:i:s'), 'geplant_am' => null]);
    }

    public function wiederherstellen(string $ref): void
    {
        $this->eigene($ref);
        $this->setzen($ref, ['geloescht_am' => null]);
    }

    public function endgueltigLoeschen(string $ref): void
    {
        if ($this->eigene($ref)['geloescht_am'] === null) {
            throw new EingabeFehler('Endgültig löschen lässt sich nur, was im Papierkorb liegt.');
        }
        $this->pdo->prepare('DELETE FROM kbs_todos WHERE id = ? AND org_id = ? AND benutzer_id = ?')->execute([self::teile($ref)[1], $this->orgId, $this->benutzerId]);
    }

    public function aufraeumen(): void
    {
        $this->pdo->prepare('DELETE FROM kbs_todos WHERE org_id = ? AND benutzer_id = ? AND geloescht_am < DATE_SUB(NOW(), INTERVAL ' . self::PAPIERKORB_TAGE . ' DAY)')
            ->execute([$this->orgId, $this->benutzerId]);
    }

    // ---------- Einstellungen ----------

    /** @return array{arbeitsminuten:int, pomodoro:int, kurz:int, lang:int, takt:int} */
    public function einstellungen(): array
    {
        $z = $this->einstellungsZeile();
        return $z === null ? self::VORGABEN : array_map('intval', array_intersect_key($z, self::VORGABEN));
    }

    /** Erwartet arbeitsstunden (z. B. „7,5“), pomodoro, kurz, lang (Minuten) und takt. */
    public function einstellungenSpeichern(array $d): void
    {
        $stunden = (float)str_replace(',', '.', (string)($d['arbeitsstunden'] ?? ''));
        if ($stunden < 1 || $stunden > 16) {
            throw new EingabeFehler('Die Arbeitszeit liegt zwischen 1 und 16 Stunden.');
        }
        $zahl = static function (string $feld, int $min, int $max, string $name) use ($d): int {
            $w = filter_var($d[$feld] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            return $w !== false ? $w : throw new EingabeFehler("„{$name}“ liegt zwischen $min und $max.");
        };
        $this->einstellungSetzen(['arbeitsminuten' => (int)round($stunden * 60), 'pomodoro' => $zahl('pomodoro', 1, 120, 'Pomodoro'),
            'kurz' => $zahl('kurz', 1, 60, 'Kurze Pause'), 'lang' => $zahl('lang', 1, 120, 'Lange Pause'), 'takt' => $zahl('takt', 2, 10, 'Takt bis zur langen Pause')]);
    }

    // ---------- Pomodoro ----------

    /** Der laufende Timer oder null. „bis“ ist zugleich die Kennung für fertig(). */
    public function timer(): ?array
    {
        $z = $this->einstellungsZeile();
        if ($z === null || $z['laeuft_bis'] === null) {
            return null;
        }
        return ['phase' => (string)$z['laeuft_phase'], 'bis' => (string)$z['laeuft_bis'], 'ref' => (string)$z['laeuft_ref'],
            'rest' => max(0, strtotime((string)$z['laeuft_bis']) - time()), 'minuten' => (int)$z['laeuft_minuten']];
    }

    public function starten(string $phase, string $ref = ''): array
    {
        if (!isset(self::PHASEN[$phase])) {
            throw new EingabeFehler('Unbekannte Phase.');
        }
        if ($ref !== '' && $this->laden($ref)['geloescht_am'] !== null) {
            throw new EingabeFehler(self::GIBT_ES_NICHT);
        }
        $e = $this->einstellungen();
        $minuten = $e[$phase === 'arbeit' ? 'pomodoro' : ($phase === 'pause' ? 'kurz' : 'lang')];
        $this->einstellungSetzen(['laeuft_phase' => $phase, 'laeuft_bis' => date('Y-m-d H:i:s', time() + $minuten * 60), 'laeuft_minuten' => $minuten,
            'laeuft_ref' => $phase === 'arbeit' ? $ref : '']);
        return $this->timer();
    }

    public function abbrechen(): void
    {
        $this->einstellungSetzen(['laeuft_bis' => null, 'laeuft_ref' => '']);
    }

    /**
     * Schließt den abgelaufenen Timer ab. Zählt genau einmal (auch bei zwei offenen Tabs) und nennt die nächste Phase,
     * sonst null.
     */
    public function fertig(string $bis): ?string
    {
        $z = $this->einstellungsZeile();
        if ($z === null || $z['laeuft_bis'] === null || $z['laeuft_bis'] !== $bis || strtotime($bis) > time() + 2) {
            return null;
        }
        $arbeit = $z['laeuft_phase'] === 'arbeit';
        $stmt = $this->pdo->prepare('UPDATE kbs_todo_einstellungen SET laeuft_bis = NULL, runde = runde + ? WHERE org_id = ? AND benutzer_id = ? AND laeuft_bis = ?');
        $stmt->execute([$arbeit ? 1 : 0, $this->orgId, $this->benutzerId, $bis]);
        if ($stmt->rowCount() !== 1) {
            return null;
        }
        if (!$arbeit) {
            return 'arbeit';
        }
        if ((string)$z['laeuft_ref'] !== '') {
            try {
                $a = $this->laden((string)$z['laeuft_ref']);
                $m = (int)$z['laeuft_minuten'];
                $this->setzen($a['ref'], ['pomodoros' => $a['pomodoros'] + 1, 'minuten' => $a['minuten'] + $m, 'minuten_offen' => $a['minuten_offen'] + $m]);
            } catch (EingabeFehler) {
                // Aufgabe inzwischen gelöscht oder nicht mehr zugewiesen: der Pomodoro zählt nur für den Takt
            }
        }
        return ((int)$z['runde'] + 1) % max(1, (int)$z['takt']) === 0 ? 'lang' : 'pause';
    }

    /** Bucht die noch offenen Pomodoro-Minuten einer Projektaufgabe als Zeit ins Projekt. @return int Minuten */
    public function zeitBuchen(string $ref): int
    {
        $a = $this->laden($ref);
        if ($a['projekt'] === null || $a['minuten_offen'] < 1) {
            throw new EingabeFehler('Es gibt keine Pomodoro-Zeit zu buchen.');
        }
        $minuten = min($a['minuten_offen'], 24 * 60);
        $stmt = $this->pdo->prepare('UPDATE kbs_todos SET minuten_offen = minuten_offen - ? WHERE org_id = ? AND benutzer_id = ? AND aufgabe_id = ? AND minuten_offen >= ?');
        $stmt->execute([$minuten, $this->orgId, $this->benutzerId, self::teile($ref)[1], $minuten]);
        if ($stmt->rowCount() !== 1) {
            throw new EingabeFehler('Diese Zeit ist schon gebucht.');
        }
        (new Projekte($this->pdo, $this->orgId))->zeitErfassen((int)$a['projekt_id'], $this->benutzerId, date('Y-m-d'),
            number_format($minuten / 60, 2, ',', ''), mb_substr('Pomodoro: ' . $a['titel'], 0, 255));
        return $minuten;
    }

    // ---------- intern ----------

    private static function teile(string $ref): array
    {
        return preg_match('/^([ep])([1-9]\d{0,9})$/D', $ref, $m) === 1 ? [$m[1], (int)$m[2]] : throw new EingabeFehler(self::GIBT_ES_NICHT);
    }

    /** Eigene und zugewiesene Aufgaben ohne Papierkorb. */
    private function alle(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_todos WHERE org_id = ? AND benutzer_id = ? AND geloescht_am IS NULL');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        $alle = $zusatz = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $z) {
            if ($z['aufgabe_id'] === null) {
                $alle[] = self::ausEigener($z);
            } else {
                $zusatz[(int)$z['aufgabe_id']] = $z;
            }
        }
        if ($this->projekte) {
            foreach ((new Projekte($this->pdo, $this->orgId))->aufgaben(null, $this->benutzerId) as $p) {
                $alle[] = self::ausProjekt($p, $zusatz[(int)$p['id']] ?? null);
            }
        }
        return $alle;
    }

    private function zeile(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_todos WHERE id = ? AND org_id = ? AND benutzer_id = ? AND aufgabe_id IS NULL');
        $stmt->execute([$id, $this->orgId, $this->benutzerId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new EingabeFehler(self::GIBT_ES_NICHT);
    }

    /** Projektaufgabe, für die der Benutzer zuständig ist – sonst gibt es sie für ihn nicht. */
    private function projektAufgabe(int $id): array
    {
        $projekte = new Projekte($this->pdo, $this->orgId);
        $p = $this->projekte ? $projekte->aufgabe($id) : null;
        if ($p === null || (int)$p['zustaendig_id'] !== $this->benutzerId) {
            throw new EingabeFehler(self::GIBT_ES_NICHT);
        }
        return $p + ['projekt' => (string)($projekte->nachId((int)$p['projekt_id'])['name'] ?? '')];
    }

    private function eigene(string $ref): array
    {
        return self::teile($ref)[0] === 'e' ? $this->zeile(self::teile($ref)[1]) : throw new EingabeFehler('Projektaufgaben löschst du im Projekt.');
    }

    private static function dringendAutomatisch(?string $faellig): bool
    {
        return $faellig !== null && $faellig <= date('Y-m-d', strtotime('+' . self::DRINGEND_TAGE . ' days'));
    }

    private static function fertigstellen(array $a, ?array $z): array
    {
        $wichtig = $z !== null ? (bool)$z['wichtig'] : $a['wichtig_vorgabe'];
        $dringend = $z !== null && $z['dringend'] !== null ? (bool)$z['dringend'] : self::dringendAutomatisch($a['faellig_am']);
        unset($a['wichtig_vorgabe']);
        return $a + ['wichtig' => $wichtig, 'dringend' => $dringend, 'quadrant' => $wichtig ? ($dringend ? 1 : 2) : ($dringend ? 3 : 4),
            'faellig' => !$a['erledigt'] && $a['faellig_am'] !== null && $a['faellig_am'] <= date('Y-m-d'),
            'dauer_min' => ($z['dauer_min'] ?? null) === null ? null : (int)$z['dauer_min'],
            'geplant_am' => $z['geplant_am'] ?? null, 'plan_pos' => (int)($z['plan_pos'] ?? 0), 'pomodoros' => (int)($z['pomodoros'] ?? 0),
            'minuten' => (int)($z['minuten'] ?? 0), 'minuten_offen' => (int)($z['minuten_offen'] ?? 0)];
    }

    private static function ausEigener(array $z): array
    {
        return self::fertigstellen(['ref' => 'e' . $z['id'], 'projekt' => null, 'projekt_id' => null, 'titel' => (string)Tresor::auf($z['titel']),
            'notiz' => (string)Tresor::auf($z['notiz']), 'faellig_am' => $z['faellig_am'], 'wiederholung' => (string)$z['wiederholung'],
            'erledigt' => $z['erledigt_am'] !== null, 'erledigt_am' => $z['erledigt_am'], 'geloescht_am' => $z['geloescht_am'], 'wichtig_vorgabe' => false], $z);
    }

    /** Solange es keine Zusatzzeile gibt, gilt die Priorität „hoch“ als wichtig. */
    private static function ausProjekt(array $p, ?array $z): array
    {
        return self::fertigstellen(['ref' => 'p' . $p['id'], 'projekt' => (string)$p['projekt'], 'projekt_id' => (int)$p['projekt_id'],
            'titel' => (string)Tresor::auf($p['titel']), 'notiz' => (string)Tresor::auf($p['beschreibung'] ?? ''), 'faellig_am' => $p['faellig_am'],
            'wiederholung' => '', 'erledigt' => $p['status'] === 'erledigt', 'erledigt_am' => null, 'geloescht_am' => null,
            'wichtig_vorgabe' => $p['prioritaet'] === 'hoch'], $z);
    }

    /** Felder, die es auch bei Projektaufgaben gibt. */
    private static function gemeinsameFelder(array $d): array
    {
        $spalten = [];
        if (array_key_exists('wichtig', $d)) {
            $spalten['wichtig'] = $d['wichtig'] ? 1 : 0;
        }
        if (array_key_exists('dauer_min', $d)) {
            $wert = trim((string)$d['dauer_min']);
            if ($wert !== '' && filter_var($wert, FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 720]]) === false) {
                throw new EingabeFehler('Die Dauer liegt zwischen 5 und 720 Minuten.');
            }
            $spalten['dauer_min'] = $wert === '' ? null : (int)$wert;
        }
        return $spalten;
    }

    /** Prüft die Felder einer eigenen Aufgabe; $alt = bisheriger Stand oder null beim Anlegen. */
    private function eigeneFelder(array $d, ?array $alt): array
    {
        $spalten = self::gemeinsameFelder($d);
        if (array_key_exists('titel', $d)) {
            $titel = trim((string)preg_replace('/\s+/u', ' ', (string)$d['titel']));
            if ($titel === '' || mb_strlen($titel) > self::MAX_TITEL) {
                throw new EingabeFehler('Bitte gib einen Titel an (höchstens ' . self::MAX_TITEL . ' Zeichen).');
            }
            $spalten['titel'] = Tresor::zu($this->orgId, $titel);
        }
        if (array_key_exists('notiz', $d)) {
            $notiz = trim(str_replace(["\r\n", "\r"], "\n", (string)$d['notiz']));
            if (mb_strlen($notiz) > self::MAX_NOTIZ) {
                throw new EingabeFehler('Die Notiz hat höchstens ' . number_format(self::MAX_NOTIZ, 0, ',', '.') . ' Zeichen.');
            }
            $spalten['notiz'] = Tresor::zu($this->orgId, $notiz);
        }
        $faellig = $alt['faellig_am'] ?? null;
        if (array_key_exists('faellig_am', $d)) {
            $faellig = datumEingabe((string)$d['faellig_am'], 'Fällig am');
            $spalten['faellig_am'] = $faellig;
            if ($alt !== null && $faellig !== $alt['faellig_am']) {
                $spalten['dringend'] = null;
            }
        }
        $art = array_key_exists('wiederholung', $d) ? (string)$d['wiederholung'] : (string)($alt['wiederholung'] ?? '');
        if (!isset(self::WIEDERHOLUNGEN[$art])) {
            throw new EingabeFehler('Unbekannte Wiederholung.');
        }
        if ($art !== '' && $faellig === null) {
            throw new EingabeFehler('Eine wiederkehrende Aufgabe braucht ein Fälligkeitsdatum.');
        }
        if (array_key_exists('wiederholung', $d) || array_key_exists('faellig_am', $d)) {
            $spalten['wiederholung'] = $art;
            // Den Monatstag nur neu merken, wenn sich Datum oder Rhythmus ändern (sonst wandert der 31. auf den 28.)
            if ($alt === null || $faellig !== $alt['faellig_am'] || $art !== $alt['wiederholung']) {
                $spalten['wiederholung_tag'] = $art === '' ? null : (int)substr((string)$faellig, 8, 2);
            }
        }
        return $spalten;
    }

    private function einfuegen(array $spalten): void
    {
        $namen = implode(', ', array_map(static fn(string $s): string => "`$s`", array_keys($spalten)));
        $this->pdo->prepare("INSERT INTO kbs_todos ($namen) VALUES (" . implode(', ', array_fill(0, count($spalten), '?')) . ')')->execute(array_values($spalten));
    }

    /** Schreibt Spalten einer geprüften Aufgabe; Projektaufgaben bekommen dabei ihre Zusatzzeile. */
    private function setzen(string $ref, array $spalten): void
    {
        if ($spalten === []) {
            return;
        }
        [$art, $id] = self::teile($ref);
        if ($art === 'p') {
            $p = $this->projektAufgabe($id);
            $leer = Tresor::zu($this->orgId, '');
            $this->pdo->prepare('INSERT IGNORE INTO kbs_todos (org_id, benutzer_id, aufgabe_id, titel, notiz, wichtig, erstellt_am, geaendert_am) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())')
                ->execute([$this->orgId, $this->benutzerId, $id, $leer, $leer, $p['prioritaet'] === 'hoch' ? 1 : 0]);
        }
        $spalten['geaendert_am'] = date('Y-m-d H:i:s');
        $setzen = implode(', ', array_map(static fn(string $s): string => "`$s` = ?", array_keys($spalten)));
        $this->pdo->prepare("UPDATE kbs_todos SET $setzen WHERE " . ($art === 'p' ? 'aufgabe_id' : 'id') . ' = ? AND org_id = ? AND benutzer_id = ?')
            ->execute([...array_values($spalten), $id, $this->orgId, $this->benutzerId]);
    }

    private function einstellungsZeile(): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_todo_einstellungen WHERE org_id = ? AND benutzer_id = ?');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function einstellungSetzen(array $spalten): void
    {
        $this->pdo->prepare('INSERT IGNORE INTO kbs_todo_einstellungen (org_id, benutzer_id) VALUES (?, ?)')->execute([$this->orgId, $this->benutzerId]);
        $setzen = implode(', ', array_map(static fn(string $s): string => "`$s` = ?", array_keys($spalten)));
        $this->pdo->prepare("UPDATE kbs_todo_einstellungen SET $setzen WHERE org_id = ? AND benutzer_id = ?")->execute([...array_values($spalten), $this->orgId, $this->benutzerId]);
    }
}
