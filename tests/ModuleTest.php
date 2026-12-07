<?php
declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(static function (int $n, string $t, string $f, int $l): bool {
    if ($n & (E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_ERROR)) throw new ErrorException($t, 0, $n, $f, $l);
    return false;
});
require_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../MatterThreadMap/module.php';

class Harness extends MatterThreadMap {
    public array $visu = [];
    protected function UpdateVisualizationValue($Value) { $this->visu[] = $Value; return true; }
}
function MTM_UpdateMap(int $id): bool { return IPS\InstanceManager::getInstanceInterface($id)->UpdateMap(); }
IPS\Kernel::reset();
$mod = json_decode(file_get_contents(__DIR__ . '/../MatterThreadMap/module.json'), true);
$id = IPS\ObjectManager::registerObject(1);
IPS\InstanceManager::createInstance($id, ['ModuleID' => $mod['id'], 'ModuleName' => $mod['name'], 'ModuleType' => 3, 'Class' => Harness::class]);
$i = IPS\InstanceManager::getInstanceInterface($id);
$i->ApplyChanges();
$ok = $i->UpdateMap();
$snap = json_decode($i->GetSnapshot(), true);
$tile = $i->GetVisualizationTile();
$form = json_decode($i->GetConfigurationForm(), true);
$fails = 0;
foreach ([
  'UpdateMap' => $ok === true,
  'snapshot nodes' => ($snap['stats']['nodes'] ?? 0) === 13,
  'tile has data' => str_contains($tile, '"MyHome-Thread"') && !str_contains($tile, '/*SNAPSHOT*/'),
  'visu message' => str_contains(end($i->visu), '"snapshot"'),
  'form status label' => str_contains(json_encode($form, JSON_UNESCAPED_UNICODE), 'Keine Matter-Lesefunktion gefunden'),
] as $name => $res) { if (!$res) { $fails++; echo "FEHLER: $name\n"; } }
echo "Modultest: ", $fails ? "$fails Fehler" : "ok", "\n";
exit($fails ? 1 : 0);
