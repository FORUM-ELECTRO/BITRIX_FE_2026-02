<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Component\BaseUfComponent;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Loader;
use Fg\UserField\AddressTypeMapAddressDaData\AddressTypeMapAddressDaData;
use Fg\UserField\AddressTypeMapAddressDaData\Controller\Dadata as DadataController;
use Fg\UserField\AddressTypeMapAddressDaData\Controller\Projects as ProjectsController;

/**
 * Компонент рендера и AJAX-действий поля адреса с картой
 */
class MapAddressUfComponent extends BaseUfComponent implements Controllerable
{
	/**
	 * Получение идентификатора типа пользовательского поля
	 */
	protected static function getUserTypeId(): string
	{
		return AddressTypeMapAddressDaData::USER_TYPE_ID;
	}

	/**
	 * Формирование сообщения о неустановленном модуле location
	 */
	public function getLocationModuleMessage(): string
	{
		return 'Модуль "location" не установлен.';
	}

	/**
	 * Настройка префильтров AJAX-действий компонента
	 *
	 * @return array<string, array<string, array<int, object>>>
	 */
	public function configureActions(): array
	{
		$prefilters = [new ActionFilter\CloseSession()];

		return [
			'suggest' => ['+prefilters' => $prefilters],
			'geolocate' => ['+prefilters' => $prefilters],
			'points' => ['+prefilters' => $prefilters],
			'point' => ['+prefilters' => $prefilters],
		];
	}

	/**
	 * Получение подсказок адреса по тексту запроса
	 *
	 * @param string $query текст запроса
	 * @param int $count количество подсказок
	 * @return array<int, array<string, mixed>>
	 */
	public function suggestAction(string $query = '', int $count = 10): array
	{
		return (new DadataController())->suggestAction($query, $count);
	}

	/**
	 * Получение адреса по координатам точки
	 *
	 * @param float $lat широта
	 * @param float $lon долгота
	 * @param string $query уточняющий текст
	 * @return array<string, mixed>
	 */
	public function geolocateAction(float $lat = 0.0, float $lon = 0.0, string $query = ''): array
	{
		return (new DadataController())->geolocateAction($lat, $lon, $query);
	}

	/**
	 * Получение точек объектов для отображения на карте поля
	 *
	 * @param int $entityTypeId тип смарт-процесса объектов
	 * @return array<int, array<string, mixed>>
	 */
	public function pointsAction(int $entityTypeId = 164): array
	{
		// Только адреса и координаты (light) — без карточных данных проекта.
		// Полный набор (client, заявки, предложения) выдаёт pointAction с per-record проверкой.
		return (new ProjectsController())->pointsAction($entityTypeId, [], 500, true);
	}

	/**
	 * Получение полных данных точки объекта для всплывающей карточки
	 *
	 * @param int $id идентификатор объекта
	 * @param int $entityTypeId тип смарт-процесса объектов
	 * @return array<string, mixed>|null
	 */
	public function pointAction(int $id = 0, int $entityTypeId = 164): ?array
	{
		return (new ProjectsController())->pointAction($id, $entityTypeId);
	}
}

/**
 * Подключение модулей необходимых для рендера поля в любом контексте
 */
Loader::includeModule('fileman');
Loader::includeModule('location');
