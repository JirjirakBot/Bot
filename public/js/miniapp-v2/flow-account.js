/* Flow «account» (design row account: account-00 … account-18) — «حساب من», the connection apps and the admin's
 * main-menu editor.
 *
 * Routes: account (tab root) · apps · menu (admin only; `?tab=menu` boots straight to it) · menu-panels (a reseller
 *         bot's admin only: the order and colour of the servers its customers pick from)
 * Data:   me (name, phone, joined, ordersCount, referral, apps, support, isAdmin, canEditPanels, unread, services)
 *         menu → {rows, styles, hidden, labels, offered[, defaults]} · menuSave {rows, styles, hidden}
 *         menuPanels → {panels:[{id, name, style}], styleLabels} · menuPanelsSave {order:[id], styles:{id: style}}
 *
 * The menu's rule (owner, 2026-11-19): a row holds ONE or TWO buttons, never three. Every operation below is
 * written so it cannot produce a third, and the server refuses one anyway (422 row_too_long).
 *
 * Inline styles are only the design frames the shared stylesheet has no name for, each marked «design frame». */
(function () {
  'use strict';
  const JK = window.JK, C = JK.C, ui = JK.ui, fmt = JK.fmt;
  const esc = (s) => JK.esc(s);

  /* ═══ the account page (account-00, 07, 08) ═══════════════════════════════════════════════ */
  const MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
  const latin = (s) => String(s || '').replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d));
  /** «۱۴۰۴/۰۷/۱۲» → «مهر ۱۴۰۴», or «امروز» when it is today (Intl knows the Persian calendar). */
  const joinedText = (joined) => {
    const m = latin(joined).match(/(\d{4})\/(\d{1,2})\/(\d{1,2})/); if (!m) return '';
    try {
      const now = new Intl.DateTimeFormat('en-u-ca-persian-nu-latn', { year: 'numeric', month: 'numeric', day: 'numeric' }).formatToParts(new Date());
      const g = (t) => +now.find(x => x.type === t).value;
      if (g('year') === +m[1] && g('month') === +m[2] && g('day') === +m[3]) return 'امروز';
    } catch (e) { /* no Persian calendar: show the date */ }
    return MONTHS[+m[2] - 1] + ' ' + fmt.id(m[1]);
  };
  /** «09123456789» → «۰۹۱۲ ۳۴۵ ۶۷۸۹»; anything else as the server wrote it. */
  const phoneText = (p) => {
    const d = latin(p).replace(/\D/g, '').replace(/^0098|^98/, '0');
    return /^09\d{9}$/.test(d) ? fmt.id(d.slice(0, 4) + ' ' + d.slice(4, 7) + ' ' + d.slice(7)) : fmt.text(p);
  };
  const myId = (me) => me.uid || (JK.tg && JK.tg.initDataUnsafe && JK.tg.initDataUnsafe.user && JK.tg.initDataUnsafe.user.id) || '';
  const contactLink = (raw) => {
    raw = String(raw || '').trim(); if (!raw) return null;
    if (/^(https?:\/\/)?(t\.me|telegram\.me)\//i.test(raw)) return /^http/i.test(raw) ? raw : 'https://' + raw.replace(/^\/+/, '');
    const u = raw.replace(/^@/, ''); return /^[A-Za-z][A-Za-z0-9_]{4,31}$/.test(u) ? 'https://t.me/' + u : null;
  };

  /**
   * Is a part of the shop on? `me.features` (MiniAppController::featureFlags): lottery, raffle, reseller.
   * An older payload without the flag shows the part; one that is off says so on its own page.
   */
  const inFeatures = (me, key) => { const f = me.features || {}; return key in f ? !!f[key] : me[key + 'On'] !== false; };
  const section = (title, rows) => { rows = rows.filter(Boolean); return rows.length ? '<div class="jk-group"><h2>' + esc(title) + '</h2><div class="jk-list">' + rows.join(C.Divider({ _cls: '' })) + '</div></div>' : ''; };
  const navRow = (icon, tone, title, subtitle, route) => C.ListItem({ Icon: icon, Tone: tone, Title: title, Subtitle: subtitle || '', 'Show subtitle': !!subtitle, _attrs: JK.go_(route), _cls: '' });
  /** The ways to earn or win, as tiles: each has its own picture, so they no longer read as five more settings. */
  function rewardTiles(me) {
    const tile = (on, art, tone, title, sub, route) => on ? '<div class="jk-perk jk-tone-' + tone + '" role="button" tabindex="0" ' + JK.go_(route) + '>' + ui.art(art, 56) +
      '<span class="t">' + esc(title) + '</span><span class="s">' + esc(sub) + '</span></div>' : '';
    const tiles = [
      tile(!!me.referral, 'friends', 'lavender', 'باشگاه دعوت', 'دعوت کن، پاداش بگیر', 'invite'),
      tile(inFeatures(me, 'lottery'), 'wheel', 'cream', 'گردونه شانس', 'یک چرخ، یک جایزه', 'wheel'),
      tile(inFeatures(me, 'raffle'), 'raffle', 'peach', 'قرعه‌کشی', 'قرعه‌کشی‌های فعال', 'raffle'),
      tile(inFeatures(me, 'reseller'), 'partner', 'sky', 'نمایندگی', 'خرید با قیمت همکار', 'reseller'),
    ].filter(Boolean);
    return '<div class="jk-group"><h2>پاداش و همکاری</h2><div class="jk-perks">' + tiles.join('') + '</div></div>';
  }

  function accountPage(me) {
    const list = me.services || [];
    const active = me.servicesActive != null ? +me.servicesActive : list.filter(s => JK.svc && JK.svc.state(s) !== 'Expired').length;
    const orders = +me.ordersCount || 0, invited = me.referral ? +me.referral.count || 0 : 0;
    const noPhone = !String(me.phone || '').trim();
    const joined = joinedText(me.joined);
    const name = String(me.name || '').trim();
    const nameless = !name || name === 'کاربر';
    const card = '<div class="jk-card jk-g10 jk-raised"><div class="jk-row jk-g12">' + C.Avatar({ Initial: nameless ? '؟' : name.charAt(0) }) +
      '<div class="jk-col jk-grow"><span class="jk-title">' + esc(name || 'کاربر') + '</span><span class="jk-muted">' +
      [joined ? esc('عضو از ' + joined) : '', noPhone ? 'شماره ثبت نشده' : '<span class="jk-ltr">' + esc(phoneText(me.phone)) + '</span>'].filter(Boolean).join(fmt.sep) + '</span></div></div></div>';
    // Three equal tiles (design 110px each on a 390 frame) that share the width on a narrower phone.
    const stats = '<div class="jk-split" style="gap:10px">' + C.Stat({ Value: fmt.n(active), Label: 'سرویس فعال', _attrs: JK.go_('services'), _cls: '' }) +
      C.Stat({ Value: fmt.n(orders), Label: 'سفارش', _attrs: JK.go_('orders'), _cls: '' }) +
      C.Stat({ Value: fmt.n(invited), Label: 'دعوت موفق', _attrs: JK.go_('invite'), _cls: '' }) + '</div>';
    const link = me.referral && me.referral.link;
    const inviteCard = link ? C.InviteCard({ Art: 'friends',
      Body: invited > 0 ? 'هر دعوت موفق ' + fmt.text(me.referral.reward) + ' پاداش؛ تا حالا ' + fmt.n(invited) + ' دعوت موفق' : 'لینکت را بفرست و با هر دعوت موفق پاداش بگیر.',
      Label: 'ارسال لینک دعوت', Label2: 'کپی لینک', _cls: '' }) : '';
    const sup = (me.support || '').trim();
    const idRow = myId(me) ? C.ListItem({ Icon: 'hash', Trailing: 'Value', Value: fmt.id(myId(me)), Title: 'شناسه‌ی عددی من', Subtitle: '', 'Show subtitle': false, _attrs: JK.act_('ac-copy-id', { id: myId(me) }), _cls: '' }) : '';
    JK.after(decorateInvite);
    const body = card + stats + inviteCard +
      section('خرید و پرداخت', [
        // One door for both: the history page carries the date-range report as a button under its list.
        navRow('orders', 'Lavender', 'سوابق و گزارش خرید', 'سفارش‌های قبلی و جمع پرداخت‌ها در یک بازه', 'orders'),
      ]) + rewardTiles(me) +
      section('کمک و اتصال', [
        sup ? C.ListItem({ Icon: 'send', Tone: 'Mint', Title: 'پیام مستقیم به پشتیبانی', Subtitle: '', 'Show subtitle': false, _attrs: JK.act_('ac-contact'), _cls: '' }) : '',
        navRow('download', 'Mint', 'برنامه‌های اتصال', 'نصب و راهنما', 'apps'),
        navRow('book', 'Mint', 'راهنما و آموزش', 'پرسش‌های پرتکرار و آموزش اتصال', 'help'),
        idRow,
      ]) +
      section('مدیریت فروشگاه', [
        // «امروز» — the admin's desk (sales today, what waits for a decision). Every staff endpoint re-checks the
        // admin on the server; the row only decides whether to draw the door.
        me.isAdmin ? navRow('bolt', 'Lavender', 'امروز', 'فروش امروز و کارهای منتظر تو؛ فقط مدیر', 'admin') : '',
        me.canManageTickets ? navRow('message', 'Cream', 'مدیریت تیکت‌ها', 'صف پشتیبانی فروشگاه', 'admin-tickets') : '',
        me.isAdmin && me.canEditMenu !== false ? navRow('sort', 'Cream', 'چیدمان منوی مشتری', 'فقط مدیر فروشگاه', 'menu') : '',
        me.canEditPanels ? navRow('server', 'Cream', 'ترتیب و رنگ سرورها', 'فقط مدیر ربات نمایندگی', 'menu-panels') : '',
      ]);
    return ui.page(ui.header('حساب من', me.brand, 'Home'), body, ui.tabs('Account'), { sky: { tone: 'day', cls: 'is-person' } });
  }
  const accountSkeleton = () => ui.page(ui.header('حساب من', (JK.me && JK.me.brand) || '', 'Home'), ui.skel(64, 'xl') + ui.skel(76, 'xl') + ui.skel(176, 'xl') + ui.skel(197), ui.tabs('Account'), { sky: { tone: 'day', cls: 'is-person' } });
  JK.route('account', () => JK.loadMe().then(accountPage, () => JK.me ? accountPage(JK.me) : Promise.reject({ error: 'اتصال برقرار نشد.' })), { root: true, loading: accountSkeleton });

  /** The invite card's own two buttons, found by layer order: send, then copy. */
  document.addEventListener('click', (ev) => {
    const b = ev.target.closest && ev.target.closest('.c-InviteCard [data-l="Button"]'); if (!b) return;
    const link = JK.me && JK.me.referral && JK.me.referral.link; if (!link) return;
    ev.preventDefault(); JK.haptic('tap');
    const first = b.parentElement.firstElementChild === b;
    if (first) JK.openLink('https://t.me/share/url?url=' + encodeURIComponent(link)); else JK.copy(link, 'لینک کپی شد');
  });
  const decorateInvite = (root) => { (root || document).querySelectorAll('.c-InviteCard [data-l="Button"]').forEach((b, i) => { b.setAttribute('role', 'button'); b.setAttribute('tabindex', '0'); b.setAttribute('aria-label', i === 0 ? 'ارسال لینک دعوت' : 'کپی لینک'); }); };
  JK.on('ac-copy-id', (el) => JK.copy(el.getAttribute('data-id'), 'شناسه کپی شد'));
  JK.on('ac-contact', () => { const raw = (JK.me && JK.me.support) || ''; const l = contactLink(raw); if (l) JK.openLink(l); else JK.copy(raw, 'شناسه‌ی پشتیبانی کپی شد'); });

  /* ═══ the connection apps (account-01, 09) ═════════════════════════════════════════════════ */
  const hostOf = (u) => { try { return new URL(u).hostname.replace(/^www\./, ''); } catch (e) { return ''; } };
  const PLATFORM = [[/play\.google\.com/, 'اندروید', 'android'], [/apps\.apple\.com|itunes\.apple\.com/, 'iOS و macOS', 'ios']];
  const platformOf = (app) => { if (app.platformLabel) return { label: app.platformLabel, key: app.platform || '' }; const h = String(app.url || ''); const p = PLATFORM.find(x => x[0].test(h)); return p ? { label: p[1], key: p[2] } : { label: hostOf(app.url), key: '' }; };
  const device = () => JK.cfg.device || (/android/i.test(navigator.userAgent) ? 'android' : /iphone|ipad|ipod|macintosh/i.test(navigator.userAgent) && navigator.maxTouchPoints > 1 ? 'ios' : '');
  JK.route('apps', () => {
    const me = JK.me || {}; const apps = (me.apps || []).filter(a => a && a.url);
    const header = ui.header('برنامه‌های اتصال', 'نصب روی دستگاهت', 'Back');
    if (!apps.length) {
      return ui.page(header, C.StateCard({ Tone: 'Surface', Art: 'empty', Title: 'برنامه‌ای معرفی نشده', Body: 'فروشگاه هنوز برنامه‌ای برای دانلود معرفی نکرده؛ از پشتیبانی بپرس.', _cls: '' }),
        ui.actions(JK.btn('پرسیدن از پشتیبانی', { go: 'support' })));
    }
    const row = (a, tone) => C.ListItem({ Tone: tone || 'Lavender', Icon: 'download', Title: a.name, Subtitle: platformOf(a).label, _attrs: JK.act_('ac-app', { url: a.url }), _cls: '' });
    const mine = apps.filter(a => device() && platformOf(a).key === device());
    const rest = apps.filter(a => !mine.includes(a));
    let body = C.Hero({ Tone: 'Mint', Title: 'اتصال، فقط چند قدم', Body: 'برنامه را نصب کن؛ لینک اشتراک با یک لمس اضافه می‌شود.', Art: 'connect', _cls: '' });
    if (mine.length) body += '<span class="jk-label">پیشنهاد برای این دستگاه</span><div class="jk-list">' + mine.map(a => row(a, 'Mint')).join(C.Divider({ _cls: '' })) + '</div>';
    if (rest.length) body += (mine.length ? '<span class="jk-label">بقیه‌ی برنامه‌ها</span>' : '') + '<div class="jk-list">' + rest.map(a => row(a)).join(C.Divider({ _cls: '' })) + '</div>';
    return ui.page(header, body, '', { sky: { tone: 'help', art: 'connect' } });
  });
  JK.on('ac-app', (el) => JK.openLink(el.getAttribute('data-url')));

  /* ═══ the menu editor ══════════════════════════════════════════════════════════════════════ */
  const MAX_PER_ROW = 2;
  const STYLE_OF = { primary: 'Primary', success: 'Success', danger: 'Danger' };
  const SWATCHES = [['default', 'Default'], ['primary', 'Blue'], ['success', 'Green'], ['danger', 'Red']];
  let M = null;

  /* Pure layout operations: each returns the new rows, or null when the move is not possible. */
  const ops = {
    find(rows, id) { for (let r = 0; r < rows.length; r++) { const c = rows[r].indexOf(id); if (c >= 0) return [r, c]; } return null; },
    without(rows, id) { return rows.map(r => r.filter(x => x !== id)).filter(r => r.length); },
    move(rows, id, dir) {
      const pos = ops.find(rows, id); if (!pos) return null;
      const [r, c] = pos; const out = rows.map(x => x.slice()); const alone = out[r].length === 1;
      if (dir === 'up') {
        if (alone) { if (r === 0) return null; [out[r - 1], out[r]] = [out[r], out[r - 1]]; return out; }
        out[r].splice(c, 1); out.splice(r, 0, [id]); return out;
      }
      if (dir === 'down') {
        if (alone) { if (r === out.length - 1) return null; [out[r + 1], out[r]] = [out[r], out[r + 1]]; return out; }
        out[r].splice(c, 1); out.splice(r + 1, 0, [id]); return out;
      }
      if (alone) return null;
      if (dir === 'start' && c === 1) { out[r].reverse(); return out; }
      if (dir === 'end' && c === 0) { out[r].reverse(); return out; }
      return null;
    },
    /** Take `id` out of a pair into a row of its own just below. */
    single(rows, id) {
      const pos = ops.find(rows, id); if (!pos || rows[pos[0]].length < 2) return null;
      const out = rows.map(x => x.slice()); out[pos[0]].splice(pos[1], 1); out.splice(pos[0] + 1, 0, [id]); return out;
    },
    /** Put `id` beside `partner`, which must be alone in its row. */
    pair(rows, id, partner) {
      if (id === partner) return null;
      const rest = ops.without(rows, id); const p = ops.find(rest, partner);
      if (!p || rest[p[0]].length >= MAX_PER_ROW) return null;
      rest[p[0]].push(id); return rest;
    },
    /** Put `id` in a row of its own at gap `index` (before the row now at that index). */
    row(rows, id, index) {
      const before = ops.find(rows, id); const rest = ops.without(rows, id);
      let at = index; if (before && rows[before[0]].length === 1 && before[0] < index) at -= 1;
      rest.splice(Math.max(0, Math.min(at, rest.length)), 0, [id]); return rest;
    },
  };
  (JK.test = JK.test || {}).menuOps = ops;   // fixture hook (app_diff)

  const labelOf = (id) => (M.labels && M.labels[id]) || id;
  const styleOf = (id) => M.styles[id] || 'default';
  const isHidden = (id) => M.hidden.includes(id);
  const saveBody = () => {
    const styles = {}; Object.keys(M.styles).forEach(id => { if (M.styles[id] && M.styles[id] !== 'default') styles[id] = M.styles[id]; });
    return { rows: M.rows, styles, hidden: M.hidden };
  };
  const adopt = (d) => { M.rows = d.rows || []; M.styles = d.styles || {}; M.hidden = d.hidden || []; M.labels = d.labels || M.labels || {}; M.offered = d.offered !== false; if (d.defaults) M.defaults = d.defaults; };
  const changed = () => { M.dirty = true; M.saved = false; M.toast = null; };

  /* design frames «DropSlot», «DropLine» and the row ring of a full row, drawn while a button is dragged. */
  const dropSlot = () => '<div style="min-height:54px;border-radius:var(--jk-radius-md);background:var(--jk-lavender);border:1.5px solid var(--jk-primary)" aria-hidden="true"></div>';
  const dropLine = () => '<div style="height:4px;border-radius:var(--jk-radius-full);background:var(--jk-primary)" aria-hidden="true"></div>';
  const plusIcon = () => '<svg class="jk-ic" viewBox="0 0 24 24" fill="none" aria-hidden="true" style="width:20px;height:20px;color:var(--jk-muted)">' + ((window.JK_ICONS || {}).plus || '') + '</svg>';

  function chip(id) {
    const faded = M.drag && M.drag.active && M.drag.id === id;
    const style = (faded ? 'opacity:.3;' : isHidden(id) ? 'opacity:.45;' : '');
    return C.MenuChip({ Style: STYLE_OF[styleOf(id)] || 'Default', Label: labelOf(id), _tag: 'button',
      _attrs: 'type="button" data-act="mn-open" data-id="' + esc(id) + '"' + (style ? ' style="' + style + '"' : '') + (isHidden(id) ? ' aria-label="' + esc(labelOf(id)) + fmt.sep + 'الان از منو پنهان است"' : '') });
  }
  function cardHtml() {
    const t = M.drag && M.drag.active ? M.drag.target : null;
    let out = '';
    M.rows.forEach((row, i) => {
      if (t && t.kind === 'row' && t.index === i) out += dropLine();
      let r = '<div class="jk-split" data-row="' + i + '">' + row.map(id => chip(id) + (t && t.kind === 'pair' && t.with === id ? dropSlot() : '')).join('') + '</div>';
      if (t && t.kind === 'full' && t.row === i) r = '<div style="padding:4px;border:1.5px solid var(--jk-red);border-radius:var(--jk-radius-lg)">' + r + '</div>';
      out += r;
    });
    if (t && t.kind === 'row' && t.index === M.rows.length) out += dropLine();
    // design frame «Row» (new row): the drop target that makes a button a row of its own.
    return out + '<div id="mn-add" style="display:flex;align-items:center;justify-content:center;gap:6px;min-height:54px;border-radius:var(--jk-radius-md);background:var(--jk-canvas);border:1px solid var(--jk-line);color:var(--jk-muted);font:var(--jk-text-text)">' + plusIcon() + '<span>ردیف تازه</span></div>';
  }
  function bottomHtml() {
    const t = M.drag && M.drag.active ? M.drag.target : null;
    let toast = '';
    if (t) {
      toast = t.kind === 'pair' ? C.Toast({ Tone: 'Neutral', Message: 'رها کن تا کنار «' + labelOf(t.with) + '» بنشیند و دوتایی شود', _cls: '' })
        : t.kind === 'row' ? C.Toast({ Tone: 'Neutral', Message: 'رها کن تا ردیف خودش را بسازد و تکی شود', _cls: '' })
        : C.Toast({ Tone: 'Warning', Message: 'این ردیف پر است؛ هر ردیف حداکثر ۲ دکمه دارد', _cls: '' });
    } else if (M.toast) toast = C.Toast({ Tone: M.toast.tone, Message: M.toast.text, _cls: '' });
    return (toast ? '<div style="padding:0 20px 8px">' + toast + '</div>' : '') +
      '<div class="jk-actions">' + C.Divider({ _cls: '' }) + '<div class="jk-actions-in">' +
      JK.btn(M.saved ? 'ذخیره شده' : 'ذخیره تغییرات', { act: 'mn-save' }, { disabled: M.saved }) +
      JK.btn('بازگشت به چیدمان پیش‌فرض', { act: 'mn-reset' }, { type: 'DangerText' }) + '</div></div>';
  }
  function menuPage() {
    const note = M.offered
      ? C.Note({ Tone: 'Cream', Title: 'مشتری این صفحه را نمی‌بیند', Body: 'دکمه را بکش یا رویش بزن. هر ردیف یک یا دو دکمه دارد.', _cls: '' })
      : C.Note({ Title: 'مینی‌اپ برای مشتریان خاموش است', Body: 'این صفحه فقط برای چیدمان منوی ربات باز شده است.', _cls: '' });
    return ui.page(ui.header('چیدمان منو', 'فقط برای مدیر فروشگاه', 'Plain'),
      note + '<div class="jk-card jk-g10" id="mn-card">' + cardHtml() + '</div>',
      '<div id="mn-bottom" style="position:sticky;bottom:0;z-index:10">' + bottomHtml() + '</div>'); /* design frame «Stack» (toast over StickyActions) */
  }
  const drawCard = () => { const c = document.getElementById('mn-card'); if (c) c.innerHTML = cardHtml(); };
  const drawBottom = () => { const b = document.getElementById('mn-bottom'); if (b) { b.innerHTML = bottomHtml(); JK.decorate(b); } };
  const redraw = () => { drawCard(); drawBottom(); };
  const lock = () => ui.page(ui.header('چیدمان منو', 'فقط برای مدیر فروشگاه', 'Plain'),
    C.StateCard({ Tone: 'Surface', Art: 'lock', Title: 'دسترسی مدیر لازم است', Body: 'این صفحه فقط برای مدیر فروشگاه باز می‌شود.', _cls: '' }),
    ui.actions(JK.btn('بازگشت به حساب', { root: 'account' })));
  const menuSkeleton = () => ui.page(ui.header('چیدمان منو', 'فقط برای مدیر فروشگاه', 'Plain'), ui.skel(85) + ui.skel(344), '');

  JK.route('menu', () => {
    const go = () => JK.api('menu', {}, { raw: true }).then(d => { M = { rows: [], styles: {}, hidden: [], labels: {}, dirty: false, saved: false, toast: null, drag: null, sel: null, pick: false }; adopt(d); return menuPage(); },
      e => { if (e && e.status === 403) return lock(); JK.shared(e); return JK.screens.error(e); });
    if (JK.me && JK.me.isAdmin === false) return lock();
    return go();
  }, { loading: menuSkeleton });

  /* ── saving, resetting ── */
  const flash = (tone, text, ms) => { M.toast = { tone, text }; drawBottom(); clearTimeout(M.toastTimer); if (ms) M.toastTimer = setTimeout(() => { if (M) { M.toast = null; drawBottom(); } }, ms); };
  function persist(body, el) {
    if (M.saving) return Promise.resolve();
    M.saving = true; const done = JK.busy(el);
    return JK.api('menuSave', body, { raw: true }).then(d => {
      M.saving = false; adopt(d); M.dirty = false; M.saved = true; M.toast = { tone: 'Success', text: 'چیدمان ذخیره شد؛ منوی مشتریان به‌روز شد' };
      redraw();
    }, (e) => {
      M.saving = false; done();
      if (e && e.status === 403) { JK.replace('menu'); return; }
      if (e && e.code === 'row_too_long') flash('Warning', e.error, 4000); else JK.fail(e);
    });
  }
  JK.on('mn-save', (el) => { if (el.getAttribute('aria-disabled') === 'true') return; return persist(saveBody(), el); });
  JK.on('mn-reset', () => {
    JK.sheet.open(C.SheetHeader({ Title: 'چیدمان پیش‌فرض برگردد؟', Subtitle: 'ترتیب، رنگ و پنهان‌کردن‌ها پاک می‌شود.', _cls: '' }) +
      C.Note({ Tone: 'Rose', Title: 'روی منوی همه‌ی مشتریان اعمال می‌شود', Body: 'این تغییر بلافاصله در ربات همین فروشگاه دیده می‌شود.', _cls: '' }) +
      JK.btn('بله، پیش‌فرض شود', { act: 'mn-reset-go' }, { type: 'Danger' }) + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' }));
  });
  JK.on('mn-reset-go', (el) => {
    if (!M.defaults) return JK.fail({ error: 'چیدمان پیش‌فرض از سرور نیامد؛ دوباره باز کن.' });
    return persist({ rows: M.defaults.rows, styles: M.defaults.styles || {}, hidden: M.defaults.hidden || [] }, el).then(() => JK.sheet.close());
  });

  /* ── the button sheet (account-03, 04, 05, 18) ── */
  const MOVES = [['up', 'بالاتر', 'up', 'یک ردیف بالاتر'], ['down', 'پایین‌تر', 'down', 'یک ردیف پایین‌تر'], ['start', 'راست‌تر', 'back', 'جابه‌جایی با هم‌ردیف'], ['end', 'چپ‌تر', 'arrow', 'جابه‌جایی با هم‌ردیف']];
  function partnerOf(id) { const p = ops.find(M.rows, id); if (!p) return null; const row = M.rows[p[0]]; return row.length > 1 ? row[1 - p[1]] : null; }
  function sheetHtml(id) {
    const head = C.SheetHeader({ Title: labelOf(id), Subtitle: 'تنظیمات دکمه‌ی منو', _cls: '' });
    if (M.pick) {
      const pos = ops.find(M.rows, id);
      const cands = M.rows.map((r, i) => [r, i]).filter(([r]) => r.length === 1 && r[0] !== id);
      const items = cands.map(([r, i]) => C.ListItem({ Icon: i < pos[0] ? 'up' : 'down', Title: labelOf(r[0]), Subtitle: (i < pos[0] ? 'ردیف بالا' : 'ردیف پایین') + fmt.sep + 'الان تکی است', _attrs: JK.act_('mn-partner', { id: r[0] }), _cls: '' }));
      return C.SheetHeader({ Title: labelOf(id), Subtitle: 'تنظیمات دکمه‌ی منو', _cls: '' }) +
        '<div class="jk-list">' + C.ListItem({ Trailing: isHidden(id) ? 'SwitchOff' : 'SwitchOn', Icon: 'check', Title: 'نمایش به مشتری', Subtitle: isHidden(id) ? 'الان از منو پنهان است' : 'خاموش کنی از منو پنهان می‌شود', _attrs: JK.act_('mn-toggle'), _cls: '' }) + '</div>' +
        '<span class="jk-label">جایگاه در ردیف</span>' + layoutOptions(id, true) +
        '<span class="jk-label">کنار کدام دکمه بنشیند؟</span>' +
        (items.length ? '<div class="jk-list">' + items.join(C.Divider({ _cls: '' })) + '</div>' : C.Note({ Tone: 'Canvas', Title: 'دکمه‌ی تکی دیگری نیست', Body: 'اول یکی از دکمه‌های دوتایی را تکی کن.', _cls: '' })) +
        '<span class="jk-micro">دکمه‌هایی که خودشان دوتایی‌اند در این فهرست نیستند؛ هر ردیف حداکثر دو دکمه دارد.</span>' + JK.btn('تمام', { act: 'sheet-close' });
    }
    const partner = partnerOf(id);
    const pos = ops.find(M.rows, id); const row = M.rows[pos[0]];
    const moveBtns = MOVES.map(([dir, label, icon, aria]) => {
      const can = !!ops.move(M.rows, id, dir);
      return C.MoveButton({ Label: label, Icon: icon, _attrs: 'data-act="menu-move" data-dir="' + dir + '" role="button" tabindex="0" aria-label="' + aria + '"' + (can ? '' : ' aria-disabled="true" style="opacity:.4"') });
    }).join('');
    return head +
      '<div class="jk-list">' + C.ListItem({ Trailing: isHidden(id) ? 'SwitchOff' : 'SwitchOn', Icon: 'check', Title: 'نمایش به مشتری', Subtitle: isHidden(id) ? 'الان از منو پنهان است' : 'خاموش کنی از منو پنهان می‌شود', _attrs: JK.act_('mn-toggle'), _cls: '' }) + '</div>' +
      '<span class="jk-label">جایگاه در ردیف</span>' + layoutOptions(id) +
      (partner ? '<div class="jk-card jk-g8 jk-canvas">' + C.KeyValueRow({ Label: 'هم‌ردیف با', Value: '«' + labelOf(partner) + '»', _cls: '' }) + '</div>' : '') +
      '<span class="jk-label">جابه‌جایی</span><div class="jk-split">' + moveBtns + '</div>' +
      '<span class="jk-label">رنگ دکمه</span><div class="jk-split">' + SWATCHES.map(([k, color]) => C.ColorSwatch({ Color: color, State: styleOf(id) === k ? 'On' : 'Off', _tag: 'button', _attrs: JK.act_('mn-color', { c: k }).replace(' role="button"', '') + ' aria-pressed="' + (styleOf(id) === k) + '"' })).join('') + '</div>' +
      JK.btn('تمام', { act: 'sheet-close' });
  }
  function layoutOptions(id, choosing) {
    const paired = choosing || (ops.find(M.rows, id) && M.rows[ops.find(M.rows, id)[0]].length > 1);
    return '<div class="jk-split">' +
      C.LayoutOption({ Kind: 'Single', State: paired ? 'Default' : 'Selected', _tag: 'button', _attrs: JK.act_('mn-layout', { k: 'single' }).replace(' role="button"', '') + ' aria-pressed="' + !paired + '"' }) +
      C.LayoutOption({ Kind: 'Pair', State: paired ? 'Selected' : 'Default', Title: 'دوتایی', Subtitle: 'کنار یک دکمه‌ی دیگر', _tag: 'button', _attrs: JK.act_('mn-layout', { k: 'pair' }).replace(' role="button"', '') + ' aria-pressed="' + paired + '"' }) + '</div>';
  }
  const refreshSheet = () => { if (M.sel) JK.sheet.update(sheetHtml(M.sel)); redraw(); };
  JK.on('mn-open', (el) => {
    if (M.justDragged) return;
    M.sel = el.getAttribute('data-id'); M.pick = false;
    JK.sheet.open(sheetHtml(M.sel), () => { M.sel = null; M.pick = false; });
  });
  JK.on('mn-toggle', () => {
    const id = M.sel; M.hidden = isHidden(id) ? M.hidden.filter(x => x !== id) : M.hidden.concat(id); changed(); refreshSheet();
  });
  JK.on('mn-color', (el) => { const k = el.getAttribute('data-c'); if (k === 'default') delete M.styles[M.sel]; else M.styles[M.sel] = k; changed(); refreshSheet(); });
  JK.on('menu-move', (el) => {
    if (el.getAttribute('aria-disabled') === 'true') return;
    const next = ops.move(M.rows, M.sel, el.getAttribute('data-dir')); if (!next) return;
    M.rows = next; changed(); refreshSheet();
  });
  JK.on('mn-layout', (el) => {
    const id = M.sel; const pos = ops.find(M.rows, id); const paired = M.rows[pos[0]].length > 1;
    if (el.getAttribute('data-k') === 'single') { if (!paired) { if (M.pick) { M.pick = false; refreshSheet(); } return; } M.rows = ops.single(M.rows, id); changed(); M.pick = false; refreshSheet(); }
    else { M.pick = true; refreshSheet(); }
  });
  JK.on('mn-partner', (el) => {
    const next = ops.pair(M.rows, M.sel, el.getAttribute('data-id'));
    if (!next) { M.pick = false; refreshSheet(); return flash('Warning', 'هر ردیف حداکثر ۲ دکمه می‌گیرد', 2400); }
    M.rows = next; changed(); M.pick = false; refreshSheet();
  });

  /* ── drag and drop (account-10, 11, 12, 14): the same operations, by pointer ── */
  let D = null;
  const HOLD = 220, SLOP = 8;
  const FLOAT = 'position:fixed;z-index:50;pointer-events:none;width:112px;height:58px;display:flex;align-items:center;justify-content:center;background:var(--jk-surface);border:1.5px solid var(--jk-primary);border-radius:var(--jk-radius-md);box-shadow:var(--jk-shadow-float);font:var(--jk-text-text);color:var(--jk-ink)'; /* design frame «DraggingChip» */
  function targetAt(x, y) {
    const card = document.getElementById('mn-card'); if (!card) return null;
    const cr = card.getBoundingClientRect();
    if (x < cr.left || x > cr.right || y < cr.top || y > cr.bottom) return null;
    const own = ops.find(M.rows, D.id);
    if (document.getElementById('mn-add') && y >= document.getElementById('mn-add').getBoundingClientRect().top) return gap(M.rows.length, own);
    const rows = Array.from(card.querySelectorAll('[data-row]'));
    for (const el of rows) {
      const r = el.getBoundingClientRect(); const i = +el.getAttribute('data-row');
      if (y >= r.top - 5 && y <= r.bottom + 5) {
        const f = (y - r.top) / r.height;
        if (f < 0.28) return gap(i, own);
        if (f > 0.72) return gap(i + 1, own);
        const row = M.rows[i];
        if (row.includes(D.id)) return null;
        return row.length === 1 ? { kind: 'pair', with: row[0] } : { kind: 'full', row: i };
      }
    }
    return gap(rows.filter(el => { const r = el.getBoundingClientRect(); return (r.top + r.bottom) / 2 < y; }).length, own);
  }
  /** Dropping a lone button back where it already is changes nothing, so it offers no target. */
  function gap(index, own) { if (own && M.rows[own[0]].length === 1 && (index === own[0] || index === own[0] + 1)) return null; return { kind: 'row', index }; }
  const sameTarget = (a, b) => JSON.stringify(a) === JSON.stringify(b);
  function dragMove(x, y) {
    const f = document.getElementById('mn-float'); if (f) { f.style.left = (x - 56) + 'px'; f.style.top = (y - 70) + 'px'; }
    const t = targetAt(x, y);
    if (!sameTarget(t, M.drag.target)) { M.drag.target = t; redraw(); }
  }
  function dragStart(x, y) {
    D.active = true; M.drag = { id: D.id, active: true, target: null };
    const f = document.createElement('div'); f.id = 'mn-float'; f.setAttribute('style', FLOAT); f.setAttribute('aria-hidden', 'true'); f.textContent = labelOf(D.id);
    document.body.appendChild(f); JK.haptic('tap'); redraw(); dragMove(x, y);
  }
  function dragEnd(commit) {
    const f = document.getElementById('mn-float'); if (f) f.remove();
    clearTimeout(D.timer);
    const was = D.active, t = was && M ? M.drag.target : null, id = D.id; D = null;
    if (!was || !M) return;
    M.drag = null; M.justDragged = true; setTimeout(() => { if (M) M.justDragged = false; }, 60);
    if (commit && t) {
      let next = null;
      if (t.kind === 'pair') next = ops.pair(M.rows, id, t.with);
      else if (t.kind === 'row') next = ops.row(M.rows, id, t.index);
      if (next) { M.rows = next; changed(); }
      else { M.toast = { tone: 'Warning', text: 'هر ردیف حداکثر ۲ دکمه می‌گیرد' }; clearTimeout(M.toastTimer); M.toastTimer = setTimeout(() => { if (M) { M.toast = null; drawBottom(); } }, 2400); }
    }
    redraw();
  }
  document.addEventListener('pointerdown', (ev) => {
    const chipEl = ev.target.closest && ev.target.closest('#mn-card [data-act="mn-open"]');
    if (!chipEl || !M || (ev.pointerType === 'mouse' && ev.button !== 0)) return;
    D = { id: chipEl.getAttribute('data-id'), x: ev.clientX, y: ev.clientY, type: ev.pointerType, active: false, pid: ev.pointerId };
    // A finger holds first, so scrolling the page still works; a mouse drags on movement.
    if (ev.pointerType !== 'mouse') D.timer = setTimeout(() => { if (D && !D.active) dragStart(D.x, D.y); }, HOLD);
  });
  document.addEventListener('pointermove', (ev) => {
    if (!D || ev.pointerId !== D.pid) return;
    if (D.active) { ev.preventDefault(); dragMove(ev.clientX, ev.clientY); return; }
    if (Math.hypot(ev.clientX - D.x, ev.clientY - D.y) > SLOP) {
      if (D.type === 'mouse') dragStart(ev.clientX, ev.clientY); else { clearTimeout(D.timer); D = null; }
    }
  });
  document.addEventListener('pointerup', (ev) => { if (D && ev.pointerId === D.pid) dragEnd(true); });
  document.addEventListener('pointercancel', (ev) => { if (D && ev.pointerId === D.pid) dragEnd(false); });
  document.addEventListener('touchmove', (ev) => { if (D && D.active) ev.preventDefault(); }, { passive: false });
  document.addEventListener('contextmenu', (ev) => { if (D) ev.preventDefault(); });
  document.addEventListener('keydown', (ev) => { if (ev.key === 'Escape' && D && D.active) dragEnd(false); });

  /** Test hooks: the fixtures drive a drag state without a pointer. */
  JK.test.menu = { state: () => M, dragTo(id, target) { M.drag = { id, active: true, target }; redraw(); const f = document.createElement('div'); f.id = 'mn-float'; f.setAttribute('style', FLOAT); f.textContent = labelOf(id); document.body.appendChild(f); return f; }, redraw, flash: (t, x) => flash(t, x) };
  /* ═══ the reseller's server editor (order and colour of the servers in their bot) ══════════════════════════ */
  /* A server's colour is a Telegram button style, so it shows on the bot's buttons; the order shows in the bot and in
   * this app's own buy page. `default` = the shop's own colour (not chosen), `none` = chosen: no colour. */
  const PANEL_SWATCHES = [['default', 'Default'], ['primary', 'Blue'], ['success', 'Green'], ['danger', 'Red']];
  const STYLE_NAME = { default: 'مثل فروشگاه', none: 'بدون رنگ', primary: 'آبی', success: 'سبز', danger: 'قرمز' };
  let P = null;

  /** Pure: the new order when `id` moves one place, or null at either end. */
  const panelOps = {
    move(ids, id, dir) {
      const at = ids.indexOf(id); const to = dir === 'up' ? at - 1 : at + 1;
      if (at < 0 || to < 0 || to >= ids.length) return null;
      const out = ids.slice(); out[at] = out[to]; out[to] = id; return out;
    },
  };
  (JK.test = JK.test || {}).panelOps = panelOps;

  const pStyle = (id) => ((P.panels.find(x => x.id === id) || {}).style) || 'default';
  const pChanged = () => { P.dirty = true; P.saved = false; };
  const pBody = () => { const styles = {}; P.panels.forEach(x => { styles[x.id] = x.style || 'default'; }); return { order: P.panels.map(x => x.id), styles }; };
  const pAdopt = (d) => { P.panels = (d && d.panels) || []; };
  function panelList() {
    if (!P.panels.length) return C.StateCard({ Tone: 'Surface', Art: 'empty', Title: 'سروری برای فروش نیست', Body: 'فروشگاه اصلی فعلاً سروری در ربات شما نمی‌فروشد.', _cls: '' });
    return '<div class="jk-list">' + P.panels.map(x => C.ListItem({ Icon: 'server', Title: x.name, Subtitle: STYLE_NAME[x.style] || STYLE_NAME.default, _attrs: JK.act_('mp-open', { id: x.id }), _cls: '' })).join(C.Divider({ _cls: '' })) + '</div>';
  }
  const panelBottom = () => (P.toast ? '<div style="padding:0 20px 8px">' + C.Toast({ Tone: P.toast.tone, Message: P.toast.text, _cls: '' }) + '</div>' : '') +
    ui.actions(JK.btn(P.saved ? 'ذخیره شده' : 'ذخیره تغییرات', { act: 'mp-save' }, { disabled: P.saved || !P.panels.length }));
  const panelsPage = () => ui.page(ui.header('ترتیب و رنگ سرورها', 'فقط برای ربات نمایندگی شما', 'Plain'),
    C.Note({ Title: 'مشتریان شما همین ترتیب را می‌بینند', Body: 'روی هر سرور بزن تا جابه‌جا یا رنگی‌اش کنی. رنگ روی دکمه‌های ربات دیده می‌شود.', _cls: '' }) +
    '<div id="mp-list">' + panelList() + '</div>',
    '<div id="mp-bottom" style="position:sticky;bottom:0;z-index:10">' + panelBottom() + '</div>');
  const pDraw = () => { const l = document.getElementById('mp-list'); if (l) l.innerHTML = panelList(); const b = document.getElementById('mp-bottom'); if (b) { b.innerHTML = panelBottom(); JK.decorate(b); } };

  JK.route('menu-panels', () => JK.api('menuPanels', {}, { raw: true }).then(d => { P = { panels: [], dirty: false, saved: false, toast: null, sel: null }; pAdopt(d); return panelsPage(); },
    e => { if (e && e.status === 403) return lock(); JK.shared(e); return JK.screens.error(e); }), { loading: menuSkeleton });

  function panelSheet(id) {
    const ids = P.panels.map(x => x.id); const x = P.panels.find(y => y.id === id) || { name: '' };
    const moves = [['up', 'بالاتر', 'up', 'یک جا بالاتر'], ['down', 'پایین‌تر', 'down', 'یک جا پایین‌تر']].map(([dir, label, icon, aria]) =>
      C.MoveButton({ Label: label, Icon: icon, _attrs: 'data-act="mp-move" data-dir="' + dir + '" role="button" tabindex="0" aria-label="' + aria + '"' + (panelOps.move(ids, id, dir) ? '' : ' aria-disabled="true" style="opacity:.4"') })).join('');
    return C.SheetHeader({ Title: x.name, Subtitle: 'ترتیب و رنگ این سرور', _cls: '' }) +
      '<span class="jk-label">جابه‌جایی</span><div class="jk-split">' + moves + '</div>' +
      '<span class="jk-label">رنگ دکمه</span><div class="jk-split">' + PANEL_SWATCHES.map(([k, color]) => C.ColorSwatch({ Color: color, State: pStyle(id) === k ? 'On' : 'Off', _tag: 'button', _attrs: JK.act_('mp-color', { c: k }).replace(' role="button"', '') + ' aria-pressed="' + (pStyle(id) === k) + '"' })).join('') + '</div>' +
      '<div class="jk-list">' + C.ListItem({ Trailing: pStyle(id) === 'none' ? 'SwitchOn' : 'SwitchOff', Icon: 'check', Title: 'بدون رنگ', Subtitle: 'حتی اگر فروشگاه برای این سرور رنگ گذاشته باشد', _attrs: JK.act_('mp-color', { c: pStyle(id) === 'none' ? 'default' : 'none' }), _cls: '' }) + '</div>' +
      JK.btn('تمام', { act: 'sheet-close' });
  }
  const pRefresh = () => { if (P.sel !== null) JK.sheet.update(panelSheet(P.sel)); pDraw(); };
  JK.on('mp-open', (el) => { P.sel = +el.getAttribute('data-id'); JK.sheet.open(panelSheet(P.sel), () => { P.sel = null; }); });
  JK.on('mp-move', (el) => {
    if (el.getAttribute('aria-disabled') === 'true') return;
    const ids = panelOps.move(P.panels.map(x => x.id), P.sel, el.getAttribute('data-dir')); if (!ids) return;
    P.panels = ids.map(id => P.panels.find(x => x.id === id)); pChanged(); pRefresh();
  });
  JK.on('mp-color', (el) => { const x = P.panels.find(y => y.id === P.sel); if (!x) return; x.style = el.getAttribute('data-c'); pChanged(); pRefresh(); });
  JK.on('mp-save', (el) => {
    if (el.getAttribute('aria-disabled') === 'true' || P.saving) return;
    P.saving = true; const done = JK.busy(el);
    return JK.api('menuPanelsSave', pBody(), { raw: true }).then(d => {
      P.saving = false; pAdopt(d); P.dirty = false; P.saved = true; P.toast = { tone: 'Success', text: 'ذخیره شد؛ مشتریان شما ترتیب و رنگ تازه را می‌بینند' }; pDraw();
    }, (e) => {
      P.saving = false; done();
      if (e && e.status === 403) { JK.replace('menu-panels'); return; }
      JK.fail(e);
    });
  });

})();
