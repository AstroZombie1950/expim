/* ═══════════════════════════════════════════════════════════════════
   Компоненты: уведомления, окна, панели, выпадающие списки, календарь,
   выбор периода, сегменты, формы. Ни одного браузерного alert/confirm,
   ни одного нативного <select> и всплывающей подсказки валидации.
   ═══════════════════════════════════════════════════════════════════ */
'use strict';

const isMobile = () => window.matchMedia('(max-width: 719px)').matches;
const layers = () => document.getElementById('layers') || document.body;

// ─────────────────────────── Уведомления ───────────────────────────
function toast({ type = 'success', title, text = '', timeout = 4500 }) {
	const box = document.getElementById('toasts');
	const ic = { success: 'success', error: 'error', info: 'info', warning: 'alert' }[type];
	const t = el(html`<div class="toast toast--${type}" role="${type === 'error' ? 'alert' : 'status'}">
		${icon(ic, 'toast__icon')}
		<div><div class="toast__title">${title}</div>${text ? html`<div class="toast__text">${text}</div>` : ''}</div>
		<button class="toast__close" type="button" aria-label="Закрыть">${icon('close')}</button>
		<div class="toast__bar"></div>
	</div>`);
	box.appendChild(t);
	while (box.children.length > 4) box.firstElementChild.remove();
	const bar = t.querySelector('.toast__bar');
	let timer;
	const close = () => {
		clearTimeout(timer);
		t.classList.add('is-closing');
		t.addEventListener('transitionend', () => t.remove(), { once: true });
		setTimeout(() => t.remove(), 400);
	};
	t.querySelector('.toast__close').addEventListener('click', close);
	requestAnimationFrame(() => {
		t.classList.add('is-open');
		if (timeout) {
			bar.animate([{ transform: 'scaleX(1)' }, { transform: 'scaleX(0)' }], { duration: timeout, easing: 'linear', fill: 'forwards' });
			timer = setTimeout(close, timeout);
		}
	});
	t.addEventListener('mouseenter', () => { clearTimeout(timer); bar.getAnimations().forEach((a) => a.pause()); });
	t.addEventListener('mouseleave', () => { if (timeout) { bar.getAnimations().forEach((a) => a.play()); timer = setTimeout(close, 1800); } });
	return close;
}
const toastError = (e) => toast({ type: 'error', title: e && e.message ? e.message : 'Что-то пошло не так', timeout: 6000 });

// ─────────────────────────── Слои: окна и панели ───────────────────────────
const Layers = {
	stack: [],
	push(layer) {
		this.stack.push(layer);
		document.documentElement.style.overflow = 'hidden';
	},
	remove(layer) {
		this.stack = this.stack.filter((l) => l !== layer);
		if (!this.stack.length) document.documentElement.style.overflow = '';
	},
	top() { return this.stack[this.stack.length - 1]; },
	closeAll() { [...this.stack].reverse().forEach((l) => l.close()); },
};

function openLayer(kind, { title, sub = '', body = '', foot = '', size = '', onClose = null, label = '' }) {
	const overlay = el('<div class="overlay"></div>');
	const cls = kind === 'modal' ? `modal ${size ? 'modal--' + size : ''}` : `drawer ${size ? 'drawer--' + size : ''}`;
	const root = el(html`<div class="${cls}" role="dialog" aria-modal="true" aria-label="${label || (typeof title === 'string' ? title : '')}">
		<div class="${kind}__head">
			<div style="min-width:0"><div class="${kind}__title">${title}</div>${sub ? html`<div class="${kind}__sub">${sub}</div>` : ''}</div>
			<button class="icon-btn" type="button" data-close aria-label="Закрыть">${icon('close')}</button>
		</div>
		<div class="${kind}__body">${body}</div>
		${foot ? html`<div class="${kind}__foot">${foot}</div>` : ''}
	</div>`);
	const prevFocus = document.activeElement;
	layers().append(overlay, root);

	const layer = {
		root, overlay, closed: false,
		close(result) {
			if (layer.closed) return;
			layer.closed = true;
			Popover.closeAll();
			overlay.classList.remove('is-open');
			root.classList.remove('is-open');
			Layers.remove(layer);
			const done = () => { overlay.remove(); root.remove(); };
			root.addEventListener('transitionend', done, { once: true });
			setTimeout(done, 450);
			if (prevFocus && prevFocus.focus) prevFocus.focus({ preventScroll: true });
			if (onClose) onClose(result);
		},
		setBody(markup) { root.querySelector(`.${kind}__body`).innerHTML = String(markup); },
		setFoot(markup) {
			let f = root.querySelector(`.${kind}__foot`);
			if (!f) { f = el(`<div class="${kind}__foot"></div>`); root.appendChild(f); }
			f.innerHTML = String(markup);
		},
	};
	overlay.addEventListener('click', () => layer.close());
	root.addEventListener('click', (e) => { if (e.target.closest('[data-close]')) layer.close(); });
	Layers.push(layer);
	requestAnimationFrame(() => {
		overlay.classList.add('is-open');
		root.classList.add('is-open');
		const focusable = root.querySelector(`.${kind}__body input:not([type=hidden]):not([readonly]), .${kind}__body textarea, .${kind}__body .select-btn`);
		if (focusable && !isMobile()) setTimeout(() => focusable.focus({ preventScroll: true }), 60);
		else root.querySelector('[data-close]').focus({ preventScroll: true });
	});
	return layer;
}
const Modal = { open: (o) => openLayer('modal', o) };
const Drawer = { open: (o) => openLayer('drawer', o) };

