<?php
/* Authenticated Unraid POST. local_prepend validates and removes csrf_token. */
require_once __DIR__.'/applinks.php';
require_once __DIR__.'/appdetect.php';
gp_guard_request();
header('Content-Type: application/json');header('Cache-Control: no-store');
try{
  if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('POST required.',405);
  if(!gp_master_enabled())throw new RuntimeException('GUI Plus is off.',403);
  $raw=$_POST['payload']??null;
  if(!is_string($raw)||strlen($raw)>131072)throw new InvalidArgumentException();
  $request=json_decode($raw,false,8,JSON_THROW_ON_ERROR);
  if(!is_object($request))throw new InvalidArgumentException();
  $payload=(array)$request;gp_app_validate_request($payload);
  echo json_encode(gp_app_action($payload,gp_app_inventory()),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){
  $status=$e instanceof InvalidArgumentException||$e instanceof JsonException?400:(in_array($e->getCode(),[403,405,409,503],true)?$e->getCode():500);
  http_response_code($status);
  echo json_encode(['error'=>match($status){
    400=>($payload['action']??'')==='tag'?'Check your selection and choose a unique tag name of up to 40 characters.':'Check your selections and try again.',
    403=>'GUI Plus is switched off.',405=>'POST required.',409=>'The container list, tags or relationships have changed. Refresh and try again.',
    503=>'Docker information is unavailable. Check that Docker is running.',default=>'Couldn’t update application relationships. Refresh and try again.'
  }]);
}
