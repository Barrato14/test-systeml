<?php
$adminRole = strtolower(trim((string)($_SESSION['user_role'] ?? 'administrator')));
$adminCurrentPage = basename($_SERVER['PHP_SELF'] ?? '');

if ($adminRole === 'event organizer') {
    $adminNavItems = [
        ['dashboard.php', 'Dashboard', 'bi-speedometer2'],
        ['events.php', 'Event Management', 'bi-calendar-event']
    ];
    $adminHomePage = 'dashboard.php';
    $adminWorkspaceLabel = 'Event Organizer Workspace';
} elseif ($adminRole === 'staff') {
    $adminNavItems = [
        ['dashboard.php', 'Dashboard', 'bi-speedometer2'],
        ['equipment.php', 'Equipment & Services', 'bi-tools'],
        ['attendance-logs.php', 'Attendance Logs', 'bi-person-bounding-box']
    ];
    $adminHomePage = 'dashboard.php';
    $adminWorkspaceLabel = 'Event Organizer Workspace';
} else {
    $adminNavItems = [
        ['dashboard.php', 'Dashboard', 'bi-speedometer2'],
        ['events.php', 'Event Management', 'bi-calendar-event'],
        ['equipment.php', 'Equipment & Services', 'bi-tools'],
        ['users.php', 'User Management', 'bi-people'],
        ['attendance-logs.php', 'Attendance Logs', 'bi-person-bounding-box'],
        ['audit-logs.php', 'Audit Log', 'bi-shield-exclamation']
    ];
    $adminHomePage = 'dashboard.php';
    $adminWorkspaceLabel = 'Admin Command Center';
}
?>
<aside id="emis-admin-sidebar" class="admin-sidebar" aria-label="Zentrix workspace navigation">
 <div class="admin-sidebar-inner">
  <a class="admin-brand" href="<?= htmlspecialchars($adminHomePage) ?>" aria-label="Zentrix Workspace">
   <span class="admin-brand-mark"><i class="bi bi-calendar2-check"></i></span>
   <span class="admin-brand-copy"><strong>Zentrix</strong><small><?= htmlspecialchars($adminWorkspaceLabel) ?></small></span>
  </a>
  <button type="button" class="zx-command-trigger" data-zx-commands aria-label="Quick navigation"><i class="bi bi-search" aria-hidden="true"></i><span>Quick navigation</span><kbd>Ctrl K</kbd></button>
  <span class="admin-sidebar-caption">WORKSPACE</span>
  <nav class="admin-sidebar-nav" aria-label="Admin navigation">
   <?php foreach ($adminNavItems as [$href, $label, $icon]): ?>
    <a href="<?= htmlspecialchars($href) ?>" class="admin-sidebar-link <?= $adminCurrentPage === $href ? 'is-active' : '' ?>" <?= $adminCurrentPage === $href ? 'aria-current="page"' : '' ?> title="<?= htmlspecialchars($label) ?>">
     <i class="bi <?= htmlspecialchars($icon) ?>"></i><span><?= htmlspecialchars($label) ?></span>
    </a>
   <?php endforeach; ?>
  </nav>
  <div class="admin-sidebar-bottom">
   <div class="admin-sidebar-profile"><i class="bi bi-person-circle"></i><span><?= htmlspecialchars($_SESSION['user_name'] ?? 'Administrator') ?></span></div>
   <details class="admin-settings">
    <summary class="admin-sidebar-link" title="Settings"><i class="bi bi-gear"></i><span>Settings</span></summary>
    <div class="admin-settings-panel">
     <div class="admin-settings-heading">Settings</div>
     <div class="admin-settings-appearance"><span><i class="bi bi-circle-half"></i> Appearance</span><button type="button" class="admin-theme-toggle" data-admin-theme-toggle><i class="bi bi-moon-stars"></i><span>Dark mode</span></button></div>
     <form method="POST" action="../logout.php" class="admin-logout-form"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken('logout_csrf'), ENT_QUOTES, 'UTF-8') ?>"><button type="submit" class="admin-settings-logout"><i class="bi bi-box-arrow-right"></i>Sign out</button></form>
    </div>
   </details>
  </div>
 </div>
