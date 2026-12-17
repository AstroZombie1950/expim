/* ═══════════════════════════════════════════════════════════════════
   Склад: остатки по партиям FIFO и справочник товаров.
   ═══════════════════════════════════════════════════════════════════ */
'use strict';

const STOCK_TABS = [
	{ value: 'balance', label: 'Остатки', icon: 'stock' },
	{ value: 'products', label: 'Товары', icon: 'tag' },
];

App.views.stock = {
	title: 'Склад',
	render(page, sub) {
		const tab = sub === 'products' ? 'products' : 'balance';
		const today = todayISO();
		let date = State.period && State.period.to < today ? State.period.to : today;
		page.innerHTML = String(html`
			<div class="toolbar">
				<div class="toolbar__group">${segHTML('tab', STOCK_TABS, tab, 'seg--lg')}</div>
				<div class="toolbar__group toolbar__group--end">
					${tab === 'balance'
						? html`<div class="input-wrap" style="width:220px"><span class="input-wrap__suffix" style="left:12px;right:auto">на</span><input class="input" data-type="date" id="stock-date" value="${Fmt.date(date)}" inputmode="numeric" style="padding-left:34px" aria-label="Дата остатков"><button class="input-wrap__btn" type="button" data-cal-open aria-label="Календарь">${icon('calendar')}</button></div>`
						: html`<button class="btn btn--primary" type="button" data-add>${icon('plus')}<span>Товар</span></button>`}
				</div>
			</div>
			<section class="card"><div class="card__body card__body--flush" id="stock">${tableSkeleton(4)}</div></section>`);
		Seg.sync(page);
		page.querySelector('[data-seg="tab"]').addEventListener('click', (e) => {
			const b = e.target.closest('.seg__btn');
			if (b && b.dataset.value !== tab) location.hash = '#/stock/' + b.dataset.value;
		});
		const box = page.querySelector('#stock');
		let data = null;

		const load = async () => {
			try {
				if (tab === 'balance') {
					data = await api('stock', { params: { date } });
					box.innerHTML = String(html`${balanceTable(data)}${transitBlock(data)}`);
				} else {
					data = await api('products');
					box.innerHTML = String(productsTable(data));
				}
			} catch (e) { toastError(e); }
		};

		if (tab === 'balance') {
			const input = page.querySelector('#stock-date');
			DateInput.init(page);
			const apply = () => {
				const iso = DateInput.parse(input.value);
				if (iso && iso !== date) { date = iso; load(); }
			};
			input.addEventListener('change', apply);
			input.addEventListener('keydown', (e) => { if (e.key === 'Enter') apply(); });
			input.addEventListener('blur', () => { if (!DateInput.parse(input.value)) input.value = Fmt.date(date); else apply(); });
		} else {
			page.querySelector('[data-add]').addEventListener('click', () => productForm(null, load));
		}

		box.addEventListener('click', (e) => {
			const rcv = e.target.closest('[data-receive]');
			if (rcv && data && data.transit) {
				const row = data.transit.items.find((x) => String(x.id) === rcv.dataset.receive);
				if (row) receiveForm({ ...row, date: null }, () => { App.cache.clear(); load(); });
				return;
			}
			const exp = e.target.closest('[data-expand]');
			if (exp) {
				const tr = exp.closest('tr');
				const open = !tr.classList.contains('is-expanded');
				$$(`tr.lot-tr[data-of="${tr.dataset.id}"]`, box).forEach((l) => l.classList.toggle('is-open', open));
				tr.classList.toggle('is-expanded', open);
				exp.setAttribute('aria-expanded', open);
				return;
			}
			const more = e.target.closest('[data-more]');
			if (more && data && tab === 'products') {
				const p = data.find((x) => String(x.id) === more.dataset.more);
				const items = [{ label: 'Изменить', icon: 'edit', onClick: () => productForm(p, load) }];
				if (p.archived) items.push({ label: 'Вернуть из архива', icon: 'undo', onClick: () => restoreProduct(p, load) });
				else items.push('sep', { label: p.ops ? 'В архив' : 'Удалить', icon: p.ops ? 'archive' : 'trash', danger: true, onClick: () => removeProduct(p, load) });
				openMenu(more, items);
				return;
			}
			if (e.target.closest('[data-add-empty]')) { page.querySelector('[data-add]').click(); return; }
			const tr = e.target.closest('tr[data-id]');
			if (tr && tab === 'products') {
				const p = data.find((x) => String(x.id) === tr.dataset.id);
				if (p) productForm(p, load);
			} else if (tr && tab === 'balance') {
				const b = tr.querySelector('[data-expand]');
				if (b) b.click();
			}
		});

		App.views.stock.refresh = load;
		load();
		return () => { App.views.stock.refresh = null; };
	},
};

