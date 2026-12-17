/* ═══════════════════════════════════════════════════════════════════
   Операции: продажи, закупки, расходы. Формы добавления и правки.
   ═══════════════════════════════════════════════════════════════════ */
'use strict';

const OPS_TABS = [
	{ value: 'sales', label: 'Продажи', icon: 'cart' },
	{ value: 'purchases', label: 'Закупки', icon: 'box' },
	{ value: 'expenses', label: 'Расходы', icon: 'receipt' },
];

App.views.operations = {
	title: 'Операции',
	render(page, sub) {
		const tab = OPS_TABS.some((t) => t.value === sub) ? sub : 'sales';
		const addLabel = { sales: 'Продажа', purchases: 'Закупка', expenses: 'Расход' }[tab];
		let productFilter = '';
		page.innerHTML = String(html`
			<div class="toolbar">
				<div class="toolbar__group">${segHTML('tab', OPS_TABS, tab, 'seg--lg')}</div>
				<div class="toolbar__group toolbar__group--end"><button class="btn btn--primary" type="button" data-add>${icon('plus')}<span>${addLabel}</span></button></div>
			</div>
			<div class="toolbar">
				<div class="toolbar__group">${filtersHTML({ mp: tab !== 'purchases' })}
					${F.bareSelect('product_filter', { options: [{ value: '', label: 'Все товары' }, ...productOptions()], value: '', placeholder: 'Все товары', onChange: (v) => { productFilter = v; load(); } })}
				</div>
			</div>
			<section class="card" id="ops-card"><div class="card__body card__body--flush" id="ops">${tableSkeleton()}</div></section>`);
		Seg.sync(page);
		Select.init(page);

		page.querySelector('[data-seg="tab"]').addEventListener('click', (e) => {
			const b = e.target.closest('.seg__btn');
			if (b && b.dataset.value !== tab) location.hash = '#/operations/' + b.dataset.value;
		});
		page.querySelector('[data-add]').addEventListener('click', () => {
			if (tab === 'sales') saleForm(null, afterChange);
			if (tab === 'purchases') purchaseForm(null, afterChange);
			if (tab === 'expenses') expenseForm(null, afterChange);
		});

		const box = page.querySelector('#ops');
		let seq = 0;
		let rows = [];
		const load = async () => {
			const my = ++seq;
			const params = { ...State.params(), product_id: productFilter || null };
			if (tab === 'purchases') delete params.mp;
			const key = `ops:${tab}:` + JSON.stringify(params);
			if (App.cache.has(key)) draw(App.cache.get(key));
			else box.style.opacity = rows.length ? '.55' : '';
			try {
				const data = await api(tab, { params });
				if (my !== seq) return;
				App.cache.set(key, data);
				draw(data);
			} catch (e) { if (my === seq) toastError(e); } finally { if (my === seq) box.style.opacity = ''; }
		};
		const draw = (data) => {
			rows = data.rows;
			box.style.transition = 'opacity .15s';
			box.innerHTML = String(tab === 'sales' ? salesTable(rows) : tab === 'purchases' ? purchasesTable(rows) : expensesTable(rows));
		};

		box.addEventListener('click', (e) => {
			const more = e.target.closest('[data-more]');
			if (more) {
				e.stopPropagation();
				const row = rows.find((r) => String(r.id) === more.dataset.more);
				if (row) rowMenu(tab, row, more);
				return;
			}
			if (e.target.closest('[data-add-empty]')) { page.querySelector('[data-add]').click(); return; }
			const rcv = e.target.closest('[data-receive]');
			if (rcv) {
				const row = rows.find((r) => String(r.id) === rcv.dataset.receive);
				if (row) receiveForm(row, afterChange);
				return;
			}
			const tr = e.target.closest('tr[data-id]');
			if (!tr) return;
			const row = rows.find((r) => String(r.id) === tr.dataset.id);
			if (!row) return;
			if (tab === 'sales') openSale(row.id);
			else if (row.source === 'manual') (tab === 'purchases' ? purchaseForm : expenseForm)(row, afterChange);
			else if (row.sale_id) openSale(row.sale_id);
			else toast({ type: 'info', title: 'Операция загружена из API', text: 'Её правит площадка — изменения подтянутся при синхронизации' });
		});
		box.addEventListener('keydown', (e) => { if (e.key === 'Enter') { const tr = e.target.closest('tr[data-id]'); if (tr) tr.click(); } });

		const off = bindFilters(page, load);
		App.views.operations.refresh = load;
		load();
		return () => { off(); App.views.operations.refresh = null; };
	},
};

