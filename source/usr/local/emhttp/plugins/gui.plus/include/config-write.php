<?php
/* All local settings and menu writers share this lock. GPL-3.0. */
require_once __DIR__.'/share.php';
function gp_config_lock(){
  $dir=cts_paths()['work'];
  if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Cannot prepare settings save.');
  $lock=@fopen($dir.'/settings.lock','c');
  if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Cannot lock settings.');
  return $lock;
}
function gp_checked_config(array $in): array {
  if(isset($in['format'])&&$in['format']!==CTS_FORMAT)throw new InvalidArgumentException('Unsupported configuration version. Nothing was saved.');
  foreach(['tabs'=>CTS_MAX_TABS,'servers'=>CTS_MAX_SERVERS] as $key=>$max){
    if(!isset($in[$key])||!is_array($in[$key])||!array_is_list($in[$key])||count($in[$key])>$max)throw new InvalidArgumentException('Invalid or oversized '.$key.' list.');
    $ids=[];
    foreach($in[$key] as $item){
      $id=$item['id']??null;
      if(!cts_valid_id($id)||$id[0]!==$key[0]||isset($ids[$id]))throw new InvalidArgumentException('Invalid or duplicate entry.');
      $ids[$id]=true;
    }
  }
  if(array_key_exists('bar',$in)){
    if(!is_array($in['bar']))throw new InvalidArgumentException('Invalid menu settings.');
    foreach(['order','hidden'] as $key)if(!is_array($in['bar'][$key]??null)||!array_is_list($in['bar'][$key]))throw new InvalidArgumentException('Invalid menu layout.');
  }
  [$clean,$errors]=cts_validate($in);
  if($errors)throw new InvalidArgumentException('Not saved. '.$errors[0]);
  return $clean;
}
function gp_read_for_write(): array {
  $file=cts_paths()['config'];if(!is_file($file))return cts_empty_config();
  $data=json_decode((string)@file_get_contents($file),true);
  if(!is_array($data))throw new RuntimeException('Cannot read existing settings. Restore a valid copy first.');
  return gp_checked_config($data);
}
function gp_commit_config(array $clean,bool $pages,bool $backup=false): int {
  $file=cts_paths()['config'];$old=is_file($file)?file_get_contents($file):null;
  if($old===false)throw new RuntimeException('Cannot read existing settings.');
  if($backup&&$old!==null&&!cts_write_file(dirname($file).'/config.previous.json',$old))throw new RuntimeException('Could not back up existing settings. Nothing changed.');
  if(!$pages){if(!cts_save($clean))throw new RuntimeException('Could not save preferences.');return 0;}
  return cts_generate_pages($clean,null,null,static fn()=>cts_save($clean));
}
function gp_import_config(array $input,string $mode,?array $pick=null,?string $revision=null): array {
  if(!in_array($mode,['merge','replace'],true))throw new InvalidArgumentException('Choose Merge or Replace.');
  $lock=gp_config_lock();
  try{
    $cfg=gp_read_for_write();
    if($revision!==null&&!hash_equals(hash('sha256',serialize($cfg)),$revision))throw new RuntimeException('Settings changed. Reload and review the import again.');
    if(!isset($input['format']))throw new InvalidArgumentException('Missing export version.');
    $valid=gp_checked_config($input);
    if(!isset($input['bar']))unset($valid['bar']);
    if($pick!==null){
      foreach(['servers','tabs'] as $key){
        if(!is_array($pick[$key]??null)||array_diff($pick[$key],array_column($valid[$key],'id')))throw new InvalidArgumentException('Invalid import selection.');
      }
      if(!empty($pick['bar'])&&!isset($valid['bar']))throw new InvalidArgumentException('No menu layout in this file.');
      $valid=cts_select($valid,$pick);
    }
    if(!$valid['servers']&&!$valid['tabs']&&($mode==='replace'||!isset($valid['bar'])))throw new InvalidArgumentException('Empty import. Use Merge for menu settings only.');
    if($mode==='merge')foreach(['servers'=>CTS_MAX_SERVERS,'tabs'=>CTS_MAX_TABS] as $key=>$max){
      if(count(array_unique(array_merge(array_column($cfg[$key],'id'),array_column($valid[$key],'id'))))>$max)throw new InvalidArgumentException('Too many '.$key.' after merging.');
    }
    [$next,$errors]=cts_import($cfg,$valid,$mode);
    if($errors)throw new InvalidArgumentException('Not saved. '.$errors[0]);
    $n=gp_commit_config(gp_checked_config($next),true,true);
    return ['ok'=>true,'tabs'=>$n,'errors'=>[]];
  }finally{fclose($lock);}
}
