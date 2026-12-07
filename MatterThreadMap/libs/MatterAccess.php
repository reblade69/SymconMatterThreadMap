<?php

declare(strict_types=1);

/**
 * Zugriff auf die Matter-Integration von Symcon.
 *
 * Symcon dokumentiert (Stand 12/2026) keine öffentliche Funktion, um beliebige
 * Cluster-Attribute zu lesen. Diese Klasse sucht deshalb zur Laufzeit unter den
 * registrierten MATTER_*-Funktionen nach einer Lesefunktion und ordnet deren Parameter
 * über die Namen zu. Alternativ legt der Anwender im Formular eine Vorlage fest, z. B.
 *     MATTER_ReadAttribute({controller}, {node}, {endpoint}, {cluster}, {attribute})
 *
 * Erlaubte Platzhalter: {controller} {instance} {node} {endpoint} {cluster} {attribute},
 * außerdem ganze Zahlen und Texte in einfachen Anführungszeichen.
 */
class MatterAccess
{
    public const GUID_CONTROLLER = '{D94BC35A-38D8-5F72-6C49-F9D4AD95DE36}';
    public const GUID_CONFIGURATOR = '{6740C65A-8DBA-E62B-25CE-52C855225B70}';
    public const GUID_DEVICE = '{72390BA3-67DD-40E1-B907-ECC7889DB620}';

    public const CLUSTER_GENERAL_DIAGNOSTICS = 0x0033;
    public const CLUSTER_THREAD_DIAGNOSTICS = 0x0035;

    /** @var array{function: string, args: list<string|int>}|null */
    private ?array $call;

    public function __construct(string $template)
    {
        $this->call = trim($template) !== '' ? self::parseTemplate($template) : self::detect();
    }

    public function available(): bool
    {
        return $this->call !== null;
    }

    public function describe(): string
    {
        if ($this->call === null) {
            return '';
        }

        return $this->call['function'] . '(' . implode(', ', array_map(
            static fn($arg) => is_int($arg) ? (string) $arg : (str_starts_with($arg, '{') ? $arg : "'" . $arg . "'"),
            $this->call['args']
        )) . ')';
    }

    /**
     * Liest ein Attribut. Ausnahmen der Lesefunktion werden durchgereicht.
     *
     * @param array{controller: int, instance: int, node: int} $context
     */
    public function read(array $context, int $endpoint, int $cluster, int $attribute): mixed
    {
        if ($this->call === null) {
            throw new RuntimeException('Keine Matter-Lesefunktion verfügbar');
        }
        $values = $context + ['endpoint' => $endpoint, 'cluster' => $cluster, 'attribute' => $attribute];
        $args = [];
        foreach ($this->call['args'] as $arg) {
            if (is_string($arg) && preg_match('/^\{(\w+)\}$/', $arg, $match) === 1) {
                if (!array_key_exists($match[1], $values)) {
                    throw new RuntimeException('Unbekannter Platzhalter ' . $arg);
                }
                $args[] = $values[$match[1]];
            } else {
                $args[] = $arg;
            }
        }
        error_clear_last();
        $result = @call_user_func_array($this->call['function'], $args);
        if ($result === false && error_get_last() !== null) {
            $error = error_get_last();
            error_clear_last();
            throw new RuntimeException((string) ($error['message'] ?? 'Lesen fehlgeschlagen'));
        }

        return $result;
    }

    /**
     * Alle registrierten MATTER_*-Funktionen mit Parameternamen (für die Anzeige im Formular).
     *
     * @return list<array{name: string, params: list<string>}>
     */
    public static function listFunctions(): array
    {
        $functions = get_defined_functions();
        $result = [];
        foreach (array_merge($functions['internal'] ?? [], $functions['user'] ?? []) as $name) {
            if (stripos($name, 'matter_') !== 0) {
                continue;
            }
            $params = [];
            try {
                $reflection = new ReflectionFunction($name);
                $name = $reflection->getName();
                foreach ($reflection->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    $params[] = ($type !== null ? $type . ' ' : '') . '$' . $parameter->getName();
                }
            } catch (ReflectionException) {
                $params = ['?'];
            }
            $result[] = ['name' => $name, 'params' => $params];
        }
        usort($result, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $result;
    }

    /** @return array{function: string, args: list<string|int>}|null */
    public static function parseTemplate(string $template): ?array
    {
        if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*\((.*)\)\s*;?\s*$/s', $template, $match) !== 1) {
            return null;
        }
        $args = [];
        if (trim($match[2]) !== '') {
            foreach (explode(',', $match[2]) as $raw) {
                $raw = trim($raw);
                if (preg_match('/^\{(controller|instance|node|endpoint|cluster|attribute)\}$/', $raw) === 1) {
                    $args[] = $raw;
                } elseif (preg_match('/^-?(0x[0-9A-Fa-f]+|\d+)$/', $raw) === 1) {
                    $args[] = (int) (stripos($raw, '0x') !== false ? hexdec(str_replace('-', '', $raw)) * ($raw[0] === '-' ? -1 : 1) : $raw);
                } elseif (preg_match("/^'([^']*)'$/", $raw, $text) === 1) {
                    $args[] = $text[1];
                } else {
                    return null;
                }
            }
        }

        return ['function' => $match[1], 'args' => $args];
    }

