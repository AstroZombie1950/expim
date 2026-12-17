/* ═══════════════════════════════════════════════════════════════════
   Сводка — утренний экран собственника — и расшифровки показателей.
   ═══════════════════════════════════════════════════════════════════ */
'use strict';

App.views.dashboard = {
	title: 'Сводка',
	render(page) {
		page.innerHTML = String(html`
			<div class="toolbar"><div class="toolbar__group">${filtersHTML()}</div></div>
			<div id="dash">${dashSkeleton()}</div>`);
		Seg.sync(page);
		const box = page.querySelector('#dash');
		let seq = 0;
		let lastData = null;

		const load = async () => {
			const my = ++seq;
			const params = State.params();
			const key = 'dash:' + JSON.stringify(params);
			if (App.cache.has(key)) draw(App.cache.get(key));
			else if (lastData) box.style.opacity = '.55';
			try {
				const data = await api('dashboard', { params });
				if (my !== seq) return;
				App.cache.set(key, data);
				draw(data);
			} catch (e) {
				if (my === seq) toastError(e);
			} finally {
				if (my === seq) box.style.opacity = '';
			}
		};

		const draw = (d) => {
			lastData = d;
			box.style.transition = 'opacity .15s';
			box.innerHTML = String(dashHTML(d));
			fitSplitLabels(box);
			const chart = box.querySelector('#daily-chart');
			if (chart) dailyChart(chart, d.daily, d.period.from, d.period.to);
		};

		box.addEventListener('click', (e) => {
			const k = e.target.closest('[data-drill]');
			if (k) {
				openDrill(k.dataset.drill, { type: k.dataset.type || null, product_id: k.dataset.product || null, mp: k.dataset.mp ?? null, title: k.dataset.title || null });
				return;
			}
			const row = e.target.closest('tr[data-product]');
			if (row) openDrill('profit', { product_id: row.dataset.product, title: row.dataset.name });
		});
		box.addEventListener('keydown', (e) => {
			if (e.key === 'Enter') { const row = e.target.closest('tr[data-product]'); if (row) row.click(); }
		});
		bindSplitTips(box);

		const onResize = debounce(() => {
			if (!lastData) return;
			fitSplitLabels(box);
			const chart = box.querySelector('#daily-chart');
			if (chart) dailyChart(chart, lastData.daily, lastData.period.from, lastData.period.to);
		}, 120);
		window.addEventListener('resize', onResize);
		const off = bindFilters(page, load);
		App.views.dashboard.refresh = load;
		load();
		return () => { off(); window.removeEventListener('resize', onResize); Tooltip.hide(); App.views.dashboard.refresh = null; };
	},
};

function dashSkeleton() {
	const tile = html`<div class="kpi"><div class="skel skel-line" style="width:60%"></div><div class="skel skel-title"></div><div class="skel skel-line" style="width:80%"></div></div>`;
	return html`<div style="display:grid;gap:20px">
		<div class="kpis">${[1, 2, 3, 4, 5, 6].map(() => tile)}</div>
		<div class="grid">
			<div class="card col-5" style="min-height:300px"><div class="card__body" style="display:grid;gap:14px;align-content:start;padding-top:20px">${[1, 2, 3, 4].map(() => html`<div class="skel skel-line"></div>`)}</div></div>
			<div class="card col-7" style="min-height:300px"><div class="card__body" style="display:grid;gap:14px;align-content:start;padding-top:20px"><div class="skel" style="height:28px"></div>${[1, 2, 3, 4, 5].map(() => html`<div class="skel skel-line"></div>`)}</div></div>
			<div class="card col-12" style="min-height:340px"></div>
		</div>
	</div>`;
}

function kpiTile({ key, label, value, sub, color = null, tone = '', drill, aria }) {
	return html`<button class="kpi" type="button" data-drill="${drill}" aria-label="${aria || label + ': ' + value + '. Показать расшифровку'}">
		<span class="kpi__label">${color ? html`<span class="kpi__dot" style="--c:${color}"></span>` : ''}${label}</span>
		<span class="kpi__value ${tone}">${value}</span>
		<span class="kpi__sub">${sub}</span>
		${icon('arrowUpRight', 'kpi__go')}
	</button>`;
}

