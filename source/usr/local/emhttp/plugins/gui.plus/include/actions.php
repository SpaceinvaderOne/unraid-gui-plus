<?php
/* GUI Plus
 * Copyright 2026, SpaceinvaderOne
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License version 3, as published
 * by the Free Software Foundation.
 *
 * What a tab click needs, independent of how the request arrived. The browser
 * only ever names a tab; everything else comes from the saved config.
 */

require_once __DIR__ . '/net.php';
require_once __DIR__ . '/share.php';

/*
 * The client-side description of a tab: enough to act on a click, and no
 * more. Commands, MACs and relay addresses are never included.
 */
function cts_tab_public(array $tab, array $cfg, ?array $self = null): array {
  $out = ['id' => $tab['id'], 'type' => $tab['type'], 'label' => $tab['label'],
          'page' => cts_page_name($tab['id'])];
  switch ($tab['type']) {
    case 'server':
      $s = cts_find($cfg['servers'], $tab['server']);
      $out['open'] = $tab['open'];
      $out['self'] = $s ? cts_is_self($s, $self) : false;
      $out['url']  = $out['self'] ? '/Dashboard' : ($s['url'] ?? '');
      $out['navigateUrl'] = $out['self'] ? '/Dashboard' : cts_server_arrival_url($s['url'] ?? '');
      $out['name'] = $s['name'] ?? $tab['label'];
      $out['wake'] = $s && !$out['self'] && $s['wakeFirst'];
      $out['server'] = $tab['server'];
      break;
    case 'page':
      $out['url']=cts_page_target($tab);
      $out['open']=$tab['open'];
      break;
    case 'link':
      $out['open'] = $tab['open'];
      $out['url'] = $tab['url'];
      break;
    case 'command':
      $out['countdown'] = $tab['countdown'];
      $out['then'] = $tab['then'];
      $out['revision']=gp_command_revision($tab);
      break;
  }
  return $out;
}

// Unraid's public /redirect page establishes a destination-side navigation,
// allowing its Strict session cookie on the protected page that follows.
// Keep the configured address unchanged for status probes and non-Unraid links.
function cts_server_arrival_url(string $url): string {
  if (!cts_valid_url($url)) return $url;
  $p = parse_url($url);
  $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
  $path = $p['path'] ?? '/';
  // Unraid's redirect supports a bare local path; do not discard a user's
  // query string or fragment by trying to route those addresses through it.
  if (isset($p['query']) || isset($p['fragment'])) return $url;
  if ($path === '/redirect') return $url;
  return $origin . '/redirect?target=' . rawurlencode($path);
}

function cts_tabs_public(array $cfg, ?array $self = null): array {
  $out = [];
  foreach ($cfg['tabs'] as $t) if (!empty($t['show'])) {
    if($t['type']==='server')$self ??= cts_self_names();
    $out[] = cts_tab_public($t, $cfg, $self);
  }
  return $out;
}

/*
 * Handle one action. $req is the request fields; returns [httpCode, body].
 * Kept free of $_POST and headers so it can be tested directly.
 */
