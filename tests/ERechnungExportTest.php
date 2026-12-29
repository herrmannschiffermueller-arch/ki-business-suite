<?php
// E-Rechnung im Datenexport und in der Datensicherung
$pdo = Db::get();
[$o, $admin] = testOrg($pdo, 'exml', 'euer', ['steuernummer' => '1/2/3']);
$pdo->exec("UPDATE kbs_organisationen SET telefon = '09861 1', iban = 'DE89370400440532013000' WHERE id = $o");
$kunde = (new Kontakte($pdo, $o))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Export AG', 'strasse' => 'Platz 2', 'plz' => '10115', 'ort' => 'Berlin',
    'email' => 'k@export.test', 'erechnung' => '1']);
$rech = new Rechnungen($pdo, $o);
$id = $rech->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => date('Y-m-d')], [['text' => 'A', 'menge' => '1', 'einzelpreis' => '10', 'ust_satz' => 19]]);
$rech->stellen($id);
$r = $rech->nachId($id);

$zipPfad = tempnam(sys_get_temp_dir(), 'kbs');
$u = (new OrgExport($pdo, $o))->zipSchreiben($zipPfad);
// Einträge ohne ZIP-Erweiterung lesen (lokale Köpfe, deflate)
$roh = (string)file_get_contents($zipPfad);
unlink($zipPfad);
$eintrag = function (string $name) use ($roh): string {
    for ($i = 0; substr($roh, $i, 4) === "PK\x03\x04"; $i += 30 + $k['n'] + $k['e'] + $k['c']) {
        $k = unpack('Vsig/vv/vf/vm/vt/vd/Vcrc/Vc/Vu/vn/ve', substr($roh, $i, 30));
        if (substr($roh, $i + 30, $k['n']) === $name) {
            $daten = substr($roh, $i + 30 + $k['n'] + $k['e'], $k['c']);
            return $k['m'] === 8 ? (string)gzinflate($daten) : $daten;
        }
    }
    return '';
};
$xml = $eintrag('rechnungen-xml/' . Rechnungen::dateiname($r, 'xml'));
$liesmich = $eintrag('LIESMICH.txt');
pruefe($xml === $r['e_xml'] && str_starts_with($xml, '<?xml'), 'Export enthält die XRechnung entschlüsselt');
pruefe(str_contains($liesmich, 'rechnungen-xml/'), 'LIESMICH erklärt den Ordner');

$s = new Datensicherung($pdo, $o);
$stand = $s->sichern('Admin', zeit: time() - 100);
$pdo->exec("UPDATE kbs_rechnungen SET e_stand = NULL, e_xml = NULL WHERE id = $id");
$s->zurueckspielen($stand['datei'], 'Admin', $admin);
$n = $rech->nachId($id);
pruefe($n['e_xml'] === $r['e_xml'] && $n['e_stand'] === $r['e_stand'], 'Zurückspielen erhält Stammdatenstand und XML');
Datensicherung::fortsetzen($o);
