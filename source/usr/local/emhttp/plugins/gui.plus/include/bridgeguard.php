<?php
/* Check local IPv4 routing without sending traffic or changing interfaces. GPL-3.0. */
// The check itself failed. This blocks changes but is not evidence of a conflict.
const GP_BRIDGE_UNKNOWN='Couldn’t verify the Docker bridge. Check your network settings and try again.';

// Share only within one read-only scan. Never reuse this after changing Docker.
function gp_bridge_snapshot(): callable {
  $cache=[];$deadline=null;
  return static function(array $args)use(&$cache,&$deadline): array {
    $key=implode(' ',$args);
    if(isset($cache[$key]))return $cache[$key];
    $deadline??=hrtime(true)+2000000000;
    if(count($cache)>=256||hrtime(true)>=$deadline)throw new RuntimeException();
    $proc=@proc_open(['/usr/bin/timeout','-k','1','1','/sbin/ip','-j','-4',...$args],
      [['file','/dev/null','r'],['pipe','w'],['file','/dev/null','w']],$pipes,'/');
    if(!$proc)throw new RuntimeException();
    $raw=stream_get_contents($pipes[1],2097153);fclose($pipes[1]);$code=proc_close($proc);
    if($code!==0||$raw===false||strlen($raw)>2097152||!str_starts_with(ltrim($raw),'['))throw new RuntimeException();
    $rows=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    if(!is_array($rows)||!array_is_list($rows)||!$rows)throw new RuntimeException();
    return $cache[$key]=$rows;
  };
}
function gp_bridge_device(string $dev): bool {
  return preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,14}$/D',$dev)===1;
}
// Query the forwarding path for a VPN reply, not merely the outbound VPN rule.
// Ordinary bridges have no single incoming interface, so query the local route.
function gp_bridge_reply_ok(string $bridge,string $tunnel,string $inside,string $outside,?callable $query=null): bool {
  if(!gp_bridge_device($bridge)||!filter_var($inside,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))return false;
  $args=['route','get',$inside];
  if($tunnel!==''){
    if(!gp_wg_name($tunnel)||!filter_var($outside,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))return false;
    array_push($args,'from',$outside,'iif',$tunnel);
  }
  try{
    $rows=($query??gp_bridge_snapshot())($args);
    if(!is_array($rows)||count($rows)!==1||!is_array($rows[0]??null))return false;
    $r=$rows[0];
    // A stopped container can leave its bridge without a live port.
    return ($r['dev']??'')===$bridge&&($r['dst']??'')===$inside&&($r['type']??'unicast')==='unicast'&&
      !isset($r['gateway'])&&!isset($r['via'])&&!isset($r['multipath'])&&!isset($r['nexthops'])&&
      !array_diff($r['flags']??[],['linkdown'])&&
      ($tunnel===''||(($r['from']??'')===$outside&&($r['iif']??'')===$tunnel));
  }catch(Throwable $e){return false;}
}
function gp_bridge_range(string $cidr): array {
  if(!preg_match('~^([0-9.]+)/(\d{1,2})$~D',$cidr,$m)||!filter_var($m[1],FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)||(int)$m[2]>32)throw new RuntimeException();
  $size=1<<(32-(int)$m[2]);$base=intdiv(ip2long($m[1]),$size)*$size;
  return [$base,$base+$size-1];
}
function gp_bridge_conflict(string $name,?array $network,?callable $query=null,bool $beforeStart=false): string {
  $wg=gp_wg_name($name);
  if(!$wg&&preg_match('/^wg(?:$|[0-9])/iD',$name))return 'Check this tunnel in VPN Manager.';
  // Docker chooses the address pool for new ordinary bridges. Check it after creation.
  if(!$wg&&$network===null)return '';
  $unknown=GP_BRIDGE_UNKNOWN;
  try{
    $device='';$gateway='';$cidr=$wg?'172.31.'.(200+(int)substr($name,2)).'.0/24':'';
    if($network!==null){
      $id=$network['id']??'';
      if(($network['driver']??'')!=='bridge'||!preg_match('/^[a-f0-9]{64}$/D',$id))return $unknown;
      $device=$network['options']['com.docker.network.bridge.name']??($name==='bridge'?'docker0':'br-'.substr($id,0,12));
      if(!gp_bridge_device($device))return $unknown;
      $pools=$network['ipam']??array_map(static fn($s)=>['Subnet'=>trim($s)],explode(',',$network['subnet']??''));
      $v4=[];
      foreach($pools as $pool){
        $subnet=$pool['Subnet']??'';
        if(str_contains($subnet,':')){if($wg)return $unknown;continue;}
        $v4[]=$pool;
      }
      if(count($v4)!==1)return $unknown;
      if($wg&&$cidr!==($v4[0]['Subnet']??''))return 'The Docker subnet doesn’t match the WireGuard tunnel. Check VPN Manager.';
      $cidr=$v4[0]['Subnet'];$gateway=$v4[0]['Gateway']??'';
    }
    [$first,$last]=gp_bridge_range($cidr);
    if($last-$first<3||$first!==ip2long(explode('/',$cidr)[0]))return $unknown;
    $query??=gp_bridge_snapshot();$addresses=$query(['address','show']);$routes=$query(['route','show','table','main']);
    if(!$addresses||!$routes)return $unknown;
    $owned=false;$connected=false;$local=[];
    $conflict="Another interface is using $cidr. If you’ve recreated your Docker image, an old bridge may still be in memory. Restarting Unraid can clear it. Otherwise, check for overlapping networks.";
    foreach($addresses as $link){
      if(empty($link['ifname'])||!is_array($link['addr_info']??null))return $unknown;
      foreach($link['addr_info'] as $info){
        if(($info['family']??'')!=='inet')return $unknown;
        $ip=$info['local']??'';[$low,$high]=gp_bridge_range($ip.'/'.($info['prefixlen']??''));
        if($low>$last||$high<$first)continue;
        if($link['ifname']!==$device)return $conflict;
        $local[ip2long($ip)]=true;
        if($low===$first&&$high===$last&&($gateway===''||$gateway===$ip))$owned=true;
      }
    }
    foreach($routes as $r){
      $dst=$r['dst']??'';if($dst==='default'||$dst==='0.0.0.0/0')continue;
      [$low,$high]=gp_bridge_range(str_contains($dst,'/')?$dst:$dst.'/32');
      if($low>$last||$high<$first)continue;
      // The bridge's own prefix wins over any broader route, including the
      // link-scope routes a VPN adds. The lookups below prove the result.
      if($low<=$first&&$high>=$last&&($low<$first||$high>$last))continue;
      if($device===''||($r['dev']??'')!==$device||isset($r['gateway'])||isset($r['multipath'])||isset($r['nexthops'])||($r['type']??'unicast')!=='unicast')return $conflict;
      if($low===$first&&$high===$last&&($r['scope']??'')==='link')$connected=true;
    }
    if($network===null)return '';
    if(!$owned||!$connected)return 'The Docker bridge has lost its address or route. Restart Docker, then check again.';
    // An inactive tunnel has no input interface for a simulated reply. Only
    // defer the live lookups; subnet ownership must pass before activation.
    if($wg&&$beforeStart)return '';
    $tested=false;
    foreach(array_unique([$first+2,intdiv($first+$last,2),$last-1]) as $i=>$addr){
      if(isset($local[$addr]))continue;
      $outside=['192.0.2.1','198.51.100.1','203.0.113.1'][$i];
      if(!gp_bridge_reply_ok($device,$wg?$name:'',long2ip($addr),$outside,$query))
        return 'Couldn’t verify the return route to this Docker network. Check for conflicting routes before reconnecting containers.';
      $tested=true;
    }
    return $tested?'':$unknown;
  }catch(Throwable $e){return $unknown;}
}