function confirmDialog({ title, text = '', ok = 'Подтвердить', danger = false }) {
	return new Promise((resolve) => {
		let answered = false;
		const m = Modal.open({
			title, size: 'sm',
			body: text ? html`<p class="muted" style="line-height:1.55">${text}</p>` : '',
			foot: html`<button class="btn" type="button" data-close>Отмена</button>
				<button class="btn ${danger ? 'btn--danger' : 'btn--primary'}" type="button" data-ok>${ok}</button>`,
			onClose: () => { if (!answered) resolve(false); },
		});
		m.root.querySelector('[data-ok]').addEventListener('click', () => { answered = true; resolve(true); m.close(); });
		setTimeout(() => m.root.querySelector('[data-ok]').focus(), 80);
	});
}

document.addEventListener('keydown', (e) => {
	if (e.key !== 'Escape') return;
	if (Popover.current) { Popover.closeAll(); e.preventDefault(); return; }
	const top = Layers.top();
	if (top) { top.close(); e.preventDefault(); }
});

// ─────────────────────────── Всплывающие списки ───────────────────────────
const Popover = {
	current: null,
	open(anchor, content, { width = null, matchWidth = false, sheet = false, onClose = null, cls = '' } = {}) {
		this.closeAll();
		const pop = el(`<div class="popover ${cls} ${sheet && isMobile() ? 'popover--sheet' : ''}" role="dialog"></div>`);
		if (typeof content === 'string' || content.__raw) pop.innerHTML = String(content); else pop.appendChild(content);
		document.body.appendChild(pop);
		const state = { pop, anchor, onClose, matchWidth, width };
		this.current = state;
		anchor.classList.add('is-open');
		anchor.setAttribute('aria-expanded', 'true');
		this.place(state);
		requestAnimationFrame(() => pop.classList.add('is-open'));
		return pop;
	},
	place(state) {
		const { pop, anchor } = state;
		if (pop.classList.contains('popover--sheet')) return;
		const r = anchor.getBoundingClientRect();
		const w = state.matchWidth ? Math.max(r.width, 200) : (state.width || pop.offsetWidth);
		pop.style.width = w + 'px';
		const vw = document.documentElement.clientWidth, vh = window.innerHeight;
		let left = Math.min(r.left, vw - w - 8);
		left = Math.max(8, left);
		const h = pop.offsetHeight;
		const below = vh - r.bottom - 8, above = r.top - 8;
		let top;
		if (h > below && above > below) {
			top = Math.max(8, r.top - h - 6);
			pop.classList.add('is-up');
		} else {
			top = r.bottom + 6;
			pop.classList.remove('is-up');
		}
		pop.style.left = left + 'px';
		pop.style.top = top + 'px';
	},
	closeAll() {
		const s = this.current;
		if (!s) return;
		this.current = null;
		s.anchor.classList.remove('is-open');
		s.anchor.setAttribute('aria-expanded', 'false');
		s.pop.classList.remove('is-open');
		setTimeout(() => s.pop.remove(), 220);
		if (s.onClose) s.onClose();
	},
};
document.addEventListener('mousedown', (e) => {
	const s = Popover.current;
	if (s && !s.pop.contains(e.target) && !s.anchor.contains(e.target)) Popover.closeAll();
}, true);
window.addEventListener('resize', () => { if (Popover.current) Popover.place(Popover.current); });
document.addEventListener('scroll', (e) => {
	const s = Popover.current;
	if (!s || s.pop.contains(e.target)) return;
	Popover.place(s);
}, true);