</aside>
<button type="button" class="admin-sidebar-toggle" id="adminSidebarToggle" aria-controls="emis-admin-sidebar" aria-expanded="false" aria-label="Expand navigation" title="Expand navigation"><i class="bi bi-chevron-right" aria-hidden="true"></i></button>

<header id="emis-admin-mobile-topbar" class="admin-mobile-topbar">
 <a class="admin-mobile-brand" href="<?= htmlspecialchars($adminHomePage) ?>"><span class="admin-brand-mark"><i class="bi bi-calendar2-check"></i></span><span class="admin-brand-copy"><strong>Zentrix</strong><small><?= htmlspecialchars($adminWorkspaceLabel) ?></small></span></a>
 <div class="admin-mobile-actions">
  <button type="button" class="zx-command-trigger" data-zx-commands aria-label="Quick navigation"><i class="bi bi-search" aria-hidden="true"></i><span>Quick navigation</span><kbd>Ctrl K</kbd></button>
  <details class="admin-mobile-settings">
   <summary aria-label="Open settings"><i class="bi bi-gear"></i></summary>
   <div class="admin-settings-panel">
    <div class="admin-settings-heading">Settings</div>
    <div class="admin-settings-appearance"><span><i class="bi bi-circle-half"></i> Appearance</span><button type="button" class="admin-theme-toggle" data-admin-theme-toggle><i class="bi bi-moon-stars"></i><span>Dark mode</span></button></div>
    <form method="POST" action="../logout.php" class="admin-logout-form"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken('logout_csrf'), ENT_QUOTES, 'UTF-8') ?>"><button type="submit" class="admin-settings-logout"><i class="bi bi-box-arrow-right"></i>Sign out</button></form>
   </div>
  </details>
  <details class="admin-mobile-menu"><summary aria-label="Open navigation menu"><i class="bi bi-list"></i></summary><nav class="admin-mobile-menu-panel">
   <?php foreach ($adminNavItems as [$href, $label, $icon]): ?>
    <a href="<?= htmlspecialchars($href) ?>" class="<?= $adminCurrentPage === $href ? 'is-active' : '' ?>"><i class="bi <?= htmlspecialchars($icon) ?>"></i><?= htmlspecialchars($label) ?></a>
   <?php endforeach; ?>
  </nav></details>
 </div>
</header>

<?php if ($adminCurrentPage !== 'dashboard.php'): ?>
<header class="zx-workspace-bar">
 <nav class="zx-breadcrumb" aria-label="Breadcrumb"><span>Workspace</span><i class="bi bi-chevron-right" aria-hidden="true"></i><strong>Operations</strong></nav>
</header>
<?php endif; ?>

