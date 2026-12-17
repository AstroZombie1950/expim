/* ═══════════════════════════════════════════════════════════════════
   Графики — своё SVG, без библиотек.
   Правила: одна ось, тонкие столбцы (≤ 24 px) со скруглением только на
   конце значения, зазор 2 px между соседями, подписи — цветом текста,
   легенда при двух сериях и больше, подсказка при наведении.
   Цвет закреплён за сущностью (себестоимость всегда синяя и т. д.).
   ═══════════════════════════════════════════════════════════════════ */
'use strict';

const SERIES = {
	cogs: { name: 'Себестоимость', var: '--s-cogs' },
	commission: { name: 'Комиссия', var: '--s-commission' },
	logistics: { name: 'Логистика', var: '--s-logistics' },
	advertising: { name: 'Реклама', var: '--s-advertising' },
	other: { name: 'Прочее', var: '--s-other' },
	profit: { name: 'Прибыль', var: '--s-profit' },
	revenue: { name: 'Выручка', var: '--s-revenue' },
};
const sc = (key) => `var(${SERIES[key].var})`;

/** «Куда уходит выручка»: высокая сегментированная полоса + легенда с суммами. */
function revenueSplitHTML(k) {
	const parts = [
		{ key: 'cogs', v: k.cogs },
		{ key: 'commission', v: k.commission },
		{ key: 'logistics', v: k.logistics },
		{ key: 'advertising', v: k.advertising },
		{ key: 'other', v: k.other_expenses },
	];
	const loss = k.profit < 0;
	if (!loss) parts.push({ key: 'profit', v: k.profit });
	const whole = loss ? parts.reduce((s, p) => s + Math.max(0, p.v), 0) : k.revenue;
	if (whole <= 0) {
		return html`<div class="chart-empty" style="height:180px">За период нет выручки</div>`;
	}
	const pct = (v) => (v / whole) * 100;
	const bar = parts.filter((p) => p.v > 0).map((p) => html`<div class="split__part ${p.key === 'advertising' ? 'is-dark-text' : ''}" style="--c:${sc(p.key)};flex-grow:${p.v};flex-basis:0"
		data-tip="${SERIES[p.key].name}" data-amount="${p.v}" data-share="${pct(p.v)}" tabindex="0" aria-label="${SERIES[p.key].name}: ${Fmt.money(p.v)}, ${Fmt.pct(pct(p.v))}"><span>${Math.round(pct(p.v))}%</span></div>`);
	const rows = parts.map((p) => html`<button class="legend__row" type="button" data-drill="${p.key === 'cogs' ? 'cogs' : p.key === 'profit' ? 'profit' : 'expenses'}" ${['commission', 'logistics', 'advertising', 'other'].includes(p.key) ? raw(`data-type="${p.key}"`) : ''}>
		<span class="legend__swatch" style="--c:${sc(p.key)}"></span>
		<span class="legend__name">${SERIES[p.key].name}</span>
		<span class="legend__val">${Fmt.money(p.v)}</span>
		<span class="legend__pct">${Fmt.pct(pct(p.v))}</span>
	</button>`);
	return html`<div class="split" role="img" aria-label="Структура выручки">${bar}</div>
		<div class="legend">${rows}
			<div class="legend__row legend__row--total"><span></span><span class="legend__name">${loss ? 'Убыток' : 'Выручка'}</span><span class="legend__val ${loss ? 'num-bad' : ''}">${Fmt.money(loss ? k.profit : k.revenue)}</span><span class="legend__pct">${loss ? '' : '100%'}</span></div>
		</div>`;
}

/** Подписи внутри сегментов: показываем, только если помещаются целиком. */
function fitSplitLabels(root) {
	$$('.split__part', root).forEach((p) => {
		const span = p.querySelector('span');
		span.style.visibility = 'visible';
		if (span.offsetWidth + 14 > p.clientWidth) span.style.visibility = 'hidden';
	});
}

function bindSplitTips(root) {
	root.addEventListener('mousemove', (e) => {
		const p = e.target.closest('.split__part');
		if (!p) { Tooltip.hide(); return; }
		Tooltip.show(html`<div class="tooltip__title">${p.dataset.tip}</div>
			<div class="tooltip__row"><span class="tooltip__key">Сумма</span><span class="tooltip__val">${Fmt.money(Number(p.dataset.amount))}</span></div>
			<div class="tooltip__row"><span class="tooltip__key">Доля выручки</span><span class="tooltip__val">${Fmt.pct(Number(p.dataset.share))}</span></div>`, e.clientX, e.clientY);
	});
	root.addEventListener('mouseleave', () => Tooltip.hide());
}

// ─────────────────────────── Столбцы по дням ───────────────────────────

