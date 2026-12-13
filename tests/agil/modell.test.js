const test = require('node:test');
const assert = require('node:assert/strict');
const M = require('../../assets/js/agil/modell.js');
const { beispielProjekt } = require('./beispiel.js');

function projekt() {
  return M.projektAnlegen({ name: 'Test', vision: 'V', ziel: 'Z', sprintDauer: 10, beispielTeam: true });
}

function bereiteStory(z, titel, punkte = 5) {
  return M.storySpeichern(z, { titel, akzeptanz: ['Kriterium'], punkte }).id;
}

test('Rechte: Product Owner pflegt das Backlog, Entwickler schätzen', () => {
  assert.equal(M.darf('po', 'storyVerwalten'), true);
  assert.equal(M.darf('dev', 'storyVerwalten'), false);
  assert.equal(M.darf('dev', 'schaetzen'), true);
  assert.equal(M.darf('stake', 'schaetzen'), false);
  assert.equal(M.darf('alle', 'sprintVerwalten'), true);
});

test('Projekt mit Standardteam und Definition of Done', () => {
  const z = projekt();
  assert.equal(z.personen.filter((p) => p.rolle === 'dev').length, 3);
  assert.ok(z.projekt.dod.length >= 3);
});

test('Story ist nur mit Kriterien und Schätzung bereit', () => {
  const z = projekt();
  const id = M.storySpeichern(z, { titel: 'A' }).id;
  assert.deepEqual(M.storyBereit(M.story(z, id)).fehlt, ['Akzeptanzkriterien', 'Schätzung']);
  M.storySpeichern(z, { id, titel: 'A', akzeptanz: ['x'], punkte: 21 });
  assert.equal(M.storyBereit(M.story(z, id)).bereit, false);
  M.storySpeichern(z, { id, titel: 'A', akzeptanz: ['x'], punkte: 8 });
  assert.equal(M.storyBereit(M.story(z, id)).bereit, true);
});

test('Backlog-Reihenfolge lässt sich verschieben', () => {
  const z = projekt();
  const [a, b, c] = ['A', 'B', 'C'].map((t) => bereiteStory(z, t));
  M.storyVerschieben(z, c, 'anfang');
  assert.deepEqual(M.backlog(z).map((s) => s.id), [c, a, b]);
  M.storyVerschieben(z, c, 'runter');
  assert.deepEqual(M.backlog(z).map((s) => s.id), [a, c, b]);
});

test('Sprint-Ablauf: planen, starten, abnehmen, abschließen', () => {
  const z = projekt();
  const a = bereiteStory(z, 'A', 5);
  const b = bereiteStory(z, 'B', 3);
  const sp = M.sprintAnlegen(z, { start: '2026-11-02' }).id;
  assert.equal(M.sprintAnlegen(z, {}).ok, false);

  assert.equal(M.inSprintUebernehmen(z, a, sp).ok, true);
  assert.equal(M.inSprintUebernehmen(z, b, sp).ok, true);
  assert.match(M.sprintStarten(z, sp).fehler, /Sprintziel/);
  M.sprint(z, sp).ziel = 'Ziel';
  assert.match(M.sprintStarten(z, sp).fehler, /Aufgaben/);

  const t1 = M.aufgabeSpeichern(z, { storyId: a, titel: 'T1' }).id;
  M.aufgabeSpeichern(z, { storyId: b, titel: 'T2' });
  assert.equal(M.aufgabeVerschieben(z, t1, 'in').ok, false, 'vor dem Start nicht beweglich');
  M.sprint(z, sp).start = '2026-11-16';
  assert.equal(M.sprintStarten(z, sp, '2026-11-16').ok, true);
  assert.equal(M.sprint(z, sp).zusage, 8);

  assert.equal(M.abnehmen(z, a).ok, false);
  M.aufgabeVerschieben(z, t1, 'fertig');
  assert.equal(M.tageAktualisieren(z, '2026-11-18'), true);
  assert.equal(M.abnehmen(z, a).ok, true);
  assert.equal(M.story(z, a).fertigTag, 2);

  const bd = M.burndown(z, M.sprint(z, sp));
  assert.deepEqual(bd.ist, [8, 8, 3]);
  assert.equal(bd.ideal.length, 11);
  assert.equal(bd.ideal[10], 0);

  const r = M.sprintAbschliessen(z);
  assert.equal(r.velocity, 5);
  assert.equal(r.offen, 1);
  assert.equal(M.story(z, b).status, 'backlog');
  assert.equal(M.story(z, b).uebertragen, 1);
  assert.equal(M.backlog(z)[0].id, b, 'Unfertiges steht wieder oben');
  assert.equal(M.velocityDurchschnitt(z), 5);
  assert.equal(M.sprintAnlegen(z, {}).ok, true);
});

