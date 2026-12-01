<?php

/**
 * Общий слой админских гаджетов мониторинга портала.
 * Все гаджеты из local/gadgets/fg/* используют эти функции.
 */

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Application;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Data\Cache;

if (!defined('FGMON_VERSION'))
{
	define('FGMON_VERSION', '1.0');
}

/* ------------------------------------------------------------------------- */
/* Утилиты                                                                   */
/* ------------------------------------------------------------------------- */

function fgmon_e($value): string
{
	return htmlspecialcharsbx((string)$value);
}

function fgmon_num($value, int $decimals = 0): string
{
	return number_format((float)$value, $decimals, ',', ' ');
}

function fgmon_bytes($bytes, int $decimals = 1): string
{
	$bytes = (float)$bytes;
	$units = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ', 'ПБ'];
	$index = 0;
	while ($bytes >= 1024 && $index < count($units) - 1)
	{
		$bytes /= 1024;
		$index++;
	}

	return number_format($bytes, $decimals, ',', ' ') . ' ' . $units[$index];
}

function fgmon_pct($part, $total, int $decimals = 0): float
{
	$total = (float)$total;
	if ($total <= 0)
	{
		return 0.0;
	}

	return round(max(0, min(100, ((float)$part / $total) * 100)), $decimals);
}

function fgmon_ago(?int $timestamp): string
{
	if (!$timestamp)
	{
		return '—';
	}

	$diff = time() - $timestamp;
	if ($diff < 0)
	{
		$diff = 0;
	}
	if ($diff < 60)
	{
		return 'только что';
	}
	if ($diff < 3600)
	{
		return floor($diff / 60) . ' мин назад';
	}
	if ($diff < 86400)
	{
		return floor($diff / 3600) . ' ч назад';
	}
	if ($diff < 86400 * 30)
	{
		return floor($diff / 86400) . ' дн назад';
	}

	return date('d.m.Y', $timestamp);
}

function fgmon_mysql_ts(?string $date): int
{
	if (!$date)
	{
		return 0;
	}

	$timestamp = strtotime($date);

	return $timestamp ?: 0;
}

function fgmon_dt(?string $date, string $format = 'd.m.Y H:i'): string
{
	$timestamp = fgmon_mysql_ts($date);

	return $timestamp ? date($format, $timestamp) : '—';
}

function fgmon_name(array $row): string
{
	$name = trim((string)($row['NAME'] ?? '') . ' ' . (string)($row['LAST_NAME'] ?? ''));
	if ($name === '')
	{
		$name = trim((string)($row['user_name'] ?? '') . ' ' . (string)($row['user_last_name'] ?? ''));
	}
	if ($name === '')
	{
		$name = trim((string)($row['name'] ?? ''));
	}

	return $name !== '' ? $name : ('Пользователь #' . (int)($row['ID'] ?? $row['RESPONSIBLE_ID'] ?? 0));
}

function fgmon_short(?string $value, int $length = 46): string
{
	$value = trim((string)$value);
	if (mb_strlen($value) > $length)
	{
		$value = mb_substr($value, 0, $length - 1) . '…';
	}

	return $value;
}

function fgmon_tone_for_pct(float $pct, float $warn = 75, float $bad = 90): string
{
	if ($pct >= $bad)
	{
		return 'bad';
	}
	if ($pct >= $warn)
	{
		return 'warn';
	}

	return 'ok';
}

function fgmon_tone_for_count(int $count, int $warn = 1, int $bad = 100): string
{
	if ($count >= $bad)
	{
		return 'bad';
	}
	if ($count >= $warn)
	{
		return 'warn';
	}

	return 'ok';
}

function fgmon_tone_label(string $tone): string
{
	return [
		'ok' => 'норма',
		'warn' => 'внимание',
		'bad' => 'критично',
		'info' => 'инфо',
		'muted' => 'нет данных',
	][$tone] ?? $tone;
}

/* ------------------------------------------------------------------------- */
/* Кэш и БД                                                                  */
/* ------------------------------------------------------------------------- */

function fgmon_cached(string $key, int $ttl, callable $callback)
{
	static $runtime = [];

	if (array_key_exists($key, $runtime))
	{
		return $runtime[$key];
	}

	$cache = null;
	try
	{
		$cache = Cache::createInstance();
		$cacheId = 'fgmon_' . md5($key);
		if ($cache->initCache($ttl, $cacheId, '/fgmon'))
		{
			$vars = $cache->getVars();
			if (is_array($vars))
			{
				$runtime[$key] = $vars;

				return $vars;
			}
		}
	}
	catch (\Throwable $e)
	{
		$cache = null;
	}

	$data = $callback();

	if ($cache)
	{
		try
		{
			if ($cache->startDataCache())
			{
				$cache->endDataCache($data);
			}
		}
		catch (\Throwable $e)
		{
			// Кэш не критичен для работы гаджета.
		}
	}

	$runtime[$key] = $data;

	return $data;
}

function fgmon_query(string $sql): array
{
	try
	{
		$connection = Application::getConnection();
		$result = $connection->query($sql);
		$rows = [];
		while ($row = $result->fetch())
		{
			$rows[] = $row;
		}

		return $rows;
	}
	catch (\Throwable $e)
	{
		return [];
	}
}

function fgmon_first(string $sql): array
{
	$rows = fgmon_query($sql);

	return $rows[0] ?? [];
}

function fgmon_scalar(string $sql, $default = 0)
{
	$row = fgmon_first($sql);
	if (!$row)
	{
		return $default;
	}

	$value = reset($row);

	return $value === null ? $default : $value;
}

function fgmon_int(string $sql, int $default = 0): int
{
	return (int)fgmon_scalar($sql, $default);
}

/* ------------------------------------------------------------------------- */
/* Сеть и сервер                                                             */
/* ------------------------------------------------------------------------- */

function fgmon_port(string $host, int $port, float $timeout = 0.35): array
{
	static $cache = [];
	$key = $host . ':' . $port;
	if (isset($cache[$key]))
	{
		return $cache[$key];
	}

	$start = microtime(true);
	$connection = @fsockopen($host, $port, $errno, $errstr, $timeout);
	$ms = (int)round((microtime(true) - $start) * 1000);

	if ($connection)
	{
		@fclose($connection);
		$result = ['up' => true, 'ms' => $ms, 'error' => ''];
	}
	else
	{
		$result = ['up' => false, 'ms' => $ms, 'error' => $errstr ?: ('код ' . $errno)];
	}

	return $cache[$key] = $result;
}

function fgmon_services(): array
{
	return fgmon_cached('services', 60, static function (): array {
		$items = [
			['key' => 'http', 'label' => 'Веб HTTP', 'host' => '127.0.0.1', 'port' => 80],
			['key' => 'https', 'label' => 'Веб HTTPS', 'host' => '127.0.0.1', 'port' => 443],
			['key' => 'mysql', 'label' => 'MySQL', 'host' => '127.0.0.1', 'port' => 3306],
			['key' => 'redis', 'label' => 'Redis', 'host' => '127.0.0.1', 'port' => 6379],
			['key' => 'push', 'label' => 'Push/Pull', 'host' => '127.0.0.1', 'port' => 8895],
			['key' => 'ssh', 'label' => 'SSH', 'host' => '127.0.0.1', 'port' => 22],
		];

		foreach ($items as &$item)
		{
			$item = array_merge($item, fgmon_port($item['host'], $item['port']));
		}
		unset($item);

		$up = 0;
		foreach ($items as $item)
		{
			if ($item['up'])
			{
				$up++;
			}
		}

		return [
			'ts' => time(),
			'items' => $items,
			'up' => $up,
			'down' => count($items) - $up,
		];
	});
}

function fgmon_memory(): array
{
	$total = $free = $available = $buffers = $cached = $swapTotal = $swapFree = 0;

	if (is_readable('/proc/meminfo'))
	{
		foreach (file('/proc/meminfo') ?: [] as $line)
		{
			if (preg_match('/^(\w+):\s+(\d+)/', $line, $match))
			{
				$value = (int)$match[2] * 1024;
				switch ($match[1])
				{
					case 'MemTotal':
						$total = $value;
						break;
					case 'MemFree':
						$free = $value;
						break;
					case 'MemAvailable':
						$available = $value;
						break;
					case 'Buffers':
						$buffers = $value;
						break;
					case 'Cached':
						$cached = $value;
						break;
					case 'SwapTotal':
						$swapTotal = $value;
						break;
					case 'SwapFree':
						$swapFree = $value;
						break;
				}
			}
		}
	}

	if ($available <= 0)
	{
		$available = $free + $buffers + $cached;
	}

	$used = max(0, $total - $available);
	$swapUsed = max(0, $swapTotal - $swapFree);

	return [
		'total' => $total,
		'free' => $available,
		'available' => $available,
		'used' => $used,
		'pct' => fgmon_pct($used, $total),
		'swap_total' => $swapTotal,
		'swap_free' => $swapFree,
		'swap_used' => $swapUsed,
		'swap_pct' => fgmon_pct($swapUsed, $swapTotal),
	];
}

function fgmon_server(): array
{
	return fgmon_cached('server', 30, static function (): array {
		$load = function_exists('sys_getloadavg') ? sys_getloadavg() : [0, 0, 0];
		$load = array_map('floatval', $load ?: [0, 0, 0]);

		$cpu = 0;
		if (is_readable('/proc/cpuinfo'))
		{
			$cpu = (int)preg_match_all('/^processor\s*:/m', (string)file_get_contents('/proc/cpuinfo'));
		}
		$cpu = max(1, $cpu);

		$memory = fgmon_memory();

		$diskTotal = @disk_total_space('/home/bitrix/www');
		if (!$diskTotal)
		{
			$diskTotal = @disk_total_space('/');
		}
		$diskFree = @disk_free_space('/home/bitrix/www');
		if ($diskFree === false)
		{
			$diskFree = @disk_free_space('/');
		}
		$diskTotal = (float)$diskTotal;
		$diskFree = (float)$diskFree;
		$diskUsed = max(0, $diskTotal - $diskFree);

		$uptime = 0;
		if (is_readable('/proc/uptime'))
		{
			$parts = explode(' ', (string)file_get_contents('/proc/uptime'));
			$uptime = (int)($parts[0] ?? 0);
		}

		$hostname = gethostname() ?: '—';

		return [
			'ts' => time(),
			'host' => $hostname,
			'ip' => $_SERVER['SERVER_ADDR'] ?? (gethostbyname($hostname) ?: '—'),
			'os' => php_uname('s') . ' ' . php_uname('r'),
			'php' => PHP_VERSION,
			'software' => $_SERVER['SERVER_SOFTWARE'] ?? 'CLI',
			'cpu' => $cpu,
			'load' => $load,
			'load1_pct' => fgmon_pct($load[0], $cpu),
			'mem' => $memory,
			'disk_total' => $diskTotal,
			'disk_used' => $diskUsed,
			'disk_free' => $diskFree,
			'disk_pct' => fgmon_pct($diskUsed, $diskTotal),
			'uptime' => $uptime,
		];
	});
}

function fgmon_uptime_text(int $seconds): string
{
	if ($seconds <= 0)
	{
		return '—';
	}

	$days = floor($seconds / 86400);
	$hours = floor(($seconds % 86400) / 3600);
	$minutes = floor(($seconds % 3600) / 60);

	if ($days > 0)
	{
		return $days . ' д ' . $hours . ' ч';
	}
	if ($hours > 0)
	{
		return $hours . ' ч ' . $minutes . ' мин';
	}

	return $minutes . ' мин';
}

function fgmon_db(): array
{
	return fgmon_cached('db', 60, static function (): array {
		$status = [];
		foreach (fgmon_query('SHOW GLOBAL STATUS') as $row)
		{
			$status[(string)$row['Variable_name']] = $row['Value'];
		}

		$variables = [];
		foreach (fgmon_query('SHOW GLOBAL VARIABLES') as $row)
		{
			$variables[(string)$row['Variable_name']] = $row['Value'];
		}

		$uptime = (int)($status['Uptime'] ?? 0);
		$connections = (int)($status['Threads_connected'] ?? 0);
		$maxConnections = (int)($variables['max_connections'] ?? 0);
		$questions = (int)($status['Questions'] ?? 0);
		$slow = (int)($status['Slow_queries'] ?? 0);
		$readRequests = (int)($status['Innodb_buffer_pool_read_requests'] ?? 0);
		$diskReads = (int)($status['Innodb_buffer_pool_reads'] ?? 0);
		$hitRate = $readRequests > 0 ? round((1 - $diskReads / $readRequests) * 100, 2) : null;

		$sizeMb = (float)fgmon_scalar(
			'SELECT ROUND(SUM(DATA_LENGTH + INDEX_LENGTH) / 1024 / 1024, 1) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()',
			0
		);
		$tables = fgmon_int('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');

		return [
			'ts' => time(),
			'version' => (string)($status['Version'] ?? $variables['version'] ?? ''),
			'uptime' => $uptime,
			'connections' => $connections,
			'max_connections' => $maxConnections,
			'connection_pct' => fgmon_pct($connections, $maxConnections),
			'questions' => $questions,
			'qps' => $uptime > 0 ? round($questions / $uptime, 2) : 0,
			'slow' => $slow,
			'hit_rate' => $hitRate,
			'size_mb' => $sizeMb,
			'tables' => $tables,
		];
	});
}

function fgmon_redis(): array
{
	return fgmon_cached('redis_v3', 60, static function (): array {
		$port = fgmon_port('127.0.0.1', 6379);
		if (!$port['up'])
		{
			return ['ok' => false, 'ts' => time(), 'error' => 'порт 6379 закрыт'];
		}

		$connection = @fsockopen('127.0.0.1', 6379, $errno, $errstr, 0.5);
		if (!$connection)
		{
			return ['ok' => false, 'ts' => time(), 'error' => $errstr ?: 'нет соединения'];
		}

		stream_set_timeout($connection, 2);
		fwrite($connection, "INFO\r\n");
		$raw = '';
		$header = fgets($connection);
		$length = 0;
		if (is_string($header) && preg_match('/^\$(\d+)/', trim($header), $match))
		{
			$length = (int)$match[1];
		}
		if ($length > 0)
		{
			while (strlen($raw) < $length)
			{
				$chunk = fread($connection, min(8192, $length - strlen($raw)));
				if ($chunk === false || $chunk === '')
				{
					break;
				}
				$raw .= $chunk;
			}
		}
		else
		{
			$raw = (string)stream_get_contents($connection);
		}
		fclose($connection);

		$data = [];
		foreach (preg_split('/\r?\n/', $raw) ?: [] as $line)
		{
			if ($line === '' || $line[0] === '#' || strpos($line, ':') === false)
			{
				continue;
			}
			[$key, $value] = explode(':', $line, 2);
			$data[$key] = $value;
		}

		$used = (float)($data['used_memory'] ?? 0);
		$max = (float)($data['maxmemory'] ?? 0);
		$hits = (float)($data['keyspace_hits'] ?? 0);
		$misses = (float)($data['keyspace_misses'] ?? 0);
		$db0 = (string)($data['db0'] ?? '');
		$keys = 0;
		if ($db0 !== '' && preg_match('/keys=(\d+)/', $db0, $match))
		{
			$keys = (int)$match[1];
		}

		return [
			'ok' => true,
			'ts' => time(),
			'used_memory' => $used,
			'used_memory_human' => (string)($data['used_memory_human'] ?? fgmon_bytes($used)),
			'clients' => (int)($data['connected_clients'] ?? 0),
			'uptime' => (int)($data['uptime_in_seconds'] ?? 0),
			'hits' => $hits,
			'misses' => $misses,
			'hit_rate' => ($hits + $misses) > 0 ? round($hits / ($hits + $misses) * 100, 1) : null,
			'maxmemory' => $max,
			'memory_pct' => $max > 0 ? fgmon_pct($used, $max) : null,
			'keys' => $keys,
		];
	});
}

function fgmon_config_services(): array
{
	return fgmon_cached('config_services', 300, static function (): array {
		$serverName = (string)\COption::GetOptionString('main', 'server_name', '');
		$ip = '';
		if ($serverName !== '' && is_readable('/etc/hosts'))
		{
			foreach (file('/etc/hosts') ?: [] as $line)
			{
				if (strpos($line, $serverName) !== false)
				{
					$parts = preg_split('/\s+/', trim($line)) ?: [];
					$ip = (string)($parts[0] ?? '');
					break;
				}
			}
		}

		$items = [];
		$items[] = [
			'label' => 'Портал',
			'host' => $serverName !== '' ? $serverName : '—',
			'meta' => $ip !== '' ? $ip : 'main.server_name',
		];

		$connections = Configuration::getValue('connections');
		$default = is_array($connections) && isset($connections['default']) && is_array($connections['default'])
			? $connections['default']
			: [];
		$items[] = [
			'label' => 'MySQL',
			'host' => (string)($default['host'] ?? 'localhost') . ' / ' . (string)($default['database'] ?? '—'),
			'meta' => 'default connection',
		];

		$shared = (string)\COption::GetOptionString('pull', 'shared_server_address', '');
		if ($shared !== '')
		{
			$items[] = ['label' => 'Push/Pull', 'host' => $shared, 'meta' => 'pull.shared_server_address'];
		}

		$mail = (string)\COption::GetOptionString('ikigai.defaultmail', 'SERVER_HOST', '');
		if ($mail !== '')
		{
			$items[] = ['label' => 'Почта IMAP', 'host' => $mail, 'meta' => 'ikigai.defaultmail'];
		}

		$items[] = ['label' => 'Redis', 'host' => '127.0.0.1:6379', 'meta' => 'локальный кеш'];

		return ['ts' => time(), 'items' => $items];
	});
}

