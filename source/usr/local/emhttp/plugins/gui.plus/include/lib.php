<?php
/* GUI Plus
 * Copyright 2026, SpaceinvaderOne
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License version 3, as published
 * by the Free Software Foundation.
 *
 * Core library: the config model, its validation, and the menu pages generated
 * from it. Everything here is pure or works only on the paths in cts_paths(),
 * so the tests can point it at a scratch folder.
 */

const CTS_FORMAT  = 1;
const CTS_NAME    = 'gui.plus';
const CTS_MAX_TABS    = 40;
const CTS_MAX_SERVERS = 40;
// Unraid's own menu uses ranks up to 90; ours follow, in list order.
const CTS_RANK_BASE = 1000;
require_once __DIR__ . '/pages.php';

// Lock outside the work tree: removal can delete the tree but not this inode.
function gp_control_dir(): string {
  return getenv('CTS_WORK') ? dirname(getenv('CTS_WORK')).'/gp-control' : '/run/gui.plus';
}
function gp_removal_gate(): string {return gp_control_dir().'/removing';}
function gp_private_dir(string $path): void {
  clearstatcache(true,$path);
  if(!is_dir($path)&&!@mkdir($path,0700)&&!is_dir($path))throw new RuntimeException('Cannot initialise private runtime storage.');
  $info=@lstat($path);
  $owner=getenv('CTS_WORK')&&function_exists('posix_geteuid')?posix_geteuid():0;
  if(!$info||($info['mode']&0177777)!==0040700||$info['uid']!==$owner||is_link($path)||(!getenv('CTS_WORK')&&realpath($path)!==$path))throw new RuntimeException('Unsafe runtime directory.');
}
function gp_lifecycle(){
  $control=gp_control_dir();gp_private_dir($control);
  $path=$control.'/lifecycle.lock';
  if(is_link($path))throw new RuntimeException('Invalid lifecycle lock.');
  // Close on exec: a command must not pass this lock to processes it leaves
  // running, or updates and removal stay blocked until they end.
  $lock=@fopen($path,'ce');
  if(!$lock||!flock($lock,LOCK_SH|LOCK_NB))throw new RuntimeException('GUI Plus is being updated. Retry shortly.');
  clearstatcache();
  if(file_exists(gp_removal_gate())||(!getenv('CTS_WORK')&&!is_file(dirname(__DIR__).'/VERSION')))throw new RuntimeException('GUI Plus is being removed.');
  $work=cts_paths()['work'];gp_private_dir($work);
  foreach(['banners','share-usage'] as $key)if(file_exists($work.'/'.$key)||is_link($work.'/'.$key))gp_private_dir($work.'/'.$key);
  return $lock;
}
function gp_guard_request(): void {
  try{$GLOBALS['gp_lifecycle_lock']=gp_lifecycle();}
  catch(Throwable $e){http_response_code(503);header('Content-Type: application/json');echo json_encode(['error'=>'GUI Plus is unavailable. Refresh and try again.']);exit;}
}

function cts_paths(): array {
  $root = getenv('CTS_ROOT') ?: '';
  return [
    'config'  => getenv('CTS_CONFIG') ?: '/boot/config/plugins/' . CTS_NAME . '/config.json',
    'pages'   => getenv('CTS_PAGES')  ?: $root . '/usr/local/emhttp/plugins/' . CTS_NAME . '.tabs',
    'work'    => getenv('CTS_WORK')   ?: '/tmp/' . CTS_NAME,
  ];
}

// Menu tabs that can be moved but never hidden: without them there is no way
// back to the settings, or to remove a plugin that has gone wrong.
const CTS_ALWAYS_SHOWN = ['Main', 'Settings', 'Plugins'];

const CTS_FEATURE_KEYS = [
  'docker' => ['name','tags','port','state','network','autostart','updates','quick'],
  'vms' => ['name','tags','state','autostart','hardware','graphics','quick'],
  'shares' => ['name','tags','storage','export'],
  'plugins' => ['name','tags','author','updates'],
];

// Map filter bundles to their visible controls. Saved granular
// values take precedence, including explicit false. Favourites are retained.
function cts_features(array $bar): array {
  $legacy = ['docker'=>'dockerFilter','vms'=>'vmFilter','shares'=>'sharesFilter','plugins'=>'pluginsFilter'];
  $out = [];
  foreach (CTS_FEATURE_KEYS as $page=>$keys) foreach ($keys as $key) {
    $default = $key === 'tags' ? false : ($key === 'quick' ? !empty($bar['quick'][$page==='docker'?'Docker':'VMs']) : !empty($bar[$legacy[$page]]));
    $out[$page][$key] = isset($bar['features'][$page]) && is_array($bar['features'][$page]) && array_key_exists($key,$bar['features'][$page])
      ? $bar['features'][$page][$key] === true : $default;
  }
  return $out;
}

