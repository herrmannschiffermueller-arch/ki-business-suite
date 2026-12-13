/* PM-Agile – Kanban-Board (übernommen aus Ki-Tools/kanban-board): Karten, Drag & Drop mit Position, Eingabemaske, Suche, Filter, WIP-Limits. */
(function (root) {
  'use strict';
  const PMA = root.PMA;
  const M = PMA.modell;
  const ui = PMA.ui;
  const { e, btn } = ui;
  const app = () => PMA.app;

  const filter = { suche: '', prioritaet: '', personId: '', label: '' };
  const personName = (z, id) => (M.person(z, id) || { name: '' }).name;
  const gross = (t) => t[0].toUpperCase() + t.slice(1);
  const zahlDe = (n) => Number(n).toLocaleString('de-DE', { maximumFractionDigits: 1 });

  function karte(z, k) {
    const i = M.PHASEN_FOLGE.indexOf(k.phase);
    const gesamt = (k.checkliste || []).length;
    const erledigt = (k.checkliste || []).filter((p) => p.erledigt).length;
    const prozent = k.fortschritt || 0;
    const name = personName(z, k.personId);
    return `<article class="agil-karte" draggable="true" data-karte="${k.id}">
      <div class="mb-1.5 flex flex-wrap items-center gap-1.5"><span class="badge">${e(k.art)}</span>${ui.prioChip(k.prioritaet)}</div>
      <button type="button" class="block w-full rounded text-left text-sm leading-snug font-semibold text-tinte hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-wein" data-aktion="karteDialog" data-id="${k.id}">${e(k.titel)}</button>
      ${k.auftraggeber ? `<p class="mt-0.5 text-xs text-leise">für ${e(k.auftraggeber)}</p>` : ''}
      ${(k.labels || []).length ? `<div class="mt-2 flex flex-wrap gap-1">${k.labels.map((l) => `<button type="button" class="rounded bg-papier px-1.5 py-0.5 text-[11px] text-leise hover:text-wein" data-aktion="kanbanLabel" data-label="${e(l)}" title="Nach diesem Label filtern">${e(l)}</button>`).join('')}</div>` : ''}
      ${gesamt || prozent ? `<div class="mt-2.5"><div class="mb-1 flex justify-between text-[11px] text-leise"><span>${gesamt ? `${erledigt} von ${gesamt} Punkten` : 'Fortschritt'}</span><span>${prozent} %</span></div>
        <div class="h-1.5 overflow-hidden rounded-full bg-spalte" role="progressbar" aria-valuenow="${prozent}" aria-valuemin="0" aria-valuemax="100" aria-label="Fortschritt"><div class="h-full rounded-full ${prozent >= 100 ? 'bg-gruen' : 'bg-wein'}" style="width:${prozent}%"></div></div></div>` : ''}
      <div class="mt-2.5 flex items-center justify-between gap-2 text-xs">
        <div class="flex min-w-0 flex-wrap items-center gap-x-2.5 gap-y-1 text-leise">
          ${name ? `<span class="inline-flex items-center gap-1"><span class="inline-flex h-5 w-5 items-center justify-center rounded-full bg-spalte text-[10px] font-semibold text-tinte" aria-hidden="true">${e(ui.initialen(name))}</span><span class="truncate">${e(name)}</span></span>` : ''}
          ${ui.faelligChip(k.faellig, k.phase === 'fertig')}
          ${k.aufwand != null ? `<span>${zahlDe(k.aufwand)} Std.</span>` : ''}</div>
        <div class="flex shrink-0 gap-1">
          ${btn('‹', 'karteZurueck', { klasse: 'btn-rand btn-icon' + (i === 0 ? ' invisible' : ''), daten: { id: k.id }, label: 'Eine Phase zurück' })}
          ${btn('›', 'karteVor', { klasse: 'btn-rand btn-icon' + (i === 3 ? ' invisible' : ''), daten: { id: k.id }, label: 'Eine Phase weiter' })}</div></div></article>`;
  }

  function filterLeiste(z) {
    const labels = [...new Set(z.karten.flatMap((k) => k.labels || []))].sort((a, b) => a.localeCompare(b, 'de'));
    const aktiv = filter.suche || filter.prioritaet || filter.personId || filter.label;
    return `<div class="mb-3 flex flex-wrap items-center gap-2">
      <label class="sr-only" for="k-suche">Suchen</label><input id="k-suche" type="search" class="input w-56" placeholder="Suchen …" value="${e(filter.suche)}" data-eingabe="kanbanSuche" autocomplete="off">
      <label class="sr-only" for="k-prio">Priorität</label><select id="k-prio" class="select w-40" data-aenderung="kanbanFilter" data-feld="prioritaet"><option value="">Alle Prioritäten</option>${M.PRIORITAETEN.map((p) => `<option value="${p}"${filter.prioritaet === p ? ' selected' : ''}>${gross(p)}</option>`).join('')}</select>
      <label class="sr-only" for="k-person">Verantwortlich</label><select id="k-person" class="select w-48" data-aenderung="kanbanFilter" data-feld="personId"><option value="">Alle Verantwortlichen</option>${z.personen.map((p) => `<option value="${p.id}"${filter.personId === p.id ? ' selected' : ''}>${e(p.name)}</option>`).join('')}</select>
      ${labels.length ? `<label class="sr-only" for="k-label">Label</label><select id="k-label" class="select w-40" data-aenderung="kanbanFilter" data-feld="label"><option value="">Alle Labels</option>${labels.map((l) => `<option value="${e(l)}"${filter.label === l ? ' selected' : ''}>${e(l)}</option>`).join('')}</select>` : ''}
      ${aktiv ? btn('Filter zurücksetzen', 'kanbanFilterAus', { klasse: 'btn-rand btn-klein' }) : ''}
      <span class="ml-auto">${btn('Neue Karte', 'karteDialog', { klasse: 'btn-primaer' })}</span></div>`;
  }

  function spalten(z) {
    const gezeigt = new Set(M.kanbanFilter(z, filter).map((k) => k.id));
    return `<div class="grid gap-3 md:grid-cols-2 2xl:grid-cols-4">${M.PHASEN_FOLGE.map((ph) => {
      const alle = z.karten.filter((k) => k.phase === ph);
      const liste = alle.filter((k) => gezeigt.has(k.id));
      const w = M.wipStatus(z, ph);
      return `<section class="spalte flex min-h-48 flex-col rounded-lg border-t-4 ${ui.PHASE_RAND[ph]} ${w.ueber ? 'bg-rot-hauch' : 'bg-spalte'} p-2" data-kspalte="${ph}" aria-label="${M.PHASEN[ph]}">
        <h3 class="flex items-center gap-2 px-1.5 py-1 text-sm font-semibold text-tinte">${M.PHASEN[ph]}
          <span class="badge${w.ueber ? ' badge-rot' : ''}" title="${w.limit ? `WIP-Limit ${w.limit}` : 'ohne WIP-Limit'}">${liste.length === alle.length ? alle.length : `${liste.length} von ${alle.length}`}${w.limit ? ` / ${w.limit}` : ''}</span></h3>
        ${w.ueber ? '<p class="px-1.5 pb-1 text-xs text-rot">WIP-Limit überschritten: erst fertig machen, dann Neues ziehen.</p>' : ''}
        <div class="flex flex-1 flex-col gap-2" data-kliste="${ph}">${liste.map((k) => karte(z, k)).join('') || '<p class="px-2 py-4 text-center text-xs text-leise">Keine Karten</p>'}</div></section>`;
    }).join('')}</div>`;
  }

  PMA.ansichten.kanban = {
    render() {
      const z = app().z;
      return `${ui.info('Das Kanban-Board', 'Jede Karte durchläuft vier Phasen. Zieh Karten per Drag &amp; Drop an die gewünschte Stelle oder nutze die Pfeile. Ein Klick auf den Titel öffnet die Eingabemaske. Die Zahl im Spaltenkopf zeigt Karten und WIP-Limit.')}
        ${filterLeiste(z)}<div id="k-spalten">${spalten(z)}</div>`;
    },
  };

  PMA.ansichten.kanbanUeberblick = {
    render() {
      const z = app().z;
      const fertig = z.karten.filter((k) => k.phase === 'fertig').length;
      const spaet = z.karten.filter((k) => k.phase !== 'fertig' && M.ueberfaellig(k.faellig)).length;
      const prinzipien = [
        ['Arbeit sichtbar machen', 'Jede Aufgabe ist eine Karte, jede Phase eine Spalte.'],
        ['Work in Progress begrenzen', 'WIP-Limits verhindern, dass zu viel gleichzeitig angefangen wird.'],
        ['Fluss steuern', 'Engpässe erkennen und beheben, statt mehr Arbeit nachzuschieben.'],
        ['Regeln explizit machen', 'Die Definition of Done sagt, wann eine Karte nach „Erledigt“ darf.'],
        ['Kontinuierlich verbessern', 'Regelmäßig auf das Board schauen: Wo staut es sich, was hilft?'],
      ];
      return `<div class="grid gap-4 lg:grid-cols-[1.3fr_1fr]">
        <section class="panel"><div class="panel-kopf"><h2 class="text-lg font-semibold">Kanban-Prinzipien</h2></div>
          <ol class="panel-koerper space-y-3">${prinzipien.map(([t, x], i) => `<li class="flex gap-3"><span class="mt-0.5 inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-akzent text-xs font-semibold text-akzent-text">${i + 1}</span><span><strong class="text-tinte">${e(t)}</strong><br><span class="text-sm text-leise">${e(x)}</span></span></li>`).join('')}</ol></section>
        <section class="panel"><div class="panel-kopf"><h2 class="text-lg font-semibold">Stand</h2></div>
          <ul class="panel-koerper space-y-2 text-sm">${M.PHASEN_FOLGE.map((ph) => { const w = M.wipStatus(z, ph); return `<li class="flex justify-between"><span>${e(M.PHASEN[ph])}</span><span class="${w.ueber ? 'font-semibold text-rot' : 'text-leise'}">${w.anzahl}${w.limit ? ` / ${w.limit}` : ''}</span></li>`; }).join('')}
            <li class="flex justify-between border-t border-linie pt-2"><span>Erledigt gesamt</span><span class="text-leise">${fertig} von ${z.karten.length}</span></li>
            <li class="flex justify-between"><span>Überfällig</span><span class="${spaet ? 'font-semibold text-rot' : 'text-leise'}">${spaet}</span></li></ul></section></div>`;
    },
  };

  /* Nur die Spalten neu zeichnen, damit das Suchfeld den Fokus behält. */
  function spaltenNeu() {
    const ziel = document.getElementById('k-spalten');
    if (ziel) ziel.innerHTML = spalten(app().z);
  }

  function schiebe(id, richtung) {
    const k = M.karte(app().z, id);
    const ziel = k && M.PHASEN_FOLGE[M.PHASEN_FOLGE.indexOf(k.phase) + richtung];
    if (ziel) app().tu((z) => M.karteVerschieben(z, id, ziel));
  }

  Object.assign(PMA.aktionen, {
    kanbanSuche(el) { filter.suche = el.value; spaltenNeu(); },
    kanbanFortschritt(el) { const o = document.getElementById('k-fort-wert'); if (o) o.value = el.value; },
    kanbanFilter(el) { filter[el.dataset.feld] = el.value; app().zeichne(); },
    kanbanLabel(el) { filter.label = el.dataset.label; app().zeichne(); },
    kanbanFilterAus() { Object.assign(filter, { suche: '', prioritaet: '', personId: '', label: '' }); app().zeichne(); },
    karteVor: (el) => schiebe(el.dataset.id, 1),
    karteZurueck: (el) => schiebe(el.dataset.id, -1),

    karteDialog(el) {
      const z = app().z;
      const k = el.dataset.id ? M.karte(z, el.dataset.id) : null;
      const w = (f, std) => e(k && k[f] != null ? k[f] : std);
      const opt = (liste, aktuell, text) => liste.map((x) => `<option value="${e(x)}"${x === aktuell ? ' selected' : ''}>${e(text ? text(x) : x)}</option>`).join('');
      ui.dialog({
        titel: k ? 'Karte bearbeiten' : 'Neue Karte', breit: '46rem',
        inhalt: `<div><label class="label" for="k-titel">Titel</label><input id="k-titel" name="titel" class="input" maxlength="120" value="${w('titel', '')}"></div>
          <div><label class="label" for="k-besch">Beschreibung</label><textarea id="k-besch" name="beschreibung" rows="3" class="textarea" maxlength="2000">${w('beschreibung', '')}</textarea></div>
          <div class="grid gap-3 sm:grid-cols-3">
            <div><label class="label" for="k-art">Art</label><select id="k-art" name="art" class="select">${opt(M.ARTEN, k ? k.art : 'Aufgabe')}</select></div>
            <div><label class="label" for="k-phase">Phase</label><select id="k-phase" name="phase" class="select">${M.PHASEN_FOLGE.map((ph) => `<option value="${ph}"${(k ? k.phase : 'zu') === ph ? ' selected' : ''}>${e(M.PHASEN[ph])}</option>`).join('')}</select></div>
            <div><label class="label" for="k-prio">Priorität</label><select id="k-prio" name="prioritaet" class="select">${opt(M.PRIORITAETEN, k ? k.prioritaet : 'mittel', gross)}</select></div>
            <div><label class="label" for="k-person">Verantwortlich</label><select id="k-person" name="personId" class="select"><option value="">Offen</option>${z.personen.map((p) => `<option value="${p.id}"${k && k.personId === p.id ? ' selected' : ''}>${e(p.name)}</option>`).join('')}</select></div>
            <div class="sm:col-span-2"><label class="label" for="k-auftrag">Auftraggeber</label><input id="k-auftrag" name="auftraggeber" class="input" maxlength="60" value="${w('auftraggeber', '')}"></div>
            <div><label class="label" for="k-start">Start</label><input id="k-start" name="start" type="date" class="input" value="${w('start', '')}"></div>
            <div><label class="label" for="k-faellig">Fällig am</label><input id="k-faellig" name="faellig" type="date" class="input" value="${w('faellig', '')}"></div>
            <div><label class="label" for="k-aufwand">Aufwand (Std.)</label><input id="k-aufwand" name="aufwand" inputmode="decimal" class="input" value="${k && k.aufwand != null ? e(zahlDe(k.aufwand)) : ''}"></div>
          </div>
          <div><label class="label" for="k-fort">Fortschritt: <output id="k-fort-wert">${w('fortschritt', 0)}</output> %</label><input id="k-fort" name="fortschritt" type="range" min="0" max="100" step="5" class="w-full accent-wein" value="${w('fortschritt', 0)}" data-eingabe="kanbanFortschritt"></div>
          <div><label class="label" for="k-labels">Labels (durch Komma getrennt)</label><input id="k-labels" name="labels" class="input" value="${e((k ? k.labels : []).join(', '))}" placeholder="Zum Beispiel: Vertrieb, Kunde A"></div>
          <div><label class="label" for="k-check">Checkliste</label><textarea id="k-check" name="checkliste" rows="4" class="textarea" placeholder="Ein Punkt je Zeile">${e(ui.checklisteText(k && k.checkliste))}</textarea>
            <p class="hilfe">Ein Punkt je Zeile; erledigte Punkte beginnen mit [x].</p></div>
          <div><label class="label" for="k-abnahme">Abnahmekriterien</label><textarea id="k-abnahme" name="abnahme" rows="3" class="textarea" maxlength="2000">${w('abnahme', '')}</textarea></div>`,
        extra: k ? `<button type="button" class="btn btn-gefahr mr-auto" data-aktion="karteLoeschenFrage" data-id="${k.id}">Löschen</button>` : '',
        onSubmit(fd) {
          const d = Object.fromEntries(fd);
          d.id = k && k.id;
          d.checkliste = ui.checklisteAusText(d.checkliste);
          const r = M.karteSpeichern(z, d);
          if (!r.ok) return r.fehler;
          app().sichern();
          app().zeichne();
          ui.toast(k ? 'Karte gespeichert.' : 'Karte angelegt.', 'ok');
        },
      });
    },
    karteLoeschenFrage(el) {
      const k = M.karte(app().z, el.dataset.id);
      if (!k) return;
      ui.bestaetigen({ titel: 'Karte löschen?', knopf: 'Endgültig löschen', gefahr: true, text: `„${e(k.titel)}“ wird gelöscht. Das lässt sich nicht rückgängig machen.` },
        () => app().tu((z) => M.karteLoeschen(z, k.id), 'Karte gelöscht.'));
    },
  });

  /* ---------- Drag & Drop mit Position innerhalb der Spalte ---------- */
  let gezogen = null;
  function zielIndex(liste, y) {
    const karten = [...liste.querySelectorAll('[data-karte]')].filter((x) => x.dataset.karte !== gezogen);
    const i = karten.findIndex((x) => { const r = x.getBoundingClientRect(); return y < r.top + r.height / 2; });
    return i < 0 ? karten.length : i;
  }
  document.addEventListener('dragstart', (ev) => {
    const k = ev.target.closest && ev.target.closest('[data-karte]');
    if (!k) return;
    gezogen = k.dataset.karte;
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
    const s = ev.target.closest && ev.target.closest('[data-kspalte]');
    if (!s || !gezogen) return;
    ev.preventDefault();
    document.querySelectorAll('.spalte.ziel').forEach((x) => { if (x !== s) x.classList.remove('ziel'); });
    s.classList.add('ziel');
  });
  document.addEventListener('drop', (ev) => {
    const s = ev.target.closest && ev.target.closest('[data-kspalte]');
    if (!s || !gezogen) return;
    ev.preventDefault();
    const id = gezogen;
    gezogen = null;
    const z = app().z;
    // Bei aktivem Filter sind nicht alle Karten sichtbar: Position auf die volle Spalte umrechnen.
    const liste = s.querySelector('[data-kliste]');
    const sichtbar = [...liste.querySelectorAll('[data-karte]')].map((x) => x.dataset.karte).filter((x) => x !== id);
    const i = zielIndex(liste, ev.clientY);
    const alle = z.karten.filter((k) => k.phase === s.dataset.kspalte && k.id !== id).map((k) => k.id);
    const index = i < sichtbar.length ? alle.indexOf(sichtbar[i]) : (sichtbar.length ? alle.indexOf(sichtbar[sichtbar.length - 1]) + 1 : alle.length);
    app().tu((zz) => M.karteVerschieben(zz, id, s.dataset.kspalte, index));
  });
})(typeof self !== 'undefined' ? self : this);
