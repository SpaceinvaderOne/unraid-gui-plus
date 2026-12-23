<?php
require_once __DIR__.'/appsaved.php';
gp_guard_request();
header('Content-Type: application/json');header('Cache-Control: no-store');
if(($_SERVER['REQUEST_METHOD']??'')!=='GET'){http_response_code(405);echo '[]';exit;}
try{echo json_encode(gp_saved_links(),JSON_THROW_ON_ERROR);}
catch(Throwable $e){http_response_code(503);echo '[]';}
