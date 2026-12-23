<?php
/* Read-only discovery links and local tag joins. GPL-3.0. */
require_once __DIR__.'/lib.php';
function gp_folder_url($path): ?string {
  if (!is_string($path) || !str_starts_with($path,'/mnt/') || strlen($path)>2048 || preg_match('~[\x00-\x1f\x7f\\\\]|%[0-9a-f]{2}~i',$path)) return null;
  foreach (explode('/',trim($path,'/')) as $segment) if (in_array($segment,['','.','..'],true)) return null;
  return '/Shares/Browse?dir=/'.rawurlencode(substr($path,1));
}
function gp_cached_share_size(string $name,string $root='/var/local/emhttp',?array $roots=null): ?array {
  if($name===''||str_contains($name,'/')||str_contains($name,"\0"))return null;
  $file=$root.'/'.$name.'.ssz1';
  clearstatcache(true,$file);
  if(!is_file($file)||is_link($file))return null;
  $before=@stat($file);
  if(!$before||$before['size']>65536||$before['mtime']<=0||$before['mtime']>time())return null;
  $raw=@file_get_contents($file,false,null,0,65537);
  clearstatcache(true,$file);$after=@stat($file);
  if(!$after||is_link($file)||!is_string($raw)||strlen($raw)!==$before['size']||!str_ends_with($raw,"\n"))return null;
  foreach(['dev','ino','size','mtime','ctime'] as $key)if($before[$key]!==$after[$key])return null;
  // Unraid 7.4.1 appends one line per location and disk.total last. Reject
  // truncated output, repeated roots and numbers which would overflow PHP.
  $sum=0;$seen=[];$total=null;
  foreach(explode("\n",substr($raw,0,-1)) as $line){
    if($total!==null||!preg_match('/^([^=\r\n]+)=(0|[1-9][0-9]*)$/D',$line,$m))return null;
    $key=$m[1];$n=(int)$m[2];if((string)$n!==$m[2])return null;
    if($key==='disk.total'){$total=$n;continue;}
    if(isset($seen[$key])||($roots!==null&&!isset($roots[$key]))||$sum>PHP_INT_MAX-$n)return null;
    $seen[$key]=true;$sum+=$n;
  }
  if($total===null||($seen&&$sum!==$total))return null;
  if($roots!==null){
    if(!$seen)return null;
    foreach($roots as $meta)if(empty($meta['mounted']))return null;
    return ['size'=>$total,'calculated'=>$after['mtime'],'seen'=>$seen];
  }
  return ['size'=>$total,'calculated'=>$after['mtime']];
}
function gp_discovery(array $cfg,string $view="full"): array {
  require_once __DIR__.'/explore.php';
  require_once __DIR__.'/dockertags.php';
  require_once __DIR__.'/shareusage.php';
  $measurements=$view==='search'?[]:gp_usage_all();
  $data=cts_explore_catalogue($view);$maps=[];
  $original=cts_tags_scope();$colours=[];
  foreach (['docker','vms','shares','plugins'] as $scope) {
    $maps[$scope]=cts_scope_tags($scope);cts_tags_select($scope);
    foreach(cts_tags_load()['tags'] as $tag)$colours[$scope][$tag['name']]=$tag['color']??'neutral';
  }
  cts_tags_select($original);
  require_once __DIR__.'/storageinfo.php';
  $opts=gp_storage_options($cfg['storageInfo']??[]);
  $disks=@parse_ini_file('/var/local/emhttp/disks.ini',true)?:[];
  $info=gp_storage_info($disks);$diskItems=[];
  foreach ($data['items'] as &$item) {
    $type=$item['type'];$key=$item['tagKey']??$item['name'];
    if ($type==='vms') $key=$item['fields']['UUID']??$key;
    $item['tags']=$maps[$type][$key]??[];
    foreach($item['tags'] as $tag)$item['tagColours'][$tag]=$colours[$type][$tag]??'neutral';
    if($type==='shares'&&$view!=='search'){
      $item['usage']=$measurements[$item['name']]??null;
      if(!empty($item['usage']['native']))$item+=['size'=>$item['usage']['size'],'calculated'=>$item['usage']['sizeAt']];
    }
    unset($item['tagKey']);
    if (isset($item['paths'])) foreach ($item['paths'] as &$path) {
      unset($path['url']);$url=gp_folder_url($path['folder']??null);
      if ($url) $path['url']=$url;
    }
    unset($path);
    if($type==='docker'){
      $name=$item['name'];
      if(cts_valid_container_name($name)&&is_file('/usr/local/emhttp/state/plugins/dynamix.docker.manager/images/'.$name.'-icon.png'))
        $item['icon']='/state/plugins/dynamix.docker.manager/images/'.rawurlencode($name).'-icon.png';
      foreach($item['mounts'] as &$mount){
        if($mount['kind']!=='bind')continue;
        foreach($item['paths']??[] as $path)if($path['path']===$mount['host']&&isset($path['url'])){$mount['url']=$path['url'];break;}
      }
      unset($mount);
    }
    if($type==='storage'&&$item['name']==='Array'){
      $item['disks']=[];
      foreach($info['Array']['members']??[] as $member){
        $name=$member['name'];$d=$disks[$name]??[];
        if(!preg_match('/^disk[0-9]+$/D',$name))continue;
        if(!$opts['explore']||!$opts['media'])unset($member['media']);
        if(!$opts['explore']||!$opts['filesystem'])unset($member['filesystem']);
        unset($member['capacity'],$member['pct']);
        if(($d['fsStatus']??'')==='Mounted'&&isset($d['fsSize'],$d['fsUsed'],$d['fsFree'])&&$d['fsSize']>0){
          foreach(['capacity'=>'fsSize','used'=>'fsUsed','free'=>'fsFree'] as $k=>$field)$member[$k]=(int)$d[$field]*1024;
          $member['pct']=round(100*$member['used']/$member['capacity']);
        }
        $item['disks'][]=$member;
        $diskItems[]=['id'=>'disks:'.$name,'type'=>'disks','name'=>'Disk '.substr($name,4),'diskName'=>$name,
          'description'=>'Array data disk · '.$name,'status'=>$d['fsStatus']??'Unknown',
          'fields'=>array_filter(['Media'=>$member['media']??null,'Filesystem'=>$member['filesystem']??null]),
          'links'=>[['label'=>'Device settings','url'=>'/Main/Device?name='.rawurlencode($name)]]];
      }
    }
  }
  unset($item);
  if($opts['explore'])gp_storage_enrich($data['items'],$info,$opts);
  array_push($data['items'],...$diskItems);
  // Configuration links, never command URLs or wake actions.
  foreach (['servers'=>'servers','tabs'=>'tabs'] as $key=>$pane) foreach ($cfg[$key] as $entry) {
    $data['items'][]=['type'=>$key,'id'=>$key.':'.$entry['id'],'name'=>$entry['label']??$entry['name'],
      'description'=>$key==='servers'?'Configured server':'Custom tab',
      'links'=>[['url'=>'/Settings/GUIPlus#'.$pane,'label'=>'View in GUI Plus']]];
  }
  if($view==='search'){
    $keys=array_flip(['id','name','type','description','status','tags','fields','paths','ports']);
    foreach($data['items'] as &$result){
      $result=array_intersect_key($result,$keys);
      if(isset($result['paths']))foreach($result['paths'] as &$path)$path=array_intersect_key($path,array_flip(['path','guest','label']));
      unset($path);
    }
    unset($result);
  }
  return $data;
}