function balanceTable(d) {
	const prods = d.products;
	if (!prods.length) return html`<div class="empty-state">${icon('box')}<div class="empty-state__title">Товаров нет</div><div>Добавьте товар на вкладке «Товары»</div></div>`;
	return html`<div class="table-wrap"><table class="table table--cards">
		<thead><tr><th>Товар</th><th class="r">Остаток</th><th class="r">Средняя себестоимость</th><th class="r">Стоимость</th><th class="r">Партий</th></tr></thead>
		<tbody>${prods.map((p) => html`<tr data-id="${p.product_id}" class="${p.lots.length ? 'is-click' : ''}">
				<td class="cell-head"><span style="display:inline-flex;align-items:center">${p.lots.length ? html`<button class="expander" type="button" data-expand aria-expanded="false" aria-label="Показать партии">${icon('chevRight')}</button>` : html`<span style="width:30px;display:inline-block"></span>`}<span><span class="cell-main">${p.name}</span><span class="cell-sub">${p.sku}</span></span></span></td>
				<td class="r nowrap" data-label="Остаток">${p.qty > 0 ? Fmt.qty(p.qty) : html`<span class="badge badge--warn">нет в наличии</span>`}</td>
				<td class="r nowrap" data-label="Средняя себестоимость">${p.avg_cost != null ? Fmt.money(p.avg_cost) : '—'}</td>
				<td class="r nowrap" data-label="Стоимость"><b>${Fmt.money(p.value)}</b></td>
				<td class="r" data-label="Партий">${p.lots.length}</td>
			</tr>
			${p.lots.map((l, j) => html`<tr class="lot-tr ${j === p.lots.length - 1 ? 'lot-tr--last' : ''}" data-of="${p.product_id}">
				<td class="cell-head"><div class="lot-cell"><div><span class="lot-name">${l.lot_type === 'return' ? 'Возврат' : 'Партия'} от ${Fmt.date(l.date)}</span></div></div></td>
				<td class="r nowrap" data-label="Осталось"><div class="lot-cell"><div><span class="lot-left" title="Осталось ${l.left} из ${l.qty} шт., продано ${l.qty - l.left}"><span class="lot-bar"><i style="width:${(l.left / l.qty) * 100}%"></i></span>${l.left} из ${Fmt.qty(l.qty)}</span></div></div></td>
				<td class="r nowrap" data-label="Цена закупки"><div class="lot-cell"><div>${Fmt.money(l.unit_cost)}</div></div></td>
				<td class="r nowrap" data-label="Стоимость"><div class="lot-cell"><div>${Fmt.money(l.value)}</div></div></td>
				<td class="hide-m"><div class="lot-cell"><div></div></div></td>
			</tr>`)}`)}
		</tbody>
		<tfoot><tr><td data-label="Итого">Итого на ${Fmt.date(d.date)}</td><td class="r" data-label="Остаток">${Fmt.qty(d.qty)}</td><td class="hide-m"></td><td class="r nowrap" data-label="Стоимость">${Fmt.money(d.value)}</td><td class="hide-m"></td></tr></tfoot>
	</table></div>`;
}

/** Закупки в пути на дату: деньги поставщику отданы, товара на складе ещё нет. */
function transitBlock(d) {
	const t = d.transit;
	if (!t || !t.items.length) return '';
	return html`<div class="transit">
		<div class="transit__head"><span class="transit__title">${icon('truck')}В пути на ${Fmt.date(d.date)}</span><span class="transit__sum">${Fmt.qty(t.qty)} · <b>${Fmt.money(t.value)}</b></span></div>
		<div class="transit__note">Заказано, но ещё не поступило: в остаток и себестоимость не входит, продать нельзя. Когда товар придёт — примите закупку.</div>
		<div class="table-wrap"><table class="table table--cards"><tbody>${t.items.map((x) => html`<tr>
			<td class="cell-head"><span class="cell-main">${x.product}</span><span class="cell-sub">${x.sku}</span></td>
			<td data-label="Заказ" class="nowrap">заказ ${Fmt.date(x.order_date)}${x.supplier ? html`<span class="cell-sub">${x.supplier}</span>` : ''}</td>
			<td class="r nowrap" data-label="Количество">${Fmt.qty(x.qty)} × ${Fmt.money(x.unit_cost)}</td>
			<td class="r nowrap" data-label="Сумма"><b>${Fmt.money(x.value)}</b></td>
			<td class="r w-act-lg">${x.doc_date ? html`<span class="faint nowrap">поступила ${Fmt.date(x.doc_date)}</span>` : html`<button class="btn btn--soft btn--sm" type="button" data-receive="${x.id}">Принять</button>`}</td>
		</tr>`)}</tbody></table></div>
	</div>`;
}

