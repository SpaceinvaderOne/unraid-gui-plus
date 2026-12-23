<?php
require_once __DIR__.'/shareusage.php';
// Serialise array transitions with final publication. Do not wait on the scan
// lock until the worker has been told to let go of its mount descriptors.
function gp_usage_transition(bool $stop): void {
  if($stop&&!touch(gp_usage_control()))throw new RuntimeException('Cannot pause storage work.');
  $gate=gp_usage_lock('gate',true);
  try{
    gp_usage_write(gp_control_dir().'/accounting-epoch',['id'=>bin2hex(random_bytes(16))]);
    if(!$stop&&file_exists(gp_usage_control())&&!unlink(gp_usage_control()))throw new RuntimeException('Cannot resume storage work.');
  }finally{fclose($gate);}
  if($stop){
    $end=hrtime(true)+8000000000;
    do{try{$lock=gp_usage_lock('lock');return;}catch(RuntimeException $e){usleep(100000);}}while(hrtime(true)<$end);
    throw new RuntimeException('Storage worker is still stopping.');
  }
}
// A scheduled invocation and a periodic tick may arrive together. Claim each
// local wall-clock slot once, including the repeated hour at the end of DST.
function gp_usage_dispatch(array &$s,array $p,int $now,string $action,string $reason): ?array {
  $slot=gp_usage_local_time($now)->format('Y-m-d H:i');$revision=hash('sha256',json_encode($p));
  if(($s['revision']??'')!==$revision){unset($s['retryDue']);$s['revision']=$revision;}
  if(gp_usage_due($p,$now)&&($s['slot']??null)!==$slot){$s['slot']=$slot;$s['retryDue']=$now;}
  if(isset($s['retryDue'])){
    $due=$s['retryDue'];
    if($now<$due||$now-$due>=3600){unset($s['retryDue']);$s['reason']='The scheduled calculation missed its one hour window.';return null;}
    if($reason!==''){$s['reason']=$reason;$s['lastAttempt']=$now;return null;}
    unset($s['retryDue']);return ['scheduled',$due];
  }
  if($action==='tick'&&$p['auto']&&$reason===''&&($now-($s['lastTick']??0)>=$p['interval']*60-15||($s['lastTick']??0)>$now))return ['auto',0];
  return null;
}
function gp_usage_controller(string $action): void {
  gp_usage_ready();
  if($action==='stop'){gp_usage_transition(true);return;}
  if($action==='remove'){gp_usage_cron_remove();return;}
  if($action==='install'||$action==='started'){
    if($action==='started')gp_usage_transition(false);
    gp_usage_cron_sync();
  }
  if(!gp_master_enabled()||!gp_usage_started()||file_exists(gp_usage_control()))return;
  $pLock=gp_usage_policy_lock();$policy=gp_usage_policy();fclose($pLock);
  $gate=gp_usage_lock('gate',true);
  try{
    if(gp_usage_state()['running']){
      if(gp_usage_due($policy,time()))gp_usage_write(gp_usage_work().'/pending.json',['due'=>time(),'revision'=>hash('sha256',json_encode($policy))]);
      return;
    }
    $lock=gp_usage_lock('lock');$s=gp_usage_read(gp_usage_meta());$now=time();$reason=gp_usage_blocked();
    [$names,$inv]=gp_usage_inventory();$roots=gp_usage_guard_roots($inv);$epoch=gp_usage_epoch();
    if(str_contains($reason,'Mover'))gp_usage_moving($s,$names);
    if(!$names||!$roots||in_array(false,array_column($roots,'mounted'),true))$reason='Waiting for mounted storage.';
    if(!$reason){
      if(($s['epoch']??null)!==$epoch){
        unset($s['verified'],$s['activity'],$s['settled'],$s['retryDue'],$s['present']);$s['epoch']=$epoch;
        $cache=gp_usage_read(gp_usage_file());
        foreach($cache as &$slots)foreach($slots as &$r)$r['historical']=true;
        if($cache)gp_usage_write(gp_usage_file(),$cache);
      }
      gp_usage_restore($roots,$s,$epoch);
    }else $s['reason']=$reason;
    if($action==='import-legacy'){
      if($reason||empty($s['target'])||!empty($s['hasSnapshot'])||is_file(gp_usage_file()))throw new RuntimeException('Import requires an empty, verified measurement store.');
      $path=dirname(cts_paths()['config']).'/share-usage.json';
      if(is_link($path)||!is_file($path)||filesize($path)>8388608)throw new RuntimeException('Cannot import the earlier measurements.');
      $old=gp_usage_validate_cache(json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR),time());$cache=[];
      foreach($names as $name)foreach($roots as $key=>$r)if(($old[$name][$key]['identity']??null)===$r['identity'])
        $cache[$name][$key]=['historical'=>true,'spaceStale'=>true,'sizeStale'=>true]+$old[$name][$key];
      if(!$cache)throw new RuntimeException('No matching measurements.');
      $s['unsaved']=true;gp_usage_checkpoint($roots,$s,$cache,$epoch,true);
      if($s['unsaved'])throw new RuntimeException('Cannot verify imported measurements.');
      gp_usage_write(gp_usage_file(),$cache);
    }
    $pending=gp_usage_read(gp_usage_work().'/pending.json');
    if(isset($pending['due'])&&$pending['revision']===hash('sha256',json_encode($policy))&&gp_usage_due($policy,$pending['due'])){
      $slot=gp_usage_local_time($pending['due'])->format('Y-m-d H:i');
      if(($s['slot']??'')!==$slot){$s['slot']=$slot;$s['retryDue']=$pending['due'];$s['revision']=$pending['revision'];}
      gp_usage_write(gp_usage_work().'/pending.json',[]);
    }
    $run=in_array($action,['tick','scheduled'],true)?gp_usage_dispatch($s,$policy,$now,$action,$reason):null;
    if($run){
      [$source,$due]=$run;$job=gp_usage_newjob($source,$source==='auto'?'auto':'both');$job['due']=$due;
      gp_usage_write(gp_usage_work().'/job.json',$job);
    }
    if($s!==gp_usage_read(gp_usage_meta()))gp_usage_save_state($s);
  }finally{if(isset($lock))fclose($lock);fclose($gate);}
  if(isset($job))gp_usage_job($job['token']);
}
