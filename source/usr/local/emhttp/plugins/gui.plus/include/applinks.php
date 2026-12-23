<?php
/* Local application links. The browser submits names, never template fields. */
require_once __DIR__.'/dockertags.php';
require_once __DIR__.'/appstore.php';
function gp_app_validate_request(array $payload): void {
  $fields=match($payload['action']??null){
    'read'=>['action'],
    'save'=>['action','revision','focus','depends','usedBy','dismiss','restore','remove'],
    'tag'=>['action','revision','tagRevision','focus','name','members','pin'],
    default=>throw new InvalidArgumentException('Unknown relationship action.')
  };
  if(count($payload)!==count($fields)||array_diff($fields,array_keys($payload)))throw new InvalidArgumentException('Check your selection and try again.');
  foreach($payload as $key=>$value){
    if(in_array($key,['members','depends','usedBy','dismiss','restore','remove'],true)){
      if(!is_array($value)||!array_is_list($value)||count($value)>500)throw new InvalidArgumentException('Check your selection and try again.');
      foreach($value as $name)if(!is_string($name)||$name===''||strlen($name)>255)throw new InvalidArgumentException('Invalid selection.');
      if(count($value)!==count(array_unique($value)))throw new InvalidArgumentException('Select each item once.');
    }elseif($key==='pin'?!is_bool($value):(!is_string($value)||$value===''||strlen($value)>255))throw new InvalidArgumentException('Check the relationship details.');
  }
}
function gp_app_action(array $payload,array $inventory): array {
  gp_app_validate_request($payload);
  if(!gp_master_enabled())throw new RuntimeException('GUI Plus is off.',403);
  if(empty($inventory['nodes']))throw new RuntimeException('Docker information is unavailable.',503);
  $action=$payload['action'];$focus=$payload['focus']??'';
  if($action!=='read'&&!isset($inventory['nodes'][$focus]))throw new RuntimeException('Refresh the container list.',409);
  gp_private_dir(cts_paths()['work']);
  $lock=fopen(cts_paths()['work'].'/app-action.lock','ce');
  if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Couldn’t lock application relationships.');
  try{
    $args=$payload;unset($args['action']);
    $state=gp_app_store($inventory,$action==='save'?$args:null);
    $extra=[];
    if($action==='tag'){
      if(!hash_equals($state['revision'],$payload['revision']))throw new RuntimeException('Relationships changed. Refresh before creating a tag.',409);
      $allowed=[$focus=>true];
      foreach($state['links'] as $link){
        if(!in_array($link['source'],['manual','confirmed'],true))continue;
        if($link['from']===$focus)$allowed[$link['to']]=true;
        if($link['to']===$focus)$allowed[$link['from']]=true;
      }
      if(!in_array($focus,$payload['members'],true))throw new InvalidArgumentException('Include the selected container.');
      foreach($payload['members'] as $member)if(!isset($allowed[$member],$inventory['nodes'][$member]))throw new InvalidArgumentException('Only include containers with a saved relationship.');
      $repos=[];foreach($payload['members'] as $member)$repos[$member]=$inventory['nodes'][$member]['repo'];
      $name=trim($payload['name']);gp_app_tag_create($payload['tagRevision'],$name,$payload['members'],$payload['pin'],$repos);
      $extra['tagName']=$name;$extra['tagColor']='neutral';
      foreach(cts_tags_load()['tags'] as $tag)if($tag['name']===$name)$extra['tagColor']=$tag['color']??'neutral';
    }
    $public=array_flip(['from','to','id','source','kind','port','via']);
    return ['links'=>array_map(static fn($row)=>array_intersect_key($row,$public),$state['links']),
      'revision'=>$state['revision'],'tagRevision'=>gp_app_tag_revision()]+$extra;
  }finally{fclose($lock);}
}
