/* ═══════════════════════════════════════════════════════════════════
   Ядро: утилиты, форматирование, иконки, запросы к API, состояние.
   Без фреймворков: страница — это функция, которая рисует HTML-строку
   и вешает обработчики делегированием.
   ═══════════════════════════════════════════════════════════════════ */
'use strict';

const App = window.App = {
	boot: JSON.parse(document.getElementById('boot').textContent),
	csrf: document.querySelector('meta[name="csrf"]').content,
	views: {},
	cache: new Map(),
};
App.base = App.boot.base || '/';

// ─────────────────────────── DOM ───────────────────────────
const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

function html(strings, ...values) {
	// шаблон с экранированием: ${x} — текст, ${raw(x)} — готовая разметка
	let out = '';
	strings.forEach((s, i) => {
		out += s;
		if (i < values.length) {
			const v = values[i];
			if (v == null || v === false) return;
			if (Array.isArray(v)) out += v.join('');
			else if (v && v.__raw) out += v.html;
			else out += esc(v);
		}
	});
	return { __raw: true, html: out, toString() { return out; } };
}
const raw = (s) => ({ __raw: true, html: String(s ?? ''), toString() { return this.html; } });

function el(markup) {
	const t = document.createElement('template');
	t.innerHTML = String(markup).trim();
	return t.content.firstElementChild;
}

const nextFrame = () => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const debounce = (fn, ms) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };

