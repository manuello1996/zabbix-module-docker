# Container Monitoring for Zabbix

A frontend module for viewing Docker and Podman nodes, containers, problems and storage data collected by Zabbix agent 2. Module pages read data through the Zabbix API using the logged-in user's permissions.

Open **Monitoring > Containers** for the node overview. The Containers menu stays selected on the overview, node detail and cleanup pages.

## Features

- **Node overview:** container totals, interface availability, problem severity badges and host tags. Filter by host group, host name or inventory notes, tags, container state and problems. Filters are saved per user. The overview refreshes according to the user's Zabbix refresh interval when Auto-refresh is enabled. Overview and cleanup URLs also include the displayed filters so they can be shared.
- **Node detail:** container state, health, uptime, CPU, memory and network rates; CPU and memory sparklines cover the last 24 hours. Search names and notes, filter state and health, and sort name, CPU or memory across all containers on the selected node. Choose 10, 25, 50 or 100 rows per page and show or hide optional columns. Page size, sorting and visible columns are saved per user in Zabbix `CProfile`. Shared links preserve the host, host groups, active tab, search, state/health filters, chart range and table settings; opening a link does not save its table settings as your defaults.
- **Container details:** a popup with CPU, memory and network charts, labels, ports and mounts. The native time selector controls chart ranges.
- **Host panels:** Containers, Compose, Problems, Graphs, Images, Volumes, Mounts, Networks and Node info, including host inventory. Problems are split by container template origin. Compose projects use `com.docker.compose.project` or `io.podman.compose.project` labels.
- **Cleanup overview:** an on-demand summary of potential unused images, stopped containers, unused volumes and estimated reclaimable storage, sorted by host. This page reads retained monitoring data and never runs prune or removal commands. See the limitations below.
- **Image CSV export:** images with a collected creation timestamp older than the configured image-age threshold (365 days by default), with Team, Host, Notes, Image, Date and Used by containers columns. Usage lists container names separated by commas, including stopped containers, or `NOT IN USE` when no containers reference the image. Missing, stale or invalid usage data is marked `UNKNOWN`. Matching uses exact image IDs when available, otherwise image references. The Team column is currently blank. The export covers accessible monitored image items independently of the overview filters.
- **Host integration:** Containers links replace Web links for qualifying hosts in host lists, host popups and global search. Qualification requires the container-total item and a linked template whose visible name contains `Docker by Zabbix agent 2` or `Podman by Zabbix agent 2`. Global container search matches names and description items and can open a container popup directly.
- **Themes:** styles for the Zabbix blue and dark themes, with visible focus styles and reduced-motion support. Sort controls support Enter and Space; host tabs currently require pointer activation.

The detail page does not automatically refresh its container metrics. Reload it to obtain a new snapshot. Secondary panels load on demand; some remain cached until the page is reloaded. Freshness strips show the collected timestamps and configured item intervals.

## Requirements and compatibility

The module targets Zabbix 7.0 and 8.0. Local runtime checks have been performed with Zabbix frontend 7.0.22 and PHP 8.3; these checks do not establish compatibility with every frontend or PHP release.

| Component | Requirement |
| --- | --- |
| Zabbix frontend | Module support and access to the monitored hosts |
| Zabbix agent 2 | Docker plugin with socket access or Podman via local `web.page.get` items |
| Host template | Docker by Zabbix agent 2 or LXP - Podman by Zabbix agent 2 |
| Additional Docker panels | Import the [bundled template](templates/docker_by_zabbix_agent_2.yaml) |
| Docker labels and Compose metadata | Install the [labels UserParameter](agent2/docker-labels.conf) |

Module entry pages require permission to view Monitoring > Latest data. Problems and Graphs panels additionally check their corresponding Monitoring permissions. Zabbix API permissions restrict accessible host data.

Sparklines use a fixed 0–100% scale. Memory history is shown as a percentage of
node memory; without a known node memory capacity, its sparkline shows no
history. Values above 100% reach the top edge while tooltips retain the actual
percentage.

The nodes page uses the shared **Auto-refresh** checkbox, off by default. Enable
it to refresh at your Zabbix refresh interval (minimum 10 seconds; 60 seconds if
disabled in preferences), or use **Refresh** manually. Polling pauses for hidden
pages and open Zabbix popups, retains filters/sorting/page, and keeps the last
results if a refresh fails.

## Installation

