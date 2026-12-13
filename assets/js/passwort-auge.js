// Augen-Schalter an Passwortfeldern: zeigt die Eingabe im Klartext und blendet sie wieder aus.
(function () {
  'use strict';
  document.querySelectorAll('[data-passwort-auge]').forEach((knopf) => {
    const feld = document.getElementById(knopf.dataset.passwortAuge);
    if (!feld) return;
    knopf.addEventListener('click', () => {
      const zeigen = feld.type === 'password';
      feld.type = zeigen ? 'text' : 'password';
      knopf.setAttribute('aria-pressed', String(zeigen));
      const text = zeigen ? 'Passwort verbergen' : 'Passwort anzeigen';
      knopf.setAttribute('aria-label', text);
      knopf.title = text;
      knopf.querySelector('.auge-offen').classList.toggle('hidden', zeigen);
      knopf.querySelector('.auge-zu').classList.toggle('hidden', !zeigen);
    });
    // Vor dem Absenden wieder verbergen, damit der Browser das Passwort nicht als Text speichert.
    feld.form?.addEventListener('submit', () => { feld.type = 'password'; });
  });
})();
