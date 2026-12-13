#!/usr/bin/env node
// Spricht alle Antworten des Suite-Assistenten (assets/js/assistent-wissen.js) vorab mit einer Open-Source-Stimme
// und legt sie als assets/audio/assistent/<id>.mp3 ab. Die Anmeldeseite spielt diese Dateien ab – beim Vorlesen geht
// also kein Text an einen fremden Dienst.
//
// Stimme: Piper (https://github.com/OHF-Voice/piper1-gpl) mit „de_DE-thorsten-medium“ (Thorsten-Voice, CC0; Basismodell
// rdh, CC0 – kommerziell nutzbar). Nicht „thorsten-high“: das ist aus der englischen lessac-Stimme mit eigener Lizenz
// weitertrainiert.
//
// Einrichtung (einmalig, außerhalb des Projekts):
//   python -m venv <ordner>/piper-venv
//   <ordner>/piper-venv/Scripts/python -m pip install piper-tts
//   <ordner>/piper-venv/Scripts/python -m piper.download_voices --download-dir <ordner>/stimmen de_DE-thorsten-medium
// Aufruf aus dem Projektordner (ffmpeg muss im PATH liegen):
//   PIPER_PYTHON=<ordner>/piper-venv/Scripts/python PIPER_STIMME=<ordner>/stimmen/de_DE-thorsten-medium.onnx node bin/assistent-stimme.js [--alle]
// Ohne --alle werden nur Antworten neu gesprochen, deren Sprechtext sich geändert hat (Vergleich mit texte.json).
'use strict';

const fs = require('fs');
const os = require('os');
const path = require('path');
const vm = require('vm');
const { execFileSync, spawnSync } = require('child_process');

const WURZEL = path.resolve(__dirname, '..');
const ZIEL = path.join(WURZEL, 'assets', 'audio', 'assistent');
const PYTHON = process.env.PIPER_PYTHON || 'python';
const STIMME = process.env.PIPER_STIMME;
const ALLE = process.argv.includes('--alle');

if (!STIMME || !fs.existsSync(STIMME)) {
  console.error('PIPER_STIMME fehlt oder zeigt auf keine Datei (z. B. …/de_DE-thorsten-medium.onnx).');
  process.exit(1);
}

// ---------- Antworten einlesen ----------
const daten = JSON.parse(execFileSync('php', [path.join(WURZEL, 'bin', 'assistent-daten.php')], { encoding: 'utf8' }));
const kontext = { window: {} };
vm.runInNewContext(fs.readFileSync(path.join(WURZEL, 'assets', 'js', 'assistent-wissen.js'), 'utf8'), kontext);
const { wissen, nichtGefunden, begruessung } = kontext.window.kbsAssistentWissen(daten);

const antworten = [{ id: 'begruessung', text: begruessung }, { id: 'nicht-gefunden', text: nichtGefunden }];
for (const t of wissen) antworten.push({ id: t.id, text: t.sprich || (typeof t.a === 'function' ? t.a() : t.a) });

// ---------- Sprechtext ----------
// Ziffern einzeln sprechen (Telefonnummern, Kennungen).
const ZIFFERN = ['null', 'eins', 'zwei', 'drei', 'vier', 'fünf', 'sechs', 'sieben', 'acht', 'neun'];
const einzeln = (z) => z.replace(/\D/g, '').split('').map((d) => ZIFFERN[d]).join(' ');
const buchstabiert = (w) => w.split('').join(' ');

