<?php
declare(strict_types=1);

namespace Expim\Integrations;

/**
 * Транспорт до API площадки. Адаптер знает, КАКОЙ метод вызвать и как
 * разобрать ответ; транспорт — КАК доставить запрос. В прототипе
 * транспорт читает файлы тестового контура (MockTransport), в рабочей
 * системе на его место встаёт HTTP-клиент с ключами, повторами при
 * 429/5xx и соблюдением лимитов площадки — адаптеры при этом не меняются.
 */
interface Transport
{
	/** @return mixed разобранный JSON-ответ метода */
	public function call(string $method, array $params = []): mixed;
}