function dashHTML(d) {
	const k = d.kpi;
	const profitTone = k.profit > 0 ? 'is-good' : k.profit < 0 ? 'is-bad' : '';
	const tiles = [
		kpiTile({ label: 'Выручка', value: Fmt.money(k.revenue), sub: `${k.sales_count} ${Fmt.plural(k.sales_count, 'продажа', 'продажи', 'продаж')} · ${Fmt.qty(k.qty_sold - k.qty_returned)}`, color: sc('revenue'), drill: 'revenue' }),
		kpiTile({ label: 'Себестоимость', value: Fmt.money(k.cogs), sub: 'по FIFO, из партий закупки', color: sc('cogs'), drill: 'cogs' }),
		kpiTile({ label: 'Расходы площадок', value: Fmt.money(k.expenses), sub: 'комиссия, логистика, реклама', drill: 'expenses' }),
		kpiTile({ label: 'Прибыль', value: Fmt.money(k.profit), sub: 'выручка − себестоимость − расходы', color: sc('profit'), tone: profitTone, drill: 'profit' }),
		kpiTile({ label: 'Маржинальность', value: Fmt.pct(k.margin), sub: 'прибыль ÷ выручка', drill: 'profit' }),
		kpiTile({ label: 'В остатках', value: Fmt.money(k.stock_value), sub: `${Fmt.qty(k.stock_qty)} на ${Fmt.date(k.stock_date)}${k.transit_value ? ` · ещё ${Fmt.money(k.transit_value)} в пути` : ''}`, drill: 'stock' }),
	];

	const insights = d.insights.map((i) => html`<li class="insight insight--${i.tone}"><span class="insight__icon">${icon({ good: 'trendUp', bad: 'trendDown', warn: 'alert', info: 'info' }[i.tone])}</span><span>${i.text}</span></li>`);

	const daily = html`<div class="card col-12">
		<div class="card__head"><div><div class="card__title">Выручка и прибыль</div><div class="card__sub">${rangeLabel(d.period.from, d.period.to)}${State.mp ? ' · ' + Fmt.mp(State.mp) : ''}</div></div>
			<div class="chart-legend"><span class="chart-legend__item"><span class="chart-legend__sw" style="--c:${sc('revenue')}"></span>Выручка</span><span class="chart-legend__item"><span class="chart-legend__sw" style="--c:${sc('profit')}"></span>Прибыль</span></div>
		</div>
		<div class="card__body"><div class="chart" id="daily-chart"></div></div>
	</div>`;

	return html`<div style="display:grid;gap:20px">
		<div class="kpis">${tiles}</div>
		<div class="grid">
			<section class="card col-5" aria-labelledby="ins-t">
				<div class="card__head"><div class="card__title" id="ins-t">Главное за период</div></div>
				<div class="card__body"><ul class="insights">${insights}</ul></div>
			</section>
			<section class="card col-7" aria-labelledby="split-t">
				<div class="card__head"><div><div class="card__title" id="split-t">Куда уходит выручка</div><div class="card__sub">Каждый рубль выручки: сколько съели себестоимость и площадки, сколько осталось</div></div></div>
				<div class="card__body">${revenueSplitHTML(k)}</div>
			</section>
			${daily}
			${productsCard(d.products)}
			${d.marketplaces.filter((m) => m.marketplace).map((m) => mpCard(m, d.marketplaces.filter((x) => x.marketplace).length))}
		</div>
		${k.qty_uncovered > 0 ? html`<div class="notice notice--bad">${icon('alert')}<div>По ${Fmt.qty(k.qty_uncovered)} проданного не хватило остатка: себестоимость этих штук неизвестна, и прибыль завышена. Оформите недостающие поступления в разделе «Операции».</div></div>` : ''}
	</div>`;
}

function marginCell(m) {
	if (m == null) return html`<span class="faint">—</span>`;
	const w = Math.max(0, Math.min(100, m));
	return html`<span class="table-margin"><span class="num ${m < 0 ? 'num-bad' : ''}">${Fmt.pct(m)}</span><span class="meter"><span class="meter__fill ${m < 0 ? 'is-bad' : ''}" style="width:${m < 0 ? 100 : w}%"></span></span></span>`;
}

