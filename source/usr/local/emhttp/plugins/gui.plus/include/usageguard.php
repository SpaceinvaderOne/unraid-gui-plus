<?php
/* GUI Plus storage admission. Read only RAM metadata, never stat a storage path. GPL-3.0. */
function gp_usage_guard_ini(string $file, bool $sections=true): array {
  $base=getenv('GP_USAGE_STATE')?:'/var/local/emhttp';
  // RAW preserves e.g. unquoted no as distinct from a missing/empty value.
  $rows=@parse_ini_file($base.'/'.$file,$sections,INI_SCANNER_RAW)?:[];
  if(!$sections)return $rows;
  $normal=[];
  foreach($rows as $key=>$row){
    $name=trim((string)$key,'"');
    if(isset($normal[$name])||!is_array($row))return [];
    $normal[$name]=$row;
  }
  return $normal;
}

// File systems the worker can measure. Leave out others, such as NTFS and exFAT
// pools, and any that Unraid reports as unmountable, rather than blocking every
// share. Storage that is only stopped or still mounting is waited for.
const GP_USAGE_FILESYSTEMS=['xfs','ext4','zfs','btrfs','reiserfs'];
function gp_usage_excluded(array $d): bool {
  $fs=preg_replace('/^luks:/','',(string)($d['fsType']??''));
  return str_starts_with($d['fsStatus']??'','Unmountable')||!in_array($fs,['','auto'],true)&&!in_array($fs,GP_USAGE_FILESYSTEMS,true);
}
// A slot or pool definition with no device assigned.
function gp_usage_no_storage(array $d): bool {
  return empty($d['devices'])&&(($d['size']??0)<=0||(($d['type']??'')==='Cache'&&in_array($d['fsStatus']??'',['','-'],true)));
}
function gp_usage_unmeasured(): array {
  $names=[];
  foreach(gp_usage_guard_ini('disks.ini') as $key=>$d)
    if(in_array($d['type']??'',['Data','Cache'],true)&&!gp_usage_no_storage($d)&&gp_usage_excluded($d))$names[]=(string)($d['name']??$key);
  return $names;
}

function gp_usage_started(): bool {
  return (gp_usage_guard_ini('var.ini',false)['mdState']??'')==='STARTED';
}

// An idle array can retain the last action and size. Use progress and activity instead.
function gp_usage_maintenance(): string {
  $v=gp_usage_guard_ini('var.ini',false);
  if(($v['mdState']??'')!=='STARTED')return 'Waiting for the array to start.';
  $test=getenv('GP_USAGE_STATE');$pid=$test?$test.'/mover.pid':'/var/run/mover.pid';
  clearstatcache(true,$pid);
  if(@lstat($pid)!==false||($v['shareMoverActive']??'')==='yes')return 'Waiting for Mover to finish.';
  if(($v['shareMoverActive']??'')!=='no')return 'Waiting for Mover status.';
  foreach(['mdResync','mdResyncPos'] as $field){
    $n=$v[$field]??null;
    if(!is_string($n)||!ctype_digit($n))return 'Waiting for parity status.';
    if($n!=='0')return 'Waiting for parity work to finish.';
  }
  return '';
}

// Preserve escapes in names that literally contain a backslash followed by digits.
function gp_usage_guard_mounts(string $file): array {
  $lines=@file($file,FILE_IGNORE_NEW_LINES);$mounts=[];
  foreach($lines?:[] as $line){
    $parts=explode(' - ',$line,2);if(count($parts)!==2)return [];
    $left=explode(' ',$parts[0]);$right=explode(' ',$parts[1]);
    if(count($left)<6||count($right)<3||!ctype_digit($left[0])||!ctype_digit($left[1])||!preg_match('/^\d+:\d+$/D',$left[2]))return [];
    $esc=['\\040'=>' ','\\011'=>"\t",'\\012'=>"\n",'\\134'=>'\\'];
    $path=strtr($left[4],$esc);
    if(!str_starts_with($path,'/mnt/'))continue;
    // A stacked mount makes both the underlying and visible mount ambiguous.
    if(array_key_exists($path,$mounts)){$mounts[$path]=false;continue;}
    $mounts[$path]=['id'=>$left[0],'parent'=>$left[1],'dev'=>$left[2],'root'=>strtr($left[3],$esc),
      'rw'=>in_array('rw',explode(',',$left[5]),true)&&in_array('rw',explode(',',$right[2]),true),
      'fs'=>$right[0],'source'=>strtr($right[1],$esc)];
  }
  ksort($mounts,SORT_STRING);
  return $mounts;
}

