// To-Do-Liste: Pomodoro-Timer (der Server merkt sich den Lauf, hier wird nur angezeigt und gemeldet) und Ziehen in der
// Eisenhower-Matrix.
(function () {
  'use strict';

  const timer = document.getElementById('timer');
  if (!timer) return;

  const basis = document.querySelector('meta[name="basis"]').content.replace(/\/$/, '');
  const csrf = document.querySelector('meta[name="csrf"]').content;
  const zeit = document.getElementById('timer-zeit');
  const phase = document.getElementById('timer-phase');
  const status = document.getElementById('timer-status');
  const aufgabe = document.getElementById('timer-aufgabe');
  const stop = timer.querySelector('[data-timer="stop"]');
  const NAMEN = { arbeit: 'Arbeit', pause: 'Kurze Pause', lang: 'Lange Pause' };
  const titel = document.title;
  let bis = timer.dataset.bis;
  let ende = bis ? Date.now() + Number(timer.dataset.rest) * 1000 : 0;
  let takt = 0;
  let ton = null;

  const meldung = (text, fehler) => {
    status.textContent = text;
    status.classList.toggle('text-minus', !!fehler);
    status.classList.toggle('font-semibold', !!fehler);
  };

  const uhr = (sekunden) => String(Math.floor(sekunden / 60)).padStart(2, '0') + ':' + String(sekunden % 60).padStart(2, '0');

  // Browser erlauben Töne erst nach einer Bedienung der Seite
  const tonBereit = () => {
    const Klang = window.AudioContext || window.webkitAudioContext;
    if (!ton && Klang) ton = new Klang();
    if (ton && ton.state === 'suspended') ton.resume();
  };
  document.addEventListener('pointerdown', tonBereit);
  document.addEventListener('keydown', tonBereit);

  const klingeln = () => {
    if (!ton || ton.state !== 'running') return;
    [0, 0.35, 0.7].forEach((start) => {
      const o = ton.createOscillator();
      const laut = ton.createGain();
      o.frequency.value = 880;
      laut.gain.setValueAtTime(0.2, ton.currentTime + start);
      laut.gain.exponentialRampToValueAtTime(0.001, ton.currentTime + start + 0.3);
      o.connect(laut).connect(ton.destination);
      o.start(ton.currentTime + start);
      o.stop(ton.currentTime + start + 0.3);
    });
  };

  async function senden(felder) {
    const antwort = await fetch(basis + '/todos/api.php', { method: 'POST', body: new URLSearchParams(felder), headers: { 'X-CSRF-Token': csrf } });
    let json = null;
    try { json = await antwort.json(); } catch (e) { /* z. B. Anmeldeseite nach abgelaufener Sitzung */ }
    if (!json) throw new Error('Du bist vermutlich nicht mehr angemeldet. Lade die Seite neu.');
    if (!json.ok) throw new Error(json.fehler);
    return json;
  }

  function anzeigen(lauf) {
    clearInterval(takt);
    bis = lauf ? lauf.bis : '';
    ende = lauf ? Date.now() + lauf.rest * 1000 : 0;
    stop.hidden = !lauf;
    if (!lauf) {
      document.title = titel;
      return;
    }
    phase.textContent = NAMEN[lauf.phase];
    ticken();
    if (bis) takt = setInterval(ticken, 500);
  }

  function ticken() {
    const rest = Math.max(0, Math.ceil((ende - Date.now()) / 1000));
    zeit.textContent = uhr(rest);
    document.title = uhr(rest) + ' · ' + titel;
    if (rest === 0) fertig();
  }

  async function fertig() {
    const kennung = bis;
    if (!kennung) return;
    clearInterval(takt);
    bis = '';
    try {
      const { naechste, timer: lauf } = await senden({ aktion: 'fertig', bis: kennung });
      if (lauf) { anzeigen(lauf); return; }
      stop.hidden = true;
      document.title = titel;
      if (naechste) {
        klingeln();
        meldung(naechste === 'arbeit' ? 'Pause vorbei. Starte den nächsten Pomodoro, wenn du bereit bist.'
          : 'Pomodoro geschafft. Jetzt ' + (naechste === 'lang' ? 'eine lange Pause.' : 'eine kurze Pause.'));
        document.title = 'Fertig · ' + titel;
      }
    } catch (e) {
      meldung(e.message, true);
    }
  }

  async function starten(art, ref) {
    tonBereit();
    try {
      const { timer: lauf } = await senden({ aktion: 'start', phase: art, ref: ref || '' });
      meldung(NAMEN[art] + ' läuft. Am Ende klingelt es, solange diese Seite offen ist.');
      anzeigen(lauf);
    } catch (e) {
      meldung(e.message, true);
    }
  }

  timer.addEventListener('click', async (e) => {
    const knopf = e.target.closest('[data-timer]');
    if (!knopf) return;
    if (knopf.dataset.timer !== 'stop') { starten(knopf.dataset.timer, aufgabe.value); return; }
    try {
      await senden({ aktion: 'stop' });
      anzeigen(null);
      meldung('Timer abgebrochen. Er wird nicht gezählt.');
      zeit.textContent = uhr(Number(timer.dataset.minuten) * 60);
    } catch (err) {
      meldung(err.message, true);
    }
  });

  document.querySelectorAll('[data-pomodoro]').forEach((knopf) => knopf.addEventListener('click', () => {
    aufgabe.value = knopf.dataset.pomodoro;
    timer.scrollIntoView({ block: 'nearest' });
    starten('arbeit', knopf.dataset.pomodoro);
  }));

  if (bis) anzeigen({ bis, rest: Number(timer.dataset.rest), phase: timer.dataset.phase });

  // Eisenhower: Aufgabe in ein anderes Feld ziehen (ohne Maus: Auswahl an jeder Aufgabe)
  const form = document.getElementById('matrix-ziehen');
  if (!form) return;
  let gezogen = '';
  document.querySelectorAll('[data-ref][draggable]').forEach((el) => el.addEventListener('dragstart', (e) => {
    gezogen = el.dataset.ref;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', gezogen);
  }));
  document.querySelectorAll('[data-quadrant]').forEach((feld) => {
    feld.addEventListener('dragover', (e) => {
      if (!gezogen) return;
      e.preventDefault();
      feld.setAttribute('data-ziel', '');
    });
    feld.addEventListener('dragleave', (e) => {
      if (!feld.contains(e.relatedTarget)) feld.removeAttribute('data-ziel');
    });
    feld.addEventListener('drop', (e) => {
      if (!gezogen) return;
      e.preventDefault();
      form.elements.ref.value = gezogen;
      form.elements.quadrant.value = feld.dataset.quadrant;
      form.submit();
    });
  });
})();
