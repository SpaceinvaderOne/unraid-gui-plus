<?php
/* GUI Plus Explore: configuration catalogue, not a filesystem index. GPL-3.0. */
require_once __DIR__.'/quick.php';
require_once __DIR__.'/storage.php';
require_once __DIR__.'/sharefilters.php';
require_once __DIR__.'/explore_sources.php';

function cts_explore_catalogue(string $view="full"): array {
  return cts_explore_build(cts_explore_sources(),$view);
}

function cts_explore_id(string $type, string $key): string {
  return $type.':'.rawurlencode($key);
}

function cts_explore_path(string $path): string {
  if (!str_starts_with($path,'/') || preg_match('~[\x00-\x1f\x7f]|(?:^|/)\.\.?(?:/|$)~',$path)) return '';
  return rtrim(preg_replace('~/+~','/',$path),'/') ?: '/';
}

function cts_explore_below(string $path, string $parent): bool {
  return $parent!=='' && ($path===$parent || str_starts_with($path,rtrim($parent,'/').'/'));
}

function cts_explore_pci_id(string $address): string {
  if (!preg_match('/^(?:([0-9a-f]{4}):)?([0-9a-f]{2}:[0-9a-f]{2}\.[0-7])$/iD',$address,$m)) return '';
  return strtolower(($m[1] ?: '0000').':'.$m[2]);
}

function cts_explore_origin(string $url): string {
  // Never return query strings, fragments, credentials or application tokens.
  return preg_match('~^https?://(?:[a-z0-9.-]+|\[[a-f0-9:]+\])(?::[0-9]{1,5})?/?$~iD',$url) && filter_var($url,FILTER_VALIDATE_URL) ? $url : '';
}

