<?php
/* GUI Plus
 * Copyright 2026, SpaceinvaderOne
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License version 3, as published
 * by the Free Software Foundation.
 *
 * Moving tabs between servers: export with a chosen selection, import with
 * merge or replace and sync over SSH.
 */

require_once __DIR__ . '/lib.php';

/*
 * The part of a config named by $pick (lists of server and tab ids). A server
 * tab drags its server in with it, so an export never names a server the
 * receiving side won't have.
 */
function gp_reviewed_selection(array $cfg,array $req): array {
  $pick=json_decode((string)($req['pick']??''),true);
  if(!is_array($pick)||!in_array($pick['bar']??0,[0,1],true))throw new InvalidArgumentException();
  foreach(['servers','tabs'] as $key){
    $ids=$pick[$key]??null;
    if(!is_array($ids)||!array_is_list($ids))throw new InvalidArgumentException();
    $have=array_column($cfg[$key],'id');
    foreach($ids as $id)if(!is_string($id)||!in_array($id,$have,true))throw new InvalidArgumentException();
    if(count($ids)!==count(array_unique($ids)))throw new InvalidArgumentException();
  }
  if(!$pick['tabs']&&!$pick['servers']&&(empty($pick['bar'])||($req['mode']??'')==='replace'))throw new InvalidArgumentException();
  return $pick;
}
function gp_sync_local(array $server): bool {
  $host=strtolower(rtrim(cts_ssh_host($server),'.'));
  $local=cts_self_names();
  if(cts_is_self($server,$local)||in_array($host,$local,true)||in_array($host,['localhost','localhost.localdomain','0.0.0.0'],true)||str_starts_with($host,'127.'))return true;
  if(!cts_valid_host($host,false))return true;
  if(!getenv('CTS_SELF'))foreach(gethostbynamel($host)?:[] as $ip)if(in_array($ip,$local,true)||str_starts_with($ip,'127.'))return true;
  return false;
}

function cts_select(array $cfg, array $pick): array {
  $wantS = array_flip(array_map('strval', $pick['servers'] ?? []));
  $wantT = array_flip(array_map('strval', $pick['tabs'] ?? []));
  $out = cts_empty_config();
  $tabs = [];
  foreach ($cfg['tabs'] as $t) {
    if (!isset($wantT[$t['id']])) continue;
    if ($t['type'] === 'server') $wantS[$t['server']] = true;
    $tabs[] = $t;
  }
  foreach ($cfg['servers'] as $s) if (isset($wantS[$s['id']])) $out['servers'][] = $s;
  $out['tabs'] = $tabs;
  // The bar layout is only sent when asked for. Without it the receiving
  // side keeps its own.
  // Quick-menu favourites name this server's own containers and VMs, so they
  // stay behind.
  if (!empty($pick['bar'])) { $out['bar'] = $cfg['bar']; unset($out['bar']['quick']);
    foreach (['docker','vms'] as $page) unset($out['bar']['features'][$page]['quick']);
  }
  else unset($out['bar']);
  return $out;
}

