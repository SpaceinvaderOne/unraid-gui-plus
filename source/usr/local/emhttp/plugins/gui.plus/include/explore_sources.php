<?php
/* Native service metadata only. No searches or file probes under /mnt. GPL-3.0. */
function cts_explore_engine(string $resource): array {
  if (!in_array($resource,['containers/json?all=1','networks'],true)&&!preg_match('~^containers/[a-f0-9]{64}/json$~D',$resource)) throw new InvalidArgumentException();
  $client=curl_init('http://localhost/'.$resource);$json='';
  curl_setopt_array($client,[CURLOPT_UNIX_SOCKET_PATH=>'/var/run/docker.sock',CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,
    CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>6,CURLOPT_WRITEFUNCTION=>function($c,$bytes)use(&$json){
      if (strlen($json)+strlen($bytes)>16777216) return 0;
      $json.=$bytes;return strlen($bytes);
    }]);
  if (!curl_exec($client)||curl_getinfo($client,CURLINFO_RESPONSE_CODE)!==200) throw new RuntimeException();
  $rows=json_decode($json,true,64,JSON_THROW_ON_ERROR);
  if (!is_array($rows)) throw new UnexpectedValueException();
  return $rows;
}

function cts_explore_sources(): array {
  $data=['notices'=>[]];
  foreach (['shares'=>'shares','disks'=>'disks','var'=>'var','smb'=>'sec','nfs'=>'sec_nfs'] as $key=>$ini) {
    $rows=@parse_ini_file('/var/local/emhttp/'.$ini.'.ini',$key!=='var');
    if (!is_array($rows)) $data['notices'][]='Some share or storage metadata is unavailable.';
    $data[$key]=$rows?:[];
  }
  $data['appRoot']=(@parse_ini_file('/boot/config/docker.cfg',false,INI_SCANNER_RAW)?:[])['DOCKER_APP_CONFIG_PATH']??'';
  if (cts_service_running('/var/run/dockerd.pid')) {
    foreach (['docker'=>'containers/json?all=1','networks'=>'networks'] as $key=>$resource) {
      try {$data[$key]=cts_explore_engine($resource);}catch(Throwable $e){$data['notices'][]=$key==='docker'?'Container metadata is unavailable.':'Docker network metadata is unavailable.';}
    }
    $data['webui']=json_decode((string)@file_get_contents('/usr/local/emhttp/state/plugins/dynamix.docker.manager/docker.json'),true)?:[];
  } else $data['notices'][]='Docker is not running.';
  try {
    $lv=cts_libvirt();
    if (!$lv) $data['notices'][]='The VM service is unavailable.';
    else {
      foreach ($lv->get_domains()?:[] as $name) {
        $xml=$lv->domain_get_xml($name);
        $data['vms'][]=['name'=>$name,'xml'=>is_string($xml)?$xml:'','state'=>cts_vm_state((string)$lv->domain_get_state($name))];
      }
      if (function_exists('getValidPCIDevices')) $data['pci']=getValidPCIDevices()?:[];
    }
  } catch(Throwable $e) {$data['notices'][]='Some VM or PCI metadata is unavailable.';}
  foreach (glob('/var/log/plugins/*.plg')?:[] as $file) {
    $name=basename($file);$target=realpath($file);
    if (!$target||!in_array(dirname($target),['/var/log/plugins','/boot/config/plugins'],true)) continue;
    $raw=@file_get_contents($target,false,null,0,2097153);
    $plugin=['name'=>substr($name,0,-4)];
    // Do not expand external DTDs, read referenced resources or return scripts.
    if ($raw!==false && strlen($raw)<=2097152 && !preg_match('/<!(?:DOCTYPE|ENTITY)\s+[^>]*\s(?:SYSTEM|PUBLIC)\s+[\'\"]/i',$raw)) {
      $doc=@simplexml_load_string($raw,'SimpleXMLElement',LIBXML_NONET);
      if ($doc!==false) foreach (['name','author','version','launch'] as $key) {
        $value=trim((string)$doc[$key]);if ($value!=='' && strlen($value)<=200) $plugin[$key]=$value;
      }
    }
    $data['plugins'][$name]=$plugin;
  }
  return $data;
}

