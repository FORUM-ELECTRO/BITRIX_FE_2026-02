<?php

declare(strict_types=1);

namespace Fg\UserField\AddressTypeMapAddressDaData\Controller;

use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Fg\UserField\AddressTypeMapAddressDaData\Address\Enricher;
use Fg\UserField\AddressTypeMapAddressDaData\Dadata\Client;

/**
 * AJAX-контроллер обогащения адреса через DaData
 */
final class Dadata extends Controller
{
	/**
	 * Получение координат и полей адреса по точке или строке
	 *
	 * @param float $lat широта
	 * @param float $lon долгота
	 * @param string $query строка адреса
	 * @return array<string, mixed>
	 */
	public function geolocateAction(float $lat = 0.0, float $lon = 0.0, string $query = ''): array
	{
		if ($lat > 0 && $lon > 0 && $lat <= 90 && $lon <= 180)
		{
			return (new Enricher())->enrich($lat, $lon, $query);
		}

		if (trim($query) !== '')
		{
			$client = new Client();
			$response = $client->suggest($query, 1);
			$item = $response['suggestions'][0] ?? null;

			if ($item && !empty($item['data']))
			{
				$d = $item['data'];

				return [
					'coordinates' => [
						'lat' => round((float)($d['geo_lat'] ?? 0), 6),
						'lng' => round((float)($d['geo_lon'] ?? 0), 6),
					],
				];
			}
		}

		$this->addError(new Error('bad coordinates', 'BAD_COORDINATES'));

		return [];
	}

	/**
	 * Получение подсказок адреса для выпадающего списка поля
	 *
	 * @param string $query строка адреса
	 * @param int $count количество подсказок
	 * @return array<string, mixed>
	 */
	public function suggestAction(string $query = '', int $count = 10): array
	{
		$query = trim($query);
		if ($query === '')
		{
			return ['suggestions' => []];
		}

		$count = max(1, min(20, $count));

		try
		{
			$response = (new Client())->suggest($query, $count);
		}
		catch (\Throwable $e)
		{
			$this->addError(new Error('suggest failed', 'SUGGEST_FAILED'));

			return [];
		}

		$suggestions = [];
		foreach (($response['suggestions'] ?? []) as $item)
		{
			if (!is_array($item) || empty($item['data']))
			{
				continue;
			}

			$d = $item['data'];
			$suggestions[] = [
				'value' => (string)($item['value'] ?? ''),
				'unrestricted' => (string)($item['unrestricted_value'] ?? ''),
				'lat' => (float)($d['geo_lat'] ?? 0),
				'lon' => (float)($d['geo_lon'] ?? 0),
				'data' => $d,
			];
		}

		return ['suggestions' => $suggestions];
	}
}
