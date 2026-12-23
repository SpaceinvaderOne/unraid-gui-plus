<?php
/* GUI Plus application relationships. Only explicit edits write to flash. GPL-3.0. */
require_once __DIR__.'/lib.php';

function gp_app_store_name($name): bool {
  return is_string($name)&&preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,254}$/D',$name);
}
function gp_app_store_hash($value): bool {
  return is_string($value)&&preg_match('/^[a-f0-9]{64}$/D',$value);
}
function gp_app_store_node($node): bool {
  return is_array($node)&&gp_app_store_name($node['name']??null)&&gp_app_store_hash($node['id']??null)
    &&is_string($node['repo']??null)&&preg_match('~^[a-zA-Z0-9_.:/\[\]-]{1,512}$~D',$node['repo']);
}
function gp_app_store_load(string $path): array {
  clearstatcache(true,$path);
  if(!is_link($path)&&!file_exists($path))return ['version'=>1,'saved'=>[],'dismissed'=>[]];
  $error=new RuntimeException('Couldn’t read the saved relationships. Check the file on your boot device.');
  if(is_link($path)||!is_file($path))throw $error;
  $raw=@file_get_contents($path,false,null,0,4194305);
  if(!is_string($raw)||strlen($raw)>4194304)throw $error;
  $d=json_decode($raw,true,12);
  if(($d['version']??null)!==1||!is_array($d['saved']??null)||!array_is_list($d['saved'])||!is_array($d['dismissed']??null)
     ||!array_is_list($d['dismissed'])||count($d['dismissed'])>4096||count($d['saved'])>2048||count($d)!==3)throw $error;
  foreach($d['dismissed'] as $hash)if(!gp_app_store_hash($hash))throw $error;
  $seen=[];
  foreach($d['saved'] as $link){
    if(!gp_app_store_node($link['from']??null)||!gp_app_store_node($link['to']??null)||count($link)!==3||count($link['from'])!==3||count($link['to'])!==3
       ||!array_key_exists('confirmed',$link)||($link['confirmed']!==null&&!gp_app_store_hash($link['confirmed']))
       ||$link['from']['id']===$link['to']['id']||$link['from']['name']===$link['to']['name'])throw $error;
    $id=hash('sha256',serialize($link));if(isset($seen[$id]))throw $error;$seen[$id]=true;
  }
  return $d;
}

// Unique live IDs follow renames. After a normal update, require both the
// original name and repository. Never guess from an image shared by several apps.
function gp_app_store_resolve(array $ref,array $nodes,array $ids): ?string {
  $name=$ids[$ref['id']]??$ref['name'];
  return ($nodes[$name]['repo']??null)===$ref['repo']?$name:null;
}
function gp_app_store_view(array $data,array $nodes,array $ids,array $evidence): array {
  $revision=hash('sha256',serialize([$data,$nodes,$evidence]));
  $links=[];$resolved=[];$pairs=[];
  foreach($data['saved'] as $index=>$link){
    $a=gp_app_store_resolve($link['from'],$nodes,$ids);$b=gp_app_store_resolve($link['to'],$nodes,$ids);
    $pair=$a!==null&&$b!==null&&$a!==$b?"$a>$b":null;
    if($pair!==null)$pairs[$pair]=1+($pairs[$pair]??0);
    $resolved[$index]=[$a??$link['from']['name'],$b??$link['to']['name'],$pair];
  }
  $active=[];$missing=[];
  foreach($resolved as $index=>[$from,$to,$pair]){
    $link=$data['saved'][$index];$id=hash('sha256',serialize(['saved',$link]));
    $row=compact('from','to','id')+['kind'=>'','via'=>'','port'=>0];
    if($pair===null||$pairs[$pair]!==1||isset($pairs["$to>$from"])){
      $missing[$id]=$index;$links[]=$row+['source'=>'missing'];continue;
    }
    $active[$pair]=$index;
    if(isset($evidence[$pair])&&$evidence[$pair]['id']===$link['confirmed'])$links[]=['source'=>'confirmed','id'=>$id]+$evidence[$pair];
    else $links[]=$row+['source'=>'manual'];
  }
  $dismissed=array_flip($data['dismissed']);
  foreach(array_diff_key($evidence,$active) as $row)$links[]=$row+['source'=>isset($dismissed[$row['id']])?'dismissed':'suggested'];
  return [compact('revision','links'),$active,$missing];
}

