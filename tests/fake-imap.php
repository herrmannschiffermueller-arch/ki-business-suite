<?php
declare(strict_types=1);

// Minimaler IMAP-Server für Tests: php tests/fake-imap.php <logdatei>
// Gibt die Portnummer auf der ersten Zeile aus und bedient genau eine Verbindung.

$log = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0', $fn, $fs);
$name = stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ':') + 1), "\n";
fflush(STDOUT);

$mails = [
    7 => "From: =?UTF-8?Q?M=C3=BCller?= <mueller@example.com>\r\nSubject: =?UTF-8?B?QW5nZWJvdCDDvGJlciBTZW1pbmFy?=\r\nDate: Tue, 20 Oct 2026 10:00:00 +0200\r\nMessage-ID: <abc@example.com>\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nHallo Herrmann,\r\n\r\nanbei das Angebot f=C3=BCr das Seminar.\r\n",
    5 => "From: a@example.com\r\nSubject: Alt\r\nDate: Mon, 19 Oct 2026 08:00:00 +0200\r\n\r\nAlter Text\r\n",
    // Nur direkt abrufbar (nicht in der Suche): Mail mit Anhang für AgentAnhangTest
    9 => "From: b@example.com\r\nSubject: Vertrag\r\nDate: Wed, 21 Oct 2026 08:00:00 +0200\r\nContent-Type: multipart/mixed; boundary=x1\r\n\r\n--x1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nAnbei der Vertrag.\r\n--x1\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename=\"Vertrag.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\nJVBERi0xLjQgR0VIRUlNSU5IQUxULU1BSUw=\r\n--x1--\r\n",
];

$c = stream_socket_accept($server, 15);
fwrite($c, "* OK fake ready\r\n");
$protokoll = fopen($log, 'w');
while (($zeile = fgets($c)) !== false) {
    $zeile = rtrim($zeile, "\r\n");
    // Literale in Befehlen: Fortsetzung anfordern und Bytes lesen
    while (preg_match('/\{(\d+)\}$/', $zeile, $m)) {
        fwrite($c, "+ go\r\n");
        $daten = '';
        while (strlen($daten) < (int) $m[1]) {
            $daten .= fread($c, (int) $m[1] - strlen($daten));
        }
        $zeile = preg_replace('/\{\d+\}$/', '<<' . $daten . '>>', $zeile) . rtrim((string) fgets($c), "\r\n");
    }
    fwrite($protokoll, $zeile . "\n");
    fflush($protokoll);
    [$tag, $befehl] = explode(' ', $zeile, 2) + [1 => ''];
    $b = strtoupper($befehl);
    if (str_starts_with($b, 'LOGIN')) {
        fwrite($c, str_contains($zeile, 'falsch') ? "$tag NO [AUTHENTICATIONFAILED] nope\r\n" : "$tag OK angemeldet\r\n");
    } elseif (str_starts_with($b, 'LIST')) {
        fwrite($c, "* LIST (\\HasNoChildren) \".\" \"INBOX\"\r\n* LIST (\\HasNoChildren \\Trash) \".\" \"INBOX.Trash\"\r\n* LIST (\\HasNoChildren \\Sent) \".\" \"INBOX.Sent\"\r\n$tag OK fertig\r\n");
    } elseif (str_starts_with($b, 'EXAMINE') || str_starts_with($b, 'SELECT')) {
        fwrite($c, "* 2 EXISTS\r\n* OK [UIDVALIDITY 9] gueltig\r\n* OK [UIDNEXT 8] naechste\r\n$tag OK [READ-ONLY] ok\r\n");
    } elseif (str_starts_with($b, 'UID SEARCH')) {
        fwrite($c, "* SEARCH 5 7\r\n$tag OK fertig\r\n");
    } elseif (str_starts_with($b, 'UID FETCH')) {
        preg_match('/UID FETCH ([0-9,]+)/', $zeile, $m);
        foreach (explode(',', $m[1]) as $uid) {
            if (isset($mails[(int) $uid])) {
                $roh = $mails[(int) $uid];
                fwrite($c, "* 1 FETCH (FLAGS (" . ((int) $uid === 5 ? '\\Seen' : '') . ") UID $uid BODY[]<0> {" . strlen($roh) . "}\r\n" . $roh . ")\r\n");
            }
        }
        fwrite($c, "$tag OK fertig\r\n");
    } elseif (str_starts_with($b, 'UID STORE')) {
        fwrite($c, "$tag OK markiert\r\n");
    } elseif (str_starts_with($b, 'UID MOVE')) {
        fwrite($c, "$tag OK verschoben\r\n");
    } elseif (str_starts_with($b, 'APPEND')) {
        fwrite($c, "$tag OK angehaengt\r\n");
    } elseif (str_starts_with($b, 'LOGOUT')) {
        fwrite($c, "* BYE\r\n$tag OK tschuess\r\n");
        break;
    } else {
        fwrite($c, "$tag BAD unbekannt\r\n");
    }
}
