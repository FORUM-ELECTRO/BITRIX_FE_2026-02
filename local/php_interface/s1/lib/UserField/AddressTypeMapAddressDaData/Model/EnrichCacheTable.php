<?php

declare(strict_types=1);

namespace Fg\UserField\AddressTypeMapAddressDaData\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

/**
 * Кэш обогащения адреса по координатам
 */
final class EnrichCacheTable extends DataManager
{
	/**
	 * Получение имени таблицы кэша
	 */
	public static function getTableName(): string
	{
		return 'fg_mapaddress_enrich_cache';
	}

	/**
	 * Описание полей таблицы кэша
	 *
	 * @return array<int, object>
	 */
	public static function getMap(): array
	{
		return [
			(new StringField('HASH'))
				->configurePrimary()
				->configureSize(32),
			(new TextField('DATA'))
				->configureNullable(),
			(new DatetimeField('UPDATED_AT'))
				->configureNullable(),
		];
	}
}
