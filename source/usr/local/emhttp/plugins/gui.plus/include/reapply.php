<?php
/* DockerMan stores the intended network even when the installed container
 * falls back to none. Read that intent without building a shell command or
 * calling xmlToVar(), which substitutes none when the bridge is missing.
 * Keep all unrelated settings from Docker's inspection of the stopped app.
 * GPL-3.0. */
function gp_reapply_network(SimpleXMLElement $xml): string {
  $name=trim((string)$xml->Network);
  return $name!==''?$name:trim((string)$xml->Networking->Mode);
}
function gp_reapply_path(string $path): string {
  return $path==='/'?'/':rtrim($path,'/');
}
function gp_reapply_prepare(object $c,SimpleXMLElement $xml,array $network,string $name): array {
  if($xml->getName()!=='Container'||count($xml->Name)!==1||count($xml->Repository)!==1||count($xml->Network)>1||count($xml->ExtraParams)>1)
    throw new RuntimeException('Check the container name, image and network in the saved template.');
  // Work on a copy. The caller keeps the original saved template and hash.
  $copy=clone $xml;
  $copy->Network=gp_reapply_network($xml);
  if((string)$xml['version']!=='2'){
    foreach($xml->xpath('/Container/Networking/Publish/Port') as $row){
      if((string)$row->ContainerPort==='')continue;
      $p=$copy->addChild('Config');$p['Type']='Port';$p['Target']=(string)$row->ContainerPort;
      $p['Mode']=(string)$row->Protocol?:'tcp';$p[0]=(string)$row->HostPort;
    }
    foreach($xml->xpath('/Container/Data/Volume') as $row){
      if((string)$row->ContainerDir==='')continue;
      $p=$copy->addChild('Config');$p['Type']='Path';$p['Target']=(string)$row->ContainerDir;
      $p['Mode']=(string)$row->Mode?:'rw';$p[0]=(string)$row->HostDir;
    }
  }
  $mounts=[];
  foreach($c->Mounts as $mount)$mounts[gp_reapply_path($mount->Destination)]=$mount;
  foreach($copy->Config as $row){
    $type=strtolower((string)$row['Type']);
    if(!in_array($type,['port','path'],true))continue;
    // DockerMan uses Default for an empty value, not for the string "0".
    $value=(string)$row!==''?(string)$row:(string)$row['Default'];
    $target=(string)$row['Target'];$mode=strtolower((string)$row['Mode']);
    if($type==='port'){
      $row['Type']='Port';$row['Mode']=$mode!==''?$mode:'tcp';$row[0]=$value;
      continue;
    }
    if(trim($target)===''||trim($value)==='')continue;
    $mount=$mounts[gp_reapply_path($target)]??null;
    $source=match($mount->Type??''){'volume'=>$mount->Name??'', 'bind'=>$mount->Source??'', default=>''};
    if(!in_array($mode,['','rw','ro','rw,slave','ro,slave','rw,shared','ro,shared'],true)||
       gp_reapply_path($source)!==gp_reapply_path($value)||($mount->RW??null)!==!str_starts_with($mode,'ro'))
      throw new RuntimeException('A saved path or its access differs from the installed container. Check the mappings in Edit.');
  }
  // The existing planner verifies identity, state, bridge, image, endpoint
  // and mappings, and reattaches local volumes by name without copying data.
  return gp_repair_prepare($c,$copy,$network,$name);
}
