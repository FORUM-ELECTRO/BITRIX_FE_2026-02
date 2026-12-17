<?php

declare(strict_types=1);

namespace Fg\UserField\ElementTypeCrmChild;

use Bitrix\Crm\Relation\EntityRelationTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Loader;

/**
 * Выборка дочерних элементов CRM для поля crm_child
 */
final class ChildItemService
{
	private const MAX_ITEMS = 200;

	/**
	 * Получение дочерних элементов связанных с текущей карточкой
	 *
	 * @param int $childTypeId тип дочерней сущности
	 * @param int $parentTypeId тип родительской сущности
	 * @param int $currentTypeId тип текущей сущности
	 * @param int $currentId идентификатор текущей карточки
	 * @return array{items: array<int, array{id:int,title:string,address:string,latitude:string,longitude:string}>}
	 */
	public function getList(
		int $childTypeId,
		int $parentTypeId,
		int $currentTypeId,
		int $currentId,
		string $query = '',
		array $parentIds = []
	): array
	{
		if (
			$childTypeId <= 0
			|| $parentTypeId <= 0
			|| !Loader::includeModule('crm')
		)
		{
			return ['items' => [], 'parentIds' => []];
		}

		try
		{
			$container = Container::getInstance();
			$childFactory = $container->getFactory($childTypeId);
			if (!$childFactory)
			{
				return ['items' => [], 'parentIds' => []];
			}

			$addressField = $this->resolveAddressFieldName($childFactory);

			$resolvedParentIds = [];
			if ($currentId > 0)
			{
				$resolvedParentIds = $this->resolveParentIds($parentTypeId, $currentTypeId, $currentId);
			}

			if ($resolvedParentIds === [])
			{
				$resolvedParentIds = array_values(array_unique(array_filter(
					array_map('intval', $parentIds),
					static fn(int $id): bool => $id > 0
				)));
			}

			if ($resolvedParentIds === [])
			{
				return ['items' => [], 'parentIds' => []];
			}

			$childIds = $this->resolveChildIds($parentTypeId, $resolvedParentIds, $childTypeId);
			if ($childIds === [])
			{
				return ['items' => [], 'parentIds' => $resolvedParentIds];
			}

			$filter = ['@ID' => $childIds];

			$query = trim($query);
			if ($query !== '')
			{
				// Поиск отдельной вложенной группой по OR
				$search = ['LOGIC' => 'OR', '%TITLE' => $query];
				if ($addressField !== null)
				{
					$search['%' . $addressField] = $query;
				}
				$filter[] = $search;
			}

			$select = ['ID', 'TITLE'];
			if ($addressField !== null)
			{
				$select[] = $addressField;
			}

			$permissions = $container->getUserPermissions();
			$checkPermissions = (int)\Bitrix\Main\Engine\CurrentUser::get()->getId() > 0;
			$items = [];

			$collection = $childFactory->getItems([
				'select' => $select,
				'filter' => $filter,
				'order' => ['ID' => 'DESC'],
				'limit' => self::MAX_ITEMS,
			]);

			foreach ($collection as $item)
			{
				$id = (int)$item->getId();

				if ($checkPermissions && !$permissions->checkReadPermissions($childTypeId, $id))
				{
					continue;
				}

				$title = (string)$item->getTitle();

				$address = '';
				$coordinates = ['latitude' => '', 'longitude' => ''];
				if ($addressField !== null)
				{
					$value = $item->get($addressField);
					$value = is_array($value) ? (string)($value[0] ?? '') : (string)$value;
					$address = $this->extractAddressText($value);
					$coordinates = $this->extractCoordinates($value);
				}

				if ($address === $title)
				{
					$address = '';
				}

				$items[] = [
					'id' => $id,
					'title' => $title,
					'address' => $address,
					'latitude' => $coordinates['latitude'],
					'longitude' => $coordinates['longitude'],
					'url' => $this->getItemUrl($childTypeId, $id),
				];
			}

			return ['items' => $items, 'parentIds' => $resolvedParentIds];
		}
		catch (\Throwable $e)
		{
			return ['items' => [], 'parentIds' => []];
		}
	}

