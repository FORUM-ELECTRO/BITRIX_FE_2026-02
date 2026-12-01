<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

$arDescription = [
	'NAME' => 'Службы и порты',
	'DESCRIPTION' => 'Проверка TCP-портов веб-сервера, MySQL, Redis и Push/Pull.',
	'ICON' => '',
	'GROUP' => ['ID' => 'admin_services'],
	'NOPARAMS' => 'Y',
	'AI_ONLY' => true,
];
