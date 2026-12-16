<?php declare(strict_types = 0);

namespace Modules\MonitorDocker\Actions;

use API;
use CController;
use CControllerResponseData;
use CControllerResponseFatal;
use CProfile;
use CRoleHelper;
use CSettingsHelper;
use CWebUser;
use Modules\MonitorDocker\Includes\DockerCollector;
use Modules\MonitorDocker\Includes\DockerTablePreferences;

class CControllerDockerView extends CController {
	public const PROFILE_GROUPIDS = 'web.docker.filter.groupids';
	public const PROFILE_HOSTID = 'web.docker.filter.hostid';

	protected function init(): void {
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		$fields = [
			'filter_groupids' =>	'array_db hstgrp.groupid',
			'filter_hostid' =>		'array_db hosts.hostid',
			'filter_set' =>			'in 1',
			'filter_rst' =>			'in 1',
			'page' =>				'ge 1',
			'from' =>				'range_time',
			'to' =>					'range_time'
		];

		$ret = $this->validateInput($fields) && $this->validateTimeSelectorPeriod();

		if (!$ret) {
			$this->setResponse(new CControllerResponseFatal());
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		return CWebUser::checkAccess(CRoleHelper::UI_MONITORING_LATEST_DATA);
	}

	protected function doAction(): void {
		$was_reset = $this->hasInput('filter_rst');

		if ($was_reset) {
			CProfile::deleteIdx(self::PROFILE_GROUPIDS);
			CProfile::deleteIdx(self::PROFILE_HOSTID);
		}
		elseif ($this->hasInput('filter_set')) {
			CProfile::updateArray(self::PROFILE_GROUPIDS, $this->getInput('filter_groupids', []),
				PROFILE_TYPE_ID
			);
			$filter_hostids = $this->getInput('filter_hostid', []);
			CProfile::update(self::PROFILE_HOSTID, $filter_hostids ? (string) reset($filter_hostids) : '',
				PROFILE_TYPE_STR
			);
		}

		$groupids = CProfile::getArray(self::PROFILE_GROUPIDS, []);
		$hostid = CProfile::get(self::PROFILE_HOSTID, '');

		$groups = $groupids
			? API::HostGroup()->get([
				'output' => ['groupid', 'name'],
				'groupids' => $groupids,
				'preservekeys' => true
			])
			: [];

		$docker_items = DockerCollector::items([
			'output' => ['hostid'],
			'groupids' => $groups ? array_keys($groups) : null,
			'filter' => ['key_' => 'docker.containers.total'],
			'monitored' => true
		]);

		$docker_hostids = array_keys(array_flip(array_column($docker_items, 'hostid')));

		$search_limit = CSettingsHelper::get(CSettingsHelper::SEARCH_LIMIT);

		$hosts = $docker_hostids
			? API::Host()->get([
				'output' => ['hostid', 'name'],
				'hostids' => $docker_hostids,
				'preservekeys' => true,
				'sortfield' => 'name',
				'limit' => $search_limit
			])
			: [];

		// Validate against all eligible container hosts, independently of the display limit.
		if ($hostid !== '' && !array_key_exists($hostid, array_flip($docker_hostids))) {
			$hostid = '';
		}

		$host = null;

		if ($hostid !== '') {
			$db_hosts = API::Host()->get([
				'output' => ['hostid', 'name', 'status'],
				'selectInterfaces' => ['interfaceid', 'type', 'available', 'useip', 'ip', 'dns', 'port', 'error',
					'details'
				],
				'selectInventory' => ['notes'],
				'hostids' => [$hostid]
			]);

			$host = $db_hosts ? reset($db_hosts) : null;

			if ($host === null) {
				$hostid = '';
			}
			else {
				foreach ($host['interfaces'] as &$interface) {
					$interface['interface'] = getHostInterface($interface);
					$interface['description'] = '';

					$interface['has_enabled_items'] = true;
				}
				unset($interface);
			}
		}

		$timeselector_options = [
			'profileIdx' => 'web.docker.filter',
			'profileIdx2' => 0,
			'from' => $this->hasInput('from')
				? $this->getInput('from')
				: CProfile::get('web.docker.filter.from',
					'now-'.CSettingsHelper::get(CSettingsHelper::PERIOD_DEFAULT)
				),
			'to' => $this->hasInput('to')
				? $this->getInput('to')
				: CProfile::get('web.docker.filter.to', 'now')
		];

		updateTimeSelectorPeriod($timeselector_options);

		$data = [
			'filter' => [
				'groupids' => $groups ? array_keys($groups) : [],
				'groups' => array_values($groups),
				'hostid' => $hostid
			],
			'table_preferences' => DockerTablePreferences::get(),
			'timeline' => getTimeSelectorPeriod($timeselector_options),

			'active_tab' => CProfile::get('web.docker.filter.active', 0),

			'hosts' => array_values($hosts),
			'host' => $host,
			'overview' => null,
			'containers' => [],
			'node' => array_fill_keys(array_values(DockerCollector::NODE_KEYS), null),
			'problems_by_severity' => [],
			'agent_address' => ''
		];

		if ($hostid !== '') {
			$data = array_replace($data, DockerCollector::collect($hostid));

			$data['node'] = DockerCollector::nodeInfo($hostid);
			$data['problems_by_severity'] = DockerCollector::problemsBySeverity($hostid);

			foreach ($host['interfaces'] as $interface) {
				if ((int) $interface['type'] == INTERFACE_TYPE_AGENT) {
					$data['agent_address'] = (int) $interface['useip'] == INTERFACE_USE_IP
						? $interface['ip']
						: $interface['dns'];
					break;
				}
			}

			$data['containers_total'] = count($data['containers']);
			// Keep every container for client-side filtering, sorting and pagination.
		}

		$response = new CControllerResponseData($data);
		$response->setTitle(_('Containers'));

		$this->setResponse($response);
	}

	public static function filterDockerHosts(array $hosts): array {
		if (!$hosts) {
			return [];
		}

		$items = DockerCollector::items([
			'output' => ['hostid'],
			'hostids' => array_keys($hosts),
			'filter' => ['key_' => 'docker.containers.total'],
			'monitored' => true
		]);

		$docker_hostids = array_flip(array_column($items, 'hostid'));

		return array_intersect_key($hosts, $docker_hostids);
	}
}
