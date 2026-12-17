<?php

declare(strict_types=1);

namespace Fg\UserField\ElementTypeCrmChild;

use Bitrix\Crm\UserField\Types\ElementType;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\Web\Json;
use CUserTypeManager;

/**
 * Тип поля привязка к дочерним элементам CRM с фильтром по родителю
 */
final class ElementTypeCrmChild extends ElementType
{
	public const USER_TYPE_ID = 'crm_child';

	public const RENDER_COMPONENT = 'fg:crm.field.element.child';

	public const FIELD_DIR = '/local/php_interface/s1/lib/UserField/ElementTypeCrmChild';

	/**
	 * Получение описания типа поля с компонентом рендера
	 *
	 * @return array<string, mixed>
	 */
	public static function getUserTypeDescription(): array
	{
		$description = parent::getUserTypeDescription();
		$description['RENDER_COMPONENT'] = self::RENDER_COMPONENT;

		return $description;
	}

	/**
	 * Получение названия и базового типа поля
	 *
	 * @return array<string, mixed>
	 */
	public static function getDescription(): array
	{
		return [
			'DESCRIPTION' => 'Привязка к CRM (дочерняя, с фильтром)',
			'BASE_TYPE' => CUserTypeManager::BASE_TYPE_STRING,
		];
	}

	/**
	 * Приведение настроек поля к виду с выбранными родителями
	 *
	 * @param array<string, mixed> $userField описание поля
	 * @return array<string, mixed>
	 */
	public static function prepareSettings(array $userField): array
	{
		$settings = parent::prepareSettings($userField);

		$raw = is_array($userField['SETTINGS'] ?? null) ? $userField['SETTINGS'] : [];

		foreach ($raw as $key => $value)
		{
			if (is_string($key) && str_starts_with($key, 'CHILD_PARENT_DYNAMIC_') && $value === 'Y')
			{
				$settings[$key] = 'Y';
			}
		}

		foreach (($raw['CHILD_PARENT'] ?? []) as $key => $value)
		{
			if (is_string($key) && str_starts_with($key, 'DYNAMIC_') && $value === 'Y')
			{
				$settings['CHILD_PARENT_DYNAMIC_' . substr($key, strlen('DYNAMIC_'))] = 'Y';
			}
		}

		return $settings;
	}

