<?php
/* Stopped-container bridge recovery. Explicit missing-image pulls only. No starts. Only retire the verified, stopped original. GPL-3.0. */
require_once __DIR__.'/bridges.php';
require_once __DIR__.'/reapply.php';

class GpMissingImage extends RuntimeException {}
class GpRenameRejected extends RuntimeException {}
class GpInspectUnavailable extends RuntimeException {}
function gp_repair_api(string $op,string $id,string $name='',?object $body=null): object {
  if(!in_array($op,['container','image','create','rename','retire'],true))throw new InvalidArgumentException('Unsupported recovery operation.');
  if(in_array($op,['rename','retire'],true)&&!preg_match('/^[a-f0-9]{64}$/D',$id))throw new RuntimeException('Invalid container identity.');
  if(in_array($op,['create','rename'],true)&&!cts_valid_container_name($name))throw new RuntimeException('Invalid recovery name.');
  $path=match($op){
    'container'=>'containers/'.rawurlencode($id).'/json',
    'image'=>'images/'.rawurlencode($id).'/json',
    'create'=>'containers/create?name='.rawurlencode($name),
    'retire'=>'containers/'.$id.'?force=false&v=false',
    'rename'=>'containers/'.$id.'/rename?name='.rawurlencode($name)
  };
  $c=curl_init('http://localhost/'.$path);$raw='';
  curl_setopt_array($c,[CURLOPT_UNIX_SOCKET_PATH=>'/var/run/docker.sock',CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>30,
    CURLOPT_WRITEFUNCTION=>static function($c,$part)use(&$raw){if(strlen($raw)+strlen($part)>8388608)return 0;$raw.=$part;return strlen($part);}]);
  if($op==='retire')curl_setopt($c,CURLOPT_CUSTOMREQUEST,'DELETE');
  if($op==='create'||$op==='rename')curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>$body?json_encode($body,JSON_THROW_ON_ERROR):'']);
  $ok=curl_exec($c);$code=curl_getinfo($c,CURLINFO_RESPONSE_CODE);
  if($op==='container'&&(!$ok||$code>=500))throw new GpInspectUnavailable('Docker couldn’t read the container settings.');
  if($op==='rename'&&$ok&&$code===409)throw new GpRenameRejected('Container name in use.');
  if($op==='image'&&$ok&&$code===404)throw new GpMissingImage('Image missing. Restore the image in Docker, then recheck.');
  if(!$ok||$code!==match($op){'create'=>201,'rename','retire'=>204,default=>200})throw new RuntimeException('Docker did not confirm '.$op.' (HTTP '.$code.').');
  if(in_array($op,['rename','retire'],true))return (object)[];
  $out=json_decode($raw);if(!is_object($out))throw new RuntimeException('Docker returned an incomplete response.');return $out;
}
// The only pull source is the saved template, already matched to Config.Image.
function gp_repair_image_state(object $c,callable $api): bool {
  $ref=$c->Config->Image;
  try{$tag=$api('image',$ref);}catch(GpMissingImage $e){
    try{$api('image',$c->Image);}catch(GpMissingImage $missing){
      if(strlen($ref)>255||!preg_match('~^(?:[a-z0-9][a-z0-9.-]*:[0-9]+/)?(?:[a-z0-9][a-z0-9._-]*/)*[a-z0-9][a-z0-9._-]*(?::[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,127}|@sha256:[a-f0-9]{64})?$~D',$ref)||str_starts_with($ref,'sha256:')||preg_match('/^[a-f0-9]{12,64}$/D',$ref))throw new RuntimeException('Review the image reference manually.');
      return true;
    }
    throw new RuntimeException('Original image still installed but untagged. Review in Docker.');
  }
  if($tag->Id!==$c->Image)throw new RuntimeException('The local image tag has changed. Review manually.');
  return false;
}
function gp_repair_pull(string $ref): void {
  // No shell, no registry credentials supplied by the browser, no container operations.
  $proc=proc_open(['/usr/bin/timeout','240','/usr/bin/docker','image','pull','--quiet','--',$ref],
    [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);
  if(!is_resource($proc)||proc_close($proc)!==0)throw new RuntimeException('Download failed. The original container was not changed.');
}
function gp_repair_confirmed(array $plan,string $token,bool $consent,callable $api,callable $pull,callable $refresh): array {
  $p=$plan['public'];
  if(!$token||!hash_equals($p['token'],$token)||$p['missing'])throw new RuntimeException('Configuration changed. Recheck before restoring.');
  if(!$p['download'])return gp_repair_execute($plan,$token,$api);
  if(!$consent||isset($plan['resumeId']))throw new RuntimeException('Select the missing image to approve its download.');
  $ref=$plan['original']->Config->Image;
  if(!gp_repair_image_state($plan['original'],$api))throw new RuntimeException('Image availability changed. Recheck before restoring.');
  $pull($ref);
  $image=$api('image',$ref);
  if(!preg_match('/^sha256:[a-f0-9]{64}$/D',$image->Id??''))throw new RuntimeException('Download could not be verified.');
  if($image->Id!==$plan['original']->Image)throw new RuntimeException('The downloaded image differs from the original. The container hasn’t been replaced. Check the image and template in Docker.');
  $fresh=$refresh($p['name']);
  if($fresh['original']->Image!==$image->Id||$fresh['public']['fingerprint']!==$p['fingerprint']||$fresh['body']->NetworkingConfig!=$plan['body']->NetworkingConfig||isset($fresh['resumeId']))throw new RuntimeException('Configuration changed during download. Recheck before restoring.');
  return gp_repair_execute($fresh,$fresh['public']['token'],$api);
}
function gp_repair_ports(SimpleXMLElement $xml): array {
  $ports=[];
  foreach($xml->xpath('/Container/Config[@Type="Port"]') as $p){
    $target=trim((string)$p['Target']);$host=trim((string)$p);$protocol=strtolower(trim((string)$p['Mode']));
    if($host==='')continue;
    foreach([$target,$host] as $v)if(!preg_match('/^[1-9][0-9]{0,4}$/D',$v)||(int)$v>65535)throw new RuntimeException('Review advanced port mappings in the template.');
    if(!in_array($protocol,['tcp','udp'],true))throw new RuntimeException('Review this port protocol manually.');
    $ports[$target.'/'.$protocol][]=(object)['HostIp'=>'','HostPort'=>$host];
  }
  return $ports;
}
function gp_repair_prepare(object $c,SimpleXMLElement $xml,array $network,string $name): array {
  $h=$c->HostConfig;$cfg=$c->Config;$net=trim((string)$xml->Network);
  if($c->Name!=='/'.$name||!cts_valid_container_name($name)||strlen($name)>90||(string)$xml->Name!==$name||!preg_match('/^[a-f0-9]{64}$/D',$c->Id))throw new RuntimeException('Container identity changed.');
  if(!in_array($c->State->Status,['created','exited'],true)||$c->State->Running||$c->State->Paused)throw new RuntimeException('Stop the container first. GUI Plus never stops a running container for repair.');
  $endpoint=$c->NetworkSettings->Networks->{$net}??null;
  $stale=$h->NetworkMode===$net&&gp_bridge_stale($endpoint->NetworkID??'',$network['id']??'');
  if((!$stale&&$h->NetworkMode!=='none')||array_diff(array_keys((array)$c->NetworkSettings->Networks),[$h->NetworkMode]))throw new RuntimeException('Only None or a verified stale primary bridge can be repaired.');
  if($stale&&(!empty($endpoint->EndpointID)||!empty((array)($endpoint->IPAMConfig??[]))||!empty($endpoint->Aliases)||!empty($endpoint->Links)||!empty((array)($endpoint->DriverOpts??[]))||!empty($endpoint->GwPriority)))throw new RuntimeException('Custom endpoint settings need manual review.');
  if((gp_bridge_reason($net)!==''&&!(gp_wg_name($net)&&!empty($network['wgVerified'])))||($network['driver']??'')!=='bridge'||!empty($network['compose'])||empty($network['id']))throw new RuntimeException('A standard user-defined bridge is required.');
  if(($cfg->Labels->{'net.unraid.docker.managed'}??'')!=='dockerman'||isset($cfg->Labels->{'com.docker.compose.project'})||$h->AutoRemove||!empty($h->VolumesFrom)||!empty($h->Links)||!empty($h->PublishAllPorts)||!empty($cfg->MacAddress)||!empty($h->ContainerIDFile))throw new RuntimeException('This configuration needs a manual review.');
  if((string)$xml->Repository!==$cfg->Image||trim((string)$xml->MyIP)!==''||trim((string)$xml->MyMAC)!==''||trim((string)$xml->ExtraNetworks)!==''||preg_match('/(?:^|\s)(?:--(?:net(?:work)?|ip6?|mac-address|publish(?:-all)?)\b|-p|-P)/',(string)$xml->ExtraParams))throw new RuntimeException('Image, fixed address or additional network settings need manual review.');
  // Docker can populate an empty volume during create, before any staged
  // checks run. Convert simple named -v specs and clone --mount options;
  // never pass through an unaccounted-for volume or mutate the original.
  $volumes=[];$binds=$h->Binds??[];$mounts=$h->Mounts??[];$checked=[];
  foreach($c->Mounts as $m){
    if(in_array($m->Type,['bind','tmpfs'],true))continue;
    if($m->Type!=='volume'||($m->Driver??'')!=='local'||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]+$/D',$m->Name??'')||empty($m->Destination)||!isset($m->RW))throw new RuntimeException('This volume needs manual review.');
    $explicit=false;
    foreach($binds as $key=>$bind){
      $parts=explode(':',$bind);
      if(($parts[1]??'')===$m->Destination){
        $flags=explode(',',$parts[2]??'rw');
        if($explicit||$parts[0]!==$m->Name||count($parts)>3||array_diff($flags,['rw','ro','nocopy'])||
           (in_array('rw',$flags,true)&&in_array('ro',$flags,true))||$m->RW!==!in_array('ro',$flags,true))throw new RuntimeException('Review named volume options manually.');
        unset($binds[$key]);$explicit=true;
      }
      if($parts[0]===$m->Destination)throw new RuntimeException('Review the anonymous volume manually.');
    }
    $structured=false;
    foreach($mounts as $key=>$mount)if(($mount->Target??'')===$m->Destination){
      if($explicit||($mount->Type??'')!=='volume'||($mount->Source??'')!==$m->Name||($mount->ReadOnly??false)!==!$m->RW)throw new RuntimeException('Volume source or access differs.');
      $copy=clone $mount;$copy->VolumeOptions=clone ($mount->VolumeOptions??new stdClass());
      $copy->VolumeOptions->NoCopy=true;$mounts[$key]=$copy;$checked[$key]=true;$explicit=$structured=true;
    }
    if(!$structured)$volumes[]=(object)['Type'=>'volume','Source'=>$m->Name,'Target'=>$m->Destination,'ReadOnly'=>!$m->RW,'VolumeOptions'=>(object)['NoCopy'=>true]];
  }
  foreach($binds as $bind)if(!str_starts_with($bind,'/')||!str_contains($bind,':/'))throw new RuntimeException('Review unmatched volume manually.');
  foreach($mounts as $key=>$mount)if(($mount->Type??'')==='volume'&&!isset($checked[$key]))throw new RuntimeException('Review unmatched volume manually.');
  if(!empty((array)($cfg->Volumes??[]))){$mounted=array_column($c->Mounts,'Destination');foreach(array_keys((array)$cfg->Volumes) as $path)if(!in_array($path,$mounted,true))throw new RuntimeException('Unmapped image volume needs manual review.');}
  $ports=gp_repair_ports($xml);
  $existing=(array)($h->PortBindings??[]);
  if($existing&&(!$stale||$existing!=$ports))throw new RuntimeException('Existing published ports differ from the saved template. Review manually.');
  $body=clone $cfg;$body->HostConfig=clone $h;
  if($volumes||$mounts)$body->HostConfig->Mounts=array_merge($mounts,$volumes);
  if($binds!==($h->Binds??[]))$body->HostConfig->Binds=$binds?array_values($binds):null;
  if(str_starts_with($c->Id,$body->Hostname)&&strlen($body->Hostname)===12)$body->Hostname='';
  $body->HostConfig->NetworkMode=$net;$body->HostConfig->PortBindings=(object)$ports;
  $body->ExposedPorts=clone ($cfg->ExposedPorts??new stdClass());
  foreach($ports as $port=>$_)$body->ExposedPorts->{$port}=new stdClass();
  $body->NetworkingConfig=(object)['EndpointsConfig'=>(object)[$net=>(object)['NetworkID'=>$network['id']]]];
  return ['body'=>$body,'network'=>$net,'ports'=>$ports];
}
function gp_repair_template(string $name): array {
  $dir='/boot/config/plugins/dockerMan/templates-user';$found=[];
  foreach(glob($dir.'/*.xml')?:[] as $file){
    if(is_link($file)||filesize($file)>2097152)continue;
    $raw=@file_get_contents($file);if(!$raw||stripos($raw,'<!DOCTYPE')!==false)continue;
    $xml=@simplexml_load_string($raw,'SimpleXMLElement',LIBXML_NONET);
    if($xml!==false&&(string)$xml->Name===$name)$found[]=[$xml,hash('sha256',$raw)];
  }
  if(count($found)!==1)throw new RuntimeException('A single matching saved template is required.');
  return $found[0];
}
function gp_repair_plan(string $name,bool $preview=false): array {
  if($notice=gp_bridge_review())throw new RuntimeException($notice);
  if(!cts_valid_container_name($name))throw new RuntimeException('Invalid container name.');
  [$xml,$hash]=gp_repair_template($name);[$networks,$containers]=gp_bridge_inventory();$net=gp_reapply_network($xml);
  if(!isset($containers[$name]))throw new RuntimeException('Container not installed.');
  if($conflict=gp_bridge_conflict($net,$networks[$net]??null))throw new RuntimeException($conflict);
  $missing=!isset($networks[$net]);
  if($missing){
    if(!$preview||(!gp_wg_name($net)&&gp_bridge_reason($net)!==''))throw new RuntimeException('Restore the network first.');
    $networks[$net]=['driver'=>'bridge','id'=>str_repeat('0',64)];
  }
  $c=gp_repair_api('container',$name);
  foreach($containers as $other)if(in_array($other['mode'],['container:'.$c->Id,'container:'.$name],true))throw new RuntimeException('Another container depends on this network namespace.');
  if(gp_wg_name($net)){
    $routeId=gp_wg_helper($net,$missing?'preview':'check');
    if(!$missing&&$routeId!==$networks[$net]['id'])throw new RuntimeException('WireGuard route checked against another network.');
    [$verified]=gp_bridge_inventory();
    if($missing?isset($verified[$net]):($verified[$net]['id']??'')!==$networks[$net]['id'])throw new RuntimeException('WireGuard network changed. Recheck networks.');
    $networks[$net]['wgVerified']=true;
  }
  $plan=gp_reapply_prepare($c,$xml,$networks[$net],$name);
  $download=gp_repair_image_state($c,'gp_repair_api');
  $rollback=$name.'-gp-rollback-'.substr($c->Id,0,10);$stage=$name.'-gp-stage-'.substr($c->Id,0,10);
  if(isset($containers[$rollback]))throw new RuntimeException('A previous recovery container needs review.');
  $plan+=['original'=>$c,'stage'=>$stage,'templateHash'=>$hash];
  if(isset($containers[$stage])){
    if($download)throw new RuntimeException('Review the existing staged container first.');
    $candidate=gp_repair_api('container',$stage);
    $plan['resumeId']=$candidate->Id;
    gp_repair_stage_check($candidate,$plan);
  }
  $portList=[];foreach($plan['ports'] as $target=>$bindings)foreach($bindings as $bind)$portList[]=$bind->HostPort.' → '.$target;
  $fingerprint=hash('sha256',json_encode([$hash,$c->Id,$c->Image,$c->State->FinishedAt,$c->HostConfig,$c->Config,$c->NetworkSettings->Networks],JSON_THROW_ON_ERROR));
  $token=hash('sha256','retire-v3:'.($download?'download':'local').':'.$fingerprint.':'.$networks[$net]['id'].':'.($plan['resumeId']??'new'));
  return $plan+['public'=>['name'=>$name,'network'=>$net,'networkId'=>$networks[$net]['id'],'stageId'=>$plan['resumeId']??null,'stale'=>$c->HostConfig->NetworkMode===$net,'ports'=>$portList,'download'=>$download,'imageId'=>$c->Image,'repository'=>$c->Config->Image,'image'=>substr($c->Image,7,12),'rollback'=>$rollback,'token'=>$token,'fingerprint'=>$fingerprint,'missing'=>$missing,'resume'=>isset($plan['resumeId'])]];
}
// Docker omits false ReadOnly values on inspect. Do not change the request
// object or normalise other flags (particularly NoCopy and read-only mounts).
function gp_repair_mount_specs(array $mounts): array {
  return array_map(static function($spec){
    $copy=clone $spec;
    if(!property_exists($copy,'ReadOnly'))$copy->ReadOnly=false;
    if(!is_bool($copy->ReadOnly))throw new RuntimeException('Unexpected mount access mode.');
    return $copy;
  },$mounts);
}
function gp_repair_stage_check(object $candidate,array $plan): void {
  if(!preg_match('/^[0-9a-f]{64}$/D',$candidate->Id)||$candidate->Id===$plan['original']->Id||
     $candidate->Id!==$plan['resumeId']||$candidate->Name!=='/'.$plan['stage'])throw new RuntimeException('Staged container identity changed.');
  gp_repair_check($candidate,$plan);
}
// Compare JSON values without PHP type coercion. Only object key order is immaterial.
function gp_repair_canonical($value){
  if(is_object($value)){
    $fields=(array)$value;ksort($fields,SORT_STRING);
    return (object)array_map('gp_repair_canonical',$fields);
  }
  return is_array($value)?array_map('gp_repair_canonical',$value):$value;
}
function gp_repair_same($a,$b): bool {
  return json_encode(gp_repair_canonical($a),JSON_THROW_ON_ERROR)===json_encode(gp_repair_canonical($b),JSON_THROW_ON_ERROR);
}
function gp_repair_full_config(object $candidate,array $plan): void {
  $expected=clone $plan['body'];$host=clone $expected->HostConfig;
  unset($expected->HostConfig,$expected->NetworkingConfig);
  if(($expected->Hostname??null)==='')$expected->Hostname=substr($candidate->Id,0,12);
  $actual=clone $candidate->Config;
  foreach([$actual,$expected] as $cfg)if(!empty($cfg->WorkingDir))$cfg->WorkingDir=rtrim($cfg->WorkingDir,'/')?:'/';
  $actualHost=clone $candidate->HostConfig;
  // Docker reports an explicit false after create for an unset flag.
  // Keep missing properties, true and non-boolean values distinct.
  if(property_exists($host,'OomKillDisable')&&$host->OomKillDisable===null&&($actualHost->OomKillDisable??null)===false)$host->OomKillDisable=false;
  unset($host->Mounts,$actualHost->Mounts); // checked separately with default normalisation
  $networks=(array)$candidate->NetworkSettings->Networks;
  foreach(['ExposedPorts','Volumes'] as $key)if(empty((array)($expected->$key??[]))&&empty((array)($actual->$key??[])))unset($expected->$key,$actual->$key);
  foreach([[$expected,$actual],[$host,$actualHost]] as [$want,$got]){
    if(gp_repair_same($want,$got))continue;
    foreach(array_keys((array)$want+(array)$got) as $key){
      if(property_exists($want,$key)&&property_exists($got,$key)&&gp_repair_same($want->$key,$got->$key))continue;
      $field=in_array($key,['OomKillDisable','RestartPolicy','PortBindings','Binds','NetworkMode','Hostname','Volumes','WorkingDir','Labels','ExposedPorts','Memory','Env','Cmd','Entrypoint','SecurityOpt'],true)?' ('.$key.')':'';
      throw new RuntimeException('Docker returned different container settings'.$field.'. Check the original in Docker before trying again.');
    }
  }
  if(array_keys($networks)!==[$plan['network']])throw new RuntimeException('Docker attached a different network. Check the original in Docker.');
}
function gp_repair_check(object $candidate,array $plan): void {
  $body=$plan['body'];$original=$plan['original'];$net=$plan['network'];
  if($candidate->Image!==$original->Image||$candidate->State->Running||$candidate->State->Status!=='created'||$candidate->HostConfig->NetworkMode!==$net||!isset($candidate->NetworkSettings->Networks->{$net}))throw new RuntimeException('Image, state or bridge verification failed.');
  $endpoint=$candidate->NetworkSettings->Networks->{$net};
  if(!empty($endpoint->EndpointID)||!empty((array)($endpoint->IPAMConfig??[]))||!empty($endpoint->Links)||!empty((array)($endpoint->DriverOpts??[]))||!empty($endpoint->GwPriority))throw new RuntimeException('Unexpected network endpoint settings.');
  $expectedId=$body->NetworkingConfig->EndpointsConfig->{$net}->NetworkID;
  if(($candidate->NetworkSettings->Networks->{$net}->NetworkID??'')!==$expectedId)throw new RuntimeException('Replacement did not reference the verified bridge ID.');
  // Docker may canonicalise a trailing slash on a working directory.
  $working=static fn($dir)=>$dir===''?'':(rtrim($dir,'/')?:'/');
  if($working($candidate->Config->WorkingDir??'')!==$working($body->WorkingDir??''))throw new RuntimeException('Working directory verification failed.');
  foreach(['Image','Env','Cmd','Entrypoint','Labels','Healthcheck','User','StopSignal','StopTimeout','Volumes'] as $field)if(($candidate->Config->$field??null)!=($body->$field??null))throw new RuntimeException('Configuration verification failed: '.$field.'.');
  if(!gp_repair_same(gp_repair_mount_specs($candidate->HostConfig->Mounts??[]),gp_repair_mount_specs($body->HostConfig->Mounts??[])))throw new RuntimeException('Host setting verification failed: Mounts.');
  foreach(['Binds','Devices','RestartPolicy','PortBindings','Privileged','CapAdd','CapDrop','ShmSize','Runtime','SecurityOpt','DeviceRequests','Memory','CpusetCpus','LogConfig'] as $field)if(($candidate->HostConfig->$field??null)!=($body->HostConfig->$field??null))throw new RuntimeException('Host setting verification failed: '.$field.'.');
  $mounts=static function($container){$m=[];foreach($container->Mounts as $v)$m[$v->Destination]=[$v->Type,$v->Source,$v->RW,$v->Name??null];ksort($m);return $m;};
  if($mounts($candidate)!==$mounts($original))throw new RuntimeException('Mount verification failed.');
  gp_repair_full_config($candidate,$plan);
}
function gp_repair_original(object $current,object $old,string $name): void {
  // Docker can refresh generated DNS names on rename; configured aliases still count.
  $snapshot=static function($c){
    $networks=[];foreach($c->NetworkSettings->Networks as $key=>$endpoint){
      $copy=clone $endpoint;unset($copy->DNSNames);$networks[$key]=$copy;
    }
    return [$c->Config,$c->HostConfig,$c->Mounts,$networks,$c->State->StartedAt??null,$c->State->FinishedAt];
  };
  if($current->Id!==$old->Id||$current->Name!=='/'.$name||$current->Image!==$old->Image||
     $current->State->Running||$current->State->Paused||$current->State->Status!==$old->State->Status||
     !gp_repair_same($snapshot($current),$snapshot($old)))throw new RuntimeException('Original container changed. Review again.');
}
function gp_repair_context(array $plan): void {
  $net=$plan['network'];$name=$plan['public']['name'];$id=$plan['original']->Id;
  if(!gp_master_enabled()||empty(cts_load()['networkTools']['detect']))throw new RuntimeException('Network recovery is off.');
  if(gp_repair_api('image',$plan['original']->Config->Image)->Id!==$plan['original']->Image)throw new RuntimeException('The image changed. Check it in Docker.');
  if(gp_repair_template($name)[1]!==$plan['templateHash'])throw new RuntimeException('Template changed.');
  if(gp_wg_name($net)&&gp_wg_helper($net,'check')!==$plan['body']->NetworkingConfig->EndpointsConfig->{$net}->NetworkID)throw new RuntimeException('WireGuard network changed.');
  [$nets,$containers]=gp_bridge_inventory();
  if(($nets[$net]['id']??'')!==$plan['body']->NetworkingConfig->EndpointsConfig->{$net}->NetworkID||
     $nets[$net]['driver']!=='bridge'||$nets[$net]['compose'])throw new RuntimeException('Network changed.');
  if($conflict=gp_bridge_conflict($net,$nets[$net]))throw new RuntimeException($conflict);
  foreach($containers as $other){
    $mode=$other['mode'];if(!str_starts_with($mode,'container:'))continue;
    $target=substr($mode,10);
    if(in_array($target,[$name,$plan['public']['rollback']],true)||(strlen($target)>=12&&str_starts_with($id,$target)))throw new RuntimeException('Network namespace is in use.');
  }
}
function gp_repair_journal(array $plan,string $candidateId): string {
  $p=$plan['public'];$file=gp_bridge_journal_path();
  $data=json_encode(['name'=>$p['name'],'stage'=>$plan['stage'],'rollback'=>$p['rollback'],
    'originalId'=>$plan['original']->Id,'candidateId'=>$candidateId,'network'=>$plan['network'],
    'networkId'=>$plan['body']->NetworkingConfig->EndpointsConfig->{$plan['network']}->NetworkID,'time'=>time()],JSON_THROW_ON_ERROR);
  // Exclusive creation: even a torn write blocks another swap. Flush both
  // the file and its directory entry before issuing either Docker rename.
  $fh=@fopen($file,'xb');$dir=@fopen(dirname($file),'r');
  try{
    if(!$fh||!$dir||@fwrite($fh,$data)!==strlen($data)||!@fsync($fh)||!@fsync($dir)||@file_get_contents($file)!==$data)
      throw new RuntimeException('Could not persist the operation record. Review '.$file.'.');
    return $data;
  }finally{if($fh)fclose($fh);if($dir)fclose($dir);}
}
// Only a successful create receipt from this request establishes ownership.
// Never remove an older stage on a failed resume or touch attached volumes.
function gp_repair_discard_new(array $plan,string $id,callable $api): bool {
  if(isset($plan['resumeId'])||!preg_match('/^[a-f0-9]{64}$/D',$id)||$id===$plan['original']->Id||gp_bridge_review())return false;
  try{
    gp_repair_original($api('container',$plan['public']['name']),$plan['original'],$plan['public']['name']);
    $c=$api('container',$id);
    if($c->Id!==$id||$c->Name!=='/'.$plan['stage']||$c->Image!==$plan['original']->Image||
      $c->State->Status!=='created'||$c->State->Running!==false||$c->State->Paused!==false||
      !str_starts_with($c->State->StartedAt??'','0001-01-01T00:00:00'))return false;
    $api('retire',$id);return true;
  }catch(Throwable $e){return false;}
}
function gp_repair_execute(array $plan,string $token,callable $api,?callable $context=null): array {
  $context ??= 'gp_repair_context';
  $p=$plan['public'];if(!empty($p['download']))throw new RuntimeException('Download approval required.');
  if(!empty($p['missing']))throw new RuntimeException('Restore the network first.');
  if(!hash_equals($p['token'],$token))throw new RuntimeException('Configuration changed. Review the repair again.');
  if($notice=gp_bridge_review())throw new RuntimeException($notice);
  $old=$plan['original'];$stage=$plan['stage'];$rollback=$p['rollback'];$name=$p['name'];
  try{
    $context($plan);
    gp_repair_original($api('container',$name),$old,$name);
    if(isset($plan['resumeId'])){
      $candidate=$api('container',$plan['resumeId']);
      gp_repair_stage_check($candidate,$plan);
    }else{
      $created=$api('create','',$stage,$plan['body']);
      if(empty($created->Id)||!empty($created->Warnings))throw new RuntimeException('Docker reported a creation warning.');
      $candidate=$api('container',$created->Id);
      gp_repair_stage_check($candidate,$plan+['resumeId'=>$created->Id]);
    }
    $context($plan);
    gp_repair_original($api('container',$name),$old,$name);
    $candidateId=$candidate->Id;
    $journal=gp_repair_journal($plan,$candidateId);
  }catch(Throwable $e){
    $why=$e instanceof RuntimeException?$e->getMessage():'Docker couldn’t verify the replacement.';
    if(isset($created->Id)&&gp_repair_discard_new($plan,$created->Id,$api))throw new RuntimeException($why.' The original is unchanged. The temporary container has been removed.');
    throw new RuntimeException($why.' The original hasn’t been replaced. Check for '.$stage.' in Docker before retrying.');
  }
  $renamed=$swapped=$reverted=false;
  try{
    $api('rename',$old->Id,$rollback);$renamed=true;
    $api('rename',$candidateId,$name);$swapped=true;
    $final=$api('container',$name);$backup=$api('container',$rollback);
    if($final->Id!==$candidateId||$final->Name!=='/'.$name||$backup->Id!==$old->Id||$backup->Name!=='/'.$rollback||$backup->State->Running||$backup->State->Status!==$old->State->Status||$backup->State->FinishedAt!==$old->State->FinishedAt)throw new RuntimeException('Name verification failed.');
    gp_repair_check($final,$plan);
    $context($plan);
    gp_repair_original($api('container',$old->Id),$old,$rollback);
    $verified=$api('container',$candidateId);
    if($verified->Name!=='/'.$name||$verified->Id!==$candidateId)throw new RuntimeException('Replacement changed.');
    gp_repair_check($verified,$plan);
  }catch(Throwable $e){
    try{
      $original=$api('container',$old->Id);$replacement=$api('container',$candidateId);
      if($original->Id!==$old->Id||$replacement->Id!==$candidateId||!in_array($replacement->Name,['/'.$name,'/'.$stage],true))throw new RuntimeException('Container identity changed.');
      if($original->Name==='/'.$rollback&&!$original->State->Running&&!$replacement->State->Running){
        $expectedName=$replacement->Name==='/'.($swapped?$name:$stage);
        if($replacement->Name==='/'.$name)$api('rename',$candidateId,$stage);
        $api('rename',$old->Id,$name);
        $reverted=$expectedName;
      }
      // A failed read can be retried after a confirmed swap and rollback.
      // A lost rename response always requires review, even if names look right.
      if($renamed&&$reverted&&($swapped?$e instanceof GpInspectUnavailable:$e instanceof GpRenameRejected)){
        $context($plan);
        gp_repair_original($api('container',$name),$old,$name);
        $restored=$api('container',$stage);
        gp_repair_stage_check($restored,$plan+['resumeId'=>$candidateId]);
        $path=gp_bridge_journal_path();
        if($restored->State->Running===false&&$restored->State->Paused===false&&!is_link($path)&&@file_get_contents($path)===$journal&&@unlink($path))$retry=true;
      }
    }catch(Throwable $ignored){}
    if(!empty($retry))throw new RuntimeException('The original container is back in place. Select Check again to resume recovery.');
    throw new RuntimeException('Name swap could not be verified. Check '.$name.', '.$rollback.' and '.$stage.'. Neither container was deleted.');
  }
  // Never roll back a swap on an ambiguous DELETE response. Docker refuses
  // a running container and keeps all volumes. No cleanup by name pattern.
  try{
    $api('retire',$old->Id);
  }catch(Throwable $e){
    throw new RuntimeException('Replacement verified. Could not confirm removal of '.$rollback.'. Keep it stopped and review Docker.');
  }
  if(!@unlink(gp_bridge_journal_path()))throw new RuntimeException('Replacement complete but the operation record needs manual review.');
  return ['name'=>$name,'network'=>$p['network'],'retired'=>true,'imageId'=>$final->Image];
}
