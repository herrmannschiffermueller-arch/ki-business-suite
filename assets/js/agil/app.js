/* Agile Projekte (aus PM-Agile) – Kern: Zustand, Laden und Speichern über die Datenbank, Navigation, Rollenwahl, Ereignisse. */
(function (root) {
  'use strict';
  const PMA = (root.PMA = root.PMA || {});
  const M = PMA.modell;
  const ui = PMA.ui;
  const S = PMA.speicher;
  const { e } = ui;

  const SCHLUESSEL_UI = 'kbs-agil-ui-v1';
  /* Name der Organisation aus dem Seitentitel („… · Organisation“). */
  const ORG = document.title.split(' · ').slice(1).join(' · ');

  PMA.ansichten = PMA.ansichten || {};
  PMA.aktionen = PMA.aktionen || {};

  /* Reihenfolge der Ansichten im Ablauf; im Nexus-Modus kommt die Integration dazu, Kanban hat keine Sprints. */
  const REIHE_SCRUM = [
    ['projekt', 'Projekt', true],
    ['epics', 'Epics', true],
    ['backlog', 'Product Backlog', true],
    ['planning', 'Sprint Planning', true],
    ['board', 'Sprint-Board', true],
    ['review', 'Review & Retro', true],
    ['ueberblick', 'Scrum-Überblick', false],
  ];
  const REIHE_NEXUS = REIHE_SCRUM.slice(0, 5).concat([['nexus', 'Nexus-Integration', true]], REIHE_SCRUM.slice(5));
  const REIHE_KANBAN = [['projekt', 'Projekt', true], ['kanban', 'Kanban-Board', true], ['kanbanUeberblick', 'Kanban-Überblick', false]];
  const reihe = () => (!app.z ? [] : M.istKanban(app.z) ? REIHE_KANBAN : M.istNexus(app.z) ? REIHE_NEXUS : REIHE_SCRUM);
  const heute = () => M.isoDatum(new Date());

  /* Ältere Projekte (vor Nexus und Kanban) um die neuen Felder ergänzen. */
  function normalisiere(z) {
    z.teams = z.teams || [];
    z.abhaengigkeiten = z.abhaengigkeiten || [];
    z.karten = z.karten || [];
    z.projekt.framework = M.FRAMEWORKS[z.projekt.framework] ? z.projekt.framework : 'scrum';
    z.sprints.forEach((s) => { s.integration = s.integration || []; s.teamRetro = s.teamRetro || {}; });
    return z;
  }

  /* Merkt sich je Projekt Rolle und Ansicht sowie die Erklärkästen (nur Bedienkomfort, kein Projektinhalt). */
  function uiLesen() {
    try { return JSON.parse(localStorage.getItem(SCHLUESSEL_UI) || '{}') || {}; } catch (_) { return {}; }
  }
  function uiSchreiben(u) {
    try { localStorage.setItem(SCHLUESSEL_UI, JSON.stringify(u)); } catch (_) { /* Speicher gesperrt */ }
  }

  const app = (PMA.app = {
    z: null,
    meta: null,
    rolle: 'alle',
    ansicht: 'projekte',
    liste: null,
    archiv: false,

    /* ---------- Laden und Speichern ---------- */
    async route() {
      /* „Neues agiles Projekt“ aus der Projektübersicht der Suite: Liste laden und den Anlege-Dialog öffnen. */
      if (location.hash === '#neu') {
        history.replaceState(null, '', location.pathname + location.search);
        setTimeout(() => PMA.aktionen.projektNeuDialog(), 0);
      }
      const m = /^#p=(\d+)/.exec(location.hash);
      if (!m) {
        if (this.meta && S.ungespeichert()) await S.jetzt();
        this.z = null;
        this.meta = null;
        this.ansicht = 'projekte';
        this.zeichne();
        await this.listeLaden();
        return;
      }
      const id = Number(m[1]);
      if (this.meta && this.meta.id === id) return;
      document.getElementById('ansicht').innerHTML = '<p class="py-10 text-center text-leise">Projekt wird geladen …</p>';
      try {
        this.projektUebernehmen(await S.laden(id), true);
      } catch (f) {
        ui.toast(f.message, 'fehler');
        location.hash = '';
      }
    },

    async listeLaden() {
      this.liste = null;
      try {
        this.liste = await S.liste(this.archiv);
      } catch (f) {
        this.liste = [];
        ui.toast(f.message, 'fehler');
      }
      if (!this.z) this.zeichne();
    },

    metaUebernehmen(p) {
      this.meta = { id: p.id, version: p.version, name: p.name, typ: p.typ, archiviert: p.archiviert, geaendert_von: p.geaendert_von, geaendert_am: p.geaendert_am };
    },

    /* Übernimmt einen Projektstand vom Server (nach dem Laden oder bei einem Versionskonflikt). */
    projektUebernehmen(p, neuGeoeffnet) {
      this.metaUebernehmen(p);
      this.z = normalisiere(p.daten);
      if (neuGeoeffnet) {
        const u = uiLesen();
        const r = (u.rollen || {})[p.id];
        this.rolle = r === 'alle' || M.ROLLEN[r] ? r : 'alle';
        const a = (u.ansichten || {})[p.id];
        this.ansicht = reihe().some((x) => x[0] === a) ? a : (M.istKanban(this.z) ? 'kanban' : 'projekt');
        S.status('');
      }
      if (M.tageAktualisieren(this.z, heute())) this.sichern();
      this.zeichne();
    },

    /* Merkt die Änderung zum Speichern vor (entprellt) und hält Rolle und Ansicht fest. */
    sichern() {
      if (!this.z || !this.meta) return;
      const u = uiLesen();
      u.rollen = Object.assign({}, u.rollen, { [this.meta.id]: this.rolle });
      u.ansichten = Object.assign({}, u.ansichten, { [this.meta.id]: this.ansicht });
      uiSchreiben(u);
      S.vormerken();
    },
    uiMerken() {
      if (!this.meta) return;
      const u = uiLesen();
      u.rollen = Object.assign({}, u.rollen, { [this.meta.id]: this.rolle });
      u.ansichten = Object.assign({}, u.ansichten, { [this.meta.id]: this.ansicht });
      uiSchreiben(u);
    },
    oeffnen(id) { location.hash = 'p=' + id; },

    /* Führt eine Änderung am Modell aus, speichert sie und zeichnet neu. */
    tu(fn, okText) {
      const r = fn(this.z);
      if (!r.ok) { ui.toast(r.fehler, 'fehler'); return r; }
      this.sichern();
      this.zeichne();
      if (okText) ui.toast(okText, 'ok');
      return r;
    },
    gehe(name) {
      if (!PMA.ansichten[name]) return;
      this.ansicht = name;
      this.uiMerken();
      this.zeichne();
      document.getElementById('ansicht').focus({ preventScroll: true });
      window.scrollTo({ top: 0 });
    },

    zeichne() {
      const z = this.z;
      const typ = z ? M.FRAMEWORKS[z.projekt.framework] : '';
      document.getElementById('projektname').textContent = z ? `Agiles Projekt · ${typ}${this.meta && this.meta.geaendert_von ? ` · zuletzt geändert von ${this.meta.geaendert_von}` : ''}` : 'Scrum-, Nexus- und Kanban-Projekte deiner Organisation';
      const h1 = document.getElementById('seitentitel');
      if (h1) h1.textContent = z ? z.projekt.name : 'Agile Projekte';
      document.title = `${z ? z.projekt.name : 'Agile Projekte'}${ORG ? ` · ${ORG}` : ''}`;
      if (z) M.tageAktualisieren(z, heute());
      this.zeichneWerkzeuge();
      this.zeichneNavigation();
      const ziel = document.getElementById('ansicht');
      if (!z) { ziel.innerHTML = PMA.ansichten.projekte.render(); return; }
      if (!reihe().some((r) => r[0] === this.ansicht)) this.ansicht = M.istKanban(z) ? 'kanban' : 'projekt';
      ziel.innerHTML = PMA.ansichten[this.ansicht].render();
      if (PMA.ansichten[this.ansicht].nachher) PMA.ansichten[this.ansicht].nachher();
    },

    zeichneWerkzeuge() {
      const z = this.z;
      const kopf = document.getElementById('kopf-werkzeuge');
      if (!z) {
        kopf.innerHTML = `
          <a href="../index.php" class="btn btn-rand">Alle Projekte</a>
          <label class="btn btn-rand cursor-pointer focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-akzent">Projekt importieren
            <input type="file" accept="application/json,.json" class="sr-only" data-aenderung="importieren"></label>
          <button type="button" class="btn btn-primaer" data-aktion="projektNeuDialog">Neues agiles Projekt</button>`;
        return;
      }
      const rollen = [['alle', 'Alle Rechte']].concat(Object.entries(M.ROLLEN));
      kopf.innerHTML = `
        <span id="speicherstatus" class="text-xs" role="status" aria-live="polite"></span>
        <a href="#" class="btn btn-rand">Agile Projekte</a>
        ${M.istKanban(z) ? '' : `<label class="flex items-center gap-2 text-sm text-leise" for="rolle" title="Die Rolle zeigt, wer im Scrum wofür zuständig ist. Sie ist eine Hilfe, kein Zugriffsschutz.">Ich handle als
          <select id="rolle" class="select w-48" data-aenderung="rolleWechseln">
            ${rollen.map(([k, n]) => `<option value="${k}"${k === this.rolle ? ' selected' : ''}>${e(n)}</option>`).join('')}
          </select></label>`}
        <button type="button" class="btn btn-rand" data-aktion="exportieren" title="Projekt als JSON-Datei herunterladen">Sichern</button>`;
    },

    zeichneNavigation() {
      const nav = document.getElementById('navigation');
      const z = this.z;
      nav.hidden = !z;
      if (!z) { nav.innerHTML = ''; return; }
      let nr = 0;
      nav.innerHTML = reihe().map(([k, t, numm]) => {
        if (numm) nr += 1;
        const sp = M.aktiverSprint(z);
        const zusatz = k === 'backlog' ? ` <span class="badge">${M.backlog(z).length}</span>`
          : k === 'board' && sp ? ` <span class="badge badge-wein">Tag ${sp.tag}/${sp.dauer}</span>`
            : k === 'kanban' ? ` <span class="badge">${z.karten.filter((x) => x.phase !== 'fertig').length}</span>` : '';
        return `<button type="button" class="tab" data-aktion="gehe" data-ziel="${k}"${k === this.ansicht ? ' aria-current="page"' : ''}>${numm ? `<span class="tab-nr" aria-hidden="true">${nr}</span>` : ''}${e(t)}${zusatz}</button>`;
      }).join('');
    },

    normalisiere,
  });

  /* ---------- Ereignisse ---------- */
  const hinweisRolle = (recht) => `In der Rolle „${M.ROLLEN[app.rolle]}“ ist das nicht vorgesehen. Zuständig: ${M.wer(recht)}. Oben rechts lässt sich die Rolle wechseln.`;

  document.addEventListener('click', (ev) => {
    const el = ev.target.closest('[data-aktion]');
    if (!el) return;
    const recht = el.dataset.recht;
    if (recht && !M.darf(app.rolle, recht)) { ui.toast(hinweisRolle(recht), 'hinweis'); return; }
    const f = PMA.aktionen[el.dataset.aktion];
    if (f) f(el, ev);
  });
  document.addEventListener('change', (ev) => {
    const el = ev.target.closest('[data-aenderung]');
    const f = el && PMA.aktionen[el.dataset.aenderung];
    if (!f) return;
    if (el.dataset.recht && !M.darf(app.rolle, el.dataset.recht)) {
      ui.toast(hinweisRolle(el.dataset.recht), 'hinweis');
      app.zeichne();
      return;
    }
    f(el, ev);
  });
  document.addEventListener('input', (ev) => {
    const el = ev.target.closest('[data-eingabe]');
    const f = el && PMA.aktionen[el.dataset.eingabe];
    if (f) f(el, ev);
  });
  document.addEventListener('submit', (ev) => {
    const form = ev.target.closest('form[data-formular]');
    if (!form) return;
    ev.preventDefault();
    const recht = form.dataset.recht;
    if (recht && !M.darf(app.rolle, recht)) { ui.toast(hinweisRolle(recht), 'hinweis'); return; }
    const f = PMA.aktionen[form.dataset.formular];
    if (f) f(form, ev);
  });

  /* Neues Projekt aus Formulardaten oder Import in der Datenbank anlegen und öffnen. */
  async function anlegenUndOeffnen(z, text) {
    try {
      const p = await S.anlegen(z);
      ui.toast(text, 'ok');
      app.oeffnen(p.id);
      return p;
    } catch (f) {
      ui.toast(f.message, 'fehler');
      return null;
    }
  }

  Object.assign(PMA.aktionen, {
    gehe: (el) => app.gehe(el.dataset.ziel),
    dialogSchliessen: () => ui.schliesse(),
    rolleWechseln: (el) => { app.rolle = el.value; app.uiMerken(); app.zeichne(); ui.toast(el.value === 'alle' ? 'Alle Aktionen sind freigeschaltet.' : `Du handelst jetzt als ${M.ROLLEN[el.value]}.`); },
    exportieren: () => {
      const blob = new Blob([JSON.stringify(app.z, null, 2)], { type: 'application/json' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `agiles-projekt-${String(app.z.projekt.name).toLowerCase().replace(/[^a-z0-9äöüß]+/g, '-').replace(/^-|-$/g, '') || 'projekt'}-${heute()}.json`;
      a.click();
      setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    },
    importieren: (el) => {
      const datei = el.files[0];
      if (!datei) return;
      const leser = new FileReader();
      leser.onload = () => {
        let z;
        try {
          z = JSON.parse(String(leser.result));
          if (!z || z.version !== 1 || !z.projekt || !Array.isArray(z.stories)) throw new Error('Format');
        } catch (_) { ui.toast('Diese Datei ist kein agiles Projekt (JSON aus „Sichern“).', 'fehler'); return; }
        anlegenUndOeffnen(normalisiere(z), 'Projekt importiert und gespeichert.');
      };
      leser.readAsText(datei);
      el.value = '';
    },
  });

  PMA.anlegenUndOeffnen = anlegenUndOeffnen;

  document.getElementById('dlg').addEventListener('click', (ev) => { if (ev.target.id === 'dlg') ui.schliesse(); });
  window.addEventListener('hashchange', () => app.route());

  /* Kehrt jemand in den Tab zurück, holt die App einen neueren Stand anderer Benutzer (wenn hier nichts offen ist). */
  document.addEventListener('visibilitychange', async () => {
    if (document.visibilityState !== 'visible') return;
    if (!app.meta) { if (!document.getElementById('dlg').open) app.listeLaden(); return; }
    if (S.ungespeichert() || document.getElementById('dlg').open) return;
    try {
      const p = await S.laden(app.meta.id);
      if (p.version > app.meta.version && !S.ungespeichert()) {
        app.projektUebernehmen(p);
        ui.toast(`Aktualisiert: ${p.geaendert_von || 'Jemand'} hat das Projekt inzwischen geändert.`);
      }
    } catch (_) { /* beim nächsten Speichern meldet sich der Fehler */ }
  });

  app.route();
})(typeof self !== 'undefined' ? self : this);
