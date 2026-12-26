// Kalender: Uhrzeitfelder bei „ganztägig“ ausblenden, das Ende zieht mit dem Beginn mit.
(function () {
  // Stundenraster beim Öffnen auf 7 Uhr rollen
  const raster = document.querySelector('[data-raster]');
  const sieben = raster && raster.querySelector('[data-stunde="7"]');
  if (sieben) raster.scrollTop = sieben.offsetTop - raster.firstElementChild.offsetHeight; // unter die klebende Kopfzeile

  const ganz = document.querySelector('[data-ganztags]');
  if (ganz) {
    const zeigen = () => document.querySelectorAll('[data-uhrzeit]').forEach((feld) => feld.classList.toggle('invisible', ganz.checked));
    ganz.addEventListener('change', zeigen);
    zeigen();
  }
  const beginn = document.querySelector('[data-beginn]');
  const ende = document.querySelector('[data-ende]');
  const beginnZeit = document.querySelector('[data-beginn-zeit]');
  const endeZeit = document.querySelector('[data-ende-zeit]');
  if (beginn && ende && beginnZeit && endeZeit) {
    // Datum und Uhrzeit werden gemeinsam als UTC gelesen: die Dauer bleibt, auch über Mitternacht
    const punkt = (datum, zeit) => Date.parse(`${datum}T${zeit || '00:00'}Z`);
    let vorher = punkt(beginn.value, beginnZeit.value);
    const mitziehen = () => {
      const jetzt = punkt(beginn.value, beginnZeit.value);
      const bisher = punkt(ende.value, endeZeit.value);
      if (!Number.isNaN(jetzt) && !Number.isNaN(vorher) && !Number.isNaN(bisher)) {
        const neu = new Date(jetzt + bisher - vorher).toISOString();
        ende.value = neu.slice(0, 10);
        endeZeit.value = neu.slice(11, 16);
      }
      vorher = jetzt;
    };
    beginn.addEventListener('change', mitziehen);
    beginnZeit.addEventListener('change', mitziehen);
  }
  const serie = document.querySelector('[data-serie-start]');
  if (serie && beginn) {
    serie.addEventListener('submit', (ereignis) => {
      if (ereignis.submitter?.value === 'speichern' && beginn.value !== serie.dataset.serieStart
        && !confirm('Du verschiebst den Beginn der ganzen Serie. Termine vor dem neuen Beginn entfallen, ausgefallene Tage finden wieder statt. Speichern?')) {
        ereignis.preventDefault();
      }
    });
  }
})();
