/* Local filtering of the event cards already rendered on the page. */
(function () {
  'use strict';
  if (window.zentrixEventListsReady) return;
  window.zentrixEventListsReady = true;
  var originalOrder = new WeakMap();

  function update(tools) {
    var browse = tools.dataset.zxListTools === 'browse';
    var container = document.querySelector(browse ? '.zx-discovery-list' : '.my-events-list');
    if (!container) return;
    if (!originalOrder.has(container)) originalOrder.set(container, Array.from(container.children));
    var cards = originalOrder.get(container);
    var query = tools.querySelector('[data-zx-list-search]').value.trim().toLowerCase();
    var filter = tools.querySelector('[data-zx-list-filter]').value;
    var sort = tools.querySelector('[data-zx-list-sort]').value;
    function title(card) { return (card.querySelector(browse ? 'h3' : 'h2') || card).textContent.trim(); }
    function date(card) {
      var label = card.querySelector(browse ? '.browse-event-date' : '.my-event-info p');
      var match = label && label.textContent.match(/[A-Za-z]{3} \d{1,2}, \d{4}/);
      var value = match ? Date.parse(match[0]) : NaN;
      return Number.isFinite(value) ? value : Infinity;
    }
    var ordered = cards.slice();
    if (sort === 'title') ordered.sort(function (a, b) { return title(a).localeCompare(title(b)); });
    if (sort === 'date') ordered.sort(function (a, b) { return date(a) - date(b); });
    var count = 0;
    ordered.forEach(function (card) {
      var status = browse
        ? (card.querySelector('.browse-event-status-registered') ? 'registered' : 'available')
        : ((card.querySelector('.my-event-status') || {}).textContent || '').trim().toLowerCase();
      var visible = (!query || card.textContent.toLowerCase().includes(query)) && (filter === 'all' || filter === status);
      card.toggleAttribute('data-zx-filtered', !visible);
      if (visible) count++;
      container.appendChild(card);
    });
    tools.querySelector('[data-zx-list-count]').textContent = count + (count === 1 ? ' event' : ' events');
    var empty = tools.parentElement.querySelector('[data-zx-list-empty]');
    if (empty) empty.hidden = count > 0;
  }
  function refresh() { document.querySelectorAll('[data-zx-list-tools]').forEach(update); }
  document.addEventListener('input', function (event) {
    var tools = event.target.closest('[data-zx-list-tools]');
    if (tools) update(tools);
  });
  document.addEventListener('change', function (event) {
    var tools = event.target.closest('[data-zx-list-tools]');
    if (tools) update(tools);
  });
  document.addEventListener('zentrix:pagechange', refresh);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', refresh);
  else refresh();
})();
