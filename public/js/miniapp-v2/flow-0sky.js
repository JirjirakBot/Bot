/* The sky a page opens on. Every place of the app has its own light, and a service's sky tells its state before a
 * word is read: day while it runs, sunset when little is left, night when it is over, dawn before the first connect.
 *
 *   ui.page(header, body, bottom, { sky: { tone: 'day', art: 'welcome' } })
 *
 * The first element of `body` (a pass, a balance, a hero) moves into the sky with the header; the rest of the body
 * rises over the edge of the hill. A body that starts with something else keeps it, and the sky holds only the header.
 * Everything here is one inline drawing: no picture is fetched for it, and it moves with transform and opacity only.
 */
(function () {
  'use strict';
  const JK = window.JK, ui = JK.ui;

  // a → b: the sky, top to the line of the hills, dark enough for white text (4.5:1) wherever text can stand.
  // c: the light on the horizon. far, mid, near: the hills. orb: what hangs in the sky.
  const TONES = {
    day:    { a: '#3F31B4', b: '#6450DC', c: '#C58BF0', far: '#5B49C6', mid: '#3B7F78', near: '#5FB04A', blade: '#8AD45E', orb: ['#FFF3CF', '#FFD97A'], life: 'glow' },
    dusk:   { a: '#7E2A5B', b: '#B8433F', c: '#FFB45E', far: '#94364F', mid: '#6E3A4C', near: '#7C8A35', blade: '#B4BC52', orb: ['#FFF0C2', '#FF9F4A'], life: 'glow' },
    night:  { a: '#14163A', b: '#2D2C63', c: '#5A53A6', far: '#25265A', mid: '#1F3350', near: '#2B5A49', blade: '#3E7D5C', orb: ['#FFFBEA', '#DCD6FF'], life: 'stars', moon: true },
    dawn:   { a: '#1F4BA6', b: '#3A66C9', c: '#FFC7A8', far: '#4567C2', mid: '#3C7F96', near: '#5FB07A', blade: '#93DDA0', orb: ['#FFF6DC', '#FFC38A'], life: 'clouds' },
    mist:   { a: '#39415F', b: '#56607F', c: '#A9B2CC', far: '#525C7C', mid: '#47566E', near: '#5E8272', blade: '#85A896', orb: ['#F6F7FF', '#C9D0E6'], life: 'clouds' },
    wallet: { a: '#0A4F47', b: '#147560', c: '#8FE0A8', far: '#156A5C', mid: '#0F5A52', near: '#3FA36B', blade: '#7AD48F', orb: ['#FFF4CC', '#FFD565'], life: 'coins' },
    gift:   { a: '#5C2583', b: '#A53A74', c: '#FFA776', far: '#7E2F7C', mid: '#66306F', near: '#B0527E', blade: '#EE8CA0', orb: ['#FFF0D2', '#FFB765'], life: 'confetti' },
    help:   { a: '#0B4A68', b: '#14708C', c: '#8FE3D6', far: '#14637F', mid: '#105468', near: '#3E9E8C', blade: '#7AD3B9', orb: ['#FFFBE6', '#FFE08F'], life: 'clouds' },
    staff:  { a: '#1B2139', b: '#363F61', c: '#7482B4', far: '#2F3858', mid: '#28304C', near: '#4A5682', blade: '#6B79AA', orb: ['#F2F4FF', '#AAB6E6'], life: 'stars' },
  };
  TONES.cheer = Object.assign({}, TONES.wallet, { life: 'confetti' });   // an order delivered
  JK.tones = TONES;

  const el = (tag, a, inner) => '<' + tag + Object.keys(a).map(k => ' ' + k + '="' + a[k] + '"').join('') + (inner == null ? '/>' : '>' + inner + '</' + tag + '>');
  /** The same scatter every time: a redraw must not make the stars jump. Clouds and lights keep to the left third,
   *  where the character stands: nothing drifts behind a line of text. */
  const LIFE = {
    stars: () => [[24, 60, 1.6], [58, 34, 1.2], [96, 22, 1.4], [118, 48, 1.7], [104, 96, 1.1], [20, 112, 1.2], [146, 124, 1.4], [110, 70, 1.1], [44, 152, 1.3], [164, 160, 1.2]]
      .map(([x, y, r], i) => el('circle', { cx: x, cy: y, r, fill: '#fff', class: 'sk-star', style: 'animation-delay:-' + (i * .43 % 3).toFixed(2) + 's' })).join(''),
    clouds: () => [[52, 84, .8, 0], [128, 48, .55, 9]].map(([x, y, k, d]) => '<g class="sk-cloud' + (d ? ' is-up' : '') + '" style="animation-delay:-' + d + 's"><path transform="translate(' + x + ' ' + y + ') scale(' + k + ')" d="M-30 12C-43 12 -43 -6 -29 -7C-26 -23 -5 -26 2 -13C12 -22 29 -13 26 0C39 0 39 12 28 12Z" fill="#fff" fill-opacity=".2"/></g>').join(''),
    glow: () => LIFE.clouds() + [[30, 200], [70, 224], [150, 206], [166, 232], [18, 168], [140, 178]].map(([x, y], i) => el('circle', { cx: x, cy: y, r: 2.4, fill: '#FFF2A8', class: 'sk-fly', style: 'animation-delay:-' + (i * .9).toFixed(1) + 's' })).join(''),
    coins: () => [[158, 206, 6], [24, 150, 7], [150, 150, 5]].map(([x, y, r], i) => '<g class="sk-float" style="animation-delay:-' + i * .8 + 's"><circle cx="' + x + '" cy="' + (y + 1) + '" r="' + r + '" fill="#C98A1E"/><circle cx="' + x + '" cy="' + y + '" r="' + r + '" fill="#F7C95A"/><circle cx="' + x + '" cy="' + y + '" r="' + r * .6 + '" fill="none" stroke="#FFE9A8" stroke-width="1.4"/></g>').join(''),
    confetti: () => [[20, 128, '#FFD56A', 20], [150, 116, '#8FE0C0', -30], [14, 184, '#C9B4FF', 45], [158, 172, '#FFB9A6', 10], [128, 88, '#FFD56A', -50], [44, 96, '#C9B4FF', 70]].map(([x, y, c, r], i) => '<g class="sk-float" style="animation-delay:-' + i * .6 + 's"><rect x="' + x + '" y="' + y + '" width="9" height="5" rx="2.5" fill="' + c + '" transform="rotate(' + r + ' ' + x + ' ' + y + ')"/></g>').join(''),
  };

  function land(t, id) {
    const T = TONES[t];
    const orb = T.moon
      ? '<path d="M66 96A26 26 0 1 0 92 138A30 30 0 0 1 66 96Z" transform="translate(-6 -44)" fill="' + T.orb[0] + '"/>'
      : '<circle cx="124" cy="134" r="24" fill="' + T.orb[0] + '"/>';
    const tuft = (x, y, k) => '<g transform="translate(' + x + ' ' + y + ') scale(' + k + ')"><path class="sk-blade" d="M-7 0Q-10 -9 -13 -15Q-4 -10 -2 0ZM-2 0Q-3 -13 1 -21Q4 -11 3 0ZM3 0Q5 -9 12 -14Q9 -6 8 0Z" fill="' + T.blade + '"/></g>';
    return '<svg class="jk-land" viewBox="0 0 390 300" preserveAspectRatio="xMidYMax slice" aria-hidden="true"><defs>' +
      '<radialGradient id="' + id + 'o"><stop offset="0" stop-color="' + T.orb[1] + '" stop-opacity=".75"/><stop offset=".35" stop-color="' + T.orb[1] + '" stop-opacity=".28"/><stop offset="1" stop-color="' + T.orb[1] + '" stop-opacity="0"/></radialGradient>' +
      '<radialGradient id="' + id + 'h" cx=".22" cy="1" r=".9"><stop offset="0" stop-color="' + T.c + '" stop-opacity=".85"/><stop offset=".6" stop-color="' + T.c + '" stop-opacity=".18"/><stop offset="1" stop-color="' + T.c + '" stop-opacity="0"/></radialGradient>' +
      '<linearGradient id="' + id + 'n" x1="0" y1="0" x2="0" y2="1"><stop stop-color="' + T.near + '"/><stop offset="1" stop-color="' + T.mid + '"/></linearGradient></defs>' +
      '<rect class="sk-haze" y="70" width="390" height="190" fill="url(#' + id + 'h)"/><g class="sk-orb"><circle cx="' + (T.moon ? 84 : 118) + '" cy="' + (T.moon ? 80 : 134) + '" r="' + (T.moon ? 78 : 104) + '" fill="url(#' + id + 'o)"/>' + orb + '</g>' + LIFE[T.life]() +
      '<path class="sk-far" d="M-10 214C40 170 92 176 138 202C190 164 262 158 312 190C344 178 372 180 400 192V300H-10Z" fill="' + T.far + '"/>' +
      '<path class="sk-mid" d="M-10 236C46 204 120 208 176 230C236 200 330 202 400 226V300H-10Z" fill="' + T.mid + '"/>' +
      '<path d="M-10 246C60 226 150 236 214 250C286 236 350 240 400 250V300H-10Z" fill="url(#' + id + 'n)"/>' +
      tuft(18, 250, .9) + tuft(178, 250, .8) + tuft(268, 250, 1) + tuft(372, 254, .9) +
      '<path class="sk-edge" d="M-10 281C70 268 160 270 220 277C290 285 350 280 400 272V301H-10Z" fill="var(--jk-canvas)"/></svg>';
  }

  /** The first element of some markup, and what follows it. Components are made of nested <div>s, so counting them is enough. */
  ui.first = (html) => {
    if (!/^<div[\s>]/.test(html)) return ['', html];
    const re = /<div\b|<\/div>/g; let depth = 0, m;
    while ((m = re.exec(html))) { depth += m[0] === '</div>' ? -1 : 1; if (!depth) return [html.slice(0, re.lastIndex), html.slice(re.lastIndex)]; }
    return ['', html];
  };

  /** What may stand in the sky: a pass, a balance, a hero, the wheel, the person — or their skeleton. Anything else (a notice, a list) stays on the page. */
  const LEADS = /^<div[^>]* class="(?:c-(?:ServicePass|BalanceCard|ValueCard|Hero|OnboardingHero)[ "]|[^"]*\bjk-(?:raised|skel|wheel|cheer)\b)|^<div class="(?:c-(?:ServicePass|BalanceCard|ValueCard|Hero|OnboardingHero)[ "]|[^"]*\bjk-(?:raised|skel|wheel|cheer)\b)/;
  ui.lead = (html) => LEADS.test(html) ? ui.first(html) : ['', html];

  let seq = 0;
  /** The band: sky, land, header, what stands on the hill. */
  ui.sky = (o, header, hero, rest) => {
    const tone = TONES[o.tone] ? o.tone : 'day', T = TONES[tone], id = 'sk' + (++seq);
    const dock = /jk-dock|c-BalanceCard/.test(hero);
    // A sum too long to stand beside the character gets a taller sky and stands above it.
    const sum = /c-(?:Balance|Value)Card/.test(hero) ? hero.replace(/<[^>]*>/g, ' ') : '';
    const long = /میلیارد/.test(sum) || (sum.match(/[\d۰-۹٬,]+/g) || []).some(n => n.length >= 10);   // «۱۰٬۰۰۰٬۰۰۰» and up
    // A card may rise over the hill; a line of text, a field or a filter row starts on the ground below it.
    const flat = /^<(?:span|label|button)|^<div [^>]*(?:c-(?:Field|TextArea|SectionHeader|Segmented)|jk-(?:filters|segmented|group|q-))/.test(rest || '');
    return '<div class="jk-sky t-' + tone + (dock ? ' has-dock' : '') + (hero ? '' : ' is-low') + (flat ? ' is-flat' : '') + (long ? ' is-long' : '') + (o.cls ? ' ' + o.cls : '') + '" data-bar="' + T.a + '" style="--sky-a:' + T.a + ';--sky-b:' + T.b + '">' + land(tone, id) +
      (o.art ? '<img class="jk-me" src="' + JK.art + 'me-' + o.art + '.svg" alt="">' : '') + header + (hero ? '<div class="jk-sky-in">' + hero + '</div>' : '') + '</div>';
  };

  /* ── a component says which variant it is ───────────────────────── */
  /* The generated class names change with every export, so miniapp-look.css never leans on them: it reads these. */
  const VARIANTS = { ListItem: { Trailing: 'Chevron' }, Note: { Tone: 'Canvas' }, ActionCircle: { Kind: 'Buy' }, Button: { Type: 'Primary', State: 'Default' }, PlanOption: { State: 'Default' }, LocationCard: { State: 'Default' }, Chip: { State: 'Off' }, FilterChip: { State: 'Off' }, Segment: { State: 'Off' }, PaymentMethod: { State: 'Selected' } };
  /** A note carries its own sign; the emoji some of the server's sentences open with would be a second one. */
  const signed = (p) => {
    const bare = typeof p.Title === 'string' ? p.Title.replace(/^(?:\p{Extended_Pictographic}|\uFE0F|\u200D|\s)+/u, '') : '';
    return bare ? Object.assign({}, p, { Title: bare }) : p;
  };
  Object.keys(VARIANTS).forEach((name) => {
    const draw = JK.C && JK.C[name]; if (typeof draw !== 'function') return;
    const props = Object.keys(VARIANTS[name]);
    JK.C[name] = (p) => { p = p || {}; if (name === 'Note') p = signed(p); return draw(p).replace(/^<\w+/, m => m + props.map(k => ' data-' + k.toLowerCase() + '="' + (p[k] || VARIANTS[name][k]) + '"').join('')); };
  });

  /* ── the sky moves a little slower than the page ────────────────── */
  let ticking = false;
  const still = () => window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (window.addEventListener) window.addEventListener('scroll', () => {
    if (ticking || !window.requestAnimationFrame) return;
    ticking = true;
    window.requestAnimationFrame(() => {
      ticking = false;
      const sky = document.querySelector('.jk-sky');
      if (sky && window.scrollY < 420 && !still()) sky.style.setProperty('--sy', Math.round(window.scrollY) + 'px');
    });
  }, { passive: true });

  /** Telegram's own bar takes the colour of what is under it. */
  JK.bar = (sky) => {
    const tg = JK.tg; if (!tg || !tg.setHeaderColor) return;
    const dark = document.documentElement.getAttribute('data-theme') === 'dark';
    const own = sky && sky.getAttribute('data-bar');
    let c = own || (sky ? (dark ? '#2a1864' : '#43249a') : getComputedStyle(document.documentElement).getPropertyValue('--jk-canvas').trim());
    if (own && dark) c = '#' + [1, 3, 5].map(i => Math.round(parseInt(c.slice(i, i + 2), 16) * .72).toString(16).padStart(2, '0')).join('');
    try { tg.setHeaderColor(c); } catch (e) { /* older clients take only their own names */ }
  };

  /* ── a good moment ──────────────────────────────────────────────── */
  /** Confetti once, over everything, gone in two seconds: a purchase delivered, a prize won. Never for a routine step. */
  JK.celebrate = () => {
    if (still() || !document.body || document.getElementById('jk-party')) return;
    const box = document.createElement('div'); box.id = 'jk-party'; box.setAttribute('aria-hidden', 'true');
    const colours = ['#6554D8', '#F2B94A', '#5DC69F', '#EE8C74', '#B7A3EC', '#FFDC8C'];
    box.innerHTML = Array.from({ length: 44 }, (_, i) => {
      const a = (i * 137.5) * Math.PI / 180, r = 90 + (i * 47) % 150;
      return '<i style="--x:' + Math.round(Math.cos(a) * r) + 'px;--y:' + Math.round(Math.sin(a) * r * .8 - 150) + 'px;--r:' + (i * 83 % 720 - 360) + 'deg;background:' + colours[i % 6] + ';animation-delay:' + (i % 7) * 18 + 'ms' + (i % 3 ? '' : ';border-radius:50%;width:8px;height:8px') + '"></i>';
    }).join('');
    document.body.appendChild(box);
    setTimeout(() => box.remove(), 2200);
  };
})();
