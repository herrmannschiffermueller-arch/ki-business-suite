// Tabellenkalkulation: Raster, Bearbeiten, Auswahl, Kopieren und Einfügen, Rückgängig, automatisches Speichern, CSV.
// Die Rechenlogik steht in modell.js (KbsTabellen); hier geht es nur um Darstellung und Bedienung.
(function () {
  'use strict';

  const T = window.KbsTabellen;
  const basis = document.querySelector('meta[name="basis"]').content.replace(/\/$/, '');
  const csrf = document.querySelector('meta[name="csrf"]').content;

  async function senden(daten) {
    const antwort = await fetch(basis + '/tabellen/api.php', { method: 'POST', body: daten, headers: { 'X-CSRF-Token': csrf } });
    let json = null;
    try { json = await antwort.json(); } catch (e) { /* z. B. Anmeldeseite nach abgelaufener Sitzung */ }
    if (!json) throw new Error('Du bist vermutlich nicht mehr angemeldet. Lade die Seite neu und melde dich an.');
    if (!json.ok) { const f = new Error(json.fehler || 'Das Speichern ist fehlgeschlagen.'); f.konflikt = antwort.status === 409; throw f; }
    return json;
  }

  // ---------- Liste: CSV-Import ----------

  const einlesen = document.getElementById('tab-import');
  if (einlesen) {
    const meldung = document.getElementById('tab-import-status');
    einlesen.addEventListener('change', async () => {
      const datei = einlesen.files[0];
      if (!datei) return;
      meldung.classList.remove('text-minus');
      if (datei.size > 2 * 1048576) { meldung.textContent = 'Die Datei ist größer als 2 MB.'; meldung.classList.add('text-minus'); return; }
      meldung.textContent = 'Wird eingelesen …';
      try {
        const roh = await datei.arrayBuffer();
        let text;
        try { text = new TextDecoder('utf-8', { fatal: true }).decode(roh); } catch (e) { text = new TextDecoder('windows-1252').decode(roh); } // Excel speichert „CSV“ oft in ANSI
        const zeilen = T.csvLesen(text);
        if (!zeilen.length) throw new Error('Die Datei enthält keine Daten.');
        const { blatt, abgeschnitten } = T.blattAusCsv(zeilen);
        const daten = new FormData();
        daten.append('aktion', 'anlegen');
        daten.append('name', datei.name.replace(/\.[^.]+$/, '').slice(0, 120) || 'Import');
        daten.append('inhalt', T.blattZuJson(blatt));
        const antwort = await senden(daten);
        if (abgeschnitten) sessionStorage.setItem('kbs-tab-abgeschnitten', '1');
        window.location.href = basis + '/tabellen/index.php?id=' + antwort.id;
      } catch (e) {
        meldung.textContent = e.message;
        meldung.classList.add('text-minus');
      }
    });
  }

  // ---------- Editor ----------

  const app = document.getElementById('tab-app');
  if (!app) return;

  const nurLesen = app.dataset.lesen === '1';
  const id = app.dataset.id;
  let version = Number(app.dataset.version);
  let blatt = T.blattAusJson(JSON.parse(document.getElementById('tab-daten').textContent));
  let rechner = T.rechner(blatt);

  const raster = document.getElementById('tab-raster');
  const feldName = document.getElementById('tab-name');
  const formel = document.getElementById('tab-formel');
  const refAnzeige = document.getElementById('tab-ref');
  const status = document.getElementById('tab-status');
  const summeAnzeige = document.getElementById('tab-summe');
  const formatWahl = document.getElementById('tab-format');
  const knoepfe = {};
  app.querySelectorAll('[data-aktion]').forEach((k) => { knoepfe[k.dataset.aktion] = k; });

  const STANDARD_BREITE = 100;
  let aktiv = { s: 1, z: 1 };
  let anker = { s: 1, z: 1 };
  let ende = { s: 1, z: 1 }; // gegenüberliegende Ecke des markierten Bereichs; aktiv ist die Zelle, in die geschrieben wird
  let bearbeiten = null; // {ref, ursprung}
  let zellen = new Map(); // ref → <td>
  let gezeichnet = new Set();
  let markiert = [];
  let spaltenKoepfe = [];
  let zeilenKoepfe = [];
  const rueckgaengig = [];
  const wiederholen = [];
  let kopierPuffer = null;
  let kopierText = null;
  let geaendert = false;
  let speichertGerade = false;
  let nochmal = false;
  let konflikt = false;
  let nameGeaendert = false;
  let speicherZeit = 0;

  const ref = (s, z) => T.refText(s, z);
  const auswahl = () => ({ s1: Math.min(anker.s, ende.s), s2: Math.max(anker.s, ende.s), z1: Math.min(anker.z, ende.z), z2: Math.max(anker.z, ende.z) });
  const begrenze = (p) => ({ s: Math.max(1, Math.min(blatt.sp, p.s)), z: Math.max(1, Math.min(blatt.ze, p.z)) });

  function meldung(text, fehler) {
    status.textContent = text;
    status.classList.toggle('text-minus', !!fehler);
    status.classList.toggle('font-semibold', !!fehler);
  }

  // ---------- Aufbau ----------

  function breite(nr) { return blatt.w[T.spaltenName(nr)] || STANDARD_BREITE; }

  function aufbauen() {
    raster.textContent = '';
    zellen = new Map();
    gezeichnet = new Set();
    markiert = [];
    spaltenKoepfe = [];
    zeilenKoepfe = [];
    const tabelle = document.createElement('table');
    const gruppe = document.createElement('colgroup');
    const ecke = document.createElement('col');
    ecke.style.width = '3rem';
    gruppe.appendChild(ecke);
    for (let s = 1; s <= blatt.sp; s++) { const c = document.createElement('col'); c.style.width = breite(s) + 'px'; gruppe.appendChild(c); }
    tabelle.appendChild(gruppe);
    tabelle.style.width = 'calc(3rem + ' + Array.from({ length: blatt.sp }, (_, i) => breite(i + 1)).reduce((a, b) => a + b, 0) + 'px)';
    const kopf = document.createElement('thead');
    const kopfZeile = document.createElement('tr');
    const eck = document.createElement('th');
    eck.className = 'tab-eck';
    eck.scope = 'col';
    eck.innerHTML = '<span class="sr-only">Alles markieren</span>';
    eck.addEventListener('mousedown', (e) => { e.preventDefault(); waehleAlles(); raster.focus(); });
    kopfZeile.appendChild(eck);
    for (let s = 1; s <= blatt.sp; s++) {
      const th = document.createElement('th');
      th.className = 'tab-kopf relative';
      th.scope = 'col';
      th.textContent = T.spaltenName(s);
      th.dataset.s = String(s);
      const griff = document.createElement('span');
      griff.className = 'tab-griff';
      griff.dataset.griff = String(s);
      th.appendChild(griff);
      kopfZeile.appendChild(th);
      spaltenKoepfe[s] = th;
    }
    kopf.appendChild(kopfZeile);
    tabelle.appendChild(kopf);
    const koerper = document.createElement('tbody');
    for (let z = 1; z <= blatt.ze; z++) {
      const tr = document.createElement('tr');
      const th = document.createElement('th');
      th.className = 'tab-zeilenkopf';
      th.scope = 'row';
      th.textContent = String(z);
      th.dataset.z = String(z);
      tr.appendChild(th);
      zeilenKoepfe[z] = th;
      for (let s = 1; s <= blatt.sp; s++) {
        const td = document.createElement('td');
        td.className = 'tab-zelle';
        td.dataset.s = String(s);
        td.dataset.z = String(z);
        td.id = 'tz-' + ref(s, z);
        td.setAttribute('role', 'gridcell');
        tr.appendChild(td);
        zellen.set(ref(s, z), td);
      }
      koerper.appendChild(tr);
    }
    tabelle.appendChild(koerper);
    raster.appendChild(tabelle);
    raster.appendChild(editor); // das Eingabefeld liegt im Raster und wird beim Leeren mit entfernt
    raster.setAttribute('aria-activedescendant', '');
    zeichneAlle();
    markiereAuswahl();
  }

  // ---------- Zeichnen ----------

  function zeichneZelle(r) {
    const td = zellen.get(r);
    if (!td) return;
    const wert = rechner.wert(r);
    const fm = blatt.f[r] || {};
    td.textContent = T.anzeige(wert, fm);
    td.style.fontWeight = fm.b ? '700' : '';
    td.style.fontStyle = fm.i ? 'italic' : '';
    const ausr = fm.a || (typeof wert === 'number' ? 'r' : wert instanceof T.Fehler || typeof wert === 'boolean' ? 'm' : 'l');
    td.style.textAlign = ausr === 'r' ? 'right' : ausr === 'm' ? 'center' : 'left';
    td.style.color = wert instanceof T.Fehler ? 'var(--color-minus)' : '';
  }

  function zeichneAlle() {
    rechner = T.rechner(blatt);
    const jetzt = new Set([...Object.keys(blatt.z), ...Object.keys(blatt.f)]);
    for (const r of gezeichnet) if (!jetzt.has(r)) { const td = zellen.get(r); if (td) { td.textContent = ''; td.removeAttribute('style'); } }
    for (const r of jetzt) zeichneZelle(r);
    gezeichnet = jetzt;
    aktualisiereLeiste();
  }

  function markiereAuswahl() {
    for (const el of markiert) el.classList.remove('tab-gewaehlt', 'tab-aktiv', 'tab-kopf-an');
    markiert = [];
    const a = auswahl();
    for (let z = a.z1; z <= a.z2; z++) {
      for (let s = a.s1; s <= a.s2; s++) {
        const td = zellen.get(ref(s, z));
        if (!td) continue;
        td.classList.add('tab-gewaehlt');
        markiert.push(td);
      }
    }
    for (let s = a.s1; s <= a.s2; s++) { spaltenKoepfe[s].classList.add('tab-kopf-an'); markiert.push(spaltenKoepfe[s]); }
    for (let z = a.z1; z <= a.z2; z++) { zeilenKoepfe[z].classList.add('tab-kopf-an'); markiert.push(zeilenKoepfe[z]); }
    const td = zellen.get(ref(aktiv.s, aktiv.z));
    td.classList.remove('tab-gewaehlt');
    td.classList.add('tab-aktiv');
    markiert.push(td);
    raster.setAttribute('aria-activedescendant', td.id);
    refAnzeige.textContent = ref(aktiv.s, aktiv.z);
    aktualisiereLeiste();
  }

  function zeigeSichtbar(p) {
    const td = zellen.get(ref(p.s, p.z));
    const r = raster.getBoundingClientRect();
    const t = td.getBoundingClientRect();
    const kopfH = 32;
    const zeileB = 48;
    if (t.top < r.top + kopfH) raster.scrollTop -= r.top + kopfH - t.top;
    else if (t.bottom > r.bottom - 16) raster.scrollTop += t.bottom - r.bottom + 16;
    if (t.left < r.left + zeileB) raster.scrollLeft -= r.left + zeileB - t.left;
    else if (t.right > r.right - 16) raster.scrollLeft += t.right - r.right + 16;
  }

  function aktualisiereLeiste() {
    if (!bearbeiten) formel.value = blatt.z[ref(aktiv.s, aktiv.z)] ?? '';
    const fm = blatt.f[ref(aktiv.s, aktiv.z)] || {};
    if (!nurLesen) {
      knoepfe.fett.setAttribute('aria-pressed', fm.b ? 'true' : 'false');
      knoepfe.kursiv.setAttribute('aria-pressed', fm.i ? 'true' : 'false');
      knoepfe.links.setAttribute('aria-pressed', fm.a === 'l' ? 'true' : 'false');
      knoepfe.mitte.setAttribute('aria-pressed', fm.a === 'm' ? 'true' : 'false');
      knoepfe.rechts.setAttribute('aria-pressed', fm.a === 'r' ? 'true' : 'false');
      formatWahl.value = fm.z || '';
      knoepfe.zurueck.disabled = rueckgaengig.length === 0;
      knoepfe.wieder.disabled = wiederholen.length === 0;
    }
    // Summe, Mittelwert und Anzahl der markierten Zahlen
    const a = auswahl();
    if ((a.s2 - a.s1 + 1) * (a.z2 - a.z1 + 1) > 1) {
      const zahlen = [];
      for (let z = a.z1; z <= a.z2; z++) for (let s = a.s1; s <= a.s2; s++) { const w = rechner.wert(ref(s, z)); if (typeof w === 'number') zahlen.push(w); }
      if (zahlen.length) {
        const summe = zahlen.reduce((x, y) => x + y, 0);
        summeAnzeige.textContent = 'Summe ' + T.anzeige(Number(summe.toPrecision(15)), {}) + ' · Mittelwert ' + T.anzeige(Number((summe / zahlen.length).toPrecision(15)), {}) + ' · Anzahl ' + zahlen.length;
        return;
      }
    }
    summeAnzeige.textContent = '';
  }

  // ---------- Ändern, Rückgängig, Speichern ----------

  /** Ändert das Blatt über fn (mit Rückgängig-Schritt); gibt false zurück, wenn fn abbricht. */
  function aendere(fn, neuAufbauen) {
    if (nurLesen || konflikt) return false;
    const vorher = T.blattZuJson(blatt);
    if (fn() === false) { blatt = T.blattAusJson(vorher); return false; }
    if (T.blattZuJson(blatt) === vorher) return true;
    rueckgaengig.push(vorher);
    if (rueckgaengig.length > 100) rueckgaengig.shift();
    wiederholen.length = 0;
    nachAenderung(neuAufbauen);
    return true;
  }

  function nachAenderung(neuAufbauen) {
    if (neuAufbauen) { aktiv = begrenze(aktiv); anker = begrenze(anker); ende = begrenze(ende); aufbauen(); } else zeichneAlle();
    markiereAuswahl();
    geaendert = true;
    meldung('Ungespeicherte Änderungen …');
    planeSpeichern();
  }

  function schrittZurueck(vor) {
    const quelle = vor ? wiederholen : rueckgaengig;
    if (nurLesen || !quelle.length) return;
    (vor ? rueckgaengig : wiederholen).push(T.blattZuJson(blatt));
    const alt = blatt;
    blatt = T.blattAusJson(quelle.pop());
    nachAenderung(alt.sp !== blatt.sp || alt.ze !== blatt.ze || JSON.stringify(alt.w) !== JSON.stringify(blatt.w));
  }

  let speicherTimer = null;
  function planeSpeichern() {
    clearTimeout(speicherTimer);
    speicherTimer = setTimeout(speichern, 800);
  }

  async function speichern() {
    clearTimeout(speicherTimer);
    if (nurLesen || konflikt || (!geaendert && !nameGeaendert)) return;
    if (speichertGerade) { nochmal = true; return; }
    speichertGerade = true;
    const daten = new FormData();
    daten.append('aktion', 'speichern');
    daten.append('id', id);
    daten.append('version', String(version));
    const sendeInhalt = geaendert;
    const sendeName = nameGeaendert;
    if (sendeInhalt) daten.append('inhalt', T.blattZuJson(blatt));
    if (sendeName) daten.append('name', feldName.value);
    geaendert = false;
    nameGeaendert = false;
    try {
      const antwort = await senden(daten);
      version = antwort.version;
      speicherZeit = Date.now();
      if (!geaendert && !nameGeaendert) meldung('Gespeichert um ' + new Date().toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) + ' Uhr.');
    } catch (e) {
      geaendert = geaendert || sendeInhalt;
      nameGeaendert = nameGeaendert || sendeName;
      if (e.konflikt) {
        konflikt = true;
        meldung(e.message + ' Deine letzten Änderungen sind hier nicht gespeichert.', true);
        status.insertAdjacentHTML('beforeend', ' <a href="" class="font-semibold">Seite neu laden</a>');
      } else {
        meldung(e.message + ' Es wird gleich noch einmal versucht.', true);
        speicherTimer = setTimeout(speichern, 5000);
      }
    } finally {
      speichertGerade = false;
      if (nochmal) { nochmal = false; speichern(); }
    }
  }

  window.addEventListener('beforeunload', (e) => { if (!nurLesen && !konflikt && (geaendert || nameGeaendert || speichertGerade)) { e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') speichern(); });

  if (!nurLesen) {
    feldName.addEventListener('change', () => {
      if (feldName.value.trim() === '') { meldung('Bitte gib der Tabelle einen Namen.', true); feldName.focus(); return; }
      nameGeaendert = true;
      speichern();
    });
  }

  // ---------- Auswahl und Bewegung ----------

  /** Ohne „erweitern“ wird die Zelle gewählt; mit „erweitern“ (Umschalt) wächst der Bereich bis zu ihr. */
  function setzeAktiv(p, erweitern) {
    p = begrenze(p);
    if (erweitern) ende = p; else { aktiv = p; anker = { ...p }; ende = { ...p }; }
    markiereAuswahl();
    zeigeSichtbar(p);
  }

  function waehleSpalten(s1, s2) { anker = { s: s1, z: 1 }; ende = { s: s2, z: blatt.ze }; aktiv = { s: Math.min(s1, s2), z: 1 }; markiereAuswahl(); }
  function waehleZeilen(z1, z2) { anker = { s: 1, z: z1 }; ende = { s: blatt.sp, z: z2 }; aktiv = { s: 1, z: Math.min(z1, z2) }; markiereAuswahl(); }
  function waehleAlles() { anker = { s: 1, z: 1 }; ende = { s: blatt.sp, z: blatt.ze }; aktiv = { s: 1, z: 1 }; markiereAuswahl(); }

  // ---------- Bearbeiten einer Zelle ----------

  const editor = document.createElement('input');
  editor.className = 'tab-editor';
  editor.autocomplete = 'off';
  editor.dataset.zaehler = 'aus';
  editor.maxLength = 2000;
  editor.spellcheck = false;
  editor.hidden = true;
  editor.setAttribute('aria-label', 'Zelle bearbeiten');
  raster.appendChild(editor);

  function starteBearbeiten(anfangsText) {
    if (nurLesen || konflikt) return;
    const r = ref(aktiv.s, aktiv.z);
    const td = zellen.get(r);
    const ursprung = blatt.z[r] ?? '';
    bearbeiten = { ref: r, ursprung };
    editor.hidden = false;
    editor.style.left = td.offsetLeft + 'px';
    editor.style.top = td.offsetTop + 'px';
    editor.style.width = Math.max(td.offsetWidth, 120) + 'px';
    editor.style.height = td.offsetHeight + 'px';
    editor.value = anfangsText ?? ursprung;
    formel.value = editor.value;
    editor.focus();
    if (anfangsText === undefined) editor.setSelectionRange(editor.value.length, editor.value.length);
  }

  function beendeBearbeiten(uebernehmen, fokus = true) {
    if (!bearbeiten) return;
    const { ref: r } = bearbeiten;
    const text = editor.value;
    bearbeiten = null;
    editor.hidden = true;
    if (uebernehmen && text !== (blatt.z[r] ?? '')) aendere(() => T.setze(blatt, r, text));
    if (fokus) raster.focus({ preventScroll: true });
    markiereAuswahl();
  }

  editor.addEventListener('input', () => { formel.value = editor.value; });
  editor.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); beendeBearbeiten(true); setzeAktiv({ s: aktiv.s, z: aktiv.z + (e.shiftKey ? -1 : 1) }); }
    else if (e.key === 'Tab') { e.preventDefault(); beendeBearbeiten(true); setzeAktiv({ s: aktiv.s + (e.shiftKey ? -1 : 1), z: aktiv.z }); }
    else if (e.key === 'Escape') { e.preventDefault(); beendeBearbeiten(false); }
    e.stopPropagation();
  });
  editor.addEventListener('blur', (e) => { if (bearbeiten && e.relatedTarget !== formel) beendeBearbeiten(true, false); });

  // Die Formelleiste bearbeitet dieselbe Zelle
  formel.addEventListener('focus', () => { if (!nurLesen && !bearbeiten) { bearbeiten = { ref: ref(aktiv.s, aktiv.z), ursprung: blatt.z[ref(aktiv.s, aktiv.z)] ?? '', ausLeiste: true }; } });
  formel.addEventListener('input', () => { if (bearbeiten) editor.value = formel.value; });
  formel.addEventListener('keydown', (e) => {
    if (nurLesen) return;
    if (e.key === 'Enter') { e.preventDefault(); editor.value = formel.value; beendeBearbeiten(true); setzeAktiv({ s: aktiv.s, z: aktiv.z + 1 }); }
    else if (e.key === 'Escape') { e.preventDefault(); bearbeiten = null; editor.hidden = true; formel.value = blatt.z[ref(aktiv.s, aktiv.z)] ?? ''; raster.focus({ preventScroll: true }); }
  });
  formel.addEventListener('blur', (e) => { if (bearbeiten && e.relatedTarget !== editor) { editor.value = formel.value; beendeBearbeiten(true, false); } });

  // ---------- Maus ----------

  let ziehen = null; // 'zellen' | 'spalten' | 'zeilen' | {griff, start, breite0}

  raster.addEventListener('mousedown', (e) => {
    if (e.button !== 0) return;
    const griff = e.target.closest('[data-griff]');
    if (griff && !nurLesen) {
      e.preventDefault();
      const s = Number(griff.dataset.griff);
      ziehen = { griff: s, start: e.clientX, breite0: breite(s), vorher: T.blattZuJson(blatt) };
      return;
    }
    const kopf = e.target.closest('th[data-s]');
    const zeilenkopf = e.target.closest('th[data-z]');
    const td = e.target.closest('td.tab-zelle');
    if (bearbeiten) beendeBearbeiten(true);
    if (kopf) {
      e.preventDefault();
      const s = Number(kopf.dataset.s);
      if (e.shiftKey) waehleSpalten(anker.s, s); else waehleSpalten(s, s);
      ziehen = 'spalten';
      raster.focus({ preventScroll: true });
    } else if (zeilenkopf) {
      e.preventDefault();
      const z = Number(zeilenkopf.dataset.z);
      if (e.shiftKey) waehleZeilen(anker.z, z); else waehleZeilen(z, z);
      ziehen = 'zeilen';
      raster.focus({ preventScroll: true });
    } else if (td) {
      e.preventDefault();
      setzeAktiv({ s: Number(td.dataset.s), z: Number(td.dataset.z) }, e.shiftKey);
      ziehen = 'zellen';
      raster.focus({ preventScroll: true });
    }
  });

  document.addEventListener('mousemove', (e) => {
    if (!ziehen) return;
    if (typeof ziehen === 'object') {
      const b = Math.max(40, Math.min(600, ziehen.breite0 + e.clientX - ziehen.start));
      const name = T.spaltenName(ziehen.griff);
      blatt.w[name] = b;
      const tabelle = raster.querySelector('table');
      tabelle.querySelectorAll('col')[ziehen.griff].style.width = b + 'px';
      tabelle.style.width = 'calc(3rem + ' + Array.from({ length: blatt.sp }, (_, i) => breite(i + 1)).reduce((x, y) => x + y, 0) + 'px)';
      return;
    }
    const el = document.elementFromPoint(e.clientX, e.clientY);
    const feld = el && el.closest('td.tab-zelle, th[data-s], th[data-z]');
    if (!feld) return;
    if (ziehen === 'zellen' && feld.matches('td')) { ende = { s: Number(feld.dataset.s), z: Number(feld.dataset.z) }; markiereAuswahl(); }
    else if (ziehen === 'spalten' && feld.dataset.s) { ende = { s: Number(feld.dataset.s), z: blatt.ze }; markiereAuswahl(); }
    else if (ziehen === 'zeilen' && feld.dataset.z) { ende = { s: blatt.sp, z: Number(feld.dataset.z) }; markiereAuswahl(); }
  });

  document.addEventListener('mouseup', () => {
    if (ziehen && typeof ziehen === 'object') {
      const neu = T.blattZuJson(blatt);
      if (neu !== ziehen.vorher) { rueckgaengig.push(ziehen.vorher); wiederholen.length = 0; nachAenderung(false); }
    }
    ziehen = null;
  });

  raster.addEventListener('dblclick', (e) => {
    if (e.target.closest('td.tab-zelle')) starteBearbeiten();
    const griff = e.target.closest('[data-griff]');
    if (griff && !nurLesen) aendere(() => { delete blatt.w[T.spaltenName(Number(griff.dataset.griff))]; }, true);
  });

  // ---------- Tastatur ----------

  function schreibbar(e) { return e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey; }

  raster.addEventListener('keydown', (e) => {
    if (bearbeiten) return;
    const mod = e.ctrlKey || e.metaKey;
    const erweitern = e.shiftKey;
    const ausgang = erweitern ? ende : aktiv;
    const gehe = (ds, dz) => { e.preventDefault(); setzeAktiv({ s: ausgang.s + ds, z: ausgang.z + dz }, erweitern); };
    switch (e.key) {
      case 'ArrowLeft': if (mod) { e.preventDefault(); setzeAktiv({ s: 1, z: ausgang.z }, erweitern); } else gehe(-1, 0); return;
      case 'ArrowRight': if (mod) { e.preventDefault(); setzeAktiv({ s: blatt.sp, z: ausgang.z }, erweitern); } else gehe(1, 0); return;
      case 'ArrowUp': if (mod) { e.preventDefault(); setzeAktiv({ s: ausgang.s, z: 1 }, erweitern); } else gehe(0, -1); return;
      case 'ArrowDown': if (mod) { e.preventDefault(); setzeAktiv({ s: ausgang.s, z: blatt.ze }, erweitern); } else gehe(0, 1); return;
      case 'PageUp': gehe(0, -10); return;
      case 'PageDown': gehe(0, 10); return;
      case 'Home': e.preventDefault(); setzeAktiv({ s: 1, z: mod ? 1 : ausgang.z }, erweitern); return;
      case 'End': e.preventDefault(); setzeAktiv({ s: blatt.sp, z: mod ? blatt.ze : ausgang.z }, erweitern); return;
      case 'Tab': e.preventDefault(); setzeAktiv({ s: aktiv.s + (e.shiftKey ? -1 : 1), z: aktiv.z }, false); return;
      case 'Enter': e.preventDefault(); if (e.shiftKey) setzeAktiv({ s: aktiv.s, z: aktiv.z - 1 }, false); else starteBearbeiten(); return;
      case 'F2': e.preventDefault(); starteBearbeiten(); return;
      case 'Escape': anker = { ...aktiv }; ende = { ...aktiv }; markiereAuswahl(); return;
      case 'Delete': case 'Backspace': e.preventDefault(); leere(); return;
      default:
    }
    if (mod) {
      const k = e.key.toLowerCase();
      if (k === 'a') { e.preventDefault(); waehleAlles(); }
      else if (k === 'z') { e.preventDefault(); schrittZurueck(e.shiftKey); }
      else if (k === 'y') { e.preventDefault(); schrittZurueck(true); }
      else if (k === 'b') { e.preventDefault(); format('b'); }
      else if (k === 'i') { e.preventDefault(); format('i'); }
      return;
    }
    if (schreibbar(e) && !nurLesen) { e.preventDefault(); starteBearbeiten(e.key); }
  });

  function leere() {
    const a = auswahl();
    aendere(() => { for (let z = a.z1; z <= a.z2; z++) for (let s = a.s1; s <= a.s2; s++) delete blatt.z[ref(s, z)]; });
  }

  // ---------- Formatieren ----------

  function jedeZelle(fn) {
    const a = auswahl();
    for (let z = a.z1; z <= a.z2; z++) for (let s = a.s1; s <= a.s2; s++) fn(ref(s, z));
  }

  function setzeFormat(r, schluessel, wert) {
    const fm = Object.assign({}, blatt.f[r]);
    if (wert === undefined || wert === '' || wert === false) delete fm[schluessel]; else fm[schluessel] = wert;
    if (Object.keys(fm).length) blatt.f[r] = fm; else delete blatt.f[r];
  }

  function format(art, wert) {
    aendere(() => {
      if (art === 'b' || art === 'i') {
        let alle = true;
        jedeZelle((r) => { if (!(blatt.f[r] && blatt.f[r][art])) alle = false; });
        jedeZelle((r) => setzeFormat(r, art, alle ? false : 1));
      } else if (art === 'a') {
        let alle = true;
        jedeZelle((r) => { if (!(blatt.f[r] && blatt.f[r].a === wert)) alle = false; });
        jedeZelle((r) => setzeFormat(r, 'a', alle ? '' : wert));
      } else {
        jedeZelle((r) => setzeFormat(r, 'z', wert));
      }
    });
  }

  // ---------- Zeilen und Spalten ----------

  function zeilenOderSpalten(achse, einfuegen) {
    const a = auswahl();
    const anzahl = achse === 'zeile' ? a.z2 - a.z1 + 1 : a.s2 - a.s1 + 1;
    const ab = achse === 'zeile' ? a.z1 : a.s1;
    const ok = aendere(() => {
      const f = achse === 'zeile' ? (einfuegen ? T.zeileEinfuegen : T.zeileLoeschen) : (einfuegen ? T.spalteEinfuegen : T.spalteLoeschen);
      return f(blatt, ab, anzahl);
    }, true);
    if (!ok) meldung(einfuegen ? 'Mehr als ' + (achse === 'zeile' ? T.MAX_ZEILEN + ' Zeilen' : T.MAX_SPALTEN + ' Spalten') + ' sind nicht möglich.' : 'Die letzte ' + (achse === 'zeile' ? 'Zeile' : 'Spalte') + ' bleibt stehen.', true);
    else { anker = { ...aktiv }; ende = { ...aktiv }; markiereAuswahl(); }
  }

  // ---------- Kopieren und Einfügen ----------

  function auswahlAlsText() {
    const a = auswahl();
    const zeilen = [];
    for (let z = a.z1; z <= a.z2; z++) {
      const f = [];
      for (let s = a.s1; s <= a.s2; s++) f.push(T.anzeige(rechner.wert(ref(s, z)), blatt.f[ref(s, z)]).replace(/[\t\r\n]+/g, ' '));
      zeilen.push(f.join('\t'));
    }
    return zeilen.join('\r\n');
  }

  function kopiere(e, ausschneiden) {
    if (bearbeiten || (document.activeElement !== raster && !raster.contains(document.activeElement))) return;
    e.preventDefault();
    const a = auswahl();
    kopierText = auswahlAlsText();
    kopierPuffer = { s: a.s1, z: a.z1, zeilen: [] };
    for (let z = a.z1; z <= a.z2; z++) {
      const zeile = [];
      for (let s = a.s1; s <= a.s2; s++) zeile.push({ roh: blatt.z[ref(s, z)] ?? '', f: blatt.f[ref(s, z)] ? Object.assign({}, blatt.f[ref(s, z)]) : null });
      kopierPuffer.zeilen.push(zeile);
    }
    e.clipboardData.setData('text/plain', kopierText);
    if (ausschneiden && !nurLesen) leere();
    meldung(ausschneiden ? 'Ausgeschnitten.' : 'Kopiert.');
  }

  raster.addEventListener('copy', (e) => kopiere(e, false));
  raster.addEventListener('cut', (e) => kopiere(e, true));
  raster.addEventListener('paste', (e) => {
    if (bearbeiten || nurLesen) return;
    e.preventDefault();
    const text = e.clipboardData.getData('text/plain');
    if (!text) return;
    const a = auswahl();
    const startS = a.s1;
    const startZ = a.z1;
    let abgeschnitten = false;
    aendere(() => {
      if (kopierPuffer && text === kopierText) {
        kopierPuffer.zeilen.forEach((zeile, dz) => zeile.forEach((c, ds) => {
          const s = startS + ds;
          const z = startZ + dz;
          if (s > blatt.sp || z > blatt.ze) { abgeschnitten = true; return; }
          const r = ref(s, z);
          const neu = c.roh[0] === '=' ? T.verschiebeFormel(c.roh, startZ - kopierPuffer.z, startS - kopierPuffer.s) : c.roh;
          if (neu === '') delete blatt.z[r]; else blatt.z[r] = neu;
          if (c.f) blatt.f[r] = Object.assign({}, c.f); else delete blatt.f[r];
        }));
      } else {
        const zeilen = text.replace(/\r\n?/g, '\n').replace(/\n$/, '').split('\n');
        zeilen.forEach((zeile, dz) => zeile.split('\t').forEach((feld, ds) => {
          const s = startS + ds;
          const z = startZ + dz;
          if (s > blatt.sp || z > blatt.ze) { abgeschnitten = true; return; }
          T.setze(blatt, ref(s, z), feld);
        }));
      }
    });
    meldung(abgeschnitten ? 'Eingefügt. Was über die Tabelle hinausragte, wurde weggelassen.' : 'Eingefügt.', abgeschnitten);
  });

  // ---------- CSV ----------

  function csvLaden(e) {
    e.preventDefault();
    const inhalt = '\uFEFF' + T.blattZuCsv(blatt);
    const datei = (feldName.value.trim() || 'Tabelle').replace(/[\\/:*?"<>|]+/g, '_').slice(0, 80) + '.csv';
    const url = URL.createObjectURL(new Blob([inhalt], { type: 'text/csv;charset=utf-8' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = datei;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 2000);
    meldung('CSV-Datei „' + datei + '“ geladen.');
  }
  knoepfe.csv.addEventListener('click', csvLaden);

  // Stand als CSV ins Archiv legen (nur eigene Tabellen; Bestätigung über data-bestaetigen, siehe app.js)
  knoepfe.archiv?.addEventListener('click', async () => {
    knoepfe.archiv.disabled = true;
    try {
      await speichern(); // zuerst den Stand sichern, damit Archiv und Tabelle übereinstimmen
      const d = new FormData();
      d.set('aktion', 'archivieren');
      d.set('id', String(id));
      d.set('csv', T.blattZuCsv(blatt));
      await senden(d);
      meldung('Der Stand liegt jetzt im Archiv.');
    } catch (f) {
      meldung(f.message, true);
    } finally {
      knoepfe.archiv.disabled = false;
    }
  });

  // ---------- Werkzeugleiste ----------

  if (!nurLesen) {
    knoepfe.zurueck.addEventListener('click', () => { schrittZurueck(false); raster.focus(); });
    knoepfe.wieder.addEventListener('click', () => { schrittZurueck(true); raster.focus(); });
    knoepfe.fett.addEventListener('click', () => { format('b'); raster.focus(); });
    knoepfe.kursiv.addEventListener('click', () => { format('i'); raster.focus(); });
    knoepfe.links.addEventListener('click', () => { format('a', 'l'); raster.focus(); });
    knoepfe.mitte.addEventListener('click', () => { format('a', 'm'); raster.focus(); });
    knoepfe.rechts.addEventListener('click', () => { format('a', 'r'); raster.focus(); });
    formatWahl.addEventListener('change', () => { format('z', formatWahl.value); raster.focus(); });
    knoepfe['zeile-ein'].addEventListener('click', () => zeilenOderSpalten('zeile', true));
    knoepfe['zeile-aus'].addEventListener('click', () => zeilenOderSpalten('zeile', false));
    knoepfe['spalte-ein'].addEventListener('click', () => zeilenOderSpalten('spalte', true));
    knoepfe['spalte-aus'].addEventListener('click', () => zeilenOderSpalten('spalte', false));
  }

  aufbauen();
  if (sessionStorage.getItem('kbs-tab-abgeschnitten')) {
    sessionStorage.removeItem('kbs-tab-abgeschnitten');
    meldung('Die Datei war größer als ' + T.MAX_SPALTEN + ' Spalten oder ' + T.MAX_ZEILEN + ' Zeilen; der Rest wurde weggelassen.', true);
  }
  raster.focus({ preventScroll: true });
})();