<script data-turbo-eval="false">
(function () {
    // Warm same-origin workspace pages before a click to reduce navigation delay.
    const prefetchedPages = new Set();
    function prefetchWorkspaceLink(link) {
        if (!link || link.target === '_blank' || link.hasAttribute('download')) return;
        const href = link.getAttribute('href');
        if (!href || href.startsWith('#') || /^(?:https?:|mailto:|tel:|javascript:)/i.test(href)) return;
        let url;
        try { url = new URL(href, window.location.href); } catch (error) { return; }
        if (url.origin !== window.location.origin || prefetchedPages.has(url.href)) return;
        prefetchedPages.add(url.href);
        const hint = document.createElement('link');
        hint.rel = 'prefetch';
        hint.href = url.href;
        hint.as = 'document';
        document.head.appendChild(hint);
    }
    document.addEventListener('pointerover', function (event) {
        const link = event.target.closest('.admin-sidebar-nav a, .admin-mobile-menu-panel a, .admin-brand, .admin-mobile-brand');
        if (link) prefetchWorkspaceLink(link);
    });
    document.addEventListener('focusin', function (event) {
        const link = event.target.closest('.admin-sidebar-nav a, .admin-mobile-menu-panel a, .admin-brand, .admin-mobile-brand');
        if (link) prefetchWorkspaceLink(link);
    });

    const root = document.documentElement;
    const themeKey = 'emis-participant-theme';
    function applyAdminTheme(theme) {
        const selected = theme === 'light' ? 'light' : 'dark';
        root.setAttribute('data-admin-theme', selected);
        document.querySelectorAll('[data-admin-theme-toggle]').forEach(function (button) {
            button.innerHTML = selected === 'light'
                ? '<i class="bi bi-sun"></i><span>Light mode</span>'
                : '<i class="bi bi-moon-stars"></i><span>Dark mode</span>';
            button.setAttribute('aria-pressed', selected === 'light' ? 'true' : 'false');
        });
    }
    let savedTheme = 'dark';
    try { savedTheme = localStorage.getItem(themeKey) || 'dark'; } catch (error) {}
    applyAdminTheme(savedTheme);
    document.querySelectorAll('[data-admin-theme-toggle]').forEach(function (button) {
        button.addEventListener('click', function () {
            const next = root.getAttribute('data-admin-theme') === 'light' ? 'dark' : 'light';
            applyAdminTheme(next);
            try { localStorage.setItem(themeKey, next); } catch (error) {}
        });
    });

    const settingsMenus = Array.from(document.querySelectorAll('.admin-settings, .admin-mobile-settings, .admin-mobile-menu'));
    const desktopSettingsMenus = settingsMenus.filter(function (menu) {
        return menu.classList.contains('admin-settings');
    });
    const sidebarToggle = document.getElementById('adminSidebarToggle');

    function syncAdminSettingsState() {
        const sidebar = document.getElementById('emis-admin-sidebar');
        if (!sidebar) return;
        const open = desktopSettingsMenus.some(function (menu) { return menu.open; });
        sidebar.classList.toggle('has-open-settings', open);
    }

    settingsMenus.forEach(function (menu) {
        menu.addEventListener('toggle', function () {
            if (menu.open) {
                settingsMenus.forEach(function (other) {
                    if (other !== menu) other.open = false;
                });
            }
            syncAdminSettingsState();
        });
    });

    /* Match participant behavior: close popovers on an intentional outside click,
       never on pointer movement or hover-out. */
    document.addEventListener('click', function (event) {
        settingsMenus.forEach(function (menu) {
            if (menu.open && !menu.contains(event.target)) menu.open = false;
        });
        syncAdminSettingsState();
    });

    function setAdminSidebarExpanded(expanded) {
        document.body.classList.toggle('admin-sidebar-expanded', expanded);
        if (sidebarToggle) {
            sidebarToggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            sidebarToggle.setAttribute('aria-label', expanded ? 'Collapse navigation' : 'Expand navigation');
            sidebarToggle.title = expanded ? 'Collapse navigation' : 'Expand navigation';
            const icon = sidebarToggle.querySelector('i');
            if (icon) icon.className = expanded ? 'bi bi-chevron-left' : 'bi bi-chevron-right';
        }
        if (!expanded) {
            desktopSettingsMenus.forEach(function (menu) { menu.open = false; });
            syncAdminSettingsState();
        }
    }

    if (sidebarToggle) {
        sidebarToggle.addEventListener('click', function () {
            setAdminSidebarExpanded(!document.body.classList.contains('admin-sidebar-expanded'));
        });
    }

    desktopSettingsMenus.forEach(function (menu) {
        menu.addEventListener('toggle', function () {
            if (menu.open) setAdminSidebarExpanded(true);
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            settingsMenus.forEach(function (menu) { menu.open = false; });
            setAdminSidebarExpanded(false);
            syncAdminSettingsState();
        }
    });

    syncAdminSettingsState();
    setAdminSidebarExpanded(false);
})();
</script>

