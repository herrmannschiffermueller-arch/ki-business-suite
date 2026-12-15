// Spracheingabe für Textfelder: Jedes Feld mit data-sprache (Text, E-Mail, Telefon, Textfläche) bekommt einen Mikrofon-Knopf.
// Nur Spracherkennung auf dem Gerät (processLocally): Die Audiodaten verlassen den Rechner nicht. Browser, die das nicht
// können, zeigen keinen Knopf. Die Nachbearbeitung (E-Mail, Telefon, Website) steht in Spracheingabe.aufbereiten().
(function () {
  const Erkennung = window.SpeechRecognition || window.webkitSpeechRecognition || null;
  const SPRACHE = { langs: ['de-DE'], processLocally: true };
  const felder = document.querySelectorAll('[data-sprache]');

  const ZIFFERN = { null: '0', nul: '0', eins: '1', ein: '1', eine: '1', zwei: '2', zwo: '2', drei: '3', vier: '4', fünf: '5', sechs: '6', sieben: '7', acht: '8', neun: '9' };

  /** Gesprochenen Text je Feldart in die schreibbare Form bringen. */
  function aufbereiten(art, text) {
    let t = text.trim();
    if (art === 'email') {
      t = t.toLowerCase().replace(/\s+(at|ät|et|ad)\s+/g, '@').replace(/\s*\b(klammeraffe|at-zeichen)\b\s*/g, '@')
        .replace(/\s*\bpunkt\b\s*/g, '.').replace(/\s*\b(bindestrich|minus)\b\s*/g, '-').replace(/\s*\bunterstrich\b\s*/g, '_').replace(/\s+/g, '');
    } else if (art === 'website') {
      t = t.toLowerCase().replace(/\s*\bpunkt\b\s*/g, '.').replace(/\s*\bschrägstrich\b\s*/g, '/').replace(/\s*\b(bindestrich|minus)\b\s*/g, '-').replace(/\s+/g, '');
    } else if (art === 'telefon' || art === 'plz') {
      t = t.toLowerCase().replace(/\bplus\b/g, '+').split(/[\s,.]+/).map((w) => ZIFFERN[w] ?? w).join('');
      t = t.replace(/[^0-9+]/g, '');
      if (art === 'telefon') t = t.replace(/^(\+?\d{2,4})(\d)/, '$1 $2').trim();
    } else if (art === 'ust') {
      t = t.toUpperCase().replace(/\s+/g, '');
    } else {
      t = t.replace(/\s+([,.;:!?])/g, '$1');
    }
    return t;
  }
  window.Spracheingabe = { aufbereiten };

  if (!felder.length || !Erkennung || !('processLocally' in Erkennung.prototype) || typeof Erkennung.available !== 'function') return;

  const meldung = document.createElement('p');
  meldung.className = 'hilfe mb-4 max-w-3xl';
  meldung.setAttribute('role', 'status');
  meldung.hidden = true;
  const formular = felder[0].closest('form');
  formular.parentNode.insertBefore(meldung, formular);

  let aktiv = null; // { erkennung, knopf }
  const sagen = (text) => { meldung.textContent = text; meldung.hidden = !text; };
  const knopfZustand = (knopf, an) => {
    knopf.setAttribute('aria-pressed', String(an));
    knopf.classList.toggle('animate-pulse', an);
    knopf.classList.toggle('text-akzent-lesbar', an);
    knopf.classList.toggle('text-leise', !an);
  };

  async function zuhoeren(feld, knopf) {
    if (aktiv) {
      const gleicher = aktiv.knopf === knopf;
      aktiv.erkennung.stop();
      if (gleicher) return;
    }
    try {
      let stand = await Erkennung.available(SPRACHE);
      if (stand === 'downloadable' || stand === 'downloading') {
        sagen('Das deutsche Sprachpaket wird einmalig auf dieses Gerät geladen …');
        stand = (await Erkennung.install(SPRACHE)) ? 'available' : 'unavailable';
      }
      if (stand !== 'available') { sagen('Spracheingabe ist hier nicht möglich: Dieser Browser kann Deutsch nicht auf dem Gerät erkennen (z. B. im aktuellen Chrome nutzen).'); return; }
    } catch (fehler) { sagen('Spracheingabe ist hier nicht möglich (' + fehler.message + ').'); return; }

    const art = feld.dataset.sprache;
    const anhaengen = feld.tagName === 'TEXTAREA';
    const vorher = anhaengen ? feld.value.trim() : '';
    const erkennung = new Erkennung();
    erkennung.lang = 'de-DE';
    erkennung.processLocally = true;
    erkennung.interimResults = true;
    erkennung.continuous = false;
    erkennung.maxAlternatives = 1;
    let gehoert = '';
    erkennung.onstart = () => { aktiv = { erkennung, knopf }; knopfZustand(knopf, true); sagen('Ich höre zu … (zum Beenden erneut auf das Mikrofon tippen)'); };
    erkennung.onresult = (e) => {
      gehoert = Array.from(e.results).map((r) => r[0].transcript).join(' ');
      const text = aufbereiten(art, gehoert);
      feld.value = anhaengen && vorher ? vorher + ' ' + text : text;
      feld.dispatchEvent(new Event('input', { bubbles: true }));
    };
    erkennung.onerror = (e) => {
      const m = { 'not-allowed': 'Kein Zugriff auf das Mikrofon – bitte im Browser erlauben.', 'no-speech': 'Nichts gehört – bitte noch einmal versuchen.',
        'audio-capture': 'Kein Mikrofon gefunden.', 'language-not-supported': 'Deutsch wird hier nicht auf dem Gerät erkannt.' }[e.error];
      sagen(m || (e.error === 'aborted' ? '' : 'Spracheingabe abgebrochen (' + e.error + ').'));
    };
    erkennung.onend = () => {
      knopfZustand(knopf, false);
      aktiv = null;
      if (meldung.textContent.startsWith('Ich höre')) sagen('');
      feld.focus();
    };
    try { erkennung.start(); } catch (fehler) { sagen('Spracheingabe konnte nicht starten (' + fehler.message + ').'); }
  }

  felder.forEach((feld) => {
    const huelle = document.createElement('div');
    huelle.style.position = 'relative';
    feld.parentNode.insertBefore(huelle, feld);
    huelle.appendChild(feld);
    feld.style.paddingRight = '2.75rem';
    const knopf = document.createElement('button');
    knopf.type = 'button';
    // Lage per style, damit kein neues Tailwind-CSS gebaut werden muss
    knopf.className = 'grid size-8 place-items-center rounded-md text-leise hover:bg-papier hover:text-tinte focus-visible:outline-2 focus-visible:outline-akzent';
    Object.assign(knopf.style, { position: 'absolute', right: '0.25rem' }, feld.tagName === 'TEXTAREA' ? { top: '0.25rem' } : { top: '50%', transform: 'translateY(-50%)' });
    const name = (document.querySelector('label[for="' + feld.id + '"]')?.textContent || 'Feld').replace(/\s*\*$/, '').trim();
    knopf.setAttribute('aria-label', name + ' per Sprache eingeben');
    knopf.title = 'Per Sprache eingeben';
    knopf.setAttribute('aria-pressed', 'false');
    knopf.innerHTML = '<svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v4"/></svg>';
    knopf.addEventListener('click', () => zuhoeren(feld, knopf));
    huelle.appendChild(knopf);
  });
})();
