// Kopiert die Schriften (woff2, Latin) samt Lizenz aus node_modules nach assets/fonts.
const fs = require('fs');
const path = require('path');
const schriften = ['fraunces', 'inter', 'manrope', 'lora', 'outfit', 'space-grotesk', 'plus-jakarta-sans'];
const ziel = path.join(__dirname, '..', 'assets', 'fonts');
fs.mkdirSync(ziel, { recursive: true });
for (const s of schriften) {
  const basis = path.join(__dirname, '..', 'node_modules', '@fontsource-variable', s);
  fs.copyFileSync(path.join(basis, 'files', `${s}-latin-wght-normal.woff2`), path.join(ziel, `${s}-latin-wght-normal.woff2`));
  fs.copyFileSync(path.join(basis, 'LICENSE'), path.join(ziel, `LICENSE-${s}.txt`));
}
console.log('Schriften kopiert:', schriften.join(', '));
