<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use Fg\Meetings\Model\MeetingTable;

/**
 * Список встреч сотрудников за текущий месяц
 */
class FgMeetingsListComponent extends \CBitrixComponent
{
    /**
     * Сбор пользователей встреч и подготовка данных шаблона
     */
    public function executeComponent(): void
    {
        if (!Loader::includeModule('fg.meetings')) {
            ShowError('Модуль fg.meetings не установлен');
            return;
        }

        $userIds = $this->getUserIds();
        if (empty($userIds)) {
            $this->arResult['EMPTY'] = true;
            $this->includeComponentTemplate();
            return;
        }

        $this->arResult['USERS'] = $this->getUsers($userIds);
        $this->arResult['EVENTS'] = $this->getEvents($userIds);
        $this->arResult['DAYS'] = $this->getDays();

        $this->includeComponentTemplate();
    }

    /**
     * Получение идентификаторов сотрудников у которых есть встречи
     *
     * @return array<int, int>
     */
    private function getUserIds(): array
    {
        $ids = [];
        $result = MeetingTable::query()
            ->setSelect(['USER_ID'])
            ->setGroup(['USER_ID'])
            ->exec();

        while ($row = $result->fetch()) {
            $ids[] = (int)$row['USER_ID'];
        }

        return $ids;
    }

    /**
     * Получение сотрудников по идентификаторам
     *
     * @param array<int, int> $userIds
     * @return array<int, array<string, mixed>>
     */
    private function getUsers(array $userIds): array
    {
        return UserTable::query()
            ->setSelect(['ID', 'NAME', 'LAST_NAME', 'PERSONAL_PHOTO'])
            ->whereIn('ID', $userIds)
            ->exec()
            ->fetchAll();
    }

    /**
     * Получение встреч сотрудников сгруппированных по пользователю
     *
     * @param array<int, int> $userIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function getEvents(array $userIds): array
{
    $dateFrom = new \Bitrix\Main\Type\DateTime(date('d.m.Y 00:00:00', strtotime(date('Y-m-01'))));
    $dateTo = new \Bitrix\Main\Type\DateTime(date('d.m.Y 23:59:59', strtotime(date('Y-m-t'))));

    $events = MeetingTable::query()
        ->setSelect(['ID', 'USER_ID', 'DATE_START', 'DATE_END', 'TYPE', 'REASON'])
        ->whereIn('USER_ID', $userIds)
        ->where('DATE_START', '>=', $dateFrom)
        ->where('DATE_START', '<=', $dateTo)
        ->exec()
        ->fetchAll();

    $result = [];
    foreach ($events as $event) {
        $result[$event['USER_ID']][] = $event;
    }

    return $result;
}

    /**
     * Построение дней текущего месяца с признаками сегодняшнего и выходного
     *
     * @return array<int, array<string, mixed>>
     */
    private function getDays(): array
    {
        $days = [];
        $daysInMonth = date('t');
        $today = (int)date('j');
        $weekdays = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $timestamp = strtotime(date('Y-m-') . sprintf('%02d', $day));
            $days[] = [
                'day' => $day,
                'weekday' => $weekdays[date('N', $timestamp) - 1],
                'isToday' => $day == $today,
                'isWeekend' => in_array(date('N', $timestamp), [6, 7]),
                'timestamp' => $timestamp,
            ];
        }

        return $days;
    }
}