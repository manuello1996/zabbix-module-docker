<?php declare(strict_types = 0);

namespace Modules\MonitorDocker\Includes;

use Modules\MonitorDocker\Includes\Common\Formatting;

require_once __DIR__.'/common/Formatting.php';

class DockerFormatter {
	public static function formatOverview(array $overview): array {
		return [
			'total' => $overview['total'] !== null ? (string) $overview['total'] : self::noData(),
			'running' => $overview['running'] !== null ? (string) $overview['running'] : self::noData(),
			'stopped' => $overview['stopped'] !== null ? (string) $overview['stopped'] : self::noData(),
			'healthy' => $overview['healthy'] !== null ? (string) $overview['healthy'] : self::noData(),
			'unhealthy' => $overview['unhealthy'] !== null ? (string) $overview['unhealthy'] : self::noData(),
			'cpu_total' => sprintf('%.2f', $overview['cpu_total']),
			'memory_total' => self::bytes($overview['memory_total'])
		];
	}

	public static function formatContainer(array $container, $node_mem_total = null): array {
		[$status_text, $status_kind] = self::containerState($container);
		[$health_text, $health_kind] = self::healthState($container['health'] ?? null);

		$memory_pct = null;
		$memory_base = (float) ($node_mem_total ?? 0);

		if ($container['is_running'] && $container['memory'] !== null && $memory_base > 0) {
			$memory_pct = (int) round(min(100, (float) $container['memory'] / $memory_base * 100));
		}

		return [
			'name' => $container['name'],
			'note' => $container['note'] !== null && $container['note'] !== ''
				? $container['note']
				: self::noData(),
			'status' => $container['status'] !== null ? $container['status'] : self::noData(),
			'status_text' => $status_text,
			'status_kind' => $status_kind,
			'health_text' => $health_text,
			'health_kind' => $health_kind,
			'memory_pct' => $memory_pct,
			'is_running' => $container['is_running'],
			'cpu' => $container['is_running'] && $container['cpu'] !== null
				? sprintf('%.2f %%', (float) $container['cpu'])
				: ($container['is_running'] ? self::noData() : '0 %'),
			'memory' => $container['is_running'] && $container['memory'] !== null
				? self::bytes((float) $container['memory'])
				: ($container['is_running'] ? self::noData() : '0 B'),
			'net_in' => self::rate($container['is_running'] ? $container['net_in'] : 0),
			'net_out' => self::rate($container['is_running'] ? $container['net_out'] : 0),
			'uptime' => $container['uptime'] !== null
				? self::shortDuration($container['uptime'])
				: self::noData(),

			'cpu_raw' => $container['is_running'] ? (float) $container['cpu'] : 0.0,
			'memory_raw' => $container['is_running'] ? (float) $container['memory'] : 0.0,
			'uptime_raw' => $container['uptime'] ?? -1
		];
	}

	private static function containerState(array $container): array {
		switch ($container['status']) {
			case 'running':
				return [_('Up').($container['uptime'] !== null ? ' '.self::shortDuration($container['uptime']) : ''), 'up'];

			case 'restarting':
				return [_('Restarting').' ('.(int) ($container['restarts'] ?? 0).')', 'restarting'];

			case 'exited':
				return [_('Exited').' ('.(int) ($container['exitcode'] ?? 0).')', 'down'];

			case 'paused':
				return [_('Paused'), 'off'];

			case null:
				return [self::noData(), 'off'];

			default:
				return [ucfirst($container['status']), 'off'];
		}
	}

	public static function healthState($health): array {
		$value = is_numeric($health) ? (string) (int) $health : (string) $health;

		switch ($value) {
			case '1':
				return [_('Starting'), 'starting'];

			case '2':
				return [_('Unhealthy'), 'unhealthy'];

			case '3':
				return [_('Healthy'), 'healthy'];

			case '4':
				return [_('No health check'), 'none'];

			case '':
				return [self::noData(), 'unknown'];

			default:
				return [ucfirst($value), 'none'];
		}
	}

	public static function shortDuration($seconds): string {
		$parts = explode(' ', convertUnitsS(max(0, (int) $seconds), ['ignore_milliseconds' => true]));

		return implode(' ', array_slice($parts, 0, 2));
	}

	public static function bytes($value): string {
		return convertUnits(['value' => (float) $value, 'units' => 'B']);
	}

	public static function rate($value): string {
		return $value === null ? self::noData() : Formatting::binaryRate($value);
	}

	public static function noData(): string {
		return '-';
	}

	public static function containerPorts(array $ports): array {
		$result = [];

		foreach ($ports as $port) {
			if (!is_array($port) || !array_key_exists('PrivatePort', $port)) {
				continue;
			}

			$private = (string) $port['PrivatePort'].'/'.strtolower((string) ($port['Type'] ?? 'tcp'));
			$public = (int) ($port['PublicPort'] ?? 0);

			if ($public > 0) {
				$public_ip = trim((string) ($port['IP'] ?? ''));
				$result[] = ($public_ip !== '' ? $public_ip.':' : '').(string) $public.' -> '.$private;
			}
			else {
				$result[] = $private;
			}
		}

		return array_values(array_unique($result));
	}
}
