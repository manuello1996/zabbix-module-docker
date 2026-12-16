<?php declare(strict_types = 0);

namespace Modules\MonitorDocker\Includes;

use API;
use CSettingsHelper;
use Manager;
use Modules\MonitorDocker\Includes\Common\LatestValues;

require_once __DIR__.'/common/bootstrap.php';

class DockerCollector {
	public const TEMPLATE_NAMES = ['Docker by Zabbix agent 2', 'Podman by Zabbix agent 2'];

	private const PODMAN_API = 'web.page.get[http://127.0.0.1:{$PODMAN.PORT}/{$PODMAN.COMPAT.API.VERSION}/';
	private const PODMAN_MASTERS = [
		'docker.ping' => self::PODMAN_API.'_ping]',
		'docker.images' => self::PODMAN_API.'images/json]',
		'docker.data_usage' => self::PODMAN_API.'system/df]',
	];

	// Zabbix returns the selected groups for the picker and all descendant IDs for the query.
	public static function findHostIds(array $groupids, array &$groups): array {
		$groups = [];
		$scope = $groupids ? getSubGroups($groupids, $groups) : null;
		if ($scope === []) {
			return [];
		}

		$items = self::items([
			'output' => ['hostid'],
			'groupids' => $scope,
			'filter' => ['key_' => 'docker.containers.total'],
			'monitored' => true
		]);

		return array_values(array_unique(array_column($items, 'hostid')));
	}

	// Keep the existing metric maps and parsers independent of the runtime.
	// Only translate the namespace, never a container name or the real item ID.
	public static function items(array $options): array {
		$mode = isset($options['search']['key_']) ? 'search' : 'filter';
		if (isset($options[$mode]['key_'])) {
			$keys = (array) $options[$mode]['key_'];

			foreach ($keys as $key) {
				$alias = self::PODMAN_MASTERS[$key] ?? preg_replace('/^(lxp\.)?docker\./', '$1podman.', $key);

				if ($alias !== $key) {
					$keys[] = $alias;
				}
			}

			if ($mode === 'search') {
				$options['searchByAny'] = true;
			}

			$options[$mode]['key_'] = $keys;
		}

		$items = LatestValues::get($options);
		$masters = array_flip(self::PODMAN_MASTERS);

		foreach ($items as &$item) {
			if (isset($item['key_'])) {
				$key = $item['key_'];
				$item['key_'] = $masters[$key] ?? preg_replace('/^(lxp\.)?podman\./', '$1docker.', $key);
			}
		}
		unset($item);

		return $items;
	}

	public const HOST_KEYS = [
		'docker.containers.total' => 'total',
		'docker.containers.running' => 'running',
		'docker.containers.stopped' => 'stopped',
		'docker.containers.paused' => 'paused',
		'lxp.docker.sum_healthy' => 'healthy',
		'lxp.docker.sum_unhealthy' => 'unhealthy'
	];

	public const CONTAINER_KEYS = [
		'docker.container.description' => 'note',
		'docker.container_info.state.health' => 'health',
		'docker.container_info.state.status' => 'status',
		'docker.container_info.state.exitcode' => 'exitcode',
		'docker.container_info.restart_count' => 'restarts',
		'docker.container_stats.cpu_pct_usage' => 'cpu',
		'docker.container_stats.memory.usage_total' => 'memory',
		'docker.networks.rx_bytes' => 'net_in',
		'docker.networks.tx_bytes' => 'net_out',
		'docker.container_info.started' => 'started'
	];

	public const NODE_KEYS = [
		'system.uptime' => 'uptime',
		'docker.mem.total' => 'mem_total',
		'docker.images.total' => 'images_total',
		'docker.images_size' => 'images_size'
	];

	public const SPARKLINE_PERIOD = 86400;

	private const SPARKLINE_POINTS = 60;

	// An empty list is valid. A missing or malformed snapshot cannot prove non-use.
	public static function snapshot(string $raw): ?array {
		if (!str_starts_with(ltrim($raw), '[')) {
			return null;
		}

		$rows = json_decode($raw, true);
		if (!is_array($rows)) {
			return null;
		}

		foreach ($rows as $row) {
			if (!is_array($row)) {
				return null;
			}
		}

		return $rows;
	}

