<?php
/* GUI Plus: aggregate native Main storage figures. GPL-3.0. */
function cts_storage_totals(array $disks, string $scope = ""): array {
  $hasArray=$hasPools=false;
  $total = 0; $used = 0; $free = 0; $count = 0; $missing = 0;
  foreach ($disks as $name => $d) {
    $type = $d['type'] ?? '';
    // ZFS subpools (tank~special) are part of their pool, not storage of their own.
    if (!in_array($type, ['Data', 'Cache'], true) || str_contains((string)$name, '~')) continue;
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
  return ['total' => (int)$total, 'used' => (int)$used, 'free' => (int)$free,
    'hasArray'=>$hasArray,'hasPools'=>$hasPools,'count' => $count, 'partial' => $missing > 0,
    'pct' => $total > 0 ? (int)round(100 * $used / $total) : 0];
}
