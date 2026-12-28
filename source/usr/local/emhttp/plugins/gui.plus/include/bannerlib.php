<?php
/* GUI Plus banner library. GPL-3.0. */
require_once __DIR__ . '/lib.php';
require_once __DIR__.'/bannerstore.php';
const GUI_BANNER_LIMIT = 268435456;
const GUI_BANNER_INPUT_LIMIT = 8388608;
function gb_root(): string { return getenv('GUI_BANNER_ROOT') ?: '/boot/config/plugins/gui.plus/banners'; }
function gb_work(): string { return getenv('GUI_BANNER_WORK') ?: cts_paths()['work'].'/banners'; }
function gb_defaults(): array {
  return ['header'=>['branding'=>'standard','position'=>'standard','identity'=>'full','text'=>'theme','shadow'=>false,'fade'=>'default','fadeColor'=>'auto','fadeStrength'=>80,'fadeWidth'=>30],'enabled'=>false,'selected'=>'','favourites'=>[],'rotation'=>'off','interval'=>300,'shuffle'=>false,'reducedMotion'=>true,
    'source'=>['repo'=>'SpaceinvaderOne/unraid-gui-plus','branch'=>'main','catalogue'=>'banners/banners.json']];
}
function gb_read(string $name, array $default=[]): array {
  $d=json_decode((string)@file_get_contents(gb_root().'/'.$name.'.json'),true);return is_array($d)?$d:$default;
}
function gb_write(string $name,array $d): void {
  if(!cts_write_file(gb_root().'/'.$name.'.json',json_encode($d,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n"))throw new RuntimeException('Could not save the banner library.');
}
function gb_id($id): bool { return is_string($id)&&preg_match('/^[a-zA-Z0-9_-]{1,64}$/',$id)===1; }
function gb_text_colour($value): string {
  if(in_array($value,['theme','white','black'],true))return $value;
  return is_string($value)&&preg_match('/^#[0-9a-fA-F]{6}$/',$value)?strtolower($value):'theme';
}
function gb_header(array $h): array {
  foreach(['Left','Right'] as $side){
    $h['text'.$side]=gb_text_colour($h['text'.$side]??$h['text']??'theme');
    $key='fade'.$side;$f=is_array($h[$key]??null)?$h[$key]:[];
    $colour=$f['color']??$h['fadeColor']??'auto';
    $h[$key]=['color'=>in_array($colour,['auto','light','dark'],true)?$colour:'auto',
      'strength'=>max(0,min(100,(int)($f['strength']??$h['fadeStrength']??80))),
      'width'=>max(10,min(50,(int)($f['width']??$h['fadeWidth']??30)))];
  }
  return $h;
}
function gb_settings(): array {
  $s=array_replace(gb_defaults(),gb_read('settings'));
  $h=array_replace(gb_defaults()['header'],(array)($s['header']??[]));
  foreach(['textLeft','textRight'] as $key)if(!isset($h[$key]))$h[$key]=$h['text'];
  $s['header']=gb_header($h);return $s;
}
function gb_source(array $s): array {
  $repo=trim((string)($s['repo']??''));$branch=trim((string)($s['branch']??'main'));$cat=trim((string)($s['catalogue']??'banners/banners.json'));
  if(!preg_match('#^[a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+$#',$repo)||!preg_match('#^[a-zA-Z0-9_./-]{1,150}$#',$branch)||!gb_relpath($cat)||in_array('..',explode('/',$branch),true))throw new InvalidArgumentException('Enter a GitHub owner/repository, branch and relative catalogue path.');
  return ['repo'=>$repo,'branch'=>$branch,'catalogue'=>$cat];
}
function gb_relpath(string $p): bool {return strlen($p)<250&&preg_match('#^[a-zA-Z0-9_./-]+$#',$p)&&$p[0]!=='/'&&!in_array('..',explode('/',$p),true);}
function gb_fetch(string $url,int $limit): string {
  $host=parse_url($url,PHP_URL_HOST);
  if(!in_array($host,['api.github.com','raw.githubusercontent.com'],true)||parse_url($url,PHP_URL_SCHEME)!=='https')throw new InvalidArgumentException('Only public GitHub collections are supported.');
  $c=curl_init($url);$data='';
  curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>45,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_USERAGENT=>'GUI-Plus-Banners',CURLOPT_PROXY=>'',CURLOPT_WRITEFUNCTION=>function($ch,$chunk)use(&$data,$limit){if(strlen($data)+strlen($chunk)>$limit)return 0;$data.=$chunk;return strlen($chunk);}]);
  $ok=curl_exec($c);$code=(int)curl_getinfo($c,CURLINFO_RESPONSE_CODE);
  if($ok===false||$code!==200)throw new RuntimeException('GitHub download failed. The previous collection is unchanged.');return $data;
}
function gb_known_categories(string $id): array {
  static $map=null;
  if($map===null){$map=[];$data=json_decode((string)@file_get_contents(dirname(__DIR__).'/banners/catalogue.json'),true);foreach(is_array($data)?$data:[] as $b)$map[$b['id']]=$b['categories']??[];}
  return $map[$id]??['Other'];
}
function gb_catalogue(): array {
  $saved=gb_read('catalogue');if($saved)return $saved;
  $d=json_decode((string)@file_get_contents(dirname(__DIR__).'/banners/catalogue.json'),true);return is_array($d)?$d:[];
}
function gb_refresh(array $source): void {
  $s=gb_source($source);
  $commit=json_decode(gb_fetch('https://api.github.com/repos/'.$s['repo'].'/git/ref/heads/'.str_replace('%2F','/',rawurlencode($s['branch'])),262144),true)['object']['sha']??'';
  if(!preg_match('/^[0-9a-f]{40}$/',$commit))throw new RuntimeException('Could not resolve the collection revision.');
  $raw=json_decode(gb_fetch('https://raw.githubusercontent.com/'.$s['repo'].'/'.$commit.'/'.$s['catalogue'],2097152),true);
  if(!is_array($raw)||!is_array($raw['banners']??null)||count($raw['banners'])>1000)throw new RuntimeException('Invalid banner catalogue.');
  $entries=[];$prefix=dirname($s['catalogue']);
  foreach($raw['banners'] as $b){
    if(!is_array($b)||!gb_id($b['id']??null)||isset($entries[$b['id']])||!gb_relpath((string)($b['file']??''))||!preg_match('/^[0-9a-f]{64}$/',(string)($b['sha256']??'')))throw new RuntimeException('Invalid image entry in catalogue.');
    if(($b['bytes']??0)<=0||$b['bytes']>GUI_BANNER_INPUT_LIMIT)continue;
    $entries[$b['id']]=['id'=>$b['id'],'title'=>cts_clean_text($b['title']??'Banner',100),'author'=>cts_clean_text($b['author']??'',80),'animated'=>!empty($b['animated']),'categories'=>array_values(array_filter(array_map(fn($v)=>cts_clean_text($v,40),array_slice((array)($b['categories']??gb_known_categories($b['id'])),0,8)))),
      'checked'=>($b['checked']??false)===true,'sha256'=>$b['sha256'],'bytes'=>(int)$b['bytes'],'download'=>'https://raw.githubusercontent.com/'.$s['repo'].'/'.$commit.'/'.($prefix==='.'?'':$prefix.'/').$b['file'],'origin'=>'collection'];
  }
  $settings=gb_settings();$settings['source']=$s;
  gb_transaction(['catalogue'=>array_values($entries),'settings'=>$settings]);
}
function gb_usage(): int {
  $total=0;$root=gb_root();if(!is_dir($root))return 0;
  foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $f)if($f->isFile()&&!$f->isLink())$total+=$f->getSize();return $total;
}
function gb_asset_url(string $id,string $kind): string {return '/plugins/gui.plus/include/bannerasset.php?id='.rawurlencode($id).'&kind='.$kind;}
function gb_items(): array {
  $library=gb_read('library');$catalogue=gb_catalogue();$records=[];
  foreach($catalogue as $b)if(gb_id($b['id']??null))$records[$b['id']]=$b;
  foreach($library as $id=>$b){
    $id=(string)$id;if(!gb_id($id)||!is_array($b))continue;
    // Keep the installed revision addressable by its existing ID until the
    // user explicitly removes it. A new catalogue cannot replace it silently.
    $current=$records[$id]??null;
    if($current&&($b['origin']??'')!=='upload'&&($b['sha256']??'')!==($current['sha256']??'')&&is_file(gb_root().'/images/'.$id.'/banner.png')){
      $b['differentRevision']=true;
      $records[$id]=$b;
    }elseif(!$current||($b['origin']??'')==='upload')$records[$id]=$b;
  }
  $out=[];$ready=!gb_hide_unverified();
  foreach($records as $id=>$b){
    $id=(string)$id;$b['id']=$id;
    $local=$ready&&is_file(gb_root().'/images/'.$id.'/banner.png');
    $b['checked']=($b['checked']??false)===true;
    $b['cached']=$local;$b['origin']=$b['origin']??'collection';unset($b['download']);
    if($local&&isset($library[$id]['animated']))$b['animated']=$library[$id]['animated'];
    // Older uploads predate checksums. Only read their bytes for animation consent.
    if($local&&$b['origin']==='upload'&&!empty($b['animated'])&&empty($b['sha256'])){
      $path=gb_root().'/images/'.$id.'/banner.png';
      if(!is_link($path))$b['sha256']=hash_file('sha256',$path);
    }
    $b['thumbnail']=$local?gb_asset_url($id,'thumb'):'';
    $b['still']=$local?gb_asset_url($id,'still'):'';$b['image']=$local?gb_asset_url($id,'image'):'';
    $out[]=$b;
  }
  return $out;
}
function gb_state(string $warning=''): array {return ['warning'=>trim(gb_banner_warning().' '.$warning),'settings'=>gb_settings(),'items'=>gb_items(),'libraryBytes'=>gb_usage(),'limitBytes'=>GUI_BANNER_LIMIT,'processingAvailable'=>is_executable(dirname(__DIR__).'/scripts/banner-worker')];}
function gb_library_settings(array $patch): string {
  // Explicit choices, including the native banner, take precedence over rotation.
  $patch=array_intersect_key($patch,array_flip(['selected','favourites','enabled']));
  if(isset($patch['selected']))$patch['rotation']='off';
  return gb_save_settings($patch);
}
function gb_save_settings(array $in): string {
  $s=gb_settings();$ids=array_column(gb_items(),'id');$warning='';
  $before=array_unique(array_merge([$s['selected']],$s['favourites']));
  if(gb_needs_review()&&array_intersect(['selected','favourites'],array_keys($in)))throw new RuntimeException(gb_banner_warning());
  foreach(['enabled','shuffle','reducedMotion'] as $k)if(array_key_exists($k,$in))$s[$k]=!empty($in[$k]);
  if(isset($in['header'])&&is_array($in['header'])){
    $h=$in['header'];$s['header']=['branding'=>in_array($h['branding']??'', ['standard','compact','hidden'],true)?$h['branding']:'standard',
      'position'=>($h['position']??'')==='swapped'?'swapped':'standard','identity'=>in_array($h['identity']??'', ['full','name','description','hidden'],true)?$h['identity']:'full',
      'text'=>in_array($h['text']??'', ['theme','white','black'],true)?$h['text']:'theme','textLeft'=>in_array($h['textLeft']??$h['text']??'theme',['theme','white','black'],true)?($h['textLeft']??$h['text']??'theme'):'theme',
      'textRight'=>in_array($h['textRight']??$h['text']??'theme',['theme','white','black'],true)?($h['textRight']??$h['text']??'theme'):'theme','shadow'=>!empty($h['shadow']),
      'fade'=>in_array($h['fade']??'', ['default','none','left','right','both'],true)?$h['fade']:'default',
      'fadeColor'=>in_array($h['fadeColor']??'', ['auto','light','dark'],true)?$h['fadeColor']:'auto',
      'fadeStrength'=>max(0,min(100,(int)($h['fadeStrength']??80))),
      'fadeWidth'=>max(10,min(50,(int)($h['fadeWidth']??30)))];
    $s['header']['textLeft']=gb_text_colour($h['textLeft']??$h['text']??'theme');
    $s['header']['textRight']=gb_text_colour($h['textRight']??$h['text']??'theme');
    foreach(['fadeLeft','fadeRight'] as $key)if(isset($h[$key])&&is_array($h[$key]))$s['header'][$key]=$h[$key];
    $s['header']=gb_header($s['header']);
  }
  if(isset($in['selected']))$s['selected']=in_array($in['selected'],$ids,true)?$in['selected']:'';
  if(isset($in['favourites'])&&is_array($in['favourites'])){
    $favourites=array_values(array_unique($in['favourites']));
    if(count($favourites)>50)throw new RuntimeException('You can have up to 50 favourites. Remove one before adding another.');
    $s['favourites']=array_values(array_intersect($favourites,$ids));
  }
  if(isset($in['rotation']))$s['rotation']=in_array($in['rotation'],['off','click','page','timed'],true)?$in['rotation']:'off';
  if(isset($in['interval']))$s['interval']=max(30,min(86400,(int)$in['interval']));
  if(!gb_needs_review())foreach(array_unique(array_merge([$s['selected']],$s['favourites'])) as $id){
    if($id===''||(gb_id($id)&&is_file(gb_root().'/images/'.$id.'/banner.png')))continue;
    if(!in_array($id,$before,true))throw new RuntimeException('Download selected and favourite banners before saving.');
    if($s['selected']===$id)$s['selected']='';
    $s['favourites']=array_values(array_diff($s['favourites'],[$id]));
    $warning='A saved banner is missing. It’s been removed from your selection and favourites. Check My banners.';
  }
  if(count($s['favourites'])<2)$s['rotation']='off';
  gb_write('settings',$s);return $warning;
}

// Remove only this server's copy; remote collection records stay available.
function gb_delete_local(string $id): void {
  $lib=gb_read('library');
  if(!gb_id($id)||!isset($lib[$id]))throw new RuntimeException('Banner not found in the local library.');
  unset($lib[$id]);
  $s=gb_settings();$s['favourites']=array_values(array_diff($s['favourites'],[$id]));
  if($s['selected']===$id){$s['selected']='';$s['rotation']='off';}
  if(count($s['favourites'])<2)$s['rotation']='off';
  gb_transaction(['library'=>$lib,'settings'=>$s],$id);
}
