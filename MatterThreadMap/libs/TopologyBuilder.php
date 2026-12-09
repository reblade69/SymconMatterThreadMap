<?php

declare(strict_types=1);

/**
 * Sammelt Beobachtungen über ein Thread-Netz und baut daraus Knoten und Verbindungen
 * für die Kartenansicht. Quellen (Matter-Diagnose-Cluster, OTBR-REST) melden ihre
 * Sicht über addNode()/addLink(); build() führt alles zusammen.
 *
 * Knoten werden über die Extended Address (16 Hex-Zeichen) identifiziert. Kennt eine
 * Quelle nur die RLOC16 (z. B. Kinder aus der ChildTable des OTBR), entsteht vorläufig
 * ein Knoten "rloc:XXXX", der beim Abschluss mit dem Knoten gleicher RLOC16 verschmilzt.
 *
 * Reine Logik ohne Symcon-Aufrufe, damit sie sich ohne Kernel testen lässt.
 */
class TopologyBuilder
{
    public const ROLE_UNKNOWN = 'unknown';
    public const ROLE_SLEEPY = 'sleepy_end_device';
    public const ROLE_END_DEVICE = 'end_device';
    public const ROLE_REED = 'reed';
    public const ROLE_ROUTER = 'router';
    public const ROLE_LEADER = 'leader';

    /** Rangfolge, wenn mehrere Quellen unterschiedliche Rollen nennen */
    private const ROLE_RANK = [
        self::ROLE_UNKNOWN    => 0,
        self::ROLE_END_DEVICE => 1,
        self::ROLE_SLEEPY     => 2,
        self::ROLE_REED       => 3,
        self::ROLE_ROUTER     => 4,
        self::ROLE_LEADER     => 5,
    ];

    /** @var array<string, array<string, mixed>> */
    private array $nodes = [];

    /** @var array<string, array<string, mixed>> */
    private array $links = [];

    /** @var array<string, mixed> */
    private array $network = [];

    /** @var list<string> */
    private array $errors = [];

    /** @param array<string, array{name?: string, borderRouter?: bool}> $aliases Ext-Adresse => Name/Markierung */
    public function __construct(private array $aliases = [])
    {
        $normalized = [];
        foreach ($aliases as $ext => $alias) {
            $key = MatterValue::extAddress($ext);
            if ($key !== null) {
                $normalized[$key] = $alias;
            }
        }
        $this->aliases = $normalized;
    }

    /** Thread-Matter-Rolle (RoutingRoleEnum 0..6) in die Rolle der Karte übersetzen. */
    public static function roleFromMatter(?int $role): string
    {
        return match ($role) {
            2       => self::ROLE_SLEEPY,
            3       => self::ROLE_END_DEVICE,
            4       => self::ROLE_REED,
            5       => self::ROLE_ROUTER,
            6       => self::ROLE_LEADER,
            default => self::ROLE_UNKNOWN,
        };
    }

    public static function isRouterRloc(int $rloc16): bool
    {
        return ($rloc16 & 0x01FF) === 0;
    }

    public static function routerId(int $rloc16): int
    {
        return $rloc16 >> 10;
    }

    public static function rlocHex(?int $rloc16): ?string
    {
        return $rloc16 === null ? null : sprintf('0x%04X', $rloc16);
    }

    /** @param array<string, mixed> $network */
    public function setNetwork(array $network): void
    {
        foreach ($network as $key => $value) {
            if ($value !== null && $value !== '' && !isset($this->network[$key])) {
                $this->network[$key] = $value;
            }
        }
    }

    public function addError(string $message): void
    {
        $this->errors[] = $message;
    }

    /**
     * Meldet einen Knoten. Mindestens ext oder rloc16 muss gesetzt sein.
     *
     * @param array<string, mixed> $info name, product, vendor, nodeId, instanceId, role, rloc16,
     *                                   origin ('matter'|'foreign'), sleepy, error, ...
     */
    public function addNode(?string $ext, array $info): ?string
    {
        $ext = MatterValue::extAddress($ext);
        $rloc = isset($info['rloc16']) && is_int($info['rloc16']) ? $info['rloc16'] : null;
        $nameKey = isset($info['key']) && is_string($info['key']) && $info['key'] !== '' ? $info['key'] : null;
        unset($info['key']);
        if ($ext === null && $rloc === null && $nameKey === null) {
            return null;
        }
        $key = $ext !== null ? 'ext:' . $ext : ($rloc !== null ? 'rloc:' . sprintf('%04X', $rloc) : $nameKey);
        $node = $this->nodes[$key] ?? ['id' => $key, 'ext' => $ext, 'rloc16' => null, 'role' => self::ROLE_UNKNOWN, 'origin' => 'foreign'];

        foreach ($info as $field => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            switch ($field) {
                case 'role':
                    if ((self::ROLE_RANK[$value] ?? 0) >= (self::ROLE_RANK[$node['role']] ?? 0)) {
                        $node['role'] = $value;
                    }
                    break;
                case 'borderRouter':
                    $node['borderRouter'] = (bool) $value || !empty($node['borderRouter']);
                    break;
                case 'origin':
                    if ($value === 'matter') {
                        $node['origin'] = 'matter';
                    }
                    break;
                case 'rloc16':
                    // Eine selbst gemeldete RLOC16 schlägt die eines Nachbarn nicht – beide sind gleich aktuell.
                    $node['rloc16'] = $value;
                    break;
                default:
                    if (!isset($node[$field]) || ($info['authoritative'] ?? false)) {
                        $node[$field] = $value;
                    }
            }
        }
        unset($node['authoritative']);
        $this->nodes[$key] = $node;

        return $key;
    }

