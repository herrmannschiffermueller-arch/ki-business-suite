<?php
declare(strict_types=1);

/**
 * Eigene Workflows: Definitionen speichern, prüfen, ein- und ausschalten. Nur Administratoren dürfen anlegen, ändern,
 * schalten und löschen. pruefen() ist die einzige Validierung (Editor und KI-Assistent nutzen sie gleichermaßen).
 */
final class WorkflowDefinitionen
{
    public const MAX_SCHRITTE = 10;
    public const MAX_TEXT = 2000;
    public const MAX_NAME = 100;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    private static function nurAdmin(array $benutzer): void
    {
        if (($benutzer['rolle'] ?? '') !== 'admin') {
            throw new EingabeFehler('Nur Administratoren dürfen Workflows anlegen und ändern.');
        }
    }

    /**
     * Prüft und bereinigt eine Definition. $d: name, bereich, ausloeser, parameter, schritte.
     * @return array{name:string,bereich:string,ausloeser:string,parameter:array<string,int|string>,schritte:list<array<string,mixed>>}
     */
    public function pruefen(array $d): array
    {
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            throw new EingabeFehler('Der Name ist Pflicht und darf höchstens ' . self::MAX_NAME . ' Zeichen lang sein.');
        }
        $schluessel = (string)($d['ausloeser'] ?? '');
        $ausloeser = WorkflowKatalog::ausloeser($schluessel) ?? throw new EingabeFehler('Bitte einen gültigen Auslöser wählen.');
        $org = (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new EingabeFehler('Organisation nicht gefunden.');
        // Der Bereich bestimmt, wer die Läufe sieht: jede freigeschaltete App, dazu immer der Bereich, der zum Auslöser gehört
        $bereich = (string)($d['bereich'] ?? '');
        if ($schluessel !== 'manuell' && !isset(WorkflowKatalog::imPaket($org)[$schluessel])) {
            throw new EingabeFehler('Den Auslöser „' . $ausloeser['name'] . '“ gibt es in eurem Paket nicht.');
        }
        $vomAusloeser = array_diff($ausloeser['bereiche'], Apps::paketOhne($org['paket'] ?? null));
        if (!in_array($bereich, $vomAusloeser, true) && !(isset(Apps::SCHALTBAR[$bereich]) && Apps::an($org, $bereich))) {
            throw new EingabeFehler('Der Bereich „' . $bereich . '“ ist keine freigeschaltete App.');
        }
        if (!empty($ausloeser['bereich_fest']) && $bereich !== $ausloeser['bereiche'][0]) {
            throw new EingabeFehler('Bei diesem Auslöser ist der Bereich fest „' . (Apps::SCHALTBAR[$ausloeser['bereiche'][0]][0] ?? $ausloeser['bereiche'][0]) . '“.');
        }
        $roh = is_array($d['parameter'] ?? null) ? $d['parameter'] : [];
        $parameter = [];
        foreach ($ausloeser['parameter'] as $pname => [$standard, $min, $max]) {
            $wert = $roh[$pname] ?? $standard;
            $label = WorkflowKatalog::parameterName($schluessel, (string)$pname);
            if (is_string($wert) && trim($wert) === '') {
                $wert = $standard;
            }
            if (!is_int($wert) && !(is_string($wert) && preg_match('/^-?\d+$/', trim($wert)))) {
                throw new EingabeFehler("{$label}: Bitte eine ganze Zahl angeben.");
            }
            $wert = (int)$wert;
            if ($wert < $min || $wert > $max) {
                throw new EingabeFehler("{$label}: Der Wert muss zwischen {$min} und {$max} liegen.");
            }
            $parameter[$pname] = $wert;
        }
        if ($schluessel === 'manuell') {
            $eigen = is_string($roh['name'] ?? null) ? trim($roh['name']) : '';
            if ($eigen === '' || mb_strlen($eigen) > WorkflowKatalog::MAX_AUSLOESERNAME) {
                throw new EingabeFehler('Bitte dem eigenen Auslöser einen Namen geben (höchstens ' . WorkflowKatalog::MAX_AUSLOESERNAME . ' Zeichen).');
            }
            $parameter['name'] = $eigen;
        }
        $liste = $d['schritte'] ?? null;
        if (!is_array($liste) || $liste === []) {
            throw new EingabeFehler('Bitte mindestens einen Schritt angeben.');
        }
        if (count($liste) > self::MAX_SCHRITTE) {
            throw new EingabeFehler('Ein Workflow kann höchstens ' . self::MAX_SCHRITTE . ' Schritte haben.');
        }
        $erlaubt = WorkflowKatalog::platzhalter($ausloeser['bezug']);
        $schritte = [];
        foreach (array_values($liste) as $i => $s) {
            $nr = $i + 1;
            $typ = is_array($s) ? (string)($s['typ'] ?? '') : '';
            $katalog = WorkflowKatalog::SCHRITTE[$typ] ?? throw new EingabeFehler("Schritt {$nr}: Der Schritt-Typ „{$typ}“ ist unbekannt.");
            if (!empty($ausloeser['ohne_kontakt']) && !empty($katalog['braucht_kontakt'])) {
                throw new EingabeFehler("Schritt {$nr}: „{$katalog['name']}“ braucht einen Kontakt; " . ($schluessel === 'manuell' ? 'beim Start per Knopf' : 'bei diesem Auslöser') . ' gibt es keinen.');
            }
            if (!WorkflowKatalog::passt($typ, $ausloeser)) {
                throw new EingabeFehler("Schritt {$nr}: „{$katalog['name']}“ passt nicht zum Auslöser „{$ausloeser['name']}“.");
            }
            if ($katalog['app'] !== null) {
                if (!Apps::an($org, $katalog['app'])) {
                    throw new EingabeFehler("Schritt {$nr}: „{$katalog['name']}“ braucht die App „" . (Apps::SCHALTBAR[$katalog['app']][0] ?? $katalog['app']) . '“, die für diese Organisation nicht freigeschaltet ist.');
                }
            }
            // Erst alle Pflichtfelder, dann die Inhalte: Ein fehlendes Feld wird gemeldet, bevor ein anderes inhaltlich geprüft wird
            $frei = WorkflowKatalog::optionaleFelder($typ, $ausloeser);
            $eingaben = [];
            foreach ($katalog['felder'] as $feld) {
                $text = trim((string)($s[$feld] ?? ''));
                if ($text !== '') {
                    $eingaben[$feld] = $text;
                } elseif (!in_array($feld, $frei, true)) {
                    throw new EingabeFehler("Schritt {$nr}: Das Feld „" . ($katalog['labels'][$feld] ?? $feld) . '“ darf nicht leer sein.');
                }
            }
            $schritt = ['typ' => $typ];
            foreach ($eingaben as $feld => $text) {
                $label = $katalog['labels'][$feld] ?? $feld;
                $art = $katalog['arten'][$feld] ?? null;
                if ($art !== null) {
                    $schritt[$feld] = $this->wertNachArt($art, $text, "Schritt {$nr}", $label);
                    if (WorkflowKatalog::nurAdmins($typ, $feld, $ausloeser) && (new Benutzer($this->pdo, $this->orgId))->nachId((int)$text)['rolle'] !== 'admin') {
                        throw new EingabeFehler("Schritt {$nr}: Bei diesem Auslöser (Personaldaten) darf als „{$label}“ nur ein Administrator gewählt werden.");
                    }
                    continue;
                }
                $max = $katalog['max'][$feld] ?? self::MAX_TEXT;
                if (mb_strlen($text) > $max) {
                    throw new EingabeFehler("Schritt {$nr}: Das Feld „{$label}“ darf höchstens {$max} Zeichen lang sein.");
                }
                preg_match_all('/\{[A-Za-z0-9_]+\}/', $text, $treffer);
                foreach ($treffer[0] as $ph) {
                    if (!isset($erlaubt[$ph])) {
                        throw new EingabeFehler("Schritt {$nr}: Der Platzhalter {$ph} gibt es für diesen Auslöser nicht (möglich: " . implode(' ', array_keys($erlaubt)) . ').');
                    }
                }
                $schritt[$feld] = $text;
            }
            $schritte[] = $schritt;
        }
        return ['name' => $name, 'bereich' => $bereich, 'ausloeser' => $schluessel, 'parameter' => $parameter, 'schritte' => $schritte];
    }