/** Меню действий (⋯). items: [{ label, icon, danger, onClick } | 'sep'] */
function openMenu(anchor, items) {
	const box = el('<div class="popover__list" role="menu"></div>');
	items.forEach((it) => {
		if (it === 'sep') { box.appendChild(el('<div class="popover__sep"></div>')); return; }
		const b = el(html`<button class="option ${it.danger ? 'option--danger' : ''}" type="button" role="menuitem">${it.icon ? icon(it.icon) : ''}<span>${it.label}</span></button>`);
		b.addEventListener('click', () => { Popover.closeAll(); it.onClick(); });
		box.appendChild(b);
	});
	const pop = Popover.open(anchor, box, { width: 210 });
	const first = pop.querySelector('.option');
	if (first) first.focus();
	menuKeys(pop);
}

function menuKeys(pop, onEnter) {
	pop.addEventListener('keydown', (e) => {
		const opts = $$('.option', pop);
		if (!opts.length) return;
		let i = opts.findIndex((o) => o === document.activeElement || o.classList.contains('is-active'));
		if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
			e.preventDefault();
			i = e.key === 'ArrowDown' ? (i + 1) % opts.length : (i - 1 + opts.length) % opts.length;
			opts.forEach((o) => o.classList.remove('is-active'));
			opts[i].classList.add('is-active');
			opts[i].focus({ preventScroll: true });
			opts[i].scrollIntoView({ block: 'nearest' });
		} else if (e.key === 'Enter' && onEnter && i >= 0) {
			e.preventDefault();
			opts[i].click();
		}
	});
}

// ─────────────────────────── Выпадашка-селект ───────────────────────────
const Select = {
	registry: new Map(),
	seq: 0,
	/** Регистрирует опции и возвращает id для разметки. */
	register(spec) {
		const id = 's' + (++this.seq);
		this.registry.set(id, spec);
		return id;
	},
	init(root) {
		$$('[data-select-id]', root).forEach((btn) => {
			if (btn.__select) return;
			const spec = this.registry.get(btn.dataset.selectId);
			if (!spec) return;
			btn.__select = spec;
			const hidden = btn.parentElement.querySelector('input[type=hidden]');
			const render = () => {
				const opt = spec.options.find((o) => String(o.value) === String(hidden.value));
				const v = btn.querySelector('.select-btn__value');
				v.classList.toggle('is-placeholder', !opt);
				v.innerHTML = opt ? String(html`${opt.prefix ? raw(opt.prefix) : ''}<span style="overflow:hidden;text-overflow:ellipsis">${opt.label}</span>`) : esc(spec.placeholder || 'Выберите');
			};
			btn.__render = render;
			btn.__setOptions = (options) => { spec.options = options; render(); };
			render();
			btn.addEventListener('click', () => {
				if (btn.classList.contains('is-open')) { Popover.closeAll(); return; }
				this.open(btn, spec, hidden, render);
			});
			btn.addEventListener('keydown', (e) => {
				if ((e.key === 'ArrowDown' || e.key === 'Enter' || e.key === ' ') && !btn.classList.contains('is-open')) {
					e.preventDefault();
					this.open(btn, spec, hidden, render);
				}
			});
		});
	},
	open(btn, spec, hidden, render) {
		const wrap = el('<div></div>');
		const withSearch = spec.search ?? spec.options.length > 7;
		if (withSearch) wrap.appendChild(el(html`<div class="popover__search"><input class="input" placeholder="Поиск" autocomplete="off"></div>`));
		const list = el('<div class="popover__list" role="listbox"></div>');
		wrap.appendChild(list);
		const fill = (q = '') => {
			const qq = q.trim().toLowerCase();
			const opts = spec.options.filter((o) => !qq || (o.label + ' ' + (o.sub || '')).toLowerCase().includes(qq));
			list.innerHTML = opts.length ? opts.map((o) => String(html`<button class="option ${String(o.value) === String(hidden.value) ? 'is-selected' : ''}" type="button" role="option" data-v="${o.value}">
				${o.prefix ? raw(o.prefix) : ''}<span class="option__body"><span>${o.label}</span>${o.sub ? html`<span class="option__sub">${o.sub}</span>` : ''}</span>${icon('check', 'option__check')}</button>`)).join('')
				: '<div class="popover__empty">Ничего не найдено</div>';
		};
		fill();
		list.addEventListener('click', (e) => {
			const b = e.target.closest('.option');
			if (!b) return;
			const changed = hidden.value !== b.dataset.v;
			hidden.value = b.dataset.v;
			render();
			Popover.closeAll();
			btn.focus({ preventScroll: true });
			const field = btn.closest('.field');
			if (field) Form.clearField(field);
			if (changed) {
				hidden.dispatchEvent(new Event('change', { bubbles: true }));
				if (spec.onChange) spec.onChange(hidden.value);
			}
		});
		const pop = Popover.open(btn, wrap, { matchWidth: true });
		menuKeys(pop);
		const input = wrap.querySelector('input');
		if (input) {
			input.addEventListener('input', () => { fill(input.value); Popover.place(Popover.current); });
			input.addEventListener('keydown', (e) => {
				if (e.key === 'ArrowDown') { e.preventDefault(); const f = list.querySelector('.option'); if (f) { f.classList.add('is-active'); f.focus(); } }
				if (e.key === 'Enter') { e.preventDefault(); const f = list.querySelector('.option'); if (f) f.click(); }
			});
			if (!isMobile()) setTimeout(() => input.focus(), 30);
		} else {
			const sel = list.querySelector('.is-selected') || list.querySelector('.option');
			if (sel) setTimeout(() => sel.focus({ preventScroll: true }), 30);
		}
		const selected = list.querySelector('.is-selected');
		if (selected) selected.scrollIntoView({ block: 'nearest' });
	},
};

