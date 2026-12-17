-- ═══════════════════════════════════════════════════════════════════════
--  Отчёт о прибыли по товарам и площадкам за период
-- ═══════════════════════════════════════════════════════════════════════
--  Используется сводкой (app/Reports.php → pnl()). Одна строка — пара
--  «товар × площадка»; итоги по товару, площадке и компании складываются
--  из этих строк, поэтому таблицы на экране не могут разойтись между собой.
--
--  Параметры:
--    :from, :to — границы периода включительно, YYYY-MM-DD
--    :mp        — код площадки (ozon, wb) или NULL = все площадки
--
--  Источник — представление v_pnl_lines (sql/schema.sql): выручка,
--  возвраты, себестоимость по FIFO и расходы, каждая строка со ссылкой
--  на породившую её операцию. Деньги — в копейках.
-- ═══════════════════════════════════════════════════════════════════════
WITH lines AS (
	SELECT *
	FROM v_pnl_lines
	WHERE op_date BETWEEN :from AND :to
	  AND (:mp IS NULL OR marketplace = :mp)
)
SELECT
	l.product_id,
	COALESCE(p.name, 'Без привязки к товару')                                         AS product_name,
	p.sku                                                                              AS product_sku,
	l.marketplace,
	-- штуки: продано минус возвращено
	SUM(CASE WHEN l.kind = 'revenue' AND l.subtype = 'sale'   THEN l.qty  ELSE 0 END)  AS qty_sold,
	SUM(CASE WHEN l.kind = 'revenue' AND l.subtype = 'return' THEN -l.qty ELSE 0 END)  AS qty_returned,
	-- деньги
	SUM(CASE WHEN l.kind = 'revenue' THEN l.amount ELSE 0 END)                         AS revenue,
	SUM(CASE WHEN l.kind = 'cogs'    THEN l.amount ELSE 0 END)                         AS cogs,
	SUM(CASE WHEN l.kind = 'expense' AND l.subtype = 'commission'  THEN l.amount ELSE 0 END) AS commission,
	SUM(CASE WHEN l.kind = 'expense' AND l.subtype = 'logistics'   THEN l.amount ELSE 0 END) AS logistics,
	SUM(CASE WHEN l.kind = 'expense' AND l.subtype = 'advertising' THEN l.amount ELSE 0 END) AS advertising,
	SUM(CASE WHEN l.kind = 'expense' AND l.subtype NOT IN ('commission', 'logistics', 'advertising')
	         THEN l.amount ELSE 0 END)                                                 AS other_expenses,
	SUM(CASE WHEN l.kind = 'expense' THEN l.amount ELSE 0 END)                         AS expenses,
	-- прибыль = выручка − себестоимость − расходы
	SUM(CASE WHEN l.kind = 'revenue' THEN l.amount ELSE -l.amount END)                 AS profit,
	-- продажи, у которых не хватило остатка: себестоимость по ним неизвестна
	SUM(CASE WHEN l.kind = 'cogs' AND l.subtype = 'none' THEN l.qty ELSE 0 END)       AS qty_uncovered
FROM lines l
LEFT JOIN products p ON p.id = l.product_id
GROUP BY l.product_id, l.marketplace
ORDER BY profit DESC, product_name;