    /** Prüft den Wert eines Feldes, das kein Text ist (WorkflowKatalog 'arten'), und gibt ihn so zurück, wie er gespeichert wird. */
    private function wertNachArt(string $art, string $text, string $schritt, string $label): int|string
    {
        $istId = preg_match('/^[1-9]\d{0,9}$/', $text) === 1;
        switch ($art) {
            case 'projekt':
                if (!$istId || (new Projekte($this->pdo, $this->orgId))->nachId((int)$text) === null) {
                    throw new EingabeFehler("{$schritt}: Bitte ein vorhandenes Projekt wählen.");
                }
                return (int)$text;
            case 'benutzer':
                $b = $istId ? (new Benutzer($this->pdo, $this->orgId))->nachId((int)$text) : null;
                if ($b === null || (int)$b['aktiv'] !== 1) {
                    throw new EingabeFehler("{$schritt}: Bitte bei „{$label}“ einen aktiven Benutzer der Organisation wählen.");
                }
                return (int)$text;
            case 'prioritaet':
                if (!isset(Projekte::PRIORITAETEN[$text])) {
                    throw new EingabeFehler("{$schritt}: Bitte bei „{$label}“ einen der Werte " . implode(', ', Projekte::PRIORITAETEN) . ' wählen.');
                }
                return $text;
            case 'tage':
                if (!preg_match('/^\d{1,3}$/', $text) || (int)$text > WorkflowKatalog::MAX_TAGE) {
                    throw new EingabeFehler("{$schritt}: „{$label}“ muss eine ganze Zahl von 0 bis " . WorkflowKatalog::MAX_TAGE . ' sein.');
                }
                return (int)$text;
            case 'betrag':
                try {
                    $cent = Geld::parse($text);
                } catch (EingabeFehler $ex) {
                    throw new EingabeFehler("{$schritt}: " . $ex->getMessage());
                }
                if ($cent <= 0 || $cent > Geld::MAX_CENT) {
                    throw new EingabeFehler("{$schritt}: Der Betrag bei „{$label}“ muss größer als 0 sein.");
                }
                return Geld::format($cent); // „1.234,56“: lässt sich im Editor anzeigen und erneut lesen
            case 'ust':
                if (!in_array($text, array_map('strval', Rechnungen::SAETZE), true)) {
                    throw new EingabeFehler("{$schritt}: Bitte bei „{$label}“ 19, 7 oder 0 % wählen.");
                }
                return (int)$text;
        }
        throw new LogicException('Unbekannte Feldart: ' . $art);
    }

