// ---------------------------------------------------------------------
// Session keep-alive & expiry handling (runs before DOMContentLoaded so
// the fetch wrapper is in place for every page script).
//
// 1) Any fetch() that comes back 401 with X-Panel-Session: expired (see
//    Auth::denyUnauthenticated()) sends the admin to /login, returning to
//    this page afterwards - instead of the caller silently choking on the
//    login page's HTML.
// 2) While the admin is actually active on the page (keyboard, mouse,
//    scroll, touch) but not otherwise hitting the server - e.g. typing in
//    a long form or the File Manager editor - /ajax_session is pinged
//    well before the idle timeout so the session doesn't expire under
//    them. Coming back to a tab that was hidden (laptop sleep) pings
//    immediately, which also lets the server restore the session from the
//    refresh token before the next real click.
// 3) Every ping returns the current CSRF token; all rendered forms are
//    updated in place so a later submit never hits "token tidak valid".
// ---------------------------------------------------------------------
(function () {
  var redirecting = false;
  function goLogin() {
    if (redirecting) return;
    redirecting = true;
    var back = window.location.pathname + window.location.search;
    window.location.href = '/login' + (back && back !== '/' ? '?redirect=' + encodeURIComponent(back) : '');
  }

  if (window.fetch) {
    var nativeFetch = window.fetch;
    window.fetch = function () {
      return nativeFetch.apply(this, arguments).then(function (res) {
        if (res.status === 401 && res.headers.get('X-Panel-Session') === 'expired') {
          goLogin();
        }
        return res;
      });
    };
  }

  var meta = document.querySelector('meta[name="panel-session"]');
  if (!meta || window.top !== window.self) return;

  var idleMs = Math.max(60, parseInt(meta.getAttribute('content') || '900', 10)) * 1000;
  var url = meta.getAttribute('data-url') || '/ajax_session';
  // Ping at ~1/3 of the idle timeout (bounded 30s..5min).
  var pingEveryMs = Math.min(300000, Math.max(30000, Math.floor(idleMs / 3)));
  var lastActivity = Date.now();
  var lastPing = Date.now();
  var inFlight = false;

  function applyCsrf(token) {
    if (!token) return;
    document.querySelectorAll('input[name="_csrf"]').forEach(function (input) {
      input.value = token;
    });
  }

  function ping() {
    if (inFlight) return;
    inFlight = true;
    lastPing = Date.now();
    window.fetch(url, {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) { if (data && data.ok) applyCsrf(data.csrf); })
      .catch(function () {})
      .then(function () { inFlight = false; });
  }

  var markActive = function () { lastActivity = Date.now(); };
  ['keydown', 'mousedown', 'mousemove', 'wheel', 'touchstart', 'input', 'scroll'].forEach(function (evt) {
    window.addEventListener(evt, markActive, { passive: true, capture: true });
  });

  window.setInterval(function () {
    var now = Date.now();
    if (document.visibilityState === 'visible' && now - lastActivity < idleMs && now - lastPing >= pingEveryMs) {
      ping();
    }
  }, 15000);

  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible' && Date.now() - lastPing > 30000) {
      markActive();
      ping();
    }
  });
})();

