/* PM-Agile – Projekt (Vision, Ziel, Definition of Done, Team, bei Kanban WIP-Limits) und Epics. */
(function (root) {
  'use strict';
  const PMA = root.PMA;
  const M = PMA.modell;
  const ui = PMA.ui;
  const { e, btn } = ui;
  const app = () => PMA.app;

  const DAUER = [[5, '1 Woche (5 Arbeitstage)'], [10, '2 Wochen (10 Arbeitstage)'], [15, '3 Wochen (15 Arbeitstage)'], [20, '4 Wochen (20 Arbeitstage)']];
  const FARBNAMEN = { wein: 'Weinrot', blau: 'Blau', gruen: 'Grün', gelb: 'Ocker', tinte: 'Marine', leise: 'Grau' };

  /* ---------- Team und Rollen ---------- */
  function personZeile(x) {
    return `<li class="flex items-center gap-3 py-1.5">
      <span class="inline-flex h-8 w-8 items-center justify-center rounded-full bg-spalte text-xs font-semibold text-tinte" aria-hidden="true">${e(ui.initialen(x.name))}</span>
      <span class="mr-auto">${e(x.name)}${x.nit ? ' <span class="badge badge-wein" title="Mitglied im Nexus Integration Team">NIT</span>' : ''}</span>
      ${btn('Ändern', 'personDialog', { recht: M.istKanban(app().z) ? '' : 'teamVerwalten', klasse: 'btn-rand btn-klein', daten: { id: x.id } })}</li>`;
  }
  const personenListe = (liste, leer) => `<ul class="mt-1 divide-y divide-linie">${liste.length ? liste.map(personZeile).join('') : `<li class="py-1.5 text-sm text-leise">${leer}</li>`}</ul>`;

  function teamPanel(z) {
    if (M.istKanban(z)) {
      return `<section class="panel"><div class="panel-kopf"><h2 class="mr-auto text-lg font-semibold">Team</h2>${btn('Person hinzufügen', 'personDialog', { klasse: 'btn-rand btn-klein' })}</div>
        <div class="panel-koerper">${personenListe(z.personen, 'Noch niemand eingetragen. Personen lassen sich Karten als Verantwortliche zuordnen.')}</div></section>`;
    }
    const nexus = M.istNexus(z);
    const nachRolle = (r) => z.personen.filter((x) => x.rolle === r);
    const kopfKnoepfe = `${nexus ? btn('Team hinzufügen', 'teamDialog', { recht: 'nexusVerwalten', klasse: 'btn-rand btn-klein' }) : ''}${btn('Person hinzufügen', 'personDialog', { recht: 'teamVerwalten', klasse: 'btn-rand btn-klein' })}`;
    let inhalt;
    if (!nexus) {
      inhalt = ['po', 'sm', 'dev', 'stake'].map((r) => `<div><h3 class="text-sm font-semibold text-leise">${e(M.ROLLEN[r])}${r === 'dev' ? ` (${nachRolle(r).length})` : ''}</h3>${personenListe(nachRolle(r), 'Niemand in dieser Rolle.')}</div>`).join('');
    } else {
      const nit = z.personen.filter((x) => x.rolle === 'po' || x.rolle === 'sm' || x.nit);
      inhalt = `<div class="rounded-md bg-wein-hauch px-3 py-2 text-sm"><strong class="text-wein">Nexus Integration Team (NIT):</strong> ${nit.map((x) => e(x.name)).join(', ')}.
          <span class="text-leise">Product Owner und Scrum Master gehören immer dazu, dazu je Team ein:e Vertreter:in.</span></div>
        <div><h3 class="text-sm font-semibold text-leise">${e(M.ROLLEN.po)}</h3>${personenListe(nachRolle('po'), 'Niemand in dieser Rolle.')}</div>
        <div><h3 class="text-sm font-semibold text-leise">${e(M.ROLLEN.sm)}</h3>${personenListe(nachRolle('sm'), 'Niemand in dieser Rolle.')}</div>
        ${z.teams.map((tm) => `<div class="rounded-md border border-linie p-3"><div class="flex items-center gap-2"><h3 class="mr-auto font-semibold text-tinte">${ui.teamChip(z, tm.id)}</h3>
          ${btn('Umbenennen', 'teamDialog', { recht: 'nexusVerwalten', klasse: 'btn-rand btn-klein', daten: { id: tm.id } })}</div>
          ${personenListe(M.entwickler(z, tm.id), 'Noch niemand im Team.')}</div>`).join('')}
        ${z.teams.length < 3 ? '<p class="rounded-md bg-gelb-hauch px-3 py-2 text-sm text-gelb">Nexus ist für 3 bis 9 Scrum Teams gedacht. Mit weniger reicht normales Scrum.</p>' : ''}
        <div><h3 class="text-sm font-semibold text-leise">${e(M.ROLLEN.stake)}</h3>${personenListe(nachRolle('stake'), 'Niemand in dieser Rolle.')}</div>`;
    }
    return `<section class="panel"><div class="panel-kopf"><h2 class="mr-auto text-lg font-semibold">Team und Rollen</h2>${kopfKnoepfe}</div><div class="panel-koerper space-y-4">${inhalt}</div></section>`;
  }

  /* ---------- Projekt ---------- */
  PMA.ansichten.projekt = {
    render() {
      const z = app().z;
      const p = z.projekt;
      if (M.istKanban(z)) return kanbanProjekt(z);
      return `
        ${ui.info('Was passiert in diesem Schritt?', `Jedes Scrum-Projekt beginnt mit einer <strong>Vision</strong>: einem Bild davon, was das Produkt erreichen soll. Das <strong>Produktziel</strong> ist die langfristige Verpflichtung des Product Backlogs. Die <strong>Definition of Done</strong> sagt, wann eine Story wirklich fertig ist. Das <strong>Scrum Team</strong> besteht aus Product Owner, Scrum Master und Entwickler:innen. Stakeholder gehören nicht zum Team, geben aber Feedback.`)}
        <div class="grid gap-4 xl:grid-cols-[1.2fr_1fr]">
          <div class="space-y-4">
            <section class="panel"><div class="panel-kopf"><h2 class="mr-auto text-lg font-semibold">Vision und Ziel</h2>${btn('Bearbeiten', 'projektBearbeiten', { recht: 'projektBearbeiten', klasse: 'btn-rand btn-klein' })}</div>
              <div class="panel-koerper space-y-4">
                <div><h3 class="text-sm font-semibold text-leise">Produktvision</h3><p class="mt-1 max-w-prose text-base leading-relaxed">${e(p.vision) || '<span class="text-leise">Noch keine Vision eingetragen.</span>'}</p></div>
                <div><h3 class="text-sm font-semibold text-leise">Projektziel</h3><p class="mt-1 max-w-prose text-base leading-relaxed">${e(p.ziel) || '<span class="text-leise">Noch kein Ziel eingetragen.</span>'}</p></div>
                <div><h3 class="text-sm font-semibold text-leise">Vorgehensmodell</h3><p class="mt-1">${M.istNexus(z) ? `Nexus: skaliertes Scrum mit ${z.teams.length} Teams` : 'Scrum Standard: ein Scrum Team'}</p></div>
                <div><h3 class="text-sm font-semibold text-leise">Sprintlänge</h3><p class="mt-1">${p.sprintDauer / 5} ${p.sprintDauer === 5 ? 'Woche' : 'Wochen'} (${p.sprintDauer} Arbeitstage)</p></div>
              </div></section>
            <section class="panel"><div class="panel-kopf"><h2 class="mr-auto text-lg font-semibold">Definition of Done</h2></div>
              <div class="panel-koerper"><ul class="space-y-2">${p.dod.map((d) => `<li class="flex gap-2"><span class="mt-1 text-gruen" aria-hidden="true">✓</span><span>${e(d)}</span></li>`).join('')}</ul>
              <p class="hilfe">Sie gilt für jede Story. Eine Story ohne erfüllte Definition of Done wird im Review nicht gezeigt.</p></div></section>
          </div>
          ${teamPanel(z)}
        </div>`;
    },
  };

  /* ---------- Kanban: Projektseite, Bearbeiten, Personen ---------- */
  function kanbanProjekt(z) {
    const p = z.projekt;
    const wip = M.PHASEN_FOLGE.map((ph) => `<li class="flex justify-between gap-2"><span>${e(M.PHASEN[ph])}</span><span class="text-leise">${p.wip && p.wip[ph] ? `höchstens ${p.wip[ph]} Karten` : 'ohne Limit'}</span></li>`).join('');
    return `${ui.info('Kanban in Kürze', 'Kanban macht die Arbeit sichtbar und begrenzt, wie viel gleichzeitig in Arbeit ist (<strong>WIP-Limit</strong>). Statt fester Sprints fließen Karten von links nach rechts; neue Arbeit wird gezogen, sobald Platz ist. So sinkt die Durchlaufzeit, und Engpässe fallen auf.')}
      <div class="grid gap-4 xl:grid-cols-[1.2fr_1fr]">
        <div class="space-y-4">
          <section class="panel"><div class="panel-kopf"><h2 class="mr-auto text-lg font-semibold">Vision und Ziel</h2>${btn('Bearbeiten', 'projektBearbeiten', { klasse: 'btn-rand btn-klein' })}</div>
            <div class="panel-koerper space-y-4">
              <div><h3 class="text-sm font-semibold text-leise">Vision</h3><p class="mt-1 max-w-prose text-base leading-relaxed">${e(p.vision) || '<span class="text-leise">Noch keine Vision eingetragen.</span>'}</p></div>
              <div><h3 class="text-sm font-semibold text-leise">Projektziel</h3><p class="mt-1 max-w-prose text-base leading-relaxed">${e(p.ziel) || '<span class="text-leise">Noch kein Ziel eingetragen.</span>'}</p></div>
              <div><h3 class="text-sm font-semibold text-leise">Vorgehensmodell</h3><p class="mt-1">Kanban: kontinuierlicher Fluss ohne Sprints</p></div></div></section>
          <section class="panel"><div class="panel-kopf"><h2 class="mr-auto text-lg font-semibold">WIP-Limits</h2>${btn('Ändern', 'projektBearbeiten', { klasse: 'btn-rand btn-klein' })}</div>
            <div class="panel-koerper"><ul class="space-y-1.5 text-sm">${wip}</ul><p class="hilfe">Wird ein Limit überschritten, färbt sich die Spalte. Gesperrt wird nichts.</p></div></section>
          <section class="panel"><div class="panel-kopf"><h2 class="mr-auto text-lg font-semibold">Definition of Done</h2></div>
            <div class="panel-koerper"><ul class="space-y-2">${p.dod.map((d) => `<li class="flex gap-2"><span class="mt-1 text-gruen" aria-hidden="true">✓</span><span>${e(d)}</span></li>`).join('') || '<li class="text-sm text-leise">Noch nichts festgelegt.</li>'}</ul>
            <p class="hilfe">Gilt für jede Karte, bevor sie nach „Erledigt“ wandert.</p></div></section>
        </div>
        ${teamPanel(z)}
      </div>`;
  }

  function kanbanBearbeiten(z) {
    const p = z.projekt;
    const wip = p.wip || {};
    ui.dialog({
      titel: 'Projekt bearbeiten',
      inhalt: `<div><label class="label" for="d-name">Projektname</label><input id="d-name" name="name" class="input" maxlength="120" value="${e(p.name)}"></div>
        <div><label class="label" for="d-vision">Vision</label><textarea id="d-vision" name="vision" rows="2" class="textarea">${e(p.vision)}</textarea></div>
        <div><label class="label" for="d-ziel">Projektziel</label><textarea id="d-ziel" name="ziel" rows="2" class="textarea">${e(p.ziel)}</textarea></div>
        <fieldset><legend class="label">WIP-Limits (leer = ohne Limit)</legend><div class="grid gap-2 sm:grid-cols-4">${M.PHASEN_FOLGE.map((ph) => `<div><label class="text-xs text-leise" for="d-wip-${ph}">${e(M.PHASEN[ph])}</label><input id="d-wip-${ph}" name="wip-${ph}" type="number" min="1" max="99" class="input" value="${e(wip[ph] || '')}"></div>`).join('')}</div></fieldset>
        <div><label class="label" for="d-dod">Definition of Done (ein Punkt pro Zeile)</label><textarea id="d-dod" name="dod" rows="4" class="textarea">${e(p.dod.join('\n'))}</textarea></div>`,
      onSubmit(fd) {
        const name = String(fd.get('name')).trim();
        if (!name) return 'Bitte gib dem Projekt einen Namen.';
        p.name = name;
        p.vision = String(fd.get('vision')).trim();
        p.ziel = String(fd.get('ziel')).trim();
        p.dod = String(fd.get('dod')).split('\n').map((t) => t.trim()).filter(Boolean);
        M.wipSetzen(z, Object.fromEntries(M.PHASEN_FOLGE.map((ph) => [ph, fd.get('wip-' + ph)])));
        app().sichern();
        app().zeichne();
      },
    });
  }

  function kanbanPerson(z, p) {
    ui.dialog({
      titel: p ? 'Person ändern' : 'Person hinzufügen',
      inhalt: `<div><label class="label" for="d-pname">Name</label><input id="d-pname" name="name" class="input" list="agil-benutzer" autocomplete="off" maxlength="60" value="${e(p ? p.name : '')}"></div>`,
      extra: p ? `<button type="button" class="btn btn-gefahr mr-auto" data-aktion="personEntfernen" data-id="${e(p.id)}">Entfernen</button>` : '',
      onSubmit(fd) {
        const name = String(fd.get('name')).trim();
        if (!name) return 'Bitte einen Namen eingeben.';
        const ziel = p || { id: M.neueId(z, 'p'), rolle: 'dev' };
        ziel.name = name;
        if (!p) z.personen.push(ziel);
        app().sichern();
        app().zeichne();
      },
    });
  }

  /* ---------- Epics ---------- */
  function epicZahlen(z, ep) {
    const stories = z.stories.filter((s) => s.epicId === ep.id);
    return { stories, punkte: M.punkte(stories), fertig: M.punkte(stories.filter((s) => s.status === 'fertig')) };
  }
  function storyStatusChip(z, s) {
    if (s.status === 'fertig') return '<span class="badge badge-gruen">Erledigt</span>';
    if (s.status === 'sprint') return `<span class="badge badge-blau">Sprint ${e(M.sprint(z, s.sprintId).nr)}</span>`;
    return '<span class="badge">Backlog</span>';
  }

  PMA.ansichten.epics = {
    render() {
      const z = app().z;
      return `
        ${ui.info('Was ist ein Epic?', `Ein <strong>Epic</strong> ist ein großes Thema, das nicht in einen Sprint passt, zum Beispiel „Anmeldung &amp; Konto“. Es wird in kleinere <strong>User Stories</strong> zerlegt, die jeweils innerhalb eines Sprints fertig werden können. Epics helfen, im Product Backlog den Überblick zu behalten.`)}
        <div class="mb-4 flex flex-wrap items-center gap-3"><h2 class="mr-auto text-xl font-semibold">Epics (${z.epics.length})</h2>${btn('Neues Epic', 'epicDialog', { recht: 'epicVerwalten', klasse: 'btn-primaer' })}</div>
        ${z.epics.length === 0 ? `<div class="panel panel-koerper text-center"><p class="text-lg font-semibold text-tinte">Noch kein Epic angelegt</p><p class="mt-1 text-leise">Beginne mit den großen Themen deines Produkts. Danach zerlegst du jedes Epic im Product Backlog in Stories.</p></div>` :
        `<div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">${z.epics.map((ep) => {
          const f = ui.farbe(ep.farbe);
          const zahlen = epicZahlen(z, ep);
          const prozent = zahlen.punkte ? Math.round((zahlen.fertig / zahlen.punkte) * 100) : 0;
          return `<article class="panel border-t-4 ${f.rand}">
            <div class="panel-koerper">
              <div class="flex items-start gap-2"><h3 class="mr-auto text-lg font-semibold">${e(ep.titel)}</h3>${btn('Ändern', 'epicDialog', { recht: 'epicVerwalten', klasse: 'btn-rand btn-klein', daten: { id: ep.id } })}</div>
              <p class="mt-1 text-sm text-leise">${e(ep.beschreibung)}</p>
              <div class="mt-3 flex items-center gap-2 text-sm"><div class="h-2 flex-1 overflow-hidden rounded-full bg-spalte" role="img" aria-label="${prozent} Prozent der Punkte erledigt"><div class="h-full ${f.balken}" style="width:${prozent}%"></div></div><span class="text-leise">${zahlen.fertig} von ${zahlen.punkte} Punkten</span></div>
              <ul class="mt-3 space-y-1.5">${zahlen.stories.map((s) => `<li class="flex items-center gap-2 text-sm"><span class="mr-auto">${e(s.titel)}</span>${s.punkte ? `<span class="badge">${s.punkte}</span>` : ''}${storyStatusChip(z, s)}</li>`).join('') || '<li class="text-sm text-leise">Noch keine Stories.</li>'}</ul>
              <div class="mt-3">${btn('Story hinzufügen', 'storyDialog', { recht: 'storyVerwalten', klasse: 'btn-rand btn-klein', daten: { epic: ep.id } })}</div>
            </div></article>`;
        }).join('')}</div>`}`;
    },
  };

  /* ---------- Aktionen ---------- */
  function fehlerZeigen(form, text) {
    const f = form.querySelector('#p-fehler');
    if (f) { f.textContent = text; f.classList.remove('hidden'); }
  }

  Object.assign(PMA.aktionen, {
    projektBearbeiten() {
      const z = app().z;
      const p = z.projekt;
      const gesperrt = z.sprints.length > 0;
      if (M.istKanban(z)) return kanbanBearbeiten(z);
      ui.dialog({
        titel: 'Projekt bearbeiten',
        inhalt: `<div><label class="label" for="d-name">Projektname</label><input id="d-name" name="name" class="input" value="${e(p.name)}"></div>
          <div><label class="label" for="d-vision">Produktvision</label><textarea id="d-vision" name="vision" rows="2" class="textarea">${e(p.vision)}</textarea></div>
          <div><label class="label" for="d-ziel">Projektziel</label><textarea id="d-ziel" name="ziel" rows="2" class="textarea">${e(p.ziel)}</textarea></div>
          <div><label class="label" for="d-fw">Vorgehensmodell</label><select id="d-fw" name="framework" class="select"><option value="scrum"${M.istNexus(z) ? '' : ' selected'}>Scrum Standard</option><option value="nexus"${M.istNexus(z) ? ' selected' : ''}>Nexus (skaliertes Scrum)</option></select>
            <p class="hilfe">Beim Wechsel zu Nexus entstehen drei Teams, die Entwickler:innen werden verteilt. Zurück zu Scrum bleiben alle Daten erhalten.</p></div>
          <div><label class="label" for="d-dauer">Länge eines Sprints</label><select id="d-dauer" name="sprintDauer" class="select"${gesperrt ? ' disabled' : ''}>${DAUER.map(([w, t]) => `<option value="${w}"${w === p.sprintDauer ? ' selected' : ''}>${t}</option>`).join('')}</select>
            ${gesperrt ? '<p class="hilfe">Die Sprintlänge bleibt innerhalb eines Projekts gleich, sobald der erste Sprint angelegt ist.</p>' : ''}</div>
          <div><label class="label" for="d-dod">Definition of Done (ein Punkt pro Zeile)</label><textarea id="d-dod" name="dod" rows="5" class="textarea">${e(p.dod.join('\n'))}</textarea></div>`,
        onSubmit(fd) {
          const name = String(fd.get('name')).trim();
          if (!name) return 'Bitte gib dem Projekt einen Namen.';
          p.name = name;
          p.vision = String(fd.get('vision')).trim();
          p.ziel = String(fd.get('ziel')).trim();
          if (!gesperrt) p.sprintDauer = Number(fd.get('sprintDauer'));
          p.dod = String(fd.get('dod')).split('\n').map((t) => t.trim()).filter(Boolean);
          if (String(fd.get('framework')) !== p.framework) M.frameworkWechseln(z, String(fd.get('framework')));
          app().sichern();
          app().zeichne();
        },
      });
    },

    personDialog(el) {
      const z = app().z;
      const p = el.dataset.id ? M.person(z, el.dataset.id) : null;
      if (M.istKanban(z)) return kanbanPerson(z, p);
      ui.dialog({
        titel: p ? 'Person ändern' : 'Person hinzufügen',
        inhalt: `<div><label class="label" for="d-pname">Name</label><input id="d-pname" name="name" class="input" list="agil-benutzer" autocomplete="off" value="${e(p ? p.name : '')}"></div>
          <div><label class="label" for="d-prolle">Rolle</label><select id="d-prolle" name="rolle" class="select">${Object.entries(M.ROLLEN).map(([k, n]) => `<option value="${k}"${p && p.rolle === k ? ' selected' : ''}>${e(n)}</option>`).join('')}</select>
          <p class="hilfe">Es gibt genau einen Product Owner und einen Scrum Master. Vorschläge kommen aus den Benutzern deiner Organisation; andere Namen sind ebenso möglich.</p></div>
          ${M.istNexus(z) ? `<div><label class="label" for="d-pteam">Team (für Entwickler:innen)</label><select id="d-pteam" name="teamId" class="select">${z.teams.map((tm) => `<option value="${tm.id}"${p && p.teamId === tm.id ? ' selected' : ''}>${e(tm.name)}</option>`).join('')}</select>
            <label class="mt-2 flex cursor-pointer items-center gap-2 text-sm"><input type="checkbox" name="nit" class="h-4 w-4 accent-wein"${p && p.nit ? ' checked' : ''}> Vertritt das Team im Nexus Integration Team</label></div>` : ''}`,
        extra: p ? `<button type="button" class="btn btn-gefahr mr-auto" data-aktion="personEntfernen" data-id="${e(p.id)}">Entfernen</button>` : '',
        onSubmit(fd) {
          const name = String(fd.get('name')).trim();
          const rolle = String(fd.get('rolle'));
          if (!name) return 'Bitte einen Namen eingeben.';
          if ((rolle === 'po' || rolle === 'sm') && z.personen.some((x) => x.rolle === rolle && (!p || x.id !== p.id))) {
            return `Es gibt bereits einen ${M.ROLLEN[rolle]}. Ändere zuerst die Rolle der anderen Person.`;
          }
          const ziel = p || { id: M.neueId(z, 'p') };
          ziel.name = name;
          ziel.rolle = rolle;
          if (M.istNexus(z) && rolle === 'dev') { ziel.teamId = String(fd.get('teamId')); ziel.nit = !!fd.get('nit'); } else { delete ziel.teamId; delete ziel.nit; }
          if (!p) z.personen.push(ziel);
          app().sichern();
          app().zeichne();
        },
      });
    },
    personEntfernen(el) {
      const z = app().z;
      const p = M.person(z, el.dataset.id);
      if (!p) return;
      if (!M.istKanban(z) && (p.rolle === 'po' || p.rolle === 'sm')) { ui.zeigeFehler(`Ein Scrum Team braucht einen ${M.ROLLEN[p.rolle]}. Ändere stattdessen Name oder Rolle.`); return; }
      z.personen = z.personen.filter((x) => x.id !== p.id);
      z.aufgaben.forEach((a) => { if (a.personId === p.id) a.personId = null; });
      z.karten.forEach((k) => { if (k.personId === p.id) k.personId = null; });
      ui.schliesse();
      app().sichern();
      app().zeichne();
    },

    epicDialog(el) {
      const z = app().z;
      const ep = el.dataset.id ? M.epic(z, el.dataset.id) : null;
      ui.dialog({
        titel: ep ? 'Epic ändern' : 'Neues Epic',
        inhalt: `<div><label class="label" for="d-etitel">Titel</label><input id="d-etitel" name="titel" class="input" value="${e(ep ? ep.titel : '')}" placeholder="Zum Beispiel: Anmeldung &amp; Konto"></div>
          <div><label class="label" for="d-ebesch">Beschreibung</label><textarea id="d-ebesch" name="beschreibung" rows="3" class="textarea">${e(ep ? ep.beschreibung : '')}</textarea></div>
          <div><label class="label" for="d-efarbe">Farbe</label><select id="d-efarbe" name="farbe" class="select">${M.EPIC_FARBEN.map((f) => `<option value="${f}"${ep && ep.farbe === f ? ' selected' : ''}>${FARBNAMEN[f]}</option>`).join('')}</select></div>`,
        extra: ep ? `<button type="button" class="btn btn-gefahr mr-auto" data-aktion="epicLoeschen" data-id="${e(ep.id)}">Löschen</button>` : '',
        onSubmit(fd) {
          const r = M.epicSpeichern(z, { id: ep && ep.id, titel: fd.get('titel'), beschreibung: fd.get('beschreibung'), farbe: fd.get('farbe') });
          if (!r.ok) return r.fehler;
          app().sichern();
          app().zeichne();
        },
      });
    },
    epicLoeschen(el) {
      const r = M.epicLoeschen(app().z, el.dataset.id);
      if (!r.ok) { ui.zeigeFehler(r.fehler); return; }
      ui.schliesse();
      app().sichern();
      app().zeichne();
    },
  });

  Object.assign(PMA.aktionen, {
    teamDialog(el) {
      const z = app().z;
      const tm = el.dataset.id ? M.team(z, el.dataset.id) : null;
      ui.dialog({
        titel: tm ? 'Team umbenennen' : 'Neues Team',
        inhalt: `<div><label class="label" for="d-tname">Teamname</label><input id="d-tname" name="name" class="input" value="${e(tm ? tm.name : '')}" placeholder="Zum Beispiel: Team Delta"></div>
          <p class="hilfe">Ein Nexus besteht aus 3 bis 9 Scrum Teams, die gemeinsam an einem Produkt und einem Product Backlog arbeiten.</p>`,
        extra: tm ? `<button type="button" class="btn btn-gefahr mr-auto" data-aktion="teamLoeschen" data-id="${e(tm.id)}">Löschen</button>` : '',
        onSubmit(fd) {
          const r = M.teamSpeichern(z, { id: tm && tm.id, name: fd.get('name') });
          if (!r.ok) return r.fehler;
          app().sichern();
          app().zeichne();
        },
      });
    },
    teamLoeschen(el) {
      const r = M.teamLoeschen(app().z, el.dataset.id);
      if (!r.ok) { ui.zeigeFehler(r.fehler); return; }
      ui.schliesse();
      app().sichern();
      app().zeichne();
    },
  });

  PMA.hilfe = Object.assign(PMA.hilfe || {}, { storyStatusChip, FARBNAMEN });
})(typeof self !== 'undefined' ? self : this);
