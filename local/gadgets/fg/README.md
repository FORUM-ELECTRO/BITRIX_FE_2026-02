# Гаджеты мониторинга `fg`

Общий слой: `_lib/monitor.php`. Каждый гаджет — отдельная папка с `.description.php` и `index.php`,
`index.php` вызывает `fgmon_render('<тип>')`.

## Вкладки рабочего стола (пользователь 1494)

| # | Вкладка | Гаджеты |
|---|---------|---------|
| 1 | Обзор | `mon_health`, `mon_alerts`, `mon_servers`, `mon_bp_live` |
| 2 | Серверы | `srv_load`, `srv_memory`, `srv_disk`, `srv_services`, `srv_db` |
| 3 | Порталы | `portal_status`, `portal_list`, `portal_tls` |
| 4 | Портал и БП | `bp_overview`, `bp_stuck`, `bp_tasks`, `portal_agents` |
| 5 | Сроки | `dl_tasks_overdue`, `dl_tasks_soon`, `dl_crm_activities`, `dl_crm_deals` |
| 6 | Пользователи | `usr_online`, `usr_inactive`, `usr_new`, `usr_rating` |
| 7 | Безопасность | `sec_admins`, `sec_logins`, `sec_events`, `sec_updates`, `ADMIN_SECURITY` |
| 8 | Интеграции | `int_push`, `int_mail`, `int_redis`, `int_rest`, `DADATA_LIMIT` |
| 9 | Админ-инструменты | `ADMIN_INFO`, `ADMIN_PERFMON`, `ADMIN_NETWORK`, `ADMIN_CHECKLIST`, `ADMIN_SECURITY` |
| 10 | Магазин и контент | `ADMIN_ORDERS`, `ADMIN_PRODUCTS`, `ADMIN_ORDERS_GRAPH`, `ADMIN_MARKETPALCE` |
| 11 | Сервисы | `BITRIX24`, `ADMIN_PLANNER`, `WEATHER`, `BITRIXCLOUD_MONITORING`, `RSSREADER` |
| 12 | Личное и разное | `FAVORITES`, `PROBKI`, `HTML_AREA` |

Вкладки 9–12 — штатные гаджеты Битрикс24, доступные в админском рабочем столе (AI-режим).
`FAVORITES` и `HTML_AREA` предварительно заполнены быстрыми ссылками на прод, тест, интеграцию,
CRM, задачи и админку.

## Внешние порталы

Список задаётся в `_lib/portals.php`:

- `prod` — `https://portal.forumgroup.ru/` (`10.100.4.50`);
- `test` — `https://portaltest.forumgroup.ru/` (`10.100.4.55`);
- `integration` — `http://10.100.4.60/` (`10.100.4.60`).

Проверка: HTTP GET с этого сервера, код ответа, время ответа, признаки Битрикс24 в `<title>`,
TLS-сертификат для HTTPS. Кэш — 60 секунд, TLS — 1 час. Если интеграционный портал переедет
на другой адрес или порт, поправьте `url`/`ip` в `portals.php`.

Важно: на `10.100.4.60:80` сейчас отвечает стандартная страница nginx, а не Битрикс24.
Гаджет показывает это как «не Битрикс». Продовый сертификат `portal.forumgroup.ru` истекает
05.12.2026 — это выводится как критическое событие.

## Источники данных

- Сервер: `/proc/loadavg`, `/proc/meminfo`, `/proc/uptime`, `disk_*_space`, TCP-порты.
- MySQL: `SHOW GLOBAL STATUS/VARIABLES`, `information_schema`.
- Бизнес-процессы: `b_bp_workflow_instance` (STATUS=3 — suspended), `b_bp_task`, `b_bp_workflow_template`.
- Задачи и CRM: `b_tasks`, `b_crm_act`, `b_crm_deal`, `b_crm_lead`.
- Пользователи: `b_user`, `b_user_group`.
- Безопасность: `b_event_log`, `b_security_sitecheck`, `b_option` (обновления).
- Интеграции: `b_mail_mailbox`, `b_mail_message`, `b_rest_app`, `b_rest_app_log`,
  `b_option` (pull, ikigai.defaultmail), Redis `INFO`.

## Конфиги, из которых берутся адреса

- `portaltest.forumgroup.ru` / `10.100.4.55` — `main.server_name` + `/etc/hosts`.
- `portal.forumgroup.ru` / `10.100.4.50` — DNS + `b_lang.SERVER_NAME`.
- `10.100.4.60` — интеграционный сервер (проверяется по IP).
- `sitemanager` на `localhost` — секция `connections` в `bitrix/.settings.php`.
- `rtc-cloud.bitrix24.tech` — `pull.shared_server_address`.
- `imap.forumgroup.ru` — `ikigai.defaultmail.SERVER_HOST`.
- `127.0.0.1:6379` — Redis.

## Кэш

Данные кэшируются через `Bitrix\Main\Data\Cache` в namespace `/fgmon`:
сервер — 30 с, порты/БД/Redis/порталы — 60 с, TLS — 3600 с, остальное — 120–180 с.

## Доступ

Все новые гаджеты проверяют `$USER->IsAdmin()` и не выводят данные остальным.