/* ------------------------------------------------------------------------- */
/* Бизнес-процессы, задачи, CRM, агенты                                      */
/* ------------------------------------------------------------------------- */

function fgmon_bp(): array
{
	return fgmon_cached('bp', 120, static function (): array {
		$suspended = fgmon_int('SELECT COUNT(*) FROM b_bp_workflow_instance WHERE STATUS = 3');
		$stale1h = fgmon_int("SELECT COUNT(*) FROM b_bp_workflow_instance WHERE STATUS = 3 AND MODIFIED < DATE_SUB(NOW(), INTERVAL 1 HOUR)");
		$stale24h = fgmon_int("SELECT COUNT(*) FROM b_bp_workflow_instance WHERE STATUS = 3 AND MODIFIED < DATE_SUB(NOW(), INTERVAL 1 DAY)");
		$stale7d = fgmon_int("SELECT COUNT(*) FROM b_bp_workflow_instance WHERE STATUS = 3 AND MODIFIED < DATE_SUB(NOW(), INTERVAL 7 DAY)");
		$activeTasks = fgmon_int('SELECT COUNT(*) FROM b_bp_task WHERE STATUS IN (0, 1, 2)');
		$overdueTasks = fgmon_int('SELECT COUNT(*) FROM b_bp_task WHERE STATUS IN (0, 1, 2) AND OVERDUE_DATE IS NOT NULL AND OVERDUE_DATE < NOW()');
		$activeTemplates = fgmon_int("SELECT COUNT(*) FROM b_bp_workflow_template WHERE ACTIVE = 'Y'");

		$byModule = fgmon_query(
			'SELECT MODULE_ID, COUNT(*) AS CNT FROM b_bp_workflow_instance WHERE STATUS = 3 GROUP BY MODULE_ID ORDER BY CNT DESC LIMIT 6'
		);

		$oldest = fgmon_query(
			'SELECT i.ID, i.MODULE_ID, i.ENTITY, i.DOCUMENT_ID, i.MODIFIED, i.WORKFLOW_TEMPLATE_ID, t.NAME AS TEMPLATE_NAME
			 FROM b_bp_workflow_instance i
			 LEFT JOIN b_bp_workflow_template t ON t.ID = i.WORKFLOW_TEMPLATE_ID
			 WHERE i.STATUS = 3
			 ORDER BY i.MODIFIED ASC
			 LIMIT 5'
		);

		$overdueList = fgmon_query(
			'SELECT ID, NAME, OVERDUE_DATE, CREATED_DATE, WORKFLOW_ID
			 FROM b_bp_task
			 WHERE STATUS IN (0, 1, 2) AND OVERDUE_DATE IS NOT NULL AND OVERDUE_DATE < NOW()
			 ORDER BY OVERDUE_DATE ASC
			 LIMIT 5'
		);

		return [
			'ts' => time(),
			'suspended' => $suspended,
			'stale1h' => $stale1h,
			'stale24h' => $stale24h,
			'stale7d' => $stale7d,
			'fresh' => max(0, $suspended - $stale1h),
			'stale1h_only' => max(0, $stale1h - $stale24h),
			'stale24h_only' => max(0, $stale24h - $stale7d),
			'active_tasks' => $activeTasks,
			'overdue_tasks' => $overdueTasks,
			'active_templates' => $activeTemplates,
			'by_module' => $byModule,
			'oldest' => $oldest,
			'overdue_list' => $overdueList,
		];
	});
}

function fgmon_tasks(): array
{
	return fgmon_cached('tasks', 120, static function (): array {
		$openWhere = 'STATUS IN (1, 2, 3, 4, 6)';
		$open = fgmon_int("SELECT COUNT(*) FROM b_tasks WHERE {$openWhere}");
		$overdue = fgmon_int("SELECT COUNT(*) FROM b_tasks WHERE {$openWhere} AND DEADLINE IS NOT NULL AND DEADLINE < NOW()");
		$soon = fgmon_int("SELECT COUNT(*) FROM b_tasks WHERE {$openWhere} AND DEADLINE IS NOT NULL AND DEADLINE >= NOW() AND DEADLINE < DATE_ADD(NOW(), INTERVAL 7 DAY)");
		$today = fgmon_int("SELECT COUNT(*) FROM b_tasks WHERE {$openWhere} AND DEADLINE IS NOT NULL AND DEADLINE >= NOW() AND DEADLINE < DATE_ADD(CURDATE(), INTERVAL 1 DAY)");
		$threeDays = fgmon_int("SELECT COUNT(*) FROM b_tasks WHERE {$openWhere} AND DEADLINE IS NOT NULL AND DEADLINE >= NOW() AND DEADLINE < DATE_ADD(NOW(), INTERVAL 3 DAY)");
		$completedToday = fgmon_int("SELECT COUNT(*) FROM b_tasks WHERE STATUS = 5 AND CLOSED_DATE >= CURDATE()");

		$overdueList = fgmon_query(
			"SELECT t.ID, t.TITLE, t.DEADLINE, t.RESPONSIBLE_ID, u.NAME, u.LAST_NAME
			 FROM b_tasks t
			 LEFT JOIN b_user u ON u.ID = t.RESPONSIBLE_ID
			 WHERE {$openWhere} AND t.DEADLINE IS NOT NULL AND t.DEADLINE < NOW()
			 ORDER BY t.DEADLINE ASC
			 LIMIT 5"
		);

		$soonList = fgmon_query(
			"SELECT t.ID, t.TITLE, t.DEADLINE, t.RESPONSIBLE_ID, u.NAME, u.LAST_NAME
			 FROM b_tasks t
			 LEFT JOIN b_user u ON u.ID = t.RESPONSIBLE_ID
			 WHERE {$openWhere} AND t.DEADLINE IS NOT NULL AND t.DEADLINE >= NOW() AND t.DEADLINE < DATE_ADD(NOW(), INTERVAL 7 DAY)
			 ORDER BY t.DEADLINE ASC
			 LIMIT 5"
		);

		$byUser = fgmon_query(
			"SELECT RESPONSIBLE_ID, COUNT(*) AS CNT
			 FROM b_tasks
			 WHERE {$openWhere} AND DEADLINE IS NOT NULL AND DEADLINE < NOW()
			 GROUP BY RESPONSIBLE_ID
			 ORDER BY CNT DESC
			 LIMIT 20"
		);

		return [
			'ts' => time(),
			'open' => $open,
			'overdue' => $overdue,
			'soon' => $soon,
			'today' => $today,
			'three_days' => $threeDays,
			'completed_today' => $completedToday,
			'overdue_list' => $overdueList,
			'soon_list' => $soonList,
			'by_user' => $byUser,
		];
	});
}

function fgmon_crm(): array
{
	return fgmon_cached('crm', 120, static function (): array {
		$openActs = fgmon_int("SELECT COUNT(*) FROM b_crm_act WHERE COMPLETED = 'N'");
		$overdueActs = fgmon_int("SELECT COUNT(*) FROM b_crm_act WHERE COMPLETED = 'N' AND DEADLINE IS NOT NULL AND DEADLINE < NOW()");
		$dealsOpen = fgmon_int("SELECT COUNT(*) FROM b_crm_deal WHERE CLOSED = 'N'");
		$dealsOverdue = fgmon_int("SELECT COUNT(*) FROM b_crm_deal WHERE CLOSED = 'N' AND CLOSEDATE IS NOT NULL AND CLOSEDATE < CURDATE()");
		$dealsStale = fgmon_int("SELECT COUNT(*) FROM b_crm_deal WHERE CLOSED = 'N' AND MOVED_TIME IS NOT NULL AND MOVED_TIME < DATE_SUB(NOW(), INTERVAL 14 DAY)");
		$dealsFlagged = fgmon_int(
			"SELECT COUNT(*) FROM b_crm_deal
			 WHERE CLOSED = 'N'
			   AND ((CLOSEDATE IS NOT NULL AND CLOSEDATE < CURDATE())
			        OR (MOVED_TIME IS NOT NULL AND MOVED_TIME < DATE_SUB(NOW(), INTERVAL 14 DAY)))"
		);
		$leadsNew = fgmon_int("SELECT COUNT(*) FROM b_crm_lead WHERE STATUS_ID = 'NEW'");

		$overdueActsList = fgmon_query(
			"SELECT a.ID, a.SUBJECT, a.DEADLINE, a.RESPONSIBLE_ID, a.OWNER_TYPE_ID, a.OWNER_ID, u.NAME, u.LAST_NAME
			 FROM b_crm_act a
			 LEFT JOIN b_user u ON u.ID = a.RESPONSIBLE_ID
			 WHERE a.COMPLETED = 'N' AND a.DEADLINE IS NOT NULL AND a.DEADLINE < NOW()
			 ORDER BY a.DEADLINE ASC
			 LIMIT 5"
		);

		$dealsList = fgmon_query(
			"SELECT d.ID, d.TITLE, d.CLOSEDATE, d.MOVED_TIME, d.ASSIGNED_BY_ID, u.NAME, u.LAST_NAME
			 FROM b_crm_deal d
			 LEFT JOIN b_user u ON u.ID = d.ASSIGNED_BY_ID
			 WHERE d.CLOSED = 'N'
			   AND ((d.CLOSEDATE IS NOT NULL AND d.CLOSEDATE < CURDATE())
			        OR (d.MOVED_TIME IS NOT NULL AND d.MOVED_TIME < DATE_SUB(NOW(), INTERVAL 14 DAY)))
			 ORDER BY d.CLOSEDATE ASC
			 LIMIT 5"
		);

		$byUser = fgmon_query(
			"SELECT RESPONSIBLE_ID, COUNT(*) AS CNT
			 FROM b_crm_act
			 WHERE COMPLETED = 'N' AND DEADLINE IS NOT NULL AND DEADLINE < NOW()
			 GROUP BY RESPONSIBLE_ID
			 ORDER BY CNT DESC
			 LIMIT 20"
		);

		$types = fgmon_query(
			"SELECT PROVIDER_ID, COUNT(*) AS CNT
			 FROM b_crm_act
			 WHERE COMPLETED = 'N'
			 GROUP BY PROVIDER_ID
			 ORDER BY CNT DESC
			 LIMIT 5"
		);

		return [
			'ts' => time(),
			'open_acts' => $openActs,
			'overdue_acts' => $overdueActs,
			'deals_open' => $dealsOpen,
			'deals_overdue' => $dealsOverdue,
			'deals_stale' => $dealsStale,
			'deals_flagged' => $dealsFlagged,
			'deals_ok' => max(0, $dealsOpen - $dealsFlagged),
			'leads_new' => $leadsNew,
			'overdue_acts_list' => $overdueActsList,
			'deals_list' => $dealsList,
			'by_user' => $byUser,
			'types' => $types,
		];
	});
}

function fgmon_agents(): array
{
	return fgmon_cached('agents', 120, static function (): array {
		$active = fgmon_int("SELECT COUNT(*) FROM b_agent WHERE ACTIVE = 'Y'");
		$overdue = fgmon_int("SELECT COUNT(*) FROM b_agent WHERE ACTIVE = 'Y' AND NEXT_EXEC IS NOT NULL AND NEXT_EXEC < NOW()");
		$running = fgmon_int("SELECT COUNT(*) FROM b_agent WHERE ACTIVE = 'Y' AND RUNNING = 'Y'");
		$retry = fgmon_int("SELECT COUNT(*) FROM b_agent WHERE ACTIVE = 'Y' AND RETRY_COUNT > 0");

		$list = fgmon_query(
			"SELECT ID, NAME, NEXT_EXEC, RETRY_COUNT, RUNNING, LAST_EXEC
			 FROM b_agent
			 WHERE ACTIVE = 'Y' AND (NEXT_EXEC < NOW() OR RETRY_COUNT > 0 OR RUNNING = 'Y')
			 ORDER BY RETRY_COUNT DESC, NEXT_EXEC ASC
			 LIMIT 5"
		);

		return [
			'ts' => time(),
			'active' => $active,
			'overdue' => $overdue,
			'running' => $running,
			'retry' => $retry,
			'ok' => max(0, $active - $overdue),
			'list' => $list,
		];
	});
}

/* ------------------------------------------------------------------------- */
/* Пользователи                                                              */
/* ------------------------------------------------------------------------- */

