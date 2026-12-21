const test = require('node:test');
const assert = require('node:assert/strict');
const T = require('../../assets/js/tabellen/modell.js');

/** Blatt aus {A1: '5', B1: '=A1*2'} und der berechnete Wert einer Zelle. */
const blatt = (z) => Object.assign(T.neuesBlatt(), { z });
const wert = (z, ref) => T.rechner(blatt(z)).wert(ref);
const text = (z, ref) => T.anzeige(wert(z, ref), {});

test('Spaltennamen und Bezüge', () => {
  assert.equal(T.spaltenName(1), 'A');
  assert.equal(T.spaltenName(26), 'Z');
  assert.equal(T.spaltenName(27), 'AA');
  assert.equal(T.spaltenNr('AZ'), 52);
  assert.deepEqual(T.bezug('B12'), { s: 2, z: 12 });
  assert.equal(T.bezug('B0'), null);
});

test('Eingaben: Zahlen, Prozent, Euro, Datum, Text', () => {
  assert.deepEqual(T.parseEingabe('1.234,5'), { art: 'zahl', wert: 1234.5 });
  assert.deepEqual(T.parseEingabe('-3'), { art: 'zahl', wert: -3 });
  assert.deepEqual(T.parseEingabe('2,50 €'), { art: 'zahl', wert: 2.5, format: 'euro' });
  assert.deepEqual(T.parseEingabe('12,5%'), { art: 'zahl', wert: 0.125, format: 'prozent' });
  assert.equal(T.parseEingabe('31.12.2026').format, 'datum');
  assert.equal(T.datumText(T.parseEingabe('31.12.2026').wert), '31.12.2026');
  assert.equal(T.parseEingabe('30.02.2026').art, 'text', 'ungültiges Datum bleibt Text');
  assert.equal(T.parseEingabe('Hallo').art, 'text');
  assert.equal(T.parseEingabe('  ').art, 'leer');
});

test('Grundrechenarten, Klammern, Punkt vor Strich, Potenz, Prozent', () => {
  assert.equal(wert({ A1: '=2+3*4' }, 'A1'), 14);
  assert.equal(wert({ A1: '=(2+3)*4' }, 'A1'), 20);
  assert.equal(wert({ A1: '=2^3^2' }, 'A1'), 64, 'links nach rechts wie in Excel');
  assert.equal(wert({ A1: '=-2^2' }, 'A1'), 4, 'Vorzeichen vor Potenz wie in Excel');
  assert.equal(wert({ A1: '=0,1+0,2' }, 'A1'), 0.3, 'keine Gleitkomma-Reste');
  assert.equal(wert({ A1: '=200*10%' }, 'A1'), 20);
  assert.equal(wert({ A1: '=1,5*2' }, 'A1'), 3, 'Dezimalkomma');
});

test('Zellbezüge, Bezüge auf Bezüge und leere Zellen', () => {
  const z = { A1: '5', B1: '=A1*2', C1: '=B1+A2' };
  assert.equal(wert(z, 'B1'), 10);
  assert.equal(wert(z, 'C1'), 10, 'leere Zelle zählt als 0');
  assert.equal(wert({ A1: '=$B$2', B2: '7' }, 'A1'), 7);
});

test('Funktionen mit Bereichen', () => {
  const z = { A1: '1', A2: '2', A3: 'x', A4: '6', B1: '=SUMME(A1:A4)', B2: '=MITTELWERT(A1:A4)', B3: '=MIN(A1:A4)', B4: '=MAX(A1:A4)', B5: '=ANZAHL(A1:A4)' };
  assert.equal(wert(z, 'B1'), 9, 'Text im Bereich wird übergangen');
  assert.equal(wert(z, 'B2'), 3);
  assert.equal(wert(z, 'B3'), 1);
  assert.equal(wert(z, 'B4'), 6);
  assert.equal(wert(z, 'B5'), 3);
  assert.equal(wert({ A1: '=SUMME(1;2;A2:A3)', A2: '3', A3: '4' }, 'A1'), 10, 'Argumente mit Semikolon');
  assert.equal(wert({ A1: '=summe(2;3)' }, 'A1'), 5, 'Groß-/Kleinschreibung egal');
  assert.equal(wert({ A1: '=MIN(B1:B3)' }, 'A1'), 0, 'MIN ohne Zahlen');
  assert.equal(text({ A1: '=MITTELWERT(B1:B3)' }, 'A1'), '#DIV/0!');
  assert.equal(wert({ C1: '=SUMME(B1:A1)', A1: '2', B1: '3' }, 'C1'), 5, 'umgekehrte Ecken');
});