// ─────────────────────────── Календарь ───────────────────────────
function calendarHTML(year, month, { sel = null, from = null, to = null, max = null, nav = 'both' } = {}) {
	const first = new Date(year, month, 1);
	const shift = (first.getDay() + 6) % 7; // неделя с понедельника
	const start = new Date(year, month, 1 - shift);
	const today = todayISO();
	let days = '';
	for (let i = 0; i < 42; i++) {
		const d = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i);
		const iso = toISO(d);
		const c = ['cal__day'];
		if (d.getMonth() !== month) c.push('is-out');
		if (iso === today) c.push('is-today');
		if (sel && iso === sel) c.push('is-sel');
		if (from && to && iso > from && iso < to) c.push('is-in');
		if ((from && iso === from) || (to && iso === to)) c.push('is-edge');
		const dis = max && iso > max ? 'disabled' : '';
		days += `<button type="button" class="${c.join(' ')}" data-day="${iso}" ${dis}>${d.getDate()}</button>`;
	}
	return `<div class="cal" data-y="${year}" data-m="${month}">
		<div class="cal__head">
			${nav === 'both' || nav === 'prev' ? `<button class="icon-btn icon-btn--sm" type="button" data-cal="-1" aria-label="Предыдущий месяц">${icon('chevLeft')}</button>` : '<span style="width:30px"></span>'}
			<div class="cal__title">${MONTHS[month]} ${year}</div>
			${nav === 'both' || nav === 'next' ? `<button class="icon-btn icon-btn--sm" type="button" data-cal="1" aria-label="Следующий месяц">${icon('chevRight')}</button>` : '<span style="width:30px"></span>'}
		</div>
		<div class="cal__grid">${['пн', 'вт', 'ср', 'чт', 'пт', 'сб', 'вс'].map((w) => `<div class="cal__dow">${w}</div>`).join('')}${days}</div>
	</div>`;
}

