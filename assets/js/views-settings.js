/* ═══════════════════════════════════════════════════════════════════
   Настройки: профиль, безопасность, подключения, оформление, журнал.
   ═══════════════════════════════════════════════════════════════════ */
'use strict';

const SETTINGS_TABS = [
	{ value: 'profile', label: 'Профиль', icon: 'user' },
	{ value: 'security', label: 'Безопасность', icon: 'shield' },
	{ value: 'connections', label: 'Подключения', icon: 'key' },
	{ value: 'appearance', label: 'Оформление', icon: 'palette' },
	{ value: 'log', label: 'Журнал', icon: 'list' },
];
// Что сказать на пустой карточке подключения, кроме «где взять ключ»
const EMPTY_NOTES = {
	openai: ['Ключ проверим запросом к OpenAI и покажем доступные модели', 'Хранится зашифрованным и виден только в вашей копии демо'],
	default: ['Формат ключа проверим сразу при вводе', 'Хранится зашифрованным, в интерфейсе — только маска'],
};
const AVATAR_COLORS ={ indigo: '#3352e0', teal: '#0f8a7e', amber: '#b26b00', rose: '#c43c6a', violet: '#6a4ce2', slate: '#4b5565' };

App.views.settings = {
	title: 'Настройки',
	render(page, sub) {
		const tab = SETTINGS_TABS.some((t) => t.value === sub) ? sub : 'profile';
		page.innerHTML = String(html`
			<div class="toolbar"><div class="toolbar__group">${segHTML('tab', SETTINGS_TABS.map((t) => ({ ...t, label: t.label })), tab, 'seg--lg')}</div></div>
			<div id="settings"></div>`);
		Seg.sync(page);
		page.querySelector('[data-seg="tab"]').addEventListener('click', (e) => {
			const b = e.target.closest('.seg__btn');
			if (b && b.dataset.value !== tab) location.hash = '#/settings/' + b.dataset.value;
		});
		const box = page.querySelector('#settings');
		const views = { profile: profileView, security: securityView, connections: connectionsView, appearance: appearanceView, log: logView };
		const cleanup = views[tab](box);
		return () => { App.views.settings.refresh = null; if (typeof cleanup === 'function') cleanup(); };
	},
};

function settingsRow(title, text, content) {
	return html`<div class="settings-row"><div><div class="settings-row__title">${title}</div><div class="settings-row__text">${text}</div></div><div>${content}</div></div>`;
}

