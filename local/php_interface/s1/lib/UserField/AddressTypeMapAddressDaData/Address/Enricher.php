<?php

declare(strict_types=1);

namespace Fg\UserField\AddressTypeMapAddressDaData\Address;

use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Fg\UserField\AddressTypeMapAddressDaData\Dadata\Client;
use Fg\UserField\AddressTypeMapAddressDaData\Model\EnrichCacheTable;

/**
 * Обогащение адреса по координатам и строке через DaData
 */
class Enricher
{
	private Client $dadata;

	/**
	 * Создание обогатителя с клиентом DaData
	 *
	 * @param Client|null $dadata клиент сервиса
	 */
	public function __construct(?Client $dadata = null)
	{
		$this->dadata = $dadata ?? new Client();
	}

	/**
	 * Получение полей адреса по координатам с кэшированием
	 *
	 * @param float $lat широта
	 * @param float $lon долгота
	 * @param string $query уточняющий текст
	 * @return array<string,mixed>
	 */
	public function enrich(float $lat, float $lon, string $query = ''): array
	{
		$hash = $this->getHash($lat, $lon, $query);
		$cached = $this->readCache($hash);

		if ($cached !== null)
		{
			return $cached;
		}

		$result = $this->enrichUncached($lat, $lon, $query);

		if ($result !== [])
		{
			$this->writeCache($hash, $result);
		}

		return $result;
	}

	/**
	 * Построение вариантов запроса для подсказок DaData
	 *
	 * @param string $query строка адреса
	 * @return array<int, string>
	 */
	private function queryVariants(string $query): array
	{
		$query = trim($query);
		$normalized = str_replace(['—', '–', '−', '«', '»', '"'], ['-', '-', '-', '', '', ''], $query);
		$normalized = trim((string)preg_replace('/\s+/u', ' ', $normalized));

		$variants = [$query, $normalized];

		$parts = array_values(array_filter(array_map('trim', explode(',', $normalized))));
		if (count($parts) > 1)
		{
			$variants[] = $parts[0];
			$variants[] = $parts[0] . ', ' . $parts[count($parts) - 1];
		}

		$result = [];
		foreach ($variants as $variant)
		{
			$variant = trim($variant);
			if ($variant !== '' && !in_array($variant, $result, true))
			{
				$result[] = $variant;
			}
		}

		return $result;
	}

	/**
	 * Обогащение адреса без кэша через геолокацию и подсказки
	 *
	 * @param float $lat широта
	 * @param float $lon долгота
	 * @param string $query уточняющий текст
	 * @return array<string,mixed>
	 */
	private function enrichUncached(float $lat, float $lon, string $query): array
	{
		$fullAddress = '';
		$merged = [];

		$geo = $this->dadata->geolocate($lat, $lon, 1);
		$geoItem = $geo['suggestions'][0] ?? null;
		if ($geoItem && !empty($geoItem['data']))
		{
			$merged = $geoItem['data'];
			$fullAddress = (string)($geoItem['unrestricted_value'] ?? '');
		}

		$geoCountry = (string)($merged['country'] ?? '');
		$isRussian = ($geoCountry === '' || $geoCountry === 'Россия');

		if (trim($query) !== '' && $isRussian)
		{
			foreach ($this->queryVariants($query) as $variant)
			{
				$sug = $this->dadata->suggest($variant, 1);
				$sugItem = $sug['suggestions'][0] ?? null;
				if (!$sugItem || empty($sugItem['data']))
				{
					continue;
				}

				$merged = $this->mergeData($merged, $sugItem['data']);
				if ($fullAddress === '')
				{
					$fullAddress = (string)($sugItem['unrestricted_value'] ?? '');
				}

				break;
			}

			if ($this->dadata->canClean())
			{
				$clean = $this->dadata->clean($query);
				if (!empty($clean))
				{
					[$cadnum, $fromBlock] = $this->resolveCadastral($clean, $query);

					if ($cadnum !== '')
					{
						$merged['house_cadnum'] = $cadnum;

						if ($fromBlock !== '')
						{
							$merged['cadastralFromBlock'] = $fromBlock;
						}
					}
				}
			}
		}

		if ($merged === [])
		{
			return [];
		}

		return $this->buildAddress($merged, $fullAddress);
	}

	/**
	 * Вычисление ключа кэша по координатам и запросу
	 *
	 * @param float|null $lat широта
	 * @param float|null $lon долгота
	 * @param string $query уточняющий текст
	 */
	public static function hash(?float $lat, ?float $lon, string $query): string
	{
		return md5(number_format((float)$lat, 5, '.', '') . ',' . number_format((float)$lon, 5, '.', '') . '|' . $query);
	}

	/**
	 * Получение ключа кэша для текущего обогащения
	 *
	 * @param float $lat широта
	 * @param float $lon долгота
	 * @param string $query уточняющий текст
	 */
	private function getHash(float $lat, float $lon, string $query): string
	{
		return self::hash($lat, $lon, $query);
	}

	/**
	 * Сброс закэшированного результата обогащения
	 *
	 * @param float $lat широта
	 * @param float $lon долгота
	 * @param string $query уточняющий текст
	 */
	public function invalidateCache(float $lat, float $lon, string $query): void
	{
		try
		{
			EnrichCacheTable::delete(self::hash($lat, $lon, $query));
		}
		catch (\Throwable $e)
		{
			// кэш не критичен
		}
	}

