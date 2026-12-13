<?php
// Kündigung in der Oberfläche: Hilfethema des KI-Assistenten und die Angaben, die die Plattform-Verwaltung zum Vertragsende braucht
$pdo = Db::get();

$hilfe = SuiteHilfe::THEMEN['Kündigung'][1] ?? '';
pruefe(str_contains($hilfe, 'Vertrag kündigen'), 'Hilfe nennt „Vertrag kündigen“');
pruefe(str_contains($hilfe, 'zurücknehmen'), 'Hilfe nennt das Zurücknehmen');
pruefe(str_contains($hilfe, '30 Tage'), 'Hilfe nennt die 30 Tage bis zur Löschung');
pruefe((SuiteHilfe::suchen('Vertrag kündigen')[0]['thema'] ?? '') === 'Kündigung', 'Die Frage nach „Vertrag kündigen“ findet zuerst das Thema Kündigung');

// Die Liste der Plattform-Verwaltung liefert den Vertragsbeginn mit – sonst stimmte das angezeigte Ende beim Jahresvertrag nicht
[$org] = testOrg($pdo, 'kd-hilfe');
$pdo->prepare("UPDATE kbs_organisationen SET vertrag_beginn = '2026-03-02', freigegeben_am = '2026-01-10 09:00:00' WHERE id = ?")->execute([$org]);
$zeilen = array_column((new Plattform($pdo))->organisationen(), null, 'id');
pruefe(Kuendigung::beginn($zeilen[$org]) === '2026-03-02', 'Plattform-Liste: Vertragsbeginn der Organisation');
