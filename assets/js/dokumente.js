// Werkzeuge → Dokumente: warnt beim Verlassen der Seite, solange der Text nicht gespeichert ist.
(() => {
  const form = document.getElementById('dok-form');
  if (!form) return;
  let geaendert = form.hasAttribute('data-ungespeichert'); // nach einem Fehler beim Speichern
  form.addEventListener('input', (e) => { if (e.target.id !== 'dok-format') geaendert = true; });
  form.addEventListener('submit', () => { geaendert = false; });
  window.addEventListener('beforeunload', (e) => { if (geaendert) e.preventDefault(); });
})();
