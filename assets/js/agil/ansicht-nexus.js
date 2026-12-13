/* PM-Agile – Nexus-Integration: Teams im Überblick, Abhängigkeiten, Integration zum integrierten Inkrement. */
(function (root) {
  'use strict';
  const PMA = root.PMA;
  const M = PMA.modell;
  const ui = PMA.ui;
  const { e, btn } = ui;
  const app = () => PMA.app;

  function teamTabelle(z, sp) {
    return `<div class="overflow-x-auto"><table class="w-full min-w-[40rem] text-left text-sm">
      <thead class="text-xs text-leise"><tr><th class="py-2 pr-3 font-medium">Team</th><th class="py-2 pr-3 font-medium">Mitglieder</th><th class="py-2 pr-3 font-medium">Stories</th><th class="py-2 pr-3 font-medium">Fortschritt im Sprint</th><th class="py-2 font-medium">Ø Velocity</th></tr></thead>
      <tbody class="divide-y divide-linie">${z.teams.map((tm) => {
        const f = sp ? M.teamFortschritt(z, sp, tm.id) : { stories: 0, punkte: 0, fertig: 0 };
        const prozent = f.punkte ? Math.round((f.fertig / f.punkte) * 100) : 0;
        const tv = M.teamVelocityDurchschnitt(z, tm.id);
        return `<tr><td class="py-2.5 pr-3">${ui.teamChip(z, tm.id)}</td>
          <td class="py-2.5 pr-3 text-leise">${M.entwickler(z, tm.id).map((p) => e(p.name) + (p.nit ? ' (NIT)' : '')).join(', ') || 'niemand'}</td>
          <td class="py-2.5 pr-3">${f.stories}</td>
          <td class="py-2.5 pr-3"><div class="flex items-center gap-2"><span class="h-2 w-32 overflow-hidden rounded-full bg-spalte"><span class="block h-full bg-gruen" style="width:${prozent}%"></span></span><span class="text-xs text-leise">${f.fertig} von ${f.punkte} Punkten</span></div></td>
          <td class="py-2.5">${tv ? `${tv} Punkte` : '<span class="text-leise">noch offen</span>'}</td></tr>`;
      }).join('')}</tbody></table></div>`;
  }

  /* Anzahl offener teamübergreifender Voraussetzungen: Zeile braucht Spalte. */
  function matrix(z) {
    const offen = z.abhaengigkeiten.filter((a) => M.teamUebergreifend(z, a) && M.story(z, a.auf).status !== 'fertig');
    if (!offen.length) return '<p class="text-sm text-leise">Zurzeit gibt es keine offenen teamübergreifenden Abhängigkeiten. Genau das ist das Ziel eines guten Teamschnitts.</p>';
    const zahl = (von, auf) => offen.filter((a) => M.story(z, a.von).teamId === von && M.story(z, a.auf).teamId === auf).length;
    return `<div class="overflow-x-auto"><table class="text-center text-sm"><thead><tr><th class="p-2 text-left text-xs font-medium text-leise">braucht →<br>↓ Team</th>${z.teams.map((tm) => `<th class="p-2 text-xs font-medium">${e(tm.name)}</th>`).join('')}</tr></thead>
      <tbody>${z.teams.map((a) => `<tr><th class="p-2 text-left text-xs font-medium">${e(a.name)}</th>${z.teams.map((b) => {
        const n = a.id === b.id ? 0 : zahl(a.id, b.id);
        return `<td class="p-1"><span class="inline-flex h-9 w-9 items-center justify-center rounded-md ${a.id === b.id ? 'bg-papier text-linie' : n ? 'bg-gelb-hauch font-semibold text-gelb' : 'bg-papier text-leise'}">${a.id === b.id ? '–' : n}</span></td>`;
      }).join('')}</tr>`).join('')}</tbody></table></div>`;
  }

  function abhaengigkeitsStatus(z, a, sp) {
    const v = M.story(z, a.auf);
    if (v.status === 'fertig') return '<span class="badge badge-gruen">erfüllt</span>';
    if (sp && v.sprintId === sp.id) return '<span class="badge badge-blau">im Sprint, in Arbeit</span>';
    return '<span class="badge badge-rot">nicht im Sprint</span>';
  }

  PMA.ansichten.nexus = {
    render() {
      const z = app().z;
      const sp = M.aktuellerSprint(z) || z.sprints[z.sprints.length - 1] || null;
      const aktiv = sp && sp.status === 'aktiv';
      const deps = z.abhaengigkeiten.filter((a) => M.story(z, a.von) && M.story(z, a.auf)).filter((a) => M.story(z, a.von).status !== 'fertig' || M.story(z, a.auf).status !== 'fertig');
      const stories = sp ? M.sprintStories(z, sp.id) : [];
      const fertig = stories.filter((s) => s.status === 'fertig').length;
      const letzte = sp && sp.integration[sp.integration.length - 1];
      const erreicht = sp && M.integriertesInkrement(z, sp);
      return `
        ${ui.info('Nexus: mehrere Teams, ein integriertes Inkrement', `<strong>Nexus</strong> ergänzt Scrum für 3 bis 9 Teams, die an <em>einem</em> Produkt arbeiten. Es gibt einen Product Owner und ein Product Backlog. Das <strong>Nexus Integration Team (NIT)</strong> aus Product Owner, Scrum Master und je einem Teamvertreter sorgt dafür, dass die Teams zusammenarbeiten und integrieren. Die Hauptaufgabe ist, <em>Abhängigkeiten</em> zu erkennen, zu verringern und aufzulösen. In jedem Sprint entsteht ein <strong>integriertes Inkrement</strong>, das alle Arbeit der Teams enthält und die gemeinsame Definition of Done erfüllt.`)}
        <h2 class="mb-3 text-xl font-semibold">Nexus-Integration${sp ? ` <span class="text-base font-normal text-leise">(Sprint ${sp.nr})</span>` : ''}</h2>
        <div class="grid gap-4 xl:grid-cols-2">
          <section class="panel min-w-0 xl:col-span-2"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">Teams im Überblick</h3>${btn('Teams verwalten', 'gehe', { klasse: 'btn-rand btn-klein', daten: { ziel: 'projekt' } })}</div><div class="panel-koerper">${teamTabelle(z, sp)}</div></section>

          <section class="panel min-w-0"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">Abhängigkeiten</h3>${btn('Abhängigkeit erfassen', 'abhaengigkeitDialog', { recht: 'abhaengigkeit', klasse: 'btn-rand btn-klein' })}</div>
            <div class="panel-koerper space-y-4"><div><h4 class="mb-2 text-sm font-semibold text-leise">Offene Abhängigkeiten zwischen Teams</h4>${matrix(z)}</div>
              <ul class="divide-y divide-linie">${deps.map((a) => {
                const v = M.story(z, a.von);
                const w = M.story(z, a.auf);
                return `<li class="flex flex-wrap items-center gap-x-2 gap-y-1 py-2 text-sm"><span class="min-w-0 flex-1 basis-56">„${e(v.titel)}“ ${ui.teamChip(z, v.teamId)} <span class="text-leise">braucht</span> „${e(w.titel)}“ ${ui.teamChip(z, w.teamId)}</span>
                  ${M.teamUebergreifend(z, a) ? '<span class="badge badge-gelb">teamübergreifend</span>' : ''}${abhaengigkeitsStatus(z, a, sp)}
                  ${btn('✕', 'abhaengigkeitLoeschen', { recht: 'abhaengigkeit', klasse: 'btn-rand btn-icon', daten: { id: a.id }, label: 'Abhängigkeit entfernen' })}</li>`;
              }).join('') || '<li class="py-3 text-sm text-leise">Noch keine Abhängigkeiten erfasst. Sie entstehen meist im Cross-Team Refinement im Product Backlog.</li>'}</ul></div></section>

          <section class="panel min-w-0"><div class="panel-kopf"><h3 class="mr-auto text-lg font-semibold">Integriertes Inkrement</h3>
            ${aktiv ? btn('Integration durchführen', 'integrationDialog', { recht: 'integration', klasse: 'btn-primaer btn-klein' }) : ''}</div>
            <div class="panel-koerper space-y-4">
              ${sp ? `<div class="rounded-md ${erreicht ? 'bg-gruen-hauch text-gruen' : 'bg-gelb-hauch text-gelb'} px-3 py-2 text-sm font-medium">${erreicht ? 'Das integrierte Inkrement steht: Alle Stories sind fertig und die letzte Integration war erfolgreich.' : 'Das integrierte Inkrement steht noch nicht.'}</div>
              <ul class="space-y-1 text-sm"><li>${stories.length && fertig === stories.length ? '✓' : '○'} Alle Stories abgenommen (${fertig} von ${stories.length})</li>
                <li>${letzte && letzte.ok ? '✓' : '○'} Letzte Integration erfolgreich${letzte ? ` (Tag ${letzte.tag})` : ' (noch keine durchgeführt)'}</li></ul>
              <ul class="divide-y divide-linie">${sp.integration.map((i) => `<li class="flex items-start gap-2 py-2 text-sm"><span class="badge ${i.ok ? 'badge-gruen' : 'badge-rot'}">${i.ok ? 'grün' : 'rot'}</span><span class="mr-auto">${e(i.text) || '<span class="text-leise">ohne Notiz</span>'}</span><span class="text-xs text-leise">Tag ${i.tag}</span></li>`).join('') || '<li class="py-2 text-sm text-leise">Noch keine Integration durchgeführt.</li>'}</ul>` : '<p class="text-sm text-leise">Sobald ein Sprint läuft, haltet ihr hier fest, wann die Arbeit der Teams zusammengeführt und getestet wurde.</p>'}
              <p class="hilfe">Integriert wird laufend, nicht erst am Sprintende. So zeigen sich Probleme zwischen den Teams früh.</p></div></section>
        </div>`;
    },
  };

  Object.assign(PMA.aktionen, {
    abhaengigkeitLoeschen: (el) => app().tu((z) => M.abhaengigkeitLoeschen(z, el.dataset.id)),
    abhaengigkeitDialog() {
      const z = app().z;
      const offene = z.stories.filter((s) => s.status !== 'fertig');
      if (offene.length < 2) { ui.toast('Dafür braucht es mindestens zwei Stories im Product Backlog oder Sprint.', 'fehler'); return; }
      const optionen = (waehlbar) => offene.map((s) => `<option value="${s.id}">${e(s.titel)}${s.teamId ? ` (${e(M.team(z, s.teamId).name)})` : ''}</option>`).join('');
      ui.dialog({
        titel: 'Abhängigkeit erfassen', knopf: 'Erfassen',
        inhalt: `<div><label class="label" for="d-von">Diese Story …</label><select id="d-von" name="von" class="select">${optionen()}</select></div>
          <div><label class="label" for="d-auf">… braucht als Voraussetzung:</label><select id="d-auf" name="auf" class="select">${optionen()}</select></div>`,
        onSubmit(fd) {
          const r = M.abhaengigkeitSetzen(z, String(fd.get('von')), String(fd.get('auf')));
          if (!r.ok) return r.fehler;
          app().sichern();
          app().zeichne();
        },
      });
    },
    integrationDialog() {
      const z = app().z;
      const sp = M.aktiverSprint(z);
      if (!sp) return;
      ui.dialog({
        titel: `Integration an Tag ${sp.tag}`, knopf: 'Festhalten',
        inhalt: `<p class="text-sm text-leise">Die Arbeit aller Teams wird zusammengeführt, gebaut und getestet. Wie ist es ausgegangen?</p>
          <fieldset class="grid gap-2 sm:grid-cols-2"><legend class="sr-only">Ergebnis</legend>
            <label class="flex cursor-pointer gap-2 rounded-md border border-linie p-3 has-[:checked]:border-gruen has-[:checked]:bg-gruen-hauch"><input type="radio" name="ergebnis" value="ok" class="mt-1 accent-gruen" checked><span><strong>Erfolgreich</strong><br><span class="text-xs text-leise">Build grün, Tests bestanden</span></span></label>
            <label class="flex cursor-pointer gap-2 rounded-md border border-linie p-3 has-[:checked]:border-rot has-[:checked]:bg-rot-hauch"><input type="radio" name="ergebnis" value="fehler" class="mt-1 accent-rot"><span><strong>Fehlgeschlagen</strong><br><span class="text-xs text-leise">Konflikte oder rote Tests</span></span></label></fieldset>
          <div><label class="label" for="d-itext">Notiz</label><textarea id="d-itext" name="text" rows="3" class="textarea" placeholder="Zum Beispiel: Schnittstelle zwischen Alpha und Beta angepasst"></textarea></div>`,
        onSubmit(fd) {
          const r = M.integrationErfassen(z, sp.id, fd.get('ergebnis') === 'ok', fd.get('text'));
          if (!r.ok) return r.fehler;
          app().sichern();
          app().zeichne();
        },
      });
    },
  });
})(typeof self !== 'undefined' ? self : this);
