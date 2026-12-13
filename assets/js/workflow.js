// Kontrollansicht eines Workflows (workflows/lauf.php): Mailfelder nur aktiv, wenn „per E-Mail senden“ angehakt ist.
(function () {
  'use strict';
  const schalter = document.querySelector('[data-mail-schalter]');
  const felder = document.querySelector('[data-mail-felder]');
  if (!schalter || !felder) return;
  const setzen = () => {
    felder.classList.toggle('opacity-50', !schalter.checked);
    felder.querySelectorAll('input, textarea').forEach((f) => { f.disabled = !schalter.checked; });
    document.getElementById('wf-an').required = schalter.checked;
  };
  schalter.addEventListener('change', setzen);
  setzen();
})();
