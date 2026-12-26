<?php
declare(strict_types=1);

/**
 * KI-Zugänge und Modellauswahl des KI-Assistenten (Vorbild: mywebagent in hsc-fbd-apps, lib/Modelle.php und ClaudeWeiche).
 * Eine Organisation kann mehrere zugelassene Anbieter (KiAnbieter) gleichzeitig einrichten – je Anbieter Schlüssel,
 * Region bzw. Adresse und die freigegebenen Modelle (Tabelle kbs_agent_zugaenge). Modell-IDs tragen den Anbieter als
 * Präfix: „bedrock:anthropic.claude-opus-5-5“, „bedrock:openai.gpt-oss-20b“. Die Benutzer wählen das Modell im Chat
 * (kbs_benutzer.agent_modell), der Administrator legt das Standardmodell fest (kbs_organisationen.agent_modell).
 */
final class KiModelle
{
    private const MAX_MODELLE = 40;

    // ---------- Modell-IDs ----------

    /** Zerlegt „anbieter:modell“; null, wenn der Anbieter unbekannt oder der Modellname leer ist. @return array{0:string,1:string}|null */
    public static function zerlegen(string $id): ?array
    {
        $teile = explode(':', $id, 2);
        if (count($teile) !== 2 || !KiAnbieter::gibt($teile[0]) || trim($teile[1]) === '') {
            return null;
        }
        return [$teile[0], $teile[1]];
    }

    public static function id(string $anbieter, string $modell): string
    {
        return $anbieter . ':' . $modell;
    }

    /** Anzeigename eines Modells (Katalogname, wo es einen gibt, sonst der Modellname). */
    public static function name(string $anbieter, string $modell): string
    {
        return match ($anbieter) {
            'bedrock' => KiAnbieter::BEDROCK_MODELLE[$modell] ?? KiAnbieter::BEDROCK_NOVA[$modell] ?? (isset(KiAnbieter::BEDROCK_OFFEN[$modell]) ? KiAnbieter::bedrockOffenName($modell) : null) ?? KiAnbieter::STABILITY_MODELLE[$modell] ?? $modell,
            'anthropic' => KiAnbieter::ANTHROPIC_MODELLE[$modell] ?? $modell,
            'openai' => KiAnbieter::OPENAI_MODELLE[$modell] ?? $modell,
            'mistral' => KiAnbieter::MISTRAL_MODELLE[$modell] ?? $modell,
            default => $modell,
        };
    }

    /** Alle Modelle, die ein Anbieter zum Ankreuzen anbietet (bei Bedrock auch die Bildmodelle von Stability). */
    public static function katalog(string $anbieter, array $org = []): array
    {
        return $anbieter === 'bedrock' ? [...array_keys(KiAnbieter::BEDROCK_MODELLE), ...array_keys(KiAnbieter::BEDROCK_OFFEN), ...array_keys(KiAnbieter::BEDROCK_NOVA), ...array_keys(KiAnbieter::STABILITY_MODELLE)] : self::vorgaben($anbieter, $org);
    }

    /** Ob die Organisation mindestens ein Bildmodell eingerichtet hat (und damit einen Bedrock-Schlüssel). */
    public static function bildFrei(int $orgId, ?PDO $pdo = null): bool
    {
        foreach (self::verfuegbareIds($orgId, $pdo) as $id) {
            [$anbieter, $modell] = self::zerlegen($id) ?? ['', ''];
            if (KiAnbieter::nurChat($anbieter, $modell)) {
                return true;
            }
        }
        return false;
    }

    /** Modelle zum Ankreuzen, solange der Anbieter noch keine gespeicherte Auswahl hat. */
    public static function vorgaben(string $anbieter, array $org = []): array
    {
        return match ($anbieter) {
            'bedrock' => array_keys(KiAnbieter::BEDROCK_MODELLE),
            'anthropic' => array_keys(KiAnbieter::ANTHROPIC_MODELLE),
            'openai' => array_keys(KiAnbieter::OPENAI_MODELLE),
            'mistral' => array_keys(KiAnbieter::MISTRAL_MODELLE),
            default => [],
        };
    }