function gp_app_store(array $inventory,?array $request=null): array {
  $nodes=[];$ids=[];$groups=[];$evidence=[];
  $badInventory=new RuntimeException('The container list is incomplete. Refresh Explore and try again.');
  if(!is_array($inventory['nodes']??null)||!is_array($inventory['suggestions']??null))throw $badInventory;
  foreach($inventory['nodes'] as $name=>$node){
    $name=(string)$name;$ref=['name'=>$name,'id'=>$node['id']??null,'repo'=>$node['repo']??null];
    if(!gp_app_store_node($ref)||isset($ids[$ref['id']]))throw $badInventory;
    $nodes[$name]=$ref;$ids[$ref['id']]=$name;
  }
  ksort($nodes,SORT_STRING);
  foreach($inventory['suggestions'] as $s){
    $from=$s['from']??null;$to=$s['to']??null;$kind=$s['kind']??null;$via=$s['via']??null;$port=$s['port']??null;
    if(!gp_app_store_name($from)||!gp_app_store_name($to)||!isset($nodes[$from],$nodes[$to])||$from===$to
       ||!in_array($kind,['database','mysql','postgres','redis'],true)||!in_array($via,['published','alias','address'],true)
       ||!is_int($port)||$port<1||$port>65535||!gp_app_store_hash($s['fingerprint']??null))throw $badInventory;
    $groups["$from>$to"][$s['fingerprint']]=compact('from','to','kind','via','port');
  }
  // One editor checkbox per pair. Changing any underlying connection should
  // bring back a dismissed suggestion; restarting a container shouldn't.
  ksort($groups,SORT_STRING);
  foreach($groups as $pair=>$rows){
    ksort($rows,SORT_STRING);$first=reset($rows);
    $id=hash('sha256',serialize(['suggestion',$rows,$nodes[$first['from']]['repo'],$nodes[$first['to']]['repo']]));
    $evidence[$pair]=$first+['id'=>$id];
  }
  $path=dirname(cts_paths()['config']).'/docker-relationships.json';
  gp_private_dir(gp_control_dir());$file=gp_control_dir().'/app-store.lock';
  if(is_link($file)||!($lock=@fopen($file,'c'))||!flock($lock,$request===null?LOCK_SH:LOCK_EX))throw new RuntimeException('Couldn’t lock the relationship settings. Try again.');
  try{
    $data=gp_app_store_load($path);[$view,$active,$missing]=gp_app_store_view($data,$nodes,$ids,$evidence);
    if($request===null)return $view;
    $invalid=new InvalidArgumentException('Check your relationship selections and try again.');
    if(!gp_app_store_hash($request['revision']??null))throw $invalid;
    if(!hash_equals($view['revision'],$request['revision']))throw new RuntimeException('The containers or relationships have changed. Reload them before saving.',409);
    $focus=$request['focus']??null;if(!gp_app_store_name($focus)||!isset($nodes[$focus]))throw $invalid;
    $request+=['dismiss'=>[],'restore'=>[],'remove'=>[]];
    foreach(['depends','usedBy','dismiss','restore','remove'] as $field){
      $list=$request[$field]??null;
      if(!is_array($list)||!array_is_list($list)||count($list)>4096||count(array_filter($list,'is_string'))!==count($list)||count(array_unique($list))!==count($list))throw $invalid;
    }
    $next=$data;$dismissed=array_fill_keys($data['dismissed'],true);$rows=array_column($view['links'],null,'id');
    foreach(['dismiss'=>'suggested','restore'=>'dismissed','remove'=>'missing'] as $action=>$source){
      foreach($request[$action] as $id){
        $row=$rows[$id]??null;
        if(!$row||$row['source']!==$source||($row['from']!==$focus&&$row['to']!==$focus))throw $invalid;
        if($action==='remove')unset($next['saved'][$missing[$id]]);
        elseif($action==='dismiss')$dismissed[$id]=true;
        else unset($dismissed[$id]);
      }
    }
    $desired=[];
    foreach(['depends','usedBy'] as $side)foreach($request[$side] as $other){
      if(!isset($nodes[$other])||$other===$focus)throw $invalid;
      [$a,$b]=$side==='depends'?[$focus,$other]:[$other,$focus];$pair="$a>$b";
      if(isset($desired["$b>$a"]))throw $invalid;
      $confirmation=$evidence[$pair]['id']??null;
      if($confirmation!==null&&isset($dismissed[$confirmation]))throw $invalid;
      if(isset($active[$pair]))$confirmation=$data['saved'][$active[$pair]]['confirmed'];
      $desired[$pair]=['from'=>$nodes[$a],'to'=>$nodes[$b],'confirmed'=>$confirmation];
    }
    foreach($active as $pair=>$index){
      [$a,$b]=explode('>',$pair);
      if($focus!==$a&&$focus!==$b)continue;
      if(!isset($desired[$pair]))unset($next['saved'][$index]);
      else {$next['saved'][$index]=$desired[$pair];unset($desired[$pair]);}
    }
    foreach($next['saved'] as $record){
      $a=$record['from']['name'];$b=$record['to']['name'];
      if(isset($desired["$a>$b"])||isset($desired["$b>$a"]))throw new InvalidArgumentException('Remove the old relationship before linking its replacement.');
    }
    $next['saved']=array_merge(array_values($next['saved']),array_values($desired));
    $next['dismissed']=array_keys($dismissed);
    if(count($next['saved'])>2048||count($next['dismissed'])>4096)throw new InvalidArgumentException('Remove unused relationships before adding more.');
    if($next===$data)return $view;
    $json=json_encode($next,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    if(strlen($json)>4194304||!cts_write_file($path,$json))throw new RuntimeException('Couldn’t save the relationships. Check the boot device.');
    return gp_app_store_view($next,$nodes,$ids,$evidence)[0];
  }finally{fclose($lock);}
}
