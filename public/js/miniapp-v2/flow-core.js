/* Flow «home» (design row home, screens home-05 … home-08): the pages every flow can land on —
 * loading, connection error, phone verification, outside Telegram, a closed shop, an unknown route. */
(function () {
  'use strict';
  const JK = window.JK, C = JK.C, ui = JK.ui, fmt = JK.fmt;
  const brand = () => (JK.me && JK.me.brand) || JK.cfg.brand || '';

  /** home-05 «Loading»: the shape of Home while `me` is on its way. */
  JK.route('loading', () => ui.page(
    ui.header(brand(), 'در حال دریافت اطلاعات…', 'Home'),
    ui.skel(232, 'xl') +
    '<div class="jk-around" style="padding:0 12px">' + [0, 1, 2, 3].map(() => ui.skel(56, 'full', ';width:56px')).join('') + '</div>' +
    ui.skel(88, 'xl') + ui.skel(140),
    '', { gap: 14 }));

  /** home-06 «خطای اتصال». */
  JK.route('offline', () => ui.page(
    ui.header(brand(), 'اتصال برقرار نشد', 'Plain'),
    C.StateCard({ Tone: 'Surface', Art: 'error', Title: 'این بار نشد وصل بشیم', Body: 'اینترنت یا سرور موقتاً در دسترس نیست. اطلاعاتت سر جایش است.', _cls: '' }),
    ui.actions(JK.btn('تلاش دوباره', { act: 'retry-boot' }), JK.btn('بازگشت به ربات', { act: 'open-bot' }, { type: 'Secondary' }))));
  JK.on('retry-boot', (el) => { const done = JK.busy(el); return JK.loadMe().then(() => JK.root('home'), (e) => { done(); JK.fail(e); }); });
  JK.on('open-bot', () => JK.openBot());

  /** home-07 «تأیید شماره»: the shop asks for a number, which only the bot can collect. */
  JK.route('phone', (p) => ui.page(
    ui.header('تأیید شماره', 'یک بار، برای امنیت حساب', 'Plain'),
    C.StateCard({ Tone: 'Surface', Art: 'lock', Title: 'شماره‌ات را تأیید کن', Body: (p.phone && p.phone.message) || 'برای استفاده از مینی‌اپ، شماره را در ربات تأیید کن و برگرد.', _cls: '' }) +
    '<div class="jk-card">' +
      C.Step({ State: 'Current', Title: 'تأیید شماره در ربات', Subtitle: 'دکمه‌ی زیر ربات را باز می‌کند', _cls: '' }) +
      C.Step({ State: 'Todo', Title: 'بازگشت به مینی‌اپ', Subtitle: 'همه‌چیز از همان‌جا ادامه دارد', _cls: '' }) +
    '</div>',
    ui.actions(JK.btn('تأیید شماره در ربات', { act: 'phone-bot', data: { url: (p.phone && p.phone.url) || '' } }),
      JK.btn('تأیید کردم؛ دوباره بررسی کن', { act: 'retry-boot' }, { type: 'Secondary' }))));
  JK.on('phone-bot', (el) => { const u = el.getAttribute('data-url'); if (u) JK.openLink(u); else JK.openBot('phone'); });

  /** home-08 «بیرون از تلگرام» (no signed data) and home-13 «حساب پیدا نشد» (signed, but no bot user yet). */
  JK.route('outside', (p) => p.noUser
    ? ui.page(ui.header(brand(), 'حساب پیدا نشد', 'Plain'),
      C.StateCard({ Tone: 'Surface', Art: 'search', Title: 'هنوز در ربات شروع نکرده‌ای', Body: 'اول در ربات «شروع» را بزن، بعد مینی‌اپ را باز کن.', _cls: '' }),
      ui.actions(JK.btn('بازگشت به ربات', { act: 'open-bot' })))
    : ui.page(ui.header('ورود به مینی‌اپ', 'اطلاعات ورود دریافت نشد', 'Plain'),
      C.StateCard({ Tone: 'Mint', Art: 'offline', Title: 'از داخل ربات بازش کن', Body: 'برای امنیت حسابت، مینی‌اپ فقط از داخل تلگرام باز می‌شود.', _cls: '' }) +
      '<div class="jk-card">' +
        C.Step({ State: 'Current', Title: 'این صفحه را ببند', Subtitle: 'و از دکمه‌ی مینی‌اپ در ربات باز کن', _cls: '' }) +
        C.Step({ State: 'Todo', Title: 'اگر پروکسی داری', Subtitle: 'تلگرام را به‌روز کن', _cls: '' }) +
      '</div>',
      ui.actions(JK.btn('بازگشت به ربات', { act: 'open-bot' }), JK.cfg.bot ? JK.btn('باز کردن لینک ربات', { act: 'copy-bot' }, { type: 'Secondary' }) : '')));
  JK.on('copy-bot', () => JK.copy('https://t.me/' + JK.cfg.bot, 'لینک ربات کپی شد'));

  /** home-14 «فروشگاه غیرفعال»: the shop is switched off (the server's `inactive`). */
  JK.route('closed', (p) => ui.page(
    ui.header(brand(), 'موقتاً در دسترس نیست', 'Plain'),
    C.StateCard({ Tone: 'Lavender', Art: 'sleep', Title: 'فروشگاه فعلاً بسته است', Body: p.text && !/فعال نیست/.test(p.text) ? p.text : 'سرویس‌های فعلی‌ات کار می‌کنند؛ برای خرید یا تمدید کمی بعد سر بزن.', _cls: '' }),
    ui.actions(JK.btn('تلاش دوباره', { act: 'retry-boot' }), JK.btn('بازگشت به ربات', { act: 'open-bot' }, { type: 'Secondary' }))));

  /**
   * «قوانین و عضویت» (buy-06) as a page: the shop's rules and the channels to join, asked before an
   * action outside a checkout (a coin purchase, a claim). The checkout sheet carries its own copy.
   * `gate` is the server's {rules:{text,version}|null, channels:[{title,url}]}; on success → back.
   */
  JK.route('gate', (p) => {
    const g = p.gate || {};
    const rules = g.rules ? '<div class="jk-card jk-canvas"><span class="jk-sub" style="white-space:pre-line">' + JK.esc(fmt.text(g.rules.text)) + '</span></div>' : '';
    const channels = (g.channels || []).length ? '<div class="jk-list">' + g.channels.map((c, i) => (i ? C.Divider({ _cls: '' }) : '') +
      C.ListItem({ Tone: 'Lavender', Trailing: 'Chevron', Icon: 'link', Title: c.title, Subtitle: 'عضو شو، بعد «بررسی» را بزن', _attrs: JK.act_('gate-join', { url: c.url || '' }), _cls: '' })).join('') + '</div>' : '';
    return ui.page(ui.header(g.rules ? 'قوانین فروشگاه' : 'عضویت در کانال', g.rules ? 'پیش از ادامه، یک بار.' : 'برای ادامه لازم است.', 'Back'),
      rules + channels + (p.error ? C.Note({ Tone: 'Rose', Title: 'هنوز کامل نشده', Body: fmt.text(p.error), _cls: '' }) : ''),
      ui.actions(JK.btn(g.rules ? 'می‌پذیرم؛ بررسی و ادامه' : 'عضو شدم؛ بررسی کن', { act: 'gate-accept', data: { v: g.rules ? g.rules.version : 0 } }),
        JK.btn('فعلاً نه', { go: 'back' }, { type: 'Secondary' })));
  });
  JK.on('gate-join', (el) => JK.openLink(el.getAttribute('data-url')));
  JK.on('gate-accept', (el) => {
    const done = JK.busy(el);
    return JK.api('rules', { version: +el.getAttribute('data-v') || 0 }, { raw: true }).then((r) => {
      if (JK.me) JK.me.gate = r.gate || null;
      if (r.gate) { done(); JK.replace('gate', { gate: r.gate, error: 'عضویت در همه‌ی کانال‌ها هنوز تأیید نشده.' }); return; }
      JK.toast('انجام شد؛ ادامه بده'); JK.back();
    }, (e) => { done(); if (e && e.gate) JK.replace('gate', { gate: e.gate, error: e.error }); else JK.fail(e); });
  });

  JK.screens.missing = () => ui.page(ui.header('صفحه پیدا نشد', '', 'Back'),
    C.StateCard({ Tone: 'Surface', Art: 'search', Title: 'این صفحه اینجا نیست', Body: 'از دکمه‌ی بازگشت یا خانه ادامه بده.', _cls: '' }),
    ui.actions(JK.btn('رفتن به خانه', { root: 'home' })));
  JK.screens.error = (e) => ui.page(ui.header(brand(), 'مشکلی پیش آمد', 'Back'),
    C.StateCard({ Tone: 'Surface', Art: 'error', Title: 'این صفحه باز نشد', Body: (e && e.error) || 'دوباره امتحان کن؛ اگر تکرار شد، به پشتیبانی بگو.', _cls: '' }),
    ui.actions(JK.btn('تلاش دوباره', { act: 'reload-route' }), JK.btn('رفتن به خانه', { root: 'home' }, { type: 'Secondary' })));
  JK.on('reload-route', () => JK.refresh());
})();
