// „Ich bin kein Roboter“: holt eine Rechenaufgabe vom Server und löst sie im Browser (SHA-256, Proof of Work).
(function () {
  'use strict';

  const hex = (puffer) => Array.from(new Uint8Array(puffer), (b) => b.toString(16).padStart(2, '0')).join('');
  const kodierer = new TextEncoder();

  async function loesen(aufgabe) {
    const paket = 2000;
    for (let start = 0; start <= aufgabe.max; start += paket) {
      const ende = Math.min(aufgabe.max, start + paket - 1);
      const versuche = [];
      for (let n = start; n <= ende; n++) {
        versuche.push(crypto.subtle.digest('SHA-256', kodierer.encode(aufgabe.salt + n)).then((h) => (hex(h) === aufgabe.hash ? n : -1)));
      }
      const treffer = (await Promise.all(versuche)).find((n) => n >= 0);
      if (treffer !== undefined) return treffer;
    }
    throw new Error('keine Lösung');
  }

  function einrichten(feld) {
    const knopf = feld.querySelector('.captcha-knopf');
    const eingabe = feld.querySelector('input[name="captcha"]');
    const status = feld.querySelector('#captcha-status');
    const form = feld.closest('form');
    let laeuft = null;

    async function pruefen() {
      if (feld.dataset.zustand === 'fertig') return true;
      if (laeuft) return laeuft;
      feld.dataset.zustand = 'rechnet';
      knopf.setAttribute('aria-pressed', 'mixed');
      status.textContent = 'Prüfung läuft …';
      laeuft = (async () => {
        try {
          if (!window.crypto || !crypto.subtle) throw new Error('Kein Web-Crypto (nur über HTTPS verfügbar).');
          const antwort = await fetch(feld.dataset.quelle, { cache: 'no-store', credentials: 'same-origin' });
          if (!antwort.ok) throw new Error('Server antwortet nicht');
          const aufgabe = await antwort.json();
          const zahl = await loesen(aufgabe);
          eingabe.value = btoa(JSON.stringify({ salt: aufgabe.salt, hash: aufgabe.hash, zahl, signatur: aufgabe.signatur }));
          feld.dataset.zustand = 'fertig';
          knopf.setAttribute('aria-pressed', 'true');
          status.textContent = 'Bestätigt.';
          return true;
        } catch (fehler) {
          feld.dataset.zustand = 'offen';
          knopf.setAttribute('aria-pressed', 'false');
          status.textContent = 'Die Prüfung hat nicht geklappt. Bitte noch einmal anklicken. (' + fehler.message + ')';
          return false;
        } finally {
          laeuft = null;
        }
      })();
      return laeuft;
    }

    knopf.setAttribute('aria-pressed', 'false');
    knopf.addEventListener('click', pruefen);
    if (form) {
      form.addEventListener('submit', async (ereignis) => {
        if (feld.dataset.zustand === 'fertig') return;
        ereignis.preventDefault();
        if (!form.reportValidity()) return;
        if (await pruefen()) form.requestSubmit();
      });
    }
  }

  document.querySelectorAll('[data-captcha]').forEach(einrichten);
})();
