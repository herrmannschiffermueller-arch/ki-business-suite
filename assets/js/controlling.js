// Controlling: Beim Speichern großer Planungstabellen nur geänderte Zeilen senden (hält die Zahl der Formularfelder klein).
(function () {
  document.querySelectorAll('form[data-nur-geaendert]').forEach((form) => {
    form.addEventListener('submit', () => {
      form.querySelectorAll('[data-zeile]').forEach((zeile) => {
        const felder = Array.from(zeile.querySelectorAll('input'));
        const geaendert = felder.some((f) => f.value !== f.defaultValue);
        felder.forEach((f) => { f.disabled = !geaendert; });
      });
    });
  });
  // Nach „Zurück“ im Browser wieder bedienbar machen
  window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-nur-geaendert] input:disabled').forEach((f) => { f.disabled = false; });
  });
})();
