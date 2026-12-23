<?php
/* Unraid authenticates webGUI requests and validates CSRF before POST. */
require_once __DIR__.'/usagepolicy.php';
gp_guard_request();
header('Content-Type: application/json');header('Cache-Control: no-store');
try{
  switch($_SERVER['REQUEST_METHOD']??''){
    case 'GET':
      $lock=gp_usage_policy_lock();$result=gp_usage_policy_state(gp_usage_policy());break;
    case 'POST':
      // local_prepend.php has already checked and removed csrf_token.
      $raw=$_POST['policy']??null;$revision=$_POST['revision']??null;
      $p=is_string($raw)&&strlen($raw)<=4096?json_decode($raw,true,8):null;
      if(!is_array($p)||!is_string($revision))throw new InvalidArgumentException('Check your schedule and try again.');
      $result=gp_usage_policy_apply($p,$revision);break;
    default:header('Allow: GET, POST');throw new RuntimeException('Use GET or POST.',405);
  }
  echo json_encode($result,JSON_THROW_ON_ERROR);
}catch(Throwable $e){
  http_response_code($e instanceof InvalidArgumentException?400:(in_array($e->getCode(),[405,409],true)?$e->getCode():500));
  echo json_encode(['error'=>($e instanceof RuntimeException||$e instanceof InvalidArgumentException)?$e->getMessage():'Couldn’t update the schedule.']);
}
