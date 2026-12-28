<?php
/* GUI Plus: aggregate native Main storage figures. GPL-3.0. */
// Unraid stores the boot mode on the first pool member. Shared boot devices
// have a data pool (yes); only dedicated groups have no data filesystem.
function gp_dedicated_boot(array $disks,string $name): bool {
  if(($disks[$name]['type']??'')!=='Cache')return false;
  $primary=preg_replace('/[0-9]+$/D','',$name);
  $row=$disks[$primary]??[];
  return ($row['type']??'')==='Cache'&&strtolower(trim((string)($row['bootPool']??'')))==='dedicated';
}
function cts_storage_totals(array $disks, string $scope = ""): array {
  $hasArray=$hasPools=false;
  $total = 0; $used = 0; $free = 0; $count = 0; $missing = 0;
  foreach ($disks as $name => $d) {
    $type = $d['type'] ?? '';
    if (!in_array($type, ['Data', 'Cache'], true)||gp_dedicated_boot($disks,(string)$name)) continue;
    if ($scope === 'Array' && $type !== 'Data') continue;
    if ($scope !== '' && $scope !== 'Array' && ($type !== 'Cache' || $name !== $scope)) continue;
    // Secondary pool members have no filesystem summary; the pool's first
    // record carries capacity for the whole filesystem.
    if ($type === 'Cache' && !isset($d['fsStatus']) && !isset($d['devices'])) continue;
    if (($d['fsStatus'] ?? '') !== 'Mounted' || !isset($d['fsSize'], $d['fsUsed'], $d['fsFree'])) {
      if ((float)($d['size'] ?? 0) > 0 || (int)($d['devices'] ?? 0) > 0) $missing++;
      continue;
    }
    $total += max(0, (float)$d['fsSize']) * 1024;
    $used += max(0, (float)$d['fsUsed']) * 1024;
    $free += max(0, (float)$d['fsFree']) * 1024;
    if($type==='Data')$hasArray=true;else $hasPools=true;
    $count++;
  }
  $excluded=$scope!==''&&$scope!=='Array'&&gp_dedicated_boot($disks,$scope);
  return ($excluded?['dedicated'=>true]:[])+['total' => (int)$total, 'used' => (int)$used, 'free' => (int)$free,
    'hasArray'=>$hasArray,'hasPools'=>$hasPools,'count' => $count, 'partial' => $missing > 0,
    'pct' => $total > 0 ? (int)round(100 * $used / $total) : 0];
}
