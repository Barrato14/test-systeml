/* Workspace navigation uses the links already rendered for the current user. */
(function () {
  'use strict';
  if (window.zentrixCommandsReady) return;
  window.zentrixCommandsReady = true;

  var dialog = document.createElement('dialog');
  dialog.className = 'zx-command-dialog';
  dialog.setAttribute('aria-label', 'Quick navigation');
  dialog.innerHTML = '<div class="zx-command-search"><i class="bi bi-search" aria-hidden="true"></i>' +
    '<input type="search" role="combobox" aria-label="Search navigation" aria-autocomplete="list" aria-expanded="true" aria-controls="zxCommandList" placeholder="Search pages and actions…" autocomplete="off">' +
    '<button type="button" aria-label="Close quick navigation">Esc</button></div>' +
    '<div class="zx-command-list" id="zxCommandList" role="listbox" aria-label="Navigation results"></div>' +
    '<div class="zx-command-hint">Use ↑ ↓ to select and Enter to open</div>';
  document.body.appendChild(dialog);
  var input = dialog.querySelector('input');
  var list = dialog.querySelector('.zx-command-list');
  var entries = [], filtered = [], selected = 0, opener = null;

  function getEntries() {
    var items = Array.from(document.querySelectorAll('.admin-sidebar-nav a[href], .participant-sidebar-nav a[href]'))
      .map(function (link) {
        return { label: link.textContent.trim(), icon: 'bi-arrow-up-right', run: function () { link.click(); } };
      });
    var notification = document.querySelector(window.matchMedia('(max-width: 900px)').matches
      ? '.participant-mobile-topbar [data-open-notifications]'
      : '.participant-sidebar [data-open-notifications]');
    if (notification) items.push({ label: 'Notifications', icon: 'bi-bell', run: function () { notification.click(); } });
    var settings = document.querySelector('.admin-settings > summary, .participant-sidebar .participant-settings > summary');
    if (settings) items.push({ label: 'Settings', icon: 'bi-gear', run: function () {
      if (window.matchMedia('(max-width: 900px)').matches) {
        var mobileSettings = document.querySelector('.admin-mobile-settings > summary, .participant-mobile-settings > summary');
        if (mobileSettings) {
          mobileSettings.parentElement.open = true;
          mobileSettings.focus();
          return;
        }
      }
      var toggle = document.querySelector('.admin-sidebar-toggle, .participant-sidebar-toggle');
      if (toggle && toggle.getAttribute('aria-expanded') !== 'true') toggle.click();
      settings.parentElement.open = true;
      settings.focus();
    } });
    return items;
  }

  function select(index) {
    selected = Math.max(0, Math.min(index, filtered.length - 1));
    Array.from(list.querySelectorAll('.zx-command-option')).forEach(function (option, i) {
      option.setAttribute('aria-selected', String(i === selected));
    });
    if (filtered.length) {
      input.setAttribute('aria-activedescendant', 'zxCommandOption' + selected);
      var active = list.querySelector('#zxCommandOption' + selected);
      if (active) active.scrollIntoView({ block: 'nearest' });
    } else input.removeAttribute('aria-activedescendant');
  }

  function render() {
    var query = input.value.trim().toLowerCase();
    filtered = entries.filter(function (entry) { return entry.label.toLowerCase().includes(query); });
    list.replaceChildren();
    filtered.forEach(function (entry, index) {
      var option = document.createElement('button');
      option.type = 'button';
      option.className = 'zx-command-option';
      option.id = 'zxCommandOption' + index;
      option.setAttribute('role', 'option');
      option.tabIndex = -1;
      var icon = document.createElement('i');
      icon.className = 'bi ' + entry.icon;
      icon.setAttribute('aria-hidden', 'true');
      option.append(icon, document.createTextNode(entry.label));
      option.addEventListener('click', function () { run(index); });
      list.appendChild(option);
    });
    if (!filtered.length) {
      var empty = document.createElement('div');
      empty.className = 'zx-command-empty';
      empty.textContent = 'No matching pages or actions.';
      list.appendChild(empty);
    }
    select(0);
  }

  function run(index) {
    if (!filtered[index]) return;
    var action = filtered[index].run;
    opener = null;
    dialog.close();
    action();
  }

  function open(trigger) {
    if (dialog.open) return;
    opener = trigger || document.activeElement;
    entries = getEntries();
    if (!entries.length) return;
    input.value = '';
    render();
    dialog.showModal();
    input.focus();
  }

  document.addEventListener('click', function (event) {
    var trigger = event.target.closest('[data-zx-commands]');
    if (trigger) { event.preventDefault(); open(trigger); }
  });
  document.addEventListener('keydown', function (event) {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      open(document.activeElement);
    }
  });
  input.addEventListener('input', render);
  input.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
      event.preventDefault();
      dialog.close();
    } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      select(selected + (event.key === 'ArrowDown' ? 1 : -1));
    } else if (event.key === 'Enter') {
      event.preventDefault();
      run(selected);
    }
  });
  dialog.querySelector('.zx-command-search button').addEventListener('click', function () { dialog.close(); });
  dialog.addEventListener('click', function (event) {
    if (event.target === dialog) {
      var rect = dialog.getBoundingClientRect();
      if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
    }
  });
  dialog.addEventListener('close', function () {
    if (opener && opener.isConnected) opener.focus();
  });
  document.addEventListener('turbo:before-cache', function () {
    if (dialog.open) dialog.close();
    dialog.remove();
  });
  document.addEventListener('turbo:load', function () {
    if (!dialog.isConnected) document.body.appendChild(dialog);
  });
})();