	/**
	 * Рендеринг поля в режиме редактирования
	 *
	 * @param array<string, mixed> $userField описание поля
	 * @param array<string, mixed>|null $additionalParameters дополнительные параметры
	 */
	public static function renderEdit(array $userField, ?array $additionalParameters = []): string
	{
		$settings = is_array($userField['SETTINGS'] ?? null) ? $userField['SETTINGS'] : [];
		$entityTypeId = self::getFirstDynamicTypeId($settings);
		$parentTypeId = self::getFirstParentTypeId($settings);

		if ($entityTypeId <= 0)
		{
			return '<span style="color:#a00;">Не выбран «Доступный» смарт-процесс</span>';
		}

		$name = (string)($additionalParameters['NAME'] ?? ($userField['FIELD_NAME'] ?? ''));
		$multiple = (($userField['MULTIPLE'] ?? 'N') === 'Y');
		$values = self::normalizeValues($additionalParameters['VALUE'] ?? ($userField['VALUE'] ?? ''));

		$abbr = (string)\CCrmOwnerTypeAbbr::ResolveByTypeID($entityTypeId);
		$controlId = 'crmchild_' . substr(md5($name . '|' . $entityTypeId), 0, 10);

		$items = self::resolveDisplayItems($userField, $additionalParameters, $entityTypeId);

		// Самовосстановление значения: связи есть, а сохранённое значение поля пустое
		// (так бывает у карточек, где выбор писался старым багом). Иначе в просмотре
		// CRM вообще не запрашивает поле и показывает «не заполнено».
		if ($values === [] && $items !== [])
		{
			$ownerTypeId = self::resolveOwnerTypeId($userField);
			$ownerId = self::resolveOwnerId($userField, $additionalParameters);
			$fieldName = (string)($userField['FIELD_NAME'] ?? $name);

			if ($ownerTypeId > 0 && $ownerId > 0 && $fieldName !== '')
			{
				$itemValues = [];
				foreach ($items as $item)
				{
					if (!empty($item['value']))
					{
						$itemValues[] = (string)$item['value'];
					}
				}

				if ($itemValues !== [])
				{
					try
					{
						(new \Fg\UserField\ElementTypeCrmChild\ChildItemService())
							->saveValue($ownerTypeId, $ownerId, $fieldName, $itemValues);
						$values = $itemValues;
					}
					catch (\Throwable $e)
					{
					}
				}
			}
		}

		// Удалять значения можно только у ещё не сохранённой карточки
		$entityValueId = (int)($additionalParameters['ENTITY_VALUE_ID'] ?? ($userField['ENTITY_VALUE_ID'] ?? 0));
		$canRemove = ($entityValueId <= 0);

		$config = [
			'entityTypeId' => $entityTypeId,
			'parentTypeId' => $parentTypeId,
			'abbr' => $abbr,
			'multiple' => $multiple,
			'fieldName' => $name,
			'createUrl' => self::resolveCreateUrl($entityTypeId),
			'canRemove' => $canRemove,
			'items' => $items,
		];

		\Bitrix\Main\Page\Asset::getInstance()->addCss('/bitrix/js/crm/css/crm.css');
		\Bitrix\Main\Page\Asset::getInstance()->addCss('/bitrix/components/bitrix/ui.tile.selector/templates/.default/style.css');
		\Bitrix\Main\UI\Extension::load('fg.elementtypecrmchild');

		$html = '<div class="fg-crmchild" id="' . htmlspecialcharsbx($controlId) . '"'
			. ' data-fg-crmchild="1"'
			. ' data-config="' . htmlspecialcharsbx(Json::encode($config)) . '">';

		$html .= '<div class="fg-crmchild__values' . ($items === [] ? ' fg-crmchild__values--empty' : '') . '" data-role="control">'
			. self::buildValuesHtml($items, $canRemove, false) . '</div>';
		$html .= '<div class="fg-crmchild__inputs" data-role="inputs">'
			. self::buildInputsHtml($name, $items, $multiple) . '</div>';
		// Кнопка выбора в штатной обёртке ui.tile.selector
		$html .= '<span class="ui-tile-selector-selector-wrap fg-crmchild__picker">'
			. '<span class="ui-tile-selector-selector">'
			. '<span class="ui-tile-selector-select-container" data-role="select">'
			. '<span class="ui-tile-selector-select">Выбрать</span>'
			. '</span>'
			. '</span>'
			. '</span>';
		$html .= '</div>';

		// Версия по mtime, иначе браузер держит старый script.js из кэша
		$scriptPath = $_SERVER['DOCUMENT_ROOT'] . '/local/js/fg/elementtypecrmchild/script.js';
		$scriptVersion = is_file($scriptPath) ? (string)filemtime($scriptPath) : '1';
		$html .= '<script src="/local/js/fg/elementtypecrmchild/script.js?v=' . $scriptVersion . '"></script>';

		return $html;
	}

	/**
	 * Рендеринг строк настроек поля в конфигураторе
	 *
	 * @param array<string, mixed> $userField описание поля
	 * @param string $name имя поля настроек
	 */
	public static function renderSettingsRows(array $userField, string $name): string
	{
		$settings = is_array($userField['SETTINGS'] ?? null) ? $userField['SETTINGS'] : [];

		$possible = \Bitrix\Crm\UserField\Types\ElementType::getPossibleEntityTypes();

		$html = '<tr valign="top"><td>Доступная сущность:</td><td>';
		$isFirst = true;
		foreach ($possible as $entityType => $title)
		{
			if (!$isFirst)
			{
				$html .= '<br />';
			}
			$isFirst = false;
			$checked = (($settings[$entityType] ?? '') === 'Y') ? ' checked="checked"' : '';
			$html .= '<input type="checkbox" name="' . HtmlFilter::encode($name) . '[' . HtmlFilter::encode($entityType) . ']" value="Y"' . $checked . '> '
				. HtmlFilter::encode($title);
		}
		$html .= '</td></tr>';

		$html .= '<tr valign="top"><td>Фильтруемый элемент CRM:</td><td>';
		$isFirst = true;
		foreach (self::getDynamicTypes() as $entityTypeId => $title)
		{
			if (!$isFirst)
			{
				$html .= '<br />';
			}
			$isFirst = false;
			$checked = (($settings['CHILD_PARENT_DYNAMIC_' . $entityTypeId] ?? '') === 'Y') ? ' checked="checked"' : '';
			$html .= '<input type="checkbox" name="' . HtmlFilter::encode($name) . '[CHILD_PARENT_DYNAMIC_' . (int)$entityTypeId . ']" value="Y"' . $checked . '> '
				. HtmlFilter::encode($title);
		}
		$html .= '</td></tr>';

		return $html;
	}

