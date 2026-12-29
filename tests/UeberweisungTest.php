<?php
// Überweisungen vorbereiten: Rechte, IBAN-Vorrang, festgeschriebener Betrag, Sperre der Rechnung und des Lieferanten
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'ue-kern', 'euer', ['iban' => 'DE89370400440532013000']);
[$fremd, $fremdAdmin] = testOrg($pdo, 'ue-fremd', 'euer', ['iban' => 'DE89370400440532013000']);
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$mitglied = ['id' => $adminId + 100000, 'rolle' => 'benutzer'];
$wirft = function (callable $f): string {
    try {
        $f();
        return '';
    } catch (EingabeFehler $e) {
        return $e->getMessage();
    }
};
$lid = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Zahl & Söhne GmbH', 'iban' => 'DE02500105170137075030']);
$er = new Eingangsrechnungen($pdo, $org);
$u = new Ueberweisungen($pdo, $org);
$d = ['kontakt_id' => $lid, 'rechnungsnummer' => 'R-1', 'datum' => '2026-11-12', 'netto' => '100,00', 'ust_satz' => '19', 'skonto_prozent' => '2', 'skonto_tage' => '14',
    'iban' => 'DE02120300000000202051'];
$freigeben = function (array $daten, ?int $id = null) use ($er): int {
    $id = $er->speichern($id, $daten);
    $er->statusSetzen($id, 'geprueft');
    $er->statusSetzen($id, 'freigegeben');
    return $id;
};
$id = $freigeben($d);

pruefe(str_contains($wirft(fn() => $u->vorbereiten($id, $mitglied, '2026-11-20')), 'Administrator'), 'Nicht-Admin darf nicht vorbereiten');
$v = $u->vorschau($id, '2026-11-20');
pruefe($v['iban'] === 'DE02120300000000202051' && $v['iban_quelle'] === 'rechnung' && $v['abweichung'] === true, 'Rechnungs-IBAN hat Vorrang, Abweichung wird gemeldet');
pruefe($v['betrag_cent'] === 11662 && !$v['skonto_abgelaufen'] && !$v['lastschrift'] && $v['zweck'] === 'R-1 vom 12.11.2026' && $v['empfaenger'] === 'Zahl & Söhne GmbH', 'Betrag mit Skonto, Zweck und Empfänger');
pruefe($u->vorschau($id, '2026-12-20')['betrag_cent'] === 11900 && $u->vorschau($id, '2026-12-20')['skonto_abgelaufen'], 'Nach der Frist ohne Skonto, mit Hinweis');
pruefe($u->vorbereitbar()[0]['id'] === $id, 'Freigegebene Rechnung steht zur Auswahl');

$uid = $u->vorbereiten($id, $admin, '2026-11-20');
$z = $u->fuerRechnung($id);
pruefe((int)$z['betrag_cent'] === 11662 && $z['status'] === 'offen' && $z['iban'] === 'DE02120300000000202051', 'Betrag und IBAN sind festgeschrieben');
pruefe(!str_contains((string)$pdo->query("SELECT HEX(iban) FROM kbs_einkauf_ueberweisungen WHERE id = $uid")->fetchColumn(), strtoupper(bin2hex('DE02120300000000202051'))), 'IBAN der Überweisung verschlüsselt');
pruefe($u->vorbereitbar() === [] && $u->offene()[0]['er_nummer'] !== null && !$u->offene()[0]['verwaist'], 'Offene Überweisung statt Auswahl');
pruefe(str_contains($wirft(fn() => $u->vorbereiten($id, $admin)), 'Überweisung'), 'Keine zweite Überweisung');
$foto = str_repeat('a', 32) . '.bin';
$pdo->prepare('UPDATE kbs_kontakte SET foto = ? WHERE id = ?')->execute([$foto, $lid]);
foreach (['Speichern' => fn() => $er->speichern($id, $d), 'Löschen' => fn() => $er->loeschen($id), 'Status' => fn() => $er->statusSetzen($id, 'erfasst'),
          'Bezahlen' => fn() => $er->bezahlen($id, date('Y-m-d'), direkt: true), 'Lieferant' => fn() => (new Kontakte($pdo, $org))->loeschen($lid)] as $name => $weg) {
    pruefe(str_contains($wirft($weg), 'Überweisung'), "Gesperrt während der Überweisung: $name");
}
pruefe($pdo->query("SELECT foto FROM kbs_kontakte WHERE id = $lid")->fetchColumn() === $foto, 'Abgewiesenes Löschen behält das Foto');
pruefe(!$pdo->inTransaction(), 'Keine Transaktion bleibt offen');
pruefe(str_contains($wirft(fn() => $u->verwerfen($uid, $mitglied)), 'Administrator'), 'Nicht-Admin darf nicht verwerfen');
pruefe($wirft(fn() => (new Ueberweisungen($pdo, $fremd))->verwerfen($uid, (new Benutzer($pdo, $fremd))->nachId($fremdAdmin))) !== '', 'Fremde Organisation kommt nicht heran');
pruefe($wirft(fn() => (new Ueberweisungen($pdo, $fremd))->vorschau($id)) !== '', 'Fremde Rechnung gibt es nicht');
$u->verwerfen($uid, $admin);
pruefe($u->fuerRechnung($id) === null && $er->speichern($id, $d) === $id, 'Verwerfen hebt die Sperre auf');
pruefe(str_contains($wirft(fn() => $u->vorbereiten($id, $admin)), 'freigegebene'), 'Nach der Änderung erst wieder freigeben');

