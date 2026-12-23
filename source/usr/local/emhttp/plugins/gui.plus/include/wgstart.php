<?php
/* Only offer the native start operation for a saved Docker-only VPN profile. */
function gp_wg_profile(string $name,string $cfg,string $conf): bool {
  if(!gp_wg_name($name)||strlen($cfg)>65536||strlen($conf)>65536)return false;
  $types=preg_grep('/^\s*TYPE:/i',preg_split('/\R/',$cfg));
  if(count($types)!==1||trim(reset($types))!=='TYPE:1="8"')return false;
  $table=200+(int)substr($name,2);$section='';$seen=[];$hooks=[];
  foreach(preg_split('/\R/',$conf) as $line){
    $line=trim($line);if($line===''||str_starts_with($line,'#'))continue;
    if($line==='[Interface]'&&$section===''){$section='Interface';continue;}
    if($line==='[Peer]'&&$section==='Interface'){$section='Peer';continue;}
    if(!$section||!preg_match('/^([A-Za-z]+)\s*=\s*(.+)$/D',$line,$m))return false;
    [,$key,$value]=$m;
    if($section==='Interface'&&in_array($key,['PostUp','PostDown'],true)){$hooks[$key][]=$value;continue;}
    $valid=$section==='Interface'?['Address','PrivateKey','MTU','ListenPort']:['PublicKey','PresharedKey','Endpoint','AllowedIPs','PersistentKeepalive'];
    if(!in_array($key,$valid,true)||isset($seen[$key]))return false;
    $seen[$key]=$value;
  }
  if(!isset($seen['PrivateKey'],$seen['PublicKey'],$seen['Endpoint'],$seen['Address'])||!preg_match('~^0\.0\.0\.0/0(?:,\s*::0?/0)?$~D',$seen['AllowedIPs']??''))return false;
  $ip=preg_replace('~/32$~','',$seen['Address']);if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))return false;
  $up=$hooks['PostUp']??[];$down=$hooks['PostDown']??[];
  if(count($up)!==3||count($down)!==3||$up[0]!=="ip -4 route flush table $table"||$down[0]!==$up[0]||
    $up[1]!=="ip -4 route add default via $ip dev $name table $table"||$down[1]!=="ip -4 route add unreachable default table $table"||$up[2]!==$down[2])return false;
  return preg_match("~^ip -4 route add [0-9.]+/[0-9]{1,2} via [0-9.]+ dev [a-zA-Z0-9_.-]{1,15} table $table$~D",$up[2])===1;
}
function gp_wg_start_revision(string $name): string {
  if(!gp_wg_name($name)||is_dir('/sys/class/net/'.$name))return '';
  $base='/etc/wireguard/'.$name;
  foreach(['.cfg','.conf'] as $ext)if(!is_file($base.$ext)||is_link($base.$ext))return '';
  $cfg=(string)@file_get_contents($base.'.cfg',false,null,0,65537);$conf=(string)@file_get_contents($base.'.conf',false,null,0,65537);
  if(!gp_wg_profile($name,$cfg,$conf))return '';
  return hash('sha256',"start-docker-vpn\0$name\0$cfg\0$conf");
}
function gp_wg_start_action(array $req,callable $scan,callable $start): array {
  $name=$req['name']??'';$revision=$req['revision']??'';
  if(!is_string($name)||!gp_wg_name($name)||!is_string($revision)||!preg_match('/^[a-f0-9]{64}$/D',$revision)||($req['confirm']??'')!=='start-docker-vpn')throw new InvalidArgumentException('Confirm which tunnel to start.');
  $state=$scan();$group=array_column($state['groups'],null,'name')[$name]??[];
  if(!empty($state['review'])||!empty($group['conflict'])||($group['vpnStatus']??'')!=='inactive'||!hash_equals($group['startRevision']??'',$revision))throw new RuntimeException('The tunnel or network has changed. Check again.');
  $start($name,$revision);return ['started'=>$name];
}
function gp_wg_start_native(string $name,string $revision): void {
  $process=proc_open(['/usr/bin/timeout','25','/usr/bin/php',dirname(__DIR__).'/scripts/guiplus-wg-start',$name,$revision],
    [['file','/dev/null','r'],['pipe','w'],['file','/dev/null','w']],$pipes,'/usr/local/emhttp');
  if(!$process)throw new RuntimeException('Open VPN Manager to start this tunnel.');
  $reply=trim(stream_get_contents($pipes[1],128));fclose($pipes[1]);$rc=proc_close($process);clearstatcache();
  if($rc!==0||$reply!=='started'||!is_dir('/sys/class/net/'.$name))throw new RuntimeException('Couldn’t confirm the tunnel started. Check its status in VPN Manager.');
}
