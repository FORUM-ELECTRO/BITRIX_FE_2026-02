<?php

/**
 * "Карта объектов" в разделе "Проекты" /page/proekty/karta_obektov/.
 *
 * Вкладка в верхнем меню раздела появляется из строки b_intranet_custom_section_page,
 * страница — этот файл: физический путь перехватывает URL раньше роутинга раздела.
 */

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';

/** @global CMain $APPLICATION */
$APPLICATION->SetTitle('Карта объектов');

$APPLICATION->IncludeComponent('fg:proekty.map', '', []);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
