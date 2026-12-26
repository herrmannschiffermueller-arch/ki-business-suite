<?php
// Reisekosten: Verpflegung, Summen, Vorschuss und Kürzung der Steueranteile
declare(strict_types=1);

pruefe(ReiseRechner::verpflegung('2026-03-02 07:00', '2026-03-04 18:00', false, 0, 0, 0, 1400, 2800) === 5600, '3 Tage: 14 + 28 + 14');
pruefe(ReiseRechner::verpflegung('2026-03-02 07:00', '2026-03-04 18:00', false, 2, 0, 0, 1400, 2800) === 4480, 'zwei Frühstücke gekürzt');
pruefe(ReiseRechner::verpflegung('2026-03-02 08:00', '2026-03-02 17:00', true, 0, 0, 0, 1400, 2800) === 1400, 'über 8 Stunden');
pruefe(ReiseRechner::verpflegung('2026-03-02 08:00', '2026-03-02 16:00', true, 0, 0, 0, 1400, 2800) === 0, 'genau 8 Stunden');
pruefe(ReiseRechner::verpflegung('2026-03-02 18:00', '2026-03-03 04:00', true, 0, 0, 0, 1400, 2800) === 1400, 'über Mitternacht ohne Übernachtung: einmal 14');
pruefe(ReiseRechner::verpflegung('2026-03-02 18:00', '2026-03-03 04:00', false, 0, 0, 0, 1400, 2800) === 2800, 'mit Übernachtung: An- und Abreisetag');
$p = [['betrag_cent' => 9000, 'gekuerzt_cent' => null, 'firma_bezahlt' => 0], ['betrag_cent' => 12000, 'gekuerzt_cent' => 10000, 'firma_bezahlt' => 0],
    ['betrag_cent' => 5000, 'gekuerzt_cent' => null, 'firma_bezahlt' => 1]];
pruefe(ReiseRechner::summen($p, 5000) === ['gesamt' => 24000, 'firma' => 5000, 'erstattbar' => 19000, 'auszahlung' => 14000, 'rueckzahlung' => 0], 'Summen');
pruefe(ReiseRechner::summen($p, 25000)['rueckzahlung'] === 6000, 'Vorschuss höher als Kosten');
pruefe(ReiseRechner::steuerKuerzen([7 => 10700, 19 => 1190], 11890, 5945) === [7 => 5350, 19 => 595], 'Steueranteile halbiert');
