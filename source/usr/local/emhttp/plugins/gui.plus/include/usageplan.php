<?php
/* GUI Plus: RAM-only change hints for physical share locations. GPL-3.0. */

// Only kernel metadata. No path or existence checks on the mounted filesystem.
function gp_usage_sample(array $root, ?callable $read=null): ?array {
  if(empty($root['mounted'])||empty($root['identity']))return null;
  $read??=static fn($path)=>@file_get_contents($path);
  $boot=trim((string)$read('/proc/sys/kernel/random/boot_id'));
  // XFS on an encrypted array disk uses the mounted mapper, not the
  // underlying whole drive. A virtual filesystem device (major 0) has no
  // block stats. Only use a verified, complete set of backing members there.
  $dev=$root['dev']??'';
  if($boot===''||!is_string($dev)||!preg_match('/^(0|[1-9][0-9]{0,6}):[0-9]{1,7}$/D',$dev))return null;
  $devices=[$dev];
  if(!empty($root['zfs'])||str_starts_with($dev,'0:')){
    $devices=$root['devices']??[];
    if(!is_array($devices)||!$devices||count($devices)!==($root['memberCount']??0))return null;
  }
  $writes=[];
  foreach($devices as $dev){
    if(!is_string($dev)||isset($writes[$dev])||!preg_match('/^[1-9][0-9]{0,6}:[0-9]{1,7}$/D',$dev))return null;
    $fields=preg_split('/\s+/',trim((string)$read('/sys/dev/block/'.$dev.'/stat')));
    // Linux block stats: completed writes, sectors written, completed discards
    // and sectors discarded. Ignore reads, queue length, timers and flushes.
    if(!in_array(count($fields),[11,15,17],true))return null;
    foreach($fields as $value){
      if(!ctype_digit($value)||strlen($value)>19||(strlen($value)===19&&strcmp($value,(string)PHP_INT_MAX)>0))return null;
    }
    $writes[$dev]=array_map(static fn($i)=>(int)$fields[$i],count($fields)===11?[4,6]:[4,6,11,13]);
  }
  ksort($writes);
  return ['id'=>hash('sha256',serialize([$boot,$root['identity'],$root['generation']??$root['mountId']??null,$root['dev']??null,array_keys($writes)])),'writes'=>$writes];
}

// Compare only non-null fingerprints, using a fresh inventory at both ends.
function gp_usage_fingerprint(array $root, ?callable $read=null): ?string {
  $sample=gp_usage_sample($root,$read);
  return $sample===null?null:hash('sha256',serialize($sample));
}

// Compare to the last poll. A counter reset cannot be interpreted as a write.
function gp_usage_activity(?array $before, ?array $after): string {
  if(empty($before['id'])||$before['id']!==($after['id']??null)||!is_array($before['writes']??null)||
     !is_array($after['writes']??null)||!$after['writes']||array_keys($before['writes'])!==array_keys($after['writes']))return 'unknown';
  $changed=false;
  foreach($after['writes'] as $dev=>$row){
    $old=$before['writes'][$dev]??[];
    if(!is_array($row)||!is_array($old)||!in_array(count($row),[2,4],true)||array_keys($old)!==array_keys($row))return 'unknown';
    foreach($row as $i=>$value){
      if(!is_int($value)||!is_int($old[$i])||$old[$i]<0||$value<$old[$i])return 'unknown';
      if($value>$old[$i])$changed=true;
    }
  }
  return $changed?'written':'quiet';
}

