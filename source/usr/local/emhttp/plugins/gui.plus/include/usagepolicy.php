<?php
/* GUI Plus share accounting schedule. GPL-3.0. The preferences are local to this server. */
require_once __DIR__.'/lib.php';

const GP_USAGE_DEFAULTS=['auto'=>false,'interval'=>5,'quiet'=>15,'frequency'=>'off','weekday'=>0,'day'=>1,'hour'=>4,'minute'=>30,'wake'=>false];
const GP_USAGE_STEMS=['gui.plus','gui.plus-local','gui.plus-portable'];

function gp_usage_validate_policy(array $p): array {
  if(array_diff_key($p,GP_USAGE_DEFAULTS)||array_diff_key(GP_USAGE_DEFAULTS,$p)||
     !is_bool($p['auto'])||!is_bool($p['wake'])||!in_array($p['frequency'],['off','daily','weekly','monthly'],true))
    throw new InvalidArgumentException('Check the calculation options and try again.');
  foreach(['interval'=>[5,1440,5],'quiet'=>[5,1440,5],'weekday'=>[0,6,1],'day'=>[1,31,1],'hour'=>[0,23,1],'minute'=>[0,59,1]] as $k=>[$min,$max,$step]){
    if(!is_int($p[$k])||$p[$k]<$min||$p[$k]>$max||$p[$k]%$step!==0)
      throw new InvalidArgumentException('Check the calculation time and intervals.');
  }
  return array_replace(GP_USAGE_DEFAULTS,$p);
}
function gp_usage_policy_file(): string {
  $dir=dirname(cts_paths()['config']);
  if((getenv('CTS_WORK')||getenv('GP_USAGE_STATE'))&&!getenv('CTS_CONFIG'))
    $dir=gp_usage_cron_root().'/boot/config/plugins/gui.plus';
  return $dir.'/usage-policy.json';
}
function gp_usage_policy_read(string $path): ?string {
  clearstatcache(true,$path);
  if(!file_exists($path)&&!is_link($path))return null;
  if(is_link($path)||!is_file($path)||($data=@file_get_contents($path,false,null,0,8193))===false||strlen($data)>8192)
    throw new RuntimeException('Couldn’t read the share calculation settings.');
  return $data;
}
const GP_USAGE_POLICY_WARNING='The saved schedule is invalid. Automatic calculations are off. Review the settings and select Apply.';
function gp_usage_policy(?bool &$damaged=null,?string &$source=null): array {
  $damaged=false;$source=gp_usage_policy_read(gp_usage_policy_file());
  if($source===null)return GP_USAGE_DEFAULTS;
  $p=json_decode($source,true,8);
  if(is_array($p))try{return gp_usage_validate_policy($p);}catch(InvalidArgumentException $e){}
  // Never fill in a missing time or carry wake permission into a fallback schedule.
  $damaged=true;
  return GP_USAGE_DEFAULTS;
}
function gp_usage_saved_state(): array {
  $policy=gp_usage_policy($damaged,$raw);$state=gp_usage_policy_state($policy);
  if($damaged){
    $state['warning']=GP_USAGE_POLICY_WARNING;
    $state['revision']=hash('sha256',"invalid:".$raw);
  }
  return $state;
}
function gp_usage_policy_lock(){
  gp_private_dir(gp_control_dir());
  $path=gp_control_dir().'/usage-policy.lock';
  if(is_link($path)||!($lock=@fopen($path,'c'))||!flock($lock,LOCK_EX))throw new RuntimeException('Couldn’t lock the share calculation settings.');
  return $lock;
}
function gp_usage_scheduled_time(array $policy, DateTimeImmutable $now): ?DateTimeImmutable {
  if($policy['frequency']==='off')return null;
  // Use calendar days so local time survives DST. Skip dates and times that don't exist.
  $day=$now->setTime(12,0);
  for($n=0;$n<100;$n++,$day=$day->modify('+1 day')){
    if($policy['frequency']==='weekly'&&(int)$day->format('w')!==$policy['weekday'])continue;
    if($policy['frequency']==='monthly'&&(int)$day->format('j')!==$policy['day'])continue;
    $next=$day->setTime($policy['hour'],$policy['minute']);
    if($next>$now&&(int)$next->format('G')===$policy['hour']&&(int)$next->format('i')===$policy['minute'])return $next;
  }
  return null;
}
function gp_usage_local_time(?int $epoch=null): DateTimeImmutable {
  $zone=realpath('/etc/localtime');
  $tz=date_default_timezone_get();
  if($zone&&preg_match('~/zoneinfo/(.+)$~D',$zone,$match)&&in_array($match[1],DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true))$tz=$match[1];
  return (new DateTimeImmutable('@'.($epoch??time())))->setTimezone(new DateTimeZone($tz));
}
function gp_usage_due(array $policy,int $epoch): bool {
  $now=gp_usage_local_time($epoch);
  if((int)$now->format('G')!==$policy['hour']||(int)$now->format('i')!==$policy['minute'])return false;
  return match($policy['frequency']){
    'daily'=>true,'weekly'=>(int)$now->format('w')===$policy['weekday'],
    'monthly'=>(int)$now->format('j')===$policy['day'],default=>false
  };
}
function gp_usage_policy_state(array $p): array {
  $enabled=gp_master_enabled();$now=gp_usage_local_time();
  $next=$enabled?gp_usage_scheduled_time($p,$now):null;
  return ['policy'=>$p,'revision'=>hash('sha256',json_encode($p)),'enabled'=>$enabled,'next'=>$next?->format('D Y-m-d H:i T')];
}

