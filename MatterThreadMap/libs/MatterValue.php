<?php

declare(strict_types=1);

/**
 * Normalisiert Attributwerte, wie sie eine Matter-Lesefunktion zurückgeben kann:
 * JSON-Text oder Array, Strukturfelder mit Namen ("ExtAddress", "extAddress") oder
 * Feld-IDs ("0", 0), 64-Bit-Adressen als Zahl, Hex-Text oder Base64.
 */
class MatterValue
{
    /** NeighborTableStruct (Cluster 0x0035, Attribut 0x0007) – Feld-ID => Name */
    public const NEIGHBOR_FIELDS = [
        0 => 'ExtAddress', 1 => 'Age', 2 => 'Rloc16', 3 => 'LinkFrameCounter', 4 => 'MleFrameCounter',
        5 => 'LQI', 6 => 'AverageRssi', 7 => 'LastRssi', 8 => 'FrameErrorRate', 9 => 'MessageErrorRate',
        10 => 'RxOnWhenIdle', 11 => 'FullThreadDevice', 12 => 'FullNetworkData', 13 => 'IsChild',
    ];

    /** RouteTableStruct (Cluster 0x0035, Attribut 0x0008) */
    public const ROUTE_FIELDS = [
        0 => 'ExtAddress', 1 => 'Rloc16', 2 => 'RouterId', 3 => 'NextHop', 4 => 'PathCost',
        5 => 'LQIIn', 6 => 'LQIOut', 7 => 'Age', 8 => 'Allocated', 9 => 'LinkEstablished',
    ];

    /** NetworkInterface (Cluster 0x0033, Attribut 0x0000) */
    public const INTERFACE_FIELDS = [
        0 => 'Name', 1 => 'IsOperational', 2 => 'OffPremiseServicesReachableIPv4',
        3 => 'OffPremiseServicesReachableIPv6', 4 => 'HardwareAddress', 5 => 'IPv4Addresses',
        6 => 'IPv6Addresses', 7 => 'Type',
    ];

    /** InterfaceTypeEnum: Thread */
    public const INTERFACE_THREAD = 4;

    /** Packt typische Hüllen aus ("value", "Value", "data", JSON-Text) und liefert den Rohwert. */
    public static function unwrap(mixed $value): mixed
    {
        for ($i = 0; $i < 4; $i++) {
            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[' || $trimmed === 'null')) {
                    $decoded = json_decode($trimmed, true, 64, JSON_BIGINT_AS_STRING);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $value = $decoded;
                        continue;
                    }
                }

                return $value;
            }
            if (is_array($value) && count($value) === 1) {
                foreach (['value', 'Value', 'data', 'Data', 'result', 'Result'] as $wrapper) {
                    if (array_key_exists($wrapper, $value)) {
                        $value = $value[$wrapper];
                        continue 2;
                    }
                }
            }