test('WENN und Vergleiche', () => {
  assert.equal(wert({ A1: '5', B1: '=WENN(A1>3;"groß";"klein")' }, 'B1'), 'groß');
  assert.equal(wert({ A1: '1', B1: '=WENN(A1>3;"groß";"klein")' }, 'B1'), 'klein');
  assert.equal(wert({ A1: '1', B1: '=WENN(A1>3;"groß")' }, 'B1'), false);
  assert.equal(wert({ A1: '=1=1' }, 'A1'), true);
  assert.equal(wert({ A1: '=1<>1' }, 'A1'), false);
  assert.equal(wert({ A1: '="a"="A"' }, 'A1'), true, 'Texte ohne Beachtung der Groß-/Kleinschreibung');
  assert.equal(wert({ A1: '=2>=2' }, 'A1'), true);
  assert.equal(wert({ A1: '=WENN(1/0>1;1;2)' }, 'A1').text, '#DIV/0!', 'Fehler in der Bedingung');
  assert.equal(wert({ A1: '=WENN(WAHR;1;1/0)' }, 'A1'), 1, 'nicht gewählter Zweig wird nicht gerechnet');
});

test('RUNDEN', () => {
  assert.equal(wert({ A1: '=RUNDEN(2,345;2)' }, 'A1'), 2.35);
  assert.equal(wert({ A1: '=RUNDEN(1,005;2)' }, 'A1'), 1.01, 'kaufmännisch, ohne Gleitkomma-Fehler');
  assert.equal(wert({ A1: '=RUNDEN(-2,5;0)' }, 'A1'), -3, 'weg von null');
  assert.equal(wert({ A1: '=RUNDEN(1234;-2)' }, 'A1'), 1200);
  assert.equal(wert({ A1: '=RUNDEN(2,6)' }, 'A1'), 3);
});

test('Text verketten und Text als Zahl', () => {
  assert.equal(wert({ A1: '="a"&"b"&1' }, 'A1'), 'ab1');
  assert.equal(wert({ A1: '"5"' }, 'A1'), '"5"', 'ohne = ist es Text');
  assert.equal(wert({ A1: '="5"+1' }, 'A1'), 6);
  assert.equal(wert({ A1: "'=nicht" }, 'A1'), '=nicht', 'Apostroph erzwingt Text');
});

test('Fehler', () => {
  assert.equal(text({ A1: '=1/0' }, 'A1'), '#DIV/0!');
  assert.equal(text({ A1: '=1+"a"' }, 'A1'), '#WERT!');
  assert.equal(text({ A1: '=FOO(1)' }, 'A1'), '#NAME?');
  assert.equal(text({ A1: '=1+' }, 'A1'), '#SYNTAX!');
  assert.equal(text({ A1: '=(1+2' }, 'A1'), '#SYNTAX!');
  assert.equal(text({ A1: '=ZZ9999' }, 'A1'), '#BEZUG!', 'Bezug außerhalb des Blatts');
  assert.equal(text({ A1: '=A12345' }, 'A1'), '#SYNTAX!', 'fünfstellige Zeile gibt es nicht');
  assert.equal(text({ A1: '=AA1' }, 'A1'), '#BEZUG!', 'außerhalb des Blatts (26 Spalten)');
  assert.equal(text({ A1: '=SUMME(A1:A2)', A2: '=A1' }, 'A1'), '#ZIRKEL!');
  assert.equal(text({ A1: '=A1' }, 'A1'), '#ZIRKEL!');
  assert.equal(text({ A1: '=1/0', B1: '=A1+1' }, 'B1'), '#DIV/0!', 'Fehler wandert weiter');
  assert.equal(text({ A1: '=10^400' }, 'A1'), '#ZAHL!');
  assert.equal(text({ A1: '=1;2' }, 'A1'), '#SYNTAX!');
  assert.equal(text({ A1: '=SUMME(A1:A2)+B1', B1: '=A1' }, 'A1'), '#ZIRKEL!');
});

