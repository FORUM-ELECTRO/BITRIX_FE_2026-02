<?php

if(!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();

use Bitrix\Main\Text\HtmlFilter;

/**
 * Шаблон редактирования поля адреса в форме карточки
 *
 * @var MapAddressUfComponent $component
 * @var array $arResult
 * @var array $arParams
 */

$isLocationIncluded = \Bitrix\Main\Loader::includeModule('location');
if (!$isLocationIncluded)
{
	echo '<div>' . $component->getLocationModuleMessage() . '</div>';
	return;
}

\Fg\UserField\AddressTypeMapAddressDaData\AddressTypeMapAddressDaData::loadAssets();

$component = $this->getComponent();
$userField = $arResult['userField'];

$randString = $this->randString();
if ($component->isAjaxRequest())
{
	$randString .= time();
}

$controlId = HtmlFilter::encode($userField['FIELD_NAME']) . '_' . $randString;
?>
<div id="<?= $controlId ?>"></div>

<script>
	BX.ready(function ()
	{
		var addressData = <?= CUtil::PhpToJSObject($arResult['value']) ?>;
		var wrapperId = <?= CUtil::PhpToJSObject($controlId) ?>;
		var fieldName = <?= CUtil::PhpToJSObject($userField['FIELD_NAME']) ?>;
		var fieldFormName = <?= CUtil::PhpToJSObject($arResult['fieldName']) ?>;
		var isMultiple = <?= $userField['MULTIPLE'] === 'Y' ? 'true' : 'false' ?>;

		BX.Fg.AddressTypeMapAddressDaData.init({
			wrapperId: wrapperId,
			addressData: addressData,
			fieldName: fieldName,
			fieldFormName: fieldFormName,
			isMultiple: isMultiple
		});
	});
</script>
