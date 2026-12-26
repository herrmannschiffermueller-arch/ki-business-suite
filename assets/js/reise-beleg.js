// Reisekosten – Posten: nur die Felder zur Kostenart zeigen (ohne JavaScript bleiben alle sichtbar)
// und auf Wunsch den gewählten Beleg von der KI auslesen lassen. Gespeichert wird erst mit „Speichern“.
(() => {
  const form = document.querySelector('form[data-posten]');
  const art = form && form.querySelector('[name="art"]');
  if (!art) return;
  const zeigen = () => form.querySelectorAll('[data-arten]').forEach((el) => {
    const an = el.dataset.arten.split(' ').includes(art.value);
    el.hidden = !an;
    el.querySelectorAll('input, select').forEach((f) => { f.disabled = !an; });
  });
  art.addEventListener('change', zeigen);
  zeigen();

  const knopf = form.querySelector('[data-lesen]');
  const dateien = form.querySelector('#f-belege');
  if (!knopf || !dateien) return;
  const status = form.querySelector('[data-lesen-status]');
  const melde = (text, sorte) => {
    status.textContent = text;
    status.className = 'hinweis sm:col-span-6' + (sorte ? ' hinweis-' + sorte : '') + (text === '' ? ' hidden' : '');
  };
  dateien.addEventListener('change', () => knopf.classList.toggle('hidden', dateien.files.length === 0));

  const setze = (name, wert) => {
    const feld = form.elements.namedItem(name);
    if (!feld || wert === '') return;
    feld.value = wert;
    feld.dispatchEvent(new Event('input', { bubbles: true }));
    feld.dispatchEvent(new Event('change', { bubbles: true }));
  };

  const fuelle = (f) => {
    setze('art', f.art); // zuerst: blendet die passenden Felder ein
    setze('datum', f.datum);
    const beschreibung = form.elements.namedItem('text');
    if (beschreibung && beschreibung.value.trim() === '') setze('text', f.aussteller);
    setze('waehrung', f.waehrung);
    // Bei fremder Währung bleibt der Euro-Betrag Sache des Menschen (was wurde abgebucht?)
    setze(f.waehrung === 'EUR' ? 'betrag' : 'original_betrag', f.betrag);
    [7, 19].forEach((satz) => setze('steuer[' + satz + ']', f.steuer[satz] || ''));
  };

  knopf.addEventListener('click', async () => {
    const daten = new FormData();
    daten.set('csrf', form.elements.namedItem('csrf').value);
    daten.set('datei[]', dateien.files[0]);
    knopf.disabled = true;
    knopf.textContent = 'Die KI liest …';
    melde('Die KI liest den Beleg. Das kann eine Minute dauern.', '');
    try {
      const antwort = await fetch(form.dataset.lesenZiel, { method: 'POST', body: daten, credentials: 'same-origin' });
      const json = await antwort.json().catch(() => {
        throw new Error(antwort.redirected ? 'Du bist nicht mehr angemeldet. Bitte melde dich in einem neuen Tab an.' : 'Unerwartete Antwort des Servers.');
      });
      if (json.fehler) throw new Error(json.fehler);
      fuelle(json.felder);
      let text = 'Aus „' + json.datei + '“ ausgefüllt. Bitte alle Werte prüfen und dann „Speichern“ wählen.';
      if (json.felder.waehrung !== 'EUR') text += ' Der Beleg lautet auf ' + json.felder.waehrung + ': Trage den abgebuchten Betrag in Euro selbst ein.';
      melde(text, 'ok');
    } catch (f) {
      melde(f instanceof TypeError ? 'Keine Verbindung zum Server.' : f.message, 'fehler');
    } finally {
      knopf.disabled = false;
      knopf.textContent = 'Mit KI auslesen';
    }
  });
})();
