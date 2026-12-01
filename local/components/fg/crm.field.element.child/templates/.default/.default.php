<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * Рендеринг поля когда режим не передан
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

$mode = (string)($arResult['additionalParameters']['mode'] ?? '');

if ($mode === 'main.view')
{
	print \Fg\UserField\ElementTypeCrmChild\ElementTypeCrmChild::renderView(
		(array)$arResult['userField'],
		$additionalParameters
	);
}
else
{
	print \Fg\UserField\ElementTypeCrmChild\ElementTypeCrmChild::renderEdit(
		(array)$arResult['userField'],
		$additionalParameters
	);
}
