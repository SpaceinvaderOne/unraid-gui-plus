<?php
/* Read only the repository and category fields of CA's local template cache.
 * Skip nested configuration without materialising or instantiating PHP objects.
 * GPL-3.0.
 */
function cts_ca_value(string $raw, int &$at, int $depth=0, bool $keep=false) {
  if ($depth>24 || $at>=strlen($raw)) throw new UnexpectedValueException();
  $type=$raw[$at++];
  if ($type==='N' && ($raw[$at++]??'')===';') return null;
  if (($raw[$at++]??'')!==':') throw new UnexpectedValueException();
  if (in_array($type,['i','b','d'],true)) {
    $end=strpos($raw,';',$at);
    if ($end===false || $end-$at>40) throw new UnexpectedValueException();
    $at=$end+1;return null;
  }
  if ($type!=='s' && $type!=='a') throw new UnexpectedValueException();
  $length=strspn($raw,'0123456789',$at);
  if (!$length || $length>8) throw new UnexpectedValueException();
  $n=(int)substr($raw,$at,$length);$at+=$length;
  if (($raw[$at++]??'')!==':') throw new UnexpectedValueException();
  if ($type==='s') {
    if (($raw[$at++]??'')!=='"' || substr($raw,$at+$n,2)!=='";') throw new UnexpectedValueException();
    $value=$keep && $n<=2048 ? substr($raw,$at,$n) : null;
    $at+=$n+2;return $value;
  }
  if ($n>50000 || ($raw[$at++]??'')!=='{') throw new UnexpectedValueException();
  $fields=[];
  for ($i=0;$i<$n;$i++) {
    $key=cts_ca_value($raw,$at,$depth+1,$depth===1);
    $wanted=$depth===1 && ($key==='Repository'||$key==='Category'||$key==='PluginURL');
    $value=cts_ca_value($raw,$at,$depth+1,$wanted);
    if ($wanted && is_string($value)) $fields[$key]=$value;
    if ($depth===0 && !empty($value['PluginURL']) && isset($value['Category'])) {
      $url=$value['PluginURL'];$name=basename((string)parse_url($url,PHP_URL_PATH));
      if (str_ends_with($name,'.plg')) $fields['@plugins'][$name][hash('sha256',$url)]=$value['Category'];
    } elseif ($depth===0 && isset($value['Repository'],$value['Category'])) {
      $repo=cts_tags_repo($value['Repository']);
      if ($repo!=='') $fields[$repo][]=$value['Category'];
    }
  }
  if (($raw[$at++]??'')!=='}') throw new UnexpectedValueException();
  return $fields;
}
function cts_ca_index(): array {
  $file=getenv('CTS_TAGS_CA')?:'/tmp/community.applications/tempFiles/templates_new.json';
  if (!is_file($file)||is_link($file)||filesize($file)>64*1024*1024) return [];
  static $cached=[];
  $key=$file.':'.filemtime($file).':'.filesize($file);
  if (isset($cached[$key])) return $cached[$key];
  $raw=@file_get_contents($file,false,null,0,64*1024*1024+1);
  if (!$raw || !str_starts_with($raw,'a:')) return [];
  try {
    $at=0;$index=cts_ca_value($raw,$at);
    return $cached[$key]=$at===strlen($raw)?$index:[];
  } catch (UnexpectedValueException $e) {return [];}
}
