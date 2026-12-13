// Suite-Assistent – der Hilfe-Chatbot auf der Anmeldeseite (includes/anmelde-bot.php).
// Antwortet ganz im Browser aus der Wissensbasis unten: keine Anfrage an den Server, kein KI-Modell.
// Wissensbasis in assets/js/assistent-wissen.js. Vorlesen: vorab erzeugte Aufnahmen einer Open-Source-Stimme
// (Piper, bin/assistent-stimme.js → assets/audio/assistent/<id>.mp3); fehlt eine Aufnahme, liest eine Stimme auf dem
// Gerät (localService). Spracheingabe nur mit Erkennung auf dem Gerät (processLocally), wie im KI-Assistenten.
(() => {
  'use strict';

  const knopf = document.getElementById('assistent-knopf');
  const fenster = document.getElementById('assistent-fenster');
  if (!knopf || !fenster) return;

  const daten = JSON.parse(document.getElementById('assistent-daten')?.textContent || '{}');
  const verlauf = document.getElementById('assistent-verlauf');
  const form = document.getElementById('assistent-form');
  const feld = document.getElementById('assistent-feld');
  const hinweis = document.getElementById('assistent-hinweis');

  const { wissen: WISSEN, nichtGefunden: NICHT_GEFUNDEN, begruessung: BEGRUESSUNG } = window.kbsAssistentWissen(daten);

  // Wörter vereinfachen: Kleinbuchstaben, Satzzeichen weg; Umlaute bleiben.
  const woerter = (t) => t.toLowerCase().replace(/[^a-z0-9äöüß-]+/g, ' ').split(/\s+/).filter((w) => w.length > 1);
  const STOPP = new Set(['ich', 'du', 'wie', 'was', 'wo', 'der', 'die', 'das', 'ein', 'eine', 'und', 'oder', 'ist', 'es', 'mit', 'für', 'mein', 'meine', 'den', 'dem', 'zu', 'an', 'auf', 'in', 'im', 'gibt', 'man', 'bei', 'kann', 'ihr', 'wir', 'sie', 'mir', 'mich']);
  const index = WISSEN.map((t) => ({ ...t, stich: t.w.split(/\s+/) }));

  function antwortFinden(frage) {
    const ws = woerter(frage).filter((w) => !STOPP.has(w));
    let best = null;
    let bestPunkte = 0;
    for (const t of index) {
      let p = 0;
      for (const w of ws) {
        if (t.stich.includes(w)) { p += 3; continue; }
        // Wortanfänge (ab 4 Zeichen) gelten auch: „registriere“ ↔ „registrieren“, „preise“ ↔ „preis“.
        if (t.stich.some((s) => {
          const k = Math.max(4, Math.min(w.length, s.length) - 2);
          return Math.min(w.length, s.length) >= 4 && (w.startsWith(s.slice(0, k)) || s.startsWith(w.slice(0, k)));
        })) p += 2;
      }
      if (p > bestPunkte) { bestPunkte = p; best = t; }
    }
    if (!best) return { id: 'nicht-gefunden', text: NICHT_GEFUNDEN };
    return { id: best.id, text: typeof best.a === 'function' ? best.a() : best.a };
  }

  // ---------- Darstellung ----------
  // Kleines Markdown: **fett**, [Text](Link), Listen mit „- “. Alles andere wird als Text gesetzt.
  function setzeText(el, text) {
    const bloecke = text.split('\n');
    let liste = null;
    for (const zeile of bloecke) {
      if (/^- /.test(zeile)) {
        if (!liste) { liste = document.createElement('ul'); liste.className = 'assistent-liste'; el.appendChild(liste); }
        const li = document.createElement('li');
        inline(li, zeile.slice(2));
        liste.appendChild(li);
      } else if (zeile.trim()) {
        liste = null;
        const p = document.createElement('p');
        inline(p, zeile);
        el.appendChild(p);
      } else {
        liste = null;
      }
    }
  }

  function inline(el, text) {
    const teile = text.split(/(\*\*[^*]+\*\*|\[[^\]]+\]\([^)]+\))/g);
    for (const t of teile) {
      if (!t) continue;
      let m;
      if ((m = t.match(/^\*\*(.+)\*\*$/))) {
        const b = document.createElement('strong');
        b.textContent = m[1];
        el.appendChild(b);
      } else if ((m = t.match(/^\[(.+)\]\((.+)\)$/))) {
        const a = document.createElement('a');
        a.textContent = m[1];
        a.href = m[2];
        el.appendChild(a);
      } else {
        el.appendChild(document.createTextNode(t));
      }
    }
  }

  // Aufnahmen je Antwort (id => URL), von includes/anmelde-bot.php nur für vorhandene Dateien geliefert.
  const aufnahmen = daten.audio || {};
  const kannVorlesen = (id) => Boolean((id && aufnahmen[id]) || stimme);

  function nachricht(text, vonAssistent, id = null) {
    const zeile = document.createElement('div');
    zeile.className = vonAssistent ? 'assistent-zeile' : 'assistent-zeile assistent-zeile-ich';
    const blase = document.createElement('div');
    blase.className = vonAssistent ? 'assistent-blase' : 'assistent-blase assistent-blase-ich';
    setzeText(blase, text);
    zeile.appendChild(blase);
    if (vonAssistent && kannVorlesen(id)) {
      const k = document.createElement('button');
      k.type = 'button';
      k.className = 'assistent-vorlesen-knopf';
      k.setAttribute('aria-label', 'Antwort vorlesen');
      k.title = 'Antwort vorlesen';
      k.innerHTML = '<svg viewBox="0 0 24 24" class="size-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 5 6 9H3v6h3l5 4z"/><path d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5.5a9 9 0 0 1 0 13"/></svg>';
      k.addEventListener('click', () => vorlesen(text, k, id));
      zeile.appendChild(k);
    }
    verlauf.appendChild(zeile);
    verlauf.scrollTop = verlauf.scrollHeight;
    return zeile;
  }

  function fragen(frage) {
    frage = frage.trim();
    if (!frage) return;
    feld.value = '';
    document.getElementById('assistent-vorschlaege')?.classList.add('hidden');
    nachricht(frage, false);
    const tippt = document.createElement('div');
    tippt.className = 'assistent-zeile';
    tippt.innerHTML = '<div class="assistent-blase assistent-tippt" aria-label="Assistent schreibt"><span></span><span></span><span></span></div>';
    verlauf.appendChild(tippt);
    verlauf.scrollTop = verlauf.scrollHeight;
    const antwort = antwortFinden(frage);
    setTimeout(() => {
      tippt.remove();
      const z = nachricht(antwort.text, true, antwort.id);
      if (vorlesenSchalter?.checked) vorlesen(antwort.text, z.querySelector('.assistent-vorlesen-knopf'), antwort.id);
    }, 450);
  }

  // ---------- Öffnen und Schließen ----------
  let begruesst = false;
  function oeffnen(auf) {
    fenster.hidden = !auf;
    knopf.setAttribute('aria-expanded', String(auf));
    knopf.classList.toggle('assistent-offen', auf);
    if (auf) {
      if (!begruesst) {
        begruesst = true;
        nachricht(BEGRUESSUNG, true, 'begruessung');
      }
      feld.focus();
    } else {
      verstummen();
      erkennung?.stop();
      knopf.focus();
    }
  }
  knopf.addEventListener('click', () => oeffnen(fenster.hidden));
  document.getElementById('assistent-zu').addEventListener('click', () => oeffnen(false));
  // Chat leeren: Vorlesen und Zuhören beenden, Verlauf löschen, Begrüßung und Vorschläge wieder zeigen.
  document.getElementById('assistent-leeren').addEventListener('click', () => {
    verstummen();
    erkennung?.stop();
    verlauf.replaceChildren();
    feld.value = '';
    meldung('');
    document.getElementById('assistent-vorschlaege')?.classList.remove('hidden');
    nachricht(BEGRUESSUNG, true, 'begruessung');
    feld.focus();
  });
  fenster.addEventListener('keydown', (e) => { if (e.key === 'Escape') oeffnen(false); });
  form.addEventListener('submit', (e) => { e.preventDefault(); fragen(feld.value); });
  document.querySelectorAll('[data-assistent-frage]').forEach((b) => b.addEventListener('click', () => fragen(b.textContent)));
  knopf.hidden = false;

  function meldung(text) {
    hinweis.textContent = text;
    hinweis.classList.toggle('hidden', !text);
  }

  // ---------- Sprachausgabe ----------
  // Zuerst die Aufnahme der Open-Source-Stimme; ohne Aufnahme eine Stimme auf dem Gerät (nie eine Online-Stimme).
  const sprache = window.speechSynthesis || null;
  const vorlesenSchalter = document.getElementById('assistent-vorlesen');
  const spieler = new Audio();
  spieler.preload = 'none';
  let stimme = null;
  let sprichtKnopf = null;

  function fertig(k) {
    if (sprichtKnopf === k) { knopfZustand(k, false); sprichtKnopf = null; }
    knopf.classList.remove('assistent-redet');
    fenster.classList.remove('assistent-redet');
  }
  spieler.addEventListener('ended', () => fertig(sprichtKnopf));

  function natuerlichkeit(v) {
    const n = v.name.toLowerCase();
    let p = 0;
    if (/natural|neural|premium|enhanced|erweitert|verbessert|siri/.test(n)) p += 100;
    if (/katja|anna|petra|markus|yannick|helena|vicki|seraphina|florian|amala|conrad|killian|louisa/.test(n)) p += 20;
    if (/stefan/.test(n)) p += 12;
    if (/hedda|eddy|flo|grandma|grandpa|reed|rocko|sandy|shelley|albert|bad news|bahh|bells|boing|bubbles|cellos|jester|organ|trinoids|whisper|wobble|zarvox/.test(n)) p -= 30;
    if (/^de[-_]DE$/i.test(v.lang)) p += 5;
    return p;
  }

  function stimmeWaehlen() {
    if (!sprache) return;
    const lokal = sprache.getVoices().filter((v) => v.localService && /^de([-_]|$)/i.test(v.lang)).sort((a, b) => natuerlichkeit(b) - natuerlichkeit(a));
    let gemerkt = null;
    try { gemerkt = localStorage.getItem('kbs-stimme'); } catch { /* ohne Speicher */ }
    stimme = lokal.find((v) => v.voiceURI === gemerkt) || lokal[0] || null;
    document.getElementById('assistent-vorlesen-feld').hidden = !kannVorlesen(null) && !Object.keys(aufnahmen).length;
  }

  function sprechtext(text) {
    return text.split('\n').map((z) => {
      let t = z.trim().replace(/^- /, '').replace(/\*\*(.+?)\*\*/g, '$1').replace(/\[([^\]]+)\]\([^)]+\)/g, '$1').replace(/→/g, ',');
      return t && !/[.!?:;,]$/.test(t) ? t + '.' : t;
    }).filter(Boolean).join(' ');
  }

  function knopfZustand(k, an) {
    if (!k) return;
    k.setAttribute('aria-pressed', String(an));
    k.setAttribute('aria-label', an ? 'Vorlesen beenden' : 'Antwort vorlesen');
    k.classList.toggle('assistent-spricht', an);
  }

  function verstummen() {
    if (sprache) sprache.cancel();
    spieler.pause();
    knopfZustand(sprichtKnopf, false);
    sprichtKnopf = null;
    knopf.classList.remove('assistent-redet'); fenster.classList.remove('assistent-redet');
  }

  function vorlesen(text, k, id = null) {
    const warEs = k && sprichtKnopf === k;
    verstummen();
    if (warEs) return;
    if (id && aufnahmen[id]) {
      sprichtKnopf = k;
      knopfZustand(k, true);
      knopf.classList.add('assistent-redet'); fenster.classList.add('assistent-redet');
      spieler.src = aufnahmen[id];
      spieler.play().catch(() => { fertig(k); geraetStimme(text, k); });
      return;
    }
    geraetStimme(text, k);
  }

  function geraetStimme(text, k) {
    if (!sprache || !stimme) return;
    const saetze = sprechtext(text).match(/[^.!?]+[.!?]+(\s|$)|[^.!?]+$/g) || [];
    if (!saetze.length) return;
    sprichtKnopf = k;
    knopfZustand(k, true);
    knopf.classList.add('assistent-redet'); fenster.classList.add('assistent-redet');
    saetze.forEach((satz, i) => {
      const u = new SpeechSynthesisUtterance(satz.trim());
      u.voice = stimme;
      u.lang = stimme.lang;
      u.rate = 0.95;
      u.pitch = 1;
      if (i === saetze.length - 1) u.onend = () => fertig(k);
      sprache.speak(u);
    });
  }

  document.getElementById('assistent-vorlesen-feld').hidden = !Object.keys(aufnahmen).length;
  if (sprache) {
    stimmeWaehlen();
    sprache.addEventListener('voiceschanged', stimmeWaehlen);
  }
  try { vorlesenSchalter.checked = localStorage.getItem('kbs-assistent-vorlesen') === '1'; } catch { /* ohne Speicher */ }
  vorlesenSchalter?.addEventListener('change', () => {
    try { localStorage.setItem('kbs-assistent-vorlesen', vorlesenSchalter.checked ? '1' : '0'); } catch { /* ohne Speicher */ }
    if (!vorlesenSchalter.checked) verstummen();
  });

  // ---------- Spracheingabe (nur Erkennung auf dem Gerät) ----------
  const Erkennung = window.SpeechRecognition || window.webkitSpeechRecognition || null;
  const mikro = document.getElementById('assistent-mikro');
  const SPRACHE = { langs: ['de-DE'], processLocally: true };
  let erkennung = null;

  function mikroZustand(an) {
    mikro.setAttribute('aria-pressed', String(an));
    mikro.setAttribute('aria-label', an ? 'Zuhören beenden' : 'Frage sprechen');
    mikro.classList.toggle('assistent-hoert', an);
  }

  async function zuhoeren() {
    if (erkennung) { erkennung.stop(); return; }
    verstummen();
    try {
      let stand = await Erkennung.available(SPRACHE);
      if (stand === 'downloadable' || stand === 'downloading') {
        meldung('Das deutsche Sprachpaket wird einmalig auf dieses Gerät geladen …');
        stand = (await Erkennung.install(SPRACHE)) ? 'available' : 'unavailable';
      }
      if (stand !== 'available') {
        meldung('Spracheingabe geht hier nicht: Dieser Browser erkennt Deutsch nicht auf dem Gerät.');
        return;
      }
    } catch (fehler) {
      meldung('Spracheingabe geht hier nicht (' + fehler.message + ').');
      return;
    }
    erkennung = new Erkennung();
    erkennung.lang = 'de-DE';
    erkennung.processLocally = true;
    erkennung.interimResults = true;
    erkennung.continuous = false;
    let endgueltig = '';
    erkennung.onstart = () => { mikroZustand(true); meldung('Ich höre zu …'); };
    erkennung.onresult = (e) => {
      let zwischen = '';
      endgueltig = '';
      for (const r of e.results) { if (r.isFinal) endgueltig += r[0].transcript; else zwischen += r[0].transcript; }
      feld.value = (endgueltig + zwischen).trim();
    };
    erkennung.onerror = (e) => {
      const m = { 'not-allowed': 'Kein Zugriff auf das Mikrofon – bitte im Browser erlauben.', 'no-speech': 'Nichts gehört – bitte noch einmal.',
        'audio-capture': 'Kein Mikrofon gefunden.', 'language-not-supported': 'Deutsch wird hier nicht auf dem Gerät erkannt.' }[e.error];
      meldung(m || (e.error === 'aborted' ? '' : 'Spracheingabe abgebrochen (' + e.error + ').'));
    };
    erkennung.onend = () => {
      mikroZustand(false);
      erkennung = null;
      if (endgueltig.trim()) { meldung(''); fragen(feld.value); }
      else if (hinweis.textContent.startsWith('Ich höre')) meldung('');
    };
    try { erkennung.start(); } catch (fehler) { erkennung = null; meldung('Spracheingabe konnte nicht starten (' + fehler.message + ').'); }
  }

  if (mikro && Erkennung && 'processLocally' in Erkennung.prototype && typeof Erkennung.available === 'function') {
    mikro.hidden = false;
    mikro.addEventListener('click', zuhoeren);
  }
})();
