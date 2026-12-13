<?php
// Verschlüsselung der Daten (Tresor): Geheimtext in der Datenbank, Klartext in der App, Migration, Manipulation
$pdo = Db::get();
$roh = Db::verbinden(TEST_DB_NAME);
$roh->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]); // liest ohne Entschlüsseln
$rohWert = function (string $sql, array $p = []) use ($roh): mixed {
    $s = $roh->prepare($sql);
    $s->execute($p);
    return $s->fetchColumn();
};

[$orgT, $adminT] = testOrg($pdo, 'tresor', 'euer', ['iban' => 'DE89370400440532013000', 'steuernummer' => '203/123/45678']);
[$orgU] = testOrg($pdo, 'tresor-zwei', 'euer');

// Stammdaten und Benutzer
$name = $rohWert('SELECT name FROM kbs_organisationen WHERE id = ?', [$orgT]);
pruefe(str_starts_with($name, 'kbs1:' . $orgT . ':') && !str_contains($name, 'tresor'), 'Name der Organisation steht verschlüsselt in der Datenbank');
pruefe(str_starts_with((string)$rohWert('SELECT iban FROM kbs_organisationen WHERE id = ?', [$orgT]), 'kbs1:'), 'IBAN verschlüsselt');
pruefe((new Organisationen($pdo))->nachId($orgT)['iban'] === 'DE89370400440532013000', 'Die App liest die IBAN im Klartext');
$schluessel = (string)$rohWert('SELECT daten_schluessel FROM kbs_organisationen WHERE id = ?', [$orgT]);
pruefe(str_starts_with($schluessel, 'kek1:') && $schluessel !== $rohWert('SELECT daten_schluessel FROM kbs_organisationen WHERE id = ?', [$orgU]),
    'Jede Organisation hat einen eigenen, mit dem Hauptschlüssel verpackten Datenschlüssel');
pruefe(str_starts_with((string)$rohWert('SELECT email FROM kbs_benutzer WHERE id = ?', [$adminT]), 'kbs1:'), 'E-Mail des Benutzers verschlüsselt');
pruefe($rohWert('SELECT benutzername FROM kbs_benutzer WHERE id = ?', [$adminT]) === 'admin-tresor', 'Benutzername bleibt lesbar (Anmeldung)');

// Kontakte: Speichern, Suchen, Sortieren
$kontakte = new Kontakte($pdo, $orgT);
$kId = $kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Jürgen', 'nachname' => 'Österreicher', 'email' => 'j@oe.test', 'ort' => 'Würzburg']);
$kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Alpha Bau AG', 'ort' => 'Ansbach']);
pruefe(!str_contains((string)$rohWert('SELECT CONCAT(nachname, email, ort) FROM kbs_kontakte WHERE id = ?', [$kId]), 'Österreicher'), 'Kontaktdaten verschlüsselt');
pruefe($kontakte->nachId($kId)['nachname'] === 'Österreicher', 'Kontakt wird im Klartext gelesen');
pruefe(count($kontakte->liste('würz')) === 1 && count($kontakte->liste('OSTERR')) === 1, 'Suche findet verschlüsselte Kontakte (ohne Groß-/Kleinschreibung, Umlaute)');
pruefe(array_column($kontakte->liste(), 'firmenname')[0] === 'Alpha Bau AG', 'Kontakte nach Name sortiert');
pruefe((new Kontakte($pdo, $orgU))->liste('Österreicher') === [], 'Andere Organisation findet den Kontakt nicht');