function cts_empty_config(): array {
  return ['format' => CTS_FORMAT, 'servers' => [], 'tabs' => [],
          'bar' => ['order' => [], 'hidden' => [], 'quick' => [], 'markSelf' => true, 'status' => true, 'downStyle' => 'smart',
                    'spacing' => 'normal', 'dockerFilter' => false, 'vmFilter' => false, 'sharesFilter' => false, 'pluginsFilter' => false, 'dockerUsage' => false, 'management' => false, 'serverStorage' => false, 'sharesStorage' => false, 'icons' => ['order' => [], 'hidden' => []]]];
}

// A menu page name, as Unraid uses it in the URL: /Main, /Docker, /CTS_t...
function cts_valid_page($v): bool {
  return is_string($v) && preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/', $v) === 1;
}

// Dividers live in the saved order as CTS_div1, CTS_div2 ... and exist only there.
const CTS_DIVIDER_PAGE = 'CTSdivider';
function cts_is_divider($name): bool {
  return is_string($name) && preg_match('/^CTS_div[0-9]{1,2}$/', $name) === 1;
}

/*
 * The whole menu bar's layout: the order of every tab (Unraid's, other
 * plugins', and ours, by page name) and which of Unraid's and other plugins'
 * tabs are hidden. Our own tabs are hidden with their own "show" setting.
 */
function cts_validate_bar($bar): array {
  $bar = is_array($bar) ? $bar : [];
  $order = [];
  $dividers = 0;
  foreach (array_slice(is_array($bar['order'] ?? null) ? $bar['order'] : [], 0, 200) as $p) {
    if (!cts_valid_page($p) || in_array($p, $order, true)) continue;
    if (cts_is_divider($p) && ++$dividers > 10) continue;
    $order[] = $p;
  }
  $hidden = [];
  foreach (array_slice(is_array($bar['hidden'] ?? null) ? $bar['hidden'] : [], 0, 200) as $p) {
    if (!cts_valid_page($p) || in_array($p, CTS_ALWAYS_SHOWN, true) || strpos($p, 'CTS_') === 0) continue;
    if (!in_array($p, $hidden, true)) $hidden[] = $p;
  }
  require_once __DIR__ . '/quick.php';
  return ['order' => $order, 'hidden' => $hidden, 'quick' => cts_validate_quick($bar['quick'] ?? null),
          'markSelf' => !array_key_exists('markSelf', $bar) || !empty($bar['markSelf']),
          'status' => !array_key_exists('status', $bar) || !empty($bar['status']),
          'downStyle' => in_array($bar['downStyle'] ?? '', ['smart', 'red', 'ring'], true) ? $bar['downStyle'] : 'smart',
          'spacing' => in_array($bar['spacing'] ?? '', ['normal', 'compact', 'tight'], true) ? $bar['spacing'] : 'normal',
          'dockerFilter' => !empty($bar['dockerFilter']),
          'vmFilter' => !empty($bar['vmFilter']),
          'sharesFilter' => !empty($bar['sharesFilter']),
          'pluginsFilter' => !empty($bar['pluginsFilter']),
          'dockerUsage' => !empty($bar['dockerUsage']),
          'management' => !empty($bar['management']),
          'serverStorage' => !empty($bar['serverStorage']),
          'sharesStorage' => !empty($bar['sharesStorage']),
          'icons' => cts_validate_icons($bar['icons'] ?? null), 'features' => cts_features($bar)];
}

/* ---------- small validators ---------- */

function cts_new_id(string $prefix): string {
  return $prefix . bin2hex(random_bytes(5));
}

function cts_valid_id($id): bool {
  return is_string($id) && preg_match('/^[st][0-9a-f]{10}$/', $id) === 1;
}

// One line of plain text: no control characters, trimmed, capped.
function cts_clean_text($v, int $max): string {
  $v = is_scalar($v) ? (string)$v : '';
  $v = preg_replace('/[\x00-\x1f\x7f]/u', '', $v) ?? '';
  $v = trim($v);
  return mb_substr($v, 0, $max);
}

function cts_normalise_mac($v): ?string {
  $hex = strtolower(preg_replace('/[^0-9a-fA-F]/', '', (string)$v) ?? '');
  if (strlen($hex) !== 12) return null;
  if ($hex === '000000000000' || $hex === 'ffffffffffff') return null;
  return implode(':', str_split($hex, 2));
}

// http or https, a host, an optional port and path. Nothing else: no
// credentials in the URL, no javascript:, no relative paths.
function cts_valid_url($v): bool {
  if (!is_string($v) || $v === '' || strlen($v) > 2048) return false;
  if (preg_match('/[\s"\'<>`\\\\]/', $v)) return false;
  $p = parse_url($v);
  if (!$p || empty($p['scheme']) || empty($p['host'])) return false;
  if (!in_array(strtolower($p['scheme']), ['http', 'https'], true)) return false;
  if (isset($p['user']) || isset($p['pass'])) return false;
  return true;
}

