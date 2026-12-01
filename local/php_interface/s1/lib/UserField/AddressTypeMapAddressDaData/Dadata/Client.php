<?php

declare(strict_types=1);

namespace Fg\UserField\AddressTypeMapAddressDaData\Dadata;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;


/**
 * Обёртка над API DaData для подсказок адреса и стандартизации
 */
class Client
{
	private const SUGGEST_URL = 'https://suggestions.dadata.ru/suggestions/api/4_1/rs/suggest/address';
	private const GEOLOCATE_URL = 'https://suggestions.dadata.ru/suggestions/api/4_1/rs/geolocate/address';
	private const CLEAN_URL = 'https://cleaner.dadata.ru/api/v1/clean/address';

	private string $apiKey;
	private string $secretKey;

	/**
	 * Создание клиента с ключами из конфигурации поля
	 *
	 * @param string|null $apiKey ключ API
	 * @param string|null $secretKey секретный ключ
	 */
	public function __construct(?string $apiKey = null, ?string $secretKey = null)
	{
		$config = self::getConfig();

		if ($apiKey === null)
		{
			$apiKey = (string)($config['dadata']['api_key'] ?? '');
		}

		$this->apiKey = $apiKey;
		$this->secretKey = $secretKey ?? (string)($config['dadata']['secret_key'] ?? '');
	}

	/**
	 * Чтение ключей из файла конфигурации поля
	 *
	 * @return array{dadata?: array{api_key?: string, secret_key?: string}}
	 */
	private static function getConfig(): array
	{
		$file = __DIR__ . '/../config.php';

		if (!is_file($file))
		{
			return [];
		}

		$config = include $file;

		return is_array($config) ? $config : [];
	}

	/**
	 * Получение подсказок адреса по строке
	 *
	 * @param string $query строка запроса
	 * @param int $count количество подсказок
	 * @return array<string, mixed>
	 */
	public function suggest(string $query, int $count = 1): array
	{
		return $this->request(self::SUGGEST_URL, ['query' => $query, 'count' => $count]);
	}

	/**
	 * Получение адреса по координатам точки
	 *
	 * @param float $lat широта
	 * @param float $lon долгота
	 * @param int $count количество результатов
	 * @param int $radiusMeters радиус поиска в метрах
	 * @return array<string, mixed>
	 */
	public function geolocate(float $lat, float $lon, int $count = 1, int $radiusMeters = 50): array
	{
		return $this->request(self::GEOLOCATE_URL, [
			'lat' => $lat,
			'lon' => $lon,
			'count' => $count,
			'radius_meters' => $radiusMeters,
			'division' => 'MUNICIPAL',
		]);
	}

	/**
	 * Проверка доступности стандартизации адреса
	 */
	public function canClean(): bool
	{
		return $this->secretKey !== '';
	}

	/**
	 * Стандартизация адреса с получением кадастрового номера
	 *
	 * @param string $address адрес строкой
	 * @return array<string, mixed>
	 */
	public function clean(string $address): array
	{
		if ($address === '' || $this->secretKey === '')
		{
			return [];
		}

		$http = new HttpClient();
		$http->setHeader('Authorization', 'Token ' . $this->apiKey);
		$http->setHeader('X-Secret', $this->secretKey);
		$http->setHeader('Content-Type', 'application/json');
		$http->setTimeout(30);
		$http->setStreamTimeout(30);

		$response = $http->post(self::CLEAN_URL, Json::encode([$address]));
		$status = $http->getStatus();

		if ($status !== 200)
		{
			return [];
		}
		$this->markStatRequest();

		$data = Json::decode($response);

		return is_array($data) && isset($data[0]) && is_array($data[0]) ? $data[0] : [];
	}

	/**
	 * Получение данных первой подсказки из ответа
	 *
	 * @param array<string, mixed> $response ответ сервиса
	 * @return array<string, mixed>|null
	 */
	public function firstSuggestionData(array $response): ?array
	{
		return $response['suggestions'][0]['data'] ?? null;
	}

	/**
	 * Выполнение POST-запроса к API с ключом доступа
	 *
	 * @param string $url адрес метода
	 * @param array<string, mixed> $body тело запроса
	 * @return array<string, mixed>
	 */
	private function request(string $url, array $body): array
	{
		$http = new HttpClient();
		$http->setHeader('Authorization', 'Token ' . $this->apiKey);
		$http->setHeader('Content-Type', 'application/json');
		$http->setTimeout(15);
		$http->setStreamTimeout(15);

		$response = $http->post($url, Json::encode($body));
		$status = $http->getStatus();

		if ($status !== 200)
		{
			throw new \RuntimeException('Dadata HTTP ' . $status . ': ' . $http->getError());
		}

		// Суточный счётчик, сброс в полночь MSK как у Dadata
		$this->markStatRequest();

		$data = Json::decode($response);

		return is_array($data) ? $data : [];
	}

	/**
	 * Сохранение времени последнего запроса для статистики
	 */
	private function markStatRequest(): void
	{
		Option::set('fg.mapaddress', 'stat_last_request_at', time());
	}
}
