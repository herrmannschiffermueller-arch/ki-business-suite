// App „Personal“: Live-Berechnung der Arbeitstage im Abwesenheitsformular (Server rechnet Feiertage und Arbeitstage)
// und Netto/Summen im Lohnlauf.
(function () {
  'use strict';

  const euro = (cent) => (cent / 100).toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
  // „1.234,56“ → Cent (ungültig → null)
  const cent = (text) => {
    let s = String(text || '').replace(/[\s€]/g, '');
    if (s === '') return 0;
    if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.');
    else if (/^\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '');
    if (!/^\d+(\.\d{1,2})?$/.test(s)) return null;
    return Math.round(parseFloat(s) * 100);
  };

  // ---------- Abwesenheit: Arbeitstage ----------
  const form = document.querySelector('[data-abwesenheit]');
  if (form) {
    const ausgabe = form.querySelector('[data-tage]');
    const startText = ausgabe.textContent;
    let zaehler = 0;
    const rechnen = async () => {
      const d = new FormData(form);
      if (!d.get('von') || !d.get('bis')) { ausgabe.textContent = startText; return; }
      const p = new URLSearchParams({ von: d.get('von'), bis: d.get('bis'), mitarbeiter_id: d.get('mitarbeiter_id') || '',
        halb_beginn: d.get('halb_beginn') ? '1' : '', halb_ende: d.get('halb_ende') ? '1' : '' });
      const nr = ++zaehler;
      try {
        const r = await fetch(form.dataset.url + '&' + p.toString(), { headers: { Accept: 'application/json' } });
        const j = await r.json();
        if (nr !== zaehler) return;
        ausgabe.textContent = j.tage === null ? 'Bitte einen gültigen Zeitraum wählen.'
          : (j.tage === 0 ? 'Im Zeitraum liegt kein Arbeitstag.' : j.text.replace(/ Tag(e?)$/, ' Arbeitstag$1')
            + (d.get('art') === 'urlaub' ? ' · Urlaub verfügbar: ' + j.verfuegbar : ''));
      } catch (e) { /* Anzeige bleibt */ }
    };
    form.addEventListener('change', rechnen);
    rechnen();
  }

  // ---------- Lohnlauf: Netto und Summen ----------
  const tabelle = document.querySelector('[data-lohnlauf]');
  if (tabelle) {
    const felder = ['brutto', 'lohnsteuer', 'sv_an', 'sv_ag'];
    const rechnenLohn = () => {
      const summe = { brutto: 0, lohnsteuer: 0, sv_an: 0, sv_ag: 0, netto: 0 };
      tabelle.querySelectorAll('tr[data-zeile]').forEach((tr) => {
        const w = {};
        felder.forEach((f) => { const el = tr.querySelector('[data-feld="' + f + '"]'); w[f] = el ? cent(el.value) : 0; el && el.classList.toggle('border-minus', w[f] === null); });
        const ok = felder.every((f) => w[f] !== null);
        const netto = ok ? w.brutto - w.lohnsteuer - w.sv_an : null;
        const zelle = tr.querySelector('[data-netto]');
        zelle.textContent = netto === null ? '–' : euro(netto);
        zelle.classList.toggle('text-minus', netto !== null && netto < 0);
        if (ok) { felder.forEach((f) => { summe[f] += w[f]; }); summe.netto += netto; }
      });
      Object.keys(summe).forEach((k) => { const el = tabelle.querySelector('[data-summe="' + k + '"]'); if (el) el.textContent = euro(summe[k]); });
      const kosten = tabelle.querySelector('[data-summe="kosten"]');
      if (kosten) kosten.textContent = euro(summe.brutto + summe.sv_ag);
    };
    tabelle.addEventListener('input', rechnenLohn);
    rechnenLohn();
  }
})();
