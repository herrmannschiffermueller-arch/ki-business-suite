// Allgemeine Helfer für alle Seiten nach der Anmeldung.
(function () {
  'use strict';

  // Die Titelzeile (#seitenkopf) steht ab Desktop-Breite fest unter der Kopfzeile: Sprungziele (#…) um beide Höhen tiefer anzeigen
  const seitenkopf = document.getElementById('seitenkopf');
  if (seitenkopf) {
    const abstand = () => {
      const kopf = document.querySelector('.app-kopf');
      document.documentElement.style.scrollPaddingTop = getComputedStyle(seitenkopf).position === 'sticky'
        ? ((kopf ? kopf.offsetHeight : 0) + seitenkopf.offsetHeight) + 'px' : '';
    };
    abstand();
    window.addEventListener('resize', abstand);
  }

  // Rückfrage vor gefährlichen Aktionen: <button data-bestaetigen="Wirklich …?">
  document.addEventListener('click', (e) => {
    const el = e.target.closest('[data-bestaetigen]');
    if (el && !window.confirm(el.dataset.bestaetigen)) {
      e.preventDefault();
      e.stopImmediatePropagation();
    }
  }, true);

  // Menü schließen, wenn außerhalb geklickt wird (Erklärkästen mit data-bleibt bleiben offen)
  document.addEventListener('click', (e) => {
    document.querySelectorAll('details[open]:not([data-bleibt])').forEach((d) => {
      if (!d.contains(e.target) && d.querySelector('summary')) d.removeAttribute('open');
    });
  });

  // Aufklappmenü in den Reitern (z. B. FIBU → Buchen): unter den Knopf setzen, im Fenster halten, bei Rollen und Escape schließen
  document.querySelectorAll('.reiter-klappe').forEach((klappe) => {
    const knopf = klappe.querySelector('summary');
    const menue = klappe.querySelector('div');
    const zu = () => klappe.removeAttribute('open');
    klappe.addEventListener('toggle', () => {
      if (!klappe.open) return;
      const lage = knopf.getBoundingClientRect();
      menue.style.top = lage.bottom + 'px';
      menue.style.left = Math.max(8, Math.min(lage.left, document.documentElement.clientWidth - menue.offsetWidth - 8)) + 'px';
    });
    klappe.addEventListener('keydown', (e) => { if (e.key === 'Escape' && klappe.open) { zu(); knopf.focus(); } });
    klappe.addEventListener('focusout', (e) => { if (e.relatedTarget && !klappe.contains(e.relatedTarget)) zu(); });
    klappe.parentElement.addEventListener('scroll', zu, { passive: true });
    window.addEventListener('scroll', zu, { passive: true });
    window.addEventListener('resize', zu);
  });

  // Kategorie der Seitenleiste zuklappen führt zur Übersicht (click deckt auch Enter und Leertaste ab)
  document.addEventListener('click', (e) => {
    const kopf = e.target.closest('summary');
    const klappe = kopf && kopf.parentElement;
    if (!klappe || !klappe.open || !klappe.dataset.zurUebersicht) return;
    const ziel = klappe.dataset.zurUebersicht;
    const schonDort = klappe.closest('nav').querySelector('a[aria-current="page"]');
    if (!schonDort || schonDort.href !== new URL(ziel, window.location.href).href) window.location.href = ziel;
  });

  // Zeilen mit data-href sind klickbar (Tabellenzeilen)
  document.addEventListener('click', (e) => {
    const zeile = e.target.closest('tr[data-href]');
    if (zeile && !e.target.closest('a, button, input, select, label, form')) window.location.href = zeile.dataset.href;
  });

  // Drucken-Knöpfe (statt Inline-Skript, wegen der Content-Security-Policy)
  document.querySelectorAll('[data-drucken]').forEach((el) => el.addEventListener('click', () => window.print()));

  // Formular automatisch absenden, wenn sich ein Filter ändert: <select data-auto-absenden>
  document.querySelectorAll('[data-auto-absenden]').forEach((el) => el.addEventListener('change', () => el.form && el.form.requestSubmit()));

  // Abhängige Kästchen (Plattform-Verwaltung: „Agile Projekte“ nur mit „Projekte“) blass zeigen, solange das andere fehlt
  document.querySelectorAll('input[data-braucht]').forEach((el) => {
    const basis = document.getElementById(el.dataset.braucht);
    if (!basis) return;
    const zeigen = () => (el.closest('.app-wahl') || el.closest('label'))?.classList.toggle('opacity-50', !basis.checked);
    basis.addEventListener('change', zeigen);
    zeigen();
  });
})();

