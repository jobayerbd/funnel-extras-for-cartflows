// Generate anchor-based regex patches that turn a stock CartFlows bundle into the modded one.
// usage: node genpatch.js hunks.json stock.js bundleKey out.json
const fs = require('fs');
const path = require('path');
const [hunksPath, stockPath, key, outPath] = process.argv.slice(2);
const hunks = require(path.resolve(hunksPath));
const config = require('./patch-config.js')[key];
const A = fs.readFileSync(stockPath, 'utf8');

const KEYWORDS = new Set('return const let var function if else null typeof new this for of in true false void catch then do while switch case break default try finally throw delete instanceof class extends super async await yield import export from get set static'.split(' '));
const GLOBALS = new Set(['window', 'document', 'console', 'Object', 'String', 'Date', 'Number', 'Math', 'Array', 'JSON', 'Promise', 'Boolean', 'Error', 'Set', 'Map', 'NaN', 'Infinity', 'undefined', 'Intl']);

function tokens(src) {
	const out = [];
	let i = 0;
	while (i < src.length) {
		const c = src[i];
		if (c === '"' || c === "'" || c === '`') {
			let j = i + 1;
			while (j < src.length && src[j] !== c) { if (src[j] === '\\') j++; j++; }
			out.push({ t: 'str', v: src.slice(i, j + 1) });
			i = j + 1;
			continue;
		}
		if (c === '/' && src[i + 1] === '*') {
			const j = src.indexOf('*/', i + 2);
			const end = j < 0 ? src.length : j + 2;
			out.push({ t: 'str', v: src.slice(i, end) });
			i = end;
			continue;
		}
		const num = /^\d[\w.]*/.exec(src.slice(i, i + 40));
		if (num) { out.push({ t: 'other', v: num[0] }); i += num[0].length; continue; }
		const m = /^[A-Za-z_$][\w$]*/.exec(src.slice(i, i + 80));
		if (m) { out.push({ t: 'id', v: m[0] }); i += m[0].length; continue; }
		out.push({ t: 'other', v: c });
		i++;
	}
	return out;
}

function isMinified(toks, k) {
	const v = toks[k].v;
	if (v.length > 3 || KEYWORDS.has(v) || GLOBALS.has(v)) return false;
	const prev = toks[k - 1], next = toks[k + 1];
	if (prev && prev.t === 'other' && prev.v === '.' && !(toks[k - 2] && toks[k - 2].v === '.')) return false; // property access (not spread)
	if (next && next.t === 'other' && next.v === ':' && prev && prev.t === 'other' && (prev.v === '{' || prev.v === ',')) return false; // object key
	return true;
}

const esc = (s) => s.replace(/[.*+?^${}()|[\]\\\/~#-]/g, '\\$&');
const escRep = (s) => s.replace(/\\/g, '\\\\').replace(/\$/g, '\\$');

function buildFind(src) {
	const toks = tokens(src);
	const map = new Map();
	let pat = '';
	toks.forEach((tk, k) => {
		if (tk.t === 'id' && isMinified(toks, k)) {
			if (map.has(tk.v)) pat += '\\' + map.get(tk.v);
			else { map.set(tk.v, map.size + 1); pat += '([\\w$]+)'; }
		} else pat += esc(tk.v);
	});
	return { pat, map };
}

// segments: [{src, inserted:bool}] - inserted text comes from the mod, the rest from stock.
function buildReplace(segments, map, cfg) {
	const unresolved = new Set();
	let rep = '';
	for (const seg of segments) {
		const toks = tokens(seg.src);
		toks.forEach((tk, k) => {
			if (!(tk.t === 'id' && isMinified(toks, k))) { rep += escRep(tk.v); return; }
			const v = tk.v;
			if (seg.inserted) {
				const o = cfg.outer && cfg.outer[v];
				if (o && o.startsWith('SYM:')) { rep += '{{' + o.slice(4) + '}}'; return; }
				if (o && o.startsWith('cap:')) {
					const n = map.get(o.slice(4));
					if (!n) throw new Error('capture ' + o + ' missing');
					rep += '${' + n + '}';
					return;
				}
				// A name that also occurs in the matched stock code refers to that stock variable: reuse its capture.
				if (map.has(v)) { rep += '${' + map.get(v) + '}'; return; }
				// Otherwise it is a new local of the injected code: prefix it so it cannot clash with stock names.
				if (cfg.locals) { rep += 'fi_' + v; return; }
			}
			if (map.has(v)) { rep += '${' + map.get(v) + '}'; return; }
			unresolved.add(v);
			rep += v;
		});
	}
	return { rep, unresolved: [...unresolved] };
}

const merged = [];
for (const h of hunks) {
	const last = merged[merged.length - 1];
	if (last && h.at - last.end < 260) {
		last.parts.push(h);
		last.end = h.at + h.old.length;
	} else merged.push({ start: h.at, end: h.at + h.old.length, parts: [h] });
}

const countMatches = (pat) => (A.match(new RegExp(pat, 'g')) || []).length;
const cutStart = (s) => { const k = s.search(/[,;{(]/); return k < 0 ? s : s.slice(k + 1); };
const cutEnd = (s) => { const k = Math.max(s.lastIndexOf(','), s.lastIndexOf(';')); return k < 0 ? s : s.slice(0, k + 1); };

const patches = [];
merged.forEach((m, idx) => {
	const cfg = (config.patches && config.patches[idx + 1]) || {};
	let before = 0, after = 0, res;
	for (let grow = 0; grow < 40; grow++) {
		let pre;
		if (cfg.beforeFrom) {
			const k = A.lastIndexOf(cfg.beforeFrom, m.start);
			if (k < 0) throw new Error('beforeFrom not found for #' + (idx + 1));
			pre = A.slice(k, m.start);
		} else pre = cutStart(A.slice(Math.max(0, m.start - before), m.start));
		const post = cutEnd(A.slice(m.end, m.end + after));
		const oldSrc = pre + A.slice(m.start, m.end) + post;
		const segments = [{ src: pre, inserted: false }];
		let cur = m.start;
		for (const p of m.parts) {
			segments.push({ src: A.slice(cur, p.at), inserted: false });
			segments.push({ src: p.neu, inserted: true });
			cur = p.at + p.old.length;
		}
		segments.push({ src: A.slice(cur, m.end) + post, inserted: false });
		const f = buildFind(oldSrc);
		const n = oldSrc.length >= 24 ? countMatches(f.pat) : 0;
		res = { oldSrc, segments, f, n };
		if (n === 1) break;
		before += 40; after += 40;
	}
	const r = buildReplace(res.segments, res.f.map, cfg);
	patches.push({ id: key + '-' + String(idx + 1).padStart(2, '0'), find: res.f.pat, replace: r.rep, matches: res.n, unresolved: r.unresolved });
});

fs.writeFileSync(outPath, JSON.stringify({ symbols: config.symbols, patches: patches.filter((p, i) => !((config.patches && config.patches[i + 1]) || {}).skip).map(({ id, find, replace }) => ({ id, find, replace })) }, null, 1));
for (const p of patches) console.log(p.id, 'matches=' + p.matches, p.unresolved.length ? 'UNRESOLVED ' + p.unresolved.join(',') : '');
