// Übersicht „Meine Woche“: lädt den Ausschnitt kalender/woche.php nach und blendet das Adressfeld passend zur Wahl ein.
(() => {
  const karte = document.querySelector('[data-woche]');
  if (!karte) return;
  const ziel = karte.querySelector('[data-woche-inhalt]');

  const adresseZeigen = (wahl) => {
    const feld = wahl.form.querySelector('[data-woche-adresse]');
    feld.hidden = wahl.value !== 'ical';
  };

  ziel.addEventListener('change', (e) => {
    if (e.target.matches('[data-woche-quelle]')) adresseZeigen(e.target);
  });

  let nummer = 0; // nur die zuletzt angeforderte Woche anzeigen
  let ansicht = 'woche';
  const titel = document.getElementById('woche-titel');
  const laden = (datum, richtung) => {
    const meine = ++nummer;
    ziel.setAttribute('aria-busy', 'true');
    ziel.classList.add('opacity-50');
    const adresse = karte.dataset.woche + '?ansicht=' + ansicht + (datum ? '&datum=' + encodeURIComponent(datum) : '');
    if (titel) titel.textContent = ansicht === 'monat' ? 'Mein Monat' : 'Meine Woche';
    fetch(adresse, { credentials: 'same-origin' })
    .then((antwort) => {
      // Nach abgelaufener Anmeldung käme die Anmeldeseite zurück: nicht in die Karte setzen
      if (!antwort.ok || !antwort.headers.get('X-KBS-Woche')) throw new Error('keine Woche');
      return antwort.text();
    })
    .then((html) => {
      if (meine !== nummer) return;
      ziel.innerHTML = html;
      ziel.querySelectorAll('[data-woche-quelle]').forEach(adresseZeigen);
      // Wer mit der Tastatur blättert, bleibt auf seinem Knopf („Diese Woche“ verschwindet in der laufenden Woche)
      if (richtung === 'ansicht') ziel.querySelector('[data-woche-ansicht="' + ansicht + '"]')?.focus();
      else if (richtung) (ziel.querySelector('[data-woche-richtung="' + richtung + '"]') || ziel.querySelector('[data-woche-richtung="weiter"]'))?.focus();
    })
    .catch(() => {
      if (meine === nummer) ziel.textContent = 'Der Kalender konnte nicht geladen werden. Bitte die Seite neu laden.';
    })
    .finally(() => {
      if (meine !== nummer) return;
      ziel.removeAttribute('aria-busy');
      ziel.classList.remove('opacity-50');
    });
  };

  ziel.addEventListener('click', (e) => {
    const knopf = e.target.closest('[data-woche-datum]');
    if (!knopf) return;
    if (knopf.dataset.wocheAnsicht) {
      if (knopf.dataset.wocheAnsicht === ansicht) return;
      ansicht = knopf.dataset.wocheAnsicht;
      laden(knopf.dataset.wocheDatum, 'ansicht');
      return;
    }
    laden(knopf.dataset.wocheDatum, knopf.dataset.wocheRichtung);
  });

  laden('', '');
})();