	public static function volumeReferences(array $volume): ?int {
		$count = $volume['UsageData']['RefCount'] ?? null;

		return (is_int($count) && $count >= 0) || (is_string($count) && ctype_digit($count))
			? (int) $count
			: null;
	}

	public static function hasRecentValue(array $item): bool {
		static $minimum_clock = null;

		if ($minimum_clock === null) {
			$minimum_clock = time() - timeUnitToSeconds(CSettingsHelper::get(CSettingsHelper::HISTORY_PERIOD));
		}

		return (int) ($item['lastclock'] ?? 0) >= $minimum_clock;
	}

	// Read the actual polling interval even when the template uses HTTP master items.
	public static function freshness(string $hostid, array $items): array {
		$oldest = null;
		$masters = [];
		$delays = [];

		foreach ($items as $item) {
			$clock = (int) $item['lastclock'];
			if ($clock > 0 && ($oldest === null || $clock < $oldest)) {
				$oldest = $clock;
			}

			if (!empty($item['master_itemid'])) {
				$masters[$item['master_itemid']] = $item['master_itemid'];
			}
			elseif (!empty($item['delay'])) {
				$delays[] = $item['delay'];
			}
		}

		if ($masters) {
			$pollers = API::Item()->get([
				'output' => ['delay'],
				'hostids' => $hostid,
				'itemids' => array_values($masters),
				'monitored' => true
			]);
			$delays = array_merge($delays, array_column($pollers, 'delay'));
		}

		return ['clock' => $oldest, 'delays' => array_unique(array_filter($delays))];
	}

	public static function collect(string $hostid): array {
		$items = self::items([
			'output' => ['itemid', 'key_', 'lastvalue', 'lastclock', 'master_itemid', 'delay'],
			'hostids' => $hostid,
			'search' => ['key_' => array_merge(array_keys(self::HOST_KEYS), array_keys(self::CONTAINER_KEYS))],
			'searchByAny' => true,
			'startSearch' => true,
			'monitored' => true,
			'webitems' => false,
			'preservekeys' => true
		]);

		$sources = [];

		$overview = self::emptyOverview();
		$containers = [];

		foreach ($items as $itemid => $item) {
			$value = self::hasRecentValue($item) ? $item['lastvalue'] : null;

			if (array_key_exists($item['key_'], self::HOST_KEYS)) {
				$overview[self::HOST_KEYS[$item['key_']]] = $value !== null ? (int) $value : null;
				continue;
			}

			[$prefix, $container] = self::parseKey($item['key_']);

			if ($prefix === null || !array_key_exists($prefix, self::CONTAINER_KEYS)) {
				continue;
			}

			$field = self::CONTAINER_KEYS[$prefix];
			if ($field === 'status' || $field === 'cpu') {
				$sources[] = $item;
			}

			$name = ltrim($container, '/');

			if (!array_key_exists($name, $containers)) {
				$containers[$name] = self::emptyContainer($name);
			}

			$containers[$name][$field] = $value;

			$containers[$name][$field.'_itemid'] = (string) $itemid;
		}

		foreach ($containers as &$container) {
			$container['is_running'] = $container['status'] === 'running';
			$container['uptime'] = ($container['is_running'] && (int) $container['started'] > 0)
				? max(0, time() - (int) $container['started'])
				: null;
		}
		unset($container);

		$overview['cpu_total'] = 0;
		$overview['memory_total'] = 0;

		foreach ($containers as $container) {
			if ($container['is_running']) {
				$overview['cpu_total'] += (float) $container['cpu'];
				$overview['memory_total'] += (float) $container['memory'];
			}
		}

		ksort($containers);

		return [
			'overview' => $overview,
			'containers' => array_values($containers),
			'freshness' => self::freshness($hostid, $sources)
		];
	}

	public static function nodeInfo(string $hostid): array {
		$info = array_fill_keys(array_values(self::NODE_KEYS), null);

		$items = self::items([
			'output' => ['key_', 'lastvalue', 'lastclock'],
			'hostids' => $hostid,
			'filter' => ['key_' => array_keys(self::NODE_KEYS)],
			'monitored' => true
		]);

		if (!$items) {
			return $info;
		}

		foreach ($items as $item) {
			if (self::hasRecentValue($item)) {
				$info[self::NODE_KEYS[$item['key_']]] = $item['lastvalue'];
			}
		}

		return $info;
	}