/** Поле даты: ввод руками с маской ДД.ММ.ГГГГ + свой календарь. */
const DateInput = {
	init(root) {
		$$('input[data-type=date]', root).forEach((input) => {
			if (input.__date) return;
			input.__date = true;
			input.addEventListener('input', () => {
				const digits = input.value.replace(/\D/g, '').slice(0, 8);
				let v = digits.slice(0, 2);
				if (digits.length > 2) v += '.' + digits.slice(2, 4);
				if (digits.length > 4) v += '.' + digits.slice(4, 8);
				input.value = v;
			});
			const btn = input.parentElement.querySelector('[data-cal-open]');
			if (btn) btn.addEventListener('click', () => this.open(input, btn));
		});
	},
	open(input, btn) {
		if (btn.classList.contains('is-open')) { Popover.closeAll(); return; }
		const cur = this.parse(input.value) || todayISO();
		let d = parseISO(cur);
		const box = el('<div></div>');
		const draw = () => {
			box.innerHTML = calendarHTML(d.getFullYear(), d.getMonth(), { sel: this.parse(input.value) })
				+ `<div class="cal__foot"><button class="btn btn--ghost btn--sm" type="button" data-today>Сегодня</button></div>`;
		};
		draw();
		box.addEventListener('click', (e) => {
			const nav = e.target.closest('[data-cal]');
			if (nav) { d = new Date(d.getFullYear(), d.getMonth() + Number(nav.dataset.cal), 1); draw(); return; }
			const day = e.target.closest('[data-day]');
			const today = e.target.closest('[data-today]');
			if (day || today) {
				input.value = Fmt.date(day ? day.dataset.day : todayISO());
				const field = input.closest('.field');
				if (field) Form.clearField(field);
				input.dispatchEvent(new Event('change', { bubbles: true }));
				Popover.closeAll();
			}
		});
		Popover.open(btn, box, { width: 268 });
		Popover.current.anchor = btn;
	},
	parse(v) {
		const m = /^(\d{2})\.(\d{2})\.(\d{4})$/.exec((v || '').trim());
		if (!m) return null;
		const iso = `${m[3]}-${m[2]}-${m[1]}`;
		const d = parseISO(iso);
		return toISO(d) === iso ? iso : null;
	},
};

// ─────────────────────────── Выбор периода ───────────────────────────
const PeriodPicker = {
	label() {
		const p = State.period;
		const preset = PRESETS.find((x) => x.id === p.preset);
		return preset && p.preset !== 'custom' ? preset.label : rangeLabel(p.from, p.to);
	},
	button() {
		return html`<button class="select-btn" type="button" data-period aria-haspopup="dialog" style="width:auto;min-width:200px">
			<span class="select-btn__value">${icon('calendar')}<span>${this.label()}</span></span>${icon('chevDown', 'select-btn__chev')}
		</button>`;
	},
	open(btn) {
		if (btn.classList.contains('is-open')) { Popover.closeAll(); return; }
		let from = State.period.from, to = State.period.to, picking = false, hover = null;
		let view = parseISO(to);
		view = new Date(view.getFullYear(), view.getMonth() - (isMobile() || window.innerWidth < 1280 ? 0 : 1), 1);
		const box = el('<div class="period"></div>');
		const draw = () => {
			const a = new Date(view.getFullYear(), view.getMonth(), 1);
			const b = new Date(view.getFullYear(), view.getMonth() + 1, 1);
			const shownTo = picking && hover ? (hover < from ? from : hover) : to;
			const shownFrom = picking && hover && hover < from ? hover : from;
			box.innerHTML = `
				<div class="period__presets">${PRESETS.map((p) => `<button class="option ${State.period.preset === p.id ? 'is-selected' : ''}" type="button" data-preset="${p.id}"><span>${p.label}</span>${icon('check', 'option__check')}</button>`).join('')}</div>
				<div class="period__cals">
					${calendarHTML(a.getFullYear(), a.getMonth(), { from: shownFrom, to: shownTo, nav: window.innerWidth < 1280 ? 'both' : 'prev' })}
					${calendarHTML(b.getFullYear(), b.getMonth(), { from: shownFrom, to: shownTo, nav: 'next' })}
				</div>
				<div class="period__foot">
					<span class="period__range">${picking ? 'Выберите конец периода' : esc(rangeLabel(from, to))}</span>
					<span style="display:flex;gap:8px"><button class="btn btn--sm" type="button" data-cancel>Отмена</button><button class="btn btn--primary btn--sm" type="button" data-apply ${picking ? 'disabled' : ''}>Применить</button></span>
				</div>`;
		};
		draw();
		box.addEventListener('click', (e) => {
			const pr = e.target.closest('[data-preset]');
			if (pr) {
				const r = presetRange(pr.dataset.preset);
				State.set({ period: { preset: pr.dataset.preset, ...r } });
				Popover.closeAll();
				return;
			}
			const nav = e.target.closest('[data-cal]');
			if (nav) { view = new Date(view.getFullYear(), view.getMonth() + Number(nav.dataset.cal), 1); draw(); return; }
			const day = e.target.closest('[data-day]');
			if (day) {
				const iso = day.dataset.day;
				if (!picking) { from = iso; to = iso; picking = true; }
				else { if (iso < from) { to = from; from = iso; } else { to = iso; } picking = false; }
				hover = null;
				draw();
				return;
			}
			if (e.target.closest('[data-cancel]')) { Popover.closeAll(); return; }
			if (e.target.closest('[data-apply]')) {
				State.set({ period: { preset: 'custom', from, to } });
				Popover.closeAll();
			}
		});
		box.addEventListener('mouseover', (e) => {
			const day = e.target.closest('[data-day]');
			if (picking && day && day.dataset.day !== hover) { hover = day.dataset.day; draw(); }
		});
		Popover.open(btn, box, { sheet: true });
	},
};

