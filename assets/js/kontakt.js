// Kontakt bearbeiten: Felder je nach Art (Firma oder Person) zeigen; ausgeblendete Felder werden nicht mitgeschickt.
// Personen mit Firma haben keine eigene Anschrift und Website – beides kommt aus der Firma.
(function () {
  const art = document.querySelector('[data-kontakt-art]');
  if (!art) return;
  const firma = document.querySelector('[data-kontakt-firma]');
  function zeigen(block, an) {
    block.hidden = !an;
    block.querySelectorAll('input, select, textarea').forEach((feld) => { feld.disabled = !an; });
  }
  function umschalten() {
    const person = art.value === 'person';
    const ausFirma = person && firma && firma.value !== '';
    document.querySelectorAll('[data-nur]').forEach((block) => zeigen(block, block.dataset.nur === art.value));
    document.querySelectorAll('[data-adresse]').forEach((block) => zeigen(block, !ausFirma));
    document.querySelectorAll('[data-firmen-hinweis]').forEach((block) => { block.hidden = !ausFirma; });
  }
  art.addEventListener('change', umschalten);
  if (firma) firma.addEventListener('change', umschalten);
  umschalten();
})();
