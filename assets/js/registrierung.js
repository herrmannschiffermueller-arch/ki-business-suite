// Registrierung: Live-Vorschau des Themas, Logo-Vorschau und Farbgewinnung aus dem Logo.
(function () {
  'use strict';

  const themen = JSON.parse(document.getElementById('themen-daten').textContent);
  const wurzel = document.documentElement;
  const feldPrimaer = document.getElementById('f-thema-primaer');
  const feldAkzent = document.getElementById('f-thema-akzent');
  const hinweis = document.getElementById('logo-hinweis');
  const logoEingabe = document.getElementById('f-logo');
  const logoBild = document.getElementById('logo-vorschau');
  const logoPlatzhalter = document.getElementById('logo-platzhalter');
  const zeichen = document.getElementById('vorschau-zeichen');

  // ---------- Farbrechnung (wie lib/Themen.php) ----------
  const rgb = (h) => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16));
  const zuHex = (r) => '#' + r.map((c) => Math.round(c).toString(16).padStart(2, '0')).join('');
  const mischen = (a, b, anteil) => { const x = rgb(a), y = rgb(b); return zuHex(x.map((c, i) => c * (1 - anteil) + y[i] * anteil)); };
  const luminanz = (h) => { const l = rgb(h).map((c) => { c /= 255; return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); }); return 0.2126 * l[0] + 0.7152 * l[1] + 0.0722 * l[2]; };
  const kontrast = (a, b) => { const la = luminanz(a), lb = luminanz(b); return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05); };
  const textFarbe = (h) => (kontrast(h, '#ffffff') >= kontrast(h, '#14161a') ? '#ffffff' : '#14161a');
  const lesbar = (f, hg) => { let i = 0; while (kontrast(f, hg) < 4.5 && i++ < 20) f = mischen(f, '#000000', 0.12); return f; };

  function logoVariablen(primaer, akzent) {
    let p = primaer, i = 0;
    while (kontrast(p, '#ffffff') < 4.5 && i++ < 20) p = mischen(p, '#000000', 0.15);
    const papier = mischen(p, '#ffffff', 0.955);
    return {
      '--kbs-primaer': p, '--kbs-primaer-text': textFarbe(p), '--kbs-primaer-tief': mischen(p, '#000000', 0.25),
      '--kbs-akzent': akzent, '--kbs-akzent-text': textFarbe(akzent), '--kbs-akzent-hauch': mischen(akzent, '#ffffff', 0.88),
      '--kbs-akzent-lesbar': lesbar(akzent, '#ffffff'), '--kbs-papier': papier, '--kbs-tinte': mischen(p, '#000000', 0.1),
      '--kbs-text': mischen(p, '#2a2f38', 0.7), '--kbs-leise': lesbar(mischen(p, '#6b7280', 0.75), papier),
      '--kbs-linie': mischen(p, '#ffffff', 0.84), '--kbs-font-kopf': '"Inter", system-ui, sans-serif', '--kbs-font-text': '"Inter", system-ui, sans-serif',
    };
  }

  function anwenden(variablen) {
    Object.entries(variablen).forEach(([k, v]) => wurzel.style.setProperty(k, v));
  }

  function gewaehltesThema() {
    const r = document.querySelector('input[name="thema"]:checked');
    return r ? r.value : 'hanse';
  }

  function aktualisieren() {
    const thema = gewaehltesThema();
    if (thema === 'logo') {
      if (feldPrimaer.value && feldAkzent.value) {
        anwenden(logoVariablen(feldPrimaer.value, feldAkzent.value));
        hinweis.textContent = 'Farben aus dem Logo: ' + feldPrimaer.value + ' und ' + feldAkzent.value + '.';
      } else {
        anwenden(themen.logo);
        hinweis.textContent = 'Laden Sie oben ein Logo hoch – daraus werden Primär- und Akzentfarbe gewonnen.';
      }
    } else {
      anwenden(themen[thema]);
      hinweis.textContent = '';
    }
  }

  // ---------- Farben aus dem Logo ----------
  function hsl(r, g, b) {
    r /= 255; g /= 255; b /= 255;
    const max = Math.max(r, g, b), min = Math.min(r, g, b), l = (max + min) / 2;
    if (max === min) return [0, 0, l];
    const d = max - min, s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
    let h = max === r ? (g - b) / d + (g < b ? 6 : 0) : max === g ? (b - r) / d + 2 : (r - g) / d + 4;
    return [h * 60, s, l];
  }

  function farbenAusBild(bild) {
    const leinwand = document.createElement('canvas');
    const groesse = 72;
    leinwand.width = groesse; leinwand.height = groesse;
    const ctx = leinwand.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(bild, 0, 0, groesse, groesse);
    const daten = ctx.getImageData(0, 0, groesse, groesse).data;
    const eimer = new Map();
    for (let i = 0; i < daten.length; i += 4) {
      if (daten[i + 3] < 200) continue;
      const [r, g, b] = [daten[i], daten[i + 1], daten[i + 2]];
      const [, s, l] = hsl(r, g, b);
      if (l > 0.93 || (l > 0.85 && s < 0.15)) continue; // Weiß und helles Grau = Hintergrund
      const schluessel = (r >> 4) + ',' + (g >> 4) + ',' + (b >> 4);
      const e = eimer.get(schluessel) || { n: 0, r: 0, g: 0, b: 0 };
      e.n++; e.r += r; e.g += g; e.b += b;
      eimer.set(schluessel, e);
    }
    const farben = [...eimer.values()].map((e) => {
      const c = [e.r / e.n, e.g / e.n, e.b / e.n];
      const [h, s, l] = hsl(...c);
      return { hex: zuHex(c), n: e.n, h, s, l };
    }).sort((a, b) => b.n - a.n);
    if (farben.length === 0) return null;
    // Primär: häufige, eher dunkle Farbe; Akzent: häufige, kräftige Farbe mit anderem Farbton.
    const primaer = farben.slice(0, 8).sort((a, b) => (a.l - b.l) - (b.n - a.n) / (farben[0].n * 4))[0];
    const abstand = (a, b) => Math.min(Math.abs(a.h - b.h), 360 - Math.abs(a.h - b.h));
    const akzent = farben.find((f) => f !== primaer && f.s > 0.35 && (abstand(f, primaer) > 30 || Math.abs(f.l - primaer.l) > 0.25))
      || farben.find((f) => f !== primaer) || { hex: mischen(primaer.hex, '#ffffff', 0.35) };
    return { primaer: primaer.hex, akzent: akzent.hex };
  }

  logoEingabe?.addEventListener('change', () => {
    const datei = logoEingabe.files && logoEingabe.files[0];
    if (!datei) return;
    if (datei.size > 2 * 1024 * 1024) {
      hinweis.textContent = 'Das Logo ist größer als 2 MB.';
      return;
    }
    // Data-URL statt blob:, weil die Content-Security-Policy des Servers blob:-Bilder nicht erlaubt
    const leser = new FileReader();
    leser.onload = () => bildLaden(String(leser.result));
    leser.readAsDataURL(datei);
  });

  function bildLaden(adresse) {
    const bild = new Image();
    bild.onload = () => {
      logoBild.src = adresse;
      logoBild.classList.remove('hidden');
      logoPlatzhalter.classList.add('hidden');
      if (zeichen) {
        zeichen.innerHTML = '';
        const klein = new Image(); klein.src = adresse; klein.alt = ''; klein.className = 'max-h-full max-w-full bg-white object-contain';
        zeichen.appendChild(klein);
      }
      const f = farbenAusBild(bild);
      if (f) {
        feldPrimaer.value = f.primaer;
        feldAkzent.value = f.akzent;
        const karte = document.querySelector('[data-thema-karte="logo"]');
        karte.querySelector('[data-farbe-primaer]').style.background = logoVariablen(f.primaer, f.akzent)['--kbs-primaer'];
        karte.querySelector('[data-farbe-akzent]').style.background = f.akzent;
        karte.querySelector('[data-farbe-papier]').style.background = logoVariablen(f.primaer, f.akzent)['--kbs-papier'];
        karte.querySelector('input').checked = true;
      }
      aktualisieren();
    };
    bild.src = adresse;
  }

  document.querySelectorAll('input[name="thema"]').forEach((r) => r.addEventListener('change', aktualisieren));

  // Eingetragene Vereine stehen im Vereinsregister, alle anderen im Handelsregister (wie Organisationen::registerBezeichnung())
  const rechtsform = document.getElementById('f-rechtsform');
  const registerFeld = document.getElementById('f-handelsregister');
  const registerZeigen = () => {
    if (!rechtsform || !registerFeld) return;
    const verein = rechtsform.value === 'e. V.';
    document.querySelector('label[for="f-handelsregister"]').textContent = verein ? 'Vereinsregister' : 'Handelsregister';
    if (registerFeld.placeholder) registerFeld.placeholder = 'z. B. ' + (verein ? 'VR' : 'HRB') + ' 1234, AG Ansbach';
  };
  rechtsform?.addEventListener('change', registerZeigen);
  registerZeigen();

  // Name der Organisation in der Vorschau
  const nameFeld = document.querySelector('[data-vorschau-name]');
  const ausgabe = document.querySelector('[data-vorschau-ausgabe]');
  const nameZeigen = () => { if (ausgabe && nameFeld) ausgabe.textContent = nameFeld.value.trim() || 'Ihre Organisation'; };
  nameFeld?.addEventListener('input', nameZeigen);
  nameZeigen();
  // Die Seite startet im Erscheinungsbild der Suite; nur nach einem Fehler beim Absenden gleich mit dem gewählten Thema.
  if (document.getElementById('registrierung')?.hasAttribute('data-thema-vorschau')) aktualisieren();
})();
