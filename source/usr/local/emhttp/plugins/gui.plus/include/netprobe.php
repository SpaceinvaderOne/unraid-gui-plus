<?php
/* GUI Plus connection checks. Only a confirmed request reaches the external service. */
require_once __DIR__.'/bridges.php';
require_once __DIR__.'/inventory.php';
const GP_NET_CA='/etc/ssl/certs/ca-certificates.crt';
const GP_NET_WORKER=__DIR__.'/../scripts/netcheck-worker';
const GP_NET_DOCKER=['/usr/bin/docker','--host','unix:///var/run/docker.sock'];
function gp_net_id($id): bool {return is_string($id)&&preg_match('/^[a-f0-9]{64}$/D',$id);}
function gp_net_start(array $cmd,int $seconds=5): array {
  $proc=@proc_open(['/usr/bin/timeout','-k','2',(string)$seconds,...$cmd],[['pipe','r'],['pipe','w'],['file','/dev/null','w']],$pipes,'/',
    ['PATH'=>'/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin','LC_ALL'=>'C','HOME'=>'/nonexistent']);
  if(!$proc)throw new RuntimeException();return [$proc,$pipes];
}
function gp_net_finish(array $job,string $input='',bool $allowOffline=false): string {
  [$proc,$pipes]=$job;
  if($input!=='')@fwrite($pipes[0],$input);fclose($pipes[0]);
  $data=stream_get_contents($pipes[1],65537);fclose($pipes[1]);$code=proc_close($proc);
  if($data===false||strlen($data)>65536||($code!==0&&!($allowOffline&&$code===1&&$data!=='')))throw new RuntimeException();
  return trim($data);
}
function gp_net_command(array $cmd,int $seconds=5): string {return gp_net_finish(gp_net_start($cmd,$seconds));}
function gp_net_docker(array $args): string {return gp_net_command([...GP_NET_DOCKER,...$args],7);}
function gp_net_tunnel(string $name): array {
  $t=['state'=>gp_wg_name($name)?gp_wg_status($name,true):'unknown','handshake'=>null,'rx'=>null,'tx'=>null];
  if(!in_array($t['state'],['routing','ready'],true))return $t;
  try{
    foreach(['latest-handshakes','transfer'] as $field){
      $lines=gp_net_command(['/usr/bin/wg','show',$name,$field]);
      foreach(explode("\n",$lines) as $line){
        $values=explode("\t",$line);if(!ctype_digit($values[1]??''))continue;
        if($field==='latest-handshakes'){
          if((int)$values[1]>0)$t['handshake']=min($t['handshake']??PHP_INT_MAX,max(0,time()-(int)$values[1]));
        }elseif(ctype_digit($values[2]??'')){$t['rx']+=(int)$values[1];$t['tx']+=(int)$values[2];}
      }
    }
  }catch(Throwable $e){/* Optional statistics. */}
  return $t;
}
function gp_net_select(string $type,string $name,array $networks,array $containers,callable $tunnel): array {
  if(!in_array($type,['docker','networks'],true)||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,254}$/D',$name))throw new InvalidArgumentException();
  $container=$type==='docker';$view=['available'=>false,'mode'=>$container?'container':'network','network'=>'','reason'=>''];
  $stop=static function(string $why)use(&$view){$view['reason']=$why;return [$view,null];};
  $key=$name;$id='';$source='';
  if($container){
    $row=$containers[$name]??null;
    if(!$row||($row['State']??'')!=='running'||!gp_net_id($row['Id']??null))return $stop('Choose a running container.');
    $mode=$row['HostConfig']['NetworkMode']??'';$links=$row['NetworkSettings']['Networks']??[];
    if(str_starts_with($mode,'container:'))return $stop('Choose the container providing this network connection.');
    if(count($links)!==1)return $stop('Select a single Docker network to test this connection.');
    $key=(string)array_key_first($links);$id=$row['Id'];$source=$links[$key]['IPAddress']??'';
  }
  $matches=array_filter($networks,static fn($r)=>($r['Name']??null)===$key);
  if(count($matches)!==1)return $stop('Refresh Explore to check the network list.');
  $net=reset($matches);$nid=$net['Id']??'';$view['network']=$key;
  if(!gp_net_id($nid)||($container&&($links[$key]['NetworkID']??'')!==$nid))return $stop('The network has changed. Refresh Explore.');
  $driver=$net['Driver']??'';$view['driver']=$driver;
  foreach(['Subnet'=>'subnet','Gateway'=>'gateway'] as $field=>$label){
    $values=array_filter(array_column($net['IPAM']['Config']??[],$field),static fn($v)=>is_string($v)&&preg_match('~^[0-9a-fA-F:./]+$~D',$v));
    if($values)$view[$label]=implode(', ',$values);
  }
  $mtu=$net['Options']['com.docker.network.driver.mtu']??'';if(ctype_digit((string)$mtu))$view['mtu']=(int)$mtu;
  if(!empty($net['Internal']))return $stop('This network is internal to Docker.');
  if($driver==='host')return $stop('Host networking already uses the server’s connection.');
  if(!in_array($driver,['bridge','macvlan','ipvlan'],true)||($net['Scope']??'')!=='local')return $stop('Choose a local bridge, macvlan or ipvlan network.');
  if(!$container&&$driver!=='bridge')return $stop('Select a running container on this network to check its public IP without allocating another LAN address.');
  $wg=preg_match('/^wg(?:$|\d)/i',$key)===1;
  if($wg){
    if(!gp_wg_name($key)||$driver!=='bridge'||!empty($net['EnableIPv6']))return $stop('Check the tunnel and network configuration in VPN Manager.');
    $view['tunnel']=$tunnel($key);if($view['tunnel']['state']!=='ready')return [$view,null];
  }
  $endpoint=$container?($links[$key]['EndpointID']??''):'';
  if($container&&!gp_net_id($endpoint))return $stop('The network has changed. Refresh Explore.');
  $target=compact('id','nid','key','wg','source','type','name','endpoint');
  $view['revision']=hash('sha256',serialize($target));$view['available']=true;return [$view,$target];
}
function gp_net_guard(array $selection,callable $inventory,callable $conflict): array {
  [$view,$target]=$selection;
  if(($view['driver']??'')!=='bridge'||empty($view['network'])||in_array($view['tunnel']['state']??'',['inactive','missing'],true))return $selection;
  $name=$view['network'];[$nets]=$inventory();$network=$nets[$name]??null;
  if(!$network||$network['driver']!=='bridge'||($target&&$network['id']!==$target['nid'])){
    $reason='The network has changed. Refresh Explore.';
  }else $reason=$conflict($name,$network);
  if($reason==='')return $selection;
  $view['reason']=$reason;$view['available']=false;unset($view['revision']);
  if(isset($view['tunnel'])&&$view['tunnel']['state']==='ready')$view['tunnel']['state']='routing';
  return [$view,null];
}
function gp_net_info(string $type,string $name): array {
  require_once __DIR__.'/bridgeguard.php';
  $selection=gp_net_select($type,$name,cts_explore_engine('networks'),$type==='docker'?gp_container_summaries():[],'gp_net_tunnel');
  return gp_net_guard($selection,'gp_bridge_inventory','gp_bridge_conflict');
}
// Read the attachment from the same inspect response as the process identity.
function gp_net_attachment(array $row,array $target): void {
  $links=$row['links']??[];$key=$target['key'];
  if(($row['id']??null)!==$target['id']||($row['name']??null)!=='/'.$target['name']||
    ($row['status']??null)!=='running'||!is_array($links)||count($links)!==1||
    ($links[$key]['NetworkID']??null)!==$target['nid']||($links[$key]['IPAddress']??'')!==$target['source']||
    !gp_net_id($target['endpoint']??null)||($links[$key]['EndpointID']??null)!==$target['endpoint'])throw new RuntimeException();
}
function gp_net_namespace(array $target): array {
  $id=$target['id'];
  if(!gp_net_id($id))throw new RuntimeException();
  require_once __DIR__.'/bridge_repair.php';
  $app=gp_repair_api('container',$id);
  $links=[];
  foreach($app->NetworkSettings->Networks??[] as $name=>$entry)$links[$name]=(array)$entry;
  $row=['id'=>$app->Id??null,'name'=>$app->Name??null,'status'=>$app->State->Status??null,
        'pid'=>$app->State->Pid??null,'started'=>$app->State->StartedAt??null,'links'=>$links];
  gp_net_attachment($row,$target);
  if(!is_int($row['pid']??null)||$row['pid']<2||empty($row['started']))throw new RuntimeException();
  $path='/proc/'.$row['pid'].'/ns/net';$ns=@readlink($path);
  if(!$ns||!preg_match('/^net:\[[0-9]+\]$/D',$ns)||$ns===readlink('/proc/self/ns/net'))throw new RuntimeException();
  return [$path,$ns,$row['started']];
}
function gp_net_service(array $request): string {
  $service=array_key_exists('service',$request)?$request['service']:'ipinfo';
  $confirm=match($service){'ipinfo'=>'compare-public-addresses','ipify'=>'compare-public-addresses-ipify',default=>throw new InvalidArgumentException()};
  if(($request['confirm']??'')!==$confirm)throw new InvalidArgumentException();
  return $service;
}
function gp_net_destinations(bool $wg,string $service='ipinfo',?callable $resolve=null): array {
  $resolve??='gp_net_command';
  $host=match($service){'ipinfo'=>'ipinfo.io','ipify'=>'api.ipify.org',default=>throw new InvalidArgumentException()};
  // Resolve only on the host. The probe pins these addresses with HTTPS SNI.
  $addresses=['v4'=>'','v6'=>'','service'=>$service];
  foreach(['v4'=>'ahostsv4','v6'=>'ahostsv6'] as $family=>$lookup){
    if(($wg||$service==='ipify')&&$family==='v6')continue;
    try{$text=$resolve(['/usr/bin/getent',$lookup,$host],4);}catch(Throwable $e){continue;}
    foreach(explode("\n",$text) as $line){$ip=strtok($line," \t");
      if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE|($family==='v4'?FILTER_FLAG_IPV4:FILTER_FLAG_IPV6))){$addresses[$family]=$ip;break;}
    }
  }
  return $addresses;
}
function gp_net_route(array $target,string $source,string $destination): void {
  if(!$target['wg'])return;
  $name=$target['key'];$table=200+(int)substr($name,2);
  if(!filter_var($source,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)||!str_starts_with($source,'172.31.'.$table.'.')||!$destination||gp_wg_helper($name,'check')!==$target['nid'])throw new RuntimeException();
  $bridge='br-'.substr($target['nid'],0,12);
  if(!gp_bridge_reply_ok($bridge,$name,$source,$destination))throw new RuntimeException();
  $rows=json_decode(gp_net_command(['/sbin/ip','-j','-4','route','get',$destination,'from',$source,'iif',$bridge]),true);
  if(!is_array($rows)||count($rows)!==1)throw new RuntimeException();$r=$rows[0];
  if(($r['dev']??'')!==$name||($r['iif']??'')!==$bridge||($r['dst']??'')!==$destination||($r['from']??'')!==$source||
    (int)($r['table']??0)!==$table||!empty($r['flags'])||!empty($r['multipath'])||($r['type']??'unicast')!=='unicast')throw new RuntimeException();
}
function gp_net_args(array $dest,bool $isolated=false): array {
  return ['-service',$dest['service']??'ipinfo','-v4',$dest['v4'],'-v6',$dest['v6'],'-ca',$isolated?'/gp-ca.pem':GP_NET_CA];
}
function gp_net_result(string $raw): array {
  $row=json_decode($raw,true,4,JSON_THROW_ON_ERROR);$out=[];
  foreach(['v4'=>FILTER_FLAG_IPV4,'v6'=>FILTER_FLAG_IPV6] as $k=>$flag){
    $ip=$row[$k]??null;if($ip!==null&&(!is_string($ip)||!filter_var($ip,FILTER_VALIDATE_IP,$flag|FILTER_FLAG_GLOBAL_RANGE)))throw new RuntimeException();$out[$k]=$ip;
  }
  foreach(['v4Error','v6Error'] as $key){
    if(isset($row[$key])&&in_array($row[$key],['tcp','tcpTimeout','unreachable','refused','tls','response','responseTimeout','http','forbidden','limited','invalid'],true))$out[$key]=$row[$key];
  }
  foreach(['country','provider'] as $k)$out[$k]=is_string($row[$k]??null)&&strlen($row[$k])<=256?$row[$k]:'';
  $out['ms']=is_int($row['ms']??null)?$row['ms']:null;return $out;
}
class GPNetWorkerFailure extends RuntimeException {}
function gp_net_worker_result(array $proc,string $signal=''): array {
  try{return gp_net_result(gp_net_finish($proc,$signal,true));}
  catch(Throwable $e){throw new GPNetWorkerFailure();}
}
function gp_net_signal(array $target,string $source): string {
  if(!$target['wg'])return "GO\n";
  if(!gp_wg_name($target['key'])||!filter_var($source,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)||
    !str_starts_with($source,'172.31.'.(200+(int)substr($target['key'],2)).'.')||
    (int)substr(strrchr($source,'.'),1)<2||(int)substr(strrchr($source,'.'),1)>254)throw new RuntimeException();
  return "GO $source\n";
}
function gp_net_lookup(array $dest,?array $ns=null,?array $target=null): array {
  $cmd=['/usr/bin/setpriv','--reuid=65534','--regid=65534','--clear-groups','--no-new-privs','--bounding-set=-all',GP_NET_WORKER,...gp_net_args($dest)];
  if(!$ns&&!$target)return gp_net_worker_result(gp_net_start($cmd,12));
  if(!$ns||!$target)throw new RuntimeException();
  $cmd=['/usr/bin/nsenter','--net='.$ns[0],'--',...$cmd,'-expect-net',$ns[1],'-await'];
  if($target['wg'])$cmd[]='-vpn';
  $proc=gp_net_start($cmd,22);
  try{
    if(!gp_master_enabled()||gp_net_namespace($target)!==$ns)throw new RuntimeException();
    $signal=gp_net_signal($target,$target['source']);
  }catch(Throwable $e){
    foreach($proc[1] as $pipe)fclose($pipe);proc_close($proc[0]);throw $e;
  }
  return gp_net_worker_result($proc,$signal);
}
// Nonce ownership survives request timeouts. A later explicit test reconciles
// interrupted helpers before creating anything new. Never remove a named app.
class GPNetCleanup extends RuntimeException {}
function gp_net_owned(string $kind,string $nonce,?callable $docker=null): array {
  $docker??='gp_net_docker';
  if(!preg_match('/^[0-9a-f]{32}$/D',$nonce)||!in_array($kind,['container','image'],true))throw new GPNetCleanup();
  $label='net.guiplus.probe='.$nonce;
  $text=$docker([$kind,'ls','-a','--no-trunc','-q','--filter','label='.$label]);
  $ids=$text===''?[]:array_values(array_unique(explode("\n",$text)));
  if(count($ids)>1)throw new GPNetCleanup();
  foreach($ids as $id){
    if($kind==='container'?!gp_net_id($id):!preg_match('/^sha256:[a-f0-9]{64}$/D',$id))throw new GPNetCleanup();
    $format='{{index .Config.Labels "net.guiplus.probe"}} '.($kind==='container'?'{{.Name}}':'{{len .RepoTags}}');
    if($docker([$kind,'inspect','--format',$format,$id])!==$nonce.' '.($kind==='container'?'/gp-net-'.$nonce:'0'))throw new GPNetCleanup();
  }
  return $ids;
}
function gp_net_cleanup(string $journal,?callable $docker=null): void {
  $docker??='gp_net_docker';
  clearstatcache(true,$journal);
  if(is_link($journal))throw new GPNetCleanup();
  if(!file_exists($journal))return;
  try{
    if(!is_file($journal)||filesize($journal)!==32)throw new GPNetCleanup();
    $nonce=(string)file_get_contents($journal);
    if(!preg_match('/^[0-9a-f]{32}$/D',$nonce))throw new GPNetCleanup();
    foreach(['container','image'] as $kind){
      foreach(gp_net_owned($kind,$nonce,$docker) as $id){
        try{$docker([$kind,'rm',$kind==='container'?'--force':'--no-prune',$id]);}
        catch(Throwable $e){if(gp_net_owned($kind,$nonce,$docker))throw $e;}
      }
      if(gp_net_owned($kind,$nonce,$docker))throw new GPNetCleanup();
    }
    if(is_link($journal)||file_get_contents($journal)!==$nonce||!unlink($journal))throw new GPNetCleanup();
  }catch(Throwable $e){throw new GPNetCleanup();}
}
function gp_net_receipt(): string {return dirname(cts_paths()['config']).'/netprobe.pending';}
// Persist only a random ownership nonce. Do not start Docker work before
// both its contents and the directory entry have reached the boot device.
function gp_net_record(string $nonce): void {
  $path=gp_net_receipt();
  if(!preg_match('/^[0-9a-f]{32}$/D',$nonce)||is_link($path))throw new GPNetCleanup();
  $file=@fopen($path,'xb');$dir=@fopen(dirname($path),'r');
  try{
    if(!$file||!$dir||@fwrite($file,$nonce)!==32||!@fsync($file)||!@fsync($dir)||@file_get_contents($path)!==$nonce)throw new GPNetCleanup();
  }finally{if($file)fclose($file);if($dir)fclose($dir);}
}
// Both receipts must be resolved before creating another helper. A malformed
// receipt or unavailable daemon leaves the record in place for review.
function gp_net_reconcile(bool $locked=false,?callable $docker=null): bool {
  $docker??='gp_net_docker';
  clearstatcache();
  $receipts=[gp_net_receipt(),gp_control_dir().'/netprobe.pending'];
  if(!array_filter($receipts,static fn($p)=>file_exists($p)||is_link($p)))return true;
  if(!$locked){
    $lock=@fopen(cts_paths()['work'].'/bridge.lock','ce');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))return false;
  }
  try{
    foreach($receipts as $path)gp_net_cleanup($path,$docker);
    return true;
  }catch(Throwable $e){return false;}
  finally{if(isset($lock))fclose($lock);}
}
function gp_net_bridge(array $target,array $dest,bool $dry=false): array {
  $journal=gp_net_receipt();if(!gp_net_reconcile(true))throw new GPNetCleanup();
  $nonce=bin2hex(random_bytes(16));$label='net.guiplus.probe='.$nonce;
  gp_net_record($nonce);
  $proc=null;
  try{
    // Two zero blocks form an empty tar archive. No registry or application image.
    $image=gp_net_finish(gp_net_start([...GP_NET_DOCKER,'image','import','--change','LABEL '.$label,'-'],12),str_repeat("\0",1024));
    if(gp_net_owned('image',$nonce)!==[$image])throw new RuntimeException();
    $worker=realpath(GP_NET_WORKER);$ca=realpath(GP_NET_CA);
    if(!$worker||!$ca||!is_executable($worker)||!is_file($ca))throw new RuntimeException();
    $cid=gp_net_docker(['create','-i','--rm','--pull=never','--name','gp-net-'.$nonce,'--label',$label,
      '--network',$target['nid'],'--read-only','--cap-drop=ALL','--security-opt=no-new-privileges','--user=65534:65534',
      '--memory=64m','--pids-limit=32','--log-driver=none','--no-healthcheck',
      '--mount','type=bind,source='.$worker.',target=/probe,readonly',
      '--mount','type=bind,source='.$ca.',target=/gp-ca.pem,readonly',
      '--entrypoint=/probe',$image,'-await',...($target['wg']?['-vpn']:[]),...gp_net_args($dest,true)]);
    if(gp_net_owned('container',$nonce)!==[$cid])throw new RuntimeException();
    $proc=gp_net_start([...GP_NET_DOCKER,'start','-a','-i',$cid],25);
    $until=hrtime(true)+6000000000;
    do{
      $line=gp_net_docker(['inspect','--type','container','--format','{{.State.Running}} {{.Image}} {{range .NetworkSettings.Networks}}{{.NetworkID}}:{{.IPAddress}};{{end}}',$cid]);
      if(str_starts_with($line,'true '))break;
      if(!proc_get_status($proc[0])['running'])throw new RuntimeException();
      usleep(80000);
    }while(hrtime(true)<$until);
    $prefix='true '.$image.' '.$target['nid'].':';
    if(!str_starts_with($line,$prefix)||!str_ends_with($line,';'))throw new RuntimeException();
    $ip=substr($line,strlen($prefix),-1);
    if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))throw new RuntimeException();
    gp_net_route($target,$ip,$dest['v4']);
    if(!gp_master_enabled())throw new RuntimeException();
    $endpoint=gp_net_docker(['inspect','--type','container','--format','{{range .NetworkSettings.Networks}}{{.EndpointID}}{{end}}',$cid]);
    $attachedTarget=['name'=>'gp-net-'.$nonce,'id'=>$cid,'source'=>$ip,'endpoint'=>$endpoint]+$target;
    gp_net_namespace($attachedTarget);
    $signal=gp_net_signal($target,$ip);
    $attached=$proc;$proc=null;
    if($dry){
      // Refuse an invalid release signal without any external request.
      [$p,$pipes]=$attached;fwrite($pipes[0],"STOP\n");fclose($pipes[0]);$data=stream_get_contents($pipes[1]);fclose($pipes[1]);
      if(proc_close($p)!==2)throw new RuntimeException();
      $empty=gp_net_result($data);if($empty['v4']||$empty['v6']||$empty['ms']!==0)throw new RuntimeException();return ['dry'=>true];
    }
    $result=gp_net_worker_result($attached,$signal);
    gp_net_route($target,$ip,$dest['v4']);return $result;
  }finally{
    if($proc){foreach($proc[1] as $pipe)fclose($pipe);proc_terminate($proc[0]);proc_close($proc[0]);}
    gp_net_cleanup($journal);
  }
}
function gp_net_compare(array $request): array {
  $action=$request['action']??'';$type=$request['type']??'';$name=$request['name']??'';
  if(!is_string($name)||!is_string($type)||!in_array($action,['info','test'],true))throw new InvalidArgumentException();
  if(!gp_master_enabled())throw new RuntimeException();
  $test=$action==='test';
  if($test){
    $service=gp_net_service($request);
    if(!gp_net_id($request['revision']??''))throw new InvalidArgumentException();
    $lock=fopen(cts_paths()['work'].'/bridge.lock','ce');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException();
  }
  [$view,$target]=gp_net_info($type,$name);
  if(!$test||!$target)return $view;
  if(!hash_equals($view['revision'],$request['revision']))throw new RuntimeException();
  $dest=gp_net_destinations($target['wg'],$service);
  if(!$dest['v4']&&!$dest['v6']){
    $failure=['v4'=>null,'v6'=>null,'v4Error'=>'dns','v6Error'=>'dns'];
    return $view+['service'=>$service,'target'=>$failure,'server'=>$failure];
  }
  try{
    if(!is_executable(GP_NET_WORKER)||!is_readable(GP_NET_CA))throw new GPNetWorkerFailure();
    if(!gp_master_enabled())throw new RuntimeException();
    if($target['id']!==''){
      $ns=gp_net_namespace($target);gp_net_route($target,$target['source'],$dest['v4']);
      $result=gp_net_lookup($dest,$ns,$target);
      if(gp_net_namespace($target)!==$ns)throw new RuntimeException();
      gp_net_route($target,$target['source'],$dest['v4']);
    }else $result=gp_net_bridge($target,$dest);
    [$after,$current]=gp_net_info($type,$name);
    if(!$current||$after['revision']!==$view['revision']||!gp_master_enabled())throw new RuntimeException();
    $server=gp_net_lookup($dest);
  }catch(GPNetWorkerFailure $e){
    return array_replace($view,['available'=>false,'reason'=>'Couldn’t run the connection test. Check Docker and try again.']);
  }
  if(!$dest['v4'])$server['v4Error']=$result['v4Error']='dns';
  if(!$dest['v6']&&!$target['wg']&&$service==='ipinfo')$server['v6Error']=$result['v6Error']='notTested';
  return $after+['service'=>$service,'target'=>$result,'server'=>$server];
}
