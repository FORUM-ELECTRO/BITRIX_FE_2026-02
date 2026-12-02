<?php
// Файл: /local/php_interface/s1/init_scripts/event_handlers/tasks/task_update_handler.php

AddEventHandler("tasks", "OnTaskUpdate", "MyTaskUpdateHandler");

/**
 * Отправка сообщения в чат задачи при изменении описания
 *
 * @param int $taskId идентификатор задачи
 * @param array $arFields новые поля задачи
 * @param array $arOriginalFields прежние поля задачи
 */
function MyTaskUpdateHandler($taskId, $arFields, $arOriginalFields)
{
    // Проверка изменения описания
    if (!isset($arFields['DESCRIPTION']) || !isset($arOriginalFields['DESCRIPTION'])) {
        return;
    }

    $oldDesc = trim($arOriginalFields['DESCRIPTION']);
    $newDesc = trim($arFields['DESCRIPTION']);

    if ($oldDesc === $newDesc) {
        return;
    }

    // Подключаем модули
    if (!CModule::IncludeModule('tasks') || !CModule::IncludeModule('im')) {
        return;
    }

    global $USER;
    $userId = $USER->GetID() ?: 1;

    $message = "**Изменение описания задачи**\n\n";
    $message .= "**Было:**\n" . ($oldDesc ?: '(пусто)') . "\n\n";
    $message .= "**Стало:**\n" . ($newDesc ?: '(пусто)');

    try {
        // Ищем CHAT_ID
        $chatId = null;

        // В PREV_FIELDS
        if (isset($arFields['META:PREV_FIELDS']['CHAT_ID']) && $arFields['META:PREV_FIELDS']['CHAT_ID'] > 0) {
            $chatId = $arFields['META:PREV_FIELDS']['CHAT_ID'];
        }
        // В arOriginalFields
        elseif (isset($arOriginalFields['CHAT_ID']) && $arOriginalFields['CHAT_ID'] > 0) {
            $chatId = $arOriginalFields['CHAT_ID'];
        }
        // В БД
        else {
            $taskData = \Bitrix\Tasks\Internals\TaskTable::getById($taskId)->fetch();
            if ($taskData && !empty($taskData['CHAT_ID'])) {
                $chatId = $taskData['CHAT_ID'];
            }
        }

        if (!$chatId) {
            return;
        }

        // Отправляем сообщение в чат задачи
        CIMChat::AddMessage([
            'TO_CHAT_ID' => $chatId,
            'FROM_USER_ID' => $userId,
            'MESSAGE' => $message,
            'SYSTEM' => 'N',
            'SKIP_COMMAND' => 'Y',
        ]);
    } catch (\Throwable $e) {
        \Bitrix\Main\Diag\Debug::writeToFile(
            'task_update_handler: ' . $e->getMessage(),
            __FUNCTION__,
            DEBUG_FILE_NAME
        );
    }
}
