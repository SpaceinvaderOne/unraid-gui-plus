<?php
/* Unraid validates the authenticated POST and removes csrf_token. */
require_once __DIR__.'/netprobe.php';
gp_guard_request();header('Content-Type: application/json');header('Cache-Control: no-store');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);echo '{"error":"POST required"}';exit;}
ignore_user_abort(true);
try{echo json_encode(gp_net_compare($_POST),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);}
catch(Throwable $e){http_response_code(400);echo json_encode(['error'=>'Connection check unavailable.','cleanup'=>$e instanceof GPNetCleanup]);}
