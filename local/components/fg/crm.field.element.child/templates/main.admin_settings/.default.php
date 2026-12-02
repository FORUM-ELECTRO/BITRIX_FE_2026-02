<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Fg\UserField\ElementTypeCrmChild\ElementTypeCrmChild;

/**
 * Вывод настроек типа пользовательского поля
 *
 * @var array $arResult
 */

$name = (string)($arResult['additionalParameters']['NAME'] ?? 'settings');

echo ElementTypeCrmChild::renderSettingsRows((array)$arResult['userField'], $name);