    /**
     * Wählbare Bereiche der Organisation nach den Kategorien des Menüs: [Kategorie => [App => Name]].
     * @return array<string, array<string, string>>
     */
    public static function bereichGruppen(array $org): array
    {
        $gruppen = [];
        $gesehen = [];
        foreach (menueGruppen($org) as [$schluessel, $text, $pfad, $eintraege]) {
            if ($pfad !== null || $schluessel === 'kontakte') {
                // Eigenständige Apps der obersten Ebene (Kontakte) bilden ihre eigene Kategorie
                if (isset(Apps::SCHALTBAR[$schluessel]) && Apps::an($org, $schluessel)) {
                    $gesehen[$schluessel] = true;
                    $gruppen[$text][$schluessel] = $text;
                }
                continue;
            }
            $kategorie = $text;
            foreach ($eintraege as [$name, $ziel, $app]) {
                if ($ziel === null) {
                    $kategorie = $name; // Überschrift innerhalb des Menüs, z. B. „Einkauf“
                } elseif (!isset($gesehen[$app]) && isset(Apps::SCHALTBAR[$app]) && Apps::an($org, $app)) {
                    $gesehen[$app] = true;
                    $gruppen[$kategorie][$app] = $name;
                }
            }
        }
        return $gruppen;
    }

    /** Anzeigename des Auslösers einer Definition (bei eigenen Auslösern der vergebene Name). */
    public static function ausloeserName(array $definition): string
    {
        $schluessel = (string)($definition['ausloeser'] ?? '');
        if ($schluessel === 'manuell') {
            return (string)($definition['parameter']['name'] ?? WorkflowKatalog::MANUELL['name']);
        }
        return WorkflowKatalog::AUSLOESER[$schluessel]['name'] ?? $schluessel;
    }

    /** @return list<string> Namen der eigenen Auslöser der Organisation, jeder einmal. */
    public function eigeneAusloeser(): array
    {
        $namen = [];
        foreach ($this->liste() as $d) {
            if ($d['ausloeser'] === 'manuell') {
                $namen[] = self::ausloeserName($d);
            }
        }
        $namen = array_values(array_unique($namen));
        sort($namen, SORT_NATURAL | SORT_FLAG_CASE);
        return $namen;
    }

    /** Eingeschaltete Workflows mit eigenem Auslöser, deren Bereich der Benutzer ($orgMitBenutzer) nutzen darf. */
    public function manuellStartbar(array $orgMitBenutzer): array
    {
        return array_values(array_filter($this->aktiveFuerAusloeser('manuell'), fn($d) => Apps::an($orgMitBenutzer, (string)$d['bereich'])));
    }

    /**
     * Auswahl der Projekte der Organisation für den Schritt „Aufgabe anlegen“: [id => „Kürzel Name“]; leer, wenn die App „Projekte“
     * nicht freigeschaltet ist. Eine gespeicherte, nicht mehr vorhandene Projekt-ID ($gewaehlt) bleibt als markierter Eintrag sichtbar.
     * @return array<int|string,string>
     */
    public function projektOptionen(?int $gewaehlt = null): array
    {
        $org = (new Organisationen($this->pdo))->nachId($this->orgId);
        $liste = $org !== null && Apps::an($org, 'projekte') ? (new Projekte($this->pdo, $this->orgId))->liste() : [];
        $opt = ['' => 'Projekt wählen …'];
        foreach ($liste as $pr) {
            $opt[(int)$pr['id']] = trim($pr['kuerzel'] . ' ' . $pr['name']);
        }
        if ($gewaehlt !== null && $gewaehlt > 0 && !isset($opt[$gewaehlt])) {
            $opt[$gewaehlt] = '(Projekt nicht mehr vorhanden: #' . $gewaehlt . ')';
        }
        return $opt;
    }

