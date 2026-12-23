<?php
/* Caller holds the banner library lock. Stage on the same filesystem so
 * publishing and recovering each prepared file uses rename, not a second copy. */
const GP_BANNER_FILES=['banner.png','still.png','thumb.png'];
function gb_cleanup_stage(string $dir,bool $verified=false): void {
  if(!is_dir($dir)||is_link($dir))return;
  if(!$verified&&(file_exists($dir.'/old')||is_link($dir.'/old')))throw new RuntimeException('Previous banner preserved. Check the interrupted update before continuing.');
  foreach(['old','new'] as $sub){
    $path=$dir.'/'.$sub;if(!is_dir($path)||is_link($path))continue;
    foreach(GP_BANNER_FILES as $f)if(is_file($path.'/'.$f))@unlink($path.'/'.$f);
    if(!@rmdir($path))throw new RuntimeException('Could not clean up staged banner files. Check the boot device.');
  }
  foreach(['settings','catalogue','library','journal'] as $key)@unlink($dir.'/'.$key.'.json');
  foreach(glob($dir.'/.*.json.*.tmp')?:[] as $temp)if(preg_match('/^\.(?:settings|catalogue|library|journal)\.json\.[0-9]+\.tmp$/D',basename($temp)))@unlink($temp);
  if(!@rmdir($dir))throw new RuntimeException('Banner staging cleanup incomplete. Check the boot device.');
}
function gb_finish_transaction(): void {
  $root=gb_root();$dir=$root.'/.pending';
  if(!is_dir($dir))return;
  if(is_link($dir))throw new RuntimeException('Invalid banner staging directory.');
  $journal=$dir.'/journal.json';
  if(is_link($journal)||is_link($dir.'/old')||is_link($dir.'/new'))throw new RuntimeException('Invalid banner staging paths.');
  if(!is_file($journal)){gb_cleanup_stage($dir);return;}
  $entry=json_decode((string)file_get_contents($journal),true);
  if(!is_array($entry)||!isset($entry['files'],$entry['id'])||!is_array($entry['files'])||!$entry['files']||($entry['id']!==''&&!gb_id($entry['id'])))throw new RuntimeException('Cannot verify interrupted banner update.');
  $id=$entry['id'];$dest=$root.'/images/'.$id;
  if(($id===''&&(is_dir($dir.'/old')||is_dir($dir.'/new')||isset($entry['images'])))||($id!==''&&!isset($entry['files']['library'])))throw new RuntimeException('Inconsistent banner update.');
  foreach($entry['files'] as $key=>$hash){
    if(!in_array($key,['settings','catalogue','library'],true))throw new RuntimeException('Invalid banner record.');
    $path=$key.'.json';$file=is_file($dir.'/'.$path)?$dir.'/'.$path:$root.'/'.$path;
    if(!is_string($hash)||is_link($file)||!is_file($file)||hash_file('sha256',$file)!==$hash)throw new RuntimeException('Incomplete banner metadata. Check the boot device.');
    if($key==='library'&&$id!==''){
      $library=json_decode((string)file_get_contents($file),true);
      if(!is_array($library)||array_key_exists($id,$library)!==isset($entry['images'])||(!isset($entry['images'])&&(is_dir($dir.'/new')||!isset($entry['files']['settings']))))throw new RuntimeException('Cannot verify banner replacement or deletion.');
    }
  }
  if($id!==''){
    if(is_link($dest)||is_link($root.'/images'))throw new RuntimeException('Invalid banner location.');
    if(is_dir($dir.'/old')&&is_dir($dest)&&(is_dir($dir.'/new')||!isset($entry['images'])))throw new RuntimeException('Conflicting banner copies. Check the interrupted update.');
    if(isset($entry['images'])){
      $source=is_dir($dir.'/new')?$dir.'/new':$dest;
      foreach(GP_BANNER_FILES as $file){
        $path=$source.'/'.$file;$hash=$entry['images'][$file]??null;
        if(!is_string($hash)||is_link($path)||!is_file($path)||hash_file('sha256',$path)!==$hash)throw new RuntimeException('Banner verification failed.');
      }
    }
    if((is_dir($dir.'/new')||!isset($entry['images']))&&is_dir($dest)&&!is_dir($dir.'/old')&&!@rename($dest,$dir.'/old'))throw new RuntimeException('Could not stage the previous banner.');
    if(is_dir($dir.'/new')&&!@rename($dir.'/new',$dest))throw new RuntimeException('Could not publish banner. Retry to finish the update.');
  }
  foreach($entry['files'] as $key=>$hash){
    $path=$key.'.json';
    if(is_file($dir.'/'.$path)&&!@rename($dir.'/'.$path,$root.'/'.$path))throw new RuntimeException('Could not publish metadata. Retry to finish the update.');
    if(hash_file('sha256',$root.'/'.$path)!==$hash)throw new RuntimeException('Could not verify banner metadata.');
  }
  // Keep the verified journal until the previous files have been removed.
  gb_cleanup_stage($dir,true);
}
function gb_transaction(array $records,string $id='',?string $images=null): void {
  if($id!==''&&!gb_id($id))throw new RuntimeException('Invalid banner identity.');
  gb_finish_transaction();$dir=gb_root().'/.pending';
  if(!@mkdir($dir,0700,true))throw new RuntimeException('Cannot stage banner changes.');
  try{
    $entry=['id'=>$id,'files'=>[]];
    foreach($records as $key=>$record){
      if(!in_array($key,['settings','library','catalogue'],true))throw new RuntimeException('Unexpected banner record.');
      $raw=json_encode($record,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
      if(!cts_write_file($dir.'/'.$key.'.json',$raw))throw new RuntimeException('Cannot stage banner metadata.');
      $entry['files'][$key]=hash('sha256',$raw);
    }
    if($images!==null){
      if($id===''||!@mkdir($dir.'/new',0700)||(!is_dir(gb_root().'/images')&&!@mkdir(gb_root().'/images',0700)))throw new RuntimeException('Cannot stage banner files.');
      foreach(GP_BANNER_FILES as $file){
        $source=$images.'/'.$file;$target=$dir.'/new/'.$file;
        if(!is_file($source)||is_link($source)||!@copy($source,$target))throw new RuntimeException('Cannot copy the processed banner.');
        $entry['images'][$file]=hash_file('sha256',$source);@chmod($target,0600);
        if(!$entry['images'][$file]||hash_file('sha256',$target)!==$entry['images'][$file])throw new RuntimeException('Banner copy verification failed.');
      }
    }
    if(!cts_write_file($dir.'/journal.json',json_encode($entry,JSON_THROW_ON_ERROR)))throw new RuntimeException('Cannot commit banner update.');
    gb_finish_transaction();
  }catch(Throwable $e){if(is_dir($dir)&&!is_file($dir.'/journal.json'))gb_cleanup_stage($dir);throw $e;}
}
function gb_checked_backup(): string {
  if(!class_exists('ZipArchive'))throw new RuntimeException('ZIP support is unavailable.');
  $root=gb_root();$expected=[];$bytes=0;
  if(!is_dir($root)||is_link($root)||is_dir($root.'/.pending'))throw new RuntimeException('Banner library unavailable or update pending.');
  foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $f){
    if(!$f->isFile()||$f->isLink())continue;
    $key=substr($f->getPathname(),strlen($root)+1);
    $bytes+=$f->getSize();$expected[$key]=hash_file('sha256',$f->getPathname());
    if(!$expected[$key])throw new RuntimeException('Cannot read a banner file.');
  }
  if(!$expected)throw new RuntimeException('There are no banner files to back up.');
  foreach(['settings','library','catalogue'] as $key){
    if(isset($expected[$key.'.json'])&&!is_array(json_decode((string)file_get_contents($root.'/'.$key.'.json'),true)))throw new RuntimeException('Invalid banner metadata. Check the library before uninstalling.');
  }
  if(is_dir($root.'/images')&&!isset($expected['library.json'])&&glob($root.'/images/*/banner.png'))throw new RuntimeException('Banner library metadata is missing.');
  foreach(gb_read('library') as $id=>$item)foreach(GP_BANNER_FILES as $file)if(!isset($expected['images/'.$id.'/'.$file]))throw new RuntimeException('The banner library is incomplete. Check it before uninstalling.');
  if(disk_free_space(gb_work())<$bytes+8388608)throw new RuntimeException('Not enough temporary space for a backup.');
  $file=tempnam(gb_work(),'backup-');if(!$file)throw new RuntimeException('Cannot create a backup.');
  $zip=new ZipArchive();$ok=false;
  try{
    if($zip->open($file,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Cannot open backup.');
    foreach($expected as $name=>$digest)if(!$zip->addFile($root.'/'.$name,$name))throw new RuntimeException('Cannot add a banner file.');
    if(!@$zip->close()||$zip->open($file,ZipArchive::CHECKCONS)!==true||$zip->numFiles!==count($expected))throw new RuntimeException('Backup verification failed.');
    foreach($expected as $name=>$digest){
      $stream=$zip->getStream($name);if(!$stream)throw new RuntimeException('Unreadable backup entry.');
      try{$hash=hash_init('sha256');hash_update_stream($hash,$stream);if(hash_final($hash)!==$digest)throw new RuntimeException('Backup checksum mismatch.');}finally{fclose($stream);}
    }
    if(!$zip->close())throw new RuntimeException('Cannot close backup.');
    $ok=true;return $file;
  }finally{try{unset($zip);}finally{if(!$ok&&is_file($file))@unlink($file);}}
}
