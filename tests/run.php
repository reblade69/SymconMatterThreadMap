<?php
declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(static function (int $n, string $t, string $f, int $l): bool { throw new ErrorException($t, 0, $n, $f, $l); });
foreach (['MatterValue', 'TopologyBuilder', 'Ingest', 'MatterAccess', 'DemoData', 'ConnectionInfo'] as $c) require_once __DIR__ . '/../MatterThreadMap/libs/' . $c . '.php';
$fails = 0; $total = 0;
function check(bool $ok, string $name): void { global $fails, $total; $total++; if (!$ok) { $fails++; echo "FEHLER: $name\n"; } }

// MatterValue
check(MatterValue::extAddress(base64_encode(hex2bin('5E7A000000000011'))) === '5E7A000000000011', 'base64');
check(MatterValue::extAddress(-1) === 'FFFFFFFFFFFFFFFF', 'negative int');
check(MatterValue::extAddress('18446744073709551615') === 'FFFFFFFFFFFFFFFF', 'dec string');
check(MatterValue::extAddress('0x5e7a000000000011') === '5E7A000000000011', '0x hex');
check(MatterValue::structList('{"value":[{"extAddress":1,"lqi":3,"is_child":true}]}', MatterValue::NEIGHBOR_FIELDS) === [['ExtAddress' => 1, 'LQI' => 3, 'IsChild' => true]], 'structList names');
check(MatterValue::structList([['0' => 5, '5' => 2]], MatterValue::NEIGHBOR_FIELDS) === [['ExtAddress' => 5, 'LQI' => 2]], 'structList ids');
check(MatterValue::threadHardwareAddress([[4 => base64_encode(hex2bin('0011223344556677')), 7 => 4]]) === '0011223344556677', 'netif');
check(MatterValue::hasNoThreadInterface([['Type' => 1, 'HardwareAddress' => 'AAAAAAAA']]), 'wifi only');

// Template
check(MatterAccess::parseTemplate('MATTER_ReadAttribute({controller}, {node}, 0, 0x35, {attribute})') === ['function' => 'MATTER_ReadAttribute', 'args' => ['{controller}', '{node}', 0, 53, '{attribute}']], 'template');
check(MatterAccess::parseTemplate('foo(bar)') === null, 'template invalid');

// Configurator fixture
$form = ['elements' => [['type' => 'Configurator', 'values' => [
    ['Id' => '6', 'Name' => 'MYGGBETT door/window sensor', 'ProductName' => 'MYGGBETT door/window sensor', 'Subscription' => 'OK (ICD)', 'VendorName' => 'IKEA of Sweden',
     'create' => ['configuration' => ['EndpointId' => 0, 'NodeId' => 6]], 'id' => '6', 'instanceID' => 23721],
    ['Id' => '6.1', 'Name' => 'Kontakt Sensor', 'id' => '6_1', 'instanceID' => 0, 'parent' => '6'],
]]]];
$nodes = MatterAccess::nodesFromConfiguratorForm($form);
check(count($nodes) === 1 && $nodes[0]['nodeId'] === 6 && $nodes[0]['icd'] && $nodes[0]['instanceId'] === 23721, 'configurator nodes ' . json_encode($nodes));

// Demo
$demo = DemoData::reports();
$b = new TopologyBuilder($demo['aliases']);
foreach ($demo['reports'] as $r) Ingest::matterNode($b, $r);
$snap = $b->build();
check($snap['stats']['nodes'] === 13, 'demo nodes ' . $snap['stats']['nodes']);
check($snap['stats']['links'] === 14, 'demo links ' . $snap['stats']['links']);
$byName = array_column($snap['nodes'], null, 'name');
check($byName['HomePod Wohnzimmer']['role'] === 'leader' && !empty($byName['HomePod Wohnzimmer']['borderRouter']), 'leader BR');
check($byName['Fensterkontakt Bad']['role'] === 'sleepy_end_device' && $byName['Fensterkontakt Bad']['rloc'] === '0x5802', 'sed rloc');
check($byName['Lichtleiste Kinderzimmer']['role'] === 'reed', 'reed');
$weak = array_values(array_filter($snap['links'], fn($l) => $l['lqi'] === 0));
check(count($weak) === 1 && $weak[0]['kind'] === 'child', 'weak child link');
check($snap['network']['panId'] === '0x1A2B' && $snap['network']['name'] === 'MyHome-Thread', 'network');

