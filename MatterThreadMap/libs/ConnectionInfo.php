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
        if (str_contains($t, 'über dieses') || str_contains($t, 'through this') || str_contains($t, 'via this') || str_contains($t, 'kind') || str_contains($t, 'child')) {
            return 'child';
        }

        return 'neighbor';
    }

    /**
     * Alle zwischengespeicherten Geräteberichte in den Builder übernehmen.
     *
     * @param list<array<string, mixed>> $entries je Gerät: nodeId, name (Name im Konfigurator), label (Anzeigename),
     *                                            instanceId, product, vendor, sleepy, updated, info (parse()), error
     * @param array<string, array<string, mixed>> $known bekannte Matter-Geräte (key() => nodeId, label, instanceId),
     *                                                   damit noch nicht abgefragte Nachbarn als Symcon-Gerät erscheinen
     */
    public static function ingest(TopologyBuilder $builder, array $entries, int $staleAfter = 0, ?int $now = null, array $known = []): void
    {
        $now ??= time();
        $neighborInfo = static function (string $key, string $name, string $role) use ($known): array {
            $info = ['key' => $key, 'name' => $name, 'role' => $role];
            if (isset($known[$key])) {
                $info['origin'] = 'matter';
                $info['name'] = ($known[$key]['label'] ?? '') !== '' ? $known[$key]['label'] : $name;
                $info['matterName'] = $name;
                $info['nodeId'] = $known[$key]['nodeId'] ?? null;
                $info['instanceId'] = $known[$key]['instanceId'] ?? null;
            }

            return $info;
        };
        foreach ($entries as $entry) {
            $info = $entry['info'] ?? null;
            if ($info === null || !self::isThread($info)) {
                continue;
            }
            $builder->setNetwork(['name' => $info['network'] ?? null, 'channel' => $info['channel'] ?? null]);
            $role = $info['role'] ?? TopologyBuilder::ROLE_UNKNOWN;
            if ($role === TopologyBuilder::ROLE_UNKNOWN && !empty($entry['sleepy'])) {
                $role = TopologyBuilder::ROLE_SLEEPY;
            }
            $updated = isset($entry['updated']) ? (int) $entry['updated'] : null;
            $self = $builder->addNode(null, [
                'key'           => self::key((string) $entry['name']),
                'origin'        => 'matter',
                'authoritative' => true,
                'name'          => ($entry['label'] ?? '') !== '' ? $entry['label'] : $entry['name'],
                'matterName'    => $entry['name'],
                'product'       => $entry['product'] ?? null,
                'vendor'        => $entry['vendor'] ?? null,
                'nodeId'        => $entry['nodeId'] ?? null,
                'instanceId'    => $entry['instanceId'] ?? null,
                'role'          => $role,
                'sleepy'        => $role === TopologyBuilder::ROLE_SLEEPY ? true : null,
                'updated'       => $updated,
                'stale'         => $staleAfter > 0 && $updated !== null && $now - $updated > $staleAfter ? true : null,
                'error'         => $entry['error'] ?? null,
                'hint'          => $info['hint'] ?? null,
            ]);
            if ($self === null) {
                continue;
            }
            $selfIsRouter = in_array($role, [TopologyBuilder::ROLE_ROUTER, TopologyBuilder::ROLE_LEADER], true);

            $parentKey = null;
            if (($info['parent'] ?? null) !== null) {
                $parentKey = $builder->addNode(null, $neighborInfo(self::key($info['parent']), $info['parent'], TopologyBuilder::ROLE_ROUTER) + [
                    'borderRouter' => !empty($info['parentIsBorderRouter']) ? true : null,
                ]);
            }

            foreach ($info['neighbors'] ?? [] as $neighbor) {
                $otherKey = self::key($neighbor['name']);
                if ($otherKey === $self) {
                    continue;
                }
                $relation = $neighbor['relation'];
                $nRole = TopologyBuilder::ROLE_UNKNOWN;
                if ($relation === 'parent' || ($otherKey === $parentKey)) {
                    $nRole = TopologyBuilder::ROLE_ROUTER;
                }
                $other = $builder->addNode(null, $neighborInfo($otherKey, $neighbor['name'], $nRole));
                if ($other === null) {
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
            if ($parentKey !== null && !$selfIsRouter) {
                $builder->addLink($self, $parentKey, 'child', [], $parentKey);
            }
        }
    }
}
