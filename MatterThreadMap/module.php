<?php

declare(strict_types=1);

require_once __DIR__ . '/libs/MatterValue.php';
require_once __DIR__ . '/libs/TopologyBuilder.php';
require_once __DIR__ . '/libs/Ingest.php';
require_once __DIR__ . '/libs/MatterAccess.php';
require_once __DIR__ . '/libs/DemoData.php';

/**
 * Matter Thread Map – Netzwerkkarte des Thread-Netzes als Kachel (HTML-SDK),
 * angelehnt an die Netzwerkkarte von Zigbee2MQTT.
 */
class MatterThreadMap extends IPSModule
{
    private const SOURCE_SYMCON = 0;
    private const SOURCE_OTBR = 1;
    private const SOURCE_BOTH = 2;
    private const SOURCE_DEMO = 9;

    private const STATUS_NO_READER = 201;
    private const STATUS_NO_DEVICES = 202;
    private const STATUS_OTBR_FAILED = 203;

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyInteger('Source', self::SOURCE_DEMO);
        $this->RegisterPropertyInteger('ConfiguratorID', 0);
        $this->RegisterPropertyString('ReadTemplate', '');
        $this->RegisterPropertyString('OtbrUrl', '');
        $this->RegisterPropertyBoolean('QuerySleepy', false);
        $this->RegisterPropertyInteger('UpdateInterval', 60);
        $this->RegisterPropertyString('Aliases', '[]');

        $this->RegisterAttributeString('Snapshot', '');
        $this->RegisterAttributeString('ExtCache', '{}');