// ─────────────────────────── Сегменты ───────────────────────────
function segHTML(name, items, active, cls = '') {
	return html`<div class="seg ${cls}" role="tablist" data-seg="${name}"><span class="seg__thumb"></span>${items.map((it) => html`<button class="seg__btn ${it.value === active ? 'is-active' : ''}" type="button" role="tab" aria-selected="${it.value === active}" data-value="${it.value}">${it.icon ? icon(it.icon) : ''}${it.label}${it.count != null ? html`<span class="count">${it.count}</span>` : ''}</button>`)}</div>`;
}
const Seg = {
	sync(root, animate = false) {
		$$('.seg', root).forEach((seg) => {
			const thumb = seg.querySelector('.seg__thumb');
			const act = seg.querySelector('.seg__btn.is-active');
			if (!thumb || !act) return;
			if (!animate) thumb.style.transition = 'none';
			thumb.style.width = act.offsetWidth + 'px';
			thumb.style.transform = `translateX(${act.offsetLeft}px)`;
			// на телефоне вкладки прокручиваются внутри себя — держим активную в поле зрения
			if (seg.scrollWidth > seg.clientWidth) seg.scrollTo({ left: act.offsetLeft - (seg.clientWidth - act.offsetWidth) / 2, behavior: animate ? 'smooth' : 'auto' });
			if (!animate) { thumb.getBoundingClientRect(); thumb.style.transition = ''; }
		});
	},
	set(seg, value) {
		$$('.seg__btn', seg).forEach((b) => {
			const on = b.dataset.value === value;
			b.classList.toggle('is-active', on);
			b.setAttribute('aria-selected', on);
		});
		this.sync(seg.parentElement, true);
	},
};
window.addEventListener('resize', debounce(() => Seg.sync(document), 80));

