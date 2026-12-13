// Notizblock: speichert die geöffnete Notiz automatisch, lädt Anhänge hoch und sichert vor jedem Verlassen den letzten Stand.
(function () {
  'use strict';

  const notiz = document.getElementById('notiz');
  if (!notiz || notiz.hasAttribute('data-papierkorb')) return;

  const basis = document.querySelector('meta[name="basis"]').content.replace(/\/$/, '');
  const csrf = document.querySelector('meta[name="csrf"]').content;
  const status = document.getElementById('notiz-status');
  const felder = Array.from(notiz.querySelectorAll('[data-feld]'));
  let version = Number(notiz.dataset.version);
  let geaendert = false;
  let konflikt = false;
  let laeuft = null; // laufendes Speichern (Promise), nie zwei gleichzeitig
  let warten = 0;

  const meldung = (text, fehler) => {
    status.textContent = text;
    status.classList.toggle('text-minus', !!fehler);
    status.classList.toggle('font-semibold', !!fehler);
  };

  async function senden(daten) {
    daten.append('id', notiz.dataset.id);
    const antwort = await fetch(basis + '/notizen/api.php', { method: 'POST', body: daten, headers: { 'X-CSRF-Token': csrf } });
    let json = null;
    try { json = await antwort.json(); } catch (e) { /* z. B. Anmeldeseite nach abgelaufener Sitzung */ }
    if (!json) throw new Error('Du bist vermutlich nicht mehr angemeldet. Sichere deinen Text und lade die Seite neu.');
    if (!json.ok) {
      const fehler = new Error(json.fehler);
      fehler.konflikt = antwort.status === 409;
      throw fehler;
    }
    return json;
  }

  async function speichern() {
    clearTimeout(warten);
    if (laeuft) await laeuft;
    if (!geaendert || konflikt) return !konflikt;
    geaendert = false;
    const daten = new FormData();
    daten.append('aktion', 'speichern');
    daten.append('version', String(version));
    felder.forEach((f) => daten.append(f.dataset.feld, f.type === 'checkbox' ? (f.checked ? '1' : '') : f.value));
    meldung('Wird gespeichert …');
    laeuft = senden(daten).then((json) => {
      version = json.version;
      meldung('Gespeichert.');
      return true;
    }).catch((e) => {
      geaendert = true;
      konflikt = !!e.konflikt;
      meldung('Nicht gespeichert: ' + e.message, true);
      return false;
    });
    const ok = await laeuft;
    laeuft = null;
    return ok;
  }

  const vormerken = () => {
    geaendert = true;
    if (konflikt) return;
    meldung('Noch nicht gespeichert …');
    clearTimeout(warten);
    warten = setTimeout(speichern, 900);
  };
  felder.forEach((f) => {
    f.addEventListener('input', vormerken);
    f.addEventListener('change', () => { vormerken(); speichern(); });
  });

  const erledigt = document.getElementById('notiz-erledigt');
  const datum = document.getElementById('notiz-erinnerung');
  if (erledigt && datum) datum.addEventListener('change', () => { erledigt.hidden = datum.value === ''; });

  // Knöpfe (anheften, Papierkorb …) und Verweise laden die Seite neu: vorher den letzten Stand sichern
  notiz.querySelectorAll('form[data-erst-speichern]').forEach((form) => form.addEventListener('submit', async (e) => {
    if (!geaendert && !laeuft) return;
    e.preventDefault();
    if (await speichern()) form.submit();
  }));
  document.addEventListener('click', async (e) => {
    const verweis = e.target.closest('a[href]');
    if (!verweis || e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0 || (!geaendert && !laeuft)) return;
    e.preventDefault();
    if (await speichern()) window.location.href = verweis.href;
  });
  window.addEventListener('beforeunload', (e) => {
    if (geaendert || laeuft) e.preventDefault();
  });
  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
      e.preventDefault();
      speichern();
    }
  });

  // ---------- Anhänge ----------
  const liste = document.getElementById('notiz-anhaenge');
  const eingabe = document.getElementById('notiz-datei');

  const zeichnen = (anhaenge) => {
    liste.replaceChildren(...anhaenge.map((a) => {
      const li = document.createElement('li');
      li.className = 'flex min-h-11 items-center gap-3 py-1';
      const link = document.createElement('a');
      link.className = 'min-w-0 flex-1 py-2 [overflow-wrap:anywhere]';
      link.href = a.url;
      link.textContent = a.name;
      const groesse = document.createElement('span');
      groesse.className = 'shrink-0 text-sm text-leise';
      groesse.textContent = a.groesse;
      const weg = document.createElement('button');
      weg.type = 'button';
      weg.className = 'btn btn-geist btn-klein max-sm:min-h-11';
      weg.dataset.anhangEntfernen = a.id;
      weg.setAttribute('aria-label', a.name + ' entfernen');
      weg.textContent = 'Entfernen';
      li.append(link, groesse, weg);
      return li;
    }));
  };

  eingabe.addEventListener('change', async () => {
    const dateien = Array.from(eingabe.files);
    eingabe.disabled = true;
    try {
      for (const datei of dateien) {
        if (datei.size > Number(eingabe.dataset.max)) throw new Error('„' + datei.name + '“ ist zu groß (höchstens ' + Number(eingabe.dataset.max) / 1048576 + ' MB).');
        meldung('„' + datei.name + '“ wird hochgeladen …');
        const daten = new FormData();
        daten.append('aktion', 'hochladen');
        daten.append('datei', datei);
        zeichnen((await senden(daten)).anhaenge);
      }
      meldung(dateien.length === 1 ? 'Datei angehängt.' : 'Dateien angehängt.');
    } catch (e) {
      meldung(e.message, true);
    }
    eingabe.value = '';
    eingabe.disabled = false;
  });

  liste.addEventListener('click', async (e) => {
    const knopf = e.target.closest('[data-anhang-entfernen]');
    if (!knopf || !window.confirm('Diesen Anhang entfernen?')) return;
    const daten = new FormData();
    daten.append('aktion', 'entfernen');
    daten.append('anhang', knopf.dataset.anhangEntfernen);
    try {
      zeichnen((await senden(daten)).anhaenge);
      meldung('Anhang entfernt.');
    } catch (fehler) {
      meldung(fehler.message, true);
    }
  });
})();