/** Ряд дней без пропусков; длинный период — по неделям или месяцам. */
function bucketize(daily, from, to) {
	const map = new Map(daily.map((d) => [d.date, d]));
	const days = Math.round((parseISO(to) - parseISO(from)) / 86400000) + 1;
	const mode = days > 400 ? 'month' : days > 62 ? 'week' : 'day';
	const buckets = new Map();
	for (let i = 0; i < days && i < 4000; i++) {
		const iso = addDays(from, i);
		const d = parseISO(iso);
		let key = iso, label = Fmt.dateShort(iso), title = Fmt.date(iso);
		if (mode === 'week') {
			const monday = addDays(iso, -((d.getDay() + 6) % 7));
			key = monday; label = Fmt.dateShort(monday); title = 'Неделя с ' + Fmt.date(monday);
		} else if (mode === 'month') {
			key = iso.slice(0, 7); label = MONTHS_SHORT[d.getMonth()] + (d.getMonth() === 0 ? ' ' + d.getFullYear() : '');
			title = MONTHS[d.getMonth()] + ' ' + d.getFullYear();
		}
		if (!buckets.has(key)) buckets.set(key, { key, label, title, revenue: 0, cogs: 0, expenses: 0, profit: 0, from: iso, to: iso });
		const b = buckets.get(key);
		b.to = iso;
		const v = map.get(iso);
		if (v) { b.revenue += v.revenue; b.cogs += v.cogs; b.expenses += v.expenses; b.profit += v.profit; }
	}
	return { mode, items: [...buckets.values()] };
}

/** Ровные деления оси: 0, 1 000, 2 000… */
function niceTicks(min, max, count = 4) {
	if (min === max) { max = min + 100; }
	const span = max - min;
	const raw0 = span / count;
	const mag = Math.pow(10, Math.floor(Math.log10(raw0)));
	const step = [1, 2, 2.5, 5, 10].map((m) => m * mag).find((s) => s >= raw0) || 10 * mag;
	const lo = Math.floor(min / step) * step;
	const hi = Math.ceil(max / step) * step;
	const ticks = [];
	for (let v = lo; v <= hi + step / 2; v += step) ticks.push(Math.round(v));
	return ticks;
}

/** Колонка со скруглением 4 px только на конце значения, у нуля — прямой угол. */
function colPath(x, w, y0, y1) {
	const r = Math.min(4, w / 2, Math.abs(y1 - y0));
	if (Math.abs(y1 - y0) < 0.5) return '';
	if (y1 < y0) { // вверх
		return `M${x},${y0}V${y1 + r}Q${x},${y1} ${x + r},${y1}H${x + w - r}Q${x + w},${y1} ${x + w},${y1 + r}V${y0}Z`;
	}
	return `M${x},${y0}V${y1 - r}Q${x},${y1} ${x + r},${y1}H${x + w - r}Q${x + w},${y1} ${x + w},${y1 - r}V${y0}Z`;
}

