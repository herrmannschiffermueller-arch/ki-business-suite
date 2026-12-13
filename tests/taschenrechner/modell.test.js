const test = require('node:test');
const assert = require('node:assert/strict');
const R = require('../../assets/js/taschenrechner/modell.js');

/** Tastenfolge, z. B. tippen('2 + 3 * 4 =') – jedes Zeichen ist eine Taste, längere Wörter sind Funktionstasten. */
function tippen(folge, z = R.neu()) {
  for (const teil of folge.split(' ')) {
    const tasten = /^[\d,]+$/.test(teil) ? [...teil] : [teil];
    for (const t of tasten) R.druecken(z, t);
  }
  return z;
}

const anzeige = (folge) => R.anzeige(tippen(folge));

test('Punkt vor Strich und sichtbare Rechnung', () => {
  const z = tippen('2 + 3 * 4');
  assert.equal(R.rechnung(z), '2 + 3 ×');
  assert.equal(R.anzeige(z), '4');
  R.druecken(z, '=');
  assert.equal(R.anzeige(z), '14');
  assert.equal(R.rechnung(z), '2 + 3 × 4 =');
  assert.equal(anzeige('10 - 4 / 2 - 1 ='), '7');
});

test('Rundung: keine Gleitkomma-Reste, deutsche Schreibweise', () => {
  assert.equal(anzeige('0,1 + 0,2 ='), '0,3');
  assert.equal(anzeige('1,1 - 1 ='), '0,1');
  assert.equal(anzeige('1234567,5 * 1 ='), '1.234.567,5');
  assert.equal(anzeige('1 / 3 ='), '0,333333333333');
  assert.equal(anzeige('1234,50'), '1.234,50');
});

test('Eingabe: führende Nullen, ein Komma, höchstens 12 Ziffern', () => {
  assert.equal(anzeige('007'), '7');
  assert.equal(anzeige(', 5'), '0,5');
  assert.equal(anzeige('1,2 , 3'), '1,23');
  assert.equal(anzeige('1234567890123'), '123.456.789.012');
});

test('Vorzeichen, Rückschritt und Löschen', () => {
  assert.equal(anzeige('5 vorzeichen'), '-5');
  assert.equal(anzeige('8 + vorzeichen 3 ='), '5');
  assert.equal(anzeige('123 zurueck'), '12');
  assert.equal(anzeige('1 zurueck'), '0');
  assert.equal(anzeige('9 + 9 loeschen 4'), '4');
});

test('Operator wechseln, weiterrechnen, neue Zahl nach Ergebnis', () => {
  assert.equal(anzeige('6 + * 2 ='), '12');
  assert.equal(anzeige('6 + 2 = * 3 ='), '24');
  assert.equal(anzeige('6 + 2 = 5'), '5');
  assert.equal(anzeige('5 + ='), '5');
});

test('Prozent wie beim Tischrechner', () => {
  assert.equal(anzeige('200 + 10 % ='), '220');
  assert.equal(anzeige('200 - 10 % ='), '180');
  assert.equal(anzeige('200 * 10 % ='), '20');
  assert.equal(anzeige('50 %'), '0,5');
  const z = tippen('200 + 10 % =');
  assert.equal(R.rechnung(z), '200 + 10 % =');
});

test('Division durch 0 und Überlauf melden sich im Klartext', () => {
  const z = tippen('5 / 0 =');
  assert.equal(R.anzeige(z), 'Durch 0 teilen geht nicht.');
  R.druecken(z, '+');
  assert.equal(R.anzeige(z), 'Durch 0 teilen geht nicht.');
  R.druecken(z, '7');
  assert.equal(R.anzeige(z), '7');
  assert.equal(anzeige('999999999999 * 999999999999 ='), 'Die Zahl ist zu groß.');
  // Ab einer Billion würde still gerundet (…990 statt …991), darum lieber melden
  assert.equal(anzeige('999999999999 * 9 ='), 'Die Zahl ist zu groß.');
  assert.equal(anzeige('999999999998 + 1 ='), '999.999.999.999');
});

test('MwSt: aufschlagen und herausrechnen in Cent', () => {
  let z = tippen('100 mwst+19');
  assert.equal(R.anzeige(z), '119');
  assert.deepEqual(R.mwstAusweis(z), { satz: 19, netto: '100,00', mwst: '19,00', brutto: '119,00' });
  z = tippen('119 mwst-19');
  assert.equal(R.anzeige(z), '100');
  z = tippen('107 mwst-7');
  assert.equal(R.anzeige(z), '100');
  z = tippen('10 mwst-19');
  assert.deepEqual(R.mwstAusweis(z), { satz: 19, netto: '8,40', mwst: '1,60', brutto: '10,00' });
  // kaufmännisch runden, auch negativ: 0,50 × 19 % = 9,5 Cent
  assert.equal(R.mwstAusweis(tippen('0,50 mwst+19')).mwst, '0,10');
  assert.equal(R.mwstAusweis(tippen('0,50 vorzeichen mwst+19')).mwst, '-0,10');
  assert.equal(R.mwstAusweis(tippen('1,005 mwst+7')).netto, '1,01');
});

test('MwSt rechnet eine offene Rechnung zuerst aus; der Ausweis verschwindet bei neuer Eingabe', () => {
  const z = tippen('60 + 40 mwst+7');
  assert.equal(R.anzeige(z), '107');
  R.druecken(z, '1');
  assert.equal(R.mwstAusweis(z), null);
});

test('Speicher', () => {
  const z = tippen('10 m+ 5 m+ 3 m- loeschen');
  assert.equal(z.speicher, 12);
  assert.equal(R.anzeige(tippen('mr', z)), '12');
  assert.equal(tippen('mc', z).speicher, null);
  assert.equal(anzeige('10 m+ 5'), '5');
});

test('Verlauf: höchstens 20, neueste zuerst, übernehmen', () => {
  const z = R.neu();
  for (let i = 1; i <= 22; i++) tippen(`loeschen ${i} + 0 =`, z);
  assert.equal(z.verlauf.length, 20);
  assert.deepEqual(z.verlauf[0], { rechnung: '22 + 0', wert: 22 });
  tippen('loeschen 100 +', z);
  R.uebernehmen(z, 1);
  assert.equal(R.anzeige(tippen('=', z)), '121');
});

test('Gespeicherter Stand: nur Gültiges wird übernommen', () => {
  const z = R.neu('{"speicher":5,"verlauf":[{"rechnung":"2 + 3","wert":5},{"rechnung":7}]}');
  assert.equal(z.speicher, 5);
  assert.deepEqual(z.verlauf, [{ rechnung: '2 + 3', wert: 5 }]);
  assert.equal(R.neu('kaputt').speicher, null);
  assert.equal(R.sichern(z), '{"speicher":5,"verlauf":[{"rechnung":"2 + 3","wert":5}]}');
});
