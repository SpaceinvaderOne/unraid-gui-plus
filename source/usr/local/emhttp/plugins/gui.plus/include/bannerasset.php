<?php
/* Authenticated, image delivery for supported file types. GPL-3.0. */
require_once __DIR__.'/bannerlib.php';
gp_guard_request();
$id=(string)($_GET['id']??'');$kind=(string)($_GET['kind']??'');
$names=['image'=>'banner.png','still'=>'still.png','thumb'=>'thumb.png','preview'=>'first.png'];
if(!gb_id($id)||!isset($names[$kind])){http_response_code(404);exit;}
$base=gb_root().'/images/'.$id;
if(str_starts_with($id,'preview_'))$base=gb_work().'/'.$id.'/output';
$file=$base.'/'.$names[$kind];
if(!is_file($file)||is_link($file)){http_response_code(404);exit;}
header('Content-Type: image/png');header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");header('Cache-Control: private, max-age=300');
header('Content-Length: '.filesize($file));readfile($file);
