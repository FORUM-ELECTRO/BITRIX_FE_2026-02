<?php

/**
 * «Карта объектов» в разделе «Проекты» (/page/proekty/karta_obektov/).
 *
 * Страница сама регистрирует вкладку в верхнем меню раздела «Проекты»:
 * при первом заходе любого посетителя добавляет строку в b_intranet_custom_section_page
 * и сбрасывает кэши (репозиторий секций + левое меню), чтобы вкладка появилась сразу.
 */

(static function (): void {
	if (!\Bitrix\Main\Loader::includeModule('intranet') || !\Bitrix\Main\Loader::includeModule('crm'))
	{
		return;
	}

	$pageTable = \Bitrix\Intranet\CustomSection\Entity\CustomSectionPageTable::class;

	$exists = $pageTable::getList([
		'filter' => ['=CODE' => 'karta_obektov', '=CUSTOM_SECTION_ID' => 21],
		'select' => ['ID'],
		'limit' => 1,
	])->fetch();

	if ($exists)
	{
		return;
	}

	$result = $pageTable::add([
		'CUSTOM_SECTION_ID' => 21,
		'CODE' => 'karta_obektov',
		'TITLE' => 'Карта объектов',
		'SORT' => 110,
		'MODULE_ID' => 'crm',
		'SETTINGS' => 'activity~proekty',
	]);

	if (!$result->isSuccess())
	{
		AddMessage2Log('karta_obektov: ' . implode('; ', $result->getErrorMessages()));

		return;
	}

	$locator = \Bitrix\Main\DI\ServiceLocator::getInstance();
	$locator->get('intranet.customSection.repository')->clearCache();
	$locator->get('intranet.customSection.manager')->clearLeftMenuCache();
})();

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';

/** @global CMain $APPLICATION */
$APPLICATION->SetTitle('Карта объектов');

$APPLICATION->IncludeComponent('fg:proekty.map', '', []);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