    /** @return array{function: string, args: list<string>}|null */
    public static function detect(): ?array
    {
        $best = null;
        foreach (self::listFunctions() as $function) {
            $name = strtolower($function['name']);
            if (!str_contains($name, 'read') || !str_contains($name, 'attribute') || str_contains($name, 'write')) {
                continue;
            }
            $args = [];
            $hasNode = false;
            foreach ($function['params'] as $index => $param) {
                $param = strtolower((string) preg_replace('/^.*\$/', '', $param));
                if (str_contains($param, 'node')) {
                    $args[] = '{node}';
                    $hasNode = true;
                } elseif (str_contains($param, 'endpoint')) {
                    $args[] = '{endpoint}';
                } elseif (str_contains($param, 'cluster')) {
                    $args[] = '{cluster}';
                } elseif (str_contains($param, 'attribute')) {
                    $args[] = '{attribute}';
                } elseif ($index === 0 && ($param === 'instanceid' || $param === 'id')) {
                    $args[] = '{instance}';
                } else {
                    continue 2; // Parameter, den wir nicht belegen können
                }
            }
            if (!in_array('{cluster}', $args, true) || !in_array('{attribute}', $args, true)) {
                continue;
            }
            if ($hasNode && $args[0] === '{instance}') {
                $args[0] = '{controller}'; // Mit Node-ID adressiert die Funktion den Controller
            }
            $candidate = ['function' => $function['name'], 'args' => $args];
            // Funktionen am Controller (mit Node-ID) bevorzugen
            if ($best === null || ($hasNode && !in_array('{node}', $best['args'], true))) {
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * Geräte aus dem Formular des Matter Konfigurators. Nur oberste Zeilen sind Geräte,
     * Zeilen mit "parent" sind Endpunkte desselben Geräts.
     *
     * @param array<mixed> $form dekodiertes IPS_GetConfigurationForm
     * @return list<array{nodeId: int, name: string, product: string, vendor: string, instanceId: int, icd: bool}>
     */
    public static function nodesFromConfiguratorForm(array $form): array
    {
        $values = self::findConfiguratorValues($form);
        $nodes = [];
        $endpointNames = [];
        foreach ($values as $row) {
            if (!is_array($row) || isset($row['parent'])) {
                if (is_array($row) && isset($row['parent']) && (int) ($row['instanceID'] ?? 0) > 0) {
                    $endpointNames[(string) $row['parent']][] = (int) $row['instanceID'];
                }
                continue;
            }
            $nodeId = $row['create']['configuration']['NodeId'] ?? $row['Id'] ?? $row['id'] ?? null;
            if (!is_numeric($nodeId)) {
                continue;
            }
            $nodes[(string) ($row['id'] ?? $nodeId)] = [
                'nodeId'     => (int) $nodeId,
                'name'       => (string) ($row['Name'] ?? ''),
                'product'    => (string) ($row['ProductName'] ?? ''),
                'vendor'     => (string) ($row['VendorName'] ?? ''),
                'instanceId' => (int) ($row['instanceID'] ?? 0),
                'icd'        => stripos((string) ($row['Subscription'] ?? ''), 'ICD') !== false,
            ];
        }
        foreach ($endpointNames as $parent => $instances) {
            if (isset($nodes[$parent]) && $nodes[$parent]['instanceId'] === 0) {
                $nodes[$parent]['instanceId'] = $instances[0];
            }
        }

        return array_values($nodes);
    }

    /** @param array<mixed> $node @return list<mixed> */
    private static function findConfiguratorValues(array $node): array
    {
        if (($node['type'] ?? null) === 'Configurator' && is_array($node['values'] ?? null)) {
            return $node['values'];
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                $found = self::findConfiguratorValues($child);
                if ($found !== []) {
                    return $found;
                }
            }
        }

        return [];
    }
}
