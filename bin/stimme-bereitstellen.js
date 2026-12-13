#!/usr/bin/env node
// Legt alles, was der KI-Assistent zum Vorlesen mit Piper im Browser braucht, unter assets/stimme/ ab
// (assets/js/piper-stimme.js lädt es nur vom eigenen Server – kein CDN, kein Hugging Face):
//   - ONNX Runtime Web 1.18.0 (MIT): ort.wasm.min.js, ort-wasm-simd.wasm   ← node_modules/onnxruntime-web
//   - Lautwandler piper-phonemize mit espeak-ng (GPL-3.0): piper_phonemize.js/.wasm/.data   ← node_modules/@diffusionstudio/piper-wasm
//   - Stimme „de_DE-thorsten-medium“ (Thorsten-Voice, CC0): .onnx und .onnx.json   ← PIPER_STIMME
// Die großen Dateien (zusammen rund 93 MB) stehen nicht im Git (.gitignore), werden aber mit hochgeladen.
//
// Aufruf aus dem Projektordner nach `npm install`:
//   PIPER_STIMME=<ordner>/stimmen/de_DE-thorsten-medium.onnx node bin/stimme-bereitstellen.js
// (Stimme laden: siehe Kopf von bin/assistent-stimme.js, „python -m piper.download_voices … de_DE-thorsten-medium“.)
'use strict';

const fs = require('fs');
const path = require('path');

const WURZEL = path.resolve(__dirname, '..');
const ZIEL = path.join(WURZEL, 'assets', 'stimme');
const STIMME = process.env.PIPER_STIMME;

const dateien = [
  [path.join(WURZEL, 'node_modules', 'onnxruntime-web', 'dist', 'ort.wasm.min.js'), 'ort.wasm.min.js'],
  [path.join(WURZEL, 'node_modules', 'onnxruntime-web', 'dist', 'ort-wasm-simd.wasm'), 'ort-wasm-simd.wasm'],
  [path.join(WURZEL, 'node_modules', '@diffusionstudio', 'piper-wasm', 'build', 'piper_phonemize.js'), 'piper_phonemize.js'],
  [path.join(WURZEL, 'node_modules', '@diffusionstudio', 'piper-wasm', 'build', 'piper_phonemize.wasm'), 'piper_phonemize.wasm'],
  [path.join(WURZEL, 'node_modules', '@diffusionstudio', 'piper-wasm', 'build', 'piper_phonemize.data'), 'piper_phonemize.data'],
];
if (!STIMME || !fs.existsSync(STIMME) || !fs.existsSync(STIMME + '.json')) {
  console.error('PIPER_STIMME fehlt oder zeigt auf keine Datei (…/de_DE-thorsten-medium.onnx, daneben die .onnx.json).');
  process.exit(1);
}
dateien.push([STIMME, 'de_DE-thorsten-medium.onnx'], [STIMME + '.json', 'de_DE-thorsten-medium.onnx.json']);

fs.mkdirSync(ZIEL, { recursive: true });
let summe = 0;
for (const [von, nach] of dateien) {
  if (!fs.existsSync(von)) {
    console.error('Fehlt: ' + von + ' – zuerst `npm install` ausführen.');
    process.exit(1);
  }
  fs.copyFileSync(von, path.join(ZIEL, nach));
  const groesse = fs.statSync(von).size;
  summe += groesse;
  console.log(`kopiert: ${nach} (${(groesse / 1048576).toFixed(1)} MB)`);
}
console.log(`Fertig: ${(summe / 1048576).toFixed(1)} MB unter assets/stimme/ – den Ordner mit hochladen.`);
