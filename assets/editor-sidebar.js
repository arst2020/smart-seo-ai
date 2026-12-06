/* Smart SEO AI – block editor sidebar: live SEO score and checks of the text being edited, Google preview. */
(function (wp) {
	'use strict';
	if (!wp || !wp.plugins || !wp.element || !wp.data) return;
	var el = wp.element.createElement;
	var useState = wp.element.useState, useEffect = wp.element.useEffect, useRef = wp.element.useRef;
	var C = wp.components;
	var Sidebar = (wp.editor && wp.editor.PluginSidebar) || (wp.editPost && wp.editPost.PluginSidebar);
	var MoreItem = (wp.editor && wp.editor.PluginSidebarMoreMenuItem) || (wp.editPost && wp.editPost.PluginSidebarMoreMenuItem);
	if (!Sidebar) return;
	var COLORS = { good: '#00a32a', warning: '#dba617', error: '#d63638', info: '#72aee6' };

	function ringColor(s) { return s >= 80 ? COLORS.good : s >= 50 ? COLORS.warning : COLORS.error; }

	function Panel() {
		var sel = wp.data.useSelect(function (select) {
			var e = select('core/editor');
			return {
				id: e.getCurrentPostId(),
				title: e.getEditedPostAttribute('title') || '',
				content: e.getEditedPostContent ? e.getEditedPostContent() : (e.getEditedPostAttribute('content') || ''),
				slug: e.getEditedPostAttribute('slug') || ''
			};
		}, []);
		var st = useState(null), data = st[0], setData = st[1];
		var er = useState(''), err = er[0], setErr = er[1];
		var ld = useState(false), loading = ld[0], setLoading = ld[1];
		var timer = useRef(null), seq = useRef(0);

		useEffect(function () {
			if (!sel.id) return;
			clearTimeout(timer.current);
			timer.current = setTimeout(function () {
				var my = ++seq.current;
				setLoading(true);
				wp.apiFetch({ path: '/ssai/v1/score/' + sel.id, method: 'POST', data: { title: sel.title, content: sel.content, slug: sel.slug } })
					.then(function (r) { if (my === seq.current) { setData(r); setErr(''); } })
					.catch(function (e) { if (my === seq.current) setErr((e && e.message) || 'خطا'); })
					.then(function () { if (my === seq.current) setLoading(false); });
			}, 1500);
			return function () { clearTimeout(timer.current); };
		}, [sel.id, sel.title, sel.content, sel.slug]);

		var body = [];
		if (err) body.push(el(C.Notice, { status: 'error', isDismissible: false, key: 'e' }, err));
		if (!data) {
			body.push(el('p', { key: 'l' }, loading ? el(C.Spinner) : 'در حال بررسی…'));
		} else {
			var bad = data.items.filter(function (i) { return i.status !== 'good'; });
			var good = data.items.length - bad.length;
			body.push(el('div', { className: 'ssai-sb-score', key: 's' },
				el('div', { className: 'ssai-sb-ring', style: { background: ringColor(data.score) } }, data.score),
				el('div', null, el('strong', null, 'امتیاز سئو'), el('div', { style: { fontSize: '12px', color: '#646970' } }, good + ' مورد درست، ' + bad.length + ' مورد برای بهبود' + (loading ? ' …' : '')))
			));
			body.push(el('div', { className: 'ssai-sb-serp', key: 'p' },
				el('small', null, decodeURIComponent(data.url || '')),
				el('b', null, data.seo_title || sel.title),
				el('span', null, data.meta || 'توضیحات متا ندارد؛ گوگل بخشی از متن را نشان می‌دهد.')
			));
			if (data.keyword) body.push(el('p', { key: 'k', style: { fontSize: '12px' } }, 'کلمه کلیدی: ', el('strong', null, data.keyword)));
			body.push(el('ul', { key: 'u' }, bad.map(function (i, n) {
				return el('li', { key: n }, el('i', { style: { background: COLORS[i.status] || '#8c8f94' } }), el('span', null, i.message));
			})));
			body.push(el('p', { key: 'b' },
				el(C.Button, { variant: 'secondary', href: data.report, target: '_blank' }, 'گزارش کامل و پیشنهاد هوش مصنوعی')
			));
			body.push(el('p', { key: 'n', style: { fontSize: '11px', color: '#646970' } }, 'عنوان سئو، توضیحات متا و کلمه کلیدی در کادر «Smart SEO AI» پایین ویرایشگر تنظیم می‌شوند. این امتیاز با هر تغییر متن دوباره حساب می‌شود (بدون ذخیره).'));
		}
		return el(C.PanelBody, { className: 'ssai-sb', initialOpen: true, title: 'بررسی زنده' }, body);
	}

	wp.plugins.registerPlugin('smart-seo-ai', {
		icon: 'search',
		render: function () {
			return el(wp.element.Fragment, null,
				MoreItem ? el(MoreItem, { target: 'ssai-sidebar' }, 'Smart SEO AI') : null,
				el(Sidebar, { name: 'ssai-sidebar', title: 'Smart SEO AI', icon: 'search' }, el(Panel))
			);
		}
	});
})(window.wp);
