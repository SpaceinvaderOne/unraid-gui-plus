<?php
/* Independent local tag libraries. GPL-3.0. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/quick.php';
require_once __DIR__.'/tagsources.php';
require_once __DIR__.'/tag-colours.php';
function cts_tags_select(string $scope): void {
  if(!in_array($scope,['docker','vms','shares','plugins'],true))throw new InvalidArgumentException('Invalid tag library.');
  $GLOBALS['cts_tag_scope']=$scope;
}
function cts_tags_scope(): string {return $GLOBALS['cts_tag_scope']??'docker';}
function cts_tags_path(): string {
  $scope=cts_tags_scope();$base=getenv('CTS_TAGS_FILE')?:'/boot/config/plugins/gui.plus/docker-tags.json';
  return $scope==='docker'?$base:dirname($base).'/'.$scope.'-tags.json';
}
function cts_scope_tags(string $scope): array {
  $previous=cts_tags_scope();cts_tags_select($scope);
  try {
    $data=cts_tags_load();$result=[];
    foreach($data['assignments'] as $key=>$a){
      $names=[];foreach($a['tags'] as $id)if(isset($data['tags'][$id]))$names[]=$data['tags'][$id]['name'];
      foreach(array_unique([$key,$a['display']??$key]) as $name)$result[$name]=$names;
    }
    return $result;
  } finally {cts_tags_select($previous);}
}
function cts_tags_repo(string $repo): string {$repo=explode('@',$repo)[0];$slash=strrpos($repo,'/');$colon=strrpos($repo,':');if($colon!==false&&($slash===false||$colon>$slash))$repo=substr($repo,0,$colon);return strtolower($repo);}
function cts_tags_load(): array {
  $file=cts_tags_path();
  $d=is_file($file)?json_decode((string)@file_get_contents($file),true):[];
  if(!is_array($d))throw new RuntimeException('Could not read saved tags.');
  $d+=['tags'=>[],'assignments'=>[],'rejected'=>[],'settings'=>['autoSuggestions'=>false]];
  cts_tags_colours($d);
  return $d;
}
function cts_tags_current(): array {
 $scope=cts_tags_scope();$fixture=getenv($scope==='docker'?'CTS_TAGS_CONTAINERS':'CTS_TAGS_'.strtoupper($scope));if($fixture&&is_file($fixture))return json_decode((string)file_get_contents($fixture),true)?:[];
 if($scope==='vms')return cts_tags_vm_rows();
 if($scope==='shares')return cts_tags_share_rows();
 if($scope==='plugins')return cts_tags_plugin_rows();
 $env=cts_docker();$out=[];if(!$env)throw new RuntimeException('Docker is unavailable. Stored tags are unchanged.');
 foreach($env['client']->getDockerContainers() as $ct)$out[]=['name'=>$ct['Name'],'repository'=>cts_tags_repo($ct['Image']??'')];return $out;
}
require_once __DIR__.'/tagcatalogue.php';
function cts_tags_categories(array $lookup=[],string $detail='general'): array {
  $scope=cts_tags_scope();$out=[];
  if($scope==='vms'||$scope==='shares'){
    foreach($lookup as $row)$out[$row['key']??$row['name']]=$row['suggest']??[];
    return $out;
  }
  $index=$lookup?cts_ca_index():[];
  if($scope==='plugins'){
    foreach($lookup as $row){
      $key=$row['key'];$options=$index['@plugins'][$key]??[];
      $raw=$options[$row['urlHash']??'']??(count($options)===1?reset($options):'');
      $out[$key]=cts_tags_categories_for($raw,$detail);
    }
    return $out;
  }
  foreach(glob((getenv('CTS_TAGS_TEMPLATES')?:'/boot/config/plugins/dockerMan/templates-user').'/*.xml')?:[] as $file){
    if(filesize($file)>1048576)continue;$raw=file_get_contents($file);if(stripos($raw,'<!DOCTYPE')!==false)continue;
    $xml=@simplexml_load_string($raw,'SimpleXMLElement',LIBXML_NONET);if(!$xml)continue;
    $name=(string)$xml->Name;$out[$name]=cts_tags_categories_for((string)$xml->Category,$detail);
  }
  foreach($lookup as $row){
    $name=$row['name'];$repo=cts_tags_repo($row['repository']);
    if(!empty($out[$name])||empty($index[$repo])||$repo==='@plugins')continue;
    $out[$name]=cts_tags_categories_for(implode(' ',$index[$repo]),$detail);
  }
  return $out;
}
function cts_tags_state(bool $manager=false,bool $catalogue=false): array {
  $scope=cts_tags_scope();$d=cts_tags_load();$current=cts_tags_current();$rows=[];$installed=[];$suggest=[];$restore=[];
  $detail=$scope==='plugins'?'detailed':'general';$categories=[];
  if($manager||!empty($d['settings']['autoSuggestions'])){
    $lookup=$catalogue||$scope==='vms'||$scope==='shares'||($scope==='plugins'&&$manager&&!empty($d['settings']['autoSuggestions']))?$current:[];
    $categories[$detail]=cts_tags_categories($lookup,$detail);
    if($catalogue&&in_array($scope,['docker','plugins'],true))foreach(['general','detailed','both'] as $mode)$categories[$mode]??=cts_tags_categories($lookup,$mode);
  }
  foreach($current as $c){
    $name=(string)$c['name'];$key=(string)($c['key']??$name);$installed[$key]=true;
    $ids=array_values(array_intersect($d['assignments'][$key]['tags']??[],array_keys($d['tags'])));
    $icon=$scope==='docker'&&is_file('/usr/local/emhttp/state/plugins/dynamix.docker.manager/images/'.$name.'-icon.png')?'/state/plugins/dynamix.docker.manager/images/'.rawurlencode($name).'-icon.png':'';
    $options=[];foreach($categories as $mode=>$values)$options[$mode]=$values[$key]??[];
    $rows[]=['key'=>$key,'name'=>$name,'repository'=>$scope==='docker'?cts_tags_repo($c['repository']):$c['repository'],'tags'=>$ids,'missing'=>false,'categories'=>$options[$detail]??[],'choices'=>$options,'dismissed'=>$d['rejected'][$key]??[],'icon'=>$icon];
    $names=array_map(fn($id)=>strtolower($d['tags'][$id]['name']),$ids);
    $cats=array_values(array_filter($options[$detail]??[],fn($x)=>!in_array(strtolower($x),$names,true)&&!in_array(strtolower($x),$d['rejected'][$key]??[],true)));
    if($cats)$suggest[]=['name'=>$key,'tags'=>$cats];
  }
  foreach($d['assignments'] as $key=>$a)if(!isset($installed[$key])){
    $rows[]=['key'=>(string)$key,'name'=>$a['display']??(string)$key,'repository'=>$a['repository'],'tags'=>$a['tags'],'missing'=>true];
    if($scope!=='docker')continue;
    $matches=array_values(array_filter($current,fn($c)=>cts_tags_repo($c['repository'])===$a['repository']&&!isset($d['assignments'][$c['name']])));
    $missing=array_filter($d['assignments'],fn($v,$k)=>!isset($installed[$k])&&$v['repository']===$a['repository'],ARRAY_FILTER_USE_BOTH);
    if(count($matches)===1&&count($missing)===1&&$a['repository']!=='')$restore[]=['from'=>$key,'to'=>$matches[0]['name'],'repository'=>$a['repository']];
  }
  $state=['tags'=>array_values($d['tags']),'containers'=>$rows,'settings'=>$d['settings'],'suggestions'=>$suggest,'restoreSuggestions'=>$restore,'revision'=>cts_tags_revision($d)];
  if($manager)$state['palette']=cts_tags_palette();
  return $state;
}
function cts_tag_fold(string $value): string {
  return function_exists('mb_strtolower')?mb_strtolower(trim($value),'UTF-8'):strtolower(trim($value));
}
function cts_tags_new(array &$d,string $name): string {
 $name=cts_tags_name($name);
 foreach($d['tags'] as $id=>$t)if(strcasecmp($t['name'],$name)===0)return $id;
 if(count($d['tags'])>=100)throw new RuntimeException('Maximum of 100 tags reached.');$id=bin2hex(random_bytes(6));$d['tags'][$id]=['id'=>$id,'name'=>$name];return $id;
}
// Explore takes a snapshot of the selected relationships. Use the same revision,
// lock and file as Manage tags. Never pass this through the public tag dispatcher.
function gp_app_tag_revision(): string {
  $previous=cts_tags_scope();cts_tags_select('docker');
  try{return cts_tags_revision(cts_tags_load());}
  finally{cts_tags_select($previous);}
}
// DockerMan adds library/ for official images. Keep the tag library’s own
// spelling on disk and normalise only when comparing identities.
function gp_app_tag_identity(string $image): string {
  $repo=gp_app_image_repo($image);
  if($repo===''||$repo==='sha256'||str_starts_with($repo,'sha256:'))return '';
  if(str_starts_with($repo,'docker.io/'))$repo=substr($repo,10);
  return str_contains($repo,'/')?$repo:'library/'.$repo;
}
function gp_app_tag_create(string $revision,string $name,array $members,bool $pin,?array $expectedRepos=null): void {
  require_once __DIR__.'/appdetect.php';
  $name=cts_tags_name($name);
  if(!array_is_list($members)||!$members||count($members)>500)throw new InvalidArgumentException('Choose between 1 and 500 containers.');
  $selected=[];
  foreach($members as $member){
    if(!is_string($member)||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,254}$/D',$member)||isset($selected[$member]))
      throw new InvalidArgumentException('Check your container selection.');
    $selected[$member]=true;
  }
  $previous=cts_tags_scope();cts_tags_select('docker');$lock=null;
  try{
    $file=cts_tags_path();$dir=dirname($file);
    if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Couldn’t open the tag library.');
    $lock=@fopen($file.'.lock','c');
    if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Couldn’t lock the tag library.');
    $data=cts_tags_load();
    if(!hash_equals(cts_tags_revision($data),$revision))throw new RuntimeException('Your tags have changed. Refresh and try again.',409);
    foreach($data['tags'] as $tag)if(strcasecmp($tag['name'],$name)===0)throw new InvalidArgumentException('That tag name already exists.');
    if(count($data['tags'])>=100)throw new InvalidArgumentException('You already have 100 tags. Remove a tag before adding another.');
    $current=[];
    foreach(cts_tags_current() as $row)$current[$row['name']]=gp_app_image_repo($row['repository']);
    if(array_diff_key($selected,$current))throw new InvalidArgumentException('A selected container is missing. Refresh and try again.');
    // Recheck identity before assigning tags. A reused name must not silently
    // transfer a previous container's tags to an unrelated image.
    foreach($members as $member){
      $repo=$current[$member];$expected=$expectedRepos[$member]??null;
      $saved=$data['assignments'][$member]['repository']??'';
      if(gp_app_tag_identity($repo)===''||($expectedRepos!==null&&(!is_string($expected)||gp_app_tag_identity($expected)!==gp_app_tag_identity($repo))))
        throw new RuntimeException('A selected container has changed. Refresh and try again.',409);
      if($saved!==''&&gp_app_tag_identity($saved)!==gp_app_tag_identity($repo))
        throw new RuntimeException('A selected container now uses a different image. Review its existing tags first.',409);
    }
    $id=cts_tags_new($data,$name);
    foreach($members as $member){
      $data['assignments'][$member]['repository']=$current[$member];
      $data['assignments'][$member]['display']=$member;
      $data['assignments'][$member]['tags'][]=$id;
    }
    if($pin){$data['settings']['pins'][]=$id;$data['settings']['showPins']=true;}
    cts_tags_colours($data);
    if(!cts_write_file($file,json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n"))throw new RuntimeException('Couldn’t save the tag.');
  }finally{
    if(is_resource($lock))fclose($lock);
    cts_tags_select($previous);
  }
}
// General only needs the buttons and visibility, not the Docker or VM inventory.
function gp_pin_summary(array $d): array {
  $selected=[];
  foreach($d['settings']['pins']??[] as $id)if(isset($d['tags'][$id]))$selected[]=$d['tags'][$id];
  return ['revision'=>cts_tags_revision($d),'enabled'=>!empty($d['settings']['showPins']),'selected'=>$selected,'count'=>count($d['tags'])];
}
function gp_pin_visibility(array $p): array {
  if(!is_bool($p['enabled']??null)||!is_string($p['revision']??null))throw new InvalidArgumentException('Check the quick filter setting.');
  $file=cts_tags_path();$dir=dirname($file);
  if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Couldn’t open the tag library.');
  $lock=@fopen($file.'.lock','c');
  if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Couldn’t lock the tag library.');
  try{
    $d=cts_tags_load();
    if(!hash_equals(cts_tags_revision($d),$p['revision']))throw new RuntimeException('Tags changed elsewhere. Reload the page before changing quick filters.');
    if(!empty($d['settings']['showPins'])!==$p['enabled']){
      $d['settings']['showPins']=$p['enabled'];
      if(!cts_write_file($file,json_encode($d,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n"))throw new RuntimeException('Couldn’t save quick filters.');
    }
    return gp_pin_summary($d);
  }finally{fclose($lock);}
}
function cts_tags_action(string $op,array $p): array {
 if($op==='pinVisibility')return gp_pin_visibility($p);
 $file=cts_tags_path();if(!is_dir(dirname($file)))mkdir(dirname($file),0700,true);$lock=fopen($file.'.lock','c');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Could not lock tag settings.');
 try{$d=cts_tags_load();$rows=cts_tags_current();$current=[];foreach($rows as $r){$key=$r['key']??$r['name'];$current[$key]=cts_tags_scope()==='docker'?cts_tags_repo($r['repository']):$r['repository'];$display[$key]=$r['name'];}$id=(string)($p['id']??'');
 switch($op){
   case 'addTags':
    if(!gp_master_enabled())throw new RuntimeException('GUI Plus is switched off.');
    if(($p['revision']??null)!==cts_tags_revision($d))throw new RuntimeException('Tags changed elsewhere. Refresh the page and try again.');
    $names=$p['names']??[];$ids=$p['tags']??[];$create=$p['create']??[];$remove=$p['remove']??[];
    foreach([[$names,500],[$ids,100],[$create,100],[$remove,100]] as [$values,$limit]){
      if(!is_array($values)||!array_is_list($values)||count($values)>$limit||array_filter($values,static fn($v)=>!is_string($v)))throw new InvalidArgumentException('Check the selected items and tags.');
    }
    if(!$names||(!$ids&&!$create&&!$remove))throw new InvalidArgumentException('Choose an item and at least one tag.');
    if($remove&&(cts_tags_scope()!=='shares'||count($names)!==1))throw new InvalidArgumentException('Remove tags from one share at a time.');
    foreach($names as $name){
      if(!isset($current[$name]))throw new RuntimeException('A selected item is no longer available.');
      if(cts_tags_scope()==='docker'&&isset($d['assignments'][$name])&&$d['assignments'][$name]['repository']!==$current[$name])throw new RuntimeException('The image has changed. Review the container’s tags first.');
    }
    foreach(array_merge($ids,$remove) as $tag)if(!isset($d['tags'][$tag]))throw new RuntimeException('A tag is no longer available.');
    foreach($create as $value)$ids[]=cts_tags_new($d,$value);
    if(array_intersect($ids,$remove))throw new InvalidArgumentException('Check the tags to add and remove.');
    foreach(array_unique($names) as $name){
      $a=$d['assignments'][$name]??['tags'=>[]];$a['repository']=$current[$name];
      $a['tags']=array_values(array_unique(array_merge(array_diff($a['tags'],$remove),$ids)));
      foreach($remove as $tag)$d['rejected'][$name][]=strtolower($d['tags'][$tag]['name']);
      foreach($ids as $tag)if(isset($d['rejected'][$name]))$d['rejected'][$name]=array_values(array_diff($d['rejected'][$name],[strtolower($d['tags'][$tag]['name'])]));
      $d['assignments'][$name]=$a;
    }
    break;
  case 'manage':cts_tags_manage($d,$p);break;
 case 'create':
  $id=cts_tags_new($d,(string)($p['name']??''));
  if(isset($p['nameFor'])){
   $name=(string)$p['nameFor'];if(!isset($current[$name]))throw new RuntimeException('Item not found.');
   $d['assignments'][$name]=['repository'=>$current[$name],'tags'=>array_values(array_unique(array_merge($d['assignments'][$name]['tags']??[],[$id])))];
  }
  break;
 case 'rename':
  if(!isset($d['tags'][$id]))throw new RuntimeException('Tag not found.');
  $name=cts_tags_name($p['name']??null);
  foreach($d['tags'] as $other=>$tag)if((string)$other!==$id&&strcasecmp($tag['name'],$name)===0)throw new RuntimeException('That tag name already exists.');
  $old=$d['tags'][$id]['name'];
  if(strcasecmp($old,$name)!==0){
   unset($d['tags'][$id]['autoColor']);
   foreach($d['assignments'] as $n=>$a)if(in_array($id,$a['tags'],true))$d['rejected'][$n][]=strtolower($old);
  }
  $d['tags'][$id]['name']=$name;break;
 case 'delete':if(!isset($d['tags'][$id]))throw new RuntimeException('Tag not found.');foreach($d['assignments'] as $name=>&$a){if(in_array($id,$a['tags'],true))$d['rejected'][$name][]=strtolower($d['tags'][$id]['name']);$a['tags']=array_values(array_diff($a['tags'],[$id]));}unset($a,$d['tags'][$id]);break;
 case 'pins':
  if(isset($p['revision'])){
    if($p['revision']!==cts_tags_revision($d))throw new RuntimeException('Tags changed elsewhere. Reload quick filters before saving.');
    if(!is_bool($p['showPins']??null)||!is_array($p['pins']??null)||!array_is_list($p['pins'])||count($p['pins'])>100)throw new InvalidArgumentException('Check the quick filters you’ve selected.');
    $seen=[];foreach($p['pins'] as $pin){if(!is_string($pin)||!isset($d['tags'][$pin])||isset($seen[$pin]))throw new InvalidArgumentException('Check the quick filters you’ve selected.');$seen[$pin]=true;}
  }
  $d['settings']['pins']=array_values(array_unique(array_intersect((array)($p['pins']??[]),array_keys($d['tags']))));
  $d['settings']['showPins']=!empty($p['showPins']);break;
 case 'settings':$d['settings']['autoSuggestions']=!empty($p['autoSuggestions']);break;
 case 'assign':
  $ids=array_values(array_intersect(array_slice((array)($p['tags']??[]),0,100),array_keys($d['tags'])));
  foreach(array_slice((array)($p['names']??[]),0,500) as $name){if(!isset($current[$name]))throw new RuntimeException('A selected item is no longer available.');$a=$d['assignments'][$name]??['tags'=>[]];$a['repository']=$current[$name];if(($p['mode']??'add')==='remove'){foreach($ids as $i)$d['rejected'][$name][]=strtolower($d['tags'][$i]['name']);$a['tags']=array_values(array_diff($a['tags'],$ids));}else{$a['tags']=array_values(array_unique(array_merge($a['tags'],$ids)));}$d['assignments'][$name]=$a;}break;
 case 'accept':case 'reject':
  $detail=$p['detail']??(cts_tags_scope()==='plugins'?'detailed':'general');if(!in_array($detail,['general','detailed','both'],true))throw new InvalidArgumentException('Invalid category detail.');$cats=cts_tags_categories($rows,$detail);foreach(array_slice((array)($p['selections']??[]),0,500) as $selection){$name=$selection['name']??'';if(!isset($current[$name]))continue;foreach(array_intersect((array)($selection['tags']??[]),$cats[$name]??[]) as $tag){if($op==='reject')$d['rejected'][$name][]=strtolower($tag);else{$tagId=cts_tags_new($d,$tag);$d['rejected'][$name]=array_values(array_diff($d['rejected'][$name]??[],[strtolower($tag)]));$a=$d['assignments'][$name]??['tags'=>[]];$a['repository']=$current[$name];$a['tags']=array_values(array_unique(array_merge($a['tags'],[$tagId])));$d['assignments'][$name]=$a;}}}break;
 case 'restore':$from=(string)($p['from']??'');$to=(string)($p['to']??'');$valid=false;foreach(cts_tags_state()['restoreSuggestions'] as $r)if($r['from']===$from&&$r['to']===$to)$valid=true;if(!$valid)throw new RuntimeException('This repository match is no longer unique.');$d['assignments'][$to]=$d['assignments'][$from];unset($d['assignments'][$from]);break;
 case 'cleanup':foreach((array)($p['names']??[]) as $name)if(!isset($current[$name]))unset($d['assignments'][$name],$d['rejected'][$name]);break;
 default:throw new InvalidArgumentException('Unknown tag action.');
 }
 if(in_array($op,['create','rename'],true)&&(isset($p['choice'])||isset($p['color']))){
   $choice=$p['choice']??$p['color'];
   if(!cts_tags_valid_choice($choice))throw new InvalidArgumentException('Invalid tag colour.');
   if($choice==='auto'&&($d['tags'][$id]['choice']??null)!=='auto')unset($d['tags'][$id]['autoColor']);
   $d['tags'][$id]['choice']=$choice;
 }
 cts_tags_colours($d);
 foreach($d['rejected'] as &$values)$values=array_values(array_unique($values));unset($values);
 foreach($d['assignments'] as $key=>&$a)if(isset($display[$key]))$a['display']=$display[$key];unset($a);
 if(isset($d['settings']['pins']))$d['settings']['pins']=array_values(array_intersect($d['settings']['pins'],array_keys($d['tags'])));
 if(!cts_write_file($file,json_encode($d,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n"))throw new RuntimeException('Could not save tags.');
 }finally{flock($lock,LOCK_UN);fclose($lock);}return cts_tags_state(true);
}

// List filters never need category suggestions, icons or restoration candidates.
function gp_display_tags(): array {
  $data=cts_tags_load();$rows=[];
  if(cts_tags_scope()==='docker'&&!getenv('CTS_TAGS_CONTAINERS')){
    require_once __DIR__.'/inventory.php';
    $current=[];foreach(gp_container_summaries() as $name=>$_)$current[]=['name'=>(string)$name];
  }else $current=cts_tags_current();
  foreach($current as $item){
    $key=$item['key']??$item['name'];
    $ids=array_values(array_filter($data['assignments'][$key]['tags']??[],fn($id)=>isset($data['tags'][$id])));
    $rows[]=['name'=>$item['name'],'key'=>$key,'tags'=>$ids];
  }
  return ['tags'=>array_values($data['tags']),'containers'=>$rows,'settings'=>$data['settings']];
}
