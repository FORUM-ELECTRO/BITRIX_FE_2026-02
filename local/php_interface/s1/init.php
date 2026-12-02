<?

// Подключение общих для всех скриптов констант
include_once(__DIR__ . '/init_scripts/constants.php');

// Кастомный тип пользовательского поля «Привязка к CRM (дочерняя, с фильтром)»
include_once(__DIR__ . '/init_scripts/user_fields/element_type_crm_child.php');

// Кастомный тип пользовательского поля «Адрес с картой (DaData)»
include_once(__DIR__ . '/init_scripts/user_fields/address_type_map_address_dadata.php');

// Изменение настроек пользователей при загрузке страницы. Используется для задания колонок по умолчанию в списочном представлении СП Проекты
include_once(__DIR__ . '/init_scripts/user_options/edit_user_options_on_prolog.php');

// Используется для скрытия: некоторых полей и разделов в карточках CRM, "шестерёнок" в списочных представлениях CRM, кнопки создания задач в группах
include_once(__DIR__ . '/init_scripts/ui/hide_view_elements_on_prolog.php');

// Обработка нового сообщения форума. Используется для кастомных уведомлений по комментариям БП и добавления упоминаемых в наблюдатели СП
include_once(__DIR__ . '/init_scripts/event_handlers/forum/on_after_message_add.php');

// Обработка события после добавления элемента инфоблока. Используется для авто-запуска БП по элементам Истории состояний
include_once(__DIR__ . '/init_scripts/event_handlers/iblock/on_after_iblock_element_add.php');

// Зависимые поля в СRM и Инфоблоках
include_once(__DIR__ . '/init_scripts/ui/field_dependency.php');

// Используется для: расширения select на странице элемента инфоблока, двойного ряда вкладок в СП Проекты, скрытия кнопки обсуждения в таймлайне некоторых СП, доработки для запуска БП при создании задачи в Потоках
include_once(__DIR__ . '/init_scripts/ui/change_styles_on_prolog.php');

// Обязательность заполнения реквизитов Компании CRM
include_once(__DIR__ . '/init_scripts/ui/company_requisites_required.php');

// Изменение настроек списочных представлений при загрузке страницы. Используется для изменения списочных представлений CRM через список "Настройки отображения списков"
include_once(__DIR__ . '/init_scripts/user_options/edit_user_options_list_view.php');

// Отключение всех уведомлений портала
// include_once(__DIR__ . '/init_scripts/event_handlers/im/disable_notifications.php');

// Отключение уведомлений типа: "добавил комментарий к процессу"
include_once(__DIR__ . '/init_scripts/event_handlers/im/disable_specific_notifications.php');

// Валидация длины отчета weekly с переопределением js файла
include_once(__DIR__ . '/init_scripts/ui/report_validator_on_epilog.php');

// Меню-слайдер в левом меню Битрикс24 на пункте "CRM"
// include_once(__DIR__ . '/init_scripts/crm_menu/connect_menu.php');

// Переопределение сервиса crm.service.container. Используется для проверки зависимых полей при создании/изменении СП
//include_once(__DIR__ . '/init_scripts/services/crm_service_container.php');

// Обработчик изменения описания задачи
include_once(__DIR__ . '/init_scripts/event_handlers/tasks/task_update_handler.php');

// Обработчик скрытия кнопки завершения задачи
include_once(__DIR__ . '/init_scripts/ui/task_button_hide_handler.php');

// Подмена класса диска для расширения прав на просмотр файлов в комментариях бизнес-процессов 
require_once(__DIR__ . '/override.php');

// Перехват PHP-ошибок и исключений, запись в /logs/ и вывод в админке
//include_once(__DIR__ . '/../../modules/fg.logger/include.php');


// ============================================
// ============== ПРАВКИ БД ===================
// ============================================

// Отключение уведомлений о зависших процессах для всех групп (no|bizproc|wi_locked|1 -> N) Таблица: b_im_option_state
// SQL: UPDATE b_im_option_state SET VALUE = 'N' WHERE NAME = 'no|bizproc|wi_locked|1' AND VALUE = 'Y';

// ============================================
// ============== ПРАВКИ ЯДРА =================
// ============================================

// Добавлена проверка if ($this->getEntity()->getType() === 'WF') { return true; } доступ к комментариям для всех пользователей, не только участников БП
// /bitrix/modules/forum/lib/comments/feed.php

// Увеличен лимит вывода результатов поиска с 7 до 12 (строка с for (var itemId in category.ITEMS)) 
// /bitrix/js/intranet/search_title/search.title.js

// Отключение уведомлений о зависших процессах для activity, delegate_task, wi_locked (PUSH => N)
// /bitrix/modules/bizproc/lib/integration/notifyschema.php