function cts_explore_build(array $data,string $view="full"): array {
  $items=[];$edges=[];$paths=[];$notices=$data['notices']??[];
  $put=function(string $type,string $key,string $name,array $values=[])use(&$items):string {
    $id=cts_explore_id($type,$key);
    $items[$id]=['id'=>$id,'type'=>$type,'name'=>$name]+$values;
    return $id;
  };
  $edgeBudget=20000;
  $link=function(string $from,string $to,string $group,string $reason,string $back,string $reverse='')use(&$edges,&$edgeBudget,&$notices):void {
    if ($from===$to || $edgeBudget<0) return;
    if (--$edgeBudget<0) {
      $notices[]='Some relationships are omitted from this large catalogue. Check the original mappings.';
      return;
    }
    $edges[$from][$group][$to][$reason]=true;
    $edges[$to][$back][$from][$reverse ?: $reason]=true;
  };
  $observe=function(string $id,string $text)use(&$items):void {
    if (!in_array($text,$items[$id]['observations']??[],true)) $items[$id]['observations'][]=$text;
  };
  $disks=$data['disks']??[];$roots=['user'=>'','user0'=>''];$scopes=[];
  foreach ($disks as $name=>$d) {
    if(gp_dedicated_boot($disks,(string)$name))continue;
    if (($d['type']??'')==='Data') {
      $scopes['Array']=true;$roots[$name]='Array';
    } elseif (($d['type']??'')==='Cache' && (isset($d['fsStatus'])||isset($d['devices']))) {
      $scopes[$name]=true;$roots[$name]=$name;
    }
  }
  foreach ($scopes as $scope=>$_) {
    $totals=cts_storage_totals($disks,(string)$scope);
    $id=$put('storage',(string)$scope,(string)$scope,['status'=>!$totals['count']?'Unavailable':($totals['partial']?'Partial':'Mounted'),
      'fields'=>['Type'=>$scope==='Array'?'Array':'Pool'],'links'=>[['label'=>'Show in Main','url'=>'/Main']]]);
    if ($totals['count']) {
      $items[$id]['used']=$totals['used'];$items[$id]['capacity']=$totals['total'];
      if ($scope!=='Array') $items[$id]['paths'][]=['label'=>'Pool','path'=>'/mnt/'.$scope,'folder'=>'/mnt/'.$scope,'access'=>'','guest'=>''];
    }
    if ($totals['partial']) $observe($id,'Figures cover only mounted filesystems with available statistics.');
  }
  $shares=$data['shares']??[];
  $shareMeta=cts_share_filter_metadata($shares,$data['smb']??[],$data['nfs']??[],$data['var']??[]);
  foreach ($shares as $name=>$s) {
    $name=(string)$name;
    if ($name==='' || str_contains($name,'/') || $name==='.' || $name==='..') continue;
    $m=$shareMeta[$name];$fields=[];
    foreach ($m['storage'] as $i=>$storage) $fields[$i?'Secondary storage':'Primary storage']=(string)$storage;
    foreach (['smb','nfs'] as $protocol) {
      $enabled=$data['var']['share'.strtoupper($protocol).'Enabled']??'';
      $fields[strtoupper($protocol).' export']=$enabled===''||($enabled==='yes'&&!isset($data[$protocol][$name]['export']))?'Unknown':($m[$protocol]?'Yes':'No');
    }
    $dir='/mnt/user/'.$name;
    $id=$put('shares',$name,$name,['tagKey'=>$name,'configured'=>$m['storage'],'fields'=>$fields,
      'paths'=>[['label'=>'User share','path'=>$dir,'folder'=>$dir,'access'=>'','guest'=>'']],
      'links'=>[['label'=>'Share settings','url'=>'/Shares/Share?name='.rawurlencode($name)]]]);
    foreach ($m['storage'] as $i=>$storage) {
      $role=$i?'Secondary':'Primary';
      $link($id,cts_explore_id('storage',$storage),'Configured storage',$role.' storage, not a file location','Configured shares',$role.' storage for this share');
    }
    if (count($m['storage'])>1) $observe($id,'Two storage locations are configured. This does not locate individual files.');
  }
  $appRoot=cts_explore_path((string)($data['appRoot']??''));
  $map=function(string $id,string $raw,string $guest,string $access,string $label,bool $file=false)use(&$items,&$paths,$roots,$shares,$shareMeta,$appRoot,$link,$observe):void {
    $path=cts_explore_path($raw);
    if (!$path) return;
    $type=$items[$id]['type'];$back=$type==='docker'?'Container mappings':'VM references';
    $parts=explode('/',ltrim($path,'/'));$root=$parts[1]??'';$share=$parts[2]??'';
    $storage=($parts[0]??'')==='mnt' && isset($roots[$root]);
    if ($type==='docker' && $storage && cts_explore_below($path,$appRoot)) $label='Appdata';
    $folder=$storage?($file?dirname($path):$path):'';
    $items[$id]['paths'][]=['label'=>$label,'path'=>$path,'access'=>$access,'guest'=>$guest,'folder'=>$folder];
    $reason=$label.': '.$path.($guest!==''?' → '.$guest:'').($access!==''?' ('.$access.')':'');
    if ($storage && $roots[$root]!=='') {
      $link($id,cts_explore_id('storage',$roots[$root]),'Direct storage paths',$reason,'Direct paths',$reason);
      $observe($id,'A configured path references a disk or pool directly rather than a user share.');
    }
    if (!$file && (in_array($path,['/','/mnt'],true)||($storage && $share===''))) {
      $observe($id,'A parent directory is mapped: '.$path.'. This is not an explicit mapping of each share.');
      // The user-share tree is explicit. Physical disk roots do not establish which shares are on disk.
      if ($path==='/mnt/user' || $path==='/mnt' || $path==='/') foreach ($shares as $n=>$_) {
        $link($id,cts_explore_id('shares',$n),'Broader access',$reason,'Broader access','Parent mapping: '.$reason);
      }
      return;
    }
    if (!$storage || !isset($shares[$share])) return;
    $link($id,cts_explore_id('shares',$share),'Referenced shares',$reason,$back,$reason);
    if ($root==='user') foreach ($shareMeta[$share]['storage'] as $storage) {
      $link($id,cts_explore_id('storage',$storage),'Via configured shares',
        'Share '.$share.' references this storage. File placement is unknown.',
        $type==='docker'?'Containers via shares':'VMs via shares',
        'References '.$share.', configured for this storage. File placement is unknown.');
    }
    $paths[$share][$id][]=[$root,$path,$file];
  };
  $networks=[];$bridges=[];
  foreach ($data['networks']??[] as $network) {
    $name=(string)($network['Name']??'');if ($name==='') continue;
    $driver=(string)($network['Driver']??'');$parent=(string)($network['Options']['parent']??'');
    $fields=['Kind'=>'Docker network','Driver'=>$driver];if ($parent!=='') $fields['Parent interface']=$parent;
    $networks[$name]=$put('networks','docker:'.$name,$name,['fields'=>$fields]);
    if ($parent!=='') $bridges[$parent][]=$networks[$name];
  }
  $containers=[];$namespace=[];
  foreach ($data['docker']??[] as $c) {
    $name=ltrim((string)($c['Names'][0]??''),'/');if ($name==='') continue;
    $mode=(string)($c['HostConfig']['NetworkMode']??'');$image=(string)($c['Image']??'');
    $fields=['Image'=>$image,'Network mode'=>str_starts_with($mode,'container:')?'Shared network namespace':$mode];
    $ports=cts_container_port_ranges($c['Ports']??[],$mode);$published=[];
    if ($ports) foreach ($c['Ports'] as $port) {
      if (!cts_container_port_ranges([$port],$mode)) continue;
      $published[]=$port['PublicPort'].' → '.($port['PrivatePort']??'?').'/'.($port['Type']??'tcp');
    }
    if ($published) $fields['Published ports']=implode(', ',array_unique($published));
    $links=[['label'=>'Show in Docker','url'=>'/Docker']];
    $url=cts_explore_origin((string)($data['webui'][$name]['url']??''));
    if ($url && ($c['State']??'')==='running') $links[]=['label'=>'Open WebUI','url'=>$url];
    $id=$put('docker',$name,$name,['tagKey'=>$name,'status'=>ucfirst((string)($c['State']??'unknown')),'fields'=>$fields,'links'=>$links,'ports'=>$ports]);
    $containers[$name]=$id;if (!empty($c['Id'])) $containers[$c['Id']]=$id;
    if (str_starts_with($mode,'container:')) $namespace[$id]=substr($mode,10);
    if ($mode==='host') $observe($id,'Host networking does not report published port mappings.');
    foreach ($c['NetworkSettings']['Networks']??[] as $net=>$info) {
      $networks[$net]??=$put('networks','docker:'.$net,$net,['fields'=>['Kind'=>'Docker network']]);
      $ip=implode(', ',array_filter([$info['IPAddress']??'',$info['GlobalIPv6Address']??'']));
      if ($ip!=='') $items[$id]['fields']['Address on '.$net]=$ip;
      $link($id,$networks[$net],'Docker networks','Network attachment'.($ip?' · '.$ip:''),'Containers');
    }
    $items[$id]['mounts']=[];
    foreach ($c['Mounts']??[] as $m) {
      $kind=$m['Type']??'';$dest=(string)($m['Destination']??'');
      $access=isset($m['RW'])?($m['RW']?'Read/write':'Read only'):'Unknown';
      $host=$kind==='bind'?cts_explore_path((string)($m['Source']??'')):'';
      $label=match($kind){'bind'=>cts_explore_below($host,$appRoot)?'Appdata':'Bind mount','volume'=>'Docker volume','tmpfs'=>'Temporary memory mount',default=>'Other mount'};
      $guest=cts_explore_path($dest);
      if($guest!=='')$items[$id]['mounts'][]=['kind'=>$kind,'host'=>$host,'guest'=>$guest,'access'=>$access,'label'=>$label];
      if ($kind==='bind') $map($id,(string)($m['Source']??''),$dest,$access,'Bind mount');
      elseif ($kind==='volume'||$kind==='tmpfs') $items[$id]['fields']['Mount at '.$dest]=($kind==='volume'?'Docker volume '.($m['Name']??''):'Temporary memory mount').' ('.$access.')';
    }
  }
  foreach ($namespace as $from=>$target) {
    if (isset($containers[$target])) $link($from,$containers[$target],'Network namespace','Uses this container’s network namespace','Network namespace users','Shares this container’s network namespace');
    else $observe($from,'The configured network namespace target is not in the container list.');
  }
  cts_explore_domains($data,$items,$put,$link,$observe,$map,$bridges);
  $pairs=[];$pathIndex=[];
  if($view==='compact'){
    $ids=array_flip(array_keys($items));
    $pair=function($a,$b,$rank,$share,$pa,$pb)use(&$pairs,&$pathIndex,$ids){
      foreach([$pa,$pb] as $path)if(!isset($pathIndex[$path]))$pathIndex[$path]=count($pathIndex);
      $pairs[]=[$ids[$a],$ids[$b],$rank,$pathIndex[$pa],$pathIndex[$pb]];
    };
    cts_explore_related_paths($paths,$link,$notices,$pair);
  }elseif($view==='full')cts_explore_related_paths($paths,$link,$notices);
  foreach ($data['plugins']??[] as $filename=>$plugin) {
    $links=[['label'=>'Show in Plugins','url'=>'/Plugins']];$launch=trim((string)($plugin['launch']??''),'/');
    if (preg_match('~^(Settings|Tools)/[A-Za-z0-9_.-]+$~D',$launch) && !str_contains($launch,'..')) $links[]=['label'=>'Plugin settings','url'=>'/'.$launch];
    $put('plugins',(string)$filename,(string)(($plugin['name']??'')?:$filename),['tagKey'=>(string)$filename,'status'=>'Installed','links'=>$links,
      'fields'=>['Author'=>(string)($plugin['author']??''),'Version'=>(string)($plugin['version']??''),'Plugin file'=>(string)$filename]]);
  }
  foreach ($edges as $from=>$groups) if (isset($items[$from])) foreach ($groups as $group=>$targets) foreach ($targets as $to=>$reasons) {
    if (isset($items[$to])) $items[$from]['related'][]=['id'=>$to,'group'=>$group,'reason'=>implode('; ',array_keys($reasons))];
  }
  $out=['items'=>array_values($items),'notices'=>array_values(array_unique($notices))];
  if($pairs){$out['pairs']=$pairs;$out['pairPaths']=array_keys($pathIndex);}
  return $out;
}