test('Anzeigeformate', () => {
  assert.equal(T.anzeige(1234.5, {}), '1234,5');
  assert.equal(T.anzeige(-0.25, {}), '−0,25');
  assert.equal(T.anzeige(1234.5, { z: 'zahl' }), '1.234,50');
  assert.equal(T.anzeige(1234.5, { z: 'euro' }), '1.234,50 €');
  assert.equal(T.anzeige(-1234.5, { z: 'euro' }), '−1.234,50 €');
  assert.equal(T.anzeige(0.125, { z: 'prozent' }), '12,5 %');
  assert.equal(T.anzeige(46387, { z: 'datum' }), '31.12.2026');
  assert.equal(T.anzeige(true, {}), 'WAHR');
  assert.equal(T.anzeige(null, {}), '');
  assert.equal(T.anzeige(1e21, {}), '1E+21');
});

test('Zeile einfügen verschiebt Zellen und Bezüge', () => {
  const b = blatt({ A1: '1', A2: '2', A3: '=SUMME(A1:A2)', B3: '=A2*2' });
  b.f.A2 = { b: 1 };
  assert.ok(T.zeileEinfuegen(b, 2));
  assert.deepEqual(b.z, { A1: '1', A3: '2', A4: '=SUMME(A1:A3)', B4: '=A3*2' }, 'Bereich über die Einfügestelle wird größer');
  assert.deepEqual(b.f, { A3: { b: 1 } });
  assert.equal(b.ze, 201);
});

test('Zeile löschen: Bezüge, Bereiche und #BEZUG!', () => {
  const b = blatt({ A1: '1', A2: '2', A3: '3', A4: '=SUMME(A1:A3)', B1: '=A2', C1: '=A3', B3: '=A1' });
  T.zeileLoeschen(b, 2);
  assert.equal(b.z.A3, '=SUMME(A1:A2)', 'Bereich schrumpft');
  assert.equal(b.z.A2, '3');
  assert.equal(b.z.B1, '=#BEZUG!', 'gelöschte Zelle');
  assert.equal(b.z.C1, '=A2', 'nachrückender Bezug');
  assert.equal(b.z.B2, '=A1', 'Zelle rückt mit nach oben');
  assert.equal(T.anzeige(T.rechner(b).wert('B1'), {}), '#BEZUG!');
  const c = blatt({ A1: '=SUMME(A2:A2)', A2: '5' });
  T.zeileLoeschen(c, 2);
  assert.equal(c.z.A1, '=SUMME(#BEZUG!)', 'ganzer Bereich gelöscht');
});

test('Spalte einfügen und löschen', () => {
  const b = blatt({ A1: '1', B1: '2', C1: '=A1+B1', D1: '=SUMME(A1:B1)' });
  b.w = { B: 200, C: 90 };
  T.spalteEinfuegen(b, 2);
  assert.deepEqual(b.z, { A1: '1', C1: '2', D1: '=A1+C1', E1: '=SUMME(A1:C1)' });
  assert.deepEqual(b.w, { C: 200, D: 90 });
  assert.equal(b.sp, 27);
  T.spalteLoeschen(b, 3);
  assert.equal(b.z.C1, '=A1+#BEZUG!');
  assert.equal(b.sp, 26);
});

