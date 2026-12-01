<?php

use Fg\UserField\AddressTypeMapAddressDaData\AddressTypeMapAddressDaData;
use Bitrix\Main\Text\HtmlFilter;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * Шаблон просмотра поля адреса с картой
 *
 * @var MapAddressUfComponent $component
 * @var array $arResult
 */

$isLocationIncluded = \Bitrix\Main\Loader::includeModule('location');

// Печать и отсутствие модуля location дают только текст адреса
if (($arResult['additionalParameters']['printable'] ?? false) || !$isLocationIncluded)
{
	?>
	<span class="fields address field-wrap">
	<?php
	foreach ($arResult['value'] as $value)
	{
		$thumbUrl = AddressTypeMapAddressDaData::thumbUrlFromValue($value);
		if ($thumbUrl !== '')
		{
			?>
			<span class="fg-map-thumb" style="background-image:url(&quot;<?= HtmlFilter::encode($thumbUrl) ?>&quot;)"></span>
			<?php
		}
		?>
		<span class="fields address field-item">
			<?= HtmlFilter::encode(AddressTypeMapAddressDaData::textFromValue($value)) ?>
		</span>
		<?php
	}
	?>
	</span>
	<?php

	return;
}

AddressTypeMapAddressDaData::loadAssets();

$randString = $this->randString();
if ($component->isAjaxRequest())
{
	$randString .= time();
}

$wrapperId = 'address-wrapper-' . $arResult['userField']['ID'] . '_' . $randString;
?>

<span class="fields address field-wrap" id="<?= $wrapperId ?>">
<?php foreach ($arResult['value'] as $value): ?>
	<?php if (!$value) { continue; } ?>
	<span class="fields address field-item">
		<?php
		$thumbUrl = AddressTypeMapAddressDaData::thumbUrlFromValue($value);
		if ($thumbUrl !== '')
		{
			?>
			<span class="fg-map-thumb"
				title="<?= HtmlFilter::encode(AddressTypeMapAddressDaData::textFromValue($value)) ?>"
				style="background-image:url(&quot;<?= HtmlFilter::encode($thumbUrl) ?>&quot;)"></span>
			<?php
		}
		else
		{
			// Без координат карта не рисуется
			?>
			<span class="fg-map-thumb fg-map-thumb--empty" title="Точка на карте не указана">
				<span class="fg-map-thumb__note">Точка на карте не указана</span>
			</span>
			<?php
		}
		print HtmlFilter::encode(AddressTypeMapAddressDaData::textFromValue($value));
		?>
	</span>
<?php endforeach; ?>
	<div class="map-address-view-map"></div>
</span>

<script>
	BX.ready(function ()
	{
		var addressData = <?= CUtil::PhpToJSObject($arResult['value']) ?>;
		var wrapperId = <?= CUtil::PhpToJSObject($wrapperId) ?>;

		BX.Fg.AddressTypeMapAddressDaData.initView({
			wrapperId: wrapperId,
			addressData: addressData
		});
	});
</script>
