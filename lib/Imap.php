<?php
declare(strict_types=1);

// Kleiner IMAP-Client über Sockets (kein php-imap nötig). Nur, was der Agent braucht:
// Anmelden, Ordner auflisten, suchen, Mails laden, in den Papierkorb verschieben, Kopie ablegen.

class ImapFehler extends RuntimeException
{
}

// Argument, das als IMAP-Literal gesendet wird (für Sonderzeichen und Nicht-ASCII).
final class ImapLiteral
{
    public function __construct(public readonly string $daten)
    {
    }
}

class Imap
{
    /** @var resource|null */
    private $sock = null;
    private int $zaehler = 0;

    public function __construct(
        private string $host,
        private int $port,
        private string $benutzer,
        private string $passwort,
        private int $zeitlimit = 30,
        private ?string $transport = null, // Test: z. B. 'tcp://127.0.0.1:1234'
    ) {
    }

    public function verbinden(): void
    {
        $ziel = $this->transport ?? ($this->port === 993 ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $this->sock = @stream_socket_client($ziel, $fn, $fs, $this->zeitlimit, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->sock) {
            throw new ImapFehler("Keine Verbindung zum Mailserver {$this->host} ($fs)");
        }
        stream_set_timeout($this->sock, $this->zeitlimit);
        $gruss = $this->leseZeile();
        if (!str_starts_with($gruss, '* OK') && !str_starts_with($gruss, '* PREAUTH')) {
            throw new ImapFehler('Unerwartete Antwort des Mailservers.');
        }
        try {
            $this->befehl(['LOGIN', self::arg($this->benutzer), self::arg($this->passwort)]);
        } catch (ImapFehler) {
            throw new ImapFehler('Anmeldung am Postfach fehlgeschlagen.');
        }
    }

    public function schliessen(): void
    {
        if ($this->sock) {
            try {
                $this->befehl(['LOGOUT']);
            } catch (Throwable) {
            }
            @fclose($this->sock);
            $this->sock = null;
        }
    }

    // Zeichenkette als Argument: einfache Texte in Anführungszeichen, alles andere als Literal.
    public static function arg(string $text): string|ImapLiteral
    {
        if ($text === '' || preg_match('/^[\x20-\x7E]*$/', $text)) {
            return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $text) . '"';
        }
        return new ImapLiteral($text);
    }

    private function leseZeile(): string
    {
        $zeile = fgets($this->sock);
        if ($zeile === false) {
            throw new ImapFehler('Der Mailserver antwortet nicht (Zeitüberschreitung oder Verbindung beendet).');
        }
        return rtrim($zeile, "\r\n");
    }

    private function leseBytes(int $n): string
    {
        $daten = '';
        while (strlen($daten) < $n) {
            $stueck = fread($this->sock, $n - strlen($daten));
            if ($stueck === false || $stueck === '') {
                throw new ImapFehler('Der Mailserver hat die Verbindung unterbrochen.');
            }
            $daten .= $stueck;
        }
        return $daten;
    }

    /**
     * Sendet einen Befehl. Teile sind Strings oder ImapLiteral. Rückgabe: unmarkierte Antworten
     * als Liste von ['text' => Zeile mit Platzhaltern \x01Ln\x01, 'lit' => [Literale]].
     */
    public function befehl(array $teile): array
    {
        $tag = 'A' . (++$this->zaehler);
        $zeile = $tag;
        foreach ($teile as $teil) {
            if ($teil instanceof ImapLiteral) {
                fwrite($this->sock, $zeile . ' {' . strlen($teil->daten) . "}\r\n");
                $antwort = $this->leseZeile();
                if (!str_starts_with($antwort, '+')) {
                    throw new ImapFehler('Der Mailserver hat ein Argument abgelehnt.');
                }
                fwrite($this->sock, $teil->daten);
                $zeile = '';
            } else {
                $zeile .= ' ' . $teil;
            }
        }
        fwrite($this->sock, $zeile . "\r\n");

        $antworten = [];
        while (true) {
            $text = $this->leseZeile();
            if (str_starts_with($text, $tag . ' ')) {
                if (!preg_match('/^' . $tag . ' OK/i', $text)) {
                    throw new ImapFehler(trim(substr($text, strlen($tag) + 1)));
                }
                return $antworten;
            }
            $lit = [];
            // Literale einsammeln: Zeile endet auf {n}
            while (preg_match('/\{(\d+)\}$/', $text, $m)) {
                $lit[] = $this->leseBytes((int) $m[1]);
                $text = preg_replace('/\{\d+\}$/', "\x01L" . (count($lit) - 1) . "\x01", $text) . $this->leseZeile();
            }
            $antworten[] = ['text' => $text, 'lit' => $lit];
        }
    }

    // Wert aus einer Antwort lesen: Platzhalter durch Literal ersetzen, Anführungszeichen entfernen.
    private static function wert(string $roh, array $lit): string
    {
        $roh = trim($roh);
        if (preg_match('/^\x01L(\d+)\x01$/', $roh, $m)) {
            return $lit[(int) $m[1]];
        }
        if (strlen($roh) >= 2 && $roh[0] === '"') {
            return stripcslashes(substr($roh, 1, -1));
        }
        return $roh;
    }

