<?php
/* Storage descriptions from Unraid's RAM inventory, never from drive probes. GPL-3.0. */
require_once __DIR__.'/storage.php';
function gp_media_type(array $d): string {
  $transport=strtolower($d['transport']??'');
  if($transport==='nvme'||preg_match('/^nvme\d+n\d+$/D',$d['device']??''))return 'NVMe';
  if(!in_array($transport,['ata','sata','sas','scsi'],true))return 'Unknown';
  return match((string)($d['rotational']??'')){'1'=>'HDD','0'=>'SSD',default=>'Unknown'};
}
function gp_fs_type(array $d): string {
  $fs=strtolower(preg_replace('/^luks:/i','',$d['fsType']??''));
  return ['xfs'=>'XFS','zfs'=>'ZFS','btrfs'=>'Btrfs','ext4'=>'ext4','reiserfs'=>'ReiserFS'][$fs]??'Unknown';
}
function gp_media_describe(array $values): array {
  $counts=array_count_values($values);$parts=[];
  foreach($counts as $key=>$count)$parts[]=$key.' × '.$count;
  $short=count($counts)===1?array_key_first($counts):(isset($counts['Unknown'])?'Unknown':'Mixed');
  return [$short,implode(', ',$parts)];
}
function gp_storage_info(array $disks): array {
  $groups=[];$out=[];
  foreach($disks as $key=>$d){
    if(gp_dedicated_boot($disks,(string)$key))continue;
    if(!in_array($d['type']??'',['Data','Cache'],true)||((int)($d['size']??0)<=0&&empty($d['devices'])))continue;
    $scope=$d['type']==='Data'?'Array':preg_replace('/\d+$/','',(string)$key);
    if($scope!==''&&($scope==='Array'||isset($disks[$scope])))$groups[$scope][$key]=$d;
  }
  foreach($groups as $scope=>$members){
    $array=$scope==='Array';$devices=[];$totals=cts_storage_totals($disks,$scope);
    foreach($members as $key=>$d){
      $fs=$array?$d:$disks[$scope];$type=gp_fs_type($fs);
      $row=['name'=>(string)$key,'device'=>$d['device']??'','media'=>gp_media_type($d),'filesystem'=>$type,
        'encryption'=>$type==='Unknown'?'Unknown':(str_starts_with($fs['fsType'],'luks:')?'Yes':'No'),
        'state'=>match($d['spundown']??''){'1'=>'Spun down','0'=>'Active',default=>'Unknown'},
        'capacity'=>(int)($d['size']??0)*1024];
      if($array&&($d['fsStatus']??'')==='Mounted'&&($d['fsSize']??0)>0)$row['pct']=round(100*$d['fsUsed']/$d['fsSize']);
      $devices[]=$row;
    }
    [$media,$mediaDetail]=gp_media_describe(array_column($devices,'media'));
    [$fs,$fsDetail]=gp_media_describe(array_column($devices,'filesystem'));
    [$encrypted,$encDetail]=gp_media_describe(array_column($devices,'encryption'));
    $out[$scope]=['media'=>$media,'filesystem'=>$fs,'encryption'=>$encrypted==='Mixed'?$encDetail:$encrypted,
      'mediaDetail'=>$mediaDetail,'fsDetail'=>$fsDetail,'members'=>$devices,'total'=>$totals['total'],'free'=>$totals['free'],
      'pct'=>$totals['total']>0&&!$totals['partial']?$totals['pct']:null,'partial'=>$totals['partial']];
  }
  return $out;
}
function gp_storage_label(array $info,array $opts): string {
  $parts=[];
  if(!empty($opts['media']))$parts[]=$info['media']==='Mixed'?'Mixed media':$info['media'];
  if(!empty($opts['filesystem']))$parts[]=$info['filesystem']==='Mixed'?'Mixed FS':$info['filesystem'];
  if(!empty($opts['percentage'])&&isset($info['pct']))$parts[]=$info['pct'].'% used';
  return implode(' · ',$parts);
}
function gp_storage_enrich(array &$items,array $info,array $opts): void {
  foreach($items as &$item){
    if($item['type']==='storage'&&isset($info[$item['name']])){
      $s=$info[$item['name']];$item['storageLabel']=gp_storage_label($s,$opts);
      $item['media']=$opts['media']?$s['media']:null;
      $item['filesystem']=$opts['filesystem']?$s['filesystem']:null;
      $item['encrypted']=$s['encryption']==='Yes';
      if($opts['media'])$item['fields']['Storage media']=$s['mediaDetail'];
      if($opts['filesystem'])$item['fields']['Filesystem']=$s['filesystem']==='Mixed'?$s['fsDetail']:$s['filesystem'];
      $item['fields']['Encryption']=$s['encryption'];$item['fields']['Devices']=count($s['members']);
      foreach($s['members'] as &$member){
        if(!$opts['media'])unset($member['media']);
        if(!$opts['filesystem'])unset($member['filesystem']);
        if(!$opts['percentage'])unset($member['pct']);
      }
      unset($member);$item['members']=$s['members'];$item['free']=$s['free'];$item['utilisation']=$opts['percentage']?$s['pct']:null;
    }
    if($item['type']==='shares')foreach(['Primary storage','Secondary storage'] as $field){
      $name=$item['fields'][$field]??'';
      if(isset($info[$name]))$item['storageRoles'][$field]=$name;
    }
  }
}
