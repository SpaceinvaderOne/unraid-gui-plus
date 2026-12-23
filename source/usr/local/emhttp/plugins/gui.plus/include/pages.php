<?php
/* GUI Plus · local webGUI destinations. GPL-3.0. */

function cts_valid_page_id($id): bool {
  return cts_valid_page($id) && !preg_match('/[\r\n]|^CTS_|^CTSdivider$|\.(?:page|php)$/iD', $id);
}

// On a normal webGUI request PageBuilder has already read these headers. The
// settings endpoint and boot-time generator have no $site. Read only literal
// metadata there, never execute a page, interpolate a value or follow a Menu
// reference into a config file. No pathname is derived from a saved tab.
function cts_page_headers(): iterable {
  if (!empty($GLOBALS['site']) && is_array($GLOBALS['site'])) {
    foreach ($GLOBALS['site'] as $id => $fields) {
      if (!is_array($fields)) continue;
      $root = $fields['root'] ?? dirname($fields['file'] ?? '');
      if (basename($root) === 'customtabtemp') continue;
      yield $id => $fields;
    }
    return;
  }
  $plugins = (getenv('CTS_ROOT') ?: '') . '/usr/local/emhttp/plugins';
  foreach (glob($plugins . '/*/*.page', GLOB_NOSORT) ?: [] as $file) {
    if (basename(dirname($file)) === 'customtabtemp') continue;
    $id = basename($file, '.page');
    if (!cts_valid_page_id($id) || is_link($file) || is_link(dirname($file)) || !is_file($file)) continue;
    $raw = @file_get_contents($file, false, null, 0, 8193);
    if (!$raw) continue;
    $header = explode("\n---\n", $raw, 2)[0];
    if (strlen($header) > 8192) continue;
    $fields = @parse_ini_string($header, false, INI_SCANNER_RAW);
    if (!$fields) continue;
    // RAW removes double quotes but leaves single-quoted INI values intact.
    foreach ($fields as $key => $value) {
      if (is_string($value) && strlen($value) >= 2 && $value[0] === "'" && $value[-1] === "'") {
        $fields[$key] = substr($value, 1, -1);
      }
    }
    yield $id => $fields;
  }
}

function cts_page_catalogue(): array {
  static $catalogue;
  if (isset($catalogue)) return $catalogue;
  $groups = ['Settings'=>'Settings', 'Tools'=>'Tools'];
  $candidates = [];
  foreach (cts_page_headers() as $id => $fields) {
    if (!cts_valid_page_id($id) || !is_array($fields) || isset($fields['Cond']) || !empty($fields['Link'])) continue;
    $menu = $fields['Menu'] ?? '';
    if (!is_string($menu) || !preg_match('/^[A-Za-z][\w.-]*(?::\d+)?(?: +[A-Za-z][\w.-]*(?::\d+)?)*$/D', $menu)) continue;
    $parents = preg_split('/ +/', preg_replace('/:\d+/', '', $menu));
    $type = $fields['Type'] ?? '';
    if ($type === 'menu' && !in_array('Tasks', $parents, true)) {
      foreach (['Settings','Tools'] as $area) if (in_array($area, $parents, true)) $groups[$id] = $area;
      continue;
    }
    $candidates[$id] = [$parents, $fields];
  }
  $catalogue = [];
  foreach ($candidates as $id => [$parents, $fields]) {
    // A native panel URL omits the category, e.g. Utilities → /Settings/Userscripts.
    $task = in_array('Tasks', $parents, true);
    $menu = $task ? 'Tasks' : (array_values(array_intersect($parents, array_keys($groups)))[0] ?? '');
    if (!$menu) continue;
    $path = $task ? '/'.$id : '/'.$groups[$menu].'/'.$id;
    $title = cts_clean_text($task ? ($fields['Name'] ?? $fields['Title'] ?? '') : ($fields['Title'] ?? ''), 100);
    if (!$title || preg_match('/[<>$]/', $title) || !cts_valid_local_path($path)) continue;
    $icon = array_search($fields['Code'] ?? '', cts_icon_map(), true) ?: 'file-text-o';
    foreach (['Tag','Icon'] as $key) {
      $value = $fields[$key] ?? '';
      if (!is_string($value) || str_starts_with($value, 'icon-')) continue;
      $fa = cts_clean_icon($value);
      if (isset(cts_icon_map()[$fa])) { $icon = $fa; break; }
    }
    $catalogue[$id] = compact('id','title','icon','path','menu');
  }
  uasort($catalogue, fn($a,$b) => strnatcasecmp($a['title'], $b['title']));
  return $catalogue;
}

function cts_page_target(array $tab): string {
  $id = $tab['pageId'] ?? '';
  return cts_valid_page_id($id) ? (cts_page_catalogue()[$id]['path'] ?? '') : '';
}