function cts_explore_domains(array $data,array &$items,callable $put,callable $link,callable $observe,callable $map,array $bridges): void {
  $hardware=[];$owners=[];$interfaces=[];
  foreach ($data['pci']??[] as $address=>$device) {
    $pci=cts_explore_pci_id((string)$address);if (!$pci) continue;
    $hardware[$pci]=$put('hardware',$pci,trim((string)($device['name']??''))?:$pci,
      ['fields'=>['PCI address'=>$pci,'Class'=>(string)($device['type']??''),'Driver'=>(string)($device['driver']??'')]]);
  }
  foreach ($data['vms']??[] as $vm) {
    $xml=$vm['xml']??'';$name=$vm['name'];
    $domain=$xml!=='' && stripos($xml,'<!DOCTYPE')===false ? @simplexml_load_string($xml,'SimpleXMLElement',LIBXML_NONET) : false;
    $valid=$domain!==false && $domain->getName()==='domain';$uuid=$valid?(string)$domain->uuid:'';
    $id=$put('vms',$uuid ?: 'name:'.$name,$name,['tagKey'=>$name,'status'=>ucfirst($vm['state']??'unknown'),'links'=>[['label'=>'Show in VMs','url'=>'/VMs']]]);
    if (!$valid) {$observe($id,'VM configuration unavailable.');continue;}
    $fields=['UUID'=>$uuid,'OS template'=>(string)($domain->metadata->vmtemplate['os']??''),'vCPUs'=>(string)$domain->vcpu,
      'Memory'=>trim((string)$domain->memory.' '.((string)$domain->memory['unit']?:'KiB')),
      'Graphics'=>implode(', ',cts_vm_graphics($xml,$data['pci']??[]))];
    $items[$id]['fields']=array_filter($fields,fn($v)=>$v!=='' && $v!=='KiB');
    foreach ($domain->xpath('/domain/devices/disk[source]')?:[] as $disk) {
      $media=(string)$disk['device']==='cdrom';$source=(string)($disk->source['file']??$disk->source['dev']??'');
      if (!$source) continue;
      $map($id,$source,(string)($disk->target['dev']??''),isset($disk->readonly)?'Read only':'Read/write',$media?'Optical media':'Virtual disk',true);
      if ($media) $observe($id,'Optical media is attached.');
    }
    foreach ($domain->xpath('/domain/devices/filesystem/source[@dir]')?:[] as $source) {
      $fs=$source->xpath('..')[0];$map($id,(string)$source['dir'],(string)($fs->target['dir']??''),isset($fs->readonly)?'Read only':'Read/write','Shared directory');
    }
    foreach ($domain->xpath('/domain/devices/interface/source')?:[] as $source) {
      foreach (['bridge'=>'Host bridge','network'=>'Libvirt network'] as $attr=>$kind) {
        $network=trim((string)$source[$attr]);if (!$network)continue;
        $key=$attr.':'.$network;
        $interfaces[$key]??=$put('networks',$key,$network,['fields'=>['Kind'=>$kind]]);
        $link($id,$interfaces[$key],'VM networks',$kind.' attachment','Virtual machines');
        if ($attr==='bridge') foreach ($bridges[$network]??[] as $docker) {
          $link($interfaces[$key],$docker,'Docker networks','Uses this bridge as parent interface','Host bridges','Configured parent interface');
        }
      }
    }
    foreach ($domain->xpath('/domain/devices/hostdev[@type="pci"]/source/address')?:[] as $a) {
      if (!isset($a['bus'],$a['slot'],$a['function']))continue;
      $pci=sprintf('%04x:%02x:%02x.%x',hexdec((string)$a['domain']),hexdec((string)$a['bus']),hexdec((string)$a['slot']),hexdec((string)$a['function']));
      $hardware[$pci]??=$put('hardware',$pci,'PCI device '.$pci,['fields'=>['PCI address'=>$pci]]);
      $owners[$pci][$id]=true;$link($id,$hardware[$pci],'PCI assignments','Configured host device '.$pci,'Configured VMs');
    }
  }
  foreach ($owners as $pci=>$users) if (count($users)>1) {
    foreach (array_keys($users) as $id) $observe($id,'PCI device '.$pci.' is configured on multiple VMs.');
    $observe($hardware[$pci],'Configured on multiple VMs. This does not imply simultaneous use.');
  }
}

function cts_explore_related_paths(array $paths,callable $link,array &$notices,?callable $pair=null): void {
  // Match complete path components only. Physical roots, user and user0
  // namespaces may refer to different files, even with matching suffixes.
  $budget=50000;
  foreach ($paths as $share=>$members) {
    $ids=array_keys($members);
    foreach ($ids as $i=>$a) for ($j=$i+1; $j<count($ids); $j++) {
      $b=$ids[$j];$match=0;$reason='';
      foreach ($members[$a] as [$ra,$pa,$fa]) foreach ($members[$b] as [$rb,$pb,$fb]) {
        if (--$budget<0) {
          $notices[]='Some shared path comparisons are omitted. Explore individual shares for their mappings.';
          return;
        }
        if ($ra!==$rb) {$rank=1;$why='Matching share name, different path roots: '.$pa.' and '.$pb;}
        elseif ($pa===$pb) {$rank=4;$why='Same configured path: '.$pa;}
        elseif ((!$fa&&cts_explore_below($pb,$pa))||(!$fb&&cts_explore_below($pa,$pb))) {
          $rank=3;$why='Overlapping configured paths: '.$pa.' and '.$pb;
        } else {$rank=2;$why='Separate paths under '.$share.': '.$pa.' and '.$pb;}
        if ($rank>$match) {$match=$rank;$reason=$why;$first=$pa;$second=$pb;}
      }
      // Large sibling groups can be explored through their common share.
      if ($match<=2 && count($ids)>100) {
        $notices['siblings']='For shares with over 100 mappings, explore the share to see separate directories.';
        continue;
      }
      if($pair){$pair($a,$b,$match,$share,$first,$second);continue;}
      $group=[1=>'Same share name, different roots',2=>'Same share, separate paths',3=>'Overlapping paths',4=>'Same path'][$match];
      $link($a,$b,$group,$reason,$group);
    }
  }
}