	/**
	 * Получение стадий воронки в порядке сортировки
	 *
	 * @param int $entityTypeId тип сущности
	 * @param int $categoryId идентификатор воронки
	 * @return string[]
	 */
	private static function getStageList(int $entityTypeId, int $categoryId): array
	{
		static $cache = [];
		$key = $entityTypeId . ':' . $categoryId;
		if (isset($cache[$key]))
		{
			return $cache[$key];
		}

		$connection = \Bitrix\Main\Application::getConnection();
		$entityId = 'DYNAMIC_' . $entityTypeId . '_STAGE_' . $categoryId;

		$list = [];
		foreach ($connection->query(
			"SELECT STATUS_ID FROM b_crm_status WHERE ENTITY_ID = '"
			. $connection->getSqlHelper()->forSql($entityId)
			. "' ORDER BY SORT, ID"
		) as $row)
		{
			$list[] = (string)$row['STATUS_ID'];
		}

		$cache[$key] = $list;

		return $list;
	}

	/**
	 * Получение данных элемента для плитки с адресом и стадией
	 *
	 * @param int $entityTypeId тип сущности
	 * @param int $itemId идентификатор элемента
	 * @return array{title:string,address:string,latitude:string,longitude:string}
	 */
	public function getItemInfo(int $entityTypeId, int $itemId): array
	{
		$result = [
			'title' => '', 'address' => '', 'latitude' => '', 'longitude' => '',
			'stageId' => '', 'stageName' => '', 'stageColor' => '',
			'stageIndex' => 0, 'stageTotal' => 0,
		];

		if ($entityTypeId <= 0 || $itemId <= 0 || !Loader::includeModule('crm'))
		{
			return $result;
		}

		try
		{
			$factory = Container::getInstance()->getFactory($entityTypeId);
			if (!$factory)
			{
				return $result;
			}

			$item = $factory->getItem($itemId);
			if (!$item)
			{
				return $result;
			}

			$result['title'] = (string)$item->getTitle();

			// У объектов заголовок совпадает с адресом, поэтому берём отдельное поле названия
			$ufEntityId = (string)\CCrmOwnerType::ResolveUserFieldEntityID($entityTypeId);
			if ($ufEntityId !== '')
			{
				$nameField = 'UF_' . $ufEntityId . '_OBJECT_NAME';
				if ($factory->isFieldExists($nameField))
				{
					$customTitle = trim((string)$item->get($nameField));
					if ($customTitle !== '')
					{
						$result['title'] = $customTitle;
					}
				}
			}

			$addressField = $this->resolveAddressFieldName($factory);
			if ($addressField !== null)
			{
				$value = $item->get($addressField);
				$value = is_array($value) ? (string)($value[0] ?? '') : (string)$value;
				$result['address'] = $this->extractAddressText($value);
				$coordinates = $this->extractCoordinates($value);
				$result['latitude'] = $coordinates['latitude'];
				$result['longitude'] = $coordinates['longitude'];
			}

			if ($result['address'] === $result['title'])
			{
				$result['address'] = '';
			}

			// Стадия нужна для цвета как в канбане
			$stageId = (string)$item->getStageId();
			if ($stageId !== '')
			{
				$result['stageId'] = $stageId;
				$stage = \Bitrix\Main\Application::getConnection()->query(
					"SELECT NAME, COLOR FROM b_crm_status WHERE STATUS_ID = '"
					. \Bitrix\Main\Application::getConnection()->getSqlHelper()->forSql($stageId)
					. "' LIMIT 1"
				)->fetch();
				if ($stage)
				{
					$result['stageName'] = (string)$stage['NAME'];
					$color = (string)$stage['COLOR'];
					$result['stageColor'] = preg_match('/^#[0-9a-f]{3,8}$/i', $color) ? $color : '';

					// Позиция в воронке для полосатой шкалы как в гриде CRM
					$stageList = self::getStageList(
						$entityTypeId,
						(int)$item->getCategoryId()
					);
					$index = array_search($stageId, $stageList, true);
					$result['stageTotal'] = count($stageList);
					$result['stageIndex'] = $index === false ? 0 : $index + 1;
				}
			}

			$result['url'] = $this->getItemUrl($entityTypeId, $itemId);
		}
		catch (\Throwable $e)
		{
		}

		return $result;
	}

