// Rechnungsmaske: Vorlagen-Formulare (Wartezustand, Warnung vor Verlust) und KI-Vorschlag für die Einleitung.
(function () {
  'use strict';
  const form = document.getElementById('rechnung-form');
  if (!form) return;

  // Nach dem Auslesen oder einem Eingabefehler stehen schon ungespeicherte Werte im Formular
  let geaendert = 'ungespeichert' in form.dataset;
  form.addEventListener('input', () => { geaendert = true; });
  document.querySelectorAll('form[data-vorlage]').forEach((f) => {
    f.addEventListener('submit', (e) => {
      if (geaendert && !window.confirm('Die noch nicht gespeicherten Eingaben in der Rechnung gehen dabei verloren. Weiter?')) {
        e.preventDefault();
        return;
      }
      const knopf = f.querySelector('button');
      knopf.disabled = true;
      knopf.textContent = f.dataset.vorlage;
    });
  });

  const box = form.querySelector('#ki-einleitung');
  if (!box) return;
  const oeffnen = form.querySelector('#ki-oeffnen');
  const stichworte = box.querySelector('#ki-stichworte');
  const erzeugen = box.querySelector('[data-ki-erzeugen]');
  const meldung = box.querySelector('[data-ki-meldung]');
  const ergebnis = box.querySelector('[data-ki-ergebnis]');
  const ausgabe = box.querySelector('[data-ki-text]');
  const einleitung = form.querySelector('#einleitung');

  const melden = (text, fehler) => {
    meldung.textContent = text;
    meldung.classList.toggle('text-minus', !!fehler);
    meldung.hidden = !text;
  };

  oeffnen.addEventListener('click', () => {
    box.hidden = !box.hidden;
    oeffnen.setAttribute('aria-expanded', String(!box.hidden));
    if (!box.hidden) stichworte.focus();
  });

  async function vorschlagen() {
    const daten = new FormData();
    daten.append('csrf', form.querySelector('[name="csrf"]').value);
    daten.append('stichworte', stichworte.value);
    daten.append('betreff', form.querySelector('#betreff').value);
    const tag = (id) => (form.querySelector(id).value || '').split('-').reverse().join('.');
    daten.append('leistungsdatum', [tag('#leistung-von'), tag('#leistung-bis')].filter(Boolean).join(' – ') || form.querySelector('[name="leistungsdatum"]').value);
    daten.append('text', einleitung.value);
    form.querySelectorAll('#positionen [name$="[text]"]').forEach((i) => daten.append('positionen[]', i.value));
    erzeugen.disabled = true;
    ergebnis.hidden = true;
    melden('Die KI formuliert …');
    try {
      const antwort = await fetch(box.dataset.api, { method: 'POST', body: daten });
      const json = await antwort.json();
      if (!antwort.ok) throw new Error(json.fehler);
      ausgabe.textContent = json.text;
      ergebnis.hidden = false;
      melden('');
    } catch (ex) {
      melden(ex instanceof SyntaxError || ex instanceof TypeError || !ex.message
        ? 'Der Vorschlag ließ sich nicht laden. Bitte lade die Seite neu und versuche es noch einmal.' : ex.message, true);
    } finally {
      erzeugen.disabled = false;
    }
  }

  erzeugen.addEventListener('click', vorschlagen);
  // Eingabetaste im Stichwortfeld erzeugt den Vorschlag, statt die Rechnung zu speichern
  stichworte.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    if (!erzeugen.disabled) vorschlagen();
  });
  box.querySelector('[data-ki-uebernehmen]').addEventListener('click', () => {
    einleitung.value = ausgabe.textContent;
    einleitung.dispatchEvent(new Event('input', { bubbles: true }));
    ergebnis.hidden = true;
    melden('Übernommen.');
    einleitung.focus();
  });
  box.querySelector('[data-ki-verwerfen]').addEventListener('click', () => { ergebnis.hidden = true; });
})();
