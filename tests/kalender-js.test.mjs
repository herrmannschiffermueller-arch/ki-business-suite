// assets/js/kalender.js: das Ende zieht mit, bei Serien wird vor dem Verschieben gefragt. Aufruf: node --test tests/kalender-js.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const skript = readFileSync(new URL('../assets/js/kalender.js', import.meta.url), 'utf8');

function feld(value = '') {
  const hoerer = {};
  return { value, checked: false, dataset: {}, classList: { toggle() {} },
    addEventListener: (art, f) => { (hoerer[art] ||= []).push(f); },
    loese: (art, ereignis = {}) => (hoerer[art] || []).forEach((f) => f(ereignis)) };
}

function seite(serienStart = null, antwort = true) {
  const f = { beginn: feld('2027-03-22'), ende: feld('2027-03-22'), beginnZeit: feld('09:00'), endeZeit: feld('10:00'), ganz: feld(), form: feld() };
  f.form.dataset.serieStart = serienStart;
  const wahl = { '[data-beginn]': f.beginn, '[data-ende]': f.ende, '[data-beginn-zeit]': f.beginnZeit, '[data-ende-zeit]': f.endeZeit,
    '[data-ganztags]': f.ganz, '[data-serie-start]': serienStart ? f.form : null };
  const fragen = [];
  vm.runInNewContext(skript, { document: { querySelector: (s) => wahl[s] ?? null, querySelectorAll: () => [] },
    confirm: (text) => { fragen.push(text); return antwort; }, Date });
  const sende = (aktion) => { let gestoppt = false; f.form.loese('submit', { submitter: { value: aktion }, preventDefault: () => { gestoppt = true; } }); return gestoppt; };
  return { ...f, fragen, sende };
}

test('neue Beginnzeit zieht die Endzeit mit', () => {
  const s = seite();
  s.beginnZeit.value = '14:30'; s.beginnZeit.loese('change');
  assert.deepEqual([s.ende.value, s.endeZeit.value], ['2027-03-22', '15:30']);
});

test('über Mitternacht wandert das Enddatum mit', () => {
  const s = seite();
  s.beginnZeit.value = '23:30'; s.beginnZeit.loese('change');
  assert.deepEqual([s.ende.value, s.endeZeit.value], ['2027-03-23', '00:30']);
});

test('neues Beginndatum behält die Dauer', () => {
  const s = seite();
  s.beginn.value = '2027-04-01'; s.beginn.loese('change');
  assert.deepEqual([s.ende.value, s.endeZeit.value], ['2027-04-01', '10:00']);
});

test('Serie: neues Datum wird erst bestätigt', () => {
  const s = seite('2027-03-22', false);
  s.beginn.value = '2027-03-29';
  assert.equal(s.sende('speichern'), true);
  assert.equal(s.fragen.length, 1);
});

test('Serie: ohne neues Datum und beim Löschen keine Frage', () => {
  const s = seite('2027-03-22', false);
  assert.equal(s.sende('speichern'), false);
  s.beginn.value = '2027-03-29';
  assert.equal(s.sende('loeschen'), false);
  assert.equal(s.fragen.length, 0);
});