    // ---------- Zugänge ----------

    /** Anbieter, die diese Organisation nutzen darf (KiAnbieter::fuerOrg). */
    private static function zugelassen(int $orgId, PDO $pdo): array
    {
        $org = (new Organisationen($pdo))->nachId($orgId);
        return $org === null ? [] : KiAnbieter::fuerOrg($org);
    }

    /** Zugänge der Organisation, Schlüssel entschlüsselt: anbieter => [url, schluessel, aws, modelle, abgelehnt, bestaetigt_am, bestaetigt_von]. */
    public static function zugaenge(int $orgId, ?PDO $pdo = null): array
    {
        $pdo ??= Db::get();
        $org = (new Organisationen($pdo))->nachId($orgId) ?? [];
        $zugelassen = $org === [] ? [] : KiAnbieter::fuerOrg($org);
        // Alle Spalten: Vor dem Nachrüsten (Upload ohne lib/Db.php) fehlen die der Bestätigung
        $stmt = $pdo->prepare('SELECT * FROM kbs_agent_zugaenge WHERE org_id = ?');
        $stmt->execute([$orgId]);
        $aus = [];
        foreach ($stmt->fetchAll() as $z) {
            if (!isset($zugelassen[$z['anbieter']])) {
                continue;
            }
            $modelle = json_decode((string)$z['modelle'], true);
            if ($z['anbieter'] === 'mistral' && is_array($modelle)) {
                // Zugänge aus der Zeit vor der Sperre können Labs-Modelle enthalten
                $modelle = array_filter($modelle, static fn($m): bool => is_string($m) && !KiAnbieter::mistralLabs($m));
            }
            $aws = $z['aws_zugang'] === null ? null : json_decode((string)Krypto::entschluesseln((string)$z['aws_zugang']), true);
            $aus[$z['anbieter']] = ['url' => $z['url'], 'schluessel' => Krypto::entschluesseln((string)$z['schluessel']),
                'aws' => is_array($aws) && isset($aws['kennung'], $aws['geheim']) ? ['kennung' => (string)$aws['kennung'], 'geheim' => (string)$aws['geheim']] : null,
                'modelle' => is_array($modelle) ? array_values(array_filter($modelle, 'is_string')) : [], 'abgelehnt' => (bool)$z['abgelehnt'],
                'bestaetigt_am' => $z['bestaetigt_am'] ?? null, 'bestaetigt_von' => isset($z['bestaetigt_von']) ? (int)$z['bestaetigt_von'] : null];
        }
        // Reihenfolge wie in KiAnbieter
        return array_intersect_key(array_replace(array_fill_keys(array_keys($zugelassen), null), $aus), $aus);
    }

