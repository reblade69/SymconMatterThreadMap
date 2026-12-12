<?php

declare(strict_types=1);

/**
 * Auswertung von „Verbindung analysieren“ aus dem Matter Konfigurator.
 *
 * Symcon gibt das Ergebnis von MATTER_UpdateConnectionInfo() nicht als Rückgabewert heraus,
 * sondern schreibt es als Formularfelder (Nachricht IM_FORMFIELDUPDATE = 10523) in die Konsole.
 * Diese Nachrichten lassen sich über IPS_GetSnapshotChanges() mitlesen. Diese Klasse wandelt
 * die gesammelten Felder in eine Gerätesicht um und baut daraus Knoten und Verbindungen.
 *
 * Reine Logik ohne Symcon-Aufrufe, damit sie sich ohne Kernel testen lässt.
 */
class ConnectionInfo
{
    public const MESSAGE_FORMFIELDUPDATE = 10523;

    /** Felder, die „Verbindung analysieren“ befüllt */
    public const FIELDS = ['ConnectionDetailList', 'ConnectionPathHint', 'ConnectionNeighborList'];

    /**
     * Formularfeld-Nachrichten eines Konfigurators auswerten.
     *
     * @param list<array<string, mixed>> $messages Einträge aus IPS_GetSnapshotChanges()
     * @return array<string, mixed> Feldname => Wert (values als Array, caption als Text)
     */
    public static function collectFields(array $messages, int $configuratorId): array
    {
        $fields = [];
        foreach ($messages as $message) {
            if ((int) ($message['SenderID'] ?? 0) !== $configuratorId || (int) ($message['Message'] ?? 0) !== self::MESSAGE_FORMFIELDUPDATE) {
                continue;
            }
            $data = $message['Data'] ?? null;
            if (!is_array($data) || count($data) < 3 || !in_array($data[0], self::FIELDS, true)) {
                continue;
            }
            if ($data[1] === 'values') {
                $values = is_string($data[2]) ? json_decode($data[2], true) : $data[2];
                $fields[$data[0]] = is_array($values) ? $values : [];
            } elseif ($data[1] === 'caption') {
                $fields[$data[0]] = (string) $data[2];
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $fields Ergebnis von collectFields()
     * @return array<string, mixed>|null type, network, role, channel, parent, parentIsBorderRouter, neighbors
     */
    public static function parse(array $fields): ?array
    {
        if (!isset($fields['ConnectionDetailList']) && !isset($fields['ConnectionNeighborList'])) {
            return null;
        }
        $details = [];
        foreach ((array) ($fields['ConnectionDetailList'] ?? []) as $row) {
            if (is_array($row) && isset($row['Property'])) {
                $details[mb_strtolower((string) $row['Property'])] = (string) ($row['Value'] ?? '');
            }
        }
        $pick = static function (array $keys) use ($details): ?string {
            foreach ($keys as $key) {
                if (isset($details[$key]) && $details[$key] !== '') {
                    return $details[$key];
                }
            }

            return null;
        };

        $hint = (string) ($fields['ConnectionPathHint'] ?? '');
        $parent = null;
        if (preg_match('/["„“”»«]([^"„“”»«]+)["„“”»«]/u', $hint, $match)) {
            $parent = trim($match[1]);
        }

        $neighbors = [];
        foreach ((array) ($fields['ConnectionNeighborList'] ?? []) as $row) {
            if (!is_array($row) || trim((string) ($row['Device'] ?? '')) === '') {
                continue;
            }
            $type = (string) ($row['Type'] ?? '');
            $neighbors[] = [
                'name'    => trim((string) $row['Device']),
                'rssi'    => self::rssi($row['Signal'] ?? null),
                'lqi'     => self::quality($row['Quality'] ?? null),
                'quality' => (string) ($row['Quality'] ?? ''),
                'type'    => $type,
                'relation' => self::relation($type),
            ];
        }

        $channel = $pick(['kanal', 'channel']);

        return [
            'type'                 => $pick(['verbindungstyp', 'connection type', 'type']),
            'network'              => $pick(['netzwerk', 'network']),
            'role'                 => self::role($pick(['rolle', 'role'])),
            'roleText'             => $pick(['rolle', 'role']),
            'channel'              => $channel !== null && is_numeric($channel) ? (int) $channel : null,
            'parent'               => $parent,
            // „… direkt mit dem Border Router "X" verbunden“ – nicht: „über "X" …, welches an einen Border Router weiterleitet“
            'parentIsBorderRouter' => $parent !== null && ($pos = stripos($hint, 'border router')) !== false && $pos < strpos($hint, $parent),
            'hint'                 => $hint !== '' ? $hint : null,
            'neighbors'            => $neighbors,
        ];
    }

    public static function isThread(?array $info): bool
    {
        return $info !== null && ($info['type'] === null || stripos((string) $info['type'], 'thread') !== false);
    }

    /** Schlüssel eines Knotens anhand seines Namens (die Nachbarliste kennt nur Namen). */
    public static function key(string $name): string
    {
        return 'name:' . mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    public static function role(?string $text): string
    {
        $t = mb_strtolower((string) $text);

        return match (true) {
            $t === ''                                                   => TopologyBuilder::ROLE_UNKNOWN,
            str_contains($t, 'leader')                                  => TopologyBuilder::ROLE_LEADER,
            str_contains($t, 'routerfähig') || str_contains($t, 'reed') || str_contains($t, 'router eligible') => TopologyBuilder::ROLE_REED,
            str_contains($t, 'router')                                  => TopologyBuilder::ROLE_ROUTER,
            str_contains($t, 'batterie') || str_contains($t, 'schlaf') || str_contains($t, 'sleepy') || str_contains($t, 'battery') => TopologyBuilder::ROLE_SLEEPY,
            str_contains($t, 'end')                                     => TopologyBuilder::ROLE_END_DEVICE,
            default                                                     => TopologyBuilder::ROLE_UNKNOWN,
        };
    }

    /** Qualitätstext („Sehr gut“, „Gut“ …) in LQI 0..3 übersetzen. */
    public static function quality(mixed $text): ?int
    {
        $t = mb_strtolower(trim((string) $text));
        if ($t === '') {
            return null;
        }

        return match (true) {
            str_contains($t, 'keine') || str_contains($t, 'none') || str_contains($t, 'no connection') => 0,
            str_contains($t, 'sehr gut') || str_contains($t, 'very good') || str_contains($t, 'excellent') => 3,
            str_contains($t, 'schlecht') || str_contains($t, 'poor') || str_contains($t, 'bad') => 0,
            str_contains($t, 'gut') || str_contains($t, 'good') => 2,
            default => 1, // mäßig, ausreichend, schwach, fair, weak
        };
    }

    public static function rssi(mixed $text): ?int
    {
        if (is_int($text)) {
            return $text;
        }
        if (preg_match('/-?\d+/', (string) $text, $match)) {
            return (int) $match[0];
        }

        return null;
    }

    /** 'parent': Nachbar verbindet dieses Gerät; 'child': hängt an diesem Gerät; sonst 'neighbor'. */
    public static function relation(string $type): string
    {
        $t = mb_strtolower($type);
        if (str_contains($t, 'verbindet dieses') || str_contains($t, 'connects this')) {
            return 'parent';
        }
        // Symcon meldet Kinder als „Nutzt dieses Gerät als Router“
        if (str_contains($t, 'nutzt dieses') || str_contains($t, 'uses this') || str_contains($t, 'über dieses') || str_contains($t, 'through this')
            || str_contains($t, 'via this') || str_contains($t, 'kind') || str_contains($t, 'child')) {
            return 'child';
        }

        return 'neighbor';
    }

    /**
     * Alle zwischengespeicherten Geräteberichte in den Builder übernehmen.
     *
     * Die Nachbarliste nennt Geräte nur beim Namen, und mehrere Geräte können gleich heißen
     * (z. B. elf „Aqara Wall Outlet H2 UK“). Ein Name wird deshalb so aufgelöst:
     * eindeutig → dieses Gerät; mehrdeutig → das gleichnamige Gerät, das umgekehrt den Fragenden
     * als Nachbarn meldet (bei mehreren das mit dem ähnlichsten Signal); sonst bleibt ein
     * Platzhalter „Name (?)“ je fragendem Gerät.
     *
     * @param list<array<string, mixed>> $entries je Gerät: nodeId, name (Name im Konfigurator), label (Anzeigename),
     *                                            instanceId, product, vendor, sleepy, updated, info (parse()), error
     * @param list<array<string, mixed>> $known   alle Geräte des Konfigurators (nodeId, name, label, instanceId),
     *                                            damit noch nicht gelesene Nachbarn als Symcon-Gerät erscheinen
     */
    public static function ingest(TopologyBuilder $builder, array $entries, int $staleAfter = 0, ?int $now = null, array $known = []): void
    {
        $now ??= time();
        $entries = array_values(array_filter($entries, static fn(array $e): bool => ($e['info'] ?? null) !== null && self::isThread($e['info'])));

        // Gerätekatalog: Name → Kandidaten
        $catalog = [];
        foreach ($known as $node) {
            $catalog[(int) $node['nodeId']] = ['nodeId' => (int) $node['nodeId'], 'name' => (string) $node['name'], 'label' => (string) ($node['label'] ?? ''), 'instanceId' => $node['instanceId'] ?? null];
        }
        foreach ($entries as $entry) {
            $catalog[(int) $entry['nodeId']] = ['nodeId' => (int) $entry['nodeId'], 'name' => (string) $entry['name'], 'label' => (string) ($entry['label'] ?? ''), 'instanceId' => $entry['instanceId'] ?? null];
        }
        $byName = [];
        foreach ($catalog as $node) {
            $byName[self::key($node['name'])][] = $node['nodeId'];
        }
        $reports = [];
        foreach ($entries as $entry) {
            $reports[(int) $entry['nodeId']] = $entry;
        }

        /** Nachbarname aus Sicht von $viewer auflösen: nodeId oder null */
        // $as: Rolle des gesuchten Geräts aus Sicht des Fragenden (parent, child oder neighbor)
        $resolve = static function (string $name, array $viewer, ?int $rssi, string $as = 'neighbor') use ($byName, $reports): ?int {
            $candidates = $byName[self::key($name)] ?? [];
            if (count($candidates) === 1) {
                return $candidates[0];
            }
            $viewerKey = self::key((string) $viewer['name']);
            $best = null;
            $bestDiff = PHP_INT_MAX;
            foreach ($candidates as $candidate) {
                if ($candidate === (int) $viewer['nodeId'] || !isset($reports[$candidate])) {
                    continue;
                }
                foreach ($reports[$candidate]['info']['neighbors'] ?? [] as $back) {
                    if (self::key($back['name']) !== $viewerKey) {
                        continue;
                    }
                    $diff = $rssi !== null && $back['rssi'] !== null ? abs($rssi - $back['rssi']) : 50;
                    // Passt die Beziehung (Elternteil ↔ Kind), zählt die Rückmeldung deutlich mehr.
                    if (($as === 'parent' && $back['relation'] === 'child') || ($as === 'child' && $back['relation'] === 'parent')) {
                        $diff -= 100;
                    }
                    if ($diff < $bestDiff) {
                        $best = $candidate;
                        $bestDiff = $diff;
                    }
                }
                // Der Kandidat nennt den Fragenden als sein Elternteil
                if (self::key((string) ($reports[$candidate]['info']['parent'] ?? '')) === $viewerKey) {
                    $diff = $as === 'child' ? -90 : 40;
                    if ($diff < $bestDiff) {
                        $best = $candidate;
                        $bestDiff = $diff;
                    }
                }
            }

            return $best;
        };

        $nodeInfo = static function (int $nodeId) use ($catalog): array {
            $node = $catalog[$nodeId];

            return [
                'key'        => 'node:' . $nodeId,
                'origin'     => 'matter',
                'name'       => $node['label'] !== '' ? $node['label'] : $node['name'],
                'matterName' => $node['name'],
                'nodeId'     => $nodeId,
                'instanceId' => $node['instanceId'],
            ];
        };
        $refInfo = static function (string $name, array $viewer, ?int $rssi, string $role, string $as = 'neighbor') use ($resolve, $nodeInfo, $byName): array {
            $nodeId = $resolve($name, $viewer, $rssi, $as);
            if ($nodeId !== null) {
                return $nodeInfo($nodeId) + ['role' => $role];
            }
            if (count($byName[self::key($name)] ?? []) > 1) {
                // Nicht zuordenbar: eigener Platzhalter je Fragendem, damit verschiedene gleichnamige
                // Geräte nicht zu einem Knoten verschmelzen.
                return ['key' => self::key($name) . '@' . $viewer['nodeId'], 'name' => $name . ' (?)', 'role' => $role, 'origin' => 'matter', 'ambiguous' => true];
            }

            return ['key' => self::key($name), 'name' => $name, 'role' => $role];
        };

        foreach ($entries as $entry) {
            $info = $entry['info'];
            $builder->setNetwork(['name' => $info['network'] ?? null, 'channel' => $info['channel'] ?? null]);
            $role = $info['role'] ?? TopologyBuilder::ROLE_UNKNOWN;
            if ($role === TopologyBuilder::ROLE_UNKNOWN && !empty($entry['sleepy'])) {
                $role = TopologyBuilder::ROLE_SLEEPY;
            }
            $updated = isset($entry['updated']) ? (int) $entry['updated'] : null;
            $self = $builder->addNode(null, [
                'authoritative' => true,
                'product'       => $entry['product'] ?? null,
                'vendor'        => $entry['vendor'] ?? null,
                'role'          => $role,
                'sleepy'        => $role === TopologyBuilder::ROLE_SLEEPY ? true : null,
                'updated'       => $updated,
                'stale'         => $staleAfter > 0 && $updated !== null && $now - $updated > $staleAfter ? true : null,
                'error'         => $entry['error'] ?? null,
                'hint'          => $info['hint'] ?? null,
            ] + $nodeInfo((int) $entry['nodeId']));
            if ($self === null) {
                continue;
            }
            $selfIsRouter = in_array($role, [TopologyBuilder::ROLE_ROUTER, TopologyBuilder::ROLE_LEADER], true);

            $parentRssi = null;
            foreach ($info['neighbors'] ?? [] as $neighbor) {
                if (($info['parent'] ?? null) !== null && self::key($neighbor['name']) === self::key($info['parent'])) {
                    $parentRssi = $neighbor['rssi'];
                }
            }
            $parentKey = null;
            if (($info['parent'] ?? null) !== null) {
                $parentKey = $builder->addNode(null, $refInfo($info['parent'], $entry, $parentRssi, TopologyBuilder::ROLE_ROUTER, 'parent') + [
                    'borderRouter' => !empty($info['parentIsBorderRouter']) ? true : null,
                ]);
            }

            foreach ($info['neighbors'] ?? [] as $neighbor) {
                $relation = $neighbor['relation'];
                $isParentName = ($info['parent'] ?? null) !== null && self::key($neighbor['name']) === self::key($info['parent']);
                $nRole = $relation === 'parent' || $isParentName ? TopologyBuilder::ROLE_ROUTER : TopologyBuilder::ROLE_UNKNOWN;
                $other = $isParentName && $parentKey !== null
                    ? $parentKey
                    : $builder->addNode(null, $refInfo($neighbor['name'], $entry, $neighbor['rssi'], $nRole, $isParentName ? 'parent' : $relation));
                if ($other === null || $other === $self) {
                    continue;
                }
                $metrics = ['lqi' => $neighbor['lqi'], 'rssi' => $neighbor['rssi']];
                if ($relation === 'child') {
                    $builder->addLink($self, $other, 'child', $metrics, $self);
                } elseif (!$selfIsRouter) {
                    // Endgerät: nur das Elternteil ist eine echte Verbindung, die übrigen Router sind in Reichweite.
                    $isParent = $parentKey !== null ? $other === $parentKey : count($info['neighbors']) === 1;
                    $builder->addLink($self, $other, $isParent ? 'child' : 'range', $metrics, $isParent ? $other : null);
                } elseif ($nRole === TopologyBuilder::ROLE_ROUTER) {
                    $builder->addLink($self, $other, 'router', $metrics);
                } else {
                    $builder->addLink($self, $other, 'range', $metrics);
                }
            }
            if ($parentKey !== null && !$selfIsRouter && $parentKey !== $self) {
                $builder->addLink($self, $parentKey, 'child', [], $parentKey);
            }
        }
    }
}
