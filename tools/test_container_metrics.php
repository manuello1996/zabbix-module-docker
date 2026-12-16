<?php declare(strict_types = 0);

// Standalone regression checks. Run with php tools/test_container_metrics.php.
use Modules\MonitorDocker\Includes\DockerCollector;
use Modules\MonitorDocker\Actions\CControllerDockerCleanup;

if (PHP_SAPI !== 'cli') {
	exit;
}

require __DIR__.'/../includes/DockerCollector.php';
require __DIR__.'/../actions/CControllerDockerCleanup.php';

class CController {}
class CSettingsHelper {
	const HISTORY_PERIOD = 'history_period';
	public static function get($key) { return '1d'; }
}
function timeUnitToSeconds($value) { return 86400; }
function check(bool $passed, string $message): void {
	if (!$passed) {
		throw new RuntimeException($message);
	}
}

class API {
	public static array $items;
	public static array $calls;

	public static function Item(): self {
		return new self();
	}

	public function get(array $options): array {
		self::$calls[] = $options;
		check($options['hostids'] === '7' && $options['monitored'], 'Host or monitoring filter lost');
		if (isset($options['itemids'])) {
			check($options['itemids'] === ['90', '91'], 'Wrong master item IDs');
			return [['delay' => '30s'], ['delay' => '30s']];
		}

		return array_filter(self::$items, static function ($item) use ($options) {
			if (isset($options['filter'])) {
				return in_array($item['key_'], $options['filter']['key_'], true);
			}

			check($options['startSearch'] && $options['searchByAny'], 'Expected prefix search');
			foreach ($options['search']['key_'] as $prefix) {
				if (str_starts_with($item['key_'], $prefix)) {
					return true;
				}
			}
			return false;
		});
	}
}

foreach (['docker', 'podman'] as $engine) {
	API::$calls = [];
	API::$items = [];
	$now = time();
	foreach ([
		10 => ['containers.total', '1', '0'],
		11 => ['container_info.state.status["/podman.api"]', 'running', '90'],
		12 => ['container_stats.cpu_pct_usage["/podman.api"]', '4.5', '91'],
		13 => ['container_info.started["/podman.api"]', '-1', '90'],
		14 => ['container.description[/podman.api]', 'example', '0'],
		15 => ['mem.total', '1024', '0']
	] as $id => [$key, $value, $master]) {
		API::$items[$id] = ['key_' => $engine.'.'.$key, 'lastvalue' => $value,
			'lastclock' => $now - $id, 'master_itemid' => $master];
	}
	API::$items[16] = ['key_' => 'lxp.'.$engine.'.sum_healthy', 'lastvalue' => '1', 'lastclock' => $now];

	$data = DockerCollector::collect('7');
	check(count(API::$calls) === 2, 'Expected one metrics query and one master query');
	check($data['overview']['total'] === 1 && $data['overview']['healthy'] === 1, 'Host counters');
	check(count($data['containers']) === 1, 'Container name matching');
	$row = $data['containers'][0];
	check($row['name'] === 'podman.api' && $row['note'] === 'example', 'Key parameter changed');
	check($row['cpu_itemid'] === '12' && $row['cpu'] === '4.5' && $row['is_running'], 'CPU history identity');
	check($row['uptime'] === null, 'Invalid start timestamp');
	check($data['freshness'] === ['clock' => $now - 12, 'delays' => ['30s']], 'Freshness');
	check(DockerCollector::nodeInfo('7')['mem_total'] === '1024', 'Node capacity');
}

$summary = new ReflectionMethod(CControllerDockerCleanup::class, 'summarizeHost');
$cleanup = new CControllerDockerCleanup();
$items = [
	'volumes' => ['lastvalue' => '[{},{"UsageData":{"RefCount":-1}},{"UsageData":{"RefCount":0,"Size":5}}]'],
	'discovered_images' => ['abc' => ['id' => 'abc', 'name' => 'app', 'size' => 12]]
];
foreach (['{}', 'bad JSON', '[42]', '[{"Names":["/app"],"ImageID":"other","Image":"app"}]'] as $raw) {
	$items['image_usage'] = ['lastvalue' => $raw];
	$result = $summary->invoke($cleanup, $items);
	check(!$result['image_data_available'] && $result['images'] === 0, 'Unverified image usage');
	check($result['volumes'] === 1 && $result['bytes'] === 5.0, 'Unknown volume usage');
}
$items['image_usage'] = ['lastvalue' => '[]'];
check($summary->invoke($cleanup, $items)['images'] === 1, 'Valid empty snapshot');
echo "Docker and Podman metric and cleanup checks passed.\n";
