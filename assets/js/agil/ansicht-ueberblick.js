/* PM-Agile – Scrum-Überblick: Rollen, Events und Artefakte mit dem Stand des aktuellen Sprints. */
(function (root) {
  'use strict';
  const PMA = root.PMA;
  const M = PMA.modell;
  const ui = PMA.ui;
  const { e, btn } = ui;
  const app = () => PMA.app;

  const AKTION_TEXT = {
    projektBearbeiten: 'Vision, Ziel und Definition of Done pflegen',
    teamVerwalten: 'Das Team zusammenstellen',
    epicVerwalten: 'Epics anlegen und ändern',
    storyVerwalten: 'Stories anlegen und im Product Backlog ordnen',
    schaetzen: 'Stories im Planning Poker schätzen',
    sprintVerwalten: 'Sprints anlegen, starten und abschließen',
    sprintBacklog: 'Stories ins Sprint Backlog übernehmen und Aufgaben anlegen',
    sprintZiel: 'Das Sprintziel formulieren',
    aufgabeBewegen: 'Aufgaben auf dem Board bearbeiten und verschieben',
    dailyEintragen: 'Im Daily Scrum eintragen',
    hindernisMelden: 'Hindernisse melden',
    hindernisLoesen: 'Hindernisse beseitigen',
    storyAbnehmen: 'Stories abnehmen',
    feedback: 'Feedback im Sprint Review geben',
    retro: 'An der Retrospektive mitwirken',
    eventAbhaken: 'Events als durchgeführt markieren',
  };

  const ROLLEN_INFO = {
    po: ['Maximiert den Wert des Produkts', ['Pflegt und ordnet das Product Backlog', 'Formuliert Produktziel und Akzeptanzkriterien', 'Entscheidet, ob eine Story abgenommen wird']],
    sm: ['Sorgt dafür, dass Scrum verstanden und gelebt wird', ['Moderiert die Events und achtet auf den Zeitrahmen', 'Räumt Hindernisse aus dem Weg', 'Coacht das Team, bestimmt aber nicht die Arbeit']],
    dev: ['Liefert in jedem Sprint ein nutzbares Inkrement', ['Schätzt die Stories und wählt, wie viel in den Sprint passt', 'Zerlegt Stories in Aufgaben und organisiert sich selbst', 'Hält die Definition of Done ein']],
    stake: ['Gehört nicht zum Scrum Team', ['Gibt im Sprint Review Feedback', 'Hat Interessen und Anforderungen, entscheidet aber nicht über die Reihenfolge', 'Wendet sich mit Wünschen an den Product Owner']],
  };

  /* Nexus benennt die Events um und ergänzt, was sich im Mehrteam-Betrieb ändert. */
  const NEXUS_EVENTS = {
    refinement: { titel: 'Cross-Team Refinement', wer: 'Product Owner, Vertreter:innen aller Teams', ergebnis: 'Teamzuordnung und erkannte Abhängigkeiten',
      zweck: 'Die Teams verfeinern gemeinsam das Product Backlog, ordnen Stories Teams zu und machen Abhängigkeiten sichtbar.' },
    planning: { titel: 'Nexus Sprint Planning', wer: 'Vertreter:innen aller Teams, danach jedes Team', ergebnis: 'Nexus-Sprintziel und Nexus Sprint Backlog',
      zweck: 'Die Teams stimmen Reihenfolge und Abhängigkeiten ab. Danach plant jedes Team seinen Sprint. Das Ganze ergibt ein Nexus-Sprintziel.' },
    daily: { titel: 'Nexus Daily Scrum', wer: 'Vertreter:innen der Teams, davor die Dailys der Teams', ergebnis: 'Transparenz über Integration und Abhängigkeiten',
      zweck: 'Vertreter:innen prüfen, ob die Integration in Gefahr ist, und sorgen dafür, dass offene Themen in die Daily Scrums der Teams gelangen.' },
    review: { titel: 'Nexus Sprint Review', wer: 'Alle Teams und Stakeholder', ergebnis: 'Feedback zum integrierten Inkrement',
      zweck: 'Ein gemeinsames Review des integrierten Inkrements aller Teams, kein Review je Team.' },
    retro: { titel: 'Nexus Sprint Retrospektive', wer: 'Vertreter:innen, dann jedes Team, dann wieder Vertreter:innen', ergebnis: 'Sichtbare Maßnahmen für alle Teams',
      zweck: 'Dreiteilig: teamübergreifende Themen sammeln, Team-Retrospektiven halten, gemeinsame Maßnahmen festlegen.' },
  };

  const VERGLEICH = [
    ['Teams', 'Ein Scrum Team (etwa 10 Personen oder weniger)', '3 bis 9 Scrum Teams, ein Produkt'],
    ['Product Backlog', 'Ein Product Backlog, ein Product Owner', 'Weiterhin genau ein Product Backlog und ein Product Owner'],
    ['Zusätzliche Rolle', 'Keine', 'Nexus Integration Team (Product Owner, Scrum Master, Teamvertreter:innen)'],
    ['Planung', 'Sprint Planning des Teams', 'Nexus Sprint Planning, danach Planung je Team'],
    ['Refinement', 'Backlog Refinement im Team', 'Cross-Team Refinement mit Teamzuordnung und Abhängigkeiten'],
    ['Daily', 'Ein Daily Scrum', 'Daily je Team plus Nexus Daily Scrum'],
    ['Ergebnis', 'Ein Inkrement', 'Ein integriertes Inkrement aller Teams'],
    ['Review und Retro', 'Je ein Review und eine Retro', 'Ein Nexus Review; Retro in drei Teilen'],
    ['Hauptproblem', 'Wertschöpfung und Selbstorganisation', 'Abhängigkeiten und Integration zwischen den Teams'],
  ];

  function eventDefinitionen(z, sp) {
    const tr = M.zeitrahmen(z.projekt.sprintDauer);
    const tage = sp ? Object.keys(sp.daily).filter((t) => Object.values(sp.daily[t]).some((x) => x.gestern || x.heute || x.hindernis)).length : 0;
    return [
      { k: 'sprint', titel: 'Der Sprint', dauer: `${z.projekt.sprintDauer / 5} ${z.projekt.sprintDauer === 5 ? 'Woche' : 'Wochen'}`, wer: 'Scrum Team',
        zweck: 'Der feste Rahmen, in dem alle anderen Events stattfinden und ein nutzbares Inkrement entsteht.', ergebnis: 'Inkrement', ziel: 'board',
        stand: sp ? (sp.status === 'aktiv' ? `läuft, Tag ${sp.tag} von ${sp.dauer}` : sp.status === 'geplant' ? 'geplant' : 'abgeschlossen') : null },
      { k: 'refinement', titel: 'Backlog Refinement', dauer: 'laufend, höchstens 10 % der Kapazität', wer: 'Product Owner, Entwickler:innen', ergebnis: 'Verfeinertes Product Backlog',
        zweck: 'Stories werden geklärt, geteilt und geschätzt. Dies ist eine Tätigkeit, kein offizielles Scrum-Event.', ziel: 'backlog', abhaken: true, getan: sp && sp.events.refinement },
      { k: 'planning', titel: 'Sprint Planning', dauer: `höchstens ${tr.planning}`, wer: 'Scrum Team', ergebnis: 'Sprintziel und Sprint Backlog',
        zweck: 'Das Team plant, was im Sprint geliefert wird und wie die Arbeit gelingt.', ziel: 'planning', getan: sp && sp.events.planning },
      { k: 'daily', titel: 'Daily Scrum', dauer: tr.daily, wer: 'Entwickler:innen', ergebnis: 'Plan für die nächsten 24 Stunden',
        zweck: 'Fortschritt zum Sprintziel prüfen und die Arbeit des Tages abstimmen.', ziel: 'board', stand: sp ? `${tage} Daily-Einträge in diesem Sprint` : null, getan: tage > 0 },
      { k: 'review', titel: 'Sprint Review', dauer: `höchstens ${tr.review}`, wer: 'Scrum Team und Stakeholder', ergebnis: 'Angepasstes Product Backlog',
        zweck: 'Das Ergebnis des Sprints prüfen und mit den Stakeholdern besprechen, was als Nächstes zählt.', ziel: 'review', abhaken: true, getan: sp && sp.events.review },
      { k: 'retro', titel: 'Sprint Retrospektive', dauer: `höchstens ${tr.retro}`, wer: 'Scrum Team', ergebnis: 'Maßnahmen zur Verbesserung',
        zweck: 'Die eigene Zusammenarbeit verbessern: Menschen, Beziehungen, Prozesse und Werkzeuge.', ziel: 'review', abhaken: true, getan: sp && sp.events.retro },
    ];
  }

  PMA.ansichten.ueberblick = {
    render() {
      const z = app().z;
      const sp = M.aktuellerSprint(z) || z.sprints[z.sprints.length - 1] || null;
      const nexus = M.istNexus(z);
      const events = eventDefinitionen(z, sp).map((ev) => (nexus && NEXUS_EVENTS[ev.k] ? Object.assign({}, ev, NEXUS_EVENTS[ev.k]) : ev));
      return `
        ${ui.info(nexus ? 'Nexus auf einer Seite' : 'Scrum auf einer Seite', `${nexus ? 'Nexus ist <strong>Scrum für mehrere Teams</strong>: Die Regeln von Scrum gelten weiter, dazu kommen das Nexus Integration Team, Cross-Team Refinement und das integrierte Inkrement. ' : ''}Scrum besteht aus drei <strong>Rollen</strong>, fünf <strong>Events</strong> und drei <strong>Artefakten</strong>, jedes mit einer Verpflichtung. Hier siehst du alles zusammen, mit dem Stand des aktuellen Sprints. Über „Ich handle als“ oben rechts probierst du aus, was jede Rolle in dieser App tun darf.`)}
        <h2 class="mb-3 text-xl font-semibold">Rollen</h2>
        <div class="mb-8 grid gap-4 md:grid-cols-2 xl:grid-cols-4">${Object.entries(M.ROLLEN).map(([r, name]) => {
          const [kern, punkte] = ROLLEN_INFO[r];
          const aktionen = Object.keys(M.RECHTE).filter((a) => M.RECHTE[a].includes(r));
          return `<article class="panel"><div class="panel-koerper">
            <h3 class="text-lg font-semibold">${e(name)}</h3><p class="mt-0.5 text-sm text-leise">${e(kern)}</p>
            <p class="mt-2 text-sm font-medium text-tinte">${z.personen.filter((p) => p.rolle === r).map((p) => e(p.name)).join(', ') || 'unbesetzt'}</p>
            <ul class="mt-3 list-disc space-y-1 pl-5 text-sm">${punkte.map((t) => `<li>${e(t)}</li>`).join('')}</ul>
            <details class="mt-3 text-sm"><summary class="cursor-pointer font-medium text-wein focus-visible:outline-2 focus-visible:outline-wein">In dieser App erlaubt</summary>
              <ul class="mt-1 list-disc space-y-0.5 pl-5 text-leise">${aktionen.map((a) => `<li>${e(AKTION_TEXT[a])}</li>`).join('')}</ul></details>
          </div></article>`;
        }).join('')}</div>

        ${nexus ? `<article class="panel mb-8 border-t-4 border-t-wein"><div class="panel-koerper"><h3 class="text-lg font-semibold">Nexus Integration Team (NIT)</h3>
          <p class="mt-0.5 text-sm text-leise">Sorgt dafür, dass aus der Arbeit mehrerer Teams ein integriertes Inkrement wird.</p>
          <p class="mt-2 text-sm font-medium text-tinte">${z.personen.filter((p) => p.rolle === 'po' || p.rolle === 'sm' || p.nit).map((p) => e(p.name)).join(', ')}</p>
          <ul class="mt-3 list-disc space-y-1 pl-5 text-sm"><li>Besteht aus Product Owner, Scrum Master und je einer Vertretung der Teams</li><li>Macht Abhängigkeiten sichtbar und hilft, sie aufzulösen</li><li>Achtet auf eine gemeinsame Definition of Done und eine lauffähige Integration</li><li>Arbeitet selbst nicht an Stories, sondern unterstützt die Teams</li></ul></div></article>` : ''}
        <h2 class="mb-1 text-xl font-semibold">Events</h2>
        <p class="mb-3 text-sm text-leise">${sp ? `Stand von Sprint ${sp.nr}.` : 'Noch kein Sprint angelegt.'} Die Zeitrahmen sind Obergrenzen und gelten für ${z.projekt.sprintDauer / 5} Wochen Sprintlänge.</p>
        <div class="mb-8 grid gap-4 md:grid-cols-2 xl:grid-cols-3">${events.map((ev) => `<article class="panel"><div class="panel-koerper flex h-full flex-col">
          <div class="flex items-start gap-2"><h3 class="mr-auto text-lg font-semibold">${e(ev.titel)}</h3>${ev.getan ? '<span class="badge badge-gruen">erledigt</span>' : ev.stand ? `<span class="badge badge-blau">${e(ev.stand)}</span>` : ''}</div>
          <p class="mt-1 text-sm">${e(ev.zweck)}</p>
          <dl class="mt-3 space-y-1 text-sm"><div class="flex gap-2"><dt class="w-24 shrink-0 text-leise">Dauer</dt><dd>${e(ev.dauer)}</dd></div>
            <div class="flex gap-2"><dt class="w-24 shrink-0 text-leise">Wer</dt><dd>${e(ev.wer)}</dd></div>
            <div class="flex gap-2"><dt class="w-24 shrink-0 text-leise">Ergebnis</dt><dd>${e(ev.ergebnis)}</dd></div></dl>
          <div class="mt-4 flex flex-wrap gap-2 pt-1">${btn('Öffnen', 'gehe', { klasse: 'btn-rand btn-klein', daten: { ziel: ev.ziel } })}
            ${ev.abhaken && sp ? btn(ev.getan ? 'Zurücksetzen' : 'Als durchgeführt markieren', 'eventUmschalten', { recht: 'eventAbhaken', klasse: 'btn-rand btn-klein', daten: { event: ev.k, sprint: sp.id } }) : ''}</div>
        </div></article>`).join('')}</div>

        <h2 class="mb-3 text-xl font-semibold">Artefakte und ihre Verpflichtung</h2>
        <div class="grid gap-4 md:grid-cols-3">
          ${[
            ['Product Backlog', 'Produktziel', z.projekt.ziel, nexus ? 'Ein gemeinsames Product Backlog für alle Teams, geordnet nach Wert.' : 'Alles, was das Produkt braucht, geordnet nach Wert.'],
            [nexus ? 'Nexus Sprint Backlog' : 'Sprint Backlog', nexus ? 'Nexus-Sprintziel' : 'Sprintziel', sp ? sp.ziel : '', nexus ? 'Die Sprint Backlogs aller Teams, mit sichtbaren Abhängigkeiten.' : 'Die gewählten Stories plus der Plan, sie zu liefern.'],
            [nexus ? 'Integriertes Inkrement' : 'Inkrement', 'Definition of Done', z.projekt.dod.join('; '), nexus ? 'Die gesamte Arbeit aller Teams, integriert und nach gemeinsamer Definition of Done fertig.' : 'Ein nutzbarer Schritt zum Produktziel, der die Definition of Done erfüllt.'],
          ].map(([t, v, wert, text]) => `<article class="panel"><div class="panel-koerper"><h3 class="text-lg font-semibold">${t}</h3><p class="mt-1 text-sm">${text}</p>
            <p class="mt-3 text-xs text-leise">Verpflichtung: ${v}</p><p class="mt-0.5 text-sm text-tinte">${e(wert) || '<span class="text-leise">noch offen</span>'}</p></div></article>`).join('')}
        </div>

        <h2 class="mt-8 mb-3 text-xl font-semibold">Scrum Standard und Nexus im Vergleich</h2>
        <div class="panel overflow-x-auto"><table class="w-full min-w-[40rem] text-left text-sm"><thead class="bg-papier text-xs text-leise"><tr><th class="p-3 font-medium"></th>
          <th class="p-3 font-medium ${nexus ? '' : 'text-wein'}">Scrum Standard${nexus ? '' : ' (dieses Projekt)'}</th><th class="p-3 font-medium ${nexus ? 'text-wein' : ''}">Nexus${nexus ? ' (dieses Projekt)' : ''}</th></tr></thead>
          <tbody class="divide-y divide-linie">${VERGLEICH.map(([k, a, b]) => `<tr><th class="p-3 align-top font-medium text-tinte">${k}</th><td class="p-3 align-top ${nexus ? '' : 'bg-wein-hauch/50'}">${e(a)}</td><td class="p-3 align-top ${nexus ? 'bg-wein-hauch/50' : ''}">${e(b)}</td></tr>`).join('')}</tbody></table></div>`;
    },
  };
})(typeof self !== 'undefined' ? self : this);
