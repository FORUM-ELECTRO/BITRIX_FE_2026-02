<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * Шаблон страницы карты объектов со списком фильтров
 *
 * @var array $arResult
 * @var CMain $APPLICATION
 */

use Bitrix\Main\Web\Json;

$e = static fn($value): string => htmlspecialcharsbx((string)$value);
$encode = static fn(array $data): string => htmlspecialcharsbx(Json::encode($data));

// Вкладки раздела Проекты выводятся в верхнем меню
$tabs = (array)($arResult['TABS'] ?? []);
if (!empty($tabs['ITEMS']))
{
	$this->SetViewTarget('above_pagetitle');
	$APPLICATION->IncludeComponent('bitrix:main.interface.buttons', '', $tabs);
	$this->EndViewTarget();
}

$total = (int)($arResult['TOTAL']['TOTAL'] ?? 0);
$withPoint = (int)($arResult['TOTAL']['WITH_POINT'] ?? 0);
$withoutPoint = (int)($arResult['TOTAL']['WITHOUT_POINT'] ?? max(0, $total - $withPoint));

$projectItems = [];
foreach ((array)($arResult['PROJECTS'] ?? []) as $project)
{
	$projectItems[] = ['v' => (int)$project['ID'], 't' => (string)$project['TITLE'], 'c' => (int)$project['CNT']];
}

$responsibleItems = [];
foreach ((array)($arResult['RESPONSIBLES'] ?? []) as $responsible)
{
	$responsibleItems[] = ['v' => (int)$responsible['ID'], 't' => (string)$responsible['NAME'], 'c' => (int)$responsible['COUNT']];
}

$regionItems = [];
foreach ((array)($arResult['REGIONS'] ?? []) as $region)
{
	$regionItems[] = ['v' => (string)$region['CODE'], 't' => (string)$region['NAME'], 'c' => (int)$region['COUNT']];
}

$cityItems = [];
$regionNames = [];
foreach ((array)($arResult['REGIONS'] ?? []) as $region)
{
	$regionNames[(string)$region['CODE']] = (string)$region['NAME'];
}

$cityNameCounts = [];
foreach ((array)($arResult['LOCALITIES'] ?? []) as $locality)
{
	$name = (string)$locality['NAME'];
	$cityNameCounts[$name] = ($cityNameCounts[$name] ?? 0) + 1;
}

foreach ((array)($arResult['LOCALITIES'] ?? []) as $locality)
{
	$name = (string)$locality['NAME'];
	$regionCode = (string)$locality['REGION_CODE'];
	$regionName = $regionNames[$regionCode] ?? '';
	$isAmbiguous = ($cityNameCounts[$name] ?? 0) > 1 && $regionName !== '';

	// Одинаковые названия городов уточняются регионом
	$isAmbiguous = ($cityNameCounts[$name] ?? 0) > 1 && $regionName !== '';

	$cityItems[] = [
		'v' => $isAmbiguous ? ($name . '|' . $regionCode) : $name,
		'n' => $name,
		't' => $isAmbiguous ? ($name . ' — ' . $regionName) : $name,
		'c' => (int)$locality['CNT'],
		'r' => $regionCode,
	];
}

$typeItems = [];
foreach ((array)($arResult['TYPES'] ?? []) as $type)
{
	$typeItems[] = ['v' => (int)$type['ID'], 't' => (string)$type['VALUE'], 'c' => (int)$type['CNT']];
}

$stageItems = [];
foreach ((array)($arResult['STAGES'] ?? []) as $stage)
{
	$stageItems[] = [
		'v' => (string)$stage['ID'],
		't' => (string)$stage['NAME'],
		'c' => (int)$stage['CNT'],
		'color' => (string)$stage['COLOR'],
	];
}
?>
<div
	class="fg-map-page"
	id="fg-map-page"
	data-role="map-page"
	data-url-detail="/page/proekty/obekty/type/164/details/#ID#/"
	data-url-project="/page/proekty/proekty_2/type/185/details/#ID#/"
	data-url-requests-list="/page/proekty/proektnye_zaprosy/"
	data-url-proposals-list="/page/proekty/proektnye_predlozheniya/"
	data-without-point="<?= $withoutPoint ?>"