// Beträge: verschlüsselt gespeichert, richtig summiert
$euer = new Euer($pdo, $orgT);
$konto = (int)$euer->konten()[0]['id'];
$kat = $euer->kategorieNachName('Umsatzerlöse', 'einnahme');
$bId = $euer->buchen(['datum' => date('Y') . '-03-01', 'typ' => 'einnahme', 'konto_id' => $konto, 'kategorie_id' => $kat, 'text' => 'Beratung Müller', 'brutto' => 11900, 'ust_satz' => 19]);
$euer->buchen(['datum' => date('Y') . '-03-02', 'typ' => 'einnahme', 'konto_id' => $konto, 'kategorie_id' => $kat, 'text' => 'Seminar', 'brutto' => 5950, 'ust_satz' => 19]);
pruefe(str_starts_with((string)$rohWert('SELECT brutto FROM kbs_euer_buchungen WHERE id = ?', [$bId]), 'kbs1:'), 'Buchungsbetrag verschlüsselt');
$a = $euer->auswertung((int)date('Y'));
pruefe($a['summe_einnahmen'] === 15000 && $a['umsatzsteuer'] === 2850, 'EÜR-Summen werden über die entschlüsselten Beträge gerechnet');
pruefe($euer->konten()[0]['saldo_cent'] === 17850, 'Kontosaldo über verschlüsselte Beträge');
pruefe(count($euer->liste((int)date('Y'), '', 'müller')) === 1, 'Suche im verschlüsselten Buchungstext');

// Gleicher Klartext, verschiedene Geheimtexte (zufälliger IV)
pruefe(Tresor::zu($orgT, 'gleich') !== Tresor::zu($orgT, 'gleich'), 'Gleicher Text ergibt jedes Mal anderen Geheimtext');
pruefe(Tresor::auf(Tresor::zu($orgU, 'Hallo Welt')) === 'Hallo Welt', 'Ver- und Entschlüsseln hin und zurück');
pruefe(Tresor::zu($orgT, '') === '' && Tresor::zu($orgT, null) === null, 'Leere Werte bleiben leer');

// Manipulation fällt auf
$g = Tresor::zu($orgT, 'Betrag 100');
$kaputt = substr($g, 0, -6) . (substr($g, -6, 1) === 'A' ? 'B' : 'A') . substr($g, -5);
try {
    Tresor::auf($kaputt);
    pruefe(false, 'Veränderter Geheimtext wird erkannt');
} catch (RuntimeException) {
    pruefe(true, 'Veränderter Geheimtext wird erkannt');
}
$fremd = preg_replace('/^kbs1:\d+:/', 'kbs1:' . $orgU . ':', $g);
try {
    Tresor::auf($fremd);
    pruefe(false, 'Geheimtext lässt sich nicht einer anderen Organisation unterschieben');
} catch (RuntimeException) {
    pruefe(true, 'Geheimtext lässt sich nicht einer anderen Organisation unterschieben');
}

// Migration: Klartext aus der Zeit vor der Verschlüsselung wird nachträglich verschlüsselt
$roh->prepare("UPDATE kbs_kontakte SET nachname = 'Altbestand', notiz = 'alte Notiz' WHERE id = ?")->execute([$kId]);
pruefe($kontakte->nachId($kId)['nachname'] === 'Altbestand', 'Unverschlüsselter Altbestand bleibt lesbar');
pruefe(Tresor::migrieren($pdo) >= 1, 'Migration verschlüsselt den Altbestand');
pruefe(str_starts_with((string)$rohWert('SELECT nachname FROM kbs_kontakte WHERE id = ?', [$kId]), 'kbs1:')
    && $kontakte->nachId($kId)['notiz'] === 'alte Notiz', 'Nach der Migration verschlüsselt und weiter lesbar');
pruefe(Tresor::migrieren($pdo) === 0, 'Migration ist wiederholbar (nichts mehr zu tun)');

// Ohne Hauptschlüssel ist nichts lesbar: Geheimtext enthält keinen Klartext
$alles = implode(' ', $roh->query('SELECT CONCAT_WS(\' \', vorname, nachname, email, ort, notiz) FROM kbs_kontakte WHERE org_id = ' . $orgT)->fetchAll(PDO::FETCH_COLUMN));
pruefe(!preg_match('/Jürgen|Würzburg|Alpha|Ansbach|alte Notiz/u', $alles), 'Rohdaten der Kontakte enthalten keinen Klartext');
