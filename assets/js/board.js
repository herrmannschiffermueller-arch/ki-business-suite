// Kanban-Board (CRM-Phasen, Projektaufgaben): Karten per Ziehen in eine andere Spalte verschieben.
// Erwartet [data-board][data-ziel-url], Spalten [data-spalte] mit [data-karten], Karten [data-karte].
(function () {
  'use strict';
  const csrf = document.querySelector('meta[name="csrf"]')?.content || '';

  document.querySelectorAll('[data-board]').forEach((board) => {
    const ziel = board.dataset.zielUrl;
    let gezogen = null;

    board.addEventListener('dragstart', (e) => {
      const karte = e.target.closest('[data-karte]');
      if (!karte) return;
      gezogen = karte;
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', karte.dataset.karte);
      karte.classList.add('opacity-50');
    });
    board.addEventListener('dragend', () => {
      gezogen?.classList.remove('opacity-50');
      board.querySelectorAll('[data-spalte]').forEach((s) => delete s.dataset.ziel);
    });
    board.querySelectorAll('[data-spalte]').forEach((spalte) => {
      spalte.addEventListener('dragover', (e) => { if (gezogen) { e.preventDefault(); spalte.dataset.ziel = 'ja'; } });
      spalte.addEventListener('dragleave', (e) => { if (!spalte.contains(e.relatedTarget)) delete spalte.dataset.ziel; });
      spalte.addEventListener('drop', async (e) => {
        e.preventDefault();
        delete spalte.dataset.ziel;
        if (!gezogen) return;
        const karte = gezogen;
        const alteSpalte = karte.closest('[data-spalte]');
        if (alteSpalte === spalte) return;
        spalte.querySelector('[data-karten]').prepend(karte);
        const daten = new URLSearchParams({ id: karte.dataset.karte, phase: spalte.dataset.spalte, status: spalte.dataset.spalte });
        try {
          const antwort = await fetch(ziel, { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: daten, credentials: 'same-origin' });
          const json = await antwort.json();
          if (!json.ok) throw new Error(json.fehler || 'Fehler');
          // Ein ausgelöster Workflow (z. B. Chance gewonnen → Rechnung) wird zur Kontrolle angezeigt
          if (json.weiter) window.location.href = json.weiter; else window.location.reload();
        } catch (fehler) {
          alteSpalte.querySelector('[data-karten]').prepend(karte);
          alert('Konnte nicht verschoben werden: ' + fehler.message);
        }
      });
    });
  });
})();
