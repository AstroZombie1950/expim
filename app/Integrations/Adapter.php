<?php
declare(strict_types=1);

namespace Expim\Integrations;

/**
 * Адаптер площадки переводит её форматы на общий язык системы.
 *
 * 1. fetch()   — забрать сырые операции за период, как есть, с внешним ID.
 * 2. records() — разложить одну сырую операцию на записи модели:
 *      sale    — продажа: external_id, date, listing (ID товара на площадке), qty, unit_price
 *      return  — возврат: external_id, date, sale_ref (external_id продажи), qty
 *      expense — расход:  external_id, date, listing|null, expense_type, amount,
 *                sale_ref|null (к какой продаже), link_same_day (привязать к продаже того же дня)
 *    Деньги — в копейках.
 * 3. expected() — контрольные суммы площадки за период для сверки полноты.
 *
 * Новая площадка (Яндекс Маркет, Мегамаркет) = новый адаптер. Схема БД,
 * FIFO и отчёты о ней ничего не знают.
 */
interface Adapter
{
	public function marketplace(): string;

	/** @return list<array{kind:string, external_id:string, op_date:string, payload:array}> */
	public function fetch(Transport $t, string $from, string $to): array;

	/** @return list<array<string, mixed>> */
	public function records(string $kind, array $payload): array;

	/** @return array{revenue?:int, commission?:int, logistics?:int, rows?:int} */
	public function expected(Transport $t, string $from, string $to): array;
}