function productsTable(rows) {
	if (!rows.length) return html`<div class="empty-state">${icon('tag')}<div class="empty-state__title">Товаров пока нет</div><button class="btn btn--soft" type="button" data-add-empty>${icon('plus')}<span>Добавить товар</span></button></div>`;
	return html`<div class="table-wrap"><table class="table table--cards">
		<thead><tr><th>Товар</th><th>Артикул</th><th>SKU Ozon</th><th>nmID WB</th><th class="r">Операций</th><th class="w-act"><span class="sr-only">Действия</span></th></tr></thead>
		<tbody>${rows.map((p) => html`<tr class="is-click" data-id="${p.id}" tabindex="0" style="${p.archived ? 'opacity:.6' : ''}">
			<td class="cell-head"><span class="cell-main">${p.name}</span>${p.archived ? html` <span class="badge">в архиве</span>` : ''}</td>
			<td data-label="Артикул" style="font-family:var(--mono);font-size:13px">${p.sku}</td>
			<td data-label="SKU Ozon" style="font-family:var(--mono);font-size:13px">${p.ozon_id || html`<span class="faint">не привязан</span>`}</td>
			<td data-label="nmID WB" style="font-family:var(--mono);font-size:13px">${p.wb_id || html`<span class="faint">не привязан</span>`}</td>
			<td class="r" data-label="Операций">${p.ops}</td>
			<td class="w-act"><button class="icon-btn icon-btn--sm" type="button" data-more="${p.id}" aria-label="Действия">${icon('more')}</button></td>
		</tr>`)}</tbody>
	</table></div>
	<div style="padding:14px 20px;border-top:1px solid var(--border)"><div class="notice">${icon('info')}<div>SKU Ozon и nmID WB связывают товар с операциями из API площадок: по ним синхронизация понимает, о каком товаре речь. Операции с непривязанным товаром не теряются — они ждут привязки на странице «Подключения».</div></div></div>`;
}

function productForm(p, done) {
	formModal({
		title: p ? 'Товар' : 'Новый товар',
		sub: p ? p.name : 'Свяжите товар с карточками на площадках',
		route: 'products.save', id: p ? p.id : null, success: p ? 'Товар сохранён' : 'Товар добавлен',
		done: () => { refreshMeta(); App.cache.clear(); if (done) done(); },
		body: html`<div class="form-grid">
			${F.text('name', 'Название', { value: p ? p.name : '', cls: 'span-2', placeholder: 'Например, Товар В' })}
			${F.text('sku', 'Внутренний артикул', { value: p ? p.sku : '', placeholder: 'C-001', inputCls: 'input--mono' })}
			<div></div>
			${F.text('ozon_id', 'SKU на Ozon', { value: p ? p.ozon_id : '', optional: true, inputCls: 'input--mono', attrs: 'inputmode="numeric"' })}
			${F.text('wb_id', 'nmID на Wildberries', { value: p ? p.wb_id : '', optional: true, inputCls: 'input--mono', attrs: 'inputmode="numeric"' })}
		</div>`,
	});
}

async function removeProduct(p, done) {
	const ok = await confirmDialog(p.ops
		? { title: `Убрать «${p.name}» в архив?`, text: 'По товару есть операции, поэтому он не удаляется, а прячется из списков выбора. Отчёты за прошлые периоды не изменятся.', ok: 'В архив' }
		: { title: `Удалить «${p.name}»?`, text: 'Операций по товару нет, удаление ничего не изменит в отчётах.', ok: 'Удалить', danger: true });
	if (!ok) return;
	try {
		const r = await api('products.delete', { body: { id: p.id } });
		toast({ title: r.result === 'archived' ? 'Товар в архиве' : 'Товар удалён' });
		refreshMeta(); App.cache.clear(); done();
	} catch (e) { toastError(e); }
}

async function restoreProduct(p, done) {
	try {
		await api('products.restore', { body: { id: p.id } });
		toast({ title: 'Товар снова в работе' });
		refreshMeta(); App.cache.clear(); done();
	} catch (e) { toastError(e); }
}