test('Nicht bereite Story kommt nicht in den Sprint', () => {
  const z = projekt();
  const id = M.storySpeichern(z, { titel: 'Grob' }).id;
  const sp = M.sprintAnlegen(z, {}).id;
  assert.match(M.inSprintUebernehmen(z, id, sp).fehler, /Refinement/);
});

test('Feedback wird zur Backlog-Story', () => {
  const z = projekt();
  const sp = M.sprintAnlegen(z, {}).id;
  M.feedbackErfassen(z, sp, null, 'Bitte eine Suche');
  const f = M.sprint(z, sp).review.feedback[0];
  assert.equal(M.feedbackAlsStory(z, sp, f.id).ok, true);
  assert.equal(M.feedbackAlsStory(z, sp, f.id).ok, false);
  assert.equal(M.backlog(z).length, 1);
});

test('Zeitrahmen und Arbeitstage', () => {
  assert.deepEqual(M.zeitrahmen(10), { planning: '4 Std.', daily: '15 Min.', review: '2 Std.', retro: '90 Min.' });
  assert.equal(M.arbeitstag('2026-11-06', 1).toISOString().slice(0, 10), '2026-11-09');
});

test('Beispielprojekt ist stimmig', () => {
  const z = beispielProjekt();
  assert.equal(z.sprints.length, 1);
  assert.equal(M.velocityDurchschnitt(z), 16);
  assert.equal(M.backlog(z).length, 8);
  assert.equal(M.aktuellerSprint(z), null);
});

/* ---------- Nexus ---------- */

function nexusProjekt() {
  return M.projektAnlegen({ name: 'Nexus', framework: 'nexus', sprintDauer: 10, beispielTeam: true });
}

test('Nexus-Projekt startet mit drei Teams und Nexus Integration Team', () => {
  const z = nexusProjekt();
  assert.equal(M.istNexus(z), true);
  assert.equal(z.teams.length, 3);
  assert.equal(M.entwickler(z).length, 6);
  assert.equal(M.entwickler(z, z.teams[0].id).length, 2);
  assert.equal(z.personen.filter((p) => p.nit).length, 3);
  assert.equal(M.istNexus(projekt()), false);
});

test('Teamanzahl ist auf neun begrenzt', () => {
  const z = nexusProjekt();
  for (let i = z.teams.length; i < 9; i++) assert.equal(M.teamSpeichern(z, { name: 'T' + i }).ok, true);
  assert.match(M.teamSpeichern(z, { name: 'Zehn' }).fehler, /höchstens 9/);
});

test('Nexus: Story braucht ein Team, bevor sie in den Sprint darf', () => {
  const z = nexusProjekt();
  const s = bereiteStory(z, 'A');
  const sp = M.sprintAnlegen(z, {}).id;
  assert.match(M.inSprintUebernehmen(z, s, sp).fehler, /Team/);
  M.storyTeamSetzen(z, s, z.teams[0].id);
  assert.equal(M.inSprintUebernehmen(z, s, sp).ok, true);
});

test('Abhängigkeiten: keine Kreise, keine Doppelten', () => {
  const z = nexusProjekt();
  const [a, b, c] = ['A', 'B', 'C'].map((t) => bereiteStory(z, t));
  assert.equal(M.abhaengigkeitSetzen(z, a, b).ok, true);
  assert.equal(M.abhaengigkeitSetzen(z, a, b).ok, false);
  assert.equal(M.abhaengigkeitSetzen(z, b, c).ok, true);
  assert.match(M.abhaengigkeitSetzen(z, c, a).fehler, /Kreis/);
  assert.equal(M.abhaengigkeitSetzen(z, a, a).ok, false);
});

test('Nexus: Sprintstart prüft offene Abhängigkeiten, Abnahme die Voraussetzung', () => {
  const z = nexusProjekt();
  const [t1, t2] = z.teams;
  const a = bereiteStory(z, 'A');
  const b = bereiteStory(z, 'B');
  M.storyTeamSetzen(z, a, t1.id);
  M.storyTeamSetzen(z, b, t2.id);
  M.abhaengigkeitSetzen(z, a, b); // A braucht B
  const sp = M.sprintAnlegen(z, {}).id;
  M.sprint(z, sp).ziel = 'Ziel';
  M.inSprintUebernehmen(z, a, sp);
  M.aufgabeSpeichern(z, { storyId: a, titel: 'Ta' });
  assert.match(M.sprintStarten(z, sp).fehler, /Abhängigkeiten/);

  M.inSprintUebernehmen(z, b, sp);
  M.aufgabeSpeichern(z, { storyId: b, titel: 'Tb' });
  assert.equal(M.sprintStarten(z, sp).ok, true);
  z.aufgaben.forEach((x) => { x.phase = 'fertig'; });
  assert.match(M.abnehmen(z, a).fehler, /Voraussetzung/);
  assert.equal(M.abnehmen(z, b).ok, true);
  assert.equal(M.abnehmen(z, a).ok, true);
});