document.addEventListener('DOMContentLoaded', function () {
  // Dark mode toggle - the theme itself is already applied synchronously
  // by the inline script in partials/header.php's <head> (before first
  // paint, so there's never a flash of the wrong theme); this just wires
  // the button, updates its icon, and persists the choice for next time.
  var themeToggleBtn = document.getElementById('themeToggle');
  if (themeToggleBtn) {
    var updateThemeIcon = function () {
      var isDark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
      themeToggleBtn.innerHTML = isDark ? '<i class="bi bi-sun"></i>' : '<i class="bi bi-moon-stars"></i>';
    };
    updateThemeIcon();
    themeToggleBtn.addEventListener('click', function () {
      var next = document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
      document.documentElement.setAttribute('data-bs-theme', next);
      localStorage.setItem('yuuka-theme', next);
      updateThemeIcon();
    });
  }

  var toggle = document.getElementById('sidebarToggle');
  var sidebar = document.getElementById('appSidebar');
  if (toggle && sidebar) {
    // Off-canvas sidebar below lg. body.sidebar-open lets a theme draw a
    // backdrop behind it (Graphite does); tapping anywhere outside it or
    // pressing Escape closes it again instead of leaving it stuck open.
    var setSidebarOpen = function (open) {
      sidebar.classList.toggle('show', open);
      document.body.classList.toggle('sidebar-open', open);
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    toggle.addEventListener('click', function () {
      setSidebarOpen(!sidebar.classList.contains('show'));
    });
    document.addEventListener('click', function (e) {
      if (!sidebar.classList.contains('show')) return;
      if (sidebar.contains(e.target) || toggle.contains(e.target)) return;
      setSidebarOpen(false);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape' || !sidebar.classList.contains('show')) return;
      setSidebarOpen(false);
      toggle.focus();
    });
  }

  // Desktop-only sidebar minisize toggle (icon-only). The collapsed state
  // itself is already applied to <html> synchronously by the inline
  // script in partials/header.php's <head> (avoids a flash of the wide
  // sidebar on load); this just wires the button and persists the choice.
  var collapseToggle = document.getElementById('sidebarCollapseToggle');
  if (collapseToggle) {
    collapseToggle.addEventListener('click', function () {
      var collapsed = document.documentElement.classList.toggle('sidebar-collapsed');
      localStorage.setItem('yuuka-sidebar-collapsed', collapsed ? '1' : '0');
    });
  }

  // Generic show/hide toggle for masked secret values (env vars, etc.)
  document.querySelectorAll('[data-toggle-secret]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var target = document.getElementById(btn.getAttribute('data-toggle-secret'));
      if (!target) return;
      var isHidden = target.getAttribute('data-hidden') === '1';
      if (isHidden) {
        target.textContent = target.getAttribute('data-value');
        target.setAttribute('data-hidden', '0');
        btn.innerHTML = '<i class="bi bi-eye-slash"></i>';
      } else {
        target.textContent = '••••••••';
        target.setAttribute('data-hidden', '1');
        btn.innerHTML = '<i class="bi bi-eye"></i>';
      }
    });
  });

  // Generic show/hide toggle for a <input type=password> field (as
  // opposed to data-toggle-secret above, which toggles a masked <span> of
  // an already-known stored value).
  document.querySelectorAll('[data-toggle-password-input]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var target = document.getElementById(btn.getAttribute('data-toggle-password-input'));
      if (!target) return;
      var show = target.type === 'password';
      target.type = show ? 'text' : 'password';
      btn.innerHTML = show ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
    });
  });

  // Generic "generate a strong random password into this field" button.
  // Uses crypto.getRandomValues (not Math.random, which is not
  // cryptographically secure) and reveals the field (type=text) so the
  // admin can see/copy what was just generated before submitting.
  document.querySelectorAll('[data-generate-password]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var target = document.getElementById(btn.getAttribute('data-generate-password'));
      if (!target) return;
      target.type = 'text';
      target.value = generateStrongPassword();
      target.dispatchEvent(new Event('input', { bubbles: true }));
      var toggleBtn = document.querySelector('[data-toggle-password-input="' + target.id + '"]');
      if (toggleBtn) toggleBtn.innerHTML = '<i class="bi bi-eye-slash"></i>';
    });
  });

  function generateStrongPassword(length) {
    length = length || 20;
    var charset = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%^&*-_+=';
    var values = new Uint32Array(length);
    (window.crypto || window.msCrypto).getRandomValues(values);
    var out = '';
    for (var i = 0; i < length; i++) {
      out += charset[values[i] % charset.length];
    }
    return out;
  }

  // Generic "copy to clipboard" button. navigator.clipboard only exists in
  // a secure context (HTTPS or localhost) - this panel's vhost itself only
  // ever listens on plain HTTP (TLS, if any, is terminated upstream, e.g.
  // Cloudflare - see currentScheme() in app/helpers/response.php), so
  // admins reaching it directly over http:// had navigator.clipboard as
  // undefined, throwing synchronously before .then()/.catch() ever ran -
  // the button just silently did nothing. Fall back to the older
  // execCommand('copy') technique (works in any context) when the async
  // Clipboard API isn't available.
  function copyToClipboard(value) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(value);
    }
    return new Promise(function (resolve, reject) {
      var textarea = document.createElement('textarea');
      textarea.value = value;
      textarea.style.position = 'fixed';
      textarea.style.opacity = '0';
      document.body.appendChild(textarea);
      textarea.focus();
      textarea.select();
      try {
        document.execCommand('copy') ? resolve() : reject();
      } catch (err) {
        reject(err);
      } finally {
        document.body.removeChild(textarea);
      }
    });
  }

  document.querySelectorAll('[data-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var value = btn.getAttribute('data-copy');
      if (!value) return;
      copyToClipboard(value).then(function () {
        var original = btn.innerHTML;
        btn.innerHTML = '<i class="bi bi-check-lg"></i>';
        setTimeout(function () { btn.innerHTML = original; }, 1200);
      }).catch(function () {});
    });
  });

  // Confirm dialogs for destructive actions
  document.querySelectorAll('[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      if (!confirm(form.getAttribute('data-confirm'))) {
        e.preventDefault();
      }
    });
  });

  // Auto-refresh live stats blocks (dashboard, nodejs list) via data-refresh-url
  document.querySelectorAll('[data-refresh-url]').forEach(function (el) {
    var url = el.getAttribute('data-refresh-url');
    var intervalMs = parseInt(el.getAttribute('data-refresh-interval') || '5000', 10);
    setInterval(function () {
      fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          el.dispatchEvent(new CustomEvent('panel:refresh', { detail: data }));
        })
        .catch(function () {});
    }, intervalMs);
  });

  // ---------------------------------------------------------------------
  // Shared real-time Node.js/PM2 stats renderer - used by both nodejs.php
  // (the full Managed-by-Panel table) and dashboard.php's smaller
  // Node.js widget. Both wire it up themselves via a
  // data-refresh-url="/ajax_pm2" element + a panel:refresh listener (see
  // app.js's existing data-refresh-url polling below) - this function
  // only does the DOM patching, so it works against either table's own
  // subset of columns (a row simply has no data-stat="x" element for any
  // column that page doesn't show, which this silently skips).
  // ---------------------------------------------------------------------
  window.PanelNodeStats = {
    apply: function (container, managedItems) {
      var byId = {};
      (managedItems || []).forEach(function (item) {
        byId[String(item.meta.id)] = item;
      });
      container.querySelectorAll('[data-app-row]').forEach(function (row) {
        var item = byId[row.getAttribute('data-app-row')];
        if (!item) return;
        var rt = item.runtime;
        setStat(row, 'status', function (el) {
          el.innerHTML = '<span class="status-dot ' + item.status + '"></span>' + item.status;
        });
        setStat(row, 'cpu', function (el) { el.textContent = rt ? rt.cpu_percent + '%' : '-'; });
        setStat(row, 'ram', function (el) { el.textContent = rt ? (Math.round(rt.memory_bytes / 1048576 * 10) / 10) + ' MB' : '-'; });
        setStat(row, 'usage', function (el) {
          el.innerHTML = rt ? rt.cpu_percent + '%<br>' + (Math.round(rt.memory_bytes / 1048576 * 10) / 10) + ' MB' : '-';
        });
        setStat(row, 'uptime', function (el) {
          var up = (rt && rt.uptime_ms) ? formatUptime(rt.uptime_ms) : '-';
          // Halaman Node.js menggabung restart ke Uptime: "01:41:02 (10)".
          el.textContent = (el.hasAttribute('data-with-restarts') && rt) ? up + ' (' + rt.restart_count + ')' : up;
        });
        setStat(row, 'restarts', function (el) { el.textContent = rt ? rt.restart_count : '-'; });
      });
      function setStat(row, name, fn) {
        var el = row.querySelector('[data-stat="' + name + '"]');
        if (el) fn(el);
      }
      function formatUptime(ms) {
        var s = Math.floor(ms / 1000);
        var pad = function (n) { return (n < 10 ? '0' : '') + n; };
        return pad(Math.floor(s / 3600)) + ':' + pad(Math.floor((s % 3600) / 60)) + ':' + pad(s % 60);
      }
    }
  };

  // ---------------------------------------------------------------------
  // Global "it's working" feedback - this panel is a classic multi-page
  // app (real <form> POSTs and <a> navigations, not a SPA), so between a
  // click and the next page finishing load there was previously NO visual
  // feedback at all - a slow operation (deploy, backup, install) just left
  // the old page looking frozen, making users click again thinking nothing
  // registered. window.PanelLoading is also exposed for pages doing their
  // own fetch()-based actions (File Manager, PM2 buttons, etc.) that don't
  // cause a real navigation, so they can opt into the same bar manually.
  // ---------------------------------------------------------------------
  var loadingBar = document.getElementById('panelLoadingBar');
  var loadingBarTimer = null;
  var loadingBarWidth = 0;
  var loadingSafetyTimer = null;

  function loadingStart() {
    if (!loadingBar) return;
    window.clearTimeout(loadingSafetyTimer);
    window.clearInterval(loadingBarTimer);
    loadingBarWidth = 15;
    loadingBar.style.width = loadingBarWidth + '%';
    loadingBar.classList.add('is-active');
    loadingBarTimer = window.setInterval(function () {
      // Creep towards 90% but never reach it on its own - real completion
      // (loadingDone) or the safety timeout snaps it the rest of the way.
      loadingBarWidth += (90 - loadingBarWidth) * 0.1;
      loadingBar.style.width = loadingBarWidth + '%';
    }, 300);
    // Escape valve: a fetch()-based caller that forgets to call done(), or
    // a blocked navigation (validation error with no redirect), would
    // otherwise leave the bar stuck forever.
    loadingSafetyTimer = window.setTimeout(loadingDone, 20000);
  }

  function loadingDone() {
    if (!loadingBar) return;
    window.clearInterval(loadingBarTimer);
    window.clearTimeout(loadingSafetyTimer);
    loadingBar.style.width = '100%';
    window.setTimeout(function () {
      loadingBar.classList.remove('is-active');
      window.setTimeout(function () {
        loadingBar.style.width = '0%';
      }, 200);
    }, 150);
  }

  window.PanelLoading = { start: loadingStart, done: loadingDone };

  function isPlainLeftClick(e) {
    return e.button === 0 && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey;
  }

  // Real top-level navigations (<a> clicks) - skip anything that won't
  // actually replace this page (external/new-tab/download/#anchor/js: link)
  // so the bar doesn't get stuck showing for a click that never navigates.
  document.addEventListener('click', function (e) {
    var link = e.target.closest('a[href]');
    if (!link || !isPlainLeftClick(e)) return;
    if (link.target === '_blank' || link.hasAttribute('download')) return;
    var href = link.getAttribute('href') || '';
    if (href === '' || href.charAt(0) === '#' || href.indexOf('javascript:') === 0 || href.indexOf('mailto:') === 0) return;
    if (link.origin && link.origin !== window.location.origin) return;
    var btn = link.classList.contains('btn') ? link : null;
    if (btn && !btn.classList.contains('is-loading')) btn.classList.add('is-loading');
    loadingStart();
  });

  // Form submits - runs after the data-confirm handler above (registered
  // earlier in this same DOMContentLoaded block, so it already had a
  // chance to call preventDefault() on cancel) - if the event was
  // cancelled, e.defaultPrevented is already true here and nothing shows.
  document.addEventListener('submit', function (e) {
    if (e.defaultPrevented) return;
    var form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    var submitter = e.submitter;
    if (submitter && submitter.tagName === 'BUTTON') {
      // The form data set is built AFTER this event, and a disabled
      // submitter is left out of it - so <button name="action"
      // value="..."> would arrive without its value ("Aksi tidak
      // dikenal"). Carry it over in a hidden input first.
      form.querySelectorAll('input[data-submitter-proxy]').forEach(function (old) { old.remove(); });
      if (submitter.name) {
        var proxy = document.createElement('input');
        proxy.type = 'hidden';
        proxy.name = submitter.name;
        proxy.value = submitter.value;
        proxy.setAttribute('data-submitter-proxy', '');
        form.appendChild(proxy);
      }
      submitter.classList.add('is-loading');
      submitter.disabled = true;
    } else {
      form.querySelectorAll('button[type="submit"]:not([type="button"])').forEach(function (b) {
        b.classList.add('is-loading');
        b.disabled = true;
      });
    }
    loadingStart();
  });

  // Back/forward via bfcache restores the OLD page (with buttons still
  // mid-loading-state from before navigation) without re-running
  // DOMContentLoaded - reset everything visible so it doesn't look stuck.
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    loadingDone();
    document.querySelectorAll('.btn.is-loading').forEach(function (b) {
      b.classList.remove('is-loading');
      b.disabled = false;
    });
  });
});

