/* Zentrix participant page modules — delegated handlers survive soft navigation. */
(function () {
  'use strict';

  var leafletPromise = null;
  var turfPromise = null;
  var bootstrapPromise = null;
  var activeMaps = new Map();

  function loadScript(src, test, cache) {
    if (test()) return Promise.resolve();
    if (cache.value) return cache.value;
    cache.value = new Promise(function (resolve, reject) {
      var existing = Array.from(document.scripts).find(function (script) { return script.src === src; });
      if (existing) {
        existing.addEventListener('load', resolve, { once: true });
        existing.addEventListener('error', reject, { once: true });
        if (test()) resolve();
        return;
      }
      var script = document.createElement('script');
      script.src = src;
      script.async = true;
      script.onload = resolve;
      script.onerror = function () { cache.value = null; reject(new Error('Unable to load a required page library.')); };
      document.head.appendChild(script);
    });
    return cache.value;
  }

  function ensureLeaflet() {
    return loadScript('https://unpkg.com/leaflet@1.9.4/dist/leaflet.js', function () { return !!window.L; }, { get value(){return leafletPromise;}, set value(v){leafletPromise=v;} });
  }

  function ensureTurf() {
    if (window.turf) return Promise.resolve();
    if (turfPromise) return turfPromise;
    turfPromise = loadScript('https://cdn.jsdelivr.net/npm/@turf/turf@6/turf.min.js', function () { return !!window.turf; }, { get value(){return turfPromise;}, set value(v){turfPromise=v;} }).catch(function () { return null; });
    return turfPromise;
  }

  function ensureBootstrap() {
    if (window.bootstrap && window.bootstrap.Modal) return Promise.resolve();
    if (bootstrapPromise) return bootstrapPromise;
    bootstrapPromise = loadScript('https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js', function () { return !!(window.bootstrap && window.bootstrap.Modal); }, { get value(){return bootstrapPromise;}, set value(v){bootstrapPromise=v;} });
    return bootstrapPromise;
  }

  function closeMap(id) {
    var map = activeMaps.get(id);
    if (map) { map.remove(); activeMaps.delete(id); }
    var overlay = document.getElementById(id);
    if (!overlay) return;
    overlay.classList.remove('is-open');
    overlay.setAttribute('aria-hidden', 'true');
    var frame = overlay.querySelector('.participant-venue-map');
    if (frame) frame.innerHTML = '';
  }

  async function openMap(button, kind) {
    var id = kind === 'browse' ? 'browseEventMapOverlay' : 'myEventMapOverlay';
    var overlay = document.getElementById(id);
    var frame = document.getElementById(kind === 'browse' ? 'browseEventMapFrame' : 'myEventMapFrame');
    if (!overlay || !frame) return;
    var lat = Number(button.dataset.mapLat);
    var lng = Number(button.dataset.mapLng);
    if (!Number.isFinite(lat) || !Number.isFinite(lng) || lat < -90 || lat > 90 || lng < -180 || lng > 180) return;
    var title = document.getElementById(kind === 'browse' ? 'browseEventMapTitle' : 'myEventMapTitle');
    var coordinates = document.getElementById(kind === 'browse' ? 'browseEventMapCoordinates' : 'myEventMapCoordinates');
    var externalLink = document.getElementById(kind === 'browse' ? 'browseEventGoogleMaps' : 'myEventGoogleMaps');
    var point = lat + ',' + lng;
    if (title) title.textContent = button.dataset.mapTitle || 'Event location';
    if (coordinates) coordinates.textContent = 'Coordinates: ' + point;
    closeMap(id);
    overlay.classList.add('is-open');
    overlay.setAttribute('aria-hidden', 'false');
    if (externalLink) externalLink.href = 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(point);
    try {
      await ensureLeaflet();
      ensureTurf();
      if (!document.body.contains(frame) || !overlay.classList.contains('is-open')) return;
      var map = window.L.map(frame).setView([lat, lng], 17);
      activeMaps.set(id, map);
      window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 20, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);
      window.L.marker([lat, lng]).addTo(map).bindPopup('Event location');
      var boundary = null;
      try { boundary = JSON.parse(button.dataset.mapBoundary || 'null'); } catch (error) {}
      if (Array.isArray(boundary) && boundary.length >= 3) {
        var ring = boundary.map(function (pointPair) { return [Number(pointPair[1]), Number(pointPair[0])]; });
        if (ring.every(function (pair) { return Number.isFinite(pair[0]) && Number.isFinite(pair[1]); })) {
          if (ring[0][0] !== ring[ring.length - 1][0] || ring[0][1] !== ring[ring.length - 1][1]) ring.push(ring[0]);
          var venueLayer = window.L.polygon(boundary, { color: '#4ade80', weight: 3, fillColor: '#22c55e', fillOpacity: .22 }).addTo(map).bindPopup('Organizer-marked venue');
          var bounds = window.L.latLngBounds([[lat, lng]]);
          bounds.extend(venueLayer.getBounds());
          if (window.turf) {
            try {
              var area = window.turf.buffer(window.turf.polygon([ring]), 0.05, { units: 'kilometers' });
              var allowedLayer = window.L.geoJSON(area, { style: { color: '#a78bfa', weight: 2, dashArray: '7 5', fillColor: '#8b5cf6', fillOpacity: .13 } }).addTo(map);
              bounds.extend(allowedLayer.getBounds());
            } catch (error) {}
          }
          map.fitBounds(bounds, { padding: [20, 20] });
        }
      }
      window.requestAnimationFrame(function () { if (activeMaps.get(id) === map) map.invalidateSize(true); });
    } catch (error) {
      frame.textContent = 'Map library could not load. Please check your internet connection and try again.';
    }
  }

  document.addEventListener('click', function (event) {
    var browseButton = event.target.closest('[data-browse-event-map]');
    var myEventButton = event.target.closest('[data-my-event-map]');
    var closeBrowse = event.target.closest('[data-close-browse-map]');
    var closeMyEvent = event.target.closest('[data-close-event-map]');
    if (browseButton) { event.preventDefault(); openMap(browseButton, 'browse'); return; }
    if (myEventButton) { event.preventDefault(); openMap(myEventButton, 'my-events'); return; }
    if (closeBrowse) { closeMap('browseEventMapOverlay'); return; }
    if (closeMyEvent) { closeMap('myEventMapOverlay'); return; }

    var borrowButton = event.target.closest('[data-bs-target="#borrowModal"]');
    if (borrowButton) {
      event.preventDefault();
      var modal = document.getElementById('borrowModal');
      if (!modal) return;
      var available = parseInt(borrowButton.dataset.available || '0', 10);
      var idField = document.getElementById('borrowEquipmentId');
      var label = document.getElementById('selectedEquipmentLabel');
      var quantity = document.getElementById('borrowQuantity');
      var help = document.getElementById('availableQuantityHelp');
      if (idField) idField.value = borrowButton.dataset.equipmentId || '';
      if (label) label.textContent = borrowButton.dataset.equipmentName || '';
      if (quantity) { quantity.max = String(available); quantity.value = '1'; }
      if (help) help.textContent = available + ' unit(s) currently available.';
      ensureBootstrap().then(function () {
        if (document.body.contains(modal)) window.bootstrap.Modal.getOrCreateInstance(modal).show();
      }).catch(function () {
        modal.classList.add('show');
        modal.style.display = 'block';
        modal.removeAttribute('aria-hidden');
      });
    }
  });

  document.addEventListener('click', function (event) {
    var browseOverlay = document.getElementById('browseEventMapOverlay');
    var myOverlay = document.getElementById('myEventMapOverlay');
    if (browseOverlay && event.target === browseOverlay) closeMap('browseEventMapOverlay');
    if (myOverlay && event.target === myOverlay) closeMap('myEventMapOverlay');
  });

  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') return;
    closeMap('browseEventMapOverlay');
    closeMap('myEventMapOverlay');
  });

  window.addEventListener('zentrix:pagechange', function () {
    closeMap('browseEventMapOverlay');
    closeMap('myEventMapOverlay');
  });
})();
