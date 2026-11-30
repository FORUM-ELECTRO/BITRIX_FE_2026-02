<?php

/**
 * Активность адрес данные
 * Разбирает значение поля адреса и возвращает его компоненты, обогащая данными Dadata
 */

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Fileman\UserField\Types\AddressType;
use Bitrix\Location\Entity\Address\FieldType as AddressFieldType;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Loader;

/**
 * Класс активности для получения данных адреса
 */
class CBPFgGetAddressData extends BaseActivity
{
	protected static $requiredModules = ['fileman', 'location'];

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Address' => '',
			'FullAddress' => null,
			'Country' => null,
			'Region' => null,
			'RegionCode' => null,
			'PostalCode' => null,
			'Okato' => null,
			'Oktmo' => null,
			'TaxCode' => null,
			'Municipality' => null,
			'Locality' => null,
			'Street' => null,
			'House' => null,
			'Block' => null,
			'Building' => null,
			'Apartment' => null,
			'Cadastral' => null,
			'Latitude' => null,
			'Longitude' => null,
			'Coordinates' => null,
		];

		$this->SetPropertiesTypes([
			'Address' => ['Type' => FieldType::STRING],
		]);
	}

	protected static function getFileName(): string
	{
		return __FILE__;
	}

	public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
	{
		return [
			'Address' => [
				'Name' => 'Адрес',
				'FieldName' => 'address',
				'Type' => FieldType::STRING,
				'Required' => true,
			],
		];
	}

	protected function internalExecute(): ErrorCollection
	{
		$errors = parent::internalExecute();

		$value = trim((string)($this->Address ?? ''));

		$full = '';
		$collection = [];
		$lat = '';
		$lon = '';

		if ($value !== '')
		{
			$parsed = AddressType::parseValue($value);
			$fields = AddressType::getAddressFieldsByValue($value) ?? [];
			$collection = is_array($fields['fieldCollection'] ?? null) ? $fields['fieldCollection'] : [];

			$coords = $parsed[1] ?? '';
			$lat = (string)($fields['latitude'] ?? (is_array($coords) ? ($coords[0] ?? '') : ''));
			$lon = (string)($fields['longitude'] ?? (is_array($coords) ? ($coords[1] ?? '') : ''));
			$full = (string)($parsed[0] ?? '');
		}

		// Базовые компоненты из модуля location
		$country = (string)($collection[AddressFieldType::COUNTRY] ?? '');
		$region = (string)($collection[AddressFieldType::ADM_LEVEL_1] ?? '');
		$municipality = (string)($collection[AddressFieldType::ADM_LEVEL_2] ?? '');
		$locality = (string)($collection[AddressFieldType::LOCALITY] ?? '');
		$street = (string)($collection[AddressFieldType::STREET] ?? '');
		$parts = self::splitHouseParts((string)($collection[AddressFieldType::BUILDING] ?? ''));
		$postalCode = (string)($collection[AddressFieldType::POSTAL_CODE] ?? '');

		// Обогащение Dadata, код региона ОКАТО ОКТМО кадастр
		$enriched = $this->enrich($lat, $lon, $full);

		$this->preparedProperties['FullAddress'] = $enriched['fullAddress'] !== '' ? $enriched['fullAddress'] : $full;
		$this->preparedProperties['Country'] = $country !== '' ? $country : $enriched['country'];
		$this->preparedProperties['Region'] = $region !== '' ? $region : $enriched['region'];
		$this->preparedProperties['RegionCode'] = $enriched['regionCode'];
		$this->preparedProperties['PostalCode'] = $postalCode !== '' ? $postalCode : $enriched['postalIndex'];
		$this->preparedProperties['Okato'] = $enriched['okato'];
		$this->preparedProperties['Oktmo'] = $enriched['oktmo'];
		$this->preparedProperties['TaxCode'] = $enriched['taxCode'];
		$this->preparedProperties['Municipality'] = $enriched['municipality'] !== '' ? $enriched['municipality'] : $municipality;
		$this->preparedProperties['Locality'] = $locality !== '' ? $locality : $enriched['locality'];
		$this->preparedProperties['Street'] = $street !== '' ? $street : $enriched['street'];
		$house = $parts['house'];
		$block = $parts['block'];
		$building = $parts['building'];

		$blockTypeLower = mb_strtolower(trim((string)($enriched['blockType'] ?? '')));
		$dadataBlock = self::formatBlock($enriched);

		if ($house === '')
		{
			$house = (string)($enriched['house'] ?? '');
		}
		if ($building === '' && in_array($blockTypeLower, ['к', 'корп', 'корпус'], true))
		{
			$building = $dadataBlock;
		}
		if ($block === '' && ($blockTypeLower === '' || in_array($blockTypeLower, ['с', 'стр', 'строение'], true)))
		{
			$block = $dadataBlock;
		}

		$this->preparedProperties['House'] = $house;
		$this->preparedProperties['Block'] = $block;
		$this->preparedProperties['Building'] = $building;
		$this->preparedProperties['Apartment'] = (string)($collection[AddressFieldType::ADDRESS_LINE_2] ?? '');
		if ($this->preparedProperties['Apartment'] === '')
		{
			$this->preparedProperties['Apartment'] = $enriched['apartment'];
		}
		$this->preparedProperties['Cadastral'] = $enriched['cadastral'];
		$this->preparedProperties['Latitude'] = $lat;
		$this->preparedProperties['Longitude'] = $lon;
		$this->preparedProperties['Coordinates'] = ($lat !== '' && $lon !== '') ? $lat . ';' . $lon : '';

		return $errors;
	}

	/**
	 * Настройки DaData из config.php рядом с активностью
	 *
	 * @return array{apiKey:string,secretKey:string}
	 */
	private static function getConfig(): array
	{
		$file = __DIR__ . '/config.php';
		$config = is_file($file) ? include $file : [];

		if (!is_array($config))
		{
			$config = [];
		}

		return [
			'apiKey' => trim((string)($config['api_key'] ?? '')),
			'secretKey' => trim((string)($config['secret_key'] ?? '')),
		];
	}

	/**
	 * Обогащение по координатам через Dadata
	 * Возвращает пустой массив, если модуль не установлен или координат нет
	 *
	 * @return array<string,string>
	 */
	private function enrich(string $lat, string $lon, string $query): array
	{
		$empty = [
			'fullAddress' => '', 'country' => '', 'region' => '', 'regionCode' => '',
			'postalIndex' => '', 'okato' => '', 'oktmo' => '', 'taxCode' => '',
			'municipality' => '', 'cityDistrict' => '', 'locality' => '', 'street' => '', 'house' => '',
			'block' => '', 'blockType' => '', 'apartment' => '', 'cadastral' => '',
		];

		$enricherClass = '\\Fg\\UserField\\AddressTypeMapAddressDaData\\Address\\Enricher';
		$clientClass = '\\Fg\\UserField\\AddressTypeMapAddressDaData\\Dadata\\Client';
		if ($lat === '' || $lon === '' || !class_exists($enricherClass) || !class_exists($clientClass))
		{
			return $empty;
		}

		$config = self::getConfig();
		if ($config['apiKey'] === '')
		{
			return $empty;
		}

		try
		{
			$client = new $clientClass($config['apiKey'], $config['secretKey']);
			$enricher = new $enricherClass($client);
			$data = $enricher->enrich((float)$lat, (float)$lon, $query);

			return is_array($data) ? array_merge($empty, $data) : $empty;
		}
		catch (\Throwable $e)
		{
			return $empty;
		}
	}

	/**
	 * Разбивает строку номера дома на дом корпус и строение
	 * OSM кладёт 11/4 к1 с4 целиком в BUILDING
	 *
	 * @return array{house:string,building:string,block:string}
	 */
	private static function splitHouseParts(string $building): array
	{
		$building = trim($building);
		if ($building === '')
		{
			return ['house' => '', 'building' => '', 'block' => ''];
		}

		$original = $building;
		$block = '';
		$buildingPart = '';

		if (preg_match('/(?:стр|строение|с)\.?\s*[0-9][0-9A-Za-zА-Яа-яЁё\/\-]*\s*$/iu', $building, $m, PREG_OFFSET_CAPTURE))
		{
			$offset = (int)$m[0][1];
			$block = trim(substr($building, $offset));
			$building = trim(substr($building, 0, $offset));
		}

		if (preg_match('/(?:корп|корпус|к)\.?\s*[0-9][0-9A-Za-zА-Яа-яЁё\/\-]*\s*$/iu', $building, $m, PREG_OFFSET_CAPTURE))
		{
			$offset = (int)$m[0][1];
			$buildingPart = trim(substr($building, $offset));
			$building = trim(substr($building, 0, $offset));
		}

		$house = trim($building);

		if ($house === '' || preg_match('/[0-9]/', $house) !== 1)
		{
			return ['house' => $original, 'building' => '', 'block' => ''];
		}

		return ['house' => $house, 'building' => $buildingPart, 'block' => $block];
	}

	/**
	 * Собирает строение или корпус из данных Dadata, block_type и block
	 *
	 * @param array<string,string> $enriched
	 */
	private static function formatBlock(array $enriched): string
	{
		$type = trim((string)($enriched['blockType'] ?? ''));
		$num = trim((string)($enriched['block'] ?? ''));

		if ($num === '')
		{
			return '';
		}

		return $type !== '' ? $type . ' ' . $num : $num;
	}
}
