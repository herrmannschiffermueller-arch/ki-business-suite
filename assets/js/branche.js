// Feld „Branche“: eigene Aufklappliste, in der die Gewerke unter „Handwerk“ erst auf Klick erscheinen und sich per
// Doppelklick wieder schließen (ein <select> kann das nicht). Das <select> bleibt das Formularfeld und liefert die
// Einträge; ohne JavaScript bleibt es als normales Pulldown sichtbar.
(function () {
  'use strict';

  const select = document.getElementById('f-branche');
  if (!select) return;

  const DOPPELKLICK_MS = 450;
  const zeile = 'flex w-full items-center justify-between gap-2 rounded-md px-3 text-left text-sm text-text cursor-pointer hover:bg-papier';

  const neu = (name, klassen) => {
    const e = document.createElement(name);
    if (klassen) e.className = klassen;
    return e;
  };
  const winkel = () => {
    const s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    s.setAttribute('viewBox', '0 0 24 24');
    s.setAttribute('class', 'size-4 shrink-0');
    s.setAttribute('aria-hidden', 'true');
    s.style.cssText = 'fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round';
    const p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    p.setAttribute('d', 'm6 9 6 6 6-6');
    s.appendChild(p);
    return s;
  };
  const knopfNeu = (klassen, text) => {
    const k = neu('button', klassen);
    k.type = 'button';
    const t = neu('span');
    t.textContent = text;
    k.appendChild(t);
    return k;
  };

  const huelle = neu('div', 'relative');
  const knopf = knopfNeu('select flex items-center justify-between gap-2 text-left cursor-pointer', '');
  knopf.id = 'f-branche-knopf';
  knopf.setAttribute('aria-expanded', 'false');
  knopf.appendChild(winkel());
  const liste = neu('div', 'hidden absolute left-0 right-0 mt-1 max-h-80 overflow-y-auto rounded-lg border border-linie bg-flaeche p-1 shadow-lg');
  liste.style.zIndex = '30';

  const beschriftung = document.querySelector('label[for="f-branche"]');
  if (beschriftung) {
    beschriftung.id = 'f-branche-label';
    beschriftung.htmlFor = knopf.id;
    knopf.setAttribute('aria-labelledby', 'f-branche-label ' + knopf.id);
  }

  const eintraege = [];
  let gruppe = null;

  function eintrag(option, ziel, einzug) {
    const k = knopfNeu(zeile, option.textContent);
    k.style.minHeight = '2.5rem';
    if (einzug) k.style.paddingLeft = '1.75rem';
    k.addEventListener('click', () => {
      select.value = option.value;
      select.dispatchEvent(new Event('change', { bubbles: true }));
      anzeigen();
      schliessen();
      knopf.focus();
    });
    eintraege.push({ option, knopf: k });
    ziel.appendChild(k);
  }

  [...select.children].forEach((kind) => {
    if (kind.tagName !== 'OPTGROUP') {
      eintrag(kind, liste, false);
      return;
    }
    const kopf = knopfNeu(zeile + ' font-semibold text-tinte', kind.label);
    kopf.style.cssText = 'min-height:2.5rem;touch-action:manipulation;user-select:none';
    kopf.appendChild(winkel());
    const unter = neu('div', 'hidden');
    [...kind.children].forEach((o) => eintrag(o, unter, true));
    liste.append(kopf, unter);
    gruppe = { kopf, unter, werte: [...kind.children].map((o) => o.value) };
  });

  let letzterKlick = -DOPPELKLICK_MS;
  let warOffen = false;
  let rollen = 0;

  function gruppeSetzen(offen) {
    clearTimeout(rollen);
    gruppe.unter.classList.toggle('hidden', !offen);
    gruppe.kopf.setAttribute('aria-expanded', String(offen));
    gruppe.kopf.querySelector('svg').style.transform = offen ? 'rotate(180deg)' : '';
  }

  if (gruppe) {
    gruppeSetzen(false);
    // Ein Klick öffnet, ein Doppelklick auf die offene Gruppe schließt; die Tastatur schaltet um.
    gruppe.kopf.addEventListener('click', (e) => {
      const offen = !gruppe.unter.classList.contains('hidden');
      if (e.detail === 0) {
        gruppeSetzen(!offen);
        return;
      }
      if (e.timeStamp - letzterKlick < DOPPELKLICK_MS) {
        letzterKlick = -DOPPELKLICK_MS;
        if (warOffen) gruppeSetzen(false);
        return;
      }
      letzterKlick = e.timeStamp;
      warOffen = offen;
      gruppeSetzen(true);
      // Erst nach dem Doppelklick-Fenster rollen, damit der zweite Klick noch dieselbe Zeile trifft.
      rollen = setTimeout(() => {
        liste.scrollTo({ top: gruppe.kopf.offsetTop - 4, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
      }, DOPPELKLICK_MS);
    });
  }

  function anzeigen() {
    const gewaehlt = select.options[select.selectedIndex];
    // Bei einem Gewerk den vollen Wert zeigen („Handwerk – Maler“)
    knopf.firstChild.textContent = gruppe && gruppe.werte.includes(gewaehlt.value) ? gewaehlt.value : gewaehlt.textContent;
    eintraege.forEach(({ option, knopf: k }) => {
      const an = option.selected;
      k.classList.toggle('bg-akzent-hauch', an);
      k.classList.toggle('font-semibold', an);
      k.setAttribute('aria-current', String(an));
    });
    if (gruppe) gruppe.kopf.classList.toggle('bg-akzent-hauch', gruppe.werte.includes(gewaehlt.value));
  }

  function oeffnen() {
    if (gruppe) gruppeSetzen(false);
    liste.classList.remove('hidden');
    knopf.setAttribute('aria-expanded', 'true');
    liste.scrollTop = 0;
  }

  function schliessen() {
    clearTimeout(rollen);
    liste.classList.add('hidden');
    knopf.setAttribute('aria-expanded', 'false');
  }

  const istOffen = () => !liste.classList.contains('hidden');

  knopf.addEventListener('click', () => (istOffen() ? schliessen() : oeffnen()));

  huelle.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && istOffen()) {
      e.preventDefault();
      schliessen();
      knopf.focus();
      return;
    }
    if (gruppe && e.target === gruppe.kopf && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
      e.preventDefault();
      gruppeSetzen(e.key === 'ArrowRight');
      return;
    }
    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    e.preventDefault();
    if (!istOffen()) oeffnen();
    const sichtbar = [...liste.querySelectorAll('button')].filter((b) => b.offsetParent !== null);
    const i = sichtbar.indexOf(document.activeElement);
    const ziel = i < 0 ? 0 : Math.min(sichtbar.length - 1, Math.max(0, i + (e.key === 'ArrowDown' ? 1 : -1)));
    sichtbar[ziel].focus();
  });

  document.addEventListener('pointerdown', (e) => {
    if (!huelle.contains(e.target)) schliessen();
  });
  huelle.addEventListener('focusout', (e) => {
    if (e.relatedTarget && !huelle.contains(e.relatedTarget)) schliessen();
  });

  huelle.append(knopf, liste);
  select.after(huelle);
  select.classList.add('hidden');
  anzeigen();
})();
