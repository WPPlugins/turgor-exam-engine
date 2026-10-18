/*
 * Sign-in popup. Any link with class `tg-auth-open` opens a native <dialog>
 * (which gives focus trapping and Esc-to-close). Forms come from, and post
 * to, the plugin's REST endpoints; without JS the link's href still goes to
 * the login page.
 */
(function () {
  'use strict';

  var cfg = window.turgeeAuth;
  if (!cfg || typeof HTMLDialogElement !== 'function') { return; }

  var dialog, body, message, opener, returnTo = '';

  function build() {
    if (dialog) { return; }
    dialog = document.createElement('dialog');
    dialog.className = 'tg-auth-dialog';
    dialog.setAttribute('aria-label', cfg.label);

    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'tg-auth-dialog__close';
    close.setAttribute('aria-label', cfg.close);
    close.textContent = '\u00d7';
    close.addEventListener('click', function () { dialog.close(); });

    body = document.createElement('div');
    body.className = 'tg-auth-dialog__body';

    message = document.createElement('p');
    message.className = 'tg-auth-dialog__message';
    message.setAttribute('role', 'alert');

    dialog.appendChild(close);
    dialog.appendChild(body);
    dialog.appendChild(message);
    document.body.appendChild(dialog);

    // A click on the backdrop (the dialog element itself) closes it.
    dialog.addEventListener('click', function (e) { if (e.target === dialog) { dialog.close(); } });
    dialog.addEventListener('close', function () { if (opener && opener.focus) { opener.focus(); } });

    body.addEventListener('click', function (e) {
      var link = e.target.closest('a[data-tg-auth-view]');
      if (!link) { return; }
      e.preventDefault();
      load(link.getAttribute('data-tg-auth-view'));
    });

    body.addEventListener('submit', function (e) {
      var form = e.target.closest('form');
      if (!form) { return; }
      e.preventDefault();
      submit(form);
    });
  }

  function say(text) { message.textContent = text || ''; }

  var latest = 0;

  // The popup must never be a dead end. When a screen cannot be loaded (REST
  // blocked by a security plugin, a firewall page, a 404) and the popup was
  // opened from a real link, go where that link points; otherwise say so.
  function fallback() {
    var href = opener && opener.getAttribute ? opener.getAttribute('href') : '';
    if (href && href.charAt(0) !== '#' && opener.href) {
      if (dialog.open) { dialog.close(); }
      window.location.href = opener.href;
      return;
    }
    say(cfg.error);
  }

  function json(r) {
    return r.json().then(
      function (data) { return { ok: r.ok, data: data }; },
      function () { return { ok: r.ok, data: null }; }
    );
  }

  function load(view) {
    var mine = ++latest;
    say('');
    var url = cfg.screenUrl + (cfg.screenUrl.indexOf('?') === -1 ? '?' : '&') +
      'view=' + encodeURIComponent(view) + '&return=' + encodeURIComponent(returnTo);

    fetch(url, { credentials: 'same-origin' })
      .then(json)
      .then(function (res) {
        if (mine !== latest) { return; }
        var data = res.data;
        if (!res.ok || !data || typeof data.html !== 'string') { fallback(); return; }
        body.innerHTML = data.html;
        document.dispatchEvent(new CustomEvent('turgee-auth:screen', { detail: { view: data.view, root: body } }));
        var first = body.querySelector('input:not([type=hidden]):not([tabindex="-1"])');
        if (first) { first.focus(); }
      })
      .catch(function () { if (mine === latest) { fallback(); } });
  }

  function submit(form) {
    var button = form.querySelector('button[type=submit]');
    if (button) { button.disabled = true; }
    say(cfg.working);

    function failed() {
      say(cfg.error);
      if (button) { button.disabled = false; }
      document.dispatchEvent(new CustomEvent('turgee-auth:submitted', { detail: { root: body, ok: false } }));
    }

    fetch(cfg.submitUrl, { method: 'POST', credentials: 'same-origin', body: new FormData(form) })
      .then(json)
      .then(function (res) {
        var data = res.data;
        if (!data || typeof data !== 'object') { failed(); return; }
        if (data.ok && data.redirect) {
          window.location.href = data.redirect;
          return;
        }
        if (!res.ok && typeof data.message !== 'string') { failed(); return; }
        say(typeof data.message === 'string' ? data.message : cfg.error);
        if (button) { button.disabled = false; }
        document.dispatchEvent(new CustomEvent('turgee-auth:submitted', { detail: { root: body, ok: !!data.ok } }));
      })
      .catch(failed);
  }

  function safeView(view) { return view === 'signup' ? 'signup' : 'login'; }

  var HASH_VIEWS = { '#turgor-login': 'login', '#turgor-signup': 'signup' };
  var SELECTOR = '.tg-auth-open, a[href="#turgor-login"], a[href="#turgor-signup"]';

  function open(view, trigger) {
    build();
    opener = trigger || null;
    returnTo = window.location.href.split('#')[0];
    load(safeView(view));
    if (!dialog.open) { dialog.showModal(); }
  }

  document.addEventListener('click', function (e) {
    var trigger = e.target.closest(SELECTOR);
    if (!trigger || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
    e.preventDefault();
    open(trigger.getAttribute('data-tg-auth-view') || HASH_VIEWS[trigger.getAttribute('href')] || 'login', trigger);
  });

  // A link such as https://example.org/page/#turgor-login opens the popup on arrival.
  if (HASH_VIEWS[window.location.hash]) {
    var openFromHash = function () {
      var view = HASH_VIEWS[window.location.hash];
      if (!view) { return; }
      open(view, null);
      // Drop the hash so a reload does not reopen the popup.
      if (window.history && history.replaceState) {
        history.replaceState(null, '', window.location.pathname + window.location.search);
      }
    };

    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', openFromHash);
    } else {
      openFromHash();
    }
  }
})();
