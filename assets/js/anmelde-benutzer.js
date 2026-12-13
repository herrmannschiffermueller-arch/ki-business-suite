// Anmeldeseite: Kennt dieses Gerät die eingegebene Organisation, ersetzt eine Auswahlliste das Feld „Benutzername“.
// Abgeschickt wird immer das Eingabefeld; die Auswahl trägt nur den Benutzernamen dort ein.
(function () {
  'use strict';

  const feld = document.getElementById('benutzername');
  const kennung = document.getElementById('kennung');
  const auswahl = document.getElementById('benutzer-auswahl');
  const beschriftung = document.querySelector('label[for="benutzername"]');
  if (!feld || !kennung || !auswahl || !beschriftung) return;

  const ANDERER = '*'; // kein zulässiger Benutzername
  let gezeigt = '';    // Organisations-ID, zu der die Liste gehört
  let anfrage = 0;

  function ansicht(liste, eingabe) {
    auswahl.classList.toggle('hidden', !liste);
    auswahl.required = liste && !eingabe;
    feld.classList.toggle('hidden', !eingabe);
    feld.classList.toggle('mt-2', liste && eingabe);
    feld.required = eingabe;
    beschriftung.htmlFor = liste ? auswahl.id : feld.id;
  }

  function zuruecksetzen() {
    if (!gezeigt) return;
    gezeigt = '';
    if (!auswahl.classList.contains('hidden') && feld.classList.contains('hidden')) feld.value = '';
    auswahl.replaceChildren();
    ansicht(false, true);
  }

  function fuellen(benutzer) {
    auswahl.replaceChildren(new Option('Bitte wählen …', ''));
    benutzer.forEach((b) => auswahl.add(new Option(b.name + ' (' + b.benutzername + ')', b.benutzername)));
    auswahl.add(new Option('Anderer Benutzer …', ANDERER));
    const getippt = feld.value.trim().toLowerCase();
    const treffer = benutzer.find((b) => b.benutzername === getippt) || (benutzer.length === 1 && !getippt ? benutzer[0] : null);
    if (treffer) {
      auswahl.value = feld.value = treffer.benutzername;
    } else if (getippt) {
      auswahl.value = ANDERER;
    }
    ansicht(true, auswahl.value === ANDERER);
  }

  async function laden() {
    const m = /^(?:KBS-?)?(\d{6})$/i.exec(kennung.value.replace(/[\s_]+/g, ''));
    const id = m ? 'KBS-' + m[1] : '';
    if (id === gezeigt && id) return;
    const nummer = ++anfrage;
    zuruecksetzen();
    if (!id) return;
    try {
      const antwort = await fetch(kennung.dataset.benutzerQuelle + '?kennung=' + encodeURIComponent(id), { cache: 'no-store', credentials: 'same-origin' });
      if (!antwort.ok) return;
      const { benutzer } = await antwort.json();
      if (nummer !== anfrage || !benutzer.length) return;
      gezeigt = id;
      fuellen(benutzer);
    } catch (e) {
      // Ohne Liste bleibt das Eingabefeld
    }
  }

  auswahl.addEventListener('change', () => {
    const anderer = auswahl.value === ANDERER;
    feld.value = anderer ? '' : auswahl.value;
    ansicht(true, anderer);
    if (anderer) feld.focus();
  });
  kennung.addEventListener('input', laden);
  kennung.addEventListener('change', laden);
  laden();
})();
