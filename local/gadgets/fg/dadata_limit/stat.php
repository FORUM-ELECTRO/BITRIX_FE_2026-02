<?php

/**
 * Гаджет лимит API Dadata
 * Статистика берётся из dadata.ru/api/v2/stat/daily, баланс из profile/balance
 */

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;

if (!defined('FG_DADATA_LIMIT_TTL'))
{
	define('FG_DADATA_LIMIT_TTL', 900);
	define('FG_DADATA_LIMIT_MIN_INTERVAL', 60);
	define('FG_DADATA_LIMIT_HISTORY_DAYS', 14);
	define('FG_DADATA_LIMIT_DAYS_KEEP', 400);
}

/**
 * @return array{moduleId:string,apiKey:string,secretKey:string,cacheTtl:int,minRequestInterval:int}
 */
function fgDadataLimitConfig(): array
{
	$moduleId = 'fg.mapaddress';
	$apiKey = (string)Option::get($moduleId, 'api_key', '');
	if ($apiKey === '')
	{
		$apiKey = (string)Option::get('forumgroup.dadata', 'api_key', '');
	}

	return [
		'moduleId' => $moduleId,
		'apiKey' => $apiKey,
		'secretKey' => (string)Option::get($moduleId, 'secret_key', ''),
		'cacheTtl' => FG_DADATA_LIMIT_TTL,
		'minRequestInterval' => FG_DADATA_LIMIT_MIN_INTERVAL,
	];
}

/**
 * @return array<string,array{title:string,short:string}>
 */
function fgDadataLimitServiceMeta(): array
{
	return [
		'suggestions' => ['title' => 'Подсказки адресов', 'short' => 'Подсказки'],
		'clean' => ['title' => 'Стандартизация', 'short' => 'Стандартизация'],
		'company' => ['title' => 'Компании по email', 'short' => 'Компании'],
		'merging' => ['title' => 'Поиск дублей', 'short' => 'Дубли'],
		'brand' => ['title' => 'Бренд по ИНН', 'short' => 'Бренды'],
		'docs' => ['title' => 'Документы', 'short' => 'Документы'],
	];
}

/**
 * @return array{body:string,status:int}
 */
function fgDadataLimitRequest(array $config, string $path): array
{
	$http = new HttpClient();
	$http->setHeader('Content-Type', 'application/json');
	$http->setHeader('Accept', 'application/json');
	$http->setHeader('Authorization', 'Token ' . $config['apiKey']);
	if ($config['secretKey'] !== '')
	{
		$http->setHeader('X-Secret', $config['secretKey']);
	}
	$http->setTimeout(12);
	$http->setStreamTimeout(12);

	$body = $http->get('https://dadata.ru/api/v2' . $path);

	return [
		'body' => is_string($body) ? $body : '',
		'status' => (int)$http->getStatus(),
	];
}

function fgDadataLimitDecodeStat(string $raw): array
{
	if ($raw === '')
	{
		return [];
	}

	try
	{
		$decoded = Json::decode($raw);
	}
	catch (\Throwable $e)
	{
		return [];
	}

	return is_array($decoded) ? $decoded : [];
}

/**
 * @return array{stat:array,statRaw:string,statUpdatedAt:int,error:string,apiKey:string,balance:float|null,balanceUpdatedAt:int,balanceError:string,history:array,days:array,now:int}
 */
