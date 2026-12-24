<?php
/* Share measurements. Web requests only read the private RAM view. */
function gp_usage_control(): string {return gp_control_dir().'/accounting-stop';}
function gp_usage_epoch(): string {return gp_usage_read(gp_control_dir().'/accounting-epoch')['id']??'';}
function gp_usage_meta(): string {return gp_usage_work().'/accounting.json';}
function gp_usage_lock(string $name,bool $wait=false){
  $file=gp_usage_work().'/'.$name;
  $lock=@fopen($file,'ce');
  if(!$lock||!flock($lock,LOCK_EX|($wait?0:LOCK_NB)))throw new RuntimeException('A share calculation is already running.');
  return $lock;
}
function gp_usage_ready(): void {
  gp_private_dir(gp_control_dir());gp_private_dir(cts_paths()['work']);gp_private_dir(gp_usage_work());
}
function gp_usage_blocked(): string {
  clearstatcache();
  if(file_exists(gp_usage_control())||file_exists(gp_removal_gate())||file_exists(gp_control_dir().'/accounting-install'))return 'Waiting for storage to become available.';
  if(!gp_master_enabled())return 'GUI Plus is switched off.';
  return gp_usage_maintenance();
}
function gp_usage_safe(): bool {return gp_usage_blocked()==='';}
function gp_usage_cancelled(string $token): bool {
  return !gp_usage_safe()||($token!==''&&(gp_usage_read(gp_usage_work().'/cancel.json')['token']??'')===$token);
}
function gp_usage_roots(): array {return gp_usage_guard_roots(gp_usage_inventory()[1]);}
function gp_usage_preflight(string $token,string $epoch,array $roots,string $key,bool $wake,bool $persist=false): void {
  if(gp_usage_cancelled($token)||gp_usage_epoch()!==$epoch)throw new RuntimeException('Calculation stopped. Previous results retained.');
  $all=gp_usage_roots();
  if($persist&&$key==='user'){
    if(gp_usage_target($all)!=='user'||gp_usage_store_generation($all,$key)!==gp_usage_store_generation($roots,$key))throw new RuntimeException('Storage has changed.');
    return;
  }
  $live=$all[$key]??null;
  if(!$live||!$live['mounted']||$live['generation']!==$roots[$key]['generation']||(!$wake&&!$live['awake'])||($persist&&!$live['persistent']))throw new RuntimeException('Storage has changed. Previous results retained.');
}
// Stop the job if it was cancelled. Return null if only this location changed.
function gp_usage_live(string $token,string $epoch,array $roots,string $key): ?array {
  if(gp_usage_cancelled($token)||gp_usage_epoch()!==$epoch)throw new RuntimeException('Calculation stopped. Previous results retained.');
  $live=gp_usage_roots()[$key]??null;
  return $live&&$live['mounted']&&$live['generation']===$roots[$key]['generation']?$live:null;
}
// A separate process group prevents a blocked pipe or a surviving ZFS child
// from holding the lifecycle lock. Bound both streams and drain while running.
function gp_usage_exec(array $args,string $token,string $epoch,int $timeout,string $input='',?callable $check=null,?callable $progress=null): array {
  $cmd=['/usr/bin/setsid','/usr/bin/ionice','-c3','/usr/bin/nice','-n','19',dirname(__DIR__).'/scripts/share-worker',...$args];
  $spec=[['pipe','r'],['pipe','w'],['file','/dev/null','w']];$buffer='';
  if($progress)$spec[3]=['pipe','w'];
  $p=proc_open($cmd,$spec,$pipes,'/',['PATH'=>'/usr/sbin:/usr/bin:/sbin:/bin','GOMAXPROCS'=>'1','GOMEMLIMIT'=>'192MiB']);
  if(!is_resource($p))throw new RuntimeException('Cannot start the storage worker.');
  $raw='';$deadline=hrtime(true)+$timeout*1000000000;$next=0;$offset=0;$pid=0;$done=false;
  try{
    foreach($pipes as $pipe)stream_set_blocking($pipe,false);
    do{
      $status=proc_get_status($p);$pid=$status['pid'];$now=hrtime(true);
      if($now>$deadline)throw new RuntimeException('The storage calculation timed out.');
      if($now>=$next){
        if(gp_usage_cancelled($token)||gp_usage_epoch()!==$epoch)throw new RuntimeException('Calculation stopped.');
        if($check)$check();$next=$now+500000000;
      }
      if(isset($pipes[0])){
        if($offset<strlen($input)){
          $n=@fwrite($pipes[0],substr($input,$offset,65536));if($n===false)throw new RuntimeException('Cannot send measurements to the worker.');$offset+=$n;
        }
        if($offset===strlen($input)){fclose($pipes[0]);unset($pipes[0]);}
      }
      $part=stream_get_contents($pipes[1],8388609-strlen($raw));if($part===false)throw new RuntimeException('Cannot read measurements.');
      $raw.=$part;if(strlen($raw)>8388608)throw new RuntimeException('Measurement results are too large.');
      if($progress){
        $buffer.=(string)stream_get_contents($pipes[3],4096);
        while(($newline=strpos($buffer,"\n"))!==false){
          $counts=json_decode(substr($buffer,0,$newline),true);$buffer=substr($buffer,$newline+1);
          if(is_int($counts['files']??null)&&$counts['files']>=0&&is_int($counts['directories']??null)&&$counts['directories']>=0)$progress($counts['files'],$counts['directories']);
        }
        if(strlen($buffer)>4096)$buffer='';
      }
      if(!$status['running'])break;
      usleep($part!==''||isset($pipes[0])?1000:50000);
    }while(true);
    $done=true;return [$status['exitcode'],$raw];
  }finally{
    if(!$done){if($pid>1&&function_exists('posix_kill'))@posix_kill(-$pid,9);@proc_terminate($p,9);}
    foreach($pipes as $pipe)fclose($pipe);proc_close($p);
  }
}
function gp_usage_snapshot_id(): string {
  // Server identity, not a path or a user-supplied machine name.
  $var=gp_usage_guard_ini('var.ini',false);$id=trim($var['flashGUID']??'');
  return $id!==''?hash('sha256','gui.plus:v2:'.$id):'';
}
function gp_usage_validate_cache(array $cache,int $now): array {
  $count=0;
  foreach($cache as $name=>$slots){
    if(!is_array($slots)||!gp_usage_name((string)$name))throw new UnexpectedValueException();
    foreach($slots as $root=>$record){
      if(++$count>65536||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D',(string)$root)||!is_array($record)||
         !preg_match('/^[a-f0-9]{64}$/D',$record['identity']??'')||!in_array($record['method']??'',['du','absent','zfs'],true))throw new UnexpectedValueException();
      foreach(['space','size'] as $k){
        if(!isset($record[$k])&&!isset($record[$k.'At']))continue;
        if(!is_int($record[$k]??null)||$record[$k]<0||!is_int($record[$k.'At']??null)||$record[$k.'At']<=0||$record[$k.'At']>$now)throw new UnexpectedValueException();
      }
      if(!isset($record['space'])&&!isset($record['size']))throw new UnexpectedValueException();
      if(!empty($record['absent'])&&(($record['space']??null)!==0||($record['size']??null)!==0))throw new UnexpectedValueException();
      foreach(['absent','stale','sizeStale','spaceStale','historical','hidden'] as $k)if(isset($record[$k])&&!is_bool($record[$k]))throw new UnexpectedValueException();
      if(isset($record['snapshots'])&&(!is_int($record['snapshots'])||$record['snapshots']<0))throw new UnexpectedValueException();
      if(isset($record['guid'])&&(!is_string($record['guid'])||!preg_match('/^[0-9]{1,20}$/D',$record['guid'])))throw new UnexpectedValueException();
      if(array_key_exists('beforeMove',$record)){
        $base=$record['beforeMove'];
        if(!is_array($base)||empty($record['sizeStale'])||($base&&(
            count($base)!==2||!is_int($base['size']??null)||$base['size']<0||
            !is_int($base['sizeAt']??null)||$base['sizeAt']<=0||$base['sizeAt']>$now)))throw new UnexpectedValueException();
      }
      $cache[$name][$root]=array_intersect_key($record,array_flip(['beforeMove','identity','method','absent','space','size','spaceAt','sizeAt','snapshots','guid','spaceStale','sizeStale','stale','hidden']));
    }
  }
  return $cache;
}
function gp_usage_snapshot(string $raw,string $host): array {
  $snapshot=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
  if($host===''||($snapshot['schema']??null)!==2||($snapshot['host']??null)!==$host||!is_array($snapshot['cache']??null))throw new UnexpectedValueException();
  foreach(['saved','lastFull'] as $k)if(isset($snapshot[$k])&&(!is_int($snapshot[$k])||$snapshot[$k]<1||$snapshot[$k]>time()))throw new UnexpectedValueException();
  return [gp_usage_validate_cache($snapshot['cache'],time()),$snapshot['lastFull']??null];
}
function gp_usage_target(array $roots): ?string {
  $targets=array_keys(array_filter($roots,static fn($r)=>$r['persistent']));
  if(!$targets&&!empty(reset($roots)['mergedStore']))return 'user';
  return count($targets)===1?(string)$targets[0]:null;
}
function gp_usage_store_generation(array $roots,string $key): ?string {
  return $key==='user'?(reset($roots)['mergedStore']??null):($roots[$key]['generation']??null);
}
function gp_usage_persist(array $roots,string $key,string $epoch,string $payload=''): array {
  $check=static fn()=>gp_usage_preflight('',$epoch,$roots,$key,false,true);
  $check();$result=gp_usage_exec(['persist',$payload===''?'read':'write','/mnt/'.$key],'',$epoch,20,$payload,$check);$check();return $result;
}
// Only the controller invokes this under its exclusive job lock. Unavailable
// storage never causes an empty cache to overwrite a good generation.
function gp_usage_restore(array $roots,array &$state,string $epoch): void {
  $key=gp_usage_target($roots);$host=gp_usage_snapshot_id();
  $state['storage']='Memory only';unset($state['target']);
  if(!$key||!$host){unset($state['verified']);return;}
  $generation=gp_usage_store_generation($roots,$key);
  if(($state['verified']??null)===$generation){$state['target']=$key;$state['storage']='System share';return;}
  try{
    [$rc,$raw]=gp_usage_persist($roots,$key,$epoch);
    $state['hasSnapshot']=$rc===0;$state['snapshotHash']=hash('sha256',$raw);
    if($rc===0){
      [$cache,$full]=gp_usage_snapshot($raw,$host);
      $current=gp_usage_read(gp_usage_file());
      foreach($cache as $name=>$slots)foreach($slots as $root=>$r){
        if(isset($current[$name][$root])||($roots[$root]['identity']??null)!==$r['identity'])continue;
        $current[$name][$root]=['historical'=>true]+$r;
      }
      if($current)gp_usage_write(gp_usage_file(),$current);
      if(!isset($state['lastFull'])&&$full){
        $state['lastFull']=$full;
        $duration=json_decode($raw,true,16,JSON_THROW_ON_ERROR)['lastDuration']??null;
        if(is_int($duration)&&$duration>=0&&$duration<=$full)$state['lastDuration']=$duration;
      }
    }elseif($rc!==4)throw new UnexpectedValueException();
    $state['verified']=$generation;$state['target']=$key;$state['storage']='System share';
  }catch(Throwable $e){$state['storage']='Memory only. Couldn’t verify the saved measurements.';}
}
function gp_usage_checkpoint(array $roots,array &$state,array $cache,string $epoch,bool $manual): void {
  if(empty($state['target'])||empty($state['unsaved'])||!$cache||(!$manual&&time()-($state['checkpoint']??0)<3600))return;
  try{
    $host=gp_usage_snapshot_id();if(!$host)throw new UnexpectedValueException();
    $data=gp_usage_validate_cache($cache,time());
    $payload=json_encode(['schema'=>2,'host'=>$host,'saved'=>time(),'lastFull'=>$state['lastFull']??null,'lastDuration'=>$state['lastDuration']??null,'cache'=>$data],JSON_THROW_ON_ERROR);
    if(strlen($payload)>8388608)throw new UnexpectedValueException();
    if(($state['verified']??null)!==gp_usage_store_generation($roots,$state['target']))throw new UnexpectedValueException();
    [$priorCode,$prior]=gp_usage_persist($roots,$state['target'],$epoch);
    if($priorCode===0){gp_usage_snapshot($prior,$host);if(!hash_equals($state['snapshotHash']??'',hash('sha256',$prior)))throw new UnexpectedValueException();}
    elseif($priorCode!==4||!empty($state['hasSnapshot']))throw new UnexpectedValueException();
    [$rc]=gp_usage_persist($roots,$state['target'],$epoch,$payload);
    if($rc!==0)throw new UnexpectedValueException();
    [$rc,$copy]=gp_usage_persist($roots,$state['target'],$epoch);
    if($rc||trim($copy)!==$payload)throw new UnexpectedValueException();
    $state['snapshotHash']=hash('sha256',$copy);$state['hasSnapshot']=true;$state['checkpoint']=time();$state['unsaved']=false;
  }catch(Throwable $e){unset($state['verified']);$state['storage']='Memory only. Couldn’t save measurements to the system share.';}
}