function tableSkeleton(n = 5) {
	return html`<div style="padding:16px 20px;display:grid;gap:18px">${Array.from({ length: n }, () => html`<div class="skel skel-line" style="height:18px"></div>`)}</div>`;
}

function emptyRows(what, iconName = 'inbox') {
	return html`<div class="empty-state">${icon(iconName)}<div class="empty-state__title">${what} за период нет</div><div>Выберите другой период или добавьте операцию</div><button class="btn btn--soft" type="button" data-add-empty>${icon('plus')}<span>Добавить</span></button></div>`;
}

const moreBtn = (id) => html`<td class="w-act"><button class="icon-btn icon-btn--sm" type="button" data-more="${id}" aria-label="Действия">${icon('more')}</button></td>`;

function salesTable(rows) {
	if (!rows.length) return emptyRows('Продаж', 'cart');
	const tot = rows.reduce((a, r) => ({ qty: a.qty + r.qty, amount: a.amount + r.amount, cogs: a.cogs + r.cogs, exp: a.exp + r.expenses }), { qty: 0, amount: 0, cogs: 0, exp: 0 });
	return html`<div class="table-wrap"><table class="table table--cards">
		<thead><tr><th>Дата</th><th>Товар</th><th>Площадка</th><th class="r">Кол-во × цена</th><th class="r">Выручка</th><th class="r">Себестоимость</th><th class="r">Расходы</th><th class="r">Прибыль</th><th class="w-act"><span class="sr-only">Действия</span></th></tr></thead>
		<tbody>${rows.map((r) => {
			const profit = r.amount - r.cogs - r.expenses;
			return html`<tr class="is-click" data-id="${r.id}" tabindex="0">
				<td class="cell-head nowrap"><span class="cell-main">${Fmt.date(r.date)}</span><span class="cell-sub">${srcBadge(r.source)}</span></td>
				<td data-label="Товар"><span class="cell-main">${r.product}</span>${r.returned > 0 ? html` <span class="badge badge--warn">возврат ${r.returned}</span>` : ''}${r.uncovered > 0 ? html` <span class="badge badge--bad">нет остатка</span>` : ''}</td>
				<td data-label="Площадка">${mpBadge(r.marketplace)}</td>
				<td class="r nowrap" data-label="Кол-во × цена">${r.qty} × ${Fmt.money(r.unit_price)}</td>
				<td class="r nowrap" data-label="Выручка">${Fmt.money(r.amount)}</td>
				<td class="r nowrap" data-label="Себестоимость">${Fmt.money(r.cogs)}</td>
				<td class="r nowrap" data-label="Расходы">${Fmt.money(r.expenses)}</td>
				<td class="r nowrap ${profit < 0 ? 'num-bad' : ''}" data-label="Прибыль"><b>${Fmt.money(profit)}</b></td>
				${moreBtn(r.id)}
			</tr>`;
		})}</tbody>
		<tfoot><tr><td data-label="Итого">${rows.length} ${Fmt.plural(rows.length, 'продажа', 'продажи', 'продаж')}</td><td class="hide-m"></td><td class="hide-m"></td><td class="r" data-label="Штук">${Fmt.qty(tot.qty)}</td><td class="r nowrap" data-label="Выручка">${Fmt.money(tot.amount)}</td><td class="r nowrap" data-label="Себестоимость">${Fmt.money(tot.cogs)}</td><td class="r nowrap" data-label="Расходы">${Fmt.money(tot.exp)}</td><td class="r nowrap" data-label="Прибыль">${Fmt.money(tot.amount - tot.cogs - tot.exp)}</td><td class="hide-m"></td></tr></tfoot>
	</table></div>`;
}