// ─────────────────────────── Формы ───────────────────────────
const F = {
	wrap(name, label, control, { hint = '', optional = false, cls = '' } = {}) {
		return html`<div class="field ${cls}" data-field="${name}">
			<label class="field__label" for="f-${name}"><span>${label}</span>${optional ? html`<span class="faint">необязательно</span>` : ''}</label>
			${control}
			${hint ? html`<div class="field__hint">${hint}</div>` : ''}
			<div class="field__error" aria-live="polite"><span></span></div>
		</div>`;
	},
	text(name, label, { value = '', placeholder = '', type = 'text', hint = '', optional = false, cls = '', attrs = '', inputCls = '' } = {}) {
		return this.wrap(name, label, html`<input class="input ${inputCls}" id="f-${name}" name="${name}" type="${type}" value="${value ?? ''}" placeholder="${placeholder}" autocomplete="off" ${raw(attrs)}>`, { hint, optional, cls });
	},
	password(name, label, { hint = '', autocomplete = 'new-password', cls = '' } = {}) {
		return this.wrap(name, label, html`<div class="input-wrap"><input class="input" id="f-${name}" name="${name}" type="password" autocomplete="${autocomplete}"><button class="input-wrap__btn" type="button" data-toggle-password aria-label="Показать пароль">${icon('eye')}</button></div>`, { hint, cls });
	},
	/** Многострочное поле: от 6 до 10 строк, растёт само, дальше — прокрутка внутри. */
	textarea(name, label, { value = '', placeholder = '', optional = true, cls = '' } = {}) {
		return this.wrap(name, label, html`<textarea class="textarea" id="f-${name}" name="${name}" placeholder="${placeholder}" rows="6" data-autosize>${value ?? ''}</textarea>`, { optional, cls });
	},
	money(name, label, { value = null, hint = '', optional = false, cls = '', placeholder = '0' } = {}) {
		return this.wrap(name, label, html`<div class="input-wrap input-wrap--suffix"><input class="input input--num" id="f-${name}" name="${name}" data-type="money" inputmode="decimal" value="${Fmt.moneyInput(value)}" placeholder="${placeholder}" autocomplete="off"><span class="input-wrap__suffix">₽</span></div>`, { hint, optional, cls });
	},
	int(name, label, { value = '', hint = '', cls = '', placeholder = '' } = {}) {
		return this.wrap(name, label, html`<div class="input-wrap input-wrap--suffix input-wrap--wide"><input class="input input--num" id="f-${name}" name="${name}" data-type="int" inputmode="numeric" value="${value ?? ''}" placeholder="${placeholder}" autocomplete="off"><span class="input-wrap__suffix">шт.</span></div>`, { hint, cls });
	},
	date(name, label, { value = '', cls = '', hint = '', optional = false } = {}) {
		return this.wrap(name, label, html`<div class="input-wrap"><input class="input" id="f-${name}" name="${name}" data-type="date" inputmode="numeric" placeholder="ДД.ММ.ГГГГ" value="${value ? Fmt.date(value) : ''}" autocomplete="off"><button class="input-wrap__btn" type="button" data-cal-open aria-label="Открыть календарь">${icon('calendar')}</button></div>`, { cls, hint, optional });
	},
	select(name, label, { options = [], value = '', placeholder = 'Выберите', search = null, optional = false, hint = '', cls = '', onChange = null, small = false } = {}) {
		const id = Select.register({ options, placeholder, search, onChange });
		return this.wrap(name, label, html`<div><button class="select-btn ${small ? 'select-btn--sm' : ''}" id="f-${name}" type="button" data-select-id="${id}" aria-haspopup="listbox"><span class="select-btn__value"></span>${icon('chevDown', 'select-btn__chev')}</button><input type="hidden" name="${name}" value="${value ?? ''}"></div>`, { optional, hint, cls });
	},
	/** селект без подписи — для панелей фильтров */
	bareSelect(name, { options, value = '', placeholder = 'Выберите', onChange = null, width = 200 }) {
		const id = Select.register({ options, placeholder, onChange });
		return html`<div style="width:${width}px;max-width:100%"><button class="select-btn" type="button" data-select-id="${id}" aria-label="${placeholder}"><span class="select-btn__value"></span>${icon('chevDown', 'select-btn__chev')}</button><input type="hidden" name="${name}" value="${value ?? ''}"></div>`;
	},
};

/**
 * Высота многострочного поля по содержимому: между rows и data-max-rows
 * (по умолчанию 6 и 10 строк). Дальше — прокрутка внутри поля, тянуть
 * мышкой не нужно.
 */
const Autosize = {
	init(root) {
		$$('textarea[data-autosize]', root).forEach((t) => {
			if (t.dataset.autosizeOn) return;
			t.dataset.autosizeOn = '1';
			const fit = () => this.fit(t);
			t.addEventListener('input', fit);
			requestAnimationFrame(fit);
		});
	},
	fit(t) {
		const cs = getComputedStyle(t);
		const line = parseFloat(cs.lineHeight) || 20;
		const pad = parseFloat(cs.paddingTop) + parseFloat(cs.paddingBottom) + parseFloat(cs.borderTopWidth) + parseFloat(cs.borderBottomWidth);
		const min = Number(t.getAttribute('rows')) || 6, max = Number(t.dataset.maxRows) || 10;
		t.style.height = 'auto';
		const want = Math.min(Math.max(t.scrollHeight + parseFloat(cs.borderTopWidth) + parseFloat(cs.borderBottomWidth), min * line + pad), max * line + pad);
		t.style.height = want + 'px';
		t.style.overflowY = t.scrollHeight + parseFloat(cs.borderTopWidth) + parseFloat(cs.borderBottomWidth) > want + 1 ? 'auto' : 'hidden';
	},
};