function dailyChart(container, daily, from, to) {
	const { mode, items } = bucketize(daily, from, to);
	const W = Math.max(280, container.clientWidth);
	const H = container.clientHeight || 260;
	const hasData = items.some((b) => b.revenue !== 0 || b.profit !== 0);
	if (!hasData) {
		container.innerHTML = '<div class="chart-empty">За период нет продаж — графику нечего показать</div>';
		return;
	}
	const pad = { l: 56, r: 8, t: 12, b: 26 };
	const iw = W - pad.l - pad.r, ih = H - pad.t - pad.b;
	const vals = items.flatMap((b) => [b.revenue, b.profit, 0]);
	const ticks = niceTicks(Math.min(...vals), Math.max(...vals));
	const yMin = ticks[0], yMax = ticks[ticks.length - 1];
	const y = (v) => pad.t + ih - ((v - yMin) / (yMax - yMin)) * ih;
	const band = iw / items.length;
	const barW = Math.max(2, Math.min(24, (band - 6) / 2 - 1));
	const groupW = barW * 2 + 2;
	const y0 = y(0);
	const labelEvery = Math.max(1, Math.ceil(items.length / Math.max(2, Math.floor(iw / 64))));

	let svg = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Выручка и прибыль ${mode === 'day' ? 'по дням' : mode === 'week' ? 'по неделям' : 'по месяцам'}">`;
	ticks.forEach((t) => {
		svg += `<line class="${t === 0 ? 'axis-line' : 'grid-line'}" x1="${pad.l}" x2="${W - pad.r}" y1="${y(t)}" y2="${y(t)}"/>`;
		svg += `<text x="${pad.l - 8}" y="${y(t) + 4}" text-anchor="end">${esc(Fmt.moneyShort(t))}</text>`;
	});
	items.forEach((b, i) => {
		const cx = pad.l + band * i + band / 2;
		svg += `<rect class="hover-band" data-i="${i}" x="${pad.l + band * i + 1}" y="${pad.t}" width="${Math.max(1, band - 2)}" height="${ih}" rx="4"/>`;
		const x0 = cx - groupW / 2;
		svg += `<path class="bar" data-i="${i}" d="${colPath(x0, barW, y0, y(b.revenue))}" fill="${sc('revenue')}"/>`;
		svg += `<path class="bar" data-i="${i}" d="${colPath(x0 + barW + 2, barW, y0, y(b.profit))}" fill="${sc('profit')}"/>`;
		if (i % labelEvery === 0) svg += `<text x="${cx}" y="${H - 6}" text-anchor="middle">${esc(b.label)}</text>`;
	});
	items.forEach((b, i) => {
		svg += `<rect class="hit" data-i="${i}" x="${pad.l + band * i}" y="${pad.t}" width="${band}" height="${ih}"/>`;
	});
	svg += '<g class="bar-vals" aria-hidden="true"></g></svg>';
	container.innerHTML = svg;

	const svgEl = container.querySelector('svg');
	const valBox = svgEl.querySelector('.bar-vals');
	/**
	 * Суммы столбцов группы под курсором: плашка над группой, у каждой
	 * суммы — квадратик цвета своего столбца. Не влезает сверху — встаёт
	 * сбоку от группы. Остальные группы приглушаются.
	 */
	const showVals = (i) => {
		const b = items[i];
		const cx = pad.l + band * i + band / 2;
		const gx0 = cx - groupW / 2;
		const rows = [['revenue', b.revenue], ['profit', b.profit]];
		valBox.innerHTML = '<rect class="bar-vals__bg" rx="6"/>' + rows.map(([k, v]) =>
			`<rect class="bar-vals__sw" width="8" height="8" rx="2" fill="${sc(k)}"/><text class="bar-vals__t">${esc(Fmt.money(v))}</text>`).join('');
		const texts = valBox.querySelectorAll('text'), sws = valBox.querySelectorAll('.bar-vals__sw');
		const tw = Math.max(...Array.from(texts, (t) => t.getComputedTextLength()));
		const padX = 8, padY = 6, lineH = 16;
		const boxW = Math.ceil(padX * 2 + 8 + 6 + tw), boxH = padY * 2 + lineH * 2 - 2;
		const top = Math.min(y(b.revenue), y(b.profit), y0);
		let bx = cx - boxW / 2, by = top - boxH - 6;
		if (by < 2) {
			by = pad.t;
			bx = gx0 + groupW + 8;
			if (bx + boxW > W - pad.r) bx = gx0 - 8 - boxW;
		}
		bx = Math.max(pad.l, Math.min(bx, W - pad.r - boxW));
		const bg = valBox.querySelector('.bar-vals__bg');
		bg.setAttribute('x', bx); bg.setAttribute('y', by); bg.setAttribute('width', boxW); bg.setAttribute('height', boxH);
		texts.forEach((t, j) => {
			const ly = by + padY + j * lineH;
			sws[j].setAttribute('x', bx + padX); sws[j].setAttribute('y', ly + 3);
			t.setAttribute('x', bx + padX + 14); t.setAttribute('y', ly + 11);
		});
		$$('.bar', svgEl).forEach((p) => p.classList.toggle('is-on', Number(p.dataset.i) === i));
		svgEl.classList.add('is-hover');
		valBox.classList.add('is-on');
	};
	let last = -1;
	svgEl.addEventListener('mousemove', (e) => {
		const hit = e.target.closest('.hit');
		if (!hit) return;
		const i = Number(hit.dataset.i);
		if (i !== last) {
			$$('.hover-band', svgEl).forEach((r) => r.classList.toggle('is-on', Number(r.dataset.i) === i));
			showVals(i);
			last = i;
		}
		const b = items[i];
		Tooltip.show(html`<div class="tooltip__title">${b.title}</div>
			<div class="tooltip__row"><span class="tooltip__key"><span class="chart-legend__sw" style="--c:${sc('revenue')}"></span>Выручка</span><span class="tooltip__val">${Fmt.money(b.revenue)}</span></div>
			<div class="tooltip__row"><span class="tooltip__key"><span class="chart-legend__sw" style="--c:var(--border-strong)"></span>Себестоимость</span><span class="tooltip__val">${Fmt.money(b.cogs)}</span></div>
			<div class="tooltip__row"><span class="tooltip__key"><span class="chart-legend__sw" style="--c:var(--border-strong)"></span>Расходы</span><span class="tooltip__val">${Fmt.money(b.expenses)}</span></div>
			<div class="tooltip__row"><span class="tooltip__key"><span class="chart-legend__sw" style="--c:${sc('profit')}"></span>Прибыль</span><span class="tooltip__val">${Fmt.money(b.profit)}</span></div>`, e.clientX, e.clientY);
	});
	svgEl.addEventListener('mouseleave', () => {
		Tooltip.hide();
		$$('.hover-band', svgEl).forEach((r) => r.classList.remove('is-on'));
		svgEl.classList.toggle('is-hover', false);
		valBox.classList.toggle('is-on', false);
		last = -1;
	});
	return { mode };
}
