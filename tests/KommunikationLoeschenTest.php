<?php
// App „Kommunikation“: „Löschen“ verschiebt die Mail in den Papierkorb des Postfachs (Test-IMAP-Server tests/fake-imap.php)
$konto = ['benutzer' => 'a@komm.test', 'passwort' => 'x', 'adresse' => 'a@komm.test', 'imapHost' => '127.0.0.1', 'imapPort' => 993];
$prozesse = [];
$log = tempnam(sys_get_temp_dir(), 'kbs-imap');
Postfachzugriff::$imapFabrik = function (array $k) use (&$prozesse, $log) {
    $p = proc_open([PHP_BINARY, __DIR__ . '/fake-imap.php', $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $port = (int)trim((string)fgets($rohre[1]));
    $prozesse[] = [$p, $rohre];
    return new Imap('127.0.0.1', $port, $k['benutzer'], $k['passwort'], 5, "tcp://127.0.0.1:$port");
};

Kommunikation::loeschen($konto, 'eingang', 7);
$protokoll = (string)file_get_contents($log);
pruefe(preg_match('/SELECT "?INBOX"?\n.*UID MOVE 7 "?INBOX\.Trash"?/s', $protokoll) === 1, 'Posteingang: in den Papierkorb verschoben');
pruefe(!str_contains($protokoll, 'EXPUNGE'), 'Nichts endgültig gelöscht');

Kommunikation::loeschen($konto, 'gesendet', 5);
pruefe(preg_match('/SELECT "?INBOX\.Sent"?\n.*UID MOVE 5 "?INBOX\.Trash"?/s', (string)file_get_contents($log)) === 1, 'Gesendet: in den Papierkorb verschoben');

$anzahl = count($prozesse);
erwarteFehler(fn() => Kommunikation::loeschen($konto, 'eingang', 0), 'nicht', 'Ohne gültige Nummer keine Aktion');
erwarteFehler(fn() => Kommunikation::loeschen($konto, 'papierkorb', 7), 'Ordner', 'Unbekannter Ordner');
pruefe(count($prozesse) === $anzahl, 'Dafür wird das Postfach gar nicht geöffnet');

Postfachzugriff::$imapFabrik = fn(array $k) => new class extends Imap {
    public function __construct() {}
    public function verbinden(): void {}
    public function ordner(): array { return [['pfad' => 'INBOX', 'flags' => []]]; }
    public function waehle(string $pfad, bool $nurLesen): void {}
    public function uidVerschiebe(int $uid, string $zielPfad): bool { throw new RuntimeException('darf nicht verschoben werden'); }
    public function schliessen(): void {}
};
erwarteFehler(fn() => Kommunikation::loeschen($konto, 'eingang', 7), 'Papierkorb', 'Ohne Papierkorb bleibt die Mail liegen, mit verständlicher Meldung');

Postfachzugriff::$imapFabrik = null;
foreach ($prozesse as [$p]) {
    @proc_terminate($p);
    @proc_close($p);
}
