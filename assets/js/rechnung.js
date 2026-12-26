// Rechnungsmaske: Positionen hinzufügen/entfernen, Beträge und Summen live (gleiche Rundung wie der Server).
(function () {
  'use strict';
  const form = document.getElementById('rechnung-form');
  if (!form) return;
  const tbody = form.querySelector('#positionen');

  const zahl = (t) => {
    let s = (t || '').replace(/[\s€]/g, '');
    if (!s) return NaN;
    if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.');
    else if (/^\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '');
    const n = Number(s);
    return Number.isFinite(n) ? n : NaN;
  };
  const fmt = (c) => (c / 100).toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  function rechnen() {
    const jeSatz = {};
    tbody.querySelectorAll('[data-pos]').forEach((tr) => {
      const menge = zahl(tr.querySelector('[data-menge]').value || '1');
      const preis = Math.round(zahl(tr.querySelector('[data-preis]').value) * 100);
      const satz = Number(tr.querySelector('[data-satz]').value);
      const betrag = Number.isNaN(menge) || Number.isNaN(preis) ? 0 : Math.round(Math.round(menge * 100) / 100 * preis);
      tr.querySelector('[data-betrag]').textContent = fmt(betrag);
      jeSatz[satz] = (jeSatz[satz] || 0) + betrag;
    });
    let netto = 0, ust = 0;
    Object.entries(jeSatz).forEach(([satz, n]) => { netto += n; ust += Math.round(n * Number(satz) / 100); });
    const ust0 = form.querySelector('[data-ust0]');
    if (ust0) ust0.hidden = !tbody.querySelector('[data-satz] option[value="0"]:checked');
    form.querySelector('#s-netto').textContent = fmt(netto) + ' €';
    form.querySelector('#s-ust').textContent = fmt(ust) + ' €';
    form.querySelector('#s-brutto').textContent = fmt(netto + ust) + ' €';
  }

  function nummerieren() {
    [...tbody.querySelectorAll('[data-pos]')].forEach((tr, i) => tr.querySelectorAll('[name]').forEach((el) => { el.name = el.name.replace(/pos\[\d+\]/, 'pos[' + i + ']'); }));
  }

  form.querySelector('#pos-dazu').addEventListener('click', () => {
    const neu = tbody.querySelector('[data-pos]').cloneNode(true);
    neu.querySelectorAll('input').forEach((i) => { i.value = i.matches('[data-menge]') ? '1' : (i.getAttribute('list') ? 'Stk.' : ''); });
    tbody.appendChild(neu);
    neu.querySelectorAll('[data-sprache]').forEach((feld) => window.Spracheingabe?.ausstatten?.(feld));
    nummerieren();
    rechnen();
    neu.querySelector('input').focus();
  });
  tbody.addEventListener('click', (e) => {
    const knopf = e.target.closest('[data-entfernen]');
    if (!knopf || tbody.querySelectorAll('[data-pos]').length <= 1) return;
    knopf.closest('tr').remove();
    nummerieren();
    rechnen();
  });
  tbody.addEventListener('input', rechnen);
  tbody.addEventListener('change', rechnen);

  // Fälligkeit 14 Tage nach Rechnungsdatum vorschlagen, solange sie nicht von Hand geändert wurde
  const datum = form.querySelector('#datum');
  const faellig = form.querySelector('#faellig');
  let faelligVonHand = false;
  faellig.addEventListener('input', () => { faelligVonHand = true; });
  datum.addEventListener('change', () => {
    if (faelligVonHand || !datum.value) return;
    const d = new Date(datum.value + 'T12:00:00');
    d.setDate(d.getDate() + 14);
    faellig.value = d.toISOString().slice(0, 10);
  });
  rechnen();
})();
