<?php

require($_SERVER['DOCUMENT_ROOT'].'/bitrix/header.php');
$APPLICATION->SetTitle("");

/** @var \CMain $APPLICATION */

$APPLICATION->includeComponent(
	'bitrix:intranet.customsection',
	''
);

require($_SERVER['DOCUMENT_ROOT'].'/bitrix/footer.php');