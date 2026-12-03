<?php

declare(strict_types=1);

namespace Fg\UserField\AddressTypeMapAddressDaData\Controller;

use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlHelper;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Loader;

/**
 * AJAX-контроллер точек объектов на карте
 */
final class Projects extends Controller
{
	private const MAX_LIMIT = 3000;
	private const OBJECT_ENTITY_TYPE_ID = 164;
	private const PROJECT_ENTITY_TYPE_ID = 185;
	private const STAGE_ENTITY_ID = 'DYNAMIC_164_STAGE_53';

	/** @var array<string, array<string, mixed>> */
	private array $statusCache = [];

	/**
	 * Получение лёгких точек для отрисовки карты
	 *
	 * @param int $entityTypeId тип смарт-процесса объектов
	 * @param array<string, mixed> $filter условия выборки
	 * @param int $limit максимальное количество точек
	 * @param bool $light краткий или полный набор полей
	 *
	 * @return array<int, array{id:int, lat:float, lon:float, title:string, typeId:int}>
	 */
	public function pointsAction(
		int $entityTypeId = self::OBJECT_ENTITY_TYPE_ID,
		array $filter = [],
		int $limit = 500,
		bool $light = true
	): array
	{
		$points = $this->fetchPoints($entityTypeId, $filter, max(1, min(self::MAX_LIMIT, $limit)), $light);

		// Light-набор (адреса) виден всем, кто имеет доступ к типу.
		// Полный набор дополнительно фильтруется по правам на каждую запись.
		if (!$light)
		{
			$points = array_values(array_filter(
				$points,
				fn (array $point): bool => $this->canReadItem((int)$point['id'], $entityTypeId)
			));
		}

		return $points;
	}

	/**
	 * Получение полных данных точки для карточки
	 *
	 * @param int $id идентификатор объекта
	 * @param int $entityTypeId тип смарт-процесса объектов
	 *
	 * @return array<string, mixed>|null
	 */
	public function pointAction(int $id = 0, int $entityTypeId = self::OBJECT_ENTITY_TYPE_ID): ?array
	{
		if ($id <= 0 || !$this->canReadType($entityTypeId))
		{
			return null;
		}

		if (!$this->canReadItem($id, $entityTypeId))
		{
			return null;
		}

		$rows = $this->fetchPoints($entityTypeId, ['id' => $id], 1, false);

		if ($rows === [])
		{
			return null;
		}

		$point = $rows[0];
		$projects = $this->getObjectProjects($id);

		// Карточка показывает все проекты объекта, а не случайную связь.
		if ($projects !== [])
		{
			$point['projects'] = $projects;
			$point['project'] = $projects[0];
		}
		else
		{
			$point['projects'] = [];
		}

		return $point;
	}

	/**
	 * Подсчёт количества объектов по фильтру
	 *
	 * @param int $entityTypeId тип смарт-процесса объектов
	 * @param array<string, mixed> $filter условия выборки
	 * @param bool $requirePoint учитывать только объекты с координатами
	 */
	public function countPoints(int $entityTypeId = self::OBJECT_ENTITY_TYPE_ID, array $filter = [], bool $requirePoint = true): int
	{
		if (!Loader::includeModule('crm') || !$this->canReadType($entityTypeId))
		{
			return 0;
		}

		$connection = Application::getConnection();
		$where = $this->buildWhere($connection->getSqlHelper(), $entityTypeId, $filter, $requirePoint);

		if ($where === null)
		{
			return 0;
		}

		$sql = "SELECT COUNT(*) AS CNT FROM " . $this->buildFrom($entityTypeId) . " WHERE " . $where;

		try
		{
			$row = $connection->query($sql)->fetch();
		}
		catch (\Throwable $e)
		{
			AddMessage2Log('fg:proekty.map count: ' . $e->getMessage());

			return 0;
		}

		return (int)($row['CNT'] ?? 0);
	}