	/**
	 * Рендеринг поля в режиме просмотра
	 *
	 * @param array<string, mixed> $userField описание поля
	 * @param array<string, mixed>|null $additionalParameters дополнительные параметры
	 */
	public static function renderView(array $userField, ?array $additionalParameters = []): string
	{
		$settings = is_array($userField['SETTINGS'] ?? null) ? $userField['SETTINGS'] : [];
		$entityTypeId = self::getFirstDynamicTypeId($settings);
		$values = self::normalizeValues($additionalParameters['VALUE'] ?? ($userField['VALUE'] ?? ''));

		$items = self::resolveDisplayItems($userField, $additionalParameters, $entityTypeId);

		$controlId = 'crmchild_view_' . substr(md5((string)($userField['FIELD_NAME'] ?? '') . '|' . $entityTypeId), 0, 10);

		$html = '<span class="fg-crmchild__values fg-crmchild__values--view" id="' . htmlspecialcharsbx($controlId) . '" data-role="control">'
			. self::buildValuesHtml($items, false, true)
			. '</span>';

		\Bitrix\Main\UI\Extension::load('fg.elementtypecrmchild');

		$scriptPath = $_SERVER['DOCUMENT_ROOT'] . '/local/js/fg/elementtypecrmchild/script.js';
		$scriptVersion = is_file($scriptPath) ? (string)filemtime($scriptPath) : '1';

		return $html . '<script src="/local/js/fg/elementtypecrmchild/script.js?v=' . $scriptVersion . '"></script>';
	}

	/**
	 * Получение текстового значения поля для списков и экспорта
	 *
	 * @param array<string, mixed> $userField описание поля
	 */
	public static function getPublicText(array $userField): string
	{
		$values = self::normalizeValues($userField['VALUE'] ?? '');
		$titles = [];
		foreach ($values as $value)
		{
			$titles[] = self::resolveTitle($value);
		}

		return implode(', ', $titles);
	}

	/**
	 * Рендеринг плитки элемента с картой и адресом
	 *
	 * @param array<string, mixed> $info данные элемента
	 * @param bool $small компактный размер плитки
	 */
	public static function buildTileHtml(array $info, bool $small = true, bool $linkable = true): string
	{
		$latitude = (string)($info['latitude'] ?? '');
		$longitude = (string)($info['longitude'] ?? '');
		$mapUrl = self::tileUrl($latitude, $longitude);
		$hasMap = ($mapUrl !== '');

		$itemUrl = $linkable ? (string)($info['url'] ?? '') : '';
		$avatarTag = $itemUrl !== '' ? 'a' : 'span';
		$avatarAttrs = $itemUrl !== ''
			? ' href="' . htmlspecialcharsbx($itemUrl) . '" target="_blank" rel="noopener"'
			: '';
		$avatarStyle = $hasMap
			? ' style="background-image:url(' . htmlspecialcharsbx($mapUrl) . ')"'
			: '';

		// Круглый аватар объекта, превью карты как фото у наблюдателей
		$html = '<span class="fg-crmchild-tile">';
		$html .= '<' . $avatarTag . ' class="fg-crmchild-tile__avatar'
			. ($hasMap ? '' : ' fg-crmchild-tile__avatar--empty')
			. '"' . $avatarAttrs . $avatarStyle . '></' . $avatarTag . '>';

		$html .= '<span class="fg-crmchild-tile__body">';
		$titleText = htmlspecialcharsbx((string)($info['title'] ?? ''));
		if ($itemUrl !== '')
		{
			// Название тоже ссылка на карточку как и превью карты
			$html .= '<a class="fg-crmchild-tile__title" href="' . htmlspecialcharsbx($itemUrl) . '"'
				. ' target="_blank" rel="noopener">' . $titleText . '</a>';
		}
		else
		{
			$html .= '<span class="fg-crmchild-tile__title">' . $titleText . '</span>';
		}

		$address = (string)($info['address'] ?? '');
		if ($address !== '')
		{
			$html .= '<span class="fg-crmchild-tile__address">' . htmlspecialcharsbx($address) . '</span>';
		}

		// Стадия полосатой шкалой как в гриде CRM, заполненные сегменты цветом стадии
		$stageName = (string)($info['stageName'] ?? '');
		if ($stageName !== '')
		{
			$stageColor = (string)($info['stageColor'] ?? '');
			$stageIndex = (int)($info['stageIndex'] ?? 0);
			$stageTotal = (int)($info['stageTotal'] ?? 0);

			$html .= '<span class="fg-crmchild-tile__meta">';

			if ($stageIndex > 0 && $stageTotal > 0)
			{
				$html .= '<span class="fg-crmchild-tile__stagebar">';
				for ($segment = 1; $segment <= $stageTotal; $segment++)
				{
					$isFilled = $segment <= $stageIndex;
					$segmentStyle = ($isFilled && $stageColor !== '')
						? ' style="background-color:' . htmlspecialcharsbx($stageColor) . '"'
						: '';
					$html .= '<i class="fg-crmchild-tile__stagebar-seg'
						. ($isFilled ? ' is-filled' : '')
						. '"' . $segmentStyle . '></i>';
				}
				$html .= '</span>';
			}

			$html .= '<span class="fg-crmchild-tile__stagename">' . htmlspecialcharsbx($stageName) . '</span>';
			$html .= '</span>';
		}

		$html .= '</span>';
		$html .= '</span>';

		return $html;
	}

