// Neues Mitglied: beim Wechsel der Mitgliedsart Standardbeitrag und Turnus aus Einstellungen → Mitgliedsbeiträge vorschlagen.
// Ein von Hand eingetragener Beitrag wird nicht überschrieben.
(function () {
  const art = document.querySelector('[data-standardbeitraege]');
  const beitrag = document.getElementById('f-beitrag');
  const turnus = document.getElementById('f-turnus');
  if (!art || !beitrag || !turnus) return;
  let standard;
  try { standard = JSON.parse(art.dataset.standardbeitraege); } catch (e) { return; }
  let vorschlag = null; // zuletzt eingesetzter Betrag
  function setzen() {
    const s = standard[art.value];
    const frei = beitrag.value.trim() === '' || beitrag.value === vorschlag;
    if (!frei) return;
    if (s) {
      beitrag.value = s.beitrag;
      turnus.value = s.turnus;
      vorschlag = s.beitrag;
    } else if (vorschlag !== null) {
      beitrag.value = '';
      vorschlag = null;
    }
  }
  art.addEventListener('change', setzen);
  setzen();
})();
