// Piper im Browser: spricht Text mit der Open-Source-Stimme „Thorsten medium“ (CC0) ganz auf dem Gerät.
// Lautwandler piper-phonemize mit espeak-ng (GPL-3.0, WebAssembly) und ONNX Runtime Web (MIT) laden die Stimme und
// alle Bausteine nur vom eigenen Server (assets/stimme/, angelegt mit `npm run stimme`) – kein Text verlässt das Gerät.
// Die großen Dateien (rund 88 MB) landen beim ersten Vorlesen im Cache Storage des Browsers und kommen danach von dort.
//
// window.kbsPiper.einrichten(basisUrl)  – Ordner der Stimme (mit Schrägstrich am Ende)
// window.kbsPiper.verfuegbar()          – WebAssembly und Cache Storage vorhanden?
// window.kbsPiper.laden(fortschritt)    – lädt alles einmalig; fortschritt(anteil 0…1)
// window.kbsPiper.sprechen(text)        – Promise<{ pcm: Float32Array, rate: number }> für einen Satz bzw. Abschnitt
(function () {
  'use strict';

  const CACHE = 'kbs-stimme-1';
  const MODELL = 'de_DE-thorsten-medium.onnx';
  let basis = '';
  let ladeVersprechen = null;
  let ort = null;
  let sitzung = null;
  let konfig = null;
  let lautDaten = null;
  let warteschlange = Promise.resolve();

  const verfuegbar = () => typeof WebAssembly === 'object' && 'caches' in window && window.isSecureContext;

  function skript(url) {
    return new Promise((ok, fehler) => {
      const s = document.createElement('script');
      s.src = url;
      s.onload = ok;
      s.onerror = () => fehler(new Error('Laden fehlgeschlagen: ' + url));
      document.head.appendChild(s);
    });
  }

  // Datei aus dem Cache Storage oder vom Server (mit Fortschritt), danach im Cache ablegen.
  async function holen(datei, fortschritt) {
    const url = basis + datei;
    const cache = await caches.open(CACHE);
    const treffer = await cache.match(url);
    if (treffer) {
      const puffer = await treffer.arrayBuffer();
      fortschritt(puffer.byteLength, puffer.byteLength);
      return puffer;
    }
    const antwort = await fetch(url);
    if (!antwort.ok || !antwort.body) throw new Error('Stimme nicht gefunden (' + antwort.status + '): ' + datei);
    const gesamt = Number(antwort.headers.get('Content-Length')) || 0;
    const leser = antwort.body.getReader();
    const teile = [];
    let geladen = 0;
    for (;;) {
      const { done, value } = await leser.read();
      if (done) break;
      teile.push(value);
      geladen += value.length;
      fortschritt(geladen, gesamt || geladen);
    }
    const blob = new Blob(teile);
    try {
      await cache.put(url, new Response(blob, { headers: { 'Content-Type': 'application/octet-stream' } }));
    } catch { /* Speicher voll: nächstes Mal erneut laden */ }
    return blob.arrayBuffer();
  }

  function laden(fortschritt = () => {}) {
    if (ladeVersprechen) return ladeVersprechen;
    ladeVersprechen = (async () => {
      if (!basis) throw new Error('Ordner der Stimme fehlt.');
      konfig = await (await fetch(basis + MODELL + '.json')).json();
      // Fortschritt über die beiden großen Dateien zusammen
      const stand = { modell: [0, 1], daten: [0, 1] };
      const melden = (teil) => (g, t) => {
        stand[teil] = [g, t];
        fortschritt((stand.modell[0] + stand.daten[0]) / Math.max(1, stand.modell[1] + stand.daten[1]));
      };
      await skript(basis + 'ort.wasm.min.js');
      ort = window.ort;
      ort.env.wasm.numThreads = 1; // ohne Cross-Origin-Isolation keine Threads
      ort.env.wasm.wasmPaths = basis;
      const [modell, daten] = await Promise.all([holen(MODELL, melden('modell')), holen('piper_phonemize.data', melden('daten'))]);
      lautDaten = daten;
      sitzung = await ort.InferenceSession.create(modell, { executionProviders: ['wasm'] });
      await skript(basis + 'piper_phonemize.js');
      fortschritt(1);
    })();
    ladeVersprechen.catch(() => { ladeVersprechen = null; });
    return ladeVersprechen;
  }

  // Text → Phonem-IDs mit espeak-ng (je Aufruf ein frisches Modul: callMain ist nur einmal je Instanz verlässlich).
  function phoneme(text) {
    return new Promise((ok, fehler) => {
      let erledigt = false;
      window.createPiperPhonemize({
        print: (zeile) => {
          if (erledigt) return;
          try { erledigt = true; ok(JSON.parse(zeile).phoneme_ids); } catch (e) { fehler(e); }
        },
        printErr: () => {},
        locateFile: (datei) => basis + datei,
        getPreloadedPackage: () => lautDaten,
      }).then((modul) => {
        modul.callMain(['-l', konfig.espeak.voice, '--input', JSON.stringify([{ text }]), '--espeak_data', '/espeak-ng-data']);
        if (!erledigt) fehler(new Error('Keine Phoneme erhalten.'));
      }, fehler);
    });
  }

  async function synthese(text) {
    await laden();
    const ids = await phoneme(text);
    if (!ids || !ids.length) return { pcm: new Float32Array(0), rate: konfig.audio.sample_rate };
    const inf = konfig.inference || {};
    const feeds = {
      input: new ort.Tensor('int64', BigInt64Array.from(ids, (n) => BigInt(n)), [1, ids.length]),
      input_lengths: new ort.Tensor('int64', BigInt64Array.from([BigInt(ids.length)]), [1]),
      scales: new ort.Tensor('float32', Float32Array.from([inf.noise_scale ?? 0.667, inf.length_scale ?? 1, inf.noise_w ?? 0.8]), [3]),
    };
    if (Object.keys(konfig.speaker_id_map || {}).length) feeds.sid = new ort.Tensor('int64', BigInt64Array.from([0n]), [1]);
    const { output } = await sitzung.run(feeds);
    return { pcm: output.data, rate: konfig.audio.sample_rate };
  }

  // Aufträge nacheinander abarbeiten (ein Modell, ein Rechenkern).
  function sprechen(text) {
    const auftrag = warteschlange.then(() => synthese(text));
    warteschlange = auftrag.catch(() => {});
    return auftrag;
  }

  window.kbsPiper = {
    einrichten: (url) => { basis = url.endsWith('/') ? url : url + '/'; },
    verfuegbar,
    laden,
    geladen: () => !!sitzung,
    sprechen,
  };
})();
