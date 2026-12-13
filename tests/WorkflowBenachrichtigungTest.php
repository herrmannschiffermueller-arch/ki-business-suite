<?php
// Workflow-Schritt „Interne Benachrichtigung“
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wb-a');
[, $fremdId] = testOrg($pdo, 'wb-b');
$ben = new Benutzer($pdo, $org);
$admin = $ben->nachId($adminId);
$zweiId = $ben->einladen(['name' => 'Zoe', 'email' => 'zoe@wb.test', 'benutzername' => 'zoe-wb'], 'admin', (new Organisationen($pdo))->nachId($org), 'u', fn() => null);
$wd = new WorkflowDefinitionen($pdo, $org);
$e = new WorkflowEngine($pdo, $org);
$post = [];
Mail::$abfangen = function (string $an, array $m) use (&$post): void { $post[] = [$an, $m]; };
$s = ['typ' => 'benachrichtigung', 'empfaenger_id' => (string)$zweiId, 'betreff' => 'Start {lauf}', 'text' => 'Bitte ansehen: {ausloeser}'];
$d = $wd->nachId($wd->speichern(null, ['name' => 'N', 'bereich' => 'crm', 'ausloeser' => 'manuell', 'parameter' => ['name' => 'Los'], 'schritte' => [$s]], $admin));
$id = $e->ausloesen($d, 1, null);
pruefe($post === [] && str_contains($e->lauf($id)['schritte'][0]['vorschau'], 'Zoe'), 'Benachrichtigung: Auslösen sendet nichts, Vorschau nennt die Person');
$e->ausfuehren($id, $admin, 'Admin');
pruefe(count($post) === 1 && $post[0][0] === 'zoe@wb.test' && $post[0][1]['betreff'] === 'Start 1' && str_contains($post[0][1]['text'], 'Bitte ansehen: Los')
    && str_contains($post[0][1]['knopf']['url'], 'eigener-lauf.php') && str_contains($post[0][1]['knopf']['url'], 'id=' . $id), 'Benachrichtigung: Mail mit Link zum Lauf');
$p = fn(array $schritt, string $a = 'manuell', string $bereich = 'crm') => $wd->pruefen(['name' => 'N', 'bereich' => $bereich, 'ausloeser' => $a, 'parameter' => ['name' => 'Los'], 'schritte' => [$schritt]]);
erwarteFehler(fn() => $p(['empfaenger_id' => (string)$fremdId] + $s), 'Empfänger', 'Benachrichtigung: fremder Benutzer');
erwarteFehler(fn() => $p(['empfaenger_id' => ''] + $s), 'Empfänger', 'Benachrichtigung: Empfänger Pflicht');
$mitId = $ben->einladen(['name' => 'Max', 'email' => 'max@wb.test', 'benutzername' => 'max-wb'], 'mitglied', (new Organisationen($pdo))->nachId($org), 'u', fn() => null);
$ps = ['typ' => 'benachrichtigung', 'empfaenger_id' => (string)$mitId, 'betreff' => 'Frist', 'text' => '{name}'];
erwarteFehler(fn() => $p($ps, 'personal_frist', 'personal'), 'Administrator', 'Benachrichtigung: Personaldaten nur an Administratoren');
// Rolle geht nach dem Auslösen verloren
$mid = (new Personal($pdo, $org))->mitarbeiterSpeichern(null, ['vorname' => 'A', 'nachname' => 'B', 'eintritt' => date('Y-m-d'), 'arbeitstage' => [1], 'urlaubstage' => '30', 'vertragsart' => 'unbefristet']);
$pd = $wd->nachId($wd->speichern(null, ['name' => 'P', 'bereich' => 'personal', 'ausloeser' => 'personal_frist', 'schritte' => [['empfaenger_id' => (string)$zweiId] + $ps]], $admin));
$id = $e->ausloesen($pd, $mid, null, 'probe:' . date('Y-m-d'));
$ben->setzeRolleUndStatus($zweiId, 'mitglied', true);
$post = [];
$e->ausfuehren($id, $admin, 'Admin');
pruefe($post === [] && $e->lauf($id)['schritte'][0]['status'] === 'fehler' && str_contains($e->lauf($id)['schritte'][0]['meldung'], 'Administrator'), 'Benachrichtigung: verlorene Rolle sendet nicht');
$ben->setzeRolleUndStatus($zweiId, 'mitglied', false);
$id = $e->ausloesen($d, 2, null);
$e->ausfuehren($id, $admin, 'Admin');
pruefe($post === [] && str_contains($e->lauf($id)['schritte'][0]['meldung'], 'nicht mehr aktiv'), 'Benachrichtigung: inaktive Person sendet nicht');
Mail::$abfangen = null;

// Katalog: ohne App, nicht für den KI-Assistenten
pruefe(WorkflowKatalog::SCHRITTE['benachrichtigung']['app'] === null && !empty(WorkflowKatalog::SCHRITTE['benachrichtigung']['ohne_agent']), 'Benachrichtigung: keine App nötig, nicht für den KI-Assistenten');
// Betreff: eine Zeile, höchstens 190 Zeichen; Versandfehler und fehlende Adresse
$ben->setzeRolleUndStatus($zweiId, 'mitglied', true);
$lang = $wd->nachId($wd->speichern(null, ['name' => 'L', 'bereich' => 'crm', 'ausloeser' => 'manuell', 'parameter' => ['name' => str_repeat('x', 80)],
    'schritte' => [['betreff' => "Eins\r\nBcc: boese@wb.test {ausloeser} {ausloeser} {ausloeser}"] + $s]], $admin));
$post = [];
Mail::$abfangen = function (string $an, array $m) use (&$post): void { $post[] = [$an, $m]; };
$id = $e->ausloesen($lang, 1, null);
$e->ausfuehren($id, $admin, 'Admin');
$betreff = $post[0][1]['betreff'] ?? '';
pruefe(str_starts_with($betreff, 'Eins Bcc:') && !preg_match('/[\r\n]/', $betreff) && mb_strlen($betreff) === 190
    && $e->lauf($id)['schritte'][0]['meldung'] === 'Benachrichtigung an Zoe gesendet: ' . $betreff, 'Benachrichtigung: Betreff einzeilig und gekürzt, Meldung');
Mail::$abfangen = function (): void { throw new RuntimeException('SMTP weg'); };
$id = $e->ausloesen($d, 3, null);
$logAlt = ini_set('error_log', sys_get_temp_dir() . '/kbs-test-error.log');
$e->ausfuehren($id, $admin, 'Admin');
ini_set('error_log', (string)$logAlt);
$z = $e->lauf($id);
pruefe($z['status'] === 'fehler' && $z['schritte'][0]['meldung'] === 'Die Benachrichtigung konnte nicht gesendet werden.', 'Benachrichtigung: Versandfehler');
$post = [];
Mail::$abfangen = function (string $an, array $m) use (&$post): void { $post[] = [$an, $m]; };
$pdo->prepare('UPDATE kbs_benutzer SET email = ? WHERE id = ? AND org_id = ?')->execute([Tresor::zu($org, ''), $zweiId, $org]);
$e->ausfuehren($id, $admin, 'Admin');
pruefe($post === [] && str_contains($e->lauf($id)['schritte'][0]['meldung'], 'hat keine E-Mail-Adresse'), 'Benachrichtigung: ohne Adresse sendet nichts');
Mail::$abfangen = null;
