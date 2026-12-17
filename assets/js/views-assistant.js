/* ═══════════════════════════════════════════════════════════════════
   ИИ-ассистент: чат с OpenAI, который читает базу SQL-запросами.
   ═══════════════════════════════════════════════════════════════════ */
'use strict';

const SUGGESTIONS = [
	'Какой товар приносит больше всего прибыли и почему?',
	'Сравни Ozon и Wildberries по марже и расходам',
	'Сколько денег в остатках и в каких партиях?',
	'Где у нас самые высокие расходы и что с ними делать?',
];

App.views.assistant = {
	title: 'Ассистент',
	render(page) {
		page.innerHTML = String(html`<section class="card" id="chat-card">${tableSkeleton(3)}</section>`);
		const card = page.querySelector('#chat-card');
		let state = null;
		let busy = false;

		const load = async () => {
			try {
				state = await api('assistant');
				draw();
			} catch (e) { toastError(e); }
		};

		const draw = () => {
			if (!state.ready) { card.innerHTML = String(connectHTML()); bindConnect(); return; }
			const tools = document.getElementById('topbar-tools');
			tools.innerHTML = String(html`${state.models.length ? F.bareSelect('model', { options: state.models.map((m) => ({ value: m, label: m })), value: state.model, placeholder: 'Модель', width: 200, onChange: changeModel }) : ''}
				<button class="btn btn--ghost btn--sm" type="button" data-clear ${state.messages.length ? '' : 'disabled'}>${icon('trash')}<span class="hide-m">Очистить</span></button>`);
			Select.init(tools);
			tools.querySelector('[data-clear]').addEventListener('click', clearChat);
			card.innerHTML = String(html`<div class="chat">
				<div class="chat__scroll" id="chat-scroll">${state.messages.length ? state.messages.map(msgHTML) : emptyChat()}</div>
				<form class="chat__composer" id="composer" novalidate>
					<textarea class="textarea" name="question" rows="1" placeholder="Спросите о продажах, прибыли, остатках…" maxlength="2000" aria-label="Вопрос ассистенту"></textarea>
					<button class="btn btn--primary" type="submit" aria-label="Отправить">${icon('send')}</button>
					<div class="chat__status"><span>Ассистент видит базу только на чтение. Пароли и ключи ему недоступны</span><span id="chat-hint" class="hide-m">Enter — отправить, Shift+Enter — новая строка</span></div>
				</form>
			</div>`);
			bindChat();
			scrollDown(false);
		};

		const scrollDown = (smooth = true) => {
			const s = card.querySelector('#chat-scroll');
			if (s) s.scrollTo({ top: s.scrollHeight, behavior: smooth ? 'smooth' : 'auto' });
		};

		const bindChat = () => {
			const form = card.querySelector('#composer');
			const ta = form.question;
			const grow = () => { ta.style.height = 'auto'; ta.style.height = Math.min(160, ta.scrollHeight + 2) + 'px'; };
			ta.addEventListener('input', grow);
			ta.addEventListener('keydown', (e) => {
				if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(); }
			});
			form.addEventListener('submit', (e) => { e.preventDefault(); send(); });
			card.querySelector('#chat-scroll').addEventListener('click', (e) => {
				const sg = e.target.closest('[data-suggest]');
				if (sg) { ta.value = sg.dataset.suggest; send(); }
			});
			if (!isMobile()) ta.focus();
		};

		const send = async () => {
			if (busy) return;
			const form = card.querySelector('#composer');
			const ta = form.question;
			const q = ta.value.trim();
			if (!q) { ta.focus(); return; }
			busy = true;
			const scroll = card.querySelector('#chat-scroll');
			if (!state.messages.length) scroll.innerHTML = '';
			scroll.insertAdjacentHTML('beforeend', String(msgHTML({ role: 'user', content: q })));
			const typing = el(html`<div class="msg msg--bot"><div class="msg__bubble" style="padding:0"><span class="typing"><i></i><i></i><i></i></span></div><div class="msg__meta">Смотрю в базу…</div></div>`);
			scroll.appendChild(typing);
			ta.value = ''; ta.style.height = '';
			form.querySelector('button[type=submit]').classList.add('is-busy');
			scrollDown();
			const t0 = Date.now();
			const tick = setInterval(() => {
				const s = Math.round((Date.now() - t0) / 1000);
				typing.querySelector('.msg__meta').textContent = s < 8 ? 'Смотрю в базу…' : s < 25 ? `Думаю и считаю… ${s} с` : `Сложный вопрос, ещё немного… ${s} с`;
			}, 1000);
			try {
				const res = await api('assistant.ask', { body: { question: q } });
				state.messages.push({ role: 'user', content: q }, { role: 'assistant', content: res.content, meta: res.meta });
				typing.replaceWith(el(String(msgHTML({ role: 'assistant', content: res.content, meta: res.meta }))));
				const clr = document.querySelector('[data-clear]');
				if (clr) clr.disabled = false;
			} catch (e) {
				typing.replaceWith(el(html`<div class="msg msg--bot"><div class="notice notice--bad">${icon('alert')}<div>${e.message}</div></div></div>`));
				ta.value = q;
			} finally {
				clearInterval(tick);
				busy = false;
				form.querySelector('button[type=submit]').classList.remove('is-busy');
				scrollDown();
				if (!isMobile()) ta.focus();
			}
		};

		const changeModel = async (model) => {
			try {
				await api('assistant.model', { body: { model } });
				state.model = model;
				toast({ title: 'Модель выбрана', text: model });
			} catch (e) { toastError(e); }
		};

		const clearChat = async () => {
			const ok = await confirmDialog({ title: 'Очистить историю чата?', text: 'Ассистент забудет контекст разговора.', ok: 'Очистить', danger: true });
			if (!ok) return;
			try {
				await api('assistant.clear', { body: {} });
				state.messages = [];
				draw();
			} catch (e) { toastError(e); }
		};

		const bindConnect = () => {
			const form = card.querySelector('form');
			Form.bind(form);
			const btn = form.querySelector('[type=submit]');
			form.addEventListener('submit', async (e) => {
				e.preventDefault();
				const v = Form.values(form);
				if (!v.secret.trim()) { Form.errors(form, { secret: 'Вставьте ключ' }); return; }
				try {
					const r = await Form.submit(btn, form, () => api('connections.save', { body: { provider: 'openai', secret: v.secret } }));
					toast({ type: r.status === 'valid' ? 'success' : 'warning', title: r.message, text: (r.notes || [])[0] || '' });
					App.cache.clear();
					load();
				} catch (err) { /* показано */ }
			});
		};

		App.views.assistant.refresh = load;
		load();
		return () => { App.views.assistant.refresh = null; };
	},
};

