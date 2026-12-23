<?php
/* GUI Plus
 * Copyright 2026, SpaceinvaderOne
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License version 3, as published
 * by the Free Software Foundation.
 *
 * Quick menus: the favourites shown under the Docker and VMs tabs. State and
 * start/stop go through Unraid's own Docker and VM classes, so they behave
 * exactly like Unraid's buttons. Only favourites saved in the config can be
 * controlled from here.
 */

require_once __DIR__ . '/lib.php';

const CTS_QUICK_TABS = ['Docker' => 'container', 'VMs' => 'vm'];

/*
 * Unraid's files set their variables ($lv, $dockerManPaths, $var...) in the
 * global scope when included at the top level. Included from inside a
 * function they would land in that function's scope instead, so pull every
 * global in first and push anything new back out afterwards.
 */
function cts_require_global(string $file): void {
  extract($GLOBALS, EXTR_REFS | EXTR_SKIP);
  $before = get_defined_vars();
  require_once $file;
  foreach (get_defined_vars() as $k => $v) {
    if ($k === 'before' || $k === 'file' || array_key_exists($k, $before)) continue;
    $GLOBALS[$k] = $v;
  }
}

function cts_valid_container_name($v): bool {
  return is_string($v) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/', $v) === 1;
}

// VM names may contain spaces and most punctuation; refuse control characters
// and anything that could not be a libvirt domain name.
function cts_valid_vm_name($v): bool {
  return is_string($v) && $v !== '' && strlen($v) <= 200 && !preg_match('/[\x00-\x1f\x7f\/]/', $v) && trim($v) === $v;
}

function cts_validate_quick($q): array {
  $out = [];
  if (!is_array($q)) return $out;
  foreach (CTS_QUICK_TABS as $tab => $kind) {
    $list = [];
    foreach (array_slice(is_array($q[$tab] ?? null) ? $q[$tab] : [], 0, 30) as $n) {
      $ok = $kind === 'container' ? cts_valid_container_name($n) : cts_valid_vm_name($n);
      if ($ok && !in_array($n, $list, true)) $list[] = $n;
    }
    if ($list) $out[$tab] = $list;
  }
  return $out;
}

/* ---------- Unraid's Docker and VM code, loaded only when needed ---------- */

// Same "is the service running" test Unraid uses: the pid file names a live process.
function cts_service_running(string $pidfile): bool {
  $pid = trim((string)@file_get_contents($pidfile));
  return $pid !== '' && ctype_digit($pid) && is_dir("/proc/$pid");
}

