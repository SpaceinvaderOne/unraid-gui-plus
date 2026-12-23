<?php
/* GUI Plus
 * Copyright 2026, SpaceinvaderOne
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License version 3, as published
 * by the Free Software Foundation.
 *
 * Handle bookmarks and middle clicks when tabs.js does not handle navigation.
 */

require_once __DIR__ . '/actions.php';

function cts_tab_page(string $id): void {
  if(!gp_master_enabled()){echo '<p>GUI Plus is switched off. <a href="/Settings/GUIPlus">Open settings</a></p>';return;}
  $cfg = cts_load();
  $tab = cts_valid_id($id) ? cts_find($cfg['tabs'], $id) : null;
  if (!$tab||empty($tab['show'])) { echo '<p>This tab no longer exists.</p>'; return; }
  $pub = cts_tab_public($tab, $cfg);
  if ($tab['type'] === 'page' && empty($pub['url'])) {
    echo '<p>This webGUI page is unavailable on this server. <a href="/Settings/GUIPlus#tabs">Edit custom tabs</a></p>';
    return;
  }
  $json = json_encode($pub, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
  $label = htmlspecialchars($tab['label'], ENT_QUOTES);
  if($tab['type']==='command'){
    echo "<p>This command runs as root.</p><button type='button' id='gp-run-command'>Run $label</button>";
    echo "<script>document.getElementById('gp-run-command').addEventListener('click',function(){var t=$json;if(window.ctsRun)window.ctsRun(t);else $.getScript('/plugins/gui.plus/js/tabs.js',function(){window.ctsRun(t);});});</script>";
    return;
  }
  echo "<p id='cts-page'>$label&hellip;</p>\n";
  // Opening a new browser tab needs a click, so on this page "new" behaves as
  // "same": the user already left the previous page to get here.
  echo "<script>\n(function(){var t=$json; if(t.open==='new') t.open='same';\n";
  echo "function run(){ if (window.ctsRun) window.ctsRun(t); }\n";
  echo "\$(function(){ if (window.ctsRun) run(); else \$.getScript('/plugins/gui.plus/js/tabs.js', run); });\n";
  echo "})();\n</script>\n";
}
