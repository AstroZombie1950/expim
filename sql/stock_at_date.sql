-- ═══════════════════════════════════════════════════════════════════════
--  Остатки по партиям на дату
-- ═══════════════════════════════════════════════════════════════════════
--  Остаток партии на дату D = её количество минус всё, что из неё
--  списали продажи, проведённые не позже D.
--
--  Почему так можно: FIFO причинно — списание продажи зависит только от
--  операций до неё. Поэтому списания, посчитанные по всей истории, верны
--  и для любого среза: продажи после D просто отбрасываются фильтром.
--
--  Параметр :d — дата среза, YYYY-MM-DD. Деньги — в копейках.
-- ═══════════════════════════════════════════════════════════════════════
SELECT
	l.lot_type,
	l.lot_id,
	l.product_id,
	p.name AS product_name,
	p.sku  AS product_sku,
	l.lot_date,
	l.qty  AS lot_qty,
	l.unit_cost,
	l.qty - COALESCE((
		SELECT SUM(a.qty)
		FROM fifo_allocations a
		JOIN sales s ON s.id = a.sale_id
		WHERE a.lot_type = l.lot_type
		  AND a.lot_id   = l.lot_id
		  AND s.sale_date <= :d
	), 0) AS qty_left
FROM v_lots l
JOIN products p ON p.id = l.product_id
WHERE l.lot_date <= :d
ORDER BY p.name, l.lot_date, l.lot_id;