// Called once per eligible tick under the job gate. The caller handles the
// independent ZFS dataset batch and clears dirty pairs on successful commit.
function gp_usage_plan(array $names,array $roots,array $cache,array &$state,array $policy,int $now): array {
  $interval=max(1,(int)($policy['interval']??5))*60;
  $quiet=max(0,(int)($policy['quiet']??15))*60;
  $dirty=$state['dirty']??[];$old=$state['activity']??[];
  $present=$state['present']??[];
  $state['activity']=[];$state['dirty']=[];$state['present']=[];
  $best=null;$rank=null;
  foreach($roots as $key=>$root){
    $prior=$old[$key]??[];
    $sample=gp_usage_sample($root,($policy['readStat']??null) instanceof Closure?$policy['readStat']:null);
    $elapsed=$now-($prior['at']??0);
    $gap=$elapsed<0||$elapsed>max(600,2*$interval)+60;
    $activity=$gap?'unknown':gp_usage_activity($prior['sample']??null,$sample);
    $last=$activity==='quiet'?($prior['last']??$now):$now;
    // Initial samples, missing counters and remounts establish no safe
    // baseline for automatic walks. Wait for an observed write or a full job.
    $armed=$activity==='written'||($activity==='quiet'&&!empty($prior['armed']));
    $ready=$armed&&$activity==='quiet'&&$now-$last>=$quiet&&($root['awake']??false)===true;
    $retry=[];
    $presence=$activity==='unknown'?[]:($prior['presence']??[]);
    foreach($names as $name){
      if($name==='system'||isset($root['datasets'][$name]))continue;
      $record=$cache[$name][$key]??null;
      $known=$record&&($record['identity']??null)===($root['identity']??null);
      $since=$dirty[$key][$name]??null;
      if($activity==='written'||($armed&&!$known))$since??=$now;
      if($since===null)continue;
      $state['dirty'][$key][$name]=$since;
      // A previous zero does not justify a directory walk. First verify that
      // this directory now exists; a later write invalidates that observation.
      if($known&&!empty($record['absent'])){
        if($activity!=='quiet'||empty($present[$key][$name]))continue;
        $state['present'][$key][$name]=true;
      }
      $attempt=$prior['retry'][$name]??null;
      if($attempt&&$attempt['at']<=$now&&$attempt['at']>=$since)$retry[$name]=$attempt;
      else $attempt=null;
      if(!$ready||($attempt&&$attempt['next']>$now))continue;
      // Oldest waiting location first. At equal ages, known data beats
      // absences. Retry goes to the back even when many other disks are busy.
      $score=[$attempt['at']??$since,(int)(!$known||!empty($record['absent'])),(int)($record['spaceAt']??0)];
      if($rank===null||$score<$rank){$rank=$score;$best=[(string)$key,(string)$name];}
    }
    $state['activity'][$key]=['sample'=>$sample,'at'=>$now,'last'=>$last,'armed'=>$armed,'ready'=>$ready,'retry'=>$retry,'presence'=>$presence];
  }
  if(!$best)return [];
  [$key,$name]=$best;
  $attempts=&$state['activity'][$key]['retry'];
  $level=min(6,1+($attempts[$name]['level']??0));
  $attempts[$name]=['at'=>$now,'level'=>$level,'next'=>$now+min(21600,max(300,$interval)*(1<<($level-1)))];
  return [$best];
}

// Called after gp_usage_plan for this exact tick. Probe only top-level names.
// One eligible root per tick, oldest probe first; rotate names within a root
// so a failing item cannot indefinitely hold up the rest of a large library.
function gp_usage_presence_plan(array $names,array $roots,array $cache,array &$state,array $policy,int $now): array {
  if(($state['presenceAt']??null)===$now)return [];
  $best=null;$rank=null;$batch=[];
  foreach($roots as $key=>$root){
    $activity=$state['activity'][$key]??[];
    if(empty($root['mounted'])||($root['awake']??null)!==true||empty($activity['ready'])||
       empty($activity['armed'])||($activity['at']??null)!==$now||empty($activity['sample']))continue;
    $presence=$activity['presence']??[];
    if(($presence['at']??-1)>=$now)continue;
    $candidates=[];
    foreach($names as $name){
      if($name==='system'||isset($root['datasets'][$name])||!isset($state['dirty'][$key][$name])||!empty($state['present'][$key][$name]))continue;
      $record=$cache[$name][$key]??[];
      if(!empty($record['absent'])&&($record['identity']??null)===$root['identity'])$candidates[]=(string)$name;
    }
    if(!$candidates)continue;
    $score=$presence['at']??0;
    if($rank!==null&&$rank<=$score)continue;
    $rank=$score;$best=$key;
    sort($candidates,SORT_STRING);
    $offset=0;
    if(isset($presence['end']))foreach($candidates as $i=>$candidate){
      if(strcmp($candidate,$presence['end'])>0){$offset=$i;break;}
    }
    $batch=array_slice($candidates,$offset,128);
  }
  if(!$batch)return [];
  $state['presenceAt']=$now;
  $state['activity'][$best]['presence']=['at'=>$now,'end'=>end($batch)];
  return [$best=>$batch];
}

// Only after a successful all-location scan. Ignore pre-scan hints, including
// stale absence probes. A real counter increase across the scan starts a new
// quiet period. Missing counters or a reset never count as observed writes.
function gp_usage_rebaseline(array $names,array $roots,array $cache,array &$state,array $before,int $now,?callable $read=null): void {
  $state['activity']=[];$state['dirty']=[];$state['present']=[];unset($state['presenceAt']);
  foreach($roots as $key=>$root){
    $sample=gp_usage_sample($root,$read);
    $written=gp_usage_activity($before[$key]??null,$sample)==='written';
    $state['activity'][$key]=['sample'=>$sample,'at'=>$now,'last'=>$now,'armed'=>$written,'ready'=>false,'retry'=>[],'presence'=>[]];
    if(!$written)continue;
    foreach($names as $name){
      if($name==='system'||isset($root['datasets'][$name]))continue;
      if(($cache[$name][$key]['identity']??null)===$root['identity'])$state['dirty'][$key][$name]=$now;
    }
  }
}
