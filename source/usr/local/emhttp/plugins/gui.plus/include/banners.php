<?php
/* GUI Plus banner API. State is separate from fleet settings. GPL-3.0. */
require_once __DIR__.'/bannerprocess.php';
gp_guard_request();
$method=$_SERVER['REQUEST_METHOD']??'GET';$req=$method==='POST'?$_POST:$_GET;$action=(string)($req['action']??$_GET['action']??'state');
header('Content-Type: application/json');header('Cache-Control: no-store');
try{
  $reads=['state','runtime','backup'];
  if(!in_array($action,$reads,true)&&$method!=='POST'){http_response_code(405);header('Allow: POST');throw new RuntimeException('POST required.');}
  // Serialize library writes, processing and quota checks across browser tabs.
  if($method==='POST'||$action==='backup'||is_dir(gb_root().'/.pending')){
    if(is_file(gp_removal_gate())||!is_file(dirname(__DIR__).'/VERSION'))throw new RuntimeException('GUI Plus is being removed.');
    if(!is_dir(gb_work()))mkdir(gb_work(),0700,true);
    $lock=fopen(gp_control_dir().'/banners.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('Another banner operation is running. Try again shortly.');
    if(is_file(gp_removal_gate()))throw new RuntimeException('GUI Plus is being removed.');
    gb_finish_transaction();
    if($method==='POST')foreach(['library','settings','catalogue'] as $key){
      $path=gb_root().'/'.$key.'.json';
      if(is_file($path)&&!is_array(json_decode((string)@file_get_contents($path),true)))throw new RuntimeException('Cannot read existing banner metadata. Check the boot device.');
    }
  }
  switch($action){
    case 'state': $out=gb_state();break;
    case 'runtime':
      $s=gb_settings();$wanted=array_unique(array_merge([$s['selected']],$s['favourites']));
      $out=['settings'=>$s,'items'=>array_values(array_filter(gb_items(),fn($i)=>$i['cached']&&in_array($i['id'],$wanted,true)))];break;
    case 'librarysettings':
      $patch=json_decode((string)($req['settings']??''),true);
      if(!is_array($patch))throw new RuntimeException('Invalid banner choices.');
      $out=gb_state(gb_library_settings($patch));break;
    case 'save':$out=gb_state(gb_save_settings((array)json_decode((string)($req['settings']??''),true)));break;
    case 'refresh':gb_refresh((array)json_decode((string)($req['source']??''),true));$out=gb_state();break;
    case 'collectionpreview':$out=gb_collection_preview((string)($req['id']??''),(string)($req['sha256']??''));break;
    case 'cache':$out=['item'=>gb_cache((string)($req['id']??''),(string)($req['sha256']??''))];break;
    case 'upload':
      $body=fopen('php://input','rb');$bytes=stream_get_contents($body,GUI_BANNER_INPUT_LIMIT+1);fclose($body);
      if(!$bytes||strlen($bytes)>GUI_BANNER_INPUT_LIMIT)throw new RuntimeException('Choose an image no larger than 8 MiB.');
      $temp=tempnam(gb_work(),'upload-');file_put_contents($temp,$bytes);chmod($temp,0600);
      try{$p=gb_process($temp,['mode'=>'inspect']);}finally{unlink($temp);}$m=$p['meta'];
      $out=['token'=>$p['token'],'sha256'=>hash('sha256',$bytes),'width'=>$m['source_width']??$m['width']??0,'height'=>$m['source_height']??$m['height']??0,'animated'=>!empty($m['animated'])||($m['frames']??1)>1,'preview'=>gb_asset_url($p['token'],'preview'),'item'=>$m];break;
    case 'process':
      $token=(string)($req['token']??'');if(!preg_match('/^preview_[0-9a-f]{24}$/',$token))throw new RuntimeException('Upload expired. Choose the image again.');
      $base=gb_work().'/'.$token.'/output/';$original=$base.(is_file($base.'source.bin')?'source.bin':'source.png');if(!is_file($original)||is_link($original))throw new RuntimeException('Upload expired. Choose the image again.');
      $crop=json_decode((string)($req['crop']??''),true);if(!is_array($crop))throw new RuntimeException('Invalid crop.');
      $r=['mode'=>($crop['mode']??'fill')==='fit'?'fit':'crop','background'=>$crop['background']??'#000000'];
      $r['crop']=['x'=>(float)($crop['x']??0),'y'=>(float)($crop['y']??0),'w'=>(float)($crop['width']??$crop['w']??0),'h'=>(float)($crop['height']??$crop['h']??0)];
      $p=gb_process($original,$r);$item=['id'=>'upload_'.bin2hex(random_bytes(12)),'title'=>cts_clean_text($req['title']??'Uploaded banner',100)?:'Uploaded banner','author'=>'','categories'=>['Uploads'],'origin'=>'upload'];
      $out=['item'=>gb_install_output($p,$item)];gb_remove_job(gb_work().'/'.$token);break;
    case 'cancelupload':
      $token=(string)($req['token']??'');if(preg_match('/^preview_[0-9a-f]{24}$/',$token))gb_remove_job(gb_work().'/'.$token);$out=['ok'=>true];break;
    case 'delete':
      gb_delete_local((string)($req['id']??''));$out=gb_state();break;
    case 'backup':
      // Never interleave PHP warnings with the binary download.
      set_error_handler(static function($level,$message){throw new RuntimeException('Banner backup failed. Check available space and retry.');});
      try{$file=gb_checked_backup();}finally{restore_error_handler();}
      ignore_user_abort(true);
      try{
        header('Content-Type: application/zip');header('Content-Disposition: attachment; filename="gui-plus-banners.zip"');
        header('Content-Length: '.filesize($file));readfile($file);
      }finally{@unlink($file);}
      return;
    default:throw new RuntimeException('Unknown banner action.');
  }
  echo json_encode($out,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){if(http_response_code()<400)http_response_code(400);echo json_encode(['error'=>$e->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE);}
