<?php
/* GUI Plus
 * Copyright 2026, SpaceinvaderOne
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License version 3, as published
 * by the Free Software Foundation.
 */

// No DNS, URL requests or neighbour probes. A digest selects a cached entry;
// it is not an access token. Only the kernel supplies addresses to iproute2.
function gp_server_assist_key(string $key): array {
  $mac = gp_assist_cached_mac($key, 'gp_assist_ip', 'gp_assist_lan');
  return ['mac' => $mac, 'name' => '', 'message' => $mac !== ''
    ? 'Found a MAC in this server’s neighbour cache. Check it before saving.'
    : 'No recent, unambiguous LAN entry found. Enter the MAC manually.'];
}

function gp_assist_ip(array $args): ?array {
  if (!function_exists('proc_open')) return null;
  foreach (['/sbin/ip', '/usr/sbin/ip', '/bin/ip', '/usr/bin/ip'] as $ip) {
    if (!is_executable($ip)) continue;
    $proc = @proc_open([$ip, '-j', '-4', ...$args], [0 => ['file', '/dev/null', 'r'],
      1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!$proc) return null;
    $json = stream_get_contents($pipes[1], 1048577);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0 || $json === false || strlen($json) > 1048576) return null;
    $rows = json_decode($json, true);
    return is_array($rows) && array_is_list($rows) ? $rows : null;
  }
  return null;
}

// Unraid's br0 may sit on bond0. Require a physical Ethernet uplink, not
// just an interface name which happens to look like a LAN bridge.
function gp_assist_lan(string $dev, int $depth = 0): bool {
  if ($depth > 2 || !preg_match('/^(?:br|bond|eth)[0-9]+$/D', $dev)) return false;
  $base = '/sys/class/net/' . $dev;
  if (str_starts_with($dev, 'eth')) return is_dir($base . '/device');
  if (!is_dir($base . (str_starts_with($dev, 'br') ? '/bridge' : '/bonding'))) return false;
  foreach (glob($base . '/lower_*') ?: [] as $lower) {
    if (gp_assist_lan(substr(basename($lower), 6), $depth + 1)) return true;
  }
  return false;
}

function gp_assist_cached_mac(string $key, callable $query, callable $lan): string {
  if (!preg_match('/^[a-f0-9]{64}$/D', $key)) return '';
  $neighbours = $query(['neigh', 'show', 'nud', 'all']) ?? [];
  $match = null;
  foreach ($neighbours as $row) {
    $ip = $row['dst'] ?? '';
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ||
        !preg_match('/^(?:10|172\.(?:1[6-9]|2\d|3[01])|192\.168)\./', $ip) ||
        !hash_equals($key, hash('sha256', $ip))) continue;
    if ($match !== null) return '';
    $match = $row;
  }
  if (($match['state'] ?? []) !== ['REACHABLE'] || !empty($match['router']) ||
      in_array('router', $match['flags'] ?? [], true)) return '';
  $ip = $match['dst'];
  $mac = strtolower($match['lladdr'] ?? '');
  $dev = $match['dev'] ?? '';
  if (!preg_match('/^[a-f0-9][02468ace](?::[a-f0-9]{2}){5}$/D', $mac) ||
      $mac === '00:00:00:00:00:00' || !$lan($dev)) return '';

  // Check the actual policy route, then exclude gateways (including proxy
  // ARP using a known gateway MAC). Never substitute the next hop's MAC.
  $routes = $query(['route', 'get', $ip]);
  if (!$routes || count($routes) !== 1) return '';
  $route = $routes[0];
  if (($route['dst'] ?? '') !== $ip || ($route['dev'] ?? '') !== $dev ||
      ($route['type'] ?? 'unicast') !== 'unicast' || isset($route['gateway']) ||
      isset($route['via']) || isset($route['nhid']) || isset($route['nexthops'])) return '';
  $table = $query(['route', 'show', 'table', 'all']);
  if (!$table) return '';
  $gateways = [];
  $connected = false;
  foreach ($table as $route) {
    foreach ([$route, ...($route['nexthops'] ?? [])] as $hop) {
      if (isset($hop['gateway'])) $gateways[$hop['gateway']] = true;
    }
    if (($route['dev'] ?? '') !== $dev || ($route['protocol'] ?? '') !== 'kernel' ||
        ($route['scope'] ?? '') !== 'link' || ($route['type'] ?? 'unicast') !== 'unicast') continue;
    [$network, $bits] = array_pad(explode('/', $route['dst'] ?? ''), 2, '');
    if (!ctype_digit($bits) || $bits < 1 || $bits > 30 || ip2long($network) === false) continue;
    $mask = -1 << (32 - (int)$bits);
    $address = ip2long($ip);
    if (($address & $mask) === ip2long($network) && ($address & ~$mask) !== 0 &&
        ($address & ~$mask) !== ~$mask) $connected = true;
  }
  if (!$connected || isset($gateways[$ip])) return '';
  foreach ($neighbours as $row) {
    if (($row['dst'] ?? '') !== $ip && strtolower($row['lladdr'] ?? '') === $mac) return '';
  }
  return $mac;
}
