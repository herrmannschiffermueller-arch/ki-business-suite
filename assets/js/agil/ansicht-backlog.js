/* PM-Agile – Product Backlog mit Refinement (Story-Maske, Planning Poker, Reihenfolge, Prognose). */
(function (root) {
  'use strict';
  const PMA = root.PMA;
  const M = PMA.modell;
  const ui = PMA.ui;
  const { e, btn } = ui;
  const app = () => PMA.app;

  let filterEpic = '';
  let filterTeam = '';
  const poker = { storyId: null, stimmen: {}, aufgedeckt: false };

  function storyText(s) {
    if (!s.alsEin && !s.moechte) return '';
    return `Als ${s.alsEin || '…'} möchte ich ${s.moechte || '…'}${s.damit ? `, damit ${s.damit}` : ''}.`;
  }
  PMA.hilfe = Object.assign(PMA.hilfe || {}, { storyText });

  function epicChip(z, s) {
    const ep = M.epic(z, s.epicId);
    return ep ? `<span class="badge ${ui.farbe(ep.farbe).chip}">${e(ep.titel)}</span>` : '<span class="badge">ohne Epic</span>';
  }

  PMA.ansichten.backlog = {
    render() {
      const z = app().z;
      const nexus = M.istNexus(z);
      const alle = M.backlog(z);
      const liste = alle.filter((s) => (!filterEpic || s.epicId === filterEpic) && (!nexus || !filterTeam || (filterTeam === '-' ? !s.teamId : s.teamId === filterTeam)));
      const bereit = alle.filter((s) => M.storyBereit(s, nexus).bereit).length;
      const velocity = M.velocityDurchschnitt(z);
      const gesamt = M.punkte(alle);
      const sprints = velocity ? Math.ceil(gesamt / velocity) : null;
      let summe = 0;
      let markiert = false;
      const zeilen = liste.map((s, i) => {
        summe += s.punkte || 0;
        let grenze = '';
        if (velocity && !markiert && summe > velocity && !filterEpic) {
          markiert = true;
          grenze = `<li class="bg-gelb-hauch px-4 py-1.5 text-center text-xs font-medium text-gelb">Ab hier passt wohl nicht mehr in den nächsten Sprint (Ø Velocity ${velocity} Punkte)</li>`;
        }
        const b = M.storyBereit(s, nexus);
        const braucht = z.abhaengigkeiten.filter((a) => a.von === s.id);
        return `${grenze}<li class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
          <span class="w-6 text-right text-sm text-leise" aria-label="Rang">${i + 1}</span>
          <div class="min-w-0 flex-1 basis-64">
            <p class="font-medium text-tinte">${e(s.titel)} ${s.uebertragen ? `<span class="badge badge-gelb" title="Im letzten Sprint nicht fertig geworden">zurück aus Sprint</span>` : ''}</p>
            ${storyText(s) ? `<p class="mt-0.5 text-sm text-leise">${e(storyText(s))}</p>` : ''}
            <p class="mt-1.5 flex flex-wrap items-center gap-1.5">${epicChip(z, s)}${nexus ? ui.teamChip(z, s.teamId) : ''}${s.akzeptanz.length ? `<span class="text-xs text-leise">${s.akzeptanz.length} Akzeptanzkriterien</span>` : '<span class="text-xs text-rot">Keine Akzeptanzkriterien</span>'}</p>
            ${nexus && braucht.length ? `<p class="mt-1 text-xs text-leise">Braucht: ${braucht.map((a) => { const v = M.story(z, a.auf); return `${e(v ? v.titel : '?')}${M.teamUebergreifend(z, a) ? ' <span class="badge badge-gelb">teamübergreifend</span>' : ''}`; }).join(', ')}</p>` : ''}
          </div>
          <div class="flex items-center gap-2">
            ${btn(s.punkte ? `${s.punkte} Punkte` : 'Schätzen', 'pokerOeffnen', { recht: 'schaetzen', klasse: s.punkte ? 'btn-rand btn-klein' : 'btn-rand btn-klein border-wein text-wein', daten: { id: s.id }, titel: 'Planning Poker öffnen' })}
            ${b.bereit ? '<span class="badge badge-gruen" title="Alle Kriterien der Definition of Ready sind erfüllt">Bereit</span>' : `<span class="badge badge-gelb" title="${e('Fehlt: ' + b.fehlt.join(', '))}">Nicht bereit</span>`}
          </div>
          <div class="flex items-center gap-1">
            ${btn('↑', 'storyHoch', { recht: 'storyVerwalten', klasse: 'btn-rand btn-icon', daten: { id: s.id }, label: 'Nach oben' })}
            ${btn('↓', 'storyRunter', { recht: 'storyVerwalten', klasse: 'btn-rand btn-icon', daten: { id: s.id }, label: 'Nach unten' })}
            ${btn('Ändern', 'storyDialog', { recht: 'storyVerwalten', klasse: 'btn-rand btn-klein', daten: { id: s.id } })}
            ${nexus ? btn('Team &amp; Abhängigkeiten', 'refinementDialog', { recht: 'abhaengigkeit', klasse: 'btn-rand btn-klein', daten: { id: s.id }, titel: 'Cross-Team Refinement' }) : ''}
          </div></li>`;
      }).join('');

      return `
        ${ui.info('Product Backlog und Refinement', `Das <strong>Product Backlog</strong> ist die einzige Liste aller Anforderungen, geordnet nach Wert. Der <strong>Product Owner</strong> ist dafür verantwortlich. Im <strong>Backlog Refinement</strong> schärft das Team die obersten Stories: Es ergänzt Akzeptanzkriterien, teilt zu große Stories und schätzt per Planning Poker. Nur Stories, die <em>bereit</em> sind (Kriterien vorhanden, geschätzt, höchstens 13 Punkte), kommen ins Sprint Planning. Story Points schätzen den relativen Aufwand, nicht Stunden.${nexus ? `<br><br><strong>Cross-Team Refinement (Nexus):</strong> Weil mehrere Teams am selben Product Backlog arbeiten, klären sie gemeinsam, <em>welches Team</em> welche Story übernimmt und <em>welche Abhängigkeiten</em> es gibt. Die Teams sollen so geschnitten sein, dass es möglichst wenige Abhängigkeiten gibt. Eine Story ohne Team ist nicht bereit für das Sprint Planning.` : ''}`)}
        <div class="mb-4 grid grid-cols-2 gap-3 ${nexus ? 'md:grid-cols-6' : 'md:grid-cols-5'}">
          ${[['Stories', alle.length], ['Punkte gesamt', gesamt], ['Bereit für den Sprint', `${bereit} von ${alle.length}`], ['Ø Velocity', velocity ? `${velocity} Punkte` : 'noch offen'], ['Prognose', sprints ? `ca. ${sprints} Sprints` : 'nach Sprint 1']].concat(nexus ? [['Ohne Team', alle.filter((s) => !s.teamId).length]] : [])
            .map(([k, v]) => `<div class="panel px-4 py-3"><p class="text-xs text-leise">${k}</p><p class="mt-0.5 text-xl font-semibold text-tinte">${v}</p></div>`).join('')}
        </div>
        <div class="mb-3 flex flex-wrap items-center gap-3">
          <h2 class="mr-auto text-xl font-semibold">Product Backlog</h2>
          <label class="sr-only" for="f-epic">Nach Epic filtern</label>
          <select id="f-epic" class="select w-52" data-aenderung="backlogFilter"><option value="">Alle Epics</option>${z.epics.map((ep) => `<option value="${ep.id}"${filterEpic === ep.id ? ' selected' : ''}>${e(ep.titel)}</option>`).join('')}</select>
          ${nexus ? `<label class="sr-only" for="f-team">Nach Team filtern</label><select id="f-team" class="select w-44" data-aenderung="backlogFilterTeam"><option value="">Alle Teams</option><option value="-"${filterTeam === '-' ? ' selected' : ''}>Ohne Team</option>${z.teams.map((tm) => `<option value="${tm.id}"${filterTeam === tm.id ? ' selected' : ''}>${e(tm.name)}</option>`).join('')}</select>` : ''}
          ${btn('Neue Story', 'storyDialog', { recht: 'storyVerwalten', klasse: 'btn-primaer' })}
        </div>
        ${liste.length ? `<ol class="panel divide-y divide-linie overflow-hidden">${zeilen}</ol>` :
          `<div class="panel panel-koerper text-center"><p class="text-lg font-semibold text-tinte">${alle.length ? 'Keine Story passt zum Filter' : 'Das Product Backlog ist leer'}</p><p class="mt-1 text-leise">${alle.length ? 'Wähle „Alle Epics“.' : 'Lege die erste User Story an, am besten zu einem deiner Epics.'}</p></div>`}`;
    },
  };

  /* ---------- Story-Maske ---------- */
  Object.assign(PMA.aktionen, {
    backlogFilter(el) { filterEpic = el.value; app().zeichne(); },
    backlogFilterTeam(el) { filterTeam = el.value; app().zeichne(); },

    /* Cross-Team Refinement: Team wählen und Abhängigkeiten festlegen. */
    refinementDialog(el) {
      const z = app().z;
      const s = M.story(z, el.dataset.id);
      if (!s) return;
      const andere = z.stories.filter((x) => x.id !== s.id && x.status !== 'fertig');
      const braucht = new Set(z.abhaengigkeiten.filter((a) => a.von === s.id).map((a) => a.auf));
      const gebrauchtVon = z.abhaengigkeiten.filter((a) => a.auf === s.id).map((a) => M.story(z, a.von)).filter(Boolean);
      ui.dialog({
        titel: `Team und Abhängigkeiten: ${s.titel}`, breit: '40rem',
        inhalt: `<div><label class="label" for="d-team">Welches Team übernimmt die Story?</label><select id="d-team" name="teamId" class="select"><option value="">Noch offen</option>${z.teams.map((tm) => `<option value="${tm.id}"${s.teamId === tm.id ? ' selected' : ''}>${e(tm.name)}</option>`).join('')}</select></div>
          <fieldset><legend class="label">Was muss vorher fertig sein? (Voraussetzungen)</legend>
            <ul class="max-h-64 space-y-1 overflow-y-auto rounded-md border border-linie p-2">${andere.map((x) => `<li><label class="flex cursor-pointer items-start gap-2 text-sm"><input type="checkbox" name="auf" value="${x.id}" class="mt-1 h-4 w-4 accent-wein"${braucht.has(x.id) ? ' checked' : ''}>
              <span>${e(x.titel)} ${ui.teamChip(z, x.teamId)}</span></label></li>`).join('') || '<li class="px-1 text-sm text-leise">Keine anderen Stories vorhanden.</li>'}</ul>
            <p class="hilfe">Abhängigkeiten zwischen Teams bremsen. Sichtbar machen ist der erste Schritt, sie zu vermeiden oder früh aufzulösen.</p></fieldset>
          ${gebrauchtVon.length ? `<p class="text-sm text-leise">Wird gebraucht von: ${gebrauchtVon.map((x) => e(x.titel)).join(', ')}</p>` : ''}`,
        onSubmit(fd) {
          const r = M.storyTeamSetzen(z, s.id, fd.get('teamId'));
          if (!r.ok) return r.fehler;
          const gewaehlt = new Set(fd.getAll('auf'));
          z.abhaengigkeiten = z.abhaengigkeiten.filter((a) => a.von !== s.id || gewaehlt.has(a.auf));
          for (const auf of gewaehlt) {
            if (braucht.has(auf)) continue;
            const x = M.abhaengigkeitSetzen(z, s.id, auf);
            if (!x.ok) return x.fehler;
          }
          app().sichern();
          app().zeichne();
        },
      });
    },

    storyDialog(el) {
      const z = app().z;
      const s = el.dataset.id ? M.story(z, el.dataset.id) : null;
      const epicVorgabe = s ? s.epicId : el.dataset.epic || '';
      ui.dialog({
        titel: s ? 'Story ändern' : 'Neue User Story',
        breit: '40rem',
        inhalt: `<div><label class="label" for="d-stitel">Titel</label><input id="d-stitel" name="titel" class="input" value="${e(s ? s.titel : '')}" placeholder="Zum Beispiel: Suche nach Auftragsnummer"></div>
          <div><label class="label" for="d-sepic">Epic</label><select id="d-sepic" name="epicId" class="select"><option value="">ohne Epic</option>${z.epics.map((ep) => `<option value="${ep.id}"${epicVorgabe === ep.id ? ' selected' : ''}>${e(ep.titel)}</option>`).join('')}</select></div>
          <fieldset class="space-y-2 rounded-md border border-linie p-3"><legend class="px-1 text-sm font-medium text-tinte">User Story</legend>
            <div class="grid grid-cols-[4.5rem_1fr] items-center gap-2"><label for="d-als" class="text-sm">Als</label><input id="d-als" name="alsEin" class="input" value="${e(s ? s.alsEin : '')}" placeholder="Rolle, zum Beispiel Kunde"></div>
            <div class="grid grid-cols-[4.5rem_1fr] items-center gap-2"><label for="d-mo" class="text-sm">möchte ich</label><input id="d-mo" name="moechte" class="input" value="${e(s ? s.moechte : '')}" placeholder="Was soll möglich sein?"></div>
            <div class="grid grid-cols-[4.5rem_1fr] items-center gap-2"><label for="d-da" class="text-sm">damit</label><input id="d-da" name="damit" class="input" value="${e(s ? s.damit : '')}" placeholder="Welchen Nutzen hat das?"></div></fieldset>
          <div><label class="label" for="d-akz">Akzeptanzkriterien (eines pro Zeile)</label><textarea id="d-akz" name="akzeptanz" rows="4" class="textarea" placeholder="Woran erkennt der Product Owner, dass die Story erfüllt ist?">${e(s ? s.akzeptanz.join('\n') : '')}</textarea>
          <p class="hilfe">Die Schätzung in Story Points legt das Team danach im Planning Poker fest.</p></div>`,
        extra: s ? `<button type="button" class="btn btn-gefahr mr-auto" data-aktion="storyLoeschen" data-id="${e(s.id)}">Löschen</button>` : '',
        onSubmit(fd) {
          const r = M.storySpeichern(z, {
            id: s && s.id, epicId: fd.get('epicId'), titel: fd.get('titel'), alsEin: fd.get('alsEin'), moechte: fd.get('moechte'), damit: fd.get('damit'),
            akzeptanz: String(fd.get('akzeptanz')).split('\n'),
          });
          if (!r.ok) return r.fehler;
          app().sichern();
          app().zeichne();
        },
      });
    },
    storyLoeschen(el) {
      const r = M.storyLoeschen(app().z, el.dataset.id);
      if (!r.ok) { ui.zeigeFehler(r.fehler); return; }
      ui.schliesse();
      app().sichern();
      app().zeichne();
    },
    storyHoch: (el) => app().tu((z) => M.storyVerschieben(z, el.dataset.id, 'hoch')),
    storyRunter: (el) => app().tu((z) => M.storyVerschieben(z, el.dataset.id, 'runter')),

    /* ---------- Planning Poker ---------- */
    pokerOeffnen(el) {
      const z = app().z;
      const s = M.story(z, el.dataset.id);
      if (!s) return;
      poker.storyId = s.id;
      poker.stimmen = {};
      poker.aufgedeckt = false;
      ui.dialog({
        titel: `Planning Poker: ${s.titel}`,
        breit: '44rem',
        knopf: 'Wert übernehmen',
        ohneFokus: true,
        inhalt: () => pokerInhalt(),
        onSubmit(fd) {
          if (!poker.aufgedeckt) return 'Deckt zuerst die Karten auf.';
          const r = M.storySpeichern(z, { ...s, id: s.id, punkte: Number(fd.get('wert')) });
          if (!r.ok) return r.fehler;
          app().sichern();
          app().zeichne();
        },
      });
    },
    pokerStimme(el) {
      if (poker.aufgedeckt) return;
      if (el.value) poker.stimmen[el.dataset.person] = Number(el.value);
      else delete poker.stimmen[el.dataset.person];
      ui.dialogAktualisieren();
    },
    pokerAufdecken() {
      const z = app().z;
      if (!M.entwickler(z).some((d) => poker.stimmen[d.id])) { ui.zeigeFehler('Es liegt noch keine Karte. Wer nicht dabei ist, bleibt einfach leer.'); return; }
      poker.aufgedeckt = true;
      ui.zeigeFehler('');
      ui.dialogAktualisieren();
    },
    pokerNeu() {
      poker.stimmen = {};
      poker.aufgedeckt = false;
      ui.dialogAktualisieren();
    },
  });

  function pokerInhalt() {
    const z = app().z;
    const s = M.story(z, poker.storyId);
    const devs = M.entwickler(z);
    const f = M.FIBONACCI;
    const werte = devs.map((d) => poker.stimmen[d.id]).filter(Boolean);
    let auswertung = '';
    if (poker.aufgedeckt && werte.length) {
      const sortiert = werte.slice().sort((a, b) => a - b);
      const median = sortiert[Math.floor((sortiert.length - 1) / 2)];
      const abstand = f.indexOf(sortiert[sortiert.length - 1]) - f.indexOf(sortiert[0]);
      auswertung = `<div class="rounded-md ${abstand >= 3 ? 'bg-gelb-hauch text-gelb' : 'bg-gruen-hauch text-gruen'} px-3 py-2 text-sm">
        ${abstand >= 3 ? `Große Abweichung (${sortiert[0]} bis ${sortiert[sortiert.length - 1]}): Lasst die niedrigste und die höchste Schätzung begründen und schätzt neu.` : 'Die Schätzungen liegen eng beieinander. Das Team ist sich einig.'}</div>
        <div><label class="label" for="d-wert">Gemeinsamer Wert in Story Points</label><select id="d-wert" name="wert" class="select w-40">${f.map((x) => `<option value="${x}"${x === median ? ' selected' : ''}>${x}</option>`).join('')}</select></div>`;
    }
    return `
      <p class="text-sm text-leise">${e(PMA.hilfe.storyText(s)) || 'Zu dieser Story gibt es noch keinen Satz.'}</p>
      ${s.akzeptanz.length ? `<ul class="list-disc space-y-0.5 pl-5 text-sm">${s.akzeptanz.map((a) => `<li>${e(a)}</li>`).join('')}</ul>` : '<p class="text-sm text-rot">Es gibt noch keine Akzeptanzkriterien. Ohne sie lässt sich kaum schätzen.</p>'}
      <ul class="divide-y divide-linie rounded-md border border-linie">${devs.map((d) => {
        const v = poker.stimmen[d.id];
        const karte = poker.aufgedeckt && !v
          ? '<span class="inline-flex h-12 w-9 items-center justify-center rounded-md border border-dashed border-linie text-xs text-leise" title="Keine Karte">–</span>'
          : poker.aufgedeckt
          ? `<span class="inline-flex h-12 w-9 items-center justify-center rounded-md border-2 border-wein bg-wein-hauch text-lg font-semibold text-wein">${v}</span>`
          : v ? '<span class="inline-flex h-12 w-9 items-center justify-center rounded-md bg-tinte text-xs text-white" title="Karte liegt verdeckt">✓</span>'
            : '<span class="inline-flex h-12 w-9 items-center justify-center rounded-md border border-dashed border-linie text-xs text-leise">–</span>';
        return `<li class="flex items-center gap-3 px-3 py-2"><span class="mr-auto text-sm">${e(d.name)}</span>
          ${poker.aufgedeckt ? '' : `<label class="sr-only" for="v-${d.id}">Karte von ${e(d.name)}</label><select id="v-${d.id}" class="select w-24" data-aenderung="pokerStimme" data-person="${d.id}"><option value="">Karte</option>${f.map((x) => `<option value="${x}"${v === x ? ' selected' : ''}>${x}</option>`).join('')}</select>`}
          ${karte}</li>`;
      }).join('')}</ul>
      <div class="flex flex-wrap gap-2">
        ${poker.aufgedeckt ? '<button type="button" class="btn btn-rand" data-aktion="pokerNeu">Neue Runde</button>' : '<button type="button" class="btn btn-primaer" data-aktion="pokerAufdecken">Karten aufdecken</button>'}
      </div>
      ${auswertung}
      <p class="hilfe">Alle legen gleichzeitig verdeckt eine Karte. Erst nach dem Aufdecken wird diskutiert, damit sich niemand von der ersten Zahl leiten lässt. Die Skala folgt der Fibonacci-Folge: Je größer, desto ungenauer.</p>`;
  }
})(typeof self !== 'undefined' ? self : this);
