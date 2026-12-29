<?php
/**
 * Bewertung von Debitoren und Kreditoren auf der Kontaktseite. Beide Arten haben Noten 1 bis 5, Datum und Bemerkung;
 * sie unterscheiden sich nur in den Kriterien und der Tabelle (Debitoren bzw. Lieferanten).
 */
declare(strict_types=1);

/** Speichern, Ändern oder Löschen aus dem Formular der Karte; Meldung als Flash. */
function bewertungVerarbeiten(string $art, int $orgId, int $id): void
{
    try {
        if ($art === 'debitor') {
            $d = new Debitoren(db(), $orgId);
            [$loeschen, $aendern, $neu] = [[$d, 'loeschen'], [$d, 'aendern'], [$d, 'bewerten']];
        } elseif ($art === 'kreditor') {
            $l = new Lieferanten(db(), $orgId);
            [$loeschen, $aendern, $neu] = [[$l, 'bewertungLoeschen'], [$l, 'bewertungAendern'], [$l, 'bewerten']];
        } else {
            return;
        }
        if (isset($_POST['loeschen'])) {
            $loeschen($id, (int)$_POST['loeschen']);
            flash('Bewertung gelöscht.');
        } elseif ((int)($_POST['bewertung'] ?? 0) > 0) {
            $aendern($id, (int)$_POST['bewertung'], $_POST);
            flash('Bewertung geändert.');
        } else {
            $neu($id, $_POST);
            flash('Bewertung gespeichert.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
}

/** Die Karten zum Kontakt: bewertbare Kontakte mit Formular, Personen mit Firma nur mit der Einstufung der Firma. */
function bewertungKarten(array $k, ?array $firma, int $orgId): string
{
    $arten = array_filter(['debitor' => !empty($k['kunde']), 'kreditor' => !empty($k['lieferant'])]);
    $aus = '';
    foreach (array_keys($arten) as $art) {
        $wessen = Kontakte::bewertbarerKontakt($k) ? $k : $firma;
        if ($wessen === null) {
            continue;
        }
        $id = (int)$wessen['id'];
        if ($art === 'debitor') {
            $d = new Debitoren(db(), $orgId);
            $bewertungen = $d->bewertungen($id);
            $kriterien = Debitoren::KRITERIEN;
            $gesamt = static fn(array $b): float => Debitoren::gesamtnote($b);
            $vorschlag = $wessen === $k && appAn('rechnungen') ? $d->vorschlag($id) : null;
        } else {
            $l = new Lieferanten(db(), $orgId);
            $bewertungen = $l->bewertungen($id);
            $kriterien = Lieferanten::KRITERIEN;
            $gesamt = static fn(array $b): float => Lieferanten::gesamtnote((int)$b['qualitaet'], (int)$b['liefertreue'], (int)$b['preis']);
            $vorschlag = null;
        }
        $aus .= bewertungKarte($art, $kriterien, $bewertungen, $gesamt, $vorschlag, (int)$k['id'], $wessen === $k ? null : $wessen);
    }
    return $aus;
}

/** @param ?array $vonFirma gesetzt, wenn die Karte nur die Bewertung der Firma einer Person zeigt */
function bewertungKarte(string $art, array $kriterien, array $bewertungen, callable $gesamt, ?array $vorschlag, int $kontaktId, ?array $vonFirma): string
{
    $name = $art === 'debitor' ? 'Bewertung als Debitor' : 'Bewertung als Kreditor';
    $noten = array_map($gesamt, $bewertungen);
    $schnitt = $noten !== [] ? round(array_sum($noten) / count($noten), 1) : null;
    $klasse = Lieferanten::klasse($schnitt);
    $stand = '<span class="badge' . ($klasse === 'A' ? ' badge-akzent' : ($klasse === 'C' ? ' badge-warn' : '')) . '">' . ($schnitt === null ? 'nicht bewertet' : 'Einstufung ' . $klasse) . '</span>'
        . ($schnitt === null ? '' : '<span class="text-sm text-leise">' . number_format($schnitt, 1, ',', '') . ' von 5 aus ' . count($bewertungen) . ' Bewertung' . (count($bewertungen) === 1 ? '' : 'en') . '</span>');
    $kopf = '<section class="karte"><div class="karte-kopf flex-wrap"><h2 class="karte-titel">' . $name . '</h2><div class="flex flex-wrap items-center gap-3">' . $stand . '</div></div>';
    if ($vonFirma !== null) {
        return $kopf . '<p class="px-5 py-4 text-sm text-leise">Bewertet wird die Firma: <a href="' . e(url('kontakte/ansehen.php', ['id' => $vonFirma['id']])) . '">' . e($vonFirma['firmenname']) . '</a></p></section>';
    }
    $bearbeiten = null;
    foreach ($bewertungen as $b) {
        if ((int)$b['id'] === (int)($_GET[$art] ?? 0)) {
            $bearbeiten = $b;
        }
    }
    $stufen = [5 => '5 – sehr gut', 4 => '4 – gut', 3 => '3 – befriedigend', 2 => '2 – schwach', 1 => '1 – mangelhaft'];
    $html = $kopf . '<form method="post" class="grid gap-3 p-5 sm:grid-cols-3" id="bewertung-' . $art . '">' . csrfFeld() . '<input type="hidden" name="bewertung_art" value="' . $art . '">';
    if ($bearbeiten !== null) {
        $html .= '<input type="hidden" name="bewertung" value="' . (int)$bearbeiten['id'] . '"><p class="text-sm font-medium text-tinte sm:col-span-3">Bewertung vom ' . datumDe($bearbeiten['datum'])
            . ' ändern · <a href="' . e(url('kontakte/ansehen.php', ['id' => $kontaktId])) . '">Abbrechen</a></p>';
    }
    foreach ($kriterien as $schluessel => [$kriterium, $gewicht]) {
        $wert = (string)($bearbeiten[$schluessel] ?? ($schluessel === 'zahlung' ? ($vorschlag['note'] ?? '') : ''));
        $hilfe = '';
        if ($schluessel === 'zahlung' && $vorschlag !== null && $bearbeiten === null) {
            $hilfe = '<p class="hilfe" id="h-' . $art . '-zahlung">Vorschlag aus ' . $vorschlag['anzahl'] . ($vorschlag['anzahl'] === 1 ? ' Rechnung' : ' Rechnungen') . ': '
                . ($vorschlag['verzug'] === 0 ? 'pünktlich bezahlt' : 'im Schnitt ' . $vorschlag['verzug'] . ($vorschlag['verzug'] === 1 ? ' Tag' : ' Tage') . ' zu spät')
                . ($vorschlag['ueberfaellig'] > 0 ? ', ' . $vorschlag['ueberfaellig'] . ' überfällig' : '') . '.</p>';
        }
        $feld = 'n-' . $art . '-' . $schluessel;
        // Je Kriterium eine Zeile: Name links, Note rechts – so bleiben lange Namen und der Hinweis bündig
        $html .= '<div class="grid gap-x-4 gap-y-1 sm:col-span-3 sm:grid-cols-[minmax(0,1fr)_14rem] sm:items-center"><label class="label mb-0" for="' . $feld . '">' . e($kriterium) . ' (' . $gewicht . ' %)</label><select class="select" id="' . $feld . '" name="' . $schluessel . '" required'
            . ($hilfe !== '' ? ' aria-describedby="h-' . $art . '-zahlung"' : '') . '><option value="">–</option>' . optionen($stufen, $wert) . '</select>' . ($hilfe !== '' ? str_replace('class="hilfe"', 'class="hilfe sm:col-start-2"', $hilfe) : '') . '</div>';
    }
    $html .= '<div><label class="label" for="n-' . $art . '-datum">Datum</label><input class="input" id="n-' . $art . '-datum" type="date" name="datum" value="' . e((string)($bearbeiten['datum'] ?? date('Y-m-d'))) . '"></div>'
        . '<div class="sm:col-span-2"><label class="label" for="n-' . $art . '-bem">Bemerkung</label><input class="input" id="n-' . $art . '-bem" name="bemerkung" maxlength="255" value="' . e((string)($bearbeiten['bemerkung'] ?? '')) . '"></div>'
        . '<div class="flex justify-end sm:col-span-3"><button class="btn btn-primaer">' . ($bearbeiten === null ? 'Bewertung speichern' : 'Änderung speichern') . '</button></div></form>';
    if ($bewertungen !== []) {
        $html .= '<ul class="divide-y divide-linie border-t border-linie">';
        foreach ($bewertungen as $i => $b) {
            $einzel = [];
            foreach ($kriterien as $schluessel => [$kriterium]) {
                $einzel[] = e($kriterium) . ' ' . (int)$b[$schluessel];
            }
            $html .= '<li class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-5 py-3 text-sm"><div class="min-w-0"><p class="text-tinte"><span class="font-medium tabular-nums">'
                . number_format($noten[$i], 1, ',', '') . '</span> am ' . datumDe($b['datum']) . '</p><p class="text-xs text-leise">' . implode(', ', $einzel) . '</p>'
                . ((string)$b['bemerkung'] !== '' ? '<p class="mt-0.5 break-words">' . e($b['bemerkung']) . '</p>' : '') . '</div>'
                . '<div class="flex gap-2"><a class="btn btn-rand btn-klein" href="' . e(url('kontakte/ansehen.php', ['id' => $kontaktId, $art => $b['id']])) . '#bewertung-' . $art . '">Bearbeiten</a>'
                . '<form method="post" data-bestaetigen="Bewertung löschen?">' . csrfFeld() . '<input type="hidden" name="bewertung_art" value="' . $art . '"><button class="btn btn-rand btn-klein" name="loeschen" value="' . (int)$b['id'] . '">Löschen</button></form></div></li>';
        }
        $html .= '</ul>';
    }
    return $html . '</section>';
}
