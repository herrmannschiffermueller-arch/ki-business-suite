/* Agile Projekte (aus PM-Agile) – Übersicht: alle agilen Projekte der Organisation, neues Projekt, Archiv, Löschen. */
(function (root) {
  'use strict';
  const PMA = root.PMA;
  const M = PMA.modell;
  const ui = PMA.ui;
  const S = PMA.speicher;
  const { e } = ui;
  const app = () => PMA.app;

  const DAUER = [[5, '1 Woche (5 Arbeitstage)'], [10, '2 Wochen (10 Arbeitstage)'], [15, '3 Wochen (15 Arbeitstage)'], [20, '4 Wochen (20 Arbeitstage)']];
  const TYP_CHIP = { scrum: 'badge-blau', nexus: 'badge-wein', kanban: 'badge-gruen' };
  const TYP_TEXT = {
    scrum: 'Ein Scrum Team, ein Product Backlog, Sprints mit festem Rhythmus.',
    nexus: 'Skaliertes Scrum: 3 bis 9 Teams an einem Produkt.',
    kanban: 'Kontinuierlicher Fluss ohne Sprints, mit WIP-Limits.',
  };

  const zeitpunkt = (s) => {
    if (!s) return '';
    const d = new Date(String(s).replace(' ', 'T'));
    return Number.isNaN(d.getTime()) ? s : d.toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  };

  function stand(p) {
    const k = p.kennzahlen || {};
    if (p.typ === 'kanban') return `${k.kartenOffen || 0} offene von ${k.karten || 0} Karten`;
    if (k.sprintNr) {
      const tag = Math.min(k.sprintDauer || 0, M.arbeitstageSeit(k.sprintStart, M.isoDatum(new Date())));
      return `Sprint ${k.sprintNr} läuft · Tag ${tag} von ${k.sprintDauer}`;
    }
    return `Kein Sprint aktiv · ${k.backlog || 0} Stories im Backlog`;
  }

  function karte(p) {
    const k = p.kennzahlen || {};
    return `<article class="panel flex flex-col">
      <a href="#p=${p.id}" class="panel-koerper block flex-1 rounded-t-lg hover:bg-papier focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-wein">
        <div class="flex items-start gap-2"><h3 class="mr-auto text-lg leading-snug font-semibold text-tinte">${e(p.name)}</h3><span class="badge ${TYP_CHIP[p.typ] || ''}">${e(M.FRAMEWORKS[p.typ] || p.typ)}</span></div>
        ${k.vision ? `<p class="mt-1 line-clamp-2 text-sm text-leise">${e(k.vision)}</p>` : ''}
        <p class="mt-3 text-sm font-medium text-tinte">${e(stand(p))}</p>
        ${k.sprintZiel ? `<p class="mt-0.5 line-clamp-1 text-xs text-leise">Sprintziel: ${e(k.sprintZiel)}</p>` : ''}
      </a>
      <div class="flex flex-wrap items-center gap-2 border-t border-linie px-4 py-2 text-xs text-leise">
        <span class="mr-auto">${k.personen || 0} Personen · geändert ${e(zeitpunkt(p.geaendert_am))}${p.geaendert_von ? ` von ${e(p.geaendert_von)}` : ''}</span>
        <button type="button" class="btn btn-rand btn-klein" data-aktion="projektArchivieren" data-id="${p.id}" data-wert="${p.archiviert ? '0' : '1'}">${p.archiviert ? 'Wiederherstellen' : 'Archivieren'}</button>
        ${p.archiviert ? `<button type="button" class="btn btn-gefahr btn-klein" data-aktion="projektLoeschenDialog" data-id="${p.id}" data-name="${e(p.name)}">Löschen</button>` : ''}
      </div></article>`;
  }

  PMA.ansichten.projekte = {
    render() {
      const a = app();
      const kopf = `<div class="mb-4 flex flex-wrap items-center gap-3"><h2 class="mr-auto text-lg font-semibold">${a.archiv ? 'Archivierte Projekte' : 'Aktive Projekte'}</h2>
        <div class="flex gap-1" role="group" aria-label="Auswahl"><button type="button" class="tab" data-aktion="archivUmschalten" data-wert="0"${a.archiv ? '' : ' aria-current="page"'}>Aktiv</button><button type="button" class="tab" data-aktion="archivUmschalten" data-wert="1"${a.archiv ? ' aria-current="page"' : ''}>Archiv</button></div></div>`;
      if (a.liste === null) return `${kopf}<p class="py-10 text-center text-leise">Projekte werden geladen …</p>`;
      if (!a.liste.length) {
        return `${kopf}<div class="panel panel-koerper mx-auto max-w-2xl text-center">
          <p class="text-lg font-semibold text-tinte">${a.archiv ? 'Das Archiv ist leer' : 'Noch kein agiles Projekt'}</p>
          <p class="mx-auto mt-1 max-w-prose text-leise">${a.archiv ? 'Abgeschlossene Projekte lassen sich hier ablegen und bei Bedarf wiederherstellen oder endgültig löschen.' : 'Lege ein Scrum-, Nexus- oder Kanban-Projekt an. Alle Benutzer deiner Organisation sehen und bearbeiten es gemeinsam.'}</p>
          ${a.archiv ? '' : '<div class="mt-4"><button type="button" class="btn btn-primaer" data-aktion="projektNeuDialog">Neues agiles Projekt</button></div>'}</div>`;
      }
      return `${kopf}<div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">${a.liste.map(karte).join('')}</div>`;
    },
  };

  Object.assign(PMA.aktionen, {
    archivUmschalten(el) {
      app().archiv = el.dataset.wert === '1';
      app().listeLaden();
      app().zeichne();
    },

    projektNeuDialog() {
      ui.dialog({
        titel: 'Neues agiles Projekt', knopf: 'Projekt anlegen', breit: '40rem',
        inhalt: `<div><label class="label" for="n-name">Projektname</label><input id="n-name" name="name" class="input" maxlength="120" placeholder="Zum Beispiel: Kundenportal" autocomplete="off"></div>
          <fieldset><legend class="label">Vorgehensmodell</legend>
            <div class="grid gap-2 sm:grid-cols-3">${Object.entries(M.FRAMEWORKS).map(([k, n], i) => `<label class="flex cursor-pointer gap-2 rounded-md border border-linie p-3 has-[:checked]:border-wein has-[:checked]:bg-wein-hauch">
              <input type="radio" name="framework" value="${k}" class="mt-1 accent-wein"${i === 0 ? ' checked' : ''} data-aenderung="neuTypWechsel">
              <span><strong class="text-tinte">${e(k === 'nexus' ? 'Nexus' : n)}</strong><br><span class="text-xs text-leise">${e(TYP_TEXT[k])}</span></span></label>`).join('')}</div></fieldset>
          <div><label class="label" for="n-vision">Produktvision</label><textarea id="n-vision" name="vision" rows="2" class="textarea" placeholder="Wofür gibt es das Produkt, und für wen?"></textarea></div>
          <div><label class="label" for="n-ziel">Projektziel</label><textarea id="n-ziel" name="ziel" rows="2" class="textarea" placeholder="Woran erkennen wir, dass das Projekt gelungen ist?"></textarea></div>
          <div id="n-sprint"><label class="label" for="n-dauer">Länge eines Sprints</label>
            <select id="n-dauer" name="sprintDauer" class="select">${DAUER.map(([w, t]) => `<option value="${w}"${w === 10 ? ' selected' : ''}>${t}</option>`).join('')}</select></div>
          <p class="hilfe">Das Team trägst du danach im Reiter „Projekt“ ein.</p>`,
        onSubmit(fd) {
          const d = Object.fromEntries(fd);
          if (!String(d.name || '').trim()) return 'Bitte gib dem Projekt einen Namen.';
          PMA.anlegenUndOeffnen(M.projektAnlegen(d), 'Projekt angelegt.');
        },
      });
    },
    neuTypWechsel(el) {
      const feld = document.getElementById('n-sprint');
      if (feld) feld.hidden = el.value === 'kanban';
    },

    async projektArchivieren(el) {
      const archivieren = el.dataset.wert === '1';
      try {
        await S.archivieren(Number(el.dataset.id), archivieren);
        ui.toast(archivieren ? 'Projekt archiviert. Du findest es unter „Archiv“.' : 'Projekt wiederhergestellt.', 'ok');
        app().listeLaden();
      } catch (f) { ui.toast(f.message, 'fehler'); }
    },

    projektLoeschenDialog(el) {
      const id = Number(el.dataset.id);
      const name = el.dataset.name;
      ui.dialog({
        titel: 'Projekt endgültig löschen?', knopf: 'Endgültig löschen', gefahr: true,
        inhalt: `<p class="text-sm leading-relaxed">Das Projekt „${e(name)}“ wird mit allen Stories, Sprints und Karten aus der Datenbank gelöscht. Das lässt sich nicht rückgängig machen. Sichere es vorher über „Sichern“, wenn du es behalten möchtest.</p>
          <div><label class="label" for="l-name">Zur Bestätigung den Projektnamen eintippen</label><input id="l-name" name="name" class="input" autocomplete="off"></div>`,
        onSubmit(fd) {
          if (String(fd.get('name')).trim() !== name) return 'Der Name stimmt nicht überein.';
          S.loeschen(id).then(() => { ui.toast('Projekt gelöscht.', 'ok'); app().listeLaden(); }, (f) => ui.toast(f.message, 'fehler'));
        },
      });
    },

  });
})(typeof self !== 'undefined' ? self : this);
