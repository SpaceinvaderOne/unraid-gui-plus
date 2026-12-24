<?php
/* User-defined bridge creation and read-only template comparisons. GPL-3.0. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/quick.php';
require_once __DIR__.'/bridgeguard.php';
require_once __DIR__.'/wgstart.php';

function gp_bridge_reason(string $name): string {
  if (str_starts_with(strtolower($name),'container:')) return 'Shared container networking. Review the network provider.';
  if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D',$name)) return 'Use 1–63 letters, numbers, dots, underscores or hyphens, starting with a letter or number.';
  if (preg_match('/^wg(?:$|[0-9])/iD',$name)) return 'Use VPN Manager for WireGuard networks.';
  if (preg_match('/^(?:bridge|default|none|host|container|ingress|docker_gwbridge|constructor|prototype|toString|valueOf|hasOwnProperty|(?:docker|br|eth|bond|wlan|tun|tap|vlan|tailscale|virbr|vnet|vtun)\d+(?:\.\d+)?|br-[0-9a-f]+)$/iD',$name)) return 'Reserved or managed network. Review Docker, network or VPN settings.';
  if (preg_match('/(?:_default|_default_[0-9]+)$/iD',$name)) return 'Possible Compose network. Restore it through its project.';
  return '';
}
function gp_bridge_templates(string $dir): array {
  if(!is_dir($dir)||!is_readable($dir))throw new RuntimeException('Saved Docker templates are unavailable.');
  $templates=[];$skipped=0;
  foreach(glob($dir.'/*.xml')?:[] as $file){
    if(is_link($file)||!is_file($file)||filesize($file)>2097152){$skipped++;continue;}
    $raw=@file_get_contents($file,false,null,0,2097153);
    if(!$raw||strlen($raw)>2097152||stripos($raw,'<!DOCTYPE')!==false){$skipped++;continue;}
    $xml=@simplexml_load_string($raw,'SimpleXMLElement',LIBXML_NONET);
    if($xml===false||$xml->getName()!=='Container'){$skipped++;continue;}
    $name=trim((string)$xml->Name);$primary=trim((string)$xml->Network);
    if($primary==='')$primary=trim((string)$xml->Networking->Mode);
    if(!cts_valid_container_name($name)){$skipped++;continue;}
    $extra=preg_split('/[\s,]+/',trim((string)$xml->ExtraNetworks),-1,PREG_SPLIT_NO_EMPTY);
    $params=(string)$xml->ExtraParams;
    $templates[]=['name'=>$name,'primary'=>$primary,'extra'=>array_values(array_unique($extra)),
      'fixed'=>trim((string)$xml->MyIP)!==''||preg_match('/(?:^|\s)--ip(?:6)?(?:=|\s)/',$params),
      'override'=>str_contains(strtolower($raw),'com.docker.compose.project')||preg_match('/(?:^|\s)--net(?:work)?(?:=|\s)|com\.docker\.compose\./i',$params)===1];
  }
  return [$templates,$skipped];
}
function gp_bridge_docker(string $resource,?string $create=null,?string $wgSubnet=null): array {
  if(!in_array($resource,['networks','containers/json?all=1','networks/create'],true)||($resource==='networks/create')!==($create!==null))throw new InvalidArgumentException('Unsupported Docker request.');
  $c=curl_init('http://localhost/'.$resource);$body='';
  curl_setopt_array($c,[CURLOPT_UNIX_SOCKET_PATH=>'/var/run/docker.sock',CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>12,
    CURLOPT_WRITEFUNCTION=>static function($c,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>16777216)return 0;$body.=$chunk;return strlen($chunk);}]);
  if($create!==null){
    $payload=['Name'=>$create,'Driver'=>'bridge','CheckDuplicate'=>true];
    if($wgSubnet!==null){
      if(PHP_SAPI!=='cli'||!gp_wg_name($create)||$wgSubnet!=='172.31.'.(200+(int)substr($create,2)).'.0/24')throw new InvalidArgumentException('Invalid VPN network.');
      $payload['Options']=['com.docker.network.driver.mtu'=>'1420'];$payload['IPAM']=['Config'=>[['Subnet'=>$wgSubnet]]];
    }elseif(gp_bridge_reason($create)!=='')throw new InvalidArgumentException('Invalid bridge name.');
    curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode($payload)]);
  }
  $ok=curl_exec($c);$status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);$value=json_decode($body,true);
  if(!$ok||!is_array($value)||$status!==($create===null?200:201)){
    if($create!==null)throw new RuntimeException('Docker did not confirm creation. Check the network list before retrying.');
    throw new RuntimeException('Cannot read Docker networks. Check that Docker is running.');
  }
  return $value;
}
function gp_bridge_inventory(): array {
  $networks=[];$containers=[];
  foreach(gp_bridge_docker('networks') as $n){
    $name=$n['Name']??'';if($name==='')continue;
    if(isset($networks[$name]))throw new RuntimeException('Duplicate Docker network name. Review manually.');
    $networks[$name]=['ipv6'=>!empty($n['EnableIPv6']),'options'=>$n['Options']??[],'ipam'=>$n['IPAM']['Config']??[],'driver'=>$n['Driver']??'','id'=>$n['Id']??'','compose'=>isset($n['Labels']['com.docker.compose.project']),
      'subnet'=>implode(', ',array_filter(array_column($n['IPAM']['Config']??[],'Subnet'),static fn($s)=>is_string($s)&&preg_match('~^[0-9a-fA-F:./]+$~D',$s)))];
  }
  foreach(gp_bridge_docker('containers/json?all=1') as $c){
    $name=ltrim($c['Names'][0]??'','/');if($name==='')continue;
    $containers[$name]=['stopId'=>(($c['Labels']['net.unraid.docker.managed']??'')==='dockerman'&&preg_match('/^[a-f0-9]{64}$/D',$c['Id']??''))?$c['Id']:'','running'=>($c['State']??'')==='running','mode'=>$c['HostConfig']['NetworkMode']??'','compose'=>isset($c['Labels']['com.docker.compose.project']),
      'ids'=>array_map(static fn($endpoint)=>(string)($endpoint['NetworkID']??''),$c['NetworkSettings']['Networks']??[]),
      'attached'=>array_keys($c['NetworkSettings']['Networks']??[])];
  }
  return [$networks,$containers];
}
function gp_bridge_stale(string $old,string $new): bool {
  return preg_match('/^[a-f0-9]{64}$/D',$old)===1&&preg_match('/^[a-f0-9]{64}$/D',$new)===1&&$old!==$new;
}
function gp_wg_name(string $name): bool {
  // Linux reserves tables 253–255. Never treat them as tunnel routes.
  return preg_match('/^wg(?:0|[1-9][0-9]?)$/D',$name)===1 && (int)substr($name,2)<=52;
}
function gp_bridge_compare(array $templates,array $networks,array $containers,int $skipped=0,array $conflicts=[]): array {
  $groups=[];$counts=array_count_values(array_column($templates,'name'));
  foreach($templates as $t){
    $name=$t['name'];$live=$containers[$name]??null;$primary=$t['primary'];
    foreach(array_unique(array_merge([$primary],$t['extra'])) as $network){
      if($network===''||strtolower($network)==='none')continue;
      $main=$network===$primary;$exists=isset($networks[$network]);
      $wg=gp_wg_name($network);
      // An incomplete check must not flag a container that is attached correctly.
      $unverified=($conflicts[$network]??'')===GP_BRIDGE_UNKNOWN;$clash=!$unverified&&!empty($conflicts[$network]);
      if(!$wg&&gp_bridge_reason($network)!=='')continue;
      if(!empty($live['compose'])||!empty($networks[$network]['compose']))continue;
      if($exists&&($networks[$network]['driver']??'bridge')!=='bridge')continue;
      $mismatch=$live&&$main&&$live['mode']==='none';
      $extraMissing=$live&&!$main&&!in_array($network,$live['attached'],true);
      $stale=$exists&&$live&&gp_bridge_stale($live['ids'][$network]??'',$networks[$network]['id']??'');
      if(!$clash&&!$mismatch&&!$extraMissing&&!$stale&&($exists||in_array(strtolower($network),['bridge','host','default'],true)||str_starts_with($network,'container:')))continue;
      $reason='';
      if($counts[$name]>1)$reason='Multiple templates use this container name. Review them manually.';
      elseif($t['override'])$reason='Extra parameters control networking. Review the template manually.';
      elseif($t['fixed']&&$main)$reason='Static address configured. Restore the correct subnet manually.';
      elseif($main&&$live&&!in_array($live['mode'],['none',$network],true))$reason='Container has another network configuration. Review it manually.';

      if(!isset($groups[$network]))$groups[$network]=['name'=>$network,'conflict'=>$conflicts[$network]??'','unverified'=>$unverified,'exists'=>$exists,'wireguard'=>$wg,'reason'=>'','references'=>[]];
      if($reason!=='')$groups[$network]['reason']=$reason;
      $groups[$network]['references'][]=['name'=>$name,'role'=>$main?'Primary':'Additional','stopId'=>($main&&$mismatch&&$reason===''&&!empty($live['running']))?($live['stopId']??''):'','installed'=>$live!==null,'running'=>!empty($live['running']),'current'=>$live['mode']??'Not installed','stale'=>$stale,'warn'=>$live&&($clash||!$exists||$mismatch||$extraMissing||$stale),'editable'=>$live&&!$live['compose']&&$counts[$name]===1];
    }
  }
  return ['checked'=>count($templates),'skipped'=>$skipped,'groups'=>array_values($groups)];
}
// One outstanding swap at a time. This lives on flash, not in the volatile
// operation lock directory. Never infer ownership or delete by name pattern.
function gp_bridge_journal_path(): string {
  return dirname(cts_paths()['config']).'/bridge-repair.json';
}
function gp_bridge_review(): ?string {
  $file=gp_bridge_journal_path();clearstatcache(true,$file);
  if(!file_exists($file)&&!is_link($file))return null;
  $record=is_file($file)&&!is_link($file)?json_decode((string)@file_get_contents($file,false,null,0,4096),true):null;
  $detail='The operation record is incomplete.';
  if(is_array($record)&&is_string($record['name']??null)&&is_string($record['stage']??null)&&is_string($record['rollback']??null)&&
     is_string($record['originalId']??null)&&is_string($record['candidateId']??null)&&gp_bridge_stale($record['originalId'],$record['candidateId'])){
    $detail="Check {$record['name']} in Docker. Original: {$record['originalId']} (possible name {$record['rollback']}). Replacement: {$record['candidateId']} (possible name {$record['stage']}).";
  }
  return "Docker repair in progress or interrupted. Wait for it to finish and recheck. If this notice remains, manual review is required. $detail Keep both stopped. Verify names, IDs, storage and network before choosing which to keep. Only after resolving the repair, remove the record at $file to allow further repairs.";
}
function gp_bridge_start_conflict(string $name,?array $network,?callable $query=null): string {
  if(!gp_wg_name($name)||($network!==null&&(!empty($network['ipv6'])||!empty($network['compose'])||
     ($network['options']['com.docker.network.driver.mtu']??'')!=='1420')))
    return 'Check the WireGuard network settings in VPN Manager before starting the tunnel.';
  return gp_bridge_conflict($name,$network,$query,true);
}
function gp_bridge_scan(): array {
  // A missing canonical container, unavailable templates or a stopped daemon
  // must not hide the only durable evidence of an interrupted rename.
  if($notice=gp_bridge_review())return ['checked'=>0,'skipped'=>0,'groups'=>[],'review'=>$notice];
  [$templates,$skipped]=gp_bridge_templates('/boot/config/plugins/dockerMan/templates-user');
  [$networks,$containers]=gp_bridge_inventory();
  $query=gp_bridge_snapshot();$conflicts=[];
  foreach($templates as $template){
    foreach(array_merge([$template['primary']],$template['extra']) as $name){
      if(isset($conflicts[$name])||(!gp_wg_name($name)&&gp_bridge_reason($name)!==''))continue;
      $net=$networks[$name]??null;
      if($net&&($net['driver']!=='bridge'||$net['compose']))continue;
      $conflicts[$name]=gp_wg_name($name)&&!is_dir('/sys/class/net/'.$name)
        ?gp_bridge_start_conflict($name,$net,$query):gp_bridge_conflict($name,$net,$query);
    }
  }
  $result=gp_bridge_compare($templates,$networks,$containers,$skipped,$conflicts);
  // Attached containers are not flagged for an incomplete check. List the names
  // so a recovery never reports an unchecked network as working.
  $result['unverified']=array_map('strval',array_keys($conflicts,GP_BRIDGE_UNKNOWN,true));
  foreach($result['groups'] as &$group){
    if(!$group['wireguard'])continue;
    $group['vpnStatus']=gp_wg_status($group['name'],$group['exists']);
    if($group['vpnStatus']==='inactive'&&!$group['conflict']&&array_filter($group['references'],static fn($r)=>$r['warn'])){
      $revision=gp_wg_start_revision($group['name']);
      if($revision!=='')$group['startRevision']=$revision;
    }
  }
  unset($group);
  return $result;
}
function gp_bridge_create(string $name,callable $docker,?callable $query=null): array {
  $reason=gp_bridge_reason($name);if($reason!=='')throw new InvalidArgumentException($reason);
  foreach($docker('networks') as $n)if(strcasecmp($n['Name']??'',$name)===0)throw new RuntimeException('That network already exists.');
  $new=$docker('networks/create',$name);
  $matches=array_values(array_filter($docker('networks'),fn($n)=>strcasecmp($n['Name']??'',$name)===0));
  $n=$matches[0]??[];
  if(count($matches)===1&&$n['Name']===$name&&preg_match('/^[a-f0-9]{64}$/D',$new['Id']??'')&&($n['Id']??'')===$new['Id']&&($n['Driver']??'')==='bridge'&&!isset($n['Labels']['com.docker.compose.project'])){
    $network=['driver'=>$n['Driver'],'id'=>$n['Id'],'options'=>$n['Options']??[],'ipam'=>$n['IPAM']['Config']??[]];
    if($conflict=gp_bridge_conflict($name,$network,$query))throw new RuntimeException('Docker created the network, but GUI Plus couldn’t verify its routes. '.$conflict);
    $subnets=[];foreach($n['IPAM']['Config']??[] as $ip)if(preg_match('~^[0-9a-fA-F:./]+$~D',$ip['Subnet']??''))$subnets[]=$ip['Subnet'];
    return ['name'=>$name,'networkId'=>$new['Id'],'subnet'=>implode(', ',$subnets)];
  }
  throw new RuntimeException('Network creation could not be verified. Refresh before retrying.');
}
// No traffic, mutations or configuration values. A missing bridge can only
// pass a preview. For an existing bridge also verify forwarding and identity.
function gp_wg_status(string $name,?bool $exists=null): string {
  if(!gp_wg_name($name))return 'unknown';
  clearstatcache();
  if(!is_file('/etc/wireguard/'.$name.'.conf'))return 'missing';
  if(!is_dir('/sys/class/net/'.$name))return 'inactive';
  try{
    if($exists===null){
      $matches=array_filter(gp_bridge_docker('networks'),static fn($n)=>($n['Name']??'')===$name);
      if(count($matches)>1)return 'unknown';
      $exists=(bool)$matches;
    }
    gp_wg_helper($name,$exists?'check':'preview');
    return 'ready';
  }catch(RuntimeException $e){
    return match($e->getCode()){
      14=>'inactive',5,6,7,9,10,11,12,13=>'routing',default=>'unknown'
    };
  }catch(Throwable $e){return 'unknown';}
}
function gp_wg_helper(string $name,string $operation): ?string {
  if(!gp_wg_name($name)||!in_array($operation,['check','preview','restore'],true))throw new InvalidArgumentException('Invalid WireGuard operation.');
  $proc=proc_open(['/usr/bin/timeout','25','/usr/bin/php',dirname(__DIR__).'/scripts/guiplus-wg',$name,$operation],
    [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes,'/usr/local/emhttp');
  if(!is_resource($proc))throw new RuntimeException('Cannot open the VPN Manager helper.');
  $reply=trim(stream_get_contents($pipes[1]));fclose($pipes[1]);$rc=proc_close($proc);
  if($rc===0&&$operation==='preview'&&$reply==='verified')return null;
  if($rc===0&&$operation!=='preview'&&preg_match('/^verified:([a-f0-9]{64})$/D',$reply,$match))return $match[1];
  throw new RuntimeException('Couldn’t verify the WireGuard network and route. Check VPN Manager and try again.',$rc);
}
// Stopping a disconnected application is separate from approving a replacement.
function gp_bridge_stop(array $req,callable $scan,callable $inspect,callable $stop): array {
  $name=$req['container']??'';$id=$req['id']??'';$network=$req['network']??'';
  if(($req['confirm']??'')!=='stop-disconnected'||!is_string($name)||!cts_valid_container_name($name)||
    !is_string($id)||!preg_match('/^[a-f0-9]{64}$/D',$id)||!is_string($network)||$network==='')throw new InvalidArgumentException('Confirm which container to stop.');
  $state=$scan();$matches=[];
  foreach($state['groups'] as $group)if($group['name']===$network)foreach($group['references'] as $ref){
    if($ref['name']===$name&&$ref['role']==='Primary'&&$ref['warn']&&$ref['running']&&$ref['current']==='none'&&($ref['stopId']??'')===$id)$matches[]=$ref;
  }
  if(!empty($state['review'])||count($matches)!==1)throw new RuntimeException('The network or container changed. Select Check again.');
  $app=$inspect($name);
  if($app->Id!==$id||$app->Name!=='/'.$name||$app->State->Status!=='running'||$app->State->Paused||$app->HostConfig->AutoRemove||
     $app->HostConfig->NetworkMode!=='none'||!empty($app->HostConfig->ContainerIDFile)||
     ($app->Config->Labels->{'net.unraid.docker.managed'}??'')!=='dockerman'||isset($app->Config->Labels->{'com.docker.compose.project'}))
    throw new RuntimeException('Check the container on the Docker page before stopping it.');
  $stop($id);
  $now=$inspect($name);
  if($now->Id!==$id||$now->State->Running||$now->State->Status!=='exited')throw new RuntimeException('Couldn’t confirm the container stopped. Select Check again.');
  return ['stopped'=>$name];
}
function gp_bridge_request(array $cfg,array $req): array {
  $settings=$cfg['networkTools']??[];$action=$req['action'];
  if(!gp_master_enabled()||empty($settings[$action==='bridgecreate'?'create':'detect']))return [403,['error'=>'Enable the corresponding Docker networking switch and apply changes first.']];
  try{
    if($action==='bridgescan')return [200,gp_bridge_scan()];
    if($action==='bridgerestore'&&($req['confirm']??'')!=='standard-bridge')return [400,['error'=>'Confirm that a standard Docker bridge is suitable.']];
    if($action==='bridgecreate'&&($req['confirm']??'')!=='bridge')return [400,['error'=>'Confirm standard bridge creation first.']];
    $dir=cts_paths()['work'];if(!is_dir($dir)&&!@mkdir($dir,0700,true))throw new RuntimeException('Could not prepare the operation.');
    $lock=fopen($dir.'/bridge.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('Another network operation is in progress.');
    if($action==='wgstart')return [200,gp_wg_start_action($req,'gp_bridge_scan','gp_wg_start_native')];
    if($action==='bridgestop'){
      require_once __DIR__.'/bridge_repair.php';
      return [200,gp_bridge_stop($req,'gp_bridge_scan',static fn($name)=>gp_repair_api('container',$name),
        static fn($id)=>cts_docker()['client']->stopContainer($id))];
    }
    if($action==='wgrestore'){
      $name=(string)($req['name']??'');
      if(!gp_wg_name($name)||($req['confirm']??'')!=='wireguard')throw new InvalidArgumentException('Review the WireGuard network first.');
      $group=array_column(gp_bridge_scan()['groups'],null,'name')[$name]??null;
      if(!empty($group['conflict']))throw new RuntimeException($group['conflict']);
      if(!$group||$group['exists']||!$group['wireguard']||($group['vpnStatus']??null)!=='ready'||$group['reason']!=='')throw new RuntimeException('This network is not eligible for WireGuard recovery.');
      try{$id=gp_wg_helper($name,'restore');}
      catch(RuntimeException $e){throw new RuntimeException('The network may have been created, but routing couldn’t be verified. Leave the containers stopped and select Check again.');}
      return [200,['created'=>$name,'networkId'=>$id]];
    }
    if(in_array($action,['bridgeplan','bridgerepair'],true)){
      require_once __DIR__.'/bridge_repair.php';
      $plan=gp_repair_plan((string)($req['container']??''),$action==='bridgeplan');
      if($action==='bridgeplan')return [200,$plan['public']];
      if(($req['confirm']??'')!=='replace-and-retire')return [400,['error'=>'Review and confirm the replacement first.']];
      return [200,gp_repair_confirmed($plan,(string)($req['token']??''),($req['download']??'')==='approved','gp_repair_api','gp_repair_pull','gp_repair_plan')];
    }
    if($action==='bridgecreate')return [200,gp_bridge_create(trim((string)($req['name']??'')),'gp_bridge_docker')];
    if($action!=='bridgerestore')throw new InvalidArgumentException('Unknown network action.');
    $names=json_decode((string)($req['names']??''),true);
    if(!is_array($names)||!array_is_list($names)||count($names)!==1)throw new InvalidArgumentException('Confirm one standard bridge at a time.');
    foreach($names as $name)if(!is_string($name)||gp_bridge_reason($name)!=='')throw new InvalidArgumentException('Review the selected network names.');
    $groups=array_column(gp_bridge_scan()['groups'],null,'name');$created=[];$errors=[];
    foreach(array_unique($names) as $name){
      $g=$groups[$name]??null;
      if(!$g||!empty($g['conflict'])||$g['exists']||$g['reason']!==''){$errors[]='A selected network is no longer eligible. Review the refreshed list.';continue;}
      try{$created[]=gp_bridge_create($name,'gp_bridge_docker');}catch(RuntimeException $e){$errors[]=$name.': '.$e->getMessage();}
    }
    return [200,['created'=>$created,'errors'=>$errors]];
  }catch(RuntimeException|InvalidArgumentException $e){return [400,['error'=>$e->getMessage()]];}
  catch(Throwable $e){return [400,['error'=>'Could not check Docker networking. Refresh and try again.']];}
  finally{if(isset($lock)&&is_resource($lock))fclose($lock);}
}
