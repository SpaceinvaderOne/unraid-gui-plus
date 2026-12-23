<?php
/* Local WebUI navigation only. Never write Docker's shared URL cache. GPL-3.0. */
require_once __DIR__.'/inventory.php';
require_once __DIR__.'/quick.php';

function gp_tail_destination(string $host,array $status): string {
  if(($status['BackendState']??'')!=='Running')return '';
  $host=strtolower(rtrim($host,'.'));
  $ip='';
  // RFC 6598 shared address space (100.64/10); membership alone never enables a rewrite.
  foreach($status['Self']['TailscaleIPs']??[] as $address){
    if(filter_var($address,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)&&((ip2long($address)&0xffc00000)===0x64400000)){$ip=$address;break;}
  }
  if(!$ip)return '';
  if($host===$ip)return $ip;
  $dns=strtolower(rtrim($status['Self']['DNSName']??'','.'));
  if(!empty($status['CurrentTailnet']['MagicDNSEnabled'])&&str_ends_with($dns,'.ts.net')&&$host===$dns)return $ip;
  return '';
}

function gp_tail_host(): string {
  $host=strtolower((string)($_SERVER['HTTP_HOST']??''));
  if(!preg_match('/^([a-z0-9.-]+)(?::[0-9]{1,5})?$/D',$host,$m))return '';
  $host=rtrim($m[1],'.');
  if(!str_starts_with($host,'100.')&&!str_ends_with($host,'.ts.net'))return '';
  // Only request this machine's identity. Never enumerate peers or trust forwarded headers.
  $bin=is_executable('/usr/local/sbin/tailscale')?'/usr/local/sbin/tailscale':'/usr/bin/tailscale';
  if(!is_executable($bin))return '';
  $raw=shell_exec('/usr/bin/timeout 2 '.$bin.' status --json --peers=false 2>/dev/null');
  $status=json_decode((string)$raw,true);
  return is_array($status)?gp_tail_destination($host,$status):'';
}

// Host networking has no port bindings. Only use a listening wildcard or
// Tailscale socket, never a service bound exclusively to the LAN address.
function gp_tail_listeners(string $tail): array {
  $ports=[];$address=strtoupper(bin2hex(strrev(inet_pton($tail))));
  foreach(['/proc/net/tcp','/proc/net/tcp6'] as $file){
    $stream=@fopen($file,'r');if(!$stream)continue;
    while(($line=fgets($stream))!==false){
      $fields=preg_split('/\s+/',trim($line));if(($fields[3]??'')!=='0A')continue;
      [$ip,$port]=explode(':',$fields[1]);
      if($ip===$address||trim($ip,'0')==='')$ports[hexdec($port)]=true;
    }
    fclose($stream);
  }
  return $ports;
}

// Return only names, IDs, protocols and eligible host ports. No paths, labels,
// query strings, environment variables or other application data go to the client.
function gp_tail_entries(array $containers,array $networks,string $tail,array $listeners): array {
  $bridges=[];$entries=[];
  foreach($networks as $net)if(($net['Driver']??'')==='bridge'&&!empty($net['Id']))$bridges[$net['Id']]=$net['Name'];
  foreach($containers as $name=>$c){
    $mode=$c['HostConfig']['NetworkMode']??'';$labels=$c['Labels']??[];
    if(($c['State']??'')!=='running'||!empty($labels['net.unraid.docker.tailscale.hostname'])||!empty($labels['net.unraid.docker.tailscale.webui']))continue;
    $template=$labels['net.unraid.docker.webui']??'';
    if(!preg_match('~^(https?)://\[IP\]:(?:\[PORT:([0-9]{1,5})\]|([0-9]{1,5}))(?=[/?#]|$)~i',$template,$m))continue;
    $private=(int)($m[2]?:$m[3]);if(!$private||$private>65535)continue;
    $nets=$c['NetworkSettings']['Networks']??[];
    if(count($nets)!==1||!isset($nets[$mode]))continue;
    $ports=[];
    if($mode==='host'&&isset($listeners[$private]))$ports[]=$private;
    elseif(($bridges[$nets[$mode]['NetworkID']??'']??null)===$mode&&!preg_match('/^br\d+(?:\.|$)/',$mode)){
      foreach($c['Ports']??[] as $p){
        if(($p['Type']??'')!=='tcp'||!in_array($p['IP']??'',['0.0.0.0',$tail],true))continue;
        $port=(int)($p['PublicPort']??0);
        if($port>0&&$port<=65535&&(int)($m[2]!==''?($p['PrivatePort']??0):$port)===$private)$ports[]=$port;
      }
    }
    if($ports&&preg_match('/^[a-f0-9]{64}$/D',$c['Id']??''))$entries[]=['name'=>(string)$name,'id'=>substr($c['Id'],0,12),'scheme'=>strtolower($m[1]),'ports'=>array_values(array_unique($ports))];
  }
  return $entries;
}
function gp_tail_webui(): array {
  $tail=gp_tail_host();
  if(!$tail||!cts_docker()||!class_exists('DockerUtil'))return [];
  $lan=DockerUtil::host();
  if(!filter_var($lan,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)||$lan===$tail||!cts_is_self(['url'=>'http://'.$lan]))return [];
  return ['host'=>$tail,'lan'=>$lan,'entries'=>gp_tail_entries(gp_container_summaries(),cts_explore_engine('networks'),$tail,gp_tail_listeners($tail))];
}
