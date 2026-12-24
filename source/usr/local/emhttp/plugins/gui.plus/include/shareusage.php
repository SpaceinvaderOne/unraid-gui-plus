<?php
/* GUI Plus storage accounting. Only the CLI job probes mounted shares. GPL-3.0. */
require_once __DIR__.'/discovery.php';
function gp_usage_work(): string {return cts_paths()['work'].'/share-usage';}
foreach(['usageguard','usageplan','usagesummary','usageio','usagepolicy'] as $module)require_once __DIR__.'/'.$module.'.php';
function gp_usage_file(): string {return gp_usage_work().'/measurements.json';}
function gp_usage_name(string $name): bool {return $name!==''&&strlen($name)<=255&&!in_array($name,['.','..','.zfs'],true)&&!preg_match('~[/\x00-\x1f]~',$name);}
function gp_usage_read(string $file): array {
  $data=json_decode((string)@file_get_contents($file),true);
  return is_array($data)?$data:[];
}
function gp_usage_write(string $path,array $data): void {
  if(!cts_write_file($path,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)))throw new RuntimeException('Could not save storage results.');
}
function gp_usage_inventory(): array {
  $base=getenv('GP_USAGE_STATE')?:'/var/local/emhttp';
  $shares=@parse_ini_file($base.'/shares.ini',true)?:[];
  $disks=@parse_ini_file($base.'/disks.ini',true)?:[];
  $roots=[];$names=[];
  foreach($shares as $key=>$row){
    $name=(string)($row['name']??$key);
    if($name!==''&&!in_array($name,['.','..','.zfs'],true)&&!preg_match('~[/\x00-\x1f]~',$name))$names[]=$name;
  }
  foreach($disks as $key=>$d){
    $name=(string)($d['name']??$key);
    if(!in_array($d['type']??'',['Data','Cache'],true)||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D',$name))continue;
    if(gp_usage_no_storage($d))continue;
    if(gp_usage_excluded($d))continue;
    $roots[$name]=['mounted'=>($d['fsStatus']??'')==='Mounted','zfs'=>str_ends_with($d['fsType']??'','zfs'),
      'identity'=>hash('sha256',implode('|',[$name,$d['type'],$d['id']??'',$d['fsType']??'']))];
  }
  return [$names,$roots];
}
function gp_usage_merge(array $old,array $result,int $time): array {
  if(!empty($result['absent']))return ['absent'=>true,'space'=>0,'size'=>0,'spaceAt'=>$time,'sizeAt'=>$time,'method'=>'absent'];
  if(($result['method']??'')==='skipped')return $old;
  if(!empty($old['absent'])||($old['method']??'')!==$result['method']||isset($result['guid'],$old['guid'])&&$old['guid']!==$result['guid'])$old=[];
  if(isset($result['guid'],$old['size'])&&!isset($old['guid'])&&!isset($result['size']))$old['sizeStale']=true;
  foreach(['space','size'] as $field){
    if(!isset($result[$field]))continue;
    if(!is_int($result[$field])||$result[$field]<0)throw new UnexpectedValueException('Invalid storage measurement.');
    $old[$field]=$result[$field];$old[$field.'At']=$time;$old[$field.'Stale']=false;
  }
  unset($old['historical'],$old['dirtySince']);
  $old['stale']=!empty($old['sizeStale'])||!empty($old['spaceStale']);
  $old['absent']=false;$old['method']=$result['method'];$old['snapshots']=$result['snapshots']??null;
  if(isset($result['guid']))$old['guid']=$result['guid'];
  // Space includes child datasets that a file walk cannot reach. Only a new
  // walk can show that the size is complete again.
  if(!empty($result['hidden']))$old['hidden']=true;elseif(isset($result['size']))unset($old['hidden']);
  return $old;
}
function gp_usage_all(): array {
  [$names,$roots]=gp_usage_inventory();$state=gp_usage_read(gp_usage_meta());$cache=gp_usage_read(gp_usage_file());
  $started=gp_usage_started()&&!file_exists(gp_usage_control());
  $oldEpoch=($state['epoch']??'')!==gp_usage_epoch();
  $mounts=gp_usage_guard_mounts(getenv('GP_USAGE_STATE')?getenv('GP_USAGE_STATE').'/mountinfo':'/proc/self/mountinfo');
  // A write counter identifies a device, not a share. Only a verified change
  // of location, failed check or transfer invalidates a complete measurement.
  foreach($cache as $name=>&$slots)foreach($slots as $key=>&$slot){
    if(isset($state['dirty'][$key][$name]))$slot['dirtySince']=$state['dirty'][$key][$name];
    if($oldEpoch)$slot['historical']=true;
    $path='/mnt/'.$key.'/'.$name;
    $dataset=($slot['method']??'')==='zfs';
    $mountChanged=$mounts&&($dataset?($mounts[$path]['source']??null)!==$key.'/'.$name:array_key_exists($path,$mounts));
    $failure=$state['failed'][$key][$name]??null;
    $invalid=$mountChanged||!$started||isset($state['moving'][$name])||isset($state['invalid'][$key][$name])||
      (!empty($slot['absent'])&&!empty($state['present'][$key][$name]));
    if($invalid||$failure){
      if($invalid||$failure!=='size')$slot['spaceStale']=true;
      if($invalid||$failure!=='zfs')$slot['sizeStale']=true;
    }
  }
  unset($slot,$slots);
  $summary=gp_usage_summary($cache,$names,$roots);
  // Any pool can hold part of a share, so totals without it are incomplete.
  if($skipped=gp_usage_unmeasured())foreach($summary as &$u){
    $u['missing']=array_merge($u['missing']??[],$skipped);
    $u['spacePartial']=$u['sizePartial']=$u['partial']=true;
  }
  return $summary;
}
function gp_usage_state(): array {
  $dir=gp_usage_work();$job=gp_usage_read($dir.'/job.json');
  if(!empty($job['running'])&&time()-($job['started']??0)>10){
    $lock=@fopen($dir.'/lock','r');
    if(!$lock||flock($lock,LOCK_EX|LOCK_NB)){$job['running']=false;$job['message']='Calculation interrupted. Previous results retained.';}
    if($lock)fclose($lock);
  }
  return $job+['running'=>false,'total'=>0,'done'=>0,'message'=>''];
}
function gp_usage_status(): array {
  $s=gp_usage_read(gp_usage_meta());$cache=gp_usage_read(gp_usage_file());
  $refresh=[];$queue=[];$policy=gp_usage_policy($damaged);$auto=$policy['auto']&&gp_master_enabled();
  foreach($s['dirty']??[] as $key=>$names)foreach($names as $name=>$_){
    if(!empty($cache[$name][$key]['absent'])&&empty($s['present'][$key][$name]))continue;
    $refresh[$name]=true;
    if(!empty($s['activity'][$key]['armed']))$queue[$name]=true;
  }
  $pending=$queue+($s['moving']??[]);
  $manual=isset($pending['system'])?['system'=>true]:[];
  foreach($cache as $name=>$slots)foreach($slots as $row)if(isset($row['beforeMove'])){$manual[$name]=true;break;}
  unset($pending['system']);
  $sleeping=0;
  foreach(gp_usage_guard_ini('disks.ini') as $row)if(in_array($row['type']??'',['Data','Cache'],true)&&($row['spundown']??'')==='1')$sleeping++;
  $reason=gp_usage_started()?($s['reason']??''):'Waiting for the array to start.';
  if($damaged)$reason='The saved schedule couldn’t be read, so automatic calculations are off. Choose your schedule again and apply it.';
  elseif($reason===''&&($skipped=gp_usage_unmeasured()))$reason='Not measured (unsupported or unmountable file system): '.implode(', ',$skipped).'.';
  return ['lastFull'=>$s['lastFull']??null,'lastDuration'=>$s['lastDuration']??null,'lastAttempt'=>$s['lastAttempt']??null,
    'lastTick'=>$s['lastTick']??null,'auto'=>$auto,'next'=>gp_usage_policy_state($policy)['next'],'sleeping'=>$sleeping,
    'storage'=>$s['storage']??'Memory only','failed'=>array_sum(array_map('count',$s['failed']??[])),
    'reason'=>$reason,
    'waiting'=>$auto?count($pending):0,'manual'=>count($manual),'refresh'=>count($refresh),'generation'=>$s['generation']??''];
}
function gp_usage_request(string $action,array $args): array {
  $dir=gp_usage_work();
  if($action==='status'){
    $job=gp_usage_state();if(!empty($job['started']))$job['elapsed']=max(0,($job['running']?time():($job['finished']??time()))-$job['started']);$job['accounting']=gp_usage_status();if(!$job['running'])$job['usage']=(object)gp_usage_all();return $job;
  }
  gp_usage_ready();$gate=gp_usage_lock('gate',true);
  try{
    $job=gp_usage_state();
    if($action==='cancel'){
      if(!empty($job['running'])){
        if(!isset($job['jobId'])||($args['jobId']??null)!==$job['jobId'])throw new RuntimeException('That calculation has ended. Refresh to see the current job.');
        gp_usage_write($dir.'/cancel.json',['token'=>$job['token']]);
      }
      return $job;
    }
    if($action!=='start'||$job['running'])throw new RuntimeException('A calculation may already be running.');
    if($reason=gp_usage_blocked())throw new RuntimeException($reason);
    [$names,$roots]=gp_usage_inventory();$share=(string)($args['share']??'');$mode=$args['mode']??'';
    if(!$names||!$roots||!in_array($mode,['both','zfs'],true)||($share!==''&&!in_array($share,$names,true)))throw new RuntimeException('Select an available share and calculation method.');
    $job=gp_usage_newjob('manual',$mode,$share);gp_usage_write($dir.'/job.json',$job);
    exec('/usr/bin/nohup /usr/bin/php '.escapeshellarg(dirname(__DIR__).'/scripts/guiplus-usage').' '.$job['token'].' </dev/null >/dev/null 2>&1 &');
    return $job;
  }finally{fclose($gate);}
}
function gp_usage_newjob(string $source,string $mode,string $share=''): array {
  return ['token'=>bin2hex(random_bytes(16)),'jobId'=>bin2hex(random_bytes(12)),'epoch'=>gp_usage_epoch(),'source'=>$source,'started'=>time(),'running'=>true,'mode'=>$mode,'share'=>$share,'done'=>0,'total'=>0,'message'=>'Starting calculation…'];
}
function gp_usage_measure(string $root,string $share,string $mode,string $token,?callable $progress=null): array {
  $args=$mode==='batch'?['-batch','-root','/mnt/'.$root]:['-root','/mnt/'.$root,'-share',$share,'-mode',$mode==='auto'?'both':$mode];
  if($progress)$args[]='-progress';
  [$code,$raw]=gp_usage_exec($args,$token,gp_usage_epoch(),$mode==='batch'?40:($mode==='auto'?120:3600),'',null,$progress);
  if($code===3)throw new OverflowException('Hard-link tracking limit reached.');
  $result=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
  if($code||!is_array($result))throw new RuntimeException('Couldn’t measure this location.');
  return $result;
}
function gp_usage_save_state(array &$s): void {
  $s['generation']=bin2hex(random_bytes(8));gp_usage_write(gp_usage_meta(),$s);
}
function gp_usage_moving(array &$state,array $names): void {
  $state['moving']=array_fill_keys($names,true);unset($state['settled']);$state['reason']='Waiting for a fresh calculation after Mover.';
}
// A batch measures allocation, not file size. Hold every logical contribution
// from one baseline until a single calculation measures all roots together.
function gp_usage_hold_sizes(array $rows,array $baseline): array {
  foreach($rows as $key=>&$row){
    $old=$baseline[$key]??[];
    $same=isset($old['identity'])&&$old['identity']===$row['identity']&&
      (!isset($old['guid'],$row['guid'])||$old['guid']===$row['guid']);
    $row['beforeMove']=$same?($old['beforeMove']??array_intersect_key($old,['size'=>true,'sizeAt'=>true])):[];
    $row['spaceStale']??=!empty($row['stale']);
    $row['sizeStale']=$row['stale']=true;
  }
  unset($row);
  return $rows;
}
function gp_usage_can_wake(string $origin,array $policy,int $due,int $now): bool {
  return $origin==='manual'||($origin==='scheduled'&&!empty($policy['wake'])&&$now>=$due&&$now-$due<3600);
}
function gp_usage_job(string $token,?callable $measure=null): void {
  $measure??='gp_usage_measure';$dir=gp_usage_work();$lock=gp_usage_lock('lock');
  $job=gp_usage_read($dir.'/job.json');if(($job['token']??'')!==$token||empty($job['running']))return;
  $s=gp_usage_read(gp_usage_meta());$epoch=$job['epoch']??'';$origin=$job['source']??'manual';$auto=$origin==='auto';$now=time();
  $names=[];$s['lastAttempt']=$now;
  try{
    if(gp_usage_cancelled($token)||gp_usage_epoch()!==$epoch)throw new RuntimeException('Calculation stopped. Previous results retained.');
    [$names,$inventory]=gp_usage_inventory();$roots=gp_usage_guard_roots($inventory);
    if(!$names||!$roots||in_array(false,array_column($roots,'mounted'),true))throw new RuntimeException('Waiting for all storage to be mounted.');
    $policy=gp_usage_policy();
    if($origin==='scheduled'&&(!gp_usage_due($policy,$job['due'])||($s['revision']??'')!==hash('sha256',json_encode($policy))))throw new RuntimeException('The schedule changed.');
    if($origin==='manual'&&$measure==='gp_usage_measure')gp_usage_restore($roots,$s,$epoch);
    $wake=gp_usage_can_wake($origin,$policy,$job['due']??0,$now);
    $cache=gp_usage_read(gp_usage_file());if(is_file(gp_usage_file())&&!$cache&&trim((string)file_get_contents(gp_usage_file()))!=='[]')throw new RuntimeException('Couldn’t read the previous measurements.');
    if(($s['epoch']??'')!==$epoch){
      unset($s['activity'],$s['settled'],$s['present']);$s['epoch']=$epoch;
      foreach($cache as &$group)foreach($group as &$old)$old['historical']=true;
      unset($group,$old);
    }
    foreach($cache as $name=>$slots)foreach($slots as $key=>$record){
      if(($record['method']??null)==='zfs'&&!isset($roots[$key]['datasets'][$name])){
        $s['invalid'][$key][$name]=true;$s['dirty'][$key][$name]??=$now;
      }
    }
    $presence=[];$probed=[];$original=$cache;$pairs=[];$batches=[];$batchOnly=$job['mode']==='zfs';$selected=$job['share']===''?$names:array_intersect($names,[$job['share']]);
    if(!$selected)throw new RuntimeException('The selected share is no longer available.');
    if($auto){
      if(!$policy['auto'])throw new RuntimeException('Automatic updates are off.');
      foreach($s['moving']??[] as $name=>$_)foreach($roots as $key=>$r)if(!isset($r['datasets'][$name]))$s['dirty'][$key][$name]??=$now;
      // A known Mover operation can affect both ends even if a counter sample
      // is unavailable. Require a quiet interval before resolving former absences.
      if(!empty($s['moving']))foreach($roots as $key=>$r)if(isset($s['activity'][$key]))$s['activity'][$key]['armed']=true;
      $pairs=gp_usage_plan($names,$roots,$cache,$s,$policy,$now);$s['lastTick']=$now;
      $presence=gp_usage_presence_plan($names,$roots,$cache,$s,$policy,$now);
      // After Mover, stage one private result per quiet root and share. Only
      // publish a share once every root has been reconciled in this epoch.
      if(!empty($s['moving'])){
        $s['moving']=array_intersect_key($s['moving'],array_flip($names));
        $s['settled']??=[];
        foreach($roots as $key=>$r){
          $fp=gp_usage_fingerprint($r);$sample=$s['settled'][$key]??[];
          if(!$fp||($sample['fp']??null)!==$fp)$s['settled'][$key]=['fp'=>$fp,'since'=>$now,'rows'=>[]];
          if(!$fp||!$r['awake']||$now-$s['settled'][$key]['since']<$policy['quiet']*60)continue;
          foreach($s['moving'] as $name=>$_){
            if(!empty($cache[$name][$key]['absent'])&&empty($s['present'][$key][$name]))continue;
            if(isset($picked)||$name==='system'||isset($r['datasets'][$name])||isset($s['settled'][$key]['rows'][$name])||($s['settled'][$key]['retry'][$name]??0)>$now)continue;
            $pairs=[[(string)$key,(string)$name]];$s['settled'][$key]['retry'][$name]=$now+1800;$picked=true;break;
          }
        }
      }
    }
    $beforeSamples=[];$fingerprints=[];
    foreach($roots as $key=>$r){
      $beforeSamples[$key]=gp_usage_sample($r);$fingerprints[$key]=$beforeSamples[$key]===null?null:hash('sha256',serialize($beforeSamples[$key]));
      if($auto||$batchOnly){
        if($r['zfs']&&$r['datasets']&&($wake||$r['awake']))$batches[$key]=array_intersect($selected,array_keys($r['datasets']));
      }else foreach($selected as $name)$pairs[]=[(string)$key,$name];
    }
    foreach($presence as $key=>$checkNames){
      gp_usage_preflight($token,$epoch,$roots,$key,false);
      [$code,$raw]=gp_usage_exec(['-presence','-root','/mnt/'.$key],$token,$epoch,15,json_encode($checkNames,JSON_THROW_ON_ERROR));
      $result=json_decode($raw,true);
      if(!$code&&is_array($result))foreach($checkNames as $name)if(is_bool($result[$name]??null))$probed[$key][$name]=$result[$name];
    }
    $ok=[];$lost=[];$failed=0;$limited=0;$changed=0;$deferred=0;
    $queue=[];foreach($batches as $key=>$shares)if($shares)$queue[]=[$key,$shares,'batch'];
    foreach($pairs as [$key,$name])$queue[]=[$key,[$name],$auto?'auto':'both'];
    $job['total']=count($queue);
    if($job['mode']==='both')$job['files']=$job['directories']=0;
    foreach($queue as [$key,$shares,$mode]){
      $job['message']=$mode==='batch'?'Checking datasets on '.$key:'Checking '.reset($shares).' on '.$key;
      gp_usage_write($dir.'/job.json',$job);
      $baseFiles=$job['files']??0;$baseDirs=$job['directories']??0;
      $progress=$mode==='batch'?null:static function(int $files,int $folders)use(&$job,$baseFiles,$baseDirs,$dir){
        $job['files']=$baseFiles+$files;$job['directories']=$baseDirs+$folders;
        gp_usage_write($dir.'/job.json',$job);
      };
      if($origin==='scheduled'){
        $current=gp_usage_policy();
        // The one hour window limits when a run may start, not how long it takes.
        if($current!==$policy)throw new RuntimeException('The schedule changed.');
      }
      // Check the live state here. A disk that went to sleep during the run, or
      // a location that changed, defers its own results and nobody else's.
      $live=isset($lost[$key])?null:gp_usage_live($token,$epoch,$roots,$key);
      if(!$live)$lost[$key]=true;
      if(!$live||(!$wake&&!$live['awake'])){foreach($shares as $name)$s['dirty'][$key][$name]??=$now;$deferred++;$job['done']++;continue;}
      try{
        $rows=$measure((string)$key,(string)reset($shares),$mode,$token,$progress);
        if($mode!=='batch')$rows=[reset($shares)=>$rows];
      }catch(OverflowException $e){$limited++;$rows=[];}catch(Throwable $e){$rows=[];}
      $job['done']++;
      if(!gp_usage_live($token,$epoch,$roots,$key)){
        $lost[$key]=true;$deferred++;foreach($shares as $name)$s['dirty'][$key][$name]??=$now;continue;
      }
      foreach($shares as $name){
        $r=$rows[$name]??null;$prev=$cache[$name][$key]??[];
        if(($prev['identity']??null)!==$roots[$key]['identity'])$prev=[];
        if(!is_array($r)||!in_array($r['method']??'',['du','zfs'],true)||!is_int($r['space']??null)||($mode!=='batch'&&!is_int($r['size']??null))||($mode==='batch'&&($r['method']!=='zfs'||empty($r['guid'])))){
          $failed++;$s['failed'][$key][$name]=$mode==='batch'&&!in_array($s['failed'][$key][$name]??'',['both','size'],true)?'zfs':'both';
          if($prev){$cache[$name][$key]['spaceStale']=$cache[$name][$key]['stale']=true;if($mode!=='batch')$cache[$name][$key]['sizeStale']=true;else $cache[$name][$key]['sizeStale']??=!empty($prev['stale']);}
          continue;
        }
        if($mode==='batch'&&in_array($s['failed'][$key][$name]??'',['both','size'],true))$prev['sizeStale']=true;
        $next=gp_usage_merge($prev,$r,time())+['identity'=>$roots[$key]['identity']];
        $cache[$name][$key]=$next;$ok[$name][$key]=true;$changed++;
      }
    }
    $gate=gp_usage_lock('gate',true);
    try{
      $live=gp_usage_roots();
      if(gp_usage_cancelled($token)||gp_usage_epoch()!==$epoch)throw new RuntimeException('Storage changed or the calculation stopped. Previous results retained.');
      $same=array_keys($live)===array_keys($roots)&&gp_usage_inventory()[0]===$names;
      foreach($roots as $key=>$r)if(empty($live[$key]['mounted'])||$live[$key]['generation']!==$r['generation'])$lost[$key]=true;
      // Drop every result from a changed location and keep its previous figures.
      foreach($lost as $key=>$_){
        foreach($names as $name){
          if(isset($original[$name][$key]))$cache[$name][$key]=$original[$name][$key];else unset($cache[$name][$key]);
          if(isset($ok[$name][$key])){unset($ok[$name][$key]);$changed--;$deferred++;$s['dirty'][$key][$name]??=$now;}
          if(empty($ok[$name]))unset($ok[$name]);
          if(empty($cache[$name]))unset($cache[$name]);
        }
      }
      $unstable=$lost;
      foreach($roots as $key=>$r){
        if(isset($lost[$key]))continue;
        $end=gp_usage_fingerprint($live[$key]);
        if($fingerprints[$key]!==$end||($auto&&$end===null&&!$r['zfs']))$unstable[$key]=true;
      }
      foreach($probed as $key=>$entries){
        if(isset($unstable[$key])||!$fingerprints[$key])continue;
        foreach($entries as $name=>$present){
          if($present){$s['present'][$key][$name]=true;$s['invalid'][$key][$name]=true;continue;}
          unset($s['dirty'][$key][$name],$s['present'][$key][$name],$s['invalid'][$key][$name]);
          if(isset($s['moving'][$name]))$s['settled'][$key]['rows'][$name]=$cache[$name][$key];
        }
      }
      if($auto&&!empty($s['moving'])){
        foreach($s['moving'] as $name=>$_){
          foreach($roots as $key=>$r){
            if(isset($unstable[$key])||!$fingerprints[$key]){unset($s['settled'][$key]);continue;}
            if(isset($ok[$name][$key]))$s['settled'][$key]['rows'][$name]=$cache[$name][$key];
          }
          $ready=[];foreach($roots as $key=>$r)if(isset($s['settled'][$key]['rows'][$name]))$ready[$key]=$s['settled'][$key]['rows'][$name];
          if(count($ready)!==count($roots))continue;
          foreach($ready as $row)if(($row['method']??'')==='zfs'){
            $ready=gp_usage_hold_sizes($ready,$original[$name]??[]);$s['unsaved']=true;break;
          }
          $cache[$name]=$ready;$ok[$name]=array_fill_keys(array_keys($roots),true);unset($s['moving'][$name]);$changed++;
        }
      }
      foreach($ok as $name=>$done){
        if(isset($s['moving'][$name])){
          if(count($done)!==count($roots)||$auto||$batchOnly){
            if(isset($original[$name]))$cache[$name]=$original[$name];else unset($cache[$name]);
            $deferred++;continue;
          }
          unset($s['moving'][$name]);
        }
        // Partial retries and later automatic walks must not publish only
        // one side of a transfer, even when a directory disappears entirely.
        foreach($original[$name]??[] as $row)if(isset($row['beforeMove'])){
          if(!$auto&&!$batchOnly&&count($done)===count($roots)){
            foreach($done as $key=>$_)unset($cache[$name][$key]['beforeMove']);
            $s['unsaved']=true;
          }else $cache[$name]=gp_usage_hold_sizes($cache[$name],$original[$name]);
          break;
        }
        foreach($done as $key=>$_){
          unset($s['invalid'][$key][$name],$s['present'][$key][$name]);
          if(($auto||$batchOnly)&&!empty($cache[$name][$key]['sizeStale'])&&isset($s['failed'][$key][$name]))$s['failed'][$key][$name]='size';
          else unset($s['failed'][$key][$name]);
          if(isset($unstable[$key])&&!isset($roots[$key]['datasets'][$name]))$s['dirty'][$key][$name]??=$now;
          else unset($s['dirty'][$key][$name]);
          $r=$cache[$name][$key];$old=$original[$name][$key]??[];
          if($auto&&$name==='system'&&in_array($s['target']??null,[$key,'user'],true))continue;
          foreach(['space','size','absent','guid','snapshots','hidden'] as $field)if(($old[$field]??null)!==($r[$field]??null))$s['unsaved']=true;
        }
      }
      if(empty($s['moving']))unset($s['settled']);
      if($changed)gp_usage_write(gp_usage_file(),$cache);
      if(!$auto&&!$batchOnly&&$job['share']===''&&$same&&!$lost&&!$failed&&!$deferred&&$changed===count($names)*count($roots)){
        $s['lastFull']=time();$s['lastDuration']=max(0,$s['lastFull']-$job['started']);$s['unsaved']=true;
        gp_usage_rebaseline($names,$live,$cache,$s,$beforeSamples,$s['lastFull']);
        unset($s['failed'],$s['invalid']);
      }
      $job['message']=$changed?($batchOnly?'ZFS space updated. Other figures retained.':'Calculation complete.'):($auto?'No changes to measure.':'No matching storage was measured.');
      if($failed)$job['message'].=' '.$failed.' location checks unavailable. Previous figures retained where available.';
      if($limited)$job['message'].=' Hard-link tracking limit reached for '.$limited.' location(s).';
      if($deferred)$job['message'].=' Some measurements are waiting for storage.';
      $s['reason']=!empty($s['moving'])?((count($s['moving'])===1&&isset($s['moving']['system']))?'Run a full calculation to refresh the system share after Mover.':'Waiting for a fresh calculation after Mover.'):($deferred||$failed?$job['message']:'');gp_usage_save_state($s);
    }finally{fclose($gate);}
    gp_usage_checkpoint($roots,$s,$cache,$epoch,!$auto);gp_usage_save_state($s);
  }catch(Throwable $e){
    $s=gp_usage_read(gp_usage_meta());$s['lastAttempt']=$now;
    if(str_contains(gp_usage_maintenance(),'Mover'))gp_usage_moving($s,$names);
    $s['reason']=$job['message']=$e instanceof RuntimeException?$e->getMessage():'Calculation failed. Previous results retained.';gp_usage_save_state($s);
  }finally{$job['finished']=time();$job['running']=false;gp_usage_write($dir.'/job.json',$job);fclose($lock);}
}
