<?
/**
 * Подключение скрипта кнопки меню CRM
 */
AddEventHandler('main', 'OnEpilog', function() {
    /** @var CMain $APPLICATION */
    global $APPLICATION;
    $APPLICATION->AddHeadScript('/local/php_interface/s1/init_scripts/crm_menu/menu_button.js');
});
