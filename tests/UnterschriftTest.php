<?php
// Unterschriftbild je Benutzer: verschlüsselt abgelegt, nur für die eigene Organisation
$pdo = Db::get();
[$o, $adminId] = testOrg($pdo, 'unterschrift');
[$fremd] = testOrg($pdo, 'unterschrift-fremd');
$png = function (int $b, int $h): string {
    $teil = fn(string $art, string $daten) => pack('N', strlen($daten)) . $art . $daten . pack('N', crc32($art . $daten));
    $pfad = tempnam(sys_get_temp_dir(), 'kbs');
    file_put_contents($pfad, "\x89PNG\r\n\x1a\n" . $teil('IHDR', pack('NNCCCCC', $b, $h, 8, 2, 0, 0, 0))
        . $teil('IDAT', gzcompress(str_repeat("\0" . str_repeat("\x20", 3 * $b), $h))) . $teil('IEND', ''));
    return $pfad;
};
$datei = fn(string $pfad): array => ['tmp_name' => $pfad, 'error' => UPLOAD_ERR_OK];

pruefe(Unterschrift::tempPfad($pdo, $o, $adminId) === null, 'Ohne Bild: null');
Unterschrift::hochladen($pdo, $o, $adminId, $datei($png(300, 90)), false);
$temp = Unterschrift::tempPfad($pdo, $o, $adminId);
pruefe($temp !== null && (getimagesize($temp)[2] ?? 0) === IMAGETYPE_PNG && getimagesize($temp)[0] === 300, 'Hochgeladenes PNG kommt entschlüsselt zurück');
$name = (string)$pdo->query("SELECT unterschrift FROM kbs_benutzer WHERE id = $adminId")->fetchColumn();
$ablage = Unterschrift::ordner() . "/$name";
pruefe(is_file($ablage) && !str_starts_with((string)file_get_contents($ablage), "\x89PNG"), 'Datei liegt verschlüsselt auf der Platte');
pruefe(Unterschrift::tempPfad($pdo, $fremd, $adminId) === null, 'Fremde Organisation bekommt nichts');
$gif = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($gif, base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw=='));
erwarteFehler(fn() => Unterschrift::hochladen($pdo, $o, $adminId, $datei($gif), false), 'PNG- oder JPG', 'GIF abgelehnt');
erwarteFehler(fn() => Unterschrift::hochladen($pdo, $o, $adminId, $datei($png(2001, 10)), false), '2000 × 800', 'Zu breit abgelehnt');
Unterschrift::hochladen($pdo, $o, $adminId, $datei($png(200, 60)), false);
pruefe(!is_file($ablage), 'Neues Bild ersetzt die alte Datei');
Unterschrift::entfernen($pdo, $o, $adminId);
pruefe(Unterschrift::tempPfad($pdo, $o, $adminId) === null && (glob(Unterschrift::ordner() . '/*') ?: []) === [], 'Entfernen löscht Verweis und Datei');