    /**
     * Legt den Zugang zu einem Anbieter an oder ändert ihn. Leerer Schlüssel = gespeicherten behalten (bei neuem Zugang Pflicht).
     * Bei Bedrock steht in url die EU-Region, beim eigenen Server die geprüfte Adresse.
     * @param string[] $modelle freigegebene Modellnamen (ohne Präfix)
     * @param (callable(string $schluessel): string[])|null $katalog OpenRouter: liefert die zulässigen Open-Weight-Modelle
     *        (Standard: Abruf bei OpenRouter mit dem eingegebenen bzw. gespeicherten Schlüssel; in Tests ersetzbar)
     * @param ?int $bestaetigtVon Benutzer, der die Nutzung auf eigene Verantwortung bestätigt (KiAnbieter::EIGENE_VERANTWORTUNG);
     *        Pflicht, solange für den Zugang noch keine Bestätigung gespeichert ist, danach ohne Wirkung
     */
    public static function zugangSpeichern(PDO $pdo, int $orgId, string $anbieter, string $schluessel, array $modelle, string $url = '', ?callable $katalog = null, ?array $aws = null, ?int $bestaetigtVon = null): void
    {
        if (!isset(self::zugelassen($orgId, $pdo)[$anbieter])) {
            throw new EingabeFehler('Bitte einen KI-Anbieter aus der Liste wählen.');
        }
        $modelle = array_values(array_unique(array_filter(array_map(fn($m) => trim((string)$m), $modelle), fn($m) => $m !== '')));
        foreach ($modelle as $m) {
            if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/@+\-]{0,149}$#', $m)) {
                throw new EingabeFehler("Der Modellname „{$m}“ ist ungültig. Bitte den Namen wie beim Anbieter angeben (z. B. aus „Verfügbare Modelle laden“).");
            }
        }
        if (count($modelle) > self::MAX_MODELLE) {
            throw new EingabeFehler('Bitte höchstens ' . self::MAX_MODELLE . ' Modelle je Anbieter freigeben.');
        }
        if ($anbieter === 'bedrock') {
            if (!isset(KiAnbieter::BEDROCK_REGIONEN[$url])) {
                throw new EingabeFehler('Bitte für Amazon Bedrock eine der EU-Regionen wählen (Frankfurt, Irland oder Stockholm).');
            }
            foreach ($modelle as $m) {
                if (!isset(KiAnbieter::BEDROCK_MODELLE[$m]) && !isset(KiAnbieter::BEDROCK_OFFEN[$m]) && !isset(KiAnbieter::BEDROCK_NOVA[$m]) && !isset(KiAnbieter::STABILITY_MODELLE[$m])) {
                    throw new EingabeFehler('Bitte nur Modelle aus der Liste wählen.');
                }
                if (isset(KiAnbieter::BEDROCK_OFFEN[$m]) && !in_array($url, KiAnbieter::BEDROCK_OFFEN[$m][1], true)) {
                    throw new EingabeFehler(KiAnbieter::BEDROCK_OFFEN[$m][0] . ' läuft in der Region ' . KiAnbieter::BEDROCK_REGIONEN[$url] . ' nicht. Bitte die Region ändern oder das Modell abwählen.');
                }
            }
        } elseif ($anbieter === 'anthropic') {
            if (array_diff($modelle, array_keys(KiAnbieter::ANTHROPIC_MODELLE)) !== []) {
                throw new EingabeFehler('Bitte nur Claude-Modelle aus der Liste wählen.');
            }
            $url = null;
        } elseif ($anbieter === 'openai') {
            if (array_diff($modelle, array_keys(KiAnbieter::OPENAI_MODELLE)) !== []) {
                throw new EingabeFehler('Bitte nur GPT-Modelle aus der Liste wählen.');
            }
            $url = null;
        } elseif ($anbieter === 'mistral') {
            if (array_filter($modelle, [KiAnbieter::class, 'mistralLabs']) !== []) {
                throw new EingabeFehler('Labs-Modelle von Mistral sind nicht zugelassen: Mistral darf deren Eingaben zum Training verwenden. Bitte ein anderes Modell wählen.');
            }
            $url = null;
        } else {
            $url = $anbieter === 'eigen' ? KiAnbieter::eigeneUrlPruefen($url)['url'] : null;
        }
        $schluessel = trim($schluessel);
        if ($schluessel !== '' && (strlen($schluessel) < 8 || strlen($schluessel) > 4000 || preg_match('/\s/', $schluessel))) {
            throw new EingabeFehler('Der API-Schlüssel sieht ungültig aus (keine Leerzeichen, mindestens 8 Zeichen).');
        }
        $vorhanden = self::zugaenge($orgId, $pdo)[$anbieter] ?? null;
        if ($schluessel === '' && ($vorhanden === null || $vorhanden['schluessel'] === null)) {
            throw new EingabeFehler('Bitte den API-Schlüssel für ' . KiAnbieter::name($anbieter) . ' eintragen.');
        }
        if ($anbieter === 'openrouter' && $modelle !== []) {
            // Nur Open-Weight-Modelle: gegen den aktuellen Katalog von OpenRouter prüfen
            $katalog ??= fn(string $s) => (new KiClient('openrouter', KiAnbieter::url('openrouter'), $s))->modelle();
            $zulaessig = $katalog($schluessel !== '' ? $schluessel : (string)$vorhanden['schluessel']);
            $fremd = array_values(array_diff($modelle, $zulaessig));
            if ($fremd !== []) {
                throw new EingabeFehler('Über OpenRouter sind nur Open-Weight-Modelle mit Werkzeugaufrufen zugelassen. Nicht zulässig: „'
                    . implode('“, „', array_slice($fremd, 0, 5)) . '“. Bitte „Verfügbare Modelle laden“ und daraus wählen.');
            }
        }
        $bestaetigen = KiAnbieter::eigeneVerantwortung($anbieter) && ($vorhanden['bestaetigt_am'] ?? null) === null;
        if ($bestaetigen && $bestaetigtVon === null) {
            throw new EingabeFehler('Bitte bestätigen, dass ihr ' . KiAnbieter::name($anbieter) . ' auf eigene Verantwortung nutzt.');
        }
        $json = json_encode($modelle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // Die Bestätigung steht in derselben Anweisung: Ohne sie entsteht kein Zugang. Eine vorhandene bleibt unverändert.
        [$am, $von] = $bestaetigen ? [date('Y-m-d H:i:s'), $bestaetigtVon] : [null, null];
        if ($schluessel !== '') {
            $pdo->prepare('INSERT INTO kbs_agent_zugaenge (org_id, anbieter, url, schluessel, modelle, bestaetigt_am, bestaetigt_von) VALUES (?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE url = VALUES(url), schluessel = VALUES(schluessel), modelle = VALUES(modelle), abgelehnt = 0, pruefen_ab = NULL,
                bestaetigt_am = COALESCE(bestaetigt_am, VALUES(bestaetigt_am)), bestaetigt_von = COALESCE(bestaetigt_von, VALUES(bestaetigt_von))')
                ->execute([$orgId, $anbieter, $url, Krypto::verschluesseln($schluessel), $json, $am, $von]);
        } else {
            $pdo->prepare('UPDATE kbs_agent_zugaenge SET url = ?, modelle = ?, pruefen_ab = NULL, bestaetigt_am = COALESCE(bestaetigt_am, ?), bestaetigt_von = COALESCE(bestaetigt_von, ?) WHERE org_id = ? AND anbieter = ?')
                ->execute([$url, $json, $am, $von, $orgId, $anbieter]);
        }
        if ($aws !== null) {
            // [] = IAM-Zugang entfernen, sonst Kennung und Geheimschlüssel setzen (nur Bedrock)
            $wert = null;
            if ($aws !== []) {
                $kennung = trim((string)($aws['kennung'] ?? ''));
                $geheim = trim((string)($aws['geheim'] ?? ''));
                if (!preg_match('/^[A-Z0-9]{16,40}$/', $kennung) || !preg_match('#^[A-Za-z0-9/+=]{30,100}$#', $geheim)) {
                    throw new EingabeFehler('Die AWS-Zugangskennung (z. B. AKIA…) oder der Geheimschlüssel sieht ungültig aus. Beide stehen im IAM-Benutzer unter „Sicherheitsanmeldeinformationen“.');
                }
                $wert = Krypto::verschluesseln(json_encode(['kennung' => $kennung, 'geheim' => $geheim]));
            }
            if ($anbieter === 'bedrock') {
                $pdo->prepare('UPDATE kbs_agent_zugaenge SET aws_zugang = ? WHERE org_id = ? AND anbieter = ?')->execute([$wert, $orgId, $anbieter]);
            }
        }
        self::standardPruefen($pdo, $orgId);
    }

    /** „bestätigt am 25.12.2026 von Name“ zu einem Zugang aus zugaenge(); leer ohne Bestätigung. */
    public static function bestaetigung(PDO $pdo, int $orgId, ?array $zugang): string
    {
        if (($zugang['bestaetigt_am'] ?? null) === null) {
            return '';
        }
        $name = $zugang['bestaetigt_von'] === null ? null : ((new Benutzer($pdo, $orgId))->nachId($zugang['bestaetigt_von'])['name'] ?? null);
        return 'bestätigt am ' . datumDe($zugang['bestaetigt_am']) . ' von ' . ($name ?? 'einer inzwischen gelöschten Person');
    }

    /** Entfernt den Zugang zu einem Anbieter samt Bestätigung (null = alle Zugänge). */
    public static function zugangEntfernen(PDO $pdo, int $orgId, ?string $anbieter = null): void
    {
        if ($anbieter === null) {
            $pdo->prepare('DELETE FROM kbs_agent_zugaenge WHERE org_id = ?')->execute([$orgId]);
        } else {
            $pdo->prepare('DELETE FROM kbs_agent_zugaenge WHERE org_id = ? AND anbieter = ?')->execute([$orgId, $anbieter]);
        }
        self::standardPruefen($pdo, $orgId);
    }

    /** Hält das Standardmodell gültig: fehlt es oder ist es nicht mehr freigegeben, gilt das erste dafür geeignete Modell. */
    private static function standardPruefen(PDO $pdo, int $orgId): void
    {
        $org = (new Organisationen($pdo))->nachId($orgId) ?? throw new RuntimeException('Organisation fehlt.');
        $geeignet = self::standardIds($orgId, $pdo);
        if (!in_array((string)$org['agent_modell'], $geeignet, true)) {
            $pdo->prepare('UPDATE kbs_organisationen SET agent_modell = ? WHERE id = ?')->execute([$geeignet[0] ?? '', $orgId]);
        }
    }

    // ---------- Auswahl ----------

    /**
     * Auswahlliste für Chat und Einstellungen in der Reihenfolge der Anbieter: alle freigegebenen Modelle eingerichteter
     * Anbieter (verfuegbar) und – gesperrt – die übrigen zugelassenen Anbieter (wie die nicht eingerichteten Anbieter in hsc-fbd).
     * @return list<array{anbieter:string, anbieterName:string, verfuegbar:bool, modelle:list<array{id:string, name:string}>}>
     */
    public static function liste(int $orgId, ?PDO $pdo = null): array
    {
        $pdo ??= Db::get();
        $zugaenge = self::zugaenge($orgId, $pdo);
        $org = (new Organisationen($pdo))->nachId($orgId) ?? [];
        $liste = [];
        foreach (array_keys(self::zugelassen($orgId, $pdo)) as $anbieter) {
            $z = $zugaenge[$anbieter] ?? null;
            $da = $z !== null && $z['schluessel'] !== null && $z['modelle'] !== [] && !$z['abgelehnt'];
            $modelle = $da ? $z['modelle'] : self::vorgaben($anbieter, $org);
            $liste[] = ['anbieter' => $anbieter, 'anbieterName' => KiAnbieter::name($anbieter), 'verfuegbar' => $da,
                'modelle' => array_map(fn($m) => ['id' => self::id($anbieter, $m), 'name' => self::name($anbieter, $m)], $modelle)];
        }
        return $liste;
    }

    /** Nur die nutzbaren Gruppen – das, was im KI-Assistenten zur Wahl steht. */
    public static function auswahl(int $orgId, ?PDO $pdo = null): array
    {
        return array_values(array_filter(self::liste($orgId, $pdo), fn($g) => $g['verfuegbar']));
    }

    /** IDs aller nutzbaren Modelle (eingerichteter Anbieter, freigegebenes Modell). @return string[] */
    public static function verfuegbareIds(int $orgId, ?PDO $pdo = null): array
    {
        $ids = [];
        foreach (self::liste($orgId, $pdo) as $g) {
            if ($g['verfuegbar']) {
                array_push($ids, ...array_column($g['modelle'], 'id'));
            }
        }
        return $ids;
    }

    public static function erlaubt(int $orgId, mixed $id, ?PDO $pdo = null): bool
    {
        return is_string($id) && in_array($id, self::verfuegbareIds($orgId, $pdo), true);
    }

    /**
     * Ist mindestens ein Anbieter mit Schlüssel und Sprachmodell eingerichtet? Bildmodelle allein reichen nicht:
     * Sonst würde jede Frage ein bezahltes Bild erzeugen.
     */
    public static function bereit(int $orgId, ?PDO $pdo = null): bool
    {
        return self::sprachIds($orgId, $pdo) !== [];
    }

    /** Nutzbare Modelle ohne die Bildmodelle (Stability). @return string[] */
    private static function sprachIds(int $orgId, ?PDO $pdo = null): array
    {
        return array_values(array_filter(self::verfuegbareIds($orgId, $pdo), static function (string $id): bool {
            [$anbieter, $modell] = self::zerlegen($id) ?? ['', ''];
            return !KiAnbieter::nurChat($anbieter, $modell);
        }));
    }

    /**
     * Modelle, die Standardmodell sein dürfen: ohne reine Chat-Anbieter (KiAnbieter::nurChat), weil auch Marketing- und
     * Einkaufs-Agent mit dem Standardmodell arbeiten und dabei Daten der Organisation senden.
     * @return string[]
     */
    public static function standardIds(int $orgId, ?PDO $pdo = null): array
    {
        return array_values(array_filter(self::verfuegbareIds($orgId, $pdo), fn($id) => !KiAnbieter::nurChat(...(self::zerlegen($id) ?? ['', '']))));
    }

    /** Standardmodell der Organisation (gültig), sonst das erste geeignete; leer, wenn keines eingerichtet ist. */
    public static function standard(array $org, ?PDO $pdo = null): string
    {
        $ids = self::standardIds((int)$org['id'], $pdo);
        return in_array((string)$org['agent_modell'], $ids, true) ? (string)$org['agent_modell'] : ($ids[0] ?? '');
    }

    public static function standardSetzen(PDO $pdo, int $orgId, string $id): void
    {
        if (!self::erlaubt($orgId, $id, $pdo)) {
            throw new EingabeFehler('Bitte ein Modell eines eingerichteten Anbieters wählen.');
        }
        if (KiAnbieter::nurChat(...(self::zerlegen($id) ?? ['', '']))) {
            throw new EingabeFehler('Ein Bildmodell sieht keine Daten der Organisation und kann deshalb nicht Standardmodell sein.');
        }
        $pdo->prepare('UPDATE kbs_organisationen SET agent_modell = ? WHERE id = ?')->execute([$id, $orgId]);
    }

    /** Modell, mit dem ein Benutzer arbeitet: seine Wahl im Chat, solange sie verfügbar ist, sonst der Standard. */
    public static function wahlFuer(array $org, int $benutzerId, ?PDO $pdo = null): string
    {
        $pdo ??= Db::get();
        $stmt = $pdo->prepare('SELECT agent_modell FROM kbs_benutzer WHERE id = ? AND org_id = ?');
        $stmt->execute([$benutzerId, (int)$org['id']]);
        $wahl = $stmt->fetchColumn();
        if (is_string($wahl) && self::erlaubt((int)$org['id'], $wahl, $pdo)) {
            return $wahl;
        }
        // Ist nur ein reiner Chat-Anbieter eingerichtet, arbeitet der KI-Assistent im Chat mit dessen erstem Modell
        return self::standard($org, $pdo) ?: (self::sprachIds((int)$org['id'], $pdo)[0] ?? '');
    }

    /** Merkt die Wahl eines Benutzers (nur verfügbare Modelle). */
    public static function wahlSetzen(PDO $pdo, int $orgId, int $benutzerId, string $id): void
    {
        if (!self::erlaubt($orgId, $id, $pdo)) {
            throw new EingabeFehler('Dieses Modell ist nicht verfügbar. Bitte ein anderes Modell wählen oder einen Administrator bitten, den Anbieter unter Einstellungen → KI-Assistent einzurichten.');
        }
        $pdo->prepare('UPDATE kbs_benutzer SET agent_modell = ? WHERE id = ? AND org_id = ?')->execute([$id, $benutzerId, $orgId]);
    }

    // ---------- Fähigkeiten ----------

    /** Liest das Modell Bilder und PDFs? Bisher die Claude-Anbieter (Amazon Bedrock, Anthropic) über die Messages-API. */
    public static function liestDokumente(string $id): bool
    {
        $teile = self::zerlegen($id);
        return $teile !== null && (($teile[0] === 'bedrock' && str_starts_with($teile[1], 'anthropic.')) || $teile[0] === 'anthropic');
    }

    // ---------- Clients ----------

    /** Sprachmodell-Client für eine Modell-ID der Organisation (leitet wie die ClaudeWeiche in hsc-fbd an den Anbieter). */
    public static function client(int $orgId, string $id, ?PDO $pdo = null): KiModell
    {
        $teile = self::zerlegen($id) ?? throw new EingabeFehler('Für den KI-Assistenten ist noch kein KI-Modell eingerichtet. Ein Administrator kann es unter Einstellungen → KI-Assistent eintragen.');
        return self::anbieterClient($orgId, $teile[0], $pdo);
    }

    /** Client für einen eingerichteten Anbieter (auch zum Laden der Modellliste). */
    public static function anbieterClient(int $orgId, string $anbieter, ?PDO $pdo = null, int $frist = 170): KiModell
    {
        $z = self::zugaenge($orgId, $pdo)[$anbieter] ?? null;
        if ($z === null || $z['schluessel'] === null) {
            throw new EingabeFehler('Für ' . KiAnbieter::name($anbieter) . ' ist noch kein Schlüssel hinterlegt. Ein Administrator kann ihn unter Einstellungen → KI-Assistent eintragen.');
        }
        if ($anbieter === 'bedrock') {
            return new BedrockWahl((string)$z['url'], $z['schluessel'], null, $z['aws'], $frist);
        }
        if ($anbieter === 'anthropic') {
            return new AnthropicClaude($z['schluessel'], null, $frist);
        }
        if ($anbieter === 'eigen') {
            $p = KiAnbieter::eigeneUrlPruefen((string)$z['url']);
            return new KiClient($anbieter, $p['url'], $z['schluessel'], null, $p['ip'], $frist);
        }
        return new KiClient($anbieter, KiAnbieter::url($anbieter), $z['schluessel'], null, null, $frist);
    }

    /** Modellname ohne Anbieter-Präfix (für die Anfrage an den Anbieter). */
    public static function modellName(string $id): string
    {
        return self::zerlegen($id)[1] ?? $id;
    }

    // ---------- Nachrüsten ----------

    /**
     * Übernimmt den bisher einzigen Zugang einer Organisation (kbs_organisationen.agent_anbieter/url/schluessel) nach
     * kbs_agent_zugaenge und macht agent_modell zum Standardmodell „anbieter:modell“. Die alten Felder werden danach
     * geleert, damit ein später entfernter Zugang nicht wieder auftaucht. Ein alter direkter Claude-Zugang (ohne Anbieter)
     * bleibt unberührt – die Einstellungen weisen darauf hin.
     */
    public static function altzugaengeUebernehmen(PDO $pdo): void
    {
        $alt = $pdo->query('SELECT id, agent_anbieter, agent_url, agent_schluessel, agent_modell FROM kbs_organisationen
            WHERE agent_anbieter IS NOT NULL AND agent_schluessel IS NOT NULL')->fetchAll();
        foreach ($alt as $o) {
            if (!KiAnbieter::gibt((string)$o['agent_anbieter'])) {
                continue;
            }
            $modell = trim((string)$o['agent_modell']);
            $modelle = $modell !== '' ? [$modell] : self::vorgaben((string)$o['agent_anbieter']);
            $pdo->prepare('INSERT IGNORE INTO kbs_agent_zugaenge (org_id, anbieter, url, schluessel, modelle) VALUES (?, ?, ?, ?, ?)')
                ->execute([$o['id'], $o['agent_anbieter'], $o['agent_url'], $o['agent_schluessel'], json_encode($modelle, JSON_UNESCAPED_SLASHES)]);
            $standard = $modelle !== [] ? self::id((string)$o['agent_anbieter'], $modelle[0]) : '';
            $pdo->prepare('UPDATE kbs_organisationen SET agent_anbieter = NULL, agent_url = NULL, agent_schluessel = NULL, agent_modell = ? WHERE id = ?')
                ->execute([$standard, $o['id']]);
        }
    }
}