test('Nexus: Integration, integriertes Inkrement und Team-Velocity', () => {
  const z = nexusProjekt();
  const a = bereiteStory(z, 'A', 5);
  M.storyTeamSetzen(z, a, z.teams[1].id);
  const sp = M.sprintAnlegen(z, {}).id;
  M.sprint(z, sp).ziel = 'Z';
  M.inSprintUebernehmen(z, a, sp);
  M.aufgabeSpeichern(z, { storyId: a, titel: 'T' });
  M.sprintStarten(z, sp);
  z.aufgaben.forEach((x) => { x.phase = 'fertig'; });
  M.abnehmen(z, a);
  assert.equal(M.integriertesInkrement(z, M.sprint(z, sp)), false);
  M.integrationErfassen(z, sp, false, 'Build rot');
  assert.equal(M.integriertesInkrement(z, M.sprint(z, sp)), false);
  M.integrationErfassen(z, sp, true, 'Build grün');
  assert.equal(M.integriertesInkrement(z, M.sprint(z, sp)), true);
  M.sprintAbschliessen(z);
  assert.deepEqual(M.sprint(z, sp).teamVelocity, { [z.teams[1].id]: 5 });
  assert.equal(M.teamVelocityDurchschnitt(z, z.teams[1].id), 5);
  assert.equal(M.teamVelocityDurchschnitt(z, z.teams[0].id), null);
});

test('Team-Retro und Wechsel des Frameworks', () => {
  const z = projekt();
  const sp = M.sprintAnlegen(z, {}).id;
  M.retroNotiz(z, sp, 'gut', 'Nexus-Ebene');
  M.retroNotiz(z, sp, 'gut', 'Im Team', 'tX');
  assert.equal(M.sprint(z, sp).retro.gut.length, 1);
  assert.equal(M.sprint(z, sp).teamRetro.tX.gut.length, 1);
  M.frameworkWechseln(z, 'nexus');
  assert.equal(z.teams.length, 3);
  assert.ok(M.entwickler(z).every((p) => p.teamId));
  M.frameworkWechseln(z, 'scrum');
  assert.equal(M.istNexus(z), false);
});

test('Nexus-Beispielprojekt ist stimmig', () => {
  const { beispielNexus } = require('./beispiel.js');
  const z = beispielNexus();
  assert.equal(M.istNexus(z), true);
  assert.equal(z.teams.length, 3);
  assert.equal(M.velocityDurchschnitt(z), 21);
  assert.equal(M.teamVelocityDurchschnitt(z, z.teams[0].id), 8);
  assert.equal(M.integriertesInkrement(z, z.sprints[0]), true);
  assert.equal(M.backlog(z).length, 8);
  assert.equal(M.backlog(z).filter((s) => M.storyBereit(s, true).bereit).length, 5);
  assert.equal(z.abhaengigkeiten.filter((a) => M.teamUebergreifend(z, a)).length, 3);
});

/* ---------- Echte Sprinttage ---------- */

test('Arbeitstage seit Sprintstart überspringen das Wochenende', () => {
  assert.equal(M.arbeitstageSeit('2026-11-16', '2026-11-16'), 0);
  assert.equal(M.arbeitstageSeit('2026-11-16', '2026-11-20'), 4);
  assert.equal(M.arbeitstageSeit('2026-11-16', '2026-11-23'), 5);
  assert.equal(M.arbeitstageSeit('2026-11-16', '2026-11-10'), 0, 'vor dem Start');
  assert.equal(M.isoDatum(new Date(2026, 0, 5, 23, 30)), '2026-01-05');
});

test('Sprinttag folgt dem Kalender und endet bei der Sprintlänge', () => {
  const z = projekt();
  const sp = M.sprintAnlegen(z, { ziel: 'Z', start: '2026-11-02' }).id;
  const s = bereiteStory(z, 'A');
  M.inSprintUebernehmen(z, s, sp);
  M.aufgabeSpeichern(z, { storyId: s, titel: 'T' });
  assert.equal(M.sprintStarten(z, sp, '2026-11-16').ok, true);
  assert.equal(M.sprint(z, sp).start, '2026-11-16', 'Start in der Vergangenheit wird heute');
  assert.equal(M.tageAktualisieren(z, '2026-11-16'), false);
  M.tageAktualisieren(z, '2026-11-19');
  assert.equal(M.sprint(z, sp).tag, 3);
  M.tageAktualisieren(z, '2027-01-15');
  assert.equal(M.sprint(z, sp).tag, 10);
  assert.equal(typeof M.tagWeiter, 'undefined');
});

