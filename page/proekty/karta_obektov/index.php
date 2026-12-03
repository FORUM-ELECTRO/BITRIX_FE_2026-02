<?php

/**
 * «Карта объектов» в разделе «Проекты» (/page/proekty/karta_obektov/).
 *
 * Страница сама регистрирует вкладку в верхнем меню раздела цифрового рабочего места «Проекты» при первом заходе администратора
 */
(static function (): void {
	global $USER;

	if (!is_object($USER) || !$USER->IsAdmin())
	{
		return;
	}

	if (!\Bitrix\Main\Loader::includeModule('intranet') || !\Bitrix\Main\Loader::includeModule('crm'))
	{
		return;
	}

	$connection = \Bitrix\Main\Application::getConnection();

	$exists = $connection->query("
		SELECT ID
		FROM b_intranet_custom_section_page
		WHERE CODE = 'karta_obektov' AND CUSTOM_SECTION_ID = 21
		LIMIT 1
	")->fetch();

	if ($exists)
	{
		return;
	}

	$connection->queryExecute("
		INSERT INTO b_intranet_custom_section_page (CUSTOM_SECTION_ID, CODE, TITLE, SORT, MODULE_ID, SETTINGS)
		SELECT 21, 'karta_obektov', 'Карта объектов', 110, 'crm', 'activity~proekty'
		FROM DUAL
		WHERE NOT EXISTS (
			SELECT 1
			FROM b_intranet_custom_section_page
			WHERE CODE = 'karta_obektov' AND CUSTOM_SECTION_ID = 21
		)
	");

	if ($connection->getAffectedRowsCount() > 0)
	{
		$manager = \Bitrix\Main\DI\ServiceLocator::getInstance()->get('intranet.customSection.manager');
		$manager->clearLeftMenuCache();
	}
})();

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';

/** @global CMain $APPLICATION */
$APPLICATION->SetTitle('Карта объектов');

$APPLICATION->IncludeComponent('fg:proekty.map', '', []);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