// "192.0.2.10:8080" means http://192.0.2.10:8080. Anything with a scheme, or
// that isn't shaped like a host, is left for cts_valid_url() to judge.
function cts_with_scheme($v): string {
  $v = trim((string)$v);
  if ($v === '' || preg_match('#^[a-z][a-z0-9+.-]*://#i', $v) || $v[0] === '/') return $v;
  return preg_match('#^[a-z0-9.-]+(:\d+)?(/.*)?$#i', $v) ? "http://$v" : $v;
}

// A local webGUI path for "open afterwards": /Main, /VMs, /Settings/Foo.
function cts_valid_local_path($v): bool {
  return is_string($v) && preg_match('#^/[A-Za-z0-9._~/?=&%-]{0,200}$#', $v) === 1
    && strpos($v, '//') === false;
}

// Host for wake relay or SSH: a hostname or IPv4 address, optional :port.
function cts_valid_host($v, bool $allowPort): bool {
  if (!is_string($v) || $v === '' || strlen($v) > 253) return false;
  $host = $v; $port = null;
  if ($allowPort && preg_match('/^(.+):(\d{1,5})$/', $v, $m)) { $host = $m[1]; $port = (int)$m[2]; }
  if ($port !== null && ($port < 1 || $port > 65535)) return false;
  if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return true;
  return preg_match('/^(?=.{1,253}$)([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/', $host) === 1;
}

// Font Awesome 4.7 name as shipped with Unraid, without or with the fa- prefix.
function cts_clean_icon($v): string {
  $v = strtolower(trim((string)$v));
  $v = preg_replace('/^fa-/', '', $v);
  return preg_match('/^[a-z0-9-]{1,40}$/', $v) ? $v : '';
}

/* ---------- validation ---------- */

/*
 * Validate a whole config. Returns [config, errors]. The config returned is
 * always safe to save and to generate pages from: anything invalid is dropped
 * and reported, never passed through.
 */
