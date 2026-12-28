/* Jirjirak mini app v2 — runtime: API client, router, sheets, toasts, theme, formatting.
 *
 * Screens are plain functions that return markup built from the generated components (JK.C, see
 * components.js); flows register them with JK.route(). Interaction is delegated: an element with
 * data-go="route" navigates, one with data-act="name" runs the action registered with JK.on(name).
 *
 * Contract with the server (routes/miniapp.php): POST /app/{slug}/api/<name>, JSON, every body carries
 * Telegram's signed initData. Refusals are {error, code?} with 4xx; this file turns the ones every
 * screen shares (phone lock, a failed signature, a closed shop) into their own pages.
 */
(function () {
  'use strict';
  const JK = window.JK = window.JK || {};
  const C = JK.C;
  const tg = window.Telegram && window.Telegram.WebApp ? window.Telegram.WebApp : null;
  const CFG = window.JK_CONFIG || {};
  JK.tg = tg;
  JK.cfg = CFG;

  /* ── formatting ─────────────────────────────────────────────────── */
  const FA = '۰۱۲۳۴۵۶۷۸۹';
  const fmt = JK.fmt = {
    /** Persian digits, grouped: 450000 → «۴۵۰٬۰۰۰». */
    n: v => (Number(v) || 0).toLocaleString('fa-IR'),
    /** Up to two decimals: 12.5 → «۱۲٫۵». */
    d: v => (Number(v) || 0).toLocaleString('fa-IR', { maximumFractionDigits: 2 }),
    toman: v => fmt.n(v) + ' تومان',
    /** An identifier — an order, a ticket — in Persian digits without grouping. */
    /** An identifier: an order or ticket NUMBER in Persian digits («۱۲۴۸»); a tracking CODE with letters
     *  («ACE78A36») exactly as the bot and support write it, held left-to-right inside the Persian line. */
    id: v => { const s = String(v == null ? '' : v); return /[A-Za-z]/.test(s) ? '\u2066' + s + '\u2069' : s.replace(/\d/g, d => FA[+d]); },
    /** What the customer typed (Persian, Arabic or Latin digits, any separators) as a number. */
    num: s => +String(s == null ? '' : s).replace(/[۰-۹]/g, d => FA.indexOf(d)).replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/[^\d]/g, '') || 0,
    /** A volume: 0.5 → «۵۰۰ مگ», 50 → «۵۰ گیگ», 1500 → «۱٫۵ ترابایت» (the edge-flow formatting rule). */
    gb: v => { v = Number(v) || 0; if (v >= 1000) return fmt.d(v / 1000) + ' ترابایت'; if (v > 0 && v < 1) return fmt.n(Math.round(v * 1000)) + ' مگ'; return fmt.d(v) + ' گیگ'; },
    /** A balance that no longer fits: ≥ 1e9 → «۱٫۲۵ میلیارد». */
    big: v => (Number(v) || 0) >= 1e9 ? fmt.d(Math.round(v / 1e7) / 100) + ' میلیارد' : fmt.n(v),
    /** A figure for a small tile: ≥ 1e9 → «۱٫۲۵ میلیارد», ≥ 1e8 → «۲۵۹٫۹ میلیون», otherwise grouped. */
    tile: v => (Number(v) || 0) >= 1e9 ? fmt.big(v) : (Number(v) || 0) >= 1e8 ? fmt.d(Math.round(v / 1e5) / 10) + ' میلیون' : fmt.n(v),
    users: v => ({ 1: 'یک کاربر', 2: 'دو کاربر', 3: 'سه کاربر', 4: 'چهار کاربر', 5: 'پنج کاربر' }[v] || fmt.n(v) + ' کاربر'),
    esc: s => JK.esc(s),
    /** « · » between parts: held in right-to-left by marks, so a digit beside it is never read as «۱۰». */
    sep: ' \u200F·\u200F ',
    /** Server text in Persian digits: «25,000 تومان» → «۲۵٬۰۰۰ تومان» (separators inside numbers only).
     *  Digit groups split by spaces — a card number «6037 9918 1234 5678» in the shop's card-to-card
     *  wording — are held left-to-right: inside a Persian sentence the browser lays such groups out
     *  right to left, and the customer read the card number backwards.
     *  A run with a Latin letter in it — «V2rayNG», «N2», «TRC20», a link — is a name and keeps its digits. */
    text: s => String(s == null ? '' : s).replace(/(\d),(?=\d{3})/g, '$1٬').replace(/[A-Za-z0-9](?:[\w.\-:\/?=&%#@+~]*[A-Za-z0-9])?/g, w => /[A-Za-z]/.test(w) ? w : w.replace(/\d/g, d => FA[+d]))
      .replace(/[۰-۹]{2,}(?:[ \u00a0]+[۰-۹]{2,})+/g, m => '\u2066' + m + '\u2069'),
  };

  /* ── API ────────────────────────────────────────────────────────── */
  JK.initData = () => (tg && tg.initData) || CFG.initData || '';
  /** A money call the shop guards with a fingerprint is proved on the phone and sent once more (JK.biometric). */
  JK.api = (path, body, opts) => send(path, body, opts).catch(e => {
    if (!e || (e.code !== 'biometric_setup' && e.code !== 'biometric_required') || (body && body.biometricGrant)) return Promise.reject(e);
    return JK.biometric(e.code).then(biometricGrant => JK.api(path, Object.assign({}, body, { biometricGrant }), opts));
  });
  function send(path, body, opts) {
    opts = opts || {};
    if (window.JK_FIXTURE) return JK.fixture(path, body);
    const url = '/app/' + encodeURIComponent(CFG.slug) + '/api/' + path;
    let init;
    if (body instanceof FormData) {
      body.append('initData', JK.initData());
      init = { method: 'POST', headers: { Accept: 'application/json' }, body };
    } else {
      init = { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(Object.assign({ initData: JK.initData() }, body || {})) };
    }
    // A stalled connection ends as «no answer», not as a page that loads forever; an upload gets longer.
    let timer = null;
    if (window.AbortController) { const stop = new AbortController(); init.signal = stop.signal; timer = setTimeout(() => stop.abort(), opts.timeout || (body instanceof FormData ? 120000 : 45000)); }
    const settled = () => clearTimeout(timer);
    const answer = fetch(url, init).then(r => r.json().then(j => ({ r, j: j && typeof j === 'object' ? j : null }), () => ({ r, j: null })).then(({ r, j }) => {
      // A 200 whose body is not JSON is a failure too: a handler would otherwise read fields off nothing.
      if (r.status === 429 && !(j && j.error)) return Promise.reject({ status: 429, code: 'throttled', error: 'کمی آهسته‌تر؛ چند لحظه‌ی دیگر دوباره امتحان کن.' });
      if (!j) return Promise.reject({ status: r.status, code: 'bad_response', error: 'پاسخ نامعتبر از سرور.' });
      if (r.ok) return j;
      j.status = r.status;
      if (!opts.raw) JK.shared(j);
      return Promise.reject(j);
    }), () => Promise.reject({ status: 0, code: 'network', error: 'اتصال برقرار نشد.' }));
    answer.then(settled, settled);
    return answer;
  }
  /**
   * The phone's half of Support\MiniAppBiometric: register this device once, then trade a fingerprint
   * (or face) for a one-time grant. Everything the phone can refuse is asked BEFORE the server makes a
   * secret, so a phone that cannot keep one never locks the customer out.
   */
  JK.biometric = function (code) {
    const no = (error) => Promise.reject({ status: 403, code: 'biometric', error });
    const bm = tg && tg.BiometricManager;
    if (!bm || (tg.isVersionAtLeast && !tg.isVersionAtLeast('7.2'))) return no('این کار تأیید با اثر انگشت می‌خواهد؛ تلگرام را به‌روز کن یا از گوشی انجامش بده.');
    const ask = (fn) => new Promise(res => fn(res));
    const reason = { reason: 'برای تأیید این کار' };
    return (bm.isInited ? Promise.resolve() : ask(res => bm.init(() => res()))).then(() => {
      if (!bm.isBiometricAvailable) return no('اثر انگشت یا تشخیص چهره روی این گوشی فعال نیست.');
      if (bm.isAccessGranted) return null;
      if (bm.isAccessRequested) return no('در تنظیمات همین ربات در تلگرام، اجازه‌ی اثر انگشت را روشن کن.');
      return ask(res => bm.requestAccess(reason, ok => res(ok))).then(ok => ok ? null : no('بدون اجازه‌ی اثر انگشت این کار انجام نمی‌شود.'));
    }).then(() => {
      if (code === 'biometric_required') return bm.isBiometricTokenSaved ? null : no('تأیید این حساب روی گوشی دیگری ثبت شده؛ برای بازنشانی به پشتیبانی پیام بده.');
      return send('biometricRegister', {}, { raw: true }).then(r => ask(res => bm.updateBiometricToken(r.secret, ok => res(ok))))
        .then(ok => ok ? null : no('ثبت اثر انگشت روی گوشی انجام نشد؛ به پشتیبانی پیام بده.'));
    }).then(() => ask(res => bm.authenticate(reason, (ok, token) => res(ok && token))))
      .then(secret => secret ? send('biometricProof', { secret }, { raw: true }) : no('تأیید نشد؛ چیزی جابه‌جا نشده.'))
      .then(r => r.grant || '');
  };
  /** Refusals every screen answers the same way. A sheet over the page goes too: the refusal is about all of it. */
  JK.shared = function (j) {
    if (j.code === 'phone' || j.status === 401 || j.error === 'auth_failed' || j.error === 'no_user' || j.code === 'inactive') {
      sheetClose = null; JK.sheet.close();
      const at = JK.current(); if (at && !GATES[at.name]) JK.entry = { name: at.name, params: at.params };   // «دوباره بررسی کن» returns here
    }
    if (j.code === 'phone') JK.replace('phone', { phone: j.phone });
    else if (j.status === 401 || j.error === 'auth_failed') JK.replace('outside');
    else if (j.error === 'no_user') JK.replace('outside', { noUser: true });
    else if (j.code === 'inactive') JK.replace('closed', { text: j.error });
  };
  JK.fixture = function (path, body) {
    const f = window.JK_FIXTURE[path];
    const v = typeof f === 'function' ? f(body || {}) : f;
    if (v === undefined) return Promise.reject({ status: 404, error: 'fixture missing: ' + path });
    return v && v.__error ? Promise.reject(v.__error) : Promise.resolve(JSON.parse(JSON.stringify(v)));
  };

  /* ── me (the shared payload) ────────────────────────────────────── */
  JK.me = null;
  JK.loadMe = () => JK.api('me', null, { timeout: 25000 }).then(d => { JK.me = d; return d; });

  /* ── haptics, toast ─────────────────────────────────────────────── */
  JK.haptic = (kind) => { try { if (!tg || !tg.HapticFeedback) return; if (kind === 'tap') tg.HapticFeedback.selectionChanged(); else tg.HapticFeedback.notificationOccurred(kind); } catch (e) { /* older clients */ } };
  let toastTimer;
  JK.toast = function (message, tone) {
    let el = document.getElementById('jk-toast');
    if (!el) { el = document.createElement('div'); el.id = 'jk-toast'; el.className = 'jk-toast'; el.setAttribute('role', 'status'); el.setAttribute('aria-live', 'polite'); document.body.appendChild(el); }
    el.innerHTML = C.Toast({ Tone: tone || 'Success', Message: message, _cls: '' });
    el.classList.add('show');
    clearTimeout(toastTimer); toastTimer = setTimeout(() => el.classList.remove('show'), 2400);
    JK.haptic(tone === 'Danger' ? 'error' : tone === 'Warning' ? 'warning' : 'success');
  };
  JK.fail = (e) => JK.toast((e && e.error) || 'خطایی رخ داد؛ دوباره تلاش کن.', 'Danger');

  JK.copy = function (text, message) {
    const done = () => JK.toast(message || 'کپی شد');
    if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text).then(done, () => fallback());
    fallback();
    function fallback() {
      const t = document.createElement('textarea'); t.value = text; t.style.position = 'fixed'; t.style.opacity = '0';
      document.body.appendChild(t); t.select();
      let copied = false;
      try { copied = document.execCommand('copy'); } catch (e) { /* copy may be forbidden in the WebView */ }
      t.remove();
      if (copied) done(); else JK.toast('کپی نشد؛ متن را نگه دار و دستی کپی کن.', 'Danger');
    }
  };
  /** Only web and Telegram links open; anything else (javascript:, data:, file: …) is ignored. */
  JK.openLink = (u) => {
    if (!u) return;
    let proto; try { proto = new URL(String(u), window.location.href).protocol; } catch (e) { return; }
    if (proto !== 'https:' && proto !== 'http:' && proto !== 'tg:') return;
    if (/^https:\/\/t\.me\//.test(u) && tg && tg.openTelegramLink) tg.openTelegramLink(u); else if (tg && tg.openLink) tg.openLink(u); else window.open(u, '_blank', 'noopener');
  };
  JK.openBot = (payload) => { const u = (JK.me && JK.me.botUsername) || CFG.bot; if (u) JK.openLink('https://t.me/' + u + (payload ? '?start=' + encodeURIComponent(payload) : '')); else if (tg) tg.close(); };

  /* ── theme ──────────────────────────────────────────────────────── */
  JK.applyTheme = function () {
    const dark = CFG.theme ? CFG.theme === 'dark' : !!(tg && tg.colorScheme === 'dark');
    document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
    const canvas = getComputedStyle(document.documentElement).getPropertyValue('--jk-canvas').trim();
    try { if (tg) { tg.setHeaderColor && tg.setHeaderColor(canvas); JK.bar && document.querySelector && JK.bar(document.querySelector('.jk-sky')); tg.setBackgroundColor && tg.setBackgroundColor(canvas); tg.setBottomBarColor && tg.setBottomBarColor(canvas); } } catch (e) { /* older clients */ }
  };

  /* ── router ─────────────────────────────────────────────────────── */
  const routes = JK.routes = {};
  const stack = [];
  /**
   * Register a screen.
   * @param name   route name, used by data-go and JK.go
   * @param render (params) → markup string, or a Promise of one
   * @param opts   {root: true} for the five tab roots (no back button)
   */
  JK.route = (name, render, opts) => { routes[name] = Object.assign({ render }, opts || {}); };
  JK.current = () => stack[stack.length - 1] || null;
  /** Taken before a request, asked after it: is the customer still on the page that made it? */
  JK.here = () => { const at = JK.current(); return () => JK.current() === at; };
  // How the next page comes in (miniapp-v2.css «motion»): go — from ahead, back — from behind, root — up, ready — in place.
  let nav = 'root';
  // Where the customer was on a page, so «back» returns to that row and not to the top of a long list.
  JK.go = (name, params) => { const c = JK.current(); if (c) c.y = window.scrollY; nav = 'go'; stack.push({ name, params: params || {} }); return show(); };
  JK.replace = (name, params) => { nav = 'ready'; stack.pop(); stack.push({ name, params: params || {} }); return show(); };
  JK.root = (name, params) => { nav = 'root'; stack.length = 0; stack.push({ name, params: params || {} }); return show(); };
  /** Pages that stand in for the whole app: there is nothing behind them to go back to. */
  const GATES = { loading: 1, offline: 1, phone: 1, outside: 1, closed: 1 };
  /** A page with nothing under it (a link opened it, or it replaced a tab) goes back to Home, not out of the app. */
  const lonely = () => { const c = JK.current(); return !!(c && stack.length === 1 && routes[c.name] && !routes[c.name].root && !GATES[c.name]); };
  const canBack = () => { const c = JK.current(), r = c && routes[c.name]; return lonely() || (stack.length > 1 && !(r && r.root)); };
  JK.back = () => { if (JK.sheet.isOpen()) return JK.sheet.close(); if (stack.length > 1) { nav = 'back'; stack.pop(); return show(false, JK.current().y); } if (lonely()) return JK.root('home'); if (tg) tg.close(); };
  JK.refresh = () => show(true);
  /** Draw the open route again with new params, in place: no jump to the top, no entrance animation. */
  JK.repaint = (params) => { const c = JK.current(); if (c && params) c.params = params; return show(true, 0, true); };
  /** The place a route belongs to: it tints the light at the top of the page (miniapp-look.css). */
  const ZONES = [[/^(wallet|history|topup|transfer|giftcode|orders|report)/, 'wallet'], [/^(wheel|raffle|invite|affiliate|reseller|joingift|giftclaim)/, 'gift'],
    [/^(support|ticket|help|apps)/, 'help'], [/^(admin|menu)/, 'staff']];
  const zoneOf = (name) => (ZONES.find(([re]) => re.test(name)) || [0, 'home'])[1];
  let renderSeq = 0;
  function show(keepScroll, returnTo, quiet) {
    const top = JK.current();
    const route = top && routes[top.name];
    const seq = ++renderSeq;
    if (!route) { mount(JK.screens.missing()); return Promise.resolve(); }
    if (tg && tg.BackButton) { if (canBack() || JK.sheet.isOpen()) tg.BackButton.show(); else tg.BackButton.hide(); }
    const y = keepScroll ? window.scrollY : (returnTo || 0);
    const host = document.getElementById('app'); if (host && host.classList) { host.classList.toggle('jk-still', !!keepScroll); host.setAttribute('data-nav', nav); host.setAttribute('data-zone', zoneOf(top.name)); nav = 'ready'; }
    let out;
    try { out = route.render(top.params); } catch (e) { console.error(e); out = JK.screens.error(e); }
    if (out && typeof out.then === 'function') {
      if (route.loading && !quiet) { mount(route.loading(top.params)); window.scrollTo(0, keepScroll ? y : 0); }
      return out.then(html => { if (seq === renderSeq) {
        // The skeleton already made the entrance; what replaces it only fades in.
        if (route.loading && !quiet && host && host.setAttribute) host.setAttribute('data-nav', 'ready');
        mount(html); if (y || !route.loading) window.scrollTo(0, y); }
        // The page this answer was for is gone: what it wanted to do once drawn must not run on another one.
        else JK._after.length = 0; },
        e => { console.error('route', top.name, e); if (seq === renderSeq) mount(JK.screens.error(e)); });
    }
    mount(out); window.scrollTo(0, y);
    return Promise.resolve();
  }
  let settle = null;
  function mount(html) {
    const app = document.getElementById('app');
    app.innerHTML = html;
    JK.decorate(app);
    if (JK.bar && app.querySelector) JK.bar(app.querySelector('.jk-sky'));
    // The entrance plays once: whatever a page redraws on its own afterwards (a poll, a filter) appears in place.
    clearTimeout(settle); settle = setTimeout(() => app.classList && app.classList.add('jk-still'), 900);
    const after = JK._after.splice(0);
    after.forEach(fn => { try { fn(app); } catch (e) { console.error(e); } });
  }
  /** Roll a number shown in `el` from one value to another: money that changed is seen changing. */
  JK.roll = (el, from, to, text) => {
    const still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (!el || from === to || still || !window.requestAnimationFrame) { if (el) el.textContent = text(to); return; }
    const run = el._roll = {}, start = performance.now(), ms = 420;
    const step = (now) => {
      if (el._roll !== run) return;   // a newer change took over
      const k = Math.min(1, (now - start) / ms), e = 1 - Math.pow(1 - k, 3);
      el.textContent = text(Math.round(from + (to - from) * e));
      if (k < 1) requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
  };
  JK._after = [];
  /** Run once the markup a screen just returned is in the document (to start a timer, focus a field). */
  JK.after = (fn) => { JK._after.push(fn); };

  /* ── actions ────────────────────────────────────────────────────── */
  const actions = JK.actions = {};
  JK.on = (name, fn) => { actions[name] = fn; };
  function closestData(el, attr) { while (el && el !== document) { if (el.hasAttribute && el.hasAttribute(attr)) return el; el = el.parentNode; } return null; }
  document.addEventListener('click', (ev) => {
    const act = closestData(ev.target, 'data-act');
    const go = closestData(ev.target, 'data-go');
    const el = act && (!go || go.contains(act)) ? act : go;
    if (!el || el.getAttribute('aria-disabled') === 'true') return;
    const btn = el.closest ? el.closest('.c-Button') : null;
    if (el.getAttribute('aria-busy') === 'true' || (btn && btn.getAttribute('aria-busy') === 'true')) { ev.preventDefault(); return; }   // a busy control ignores taps and key repeats
    ev.preventDefault();
    JK.haptic('tap');
    if (el === act) {
      // One tap, one request: whatever the control looks like, it is deaf until its own action has answered.
      const fn = actions[el.getAttribute('data-act')];
      if (!fn || el._running) return;
      el._running = true;
      const free = () => { el._running = false; };
      let out; try { out = fn(el, ev); } catch (e) { free(); throw e; }
      Promise.resolve(out).then(free, e => { free(); JK.fail(e); });
      return;
    }
    const target = el.getAttribute('data-go');
    let params = {}; try { params = JSON.parse(el.getAttribute('data-params') || '{}'); } catch (e) { /* none */ }
    // A control inside the open sheet that navigates takes the sheet down first (its own close hook pops a sheet route).
    if (target !== 'back' && el.closest && el.closest('#jk-ov')) JK.sheet.close({ leaving: true });
    if (target === 'back') JK.back(); else if (el.hasAttribute('data-root')) JK.root(target, params); else JK.go(target, params);
  });
  document.addEventListener('keydown', (ev) => {
    if ((ev.key === 'Enter' || ev.key === ' ') && ev.target.matches('[data-go],[data-act]') && !/^(INPUT|TEXTAREA|BUTTON)$/.test(ev.target.tagName)) { ev.preventDefault(); ev.target.click(); }
  });
  /** Attributes that make a component root a control: role, focus, and what it does. */
  JK.go_ = (route, params, extra) => 'data-go="' + route + '"' + (params ? " data-params='" + JSON.stringify(params).replace(/'/g, '&#39;') + "'" : '') + ' role="button" tabindex="0"' + (extra ? ' ' + extra : '');
  JK.act_ = (name, data, extra) => 'data-act="' + name + '"' + (data ? Object.keys(data).map(k => ' data-' + k + '="' + JK.esc(data[k]) + '"').join('') : '') + ' role="button" tabindex="0"' + (extra ? ' ' + extra : '');
  /** A component as a <button>: the component's own look, a real control underneath. */
  JK.btn = (label, act, opts) => {
    opts = opts || {};
    const attrs = (act ? (act.root ? JK.go_(act.root, act.params, 'data-root') : act.go ? JK.go_(act.go, act.params) : JK.act_(act.act, act.data)) : '') + (opts.disabled ? ' aria-disabled="true"' : '') + (opts.busy ? ' aria-busy="true"' : '');
    return C.Button({ Type: opts.type || 'Primary', State: opts.disabled ? 'Disabled' : opts.busy ? 'Loading' : 'Default', Label: label, _attrs: attrs, _cls: opts.cls == null ? '' : opts.cls });
  };
  /** Mark a button busy while its request runs; returns a function that puts it back. */
  JK.busy = (el) => {
    const b = el && (el.closest ? el.closest('.c-Button') : null);
    if (!b) return () => {};
    b.setAttribute('aria-busy', 'true');
    return () => b.removeAttribute('aria-busy');
  };

  /* ── sheet ──────────────────────────────────────────────────────── */
  let sheetClose = null, sheetSeq = 0;
  JK.sheet = {
    open(html, onClose) {
      let ov = document.getElementById('jk-ov');
      if (!ov) {
        ov = document.createElement('div'); ov.id = 'jk-ov'; ov.className = 'jk-ov';
        ov.innerHTML = '<div class="jk-sheet" role="dialog" aria-modal="true"></div>';
        ov.addEventListener('click', e => { if (e.target === ov) JK.sheet.close(); });
        document.body.appendChild(ov);
      }
      ov.firstChild.innerHTML = html;
      JK.decorate(ov.firstChild);
      sheetClose = onClose || null;
      const mine = ++sheetSeq;   // a close before the next frame must not be undone by it
      requestAnimationFrame(() => { if (mine === sheetSeq) ov.classList.add('open'); });
      if (tg && tg.BackButton) tg.BackButton.show();
      const after = JK._after.splice(0); after.forEach(fn => fn(ov.firstChild));
      return ov.firstChild;
    },
    update(html) { const ov = document.getElementById('jk-ov'); if (ov) { ov.firstChild.innerHTML = html; JK.decorate(ov.firstChild); const after = JK._after.splice(0); after.forEach(fn => fn(ov.firstChild)); } },
    /** `{leaving: true}`: the page behind is being left, so a hook flagged `.redraw` (repaint that page) is skipped. */
    close(opts) {
      const ov = document.getElementById('jk-ov'); if (!ov) return;
      sheetSeq++; ov.classList.remove('open');
      const cb = sheetClose; sheetClose = null; if (cb && !(opts && opts.leaving && cb.redraw)) cb();
      if (tg && tg.BackButton && !canBack()) tg.BackButton.hide();
    },
    isOpen() { const ov = document.getElementById('jk-ov'); return !!(ov && ov.classList.contains('open')); },
  };
  JK.on('sheet-close', () => JK.sheet.close());

  /**
   * Telegram blocks window.confirm in the webview: the native dialog when there is one, otherwise a small
   * in-app sheet with two buttons. Resolves true on the confirm button, false on anything else.
   */
  let pendingConfirm = null;
  JK.confirm = (text) => new Promise(res => {
    if (tg && tg.showConfirm) { try { tg.showConfirm(text, ok => res(!!ok)); return; } catch (e) { /* fall through to the sheet */ } }
    if (pendingConfirm) pendingConfirm.res(false);
    const ov = document.getElementById('jk-ov');
    const prev = JK.sheet.isOpen() && ov ? { html: ov.firstChild.innerHTML, onClose: sheetClose } : null;
    pendingConfirm = { res, prev };
    JK.sheet.open(C.SheetHeader({ Title: 'مطمئنی؟', Subtitle: text, _cls: '' }) + JK.btn('تأیید', { act: 'confirm-yes' }) + JK.btn('انصراف', { act: 'confirm-no' }, { type: 'Secondary' }), () => {
      // Dismissed by the backdrop or the back button: that is a «no», and the sheet it covered goes with it.
      const p = pendingConfirm; if (!p) return; pendingConfirm = null; p.res(false);
      if (p.prev && p.prev.onClose) p.prev.onClose();
    });
  });
  function answerConfirm(ok) {
    const p = pendingConfirm; if (!p) return; pendingConfirm = null;
    if (p.prev) { sheetClose = p.prev.onClose; JK.sheet.update(p.prev.html); } else { sheetClose = null; JK.sheet.close(); }
    p.res(ok);
  }
  JK.on('confirm-yes', () => answerConfirm(true));
  JK.on('confirm-no', () => answerConfirm(false));

  /* ── shared screen parts ────────────────────────────────────────── */
  const ui = JK.ui = {};
  /** The header every screen opens with: brand mark (Home), a back button (Back) or nothing (Plain). */
  ui.header = (title, subtitle, type) => {
    type = type || 'Back';
    const me = JK.me || {};
    // The wallet chip opens the wallet and the back tile goes back — wired by layer name (HOOKS).
    return C.AppHeader({ Type: type, Title: title, Subtitle: subtitle || '', Balance: fmt.big(me.wallet || 0) + ' تومان', _cls: '' });
  };
  /** The tab bar: five roots (home, services, wallet, support, account), the unread badge on support or account. */
  ui.tabs = (active) => {
    const me = JK.me || {};
    const unread = +me.unread || 0;
    const props = { Unread: unread > 0, Count: fmt.id(unread > 9 ? '9+' : unread), _cls: '', _attrs: 'role="navigation" aria-label="ناوبری اصلی"' };
    return C.TabBar(Object.assign({ Shop: 'Standard', Active: active }, props)).replace('data-l="Tab/' + active + '"', 'data-l="Tab/' + active + '" data-lit');
  };
  ui.page = (top, body, bottom, opts) => {
    const sky = opts && opts.sky && ui.sky ? opts.sky : null;
    if (sky) { const [hero, rest] = ui.lead(body); top = ui.sky(sky, top, hero, rest); body = rest; }
    return '<div class="jk-page' + (sky ? ' has-sky' : '') + '">' + '<div class="jk-top">' + top + '<div class="jk-body' + (opts && opts.gap ? ' jk-gap-' + opts.gap : '') + '">' + body + '</div></div>' + (bottom || '') + '</div>';
  };
  /** The sticky actions under a page: the custom CTA bar. */
  ui.actions = (...buttons) => '<div class="jk-actions">' + C.Divider({ _cls: '' }) + '<div class="jk-actions-in">' + buttons.join('') + '</div></div>';
  /** An illustration at a pixel size the design frame gives it (the component sizes are fixed). */
  ui.art = (name, size, extra) => '<img class="jk-art" src="' + JK.art + name + '.svg" width="' + size + '" height="' + size + '" alt=""' + (extra ? ' ' + extra : '') + '>';
  /** An icon outside a component: sm 18, md 22 (default), lg 28. */
  ui.icon = (name, size) => JK.icon(name, 'jk-ic-' + (size || 'md'));
  ui.skel = (h, r, extra) => '<div class="jk-skel' + (r ? ' r-' + r : '') + '" style="height:' + h + 'px' + (extra || '') + '"></div>';
  /** The ring of a service: a fraction of what is left, drawn the way the component's slot expects. */
  ui.ring = (fraction, color) => {
    const r = 37, c = 2 * Math.PI * r, f = Math.max(0, Math.min(1, +fraction || 0));
    return '<svg class="jk-ring" viewBox="0 0 84 84" aria-hidden="true"><circle class="bg" cx="42" cy="42" r="' + r + '"/>' +
      (f > 0 ? '<circle class="fg" cx="42" cy="42" r="' + r + '" stroke-dasharray="' + c.toFixed(2) + '" stroke-dashoffset="' + (c * (1 - f)).toFixed(2) + '" transform="rotate(-90 42 42)"' + (color ? ' style="stroke:' + color + '"' : '') + '/>' : '') + '</svg>';
  };

  /* Controls inside generated components, found by their design layer name (data-l). */
  const TABS = { 'Tab/Home': 'home', 'Tab/Services': 'services', 'Tab/Wallet': 'wallet', 'Tab/Support': 'support', 'Tab/Account': 'account' };
  const HOOKS = [
    ['.c-TabBar [data-l^="Tab/"]', el => { const r = TABS[el.getAttribute('data-l')]; const cur = JK.current(); if (r && (!cur || cur.name !== r)) JK.root(r); }, el => el.querySelector('span') ? el.querySelector('span').textContent : ''],
    ['.c-AppHeader [data-l="WalletChip"]', () => JK.go('wallet'), () => 'کیف پول'],
    ['.c-AppHeader [data-l="IconBox"]', () => JK.back(), () => 'بازگشت'],
    ['.c-SheetHeader [data-l="Close"]', () => JK.sheet.close(), () => 'بستن'],
  ];
  document.addEventListener('click', (ev) => {
    if (!ev.target.closest) return;
    for (const [sel, fn] of HOOKS) {
      const el = ev.target.closest(sel);
      if (el) { ev.preventDefault(); JK.haptic('tap'); fn(el); return; }
    }
  });
  /** Give those layers a role and a name, so a screen reader and the keyboard reach them. */
  JK.decorate = (root) => {
    HOOKS.forEach(([sel, , label]) => root.querySelectorAll(sel).forEach(el => {
      el.setAttribute('role', 'button'); el.setAttribute('tabindex', '0');
      const l = label(el); if (l) el.setAttribute('aria-label', l);
    }));
    if (JK.wc && JK.wc.fitAll) JK.wc.fitAll(root);
    // The active tab announces itself (not by its tint alone): the tab whose root the current route belongs to.
    const cur = JK.current();
    const rootName = cur && routes[cur.name] && routes[cur.name].root ? cur.name : (stack.find(e => routes[e.name] && routes[e.name].root) || {}).name;
    root.querySelectorAll('.c-TabBar [data-l^="Tab/"]').forEach(el => { if (TABS[el.getAttribute('data-l')] === rootName) el.setAttribute('aria-current', 'page'); });
  };

  /* ── boot ───────────────────────────────────────────────────────── */
  JK.screens = JK.screens || {};
  JK.boot = function (start) {
    JK.applyTheme();
    if (tg) {
      try { tg.ready(); tg.expand(); tg.disableVerticalSwipes && tg.disableVerticalSwipes(); } catch (e) { /* older clients */ }
      // The theme is CSS alone (data-theme): redrawing the page here would throw away whatever is being typed.
      tg.onEvent && tg.onEvent('themeChanged', () => JK.applyTheme());
      tg.BackButton && tg.BackButton.onClick(() => JK.back());
    }
    if (!JK.initData() && !window.JK_FIXTURE) { JK.root('outside'); return; }
    let first = start || CFG.start || 'home', params = CFG.startParams || {};
    if (!start && !CFG.start) {
      // Telegram's start parameter (t.me/bot/app?startapp=…): a raffle; anything else is Home.
      const sp = String((tg && tg.initDataUnsafe && tg.initDataUnsafe.start_param) || '');
      let m;
      if ((m = /^raffle_(\d+)$/.exec(sp))) { first = 'raffle'; params = { id: +m[1] }; }
    }
    JK.entry = { name: first, params };   // a retry after a failed start still goes where the link pointed
    JK.root('loading');
    JK.loadMe().then(() => JK.root(first, params), e => {
      // A shop that keeps the web app from its customers answers `me` with 404; the admin's own
      // entrances (the menu editor, the ticket queue) run on their own, their endpoints check the admin.
      if (e && e.status === 404 && (CFG.start === 'menu' || CFG.start === 'admin-tickets')) { JK.me = null; JK.root(first, params); return; }
      if (!JK.current() || JK.current().name === 'loading') JK.root('offline', { error: e });
    });
  };
})();
