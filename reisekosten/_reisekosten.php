<?php
/** Gemeinsamer Anfang und Bausteine der Seiten der App „Reisekosten“. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$app = 'reisekosten';
$orgId = (int)$ich['org_id'];
$istAdmin = $ich['benutzer']['rolle'] === 'admin';
$reisen = new Reisen(db(), $orgId, (int)$ich['benutzer_id'], $istAdmin);
$ablauf = new ReiseAblauf(db(), $orgId, (int)$ich['benutzer_id'], $istAdmin);
$unterNav = [['Reisen', 'reisekosten/index.php', 'reisen']];
if ($istAdmin) {
    $unterNav[] = ['Freigabe', 'reisekosten/freigabe.php', 'freigabe'];
    $unterNav[] = ['Erstattungen', 'reisekosten/erstattungen.php', 'erstattungen'];
    $unterNav[] = ['Sätze', 'reisekosten/einstellungen.php', 'einstellungen'];
}

/** Die Reise aus der Adresse; fremde und unbekannte gibt es nicht. */
function rkReise(Reisen $reisen, int $id): array
{
    $r = $reisen->nachId($id);
    if ($r === null) {
        flash('Diese Reise wurde nicht gefunden.', 'fehler');
        umleiten('reisekosten/index.php');
    }
    return $r;
}

function rkStatus(string $status): string
{
    $klasse = ['eingereicht' => 'badge-warn', 'zurueck' => 'badge-minus', 'freigegeben' => 'badge-plus', 'erledigt' => 'badge-plus'][$status] ?? '';
    return '<span class="badge ' . $klasse . '">' . e(Reisen::STATUS[$status] ?? $status) . '</span>';
}

function rkZeitraum(array $r): string
{
    $von = date('d.m.Y', strtotime((string)$r['beginn']));
    $bis = date('d.m.Y', strtotime((string)$r['ende']));
    return $von === $bis ? $von . ', ' . date('H:i', strtotime((string)$r['beginn'])) . '–' . date('H:i', strtotime((string)$r['ende'])) . ' Uhr' : $von . ' – ' . $bis;
}

/** Geldkonten für Vorschuss und Erstattung: [Wert => Name], leer ohne FIBU. */
function rkKonten(array $ich): array
{
    $org = (new Organisationen(db()))->nachId((int)$ich['org_id']) ?? [];
    $modus = Apps::an($org, 'fibu') ? ($org['fibu_modus'] ?? null) : null;
    if ($modus === 'euer') {
        return array_column((new Euer(db(), (int)$ich['org_id']))->konten(true), 'name', 'id');
    }
    if ($modus !== 'doppik') {
        return [];
    }
    $konten = new DpKonten(db(), (int)$ich['org_id']);
    $kasse = $konten->nachNummer(Kontenrahmen::konto(Kontenrahmen::vonOrg($org), 'kasse'));
    return [0 => 'Bank (Standard)'] + ($kasse !== null ? [(int)$kasse['id'] => $kasse['nummer'] . ' ' . $kasse['name']] : []);
}

/** Eine Zeile Name – Betrag der Abrechnung. */
function rkZeile(string $name, int $cent, string $klasse = ''): string
{
    return '<div class="flex justify-between gap-4 py-1.5 ' . $klasse . '"><dt>' . e($name) . '</dt><dd class="whitespace-nowrap tabular-nums">' . geld($cent) . '</dd></div>';
}

/** Die Abrechnung wie ein Beleg: Kosten, Abzüge, was am Ende fließt. */
function rkAbrechnung(array $reise, array $posten): string
{
    $s = ReiseRechner::summen($posten, (int)$reise['vorschuss_cent']);
    $zeilen = rkZeile('Gesamtkosten', $s['gesamt']);
    if ($s['firma'] > 0) {
        $zeilen .= rkZeile('Davon von der Firma bezahlt', $s['firma'], 'text-leise');
    }
    if ((int)$reise['vorschuss_cent'] > 0) {
        $zeilen .= rkZeile('Vorschuss', (int)$reise['vorschuss_cent'], 'text-leise');
    }
    $ende = 'mt-2 border-t-2 border-tinte pt-3 text-base font-semibold text-tinte';
    if ($s['rueckzahlung'] > 0) {
        $zeilen .= rkZeile('Rückzahlung an die Firma', $s['rueckzahlung'], $ende);
    } elseif ((int)$reise['ohne_auszahlung'] === 1) {
        $zeilen .= '<div class="' . $ende . '"><dt>Ohne Auszahlung</dt><dd class="text-sm font-normal text-leise">Die Kosten werden nur erfasst.</dd></div>';
    } else {
        $zeilen .= rkZeile('Auszahlung', $s['auszahlung'], $ende);
    }
    return '<section class="karte"><div class="karte-inhalt"><h2 class="karte-titel mb-2">Abrechnung</h2><dl class="text-sm">' . $zeilen . '</dl></div></section>';
}

/** Kosten nach Beleg ohne Datei. */
function rkBelegFehlt(array $p): bool
{
    return in_array($p['art'], ReiseKi::ARTEN, true) && $p['belege'] === [];
}

