// Geschäftsbrief: Anschrift aus Kontakten, KI-Entwurf, PDF nach dem Zwischenspeichern.
(() => {
  const form = document.getElementById('brief');
  if (!form) return;
  const fehlerFeld = form.querySelector('[data-fehler]');
  const feld = (name) => form.elements.namedItem(name);
  let geaendert = false;

  const zeige = (text) => {
    fehlerFeld.textContent = text;
    fehlerFeld.classList.toggle('hidden', text === '');
    if (text !== '') fehlerFeld.scrollIntoView({ block: 'nearest' });
  };

  const rufe = async (aktion) => {
    const d = new FormData(form);
    d.set('aktion', aktion);
    let antwort;
    try {
      antwort = await fetch(form.dataset.api, { method: 'POST', body: d, credentials: 'same-origin' });
    } catch {
      throw new Error('Keine Verbindung zum Server.');
    }
    let json;
    try {
      json = await antwort.json();
    } catch {
      throw new Error(antwort.redirected ? 'Du bist nicht mehr angemeldet. Bitte melde dich in einem neuen Tab an.' : 'Unerwartete Antwort des Servers.');
    }
    if (json.fehler) throw new Error(json.fehler);
    return json;
  };

  // Knopf während der Anfrage sperren
  const beschaeftigt = async (knopf, text, arbeit) => {
    const vorher = knopf.textContent;
    knopf.disabled = true;
    knopf.textContent = text;
    zeige('');
    try {
      await arbeit();
    } catch (f) {
      zeige(f.message);
    } finally {
      knopf.disabled = false;
      knopf.textContent = vorher;
    }
  };

  form.addEventListener('input', () => { geaendert = true; });
  form.addEventListener('submit', () => { geaendert = false; });
  window.addEventListener('beforeunload', (e) => { if (geaendert) e.preventDefault(); });

  feld('kontakt_id')?.addEventListener('change', async (e) => {
    if (e.target.value === '') return;
    zeige('');
    try {
      const v = await rufe('kontakt');
      feld('empfaenger').value = v.empfaenger;
      feld('anrede').value = v.anrede;
      geaendert = true;
    } catch (f) {
      zeige(f.message);
    }
  });

  form.querySelector('[data-entwurf]')?.addEventListener('click', (e) => {
    if (feld('text').value.trim() !== '' && !window.confirm('Der vorhandene Text wird durch den Entwurf ersetzt. Fortfahren?')) return;
    beschaeftigt(e.currentTarget, 'Entwurf wird erstellt …', async () => {
      const v = await rufe('entwurf');
      feld('betreff').value = v.betreff;
      window.KbsFormat.setzeText(feld('text'), v.text);
      geaendert = true;
    });
  });

  form.querySelectorAll('[data-pdf-oeffnen]').forEach((knopf) => {
    knopf.addEventListener('click', () => {
      const vorschau = knopf.dataset.pdfOeffnen === 'vorschau';
      // Fenster sofort beim Klick öffnen, sonst blockt der Browser es nach der Anfrage
      const fenster = vorschau ? window.open('', '_blank') : null;
      beschaeftigt(knopf, 'Einen Moment …', async () => {
        let id;
        try {
          ({ id } = await rufe('speichern'));
        } catch (f) {
          fenster?.close();
          throw f;
        }
        feld('id').value = id;
        geaendert = false;
        const seite = new URL(window.location.href);
        seite.searchParams.set('id', id);
        window.history.replaceState(null, '', seite);
        const pdf = new URL(form.dataset.pdf, window.location.href);
        pdf.searchParams.set('id', id);
        if (!vorschau) pdf.searchParams.set('download', '1');
        if (fenster) {
          fenster.opener = null;
          fenster.location.replace(pdf);
        } else {
          window.location.assign(pdf);
        }
      });
    });
  });
})();
