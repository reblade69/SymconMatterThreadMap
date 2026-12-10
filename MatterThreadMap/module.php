<?php

declare(strict_types=1);

require_once __DIR__ . '/libs/MatterValue.php';
require_once __DIR__ . '/libs/TopologyBuilder.php';
require_once __DIR__ . '/libs/Ingest.php';
require_once __DIR__ . '/libs/MatterAccess.php';
require_once __DIR__ . '/libs/DemoData.php';
require_once __DIR__ . '/libs/ConnectionInfo.php';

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
    private const STATUS_NO_ANALYSIS = 204;

    /** Neuer Versuch bei Geräten ohne Antwort bzw. ohne Thread (Sekunden) */
    private const RETRY_FAILED = 1800;
    private const RETRY_NON_THREAD = 86400;
    /** Geräteliste aus dem Konfigurator so lange wiederverwenden (Sekunden) */
    private const NODE_LIST_TTL = 900;

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyInteger('Source', self::SOURCE_DEMO);
        $this->RegisterPropertyInteger('ConfiguratorID', 0);
        $this->RegisterPropertyString('ReadTemplate', '');
        $this->RegisterPropertyString('OtbrUrl', '');
        $this->RegisterPropertyBoolean('QuerySleepy', false);
        $this->RegisterPropertyInteger('UpdateInterval', 60);
        $this->RegisterPropertyInteger('PollInterval', 30);
        $this->RegisterPropertyInteger('SleepyHours', 6);
        $this->RegisterPropertyString('Aliases', '[]');

        $this->RegisterAttributeString('Snapshot', '');
        $this->RegisterAttributeString('ExtCache', '{}');
        $this->RegisterAttributeString('ConnCache', '{}');
        $this->RegisterAttributeString('NodeList', '{"ts":0,"nodes":[]}');
        $this->RegisterAttributeString('SnapTs', '0');

        $this->RegisterTimer('Update', 0, 'MTM_UpdateMap($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Poll', 0, 'MTM_PollNext($_IPS[\'TARGET\']);');

        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        if ($this->usesConnectionAnalysis()) {
            // Rundlauf: je Takt ein Gerät per „Verbindung analysieren“ lesen und die Karte neu zeichnen.
            $this->SetTimerInterval('Update', 0);
            $this->SetTimerInterval('Poll', max(10, $this->ReadPropertyInteger('PollInterval')) * 1000);
            $this->WriteAttributeString('NodeList', '{"ts":0,"nodes":[]}');
        } else {
            $this->SetTimerInterval('Poll', 0);
            $this->SetTimerInterval('Update', max(0, $this->ReadPropertyInteger('UpdateInterval')) * 60 * 1000);
        }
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
            case 'ResetCache':
                $this->ResetCache();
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
        if ($this->usesConnectionAnalysis()) {
            return $this->PollNext();
        }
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

    /**
     * Rundlauf-Takt: liest das am längsten nicht mehr gelesene Gerät per „Verbindung analysieren“
     * und zeichnet die Karte aus allen zwischengespeicherten Ergebnissen neu.
     */
    public function PollNext(): bool
    {
        $semaphore = 'MTM_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphore, 0)) {
            $this->SendDebug('PollNext', 'Läuft bereits', 0);

            return false;
        }
        try {
            $status = $this->pollOne();
            $this->SetStatus($status);
            $this->publish($this->connectionSnapshot());

            return $status === 102;
        } catch (Throwable $e) {
            $this->SendDebug('PollNext', $e->getMessage(), 0);
            $this->UpdateVisualizationValue(json_encode(['type' => 'error', 'text' => $e->getMessage()]));

            return false;
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }

    /** Zwischengespeicherte Ergebnisse von „Verbindung analysieren“ verwerfen. */
    public function ResetCache(): void
    {
        $this->WriteAttributeString('ConnCache', '{}');
        $this->WriteAttributeString('NodeList', '{"ts":0,"nodes":[]}');
        $this->publish($this->connectionSnapshot());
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
        $status = match (true) {
            $access->available()                             => 'Lesefunktion: ' . $access->describe(),
            function_exists('MATTER_UpdateConnectionInfo')   => 'Datenquelle: „Verbindung analysieren“ des Matter Konfigurators, Geräte werden reihum gelesen. ' . $this->pollSummary(),
            default                                          => 'Keine Matter-Lesefunktion gefunden. Über „Matter-Funktionen anzeigen“ prüfen und ggf. eine Vorlage eintragen.',
        };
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

    // ---------- Rundlauf über „Verbindung analysieren“ ----------

    private function usesConnectionAnalysis(): bool
    {
        return $this->ReadPropertyInteger('Source') === self::SOURCE_SYMCON
            && !(new MatterAccess($this->ReadPropertyString('ReadTemplate')))->available()
            && function_exists('MATTER_UpdateConnectionInfo');
    }

    /** @return array<string, array<string, mixed>> */
    private function connCache(): array
    {
        return json_decode($this->ReadAttributeString('ConnCache'), true) ?: [];
    }

    /** @return array{0: int, 1: list<array<string, mixed>>} Konfigurator und Geräte (zwischengespeichert) */
    private function connectionNodes(): array
    {
        $stored = json_decode($this->ReadAttributeString('NodeList'), true) ?: [];
        if (($stored['ts'] ?? 0) > time() - self::NODE_LIST_TTL && ($stored['nodes'] ?? []) !== [] && ($stored['configurator'] ?? 0) > 0) {
            return [(int) $stored['configurator'], $stored['nodes']];
        }
        $configurator = $this->ReadPropertyInteger('ConfiguratorID');
        if ($configurator <= 0 || !IPS_InstanceExists($configurator)) {
            $configurator = IPS_GetInstanceListByModuleID(MatterAccess::GUID_CONFIGURATOR)[0] ?? 0;
        }
        $nodes = [];
        if ($configurator > 0) {
            $form = json_decode(IPS_GetConfigurationForm($configurator), true);
            if (is_array($form)) {
                foreach (MatterAccess::nodesFromConfiguratorForm($form) as $node) {
                    $node['label'] = $node['instanceId'] > 0 && IPS_InstanceExists($node['instanceId']) ? IPS_GetName($node['instanceId']) : '';
                    if ($node['name'] === '') {
                        $node['name'] = $node['label'] !== '' ? $node['label'] : 'Node ' . $node['nodeId'];
                    }
                    $nodes[] = $node;
                }
            }
        }
        $this->WriteAttributeString('NodeList', (string) json_encode(['ts' => time(), 'configurator' => $configurator, 'nodes' => $nodes], JSON_UNESCAPED_UNICODE));

        return [$configurator, $nodes];
    }

    /** Liest ein fälliges Gerät. Liefert den Instanzstatus. */
    private function pollOne(): int
    {
        if (!function_exists('MATTER_UpdateConnectionInfo')) {
            return self::STATUS_NO_ANALYSIS;
        }
        [$configurator, $nodes] = $this->connectionNodes();
        if ($configurator === 0 || $nodes === []) {
            return self::STATUS_NO_DEVICES;
        }
        $cache = $this->connCache();
        $node = $this->nextDue($nodes, $cache);
        if ($node === null) {
            $this->SendDebug('PollNext', 'Kein Gerät fällig', 0);

            return 102;
        }

        $key = (string) $node['nodeId'];
        $entry = ($cache[$key] ?? []) + ['nodeId' => $node['nodeId']];
        $entry['name'] = $node['name'];
        $entry['label'] = $node['label'] ?? '';
        $entry['instanceId'] = $node['instanceId'];
        $entry['product'] = $node['product'];
        $entry['vendor'] = $node['vendor'];
        $entry['icd'] = $node['icd'];
        $entry['polled'] = time();

        $started = microtime(true);
        $fields = $this->analyse($configurator, (int) $node['nodeId']);
        $info = ConnectionInfo::parse($fields);
        $this->SendDebug('Node ' . $node['nodeId'], sprintf('%s: %.1f s, %s', $node['name'], microtime(true) - $started, json_encode($fields, JSON_UNESCAPED_UNICODE)), 0);

        if ($info === null) {
            $entry['failed'] = true;
            $entry['error'] = 'Keine Antwort bei der letzten Abfrage' . (!empty($entry['icd']) ? ' (Gerät schläft)' : '');
        } else {
            unset($entry['failed'], $entry['error']);
            $entry['info'] = $info;
            $entry['updated'] = time();
            $entry['nonThread'] = !ConnectionInfo::isThread($info);
            $entry['sleepy'] = !empty($node['icd']) || $info['role'] === TopologyBuilder::ROLE_SLEEPY;
        }
        $cache[$key] = $entry;

        // Geräte, die nicht mehr im Konfigurator stehen, vergessen.
        $current = array_flip(array_map(static fn(array $n): string => (string) $n['nodeId'], $nodes));
        $cache = array_intersect_key($cache, $current);
        $this->WriteAttributeString('ConnCache', (string) json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));

        return 102;
    }

    /**
     * Das am längsten nicht gelesene fällige Gerät. Batteriegeräte nur alle SleepyHours Stunden
     * (0 = nie), Geräte ohne Thread einmal am Tag, Geräte ohne Antwort nach 30 Minuten erneut.
     *
     * @param list<array<string, mixed>> $nodes
     * @param array<string, array<string, mixed>> $cache
     * @return array<string, mixed>|null
     */
    private function nextDue(array $nodes, array $cache): ?array
    {
        $now = time();
        $sleepyInterval = max(0, $this->ReadPropertyInteger('SleepyHours')) * 3600;
        $best = null;
        $bestScore = PHP_INT_MAX;
        foreach ($nodes as $node) {
            $entry = $cache[(string) $node['nodeId']] ?? null;
            $polled = (int) ($entry['polled'] ?? 0);
            $sleepy = !empty($node['icd']) || !empty($entry['sleepy']);
            if ($sleepy) {
                if ($sleepyInterval === 0 || ($polled > 0 && $now - $polled < $sleepyInterval)) {
                    continue;
                }
            } elseif (!empty($entry['nonThread'])) {
                if ($now - $polled < self::RETRY_NON_THREAD) {
                    continue;
                }
            } elseif (!empty($entry['failed']) && $now - $polled < self::RETRY_FAILED) {
                continue;
            }
            // Nie gelesene Netzgeräte zuerst, dann das älteste Ergebnis; Batteriegeräte hinten anstellen.
            $score = $polled + ($sleepy ? 600 : 0);
            if ($score < $bestScore) {
                $best = $node;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * Ruft „Verbindung analysieren“ auf und liest das Ergebnis aus den Formularfeld-Nachrichten.
     *
     * @return array<string, mixed>
     */
    private function analyse(int $configurator, int $nodeId): array
    {
        $timestamp = $this->snapshotTimestamp();
        try {
            MATTER_UpdateConnectionInfo($configurator, $nodeId);
        } catch (Throwable $e) {
            $this->SendDebug('Analyse ' . $nodeId, $e->getMessage(), 0);
        }
        $messages = [];
        $fields = [];
        $deadline = microtime(true) + 5;
        $lastChange = microtime(true);
        while (true) {
            [$changes, $timestamp] = $this->snapshotChanges($timestamp);
            if ($changes !== []) {
                $messages = array_merge($messages, $changes);
                $collected = ConnectionInfo::collectFields($messages, $configurator);
                if (count($collected) !== count($fields)) {
                    $lastChange = microtime(true);
                }
                $fields = $collected;
            }
            if (isset($fields['ConnectionNeighborList']) || microtime(true) > $deadline
                || ($fields !== [] && microtime(true) - $lastChange > 1.5)) {
                break;
            }
            IPS_Sleep(250);
        }
        $this->WriteAttributeString('SnapTs', (string) $timestamp);

        return $fields;
    }

    /** Zeitstempel des Nachrichtenpuffers auf „jetzt“ bringen (alte Nachrichten überspringen). */
    private function snapshotTimestamp(): float
    {
        $timestamp = (float) $this->ReadAttributeString('SnapTs');
        if ($timestamp > 0) {
            [, $timestamp, $ok] = $this->snapshotChanges($timestamp) + [2 => true];
            if ($ok) {
                return $timestamp;
            }
        }
        $snapshot = json_decode(IPS_GetSnapshot(), true);

        return (float) ($snapshot['timestamp'] ?? 0);
    }

    /** @return array{0: list<array<string, mixed>>, 1: float, 2: bool} Nachrichten, neuer Zeitstempel, gültig */
    private function snapshotChanges(float $timestamp): array
    {
        try {
            // Ist der Zeitstempel älter als der Nachrichtenpuffer, meldet Symcon eine Warnung. Das ist hier erwartet:
            // snapshotTimestamp() holt dann einen frischen Zeitstempel. Darum die Warnung unterdrücken.
            $changes = json_decode((string) @IPS_GetSnapshotChanges($timestamp), true);
        } catch (Throwable $e) {
            return [[], $timestamp, false];
        }
        if (!is_array($changes)) {
            return [[], $timestamp, false];
        }
        foreach ($changes as $change) {
            $timestamp = max($timestamp, (float) ($change['TimeStamp'] ?? 0));
        }

        return [$changes, $timestamp, true];
    }

    /** @return array<string, mixed> */
    private function connectionSnapshot(): array
    {
        $builder = new TopologyBuilder($this->aliases());
        $cache = $this->connCache();
        $stored = json_decode($this->ReadAttributeString('NodeList'), true) ?: [];
        $known = $stored['nodes'] ?? [];
        // Netzgeräte gelten als veraltet, wenn sie drei Rundläufe lang nicht gelesen wurden (mind. 1 h).
        $thread = array_filter($cache, static fn(array $e): bool => empty($e['nonThread']) && empty($e['sleepy']));
        $cycle = max(1, count($thread)) * max(10, $this->ReadPropertyInteger('PollInterval'));
        ConnectionInfo::ingest($builder, array_values($cache), max(3600, 3 * $cycle), null, $known);
        $snapshot = $builder->build();
        $snapshot['source'] = 'Symcon Matter · Verbindung analysieren';
        $snapshot['progress'] = $this->pollCounts($cache, $stored['nodes'] ?? []);
        if ($snapshot['progress']['pending'] > 0) {
            $snapshot['errors'][] = sprintf('Erster Rundlauf: %d von %d Geräten gelesen, die Karte füllt sich alle %d s weiter.',
                $snapshot['progress']['done'], $snapshot['progress']['done'] + $snapshot['progress']['pending'], max(10, $this->ReadPropertyInteger('PollInterval')));
        }

        return $snapshot;
    }

    /**
     * @param array<string, array<string, mixed>> $cache
     * @param list<array<string, mixed>> $nodes
     * @return array<string, int>
     */
    private function pollCounts(array $cache, array $nodes): array
    {
        $counts = ['done' => 0, 'pending' => 0, 'nonThread' => 0, 'noAnswer' => 0];
        $sleepyNever = $this->ReadPropertyInteger('SleepyHours') <= 0;
        foreach ($nodes as $node) {
            $entry = $cache[(string) $node['nodeId']] ?? null;
            if ($entry === null) {
                if (!(!empty($node['icd']) && $sleepyNever)) {
                    $counts['pending']++;
                }
            } elseif (!empty($entry['nonThread'])) {
                $counts['nonThread']++;
            } elseif (!isset($entry['info'])) {
                $counts['noAnswer']++;
            } else {
                $counts['done']++;
            }
        }

        return $counts;
    }

    private function pollSummary(): string
    {
        $stored = json_decode($this->ReadAttributeString('NodeList'), true) ?: [];
        $c = $this->pollCounts($this->connCache(), $stored['nodes'] ?? []);

        return sprintf('Stand: %d Thread-Geräte gelesen, %d offen, %d ohne Antwort, %d nicht über Thread.', $c['done'], $c['pending'], $c['noAnswer'], $c['nonThread']);
    }

    /** @param array<string, mixed> $snapshot */
    private function publish(array $snapshot): void
    {
        $json = (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $this->WriteAttributeString('Snapshot', $json);
        $this->UpdateVisualizationValue(json_encode(['type' => 'snapshot', 'data' => $snapshot], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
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