// OTBR
$otbr = [
  ['ExtAddress' => 'aabbccddeeff0001', 'Rloc16' => 0x0400, 'Mode' => ['RxOnWhenIdle' => 1], 'LeaderData' => ['LeaderRouterId' => 1, 'PartitionId' => 9],
   'Route' => ['RouteData' => [['RouteId' => 1, 'LinkQualityIn' => 0, 'LinkQualityOut' => 0], ['RouteId' => 11, 'LinkQualityIn' => 3, 'LinkQualityOut' => 2]]],
   'ChildTable' => [['ChildId' => 1, 'Mode' => ['RxOnWhenIdle' => 0]]]],
  ['ExtAddress' => 'aabbccddeeff0002', 'Rloc16' => 0x2C00, 'Mode' => ['RxOnWhenIdle' => 1], 'Route' => ['RouteData' => [['RouteId' => 1, 'LinkQualityIn' => 2, 'LinkQualityOut' => 3]]]],
];
$b = new TopologyBuilder(['AABBCCDDEEFF0001' => ['name' => 'OTBR', 'borderRouter' => true]]);
Ingest::otbrDiagnostics($b, $otbr);
// Matter-Bericht des Kindes liefert Namen + Adresse
Ingest::matterNode($b, ['nodeId' => 5, 'name' => 'Kontakt', 'ext' => '1111222233334444', 'role' => 2, 'neighbors' => [['ExtAddress' => 'AABBCCDDEEFF0001', 'Rloc16' => 0x0400, 'LQI' => 3, 'IsChild' => false]]]);
$s = $b->build();
$names = array_column($s['nodes'], 'role', 'name');
check(($names['OTBR'] ?? null) === 'leader', 'otbr leader ' . json_encode($names));
check(count($s['links']) === 2 || count($s['links']) === 3, 'otbr links ' . count($s['links']));

// Erkennung einer Lesefunktion über Parameternamen
function MATTER_ReadAttribute(int $InstanceID, int $NodeID, int $EndpointID, int $ClusterID, int $AttributeID): string {
    return json_encode(['value' => [$InstanceID, $NodeID, $EndpointID, $ClusterID, $AttributeID]]);
}
function MATTER_WriteAttribute(int $InstanceID, int $NodeID, int $ClusterID, int $AttributeID, string $Value): bool { return true; }
$acc = new MatterAccess('');
check($acc->available() && $acc->describe() === 'MATTER_ReadAttribute({controller}, {node}, {endpoint}, {cluster}, {attribute})', 'detect ' . $acc->describe());
check(MatterValue::unwrap($acc->read(['controller' => 1, 'instance' => 2, 'node' => 7], 0, 0x35, 7)) === [1, 7, 0, 53, 7], 'read args');
$acc2 = new MatterAccess("MATTER_ReadAttribute({instance}, 0, 0, {cluster}, {attribute})");
check(MatterValue::unwrap($acc2->read(['controller' => 1, 'instance' => 2, 'node' => 7], 0, 0x33, 0)) === [2, 0, 0, 51, 0], 'template read');

