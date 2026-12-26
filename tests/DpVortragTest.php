<?php
// Anfangsbestände der Doppik: Übernahme ins Folgejahr als Unterschied, Ergebnis im Eigenkapital je Rechtsform,
// Wiederholung, Handeröffnung, Storno, stillgelegte Konten; das alte Jahr und die UStVA bleiben unberührt.
declare(strict_types=1);
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$k = [
    'skr03' => ['bank' => '1200', 'kasse' => '1000', 'erloes' => '8400', 'miete' => '4210', 'privat' => '1800', 'kapital' => '0880', 'gewinn' => '0860', 'verlust' => '0868', 'stamm' => '0800', 'geraet' => '0420'],
    'skr04' => ['bank' => '1800', 'kasse' => '1600', 'erloes' => '4400', 'miete' => '6310', 'privat' => '2100', 'kapital' => '2010', 'gewinn' => '2970', 'verlust' => '2978', 'stamm' => '2900', 'geraet' => '0650'],
];
foreach ($k as $rahmen => $n) {
    foreach (['GmbH', 'Einzelunternehmen'] as $form) {
        $t = "$rahmen $form";
        [$id] = testOrg($pdo, 'vt-' . $rahmen . strtolower($form), 'doppik', ['kontenrahmen' => $rahmen, 'rechtsform' => $form]);
        $org = $orgs->nachId($id);
        $jahre = new DpJahre($pdo, $id);
        if ($jahre->nachJahr(2024) === null) {
            $jahre->anlegen(2024);
        }
        $alt = $jahre->nachJahr(2024);
        $bu = new DpBuchungen($pdo, $id);
        $au = new DpAuswertung($pdo, $id);
        $satz = fn(string $d, string $soll, string $haben, int $c, ?string $us = null, ?string $uh = null) => $bu->buchen($d, 'Test',
            [['konto' => $soll, 'soll' => $c, 'ust' => $us], ['konto' => $haben, 'haben' => $c, 'ust' => $uh]]);
        $satz('2024-01-01', $n['bank'], $n['stamm'], 2500000);
        $satz('2024-02-01', $n['bank'], $n['erloes'], 119000, null, 'ust19');
        $satz('2024-03-01', $n['kasse'], $n['bank'], 20000);
        $satz('2024-04-01', $n['privat'], $n['bank'], 30000);
        $satz('2024-05-01', $n['geraet'], $n['bank'], 40000);
        $guvAlt = $au->guv((int)$alt['id']);
        $liquide = $au->liquiditaet();

        $v = new DpVortrag($pdo, $org);
        $s = $v->stand($alt);
        pruefe(!$s['gebucht'] && $s['offen'] > 0 && $s['ergebnis'] === 100000, "$t: Vorschau vor der ersten Übernahme");
        $konten = new DpKonten($pdo, $id);
        $konten->aendern((int)$konten->nachNummer($n['geraet'])['id'], 'Stillgelegt', false);
        pruefe($v->buchen((int)$alt['id']) === $s['offen'], "$t: Übernahme bucht alle offenen Konten");
        $neu = $jahre->nachJahr(2025);
        $saldo = fn(string $nr) => (int)(array_column($au->susa((int)$neu['id'])['zeilen'], 'saldo', 'nummer')[$nr] ?? 0);
        pruefe($neu !== null && $au->bilanz((int)$neu['id'])['differenz'] === 0 && $saldo('9000') === 0, "$t: Bilanz des Folgejahres ausgeglichen, 9000 aufgelöst");
        pruefe($saldo($n['geraet']) === 40000, "$t: auch ein stillgelegtes Konto wird vorgetragen");
        pruefe($saldo($n['erloes']) === 0 && $au->guv((int)$neu['id'])['ergebnis'] === 0, "$t: keine Erfolgskonten im Vortrag");
        if ($form === 'GmbH') {
            pruefe($saldo($n['gewinn']) === -100000 && $saldo($n['privat']) === 30000, "$t: Gewinn im Gewinnvortrag, Privatkonto unverändert");
        } else {
            pruefe($saldo($n['kapital']) === -70000 && $saldo($n['privat']) === 0, "$t: Gewinn und Privatentnahme im variablen Kapital");
        }
        pruefe($au->guv((int)$alt['id']) === $guvAlt && $au->liquiditaet() === $liquide, "$t: altes Jahr und liquide Mittel unverändert");
        $ustva = $au->ustva((int)$neu['id'], '2025-01-01', '2025-12-31');
        pruefe($ustva['zahllast'] === 0, "$t: UStVA des Folgejahres bleibt leer");
        $kb = (new Kassenbuch($pdo, $org))->lies(2025, (int)$konten->nachNummer($n['kasse'])['id']);
        pruefe($kb['anfang'] === 20000 && $kb['einnahmen'] === 0 && !$kb['eroeffnung_fehlt'], "$t: Kassenbuch kennt den Anfangsbestand");

        // Wiederholen ohne Änderung, dann Nachbuchung: aus dem Gewinn wird ein Verlust
        $anzahl = fn() => count($bu->journal((int)$neu['id']));
        $vorher = $anzahl();
        pruefe($v->buchen((int)$alt['id']) === 0 && $anzahl() === $vorher, "$t: zweite Übernahme bucht nichts");
        $satz('2024-12-31', $n['miete'], $n['bank'], 300000);
        pruefe($v->stand($alt)['offen'] === ($form === 'GmbH' ? 3 : 2) && $v->stand($alt)['gebucht'], "$t: nach einer Nachbuchung veraltet");
        $v->buchen((int)$alt['id']);
        pruefe($form === 'GmbH' ? $saldo($n['gewinn']) === 0 && $saldo($n['verlust']) === 200000 : $saldo($n['kapital']) === 230000, "$t: aus Gewinn wird Verlust");
        pruefe($au->bilanz((int)$neu['id'])['differenz'] === 0 && $v->stand($alt)['offen'] === 0, "$t: nach der Anpassung wieder ausgeglichen");

        // Stornierter Vortrag wird erkannt und nachgeholt
        $letzte = $bu->journal((int)$neu['id'])[0];
        $bu->stornieren((int)$letzte['id']);
        pruefe($v->stand($alt)['offen'] > 0, "$t: stornierter Vortrag fehlt wieder");
        $v->buchen((int)$alt['id']);
        pruefe($v->stand($alt)['offen'] === 0 && $au->bilanz((int)$neu['id'])['differenz'] === 0, "$t: und wird nachgeholt");

        // Eigenes Konto für das Ergebnis
        $v->setzeErgebnisKonto($alt, $n['stamm']);
        $alt = $jahre->nachJahr(2024);
        $v->buchen((int)$alt['id']);
        pruefe($saldo($n['stamm']) === -2500000 + ($form === 'GmbH' ? 200000 : 230000) && $saldo($n['verlust']) === 0 && $saldo($n['kapital']) === 0, "$t: gewähltes Eigenkapitalkonto");
        erwarteFehler(fn() => $v->setzeErgebnisKonto($alt, $n['bank']), 'Eigenkapitalkonto', "$t: Bank ist kein Eigenkapital");
        $jahre->setzeSperre((int)$neu['id'], true);
        $satz('2024-12-31', $n['miete'], $n['bank'], 100);
        erwarteFehler(fn() => $v->buchen((int)$alt['id']), 'gesperrt', "$t: gesperrtes Folgejahr lehnt den Vortrag ab");
        pruefe(!$pdo->inTransaction(), "$t: keine offene Transaktion");
    }
}

