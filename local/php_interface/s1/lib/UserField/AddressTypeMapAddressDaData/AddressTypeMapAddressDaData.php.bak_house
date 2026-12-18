<?php

declare(strict_types=1);

namespace Fg\UserField\AddressTypeMapAddressDaData;

use Bitrix\Fileman\UserField\Types\AddressType;
use Bitrix\Location\Entity\Address;
use Bitrix\Location\Entity\Address\FieldType;
use CUserTypeManager;

/**
 * Тип поля адрес с картой на базе штатного адреса
 */
final class AddressTypeMapAddressDaData extends AddressType
{
	public const
		USER_TYPE_ID = 'map_address',
		RENDER_COMPONENT = 'fg:fileman.field.address.dadata';


	/**
	 * Получение описания типа поля с компонентом рендера
	 *
	 * @return array<string, mixed>
	 */
	public static function getUserTypeDescription(): array
	{
		$description = parent::getUserTypeDescription();
		$description['RENDER_COMPONENT'] = self::RENDER_COMPONENT;

		return $description;
	}

	/**
	 * Получение названия и базового типа поля
	 *
	 * @return array<string, mixed>
	 */
	public static function getDescription(): array
	{
		return [
			'DESCRIPTION' => 'Адрес (карта)',
			'BASE_TYPE' => CUserTypeManager::BASE_TYPE_STRING,
		];
	}

	/**
	 * Настройка типа поля с постоянно включённой картой
	 *
	 * @param array<string, mixed> $userField описание поля
	 * @return array<string, string>
	 */
	public static function prepareSettings(array $userField): array
	{
		return ['SHOW_MAP' => 'Y'];
	}

	/**
	 * Разрешение сохранения неполного адреса при миграции
	 *
	 * @param bool $allow признак разрешения
	 */
	public static function allowIncompleteValues(bool $allow = true): void
	{
		if (PHP_SAPI !== 'cli')
		{
			return;
		}

		self::$incompleteAllowed = $allow;
	}

	private static bool $incompleteAllowed = false;

	/**
	 * Проверка заполнения обязательных полей адреса
	 *
	 * @param array<string, mixed> $userField описание поля
	 * @param array|string|null $value значение поля
	 * @return array<int, array<string, string>>
	 */
	public static function checkFields(array $userField, $value): array
	{
		if (self::$incompleteAllowed)
		{
			return [];
		}

		$errors = [];
		$values = is_array($value) ? $value : [$value];

		foreach ($values as $item)
		{
			if ((string)$item === '')
			{
				continue;
			}

			$missing = self::getMissingFields((string)$item);
			if ($missing !== [])
			{
				$errors[] = [
					'id' => $userField['FIELD_NAME'],
					'text' => 'Заполните обязательные поля адреса: ' . implode(', ', $missing),
				];
				break;
			}
		}

		return $errors;
	}

	/**
	 * Получение списка незаполненных обязательных полей адреса
	 *
	 * @param string $value значение поля
	 * @return array<int,string>
	 */
	private static function getMissingFields(string $value): array
	{
		$address = null;
		try
		{
			$address = Address::fromJson($value);
		}
		catch (\Throwable $e)
		{
			$address = null;
		}

		if ($address)
		{
			return self::getMissingAddressFields($address);
		}

		// Совместимость со старым форматом значения
		$parsed = self::parseValue($value);
		$text = (string)($parsed[0] ?? '');

		return trim($text) === '' ? ['адрес'] : [];
	}

	/**
	 * Проверка структурных полей адреса
	 *
	 * @param Address $address адрес модуля location
	 * @return array<int,string>
	 */
	private static function getMissingAddressFields(Address $address): array
	{
		$missing = [];

		$lat = $address->getLatitude();
		$lng = $address->getLongitude();
		if ($lat === '' || $lng === '' || $lat === null || $lng === null || $lat === '0' || $lng === '0')
		{
			$missing[] = 'координаты';
		}

		if (trim((string)$address->getFieldValue(FieldType::COUNTRY)) === '')
		{
			$missing[] = 'Страна';
		}
		if (trim((string)$address->getFieldValue(FieldType::ADM_LEVEL_1)) === '')
		{
			$missing[] = 'Регион';
		}
		if (trim((string)$address->getFieldValue(FieldType::LOCALITY)) === '')
		{
			$missing[] = 'Населённый пункт';
		}

		$line1 = (string)$address->getFieldValue(FieldType::ADDRESS_LINE_1);
		if (preg_match('/[а-яёa-z]/iu', $line1) !== 1)
		{
			$missing[] = 'Улица';
		}
		if (preg_match('/[0-9]/', $line1) !== 1)
		{
			$missing[] = 'Номер дома';
		}

		return $missing;
	}

	/**
	 * Разбиение номера дома на дом корпус и строение
	 *
	 * @param string $building строка номера дома
	 * @return array{house:string,building:string,block:string}
	 */
	public static function splitHouseParts(string $building): array
	{
		$building = trim($building);
		if ($building === '')
		{
			return ['house' => '', 'building' => '', 'block' => ''];
		}

		$original = $building;
		$block = '';
		$buildingPart = '';

		// Строение в конце строки
		if (preg_match('/(?:стр|строение|с)\.?\s*[0-9][0-9A-Za-zА-Яа-яЁё\/\-]*\s*$/iu', $building, $m, PREG_OFFSET_CAPTURE))
		{
			$offset = (int)$m[0][1];
			$block = trim(substr($building, $offset));
			$building = trim(substr($building, 0, $offset));
		}

		// Корпус теперь в конце строки
		if (preg_match('/(?:корп|корпус|к)\.?\s*[0-9][0-9A-Za-zА-Яа-яЁё\/\-]*\s*$/iu', $building, $m, PREG_OFFSET_CAPTURE))
		{
			$offset = (int)$m[0][1];
			$buildingPart = trim(substr($building, $offset));
			$building = trim(substr($building, 0, $offset));
		}

		$house = trim($building);

		// Дом обязан содержать цифру, иначе откатываем к исходной строке
		if ($house === '' || preg_match('/[0-9]/', $house) !== 1)
		{
			return ['house' => $original, 'building' => '', 'block' => ''];
		}

		return ['house' => $house, 'building' => $buildingPart, 'block' => $block];
	}