function cts_validate(array $in): array {
  $errors = [];
  $out = cts_empty_config();

  if (isset($in['format']) && (int)$in['format'] > CTS_FORMAT) {
    return [$out, ['This file was made by a newer version of GUI Plus. Update the plugin, then try again.']];
  }

  $serverIds = [];
  foreach (array_slice(is_array($in['servers'] ?? null) ? $in['servers'] : [], 0, CTS_MAX_SERVERS) as $i => $s) {
    if (!is_array($s)) continue;
    $n = $i + 1;
    $id = cts_valid_id($s['id'] ?? null) && $s['id'][0] === 's' ? $s['id'] : cts_new_id('s');
    if (isset($serverIds[$id])) $id = cts_new_id('s');
    $name = cts_clean_text($s['name'] ?? '', 40);
    if ($name === '') { $errors[] = "Server $n has no name, so it was left out."; continue; }
    $url = cts_with_scheme($s['url'] ?? '');
    if (!cts_valid_url($url)) { $errors[] = "Server \"$name\": the address must start with http:// or https://, for example http://192.0.2.10."; continue; }
    $mac = '';
    if (trim((string)($s['mac'] ?? '')) !== '') {
      $mac = cts_normalise_mac($s['mac']);
      if ($mac === null) { $errors[] = "Server \"$name\": the MAC address isn't valid, so wake is off for it."; $mac = ''; }
    }
    $wakeVia = trim((string)($s['wakeVia'] ?? ''));
    if ($wakeVia !== '' && !cts_valid_host($wakeVia, true)) {
      $errors[] = "Server \"$name\": \"wake via\" must be an IP address or host name, with an optional :port. It was cleared.";
      $wakeVia = '';
    }
    $sshHost = trim((string)($s['sshHost'] ?? ''));
    if ($sshHost !== '' && !cts_valid_host($sshHost, false)) {
      $errors[] = "Server \"$name\": the SSH host isn't valid. It was cleared, so the address is used.";
      $sshHost = '';
    }
    $serverIds[$id] = true;
    $out['servers'][] = [
      'id' => $id, 'name' => $name, 'url' => $url, 'mac' => $mac,
      'wakeVia' => $wakeVia, 'wakeFirst' => !empty($s['wakeFirst']) && $mac !== '',
      'sshHost' => $sshHost,
    ];
  }

  $tabIds = [];
  foreach (array_slice(is_array($in['tabs'] ?? null) ? $in['tabs'] : [], 0, CTS_MAX_TABS) as $i => $t) {
    if (!is_array($t)) continue;
    $n = $i + 1;
    $id = cts_valid_id($t['id'] ?? null) && $t['id'][0] === 't' ? $t['id'] : cts_new_id('t');
    if (isset($tabIds[$id])) $id = cts_new_id('t');
    $type = $t['type'] ?? '';
    $label = cts_clean_text($t['label'] ?? '', 24);
    $tab = [
      'id' => $id, 'type' => $type, 'label' => $label,
      'icon' => cts_clean_icon($t['icon'] ?? ''),
      'show' => !array_key_exists('show', $t) || !empty($t['show']),
    ];
    switch ($type) {
      case 'server':
        $sid = $t['server'] ?? '';
        if (!isset($serverIds[$sid])) { $errors[] = "Tab $n points at a server that isn't in the list, so it was left out."; continue 2; }
        $tab['server'] = $sid;
        $tab['open'] = ($t['open'] ?? 'same') === 'new' ? 'new' : 'same';
        if ($tab['label'] === '') {
          foreach ($out['servers'] as $s) if ($s['id'] === $sid) $tab['label'] = mb_substr($s['name'], 0, 24);
        }
        $tab['icon'] = $tab['icon'] ?: 'server';
        break;
      case 'link':
        $url = cts_with_scheme($t['url'] ?? '');
        if (!cts_valid_url($url)) { $errors[] = "Tab " . ($label ?: $n) . ": the link must start with http:// or https://."; continue 2; }
        $tab['url'] = $url;
        $tab['open'] = ($t['open'] ?? 'same') === 'new' ? 'new' : 'same';
        $tab['icon'] = $tab['icon'] ?: 'external-link';
        break;
      case 'page':
        $pageId = $t['pageId'] ?? '';
        if (!cts_valid_page_id($pageId)) { $errors[] = "Tab $n: choose a webGUI page."; continue 2; }
        // Preserve the id across servers even if the destination plugin isn't installed here.
        $tab['pageId'] = $pageId;
        $tab['open'] = ($t['open'] ?? '') === 'new' ? 'new' : 'same';
        if (!$tab['icon'] || $tab['label'] === '') {
          $native = cts_page_catalogue()[$pageId] ?? [];
          $tab['icon'] = $tab['icon'] ?: ($native['icon'] ?? 'file-text-o');
          if ($tab['label'] === '') $tab['label'] = mb_substr($native['title'] ?? $pageId, 0, 24);
        }
        break;
      case 'command':
        $cmd = str_replace("\r", '', (string)($t['command'] ?? ''));
        if (trim($cmd) === '') { $errors[] = "Tab " . ($label ?: $n) . " has no command, so it was left out."; continue 2; }
        if (strlen($cmd) > 16384) { $errors[] = "Tab " . ($label ?: $n) . ": the command is longer than 16 KB. Put it in a script and run the script instead."; continue 2; }
        if (strpos($cmd, "\0") !== false) { $errors[] = "Tab " . ($label ?: $n) . ": the command contains a null character."; continue 2; }
        $tab['command'] = $cmd;
        $tab['countdown'] = max(0, min(60, (int)($t['countdown'] ?? 0)));
        $tab['then'] = '';
        $then = cts_with_scheme($t['then'] ?? '');
        if ($then !== '') {
          if (cts_valid_local_path($then) || cts_valid_url($then)) $tab['then'] = $then;
          else $errors[] = "Tab " . ($label ?: $n) . ": \"open afterwards\" must be a page such as /Main or a full http(s) address. It was cleared.";
        }
        $tab['icon'] = $tab['icon'] ?: 'terminal';
        break;
      default:
        $errors[] = "Tab $n has an unknown type, so it was left out.";
        continue 2;
    }
    if ($tab['label'] === '') { $errors[] = "Tab $n has no name, so it was left out."; continue; }
    $tabIds[$id] = true;
    $out['tabs'][] = $tab;
  }

  if(in_array($in['dockerTagPosition']??null,['application','version','normal','compact'],true))$out['dockerTagPosition']=$in['dockerTagPosition'];
  if(isset($in['networkTools'])&&is_array($in['networkTools'])){
    if(($in['networkTools']['interactive']??false)===true)$out['networkTools']['interactive']=true;
    if(($in['networkTools']['relationships']??false)===true)$out['networkTools']['relationships']=true;
    if(($in['networkTools']['tailWebUI']??false)===true)$out['networkTools']['tailWebUI']=true;
    foreach(['create','detect'] as $flag)$out['networkTools'][$flag]=($in['networkTools'][$flag]??false)===true;
    // Keep older clients in sync. A saved summary must never enable detection.
    $out['networkTools']['summary']=$out['networkTools']['detect'];
  }
  if(isset($in['toolbar'])&&is_array($in['toolbar']))$out['toolbar']=['settings'=>($in['toolbar']['settings']??false)===true,'theme'=>($in['toolbar']['theme']??false)===true,'toggle'=>($in['toolbar']['toggle']??true)===true];
  if(is_array($in['toolbar']??null)&&($in['toolbar']['keepArrayMeter']??false)===true)$out['toolbar']['keepArrayMeter']=true;
  if(isset($in['storageInfo'])&&is_array($in['storageInfo']))$out['storageInfo']=gp_storage_options($in['storageInfo']);
  if (isset($in['explore']) && is_array($in['explore'])) {
    $out['explore']=[];
    foreach(['tab','icon','shortcut','dockerMenu','dockerCompare','vmMenu','shareLinks','storageLinks','pluginLinks','cards','storage','tags','saved'] as $key)
      $out['explore'][$key]=($in['explore'][$key]??in_array($key,['cards','storage','tags','saved'],true))===true;
  }
  $out['bar'] = cts_validate_bar($in['bar'] ?? null);
  return [$out, $errors];
}

