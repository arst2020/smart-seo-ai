const $ = (id) => document.getElementById(id);

function norm(u) {
  u = String(u || '').trim();
  if (!/^https?:\/\//i.test(u)) u = 'https://' + u;
  try { const x = new URL(u); return x.origin + x.pathname.replace(/\/+$/, ''); } catch (e) { return ''; }
}

async function getSites() {
  const { sites = [] } = await chrome.storage.local.get('sites');
  return sites;
}

async function draw() {
  const sites = await getSites();
  const tb = document.querySelector('#list tbody');
  tb.textContent = '';
  $('empty').style.display = sites.length ? 'none' : '';
  sites.forEach((s, i) => {
    const tr = document.createElement('tr');
    const st = document.createElement('td');
    st.textContent = s.name ? s.name + ' — نسخه ' + s.version : '';
    [s.url, s.user].forEach((t) => { const td = document.createElement('td'); td.textContent = t; td.dir = 'ltr'; tr.append(td); });
    tr.append(st);
    const td = document.createElement('td');
    const test = document.createElement('button');
    test.className = 'sec'; test.textContent = 'آزمایش';
    test.onclick = async () => { const r = await check(s); st.textContent = r.error ? r.error : '✓ ' + r.data.name + (r.data.gsc ? '' : ' — سرچ کنسول وصل نیست'); st.className = r.error ? 'err' : 'ok'; };
    const del = document.createElement('button');
    del.className = 'del'; del.textContent = 'حذف';
    del.onclick = async () => { const l = await getSites(); l.splice(i, 1); await chrome.storage.local.set({ sites: l }); draw(); };
    td.append(test, document.createTextNode(' '), del);
    tr.append(td);
    tb.append(tr);
  });
}

async function check(site) {
  const origin = new URL(site.url).origin + '/*';
  const granted = await chrome.permissions.request({ origins: [origin] }).catch(() => false);
  if (!granted) return { error: 'اجازه دسترسی به ' + new URL(site.url).origin + ' داده نشد.' };
  return chrome.runtime.sendMessage({ type: 'test', site });
}

$('add').onclick = async () => {
  const site = { url: norm($('url').value), user: $('user').value.trim(), pass: $('pass').value.trim() };
  const msg = $('msg');
  if (!site.url || !site.user || !site.pass) { msg.className = 'err'; msg.textContent = 'هر سه بخش را پر کنید.'; return; }
  msg.className = ''; msg.textContent = 'در حال آزمایش…';
  const r = await check(site);
  if (r.error) { msg.className = 'err'; msg.textContent = r.error; return; }
  site.name = r.data.name; site.version = r.data.version;
  const l = (await getSites()).filter((s) => s.url !== site.url);
  l.push(site);
  await chrome.storage.local.set({ sites: l });
  msg.className = 'ok';
  msg.textContent = '✓ وصل شد: ' + r.data.name + (r.data.gsc ? '' : ' — ولی سرچ کنسول در افزونه وردپرس وصل نیست.') + (r.data.leads ? ' تماس‌ها: روشن.' : '') + (r.data.ga4 ? ' Analytics: روشن.' : '');
  $('pass').value = '';
  draw();
};

draw();
