<?php
declare(strict_types=1);

// Ansichtsbausteine der Projekte-App (Projekt- und Portfoliomanagement, aus hsc-ppm übernommen).

/** Unternavigation der Projekte-App. */
function ppmUnterNav(): array
{
    return [
        ['Portfolio', 'projekte/index.php', 'portfolio'],
        ['Projektliste', 'projekte/liste.php', 'liste'],
        ['Portfoliobericht', 'projekte/bericht.php', 'bericht'],
        ['Geschäftsfelder', 'projekte/bereiche.php', 'bereiche'],
    ];
}

/** Knöpfe „Neues Projekt“ (und „Neues agiles Projekt“, wenn die App freigeschaltet ist) für die Kopfzeile. */
function ppmKopfAktionen(): string
{
    $agil = appAn('agil') ? '<a class="btn btn-rand" href="' . e(url('projekte/agil/index.php')) . '#neu" title="Scrum, Scrum mit Nexus oder Kanban">Neues agiles Projekt</a>' : '';
    return $agil . '<a class="btn btn-primaer" href="' . e(url('projekte/bearbeiten.php')) . '">Neues Projekt</a>';
}

function ampelBadge(string $ampel): string
{
    $klasse = ['gruen' => 'badge-plus', 'gelb' => 'badge-warn', 'rot' => 'badge-minus'][$ampel] ?? '';
    $farbe = ['gruen' => 'bg-plus', 'gelb' => 'bg-warn', 'rot' => 'bg-minus'][$ampel] ?? 'bg-leise';
    return '<span class="badge ' . $klasse . '"><span class="size-2 rounded-full ' . $farbe . '" aria-hidden="true"></span>'
        . e(Projekte::AMPELN[$ampel] ?? $ampel) . '</span>';
}

function risikoBadge(int $score): string
{
    $klasse = $score >= 15 ? 'badge-minus' : ($score >= 8 ? 'badge-warn' : 'badge-plus');
    return '<span class="badge ' . $klasse . '" title="Wahrscheinlichkeit × Auswirkung">Score ' . $score . '</span>';
}

function fortschrittBalken(int $prozent, string $klasse = 'w-24'): string
{
    $p = max(0, min(100, $prozent));
    return '<span class="inline-flex items-center gap-2"><span class="inline-block h-1.5 overflow-hidden rounded-full bg-papier ' . $klasse . '" role="progressbar" aria-valuenow="' . $p
        . '" aria-valuemin="0" aria-valuemax="100" aria-label="Fortschritt"><span class="block h-full rounded-full bg-akzent" style="width:' . $p . '%"></span></span>'
        . '<span class="text-xs tabular-nums text-leise">' . $p . ' %</span></span>';
}

/** Ganze Euro aus Cent, z. B. „12.500 €“. */
function euroGanz(int $cent): string
{
    return number_format($cent / 100, 0, ',', '.') . ' €';
}

/** Ausschöpfung Ist/Plan in Prozent (ganzzahlig), 0 ohne Plan. */
function ausschoepfung(int $ist, int $plan): int
{
    return $plan > 0 ? (int)round($ist / $plan * 100) : 0;
}

function jsonFuerSkript(mixed $daten): string
{
    return json_encode($daten, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}
