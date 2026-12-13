// Doppik-Buchungsmaske: Zeilen hinzufügen/entfernen, Summen und Differenz live, Gegenbetrag vorbelegen.
(function () {
  'use strict';
  const form = document.getElementById('dp-buchen');
  if (!form) return;
  const tbody = form.querySelector('#zeilen');
  const parse = (t) => {
    let s = (t || '').replace(/[\s€]/g, '');
    if (!s) return 0;
    if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.');
    else if (/^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '');
    const n = Number(s);
    return Number.isFinite(n) ? Math.round(n * 100) : 0;
  };
  const fmt = (c) => (c / 100).toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  function nummerieren() {
    [...tbody.querySelectorAll('[data-zeile]')].forEach((tr, i) => {
      tr.querySelectorAll('[name]').forEach((el) => { el.name = el.name.replace(/zeilen\[\d+\]/, 'zeilen[' + i + ']'); });
    });
  }

  function summen() {
    let soll = 0, haben = 0;
    tbody.querySelectorAll('[data-zeile]').forEach((tr) => { soll += parse(tr.querySelector('[data-soll]').value); haben += parse(tr.querySelector('[data-haben]').value); });
    form.querySelector('#summe-soll').textContent = fmt(soll);
    form.querySelector('#summe-haben').textContent = fmt(haben);
    const d = form.querySelector('#differenz');
    d.textContent = soll === haben ? (soll ? 'ausgeglichen' : '') : 'Differenz ' + fmt(Math.abs(soll - haben));
    d.className = 'text-sm ' + (soll === haben ? 'text-plus' : 'text-minus');
  }

  form.querySelector('#zeile-dazu').addEventListener('click', () => {
    const vorlage = tbody.querySelector('[data-zeile]').cloneNode(true);
    vorlage.querySelectorAll('input').forEach((i) => { i.value = ''; });
    vorlage.querySelectorAll('select').forEach((s) => { s.selectedIndex = 0; });
    tbody.appendChild(vorlage);
    nummerieren();
    vorlage.querySelector('input').focus();
  });

  tbody.addEventListener('click', (e) => {
    const knopf = e.target.closest('[data-entfernen]');
    if (!knopf) return;
    if (tbody.querySelectorAll('[data-zeile]').length <= 2) return;
    knopf.closest('tr').remove();
    nummerieren();
    summen();
  });

  tbody.addEventListener('input', summen);

  // Zweite Zeile: Gegenbetrag vorbelegen, wenn sie noch leer ist
  tbody.addEventListener('change', (e) => {
    const zeilen = [...tbody.querySelectorAll('[data-zeile]')];
    if (zeilen.length !== 2 || !zeilen[0].contains(e.target)) return;
    const [a, b] = zeilen;
    const bLeer = !b.querySelector('[data-soll]').value && !b.querySelector('[data-haben]').value;
    if (!bLeer) return;
    if (a.querySelector('[data-soll]').value) b.querySelector('[data-haben]').value = a.querySelector('[data-soll]').value;
    else if (a.querySelector('[data-haben]').value) b.querySelector('[data-soll]').value = a.querySelector('[data-haben]').value;
    summen();
  });
  summen();
})();
