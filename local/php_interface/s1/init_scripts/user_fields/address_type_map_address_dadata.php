<?

use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;

// Поле «Адрес с картой (DaData)»: всё лежит в /local/php_interface/s1/lib/UserField/AddressTypeMapAddressDaData/.
/**
 * Регистрация автозагрузки классов поля адреса с картой
 */
(static function (): void {
	$prefix = 'Fg\\UserField\\AddressTypeMapAddressDaData\\';

	/**
	 * Подключение файла класса по имени
	 *
	 * @param string $class имя класса
	 */
	spl_autoload_register(static function (string $class) use ($prefix): void {
		if (!str_starts_with($class, $prefix))
		{
			return;
		}

		$rel = str_replace('\\', '/', substr($class, strlen($prefix)));
		$file = __DIR__ . '/../../lib/UserField/AddressTypeMapAddressDaData/' . $rel . '.php';

		if (is_file($file))
		{
			include_once $file;
		}
	});
})();

// Регистрируем кастомный тип поля (наследует штатный AddressType).
EventManager::getInstance()->addEventHandlerCompatible(
	'main',
	'OnUserTypeBuildList',
	/**
	 * Получение описания типа поля адреса с картой
	 *
	 * @return array<string, mixed>
	 */
	static function ()
	{
		if (!Loader::includeModule('fileman') || !Loader::includeModule('location'))
		{
			return [];
		}

		return \Fg\UserField\AddressTypeMapAddressDaData\AddressTypeMapAddressDaData::getUserTypeDescription();
	}
);

// Составной тип поля для бизнес-процессов (подполя адреса).
EventManager::getInstance()->addEventHandlerCompatible(
	'bizproc',
	'OnGetDocumentFieldTypes',
	/**
	 * Добавление составного типа поля в бизнес-процессы
	 *
	 * @return array<int, array<string, mixed>>
	 */
	[\Fg\UserField\AddressTypeMapAddressDaData\Bizproc\EventHandler::class, 'onGetDocumentFieldTypes']
);