test('Absolute Bezüge halten beim Einfügen kopierter Zellen', () => {
  assert.equal(T.verschiebeFormel('=A1+$B$2+$C3+D$4', 1, 1), '=B2+$B$2+$C4+E$4');
  assert.equal(T.verschiebeFormel('=SUMME(A1:B2)', 2, 0), '=SUMME(A3:B4)');
  assert.equal(T.verschiebeFormel('=A1', -1, 0), '=#BEZUG!');
  assert.equal(T.verschiebeFormel('="A1"&A1', 1, 0), '="A1"&A2', 'Text bleibt unberührt');
  assert.equal(T.verschiebeFormel('Text A1', 1, 0), 'Text A1');
});

test('Höchstgröße beim Einfügen', () => {
  const b = T.neuesBlatt();
  b.sp = 52;
  assert.equal(T.spalteEinfuegen(b, 1), false);
  assert.equal(b.sp, 52);
});

test('setze übernimmt das Format aus der Eingabe, ohne ein vorhandenes zu überschreiben', () => {
  const b = T.neuesBlatt();
  T.setze(b, 'A1', '12 %');
  assert.deepEqual(b.f.A1, { z: 'prozent' });
  T.setze(b, 'B1', '5');
  b.f.B1 = { z: 'euro' };
  T.setze(b, 'B1', '7 %');
  assert.equal(b.f.B1.z, 'euro');
  T.setze(b, 'A1', '');
  assert.equal(b.z.A1, undefined);
});

test('CSV: lesen mit Trennzeichen-Erkennung und Anführungszeichen', () => {
  assert.deepEqual(T.csvLesen('a;b;c\r\n1;"2;3";"x""y"\r\n'), [['a', 'b', 'c'], ['1', '2;3', 'x"y']]);
  assert.deepEqual(T.csvLesen('\uFEFFa,b\n1,2'), [['a', 'b'], ['1', '2']]);
  assert.deepEqual(T.csvLesen('a\tb\n1\t2'), [['a', 'b'], ['1', '2']]);
  assert.deepEqual(T.csvLesen('a;b\n"zwei\nzeilen";x'), [['a', 'b'], ['zwei\nzeilen', 'x']]);
  assert.deepEqual(T.csvLesen(''), []);
});

test('CSV: Blatt aus CSV, Formeltext bleibt Text, zu große Tabellen werden abgeschnitten', () => {
  const { blatt: b, abgeschnitten } = T.blattAusCsv([['Name', 'Preis'], ['=1+1', '2,5']]);
  assert.equal(abgeschnitten, false);
  assert.equal(b.z.A2, "'=1+1");
  assert.equal(T.rechner(b).wert('A2'), '=1+1');
  assert.equal(T.rechner(b).wert('B2'), 2.5);
  const gross = T.blattAusCsv([new Array(60).fill('x')]);
  assert.equal(gross.abgeschnitten, true);
  assert.equal(gross.blatt.sp, 52);
});

test('CSV: Export mit berechneten Werten und Schutz vor Formel-Einschleusung', () => {
  const b = blatt({ A1: 'Summe', B1: '=1,5+1', A2: '=A1&"; Ende"', B2: '=-1', A3: "'=böse", B3: '31.12.2026' });
  b.f.B1 = { z: 'euro' };
  b.f.B3 = { z: 'datum' };
  assert.equal(T.blattZuCsv(b), 'Summe;2,50\r\n"Summe; Ende";-1\r\n\'=böse;31.12.2026\r\n');
  assert.equal(T.blattZuCsv(T.neuesBlatt()), '');
});

test('JSON: Rundreise und Ergänzung fehlender Teile', () => {
  const b = blatt({ A1: 'x' });
  assert.deepEqual(T.blattAusJson(T.blattZuJson(b)), b);
  const k = T.blattAusJson('{"z":{"A1":"1"}}');
  assert.equal(k.sp, 26);
  assert.equal(k.ze, 200);
  const c = T.kopie(b);
  c.z.A1 = 'y';
  assert.equal(b.z.A1, 'x');
});
