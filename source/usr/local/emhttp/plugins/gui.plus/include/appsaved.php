<?php
/* Saved links only. No template lookup, environment inspection or suggestions. */
require_once __DIR__.'/appstore.php';
require_once __DIR__.'/appdetect.php';
require_once __DIR__.'/inventory.php';
function gp_saved_links(?callable $inventory=null): array {
  if(!gp_master_enabled())return [];
  $store=gp_app_store_load(dirname(cts_paths()['config']).'/docker-relationships.json');
  if(!$store['saved'])return [];
  $rows=($inventory??'gp_container_summaries')();$nodes=[];$ids=[];
  foreach($rows as $name=>$row){
    $id=$row['Id']??'';$repo=gp_app_image_repo($row['Image']??'');
    if(!gp_app_store_hash($id)||!gp_app_store_name((string)$name)||isset($ids[$id]))throw new RuntimeException();
    $nodes[$name]=['id'=>$id,'name'=>(string)$name,'repo'=>$repo];$ids[$id]=(string)$name;
  }
  [$view]=gp_app_store_view($store,$nodes,$ids,[]);$edges=[];
  foreach($view['links'] as $link)if($link['source']==='manual')$edges[]=['from'=>$link['from'],'to'=>$link['to']];
  return $edges;
}
