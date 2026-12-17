-- ═══════════════════════════════════════════════════════════════════════
--  EXPIM · модуль управленческой аналитики — схема базы данных
-- ═══════════════════════════════════════════════════════════════════════
--
--  Прототип работает на SQLite, схема написана так, чтобы без переделки
--  переехать на PostgreSQL: стандартные типы, внешние ключи, CHECK,
--  представления. Отличия для PostgreSQL перечислены в docs/ARCHITECTURE.md.
--
--  Деньги — в копейках, целыми числами (INTEGER). Дробные рубли в REAL
--  накапливают ошибку округления, а финансовый отчёт обязан сходиться
--  до копейки.
--  Даты операций — TEXT в ISO 8601 (YYYY-MM-DD): так их корректно
--  сравнивает и сортирует SQLite, в PostgreSQL это тип DATE.
--
--  Три слоя:
--    1. Справочники — товары, площадки, карточки товара на площадках.
--    2. Первичные операции — поступления, продажи, возвраты, расходы.
--       Их вводит человек или привозит интеграция.
--    3. Производные данные — списания FIFO. Их никто не редактирует руками:
--       они пересчитываются из первичных операций, поэтому правка
--       задним числом не ломает отчёт, а просто запускает пересчёт.
--  Плюс служебный контур интеграций: сырые ответы API, журнал загрузок,
--  ключи доступа, и контур пользователей.
-- ═══════════════════════════════════════════════════════════════════════

PRAGMA foreign_keys = ON;

-- ───────────────────────── 1. Справочники ─────────────────────────