	/**
	 * Получение последнего созданного элемента дочернего типа
	 *
	 * @param int $entityTypeId тип сущности
	 * @param int $parentTypeId тип родительской сущности
	 * @param int $parentId идентификатор родительской карточки
	 * @return array{id:int,title:string,address:string,latitude:string,longitude:string,url:string}|null
	 */
	public function getNewest(int $entityTypeId, int $parentTypeId = 0, int $parentId = 0): ?array
	{
		if ($entityTypeId <= 0 || !Loader::includeModule('crm'))
		{
			return null;
		}

		// Если известен родитель, берём последний дочерний объект именно его, иначе можно поймать чужой
		if ($parentTypeId > 0 && $parentId > 0)
		{
			$connection = \Bitrix\Main\Application::getConnection();
			$lastId = (int)$connection->query(
				"SELECT DST_ENTITY_ID FROM b_crm_entity_relation
				 WHERE SRC_ENTITY_TYPE_ID = " . $parentTypeId . "
				   AND SRC_ENTITY_ID = " . $parentId . "
				   AND DST_ENTITY_TYPE_ID = " . $entityTypeId . "
				 ORDER BY DST_ENTITY_ID DESC LIMIT 1"
			)->fetch()['DST_ENTITY_ID'];

			if ($lastId > 0)
			{
				$info = $this->getItemInfo($entityTypeId, $lastId);
				if (($info['title'] ?? '') !== '')
				{
					$info['id'] = $lastId;
					$info['value'] = (string)\CCrmOwnerTypeAbbr::ResolveByTypeID($entityTypeId) . '_' . $lastId;

					return $info;
				}
			}

			return null;
		}

		try
		{
			$factory = Container::getInstance()->getFactory($entityTypeId);
			if (!$factory)
			{
				return null;
			}

			$items = $factory->getItems([
				'select' => ['ID'],
				'order' => ['ID' => 'DESC'],
				'limit' => 1,
			]);

			foreach ($items as $item)
			{
				$info = $this->getItemInfo($entityTypeId, (int)$item->getId());

				return $info + ['id' => (int)$item->getId()];
			}
		}
		catch (\Throwable $e)
		{
		}

		return null;
	}

	/**
	 * Получение ссылки на карточку элемента
	 *
	 * @param int $entityTypeId тип сущности
	 * @param int $itemId идентификатор элемента
	 */
	private function getItemUrl(int $entityTypeId, int $itemId): string
	{
		try
		{
			$uri = Container::getInstance()->getRouter()->getItemDetailUrl($entityTypeId, $itemId);

			return $uri !== null ? (string)$uri : '';
		}
		catch (\Throwable $e)
		{
			return '';
		}
	}

	/**
	 * Сохранение значения поля на элементе при выборе
	 *
	 * @param int $entityTypeId тип сущности
	 * @param int $entityId идентификатор элемента
	 * @param string $fieldName имя поля
	 * @param array<int, string> $values выбранные значения
	 */
	/**
	 * Досоздаём недостающие связи по значению поля, не удаляя существующие.
	 */
	public function ensureRelations(int $ownerTypeId, int $ownerId, int $childTypeId, array $values): bool
	{
		if ($ownerTypeId <= 0 || $ownerId <= 0 || $childTypeId <= 0 || $values === [] || !Loader::includeModule('crm'))
		{
			return false;
		}

		$connection = \Bitrix\Main\Application::getConnection();
		$helper = $connection->getSqlHelper();

		$existing = [];
		foreach ($connection->query(
			"SELECT DST_ENTITY_ID FROM b_crm_entity_relation
			 WHERE SRC_ENTITY_TYPE_ID = " . $ownerTypeId . "
			   AND SRC_ENTITY_ID = " . $ownerId . "
			   AND DST_ENTITY_TYPE_ID = " . $childTypeId
		) as $row)
		{
			$existing[(int)$row['DST_ENTITY_ID']] = true;
		}

		foreach ($values as $value)
		{
			$childId = (int)substr((string)$value, strrpos((string)$value, '_') + 1);

			if ($childId <= 0 || isset($existing[$childId]))
			{
				continue;
			}

			$connection->queryExecute(
				"INSERT INTO b_crm_entity_relation
					(SRC_ENTITY_TYPE_ID, SRC_ENTITY_ID, DST_ENTITY_TYPE_ID, DST_ENTITY_ID, RELATION_TYPE, CREATED_TIME)
				 VALUES (" . $ownerTypeId . ", " . $ownerId . ", " . $childTypeId . ", " . $childId . ", 'BINDING', " . $helper->getCurrentDateTimeFunction() . ")"
			);

			$existing[$childId] = true;
		}

		return true;
	}

