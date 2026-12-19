/*
 * Senua Guard's page script: the page's side of the form lock, which stops spam before a post lands by giving each
 * form a token pulled from the site at the visitor's first interaction.
 *
 * Every POST form on the page gets a hidden token field, a hidden honeypot field and a hidden list of its password and
 * card fields (read from the form's own markup, so their values are never kept in the site's review log). A token is
 * fetched from the site's own route at the visitor's first interaction (a pointer, touch, key, focus or scroll), and a
 * form submitted before one has arrived waits for it. Same-origin POSTs made by script (fetch, XMLHttpRequest, and so
 * jQuery) each carry a fresh token in the X-Senua-Guard-Token header. Tokens are used once: a page the browser shows
 * again from its back-forward cache gets new ones at the next interaction. When a form is sent, its
 * token is also set for two minutes in the __senua_guard cookie ("trap" when the honeypot was filled), so a server that
 * does not read the body before its handler (a bare node:http server) can still check it.
 *
 * The script starts when the page's settings (window.senuaGuard) are there, also when something has run it ahead of
 * them, and asks for tokens on the page's own origin at the path the settings give, whatever scheme or host the site
 * believes it has.
 *
 * A post without a token, with the honeypot filled, or from a page without this script is refused by the site before
 * it lands. The same file in every Senua Guard client (senua-cyber-js browser/forms.js; WordPress copies it).
 *
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: Apache-2.0 OR GPL-2.0-or-later
 */