// ---------------------------------------------------------------------
// Aksi deklaratif - pengganti handler inline (onclick="...", onchange=...)
// yang diblokir Content-Security-Policy panel (lihat app/helpers/csp.php).
// Didelegasikan dari document, jadi juga berlaku untuk HTML yang dimuat
// lewat fetch (mis. tampilan File Manager).
//
//   data-action="nama" [data-args='[1,"x"]']
//       klik -> PanelActions.nama(...args, event, elemen). Hanya fungsi yang
//       didaftarkan halaman sendiri ke window.PanelActions yang bisa
//       dipanggil (bukan sembarang fungsi global seperti eval).
//   data-action-change="nama" [data-args]   sama, saat event change
//   data-autosubmit                          change -> form.submit()
//   data-confirm-click="Pesan?"              klik dibatalkan bila tidak dikonfirmasi
//   data-set-value="#selector" data-value="x"  klik -> isi nilai input
//   data-prevent-submit                      form tidak pernah di-submit
// ---------------------------------------------------------------------
window.PanelActions = window.PanelActions || {};
(function () {
  function callAction(name, el, e) {
    var fn = Object.prototype.hasOwnProperty.call(window.PanelActions, name) ? window.PanelActions[name] : null;
    if (typeof fn !== 'function') { return; }
    var args = [];
    var raw = el.getAttribute('data-args');
    if (raw) {
      try { args = JSON.parse(raw); } catch (err) { args = []; }
      if (!Array.isArray(args)) { args = [args]; }
    }
    return fn.apply(el, args.concat([e, el]));
  }

  document.addEventListener('click', function (e) {
    var confirmEl = e.target.closest('[data-confirm-click]');
    if (confirmEl && !confirm(confirmEl.getAttribute('data-confirm-click'))) {
      e.preventDefault();
      e.stopImmediatePropagation();
      return;
    }
    var setEl = e.target.closest('[data-set-value]');
    if (setEl) {
      var target = document.querySelector(setEl.getAttribute('data-set-value'));
      if (target) { target.value = setEl.getAttribute('data-value') || ''; }
    }
    var actEl = e.target.closest('[data-action]');
    if (actEl) {
      if (actEl.tagName === 'A') { e.preventDefault(); }
      callAction(actEl.getAttribute('data-action'), actEl, e);
    }
  });

  document.addEventListener('change', function (e) {
    var el = e.target;
    if (!el || !el.closest) { return; }
    if (el.hasAttribute('data-autosubmit') && el.form) {
      el.form.submit();
      return;
    }
    if (el.hasAttribute('data-action-change')) {
      callAction(el.getAttribute('data-action-change'), el, e);
    }
  });

  document.addEventListener('submit', function (e) {
    if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-prevent-submit')) {
      e.preventDefault();
    }
  }, true);
})();
