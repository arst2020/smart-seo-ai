// Smart SEO AI for Search Console — on search.google.com/search-console pages.
// Reads only what is on the screen to know which property, dates and rows are shown; adds badges and a panel.
// It never clicks, pages through or downloads anything from Search Console.
(() => {
  if (!location.pathname.includes('search-console')) return;

  const FA = (n) => Number(n).toLocaleString('fa-IR');
  const FLAG = {
    near: { t: 'نزدیک صفحه اول', c: 'near', h: 'رتبه ۸ تا ۲۰ با نمایش زیاد؛ کمی بهبود (لینک داخلی، به‌روزرسانی، عنوان بهتر) آن را به صفحه اول می‌برد.' },
    ctr: { t: 'CTR کم', c: 'ctr', h: 'نرخ کلیک کمتر از نصف حد معمول این رتبه؛ عنوان و توضیحات متا را جذاب‌تر کنید یا ببینید نتیجه ویژه‌ای کلیک‌ها را می‌گیرد.' },
    cannibal: { t: 'چند صفحه', c: 'can', h: 'چند صفحه سایت روی همین جستجو نمایش می‌گیرند و با هم رقابت می‌کنند؛ یکی را صفحه اصلی کنید و بقیه را به آن لینک دهید یا ادغام کنید.' },
  };
  const state = { prop: '', days: 0, ins: null, hello: null, pages: {}, asked: new Set(), err: '', nosite: false };

  function property() {
    const p = new URLSearchParams(location.search).get('resource_id');
    return p ? decodeURIComponent(p) : '';
  }
  function days() {
    const q = new URLSearchParams(location.search);
    const n = parseInt(q.get('num_of_days') || '', 10);
    if (n) return n;
    const m = parseInt(q.get('num_of_months') || '', 10);
    return m ? m * 30 : 90; // Search Console's default range is 3 months.
  }
  function pageFilter() {
    const p = new URLSearchParams(location.search).get('page');
    return p && p.startsWith('!') ? p.slice(1) : '';
  }
  const send = (msg) => new Promise((res) => {
    try { chrome.runtime.sendMessage(msg, (r) => res(r || { error: chrome.runtime.lastError ? chrome.runtime.lastError.message : 'no answer' })); } catch (e) { res({ error: e.message }); }
  });
  const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined) e.textContent = text; return e; };

  /* ---------------------------------------------------------- panel */

  let panel, body, btn;
  function build() {
    btn = el('button', 'ssai-x-fab', 'SEO');
    btn.title = 'Smart SEO AI';
    btn.addEventListener('click', () => panel.classList.toggle('ssai-x-open'));
    panel = el('div', 'ssai-x-panel');
    panel.dir = 'rtl';
    const head = el('div', 'ssai-x-head');
    head.append(el('strong', '', 'Smart SEO AI'));
    const re = el('button', 'ssai-x-link', 'دریافت دوباره');
    re.addEventListener('click', () => load(true));
    const close = el('button', 'ssai-x-link', '✕');
    close.addEventListener('click', () => panel.classList.remove('ssai-x-open'));
    head.append(re, close);
    body = el('div', 'ssai-x-body');
    panel.append(head, body);
    document.body.append(btn, panel);
  }

  function list(title, flag, rows) {
    const box = el('details', 'ssai-x-sec');
    box.open = flag === 'near';
    box.append(el('summary', '', title + ' (' + FA(rows.length) + ')'));
    box.append(el('p', 'ssai-x-help', FLAG[flag].h));
    const ol = el('ol');
    rows.slice(0, 30).forEach(([q, v]) => {
      const li = el('li');
      li.append(el('b', '', q));
      const info = flag === 'ctr'
        ? ` — رتبه ${FA(v.position)}، CTR ${FA(v.ctr)}٪ (معمول ~${FA(v.expected)}٪)، ${FA(v.impressions)} نمایش`
        : ` — رتبه ${FA(v.position)}، ${FA(v.impressions)} نمایش، ${FA(v.clicks)} کلیک`;
      li.append(document.createTextNode(info));
      if (v.pages && v.pages.length) {
        const ul = el('ul', 'ssai-x-pages');
        (flag === 'cannibal' ? v.pages : v.pages.slice(0, 1)).forEach((p) => {
          const pl = el('li');
          const a = el('a', '', decodeURI(p.url).replace(/^https?:\/\/[^/]+/, '') || '/');
          a.href = p.url; a.target = '_blank'; a.rel = 'noopener';
          pl.append(a, document.createTextNode(` — ${FA(p.impressions)} نمایش، رتبه ${FA(p.position)}`));
          ul.append(pl);
        });
        li.append(ul);
      }
      ol.append(li);
    });
    box.append(ol);
    return box;
  }

  function render() {
    if (!body) return;
    body.textContent = '';
    if (state.nosite) {
      body.append(el('p', '', 'این ویژگی سرچ کنسول (' + state.prop + ') به هیچ سایتی در تنظیمات افزونه وصل نیست.'));
      const a = el('button', 'ssai-x-btn', 'افزودن سایت');
      a.addEventListener('click', () => send({ type: 'options' }));
      body.append(a);
      return;
    }
    if (state.err) { body.append(el('p', 'ssai-x-err', state.err)); return; }
    if (!state.ins) { body.append(el('p', '', 'در حال دریافت از سایت…')); return; }
    const h = state.hello || {};
    body.append(el('p', 'ssai-x-meta', `${h.name || ''} — ${FA(state.ins.days)} روز تا ${state.ins.until} (داده از اتصال سرچ کنسول افزونه وردپرس)`));
    const q = Object.entries(state.ins.queries || {});
    const tiles = el('div', 'ssai-x-tiles');
    [['near', 'نزدیک صفحه اول'], ['ctr', 'CTR کم'], ['cannibal', 'رقابت چند صفحه']].forEach(([k, l]) => {
      const t = el('div', 'ssai-x-tile ssai-x-' + FLAG[k].c);
      t.append(el('strong', '', FA(state.ins.counts[k] || 0)), el('span', '', l));
      tiles.append(t);
    });
    body.append(tiles);
    const pf = pageFilter();
    if (pf && state.pages[pf]) body.append(pageBox(pf, state.pages[pf]));
    const by = (f) => q.filter(([, v]) => v.flags.includes(f));
    body.append(list('نزدیک صفحه اول', 'near', by('near').sort((a, b) => b[1].impressions - a[1].impressions)));
    body.append(list('CTR کمتر از حد معمول', 'ctr', by('ctr').sort((a, b) => b[1].impressions - a[1].impressions)));
    body.append(list('چند صفحه روی یک جستجو', 'cannibal', by('cannibal').sort((a, b) => b[1].impressions - a[1].impressions)));
    body.append(el('p', 'ssai-x-help', 'برچسب‌ها کنار ردیف‌های جدول «جستجوها» و «صفحه‌ها» هم نشان داده می‌شوند. «CTR معمول» تخمینی کلی است و فقط برای پیدا کردن موارد غیرعادی به کار می‌رود.'));
  }

  function pageBox(url, p) {
    const box = el('div', 'ssai-x-pagebox');
    box.append(el('b', '', p.title || decodeURI(url)));
    box.append(el('div', '', badgeText(p)));
    if (p.report) { const a = el('a', '', 'گزارش کامل در وردپرس'); a.href = p.report; a.target = '_blank'; box.append(a); }
    return box;
  }

  /* ---------------------------------------------------------- inline badges */

  function badgeText(p) {
    const parts = [];
    if (p.score !== undefined && p.score !== null) parts.push('امتیاز ' + FA(p.score));
    if (p.keyword) parts.push('کلمه: ' + p.keyword.split(',')[0]);
    if (p.leads !== undefined) parts.push('تماس ' + FA(p.leads) + (p.leads ? ' (گوگل ' + FA(p.leads_google) + ')' : ''));
    if (p.ga) parts.push('Analytics: ' + FA(p.ga.organic) + ' بازدید جستجو' + (p.ga.engaged !== null ? '، درگیری ' + FA(p.ga.engaged) + '٪' : '') + (p.ga.key ? '، ' + FA(p.ga.key) + ' رویداد کلیدی' : ''));
    if (!p.post_id) parts.push('در وردپرس پیدا نشد');
    return parts.join(' · ');
  }

  function cells() {
    return document.querySelectorAll('td, [role="gridcell"], [role="cell"]');
  }
  function ownText(c) {
    // The cell's text without badges this extension added.
    let t = '';
    c.childNodes.forEach((n) => { if (!(n.nodeType === 1 && n.classList.contains('ssai-x-tag'))) t += n.textContent; });
    return t.trim();
  }

  function decorate() {
    if (!state.ins) return;
    const q = state.ins.queries || {};
    const want = [];
    cells().forEach((c) => {
      const t = ownText(c);
      if (!t || t.length > 300) return;
      if (c.dataset.ssaiX === t) return;
      c.querySelectorAll(':scope > .ssai-x-tag').forEach((x) => x.remove());
      c.dataset.ssaiX = t;
      if (q[t] && q[t].flags.length) {
        q[t].flags.forEach((f) => {
          const tag = el('span', 'ssai-x-tag ssai-x-' + FLAG[f].c, f === 'ctr' ? `CTR کم (${FA(q[t].ctr)}٪ از ~${FA(q[t].expected)}٪)` : f === 'cannibal' ? FA(q[t].pages.length) + ' صفحه' : FLAG[f].t);
          tag.title = FLAG[f].h + (f === 'cannibal' ? '\n' + q[t].pages.map((p) => decodeURI(p.url)).join('\n') : '');
          c.append(tag);
        });
      } else if (/^https?:\/\//.test(t)) {
        if (state.pages[t]) addPageTag(c, state.pages[t]);
        else if (!state.asked.has(t)) want.push(t);
      }
    });
    const pf = pageFilter();
    if (pf && !state.pages[pf] && !state.asked.has(pf)) want.push(pf);
    if (want.length) askPages([...new Set(want)]);
  }

  function addPageTag(c, p) {
    const tag = el('span', 'ssai-x-tag ssai-x-page', badgeText(p));
    if (p.report) { tag.title = 'باز کردن گزارش Smart SEO AI'; tag.addEventListener('click', (e) => { e.stopPropagation(); e.preventDefault(); window.open(p.report, '_blank'); }); }
    c.append(tag);
  }

  let pending = false;
  async function askPages(urls) {
    urls.forEach((u) => state.asked.add(u));
    if (pending) return;
    pending = true;
    const r = await send({ type: 'pages', property: state.prop, urls });
    pending = false;
    if (r && r.data && r.data.pages) {
      Object.assign(state.pages, r.data.pages);
      document.querySelectorAll('[data-ssai-x]').forEach((c) => { if (/^https?:\/\//.test(c.dataset.ssaiX)) delete c.dataset.ssaiX; });
      decorate();
      if (pageFilter()) render();
    }
  }

  /* ---------------------------------------------------------- load */

  async function load(fresh) {
    state.prop = property();
    state.days = days();
    state.ins = null; state.err = ''; state.nosite = false;
    if (!state.prop) { if (body) { body.textContent = ''; body.append(el('p', '', 'یک ویژگی سرچ کنسول را باز کنید.')); } return; }
    render();
    const h = await send({ type: 'hello', property: state.prop });
    if (h.nosite) { state.nosite = true; return render(); }
    if (h.error) { state.err = h.error; return render(); }
    state.hello = h.data;
    if (h.data && !h.data.gsc) { state.err = 'سرچ کنسول در افزونه وردپرس این سایت وصل نیست؛ اول آن را در Smart SEO AI › سرچ کنسول وصل کنید.'; return render(); }
    const r = await send({ type: 'insights', property: state.prop, days: state.days, fresh: !!fresh });
    if (r.error) { state.err = r.error; return render(); }
    state.ins = r.data;
    document.querySelectorAll('[data-ssai-x]').forEach((c) => delete c.dataset.ssaiX);
    render();
    decorate();
  }

  build();
  let lastKey = '';
  let timer = 0;
  const tick = () => {
    const key = property() + '|' + days();
    if (key !== lastKey) { lastKey = key; load(false); return; }
    decorate();
  };
  new MutationObserver(() => { clearTimeout(timer); timer = setTimeout(tick, 400); }).observe(document.body, { childList: true, subtree: true, characterData: true });
  tick();
})();
