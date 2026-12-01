<?php

use Fg\UserField\AddressTypeMapAddressDaData\AddressTypeMapAddressDaData;

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die();
}

if (!\Bitrix\Main\Loader::includeModule('location'))
{
	return;
}

/**
 * Преобразование сохранённых значений поля в набор адресных полей
 *
 * @var array $arResult
 */
foreach($arResult['value'] as $key => $value)
{
	if($value)
	{
		$arResult['value'][$key] = AddressTypeMapAddressDaData::getAddressFieldsByValue($value);
	}
}
