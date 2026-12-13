// Wissensdatenbank: Werkzeugleiste und Vorschau des Markdown-Editors.
(function () {
  const text = document.querySelector('[data-wissen-text]');
  const vorschau = document.querySelector('[data-wissen-vorschau]');
  if (!text || !vorschau) return;

  // Werkzeugleiste: „|“ im Muster steht für die Auswahl bzw. den Cursor
  document.querySelectorAll('[data-wissen-werkzeuge] button').forEach((knopf) => knopf.addEventListener('click', () => {
    const von = text.selectionStart;
    const bis = text.selectionEnd;
    const auswahl = text.value.slice(von, bis);
    let neu;
    let cursor;
    if (knopf.dataset.fuege) {
      const [vorn, hinten] = knopf.dataset.fuege.split('|');
      neu = vorn + auswahl + hinten;
      cursor = auswahl ? von + neu.length : von + vorn.length;
    } else {
      const zeilenanfang = text.value.lastIndexOf('\n', von - 1) + 1;
      text.setRangeText(knopf.dataset.zeile, zeilenanfang, zeilenanfang, 'end');
      text.focus();
      text.dispatchEvent(new Event('input'));
      return;
    }
    text.setRangeText(neu, von, bis, 'end');
    text.setSelectionRange(cursor, cursor);
    text.focus();
    text.dispatchEvent(new Event('input'));
  }));

  // Vorschau: der Server rendert das Markdown (maskiert); die Antwort ist fertiges, sicheres HTML
  let timer = null;
  let anfrage = 0;
  const aktualisieren = async () => {
    const nummer = ++anfrage;
    const daten = new FormData();
    daten.set('text', text.value);
    daten.set('fassung', text.dataset.fassung || '0');
    daten.set('csrf', text.dataset.csrf || '');
    try {
      const antwort = await fetch(text.dataset.vorschauUrl, { method: 'POST', body: daten, credentials: 'same-origin' });
      if (nummer !== anfrage) return;
      // Eine Umleitung bedeutet: nicht mehr angemeldet – dann nie fremdes HTML (die Anmeldeseite) in die Vorschau übernehmen
      if (antwort.redirected || !antwort.ok) {
        vorschau.innerHTML = '<p class="text-sm text-leise">Die Vorschau ist gerade nicht verfügbar. Speichere deinen Entwurf und melde dich bei Bedarf neu an.</p>';
        return;
      }
      vorschau.innerHTML = (await antwort.text()) || '<p class="text-sm text-leise">Die Vorschau erscheint hier.</p>';
    } catch (e) {
      if (nummer === anfrage) vorschau.innerHTML = '<p class="text-sm text-leise">Die Vorschau ist gerade nicht verfügbar.</p>';
    }
  };
  text.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(aktualisieren, 400); });
  aktualisieren();
})();
