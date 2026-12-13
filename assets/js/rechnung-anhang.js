// Dateianhänge einer Rechnung: jede Datei wird einzeln hochgeladen, damit eine Anfrage nie größer als eine Datei ist.
(function () {
  'use strict';
  const wurzel = document.getElementById('rechnung-anhaenge');
  if (!wurzel) return;
  const { api, csrf, rechnung, formular } = wurzel.dataset;
  const max = Number(wurzel.dataset.max);
  const maxBytes = Number(wurzel.dataset.maxBytes);
  const entfernbar = wurzel.dataset.entfernbar === '1';
  const neuLaden = wurzel.dataset.neuLaden === '1';
  const eingabe = wurzel.querySelector('[data-eingabe]');
  const knopf = wurzel.querySelector('[data-waehlen]');
  const liste = wurzel.querySelector('[data-dateien]');
  const meldung = wurzel.querySelector('[data-meldung]');
  const zaehler = wurzel.querySelector('[data-zaehler]');
  let dateien = JSON.parse(wurzel.dataset.liste || '[]');
  let laeuft = false;

  function melden(text, fehler) {
    meldung.textContent = text;
    meldung.classList.toggle('text-minus', !!fehler);
    meldung.hidden = text === '';
  }

  // Während eines Uploads nicht speichern: Die Datei hinge sonst noch nicht an der Rechnung.
  function sperren(an) {
    laeuft = an;
    knopf.disabled = an || dateien.length >= max;
    const form = wurzel.closest('form');
    if (form) form.querySelectorAll('button:not([type="button"])').forEach((b) => { b.disabled = an; });
    liste.querySelectorAll('button').forEach((b) => { b.disabled = an; });
  }

  function zeigen() {
    liste.textContent = '';
    dateien.forEach((d) => {
      const li = document.createElement('li');
      li.className = 'flex items-center gap-3 px-3 py-2 text-sm';
      const link = document.createElement('a');
      link.className = 'min-w-0 flex-1 truncate underline';
      link.href = api + '?id=' + d.id;
      link.textContent = d.name;
      link.title = d.name;
      const groesse = document.createElement('span');
      groesse.className = 'shrink-0 text-xs text-leise';
      groesse.textContent = d.groesse;
      li.append(link, groesse);
      if (entfernbar) {
        const weg = document.createElement('button');
        weg.type = 'button';
        weg.className = 'btn btn-geist btn-klein shrink-0';
        weg.textContent = 'Entfernen';
        weg.setAttribute('aria-label', d.name + ' entfernen');
        weg.addEventListener('click', () => entfernen(d));
        li.append(weg);
      }
      liste.append(li);
    });
    zaehler.textContent = dateien.length + ' von ' + max;
    sperren(laeuft);
  }

  async function anfrage(felder) {
    const daten = new FormData();
    daten.append('rechnung_id', rechnung);
    daten.append('formular', formular);
    Object.entries(felder).forEach(([k, v]) => daten.append(k, v));
    const antwort = await fetch(api, { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: daten, credentials: 'same-origin' });
    let json;
    try { json = await antwort.json(); } catch { throw new Error('Das hat nicht geklappt. Bitte die Seite neu laden.'); }
    if (!json.ok) throw new Error(json.fehler);
    dateien = json.anhaenge;
  }

  async function entfernen(d) {
    if (!window.confirm('„' + d.name + '“ entfernen?')) return;
    sperren(true);
    try {
      await anfrage({ aktion: 'entfernen', id: d.id });
      if (neuLaden) { window.location.reload(); return; }
      melden('„' + d.name + '“ entfernt.');
    } catch (f) {
      melden(f.message, true);
    }
    laeuft = false;
    zeigen();
  }

  async function hochladen(neue) {
    const fehler = [];
    let fertig = 0;
    sperren(true);
    for (const datei of neue) {
      if (dateien.length >= max) { fehler.push('Höchstens ' + max + ' Anhänge je Rechnung.'); break; }
      if (datei.size > maxBytes) { fehler.push('„' + datei.name + '“ ist größer als ' + maxBytes / 1048576 + ' MB.'); continue; }
      melden('„' + datei.name + '“ wird hochgeladen …');
      try {
        await anfrage({ aktion: 'hochladen', datei });
        fertig++;
        zeigen();
      } catch (f) {
        fehler.push('„' + datei.name + '“: ' + f.message);
      }
    }
    if (neuLaden && fertig && !fehler.length) { window.location.reload(); return; }
    laeuft = false;
    zeigen();
    melden(fehler.length ? fehler.join(' ') : fertig + (fertig === 1 ? ' Datei hochgeladen.' : ' Dateien hochgeladen.'), fehler.length > 0);
  }

  knopf.addEventListener('click', () => eingabe.click());
  eingabe.addEventListener('change', () => {
    const neue = [...eingabe.files];
    eingabe.value = '';
    if (neue.length) hochladen(neue);
  });
  zeigen();
})();
