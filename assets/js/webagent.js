// KI-Assistent-Chat: Fragen senden, Antworten anzeigen (sicheres Mini-Markdown), Freigaben bestätigen, Antworten vorlesen.
(function () {
  'use strict';
  const wurzel = document.getElementById('webagent');
  if (!wurzel) {
    document.querySelector('[data-neues-gespraech]')?.addEventListener('click', () => neuesGespraech());
    return;
  }
  const api = wurzel.dataset.api;
  const csrf = document.querySelector('meta[name="csrf"]').content;
  const verlauf = document.getElementById('verlauf');
  const form = document.getElementById('eingabe');
  const feld = document.getElementById('frage');
  const knopf = document.getElementById('senden');
  const freigabe = document.getElementById('freigabe');
  let beschaeftigt = false;

  // Zustand für Agent-Kern und Eingaberand: hört zu vor denkt vor liest vor, sonst Ruhe
  const zustaende = new Set();
  function zustand(name, an) {
    if (an) zustaende.add(name); else zustaende.delete(name);
    wurzel.dataset.zustand = ['hoert', 'denkt', 'spricht'].find((z) => zustaende.has(z)) || 'ruhe';
  }

  // Text sicher als HTML: erst escapen, dann **fett**, `code`, Listen, Absätze und einfache Tabellen.
  function markdown(text) {
    const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    const inline = (s) => esc(s).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>').replace(/`([^`]+)`/g, '<code class="rounded bg-papier px-1">$1</code>');
    const bloecke = text.trim().split(/\n{2,}/);
    return bloecke.map((b) => {
      const zeilen = b.split('\n');
      if (zeilen.every((z) => /^\s*[-*•]\s+/.test(z))) {
        return '<ul class="my-1 list-disc space-y-0.5 pl-5">' + zeilen.map((z) => '<li>' + inline(z.replace(/^\s*[-*•]\s+/, '')) + '</li>').join('') + '</ul>';
      }
      if (zeilen.every((z) => /^\s*\d+[.)]\s+/.test(z))) {
        return '<ol class="my-1 list-decimal space-y-0.5 pl-5">' + zeilen.map((z) => '<li>' + inline(z.replace(/^\s*\d+[.)]\s+/, '')) + '</li>').join('') + '</ol>';
      }
      if (zeilen.length >= 2 && zeilen.every((z) => /^\s*\|.*\|\s*$/.test(z))) {
        const reihen = zeilen.filter((z) => !/^\s*\|[\s:|-]+\|\s*$/.test(z)).map((z) => z.trim().slice(1, -1).split('|').map((c) => c.trim()));
        return '<div class="my-2 overflow-x-auto"><table class="tabelle"><thead><tr>' + reihen[0].map((c) => '<th>' + inline(c) + '</th>').join('') + '</tr></thead><tbody>'
          + reihen.slice(1).map((r) => '<tr>' + r.map((c) => '<td>' + inline(c) + '</td>').join('') + '</tr>').join('') + '</tbody></table></div>';
      }
      if (/^#{1,4}\s/.test(zeilen[0])) {
        return '<p class="mt-2 font-semibold text-tinte">' + inline(zeilen[0].replace(/^#+\s/, '')) + '</p>' + (zeilen.length > 1 ? '<p>' + zeilen.slice(1).map(inline).join('<br>') + '</p>' : '');
      }
      return '<p>' + zeilen.map(inline).join('<br>') + '</p>';
    }).join('');
  }

  // ---------- Sprachausgabe ----------
  // Standard: Open-Source-Stimme „Thorsten“ mit Piper im Browser (assets/js/piper-stimme.js, alles vom eigenen Server).
  // Daneben nur Stimmen, die auf dem Gerät selbst sprechen (localService); Online-Stimmen würden den Text an einen Dienst schicken.
  // Einzige Ausnahme: ElevenLabs mit eigenem Schlüssel (nur für dessen Besitzer, über webagent/stimme.php).
  const sprache = window.speechSynthesis || null;
  const piper = window.kbsPiper && wurzel.dataset.stimme && window.kbsPiper.verfuegbar() ? window.kbsPiper : null;
  if (piper) piper.einrichten(wurzel.dataset.stimme);
  const PIPER = 'piper';
  const elevenlabs = wurzel.dataset.elevenlabs || null;
  const istEl = (v) => typeof v === 'string' && v.startsWith('el:');
  let elStimmen = null; // null = Liste noch nicht geladen
  const vorlesbar = !!(sprache || piper || elevenlabs);
  const stimmeStatus = document.getElementById('stimme-status');
  const schalter = document.getElementById('vorlesen-schalter');
  let stimme = null;
  let sprichtKnopf = null;

  // Natürlichkeit einer lokalen Stimme schätzen: neuronale/Premium-Stimmen zuerst, dann die moderneren Systemstimmen
  // (Windows: Katja vor Stefan vor Hedda; macOS: Anna/Petra/Markus/Yannick). Nur Stimmen auf dem Gerät (localService).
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

  let lokaleStimmen = [];
  const stimmeWahl = document.getElementById('stimme-wahl');

  function stimmeWaehlen() {
    const alle = sprache ? sprache.getVoices() : [];
    lokaleStimmen = alle.filter((v) => v.localService && /^de([-_]|$)/i.test(v.lang)).sort((a, b) => natuerlichkeit(b) - natuerlichkeit(a));
    let gemerkt = null;
    try { gemerkt = localStorage.getItem('kbs-stimme'); } catch { /* ohne Speicher */ }
    const gemerktEl = elevenlabs && istEl(gemerkt) && (elStimmen === null || elStimmen.some((v) => v.id === gemerkt)) ? gemerkt : null;
    stimme = gemerktEl || (piper && (gemerkt === PIPER || !gemerkt) ? PIPER : null)
      || lokaleStimmen.find((v) => v.voiceURI === gemerkt) || (piper ? PIPER : lokaleStimmen[0]) || elStimmen?.[0]?.id || null;
    if (stimmeWahl) {
      stimmeWahl.innerHTML = '';
      const option = (wert, text, gewaehlt) => {
        const o = document.createElement('option');
        o.value = wert;
        o.textContent = text;
        o.selected = gewaehlt;
        stimmeWahl.appendChild(o);
      };
      if (piper) option(PIPER, 'Thorsten (empfohlen)', stimme === PIPER);
      lokaleStimmen.forEach((v, i) => option(v.voiceURI, v.name.replace(/^Microsoft\s+/, '').replace(/\s+-\s+German.*$/, '')
        + (piper ? ' – Gerät' : (i === 0 ? ' (empfohlen)' : '')), v === stimme));
      if (elStimmen) elStimmen.forEach((v) => option(v.id, v.name + ' – ElevenLabs', v.id === stimme));
      else if (istEl(stimme)) option(stimme, 'ElevenLabs-Stimme (wird geladen)', true);
    }
    dienstHinweis();
    document.getElementById('vorlesen-schalter-feld').hidden = !stimme;
    document.getElementById('vorlesen-hinweis').classList.toggle('hidden', !!stimme || !alle.length);
    document.querySelectorAll('[data-vorlesen]').forEach((k) => { k.hidden = !stimme; });
  }

  function dienstHinweis() {
    const hinweis = document.getElementById('stimme-dienst');
    if (hinweis) hinweis.hidden = !istEl(stimme);
  }

  async function elAnfrage(daten) {
    const antwort = await fetch(elevenlabs, { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: new URLSearchParams(daten), credentials: 'same-origin' });
    if (!antwort.ok) {
      const json = await antwort.json().catch(() => null);
      throw new Error(json?.fehler || 'ElevenLabs ist gerade nicht erreichbar (' + antwort.status + ').');
    }
    return antwort;
  }

  async function elStimmenLaden() {
    try {
      elStimmen = (await (await elAnfrage({ aktion: 'liste' })).json()).stimmen;
    } catch (e) {
      elStimmen = [];
      statusZeigen(e.message);
    }
    stimmeWaehlen();
  }

  // Markdown in Sprechtext: Zeichen entfernen, Tabellenzeilen und Listenpunkte zu Sätzen machen.
  function sprechtext(text) {
    return text.split('\n').filter((z) => !/^\s*\|[\s:|-]+\|\s*$/.test(z)).map((z) => {
      let t = z.trim();
      if (/^\|.*\|$/.test(t)) t = t.slice(1, -1).split('|').map((c) => c.trim()).filter(Boolean).join(', ');
      t = t.replace(/^#{1,4}\s+/, '').replace(/^[-*•]\s+/, '').replace(/^(\d+)[.)]\s+/, '$1. ').replace(/\*\*(.+?)\*\*/g, '$1').replace(/`([^`]+)`/g, '$1');
      return t && !/[.!?:;,]$/.test(t) ? t + '.' : t;
    }).filter(Boolean).join(' ');
  }

  function statusZeigen(text) {
    if (!stimmeStatus) return;
    stimmeStatus.textContent = text;
    stimmeStatus.hidden = text === '';
  }

  // Sätze zu Abschnitten bis etwa 250 Zeichen bündeln (weniger Pausen); der erste bleibt kurz, damit es schnell losgeht.
  function abschnitte(text) {
    const saetze = (text.match(/[^.!?]+[.!?]+(\s|$)|[^.!?]+$/g) || []).map((x) => x.trim()).filter(Boolean);
    const aus = [];
    saetze.forEach((satz) => {
      if (aus.length > 1 && aus[aus.length - 1].length + satz.length < 250) aus[aus.length - 1] += ' ' + satz;
      else aus.push(satz);
    });
    return aus;
  }

  let audioKontext = null;
  let quelle = null;
  let durchlauf = 0;

  function abspielen(pcm, rate) {
    if (!pcm.length) return Promise.resolve();
    const puffer = audioKontext.createBuffer(1, pcm.length, rate);
    puffer.copyToChannel(pcm, 0);
    return spielen(puffer);
  }

  function spielen(puffer) {
    return new Promise((fertig) => {
      quelle = audioKontext.createBufferSource();
      quelle.buffer = puffer;
      quelle.connect(audioKontext.destination);
      quelle.onended = () => fertig();
      quelle.start();
    });
  }

  // Vorlesen mit ElevenLabs: Abschnitte holt der Server als MP3. Fällt ElevenLabs aus, liest Thorsten den Rest.
  async function elVorlesen(text, knopf, stimmeId) {
    const nr = ++durchlauf;
    const teile = abschnitte(sprechtext(text)).flatMap((t) => t.match(/[\s\S]{1,1500}(\s|$)|[\s\S]{1,1500}/g));
    if (!teile.length) { zustand('spricht', false); return; }
    sprichtKnopf = knopf;
    knopfZustand(knopf, true);
    let i = 0;
    try {
      audioKontext = audioKontext || new AudioContext();
      await audioKontext.resume();
      const holen = async (teil) => audioKontext.decodeAudioData(await (await elAnfrage({ aktion: 'sprich', stimme: stimmeId, text: teil.trim() })).arrayBuffer());
      let naechster = holen(teile[0]);
      statusZeigen('');
      for (; i < teile.length; i++) {
        const puffer = await naechster;
        if (nr !== durchlauf) return;
        if (i + 1 < teile.length) {
          naechster = holen(teile[i + 1]);
          naechster.catch(() => {});
        }
        await spielen(puffer);
        if (nr !== durchlauf) return;
      }
    } catch (e) {
      console.error(e);
      if (nr !== durchlauf) return;
      if (piper) {
        piperVorlesen(teile.slice(i).join(' '), knopf, e.message + ' Ich lese mit der Stimme „Thorsten“ weiter.');
        return;
      }
      statusZeigen(e.message);
    }
    if (nr === durchlauf && sprichtKnopf === knopf) {
      knopfZustand(knopf, false);
      sprichtKnopf = null;
      zustand('spricht', false);
    }
  }

  // Vorlesen mit Piper: Abschnitt für Abschnitt sprechen, den nächsten schon berechnen, während der aktuelle läuft.
  async function piperVorlesen(text, knopf, grund = '') {
    const nr = ++durchlauf;
    const teile = abschnitte(sprechtext(text));
    if (!teile.length) { zustand('spricht', false); return; }
    sprichtKnopf = knopf;
    knopfZustand(knopf, true);
    statusZeigen(grund);
    try {
      audioKontext = audioKontext || new AudioContext();
      await audioKontext.resume();
      if (!piper.geladen()) {
        statusZeigen('Die Open-Source-Stimme wird einmalig geladen (rund 88 MB, danach im Browser gespeichert) …');
        await piper.laden((anteil) => {
          if (nr === durchlauf) statusZeigen('Die Open-Source-Stimme wird einmalig geladen … ' + Math.round(anteil * 100) + ' %');
        });
        statusZeigen(grund);
      }
      let naechster = piper.sprechen(teile[0]);
      for (let i = 0; i < teile.length; i++) {
        const { pcm, rate } = await naechster;
        if (nr !== durchlauf) return;
        if (i + 1 < teile.length) {
          naechster = piper.sprechen(teile[i + 1]);
          naechster.catch(() => {});
        }
        await abspielen(pcm, rate);
        if (nr !== durchlauf) return;
      }
    } catch (e) {
      if (nr === durchlauf) statusZeigen('Vorlesen mit der Open-Source-Stimme ist gerade nicht möglich. Wähle unter „Stimme“ eine Stimme des Geräts.');
      console.error(e);
    } finally {
      if (nr === durchlauf && sprichtKnopf === knopf) {
        knopfZustand(knopf, false);
        sprichtKnopf = null;
        zustand('spricht', false);
      }
    }
  }

  function knopfZustand(knopf, an) {
    if (!knopf) return;
    knopf.setAttribute('aria-pressed', String(an));
    knopf.setAttribute('aria-label', an ? 'Vorlesen beenden' : 'Antwort vorlesen');
    knopf.title = an ? 'Vorlesen beenden' : 'Antwort vorlesen';
    knopf.classList.toggle('text-akzent-lesbar', an);
  }

  function verstummen() {
    durchlauf++;
    if (quelle) { try { quelle.stop(); } catch { /* schon beendet */ } quelle = null; }
    if (sprache) sprache.cancel();
    knopfZustand(sprichtKnopf, false);
    sprichtKnopf = null;
    zustand('spricht', false);
  }

  function vorlesen(text, knopf) {
    if (!stimme) return;
    const warEs = knopf !== null && sprichtKnopf === knopf;
    verstummen();
    if (warEs) return;
    zustand('spricht', true);
    if (istEl(stimme)) {
      elVorlesen(text, knopf, stimme);
      return;
    }
    if (stimme === PIPER) {
      piperVorlesen(text, knopf);
      return;
    }
    if (!sprache) { zustand('spricht', false); return; }
    // In Sätze teilen: lange Äußerungen brechen in manchen Browsern nach etwa 15 Sekunden ab.
    const saetze = sprechtext(text).match(/[^.!?]+[.!?]+(\s|$)|[^.!?]+$/g) || [];
    if (!saetze.length) { zustand('spricht', false); return; }
    sprichtKnopf = knopf;
    knopfZustand(knopf, true);
    saetze.forEach((satz, i) => {
      const u = new SpeechSynthesisUtterance(satz.trim());
      u.voice = stimme;
      u.lang = stimme.lang;
      u.rate = 0.95;
      u.pitch = 1;
      if (i === saetze.length - 1) u.onend = () => { if (sprichtKnopf === knopf) { knopfZustand(knopf, false); sprichtKnopf = null; zustand('spricht', false); } };
      sprache.speak(u);
    });
  }

  function vorlesenKnopf(text) {
    const k = document.createElement('button');
    k.type = 'button';
    k.className = 'mt-1 inline-flex size-8 cursor-pointer items-center justify-center rounded-md text-leise hover:bg-papier hover:text-tinte focus-visible:outline-2 focus-visible:outline-akzent';
    k.dataset.vorlesen = '';
    k.hidden = !stimme;
    k.innerHTML = '<svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 4.7a.7.7 0 0 0-1.2-.5L6.4 7.6A1.4 1.4 0 0 1 5.4 8H3a1 1 0 0 0-1 1v6a1 1 0 0 0 1 1h2.4a1.4 1.4 0 0 1 1 .4l3.4 3.4a.7.7 0 0 0 1.2-.5z"/><path d="M16 9a5 5 0 0 1 0 6"/><path d="M19.4 18.4a9 9 0 0 0 0-12.8"/></svg>';
    knopfZustand(k, false);
    k.addEventListener('click', () => vorlesen(text, k));
    return k;
  }

  if (vorlesbar) {
    try { schalter.checked = localStorage.getItem('kbs-vorlesen') === '1'; } catch { /* ohne Speicher */ }
    schalter.addEventListener('change', () => {
      try { localStorage.setItem('kbs-vorlesen', schalter.checked ? '1' : '0'); } catch { /* ohne Speicher */ }
      if (!schalter.checked) verstummen();
    });
    window.addEventListener('pagehide', verstummen);
  }

  stimmeWahl?.addEventListener('change', () => {
    stimme = istEl(stimmeWahl.value) ? stimmeWahl.value
      : stimmeWahl.value === PIPER && piper ? PIPER : (lokaleStimmen.find((v) => v.voiceURI === stimmeWahl.value) || stimme);
    dienstHinweis();
    statusZeigen('');
    try { localStorage.setItem('kbs-stimme', stimmeWahl.value); } catch { /* ohne Speicher */ }
    vorlesen('So klinge ich als Stimme deines KI-Assistenten.', null);
  });
  document.getElementById('stimme-probe')?.addEventListener('click', () => vorlesen('Guten Tag! So klinge ich, wenn ich deine Antworten vorlese.', null));

  document.querySelectorAll('[data-markdown]').forEach((el) => {
    const roh = el.textContent;
    el.innerHTML = markdown(roh);
    el.classList.add('space-y-2');
    if (vorlesbar) el.after(vorlesenKnopf(roh));
  });
  if (vorlesbar) {
    stimmeWaehlen();
    sprache?.addEventListener('voiceschanged', stimmeWaehlen);
    if (elevenlabs) elStimmenLaden();
  }

  function blase(wer, text, werkzeuge) {
    document.getElementById('begruessung')?.remove();
    const li = document.createElement('li');
    li.className = wer === 'ich' ? 'wa-ich' : 'wa-agent';
    const innen = document.createElement('div');
    if (wer === 'ich') {
      innen.className = 'wa-frage';
      innen.textContent = text;
    } else {
      li.innerHTML = kern('wa-kern-klein');
      innen.className = 'wa-spalte';
      if (werkzeuge && werkzeuge.length) {
        const p = document.createElement('p');
        p.className = 'wa-werkzeug';
        p.textContent = 'Nachgesehen: ' + [...new Set(werkzeuge)].join(', ');
        innen.appendChild(p);
      }
      if (text) {
        const d = document.createElement('div');
        d.className = 'agent-text wa-antwort space-y-2';
        d.innerHTML = markdown(text);
        innen.appendChild(d);
        if (vorlesbar) {
          const k = vorlesenKnopf(text);
          innen.appendChild(k);
          if (schalter.checked && stimme) vorlesen(text, k);
        }
      }
    }
    li.appendChild(innen);
    verlauf.appendChild(li);
    li.scrollIntoView({ behavior: 'smooth', block: 'end' });
    return li;
  }

  // Agent-Kern als kleines Zeichen (nur Gestaltung, für Screenreader ausgeblendet)
  function kern(klassen) {
    return '<span class="wa-kern ' + klassen + '" aria-hidden="true"></span>';
  }

  function denkt(text = 'Sieht nach …') {
    const li = document.createElement('li');
    li.className = 'wa-agent';
    li.innerHTML = kern('wa-kern-klein wa-kern-aktiv') + '<p class="wa-denkt"></p>';
    li.querySelector('.wa-denkt').textContent = text;
    verlauf.appendChild(li);
    li.scrollIntoView({ behavior: 'smooth', block: 'end' });
    return li;
  }

  // Modellwahl (nur „Mit KI-Modell“): geht bei jeder Frage und Entscheidung mit und wird serverseitig gemerkt
  const modellWahl = document.getElementById('modell-wahl');

  async function senden(daten) {
    if (modellWahl && daten.aktion !== 'neu') daten.modell = modellWahl.value;
    const antwort = await fetch(api, { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: new URLSearchParams(daten), credentials: 'same-origin' });
    let json;
    try { json = await antwort.json(); } catch { throw new Error('Unerwartete Antwort vom Server (' + antwort.status + ').'); }
    if (!json.ok) throw new Error(json.fehler || 'Fehler');
    return json;
  }

  function sperren(an) {
    beschaeftigt = an;
    zustand('denkt', an);
    knopf.disabled = an;
    feld.disabled = an;
  }

  // Treffer der Mailsuche als Liste (Inhalte stammen von Dritten: nur als Text einsetzen)
  function mailTreffer(mails) {
    document.getElementById('begruessung')?.remove();
    const li = document.createElement('li');
    li.className = 'wa-einzug';
    const liste = document.createElement('ul');
    liste.className = 'divide-y divide-linie overflow-hidden rounded-xl border border-linie bg-flaeche text-sm';
    liste.setAttribute('aria-label', 'Gefundene Mails');
    mails.forEach((m) => {
      const eintrag = document.createElement('li');
      eintrag.className = 'px-4 py-2.5';
      const zeile = (klasse, text) => {
        const p = document.createElement('p');
        p.className = klasse;
        p.textContent = text;
        eintrag.appendChild(p);
      };
      const datum = m.datum ? new Date(m.datum).toLocaleDateString('de-DE') : '';
      zeile('text-xs text-leise', [m.von, datum, ({ eigen: 'Mein Firmenpostfach', gmail: 'Gmail' })[m.postfach] || 'Postfach der Organisation'].filter(Boolean).join(' · '));
      zeile('font-medium text-tinte', m.betreff || '(ohne Betreff)');
      zeile('truncate text-xs text-leise', m.ausschnitt || '');
      liste.appendChild(eintrag);
    });
    li.appendChild(liste);
    verlauf.appendChild(li);
  }

  // ---------- Bild und Video (Venice) ----------
  const medienUrl = wurzel.dataset.medien || null;
  const startFeld = document.getElementById('startbild-feld');
  const startDatei = document.getElementById('startbild-datei');
  let startbild = JSON.parse(wurzel.dataset.startbild || 'null');
  const mediumArt = () => modellWahl?.selectedOptions[0]?.dataset.medium || '';

  async function medienAnfrage(daten) {
    const koerper = daten instanceof FormData ? daten : new URLSearchParams(daten);
    const antwort = await fetch(medienUrl, { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: koerper, credentials: 'same-origin' });
    const json = await antwort.json().catch(() => null);
    if (!json?.ok) throw Object.assign(new Error(json?.fehler || 'Unerwartete Antwort vom Server (' + antwort.status + ').'), { status: antwort.status });
    return json;
  }

  function mediumText(box, text, dreht = false) {
    const p = document.createElement('p');
    p.className = 'flex items-center gap-2 rounded-2xl border border-linie bg-flaeche px-4 py-3 text-sm text-leise';
    if (dreht) p.innerHTML = kern('wa-kern-mini wa-kern-aktiv');
    p.appendChild(document.createTextNode(text));
    box.replaceChildren(p);
  }

  function mediumFuellen(box, m) {
    if (m.status === 'laeuft') {
      mediumText(box, 'Erzeuge das Video, das dauert einige Minuten …', true);
      mediumAbwarten(box, m);
      return;
    }
    if (m.status !== 'fertig') {
      mediumText(box, m.status === 'fehler' ? m.meldung : 'Dieses Bild oder Video wurde nach einem Tag gelöscht.');
      return;
    }
    const url = medienUrl + '?id=' + encodeURIComponent(m.id);
    const el = document.createElement(m.art === 'video' ? 'video' : 'img');
    el.className = 'max-h-[28rem] max-w-full rounded-xl border border-linie bg-flaeche';
    if (m.art === 'video') {
      el.controls = true;
      el.playsInline = true;
      el.preload = 'metadata';
    } else {
      el.alt = 'Erzeugtes Bild';
    }
    el.src = url;
    const link = document.createElement('a');
    link.className = 'mt-1 block text-xs text-leise underline hover:text-tinte';
    link.href = url + '&laden=1';
    link.setAttribute('download', '');
    link.textContent = m.art === 'video' ? 'Video herunterladen' : 'Bild herunterladen';
    box.replaceChildren(el, link);
  }

  // Immer erst nach der Antwort neu fragen: nie zwei Abfragen gleichzeitig
  // Hakt es, wird der Grund gezeigt und seltener gefragt (das fertige Video würde sonst alle 5 s neu geladen)
  function mediumAbwarten(box, m, fehlschlaege = 0, pause = 5000) {
    setTimeout(async () => {
      try {
        const json = await medienAnfrage({ aktion: 'stand', id: m.id });
        if (json.medium.status !== 'laeuft') {
          mediumFuellen(box, json.medium);
          return;
        }
        const meldung = json.medium.meldung;
        mediumText(box, 'Erzeuge das Video, das dauert einige Minuten …' + (meldung ? ' ' + meldung : ''), true);
        mediumAbwarten(box, m, 0, meldung ? 30000 : 5000);
      } catch (fehler) {
        if (fehler.status === 401) { mediumText(box, fehler.message); return; }
        console.error(fehler);
        const oft = fehlschlaege >= 2;
        if (oft) mediumText(box, 'Der Stand des Videos lässt sich gerade nicht abfragen: ' + fehler.message + ' Ich versuche es weiter.', true);
        mediumAbwarten(box, m, fehlschlaege + 1, oft ? 30000 : 5000);
      }
    }, pause);
  }

  function mediumBlase(m) {
    const li = document.createElement('li');
    li.className = 'wa-agent';
    li.innerHTML = kern('wa-kern-klein');
    const box = document.createElement('div');
    box.className = 'wa-spalte';
    li.appendChild(box);
    verlauf.appendChild(li);
    mediumFuellen(box, m);
    if (m.art === 'bild' && m.status === 'fertig' && startbild?.quelle !== 'upload') {
      startbild = { quelle: 'bild' };
      startbildZeigen();
    }
    li.scrollIntoView({ behavior: 'smooth', block: 'end' });
  }

  function startbildZeigen(meldung = '') {
    if (!startFeld) return;
    const hochgeladen = startbild?.quelle === 'upload';
    // Dateinamen stammen vom Rechner des Benutzers: nur als Text einsetzen
    document.getElementById('startbild-name').textContent = meldung
      || 'Startbild: ' + (hochgeladen ? startbild.name : startbild ? 'zuletzt erzeugtes Bild' : 'noch keines');
    document.getElementById('startbild-weg').hidden = !hochgeladen;
  }

  async function startbildAnfrage(daten) {
    try {
      startbild = (await medienAnfrage(daten)).startbild;
      startbildZeigen();
    } catch (fehler) {
      startbildZeigen(fehler.message);
    }
  }

  if (startFeld) {
    document.getElementById('startbild-knopf').addEventListener('click', () => startDatei.click());
    document.getElementById('startbild-weg').addEventListener('click', () => startbildAnfrage({ aktion: 'startbild-entfernen' }));
    startDatei.addEventListener('change', () => {
      const datei = startDatei.files[0];
      startDatei.value = '';
      if (!datei) return;
      if (datei.size > 10 * 1024 * 1024) { startbildZeigen('„' + datei.name + '“ ist größer als 10 MB.'); return; }
      startbildZeigen('„' + datei.name + '“ wird hochgeladen …');
      const daten = new FormData();
      daten.append('aktion', 'startbild');
      daten.append('datei', datei);
      startbildAnfrage(daten);
    });
    startbildZeigen();
  }

  if (medienUrl) {
    document.querySelectorAll('[data-medium-box]').forEach((box) => mediumFuellen(box, JSON.parse(box.dataset.mediumBox)));
  }

  const platzhalter = feld.placeholder;
  function medienHinweis() {
    const art = mediumArt();
    const hinweis = document.getElementById('medien-hinweis');
    if (hinweis) {
      hinweis.hidden = !art;
      hinweis.textContent = art === 'bild' ? 'Bildmodell: Deine Eingabe ist die Bildbeschreibung und geht an Venice. Jedes Bild kostet rund 0,07 $ Guthaben.'
        : art === 'video' ? 'Videomodell: Beschreibe die Bewegung. Vor dem Start siehst du den Preis. Startbild und Beschreibung gehen an Venice.' : '';
    }
    if (startFeld) startFeld.hidden = art !== 'video';
    feld.placeholder = art === 'bild' ? 'Bild beschreiben …' : art === 'video' ? 'Bewegung im Video beschreiben …' : platzhalter;
  }
  medienHinweis();
  modellWahl?.addEventListener('change', medienHinweis);

  // ---------- Mailanhänge ----------
  const anhangUrl = wurzel.dataset.anhang || null;
  const uploadListe = document.getElementById('upload-liste');
  const uploadHinweis = document.getElementById('upload-hinweis');
  const uploadDatei = document.getElementById('upload-datei');

  function uploadMeldung(text) {
    uploadHinweis.textContent = text;
    uploadHinweis.hidden = text === '';
  }

  // Dateinamen können aus Mails oder vom Rechner stammen: nur als Text einsetzen
  function uploadsZeigen(uploads) {
    uploadListe.innerHTML = '';
    uploads.forEach((u) => {
      const li = document.createElement('li');
      li.className = 'inline-flex max-w-full items-center gap-2 rounded-full border border-linie bg-papier py-1 pl-3 pr-1 text-xs text-text';
      const name = document.createElement('span');
      name.className = 'truncate';
      name.textContent = u.name + ' · ' + u.groesse;
      const weg = document.createElement('button');
      weg.type = 'button';
      weg.className = 'inline-flex size-6 cursor-pointer items-center justify-center rounded-full text-leise hover:bg-flaeche hover:text-tinte';
      weg.textContent = '×';
      weg.setAttribute('aria-label', 'Anhang „' + u.name + '“ entfernen');
      weg.addEventListener('click', () => uploadAnfrage({ aktion: 'entfernen', id: u.id }));
      li.append(name, weg);
      uploadListe.appendChild(li);
    });
    uploadListe.hidden = !uploads.length;
  }

  async function uploadAnfrage(daten) {
    let koerper = daten;
    if (!(daten instanceof FormData)) koerper = new URLSearchParams(daten);
    try {
      const antwort = await fetch(anhangUrl, { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: koerper, credentials: 'same-origin' });
      const json = await antwort.json().catch(() => null);
      if (!json?.ok) throw new Error(json?.fehler || 'Unerwartete Antwort vom Server (' + antwort.status + ').');
      uploadsZeigen(json.uploads);
      return true;
    } catch (fehler) {
      uploadMeldung(fehler.message);
      return false;
    }
  }

  if (anhangUrl) {
    uploadsZeigen(JSON.parse(wurzel.dataset.uploads || '[]'));
    document.getElementById('upload-knopf').addEventListener('click', () => uploadDatei.click());
    uploadDatei.addEventListener('change', async () => {
      const dateien = [...uploadDatei.files];
      uploadDatei.value = '';
      for (const datei of dateien) {
        if (datei.size > 20 * 1024 * 1024) { uploadMeldung('„' + datei.name + '“ ist zu groß (höchstens 20 MB).'); return; }
        uploadMeldung('„' + datei.name + '“ wird hochgeladen …');
        const daten = new FormData();
        daten.append('aktion', 'hochladen');
        daten.append('datei', datei);
        if (!await uploadAnfrage(daten)) return;
      }
      uploadMeldung('Vorgemerkt. Sag dem KI-Assistenten, an wen die Mail mit dem Anhang gehen soll.');
      feld.focus();
    });
  }

  // Anhänge gelesener Mails zum Herunterladen (der Inhalt geht nicht an das KI-Modell)
  function mailAnhaenge(anhaenge) {
    const li = document.createElement('li');
    li.className = 'wa-einzug';
    const liste = document.createElement('ul');
    liste.className = 'flex max-w-[92%] flex-wrap gap-2';
    liste.setAttribute('aria-label', 'Anhänge der Mail');
    anhaenge.forEach((a) => {
      const eintrag = document.createElement('li');
      const link = document.createElement('a');
      link.className = 'inline-flex max-w-full items-center gap-2 rounded-full border border-linie bg-flaeche px-3 py-1.5 text-xs text-tinte hover:border-akzent/60';
      link.href = anhangUrl + '?' + new URLSearchParams({ postfach: a.postfach, id: a.id, nr: a.nr });
      link.setAttribute('download', '');
      link.textContent = '↓ ' + a.name + ' · ' + a.groesse;
      eintrag.appendChild(link);
      liste.appendChild(eintrag);
    });
    li.appendChild(liste);
    verlauf.appendChild(li);
    li.scrollIntoView({ behavior: 'smooth', block: 'end' });
  }

  function zeigeErgebnis(json) {
    if (json.mails && json.mails.length) mailTreffer(json.mails);
    if (json.antwort || (json.werkzeuge && json.werkzeuge.length)) blase('agent', json.antwort, json.werkzeuge);
    if (medienUrl && json.medien) json.medien.forEach(mediumBlase);
    if (anhangUrl) {
      if (json.anhaenge && json.anhaenge.length) mailAnhaenge(json.anhaenge);
      uploadMeldung('');
      uploadAnfrage({ aktion: 'liste' }); // versendete Anhänge sind verbraucht
    }
    if (json.freigabe) {
      document.getElementById('freigabe-text').textContent = json.freigabe.beschreibung;
      document.getElementById('freigabe-token').value = json.freigabe.token;
      freigabe.classList.remove('hidden');
      freigabe.scrollIntoView({ behavior: 'smooth', block: 'center' });
    } else {
      freigabe.classList.add('hidden');
    }
  }

  async function fragen(text) {
    if (beschaeftigt || !text.trim()) return;
    if (!freigabe.classList.contains('hidden')) { alert('Bitte zuerst über die vorgeschlagene Aktion entscheiden.'); return; }
    verstummen();
    blase('ich', text);
    feld.value = '';
    feld.style.height = '';
    sperren(true);
    const warten = denkt(mediumArt() === 'bild' ? 'Erzeuge das Bild, das kann ein paar Minuten dauern …' : undefined);
    try {
      zeigeErgebnis(await senden({ aktion: 'frage', text }));
    } catch (fehler) {
      blase('agent', '**Fehler:** ' + fehler.message);
    } finally {
      warten.remove();
      sperren(false);
      feld.focus();
    }
  }

  freigabe.querySelectorAll('[data-entscheidung]').forEach((b) => b.addEventListener('click', async () => {
    if (beschaeftigt) return;
    sperren(true);
    freigabe.classList.add('hidden');
    const warten = denkt();
    try {
      zeigeErgebnis(await senden({ aktion: 'entscheiden', token: document.getElementById('freigabe-token').value, entscheidung: b.dataset.entscheidung }));
    } catch (fehler) {
      blase('agent', '**Fehler:** ' + fehler.message);
    } finally {
      warten.remove();
      sperren(false);
    }
  }));

  async function neuesGespraech() {
    if (!confirm('Den bisherigen Gesprächsverlauf löschen und neu beginnen?')) return;
    try { await senden({ aktion: 'neu' }); window.location.reload(); } catch (fehler) { alert(fehler.message); }
  }
  document.querySelector('[data-neues-gespraech]')?.addEventListener('click', neuesGespraech);
  // Reine Chat-Modelle (Venice): Hinweis, was sie nicht sehen
  function modellHinweis() {
    const hinweis = document.getElementById('nurchat-hinweis');
    if (hinweis) hinweis.hidden = !modellWahl?.selectedOptions[0]?.hasAttribute('data-nurchat');
  }
  modellHinweis();
  modellWahl?.addEventListener('change', modellHinweis);
  modellWahl?.addEventListener('change', async () => {
    try { await senden({ aktion: 'modell' }); } catch (fehler) { alert(fehler.message); }
  });

  // ---------- Spracheingabe ----------
  // Nur Spracherkennung auf dem Gerät (processLocally): Die Audiodaten verlassen den Rechner nicht. Browser, die nur
  // über einen Online-Dienst erkennen, bekommen keinen Mikrofon-Knopf.
  const Erkennung = window.SpeechRecognition || window.webkitSpeechRecognition || null;
  const mikro = document.getElementById('mikro');
  const mikroHinweis = document.getElementById('mikro-hinweis');
  const SPRACHE = { langs: ['de-DE'], processLocally: true };
  let erkennung = null;
  let hoertZu = false;

  function mikroMeldung(text) {
    mikroHinweis.textContent = text;
    mikroHinweis.classList.toggle('hidden', !text);
  }

  function mikroZustand(an) {
    hoertZu = an;
    zustand('hoert', an);
    mikro.setAttribute('aria-pressed', String(an));
    mikro.setAttribute('aria-label', an ? 'Zuhören beenden' : 'Frage sprechen');
    mikro.classList.toggle('animate-pulse', an);
    mikro.classList.toggle('border-akzent', an);
    mikro.classList.toggle('text-akzent-lesbar', an);
  }

  async function zuhoeren() {
    if (hoertZu) { erkennung?.stop(); return; }
    if (beschaeftigt) return;
    verstummen();
    try {
      let stand = await Erkennung.available(SPRACHE);
      if (stand === 'downloadable' || stand === 'downloading') {
        mikroMeldung('Das deutsche Sprachpaket wird einmalig auf dieses Gerät geladen …');
        const ok = await Erkennung.install(SPRACHE);
        stand = ok ? 'available' : 'unavailable';
      }
      if (stand !== 'available') {
        mikroMeldung('Spracheingabe ist hier nicht möglich: Dieser Browser kann Deutsch nicht auf dem Gerät erkennen (z. B. im aktuellen Chrome nutzen).');
        return;
      }
    } catch (fehler) {
      mikroMeldung('Spracheingabe ist hier nicht möglich (' + fehler.message + ').');
      return;
    }
    erkennung = new Erkennung();
    erkennung.lang = 'de-DE';
    erkennung.processLocally = true;
    erkennung.interimResults = true;
    erkennung.continuous = false;
    erkennung.maxAlternatives = 1;
    const vorher = feld.value.trim();
    let endgueltig = '';
    erkennung.onstart = () => { mikroZustand(true); mikroMeldung('Ich höre zu … (zum Beenden erneut auf das Mikrofon tippen)'); };
    erkennung.onresult = (e) => {
      let zwischen = '';
      endgueltig = '';
      for (const r of e.results) { if (r.isFinal) endgueltig += r[0].transcript; else zwischen += r[0].transcript; }
      feld.value = (vorher ? vorher + ' ' : '') + (endgueltig + zwischen).trim();
      feld.dispatchEvent(new Event('input'));
    };
    erkennung.onerror = (e) => {
      const meldung = { 'not-allowed': 'Kein Zugriff auf das Mikrofon – bitte im Browser erlauben.', 'no-speech': 'Nichts gehört – bitte noch einmal versuchen.',
        'audio-capture': 'Kein Mikrofon gefunden.', 'language-not-supported': 'Deutsch wird hier nicht auf dem Gerät erkannt.' }[e.error];
      mikroMeldung(meldung || (e.error === 'aborted' ? '' : 'Spracheingabe abgebrochen (' + e.error + ').'));
    };
    erkennung.onend = () => {
      mikroZustand(false);
      erkennung = null;
      if (endgueltig.trim()) { mikroMeldung(''); fragen(feld.value); }
      else if (mikroHinweis.textContent.startsWith('Ich höre')) mikroMeldung('');
    };
    try { erkennung.start(); } catch (fehler) { mikroMeldung('Spracheingabe konnte nicht starten (' + fehler.message + ').'); }
  }

  if (mikro && Erkennung && 'processLocally' in Erkennung.prototype && typeof Erkennung.available === 'function') {
    mikro.hidden = false;
    mikro.addEventListener('click', zuhoeren);
  }

  form.addEventListener('submit', (e) => { e.preventDefault(); fragen(feld.value); });
  feld.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); fragen(feld.value); } });
  feld.addEventListener('input', () => { feld.style.height = 'auto'; feld.style.height = Math.min(feld.scrollHeight, 192) + 'px'; });
  document.querySelectorAll('[data-vorschlag]').forEach((b) => b.addEventListener('click', () => fragen(b.textContent.trim())));
  verlauf.lastElementChild?.scrollIntoView({ block: 'end' });

  // Frage von der Übersicht: sofort stellen; bei Bild-/Videomodellen (kostenpflichtig) nur ins Feld setzen
  const vorfrage = document.getElementById('webagent').dataset.vorfrage;
  if (vorfrage) {
    const wahl = document.getElementById('modell-wahl');
    feld.value = vorfrage;
    feld.dispatchEvent(new Event('input'));
    if (!wahl?.selectedOptions[0]?.dataset.medium) fragen(vorfrage);
  }
})();