function gp_usage_cron_lines(array $p): array {
  $p=gp_usage_validate_policy($p);
  $command='/usr/bin/php /usr/local/emhttp/plugins/gui.plus/scripts/guiplus-accounting';
  $entries=[];
  if($p['frequency']!=='off'){
    $dom=$p['frequency']==='monthly'?$p['day']:'*';
    $dow=$p['frequency']==='weekly'?$p['weekday']:'*';
    $entries[]="{$p['minute']} {$p['hour']} $dom * $dow $command scheduled";
  }
  if($entries||$p['auto'])$entries[]="*/5 * * * * $command tick";
  return $entries;
}
function gp_usage_cron_root(): string {
  // Keep separate work directories isolated from the system scheduler.
  if(getenv('CTS_WORK'))return dirname(cts_paths()['work']).'/scheduler';
  if(getenv('GP_USAGE_STATE'))return getenv('GP_USAGE_STATE').'/scheduler';
  if(getenv('CTS_CONFIG'))return dirname(cts_paths()['config']).'/scheduler';
  return '';
}
function gp_usage_cron_registered(string $root,array $expected): bool {
  $lines=@file($root.'/etc/cron.d/root',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES);
  if($lines===false)return !$expected&&!file_exists($root.'/etc/cron.d/root');
  $ours=array_values(array_filter($lines,static fn($line)=>str_contains($line,'/plugins/gui.plus/scripts/guiplus-accounting ')));
  sort($ours);sort($expected);return $ours===$expected;
}
function gp_usage_cron_reload(string $root): void {
  $script=$root.'/usr/local/sbin/update_cron';
  $proc=@proc_open(['/bin/bash',$script],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,'/');
  if(!$proc||proc_close($proc)!==0)throw new RuntimeException('Unraid couldn’t update the schedule.');
}
function gp_usage_policy_write(string $file,?string $value): void {
  if(gp_usage_policy_read($file)===$value)return;
  if($value===null?!@unlink($file):!cts_write_file($file,$value))throw new RuntimeException('Couldn’t save the calculation schedule. Check the boot device.');
}
// The installer may hold the exclusive lifecycle lock; all callers serialise here.
function gp_usage_cron_reconcile(array $entries): void {
  $root=gp_usage_cron_root();$active=[];$saved=[];
  if($root!==''&&(PHP_SAPI!=='cli'||!defined('GP_USAGE_CRON_FIXTURE')||GP_USAGE_CRON_FIXTURE!==$root||!is_file($root.'/usr/local/sbin/update_cron'))){
    if($entries)throw new RuntimeException('Scheduler fixture missing.');
    return;
  }
  foreach(GP_USAGE_STEMS as $stem){
    $dir="$root/boot/config/plugins/$stem";
    if(is_link($dir))throw new RuntimeException('Check the GUI Plus plugin directories.');
    $file="$dir/gui-plus-usage.cron";
    $saved[$file]=gp_usage_policy_read($file);
    if(is_file("$root/var/log/plugins/$stem.plg"))$active[]=$file;
  }
  if($entries&&count($active)!==1)throw new RuntimeException('Check that exactly one copy of GUI Plus is installed.');
  $wanted=array_fill_keys(array_keys($saved),null);
  if($entries)$wanted[$active[0]]=implode("\n",$entries)."\n";
  if($wanted===$saved&&gp_usage_cron_registered($root,$entries))return;
  try{
    foreach($wanted as $file=>$text)gp_usage_policy_write($file,$text);
    gp_usage_cron_reload($root);
    if(!gp_usage_cron_registered($root,$entries))throw new RuntimeException('Unraid didn’t register the expected share calculation schedule.');
  }catch(Throwable $e){
    try{
      foreach($saved as $file=>$text)gp_usage_policy_write($file,$text);
      gp_usage_cron_reload($root);
    }catch(Throwable $rollback){throw new RuntimeException('Couldn’t restore the previous cron entries. Check the Unraid schedule.');}
    throw $e;
  }
}
function gp_usage_cron_sync(): void {
  $lock=gp_usage_policy_lock();
  gp_usage_cron_reconcile(gp_master_enabled()?gp_usage_cron_lines(gp_usage_policy()):[]);
}
function gp_usage_cron_remove(): void {
  $lock=gp_usage_policy_lock();gp_usage_cron_reconcile([]);
}
function gp_usage_policy_apply(array $data,string $revision): array {
  $policy=gp_usage_validate_policy($data);
  $lock=gp_usage_policy_lock();$before=gp_usage_saved_state();
  if(!hash_equals($before['revision'],$revision))throw new RuntimeException('The schedule changed in another window. Reload it before applying your changes.',409);
  $file=gp_usage_policy_file();$saved=gp_usage_policy_read($file);
  if(isset($before['warning'])||$before['policy']!==$policy)gp_usage_policy_write($file,json_encode($policy,JSON_THROW_ON_ERROR)."\n");
  try{gp_usage_cron_reconcile(gp_master_enabled()?gp_usage_cron_lines($policy):[]);}
  catch(Throwable $e){gp_usage_policy_write($file,$saved);throw $e;}
  return gp_usage_policy_state($policy);
}
