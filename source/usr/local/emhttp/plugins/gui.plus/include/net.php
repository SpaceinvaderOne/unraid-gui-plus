<?php
/* GUI Plus
 * Copyright 2026, SpaceinvaderOne
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License version 3, as published
 * by the Free Software Foundation.
 *
 * Network work done by this server, never the browser: wake packets and
 * checking whether another server's webGUI answers.
 */

require_once __DIR__ . '/lib.php';

function cts_magic_packet(string $mac): ?string {
  $mac = cts_normalise_mac($mac);
  if ($mac === null) return null;
  return str_repeat("\xFF", 6) . str_repeat(hex2bin(str_replace(':', '', $mac)), 16);
}

/*
 * Where to send the wake packet for a server, as a list of [host, port].
 * A relay ("host" or "host:port") is sent to directly. Otherwise the packet is
 * broadcast on every local IPv4 network, plus the limited broadcast address.
 */
function cts_wake_targets(array $server, ?array $broadcasts = null): array {
  $via = $server['wakeVia'] ?? '';
  if ($via !== '') {
    if (preg_match('/^(.+):(\d{1,5})$/', $via, $m)) return [[$m[1], (int)$m[2]]];
    return [[$via, 9]];
  }
  $out = [];
  foreach ($broadcasts ?? cts_local_broadcasts() as $b) $out[] = [$b, 9];
  $out[] = ['255.255.255.255', 9];
  return $out;
}

// Directed broadcast address of each local IPv4 network on a real interface.
function cts_local_broadcasts(): array {
  $out = [];
  exec('ip -4 -o addr show 2>/dev/null', $lines);
  foreach ($lines as $line) {
    // "3: br0    inet 192.0.2.10/24 brd 192.0.2.255 scope global br0"
    if (!preg_match('/^\d+:\s+(\S+)\s+inet\s+\S+\s+brd\s+(\d+\.\d+\.\d+\.\d+)/', $line, $m)) continue;
    $if = $m[1];
    // Interfaces the host makes for itself, not the user's network.
    if (preg_match('/^(lo|docker\d*|br-[0-9a-f]{12}|virbr|veth|vnet|wg|tailscale|shim-)/', $if)) continue;
    $out[] = $m[2];
  }
  return array_values(array_unique($out));
}

/*
 * Send the wake packet. Returns [ok, message]. Sent three times, a moment
 * apart: a single UDP datagram is easily lost and costs nothing to repeat.
 */
function cts_wake(array $server, int $repeat = 3): array {
  if (($server['mac'] ?? '') === '') return [false, "No MAC address is set for {$server['name']}, so it can't be woken."];
  $pkt = cts_magic_packet($server['mac']);
  if ($pkt === null) return [false, "The MAC address for {$server['name']} isn't valid."];
  if (!function_exists('socket_create')) return [false, "PHP sockets are not available on this server."];
  $s = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
  if (!$s) return [false, "Couldn't open a network socket to send the wake packet."];
  socket_set_option($s, SOL_SOCKET, SO_BROADCAST, 1);
  $sent = 0;
  $targets = cts_wake_targets($server);
  for ($i = 0; $i < $repeat; $i++) {
    foreach ($targets as [$host, $port]) {
      $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
      if (!filter_var($ip, FILTER_VALIDATE_IP)) continue;
      if (@socket_sendto($s, $pkt, strlen($pkt), 0, $ip, $port) === strlen($pkt)) $sent++;
    }
    if ($i < $repeat - 1) usleep(150000);
  }
  socket_close($s);
  if ($sent === 0) return [false, "The wake packet for {$server['name']} couldn't be sent. Check this server's network settings, or set \"wake via\" to a relay."];
  return [true, "Wake packet sent to {$server['name']}."];
}

/*
 * Does the server's webGUI answer? Any HTTP response counts, including a
 * redirect to the login page. Certificates are not checked: this only asks
 * whether something is answering, and Unraid commonly uses self-signed or
 * myunraid.net certificates. Nothing is sent but a HEAD request.
 */
function cts_is_up(string $url, int $timeoutMs = 2500): bool {
  if (!cts_valid_url($url)) return false;
  $c = curl_init($url);
  curl_setopt_array($c, [
    CURLOPT_NOBODY => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
    CURLOPT_TIMEOUT_MS => $timeoutMs + 1500,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => 0,
    CURLOPT_PROXY => '',
    CURLOPT_NOPROXY => '*',
    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
  ]);
  curl_exec($c);
  $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
  return $code > 0;
}
