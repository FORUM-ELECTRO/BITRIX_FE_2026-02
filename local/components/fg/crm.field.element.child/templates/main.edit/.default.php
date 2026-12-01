<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * Шаблон редактирования поля привязки к дочернему объекту CRM
 *
 * @var array $arResult
 */

$additionalParameters = array_merge(
	(array)($arResult['additionalParameters'] ?? []),
	[
		'NAME' => $arResult['fieldName'] ?? ($arResult['userField']['FIELD_NAME'] ?? ''),
		'VALUE' => $arResult['value'] ?? [],
		'MULTIPLE' => $arResult['userField']['MULTIPLE'] ?? 'N',
	]
);

print \Fg\UserField\ElementTypeCrmChild\ElementTypeCrmChild::renderEdit(
	(array)$arResult['userField'],
	$additionalParameters
);