function purchasesTable(rows) {
	if (!rows.length) return emptyRows('Закупок', 'box');
	const got = rows.filter((r) => r.status === 'received');
	const tot = got.reduce((a, r) => ({ qty: a.qty + r.qty, amount: a.amount + r.amount, left: a.left + r.qty_left }), { qty: 0, amount: 0, left: 0 });
	const transit = rows.length - got.length;
	return html`<div class="table-wrap"><table class="table table--cards">
		<thead><tr><th>Поступление</th><th>Товар</th><th>Поставщик</th><th class="r">Количество</th><th class="r">Цена закупки</th><th class="r">Сумма</th><th class="r">Осталось</th><th class="w-act"><span class="sr-only">Действия</span></th></tr></thead>
		<tbody>${rows.map((r) => html`<tr class="is-click" data-id="${r.id}" tabindex="0">
			<td class="cell-head nowrap">${r.status === 'transit'
				? html`<span class="cell-main"><span class="badge badge--info">${icon('truck')}в пути</span></span><span class="cell-sub">заказ ${Fmt.date(r.order_date)}</span>`
				: html`<span class="cell-main">${Fmt.date(r.date)}</span><span class="cell-sub">${r.order_date !== r.date ? `заказ ${Fmt.date(r.order_date)}` : srcBadge(r.source)}</span>`}</td>
			<td data-label="Товар"><span class="cell-main">${r.product}</span><span class="cell-sub hide-m">${r.sku}</span></td>
			<td data-label="Поставщик">${r.supplier || html`<span class="faint">—</span>`}</td>
			<td class="r nowrap" data-label="Количество">${Fmt.qty(r.qty)}</td>
			<td class="r nowrap" data-label="Цена закупки">${Fmt.money(r.unit_cost)}</td>
			<td class="r nowrap" data-label="Сумма"><b>${Fmt.money(r.amount)}</b></td>
			<td class="r nowrap" data-label="Осталось">${r.status === 'transit'
				? (r.source === 'manual' ? html`<button class="btn btn--soft btn--sm" type="button" data-receive="${r.id}">Принять</button>` : html`<span class="faint">—</span>`)
				: r.qty_left > 0 ? Fmt.qty(r.qty_left) : html`<span class="badge">продана</span>`}</td>
			${moreBtn(r.id)}
		</tr>`)}</tbody>
		<tfoot><tr><td data-label="Итого">${got.length} ${Fmt.plural(got.length, 'поступила', 'поступили', 'поступило')}${transit ? html`<span class="cell-sub">ещё ${transit} в пути</span>` : ''}</td><td class="hide-m"></td><td class="hide-m"></td><td class="r" data-label="Количество">${Fmt.qty(tot.qty)}</td><td class="hide-m"></td><td class="r nowrap" data-label="Сумма">${Fmt.money(tot.amount)}</td><td class="r" data-label="Осталось">${Fmt.qty(tot.left)}</td><td class="hide-m"></td></tr></tfoot>
	</table></div>`;
}

