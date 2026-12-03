<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * Шаблон просмотра поля привязки к дочернему объекту CRM
 *
 * @var array $arResult
 */

$additionalParameters = array_merge(
	(array)($arResult['additionalParameters'] ?? []),
	[
		'NAME' => $arResult['fieldName'] ?? ($arResult['userField']['FIELD_NAME'] ?? ''),
		'MULTIPLE' => $arResult['userField']['MULTIPLE'] ?? 'N',
	]
);

// Пустой VALUE не должен перекрывать значение поля из ядра
if (!empty($arResult['value']))
{
	$additionalParameters['VALUE'] = $arResult['value'];
}

print \Fg\UserField\ElementTypeCrmChild\ElementTypeCrmChild::renderView(
	(array)$arResult['userField'],
	$additionalParameters
);