	/**
	 * Получение объектов без координат
	 *
	 * @param int $entityTypeId тип смарт-процесса объектов
	 * @param array<string, mixed> $filter условия выборки
	 * @param int $limit максимальное количество объектов
	 *
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function missingPointsAction(
		int $entityTypeId = self::OBJECT_ENTITY_TYPE_ID,
		array $filter = [],
		int $limit = 200
	): array
	{
		if (!Loader::includeModule('crm') || !$this->canReadType($entityTypeId))
		{
			return ['items' => [], 'total' => 0];
		}

		$connection = Application::getConnection();
		$where = $this->buildWhere($connection->getSqlHelper(), $entityTypeId, $filter, false);

		if ($where === null)
		{
			return ['items' => [], 'total' => 0];
		}

		$limit = max(1, min(1000, $limit));
		$sql = "
			SELECT
				i.ID AS ID,
				i.TITLE AS TITLE,
				i.UF_CRM_35_OBJECT_NAME AS OBJECT_NAME,
				i.UF_CRM_35_ADDRESS_FULL AS ADDRESS_FULL,
				i.UF_CRM_35_ADDRESS_REGION AS REGION,
				i.UF_CRM_35_ADDRESS_LOCALITY AS LOCALITY,
				i.CREATED_TIME AS CREATED_TIME,
				e.VALUE AS TYPE_NAME,
				s.NAME AS STAGE_NAME,
				s.COLOR AS STAGE_COLOR,
				p.ID AS PROJECT_ID,
				p.TITLE AS PROJECT_TITLE,
				p.OPPORTUNITY AS PROJECT_OPPORTUNITY,
				p.CURRENCY_ID AS PROJECT_CURRENCY
			FROM " . $this->buildFrom($entityTypeId) . "
			WHERE " . $where . "
			ORDER BY i.ID DESC
			LIMIT " . $limit;

		try
		{
			$rows = $connection->query($sql)->fetchAll();
		}
		catch (\Throwable $e)
		{
			AddMessage2Log('fg:proekty.map missing: ' . $e->getMessage());

			return ['items' => [], 'total' => 0];
		}

		$items = [];

		foreach ($rows as $row)
		{
			$title = trim((string)$row['OBJECT_NAME']);
			if ($title === '')
			{
				$title = trim((string)$row['TITLE']);
			}

			$sum = (float)$row['PROJECT_OPPORTUNITY'];

			$items[] = [
				'id' => (int)$row['ID'],
				'title' => mb_substr($title, 0, 160),
				'address' => (string)$row['ADDRESS_FULL'],
				'region' => (string)$row['REGION'],
				'locality' => (string)$row['LOCALITY'],
				'created' => self::formatCreated((string)$row['CREATED_TIME']),
				'type' => (string)$row['TYPE_NAME'],
				'stage' => [
					'name' => (string)$row['STAGE_NAME'],
					'color' => (string)$row['STAGE_COLOR'],
				],
				'project' => [
					'id' => (int)$row['PROJECT_ID'],
					'title' => (string)$row['PROJECT_TITLE'],
				],
				'sum' => $sum > 0 ? self::money($sum, (string)$row['PROJECT_CURRENCY']) : '',
			];
		}

		$total = count($items) < $limit
			? count($items)
			: $this->countPoints($entityTypeId, $filter, false);

		if ($total === 0 && $items !== [])
		{
			$total = count($items);
		}

		return ['items' => $items, 'total' => $total];
	}

	/**
	 * Выборка точек объектов одним запросом
	 *
	 * @param int $entityTypeId тип смарт-процесса объектов
	 * @param array<string, mixed> $filter условия выборки
	 * @param int $limit максимальное количество точек
	 * @param bool $light краткий или полный набор полей
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function fetchPoints(int $entityTypeId, array $filter, int $limit, bool $light): array
	{
		if (!Loader::includeModule('crm') || !$this->canReadType($entityTypeId))
		{
			return [];
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();

		$where = $this->buildWhere($helper, $entityTypeId, $filter, true);
		if ($where === null)
		{
			return [];
		}

		$sql = "
			SELECT
				i.ID AS ID,
				i.TITLE AS TITLE,
				i.UF_CRM_35_OBJECT_NAME AS OBJECT_NAME,
				i.UF_CRM_35_ADDRESS_FULL AS ADDRESS_FULL,
				i.UF_CRM_35_ADDRESS_LATITUDE AS LAT,
				i.UF_CRM_35_ADDRESS_LONGITUDE AS LON,
				i.UF_CRM_35_ADRESS_MAP AS MAP_VALUE,
				i.UF_CRM_35_OBJECT_TYPE AS TYPE_ID,
				i.STAGE_ID AS STAGE_ID,
				i.ASSIGNED_BY_ID AS OBJECT_ASSIGNED,
				i.CREATED_TIME AS CREATED_TIME,
				i.UF_CRM_35_ADDRESS_REGION AS REGION,
				i.UF_CRM_35_ADDRESS_LOCALITY AS LOCALITY,
				i.UF_CRM_35_ADDRESS_COUNTRY AS COUNTRY,
				e.VALUE AS TYPE_NAME,
				s.NAME AS STAGE_NAME,
				s.COLOR AS STAGE_COLOR,
				p.ID AS PROJECT_ID,
				p.TITLE AS PROJECT_TITLE,
				p.ASSIGNED_BY_ID AS PROJECT_ASSIGNED,
				p.OPPORTUNITY AS PROJECT_OPPORTUNITY,
				p.CURRENCY_ID AS PROJECT_CURRENCY
			FROM " . $this->buildFrom($entityTypeId) . "
			WHERE " . $where . "
			ORDER BY i.ID DESC
			LIMIT " . (int)$limit;

		try
		{
			$rows = $connection->query($sql)->fetchAll();
		}
		catch (\Throwable $e)
		{
			AddMessage2Log('fg:proekty.map points: ' . $e->getMessage());

			return [];
		}

		$result = [];
		$users = [];

		foreach ($rows as $row)
		{
			$lat = (float)$row['LAT'];
			$lon = (float)$row['LON'];

			if (($lat === 0.0 || $lon === 0.0) && (string)($row['MAP_VALUE'] ?? '') !== '')
			{
				$mapParts = explode('|', (string)$row['MAP_VALUE']);
				$coords = array_map('trim', explode(';', (string)($mapParts[1] ?? '')));

				if (count($coords) === 2 && is_numeric($coords[0]) && is_numeric($coords[1]))
				{
					$lat = (float)$coords[0];
					$lon = (float)$coords[1];

					if (trim((string)$row['ADDRESS_FULL']) === '' && trim((string)($mapParts[0] ?? '')) !== '')
					{
						$row['ADDRESS_FULL'] = trim((string)$mapParts[0]);
					}
				}
			}

			if ($lat === 0.0 || $lon === 0.0)
			{
				continue;
			}

			$title = trim((string)$row['OBJECT_NAME']);
			if ($title === '')
			{
				$title = trim((string)$row['TITLE']);
			}

			if ($light)
			{
				$result[] = [
					'id' => (int)$row['ID'],
					'lat' => $lat,
					'lon' => $lon,
					'title' => mb_substr($title, 0, 120),
					'address' => (string)$row['ADDRESS_FULL'],
					'typeId' => (int)$row['TYPE_ID'],
					'typeName' => (string)$row['TYPE_NAME'],
					'stageName' => (string)$row['STAGE_NAME'],
					'stageColor' => (string)$row['STAGE_COLOR'],
					'type' => [
						'id' => (int)$row['TYPE_ID'],
						'name' => (string)$row['TYPE_NAME'],
					],
					'stage' => [
						'id' => (string)$row['STAGE_ID'],
						'name' => (string)$row['STAGE_NAME'],
						'color' => (string)$row['STAGE_COLOR'],
					],
				];

				continue;
			}

			$assignedId = (int)$row['PROJECT_ASSIGNED'];
			if ($assignedId <= 0)
			{
				$assignedId = (int)$row['OBJECT_ASSIGNED'];
			}

			if (!isset($users[$assignedId]))
			{
				$users[$assignedId] = self::getAssignedInfo($assignedId);
			}

			$projectSum = (float)$row['PROJECT_OPPORTUNITY'];

			$result[] = [
				'id' => (int)$row['ID'],
				'title' => mb_substr($title, 0, 120),
				'address' => (string)$row['ADDRESS_FULL'],
				'lat' => $lat,
				'lon' => $lon,
				'mapUrl' => self::tileUrl($lat, $lon),
				'created' => (string)$row['CREATED_TIME'],
				'createdFormatted' => self::formatCreated((string)$row['CREATED_TIME']),
				'region' => (string)$row['REGION'],
				'locality' => (string)$row['LOCALITY'],
				'country' => (string)$row['COUNTRY'],
				'type' => [
					'id' => (int)$row['TYPE_ID'],
					'name' => (string)$row['TYPE_NAME'],
				],
				'stage' => [
					'id' => (string)$row['STAGE_ID'],
					'name' => (string)$row['STAGE_NAME'],
					'color' => (string)$row['STAGE_COLOR'],
				],
				'project' => [
					'id' => (int)$row['PROJECT_ID'],
					'title' => (string)$row['PROJECT_TITLE'],
					'opportunity' => [
						'value' => $projectSum,
						'formatted' => $projectSum > 0 ? self::money($projectSum, (string)$row['PROJECT_CURRENCY']) : '',
					],
					'assigned' => $users[$assignedId],
				],
				'assigned' => $users[$assignedId],
			];

			$context = $this->getObjectContext((int)$row['ID'], (int)$row['PROJECT_ID']);
			$result[count($result) - 1]['client'] = $context['client'];
			$result[count($result) - 1]['requests'] = $context['requests'];
			$result[count($result) - 1]['requestsTotal'] = $context['requestsTotal'];
			$result[count($result) - 1]['proposals'] = $context['proposals'];
			$result[count($result) - 1]['proposalsTotal'] = $context['proposalsTotal'];
		}

		return $result;
	}

	/**
	 * Построение общего FROM с проектом типом и стадией
	 *
	 * @param int $entityTypeId тип смарт-процесса объектов
	 */
	private function buildFrom(int $entityTypeId): string
	{
		return "b_crm_dynamic_items_" . $entityTypeId . " i
			LEFT JOIN b_user_field_enum e
				ON e.ID = i.UF_CRM_35_OBJECT_TYPE
			LEFT JOIN b_crm_status s
				ON s.ENTITY_ID = '" . self::STAGE_ENTITY_ID . "' AND s.STATUS_ID = i.STAGE_ID
			LEFT JOIN (
				SELECT DST_ENTITY_ID, MIN(SRC_ENTITY_ID) AS SRC_ENTITY_ID
				FROM b_crm_entity_relation
				WHERE
					SRC_ENTITY_TYPE_ID = " . self::PROJECT_ENTITY_TYPE_ID . "
					AND DST_ENTITY_TYPE_ID = " . $entityTypeId . "
					AND RELATION_TYPE = 'BINDING'
				GROUP BY DST_ENTITY_ID
			) r ON r.DST_ENTITY_ID = i.ID
			LEFT JOIN b_crm_dynamic_items_185 p ON p.ID = r.SRC_ENTITY_ID";
	}

