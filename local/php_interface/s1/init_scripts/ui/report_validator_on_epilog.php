<?php
/**
 * Подключение скрипта проверки длины отчёта
 */
\Bitrix\Main\Page\Asset::getInstance()->addJs('/local/js/report-validator/report-validator.js?v=' . time());