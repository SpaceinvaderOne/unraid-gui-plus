<?php
/* Saved links only. No template lookup, environment inspection or suggestions. */
require_once __DIR__.'/appstore.php';
require_once __DIR__.'/appdetect.php';
require_once __DIR__.'/inventory.php';
function gp_saved_image(string $id): ?string {
  if(!gp_app_store_hash($id))return null;
  try{return cts_explore_engine('containers/'.$id.'/json')['Config']['Image']??null;}catch(Throwable $e){return null;}
}
function gp_saved_links(?callable $inventory=null,?callable $reference=null): array {
  if(!gp_master_enabled())return [];
  $store=gp_app_store_load(dirname(cts_paths()['config']).'/docker-relationships.json');
  if(!$store['saved'])return [];
  $rows=($inventory??'gp_container_summaries')();$nodes=[];$ids=[];$linked=[];
  foreach($store['saved'] as $link)foreach(['from','to'] as $end)$linked['id:'.$link[$end]['id']]=$linked['name:'.$link[$end]['name']]=true;
  foreach($rows as $name=>$row){
    // Docker lists a bare image ID once a tag has moved to a newer image. The
    // container ID still identifies the saved link, so read its own reference.
    $id=$row['Id']??'';$image=$row['Image']??'';
    if((isset($linked['id:'.$id])||isset($linked['name:'.$name]))&&preg_match('/^(?:sha256:)?[a-f0-9]{12,64}$/D',$image))$image=($reference??'gp_saved_image')($id)??$image;
    $repo=gp_app_image_repo($image);
    if(!gp_app_store_hash($id)||!gp_app_store_name((string)$name)||isset($ids[$id]))throw new RuntimeException();
    $nodes[$name]=['id'=>$id,'name'=>(string)$name,'repo'=>$repo];$ids[$id]=(string)$name;
  }
  [$view]=gp_app_store_view($store,$nodes,$ids,[]);$edges=[];
  foreach($view['links'] as $link)if($link['source']==='manual')$edges[]=['from'=>$link['from'],'to'=>$link['to']];
  return $edges;
}
