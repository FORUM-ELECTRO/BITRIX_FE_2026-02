<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Component\BaseUfComponent;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Contract\Controllerable;
use Fg\UserField\ElementTypeCrmChild\ChildItemService;
use Fg\UserField\ElementTypeCrmChild\ElementTypeCrmChild;

/**
 * Компонент поля привязки к дочерним элементам CRM
 */
class FgCrmChildFieldComponent extends BaseUfComponent implements Controllerable
{
	/**
	 * Получение идентификатора типа пользовательского поля
	 */
	protected static function getUserTypeId(): string
	{
		return ElementTypeCrmChild::USER_TYPE_ID;
	}

	/**
	 * Настройка префильтров AJAX-действий компонента
	 *
	 * @return array<string, array<string, array<int, object>>>
	 */
	public function configureActions(): array
	{
		return [
			'getList' => [
				'+prefilters' => [
					new ActionFilter\CloseSession(),
				],
			],
			'saveValue' => [
				'+prefilters' => [
					new ActionFilter\CloseSession(),
				],
			],
			'getNewest' => [
				'+prefilters' => [
					new ActionFilter\CloseSession(),
				],
			],
		];
	}

	/**
	 * Получение списка дочерних элементов для карточки
	 *
	 * @param int $entityTypeId тип дочерней сущности
	 * @param int $parentTypeId тип родительской сущности
	 * @param int $currentEntityTypeId тип текущей карточки
	 * @param int $currentEntityId идентификатор текущей карточки
	 * @return array<string, mixed>
	 */
	public function getListAction(
		int $entityTypeId,
		int $parentTypeId,
		int $currentEntityTypeId = 0,
		int $currentEntityId = 0,
		string $query = '',
		array $parentIds = []
	): array
	{
		return (new ChildItemService())->getList(
			$entityTypeId,
			$parentTypeId,
			$currentEntityTypeId,
			$currentEntityId,
			$query,
			$parentIds
		);
	}

	/**
	 * Получение последнего созданного дочернего элемента
	 *
	 * @param int $entityTypeId тип дочерней сущности
	 * @param int $parentTypeId тип родительской сущности
	 * @param int $parentId идентификатор родительского элемента
	 * @return array<string, mixed>
	 */
	public function getNewestAction(int $entityTypeId, int $parentTypeId = 0, int $parentId = 0): array
	{
		return ['item' => (new ChildItemService())->getNewest($entityTypeId, $parentTypeId, $parentId)];
	}

	/**
	 * Сохранение выбранного значения в поле карточки
	 *
	 * @param int $entityTypeId тип сущности карточки
	 * @param int $entityId идентификатор карточки
	 * @param string $fieldName имя поля
	 * @param array<int, string> $values значения поля
	 * @return array<string, bool>
	 */
	public function saveValueAction(
		int $entityTypeId,
		int $entityId,
		string $fieldName,
		array $values = []
	): array
	{
		$saved = (new ChildItemService())->saveValue($entityTypeId, $entityId, $fieldName, $values);

		return ['saved' => $saved];
	}
}