function fgDadataLimitFetch(bool $force = false): array
{
	$config = fgDadataLimitConfig();
	$moduleId = $config['moduleId'];
	$apiKey = $config['apiKey'];

	$now = time();
	$statRaw = (string)Option::get($moduleId, 'stat_data', '');
	$statUpdatedAt = (int)Option::get($moduleId, 'stat_updated_at', 0);
	$lastRequestAt = (int)Option::get($moduleId, 'limit_last_request_at', 0);
	$balanceRaw = (string)Option::get($moduleId, 'balance_data', '');
	$balanceUpdatedAt = (int)Option::get($moduleId, 'balance_updated_at', 0);
	$lastError = (string)Option::get($moduleId, 'stat_last_error', '');

	$error = '';
	$balanceError = '';
	$balance = null;
	$fresh = false;

	if ($balanceRaw !== '')
	{
		try
		{
			$decodedBalance = Json::decode($balanceRaw);
			if (is_array($decodedBalance) && array_key_exists('balance', $decodedBalance))
			{
				$balance = (float)$decodedBalance['balance'];
			}
		}
		catch (\Throwable $e)
		{
			$balance = null;
		}
	}

	$stat = fgDadataLimitDecodeStat($statRaw);
	$statDate = (string)($stat['date'] ?? '');
	$dateChanged = $statDate !== '' && $statDate !== date('Y-m-d', $now);

	$intervalOk = ($now - $lastRequestAt) >= $config['minRequestInterval'];
	$needRefresh = $apiKey !== '' && ($force || ($intervalOk && ($statRaw === '' || $dateChanged || ($now - $statUpdatedAt) >= $config['cacheTtl'])));

	if ($needRefresh)
	{
		Option::set($moduleId, 'limit_last_request_at', (string)$now);

		$response = ['status' => 0, 'body' => ''];
		try
		{
			$response = fgDadataLimitRequest($config, '/stat/daily');
		}
		catch (\Throwable $e)
		{
			$error = 'Ошибка запроса к Dadata: ' . $e->getMessage();
		}

		$decodedResponse = fgDadataLimitDecodeStat($response['body']);
		$hasStatPayload = isset($decodedResponse['services']) || isset($decodedResponse['remaining']);

		if ($response['status'] === 200 && $hasStatPayload)
		{
			$statRaw = $response['body'];
			$statUpdatedAt = $now;
			$fresh = true;

			Option::set($moduleId, 'stat_data', $statRaw);
			Option::set($moduleId, 'stat_updated_at', (string)$statUpdatedAt);
		}
		else
		{
			if ($error !== '')
			{
				// Ошибка уже записана в catch
			}
			elseif ($response['status'] === 200)
			{
				$error = 'Dadata вернула неожиданный ответ';
			}
			else
			{
				$error = in_array($response['status'], [401, 403], true)
					? 'Dadata отклонила ключ (HTTP ' . $response['status'] . ')'
					: ($response['status'] > 0
						? 'Dadata не ответила (HTTP ' . $response['status'] . ')'
						: 'Нет соединения с Dadata');
			}
		}

		Option::set($moduleId, 'stat_last_error', $error);

		$balanceResponse = ['status' => 0, 'body' => ''];
		try
		{
			$balanceResponse = fgDadataLimitRequest($config, '/profile/balance');
		}
		catch (\Throwable $e)
		{
			$balanceError = 'Ошибка запроса баланса: ' . $e->getMessage();
		}

		if ($balanceResponse['status'] === 200 && $balanceResponse['body'] !== '')
		{
			try
			{
				$decodedBalance = Json::decode($balanceResponse['body']);
				if (is_array($decodedBalance) && array_key_exists('balance', $decodedBalance))
				{
					$balance = (float)$decodedBalance['balance'];
					$balanceUpdatedAt = $now;

					Option::set($moduleId, 'balance_data', $balanceResponse['body']);
					Option::set($moduleId, 'balance_updated_at', (string)$balanceUpdatedAt);
				}
			}
			catch (\Throwable $e)
			{
				$balanceError = 'Не удалось разобрать ответ о балансе';
			}
		}
		else
		{
			$balanceError = $balanceResponse['status'] > 0
				? 'Баланс недоступен (HTTP ' . $balanceResponse['status'] . ')'
				: 'Баланс недоступен (нет соединения)';
		}
	}

	$stat = fgDadataLimitDecodeStat($statRaw);
	$history = fgDadataLimitHistoryLoad();
	$days = fgDadataLimitDaysLoad();

	if ($days === [] && $history !== [])
	{
		$days = fgDadataLimitDaysFromHistory($history);
		if ($days !== [])
		{
			fgDadataLimitDaysSave($days);
		}
	}

	if ($stat !== [])
	{
		$statDate = (string)($stat['date'] ?? date('Y-m-d', $now));

		if ($fresh || $history === [])
		{
			$history = fgDadataLimitHistoryAdd($history, [
				't' => $statUpdatedAt > 0 ? $statUpdatedAt : $now,
				'd' => $statDate,
				'u' => (int)($stat['services']['suggestions'] ?? 0),
				'l' => (int)($stat['remaining']['suggestions'] ?? 0),
				's' => (array)($stat['services'] ?? []),
				'b' => $balance,
			]);
		}

		$storedUpdated = isset($days[$statDate]['_updated']) ? (int)$days[$statDate]['_updated'] : 0;
		if ($fresh || !isset($days[$statDate]) || $storedUpdated < $statUpdatedAt)
		{
			$days = fgDadataLimitDaysAdd($days, $stat, $statUpdatedAt > 0 ? $statUpdatedAt : $now);
		}
	}

	if ($error === '' && !$fresh)
	{
		$error = $lastError;
	}

	return [
		'stat' => $stat,
		'statRaw' => $statRaw,
		'statUpdatedAt' => $statUpdatedAt,
		'error' => $error,
		'apiKey' => $apiKey,
		'balance' => $balance,
		'balanceUpdatedAt' => $balanceUpdatedAt,
		'balanceError' => $balanceError,
		'history' => $history,
		'days' => $days,
		'now' => $now,
	];
}

/**
 * @return array<int,array{t:int,d:string,u:int,l:int,s:array|null,b:float|null}>
 */
function fgDadataLimitHistoryLoad(): array
{
	$raw = (string)Option::get(fgDadataLimitConfig()['moduleId'], 'stat_history', '');
	if ($raw === '')
	{
		return [];
	}

	try
	{
		$decoded = Json::decode($raw);
	}
	catch (\Throwable $e)
	{
		return [];
	}

	if (!is_array($decoded))
	{
		return [];
	}

	$history = [];
	foreach ($decoded as $item)
	{
		if (!is_array($item) || !isset($item['t'], $item['d']))
		{
			continue;
		}

		$services = null;
		if (isset($item['s']) && is_array($item['s']))
		{
			$services = [];
			foreach ($item['s'] as $key => $value)
			{
				if (is_numeric($value))
				{
					$services[(string)$key] = max(0, (int)$value);
				}
			}
		}

		$history[] = [
			't' => (int)$item['t'],
			'd' => (string)$item['d'],
			'u' => (int)($item['u'] ?? 0),
			'l' => (int)($item['l'] ?? 0),
			's' => $services,
			'b' => isset($item['b']) && is_numeric($item['b']) ? (float)$item['b'] : null,
		];
	}

	return $history;
}

/**
 * @param array<int,array{t:int,d:string,u:int,l:int,s:array|null,b:float|null}> $history
 * @return array<int,array{t:int,d:string,u:int,l:int,s:array|null,b:float|null}>
 */
function fgDadataLimitHistoryAdd(array $history, array $sample): array
{
	$sample['b'] = $sample['b'] === null ? null : (float)$sample['b'];
	$sample['s'] = is_array($sample['s'] ?? null) ? $sample['s'] : null;

	$lastIndex = count($history) - 1;
	if ($lastIndex >= 0 && abs((int)$history[$lastIndex]['t'] - (int)$sample['t']) < 60)
	{
		$history[$lastIndex] = $sample;
	}
	else
	{
		$history[] = $sample;
	}

	$minTime = time() - FG_DADATA_LIMIT_HISTORY_DAYS * 86400;
	$history = array_values(array_filter($history, static function (array $item) use ($minTime): bool {
		return (int)$item['t'] >= $minTime;
	}));

	if (count($history) > 900)
	{
		$history = array_slice($history, -900);
	}

	usort($history, static function (array $a, array $b): int {
		return (int)$a['t'] <=> (int)$b['t'];
	});

	Option::set(fgDadataLimitConfig()['moduleId'], 'stat_history', Json::encode($history));

	return $history;
}