function fgmon_users(): array
{
	return fgmon_cached('users', 120, static function (): array {
		$base = "ACTIVE = 'Y' AND EXTERNAL_AUTH_ID IS NULL";
		$total = fgmon_int("SELECT COUNT(*) FROM b_user WHERE {$base}");
		$online = fgmon_int("SELECT COUNT(*) FROM b_user WHERE {$base} AND LAST_ACTIVITY_DATE IS NOT NULL AND LAST_ACTIVITY_DATE >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
		$today = fgmon_int("SELECT COUNT(*) FROM b_user WHERE {$base} AND LAST_ACTIVITY_DATE IS NOT NULL AND LAST_ACTIVITY_DATE >= CURDATE()");
		$week = fgmon_int("SELECT COUNT(*) FROM b_user WHERE {$base} AND LAST_ACTIVITY_DATE IS NOT NULL AND LAST_ACTIVITY_DATE >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
		$inactive30 = fgmon_int("SELECT COUNT(*) FROM b_user WHERE {$base} AND (LAST_ACTIVITY_DATE IS NULL OR LAST_ACTIVITY_DATE < DATE_SUB(NOW(), INTERVAL 30 DAY))");
		$inactive90 = fgmon_int("SELECT COUNT(*) FROM b_user WHERE {$base} AND (LAST_ACTIVITY_DATE IS NULL OR LAST_ACTIVITY_DATE < DATE_SUB(NOW(), INTERVAL 90 DAY))");
		$never = fgmon_int("SELECT COUNT(*) FROM b_user WHERE {$base} AND LAST_ACTIVITY_DATE IS NULL");
		$new7 = fgmon_int("SELECT COUNT(*) FROM b_user WHERE {$base} AND DATE_REGISTER >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
		$new30 = fgmon_int("SELECT COUNT(*) FROM b_user WHERE {$base} AND DATE_REGISTER >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
		$blocked = fgmon_int("SELECT COUNT(*) FROM b_user WHERE BLOCKED = 'Y'");

		$recent = fgmon_query(
			"SELECT ID, NAME, LAST_NAME, LOGIN, LAST_ACTIVITY_DATE, LAST_LOGIN
			 FROM b_user
			 WHERE {$base}
			 ORDER BY LAST_ACTIVITY_DATE DESC
			 LIMIT 5"
		);

		$oldest = fgmon_query(
			"SELECT ID, NAME, LAST_NAME, LOGIN, LAST_ACTIVITY_DATE, LAST_LOGIN
			 FROM b_user
			 WHERE {$base}
			 ORDER BY LAST_ACTIVITY_DATE ASC
			 LIMIT 5"
		);

		$newest = fgmon_query(
			"SELECT ID, NAME, LAST_NAME, LOGIN, DATE_REGISTER, LAST_ACTIVITY_DATE
			 FROM b_user
			 WHERE {$base}
			 ORDER BY DATE_REGISTER DESC
			 LIMIT 5"
		);

		return [
			'ts' => time(),
			'total' => $total,
			'online' => $online,
			'today' => $today,
			'week' => $week,
			'active_week' => $week,
			'inactive30' => $inactive30,
			'inactive90' => $inactive90,
			'never' => $never,
			'new7' => $new7,
			'new30' => $new30,
			'blocked' => $blocked,
			'recent' => $recent,
			'oldest' => $oldest,
			'newest' => $newest,
		];
	});
}

function fgmon_user_rating(): array
{
	return fgmon_cached('user_rating', 180, static function (): array {
		$taskCounts = [];
		foreach (fgmon_query(
			"SELECT RESPONSIBLE_ID, COUNT(*) AS CNT
			 FROM b_tasks
			 WHERE STATUS IN (1, 2, 3, 4, 6) AND DEADLINE IS NOT NULL AND DEADLINE < NOW() AND RESPONSIBLE_ID > 0
			 GROUP BY RESPONSIBLE_ID"
		) as $row)
		{
			$taskCounts[(int)$row['RESPONSIBLE_ID']] = (int)$row['CNT'];
		}

		$actCounts = [];
		foreach (fgmon_query(
			"SELECT RESPONSIBLE_ID, COUNT(*) AS CNT
			 FROM b_crm_act
			 WHERE COMPLETED = 'N' AND DEADLINE IS NOT NULL AND DEADLINE < NOW() AND RESPONSIBLE_ID > 0
			 GROUP BY RESPONSIBLE_ID"
		) as $row)
		{
			$actCounts[(int)$row['RESPONSIBLE_ID']] = (int)$row['CNT'];
		}

		$ids = array_unique(array_merge(array_keys($taskCounts), array_keys($actCounts)));
		$rows = [];
		foreach ($ids as $userId)
		{
			$tasks = (int)($taskCounts[$userId] ?? 0);
			$acts = (int)($actCounts[$userId] ?? 0);
			$rows[] = [
				'user_id' => (int)$userId,
				'tasks' => $tasks,
				'acts' => $acts,
				'total' => $tasks + $acts,
			];
		}

		usort($rows, static function (array $a, array $b): int {
			return $b['total'] <=> $a['total'];
		});
		$rows = array_slice($rows, 0, 5);
		$totalOverdueTasks = array_sum($taskCounts);
		$totalOverdueActs = array_sum($actCounts);
		$usersWithIssues = count($ids);

		if ($rows !== [])
		{
			$idsSql = implode(',', array_map('intval', array_column($rows, 'user_id')));
			$users = [];
			foreach (fgmon_query("SELECT ID, NAME, LAST_NAME, LOGIN FROM b_user WHERE ID IN ({$idsSql})") as $user)
			{
				$users[(int)$user['ID']] = $user;
			}
			foreach ($rows as &$row)
			{
				$user = $users[$row['user_id']] ?? [];
				$row['name'] = fgmon_name($user);
				$row['login'] = (string)($user['LOGIN'] ?? '');
			}
			unset($row);
		}

		return [
			'ts' => time(),
			'rows' => $rows,
			'total_overdue_tasks' => $totalOverdueTasks,
			'total_overdue_acts' => $totalOverdueActs,
			'users_with_issues' => $usersWithIssues,
		];
	});
}

/* ------------------------------------------------------------------------- */
/* Безопасность и обновления                                                 */
/* ------------------------------------------------------------------------- */

function fgmon_security(): array
{
	return fgmon_cached('security', 180, static function (): array {
		$admins = fgmon_query(
			"SELECT u.ID, u.NAME, u.LAST_NAME, u.LOGIN, u.LAST_LOGIN
			 FROM b_user u
			 INNER JOIN b_user_group g ON g.USER_ID = u.ID
			 WHERE g.GROUP_ID = 1 AND u.ACTIVE = 'Y'
			 GROUP BY u.ID
			 ORDER BY u.LAST_LOGIN DESC
			 LIMIT 5"
		);
		$adminCount = fgmon_int(
			"SELECT COUNT(DISTINCT u.ID)
			 FROM b_user u
			 INNER JOIN b_user_group g ON g.USER_ID = u.ID
			 WHERE g.GROUP_ID = 1 AND u.ACTIVE = 'Y'"
		);
		$blocked = fgmon_int("SELECT COUNT(*) FROM b_user WHERE BLOCKED = 'Y'");
		$loginAttempts = fgmon_int('SELECT COUNT(*) FROM b_user WHERE LOGIN_ATTEMPTS > 0');
		$attemptUsers = fgmon_query(
			'SELECT ID, NAME, LAST_NAME, LOGIN, LOGIN_ATTEMPTS, LAST_LOGIN
			 FROM b_user
			 WHERE LOGIN_ATTEMPTS > 0
			 ORDER BY LOGIN_ATTEMPTS DESC
			 LIMIT 5'
		);

		$auth24 = fgmon_int("SELECT COUNT(*) FROM b_event_log WHERE AUDIT_TYPE_ID = 'USER_AUTHORIZE' AND TIMESTAMP_X >= DATE_SUB(NOW(), INTERVAL 1 DAY)");
		$logins24 = fgmon_int("SELECT COUNT(*) FROM b_event_log WHERE AUDIT_TYPE_ID = 'USER_LOGIN' AND TIMESTAMP_X >= DATE_SUB(NOW(), INTERVAL 1 DAY)");
		$events7 = fgmon_int('SELECT COUNT(*) FROM b_event_log WHERE TIMESTAMP_X >= DATE_SUB(NOW(), INTERVAL 7 DAY)');
		$eventTypes = fgmon_query(
			"SELECT AUDIT_TYPE_ID, COUNT(*) AS CNT
			 FROM b_event_log
			 WHERE TIMESTAMP_X >= DATE_SUB(NOW(), INTERVAL 7 DAY)
			 GROUP BY AUDIT_TYPE_ID
			 ORDER BY CNT DESC
			 LIMIT 6"
		);

		$check = fgmon_first('SELECT TEST_DATE, RESULTS FROM b_security_sitecheck ORDER BY ID DESC LIMIT 1');
		$issues = [];
		if (!empty($check['RESULTS']))
		{
			$decoded = @unserialize($check['RESULTS'], ['allowed_classes' => false]);
			if (is_array($decoded))
			{
				$issues = $decoded;
			}
		}
		$severity = ['HIGHT' => 0, 'MIDDLE' => 0, 'LOW' => 0];
		foreach ($issues as $issue)
		{
			$level = (string)($issue['critical'] ?? '');
			if (isset($severity[$level]))
			{
				$severity[$level]++;
			}
		}

		$lastUpdate = (int)\COption::GetOptionInt('main', 'update_system_update_time', 0);
		$lastCheck = (int)\COption::GetOptionInt('main', 'update_system_check_time', 0);
		$autocheckRaw = (string)\COption::GetOptionString('main', '~update_autocheck_result', '');
		$autocheck = @unserialize($autocheckRaw, ['allowed_classes' => false]);
		$license = (string)\COption::GetOptionString('main', '~license_name', '');
		$modules = fgmon_int('SELECT COUNT(*) FROM b_module');

		return [
			'ts' => time(),
			'admins' => $admins,
			'admin_count' => $adminCount,
			'blocked' => $blocked,
			'login_attempts' => $loginAttempts,
			'attempt_users' => $attemptUsers,
			'auth24' => $auth24,
			'logins24' => $logins24,
			'events7' => $events7,
			'event_types' => $eventTypes,
			'sitecheck_date' => (string)($check['TEST_DATE'] ?? ''),
			'severity' => $severity,
			'last_update' => $lastUpdate,
			'last_check' => $lastCheck,
			'license' => $license,
			'modules' => $modules,
			'days_update' => $lastUpdate > 0 ? (int)floor((time() - $lastUpdate) / 86400) : null,
			'days_check' => $lastCheck > 0 ? (int)floor((time() - $lastCheck) / 86400) : null,
			'autocheck' => is_array($autocheck) ? $autocheck : [],
			'version' => defined('SM_VERSION') ? SM_VERSION : '',
			'version_date' => defined('SM_VERSION_DATE') ? SM_VERSION_DATE : '',
		];
	});
}

/* ------------------------------------------------------------------------- */
/* Интеграции                                                                */
/* ------------------------------------------------------------------------- */

function fgmon_integrations(): array
{
	return fgmon_cached('integrations', 180, static function (): array {
		$pullMode = (string)\COption::GetOptionString('pull', 'server_mode', '');
		$pullShared = (string)\COption::GetOptionString('pull', 'shared_server_address', '');
		$pullRegistered = (string)\COption::GetOptionString('pull', 'registered_on_shared_server', 'N');
		$pullPush = (string)\COption::GetOptionString('pull', 'push', 'N');
		$pullWebsocket = (string)\COption::GetOptionString('pull', 'websocket', 'N');
		$pullPorts = [
			['label' => 'Push 8893', 'host' => '127.0.0.1', 'port' => 8893],
			['label' => 'SSL 8894', 'host' => '127.0.0.1', 'port' => 8894],
			['label' => 'Publish 8895', 'host' => '127.0.0.1', 'port' => 8895],
			['label' => 'Publish 9010', 'host' => '127.0.0.1', 'port' => 9010],
		];
		foreach ($pullPorts as &$pullPort)
		{
			$pullPort = array_merge($pullPort, fgmon_port('127.0.0.1', $pullPort['port']));
		}
		unset($pullPort);

		$mailboxes = fgmon_int('SELECT COUNT(*) FROM b_mail_mailbox');
		$mailboxesActive = fgmon_int("SELECT COUNT(*) FROM b_mail_mailbox WHERE ACTIVE = 'Y'");
		$messages = fgmon_int('SELECT COUNT(*) FROM b_mail_message');
		$lastMailbox = fgmon_first('SELECT MAX(TIMESTAMP_X) AS LAST_SYNC FROM b_mail_mailbox');
		$mailHost = (string)\COption::GetOptionString('ikigai.defaultmail', 'SERVER_HOST', '');

		$restApps = fgmon_int('SELECT COUNT(*) FROM b_rest_app');
		$restWebhooks = fgmon_int('SELECT COUNT(*) FROM b_rest_incoming_webhook_attribute');
		$restOffline = fgmon_int('SELECT COUNT(*) FROM b_rest_event_offline');
		$restRecent = fgmon_query(
			"SELECT a.APP_NAME, COUNT(*) AS CNT
			 FROM b_rest_app_log l
			 LEFT JOIN b_rest_app a ON a.ID = l.APP_ID
			 WHERE l.TIMESTAMP_X >= DATE_SUB(NOW(), INTERVAL 7 DAY)
			 GROUP BY l.APP_ID, a.APP_NAME
			 ORDER BY CNT DESC
			 LIMIT 5"
		);

		return [
			'ts' => time(),
			'pull_mode' => $pullMode,
			'pull_shared' => $pullShared,
			'pull_registered' => $pullRegistered,
			'pull_push' => $pullPush,
			'pull_websocket' => $pullWebsocket,
			'pull_ports' => $pullPorts,
			'mailboxes' => $mailboxes,
			'mailboxes_active' => $mailboxesActive,
			'messages' => $messages,
			'last_mailbox' => (string)($lastMailbox['LAST_SYNC'] ?? ''),
			'mail_host' => $mailHost,
			'rest_apps' => $restApps,
			'rest_webhooks' => $restWebhooks,
			'rest_offline' => $restOffline,
			'rest_recent' => $restRecent,
		];
	});
}

/* ------------------------------------------------------------------------- */
/* Сводка и алерты                                                           */
/* ------------------------------------------------------------------------- */

function fgmon_health(): array
{
	return fgmon_cached('health_v2', 60, static function (): array {
		$server = fgmon_server();
		$services = fgmon_services();
		$bp = fgmon_bp();
		$tasks = fgmon_tasks();
		$crm = fgmon_crm();
		$agents = fgmon_agents();
		$security = fgmon_security();
		$portals = fgmon_portals();

		$serverTone = 'ok';
		if ($services['down'] > 0 || $server['load1_pct'] >= 100 || $server['mem']['pct'] >= 90 || $server['disk_pct'] >= 90)
		{
			$serverTone = 'bad';
		}
		elseif ($server['load1_pct'] >= 70 || $server['mem']['pct'] >= 80 || $server['disk_pct'] >= 80)
		{
			$serverTone = 'warn';
		}

		$bpTone = $bp['stale7d'] > 0 ? 'bad' : ($bp['stale24h'] > 0 ? 'warn' : 'ok');
		$taskTone = $tasks['overdue'] >= 500 ? 'bad' : ($tasks['overdue'] > 0 ? 'warn' : 'ok');
		$crmTone = $crm['overdue_acts'] >= 500 ? 'bad' : ($crm['overdue_acts'] > 0 ? 'warn' : 'ok');
		$agentTone = ($agents['retry'] > 0 || $agents['overdue'] > 0) ? 'warn' : 'ok';
		$securityTone = ($security['login_attempts'] > 0 || $security['severity']['HIGHT'] > 0) ? 'warn' : 'ok';
		$updateTone = $security['days_update'] === null ? 'muted' : ($security['days_update'] > 365 ? 'bad' : ($security['days_update'] > 180 ? 'warn' : 'ok'));
		$portalTone = ($portals['down'] > 0 || $portals['critical'] > 0) ? 'bad' : ($portals['warn'] > 0 ? 'warn' : 'ok');

		$items = [
			['key' => 'servers', 'label' => 'Серверы', 'tone' => $serverTone, 'value' => $serverTone === 'ok' ? 'норма' : fgmon_tone_label($serverTone), 'detail' => $services['down'] > 0 ? ($services['down'] . ' из ' . count($services['items']) . ' портов недоступны') : ('все ' . count($services['items']) . ' портов онлайн')],
			['key' => 'bp', 'label' => 'Бизнес-процессы', 'tone' => $bpTone, 'value' => (string)$bp['suspended'], 'detail' => '> 7 дней: ' . $bp['stale7d']],
			['key' => 'tasks', 'label' => 'Задачи', 'tone' => $taskTone, 'value' => (string)$tasks['overdue'], 'detail' => 'просрочено'],
			['key' => 'crm', 'label' => 'CRM', 'tone' => $crmTone, 'value' => (string)$crm['overdue_acts'], 'detail' => 'просроченных дел'],
			['key' => 'agents', 'label' => 'Агенты', 'tone' => $agentTone, 'value' => (string)$agents['retry'], 'detail' => 'с ошибками'],
			['key' => 'security', 'label' => 'Безопасность', 'tone' => $securityTone, 'value' => (string)$security['severity']['HIGHT'], 'detail' => 'высоких рисков'],
			['key' => 'updates', 'label' => 'Обновления', 'tone' => $updateTone, 'value' => $security['days_update'] === null ? '—' : $security['days_update'] . ' дн', 'detail' => 'с последнего обновления'],
			['key' => 'portals', 'label' => 'Порталы', 'tone' => $portalTone, 'value' => $portals['online'] . '/' . count($portals['items']), 'detail' => $portals['critical'] > 0 ? ($portals['critical'] . ' критично') : ($portals['down'] . ' недоступно')],
		];

		$bad = 0;
		$warn = 0;
		foreach ($items as $item)
		{
			if ($item['tone'] === 'bad')
			{
				$bad++;
			}
			elseif ($item['tone'] === 'warn')
			{
				$warn++;
			}
		}

		$overall = $bad > 0 ? 'bad' : ($warn > 0 ? 'warn' : 'ok');

		return [
			'ts' => time(),
			'overall' => $overall,
			'bad' => $bad,
			'warn' => $warn,
			'items' => $items,
			'server' => $server,
			'services' => $services,
			'bp' => $bp,
			'tasks' => $tasks,
			'crm' => $crm,
			'agents' => $agents,
			'security' => $security,
			'portals' => $portals,
		];
	});
}

function fgmon_alerts(): array
{
	$health = fgmon_health();
	$alerts = [];

	$services = $health['services'];
	foreach ($services['items'] as $service)
	{
		if (!$service['up'])
		{
			$alerts[] = [
				'tone' => 'bad',
				'title' => 'Сервис недоступен: ' . $service['label'],
				'meta' => $service['host'] . ':' . $service['port'] . ' · ' . $service['error'],
				'value' => 'offline',
				'url' => '',
				'weight' => 1000,
			];
		}
	}

	$server = $health['server'];
	if ($server['disk_pct'] >= 80)
	{
		$alerts[] = [
			'tone' => $server['disk_pct'] >= 90 ? 'bad' : 'warn',
			'title' => 'Диск заполнен на ' . (int)$server['disk_pct'] . '%',
			'meta' => fgmon_bytes($server['disk_free']) . ' свободно из ' . fgmon_bytes($server['disk_total']),
			'value' => (int)$server['disk_pct'] . '%',
			'url' => '',
			'weight' => 900,
		];
	}
	if ($server['mem']['pct'] >= 80)
	{
		$alerts[] = [
			'tone' => $server['mem']['pct'] >= 90 ? 'bad' : 'warn',
			'title' => 'Память занята на ' . (int)$server['mem']['pct'] . '%',
			'meta' => fgmon_bytes($server['mem']['used']) . ' из ' . fgmon_bytes($server['mem']['total']),
			'value' => (int)$server['mem']['pct'] . '%',
			'url' => '',
			'weight' => 850,
		];
	}
	if ($server['load1_pct'] >= 70)
	{
		$alerts[] = [
			'tone' => $server['load1_pct'] >= 100 ? 'bad' : 'warn',
			'title' => 'Высокая нагрузка CPU',
			'meta' => fgmon_num($server['load'][0], 2) . ' при ' . $server['cpu'] . ' ядрах',
			'value' => (int)$server['load1_pct'] . '%',
			'url' => '',
			'weight' => 800,
		];
	}

	$bp = $health['bp'];
	if ($bp['stale24h'] > 0)
	{
		$alerts[] = [
			'tone' => $bp['stale7d'] > 0 ? 'bad' : 'warn',
			'title' => 'Зависшие бизнес-процессы',
			'meta' => $bp['stale1h'] . ' старше часа, ' . $bp['stale24h'] . ' старше суток, ' . $bp['stale7d'] . ' старше недели',
			'value' => (string)$bp['stale24h'],
			'url' => '/bitrix/admin/bizproc_bizproc_workflow_admin.php?lang=ru',
			'weight' => 700,
		];
	}

	$tasks = $health['tasks'];
	if ($tasks['overdue'] > 0)
	{
		$alerts[] = [
			'tone' => $tasks['overdue'] >= 500 ? 'bad' : 'warn',
			'title' => 'Просроченные задачи',
			'meta' => 'Открытых задач: ' . $tasks['open'] . ', на неделю: ' . $tasks['soon'],
			'value' => (string)$tasks['overdue'],
			'url' => '/company/personal/user/0/tasks/',
			'weight' => 600,
		];
	}

	$crm = $health['crm'];
	if ($crm['overdue_acts'] > 0)
	{
		$alerts[] = [
			'tone' => $crm['overdue_acts'] >= 500 ? 'bad' : 'warn',
			'title' => 'Просроченные дела CRM',
			'meta' => 'Открытых дел: ' . $crm['open_acts'] . ', новых лидов: ' . $crm['leads_new'],
			'value' => (string)$crm['overdue_acts'],
			'url' => '/crm/activity/',
			'weight' => 550,
		];
	}

	$agents = $health['agents'];
	if ($agents['retry'] > 0 || $agents['overdue'] > 0)
	{
		$alerts[] = [
			'tone' => 'warn',
			'title' => 'Проблемы с агентами',
			'meta' => 'С ошибками: ' . $agents['retry'] . ', просрочены: ' . $agents['overdue'] . ', выполняются: ' . $agents['running'],
			'value' => (string)($agents['retry'] + $agents['overdue']),
			'url' => '/bitrix/admin/agent_list.php?lang=ru',
			'weight' => 500,
		];
	}

	$security = $health['security'];
	if ($security['login_attempts'] > 0)
	{
		$alerts[] = [
			'tone' => 'warn',
			'title' => 'Неудачные попытки входа',
			'meta' => 'Пользователей с попытками: ' . $security['login_attempts'] . ', заблокировано: ' . $security['blocked'],
			'value' => (string)$security['login_attempts'],
			'url' => '/bitrix/admin/event_log.php?lang=ru',
			'weight' => 450,
		];
	}
	if ($security['severity']['HIGHT'] > 0)
	{
		$alerts[] = [
			'tone' => 'warn',
			'title' => 'Высокие риски в аудите безопасности',
			'meta' => 'Высоких: ' . $security['severity']['HIGHT'] . ', средних: ' . $security['severity']['MIDDLE'] . ', низких: ' . $security['severity']['LOW'],
			'value' => (string)$security['severity']['HIGHT'],
			'url' => '/bitrix/admin/security_panel.php?lang=ru',
			'weight' => 400,
		];
	}
	if ($security['days_update'] !== null && $security['days_update'] > 180)
	{
		$alerts[] = [
			'tone' => $security['days_update'] > 365 ? 'bad' : 'warn',
			'title' => 'Ядро давно не обновлялось',
			'meta' => 'Последнее обновление: ' . fgmon_dt(date('Y-m-d H:i:s', $security['last_update'])) . ', версия ' . $security['version'],
			'value' => $security['days_update'] . ' дн',
			'url' => '/bitrix/admin/update_system.php?lang=ru',
			'weight' => 350,
		];
	}

	$portals = $health['portals'];
	$portalDown = [];
	$portalCritical = [];
	$portalWarn = [];
	foreach ($portals['items'] as $portal)
	{
		if (!$portal['up'])
		{
			$portalDown[] = $portal['name'];
		}
		elseif ($portal['tone'] === 'bad')
		{
			$detail = $portal['name'];
			if (is_array($portal['tls']) && !empty($portal['tls']['ok']) && isset($portal['tls']['days']))
			{
				$detail .= ' (TLS ' . (int)$portal['tls']['days'] . ' дн)';
			}
			$portalCritical[] = $detail;
		}
		elseif ($portal['tone'] === 'warn')
		{
			$portalWarn[] = $portal['name'];
		}
	}
	if ($portalDown !== [])
	{
		$alerts[] = [
			'tone' => 'bad',
			'title' => 'Порталы недоступны',
			'meta' => implode(', ', $portalDown),
			'value' => (string)count($portalDown),
			'url' => '',
			'weight' => 950,
		];
	}
	if ($portalCritical !== [])
	{
		$alerts[] = [
			'tone' => 'bad',
			'title' => 'Критично у порталов',
			'meta' => implode(', ', $portalCritical),
			'value' => (string)count($portalCritical),
			'url' => '',
			'weight' => 900,
		];
	}
	if ($portalWarn !== [])
	{
		$alerts[] = [
			'tone' => 'warn',
			'title' => 'Замечания к порталам',
			'meta' => implode(', ', $portalWarn),
			'value' => (string)count($portalWarn),
			'url' => '',
			'weight' => 300,
		];
	}

	usort($alerts, static function (array $a, array $b): int {
		if ($a['tone'] !== $b['tone'])
		{
			$order = ['bad' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3];
			return ($order[$a['tone']] ?? 9) <=> ($order[$b['tone']] ?? 9);
		}

		return $b['weight'] <=> $a['weight'];
	});

	return ['ts' => time(), 'items' => $alerts];
}

/* ------------------------------------------------------------------------- */
/* UI                                                                        */
/* ------------------------------------------------------------------------- */

function fgmon_css(): string
{
	static $printed = false;
	if ($printed)
	{
		return '';
	}
	$printed = true;

	return <<<'CSS'
<style>
.fgmon{--fg-text:#333;--fg-muted:#8a949e;--fg-border:#e6e9ec;--fg-soft:#f7f9fa;--fg-ok:#2fc26e;--fg-warn:#f5a623;--fg-bad:#e5484d;--fg-info:#2f9fd6;--fg-muted2:#c9d1d9;font-family:var(--ui-font-family-primary,"Open Sans","Helvetica Neue",Arial,sans-serif);font-size:13px;line-height:1.4;color:var(--fg-text);padding:1px 0}
.fgmon *{box-sizing:border-box}
.fgmon a{color:#0b66c3;text-decoration:none}
.fgmon a:hover{text-decoration:underline}
.fgmon-head{display:flex;align-items:flex-start;justify-content:space-between;gap:8px;margin-bottom:8px}
.fgmon-head-main{min-width:0}
.fgmon-title{font-size:14px;font-weight:600;line-height:1.2;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fgmon-sub{font-size:11px;color:var(--fg-muted);line-height:1.3}
.fgmon-badge{display:inline-flex;align-items:center;gap:4px;flex:none;font-size:10px;font-weight:600;padding:3px 7px;border-radius:5px;background:var(--fg-soft);color:var(--fg-muted);white-space:nowrap}
.fgmon-badge:before{content:"";width:5px;height:5px;border-radius:50%;background:currentColor;display:block}
.fgmon-badge.is-ok{background:#edf8ef;color:#2e7d32}
.fgmon-badge.is-warn{background:#fff8e6;color:#9a6b00}
.fgmon-badge.is-bad{background:#fdf1f1;color:#b23b3b}
.fgmon-badge.is-info{background:#eaf6fd;color:#0b66c3}
.fgmon-badge.is-muted{background:var(--fg-soft);color:var(--fg-muted)}
.fgmon-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(88px,1fr));gap:6px;margin-bottom:9px}
.fgmon-kpi{border:1px solid var(--fg-border);border-radius:7px;background:#fff;padding:7px 8px;min-width:0}
.fgmon-kpi-label{font-size:9.5px;text-transform:uppercase;letter-spacing:.02em;color:var(--fg-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fgmon-kpi-value{font-size:18px;font-weight:600;line-height:1.2;margin-top:1px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fgmon-kpi-hint{font-size:9.5px;color:var(--fg-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fgmon-val.is-ok{color:#2e7d32}
.fgmon-val.is-warn{color:#9a6b00}
.fgmon-val.is-bad{color:#b23b3b}
.fgmon-val.is-info{color:#0b66c3}
.fgmon-val.is-muted{color:var(--fg-muted)}
.fgmon-bar{display:flex;height:8px;border-radius:4px;overflow:hidden;background:#edf0f3;margin:6px 0}
.fgmon-seg{display:block;height:100%;min-width:1px}
.fgmon-seg.is-ok{background:var(--fg-ok)}
.fgmon-seg.is-warn{background:var(--fg-warn)}
.fgmon-seg.is-bad{background:var(--fg-bad)}
.fgmon-seg.is-info{background:var(--fg-info)}
.fgmon-seg.is-muted{background:var(--fg-muted2)}
.fgmon-legend{display:flex;flex-wrap:wrap;gap:4px 10px;margin:2px 0 8px;font-size:10px;color:var(--fg-muted)}
.fgmon-legend-item{display:inline-flex;align-items:center;gap:4px;white-space:nowrap}
.fgmon-legend-item b{color:var(--fg-text);font-weight:600}
.fgmon-dot{width:6px;height:6px;border-radius:50%;background:var(--fg-muted2);display:inline-block;flex:none}
.fgmon-dot.is-ok{background:var(--fg-ok)}
.fgmon-dot.is-warn{background:var(--fg-warn)}
.fgmon-dot.is-bad{background:var(--fg-bad)}
.fgmon-dot.is-info{background:var(--fg-info)}
.fgmon-dot.is-muted{background:var(--fg-muted2)}
.fgmon-list{display:flex;flex-direction:column;gap:1px;margin-bottom:4px}
.fgmon-row{display:flex;align-items:flex-start;justify-content:space-between;gap:8px;padding:6px 0;border-bottom:1px solid #f0f2f4}
.fgmon-row:last-child{border-bottom:0}
.fgmon-row-main{min-width:0;flex:1}
.fgmon-row-title{display:block;font-size:11.5px;font-weight:500;line-height:1.3;color:var(--fg-text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
a.fgmon-row-title:hover{color:#0b66c3}
.fgmon-row-meta{font-size:10px;color:var(--fg-muted);line-height:1.3;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fgmon-row-value{flex:none;font-size:11px;font-weight:600;line-height:1.3;white-space:nowrap}
.fgmon-row-value.is-ok{color:#2e7d32}
.fgmon-row-value.is-warn{color:#9a6b00}
.fgmon-row-value.is-bad{color:#b23b3b}
.fgmon-row-value.is-info{color:#0b66c3}
.fgmon-row-value.is-muted{color:var(--fg-muted)}
.fgmon-mini-bar{height:3px;border-radius:2px;background:#edf0f3;overflow:hidden;margin-top:4px}
.fgmon-mini-bar span{display:block;height:100%;border-radius:2px;background:var(--fg-info)}
.fgmon-mini-bar span.is-ok{background:var(--fg-ok)}
.fgmon-mini-bar span.is-warn{background:var(--fg-warn)}
.fgmon-mini-bar span.is-bad{background:var(--fg-bad)}
.fgmon-note{font-size:10px;color:var(--fg-muted);line-height:1.35;margin-top:6px}
.fgmon-foot{display:flex;align-items:center;justify-content:space-between;gap:8px;border-top:1px solid var(--fg-border);margin-top:8px;padding-top:6px;font-size:9.5px;color:var(--fg-muted)}
.fgmon-foot a{font-size:9.5px}
.fgmon-empty{padding:14px 10px;border:1px dashed var(--fg-border);border-radius:7px;text-align:center;color:var(--fg-muted);font-size:11px}
.fgmon-empty b{display:block;color:var(--fg-text);font-size:12px;margin-bottom:2px}
.fgmon-alert{display:flex;align-items:center;gap:7px;padding:7px 9px;border-radius:6px;background:var(--fg-soft);font-size:11px;line-height:1.3;margin-bottom:6px}
.fgmon-alert.is-bad{background:#fdf1f1;color:#8f2f2f}
.fgmon-alert.is-warn{background:#fff8e6;color:#7a5500}
.fgmon-alert.is-ok{background:#edf8ef;color:#236b2a}
.fgmon-alert b{font-weight:600}
.fgmon-split{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.fgmon-split .fgmon-kpi{min-width:0}
.fgmon-link{display:inline-flex;align-items:center;gap:4px;font-size:10px;font-weight:600;color:#0b66c3;white-space:nowrap}
.fgmon-svc{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:4px 0;border-bottom:1px solid #f0f2f4;font-size:11px}
.fgmon-svc:last-child{border-bottom:0}
.fgmon-svc-name{display:flex;align-items:center;gap:6px;min-width:0}
.fgmon-svc-name span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fgmon-svc-meta{color:var(--fg-muted);font-size:10px;white-space:nowrap}
.fgmon-svc-state{font-size:10px;font-weight:600;white-space:nowrap}
.fgmon-svc-state.is-ok{color:#2e7d32}
.fgmon-svc-state.is-bad{color:#b23b3b}
@media (max-width:520px){.fgmon-split{grid-template-columns:1fr}}
</style>
CSS;
}

function fgmon_head(string $subtitle, string $badgeText = '', string $badgeTone = 'muted', string $title = ''): string
{
	$html = '<div class="fgmon-head"><div class="fgmon-head-main">';
	if ($title !== '')
	{
		$html .= '<div class="fgmon-title">' . fgmon_e($title) . '</div>';
	}
	if ($subtitle !== '')
	{
		$html .= '<div class="fgmon-sub">' . fgmon_e($subtitle) . '</div>';
	}
	$html .= '</div>';
	if ($badgeText !== '')
	{
		$html .= '<span class="fgmon-badge is-' . fgmon_e($badgeTone) . '">' . fgmon_e($badgeText) . '</span>';
	}
	$html .= '</div>';

	return $html;
}

function fgmon_kpis(array $items): string
{
	$html = '<div class="fgmon-kpis">';
	foreach ($items as $item)
	{
		$tone = (string)($item['tone'] ?? 'muted');
		$html .= '<div class="fgmon-kpi">'
			. '<div class="fgmon-kpi-label">' . fgmon_e($item['label'] ?? '') . '</div>'
			. '<div class="fgmon-kpi-value fgmon-val is-' . fgmon_e($tone) . '">' . fgmon_e($item['value'] ?? '—') . '</div>'
			. '<div class="fgmon-kpi-hint">' . fgmon_e($item['hint'] ?? '') . '</div>'
			. '</div>';
	}
	$html .= '</div>';

	return $html;
}

function fgmon_bar(array $segments): string
{
	$total = 0;
	foreach ($segments as $segment)
	{
		$total += max(0, (float)($segment['value'] ?? 0));
	}

	$html = '<div class="fgmon-bar" role="img" aria-label="Статус">';
	if ($total <= 0)
	{
		$html .= '<span class="fgmon-seg is-muted" style="width:100%"></span>';
	}
	else
	{
		foreach ($segments as $segment)
		{
			$value = max(0, (float)($segment['value'] ?? 0));
			if ($value <= 0)
			{
				continue;
			}
			$width = round($value / $total * 100, 2);
			$title = (string)($segment['label'] ?? '') . ': ' . fgmon_num($value);
			$html .= '<span class="fgmon-seg is-' . fgmon_e($segment['tone'] ?? 'muted') . '" style="width:' . $width . '%" title="' . fgmon_e($title) . '"></span>';
		}
	}
	$html .= '</div>';

	return $html;
}

function fgmon_legend(array $segments): string
{
	$html = '<div class="fgmon-legend">';
	foreach ($segments as $segment)
	{
		$html .= '<span class="fgmon-legend-item"><i class="fgmon-dot is-' . fgmon_e($segment['tone'] ?? 'muted') . '"></i>'
			. fgmon_e($segment['label'] ?? '') . ' <b>' . fgmon_e($segment['display'] ?? fgmon_num((float)($segment['value'] ?? 0))) . '</b></span>';
	}
	$html .= '</div>';

	return $html;
}

function fgmon_list(array $rows): string
{
	if ($rows === [])
	{
		return fgmon_empty('Нет данных', 'Записей для отображения нет.');
	}

	$html = '<div class="fgmon-list">';
	foreach ($rows as $row)
	{
		$tone = (string)($row['tone'] ?? 'muted');
		$url = (string)($row['url'] ?? '');
		$title = (string)($row['title'] ?? '');
		$meta = (string)($row['meta'] ?? '');
		$value = (string)($row['value'] ?? '');

		$html .= '<div class="fgmon-row"><div class="fgmon-row-main">';
		if ($url !== '')
		{
			$html .= '<a class="fgmon-row-title" href="' . fgmon_e($url) . '">' . fgmon_e($title) . '</a>';
		}
		else
		{
			$html .= '<div class="fgmon-row-title">' . fgmon_e($title) . '</div>';
		}
		if ($meta !== '')
		{
			$html .= '<div class="fgmon-row-meta">' . fgmon_e($meta) . '</div>';
		}
		if (isset($row['progress']))
		{
			$progress = max(0, min(100, (float)$row['progress']));
			$html .= '<div class="fgmon-mini-bar"><span class="is-' . fgmon_e($tone) . '" style="width:' . round($progress, 1) . '%"></span></div>';
		}
		$html .= '</div>';
		if ($value !== '')
		{
			$html .= '<div class="fgmon-row-value is-' . fgmon_e($tone) . '">' . fgmon_e($value) . '</div>';
		}
		$html .= '</div>';
	}
	$html .= '</div>';

	return $html;
}

function fgmon_empty(string $title, string $text = ''): string
{
	return '<div class="fgmon-empty"><b>' . fgmon_e($title) . '</b>' . fgmon_e($text) . '</div>';
}

function fgmon_note(string $text): string
{
	return '<div class="fgmon-note">' . fgmon_e($text) . '</div>';
}

function fgmon_footer(array $data, string $link = '', string $linkText = ''): string
{
	$ts = (int)($data['ts'] ?? time());
	$html = '<div class="fgmon-foot"><span>обновлено ' . date('H:i', $ts) . '</span>';
	if ($link !== '' && $linkText !== '')
	{
		$html .= '<a class="fgmon-link" href="' . fgmon_e($link) . '">' . fgmon_e($linkText) . '</a>';
	}
	$html .= '</div>';

	return $html;
}

function fgmon_svc_list(array $items): string
{
	$html = '<div class="fgmon">';
	foreach ($items as $item)
	{
		$up = !empty($item['up']);
		$state = $up ? 'работает' : 'недоступен';
		$meta = (string)($item['host'] ?? '') . ':' . (int)($item['port'] ?? 0);
		if ($up)
		{
			$meta .= ' · ' . (int)($item['ms'] ?? 0) . ' мс';
		}
		elseif (!empty($item['error']))
		{
			$meta .= ' · ' . $item['error'];
		}
		$html .= '<div class="fgmon-svc">'
			. '<div class="fgmon-svc-name"><i class="fgmon-dot is-' . ($up ? 'ok' : 'bad') . '"></i><span>' . fgmon_e($item['label'] ?? '') . '</span></div>'
			. '<div class="fgmon-svc-meta">' . fgmon_e($meta) . '</div>'
			. '<div class="fgmon-svc-state is-' . ($up ? 'ok' : 'bad') . '">' . fgmon_e($state) . '</div>'
			. '</div>';
	}
	$html .= '</div>';

	return $html;
}

/* ------------------------------------------------------------------------- */
/* Рендер: обзор и серверы                                                   */
/* ------------------------------------------------------------------------- */

function fgmon_render_health(): string
{
	$data = fgmon_health();
	$overall = $data['overall'];
	$badge = $overall === 'bad'
		? ('критично: ' . $data['bad'])
		: ($overall === 'warn' ? ('внимание: ' . $data['warn']) : 'стабильно');

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Сводка по ключевым направлениям портала', $badge, $overall);

	$segments = [];
	foreach ($data['items'] as $item)
	{
		$segments[] = ['label' => $item['label'], 'value' => 1, 'tone' => $item['tone'], 'display' => fgmon_tone_label($item['tone'])];
	}
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$kpis = [
		['label' => 'Серверы', 'value' => $data['server']['load1_pct'] . '%', 'hint' => 'CPU, память, диск', 'tone' => $data['items'][0]['tone']],
		['label' => 'БП', 'value' => (string)$data['bp']['suspended'], 'hint' => $data['bp']['stale24h'] . ' > 24 ч', 'tone' => $data['items'][1]['tone']],
		['label' => 'Задачи', 'value' => (string)$data['tasks']['overdue'], 'hint' => 'просрочено', 'tone' => $data['items'][2]['tone']],
		['label' => 'CRM', 'value' => (string)$data['crm']['overdue_acts'], 'hint' => 'просроченных дел', 'tone' => $data['items'][3]['tone']],
	];
	$html .= fgmon_kpis($kpis);

	$links = [
		'servers' => '',
		'bp' => '/bitrix/admin/bizproc_bizproc_workflow_admin.php?lang=ru',
		'tasks' => '/company/personal/user/0/tasks/',
		'crm' => '/crm/activity/',
		'agents' => '/bitrix/admin/agent_list.php?lang=ru',
		'security' => '/bitrix/admin/security_panel.php?lang=ru',
		'updates' => '/bitrix/admin/update_system.php?lang=ru',
		'portals' => '',
	];

	$issues = [];
	foreach ($data['items'] as $item)
	{
		if ($item['tone'] === 'bad' || $item['tone'] === 'warn')
		{
			$issues[] = [
				'title' => $item['label'],
				'meta' => $item['detail'],
				'value' => $item['value'],
				'tone' => $item['tone'],
				'url' => $links[$item['key']] ?? '',
			];
		}
	}

	if ($issues === [])
	{
		$html .= '<div class="fgmon-alert is-ok"><b>Всё в норме.</b> Критических отклонений не найдено.</div>';
	}
	else
	{
		$html .= fgmon_list(array_slice($issues, 0, 4));
	}

	$html .= fgmon_footer($data, '/bitrix/admin/', 'Открыть админку');

	return $html . '</div>';
}

function fgmon_render_alerts(): string
{
	$data = fgmon_alerts();
	$items = $data['items'];
	$bad = 0;
	foreach ($items as $item)
	{
		if ($item['tone'] === 'bad')
		{
			$bad++;
		}
	}
	$tone = $bad > 0 ? 'bad' : ($items !== [] ? 'warn' : 'ok');
	$badge = $items === [] ? 'чисто' : (count($items) . ' сигналов');

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Что требует внимания прямо сейчас', $badge, $tone);

	if ($items === [])
	{
		$html .= fgmon_empty('Критических событий нет', 'Все ключевые показатели в норме.');
	}
	else
	{
		$rows = [];
		foreach (array_slice($items, 0, 8) as $item)
		{
			$rows[] = [
				'title' => $item['title'],
				'meta' => $item['meta'],
				'value' => $item['value'],
				'tone' => $item['tone'],
				'url' => $item['url'],
			];
		}
		$html .= fgmon_list($rows);
	}

	$html .= fgmon_footer($data);

	return $html . '</div>';
}

function fgmon_render_servers(): string
{
	$health = fgmon_health();
	$server = $health['server'];
	$services = $health['services'];
	$config = fgmon_config_services();
	$total = count($services['items']);
	$tone = $services['down'] > 0 ? 'bad' : 'ok';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Порты, БД, кеш и обнаруженные конфиги', $services['up'] . ' / ' . $total . ' онлайн', $tone);

	$segments = [
		['label' => 'Онлайн', 'value' => $services['up'], 'tone' => 'ok'],
		['label' => 'Недоступно', 'value' => $services['down'], 'tone' => 'bad'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$byKey = [];
	foreach ($services['items'] as $item)
	{
		$byKey[$item['key']] = $item;
	}

	$html .= fgmon_kpis([
		['label' => 'Веб', 'value' => (!empty($byKey['https']['up']) || !empty($byKey['http']['up'])) ? 'UP' : 'DOWN', 'hint' => '80 / 443', 'tone' => (!empty($byKey['https']['up']) || !empty($byKey['http']['up'])) ? 'ok' : 'bad'],
		['label' => 'MySQL', 'value' => !empty($byKey['mysql']['up']) ? 'UP' : 'DOWN', 'hint' => '3306', 'tone' => !empty($byKey['mysql']['up']) ? 'ok' : 'bad'],
		['label' => 'Redis', 'value' => !empty($byKey['redis']['up']) ? 'UP' : 'DOWN', 'hint' => '6379', 'tone' => !empty($byKey['redis']['up']) ? 'ok' : 'bad'],
		['label' => 'Push', 'value' => !empty($byKey['push']['up']) ? 'UP' : 'DOWN', 'hint' => '8895', 'tone' => !empty($byKey['push']['up']) ? 'ok' : 'bad'],
	]);

	$html .= fgmon_svc_list($services['items']);

	$html .= '<div class="fgmon-note" style="margin-top:7px"><b>Из конфигов:</b></div>';
	$rows = [];
	foreach ($config['items'] as $item)
	{
		$rows[] = ['title' => $item['label'], 'meta' => $item['meta'], 'value' => $item['host'], 'tone' => 'info'];
	}
	$html .= fgmon_list($rows);
	$html .= fgmon_note('Проверка TCP-портов с этого сервера, кэш 60 секунд. Сервер: ' . $server['host'] . ' / ' . $server['ip']);

	$html .= fgmon_footer($data = $services);

	return $html . '</div>';
}

function fgmon_render_bp_live(): string
{
	$bp = fgmon_bp();
	$tone = $bp['stale7d'] > 0 ? 'bad' : ($bp['stale24h'] > 0 ? 'warn' : 'ok');

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Запущенные и зависшие бизнес-процессы', $bp['suspended'] . ' в работе', $tone);

	$segments = [
		['label' => 'Свежие', 'value' => $bp['fresh'], 'tone' => 'ok'],
		['label' => '1–24 ч', 'value' => $bp['stale1h_only'], 'tone' => 'info'],
		['label' => '1–7 дн', 'value' => $bp['stale24h_only'], 'tone' => 'warn'],
		['label' => '> 7 дн', 'value' => $bp['stale7d'], 'tone' => 'bad'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'В работе', 'value' => (string)$bp['suspended'], 'hint' => 'suspended', 'tone' => 'info'],
		['label' => '> 24 ч', 'value' => (string)$bp['stale24h'], 'hint' => 'без движения', 'tone' => $bp['stale24h'] > 0 ? 'warn' : 'ok'],
		['label' => 'Задачи БП', 'value' => (string)$bp['active_tasks'], 'hint' => 'активные', 'tone' => 'info'],
		['label' => 'Просрочены', 'value' => (string)$bp['overdue_tasks'], 'hint' => 'задачи БП', 'tone' => $bp['overdue_tasks'] > 0 ? 'warn' : 'ok'],
	]);

	$rows = [];
	foreach (array_slice($bp['oldest'], 0, 3) as $item)
	{
		$ago = fgmon_ago(fgmon_mysql_ts((string)$item['MODIFIED']));
		$rows[] = [
			'title' => (string)($item['TEMPLATE_NAME'] ?: ('Шаблон #' . (int)$item['WORKFLOW_TEMPLATE_ID'])),
			'meta' => (string)$item['MODULE_ID'] . ' · ' . fgmon_short((string)$item['ENTITY'], 34) . ' · ' . $ago,
			'value' => 'завис',
			'tone' => $bp['stale7d'] > 0 ? 'bad' : 'warn',
			'url' => '/bitrix/admin/bizproc_bizproc_workflow_admin.php?lang=ru',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Зависших процессов нет', 'Все запущенные БП двигаются.');
	$html .= fgmon_footer($bp, '/bitrix/admin/bizproc_bizproc_workflow_admin.php?lang=ru', 'Все БП');

	return $html . '</div>';
}

function fgmon_render_srv_load(): string
{
	$server = fgmon_server();
	$tone = fgmon_tone_for_pct($server['load1_pct'], 70, 100);

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head($server['cpu'] . ' ядер · ' . $server['os'], (int)$server['load1_pct'] . '% нагрузки', $tone);

	$html .= fgmon_kpis([
		['label' => 'Load 1m', 'value' => fgmon_num($server['load'][0], 2), 'hint' => '1 минута', 'tone' => $tone],
		['label' => 'Load 5m', 'value' => fgmon_num($server['load'][1], 2), 'hint' => '5 минут', 'tone' => fgmon_tone_for_pct(fgmon_pct($server['load'][1], $server['cpu']), 70, 100)],
		['label' => 'Load 15m', 'value' => fgmon_num($server['load'][2], 2), 'hint' => '15 минут', 'tone' => fgmon_tone_for_pct(fgmon_pct($server['load'][2], $server['cpu']), 70, 100)],
		['label' => 'Uptime', 'value' => fgmon_uptime_text($server['uptime']), 'hint' => 'без перезагрузки', 'tone' => 'info'],
	]);

	$segments = [
		['label' => 'Нагрузка', 'value' => min(100, $server['load1_pct']), 'tone' => $tone],
		['label' => 'Запас', 'value' => max(0, 100 - $server['load1_pct']), 'tone' => 'ok'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);
	$html .= fgmon_note('Сервер: ' . $server['host'] . ' / ' . $server['ip'] . ' · ' . $server['software'] . ' · PHP ' . $server['php']);
	$html .= fgmon_footer($server);

	return $html . '</div>';
}

function fgmon_render_srv_memory(): string
{
	$server = fgmon_server();
	$memory = $server['mem'];
	$tone = fgmon_tone_for_pct($memory['pct'], 80, 90);

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Оперативная память и swap', (int)$memory['pct'] . '% RAM', $tone);

	$html .= fgmon_kpis([
		['label' => 'Всего', 'value' => fgmon_bytes($memory['total']), 'hint' => 'RAM', 'tone' => 'info'],
		['label' => 'Занято', 'value' => fgmon_bytes($memory['used']), 'hint' => (int)$memory['pct'] . '%', 'tone' => $tone],
		['label' => 'Свободно', 'value' => fgmon_bytes($memory['available']), 'hint' => 'доступно', 'tone' => 'ok'],
		['label' => 'Swap', 'value' => $memory['swap_total'] > 0 ? fgmon_bytes($memory['swap_used']) : '—', 'hint' => $memory['swap_total'] > 0 ? ((int)$memory['swap_pct'] . '%') : 'не используется', 'tone' => fgmon_tone_for_pct($memory['swap_pct'], 50, 80)],
	]);

	$ramSegments = [
		['label' => 'Занято', 'value' => $memory['pct'], 'tone' => $tone],
		['label' => 'Свободно', 'value' => max(0, 100 - $memory['pct']), 'tone' => 'ok'],
	];
	$html .= fgmon_bar($ramSegments);
	$html .= fgmon_legend($ramSegments);

	if ($memory['swap_total'] > 0)
	{
		$swapSegments = [
			['label' => 'Swap занят', 'value' => $memory['swap_pct'], 'tone' => fgmon_tone_for_pct($memory['swap_pct'], 50, 80)],
			['label' => 'Свободно', 'value' => max(0, 100 - $memory['swap_pct']), 'tone' => 'ok'],
		];
		$html .= '<div class="fgmon-note">Swap</div>';
		$html .= fgmon_bar($swapSegments);
		$html .= fgmon_legend($swapSegments);
	}

	$html .= fgmon_footer($server);

	return $html . '</div>';
}

function fgmon_render_srv_disk(): string
{
	$server = fgmon_server();
	$tone = fgmon_tone_for_pct($server['disk_pct'], 80, 90);

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('/home/bitrix/www · файловая система', (int)$server['disk_pct'] . '% занято', $tone);

	$html .= fgmon_kpis([
		['label' => 'Всего', 'value' => fgmon_bytes($server['disk_total']), 'hint' => 'объём', 'tone' => 'info'],
		['label' => 'Занято', 'value' => fgmon_bytes($server['disk_used']), 'hint' => (int)$server['disk_pct'] . '%', 'tone' => $tone],
		['label' => 'Свободно', 'value' => fgmon_bytes($server['disk_free']), 'hint' => 'доступно', 'tone' => $tone === 'bad' ? 'bad' : 'ok'],
	]);

	$segments = [
		['label' => 'Занято', 'value' => $server['disk_pct'], 'tone' => $tone],
		['label' => 'Свободно', 'value' => max(0, 100 - $server['disk_pct']), 'tone' => 'ok'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);
	$html .= fgmon_note('Порог внимания — 80%, критический — 90%. Освобождайте место в upload, backup и логах.');
	$html .= fgmon_footer($server);

	return $html . '</div>';
}

function fgmon_render_srv_services(): string
{
	$services = fgmon_services();
	$config = fgmon_config_services();
	$total = count($services['items']);
	$tone = $services['down'] > 0 ? 'bad' : 'ok';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Проверка TCP-портов и конфигов', $services['up'] . ' / ' . $total . ' онлайн', $tone);

	$segments = [
		['label' => 'Онлайн', 'value' => $services['up'], 'tone' => 'ok'],
		['label' => 'Недоступно', 'value' => $services['down'], 'tone' => 'bad'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);
	$html .= fgmon_svc_list($services['items']);

	$rows = [];
	foreach ($config['items'] as $item)
	{
		$rows[] = ['title' => $item['label'], 'meta' => $item['meta'], 'value' => $item['host'], 'tone' => 'info'];
	}
	$html .= '<div class="fgmon-note" style="margin-top:7px"><b>Обнаружено в конфигурации:</b></div>' . fgmon_list($rows);
	$html .= fgmon_footer($services);

	return $html . '</div>';
}

function fgmon_render_srv_db(): string
{
	$db = fgmon_db();
	$connTone = fgmon_tone_for_pct($db['connection_pct'], 70, 90);
	$slowTone = $db['slow'] > 0 ? 'warn' : 'ok';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('MySQL ' . $db['version'] . ' · ' . fgmon_uptime_text($db['uptime']), $db['connections'] . ' соединений', $connTone);

	$html .= fgmon_kpis([
		['label' => 'Размер БД', 'value' => fgmon_bytes($db['size_mb'] * 1024 * 1024), 'hint' => $db['tables'] . ' таблиц', 'tone' => 'info'],
		['label' => 'Соединения', 'value' => $db['connections'] . ' / ' . $db['max_connections'], 'hint' => (int)$db['connection_pct'] . '% лимита', 'tone' => $connTone],
		['label' => 'Запросов/с', 'value' => fgmon_num($db['qps'], 2), 'hint' => 'в среднем', 'tone' => 'info'],
		['label' => 'Slow', 'value' => (string)$db['slow'], 'hint' => 'медленных', 'tone' => $slowTone],
	]);

	$segments = [
		['label' => 'Соединения', 'value' => $db['connection_pct'], 'tone' => $connTone],
		['label' => 'Запас', 'value' => max(0, 100 - $db['connection_pct']), 'tone' => 'ok'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);
	$html .= fgmon_note('Buffer pool hit rate: ' . ($db['hit_rate'] === null ? '—' : fgmon_num($db['hit_rate'], 2) . '%') . ' · всего запросов: ' . fgmon_num($db['questions']));
	$html .= fgmon_footer($db);

	return $html . '</div>';
}

/* ------------------------------------------------------------------------- */
/* Рендер: БП, задачи, CRM                                                   */
/* ------------------------------------------------------------------------- */

function fgmon_crm_owner($type): string
{
	return [
		1 => 'Лид',
		2 => 'Сделка',
		3 => 'Контакт',
		4 => 'Компания',
		7 => 'Предложение',
		31 => 'Счёт',
	][(int)$type] ?? ('Сущность ' . (int)$type);
}

function fgmon_render_bp_overview(): string
{
	$bp = fgmon_bp();
	$tone = $bp['stale7d'] > 0 ? 'bad' : ($bp['stale24h'] > 0 ? 'warn' : 'ok');

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Сводка по бизнес-процессам и задачам', $bp['suspended'] . ' в работе', $tone);

	$segments = [
		['label' => 'Свежие', 'value' => $bp['fresh'], 'tone' => 'ok'],
		['label' => '1–24 ч', 'value' => $bp['stale1h_only'], 'tone' => 'info'],
		['label' => '1–7 дн', 'value' => $bp['stale24h_only'], 'tone' => 'warn'],
		['label' => '> 7 дн', 'value' => $bp['stale7d'], 'tone' => 'bad'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'В работе', 'value' => (string)$bp['suspended'], 'hint' => 'suspended', 'tone' => 'info'],
		['label' => '> 1 часа', 'value' => (string)$bp['stale1h'], 'hint' => 'без движения', 'tone' => $bp['stale1h'] > 0 ? 'warn' : 'ok'],
		['label' => 'Задачи БП', 'value' => (string)$bp['active_tasks'], 'hint' => 'активные', 'tone' => 'info'],
		['label' => 'Шаблоны', 'value' => (string)$bp['active_templates'], 'hint' => 'активные', 'tone' => 'ok'],
	]);

	$rows = [];
	foreach (array_slice($bp['by_module'], 0, 4) as $item)
	{
		$rows[] = [
			'title' => (string)($item['MODULE_ID'] ?: 'без модуля'),
			'meta' => 'зависшие процессы',
			'value' => (string)(int)$item['CNT'],
			'tone' => 'info',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Нет зависших БП', 'Очередь пуста.');
	$html .= fgmon_footer($bp);

	return $html . '</div>';
}

function fgmon_render_bp_stuck(): string
{
	$bp = fgmon_bp();
	$tone = $bp['stale7d'] > 0 ? 'bad' : ($bp['stale24h'] > 0 ? 'warn' : 'ok');

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Самые старые зависшие процессы', $bp['stale24h'] . ' > 24 ч', $tone);

	$html .= fgmon_kpis([
		['label' => '> 1 часа', 'value' => (string)$bp['stale1h'], 'hint' => 'всего', 'tone' => $bp['stale1h'] > 0 ? 'warn' : 'ok'],
		['label' => '> 24 часов', 'value' => (string)$bp['stale24h'], 'hint' => 'всего', 'tone' => $bp['stale24h'] > 0 ? 'warn' : 'ok'],
		['label' => '> 7 дней', 'value' => (string)$bp['stale7d'], 'hint' => 'всего', 'tone' => $bp['stale7d'] > 0 ? 'bad' : 'ok'],
	]);

	$rows = [];
	foreach ($bp['oldest'] as $item)
	{
		$rows[] = [
			'title' => (string)($item['TEMPLATE_NAME'] ?: ('Шаблон #' . (int)$item['WORKFLOW_TEMPLATE_ID'])),
			'meta' => (string)$item['MODULE_ID'] . ' · ' . fgmon_short((string)$item['ENTITY'], 34) . ' · ' . fgmon_ago(fgmon_mysql_ts((string)$item['MODIFIED'])),
			'value' => '#' . (int)$item['WORKFLOW_TEMPLATE_ID'],
			'tone' => 'warn',
			'url' => '/bitrix/admin/bizproc_bizproc_workflow_admin.php?lang=ru',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Зависших процессов нет', 'Все БП двигаются.');
	$html .= fgmon_note('Suspended-процессы без изменений дольше 24 часов обычно требуют ручного разбора.');
	$html .= fgmon_footer($bp, '/bitrix/admin/bizproc_bizproc_workflow_admin.php?lang=ru', 'Открыть БП');

	return $html . '</div>';
}

function fgmon_render_bp_tasks(): string
{
	$bp = fgmon_bp();
	$tone = $bp['overdue_tasks'] > 0 ? 'warn' : 'ok';
	$active = max(0, $bp['active_tasks']);
	$overdue = min($active, $bp['overdue_tasks']);

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Задачи, назначенные бизнес-процессами', $bp['overdue_tasks'] . ' просрочено', $tone);

	$segments = [
		['label' => 'В срок', 'value' => max(0, $active - $overdue), 'tone' => 'ok'],
		['label' => 'Просрочены', 'value' => $overdue, 'tone' => 'warn'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'Активные', 'value' => (string)$active, 'hint' => 'задачи БП', 'tone' => 'info'],
		['label' => 'Просрочены', 'value' => (string)$bp['overdue_tasks'], 'hint' => 'срок вышел', 'tone' => $bp['overdue_tasks'] > 0 ? 'warn' : 'ok'],
		['label' => 'Доля', 'value' => $active > 0 ? (int)round($overdue / $active * 100) . '%' : '0%', 'hint' => 'от активных', 'tone' => $tone],
	]);

	$rows = [];
	foreach ($bp['overdue_list'] as $item)
	{
		$rows[] = [
			'title' => (string)$item['NAME'],
			'meta' => 'Срок: ' . fgmon_dt((string)$item['OVERDUE_DATE']) . ' · ' . fgmon_ago(fgmon_mysql_ts((string)$item['OVERDUE_DATE'])),
			'value' => '#' . (int)$item['ID'],
			'tone' => 'warn',
			'url' => '/bitrix/admin/bizproc_task_list.php?lang=ru',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Просроченных задач нет', 'Все задачи БП в срок.');
	$html .= fgmon_footer($bp, '/bitrix/admin/bizproc_task_list.php?lang=ru', 'Все задачи БП');

	return $html . '</div>';
}

function fgmon_render_portal_agents(): string
{
	$agents = fgmon_agents();
	$tone = ($agents['retry'] > 0 || $agents['overdue'] > 0) ? 'warn' : 'ok';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Агенты: запуск, ошибки и зависания', $agents['overdue'] . ' просрочено', $tone);

	$segments = [
		['label' => 'В срок', 'value' => $agents['ok'], 'tone' => 'ok'],
		['label' => 'Просрочены', 'value' => $agents['overdue'], 'tone' => 'warn'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'Активные', 'value' => (string)$agents['active'], 'hint' => 'агентов', 'tone' => 'info'],
		['label' => 'Просрочены', 'value' => (string)$agents['overdue'], 'hint' => 'next_exec', 'tone' => $agents['overdue'] > 0 ? 'warn' : 'ok'],
		['label' => 'Выполняются', 'value' => (string)$agents['running'], 'hint' => 'running', 'tone' => $agents['running'] > 0 ? 'info' : 'ok'],
		['label' => 'С ошибками', 'value' => (string)$agents['retry'], 'hint' => 'retry', 'tone' => $agents['retry'] > 0 ? 'warn' : 'ok'],
	]);

	$rows = [];
	foreach ($agents['list'] as $item)
	{
		$rows[] = [
			'title' => fgmon_short((string)$item['NAME'], 58),
			'meta' => 'Запуск: ' . fgmon_dt((string)$item['NEXT_EXEC']) . ' · retry ' . (int)$item['RETRY_COUNT'],
			'value' => !empty($item['RUNNING']) && $item['RUNNING'] === 'Y' ? 'running' : 'ждёт',
			'tone' => (int)$item['RETRY_COUNT'] > 0 ? 'warn' : 'info',
			'url' => '/bitrix/admin/agent_list.php?lang=ru',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Проблемных агентов нет', 'Все агенты запускаются по расписанию.');
	$html .= fgmon_footer($agents, '/bitrix/admin/agent_list.php?lang=ru', 'Все агенты');

	return $html . '</div>';
}

function fgmon_render_dl_tasks_overdue(): string
{
	$tasks = fgmon_tasks();
	$tone = $tasks['overdue'] >= 500 ? 'bad' : ($tasks['overdue'] > 0 ? 'warn' : 'ok');
	$open = max(0, $tasks['open']);
	$overdue = min($open, $tasks['overdue']);

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Открытые задачи с истёкшим дедлайном', $tasks['overdue'] . ' просрочено', $tone);

	$segments = [
		['label' => 'В срок', 'value' => max(0, $open - $overdue), 'tone' => 'ok'],
		['label' => 'Просрочены', 'value' => $overdue, 'tone' => 'warn'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'Открытых', 'value' => (string)$open, 'hint' => 'всего', 'tone' => 'info'],
		['label' => 'Просрочено', 'value' => (string)$tasks['overdue'], 'hint' => 'дедлайн', 'tone' => $tone],
		['label' => 'Доля', 'value' => $open > 0 ? (int)round($overdue / $open * 100) . '%' : '0%', 'hint' => 'от открытых', 'tone' => $tone],
		['label' => 'Закрыто', 'value' => (string)$tasks['completed_today'], 'hint' => 'сегодня', 'tone' => 'ok'],
	]);

	$rows = [];
	foreach ($tasks['overdue_list'] as $item)
	{
		$rows[] = [
			'title' => fgmon_short((string)$item['TITLE'], 52),
			'meta' => fgmon_name($item) . ' · срок ' . fgmon_dt((string)$item['DEADLINE']) . ' (' . fgmon_ago(fgmon_mysql_ts((string)$item['DEADLINE'])) . ')',
			'value' => '#' . (int)$item['ID'],
			'tone' => 'warn',
			'url' => '/company/personal/user/' . (int)$item['RESPONSIBLE_ID'] . '/tasks/task/view/' . (int)$item['ID'] . '/',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Просроченных задач нет', 'Все открытые задачи в срок.');
	$html .= fgmon_footer($tasks, '/company/personal/user/0/tasks/', 'Все задачи');

	return $html . '</div>';
}

function fgmon_render_dl_tasks_soon(): string
{
	$tasks = fgmon_tasks();
	$soon = $tasks['soon'];
	$today = min($soon, $tasks['today']);
	$three = min($soon, $tasks['three_days']);
	$tone = $soon > 50 ? 'warn' : 'ok';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Задачи с дедлайном в ближайшие 7 дней', $soon . ' на неделю', $tone);

	$segments = [
		['label' => 'Сегодня', 'value' => $today, 'tone' => 'bad'],
		['label' => '1–3 дня', 'value' => max(0, $three - $today), 'tone' => 'warn'],
		['label' => '4–7 дней', 'value' => max(0, $soon - $three), 'tone' => 'info'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'Сегодня', 'value' => (string)$today, 'hint' => 'дедлайн', 'tone' => $today > 0 ? 'bad' : 'ok'],
		['label' => 'До 3 дней', 'value' => (string)$three, 'hint' => 'включительно', 'tone' => 'warn'],
		['label' => 'До 7 дней', 'value' => (string)$soon, 'hint' => 'всего', 'tone' => 'info'],
	]);

	$rows = [];
	foreach ($tasks['soon_list'] as $item)
	{
		$rows[] = [
			'title' => fgmon_short((string)$item['TITLE'], 52),
			'meta' => fgmon_name($item) . ' · ' . fgmon_dt((string)$item['DEADLINE']),
			'value' => fgmon_ago(fgmon_mysql_ts((string)$item['DEADLINE'])) === 'только что' ? 'сейчас' : fgmon_dt((string)$item['DEADLINE'], 'd.m'),
			'tone' => 'info',
			'url' => '/company/personal/user/' . (int)$item['RESPONSIBLE_ID'] . '/tasks/task/view/' . (int)$item['ID'] . '/',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Ближайших дедлайнов нет', 'На неделю задач с дедлайном нет.');
	$html .= fgmon_footer($tasks, '/company/personal/user/0/tasks/', 'Все задачи');

	return $html . '</div>';
}

function fgmon_render_dl_crm_activities(): string
{
	$crm = fgmon_crm();
	$tone = $crm['overdue_acts'] >= 500 ? 'bad' : ($crm['overdue_acts'] > 0 ? 'warn' : 'ok');
	$open = max(0, $crm['open_acts']);
	$overdue = min($open, $crm['overdue_acts']);

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Незакрытые дела CRM с истёкшим сроком', $crm['overdue_acts'] . ' просрочено', $tone);

	$segments = [
		['label' => 'В срок', 'value' => max(0, $open - $overdue), 'tone' => 'ok'],
		['label' => 'Просрочены', 'value' => $overdue, 'tone' => 'warn'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'Открытых', 'value' => (string)$open, 'hint' => 'дел', 'tone' => 'info'],
		['label' => 'Просрочено', 'value' => (string)$crm['overdue_acts'], 'hint' => 'дедлайн', 'tone' => $tone],
		['label' => 'Доля', 'value' => $open > 0 ? (int)round($overdue / $open * 100) . '%' : '0%', 'hint' => 'от открытых', 'tone' => $tone],
		['label' => 'Новые лиды', 'value' => (string)$crm['leads_new'], 'hint' => 'статус NEW', 'tone' => 'info'],
	]);

	$rows = [];
	foreach ($crm['overdue_acts_list'] as $item)
	{
		$rows[] = [
			'title' => fgmon_short((string)$item['SUBJECT'], 52),
			'meta' => fgmon_name($item) . ' · ' . fgmon_crm_owner($item['OWNER_TYPE_ID']) . ' #' . (int)$item['OWNER_ID'] . ' · ' . fgmon_ago(fgmon_mysql_ts((string)$item['DEADLINE'])),
			'value' => '#' . (int)$item['ID'],
			'tone' => 'warn',
			'url' => '/crm/activity/',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Просроченных дел нет', 'Все дела CRM закрыты в срок.');
	$html .= fgmon_footer($crm, '/crm/activity/', 'Все дела CRM');

	return $html . '</div>';
}

function fgmon_render_dl_crm_deals(): string
{
	$crm = fgmon_crm();
	$tone = $crm['deals_flagged'] >= 500 ? 'bad' : ($crm['deals_flagged'] > 0 ? 'warn' : 'ok');

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Просроченные и зависшие сделки', $crm['deals_flagged'] . ' требуют внимания', $tone);

	$segments = [
		['label' => 'В работе', 'value' => $crm['deals_ok'], 'tone' => 'ok'],
		['label' => 'Просрочены', 'value' => $crm['deals_overdue'], 'tone' => 'warn'],
		['label' => 'Без движения', 'value' => $crm['deals_stale'], 'tone' => 'bad'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'Открытых', 'value' => (string)$crm['deals_open'], 'hint' => 'сделок', 'tone' => 'info'],
		['label' => 'Просрочены', 'value' => (string)$crm['deals_overdue'], 'hint' => 'closedate', 'tone' => $crm['deals_overdue'] > 0 ? 'warn' : 'ok'],
		['label' => 'Без движения', 'value' => (string)$crm['deals_stale'], 'hint' => '> 14 дней', 'tone' => $crm['deals_stale'] > 0 ? 'warn' : 'ok'],
	]);

	$rows = [];
	foreach ($crm['deals_list'] as $item)
	{
		$rows[] = [
			'title' => fgmon_short((string)$item['TITLE'], 52),
			'meta' => fgmon_name($item) . ' · closedate ' . fgmon_dt((string)$item['CLOSEDATE'], 'd.m.Y') . ' · движение ' . fgmon_ago(fgmon_mysql_ts((string)$item['MOVED_TIME'])),
			'value' => '#' . (int)$item['ID'],
			'tone' => 'warn',
			'url' => '/crm/deal/details/' . (int)$item['ID'] . '/',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Проблемных сделок нет', 'Все открытые сделки двигаются.');
	$html .= fgmon_note('Флаги пересекаются: сделка может быть одновременно просроченной и без движения.');
	$html .= fgmon_footer($crm, '/crm/deal/', 'Все сделки');

	return $html . '</div>';
}

/* ------------------------------------------------------------------------- */
/* Рендер: пользователи                                                      */
/* ------------------------------------------------------------------------- */

function fgmon_render_usr_online(): string
{
	$users = fgmon_users();
	$total = max(0, $users['total']);
	$online = min($total, $users['online']);
	$today = min($total, $users['today']);
	$week = min($total, $users['week']);
	$tone = $online > 0 ? 'ok' : 'warn';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Кто сейчас на портале и когда заходил', $online . ' онлайн', $tone);

	$segments = [
		['label' => 'Онлайн', 'value' => $online, 'tone' => 'ok'],
		['label' => 'Сегодня', 'value' => max(0, $today - $online), 'tone' => 'info'],
		['label' => 'За 7 дней', 'value' => max(0, $week - $today), 'tone' => 'muted'],
		['label' => 'Давно', 'value' => max(0, $total - $week), 'tone' => 'muted'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'Онлайн', 'value' => (string)$online, 'hint' => '15 минут', 'tone' => 'ok'],
		['label' => 'Сегодня', 'value' => (string)$today, 'hint' => 'заходили', 'tone' => 'info'],
		['label' => 'За неделю', 'value' => (string)$week, 'hint' => 'активных', 'tone' => 'info'],
		['label' => 'Всего', 'value' => (string)$total, 'hint' => 'активных', 'tone' => 'muted'],
	]);

	$rows = [];
	foreach ($users['recent'] as $user)
	{
		$ts = fgmon_mysql_ts((string)$user['LAST_ACTIVITY_DATE']);
		$rows[] = [
			'title' => fgmon_name($user),
			'meta' => (string)$user['LOGIN'] . ' · ' . ($ts ? 'был ' . fgmon_ago($ts) : 'активность неизвестна'),
			'value' => $ts ? fgmon_ago($ts) : '—',
			'tone' => 'ok',
			'url' => '/company/personal/user/' . (int)$user['ID'] . '/',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Нет данных об активности', 'LAST_ACTIVITY_DATE пуст.');
	$html .= fgmon_footer($users, '/company/employees.php', 'Сотрудники');

	return $html . '</div>';
}

function fgmon_render_usr_inactive(): string
{
	$users = fgmon_users();
	$total = max(0, $users['total']);
	$inactive30 = min($total, $users['inactive30']);
	$inactive90 = min($total, $users['inactive90']);
	$never = min($total, $users['never']);
	$tone = $inactive30 > 0 ? 'warn' : 'ok';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Активные учётки без активности', $inactive30 . ' не заходили 30 дней', $tone);

	$segments = [
		['label' => '< 30 дней', 'value' => max(0, $total - $inactive30), 'tone' => 'ok'],
		['label' => '30–90 дней', 'value' => max(0, $inactive30 - $inactive90), 'tone' => 'warn'],
		['label' => '> 90 дней', 'value' => max(0, $inactive90 - $never), 'tone' => 'bad'],
		['label' => 'Никогда', 'value' => $never, 'tone' => 'muted'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => '30+ дней', 'value' => (string)$inactive30, 'hint' => 'без входа', 'tone' => 'warn'],
		['label' => '90+ дней', 'value' => (string)$inactive90, 'hint' => 'без входа', 'tone' => 'bad'],
		['label' => 'Никогда', 'value' => (string)$never, 'hint' => 'не заходили', 'tone' => 'muted'],
	]);

	$rows = [];
	foreach ($users['oldest'] as $user)
	{
		$ts = fgmon_mysql_ts((string)$user['LAST_ACTIVITY_DATE']);
		$rows[] = [
			'title' => fgmon_name($user),
			'meta' => (string)$user['LOGIN'] . ' · ' . ($ts ? 'последняя активность ' . fgmon_dt((string)$user['LAST_ACTIVITY_DATE'], 'd.m.Y') : 'активности не было'),
			'value' => $ts ? fgmon_ago($ts) : 'никогда',
			'tone' => $ts && (time() - $ts) > 86400 * 90 ? 'bad' : 'warn',
			'url' => '/company/personal/user/' . (int)$user['ID'] . '/',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Неактивных нет', 'Все активные сотрудники заходили за последние 30 дней.');
	$html .= fgmon_note('Считаются только активные пользователи без внешней авторизации.');
	$html .= fgmon_footer($users, '/company/employees.php', 'Сотрудники');

	return $html . '</div>';
}

function fgmon_render_usr_new(): string
{
	$users = fgmon_users();
	$total = max(0, $users['total']);
	$new7 = min($total, $users['new7']);
	$new30 = min($total, $users['new30']);
	$tone = $new7 > 0 ? 'ok' : 'muted';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Новые сотрудники на портале', '+' . $new7 . ' за 7 дней', $tone);

	$segments = [
		['label' => '7 дней', 'value' => $new7, 'tone' => 'ok'],
		['label' => '8–30 дней', 'value' => max(0, $new30 - $new7), 'tone' => 'info'],
		['label' => 'Ранее', 'value' => max(0, $total - $new30), 'tone' => 'muted'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'За 7 дней', 'value' => (string)$new7, 'hint' => 'новых', 'tone' => 'ok'],
		['label' => 'За 30 дней', 'value' => (string)$new30, 'hint' => 'новых', 'tone' => 'info'],
		['label' => 'Всего', 'value' => (string)$total, 'hint' => 'активных', 'tone' => 'muted'],
	]);

	$rows = [];
	foreach ($users['newest'] as $user)
	{
		$rows[] = [
			'title' => fgmon_name($user),
			'meta' => (string)$user['LOGIN'] . ' · зарегистрирован ' . fgmon_dt((string)$user['DATE_REGISTER'], 'd.m.Y'),
			'value' => fgmon_ago(fgmon_mysql_ts((string)$user['DATE_REGISTER'])),
			'tone' => 'info',
			'url' => '/company/personal/user/' . (int)$user['ID'] . '/',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Новых сотрудников нет', 'За последние 30 дней регистраций не было.');
	$html .= fgmon_footer($users, '/company/employees.php', 'Сотрудники');

	return $html . '</div>';
}

function fgmon_render_usr_rating(): string
{
	$rating = fgmon_user_rating();
	$rows = $rating['rows'];
	$tone = $rating['users_with_issues'] > 0 ? 'warn' : 'ok';
	$max = 1;
	foreach ($rows as $row)
	{
		$max = max($max, (int)$row['total']);
	}

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Просроченные задачи и дела CRM по ответственным', $rating['users_with_issues'] . ' сотрудников', $tone);

	$html .= fgmon_kpis([
		['label' => 'Задачи', 'value' => (string)$rating['total_overdue_tasks'], 'hint' => 'просрочено', 'tone' => $rating['total_overdue_tasks'] > 0 ? 'warn' : 'ok'],
		['label' => 'Дела CRM', 'value' => (string)$rating['total_overdue_acts'], 'hint' => 'просрочено', 'tone' => $rating['total_overdue_acts'] > 0 ? 'warn' : 'ok'],
		['label' => 'Люди', 'value' => (string)$rating['users_with_issues'], 'hint' => 'с просрочками', 'tone' => $tone],
	]);

	$list = [];
	foreach ($rows as $row)
	{
		$list[] = [
			'title' => fgmon_name($row),
			'meta' => 'задачи: ' . (int)$row['tasks'] . ' · CRM: ' . (int)$row['acts'] . ' · ' . $row['login'],
			'value' => (string)$row['total'],
			'tone' => (int)$row['total'] >= 50 ? 'bad' : 'warn',
			'progress' => (int)$row['total'] / $max * 100,
			'url' => '/company/personal/user/' . (int)$row['user_id'] . '/',
		];
	}
	$html .= $list !== [] ? fgmon_list($list) : fgmon_empty('Просрочек нет', 'Ни у кого нет просроченных задач и дел CRM.');
	$html .= fgmon_note('Антирейтинг по абсолютному числу просрочек. Не учитывает сложность и объём задач.');
	$html .= fgmon_footer($rating);

	return $html . '</div>';
}

/* ------------------------------------------------------------------------- */
/* Рендер: безопасность                                                      */
/* ------------------------------------------------------------------------- */

function fgmon_audit_label(string $type): string
{
	return [
		'USER_AUTHORIZE' => 'Авторизация',
		'USER_LOGIN' => 'Вход',
		'USER_LOGOUT' => 'Выход',
		'USER_EDIT' => 'Изменение пользователя',
		'USER_GROUP_CHANGED' => 'Изменение групп',
		'USER_DELETE' => 'Удаление пользователя',
		'USER_REGISTER' => 'Регистрация',
		'REST_WEBHOOK_CREATE' => 'Создание вебхука',
		'IBLOCK_ELEMENT_ADD' => 'Добавление элемента',
	][$type] ?? $type;
}

function fgmon_render_sec_admins(): string
{
	$security = fgmon_security();
	$users = fgmon_users();
	$tone = $security['login_attempts'] > 0 ? 'warn' : 'ok';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Администраторы и доступы', $security['admin_count'] . ' админов', $tone);

	$html .= fgmon_kpis([
		['label' => 'Админы', 'value' => (string)$security['admin_count'], 'hint' => 'активные', 'tone' => 'info'],
		['label' => 'Всего', 'value' => (string)$users['total'], 'hint' => 'активных', 'tone' => 'muted'],
		['label' => 'Заблокированы', 'value' => (string)$security['blocked'], 'hint' => 'учёток', 'tone' => $security['blocked'] > 0 ? 'warn' : 'ok'],
		['label' => 'Попытки входа', 'value' => (string)$security['login_attempts'], 'hint' => 'с ошибками', 'tone' => $security['login_attempts'] > 0 ? 'warn' : 'ok'],
	]);

	$rows = [];
	foreach ($security['admins'] as $admin)
	{
		$rows[] = [
			'title' => fgmon_name($admin),
			'meta' => (string)$admin['LOGIN'] . ' · последний вход ' . fgmon_dt((string)$admin['LAST_LOGIN']),
			'value' => fgmon_ago(fgmon_mysql_ts((string)$admin['LAST_LOGIN'])),
			'tone' => 'info',
			'url' => '/company/personal/user/' . (int)$admin['ID'] . '/',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Администраторы не найдены', 'Проверьте группу ID=1.');
	$html .= fgmon_footer($security, '/bitrix/admin/user_admin.php?lang=ru', 'Пользователи');

	return $html . '</div>';
}

function fgmon_render_sec_logins(): string
{
	$security = fgmon_security();
	$tone = ($security['login_attempts'] > 0 || $security['blocked'] > 0) ? 'warn' : 'ok';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Входы, ошибки и блокировки', $security['login_attempts'] . ' с попытками', $tone);

	$html .= fgmon_kpis([
		['label' => 'Ошибки входа', 'value' => (string)$security['login_attempts'], 'hint' => 'пользователей', 'tone' => $security['login_attempts'] > 0 ? 'warn' : 'ok'],
		['label' => 'Заблокированы', 'value' => (string)$security['blocked'], 'hint' => 'учёток', 'tone' => $security['blocked'] > 0 ? 'warn' : 'ok'],
		['label' => 'Авторизации', 'value' => (string)$security['auth24'], 'hint' => 'за 24 часа', 'tone' => 'info'],
		['label' => 'Входы', 'value' => (string)$security['logins24'], 'hint' => 'за 24 часа', 'tone' => 'info'],
	]);

	$rows = [];
	foreach ($security['attempt_users'] as $user)
	{
		$rows[] = [
			'title' => fgmon_name($user),
			'meta' => (string)$user['LOGIN'] . ' · попыток: ' . (int)$user['LOGIN_ATTEMPTS'] . ' · последний вход ' . fgmon_dt((string)$user['LAST_LOGIN']),
			'value' => (string)(int)$user['LOGIN_ATTEMPTS'],
			'tone' => 'warn',
			'url' => '/company/personal/user/' . (int)$user['ID'] . '/',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Ошибок входа нет', 'LOGIN_ATTEMPTS у пользователей не заполнен.');
	$html .= fgmon_note('Блокировка и попытки входа берутся из b_user. Детали — в журнале событий.');
	$html .= fgmon_footer($security, '/bitrix/admin/event_log.php?lang=ru', 'Журнал событий');

	return $html . '</div>';
}

function fgmon_render_sec_events(): string
{
	$security = fgmon_security();
	$severity = $security['severity'];
	$tone = $severity['HIGHT'] > 0 ? 'warn' : (($severity['MIDDLE'] > 0 || $severity['LOW'] > 0) ? 'info' : 'ok');

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Аудит безопасности и события', $security['events7'] . ' событий за 7 дней', $tone);

	$segments = [
		['label' => 'Высокие', 'value' => $severity['HIGHT'], 'tone' => 'bad'],
		['label' => 'Средние', 'value' => $severity['MIDDLE'], 'tone' => 'warn'],
		['label' => 'Низкие', 'value' => $severity['LOW'], 'tone' => 'info'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'Высокие', 'value' => (string)$severity['HIGHT'], 'hint' => 'риски', 'tone' => $severity['HIGHT'] > 0 ? 'warn' : 'ok'],
		['label' => 'Средние', 'value' => (string)$severity['MIDDLE'], 'hint' => 'риски', 'tone' => $severity['MIDDLE'] > 0 ? 'warn' : 'ok'],
		['label' => 'Низкие', 'value' => (string)$severity['LOW'], 'hint' => 'риски', 'tone' => 'info'],
	]);

	$rows = [];
	foreach ($security['event_types'] as $event)
	{
		$rows[] = [
			'title' => fgmon_audit_label((string)$event['AUDIT_TYPE_ID']),
			'meta' => (string)$event['AUDIT_TYPE_ID'],
			'value' => (string)(int)$event['CNT'],
			'tone' => 'info',
			'url' => '/bitrix/admin/event_log.php?lang=ru',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Событий нет', 'За последние 7 дней журнал пуст.');
	$html .= fgmon_note('Последний аудит безопасности: ' . fgmon_dt($security['sitecheck_date']));
	$html .= fgmon_footer($security, '/bitrix/admin/security_panel.php?lang=ru', 'Панель безопасности');

	return $html . '</div>';
}

function fgmon_render_sec_updates(): string
{
	$security = fgmon_security();
	$days = $security['days_update'];
	$tone = $days === null ? 'muted' : ($days > 365 ? 'bad' : ($days > 180 ? 'warn' : 'ok'));
	$pct = $days === null ? 0 : min(100, $days / 365 * 100);

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Версия ядра, лицензия и обновления', $days === null ? 'нет данных' : ($days . ' дней с обновления'), $tone);

	$html .= fgmon_kpis([
		['label' => 'Версия', 'value' => $security['version'] ?: '—', 'hint' => 'SM_VERSION', 'tone' => 'info'],
		['label' => 'Обновление', 'value' => $days === null ? '—' : ($days . ' дн'), 'hint' => 'назад', 'tone' => $tone],
		['label' => 'Проверка', 'value' => $security['days_check'] === null ? '—' : ($security['days_check'] . ' дн'), 'hint' => 'назад', 'tone' => $security['days_check'] !== null && $security['days_check'] > 30 ? 'warn' : 'ok'],
		['label' => 'Модули', 'value' => (string)$security['modules'], 'hint' => 'установлено', 'tone' => 'muted'],
	]);

	$segments = [
		['label' => 'Без обновлений', 'value' => $pct, 'tone' => $tone],
		['label' => 'Запас', 'value' => max(0, 100 - $pct), 'tone' => 'ok'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_note('Лицензия: ' . ($security['license'] ?: '—'));
	$html .= fgmon_note('Последнее обновление: ' . ($security['last_update'] ? date('d.m.Y H:i', $security['last_update']) : '—'));
	$html .= fgmon_note('Последняя проверка: ' . ($security['last_check'] ? date('d.m.Y H:i', $security['last_check']) : '—'));
	$html .= fgmon_footer($security, '/bitrix/admin/update_system.php?lang=ru', 'Обновления');

	return $html . '</div>';
}

/* ------------------------------------------------------------------------- */
/* Рендер: интеграции                                                        */
/* ------------------------------------------------------------------------- */

function fgmon_render_int_push(): string
{
	$integrations = fgmon_integrations();
	$ports = $integrations['pull_ports'];
	$up = 0;
	foreach ($ports as $port)
	{
		if (!empty($port['up']))
		{
			$up++;
		}
	}
	$tone = $up === count($ports) ? 'ok' : ($up > 0 ? 'warn' : 'bad');

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Push/Pull и websocket', $integrations['pull_mode'] ?: 'режим не задан', $tone);

	$html .= fgmon_kpis([
		['label' => 'Режим', 'value' => $integrations['pull_mode'] ?: '—', 'hint' => 'server_mode', 'tone' => 'info'],
		['label' => 'Регистрация', 'value' => $integrations['pull_registered'] === 'Y' ? 'да' : 'нет', 'hint' => 'shared server', 'tone' => $integrations['pull_registered'] === 'Y' ? 'ok' : 'warn'],
		['label' => 'Push', 'value' => $integrations['pull_push'] === 'Y' ? 'вкл' : 'выкл', 'hint' => 'push', 'tone' => $integrations['pull_push'] === 'Y' ? 'ok' : 'warn'],
		['label' => 'Websocket', 'value' => $integrations['pull_websocket'] === 'Y' ? 'вкл' : 'выкл', 'hint' => 'websocket', 'tone' => $integrations['pull_websocket'] === 'Y' ? 'ok' : 'warn'],
	]);

	$segments = [
		['label' => 'Онлайн', 'value' => $up, 'tone' => 'ok'],
		['label' => 'Недоступно', 'value' => count($ports) - $up, 'tone' => 'bad'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);
	$html .= fgmon_svc_list($ports);
	$html .= fgmon_note('Сервер: ' . ($integrations['pull_shared'] ?: 'локальный'));
	$html .= fgmon_footer($integrations, '/bitrix/admin/settings.php?lang=ru&mid=pull', 'Настройки Pull');

	return $html . '</div>';
}

function fgmon_render_int_mail(): string
{
	$integrations = fgmon_integrations();
	$total = max(0, $integrations['mailboxes']);
	$active = min($total, $integrations['mailboxes_active']);
	$tone = $active > 0 ? 'ok' : ($total > 0 ? 'warn' : 'muted');

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Почтовые ящики и сообщения', $active . ' / ' . $total . ' активны', $tone);

	$segments = [
		['label' => 'Активные', 'value' => $active, 'tone' => 'ok'],
		['label' => 'Отключены', 'value' => max(0, $total - $active), 'tone' => 'muted'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'Ящики', 'value' => (string)$total, 'hint' => 'всего', 'tone' => 'info'],
		['label' => 'Активные', 'value' => (string)$active, 'hint' => 'синхронизируются', 'tone' => 'ok'],
		['label' => 'Сообщения', 'value' => fgmon_num($integrations['messages']), 'hint' => 'в базе', 'tone' => 'info'],
		['label' => 'Синхронизация', 'value' => fgmon_ago(fgmon_mysql_ts($integrations['last_mailbox'])), 'hint' => 'последняя', 'tone' => 'muted'],
	]);

	$html .= fgmon_note('IMAP-сервер: ' . ($integrations['mail_host'] ?: '—'));
	$html .= fgmon_footer($integrations, '/bitrix/admin/mail_mailbox_admin.php?lang=ru', 'Почтовые ящики');

	return $html . '</div>';
}

function fgmon_render_int_redis(): string
{
	$redis = fgmon_redis();
	$ok = !empty($redis['ok']);
	$tone = $ok ? 'ok' : 'bad';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Redis и кеш', $ok ? 'подключён' : 'недоступен', $tone);

	if (!$ok)
	{
		$html .= fgmon_empty('Redis недоступен', (string)($redis['error'] ?? 'порт 6379 не отвечает'));
		$html .= fgmon_footer($redis);

		return $html . '</div>';
	}

	$clientTone = $redis['clients'] > 100 ? 'warn' : 'ok';
	$html .= fgmon_kpis([
		['label' => 'Память', 'value' => (string)$redis['used_memory_human'], 'hint' => $redis['memory_pct'] === null ? 'без maxmemory' : ((int)$redis['memory_pct'] . '% лимита'), 'tone' => $redis['memory_pct'] === null ? 'info' : fgmon_tone_for_pct($redis['memory_pct'], 80, 95)],
		['label' => 'Клиенты', 'value' => (string)$redis['clients'], 'hint' => 'подключений', 'tone' => $clientTone],
		['label' => 'Ключи', 'value' => fgmon_num($redis['keys']), 'hint' => 'db0', 'tone' => 'info'],
		['label' => 'Hit rate', 'value' => $redis['hit_rate'] === null ? '—' : ($redis['hit_rate'] . '%'), 'hint' => 'попаданий', 'tone' => $redis['hit_rate'] !== null && $redis['hit_rate'] < 80 ? 'warn' : 'ok'],
	]);

	$memoryPct = $redis['memory_pct'] === null ? min(100, $redis['used_memory'] / (256 * 1024 * 1024) * 100) : $redis['memory_pct'];
	$segments = [
		['label' => 'Память', 'value' => $memoryPct, 'tone' => fgmon_tone_for_pct($memoryPct, 80, 95)],
		['label' => 'Запас', 'value' => max(0, 100 - $memoryPct), 'tone' => 'ok'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);
	$html .= fgmon_note('Uptime: ' . fgmon_uptime_text((int)$redis['uptime']) . ' · hits: ' . fgmon_num($redis['hits']) . ' · misses: ' . fgmon_num($redis['misses']));
	$html .= fgmon_footer($redis);

	return $html . '</div>';
}

function fgmon_render_int_rest(): string
{
	$integrations = fgmon_integrations();
	$recentCount = 0;
	foreach ($integrations['rest_recent'] as $item)
	{
		$recentCount += (int)$item['CNT'];
	}
	$activeApps = fgmon_int("SELECT COUNT(*) FROM b_rest_app WHERE ACTIVE = 'Y'");
	$tone = $integrations['rest_offline'] > 5000 ? 'warn' : 'ok';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('REST-приложения, вебхуки и очередь', $activeApps . ' активных приложений', $tone);

	$html .= fgmon_kpis([
		['label' => 'Приложения', 'value' => (string)$integrations['rest_apps'], 'hint' => 'всего', 'tone' => 'info'],
		['label' => 'Активные', 'value' => (string)$activeApps, 'hint' => 'приложения', 'tone' => 'ok'],
		['label' => 'Вебхуки', 'value' => (string)$integrations['rest_webhooks'], 'hint' => 'входящие', 'tone' => 'info'],
		['label' => 'Очередь', 'value' => (string)$integrations['rest_offline'], 'hint' => 'offline events', 'tone' => $integrations['rest_offline'] > 5000 ? 'warn' : 'ok'],
	]);

	$rows = [];
	foreach ($integrations['rest_recent'] as $item)
	{
		$rows[] = [
			'title' => fgmon_short((string)($item['APP_NAME'] ?: 'Приложение без названия'), 52),
			'meta' => 'событий REST за 7 дней',
			'value' => (string)(int)$item['CNT'],
			'tone' => 'info',
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Активности REST нет', 'За последние 7 дней вызовов не было.');
	$html .= fgmon_note('Всего событий в логе за 7 дней: ' . fgmon_num($recentCount));
	$html .= fgmon_footer($integrations);

	return $html . '</div>';
}

/* ------------------------------------------------------------------------- */
/* Точка входа                                                               */
/* ------------------------------------------------------------------------- */

function fgmon_render(string $type): string
{
	switch ($type)
	{
		case 'health':
			return fgmon_render_health();
		case 'alerts':
			return fgmon_render_alerts();
		case 'servers':
			return fgmon_render_servers();
		case 'bp_live':
			return fgmon_render_bp_live();
		case 'srv_load':
			return fgmon_render_srv_load();
		case 'srv_memory':
			return fgmon_render_srv_memory();
		case 'srv_disk':
			return fgmon_render_srv_disk();
		case 'srv_services':
			return fgmon_render_srv_services();
		case 'srv_db':
			return fgmon_render_srv_db();
		case 'bp_overview':
			return fgmon_render_bp_overview();
		case 'bp_stuck':
			return fgmon_render_bp_stuck();
		case 'bp_tasks':
			return fgmon_render_bp_tasks();
		case 'portal_agents':
			return fgmon_render_portal_agents();
		case 'dl_tasks_overdue':
			return fgmon_render_dl_tasks_overdue();
		case 'dl_tasks_soon':
			return fgmon_render_dl_tasks_soon();
		case 'dl_crm_activities':
			return fgmon_render_dl_crm_activities();
		case 'dl_crm_deals':
			return fgmon_render_dl_crm_deals();
		case 'usr_online':
			return fgmon_render_usr_online();
		case 'usr_inactive':
			return fgmon_render_usr_inactive();
		case 'usr_new':
			return fgmon_render_usr_new();
		case 'usr_rating':
			return fgmon_render_usr_rating();
		case 'sec_admins':
			return fgmon_render_sec_admins();
		case 'sec_logins':
			return fgmon_render_sec_logins();
		case 'sec_events':
			return fgmon_render_sec_events();
		case 'sec_updates':
			return fgmon_render_sec_updates();
		case 'int_push':
			return fgmon_render_int_push();
		case 'int_mail':
			return fgmon_render_int_mail();
		case 'int_redis':
			return fgmon_render_int_redis();
		case 'int_rest':
			return fgmon_render_int_rest();
		case 'portal_status':
			return fgmon_render_portal_status();
		case 'portal_list':
			return fgmon_render_portal_list();
		case 'portal_tls':
			return fgmon_render_portal_tls();
	}

	return fgmon_css() . '<div class="fgmon">' . fgmon_empty('Гаджет не настроен', 'Неизвестный тип: ' . $type) . '</div>';
}

/* ------------------------------------------------------------------------- */
/* Внешние порталы                                                           */
/* ------------------------------------------------------------------------- */

function fgmon_http_get(string $url, int $timeout = 5): array
{
	$timeout = max(1, $timeout);

	if (!function_exists('curl_init'))
	{
		$parts = parse_url($url);
		$host = (string)($parts['host'] ?? '');
		$port = (int)($parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80));
		$check = $host !== '' ? fgmon_port($host, $port) : ['up' => false, 'ms' => 0, 'error' => 'bad url'];

		return [
			'up' => (bool)$check['up'],
			'code' => 0,
			'ms' => (int)$check['ms'],
			'ip' => $host,
			'error' => (string)($check['error'] ?? ''),
			'title' => '',
			'bitrix' => false,
			'final_url' => $url,
		];
	}

	$handle = curl_init($url);
	curl_setopt_array($handle, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_MAXREDIRS => 3,
		CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
		CURLOPT_TIMEOUT => $timeout,
		CURLOPT_SSL_VERIFYPEER => false,
		CURLOPT_SSL_VERIFYHOST => 0,
		CURLOPT_USERAGENT => 'FG portal monitor/1.0',
		CURLOPT_ENCODING => '',
		CURLOPT_RANGE => '0-16384',
	]);

	$body = curl_exec($handle);
	$error = (string)curl_error($handle);
	$code = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
	$ip = (string)curl_getinfo($handle, CURLINFO_PRIMARY_IP);
	$ms = (int)round((float)curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000);
	$finalUrl = (string)curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
	curl_close($handle);

	$body = is_string($body) ? $body : '';
	$title = '';
	if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $body, $match))
	{
		$title = trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}
	$bitrix = (
		stripos($body, 'bitrix') !== false
		|| stripos($body, 'битрикс') !== false
		|| stripos($title, 'битрикс') !== false
		|| stripos($title, 'bitrix') !== false
	);

	return [
		'up' => $code > 0,
		'code' => $code,
		'ms' => $ms,
		'ip' => $ip,
		'error' => $error,
		'title' => $title,
		'bitrix' => $bitrix,
		'final_url' => $finalUrl,
	];
}

function fgmon_tls_info(string $host, int $port = 443): array
{
	if ($host === '')
	{
		return ['ok' => false, 'error' => 'нет хоста'];
	}

	return fgmon_cached('tls_' . $host . '_' . $port, 3600, static function () use ($host, $port): array {
		if (!function_exists('openssl_x509_parse'))
		{
			return ['ok' => false, 'error' => 'openssl недоступен'];
		}

		$context = stream_context_create([
			'ssl' => [
				'capture_peer_cert' => true,
				'verify_peer' => false,
				'verify_peer_name' => false,
				'SNI_enabled' => true,
				'peer_name' => $host,
			],
		]);

		$client = @stream_socket_client(
			'ssl://' . $host . ':' . $port,
			$errno,
			$errstr,
			4,
			STREAM_CLIENT_CONNECT,
			$context
		);

		if (!$client)
		{
			return ['ok' => false, 'error' => $errstr ?: ('код ' . $errno)];
		}

		$params = stream_context_get_params($client);
		@fclose($client);

		$certificate = $params['options']['ssl']['peer_certificate'] ?? null;
		if (!$certificate)
		{
			return ['ok' => false, 'error' => 'нет сертификата'];
		}

		$info = @openssl_x509_parse($certificate);
		if (!is_array($info))
		{
			return ['ok' => false, 'error' => 'не удалось разобрать сертификат'];
		}

		$validTo = (int)($info['validTo_time_t'] ?? 0);
		$days = $validTo > 0 ? (int)floor(($validTo - time()) / 86400) : null;

		return [
			'ok' => true,
			'days' => $days,
			'expires' => $validTo > 0 ? date('d.m.Y', $validTo) : '—',
			'subject' => (string)($info['subject']['CN'] ?? $info['name'] ?? $host),
			'issuer' => (string)($info['issuer']['O'] ?? $info['issuer']['CN'] ?? '—'),
			'error' => '',
		];
	});
}

function fgmon_portals(): array
{
	return fgmon_cached('portals_v2', 60, static function (): array {
		$configFile = __DIR__ . '/portals.php';
		$config = is_file($configFile) ? include $configFile : [];
		if (!is_array($config))
		{
			$config = [];
		}

		$items = [];
		foreach ($config as $key => $portal)
		{
			if (!is_array($portal) || empty($portal['url']))
			{
				continue;
			}

			$url = (string)$portal['url'];
			$timeout = (int)($portal['timeout'] ?? 5);
			$http = fgmon_http_get($url, $timeout);
			$scheme = (string)parse_url($url, PHP_URL_SCHEME);
			$host = (string)parse_url($url, PHP_URL_HOST);
			$tls = $scheme === 'https' ? fgmon_tls_info($host) : null;

			$tone = 'ok';
			if (!$http['up'] || $http['code'] >= 500)
			{
				$tone = 'bad';
			}
			elseif ($http['code'] >= 400 || (!empty($portal['expect_bitrix']) && !$http['bitrix']))
			{
				$tone = 'warn';
			}
			elseif ($http['ms'] > 2500)
			{
				$tone = 'warn';
			}

			if (is_array($tls) && !empty($tls['ok']) && isset($tls['days']))
			{
				if ($tls['days'] < 7)
				{
					$tone = 'bad';
				}
				elseif ($tls['days'] < 21 && $tone === 'ok')
				{
					$tone = 'warn';
				}
			}

			$items[] = [
				'key' => (string)$key,
				'name' => (string)($portal['name'] ?? $key),
				'url' => $url,
				'ip_expected' => (string)($portal['ip'] ?? ''),
				'ip' => $http['ip'] !== '' ? $http['ip'] : (string)($portal['ip'] ?? ''),
				'code' => $http['code'],
				'ms' => $http['ms'],
				'up' => $http['up'],
				'bitrix' => $http['bitrix'],
				'expect_bitrix' => !empty($portal['expect_bitrix']),
				'error' => $http['error'],
				'title' => $http['title'],
				'final_url' => $http['final_url'],
				'tls' => $tls,
				'tone' => $tone,
			];
		}

		$healthy = 0;
		$warn = 0;
		$critical = 0;
		$down = 0;
		$sumMs = 0;
		foreach ($items as $item)
		{
			$sumMs += (int)$item['ms'];
			if (!$item['up'])
			{
				$down++;
			}
			elseif ($item['tone'] === 'bad')
			{
				$critical++;
			}
			elseif ($item['tone'] === 'warn')
			{
				$warn++;
			}
			else
			{
				$healthy++;
			}
		}

		return [
			'ts' => time(),
			'items' => $items,
			'healthy' => $healthy,
			'warn' => $warn,
			'critical' => $critical,
			'down' => $down,
			'online' => count($items) - $down,
			'avg_ms' => $items !== [] ? (int)round($sumMs / count($items)) : 0,
		];
	});
}

function fgmon_portal_tone_label(array $item): string
{
	if ($item['tone'] === 'bad')
	{
		return $item['up'] ? ('HTTP ' . $item['code']) : 'нет ответа';
	}
	if ($item['tone'] === 'warn')
	{
		if (!$item['bitrix'] && $item['expect_bitrix'])
		{
			return 'не Битрикс';
		}

		return 'HTTP ' . $item['code'];
	}

	return 'OK';
}

function fgmon_render_portal_status(): string
{
	$data = fgmon_portals();
	$total = count($data['items']);
	$overall = ($data['down'] > 0 || $data['critical'] > 0) ? 'bad' : ($data['warn'] > 0 ? 'warn' : 'ok');
	$badge = $data['online'] . ' / ' . $total . ' онлайн';

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Прод, тест и интеграция', $badge, $overall);

	$segments = [
		['label' => 'Норма', 'value' => $data['healthy'], 'tone' => 'ok'],
		['label' => 'Замечания', 'value' => $data['warn'], 'tone' => 'warn'],
		['label' => 'Критично', 'value' => $data['critical'], 'tone' => 'bad'],
		['label' => 'Недоступны', 'value' => $data['down'], 'tone' => 'bad'],
	];
	$html .= fgmon_bar($segments);
	$html .= fgmon_legend($segments);

	$html .= fgmon_kpis([
		['label' => 'Онлайн', 'value' => (string)$data['online'], 'hint' => 'из ' . $total, 'tone' => $overall],
		['label' => 'Критично', 'value' => (string)$data['critical'], 'hint' => 'TLS / HTTP 5xx', 'tone' => $data['critical'] > 0 ? 'bad' : 'ok'],
		['label' => 'Ср. ответ', 'value' => $data['avg_ms'] . ' мс', 'hint' => 'HTTP', 'tone' => $data['avg_ms'] > 1500 ? 'warn' : 'ok'],
	]);

	$rows = [];
	foreach ($data['items'] as $item)
	{
		$meta = $item['url'] . ' · ' . ($item['up'] ? ('HTTP ' . $item['code'] . ' · ' . $item['ms'] . ' мс · ' . $item['ip']) : ($item['error'] ?: 'нет ответа'));
		$value = fgmon_portal_tone_label($item);
		if (is_array($item['tls']) && !empty($item['tls']['ok']) && isset($item['tls']['days']) && (int)$item['tls']['days'] < 21)
		{
			$value .= ' · TLS ' . (int)$item['tls']['days'] . ' дн';
		}
		$rows[] = [
			'title' => $item['name'],
			'meta' => $meta,
			'value' => $value,
			'tone' => $item['tone'],
			'url' => $item['url'],
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Порталы не настроены', 'Заполните _lib/portals.php.');
	$html .= fgmon_note('Проверка HTTP GET с этого сервера, кэш 60 секунд. Список порталов: local/gadgets/fg/_lib/portals.php');
	$html .= fgmon_footer($data);

	return $html . '</div>';
}

function fgmon_render_portal_list(): string
{
	$data = fgmon_portals();

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('Детали HTTP-проверки порталов', count($data['items']) . ' площадок', ($data['down'] > 0 || $data['critical'] > 0) ? 'bad' : ($data['warn'] > 0 ? 'warn' : 'ok'));

	$rows = [];
	foreach ($data['items'] as $item)
	{
		$meta = 'HTTP ' . ($item['code'] ?: '—') . ' · ' . $item['ms'] . ' мс · ' . $item['ip'];
		if ($item['title'] !== '')
		{
			$meta .= ' · ' . fgmon_short($item['title'], 48);
		}
		if ($item['error'] !== '')
		{
			$meta .= ' · ' . $item['error'];
		}
		if (is_array($item['tls']) && !empty($item['tls']['ok']) && isset($item['tls']['days']))
		{
			$meta .= ' · TLS ' . (int)$item['tls']['days'] . ' дн';
		}
		$rows[] = [
			'title' => $item['name'],
			'meta' => $meta,
			'value' => $item['bitrix'] ? 'Bitrix' : 'не Bitrix',
			'tone' => $item['tone'],
			'url' => $item['url'],
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('Нет данных', 'Добавьте порталы в _lib/portals.php.');
	$html .= fgmon_note('Ответ проверяется по HTTP-коду, времени ответа и наличию признаков Битрикс24 в заголовке страницы.');
	$html .= fgmon_footer($data);

	return $html . '</div>';
}

function fgmon_render_portal_tls(): string
{
	$data = fgmon_portals();
	$httpsItems = [];
	foreach ($data['items'] as $item)
	{
		if (is_array($item['tls']))
		{
			$httpsItems[] = $item;
		}
	}

	$minDays = null;
	$expiring = 0;
	foreach ($httpsItems as $item)
	{
		if (!empty($item['tls']['ok']) && isset($item['tls']['days']))
		{
			$days = (int)$item['tls']['days'];
			$minDays = $minDays === null ? $days : min($minDays, $days);
			if ($days < 21)
			{
				$expiring++;
			}
		}
	}
	$tone = $minDays === null ? 'muted' : ($minDays < 7 ? 'bad' : ($minDays < 21 ? 'warn' : 'ok'));

	$html = fgmon_css() . '<div class="fgmon">';
	$html .= fgmon_head('HTTPS-сертификаты порталов', $minDays === null ? 'нет данных' : ('минимум ' . $minDays . ' дн'), $tone);

	$html .= fgmon_kpis([
		['label' => 'HTTPS', 'value' => (string)count($httpsItems), 'hint' => 'порталов', 'tone' => 'info'],
		['label' => 'Мин. срок', 'value' => $minDays === null ? '—' : ($minDays . ' дн'), 'hint' => 'до истечения', 'tone' => $tone],
		['label' => 'Истекают', 'value' => (string)$expiring, 'hint' => '< 21 дня', 'tone' => $expiring > 0 ? 'warn' : 'ok'],
	]);

	$rows = [];
	foreach ($httpsItems as $item)
	{
		$tls = $item['tls'];
		if (empty($tls['ok']))
		{
			$rows[] = [
				'title' => $item['name'],
				'meta' => 'TLS: ' . (string)($tls['error'] ?? 'ошибка'),
				'value' => 'ошибка',
				'tone' => 'bad',
				'url' => $item['url'],
			];
			continue;
		}

		$days = isset($tls['days']) ? (int)$tls['days'] : null;
		$rowTone = $days === null ? 'muted' : ($days < 7 ? 'bad' : ($days < 21 ? 'warn' : 'ok'));
		$rows[] = [
			'title' => $item['name'],
			'meta' => 'до ' . (string)($tls['expires'] ?? '—') . ' · ' . (string)($tls['subject'] ?? '') . ' · ' . (string)($tls['issuer'] ?? ''),
			'value' => $days === null ? '—' : ($days . ' дн'),
			'tone' => $rowTone,
			'url' => $item['url'],
		];
	}
	$html .= $rows !== [] ? fgmon_list($rows) : fgmon_empty('HTTPS-порталов нет', 'В списке только HTTP-адреса.');

	$httpNames = [];
	foreach ($data['items'] as $item)
	{
		if ($item['tls'] === null)
		{
			$httpNames[] = $item['name'];
		}
	}
	if ($httpNames !== [])
	{
		$html .= fgmon_note('Без TLS: ' . implode(', ', $httpNames));
	}
	$html .= fgmon_footer($data);

	return $html . '</div>';
}