>
	<button type="button" class="fg-map-filters-toggle" data-role="filters-toggle" aria-expanded="false">
		<span class="fg-map-filters-toggle__icon" aria-hidden="true"></span>
		<span class="fg-map-filters-toggle__text">Фильтры</span>
		<span class="fg-map-filters-toggle__count" data-role="filters-count" hidden>0</span>
	</button>

	<aside class="fg-map-side" data-role="side">
		<div class="fg-map-side__head">
			<div class="fg-map-side__title">Карта объектов</div>
			<div class="fg-map-side__counter" data-role="counter">
				<?= $withPoint ?> на карте
				<?php if ($withoutPoint > 0): ?>
					· <?= $withoutPoint ?> без координат
				<?php endif; ?>
			</div>
			<button type="button" class="fg-map-side__close" data-role="filters-close" aria-label="Закрыть фильтры"></button>
		</div>

		<div class="fg-map-filters">
			<div class="fg-map-field fg-map-field--search">
				<span class="fg-map-field__label">Поиск</span>
				<span class="ui-ctl ui-ctl-textbox ui-ctl-w100">
					<input
						class="ui-ctl-element"
						type="search"
						data-role="search"
						placeholder="Адрес, объект или проект"
						autocomplete="off"
						aria-label="Поиск по адресу, объекту или проекту"
					>
				</span>
			</div>

			<div class="fg-map-segment" data-role="point-mode" role="tablist" aria-label="Режим отображения">
				<button type="button" class="fg-map-segment__btn is-active" data-mode="with"
					role="tab" aria-selected="true">На карте</button>
				<button type="button" class="fg-map-segment__btn" data-mode="without"
					role="tab" aria-selected="false">
					Без координат
					<span class="fg-map-segment__badge" data-role="without-count"><?= $withoutPoint ?></span>
				</button>
			</div>

			<div class="fg-map-field">
				<span class="fg-map-field__label">Проект</span>
				<div class="fg-map-picker" data-role="project" data-placeholder="Все проекты"
					data-items="<?= $encode($projectItems) ?>"></div>
			</div>

			<div class="fg-map-field">
				<span class="fg-map-field__label">Ответственный</span>
				<div class="fg-map-picker" data-role="responsible" data-placeholder="Все ответственные"
					data-items="<?= $encode($responsibleItems) ?>"></div>
			</div>

			<div class="fg-map-field">
				<span class="fg-map-field__label">Регион</span>
				<div class="fg-map-picker" data-role="region" data-placeholder="Все регионы"
					data-items="<?= $encode($regionItems) ?>"></div>
			</div>

			<div class="fg-map-field">
				<span class="fg-map-field__label">Город</span>
				<div class="fg-map-picker" data-role="locality" data-placeholder="Все города"
					data-items="<?= $encode($cityItems) ?>"></div>
			</div>

			<div class="fg-map-field">
				<span class="fg-map-field__label">Тип объекта</span>
				<div class="fg-map-picker" data-role="type" data-multiple="1" data-placeholder="Все типы"
					data-items="<?= $encode($typeItems) ?>"></div>
			</div>

			<div class="fg-map-field">
				<span class="fg-map-field__label">Стадия</span>
				<div class="fg-map-picker" data-role="stage" data-multiple="1" data-placeholder="Все стадии"
					data-items="<?= $encode($stageItems) ?>"></div>
			</div>

			<div class="fg-map-field">
				<span class="fg-map-field__label">Сумма проекта</span>
				<div class="fg-map-range">
					<input class="ui-ctl-element fg-map-range__input" type="number" min="0" step="any"
						inputmode="decimal" placeholder="от" data-role="sum-from" aria-label="Сумма от">
					<span class="fg-map-range__sep">—</span>
					<input class="ui-ctl-element fg-map-range__input" type="number" min="0" step="any"
						inputmode="decimal" placeholder="до" data-role="sum-to" aria-label="Сумма до">
				</div>
			</div>

			<div class="fg-map-active" data-role="active" hidden></div>

			<button type="button" class="ui-btn ui-btn-light-border ui-btn-sm fg-map-reset" data-role="reset">
				Сбросить
				<span class="fg-map-reset__count" data-role="reset-count" hidden>0</span>
			</button>
		</div>

		<div class="fg-map-side__foot">
			<span class="fg-map-results" data-role="results" aria-live="polite"></span>
		</div>
	</aside>

	<div class="fg-map-canvas" data-role="map">
		<div class="fg-map-loader">Загружаем объекты…</div>

		<div class="fg-map-tools">
			<button type="button" class="fg-map-tool" data-role="fit-all" title="Показать все объекты">
				<span class="fg-map-tool__icon fg-map-tool__icon--fit" aria-hidden="true"></span>
				Показать все
			</button>
		</div>

		<div class="fg-map-legend" data-role="legend" hidden aria-label="Легенда стадий"></div>
		<div class="fg-map-notice" data-role="notice" hidden></div>
	</div>

	<aside class="fg-map-details" data-role="details" aria-hidden="true" aria-label="Карточка объекта" tabindex="-1"></aside>
</div>