// Unraid's Docker and VM code expects to run inside the webGUI: its helpers
// loaded and $docroot set, in the global scope. These loaders provide that.
function cts_unraid_env(): string {
  $docroot = $GLOBALS['docroot'] ?? ($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '/usr/local/emhttp';
  $GLOBALS['docroot'] = $docroot;
  if (is_file("$docroot/webGui/include/Helpers.php")) require_once "$docroot/webGui/include/Helpers.php";
  return $docroot;
}

function cts_docker(): ?array {
  static $env = null;
  if ($env !== null) return $env ?: null;
  $env = [];
  $dir = (getenv('CTS_DOCROOT') ?: '/usr/local/emhttp') . '/plugins/dynamix.docker.manager/include';
  if (!is_file("$dir/DockerClient.php") || !cts_service_running('/var/run/dockerd.pid')) return null;
  cts_unraid_env();
  cts_require_global("$dir/DockerClient.php");
  if (!class_exists('DockerClient')) return null;
  $env = ['client' => new DockerClient(), 'paths' => $GLOBALS['dockerManPaths'] ?? []];
  return $env;
}

function cts_libvirt() {
  static $lv = null;
  if ($lv !== null) return $lv ?: null;
  $lv = false;
  $dir = (getenv('CTS_DOCROOT') ?: '/usr/local/emhttp') . '/plugins/dynamix.vm.manager/include';
  if (!is_file("$dir/libvirt_helpers.php") || !cts_service_running('/var/run/libvirt/libvirtd.pid')) return null;
  cts_unraid_env();
  cts_require_global("$dir/libvirt_helpers.php");
  $obj = $GLOBALS['lv'] ?? null;
  if (!$obj || !method_exists($obj, 'enabled') || !$obj->enabled()) return null;
  $lv = $obj;
  return $lv;
}

// Every container on this server: name => [state, url].
function cts_containers(): array {
  $env = cts_docker();
  if (!$env) return [];
  $info = [];
  if (!empty($env['paths']['webui-info']) && class_exists('DockerUtil')) $info = (array)DockerUtil::loadJSON($env['paths']['webui-info']);
  $out = [];
  foreach ($env['client']->getDockerContainers() as $c) {
    $state = $c['Running'] ? ($c['Paused'] ? 'paused' : 'running') : 'stopped';
    // Unraid stores the resolved web address once the container has run;
    // an unresolved template ([IP], [PORT:n]) is not a usable link.
    $url = (string)($info[$c['Name']]['url'] ?? '');
    $url = html_entity_decode($url);
    if ($url === '' || strpos($url, '[') !== false || !cts_valid_url($url)) $url = '';
    $out[$c['Name']] = ['state' => $state, 'url' => $url, 'id' => $c['Id']];
  }
  return $out;
}

// Every VM on this server: name => state.
function cts_vms(): array {
  $lv = cts_libvirt();
  if (!$lv) return [];
  $out = [];
  foreach ($lv->get_domains() ?: [] as $name) $out[$name] = cts_vm_state((string)$lv->domain_get_state($name));
  return $out;
}

// Hardware assigned as libvirt hostdevs (PCI, USB, mediated devices, etc.).
// Invalid/unreadable definitions are unknown, never "without passthrough".
function cts_vm_has_passthrough(string $xml): ?bool {
  if (trim($xml) === '') return null;
  $previous = libxml_use_internal_errors(true);
  try {
    $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
    if (!$doc || $doc->getName() !== 'domain') return null;
    return count($doc->xpath('/domain/devices/hostdev') ?: []) > 0;
  } finally {
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
  }
}

// Virtual display combinations and assigned display-class PCI devices.
// PCI addresses distinguish multiple identical GPUs. Non-display hostdevs
// remain hardware passthrough, but are not graphics filter options.
function cts_vm_graphics(string $xml, array $pci = []): array {
  $previous = libxml_use_internal_errors(true);
  try {
    $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
    if (!$doc || $doc->getName() !== 'domain') return [];
    $labels = [];
    $models = [];
    foreach ($doc->xpath('/domain/devices/video/model') ?: [] as $model) {
      $type = (string)$model['type'];
      if ($type !== '' && $type !== 'none') $models[] = strtoupper($type);
    }
    foreach ($doc->xpath('/domain/devices/graphics') ?: [] as $graphics) {
      $type = strtoupper((string)$graphics['type']);
      if ($type === '') continue;
      $labels[] = $type . ($models ? ' · ' . implode(' / ', array_unique($models)) : '');
    }
    foreach ($doc->xpath('/domain/devices/hostdev[@type="pci"]/source/address') ?: [] as $address) {
      $id = sprintf('%04x:%02x:%02x.%x', hexdec((string)$address['domain']), hexdec((string)$address['bus']), hexdec((string)$address['slot']), hexdec((string)$address['function']));
      $device = $pci[$id] ?? $pci[substr($id, 5)] ?? null;
      if (!$device || ($device['class'] ?? '') !== 'vga') continue;
      $labels[] = 'GPU · ' . ($device['name'] ?? 'Display device') . ' [' . $id . ']';
    }
    return array_values(array_unique($labels ?: ['No graphics']));
  } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
}

function cts_vm_filter_metadata(bool $graphics=true,bool $hardware=true): array {
  $lv = cts_libvirt();
  if (!$lv) return [];
  $out = [];
  $pci = $graphics && function_exists('getValidPCIDevices') ? getValidPCIDevices() : [];
  foreach ($lv->get_domains() ?: [] as $name) {
    $xml = $hardware||$graphics?$lv->domain_get_xml($name):'';
    $auto = $lv->domain_get_autostart($name);
    $out[$name] = ['state' => cts_vm_state((string)$lv->domain_get_state($name)),
      'autostart' => (bool)$auto,
      'passthrough' => $hardware&&cts_vm_has_passthrough(is_string($xml) ? $xml : ''),
      'graphics' => $graphics?cts_vm_graphics(is_string($xml) ? $xml : '', $pci):[]];
  }
  return $out;
}

// libvirt's states, as the three the menu shows.
function cts_vm_state(string $s): string {
  switch ($s) {
    case 'running': case 'blocked': case 'shutdown': return 'running';
    case 'paused': case 'pmsuspended': return 'paused';
    default: return 'stopped';
  }
}

/*
 * The quick menu for one tab, as the browser shows it. Favourites that no
 * longer exist are listed as missing rather than silently dropped.
 */
function cts_quick_menu(array $cfg, string $tab): array {
  $kind = CTS_QUICK_TABS[$tab] ?? null;
  $names = $cfg['bar']['quick'][$tab] ?? [];
  if (!$kind || !$names) return [];
  $all = $kind === 'container' ? cts_containers() : cts_vms();
  $out = [];
  foreach ($names as $n) {
    if (!isset($all[$n])) { $out[] = ['name' => $n, 'state' => 'missing']; continue; }
    $row = ['name' => $n, 'state' => $kind === 'container' ? $all[$n]['state'] : $all[$n]];
    if ($kind === 'container' && $row['state'] === 'running' && $all[$n]['url'] !== '') $row['url'] = $all[$n]['url'];
    if ($kind === 'vm' && $row['state'] === 'running' && ($c = cts_vm_console($n)) !== '') $row['console'] = $c;
    if ($kind === 'vm' && $row['state'] === 'running' && cts_stop_failed($n)) $row['stuck'] = true;
    // The argument the task tray job takes for this favourite.
    $row['key'] = rtrim(strtr(base64_encode($n), '+/', '-_'), '=');
    $out[] = $row;
  }
  return $out;
}

/*
 * The web console address for a running VM, built the same way as Unraid's
 * own VMs page (VMMachines.php): its noVNC or SPICE page, through Unraid's
 * /wsproxy, on the host the browser is using. Empty when the VM has no
 * virtual display.
 */
function cts_vm_console(string $name, ?string $host = null): string {
  $lv = cts_libvirt();
  if (!$lv) return '';
  $port = (int)$lv->domain_get_vnc_port($name);
  if ($port <= 0) return '';
  $proto = (string)$lv->domain_get_vmrc_protocol($name);
  if (!in_array($proto, ['vnc', 'spice'], true)) return '';
  $host = $host ?? (string)($_SERVER['HTTP_HOST'] ?? '');
  if ($host === '' || !preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) return '';
  $url = "/plugins/dynamix.vm.manager/$proto.html?autoconnect=true&host=" . rawurlencode($host);
  if ($proto === 'vnc') {
    $ws = (int)$lv->domain_get_ws_port($name);
    if ($ws <= 0) return '';
    return $url . "&resize=scale&port=&path=/wsproxy/$ws/";
  }
  return $url . '&vmname=' . rawurlencode($name) . "&port=/wsproxy/$port/";
}

/*
 * Start or stop one favourite. Returns [ok, message, newState].
 * "stop" is a clean shutdown; "kill" (VMs only) is offered when that fails.
 */
function cts_quick_act(array $cfg, string $tab, string $name, string $act): array {
  if(!gp_master_enabled())return [false,'GUI Plus is switched off.',null];
  $kind = CTS_QUICK_TABS[$tab] ?? null;
  if (!$kind || !in_array($name, $cfg['bar']['quick'][$tab] ?? [], true)) return [false, 'That is not one of your favourites.', null];
  if(empty(cts_features($cfg['bar'])[$tab==='Docker'?'docker':'vms']['quick']))return [false,'Favourites are disabled.',null];
  if (!in_array($act, ['start', 'stop', 'kill'], true)) return [false, 'Unknown action.', null];

  if ($kind === 'container') {
    if ($act === 'kill') return [false, 'Unknown action.', null];
    $all = cts_containers();
    if (!isset($all[$name])) return [false, "$name no longer exists.", 'missing'];
    $c = cts_docker()['client'];
    $id = $all[$name]['id'];
    // Unraid's client returns true for success, otherwise a message such as
    // "Container already started" (which is also fine).
    $r = $act === 'start' ? $c->startContainer($id) : $c->stopContainer($id);
    $now = cts_containers()[$name]['state'] ?? 'stopped';
    $want = $act === 'start' ? 'running' : 'stopped';
    if ($r === true || $now === $want) return [true, '', $now];
    return [false, is_string($r) && $r !== '' ? strip_tags($r) : ($act === 'start' ? "$name could not be started." : "$name could not be stopped."), $now];
  }

  $lv = cts_libvirt();
  if (!$lv) return [false, 'The VM service is not running.', null];
  if (!isset(cts_vms()[$name])) return [false, "$name no longer exists.", 'missing'];
  $state = fn() => cts_vm_state((string)$lv->domain_get_state($name));
  if ($act === 'start') {
    $ok = $lv->domain_start($name);
  } elseif ($act === 'stop') {
    $ok = $lv->domain_shutdown($name);
    // Same wait as Unraid's own Stop: up to 30 s for the guest to power off.
    for ($n = 30; $ok && $n > 0 && $state() === 'running'; $n--) sleep(1);
    if ($ok && $state() === 'running') {
      cts_mark_stop_failed($name);
      return [false, "$name didn't shut down within 30 seconds. The guest may be ignoring the request.", 'running'];
    }
  } else {
    $ok = $lv->domain_destroy($name);
  }
  $now = $state();
  if ($ok) return [true, '', $now];
  $verb = ['start' => 'started', 'stop' => 'stopped', 'kill' => 'force stopped'][$act];
  return [false, (string)($lv->get_last_error() ?: "$name could not be $verb."), $now];
}

/*
 * VMs whose clean stop failed recently. The stop runs in the task tray, so
 * the menu that offered it may be gone; this lets the next menu offer Force
 * stop. Kept in RAM for ten minutes.
 */
function cts_stop_failed_file(): string { return cts_paths()['work'] . '/stop-failed.json'; }

function cts_mark_stop_failed(string $name): void {
  $f = cts_stop_failed_file();
  $d = json_decode((string)@file_get_contents($f), true) ?: [];
  $d[$name] = time();
  if (!is_dir(dirname($f))) @mkdir(dirname($f), 0700, true);
  cts_write_file($f, json_encode($d), 0600);
}

function cts_stop_failed(string $name): bool {
  $d = json_decode((string)@file_get_contents(cts_stop_failed_file()), true) ?: [];
  return isset($d[$name]) && time() - (int)$d[$name] < 600;
}

// Published LAN-side ports only, not internal ports or host socket discovery.
function cts_container_port_ranges(array $ports, string $mode): array {
  if ($mode === 'host') return [];
  $out = [];
  foreach ($ports as $p) {
    if (!is_array($p)) continue;
    foreach (['PublicPort'] as $key) {
      $v = (string)($p[$key] ?? '');
      if (!preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/', $v, $m)) continue;
      $start = (int)$m[1]; $end = isset($m[2]) ? (int)$m[2] : $start;
      if ($start < 1 || $end > 65535 || $start > $end) continue;
      $pair = [$start, $end];
      if (!in_array($pair, $out, true)) $out[] = $pair;
    }
  }
  return $out;
}

// Unraid's cached update status: unknown must never mean up to date.
function cts_container_update_state($updated, string $networkMode = ''): string {
  if (substr($networkMode, -4) === ':???') return 'unknown';
  if ($updated === 'true') return 'current';
  if ($updated === 'false') return 'available';
  return 'unknown';
}

/* ---------- Docker storage usage ---------- */

/*
 * How full the Docker storage is. Unraid mounts it at /var/lib/docker
 * whichever type is set in Docker settings (DOCKER_IMAGE_TYPE: '' btrfs vDisk,
 * 'xfs' vDisk, 'folder' directory), so one df answers for all three. For a
 * directory, the space is the disk's, shared with whatever else is on it.
 * Returns null when Docker isn't running.
 */
function cts_docker_usage(?string $cfgFile = null, ?string $mount = null): ?array {
  $cfgFile = $cfgFile ?? (getenv('CTS_DOCKER_CFG') ?: '/boot/config/docker.cfg');
  $mount = $mount ?? (getenv('CTS_DOCKER_MOUNT') ?: '/var/lib/docker');
  $cfg = (array)@parse_ini_file($cfgFile);
  if (($cfg['DOCKER_ENABLED'] ?? '') !== 'yes') return null;
  if (!getenv('CTS_DOCKER_MOUNT') && !cts_is_mountpoint($mount)) return null;
  $total = @disk_total_space($mount);
  $free = @disk_free_space($mount);
  if (!$total || $free === false) return null;
  $type = (string)($cfg['DOCKER_IMAGE_TYPE'] ?? '');
  $dir = $type === 'folder';
  $path = (string)($cfg['DOCKER_IMAGE_FILE'] ?? '');
  $where = cts_docker_where($path);
  return [
    'kind' => $dir ? 'directory' : 'vdisk',
    'fs' => $dir ? '' : ($type === 'xfs' ? 'xfs' : 'btrfs'),
    'path' => $path,
    'where' => $where,
    'total' => (int)$total,
    'free' => (int)$free,
    'used' => (int)($total - $free),
    'pct' => (int)round(100 * ($total - $free) / $total),
  ];
}

/*
 * The pool or disk holding the Docker vDisk or directory, for the label.
 * Never probe physical mounts for a user-share path: this can wake disks.
 */
function cts_docker_where(string $path, string $mnt = '/mnt'): string {
  $prefix = rtrim($mnt, '/') . '/';
  if (strpos($path, $prefix) !== 0) return '';
  $parts = explode('/', rtrim(substr($path, strlen($prefix)), '/'), 2);
  if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') return '';
  return in_array($parts[0], ['user','user0'], true) ? '' : $parts[0];
}

// Load Unraid's helpers with its display preferences and translation layer.
function cts_usage_helpers(): bool {
  global $docroot, $display;
  $docroot = getenv('CTS_HELPER_ROOT') ?: '/usr/local/emhttp';
  if (!is_file("$docroot/webGui/include/Helpers.php")) return false;
  require_once "$docroot/webGui/include/Helpers.php";
  require_once "$docroot/webGui/include/Translations.php";
  $display = parse_plugin_cfg('dynamix', true)['display'] ?? [];
  return true;
}

// Use the native formatter on Unraid; the portable fallback is for tests.
function cts_bytes(int $b): string {
  if (cts_usage_helpers()) {
    $unit = '';
    $value = my_scale($b, $unit, 1);
    return trim("$value $unit");
  }
  $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB']; $i = 0; $v = (float)$b;
  while ($v >= 1000 && $i < count($units) - 1) { $v /= 1000; $i++; }
  return ($i === 0 ? (string)(int)$v : number_format($v, 1)) . ' ' . $units[$i];
}

/*
 * The bar colour class, by the same rules as Unraid's usage_color() for disks:
 * the warning and critical levels from Display Settings, and no colour when
 * Display Settings asks for plain bars.
 */
function cts_usage_color(int $pct, ?array $display = null): string {
  if ($display === null && cts_usage_helpers()) {
    $thresholds = $GLOBALS['display'];
    return usage_color($thresholds, $pct, false);
  }
  $display = $display ?? (array)(@parse_ini_file(getenv('CTS_DYNAMIX_CFG') ?: '/boot/config/plugins/dynamix/dynamix.cfg', true)['display'] ?? []);
  $text = (int)($display['text'] ?? 0);
  if ($text === 1 || intdiv($text, 10) === 1) return '';
  $critical = (int)($display['critical'] ?? 90);
  $warning = (int)($display['warning'] ?? 70);
  if ($critical > 0 && $pct >= $critical) return 'redbar';
  if ($warning > 0 && $pct >= $warning) return 'orangebar';
  return 'greenbar';
}

function cts_is_mountpoint(string $path): bool {
  foreach (@file('/proc/self/mounts', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $f = explode(' ', $line);
    if (($f[1] ?? '') === $path) return true;
  }
  return false;
}

/* ---------- server status for the menu bar ---------- */

/*
 * Check several servers at once. Returns id => up. Runs the checks in
 * parallel so a bar with three asleep servers costs one timeout, not three.
 */
function cts_up_many(array $servers, int $timeoutMs = 2000): array {
  $mh = curl_multi_init();
  $handles = [];
  foreach ($servers as $s) {
    if (!cts_valid_url($s['url'])) continue;
    $c = curl_init($s['url']);
    curl_setopt_array($c, [
      CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs, CURLOPT_TIMEOUT_MS => $timeoutMs + 1000,
      CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
      CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
      CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    curl_multi_add_handle($mh, $c);
    $handles[$s['id']] = $c;
  }
  do {
    $st = curl_multi_exec($mh, $running);
    if ($running) curl_multi_select($mh, 0.2);
  } while ($running && $st === CURLM_OK);
  $out = [];
  foreach ($handles as $id => $c) {
    $out[$id] = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE) > 0;
    curl_multi_remove_handle($mh, $c);
  }
  curl_multi_close($mh);
  return $out;
}