CREATE TABLE marketplaces (
	code        TEXT PRIMARY KEY,                 -- ozon, wb
	name        TEXT NOT NULL,
	sort        INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE products (
	id          INTEGER PRIMARY KEY,
	sku         TEXT    NOT NULL UNIQUE,          -- внутренний артикул компании
	name        TEXT    NOT NULL,
	archived    INTEGER NOT NULL DEFAULT 0 CHECK (archived IN (0, 1)),
	created_at  TEXT    NOT NULL DEFAULT (datetime('now')),
	updated_at  TEXT    NOT NULL DEFAULT (datetime('now'))
);

-- Карточка товара на площадке. У одного товара на Ozon и WB разные
-- идентификаторы (Ozon — SKU, WB — nmID), а иногда и несколько карточек
-- на одной площадке. Связь «внешний ID → наш товар» — единственное место,
-- где интеграция узнаёт, о каком товаре речь.
CREATE TABLE product_listings (
	id           INTEGER PRIMARY KEY,
	product_id   INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
	marketplace  TEXT    NOT NULL REFERENCES marketplaces(code),
	external_id  TEXT    NOT NULL,                -- Ozon SKU / WB nmID
	offer_id     TEXT,                            -- артикул продавца в кабинете площадки
	UNIQUE (marketplace, external_id)
);
CREATE INDEX ix_listings_product ON product_listings(product_id);

CREATE TABLE expense_types (
	code        TEXT PRIMARY KEY,                 -- commission, logistics, advertising, storage, other
	name        TEXT NOT NULL,
	sort        INTEGER NOT NULL DEFAULT 0
);

-- ───────────────────── 2. Первичные операции ─────────────────────
-- source: manual — введено руками, ozon / wb — привезла интеграция.
-- external_id — идентификатор операции на стороне источника; по нему
-- повторная загрузка находит уже существующую строку и не создаёт дубль.

-- Закупка: заказ у поставщика и поступление товара на склад.
-- order_date — когда заказали, doc_date — когда товар поступил.
-- Пока doc_date пуст, закупка «в пути»: партии FIFO ещё нет, продать
-- этот товар нельзя, в остатках он показан отдельной строкой.
-- После поступления закупка = партия FIFO по своей цене.
CREATE TABLE purchases (
	id           INTEGER PRIMARY KEY,
	order_date   TEXT    NOT NULL,
	doc_date     TEXT,                              -- дата поступления; NULL — в пути
	product_id   INTEGER NOT NULL REFERENCES products(id),
	qty          INTEGER NOT NULL CHECK (qty > 0),
	unit_cost    INTEGER NOT NULL CHECK (unit_cost >= 0),   -- копейки за штуку
	supplier     TEXT,
	comment      TEXT,
	source       TEXT    NOT NULL DEFAULT 'manual',
	external_id  TEXT,
	created_at   TEXT    NOT NULL DEFAULT (datetime('now')),
	updated_at   TEXT    NOT NULL DEFAULT (datetime('now')),
	CHECK (doc_date IS NULL OR doc_date >= order_date)
);
CREATE INDEX ix_purchases_product_date ON purchases(product_id, doc_date);

CREATE TABLE sales (
	id           INTEGER PRIMARY KEY,
	sale_date    TEXT    NOT NULL,
	marketplace  TEXT    NOT NULL REFERENCES marketplaces(code),
	product_id   INTEGER NOT NULL REFERENCES products(id),
	qty          INTEGER NOT NULL CHECK (qty > 0),
	unit_price   INTEGER NOT NULL CHECK (unit_price >= 0),  -- копейки за штуку
	comment      TEXT,
	source       TEXT    NOT NULL DEFAULT 'manual',
	external_id  TEXT,                                      -- номер отправления Ozon / srid WB
	raw_id       INTEGER REFERENCES raw_operations(id) ON DELETE SET NULL,
	created_at   TEXT    NOT NULL DEFAULT (datetime('now')),
	updated_at   TEXT    NOT NULL DEFAULT (datetime('now')),
	UNIQUE (marketplace, external_id)
);
CREATE INDEX ix_sales_date ON sales(sale_date);
CREATE INDEX ix_sales_product_date ON sales(product_id, sale_date);

-- Возврат всегда ссылается на продажу: площадка, товар и цена берутся
-- из неё, а не вводятся заново — так возврат не может разойтись с продажей.
CREATE TABLE returns (
	id           INTEGER PRIMARY KEY,
	return_date  TEXT    NOT NULL,
	sale_id      INTEGER NOT NULL REFERENCES sales(id) ON DELETE CASCADE,
	qty          INTEGER NOT NULL CHECK (qty > 0),
	comment      TEXT,
	source       TEXT    NOT NULL DEFAULT 'manual',
	external_id  TEXT,
	created_at   TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX ix_returns_sale ON returns(sale_id);
CREATE INDEX ix_returns_date ON returns(return_date);

-- Расход привязан настолько точно, насколько позволяет источник:
-- к продаже (комиссия за конкретное отправление), к товару (реклама по SKU)
-- или только к площадке (хранение по складу). NULL = «не распределено».
-- amount > 0 — расход, < 0 — сторно или компенсация от площадки.
CREATE TABLE expenses (
	id           INTEGER PRIMARY KEY,
	exp_date     TEXT    NOT NULL,
	marketplace  TEXT    REFERENCES marketplaces(code),
	product_id   INTEGER REFERENCES products(id),
	sale_id      INTEGER REFERENCES sales(id) ON DELETE SET NULL,
	type         TEXT    NOT NULL REFERENCES expense_types(code),
	amount       INTEGER NOT NULL CHECK (amount <> 0),       -- копейки
	comment      TEXT,
	source       TEXT    NOT NULL DEFAULT 'manual',
	external_id  TEXT,
	raw_id       INTEGER REFERENCES raw_operations(id) ON DELETE SET NULL,
	created_at   TEXT    NOT NULL DEFAULT (datetime('now')),
	updated_at   TEXT    NOT NULL DEFAULT (datetime('now')),
	UNIQUE (marketplace, external_id)
);
CREATE INDEX ix_expenses_date ON expenses(exp_date);
CREATE INDEX ix_expenses_sale ON expenses(sale_id);

-- ─────────────────── 3. Производные данные (FIFO) ───────────────────
-- Пересчитываются движком (app/Fifo.php) по товару целиком при любом
-- изменении его поступлений, продаж или возвратов.

-- Возвращённый товар снова встаёт на остаток — по той себестоимости,
-- по которой ушёл. Если продажа списала две партии (800 и 1 000 ₽),
-- возврат одной штуки снимает последнюю списанную, поэтому слоёв
-- у возврата может быть несколько.
CREATE TABLE return_layers (
	id           INTEGER PRIMARY KEY,
	return_id    INTEGER NOT NULL REFERENCES returns(id) ON DELETE CASCADE,
	qty          INTEGER NOT NULL CHECK (qty > 0),
	unit_cost    INTEGER NOT NULL,
	purchase_id  INTEGER REFERENCES purchases(id) ON DELETE SET NULL  -- исходная партия, для расшифровки
);
CREATE INDEX ix_return_layers_return ON return_layers(return_id);

-- Списание: какая продажа, сколько штук и из какой партии забрала.
-- lot_type = purchase → lot_id указывает на purchases.id,
-- lot_type = return   → на return_layers.id,
-- lot_type = none     → остатка не хватило: себестоимость неизвестна,
--                       продажа помечается как непокрытая.
CREATE TABLE fifo_allocations (
	id           INTEGER PRIMARY KEY,
	sale_id      INTEGER NOT NULL REFERENCES sales(id) ON DELETE CASCADE,
	lot_type     TEXT    NOT NULL CHECK (lot_type IN ('purchase', 'return', 'none')),
	lot_id       INTEGER,
	qty          INTEGER NOT NULL CHECK (qty > 0),
	unit_cost    INTEGER NOT NULL
);
CREATE INDEX ix_alloc_sale ON fifo_allocations(sale_id);
CREATE INDEX ix_alloc_lot ON fifo_allocations(lot_type, lot_id);

-- ──────────────────────── Контур интеграций ────────────────────────

-- Сырые операции площадок как пришли из API. Ключ (marketplace, kind,
-- external_id) и хэш содержимого дают идемпотентность: тот же ответ
-- второй раз ничего не меняет, изменённый — обновляет свои строки.
CREATE TABLE raw_operations (
	id            INTEGER PRIMARY KEY,
	marketplace   TEXT    NOT NULL REFERENCES marketplaces(code),
	kind          TEXT    NOT NULL,              -- transaction, realization, ad_spend
	external_id   TEXT    NOT NULL,
	op_date       TEXT,
	payload       TEXT    NOT NULL,              -- JSON как пришёл
	payload_hash  TEXT    NOT NULL,
	status        TEXT    NOT NULL DEFAULT 'ok' CHECK (status IN ('ok', 'unmapped', 'error')),
	status_note   TEXT,
	first_seen_at TEXT    NOT NULL DEFAULT (datetime('now')),
	changed_at    TEXT    NOT NULL DEFAULT (datetime('now')),
	sync_run_id   INTEGER REFERENCES sync_runs(id) ON DELETE SET NULL,
	UNIQUE (marketplace, kind, external_id)
);

-- Журнал загрузок: что спрашивали, сколько пришло, что поменялось,
-- сошлись ли итоги с контрольными суммами площадки.
CREATE TABLE sync_runs (
	id             INTEGER PRIMARY KEY,
	marketplace    TEXT    NOT NULL REFERENCES marketplaces(code),
	started_at     TEXT    NOT NULL DEFAULT (datetime('now')),
	finished_at    TEXT,
	period_from    TEXT,
	period_to      TEXT,
	status         TEXT    NOT NULL DEFAULT 'running' CHECK (status IN ('running', 'ok', 'warning', 'error')),
	rows_received  INTEGER NOT NULL DEFAULT 0,
	rows_new       INTEGER NOT NULL DEFAULT 0,
	rows_changed   INTEGER NOT NULL DEFAULT 0,
	rows_same      INTEGER NOT NULL DEFAULT 0,
	rows_unmapped  INTEGER NOT NULL DEFAULT 0,
	recalc_from    TEXT,                          -- с какой даты пришлось пересчитать FIFO
	reconcile      TEXT,                          -- JSON: контрольные суммы площадки и наши
	message        TEXT
);

-- Ключи доступа к API. Секрет хранится зашифрованным (libsodium),
-- в интерфейс уходит только маска.
CREATE TABLE api_credentials (
	provider      TEXT PRIMARY KEY,               -- ozon_seller, ozon_performance, wb
	client_id     TEXT,
	secret_enc    TEXT,
	secret_mask   TEXT,
	status        TEXT NOT NULL DEFAULT 'empty' CHECK (status IN ('empty', 'valid', 'warning', 'invalid')),
	details       TEXT,                           -- JSON: права, срок действия, замечания проверки
	checked_at    TEXT,
	updated_at    TEXT NOT NULL DEFAULT (datetime('now'))
);

-- ─────────────────────── Пользователи и настройки ───────────────────────

CREATE TABLE users (
	id                  INTEGER PRIMARY KEY,
	login               TEXT    NOT NULL UNIQUE,
	password_hash       TEXT    NOT NULL,
	name                TEXT    NOT NULL,
	email               TEXT,
	position            TEXT,
	avatar_color        TEXT    NOT NULL DEFAULT 'indigo',
	theme               TEXT    NOT NULL DEFAULT 'light' CHECK (theme IN ('light', 'dark', 'system')),
	default_period      TEXT    NOT NULL DEFAULT 'all',
	session_version     INTEGER NOT NULL DEFAULT 1,     -- +1 = выйти на всех устройствах
	password_changed_at TEXT,
	last_login_at       TEXT,
	created_at          TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE login_attempts (
	id          INTEGER PRIMARY KEY,
	login       TEXT NOT NULL,
	ip          TEXT,
	at          TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE settings (
	key         TEXT PRIMARY KEY,
	value       TEXT
);

-- Журнал действий: кто, что и когда поменял. В финансовой системе
-- вопрос «откуда взялась эта цифра» часто упирается в «кто её внёс».
CREATE TABLE audit_log (
	id          INTEGER PRIMARY KEY,
	at          TEXT    NOT NULL DEFAULT (datetime('now')),
	user_id     INTEGER REFERENCES users(id) ON DELETE SET NULL,
	action      TEXT    NOT NULL,
	entity      TEXT,
	entity_id   INTEGER,
	details     TEXT
);
CREATE INDEX ix_audit_at ON audit_log(at);

-- История чата с ИИ-ассистентом. meta — JSON: какие SQL-запросы он выполнил,
-- модель, расход токенов. Запросы показываются под ответом: видно,
-- из каких данных взялась каждая цифра.
CREATE TABLE assistant_messages (
	id          INTEGER PRIMARY KEY,
	role        TEXT    NOT NULL CHECK (role IN ('user', 'assistant')),
	content     TEXT    NOT NULL,
	meta        TEXT,
	created_at  TEXT    NOT NULL DEFAULT (datetime('now'))
);

-- ───────────────────────── Представления ─────────────────────────

-- Финансовый журнал: каждая строка — одно слагаемое управленческого
-- отчёта (выручка, себестоимость, расход) со ссылкой на операцию,
-- которая его породила. Любая цифра отчёта = SUM(amount) по этому
-- представлению с фильтрами, поэтому её всегда можно расшифровать
-- до конкретных продаж, партий и расходов.
CREATE VIEW v_pnl_lines AS
	-- выручка от продаж
	SELECT s.sale_date AS op_date, s.product_id, s.marketplace,
	       'revenue' AS kind, 'sale' AS subtype, 'sale' AS ref_type, s.id AS ref_id,
	       s.qty AS qty, s.qty * s.unit_price AS amount
	FROM sales s
	UNION ALL
	-- возвраты уменьшают выручку в дату возврата
	SELECT r.return_date, s.product_id, s.marketplace,
	       'revenue', 'return', 'return', r.id,
	       -r.qty, -(r.qty * s.unit_price)
	FROM returns r JOIN sales s ON s.id = r.sale_id
	UNION ALL
	-- себестоимость проданного по FIFO
	SELECT s.sale_date, s.product_id, s.marketplace,
	       'cogs', a.lot_type, 'sale', s.id,
	       a.qty, a.qty * a.unit_cost
	FROM fifo_allocations a JOIN sales s ON s.id = a.sale_id
	UNION ALL
	-- возврат возвращает себестоимость на склад
	SELECT r.return_date, s.product_id, s.marketplace,
	       'cogs', 'return', 'return', r.id,
	       -l.qty, -(l.qty * l.unit_cost)
	FROM return_layers l
	JOIN returns r ON r.id = l.return_id
	JOIN sales s   ON s.id = r.sale_id
	UNION ALL
	-- расходы площадок
	SELECT e.exp_date, e.product_id, e.marketplace,
	       'expense', e.type, 'expense', e.id,
	       NULL, e.amount
	FROM expenses e;

-- Партии товара: поступившие закупки и возвраты, вставшие обратно на остаток.
-- Закупки в пути (doc_date IS NULL) партией ещё не являются.
CREATE VIEW v_lots AS
	SELECT 'purchase' AS lot_type, p.id AS lot_id, p.product_id,
	       p.doc_date AS lot_date, p.qty, p.unit_cost
	FROM purchases p
	WHERE p.doc_date IS NOT NULL
	UNION ALL
	SELECT 'return', l.id, s.product_id,
	       r.return_date, l.qty, l.unit_cost
	FROM return_layers l
	JOIN returns r ON r.id = l.return_id
	JOIN sales s   ON s.id = r.sale_id;

-- ───────────────────────── Справочные данные ─────────────────────────

INSERT INTO marketplaces (code, name, sort) VALUES
	('ozon', 'Ozon', 1),
	('wb',   'Wildberries', 2);

INSERT INTO expense_types (code, name, sort) VALUES
	('commission',  'Комиссия',  1),
	('logistics',   'Логистика', 2),
	('advertising', 'Реклама',   3),
	('storage',     'Хранение',  4),
	('other',       'Прочее',    5);
