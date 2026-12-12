<?php

declare(strict_types=1);

/**
 * Erfundenes Beispielnetz, um die Karte ohne echte Daten auszuprobieren.
 * Liefert Matter-Berichte im selben Rohformat, das die Lesefunktion liefern würde
 * (Feld-IDs statt Namen, Adressen als Zahl), damit der normale Weg durchlaufen wird.
 */
class DemoData
{
    /** @return array{reports: list<array<string, mixed>>, aliases: array<string, array{name: string, borderRouter: bool}>} */
    public static function reports(): array
    {
        // ext => [Name, Rolle (RoutingRoleEnum), RLOC16, Matter-Node-ID oder null (fremd)]
        $devices = [
            'A1B2C3D4E5F60001' => ['HomePod Wohnzimmer', 6, 0x0400, null],
            'A1B2C3D4E5F60002' => ['DIRIGERA Flur', 5, 0x2C00, null],
            '5E7A000000000011' => ['Steckdose Küche', 5, 0x5800, 11],
            '5E7A000000000012' => ['Steckdose Büro', 5, 0x7000, 12],
            '5E7A000000000013' => ['Deckenlicht Schlafzimmer', 5, 0x9C00, 13],
            '5E7A000000000014' => ['Lichtleiste Kinderzimmer', 4, 0x5801, 14],
            '5E7A000000000021' => ['Fensterkontakt Bad', 2, 0x5802, 21],
            '5E7A000000000022' => ['Fensterkontakt Küche', 2, 0x0401, 22],
            '5E7A000000000023' => ['Bewegungsmelder Flur', 2, 0x2C01, 23],
            '5E7A000000000024' => ['Thermostat Büro', 2, 0x7001, 24],
            '5E7A000000000025' => ['Wassermelder Keller', 2, 0x9C01, 25],
            '5E7A000000000026' => ['Taster Schlafzimmer', 2, 0x9C02, 26],
            '5E7A000000000027' => ['Thermostat Wohnzimmer', 3, 0x0402, 27],
        ];
        // Router-Verbindungen mit LQI (0..3) und RSSI
        $routerLinks = [
            ['A1B2C3D4E5F60001', 'A1B2C3D4E5F60002', 3, -52],
            ['A1B2C3D4E5F60001', '5E7A000000000011', 3, -58],
            ['A1B2C3D4E5F60001', '5E7A000000000012', 2, -74],
            ['A1B2C3D4E5F60002', '5E7A000000000011', 2, -71],
            ['A1B2C3D4E5F60002', '5E7A000000000013', 3, -61],
            ['5E7A000000000011', '5E7A000000000012', 3, -63],
            ['5E7A000000000012', '5E7A000000000013', 1, -86],
        ];
        // Kind => [Elternteil, LQI, RSSI]
        $children = [
            '5E7A000000000014' => ['5E7A000000000011', 3, -55],
            '5E7A000000000021' => ['5E7A000000000011', 2, -77],
            '5E7A000000000022' => ['A1B2C3D4E5F60001', 3, -60],
            '5E7A000000000023' => ['A1B2C3D4E5F60002', 2, -79],
            '5E7A000000000024' => ['5E7A000000000012', 1, -89],
            '5E7A000000000025' => ['5E7A000000000013', 0, -95],
            '5E7A000000000026' => ['5E7A000000000013', 3, -57],
            '5E7A000000000027' => ['A1B2C3D4E5F60001', 2, -72],
        ];

        $neighbors = [];
        $routes = [];
        foreach ($routerLinks as [$a, $b, $lqi, $rssi]) {
            foreach ([[$a, $b], [$b, $a]] as [$self, $other]) {
                $neighbors[$self][] = self::neighbor($other, $devices[$other][2], $lqi, $rssi, false, true);
                $routes[$self][] = [0 => $other, 1 => $devices[$other][2], 2 => $devices[$other][2] >> 10, 3 => $devices[$other][2] >> 10, 4 => 1, 5 => $lqi, 6 => $lqi, 7 => 3, 8 => true, 9 => true];
            }
        }
        foreach ($children as $child => [$parent, $lqi, $rssi]) {
            $sleepy = $devices[$child][1] === 2;
            $neighbors[$parent][] = self::neighbor($child, $devices[$child][2], $lqi, $rssi, true, !$sleepy, $sleepy);
            $neighbors[$child][] = self::neighbor($parent, $devices[$parent][2], $lqi, $rssi + 2, false, true);
        }

        $reports = [];
        $aliases = [];
        foreach ($devices as $ext => [$name, $role, $rloc, $nodeId]) {
            if ($nodeId === null) {
                $aliases[$ext] = ['name' => $name, 'borderRouter' => true];
                continue;
            }
            $reports[] = [
                'nodeId'         => $nodeId,
                'name'           => $name,
                'product'        => $role >= 4 ? 'Smart Plug' : 'Sensor',
                'vendor'         => 'Demo',
                'instanceId'     => 10000 + $nodeId * 1013, // erfundene Objekt-IDs für die Beschriftung
                'ext'            => base64_encode((string) hex2bin($ext)),
                'role'           => $role,
                'sleepy'         => $role === 2,
                'neighbors'      => json_encode($neighbors[$ext] ?? []),
                'routes'         => $role >= 5 ? ($routes[$ext] ?? []) : [],
                'channel'        => 15,
                'networkName'    => 'MyHome-Thread',
                'panId'          => 0x1A2B,
                'partitionId'    => 1234567,
                'leaderRouterId' => 1,
                'updated'        => time(),
            ];
        }

        return ['reports' => $reports, 'aliases' => $aliases];
    }

    /** @return array<int, mixed> */
    private static function neighbor(string $ext, int $rloc, int $lqi, int $rssi, bool $isChild, bool $rxOn, bool $sleepy = false): array
    {
        return [
            0  => $ext, // Hex-Text
            1  => 12,
            2  => $rloc,
            5  => $lqi,
            6  => $rssi,
            7  => $rssi - 2,
            10 => $rxOn && !$sleepy,
            11 => !$sleepy && $rxOn,
            13 => $isChild,
        ];
    }
}
