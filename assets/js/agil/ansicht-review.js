/* PM-Agile – Sprint Review, Retrospektive und Velocity. */
(function (root) {
  'use strict';
  const PMA = root.PMA;
  const M = PMA.modell;
  const ui = PMA.ui;
  const { e, btn } = ui;
  const app = () => PMA.app;

  let retroTeam = '';
  const alleMassnahmen = (s) => s.retro.massnahmen.concat(...Object.values(s.teamRetro || {}).map((r) => r.massnahmen));

  const personName = (z, id) => (M.person(z, id) || { name: 'Niemand angegeben' }).name;

  function gewaehlterSprint(z) {
    if (z.sprints.length === 0) return null;
    const gewaehlt = PMA.reviewSprint && M.sprint(z, PMA.reviewSprint);
    if (gewaehlt) return gewaehlt;
    const geschlossen = z.sprints.filter((s) => s.status === 'abgeschlossen');
    return geschlossen[geschlossen.length - 1] || M.aktiverSprint(z) || z.sprints[z.sprints.length - 1];
  }

  function velocityDiagramm(z) {
    const fertig = z.sprints.filter((s) => s.status === 'abgeschlossen');
    if (!fertig.length) return '<p class="text-sm text-leise">Die Velocity erscheint nach dem ersten abgeschlossenen Sprint.</p>';
    const max = Math.max(...fertig.map((s) => Math.max(s.zusage || 0, s.velocity || 0)), 1);
    return `<div class="flex items-end gap-4" style="height:9rem" role="img" aria-label="Velocity je Sprint: ${fertig.map((s) => `Sprint ${s.nr} ${s.velocity} von ${s.zusage} Punkten`).join(', ')}">${fertig.map((s) => `
      <div class="flex h-full flex-1 flex-col items-center justify-end gap-1"><div class="flex w-full flex-1 items-end justify-center gap-1">
        <div class="w-1/3 rounded-t-sm bg-spalte" style="height:${((s.zusage || 0) / max) * 100}%" title="Zugesagt: ${s.zusage}"></div>
        <div class="w-1/3 rounded-t-sm bg-wein" style="height:${((s.velocity || 0) / max) * 100}%" title="Erreicht: ${s.velocity}"></div></div>
        <span class="text-xs text-leise">Sprint ${s.nr}</span><span class="text-sm font-semibold text-tinte">${s.velocity}</span></div>`).join('')}</div>
      <p class="mt-2 flex gap-4 text-xs text-leise"><span class="flex items-center gap-1.5"><span class="inline-block h-2.5 w-2.5 bg-spalte"></span>zugesagt</span><span class="flex items-center gap-1.5"><span class="inline-block h-2.5 w-2.5 bg-wein"></span>erreicht (Velocity)</span></p>`;
  }

  function retroSpalte(z, sp, schluessel, titel, hilfe, teamId) {
    const liste = M.retroSpeicher(sp, teamId)[schluessel];
    const massnahme = schluessel === 'massnahmen';
    return `<section class="rounded-lg bg-spalte p-3"><h4 class="font-semibold text-tinte">${titel}</h4><p class="text-xs text-leise">${hilfe}</p>
      <ul class="mt-2 space-y-2">${liste.map((x) => `<li class="rounded-md border border-linie bg-flaeche p-2.5 text-sm">
        ${massnahme ? `<label class="flex cursor-pointer items-start gap-2"><input type="checkbox" class="mt-1 h-4 w-4 accent-wein" data-aenderung="massnahmeErledigt" data-id="${x.id}"${x.erledigt ? ' checked' : ''}><span class="${x.erledigt ? 'text-leise line-through' : ''}">${e(x.text)}</span></label>
          <div class="mt-1.5 flex items-center gap-2 pl-6"><label class="sr-only" for="m-${x.id}">Verantwortlich</label>
            <select id="m-${x.id}" class="select h-8 text-xs" data-aenderung="massnahmePerson" data-id="${x.id}"><option value="">Wer kümmert sich?</option>${z.personen.map((p) => `<option value="${p.id}"${x.personId === p.id ? ' selected' : ''}>${e(p.name)}</option>`).join('')}</select></div>` : e(x.text)}</li>`).join('') || '<li class="px-1 py-2 text-xs text-leise">Noch nichts notiert.</li>'}</ul>
      <form class="mt-2 flex gap-2" data-formular="retroNeu" data-recht="retro" data-spalte="${schluessel}" data-team="${teamId || ''}" novalidate>
        <label class="sr-only" for="r-${schluessel}">${titel}</label><input id="r-${schluessel}" name="text" class="input flex-1" placeholder="${massnahme ? 'Konkrete Maßnahme' : 'Notiz hinzufügen'}" autocomplete="off">
        <button type="submit" class="btn btn-rand btn-icon" aria-label="Hinzufügen">+</button></form></section>`;
  }

  PMA.ansichten.review = {
    render() {
      const z = app().z;
      const nexus = M.istNexus(z);
      const kopf = ui.info(nexus ? 'Nexus Sprint Review und Nexus Retrospektive' : 'Sprint Review und Retrospektive', `${nexus ? 'Im Nexus gibt es <em>ein</em> gemeinsames Review für das <strong>integrierte Inkrement</strong> aller Teams, nicht ein Review je Team. Die Retrospektive hat drei Teile: Erst benennen Vertreter:innen teamübergreifende Themen, dann hält jedes Team seine eigene Retrospektive, zuletzt einigen sich die Vertreter:innen auf Maßnahmen, die für alle sichtbar sind. ' : ''}Im <strong>Sprint Review</strong> zeigt das Team das <em>Inkrement</em> den Stakeholdern und sammelt Feedback, das ins Product Backlog einfließt. Es ist ein Arbeitsgespräch, keine Abnahmezeremonie. In der <strong>Retrospektive</strong> schaut das Team auf die eigene Zusammenarbeit: Was lief gut, was soll besser werden, und welche <em>eine</em> konkrete Maßnahme setzen wir im nächsten Sprint um?`);
      const sp = gewaehlterSprint(z);
      if (!sp) return `${kopf}<div class="panel panel-koerper mx-auto max-w-2xl text-center"><h2 class="text-xl font-semibold">Noch kein Sprint</h2><p class="mt-1 text-leise">Review und Retrospektive gehören zu einem Sprint. Plane und starte zuerst einen.</p><div class="mt-3">${btn('Zum Sprint Planning', 'gehe', { klasse: 'btn-primaer', daten: { ziel: 'planning' } })}</div></div>`;
      const tr = M.zeitrahmen(z.projekt.sprintDauer);
      const stories = M.sprintStories(z, sp.id);
      const fertig = stories.filter((s) => s.status === 'fertig');
      const nichtFertig = sp.status === 'abgeschlossen' ? (sp.nichtErledigt || []) : stories.filter((s) => s.status !== 'fertig').map((s) => s.titel);
      const imBacklogFertig = sp.status === 'abgeschlossen' ? z.stories.filter((s) => s.sprintId === sp.id && s.status === 'fertig') : fertig;
      const offeneMassnahmen = z.sprints.filter((s) => s.nr < sp.nr).flatMap((s) => alleMassnahmen(s).filter((m) => !m.erledigt));
      if (retroTeam && !M.team(z, retroTeam)) retroTeam = '';
      const retroTabs = nexus ? `<div class="flex flex-wrap gap-2" role="group" aria-label="Ebene der Retrospektive">${[['', 'Nexus (alle Teams)']].concat(z.teams.map((tm) => [tm.id, tm.name])).map(([id, name]) => `<button type="button" class="btn btn-klein ${retroTeam === id ? 'btn-primaer' : 'btn-rand'}" data-aktion="retroEbene" data-team="${id}" aria-pressed="${retroTeam === id}">${e(name)}</button>`).join('')}</div>
        <p class="text-sm text-leise">${retroTeam ? 'Teil 2: Das Team reflektiert seine eigene Zusammenarbeit.' : 'Teil 1 und 3: Vertreter:innen sammeln teamübergreifende Themen und legen gemeinsame Maßnahmen fest.'}</p>` : '';
      const spFolge = sp.status === 'abgeschlossen' && z.sprints[z.sprints.length - 1].id === sp.id;
      return `${kopf}
        <div class="mb-4 flex flex-wrap items-center gap-3"><h2 class="mr-auto text-xl font-semibold">Review &amp; Retrospektive</h2>
          <label class="flex items-center gap-2 text-sm text-leise" for="rv-sprint">Sprint
            <select id="rv-sprint" class="select w-72" data-aenderung="reviewWahl">${z.sprints.map((s) => `<option value="${s.id}"${s.id === sp.id ? ' selected' : ''}>Sprint ${s.nr} (${s.status === 'aktiv' ? 'läuft' : s.status === 'geplant' ? 'geplant' : 'abgeschlossen'})</option>`).join('')}</select></label></div>
        <div class="grid gap-4 xl:grid-cols-[1fr_20rem]">
          <div class="space-y-4">
            <section class="panel"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">${nexus ? 'Nexus Sprint Review' : 'Sprint Review'}</h3><span class="text-sm text-leise">Zeitrahmen höchstens ${tr.review}</span>
              ${sp.events.review ? '<span class="badge badge-gruen">durchgeführt</span>' : ''}${btn(sp.events.review ? 'Zurücksetzen' : 'Als durchgeführt markieren', 'eventUmschalten', { recht: 'eventAbhaken', klasse: 'btn-rand btn-klein', daten: { event: 'review', sprint: sp.id } })}</div>
              <div class="panel-koerper space-y-4">
                <div><h4 class="text-sm font-semibold text-leise">Sprintziel</h4><p class="mt-1">${e(sp.ziel) || '<span class="text-leise">Kein Ziel eingetragen.</span>'}</p>
                  <label class="mt-2 flex cursor-pointer items-center gap-2 text-sm"><input type="checkbox" class="h-4 w-4 accent-wein" data-aenderung="zielErreicht" data-recht="feedback"${sp.review.zielErreicht ? ' checked' : ''}> Sprintziel erreicht</label></div>
                ${nexus ? `<div class="rounded-md ${M.integriertesInkrement(z, sp) ? 'bg-gruen-hauch text-gruen' : 'bg-gelb-hauch text-gelb'} px-3 py-2 text-sm font-medium">${M.integriertesInkrement(z, sp) ? 'Integriertes Inkrement: erreicht. Alle Stories sind fertig und integriert.' : 'Integriertes Inkrement: noch nicht erreicht. Zeigt nur, was integriert und fertig ist.'}</div>` : ''}
                <div><h4 class="text-sm font-semibold text-leise">Inkrement: fertige Stories (${imBacklogFertig.length})</h4>
                  <ul class="mt-1 space-y-2">${imBacklogFertig.map((s) => `<li class="rounded-md border border-linie p-2.5"><p class="font-medium text-tinte">${e(s.titel)} <span class="badge badge-gruen">${s.punkte} Punkte</span> ${nexus ? ui.teamChip(z, s.teamId) : ''}</p>
                    ${PMA.hilfe.storyText(s) ? `<p class="text-sm text-leise">${e(PMA.hilfe.storyText(s))}</p>` : ''}</li>`).join('') || '<li class="text-sm text-leise">Noch keine Story abgenommen.</li>'}</ul>
                  ${nichtFertig.length ? `<p class="mt-2 rounded-md bg-gelb-hauch px-3 py-2 text-sm text-gelb">Nicht fertig: ${nichtFertig.map(e).join(', ')}. Das Team zeigt nur, was die Definition of Done erfüllt.</p>` : ''}</div>
                <div><h4 class="text-sm font-semibold text-leise">Feedback der Stakeholder</h4>
                  <ul class="mt-1 space-y-2">${sp.review.feedback.map((f) => `<li class="flex flex-wrap items-center gap-2 rounded-md border border-linie p-2.5 text-sm"><span class="mr-auto"><span class="text-xs text-leise">${e(personName(z, f.von))}</span><br>${e(f.text)}</span>
                    ${f.uebernommen ? '<span class="badge badge-gruen">im Backlog</span>' : btn('Ins Backlog', 'feedbackAlsStory', { recht: 'storyVerwalten', klasse: 'btn-rand btn-klein', daten: { id: f.id, sprint: sp.id }, titel: 'Der Product Owner nimmt es als Story ins Product Backlog auf' })}</li>`).join('') || '<li class="text-sm text-leise">Noch kein Feedback.</li>'}</ul>
                  <form class="mt-2 grid gap-2 sm:grid-cols-[12rem_1fr_auto]" data-formular="feedbackNeu" data-recht="feedback" data-sprint="${sp.id}" novalidate>
                    <label class="sr-only" for="fb-von">Von</label><select id="fb-von" name="von" class="select">${z.personen.filter((p) => p.rolle === 'stake' || p.rolle === 'po').map((p) => `<option value="${p.id}">${e(p.name)}</option>`).join('')}</select>
                    <label class="sr-only" for="fb-text">Feedback</label><input id="fb-text" name="text" class="input" placeholder="Was fällt auf, was fehlt?" autocomplete="off">
                    <button type="submit" class="btn btn-rand">Erfassen</button></form></div>
              </div></section>

            <section class="panel"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">${nexus ? 'Nexus Retrospektive' : 'Retrospektive'}</h3><span class="text-sm text-leise">Zeitrahmen höchstens ${tr.retro}</span>
              ${sp.events.retro ? '<span class="badge badge-gruen">durchgeführt</span>' : ''}${btn(sp.events.retro ? 'Zurücksetzen' : 'Als durchgeführt markieren', 'eventUmschalten', { recht: 'eventAbhaken', klasse: 'btn-rand btn-klein', daten: { event: 'retro', sprint: sp.id } })}</div>
              <div class="panel-koerper space-y-3">
                ${offeneMassnahmen.length ? `<p class="rounded-md bg-gelb-hauch px-3 py-2 text-sm text-gelb">Noch offene Maßnahmen aus früheren Sprints: ${offeneMassnahmen.map((m) => e(m.text)).join('; ')}</p>` : ''}
                ${retroTabs}
                <div class="grid gap-3 lg:grid-cols-3">${retroSpalte(z, sp, 'gut', 'Das lief gut', 'Was wollen wir beibehalten?', retroTeam)}${retroSpalte(z, sp, 'besser', 'Das geht besser', 'Was hat uns gebremst?', retroTeam)}${retroSpalte(z, sp, 'massnahmen', 'Maßnahmen', 'Was ändern wir konkret im nächsten Sprint?', retroTeam)}</div>
              </div></section>
            ${spFolge ? `<div class="panel panel-koerper flex flex-wrap items-center gap-3"><p class="mr-auto"><strong class="text-tinte">Sprint ${sp.nr} ist vollständig abgeschlossen.</strong><br><span class="text-sm text-leise">Der Kreislauf beginnt von vorn: Backlog verfeinern, nächsten Sprint planen.</span></p>
              ${btn('Backlog verfeinern', 'gehe', { klasse: 'btn-rand', daten: { ziel: 'backlog' } })}${btn('Nächsten Sprint planen', 'gehe', { klasse: 'btn-primaer', daten: { ziel: 'planning' } })}</div>` : ''}
          </div>
          <aside class="space-y-4">
            <section class="panel"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">Velocity</h3></div><div class="panel-koerper">${velocityDiagramm(z)}
              <p class="hilfe">Velocity ist die Summe der Story Points aller abgenommenen Stories. Mit ihr plant das Team realistisch, sie ist kein Leistungsvergleich.</p>
              ${nexus ? `<ul class="mt-3 space-y-1 border-t border-linie pt-3 text-sm">${z.teams.map((tm) => `<li class="flex items-center gap-2">${ui.teamChip(z, tm.id)}<span class="ml-auto">${M.teamVelocityDurchschnitt(z, tm.id) != null ? `Ø ${M.teamVelocityDurchschnitt(z, tm.id)} Punkte` : '<span class="text-leise">noch offen</span>'}</span></li>`).join('')}</ul>` : ''}</div></section>
          </aside>
        </div>`;
    },
  };

  Object.assign(PMA.aktionen, {
    reviewWahl(el) { PMA.reviewSprint = el.value; app().zeichne(); },
    zielErreicht(el) { const sp = gewaehlterSprint(app().z); if (sp) { sp.review.zielErreicht = el.checked; app().sichern(); } },
    eventUmschalten(el) {
      const sp = M.sprint(app().z, el.dataset.sprint);
      if (!sp) return;
      sp.events[el.dataset.event] = !sp.events[el.dataset.event];
      app().sichern();
      app().zeichne();
    },
    feedbackNeu(form) {
      const d = Object.fromEntries(new FormData(form));
      app().tu((z) => M.feedbackErfassen(z, form.dataset.sprint, d.von, d.text));
    },
    feedbackAlsStory: (el) => app().tu((z) => M.feedbackAlsStory(z, el.dataset.sprint, el.dataset.id), 'Als Story ins Product Backlog übernommen. Dort fehlen noch Akzeptanzkriterien und Schätzung.'),
    retroEbene(el) { retroTeam = el.dataset.team; app().zeichne(); },
    retroNeu(form) {
      const sp = gewaehlterSprint(app().z);
      const d = Object.fromEntries(new FormData(form));
      app().tu((z) => M.retroNotiz(z, sp.id, form.dataset.spalte, d.text, form.dataset.team || undefined));
    },
    massnahmeErledigt(el) {
      const sp = gewaehlterSprint(app().z);
      const m = alleMassnahmen(sp).find((x) => x.id === el.dataset.id);
      if (m) { m.erledigt = el.checked; app().sichern(); app().zeichne(); }
    },
    massnahmePerson(el) {
      const sp = gewaehlterSprint(app().z);
      const m = alleMassnahmen(sp).find((x) => x.id === el.dataset.id);
      if (m) { m.personId = el.value || null; app().sichern(); }
    },
  });
})(typeof self !== 'undefined' ? self : this);