	public static function problemsBySeverity(string $hostid): array {
		$problems = API::Problem()->get([
			'output' => ['severity'],
			'hostids' => $hostid,
			'source' => EVENT_SOURCE_TRIGGERS,
			'object' => EVENT_OBJECT_TRIGGER,
			'suppressed' => false,
			'symptom' => false
		]);

		$by_severity = [];

		foreach ($problems as $problem) {
			$severity = (int) $problem['severity'];
			$by_severity[$severity] = ($by_severity[$severity] ?? 0) + 1;
		}

		krsort($by_severity);

		return $by_severity;
	}

	public static function problemsByHosts(array $hostids): array {
		return self::collectProblemsByHosts($hostids, false);
	}

	public static function dockerTemplateProblemsByHosts(array $hostids): array {
		return self::collectProblemsByHosts($hostids, true);
	}

	private static function triggerDiscoveryOption(): string {
		return defined('ZABBIX_VERSION') && (int) ZABBIX_VERSION >= 8
			? 'selectDiscoveryData' : 'selectTriggerDiscovery';
	}

	public static function dockerTemplateTriggerIds(array $triggerids): array {
		if (!$triggerids) {
			return [];
		}

		$triggers = API::Trigger()->get([
			'output' => ['templateid'],
			'triggerids' => $triggerids,
			self::triggerDiscoveryOption() => ['parent_triggerid'],
			'preservekeys' => true
		]);

		return array_keys(self::getDockerTemplateTriggerDescendants($triggerids, $triggers));
	}

	private static function collectProblemsByHosts(array $hostids, bool $docker_template_only): array {
		if (!$hostids) {
			return [];
		}

		$trigger_options = [
			'output' => $docker_template_only ? ['templateid'] : [],
			'selectHosts' => ['hostid'],
			'hostids' => $hostids,
			'skipDependent' => true,
			'monitored' => true,
			'preservekeys' => true
		];

		if ($docker_template_only) {
			$trigger_options[self::triggerDiscoveryOption()] = ['parent_triggerid'];
		}

		$triggers = API::Trigger()->get($trigger_options);

		if (!$triggers) {
			return [];
		}

		$problems = API::Problem()->get([
			'output' => ['eventid', 'objectid', 'severity'],
			'source' => EVENT_SOURCE_TRIGGERS,
			'object' => EVENT_OBJECT_TRIGGER,
			'objectids' => array_keys($triggers),
			'suppressed' => false,
			'symptom' => false
		]);

		if ($docker_template_only) {
			$docker_triggerids = self::getDockerTemplateTriggerDescendants(
				array_values(array_unique(array_column($problems, 'objectid'))), $triggers
			);
			$problems = array_filter($problems,
				static fn (array $problem): bool => array_key_exists($problem['objectid'], $docker_triggerids)
			);
		}

		$wanted = array_flip($hostids);
		$result = [];

		foreach ($problems as $problem) {
			foreach ($triggers[$problem['objectid']]['hosts'] as $host) {
				if (array_key_exists($host['hostid'], $wanted)) {
					$result[$host['hostid']]['events'][$problem['eventid']] = (int) $problem['severity'];
				}
			}
		}

		foreach ($result as &$row) {
			$by_severity = [];

			foreach ($row['events'] as $severity) {
				$by_severity[$severity] = ($by_severity[$severity] ?? 0) + 1;
			}

			krsort($by_severity);
			$row = ['by_severity' => $by_severity];
		}
		unset($row);

		return $result;
	}

