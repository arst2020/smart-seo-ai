/* Smart SEO AI – graphical site map (structure tree, click-depth rings, internal-link network). */
(function () {
	'use strict';
	var S = window.SSAI || {};
	var M = window.SSAI_MAP || {};
	var G = M.graph;

	/* ------------------------------------------------------------ Batched scan */

	function request(action, data) {
		var fd = new FormData();
		fd.append('action', 'ssai_map_' + action);
		fd.append('nonce', S.nonce);
		Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
		return fetch(S.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json().catch(function () { return { success: false, data: { message: 'پاسخ نامعتبر از سرور (' + r.status + ')' } }; }); })
			.then(function (j) { if (!j || !j.success) throw new Error((j && j.data && j.data.message) || 'خطای ناشناخته'); return j.data; });
	}

	function run(all) {
		var prog = document.getElementById('ssai-map-progress');
		var btns = document.querySelectorAll('#ssai-map-run, #ssai-map-all');
		var stop = function (msg) { prog.textContent = msg; btns.forEach(function (b) { b.disabled = false; }); };
		btns.forEach(function (b) { b.disabled = true; });
		prog.textContent = 'در حال آماده‌سازی…';
		request('ids', all ? { all: 1 } : {}).then(function (d) {
			if (!d.ids.length) { prog.textContent = '✓ صفحه جدید یا تغییرکرده‌ای نیست؛ در حال بارگذاری…'; location.reload(); return; }
			var size = d.batch || 8, done = 0, parts = [];
			for (var i = 0; i < d.ids.length; i += size) parts.push(d.ids.slice(i, i + size));
			var next = function () {
				if (!parts.length) { prog.textContent = '✓ تمام شد؛ در حال بارگذاری نقشه…'; location.reload(); return; }
				var p = parts.shift();
				prog.textContent = 'خواندن ' + Math.min(done + p.length, d.ids.length) + ' از ' + d.ids.length + ' صفحه…';
				request('scan', { ids: p.join(',') }).then(function () { done += p.length; next(); })
					.catch(function (e) { stop('✗ ' + e.message + ' — خوانده‌شده‌ها ذخیره شده‌اند؛ دوباره بزنید تا ادامه دهد.'); });
			};
			next();
		}).catch(function (e) { stop('✗ ' + e.message); });
	}

	/* ------------------------------------------------------------ Helpers */

	var LOST = '__lost';
	var TYPE_NAME = { menu: 'منو', tax: 'دسته', archive: 'فهرست نوشته‌ها', content: 'لینک در محتوا' };
	var STATUS = {
		root: ['#1d2327', 'صفحه اصلی'],
		ok: ['#00a32a', 'در دسترس (تا ۳ کلیک)'],
		deep: ['#dba617', 'دورتر از ۳ کلیک'],
		noindex: ['#8c8f94', 'noindex'],
		unreach: ['#d63638', 'بدون مسیر از صفحه اصلی']
	};
	var DEPTH = ['#1d2327', '#2271b1', '#3582c4', '#72aee6', '#dba617', '#e26f56', '#d63638'];
	var CAT = ['#2271b1', '#00a32a', '#8c5ec5', '#dba617', '#e26f56', '#00a0d2', '#c32e8a', '#5b6b2f', '#8a5a2b', '#3c434a'];

	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function fa(n) { return n == null ? '—' : Number(n).toLocaleString('fa-IR'); }
	function short(s, n) { s = String(s || ''); return s.length > n ? s.slice(0, n - 1) + '…' : s; }
	function pageUrl(key) { var i = key.indexOf('/'); return M.origin + (i < 0 ? '/' : key.slice(i) || '/'); }
	function ink() {
		var w = document.querySelector('.wrap.ssai');
		var c = w ? getComputedStyle(w).color : '';
		return c || '#1d2327';
	}

	/* ------------------------------------------------------------ Map */

	function start() {
		var box = document.getElementById('ssai-map-cy');
		if (!G || !box || !window.cytoscape) return;

		var byId = {}, typeColor = {}, ti = 0;
		G.nodes.forEach(function (n) { byId[n.id] = n; });
		Object.keys(G.types).forEach(function (k) { typeColor[k] = CAT[ti++ % CAT.length]; });
		typeColor.home = '#1d2327';
		var maxDepth = G.stats.max_depth || 1;
		var anyLost = G.nodes.some(function (n) { return n.st === 'unreach'; });

		// Inbound / outbound per node and type, for the side panel.
		var inE = {}, outE = {};
		G.edges.forEach(function (e) {
			(inE[e[1]] = inE[e[1]] || []).push(e);
			(outE[e[0]] = outE[e[0]] || []).push(e);
		});

		var els = [];
		G.nodes.forEach(function (n) {
			els.push({ group: 'nodes', data: { id: n.id, lb: short(n.l, 32), k: n.k, col: '#8c8f94', sz: 22 } });
		});
		if (anyLost) els.push({ group: 'nodes', data: { id: LOST, lb: 'بدون مسیر از صفحه اصلی', k: 'lost', col: '#fcf0f1', sz: 34 } });
		G.edges.forEach(function (e, i) {
			els.push({ group: 'edges', data: { id: 'e' + i, source: e[0], target: e[1], t: e[2] }, classes: 'real t-' + e[2] });
		});

		var big = G.nodes.length > 800;
		var cy = window.cytoscape({
			container: box,
			elements: els,
			minZoom: 0.03,
			maxZoom: 3,
			textureOnViewport: big,
			hideEdgesOnViewport: big,
			pixelRatio: big ? 1 : 'auto',
			style: [
				{ selector: 'node', style: {
					'background-color': 'data(col)', width: 'data(sz)', height: 'data(sz)', label: 'data(lb)',
					'font-family': 'Vazirmatn, Tahoma, sans-serif', 'font-size': 12, color: ink(), 'text-valign': 'bottom', 'text-margin-y': 4,
					'text-max-width': 150, 'text-wrap': 'ellipsis', 'min-zoomed-font-size': 6, 'border-width': 1, 'border-color': '#fff', 'border-opacity': 0.8
				} },
				{ selector: 'node[k = "term"]', style: { shape: 'diamond' } },
				{ selector: 'node[k = "home"]', style: { shape: 'round-rectangle', 'font-weight': 700, 'font-size': 13 } },
				{ selector: 'node[k = "lost"]', style: { shape: 'round-rectangle', 'background-color': '#fcf0f1', 'border-color': '#d63638', 'border-width': 2, 'border-style': 'dashed', width: 34, height: 34, color: '#d63638', 'font-weight': 700 } },
				{ selector: 'node.leaf', style: { 'text-halign': 'left', 'text-valign': 'center', 'text-margin-x': -6, 'text-margin-y': 0, 'text-max-width': 150 } },
				{ selector: 'node.collapsed', style: { 'border-width': 3, 'border-color': '#2271b1', 'border-style': 'double' } },
				{ selector: 'edge', style: { width: 1, 'line-color': '#c3c4c7', 'curve-style': 'straight', opacity: 0.75 } },
				{ selector: 'edge.t-menu', style: { 'line-color': '#2271b1' } },
				{ selector: 'edge.t-tax', style: { 'line-color': '#b18fdb' } },
				{ selector: 'edge.t-content', style: { 'line-color': '#68de7c' } },
				{ selector: 'edge.arrow', style: { 'target-arrow-shape': 'triangle', 'arrow-scale': 0.7, 'target-arrow-color': '#a7aaad', 'line-color': '#c3c4c7' } },
				{ selector: 'edge.tree', style: { 'curve-style': 'taxi', 'taxi-direction': 'downward', 'taxi-turn': 26, 'taxi-turn-min-distance': 4, width: 1.4 } },
				{ selector: 'edge.ring', style: { 'curve-style': 'straight' } },
				{ selector: 'edge.lostlink', style: { 'line-style': 'dashed', 'line-color': '#f0a7a8' } },
				{ selector: '.hid', style: { display: 'none' } },
				{ selector: '.faded', style: { opacity: 0.1, 'text-opacity': 0 } },
				{ selector: 'node.hl', style: { 'border-width': 4, 'border-color': '#d63638', 'z-index': 9 } },
				{ selector: 'edge.hl', style: { width: 2.5, opacity: 1, 'z-index': 9, 'line-color': '#2271b1', 'target-arrow-color': '#2271b1' } },
				{ selector: 'node:selected', style: { 'border-width': 4, 'border-color': '#2271b1', 'z-index': 10 } }
			]
		});

		var $ = function (id) { return document.getElementById(id); };
		var ui = { view: $('ssai-map-view'), color: $('ssai-map-color'), size: $('ssai-map-size'), type: $('ssai-map-type'), terms: $('ssai-map-terms'), all: $('ssai-map-alllinks'), search: $('ssai-map-search'), side: $('ssai-map-side'), legend: $('ssai-map-legend'), note: $('ssai-map-note') };
		Object.keys(G.types).forEach(function (k) {
			if (k === 'home') return;
			var o = document.createElement('option');
			o.value = k;
			o.textContent = G.types[k];
			ui.type.appendChild(o);
		});
		ui.view.value = 'tree';
		var collapsed = {}, flt = null, treeKids = {}, NET_MAX = 600;
		// Big lists (e.g. hundreds of posts under the blog) start folded; double-click opens them.
		(function () {
			var cnt = {}, hasKid = {};
			G.nodes.forEach(function (n) { if (n.pa) hasKid[n.pa] = true; });
			G.nodes.forEach(function (n) { if (n.pa && !hasKid[n.id]) cnt[n.pa] = (cnt[n.pa] || 0) + 1; });
			Object.keys(cnt).forEach(function (p) { if (cnt[p] > 60) collapsed[p] = true; });
		})();

		/* ---- colours and sizes */
		function colorOf(n) {
			var m = ui.color.value;
			if (m === 'score') return n.k !== 'post' ? '#c3c4c7' : n.s >= 80 ? '#00a32a' : n.s >= 50 ? '#dba617' : '#d63638';
			if (m === 'depth') return n.d == null ? '#8c8f94' : DEPTH[Math.min(n.d, DEPTH.length - 1)];
			if (m === 'type') return n.k === 'home' ? '#1d2327' : (typeColor[n.pt] || '#8c8f94');
			return STATUS[n.st][0];
		}
		function sizeOf(n) {
			if (n.k === 'home') return 44;
			var m = ui.size.value;
			if (m === 'clicks') return Math.min(70, 16 + 4 * Math.sqrt(n.c || 0));
			if (m === 'in') return Math.min(70, 16 + 6 * Math.sqrt(n.i || 0));
			return 22;
		}
		function paint() {
			cy.batch(function () {
				cy.nodes().forEach(function (el) {
					var n = byId[el.id()];
					if (!n) return;
					el.data('col', colorOf(n));
					el.data('sz', sizeOf(n));
				});
			});
			legend();
		}
		function legend() {
			var m = ui.color.value, items = [];
			if (m === 'status') Object.keys(STATUS).forEach(function (k) { items.push([STATUS[k][0], STATUS[k][1]]); });
			else if (m === 'score') items = [['#00a32a', '۸۰ و بالاتر'], ['#dba617', '۵۰ تا ۷۹'], ['#d63638', 'زیر ۵۰'], ['#c3c4c7', 'بدون امتیاز (دسته)']];
			else if (m === 'depth') { for (var d = 0; d <= Math.min(maxDepth, DEPTH.length - 1); d++) items.push([DEPTH[d], d === 0 ? 'صفحه اصلی' : d + ' کلیک' + (d === DEPTH.length - 1 ? ' و بیشتر' : '')]); items.push(['#8c8f94', 'بدون مسیر']); }
			else Object.keys(G.types).forEach(function (k) { if (k !== 'home') items.push([typeColor[k], G.types[k]]); });
			var html = items.map(function (it) { return '<span><i style="background:' + it[0] + '"></i>' + esc(it[1]) + '</span>'; }).join('');
			html += '<span class="ssai-map-sep">◆ دسته/آرشیو</span>';
			if (ui.view.value !== 'net') html += '<span><b style="background:#2271b1"></b>منو</span><span><b style="background:#b18fdb"></b>دسته</span><span><b style="background:#c3c4c7"></b>فهرست نوشته‌ها</span><span><b style="background:#68de7c"></b>لینک در محتوا</span>';
			else html += '<span><b style="background:#a7aaad"></b>لینک در محتوا (جهت‌دار)</span>';
			ui.legend.innerHTML = html;
		}

		/* ---- visibility, tree edges, layout */
		function visibleBase(n) {
			if (n.k === 'home') return true;
			if (n.k === 'term' && !ui.terms.checked) return false;
			if (ui.type.value && n.pt !== ui.type.value && n.k !== 'term') return false;
			return true;
		}

		function rebuild(fit) {
			var view = ui.view.value, tree = view !== 'net';
			var vis = {}, note = '';
			G.nodes.forEach(function (n) { if (visibleBase(n)) vis[n.id] = true; });
			if (!tree) {
				// Link network: only pages that take part in content links; on big sites the best-linked ones,
				// so the force layout stays fast.
				var deg = {};
				G.edges.forEach(function (e) {
					if (e[2] !== 'content' && !ui.all.checked) return;
					if (!vis[e[0]] || !vis[e[1]]) return;
					deg[e[0]] = (deg[e[0]] || 0) + 1;
					deg[e[1]] = (deg[e[1]] || 0) + 1;
				});
				var ids = Object.keys(vis).filter(function (id) { return deg[id] || id === G.root; });
				var lone = Object.keys(vis).length - ids.length;
				if (ids.length > NET_MAX) {
					ids.sort(function (a, b) { return (deg[b] || 0) - (deg[a] || 0); });
					note = 'برای سرعت، ' + fa(NET_MAX) + ' صفحه با بیشترین لینک از ' + fa(ids.length) + ' صفحه نمایش داده می‌شود؛ با «نوع» یا جست‌وجو محدودتر کنید. ';
					ids = ids.slice(0, NET_MAX);
					if (ids.indexOf(G.root) < 0) ids.push(G.root);
				}
				if (lone) note += fa(lone) + ' صفحه که در لینک‌های محتوا نیستند در این نما نمایش داده نمی‌شوند (در نمای درختی هستند).';
				vis = {};
				ids.forEach(function (id) { vis[id] = true; });
			}
			ui.note.textContent = note;
			// Tree parent = nearest visible ancestor on the click path (hidden categories are skipped).
			var par = {}, kids = {};
			G.nodes.forEach(function (n) {
				if (!vis[n.id] || n.k === 'home') return;
				var p = n.pa, guard = 0;
				while (p && !vis[p] && guard++ < 50) p = byId[p] ? byId[p].pa : null;
				par[n.id] = p || (n.st === 'unreach' ? LOST : G.root);
				(kids[par[n.id]] = kids[par[n.id]] || []).push(n.id);
			});
			// Collapsed branches (tree views only).
			var hiddenByCollapse = {};
			if (tree) {
				var hide = function (id) { (kids[id] || []).forEach(function (c) { if (!hiddenByCollapse[c]) { hiddenByCollapse[c] = true; hide(c); } }); };
				Object.keys(collapsed).forEach(function (id) { if (vis[id] && !hiddenByCollapse[id]) hide(id); });
			}
			treeKids = {};
			Object.keys(kids).forEach(function (p) {
				if (hiddenByCollapse[p] || (tree && collapsed[p])) return;
				var list = kids[p].filter(function (c) { return !hiddenByCollapse[c]; });
				if (list.length) treeKids[p] = list;
			});
			var lostUsed = false;
			cy.batch(function () {
				cy.remove('edge.tree, edge.ring');
				cy.nodes().forEach(function (el) {
					var id = el.id();
					if (id === LOST) return;
					var show = vis[id] && !hiddenByCollapse[id];
					el.toggleClass('hid', !show);
					var n = byId[id];
					el.toggleClass('collapsed', tree && !!collapsed[id] && !!(kids[id] && kids[id].length));
					el.data('lb', short(n.l, 32) + (tree && collapsed[id] && kids[id] ? ' (+' + fa(kids[id].length) + ')' : ''));
				});
				var add = [];
				if (tree) {
					Object.keys(par).forEach(function (id) {
						if (hiddenByCollapse[id]) return;
						var p = par[id];
						if (p === LOST) lostUsed = true;
						var t = byId[id].pr || 'archive';
						add.push({ group: 'edges', data: { id: 'T' + id, source: p, target: id, t: t }, classes: (view === 'tree' ? 'tree' : 'ring') + ' t-' + t + (p === LOST ? ' lostlink' : '') });
					});
				}
				if (cy.getElementById(LOST).length) cy.getElementById(LOST).toggleClass('hid', !(tree && lostUsed));
				cy.add(add);
				cy.edges('.real').forEach(function (el) {
					var s = el.source(), t = el.target(), on = !s.hasClass('hid') && !t.hasClass('hid');
					var kind = el.data('t');
					if (tree) on = on && ui.all.checked;
					else on = on && (kind === 'content' || ui.all.checked);
					el.toggleClass('hid', !on);
					el.toggleClass('arrow', !tree && kind === 'content');
				});
			});
			layout(fit !== false);
		}

		/*
		 * Top-down site tree. Pages with child pages are laid out side by side; a group of end pages (no children
		 * of their own) is stacked as a compact list under its parent, like a visual sitemap.
		 */
		var TW = 175, TH = 80, ROWH = 30, ROWS = 12, SIDE = 3;
		// A long list becomes a roughly square block instead of a very wide strip.
		function rowsFor(n) { return Math.max(ROWS, Math.ceil(Math.sqrt(n * TW / ROWH))); }
		function treePositions(roots) {
			var pos = {}, memo = {}, leafSet = {};
			function split(id) {
				var k = treeKids[id] || [];
				if (k.length <= SIDE) return { inner: k, leaves: [] };
				return { inner: k.filter(function (c) { return treeKids[c]; }), leaves: k.filter(function (c) { return !treeKids[c]; }) };
			}
			function width(id) {
				if (memo[id] != null) return memo[id];
				var sp = split(id), w = 0;
				sp.inner.forEach(function (c) { w += width(c); });
				w += Math.ceil(sp.leaves.length / rowsFor(sp.leaves.length)) * TW;
				return (memo[id] = Math.max(TW, w));
			}
			function place(id, left, y) {
				var w = width(id), sp = split(id), cw = 0, x;
				pos[id] = { x: left + w / 2, y: y };
				sp.inner.forEach(function (c) { cw += width(c); });
				var rows = rowsFor(sp.leaves.length), cols = Math.ceil(sp.leaves.length / rows);
				cw += cols * TW;
				x = left + (w - cw) / 2;
				sp.inner.forEach(function (c) { place(c, x, y + TH); x += width(c); });
				sp.leaves.forEach(function (c, i) {
					leafSet[c] = true;
					pos[c] = { x: x + Math.floor(i / rows) * TW + 16, y: y + TH * 0.75 + (i % rows) * ROWH };
				});
			}
			var left = 0;
			roots.forEach(function (r) { place(r, left, 0); left += width(r) + TW / 2; });
			// Right-to-left: the first child is on the right, list labels sit on the left of their dot.
			Object.keys(pos).forEach(function (id) { pos[id].x = -pos[id].x; });
			cy.batch(function () { cy.nodes().forEach(function (el) { el.toggleClass('leaf', !!leafSet[el.id()]); }); });
			return function (el) { return pos[el.id()] || { x: 0, y: 0 }; };
		}

		/*
		 * Small force-directed layout (Fruchterman–Reingold) for the link network. Much faster than the
		 * built-in cose layout on a few hundred well-linked pages, and the same result on every run.
		 */
		function forcePositions(eles) {
			var ns = eles.nodes(), n = ns.length, idx = {}, i, j;
			if (!n) return function () { return { x: 0, y: 0 }; };
			ns.forEach(function (el, k) { idx[el.id()] = k; });
			var es = [];
			eles.edges().forEach(function (e) { var a = idx[e.source().id()], b = idx[e.target().id()]; if (a != null && b != null && a !== b) es.push(a, b); });
			var X = new Float64Array(n), Y = new Float64Array(n), DX = new Float64Array(n), DY = new Float64Array(n);
			var seed = 7, rnd = function () { seed = (seed * 16807) % 2147483647; return seed / 2147483647; };
			var R = Math.sqrt(n) * 40, K = 60, K2 = K * K;
			for (i = 0; i < n; i++) { var ang = rnd() * 6.283, rr = R * Math.sqrt(rnd()); X[i] = Math.cos(ang) * rr; Y[i] = Math.sin(ang) * rr; }
			var iters = n > 400 ? 160 : 260, temp = R / 4, cool = temp / iters;
			for (var it = 0; it < iters; it++) {
				DX.fill(0); DY.fill(0);
				for (i = 0; i < n; i++) {
					for (j = i + 1; j < n; j++) {
						var dx = X[i] - X[j], dy = Y[i] - Y[j], d2 = dx * dx + dy * dy + 0.01;
						if (d2 > 90000) continue; // Far apart: no push (keeps it fast).
						var f = K2 / d2;
						DX[i] += dx * f; DY[i] += dy * f; DX[j] -= dx * f; DY[j] -= dy * f;
					}
				}
				for (var e = 0; e < es.length; e += 2) {
					var a = es[e], b = es[e + 1], ex = X[a] - X[b], ey = Y[a] - Y[b], d = Math.sqrt(ex * ex + ey * ey) + 0.01, g = d / K;
					DX[a] -= ex * g; DY[a] -= ey * g; DX[b] += ex * g; DY[b] += ey * g;
				}
				for (i = 0; i < n; i++) {
					DX[i] -= X[i] * 0.03; DY[i] -= Y[i] * 0.03; // Gravity to the centre.
					var dl = Math.sqrt(DX[i] * DX[i] + DY[i] * DY[i]) + 0.01, m = Math.min(dl, temp) / dl;
					X[i] += DX[i] * m; Y[i] += DY[i] * m;
				}
				temp = Math.max(1, temp - cool);
			}
			return function (el) { var k = idx[el.id()]; return k == null ? { x: 0, y: 0 } : { x: X[k], y: Y[k] }; };
		}

		function layout(fit) {
			var view = ui.view.value;
			var eles = cy.elements().not('.hid');
			var roots = [G.root];
			if (!cy.getElementById(LOST).hasClass('hid') && cy.getElementById(LOST).length) roots.push(LOST);
			var opt;
			if (view === 'tree') {
				cy.nodes().not('.hid').layout({ name: 'preset', positions: treePositions(roots), fit: fit, padding: 30, animate: false }).run();
				return;
			}
			cy.nodes().removeClass('leaf');
			if (view === 'rings') {
				var md = maxDepth + 1;
				opt = { name: 'concentric', animate: false, fit: fit, minNodeSpacing: 6, avoidOverlap: true, startAngle: Math.PI * 1.5,
					concentric: function (el) { var n = byId[el.id()]; if (!n) return 0; return n.d == null ? 0 : md - n.d; },
					levelWidth: function () { return 1; } };
			} else {
				eles.nodes().layout({ name: 'preset', positions: forcePositions(eles), fit: fit, padding: 30, animate: false }).run();
				return;
			}
			eles.layout(opt).run();
		}

		/* ---- highlight and details */
		function clearHl() { cy.elements().removeClass('faded hl'); }
		function focus(el) {
			clearHl();
			var nb = el.closedNeighborhood().not('.hid');
			cy.elements().not('.hid').not(nb).addClass('faded');
			nb.edges().addClass('hl');
		}

		function nodeLink(id) {
			var n = byId[id];
			if (!n) return '';
			return '<a href="#" class="ssai-map-go" data-id="' + esc(id) + '">' + esc(short(n.l, 48)) + '</a>';
		}
		function list(title, edges, side) {
			if (!edges.length) return '';
			var seen = {}, rows = [];
			edges.forEach(function (e) { var id = e[side]; if (!seen[id]) { seen[id] = 1; rows.push('<li>' + nodeLink(id) + ' <span class="description">(' + esc(TYPE_NAME[e[2]]) + ')</span></li>'); } });
			var more = rows.length > 15 ? '<li class="description">و ' + fa(rows.length - 15) + ' مورد دیگر…</li>' : '';
			return '<h4>' + esc(title) + ' (' + fa(rows.length) + ')</h4><ul>' + rows.slice(0, 15).join('') + more + '</ul>';
		}
		function details(id) {
			var n = byId[id];
			if (!n) { ui.side.innerHTML = id === LOST ? '<p>صفحه‌هایی که از صفحه اصلی با هیچ مسیری (منو، دسته، فهرست نوشته‌ها یا لینک داخل محتوا) به آن‌ها نمی‌رسیم. گوگل این صفحه‌ها را فقط از نقشه سایت XML پیدا می‌کند.</p>' : ''; return; }
			var path = [], p = n, guard = 0;
			while (p && p.pa && guard++ < 30) { path.unshift(p.pr ? TYPE_NAME[p.pr] : ''); path.unshift(byId[p.pa] ? byId[p.pa].id : ''); p = byId[p.pa]; }
			var crumbs = '';
			if (n.d != null && n.k !== 'home') {
				var parts = [];
				for (var i = 0; i < path.length; i += 2) parts.push(nodeLink(path[i]) + ' <span class="description">← ' + esc(path[i + 1]) + ' ←</span>');
				crumbs = '<h4>مسیر از صفحه اصلی</h4><p class="ssai-map-path">' + parts.join(' ') + ' <strong>' + esc(short(n.l, 40)) + '</strong></p>';
			}
			var tips = [];
			if (n.st === 'unreach') tips.push(['error', 'از هیچ مسیری از صفحه اصلی به این صفحه نمی‌رسیم. به منو اضافه‌اش کنید، به یک دسته بدهید یا از یک صفحه مرتبط در متن به آن لینک بدهید.']);
			if (n.st === 'deep') tips.push(['warning', 'این صفحه ' + fa(n.d) + ' کلیک از صفحه اصلی فاصله دارد. از یک صفحه پربازدید یا یک دسته بالاتر به آن لینک بدهید تا به ۳ کلیک یا کمتر برسد.']);
			if (n.k === 'post' && !n.ni && n.i === 0) tips.push(['warning', 'هیچ صفحه‌ای در متن خودش به این صفحه لینک نداده؛ لینک داخلی از محتوای مرتبط اعتبار و فهم موضوع را بیشتر می‌کند.']);
			if (n.ni) tips.push(['info', 'این صفحه noindex است و در نتایج گوگل نمی‌آید.']);
			var rows = [
				['نوع', G.types[n.pt] || (n.k === 'home' ? 'صفحه اصلی' : n.pt)],
				['عمق', n.d == null ? 'بدون مسیر' : fa(n.d) + ' کلیک'],
				['لینک در محتوای دیگران', fa(n.i)],
				['لینک در محتوای خودش', n.k === 'post' ? fa(n.o) : '—'],
				['امتیاز سئو', n.k === 'post' && n.s != null ? fa(n.s) : '—'],
				['تعداد کلمات', n.k === 'post' ? fa(n.w) : '—'],
				['کلیک سرچ کنسول (۲۸ روز)', fa(n.c)]
			];
			var btn = '<a class="button button-small" target="_blank" rel="noopener" href="' + esc(pageUrl(n.u)) + '">مشاهده</a> ';
			if (n.e) btn += '<a class="button button-small" target="_blank" href="' + esc(M.edit + n.e) + '">ویرایش</a> <a class="button button-small button-primary" target="_blank" href="' + esc(M.report.replace(/([?&]post=)0/, '$1' + n.e)) + '">گزارش سئو</a>';
			else if (n.te) btn += '<a class="button button-small" target="_blank" href="' + esc(n.te) + '">ویرایش دسته</a>';
			ui.side.innerHTML = '<h3>' + esc(n.l) + '</h3><p class="ssai-map-url" dir="ltr">' + esc(decodeURIComponent(pageUrl(n.u))) + '</p><p>' + btn + '</p>' +
				tips.map(function (t) { return '<div class="notice notice-' + t[0] + ' inline"><p>' + esc(t[1]) + '</p></div>'; }).join('') +
				'<table class="ssai-map-kv">' + rows.map(function (r) { return '<tr><th>' + esc(r[0]) + '</th><td>' + esc(r[1]) + '</td></tr>'; }).join('') + '</table>' +
				crumbs +
				list('لینک می‌گیرد از', (inE[id] || []).filter(function (e) { return e[2] === 'content' || e[2] === 'menu'; }), 0) +
				list('در متنش لینک می‌دهد به', (outE[id] || []).filter(function (e) { return e[2] === 'content'; }), 1);
		}
		function select(id, center) {
			var el = cy.getElementById(id);
			if (!el.length) return;
			if (el.hasClass('hid')) {
				// Make it visible: clear filters that hide it and open collapsed branches.
				ui.type.value = '';
				if (byId[id] && byId[id].k === 'term') ui.terms.checked = true;
				collapsed = {};
				rebuild(false);
			}
			cy.$(':selected').unselect();
			el.select();
			focus(el);
			details(id);
			if (center) cy.animate({ center: { eles: el }, zoom: Math.max(cy.zoom(), 1) }, { duration: 300 });
		}

		cy.on('tap', 'node', function (ev) { select(ev.target.id(), false); });
		cy.on('tap', function (ev) { if (ev.target === cy) { clearHl(); flt = null; markTiles(); } });
		cy.on('dbltap', 'node', function (ev) {
			if (ui.view.value === 'net') return;
			var id = ev.target.id();
			if (id === G.root || id === LOST) return;
			if (collapsed[id]) delete collapsed[id]; else collapsed[id] = true;
			rebuild(false);
		});
		ui.side.addEventListener('click', function (ev) {
			var a = ev.target.closest('.ssai-map-go');
			if (!a) return;
			ev.preventDefault();
			select(a.getAttribute('data-id'), true);
		});

		/* ---- controls */
		ui.view.addEventListener('change', function () { rebuild(); legend(); });
		ui.color.addEventListener('change', paint);
		ui.size.addEventListener('change', function () { paint(); if (ui.view.value !== 'tree') layout(false); });
		[ui.type, ui.terms, ui.all].forEach(function (c) { c.addEventListener('change', function () { rebuild(); }); });
		$('ssai-map-fit').addEventListener('click', function () { cy.fit(cy.elements().not('.hid'), 30); });
		$('ssai-map-png').addEventListener('click', function () {
			var png = cy.png({ full: true, scale: big ? 1 : 2, bg: getComputedStyle(box).backgroundColor || '#ffffff', maxWidth: 12000, maxHeight: 12000 });
			var a = document.createElement('a');
			a.href = png;
			a.download = 'site-map.png';
			document.body.appendChild(a);
			a.click();
			a.remove();
		});
		var st;
		ui.search.addEventListener('input', function () {
			clearTimeout(st);
			st = setTimeout(function () {
				var q = ui.search.value.trim().toLowerCase();
				clearHl();
				if (q.length < 2) return;
				var hits = G.nodes.filter(function (n) { return n.l.toLowerCase().indexOf(q) >= 0 || n.u.toLowerCase().indexOf(q) >= 0; });
				if (!hits.length) return;
				select(hits[0].id, true);
				hits.forEach(function (n) { cy.getElementById(n.id).addClass('hl').removeClass('faded'); });
			}, 250);
		});

		/* ---- tiles as filters */
		function markTiles() { document.querySelectorAll('.ssai-map-flt').forEach(function (t) { t.classList.toggle('is-on', t.getAttribute('data-flt') === flt); }); }
		function applyFlt(k) {
			flt = flt === k ? null : k;
			markTiles();
			clearHl();
			if (!flt) return;
			var test = { deep: function (n) { return n.st === 'deep'; }, unreach: function (n) { return n.st === 'unreach'; }, no_in: function (n) { return n.k === 'post' && !n.ni && n.i === 0; } }[flt];
			var hits = G.nodes.filter(test);
			if (hits.some(function (n) { return cy.getElementById(n.id).hasClass('hid'); })) { ui.type.value = ''; collapsed = {}; rebuild(false); }
			var col = cy.collection();
			hits.forEach(function (n) { col = col.union(cy.getElementById(n.id)); });
			cy.elements().not('.hid').not(col).addClass('faded');
			col.addClass('hl');
			if (col.length) { cy.fit(col, 60); if (cy.zoom() > 1.2) { cy.zoom(1.2); cy.center(col); } }
			ui.side.innerHTML = '<h3>' + esc(document.querySelector('.ssai-map-flt[data-flt="' + flt + '"] span').textContent) + ' (' + fa(hits.length) + ')</h3><ul>' + hits.slice(0, 60).map(function (n) { return '<li>' + nodeLink(n.id) + (n.d != null ? ' <span class="description">(' + fa(n.d) + ' کلیک)</span>' : '') + '</li>'; }).join('') + '</ul>';
		}
		document.querySelectorAll('.ssai-map-flt').forEach(function (t) {
			var go = function () { applyFlt(t.getAttribute('data-flt')); };
			t.addEventListener('click', go);
			t.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); } });
		});

		// Label colour follows the light / dark switch.
		new MutationObserver(function () { cy.style().selector('node[k != "lost"]').style('color', ink()).update(); }).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });

		paint();
		rebuild();
	}

	document.addEventListener('DOMContentLoaded', function () {
		var r = document.getElementById('ssai-map-run');
		if (r) r.addEventListener('click', function () { run(false); });
		var a = document.getElementById('ssai-map-all');
		if (a) a.addEventListener('click', function () { run(true); });
		start();
	});
})();
