/* Smart SEO AI – counts calls, WhatsApp, e-mail, booking clicks and form submissions. No cookies. */
(function () {
	'use strict';
	var S = window.SSAI_LEADS;
	if (!S || !S.url || navigator.webdriver) return;
	// wp_localize_script sends numbers as strings ("0" would be true).
	['tel', 'whatsapp', 'telegram', 'email', 'forms', 'session', 'post'].forEach(function (k) { S[k] = parseInt(S[k], 10) || 0; });

	var KEY = 'ssai_src';
	var ref = document.referrer || '';
	var landing = location.href;
	var sameSite = ref && ref.indexOf(location.protocol + '//' + location.host) === 0;

	// Optional: keep the visit's original source while this tab is open.
	if (S.session) {
		try {
			var saved = JSON.parse(sessionStorage.getItem(KEY) || 'null');
			if (!sameSite || !saved) {
				saved = { ref: sameSite ? '' : ref, landing: landing };
				sessionStorage.setItem(KEY, JSON.stringify(saved));
			}
			ref = saved.ref;
			landing = saved.landing;
		} catch (e) {}
	}

	var last = {};
	function send(type, target) {
		var k = type + '|' + target;
		var now = Date.now();
		if (last[k] && now - last[k] < 5000) return; // Double clicks count once.
		last[k] = now;
		var body = JSON.stringify({ type: type, target: target || '', page: location.href, post: S.post || 0, ref: ref, landing: landing });
		try {
			if (navigator.sendBeacon && navigator.sendBeacon(S.url, new Blob([body], { type: 'application/json' }))) return;
		} catch (e) {}
		try {
			fetch(S.url, { method: 'POST', body: body, headers: { 'Content-Type': 'application/json' }, keepalive: true, credentials: 'omit' });
		} catch (e) {}
	}

	function matches(el, sel) {
		try { return !!(el.closest && el.closest(sel)); } catch (e) { return false; }
	}

	function bookingHit(a, el) {
		var list = S.booking || [];
		for (var i = 0; i < list.length; i++) {
			var p = list[i];
			if (!p) continue;
			if (/^[.#\[]/.test(p)) {
				if (matches(el, p)) return true;
			} else if (a && a.href && decodeURIComponent(a.href).indexOf(p) !== -1) {
				return true;
			}
		}
		return false;
	}

	document.addEventListener('click', function (ev) {
		var el = ev.target;
		if (!el || !el.closest) return;
		var a = el.closest('a[href]');
		var href = a ? (a.getAttribute('href') || '') : '';
		if (a && S.tel && /^tel:/i.test(href)) return send('tel', href.slice(4));
		if (a && S.whatsapp && /(wa\.me\/|api\.whatsapp\.com|web\.whatsapp\.com|^whatsapp:)/i.test(href)) return send('whatsapp', href);
		if (a && S.telegram && /(^tg:|\/\/t\.me\/|telegram\.me\/)/i.test(href)) return send('telegram', href);
		if (a && S.email && /^mailto:/i.test(href)) return send('email', href.slice(7).split('?')[0]);
		if (bookingHit(a, el)) return send('booking', a ? a.href : '');
	}, true);

	if (S.forms) {
		// Success events of common form plugins (only sent forms are counted).
		document.addEventListener('wpcf7mailsent', function () { send('form', 'cf7'); });
		document.addEventListener('wpformsAjaxSubmitSuccess', function () { send('form', 'wpforms'); });
		if (window.jQuery) {
			window.jQuery(document).on('submit_success', function () { send('form', 'elementor'); });
			window.jQuery(document).on('gform_confirmation_loaded', function () { send('form', 'gravity'); });
		}
	}
	if (S.formCss) {
		document.addEventListener('submit', function (ev) {
			if (ev.target && matches(ev.target, S.formCss)) send('form', 'css');
		}, true);
	}
})();