// ─────────────────────────── Профиль ───────────────────────────
function profileView(box) {
	const u = App.user;
	let color = u.avatar_color;
	box.innerHTML = String(html`<section class="card"><div class="card__body" style="padding-top:8px;padding-bottom:8px">
		<form id="profile-form" novalidate>
		${settingsRow('Фото профиля', 'Инициалы на цветном фоне — видны в меню слева', html`<div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap">
			<span id="avatar-preview">${avatarHTML(u, 'avatar--lg')}</span>
			<div class="colors" role="radiogroup" aria-label="Цвет">${Object.entries(AVATAR_COLORS).map(([k, c]) => html`<button class="color-dot ${k === color ? 'is-active' : ''}" type="button" role="radio" aria-checked="${k === color}" aria-label="${k}" data-color="${k}" style="--c:${c}"></button>`)}</div>
		</div>`)}
		${settingsRow('Личные данные', 'Имя показывается в интерфейсе и в журнале действий', html`<div class="form-grid">
			${F.text('name', 'Имя', { value: u.name, cls: 'span-2' })}
			${F.text('email', 'Почта', { value: u.email, optional: true, type: 'email' })}
			${F.text('position', 'Должность', { value: u.position, optional: true })}
		</div>`)}
		${settingsRow('Вход', 'Логин менять нельзя — по нему вас находит система', html`<div class="form-grid">
			${F.text('login_ro', 'Логин', { value: u.login, attrs: 'readonly', inputCls: 'input--mono' })}
			${F.text('last_ro', 'Последний вход', { value: Fmt.datetime(u.last_login_at), attrs: 'readonly' })}
		</div>`)}
		<div class="settings-row" style="grid-template-columns:1fr"><div class="form-actions"><button class="btn btn--primary" type="submit">Сохранить профиль</button></div></div>
		</form>
	</div></section>
	<section class="card" style="margin-top:20px"><div class="card__body" style="padding-top:8px;padding-bottom:8px"><form id="company-form" novalidate>
		${settingsRow('Компания', 'Название в меню и в подсказках ассистента', html`<div class="form" style="gap:12px">${F.text('company_name', 'Название', { value: App.company || '' })}<div class="form-actions"><button class="btn" type="submit">Сохранить</button></div></div>`)}
	</form></div></section>`);

	const form = box.querySelector('#profile-form');
	Form.bind(form);
	form.querySelector('.colors').addEventListener('click', (e) => {
		const b = e.target.closest('[data-color]');
		if (!b) return;
		color = b.dataset.color;
		$$('.color-dot', form).forEach((d) => { const on = d === b; d.classList.toggle('is-active', on); d.setAttribute('aria-checked', on); });
		box.querySelector('#avatar-preview .avatar').dataset.color = color;
	});
	form.addEventListener('input', (e) => {
		if (e.target.name === 'name') box.querySelector('#avatar-preview .avatar').textContent = initials(e.target.value);
	});
	form.addEventListener('submit', async (e) => {
		e.preventDefault();
		const v = Form.values(form);
		try {
			const r = await Form.submit(form.querySelector('[type=submit]'), form, () => api('settings.profile', { body: { name: v.name, email: v.email, position: v.position, avatar_color: color } }));
			App.user = r.user;
			renderUserChip();
			toast({ title: 'Профиль сохранён' });
		} catch (err) { /* в полях */ }
	});

	const cf = box.querySelector('#company-form');
	Form.bind(cf);
	cf.addEventListener('submit', async (e) => {
		e.preventDefault();
		try {
			const r = await Form.submit(cf.querySelector('[type=submit]'), cf, () => api('settings.company', { body: Form.values(cf) }));
			App.company = r.company;
			renderUserChip();
			toast({ title: 'Название сохранено' });
		} catch (err) { /* в полях */ }
	});
}

// ─────────────────────────── Безопасность ───────────────────────────
function passwordScore(p) {
	if (!p) return 0;
	let s = 0;
	if (p.length >= 8) s++;
	if (p.length >= 12) s++;
	if (/\p{L}/u.test(p) && /\d/.test(p)) s++;
	if (/[^\p{L}\d]/u.test(p) || (/[a-zа-я]/.test(p) && /[A-ZА-Я]/.test(p))) s++;
	return Math.max(1, Math.min(4, s));
}

function securityView(box) {
	const u = App.user;
	box.innerHTML = String(html`<section class="card"><div class="card__body" style="padding-top:8px;padding-bottom:8px">
		<form id="pass-form" novalidate>
		${settingsRow('Смена пароля', html`Не короче 8 символов, буквы и цифры. ${u.password_changed_at ? 'Последняя смена: ' + Fmt.datetime(u.password_changed_at) : 'Сейчас стоит демо-пароль.'}`, html`<div class="form" style="max-width:420px">
			${F.password('current', 'Текущий пароль', { autocomplete: 'current-password' })}
			${F.wrap('new', 'Новый пароль', html`<div class="input-wrap"><input class="input" id="f-new" name="new" type="password" autocomplete="new-password"><button class="input-wrap__btn" type="button" data-toggle-password aria-label="Показать пароль">${icon('eye')}</button></div><div class="strength" data-level="0" aria-hidden="true"><i></i><i></i><i></i><i></i></div>`)}
			${F.password('confirm', 'Повторите новый пароль')}
			<div class="form-actions" style="justify-content:flex-start"><button class="btn btn--primary" type="submit">Сменить пароль</button></div>
		</div>`)}
		</form>
		${settingsRow('Песочница демо', 'Пароль меняется только в вашей копии демо-базы', html`<div class="notice">${icon('info')}<div>После смены пароля входите уже с новым. Забыли — на странице входа есть «Начать с исходных данных»: создастся новая копия с паролем <b>expim2026</b>.</div></div>`)}
	</div></section>`);
	const form = box.querySelector('#pass-form');
	Form.bind(form);
	const meter = form.querySelector('.strength');
	form.new.addEventListener('input', () => { meter.dataset.level = passwordScore(form.new.value); });
	form.addEventListener('submit', async (e) => {
		e.preventDefault();
		const v = Form.values(form);
		const errs = {};
		if (!v.current) errs.current = 'Введите текущий пароль';
		if (!v.new) errs.new = 'Придумайте новый пароль';
		else if (v.new.length < 8) errs.new = 'Не короче 8 символов';
		if (v.new && v.confirm !== v.new) errs.confirm = 'Пароли не совпадают';
		if (Form.errors(form, errs)) return;
		try {
			await Form.submit(form.querySelector('[type=submit]'), form, () => api('settings.password', { body: v }));
			toast({ title: 'Пароль изменён', text: 'Следующий вход — с новым паролем' });
			form.reset();
			meter.dataset.level = 0;
			App.user.password_changed_at = new Date().toISOString().slice(0, 19).replace('T', ' ');
		} catch (err) { /* в полях */ }
	});
}

