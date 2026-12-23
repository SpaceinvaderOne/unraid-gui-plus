<?php
/* Scope-specific inventory and category sources. GPL-3.0. */
function cts_tags_os(string $os): array {
  $os=strtolower(trim($os));
  $linux=['ubuntu'=>'Ubuntu','debian'=>'Debian','fedora'=>'Fedora','arch'=>'Arch Linux','archlinux'=>'Arch Linux','linuxmint'=>'Linux Mint','centos'=>'CentOS','rocky'=>'Rocky Linux','opensuse'=>'openSUSE','alpine'=>'Alpine','linux'=>'Linux'];
  if(isset($linux[$os]))return array_values(array_unique(['Linux',$linux[$os]]));
  if(in_array($os,['freebsd','openbsd','netbsd'],true))return ['BSD',ucfirst(substr($os,0,-3)).'BSD'];
  if(preg_match('/^win(dows)?[ _-]?(xp|vista|7|8|8.1|10|11|server|20\d\d)?$/D',$os))return ['Windows'];
  if(in_array($os,['osx','macos','macosx'],true))return ['macOS'];
  return [];
}
function cts_tags_vm_rows(): array {
  $lv=cts_libvirt();if(!$lv)throw new RuntimeException('VM Manager is unavailable. Saved tags are unchanged.');
  $out=[];
  foreach($lv->get_domains()?:[] as $name){
    $raw=(string)$lv->domain_get_xml($name);
    if(stripos($raw,'<!DOCTYPE')!==false)continue;
    $xml=@simplexml_load_string($raw,'SimpleXMLElement',LIBXML_NONET);
    if(!$xml)continue;$id=strtolower(trim((string)$xml->uuid));
    if(!preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D',$id))continue;
    $meta=$xml->xpath('/domain/metadata/*[@os]');$os=(string)($meta[0]['os']??'');$cats=cts_tags_os($os);
    $out[]=['key'=>$id,'name'=>(string)$name,'repository'=>$cats?end($cats):'Unknown','suggest'=>$cats];
  }
  return $out;
}
function cts_tags_share_rows(): array {
  $base=getenv('CTS_TAGS_BOOT')?:'/boot/config';$ram=getenv('CTS_TAGS_RAM')?:'/var/local/emhttp';
  $shares=@parse_ini_file($ram.'/shares.ini',true,INI_SCANNER_RAW);
  if(!is_array($shares))throw new RuntimeException('Share information is unavailable.');
  $locations=['user','user0'];
  foreach(@parse_ini_file($ram.'/disks.ini',true,INI_SCANNER_RAW)?:[] as $disk){
    if(in_array($disk['type']??'',['Data','Cache'],true)&&!empty($disk['name']))$locations[]=$disk['name'];
  }
  $categories=[];
  $keys=['docker.cfg'=>['DOCKER_APP_CONFIG_PATH'=>'Docker','DOCKER_IMAGE_FILE'=>'System'], 'domain.cfg'=>['IMAGE_FILE'=>'System','DOMAINDIR'=>'VMs','MEDIADIR'=>'Installation']];
  foreach($keys as $file=>$fields){
    $config=@parse_ini_file($base.'/'.$file,false,INI_SCANNER_RAW)?:[];
    foreach($fields as $field=>$category){
      $path=$config[$field]??'';
      if(!preg_match('#^/mnt/([^/]+)/([^/]+)(?:/|$)#D',$path,$m)||!in_array($m[1],$locations,true)||in_array('..',explode('/',$path),true))continue;
      $categories[$m[2]][]=$category;
    }
  }
  $rows=[];foreach($shares as $key=>$share){$name=(string)($share['name']??$key);$rows[]=['name'=>$name,'repository'=>'User share','suggest'=>array_values(array_unique($categories[$name]??[]))];}return $rows;
}
function cts_tags_plugin_rows(): array {
  $root=getenv('CTS_TAGS_PLUGINS')?:'/var/log/plugins';$doc=getenv('CTS_TAGS_DOC')?:'/usr/local/emhttp/plugins';
  if(!is_dir($root))throw new RuntimeException('Plugin information is unavailable.');
  $rows=[];
  foreach(glob($root.'/*.plg')?:[] as $file){
    $filename=basename($file);$stem=basename($file,'.plg');if(in_array($stem,['unRAIDServer','unRAIDServerPlus','unRAIDServerPro'],true))continue;
    $raw=(string)@file_get_contents($file,false,null,0,65536);
    preg_match('/<PLUGIN\s+([^>]+)>/i',$raw,$m);$header=$m[1]??'';
    $field=static function($key)use($header,$raw){
      if(!preg_match('~(?:^|\s)'.preg_quote($key,'~').'\s*=\s*(["\x27])(.*?)\1~i',$header,$match))return '';
      $v=$match[2];
      for($i=0;$i<4&&str_contains($v,'&');$i++){
        $v=preg_replace_callback('~&([\w.-]+);~',static function($e)use($raw){
          return preg_match('~<!ENTITY\s+'.preg_quote($e[1],'~').'\s+(["\x27])([^"\x27]{0,500})\1\s*>~',$raw,$m)?$m[2]:'';
        },substr($v,0,1024),16);
      }
      return substr($v,0,1024);
    };
    $name=$field('name')?:$stem;$title=$name;
    if(preg_match('/^[\w.-]+$/D',$name)&&$name!=='..'){
      $readme=(string)@file_get_contents($doc.'/'.$name.'/README.md',false,null,0,2048);
      if(preg_match('/^(?:\*\*([^*\r\n]+)\*\*|#{1,6}\s+([^\r\n]+))/m',$readme,$match))$title=trim(strip_tags($match[1]?:$match[2]));
    }
    $rows[]=['name'=>$title,'key'=>$filename,'repository'=>$filename,'alias'=>$name,'urlHash'=>hash('sha256',$field('pluginURL'))];
  }
  return $rows;
}
function cts_tags_categories_for(string $raw,string $detail): array {
  $map=['MediaApp'=>'Media','MediaServer'=>'Media','Downloaders'=>'Downloads','Network'=>'Network','AI'=>'AI','Tools'=>'Tools','Productivity'=>'Productivity','GameServers'=>'Games','Backup'=>'Backup','Security'=>'Security','Cloud'=>'Cloud','HomeAutomation'=>'Home automation','Drivers'=>'Drivers','Crypto'=>'Crypto','Home'=>'Home','Photos'=>'Photos','Databases'=>'Databases'];
  $tags=[];
  foreach(preg_split('/\s+/',trim($raw)) as $cat){
    $parts=explode(':',str_replace('Tools:SystemTools:System','Tools:System',$cat));$parent=$map[$parts[0]]??'';if(!$parent)continue;
    $leaf=$parts[1]??'';if($leaf==='Other'||!preg_match('/^[A-Za-z0-9_-]{1,32}$/D',$leaf))$leaf='';
    if(!$leaf||$detail!=='detailed')$tags[]=$parent;
    if($leaf&&$detail!=='general')$tags[]=$leaf;
  }
  return array_values(array_unique($tags));
}