function emptyChat() {
	return html`<div class="chat__empty">
		<div class="chat__empty-icon">${icon('sparkle')}</div>
		<div><div style="font-size:18px;font-weight:650">Спросите о своих данных</div>
		<div class="muted" style="margin-top:4px;max-width:520px">Ассистент сам напишет SQL-запрос к базе, посчитает и объяснит. Под каждым ответом видно, какие запросы он выполнил</div></div>
		<div class="chat__suggest">${SUGGESTIONS.map((s) => html`<button class="suggest" type="button" data-suggest="${s}">${s}</button>`)}</div>
	</div>`;
}

function connectHTML() {
	return html`<div class="card__body" style="padding:32px 24px">
		<div style="display:grid;gap:20px;max-width:560px;margin:0 auto">
			<div class="chat__empty-icon" style="justify-self:start">${icon('sparkle')}</div>
			<div><div style="font-size:18px;font-weight:650">Подключите OpenAI</div>
			<p class="muted" style="margin-top:6px;line-height:1.55">Ассистент — модель OpenAI с доступом к базе только на чтение: сама пишет SQL-запросы, считает и отвечает по-русски. Нужен ваш API-ключ — он хранится зашифрованным и виден только в вашей копии демо.</p></div>
			<form class="form" novalidate>
				${F.password('secret', 'API-ключ OpenAI', { hint: 'platform.openai.com → API keys. Проверим ключ запросом к OpenAI и покажем доступные модели', autocomplete: 'off' })}
				<button class="btn btn--primary" type="submit" style="justify-self:center">${icon('key')}<span>Проверить и подключить</span></button>
			</form>
			<div class="notice">${icon('shield')}<div>Защита данных: отдельное соединение с базой в режиме «только чтение», разрешён один запрос SELECT, таблицы с паролями и ключами закрыты. Подробнее — в справке (кнопка «?» вверху).</div></div>
		</div>
	</div>`;
}

