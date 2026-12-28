/* Flow «home» (design row home: home-00 … home-04) — the service pass, the four shortcuts, the invite
 * banner and the first-visit page.
 *
 * Data: `me` (MiniAppController::me) — services[] in servicePage() shape, wallet, referral,
 * unread. */
(function () {
  'use strict';
  const JK = window.JK, C = JK.C, ui = JK.ui, fmt = JK.fmt;

  /* ── a service, read the way every screen reads it ─────────────── */
  const svc = JK.svc = {};
  /** Whole days until the end date, or null when there is none. */
  svc.days = (s) => {
    // The server's own count first (TransferRules::timeLeft — «۱۸ روز», «۵ ساعت»): the client's clock
    // and time zone are not the shop's.
    if (s.left && /روز/.test(s.left)) { const n = fmt.num(s.left); if (n || n === 0) return n; }
    if (s.left && /ساعت|کمتر/.test(s.left)) return 0;
    if (!s.expires) return null; const t = Date.parse(s.expires + 'T23:59:59'); return isNaN(t) ? null : Math.max(0, Math.ceil((t - Date.now()) / 86400000)); };
  /** The pass state the design draws: Active · Expiring (≤ 3 days or ≤ 10% volume) · Expired · Held. */
  svc.state = (s) => {
    if (s.held) return 'Held';
    if (svc.paused(s)) return 'Paused';
    const d = svc.days(s);
    const gone = ['expired', 'limited', 'disabled'].includes(s.status) || s.vanished || (d !== null && d <= 0 && !s.left);
    if (gone) return 'Expired';
    const leftGb = s.limitGb ? Math.max(0, s.limitGb - (s.usedGb || 0)) : null;
    if ((d !== null && d <= 3) || (leftGb !== null && s.limitGb && leftGb / s.limitGb <= 0.1)) return 'Expiring';
    return 'Active';
  };
  /** Stopped — by the customer («توقف موقت») or the shop — with its time still on the clock: not a service that ran out. */
  svc.paused = (s) => s.status === 'disabled' && !s.vanished && (!!s.left || !s.expires);
  svc.leftGb = (s) => s.limitGb ? Math.max(0, s.limitGb - (s.usedGb || 0)) : null;
  svc.pill = { Active: 'فعال', Expiring: 'رو به پایان', Expired: 'منقضی', Held: 'آماده', Paused: 'متوقف' };
  /** «دو کاربر · آخرین اتصال امروز» */
  svc.meta = (s) => {
    const parts = [];
    if (s.devices) parts.push(fmt.users(s.devices));
    if (s.vanished) parts.push('روی سرور پیدا نمی‌شود');
    else if (s.lastConnect) parts.push('آخرین اتصال ' + svc.when(s.lastConnect, s.lastConnectJ));
    else parts.push(s.held ? 'هنوز وصل نشده‌ای' : 'هنوز وصل نشده');
    return parts.join(fmt.sep);
  };
  svc.when = (iso, label) => {
    const t = Date.parse(iso); if (isNaN(t)) return label || '';
    const day = (x) => new Date(x).toDateString();
    if (day(t) === day(Date.now())) return 'امروز';
    if (day(t) === day(Date.now() - 86400000)) return 'دیروز';
    return label || '';
  };
  /** «۳۸ گیگ · ۱۸ روز مانده» — the one line a list row has room for. */
  svc.line = (s) => {
    const st = svc.state(s);
    if (st === 'Expired') return 'اعتبار تمام شده';
    const vol = s.fairUse ? 'نامحدود' : svc.leftGb(s) !== null ? fmt.gb(svc.leftGb(s)) : '';
    const time = s.held ? 'شروع با اولین اتصال' : st === 'Paused' ? 'متوقف' : s.left ? fmt.id(s.left) + ' مانده' : '';
    return [vol, time].filter(Boolean).join(fmt.sep);
  };
  /** ServicePass: home-00 (Active), home-01 (Expiring), home-02 (Expired), Held. */
  svc.pass = (s, opts) => {
    const st = svc.state(s);
    const d = svc.days(s);
    const leftGb = svc.leftGb(s);
    let vol, vl;
    if (st === 'Expired') { vol = ''; vl = s.vanished ? 'پشتیبانی می‌تواند بررسی کند' : s.status === 'limited' ? 'حجم این سرویس تمام شده' : 'اعتبار این سرویس تمام شده'; }
    else if (s.fairUse) { vol = 'نامحدود'; vl = 'مصرف منصفانه'; }
    else if (leftGb === null) { vol = fmt.gb(s.usedGb || 0); vl = 'مصرف‌شده'; }
    else if (st === 'Held') { vol = fmt.gb(s.limitGb); vl = 'با اولین اتصال شروع می‌شود'; }
    else { vol = fmt.gb(leftGb); vl = 'از ' + fmt.gb(s.limitGb) + ' باقی‌مانده'; }
    // Under a day the tile counts hours, never «۰ روز» with time still on the clock (ShortPlanEdges).
    let big = d === null ? '∞' : fmt.n(d), small = 'روز مانده';
    if (st === 'Held') { big = s.holdDays ? fmt.n(s.holdDays) : big; }
    else if (st !== 'Expired' && s.left && !/روز/.test(s.left)) { big = fmt.id(String(s.left).replace(/[^\d۰-۹]/g, '') || '۰'); small = /کمتر/.test(s.left) ? 'کمتر از یک ساعت' : 'ساعت مانده'; }
    const fraction = s.fairUse ? 1 : leftGb === null ? 1 : s.limitGb ? leftGb / s.limitGb : 0;
    const labels = { Active: ['اتصال', 'تمدید'], Expiring: ['تمدید اشتراک', 'اتصال'], Expired: ['تمدید اشتراک', null], Held: ['اتصال', null], Paused: ['مدیریت در ربات', 'تمدید'] }[st];
    // «۳۸ گیگ»: the figure large, its unit beside it. A service that is over has no figure to show, only the fact.
    const cut = st === 'Expired' ? [s.vanished ? 'پیدا نشد' : 'تمام شد', ''] : / /.test(vol) ? [vol.slice(0, vol.lastIndexOf(' ')), vol.slice(vol.lastIndexOf(' ') + 1)] : [vol, ''];
    const clock = st === 'Expired' ? '' : big === '∞' ? 'بدون تاریخ پایان' : small === 'کمتر از یک ساعت' ? small + ' مانده' : big + ' ' + small;
    const button = (layer, label, icon) => '<div class="b" data-l="Button/' + layer + '" role="button" tabindex="0">' + (icon ? ui.icon(icon, 'sm') : '') + '<span>' + JK.esc(label) + '</span></div>';
    const icon = /تمدید/.test(labels[0]) ? 'refresh' : /ربات/.test(labels[0]) ? 'send' : 'bolt';
    return '<div class="c-ServicePass jk-pass" data-state="' + st + '" data-service="' + s.id + '">' +
      '<div class="hd"><div class="jk-col jk-grow"><h2>' + JK.esc(s.label) + '</h2><span class="s">' + JK.esc(svc.meta(s)) + '</span></div><span class="pill"><i></i>' + svc.pill[st] + '</span></div>' +
      '<div class="mid"><div class="fig"><b' + (cut[1] ? '' : ' class="w"') + '>' + JK.esc(cut[0]) + '</b>' + (cut[1] ? '<span>' + JK.esc(cut[1]) + '</span>' : '') + '</div><span class="of">' + JK.esc(vl) + '</span>' +
      (st === 'Expired' ? '' : '<div class="vol" role="img" aria-label="' + JK.esc(vol + ' ' + vl) + '"><i style="width:' + Math.max(3, Math.min(100, fraction * 100)).toFixed(1) + '%"></i></div>') +
      (clock ? '<span class="time">' + ui.icon('clock', 'sm') + JK.esc(clock) + '</span>' : '') + '</div>' +
      '<div class="jk-dock">' + button('OnBrand', labels[0], icon) + (labels[1] ? button('OnBrandSoft', labels[1]) : '') +
      (opts && opts.more === false ? '' : '<div class="b more" data-l="More" role="button" tabindex="0" aria-label="مدیریت سرویس">' + ui.icon('settings') + '</div>') + '</div></div>';
  };
  /** The sky over a pass, by its state. */
  svc.sky = (s) => ({ Active: { tone: 'day', art: 'welcome' }, Expiring: { tone: 'dusk', art: 'waiting' }, Expired: { tone: 'night', art: 'sleep' }, Held: { tone: 'dawn', art: 'trial' }, Paused: { tone: 'mist', art: 'sleep' } }[svc.state(s)]);
  /** A row in «سرویس‌های دیگر» and the services list. */
  svc.row = (s) => {
    const st = svc.state(s);
    return C.ServiceRow({ State: st === 'Held' ? 'Active' : st === 'Paused' ? 'Expiring' : st, Name: s.label, s: svc.line(s), _attrs: JK.go_('service', { id: s.id }), _cls: '' });
  };
  /** The service the home page leads with: the newest one still running (the list is newest first). */
  svc.primary = (list) => list.find(s => !['Expired', 'Paused'].includes(svc.state(s))) || list.find(s => svc.state(s) !== 'Expired') || list[0];

  document.addEventListener('keydown', (ev) => { if ((ev.key === 'Enter' || ev.key === ' ') && ev.target.matches && ev.target.matches('.c-ServicePass [data-l]')) { ev.preventDefault(); ev.target.click(); } });
  /* The pass's own buttons, found by layer name. */
  document.addEventListener('click', (ev) => {
    const btn = ev.target.closest && ev.target.closest('.c-ServicePass [data-l="Button/OnBrand"], .c-ServicePass [data-l="Button/OnBrandSoft"], .c-ServicePass [data-l="More"]');
    if (!btn) return;
    ev.preventDefault(); JK.haptic('tap');
    const id = +btn.closest('.c-ServicePass').getAttribute('data-service');
    if (btn.getAttribute('data-l') === 'More') return JK.go('service', { id });
    const label = btn.textContent.trim();
    if (/ربات/.test(label)) return JK.openBot();
    JK.go(/تمدید/.test(label) ? 'renew' : 'connect', { id });
  });

  /* ── Home ───────────────────────────────────────────────────────── */
  // «📝 متن‌های ربات و مینی‌اپ» → «سلام صفحه اصلی»: the shop's own wording, {name} the first name.
  const greet = (me) => (((JK.cfg && JK.cfg.texts && JK.cfg.texts.greeting) || 'سلام {name} 👋')
    .split('{name}').join(String(me.name || '').trim().split(/\s+/)[0] || 'دوست'));
  const circles = (me) => {
    const kinds = [['Buy', 'buy'], ['Wallet', 'topup'], ['Invite', 'invite'], ['Support', 'support']];
    return '<div class="jk-card jk-quick">' + kinds.map(([k, r]) => C.ActionCircle({ Kind: k, _attrs: JK.go_(r), _cls: '' })).join('') + '</div>';
  };
  const invite = (me) => me.referral && me.referral.link
    ? C.InviteBanner({ Art: 'friends', Title: 'دوستت رو دعوت کن', Body: 'هر دعوت موفق، ' + fmt.text(me.referral.reward) + ' پاداش', _attrs: JK.go_('invite'), _cls: '' }) : '';

  JK.route('home', () => JK.loadMe().then(render, () => JK.me ? render(JK.me) : Promise.reject({ error: 'اتصال برقرار نشد.' })), { root: true, loading: () => JK.routes.loading.render() });

  function render(me) {
    const list = me.services || [];
    const top = ui.header(greet(me), me.brand, 'Home');
    if (!list.length) return first(me, top);
    const lead = svc.primary(list);
    const st = svc.state(lead);
    const others = list.filter(s => s !== lead).slice(0, 3);
    // One pass, and the rest in «سرویس‌های دیگر»: the pager drawn here before moved nothing, so its dots were a promise the page broke.
    let body = svc.pass(lead);
    if (st === 'Expiring') body += C.Note({ Tone: 'Cream', Title: svc.days(lead) === null || svc.days(lead) > 3 ? 'حجم سرویس رو به پایان است' : svc.days(lead) > 0 ? fmt.n(svc.days(lead)) + ' روز تا پایان اعتبار' : 'کمتر از یک روز تا پایان اعتبار', Body: 'اگر الان تمدید کنی، روزها و حجم مانده از بین نمی‌رود و به دوره‌ی بعد اضافه می‌شود.', _cls: '' });
    if (st === 'Held') body += C.Note({ Tone: 'Mint', Title: 'زمان از اولین اتصال حساب می‌شود', Body: 'تا وصل نشوی، روزی از اعتبار کم نمی‌شود.', _cls: '' });
    if (lead.nextPlan) body += C.Note({ Tone: 'Lavender', Title: 'تمدید رزرو شده', Body: lead.nextPlan.text, _cls: '' });
    body += circles(me);
    body += invite(me);
    if (others.length) {
      body += C.SectionHeader({ Title: 'سرویس‌های دیگر', Side: me.servicesTotal > 1 ? 'همه' : '', _attrs: JK.go_('services', null, ''), _cls: '' });
      body += '<div class="jk-card jk-g12">' + others.map(svc.row).join(C.Divider({ _cls: '' })) + '</div>';
    }
    return ui.page(top, body, ui.tabs('Home'), { gap: 14, sky: svc.sky(lead) });
  }

  /**
   * home-03 «اولین بار»: no service yet — what the shop gives, and the ways in. It keeps the tab bar and the
   * shortcuts every other Home has: a newcomer who came to the store found only
   * «اولین سرویست را بگیر» and no menu at all.
   */
  function first(me, top) {
    const benefit = (icon, tone, title, text) => '<div class="jk-row jk-g12">' + C.IconBox({ Tone: tone, Size: 'sm', Icon: icon }) +
      '<div class="jk-col jk-grow"><span class="jk-label">' + JK.esc(title) + '</span><span class="jk-muted">' + JK.esc(text) + '</span></div></div>';
    // The welcome stands in the sky.
    const body = C.OnboardingHero({ _cls: '' }) + circles(me) +
      '<div class="jk-card jk-g12">' +
        benefit('server', 'Lavender', 'موقعیت دلخواه', 'سرورهای فروشگاه را خودت انتخاب می‌کنی') +
        benefit('wallet', 'Lavender', 'پرداخت از کیف پول', 'شارژ با درگاه یا کارت‌به‌کارت') +
        benefit('support', 'Lavender', 'پشتیبانی کنارت', 'پاسخ در همین مینی‌اپ') +
      '</div>' + (me.trialOn ? C.Note({ Tone: 'Mint', Title: 'تست رایگان داری', Body: 'قبل از خرید، سرویس را رایگان امتحان کن.', _attrs: JK.go_('trial'), _cls: '' }) : '') +
      '<div class="jk-split">' + JK.btn('انتخاب پلن', { go: 'buy' }) + JK.btn('شارژ کیف پول', { go: 'topup' }, { type: 'Secondary' }) + '</div>' +
      invite(me);
    return ui.page(top, body, ui.tabs('Home'), { gap: 14, sky: { tone: 'day', art: 'welcome' } });
  }
})();