// Pool members are listed separately in disks.ini. Only the first has filesystem totals.
function gp_usage_guard_members(string $name,array $d,array $disks): array {
  $members=[];$count=$d['devices']??($d['type']==='Data'?'1':'');
  if(!is_string($count)||!ctype_digit($count)||(int)$count<1)return [];
  foreach($disks as $key=>$row){
    if(!is_array($row))continue;
    $member=(string)($row['name']??$key);
    if($member!==$name&&($d['type']!=='Cache'||($row['type']??'')!=='Cache'||!preg_match('/^'.preg_quote($name,'/').'\d+$/D',$member)))continue;
    $device=$row['device']??'';
    // An empty slot is not a member. The count check below still catches a
    // pool with a missing device.
    if($device===''&&$member!==$name)continue;
    if(!is_string($device)||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D',$device)||isset($members[$device])||!in_array($row['rotational']??'',['0','1'],true))return [];
    $members[$device]=[$row['id']??'',$row['rotational'],($row['spundown']??'')==='0'];
  }
  ksort($members,SORT_STRING);
  return count($members)===(int)$count?$members:[];
}

function gp_usage_guard_roots(array $roots): array {
  $test=getenv('GP_USAGE_STATE');
  $mounts=gp_usage_guard_mounts($test?$test.'/mountinfo':'/proc/self/mountinfo');
  $boot=trim((string)@file_get_contents($test?$test.'/boot_id':'/proc/sys/kernel/random/boot_id'));
  $disks=gp_usage_guard_ini('disks.ini');
  $system=gp_usage_guard_ini('shares.ini')['system']??[];
  $user=$mounts['/mnt/user']??null;
  $private=gp_usage_started()&&($system['name']??'')==='system';
  foreach($mounts as $path=>$mount){
    if($path==='/mnt/user/system'||str_starts_with($path,'/mnt/user/system/'))$private=false;
  }
  foreach($roots as $key=>&$meta){
    $name=(string)$key;$path='/mnt/'.$name;$d=$disks[$name]??[];$m=$mounts[$path]??null;
    $wasMounted=!empty($meta['mounted']);
    $meta=array_replace($meta,['mounted'=>false,'awake'=>false,'persistent'=>false,'dev'=>'','mountId'=>0,'devices'=>[],'generation'=>'','datasets'=>[]]);
    if(!$wasMounted||!$m||!$boot||!is_array($d)||($d['fsStatus']??'')!=='Mounted'||($d['name']??$name)!==$name||
       !in_array($d['type']??'',['Data','Cache'],true)||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D',$name)||
       in_array($name,['user','user0','disks','remotes','rootshare','addons'],true))continue;
    $fs=$d['fsType']??'';
    if(!is_string($fs)||($meta['identity']??'')!==hash('sha256',implode('|',[$name,$d['type'],$d['id']??'',$fs])))continue;
    $encrypted=str_starts_with($fs,'luks:');$fs=preg_replace('/^luks:/','',$fs);
    if($m['fs']!==$fs||$m['root']!=='/'||!in_array($fs,GP_USAGE_FILESYSTEMS,true))continue;
    $members=gp_usage_guard_members($name,$d,$disks);
    $meta['memberCount']=(int)($d['devices']??($d['type']==='Data'?1:0));
    if($fs==='zfs'){
      if($m['source']!==$name)continue;
    }elseif($d['type']==='Data'){
      $prefix=$encrypted?'/dev/mapper/md':'/dev/md';
      if(!preg_match('/^disk(\d+)$/D',$name,$match)||!in_array($m['source'],[$prefix.$match[1],$prefix.$match[1].'p1'],true))continue;
    }else{
      $valid=false;
      foreach(array_keys($members) as $device){
        $prefix=$encrypted?'/dev/mapper/':'/dev/';
        if(in_array($m['source'],[$prefix.$device,$prefix.$device.(preg_match('/\d$/D',$device)?'p1':'1')],true))$valid=true;
      }
      if(!$valid)continue;
    }
    $nested=[];$datasets=[];
    foreach($mounts as $point=>$child){
      if(!str_starts_with($point,$path.'/'))continue;
      $relative=substr($point,strlen($path)+1);
      $nested[$relative]=$child;
      if($child&&$fs==='zfs'&&$child['fs']==='zfs'&&$child['root']==='/'&&$child['source']===$name.'/'.$relative&&
         !str_contains($relative,'/')&&$child['parent']===$m['id'])$datasets[$relative]=$child['source'];
    }
    $meta['mounted']=true;$meta['dev']=$m['dev'];$meta['mountId']=(int)$m['id'];$meta['datasets']=$datasets;
    $meta['awake']=$members&&!in_array(false,array_column($members,2),true);
    $block=$test?$test.'/block':'/sys/class/block';
    foreach($members as $device=>$member){
      $dev=trim((string)@file_get_contents($block.'/'.$device.'/dev'));
      if(preg_match('/^\d+:\d+$/D',$dev))$meta['devices'][]=$dev;
    }
    // Spin transitions must not invalidate identity or erase a valid previous sample.
    $devices=array_map(static fn($x)=>[$x[0],$x[1]],$members);
    $meta['generation']=hash('sha256',serialize([$boot,$meta['identity'],$devices,$meta['devices'],$m,$nested]));
    // A candidate, not authorisation to write. The writer still verifies the physical
    // target, ownership, access, current generation and lifecycle immediately before I/O.
    $meta['persistent']=$private&&$meta['awake']&&$d['type']==='Cache'&&$m['rw']&&
      $user&&$user['fs']==='fuse.shfs'&&$user['source']==='shfs'&&$user['rw']&&$user['root']==='/'&&
      ($system['name']??'')==='system'&&($system['useCache']??'')==='only'&&($system['exclusive']??'')==='yes'&&
      ($system['cachePool']??'')===$name&&($system['cachePool2']??null)===''&&
      (!array_key_exists('system',$nested)||(isset($datasets['system'])&&$nested['system']['rw']))&&
      !array_filter(array_keys($nested),static fn($p)=>$p==='system/gui.plus'||str_starts_with((string)$p,'system/gui.plus/'));
  }
  unset($meta);
  // Let shfs handle ordinary directories, split shares and array allocation.
  // Without an exclusive mapping, any physical location could be consulted.
  // Never use the merged path while an underlying disk might be asleep.
  $merged=$private&&$user&&$user['fs']==='fuse.shfs'&&$user['source']==='shfs'&&$user['rw']&&$user['root']==='/'&&
    ($system['exclusive']??'')==='no'&&$roots&&!gp_usage_unmeasured()&&!in_array(false,array_column($roots,'awake'),true)&&
    !in_array(false,array_column($roots,'mounted'),true);
  if($merged){
    foreach($mounts as $path=>$m)if(preg_match('~^/mnt/[^/]+/system/gui\.plus(?:/|$)~D',$path))$merged=false;
  }
  if($merged){
    $stamp=hash('sha256',serialize([$user,$system['useCache']??null,$system['cachePool']??null,$system['cachePool2']??null,array_column($roots,'generation')]));
    foreach($roots as &$item)$item['mergedStore']=$stamp;
    unset($item);
  }
  return $roots;
}
