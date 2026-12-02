<?php

declare(strict_types=1);

namespace Fg\UserField\AddressTypeMapAddressDaData\Address;

use Bitrix\Location\Entity\Address;
use Bitrix\Location\Entity\Address\FieldType;
use Bitrix\Main\Web\Json;

/**
 * Сборка значения поля адрес карта в формате JSON модуля location
 */
final class ValueBuilder
{
	/**
	 * Сборка JSON из существующего адреса модуля location
	 *
	 * @param int $addressId идентификатор адреса
	 * @param string $latitude широта
	 * @param string $longitude долгота
	 */
	public static function fromSourceAddress(int $addressId, string $latitude, string $longitude): ?string
	{
		if ($addressId <= 0)
		{
			return null;
		}

		$address = Address::load($addressId);
		if (!$address)
		{
			return null;
		}

		$data = Json::decode($address->toJson());
		if (!is_array($data))
		{
			return null;
		}

		// Берём координаты из значения поля, они точнее исходных
		if ($latitude !== '' && $longitude !== '')
		{
			$data['latitude'] = (float)$latitude;
			$data['longitude'] = (float)$longitude;
		}

		$collection = (array)($data['fieldCollection'] ?? []);

		// У старых адресов заполнена только строка адреса без структурных полей
		$hasStructure = (string)($collection[FieldType::COUNTRY] ?? '') !== ''
			&& ((string)($collection[FieldType::LOCALITY] ?? '') !== ''
				|| (string)($collection[FieldType::STREET] ?? '') !== '');

		if (!$hasStructure)
		{
			return null;
		}

		return Json::encode($data);
	}

	/**
	 * Сборка JSON из результата обогащения адреса
	 *
	 * @param array<string,mixed> $enriched поля адреса
	 * @param string $latitude широта
	 * @param string $longitude долгота
	 */
	public static function fromEnriched(array $enriched, string $latitude, string $longitude): ?string
	{
		if ($latitude === '' || $longitude === '')
		{
			return null;
		}

		// Дом корпус и строение в Bitrix хранятся в одном поле
		$house = trim((string)($enriched['house'] ?? ''));
		$block = trim((string)($enriched['block'] ?? ''));
		$blockType = trim((string)($enriched['blockType'] ?? ''));
		$building = $house;
		if ($block !== '')
		{
			$building = trim($building . ' ' . ($blockType !== '' ? $blockType : 'стр') . ' ' . $block);
		}

		$collection = array_filter([
			FieldType::POSTAL_CODE => (string)($enriched['postalIndex'] ?? ''),
			FieldType::COUNTRY => (string)($enriched['country'] ?? ''),
			FieldType::ADM_LEVEL_1 => (string)($enriched['region'] ?? ''),
			FieldType::ADM_LEVEL_2 => (string)($enriched['municipality'] ?? ''),
			FieldType::LOCALITY => (string)($enriched['locality'] ?? ''),
			FieldType::STREET => (string)($enriched['street'] ?? ''),
			FieldType::BUILDING => $building,
			FieldType::ADDRESS_LINE_1 => trim(
				(string)($enriched['street'] ?? '') . ', ' . $building,
				', '
			),
		], static fn($value) => (string)$value !== '');

		if (empty($collection[FieldType::COUNTRY]) && empty($collection[FieldType::LOCALITY]))
		{
			return null;
		}

		// Координаты берутся из текста адреса чтобы точка совпадала с полями
		$enrichedLat = (float)($enriched['coordinates']['lat'] ?? 0);
		$enrichedLon = (float)($enriched['coordinates']['lng'] ?? 0);

		return Json::encode([
			'latitude' => $enrichedLat !== 0.0 ? $enrichedLat : (float)$latitude,
			'longitude' => $enrichedLon !== 0.0 ? $enrichedLon : (float)$longitude,
			'languageId' => LANGUAGE_ID,
			'fieldCollection' => $collection,
		]);
	}
}
