<?php

declare(strict_types=1);

/**
 * Übersetzt die Rohdaten der Quellen in Beobachtungen für den TopologyBuilder.
 */
class Ingest
{
    /**
     * Ein Matter-Knoten mit seinen Thread-Diagnosedaten.
     *
     * @param array<string, mixed> $report nodeId, name, product, vendor, instanceId, ext,
     *                                     role (RoutingRoleEnum), neighbors (Rohwert 0x0035/0x0007),
     *                                     routes (Rohwert 0x0035/0x0008), channel, networkName, panId,
     *                                     extendedPanId, partitionId, leaderRouterId, sleepy, error
     */
    public static function matterNode(TopologyBuilder $builder, array $report): void
    {
        $ext = MatterValue::extAddress($report['ext'] ?? null);
        $neighbors = MatterValue::structList($report['neighbors'] ?? null, MatterValue::NEIGHBOR_FIELDS);
        $routes = MatterValue::structList($report['routes'] ?? null, MatterValue::ROUTE_FIELDS);
        $role = TopologyBuilder::roleFromMatter(MatterValue::int($report['role'] ?? null));
        if ($role === TopologyBuilder::ROLE_UNKNOWN && !empty($report['sleepy'])) {
            $role = TopologyBuilder::ROLE_SLEEPY;
        }

        $builder->setNetwork([
            'name'           => MatterValue::text($report['networkName'] ?? null),
            'channel'        => MatterValue::int($report['channel'] ?? null),
            'panId'          => self::hex4(MatterValue::int($report['panId'] ?? null)),
            'extendedPanId'  => MatterValue::extAddress($report['extendedPanId'] ?? null),
            'partitionId'    => MatterValue::int($report['partitionId'] ?? null),
            'leaderRouterId' => MatterValue::int($report['leaderRouterId'] ?? null),
        ]);

        if ($ext === null) {
            // Ohne eigene Adresse lässt sich der Knoten nicht verorten – bleibt als Fehler sichtbar.
            $builder->addError(sprintf('%s (Node %s): keine Thread-Adresse lesbar%s', $report['name'] ?? '?', $report['nodeId'] ?? '?', isset($report['error']) ? ' – ' . $report['error'] : ''));

            return;
        }

        $self = $builder->addNode($ext, [
            'origin'        => 'matter',
            'authoritative' => true,
            'name'          => $report['name'] ?? null,
            'product'       => $report['product'] ?? null,
            'vendor'        => $report['vendor'] ?? null,
            'nodeId'        => $report['nodeId'] ?? null,
            'instanceId'    => $report['instanceId'] ?? null,
            'role'          => $role,
            'sleepy'        => !empty($report['sleepy']) ? true : null,
            'error'         => $report['error'] ?? null,
            'updated'       => $report['updated'] ?? null,
        ]);
        if ($self === null) {
            return;
        }
        $selfIsRouter = in_array($role, [TopologyBuilder::ROLE_ROUTER, TopologyBuilder::ROLE_LEADER], true);

        foreach ($neighbors as $neighbor) {
            $nExt = MatterValue::extAddress($neighbor['ExtAddress'] ?? null);
            $rloc = MatterValue::int($neighbor['Rloc16'] ?? null);
            $isChild = MatterValue::bool($neighbor['IsChild'] ?? null) ?? false;
            $rxOn = MatterValue::bool($neighbor['RxOnWhenIdle'] ?? null);
            $ftd = MatterValue::bool($neighbor['FullThreadDevice'] ?? null);

            $nRole = TopologyBuilder::ROLE_UNKNOWN;
            if ($rloc !== null && TopologyBuilder::isRouterRloc($rloc)) {
                $nRole = TopologyBuilder::ROLE_ROUTER;
            } elseif ($isChild || ($rloc !== null && !TopologyBuilder::isRouterRloc($rloc))) {
                $nRole = $rxOn === false ? TopologyBuilder::ROLE_SLEEPY : TopologyBuilder::ROLE_END_DEVICE;
            }
            $other = $builder->addNode($nExt, [
                'rloc16' => $rloc,
                'role'   => $nRole,
                'sleepy' => $rxOn === false ? true : null,
                'ftd'    => $ftd,
            ]);
            if ($other === null) {
                continue;
            }

            $metrics = [
                'lqi'      => MatterValue::int($neighbor['LQI'] ?? null),
                'rssi'     => MatterValue::int($neighbor['AverageRssi'] ?? null),
                'lastRssi' => MatterValue::int($neighbor['LastRssi'] ?? null),
                'age'      => MatterValue::int($neighbor['Age'] ?? null),
            ];
            if ($isChild) {
                $builder->addLink($self, $other, 'child', $metrics, $self);
            } elseif (!$selfIsRouter) {
                // Endgerät oder REED: sein Nachbar ist das Elternteil.
                $builder->addLink($self, $other, 'child', $metrics, $other);
            } elseif ($nRole === TopologyBuilder::ROLE_ROUTER) {
                $builder->addLink($self, $other, 'router', $metrics);
            } else {
                $builder->addLink($self, $other, 'child', $metrics);
            }
        }

        foreach ($routes as $route) {
            if (!(MatterValue::bool($route['LinkEstablished'] ?? null) ?? false)) {
                continue;
            }
            $rExt = MatterValue::extAddress($route['ExtAddress'] ?? null);
            $rloc = MatterValue::int($route['Rloc16'] ?? null);
            $other = $builder->addNode($rExt, ['rloc16' => $rloc, 'role' => TopologyBuilder::ROLE_ROUTER]);
            if ($other !== null) {
                $builder->addLink($self, $other, 'router', [
                    'lqi'    => MatterValue::int($route['LQIIn'] ?? null),
                    'lqiOut' => MatterValue::int($route['LQIOut'] ?? null),
                    'age'    => MatterValue::int($route['Age'] ?? null),
                ]);
            }
        }

        // Eigene RLOC16 kennt der Knoten nur indirekt; Router-ID aus der Routentabelle
        // eines Nachbarn genügt dafür nicht. Kommt über die Nachbartabellen anderer Knoten.
    }