function cts_export_json(array $part): string {
  $part['format'] = CTS_FORMAT;
  $part['exported'] = gmdate('c');
  return json_encode($part, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

/*
 * Bring $in into $cfg. "replace" drops unselected entries. "merge" updates
 * entries with the same id in place and adds new ones at the end, leaving
 * everything else alone. Returns [config, errors]; the config is validated.
 */
function cts_import(array $cfg, array $in, string $mode): array {
  $hasBar = isset($in['bar']);
  [$in, $errors] = cts_validate($in);
  if (isset($errors[0]) && strpos($errors[0], 'newer version') !== false) return [$cfg, $errors];
  // Only a command that is otherwise identical keeps its local visibility.
  // New commands and changes to any command field need local review. Direct
  // sync always sends commands hidden, so compare without that field.
  $local = array_column($cfg['tabs'], null, 'id');
  foreach ($in['tabs'] as $i => $tab) {
    $existing=$local[$tab['id']]??null;
    $in['tabs'][$i]['show']=$tab['type']==='command'
      ? $existing!==null && $existing['show'] && array_replace($existing,['show'=>false])===array_replace($tab,['show'=>false])
      : ($existing['show']??$tab['show']);
  }
  // A file without a bar layout leaves this server's layout alone, in either
  // mode. This server's quick-menu favourites are always kept.
  if (!$hasBar) $in['bar'] = $cfg['bar'];
  $in['bar']['quick'] = $cfg['bar']['quick'] ?? [];
  foreach (['docker','vms'] as $page) $in['bar']['features'][$page]['quick'] = cts_features($cfg['bar'])[$page]['quick'];
  unset($in['dockerTagPosition']);
  if(isset($cfg['dockerTagPosition']))$in['dockerTagPosition']=$cfg['dockerTagPosition'];
  unset($in['networkTools']);
  if(isset($cfg['networkTools']))$in['networkTools']=$cfg['networkTools'];
  unset($in['explore'],$in['storageInfo'],$in['toolbar']);
  if(isset($cfg['toolbar']))$in['toolbar']=$cfg['toolbar'];
  if(isset($cfg['storageInfo']))$in['storageInfo']=$cfg['storageInfo'];
  if(isset($cfg['explore']))$in['explore']=$cfg['explore'];
  if ($mode === 'replace') return [$in, $errors];
  $cfg['bar'] = $in['bar'];

  foreach (['servers', 'tabs'] as $list) {
    $index = [];
    foreach ($cfg[$list] as $i => $item) $index[$item['id']] = $i;
    foreach ($in[$list] as $item) {
      if (isset($index[$item['id']])) $cfg[$list][$index[$item['id']]] = $item;
      else { $cfg[$list][] = $item; $index[$item['id']] = count($cfg[$list]) - 1; }
    }
  }
  [$cfg, $more] = cts_validate($cfg);
  return [$cfg, array_merge($errors, $more)];
}

/* ---------- sync over SSH ---------- */

function cts_ssh_host(array $server): string {
  return $server['sshHost'] !== '' ? $server['sshHost'] : (string)parse_url($server['url'], PHP_URL_HOST);
}

// Never enrol a host or change SSH trust while transferring settings.
function cts_ssh_base(string $host): array {
  return [getenv('CTS_SSH')?:'/usr/bin/ssh','-T','-o','BatchMode=yes','-o','ConnectTimeout=6',
    '-o','StrictHostKeyChecking=yes','-o','UpdateHostKeys=no','-o','ForwardAgent=no',
    '-o','ClearAllForwardings=yes','-o','LogLevel=ERROR','root@'.$host];
}
function cts_sync_one(array $server,string $json,string $mode): array {
  $host=cts_ssh_host($server);
  if(!cts_valid_host($host,false))return ['state'=>'failed','message'=>'No usable SSH host for this server.'];
  if(!in_array($mode,['merge','replace'],true)||strlen($json)>1048576)return ['state'=>'failed','message'=>'Invalid sync mode or export too large.'];
  // Send commands hidden even to a receiver that relies on the incoming flag.
  try{
    $payload=json_decode($json,false,64,JSON_THROW_ON_ERROR);
    if(!is_object($payload))throw new InvalidArgumentException();
    $commands=false;
    foreach($payload->tabs??[] as $tab)if(($tab->type??null)==='command'){
      $tab->show=false;$commands=true;
    }
    if($commands)$json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    if(strlen($json)>1048576)throw new InvalidArgumentException();
  }catch(Throwable $e){return ['state'=>'failed','message'=>'Check the selected tabs before syncing.'];}
  $remote='test -x /usr/local/emhttp/plugins/'.CTS_NAME.'/scripts/guiplus-import || { echo CTS_NOPLUGIN; exit 4; }; '
         .'/usr/local/emhttp/plugins/'.CTS_NAME.'/scripts/guiplus-import '.$mode;
  $cmd=cts_ssh_base($host);$cmd[]=$remote;
  $p=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['redirect',1]],$pipes);
  if(!is_resource($p))return ['state'=>'failed','message'=>'Could not start SSH.'];
  $deadline=hrtime(true)+20000000000;$offset=0;$out='';$error=null;$rc=-1;
  try{
    foreach($pipes as $pipe)stream_set_blocking($pipe,false);
    while(true){
      if(hrtime(true)>=$deadline){$error='Sync timed out. Check the destination before retrying.';break;}
      if(isset($pipes[0])){
        $n=@fwrite($pipes[0],substr($json,$offset,16384));
        if($n!==false)$offset+=$n;
        if($n===false||$offset===strlen($json)){fclose($pipes[0]);unset($pipes[0]);}
      }
      $chunk=fread($pipes[1],16384);
      if($chunk===false){$error='Cannot read the SSH response.';break;}
      $out.=$chunk;
      if(strlen($out)>65536){$error='SSH response too large. Check the destination.';break;}
      $status=proc_get_status($p);
      if(!$status['running']){
        $rc=$status['exitcode'];$out.=stream_get_contents($pipes[1],65537-strlen($out));
        if(strlen($out)>65536)$error='SSH response too large. Check the destination.';
        break;
      }
      if($chunk===''&&empty($n))usleep(20000);
      $n=0;
    }
  }finally{
    if($error!==null)proc_terminate($p,9);
    foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
    proc_close($p);
  }
  if($error!==null)return ['state'=>'failed','message'=>$error];
  if($rc===0&&$offset!==strlen($json))return ['state'=>'failed','message'=>'Incomplete transfer. Check the destination.'];
  return cts_sync_result($rc,$out,$server['name']);
}

// Turn ssh's exit code and output into something a person can act on.
function cts_sync_result(int $rc, string $out, string $name): array {
  if (strpos($out, 'CTS_NOPLUGIN') !== false) {
    return ['state' => 'noplugin', 'message' => "GUI Plus isn't installed on $name. Install it there, then sync again."];
  }
  if (preg_match('/REMOTE HOST IDENTIFICATION HAS CHANGED|Host key verification failed|strict checking|No .* host key is known/i', $out)) {
    return ['state'=>'hostkey','message'=>"SSH could not verify $name. Confirm its fingerprint independently before updating known_hosts."];
  }
  if (preg_match('/Permission denied/i', $out)) {
    return ['state' => 'nokey', 'message' => "$name didn't accept this server's SSH key. Exchange SSH keys between the two servers, then sync again."];
  }
  if ($rc === 255) {
    return ['state' => 'unreachable', 'message' => "Couldn't reach $name over SSH. It may be asleep or off, or SSH may be turned off on it."];
  }
  if($rc!==0)return ['state'=>'failed','message'=>"Sync failed on $name. Check the destination before retrying."];
  $last = trim((string)strrchr("\n" . trim($out), "\n"));
  $res = json_decode($last, true);
  if (!is_array($res)) return ['state' => 'failed', 'message' => "$name gave an unexpected reply: " . mb_substr(trim($out), 0, 200)];
  if (empty($res['ok'])) return ['state' => 'failed', 'message' => "$name: " . implode(' ', (array)($res['errors'] ?? []))];
  $msg = "Synced: $name now has " . (int)$res['tabs'] . ' tabs on its menu bar.';
  if (!empty($res['errors'])) $msg .= ' Notes: ' . implode(' ', $res['errors']);
  return ['state' => 'synced', 'message' => $msg];
}