// „Verbindung analysieren“ (Formularfeld-Nachrichten, Werte wie in Symcon 9.1 mitgeschnitten)
$msg = fn(string $field, string $prop, $value, int $sender = 49606) => ['SenderID' => $sender, 'Message' => 10523, 'TimeStamp' => 1.0, 'Data' => [$field, $prop, $value]];
$plug7 = ConnectionInfo::collectFields([
    $msg('ConnectionDetailList', 'values', json_encode([['Property' => 'Verbindungstyp', 'Value' => 'Thread'], ['Property' => 'Netzwerk', 'Value' => 'AqaraHome-6b39'], ['Property' => 'Rolle', 'Value' => 'Endgerät'], ['Property' => 'Kanal', 'Value' => '11']])),
    $msg('ConnectionDetailList', 'visible', true),
    $msg('ConnectionPathHint', 'caption', 'Das Gerät ist direkt mit dem Border Router "Aqara HubM100 #BA4F" verbunden.'),
    $msg('ConnectionNeighborList', 'values', json_encode([
        ['Device' => 'Aqara Dimmer Switch', 'Quality' => 'Gut', 'Signal' => '-82 dBm', 'Type' => 'Verbindet dieses Gerät mit dem Netzwerk'],
        ['Device' => 'Aqara HubM100 #5C18', 'Quality' => 'Sehr gut', 'Signal' => '-77 dBm', 'Type' => 'Verbindet dieses Gerät mit dem Netzwerk'],
        ['Device' => 'Aqara HubM100 #BA4F', 'Quality' => 'Gut', 'Signal' => '-82 dBm', 'Type' => 'Verbindet dieses Gerät mit dem Netzwerk']])),
    $msg('ConnectionNeighborList', 'values', '[]', 12345), // anderer Absender wird ignoriert
], 49606);
$i7 = ConnectionInfo::parse($plug7);
check($i7['role'] === 'end_device' && $i7['network'] === 'AqaraHome-6b39' && $i7['channel'] === 11, 'parse details');
check($i7['parent'] === 'Aqara HubM100 #BA4F' && $i7['parentIsBorderRouter'] === true, 'parse parent ' . json_encode($i7['parent']));
check(count($i7['neighbors']) === 3 && $i7['neighbors'][1]['rssi'] === -77 && $i7['neighbors'][1]['lqi'] === 3 && $i7['neighbors'][0]['lqi'] === 2, 'parse neighbors');
$w600 = ConnectionInfo::parse([
    'ConnectionDetailList' => [['Property' => 'Verbindungstyp', 'Value' => 'Thread'], ['Property' => 'Rolle', 'Value' => 'Batteriebetriebenes Gerät']],
    'ConnectionPathHint' => 'Das Gerät ist über "Aqara Wall Outlet H2 UK" verbunden, welches die Daten an einen Border Router weiterleitet.',
    'ConnectionNeighborList' => [['Device' => 'Aqara Wall Outlet H2 UK', 'Quality' => 'Sehr gut', 'Signal' => '-46 dBm', 'Type' => 'Verbindet dieses Gerät mit dem Netzwerk']],
]);
check($w600['role'] === 'sleepy_end_device' && $w600['parent'] === 'Aqara Wall Outlet H2 UK' && !$w600['parentIsBorderRouter'], 'parse sleepy');
check(ConnectionInfo::parse([]) === null, 'parse empty');
check(!ConnectionInfo::isThread(ConnectionInfo::parse(['ConnectionDetailList' => [['Property' => 'Verbindungstyp', 'Value' => 'WLAN']]])), 'wifi');
check(ConnectionInfo::quality('Keine Verbindung') === 0 && ConnectionInfo::quality('Schwach') === 1 && ConnectionInfo::quality('Very good') === 3, 'quality');
$router = ConnectionInfo::parse(['ConnectionDetailList' => [['Property' => 'Rolle', 'Value' => 'Router']],
    'ConnectionNeighborList' => [['Device' => 'Aqara HubM100 #BA4F', 'Quality' => 'Gut', 'Signal' => '-70 dBm', 'Type' => 'Verbindet dieses Gerät mit dem Netzwerk']]]);

$plugA = ConnectionInfo::parse(['ConnectionDetailList' => [['Property' => 'Rolle', 'Value' => 'Router']],
    'ConnectionNeighborList' => [['Device' => 'Radiator Thermostat W600', 'Quality' => 'Sehr gut', 'Signal' => '-45 dBm', 'Type' => 'Nutzt dieses Gerät als Router'],
                                 ['Device' => 'Aqara HubM100 #BA4F', 'Quality' => 'Gut', 'Signal' => '-70 dBm', 'Type' => 'Verbindet dieses Gerät mit dem Netzwerk']]]);
$plugB = ConnectionInfo::parse(['ConnectionDetailList' => [['Property' => 'Rolle', 'Value' => 'Router']],
    'ConnectionNeighborList' => [['Device' => 'Aqara HubM100 #5C18', 'Quality' => 'Gut', 'Signal' => '-60 dBm', 'Type' => 'Verbindet dieses Gerät mit dem Netzwerk']]]);
