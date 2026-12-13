/* PM-Agile – Datenmodell und Scrum-Regeln (DOM-frei, mit node --test prüfbar). */
(function (root, fabrik) {
  if (typeof module === 'object' && module.exports) module.exports = fabrik();
  else root.PMA = Object.assign(root.PMA || {}, { modell: fabrik() });
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  const PHASEN = { zu: 'Zu bearbeiten', in: 'In Bearbeitung', test: 'Test & Abnahme', fertig: 'Erledigt' };
  const PHASEN_FOLGE = ['zu', 'in', 'test', 'fertig'];
  const FIBONACCI = [1, 2, 3, 5, 8, 13, 21];
  const ROLLEN = {
    po: 'Product Owner',
    sm: 'Scrum Master',
    dev: 'Entwickler:in',
    stake: 'Stakeholder',
  };
  const EPIC_FARBEN = ['wein', 'blau', 'gruen', 'gelb', 'tinte', 'leise'];

  /* Wer darf was? Der Trainer-Modus ('alle') darf alles. */
  const RECHTE = {
    projektBearbeiten: ['po'],
    teamVerwalten: ['sm'],
    epicVerwalten: ['po'],
    storyVerwalten: ['po'],
    schaetzen: ['dev'],
    sprintVerwalten: ['sm'],
    sprintBacklog: ['dev'],
    sprintZiel: ['po', 'dev', 'sm'],
    aufgabeBewegen: ['dev'],
    dailyEintragen: ['dev'],
    hindernisMelden: ['dev', 'sm'],
    hindernisLoesen: ['sm'],
    storyAbnehmen: ['po'],
    feedback: ['stake', 'po'],
    retro: ['po', 'sm', 'dev'],
    eventAbhaken: ['sm'],
    nexusVerwalten: ['sm'],
    teamZuordnen: ['dev', 'po'],
    abhaengigkeit: ['dev', 'po', 'sm'],
    integration: ['dev', 'sm'],
  };

  function darf(rolle, aktion) {
    if (rolle === 'alle') return true;
    const erlaubt = RECHTE[aktion];
    return !!erlaubt && erlaubt.includes(rolle);
  }

  function wer(aktion) {
    return (RECHTE[aktion] || []).map((r) => ROLLEN[r]).join(' oder ');
  }

  function leererZustand() {
    return {
      version: 1,
      zaehler: 0,
      projekt: null,
      personen: [],
      epics: [],
      teams: [],
      stories: [],
      abhaengigkeiten: [],
      aufgaben: [],
      sprints: [],
      karten: [],
    };
  }

  function neueId(z, praefix) {
    z.zaehler += 1;
    return praefix + z.zaehler;
  }

  function standardTeam(z, nexus) {
    const po = [['Anna Becker', 'po'], ['Markus Weber', 'sm']];
    const stake = [['Dr. Kohl', 'stake']];
    if (!nexus) {
      const dev = [['Lena Hoffmann', 'dev'], ['Tim Krüger', 'dev'], ['Sara Yilmaz', 'dev']];
      z.personen = po.concat(dev, stake).map(([name, rolle]) => ({ id: neueId(z, 'p'), name, rolle }));
      return;
    }
    z.teams = ['Team Alpha', 'Team Beta', 'Team Gamma'].map((name, i) => ({ id: neueId(z, 't'), name, farbe: EPIC_FARBEN[i] }));
    const dev = [['Lena Hoffmann', 0], ['Tim Krüger', 0], ['Sara Yilmaz', 1], ['Jonas Richter', 1], ['Mia Schneider', 2], ['Ole Petersen', 2]];
    z.personen = po.concat(stake).map(([name, rolle]) => ({ id: neueId(z, 'p'), name, rolle }));
    dev.forEach(([name, ti], i) => z.personen.push({ id: neueId(z, 'p'), name, rolle: 'dev', teamId: z.teams[ti].id, nit: i % 2 === 0 }));
  }

  const STANDARD_DOD = [
    'Code ist reviewt und eingecheckt',
    'Akzeptanzkriterien sind erfüllt',
    'Tests laufen fehlerfrei',
    'Der Product Owner hat die Story abgenommen',
  ];

  const FRAMEWORKS = { scrum: 'Scrum Standard', nexus: 'Nexus (skaliertes Scrum)', kanban: 'Kanban' };

  /* Neues Projekt; das Team ist leer (beispielTeam: true legt erfundene Namen an, nur für Tests und Schulungen). */
  function projektAnlegen(eingabe) {
    const z = leererZustand();
    const fw = FRAMEWORKS[eingabe.framework] ? eingabe.framework : 'scrum';
    z.projekt = {
      name: String(eingabe.name || '').trim(),
      vision: String(eingabe.vision || '').trim(),
      ziel: String(eingabe.ziel || '').trim(),
      sprintDauer: [5, 10, 15, 20].includes(Number(eingabe.sprintDauer)) ? Number(eingabe.sprintDauer) : 10,
      dod: STANDARD_DOD.slice(),
      framework: fw,
    };
    if (fw === 'kanban') {
      z.projekt.dod = ['Abnahmekriterien sind erfüllt', 'Ergebnis ist geprüft und dokumentiert'];
      z.projekt.wip = { zu: null, in: 3, test: 2, fertig: null };
    } else if (eingabe.beispielTeam) {
      standardTeam(z, fw === 'nexus');
    } else if (fw === 'nexus') {
      frameworkWechseln(z, 'nexus');
    }
    return z;
  }

  /* ---------- Abfragen ---------- */

  const person = (z, id) => z.personen.find((p) => p.id === id) || null;
  const epic = (z, id) => z.epics.find((e) => e.id === id) || null;
  const story = (z, id) => z.stories.find((s) => s.id === id) || null;
  const sprint = (z, id) => z.sprints.find((s) => s.id === id) || null;
  const aktiverSprint = (z) => z.sprints.find((s) => s.status === 'aktiv') || null;
  const geplanterSprint = (z) => z.sprints.find((s) => s.status === 'geplant') || null;
  const aktuellerSprint = (z) => aktiverSprint(z) || geplanterSprint(z);
  const entwickler = (z, teamId) => z.personen.filter((p) => p.rolle === 'dev' && (!teamId || p.teamId === teamId));
  const istNexus = (z) => !!z.projekt && z.projekt.framework === 'nexus';
  const istKanban = (z) => !!z.projekt && z.projekt.framework === 'kanban';
  const team = (z, id) => (z.teams || []).find((x) => x.id === id) || null;

  const backlog = (z) => z.stories.filter((s) => s.status === 'backlog');
  const sprintStories = (z, sprintId) => z.stories.filter((s) => s.sprintId === sprintId);
  const sprintAufgaben = (z, sprintId) => {
    const ids = new Set(sprintStories(z, sprintId).map((s) => s.id));
    return z.aufgaben.filter((a) => ids.has(a.storyId));
  };
  const punkte = (liste) => liste.reduce((summe, s) => summe + (s.punkte || 0), 0);

  /* Definition of Ready: Wann ist eine Story reif für die Sprintplanung? */
  function storyBereit(s, nexus) {
    const fehlt = [];
    if (!s.titel || !s.titel.trim()) fehlt.push('Titel');
    if (!s.akzeptanz || s.akzeptanz.length === 0) fehlt.push('Akzeptanzkriterien');
    if (!s.punkte) fehlt.push('Schätzung');
    else if (s.punkte > 13) fehlt.push('Story ist zu groß (über 13 Punkte), bitte teilen');
    if (nexus && !s.teamId) fehlt.push('Team (Cross-Team Refinement)');
    return { bereit: fehlt.length === 0, fehlt };
  }

  function storyFortschritt(z, storyId) {
    const liste = z.aufgaben.filter((a) => a.storyId === storyId);
    return { gesamt: liste.length, fertig: liste.filter((a) => a.phase === 'fertig').length };
  }

  function storyAbnehmbar(z, s) {
    const f = storyFortschritt(z, s.id);
    return s.status === 'sprint' && f.gesamt > 0 && f.fertig === f.gesamt;
  }

  function velocityDurchschnitt(z) {
    const fertig = z.sprints.filter((s) => s.status === 'abgeschlossen' && typeof s.velocity === 'number');
    if (fertig.length === 0) return null;
    return Math.round((fertig.reduce((a, s) => a + s.velocity, 0) / fertig.length) * 10) / 10;
  }

  /* Zeitrahmen der Events nach Scrum Guide (Obergrenzen, skaliert auf die Sprintlänge). */
  function zeitrahmen(sprintDauerTage) {
    const wochen = sprintDauerTage / 5;
    const fmt = (min) => (min % 60 === 0 ? `${min / 60} Std.` : `${min} Min.`);
    return {
      planning: fmt(Math.round(120 * wochen)),
      daily: '15 Min.',
      review: fmt(Math.round(60 * wochen)),
      retro: fmt(Math.round(45 * wochen)),
    };
  }

  /* Arbeitstag n (0 = Sprintstart) als Datum; Wochenenden werden übersprungen. */
  function arbeitstag(startIso, n) {
    const d = new Date(startIso + 'T12:00:00');
    let rest = n;
    while (rest > 0) {
      d.setDate(d.getDate() + 1);
      const wt = d.getDay();
      if (wt !== 0 && wt !== 6) rest -= 1;
    }
    return d;
  }

  /* Datum als JJJJ-MM-TT in Ortszeit (toISOString wäre UTC und kippt nachts auf den Vortag). */
  function isoDatum(d) {
    const x = new Date(d);
    return `${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}`;
  }

  /* Wie viele Arbeitstage (Mo–Fr) sind seit dem Start vergangen? Start selbst = Tag 0; vor dem Start 0. */
  function arbeitstageSeit(startIso, heuteIso) {
    const d = new Date(startIso + 'T12:00:00');
    const ende = new Date(heuteIso + 'T12:00:00');
    let n = 0;
    while (d < ende) {
      d.setDate(d.getDate() + 1);
      const wt = d.getDay();
      if (wt !== 0 && wt !== 6) n += 1;
    }
    return n;
  }

  /* Der Sprinttag ergibt sich aus dem Kalender: Arbeitstage seit Sprintstart, höchstens die Sprintlänge. */
  function tageAktualisieren(z, heuteIso) {
    const sp = aktiverSprint(z);
    if (!sp) return false;
    const tag = Math.min(sp.dauer, arbeitstageSeit(sp.start, heuteIso));
    if (tag === sp.tag) return false;
    sp.tag = tag;
    return true;
  }

  function naechsterMontag(heute) {
    const d = new Date(heute);
    d.setHours(12, 0, 0, 0);
    do d.setDate(d.getDate() + 1);
    while (d.getDay() !== 1);
    return d.toISOString().slice(0, 10);
  }

  function burndown(z, sp) {
    const gesamt = sp.zusage != null ? sp.zusage : punkte(sprintStories(z, sp.id));
    const stories = sprintStories(z, sp.id).filter((s) => s.status === 'fertig');
    const ideal = [];
    const ist = [];
    for (let t = 0; t <= sp.dauer; t++) {
      ideal.push(Math.round(gesamt * (1 - t / sp.dauer) * 10) / 10);
      if (t <= sp.tag) {
        const erledigt = punkte(stories.filter((s) => s.fertigTag != null && s.fertigTag <= t));
        ist.push(gesamt - erledigt);
      }
    }
    return { gesamt, dauer: sp.dauer, ideal, ist };
  }

  /* ---------- Änderungen (mutieren den übergebenen Zustand und liefern { ok, fehler }) ---------- */

  const ok = () => ({ ok: true });
  const fehler = (text) => ({ ok: false, fehler: text });

  function epicSpeichern(z, daten) {
    const titel = String(daten.titel || '').trim();
    if (!titel) return fehler('Bitte einen Titel für das Epic eingeben.');
    let e = daten.id ? epic(z, daten.id) : null;
    if (!e) {
      e = { id: neueId(z, 'e'), farbe: EPIC_FARBEN[z.epics.length % EPIC_FARBEN.length] };
      z.epics.push(e);
    }
    e.titel = titel;
    e.beschreibung = String(daten.beschreibung || '').trim();
    if (daten.farbe && EPIC_FARBEN.includes(daten.farbe)) e.farbe = daten.farbe;
    return { ok: true, id: e.id };
  }

  function epicLoeschen(z, id) {
    if (z.stories.some((s) => s.epicId === id)) return fehler('Zu diesem Epic gehören noch Stories. Zuerst die Stories löschen oder einem anderen Epic zuordnen.');
    z.epics = z.epics.filter((e) => e.id !== id);
    return ok();
  }

  function storySpeichern(z, daten) {
    const titel = String(daten.titel || '').trim();
    if (!titel) return fehler('Bitte einen Titel für die Story eingeben.');
    let s = daten.id ? story(z, daten.id) : null;
    if (!s) {
      s = { id: neueId(z, 's'), status: 'backlog', sprintId: null, fertigTag: null, punkte: null, uebertragen: 0 };
      z.stories.push(s);
    }
    s.epicId = daten.epicId && epic(z, daten.epicId) ? daten.epicId : null;
    s.titel = titel;
    s.alsEin = String(daten.alsEin || '').trim();
    s.moechte = String(daten.moechte || '').trim();
    s.damit = String(daten.damit || '').trim();
    s.akzeptanz = (daten.akzeptanz || []).map((t) => String(t).trim()).filter(Boolean);
    if (daten.punkte !== undefined) s.punkte = FIBONACCI.includes(Number(daten.punkte)) ? Number(daten.punkte) : null;
    return { ok: true, id: s.id };
  }

  function storyLoeschen(z, id) {
    const s = story(z, id);
    if (!s) return fehler('Story nicht gefunden.');
    if (s.status !== 'backlog') return fehler('Nur Stories im Product Backlog können gelöscht werden.');
    z.stories = z.stories.filter((x) => x.id !== id);
    return ok();
  }

  /* Reihenfolge im Product Backlog: Position im Array der Backlog-Stories verschieben. */
  function storyVerschieben(z, id, richtung) {
    const liste = backlog(z);
    const i = liste.findIndex((s) => s.id === id);
    if (i < 0) return fehler('Story liegt nicht im Product Backlog.');
    let ziel = i;
    if (richtung === 'hoch') ziel = i - 1;
    else if (richtung === 'runter') ziel = i + 1;
    else if (richtung === 'anfang') ziel = 0;
    else if (richtung === 'ende') ziel = liste.length - 1;
    if (ziel < 0 || ziel >= liste.length || ziel === i) return ok();
    const plaetze = z.stories.map((s, pos) => (s.status === 'backlog' ? pos : -1)).filter((pos) => pos >= 0);
    const neu = liste.slice();
    const [verschoben] = neu.splice(i, 1);
    neu.splice(ziel, 0, verschoben);
    plaetze.forEach((pos, k) => { z.stories[pos] = neu[k]; });
    return ok();
  }

  function sprintAnlegen(z, daten) {
    if (geplanterSprint(z) || aktiverSprint(z)) return fehler('Es gibt bereits einen offenen Sprint. Erst diesen abschließen.');
    const nr = z.sprints.length + 1;
    const sp = {
      id: neueId(z, 'sp'),
      nr,
      ziel: String((daten && daten.ziel) || '').trim(),
      dauer: z.projekt.sprintDauer,
      start: (daten && daten.start) || isoDatum(new Date()),
      status: 'geplant',
      tag: 0,
      zusage: null,
      velocity: null,
      daily: {},
      hindernisse: [],
      events: { refinement: false, planning: false, review: false, retro: false },
      review: { feedback: [] },
      retro: { gut: [], besser: [], massnahmen: [] },
      teamRetro: {},
      integration: [],
    };
    z.sprints.push(sp);
    return { ok: true, id: sp.id };
  }

  function inSprintUebernehmen(z, storyId, sprintId) {
    const s = story(z, storyId);
    const sp = sprint(z, sprintId);
    if (!s || !sp) return fehler('Story oder Sprint nicht gefunden.');
    if (sp.status !== 'geplant') return fehler('In einen laufenden oder beendeten Sprint kann nichts übernommen werden.');
    if (s.status !== 'backlog') return fehler('Die Story liegt nicht im Product Backlog.');
    const b = storyBereit(s, istNexus(z));
    if (!b.bereit) return fehler(`Die Story ist noch nicht bereit für den Sprint: ${b.fehlt.join(', ')}. Das klärt das Team im Backlog Refinement.`);
    s.status = 'sprint';
    s.sprintId = sprintId;
    return ok();
  }

  function ausSprintZuruecklegen(z, storyId) {
    const s = story(z, storyId);
    if (!s) return fehler('Story nicht gefunden.');
    const sp = sprint(z, s.sprintId);
    if (!sp || sp.status !== 'geplant') return fehler('Nur im geplanten Sprint können Stories zurückgelegt werden.');
    z.aufgaben = z.aufgaben.filter((a) => a.storyId !== storyId);
    s.status = 'backlog';
    s.sprintId = null;
    return ok();
  }

  function aufgabeSpeichern(z, daten) {
    const titel = String(daten.titel || '').trim().slice(0, 120);
    if (!titel) return fehler('Bitte einen Titel für die Aufgabe eingeben.');
    const faellig = daten.faellig === undefined ? undefined : datumOderLeer(daten.faellig);
    if (faellig === null) return fehler('Ungültiges Fälligkeitsdatum.');
    const s = story(z, daten.storyId);
    if (!s || s.status !== 'sprint') return fehler('Aufgaben gibt es nur zu Stories im Sprint.');
    let a = daten.id ? z.aufgaben.find((x) => x.id === daten.id) : null;
    if (!a) {
      a = { id: neueId(z, 'a'), storyId: s.id, phase: 'zu' };
      z.aufgaben.push(a);
    }
    a.titel = titel;
    a.personId = daten.personId && person(z, daten.personId) ? daten.personId : null;
    const h = Number(daten.stunden);
    a.stunden = Number.isFinite(h) && h > 0 ? Math.min(h, 99) : null;
    if (daten.beschreibung !== undefined) a.beschreibung = String(daten.beschreibung || '').trim().slice(0, 2000);
    if (daten.prioritaet !== undefined) a.prioritaet = PRIORITAETEN.includes(daten.prioritaet) ? daten.prioritaet : 'mittel';
    if (faellig !== undefined) a.faellig = faellig;
    if (daten.checkliste !== undefined) a.checkliste = checklisteBereinigen(daten.checkliste);
    return { ok: true, id: a.id };
  }

  function aufgabeLoeschen(z, id) {
    z.aufgaben = z.aufgaben.filter((a) => a.id !== id);
    return ok();
  }

  function aufgabeVerschieben(z, id, phase) {
    const a = z.aufgaben.find((x) => x.id === id);
    if (!a) return fehler('Aufgabe nicht gefunden.');
    if (!PHASEN[phase]) return fehler('Unbekannte Phase.');
    const s = story(z, a.storyId);
    if (!s || s.status === 'fertig') return fehler('Die Story ist bereits abgenommen. Die Aufgaben sind eingefroren.');
    if (!aktiverSprint(z) || aktiverSprint(z).id !== s.sprintId) return fehler('Aufgaben lassen sich nur im laufenden Sprint verschieben. Erst den Sprint starten.');
    a.phase = phase;
    return ok();
  }

  /* heuteIso: Ein Startdatum in der Vergangenheit wird auf heute gesetzt; ein späteres bleibt (bis dahin Tag 0). */
  function sprintStarten(z, id, heuteIso) {
    const sp = sprint(z, id);
    if (!sp || sp.status !== 'geplant') return fehler('Der Sprint ist nicht im Status „geplant“.');
    if (aktiverSprint(z)) return fehler('Es läuft bereits ein Sprint.');
    if (!sp.ziel) return fehler('Ohne Sprintziel startet kein Sprint. Bitte das Sprintziel eintragen.');
    const stories = sprintStories(z, id);
    if (stories.length === 0) return fehler('Das Sprint Backlog ist leer. Bitte mindestens eine Story übernehmen.');
    const ohne = stories.filter((s) => storyFortschritt(z, s.id).gesamt === 0);
    if (ohne.length) return fehler(`Zu diesen Stories fehlen Aufgaben: ${ohne.map((s) => s.titel).join(', ')}.`);
    if (istNexus(z)) {
      const lose = [];
      stories.forEach((s) => offeneVoraussetzungen(z, s.id).forEach((v) => { if (v.sprintId !== id) lose.push(`„${s.titel}“ braucht „${v.titel}“`); }));
      if (lose.length) return fehler(`Offene Abhängigkeiten: ${lose.join('; ')}. Die Voraussetzung muss im selben Sprint liegen oder schon fertig sein.`);
    }
    sp.status = 'aktiv';
    const heute = heuteIso || isoDatum(new Date());
    if (!sp.start || sp.start < heute) sp.start = heute;
    sp.tag = 0;
    sp.zusage = punkte(stories);
    sp.events.planning = true;
    return ok();
  }

  function abnehmen(z, storyId) {
    const s = story(z, storyId);
    const sp = s && aktiverSprint(z);
    if (!s || !sp || s.sprintId !== sp.id) return fehler('Die Story gehört nicht zum laufenden Sprint.');
    if (!storyAbnehmbar(z, s)) return fehler('Abnehmen geht erst, wenn alle Aufgaben der Story erledigt sind.');
    const offen = offeneVoraussetzungen(z, s.id);
    if (istNexus(z) && offen.length) return fehler(`Die Voraussetzung „${offen[0].titel}“ ist noch nicht abgenommen. Erst dann lässt sich diese Story integrieren.`);
    s.status = 'fertig';
    s.fertigTag = sp.tag;
    return ok();
  }

  function abnahmeZuruecknehmen(z, storyId) {
    const s = story(z, storyId);
    const sp = s && aktiverSprint(z);
    if (!s || s.status !== 'fertig' || !sp || s.sprintId !== sp.id) return fehler('Die Abnahme lässt sich nur im laufenden Sprint zurücknehmen.');
    s.status = 'sprint';
    s.fertigTag = null;
    return ok();
  }

  function sprintAbschliessen(z) {
    const sp = aktiverSprint(z);
    if (!sp) return fehler('Es läuft kein Sprint.');
    const stories = sprintStories(z, sp.id);
    sp.velocity = punkte(stories.filter((s) => s.status === 'fertig'));
    sp.teamVelocity = {};
    stories.filter((s) => s.status === 'fertig' && s.teamId).forEach((s) => { sp.teamVelocity[s.teamId] = (sp.teamVelocity[s.teamId] || 0) + (s.punkte || 0); });
    const offen = stories.filter((s) => s.status !== 'fertig');
    const offenIds = new Set(offen.map((s) => s.id));
    z.aufgaben = z.aufgaben.filter((a) => !offenIds.has(a.storyId));
    // Unfertige Stories wandern an den Anfang des Product Backlogs zurück.
    z.stories = z.stories.filter((s) => !offenIds.has(s.id));
    const zurueck = offen.map((s) => ({ ...s, status: 'backlog', sprintId: null, fertigTag: null, uebertragen: (s.uebertragen || 0) + 1 }));
    z.stories.unshift(...zurueck);
    sp.status = 'abgeschlossen';
    sp.nichtErledigt = offen.map((s) => s.titel);
    return { ok: true, velocity: sp.velocity, offen: offen.length };
  }

  /* Hindernisse (Impediments) gehören zum Sprint und stehen im Daily Scrum auf der Tagesordnung. */
  function hindernisMelden(z, sprintId, text, personId) {
    const sp = sprint(z, sprintId);
    const t = String(text || '').trim();
    if (!sp) return fehler('Sprint nicht gefunden.');
    if (!t) return fehler('Bitte das Hindernis beschreiben.');
    sp.hindernisse.push({ id: neueId(z, 'h'), text: t, personId: personId || null, tag: sp.tag, geloest: false });
    return ok();
  }

  function dailyEintrag(z, sprintId, tag, personId, feld, wert) {
    const sp = sprint(z, sprintId);
    if (!sp) return fehler('Sprint nicht gefunden.');
    if (!['gestern', 'heute', 'hindernis'].includes(feld)) return fehler('Unbekanntes Feld.');
    sp.daily[tag] = sp.daily[tag] || {};
    sp.daily[tag][personId] = sp.daily[tag][personId] || { gestern: '', heute: '', hindernis: '' };
    sp.daily[tag][personId][feld] = String(wert || '');
    return ok();
  }

  function feedbackErfassen(z, sprintId, von, text) {
    const sp = sprint(z, sprintId);
    const t = String(text || '').trim();
    if (!sp) return fehler('Sprint nicht gefunden.');
    if (!t) return fehler('Bitte das Feedback beschreiben.');
    sp.review.feedback.push({ id: neueId(z, 'f'), von: von || null, text: t, uebernommen: false });
    return ok();
  }

  /* Feedback aus dem Sprint Review wird zu einer neuen Story im Product Backlog. */
  function feedbackAlsStory(z, sprintId, feedbackId) {
    const sp = sprint(z, sprintId);
    const f = sp && sp.review.feedback.find((x) => x.id === feedbackId);
    if (!f) return fehler('Feedback nicht gefunden.');
    if (f.uebernommen) return fehler('Dieses Feedback ist bereits im Product Backlog.');
    storySpeichern(z, { titel: f.text.length > 80 ? f.text.slice(0, 77) + '…' : f.text, alsEin: '', moechte: f.text, damit: '', akzeptanz: [] });
    f.uebernommen = true;
    return ok();
  }

  function retroNotiz(z, sprintId, spalte, text, teamId) {
    const sp = sprint(z, sprintId);
    const t = String(text || '').trim();
    if (!sp) return fehler('Sprint nicht gefunden.');
    if (!['gut', 'besser', 'massnahmen'].includes(spalte)) return fehler('Unbekannte Spalte.');
    if (!t) return fehler('Bitte einen Text eingeben.');
    const eintrag = { id: neueId(z, 'r'), text: t };
    if (spalte === 'massnahmen') Object.assign(eintrag, { personId: null, erledigt: false });
    retroSpeicher(sp, teamId)[spalte].push(eintrag);
    return ok();
  }

  /* ---------- Nexus: Teams, Abhängigkeiten, Integration ---------- */

  /* Retro-Notizen der Nexus-Ebene liegen in sp.retro, die der einzelnen Teams in sp.teamRetro[teamId]. */
  function retroSpeicher(sp, teamId) {
    if (!teamId) return sp.retro;
    sp.teamRetro = sp.teamRetro || {};
    sp.teamRetro[teamId] = sp.teamRetro[teamId] || { gut: [], besser: [], massnahmen: [] };
    return sp.teamRetro[teamId];
  }

  function teamSpeichern(z, daten) {
    const name = String(daten.name || '').trim();
    if (!name) return fehler('Bitte einen Teamnamen eingeben.');
    let t = daten.id ? team(z, daten.id) : null;
    if (!t) {
      if (z.teams.length >= 9) return fehler('Nexus ist für höchstens 9 Scrum Teams gedacht. Mehr Teams brauchen mehrere Nexus.');
      t = { id: neueId(z, 't'), farbe: EPIC_FARBEN[z.teams.length % EPIC_FARBEN.length] };
      z.teams.push(t);
    }
    t.name = name;
    return { ok: true, id: t.id };
  }

  function teamLoeschen(z, id) {
    if (z.personen.some((p) => p.teamId === id)) return fehler('Zu diesem Team gehören noch Personen. Ordne sie zuerst einem anderen Team zu.');
    if (z.stories.some((s) => s.teamId === id && s.status !== 'fertig')) return fehler('Diesem Team sind noch Stories zugeordnet.');
    z.teams = z.teams.filter((t) => t.id !== id);
    return ok();
  }

  function storyTeamSetzen(z, storyId, teamId) {
    const s = story(z, storyId);
    if (!s) return fehler('Story nicht gefunden.');
    if (s.status === 'fertig') return fehler('Die Story ist bereits fertig.');
    if (teamId && !team(z, teamId)) return fehler('Team nicht gefunden.');
    s.teamId = teamId || null;
    return ok();
  }

  /* Eine Abhängigkeit heißt: Story „von“ braucht Story „auf“ als Voraussetzung. */
  function erreichbar(z, start, ziel, besucht) {
    if (start === ziel) return true;
    besucht = besucht || new Set();
    if (besucht.has(start)) return false;
    besucht.add(start);
    return z.abhaengigkeiten.filter((a) => a.von === start).some((a) => erreichbar(z, a.auf, ziel, besucht));
  }

  function abhaengigkeitSetzen(z, von, auf) {
    if (!story(z, von) || !story(z, auf)) return fehler('Story nicht gefunden.');
    if (von === auf) return fehler('Eine Story kann nicht von sich selbst abhängen.');
    if (z.abhaengigkeiten.some((a) => a.von === von && a.auf === auf)) return fehler('Diese Abhängigkeit gibt es schon.');
    if (erreichbar(z, auf, von)) return fehler('Das ergäbe einen Kreis: Die andere Story hängt schon (indirekt) von dieser ab.');
    z.abhaengigkeiten.push({ id: neueId(z, 'd'), von, auf });
    return ok();
  }

  function abhaengigkeitLoeschen(z, id) {
    z.abhaengigkeiten = z.abhaengigkeiten.filter((a) => a.id !== id);
    return ok();
  }

  /* Voraussetzungen einer Story, die noch nicht fertig sind. */
  function offeneVoraussetzungen(z, storyId) {
    return z.abhaengigkeiten.filter((a) => a.von === storyId).map((a) => story(z, a.auf)).filter((s) => s && s.status !== 'fertig');
  }
  const teamUebergreifend = (z, a) => {
    const v = story(z, a.von);
    const w = story(z, a.auf);
    return !!(v && w && v.teamId && w.teamId && v.teamId !== w.teamId);
  };

  function integrationErfassen(z, sprintId, erfolg, text) {
    const sp = sprint(z, sprintId);
    if (!sp || sp.status !== 'aktiv') return fehler('Integrieren lässt sich nur im laufenden Sprint.');
    sp.integration.push({ id: neueId(z, 'i'), tag: sp.tag, ok: !!erfolg, text: String(text || '').trim() });
    return ok();
  }

  /* Das integrierte Inkrement steht, wenn alle Stories fertig sind und die letzte Integration gelang. */
  function integriertesInkrement(z, sp) {
    const stories = sprintStories(z, sp.id);
    const letzte = (sp.integration || [])[(sp.integration || []).length - 1];
    return stories.length > 0 && stories.every((s) => s.status === 'fertig') && !!letzte && letzte.ok;
  }

  function teamFortschritt(z, sp, teamId) {
    const stories = sprintStories(z, sp.id).filter((s) => s.teamId === teamId);
    return { stories: stories.length, punkte: punkte(stories), fertig: punkte(stories.filter((s) => s.status === 'fertig')) };
  }

  function teamVelocityDurchschnitt(z, teamId) {
    const werte = z.sprints.filter((s) => s.status === 'abgeschlossen' && s.teamVelocity && typeof s.teamVelocity[teamId] === 'number').map((s) => s.teamVelocity[teamId]);
    return werte.length ? Math.round((werte.reduce((a, b) => a + b, 0) / werte.length) * 10) / 10 : null;
  }

  /* Wechsel des Frameworks: Beim Wechsel zu Nexus entstehen drei Teams, die Entwickler:innen werden verteilt. */
  function frameworkWechseln(z, fw) {
    if (istKanban(z)) return fehler('Ein Kanban-Projekt bleibt ein Kanban-Projekt.');
    const neu = fw === 'nexus' ? 'nexus' : 'scrum';
    z.projekt.framework = neu;
    if (neu === 'nexus' && z.teams.length === 0) {
      z.teams = ['Team Alpha', 'Team Beta', 'Team Gamma'].map((name, i) => ({ id: neueId(z, 't'), name, farbe: EPIC_FARBEN[i] }));
    }
    if (neu === 'nexus') {
      entwickler(z).forEach((p, i) => { if (!p.teamId || !team(z, p.teamId)) p.teamId = z.teams[i % z.teams.length].id; });
      z.teams.forEach((t) => { const m = entwickler(z, t.id); if (m.length && !m.some((p) => p.nit)) m[0].nit = true; });
    }
    return ok();
  }

  /* ---------- Kanban: Karten ohne Sprints (Felder wie im Kanban-Board aus Ki-Tools) ---------- */

  const ARTEN = ['Aufgabe', 'Projekt', 'Fehler'];
  const PRIORITAETEN = ['niedrig', 'mittel', 'hoch', 'kritisch'];

  /* Liefert JJJJ-MM-TT, '' für leer oder null für ein ungültiges Datum. */
  function datumOderLeer(w) {
    const t = String(w == null ? '' : w).trim();
    if (!t) return '';
    if (!/^\d{4}-\d{2}-\d{2}$/.test(t)) return null;
    const d = new Date(t + 'T12:00:00');
    return Number.isNaN(d.getTime()) || isoDatum(d) !== t ? null : t;
  }

  function checklisteBereinigen(liste) {
    return (Array.isArray(liste) ? liste : [])
      .filter((p) => p && typeof p === 'object')
      .map((p) => ({ text: String(p.text || '').trim().slice(0, 160), erledigt: !!p.erledigt }))
      .filter((p) => p.text)
      .slice(0, 30);
  }

  function labelsBereinigen(roh) {
    const liste = Array.isArray(roh) ? roh : String(roh || '').split(',');
    const neu = [];
    liste.forEach((l) => { const t = String(l).trim().slice(0, 24); if (t && !neu.includes(t)) neu.push(t); });
    return neu.slice(0, 8);
  }

  const karte = (z, id) => (z.karten || []).find((k) => k.id === id) || null;

  function karteSpeichern(z, daten) {
    const fehlt = [];
    const titel = String(daten.titel || '').trim().slice(0, 120);
    if (!titel) fehlt.push('Bitte einen Titel eingeben.');
    const art = daten.art || 'Aufgabe';
    if (!ARTEN.includes(art)) fehlt.push('Unbekannte Art.');
    const prio = daten.prioritaet || 'mittel';
    if (!PRIORITAETEN.includes(prio)) fehlt.push('Unbekannte Priorität.');
    const vorher = daten.id ? karte(z, daten.id) : null;
    const phase = daten.phase || (vorher ? vorher.phase : 'zu');
    if (!PHASEN[phase]) fehlt.push('Unbekannte Phase.');
    const start = datumOderLeer(daten.start);
    const faellig = datumOderLeer(daten.faellig);
    if (start === null) fehlt.push('Ungültiges Startdatum.');
    if (faellig === null) fehlt.push('Ungültiges Fälligkeitsdatum.');
    if (start && faellig && faellig < start) fehlt.push('Die Fälligkeit liegt vor dem Start.');
    const aufwandRoh = String(daten.aufwand == null ? '' : daten.aufwand).trim().replace(',', '.');
    let aufwand = null;
    if (aufwandRoh) {
      const n = Number(aufwandRoh);
      if (!Number.isFinite(n) || n < 0 || n > 10000) fehlt.push('Der Aufwand muss eine Zahl zwischen 0 und 10000 sein.');
      else aufwand = Math.round(n * 10) / 10;
    }
    if (fehlt.length) return fehler(fehlt.join(' '));
    let k = vorher;
    if (!k) {
      k = { id: neueId(z, 'k'), erstellt: isoDatum(new Date()) };
      z.karten = z.karten || [];
      z.karten.push(k);
    } else if (k.phase !== phase) {
      // In einer neuen Phase ans Ende stellen.
      z.karten = z.karten.filter((x) => x.id !== k.id);
      z.karten.push(k);
    }
    Object.assign(k, {
      titel,
      beschreibung: String(daten.beschreibung || '').trim().slice(0, 2000),
      art,
      prioritaet: prio,
      personId: daten.personId && person(z, daten.personId) ? daten.personId : null,
      auftraggeber: String(daten.auftraggeber || '').trim().slice(0, 60),
      start,
      faellig,
      aufwand,
      fortschritt: phase === 'fertig' ? 100 : Math.max(0, Math.min(100, Math.round(Number(daten.fortschritt) || 0))),
      labels: labelsBereinigen(daten.labels),
      checkliste: checklisteBereinigen(daten.checkliste),
      abnahme: String(daten.abnahme || '').trim().slice(0, 2000),
      phase,
    });
    return { ok: true, id: k.id };
  }

  /* Karte in eine Phase an Position index (innerhalb der Phase) verschieben; ohne index ans Ende. */
  function karteVerschieben(z, id, phase, index) {
    const k = karte(z, id);
    if (!k) return fehler('Karte nicht gefunden.');
    if (!PHASEN[phase]) return fehler('Unbekannte Phase.');
    const rest = z.karten.filter((x) => x.id !== id);
    const inPhase = rest.filter((x) => x.phase === phase);
    k.phase = phase;
    if (phase === 'fertig') k.fortschritt = 100;
    const pos = index == null ? inPhase.length : Math.max(0, Math.min(inPhase.length, Number(index)));
    if (pos < inPhase.length) rest.splice(rest.indexOf(inPhase[pos]), 0, k);
    else if (inPhase.length) rest.splice(rest.indexOf(inPhase[inPhase.length - 1]) + 1, 0, k);
    else rest.push(k);
    z.karten = rest;
    return ok();
  }

  function karteLoeschen(z, id) {
    if (!karte(z, id)) return fehler('Karte nicht gefunden.');
    z.karten = z.karten.filter((k) => k.id !== id);
    return ok();
  }

  /* Hakt einen Checklistenpunkt einer Kanban-Karte oder Sprint-Aufgabe ab bzw. wieder auf. */
  function checklistePunkt(z, id, index) {
    const k = karte(z, id) || z.aufgaben.find((a) => a.id === id);
    const p = k && k.checkliste && k.checkliste[index];
    if (!p) return fehler('Checklistenpunkt nicht gefunden.');
    p.erledigt = !p.erledigt;
    return ok();
  }

  /* Suche (Titel, Beschreibung, Labels) und Filter nach Priorität, Person und Label. */
  function kanbanFilter(z, f) {
    const q = String((f && f.suche) || '').trim().toLowerCase();
    return (z.karten || []).filter((k) => (!f || !f.prioritaet || k.prioritaet === f.prioritaet)
      && (!f || !f.personId || k.personId === f.personId)
      && (!f || !f.label || (k.labels || []).includes(f.label))
      && (!q || [k.titel, k.beschreibung, (k.labels || []).join(' ')].join(' ').toLowerCase().includes(q)));
  }

  /* WIP-Limit (Work in Progress) je Phase: Überschreitung wird angezeigt, nicht verhindert. */
  function wipStatus(z, phase) {
    const limit = z.projekt && z.projekt.wip ? z.projekt.wip[phase] : null;
    const anzahl = (z.karten || []).filter((k) => k.phase === phase).length;
    return { anzahl, limit: limit || null, ueber: !!limit && anzahl > limit };
  }

  function wipSetzen(z, werte) {
    z.projekt.wip = z.projekt.wip || {};
    PHASEN_FOLGE.forEach((ph) => {
      const n = Number(werte[ph]);
      z.projekt.wip[ph] = Number.isInteger(n) && n > 0 && n <= 99 ? n : null;
    });
    return ok();
  }

  const ueberfaellig = (datum, heuteIso) => !!datum && datum < (heuteIso || isoDatum(new Date()));

  return {
    FRAMEWORKS, ARTEN, PRIORITAETEN, istKanban, isoDatum, arbeitstageSeit, tageAktualisieren,
    karte, karteSpeichern, karteVerschieben, karteLoeschen, checklistePunkt, kanbanFilter, wipStatus, wipSetzen, ueberfaellig, datumOderLeer,
    PHASEN, PHASEN_FOLGE, FIBONACCI, ROLLEN, EPIC_FARBEN, RECHTE, STANDARD_DOD,
    darf, wer, leererZustand, neueId, projektAnlegen, standardTeam,
    person, epic, story, sprint, aktiverSprint, geplanterSprint, aktuellerSprint, entwickler,
    backlog, sprintStories, sprintAufgaben, punkte, storyBereit, storyFortschritt, storyAbnehmbar,
    velocityDurchschnitt, zeitrahmen, arbeitstag, naechsterMontag, burndown,
    epicSpeichern, epicLoeschen, storySpeichern, storyLoeschen, storyVerschieben,
    sprintAnlegen, inSprintUebernehmen, ausSprintZuruecklegen,
    aufgabeSpeichern, aufgabeLoeschen, aufgabeVerschieben,
    sprintStarten, abnehmen, abnahmeZuruecknehmen, sprintAbschliessen,
    hindernisMelden, dailyEintrag, feedbackErfassen, feedbackAlsStory, retroNotiz,
    istNexus, team, retroSpeicher, teamSpeichern, teamLoeschen, storyTeamSetzen, abhaengigkeitSetzen, abhaengigkeitLoeschen,
    offeneVoraussetzungen, teamUebergreifend, integrationErfassen, integriertesInkrement, teamFortschritt, teamVelocityDurchschnitt, frameworkWechseln,
  };
});
