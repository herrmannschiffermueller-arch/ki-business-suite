// App Marketing: Entwürfe nacheinander erstellen lassen (KI-Agent oder Vorlage), Vorlagen vom KI-Agenten,
// Versand in Schritten mit Fortschritt, „Alle markieren“ in der Kontaktauswahl.
(function () {
  'use strict';

  const csrf = document.querySelector('meta[name="csrf"]').content;
  const basis = (document.querySelector('meta[name="basis"]') || {}).content || '';
  const api = basis.replace(/\/$/, '') + '/marketing/api.php';
  const fortschritt = document.querySelector('[data-mkt-fortschritt]');

  async function rufe(daten) {
    const antwort = await fetch(api, { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: new URLSearchParams(daten), credentials: 'same-origin' });
    let json;
    try { json = await antwort.json(); } catch (e) { json = { ok: false, fehler: 'Unerwartete Antwort des Servers (' + antwort.status + ').' }; }
    if (!json.ok) throw new Error(json.fehler || 'Unbekannter Fehler.');
    return json;
  }

  function melde(text) {
    if (!fortschritt) return;
    fortschritt.hidden = false;
    fortschritt.classList.remove('hidden');
    fortschritt.textContent = text;
  }

  // Entwürfe für alle Empfänger ohne Entwurf, einer nach dem anderen
  const knopfEntwuerfe = document.querySelector('[data-mkt-entwuerfe]');
  if (knopfEntwuerfe) {
    knopfEntwuerfe.addEventListener('click', async () => {
      const ids = knopfEntwuerfe.dataset.mktEntwuerfe.split(',').filter(Boolean);
      knopfEntwuerfe.disabled = true;
      let fehler = 0;
      for (let i = 0; i < ids.length; i++) {
        melde('Entwurf ' + (i + 1) + ' von ' + ids.length + ' wird erstellt …');
        const zeile = document.querySelector('tr[data-empfaenger="' + ids[i] + '"]');
        try {
          const r = await rufe({ aktion: 'entwurf', empfaenger: ids[i] });
          if (zeile) {
            zeile.querySelector('[data-betreff]').textContent = r.betreff;
            zeile.querySelector('[data-status]').innerHTML = '<span class="badge badge-akzent">Entwurf</span>';
          }
        } catch (e) {
          fehler++;
          if (zeile) zeile.querySelector('[data-status]').innerHTML = '<span class="badge badge-minus">Fehler</span>';
          melde('Fehler bei Entwurf ' + (i + 1) + ': ' + e.message);
          if (fehler >= 3) break;
        }
      }
      melde(fehler ? 'Fertig mit ' + fehler + ' Fehler(n). Die Seite wird neu geladen …' : 'Alle Entwürfe erstellt. Die Seite wird neu geladen …');
      setTimeout(() => window.location.reload(), fehler ? 2500 : 800);
    });
  }

  // Einen Entwurf neu schreiben lassen (Entwurfsseite)
  const knopfNeu = document.querySelector('[data-mkt-neu]');
  if (knopfNeu) {
    knopfNeu.addEventListener('click', async () => {
      if (!window.confirm('Den aktuellen Entwurf ersetzen?')) return;
      knopfNeu.disabled = true;
      melde('Der Entwurf wird neu erstellt …');
      try {
        const r = await rufe({ aktion: 'entwurf', empfaenger: knopfNeu.dataset.mktNeu });
        document.getElementById('f-betreff').value = r.betreff;
        document.getElementById('f-text').value = r.text;
        melde('Neuer Entwurf ist gespeichert.');
      } catch (e) {
        melde('Fehler: ' + e.message);
      }
      knopfNeu.disabled = false;
    });
  }

  // Vorlage (Erstmail oder Follow-up) vom KI-Agenten schreiben lassen
  document.querySelectorAll('[data-mkt-vorlage]').forEach((knopf) => {
    knopf.addEventListener('click', async () => {
      const form = knopf.closest('form');
      const betreff = document.getElementById(knopf.dataset.zielBetreff);
      const text = document.getElementById(knopf.dataset.zielText);
      if (text.value.trim() !== '' && !window.confirm('Den vorhandenen Text ersetzen?')) return;
      const vorher = knopf.textContent;
      knopf.disabled = true;
      knopf.textContent = 'Der KI-Agent schreibt …';
      try {
        const r = await rufe({ aktion: 'vorlage', art: knopf.dataset.mktVorlage, kampagne: form.dataset.kampagne,
          briefing: form.elements.briefing.value, name: form.elements.name.value });
        betreff.value = r.betreff;
        text.value = r.text;
        knopf.textContent = 'Fertig – bitte prüfen und speichern';
      } catch (e) {
        window.alert(e.message);
        knopf.textContent = vorher;
      }
      knopf.disabled = false;
    });
  });

  // Versand in Schritten, solange noch Mails offen sind
  const senden = document.querySelector('[data-mkt-senden]');
  if (senden) {
    (async () => {
      let gesendet = 0;
      let fehler = 0;
      for (let runde = 0; runde < 200; runde++) {
        try {
          const r = await rufe({ aktion: 'senden', kampagne: senden.dataset.mktSenden });
          gesendet += r.gesendet;
          fehler += r.fehler;
          melde(gesendet + ' gesendet' + (fehler ? ', ' + fehler + ' gescheitert' : '') + ' – noch ' + r.offen + ' offen …');
          if (r.offen === 0) break;
        } catch (e) {
          melde('Versand unterbrochen: ' + e.message + ' Seite neu laden, um fortzusetzen.');
          return;
        }
      }
      melde('Versand abgeschlossen. Die Seite wird neu geladen …');
      setTimeout(() => window.location.reload(), 1000);
    })();
  }

  // „Alle markieren“ für Kästchen mit dem angegebenen Namen
  document.querySelectorAll('[data-alle-markieren]').forEach((knopf) => {
    knopf.addEventListener('click', () => {
      const kaestchen = Array.from(document.querySelectorAll('input[type="checkbox"][name="' + knopf.dataset.alleMarkieren + '"]:not(:disabled)'));
      const alle = kaestchen.every((k) => k.checked);
      kaestchen.forEach((k) => { k.checked = !alle; });
    });
  });
})();
