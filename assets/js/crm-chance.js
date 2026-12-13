// Verkaufschance: Ansprechpartner nach der gewählten Firma filtern; Wahl eines Ansprechpartners setzt seine Firma.
(function () {
  const firma = document.querySelector('[data-firma-auswahl]');
  const ap = document.querySelector('[data-ansprechpartner-auswahl]');
  if (!firma || !ap) return;
  const optionen = Array.from(ap.options).filter((o) => o.value !== '');

  function filtern() {
    const f = firma.value;
    optionen.forEach((o) => {
      const passt = f === '' || o.dataset.firma === f || o.dataset.firma === '0';
      o.hidden = !passt;
      o.disabled = !passt;
    });
    const gewaehlt = ap.selectedOptions[0];
    if (gewaehlt && gewaehlt.disabled) ap.value = '';
  }

  firma.addEventListener('change', filtern);
  ap.addEventListener('change', () => {
    const o = ap.selectedOptions[0];
    if (o && o.value !== '' && o.dataset.firma !== '0' && firma.value === '') {
      if (Array.from(firma.options).some((f) => f.value === o.dataset.firma)) {
        firma.value = o.dataset.firma;
        filtern();
      }
    }
  });
  filtern();
})();
