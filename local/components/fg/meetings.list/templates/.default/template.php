<?php if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die(); ?>

<?php
/**
 * Вывод сетки встреч сотрудников по дням месяца
 *
 * @var array $arResult
 */
?>

<?php if (!empty($arResult['EMPTY'])): ?>
    <div class="planner-empty-state">Нет данных</div>
    <?php return; ?>
<?php endif; ?>

<style>
    .planner-wrapper { font-family: 'Segoe UI', Arial, sans-serif; margin: 20px 0; overflow-x: auto; }
    .planner-header, .planner-row { display: flex; border-bottom: 1px solid #f1f3f5; }
    .planner-header { background: #f8f9fa; font-weight: 600; border-bottom: 2px solid #e9ecef; }
    .planner-cell { flex: 1; min-width: 30px; padding: 6px 2px; text-align: center; font-size: 12px; border-right: 1px solid #f1f3f5; min-height: 48px; }
    .planner-user { min-width: 200px; flex: 0 0 200px; padding: 6px 12px; border-right: 2px solid #e9ecef; display: flex; align-items: center; gap: 10px; }
    .planner-user a { color: #1e2a3a; text-decoration: none; display: flex; align-items: center; gap: 8px; }
    .planner-user a:hover { color: #0066c0; }
    .planner-user .avatar { width: 32px; height: 32px; border-radius: 50%; background: #e9ecef; overflow: hidden; display: flex; align-items: center; justify-content: center; font-weight: 600; color: #495057; font-size: 14px; flex-shrink: 0; }
    .planner-user .avatar img { width: 100%; height: 100%; object-fit: cover; }
    .planner-cell.weekend { background: #fcfcfc; }
    .planner-cell.today { background: #fff9e6; border-bottom: 2px solid #ffc107; }
    .day-number { font-weight: 700; font-size: 15px; display: block; }
    .day-weekday { font-size: 10px; color: #868e96; display: block; }
    .planner-event { background: #3498db; color: white; font-size: 10px; padding: 2px 4px; border-radius: 3px; margin: 1px 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; cursor: pointer; display: block; width: 100%; box-sizing: border-box; text-align: left; }
    .planner-event.other { background: #f39c12; }
    .planner-event.vacation { background: #2ecc71; }
    .planner-event.sick { background: #e74c3c; }
    .planner-empty-state { padding: 40px; text-align: center; color: #888; }
</style>

<div class="planner-wrapper">
    <div class="planner-header">
        <div class="planner-user">Сотрудники</div>
        <?php foreach ($arResult['DAYS'] as $day): ?>
            <div class="planner-cell <?= $day['isToday'] ? 'today' : '' ?> <?= $day['isWeekend'] ? 'weekend' : '' ?>">
                <span class="day-weekday"><?= $day['weekday'] ?></span>
                <span class="day-number"><?= $day['day'] ?></span>
            </div>
        <?php endforeach; ?>
    </div>

    <?php foreach ($arResult['USERS'] as $user): ?>
        <?php
        $userId = $user['ID'];
        $userEvents = $arResult['EVENTS'][$userId] ?? [];
        $photo = $user['PERSONAL_PHOTO'] ? CFile::GetPath($user['PERSONAL_PHOTO']) : '';
        $initials = mb_substr($user['NAME'], 0, 1) . mb_substr($user['LAST_NAME'], 0, 1);
        $fullName = $user['NAME'] . ' ' . $user['LAST_NAME'];
        ?>
        <div class="planner-row">
            <div class="planner-user">
                <a href="/company/personal/user/<?= $userId ?>/" target="_blank">
                    <span class="avatar">
                        <?php if ($photo): ?>
                            <img src="<?= htmlspecialcharsbx($photo) ?>" alt="">
                        <?php else: ?>
                            <?= htmlspecialcharsbx($initials) ?>
                        <?php endif; ?>
                    </span>
                    <?= htmlspecialcharsbx($fullName) ?>
                </a>
            </div>

            <?php foreach ($arResult['DAYS'] as $day): ?>
                <?php
                $dayDate = date('Y-m-d', $day['timestamp']);
                $dayEvents = array_filter($userEvents, function($e) use ($dayDate) {
                    return date('Y-m-d', strtotime($e['DATE_START'])) == $dayDate;
                });
                ?>
                <div class="planner-cell <?= $day['isToday'] ? 'today' : '' ?> <?= $day['isWeekend'] ? 'weekend' : '' ?>">
                    <?php foreach ($dayEvents as $event): 
                        $type = $event['TYPE'] ?? '';
                        $cssClass = 'planner-event';
                        if (mb_stripos($type, 'отпуск') !== false) $cssClass .= ' vacation';
                        elseif (mb_stripos($type, 'больнич') !== false) $cssClass .= ' sick';
                        elseif (!empty($type)) $cssClass .= ' other';
                    ?>
                        <div class="<?= $cssClass ?>" title="<?= htmlspecialcharsbx($type . ($event['REASON'] ? ': ' . $event['REASON'] : '')) ?>">
                            <?= date('H:i', strtotime($event['DATE_START'])) ?> — <?= date('H:i', strtotime($event['DATE_END'])) ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</div>