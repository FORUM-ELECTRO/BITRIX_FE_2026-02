<?php

if(!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true) die();

use Fg\UserField\AddressTypeMapAddressDaData\AddressTypeMapAddressDaData;

/**
 * Формирование строки адреса для публичного вывода
 *
 * @var array $arParams
 * @var array $arResult
 */
$text = '';
$first = true;
$hideCoordinates = !empty($arParams['additionalParameters']['hideCoordinates']);

foreach($arResult['value'] as $value)
{
	if($value == '')
	{
		continue;
	}

	$fields = AddressTypeMapAddressDaData::getAddressFieldsByValue($value);

	if(!is_array($fields))
	{
		continue;
	}

	$descr = AddressTypeMapAddressDaData::getFullAddressText($fields);

	if($descr == '')
	{
		continue;
	}

	if(!$first)
	{
		$text .= ', ';
	}

	$first = false;

	$lat = (string)($fields['latitude'] ?? '');
	$lon = (string)($fields['longitude'] ?? '');

	$text .= (
		!$hideCoordinates && $lat !== '' && $lon !== ''
			? sprintf('%s (%s, %s)', $descr, $lat, $lon)
			: $descr
	);
}

$arResult['value'] = $text;
