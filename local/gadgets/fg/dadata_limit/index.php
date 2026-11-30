<?php

/**
 * Гаджет лимит API Dadata
 * Показывает остатки по сервисам, баланс и графики
 */

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

require_once __DIR__ . '/stat.php';

global $USER;

if (!$USER->IsAdmin())
{
	return;
}

$config = fgDadataLimitConfig();

echo fgDadataLimitCss();

if ($config['apiKey'] === '')
{
	echo '<div class="fgddl"><div class="fgddl-alert">API-ключ Dadata не задан. Укажите его в файле <b>local/gadgets/fg/dadata_limit/config.php</b>.</div></div>';

	return;
}

$data = fgDadataLimitFetch(false);
$containerId = 'fg-ddl-' . mb_substr(md5(uniqid('', true)), 0, 6);
$GLOBALS['fgDadataLimitPageUrl'] = (string)($_SERVER['REQUEST_URI'] ?? '');
?>

<div id="<?= htmlspecialcharsbx($containerId) ?>" data-fg-ddl="Y"><?= fgDadataLimitRender($data) ?></div>