    /**
     * Antwort von GET <otbr>/diagnostics (OpenThread Border Router REST-API).
     *
     * @param array<mixed> $diagnostics
     */
    public static function otbrDiagnostics(TopologyBuilder $builder, array $diagnostics): void
    {
        // Erst alle antwortenden Knoten anlegen, damit Kanten beide Enden finden.
        $byRloc = [];
        foreach ($diagnostics as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $ext = MatterValue::extAddress($entry['ExtAddress'] ?? null);
            $rloc = MatterValue::int($entry['Rloc16'] ?? null);
            $mode = is_array($entry['Mode'] ?? null) ? $entry['Mode'] : [];
            $rxOn = MatterValue::bool($mode['RxOnWhenIdle'] ?? null);
            $leaderId = MatterValue::int($entry['LeaderData']['LeaderRouterId'] ?? null);
            $builder->setNetwork([
                'leaderRouterId' => $leaderId,
                'partitionId'    => MatterValue::int($entry['LeaderData']['PartitionId'] ?? null),
            ]);
            $role = TopologyBuilder::ROLE_UNKNOWN;
            if ($rloc !== null) {
                $role = TopologyBuilder::isRouterRloc($rloc)
                    ? ($leaderId !== null && TopologyBuilder::routerId($rloc) === $leaderId ? TopologyBuilder::ROLE_LEADER : TopologyBuilder::ROLE_ROUTER)
                    : ($rxOn === false ? TopologyBuilder::ROLE_SLEEPY : TopologyBuilder::ROLE_END_DEVICE);
            }
            $key = $builder->addNode($ext, ['rloc16' => $rloc, 'role' => $role, 'sleepy' => $rxOn === false ? true : null]);
            if ($key !== null && $rloc !== null) {
                $byRloc[$rloc] = ['key' => $key, 'entry' => $entry];
            }
        }

        foreach ($byRloc as $rloc => $item) {
            $entry = $item['entry'];
            $self = $item['key'];
            foreach (($entry['Route']['RouteData'] ?? []) as $route) {
                if (!is_array($route)) {
                    continue;
                }
                $routerId = MatterValue::int($route['RouteId'] ?? null);
                $in = MatterValue::int($route['LinkQualityIn'] ?? null) ?? 0;
                $out = MatterValue::int($route['LinkQualityOut'] ?? null) ?? 0;
                if ($routerId === null || ($in === 0 && $out === 0)) {
                    continue; // kein direkter Funkkontakt
                }
                $otherRloc = $routerId << 10;
                if ($otherRloc === $rloc) {
                    continue;
                }
                $other = $byRloc[$otherRloc]['key'] ?? $builder->addNode(null, ['rloc16' => $otherRloc, 'role' => TopologyBuilder::ROLE_ROUTER]);
                if ($other !== null) {
                    $builder->addLink($self, $other, 'router', ['lqi' => $in, 'lqiOut' => $out]);
                }
            }
            foreach (($entry['ChildTable'] ?? []) as $child) {
                if (!is_array($child)) {
                    continue;
                }
                $childId = MatterValue::int($child['ChildId'] ?? null);
                if ($childId === null) {
                    continue;
                }
                $childRloc = ($rloc & 0xFC00) | $childId;
                $rxOn = MatterValue::bool($child['Mode']['RxOnWhenIdle'] ?? null);
                $other = $byRloc[$childRloc]['key'] ?? $builder->addNode(null, [
                    'rloc16' => $childRloc,
                    'role'   => $rxOn === false ? TopologyBuilder::ROLE_SLEEPY : TopologyBuilder::ROLE_END_DEVICE,
                    'sleepy' => $rxOn === false ? true : null,
                ]);
                if ($other !== null) {
                    $builder->addLink($self, $other, 'child', [], $self);
                }
            }
        }
    }

    private static function hex4(?int $value): ?string
    {
        return $value === null ? null : sprintf('0x%04X', $value);
    }
}