1. Place this repository in a directory under the Zabbix frontend's `modules` directory, for example `/usr/share/zabbix/modules/monitor_docker`. The folder name does not have to match the manifest ID.
2. Ensure the frontend's web server user can read the module files.
3. In **Administration > General > Modules**, select **Scan directory**, locate **Container Monitoring**, and enable it.
4. For Docker, configure Zabbix agent 2 on each Docker node with access to `/var/run/docker.sock`, and link the **Docker by Zabbix agent 2** template to the host.
5. For Docker, import the [bundled template](templates/docker_by_zabbix_agent_2.yaml) through **Data collection > Templates > Import** for the extra datasets described below. The export uses the Zabbix 7.0 template format.
6. For Podman, import and link **LXP - Podman by Zabbix agent 2** using your own template export. The Podman template is distributed separately. Use the local Podman API and the template port and version macros. Keep the API bound to loopback. The template collects labels directly without the Docker UserParameter.
7. Open **Monitoring > Containers** after collection starts. The overview and detail page identify nodes through monitored `docker.containers.total` or `podman.containers.total` items. Use one runtime per Zabbix host because metrics are grouped by host and container name.

The Docker item examples below also apply to corresponding `podman.*` and `lxp.podman.*` items. Metrics absent from the Podman template, such as CPU throttling and network drop counts, remain unavailable.

### Container labels and Compose metadata

Copy [agent2/docker-labels.conf](agent2/docker-labels.conf) into the agent 2 include directory. Ensure `curl` is installed and the agent user can access `/var/run/docker.sock`, then restart or reload the agent configuration using your deployment's normal procedure.

The UserParameter requests `/containers/json?all=true` from the local Docker API. Its raw response is not retained. A dependent item keeps container identity, image, state and labels. Mount the configuration file and provide `curl` inside the agent container if using a containerized agent.

### Example agent container

Use an agent image version compatible with your Zabbix deployment:

```yaml
services:
  zabbix-agent2:
    image: zabbix/zabbix-agent2:7.0-ubuntu-latest
    hostname: docker-host-01
    user: root
    environment:
      ZBX_HOSTNAME: docker-host-01
      ZBX_SERVER_HOST: zabbix-server
    volumes:
      - /var/run/docker.sock:/var/run/docker.sock:ro
    ports:
      - "10050:10050"
```

Set `ZBX_HOSTNAME` to the technical host name registered in Zabbix and `ZBX_SERVER_HOST` to your server or proxy address. This example provides Docker plugin access; it does not install the labels UserParameter.

## Collected datasets

The bundled template extends the stock Docker template with compact retained data for the module.

| Item | Purpose | History / unchanged-value heartbeat |
| --- | --- | --- |
| `docker.containers.mounts` | Container mounts | 1 day / 1 hour |
| `docker.containers.ports` | Published ports | 1 day / 1 hour |
| `docker.containers.image_usage` | Container-to-image matching | 1 day / 1 hour |
| `docker.containers.labels` | Labels and Compose metadata | 1 day / 1 hour |
| `docker.volumes.raw` | Volume details | 7 days / 1 hour |
| `docker.container_info.networks["{#NAME}"]` | Network memberships | 7 days / 1 hour |
| `docker.container_info.image_id["{#NAME}"]` | Exact container image ID | Template/default history / 1 day |

The stock `docker.containers`, `docker.images` and `docker.data_usage` master responses are not retained in the bundled template. The module uses retained dependent items where available. Container-to-image matching falls back to image references when exact IDs are unavailable. Freshness checks use Zabbix's configured history display period, so retained but older values may not appear.

## Old-image threshold

Define the global, text macro `{$DOKCER.IMAGE.OLD}` in **Administration > General > Macros** to change when an image is considered old. The spelling `DOKCER` is intentional here and must match exactly.

For example, set `{$DOKCER.IMAGE.OLD}` to `90d` to use 90 days instead of 365. The threshold applies consistently to red Created dates in the Images tab, its tooltip and legend, and the overview's CSV export label, exported rows and filename.

The value is a positive Zabbix time duration, for example `90d`, `12w` or `48h`. A number without a suffix means seconds. Host and template macros do not override this global setting. An absent, empty, invalid, non-positive, secret or vault macro falls back to **365 days**. Images exactly at the cutoff are excluded; only older creation timestamps qualify. Reload the overview to refresh its export label after changing the macro.

## Cleanup limitations

