<?php
/* GUI Plus share summaries, assembled from cached observations only. GPL-3.0. */
require_once __DIR__.'/discovery.php';

function gp_usage_summary(array $cache,array $names,array $roots): array {
  $out=[];$now=time();
  foreach($names as $name){
    $u=['locations'=>[],'absent'=>[]];
    foreach(['space','size'] as $field){
      $u[$field]=$u[$field.'At']=$u[$field.'Oldest']=$u[$field.'Fresh']=null;
      $u[$field.'Partial']=!$roots;
      $u[$field.'Refresh']=false;
    }
    $overflow=[];
    foreach($roots as $root=>$meta){
      $record=$cache[$name][$root]??[];
      if(!is_array($record)||!isset($meta['identity'])||($record['identity']??null)!==$meta['identity'])$record=[];
      $absent=!empty($record['absent']);
      $mounted=!empty($meta['mounted']);
      $loc=['name'=>(string)$root,'mounted'=>$mounted];
      if(!empty($record['hidden']))$loc['hidden']=true;
      if(!empty($record['historical']))$loc['historical']=true;
      if(!empty($record['dirtySince']))$loc['dirtySince']=$record['dirtySince'];
      $loc['method']=in_array($record['method']??null,['du','zfs','absent'],true)?$record['method']:'';
      foreach(['space','size'] as $field){
        $held=$field==='size'&&isset($record['beforeMove']);
        $metric=$held?$record['beforeMove']:$record;
        $at=$metric[$field.'At']??null;$n=$metric[$field]??null;
        $valid=is_int($n)&&$n>=0&&is_int($at)&&$at>0&&$at<=$now&&($held||!$absent||$n===0);
        // Disk activity can recommend another check without invalidating a
        // measured value, including a confirmed absence. Failures stay partial.
        $stale=$held||!$mounted||!$valid||($record[$field.'Stale']??!empty($record['stale']));
        $refresh=$valid&&($record[$field.'Refresh']??(!empty($loc['historical'])||!empty($loc['dirtySince'])));
        // The walk could not reach every child dataset, so the size is too low.
        $loc[$field.'Stale']=$stale||($field==='size'&&!empty($record['hidden']));
        $loc[$field.'Refresh']=$refresh;
        if($refresh)$u[$field.'Refresh']=true;
        if($loc[$field.'Stale'])$u[$field.'Partial']=true;
        if(!$valid||($absent&&$stale&&!$held))continue;
        // A former directory can contribute to the historical total, not
        // to a current absence or an addressable folder.
        if(!$held||!$absent){$loc[$field]=$n;$loc[$field.'At']=$at;}
        if(isset($overflow[$field]))continue;
        if(($u[$field]??0)>PHP_INT_MAX-$n){
          $overflow[$field]=$u[$field.'Partial']=true;
          $u[$field]=$u[$field.'Fresh']=$u[$field.'At']=$u[$field.'Oldest']=null;
          continue;
        }
        $u[$field]=($u[$field]??0)+$n;
        if(!$loc[$field.'Stale']&&!$refresh)$u[$field.'Fresh']=($u[$field.'Fresh']??0)+$n;
        $u[$field.'At']=max($u[$field.'At']??0,$at);
        $u[$field.'Oldest']=min($u[$field.'Oldest']??$at,$at);
      }
      if(!$record){$u['missing'][]=(string)$root;continue;}
      $loc['stale']=$loc['spaceStale']||$loc['sizeStale'];
      if($absent){
        $u[$loc['stale']?'staleAbsent':'absent'][]=(string)$root;
        if(isset($loc['spaceAt'])||isset($loc['sizeAt']))$u['absentAt'][$root]=array_intersect_key($loc,['spaceAt'=>1,'sizeAt'=>1,'spaceRefresh'=>1,'sizeRefresh'=>1]);
        continue;
      }
      $loc['snapshots']=is_int($record['snapshots']??null)&&$record['snapshots']>=0&&$record['snapshots']<=($loc['space']??-1)?$record['snapshots']:null;
      if($mounted)$loc['url']=gp_folder_url('/mnt/'.$root.'/'.$name);
      $u['locations'][]=$loc;
    }
    // Native Compute supplies one independent total. It never clears a dirty location.
    $native=$roots?gp_cached_share_size((string)$name,getenv('GP_USAGE_STATE')?:'/var/local/emhttp',$roots):null;
    // Compute skips paths it can't see. Never replace a known contribution
    // with a lower total after a hidden or disappearing mount.
    if($native)foreach($u['locations'] as $loc){
      if(!isset($native['seen'][$loc['name']])){$native=null;break;}
    }
    if($native&&$native['calculated']>($u['sizeAt']??0)){
      $u['size']=$native['size'];$u['sizeAt']=$u['sizeOldest']=$native['calculated'];$u['native']=true;
    }
    $u['partial']=$u['spacePartial']||$u['sizePartial'];
    $out[$name]=$u;
  }
  return $out;
}