function productsCard(products) {
	const rows = products.filter((p) => p.product_id !== null || p.expenses !== 0);
	const body = rows.length ? html`<div class="table-wrap"><table class="table table--cards">
		<thead><tr><th>Товар</th><th class="r">Продано</th><th class="r">Выручка</th><th class="r">Себестоимость</th><th class="r">Расходы</th><th class="r">Прибыль</th><th class="r">Маржа</th><th class="r">Остаток</th></tr></thead>
		<tbody>${rows.map((p) => html`<tr class="${p.product_id ? 'is-click' : ''}" ${p.product_id ? raw(`data-product="${p.product_id}" data-name="${esc(p.name)}" tabindex="0"`) : ''}>
			<td class="cell-head"><span class="cell-main">${p.name}</span>${p.sku ? html`<span class="cell-sub">${p.sku}</span>` : ''}</td>
			<td class="r" data-label="Продано">${Fmt.qty(p.qty_sold - p.qty_returned)}</td>
			<td class="r" data-label="Выручка">${Fmt.money(p.revenue)}</td>
			<td class="r" data-label="Себестоимость">${Fmt.money(p.cogs)}</td>
			<td class="r" data-label="Расходы">${Fmt.money(p.expenses)}</td>
			<td class="r ${p.profit < 0 ? 'num-bad' : ''}" data-label="Прибыль"><b>${Fmt.money(p.profit)}</b></td>
			<td class="r" data-label="Маржа">${marginCell(p.margin)}</td>
			<td class="r" data-label="Остаток">${Fmt.qty(p.stock_qty)}<span class="cell-sub">${Fmt.money(p.stock_value)}</span></td>
		</tr>`)}</tbody>
	</table></div>` : html`<div class="empty-state">${icon('box')}<div class="empty-state__title">Товаров пока нет</div><div>Добавьте их в разделе «Склад → Товары»</div></div>`;
	return html`<section class="card col-12" aria-labelledby="prod-t">
		<div class="card__head card__head--border"><div><div class="card__title" id="prod-t">Товары</div><div class="card__sub">Какие товары приносят прибыль. Нажмите на строку — откроется расчёт по каждой продаже</div></div></div>
		<div class="card__body card__body--flush">${body}</div>
	</section>`;
}

function mpCard(m, count) {
	const exp = [
		{ key: 'commission', v: m.commission },
		{ key: 'logistics', v: m.logistics },
		{ key: 'advertising', v: m.advertising },
		{ key: 'other', v: m.other_expenses },
	];
	const max = Math.max(1, ...exp.map((e) => e.v));
	const share = m.revenue > 0 ? Math.round((m.expenses / m.revenue) * 100) : null;
	return html`<section class="card ${count > 1 ? 'col-6' : 'col-12'}">
		<div class="card__head">
			<div class="card__title"><span class="mp-logo mp-logo--${m.marketplace}">${m.marketplace === 'ozon' ? 'OZ' : 'WB'}</span>${m.name}</div>
			<button class="btn btn--ghost btn--sm" type="button" data-drill="profit" data-mp="${m.marketplace}" data-title="${m.name}">Расчёт${icon('chevRight')}</button>
		</div>
		<div class="card__body mp-card">
			<div class="mp-card__stats">
				<div class="stat"><span class="stat__label">Выручка</span><span class="stat__value">${Fmt.money(m.revenue)}</span></div>
				<div class="stat"><span class="stat__label">Прибыль</span><span class="stat__value" style="color:${m.profit < 0 ? 'var(--bad)' : 'inherit'}">${Fmt.money(m.profit)}</span></div>
				<div class="stat"><span class="stat__label">Маржа</span><span class="stat__value">${Fmt.pct(m.margin)}</span></div>
			</div>
			<div class="mp-card__exp">
				<div class="section-title" style="margin:0"><span>Расходы площадки</span><span class="faint" style="text-transform:none;letter-spacing:0;font-weight:500">${Fmt.money(m.expenses)}${share != null ? ` · ${share}% выручки` : ''}</span></div>
				${exp.filter((e) => e.v !== 0 || e.key !== 'other').map((e) => html`<button class="exp-row" type="button" data-drill="expenses" data-type="${e.key}" data-mp="${m.marketplace}" style="border:0;background:none;padding:2px 0;text-align:left;width:100%">
					<span class="exp-row__sw" style="--c:${sc(e.key)}"></span><span>${SERIES[e.key].name}</span><span class="num"><b>${Fmt.money(e.v)}</b></span>
					<span class="exp-row__bar"><i style="--c:${sc(e.key)};width:${(Math.max(0, e.v) / max) * 100}%"></i></span>
				</button>`)}
			</div>
		</div>
	</section>`;
}