Cleanup candidates are estimates from stored snapshots. Image sizes can include shared layers, so their sum is not a guarantee of recoverable disk space.

Only an explicit volume reference count of zero qualifies a volume as unused. Missing and negative counts appear as unknown. If raw image usage is incomplete, the module checks retained container and image items. Unmatched container IDs prevent the retained snapshot from being used to estimate unused images.

A host with no confirmed candidates is omitted from the table. Its absence does not establish that it is clean. The module never removes resources.

## Optional custom items and inventory

| Custom item | Display |
| --- | --- |
| `lxp.docker.sum_healthy` | Healthy container count |
| `lxp.docker.sum_unhealthy` | Unhealthy container count and overview filter |
| `lxp.docker.compose_version` | Compose version in Node info |

Node info also displays standard Zabbix host inventory. To populate it from Docker facts, enable **Automatic** inventory on the host and assign `inventory_link` fields to the relevant template items:

| Item | Inventory field |
| --- | --- |
| `docker.os_type` | Type |
| `docker.name` | Name |
| `docker.operating_system` | OS |
| `docker.kernel_version` | OS (Full details) |
| `docker.server_version` | Software |
| `docker.architecture` | HW architecture |

## Repository layout and validation

| Path | Contents |
| --- | --- |
| `Module.php`, `manifest.json` | Menu aliases, time-selector registration and action definitions |
| `actions/` | Page, panel, popup, export and integration controllers |
| `includes/` | Metric collection and display formatting |
| `views/` | Page markup and page-specific JavaScript |
| `assets/` | Themes, global integration JavaScript and images |
| `templates/` | Extended Docker template |
| `agent2/` | Labels UserParameter |
| `tests/` | Standalone regression checks |

Run the container metrics and cleanup checks from a source checkout with PHP.

```sh
php tools/test_container_metrics.php
```

The checks cover Docker and Podman item mapping, history IDs, collection intervals and cleanup with incomplete data. They use API fixtures and do not need a Zabbix database.

## Screenshots

![Docker node overview](https://github.com/user-attachments/assets/fb54ddc0-2fbb-4711-8570-47dc40b68bc2)
![Docker node detail](https://github.com/user-attachments/assets/7c9f647e-46e0-4425-b9dc-f9a5bd10a28f)
![Docker module panel](https://github.com/user-attachments/assets/35852994-8a98-459e-8fd5-3a50bb2da1bd)

## Uninstall

Disable **Container Monitoring** in **Administration > General > Modules**, then remove its directory from the frontend's `modules` directory.

Developed by Manuel Pesenti.

## Shared components and local releases

This module bundles its own copy of `zabbix-module-common`. Installation needs no
other module, shared repository, Composer or npm. Shared grouping, tab search controls, styles and
formatting helpers are generated with this module's own namespace and CSS prefix.

For development, keep `zabbix-module-common` alongside this repository. Edit common
sources there, then run `.\release.ps1 -SyncOnly` here. `common.config.json` defines
this module's prefixes; `common.lock.json` records the exact source revision and
bundled file hashes. Do not edit generated files directly.

From this module directory, publish a standalone version with Git and Python 3.10+
installed and Git push access to the existing `origin`:

```powershell
.\release.ps1 -Version <new-module-version> -LocalOnly
.\release.ps1 -Version <new-module-version>
```

Replace `<new-module-version>` with a numeric version such as `1.4.0`. The first
command updates local files and creates `dist/<module-id>-<version>.zip` without
committing or pushing. The second imports committed common sources, builds the
ZIP, commits **all nonignored changes in this module**, creates `v<version>` and
atomically pushes the current branch and tag to `origin`. Review your changes
before running it. The ZIP includes all runtime dependencies and excludes release
tools, Git metadata and developer fixtures.

Add `-GitHubRelease` to also create a GitHub Release and attach the ZIP; this option
requires GitHub CLI and `gh auth login`. Normal Git pushes need no GitHub CLI.
There is no GitHub Actions dependency.

Common sources must be committed before publishing. If the common repository is
absent, the script uses the verified bundled version. Use `-UseBundled` to select
it explicitly, or `-CommonPath C:\path\to\zabbix-module-common` for another layout.
Python is also supported: `python tools/release.py <version>` (add `--local-only`
for a local build, `--sync-only` to only synchronize, or `--github-release` to
attach the ZIP). No script in a deployed module accesses the common repository.