// ─────────────────────────── Подключения ───────────────────────────
function connectionsView(box) {
	box.innerHTML = String(tableSkeleton(4));
	let data = null;

	const load = async () => {
		try {
			data = await api('connections');
			draw();
		} catch (e) { toastError(e); }
	};

	const statusBadge = (k) => ({
		valid: html`<span class="badge badge--good">${icon('check')}подключено</span>`,
		warning: html`<span class="badge badge--warn">${icon('alert')}с замечаниями</span>`,
		invalid: html`<span class="badge badge--bad">${icon('error')}ошибка</span>`,
		empty: html`<span class="badge">не подключено</span>`,
	}[k.status]);

	const logo = (k) => {
		const map = { ozon_seller: ['ozon', 'OZ'], ozon_performance: ['ozon', 'ADS'], wb: ['wb', 'WB'], openai: ['openai', 'AI'] };
		const [c, t] = map[k.provider];
		return html`<span class="conn__logo conn__logo--${c}">${t}</span>`;
	};

	const keyCard = (k) => {
		const d = k.details || {};
		const notes = d.notes || [];
		const warn = new Set(d.warnings || []);
		return html`<section class="card col-6"><div class="card__body conn">
			<div class="conn__head">${logo(k)}<div style="min-width:0;flex:1"><div class="conn__name">${k.name}</div><div class="conn__purpose">${k.purpose}</div></div>${statusBadge(k)}</div>
			${k.status !== 'empty' ? html`<div class="conn__key">${icon('key')}<span>${k.client_id ? k.client_id + ' · ' : ''}${k.mask}</span></div>` : html`<div class="conn__key conn__key--empty">${icon('key')}<span>Ключ не добавлен</span></div>`}
			${k.status === 'empty' ? html`<ul class="conn__notes">${[`Где взять: ${k.where}`, ...(EMPTY_NOTES[k.provider] || EMPTY_NOTES.default)].map((n) => html`<li>${n}</li>`)}</ul>` : ''}
			${notes.length ?html`<ul class="conn__notes">${notes.slice(0, 4).map((n) => html`<li class="${warn.has(n) ? 'is-warn' : ''}">${n}</li>`)}</ul>` : ''}
			${d.sample ? html`<div class="field__hint">Демо-ключ: структура настоящая, но к кабинету не подойдёт. Замените своим, чтобы проверить валидацию</div>` : ''}
			<div class="conn__actions">
				<button class="btn ${k.status === 'empty' ? 'btn--primary' : ''} btn--sm" type="button" data-key="${k.provider}">${icon(k.status === 'empty' ? 'plus' : 'edit')}<span>${k.status === 'empty' ? 'Подключить' : 'Заменить ключ'}</span></button>
				${k.status !== 'empty' ? html`<button class="btn btn--ghost btn--sm" type="button" data-unkey="${k.provider}">Отключить</button>` : ''}
				${k.checked_at ? html`<span class="faint" style="margin-left:auto;font-size:12px;align-self:center">проверен ${Fmt.relative(k.checked_at)}</span>` : ''}
			</div>
		</div></section>`;
	};

	const syncCard = () => {
		const last = { ozon: data.runs.find((r) => r.marketplace === 'ozon'), wb: data.runs.find((r) => r.marketplace === 'wb') };
		const raws = (mp) => data.raw.filter((r) => r.marketplace === mp).reduce((s, r) => s + Number(r.n), 0);
		const retro = data.mock.ozon > 1 || data.mock.wb > 1;
		return html`<section class="card col-12">
			<div class="card__head card__head--border">
				<div><div class="card__title">Синхронизация с площадками</div><div class="card__sub">Период загрузки: ${rangeLabel(data.period.from, data.period.to)} · источник — тестовый контур API (имитация ответов Ozon и WB)</div></div>
				<div class="card__actions">
					<button class="btn btn--sm" type="button" data-simulate ${retro ? 'disabled' : ''} title="Площадки пересчитают прошлый период">${icon('undo')}<span>${retro ? 'Перерасчёт уже сымитирован' : 'Сымитировать перерасчёт'}</span></button>
					<button class="btn btn--primary btn--sm" type="button" data-sync>${icon('refresh')}<span>Синхронизировать</span></button>
				</div>
			</div>
			<div class="card__body" style="display:grid;gap:16px">
				<div class="sync-stats">
					${['ozon', 'wb'].map((mp) => html`<div class="sync-stat"><span>${Fmt.mp(mp)}: операций в базе</span><b>${raws(mp)}</b></div>
						<div class="sync-stat"><span>${Fmt.mp(mp)}: последняя загрузка</span><b style="font-size:15px;line-height:1.9">${last[mp] ? Fmt.relative(last[mp].finished_at || last[mp].started_at) : '—'}</b></div>`)}
				</div>
				${data.unmapped.length ? html`<div class="notice notice--warn">${icon('alert')}<div>Есть операции без привязки к товару — они не попали в отчёты: ${data.unmapped.map((u) => `${Fmt.mp(u.marketplace)} — ${u.n} (${u.notes})`).join('; ')}. Привяжите SKU в разделе «Склад → Товары» и синхронизируйте снова.</div></div>` : ''}
				${retro ? html`<div class="notice">${icon('info')}<div>Тестовый контур в состоянии «после перерасчёта»: Ozon пересчитал комиссию по отправлению от 05.12, WB дослал коррекцию логистики к продаже от 06.12. Нажмите «Синхронизировать» и посмотрите, что изменится в журнале и на сводке.</div></div>` : ''}
				<div><div class="section-title">Журнал загрузок</div>${runsTable(data.runs)}</div>
			</div>
		</section>`;
	};

	const draw = () => {
		box.innerHTML = String(html`<div class="grid">${data.keys.map(keyCard)}${syncCard()}</div>`);
	};

	box.addEventListener('click', async (e) => {
		const k = e.target.closest('[data-key]');
		if (k) { keyForm(data.keys.find((x) => x.provider === k.dataset.key), load); return; }
		const u = e.target.closest('[data-unkey]');
		if (u) {
			const key = data.keys.find((x) => x.provider === u.dataset.unkey);
			const ok = await confirmDialog({ title: `Отключить ${key.name}?`, text: key.provider === 'openai' ? 'Ассистент перестанет работать, пока не подключите ключ снова.' : 'Синхронизация по этой площадке остановится. Уже загруженные данные останутся.', ok: 'Отключить', danger: true });
			if (!ok) return;
			try { await api('connections.delete', { body: { provider: key.provider } }); toast({ title: 'Ключ удалён' }); load(); } catch (err) { toastError(err); }
			return;
		}
		const s = e.target.closest('[data-sync]');
		if (s) {
			s.classList.add('is-busy');
			try {
				const res = await api('sync.run', { body: { marketplace: 'all' } });
				Object.entries(res).forEach(([mp, r]) => toast({
					type: r.status === 'ok' ? 'success' : 'warning',
					title: `${Fmt.mp(mp)}: ${r.changed || r.new ? 'данные обновлены' : 'изменений нет'}`,
					text: r.message, timeout: 7000,
				}));
				App.cache.clear();
				refreshMeta();
				load();
			} catch (err) { toastError(err); } finally { s.classList.remove('is-busy'); }
			return;
		}
		if (e.target.closest('[data-simulate]')) {
			const ok = await confirmDialog({ title: 'Сымитировать перерасчёт площадок?', text: 'Тестовый контур перейдёт в состояние «после перерасчёта»: Ozon пересчитает комиссию за 05.12, WB дошлёт коррекцию логистики за 06.12. Затем синхронизация покажет, как система подхватывает изменения прошлого периода.', ok: 'Сымитировать' });
			if (!ok) return;
			try { await api('sync.simulate', { body: {} }); toast({ type: 'info', title: 'Площадки пересчитали прошлый период', text: 'Теперь нажмите «Синхронизировать»' }); load(); } catch (err) { toastError(err); }
		}
	});

	App.views.settings.refresh = load;
	load();
}

