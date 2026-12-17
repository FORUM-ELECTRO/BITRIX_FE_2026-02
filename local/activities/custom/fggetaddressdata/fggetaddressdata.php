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
			if (!is_numeric($lat) || (float)$lat === 0.0)
			{
				$lat = '';
			}
			if (!is_numeric($lon) || (float)$lon === 0.0)
			{
				$lon = '';
			}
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
		$hasStructured = $country !== '' || $region !== '' || $locality !== '' || $street !== ''
			|| (string)($collection[AddressFieldType::BUILDING] ?? '') !== '';

		// Обогащение Dadata, код региона ОКАТО ОКТМО кадастр
		$enriched = $this->enrich($lat, $lon, $hasStructured ? '' : $full);

		$this->preparedProperties['FullAddress'] = $full !== '' ? $full : $enriched['fullAddress'];
		$this->preparedProperties['Country'] = $country !== '' ? $country : $enriched['country'];
		$this->preparedProperties['Region'] = $region !== '' ? $region : $enriched['region'];
		$regionCode = $region !== '' ? self::detectRegionCode($region) : '';
		if ($regionCode === '')
		{
			$regionCode = (string)($enriched['regionCode'] ?? '');
		}
		$this->preparedProperties['RegionCode'] = $regionCode;
		$this->preparedProperties['PostalCode'] = $postalCode !== '' ? $postalCode : $enriched['postalIndex'];
		$this->preparedProperties['Okato'] = $enriched['okato'];
		$this->preparedProperties['Oktmo'] = $enriched['oktmo'];
		$this->preparedProperties['TaxCode'] = $enriched['taxCode'];
		$this->preparedProperties['Municipality'] = $municipality !== '' ? $municipality : $enriched['municipality'];
		$this->preparedProperties['Locality'] = $hasStructured ? $locality : ($locality !== '' ? $locality : $enriched['locality']);
		$this->preparedProperties['Street'] = $hasStructured ? $street : ($street !== '' ? $street : $enriched['street']);
		$house = $parts['house'];
		$block = $parts['block'];
		$building = $parts['building'];

		$blockTypeLower = mb_strtolower(trim((string)($enriched['blockType'] ?? '')));
		$dadataBlock = self::formatBlock($enriched);

		if (!$hasStructured && $house === '')
		{
			$house = (string)($enriched['house'] ?? '');
		}
		if (!$hasStructured && $building === '' && in_array($blockTypeLower, ['к', 'корп', 'корпус'], true))
		{
			$building = $dadataBlock;
		}
		if (!$hasStructured && $block === '' && ($blockTypeLower === '' || in_array($blockTypeLower, ['с', 'стр', 'строение'], true)))
		{
			$block = $dadataBlock;
		}

		$this->preparedProperties['House'] = $house;
		$this->preparedProperties['Block'] = $block;
		$this->preparedProperties['Building'] = $building;
		$apartment = $hasStructured ? (string)($collection[AddressFieldType::ADDRESS_LINE_2] ?? '') : '';
		if ($apartment === '' && !$hasStructured)
		{
			$apartment = (string)($enriched['apartment'] ?? '');
		}
		$this->preparedProperties['Apartment'] = $apartment;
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
		if (
			$lat === '' || $lon === ''
			|| !is_numeric($lat) || !is_numeric($lon)
			|| (float)$lat === 0.0 || (float)$lon === 0.0
			|| !class_exists($enricherClass) || !class_exists($clientClass)
		)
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

		if (preg_match('/(?<![а-яёa-z])(?:стр|строение|с)\.?\s*[0-9][0-9A-Za-zА-Яа-яЁё\/\-]*\s*$/iu', $building, $m, PREG_OFFSET_CAPTURE))
		{
			$offset = (int)$m[0][1];
			$block = trim(substr($building, $offset));
			$building = trim(substr($building, 0, $offset));
		}

		if (preg_match('/(?<![а-яёa-z])(?:корп|корпус|к)\.?\s*[0-9][0-9A-Za-zА-Яа-яЁё\/\-]*\s*$/iu', $building, $m, PREG_OFFSET_CAPTURE))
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
	 * Определяет код региона по названию
	 *
	 * @param string $region название региона
	 */
	private static function detectRegionCode(string $region): string
	{
		$normalize = static function (string $value): string {
			$value = mb_strtolower($value, 'UTF-8');
			$value = str_replace('ё', 'е', $value);
			$value = preg_replace('/[^0-9a-zа-я]+/u', ' ', $value);
			$stop = ['область', 'обл', 'край', 'республика', 'респ', 'автономная', 'автономный', 'округ', 'ао', 'г', 'город'];
			$tokens = array_values(array_filter(
				explode(' ', trim((string)$value)),
				static function ($token) use ($stop) {
					return $token !== '' && !in_array($token, $stop, true);
				}
			));

			return implode(' ', $tokens);
		};

		$key = $normalize($region);
		if ($key === '')
		{
			return '';
		}

		$map = [
			'адыгея' => '01', 'алтай' => '04', 'алтайский' => '22', 'амурская' => '28',
			'архангельская' => '29', 'астраханская' => '30', 'башкортостан' => '02',
			'белгородская' => '31', 'брянская' => '32', 'бурятия' => '03',
			'владимирская' => '33', 'волгоградская' => '34', 'вологодская' => '35',
			'воронежская' => '36', 'дагестан' => '05', 'донецкая народная' => '80',
			'еврейская' => '79', 'забайкальский' => '75', 'запорожская' => '85',
			'ивановская' => '37', 'ингушетия' => '06', 'иркутская' => '38',
			'кабардино балкарская' => '07', 'калининградская' => '39', 'калмыкия' => '08',
			'калужская' => '40', 'камчатский' => '41', 'карачаево черкесская' => '09',
			'карелия' => '10', 'кемеровская' => '42', 'кировская' => '43', 'коми' => '11',
			'костромская' => '44', 'краснодарский' => '23', 'красноярский' => '24',
			'крым' => '91', 'курганская' => '45', 'курская' => '46', 'ленинградская' => '47',
			'липецкая' => '48', 'луганская народная' => '81', 'магаданская' => '49',
			'марий эл' => '12', 'мордовия' => '13', 'москва' => '77', 'московская' => '50',
			'мурманская' => '51', 'ненецкий' => '83', 'нижегородская' => '52',
			'новгородская' => '53', 'новосибирская' => '54', 'омская' => '55',
			'оренбургская' => '56', 'орловская' => '57', 'пензенская' => '58',
			'пермский' => '59', 'приморский' => '25', 'псковская' => '60',
			'ростовская' => '61', 'рязанская' => '62', 'самарская' => '63',
			'санкт петербург' => '78', 'саратовская' => '64', 'саха якутия' => '14',
			'сахалинская' => '65', 'свердловская' => '66', 'северная осетия' => '15',
			'смоленская' => '67', 'ставропольский' => '26', 'тамбовская' => '68',
			'татарстан' => '16', 'тверская' => '69', 'томская' => '70', 'тульская' => '71',
			'тыва' => '17', 'тюменская' => '72', 'удмуртская' => '18', 'ульяновская' => '73',
			'хабаровский' => '27', 'хакасия' => '19', 'ханты мансийский югра' => '86',
			'херсонская' => '84', 'челябинская' => '74', 'чеченская' => '20',
			'чувашская' => '21', 'чукотский' => '87', 'ямало ненецкий' => '89',
			'ярославская' => '76',
		];

		if (isset($map[$key]))
		{
			return $map[$key];
		}

		$bestCode = '';
		$bestLength = 0;
		foreach ($map as $needle => $code)
		{
			if (str_contains($key, $needle) || str_contains($needle, $key))
			{
				$length = mb_strlen($needle, 'UTF-8');
				if ($length > $bestLength)
				{
					$bestLength = $length;
					$bestCode = $code;
				}
			}
		}

		return $bestCode;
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
