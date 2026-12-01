<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Application;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Loader;
use Bitrix\Main\UI\Extension;
use Fg\UserField\AddressTypeMapAddressDaData\Controller\Projects as ProjectsController;

/**
 * Компонент страницы карты объектов рабочего места Проекты
 */
final class FgProektyMapComponent extends CBitrixComponent implements Controllerable
{
	private const ENTITY_TYPE_ID = 164;
	private const PROJECT_ENTITY_TYPE_ID = 185;
	private const MAX_POINTS = 3000;

	/**
	 * Настройка префильтров AJAX-действий компонента
	 *
	 * @return array<string, array<string, array<int, object>>>
	 */
	public function configureActions(): array
	{
		$prefilters = [
			new ActionFilter\Authentication(),
			new ActionFilter\Csrf(),
			new ActionFilter\CloseSession(),
		];

		return [
			'points' => ['+prefilters' => $prefilters],
			'point' => ['+prefilters' => $prefilters],
			'missing' => ['+prefilters' => $prefilters],
		];
	}

	/**
	 * Получение точек карты и общего количества объектов по фильтру
	 *
	 * @param array<string, mixed> $filter условия выборки объектов
	 * @param int $limit максимальное количество точек
	 * @return array{items: array<int, array<string, mixed>>, total: int, truncated: bool}
	 */
	public function pointsAction(array $filter = [], int $limit = self::MAX_POINTS): array
	{
		$limit = max(1, min(self::MAX_POINTS, $limit));
		$controller = new ProjectsController();
		$items = $controller->pointsAction(self::ENTITY_TYPE_ID, $filter, $limit, true);
		$total = count($items) < $limit
			? count($items)
			: $controller->countPoints(self::ENTITY_TYPE_ID, $filter, true);

		// Недоступный подсчёт даёт признак усечения вместо ложного нуля
		$truncated = $total > count($items);

		if ($total === 0 && $items !== [])
		{
			$total = count($items);
			$truncated = count($items) >= $limit;
		}

		return [
			'items' => $items,
			'total' => $total,
			'truncated' => $truncated,
		];
	}

	/**
	 * Получение объектов без координат которые не попадают на карту
	 *
	 * @param array<string, mixed> $filter условия выборки объектов
	 * @param int $limit максимальное количество объектов
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function missingAction(array $filter = [], int $limit = 200): array
	{
		return (new ProjectsController())->missingPointsAction(self::ENTITY_TYPE_ID, $filter, $limit);
	}

	/**
	 * Получение полных данных одной точки для карточки
	 *
	 * @param int $id идентификатор объекта
	 * @return array<string, mixed>|null
	 */
	public function pointAction(int $id = 0): ?array
	{
		return (new ProjectsController())->pointAction($id, self::ENTITY_TYPE_ID);
	}

	/**
	 * Загрузка модулей и сбор данных страницы карты объектов
	 */
	public function executeComponent(): void
	{
		Loader::includeModule('crm');
		Loader::includeModule('location');
		Loader::includeModule('fileman');

		Extension::load([
			'location.core',
			'location.widget',
			'location.source',
			'main.core',
			'main.core.events',
			'ui.design-tokens',
			'fg.proektymaps',
		]);

		$this->arResult['ENTITY_TYPE_ID'] = self::ENTITY_TYPE_ID;
		$this->arResult['PROJECTS'] = $this->getProjects();
		$this->arResult['TYPES'] = $this->getObjectTypes();
		$this->arResult['STAGES'] = $this->getStages();
		$this->arResult['REGIONS'] = $this->getRegions();
		$this->arResult['LOCALITIES'] = $this->getLocalities();
		$this->arResult['RESPONSIBLES'] = $this->getResponsibles();
		$this->arResult['TOTAL'] = $this->getTotal();
		$this->arResult['TABS'] = $this->getTabs();

		$this->includeComponentTemplate();
	}

