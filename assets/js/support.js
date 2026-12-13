// Support-Formular: Telefonfeld nur bei „Bitte ruft mich zurück“ zeigen und dann verlangen.
(function () {
  'use strict';
  const kaestchen = document.querySelector('[data-rueckruf]');
  const feld = document.querySelector('[data-rueckruf-feld]');
  if (!kaestchen || !feld) return;
  const anpassen = () => {
    feld.hidden = !kaestchen.checked;
    feld.querySelector('input').required = kaestchen.checked;
  };
  kaestchen.addEventListener('change', anpassen);
  anpassen();
})();