function runsTable(runs) {
	if (!runs.length) return html`<p class="muted">Загрузок ещё не было</p>`;
	const names = { revenue: 'Выручка', commission: 'Комиссия', logistics: 'Логистика', rows: 'Строк отчёта' };
	return html`<div style="display:grid;grid-template-columns:minmax(0,1fr)">${runs.map((r) => {
		const rc = r.reconcile;
		const badge = { ok: html`<span class="badge badge--good">${icon('check')}успешно</span>`, warning: html`<span class="badge badge--warn">${icon('alert')}есть замечания</span>`, error: html`<span class="badge badge--bad">${icon('error')}ошибка</span>`, running: html`<span class="badge">идёт</span>` }[r.status];
		const detail = html`<div style="display:grid;grid-template-columns:minmax(0,1fr);gap:10px">
			<div class="sync-stats">
				<div class="sync-stat"><span>получено</span><b>${r.rows_received}</b></div>
				<div class="sync-stat"><span>новых</span><b>${r.rows_new}</b></div>
				<div class="sync-stat"><span>изменено задним числом</span><b>${r.rows_changed}</b></div>
				<div class="sync-stat"><span>без изменений</span><b>${r.rows_same}</b></div>
			</div>
			${rc ? html`<div class="scroll-x"><table class="mini-table"><thead><tr><th>Сверка итогов</th><th class="r">У площадки</th><th class="r">У нас</th><th class="r">Разница</th></tr></thead><tbody>
				${rc.lines.map((l) => html`<tr><td>${names[l.key] || l.key}</td><td class="r nowrap">${l.key === 'rows' ? l.expected : Fmt.money(l.expected)}</td><td class="r nowrap">${l.key === 'rows' ? l.actual : Fmt.money(l.actual)}</td><td class="r nowrap" style="color:${l.diff ? 'var(--bad)' : 'var(--good)'}">${l.diff ? (l.key === 'rows' ? l.diff : Fmt.money(l.diff)) : '✓'}</td></tr>`)}
			</tbody></table></div>` : ''}
			${r.recalc_from ? html`<div class="muted" style="font-size:13px">Себестоимость затронутых товаров пересчитана с ${Fmt.date(r.recalc_from)}</div>` : ''}
		</div>`;
		return accHTML(html`<span style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;min-width:0">${mpBadge(r.marketplace)}<span class="nowrap">${Fmt.datetime(r.started_at)}</span>${badge}<span class="muted" style="font-weight:400;font-size:13px;white-space:normal">${r.message || ''}</span></span>`, detail);
	})}</div>`;
}

function keyForm(k, done) {
	const isWb = k.provider === 'wb';
	const isAi = k.provider === 'openai';
	const m = Modal.open({
		title: (k.status === 'empty' ? 'Подключить ' : 'Заменить ключ · ') + k.name,
		sub: k.where,
		body: html`<form class="form" novalidate>
			${k.needs_client_id ? F.text('client_id', 'Client ID', { inputCls: 'input--mono', placeholder: k.provider === 'ozon_seller' ? '123456' : '…@advertising.performance.ozon.ru' }) : ''}
			${F.wrap('secret', isWb ? 'Токен' : isAi ? 'API-ключ' : k.provider === 'ozon_performance' ? 'Client Secret' : 'API-ключ', html`<textarea class="textarea input--mono" id="f-secret" name="secret" rows="${isWb ? 4 : 2}" data-autosize spellcheck="false" autocomplete="off" placeholder="${isWb ? 'eyJhbGciOiJFUzI1NiIs…' : isAi ? 'sk-…' : 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx'}"></textarea>`)}
			<div class="check-result" id="check"><div></div></div>
			${!isAi ? html`<div class="notice">${icon('info')}<div>${isWb ? 'Токен WB проверяем без запроса к площадке: разбираем его и показываем срок действия, категории прав и режим «только чтение».' : 'Формат ключа проверяем сразу. Запросы к Ozon в демо не отправляются — права ключа площадка сообщает при первом настоящем запросе.'} <button class="link" type="button" data-sample>Подставить пример</button></div></div>` : html`<div class="notice">${icon('info')}<div>Проверим ключ запросом к OpenAI — бесплатным, он только возвращает список доступных моделей.</div></div>`}
			<button type="submit" hidden></button>
		</form>`,
		foot: html`<button class="btn" type="button" data-close>Отмена</button><button class="btn btn--primary" type="button" data-save>Проверить и сохранить</button>`,
	});
	const form = m.root.querySelector('form');
	Form.bind(form);
	const check = m.root.querySelector('#check');
	const showResult = (r) => {
		const tone = r.status === 'valid' ? 'good' : r.status === 'warning' ? 'warn' : 'bad';
		check.firstElementChild.innerHTML = String(html`<div class="notice notice--${tone}">${icon(tone === 'good' ? 'success' : tone === 'warn' ? 'alert' : 'error')}<div><b>${r.message}</b>${r.notes && r.notes.length ? html`<ul>${r.notes.map((n) => html`<li>${n}</li>`)}</ul>` : ''}</div></div>`);
		check.classList.add('is-open');
	};
	const save = async () => {
		const btn = m.root.querySelector('[data-save]');
		check.classList.remove('is-open');
		const v = Form.values(form);
		try {
			const r = await Form.submit(btn, form, () => api('connections.save', { body: { provider: k.provider, client_id: v.client_id || '', secret: v.secret } }));
			showResult(r);
			toast({ type: r.status === 'valid' ? 'success' : 'warning', title: r.message, text: k.name });
			if (done) done();
			setTimeout(() => m.close(), r.status === 'valid' ? 1400 : 2600);
		} catch (e) {
			if (e.status === 422 && e.message) showResult({ status: 'invalid', message: e.message, notes: Object.values(e.fields || {}) });
		}
	};
	m.root.querySelector('[data-save]').addEventListener('click', save);
	form.addEventListener('submit', (e) => { e.preventDefault(); save(); });
	const sample = m.root.querySelector('[data-sample]');
	if (sample) sample.addEventListener('click', async () => {
		try {
			const s = await api('connections.sample', { params: { provider: k.provider } });
			if (form.client_id) form.client_id.value = s.client_id;
			form.secret.value = s.secret;
			Autosize.fit(form.secret);
			Form.clear(form);
			check.classList.remove('is-open');
		} catch (e) { toastError(e); }
	});
}

// ─────────────────────────── Оформление ───────────────────────────
function appearanceView(box) {
	const u = App.user;
	const periods = [
		{ value: 'all', label: 'Весь период' }, { value: 'month', label: 'Этот месяц' }, { value: 'last_month', label: 'Прошлый месяц' },
		{ value: '30d', label: 'Последние 30 дней' }, { value: '90d', label: 'Последние 90 дней' }, { value: 'year', label: 'Этот год' },
	];
	box.innerHTML = String(html`<section class="card"><div class="card__body" style="padding-top:8px;padding-bottom:8px">
		${settingsRow('Тема', 'Тёмная тема бережёт глаза вечером. «Как в системе» — переключается вместе с ОС', segHTML('theme', [{ value: 'light', label: 'Светлая' }, { value: 'dark', label: 'Тёмная' }, { value: 'system', label: 'Как в системе' }], u.theme))}
		${settingsRow('Период по умолчанию', 'С какого периода открывается сводка при входе', html`<div style="max-width:280px">${F.bareSelect('default_period', { options: periods, value: u.default_period, width: 280, onChange: (v) => savePrefs({ default_period: v }) })}</div>`)}
	</div></section>`);
	Seg.sync(box);
	Select.init(box);
	const seg = box.querySelector('[data-seg="theme"]');
	seg.addEventListener('click', (e) => {
		const b = e.target.closest('.seg__btn');
		if (!b || b.dataset.value === App.user.theme) return;
		Seg.set(seg, b.dataset.value);
		applyTheme(b.dataset.value);
		savePrefs({ theme: b.dataset.value });
	});
	async function savePrefs(patch) {
		try {
			const r = await api('settings.prefs', { body: { theme: App.user.theme, default_period: App.user.default_period, ...patch } });
			App.user = r.user;
			toast({ title: 'Сохранено' });
		} catch (e) { toastError(e); }
	}
}

// ─────────────────────────── Журнал ───────────────────────────
const AUDIT_NAMES = {
	'auth.login': 'Вход в систему', 'auth.password': 'Смена пароля', 'demo.created': 'Демо-данные загружены',
	'purchase.create': 'Поступление добавлено', 'purchase.update': 'Поступление изменено', 'purchase.delete': 'Поступление удалено',
	'sale.create': 'Продажа добавлена', 'sale.update': 'Продажа изменена', 'sale.delete': 'Продажа удалена',
	'return.create': 'Возврат оформлен', 'return.delete': 'Возврат удалён',
	'expense.create': 'Расход добавлен', 'expense.update': 'Расход изменён', 'expense.delete': 'Расход удалён',
	'product.save': 'Товар сохранён', 'product.archive': 'Товар в архиве', 'product.delete': 'Товар удалён', 'product.restore': 'Товар возвращён',
	'key.save': 'Ключ API сохранён', 'key.delete': 'Ключ API удалён', 'sync.ozon': 'Синхронизация Ozon', 'sync.wb': 'Синхронизация WB',
	'sync.simulate': 'Имитация перерасчёта', 'settings.profile': 'Профиль изменён', 'settings.company': 'Название компании изменено',
};

function logView(box) {
	box.innerHTML = String(tableSkeleton(6));
	(async () => {
		try {
			const rows = await api('audit');
			box.innerHTML = String(html`<div class="grid">
				<section class="card col-8"><div class="card__head card__head--border"><div><div class="card__title">Журнал действий</div><div class="card__sub">Кто, что и когда менял — последние 50 записей</div></div></div>
					<div class="card__body"><div class="audit">${rows.map((r) => html`<div class="audit__row"><span class="audit__time">${Fmt.datetime(r.at)}</span><span><b>${AUDIT_NAMES[r.action] || r.action}</b>${r.details ? html` <span class="muted">· ${r.details}</span>` : ''}${r.user ? html` <span class="faint">· ${r.user}</span>` : ''}</span></div>`)}</div></div></section>
				<section class="card col-4" style="align-self:start"><div class="card__head"><div class="card__title">Демо-данные</div></div>
					<div class="card__body" style="display:grid;gap:14px"><p class="muted" style="line-height:1.55">Вернуть базу к тестовым данным задания: три поступления, три продажи, расходы. Ваши операции, пароль и ключи в этой копии пропадут.</p>
					<button class="btn btn--danger" type="button" data-reset>${icon('refresh')}<span>Сбросить демо</span></button></div></section>
			</div>`);
			box.querySelector('[data-reset]').addEventListener('click', async () => {
				const ok = await confirmDialog({ title: 'Сбросить демо-данные?', text: 'Создадим новую копию базы с исходными данными задания. Пароль снова станет expim2026.', ok: 'Сбросить', danger: true });
				if (!ok) return;
				try {
					await api('auth.reset', { body: {} });
					try { sessionStorage.removeItem('expim.filters'); } catch (e) { /* ничего */ }
					location.href = App.base;
				} catch (e) { toastError(e); }
			});
		} catch (e) { toastError(e); }
	})();
}