// Von Hand gebuchte Eröffnung zählt mit: es fehlt nur der Rest
[$id] = testOrg($pdo, 'vt-hand', 'doppik', ['kontenrahmen' => 'skr04', 'rechtsform' => 'GmbH']);
$jahre = new DpJahre($pdo, $id);
foreach ([2024, 2025] as $j) {
    $jahre->nachJahr($j) ?? $jahre->anlegen($j);
}
$bu = new DpBuchungen($pdo, $id);
$bu->buchen('2024-01-01', 'Einlage', [['konto' => '1800', 'soll' => 500000], ['konto' => '2900', 'haben' => 500000]]);
$bu->buchen('2025-01-01', 'Eröffnung Bank', [['konto' => '1800', 'soll' => 500000], ['konto' => '9000', 'haben' => 500000]]);
$v = new DpVortrag($pdo, $orgs->nachId($id));
$offen = array_values(array_filter($v->stand($jahre->nachJahr(2024))['zeilen'], fn($z) => $z['differenz'] !== 0));
pruefe(array_column($offen, 'nummer') === ['2900'], 'Handeröffnung: nur das fehlende Konto ist offen');
$v->buchen((int)$jahre->nachJahr(2024)['id']);
pruefe((new DpAuswertung($pdo, $id))->bilanz((int)$jahre->nachJahr(2025)['id'])['differenz'] === 0, 'Handeröffnung ergänzt, Bilanz ausgeglichen');