    /**
     * Auswahl der aktiven Benutzer der Organisation (mit $nurAdmins nur Administratoren): [id => Name], vorweg der Eintrag $leer ohne Wert.
     * Eine gespeicherte, nicht mehr passende Benutzer-ID ($gewaehlt) bleibt als markierter Eintrag sichtbar.
     * @return array<int|string,string>
     */
    public function benutzerOptionen(?int $gewaehlt, string $leer, bool $nurAdmins = false): array
    {
        $benutzer = new Benutzer($this->pdo, $this->orgId);
        $opt = ['' => $leer];
        foreach ($benutzer->liste() as $b) {
            if ((int)$b['aktiv'] === 1 && (!$nurAdmins || $b['rolle'] === 'admin')) {
                $opt[(int)$b['id']] = (string)$b['name'];
            }
        }
        if ($gewaehlt !== null && $gewaehlt > 0 && !isset($opt[$gewaehlt])) {
            $b = $benutzer->nachId($gewaehlt);
            $opt[$gewaehlt] = $b === null ? '(Benutzer nicht mehr vorhanden: #' . $gewaehlt . ')'
                : '(nicht mehr wählbar: ' . $b['name'] . ')';
        }
        return $opt;
    }

    /** Legt eine Definition an (inaktiv) oder ändert sie (Ein/Aus-Zustand bleibt). Nur Administratoren. */
    public function speichern(?int $id, array $d, array $benutzer): int
    {
        self::nurAdmin($benutzer);
        $p = $this->pruefen($d);
        if ($id !== null && $this->nachId($id) === null) {
            throw new EingabeFehler('Workflow nicht gefunden.');
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_workflow_definitionen', ['name' => $p['name'], 'schritte' => json_encode($p['schritte'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            'parameter' => json_encode($p['parameter'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
        $parameter = $w['parameter'];
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO kbs_workflow_definitionen (org_id, `name`, bereich, ausloeser, `parameter`, `schritte`, aktiv, erstellt_von) VALUES (?, ?, ?, ?, ?, ?, 0, ?)')
                ->execute([$this->orgId, $w['name'], $p['bereich'], $p['ausloeser'], $parameter, $w['schritte'], isset($benutzer['id']) ? (int)$benutzer['id'] : null]);
            return (int)$this->pdo->lastInsertId();
        }
        $this->pdo->prepare('UPDATE kbs_workflow_definitionen SET `name` = ?, bereich = ?, ausloeser = ?, `parameter` = ?, `schritte` = ? WHERE id = ? AND org_id = ?')
            ->execute([$w['name'], $p['bereich'], $p['ausloeser'], $parameter, $w['schritte'], $id, $this->orgId]);
        return $id;
    }

    private static function lesbar(array $z): array
    {
        $z['parameter'] = json_decode((string)($z['parameter'] ?? ''), true) ?: [];
        $z['schritte'] = json_decode((string)$z['schritte'], true) ?: [];
        return $z;
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_workflow_definitionen WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $z = $stmt->fetch();
        return $z ? self::lesbar($z) : null;
    }

    /** Alle Definitionen der Organisation, älteste zuerst. */
    public function liste(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_workflow_definitionen WHERE org_id = ? ORDER BY id');
        $stmt->execute([$this->orgId]);
        return array_map([self::class, 'lesbar'], $stmt->fetchAll());
    }

    public function aktivSetzen(int $id, bool $aktiv, array $benutzer): void
    {
        self::nurAdmin($benutzer);
        $this->nachId($id) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        $this->pdo->prepare('UPDATE kbs_workflow_definitionen SET aktiv = ? WHERE id = ? AND org_id = ?')->execute([$aktiv ? 1 : 0, $id, $this->orgId]);
    }

    public function loeschen(int $id, array $benutzer): void
    {
        self::nurAdmin($benutzer);
        $this->nachId($id) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        $this->pdo->prepare('DELETE FROM kbs_workflow_definitionen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /** Eingeschaltete Definitionen zu einem Auslöser. */
    public function aktiveFuerAusloeser(string $ausloeser): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_workflow_definitionen WHERE org_id = ? AND ausloeser = ? AND aktiv = 1 ORDER BY id');
        $stmt->execute([$this->orgId, $ausloeser]);
        return array_map([self::class, 'lesbar'], $stmt->fetchAll());
    }
}
