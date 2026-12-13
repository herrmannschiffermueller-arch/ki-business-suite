<?php
// Wissensdatenbank: Tabellen, Verschlüsselung, Mandanten, Nachrüsten und Export
$pdo = Db::get();
[$org] = testOrg($pdo, 'wiss-schema');
[$fremd] = testOrg($pdo, 'wiss-fremd');
$tabellen = ['kategorien', 'artikel', 'fassungen', 'anhaenge', 'verweise', 'index', 'einstellungen', 'protokoll'];
$da = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'kbs\\_wissen\\_%'")->fetchAll(PDO::FETCH_COLUMN);
sort($da);
pruefe($da === array_map(fn($t) => 'kbs_wissen_' . $t, (function () use ($tabellen) { sort($tabellen); return $tabellen; })()), 'Alle Tabellen der Wissensdatenbank angelegt');

foreach ($da as $t) {
    $spalten = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t'")->fetchAll(PDO::FETCH_COLUMN);
    pruefe(in_array('org_id', $spalten, true), "$t hat org_id");
}
$fk = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'kbs\\_wissen\\_%' AND CONSTRAINT_TYPE = 'FOREIGN KEY'")->fetchColumn();
pruefe($fk === count($tabellen), 'Jede Tabelle hat den Fremdschlüssel auf die Organisation');

// ---------- Verschlüsselung ----------
$werte = Tresor::werteZu($org, 'kbs_wissen_fassungen', ['titel' => 'Reklamation', 'text' => 'Ablauf', 'schlagwoerter' => 'a', 'notiz' => 'n', 'rueckgabegrund' => 'g', 'zustand' => 'entwurf']);
pruefe(Tresor::istVerschluesselt($werte['titel']) && Tresor::istVerschluesselt($werte['text']) && Tresor::istVerschluesselt($werte['schlagwoerter'])
    && Tresor::istVerschluesselt($werte['notiz']) && Tresor::istVerschluesselt($werte['rueckgabegrund']) && $werte['zustand'] === 'entwurf', 'Fassungen: Textspalten verschlüsselt');
pruefe(Tresor::istVerschluesselt(Tresor::werteZu($org, 'kbs_wissen_kategorien', ['name' => 'Vertrieb'])['name']), 'Kategorienamen verschlüsselt');

// ---------- Mandantentrennung durch Kaskade ----------
$pdo->prepare("INSERT INTO kbs_wissen_kategorien (org_id, `name`, sichtbarkeit, sortierung, angelegt_am) VALUES (?, 'x', 'alle', 0, NOW())")->execute([$fremd]);
$pdo->prepare("INSERT INTO kbs_wissen_einstellungen (org_id) VALUES (?)")->execute([$fremd]);
$pdo->prepare("DELETE FROM kbs_organisationen WHERE id = ?")->execute([$fremd]);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_kategorien WHERE org_id = $fremd")->fetchColumn() === 0
    && (int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_einstellungen WHERE org_id = $fremd")->fetchColumn() === 0, 'Löschen der Organisation löscht ihre Wissensdaten');

// ---------- Nachrüsten ----------
Db::nachruesten($pdo);
Db::nachruesten($pdo);
$o = (new Organisationen($pdo))->nachId($org);
pruefe(substr_count(',' . $o['apps_aus'] . ',', ',wissen,') <= 1, 'Zweimal nachrüsten: wissen höchstens einmal in apps_aus');
pruefe(Db::SCHEMA_STAND === '2026-12-12-posteingang-1', 'Schema-Stand angehoben');
// Bestehende Organisationen ohne Wissens-Tabellen bekommen die App abgeschaltet
$pdo->exec('DROP TABLE kbs_wissen_index');
$pdo->exec('DROP TABLE kbs_wissen_protokoll');
$pdo->exec('DROP TABLE kbs_wissen_einstellungen');
$pdo->exec('DROP TABLE kbs_wissen_verweise');
$pdo->exec('DROP TABLE kbs_wissen_anhaenge');
$pdo->exec('DROP TABLE kbs_wissen_fassungen');
$pdo->exec('DROP TABLE kbs_wissen_artikel');
$pdo->exec('DROP TABLE kbs_wissen_kategorien');
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = '' WHERE id = ?")->execute([$org]);
Db::nachruesten($pdo);
$o = (new Organisationen($pdo))->nachId($org);
pruefe(in_array('wissen', Apps::aus($o['apps_aus']), true), 'Beim ersten Anlegen wird wissen für bestehende Organisationen abgeschaltet');
Db::nachruesten($pdo);
pruefe(substr_count(',' . (new Organisationen($pdo))->nachId($org)['apps_aus'] . ',', ',wissen,') === 1, 'Nochmal nachrüsten ändert nichts');

// ---------- Export ----------
$tab = (new OrgExport($pdo, $org))->tabellen();
pruefe(in_array('kbs_wissen_artikel', $tab, true) && in_array('kbs_wissen_fassungen', $tab, true) && !in_array('kbs_wissen_index', $tab, true), 'Export enthält Wissenstabellen, aber nicht den Suchindex');