function cts_action(string $method, array $req): array {
  $action = (string)($req['action'] ?? '');
  $cfg = cts_load();

  // Read-only actions may be GET. Anything that acts must be POST, which is
  // where Unraid enforces its CSRF token.
  $acts = ['localServer','detectMac','commandLaunch','sectionSave','exploreMenu','bridgestop','wgstart','wgrestore','bridgeplan','bridgerepair','bridgecreate','bridgerestore','toolbarstate','master','dockertagschange', 'wake', 'config', 'export', 'import', 'sync', 'wakeserver', 'activateTabs', 'quickact', 'quickall'];
  if (in_array($action, $acts, true) && $method !== 'POST') return [405, ['error' => 'POST required']];

  if(in_array($action,['commandLaunch','quickact','wake','wakeserver','sync'],true)&&!gp_master_enabled())return [403,['error'=>'GUI Plus is switched off.']];
  if(in_array($action,['export','sync','wakeserver','serverup'],true)){
    if(($req['revision']??null)!==hash('sha256',serialize($cfg)))return [409,['error'=>'Settings changed. Reload and review the selection again.']];
    if($action==='export'||$action==='sync'){
      try{$reviewed=gp_reviewed_selection($cfg,$req);}catch(Throwable $e){return [400,['error'=>'Review your selection before continuing.']];}
    }
  }
  $tabFor = function () use ($req, $cfg) {
    $id = (string)($req['tab'] ?? '');
    return cts_valid_id($id) ? cts_find($cfg['tabs'], $id) : null;
  };

  switch ($action) {
    case 'exploreMenu':
      require_once __DIR__.'/config-write.php';
      if(!gp_master_enabled())return [403,['error'=>'Turn on GUI Plus in Settings first.']];
      try{
        $lock=gp_config_lock();$current=gp_read_for_write();
        if(empty($current['explore']['tab'])||in_array('GPExplore',$current['bar']['hidden'],true)){
          $current['explore']['tab']=true;
          $current['bar']['hidden']=array_values(array_diff($current['bar']['hidden'],['GPExplore']));
          gp_commit_config(gp_checked_config($current),false);
        }
        return [200,['added'=>true]];
      }catch(Throwable $e){return [500,['error'=>'Couldn’t save the Explore tab. Check your GUI Plus settings.']];}
      finally{if(isset($lock))fclose($lock);}
    case 'bridgestop':case 'wgstart':case 'wgrestore':case 'bridgeplan':case 'bridgerepair':case 'bridgescan':case 'bridgecreate':case 'bridgerestore':
      require_once __DIR__.'/bridges.php';return gp_bridge_request($cfg,$req);
    case 'toolbarstate':
    case 'master':
      if(!in_array($req['enabled']??null,['0','1'],true))return [400,['error'=>'Choose enabled or disabled.']];
      $enabled=$req['enabled']==='1';
      $dir=cts_paths()['work'];
      if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))return [500,['error'=>'Cannot save the switch.']];
      $lock=@fopen($dir.'/master.lock','c');
      if(!$lock||!flock($lock,LOCK_EX))return [500,['error'=>'Cannot lock the switch.']];
      try{
        $toolbar=$action==='toolbarstate';
        if($toolbar&&!gp_toggle_visible(cts_load()))return [403,['error'=>'The shortcut is off. Refresh this page.']];
        if(!gp_set_switch($enabled))return [500,['error'=>'Could not save the GUI Plus switch.']];
        require_once __DIR__.'/usagecontroller.php';
        try{
          if(!$enabled)gp_usage_write(gp_control_dir().'/accounting-epoch',['id'=>bin2hex(random_bytes(16))]);
          gp_usage_cron_sync();
        }catch(Throwable $e){return [500,['enabled'=>gp_master_enabled(),'error'=>'The switch changed but the share schedule needs attention. Refresh and check Scheduler.']];}
        return [200,['enabled'=>$enabled]];
      }finally{fclose($lock);}
    case 'explore':
      require_once __DIR__.'/discovery.php';
      try {return [200,gp_discovery($cfg,in_array($req['view']??'',['search','compact','mappings'],true)?$req['view']:'full')];}
      catch(Throwable $e){return [500,['error'=>'Could not read the Explore catalogue.']];}
    case 'tailWebUI':
      if(!gp_master_enabled()||empty($cfg['networkTools']['tailWebUI']))return [200,[]];
      require_once __DIR__.'/tail-webui.php';
      try{return [200,gp_tail_webui()];}catch(Throwable $e){return [200,[]];}
    case 'dockertags':
    case 'dockertagschange':
      require_once __DIR__.'/dockertags.php';
      try {
        cts_tags_select((string)($req['scope']??'docker'));
        if ($action==='dockertags'&&!empty($req['display']))return [200,gp_display_tags()];
        if ($action==='dockertags') return [200,cts_tags_state(!empty($req['manager']),!empty($req['catalogue']))];
        $payload=json_decode((string)($req['payload']??''),true);
        if(!is_array($payload))return [400,['error'=>'Invalid tag request.']];
        if(($req['operation']??'')==='pins'&&!isset($payload['revision']))return [400,['error'=>'Reload quick filters before saving.']];
        return [200,cts_tags_action((string)($req['operation']??''),$payload)];
      } catch (RuntimeException|InvalidArgumentException $e) {return [400,['error'=>$e->getMessage()]];}
      catch(Throwable $e){return [400,['error'=>'Unable to load or save container tags.']];}
    case 'tabs':
      return [200, ['tabs' => cts_tabs_public($cfg)]];

    case 'status': {
      $tab = $tabFor();
      if (!$tab || $tab['type'] !== 'server') return [404, ['error' => 'No such server tab']];
      $s = cts_find($cfg['servers'], $tab['server']);
      if (!$s) return [404, ['error' => 'No such server']];
      return [200, ['up' => cts_is_self($s) || cts_is_up($s['url'])]];
    }

    case 'commandLaunch': {
      if(cts_legacy_installed())return [409,['error'=>'Custom Tab is still installed.']];
      $tab=$tabFor();
      if(!$tab||empty($tab['show'])||$tab['type']!=='command'||($req['revision']??'')!==gp_command_revision($tab))return [409,['error'=>'Command changed or unavailable. Refresh this page.']];
      try{return [200,['token'=>gp_command_ticket($tab)]];}catch(Throwable $e){return [409,['error'=>'Cannot prepare command. Refresh this page.']];}
    }
    case 'wake': {
      $tab = $tabFor();
      if (!$tab || $tab['type'] !== 'server') return [404, ['error' => 'No such server tab']];
      $s = cts_find($cfg['servers'], $tab['server']);
      if (!$s) return [404, ['error' => 'No such server']];
      [$ok, $msg] = cts_wake($s);
      return [$ok ? 200 : 500, ['ok' => $ok, 'message' => $msg]];
    }

    case 'localServer':
      require_once __DIR__.'/local-server.php';
      return [200,gp_local_server()];
    case 'detectMac':
      require_once __DIR__.'/server-assist.php';
      $key=$req['key']??null;
      if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))return [400,['error'=>'Enter a local IPv4 address.']];
      return [200,gp_server_assist_key($key)];
    case 'sectionSave':
      require_once __DIR__.'/settings-save.php';
      return gp_section_save($req);
    case 'config':
      // The full config, for the Settings page only. It is behind the login,
      // and it is the user's own data being edited.
      return [200, ['revision'=>hash('sha256',serialize($cfg)), 'config' => $cfg, 'pages'=>array_values(cts_page_catalogue()), 'menu' => cts_menu_pages(), 'icons' => cts_menu_icons(), 'always' => CTS_ALWAYS_SHOWN,
        'self' => array_values(array_map(
        fn($s) => $s['id'], array_filter($cfg['servers'], fn($s) => cts_is_self($s))))]];

    case 'export': {
      $pick=$reviewed;
      return [200, ['file' => cts_export_json(cts_select($cfg, $pick))]];
    }

    case 'import': {
      require_once __DIR__.'/config-write.php';
      try{
        $in=json_decode($req['file']??'',true,64,JSON_THROW_ON_ERROR);
        $pick=json_decode($req['pick']??'',true,64,JSON_THROW_ON_ERROR);
        if(!is_array($in)||!is_array($pick))throw new InvalidArgumentException('Invalid import file or selection.');
        return [200,gp_import_config($in,(string)($req['mode']??''),$pick,(string)($req['revision']??''))];
      }catch(InvalidArgumentException|RuntimeException $e){return [400,['error'=>$e->getMessage()]];}
      catch(Throwable $e){return [400,['error'=>'Invalid import. Check the file and selection.']];}
    }

    case 'sync': {
      $s = cts_find($cfg['servers'], (string)($req['server'] ?? ''));
      if (!$s) return [404, ['error' => 'No such server']];
      if(gp_sync_local($s))return [400,['error'=>'Choose a remote SSH destination.']];
      if(!in_array($req['mode']??null,['merge','replace'],true))return [400,['error'=>'Invalid sync mode.']];
      $pick=$reviewed;
      $mode = ($req['mode'] ?? '') === 'replace' ? 'replace' : 'merge';
      $r = cts_sync_one($s, cts_export_json(cts_select($cfg, $pick)), $mode);
      if ($r['state'] === 'unreachable' && $s['mac'] !== '' && !cts_is_up($s['url'], 1500)) $r['canWake'] = true;
      return [200, $r];
    }

    case 'wakeserver': {
      $s = cts_find($cfg['servers'], (string)($req['server'] ?? ''));
      if (!$s) return [404, ['error' => 'No such server']];
      if(gp_sync_local($s))return [400,['error'=>'Choose a remote SSH destination.']];
      [$ok, $m] = cts_wake($s);
      return [200, ['ok' => $ok, 'message' => $m]];
    }

    case 'serverup': {
      $s = cts_find($cfg['servers'], (string)($req['server'] ?? ''));
      if (!$s) return [404, ['error' => 'No such server']];
      return [200, ['up' => cts_is_self($s) || cts_is_up($s['url'])]];
    }

    case 'activateTabs': {
      require_once __DIR__.'/config-write.php';
      try{
        $lock=gp_config_lock();$current=gp_read_for_write();
        if(cts_legacy_installed()||($req['revision']??'')!==hash('sha256',serialize($current)))return [409,['error'=>'Refresh and check that Custom Tab has been removed.']];
        return [200,['ok'=>true,'tabs'=>cts_generate_pages($current)]];
      }catch(Throwable $e){return [500,['error'=>'Could not rebuild the menu.']];}
      finally{if(isset($lock))fclose($lock);}
    }

    case 'quick': {
      $tab = (string)($req['menu'] ?? '');
      if (!isset(CTS_QUICK_TABS[$tab])) return [404, ['error' => 'No such menu']];
      return [200, ['items' => cts_quick_menu($cfg, $tab)]];
    }

    case 'quickact': {
      [$ok, $m, $state] = cts_quick_act($cfg, (string)($req['menu'] ?? ''), (string)($req['name'] ?? ''), (string)($req['act'] ?? ''));
      return [200, ['ok' => $ok, 'message' => $m, 'state' => $state]];
    }

    // Docker storage usage, formatted the way Unraid formats disk usage.
    case 'vmfilters':
      return [200, ['vms' => (object)cts_vm_filter_metadata(($req['graphics']??'1')!=='0',($req['hardware']??'1')!=='0')]];

    case 'serverstorage': {
      require_once __DIR__ . '/storage.php';
      $scope = (string)($req['storage'] ?? '');
      $u = cts_storage_totals((array)@parse_ini_file('/var/local/emhttp/disks.ini', true), $scope);
      $u['scope'] = $scope;
      foreach (['total', 'used', 'free'] as $key) $u[$key . 'Text'] = cts_bytes($u[$key]);
      $u['color'] = cts_usage_color($u['pct']);
      return [200, ['storage' => $u]];
    }

    case 'dockerfilters': {
      require_once __DIR__.'/inventory.php';
      try{$out=gp_filter_inventory(($req['port']??'1')!=='0');}
      catch(Throwable $e){return [503,['error'=>'Docker information unavailable.']];}
      return [200, ['containers' => (object)$out]];
    }

    case 'sharefilters': {
      require_once __DIR__ . '/sharefilters.php';
      $read = fn($f) => (array)@parse_ini_file('/var/local/emhttp/' . $f . '.ini', $f !== 'var');
      return [200, ['shares' => (object)cts_share_filter_metadata($read('shares'), $read('sec'), $read('sec_nfs'), $read('var'))]];
    }

    case 'dockerusage': {
      $u = cts_docker_usage();
      if (!$u) return [200, ['usage' => null]];
      $u['usedText'] = cts_bytes($u['used']);
      $u['freeText'] = cts_bytes($u['free']);
      $u['totalText'] = cts_bytes($u['total']);
      $u['color'] = cts_usage_color($u['pct']);
      return [200, ['usage' => $u]];
    }

    // Every container and VM, for picking favourites on the settings page.
    case 'quickall':
      return [200, ['Docker' => array_keys(cts_containers()), 'VMs' => array_keys(cts_vms())]];

    // Up or down for every other server on the menu bar, checked in parallel.
    case 'servers': {
      $visible=[];
      foreach($cfg['tabs'] as $tab)if($tab['type']==='server'&&!empty($tab['show']))$visible[$tab['server']]=true;
      $self=cts_self_names();
      $others=array_values(array_filter($cfg['servers'],fn($s)=>isset($visible[$s['id']])&&!cts_is_self($s,$self)));
      return [200, ['up' => (object)cts_up_many($others)]];
    }

    default:
      return [400, ['error' => 'Unknown action']];
  }
}
