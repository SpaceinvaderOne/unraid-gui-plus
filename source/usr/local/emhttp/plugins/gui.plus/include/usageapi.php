<?php
/* Authenticated Explore storage requests. Unraid validates CSRF before POST. */
require_once __DIR__.'/shareusage.php';
gp_guard_request();
header('Content-Type: application/json');header('Cache-Control: no-store');
$method=$_SERVER['REQUEST_METHOD']??'GET';
$action=$method==='POST'?($_POST['action']??''):($_GET['action']??'status');
if($action!=='status'&&$method!=='POST'){http_response_code(405);echo '{"error":"POST required"}';exit;}
try{
  $state=gp_usage_request($action,$_POST);unset($state['token'],$state['epoch']);
  echo json_encode($state,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){http_response_code(400);echo json_encode(['error'=>$e instanceof RuntimeException?$e->getMessage():'Unable to update storage information.']);}
