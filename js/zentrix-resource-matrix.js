/* Alternate inventory view built from the existing, filtered equipment cards. */
(function () {
  'use strict';
  if (window.zentrixResourceMatrixReady) return;
  window.zentrixResourceMatrixReady = true;
  function init() {
    var controls = document.querySelector('[data-zx-resource-switch]');
    var grid = document.getElementById('equipmentTable');
    var matrix = document.querySelector('[data-zx-resource-matrix]');
    if (!controls || !grid || !matrix || controls.dataset.ready) return;
    controls.dataset.ready = 'true';
    controls.hidden = false;
    var body = matrix.querySelector('tbody');
    function render() {
      body.replaceChildren();
      var rows = Array.from(grid.querySelectorAll('.equipment-row')).filter(function (row) {
        return row.style.display !== 'none';
      });
      matrix.querySelector('[data-zx-resource-empty]').hidden = rows.length > 0;
      rows.forEach(function (row) {
        var values = [
          (row.querySelector('.equipment-card-name') || {}).textContent || '',
          (row.querySelector('.equipment-card-category') || {}).textContent || '',
          row.dataset.status || ''
        ];
        row.querySelectorAll('.equipment-card-quantity strong').forEach(function (n) { values.push(n.textContent); });
        var tr = document.createElement('tr');
        values.forEach(function (value) {
          var td = document.createElement('td');
          td.textContent = value.trim();
          tr.appendChild(td);
        });
        var action = document.createElement('td');
        var button = document.createElement('button');
        button.type = 'button';
        button.textContent = 'View card';
        button.addEventListener('click', function () {
          show('cards');
          row.tabIndex = -1;
          row.focus();
          row.scrollIntoView({ block: 'nearest' });
        });
        action.appendChild(button);
        tr.appendChild(action);
        body.appendChild(tr);
      });
    }
    function show(view) {
      var isMatrix = view === 'matrix';
      grid.hidden = isMatrix;
      matrix.hidden = !isMatrix;
      controls.querySelectorAll('[data-zx-resource-view]').forEach(function (button) {
        button.setAttribute('aria-pressed', String(button.dataset.zxResourceView === view));
      });
      if (isMatrix) render();
    }
    controls.addEventListener('click', function (event) {
      var button = event.target.closest('[data-zx-resource-view]');
      if (button) show(button.dataset.zxResourceView);
    });
    new MutationObserver(function () { if (!matrix.hidden) render(); })
      .observe(grid, { subtree: true, attributes: true, attributeFilter: ['style'] });
  }
  document.addEventListener('turbo:load', init);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
