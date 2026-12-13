<?php
// Kündigung gesperrter Organisationen: nur der Betreiber, Zustand bleibt bei Rücknahme und „Löschung stoppen“ erhalten
$pdo = Db::get();
$pl = new Plattform($pdo);
$orgs = new Organisationen($pdo);
$k = new Kuendigung($pdo);
$post = [];
Mail::$abfangen = function (string $an, array $m) use (&$post): void {
    $post[] = [$an, $m];
};
$texte = function (string $adresse) use (&$post): string {
    return implode("\n", array_map(fn($p) => MailVorlage::text($p[1]), array_filter($post, fn($p) => $p[0] === $adresse)));
};
$status = fn(int $org): string => (string)$pdo->query("SELECT freigabe_status FROM kbs_organisationen WHERE id = $org")->fetchColumn();
$t = fn(string $zeit): int => (int)strtotime($zeit);
$gemerkt = fn(int $id): int => (int)$pdo->query("SELECT vorher_gesperrt FROM kbs_kuendigungen WHERE id = $id")->fetchColumn();

$fremde = $pdo->query('SELECT id, vertragsende FROM kbs_kuendigungen WHERE offen = 1')->fetchAll(PDO::FETCH_KEY_PAIR);
$pdo->exec("UPDATE kbs_kuendigungen SET vertragsende = '2099-12-31' WHERE offen = 1");
$meine = [];
$kunde = function (string $kuerzel, string $stand = 'gesperrt') use ($pdo, &$meine): int {
    [$org] = testOrg($pdo, $kuerzel);
    $meine[] = $org;
    Apps::paketeSpeichern($pdo, $org, ['finanzen']);
    $pdo->prepare("UPDATE kbs_organisationen SET freigegeben_am = '2026-01-10 09:00:00', freigabe_status = ? WHERE id = ?")->execute([$stand, $org]);
    return $org;
};
$erfassen = fn(int $org): array => $k->erfassen($org, '2026-12-05', null, '', $t('2026-12-05 10:00:00'));

$org = $kunde('kg-a');
pruefe($k->moeglich($orgs->nachId($org)) !== null && $k->moeglich($orgs->nachId($org), true) === null, 'Gesperrt: nur der Betreiber kann kündigen');
$neu = $erfassen($org);
$kundenText = $texte('admin@kg-a.test');
pruefe(str_contains($kundenText, 'gesperrt') && !str_contains($kundenText, 'wie gewohnt') && !str_contains($kundenText, 'Apps & Kosten'),
    'Bestätigung verspricht keine Nutzung bis zum Vertragsende');
$k->lauf($t('2027-01-01 05:00:00'));
pruefe($status($org) === 'beendet' && $gemerkt((int)$neu['id']) === 1, 'Beim Vertragsende wird der Zustand gemerkt');
$post = [];
$k->stoppen((int)$neu['id'], $t('2027-01-02 10:00:00'));
pruefe($status($org) === 'gesperrt', 'Stoppen lässt die Organisation gesperrt');
foreach (['Kunde' => 'admin@kg-a.test', 'Betreiber' => Freigabe::empfaenger()] as $wer => $adresse) {
    pruefe(str_contains($texte($adresse), 'bleibt gesperrt') && !str_contains($texte($adresse), 'wieder freigeschaltet'), "Mail an $wer: bleibt gesperrt");
}

$org = $kunde('kg-b');
$erfassen($org);
$post = [];
$k->zuruecknehmen($org, null, '', $t('2026-12-06 10:00:00'));
pruefe($status($org) === 'gesperrt' && str_contains($texte('admin@kg-b.test'), 'bleibt gesperrt'), 'Rücknahme vor dem Vertragsende: bleibt gesperrt');

$org = $kunde('kg-c');
$neu = $erfassen($org);
$pl->freigeben($org);
$k->lauf($t('2027-01-01 05:00:00'));
$k->stoppen((int)$neu['id'], $t('2027-01-02 10:00:00'));
pruefe($status($org) === 'freigegeben' && $gemerkt((int)$neu['id']) === 0, 'Vor dem Vertragsende entsperrt: Stoppen schaltet frei');

$org = $kunde('kg-d', 'freigegeben');
$neu = $erfassen($org);
$k->lauf($t('2027-01-01 05:00:00'));
$post = [];
$k->stoppen((int)$neu['id'], $t('2027-01-02 10:00:00'));
pruefe($status($org) === 'freigegeben' && str_contains($texte('admin@kg-d.test'), 'wieder freigeschaltet'), 'Nie gesperrt (auch ältere Zeilen mit 0): wie bisher');

Mail::$abfangen = null;
foreach ($meine as $id) {
    $pl->loeschen($id);
}
foreach ($fremde as $id => $ende) {
    $pdo->prepare('UPDATE kbs_kuendigungen SET vertragsende = ? WHERE id = ?')->execute([$ende, $id]);
}