/** Die Eckdaten zum Lesen: alles, wovon Pauschale und Erstattung abhängen. */
function rkEckdaten(array $r): string
{
    $zeit = fn(string $z) => date('d.m.Y, H:i', strtotime($z)) . ' Uhr';
    $zeilen = ['Beginn' => $zeit((string)$r['beginn']), 'Ende' => $zeit((string)$r['ende']), 'Land' => (string)$r['land'],
        'Frühstücke / Mittag / Abend' => (int)$r['fruehstueck'] . ' / ' . (int)$r['mittag'] . ' / ' . (int)$r['abend'],
        'Übernachtung' => (int)$r['ohne_uebernachtung'] === 1 ? 'ohne Übernachtung' : 'nicht ausgeschlossen',
        'IBAN' => $r['iban'] !== '' ? trim(chunk_split((string)$r['iban'], 4, ' ')) : 'fehlt'];
    if ($r['vma_8h_ausland'] !== null || $r['vma_24h_ausland'] !== null) {
        $zeilen['Auslandssätze'] = geld((int)$r['vma_8h_ausland']) . ' / ' . geld((int)$r['vma_24h_ausland']);
    }
    if ($r['projekt_id'] !== null && appAn('projekte')) {
        $zeilen['Projekt'] = (string)(array_column((new Projekte(db(), (int)$r['org_id']))->liste(), 'name', 'id')[$r['projekt_id']] ?? '–');
    }
    if ($r['kontakt_id'] !== null && appAn('kontakte')) {
        foreach ((new Kontakte(db(), (int)$r['org_id']))->liste() as $k) {
            if ((int)$k['id'] === (int)$r['kontakt_id']) {
                $zeilen['Kontakt'] = Kontakte::name($k);
            }
        }
    }
    $html = '';
    foreach ($zeilen as $name => $wert) {
        $html .= '<dt class="text-leise">' . e($name) . '</dt><dd class="min-w-0 break-words text-tinte">' . e($wert) . '</dd>';
    }
    return '<section class="karte"><div class="karte-inhalt"><h2 class="karte-titel mb-2">Eckdaten</h2><dl class="grid grid-cols-[7rem_minmax(0,1fr)] gap-x-3 gap-y-1 text-sm sm:grid-cols-[13rem_minmax(0,1fr)]">' . $html . '</dl></div></section>';
}

/** Ein Posten mit Einzelheiten und Belegen; $rechts ist HTML unter dem Betrag (Knöpfe). */
function rkPosten(array $reise, array $p, string $rechts = ''): string
{
    $details = [];
    if ((int)$p['menge'] > 0) {
        $details[] = (int)$p['menge'] . ($p['art'] === 'uebernachtung_pauschale' ? ' Nächte × ' : ' km × ') . geld((int)$p['satz_cent']);
    }
    $anerkannt = $p['gekuerzt_cent'] !== null ? 'anerkannt: ' : '';
    foreach (ReiseRechner::steuer($p) as $satz => $brutto) {
        $details[] = $anerkannt . geld((int)$brutto) . ' mit ' . (int)$satz . ' % USt';
    }
    if ($p['original_betrag'] !== null) {
        $details[] = 'Beleg: ' . Geld::format((int)$p['original_betrag']) . ' ' . $p['waehrung'];
    }
    if ((int)$p['firma_bezahlt'] === 1) {
        $details[] = 'von der Firma bezahlt';
    }
    if ($p['fahrt_id'] !== null) {
        $details[] = 'aus dem Fahrtenbuch';
    }
    $html = '<li class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2 py-3"><div class="min-w-0 flex-1 basis-52">'
        . '<p class="font-medium text-tinte">' . e(ReiseRechner::ARTEN[$p['art']]) . '</p>'
        . '<p class="text-sm text-leise">' . e(date('d.m.Y', strtotime((string)$p['datum']))) . ($p['text'] !== '' ? ', ' . e($p['text']) : '') . '</p>';
    if ($details !== []) {
        $html .= '<p class="text-xs text-leise">' . e(implode('; ', $details)) . '</p>';
    }
    if (rkBelegFehlt($p)) {
        $html .= '<p class="mt-1"><span class="badge badge-warn">Beleg fehlt</span></p>';
    }
    foreach ($p['belege'] as $b) {
        $html .= '<a class="mr-3 inline-block break-all text-sm underline" href="' . e(url('reisekosten/beleg.php', ['reise' => $reise['id'], 'beleg' => $b['id']])) . '">' . e($b['name']) . '</a>';
    }
    if ($p['gekuerzt_cent'] !== null) {
        $html .= '<p class="mt-1 text-sm text-minus">Gekürzt auf ' . geld((int)$p['gekuerzt_cent']) . ': ' . e($p['kuerzung_grund']) . '</p>';
    }
    return $html . '</div><div class="ml-auto text-right"><p class="whitespace-nowrap font-medium tabular-nums text-tinte' . ($p['gekuerzt_cent'] !== null ? ' line-through decoration-minus' : '') . '">'
        . geld((int)$p['betrag_cent']) . '</p>' . $rechts . '</div></li>';
}
