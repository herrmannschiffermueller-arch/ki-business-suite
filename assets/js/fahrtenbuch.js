// Fahrtenbuch – Fahrt erfassen: Felder je nach Art (Dienst/Privat) und Abrechnung zeigen, km-Stand beim Fahrzeugwechsel
// vorschlagen (nur neue Fahrten) und Kilometergeld sowie Verpflegungspauschale als Vorschau berechnen.
// Maßgeblich ist die Berechnung auf dem Server (Fahrtenbuch::verpflegung()); dies ist nur die Anzeige.
(function () {
  const form = document.querySelector('[data-fahrt]');
  if (!form) return;
  const $ = (n) => form.querySelector('[name="' + n + '"]');
  const satz = parseInt(form.dataset.kmSatz || '0', 10);
  const vma8 = parseInt(form.dataset.vma8 || '0', 10);
  const vma24 = parseInt(form.dataset.vma24 || '0', 10);
  let staende = {};
  try { staende = JSON.parse(form.dataset.kmStaende || '{}'); } catch (e) { staende = {}; }
  const euro = (c) => (c / 100).toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
  const zahl = (v) => parseInt(String(v || '').replace(/[.\s]/g, ''), 10);

  function zeigen(sel, an) {
    form.querySelectorAll(sel).forEach((el) => {
      el.hidden = !an;
      el.querySelectorAll('input, select, textarea').forEach((f) => { f.disabled = !an; });
    });
  }

  function verpflegung() {
    const a = $('abfahrt').value, r = $('rueckkehr').value;
    if (!a || !r) return null;
    const da = new Date(a), dr = new Date(r);
    const sek = (dr - da) / 1000;
    if (!(sek > 0)) return null;
    const tage = Math.round((new Date(r.slice(0, 10)) - new Date(a.slice(0, 10))) / 86400000);
    const ohne = $('ohne_uebernachtung').checked;
    let betrag = (tage === 0 || (ohne && sek <= 86400)) ? (sek > 8 * 3600 ? vma8 : 0) : 2 * vma8 + Math.max(0, tage - 1) * vma24;
    const k = (n) => Math.max(0, parseInt($(n).value || '0', 10) || 0);
    betrag -= k('fruehstueck') * Math.floor(vma24 * 20 / 100) + (k('mittag') + k('abend')) * Math.floor(vma24 * 40 / 100);
    return Math.max(0, betrag);
  }

  function aktualisieren() {
    const art = form.querySelector('[name="art"]:checked').value;
    const modus = $('reisekosten').value;
    zeigen('[data-nur-dienst]', art === 'dienst');
    zeigen('[data-nur-pauschal]', art === 'dienst' && modus === 'pauschal');
    zeigen('[data-nur-einzeln]', art === 'dienst' && modus === 'einzeln');
    const km = zahl($('km_ende').value) - zahl($('km_start').value);
    const anzeige = form.querySelector('[data-km-anzeige]');
    anzeige.textContent = km > 0 ? km.toLocaleString('de-DE') + ' km' : '–';
    const fz = staende[$('fahrzeug_id').value] || {};
    const fahrt = form.querySelector('[data-fahrtkosten]');
    fahrt.textContent = km > 0 ? (fz.halter === 'betrieb' ? 'Firmenwagen – über Belege' : euro(km * satz)) : '–';
    const v = modus === 'pauschal' ? verpflegung() : null;
    form.querySelector('[data-verpflegung]').textContent = modus === 'einzeln' ? 'Einzelnachweis' : (modus === 'keine' ? '–' : (v === null ? 'Abfahrt und Rückkehr fehlen' : euro(v)));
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