// ─────────────────────────── Расшифровка ───────────────────────────

const DRILL_TITLES = {
	revenue: 'Выручка',
	cogs: 'Себестоимость',
	expenses: 'Расходы площадок',
	profit: 'Прибыль',
	stock: 'Товарные остатки',
};

/** Открыть расшифровку показателя: из каких операций он сложился. */
async function openDrill(metric, { type = null, product_id = null, mp = null, title = null } = {}) {
	const useMp = mp !== null && mp !== undefined ? mp : (State.mp || null);
	const params = { metric, ...State.params(), mp: useMp || null, product_id, type };
	const head = (title ? title + ' · ' : '') + DRILL_TITLES[metric] + (type ? ' · ' + SERIES[type].name.toLowerCase() : '');
	const sub = metric === 'stock'
		? 'На ' + Fmt.date(State.period.to > todayISO() ? todayISO() : State.period.to)
		: rangeLabel(State.period.from, State.period.to) + (useMp ? ' · ' + Fmt.mp(useMp) : '');
	const d = Drawer.open({
		title: head, sub,
		body: html`${[1, 2, 3, 4, 5, 6].map(() => html`<div class="skel skel-line" style="height:16px"></div>`)}`,
	});
	try {
		const data = await api('drill', { params });
		if (d.closed) return;
		d.setBody(drillHTML(metric, data, type));
		d.root.addEventListener('click', (e) => {
			const s = e.target.closest('[data-sale]');
			if (s) { openSale(Number(s.dataset.sale)); return; }
			const term = e.target.closest('[data-term]');
			if (term) openDrill(term.dataset.term, { product_id, mp: useMp, title });
		});
	} catch (e) {
		if (!d.closed) d.setBody(html`<div class="notice notice--bad">${icon('alert')}<div>${e.message}</div></div>`);
	}
}

function lotLabel(type, date) {
	if (type === 'none') return html`<span class="badge badge--bad">${icon('alert')}не хватило остатка</span>`;
	if (type === 'return') return html`возврат от ${Fmt.date(date)}`;
	return html`партия от ${Fmt.date(date)}`;
}

