// Dokumentensuche: liest wartende Dokumente Stück für Stück (ohne Cronjob), solange die Seite „Dokumente“ offen ist.
(function () {
  'use strict';

  const kasten = document.getElementById('dok-lesen');
  if (!kasten) return;

  const basis = document.querySelector('meta[name="basis"]').content.replace(/\/$/, '');
  const csrf = document.querySelector('meta[name="csrf"]').content;
  const text = document.getElementById('dok-lesen-text');
  const nochmal = document.getElementById('dok-lesen-neu');
  const MAX_RUNDEN = 200;
  const MAX_LEERLAUF = 8;

  const warten = (ms) => new Promise((ok) => setTimeout(ok, ms));

  async function runde() {
    const antwort = await fetch(basis + '/wissen/dokumente-verarbeiten.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf } });
    let json = null;
    try { json = await antwort.json(); } catch (e) { /* z. B. Anmeldeseite nach abgelaufener Sitzung */ }
    if (!json) throw new Error('Du bist vermutlich nicht mehr angemeldet. Bitte lade die Seite neu.');
    if (!json.ok) throw new Error(json.fehler || 'Beim Lesen ist ein Fehler aufgetreten.');
    return json;
  }

  async function lesen() {
    nochmal.hidden = true;
    kasten.classList.remove('hinweis-fehler');
    let leerlauf = 0;
    try {
      for (let i = 0; i < MAX_RUNDEN; i++) {
        const stand = await runde();
        text.textContent = stand.offen === 0 ? 'Fertig, die Seite wird aktualisiert …'
          : (stand.offen === 1 ? 'Ein Dokument wird gelesen …' : stand.offen + ' Dokumente werden gelesen …');
        if (stand.offen === 0) {
          window.location.reload();
          return;
        }
        // Liest gerade ein anderes Fenster dieselben Dokumente, geht es später weiter
        leerlauf = stand.gelesen === 0 ? leerlauf + 1 : 0;
        if (leerlauf >= MAX_LEERLAUF) break;
        await warten(stand.gelesen === 0 ? 4000 : 200);
      }
      text.textContent = 'Das Lesen dauert länger als gewöhnlich. Du kannst es später fortsetzen.';
    } catch (fehler) {
      kasten.classList.add('hinweis-fehler');
      text.textContent = fehler.message;
    }
    nochmal.hidden = false;
  }

  nochmal.addEventListener('click', lesen);
  lesen();
})();
