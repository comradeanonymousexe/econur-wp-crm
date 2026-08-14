/*!
 * Econur CRM — dashboard charts. Progressive: renders only if Chart.js is present.
 */
(function () {
  'use strict';
  var s = window.econurCrmStats || {};
  if (!window.Chart) { return; }

  function bar(id, obj, label) {
    var el = document.getElementById(id);
    if (!el || !obj) { return; }
    var labels = Object.keys(obj);
    var data = labels.map(function (k) { return obj[k]; });
    if (!labels.length) { return; }
    new window.Chart(el.getContext('2d'), {
      type: 'bar',
      data: { labels: labels, datasets: [{ label: label, data: data, backgroundColor: '#10B981', borderRadius: 6 }] },
      options: {
        responsive: true,
        plugins: { legend: { display: false } },
        scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
      }
    });
  }

  bar('econ-chart-product', s.byProduct, 'Orders');
  bar('econ-chart-weight', s.byWeight, 'Orders');
})();
