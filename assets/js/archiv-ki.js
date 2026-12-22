// Archiv → Hochladen: Nach dem Auswählen der Datei schlägt die KI Schlagwörter und Beschreibung vor (archiv/ki-api.php).
// Bereits ausgefüllte Felder bleiben unverändert; die Datei wird dafür nicht gespeichert, sondern nur an das Modell geschickt.
(() => {
  const datei = document.getElementById('datei');
  const status = document.getElementById('ki-status');
  if (!datei || !datei.dataset.ki || !status) return;
  const felder = { schlagwoerter: document.getElementById('schlagwoerter'), beschreibung: document.getElementById('beschreibung') };
  const csrf = document.querySelector('input[name="csrf"]')?.value ?? '';
  let lauf = 0;

  const sage = (text, fehler) => {
    status.textContent = text;
    status.hidden = text === '';
    status.classList.toggle('text-minus', !!fehler);
  };

  datei.addEventListener('change', async () => {
    const nummer = ++lauf;
    const f = datei.files?.[0];
    if (!f) { sage(''); return; }
    const leer = Object.values(felder).every((el) => el.value.trim() !== '');
    if (leer) { sage('Schlagwörter und Beschreibung sind schon ausgefüllt, die KI lässt sie unverändert.'); return; }
    sage('Die KI liest die Datei und schreibt Schlagwörter und Beschreibung …');
    const d = new FormData();
    d.set('csrf', csrf);
    d.set('datei', f);
    try {
      const antwort = await fetch(datei.dataset.ki, { method: 'POST', body: d, credentials: 'same-origin' });
      let json = null;
      try { json = await antwort.json(); } catch { /* z. B. Anmeldeseite nach abgelaufener Sitzung */ }
      if (nummer !== lauf) return; // inzwischen eine andere Datei gewählt
      if (!json) throw new Error('Keine brauchbare Antwort vom Server. Bitte lade die Seite neu und melde dich gegebenenfalls an.');
      if (!json.ok) throw new Error(json.fehler || 'Die KI konnte die Datei nicht lesen.');
      const gesetzt = [];
      for (const [name, el] of Object.entries(felder)) {
        if (el.value.trim() === '' && json[name]) {
          el.value = json[name];
          el.dispatchEvent(new Event('input', { bubbles: true })); // Zeichenzähler nachführen
          gesetzt.push(name === 'schlagwoerter' ? 'Schlagwörter' : 'Beschreibung');
        }
      }
      sage(gesetzt.length > 0
        ? gesetzt.join(' und ') + ' von der KI vorgeschlagen (' + json.modell + ') – bitte prüfen und bei Bedarf ändern.'
        : 'Die vorhandenen Eingaben bleiben unverändert.');
    } catch (e) {
      if (nummer === lauf) sage(e.message, true);
    }
  });
})();
