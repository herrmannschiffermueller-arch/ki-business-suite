#!/usr/bin/env node
// Legt die Bibliotheken ab, mit denen assets/js/briefpapier.js PDF- und Word-Briefpapier im Browser in ein JPG
// umwandelt (kein CDN, die Dateien stehen im Git und werden mit hochgeladen):
//   - pdf.js (Apache-2.0)            → assets/js/vendor/pdfjs/  (.mjs heißt hier .js: nicht jeder Server kennt .mjs)
//   - docx-preview (Apache-2.0), JSZip (MIT) → assets/js/vendor/docx/
// Ohne die CMaps von pdf.js (nur für nicht eingebettete ostasiatische Schriften, 170 Dateien).
// Aufruf nach `npm install`: npm run papier
'use strict';

const fs = require('fs');
const path = require('path');

const WURZEL = path.resolve(__dirname, '..');
const modul = (...teile) => path.join(WURZEL, 'node_modules', ...teile);
const ziel = (...teile) => path.join(WURZEL, 'assets', 'js', 'vendor', ...teile);

const dateien = [
  [modul('pdfjs-dist', 'legacy', 'build', 'pdf.min.mjs'), ziel('pdfjs', 'pdf.min.js')],
  [modul('pdfjs-dist', 'legacy', 'build', 'pdf.worker.min.mjs'), ziel('pdfjs', 'pdf.worker.min.js')],
  [modul('pdfjs-dist', 'LICENSE'), ziel('pdfjs', 'LICENSE')],
  [modul('docx-preview', 'dist', 'docx-preview.min.js'), ziel('docx', 'docx-preview.min.js')],
  [modul('docx-preview', 'LICENSE'), ziel('docx', 'LICENSE-docx-preview')],
  [modul('jszip', 'dist', 'jszip.min.js'), ziel('docx', 'jszip.min.js')],
  [modul('jszip', 'LICENSE.markdown'), ziel('docx', 'LICENSE-jszip')],
];
for (const ordner of ['standard_fonts', 'iccs', 'wasm']) {
  for (const name of fs.readdirSync(modul('pdfjs-dist', ordner))) {
    if (!name.includes('nowasm') && !/quickjs/i.test(name)) dateien.push([modul('pdfjs-dist', ordner, name), ziel('pdfjs', ordner, name)]);
  }
}
for (const [von, nach] of dateien) {
  fs.mkdirSync(path.dirname(nach), { recursive: true });
  fs.copyFileSync(von, nach);
}
console.log(dateien.length + ' Dateien nach assets/js/vendor/ kopiert.');