function expensesTable(rows) {
	if (!rows.length) return emptyRows('Расходов', 'receipt');
	const total = rows.reduce((a, r) => a + r.amount, 0);
	return html`<div class="table-wrap"><table class="table table--cards">
		<thead><tr><th>Дата</th><th>Статья</th><th>Площадка</th><th>Относится к</th><th>Комментарий</th><th class="r">Сумма</th><th class="w-act"><span class="sr-only">Действия</span></th></tr></thead>
		<tbody>${rows.map((r) => html`<tr class="is-click" data-id="${r.id}" tabindex="0">
			<td class="cell-head nowrap"><span class="cell-main">${Fmt.date(r.date)}</span><span class="cell-sub">${srcBadge(r.source)}</span></td>
			<td data-label="Статья"><span class="legend__swatch" style="--c:${sc(r.type === 'storage' ? 'other' : r.type)};display:inline-block;margin-right:8px;vertical-align:middle"></span>${r.type_name}</td>
			<td data-label="Площадка">${r.marketplace ? mpBadge(r.marketplace) : html`<span class="faint">общий</span>`}</td>
			<td data-label="Относится к">${r.product || html`<span class="faint">без товара</span>`}${r.sale_id ? html`<span class="cell-sub">продажа ${Fmt.date(r.sale_date)}</span>` : ''}</td>
			<td data-label="Комментарий" class="muted" style="max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${r.comment || ''}</td>
			<td class="r nowrap" data-label="Сумма"><b>${Fmt.money(r.amount)}</b></td>
			${moreBtn(r.id)}
		</tr>`)}</tbody>
		<tfoot><tr><td data-label="Итого">${rows.length} ${Fmt.plural(rows.length, 'расход', 'расхода', 'расходов')}</td><td class="hide-m"></td><td class="hide-m"></td><td class="hide-m"></td><td class="hide-m"></td><td class="r nowrap" data-label="Сумма">${Fmt.money(total)}</td><td class="hide-m"></td></tr></tfoot>
	</table></div>`;
}

function rowMenu(tab, row, anchor) {
	const manual = row.source === 'manual';
	const items = [];
	if (tab === 'sales') {
		items.push({ label: 'Открыть расчёт', icon: 'eye', onClick: () => openSale(row.id) });
		if (manual) {
			items.push({ label: 'Изменить', icon: 'edit', onClick: async () => { const d = await api('sale', { params: { id: row.id } }); saleForm(d, afterChange); } });
			if (row.returned < row.qty) items.push({ label: 'Оформить возврат', icon: 'undo', onClick: async () => { const d = await api('sale', { params: { id: row.id } }); returnForm(d, afterChange); } });
		}
	} else if (manual) {
		if (tab === 'purchases' && row.status === 'transit') items.push({ label: 'Принять на склад', icon: 'check', onClick: () => receiveForm(row, afterChange) });
		items.push({ label: 'Изменить', icon: 'edit', onClick: () => (tab === 'purchases' ? purchaseForm : expenseForm)(row, afterChange) });
	} else if (row.sale_id) {
		items.push({ label: 'Открыть продажу', icon: 'eye', onClick: () => openSale(row.sale_id) });
	}
	if (manual) {
		items.push('sep');
		items.push({ label: 'Удалить', icon: 'trash', danger: true, onClick: () => deleteOp(tab, row) });
	} else {
		items.push({ label: 'Загружено из API — правит площадка', icon: 'lock', onClick: () => {} });
	}
	openMenu(anchor, items);
}

async function deleteOp(tab, row) {
	const what = { sales: 'продажу', purchases: 'закупку', expenses: 'расход' }[tab];
	const text = {
		sales: 'Вместе с ней удалятся возвраты и расходы, внесённые в форме продажи.',
		purchases: row.status === 'transit' ? 'Товар ещё в пути — на расчёты удаление не повлияет.' : 'Если товар из этой партии уже продан, удалить не получится — сначала поправьте продажи.',
		expenses: 'Прибыль за этот день пересчитается.',
	}[tab];
	const ok = await confirmDialog({ title: `Удалить ${what} от ${Fmt.date(row.date || row.order_date)}?`, text, ok: 'Удалить', danger: true });
	if (!ok) return;
	try {
		await api(tab + '.delete', { body: { id: row.id } });
		toast({ title: 'Удалено', text: 'Показатели пересчитаны' });
		afterChange();
	} catch (e) { toastError(e); }
}

// ─────────────────────────── Формы ───────────────────────────

