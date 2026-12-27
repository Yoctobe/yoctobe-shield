/* Yoctobe Shield. Gets the visitor a pass: one Turnstile check, in the background, the first time they start using a
   form (or their first click, or at once on login and checkout pages). A form sent before the pass has arrived waits
   for it and is then sent as if nothing happened. Nothing is loaded from Cloudflare before that moment. */
(function (w, d) {
  'use strict';
  var C = w.yshConfig;
  if (!C || w.ysh) return;

  var busy = false, failed = false, open = 0, held = null, wrap = null, box = null, note = null, wid = null, timer = 0;

  function has() { return /(?:^|;\s*)ysh_ok=1/.test(d.cookie); }

  /* Bottom right corner: the Turnstile box (empty unless Cloudflare wants a click) and a line of text while a form waits. */
  function ui() {
    if (wrap) return;
    wrap = d.createElement('div');
    wrap.id = 'ysh';
    wrap.style.cssText = 'position:fixed;z-index:2147483646;right:12px;bottom:12px;display:flex;flex-direction:column;align-items:flex-end;gap:8px;max-width:calc(100vw - 24px);pointer-events:none';
    box = d.createElement('div');
    box.style.pointerEvents = 'auto';
    note = d.createElement('div');
    note.setAttribute('role', 'status');
    note.style.cssText = 'display:none;pointer-events:auto;max-width:340px;padding:10px 14px;border-radius:10px;background:#475569;color:#fff;font:14px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;box-shadow:0 6px 24px rgba(15,23,42,.25)';
    wrap.appendChild(box);
    wrap.appendChild(note);
    d.body.appendChild(wrap);
  }
  function say(text) {
    ui();
    note.textContent = text || '';
    note.style.display = text ? 'block' : 'none';
  }

  function finish(ok) {
    if (!busy) return;
    busy = false;
    clearTimeout(timer);
    if (wid !== null && w.turnstile) { try { w.turnstile.remove(wid); } catch (e) {} }
    wid = null;
    var h = held;
    held = null;
    failed = !ok && !!h; // the visitor has now been told; their next try goes to the site
    if (ok || !h) { say(''); } else { say(C.t[1]); setTimeout(function () { if (!busy) say(''); }, 9000); }
    if (ok && h) {
      if (h.b && h.b.isConnected) h.b.click();
      else if (h.f && h.f.isConnected) { if (h.f.requestSubmit) h.f.requestSubmit(); else h.f.submit(); }
    }
  }

  function draw() {
    ui();
    try {
      wid = w.turnstile.render(box, {
        sitekey: C.k,
        action: 'pass',
        appearance: 'interaction-only',
        retry: 'never',
        callback: function (token) {
          fetch(C.u, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ token: token }) })
            .then(function (r) { finish(r.ok && has()); }, function () { finish(false); });
        },
        'before-interactive-callback': function () { clearTimeout(timer); },
        'error-callback': function () { finish(false); return true; },
        'unsupported-callback': function () { finish(false); }
      });
    } catch (e) { finish(false); }
  }

  function check() {
    if (busy || has()) return;
    busy = true;
    timer = setTimeout(function () { finish(false); }, 30000);
    if (w.turnstile) { draw(); return; }
    var s = d.createElement('script');
    s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
    s.async = true;
    s.onload = draw;
    s.onerror = function () { finish(false); };
    d.head.appendChild(s);
  }

  /* A form this site receives itself. */
  function mine(f) {
    if (!f || !f.getAttribute) return false;
    if ((f.getAttribute('method') || '').toLowerCase() !== 'post' && !(f.closest && f.closest('.nf-form-cont'))) return false;
    try { return new URL(f.getAttribute('action') || '', location.href).origin === location.origin; } catch (e) { return false; }
  }
  function sender(t) {
    var b = t && t.closest ? t.closest('button,input[type=submit],input[type=image]') : null;
    if (!b || b.disabled) return null;
    var type = (b.getAttribute('type') || (b.nodeName === 'BUTTON' ? 'submit' : '')).toLowerCase();
    return (type === 'submit' || type === 'image') && mine(b.form) ? b : null;
  }
  /* No pass yet: keep the form back and send it when the pass arrives. If the check has just failed and the visitor
     has been told, their next try goes through (the click and the submit that follows it) and the site answers. */
  function guard(e, h) {
    if (has() || Date.now() < open) return;
    if (failed) { failed = false; open = Date.now() + 1500; check(); return; }
    e.preventDefault();
    e.stopImmediatePropagation();
    held = h;
    say(C.t[0]);
    check();
  }
  d.addEventListener('click', function (e) {
    var b = sender(e.target);
    if (b) guard(e, { b: b });
  }, true);
  d.addEventListener('submit', function (e) {
    if (mine(e.target)) guard(e, { f: e.target, b: e.submitter });
  }, true);

  /* "Anywhere" mode also counts moving the mouse and scrolling, because a payment button inside a frame tells the page nothing. */
  var kinds = ['focusin', 'pointerdown', 'keydown', 'touchstart'].concat(C.a ? ['pointermove', 'wheel', 'scroll'] : []);
  /* Stays on for the life of the page: a pass that runs out (12 hours or 30 submissions) is replaced the same way. */
  var looked = 0;
  function wake(e) {
    var now = Date.now(), t = e.target;
    if (busy || now - looked < 1000) return;
    if (!C.a && !(t && t.closest && t.closest('form,input,textarea,select,[contenteditable]'))) return;
    looked = now;
    check();
  }
  kinds.forEach(function (k) { d.addEventListener(k, wake, { capture: true, passive: true }); });
  if (C.e || d.querySelector('input[type=password]')) check();

  w.ysh = { check: check, has: has };
})(window, document);