    /** @return list<array{name: string, pfad: string, flags: list<string>, trenner: string}> */
    public function ordner(): array
    {
        $liste = [];
        foreach ($this->befehl(['LIST', '""', '"*"']) as $a) {
            if (!preg_match('/^\* LIST \(([^)]*)\) (?:"((?:[^"\\\\]|\\\\.)*)"|NIL) (.+)$/', $a['text'], $m)) {
                continue;
            }
            $pfad = self::wert($m[3], $a['lit']);
            $flags = array_values(array_filter(explode(' ', $m[1])));
            $liste[] = [
                'pfad' => $pfad,
                'name' => (string) @mb_convert_encoding(str_replace(',', '/', $pfad), 'UTF-8', 'UTF7-IMAP') ?: $pfad,
                'flags' => $flags,
                'trenner' => $m[2] ?? '/',
            ];
        }
        return $liste;
    }

    public function waehle(string $pfad, bool $nurLesen): void
    {
        $this->befehl([$nurLesen ? 'EXAMINE' : 'SELECT', self::arg($pfad)]);
    }

    /**
     * Stand eines Ordners, ohne etwas zu markieren; wählt den Ordner zum Lesen.
     * @return array{gueltig:int, naechste:int} UIDVALIDITY und UIDNEXT (0, wenn der Server sie nicht nennt)
     */
    public function stand(string $pfad): array
    {
        $stand = ['gueltig' => 0, 'naechste' => 0];
        foreach ($this->befehl(['EXAMINE', self::arg($pfad)]) as $a) {
            if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $a['text'], $m)) {
                $stand['gueltig'] = (int) $m[1];
            }
            if (preg_match('/\[UIDNEXT (\d+)\]/i', $a['text'], $m)) {
                $stand['naechste'] = (int) $m[1];
            }
        }
        return $stand;
    }

    /** @param list<string|ImapLiteral> $kriterien @return list<int> */
    public function uidSuche(array $kriterien): array
    {
        $uids = [];
        foreach ($this->befehl(array_merge(['UID', 'SEARCH'], $kriterien)) as $a) {
            if (preg_match('/^\* SEARCH ?(.*)$/', $a['text'], $m)) {
                foreach (preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) as $u) {
                    $uids[] = (int) $u;
                }
            }
        }
        sort($uids);
        return $uids;
    }

    /** Lädt Rohmails (höchstens $maxBytes je Mail). @return array<int, string> UID => Rohtext */
    public function uidHole(array $uids, int $maxBytes = 0): array
    {
        if ($uids === []) {
            return [];
        }
        $teil = $maxBytes > 0 ? "BODY.PEEK[]<0.$maxBytes>" : 'BODY.PEEK[]';
        $ergebnis = [];
        foreach ($this->befehl(['UID', 'FETCH', implode(',', array_map('intval', $uids)), "(UID $teil)"]) as $a) {
            if (preg_match('/^\* \d+ FETCH/', $a['text']) && preg_match('/UID (\d+)/', $a['text'], $m) && isset($a['lit'][0])) {
                $ergebnis[(int) $m[1]] = $a['lit'][0];
            }
        }
        return $ergebnis;
    }

    /** Kopfzeilen und Gelesen-Status für Listen, ohne etwas zu markieren. @return array<int, array{kopf:string, gelesen:bool}> */
    public function uidKoepfe(array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $ergebnis = [];
        foreach ($this->befehl(['UID', 'FETCH', implode(',', array_map('intval', $uids)), '(UID FLAGS BODY.PEEK[HEADER])']) as $a) {
            if (preg_match('/^\* \d+ FETCH/', $a['text']) && preg_match('/UID (\d+)/', $a['text'], $m) && isset($a['lit'][0])) {
                $ergebnis[(int) $m[1]] = ['kopf' => $a['lit'][0], 'gelesen' => preg_match('/FLAGS \([^)]*\\Seen\b/i', $a['text']) === 1];
            }
        }
        return $ergebnis;
    }

    /** Setzt \Seen; der Ordner muss mit SELECT (nicht EXAMINE) gewählt sein. */
    public function uidGelesen(int $uid): void
    {
        $this->befehl(['UID', 'STORE', (string) $uid, '+FLAGS.SILENT', '(\\Seen)']);
    }

    public function uidVerschiebe(int $uid, string $zielPfad): bool
    {
        try {
            $this->befehl(['UID', 'MOVE', (string) $uid, self::arg($zielPfad)]);
            return true;
        } catch (ImapFehler) {
            // Server ohne MOVE: kopieren, als gelöscht markieren, entfernen
        }
        $this->befehl(['UID', 'COPY', (string) $uid, self::arg($zielPfad)]);
        $this->befehl(['UID', 'STORE', (string) $uid, '+FLAGS.SILENT', '(\\Deleted)']);
        try {
            $this->befehl(['UID', 'EXPUNGE', (string) $uid]);
        } catch (ImapFehler) {
            $this->befehl(['EXPUNGE']);
        }
        return true;
    }

    public function anhaengen(string $pfad, string $roh, array $flags = ['\\Seen']): void
    {
        $this->befehl(['APPEND', self::arg($pfad), '(' . implode(' ', $flags) . ')', new ImapLiteral($roh)]);
    }

    // IMAP-Datum für SINCE, immer mit englischem Monatsnamen
    public static function datum(int $zeit): string
    {
        $monate = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return gmdate('j', $zeit) . '-' . $monate[(int) gmdate('n', $zeit) - 1] . '-' . gmdate('Y', $zeit);
    }
}