	/**
	 * Получение проектов которые имеют привязанные объекты
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function getProjects(): array
	{
		$sql = "
			SELECT
				r.SRC_ENTITY_ID AS ID,
				MAX(p.TITLE) AS TITLE,
				COUNT(DISTINCT r.DST_ENTITY_ID) AS CNT
			FROM b_crm_entity_relation r
			INNER JOIN b_crm_dynamic_items_185 p ON p.ID = r.SRC_ENTITY_ID
			WHERE
				r.SRC_ENTITY_TYPE_ID = " . self::PROJECT_ENTITY_TYPE_ID . "
				AND r.DST_ENTITY_TYPE_ID = " . self::ENTITY_TYPE_ID . "
				AND r.RELATION_TYPE = 'BINDING'
			GROUP BY r.SRC_ENTITY_ID
			ORDER BY TITLE ASC
		";

		return $this->fetchAll($sql);
	}

	/**
	 * Получение типов объектов с количеством
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function getObjectTypes(): array
	{
		$sql = "
			SELECT
				e.ID AS ID,
				e.VALUE AS VALUE,
				COUNT(i.ID) AS CNT
			FROM b_user_field_enum e
			INNER JOIN b_user_field f ON f.ID = e.USER_FIELD_ID
			LEFT JOIN b_crm_dynamic_items_164 i ON i.UF_CRM_35_OBJECT_TYPE = e.ID
			WHERE
				f.ENTITY_ID = 'CRM_35'
				AND f.FIELD_NAME = 'UF_CRM_35_OBJECT_TYPE'
			GROUP BY e.ID, e.VALUE, e.SORT
			ORDER BY e.SORT ASC
		";

		return $this->fetchAll($sql);
	}

	/**
	 * Получение стадий объектов смарт-процесса с количеством
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function getStages(): array
	{
		$sql = "
			SELECT
				s.STATUS_ID AS ID,
				s.NAME AS NAME,
				s.COLOR AS COLOR,
				COUNT(i.ID) AS CNT
			FROM b_crm_status s
			LEFT JOIN b_crm_dynamic_items_164 i ON i.STAGE_ID = s.STATUS_ID
			WHERE s.ENTITY_ID LIKE 'DYNAMIC_164_STAGE_%'
			GROUP BY s.STATUS_ID, s.NAME, s.COLOR, s.SORT
			ORDER BY s.SORT ASC, s.NAME ASC
		";

		return $this->fetchAll($sql);
	}

	/**
	 * Получение регионов по коду с количеством объектов
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function getRegions(): array
	{
		$sql = "
			SELECT
				UF_CRM_35_ADDRESS_REGION_CODE AS CODE,
				UF_CRM_35_ADDRESS_REGION AS NAME,
				COUNT(*) AS CNT
			FROM b_crm_dynamic_items_164
			WHERE
				UF_CRM_35_ADDRESS_REGION_CODE <> ''
				AND UF_CRM_35_ADDRESS_REGION <> ''
			GROUP BY UF_CRM_35_ADDRESS_REGION_CODE, UF_CRM_35_ADDRESS_REGION
			ORDER BY CNT DESC
		";

		$regions = [];

		foreach ($this->fetchAll($sql) as $row)
		{
			$code = (string)$row['CODE'];
			$count = (int)$row['CNT'];

			if (!isset($regions[$code]))
			{
				$regions[$code] = [
					'CODE' => $code,
					'NAME' => (string)$row['NAME'],
					'COUNT' => 0,
				];
			}

			$regions[$code]['COUNT'] += $count;
		}

		usort($regions, static fn(array $a, array $b): int => $a['NAME'] <=> $b['NAME']);

		return array_values($regions);
	}

	/**
	 * Получение городов с кодом региона и количеством объектов
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function getLocalities(): array
	{
		$sql = "
			SELECT
				UF_CRM_35_ADDRESS_LOCALITY AS NAME,
				UF_CRM_35_ADDRESS_REGION_CODE AS REGION_CODE,
				COUNT(*) AS CNT
			FROM b_crm_dynamic_items_164
			WHERE
				UF_CRM_35_ADDRESS_LOCALITY <> ''
			GROUP BY UF_CRM_35_ADDRESS_LOCALITY, UF_CRM_35_ADDRESS_REGION_CODE
			ORDER BY NAME ASC
		";

		return $this->fetchAll($sql);
	}

	/**
	 * Получение ответственных которые имеют объекты с координатами
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function getResponsibles(): array
	{
		$sql = "
			SELECT
				COALESCE(p.ASSIGNED_BY_ID, i.ASSIGNED_BY_ID) AS UID,
				COUNT(*) AS CNT
			FROM b_crm_dynamic_items_164 i
			LEFT JOIN (
				SELECT DST_ENTITY_ID, MIN(SRC_ENTITY_ID) AS SRC_ENTITY_ID
				FROM b_crm_entity_relation
				WHERE
					SRC_ENTITY_TYPE_ID = 185
					AND DST_ENTITY_TYPE_ID = 164
					AND RELATION_TYPE = 'BINDING'
				GROUP BY DST_ENTITY_ID
			) r ON r.DST_ENTITY_ID = i.ID
			LEFT JOIN b_crm_dynamic_items_185 p ON p.ID = r.SRC_ENTITY_ID
			WHERE
				i.UF_CRM_35_ADDRESS_LATITUDE <> ''
				AND i.UF_CRM_35_ADDRESS_LATITUDE <> '0'
			GROUP BY UID
			ORDER BY CNT DESC
		";

		$rows = $this->fetchAll($sql);
		$ids = [];

		foreach ($rows as $row)
		{
			$userId = (int)$row['UID'];

			if ($userId > 0)
			{
				$ids[$userId] = true;
			}
		}

		if ($ids === [])
		{
			return [];
		}

		$names = [];

		try
		{
			$users = \Bitrix\Main\UserTable::query()
				->setSelect(['ID', 'NAME', 'LAST_NAME', 'LOGIN'])
				->whereIn('ID', array_keys($ids))
				->fetchAll();

			foreach ($users as $user)
			{
				$name = trim((string)$user['LAST_NAME'] . ' ' . (string)$user['NAME']);

				if ($name === '')
				{
					$name = (string)$user['LOGIN'];
				}

				$names[(int)$user['ID']] = $name;
			}
		}
		catch (\Throwable $e)
		{
			AddMessage2Log('fg:proekty.map responsibles: ' . $e->getMessage());
		}

		$result = [];

		foreach ($rows as $row)
		{
			$userId = (int)$row['UID'];

			if ($userId <= 0)
			{
				continue;
			}

			$result[] = [
				'ID' => $userId,
				'NAME' => $names[$userId] ?? ('Пользователь #' . $userId),
				'COUNT' => (int)$row['CNT'],
			];
		}

		usort($result, static fn(array $a, array $b): int => strcasecmp($a['NAME'], $b['NAME']));

		return $result;
	}

	/**
	 * Подсчёт всех объектов и объектов с координатами
	 *
	 * @return array<string, int>
	 */
	private function getTotal(): array
	{
		$rows = $this->fetchAll("
			SELECT
				COUNT(*) AS TOTAL,
				SUM(
					CASE
						WHEN UF_CRM_35_ADDRESS_LATITUDE <> '' AND UF_CRM_35_ADDRESS_LATITUDE <> '0'
							AND UF_CRM_35_ADDRESS_LONGITUDE <> '' AND UF_CRM_35_ADDRESS_LONGITUDE <> '0'
						THEN 1 ELSE 0
					END
				) AS WITH_POINT
			FROM b_crm_dynamic_items_164
		");

		return [
			'TOTAL' => (int)($rows[0]['TOTAL'] ?? 0),
			'WITH_POINT' => (int)($rows[0]['WITH_POINT'] ?? 0),
			'WITHOUT_POINT' => max(
				0,
				(int)($rows[0]['TOTAL'] ?? 0) - (int)($rows[0]['WITH_POINT'] ?? 0)
			),
		];
	}

	/**
	 * Получение вкладок раздела Проекты для верхнего меню
	 *
	 * @return array<string, mixed>
	 */
	private function getTabs(): array
	{
		if (!Loader::includeModule('intranet'))
		{
			return [];
		}

		$manager = \Bitrix\Main\DI\ServiceLocator::getInstance()->get('intranet.customSection.manager');
		$sectionCode = 'proekty';

		$items = [];

		try
		{
			$pages = \Bitrix\Intranet\CustomSection\Entity\CustomSectionPageTable::getList([
				'filter' => ['CUSTOM_SECTION_ID' => 21],
				'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
				'select' => ['CODE', 'TITLE'],
			])->fetchAll();

			foreach ($pages as $page)
			{
				$items[] = [
					'ID' => (string)$page['CODE'],
					'TEXT' => (string)$page['TITLE'],
					'URL' => (string)$manager->getUrlForPage($sectionCode, (string)$page['CODE']),
					'IS_ACTIVE' => (string)$page['CODE'] === 'karta_obektov',
					'IS_DISABLED' => false,
				];
			}

			foreach ($manager->getSystemPages($sectionCode) as $systemPage)
			{
				$items[] = [
					'ID' => $systemPage->getCode(),
					'TEXT' => $systemPage->getTitle(),
					'URL' => (string)$manager->getUrlForPage($sectionCode, $systemPage->getCode()),
					'IS_ACTIVE' => false,
					'IS_DISABLED' => false,
				];
			}

			$id = $manager->getCustomSectionMenuId($sectionCode);
		}
		catch (\Throwable $e)
		{
			AddMessage2Log('fg:proekty.map tabs: ' . $e->getMessage());

			return [];
		}

		return [
			'ID' => $id,
			'ITEMS' => $items,
			'THEME' => 'air',
		];
	}

	/**
	 * Выполнение SQL-запроса с записью ошибки в лог
	 *
	 * @param string $sql текст запроса
	 * @return array<int, array<string, mixed>>
	 */
	private function fetchAll(string $sql): array
	{
		try
		{
			return Application::getConnection()->query($sql)->fetchAll();
		}
		catch (\Throwable $e)
		{
			AddMessage2Log('fg:proekty.map ' . $e->getMessage());

			return [];
		}
	}
}