	/**
	 * Получение полного текста адреса из разобранных полей
	 *
	 * @param array<string, mixed> $addressFields поля адреса
	 */
	public static function getFullAddressText(array $addressFields): string
	{
		$c = $addressFields['fieldCollection'] ?? [];

		$street = trim((string)($c[FieldType::STREET] ?? ''));
		// Для сырых значений без id адреса весь адрес лежит строкой в ADDRESS_LINE_2
		$rawLine = trim((string)($c[FieldType::ADDRESS_LINE_2] ?? ''));
		if ($rawLine === '')
		{
			$rawLine = trim((string)($c[FieldType::ADDRESS_LINE_1] ?? ''));
		}
		$building = trim((string)($c[FieldType::BUILDING] ?? ''));
		$locality = trim((string)($c[FieldType::LOCALITY] ?? ''));
		$adm2 = trim((string)($c[FieldType::ADM_LEVEL_2] ?? ''));
		$region = trim((string)($c[FieldType::ADM_LEVEL_1] ?? ''));
		$country = trim((string)($c[FieldType::COUNTRY] ?? ''));
		$postal = trim((string)($c[FieldType::POSTAL_CODE] ?? ''));

		$parts = [];

		$line1 = $street;
		if ($building !== '')
		{
			$line1 = $line1 !== '' ? $line1 . ', ' . $building : $building;
		}
		if ($line1 !== '')
		{
			$parts[] = $line1;
		}
		if ($locality !== '')
		{
			$parts[] = $locality;
		}
		if ($adm2 !== '' && $adm2 !== $locality && ($locality === '' || mb_stripos($adm2, $locality) === false))
		{
			$parts[] = $adm2;
		}
		if ($region !== '' && $region !== $locality)
		{
			$parts[] = $region;
		}
		if ($country !== '')
		{
			$parts[] = $country;
		}
		if ($postal !== '')
		{
			$parts[] = $postal;
		}

		if ($parts === [] && $rawLine !== '')
		{
			return $rawLine;
		}

		return implode(', ', $parts);
	}

	/**
	 * Подключение расширения с виджетом карты
	 */
	public static function loadAssets(): void
	{
		\Bitrix\Main\UI\Extension::load('fg.addresstypemapaddressdadata');
	}

	/**
	 * Получение адреса тайла OSM по координатам
	 *
	 * @param string $latitude широта
	 * @param string $longitude долгота
	 */
	public static function tileUrl(string $latitude, string $longitude): string
	{
		$latitude = (float)$latitude;
		$longitude = (float)$longitude;
		if (!$latitude && !$longitude)
		{
			return '';
		}

		$zoom = 15;
		$n = 2 ** $zoom;
		$x = (int)floor(($longitude + 180) / 360 * $n);
		$latRad = $latitude * M_PI / 180;
		$y = (int)floor((1 - log(tan($latRad) + 1 / cos($latRad)) / M_PI) / 2 * $n);

		return 'https://tile.openstreetmap.org/' . $zoom . '/' . $x . '/' . $y . '.png';
	}

	/**
	 * Получение координат из значения поля
	 *
	 * @param array|string|null $value значение поля
	 * @return array{latitude:string, longitude:string}
	 */
	public static function coordinatesFromValue($value): array
	{
		if (is_array($value))
		{
			$latitude = trim((string)($value['latitude'] ?? ''));
			$longitude = trim((string)($value['longitude'] ?? ''));
			if (is_numeric($latitude) && is_numeric($longitude))
			{
				return ['latitude' => $latitude, 'longitude' => $longitude];
			}

			$value = (string)($value[0] ?? '');
		}

		$value = (string)$value;
		$result = ['latitude' => '', 'longitude' => ''];
		$value = trim($value);
		if ($value === '')
		{
			return $result;
		}

		$parts = explode('|', $value);
		if (isset($parts[1]) && str_contains($parts[1], ';'))
		{
			[$lat, $lon] = array_pad(explode(';', $parts[1], 2), 2, '');
			$lat = trim($lat);
			$lon = trim($lon);
			if (is_numeric($lat) && is_numeric($lon))
			{
				$result['latitude'] = $lat;
				$result['longitude'] = $lon;
			}
		}

		return $result;
	}

	/**
	 * Получение текста адреса из значения поля
	 *
	 * @param array|string|null $value значение поля
	 */
	public static function textFromValue($value): string
	{
		if (is_array($value))
		{
			if (!empty($value['fieldCollection']))
			{
				return self::getFullAddressText($value);
			}

			$value = (string)($value[0] ?? '');
		}

		$value = (string)$value;
		if ($value === '')
		{
			return '';
		}

		return (string)(self::parseValue($value)[0] ?? '');
	}

	/**
	 * Получение ссылки на тайл карты для значения поля
	 *
	 * @param array|string|null $value значение поля
	 */
	public static function thumbUrlFromValue($value): string
	{
		$coordinates = self::coordinatesFromValue($value);
		if ($coordinates['latitude'] === '' || $coordinates['longitude'] === '')
		{
			return '';
		}

		return self::tileUrl($coordinates['latitude'], $coordinates['longitude']);
	}
}
