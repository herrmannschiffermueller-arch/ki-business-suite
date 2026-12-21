// Kontakt bearbeiten: Felder je nach Art (Firma oder Person) zeigen; ausgeblendete Felder werden nicht mitgeschickt.
// Personen mit Firma haben keine eigene Anschrift, Website und Beziehung (Kunde, Lieferant, Partner) – das kommt aus der Firma.
// Die Rechnungsmail steht bei Firmen immer, bei Personen nur beim Rechnungskontakt.
(function () {
  const art = document.querySelector('[data-kontakt-art]');
  if (!art) return;
  const firma = document.querySelector('[data-kontakt-firma]');
  const rolle = document.querySelector('[name="kontakt_rolle"]');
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
    // Bei Firmen stehen die Schalter neben „Art des Kontakts“, bei Personen ohne Firma in eigener Zeile.
    document.querySelectorAll('[data-beziehung]').forEach((block) => {
      zeigen(block, !ausFirma);
      block.classList.toggle('sm:col-span-3', !person);
      block.classList.toggle('sm:col-span-6', person);
    });
    document.querySelectorAll('[data-rolle]').forEach((block) => zeigen(block, !person || (!!rolle && rolle.value === block.dataset.rolle)));
  }
  art.addEventListener('change', umschalten);
  if (firma) firma.addEventListener('change', umschalten);
  if (rolle) rolle.addEventListener('change', umschalten);
  umschalten();
})();