$known = [
    ['nodeId' => 141, 'name' => 'Aqara Wall Outlet H2 UK', 'label' => 'Outdoor Plug _7_ Teich', 'instanceId' => 54712],
    ['nodeId' => 140, 'name' => 'Aqara Wall Outlet H2 UK', 'label' => 'Outdoor Plug _5_', 'instanceId' => 34866],
    ['nodeId' => 139, 'name' => 'Aqara Wall Outlet H2 UK', 'label' => 'Indoor Plug _2_', 'instanceId' => 33779],
    ['nodeId' => 15, 'name' => 'Radiator Thermostat W600', 'label' => 'Radiator Thermostat Keller', 'instanceId' => 1],
    ['nodeId' => 30, 'name' => 'Aqara Dimmer Switch', 'label' => 'Dimmer Flur', 'instanceId' => 2],
];
$b = new TopologyBuilder();
ConnectionInfo::ingest($b, [
    ['nodeId' => 141, 'name' => 'Aqara Wall Outlet H2 UK', 'label' => 'Outdoor Plug _7_ Teich', 'instanceId' => 54712, 'updated' => 1000, 'info' => $i7],
    ['nodeId' => 15, 'name' => 'Radiator Thermostat W600', 'label' => 'Radiator Thermostat Keller', 'updated' => 1000, 'info' => $w600],
    ['nodeId' => 140, 'name' => 'Aqara Wall Outlet H2 UK', 'label' => 'Outdoor Plug _5_', 'updated' => 1000, 'info' => $plugA],
    ['nodeId' => 139, 'name' => 'Aqara Wall Outlet H2 UK', 'label' => 'Indoor Plug _2_', 'updated' => 1000, 'info' => $plugB],
    ['nodeId' => 99, 'name' => 'Kamera WLAN', 'updated' => 1000, 'info' => ConnectionInfo::parse(['ConnectionDetailList' => [['Property' => 'Verbindungstyp', 'Value' => 'WLAN']]])],
], 0, 2000, $known);
$s = $b->build();
$byName = array_column($s['nodes'], null, 'name');
check(isset($byName['Outdoor Plug _7_ Teich'], $byName['Aqara HubM100 #BA4F'], $byName['Outdoor Plug _5_'], $byName['Indoor Plug _2_'], $byName['Dimmer Flur'], $byName['Radiator Thermostat Keller'])
    && !isset($byName['Kamera WLAN']) && count($s['nodes']) === 7, 'ingest nodes ' . json_encode(array_keys($byName)));
check(!empty($byName['Aqara HubM100 #BA4F']['borderRouter']) && $byName['Aqara HubM100 #BA4F']['role'] === 'router' && $byName['Aqara HubM100 #BA4F']['origin'] === 'foreign', 'hub BR');
check($byName['Outdoor Plug _7_ Teich']['role'] === 'end_device', 'plug 7 stays end device');
check($byName['Dimmer Flur']['origin'] === 'matter' && $byName['Dimmer Flur']['nodeId'] === 30, 'known neighbor');
$linkOf = function (string $a, string $b) use ($s) { foreach ($s['links'] as $l) { if (($l['source'] === $a && $l['target'] === $b) || ($l['source'] === $b && $l['target'] === $a)) return $l; } return null; };
$w = $linkOf('node:15', 'node:140');
check($w !== null && $w['kind'] === 'child' && $w['parent'] === 'node:140' && $w['rssi'] === -46, 'ambiguous parent resolved by back-reference ' . json_encode($w));
check($linkOf('node:15', 'node:141') === null && $linkOf('node:15', 'node:139') === null, 'no wrong plug');
$p7 = $linkOf('node:141', ConnectionInfo::key('Aqara HubM100 #BA4F'));
check($p7 !== null && $p7['kind'] === 'child' && $p7['rssi'] === -82 && $p7['lqi'] === 2, 'parent link metrics');
check($linkOf('node:141', 'node:30')['kind'] === 'range', 'range link');
check($s['network']['name'] === 'AqaraHome-6b39', 'network');
// Mehrdeutiger Name ohne Rückmeldung bleibt Sammelknoten
$b = new TopologyBuilder();
ConnectionInfo::ingest($b, [['nodeId' => 15, 'name' => 'Radiator Thermostat W600', 'updated' => 1000, 'info' => $w600]], 0, 2000, $known);
check(isset(array_column($b->build()['nodes'], null, 'id')[ConnectionInfo::key('Aqara Wall Outlet H2 UK') . '@15']), 'ambiguous placeholder');
$b = new TopologyBuilder();
ConnectionInfo::ingest($b, [['nodeId' => 141, 'name' => 'P', 'updated' => 1000, 'info' => $i7]], 600, 5000);
check(!empty(array_column($b->build()['nodes'], null, 'name')['P']['stale']), 'stale');

