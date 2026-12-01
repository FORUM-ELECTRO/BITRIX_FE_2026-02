<?php

/**
 * Список внешних порталов для гаджетов «Порталы».
 * Меняйте URL/имена здесь — гаджеты подхватят автоматически.
 */

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

return [
	'prod' => [
		'name' => 'Продовый портал',
		'url' => 'https://portal.forumgroup.ru/',
		'ip' => '10.100.4.50',
		'expect_bitrix' => true,
		'timeout' => 5,
	],
	'test' => [
		'name' => 'Тестовый портал',
		'url' => 'https://portaltest.forumgroup.ru/',
		'ip' => '10.100.4.55',
		'expect_bitrix' => true,
		'timeout' => 5,
	],
	'integration' => [
		'name' => 'Интеграционный сервер',
		'url' => 'http://10.100.4.60/',
		'ip' => '10.100.4.60',
		'expect_bitrix' => true,
		'timeout' => 5,
	],
];
