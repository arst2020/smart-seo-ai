// Smart SEO AI for Search Console 2 — on search.google.com/search-console pages.
// Reads the page only to know the property, the date range and which rows are shown; adds a toolbar, badges,
// chart markers and a panel. It never clicks, pages through or downloads from Search Console: all data comes
// from the user's own WordPress site (Smart SEO AI plugin, read-only Search Console API connection).
(() => {
  if (!location.pathname.includes('search-console')) return;
  const J = self.SSAIJ;
  const FA = (n) => Number(n).toLocaleString('fa-IR');
  const SIGN = (n) => (n > 0 ? '+' : '') + FA(n);
  const FLAG = {
    near: { t: 'فرصت صفحه اول', c: 'near', h: 'رتبه ۸ تا ۲۰ با نمایش زیاد؛ با کمی بهبود (لینک داخلی، به‌روزرسانی محتوا، عنوان بهتر) به صفحه اول می‌رسد.' },
    top3: { t: 'نزدیک سه رتبه اول', c: 'top3', h: 'رتبه ۴ تا ۸؛ سه نتیجه اول بیشتر کلیک‌ها را می‌گیرند، پس هر رتبه بالاتر این‌جا کلیک زیادی اضافه می‌کند.' },
    ctr: { t: 'CTR کم', c: 'ctr', h: 'نرخ کلیک کمتر از نصف حد معمول این رتبه؛ عنوان و توضیحات متا را جذاب‌تر کنید یا ببینید نتیجه ویژه‌ای کلیک‌ها را می‌گیرد.' },
    missing: { t: 'کلمه در صفحه نیست', c: 'miss', h: 'گوگل این صفحه را برای این جستجو نشان می‌دهد ولی همه کلمه‌های جستجو در متن یا عنوان صفحه نیامده؛ اضافه کردنشان معمولاً سریع‌ترین راه بالا رفتن است.' },
    cannibal: { t: 'چند صفحه', c: 'can', h: 'چند صفحه سایت روی همین جستجو نمایش می‌گیرند و با هم رقابت می‌کنند؛ یکی را صفحه اصلی کنید و بقیه را به آن لینک دهید یا ادغام کنید.' },
    noleads: { t: 'بازدید بدون تماس', c: 'nolead', h: 'این صفحه‌ها از گوگل کلیک می‌گیرند ولی هیچ تماس، نوبت یا فرمی از آن‌ها ثبت نشده؛ با نرخ تماس بقیه سایت، باید چند تماس می‌آوردند. یک کادر «نوبت بگیرید / تماس» با شماره و دکمه واتس‌اپ آخر متن (و وسط متن‌های بلند) بگذارید و به صفحه خدمت مرتبط لینک بدهید.', page: true },
  };
  const npath = (u) => { let p = u; try { p = decodeURI(u); } catch (e) { /* keep */ } p = p.replace(/^https?:\/\/[^/]+/, '').split(/[?#]/)[0].toLowerCase().replace(/^\/+|\/+$/g, ''); return '/' + p; };
  const WHY = {
    new: 'جستجوی تازه', gone: 'دیگر نمایش ندارد', rank_down: 'رتبه افت کرد', rank_up: 'رتبه بهتر شد',
    demand_down: 'جستجوی مردم کمتر شد (رتبه تقریباً ثابت)', demand_up: 'جستجوی مردم بیشتر شد', ctr_down: 'نرخ کلیک کم شد (عنوان یا نتایج ویژه)', ctr_up: 'نرخ کلیک بهتر شد', '': '',
  };
  const S = { prop: '', range: null, hello: null, ins: null, cmp: {}, tl: null, pages: {}, asked: new Set(), err: '', nosite: false, mode: 'opps', sub: 'near', dim: 'query', overlay: true };

  /* ---------------------------------------------------------- page state */

  const qp = () => new URLSearchParams(location.search);
  const property = () => { const p = qp().get('resource_id'); return p ? decodeURIComponent(p) : ''; };
  function range() {
    const q = qp();
    const s = q.get('start_date'); const e = q.get('end_date');
    const f = (x) => `${x.slice(0, 4)}-${x.slice(4, 6)}-${x.slice(6, 8)}`;
    if (s && e && /^\d{8}$/.test(s) && /^\d{8}$/.test(e)) return { from: f(s), to: f(e), custom: true };
    const to = J.add(J.iso(new Date()), -2); // Search Console data is about two days behind.
    let n = parseInt(q.get('num_of_days') || '', 10);
    const m = parseInt(q.get('num_of_months') || '', 10);
    if (!n) n = m ? Math.round(m * 30.4) : 90;
    if (n < 2) n = 1;
    return { from: J.add(to, -(n - 1)), to, custom: false };
  }
  const pageFilter = () => { const p = qp().get('page'); return p && p.startsWith('!') ? p.slice(1) : ''; };
  const send = (msg) => new Promise((res) => {
    try { chrome.runtime.sendMessage(msg, (r) => res(r || { error: chrome.runtime.lastError ? chrome.runtime.lastError.message : 'پاسخی نیامد' })); } catch (e) { res({ error: 'افزونه به‌روز شد؛ صفحه را رفرش کنید.' }); }
  });
  const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined) e.textContent = text; return e; };
  const btn = (text, cls, fn) => { const b = el('button', cls || 'ssai-x-b', text); b.type = 'button'; b.addEventListener('click', (e) => { e.preventDefault(); e.stopPropagation(); fn(e); }); return b; };
  const pathOf = (u) => { let p = u; try { p = decodeURI(u); } catch (e) { /* keep */ } return p.replace(/^https?:\/\/[^/]+/, '') || '/'; };
  const link = (u) => { const a = el('a', '', pathOf(u)); a.href = u; a.target = '_blank'; a.rel = 'noopener'; a.dir = 'ltr'; const b = document.createElement('bdi'); b.append(a); return b; };

  /* ---------------------------------------------------------- toolbar */

  let bar; let pop; let panel; let body;
  // Text of the element itself (its own text nodes), so "Add filter" next to an icon inside a button still matches.
  const own = (x) => { let t = ''; x.childNodes.forEach((n) => { if (n.nodeType === 3) t += n.textContent; }); return t.replace(/\s+/g, ' ').trim(); };
  const ANCHOR = /^(Add filter|Reset filters|24 hours|7 days|28 days|3 months|More|Search type: .*|افزودن فیلتر|بازنشانی فیلترها|۲۴ ساعت|۷ روز|۲۸ روز|۳ ماه|نوع جستجو: .*)$/;
  function filterRow() {
    const cand = [...document.querySelectorAll('button,span,div,a,label')].filter((x) => !x.closest('.ssai-x-bar,.ssai-x-panel,.ssai-x-pop') && ANCHOR.test(own(x)));
    let best = null;
    for (const c of cand) {
      let n = c;
      for (let i = 0; i < 10 && n; i += 1) {
        n = n.parentElement;
        if (!n || n === document.body) break;
        if (n.offsetWidth > 600 && n.offsetHeight > 30 && n.offsetHeight < 160) {
          // The row holding the most of these chips is the filter row.
          const hits = cand.filter((x) => n.contains(x)).length;
          if (hits >= 2 && (!best || hits > best.hits)) best = { n, hits };
          break;
        }
      }
    }
    return best ? best.n : null;
  }
  function ensureBar() {
    if (bar && document.contains(bar)) return;
    let row = filterRow();
    let where = 'afterend';
    if (!row) {
      // Fallback: just above the cards with the totals.
      const t = [...document.querySelectorAll('div,span,label')].find((x) => /^(Total clicks|مجموع کلیک‌ها|کل کلیک‌ها)$/.test(own(x)));
      for (let n = t; n && n !== document.body; n = n.parentElement) { if (n.offsetWidth > 600) { row = n; where = 'beforebegin'; break; } }
    }
    if (!row) return;
    bar = el('div', 'ssai-x-bar');
    bar.dir = 'rtl';
    row.insertAdjacentElement(where, bar);
    drawBar();
  }
  function drawBar() {
    if (!bar) return;
    bar.textContent = '';
    const r = S.range || range();
    bar.append(el('span', 'ssai-x-logo', 'Smart SEO AI'), btn('📅 ' + J.fa(r.from) + ' تا ' + J.fa(r.to), 'ssai-x-chip ssai-x-date', (e) => openDate(e.currentTarget)));
    const c = S.ins ? S.ins.counts : null;
    const menu = (label, items) => btn(label + ' ▾', 'ssai-x-chip', (e) => openMenu(e.currentTarget, items));
    bar.append(menu('فرصت‌ها' + (c ? ' (' + FA(c.near + c.top3 + c.ctr + c.missing + (c.noleads || 0)) + ')' : ''), [
      ['near', 'فرصت صفحه اول', 'رتبه ۸ تا ۲۰، به ترتیب نمایش'],
      ['top3', 'نزدیک سه رتبه اول', 'رتبه ۴ تا ۸'],
      ['ctr', 'نرخ کلیک پایین', 'کمتر از نصف حد معمول رتبه'],
      ['missing', 'کلمه در صفحه نیست', 'کلمه‌های جستجو در عنوان یا متن صفحه نیامده'],
      ['cannibal', 'رقابت چند صفحه', 'چند صفحه روی یک جستجو'],
      ['noleads', 'بازدید بدون تماس', 'صفحه‌هایی که کلیک گوگل دارند ولی تماس نه'],
    ].map(([k, t, h]) => [t + (c ? ' (' + FA(c[k] || 0) + ')' : ''), h, () => show('opps', k)])));
    bar.append(menu('برنده و بازنده', [
      ['جستجوها', 'مقایسه با دوره قبل، به ترتیب تغییر کلیک', () => show('cmp', 'query')],
      ['صفحه‌ها', 'مقایسه با دوره قبل', () => show('cmp', 'page')],
    ]));
    bar.append(btn('تغییرات و آپدیت‌ها', 'ssai-x-chip', () => show('tl')));
    const ov = btn((S.overlay ? '☑' : '☐') + ' روی نمودار', 'ssai-x-chip', () => { S.overlay = !S.overlay; chrome.storage.local.set({ overlay: S.overlay }); drawBar(); drawOverlay(); });
    ov.title = 'نشان دادن آپدیت‌های گوگل و تغییرهای شما روی نمودار سرچ کنسول';
    bar.append(ov, menu('بیشتر', [
      ['خروجی Excel (CSV)', 'جستجوهای این بازه با برچسب‌ها و تاریخ شمسی', exportCsv],
      ['دریافت دوباره', 'داده تازه از سایت', () => load(true)],
      ['تنظیمات افزونه', 'سایت‌ها و رمزها', () => send({ type: 'options' })],
    ]));
    if (S.ins && S.ins.brand) {
      const b = S.ins.brand;
      const t = el('span', 'ssai-x-brand', `برند ${FA(b.bc)} کلیک (${FA(b.share)}٪) · غیربرند ${FA(b.nc)} کلیک`);
      t.title = 'کلمه‌های برند: ' + (S.hello.brand || []).join('، ');
      bar.append(t);
    }
    if (S.err) { const e = el('span', 'ssai-x-barerr', '⚠ ' + S.err.slice(0, 90)); e.title = S.err; bar.append(e); } else if (S.nosite) bar.append(el('span', 'ssai-x-barerr', 'این ویژگی به سایتی در تنظیمات افزونه وصل نیست')); else if (!S.ins) bar.append(el('span', 'ssai-x-brand', 'در حال دریافت…'));
  }

  function closePop() { if (pop) { pop.remove(); pop = null; } }
  function place(anchor, box) {
    const r = anchor.getBoundingClientRect();
    box.style.top = (window.scrollY + r.bottom + 6) + 'px';
    box.style.left = Math.max(8, window.scrollX + r.right - 330) + 'px';
    document.body.append(box);
    pop = box;
  }
  function openMenu(anchor, items) {
    closePop();
    const box = el('div', 'ssai-x-pop'); box.dir = 'rtl';
    items.forEach(([t, h, fn]) => {
      const it = el('div', 'ssai-x-item');
      it.append(el('b', '', t), el('small', '', h));
      it.addEventListener('click', () => { closePop(); fn(); });
      box.append(it);
    });
    place(anchor, box);
  }
  function openDate(anchor) {
    closePop();
    const box = el('div', 'ssai-x-pop ssai-x-datepop'); box.dir = 'rtl';
    const today = J.add(J.iso(new Date()), -2);
    const [jy, jm] = J.toJ(today);
    const mStart = (y, m) => J.toG(y, m, 1);
    const mEnd = (y, m) => J.toG(y, m, J.monthLen(y, m));
    const prevM = jm === 1 ? [jy - 1, 12] : [jy, jm - 1];
    const q = Math.floor((jm - 1) / 3);
    const pq = q === 0 ? [jy - 1, 3] : [jy, q - 1];
    const yr = (y) => y.toLocaleString('fa-IR', { useGrouping: false });
    const presets = [
      ['۷ روز اخیر', J.add(today, -6), today], ['۲۸ روز اخیر', J.add(today, -27), today], ['۳ ماه اخیر', J.add(today, -89), today],
      ['این ماه (' + J.MONTHS[jm - 1] + ')', mStart(jy, jm), today], ['ماه قبل (' + J.MONTHS[prevM[1] - 1] + ')', mStart(...prevM), mEnd(...prevM)],
      ['این فصل', mStart(jy, q * 3 + 1), today], ['فصل قبل', mStart(pq[0], pq[1] * 3 + 1), mEnd(pq[0], pq[1] * 3 + 3)],
      ['امسال (' + yr(jy) + ')', mStart(jy, 1), today], ['سال قبل (' + yr(jy - 1) + ')', mStart(jy - 1, 1), mEnd(jy - 1, 12)],
      ['۱۲ ماه اخیر', J.add(today, -364), today], ['۱۶ ماه (بیشترین)', J.add(today, -485), today],
    ];
    const grid = el('div', 'ssai-x-presets');
    presets.forEach(([t, f, e]) => grid.append(btn(t, 'ssai-x-b', () => go(f, e))));
    box.append(el('b', '', 'بازه شمسی'), grid);
    const r = S.range || range();
    const f1 = el('input'); f1.value = J.short(r.from); f1.dir = 'ltr';
    const f2 = el('input'); f2.value = J.short(r.to); f2.dir = 'ltr';
    const row = el('div', 'ssai-x-manual');
    row.append(el('span', '', 'از'), f1, el('span', '', 'تا'), f2, btn('اعمال', 'ssai-x-b ssai-x-primary', () => {
      const a = J.parse(f1.value); const b = J.parse(f2.value);
      if (!a || !b || a > b) { f1.style.borderColor = '#dc2626'; f2.style.borderColor = '#dc2626'; return; }
      go(a, b);
    }));
    box.append(el('small', '', 'دستی (سال/ماه/روز شمسی):'), row);
    place(anchor, box);
  }
  function go(from, to) {
    closePop();
    const u = new URL(location.href);
    ['num_of_days', 'num_of_months', 'start_date', 'end_date'].forEach((k) => u.searchParams.delete(k));
    u.searchParams.set('start_date', from.replace(/-/g, ''));
    u.searchParams.set('end_date', to.replace(/-/g, ''));
    location.href = u.toString(); // Search Console opens the same report for this range.
  }
  document.addEventListener('click', (e) => { if (pop && !pop.contains(e.target) && !(e.target.closest && e.target.closest('.ssai-x-bar'))) closePop(); }, true);

  /* ---------------------------------------------------------- panel */

  function buildPanel() {
    const fab = btn('SEO', 'ssai-x-fab', () => panel.classList.toggle('ssai-x-open'));
    fab.title = 'Smart SEO AI';
    panel = el('div', 'ssai-x-panel'); panel.dir = 'rtl';
    const head = el('div', 'ssai-x-head');
    head.append(el('strong', '', 'Smart SEO AI ' + chrome.runtime.getManifest().version), btn('✕', 'ssai-x-link', () => panel.classList.remove('ssai-x-open')));
    const tabs = el('div', 'ssai-x-tabs');
    [['opps', 'فرصت‌ها'], ['cmp', 'برنده و بازنده'], ['tl', 'تغییرات']].forEach(([m, t]) => tabs.append(btn(t, 'ssai-x-tab', () => show(m))));
    body = el('div', 'ssai-x-body');
    panel.append(head, tabs, body);
    document.body.append(fab, panel);
  }
  function show(mode, sub) {
    S.mode = mode;
    if (mode === 'opps' && sub) S.sub = sub;
    if (mode === 'cmp') { if (sub) S.dim = sub; if (S.range) loadCmp(); }
    if (mode === 'tl' && S.range) loadTl();
    panel.classList.add('ssai-x-open');
    render();
  }

  function render() {
    if (!body) return;
    panel.querySelectorAll('.ssai-x-tab').forEach((t, i) => t.classList.toggle('ssai-x-on', ['opps', 'cmp', 'tl'][i] === S.mode));
    body.textContent = '';
    if (S.nosite) {
      body.append(el('p', '', 'این ویژگی سرچ کنسول (' + S.prop + ') به هیچ سایتی در تنظیمات افزونه وصل نیست.'), btn('افزودن سایت', 'ssai-x-b ssai-x-primary', () => send({ type: 'options' })));
      return;
    }
    if (S.err) { body.append(el('p', 'ssai-x-err', S.err), btn('دوباره امتحان کن', 'ssai-x-b ssai-x-primary', () => load(true))); return; }
    if (!S.ins) { body.append(el('p', '', 'در حال دریافت از سایت…')); return; }
    body.append(el('p', 'ssai-x-meta', `${S.hello.name || ''} (افزونه وردپرس ${S.hello.version || '?'}) — ${J.fa(S.range.from)} تا ${J.fa(S.range.to)}`));
    if (S.hello.version && S.hello.version.localeCompare('3.9.0', undefined, { numeric: true }) < 0) body.append(el('p', 'ssai-x-err', 'Smart SEO AI روی سایت ' + S.hello.version + ' است؛ برای برنده و بازنده، تغییرات و آپدیت‌ها، علامت‌های نمودار و «درستش کن» نسخه 3.9.0 لازم است.'));
    if (S.ins.stale) body.append(el('p', 'ssai-x-err', 'دریافت تازه ناموفق بود؛ آخرین داده ذخیره‌شده. خطا: ' + S.ins.stale.error));
    if (S.mode === 'opps') renderOpps();
    if (S.mode === 'cmp') renderCmp();
    if (S.mode === 'tl') renderTl();
  }

  function renderOpps() {
    const pf = pageFilter();
    if (pf && S.pages[pf]) body.append(pageBox(pf, S.pages[pf]));
    const chips = el('div', 'ssai-x-chips');
    Object.keys(FLAG).forEach((k) => chips.append(btn(FLAG[k].t + ' ' + FA(S.ins.counts[k] || 0), 'ssai-x-chip ssai-x-' + FLAG[k].c + (S.sub === k ? ' ssai-x-on' : ''), () => { S.sub = k; render(); })));
    body.append(chips, el('p', 'ssai-x-help', FLAG[S.sub].h));
    if (S.sub === 'noleads') { renderNoLeads(); return; }
    const rows = Object.entries(S.ins.queries || {}).filter(([, v]) => v.flags.includes(S.sub)).sort((a, b) => b[1].impressions - a[1].impressions);
    if (!rows.length) { body.append(el('p', '', 'موردی نیست.')); return; }
    const ol = el('ol', 'ssai-x-list');
    rows.slice(0, 60).forEach(([q, v]) => {
      const li = el('li');
      li.append(el('b', '', q));
      const rk = v.page_pos !== undefined && S.sub !== 'cannibal' ? v.page_pos : v.position;
      let info = ` — رتبه ${FA(rk)}، ${FA(v.impressions)} نمایش، ${FA(v.clicks)} کلیک`;
      if (S.sub === 'ctr') info = ` — رتبه ${FA(rk)}، CTR ${FA(v.ctr)}٪ (معمول ~${FA(v.expected)}٪)، ${FA(v.impressions)} نمایش`;
      li.append(document.createTextNode(info));
      if (S.sub === 'missing' && v.in) li.append(el('div', 'ssai-x-sub', `کلمه‌های جستجو: در عنوان ${FA(v.in.title)}٪ · در H1 ${FA(v.in.h1)}٪ · در متن ${FA(v.in.body)}٪`));
      const ul = el('ul', 'ssai-x-pages');
      (S.sub === 'cannibal' ? v.pages : v.pages.slice(0, 1)).forEach((p) => {
        const pl = el('li');
        pl.append(document.createTextNode(`رتبه ${FA(p.position)}، ${FA(p.impressions)} نمایش: `), link(p.url));
        ul.append(pl);
      });
      li.append(ul);
      if (S.sub === 'cannibal' && v.main) {
        const tip = el('div', 'ssai-x-tip');
        tip.append(document.createTextNode('پیشنهاد: صفحه اصلی این جستجو '), link(v.main), document.createTextNode(' باشد (بیشترین کلیک). از صفحه‌های دیگر با متن «' + q + '» به آن لینک بدهید و همین عبارت را در عنوان آن‌ها تکرار نکنید؛ اگر محتوایشان تقریباً یکی است، ادغام و ریدایرکت کنید.'));
        li.append(tip);
      }
      if (v.pages[0] && S.sub !== 'cannibal') {
        const out = el('div', 'ssai-x-fix');
        li.append(btn('✨ درستش کن', 'ssai-x-b ssai-x-small', () => fix(v.pages[0].url, q, out)), out);
      }
      ol.append(li);
    });
    body.append(ol);
    if (rows.length > 60) body.append(el('p', 'ssai-x-help', `و ${FA(rows.length - 60)} مورد دیگر (همه در خروجی Excel).`));
  }

  function renderNoLeads() {
    const n = S.ins.noleads;
    if (!n) { body.append(el('p', 'ssai-x-help', 'بخش اختیاری «تماس و نوبت» در افزونه وردپرس خاموش است (تنظیمات بیشتر › بخش‌های اختیاری). بدون آن تعداد تماس هر صفحه معلوم نیست.')); return; }
    if (n.status === 'nodata') { body.append(el('p', 'ssai-x-help', 'هنوز هیچ تماسی ثبت نشده؛ چند روز بعد از روشن کردن «تماس و نوبت» دوباره ببینید.')); return; }
    if (n.status === 'short') { body.append(el('p', 'ssai-x-help', 'ثبت تماس‌ها از ' + J.fa(n.since) + ' شروع شده؛ برای این بررسی دست‌کم دو هفته داده لازم است.')); return; }
    if (n.status === 'error') { body.append(el('p', 'ssai-x-err', n.error)); return; }
    body.append(el('p', 'ssai-x-meta', `از ${J.fa(n.from)} تا ${J.fa(n.to)}: ${FA(n.google_leads)} تماس از گوگل برای ${FA(n.google_clicks)} کلیک گوگل، یعنی حدود ${FA(n.rate)} تماس برای هر ۱۰۰ کلیک.`));
    if (!n.pages.length) { body.append(el('p', '', 'صفحه پربازدیدی بدون تماس نیست.')); return; }
    const ol = el('ol', 'ssai-x-list');
    n.pages.forEach((p) => {
      const li = el('li');
      li.append(el('b', '', p.title || pathOf(p.url)), document.createTextNode(` — ${FA(p.clicks)} کلیک گوگل، ${FA(p.impr)} نمایش، ۰ تماس` + (p.expected ? ` (انتظار ~${FA(p.expected)})` : '')));
      const d = el('div', 'ssai-x-sub'); d.append(link(p.url));
      if (p.edit) { const a = el('a', '', ' — ویرایش در وردپرس'); a.href = p.edit; a.target = '_blank'; d.append(a); }
      li.append(d);
      ol.append(li);
    });
    body.append(ol);
    body.append(el('p', 'ssai-x-tip', '💡 برای مقاله‌های آموزشی (مثل دندان عقل) خواننده دنبال اطلاعات است؛ یک کادر کوتاه مرتبط با همان موضوع بگذارید، مثلاً «درد دندان عقل دارید؟ معاینه و عکس OPG — نوبت بگیرید» با دکمه تماس و واتس‌اپ، و یک لینک به صفحه خدمت (کشیدن دندان عقل). همین کادر را وسط متن‌های بلند هم تکرار کنید.'));
  }

  async function fix(url, q, out) {
    out.textContent = 'در حال نوشتن پیشنهاد با هوش مصنوعی…';
    const r = await send({ type: 'fix', property: S.prop, url, query: q });
    out.textContent = '';
    if (r.error) { out.append(el('p', 'ssai-x-err', r.error)); return; }
    const d = r.data;
    const block = (label, field, list, cur) => {
      out.append(el('div', 'ssai-x-sub', label + ' فعلی: ' + (cur || '—')));
      list.forEach((t) => {
        const row = el('div', 'ssai-x-opt');
        row.append(el('span', '', t + ' '), el('small', '', '(' + FA(t.length) + ' نویسه) '));
        if (d.can && S.hello.apply) {
          row.append(btn('اعمال', 'ssai-x-b ssai-x-small ssai-x-primary', async (e) => {
            const b = e.currentTarget; b.disabled = true; b.textContent = '…';
            const a = await send({ type: 'apply', property: S.prop, post_id: d.post_id, field, value: t });
            b.textContent = a.error ? '✗ ' + a.error : '✓ اعمال شد (قابل برگشت در وردپرس)';
          }));
        }
        row.append(btn('کپی', 'ssai-x-b ssai-x-small', () => navigator.clipboard.writeText(t)));
        out.append(row);
      });
    };
    if (d.titles.length) block('عنوان سئو', 'seo_title', d.titles, d.current.seo_title);
    if (d.metas.length) block('توضیحات متا', 'meta_description', d.metas, d.current.meta_description);
    if (d.tip) out.append(el('p', 'ssai-x-tip', '💡 ' + d.tip));
    if (!d.can || !S.hello.apply) out.append(el('p', 'ssai-x-help', 'این کاربر اجازه اعمال تغییر ندارد؛ متن را کپی کنید یا در وردپرس اعمال کنید.'));
  }

  async function loadCmp(fresh) {
    const key = S.dim + S.range.from + S.range.to;
    if (S.cmp[key] && !fresh) return;
    S.cmp[key] = { loading: true };
    const r = await send({ type: 'compare', property: S.prop, from: S.range.from, to: S.range.to, dim: S.dim, fresh: !!fresh });
    S.cmp[key] = r.error ? { error: r.error } : r.data;
    render();
  }
  function renderCmp() {
    const sw = el('div', 'ssai-x-chips');
    [['query', 'جستجوها'], ['page', 'صفحه‌ها']].forEach(([d, t]) => sw.append(btn(t, 'ssai-x-chip' + (S.dim === d ? ' ssai-x-on' : ''), () => { S.dim = d; loadCmp(); render(); })));
    body.append(sw);
    const c = S.cmp[S.dim + S.range.from + S.range.to];
    if (!c || c.loading) { body.append(el('p', '', 'در حال مقایسه…')); return; }
    if (c.error) { body.append(el('p', 'ssai-x-err', c.error)); return; }
    const pct = (a, b) => (b ? ' (' + SIGN(Math.round((a - b) / b * 100)) + '٪)' : '');
    body.append(el('p', 'ssai-x-meta', `در برابر ${J.fa(c.pfrom)} تا ${J.fa(c.pto)}: کلیک ${FA(c.total.clicks[0])} در برابر ${FA(c.total.clicks[1])}${pct(c.total.clicks[0], c.total.clicks[1])} · نمایش ${FA(c.total.impr[0])} در برابر ${FA(c.total.impr[1])}${pct(c.total.impr[0], c.total.impr[1])}`));
    const list = (title, rows, cls) => {
      const box = el('details', 'ssai-x-sec'); box.open = true;
      box.append(el('summary', cls, title + ' (' + FA(rows.length) + ')'));
      const ol = el('ol', 'ssai-x-list');
      rows.slice(0, 40).forEach((x) => {
        const li = el('li');
        li.append(S.dim === 'page' ? link(x.key) : el('b', '', x.key));
        li.append(document.createTextNode(` — کلیک ${FA(x.clicks[1])} ← ${FA(x.clicks[0])} (${SIGN(x.clicks[0] - x.clicks[1])})، رتبه ${x.pos[1] ? FA(x.pos[1]) : '—'} ← ${x.pos[0] ? FA(x.pos[0]) : '—'}`));
        if (WHY[x.why]) li.append(el('div', 'ssai-x-sub', WHY[x.why]));
        ol.append(li);
      });
      box.append(ol);
      body.append(box);
    };
    list('بازنده‌ها', c.losers, 'ssai-x-red');
    list('برنده‌ها', c.winners, 'ssai-x-green');
  }

  async function loadTl(fresh) {
    const key = S.range.from + S.range.to;
    if (S.tl && !fresh && S.tl.key === key) return;
    S.tl = { key, loading: true };
    const r = await send({ type: 'timeline', property: S.prop, from: S.range.from, to: S.range.to, fresh: !!fresh });
    S.tl = Object.assign({ key }, r.error ? { error: r.error } : r.data);
    if (S.mode === 'tl') render();
    drawOverlay();
  }
  function renderTl() {
    const t = S.tl;
    if (!t || t.loading) { body.append(el('p', '', 'در حال دریافت…')); return; }
    if (t.error) { body.append(el('p', 'ssai-x-err', t.error)); return; }
    body.append(el('h4', '', 'آپدیت‌های گوگل در این بازه'));
    if (!t.updates.length) body.append(el('p', 'ssai-x-help', 'آپدیت رتبه‌بندی ثبت‌شده‌ای در این بازه نیست.'));
    const u = el('ul', 'ssai-x-list');
    t.updates.forEach((x) => u.append(el('li', '', `${x.title} — ${J.fa(x.date)}${x.end ? ' تا ' + J.fa(x.end) : ' (در حال اجرا)'}`)));
    body.append(u, el('h4', '', 'تغییرهای شما (Smart SEO AI)'));
    if (!t.changes.length) body.append(el('p', 'ssai-x-help', 'در این بازه تغییری از طریق Smart SEO AI اعمال نشده.'));
    const c = el('ul', 'ssai-x-list');
    t.changes.forEach((x) => { const li = el('li'); li.append(document.createTextNode(`${J.fa(x.date)} — ${x.field}: `), link(x.url)); if (x.new) li.append(el('div', 'ssai-x-sub', x.new)); c.append(li); });
    body.append(c, el('p', 'ssai-x-help', 'با «روی نمودار» در نوار بالا، همین‌ها روی نمودار سرچ کنسول علامت می‌خورند.'));
  }

  function pageBox(url, p) {
    const box = el('div', 'ssai-x-pagebox');
    box.append(el('b', '', p.title || pathOf(url)), el('div', '', badgeText(p)));
    if (p.report) { const a = el('a', '', 'گزارش کامل در وردپرس'); a.href = p.report; a.target = '_blank'; box.append(a); }
    return box;
  }

  /* ---------------------------------------------------------- chart markers */

  let ovl;
  function chartAxis() {
    for (const svg of document.querySelectorAll('svg')) {
      if (svg.closest('.ssai-x-ovl')) continue;
      const labels = [...svg.querySelectorAll('text')].map((t) => {
        const m = t.textContent.trim().match(/^(\d{1,2})\/(\d{1,2})\/(\d{2,4})$/);
        if (!m) return null;
        const y = m[3].length === 2 ? 2000 + +m[3] : +m[3];
        const r = t.getBoundingClientRect();
        return { iso: `${y}-${String(m[1]).padStart(2, '0')}-${String(m[2]).padStart(2, '0')}`, x: r.left + r.width / 2 };
      }).filter(Boolean);
      if (labels.length >= 3) {
        const a = labels[0]; const b = labels[labels.length - 1];
        const per = (b.x - a.x) / (J.days(a.iso, b.iso) - 1);
        if (per > 0) return { svg, a, per };
      }
    }
    return null;
  }
  function drawOverlay() {
    if (ovl) { ovl.remove(); ovl = null; }
    if (!S.overlay || !S.tl || S.tl.loading || S.tl.error) return;
    const ax = chartAxis();
    if (!ax) return;
    const sr = ax.svg.getBoundingClientRect();
    const host = ax.svg.parentElement;
    if (getComputedStyle(host).position === 'static') host.style.position = 'relative';
    const hr = host.getBoundingClientRect();
    ovl = el('div', 'ssai-x-ovl');
    Object.assign(ovl.style, { left: (sr.left - hr.left) + 'px', top: (sr.top - hr.top) + 'px', width: sr.width + 'px', height: Math.max(40, sr.height - 30) + 'px' });
    const X = (iso) => ax.a.x + (J.days(ax.a.iso, iso) - 1) * ax.per - sr.left;
    const clamp = (x) => Math.max(0, Math.min(sr.width, x));
    S.tl.updates.forEach((u) => {
      const x1 = clamp(X(u.date) - ax.per / 2); const x2 = clamp(X(u.end || S.range.to) + ax.per / 2);
      if (x2 - x1 < 1) return;
      const band = el('div', 'ssai-x-band'); Object.assign(band.style, { left: x1 + 'px', width: (x2 - x1) + 'px' });
      const g = el('span', 'ssai-x-g', 'G'); g.title = `${u.title}\n${J.fa(u.date)}${u.end ? ' تا ' + J.fa(u.end) : ' (در حال اجرا)'}`;
      band.append(g); ovl.append(band);
    });
    // Changes: days closer than ~30px are drawn as one marker (with the number of changes), so busy weeks stay readable.
    const days = {};
    S.tl.changes.forEach((c) => { (days[c.date] = days[c.date] || []).push(c); });
    const groups = [];
    Object.keys(days).sort().forEach((d) => {
      const x = X(d);
      if (x < 0 || x > sr.width) return;
      const g = groups[groups.length - 1];
      if (g && x - g.x1 < 30) { g.days.push(d); g.list.push(...days[d]); g.x1 = x; } else groups.push({ x0: x, x1: x, days: [d], list: [...days[d]] });
    });
    groups.forEach((g) => {
      const ln = el('div', 'ssai-x-chg' + (g.days.length > 1 ? ' ssai-x-chgs' : ''));
      ln.style.left = g.x0 + 'px';
      if (g.days.length > 1) ln.style.width = Math.max(2, g.x1 - g.x0) + 'px';
      const m = el('span', 'ssai-x-pen', '✎' + (g.list.length > 1 ? FA(g.list.length) : ''));
      const when = g.days.length > 1 ? J.fa(g.days[0]) + ' تا ' + J.fa(g.days[g.days.length - 1]) : J.fa(g.days[0]);
      m.title = when + ' — ' + FA(g.list.length) + ' تغییر\n' + g.list.slice(0, 10).map((c) => `${c.field}: ${c.title}`).join('\n') + (g.list.length > 10 ? '\n…' : '') + '\n(کلیک: فهرست کامل)';
      m.addEventListener('click', () => show('tl'));
      ln.append(m); ovl.append(ln);
    });
    host.append(ovl);
  }

  /* ---------------------------------------------------------- inline badges */

  function badgeText(p) {
    const parts = [];
    if (p.score !== undefined && p.score !== null) parts.push('امتیاز ' + FA(p.score));
    if (p.keyword) parts.push('کلمه: ' + p.keyword.split(',')[0]);
    if (p.leads !== undefined) parts.push('تماس ' + FA(p.leads) + (p.leads ? ' (گوگل ' + FA(p.leads_google) + ')' : ''));
    if (p.ga) parts.push('Analytics: ' + FA(p.ga.organic) + ' بازدید جستجو' + (p.ga.engaged !== null ? '، درگیری ' + FA(p.ga.engaged) + '٪' : '') + (p.ga.key ? '، ' + FA(p.ga.key) + ' رویداد کلیدی' : ''));
    if (!p.post_id) parts.push('صفحه در وردپرس شناسایی نشد');
    return parts.join(' · ');
  }
  // Visible text of a table cell: skips our badges and icon glyphs (Material icons are words like "launch" or
  // "content_copy" drawn with a font, and would otherwise be glued to the end of the address).
  const isIcon = (e) => e.nodeType === 1 && (e.classList.contains('ssai-x-tag') || e.getAttribute('aria-hidden') === 'true' || /^(I|SVG|MAT-ICON)$/i.test(e.tagName) || /icon|material|symbol/i.test(e.className && e.className.baseVal !== undefined ? e.className.baseVal : e.className || '') || /Material|Google Symbols|Icons/i.test(getComputedStyle(e).fontFamily));
  const ownText = (c) => {
    let t = '';
    const walk = (n) => { n.childNodes.forEach((k) => { if (k.nodeType === 3) t += k.textContent; else if (k.nodeType === 1 && !isIcon(k)) walk(k); }); };
    walk(c);
    t = t.replace(/\s+/g, ' ').trim();
    const u = t.match(/^https?:\/\/\S+/);
    return u ? u[0].replace(/(launch|open_in_new|content_copy|filter_alt|more_vert)+$/, '') : t;
  };
  function decorate() {
    if (!S.ins) return;
    const q = S.ins.queries || {};
    const want = [];
    document.querySelectorAll('td, [role="gridcell"], [role="cell"]').forEach((c) => {
      if (c.closest('.ssai-x-panel,.ssai-x-bar,.ssai-x-pop')) return;
      const t = ownText(c);
      if (!t || t.length > 300 || c.dataset.ssaiX === t) return;
      c.querySelectorAll(':scope > .ssai-x-tag').forEach((x) => x.remove());
      c.dataset.ssaiX = t;
      if (q[t] && q[t].flags.length) {
        const v = q[t];
        v.flags.forEach((f) => {
          const tag = el('span', 'ssai-x-tag ssai-x-' + FLAG[f].c, f === 'ctr' ? `CTR کم (${FA(v.ctr)}٪ از ~${FA(v.expected)}٪)` : f === 'cannibal' ? FA(v.pages.length) + ' صفحه' : FLAG[f].t + (v.page_pos !== undefined ? ' (' + FA(v.page_pos) + ')' : ''));
          tag.title = FLAG[f].h + (f === 'cannibal' ? '\n' + v.pages.map((p) => pathOf(p.url)).join('\n') : '') + (f === 'missing' && v.in ? `\nدر عنوان ${v.in.title}٪، در متن ${v.in.body}٪ کلمه‌ها` : '') + '\n(کلیک: فهرست و «درستش کن»)';
          tag.addEventListener('click', (e) => { e.stopPropagation(); e.preventDefault(); show('opps', f); });
          c.append(tag);
        });
      } else if (/^https?:\/\//.test(t)) {
        if (S.pages[t]) addPageTag(c, S.pages[t]);
        else if (!S.asked.has(t)) want.push(t);
        const nl = S.ins.noleads && S.ins.noleads.pages ? S.ins.noleads.pages.find((p) => p.path === npath(t)) : null;
        if (nl) {
          const tag = el('span', 'ssai-x-tag ssai-x-nolead', 'بازدید بدون تماس' + (nl.expected ? ' (انتظار ~' + FA(nl.expected) + ')' : ''));
          tag.title = FLAG.noleads.h + '\n(کلیک: فهرست کامل)';
          tag.addEventListener('click', (e) => { e.stopPropagation(); e.preventDefault(); show('opps', 'noleads'); });
          c.append(tag);
        }
      }
    });
    const pf = pageFilter();
    if (pf && !S.pages[pf] && !S.asked.has(pf)) want.push(pf);
    if (want.length) askPages([...new Set(want)]);
  }
  function addPageTag(c, p) {
    const tag = el('span', 'ssai-x-tag ssai-x-page', badgeText(p));
    if (p.report) { tag.title = 'باز کردن گزارش Smart SEO AI'; tag.addEventListener('click', (e) => { e.stopPropagation(); e.preventDefault(); window.open(p.report, '_blank'); }); }
    c.append(tag);
  }
  let pending = false;
  async function askPages(urls) {
    urls.forEach((u) => S.asked.add(u));
    if (pending) return;
    pending = true;
    const r = await send({ type: 'pages', property: S.prop, urls });
    pending = false;
    if (r && r.data && r.data.pages) {
      Object.assign(S.pages, r.data.pages);
      document.querySelectorAll('[data-ssai-x]').forEach((c) => { if (/^https?:\/\//.test(c.dataset.ssaiX)) delete c.dataset.ssaiX; });
      decorate();
      if (pageFilter() && S.mode === 'opps') render();
    }
  }

  /* ---------------------------------------------------------- export */

  function exportCsv() {
    if (!S.ins) return;
    const esc = (v) => '"' + String(v).replace(/"/g, '""') + '"';
    const lines = [['بازه', J.short(S.range.from) + ' تا ' + J.short(S.range.to)].map(esc).join(','), '',
      ['جستجو', 'کلیک', 'نمایش', 'CTR ٪', 'رتبه', 'برچسب‌ها', 'صفحه اصلی'].map(esc).join(',')];
    Object.entries(S.ins.queries).forEach(([q, v]) => lines.push([q, v.clicks, v.impressions, v.ctr, v.position, v.flags.map((f) => FLAG[f].t).join(' | '), v.pages[0] ? pathOf(v.pages[0].url) : ''].map(esc).join(',')));
    const a = el('a');
    a.href = URL.createObjectURL(new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' }));
    a.download = `search-console-${J.short(S.range.from).replace(/\//g, '-')}-${J.short(S.range.to).replace(/\//g, '-')}.csv`;
    document.body.append(a); a.click(); a.remove();
  }

  /* ---------------------------------------------------------- load */

  function brandSplit() {
    const nz = (s) => s.toLowerCase().replace(/ي/g, 'ی').replace(/ك/g, 'ک');
    const terms = (S.hello.brand || []).map(nz);
    if (!terms.length) return null;
    let bc = 0; let nc = 0;
    Object.entries(S.ins.queries).forEach(([q, v]) => { if (terms.some((t) => nz(q).includes(t))) bc += v.clicks; else nc += v.clicks; });
    return { bc, nc, share: bc + nc ? Math.round(bc / (bc + nc) * 100) : 0 };
  }

  async function load(fresh) {
    S.prop = property();
    S.range = range();
    S.ins = null; S.err = ''; S.nosite = false; S.tl = null; S.cmp = {};
    drawBar(); render();
    if (!S.prop) return;
    const h = await send({ type: 'hello', property: S.prop });
    if (h.nosite) { S.nosite = true; drawBar(); return render(); }
    if (h.error) { S.err = h.error; drawBar(); return render(); }
    S.hello = h.data;
    if (!h.data.gsc) { S.err = 'سرچ کنسول در افزونه وردپرس این سایت وصل نیست.'; drawBar(); return render(); }
    const r = await send({ type: 'insights', property: S.prop, from: S.range.from, to: S.range.to, fresh: !!fresh });
    if (r.error) { S.err = r.error; drawBar(); return render(); }
    S.ins = r.data;
    S.ins.brand = brandSplit();
    document.querySelectorAll('[data-ssai-x]').forEach((c) => delete c.dataset.ssaiX);
    drawBar(); render(); decorate();
    if (S.mode === 'cmp') loadCmp(fresh);
    loadTl(fresh);
  }

  buildPanel();
  chrome.storage.local.get('overlay', (o) => { if (o && o.overlay === false) S.overlay = false; });
  let lastKey = ''; let timer = 0; let ovTimer = 0;
  const tick = () => {
    ensureBar();
    const key = property() + '|' + JSON.stringify(range());
    if (key !== lastKey) { lastKey = key; load(false); return; }
    decorate();
    if (S.overlay && S.tl && !S.tl.loading && (!ovl || !document.contains(ovl))) drawOverlay();
  };
  new MutationObserver((muts) => {
    if (muts.every((m) => m.target.closest && m.target.closest('.ssai-x-panel,.ssai-x-bar,.ssai-x-pop,.ssai-x-ovl'))) return;
    clearTimeout(timer); timer = setTimeout(tick, 400);
  }).observe(document.body, { childList: true, subtree: true, characterData: true });
  window.addEventListener('resize', () => { clearTimeout(ovTimer); ovTimer = setTimeout(drawOverlay, 300); });
  tick();
})();