function drillHTML(metric, data, type) {
	const sum = (rows, k) => rows.reduce((s, r) => s + Number(r[k] || 0), 0);
	const empty = html`<div class="empty-state">${icon('inbox')}<div class="empty-state__title">Операций нет</div><div>За выбранный период по этому показателю ничего не найдено</div></div>`;

	if (metric === 'revenue') {
		const rows = data.lines;
		if (!rows.length) return empty;
		return html`<div class="notice">${icon('info')}<div>Выручка — это продажи по цене площадки. Возврат уменьшает выручку в день возврата.</div></div>
			<table class="mini-table"><thead><tr><th>Операция</th><th class="r">Кол-во × цена</th><th class="r">Сумма</th></tr></thead>
			<tbody>${rows.map((r) => html`<tr class="is-click" data-sale="${r.sale_id}" style="cursor:pointer">
				<td><b>${r.kind === 'return' ? 'Возврат' : 'Продажа'} ${Fmt.date(r.date)}</b> ${mpBadge(r.marketplace)}<span class="cell-sub" style="display:block;color:var(--text-3);font-size:12px">${r.product}${r.external_id ? ' · ' + r.external_id : ''}</span></td>
				<td class="r nowrap">${r.qty} × ${Fmt.money(r.price)}</td><td class="r nowrap ${r.amount < 0 ? 'num-bad' : ''}"><b>${Fmt.money(r.amount)}</b></td></tr>`)}</tbody>
			<tfoot><tr><td>Итого</td><td></td><td class="r nowrap">${Fmt.money(sum(rows, 'amount'))}</td></tr></tfoot></table>`;
	}

	if (metric === 'cogs') {
		const rows = data.lines;
		if (!rows.length) return empty;
		return html`<div class="notice">${icon('info')}<div>Себестоимость считается по FIFO: каждая продажа списывает товар из самой ранней партии, где он ещё остался. Если продажа забрала товар из двух партий, здесь две строки.</div></div>
			<table class="mini-table"><thead><tr><th>Продажа → партия</th><th class="r">Кол-во × цена закупки</th><th class="r">Сумма</th></tr></thead>
			<tbody>${rows.map((r) => html`<tr data-sale="${r.sale_id}" style="cursor:pointer">
				<td><b>${r.kind === 'return' ? 'Возврат' : 'Продажа'} ${Fmt.date(r.date)}</b> ${mpBadge(r.marketplace)}<span style="display:block;color:var(--text-3);font-size:12px">${r.product} · ${lotLabel(r.lot_type, r.lot_date)}</span></td>
				<td class="r nowrap">${Math.abs(r.qty)} × ${Fmt.money(r.unit_cost)}</td><td class="r nowrap ${r.amount < 0 ? 'num-bad' : ''}"><b>${Fmt.money(r.amount)}</b></td></tr>`)}</tbody>
			<tfoot><tr><td>Итого</td><td></td><td class="r nowrap">${Fmt.money(sum(rows, 'amount'))}</td></tr></tfoot></table>`;
	}

	if (metric === 'expenses') {
		const rows = data.lines;
		if (!rows.length) return empty;
		const byType = {};
		rows.forEach((r) => { byType[r.type_name] = (byType[r.type_name] || 0) + Number(r.amount); });
		return html`${!type ? html`<dl class="kv">${Object.entries(byType).map(([n, v]) => html`<dt>${n}</dt><dd>${Fmt.money(v)}</dd>`)}<dt class="kv__total">Всего</dt><dd class="kv__total">${Fmt.money(sum(rows, 'amount'))}</dd></dl>` : ''}
			<table class="mini-table"><thead><tr><th>Расход</th><th class="r">Сумма</th></tr></thead>
			<tbody>${rows.map((r) => html`<tr ${r.sale_id ? raw(`data-sale="${r.sale_id}" style="cursor:pointer"`) : ''}>
				<td><b>${r.type_name}</b> · ${Fmt.date(r.date)} ${mpBadge(r.marketplace)}<span style="display:block;color:var(--text-3);font-size:12px">${r.product || 'без товара'}${r.comment ? ' · ' + r.comment : ''}${r.sale_id ? ' · к продаже' : ''}</span></td>
				<td class="r nowrap"><b>${Fmt.money(r.amount)}</b></td></tr>`)}</tbody>
			<tfoot><tr><td>Итого</td><td class="r nowrap">${Fmt.money(sum(rows, 'amount'))}</td></tr></tfoot></table>`;
	}

	if (metric === 'profit') {
		const s = data.sales, o = data.other_expenses, r = data.returns;
		if (!s.length && !o.length && !r.length) return empty;
		const rev = sum(s, 'revenue') + sum(r, 'revenue');
		const cogs = sum(s, 'cogs') + sum(r, 'cogs');
		const exp = sum(s, 'expenses') + sum(o, 'amount');
		const profit = rev - cogs - exp;
		const margin = rev > 0 ? (profit / rev) * 100 : null;
		return html`<div class="formula" aria-label="Формула прибыли">
				<button class="formula__term" type="button" data-term="revenue" style="border:0;background:none;padding:0;text-align:left"><small>Выручка</small><b>${Fmt.money(rev)}</b></button><span class="formula__op">−</span>
				<button class="formula__term" type="button" data-term="cogs" style="border:0;background:none;padding:0;text-align:left"><small>Себестоимость</small><b>${Fmt.money(cogs)}</b></button><span class="formula__op">−</span>
				<button class="formula__term" type="button" data-term="expenses" style="border:0;background:none;padding:0;text-align:left"><small>Расходы</small><b>${Fmt.money(exp)}</b></button><span class="formula__op">=</span>
				<span class="formula__term"><small>Прибыль${margin != null ? ', маржа ' + Fmt.pct(margin) : ''}</small><b style="color:${profit < 0 ? 'var(--bad)' : 'var(--good)'}">${Fmt.money(profit)}</b></span>
			</div>
			${s.length ? html`<div><div class="section-title">По продажам</div>
			<table class="mini-table"><thead><tr><th>Продажа</th><th class="r">Выручка</th><th class="r">Себест.</th><th class="r">Расходы</th><th class="r">Прибыль</th></tr></thead>
			<tbody>${s.map((x) => html`<tr data-sale="${x.sale_id}" style="cursor:pointer">
				<td><b>${Fmt.date(x.date)}</b> ${mpBadge(x.marketplace)}<span style="display:block;color:var(--text-3);font-size:12px">${x.product} · ${x.qty} шт.</span></td>
				<td class="r nowrap">${Fmt.money(x.revenue)}</td><td class="r nowrap">${Fmt.money(x.cogs)}</td><td class="r nowrap">${Fmt.money(x.expenses)}</td>
				<td class="r nowrap ${x.profit < 0 ? 'num-bad' : ''}"><b>${Fmt.money(x.profit)}</b></td></tr>`)}</tbody>
			<tfoot><tr><td>Итого</td><td class="r nowrap">${Fmt.money(sum(s, 'revenue'))}</td><td class="r nowrap">${Fmt.money(sum(s, 'cogs'))}</td><td class="r nowrap">${Fmt.money(sum(s, 'expenses'))}</td><td class="r nowrap">${Fmt.money(sum(s, 'profit'))}</td></tr></tfoot></table></div>` : ''}
			${r.length ? html`<div><div class="section-title">Возвраты</div><table class="mini-table"><tbody>${r.map((x) => html`<tr data-sale="${x.sale_id}" style="cursor:pointer"><td><b>${Fmt.date(x.date)}</b> ${mpBadge(x.marketplace)}<span style="display:block;color:var(--text-3);font-size:12px">${x.product} · ${x.qty} шт.: выручка ${Fmt.money(x.revenue)}, себестоимость вернулась на склад ${Fmt.money(-x.cogs)}</span></td><td class="r nowrap"><b>${Fmt.money(x.profit)}</b></td></tr>`)}</tbody></table></div>` : ''}
			${o.length ? html`<div><div class="section-title">Расходы без привязки к продаже</div><table class="mini-table"><tbody>${o.map((x) => html`<tr><td><b>${x.type_name}</b> · ${Fmt.date(x.date)} ${mpBadge(x.marketplace)}<span style="display:block;color:var(--text-3);font-size:12px">${x.product || 'без товара'}${x.comment ? ' · ' + x.comment : ''}</span></td><td class="r nowrap"><b>−${Fmt.money(x.amount)}</b></td></tr>`)}</tbody></table></div>` : ''}`;
	}

	if (metric === 'stock') {
		const prods = data.products.filter((p) => p.qty > 0);
		const tr = data.transit;
		const transit = tr && tr.items.length ? html`<div><div class="section-title">В пути — в остаток не входит</div><table class="mini-table"><tbody>
				${tr.items.map((x) => html`<tr><td><b>${x.product}</b><span style="display:block;color:var(--text-3);font-size:12px">заказ ${Fmt.date(x.order_date)} · ${Fmt.qty(x.qty)} × ${Fmt.money(x.unit_cost)}</span></td><td class="r nowrap"><b>${Fmt.money(x.value)}</b></td></tr>`)}
			</tbody></table></div>` : '';
		if (!prods.length) return html`<div class="empty-state">${icon('box')}<div class="empty-state__title">Склад пуст</div></div>${transit}`;
		return html`<div class="notice">${icon('info')}<div>Остатки оценены по цене закупки тех партий, из которых они ещё не проданы (FIFO): сначала уходит товар из ранних партий.</div></div>
			<dl class="kv">${prods.map((p) => html`<dt>${p.name} · ${Fmt.qty(p.qty)}</dt><dd>${Fmt.money(p.value)}</dd>`)}<dt class="kv__total">Всего · ${Fmt.qty(data.qty)}</dt><dd class="kv__total">${Fmt.money(data.value)}</dd></dl>
			${prods.map((p) => html`<div><div class="section-title">${p.name}</div><table class="mini-table"><thead><tr><th>Партия</th><th class="r">Осталось</th><th class="r">Цена закупки</th><th class="r">Стоимость</th></tr></thead><tbody>
				${p.lots.map((l) => html`<tr><td>${l.lot_type === 'return' ? 'Возврат' : 'Поступление'} от ${Fmt.date(l.date)}</td><td class="r">${l.left} из ${l.qty}</td><td class="r nowrap">${Fmt.money(l.unit_cost)}</td><td class="r nowrap"><b>${Fmt.money(l.value)}</b></td></tr>`)}
			</tbody></table></div>`)}
			${transit}`;
	}
	return empty;
}