	/**
	 * Построение условия WHERE по фильтрам
	 *
	 * @param SqlHelper $helper помощник экранирования
	 * @param int $entityTypeId тип смарт-процесса объектов
	 * @param array<string, mixed> $filter условия выборки
	 * @param bool $requirePoint учитывать только объекты с координатами
	 */
	private function buildWhere(
		SqlHelper $helper,
		int $entityTypeId,
		array $filter,
		bool $requirePoint = true
	): ?string
	{
		$hasCoordinates = "("
			. "i.UF_CRM_35_ADDRESS_LATITUDE IS NOT NULL AND i.UF_CRM_35_ADDRESS_LATITUDE <> '' AND i.UF_CRM_35_ADDRESS_LATITUDE <> '0'"
			. " AND i.UF_CRM_35_ADDRESS_LONGITUDE IS NOT NULL AND i.UF_CRM_35_ADDRESS_LONGITUDE <> '' AND i.UF_CRM_35_ADDRESS_LONGITUDE <> '0'"
			. ")";

		$hasMapValue = "(i.UF_CRM_35_ADRESS_MAP IS NOT NULL AND i.UF_CRM_35_ADRESS_MAP <> '')";

		$conditions = $requirePoint
			? ["(" . $hasCoordinates . " OR " . $hasMapValue . ")"]
			: ["NOT " . $hasCoordinates . " AND NOT " . $hasMapValue];

		$id = (int)($filter['id'] ?? 0);
		if ($id > 0)
		{
			$conditions[] = 'i.ID = ' . $id;
		}

		$projectId = (int)($filter['projectId'] ?? 0);
		if ($projectId > 0)
		{
			$conditions[] = "EXISTS (
				SELECT 1 FROM b_crm_entity_relation rr
				WHERE
					rr.SRC_ENTITY_TYPE_ID = " . self::PROJECT_ENTITY_TYPE_ID . "
					AND rr.SRC_ENTITY_ID = " . $projectId . "
					AND rr.DST_ENTITY_TYPE_ID = " . $entityTypeId . "
					AND rr.DST_ENTITY_ID = i.ID
					AND rr.RELATION_TYPE = 'BINDING'
			)";
		}

