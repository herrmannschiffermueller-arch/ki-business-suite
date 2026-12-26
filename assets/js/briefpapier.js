// Briefpapier aus PDF oder Word: wandelt die erste Seite im Browser in ein JPG um und legt es statt der gewählten Datei in
// das Dateifeld (input[data-briefpapier]). Der Server bekommt nur das JPG und prüft es wie jedes andere Briefpapier
// (lib/RechnungBriefpapier.php). Die Bibliotheken unter vendor/ werden erst geladen, wenn eine solche Datei gewählt ist.
(function () {
  'use strict';
  const VENDOR = new URL('vendor/', document.currentScript.src).href;
  const BREITE = 1654; // A4 bei 200 dpi
  const HOEHE = 2339;
  const MAX_JPG = 3 * 1024 * 1024; // wie RechnungBriefpapier::MAX_BYTES
  const MAX_ORIGINAL = 20 * 1024 * 1024;

  /** Fehler, dessen Text für Benutzer gedacht ist. */
  class Hinweis extends Error {}

  function artVon(datei) {
    if (/\.pdf$/i.test(datei.name) || datei.type === 'application/pdf') return 'pdf';
    if (/\.docx$/i.test(datei.name)) return 'docx';
    return /\.(docm?|dotx?|odt|rtf)$/i.test(datei.name) ? 'fremd' : 'bild';
  }

  /** Gleiche Grenze wie auf dem Server: Seitenverhältnis 210 × 297, kleine Abweichungen sind erlaubt. */
  function a4Pruefen(breite, hoehe) {
    if (!(Math.abs(hoehe / breite - 297 / 210) <= 0.03)) throw new Hinweis('Die erste Seite muss das Format A4 hoch haben.');
  }

  function leinwand() {
    const c = document.createElement('canvas');
    c.width = BREITE;
    c.height = HOEHE;
    const ctx = c.getContext('2d');
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, BREITE, HOEHE);
    return [c, ctx];
  }

  async function ausPdf(datei) {
    const pdfjs = await import(VENDOR + 'pdfjs/pdf.min.js');
    pdfjs.GlobalWorkerOptions.workerSrc = VENDOR + 'pdfjs/pdf.worker.min.js';
    const auftrag = pdfjs.getDocument({
      data: new Uint8Array(await datei.arrayBuffer()), isEvalSupported: false,
      standardFontDataUrl: VENDOR + 'pdfjs/standard_fonts/', wasmUrl: VENDOR + 'pdfjs/wasm/', iccUrl: VENDOR + 'pdfjs/iccs/',
    });
    try {
      const pdf = await auftrag.promise;
      const seite = await pdf.getPage(1);
      const mass = seite.getViewport({ scale: 1 });
      a4Pruefen(mass.width, mass.height);
      const [c] = leinwand();
      await seite.render({
        canvas: c, viewport: seite.getViewport({ scale: BREITE / mass.width }), background: '#ffffff',
        transform: [1, 0, 0, HOEHE / (mass.height * BREITE / mass.width), 0, 0],
      }).promise;
      return [c, pdf.numPages];
    } catch (e) {
      if (e instanceof Hinweis) throw e;
      if (e?.name === 'PasswordException') throw new Hinweis('Das PDF ist mit einem Passwort geschützt. Bitte ohne Passwort speichern.');
      if (e?.name === 'InvalidPDFException') throw new Hinweis('Die Datei ist kein lesbares PDF.');
      throw e;
    } finally {
      auftrag.destroy();
    }
  }

  function skript(src) {
    return new Promise((ok, fehler) => {
      const s = document.createElement('script');
      s.src = src;
      s.onload = ok;
      s.onerror = () => fehler(new Error('Nicht geladen: ' + src));
      document.head.appendChild(s);
    });
  }

  /** Textfelder und gezeichnete Formen stellt docx-preview nicht dar; ohne Warnung fehlte ein Teil des Briefkopfs. */
  async function hatFormen(datei) {
    const zip = await window.JSZip.loadAsync(datei);
    const teile = zip.file(/^word\/(document|header\d*|footer\d*)\.xml$/);
    const texte = await Promise.all(teile.map((t) => t.async('string')));
    return texte.some((xml) => /<(w:txbxContent|wps:wsp|wpg:wgp|v:shape|v:rect|v:line)\b/.test(xml));
  }

  async function ausWord(datei) {
    if (!window.JSZip) await skript(VENDOR + 'docx/jszip.min.js');
    if (!window.docx) await skript(VENDOR + 'docx/docx-preview.min.js');
    // Außerhalb des Sichtfelds aufbauen, damit Maße gemessen werden können
    const buehne = document.createElement('div');
    buehne.style.cssText = 'position:fixed;left:-20000px;top:0;width:1400px;visibility:hidden';
    buehne.setAttribute('aria-hidden', 'true');
    const stile = document.createElement('div');
    const inhalt = document.createElement('div');
    buehne.append(stile, inhalt);
    document.body.appendChild(buehne);
    try {
      try {
        await window.docx.renderAsync(datei, inhalt, stile, { inWrapper: false, useBase64URL: true, renderAltChunks: false, renderComments: false, experimental: true });
      } catch (e) {
        throw new Hinweis('Die Datei ist kein lesbares Word-Dokument (DOCX).');
      }
      const seiten = inhalt.querySelectorAll('section.docx');
      const seite = seiten[0];
      if (!seite) throw new Hinweis('Das Word-Dokument enthält keine Seite.');
      await new Promise((r) => { setTimeout(r, 600); }); // docx-preview setzt Tabulatoren erst nach 500 ms
      const breite = parseFloat(getComputedStyle(seite).width);
      const hoehe = parseFloat(getComputedStyle(seite).minHeight);
      a4Pruefen(breite, hoehe);
      // Als SVG zeichnen: Der Browser setzt die Seite mit seiner eigenen Textdarstellung, alles bleibt auf diesem Gerät
      const huelle = document.createElement('div');
      huelle.setAttribute('style', 'width:' + breite + 'px;height:' + hoehe + 'px;overflow:hidden;background:#fff');
      const kopie = seite.cloneNode(true);
      kopie.style.boxShadow = 'none';
      kopie.style.margin = '0';
      huelle.append(...[...stile.querySelectorAll('style')].map((s) => s.cloneNode(true)), kopie);
      const svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' + BREITE + '" height="' + HOEHE + '" viewBox="0 0 ' + breite + ' ' + hoehe + '" preserveAspectRatio="none">'
        + '<foreignObject width="' + breite + '" height="' + hoehe + '">' + new XMLSerializer().serializeToString(huelle) + '</foreignObject></svg>';
      const bild = new Image();
      bild.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
      await bild.decode();
      const [c, ctx] = leinwand();
      ctx.drawImage(bild, 0, 0, BREITE, HOEHE);
      return [c, seiten.length, await hatFormen(datei)];
    } finally {
      buehne.remove();
    }
  }

  function istLeer(c) {
    const klein = document.createElement('canvas');
    klein.width = 210;
    klein.height = 297;
    const ctx = klein.getContext('2d');
    ctx.drawImage(c, 0, 0, 210, 297);
    return ctx.getImageData(0, 0, 210, 297).data.every((wert) => wert > 250);
  }

  async function alsJpg(c) {
    for (const guete of [0.9, 0.8, 0.65, 0.5]) {
      const blob = await new Promise((r) => { c.toBlob(r, 'image/jpeg', guete); });
      if (blob && blob.size <= MAX_JPG) return blob;
    }
    throw new Hinweis('Das Briefpapier ist zu groß (höchstens 3 MB nach der Umwandlung).');
  }

  document.querySelectorAll('input[type="file"][data-briefpapier]').forEach((feld) => {
    const stand = document.createElement('p');
    stand.className = 'hilfe';
    stand.setAttribute('role', 'status');
    stand.hidden = true;
    const vorschau = document.createElement('img');
    vorschau.className = 'mt-2 rounded border border-linie bg-white';
    vorschau.style.width = '12rem';
    vorschau.alt = 'Vorschau des umgewandelten Briefpapiers';
    vorschau.hidden = true;
    feld.insertAdjacentElement('afterend', stand);
    stand.insertAdjacentElement('afterend', vorschau);
    const sagen = (text, fehler) => {
      stand.textContent = text;
      stand.classList.toggle('text-minus', !!fehler);
      stand.hidden = !text;
    };
    let lauf = 0; // wird während der Umwandlung neu gewählt, zählt nur die letzte Datei

    feld.addEventListener('change', async () => {
      const ich = ++lauf;
      const datei = feld.files[0];
      feld.setCustomValidity('');
      if (vorschau.src) URL.revokeObjectURL(vorschau.src);
      vorschau.removeAttribute('src');
      vorschau.hidden = true;
      sagen('');
      const art = datei ? artVon(datei) : 'bild';
      if (art === 'bild') return;
      feld.setCustomValidity('Die Datei wird noch umgewandelt. Bitte einen Moment warten.'); // hält das Absenden auf
      sagen('Die erste Seite wird in ein Bild umgewandelt …');
      try {
        if (art === 'fremd') throw new Hinweis('Dieses Format geht nicht. Bitte als PDF oder DOCX speichern.');
        if (datei.size > MAX_ORIGINAL) throw new Hinweis('Die Datei ist zu groß (höchstens 20 MB).');
        const [c, seiten, formen] = art === 'pdf' ? await ausPdf(datei) : await ausWord(datei);
        if (istLeer(c)) throw new Hinweis('Die erste Seite ist leer.' + (art === 'docx' ? ' Bitte das Dokument in Word als PDF speichern und das PDF hochladen.' : ''));
        const jpg = await alsJpg(c);
        if (ich !== lauf) return;
        const ablage = new DataTransfer();
        ablage.items.add(new File([jpg], datei.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }));
        feld.files = ablage.files;
        vorschau.src = URL.createObjectURL(jpg);
        vorschau.hidden = false;
        if (formen) {
          sagen('Achtung: „' + datei.name + '“ enthält Textfelder oder gezeichnete Formen, die im Bild fehlen können. Bitte das Dokument in Word als PDF speichern und das PDF hochladen.', true);
        } else sagen('Umgewandelt aus „' + datei.name + '“' + (seiten > 1 ? ', verwendet wird nur Seite 1 von ' + seiten : '') + '. '
          + (art === 'docx' ? 'Bitte die Vorschau prüfen: Word-Dateien können leicht abweichen. Genauer wird es, wenn du sie in Word als PDF speicherst.' : 'Bitte die Vorschau prüfen.'));
      } catch (e) {
        if (ich !== lauf) return;
        feld.value = '';
        sagen(e instanceof Hinweis ? e.message : 'Die Datei konnte nicht umgewandelt werden. Bitte als JPG speichern und erneut versuchen.', true);
        if (!(e instanceof Hinweis)) console.error(e);
      }
      feld.setCustomValidity('');
    });
  });
})();
