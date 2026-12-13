/* PM-Agile – kleine Hilfen für Darstellung, Dialoge und Meldungen. */
(function (root) {
  'use strict';
  const PMA = (root.PMA = root.PMA || {});
  PMA.ansichten = PMA.ansichten || {};
  PMA.aktionen = PMA.aktionen || {};
  const M = () => PMA.modell;

  const e = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  /* Vollständige Klassennamen, damit Tailwind sie beim Bauen findet. */
  const FARBE = {
    wein: { chip: 'border-wein/30 bg-wein-hauch text-wein', balken: 'bg-wein', rand: 'border-t-wein' },
    blau: { chip: 'border-blau/30 bg-blau-hauch text-blau', balken: 'bg-blau', rand: 'border-t-blau' },
    gruen: { chip: 'border-gruen/30 bg-gruen-hauch text-gruen', balken: 'bg-gruen', rand: 'border-t-gruen' },
    gelb: { chip: 'border-gelb/30 bg-gelb-hauch text-gelb', balken: 'bg-gelb', rand: 'border-t-gelb' },
    tinte: { chip: 'border-tinte/25 bg-spalte text-tinte', balken: 'bg-tinte', rand: 'border-t-tinte' },
    leise: { chip: 'border-linie bg-papier text-leise', balken: 'bg-leise', rand: 'border-t-leise' },
  };
  const farbe = (name) => FARBE[name] || FARBE.leise;

  /* Teamname als farbiges Etikett (nur im Nexus-Modus gefüllt). */
  const teamChip = (z, id) => {
    const t = M().team(z, id);
    return t ? `<span class="badge ${farbe(t.farbe).chip}">${e(t.name)}</span>` : '<span class="badge border-dashed text-leise">Team offen</span>';
  };

  const PHASE_RAND = { zu: 'border-t-leise', in: 'border-t-blau', test: 'border-t-gelb', fertig: 'border-t-gruen' };

  const initialen = (name) => String(name || '?').replace(/^Dr\.\s*/, '').split(/\s+/).map((t) => t[0]).slice(0, 2).join('').toUpperCase();

  function datum(d) {
    return d.toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' });
  }
  const tagDatum = (sp, n) => datum(M().arbeitstag(sp.start, n));

  /* Schaltfläche; bei fehlendem Recht bleibt sie klickbar und erklärt, wer zuständig ist. */
  function btn(text, aktion, o) {
    o = o || {};
    const gesperrt = o.recht && !M().darf(PMA.app.rolle, o.recht);
    const daten = Object.entries(o.daten || {}).map(([k, v]) => ` data-${k}="${e(v)}"`).join('');
    const titel = gesperrt ? ` title="Zuständig: ${e(M().wer(o.recht))}"` : o.titel ? ` title="${e(o.titel)}"` : '';
    const label = o.label ? ` aria-label="${e(o.label)}"` : '';
    return `<button type="button" class="btn ${o.klasse || 'btn-rand'}${gesperrt ? ' gesperrt' : ''}" data-aktion="${aktion}"${o.recht ? ` data-recht="${o.recht}"` : ''}${daten}${titel}${label}>${text}</button>`;
  }

  function info(titel, text) {
    return `<details class="panel mb-4 group" data-bleibt><summary class="flex cursor-pointer list-none items-center gap-2 px-4 py-2.5 text-sm font-medium text-tinte focus-visible:outline-2 focus-visible:outline-wein">
      <span class="inline-flex h-5 w-5 items-center justify-center rounded-full bg-blau-hauch text-xs font-semibold text-blau" aria-hidden="true">i</span>${e(titel)}
      <span class="ml-auto text-xs font-normal text-leise group-open:hidden">aufklappen</span></summary>
      <div class="border-t border-linie px-4 py-3 text-sm leading-relaxed text-text">${text}</div></details>`;
  }

  /* ---------- Meldungen ---------- */
  let toastTimer = 0;
  function toast(text, art) {
    const feld = document.getElementById('meldung');
    const box = document.getElementById('toast');
    if (!feld || !box) return;
    feld.textContent = text;
    const klassen = art === 'fehler' ? 'border-rot/40 bg-rot-hauch text-rot' : art === 'ok' ? 'border-gruen/40 bg-gruen-hauch text-gruen' : 'border-linie bg-flaeche text-tinte';
    box.className = `fixed bottom-4 left-1/2 z-50 w-[min(92vw,34rem)] -translate-x-1/2 rounded-md border px-4 py-3 text-sm shadow-lg ${klassen}`;
    box.textContent = text;
    box.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { box.hidden = true; }, art === 'fehler' ? 7000 : 4000);
  }

  /* ---------- Dialog ---------- */
  let aktuell = null;
  function dialog(o) {
    const d = document.getElementById('dlg');
    aktuell = o;
    const inhalt = typeof o.inhalt === 'function' ? o.inhalt() : o.inhalt;
    d.className = 'm-auto max-h-[92vh] overflow-y-auto rounded-lg border border-linie bg-flaeche p-0 text-text shadow-xl';
    d.style.width = `min(94vw, ${o.breit || '36rem'})`;
    d.innerHTML = `<form id="dlg-form" novalidate>
      <div class="flex items-start gap-3 border-b border-linie px-5 py-4"><h2 class="mr-auto text-lg font-semibold">${e(o.titel)}</h2>
        <button type="button" class="btn btn-rand btn-icon" data-aktion="dialogSchliessen" aria-label="Schließen">✕</button></div>
      <div id="dlg-inhalt" class="space-y-4 px-5 py-4">${inhalt}</div>
      <p id="dlg-fehler" class="mx-5 mb-3 hidden rounded-md border border-rot/30 bg-rot-hauch px-3 py-2 text-sm text-rot" role="alert"></p>
      <div class="flex flex-wrap justify-end gap-2 border-t border-linie bg-papier px-5 py-3">${o.extra || ''}
        <button type="button" class="btn btn-rand" data-aktion="dialogSchliessen">${o.abbrechen || 'Abbrechen'}</button>
        ${o.onSubmit ? `<button type="submit" class="btn ${o.gefahr ? 'btn-gefahr' : 'btn-primaer'}">${e(o.knopf || 'Speichern')}</button>` : ''}</div></form>`;
    const form = d.querySelector('#dlg-form');
    form.addEventListener('submit', (ev) => {
      ev.preventDefault();
      if (!o.onSubmit) return;
      const fehler = o.onSubmit(new FormData(form));
      if (fehler) zeigeFehler(fehler);
      else schliesse();
    });
    if (!d.open) d.showModal();
    const erstes = d.querySelector('input:not([type=hidden]),textarea,select');
    if (erstes && !o.ohneFokus) erstes.focus();
  }
  function dialogAktualisieren() {
    if (!aktuell) return;
    const ziel = document.getElementById('dlg-inhalt');
    if (ziel) ziel.innerHTML = typeof aktuell.inhalt === 'function' ? aktuell.inhalt() : aktuell.inhalt;
  }
  function zeigeFehler(text) {
    const f = document.getElementById('dlg-fehler');
    if (!f) return;
    f.textContent = text;
    f.classList.toggle('hidden', !text);
  }
  function schliesse() {
    const d = document.getElementById('dlg');
    if (d.open) d.close();
    aktuell = null;
  }
  function bestaetigen(o, beiJa) {
    dialog({ titel: o.titel, knopf: o.knopf || 'Ja', gefahr: o.gefahr, abbrechen: 'Abbrechen', ohneFokus: true,
      inhalt: `<p class="text-sm leading-relaxed">${o.text}</p>`, onSubmit: () => { beiJa(); } });
  }

  /* ---------- Diagramme ---------- */
  function burndownSvg(bd) {
    const B = 440, H = 200, l = 38, r = 10, o = 12, u = 28;
    const w = B - l - r, h = H - o - u;
    const max = Math.max(bd.gesamt, 1);
    const x = (t) => l + (w * t) / bd.dauer;
    const y = (v) => o + h - (h * v) / max;
    const linie = (reihe) => reihe.map((v, t) => `${t ? 'L' : 'M'}${x(t).toFixed(1)},${y(v).toFixed(1)}`).join(' ');
    const rasterY = [0, 0.5, 1].map((p) => Math.round(max * p));
    const letzter = bd.ist.length - 1;
    return `<svg viewBox="0 0 ${B} ${H}" class="w-full" role="img" aria-label="Burndown: ${bd.ist[letzter]} von ${bd.gesamt} Punkten offen an Tag ${letzter}">
      ${rasterY.map((v) => `<line x1="${l}" x2="${B - r}" y1="${y(v)}" y2="${y(v)}" class="stroke-linie" stroke-width="1"/><text x="${l - 6}" y="${y(v) + 4}" text-anchor="end" class="fill-leise" font-size="11">${v}</text>`).join('')}
      ${Array.from({ length: bd.dauer + 1 }, (_, t) => (t % 2 === 0 ? `<text x="${x(t)}" y="${H - 8}" text-anchor="middle" class="fill-leise" font-size="11">${t}</text>` : '')).join('')}
      <path d="${linie(bd.ideal)}" fill="none" class="stroke-leise" stroke-width="1.5" stroke-dasharray="5 4"/>
      <path d="${linie(bd.ist)}" fill="none" class="stroke-wein" stroke-width="2.5" stroke-linejoin="round"/>
      ${bd.ist.map((v, t) => `<circle cx="${x(t)}" cy="${y(v)}" r="3.5" class="fill-wein"/>`).join('')}
    </svg>`;
  }

  /* ---------- Karten-Bausteine (Sprint-Aufgaben und Kanban) ---------- */
  const PRIO = {
    niedrig: 'border-linie bg-papier text-leise',
    mittel: 'border-blau/30 bg-blau-hauch text-blau',
    hoch: 'border-gelb/30 bg-gelb-hauch text-gelb',
    kritisch: 'border-rot/30 bg-rot-hauch text-rot',
  };
  const prioChip = (p) => (p ? `<span class="badge ${PRIO[p] || PRIO.mittel}">${e(p[0].toUpperCase() + p.slice(1))}</span>` : '');
  const kurzDatum = (iso) => (iso ? new Date(iso + 'T12:00:00').toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: '2-digit' }) : '');
  const faelligChip = (iso, erledigt) => {
    if (!iso) return '';
    const spaet = !erledigt && M().ueberfaellig(iso);
    return `<span class="${spaet ? 'font-semibold text-rot' : ''}" title="${spaet ? 'Überfällig' : 'Fällig'}">${spaet ? 'überfällig ' : 'fällig '}${kurzDatum(iso)}</span>`;
  };
  const checkChip = (liste) => {
    if (!liste || !liste.length) return '';
    const fertig = liste.filter((p) => p.erledigt).length;
    return `<span class="${fertig === liste.length ? 'text-gruen' : ''}" title="Checkliste">☑ ${fertig}/${liste.length}</span>`;
  };
  /* Checkliste als Text: ein Punkt je Zeile, erledigte beginnen mit „[x] “. */
  const checklisteText = (liste) => (liste || []).map((p) => `${p.erledigt ? '[x] ' : ''}${p.text}`).join('\n');
  const checklisteAusText = (text) => String(text || '').split('\n').map((z) => z.trim()).filter(Boolean)
    .map((z) => { const m = /^\[(x|X| )?\]\s*(.*)$/.exec(z); return m ? { text: m[2], erledigt: !!m[1] && m[1] !== ' ' } : { text: z, erledigt: false }; });

  PMA.ui = { e, farbe, teamChip, PHASE_RAND, initialen, datum, tagDatum, btn, info, toast, dialog, dialogAktualisieren, zeigeFehler, schliesse, bestaetigen, burndownSvg,
    prioChip, kurzDatum, faelligChip, checkChip, checklisteText, checklisteAusText };
})(typeof self !== 'undefined' ? self : this);
