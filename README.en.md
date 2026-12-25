# SymconMatterThreadMap

> [!CAUTION]
> **Always back up your Symcon system before installing!**

[Deutsch](README.md) | **English**

> [!NOTE]
> **Status: beta – live data from Symcon Matter works as of version 0.2.**
>
> Symcon does not hand the Thread neighbor tables to PHP directly. The module therefore uses
> **"Analyze connection"** of the Matter configurator and reads its result. One query takes
> 6–16 s per device, so devices are read **one after another** (default: one device every 30 s)
> and the map is redrawn after each device. A full round takes 10–20 minutes depending on the
> network size. Tested with Symcon 9.1 and Aqara hubs as border routers.

IP-Symcon module that shows the Thread network of your Matter devices as an interactive network map in the
tile visualization – modelled on the network map of Zigbee2MQTT.

![Network map](docs/karte.png)

## Contents

1. [Features](#features)
2. [Requirements](#requirements)
3. [Installation](#installation)
4. [Setup](#setup)
5. [Data sources](#data-sources)
6. [Read function for Symcon Matter](#read-function-for-symcon-matter)
7. [Limitations](#limitations)
8. [PHP command reference](#php-command-reference)
9. [Tests](#tests)
10. [Changelog](#changelog)
11. [Origin](#origin)
12. [Disclaimer](#disclaimer)

## Features

- **Labels with Symcon names:** every node shows the name of its Symcon instance with the object ID below it (e.g. `#29823`), so devices with the same name can be told apart.
- **Nodes by Thread role:** leader (hexagon), router, REED (router-eligible), end device, sleepy end device (dashed).
- **Border routers** carry a "BR" badge. Foreign nodes (HomePod, DIRIGERA, Nest …) are shown in italics and hollow.
- **Links coloured by link quality** (LQI 0–3): router links solid, parent–child links dashed.
- **Interaction:** zoom (mouse wheel / pinch), pan, drag nodes. Double-click releases pinned nodes.
- **Details on click:** role, instance ID, time of the last query, RLOC16, router ID, extended address, node ID and every link with LQI and RSSI.
- **Toggles** for end devices and LQI/RSSI labels, **Refresh** button right in the tile.
- **Header** with network name, channel, PAN ID, number of routers/end devices and weak links.
- **Automatic refresh** at a configurable interval.
- Adapts to light and dark themes.

![Details](docs/details.png)

## Requirements

- IP-Symcon 8.2 or newer with Matter support (Linux, SymBox or Docker with host networking; Matter does not run on Windows).
- Matter devices on Thread, added through the **Matter Configurator**.
- Tile visualization.

## Installation

> **Important:** Back up your Symcon system before installing.

### Via Module Control (recommended)

1. In the Symcon console, open **Core Instances → Module Control**.
2. Click **Add** and enter the following URL:

   ```
   https://github.com/reblade69/SymconMatterThreadMap.git
   ```

3. Confirm. The module is loaded.

For later updates, use the **Update** button next to the "Matter Thread Map" entry in Module Control. Afterwards open the instance once and click **Apply**, and reload the tile visualization in your browser.

### Manually on the SymBox / server

Copy the repository to `/var/lib/symcon/modules/` so that `library.json` is directly inside the `SymconMatterThreadMap` folder, then restart Symcon:

```bash
sudo mkdir -p /var/lib/symcon/modules
sudo git clone https://github.com/reblade69/SymconMatterThreadMap.git /var/lib/symcon/modules/SymconMatterThreadMap
sudo systemctl restart symcon
```

## Setup

1. In the object tree choose **Add instance → Matter Thread Map**.
2. The instance starts with **demo data** so you can see the map right away.
3. Add the instance as a tile in the tile visualization (large or full screen works best).
4. Set **Data source** to "Symcon Matter" and click **Apply**.
5. The map now fills itself: one device is read every 30 s. Set the pace and the interval for battery devices in the **Symcon Matter** section.

Foreign Thread nodes first appear as "Thread 0x…". Under **Names for foreign Thread nodes** you can give them a name by their extended address (shown in the detail view) and mark them as border routers.

## Data sources

| Source | Where the map comes from |
|---|---|
| Symcon Matter (analyze connection) | Without a read function (default on Symcon 9.1): the module calls `MATTER_UpdateConnectionInfo` on the configurator and reads the result fields (role, network, channel, parent, neighbors with dBm and quality) via `IPS_GetSnapshotChanges`. One device per cycle; battery devices only every 6 h by default. |
| Symcon Matter (read function) | When a read function is configured: every Matter device is queried via the *Thread Network Diagnostics* cluster (0x0035): role, neighbor table, route table. Its own Thread address comes from *General Diagnostics* (0x0033). |
| OpenThread Border Router | `GET http://<otbr>:8081/diagnostics` returns the view of the whole network, including foreign routers. Only with your own OTBR, not with HomePod, Nest or DIRIGERA. |
| OTBR + Symcon Matter | Topology from the OTBR, names of Matter devices from Symcon. |
| Demo data | A made-up network to try things out. |

## Read function for Symcon Matter

Symcon does not yet document a public PHP function for reading arbitrary Matter attributes. The module therefore searches all registered `MATTER_*` functions for a read function (name containing "Read" and "Attribute") and maps the parameters by their names.

If none is found, the instance configuration says so. Then:

1. Click **Show Matter functions**. It lists every `MATTER_*` function of your Symcon version with its parameters.
2. Enter the matching function as a template, e.g.

   ```
   MATTER_ReadAttribute({controller}, {node}, {endpoint}, {cluster}, {attribute})
   ```

   Placeholders: `{controller}` (Matter controller), `{instance}` (device instance), `{node}`, `{endpoint}`, `{cluster}`, `{attribute}`. Fixed numbers and `'text'` are allowed.
3. Use **Node ID** and **Test read** to check what comes back (interfaces, role, neighbor table).

Return values as arrays or JSON text, with field names or field IDs, and addresses as numbers, hex or Base64 are all recognised.

## Limitations

- The map only shows links that a queried device reports. Links **between two foreign routers** (e.g. HomePod ↔ HomePod) are only visible with the OTBR source.
- Sleepy devices (ICD) are not queried by default to save battery. Their parent reports the link; the module matches the name via the Thread address read once.
- LQI is the Thread link quality 0–3 (3 = very good), RSSI is in dBm.
- **Analyze connection:** the neighbor list only contains names. When several devices share a name (e.g. several "Aqara Wall Outlet H2 UK"), the module assigns the name to the device that reports the asking device as its neighbor in return. If that fails, a placeholder "Name (?)" appears until the matching devices have been read. For end devices the map shows the parent as the connection and other routers in range as dotted lines ("In range"). Battery devices often do not answer because they sleep; their last state stays visible.
- Every query creates radio traffic in the Thread network. A cycle shorter than 30 s is not recommended.

## PHP command reference

```php
MTM_UpdateMap(int $InstanceID): bool      // read the network again
MTM_PollNext(int $InstanceID): bool       // read one device via "Analyze connection" and redraw the map
MTM_ResetCache(int $InstanceID): void     // discard stored connection data
MTM_GetSnapshot(int $InstanceID): string  // latest map as JSON (nodes, links, statistics)
```

## Tests

```bash
php tests/run.php                                                   # logic, without Symcon
git clone https://github.com/symcon/SymconStubs.git tests/stubs
php tests/ModuleTest.php                                            # module against the Symcon stubs
```

## Changelog

### 0.2.2
- Children are detected: Symcon reports them as "Nutzt dieses Gerät als Router" (uses this device as router). Previously they only showed as "in range".
- Parents that share a name (e.g. many "Aqara Wall Outlet H2 UK") are matched by the plug's child report instead of the name alone. A placeholder "Name (?)" only remains while no plug reports the device as its child.

### 0.2.1
- Nodes show the Symcon name with the object ID below it (e.g. #29823). The original Matter name is no longer shown. Preview images updated.

### 0.2
- **Live data from Symcon Matter:** new data source via "Analyze connection" of the Matter configurator, no read function needed.
- Round robin: one device per cycle (default 30 s), battery devices every 6 h (configurable, 0 = never), non-Thread devices once a day.
- Map shows parent, border routers and routers in range (dotted); detail view shows when a device was last read.
- The map no longer jumps during ongoing updates.

### 0.1
- Note: live data from Symcon Matter is waiting for a read function from Symcon (see status above).
- First version: tile with network map, data sources Symcon Matter, OpenThread Border Router and demo.

## Origin

This module was developed by Reblade together with **Claude** (AI assistant by Anthropic).
Concept, testing on a real system and release are Reblade's; large parts of the code and documentation
were written by Claude.

## Disclaimer

Use this module **at your own risk**. The software is provided "as is", **without warranty of any
kind**, express or implied, including but not limited to the warranties of merchantability, fitness
for a particular purpose and non-infringement.

To the extent permitted by law, the authors accept **no liability** for any damage arising from the
use of, or inability to use, this module – such as crashes, malfunctions or data loss in IP-Symcon, or
disruptions of devices or the Matter/Thread network. Please back up your Symcon installation before
installing.

This is not an official product of Symcon GmbH, Anthropic or any device manufacturer. All trademarks
belong to their respective owners.
