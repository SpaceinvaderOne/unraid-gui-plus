<?php
/* Request-local inventory for list presentation, never used for live repairs. */
require_once __DIR__.'/explore_sources.php';
function gp_container_summaries(): array {
  $rows=[];
  if(!cts_service_running('/var/run/dockerd.pid'))return [];
  foreach(cts_explore_engine('containers/json?all=1') as $c){
    $name=ltrim($c['Names'][0]??'','/');
    if($name===''||empty($c['Id'])||($c['State']??'')==='dead')continue;
    $rows[$name]=$c;
  }
  return $rows;
}
function gp_filter_inventory(bool $ports): array {
  $rows=gp_container_summaries();if(!$rows)return [];
  $auto=[];$byId=[];$out=[];
  foreach(@file('/var/lib/docker/unraid-autostart',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES)?:[] as $line)$auto[preg_split('/\s+/',trim($line))[0]]=true;
  $cached=json_decode((string)@file_get_contents('/usr/local/emhttp/state/plugins/dynamix.docker.manager/docker.json'),true)?:[];
  foreach($rows as $name=>$c)$byId[$c['Id']]=$name;
  foreach($rows as $name=>$c){
    $mode=$c['HostConfig']['NetworkMode']??'';$nets=array_keys($c['NetworkSettings']['Networks']??[]);
    if(str_starts_with($mode,'container:'))$mode='container:'.($byId[substr($mode,10)]??'???');
    if($mode!==''&&!in_array($mode,$nets,true))$nets[]=$mode;
    $state=match($c['State']??''){'running'=>'running','paused'=>'paused',default=>'stopped'};
    $published=$ports?($c['Ports']??[]):[];
    // Stopped containers omit published ports from Docker's list response.
    if($ports&&$state==='stopped'&&!in_array($mode,['none','host'],true)&&!str_starts_with($mode,'container:')){
      $env=cts_docker();if(!$env)throw new RuntimeException('Docker unavailable.');
      $info=$env['client']->getContainerDetails($c['Id']);
      foreach($info['HostConfig']['PortBindings']??[] as $bindings)foreach($bindings??[] as $binding)$published[]=['PublicPort'=>$binding['HostPort']??''];
    }
    $out[$name]=['state'=>$state,'networks'=>$nets,'autostart'=>isset($auto[$name]),'update'=>cts_container_update_state($cached[$name]['updated']??null,$mode),'ports'=>cts_container_port_ranges($published,$mode)];
  }
  return $out;
}
