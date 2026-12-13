/* Agile Projekte (aus PM-Agile) – Speicherung in der Datenbank über projekte/agil/api.php (Warteschlange, Versionskonflikte, Statusanzeige). */
(function (root) {
  'use strict';
  const PMA = (root.PMA = root.PMA || {});

  const URL_API = 'api.php';
  const csrf = () => (document.querySelector('meta[name="csrf"]') || {}).content || '';

  /* Fehler mit HTTP-Status und Antwortdaten der API. */
  class ApiFehler extends Error {
    constructor(status, daten) {
      super((daten && daten.fehler) || 'Der Server antwortet nicht. Bitte später erneut versuchen.');
      this.status = status;
      this.daten = daten || {};
    }
  }

  async function anfrage(methode, parameter, koerper) {
    let antwort;
    try {
      antwort = await fetch(URL_API + (parameter ? '?' + new URLSearchParams(parameter) : ''), {
        method: methode,
        cache: 'no-store',
        credentials: 'same-origin',
        headers: methode === 'POST' ? { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() } : {},
        body: koerper ? JSON.stringify(koerper) : undefined,
      });
    } catch (_) {
      throw new ApiFehler(0, { fehler: 'Keine Verbindung zum Server. Deine letzte Änderung ist noch nicht gespeichert.' });
    }
    let daten = null;
    try { daten = await antwort.json(); } catch (_) { /* keine JSON-Antwort */ }
    if (!antwort.ok) {
      if (antwort.status === 401) daten = Object.assign({}, daten, { fehler: 'Deine Anmeldung ist abgelaufen. Bitte melde dich neu an; danach ist die Änderung erneut zu machen.' });
      throw new ApiFehler(antwort.status, daten);
    }
    return daten || {};
  }

  /* ---------- Statusanzeige im Kopf ---------- */
  function status(art) {
    const el = document.getElementById('speicherstatus');
    if (!el) return;
    const texte = { ok: 'Gespeichert', laeuft: 'Speichert …', fehler: 'Nicht gespeichert', '': '' };
    const klassen = { ok: 'text-gruen', laeuft: 'text-leise', fehler: 'font-semibold text-rot', '': '' };
    el.textContent = texte[art] || '';
    el.className = 'text-xs ' + (klassen[art] || '');
  }

  /* ---------- Speichern mit Warteschlange: immer nur ein Request, der letzte Stand gewinnt ---------- */
  let timer = 0;
  let laeuft = false;
  let nochmal = false;
  let offen = false;

  function vormerken() {
    offen = true;
    status('laeuft');
    clearTimeout(timer);
    timer = setTimeout(senden, 400);
  }

  async function senden() {
    const app = PMA.app;
    if (!app.z || !app.meta) return;
    if (laeuft) { nochmal = true; return; }
    laeuft = true;
    nochmal = false;
    offen = false;
    const id = app.meta.id;
    try {
      const r = await anfrage('POST', null, { aktion: 'speichern', id, version: app.meta.version, daten: app.z });
      if (app.meta && app.meta.id === id) app.metaUebernehmen(r.projekt);
      status(offen || nochmal ? 'laeuft' : 'ok');
    } catch (f) {
      if (f.status === 409 && f.daten.projekt && app.meta && app.meta.id === id) {
        nochmal = false;
        offen = false;
        app.projektUebernehmen(f.daten.projekt);
        PMA.ui.toast(f.message, 'fehler');
        status('ok');
      } else {
        offen = true;
        status('fehler');
        PMA.ui.toast(f.message, 'fehler');
      }
    } finally {
      laeuft = false;
      if (nochmal) senden();
    }
  }

  /* Liegt noch etwas Ungespeichertes vor? (beim Verlassen der Seite und vor dem Neuladen) */
  const ungespeichert = () => offen || laeuft || nochmal;

  window.addEventListener('beforeunload', (ev) => {
    if (!ungespeichert()) return;
    clearTimeout(timer);
    senden();
    ev.preventDefault();
    ev.returnValue = '';
  });

  PMA.speicher = {
    ApiFehler,
    liste: (archiv) => anfrage('GET', archiv ? { liste: 1, archiv: 1 } : { liste: 1 }).then((r) => r.projekte || []),
    laden: (id) => anfrage('GET', { id }).then((r) => r.projekt),
    anlegen: (daten) => anfrage('POST', null, { aktion: 'anlegen', daten }).then((r) => r.projekt),
    archivieren: (id, archiviert) => anfrage('POST', null, { aktion: 'archivieren', id, archiviert }),
    loeschen: (id) => anfrage('POST', null, { aktion: 'loeschen', id }),
    vormerken,
    jetzt: () => { clearTimeout(timer); return senden(); },
    ungespeichert,
    status,
  };
})(typeof self !== 'undefined' ? self : this);