		$typeIds = array_values(array_filter(
			array_map('intval', (array)($filter['typeId'] ?? [])),
			static fn(int $value): bool => $value > 0
		));
		if ($typeIds !== [])
		{
			$conditions[] = 'i.UF_CRM_35_OBJECT_TYPE IN (' . implode(',', $typeIds) . ')';
		}

		$stageIds = array_values(array_filter(
			array_map(static fn($value): string => trim((string)$value), (array)($filter['stageId'] ?? [])),
			static fn(string $value): bool => $value !== ''
		));
		if ($stageIds !== [])
		{
			$quoted = array_map(
				static fn(string $value): string => "'" . $helper->forSql($value) . "'",
				$stageIds
			);
			$conditions[] = 'i.STAGE_ID IN (' . implode(',', $quoted) . ')';
		}

		$sumFrom = isset($filter['sumFrom']) && $filter['sumFrom'] !== '' ? (float)$filter['sumFrom'] : null;
		$sumTo = isset($filter['sumTo']) && $filter['sumTo'] !== '' ? (float)$filter['sumTo'] : null;

		// Сумма — проектная: у объекта своей суммы нет.
		if ($sumFrom !== null || $sumTo !== null)
		{
			$sumConditions = [];

			if ($sumFrom !== null)
			{
				$sumConditions[] = 'pp.OPPORTUNITY >= ' . $sumFrom;
			}

			if ($sumTo !== null)
			{
				$sumConditions[] = 'pp.OPPORTUNITY <= ' . $sumTo;
			}

			$conditions[] = "EXISTS (
				SELECT 1 FROM b_crm_entity_relation rr
				INNER JOIN b_crm_dynamic_items_185 pp ON pp.ID = rr.SRC_ENTITY_ID
				WHERE
					rr.SRC_ENTITY_TYPE_ID = " . self::PROJECT_ENTITY_TYPE_ID . "
					AND rr.DST_ENTITY_TYPE_ID = " . $entityTypeId . "
					AND rr.DST_ENTITY_ID = i.ID
					AND rr.RELATION_TYPE = 'BINDING'
					AND " . implode(' AND ', $sumConditions) . "
			)";
		}

		$regionCode = trim((string)($filter['regionCode'] ?? ''));
		if ($regionCode !== '')
		{
			$conditions[] = "i.UF_CRM_35_ADDRESS_REGION_CODE = '" . $helper->forSql($regionCode) . "'";
		}

		$locality = trim((string)($filter['locality'] ?? ''));
		if ($locality !== '')
		{
			$conditions[] = "i.UF_CRM_35_ADDRESS_LOCALITY = '" . $helper->forSql($locality) . "'";
		}

		$responsibleId = (int)($filter['responsibleId'] ?? 0);
		if ($responsibleId > 0)
		{
			$conditions[] = 'COALESCE(p.ASSIGNED_BY_ID, i.ASSIGNED_BY_ID) = ' . $responsibleId;
		}

		$search = trim((string)($filter['search'] ?? ''));
		if ($search !== '')
		{
			$like = "'%" . $helper->forSql($search) . "%'";
			$conditions[] = "(
				i.TITLE LIKE " . $like . "
				OR i.UF_CRM_35_OBJECT_NAME LIKE " . $like . "
				OR i.UF_CRM_35_ADDRESS_FULL LIKE " . $like . "
				OR e.VALUE LIKE " . $like . "
				OR p.TITLE LIKE " . $like . "
			)";
		}

		return implode(' AND ', $conditions);
	}

	/**
	 * Проверка права чтения объектов типа
	 *
	 * @param int $entityTypeId тип сущности
	 */
	private function canReadType(int $entityTypeId): bool
	{
		try
		{
			$permissions = \Bitrix\Crm\Service\Container::getInstance()->getUserPermissions();

			return $permissions->entityType()->canReadItems($entityTypeId);
		}
		catch (\Throwable $e)
		{
			AddMessage2Log('fg:proekty.map permissions: ' . $e->getMessage());

			return true;
		}
	}

	/**
	 * Проверка права чтения конкретного объекта
	 *
	 * @param int $id идентификатор объекта
	 * @param int $entityTypeId тип сущности
	 */
	private function canReadItem(int $id, int $entityTypeId): bool
	{
		try
		{
			return \Bitrix\Crm\Service\Container::getInstance()
				->getUserPermissions()
				->item()
				->canRead($entityTypeId, $id);
		}
		catch (\Throwable $e)
		{
			AddMessage2Log('fg:proekty.map item permissions: ' . $e->getMessage());

			return true;
		}
	}

	/**
	 * Форматирование даты создания в формат пользователя
	 *
	 * @param string $created дата создания
	 */
	private static function formatCreated(string $created): string
	{
		$timestamp = \MakeTimeStamp($created);

		if ($timestamp <= 0)
		{
			return $created;
		}

		try
		{
			return \Bitrix\Main\Type\DateTime::createFromTimestamp($timestamp)
				->toUserTime()
				->format('d.m.Y H:i');
		}
		catch (\Throwable $e)
		{
			return $created;
		}
	}

	/**
	 * Получение всех проектов привязанных к объекту
	 *
	 * @param int $objectId идентификатор объекта
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function getObjectProjects(int $objectId): array
	{
		$rows = Application::getConnection()->query("
			SELECT DISTINCT
				p.ID AS ID,
				p.TITLE AS TITLE,
				p.OPPORTUNITY AS OPPORTUNITY,
				p.CURRENCY_ID AS CURRENCY_ID,
				p.ASSIGNED_BY_ID AS ASSIGNED_BY_ID
			FROM b_crm_entity_relation r
			INNER JOIN b_crm_dynamic_items_185 p ON p.ID = r.SRC_ENTITY_ID
			WHERE
				r.SRC_ENTITY_TYPE_ID = " . self::PROJECT_ENTITY_TYPE_ID . "
				AND r.DST_ENTITY_TYPE_ID = " . self::OBJECT_ENTITY_TYPE_ID . "
				AND r.DST_ENTITY_ID = " . $objectId . "
				AND r.RELATION_TYPE = 'BINDING'
			ORDER BY p.ID ASC
		")->fetchAll();

		$result = [];

		foreach ($rows as $row)
		{
			$sum = (float)$row['OPPORTUNITY'];

			$result[] = [
				'id' => (int)$row['ID'],
				'title' => (string)$row['TITLE'],
				'opportunity' => [
					'value' => $sum,
					'formatted' => $sum > 0 ? self::money($sum, (string)$row['CURRENCY_ID']) : '',
				],
				'assigned' => self::getAssignedInfo((int)$row['ASSIGNED_BY_ID']),
			];
		}

		return $result;
	}

	/**
	 * Получение ссылки на статичный тайл OSM по координатам
	 *
	 * @param float $latitude широта
	 * @param float $longitude долгота
	 */
	private static function tileUrl(float $latitude, float $longitude): string
	{
		if ($latitude === 0.0 && $longitude === 0.0)
		{
			return '';
		}

		$zoom = 13;
		$n = 2 ** $zoom;
		$x = (int)floor(($longitude + 180) / 360 * $n);
		$latRad = $latitude * M_PI / 180;
		$y = (int)floor((1 - log(tan($latRad) + 1 / cos($latRad)) / M_PI) / 2 * $n);

		return 'https://tile.openstreetmap.org/' . $zoom . '/' . $x . '/' . $y . '.png';
	}

	/**
	 * Форматирование суммы с валютой
	 *
	 * @param float $sum сумма
	 * @param string $currencyId код валюты
	 */
	private static function money(float $sum, string $currencyId): string
	{
		try
		{
			return (string)\CCrmCurrency::MoneyToString($sum, $currencyId !== '' ? $currencyId : null);
		}
		catch (\Throwable $e)
		{
			return number_format($sum, 2, '.', ' ') . ' ' . $currencyId;
		}
	}

	/**
	 * Получение запросов предложений и клиента объекта
	 *
	 * @param int $objectId идентификатор объекта
	 * @param int $projectId идентификатор проекта
	 *
	 * @return array{
	 *     client: array<string, mixed>|null,
	 *     requests: array<int, array<string, mixed>>,
	 *     requestsTotal: int,
	 *     proposals: array<int, array<string, mixed>>,
	 *     proposalsTotal: int
	 * }
	 */
	/**
	 * Имя поля «Объекты» в проектных запросах (CRM_89), если оно есть на портале.
	 */
	private function resolveRequestsObjectField(): ?string
	{
		try
		{
			$connection = Application::getConnection();

			$rows = $connection->query("
				SELECT FIELD_NAME
				FROM b_user_field
				WHERE ENTITY_ID = 'CRM_89'
				  AND USER_TYPE_ID IN ('crm', 'crm_child')
				  AND SETTINGS LIKE '%DYNAMIC_164%'
				ORDER BY ID
				LIMIT 1
			")->fetchAll();

			$fieldName = (string)($rows[0]['FIELD_NAME'] ?? '');

			if ($fieldName === '' || !preg_match('/^UF_[A-Z0-9_]+$/', $fieldName))
			{
				return null;
			}

			$columns = $connection->query(
				"SHOW COLUMNS FROM b_crm_dynamic_items_1204 LIKE '" . $fieldName . "'"
			)->fetchAll();

			return $columns === [] ? null : $fieldName;
		}
		catch (\Throwable $e)
		{
			return null;
		}
	}

	private function getObjectContext(int $objectId, int $projectId): array
	{
		$empty = [
			'client' => null,
			'requests' => [],
			'requestsTotal' => 0,
			'proposals' => [],
			'proposalsTotal' => 0,
		];

		if ($objectId <= 0)
		{
			return $empty;
		}

		$connection = Application::getConnection();

		// Предложения проекта
		$proposalIds = [];

		if ($projectId > 0)
		{
			$rows = $connection->query("
				SELECT DST_ENTITY_ID AS ID
				FROM b_crm_entity_relation
				WHERE
					SRC_ENTITY_TYPE_ID = 185
					AND SRC_ENTITY_ID = " . $projectId . "
					AND DST_ENTITY_TYPE_ID = 1246
					AND RELATION_TYPE = 'BINDING'
			")->fetchAll();

			foreach ($rows as $row)
			{
				$proposalIds[(int)$row['ID']] = true;
			}
		}

		// Запросы: привязанные к предложениям проекта + запросы, где в поле указан этот объект
		$requestIds = [];

		if ($proposalIds !== [])
		{
			$rows = $connection->query("
				SELECT DISTINCT SRC_ENTITY_ID AS ID
				FROM b_crm_entity_relation
				WHERE
					SRC_ENTITY_TYPE_ID = 1204
					AND DST_ENTITY_TYPE_ID = 1246
					AND RELATION_TYPE = 'BINDING'
					AND DST_ENTITY_ID IN (" . implode(',', array_keys($proposalIds)) . ")
			")->fetchAll();

			foreach ($rows as $row)
			{
				$requestIds[(int)$row['ID']] = true;
			}
		}

		$requestsObjectField = $this->resolveRequestsObjectField();

		if ($requestsObjectField !== null)
		{
			try
			{
				$rows = $connection->query("
					SELECT ID
					FROM b_crm_dynamic_items_1204
					WHERE " . $requestsObjectField . " LIKE '%Ta4_" . $objectId . "\"%'
				")->fetchAll();

				foreach ($rows as $row)
				{
					$requestIds[(int)$row['ID']] = true;
				}
			}
			catch (\Throwable $e)
			{
				AddMessage2Log('fg:proekty.map requests field: ' . $e->getMessage());
			}
		}

		// Предложения этих запросов
		if ($requestIds !== [])
		{
			$rows = $connection->query("
				SELECT DST_ENTITY_ID AS ID
				FROM b_crm_entity_relation
				WHERE
					SRC_ENTITY_TYPE_ID = 1204
					AND SRC_ENTITY_ID IN (" . implode(',', array_keys($requestIds)) . ")
					AND DST_ENTITY_TYPE_ID = 1246
					AND RELATION_TYPE = 'BINDING'
			")->fetchAll();

			foreach ($rows as $row)
			{
				$proposalIds[(int)$row['ID']] = true;
			}
		}

		$result = $empty;
		$result['client'] = $this->getProjectClient($projectId);
		$result['requestsTotal'] = count($requestIds);
		$result['proposalsTotal'] = count($proposalIds);

		$result['requests'] = $this->fetchItems(1204, array_keys($requestIds), 10);
		$result['proposals'] = $this->fetchItems(1246, array_keys($proposalIds), 10);

		return $result;
	}

	/**
	 * Получение кратких данных элементов смарт-процесса
	 *
	 * @param int $entityTypeId тип сущности
	 * @param int[] $ids идентификаторы элементов
	 * @param int $limit максимальное количество элементов
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function fetchItems(int $entityTypeId, array $ids, int $limit): array
	{
		if ($ids === [])
		{
			return [];
		}

		$ids = array_slice($ids, 0, 50);
		$table = 'b_crm_dynamic_items_' . $entityTypeId;

		$rows = Application::getConnection()->query("
			SELECT ID, TITLE, STAGE_ID, OPPORTUNITY, CURRENCY_ID, ASSIGNED_BY_ID, CREATED_TIME
			FROM " . $table . "
			WHERE ID IN (" . implode(',', $ids) . ")
			ORDER BY ID DESC
		")->fetchAll();

		$statuses = $this->getStatuses($entityTypeId);
		$result = [];

		foreach ($rows as $row)
		{
			$stageId = (string)$row['STAGE_ID'];
			$stage = $statuses[$stageId] ?? ['name' => $stageId, 'color' => '#8b97a8', 'semantics' => ''];
			$sum = (float)$row['OPPORTUNITY'];

			$result[] = [
				'id' => (int)$row['ID'],
				'title' => mb_substr(trim((string)$row['TITLE']), 0, 120),
				'created' => (string)$row['CREATED_TIME'],
				'stage' => [
					'id' => $stageId,
					'name' => $stage['name'],
					'color' => $stage['color'],
					'semantics' => $stage['semantics'],
				],
				'opportunity' => [
					'value' => $sum,
					'formatted' => $sum > 0 ? self::money($sum, (string)$row['CURRENCY_ID']) : '',
				],
				'assigned' => self::getAssignedInfo((int)$row['ASSIGNED_BY_ID']),
			];
		}

		return array_slice($result, 0, $limit);
	}

	/**
	 * Получение стадий смарт-процесса по типу
	 *
	 * @param int $entityTypeId тип сущности
	 *
	 * @return array<string, array{name: string, color: string, semantics: string}>
	 */
	private function getStatuses(int $entityTypeId): array
	{
		$cacheKey = 'statuses_' . $entityTypeId;

		if (isset($this->statusCache[$cacheKey]))
		{
			return $this->statusCache[$cacheKey];
		}

		$rows = Application::getConnection()->query("
			SELECT STATUS_ID, NAME, COLOR, SEMANTICS
			FROM b_crm_status
			WHERE ENTITY_ID LIKE 'DYNAMIC_" . $entityTypeId . "_STAGE_%'
		")->fetchAll();

		$map = [];

		foreach ($rows as $row)
		{
			$map[(string)$row['STATUS_ID']] = [
				'name' => (string)$row['NAME'],
				'color' => (string)$row['COLOR'],
				'semantics' => (string)($row['SEMANTICS'] ?? ''),
			];
		}

		return $this->statusCache[$cacheKey] = $map;
	}

	/**
	 * Получение клиента проекта с телефонами и почтами
	 *
	 * @param int $projectId идентификатор проекта
	 *
	 * @return array<string, mixed>|null
	 */
	private function getProjectClient(int $projectId): ?array
	{
		if ($projectId <= 0)
		{
			return null;
		}

		$project = Application::getConnection()->query(
			"SELECT COMPANY_ID, CONTACT_ID FROM b_crm_dynamic_items_185 WHERE ID = " . $projectId
		)->fetch();

		if (!is_array($project))
		{
			return null;
		}

		$client = [];

		$companyId = (int)$project['COMPANY_ID'];

		if ($companyId > 0)
		{
			$company = Application::getConnection()->query(
				"SELECT ID, TITLE FROM b_crm_company WHERE ID = " . $companyId
			)->fetch();

			if (is_array($company))
			{
				$client['company'] = [
					'id' => $companyId,
					'name' => (string)$company['TITLE'],
					'url' => '/crm/company/details/' . $companyId . '/',
					'phones' => $this->getMultiValues('COMPANY', $companyId, 'PHONE'),
					'emails' => $this->getMultiValues('COMPANY', $companyId, 'EMAIL'),
				];
			}
		}

		$contactId = (int)$project['CONTACT_ID'];

		if ($contactId > 0)
		{
			$contact = Application::getConnection()->query(
				"SELECT ID, NAME, LAST_NAME, SECOND_NAME FROM b_crm_contact WHERE ID = " . $contactId
			)->fetch();

			if (is_array($contact))
			{
				$name = trim(
					(string)$contact['NAME'] . ' ' . (string)$contact['LAST_NAME'] . ' ' . (string)$contact['SECOND_NAME']
				);

				$client['contact'] = [
					'id' => $contactId,
					'name' => $name !== '' ? $name : ('Контакт #' . $contactId),
					'url' => '/crm/contact/details/' . $contactId . '/',
					'phones' => $this->getMultiValues('CONTACT', $contactId, 'PHONE'),
					'emails' => $this->getMultiValues('CONTACT', $contactId, 'EMAIL'),
				];
			}
		}

		return $client === [] ? null : $client;
	}

	/**
	 * Получение множественных значений полей компании или контакта
	 *
	 * @param string $entityId тип сущности
	 * @param int $elementId идентификатор элемента
	 * @param string $typeId код поля
	 * @return string[]
	 */
	private function getMultiValues(string $entityId, int $elementId, string $typeId): array
	{
		$rows = Application::getConnection()->query("
			SELECT VALUE
			FROM b_crm_field_multi
			WHERE ENTITY_ID = '" . $this->escape($entityId) . "'
				AND ELEMENT_ID = " . $elementId . "
				AND TYPE_ID = '" . $this->escape($typeId) . "'
			ORDER BY ID
			LIMIT 5
		")->fetchAll();

		return array_values(array_map(static fn(array $row): string => (string)$row['VALUE'], $rows));
	}

	/**
	 * Экранирование строки для SQL-запроса
	 *
	 * @param string $value исходное значение
	 */
	private function escape(string $value): string
	{
		return Application::getConnection()->getSqlHelper()->forSql($value);
	}

	/**
	 * Получение имени аватара и ссылки ответственного
	 *
	 * @param int $userId идентификатор пользователя
	 *
	 * @return array{id:int, name:string, avatar:string, url:string}
	 */
	private static function getAssignedInfo(int $userId): array
	{
		if ($userId <= 0)
		{
			return ['id' => 0, 'name' => '', 'avatar' => '', 'url' => ''];
		}

		$user = \CUser::GetByID($userId)->Fetch();

		if (!is_array($user))
		{
			return ['id' => $userId, 'name' => '', 'avatar' => '', 'url' => ''];
		}

		$avatar = '';

		if (!empty($user['PERSONAL_PHOTO']))
		{
			$file = \CFile::ResizeImageGet(
				(int)$user['PERSONAL_PHOTO'],
				['width' => 80, 'height' => 80],
				BX_RESIZE_IMAGE_EXACT
			);

			if (is_array($file) && !empty($file['src']))
			{
				$avatar = (string)$file['src'];
			}
		}

		$name = trim((string)$user['NAME'] . ' ' . (string)$user['LAST_NAME']);
		if ($name === '')
		{
			$name = (string)($user['LOGIN'] ?? '');
		}

		return [
			'id' => $userId,
			'name' => $name,
			'avatar' => $avatar,
			'url' => '/company/personal/user/' . $userId . '/',
		];
	}
}
