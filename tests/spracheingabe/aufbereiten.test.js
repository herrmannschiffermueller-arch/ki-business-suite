// Nachbearbeitung der Spracheingabe im Geschäftsbrief: Anschrift in Zeilen, Brieftext mit Zeilen und Absätzen.
// Aufruf: node --test tests/spracheingabe/aufbereiten.test.js
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

global.window = {};
global.document = { querySelectorAll: () => [] };
new Function(fs.readFileSync(path.join(__dirname, '../../assets/js/spracheingabe.js'), 'utf8'))();
const { aufbereiten, zusammen } = window.Spracheingabe;

test('Anschrift: „neue Zeile“ trennt, Zeilenanfänge groß', () => {
  assert.strictEqual(aufbereiten('anschrift', 'herrn Max Muster neue Zeile Hauptstraße 5 Neue Zeile 91541 Rothenburg'), 'Herrn Max Muster\nHauptstraße 5\n91541 Rothenburg');
  assert.strictEqual(aufbereiten('anschrift', 'Muster GmbH, neue Zeile, Weg 1'), 'Muster GmbH\nWeg 1');
});

test('Brieftext: „neue Zeile“ und „neuer Absatz“', () => {
  assert.strictEqual(aufbereiten('brieftext', 'vielen Dank für das Gespräch . neuer Absatz wir melden uns neue Zeile bald'), 'vielen Dank für das Gespräch.\n\nWir melden uns\nBald');
  assert.strictEqual(aufbereiten('brieftext', 'neuer Absatz mit Gruß'), '\n\nMit Gruß');
});

test('Anhängen: Anschrift zeilenweise, Brieftext mit Leerzeichen oder nach dem Umbruch', () => {
  assert.strictEqual(zusammen('anschrift', 'Muster GmbH', 'Weg 1'), 'Muster GmbH\nWeg 1');
  assert.strictEqual(zusammen('brieftext', 'Erster Satz.', 'Zweiter.'), 'Erster Satz. Zweiter.');
  assert.strictEqual(zusammen('brieftext', 'Erster Satz.\n\n', 'zweiter'), 'Erster Satz.\n\nZweiter');
  assert.strictEqual(zusammen('brieftext', 'Erster Satz.', '\n\nZweiter'), 'Erster Satz.\n\nZweiter');
  assert.strictEqual(zusammen('text', 'a ', 'b'), 'a b');
  assert.strictEqual(zusammen('anschrift', '', 'Weg 1'), 'Weg 1');
});

test('Übrige Arten unverändert', () => {
  assert.strictEqual(aufbereiten('text', 'Angebot neue Zeile , bitte'), 'Angebot neue Zeile, bitte');
});

test('Nur ein Umbruchbefehl gesprochen', () => {
  assert.strictEqual(zusammen('anschrift', 'Muster GmbH', '\n'), 'Muster GmbH'); // jedes Diktat ist schon eine eigene Zeile
  assert.strictEqual(zusammen('anschrift', 'Muster GmbH', '\nWeg 1'), 'Muster GmbH\nWeg 1');
  assert.strictEqual(zusammen('brieftext', 'Satz.\n', '\n\nMehr'), 'Satz.\n\nMehr');
  assert.strictEqual(zusammen('brieftext', 'Satz.\n', '\n'), 'Satz.\n');
  assert.strictEqual(zusammen('brieftext', 'Satz.', '\n\n'), 'Satz.\n\n');
});
