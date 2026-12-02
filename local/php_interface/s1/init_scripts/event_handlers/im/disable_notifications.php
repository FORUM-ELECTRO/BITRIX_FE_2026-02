<?

AddEventHandler("im", "OnBeforeMessageNotifyAdd", "disable_notifications");

/**
 * Отключение системных уведомлений мессенджера
 *
 * @param array $arFields поля уведомления
 * @return bool|void
 */
function disable_notifications($arFields)
{
	if ($arFields['MESSAGE_TYPE'] == 'S') {
		return false;
	}

}

?>