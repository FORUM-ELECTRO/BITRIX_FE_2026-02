<?

use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;

// Всё, что относится к полю, лежит в /local/php_interface/s1/lib/UserField/ElementTypeCrmChild/.
Loader::registerAutoLoadClasses(null, [
	'Fg\UserField\ElementTypeCrmChild\ElementTypeCrmChild' => '/local/php_interface/s1/lib/UserField/ElementTypeCrmChild/ElementTypeCrmChild.php',
	'Fg\UserField\ElementTypeCrmChild\ChildItemService' => '/local/php_interface/s1/lib/UserField/ElementTypeCrmChild/ChildItemService.php',
]);

// Регистрируем кастомный тип «Привязка к CRM (дочерняя, с фильтром)».
EventManager::getInstance()->addEventHandlerCompatible(
	'main',
	'OnUserTypeBuildList',
	/**
	 * Получение описания типа поля привязки к CRM
	 *
	 * @return array<string, mixed>
	 */
	static function ()
	{
		if (!Loader::includeModule('crm'))
		{
			return [];
		}

		return \Fg\UserField\ElementTypeCrmChild\ElementTypeCrmChild::getUserTypeDescription();
	}
);