        $this->RegisterTimer('Update', 0, 'MTM_UpdateMap($_IPS[\'TARGET\']);');

        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->SetTimerInterval('Update', max(0, $this->ReadPropertyInteger('UpdateInterval')) * 60 * 1000);
        $this->SetStatus(102);

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->RegisterOnceTimer('InitialUpdate', 'MTM_UpdateMap($_IPS[\'TARGET\']);');
        }
    }

    public function GetVisualizationTile(): string
    {
        $html = (string) file_get_contents(__DIR__ . '/module.html');
        $snapshot = $this->ReadAttributeString('Snapshot');

        return str_replace('/*SNAPSHOT*/null', $snapshot !== '' ? $snapshot : 'null', $html);
    }

    public function RequestAction($Ident, $Value): void
    {
        switch ($Ident) {
            case 'Refresh':
                // Lesen dauert – nicht im Aufruf der Visualisierung blockieren.
                $this->RegisterOnceTimer('ManualUpdate', 'MTM_UpdateMap($_IPS[\'TARGET\']);');
                $this->UpdateVisualizationValue(json_encode(['type' => 'progress', 'text' => 'Aktualisierung gestartet …']));
                break;
            case 'ShowFunctions':
                $this->showFunctions();
                break;
            case 'TestRead':
                $this->testRead((int) $Value);
                break;
            default:
                throw new Exception('Invalid Ident');
        }
    }

    /** Liest das Thread-Netz neu ein und aktualisiert die Kachel. */
    public function UpdateMap(): bool
    {
        $semaphore = 'MTM_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphore, 0)) {
            $this->SendDebug('UpdateMap', 'Läuft bereits', 0);

            return false;
        }
        try {
            $snapshot = $this->collect();
            $json = (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->WriteAttributeString('Snapshot', $json);
            $this->UpdateVisualizationValue(json_encode(['type' => 'snapshot', 'data' => $snapshot], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
            $this->SendDebug('UpdateMap', sprintf('%d Knoten, %d Verbindungen', $snapshot['stats']['nodes'], $snapshot['stats']['links']), 0);

            return true;
        } catch (Throwable $e) {
            $this->SendDebug('UpdateMap', $e->getMessage(), 0);
            $this->UpdateVisualizationValue(json_encode(['type' => 'error', 'text' => $e->getMessage()]));

            return false;
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }

    /** JSON der zuletzt erstellten Karte (für eigene Auswertungen). */
    public function GetSnapshot(): string
    {
        return $this->ReadAttributeString('Snapshot');
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $access = new MatterAccess($this->ReadPropertyString('ReadTemplate'));
        $status = $access->available()
            ? 'Lesefunktion: ' . $access->describe()
            : 'Keine Matter-Lesefunktion gefunden. Über „Matter-Funktionen anzeigen“ prüfen und ggf. eine Vorlage eintragen.';
        $setCaption = static function (array &$items) use (&$setCaption, $status): void {
            foreach ($items as &$item) {
                if (($item['name'] ?? '') === 'ReaderStatus') {
                    $item['caption'] = $status;
                }
                if (isset($item['items']) && is_array($item['items'])) {
                    $setCaption($item['items']);
                }
            }
        };
        $setCaption($form['elements']);

        return (string) json_encode($form);
    }

    /** @return array<string, mixed> */
    private function collect(): array
    {
        $source = $this->ReadPropertyInteger('Source');
        $aliases = $this->aliases();
        if ($source === self::SOURCE_DEMO) {
            $demo = DemoData::reports();
            $builder = new TopologyBuilder($aliases + $demo['aliases']);
            foreach ($demo['reports'] as $report) {
                Ingest::matterNode($builder, $report);
            }
            $snapshot = $builder->build();
            $snapshot['source'] = 'Demo-Daten';

            return $snapshot;
        }

        $builder = new TopologyBuilder($aliases);
        $status = 102;

        if ($source === self::SOURCE_OTBR || $source === self::SOURCE_BOTH) {
            try {
                Ingest::otbrDiagnostics($builder, $this->fetchOtbr());
            } catch (Throwable $e) {
                $builder->addError('OTBR: ' . $e->getMessage());
                $status = self::STATUS_OTBR_FAILED;
            }
        }
        if ($source === self::SOURCE_SYMCON || $source === self::SOURCE_BOTH) {
            $status = $this->collectSymcon($builder, $source === self::SOURCE_BOTH) ?? $status;
        }
        $this->SetStatus($status);

        $snapshot = $builder->build();
        $snapshot['source'] = ['Symcon Matter', 'OpenThread Border Router', 'OTBR + Symcon Matter'][$source] ?? '';

        return $snapshot;
    }

    /** Liest die Thread-Diagnose aller Matter-Geräte. Liefert einen Fehlerstatus oder null. */
    private function collectSymcon(TopologyBuilder $builder, bool $namesOnly): ?int
    {
        $access = new MatterAccess($this->ReadPropertyString('ReadTemplate'));
        if (!$access->available()) {
            $builder->addError('Keine Matter-Lesefunktion gefunden – siehe Instanzkonfiguration.');

            return self::STATUS_NO_READER;
        }
        [$controller, $nodes] = $this->matterNodes();
        if ($nodes === []) {
            $builder->addError('Kein Matter-Gerät im Konfigurator gefunden.');

            return self::STATUS_NO_DEVICES;
        }

        $cache = json_decode($this->ReadAttributeString('ExtCache'), true) ?: [];
        $querySleepy = $this->ReadPropertyBoolean('QuerySleepy');
        @set_time_limit(max(60, count($nodes) * 20));

        foreach ($nodes as $index => $node) {
            $this->UpdateVisualizationValue(json_encode(['type' => 'progress', 'text' => sprintf('Lese %d/%d: %s', $index + 1, count($nodes), $node['name'])]));
            $context = ['controller' => $controller, 'instance' => $node['instanceId'], 'node' => $node['nodeId']];
            $cacheKey = (string) $node['nodeId'];
            $report = [
                'nodeId'     => $node['nodeId'],
                'name'       => $node['instanceId'] > 0 && IPS_InstanceExists($node['instanceId']) ? IPS_GetName($node['instanceId']) : $node['name'],
                'product'    => $node['product'],
                'vendor'     => $node['vendor'],
                'instanceId' => $node['instanceId'],
                'sleepy'     => $node['icd'],
                'ext'        => $cache[$cacheKey] ?? null,
            ];
            if (($cache[$cacheKey] ?? null) === false) {
                continue; // bekanntermaßen kein Thread-Gerät (WLAN/Ethernet)
            }

            try {
                if ($report['ext'] === null) {
                    $interfaces = $access->read($context, 0, MatterAccess::CLUSTER_GENERAL_DIAGNOSTICS, 0x0000);
                    $this->SendDebug('NetworkInterfaces ' . $node['nodeId'], (string) json_encode($interfaces), 0);
                    if (MatterValue::hasNoThreadInterface($interfaces)) {
                        $cache[$cacheKey] = false;
                        continue;
                    }
                    $report['ext'] = MatterValue::threadHardwareAddress($interfaces);
                    if ($report['ext'] !== null) {
                        $cache[$cacheKey] = $report['ext'];
                    }
                }
                // Schlafende Geräte (ICD) nur auf Wunsch abfragen – ihre Verbindung kennt das Elternteil.
                if (!$namesOnly && (!$node['icd'] || $querySleepy)) {
                    foreach (['role' => 0x0001, 'neighbors' => 0x0007, 'routes' => 0x0008, 'channel' => 0x0000, 'networkName' => 0x0002, 'panId' => 0x0003, 'partitionId' => 0x0009, 'leaderRouterId' => 0x000D] as $field => $attribute) {
                        if (in_array($field, ['channel', 'networkName', 'panId', 'partitionId', 'leaderRouterId'], true) && $index > 0 && isset($network)) {
                            continue; // Netzdaten genügen einmal
                        }
                        try {
                            $report[$field] = $access->read($context, 0, MatterAccess::CLUSTER_THREAD_DIAGNOSTICS, $attribute);
                            $this->SendDebug($field . ' ' . $node['nodeId'], (string) json_encode($report[$field]), 0);
                        } catch (Throwable $e) {
                            if ($field === 'role') {
                                throw $e;
                            }
                        }
                    }
                    if (isset($report['networkName'])) {
                        $network = true;
                    }
                }
            } catch (Throwable $e) {
                $report['error'] = $e->getMessage();
                $this->SendDebug('Fehler ' . $node['nodeId'], $e->getMessage(), 0);
            }

            Ingest::matterNode($builder, $report);
        }
        $this->WriteAttributeString('ExtCache', (string) json_encode($cache));

        return null;
    }

    /** @return array{0: int, 1: list<array<string, mixed>>} Controller-ID und Geräte */
    private function matterNodes(): array
    {
        $configurators = $this->ReadPropertyInteger('ConfiguratorID') > 0
            ? [$this->ReadPropertyInteger('ConfiguratorID')]
            : IPS_GetInstanceListByModuleID(MatterAccess::GUID_CONFIGURATOR);
        $controllers = IPS_GetInstanceListByModuleID(MatterAccess::GUID_CONTROLLER);
        $nodes = [];
        $controller = $controllers[0] ?? 0;
        foreach ($configurators as $configurator) {
            if (!IPS_InstanceExists($configurator)) {
                continue;
            }
            $parent = IPS_GetInstance($configurator)['ConnectionID'] ?? 0;
            if ($parent > 0) {
                $controller = $parent;
            }
            $form = json_decode(IPS_GetConfigurationForm($configurator), true);
            if (is_array($form)) {
                $nodes = array_merge($nodes, MatterAccess::nodesFromConfiguratorForm($form));
            }
        }

        return [$controller, $nodes];
    }

    /** @return array<mixed> */
    private function fetchOtbr(): array
    {
        $url = rtrim(trim($this->ReadPropertyString('OtbrUrl')), '/');
        if ($url === '') {
            throw new RuntimeException('Keine OTBR-Adresse eingetragen');
        }
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://' . $url;
        }
        if (!str_ends_with($url, '/diagnostics')) {
            $url .= '/diagnostics';
        }
        $context = stream_context_create(['http' => ['timeout' => 30, 'header' => "Accept: application/json\r\n"]]);
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            throw new RuntimeException('Keine Antwort von ' . $url);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException('Antwort ist kein JSON');
        }
        $this->SendDebug('OTBR', $raw, 0);

        return $data;
    }

    /** @return array<string, array{name: string, borderRouter: bool}> */
    private function aliases(): array
    {
        $result = [];
        foreach (json_decode($this->ReadPropertyString('Aliases'), true) ?: [] as $row) {
            $ext = MatterValue::extAddress($row['Address'] ?? null);
            if ($ext !== null) {
                $result[$ext] = ['name' => (string) ($row['Name'] ?? ''), 'borderRouter' => (bool) ($row['BorderRouter'] ?? false)];
            }
        }

        return $result;
    }

    private function showFunctions(): void
    {
        $lines = [];
        foreach (MatterAccess::listFunctions() as $function) {
            $lines[] = $function['name'] . '(' . implode(', ', $function['params']) . ')';
        }
        $text = $lines === [] ? 'Keine MATTER_*-Funktionen registriert.' : implode("\n", $lines);
        $this->UpdateFormField('InfoText', 'caption', $text);
        $this->UpdateFormField('InfoPopup', 'visible', true);
    }

    private function testRead(int $nodeId): void
    {
        $access = new MatterAccess($this->ReadPropertyString('ReadTemplate'));
        if (!$access->available()) {
            $text = 'Keine Lesefunktion verfügbar.';
        } else {
            [$controller, $nodes] = $this->matterNodes();
            $node = null;
            foreach ($nodes as $candidate) {
                if ($nodeId === 0 || $candidate['nodeId'] === $nodeId) {
                    $node = $candidate;
                    break;
                }
            }
            if ($node === null) {
                $text = 'Node ' . $nodeId . ' nicht gefunden.';
            } else {
                $context = ['controller' => $controller, 'instance' => $node['instanceId'], 'node' => $node['nodeId']];
                $parts = ['Aufruf: ' . $access->describe(), 'Gerät: ' . $node['name'] . ' (Node ' . $node['nodeId'] . ')'];
                foreach (['NetworkInterfaces' => [0x0033, 0x0000], 'RoutingRole' => [0x0035, 0x0001], 'NeighborTable' => [0x0035, 0x0007]] as $label => [$cluster, $attribute]) {
                    try {
                        $parts[] = $label . ': ' . json_encode($access->read($context, 0, $cluster, $attribute), JSON_UNESCAPED_UNICODE);
                    } catch (Throwable $e) {
                        $parts[] = $label . ': FEHLER ' . $e->getMessage();
                    }
                }
                $text = implode("\n", $parts);
            }
        }
        $this->UpdateFormField('InfoText', 'caption', $text);
        $this->UpdateFormField('InfoPopup', 'visible', true);
    }
}
