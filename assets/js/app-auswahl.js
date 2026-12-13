// Auswahl der Lizenzpakete (Registrierung, „Kunde werden“, „Apps & Kosten“; includes/paket-auswahl.php):
// laufende Summe monatlich netto und brutto, Finanzen/Vertrieb/Arbeit frei kombinierbar, die Vereinsverwaltung
// abschließend (wählt die übrigen ab und umgekehrt), Zusatz (Archiv) nur zu seinem Paket, Buchführung nur mit FIBU.
// Mit dem kostenlosen Testzeitraum sind alle Apps frei; nur die Vereinsverwaltung lässt sich vormerken.
(function () {
  'use strict';

  const bereich = document.getElementById('app-auswahl');
  if (!bereich) return;
  const ust = parseInt(bereich.dataset.ust || '19', 10);
  const euro = (cent) => (cent / 100).toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
  const feld = (id) => document.getElementById(id);
  const test = feld('app-test');
  const pakete = Array.from(bereich.querySelectorAll('input[data-paket]'));
  const zusatz = Array.from(bereich.querySelectorAll('input[data-zusatz-fuer]'));
  const zeile = feld('app-zeile');
  const zeileText = zeile ? zeile.innerHTML : '';
  const preis = (el) => parseInt(el.dataset.preis || '0', 10);

  function aktualisieren() {
    const imTest = !!(test && test.checked);
    // Im Testzeitraum ruhen Finanzen, Vertrieb und Arbeit (alle Apps sind frei); die Vereinsverwaltung lässt sich vormerken
    pakete.forEach((p) => {
      const karte = p.closest('.app-karte');
      const ruht = imTest && !('allein' in p.dataset);
      if (karte) {
        karte.classList.toggle('opacity-50', ruht);
        karte.toggleAttribute('inert', ruht);
      }
    });
    // Zusatz nur, solange sein Paket gewählt ist (und nicht im Testzeitraum)
    zusatz.forEach((z) => {
      const basis = feld(z.dataset.zusatzFuer);
      const sichtbar = !!(basis && basis.checked) && !imTest;
      const karte = z.closest('[data-zusatz-karte]');
      if (karte) karte.hidden = !sichtbar;
      if (!sichtbar) z.checked = false;
    });
    const gewaehlt = pakete.filter((p) => p.checked);
    const apps = gewaehlt.flatMap((p) => (p.dataset.apps || '').split(','));
    // Buchführung nur zeigen, wenn die FIBU dabei ist (im Testzeitraum immer)
    document.querySelectorAll('[data-nur-mit-app]').forEach((el) => {
      el.hidden = !imTest && !apps.includes(el.dataset.nurMitApp);
    });
    if (imTest) {
      const vorgemerkt = gewaehlt.find((p) => 'allein' in p.dataset);
      zeile.textContent = vorgemerkt
        ? 'Testzeitraum mit Paket ' + vorgemerkt.dataset.name + ': kostenlos'
        : 'Testzeitraum: alle Apps kostenlos';
      feld('app-netto').textContent = euro(0);
      feld('app-brutto').textContent = euro(0);
      if (feld('app-jahr')) feld('app-jahr').hidden = true;
      return;
    }
    if (zeile && !feld('app-anzahl')) zeile.innerHTML = zeileText;
    const netto = gewaehlt.reduce((s, p) => s + preis(p), 0) + zusatz.filter((z) => z.checked).reduce((s, z) => s + preis(z), 0);
    feld('app-anzahl').textContent = String(gewaehlt.length);
    feld('app-netto').textContent = euro(netto);
    feld('app-brutto').textContent = euro(netto + Math.round(netto * ust / 100));
    // Apps & Kosten: Differenz zu den bisherigen monatlichen Kosten
    if (feld('app-differenz') && bereich.dataset.bisher !== undefined) {
      const d = netto - parseInt(bereich.dataset.bisher, 10);
      feld('app-differenz').textContent = d === 0 ? 'unverändert'
        : (d > 0 ? '+ ' : '− ') + euro(Math.abs(d)) + ' pro Monat netto (' + (d > 0 ? 'Mehrkosten' : 'Ersparnis') + ')';
    }
    // Jährliche Zahlungsweise: Betrag für 12 Monate
    const jaehrlich = document.querySelector('input[name="zahlungsweise"][value="jaehrlich"]');
    if (feld('app-jahr')) {
      feld('app-jahr').hidden = !(jaehrlich && jaehrlich.checked);
      // Wie Apps::abrechnung(): erst der Jahresrabatt auf den Nettobetrag, dann die USt
      const rabatt = parseInt(feld('app-jahr').dataset.rabatt || '0', 10);
      const jahrNetto = netto * 12 - Math.round(netto * 12 * rabatt / 100);
      feld('app-jahr-brutto').textContent = euro(jahrNetto + Math.round(jahrNetto * ust / 100));
    }
  }

  // Die Vereinsverwaltung ist abschließend: sie wählt die übrigen Pakete ab, jedes andere Paket wählt sie ab
  pakete.forEach((p) => p.addEventListener('change', () => {
    if (p.checked) {
      pakete.forEach((q) => {
        if (q !== p && ('allein' in p.dataset || 'allein' in q.dataset)) q.checked = false;
      });
    }
    aktualisieren();
  }));
  zusatz.forEach((z) => z.addEventListener('change', aktualisieren));
  if (test) test.addEventListener('change', aktualisieren);
  document.querySelectorAll('input[name="zahlungsweise"]').forEach((r) => r.addEventListener('change', aktualisieren));
  aktualisieren();
})();