// ─────────────────────────── Карточка продажи ───────────────────────────
async function openSale(id) {
	const d = Drawer.open({ title: 'Продажа', body: html`${[1, 2, 3, 4, 5].map(() => html`<div class="skel skel-line" style="height:16px"></div>`)}` });
	const load = async () => {
		const data = await api('sale', { params: { id } });
		if (d.closed) return;
		const s = data.sale, t = data.totals;
		const manual = s.source === 'manual';
		d.root.querySelector('.drawer__title').textContent = `Продажа от ${Fmt.date(s.sale_date)}`;
		const sub = d.root.querySelector('.drawer__sub') || d.root.querySelector('.drawer__title').parentElement.appendChild(el('<div class="drawer__sub"></div>'));
		sub.textContent = `${Fmt.mp(s.marketplace)} · ${s.product}`;
		d.setBody(html`
			<div class="formula">
				<span class="formula__term"><small>Выручка</small><b>${Fmt.money(t.revenue)}</b></span><span class="formula__op">−</span>
				<span class="formula__term"><small>Себестоимость</small><b>${Fmt.money(t.cogs)}</b></span><span class="formula__op">−</span>
				<span class="formula__term"><small>Расходы</small><b>${Fmt.money(t.expenses)}</b></span><span class="formula__op">=</span>
				<span class="formula__term"><small>Прибыль</small><b style="color:${t.profit < 0 ? 'var(--bad)' : 'var(--good)'}">${Fmt.money(t.profit)}</b></span>
			</div>
			<dl class="kv">
				<dt>Товар</dt><dd>${s.product} <span class="faint">${s.sku}</span></dd>
				<dt>Количество × цена</dt><dd>${s.qty} × ${Fmt.money(s.unit_price)}</dd>
				<dt>Площадка</dt><dd>${mpBadge(s.marketplace)}</dd>
				<dt>Источник</dt><dd>${srcBadge(s.source)}</dd>
				${s.external_id ? html`<dt>${s.marketplace === 'ozon' ? 'Отправление' : 'Заказ (srid)'}</dt><dd class="nowrap" style="font-family:var(--mono);font-size:12px">${s.external_id}</dd>` : ''}
				${s.comment ? html`<dt>Комментарий</dt><dd>${s.comment}</dd>` : ''}
			</dl>
			${t.uncovered ? html`<div class="notice notice--bad">${icon('alert')}<div>Для ${Fmt.qty(t.uncovered)} не хватило остатка на дату продажи: их себестоимость неизвестна. Оформите поступление с датой не позже ${Fmt.date(s.sale_date)} — пересчёт произойдёт сам.</div></div>` : ''}
			<div><div class="section-title">Себестоимость по FIFO</div>
				<table class="mini-table"><thead><tr><th>Списано из</th><th class="r">Кол-во × цена</th><th class="r">Сумма</th></tr></thead>
				<tbody>${data.allocations.map((a) => html`<tr><td>${lotLabel(a.lot_type, a.lot_date)}${a.supplier ? html`<span style="display:block;color:var(--text-3);font-size:12px">${a.supplier}</span>` : ''}</td><td class="r nowrap">${a.qty} × ${Fmt.money(a.unit_cost)}</td><td class="r nowrap"><b>${Fmt.money(a.qty * a.unit_cost)}</b></td></tr>`)}</tbody></table>
			</div>
			<div><div class="section-title">Расходы по продаже</div>
				${data.expenses.length ? html`<table class="mini-table"><tbody>${data.expenses.map((e) => html`<tr><td>${e.type_name}<span style="display:block;color:var(--text-3);font-size:12px">${e.comment || (e.source === 'manual' ? 'внесён вручную' : 'из API ' + Fmt.mpShort(e.source))}</span></td><td class="r nowrap"><b>${Fmt.money(e.amount)}</b></td></tr>`)}</tbody>
				<tfoot><tr><td>Итого</td><td class="r nowrap">${Fmt.money(t.expenses)}</td></tr></tfoot></table>` : html`<p class="muted">Расходов, привязанных к этой продаже, нет</p>`}
			</div>
			${data.returns.length ? html`<div><div class="section-title">Возвраты</div><table class="mini-table"><tbody>${data.returns.map((r) => html`<tr><td>${Fmt.date(r.return_date)} · ${r.qty} шт.<span style="display:block;color:var(--text-3);font-size:12px">на склад вернулось ${Fmt.money(r.cogs)} себестоимости${r.comment ? ' · ' + r.comment : ''}</span></td>
				<td class="r">${r.source === 'manual' ? html`<button class="icon-btn icon-btn--sm" type="button" data-del-return="${r.id}" aria-label="Удалить возврат">${icon('trash')}</button>` : ''}</td></tr>`)}</tbody></table></div>` : ''}
			${!manual ? html`<div class="notice">${icon('lock')}<div>Продажа загружена из API ${Fmt.mp(s.marketplace)}. Правит её площадка: при следующей синхронизации изменения подтянутся сами. Возвраты по ней тоже придут из отчёта площадки.</div></div>` : ''}
		`);
		d.setFoot(manual ? html`
			<button class="btn btn--danger" type="button" data-del>${icon('trash')}<span>Удалить</span></button><span class="spacer"></span>
			${t.returnable_qty > 0 ? html`<button class="btn" type="button" data-ret>${icon('undo')}<span>Возврат</span></button>` : ''}
			<button class="btn btn--primary" type="button" data-edit>${icon('edit')}<span>Изменить</span></button>` : html`<span class="spacer"></span><button class="btn" type="button" data-close>Закрыть</button>`);
		d.data = data;
	};
	d.root.addEventListener('click', async (e) => {
		if (!d.data) return;
		if (e.target.closest('[data-edit]')) {
			saleForm(d.data, () => { load(); afterChange(); });
		} else if (e.target.closest('[data-ret]')) {
			returnForm(d.data, () => { load(); afterChange(); });
		} else if (e.target.closest('[data-del]')) {
			const ok = await confirmDialog({ title: 'Удалить продажу?', text: 'Вместе с ней удалятся возвраты и расходы, внесённые в форме продажи. Себестоимость остальных продаж пересчитается.', ok: 'Удалить', danger: true });
			if (!ok) return;
			try {
				await api('sales.delete', { body: { id } });
				toast({ title: 'Продажа удалена', text: 'Показатели пересчитаны' });
				d.close();
				afterChange();
			} catch (err) { toastError(err); }
		} else {
			const dr = e.target.closest('[data-del-return]');
			if (dr) {
				const ok = await confirmDialog({ title: 'Удалить возврат?', text: 'Товар снова будет считаться проданным.', ok: 'Удалить', danger: true });
				if (!ok) return;
				try {
					await api('returns.delete', { body: { id: Number(dr.dataset.delReturn) } });
					toast({ title: 'Возврат удалён' });
					load(); afterChange();
				} catch (err) { toastError(err); }
			}
		}
	});
	try { await load(); } catch (e) { if (!d.closed) d.setBody(html`<div class="notice notice--bad">${icon('alert')}<div>${e.message}</div></div>`); }
}

/** После любой правки: сбросить кэш и перерисовать текущий раздел. */
function afterChange() {
	App.cache.clear();
	refreshMeta();
	const view = App.views[Router.parse().section];
	if (view && view.refresh) view.refresh();
}