	public function saveValue(int $entityTypeId, int $entityId, string $fieldName, array $values): bool
	{
		if ($entityTypeId <= 0 || $entityId <= 0 || $fieldName === '' || !Loader::includeModule('crm'))
		{
			return false;
		}

		$values = array_values(array_filter(array_map('strval', $values), static fn(string $v): bool => $v !== ''));

		// Поле должно существовать на этой сущности: иначе это вызов не для той
		// карточки (например, сохранили в родителя вместо текущего элемента).
		$ufEntityId = (string)\CCrmOwnerType::ResolveUserFieldEntityID($entityTypeId);
		if ($ufEntityId === '')
		{
			return false;
		}

		$fieldInfo = \CUserTypeEntity::GetList([], ['ENTITY_ID' => $ufEntityId, 'FIELD_NAME' => $fieldName])->Fetch();
		if (!$fieldInfo)
		{
			return false;
		}

		// Значение поля хранится отдельно от связей, поэтому связи синхронизируются с выбранными значениями
		$childTypeId = $this->resolveChildTypeId($entityTypeId, $fieldName);
		if ($childTypeId > 0)
		{
			$this->syncRelations($entityTypeId, $entityId, $childTypeId, $values);
		}

		// Запись через UF-менеджер чтобы обойти обязательные поля карточки
		$ufEntityId = (string)\CCrmOwnerType::ResolveUserFieldEntityID($entityTypeId);
		if ($ufEntityId !== '')
		{
			global $USER_FIELD_MANAGER;
			if ($USER_FIELD_MANAGER)
			{
				// Для одиночного поля ядро ждёт строку, для множественного — массив
				$fieldValue = $this->isFieldMultiple($entityTypeId, $fieldName)
					? $values
					: (string)($values[0] ?? '');

				$USER_FIELD_MANAGER->Update($ufEntityId, $entityId, [$fieldName => $fieldValue]);

				return true;
			}
		}

		return false;
	}

	/**
	 * Получение идентификаторов родительских карточек
	 *
	 * @param int $parentTypeId тип родительской сущности
	 * @param int $currentTypeId тип текущей сущности
	 * @param int $currentId идентификатор текущей карточки
	 * @return int[]
	 */
	private function resolveParentIds(int $parentTypeId, int $currentTypeId, int $currentId): array
	{
		if ($currentTypeId === $parentTypeId || $currentTypeId <= 0)
		{
			return [$currentId];
		}

		$rows = EntityRelationTable::getList([
			'select' => ['SRC_ENTITY_ID'],
			'filter' => [
				'=SRC_ENTITY_TYPE_ID' => $parentTypeId,
				'=DST_ENTITY_TYPE_ID' => $currentTypeId,
				'=DST_ENTITY_ID' => $currentId,
			],
			'limit' => 50,
		])->fetchAll();

		$ids = array_map(
			static fn(array $row): int => (int)$row['SRC_ENTITY_ID'],
			$rows
		);

		return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
	}

	/**
	 * Получение идентификаторов дочерних карточек по родителям
	 *
	 * @param int $parentTypeId тип родительской сущности
	 * @param int[] $parentIds идентификаторы родителей
	 * @param int $childTypeId тип дочерней сущности
	 * @return int[]
	 */
	private function resolveChildIds(int $parentTypeId, array $parentIds, int $childTypeId): array
	{
		$rows = EntityRelationTable::getList([
			'select' => ['DST_ENTITY_ID'],
			'filter' => [
				'=SRC_ENTITY_TYPE_ID' => $parentTypeId,
				'@SRC_ENTITY_ID' => $parentIds,
				'=DST_ENTITY_TYPE_ID' => $childTypeId,
			],
			'order' => ['DST_ENTITY_ID' => 'ASC'],
			'limit' => self::MAX_ITEMS,
		])->fetchAll();

		$ids = array_map(
			static fn(array $row): int => (int)$row['DST_ENTITY_ID'],
			$rows
		);

		return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
	}


