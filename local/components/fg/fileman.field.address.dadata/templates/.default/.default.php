<?php

if(!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true) die();

use Bitrix\Main\Text\HtmlFilter;

/**
 * Вывод текстовых значений адреса построчно
 *
 * @var array $arResult
 */

$isFirst = true;
foreach($arResult['value'] as $value)
{
	if(!$isFirst)
	{
		print '<br>';
	}
	$isFirst = false;
	// Экранирование защищает от XSS: значение поля может содержать HTML из внешних источников
	print (!empty($value) ? HtmlFilter::encode($value) : '');
}