// ─────────────────────────── Формат ───────────────────────────
const NBSP = ' ';
const nf0 = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 0 });
const nf2 = new Intl.NumberFormat('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const nf1 = new Intl.NumberFormat('ru-RU', { minimumFractionDigits: 1, maximumFractionDigits: 1 });

const Fmt = {
	/** копейки → «1 500 ₽» (копейки показываем, только если они есть) */
	money(k, { sign = false } = {}) {
		if (k == null) return '—';
		const neg = k < 0;
		const a = Math.abs(k);
		const s = a % 100 === 0 ? nf0.format(a / 100) : nf2.format(a / 100);
		return (neg ? '−' : sign && k > 0 ? '+' : '') + s + NBSP + '₽';
	},
	/** компактно для осей и тесных мест: 12,5 тыс. ₽ */
	moneyShort(k) {
		const r = Math.abs(k) / 100;
		const neg = k < 0 ? '−' : '';
		if (r >= 1e6) return neg + nf1.format(r / 1e6).replace(',0', '') + NBSP + 'млн';
		if (r >= 1e4) return neg + nf1.format(r / 1e3).replace(',0', '') + NBSP + 'тыс';
		return neg + nf0.format(r);
	},
	/** копейки → строка для поля ввода: 1500 или 1500,50 */
	moneyInput(k) {
		if (k == null || k === '') return '';
		const a = Math.abs(k);
		const s = a % 100 === 0 ? String(a / 100) : (a / 100).toFixed(2).replace('.', ',');
		return (k < 0 ? '-' : '') + s.replace(/\B(?=(\d{3})+(?!\d))/g, NBSP);
	},
	int: (n) => (n == null ? '—' : nf0.format(n)),
	qty: (n) => (n == null ? '—' : nf0.format(n) + NBSP + 'шт.'),
	pct(v) {
		if (v == null || Number.isNaN(v)) return '—';
		return nf1.format(v).replace(/,0$/, '') + '%';
	},
	date(iso) {
		if (!iso) return '—';
		const [y, m, d] = iso.slice(0, 10).split('-');
		return `${d}.${m}.${y}`;
	},
	dateShort(iso) {
		const d = parseISO(iso);
		return d.getDate() + NBSP + MONTHS_SHORT[d.getMonth()];
	},
	/** UTC из базы → местное время браузера */
	datetime(utc) {
		if (!utc) return '—';
		const d = new Date(utc.replace(' ', 'T') + 'Z');
		return d.toLocaleString('ru-RU', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
	},
	relative(utc) {
		if (!utc) return '—';
		const d = new Date(utc.replace(' ', 'T') + 'Z');
		const s = Math.round((Date.now() - d.getTime()) / 1000);
		if (s < 60) return 'только что';
		if (s < 3600) return Math.floor(s / 60) + NBSP + 'мин назад';
		if (s < 86400) return Math.floor(s / 3600) + NBSP + 'ч назад';
		return Fmt.datetime(utc);
	},
	mp: (code) => ({ ozon: 'Ozon', wb: 'Wildberries' }[code] || 'Без площадки'),
	mpShort: (code) => ({ ozon: 'Ozon', wb: 'WB' }[code] || '—'),
	plural(n, one, few, many) {
		const a = Math.abs(n) % 100, b = a % 10;
		if (a > 10 && a < 20) return many;
		if (b > 1 && b < 5) return few;
		if (b === 1) return one;
		return many;
	},
};

const MONTHS = ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];
const MONTHS_GEN = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
const MONTHS_SHORT = ['янв', 'фев', 'мар', 'апр', 'мая', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];

// ─────────────────────────── Даты ───────────────────────────
function parseISO(iso) {
	const [y, m, d] = iso.slice(0, 10).split('-').map(Number);
	return new Date(y, m - 1, d);
}
function toISO(d) {
	return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}
function todayISO() { return toISO(new Date()); }
function addDays(iso, n) { const d = parseISO(iso); d.setDate(d.getDate() + n); return toISO(d); }

/** «1–31 декабря 2026», «5 ноября – 3 декабря 2026» */
function rangeLabel(from, to) {
	const a = parseISO(from), b = parseISO(to);
	if (from === to) return `${a.getDate()} ${MONTHS_GEN[a.getMonth()]} ${a.getFullYear()}`;
	if (a.getFullYear() === b.getFullYear()) {
		if (a.getMonth() === b.getMonth()) return `${a.getDate()}–${b.getDate()} ${MONTHS_GEN[b.getMonth()]} ${b.getFullYear()}`;
		return `${a.getDate()} ${MONTHS_GEN[a.getMonth()]} – ${b.getDate()} ${MONTHS_GEN[b.getMonth()]} ${b.getFullYear()}`;
	}
	return `${Fmt.date(from)} – ${Fmt.date(to)}`;
}

// ─────────────────────────── Иконки ───────────────────────────
// Свой набор: линия 1.75, скругления — один стиль на весь интерфейс.
const ICONS = {
	dashboard: '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
	operations: '<path d="M7 7h11l-3-3"/><path d="M17 17H6l3 3"/>',
	stock: '<path d="M3 8l9-5 9 5v8l-9 5-9-5z"/><path d="M3 8l9 5 9-5"/><path d="M12 13v8"/>',
	assistant: '<path d="M12 3l1.8 4.6L18.5 9.4l-4.7 1.8L12 16l-1.8-4.8L5.5 9.4l4.7-1.8z"/><path d="M19 15l.8 2 2 .8-2 .8-.8 2-.8-2-2-.8 2-.8z"/>',
	settings: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
	help: '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.2a2.6 2.6 0 0 1 5 .9c0 1.7-2.5 2.3-2.5 3.9"/><circle cx="12" cy="17.2" r=".6" fill="currentColor"/>',
	menu: '<path d="M4 7h16M4 12h16M4 17h16"/>',
	close: '<path d="M6 6l12 12M18 6L6 18"/>',
	plus: '<path d="M12 5v14M5 12h14"/>',
	more: '<circle cx="5" cy="12" r="1.3" fill="currentColor"/><circle cx="12" cy="12" r="1.3" fill="currentColor"/><circle cx="19" cy="12" r="1.3" fill="currentColor"/>',
	chevDown: '<path d="M6 9l6 6 6-6"/>',
	chevRight: '<path d="M9 6l6 6-6 6"/>',
	chevLeft: '<path d="M15 6l-6 6 6 6"/>',
	chevUpDown: '<path d="M8 9l4-4 4 4M8 15l4 4 4-4"/>',
	calendar: '<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/>',
	check: '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
	truck: '<path d="M3 6.5h11v10H3z"/><path d="M14 10h4l3 3.2v3.3h-7"/><circle cx="7" cy="17.5" r="1.8"/><circle cx="17" cy="17.5" r="1.8"/>',
	edit: '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="M13.5 6.5l4 4"/>',
	trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
	eye: '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
	eyeOff: '<path d="M3 3l18 18"/><path d="M10.6 5.1A10.6 10.6 0 0 1 12 5c6.4 0 10 7 10 7a17 17 0 0 1-3.1 3.9M6.1 6.2C3.6 7.9 2 12 2 12s3.6 7 10 7c1.6 0 3-.4 4.2-1"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/>',
	logout: '<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3"/><path d="M10 17l-5-5 5-5M5 12h11"/>',
	refresh: '<path d="M20 11A8 8 0 0 0 5.6 6.5L4 8"/><path d="M4 4v4h4"/><path d="M4 13a8 8 0 0 0 14.4 4.5L20 16"/><path d="M20 20v-4h-4"/>',
	key: '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M17 6l3 3M15 8l2 2"/>',
	arrowUpRight: '<path d="M7 17L17 7M8 7h9v9"/>',
	info: '<circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><circle cx="12" cy="7.8" r=".6" fill="currentColor"/>',
	alert: '<path d="M12 3l9.5 17h-19z"/><path d="M12 10v4"/><circle cx="12" cy="17" r=".6" fill="currentColor"/>',
	success: '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.7 2.7L16 10"/>',
	error: '<circle cx="12" cy="12" r="9"/><path d="M15 9l-6 6M9 9l6 6"/>',
	trendUp: '<path d="M3 17l6-6 4 4 8-8"/><path d="M14 7h7v7"/>',
	trendDown: '<path d="M3 7l6 6 4-4 8 8"/><path d="M14 17h7v-7"/>',
	coins: '<ellipse cx="9" cy="7" rx="6" ry="3"/><path d="M3 7v5c0 1.7 2.7 3 6 3s6-1.3 6-3V7"/><path d="M9 15v2c0 1.7 2.7 3 6 3s6-1.3 6-3v-5c0-1.7-2.7-3-6-3"/>',
	box: '<path d="M3 8l9-5 9 5v8l-9 5-9-5z"/><path d="M3 8l9 5 9-5"/>',
	cart: '<circle cx="9" cy="20" r="1.4"/><circle cx="18" cy="20" r="1.4"/><path d="M2.5 3.5h3l2.6 12h11l2-8.5H7"/>',
	inbox: '<path d="M3 13l3-8h12l3 8v6H3z"/><path d="M3 13h5l1.5 2.5h5L16 13h5"/>',
	receipt: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
	send: '<path d="M4 12l16-8-6 16-2.5-6.5z"/><path d="M11.5 13.5L20 4"/>',
	undo: '<path d="M9 14L4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>',
	search: '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
	lock: '<rect x="4.5" y="10.5" width="15" height="10" rx="2"/><path d="M8 10.5V7a4 4 0 0 1 8 0v3.5"/>',
	cloud: '<path d="M7 18a5 5 0 0 1-.6-10A6.5 6.5 0 0 1 19 9.5 4.3 4.3 0 0 1 18 18z"/>',
	user: '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
	shield: '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z"/>',
	palette: '<path d="M12 3a9 9 0 1 0 0 18c1.2 0 2-.9 2-2 0-.6-.2-1-.5-1.4-.3-.4-.5-.8-.5-1.3 0-1.1.9-2 2-2h2.3A4.7 4.7 0 0 0 22 9.6C21.4 5.8 17.1 3 12 3z"/><circle cx="7.5" cy="11.5" r="1.3" fill="currentColor"/><circle cx="10" cy="7.5" r="1.3" fill="currentColor"/><circle cx="15" cy="7.5" r="1.3" fill="currentColor"/>',
	list: '<path d="M8 6h13M8 12h13M8 18h13"/><circle cx="3.5" cy="6" r="1" fill="currentColor"/><circle cx="3.5" cy="12" r="1" fill="currentColor"/><circle cx="3.5" cy="18" r="1" fill="currentColor"/>',
	sparkle: '<path d="M12 3l1.8 4.6L18.5 9.4l-4.7 1.8L12 16l-1.8-4.8L5.5 9.4l4.7-1.8z"/>',
	database: '<ellipse cx="12" cy="5.5" rx="8" ry="3"/><path d="M4 5.5v13c0 1.7 3.6 3 8 3s8-1.3 8-3v-13"/><path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
	tag: '<path d="M3 12V4a1 1 0 0 1 1-1h8l9 9-9 9z"/><circle cx="7.5" cy="7.5" r="1.3" fill="currentColor"/>',
	archive: '<rect x="3" y="4" width="18" height="5" rx="1"/><path d="M5 9v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9M10 13h4"/>',
};
const icon = (name, cls = '') => raw(`<svg class="i ${cls}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICONS[name] || ''}</svg>`);

// ─────────────────────────── API ───────────────────────────
class ApiError extends Error {
	constructor(message, status, fields) { super(message); this.status = status; this.fields = fields || {}; }
}

async function api(route, { params = null, body = null, method = null } = {}) {
	const q = new URLSearchParams({ r: route });
	if (params) for (const [k, v] of Object.entries(params)) if (v != null && v !== '') q.set(k, v);
	const opts = { method: method || (body ? 'POST' : 'GET'), headers: { Accept: 'application/json' }, credentials: 'same-origin' };
	if (opts.method === 'POST') {
		opts.headers['Content-Type'] = 'application/json';
		opts.headers['X-CSRF-Token'] = App.csrf;
		opts.body = JSON.stringify(body || {});
	}
	let res;
	try {
		res = await fetch(App.base + 'api.php?' + q.toString(), opts);
	} catch (e) {
		throw new ApiError('Нет связи с сервером. Проверьте интернет и повторите', 0);
	}
	let data = null;
	try { data = await res.json(); } catch (e) { /* не JSON */ }
	if (res.status === 401 && route !== 'auth.login') {
		toast({ type: 'info', title: 'Сеанс завершён', text: 'Войдите заново' });
		setTimeout(() => location.reload(), 900);
		throw new ApiError('Войдите заново', 401);
	}
	if (!res.ok || !data || data.ok === false) {
		const err = data && data.error ? data.error : { message: 'Сервер ответил ошибкой ' + res.status };
		throw new ApiError(err.message, res.status, err.fields);
	}
	return data.data;
}

// ─────────────────────────── Состояние фильтров ───────────────────────────
// Период и площадка общие для всех разделов: выбрал на сводке — увидел то же в операциях.
const State = {
	period: null,     // { preset, from, to }
	mp: '',           // '' | 'ozon' | 'wb'
	listeners: new Set(),
	set(patch) {
		Object.assign(this, patch);
		try { sessionStorage.setItem('expim.filters', JSON.stringify({ period: this.period, mp: this.mp })); } catch (e) { /* приватный режим */ }
		this.listeners.forEach((fn) => fn());
	},
	params() {
		return { from: this.period.from, to: this.period.to, mp: this.mp || null };
	},
};

const PRESETS = [
	{ id: 'all', label: 'Весь период' },
	{ id: 'month', label: 'Этот месяц' },
	{ id: 'last_month', label: 'Прошлый месяц' },
	{ id: '7d', label: 'Последние 7 дней' },
	{ id: '30d', label: 'Последние 30 дней' },
	{ id: '90d', label: 'Последние 90 дней' },
	{ id: 'year', label: 'Этот год' },
];

function presetRange(id) {
	const t = todayISO();
	const d = parseISO(t);
	const b = App.bounds || { min: t, max: t };
	switch (id) {
		case 'month': return { from: toISO(new Date(d.getFullYear(), d.getMonth(), 1)), to: toISO(new Date(d.getFullYear(), d.getMonth() + 1, 0)) };
		case 'last_month': return { from: toISO(new Date(d.getFullYear(), d.getMonth() - 1, 1)), to: toISO(new Date(d.getFullYear(), d.getMonth(), 0)) };
		case '7d': return { from: addDays(t, -6), to: t };
		case '30d': return { from: addDays(t, -29), to: t };
		case '90d': return { from: addDays(t, -89), to: t };
		case 'year': return { from: `${d.getFullYear()}-01-01`, to: `${d.getFullYear()}-12-31` };
		default: return { from: b.min, to: b.max };
	}
}