// Echte Symcon-Texte: „Nutzt dieses Gerät als Router“ ist ein Kind
check(ConnectionInfo::relation('Nutzt dieses Gerät als Router') === 'child' && ConnectionInfo::relation('Benachbarter Router') === 'neighbor'
    && ConnectionInfo::relation('Verbindet dieses Gerät mit dem Netzwerk') === 'parent', 'relation texts');
// Mehrdeutiges Elternteil: die Steckdose, die den Sensor als Kind meldet, gewinnt gegen eine, die ihn nur als Nachbarn sieht
$sensor = ConnectionInfo::parse(['ConnectionDetailList' => [['Property' => 'Rolle', 'Value' => 'Batteriebetriebenes Gerät']],
    'ConnectionPathHint' => 'Das Gerät ist über "Aqara Wall Outlet H2 UK" verbunden, welches die Daten an einen Border Router weiterleitet.',
    'ConnectionNeighborList' => [['Device' => 'Aqara Wall Outlet H2 UK', 'Quality' => 'Sehr gut', 'Signal' => '-59 dBm', 'Type' => 'Verbindet dieses Gerät mit dem Netzwerk']]]);
$near = ConnectionInfo::parse(['ConnectionDetailList' => [['Property' => 'Rolle', 'Value' => 'Router']],
    'ConnectionNeighborList' => [['Device' => 'Aqara Door and Window Sensor P2', 'Quality' => 'Sehr gut', 'Signal' => '-59 dBm', 'Type' => 'Benachbarter Router']]]);
$real = ConnectionInfo::parse(['ConnectionDetailList' => [['Property' => 'Rolle', 'Value' => 'Router']],
    'ConnectionNeighborList' => [['Device' => 'Aqara Door and Window Sensor P2', 'Quality' => 'Sehr gut', 'Signal' => '-70 dBm', 'Type' => 'Nutzt dieses Gerät als Router']]]);
$b = new TopologyBuilder();
ConnectionInfo::ingest($b, [
    ['nodeId' => 75, 'name' => 'Aqara Door and Window Sensor P2', 'label' => '2_Aqara Door and Window Sensor P2', 'updated' => 1000, 'info' => $sensor],
    ['nodeId' => 143, 'name' => 'Aqara Wall Outlet H2 UK', 'label' => 'Outdoor Plug _3_', 'updated' => 1000, 'info' => $near],
    ['nodeId' => 97, 'name' => 'Aqara Wall Outlet H2 UK', 'label' => 'Outdoor Plug _2_', 'updated' => 1000, 'info' => $real],
], 0, 2000, [['nodeId' => 72, 'name' => 'Aqara Door and Window Sensor P2', 'label' => '4_Sensor']]);
$s = $b->build();
$linkOf = function (string $a, string $c) use ($s) { foreach ($s['links'] as $l) { if (($l['source'] === $a && $l['target'] === $c) || ($l['source'] === $c && $l['target'] === $a)) return $l; } return null; };
$l = $linkOf('node:75', 'node:97');
check($l !== null && $l['kind'] === 'child' && $l['parent'] === 'node:97', 'parent via child report ' . json_encode($l));
check(($linkOf('node:75', 'node:143')['kind'] ?? null) !== 'child', 'neighbor-only plug is not parent');
check(!isset(array_column($s['nodes'], null, 'id')[ConnectionInfo::key('Aqara Wall Outlet H2 UK') . '@75']), 'no placeholder when resolvable');

echo "$total Prüfungen, $fails Fehler\n";
exit($fails ? 1 : 0);
