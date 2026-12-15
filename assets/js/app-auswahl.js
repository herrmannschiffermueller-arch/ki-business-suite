// Paket (Registrierung, „Kunde werden“, „Apps & Kosten“; includes/paket-auswahl.php): In der Registrierung bestimmt die
// Rechtsform das angezeigte Paket. Laufende Summe monatlich netto und brutto, jährlich mit Rabatt; Buchführung nur mit
// FIBU. Im kostenlosen Testzeitraum kostet nichts.
(function () {
  'use strict';

  const bereich = document.getElementById('app-auswahl');
  if (!bereich) return;
  const ust = parseInt(bereich.dataset.ust || '19', 10);
  const euro = (cent) => (cent / 100).toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
  const feld = (id) => document.getElementById(id);
  const test = feld('app-test');
  const karten = Array.from(bereich.querySelectorAll('[data-paket-karte]'));

  // Registrierung: eingetragene Vereine bekommen die Vereinsverwaltung, alle anderen das Komplette Paket
  const rechtsform = feld('f-rechtsform');
  function paketZeigen() {
    if (!rechtsform) return;
    const paket = rechtsform.value === 'e. V.' ? 'verein' : 'komplett';
    karten.forEach((k) => { k.hidden = k.dataset.paketKarte !== paket; });
  }

  function aktualisieren() {
    const imTest = !!(test && test.checked);
    const karte = karten.find((k) => !k.hidden);
    if (!karte) return;
    const titel = karte.dataset.paketKarte === 'verein' ? 'Paket ' + karte.dataset.name : karte.dataset.name;
    const apps = (karte.dataset.apps || '').split(',');
    document.querySelectorAll('[data-nur-mit-app]').forEach((el) => {
      el.hidden = !apps.includes(el.dataset.nurMitApp);
    });
    const netto = imTest ? 0 : parseInt(karte.dataset.preis || '0', 10);
    feld('app-zeile').textContent = imTest ? 'Testzeitraum (' + titel + '): kostenlos' : titel;
    feld('app-netto').textContent = euro(netto);
    feld('app-brutto').textContent = euro(netto + Math.round(netto * ust / 100));
    // Jährliche Zahlungsweise: Betrag für 12 Monate
    const jaehrlich = document.querySelector('input[name="zahlungsweise"][value="jaehrlich"]');
    if (feld('app-jahr')) {
      feld('app-jahr').hidden = imTest || !(jaehrlich && jaehrlich.checked);
      // Wie Apps::abrechnung(): erst der Jahresrabatt auf den Nettobetrag, dann die USt
      const rabatt = parseInt(feld('app-jahr').dataset.rabatt || '0', 10);
      const jahrNetto = netto * 12 - Math.round(netto * 12 * rabatt / 100);
      feld('app-jahr-brutto').textContent = euro(jahrNetto + Math.round(jahrNetto * ust / 100));
    }
  }

  if (test) test.addEventListener('change', aktualisieren);
  if (rechtsform) rechtsform.addEventListener('change', () => { paketZeigen(); aktualisieren(); });
  document.querySelectorAll('input[name="zahlungsweise"]').forEach((r) => r.addEventListener('change', aktualisieren));
  paketZeigen();
  aktualisieren();
})();
