/* PM-Agile – Sprint Planning, Sprint-Board (Kanban), Daily Scrum, Burndown, Hindernisse. */
(function (root) {
  'use strict';
  const PMA = root.PMA;
  const M = PMA.modell;
  const ui = PMA.ui;
  const { e, btn } = ui;
  const app = () => PMA.app;

  let filterPerson = '';
  let filterTeam = '';
  let timer = { id: 0, rest: 900 };

  const personName = (z, id) => (M.person(z, id) || { name: 'Nicht zugeordnet' }).name;
  const personSelect = (z, name, auswahl, leer, teamId) => `<select name="${name}" class="select">${`<option value="">${leer}</option>`}${M.entwickler(z, teamId).map((d) => `<option value="${d.id}"${auswahl === d.id ? ' selected' : ''}>${e(d.name)}</option>`).join('')}</select>`;
  const spanne = (sp) => `${ui.tagDatum(sp, 0)} bis ${ui.tagDatum(sp, sp.dauer)}`;


  const NEXUS_PLANNING = '<strong>Im Nexus</strong> findet ein gemeinsames <em>Nexus Sprint Planning</em> statt: Vertreter:innen aller Teams stimmen Reihenfolge, Teamzuordnung und Abhängigkeiten ab, danach plant jedes Team sein eigenes Sprint Backlog. Zusammen ergeben sie das <strong>Nexus Sprint Backlog</strong> mit einem gemeinsamen <strong>Nexus-Sprintziel</strong>. ';
  const NEXUS_BOARD = '<strong>Im Nexus</strong> arbeiten alle Teams im selben Sprint auf ein <em>integriertes Inkrement</em> hin. Das <em>Nexus Daily Scrum</em> ergänzt die Dailys der Teams: Vertreter:innen prüfen Abhängigkeiten und den Stand der Integration. ';

  /* Nexus: Wartet die Story auf eine Voraussetzung, die noch nicht fertig ist? */
  const wartetAuf = (z, s) => {
    const offen = M.offeneVoraussetzungen(z, s.id);
    return offen.length ? `<span class="badge badge-rot" title="Voraussetzung noch nicht abgenommen">wartet auf ${e(offen.map((v) => v.titel).join(', '))}</span>` : '';
  };

  /* Nexus: Hinweis zu den Voraussetzungen einer Story im geplanten Sprint. */
  function abhaengigkeitsHinweis(z, s, sp) {
    const braucht = z.abhaengigkeiten.filter((a) => a.von === s.id).map((a) => ({ a, v: M.story(z, a.auf) })).filter((x) => x.v);
    if (!braucht.length) return '';
    return `<ul class="mt-2 space-y-1 text-xs">${braucht.map(({ a, v }) => {
      const drin = v.sprintId === sp.id || v.status === 'fertig';
      return `<li class="${drin ? 'text-leise' : 'text-rot'}">Braucht „${e(v.titel)}“ ${ui.teamChip(z, v.teamId)}${M.teamUebergreifend(z, a) ? ' <span class="badge badge-gelb">teamübergreifend</span>' : ''} ${drin ? '(im Sprint oder fertig)' : '<strong>liegt nicht im Sprint!</strong>'}</li>`;
    }).join('')}</ul>`;
  }

  function kapazitaetNexus(z, sp) {
    const v = M.velocityDurchschnitt(z);
    const gesamt = M.punkte(M.sprintStories(z, sp.id));
    const zeilen = z.teams.map((tm) => {
      const f = M.teamFortschritt(z, sp, tm.id);
      const tv = M.teamVelocityDurchschnitt(z, tm.id);
      const art = tv && f.punkte > tv * 1.15 ? 'bg-rot' : tv && f.punkte > tv ? 'bg-gelb' : 'bg-gruen';
      const anteil = tv ? Math.min(100, Math.round((f.punkte / (tv * 1.3)) * 100)) : f.punkte ? 40 : 0;
      return `<li class="flex items-center gap-2 text-sm"><span class="w-28 shrink-0">${ui.teamChip(z, tm.id)}</span>
        <span class="h-2 flex-1 overflow-hidden rounded-full bg-spalte"><span class="block h-full ${art}" style="width:${anteil}%"></span></span>
        <span class="w-36 shrink-0 text-right text-xs text-leise">${f.punkte} Punkte${tv ? ` · Ø ${tv}` : ''}</span></li>`;
    }).join('');
    return `<div><div class="mb-2 flex flex-wrap justify-between gap-2 text-sm"><strong>${gesamt} Punkte im Nexus</strong><span class="text-leise">${v ? `Ø Velocity gesamt ${v} Punkte` : 'Velocity gibt es nach dem ersten Sprint'}</span></div>
      <ul class="space-y-1.5">${zeilen}</ul><p class="mt-1 text-xs text-leise">Jedes Team plant nach seiner eigenen Velocity.</p></div>`;
  }

  function integrationKarte(z, sp) {
    const letzte = sp.integration[sp.integration.length - 1];
    return `<section class="panel"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">Integration</h3>${btn('Zur Integration', 'gehe', { klasse: 'btn-rand btn-klein', daten: { ziel: 'nexus' } })}</div>
      <div class="panel-koerper text-sm">${letzte ? `Letzter Stand (Tag ${letzte.tag}): <span class="badge ${letzte.ok ? 'badge-gruen' : 'badge-rot'}">${letzte.ok ? 'integriert, Build grün' : 'Integration fehlgeschlagen'}</span>` : '<span class="text-leise">Noch nicht integriert. Das integrierte Inkrement entsteht schrittweise, nicht erst am Sprintende.</span>'}</div></section>`;
  }

  /* ---------- Sprint Planning ---------- */
  function planungLeer(z) {
    const letzter = z.sprints[z.sprints.length - 1];
    const v = M.velocityDurchschnitt(z);
    return `<div class="panel panel-koerper mx-auto max-w-2xl text-center">
      <h2 class="text-xl font-semibold">${letzter ? `Sprint ${letzter.nr} ist abgeschlossen` : 'Noch kein Sprint angelegt'}</h2>
      <p class="mx-auto mt-2 max-w-prose text-leise">${v ? `Bisherige Velocity: Ø ${v} Punkte pro Sprint. Damit lässt sich der nächste Sprint realistisch planen.` : 'Der Scrum Master legt den ersten Sprint an. Danach wählt das Team gemeinsam die Stories aus dem Product Backlog aus.'}</p>
      <div class="mt-4">${btn(`Sprint ${z.sprints.length + 1} anlegen`, 'sprintAnlegen', { recht: 'sprintVerwalten', klasse: 'btn-primaer' })}</div>
    </div>`;
  }

  function kapazitaet(z, sp) {
    if (M.istNexus(z)) return kapazitaetNexus(z, sp);
    const stories = M.sprintStories(z, sp.id);
    const gesamt = M.punkte(stories);
    const v = M.velocityDurchschnitt(z);
    if (!v) return `<p class="text-sm"><strong>${gesamt} Punkte</strong> im Sprint. <span class="text-leise">Eine Velocity gibt es erst nach dem ersten Sprint. Schätzt bis dahin nach Erfahrung und Teamgröße.</span></p>`;
    const anteil = Math.min(100, Math.round((gesamt / (v * 1.3)) * 100));
    const marke = Math.round((v / (v * 1.3)) * 100);
    const art = gesamt > v * 1.15 ? ['bg-rot', 'Deutlich über der Velocity: Das Team verspricht zu viel.'] : gesamt > v ? ['bg-gelb', 'Etwas über der Velocity.'] : ['bg-gruen', 'Im Rahmen der bisherigen Velocity.'];
    return `<div><div class="mb-1 flex flex-wrap justify-between gap-2 text-sm"><strong>${gesamt} Punkte</strong><span class="text-leise">Ø Velocity ${v} Punkte</span></div>
      <div class="relative h-3 overflow-hidden rounded-full bg-spalte" role="img" aria-label="${gesamt} von durchschnittlich ${v} Punkten"><div class="h-full ${art[0]}" style="width:${anteil}%"></div><div class="absolute inset-y-0 w-0.5 bg-tinte" style="left:${marke}%"></div></div>
      <p class="mt-1 text-xs text-leise">${art[1]}</p></div>`;
  }

  function aufgabenListe(z, s) {
    const a = z.aufgaben.filter((x) => x.storyId === s.id);
    return `<ul class="mt-2 space-y-1">${a.map((t) => `<li class="flex items-center gap-2 rounded-md bg-papier px-2 py-1 text-sm"><span class="mr-auto">${e(t.titel)}</span>
      ${t.personId ? `<span class="text-xs text-leise">${e(personName(z, t.personId))}</span>` : ''}${t.stunden ? `<span class="badge">${t.stunden} Std.</span>` : ''}
      ${btn('✕', 'aufgabeLoeschen', { recht: 'sprintBacklog', klasse: 'btn-rand btn-icon', daten: { id: t.id }, label: 'Aufgabe entfernen' })}</li>`).join('')}</ul>
      <form class="mt-2 flex flex-wrap gap-2" data-formular="aufgabeNeu" data-recht="sprintBacklog" data-story="${s.id}" novalidate>
        <label class="sr-only" for="an-${s.id}">Neue Aufgabe</label><input id="an-${s.id}" name="titel" class="input min-w-40 flex-1" placeholder="Aufgabe, zum Beispiel: Maske bauen" autocomplete="off">
        <label class="sr-only" for="ap-${s.id}">Verantwortlich</label><div class="w-44">${personSelect(z, 'personId', '', 'Offen', M.istNexus(z) ? s.teamId : undefined).replace('<select ', `<select id="ap-${s.id}" `)}</div>
        <label class="sr-only" for="as-${s.id}">Stunden</label><input id="as-${s.id}" name="stunden" type="number" min="0.5" max="99" step="0.5" class="input w-24" placeholder="Std.">
        <button type="submit" class="btn btn-rand">Hinzufügen</button></form>`;
  }

  PMA.ansichten.planning = {
    render() {
      const z = app().z;
      const sp = M.aktuellerSprint(z);
      const tr = M.zeitrahmen(z.projekt.sprintDauer);
      const nexus = M.istNexus(z);
      const kopf = ui.info(nexus ? 'Nexus Sprint Planning' : 'Sprint Planning', `${nexus ? NEXUS_PLANNING : ''}Im <strong>Sprint Planning</strong> (höchstens ${tr.planning} bei ${z.projekt.sprintDauer / 5} Wochen) beantwortet das Team drei Fragen: <em>Warum</em> ist dieser Sprint wertvoll (Sprintziel)? <em>Was</em> kann fertig werden (Stories aus dem Product Backlog)? <em>Wie</em> wird die Arbeit erledigt (Aufgaben)? Die Entwickler:innen entscheiden, wie viel sie schaffen. Stories und Aufgaben zusammen bilden das <strong>Sprint Backlog</strong>.`);
      if (!sp) return kopf + planungLeer(z);
      if (sp.status === 'aktiv') {
        return `${kopf}<div class="panel panel-koerper"><h2 class="text-xl font-semibold">Sprint ${sp.nr} läuft bereits</h2>
          <p class="mt-1 text-leise">Das Sprint Backlog ist ab dem Start fix: Das Team arbeitet am Sprint-Board. Neue Aufgaben dürfen dort entstehen, neue Stories nur in Absprache mit dem Product Owner im nächsten Sprint.</p>
          <div class="mt-3">${btn('Zum Sprint-Board', 'gehe', { klasse: 'btn-primaer', daten: { ziel: 'board' } })}</div></div>`;
      }
      const stories = M.sprintStories(z, sp.id);
      const bereite = M.backlog(z);
      return `${kopf}
        <div class="mb-4 flex flex-wrap items-center gap-3">
          <h2 class="mr-auto text-xl font-semibold">Sprint ${sp.nr} planen <span class="text-base font-normal text-leise">(${spanne(sp)})</span></h2>
          <label class="flex items-center gap-2 text-sm text-leise" for="sp-start">Start am
            <input id="sp-start" type="date" class="input w-40" value="${e(sp.start)}" min="${M.isoDatum(new Date())}" data-aenderung="sprintStart" data-recht="sprintVerwalten"></label>
          ${btn('Sprint starten', 'sprintStarten', { recht: 'sprintVerwalten', klasse: 'btn-primaer' })}
        </div>
        <section class="panel mb-4"><div class="panel-kopf"><h3 class="text-lg font-semibold">1. Warum? Das Sprintziel</h3></div>
          <div class="panel-koerper"><label class="sr-only" for="sp-ziel">Sprintziel</label>
            <textarea id="sp-ziel" rows="2" class="textarea" placeholder="Ein Satz, der den Wert dieses Sprints beschreibt, zum Beispiel: Kunden können ihre Aufträge suchen." data-aenderung="sprintZiel" data-recht="sprintZiel">${e(sp.ziel)}</textarea>
            <p class="hilfe">Das Sprintziel gibt dem Team Orientierung, wenn sich während des Sprints Details ändern.</p></div></section>
        <div class="grid gap-4 lg:grid-cols-2">
          <section class="panel"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">2. Was? Product Backlog</h3><span class="text-sm text-leise">${bereite.length} Stories</span></div>
            <ul class="divide-y divide-linie">${bereite.map((s) => {
              const b = M.storyBereit(s, nexus);
              return `<li class="flex flex-wrap items-center gap-2 px-4 py-2.5"><div class="min-w-0 flex-1 basis-48"><p class="font-medium text-tinte">${e(s.titel)} ${nexus ? ui.teamChip(z, s.teamId) : ''}</p>
                <p class="text-xs ${b.bereit ? 'text-leise' : 'text-gelb'}">${b.bereit ? `${s.punkte} Punkte` : e('Nicht bereit: ' + b.fehlt.join(', '))}</p></div>
                ${btn('In den Sprint', 'inSprint', { recht: 'sprintBacklog', klasse: b.bereit ? 'btn-rand btn-klein' : 'btn-rand btn-klein gesperrt', daten: { id: s.id } })}</li>`;
            }).join('') || '<li class="px-4 py-6 text-center text-sm text-leise">Das Product Backlog ist leer.</li>'}</ul></section>
          <section class="panel"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">3. Wie? Sprint Backlog</h3><span class="text-sm text-leise">${stories.length} Stories</span></div>
            <div class="panel-koerper space-y-4">${kapazitaet(z, sp)}
              ${stories.length ? stories.map((s) => `<article class="rounded-md border border-linie p-3"><div class="flex flex-wrap items-center gap-2"><h4 class="mr-auto font-medium text-tinte">${e(s.titel)}</h4>${nexus ? `<label class="sr-only" for="st-${s.id}">Team</label><select id="st-${s.id}" class="select h-8 w-36 text-xs" data-aenderung="storyTeam" data-id="${s.id}" data-recht="teamZuordnen">${z.teams.map((tm) => `<option value="${tm.id}"${s.teamId === tm.id ? ' selected' : ''}>${e(tm.name)}</option>`).join('')}</select>` : ''}<span class="badge">${s.punkte} Punkte</span>
                ${btn('Zurück', 'ausSprint', { recht: 'sprintBacklog', klasse: 'btn-rand btn-klein', daten: { id: s.id }, titel: 'Zurück ins Product Backlog' })}</div>${nexus ? abhaengigkeitsHinweis(z, s, sp) : ''}${aufgabenListe(z, s)}</article>`).join('')
              : '<p class="rounded-md border border-dashed border-linie px-3 py-6 text-center text-sm text-leise">Noch leer. Übernimm links Stories und zerlege sie in Aufgaben.</p>'}</div></section>
        </div>`;
    },
  };

  /* ---------- Sprint-Board ---------- */
  function karte(z, a, sp) {
    const s = M.story(z, a.storyId);
    const ep = M.epic(z, s.epicId);
    const i = M.PHASEN_FOLGE.indexOf(a.phase);
    const gesperrt = s.status === 'fertig';
    return `<article class="agil-karte ${gesperrt ? 'cursor-default' : ''}" ${gesperrt ? '' : 'draggable="true"'} data-aufgabe="${a.id}">
      <p class="text-xs text-leise"><span class="inline-block max-w-full truncate rounded-sm border px-1.5 py-0.5 align-middle ${ep ? ui.farbe(ep.farbe).chip : 'border-linie'}">${e(s.titel)}</span></p>
      <p class="mt-1.5 font-medium text-tinte">${e(a.titel)}</p>
      ${a.prioritaet && a.prioritaet !== 'mittel' || a.faellig || (a.checkliste && a.checkliste.length) ? `<div class="mt-1.5 flex flex-wrap items-center gap-2 text-xs text-leise">${a.prioritaet && a.prioritaet !== 'mittel' ? ui.prioChip(a.prioritaet) : ''}${ui.faelligChip(a.faellig, a.phase === 'fertig')}${ui.checkChip(a.checkliste)}</div>` : ''}
      <div class="mt-2 flex items-center gap-2 text-xs text-leise">
        ${a.personId ? `<span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-spalte font-semibold text-tinte" title="${e(personName(z, a.personId))}">${e(ui.initialen(personName(z, a.personId)))}</span>` : '<span class="rounded-full border border-dashed border-linie px-2 py-0.5">offen</span>'}
        ${a.stunden ? `<span>${a.stunden} Std.</span>` : ''}
        <span class="ml-auto flex gap-1">${gesperrt ? '<span class="text-gruen" title="Story abgenommen">✓ abgenommen</span>' : `
          ${btn('‹', 'aufgabeZurueck', { recht: 'aufgabeBewegen', klasse: 'btn-rand btn-icon' + (i === 0 ? ' invisible' : ''), daten: { id: a.id }, label: 'Eine Phase zurück' })}
          ${btn('›', 'aufgabeVor', { recht: 'aufgabeBewegen', klasse: 'btn-rand btn-icon' + (i === 3 ? ' invisible' : ''), daten: { id: a.id }, label: 'Eine Phase weiter' })}
          ${btn('⋯', 'aufgabeDialog', { recht: 'aufgabeBewegen', klasse: 'btn-rand btn-icon', daten: { id: a.id }, label: 'Aufgabe bearbeiten' })}`}</span></div></article>`;
  }

  function storyLeiste(z, sp) {
    return M.sprintStories(z, sp.id).map((s) => {
      const f = M.storyFortschritt(z, s.id);
      const abnehmbar = M.storyAbnehmbar(z, s);
      const prozent = f.gesamt ? Math.round((f.fertig / f.gesamt) * 100) : 0;
      const ep = M.epic(z, s.epicId);
      const aktion = s.status === 'fertig'
        ? `<span class="badge badge-gruen">Abgenommen an Tag ${s.fertigTag}</span>${btn('Zurücknehmen', 'abnahmeZurueck', { recht: 'storyAbnehmen', klasse: 'btn-rand btn-klein', daten: { id: s.id } })}`
        : btn('Abnehmen', 'abnahmeDialog', { recht: 'storyAbnehmen', klasse: abnehmbar ? 'btn-primaer btn-klein' : 'btn-rand btn-klein gesperrt', daten: { id: s.id }, titel: abnehmbar ? 'Product Owner nimmt die Story ab' : 'Erst wenn alle Aufgaben erledigt sind' });
      return `<li class="flex flex-wrap items-center gap-x-3 gap-y-1.5 px-4 py-2.5">
        <span class="min-w-0 flex-1 basis-56"><span class="font-medium text-tinte">${e(s.titel)}</span> ${M.istNexus(z) ? ui.teamChip(z, s.teamId) + ' ' + wartetAuf(z, s) : ''} ${ep ? `<span class="badge ${ui.farbe(ep.farbe).chip}">${e(ep.titel)}</span>` : ''}</span>
        <span class="badge">${s.punkte} Punkte</span>
        <span class="flex w-40 items-center gap-2 text-xs text-leise"><span class="h-1.5 flex-1 overflow-hidden rounded-full bg-spalte"><span class="block h-full bg-gruen" style="width:${prozent}%"></span></span>${f.fertig}/${f.gesamt}</span>
        <span class="flex items-center gap-2">${aktion}</span></li>`;
    }).join('');
  }

  PMA.ansichten.board = {
    render() {
      const z = app().z;
      const sp = M.aktiverSprint(z);
      const nexus = M.istNexus(z);
      const tr = M.zeitrahmen(z.projekt.sprintDauer);
      const kopf = ui.info(nexus ? 'Nexus Sprint und Nexus Daily Scrum' : 'Der Sprint und das Sprint-Board', `${nexus ? NEXUS_BOARD : ''}Der <strong>Sprint</strong> ist ein fester Zeitraum von höchstens einem Monat, in dem ein nutzbares <strong>Inkrement</strong> entsteht. Im <strong>Daily Scrum</strong> (${tr.daily}) plant das Team die nächsten 24 Stunden und spricht Hindernisse an. Das Board zeigt die Aufgaben im Fluss durch die Phasen, wie im Kanban. Der <strong>Burndown</strong> zeigt, wie viele Story Points noch offen sind. Der Product Owner nimmt eine Story erst ab, wenn die Akzeptanzkriterien und die Definition of Done erfüllt sind.`);
      if (!sp) {
        const geplant = M.geplanterSprint(z);
        return `${kopf}<div class="panel panel-koerper mx-auto max-w-2xl text-center"><h2 class="text-xl font-semibold">Es läuft kein Sprint</h2>
          <p class="mt-1 text-leise">${geplant ? `Sprint ${geplant.nr} ist geplant, aber noch nicht gestartet.` : 'Plane zuerst einen Sprint.'}</p>
          <div class="mt-3">${btn(geplant ? 'Zum Sprint Planning' : 'Sprint planen', 'gehe', { klasse: 'btn-primaer', daten: { ziel: 'planning' } })}</div></div>`;
      }
      const aufgaben = M.sprintAufgaben(z, sp.id).filter((a) => (!filterPerson || a.personId === filterPerson) && (!nexus || !filterTeam || M.story(z, a.storyId).teamId === filterTeam));
      const bd = M.burndown(z, sp);
      const offen = sp.hindernisse.filter((h) => !h.geloest);
      const dailyTage = Array.from({ length: sp.tag + 1 }, (_, t) => t);
      const letzterTag = sp.tag >= sp.dauer;
      return `${kopf}
        <section class="panel mb-4"><div class="panel-koerper flex flex-wrap items-center gap-x-6 gap-y-3">
          <div class="mr-auto min-w-0"><h2 class="text-xl font-semibold">Sprint ${sp.nr} <span class="text-base font-normal text-leise">· Tag ${sp.tag} von ${sp.dauer} · ${spanne(sp)}</span></h2>
            <p class="mt-1 max-w-prose"><span class="text-leise">Sprintziel:</span> ${e(sp.ziel)}</p>
            ${letzterTag ? '<p class="mt-2 rounded-md bg-gelb-hauch px-3 py-1.5 text-sm text-gelb">Der Sprint hat sein Ende erreicht. Zeit für Review, Retrospektive und den Abschluss.</p>' : ''}</div>
          <div class="flex flex-wrap items-center gap-2">
            ${btn('Daily Scrum', 'dailyDialog', { klasse: 'btn-rand', daten: { tag: sp.tag } })}
            ${btn('Aufgabe hinzufügen', 'aufgabeDialog', { recht: 'aufgabeBewegen', klasse: 'btn-rand' })}
            ${btn('Sprint abschließen', 'sprintAbschliessenDialog', { recht: 'sprintVerwalten', klasse: letzterTag ? 'btn-primaer' : 'btn-rand' })}
          </div></div></section>
        <div class="grid gap-4 xl:grid-cols-[1fr_22rem]">
          <div class="min-w-0 space-y-4">
            <section class="panel"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">Stories im Sprint</h3><span class="text-sm text-leise">${bd.gesamt} Punkte zugesagt</span></div><ul class="divide-y divide-linie">${storyLeiste(z, sp)}</ul></section>
            <div class="flex flex-wrap items-center gap-2"><h3 class="mr-auto text-lg font-semibold">Sprint-Board</h3>
              ${nexus ? `<label class="sr-only" for="f-team">Nach Team filtern</label><select id="f-team" class="select w-44" data-aenderung="boardFilterTeam"><option value="">Alle Teams</option>${z.teams.map((tm) => `<option value="${tm.id}"${filterTeam === tm.id ? ' selected' : ''}>${e(tm.name)}</option>`).join('')}</select>` : ''}<label class="sr-only" for="f-person">Nach Person filtern</label><select id="f-person" class="select w-52" data-aenderung="boardFilter"><option value="">Alle Personen</option>${M.entwickler(z).map((d) => `<option value="${d.id}"${filterPerson === d.id ? ' selected' : ''}>${e(d.name)}</option>`).join('')}</select></div>
            <div class="grid gap-3 md:grid-cols-2 2xl:grid-cols-4">${M.PHASEN_FOLGE.map((ph) => {
              const liste = aufgaben.filter((a) => a.phase === ph);
              return `<section class="spalte flex min-h-48 flex-col rounded-lg border-t-4 ${ui.PHASE_RAND[ph]} bg-spalte p-2" data-spalte="${ph}" aria-label="${M.PHASEN[ph]}">
                <h4 class="flex items-center gap-2 px-1.5 py-1 text-sm font-semibold text-tinte">${M.PHASEN[ph]} <span class="badge">${liste.length}</span></h4>
                <div class="flex flex-1 flex-col gap-2">${liste.map((a) => karte(z, a, sp)).join('') || '<p class="px-2 py-4 text-center text-xs text-leise">Keine Aufgaben</p>'}</div></section>`;
            }).join('')}</div>
          </div>
          <aside class="space-y-4">
            <section class="panel"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">Burndown</h3><span class="text-sm text-leise">${bd.ist[bd.ist.length - 1]} Punkte offen</span></div>
              <div class="panel-koerper">${ui.burndownSvg(bd)}<p class="mt-1 flex gap-4 text-xs text-leise"><span class="flex items-center gap-1.5"><span class="inline-block h-0.5 w-5 bg-wein"></span>Ist</span><span class="flex items-center gap-1.5"><span class="inline-block h-0 w-5 border-t-2 border-dashed border-leise"></span>Ideal</span></p></div></section>
            ${nexus ? integrationKarte(z, sp) : ''}
            <section class="panel"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">Daily Scrums</h3></div>
              <div class="panel-koerper flex flex-wrap gap-1.5">${dailyTage.map((t) => {
                const hat = sp.daily[t] && Object.values(sp.daily[t]).some((x) => x.gestern || x.heute || x.hindernis);
                return `<button type="button" class="btn btn-klein ${hat ? 'btn-rand border-gruen text-gruen' : 'btn-rand'}" data-aktion="dailyDialog" data-tag="${t}" title="${ui.tagDatum(sp, t)}">Tag ${t}${hat ? ' ✓' : ''}</button>`;
              }).join('')}</div></section>
            <section class="panel"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">Hindernisse</h3>${btn('Melden', 'hindernisDialog', { recht: 'hindernisMelden', klasse: 'btn-rand btn-klein' })}</div>
              <ul class="divide-y divide-linie">${sp.hindernisse.map((h) => `<li class="flex items-start gap-2 px-4 py-2.5 text-sm ${h.geloest ? 'text-leise' : ''}">
                <span class="mr-auto"><span class="${h.geloest ? 'line-through' : ''}">${e(h.text)}</span><br><span class="text-xs text-leise">${e(personName(z, h.personId))}, Tag ${h.tag}</span></span>
                ${h.geloest ? '<span class="badge badge-gruen">gelöst</span>' : btn('Gelöst', 'hindernisLoesen', { recht: 'hindernisLoesen', klasse: 'btn-rand btn-klein', daten: { id: h.id }, titel: 'Der Scrum Master räumt das Hindernis aus dem Weg' })}</li>`).join('') || '<li class="px-4 py-4 text-sm text-leise">Keine Hindernisse gemeldet.</li>'}</ul>
              ${offen.length ? `<p class="border-t border-linie px-4 py-2 text-xs text-gelb">${offen.length} offen. Der Scrum Master kümmert sich darum.</p>` : ''}</section>
          </aside>
        </div>`;
    },
  };

  /* ---------- Aktionen: Planning ---------- */
  Object.assign(PMA.aktionen, {
    sprintAnlegen: () => app().tu((z) => M.sprintAnlegen(z, {}), 'Sprint angelegt. Jetzt Ziel setzen und Stories wählen.'),
    sprintStart: (el) => { const sp = M.geplanterSprint(app().z); if (sp && el.value) { sp.start = el.value; app().sichern(); app().zeichne(); } },
    sprintZiel: (el) => { const sp = M.aktuellerSprint(app().z); if (sp) { sp.ziel = el.value.trim(); app().sichern(); ui.toast('Sprintziel gespeichert.', 'ok'); } },
    inSprint: (el) => { const sp = M.geplanterSprint(app().z); app().tu((z) => M.inSprintUebernehmen(z, el.dataset.id, sp && sp.id)); },
    ausSprint: (el) => app().tu((z) => M.ausSprintZuruecklegen(z, el.dataset.id)),
    aufgabeNeu(form) {
      const d = Object.fromEntries(new FormData(form));
      app().tu((z) => M.aufgabeSpeichern(z, { storyId: form.dataset.story, titel: d.titel, personId: d.personId, stunden: d.stunden }));
    },
    aufgabeLoeschen: (el) => app().tu((z) => M.aufgabeLoeschen(z, el.dataset.id)),
    sprintStarten: () => {
      const sp = M.geplanterSprint(app().z);
      if (!sp) return;
      const z = app().z;
      const zusage = M.punkte(M.sprintStories(z, sp.id));
      ui.bestaetigen({ titel: `Sprint ${sp.nr} starten?`, knopf: 'Sprint starten',
        text: `Das Team sagt <strong>${zusage} Punkte</strong> zu. Ab dem Start bleibt das Sprint Backlog stabil. Das Sprintziel lautet: „${e(sp.ziel) || 'noch leer'}“.` },
      () => {
        const r = M.sprintStarten(z, sp.id, M.isoDatum(new Date()));
        if (!r.ok) { ui.toast(r.fehler, 'fehler'); return; }
        app().sichern();
        app().gehe('board');
        ui.toast('Sprint gestartet. Viel Erfolg!', 'ok');
      });
    },

    /* ---------- Aktionen: Board ---------- */
    boardFilter(el) { filterPerson = el.value; app().zeichne(); },
    boardFilterTeam(el) { filterTeam = el.value; app().zeichne(); },
    storyTeam: (el) => app().tu((z) => M.storyTeamSetzen(z, el.dataset.id, el.value)),
    aufgabeVor: (el) => schiebe(el.dataset.id, 1),
    aufgabeZurueck: (el) => schiebe(el.dataset.id, -1),
    sprintAbschliessenDialog() {
      const z = app().z;
      const sp = M.aktiverSprint(z);
      if (!sp) return;
      const stories = M.sprintStories(z, sp.id);
      const fertig = stories.filter((s) => s.status === 'fertig');
      const offen = stories.filter((s) => s.status !== 'fertig');
      ui.bestaetigen({ titel: `Sprint ${sp.nr} abschließen?`, knopf: 'Sprint abschließen',
        text: `<strong>${fertig.length} von ${stories.length} Stories</strong> sind abgenommen. Die Velocity beträgt <strong>${M.punkte(fertig)} Punkte</strong>.${offen.length ? ` Nicht fertig: ${offen.map((s) => e(s.titel)).join(', ')}. Diese Stories gehen zurück ins Product Backlog, sie werden nicht „halb gezählt“.` : ''} Danach folgen Sprint Review und Retrospektive.` },
      () => {
        const r = M.sprintAbschliessen(z);
        if (!r.ok) { ui.toast(r.fehler, 'fehler'); return; }
        PMA.reviewSprint = sp.id;
        app().sichern();
        app().gehe('review');
        ui.toast(`Sprint ${sp.nr} abgeschlossen. Velocity: ${r.velocity} Punkte.`, 'ok');
      });
    },

    aufgabeDialog(el) {
      const z = app().z;
      const sp = M.aktiverSprint(z);
      if (!sp) return;
      const a = el.dataset.id ? z.aufgaben.find((x) => x.id === el.dataset.id) : null;
      const stories = M.sprintStories(z, sp.id).filter((s) => s.status !== 'fertig');
      if (!stories.length) { ui.toast('Alle Stories sind abgenommen. Es gibt keine Story mehr für neue Aufgaben.', 'fehler'); return; }
      ui.dialog({
        titel: a ? 'Aufgabe bearbeiten' : 'Aufgabe hinzufügen',
        inhalt: `<div><label class="label" for="d-atitel">Titel</label><input id="d-atitel" name="titel" class="input" value="${e(a ? a.titel : '')}"></div>
          <div><label class="label" for="d-astory">Story</label><select id="d-astory" name="storyId" class="select">${stories.map((s) => `<option value="${s.id}"${a && a.storyId === s.id ? ' selected' : ''}>${e(s.titel)}</option>`).join('')}</select></div>
          <div class="grid gap-3 sm:grid-cols-2"><div><label class="label" for="d-aper">Verantwortlich</label>${personSelect(z, 'personId', a && a.personId, 'Offen').replace('<select ', '<select id="d-aper" ')}</div>
            <div><label class="label" for="d-astd">Aufwand in Stunden</label><input id="d-astd" name="stunden" type="number" min="0.5" max="99" step="0.5" class="input" value="${e(a && a.stunden ? a.stunden : '')}"></div>
            <div><label class="label" for="d-aprio">Priorität</label><select id="d-aprio" name="prioritaet" class="select">${M.PRIORITAETEN.map((p) => `<option value="${p}"${(a && a.prioritaet ? a.prioritaet : 'mittel') === p ? ' selected' : ''}>${p[0].toUpperCase() + p.slice(1)}</option>`).join('')}</select></div>
            <div><label class="label" for="d-afaellig">Fällig am</label><input id="d-afaellig" name="faellig" type="date" class="input" value="${e(a && a.faellig ? a.faellig : '')}"></div></div>
          <div><label class="label" for="d-abesch">Beschreibung</label><textarea id="d-abesch" name="beschreibung" rows="2" class="textarea">${e(a && a.beschreibung ? a.beschreibung : '')}</textarea></div>
          <div><label class="label" for="d-acheck">Checkliste</label><textarea id="d-acheck" name="checkliste" rows="3" class="textarea" placeholder="Ein Punkt je Zeile">${e(ui.checklisteText(a && a.checkliste))}</textarea>
            <p class="hilfe">Ein Punkt je Zeile; erledigte Punkte beginnen mit [x].</p></div>`,
        extra: a ? `<button type="button" class="btn btn-gefahr mr-auto" data-aktion="aufgabeLoeschenDialog" data-id="${a.id}">Löschen</button>` : '',
        onSubmit(fd) {
          const r = M.aufgabeSpeichern(z, { id: a && a.id, storyId: fd.get('storyId'), titel: fd.get('titel'), personId: fd.get('personId'), stunden: fd.get('stunden'),
            prioritaet: fd.get('prioritaet'), faellig: fd.get('faellig'), beschreibung: fd.get('beschreibung'), checkliste: ui.checklisteAusText(fd.get('checkliste')) });
          if (!r.ok) return r.fehler;
          app().sichern();
          app().zeichne();
        },
      });
    },
    aufgabeLoeschenDialog(el) { ui.schliesse(); app().tu((z) => M.aufgabeLoeschen(z, el.dataset.id)); },

    abnahmeDialog(el) {
      const z = app().z;
      const s = M.story(z, el.dataset.id);
      if (!s) return;
      if (!M.storyAbnehmbar(z, s)) { ui.toast('Abnehmen geht erst, wenn alle Aufgaben der Story erledigt sind.', 'fehler'); return; }
      const punkte = s.akzeptanz.map((t) => ['Akzeptanzkriterium', t]).concat(z.projekt.dod.map((t) => ['Definition of Done', t]));
      ui.dialog({
        titel: `Story abnehmen: ${s.titel}`, knopf: 'Story abnehmen', ohneFokus: true,
        inhalt: `<p class="text-sm text-leise">Der Product Owner prüft das Ergebnis. Erst wenn alles erfüllt ist, gilt die Story als fertig und zählt zur Velocity.</p>
          <ul class="space-y-2">${punkte.map(([art, t], i) => `<li><label class="flex cursor-pointer items-start gap-2 text-sm"><input type="checkbox" name="p${i}" class="mt-1 h-4 w-4 accent-wein"><span>${e(t)} <span class="text-xs text-leise">(${art})</span></span></label></li>`).join('')}</ul>`,
        onSubmit(fd) {
          if (punkte.some((_, i) => !fd.get(`p${i}`))) return 'Bitte bestätige jeden Punkt. Sonst ist die Story nicht fertig.';
          const r = M.abnehmen(z, s.id);
          if (!r.ok) return r.fehler;
          app().sichern();
          app().zeichne();
          ui.toast('Story abgenommen. Der Burndown ist gesunken.', 'ok');
        },
      });
    },
    abnahmeZurueck: (el) => app().tu((z) => M.abnahmeZuruecknehmen(z, el.dataset.id)),

    hindernisDialog() {
      const z = app().z;
      const sp = M.aktiverSprint(z);
      ui.dialog({
        titel: 'Hindernis melden', knopf: 'Melden',
        inhalt: `<div><label class="label" for="d-htext">Was blockiert die Arbeit?</label><textarea id="d-htext" name="text" rows="3" class="textarea" placeholder="Zum Beispiel: Testserver nicht erreichbar"></textarea></div>
          <div><label class="label" for="d-hper">Wer meldet es?</label>${personSelect(z, 'personId', '', 'Niemand angegeben').replace('<select ', '<select id="d-hper" ')}</div>`,
        onSubmit(fd) {
          const r = M.hindernisMelden(z, sp.id, fd.get('text'), fd.get('personId'));
          if (!r.ok) return r.fehler;
          app().sichern();
          app().zeichne();
        },
      });
    },
    hindernisLoesen(el) {
      const sp = M.aktiverSprint(app().z);
      const h = sp && sp.hindernisse.find((x) => x.id === el.dataset.id);
      if (h) { h.geloest = true; app().sichern(); app().zeichne(); ui.toast('Hindernis gelöst.', 'ok'); }
    },

    /* ---------- Daily Scrum ---------- */
    dailyDialog(el) {
      const z = app().z;
      const sp = M.aktiverSprint(z);
      if (!sp) return;
      const tag = Number(el.dataset.tag);
      const heute = sp.daily[tag] || {};
      const darfSchreiben = M.darf(app().rolle, 'dailyEintragen');
      const nexus = M.istNexus(z);
      const devs = M.entwickler(z).slice().sort((a, b) => z.teams.findIndex((x) => x.id === a.teamId) - z.teams.findIndex((x) => x.id === b.teamId));
      const offeneAbh = z.abhaengigkeiten.filter((a) => { const v = M.story(z, a.von); return v && v.sprintId === sp.id && M.offeneVoraussetzungen(z, a.von).some((x) => x.id === a.auf); });
      const nexusDaily = `<fieldset class="rounded-md border border-wein/30 bg-wein-hauch p-3"><legend class="px-1 font-medium text-wein">Nexus Daily Scrum (Vertreter:innen der Teams)</legend>
        ${offeneAbh.length ? `<ul class="mb-2 list-disc space-y-0.5 pl-5 text-sm">${offeneAbh.map((a) => `<li>„${e(M.story(z, a.von).titel)}“ wartet auf „${e(M.story(z, a.auf).titel)}“ ${ui.teamChip(z, M.story(z, a.auf).teamId)}</li>`).join('')}</ul>` : '<p class="mb-2 text-sm text-leise">Zurzeit wartet keine Story auf eine Voraussetzung.</p>'}
        <label class="label" for="dy-nexus">Integration und teamübergreifende Themen</label><textarea id="dy-nexus" name="nexus|heute" rows="2" class="textarea"${darfSchreiben ? '' : ' disabled'}>${e((heute.nexus || {}).heute || '')}</textarea></fieldset>`;
      timer = { id: 0, rest: 900 };
      ui.dialog({
        titel: `Daily Scrum: Tag ${tag} (${ui.tagDatum(sp, tag)})`, breit: '48rem', knopf: 'Speichern', ohneFokus: true,
        extra: tag === sp.tag ? `<span class="mr-auto flex items-center gap-2 text-sm"><span id="timer" class="font-mono text-lg font-semibold text-tinte" aria-live="off">15:00</span>
          <button type="button" class="btn btn-rand btn-klein" data-aktion="timerUmschalten">Start / Pause</button></span>` : '',
        inhalt: `<p class="text-sm text-leise">Jede:r Entwickler:in beantwortet kurz drei Fragen. Es ist ein Gespräch des Teams, kein Statusbericht an die Leitung. Zeitrahmen: 15 Minuten.${darfSchreiben ? '' : ' In deiner Rolle kannst du zuhören; eintragen dürfen die Entwickler:innen.'}</p>
          ${nexus ? nexusDaily : ''}
          ${devs.map((d, i) => {
            const x = heute[d.id] || {};
            const feld = (k, t) => `<div><label class="label" for="dy-${i}-${k}">${t}</label><textarea id="dy-${i}-${k}" name="${d.id}|${k}" rows="2" class="textarea"${darfSchreiben ? '' : ' disabled'}>${e(x[k] || '')}</textarea></div>`;
            return `<fieldset class="rounded-md border border-linie p-3"><legend class="px-1 font-medium text-tinte">${e(d.name)}${nexus ? ` · ${e((M.team(z, d.teamId) || { name: 'ohne Team' }).name)}` : ''}</legend>
              <div class="grid gap-2 md:grid-cols-3">${feld('gestern', 'Was habe ich erledigt?')}${feld('heute', 'Was mache ich als Nächstes?')}${feld('hindernis', 'Was hindert mich?')}</div></fieldset>`;
          }).join('')}`,
        onSubmit(fd) {
          if (!darfSchreiben) return;
          if (nexus) M.dailyEintrag(z, sp.id, tag, 'nexus', 'heute', String(fd.get('nexus|heute') || '').trim());
          devs.forEach((d) => {
            const vorher = ((sp.daily[tag] || {})[d.id] || {}).hindernis || '';
            ['gestern', 'heute', 'hindernis'].forEach((k) => M.dailyEintrag(z, sp.id, tag, d.id, k, String(fd.get(`${d.id}|${k}`) || '').trim()));
            const neu = String(fd.get(`${d.id}|hindernis`) || '').trim();
            if (neu && neu !== vorher) M.hindernisMelden(z, sp.id, neu, d.id);
          });
          app().sichern();
          app().zeichne();
          ui.toast('Daily Scrum festgehalten. Neue Hindernisse stehen rechts.', 'ok');
        },
      });
    },
    timerUmschalten() {
      if (timer.id) { clearInterval(timer.id); timer.id = 0; return; }
      timer.id = setInterval(() => {
        timer.rest -= 1;
        const feld = document.getElementById('timer');
        if (!feld) { clearInterval(timer.id); timer.id = 0; return; }
        const m = Math.floor(Math.max(timer.rest, 0) / 60);
        const s = Math.max(timer.rest, 0) % 60;
        feld.textContent = `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
        feld.classList.toggle('text-rot', timer.rest <= 60);
        if (timer.rest === 0) { clearInterval(timer.id); timer.id = 0; ui.toast('15 Minuten sind um. Das Daily Scrum ist beendet.', 'hinweis'); }
      }, 1000);
    },
  });

  function schiebe(id, richtung) {
    const z = app().z;
    const a = z.aufgaben.find((x) => x.id === id);
    if (!a) return;
    const ziel = M.PHASEN_FOLGE[M.PHASEN_FOLGE.indexOf(a.phase) + richtung];
    if (ziel) app().tu((zz) => M.aufgabeVerschieben(zz, id, ziel));
  }

  /* ---------- Drag & Drop ---------- */
  let gezogen = null;
  document.addEventListener('dragstart', (ev) => {
    const k = ev.target.closest && ev.target.closest('[data-aufgabe]');
    if (!k) return;
    if (!M.darf(app().rolle, 'aufgabeBewegen')) { ev.preventDefault(); ui.toast(`Aufgaben verschieben dürfen: ${M.wer('aufgabeBewegen')}.`, 'hinweis'); return; }
    gezogen = k.dataset.aufgabe;
    k.classList.add('zieht');
    ev.dataTransfer.effectAllowed = 'move';
    ev.dataTransfer.setData('text/plain', gezogen);
  });
  document.addEventListener('dragend', (ev) => {
    if (ev.target.classList) ev.target.classList.remove('zieht');
    document.querySelectorAll('.spalte.ziel').forEach((s) => s.classList.remove('ziel'));
    gezogen = null;
  });
  document.addEventListener('dragover', (ev) => {
    const s = ev.target.closest && ev.target.closest('[data-spalte]');
    if (!s || !gezogen) return;
    ev.preventDefault();
    document.querySelectorAll('.spalte.ziel').forEach((x) => { if (x !== s) x.classList.remove('ziel'); });
    s.classList.add('ziel');
  });
  document.addEventListener('drop', (ev) => {
    const s = ev.target.closest && ev.target.closest('[data-spalte]');
    if (!s || !gezogen) return;
    ev.preventDefault();
    const id = gezogen;
    gezogen = null;
    app().tu((z) => M.aufgabeVerschieben(z, id, s.dataset.spalte));
  });

  document.getElementById('dlg').addEventListener('close', () => { if (timer.id) { clearInterval(timer.id); timer.id = 0; } });
})(typeof self !== 'undefined' ? self : this);
