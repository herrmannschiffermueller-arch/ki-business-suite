<?php
// To-Do-Liste (Werkzeuge): privat, verschlüsselt, Projektaufgaben, Eisenhower, Wiederholung, ALPEN, Pomodoro, Export
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'todo', 'euer');
[$fremdOrg, $fremdAdmin] = testOrg($pdo, 'todo-fremd', 'euer');
$mia = (new Benutzer($pdo, $org))->anlegen(['name' => 'Mia Todo', 'email' => 'mia@todo.test', 'benutzername' => 'mia-todo',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$t = new Todos($pdo, $org, $mia, true);
$a = new Todos($pdo, $org, $admin, true);
$f = new Todos($pdo, $fremdOrg, $fremdAdmin, true);
$heute = date('Y-m-d');
$in = fn(int $tage): string => date('Y-m-d', strtotime("$tage days"));

// ---------- Anlegen, Verschlüsselung, Privatheit ----------
$r = $t->anlegen(['titel' => ' Geheimes  Angebot ', 'notiz' => "Zeile 1\r\nZeile 2", 'faellig_am' => $in(1), 'wichtig' => '1', 'dauer_min' => '45']);
$x = $t->laden($r);
pruefe($x['titel'] === 'Geheimes Angebot' && $x['notiz'] === "Zeile 1\nZeile 2" && $x['dauer_min'] === 45 && $x['quadrant'] === 1, 'Angelegt: getrimmt, wichtig und bald fällig = „Sofort erledigen“');
$id = (int)substr($r, 1);
$roh = $pdo->query("SELECT CONCAT('#', titel), CONCAT('#', notiz) FROM kbs_todos WHERE id = $id")->fetch(PDO::FETCH_NUM);
pruefe(count(array_filter($roh, fn($s) => str_starts_with($s, '#' . Tresor::PRAEFIX))) === 2, 'Titel und Notiz verschlüsselt gespeichert');
foreach ([[$a, 'Administrator derselben Organisation'], [$f, 'Fremde Organisation']] as [$anderer, $wer]) {
    erwarteFehler(fn() => $anderer->laden($r), 'gibt es nicht', "$wer: nicht lesbar");
    erwarteFehler(fn() => $anderer->speichern($r, ['titel' => 'x']), 'gibt es nicht', "$wer: nicht änderbar");
    erwarteFehler(fn() => $anderer->erledigen($r), 'gibt es nicht', "$wer: nicht abhakbar");
    erwarteFehler(fn() => $anderer->loeschen($r), 'gibt es nicht', "$wer: nicht löschbar");
    pruefe($anderer->liste() === [] && $anderer->fuerAssistent() === [] && $anderer->faelligAnzahl() === 0, "$wer: weder Liste noch Assistent noch Zähler");
}
erwarteFehler(fn() => $t->anlegen(['titel' => '  ']), 'Titel', 'Titel ist Pflicht');
erwarteFehler(fn() => $t->anlegen(['titel' => 'x', 'dauer_min' => '3']), 'Dauer', 'Dauer mindestens 5 Minuten');
erwarteFehler(fn() => $t->anlegen(['titel' => 'x', 'wiederholung' => 'taeglich']), 'Fälligkeitsdatum', 'Wiederholung nur mit Fälligkeit');
erwarteFehler(fn() => $t->laden('e0'), 'gibt es nicht', 'Ungültige Kennung');

// ---------- Eisenhower ----------
$spaet = $t->anlegen(['titel' => 'Später', 'faellig_am' => $in(3)]);
pruefe(!$t->laden($spaet)['dringend'] && $t->laden($spaet)['quadrant'] === 4, 'In drei Tagen fällig ist noch nicht dringend');
$t->quadrant($spaet, 3);
pruefe($t->laden($spaet)['quadrant'] === 3, '„dringend“ lässt sich übersteuern');
$t->speichern($spaet, ['faellig_am' => $in(10)]);
pruefe($t->laden($spaet)['quadrant'] === 4, 'Neue Fälligkeit hebt die Übersteuerung auf');
$t->quadrant($spaet, 2);
pruefe($t->matrix()[2][0]['ref'] === $spaet && $pdo->query('SELECT dringend FROM kbs_todos WHERE id = ' . (int)substr($spaet, 1))->fetchColumn() === null,
    'Passt „dringend“ zur Fälligkeit, bleibt es automatisch');

// ---------- Wiederholung ----------
pruefe(Todos::naechsteFaelligkeit('2027-01-31', 'monatlich', 31, '2027-01-01') === '2027-02-28'
    && Todos::naechsteFaelligkeit('2027-02-28', 'monatlich', 31, '2027-02-28') === '2027-03-31'
    && Todos::naechsteFaelligkeit('2028-02-29', 'jaehrlich', 29, '2028-03-01') === '2029-02-28'
    && Todos::naechsteFaelligkeit('2027-01-04', 'woechentlich', 4, '2027-01-20') === '2027-01-25', 'Nächster Termin: Monatsende, Schaltjahr, Überfälliges rückt nach heute');
$w = $t->anlegen(['titel' => 'Bericht', 'faellig_am' => $heute, 'wiederholung' => 'woechentlich', 'wichtig' => '1']);
$vorher = count($t->liste());
$t->erledigen($w);
$t->erledigen($w);
$neu = array_values(array_filter($t->liste(), fn($y) => $y['titel'] === 'Bericht'));
pruefe(count($t->liste()) === $vorher && count($neu) === 1 && $neu[0]['faellig_am'] === $in(7) && $neu[0]['wiederholung'] === 'woechentlich' && $neu[0]['wichtig'],
    'Abhaken erzeugt genau eine Folgeaufgabe');
$t->erledigen($w, false);
$t->erledigen($w);
pruefe(count(array_filter($t->liste(), fn($y) => $y['titel'] === 'Bericht')) === 1, 'Erneutes Abhaken erzeugt keine zweite Folge');

// ---------- Projektaufgaben ----------
$proj = new Projekte($pdo, $org);
$projektId = $proj->speichern(null, ['name' => 'Umbau', 'status' => 'aktiv']);
$meine = $proj->aufgabeSpeichern(null, ['projekt_id' => $projektId, 'titel' => 'Plan zeichnen', 'zustaendig_id' => $mia, 'prioritaet' => 'hoch', 'faellig_am' => $heute]);
$andere = $proj->aufgabeSpeichern(null, ['projekt_id' => $projektId, 'titel' => 'Fremde Sache', 'zustaendig_id' => $admin]);
$p = $t->laden("p$meine");
pruefe($p['titel'] === 'Plan zeichnen' && $p['projekt'] === 'Umbau' && $p['quadrant'] === 1, 'Zugewiesene Projektaufgabe erscheint mit, hohe Priorität = wichtig');
pruefe(in_array("p$meine", array_column($t->liste(), 'ref'), true) && !in_array("p$andere", array_column($t->liste(), 'ref'), true), 'Nur eigene Zuständigkeiten in der Liste');
pruefe($t->faelligAnzahl() === $t->faelligAnzahl(false) + 1, 'Zähler nimmt fällige Projektaufgaben mit');
foreach (['erledigen', 'starten', 'zeitBuchen'] as $weg) {
    erwarteFehler(fn() => $weg === 'starten' ? $t->starten('arbeit', "p$andere") : $t->$weg("p$andere"), 'gibt es nicht', "Fremde Projektaufgabe: $weg abgelehnt");
}
erwarteFehler(fn() => $t->speichern("p$andere", ['wichtig' => 1]), 'gibt es nicht', 'Fremde Projektaufgabe: nicht änderbar');
erwarteFehler(fn() => $t->planen("p$andere", $heute), 'gibt es nicht', 'Fremde Projektaufgabe: nicht planbar');
$ohne = new Todos($pdo, $org, $mia, false);
erwarteFehler(fn() => $ohne->erledigen("p$meine"), 'gibt es nicht', 'Ohne App „Projekte“: keine Projektaufgaben');
pruefe(!in_array("p$meine", array_column($ohne->liste(), 'ref'), true), 'Ohne App „Projekte“: nicht in der Liste');
$t->speichern("p$meine", ['dauer_min' => '60', 'titel' => 'Umbenannt']);
pruefe($t->laden("p$meine")['dauer_min'] === 60 && $t->laden("p$meine")['titel'] === 'Plan zeichnen' && $t->laden("p$meine")['wichtig'], 'Dauer ja, Titel bleibt aus dem Projekt');
erwarteFehler(fn() => $t->loeschen("p$meine"), 'im Projekt', 'Projektaufgaben nicht löschbar');

// ---------- ALPEN ----------
$t->einstellungenSpeichern(['arbeitsstunden' => '2', 'pomodoro' => '25', 'kurz' => '5', 'lang' => '15', 'takt' => '2']);
$t->planen($r, $heute);
$t->planen("p$meine", $heute);
$plan = $t->plan($heute);
pruefe($plan['verplant'] === 105 && $plan['grenze'] === 72 && array_column($plan['plan'], 'ref') === [$r, "p$meine"], 'Puffer: 60 % von 2 Stunden, 105 Minuten verplant');
$t->verschieben("p$meine", -1);
pruefe(array_column($t->plan($heute)['plan'], 'ref') === ["p$meine", $r], 'Reihenfolge ändern');
$t->planen($spaet, $in(-1));
pruefe(array_column($t->plan($heute)['frueher'], 'ref') === [$spaet], 'Unerledigtes von gestern wird vorgeschlagen');
$t->planen($spaet, $heute);
pruefe($t->plan($heute)['frueher'] === [] && count($t->plan($heute)['plan']) === 3, 'Übernommen in heute');
$t->planen($spaet, null);
pruefe(count($t->plan($heute)['plan']) === 2, 'Aus dem Plan genommen');

// ---------- Pomodoro ----------
$abgelaufen = function () use ($pdo, $mia): string {
    $bis = date('Y-m-d H:i:s', time() - 1);
    $pdo->prepare('UPDATE kbs_todo_einstellungen SET laeuft_bis = ? WHERE benutzer_id = ?')->execute([$bis, $mia]);
    return $bis;
};
$lauf = $t->starten('arbeit', "p$meine");
pruefe($lauf['rest'] > 24 * 60 && $lauf['minuten'] === 25 && $t->timer()['ref'] === "p$meine", 'Timer läuft 25 Minuten');
pruefe($t->fertig($lauf['bis']) === null, 'Vor Ablauf wird nicht gezählt');
$bis = $abgelaufen();
pruefe($t->fertig($bis) === 'pause' && $t->fertig($bis) === null && $t->timer() === null, 'Nach Ablauf genau einmal gezählt, dann kurze Pause');
pruefe($t->laden("p$meine")['pomodoros'] === 1 && $t->laden("p$meine")['minuten'] === 25, 'Pomodoro und Minuten an der Aufgabe');
$t->starten('arbeit', "p$meine");
pruefe($t->fertig($abgelaufen()) === 'lang', 'Nach dem Takt folgt die lange Pause');
pruefe($t->zeitBuchen("p$meine") === 50, 'Offene Minuten ins Projekt gebucht');
$zeit = $proj->zeiten($projektId)[0];
pruefe((float)Tresor::auf($zeit['stunden']) === 0.83 && (string)Tresor::auf($zeit['text']) === 'Pomodoro: Plan zeichnen' && (int)$zeit['benutzer_id'] === $mia, 'Zeiteintrag im Projekt');
erwarteFehler(fn() => $t->zeitBuchen("p$meine"), 'keine Pomodoro-Zeit', 'Nicht doppelt buchbar');
$t->erledigen("p$meine");
pruefe($proj->aufgabe($meine)['status'] === 'erledigt' && $t->plan($heute)['erledigt'] === 1, 'Abhaken setzt die Projektaufgabe auf erledigt, bleibt im Tagesplan');

// ---------- Papierkorb ----------
$t->loeschen($r);
pruefe($t->papierkorb()[0]['ref'] === $r && !in_array($r, array_column($t->liste(), 'ref'), true) && !in_array($r, array_column($t->plan($heute)['plan'], 'ref'), true),
    'Gelöschtes liegt im Papierkorb, nicht mehr in Liste und Plan');
$t->wiederherstellen($r);
pruefe(in_array($r, array_column($t->liste(), 'ref'), true), 'Wiederhergestellt');
$t->loeschen($r);
$pdo->exec('UPDATE kbs_todos SET geloescht_am = DATE_SUB(NOW(), INTERVAL 31 DAY) WHERE id = ' . $id);
$t->aufraeumen();
pruefe($t->papierkorb() === [], 'Nach 30 Tagen endgültig weg');

// ---------- Export, Menü, Löschen ----------
$sql = fn(?int $nur, string $tabelle): int => (int)(new OrgExport($pdo, $org, $nur))->sql($tabelle)['zeilen'];
$alle = $sql(null, 'kbs_todos');
pruefe($alle > 0 && $sql($mia, 'kbs_todos') === $alle && $sql($admin, 'kbs_todos') === 0 && $sql(OrgExport::NIEMAND, 'kbs_todos') === 0 && $sql($admin, 'kbs_todo_einstellungen') === 0,
    'Export: Betreiber alle, Selbst nur eigene, Kündigung keine');
pruefe(isset(Apps::IMMER['todos']) && in_array('todos/index.php', array_column(array_column(menueGruppen(['paket' => null, 'fibu_modus' => null]), 3, 0)['werkzeuge'], 1), true),
    'Immer enthalten, Menü unter „Werkzeuge“');
(new Benutzer($pdo, $org))->loeschen($mia, $admin, (new Organisationen($pdo))->nachId($org), fn() => null);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_todos WHERE benutzer_id = $mia")->fetchColumn() === 0
    && (int)$pdo->query("SELECT COUNT(*) FROM kbs_todo_einstellungen WHERE benutzer_id = $mia")->fetchColumn() === 0, 'Benutzer gelöscht: Aufgaben und Einstellungen weg');
