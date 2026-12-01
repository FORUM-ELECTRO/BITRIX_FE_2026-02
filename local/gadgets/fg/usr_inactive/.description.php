<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

$arDescription = [
	'NAME' => 'Неактивные сотрудники',
	'DESCRIPTION' => 'Активные учётки без входа 30 и 90 дней.',
	'ICON' => '',
	'GROUP' => ['ID' => 'admin_statistics'],
	'NOPARAMS' => 'Y',
	'AI_ONLY' => true,
];