/** Общий каркас формы в окне: сохранить → уведомление → обновить. */
function formModal({ title, sub = '', body, route, id = null, extra = {}, success, done, size = '', okLabel = '' }) {
	const m = Modal.open({
		title, sub, size,
		body: html`<form class="form" novalidate>${body}<button type="submit" hidden></button></form>`,
		foot: html`<button class="btn" type="button" data-close>Отмена</button><button class="btn btn--primary" type="button" data-save>${okLabel || (id ? 'Сохранить' : 'Добавить')}</button>`,
	});
	const form = m.root.querySelector('form');
	Form.bind(form);
	const save = async () => {
		const btn = m.root.querySelector('[data-save]');
		const values = { ...Form.values(form), ...extra };
		if (id) values.id = id;
		try {
			await Form.submit(btn, form, () => api(route, { body: values }));
			m.close();
			toast({ title: success, text: 'Показатели пересчитаны' });
			if (done) done();
		} catch (e) { /* ошибки уже в полях */ }
	};
	m.root.querySelector('[data-save]').addEventListener('click', save);
	form.addEventListener('submit', (e) => { e.preventDefault(); save(); });
	return { m, form };
}

function saleForm(data, done) {
	const s = data ? data.sale : null;
	const ef = data ? data.expense_fields : null;
	const expField = (type, label) => {
		const f = ef ? ef[type] : null;
		if (f && f.count > 1) return F.wrap('exp_' + type, label, html`<div class="input" style="display:flex;align-items:center;color:var(--text-3);font-size:13px">несколько — на вкладке «Расходы»</div>`);
		return F.money('exp_' + type, label, { value: f ? f.amount : null });
	};
	const { form } = formModal({
		title: s ? 'Изменить продажу' : 'Новая продажа',
		sub: s ? `${Fmt.date(s.sale_date)} · ${s.product}` : 'Себестоимость спишется по FIFO из ранних партий',
		route: 'sales.save', id: s ? s.id : null, success: s ? 'Продажа сохранена' : 'Продажа добавлена', done,
		body: html`<div class="form-grid">
			${F.date('date', 'Дата продажи', { value: s ? s.sale_date : todayISO() })}
			${F.select('marketplace', 'Площадка', { options: MP_OPTIONS, value: s ? s.marketplace : (State.mp || '') })}
			${F.select('product_id', 'Товар', { options: productOptions(), value: s ? String(s.product_id) : '', cls: 'span-2', placeholder: 'Выберите товар' })}
			${F.int('qty', 'Количество', { value: s ? s.qty : 1 })}
			${F.money('unit_price', 'Цена за единицу', { value: s ? s.unit_price : null })}
		</div>
		<div class="fifo" data-fifo aria-live="polite"></div>
		<div class="form-section"><div class="form-section__title">Расходы по продаже <span class="form-section__note">необязательно, можно добавить позже</span></div>
			<div class="form-grid form-grid--3">${expField('commission', 'Комиссия')}${expField('logistics', 'Логистика')}${expField('advertising', 'Реклама')}</div>
		</div>
		${F.textarea('comment', 'Комментарий', { value: s ? s.comment : '', placeholder: 'Например, номер заказа' })}`,
	});
	fifoPreview(form, s ? s.id : null);
}

/**
 * Живой расчёт в форме продажи: из каких партий спишется товар по FIFO
 * и что останется после себестоимости и расходов. Считает сервер тем же
 * движком, что и при сохранении, — цифра в форме и в отчёте одна.
 */