    /**
     * Meldet eine direkte Funkverbindung, gesehen von $from.
     *
     * @param string $kind     'router' (Router–Router), 'child' ($parent ist Elternteil) oder
     *                          'range' (nur in Funkreichweite, keine aktive Verbindung)
     * @param array<string, mixed> $metrics lqi (0..3, Empfang bei $from), lqiOut, rssi, lastRssi, age
     */
    public function addLink(string $from, string $to, string $kind, array $metrics, ?string $parent = null): void
    {
        if ($from === $to || !isset($this->nodes[$from], $this->nodes[$to])) {
            return;
        }
        [$a, $b] = strcmp($from, $to) < 0 ? [$from, $to] : [$to, $from];
        $key = $a . '|' . $b;
        $link = $this->links[$key] ?? ['source' => $a, 'target' => $b, 'kind' => $kind, 'parent' => null, 'views' => []];
        if ($kind === 'child') {
            $link['kind'] = 'child';
            $link['parent'] = $parent ?? $link['parent'];
        } elseif ($kind === 'router' && $link['kind'] === 'range') {
            $link['kind'] = 'router';
        }
        $link['views'][$from] = array_filter(
            [
                'lqi'      => self::intOrNull($metrics['lqi'] ?? null),
                'lqiOut'   => self::intOrNull($metrics['lqiOut'] ?? null),
                'rssi'     => self::intOrNull($metrics['rssi'] ?? null),
                'lastRssi' => self::intOrNull($metrics['lastRssi'] ?? null),
                'age'      => self::intOrNull($metrics['age'] ?? null),
            ],
            static fn($value) => $value !== null
        ) + ($link['views'][$from] ?? []);
        $this->links[$key] = $link;
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        $this->mergeRlocOnlyNodes();
        $this->deriveRoles();

        $nodes = [];
        foreach ($this->nodes as $node) {
            $alias = $node['ext'] !== null ? ($this->aliases[$node['ext']] ?? null) : null;
            if ($alias !== null) {
                if (($alias['name'] ?? '') !== '' && ($node['origin'] !== 'matter' || empty($node['name']))) {
                    $node['name'] = $alias['name'];
                }
                if (!empty($alias['borderRouter'])) {
                    $node['borderRouter'] = true;
                }
            }
            if (empty($node['name'])) {
                $node['name'] = $node['rloc16'] !== null
                    ? 'Thread ' . self::rlocHex($node['rloc16'])
                    : 'Thread ' . substr((string) $node['ext'], -6);
            }
            $node['rloc'] = self::rlocHex($node['rloc16']);
            $node['routerId'] = $node['rloc16'] !== null && self::isRouterRloc($node['rloc16']) ? self::routerId($node['rloc16']) : null;
            $nodes[] = $node;
        }
        usort($nodes, static fn(array $x, array $y): int => [self::ROLE_RANK[$y['role']] ?? 0, $x['name']] <=> [self::ROLE_RANK[$x['role']] ?? 0, $y['name']]);

        $links = [];
        foreach ($this->links as $link) {
            $views = $link['views'];
            $lqis = [];
            $rssis = [];
            foreach ($views as $view) {
                if (isset($view['lqi'])) {
                    $lqis[] = $view['lqi'];
                }
                if (isset($view['lqiOut'])) {
                    $lqis[] = $view['lqiOut'];
                }
                $rssi = $view['rssi'] ?? $view['lastRssi'] ?? null;
                if ($rssi !== null && $rssi < 0 && $rssi > -128) {
                    $rssis[] = $rssi;
                }
            }
            $link['lqi'] = $lqis === [] ? null : min($lqis);
            $link['rssi'] = $rssis === [] ? null : min($rssis);
            if ($link['kind'] === 'child' && $link['parent'] === null) {
                $link['parent'] = $this->guessParent($link['source'], $link['target']);
            }
            $links[] = $link;
        }

        return [
            'generated' => time(),
            'network'   => $this->network,
            'nodes'     => $nodes,
            'links'     => $links,
            'errors'    => $this->errors,
            'stats'     => $this->stats($nodes, $links),
        ];
    }

