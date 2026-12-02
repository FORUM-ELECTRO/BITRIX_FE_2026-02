<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Text\HtmlFilter;
use Fg\UserField\AddressTypeMapAddressDaData\AddressTypeMapAddressDaData;

/**
 * Вывод адреса текстом на публичной странице
 *
 * @var array $arResult
 */

$values = $arResult['value'] ?? [];
if (!is_array($values))
{
	$values = [$values];
}

$parts = [];
$thumbUrl = '';
foreach ($values as $value)
{
	$text = AddressTypeMapAddressDaData::textFromValue($value);
	if ($text === '')
	{
		continue;
	}

	$parts[] = HtmlFilter::encode($text);

	if ($thumbUrl === '')
	{
		$thumbUrl = AddressTypeMapAddressDaData::thumbUrlFromValue($value);
	}
}

if ($thumbUrl !== '')
{
	print '<span class="fg-map-thumb" style="background-image:url(&quot;' . HtmlFilter::encode($thumbUrl) . '&quot;)"></span>';
}

print implode(' / ', $parts);
