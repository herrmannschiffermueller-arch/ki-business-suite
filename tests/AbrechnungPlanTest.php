<?php
// Rechenregeln der Plattform-Abrechnung (AbrechnungPlan) und die Tabelle des Laufprotokolls
$A = AbrechnungPlan::class;
pruefe($A::naechsterErster('2026-12-12') === '2027-01-01' && $A::naechsterErster('2027-01-01') === '2027-02-01', 'Nächster Erster');
pruefe($A::ersterAb('2027-04-01') === '2027-04-01' && $A::ersterAb('2027-03-02') === '2027-04-01', 'Erster ab Datum');
pruefe($A::volleMonate('2027-04-01', '2027-12-11') === 8 && $A::volleMonate('2027-04-01', '2027-03-31') === 0, 'Volle Monate');
pruefe($A::laufzeit('2026-12-12', '2027-03-01') === ['von' => '2026-12-12', 'bis' => '2027-12-11'], 'Laufzeit');
pruefe($A::laufzeit('2028-02-29', '2029-03-05') === ['von' => '2029-03-01', 'bis' => '2030-02-28'], 'Laufzeit ab 29.02.');
pruefe($A::laufzeit('2028-02-29', '2029-02-28') === ['von' => '2028-02-29', 'bis' => '2029-02-28'], 'Laufzeit ab 29.02.: der 28.02. gehört zum ersten Jahr');
pruefe($A::jahresBeginne('2028-02-29', '2028-01-01', '2032-03-01') === ['2028-02-29', '2029-03-01', '2030-03-01', '2031-03-01', '2032-02-29'], 'Jahresbeginne ab 29.02.');
pruefe($A::jahresBeginne('2028-02-29', '2028-01-01', '2029-02-28') === ['2028-02-29'], 'Jahresbeginne ab 29.02.: kein Beginn am 28.02.');
pruefe($A::untergrenze('2026-12-01', '2026-11-20', 'monatlich') === '2026-12-20', 'Monatlicher Bestandskunde: bezahlter Monat zählt');
pruefe($A::untergrenze('2026-12-01', '2026-12-05', 'monatlich') === '2026-12-05', 'Neuvertrag ab Beginn');
pruefe($A::untergrenze('2026-12-01', '2025-03-10', 'jaehrlich') === '2026-12-01', 'Jährlicher Bestandskunde ab Stichtag');
pruefe($A::untergrenze('2026-12-01', '2026-06-15', 'monatlich') === '2026-12-01', 'Alter Vertrag: der Stichtag gilt');
// Vor dem Start registriert (alte Erstrechnung), danach freigeschaltet: erster Zeitraum bezahlt
pruefe($A::untergrenze('2026-12-01', '2027-02-10', 'jaehrlich', true) === '2028-02-10', 'Erster Zeitraum bezahlt, jährlich: ab dem ersten Jahrestag');
pruefe($A::untergrenze('2026-12-01', '2028-02-29', 'jaehrlich', true) === '2029-03-01', 'Erster Zeitraum bezahlt, Beginn 29.02.: ab dem 01.03. des Folgejahres');
pruefe($A::untergrenze('2026-12-01', '2027-02-15', 'monatlich', true) === '2027-03-15'
    && $A::monatsBeginne($A::untergrenze('2026-12-01', '2027-02-15', 'monatlich', true), '2027-04-01') === ['2027-04-01'],
    'Erster Monat bezahlt, Beginn 15.02.: erste Rechnung am 01.04.');
pruefe($A::monatsBeginne($A::untergrenze('2026-12-01', '2027-02-01', 'monatlich', true), '2027-03-01') === ['2027-03-01'], 'Erster Monat bezahlt, Beginn am 1.: ab dem folgenden 1.');
pruefe($A::untergrenze('2026-12-01', '2026-11-20', 'monatlich', true) === '2026-12-20' && $A::untergrenze('2026-12-01', '2025-03-10', 'jaehrlich', true) === '2026-12-01',
    'Beginn vor dem Start: die Regel für Bestandskunden gilt unverändert');
pruefe($A::monatsBeginne('2026-12-20', '2027-02-15') === ['2027-01-01', '2027-02-01'], 'Monate, auch nachgeholt');
pruefe($A::monatsBeginne('2027-03-01', '2027-03-01') === ['2027-03-01'], 'Beginn am 1. wird berechnet');
pruefe($A::jahresBeginne('2025-03-10', '2026-12-01', '2027-03-10') === ['2027-03-10'], 'Jahrestage ab Untergrenze');
pruefe($A::betrag([['paket_finanzen', 'Paket Finanzen', 3000]], 12, true) === ['summe' => 36000, 'rabatt' => 1800, 'netto' => 34200], 'Jahresbetrag mit 5 %');
pruefe($A::betrag([['paket_finanzen', 'Paket Finanzen', 3000]], 1, false) === ['summe' => 3000, 'rabatt' => 0, 'netto' => 3000], 'Monatsbetrag');
pruefe((int)Db::get()->query("SELECT COUNT(*) FROM kbs_plattform_abrechnungen")->fetchColumn() === 0, 'Tabelle vorhanden');
// Restmonate für die Gutschrift: auf dem Monatsraster des berechneten Zeitraums, angebrochene Monate gelten als genutzt
pruefe($A::restMonate('2027-01-12', 12, '2027-06-30') === 6 && $A::restMonate('2027-01-12', 12, '2027-06-05') === 7, 'Restmonate eines Jahreszeitraums');
pruefe($A::restMonate('2027-04-01', 9, '2027-06-30') === 6, 'Restmonate einer Zusatzzeile');
pruefe($A::restMonate('2027-04-01', 9, '2027-06-05') === 6 && $A::volleMonate('2027-06-06', '2028-01-11') === 7,
    'Zusatzzeile, Ende mitten im Monat: Raster der Zeile zählt (nicht die vollen Monate ab dem Folgetag bis zum Laufzeitende)');
pruefe($A::restMonate('2027-07-01', 6, '2027-06-05') === 6, 'Vertragsende vor dem Zeitraum: alle Monate, nie mehr');
pruefe($A::restMonate('2027-01-12', 12, '2028-01-11') === 0 && $A::restMonate('2027-01-12', 12, '2028-03-01') === 0, 'Vertragsende am oder nach dem Laufzeitende: keine');
pruefe($A::restMonate('2028-02-29', 12, '2028-08-31') === 5, 'Restmonate ab dem 29.02.');
