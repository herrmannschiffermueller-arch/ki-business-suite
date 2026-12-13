/* Portfolio-Diagramme (aus hsc-ppm): zeichnet alle Diagramme aus dem JSON-Block #portfolio-daten mit Chart.js (lokal). */
(function () {
  'use strict';

  const quelle = document.getElementById('portfolio-daten');
  if (!quelle || typeof Chart === 'undefined') {
    return;
  }
  const daten = JSON.parse(quelle.textContent);
  const istBericht = document.querySelector('[data-bericht]') !== null;
  const css = getComputedStyle(document.documentElement);

  // Feste, unterscheidbare Reihenfarben (wie lib/Diagramm.php), unabhängig vom Thema der Organisation.
  const AMPEL = { gruen: '#15803d', gelb: '#d4a017', rot: '#b42318' };
  const KATEGORIEN = ['#2a78d6', '#eb6834', '#2e7d6b', '#7a4b8c', '#d4a017', '#6b7280', '#c2417a', '#1f4e79'];
  const PLAN = '#bcd3f0';
  const IST = '#2a78d6';
  const TEXT = (css.getPropertyValue('--kbs-text') || '#24293a').trim();
  const GITTER = 'rgba(36, 41, 58, 0.08)';
  const SCHRIFT = (css.getPropertyValue('--kbs-font-text') || 'Inter, system-ui, sans-serif').trim();

  Chart.defaults.font.family = SCHRIFT;
  Chart.defaults.color = TEXT;
  Chart.defaults.maintainAspectRatio = false;
  if (istBericht) {
    Chart.defaults.animation = false;
  }

  const zahl = new Intl.NumberFormat('de-DE', { maximumFractionDigits: 0 });
  const euro = (w) => zahl.format(w) + ' €';
  const kurzEuro = (w) => (Math.abs(w) >= 1e6
    ? new Intl.NumberFormat('de-DE', { maximumFractionDigits: 1 }).format(w / 1e6) + ' Mio.'
    : Math.abs(w) >= 1e4 ? zahl.format(w / 1e3) + ' Tsd.' : zahl.format(w));
  const datumDe = (iso) => new Date(iso).toLocaleDateString('de-DE');
  const projektLink = (id) => { window.location.href = 'ansehen.php?id=' + encodeURIComponent(id); };

  // Einheitliche Farbe je Geschäftsfeld in allen Diagrammen.
  const feldFarbe = {};
  daten.ressourcen.felder.forEach((f, i) => { feldFarbe[f.name] = KATEGORIEN[i % KATEGORIEN.length]; });
  const farbeFuerFeld = (name, i) => feldFarbe[name] || (name === 'Ohne Geschäftsfeld' ? '#9aa1ae' : KATEGORIEN[(i + 3) % KATEGORIEN.length]);

  const blasenBeschriftung = {
    id: 'blasenBeschriftung',
    afterDatasetsDraw(chart) {
      const ctx = chart.ctx;
      ctx.save();
      ctx.font = '600 10px ' + SCHRIFT;
      ctx.fillStyle = TEXT;
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      chart.data.datasets.forEach((ds, i) => {
        const punkt = chart.getDatasetMeta(i).data[0];
        if (!punkt) {
          return;
        }
        // Kürzel abwechselnd über/unter die Blase setzen, damit Nachbarn nicht kollidieren.
        const unten = i % 2 === 1;
        const abstand = punkt.options.radius + 8;
        ctx.fillText(ds.label, punkt.x, unten ? punkt.y + abstand : punkt.y - abstand);
      });
      ctx.restore();
    },
  };

  const heuteLinie = {
    id: 'heuteLinie',
    afterDatasetsDraw(chart) {
      const x = chart.scales.x.getPixelForValue(new Date(daten.heute).getTime());
      const { top, bottom, left, right } = chart.chartArea;
      if (x < left || x > right) {
        return;
      }
      const ctx = chart.ctx;
      ctx.save();
      ctx.strokeStyle = AMPEL.rot;
      ctx.lineWidth = 1.5;
      ctx.setLineDash([4, 4]);
      ctx.beginPath();
      ctx.moveTo(x, top);
      ctx.lineTo(x, bottom);
      ctx.stroke();
      ctx.setLineDash([]);
      ctx.fillStyle = AMPEL.rot;
      ctx.font = '600 11px ' + SCHRIFT;
      ctx.textAlign = 'center';
      ctx.fillText('Heute', x, top - 6);
      ctx.restore();
    },
  };

  function donut(canvas, liste, format, farben) {
    new Chart(canvas, {
      type: 'doughnut',
      data: {
        labels: liste.map((e) => e.label),
        datasets: [{ data: liste.map((e) => e.wert), backgroundColor: farben, borderColor: '#fff', borderWidth: 2 }],
      },
      options: {
        cutout: '62%',
        plugins: {
          legend: { position: 'bottom', labels: { boxWidth: 12, padding: 10 } },
          tooltip: { callbacks: { label: (k) => `${k.label}: ${format(k.raw)}` } },
        },
      },
    });
  }

  const zeichner = {
    budget(canvas) {
      new Chart(canvas, {
        type: 'bar',
        data: {
          labels: daten.budget.map((p) => p.kuerzel),
          datasets: [
            { label: 'Plan', data: daten.budget.map((p) => p.plan), backgroundColor: PLAN, borderRadius: 4 },
            { label: 'Ist', data: daten.budget.map((p) => p.ist), backgroundColor: IST, borderRadius: 4 },
          ],
        },
        options: {
          indexAxis: 'y',
          onClick: (e, el) => { if (!istBericht && el.length) { projektLink(daten.budget[el[0].index].id); } },
          scales: {
            x: { beginAtZero: true, ticks: { maxRotation: 0, maxTicksLimit: 6, callback: (w) => kurzEuro(w) }, grid: { color: GITTER } },
            y: { grid: { display: false } },
          },
          plugins: {
            legend: { position: 'bottom', labels: { boxWidth: 12 } },
            tooltip: {
              callbacks: {
                title: (k) => `${daten.budget[k[0].dataIndex].kuerzel} – ${daten.budget[k[0].dataIndex].name}`,
                label: (k) => `${k.dataset.label}: ${euro(k.raw)}`,
              },
            },
          },
        },
      });
    },

    blasen(canvas) {
      const achse = (titel) => ({
        min: 0, max: 6,
        title: { display: true, text: titel },
        ticks: { stepSize: 1, callback: (w) => (w >= 1 && w <= 5 ? w : '') },
        grid: { color: GITTER },
      });
      new Chart(canvas, {
        type: 'bubble',
        data: {
          datasets: daten.blasen.map((p) => ({
            label: p.kuerzel,
            data: [{ x: p.x, y: p.y, r: p.r * 0.67 }],
            backgroundColor: AMPEL[p.ampel] + 'b3',
            borderColor: AMPEL[p.ampel],
          })),
        },
        options: {
          layout: { padding: { top: 8 } },
          onClick: (e, el) => { if (!istBericht && el.length) { projektLink(daten.blasen[el[0].datasetIndex].id); } },
          scales: { x: achse('Risiko (1–5)'), y: achse('Strategische Bedeutung (1–5)') },
          plugins: {
            legend: { display: false },
            tooltip: {
              callbacks: {
                label: (k) => {
                  const p = daten.blasen[k.datasetIndex];
                  return `${p.kuerzel} – ${p.name}: Risiko ${p.x}, Bedeutung ${p.y}, Budget ${euro(p.budget)}`;
                },
              },
            },
          },
        },
        plugins: [blasenBeschriftung],
      });
    },

    bereich(canvas) {
      donut(canvas, daten.bereich, euro, daten.bereich.map((e, i) => farbeFuerFeld(e.label, i)));
    },

    art(canvas) {
      donut(canvas, daten.art, (w) => `${w} ${w === 1 ? 'Projekt' : 'Projekte'}`, KATEGORIEN);
    },

    roadmap(canvas) {
      const projekte = daten.roadmap;
      const labels = projekte.map((p) => p.kuerzel);
      const meilensteine = projekte.flatMap((p) => p.meilensteine.map((m) => ({
        x: Date.parse(m.datum), y: p.kuerzel, titel: m.titel, status: m.status, ueberfaellig: m.ueberfaellig,
      })));
      const zeiten = projekte.flatMap((p) => [Date.parse(p.start), Date.parse(p.ende)]).concat(meilensteine.map((m) => m.x));
      new Chart(canvas, {
        type: 'bar',
        data: {
          labels,
          datasets: [
            {
              type: 'bar',
              label: 'Laufzeit',
              data: projekte.map((p) => ({ x: [Date.parse(p.start), Date.parse(p.ende)], y: p.kuerzel })),
              backgroundColor: projekte.map((p) => AMPEL[p.ampel] + '55'),
              borderColor: projekte.map((p) => AMPEL[p.ampel]),
              borderWidth: 1,
              borderSkipped: false,
              borderRadius: 4,
              barPercentage: 0.6,
            },
            {
              type: 'scatter',
              label: 'Meilensteine',
              data: meilensteine,
              pointStyle: 'rectRot',
              pointRadius: 5,
              pointHoverRadius: 7,
              backgroundColor: meilensteine.map((m) => (m.ueberfaellig ? AMPEL.rot : m.status === 'erreicht' ? TEXT : '#ffffff')),
              borderColor: meilensteine.map((m) => (m.ueberfaellig ? AMPEL.rot : TEXT)),
            },
          ],
        },
        options: {
          indexAxis: 'y',
          layout: { padding: { top: 18 } },
          onClick: (e, el) => {
            if (!istBericht && el.length && el[0].datasetIndex === 0) { projektLink(projekte[el[0].index].id); }
          },
          scales: {
            x: {
              type: 'time',
              min: Math.min(...zeiten) - 30 * 864e5,
              max: Math.max(...zeiten) + 30 * 864e5,
              time: { unit: 'quarter', displayFormats: { quarter: 'QQQ yyyy' } },
              ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 12 },
              grid: { color: GITTER },
            },
            y: { type: 'category', labels, grid: { display: false } },
          },
          plugins: {
            legend: { display: false },
            tooltip: {
              callbacks: {
                label: (k) => (k.dataset.type === 'scatter'
                  ? `${k.raw.titel} (${datumDe(k.raw.x)})${k.raw.ueberfaellig ? ' – überfällig' : ''}`
                  : `${projekte[k.dataIndex].name}: ${datumDe(k.raw.x[0])} – ${datumDe(k.raw.x[1])}, ${projekte[k.dataIndex].fortschritt} %`),
              },
            },
          },
        },
        plugins: [heuteLinie],
      });
    },

    ressourcen(canvas) {
      const r = daten.ressourcen;
      // Kapazität als gestrichelte Linie über die ganze Breite (auch bei nur einem Quartal sichtbar).
      const kapazitaetLinie = {
        id: 'kapazitaetLinie',
        afterDatasetsDraw(chart) {
          const y = chart.scales.y.getPixelForValue(r.kapazitaet_gesamt);
          const { left, right } = chart.chartArea;
          const ctx = chart.ctx;
          ctx.save();
          ctx.strokeStyle = TEXT;
          ctx.lineWidth = 2;
          ctx.setLineDash([6, 4]);
          ctx.beginPath();
          ctx.moveTo(left, y);
          ctx.lineTo(right, y);
          ctx.stroke();
          ctx.restore();
        },
      };
      new Chart(canvas, {
        plugins: [kapazitaetLinie],
        type: 'bar',
        data: {
          labels: r.quartale,
          datasets: [
            ...r.felder.map((f, i) => ({
              type: 'bar',
              label: f.name,
              data: r.quartale.map((q) => f.bedarf[q] || 0),
              backgroundColor: farbeFuerFeld(f.name, i),
              stack: 'bedarf',
            })),
            {
              type: 'line',
              label: 'Kapazität gesamt',
              data: r.quartale.map(() => r.kapazitaet_gesamt),
              borderColor: TEXT,
              borderDash: [6, 4],
              borderWidth: 2,
              pointRadius: 0,
            },
          ],
        },
        options: {
          scales: {
            x: { type: 'category', stacked: true, grid: { display: false } },
            y: { stacked: true, beginAtZero: true, suggestedMax: r.kapazitaet_gesamt * 1.1, title: { display: true, text: 'FTE' }, grid: { color: GITTER } },
          },
          plugins: {
            legend: { position: 'bottom', labels: { boxWidth: 12 } },
            tooltip: { callbacks: { label: (k) => `${k.dataset.label}: ${Number(k.raw).toLocaleString('de-DE')} FTE` } },
          },
        },
      });
    },
  };

  const allesZeichnen = () => {
    Object.entries(zeichner).forEach(([name, zeichne]) => {
      const canvas = document.querySelector(`canvas[data-diagramm="${name}"]`);
      if (canvas) {
        zeichne(canvas);
      }
    });
  };
  // Erst nach dem Laden der Schriften zeichnen, sonst werden Achsenbeschriftungen zu schmal vermessen.
  (document.fonts ? document.fonts.ready : Promise.resolve()).then(allesZeichnen);

  // Vor dem Drucken an die Druckbreite anpassen.
  window.addEventListener('beforeprint', () => {
    Object.values(Chart.instances).forEach((c) => c.resize());
  });
  document.querySelectorAll('[data-drucken]').forEach((knopf) => knopf.addEventListener('click', () => window.print()));
})();