	/**
	 * Поиск в дочерней сущности поля с адресом
	 *
	 * @param mixed $factory фабрика дочерней сущности
	 */
	private function resolveAddressFieldName($factory): ?string
	{
		try
		{
			foreach ($factory->getUserFieldsCollection() as $field)
			{
				if (in_array((string)$field->getType(), ['map_address', 'address'], true))
				{
					return $field->getName();
				}
			}
		}
		catch (\Throwable $e)
		{
		}

		try
		{
			$fieldName = 'UF_' . $factory->getUserFieldEntityId() . '_ADRESS_MAP';
			if ($factory->isFieldExists($fieldName))
			{
				return $fieldName;
			}
		}
		catch (\Throwable $e)
		{
		}

		return null;
	}

	/**
	 * Извлечение текста адреса из значения поля
	 *
	 * @param string $value сохранённое значение
	 */
	private function extractAddressText(string $value): string
	{
		$value = trim($value);
		if ($value === '')
		{
			return '';
		}

		if (str_starts_with($value, '{'))
		{
			try
			{
				if (Loader::includeModule('fileman'))
				{
					$parsed = \Bitrix\Fileman\UserField\Types\AddressType::parseValue($value);
					$text = trim((string)($parsed[0] ?? ''));
					if ($text !== '')
					{
						return $text;
					}
				}
			}
			catch (\Throwable $e)
			{
			}
		}

		$parts = explode('|', $value);

		return trim((string)($parts[0] ?? ''));
	}

	/**
	 * Извлечение координат из значения поля
	 *
	 * @param string $value сохранённое значение
	 * @return array{latitude:string,longitude:string}
	 */
	private function extractCoordinates(string $value): array
	{
		$result = ['latitude' => '', 'longitude' => ''];

		$value = trim($value);
		if ($value === '')
		{
			return $result;
		}

		$parts = explode('|', $value);
		if (isset($parts[1]) && str_contains($parts[1], ';'))
		{
			[$lat, $lon] = array_pad(explode(';', $parts[1], 2), 2, '');
			$lat = trim($lat);
			$lon = trim($lon);
			if (is_numeric($lat) && is_numeric($lon))
			{
				$result['latitude'] = $lat;
				$result['longitude'] = $lon;

				return $result;
			}
		}

		if (str_starts_with($value, '{'))
		{
			try
			{
				$data = \Bitrix\Main\Web\Json::decode($value);
				$latitude = $data['LATITUDE'] ?? ($data['latitude'] ?? '');
				$longitude = $data['LONGITUDE'] ?? ($data['longitude'] ?? '');
				if (is_numeric($latitude) && is_numeric($longitude))
				{
					$result['latitude'] = (string)$latitude;
					$result['longitude'] = (string)$longitude;
				}
			}
			catch (\Throwable $e)
			{
			}
		}

		return $result;
	}

	/**
	 * Получение типа дочерней сущности из настроек поля
	 *
	 * @param int $ownerTypeId тип сущности владельца
	 * @param string $fieldName имя поля
	 */
	/**
	 * Является ли поле множественным (MULTIPLE=Y).
	 */
	private function isFieldMultiple(int $ownerTypeId, string $fieldName): bool
	{
		try
		{
			$ufEntityId = (string)\CCrmOwnerType::ResolveUserFieldEntityID($ownerTypeId);
			if ($ufEntityId === '')
			{
				return false;
			}

			$field = \CUserTypeEntity::GetList([], ['ENTITY_ID' => $ufEntityId, 'FIELD_NAME' => $fieldName])->Fetch();

			return is_array($field) && ($field['MULTIPLE'] ?? 'N') === 'Y';
		}
		catch (\Throwable $e)
		{
			return false;
		}
	}

	private function resolveChildTypeId(int $ownerTypeId, string $fieldName): int
	{
		try
		{
			$ufEntityId = (string)\CCrmOwnerType::ResolveUserFieldEntityID($ownerTypeId);
			if ($ufEntityId === '')
			{
				return 0;
			}

			$field = \CUserTypeEntity::GetList([], ['ENTITY_ID' => $ufEntityId, 'FIELD_NAME' => $fieldName])->Fetch();
			if (!$field)
			{
				return 0;
			}

			$settings = is_array($field['SETTINGS'] ?? null) ? $field['SETTINGS'] : [];
			foreach ($settings as $key => $flag)
			{
				if (is_string($key) && str_starts_with($key, 'DYNAMIC_') && $flag === 'Y')
				{
					$id = (int)substr($key, strlen('DYNAMIC_'));
					if ($id > 0)
					{
						return $id;
					}
				}
			}
		}
		catch (\Throwable $e)
		{
		}

		return 0;
	}