(function senuaGuardStart() {
  if (!window.fetch) {
    return;
  }
  const cfg = window.senuaGuard;
  if (!cfg || !cfg.token) {
    // The page's settings are not there yet: something has run this file ahead of them (a script optimiser that
    // reorders scripts, or holds inline scripts back). Start when they are set, once.
    if (!window.__senuaGuardWaits) {
      window.__senuaGuardWaits = true;
      try {
        let held = cfg;
        Object.defineProperty(window, 'senuaGuard', {
          configurable: true,
          enumerable: true,
          get() {
            return held;
          },
          set(v) {
            held = v;
            if (v && v.token) {
              Object.defineProperty(window, 'senuaGuard', {
                configurable: true,
                enumerable: true,
                writable: true,
                value: v,
              });
              senuaGuardStart();
            }
          },
        });
      } catch (e) {
        // The property cannot be watched: the page waits for nothing.
      }
    }
    return;
  }
  const HEADER = 'X-Senua-Guard-Token';
  const origFetch = window.fetch.bind(window);
  // The token route is asked on the page's own origin, at the path and query the settings give. A site behind a proxy
  // that ends TLS, or reached under another host name, names an origin the browser will not ask from this page.
  const tokenAt = new URL(cfg.token, window.location.href);
  const tokenUrl =
    tokenAt.origin === window.location.origin
      ? tokenAt.href
      : window.location.origin + tokenAt.pathname + tokenAt.search;

  function sameOrigin(url) {
    try {
      return (
        new URL(url, window.location.href).origin === window.location.origin
      );
    } catch (e) {
      return false;
    }
  }

  function isTokenRoute(url) {
    try {
      return new URL(url, window.location.href).href === tokenUrl;
    } catch (e) {
      return false;
    }
  }

  // A fresh token from the site, or '' when the route cannot be reached (the post is then refused by the site).
  function getToken() {
    return origFetch(tokenUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
      .then(function (r) {
        return r.ok ? r.json() : {};
      })
      .then(function (j) {
        return j && typeof j.token === 'string' ? j.token : '';
      })
      .catch(function () {
        return '';
      });
  }

  // ---- script-made POSTs: fetch and XMLHttpRequest (jQuery uses the latter) -----------------------------------
  window.fetch = function (input, init) {
    const url = typeof input === 'string' ? input : (input && input.url) || '';
    const method = (
      (init && init.method) ||
      (input && input.method) ||
      'GET'
    ).toUpperCase();
    if (method !== 'POST' || !sameOrigin(url) || isTokenRoute(url)) {
      return origFetch(input, init);
    }
    return getToken().then(function (t) {
      const opts = init ? { ...init } : {};
      const headers = new Headers(
        opts.headers || (input && input.headers) || {},
      );
      if (t) {
        headers.set(HEADER, t);
      }
      opts.headers = headers;
      return origFetch(input, opts);
    });
  };

  const xhrOpen = XMLHttpRequest.prototype.open;
  const xhrSend = XMLHttpRequest.prototype.send;

  // A fresh token for a synchronous request, asked synchronously (by the browser's own open and send), or ''.
  function getTokenSync() {
    try {
      const r = new XMLHttpRequest();
      xhrOpen.call(r, 'POST', tokenUrl, false);
      r.setRequestHeader('Accept', 'application/json');
      xhrSend.call(r, null);
      if (r.status >= 200 && r.status < 300) {
        const j = JSON.parse(r.responseText);
        return j && typeof j.token === 'string' ? j.token : '';
      }
    } catch (e) {
      // No token: the post goes without one, and the site refuses it.
    }
    return '';
  }

  XMLHttpRequest.prototype.open = function (...args) {
    const [method, url, async] = args;
    this.__senuaGuard = {
      method: String(method).toUpperCase(),
      url: String(url),
      sync: args.length > 2 && !async,
    };
    return xhrOpen.apply(this, args);
  };
  XMLHttpRequest.prototype.send = function (body) {
    const x = this;
    const s = x.__senuaGuard;
    if (
      !s ||
      s.method !== 'POST' ||
      !sameOrigin(s.url) ||
      isTokenRoute(s.url)
    ) {
      return xhrSend.call(x, body);
    }
    // A synchronous request is sent before send returns, as its caller reads the answer straight after.
    if (s.sync) {
      const st = getTokenSync();
      if (st) {
        try {
          x.setRequestHeader(HEADER, st);
        } catch (e) {
          // The request no longer takes a field: it goes as it is.
        }
      }
      return xhrSend.call(x, body);
    }
    getToken().then(function (t) {
      if (t) {
        try {
          x.setRequestHeader(HEADER, t);
        } catch (e) {
          // The request no longer takes a field: it goes as it is.
        }
      }
      xhrSend.call(x, body);
    });
  };

  // ---- forms ----------------------------------------------------------------------------------------------------
  function hidden(name, value) {
    const i = document.createElement('input');
    i.type = 'hidden';
    i.name = name;
    i.value = value || '';
    return i;
  }

  // The names of the form's password and card fields, from its own markup.
  function sensitiveNames(form) {
    const out = [];
    const els = form.querySelectorAll('input[name]');
    for (let k = 0; k < els.length; k++) {
      const el = els[k];
      const ac = (el.getAttribute('autocomplete') || '').toLowerCase();
      if (
        el.type === 'password' ||
        /(^|\s)(current-password|new-password|one-time-code|cc-[a-z-]+)(\s|$)/.test(
          ac,
        )
      ) {
        out.push(el.name);
      }
    }
    return out;
  }

  const prepared = [];
  // Whether the visitor has interacted with the page yet (unlock, below).
  let interacted = false;

  // The form's token fetched once: while a fetch is on its way, every caller waits for that same fetch (a send held for
  // its token must not go again before the token is there).
  function fill(form) {
    const tf = form.__senuaGuardToken;
    if (!tf || tf.value) {
      return Promise.resolve();
    }
    if (tf.__pending) {
      return tf.__pending;
    }
    tf.__pending = getToken().then(function (t) {
      tf.value = t;
      tf.__pending = null;
    });
    return tf.__pending;
  }

  function prepare(form) {
    if (form.__senuaGuard) {
      return;
    }
    form.__senuaGuard = true;
    if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post') {
      return;
    }
    const trap = document.createElement('div');
    trap.setAttribute('aria-hidden', 'true');
    trap.style.cssText =
      'position:absolute!important;left:-10000px!important;top:auto!important;width:1px!important;height:1px!important;overflow:hidden!important;';
    const hp = document.createElement('input');
    hp.type = 'text';
    hp.name = cfg.honeypot;
    hp.tabIndex = -1;
    hp.autocomplete = 'off';
    hp.value = '';
    trap.appendChild(hp);
    form.appendChild(trap);
    const tf = hidden(cfg.field);
    form.appendChild(tf);
    form.appendChild(hidden(cfg.sensitive, sensitiveNames(form).join(',')));
    form.__senuaGuardToken = tf;
    prepared.push(form);
    if (interacted) {
      fill(form);
    }
  }

  // The first interaction anywhere fetches a token for every form on the page.
  function unlock() {
    if (interacted) {
      return;
    }
    interacted = true;
    prepared.forEach(fill);
  }
  function lock() {
    interacted = false;
    ['pointerdown', 'touchstart', 'keydown', 'focusin', 'scroll'].forEach(
      function (ev) {
        window.addEventListener(ev, unlock, {
          capture: true,
          passive: true,
          once: true,
        });
      },
    );
  }
  lock();

  // A page shown again from the browser's back-forward cache (the Back button) comes back as it was left: a form
  // already sent still holds its token, now used. Each form's token is cleared and the page locked again, so the next
  // interaction fetches new ones as on a first load.
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) {
      return;
    }
    prepared.forEach(function (form) {
      form.__senuaGuardToken.value = '';
      form.__senuaGuardResent = false;
    });
    lock();
  });

  // The form's token in the __senua_guard cookie for two minutes ("trap" when its honeypot was filled), for a server
  // that checks before it reads the body.
  function setCookie(form) {
    const tf = form.__senuaGuardToken;
    const hp = form.querySelector(`input[name="${cfg.honeypot}"]`);
    const v = hp && hp.value ? 'trap' : (tf && tf.value) || '';
    if (!v) {
      return;
    }
    document.cookie = `__senua_guard=${encodeURIComponent(
      v,
    )}; Path=/; Max-Age=120; SameSite=Strict${
      window.location.protocol === 'https:' ? '; Secure' : ''
    }`;
  }

  // A form submitted before its token arrived waits for it, then is submitted again by the same button. That second
  // submit goes on as it is, once: with its token, or without one when the route could not be reached (the site then
  // refuses it), never held again.
  document.addEventListener(
    'submit',
    function (e) {
      const form = e.target;
      if (!form || !form.__senuaGuardToken) {
        return;
      }
      if (form.__senuaGuardToken.value || form.__senuaGuardResent) {
        form.__senuaGuardResent = false;
        setCookie(form);
        return;
      }
      e.preventDefault();
      e.stopImmediatePropagation();
      const submitter = e.submitter || null;
      interacted = true;
      fill(form).then(function () {
        setCookie(form);
        form.__senuaGuardResent = true;
        if (form.requestSubmit) {
          form.requestSubmit(
            submitter && submitter.form === form ? submitter : undefined,
          );
        } else {
          // form.submit() fires no submit event, so the flag is cleared here
          form.__senuaGuardResent = false;
          form.submit();
        }
      });
    },
    true,
  );

  // Forms on the page now, and any added later (pop-ups, checkout fragments, forms loaded by script).
  function scan(root) {
    const forms = root.querySelectorAll ? root.querySelectorAll('form') : [];
    for (let k = 0; k < forms.length; k++) {
      prepare(forms[k]);
    }
  }
  function start() {
    scan(document);
    new MutationObserver(function (list) {
      list.forEach(function (m) {
        m.addedNodes.forEach(function (n) {
          if (n.nodeType === 1) {
            if (n.tagName === 'FORM') {
              prepare(n);
            }
            scan(n);
          }
        });
      });
    }).observe(document.documentElement, { childList: true, subtree: true });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
