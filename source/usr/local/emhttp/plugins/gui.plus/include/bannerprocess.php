<?php
/* GUI Plus image reconstruction, isolated from server files and network. GPL-3.0. */
require_once __DIR__.'/bannerlib.php';
function gb_remove_job(string $dir): void {
  $root=realpath(gb_work());$target=realpath($dir);
  if(!$root||!$target||!str_starts_with($target,$root.'/')||is_link($dir))return;
  foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $f){$f->isDir()&&!$f->isLink()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($target);
}
function gb_process(string $input,array $request): array {
  $worker=dirname(__DIR__).'/scripts/banner-worker';
  if(!is_executable($worker))throw new RuntimeException('Banner processor is unavailable on this server.');
  $inspect=($request['mode']??'')==='inspect';
  return gb_processor_job($input,$inspect,fn($job)=>gb_decode($job,$worker,$input,$request));
}
// Caller serialises processing. A final crop is transient, not a ninth preview.
function gb_processor_job(string $input,bool $inspect,callable $decode): array {
  $work=gb_work();
  if(!is_dir($work)&&!@mkdir($work,0700,true))throw new RuntimeException('Cannot create temporary banner storage.');
  $finishing=false;$count=0;
  foreach(glob($work.'/*',GLOB_ONLYDIR)?:[] as $dir){
    if(is_link($dir)||!preg_match('/^(preview|job)_[0-9a-f]{24}$/D',basename($dir)))continue;
    if(filemtime($dir)<time()-3600){gb_remove_job($dir);continue;}
    if(!str_starts_with(basename($dir),'preview_'))continue;
    $count++;
    if(!$inspect&&in_array($input,[$dir.'/output/source.png',$dir.'/output/source.bin'],true)&&!is_link($dir.'/output')&&is_file($input)&&!is_link($input))$finishing=true;
  }
  if(!$finishing){
    if($count>=8)throw new RuntimeException('Too many pending uploads. Cancel old previews or try again later.');
    $tmpBytes=0;foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work,FilesystemIterator::SKIP_DOTS)) as $f)if($f->isFile()&&!$f->isLink())$tmpBytes+=$f->getSize();
    if($tmpBytes>=100663296)throw new RuntimeException('Temporary banner storage is full. Cancel old uploads or try later.');
  }
  $token=($inspect?'preview_':'job_').bin2hex(random_bytes(12));$job=$work.'/'.$token;
  if(!@mkdir($job,0755))throw new RuntimeException('Cannot create image job.');
  try{
    if(!chmod($job,0755)||!mkdir($job.'/output',0700))throw new RuntimeException('Cannot prepare image job.');
    $meta=$decode($job);
    foreach(['input','worker','request.json'] as $file)if(is_file($job.'/'.$file)&&!unlink($job.'/'.$file))throw new RuntimeException('Cannot clean up image job.');
    return ['token'=>$token,'dir'=>$job.'/output','meta'=>$meta];
  }catch(Throwable $e){gb_remove_job($job);throw $e;}
}
function gb_decode(string $job,string $worker,string $input,array $request): array {
  if(!copy($input,$job.'/input')||!copy($worker,$job.'/worker'))throw new RuntimeException('Could not stage the image.');
  chmod($job.'/input',0444);chmod($job.'/worker',0555);
  $raw=json_encode($request,JSON_THROW_ON_ERROR);
  if(file_put_contents($job.'/request.json',$raw)!==strlen($raw))throw new RuntimeException('Could not stage the request.');
  chmod($job.'/request.json',0444);
  chown($job.'/output',99);chgrp($job.'/output',100);
  // The helper sees only its own job directory. No network namespace routes,
  // no root uid, no supplementary groups and no new privileges. Limit address
  // space, CPU, file output and wall time before decoding untrusted data.
  $cmd=['/usr/bin/timeout','50','/usr/bin/prlimit','--as=1073741824','--cpu=35','--fsize=16777216','--nofile=32','--','/usr/bin/unshare','--net','--fork','--','/usr/bin/setpriv','--no-new-privs','--','/usr/bin/chroot','--userspec=99:100','--groups=100',$job,'/worker','-input','/input','-output','/output','-request','/request.json'];
  $proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,['GOMEMLIMIT'=>'256MiB','GOMAXPROCS'=>'1']);
  if(!is_resource($proc)){throw new RuntimeException('Could not start the isolated image processor.');}
  fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$rc=proc_close($proc);
  if($rc!==0){throw new RuntimeException('Image processing rejected the upload: '.substr(trim($stderr),0,250));}
  // The unprivileged decoder's output is untrusted even after a clean exit.
  // Never let root follow a path the decoder supplied outside its output.
  $allowed=['meta.json','image.png','still.png','thumbnail.png','source.png','first.png'];
  if(($request['mode']??'')==='inspect')$allowed[]='source.bin';
  foreach(scandir($job.'/output') as $f){
    if($f==='.'||$f==='..')continue;
    $path=$job.'/output/'.$f;$st=lstat($path);
    if(!in_array($f,$allowed,true)||!$st||($st['mode']&0170000)!==0100000||$st['nlink']!==1||$st['size']>GUI_BANNER_INPUT_LIMIT){throw new RuntimeException('Invalid processor output.');}
  }
  chown($job.'/output',0);chgrp($job.'/output',0);chmod($job.'/output',0700);
  foreach($allowed as $f)if(is_file($job.'/output/'.$f)){chown($job.'/output/'.$f,0);chgrp($job.'/output/'.$f,0);}
  $meta=json_decode((string)@file_get_contents($job.'/output/meta.json'),true);
  if(!is_array($meta)||!isset($meta['source_width'],$meta['source_height'],$meta['frames'])||$meta['frames']<1||$meta['frames']>500){throw new RuntimeException('Image processing did not return valid metadata.');}
  foreach($meta['outputs']??[] as $f=>$expected){
    if(!in_array($f,$allowed,true)||!is_file($job.'/output/'.$f)||is_link($job.'/output/'.$f)||hash_file('sha256',$job.'/output/'.$f)!==($expected['sha256']??'')){throw new RuntimeException('Processed image checksum failed.');}
  }
  gb_verify_upload_source($job,$request,$meta);
  // Normalize names used by the serving layer.
  foreach(['image.png'=>'banner.png','thumbnail.png'=>'thumb.png'] as $from=>$to)if(is_file($job.'/output/'.$from))rename($job.'/output/'.$from,$job.'/output/'.$to);
  return $meta;
}
// The original photo is private to this job. Only reconstructed PNGs are served.
function gb_verify_upload_source(string $job,array $request,array $meta): void {
  $path=$job.'/output/source.bin';
  if(!file_exists($path)&&!is_link($path))return;
  if(($request['mode']??'')!=='inspect'||!empty($meta['animated'])||($meta['frames']??null)!==1||
     !is_file($path)||is_link($path)||file_exists($job.'/output/source.png')||
     !isset($meta['outputs']['source.bin']['sha256'])||!is_file($job.'/output/first.png')||
     !hash_equals(hash_file('sha256',$job.'/input'),hash_file('sha256',$path))||!chmod($path,0600))
    throw new RuntimeException('Couldn’t verify the original photo. Choose the image again.');
}
function gb_install_output(array $processed,array $item): array {
  try{return gb_publish_output($processed,$item);}
  finally{gb_remove_job(dirname($processed['dir']));}
}
function gb_publish_output(array $processed,array $item): array {
  $id=$item['id'];if(!gb_id($id))throw new RuntimeException('Invalid image identity.');
  $files=['banner.png','still.png','thumb.png'];$size=0;
  foreach($files as $f){$p=$processed['dir'].'/'.$f;if(!is_file($p)||is_link($p))throw new RuntimeException('Missing processed image.');$size+=filesize($p);}
  if($size>33554432||gb_usage()+$size>GUI_BANNER_LIMIT)throw new RuntimeException('Banner library is full. Delete some banners before adding another.');
  $item['animated']=!empty($processed['meta']['animated'])||($processed['meta']['frames']??1)>1;
  if(($item['origin']??'')==='upload')$item['sha256']=hash_file('sha256',$processed['dir'].'/banner.png');
  $lib=gb_read('library');$lib[$id]=$item;gb_transaction(['library'=>$lib],$id,$processed['dir']);
  foreach(gb_items() as $b)if($b['id']===$id)return $b;throw new RuntimeException('Banner could not be loaded.');
}
// The browser identifies a catalogue entry, never a URL. Recheck the digest
// before contacting GitHub, including when another tab refreshed the catalogue.
function gb_collection_item(string $id,string $sha256): array {
  if(!gb_id($id)||!preg_match('/^[0-9a-f]{64}$/D',$sha256))throw new RuntimeException('Refresh the collection and try again.');
  foreach(gb_catalogue() as $item){
    if(($item['id']??null)!==$id)continue;
    if(($item['sha256']??null)!==$sha256)throw new RuntimeException('The collection has changed. Reload and choose a banner again.');
    if(!preg_match('~^https://raw\.githubusercontent\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/[A-Za-z0-9_./-]+$~D',$item['download']??'')||
       !is_int($item['bytes']??null)||$item['bytes']<1||$item['bytes']>GUI_BANNER_INPUT_LIMIT)throw new RuntimeException('Invalid banner metadata.');
    return $item;
  }
  throw new RuntimeException('Banner not found in this collection.');
}
function gb_collection_process(array $item,?callable $fetch=null,?callable $process=null): array {
  $fetch??='gb_fetch';$process??='gb_process';
  $bytes=$fetch($item['download'],GUI_BANNER_INPUT_LIMIT);
  if(strlen($bytes)!==$item['bytes']||hash('sha256',$bytes)!==$item['sha256'])throw new RuntimeException('The downloaded image does not match its catalogue checksum. Refresh the collection.');
  if(!is_dir(gb_work())&&!@mkdir(gb_work(),0700,true))throw new RuntimeException('Can’t create temporary banner storage.');
  $tmp=tempnam(gb_work(),'download-');if(!$tmp)throw new RuntimeException('Can’t stage the banner.');
  try{
    if(file_put_contents($tmp,$bytes)!==strlen($bytes))throw new RuntimeException('Can’t stage the banner.');
    return $process($tmp,['mode'=>'fit','background'=>'#000000']);
  }finally{@unlink($tmp);}
}
function gb_collection_preview(string $id,string $sha256,?callable $fetch=null,?callable $process=null): array {
  $item=gb_collection_item($id,$sha256);
  $p=gb_collection_process($item,$fetch,$process);
  try{
    $file=$p['dir'].'/thumb.png';
    if(!is_file($file)||is_link($file)||filesize($file)>524288)throw new RuntimeException('Preview unavailable.');
    $png=file_get_contents($file);
    if(!str_starts_with($png,"\x89PNG\r\n\x1a\n"))throw new RuntimeException('Preview unavailable.');
    return ['id'=>$id,'sha256'=>$sha256,'preview'=>base64_encode($png)];
  }finally{gb_remove_job(dirname($p['dir']));}
}
function gb_cache(string $id,string $sha256): array {
  $item=gb_collection_item($id,$sha256);
  foreach(gb_items() as $i)if($i['id']===$id&&$i['cached']){
    if(($i['sha256']??null)!==$sha256)throw new RuntimeException('A different version is saved in My banners. Check it before downloading.');
    return $i;
  }
  return gb_install_output(gb_collection_process($item),$item);
}