// Zeichenzähler „aktuell/maximal“ unter allen Textfeldern. Ohne maxlength gilt ein Standard (Feld 255, Textbereich 5000).
// Ausnahmen: data-zaehler="aus" am Feld, Felder in Tabellen, Suchfelder und Formulare mit method="get".
(function () {
  'use strict';
  const ARTEN = ['text', 'email', 'tel', 'url', ''];
  const STANDARD = { INPUT: 255, TEXTAREA: 5000 };
  const UEBERNEHMEN = /^(?:[a-z0-9]+:)*(?:flex-|grow|shrink|basis-|w-|min-w-|max-w-|col-span-|row-span-|self-|order-)/;

  function geeignet(feld) {
    if (feld.dataset.zaehler === 'aus' || feld.dataset.zaehlerFertig || feld.readOnly || feld.disabled || feld.hidden) return false;
    if (feld.tagName === 'INPUT' && !ARTEN.includes((feld.getAttribute('type') || '').toLowerCase())) return false;
    if (feld.closest('table, form[method="get" i], [data-zaehler-aus]')) return false;
    if (feld.getAttribute('role') === 'combobox' || feld.getAttribute('list')) return false;
    return true;
  }

  function anhaengen(feld) {
    if (!geeignet(feld)) return;
    feld.dataset.zaehlerFertig = '1';
    let max = parseInt(feld.getAttribute('maxlength') || '', 10);
    if (!(max > 0)) {
      max = STANDARD[feld.tagName];
      feld.setAttribute('maxlength', String(max));
    }
    const zaehler = document.createElement('div');
    zaehler.className = 'zeichenzaehler';
    zaehler.setAttribute('aria-hidden', 'true');
    const anzeigen = () => {
      const n = Array.from(feld.value).length;
      zaehler.textContent = n + '/' + max;
      zaehler.classList.toggle('zeichenzaehler-voll', n >= max * 0.9);
    };
    const stil = getComputedStyle(feld.parentElement);
    if (stil.display.includes('flex') || stil.display.includes('grid')) {
      // Layout des Elternelements bewahren: Feld samt Zähler in einen Block packen, der dessen Platz übernimmt
      const huelle = document.createElement('div');
      Array.from(feld.classList).filter((k) => UEBERNEHMEN.test(k)).forEach((k) => { huelle.classList.add(k); feld.classList.remove(k); });
      if (!huelle.classList.length) huelle.classList.add('min-w-0', 'flex-1');
      feld.classList.add('w-full');
      feld.parentElement.insertBefore(huelle, feld);
      huelle.append(feld, zaehler);
    } else {
      feld.insertAdjacentElement('afterend', zaehler);
    }
    feld.addEventListener('input', anzeigen);
    feld.form?.addEventListener('reset', () => setTimeout(anzeigen));
    anzeigen();
  }

  const FELDER = 'input, textarea';
  const alle = (wurzel) => (wurzel.matches?.(FELDER) ? [wurzel] : []).concat(Array.from(wurzel.querySelectorAll?.(FELDER) || []));
  alle(document).forEach(anhaengen);
  new MutationObserver((liste) => liste.forEach((m) => m.addedNodes.forEach((n) => { if (n.nodeType === 1) alle(n).forEach(anhaengen); })))
    .observe(document.body, { childList: true, subtree: true });
})();