	/**
	 * Приведение связей владельца к переданному списку дочерних элементов
	 *
	 * @param int $ownerTypeId тип сущности владельца
	 * @param int $ownerId идентификатор владельца
	 * @param int $childTypeId тип дочерней сущности
	 * @param string[] $values значения вида abbr_id
	 */
	private function syncRelations(int $ownerTypeId, int $ownerId, int $childTypeId, array $values): void
	{
		$connection = \Bitrix\Main\Application::getConnection();
		$helper = $connection->getSqlHelper();

		$wanted = [];
		foreach ($values as $value)
		{
			$childId = (int)substr((string)$value, strrpos((string)$value, '_') + 1);
			if ($childId > 0)
			{
				$wanted[$childId] = true;
			}
		}

		$existing = [];
		foreach ($connection->query(
			"SELECT DST_ENTITY_ID FROM b_crm_entity_relation
			 WHERE SRC_ENTITY_TYPE_ID = " . $ownerTypeId . "
			   AND SRC_ENTITY_ID = " . $ownerId . "
			   AND DST_ENTITY_TYPE_ID = " . $childTypeId
		) as $row)
		{
			$existing[(int)$row['DST_ENTITY_ID']] = true;
		}

		foreach (array_keys($existing) as $childId)
		{
			if (!isset($wanted[$childId]))
			{
				$connection->queryExecute(
					"DELETE FROM b_crm_entity_relation
					 WHERE SRC_ENTITY_TYPE_ID = " . $ownerTypeId . "
					   AND SRC_ENTITY_ID = " . $ownerId . "
					   AND DST_ENTITY_TYPE_ID = " . $childTypeId . "
					   AND DST_ENTITY_ID = " . (int)$childId
				);
			}
		}

		foreach (array_keys($wanted) as $childId)
		{
			if (isset($existing[$childId]))
			{
				continue;
			}

			try
			{
				$connection->queryExecute(
					"INSERT INTO b_crm_entity_relation
						(SRC_ENTITY_TYPE_ID, SRC_ENTITY_ID, DST_ENTITY_TYPE_ID, DST_ENTITY_ID, RELATION_TYPE, CREATED_TIME)
					 VALUES (" . $ownerTypeId . ", " . $ownerId . ", " . $childTypeId . ", " . (int)$childId . ",
						'" . $helper->forSql('BINDING') . "', NOW())"
				);
			}
			catch (\Throwable $e)
			{
			}
		}
	}

	/**
	 * Получение объектов связанных с владельцем по связям
	 *
	 * @param int $childTypeId тип дочерней сущности
	 * @param int $ownerTypeId тип сущности владельца
	 * @param int $ownerId идентификатор владельца
	 * @return array<int, array<string, mixed>>
	 */
	public function getLinkedItems(int $childTypeId, int $ownerTypeId, int $ownerId): array
	{
		if ($childTypeId <= 0 || $ownerTypeId <= 0 || $ownerId <= 0 || !Loader::includeModule('crm'))
		{
			return [];
		}

		$connection = \Bitrix\Main\Application::getConnection();
		$items = [];
		$abbr = (string)\CCrmOwnerTypeAbbr::ResolveByTypeID($childTypeId);

		foreach ($connection->query(
			"SELECT DST_ENTITY_ID FROM b_crm_entity_relation
			 WHERE SRC_ENTITY_TYPE_ID = " . $ownerTypeId . "
			   AND SRC_ENTITY_ID = " . $ownerId . "
			   AND DST_ENTITY_TYPE_ID = " . $childTypeId . "
			 ORDER BY DST_ENTITY_ID"
		) as $row)
		{
			$childId = (int)$row['DST_ENTITY_ID'];
			$info = $this->getItemInfo($childTypeId, $childId);
			$info['id'] = $childId;
			$info['value'] = $abbr . '_' . $childId;
			$items[] = $info;
		}

		return $items;
	}
}