// IBAN-Quellen und Abweisungen
$ohne = $freigeben(['iban' => '', 'rechnungsnummer' => 'R-2'] + $d);
$v = $u->vorschau($ohne, '2026-11-20');
pruefe($v['iban'] === 'DE02500105170137075030' && $v['iban_quelle'] === 'lieferant' && !$v['abweichung'], 'Ohne IBAN auf der Rechnung gilt die des Lieferanten');
$leer = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Ohne Konto']);
$r3 = $freigeben(['kontakt_id' => $leer, 'iban' => '', 'rechnungsnummer' => 'R-3'] + $d);
pruefe(str_contains($wirft(fn() => $u->vorbereiten($r3, $admin)), 'IBAN'), 'Ohne IBAN wird nichts vorbereitet');
$r4 = $freigeben(['iban' => 'DE89370400440532013000', 'rechnungsnummer' => 'R-4'] + $d);
pruefe(str_contains($wirft(fn() => $u->vorbereiten($r4, $admin)), 'eigene'), 'Die eigene IBAN ist kein Empfänger');
$r5 = $freigeben(['rechnungsnummer' => 'R-5'] + $d);
$pdo->exec("UPDATE kbs_einkauf_eingangsrechnungen SET brutto_cent = 0, netto_cent = 0 WHERE id = $r5");
pruefe(str_contains($wirft(fn() => $u->vorbereiten($r5, $admin)), 'Betrag'), 'Betrag 0 wird abgewiesen');
$r6 = $freigeben(['rechnungsnummer' => 'R-6', 'notiz' => 'Wird per Lastschrift eingezogen – nicht überweisen.'] + $d);
pruefe($u->vorschau($r6)['lastschrift'] === true, 'Lastschrift wird gemeldet');
$pdo->prepare("UPDATE kbs_organisationen SET iban = ? WHERE id = ?")->execute([Tresor::zu($org, ''), $org]);
pruefe(str_contains($wirft(fn() => $u->vorbereiten($r6, $admin)), 'Einstellungen'), 'Ohne IBAN der Organisation: Hinweis auf die Einstellungen');
$pdo->prepare("UPDATE kbs_organisationen SET iban = ? WHERE id = ?")->execute([Tresor::zu($org, 'DE89370400440532013000'), $org]);

// Verwaiste Überweisung (Rechnung nach dem Zurückspielen verschwunden): Liste bricht nicht ab, die neu erfasste wird nicht erneut vorbereitet
$r7 = $freigeben(['rechnungsnummer' => 'R-7'] + $d);
$u7 = $u->vorbereiten($r7, $admin);
$pdo->exec("DELETE FROM kbs_einkauf_eingangsrechnungen WHERE id = $r7");
$waise = array_values(array_filter($u->offene(), fn($x) => (int)$x['id'] === $u7))[0] ?? null;
pruefe($waise !== null && $waise['verwaist'] === true, 'Verwaiste Überweisung bleibt sichtbar');
$neu = $freigeben(['rechnungsnummer' => 'R-7'] + $d);
pruefe(str_contains($wirft(fn() => $u->vorbereiten($neu, $admin)), 'schon'), 'Gleiche IBAN und gleicher Zweck wie eine verwaiste Überweisung wird abgewiesen');
$u->verwerfen($u7, $admin);
pruefe($u->vorbereiten($neu, $admin) > 0, 'Nach dem Verwerfen der verwaisten geht es');

// Zwei gleichzeitige Anfragen
$r8 = $freigeben(['rechnungsnummer' => 'R-8'] + $d);
$kind = proc_open([PHP_BINARY, __DIR__ . '/sperre-kind.php', KBS_TEST_DB,
    "INSERT INTO kbs_einkauf_ueberweisungen (org_id, rechnung_id, betrag_cent, iban, empfaenger, zweck, iban_quelle, angelegt_von, angelegt_am) SELECT org_id, id, 1, '', '', '', 'rechnung', 1, NOW() FROM kbs_einkauf_eingangsrechnungen WHERE id = $r8 FOR UPDATE"], [1 => ['pipe', 'w']], $rohre);
pruefe($kind !== false && trim((string)fgets($rohre[1])) === 'bereit', 'Hilfsprozess läuft');
pruefe(str_contains($wirft(fn() => $u->vorbereiten($r8, $admin)), 'Überweisung'), 'Gleichzeitiges Vorbereiten ergibt nur eine Überweisung');
fclose($rohre[1]);
proc_close($kind);