	/**
	 * Получение адреса тайла OSM по координатам
	 *
	 * @param string $latitude широта
	 * @param string $longitude долгота
	 */
	public static function tileUrl(string $latitude, string $longitude): string
	{
		$latitude = (float)$latitude;
		$longitude = (float)$longitude;
		if (!$latitude && !$longitude)
		{
			return '';
		}

		$zoom = 15;
		$n = 2 ** $zoom;
		$x = (int)floor(($longitude + 180) / 360 * $n);
		$latRad = $latitude * M_PI / 180;
		$y = (int)floor((1 - log(tan($latRad) + 1 / cos($latRad)) / M_PI) / 2 * $n);

		return 'https://tile.openstreetmap.org/' . $zoom . '/' . $x . '/' . $y . '.png';
	}

	/**
	 * Количество строк до сворачивания списка
	 */
	private const COLLAPSE_LIMIT = 3;

	/**
	 * Приведение значения поля к массиву непустых строк
	 *
	 * @param mixed $rawValue исходное значение
	 * @return array<int, string>
	 */
	private static function normalizeValues(mixed $rawValue): array
	{
		$values = is_array($rawValue) ? $rawValue : [$rawValue];
		$result = [];
		foreach ($values as $value)
		{
			$value = (string)$value;
			if ($value !== '')
			{
				$result[] = $value;
			}
		}

		return $result;
	}

	/**
	 * Получение данных элемента по сохранённому значению поля
	 *
	 * @param int $entityTypeId тип сущности CRM
	 * @param string $value сохранённое значение
	 * @return array{id:int,value:string,title:string,address:string,latitude:string,longitude:string,url:string}
	 */
	private static function resolveItemInfo(int $entityTypeId, string $value): array
	{
		$itemId = self::resolveItemIdFromValue($value);

		$info = [
			'id' => $itemId,
			'value' => $value,
			'title' => self::resolveTitle($value),
			'address' => '',
			'latitude' => '',
			'longitude' => '',
			'url' => '',
		];

		if ($itemId > 0 && $entityTypeId > 0 && \Bitrix\Main\Loader::includeModule('crm'))
		{
			try
			{
				$itemInfo = (new \Fg\UserField\ElementTypeCrmChild\ChildItemService())->getItemInfo($entityTypeId, $itemId);
				if (($itemInfo['title'] ?? '') !== '')
				{
					$info = array_merge($info, $itemInfo, ['id' => $itemId, 'value' => $value]);
				}
			}
			catch (\Throwable $e)
			{
			}
		}

		return $info;
	}

	/**
	 * Формирование разметки со списком плиток элементов
	 *
	 * @param array<int, array<string, mixed>> $items данные элементов
	 * @param bool $withRemove выводить кнопку удаления
	 */
	private static function buildValuesHtml(array $items, bool $withRemove = false, bool $linkable = true): string
	{
		if ($items === [])
		{
			return '';
		}

		$html = '';
		foreach ($items as $item)
		{
			$html .= '<span class="fg-crmchild__value">' . self::buildTileHtml($item, true, $linkable);
			if ($withRemove)
			{
				$html .= '<span class="fg-crmchild__remove" title="Убрать" role="button" tabindex="0"></span>';
			}
			$html .= '</span>';
		}

		return $html;
	}

