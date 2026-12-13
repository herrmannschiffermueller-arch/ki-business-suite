/* Taschenrechner – Knöpfe, Tastatur und Anzeige. Die Rechnung selbst steht in modell.js. */
(function () {
  'use strict';

  const R = window.KbsRechner;
  const wurzel = document.getElementById('rechner');
  if (!R || !wurzel) return;

  const $ = (id) => document.getElementById(id);
  const schluessel = wurzel.dataset.schluessel;
  // Speicher und Verlauf bleiben nur in diesem Browser-Tab; ohne sessionStorage gelten sie bis zum Neuladen
  let gesichert = '';
  try { gesichert = sessionStorage.getItem(schluessel) || ''; } catch (e) { /* gesperrt */ }
  const z = R.neu(gesichert);

  function zeichnen() {
    const text = R.anzeige(z);
    const anzeige = $('rechner-anzeige');
    anzeige.textContent = text;
    anzeige.classList.toggle('text-4xl', !z.fehler && text.length <= 11);
    anzeige.classList.toggle('text-3xl', !z.fehler && text.length > 11);
    anzeige.classList.toggle('text-base', !!z.fehler);
    anzeige.classList.toggle('text-minus', !!z.fehler);
    $('rechner-rechnung').textContent = R.rechnung(z);
    $('rechner-speicher').textContent = z.speicher === null ? '' : 'Speicher: ' + R.format(z.speicher);

    const ausweis = R.mwstAusweis(z);
    $('rechner-mwst').hidden = !ausweis;
    if (ausweis) {
      $('rechner-netto').textContent = ausweis.netto + ' €';
      $('rechner-satz').textContent = 'MwSt ' + ausweis.satz + ' %';
      $('rechner-steuer').textContent = ausweis.mwst + ' €';
      $('rechner-brutto').textContent = ausweis.brutto + ' €';
    }

    $('rechner-verlauf-leer').hidden = z.verlauf.length > 0;
    $('rechner-verlauf-loeschen').hidden = z.verlauf.length === 0;
    $('rechner-verlauf').replaceChildren(...z.verlauf.map((v, i) => {
      const zeile = $('rechner-zeile').content.cloneNode(true);
      zeile.querySelector('button').dataset.index = i;
      zeile.querySelector('[data-rechnung]').textContent = v.rechnung;
      zeile.querySelector('[data-wert]').textContent = '= ' + R.format(v.wert);
      return zeile;
    }));

    try { sessionStorage.setItem(schluessel, R.sichern(z)); } catch (e) { /* gesperrt */ }
  }

  function taste(t) {
    R.druecken(z, t);
    zeichnen();
  }

  // Ein Mausklick soll den Fokus nicht auf die Taste setzen, sonst würde die Eingabetaste sie wiederholen
  $('rechner-tasten').addEventListener('mousedown', (e) => e.preventDefault());
  $('rechner-tasten').addEventListener('click', (e) => {
    const knopf = e.target.closest('[data-taste]');
    if (knopf) taste(knopf.dataset.taste);
  });
  $('rechner-verlauf').addEventListener('click', (e) => {
    const knopf = e.target.closest('[data-index]');
    if (!knopf) return;
    R.uebernehmen(z, Number(knopf.dataset.index));
    zeichnen();
  });
  $('rechner-verlauf-loeschen').addEventListener('click', () => {
    z.verlauf = [];
    zeichnen();
  });

  const TASTATUR = { '.': ',', x: '*', Enter: '=', Backspace: 'zurueck', Escape: 'loeschen', Delete: 'loeschen' };
  document.addEventListener('keydown', (e) => {
    if (e.ctrlKey || e.metaKey || e.altKey || e.target.closest('input, textarea, select')) return;
    // Wer per Tab auf einem Knopf oder Link steht, löst ihn mit der Eingabetaste wie gewohnt aus
    if (e.key === 'Enter' && e.target.closest('button, a, summary')) return;
    const t = TASTATUR[e.key] || e.key;
    if (!/^([\d,+\-*/%=]|zurueck|loeschen)$/.test(t)) return;
    e.preventDefault();
    taste(t);
  });

  zeichnen();
})();