function fifoPreview(form, saleId) {
	const box = form.querySelector('[data-fifo]');
	let seq = 0, last = null;
	const val = (n) => (form.querySelector(`[name="${n}"]`) || {}).value || '';
	const money = (n) => Form.parseMoney(val(n)) || 0;
	const draw = () => {
		const p = last;
		if (!p) {
			box.className = 'fifo';
			box.innerHTML = String(html`<div class="fifo__head"><span class="fifo__title">${icon('box')}Себестоимость по FIFO</span><span class="fifo__sum faint">—</span></div>
				<div class="fifo__note">Выберите товар и количество — покажем, из каких партий спишется товар</div>`);
			return;
		}
		const short = p.uncovered > 0;
		const revenue = p.qty * money('unit_price');
		const exp = money('exp_commission') + money('exp_logistics') + money('exp_advertising');
		const profit = revenue - p.cogs - exp;
		box.className = 'fifo' + (short ? ' fifo--bad' : '');
		box.innerHTML = String(html`<div class="fifo__head"><span class="fifo__title">${icon('box')}Себестоимость по FIFO</span><span class="fifo__sum">${short ? 'не хватает остатка' : Fmt.money(p.cogs)}</span></div>
			<div class="fifo__lines">
				${p.lots.map((l) => html`<div class="fifo__line"><span>${lotLabel(l.lot_type, l.date)}</span><span class="nowrap">${Fmt.qty(l.qty)} × ${Fmt.money(l.unit_cost)}</span></div>`)}
				${short ? html`<div class="fifo__line fifo__line--bad"><span>${icon('alert')}нет на складе на эту дату</span><span class="nowrap">${Fmt.qty(p.uncovered)}</span></div>` : ''}
			</div>
			<div class="fifo__note">${short
				? (p.transit_qty > 0 ? `Ещё ${Fmt.qty(p.transit_qty)} в пути — примите закупку на вкладке «Закупки» или уменьшите количество` : 'Оформите закупку или уменьшите количество')
				: revenue > 0 ? html`Прибыль: ${Fmt.money(revenue)} − ${Fmt.money(p.cogs)}${exp ? html` − ${Fmt.money(exp)} расходов` : ''} = <b class="${profit < 0 ? 'num-bad' : ''}">${Fmt.money(profit)}</b>` : 'Укажите цену — посчитаем прибыль'}</div>`);
	};
	const load = debounce(async () => {
		const my = ++seq;
		const body = { date: DateInput.parse(val('date')) || '', product_id: val('product_id'), qty: val('qty') };
		if (saleId) body.id = saleId;
		if (!body.date || !body.product_id || !(Number(body.qty) > 0)) { last = null; draw(); return; }
		try {
			const r = await api('sales.preview', { body });
			if (my === seq) { last = r.preview; draw(); }
		} catch (e) { /* расчёт — подсказка, ошибки покажет сохранение */ }
	}, 220);
	form.addEventListener('input', (e) => { if (['qty', 'date'].includes(e.target.name)) load(); else if (last) draw(); });
	form.addEventListener('change', (e) => { if (['product_id', 'date'].includes(e.target.name)) load(); });
	draw();
	load();
}

function purchaseForm(row, done) {
	const transit = row && row.status === 'transit';
	const { form } = formModal({
		title: row ? 'Изменить закупку' : 'Новая закупка',
		sub: row ? `${transit ? 'В пути, заказ ' + Fmt.date(row.order_date) : Fmt.date(row.date)} · ${row.product}` : 'Партия встанет в очередь FIFO в день поступления',
		route: 'purchases.save', id: row ? row.id : null, success: row ? 'Закупка сохранена' : 'Закупка добавлена', done,
		body: html`<div class="form-grid">
			${F.date('order_date', 'Дата заказа', { value: row ? row.order_date : todayISO() })}
			${F.date('date', 'Дата поступления', { value: row ? row.date : todayISO(), optional: true, hint: 'Пусто — товар ещё в пути' })}
			${F.select('product_id', 'Товар', { options: productOptions(), value: row ? String(row.product_id) : '', placeholder: 'Выберите товар', cls: 'span-2' })}
			${F.int('qty', 'Количество', { value: row ? row.qty : '' })}
			${F.money('unit_cost', 'Цена закупки за единицу', { value: row ? row.unit_cost : null })}
			${F.text('supplier', 'Поставщик', { value: row ? row.supplier : '', optional: true, cls: 'span-2' })}
		</div>
		${F.textarea('comment', 'Комментарий', { value: row ? row.comment : '' })}
		<div class="notice">${icon('info')}<div>Пока товар в пути, на себестоимость и остатки закупка не влияет. Поступление задним числом тоже можно: себестоимость продаж после этой даты пересчитается автоматически.</div></div>`,
	});
	// дата поступления не раньше заказа: подтягиваем, если ушла назад
	const od = form.querySelector('[name=order_date]'), rd = form.querySelector('[name=date]');
	od.addEventListener('change', () => {
		const o = DateInput.parse(od.value), r = DateInput.parse(rd.value);
		if (o && r && r < o) rd.value = Fmt.date(o);
	});
}