	/**
	 * Формирование скрытых инпутов со значениями поля
	 *
	 * @param string $name имя поля
	 * @param array<int, array<string, mixed>> $items данные элементов
	 * @param bool $multiple множественное поле
	 */
	private static function buildInputsHtml(string $name, array $items, bool $multiple): string
	{
		$inputName = $name . ($multiple ? '[]' : '');

		$html = '';
		foreach ($items as $item)
		{
			$html .= '<input type="hidden" name="' . htmlspecialcharsbx($inputName) . '" value="'
				. htmlspecialcharsbx((string)($item['value'] ?? '')) . '">';
		}

		return $html;
	}

	/**
	 * Извлечение идентификатора элемента из значения вида abbr_id
	 *
	 * @param string $value сохранённое значение
	 */
	private static function resolveItemIdFromValue(string $value): int
	{
		if ($value === '')
		{
			return 0;
		}

		$pos = strrpos($value, '_');

		return $pos === false ? 0 : (int)substr($value, $pos + 1);
	}

	/**
	 * Получение адреса страницы создания новой карточки
	 *
	 * @param int $entityTypeId тип сущности CRM
	 */
	private static function resolveCreateUrl(int $entityTypeId): string
	{
		try
		{
			$uri = \Bitrix\Crm\Service\Container::getInstance()->getRouter()->getItemDetailUrl($entityTypeId, 0);
			if ($uri !== null)
			{
				return (string)$uri;
			}
		}
		catch (\Throwable $e)
		{
		}

		return '';
	}

	/**
	 * Получение названия элемента по значению вида abbr_id
	 *
	 * @param string $value сохранённое значение
	 */
	private static function resolveTitle(string $value): string
	{
		if ($value === '')
		{
			return '';
		}

		$pos = strrpos($value, '_');
		if ($pos === false)
		{
			return $value;
		}

		$abbr = substr($value, 0, $pos);
		$id = (int)substr($value, $pos + 1);

		$entityTypeId = \CCrmOwnerTypeAbbr::ResolveTypeID($abbr);
		if ($entityTypeId <= 0)
		{
			return $value;
		}

		try
		{
			if (!\Bitrix\Main\Loader::includeModule('crm'))
			{
				return $value;
			}

			$factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory($entityTypeId);
			if ($factory)
			{
				$item = $factory->getItem($id);
				if ($item)
				{
					return (string)$item->getTitle();
				}
			}
		}
		catch (\Throwable $e)
		{
		}

		return $value;
	}

	/**
	 * Получение списка смарт-процессов в виде тип сущности и название
	 *
	 * @return array<int, string>
	 */
	public static function getDynamicTypes(): array
	{
		$result = [];

		try
		{
			if (!\Bitrix\Main\Loader::includeModule('crm'))
			{
				return $result;
			}

			$map = \Bitrix\Crm\Service\Container::getInstance()->getDynamicTypesMap();
			$map->load();

			foreach ($map->getTypes() as $entityTypeId => $type)
			{
				$result[(int)$entityTypeId] = (string)$type->get('TITLE');
			}
		}
		catch (\Throwable $e)
		{
		}

		return $result;
	}

	/**
	 * Получение идентификатора первого выбранного смарт-процесса
	 *
	 * @param array<string, mixed> $settings настройки поля
	 */
	private static function getFirstDynamicTypeId(array $settings): int
	{
		foreach ($settings as $key => $status)
		{
			if (is_string($key) && str_starts_with($key, 'DYNAMIC_') && $status === 'Y')
			{
				$id = (int)substr($key, strlen('DYNAMIC_'));

				if ($id > 0)
				{
					return $id;
				}
			}
		}

		return 0;
	}

	/**
	 * Получение идентификатора первого выбранного родителя
	 *
	 * @param array<string, mixed> $settings настройки поля
	 */
	private static function getFirstParentTypeId(array $settings): int
	{
		foreach ($settings as $key => $status)
		{
			if (is_string($key) && str_starts_with($key, 'CHILD_PARENT_DYNAMIC_') && $status === 'Y')
			{
				$id = (int)substr($key, strlen('CHILD_PARENT_DYNAMIC_'));

				if ($id > 0)
				{
					return $id;
				}
			}
		}

		foreach (($settings['CHILD_PARENT'] ?? []) as $key => $status)
		{
			if (is_string($key) && str_starts_with($key, 'DYNAMIC_') && $status === 'Y')
			{
				$id = (int)substr($key, strlen('DYNAMIC_'));

				if ($id > 0)
				{
					return $id;
				}
			}
		}

		return 0;
	}