	private static function getDockerTemplateTriggerDescendants(array $triggerids, array $known_triggers): array {
		if (!$triggerids) {
			return [];
		}

		$templates = API::Template()->get([
			'output' => [],
			'search' => ['name' => self::TEMPLATE_NAMES],
			'searchByAny' => true,
			'preservekeys' => true
		]);

		if (!$templates) {
			return [];
		}

		$template_triggers = API::Trigger()->get([
			'output' => [],
			'templateids' => array_keys($templates),
			'preservekeys' => true
		]);
		$template_trigger_prototypes = API::TriggerPrototype()->get([
			'output' => [],
			'templateids' => array_keys($templates),
			'preservekeys' => true
		]);

		if (!$template_triggers && !$template_trigger_prototypes) {
			return [];
		}

		$docker_triggerids = array_fill_keys(
			array_merge(array_keys($template_triggers), array_keys($template_trigger_prototypes)), true
		);
		$parents = [];

		foreach ($known_triggers as $triggerid => $trigger) {
			$discovery_parentid = (string) ($trigger['discoveryData']['parent_triggerid'] ?? $trigger['triggerDiscovery']['parent_triggerid'] ?? '0');
			$parents[$triggerid] = $discovery_parentid !== '0'
				? $discovery_parentid
				: (string) ($trigger['templateid'] ?? '0');
		}

		$pending = [];

		foreach ($triggerids as $triggerid) {
			$parentid = $parents[$triggerid] ?? '0';

			if ($parentid !== '0' && !array_key_exists($parentid, $parents)
					&& !array_key_exists($parentid, $docker_triggerids)) {
				$pending[$parentid] = true;
			}
		}

		while ($pending) {
			$ancestors = API::Trigger()->get([
				'output' => ['templateid'],
				'triggerids' => array_keys($pending),
				self::triggerDiscoveryOption() => ['parent_triggerid'],
				'preservekeys' => true
			]);
			$ancestor_prototypes = API::TriggerPrototype()->get([
				'output' => ['templateid'],
				'triggerids' => array_keys($pending),
				'preservekeys' => true
			]);
			$pending = [];

			foreach ($ancestors + $ancestor_prototypes as $triggerid => $trigger) {
				$discovery_parentid = (string) ($trigger['discoveryData']['parent_triggerid'] ?? $trigger['triggerDiscovery']['parent_triggerid'] ?? '0');
				$parentid = $discovery_parentid !== '0'
					? $discovery_parentid
					: (string) ($trigger['templateid'] ?? '0');
				$parents[$triggerid] = $parentid;

				if ($parentid !== '0' && !array_key_exists($parentid, $parents)
						&& !array_key_exists($parentid, $docker_triggerids)) {
					$pending[$parentid] = true;
				}
			}
		}

		$result = [];

		foreach ($triggerids as $triggerid) {
			$currentid = (string) $triggerid;
			$visited = [];

			while ($currentid !== '0' && !array_key_exists($currentid, $visited)) {
				if (array_key_exists($currentid, $docker_triggerids)) {
					$result[$triggerid] = true;
					break;
				}

				$visited[$currentid] = true;
				$currentid = $parents[$currentid] ?? '0';
			}
		}

		return $result;
	}

	public static function sparklineHistory(array $itemids): array {
		return self::getSparklineHistory($itemids);
	}

	private static function parseKey(string $key): array {
		if (preg_match('/^([a-z0-9._]+)\["?([^"\]]+)"?\]$/i', $key, $matches) != 1) {
			return [null, ''];
		}

		return [$matches[1], $matches[2]];
	}

	private static function getSparklineHistory(array $itemids): array {
		if (!$itemids) {
			return [];
		}

		$items = [];

		foreach ($itemids as $itemid => $value_type) {
			$items[] = [
				'itemid' => $itemid,
				'value_type' => $value_type,
				'source' => 'history'
			];
		}

		$aggregation = Manager::History()->getGraphAggregationByWidth($items, time() - self::SPARKLINE_PERIOD,
			time(), self::SPARKLINE_POINTS - 1
		);

		$result = [];

		foreach ($aggregation as $itemid => $item_data) {
			foreach ($item_data['data'] as $point) {
				$result[$itemid][] = [(int) $point['clock'], $point['avg']];
			}
		}

		return $result;
	}

	private static function emptyOverview(): array {
		return [
			'total' => null,
			'running' => null,
			'stopped' => null,
			'paused' => null,
			'healthy' => null,
			'unhealthy' => null,
			'cpu_total' => 0,
			'memory_total' => 0
		];
	}

	private static function emptyContainer(string $name): array {
		return [
			'name' => $name,
			'note' => null,
			'health' => null,
			'status' => null,
			'exitcode' => null,
			'restarts' => null,
			'cpu' => null,
			'cpu_itemid' => null,
			'memory' => null,
			'memory_itemid' => null,
			'net_in' => null,
			'net_out' => null,
			'started' => null,
			'uptime' => null,
			'is_running' => false
		];
	}
}