            return $value;
        }

        return $value;
    }

    /**
     * Liste von Strukturen auf Feldnamen abbilden.
     *
     * @param array<int, string> $fields
     * @return list<array<string, mixed>>
     */
    public static function structList(mixed $value, array $fields): array
    {
        $value = self::unwrap($value);
        if (!is_array($value)) {
            return [];
        }
        $byLower = [];
        foreach ($fields as $id => $name) {
            $byLower[strtolower($name)] = $name;
            $byLower[(string) $id] = $name;
        }
        $result = [];
        foreach ($value as $entry) {
            $entry = self::unwrap($entry);
            if (!is_array($entry)) {
                continue;
            }
            $row = [];
            foreach ($entry as $key => $field) {
                $normalized = strtolower(str_replace(['_', '-', ' '], '', (string) $key));
                $name = $byLower[$normalized] ?? $byLower[(string) $key] ?? null;
                if ($name !== null) {
                    $row[$name] = $field;
                }
            }
            if ($row !== []) {
                $result[] = $row;
            }
        }

        return $result;
    }

    /** Extended Address / Hardware-Adresse in 16 Großbuchstaben-Hex umwandeln. */
    public static function extAddress(mixed $value): ?string
    {
        if ($value === null || $value === '' || is_bool($value)) {
            return null;
        }
        if (is_int($value)) {
            return strtoupper(sprintf('%016x', $value)); // vorzeichenbehaftet → Zweierkomplement passt
        }
        if (is_float($value)) {
            return null; // Genauigkeit bereits verloren
        }
        if (is_array($value)) {
            // Byte-Liste
            if ($value !== [] && array_is_list($value) && count(array_filter($value, 'is_int')) === count($value)) {
                return self::bytesToHex(implode('', array_map('chr', $value)));
            }

            return null;
        }
        $text = trim((string) $value);
        $hex = preg_replace('/^0x/i', '', str_replace([':', '-', ' '], '', $text));
        if (preg_match('/^[0-9A-Fa-f]{16}$/', (string) $hex) === 1) {
            return strtoupper((string) $hex);
        }
        if (preg_match('/^\d{1,20}$/', $text) === 1) {
            // Dezimal als Text (z. B. JSON_BIGINT_AS_STRING)
            return strtoupper(str_pad(self::decToHex($text), 16, '0', STR_PAD_LEFT));
        }
        $raw = base64_decode($text, true);
        if ($raw !== false && strlen($raw) === 8) {
            return self::bytesToHex($raw);
        }

        return null;
    }

    public static function int(mixed $value): ?int
    {
        $value = self::unwrap($value);
        if (is_int($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return (int) $value;
        }
        if (is_float($value) || (is_string($value) && is_numeric($value))) {
            return (int) $value;
        }

        return null;
    }

    public static function bool(mixed $value): ?bool
    {
        $value = self::unwrap($value);
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || (is_string($value) && is_numeric($value))) {
            return (int) $value !== 0;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['true', 'yes', 'on'], true) ? true : (in_array(strtolower($value), ['false', 'no', 'off'], true) ? false : null);
        }

        return null;
    }

    public static function text(mixed $value): ?string
    {
        $value = self::unwrap($value);

        return is_scalar($value) && !is_bool($value) ? (string) $value : null;
    }

    /** Thread-Extended-Address aus der Schnittstellenliste (General Diagnostics). */
    public static function threadHardwareAddress(mixed $interfaces): ?string
    {
        foreach (self::structList($interfaces, self::INTERFACE_FIELDS) as $interface) {
            $type = self::int($interface['Type'] ?? null);
            $address = self::extAddress($interface['HardwareAddress'] ?? null);
            if ($type === self::INTERFACE_THREAD && $address !== null) {
                return $address;
            }
        }

        return null;
    }

    /** true, wenn die Schnittstellenliste lesbar war und keine Thread-Schnittstelle enthält. */
    public static function hasNoThreadInterface(mixed $interfaces): bool
    {
        $list = self::structList($interfaces, self::INTERFACE_FIELDS);
        if ($list === []) {
            return false;
        }
        foreach ($list as $interface) {
            if (self::int($interface['Type'] ?? null) === self::INTERFACE_THREAD) {
                return false;
            }
        }

        return true;
    }

    private static function bytesToHex(string $raw): ?string
    {
        return strlen($raw) === 8 ? strtoupper(bin2hex($raw)) : null;
    }

    private static function decToHex(string $decimal): string
    {
        if (function_exists('gmp_init')) {
            return gmp_strval(gmp_init($decimal, 10), 16);
        }
        if (function_exists('bcmod')) {
            $hex = '';
            while (bccomp($decimal, '0') > 0) {
                $hex = dechex((int) bcmod($decimal, '16')) . $hex;
                $decimal = bcdiv($decimal, '16', 0);
            }

            return $hex === '' ? '0' : $hex;
        }
        // Fallback: ziffernweise Division
        $hex = '';
        while ($decimal !== '0' && $decimal !== '') {
            $remainder = 0;
            $quotient = '';
            foreach (str_split($decimal) as $digit) {
                $current = $remainder * 10 + (int) $digit;
                $quotient .= (string) intdiv($current, 16);
                $remainder = $current % 16;
            }
            $hex = dechex($remainder) . $hex;
            $decimal = ltrim($quotient, '0');
            if ($decimal === '') {
                $decimal = '0';
            }
        }

        return $hex === '' ? '0' : $hex;
    }
}