	/**
	 * Получение типа сущности CRM владельца поля
	 *
	 * @param array<string, mixed> $userField описание поля
	 */
	private static function resolveOwnerTypeId(array $userField): int
	{
		$ufEntityId = (string)($userField['ENTITY_ID'] ?? '');
		if ($ufEntityId === '')
		{
			return 0;
		}

		try
		{
			$factories = (array)\Bitrix\Crm\Service\Container::getInstance()->getTypesMap()->getFactories();
			foreach ($factories as $factory)
			{
				if (!is_object($factory) || !method_exists($factory, 'getEntityTypeId'))
				{
					continue;
				}

				$typeId = (int)$factory->getEntityTypeId();
				if ($typeId > 0 && (string)\CCrmOwnerType::ResolveUserFieldEntityID($typeId) === $ufEntityId)
				{
					return $typeId;
				}
			}
		}
		catch (\Throwable $e)
		{
		}

		return 0;
	}

	/**
	 * Получение элементов для отображения из связей владельца
	 *
	 * @param array<string, mixed> $userField описание поля
	 * @param array<string, mixed> $additionalParameters дополнительные параметры
	 * @param int $childTypeId тип дочерней сущности
	 * @return array<int, array<string, mixed>>
	 */
	/**
	 * Идентификатор элемента-владельца: параметры поля, запрос, реферер карточки.
	 */
	private static function resolveOwnerId(array $userField, array $additionalParameters): int
	{
		$candidates = [
			$additionalParameters['ENTITY_VALUE_ID'] ?? null,
			$additionalParameters['VALUE_ID'] ?? null,
			$userField['ENTITY_VALUE_ID'] ?? null,
			$userField['VALUE_ID'] ?? null,
		];

		foreach ($candidates as $candidate)
		{
			$id = (int)$candidate;

			if ($id > 0)
			{
				return $id;
			}
		}

		try
		{
			$request = \Bitrix\Main\Context::getCurrent()->getRequest();

			foreach (['ENTITY_VALUE_ID', 'VALUE_ID', 'ID', 'item_id'] as $key)
			{
				$id = (int)$request->get($key);

				if ($id > 0)
				{
					return $id;
				}
			}

			$referer = (string)$request->getServer()->get('HTTP_REFERER');

			if (preg_match('~/details/(\d+)/~', $referer, $match))
			{
				return (int)$match[1];
			}

			$uri = (string)$request->getRequestUri();

			if (preg_match('~/details/(\d+)/~', $uri, $match))
			{
				return (int)$match[1];
			}
		}
		catch (\Throwable $e)
		{
		}

		return 0;
	}

	private static function resolveDisplayItems(array $userField, array $additionalParameters, int $childTypeId): array
	{
		$ownerTypeId = self::resolveOwnerTypeId($userField);
		$ownerId = self::resolveOwnerId($userField, $additionalParameters);

		if ($ownerTypeId > 0 && $ownerId > 0 && $childTypeId > 0)
		{
			try
			{
				$linked = (new \Fg\UserField\ElementTypeCrmChild\ChildItemService())
					->getLinkedItems($childTypeId, $ownerTypeId, $ownerId);

				// Связи в приоритете, при их отсутствии показывается сохранённое значение
				if ($linked !== [])
				{
					return $linked;
				}
			}
			catch (\Throwable $e)
			{
			}
		}

		$rawValue = $additionalParameters['VALUE'] ?? null;
		if ($rawValue === null || $rawValue === [] || $rawValue === '')
		{
			$rawValue = $userField['VALUE'] ?? '';
		}
		$values = self::normalizeValues($rawValue);

		if ($values === [] && $ownerId > 0 && !empty($userField['ENTITY_ID']) && !empty($userField['FIELD_NAME']))
		{
			$stored = $GLOBALS['USER_FIELD_MANAGER']->GetUserFields(
				(string)$userField['ENTITY_ID'],
				$ownerId,
				LANGUAGE_ID
			);
			$raw = $stored[(string)$userField['FIELD_NAME']]['VALUE'] ?? '';
			$values = self::normalizeValues($raw);
		}

		$items = [];
		foreach ($values as $value)
		{
			$items[] = self::resolveItemInfo($childTypeId, $value);
		}

		if ($items !== [] && $ownerTypeId > 0 && $ownerId > 0 && $childTypeId > 0)
		{
			try
			{
				(new \Fg\UserField\ElementTypeCrmChild\ChildItemService())
					->ensureRelations($ownerTypeId, $ownerId, $childTypeId, $values);
			}
			catch (\Throwable $e)
			{
			}
		}

		return $items;
	}
}
