<?php

declare(strict_types=1);

namespace Fg\UserField\AddressTypeMapAddressDaData\Bizproc;

use Bitrix\Bizproc\Public\Event\Document\OnGetDocumentFieldTypesEvent\OnGetDocumentFieldTypesEvent;

/**
 * Регистрация составного типа поля адрес карта для бизнес-процессов
 */
class EventHandler
{
	/**
	 * Добавление типа поля с подполями адреса в бизнес-процессы
	 *
	 * @param OnGetDocumentFieldTypesEvent $event событие сбора типов полей
	 */
	public static function onGetDocumentFieldTypes(OnGetDocumentFieldTypesEvent $event): void
	{
		$event->addFieldTypes([
			'UF:map_address' => [
				'Name' => 'Адрес (Карта)',
				'BaseType' => 'string',
				'typeClass' => MapAddressFieldType::class,
				'Complex' => true,
			],
		]);
	}
}