/* ---------- load and save ---------- */

function cts_load(): array {
  $file = cts_paths()['config'];
  if (!is_file($file)) return cts_empty_config();
  $data = json_decode((string)@file_get_contents($file), true);
  if (!is_array($data)) return cts_empty_config();
  return cts_validate($data)[0];
}

// Atomic write: a half-written file on flash must never be read back.
function cts_write_file(string $file, string $data, int $mode = 0600): bool {
  $dir = dirname($file);
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return false;
  $tmp = $dir . '/.' . basename($file) . '.' . getmypid() . '.tmp';
  // Flush before the rename. Otherwise a power cut can leave the new name
  // pointing at an empty file on the boot device.
  $fh = @fopen($tmp, 'wb');
  $ok = $fh && @fwrite($fh, $data) === strlen($data) && @fsync($fh);
  if ($fh) $ok = fclose($fh) && $ok;
  if (!$ok) { @unlink($tmp); return false; }
  @chmod($tmp, $mode);
  if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
  cts_sync($dir);
  return true;
}

// Flush a file or directory entry. Best effort: some filesystems refuse it.
function cts_sync(string $path): bool {
  $fh = @fopen($path, 'r');
  if (!$fh) return false;
  $ok = @fsync($fh);
  fclose($fh);
  return $ok;
}

function cts_save(array $cfg): bool {
  [$clean] = cts_validate($cfg);
  $json = json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
  $file = cts_paths()['config'];
  // Skip identical writes: flash wears.
  if (is_file($file) && @file_get_contents($file) === $json) return true;
  return cts_write_file($file, $json);
}

function cts_find(array $list, string $id): ?array {
  foreach ($list as $item) if (($item['id'] ?? '') === $id) return $item;
  return null;
}

/* ---------- this server ---------- */