/**
 * Дневные агрегаты для графиков дни и месяцы
 *
 * @return array<string,array<string,int>>
 */
function fgDadataLimitDaysLoad(): array
{
	$raw = (string)Option::get(fgDadataLimitConfig()['moduleId'], 'stat_days', '');
	if ($raw === '')
	{
		return [];
	}

	try
	{
		$decoded = Json::decode($raw);
	}
	catch (\Throwable $e)
	{
		return [];
	}

	if (!is_array($decoded))
	{
		return [];
	}

	$days = [];
	foreach ($decoded as $date => $services)
	{
		$date = (string)$date;
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_array($services))
		{
			continue;
		}

		$clean = [];
		foreach ($services as $key => $value)
		{
			if ($key === '_updated')
			{
				$clean['_updated'] = (int)$value;
			}
			elseif (is_numeric($value))
			{
				$clean[(string)$key] = max(0, (int)$value);
			}
		}
		$days[$date] = $clean;
	}

	return $days;
}

function fgDadataLimitDaysSave(array $days): void
{
	Option::set(fgDadataLimitConfig()['moduleId'], 'stat_days', Json::encode($days));
}

/**
 * @param array<string,array<string,int>> $days
 * @return array<string,array<string,int>>
 */
function fgDadataLimitDaysAdd(array $days, array $stat, int $ts): array
{
	$date = (string)($stat['date'] ?? '');
	if ($date === '')
	{
		return $days;
	}

	$services = (array)($stat['services'] ?? []);
	$entry = isset($days[$date]) && is_array($days[$date]) ? $days[$date] : [];
	foreach ($services as $key => $value)
	{
		if (is_numeric($value))
		{
			$key = (string)$key;
			$entry[$key] = max((int)($entry[$key] ?? 0), (int)$value);
		}
	}
	$entry['_updated'] = $ts;
	$days[$date] = $entry;

	$minDate = date('Y-m-d', time() - FG_DADATA_LIMIT_DAYS_KEEP * 86400);
	foreach (array_keys($days) as $day)
	{
		if ($day < $minDate)
		{
			unset($days[$day]);
		}
	}

	fgDadataLimitDaysSave($days);

	return $days;
}

/**
 * @param array<int,array{t:int,d:string,u:int}> $history
 * @return array<string,array<string,int>>
 */
function fgDadataLimitDaysFromHistory(array $history): array
{
	$days = [];
	foreach ($history as $item)
	{
		$date = (string)($item['d'] ?? '');
		if ($date === '')
		{
			continue;
		}

		$used = max(0, (int)($item['u'] ?? 0));
		if (!isset($days[$date]))
		{
			$days[$date] = ['suggestions' => $used, '_updated' => (int)($item['t'] ?? 0)];
		}
		else
		{
			$days[$date]['suggestions'] = max((int)$days[$date]['suggestions'], $used);
			$days[$date]['_updated'] = max((int)$days[$date]['_updated'], (int)($item['t'] ?? 0));
		}
	}

	return $days;
}

function fgDadataLimitNumber(int $value): string
{
	return number_format($value, 0, '.', ' ');
}

function fgDadataLimitCompact(int $value): string
{
	if ($value >= 1000000)
	{
		return rtrim(rtrim(number_format($value / 1000000, 1, ',', ' '), '0'), ',') . ' млн';
	}
	if ($value >= 10000)
	{
		return rtrim(rtrim(number_format($value / 1000, 1, ',', ' '), '0'), ',') . 'к';
	}

	return number_format($value, 0, '.', ' ');
}

/**
 * Красная иконка DaData
 */
function fgDadataLimitLogo(string $class = 'fgddl-logo'): string
{
	return '<svg class="' . htmlspecialcharsbx($class) . '" viewBox="0 0 24 24" aria-hidden="true">'
		. '<rect width="24" height="24" rx="5" fill="#e53935"></rect>'
		. '<path d="M7.1 5.8h5.2c3.8 0 6.1 2.3 6.1 6.2s-2.3 6.2-6.1 6.2H7.1V5.8Zm3 2.8v6.8h2c1.9 0 2.9-1.1 2.9-3.4s-1-3.4-2.9-3.4h-2Z" fill="#fff"></path>'
		. '</svg>';
}

/**
 * CSS в стиле Битрикс24, белые карточки и тонкие границы
 */
