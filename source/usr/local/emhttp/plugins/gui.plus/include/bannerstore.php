<?php
/* Caller holds the banner library lock. Stage on the same filesystem so
 * publishing and recovering each prepared file uses rename, not a second copy. */
const GP_BANNER_FILES=['banner.png','still.png','thumb.png'];
class GbUnverified extends RuntimeException {}
function gb_needs_review(): bool {return is_dir(gb_root().'/.review');}
function gb_hide_unverified(): bool {return is_dir(gb_root().'/.pending')||gb_needs_review();}
// A damaged receipt cannot identify the owner of a directory of images. Keep
// its contents together, never infer an ID from the remaining library entries.
function gb_preserve_stage(string $dir,bool $review): void {
  $target=gb_root().($review?'/.review':'/.preserved-'.bin2hex(random_bytes(8)));
  if(is_link($dir)||file_exists($target)||is_link($target)||!@rename($dir,$target))throw new RuntimeException('Couldn’t preserve the interrupted banner update. Check the boot device.');
}
function gb_banner_warning(): string {
  if(gb_needs_review())return 'GUI Plus couldn’t verify a banner update. Banner images are paused. Keep the banners folder on your boot device, including .review, and check it before removing GUI Plus.';
  if(glob(gb_root().'/.preserved-*'))return 'Files from an interrupted banner update were kept in the banners folder on your boot device. Check the .preserved folders before removing GUI Plus.';
  return '';
}

function gb_cleanup_stage(string $dir,bool $verified=false): void {
  if(!is_dir($dir)||is_link($dir))return;
  if(!$verified&&(file_exists($dir.'/old')||is_link($dir.'/old')))throw new RuntimeException('Previous banner preserved. Check the interrupted update before continuing.');
  // An unexpected file mustn't block the next update or be deleted.
  foreach(['','old','new'] as $sub){
    $path=$dir.($sub===''?'':'/'.$sub);if(!is_dir($path))continue;
    if(is_link($path))throw new RuntimeException('Invalid banner staging paths.');
    foreach(array_diff(scandir($path),['.','..']) as $name){
      if(!$sub&&in_array($name,['old','new'],true)&&is_dir($path.'/'.$name))continue;
      if(is_file($path.'/'.$name)&&!is_link($path.'/'.$name)&&($sub?in_array($name,GP_BANNER_FILES,true):preg_match('/^(?:settings|library|catalogue|journal|receipt)\.json$/D',$name)))continue;
      gb_preserve_stage($dir,false);return;
    }
  }
  foreach(['old','new'] as $sub){
    $path=$dir.'/'.$sub;if(!is_dir($path)||is_link($path))continue;
    foreach(GP_BANNER_FILES as $f)if(is_file($path.'/'.$f))@unlink($path.'/'.$f);
    if(!@rmdir($path))throw new RuntimeException('Could not clean up staged banner files. Check the boot device.');
  }
  foreach(['settings','catalogue','library','journal','receipt'] as $key)@unlink($dir.'/'.$key.'.json');
  foreach(glob($dir.'/.*.json.*.tmp')?:[] as $temp)if(preg_match('/^\.(?:settings|catalogue|library|journal)\.json\.[0-9]+\.tmp$/D',basename($temp)))@unlink($temp);
  if(!@rmdir($dir))throw new RuntimeException('Banner staging cleanup incomplete. Check the boot device.');
}
function gb_finish_transaction(): void {
  $root=gb_root();$dir=$root.'/.pending';
  if(!is_dir($dir))return;
  if(is_link($dir))throw new RuntimeException('Invalid banner staging directory.');
  foreach(['journal.json','receipt.json','old','new'] as $name)if(is_link($dir.'/'.$name))throw new RuntimeException('Invalid banner staging paths.');
  // Either complete copy of the intended transaction can recover the other.
  $raw=(string)@file_get_contents($dir.'/journal.json');
  $copy=json_decode((string)@file_get_contents($dir.'/receipt.json'),true);
  if(is_string($copy['record']??null)&&hash('sha256',$copy['record'])===($copy['checksum']??null)){
    if($raw!==$copy['record']&&is_array(json_decode($raw,true))){gb_preserve_stage($dir,true);return;}
    $raw=$copy['record'];
  }
  try{gb_publish_stage($root,$dir,json_decode($raw,true));}
  catch(GbUnverified $e){
    // With the new images still staged, no new image is live. Once moved,
    // the live files may not match their metadata. Don't serve them as verified.
    $uncertain=!is_dir($dir.'/new')&&(is_dir($dir.'/old')||file_exists($dir.'/library.json'));
    $library=gb_read('library');
    foreach(glob($root.'/images/*',GLOB_ONLYDIR)?:[] as $live){
      if(!isset($library[basename($live)])){$uncertain=true;break;}
    }
    gb_preserve_stage($dir,$uncertain);
  }
}
function gb_publish_stage(string $root,string $dir,$entry): void {
  if(!is_array($entry)||(isset($entry['images'])&&!is_array($entry['images']))||!isset($entry['files'],$entry['id'])||!is_array($entry['files'])||!$entry['files']||($entry['id']!==''&&!gb_id($entry['id'])))throw new GbUnverified();
  $id=$entry['id'];$dest=$root.'/images/'.$id;
  if(($id===''&&(is_dir($dir.'/old')||is_dir($dir.'/new')||isset($entry['images'])))||($id!==''&&!isset($entry['files']['library'])))throw new GbUnverified();
  foreach($entry['files'] as $key=>$hash){
    if(!in_array($key,['settings','catalogue','library'],true))throw new GbUnverified();
    $path=$key.'.json';$file=is_file($dir.'/'.$path)?$dir.'/'.$path:$root.'/'.$path;
    if(!is_string($hash)||is_link($file)||!is_file($file)||hash_file('sha256',$file)!==$hash)throw new GbUnverified();
    if($key==='library'&&$id!==''){
      $library=json_decode((string)file_get_contents($file),true);
      if(!is_array($library)||array_key_exists($id,$library)!==isset($entry['images'])||(!isset($entry['images'])&&(is_dir($dir.'/new')||!isset($entry['files']['settings']))))throw new GbUnverified();
    }
  }
  if($id!==''){
    if(is_link($dest)||is_link($root.'/images'))throw new RuntimeException('Invalid banner location.');
    if(is_dir($dir.'/old')&&is_dir($dest)&&(is_dir($dir.'/new')||!isset($entry['images'])))throw new GbUnverified();
    if(isset($entry['images'])){
      $source=is_dir($dir.'/new')?$dir.'/new':$dest;
      foreach(GP_BANNER_FILES as $file){
        $path=$source.'/'.$file;$hash=$entry['images'][$file]??null;
        if(!is_string($hash)||is_link($path)||!is_file($path)||hash_file('sha256',$path)!==$hash)throw new GbUnverified();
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
  if(gb_needs_review())throw new RuntimeException(gb_banner_warning());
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
    $raw=json_encode($entry,JSON_THROW_ON_ERROR);
    $receipt=json_encode(['record'=>$raw,'checksum'=>hash('sha256',$raw)],JSON_THROW_ON_ERROR);
    if(!cts_write_file($dir.'/receipt.json',$receipt)||!cts_write_file($dir.'/journal.json',$raw))throw new RuntimeException('Cannot commit banner update.');
    gb_publish_stage(gb_root(),$dir,$entry);
  }catch(Throwable $e){if(is_dir($dir)&&!is_file($dir.'/journal.json'))gb_cleanup_stage($dir);throw $e;}
}
function gb_checked_backup(): string {
  if(gb_needs_review())throw new RuntimeException(gb_banner_warning());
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