/** Ответ модели — простая разметка: абзацы, списки, **жирный**, таблицы. Всё экранируется. */
function renderMarkdown(text) {
	const lines = String(text || '').replace(/\r/g, '').split('\n');
	let out = '', list = null, table = [];
	const inline = (s) => esc(s)
		.replace(/\*\*(.+?)\*\*/g, '<b>$1</b>')
		.replace(/`([^`]+)`/g, '<code>$1</code>');
	const flushList = () => { if (list) { out += `</${list}>`; list = null; } };
	const flushTable = () => {
		if (!table.length) return;
		const rows = table.filter((r) => !/^\|?[\s:|-]+\|?$/.test(r));
		const cells = (r) => r.replace(/^\||\|$/g, '').split('|').map((c) => inline(c.trim()));
		out += '<table>' + rows.map((r, i) => `<tr>${cells(r).map((c) => (i === 0 ? `<th>${c}</th>` : `<td>${c}</td>`)).join('')}</tr>`).join('') + '</table>';
		table = [];
	};
	for (const ln of lines) {
		const l = ln.trim();
		if (l.startsWith('|')) { flushList(); table.push(l); continue; }
		flushTable();
		let m;
		if ((m = /^[-*•]\s+(.*)$/.exec(l))) { if (list !== 'ul') { flushList(); out += '<ul>'; list = 'ul'; } out += `<li>${inline(m[1])}</li>`; continue; }
		if ((m = /^\d+[.)]\s+(.*)$/.exec(l))) { if (list !== 'ol') { flushList(); out += '<ol>'; list = 'ol'; } out += `<li>${inline(m[1])}</li>`; continue; }
		flushList();
		if (!l) continue;
		if ((m = /^#{1,4}\s+(.*)$/.exec(l))) { out += `<p><b>${inline(m[1])}</b></p>`; continue; }
		out += `<p>${inline(l)}</p>`;
	}
	flushList(); flushTable();
	return out;
}

function msgHTML(m) {
	if (m.role === 'user') return html`<div class="msg msg--user"><div class="msg__bubble">${m.content}</div></div>`;
	const meta = m.meta || {};
	const steps = meta.steps || [];
	const u = meta.usage || {};
	const stepsHTML = steps.length ? html`<div class="msg__steps">${accHTML(html`${icon('database')} Запросы к базе: ${steps.length}`, html`${steps.map((s) => html`<div class="step">
		<div class="step__purpose"><span>${s.purpose || 'Запрос'}</span><span class="faint nowrap">${s.error ? html`<span style="color:var(--bad)">ошибка</span>` : `${s.rows} ${Fmt.plural(s.rows, 'строка', 'строки', 'строк')}`}</span></div>
		<div class="step__sql">${s.sql}</div>
		${s.error ? html`<div style="color:var(--bad);font-size:12px">${s.error}</div>` : ''}
	</div>`)}`)}</div>` : '';
	return html`<div class="msg msg--bot">
		<div class="msg__bubble">${raw(renderMarkdown(m.content))}</div>
		${stepsHTML}
		${meta.model ? html`<div class="msg__meta"><span>${meta.model}</span>${u.calls ? html`<span>${u.calls} ${Fmt.plural(u.calls, 'обращение', 'обращения', 'обращений')} к модели</span>` : ''}${u.prompt ? html`<span>${Fmt.int(u.prompt + u.completion)} токенов</span>` : ''}${meta.seconds ? html`<span>${String(meta.seconds).replace('.', ',')} с</span>` : ''}</div>` : ''}
	</div>`;
}
