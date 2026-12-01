<?php

declare(strict_types=1);

namespace Fg\UserField\AddressTypeMapAddressDaData\Bizproc;

use Bitrix\Crm\Integration\BizProc\FieldType\UserFieldBase;

/**
 * Составной тип поля адрес карта для бизнес-процессов
 */
class MapAddressFieldType extends UserFieldBase
{
	/**
	 * Получение списка подполей адреса
	 *
	 * @return array<string, string>
	 */
	public static function getSubFields(): array
	{
		return [
			'FULL' => 'Полный адрес',
			'COUNTRY' => 'Страна',
			'REGION' => 'Регион',
			'REGION_CODE' => 'Код региона',
			'INDEX' => 'Почтовый индекс',
			'OKATO' => 'Код ОКАТО',
			'OKTMO' => 'Код ОКТМО',
			'TAX_CODE' => 'Код налоговой',
			'MUNICIPALITY' => 'Муниципальное образование',
			'LOCALITY' => 'Населённый пункт',
			'STREET' => 'Улица',
			'HOUSE' => 'Номер дома',
			'BLOCK' => 'Строение',
			'BUILDING' => 'Корпус',
			'APARTMENT' => 'Квартира/офис',
			'CADASTRAL' => 'Кадастровый номер',
			'COORDINATES' => 'Координаты (JSON)',
		];
	}

	/**
	 * Получение значения подполя адреса
	 *
	 * @param string $fieldValue сохранённое значение поля карты
	 * @param string $subField код подполя
	 */
	public static function getSubFieldValue(string $fieldValue, string $subField): string
	{
		$subField = mb_strtoupper($subField);

		$parsed = \Fg\UserField\AddressTypeMapAddressDaData\AddressTypeMapAddressDaData::parseValue($fieldValue);
		$fields = \Fg\UserField\AddressTypeMapAddressDaData\AddressTypeMapAddressDaData::getAddressFieldsByValue($fieldValue);

		$collection = $fields['fieldCollection'] ?? [];
		$lat = $fields['latitude'] ?? '';
		$lon = $fields['longitude'] ?? '';

		$parts = \Fg\UserField\AddressTypeMapAddressDaData\AddressTypeMapAddressDaData::splitHouseParts((string)($collection[400] ?? ''));

		$map = [
			'FULL' => (string)($parsed[0] ?? ''),
			'COUNTRY' => (string)($collection[100] ?? ''),
			'REGION' => (string)($collection[200] ?? ''),
			'REGION_CODE' => '',
			'INDEX' => (string)($collection[50] ?? ''),
			'OKATO' => '',
			'OKTMO' => '',
			'TAX_CODE' => '',
			'MUNICIPALITY' => (string)($collection[210] ?? ''),
			'LOCALITY' => (string)($collection[300] ?? ''),
			'STREET' => (string)($collection[340] ?? ''),
			'HOUSE' => $parts['house'],
			'BLOCK' => $parts['block'],
			'BUILDING' => $parts['building'],
			'APARTMENT' => (string)($collection[600] ?? ''),
			'CADASTRAL' => '',
			'COORDINATES' => ($lat !== '' && $lon !== '')
				? json_encode(['lat' => (float)$lat, 'lng' => (float)$lon])
				: '',
		];

		return (string)($map[$subField] ?? '');
	}
}
