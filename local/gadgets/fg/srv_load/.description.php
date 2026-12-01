<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

$arDescription = [
	'NAME' => 'Нагрузка CPU',
	'DESCRIPTION' => 'Load average, количество ядер и uptime сервера.',
	'ICON' => '',
	'GROUP' => ['ID' => 'admin_services'],
	'NOPARAMS' => 'Y',
	'AI_ONLY' => true,
];
