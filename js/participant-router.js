/* Zentrix participant SPA shell.
 * Core workspace pages share persistent navigation and swap their main view.
 * Camera, geolocation, check-in and time-out workflows retain normal PHP navigation.
 */
(function () {
  'use strict';

  var safeRoutes = new Set(['dashboard.php', 'attendance.php', 'my-borrowings.php', 'browse-events.php', 'my-events.php', 'equipment.php']);
  var softNavigationSources = new Set(['dashboard.php', 'attendance.php', 'my-borrowings.php', 'browse-events.php', 'my-events.php', 'equipment.php']);
  var routeExtras = ['browseEventMapOverlay', 'myEventMapOverlay', 'borrowModal', 'participantCalendarModal', 'participantEventDetailsModal'];
  var managedStyles = null;
  var styleAnchor = null;

  function routeName(url) {
    return url.pathname.split('/').pop() || '';
  }

  function isSafeUrl(url) {
    return url.origin === window.location.origin &&
      url.pathname.indexOf('/participant/') !== -1 &&
      safeRoutes.has(routeName(url));
  }

  function currentPageCanNavigate() {
    return softNavigationSources.has(routeName(new URL(window.location.href)));
  }

  function updateActiveNavigation(url) {
    var links = document.querySelectorAll('.participant-sidebar-nav a, .participant-mobile-menu-panel a');
    links.forEach(function (link) {
      var linkUrl;
      try { linkUrl = new URL(link.href, window.location.href); } catch (error) { return; }
      var active = linkUrl.pathname === url.pathname;
      link.classList.toggle('is-active', active);
      if (active) link.setAttribute('aria-current', 'page');
      else link.removeAttribute('aria-current');
    });
  }

  function updatePageBanner(doc) {
    var current = document.querySelector('.participant-page-topbar');
    var incoming = doc.querySelector('.participant-page-topbar');
    if (current && incoming) {
      current.innerHTML = incoming.innerHTML;
    } else if (current && !incoming) {
      current.remove();
    } else if (!current && incoming) {
      var dashboardShell = document.querySelector('.participant-dashboard-shell');
      var anchor = dashboardShell || document.querySelector('body.participant-page main');
      if (anchor && anchor.parentNode) anchor.parentNode.insertBefore(document.importNode(incoming, true), anchor);
    }
  }

  // Match the stylesheet order of a full page load during soft navigation.
  // Styles inside the swapped view travel with that view.
  function pageStyleNodes(doc) {
    return Array.from(doc.querySelectorAll('link[rel~="stylesheet"], style')).filter(function (node) {
      return !node.closest('main, .participant-dashboard-shell');
    });
  }

  function addPageStyles(doc, baseUrl) {
    if (!managedStyles) {
      managedStyles = pageStyleNodes(document);
      styleAnchor = document.createElement('meta');
      styleAnchor.dataset.zentrixStyleAnchor = 'true';
      document.head.appendChild(styleAnchor);
    }

    var available = managedStyles.slice();
    var next = pageStyleNodes(doc).map(function (incoming) {
      var href = incoming.tagName === 'LINK'
        ? new URL(incoming.getAttribute('href'), baseUrl.href).href
        : null;
      var index = available.findIndex(function (node) {
        return node.tagName === incoming.tagName &&
          (href ? node.href === href && node.media === incoming.media
                : node.textContent === incoming.textContent && node.media === incoming.media);
      });
      if (index !== -1) return available.splice(index, 1)[0];

      var copy = document.importNode(incoming, true);
      if (href) copy.href = href;
      return copy;
    });

    available.forEach(function (node) { node.remove(); });
    next.forEach(function (node) { document.head.insertBefore(node, styleAnchor); });
    managedStyles = next;
  }

  async function loadPageScripts(doc, baseUrl) {
    var scripts = Array.from(doc.querySelectorAll('script[src]'));
    for (var i = 0; i < scripts.length; i++) {
      var source = new URL(scripts[i].getAttribute('src'), baseUrl.href).href;
      var existingScript = Array.from(document.scripts).find(function (script) { return script.src === source; });
      if (existingScript && source.indexOf('weather-widget.js') !== -1) existingScript.remove();
      else if (existingScript) continue;
      await new Promise(function (resolve, reject) {
        var script = document.createElement('script');
        script.src = source;
        script.async = false;
        script.dataset.zentrixLoaded = 'true';
        script.onload = resolve;
        script.onerror = function () { reject(new Error('Unable to load page dependency: ' + source)); };
        document.body.appendChild(script);
      });
    }
  }

  function showProgress() {
    var progress = document.querySelector('.participant-router-progress');
    if (progress) progress.classList.add('is-active');
  }

  function hideProgress() {
    var progress = document.querySelector('.participant-router-progress');
    if (progress) progress.classList.remove('is-active');
  }

  async function navigate(url, options) {
    options = options || {};
    if (!isSafeUrl(url) || !currentPageCanNavigate()) {
      window.location.assign(url.href);
      return;
    }

    var currentMain = document.querySelector('body.participant-page main');
    var currentView = routeName(new URL(window.location.href)) === 'dashboard.php'
      ? (document.querySelector('.participant-dashboard-shell') || currentMain)
      : currentMain;
    if (!currentMain || !currentView) {
      window.location.assign(url.href);
      return;
    }

    currentMain.setAttribute('aria-busy', 'true');
    showProgress();

    try {
      var response = await fetch(url.href, {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
          'Accept': 'text/html',
          'X-Requested-With': 'XMLHttpRequest'
        }
      });

      if (response.redirected) {
        window.location.assign(response.url);
        return;
      }
      if (!response.ok) throw new Error('Page request failed (' + response.status + ').');

      var html = await response.text();
      var doc = new DOMParser().parseFromString(html, 'text/html');
      var nextUrl = new URL(response.url, window.location.href);
      var nextMain = doc.querySelector('body.participant-page main');
      var nextDashboardShell = routeName(nextUrl) === 'dashboard.php' ? doc.querySelector('.participant-dashboard-shell') : null;
      var nextView = nextDashboardShell || nextMain;

      if (!isSafeUrl(nextUrl) || !nextMain || !nextView || doc.querySelector('body:not(.participant-page)')) {
        window.location.assign(url.href);
        return;
      }

      addPageStyles(doc, nextUrl);
      updatePageBanner(doc);
      document.title = doc.title || 'Zentrix Participant Portal';
      document.body.className = doc.body.className;
      document.body.dataset.zentrixSpaPage = routeName(url);

      nextMain.setAttribute('data-zentrix-view', '');
      nextMain.setAttribute('aria-busy', 'false');
      currentView.replaceWith(document.importNode(nextView, true));

      routeExtras.forEach(function (id) {
        var currentExtra = document.getElementById(id);
        var incomingExtra = doc.getElementById(id);
        if (currentExtra) currentExtra.remove();
        if (incomingExtra) {
          var importedExtra = document.importNode(incomingExtra, true);
          document.body.appendChild(importedExtra);
        }
      });

      await loadPageScripts(doc, nextUrl);

      if (options.push !== false) {
        window.history.pushState({ zentrixParticipant: true }, '', url.href);
      }
      updateActiveNavigation(url);
      window.scrollTo(0, 0);
      document.dispatchEvent(new CustomEvent('zentrix:pagechange', {
        detail: { url: url.href, page: routeName(url) }
      }));
    } catch (error) {
      console.error('[Zentrix router]', error);
      window.location.assign(url.href);
    } finally {
      hideProgress();
      var activeMain = document.querySelector('body.participant-page main');
      if (activeMain) activeMain.removeAttribute('aria-busy');
    }
  }

  document.addEventListener('click', function (event) {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    var link = event.target.closest('a[href]');
    if (!link || link.target === '_blank' || link.hasAttribute('download')) return;

    var url;
    try { url = new URL(link.href, window.location.href); } catch (error) { return; }
    if (!isSafeUrl(url) || !currentPageCanNavigate()) return;
    if (url.pathname === window.location.pathname && url.search === window.location.search) return;

    event.preventDefault();
    navigate(url);
  });

  window.addEventListener('popstate', function () {
    var url = new URL(window.location.href);
    if (isSafeUrl(url) && currentPageCanNavigate()) navigate(url, { push: false });
    else window.location.reload();
  });

  var progress = document.createElement('div');
  progress.className = 'participant-router-progress';
  progress.setAttribute('aria-hidden', 'true');
  document.body.appendChild(progress);

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('body.participant-page main').forEach(function (main) {
      main.setAttribute('data-zentrix-view', '');
    });
  });
})();