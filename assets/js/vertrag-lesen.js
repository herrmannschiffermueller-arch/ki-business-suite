// App „Verträge“: Die KI liest eine gewählte oder schon gespeicherte Datei und füllt das Formular. Gespeichert wird erst mit „Speichern“.
(() => {
  const form = document.querySelector('form[data-vertrag-lesen]');
  if (!form) return;
  const dateien = form.querySelector('#f-dateien');
  const neu = form.querySelector('[data-lesen-neu]');
  const status = form.querySelector('[data-lesen-status]');
  const knoepfe = () => form.querySelectorAll('[data-lesen-neu], [data-lesen-datei]');

  const melde = (text, art) => {
    status.textContent = text;
    status.className = 'hinweis sm:col-span-6' + (art ? ' hinweis-' + art : '') + (text === '' ? ' hidden' : '');
  };

  dateien.addEventListener('change', () => neu.classList.toggle('hidden', dateien.files.length === 0));

  // Gefundene Werte ersetzen die im Formular; der Vertragstext nur, wenn das Feld leer ist
  const fuelle = (felder) => {
    Object.entries(felder).forEach(([name, wert]) => {
      const feld = form.elements.namedItem(name);
      if (!feld || (name === 'text' && feld.value.trim() !== '')) return;
      feld.value = wert;
      feld.dispatchEvent(new Event('input', { bubbles: true }));
      feld.dispatchEvent(new Event('change', { bubbles: true }));
    });
  };

  const lese = async (knopf, ergaenze) => {
    const daten = new FormData();
    daten.set('csrf', form.elements.namedItem('csrf').value);
    daten.set('vertrag', form.dataset.vertragLesen);
    ergaenze(daten);
    const beschriftung = knopf.textContent;
    knoepfe().forEach((k) => { k.disabled = true; });
    knopf.textContent = 'Die KI liest …';
    melde('Die KI liest die Datei. Das kann eine Minute dauern.', '');
    try {
      const antwort = await fetch(form.dataset.lesenZiel, { method: 'POST', body: daten, credentials: 'same-origin' });
      const json = await antwort.json().catch(() => {
        throw new Error(antwort.redirected ? 'Du bist nicht mehr angemeldet. Bitte melde dich in einem neuen Tab an.' : 'Unerwartete Antwort des Servers.');
      });
      if (json.fehler) throw new Error(json.fehler);
      fuelle(json.felder);
      let text = 'Aus „' + json.datei + '“ ausgefüllt. Bitte alle Werte prüfen und dann „Speichern“ wählen.';
      if (json.lieferant && !json.felder.kontakt_id) text += ' Lieferant laut Vertrag: „' + json.lieferant + '“ – bitte selbst wählen oder zuerst anlegen.';
      if (json.fehlt.length) text += ' Nicht erkannt und unverändert: ' + json.fehlt.join(', ') + '.';
      if (!json.felder.text) text += ' Der Vertragstext ließ sich nicht übernehmen (Scan oder Foto).';
      melde(text, 'ok');
    } catch (f) {
      melde(f instanceof TypeError ? 'Keine Verbindung zum Server.' : f.message, 'fehler');
    } finally {
      knoepfe().forEach((k) => { k.disabled = false; });
      knopf.textContent = beschriftung;
      status.scrollIntoView({ block: 'nearest' });
    }
  };

  neu.addEventListener('click', () => lese(neu, (d) => d.set('datei[]', dateien.files[0])));
  form.querySelectorAll('[data-lesen-datei]').forEach((k) => k.addEventListener('click', () => lese(k, (d) => d.set('datei_id', k.dataset.lesenDatei))));
})();