    private function mergeRlocOnlyNodes(): void
    {
        $byRloc = [];
        foreach ($this->nodes as $key => $node) {
            if ($node['ext'] !== null && $node['rloc16'] !== null) {
                $byRloc[$node['rloc16']] = $key;
            }
        }
        foreach ($this->nodes as $key => $node) {
            if ($node['ext'] !== null || !isset($byRloc[$node['rloc16']])) {
                continue;
            }
            $target = $byRloc[$node['rloc16']];
            foreach ($node as $field => $value) {
                if (!isset($this->nodes[$target][$field]) && $value !== null) {
                    $this->nodes[$target][$field] = $value;
                }
            }
            if ((self::ROLE_RANK[$node['role']] ?? 0) > (self::ROLE_RANK[$this->nodes[$target]['role']] ?? 0)) {
                $this->nodes[$target]['role'] = $node['role'];
            }
            unset($this->nodes[$key]);
            $this->renameInLinks($key, $target);
        }
    }

    private function renameInLinks(string $old, string $new): void
    {
        $links = $this->links;
        $this->links = [];
        $map = static fn(?string $key): ?string => $key === $old ? $new : $key;
        foreach ($links as $link) {
            $source = $map($link['source']);
            $target = $map($link['target']);
            if ($source === $target) {
                continue;
            }
            $parent = $map($link['parent']);
            if ($link['views'] === []) {
                $this->addLink($source, $target, $link['kind'], [], $parent);
            }
            foreach ($link['views'] as $viewer => $metrics) {
                $viewer = $map($viewer);
                $this->addLink($viewer, $viewer === $source ? $target : $source, $link['kind'], $metrics, $parent);
            }
        }
    }

    /** Fehlende Rollen aus RLOC16 und Leader-ID ableiten. */
    private function deriveRoles(): void
    {
        $leaderId = isset($this->network['leaderRouterId']) ? (int) $this->network['leaderRouterId'] : null;
        foreach ($this->nodes as $key => $node) {
            $rloc = $node['rloc16'];
            if ($rloc === null) {
                continue;
            }
            if (self::isRouterRloc($rloc)) {
                if ($leaderId !== null && self::routerId($rloc) === $leaderId) {
                    $this->nodes[$key]['role'] = self::ROLE_LEADER;
                } elseif ((self::ROLE_RANK[$node['role']] ?? 0) < self::ROLE_RANK[self::ROLE_ROUTER]) {
                    $this->nodes[$key]['role'] = self::ROLE_ROUTER;
                }
            } elseif ($node['role'] === self::ROLE_UNKNOWN) {
                $this->nodes[$key]['role'] = !empty($node['sleepy']) ? self::ROLE_SLEEPY : self::ROLE_END_DEVICE;
            }
        }
    }

    private function guessParent(string $a, string $b): ?string
    {
        $rankA = self::ROLE_RANK[$this->nodes[$a]['role'] ?? self::ROLE_UNKNOWN] ?? 0;
        $rankB = self::ROLE_RANK[$this->nodes[$b]['role'] ?? self::ROLE_UNKNOWN] ?? 0;
        if ($rankA === $rankB) {
            return null;
        }

        return $rankA > $rankB ? $a : $b;
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param list<array<string, mixed>> $links
     * @return array<string, int>
     */
    private function stats(array $nodes, array $links): array
    {
        $stats = ['nodes' => count($nodes), 'links' => count(array_filter($links, static fn(array $l): bool => $l['kind'] !== 'range')), 'routers' => 0, 'endDevices' => 0, 'matter' => 0, 'weakLinks' => 0];
        foreach ($nodes as $node) {
            if (in_array($node['role'], [self::ROLE_ROUTER, self::ROLE_LEADER], true)) {
                $stats['routers']++;
            } elseif ($node['role'] !== self::ROLE_UNKNOWN) {
                $stats['endDevices']++;
            }
            if ($node['origin'] === 'matter') {
                $stats['matter']++;
            }
        }
        foreach ($links as $link) {
            if ($link['kind'] !== 'range' && $link['lqi'] !== null && $link['lqi'] <= 1) {
                $stats['weakLinks']++;
            }
        }

        return $stats;
    }

    private static function intOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) || (is_string($value) && is_numeric($value))) {
            return (int) $value;
        }

        return null;
    }
}