const Form = {
	bind(root) {
		Select.init(root);
		DateInput.init(root);
		Autosize.init(root);
		root.addEventListener('input', (e) => {
			const field = e.target.closest('.field');
			if (field && field.classList.contains('has-error')) this.clearField(field);
		});
		$$('input[data-type=money]', root).forEach((i) => {
			i.addEventListener('blur', () => {
				const k = this.parseMoney(i.value);
				if (k != null) i.value = Fmt.moneyInput(k);
			});
		});
		$$('input[data-type=int]', root).forEach((i) => {
			i.addEventListener('input', () => { const v = i.value.replace(/[^\d]/g, ''); if (v !== i.value) i.value = v; });
		});
	},
	parseMoney(v) {
		const s = String(v || '').replace(/[\s  ₽]/g, '').replace(',', '.');
		if (s === '' || !/^-?\d+(\.\d{1,2})?$/.test(s)) return null;
		return Math.round(parseFloat(s) * 100);
	},
	values(root) {
		const out = {};
		$$('[name]', root).forEach((i) => {
			if (i.type === 'checkbox') { out[i.name] = i.checked; return; }
			let v = i.value;
			if (i.dataset.type === 'date') v = DateInput.parse(v) || v.trim();
			if (i.dataset.type === 'money') v = v.replace(/[\s  ]/g, '');
			out[i.name] = v;
		});
		return out;
	},
	errors(root, fields, { focus = true } = {}) {
		let first = null;
		Object.entries(fields || {}).forEach(([name, msg]) => {
			const f = root.querySelector(`[data-field="${name}"]`);
			if (!f) return;
			f.classList.add('has-error');
			f.querySelector('.field__error span').textContent = msg;
			if (!first) first = f;
		});
		if (first && focus) {
			const c = first.querySelector('input:not([type=hidden]), textarea, .select-btn');
			if (c) c.focus({ preventScroll: false });
		}
		return !!first;
	},
	clearField(field) {
		field.classList.remove('has-error');
	},
	clear(root) { $$('.field.has-error', root).forEach((f) => this.clearField(f)); },
	/** Кнопка в состояние «идёт», запрос, ошибки — в поля или уведомлением. */
	async submit(btn, root, fn) {
		if (btn.classList.contains('is-busy')) return;
		this.clear(root);
		btn.classList.add('is-busy');
		try {
			return await fn();
		} catch (e) {
			const hasFields = e.fields && Object.keys(e.fields).length;
			if (hasFields) this.errors(root, e.fields);
			if (!hasFields || e.message !== 'Проверьте выделенные поля') toastError(e);
			throw e;
		} finally {
			btn.classList.remove('is-busy');
		}
	},
};

// показать/скрыть пароль
document.addEventListener('click', (e) => {
	const b = e.target.closest('[data-toggle-password]');
	if (!b) return;
	const i = b.parentElement.querySelector('input');
	const show = i.type === 'password';
	i.type = show ? 'text' : 'password';
	b.innerHTML = String(icon(show ? 'eyeOff' : 'eye'));
	b.setAttribute('aria-label', show ? 'Скрыть пароль' : 'Показать пароль');
});

// раскрывающиеся блоки
document.addEventListener('click', (e) => {
	const b = e.target.closest('.acc__btn');
	if (!b) return;
	const acc = b.closest('.acc');
	acc.classList.toggle('is-open');
	b.setAttribute('aria-expanded', acc.classList.contains('is-open'));
});
function accHTML(title, content, open = false) {
	return html`<div class="acc ${open ? 'is-open' : ''}"><button class="acc__btn" type="button" aria-expanded="${open}"><span>${title}</span>${icon('chevDown', 'acc__chev')}</button><div class="acc__panel"><div class="acc__inner"><div class="acc__content">${content}</div></div></div></div>`;
}

// ─────────────────────────── Подсказка для графиков ───────────────────────────
const Tooltip = {
	node: null,
	show(markup, x, y) {
		if (!this.node) { this.node = el('<div class="tooltip" role="tooltip"></div>'); document.body.appendChild(this.node); }
		this.node.innerHTML = String(markup);
		const w = this.node.offsetWidth, h = this.node.offsetHeight;
		const vw = document.documentElement.clientWidth;
		let left = x + 14, top = y - h - 10;
		if (left + w > vw - 8) left = x - w - 14;
		if (top < 8) top = y + 16;
		this.node.style.left = Math.max(8, left) + 'px';
		this.node.style.top = top + 'px';
		this.node.classList.add('is-open');
	},
	hide() { if (this.node) this.node.classList.remove('is-open'); },
};
