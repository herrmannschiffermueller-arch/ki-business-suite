<?php
// Profilbild: Hochladen, verschlüsselte Ablage, Metadaten entfernt, nur eigene Organisation
$pdo = Db::get();
[$orgP, $benP] = testOrg($pdo, 'profil', null);
[$orgQ] = testOrg($pdo, 'profil-zwei', null);

// Kleines JPEG mit EXIF-Block (APP1) von Hand: SOI, APP0 (JFIF), APP1 (Exif mit „GPS-Geheim“), dann ein gültiges Bild
$mini = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wAALCAAgACABAREA/8QAFAABAAAAAAAAAAAAAAAAAAAAA//EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AN//Z');
$exif = "\xFF\xE1" . pack('n', 2 + strlen("Exif\0\0GPS-Geheim")) . "Exif\0\0GPS-Geheim";
$jpeg = substr($mini, 0, 20) . $exif . substr($mini, 20);
$tmp = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($tmp, $jpeg);
$groesse = @getimagesize($tmp);
pruefe($groesse !== false && $groesse[0] === 32, 'Testbild ist ein gültiges JPEG mit 32 Pixeln');

Profilbild::hochladen($pdo, $orgP, $benP, ['name' => 'ich.jpg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($jpeg)], false);
$b = (new Benutzer($pdo, $orgP))->nachId($benP);
$liste = (new Benutzer($pdo, $orgP))->liste();
pruefe(preg_match('/^[a-f0-9]{32}\.bin$/', (string)$liste[0]['profilbild']) === 1, 'Dateiname zufällig, beim Benutzer gespeichert');
$datei = Profilbild::ordner() . '/' . $liste[0]['profilbild'];
$roh = (string)file_get_contents($datei);
pruefe(str_starts_with($roh, 'kbs1:' . $orgP . ':') && !str_contains($roh, 'JFIF'), 'Bild liegt verschlüsselt auf dem Server');
$geladen = Profilbild::laden($pdo, $orgP, $benP);
pruefe($geladen !== null && $geladen[1] === 'image/jpeg' && @getimagesizefromstring($geladen[0]) !== false, 'Bild wird entschlüsselt als JPEG geliefert');
pruefe(!str_contains($geladen[0], 'GPS-Geheim') && !str_contains($geladen[0], 'Exif'), 'EXIF-Metadaten sind entfernt');
pruefe(Profilbild::laden($pdo, $orgQ, $benP) === null, 'Andere Organisation bekommt das Bild nicht');

// Ersetzen löscht die alte Datei, Entfernen ebenso
file_put_contents($tmp, $mini);
Profilbild::hochladen($pdo, $orgP, $benP, ['name' => 'neu.jpg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($mini)], false);
pruefe(!is_file($datei), 'Altes Bild wird beim Ersetzen gelöscht');
$neu = Profilbild::ordner() . '/' . (new Benutzer($pdo, $orgP))->liste()[0]['profilbild'];
Profilbild::entfernen($pdo, $orgP, $benP);
pruefe(!is_file($neu) && (new Benutzer($pdo, $orgP))->liste()[0]['profilbild'] === null, 'Entfernen löscht Bild und Verweis');

// Ungültige Dateien
file_put_contents($tmp, '<?php echo 1;');
erwarteFehler(fn() => Profilbild::hochladen($pdo, $orgP, $benP, ['name' => 'x.jpg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 13], false), 'PNG-, JPG- oder WebP', 'Keine Bilddatei abgelehnt');
erwarteFehler(fn() => Profilbild::hochladen($pdo, $orgP, $benP, ['name' => 'x.jpg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0], false), 'zu groß', 'Zu große Datei abgelehnt');
erwarteFehler(fn() => Profilbild::hochladen($pdo, $orgP, $benP, null, false), 'auswählen', 'Ohne Datei: Hinweis');
@unlink($tmp);

// Metadaten aus PNG und WebP
$png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . str_repeat("\0", 13) . "\0\0\0\0" . pack('N', 8) . 'tEXtGeheim!!' . "\0\0\0\0" . pack('N', 0) . 'IEND' . "\0\0\0\0";
pruefe(!str_contains(Profilbild::ohneMetadaten($png, 'image/png'), 'Geheim'), 'PNG-Textblöcke werden entfernt');
$webp = 'RIFF' . pack('V', 4 + 18 + 16) . 'WEBP' . 'VP8X' . pack('V', 10) . "\x0C" . str_repeat("\0", 9) . 'EXIF' . pack('V', 8) . 'GPS-Hier';
$ohne = Profilbild::ohneMetadaten($webp, 'image/webp');
pruefe(!str_contains($ohne, 'GPS-Hier') && (ord($ohne[20]) & 0x0C) === 0 && unpack('V', substr($ohne, 4, 4))[1] === strlen($ohne) - 8, 'WebP-EXIF entfernt, Merker und Länge angepasst');

// Darstellung: Bild oder Initialen
pruefe(str_contains(profilbildHtml(['id' => 5, 'name' => 'Erika Muster', 'profilbild' => null], 'size-7'), '>EM<'), 'Ohne Bild: Initialen');
pruefe(str_contains(profilbildHtml(['id' => 5, 'name' => 'Erika Muster', 'profilbild' => 'abcdef12' . str_repeat('0', 24) . '.bin'], 'size-7'), 'rounded-full'), 'Mit Bild: rundes Bild');
