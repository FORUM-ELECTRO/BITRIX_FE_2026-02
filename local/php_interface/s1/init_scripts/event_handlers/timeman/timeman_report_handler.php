<?php

use Bitrix\Main\EventManager;

EventManager::getInstance()->addEventHandler(
    'timeman',
    'OnAfterTMEntryUpdate',
    'TimemanReportHandler::onAfterTMEntryUpdate'
);

/**
 * Обработчик события обновления рабочего дня
 */
class TimemanReportHandler
{
    /**
     * Логирование завершения рабочего дня
     *
     * @param array $arFields поля записи рабочего времени
     */
    public static function onAfterTMEntryUpdate(array $arFields): void
    {
        // Пишем в отдельный файл в /logs
        $logFile = $_SERVER['DOCUMENT_ROOT'] . '/logs/test_timeman.log';

        // Простейшая проверка
        if (!isset($arFields['STATUS']) || $arFields['STATUS'] !== 'CLOSED') {
            return;
        }

        file_put_contents(
            $logFile,
            date('Y-m-d H:i:s') . " Завершение дня! USER_ID=" . (int)$arFields['USER_ID'] . "\n",
            FILE_APPEND
        );
    }
}
