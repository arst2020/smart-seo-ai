// Smart SEO AI for Search Console — service worker.
// Talks only to the user's own WordPress sites (REST API of the Smart SEO AI plugin, Application Password).
// It never calls Google: Search Console data comes from the plugin's own read-only connection.

const CACHE_MIN = 30;

function b64(s) {
  const bytes = new TextEncoder().encode(s);
  let bin = '';
  bytes.forEach((b) => { bin += String.fromCharCode(b); });
  return btoa(bin);
}

async function sites() {
  const { sites = [] } = await chrome.storage.local.get('sites');
  return sites;
}

function hostOf(u) {
  try { return new URL(u).hostname.replace(/^www\./, '').toLowerCase(); } catch (e) { return ''; }
}

// Search Console property ("sc-domain:example.com" or "https://www.example.com/") → configured site.
async function siteFor(property) {
  const p = String(property || '');
  const host = p.startsWith('sc-domain:') ? p.slice(10).toLowerCase().replace(/^www\./, '') : hostOf(p);
  if (!host) return null;
  return (await sites()).find((s) => hostOf(s.url) === host) || null;
}

async function call(site, path, opts = {}) {
  const base = site.url.replace(/\/+$/, '');
  const headers = { Authorization: 'Basic ' + b64(site.user + ':' + site.pass.replace(/\s+/g, '')), Accept: 'application/json' };
  const init = { method: opts.method || 'GET', headers, credentials: 'omit' };
  if (opts.body) { headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(opts.body); }
  const tries = [base + '/wp-json/ssai/v1/' + path, base + '/?rest_route=' + encodeURIComponent('/ssai/v1/' + path.split('?')[0]) + (path.includes('?') ? '&' + path.split('?')[1] : '')];
  let last = null;
  for (const url of tries) {
    let r;
    try { r = await fetch(url, init); } catch (e) { last = { error: 'به ' + base + ' وصل نشد (' + e.message + '). اجازه دسترسی افزونه به این سایت را در تنظیمات بدهید.' }; continue; }
    let j = null;
    try { j = await r.json(); } catch (e) { j = null; }
    if (r.ok && j) return { data: j };
    if (r.status === 404 && url === tries[0] && !(j && j.code)) { last = { error: 'not found' }; continue; }
    const code = j && j.code ? j.code : '';
    let msg = j && j.message ? j.message : 'HTTP ' + r.status;
    if (r.status === 401 || code === 'incorrect_password' || code === 'invalid_username') msg = 'نام کاربری یا Application Password درست نیست.';
    else if (r.status === 403 || code === 'rest_forbidden') msg = 'این کاربر اجازه دیدن گزارش‌های Smart SEO AI را ندارد.';
    else if (r.status === 404 && code === 'rest_no_route') msg = 'نسخه Smart SEO AI روی ' + base + ' قدیمی است؛ برای این امکان 3.9.0 یا بالاتر لازم است.';
    else if (r.status === 404) msg = j && j.message ? j.message : 'Smart SEO AI روی ' + base + ' پیدا نشد (3.9.0 یا بالاتر لازم است).';
    return { error: msg, status: r.status };
  }
  return last && last.error !== 'not found' ? last : { error: 'Smart SEO AI روی ' + base + ' پیدا نشد (3.8.0 یا بالاتر لازم است).' };
}

async function cached(key, fn) {
  const now = Date.now();
  const got = await chrome.storage.session.get(key);
  if (got[key] && got[key].exp > now) return got[key].v;
  const v = await fn();
  if (v && !v.error) await chrome.storage.session.set({ [key]: { v, exp: now + CACHE_MIN * 60000 } });
  return v;
}

chrome.runtime.onMessage.addListener((msg, sender, reply) => {
  (async () => {
    if (msg.type === 'test') return reply(await call(msg.site, 'ext/hello'));
    if (msg.type === 'options') { chrome.runtime.openOptionsPage(); return reply({ ok: true }); }
    const site = await siteFor(msg.property);
    if (!site) return reply({ nosite: true });
    if (msg.type === 'hello') return reply(Object.assign(await cached('h|' + site.url, () => call(site, 'ext/hello')), { site: site.url }));
    const iso = (d) => (/^\d{4}-\d{2}-\d{2}$/.test(d || '') ? d : '');
    if (msg.type === 'insights') {
      const from = iso(msg.from); const to = iso(msg.to);
      const q = from && to ? 'from=' + from + '&to=' + to : 'days=' + Math.max(7, Math.min(480, parseInt(msg.days, 10) || 28));
      const key = 'i|' + site.url + '|' + q;
      if (msg.fresh) await chrome.storage.session.remove(key);
      return reply(await cached(key, () => call(site, 'ext/insights?' + q)));
    }
    if (msg.type === 'compare' || msg.type === 'timeline') {
      const q = 'from=' + iso(msg.from) + '&to=' + iso(msg.to) + (msg.type === 'compare' ? '&dim=' + (msg.dim === 'page' ? 'page' : 'query') : '');
      const key = msg.type[0] + '|' + site.url + '|' + q;
      if (msg.fresh) await chrome.storage.session.remove(key);
      return reply(await cached(key, () => call(site, 'ext/' + msg.type + '?' + q)));
    }
    if (msg.type === 'fix') return reply(await call(site, 'ext/fix', { method: 'POST', body: { url: String(msg.url), query: String(msg.query) } }));
    if (msg.type === 'apply') return reply(await call(site, 'ext/apply', { method: 'POST', body: { post_id: msg.post_id, field: msg.field, value: String(msg.value) } }));
    if (msg.type === 'pages') return reply(await call(site, 'ext/pages', { method: 'POST', body: { urls: msg.urls.slice(0, 200) } }));
    reply({ error: 'unknown' });
  })();
  return true;
});

chrome.action.onClicked.addListener(() => chrome.runtime.openOptionsPage());
