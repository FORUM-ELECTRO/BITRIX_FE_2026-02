<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\FieldType;

$arActivityDescription = [
	'NAME' => 'Адрес: данные',
	'DESCRIPTION' => 'Разбирает значение поля «Адрес» (штатного или «Адрес (Карта)») и возвращает компоненты адреса',
	'TYPE' => ['activity', 'robot_activity'],
	'CLASS' => 'FgGetAddressData',
	'JSCLASS' => 'BizProcActivity',
	'CATEGORY' => [
		'ID' => 'other',
		'OWN_ID' => 'other',
		'OWN_NAME' => 'Другое',
	],
	'ROBOT_SETTINGS' => [
		'CATEGORY' => 'other',
		'GROUP' => ['other'],
		'IS_SUPPORTING_ROBOT' => true,
	],
	'PROPERTIES' => [
		'Address' => [
			'NAME' => 'Адрес',
			'TYPE' => FieldType::STRING,
			'REQUIRED' => true,
		],
	],
	'RETURN' => [
		'FullAddress' => ['NAME' => 'Полный адрес', 'TYPE' => FieldType::STRING],
		'Country' => ['NAME' => 'Страна', 'TYPE' => FieldType::STRING],
		'Region' => ['NAME' => 'Регион', 'TYPE' => FieldType::STRING],
		'RegionCode' => ['NAME' => 'Код региона', 'TYPE' => FieldType::STRING],
		'PostalCode' => ['NAME' => 'Почтовый индекс', 'TYPE' => FieldType::STRING],
		'Okato' => ['NAME' => 'ОКАТО', 'TYPE' => FieldType::STRING],
		'Oktmo' => ['NAME' => 'ОКТМО', 'TYPE' => FieldType::STRING],
		'TaxCode' => ['NAME' => 'Код налоговой', 'TYPE' => FieldType::STRING],
		'Municipality' => ['NAME' => 'Муниципальное образование', 'TYPE' => FieldType::STRING],
		'Locality' => ['NAME' => 'Населённый пункт', 'TYPE' => FieldType::STRING],
		'Street' => ['NAME' => 'Улица', 'TYPE' => FieldType::STRING],
		'House' => ['NAME' => 'Дом', 'TYPE' => FieldType::STRING],
		'Block' => ['NAME' => 'Строение', 'TYPE' => FieldType::STRING],
		'Building' => ['NAME' => 'Корпус', 'TYPE' => FieldType::STRING],
		'Apartment' => ['NAME' => 'Квартира / Офис', 'TYPE' => FieldType::STRING],
		'Cadastral' => ['NAME' => 'Кадастровый номер', 'TYPE' => FieldType::STRING],
		'Latitude' => ['NAME' => 'Широта', 'TYPE' => FieldType::STRING],
		'Longitude' => ['NAME' => 'Долгота', 'TYPE' => FieldType::STRING],
		'Coordinates' => ['NAME' => 'Координаты', 'TYPE' => FieldType::STRING],
	],
];
