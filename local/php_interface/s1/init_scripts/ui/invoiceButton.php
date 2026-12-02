<?

/**
 * Регистрирует обработчик события OnEpilog ядра Битрикс.
 *
 * При каждом выполнении публичной страницы добавляет в раздел <head>
 * JavaScript-файл, отвечающий за функциональность кнопки счёта (инвойса).
 *
 * @return void
 */
AddEventHandler('main', 'OnEpilog', function() {
    /**
     * Получает глобальный объект приложения для управления HEAD-секцией.
     *
     * @var \CMain $APPLICATION
     */
    global $APPLICATION;
	$APPLICATION->AddHeadScript('/local/js/invoices/invoicesInTsrm.js');
});
