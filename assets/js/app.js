/* ═══════════════════════════════════════════════════════════════════
   Каркас: вход, навигация, маршруты, справка.
   ═══════════════════════════════════════════════════════════════════ */
'use strict';

const NAV = [
	{ id: 'dashboard', label: 'Сводка', icon: 'dashboard', href: '#/dashboard' },
	{ id: 'operations', label: 'Операции', icon: 'operations', href: '#/operations/sales' },
	{ id: 'stock', label: 'Склад', icon: 'stock', href: '#/stock/balance' },
	{ id: 'assistant', label: 'Ассистент', icon: 'assistant', href: '#/assistant' },
	{ id: 'settings', label: 'Настройки', icon: 'settings', href: '#/settings/profile' },
];

const Router = {
	cleanup: null,
	current: null,
	parse() {
		const h = location.hash.replace(/^#\/?/, '');
		const [section = 'dashboard', sub = ''] = h.split('/');
		return { section, sub };
	},
	async go() {
		const { section, sub } = this.parse();
		const view = App.views[section];
		if (!view) { location.replace('#/dashboard'); return; }
		Popover.closeAll();
		Layers.closeAll();
		Tooltip.hide();
		document.getElementById('app').classList.remove('is-nav-open');
		if (this.cleanup) { try { this.cleanup(); } catch (e) { /* ничего */ } this.cleanup = null; }

		const page = document.getElementById('page');
		const sameSection = this.current && this.current.section === section;
		this.current = { section, sub };
		$$('.nav__item').forEach((a) => a.classList.toggle('is-active', a.dataset.nav === section));
		$$('.nav__item').forEach((a) => a.toggleAttribute('aria-current', a.dataset.nav === section));
		document.getElementById('page-title').textContent = view.title;
		document.title = view.title + ' · EXPIM';
		document.getElementById('topbar-tools').innerHTML = '';

		if (!sameSection) {
			page.classList.remove('is-entering');
			void page.offsetWidth;
			page.classList.add('is-entering');
			window.scrollTo({ top: 0 });
		}
		const res = view.render(page, sub);
		this.cleanup = res && typeof res === 'function' ? res : null;
	},
};

// ─────────────────────────── Вход ───────────────────────────
function initLogin() {
	const form = document.getElementById('login-form');
	const btn = form.querySelector('button[type=submit]');
	// поля на странице входа нарисованы сервером — дописываем им контейнер ошибки
	$$('.field', form).forEach((f) => {
		const input = f.querySelector('input');
		f.dataset.field = input.name;
		const err = f.querySelector('.field__error');
		if (err && !err.firstElementChild) err.appendChild(document.createElement('span'));
		const tg = f.querySelector('[data-toggle-password]');
		if (tg) tg.innerHTML = String(icon('eye'));
	});
	form.addEventListener('input', (e) => { const f = e.target.closest('.field'); if (f) Form.clearField(f); });
	form.addEventListener('submit', async (e) => {
		e.preventDefault();
		const v = Form.values(form);
		const errs = {};
		if (!v.login.trim()) errs.login = 'Введите логин';
		if (!v.password) errs.password = 'Введите пароль';
		if (Form.errors(form, errs)) return;
		try {
			await Form.submit(btn, form, () => api('auth.login', { body: v }));
			btn.classList.add('is-busy');
			location.href = App.base;
		} catch (err) { /* показано в полях */ }
	});
	document.querySelector('[data-fill-demo]').addEventListener('click', () => {
		form.login.value = 'admin';
		form.password.value = 'expim2026';
		Form.clear(form);
		btn.focus();
	});
	document.querySelector('[data-reset-demo]').addEventListener('click', async () => {
		const ok = await confirmDialog({ title: 'Начать с исходных данных?', text: 'Создадим новую копию демо-базы с тестовыми данными задания. Ваши изменения в прежней копии останутся там, но войти в неё будет нельзя.', ok: 'Начать заново' });
		if (!ok) return;
		try {
			await api('auth.reset', { body: {} });
			location.href = App.base;
		} catch (e) { toastError(e); }
	});
	form.login.focus();
}

// ─────────────────────────── Каркас приложения ───────────────────────────
function applyTheme(theme) {
	document.documentElement.dataset.theme = theme;
}

function renderNav() {
	document.getElementById('nav').innerHTML = NAV.map((n) => String(html`<a class="nav__item" href="${n.href}" data-nav="${n.id}">${icon(n.icon)}<span>${n.label}</span></a>`)).join('');
}

function initials(name) {
	return String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('');
}
function avatarHTML(user, cls = '') {
	return html`<span class="avatar ${cls}" data-color="${user.avatar_color}">${initials(user.name)}</span>`;
}

function renderUserChip() {
	const u = App.user;
	document.getElementById('sidebar-user').innerHTML = String(html`<button class="user-chip" type="button" data-user-menu aria-haspopup="menu">
		${avatarHTML(u)}
		<span class="user-chip__text"><span class="user-chip__name">${u.name}</span><span class="user-chip__sub">${u.position || u.login}${App.company ? ' · ' + App.company : ''}</span></span>
		${icon('chevUpDown', 'user-chip__more')}
	</button>`);
}

async function logout() {
	try {
		await api('auth.logout', { body: {} });
	} catch (e) { /* выходим в любом случае */ }
	location.href = App.base;
}

async function initApp() {
	App.user = App.boot.user;
	applyTheme(App.user.theme);
	renderNav();

	// фильтры: восстановить из сессии браузера или взять период из настроек
	let saved = null;
	try { saved = JSON.parse(sessionStorage.getItem('expim.filters') || 'null'); } catch (e) { saved = null; }

	try {
		const me = await api('me');
		App.bounds = me.bounds;
		App.meta = me;
		App.company = me.company;
		App.user = me.user;
	} catch (e) {
		toastError(e);
		return;
	}
	renderUserChip();
	if (saved && saved.period && saved.period.from) {
		State.period = saved.period;
		State.mp = saved.mp || '';
	} else {
		const preset = App.user.default_period || 'all';
		State.period = { preset, ...presetRange(preset) };
		State.mp = '';
	}

	document.addEventListener('click', (e) => {
		if (e.target.closest('[data-open-sidebar]')) document.getElementById('app').classList.add('is-nav-open');
		if (e.target.closest('[data-close-sidebar]')) document.getElementById('app').classList.remove('is-nav-open');
		if (e.target.closest('[data-help]')) openHelp();
		const um = e.target.closest('[data-user-menu]');
		if (um) {
			openMenu(um, [
				{ label: 'Профиль', icon: 'user', onClick: () => { location.hash = '#/settings/profile'; } },
				{ label: 'Подключения', icon: 'key', onClick: () => { location.hash = '#/settings/connections'; } },
				{ label: 'Справка', icon: 'help', onClick: openHelp },
				'sep',
				{ label: 'Выйти', icon: 'logout', onClick: logout },
			]);
		}
	});
	const helpBtn = document.querySelector('[data-help]');
	helpBtn.innerHTML = String(icon('help'));
	document.querySelector('[data-open-sidebar]').innerHTML = String(icon('menu'));

	window.addEventListener('hashchange', () => Router.go());
	if (!location.hash || location.hash === '#' || location.hash === '#/') location.replace('#/dashboard');
	Router.go();
}

/** Перечитать справочники (товары) после правок в разделе «Склад». */
async function refreshMeta() {
	try {
		const me = await api('me');
		App.bounds = me.bounds;
		App.meta = me;
		App.company = me.company;
		App.user = me.user;
		renderUserChip();
	} catch (e) { /* не критично */ }
}

function productOptions() {
	return (App.meta.products || []).map((p) => ({ value: String(p.id), label: p.name, sub: p.sku }));
}
const MP_OPTIONS = [
	{ value: 'ozon', label: 'Ozon', prefix: '<span class="mp-logo mp-logo--ozon" style="width:20px;height:20px;border-radius:6px;font-size:8px">OZ</span>' },
	{ value: 'wb', label: 'Wildberries', prefix: '<span class="mp-logo mp-logo--wb" style="width:20px;height:20px;border-radius:6px;font-size:8px">WB</span>' },
];
const mpBadge = (code) => html`<span class="mp mp--${code || 'none'}">${Fmt.mpShort(code)}</span>`;
const srcBadge = (source) => source === 'manual'
	? html`<span class="src">${icon('edit')}Вручную</span>`
	: html`<span class="src">${icon('cloud')}API ${Fmt.mpShort(source)}</span>`;

/** Панель фильтров «период + площадка» — одна на все разделы. */
function filtersHTML({ mp = true } = {}) {
	return html`${PeriodPicker.button()}${mp ? segHTML('mp', [{ value: '', label: 'Все площадки' }, { value: 'ozon', label: 'Ozon' }, { value: 'wb', label: 'WB' }], State.mp) : ''}`;
}
function bindFilters(root, onChange) {
	const pb = root.querySelector('[data-period]');
	if (pb) pb.addEventListener('click', () => PeriodPicker.open(pb));
	const seg = root.querySelector('[data-seg="mp"]');
	if (seg) {
		seg.addEventListener('click', (e) => {
			const b = e.target.closest('.seg__btn');
			if (!b || b.dataset.value === State.mp) return;
			Seg.set(seg, b.dataset.value);
			State.set({ mp: b.dataset.value });
		});
	}
	const listener = () => {
		if (pb) pb.querySelector('.select-btn__value span:last-child').textContent = PeriodPicker.label();
		onChange();
	};
	State.listeners.add(listener);
	return () => State.listeners.delete(listener);
}

document.addEventListener('DOMContentLoaded', () => {
	if (document.body.classList.contains('is-login')) initLogin();
	else initApp();
});