// Addresses and names this server answers to, lower case.
function cts_self_names(): array {
  $env = getenv('CTS_SELF');
  if ($env !== false) return array_values(array_filter(array_map('strtolower', explode(',', $env))));
  $names = [];
  $h = strtolower(trim((string)gethostname()));
  if ($h !== '') { $names[] = $h; $names[] = "$h.local"; }
  foreach (@file('/proc/net/fib_trie', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    // Local addresses are the "/32 host LOCAL" leaves; take the IP above them.
    if (preg_match('/\|--\s+(\d+\.\d+\.\d+\.\d+)/', $line, $m)) $last = $m[1];
    elseif (strpos($line, '/32 host LOCAL') !== false && isset($last)) $names[] = $last;
  }
  return array_values(array_unique($names));
}

function cts_is_self(array $server, ?array $self = null): bool {
  $self = $self ?? cts_self_names();
  $host = strtolower((string)parse_url($server['url'], PHP_URL_HOST));
  return $host !== '' && in_array($host, $self, true);
}

/* ---------- generated menu pages ---------- */

function cts_page_name(string $tabId): string {
  return 'CTS_' . $tabId;
}

// Font Awesome 4.7 code point for an icon name, from Unraid's own stylesheet.
function cts_icon_map(): array {
  static $map = null;
  if ($map === null) {
    $map = [];
    $css = @file_get_contents(getenv('CTS_FA_CSS') ?: '/usr/local/emhttp/webGui/styles/font-awesome.css');
    if ($css && preg_match_all('/((?:\.fa-[a-z0-9-]+:before,?)+)\{content:"\\\\([0-9a-f]{4})"\}/', $css, $m, PREG_SET_ORDER)) {
      foreach ($m as $row) {
        foreach (explode(',', $row[1]) as $sel) {
          if (preg_match('/\.fa-([a-z0-9-]+):before/', $sel, $n)) $map[$n[1]] = $row[2];
        }
      }
    }
  }
  return $map;
}

function cts_icon_code(string $icon): string {
  return cts_icon_map()[$icon] ?? 'f111';
}

// Text safe inside a single-quoted INI value of a .page header. Drop what could
// be read as a variable or an escape, and anything that could end the line.
function cts_ini_value(string $v): string {
  return str_replace("'", '’', preg_replace('/[\\\\$`{}\x00-\x1f\x7f]/', '', $v));
}

/*
 * The page text for one tab, as [holder, child]. The holder puts the tab on
 * the menu bar; the child is the page the tab opens. The child does the
 * action on its own, so a tab still works if the click handler never loads.
 */
function cts_tab_pages(array $tab, int $rank, array $cfg, ?array $self = null): array {
  $page = cts_page_name($tab['id']);
  $label = cts_ini_value($tab['label']);
  if (trim($label) === '') $label = 'Tab';
  $code = cts_icon_code($tab['icon']);
  // Unraid prints Name as HTML in the menu, but escapes Title itself.
  $holder = "Menu='Tasks:$rank'\nName='" . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "'\nType='xmenu'\nTabs='false'\nCode='$code'\n";

  $title = $label;
  $body = "<?php require_once '/usr/local/emhttp/plugins/" . CTS_NAME . "/include/tabpage.php'; cts_tab_page('" . $tab['id'] . "'); ?>\n";
  $child = "Menu='$page'\nTitle='$title'\nMarkdown='false'\n---\n$body";
  return [$holder, $child];
}

/*
 * Regenerate every tab page. Writes into a fresh folder and swaps it in, so
 * the webGUI never sees half a set. Returns the number of tabs written.
 */
function cts_generate_pages(array $cfg, ?string $dir = null, ?array $self = null, ?callable $commit = null): int {
  $dir = $dir ?? cts_paths()['pages'];
  $parent = dirname($dir);
  if (!is_dir($parent)) throw new RuntimeException('Menu directory unavailable.');
  $new = $dir . '.new';
  cts_rmtree($new);
  if(!@mkdir($new,0755))throw new RuntimeException('Cannot stage the menu.');

  $n = 0;
  if (!cts_legacy_installed()) {
    foreach ($cfg['tabs'] as $tab) {
      if (empty($tab['show'])) continue;
      // Write page tabs even when their target is missing. At boot, plugins that
      // sort after this one are not installed yet. tabs.js hides a missing page.
      [$holder, $child] = cts_tab_pages($tab, CTS_RANK_BASE + $n, $cfg, $self);
      $page = cts_page_name($tab['id']);
      if(!cts_write_file("$new/$page.page",$holder,0644)||!cts_write_file("$new/{$page}_open.page",$child,0644)){
        cts_rmtree($new);throw new RuntimeException('Cannot write menu pages.');
      }
      $n++;
    }
  }

  $old = $dir . '.old';
  cts_rmtree($old);
  $had=is_dir($dir);
  if($had&&!@rename($dir,$old))throw new RuntimeException('Cannot stage the old menu.');
  try{
    if(!@rename($new,$dir))throw new RuntimeException('Cannot activate menu pages.');
    if($commit&&!$commit())throw new RuntimeException('Cannot save settings.');
  }catch(Throwable $e){
    if(is_dir($dir))cts_rmtree($dir);
    if($had&&!@rename($old,$dir))throw new RuntimeException('Menu rollback failed. Rebuild the menu from saved settings.');
    throw $e;
  }
  cts_rmtree($old);
  return $n;
}

function cts_rmtree(string $dir): void {
  // Only ever our own generated folders.
  if (is_link($dir) || !is_dir($dir) || strpos(basename($dir), CTS_NAME) !== 0) return;
  foreach (scandir($dir) ?: [] as $f) {
    if ($f === '.' || $f === '..') continue;
    $p = "$dir/$f";
    is_dir($p) && !is_link($p) ? cts_rmtree($p) : @unlink($p);
  }
  @rmdir($dir);
}

/* ---------- the whole menu bar ---------- */

/*
 * Apply the saved layout to Unraid's list of menu pages ($taskPages in
 * DefaultPageLayout.php: rank+name => page, already sorted). Returns the list
 * reordered and filtered. Tabs in the saved order come first in that order;
 * any tab not in it (a plugin installed since) keeps its place relative to the
 * tab before it in Unraid's own order. Main, Settings and Plugins are never
 * removed, whatever the file says.
 */
function cts_apply_bar(array $taskPages, array $bar): array {
  $order = $bar['order'] ?? [];
  // Replace only when the native catalogue contains our enabled page.
  $managementKey = null;
  foreach ($taskPages as $key => $page) if (($page['name'] ?? '') === 'CTSManagement') $managementKey = $key;
  if (!empty($bar['management']) && $managementKey !== null) {
    foreach ($taskPages as $key => $page) if (in_array($page['name'] ?? '', ['Settings', 'Tools'], true)) unset($taskPages[$key]);
    $order = array_values(array_filter($order, fn($n) => $n !== 'Tools'));
    if (!in_array('CTSManagement', $order, true)) $order = array_map(fn($n) => $n === 'Settings' ? 'CTSManagement' : $n, $order);
  }
  $hidden = array_flip(array_diff($bar['hidden'] ?? [], array_merge(CTS_ALWAYS_SHOWN, ['CTSManagement'])));
  if (!$order && !$hidden) return $taskPages;

  $byName = [];
  foreach ($taskPages as $key => $page) $byName[$page['name'] ?? $key] = [$key, $page];

  // The saved order, keeping dividers and tabs that still exist.
  $result = [];
  foreach ($order as $name) if (isset($byName[$name]) || cts_is_divider($name)) $result[] = $name;

  // A tab not in the saved order goes straight after the tab before it in
  // Unraid's own order (first, if there is none). Several in a row chain.
  $placed = array_flip($result);
  $last = null;
  foreach (array_keys($byName) as $name) {
    if (!isset($placed[$name])) {
      $at = $last === null ? 0 : array_search($last, $result, true) + 1;
      array_splice($result, $at, 0, [$name]);
    }
    $last = $name;
  }

  // Keep a deliberate trailing divider, but skip leading and adjacent ones.
  $out = [];
  foreach ($result as $name) {
    if (cts_is_divider($name)) {
      if ($out && empty(end($out)['cts_divider'])) {
        $out["zz$name"] = ['name' => CTS_DIVIDER_PAGE, 'Name' => '', 'cts_divider' => true];
      }
    } elseif (!isset($hidden[$name])) {
      [$key, $page] = $byName[$name];
      $out[$key] = $page;
    }
  }
  return $out;
}

/* ---------- the icons on the right ---------- */

/*
 * Apply the saved icon layout to Unraid's $buttonPages. Only real icons (a
 * page with a Title and no Link) are moved or hidden. Pages with a Link are
 * other plugins' invisible helpers: they keep their place and are never
 * hidden, since hiding them would break those plugins. Dividers are added at
 * their saved place.
 */
function cts_apply_icons(array $buttonPages, array $icons): array {
  $order = $icons['order'] ?? [];
  $hidden = array_flip(array_diff($icons['hidden'] ?? [],['GPToggle']));
  if (!$order && !$hidden) return $buttonPages;

  $real = []; $helpers = [];
  foreach ($buttonPages as $key => $page) {
    if (cts_is_icon($page)) $real[$page['name'] ?? $key] = [$key, $page];
    else $helpers[$key] = $page;
  }

  $result = [];
  foreach ($order as $name) if (isset($real[$name]) || cts_is_divider($name)) $result[] = $name;
  $placed = array_flip($result);
  $last = null;
  foreach (array_keys($real) as $name) {
    if (!isset($placed[$name])) {
      $at = $last === null ? 0 : array_search($last, $result, true) + 1;
      array_splice($result, $at, 0, [$name]);
    }
    $last = $name;
  }

  $rows = [];
  foreach ($result as $name) {
    if (cts_is_divider($name)) { $rows[] = ["zz$name", ['name' => 'CTSiconDivider_' . $name, 'Link' => 'cts-icon-divider', 'cts_divider' => true]]; continue; }
    if (isset($hidden[$name])) continue;
    $rows[] = $real[$name];
  }
  // Helpers first: they render nothing visible, so their place doesn't matter.
  $out = $helpers;
  $n = count($rows);
  $prevIcon = false;
  foreach ($rows as $i => [$key, $page]) {
    if (!empty($page['cts_divider'])) {
      $nextIcon = false;
      for ($j = $i + 1; $j < $n; $j++) if (empty($rows[$j][1]['cts_divider'])) { $nextIcon = true; break; }
      if (!$prevIcon || !$nextIcon) continue;
      $prevIcon = false;
    } else $prevIcon = true;
    $out[$key] = $page;
  }
  return $out;
}

// A visible icon on the right of the bar, as opposed to a plugin's helper page.
function cts_is_icon(array $page): bool {
  return empty($page['Link']) && trim((string)($page['Title'] ?? '')) !== '';
}

function cts_validate_icons($icons): array {
  $icons = is_array($icons) ? $icons : [];
  $order = []; $dividers = 0;
  foreach (array_slice(is_array($icons['order'] ?? null) ? $icons['order'] : [], 0, 60) as $p) {
    if (!cts_valid_page($p) || in_array($p, $order, true)) continue;
    if (cts_is_divider($p) && ++$dividers > 5) continue;
    $order[] = $p;
  }
  $hidden = [];
  foreach (array_slice(is_array($icons['hidden'] ?? null) ? $icons['hidden'] : [], 0, 60) as $p) {
    if (cts_valid_page($p) && !cts_is_divider($p) && strpos($p, 'GUIPlus') !== 0 && !in_array($p, $hidden, true)) $hidden[] = $p;
  }
  return ['order' => $order, 'hidden' => $hidden];
}

/*
 * The native menu bar in Unraid’s own order: [name, label, ours]. The hook records it
 * (in RAM) so the settings page lists exactly the tabs this server shows,
 * including ones whose page conditions depend on webGUI state.
 */
function cts_record_menu(array $taskPages, array $buttonPages = []): void {
  $list = [];
  foreach ($taskPages as $key => $page) {
    $name = (string)($page['name'] ?? $key);
    if (!cts_valid_page($name)) continue;
    $label = (string)($page['Name'] ?? $name);
    $list[] = ['name' => $name, 'label' => $label, 'ours' => strpos($name, 'CTS_') === 0];
  }
  $icons = [];
  foreach ($buttonPages as $key => $page) {
    $name = (string)($page['name'] ?? $key);
    if (!cts_valid_page($name) || !cts_is_icon($page)) continue;
    $icons[] = ['name' => $name, 'label' => (string)$page['Title'], 'icon' => (string)($page['Icon'] ?? '')];
  }
  $json = json_encode(['tabs' => $list, 'icons' => $icons], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  try{$lease=gp_lifecycle();}catch(Throwable $e){return;}
  $file = cts_paths()['work'] . '/menu.json';
  // Write only when the menu differs from the cached copy.
  if (@file_get_contents($file) === $json) return;
  if (!is_dir(dirname($file))) @mkdir(dirname($file), 0700, true);
  cts_write_file($file, $json, 0600);
}

function cts_menu_read(): array {
  $d = json_decode((string)@file_get_contents(cts_paths()['work'] . '/menu.json'), true);
  if (!is_array($d)) return ['tabs' => [], 'icons' => []];
  if (isset($d[0]) || $d === []) return ['tabs' => $d, 'icons' => []];  // older format: tabs only
  return ['tabs' => (array)($d['tabs'] ?? []), 'icons' => (array)($d['icons'] ?? [])];
}

function cts_menu_pages(): array { return cts_menu_read()['tabs']; }
function cts_menu_icons(): array { return cts_menu_read()['icons']; }

/* ---------- Squid's Custom Tab ---------- */

function cts_legacy_installed(): bool {
  $flag = getenv('CTS_LEGACY_INSTALLED');
  if ($flag !== false) return $flag === '1';
  return is_file('/var/log/plugins/customtab.plg');
}

function gp_storage_options(array $in=[]): array {
  $options=[];
  foreach(['media','filesystem','percentage','free','selectors','shares','explore'] as $key)
    $options[$key]=($in[$key]??in_array($key,['media','filesystem','percentage','free','explore'],true))===true;
  return $options;
}

// This server's master preference deliberately lives outside exported settings.
function gp_master_file(): string {return dirname(cts_paths()['config']).'/master.json';}
function gp_master_enabled(): bool {
  $path=gp_master_file();
  if(!is_file($path))return true;
  // Existing paused installations stay off until either switch is turned on.
  $state=json_decode((string)@file_get_contents($path),true);
  return ($state['enabled']??false)===true&&empty($state['paused']);
}
function gp_toggle_visible(array $cfg): bool {
  return ($cfg['toolbar']['toggle']??true)===true;
}
function gp_set_switch(bool $enabled): bool {
  return cts_write_file(gp_master_file(),json_encode(['enabled'=>$enabled]));
}
function gp_native_tasks(array $pages): array {
  return array_filter($pages,static function($p){
    $name=$p['name']??'';
    return !in_array($name,['CTSManagement','GPExplore','CTSdivider'],true)&&!preg_match('/^CTS_t[0-9a-f]{10}$/D',$name);
  });
}

// A task tray launch is a single-use approval for one saved command. It can
// wait behind another task in Unraid's queue, so do not expire it early.
function gp_command_revision(array $tab): string {return hash('sha256',serialize($tab));}
function gp_command_ticket(array $tab,?string $token=null): string {
  $id=$tab['id']??'';
  if(!cts_valid_id($id)||empty($tab['show'])||($tab['type']??'')!=='command'||!gp_master_enabled())throw new RuntimeException('Command unavailable.');
  $dir=cts_paths()['work'];
  if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Cannot prepare command.');
  $file=$dir.'/launch-'.$id.'.json';
  $lock=fopen($file.'.lock','c');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Cannot lock command.');
  try{
    $revision=gp_command_revision($tab);
    if($token===null){
      $token=bin2hex(random_bytes(24));
      if(!cts_write_file($file,json_encode(['expires'=>time()+3600,'revision'=>$revision,'token'=>hash('sha256',$token)])))throw new RuntimeException('Cannot prepare command.');
      return $token;
    }
    $saved=json_decode((string)@file_get_contents($file),true);
    if(!preg_match('/^[a-f0-9]{48}$/D',$token)||!is_array($saved)||($saved['expires']??0)<time()||($saved['revision']??'')!==$revision||!hash_equals($saved['token']??'',hash('sha256',$token))||!@unlink($file))throw new RuntimeException('Launch expired or changed.');
    return '';
  }finally{fclose($lock);}
}
