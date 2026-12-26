// Fahrtenbuch – Fahrt erfassen: Zweck und Geschäftspartner nur bei Dienstfahrten zeigen, km-Stand beim Fahrzeugwechsel
// vorschlagen (nur neue Fahrten) und die gefahrene Strecke anzeigen.
(function () {
  const form = document.querySelector('[data-fahrt]');
  if (!form) return;
  const $ = (n) => form.querySelector('[name="' + n + '"]');
  let staende = {};
  try { staende = JSON.parse(form.dataset.kmStaende || '{}'); } catch (e) { staende = {}; }
  const zahl = (v) => parseInt(String(v || '').replace(/[.\s]/g, ''), 10);

  function aktualisieren() {
    const dienst = form.querySelector('[name="art"]:checked').value === 'dienst';
    form.querySelectorAll('[data-nur-dienst]').forEach((el) => {
      el.hidden = !dienst;
      el.querySelectorAll('input').forEach((f) => { f.disabled = !dienst; });
    });
    const km = zahl($('km_ende').value) - zahl($('km_start').value);
    form.querySelector('[data-km-anzeige]').textContent = km > 0 ? km.toLocaleString('de-DE') + ' km' : '–';
  }

  $('fahrzeug_id').addEventListener('change', () => {
    const s = staende[$('fahrzeug_id').value];
    if (form.dataset.neu === '1' && s) $('km_start').value = String(s.km);
    aktualisieren();
  });
  form.addEventListener('input', aktualisieren);
  form.addEventListener('change', aktualisieren);
  aktualisieren();
})();
