// EÜR-Buchung: Kategorien nach Einnahme/Ausgabe filtern und Netto/Steuer live anzeigen.
(function () {
  'use strict';
  const form = document.getElementById('euer-buchen');
  if (!form) return;
  const kat = form.querySelector('#kategorie');
  const brutto = form.querySelector('#brutto');
  const ust = form.querySelector('#ust');
  const ausgabe = form.querySelector('#aufteilung');

  function filtern() {
    const typ = form.querySelector('input[name="typ"]:checked').value;
    let ersteSichtbare = null;
    [...kat.options].forEach((o) => {
      const passt = o.dataset.typ === typ;
      o.hidden = !passt;
      o.disabled = !passt;
      if (passt && !ersteSichtbare) ersteSichtbare = o;
    });
    if (kat.selectedOptions[0]?.disabled && ersteSichtbare) ersteSichtbare.selected = true;
  }

  const parse = (t) => {
    let s = t.replace(/[\s€]/g, '');
    if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.');
    else if (/^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '');
    const n = Number(s);
    return Number.isFinite(n) ? Math.round(n * 100) : NaN;
  };
  const fmt = (c) => (c / 100).toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';

  function aufteilen() {
    const b = parse(brutto.value);
    const satz = Number(ust.value);
    if (!brutto.value || Number.isNaN(b) || b <= 0) { ausgabe.textContent = ''; return; }
    if (!satz || ust.disabled) { ausgabe.textContent = 'Netto ' + fmt(b) + ', keine Umsatzsteuer.'; return; }
    const netto = Math.round(b * 100 / (100 + satz));
    ausgabe.textContent = 'Netto ' + fmt(netto) + ' + ' + satz + ' % Steuer ' + fmt(b - netto) + ' = ' + fmt(b);
  }

  form.querySelectorAll('input[name="typ"]').forEach((r) => r.addEventListener('change', filtern));
  brutto.addEventListener('input', aufteilen);
  ust.addEventListener('change', aufteilen);
  filtern();
  aufteilen();
})();