/** Принять закупку в пути: указать дату поступления. */
function receiveForm(row, done) {
	formModal({
		title: 'Принять закупку',
		sub: `${row.product} · ${Fmt.qty(row.qty)} × ${Fmt.money(row.unit_cost)}`,
		route: 'purchases.receive', id: row.id, success: 'Товар принят на склад', done, size: 'sm', okLabel: 'Принять',
		body: html`<div class="form-grid form-grid--1">
			${F.date('date', 'Дата поступления', { value: todayISO() < row.order_date ? row.order_date : todayISO(), hint: `Заказ от ${Fmt.date(row.order_date)}` })}
		</div>
		<div class="notice">${icon('info')}<div>С этой даты партия встанет в очередь FIFO: из неё можно продавать, она войдёт в остатки.</div></div>`,
	});
}

async function expenseForm(row, done) {
	let sales = [];
	try { sales = await api('sales.options'); } catch (e) { /* без привязки к продаже */ }
	const saleOpts = [{ value: '', label: 'Не привязывать' }, ...sales.map((s) => ({ value: String(s.id), label: `${Fmt.date(s.date)} · ${s.product}`, sub: `${Fmt.mpShort(s.marketplace)} · ${s.qty} шт. · ${Fmt.money(s.amount)}` }))];
	const types = (App.meta.expense_types || []).map((t) => ({ value: t.code, label: t.name }));
	formModal({
		title: row ? 'Изменить расход' : 'Новый расход',
		sub: 'Привяжите к продаже, если расход относится к конкретному заказу',
		route: 'expenses.save', id: row ? row.id : null, success: row ? 'Расход сохранён' : 'Расход добавлен', done,
		body: html`<div class="form-grid">
			${F.date('date', 'Дата', { value: row ? row.date : todayISO() })}
			${F.select('type', 'Статья', { options: types, value: row ? row.type : '' })}
			${F.money('amount', 'Сумма', { value: row ? row.amount : null })}
			${F.select('marketplace', 'Площадка', { options: [{ value: '', label: 'Общий расход' }, ...MP_OPTIONS], value: row ? (row.marketplace || '') : '', optional: true })}
			${F.select('sale_id', 'Продажа', { options: saleOpts, value: row && row.sale_id ? String(row.sale_id) : '', optional: true, cls: 'span-2', hint: 'Площадка и товар возьмутся из продажи' })}
			${F.select('product_id', 'Товар', { options: [{ value: '', label: 'Без товара' }, ...productOptions()], value: row && row.product_id ? String(row.product_id) : '', optional: true, cls: 'span-2' })}
		</div>
		${F.textarea('comment', 'Комментарий', { value: row ? row.comment : '' })}`,
	});
}

function returnForm(data, done) {
	const s = data.sale, t = data.totals;
	formModal({
		title: 'Возврат по продаже',
		sub: `${Fmt.date(s.sale_date)} · ${Fmt.mp(s.marketplace)} · ${s.product}`,
		route: 'returns.save', extra: { sale_id: s.id }, success: 'Возврат оформлен', done, size: 'sm',
		body: html`<div class="form-grid">
			${F.date('date', 'Дата возврата', { value: todayISO() < s.sale_date ? s.sale_date : todayISO() })}
			${F.int('qty', 'Количество', { value: t.returnable_qty, hint: `Можно вернуть до ${t.returnable_qty} шт.` })}
		</div>
		${F.textarea('comment', 'Причина', { placeholder: 'Например, брак' })}
		<div class="notice">${icon('info')}<div>Выручка уменьшится в день возврата, а товар вернётся на склад по той себестоимости, по которой ушёл.</div></div>`,
	});
}
