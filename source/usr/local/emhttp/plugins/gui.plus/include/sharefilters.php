<?php
/* GUI Plus: read-only share filter metadata. GPL-3.0. */
function cts_share_filter_metadata(array $shares, array $smb, array $nfs, array $var): array {
  $out = [];
  foreach ($shares as $name => $s) {
    $primary = trim((string)($s['cachePool'] ?? ''));
    $secondary = trim((string)($s['cachePool2'] ?? '')) ?: 'Array';
    $mode = $s['useCache'] ?? 'no';
    $storage = $mode === 'no' ? [$secondary] : ($mode === 'only' ? [$primary] : [$primary, $secondary]);
    $out[$name] = [
      'storage' => array_values(array_unique(array_filter($storage))),
      'smb' => ($var['shareSMBEnabled'] ?? '') === 'yes' && in_array($smb[$name]['export'] ?? '', ['e', 'eh'], true),
      'nfs' => ($var['shareNFSEnabled'] ?? '') === 'yes' && in_array($nfs[$name]['export'] ?? '', ['e', 'eh'], true),
    ];
  }
  return $out;
}