function fgDadataLimitCss(): string
{
	return <<<CSS
<style>
.fgddl{--fg-text:#333;--fg-muted:#828b95;--fg-border:#e6e9ec;--fg-soft:#f7f9fa;--fg-accent:#2f9fd6;--fg-accent-strong:#0b66c3;--fg-accent-soft:#eaf6fd;--fg-success:#4caf50;--fg-warning:#e6a700;--fg-danger:#d9534f;font-family:var(--ui-font-family-primary,"Open Sans","Helvetica Neue",Arial,sans-serif);font-size:13px;line-height:1.45;color:var(--fg-text)}
.fgddl *{box-sizing:border-box}
.fgddl a{color:var(--fg-accent-strong)}
.fgddl-head{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px}
.fgddl-brand{display:flex;align-items:center;gap:8px;min-width:0}
.fgddl-logo{width:28px;height:28px;flex:none;display:block}
.fgddl-title{font-size:14px;font-weight:600;line-height:1.2;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fgddl-sub{font-size:11px;color:var(--fg-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fgddl-head-actions{display:flex;align-items:center;gap:6px;flex:none}
.fgddl-status{display:inline-flex;align-items:center;gap:4px;font-size:10px;font-weight:600;padding:2px 6px;border-radius:4px;background:var(--fg-soft);color:var(--fg-muted);white-space:nowrap}
.fgddl-status i{width:5px;height:5px;border-radius:50%;background:currentColor;display:block}
.fgddl-status--ok{background:#edf8ef;color:#2e7d32}
.fgddl-status--warn{background:#fff8e6;color:#9a6b00}
.fgddl-status--bad{background:#fdf1f1;color:#b23b3b}
.fgddl-lk{display:inline-flex;align-items:center;gap:4px;height:22px;padding:0 7px;border:1px solid var(--fg-border);border-radius:5px;background:#fff;color:var(--fg-text);font-size:10px;font-weight:600;text-decoration:none;line-height:1;white-space:nowrap;cursor:pointer}
.fgddl-lk:hover{background:var(--fg-soft);text-decoration:none}
.fgddl-lk svg{width:14px;height:14px;display:block}
.fgddl-alert{display:flex;gap:6px;align-items:flex-start;font-size:11px;line-height:1.35;padding:6px 8px;border-radius:5px;margin-bottom:8px;background:#fdf3f3;color:#a33;border-left:3px solid var(--fg-danger)}
.fgddl-alert--warn{background:#fff9e8;color:#8a6100;border-left-color:var(--fg-warning)}
.fgddl-summary{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:10px;border:1px solid var(--fg-border);border-radius:8px;background:#fff;padding:10px 12px;margin-bottom:10px}
.fgddl-summary-label{font-size:11px;color:var(--fg-muted);margin-bottom:2px}
.fgddl-summary-value{font-size:28px;font-weight:600;line-height:1.1;letter-spacing:-.3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fgddl-summary-value span{font-size:11px;font-weight:400;color:var(--fg-muted);margin-left:4px;letter-spacing:0}
.fgddl-progress{height:6px;background:#edf0f3;border-radius:3px;overflow:hidden;margin:8px 0 4px}
.fgddl-progress span{display:block;height:100%;background:var(--fg-accent);border-radius:3px}
.fgddl-progress span.is-warn{background:var(--fg-warning)}
.fgddl-progress span.is-bad{background:var(--fg-danger)}
.fgddl-summary-foot{display:flex;justify-content:space-between;gap:8px;font-size:10px;color:var(--fg-muted)}
.fgddl-summary-side{display:flex;flex-direction:column;gap:7px;justify-content:center;border-left:1px solid var(--fg-border);padding-left:10px;min-width:78px}
.fgddl-mini{font-size:10px;color:var(--fg-muted);line-height:1.2}
.fgddl-mini b{display:block;font-size:14px;color:var(--fg-text);font-weight:600;margin-top:1px;white-space:nowrap}
.fgddl-mini b.is-bad{color:var(--fg-danger)}
.fgddl-chart-card{border:1px solid var(--fg-border);border-radius:8px;background:#fff;padding:10px 10px 8px;margin-bottom:10px}
.fgddl-chart-head{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px}
.fgddl-chart-title{font-size:12px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fgddl-tabs{display:inline-flex;background:var(--fg-soft);border:1px solid var(--fg-border);border-radius:6px;padding:1px;gap:1px;flex:none}
.fgddl-tabs label{display:block;padding:3px 7px;border-radius:4px;font-size:10px;color:var(--fg-muted);cursor:pointer;line-height:1.2;border:1px solid transparent;white-space:nowrap}
.fgddl-tabs label:hover{color:var(--fg-text)}
.fgddl-view-input{position:absolute;width:1px;height:1px;opacity:0;pointer-events:none}
.fgddl-panel{display:none}
.fgddl-chart svg{display:block;width:100%;height:auto}
.fgddl-bar{fill:#9dcfea;transition:fill .12s}
.fgddl-bar.is-current{fill:var(--fg-accent)}
.fgddl-bar.is-missing{fill:#eef1f3}
.fgddl-bar:hover{fill:var(--fg-accent-strong)}
.fgddl-chart-grid{stroke:#eef1f3;stroke-width:1}
.fgddl-chart-axis{font-size:7px;fill:#a5adb5}
.fgddl-chart-note{font-size:9.5px;color:var(--fg-muted);margin-top:4px;line-height:1.3}
.fgddl-chart-empty{padding:18px 8px;text-align:center;color:var(--fg-muted);font-size:11px}
.fgddl-block{border:1px solid var(--fg-border);border-radius:8px;background:#fff;padding:10px 12px;margin-bottom:10px}
.fgddl-block-head{display:flex;align-items:baseline;justify-content:space-between;gap:8px;font-size:12px;font-weight:600;margin-bottom:8px}
.fgddl-block-head span:last-child{font-size:10px;font-weight:400;color:var(--fg-muted);white-space:nowrap}
.fgddl-service{margin-bottom:8px}
.fgddl-service:last-child{margin-bottom:0}
.fgddl-service-line{display:flex;justify-content:space-between;gap:8px;font-size:11px;margin-bottom:3px}
.fgddl-service-name{color:var(--fg-text);min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.fgddl-service-count{color:var(--fg-muted);white-space:nowrap}
.fgddl-service-count b{color:var(--fg-text);font-weight:600}
.fgddl-service-bar{height:4px;background:#edf0f3;border-radius:2px;overflow:hidden}
.fgddl-service-bar span{display:block;height:100%;background:var(--fg-accent);border-radius:2px}
.fgddl-note{font-size:10px;line-height:1.35;color:var(--fg-muted);margin-top:8px}
.fgddl-empty{padding:16px 12px;border:1px dashed var(--fg-border);border-radius:8px;text-align:center;color:var(--fg-muted);font-size:12px}
.fgddl-empty b{display:block;color:var(--fg-text);font-size:13px;margin-bottom:2px}
.fgddl-foot{display:flex;align-items:center;justify-content:space-between;gap:8px;border-top:1px solid var(--fg-border);padding-top:8px;margin-top:2px;font-size:10px;color:var(--fg-muted)}
.fgddl-refresh-form{margin:0}
.fgddl-refresh{display:inline-flex;align-items:center;gap:4px;height:24px;padding:0 9px;border:1px solid #c5e8f7;border-radius:5px;background:var(--fg-accent-soft);color:var(--fg-accent-strong);font-family:inherit;font-size:10px;font-weight:600;cursor:pointer;white-space:nowrap}
.fgddl-refresh:hover{background:#dff1fb}
.fgddl-refresh:disabled{opacity:.6;cursor:default}
.fgddl-refresh svg{width:11px;height:11px;display:block}
@keyframes fgddl-spin{to{transform:rotate(360deg)}}
.fgddl-refresh.is-loading svg{animation:fgddl-spin .9s linear infinite}
</style>
CSS;
}

/**
 * @param array $data результат fgDadataLimitFetch
 */
function fgDadataLimitRender(array $data): string
{
	$stat = (array)($data['stat'] ?? []);
	$services = (array)($stat['services'] ?? []);
	$remaining = (array)($stat['remaining'] ?? []);
	$date = (string)($stat['date'] ?? '');
	$error = (string)($data['error'] ?? '');
	$balanceError = (string)($data['balanceError'] ?? '');
	$updatedAt = (int)($data['statUpdatedAt'] ?? 0);
	$now = (int)($data['now'] ?? time());
	$balance = array_key_exists('balance', $data) ? $data['balance'] : null;
	$history = is_array($data['history'] ?? null) ? $data['history'] : [];
	$days = is_array($data['days'] ?? null) ? $data['days'] : [];

	$today = date('Y-m-d', $now);
	$isStale = $updatedAt > 0 && ($now - $updatedAt) > max(1800, FG_DADATA_LIMIT_TTL * 2);
	$isPast = $date !== '' && $date !== $today;

	$html = '<div class="fgddl">';

	if ($error !== '')
	{
		$html .= '<div class="fgddl-alert">' . htmlspecialcharsbx($error) . '</div>';
	}

	if ((string)($data['statRaw'] ?? '') === '')
	{
		$html .= '<div class="fgddl-head">'
			. '<div class="fgddl-brand">' . fgDadataLimitLogo() . '<div>'
			. '<div class="fgddl-title">DaData API</div>'
			. '<div class="fgddl-sub">Лимиты сервисов</div>'
			. '</div></div>'
			. '<span class="fgddl-status fgddl-status--bad"><i></i>нет данных</span>'
			. '</div>';
		$html .= '<div class="fgddl-empty"><b>Статистика недоступна</b>Проверьте API-ключ и нажмите «Обновить».</div>';
		$html .= fgDadataLimitFooter($updatedAt, $now, false);

		return $html . '</div>';
	}

	$dateText = '';
	if ($date !== '')
	{
		$dateTs = strtotime($date);
		$dateText = $dateTs ? date('d.m.Y', $dateTs) : $date;
	}

	$statusClass = 'fgddl-status--ok';
	$statusText = 'актуально';
	if ($error !== '')
	{
		$statusClass = 'fgddl-status--bad';
		$statusText = 'ошибка';
	}
	elseif ($isStale || $isPast)
	{
		$statusClass = 'fgddl-status--warn';
		$statusText = $isPast ? 'за прошлый день' : 'устарело';
	}

	$lkUrl = 'https://dadata.ru/profile/';

	$html .= '<div class="fgddl-head">'
		. '<div class="fgddl-brand">' . fgDadataLimitLogo()
		. '<div><div class="fgddl-title">DaData API</div>'
		. '<div class="fgddl-sub">' . ($dateText !== '' ? 'Лимиты · ' . htmlspecialcharsbx($dateText) : 'Лимиты сервисов') . '</div></div>'
		. '</div>'
		. '<div class="fgddl-head-actions">'
		. '<span class="fgddl-status ' . $statusClass . '"><i></i>' . $statusText . '</span>'
		. '<a class="fgddl-lk" href="' . htmlspecialcharsbx($lkUrl) . '" target="_blank" rel="noopener noreferrer" title="Личный кабинет DaData">'
		. fgDadataLimitLogo('fgddl-lk-icon') . '<span>ЛК</span></a>'
		. '</div>'
		. '</div>';

	if ($balanceError !== '' && $balance === null && $error === '')
	{
		// Баланс необязателен, ошибку не показываем чтобы не пугать пользователя
		$balanceError = '';
	}

	$sugUsed = max(0, (int)($services['suggestions'] ?? 0));
	$sugLeft = max(0, (int)($remaining['suggestions'] ?? 0));
	$sugTotal = $sugUsed + $sugLeft;
	$leftPct = $sugTotal > 0 ? max(0, min(100, (int)round($sugLeft / $sugTotal * 100))) : 0;
	$usedPct = $sugTotal > 0 ? 100 - $leftPct : 0;
	$severity = $sugTotal === 0 ? '' : ($leftPct >= 40 ? '' : ($leftPct >= 15 ? 'is-warn' : 'is-bad'));

	$balanceText = $balance === null ? '—' : number_format((float)$balance, 2, ',', ' ') . ' ₽';
	$balanceClass = $balance !== null && (float)$balance <= 0 ? 'is-bad' : '';

	$html .= '<div class="fgddl-summary">'
		. '<div>'
		. '<div class="fgddl-summary-label">Подсказки · осталось</div>'
		. '<div class="fgddl-summary-value">'
		. ($sugTotal > 0 ? fgDadataLimitNumber($sugLeft) . '<span>из ' . fgDadataLimitNumber($sugTotal) . '</span>' : '—')
		. '</div>'
		. '<div class="fgddl-progress"><span class="' . $severity . '" style="width:' . $usedPct . '%"></span></div>'
		. '<div class="fgddl-summary-foot"><span>израсходовано ' . fgDadataLimitNumber($sugUsed) . '</span><span>' . $usedPct . '%</span></div>'
		. '</div>'
		. '<div class="fgddl-summary-side">'
		. '<div class="fgddl-mini">Остаток<b>' . ($sugTotal > 0 ? $leftPct . '%' : '—') . '</b></div>'
		. '<div class="fgddl-mini">Баланс<b class="' . $balanceClass . '">' . htmlspecialcharsbx($balanceText) . '</b></div>'
		. '</div>'
		. '</div>';

	$html .= fgDadataLimitCharts($history, $days, $services, $date, $now, $updatedAt);

	[$rows, $totalUsed] = fgDadataLimitServiceRows($services, $remaining);

	$html .= '<div class="fgddl-block">'
		. '<div class="fgddl-block-head"><span>Расход по сервисам сегодня</span><span>' . fgDadataLimitNumber($totalUsed) . ' запросов</span></div>';

	if ($rows === [])
	{
		$html .= '<div class="fgddl-note">Нет данных по сервисам.</div>';
	}
	else
	{
		foreach ($rows as $row)
		{
			$html .= '<div class="fgddl-service">'
				. '<div class="fgddl-service-line">'
				. '<span class="fgddl-service-name" title="' . htmlspecialcharsbx($row['title']) . '">' . htmlspecialcharsbx($row['title']) . '</span>'
				. '<span class="fgddl-service-count"><b>' . fgDadataLimitNumber($row['used']) . '</b> · осталось ' . ($row['left'] === null ? '—' : fgDadataLimitNumber($row['left'])) . '</span>'
				. '</div>'
				. '<div class="fgddl-service-bar"><span style="width:' . $row['share'] . '%"></span></div>'
				. '</div>';
		}
	}

	$html .= '<div class="fgddl-note">Dadata API отдаёт только сводку по сервисам. Детализация отдельных запросов — в '
		. '<a href="' . htmlspecialcharsbx($lkUrl) . '" target="_blank" rel="noopener noreferrer">личном кабинете</a>.</div>'
		. '</div>';

	$html .= fgDadataLimitFooter($updatedAt, $now, $isStale || $isPast);

	return $html . '</div>';
}

/**
 * @return array{0:array<int,array{title:string,used:int,left:int|null,share:int}>,1:int}
 */
function fgDadataLimitServiceRows(array $services, array $remaining): array
{
	$meta = fgDadataLimitServiceMeta();
	$keys = [];
	foreach (array_merge(array_keys($meta), array_keys($services), array_keys($remaining)) as $key)
	{
		if (!in_array($key, $keys, true))
		{
			$keys[] = $key;
		}
	}

	$totalUsed = 0;
	foreach ($services as $value)
	{
		if (is_numeric($value))
		{
			$totalUsed += max(0, (int)$value);
		}
	}

	$rows = [];
	foreach ($keys as $key)
	{
		$used = max(0, (int)($services[$key] ?? 0));
		$left = array_key_exists($key, $remaining) && is_numeric($remaining[$key])
			? max(0, (int)$remaining[$key])
			: null;
		$title = $meta[$key]['title'] ?? ucfirst((string)$key);

		$rows[] = [
			'title' => $title,
			'used' => $used,
			'left' => $left,
			'share' => $totalUsed > 0 ? (int)round($used / $totalUsed * 100) : 0,
		];
	}

	usort($rows, static function (array $a, array $b): int {
		if ($a['used'] !== $b['used'])
		{
			return $b['used'] <=> $a['used'];
		}

		return strcmp($a['title'], $b['title']);
	});

	return [$rows, $totalUsed];
}

/**
 * Три вида графика, часы дни месяцы
 */
function fgDadataLimitCharts(array $history, array $days, array $services, string $date, int $now, int $updatedAt): string
{
	if ($date === '')
	{
		$date = date('Y-m-d', $now);
	}

	$hourly = fgDadataLimitHourlyBars($history, $services, $date, $now, $updatedAt);
	$daily = fgDadataLimitDailyBars($days, $services, $date, $now);
	$monthly = fgDadataLimitMonthlyBars($days, $date, $now);

	$uid = 'fgddl' . substr(md5(uniqid('', true)), 0, 8);
	$css = '<style>'
		. '#' . $uid . ' .fgddl-panel{display:none}'
		. '#' . $uid . '-hour:checked ~ .fgddl-panels .fgddl-panel--hour'
		. ',#' . $uid . '-day:checked ~ .fgddl-panels .fgddl-panel--day'
		. ',#' . $uid . '-month:checked ~ .fgddl-panels .fgddl-panel--month{display:block}'
		. '#' . $uid . '-hour:checked ~ .fgddl-chart-head .fgddl-tabs label[for="' . $uid . '-hour"]'
		. ',#' . $uid . '-day:checked ~ .fgddl-chart-head .fgddl-tabs label[for="' . $uid . '-day"]'
		. ',#' . $uid . '-month:checked ~ .fgddl-chart-head .fgddl-tabs label[for="' . $uid . '-month"]'
		. '{background:var(--fg-accent-soft);color:var(--fg-accent-strong);border-color:#c5e8f7}'
		. '</style>';

	$html = '<div class="fgddl-chart-card" id="' . $uid . '">' . $css
		. '<input class="fgddl-view-input" type="radio" name="' . $uid . '-view" id="' . $uid . '-hour" checked>'
		. '<input class="fgddl-view-input" type="radio" name="' . $uid . '-view" id="' . $uid . '-day">'
		. '<input class="fgddl-view-input" type="radio" name="' . $uid . '-view" id="' . $uid . '-month">'
		. '<div class="fgddl-chart-head">'
		. '<span class="fgddl-chart-title">Запросы к API</span>'
		. '<div class="fgddl-tabs">'
		. '<label for="' . $uid . '-hour">Часы</label>'
		. '<label for="' . $uid . '-day">Дни</label>'
		. '<label for="' . $uid . '-month">Месяцы</label>'
		. '</div></div>'
		. '<div class="fgddl-panels">'
		. '<div class="fgddl-panel fgddl-panel--hour fgddl-chart">' . fgDadataLimitBarChart($hourly, 'Почасовой расход за день')
		. '<div class="fgddl-chart-note">' . htmlspecialcharsbx(fgDadataLimitHourlyNote($history, $date, $now)) . '</div></div>'
		. '<div class="fgddl-panel fgddl-panel--day fgddl-chart">' . fgDadataLimitBarChart($daily, 'Расход по дням месяца')
		. '<div class="fgddl-chart-note">История по дням накапливается с момента установки гаджета.</div></div>'
		. '<div class="fgddl-panel fgddl-panel--month fgddl-chart">' . fgDadataLimitBarChart($monthly, 'Расход по месяцам')
		. '<div class="fgddl-chart-note">Последние 12 месяцев. История накапливается с момента установки.</div></div>'
		. '</div></div>';

	return $html;
}

/**
 * @return array<int,array{label:string,value:int,title:string,missing:bool,current:bool}>
 */
function fgDadataLimitHourlyBars(array $history, array $services, string $date, int $now, int $updatedAt): array
{
	$dayStart = strtotime($date . ' 00:00:00');
	if ($dayStart === false)
	{
		return [];
	}

	$samples = [];
	foreach ($history as $item)
	{
		if (!is_array($item) || (string)($item['d'] ?? '') !== $date)
		{
			continue;
		}

		$t = (int)($item['t'] ?? 0);
		if ($t <= 0)
		{
			continue;
		}

		$total = 0;
		if (isset($item['s']) && is_array($item['s']))
		{
			foreach ($item['s'] as $value)
			{
				if (is_numeric($value))
				{
					$total += max(0, (int)$value);
				}
			}
		}

		if ($total === 0 && !empty($item['u']))
		{
			$total = max(0, (int)$item['u']);
		}

		$samples[$t] = max((int)($samples[$t] ?? 0), $total);
	}

	$currentTotal = 0;
	foreach ($services as $value)
	{
		if (is_numeric($value))
		{
			$currentTotal += max(0, (int)$value);
		}
	}

	$samples[$updatedAt > 0 ? $updatedAt : $now] = $currentTotal;
	if (!array_key_exists($dayStart, $samples))
	{
		$samples[$dayStart] = 0;
	}
	ksort($samples);

	$times = array_keys($samples);
	$values = array_values($samples);
	$count = count($times);
	$idx = 0;
	$cumulative = 0;
	$previous = 0;

	$currentHour = ($date === date('Y-m-d', $now)) ? (int)date('G', $now) : 23;
	$bars = [];

	for ($hour = 0; $hour < 24; $hour++)
	{
		$missing = $hour > $currentHour;
		$delta = 0;

		if (!$missing)
		{
			$hourEnd = $dayStart + ($hour + 1) * 3600 - 1;
			while ($idx < $count && $times[$idx] <= $hourEnd)
			{
				$cumulative = max($cumulative, $values[$idx]);
				$idx++;
			}
			$delta = max(0, $cumulative - $previous);
			$previous = $cumulative;
		}

		$bars[] = [
			'label' => str_pad((string)$hour, 2, '0', STR_PAD_LEFT),
			'value' => $delta,
			'missing' => $missing,
			'current' => !$missing && $hour === $currentHour,
			'title' => $missing
				? sprintf('%02d:00 — ещё не наступило', $hour)
				: sprintf('%02d:00–%02d:59 — %s запросов', $hour, $hour, fgDadataLimitNumber($delta)),
		];
	}

	return $bars;
}

function fgDadataLimitHourlyNote(array $history, string $date, int $now): string
{
	$count = 0;
	foreach ($history as $item)
	{
		if ((string)($item['d'] ?? '') === $date)
		{
			$count++;
		}
	}

	return $count < 3
		? 'Мало точек для почасовой детализации. Она уточнится после нескольких обновлений в течение дня.'
		: 'Почасовое распределение по данным обновлений гаджета.';
}

/**
 * @return array<int,array{label:string,value:int,title:string,missing:bool,current:bool}>
 */
function fgDadataLimitDailyBars(array $days, array $services, string $date, int $now): array
{
	$ref = strtotime($date . ' 12:00:00');
	if ($ref === false)
	{
		$ref = $now;
	}

	$year = (int)date('Y', $ref);
	$month = (int)date('n', $ref);
	$daysInMonth = (int)date('t', $ref);
	$today = date('Y-m-d', $now);
	$bars = [];

	for ($day = 1; $day <= $daysInMonth; $day++)
	{
		$key = sprintf('%04d-%02d-%02d', $year, $month, $day);
		$entry = $days[$key] ?? null;
		if ($entry === null && $key === $date && $services !== [])
		{
			$entry = $services;
		}

		$value = 0;
		if (is_array($entry))
		{
			foreach ($entry as $serviceKey => $serviceValue)
			{
				if ($serviceKey !== '_updated' && is_numeric($serviceValue))
				{
					$value += max(0, (int)$serviceValue);
				}
			}
		}

		$bars[] = [
			'label' => (string)$day,
			'value' => $value,
			'missing' => $entry === null,
			'current' => $key === $today,
			'title' => date('d.m.Y', strtotime($key)) . ' — ' . ($entry === null ? 'нет данных' : fgDadataLimitNumber($value) . ' запросов'),
		];
	}

	return $bars;
}

/**
 * @return array<int,array{label:string,value:int,title:string,missing:bool,current:bool}>
 */
function fgDadataLimitMonthlyBars(array $days, string $date, int $now): array
{
	$ref = strtotime($date . ' 12:00:00');
	if ($ref === false)
	{
		$ref = $now;
	}

	$months = ['01' => 'янв', '02' => 'фев', '03' => 'мар', '04' => 'апр', '05' => 'май', '06' => 'июн', '07' => 'июл', '08' => 'авг', '09' => 'сен', '10' => 'окт', '11' => 'ноя', '12' => 'дек'];
	$baseYear = (int)date('Y', $ref);
	$baseMonth = (int)date('n', $ref);
	$currentKey = date('Y-m', $ref);
	$bars = [];

	for ($i = 11; $i >= 0; $i--)
	{
		$month = $baseMonth - $i;
		$year = $baseYear;
		while ($month <= 0)
		{
			$month += 12;
			$year--;
		}

		$key = sprintf('%04d-%02d', $year, $month);
		$value = 0;
		$found = false;

		foreach ($days as $day => $entry)
		{
			if (strpos($day, $key . '-') !== 0 || !is_array($entry))
			{
				continue;
			}

			$found = true;
			foreach ($entry as $serviceKey => $serviceValue)
			{
				if ($serviceKey !== '_updated' && is_numeric($serviceValue))
				{
					$value += max(0, (int)$serviceValue);
				}
			}
		}

		$monthNum = str_pad((string)$month, 2, '0', STR_PAD_LEFT);
		$bars[] = [
			'label' => $months[$monthNum] ?? $monthNum,
			'value' => $value,
			'missing' => !$found,
			'current' => $key === $currentKey,
			'title' => $months[$monthNum] . ' ' . $year . ' — ' . ($found ? fgDadataLimitNumber($value) . ' запросов' : 'нет данных'),
		];
	}

	return $bars;
}

/**
 * @param array<int,array{label:string,value:int,title:string,missing:bool,current:bool}> $bars
 */
function fgDadataLimitBarChart(array $bars, string $aria): string
{
	if ($bars === [])
	{
		return '<div class="fgddl-chart-empty">Нет данных</div>';
	}

	$w = 320;
	$h = 118;
	$padL = 28;
	$padR = 6;
	$padT = 8;
	$padB = 18;
	$plotW = $w - $padL - $padR;
	$plotH = $h - $padT - $padB;

	$max = 1;
	foreach ($bars as $bar)
	{
		$max = max($max, (int)$bar['value']);
	}

	$count = count($bars);
	$gap = $count > 20 ? 1 : ($count > 12 ? 2 : 4);
	$barW = max(1, ($plotW - $gap * ($count - 1)) / $count);

	$grid = '';
	$axis = '';
	for ($i = 0; $i <= 3; $i++)
	{
		$value = (int)round($max * $i / 3);
		$y = round($padT + $plotH - ($value / $max * $plotH), 1);
		$grid .= '<line class="fgddl-chart-grid" x1="' . $padL . '" y1="' . $y . '" x2="' . ($w - $padR) . '" y2="' . $y . '"></line>';
		$axis .= '<text class="fgddl-chart-axis" x="' . ($padL - 4) . '" y="' . ($y + 2.5) . '" text-anchor="end">'
			. htmlspecialcharsbx(fgDadataLimitCompact($value)) . '</text>';
	}

	$rects = '';
	$labels = '';
	$step = max(1, (int)ceil($count / 6));
	foreach ($bars as $i => $bar)
	{
		$value = max(0, (int)$bar['value']);
		$missing = !empty($bar['missing']);
		$height = $value > 0 ? max(1, round($value / $max * $plotH, 1)) : ($missing ? 2 : 1);
		$x = round($padL + $i * ($barW + $gap), 1);
		$y = round($padT + $plotH - $height, 1);

		$class = 'fgddl-bar';
		if ($missing)
		{
			$class .= ' is-missing';
		}
		elseif (!empty($bar['current']))
		{
			$class .= ' is-current';
		}

		$rects .= '<rect class="' . $class . '" x="' . $x . '" y="' . $y . '" width="' . round($barW, 1) . '" height="' . $height . '" rx="1.5">'
			. '<title>' . htmlspecialcharsbx((string)$bar['title']) . '</title></rect>';

		if ($i % $step === 0 || $i === $count - 1)
		{
			$labels .= '<text class="fgddl-chart-axis" x="' . round($x + $barW / 2, 1) . '" y="' . ($h - 4) . '" text-anchor="middle">'
				. htmlspecialcharsbx((string)$bar['label']) . '</text>';
		}
	}

	return '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . htmlspecialcharsbx($aria) . '">'
		. $grid . $rects . $axis . $labels . '</svg>';
}

function fgDadataLimitFooter(int $updatedAt, int $now, bool $isStale): string
{
	$updatedText = $updatedAt > 0 ? 'обновлено ' . date('d.m H:i', $updatedAt) : 'нет данных';
	if ($isStale)
	{
		$updatedText .= ' · устарело';
	}

	$icon = '<svg viewBox="0 0 16 16" fill="none" aria-hidden="true">'
		. '<path d="M13.5 8a5.5 5.5 0 1 1-1.6-3.9M13.5 2.5v3.2h-3.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>'
		. '</svg>';

	$refreshUrl = fgDadataLimitRefreshUrl() . '?force=Y&redirect=Y&' . bitrix_sessid_get();
	$pageUrl = (string)($GLOBALS['fgDadataLimitPageUrl'] ?? '');
	if ($pageUrl !== '' && $pageUrl[0] === '/' && strpos($pageUrl, '//') !== 0 && strpos($pageUrl, '/dadata_limit/') === false)
	{
		$refreshUrl .= '&backurl=' . rawurlencode($pageUrl);
	}

	return '<div class="fgddl-foot">'
		. '<span class="fgddl-updated">' . htmlspecialcharsbx($updatedText) . '</span>'
		. '<a class="fgddl-refresh" href="' . htmlspecialcharsbx($refreshUrl) . '"'
		. ' data-fg-ddl-refresh="Y" title="Обновить статистику Dadata">'
		. $icon . 'Обновить</a>'
		. '</div>';
}

function fgDadataLimitRefreshUrl(): string
{
	// Всегда /local, иначе ссылка из админки уходила в 404
	return '/local/gadgets/fg/dadata_limit/ajax.php';
}