function sprechtext(text) {
  let t = text.split('\n').map((z) => {
    const s = z.trim().replace(/^- /, '').replace(/\*\*(.+?)\*\*/g, '$1').replace(/\[([^\]]+)\]\([^)]+\)/g, '$1');
    return s && !/[.!?:;,]$/.test(s) ? s + '.' : s;
  }).filter(Boolean).join(' ');

  // Telefon und E-Mail
  t = t.replace(new RegExp(daten.telefon.replace(/\s/g, '\\s'), 'g'), (n) => n.split(/\s+/).map(einzeln).join(', '));
  t = t.replace(/[\w.-]+@[\w-]+(\.[\w-]+)+/g, (m) => m
    .replace('@', ' ät ')
    .replace(/\./g, ' Punkt ')
    .replace(/-/g, ' Strich ')
    .replace(/\bkbs\b/g, 'k b s').replace(/\bhsc\b/g, 'h s c').replace(/\bsa\b/g, 's a').replace(/\bde\b/g, 'd e'));

  const ersatz = [
    [/KBS-123456/g, `K B S, ${einzeln('123456')}`],
    [/„KBS-“/g, '„K B S Strich“'],
    [/Organisations-ID/g, 'Organisations-I-D'],
    [/z\. B\./g, 'zum Beispiel'],
    [/zzgl\./g, 'zuzüglich'],
    [/\bArt\. (\d+)/g, 'Artikel $1'],
    [/(\d+) %/g, '$1 Prozent'],
    [/\bUSt\b/g, 'Umsatzsteuer'],
    [/\bSKR0(\d)\b/g, (m, d) => `S K R null ${ZIFFERN[d]}`],
    [/AES-256/g, 'A E S 256'],
    [/Budget Plan\/Ist/g, 'Budget, Plan und Ist'],
    [/\bFIBU\b/g, 'Fibu'],
    [/\bDATEV\b/g, 'Datef'],
    [/\bIONOS\b/g, 'Ionos'],
    [/\bSTACKIT\b/g, 'Stackit'],
    [/\bWIP\b/g, 'Work-in-Progress'],
    [/\bWebAgent\b/g, 'Web-Agent'],
    [/\bEÜR\b/g, 'E Ü R'],
    [/\bGuV\b/g, 'G u V'],
    [/\b(KI|CRM|AGB|AVV|DSGVO|CSV|SQL|PDF|EU)\b/g, (m) => buchstabiert(m)],
    [/\bZIP\b/g, 'Zip'],
    [/ → /g, ', '],
    [/ – /g, ', '],
    [/[„“"]/g, ''],
    [/&/g, 'und'],
  ];
  for (const [muster, wert] of ersatz) t = t.replace(muster, wert);
  return t.replace(/\s+/g, ' ').trim();
}

// ---------- Erzeugen ----------
fs.mkdirSync(ZIEL, { recursive: true });
const textDatei = path.join(ZIEL, 'texte.json');
const bisher = fs.existsSync(textDatei) ? JSON.parse(fs.readFileSync(textDatei, 'utf8')) : {};
const neu = {};
let erzeugt = 0;

for (const { id, text } of antworten) {
  if (!/^[a-z0-9-]+$/.test(id)) throw new Error(`Ungültige id: ${id}`);
  const s = sprechtext(text);
  neu[id] = s;
  const mp3 = path.join(ZIEL, `${id}.mp3`);
  if (!ALLE && bisher[id] === s && fs.existsSync(mp3)) continue;

  const wav = path.join(os.tmpdir(), `kbs-assistent-${id}.wav`);
  const piper = spawnSync(PYTHON, ['-m', 'piper', '-m', STIMME, '-f', wav, '--sentence-silence', '0.35'], { input: s, encoding: 'utf8' });
  if (piper.status !== 0) throw new Error(`Piper scheiterte bei ${id}: ${piper.stderr}`);
  // Lautheit angleichen, Mono, 48 kbit/s MP3 (spielt in allen Browsern).
  execFileSync('ffmpeg', ['-loglevel', 'error', '-y', '-i', wav, '-af', 'loudnorm=I=-18:TP=-2', '-ar', '22050', '-ac', '1', '-b:a', '48k', mp3]);
  fs.unlinkSync(wav);
  erzeugt++;
  console.log(`gesprochen: ${id}`);
}

// Aufnahmen entfernen, deren Antwort es nicht mehr gibt.
for (const datei of fs.readdirSync(ZIEL)) {
  const id = datei.replace(/\.mp3$/, '');
  if (datei.endsWith('.mp3') && !(id in neu)) {
    fs.unlinkSync(path.join(ZIEL, datei));
    console.log(`entfernt: ${datei}`);
  }
}
fs.writeFileSync(textDatei, JSON.stringify(neu, null, 2) + '\n');
console.log(`${erzeugt} von ${antworten.length} Antworten neu gesprochen.`);
