<?php
/* Local settings suggestion only. Never send a packet or change a NIC. */
require_once __DIR__.'/server-assist.php';
function gp_local_adapter(string $dev,string $sys='/sys/class/net',int $depth=0): ?array {
  if($depth>2||!preg_match('/^(?:br|bond|eth)\d+$/D',$dev))return null;
  $base=$sys.'/'.$dev;
  if(str_starts_with($dev,'eth')){
    if(!is_dir($base.'/device'))return null;
    $mac=trim((string)@file_get_contents($base.'/address'));
    if(!preg_match('/^[a-f0-9][02468ace](?::[a-f0-9]{2}){5}$/iD',$mac)||$mac==='00:00:00:00:00:00')return null;
    return ['adapter'=>$dev,'mac'=>strtolower($mac)];
  }
  $physical=[];
  foreach(glob($base.'/lower_*')?:[] as $lower){
    $child=substr(basename($lower),6);
    if(!preg_match('/^(?:eth|bond)\d+$/D',$child))continue;
    $physical[]=gp_local_adapter($child,$sys,$depth+1);
  }
  return count($physical)===1?$physical[0]:null;
}
function gp_local_suggestion(array $routes,array $addresses,array $vars,string $sys='/sys/class/net'): array {
  $name=cts_clean_text(gethostname(),40);$host=$name;$nic=[];
  $devices=[];
  foreach($routes as $route){
    $dev=$route['dev']??'';
    if(preg_match('/^(?:br|bond|eth)\d+$/D',$dev))$devices[$dev]=true;
  }
  if(count($devices)===1){
    $dev=array_key_first($devices);$ips=[];
    foreach($addresses as $row)if(($row['ifname']??'')===$dev)foreach($row['addr_info']??[] as $info){
      $ip=$info['local']??'';
      if(($info['scope']??'')==='global'&&filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)&&cts_is_self(['url'=>'http://'.$ip]))$ips[]=$ip;
    }
    if(count($ips)===1){$host=$ips[0];$nic=gp_local_adapter($dev,$sys)??[];}
  }
  $tls=in_array(strtolower($vars['USE_SSL']??'no'),['yes','strict'],true);
  $default=$tls?443:80;$port=(int)($vars[$tls?'PORTSSL':'PORT']??$default);
  $url=($tls?'https':'http').'://'.$host.($port>0&&$port<=65535&&$port!==$default?':'.$port:'');
  return ['name'=>$name,'url'=>$url,'mac'=>$nic['mac']??'','adapter'=>$nic['adapter']??'','hosts'=>cts_self_names()];
}
function gp_local_server(): array {
  return gp_local_suggestion(gp_assist_ip(['route','show','default'])??[],gp_assist_ip(['address','show'])??[],@parse_ini_file('/var/local/emhttp/var.ini',false,INI_SCANNER_RAW)?:[]);
}