test('Neues Projekt hat ohne Beispielteam keine erfundenen Namen', () => {
  assert.equal(M.projektAnlegen({ name: 'X' }).personen.length, 0);
  const n = M.projektAnlegen({ name: 'N', framework: 'nexus' });
  assert.equal(n.personen.length, 0);
  assert.equal(n.teams.length, 3);
});

test('Sprint-Aufgabe mit Priorität, Fälligkeit und Checkliste', () => {
  const z = projekt();
  const sp = M.sprintAnlegen(z, { ziel: 'Z' }).id;
  const s = bereiteStory(z, 'A');
  M.inSprintUebernehmen(z, s, sp);
  const id = M.aufgabeSpeichern(z, { storyId: s, titel: 'T', prioritaet: 'hoch', faellig: '2026-11-20', beschreibung: ' B ', checkliste: [{ text: 'eins' }, { text: '' }] }).id;
  const a = z.aufgaben.find((x) => x.id === id);
  assert.equal(a.prioritaet, 'hoch');
  assert.equal(a.faellig, '2026-11-20');
  assert.equal(a.beschreibung, 'B');
  assert.deepEqual(a.checkliste, [{ text: 'eins', erledigt: false }]);
  assert.equal(M.checklistePunkt(z, id, 0).ok, true);
  assert.equal(a.checkliste[0].erledigt, true);
  assert.match(M.aufgabeSpeichern(z, { id, storyId: s, titel: 'T', faellig: '2026-02-30' }).fehler, /Fälligkeit/);
});

/* ---------- Kanban ---------- */

function kanban() {
  const z = M.projektAnlegen({ name: 'Board', framework: 'kanban' });
  z.personen.push({ id: 'p1', name: 'Lena', rolle: 'dev' });
  return z;
}

test('Kanban-Projekt: Karten anlegen und prüfen', () => {
  const z = kanban();
  assert.equal(M.istKanban(z), true);
  assert.equal(M.frameworkWechseln(z, 'scrum').ok, false);
  const r = M.karteSpeichern(z, { titel: 'Angebot', prioritaet: 'hoch', personId: 'p1', labels: 'Vertrieb, Vertrieb, Kunde', aufwand: '2,5', faellig: '2026-12-01', start: '2026-11-20' });
  assert.equal(r.ok, true);
  const k = M.karte(z, r.id);
  assert.deepEqual(k.labels, ['Vertrieb', 'Kunde']);
  assert.equal(k.aufwand, 2.5);
  assert.equal(k.phase, 'zu');
  assert.equal(k.personId, 'p1');
  assert.match(M.karteSpeichern(z, { titel: '' }).fehler, /Titel/);
  assert.match(M.karteSpeichern(z, { titel: 'X', prioritaet: 'egal' }).fehler, /Priorität/);
  assert.match(M.karteSpeichern(z, { titel: 'X', start: '2026-12-02', faellig: '2026-12-01' }).fehler, /vor dem Start/);
  assert.match(M.karteSpeichern(z, { titel: 'X', aufwand: 'viel' }).fehler, /Aufwand/);
  assert.equal(M.karteSpeichern(z, { id: r.id, titel: 'Angebot', phase: 'fertig', fortschritt: 20 }).ok, true);
  assert.equal(k.fortschritt, 100);
});

test('Kanban: Verschieben mit Position, Löschen, Filter und WIP-Limit', () => {
  const z = kanban();
  const [a, b, c] = ['A', 'B', 'C'].map((t) => M.karteSpeichern(z, { titel: t, prioritaet: t === 'C' ? 'kritisch' : 'mittel', labels: t === 'B' ? 'IT' : '' }).id);
  assert.equal(M.karteVerschieben(z, a, 'in').ok, true);
  assert.equal(M.karteVerschieben(z, c, 'in', 0).ok, true);
  assert.deepEqual(z.karten.filter((k) => k.phase === 'in').map((k) => k.titel), ['C', 'A']);
  M.karteVerschieben(z, b, 'in', 1);
  assert.deepEqual(z.karten.filter((k) => k.phase === 'in').map((k) => k.titel), ['C', 'B', 'A']);
  M.wipSetzen(z, { in: '2', test: '' });
  assert.deepEqual(M.wipStatus(z, 'in'), { anzahl: 3, limit: 2, ueber: true });
  assert.equal(M.wipStatus(z, 'test').limit, null);
  assert.equal(M.kanbanFilter(z, { prioritaet: 'kritisch' }).length, 1);
  assert.equal(M.kanbanFilter(z, { label: 'IT' })[0].titel, 'B');
  assert.equal(M.kanbanFilter(z, { suche: 'a' }).length, 1);
  assert.equal(M.karteLoeschen(z, a).ok, true);
  assert.equal(M.karte(z, a), null);
  assert.equal(M.ueberfaellig('2026-11-15', '2026-11-16'), true);
  assert.equal(M.ueberfaellig('', '2026-11-16'), false);
});
