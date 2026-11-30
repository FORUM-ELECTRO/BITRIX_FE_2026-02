<?php

/**
 * Обновление статистики гаджета лимит API Dadata
 * AJAX POST возвращает JSON, GET обновляет данные и возвращает пользователя
 */

define('NO_KEEP_STATISTIC', true);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Web\Json;

global $USER;

$isPost = mb_strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
// POST это AJAX-обновление, GET обычный переход по ссылке
$isJson = $isPost;

$respond = static function (string $html, string $error = '', int $updatedAt = 0, bool $json = false, $balance = null): void
{
	if ($json)
	{
		header('Content-Type: application/json; charset=' . LANG_CHARSET);
		echo Json::encode([
			'html' => $html,
			'error' => $error,
			'updatedAt' => $updatedAt,
			'balance' => $balance,
		]);
	}
	else
	{
		echo $html;
	}

	die();
};

$fail = static function (string $message) use ($isJson, $respond): void
{
	if ($isJson)
	{
		$respond('', $message, 0, true);
	}

	$respond('<div style="padding:8px; color:#a00;">' . htmlspecialcharsbx($message) . '</div>');
};

if (!$USER->IsAdmin())
{
	$fail('Недостаточно прав');
}

if (!check_bitrix_sessid())
{
	$fail('Сессия истекла, обновите страницу');
}

require __DIR__ . '/stat.php';

$data = fgDadataLimitFetch(true);

if ($isJson)
{
	$respond(
		fgDadataLimitRender($data),
		(string)$data['error'],
		(int)$data['statUpdatedAt'],
		true,
		$data['balance']
	);
}

$back = (string)($_REQUEST['backurl'] ?? '');
if ($back === '' || $back[0] !== '/' || strpos($back, '//') === 0)
{
	$back = (string)($_SERVER['HTTP_REFERER'] ?? '');
}

$backHost = $back !== '' ? (string)parse_url($back, PHP_URL_HOST) : '';
$currentHost = (string)($_SERVER['HTTP_HOST'] ?? '');

if ($back === '' || ($backHost !== '' && $currentHost !== '' && strcasecmp($backHost, $currentHost) !== 0))
{
	$back = '/';
}

LocalRedirect($back);