	/**
	 * Чтение результата обогащения из кэша
	 *
	 * @param string $hash ключ кэша
	 * @return array<string,mixed>|null
	 */
	private function readCache(string $hash): ?array
	{
		try
		{
			$row = EnrichCacheTable::getList([
				'filter' => ['=HASH' => $hash],
				'select' => ['DATA'],
				'limit' => 1,
			])->fetch();

			if ($row && !empty($row['DATA']))
			{
				$data = Json::decode($row['DATA']);

				return is_array($data) ? $data : null;
			}
		}
		catch (\Throwable $e)
		{
			// Таблицы может не быть до переустановки, поле не роняем
		}

		return null;
	}

	/**
	 * Запись результата обогащения в кэш
	 *
	 * @param string $hash ключ кэша
	 * @param array<string,mixed> $data поля адреса
	 */
	private function writeCache(string $hash, array $data): void
	{
		try
		{
			$payload = [
				'DATA' => Json::encode($data),
				'UPDATED_AT' => new DateTime(),
			];

			$exists = EnrichCacheTable::getList([
				'filter' => ['=HASH' => $hash],
				'select' => ['HASH'],
				'limit' => 1,
			])->fetch();

			if ($exists)
			{
				EnrichCacheTable::update($hash, $payload);
			}
			else
			{
				EnrichCacheTable::add(['HASH' => $hash] + $payload);
			}
		}
		catch (\Throwable $e)
		{
			// кэш не критичен
		}
	}

	/**
	 * Поиск кадастрового номера включая строения
	 *
	 * @param array<string,mixed> $clean ответ стандартизации
	 * @param string $query строка адреса
	 * @return array<int, string>
	 */
	private function resolveCadastral(array $clean, string $query): array
	{
		if (!empty($clean['house_cadnum']))
		{
			return [(string)$clean['house_cadnum'], ''];
		}

		if (empty($clean['house']) || !empty($clean['block']))
		{
			return ['', ''];
		}

		for ($i = 1; $i <= 3; $i++)
		{
			$variant = $this->dadata->clean($query . ' стр ' . $i);
			if (!empty($variant['house_cadnum']))
			{
				return [(string)$variant['house_cadnum'], 'стр ' . $i];
			}
		}

		return ['', ''];
	}

	/**
	 * Дополнение данных адреса непустыми полями подсказки
	 *
	 * @param array<string,mixed> $base исходные данные
	 * @param array<string,mixed> $extra новые данные
	 * @return array<string,mixed>
	 */
	private function mergeData(array $base, array $extra): array
	{
		foreach ($extra as $key => $value)
		{
			if ($value !== null && $value !== '' && $value !== [])
			{
				$base[$key] = $value;
			}
		}

		return $base;
	}

	/**
	 * Сборка набора полей адреса из ответа DaData
	 *
	 * @param array<string,mixed> $d данные ответа
	 * @param string $fullAddress полный адрес строкой
	 * @return array<string,mixed>
	 */
	private function buildAddress(array $d, string $fullAddress = ''): array
	{
		$regionCode = substr((string)($d['region_kladr_id'] ?? ''), 0, 2);

		$municipality = '';
		$divisions = $d['divisions']['municipal'] ?? null;
		if (is_array($divisions))
		{
			$municipality = (string)(
				$divisions['area']['name_with_type']
				?? $divisions['sub_area']['name_with_type']
				?? $divisions['city']['name_with_type']
				?? ''
			);
		}
		if ($municipality === '')
		{
			$municipality = (string)($d['city_district_with_type'] ?? $d['area_with_type'] ?? '');
		}

		// Городской район храним отдельно от муниципалитета
		$cityDistrict = (string)($d['city_district_with_type'] ?? $d['city_district'] ?? '');

		$locality = (string)($d['settlement'] ?? '');
		if ($locality === '')
		{
			$locality = (string)($d['city'] ?? '');
		}

		return [
			'fullAddress' => $fullAddress,
			'country' => (string)($d['country'] ?? ''),
			'region' => (string)($d['region'] ?? ''),
			'regionCode' => $regionCode,
			'postalIndex' => (string)($d['postal_code'] ?? ''),
			'okato' => (string)($d['okato'] ?? ''),
			'oktmo' => (string)($d['oktmo'] ?? ''),
			'taxCode' => (string)($d['tax_office'] ?? ''),
			'municipality' => $municipality,
			'cityDistrict' => $cityDistrict,
			'locality' => $locality,
			// Улица только название без типа
			'street' => (string)($d['street'] ?? ''),
			'streetFull' => (string)($d['street_with_type'] ?? ''),
			'house' => (string)($d['house'] ?? ''),
			'block' => (string)($d['block'] ?? ''),
			'blockType' => (string)($d['block_type'] ?? ''),
			'apartment' => (string)($d['flat'] ?? ''),
			'cadastral' => (string)($d['house_cadnum'] ?? ''),
			'coordinates' => [
				'lat' => round((float)($d['geo_lat'] ?? 0), 6),
				'lng' => round((float)($d['geo_lon'] ?? 0), 6),
			],
			'fiasId' => (string)($d['fias_id'] ?? ''),
			'cadastralFromBlock' => (string)($d['cadastralFromBlock'] ?? ''),
		];
	}
}
