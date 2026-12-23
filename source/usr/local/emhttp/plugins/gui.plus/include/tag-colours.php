<?php
/* Shared tag colours for the four independent libraries. GPL-3.0. */
function cts_tags_palette(): array {
  return [
    'colors'=>['blue','green','purple','orange','slate','cyan','gold','pink','teal','red','indigo','lime','violet','turquoise'],
    'categories'=>[
      'media'=>'purple','video'=>'violet','music'=>'pink','photos'=>'pink','books'=>'gold',
      'downloads'=>'orange','downloaders'=>'orange','network'=>'blue','web'=>'cyan','vpn'=>'teal',
      'ai'=>'pink','tools'=>'slate','utilities'=>'slate','productivity'=>'green','games'=>'indigo','gaming'=>'indigo',
      'backup'=>'gold','security'=>'red','cloud'=>'cyan','home automation'=>'teal','home'=>'teal',
      'drivers'=>'orange','crypto'=>'gold','databases'=>'turquoise','database'=>'turquoise','monitoring'=>'lime','development'=>'violet',
      'docker'=>'blue','system'=>'slate','vms'=>'purple','installation'=>'gold',
      'linux'=>'gold','ubuntu'=>'orange','debian'=>'red','fedora'=>'blue','arch linux'=>'cyan',
      'linux mint'=>'lime','centos'=>'purple','rocky linux'=>'teal','opensuse'=>'green','alpine'=>'indigo',
      'bsd'=>'red','freebsd'=>'red','openbsd'=>'gold','netbsd'=>'orange','windows'=>'blue','macos'=>'slate'
    ]
  ];
}

function cts_tags_valid_choice($choice): bool {
  return $choice==='auto'||$choice==='neutral'||in_array($choice,cts_tags_palette()['colors'],true);
}

// Resolve legacy records in memory. Only a normal save persists these suggestions;
// opening a page never writes to flash or rebalances existing automatic tags.
function cts_tags_colours(array &$d): void {
  $palette=cts_tags_palette();
  $usage=array_fill_keys($palette['colors'],0);
  $enabled=$d['settings']['autoColor']=($d['settings']['autoColor']??true)!==false;
  foreach($d['tags'] as $id=>$tag){
    $name=$tag['name'];
    $legacy=$tag['color']??'';
    $choice=$tag['choice']??(is_string($legacy)&&isset($usage[$legacy])?$legacy:'auto');
    if(!cts_tags_valid_choice($choice))$choice='auto';
    $auto=$palette['categories'][strtolower($name)]??($choice==='auto'?($tag['autoColor']??null):null);
    if(!is_string($auto)||!isset($usage[$auto]))$auto=null;
    $used=$choice==='auto'?$auto:$choice;
    if($used!==null&&isset($usage[$used]))$usage[$used]++;
    $d['tags'][$id]=['id'=>(string)$id,'name'=>$name,'choice'=>$choice,'autoColor'=>$auto];
  }
  foreach($d['tags'] as &$tag){
    if($tag['choice']==='auto'&&!$tag['autoColor']){
      $tag['autoColor']=array_search(min($usage),$usage,true);
      $usage[$tag['autoColor']]++;
    }
  }
  unset($tag);
  foreach($d['tags'] as &$tag){
    $tag['autoColor']??=array_search(min($usage),$usage,true);
    $tag['color']=$tag['choice']==='auto'?($enabled?$tag['autoColor']:'neutral'):$tag['choice'];
  }
}

function cts_tags_revision(array $d): string {
  return hash('sha256',cts_tags_scope().':'.json_encode($d,JSON_THROW_ON_ERROR));
}

function cts_tags_name($name): string {
  if(!is_string($name)||preg_match('/[\x00-\x1f]/',$name)||!preg_match('/^.{1,40}$/usD',trim($name)))
    throw new InvalidArgumentException('Use a tag name between 1 and 40 characters.');
  return trim($name);
}

// A complete draft must account for every saved tag exactly once. Temporary
// IDs are only valid within this request, including in its ordered pin list.
function cts_tags_manage(array &$d,array $p): void {
  if(($p['revision']??null)!==cts_tags_revision($d))
    throw new RuntimeException('Tags have changed. Reopen the manager and try again.');
  if(!is_bool($p['autoColor']??null))throw new InvalidArgumentException('Invalid automatic colour setting.');
  foreach(['tags','deleted','pins'] as $field){
    if(!is_array($p[$field]??null)||!array_is_list($p[$field])||count($p[$field])>100)
      throw new InvalidArgumentException('Expected a list of up to 100 tags.');
  }
  $remaining=$d['tags'];$tags=[];$ids=[];$names=[];$removed=[];
  foreach($p['deleted'] as $id){
    if(!is_string($id)||!isset($remaining[$id]))throw new InvalidArgumentException('Invalid deleted tag.');
    $removed[$id]=strtolower($remaining[$id]['name']);
    unset($remaining[$id]);
  }
  foreach($p['tags'] as $row){
    $key=$row['id']??null;$choice=$row['choice']??null;
    if(!is_string($key)||isset($ids[$key])||!cts_tags_valid_choice($choice))
      throw new InvalidArgumentException('Invalid tag or colour.');
    $name=cts_tags_name($row['name']??null);$lower=strtolower($name);
    if(isset($names[$lower]))throw new InvalidArgumentException('That tag name already exists.');
    $names[$lower]=true;
    if(isset($remaining[$key])){
      $id=$key;$old=$remaining[$id];unset($remaining[$id]);
      if(strtolower($old['name'])!==$lower)$removed[$id]=strtolower($old['name']);
    }elseif(preg_match('/^new-[1-9][0-9]*$/D',$key)){
      do{$id=bin2hex(random_bytes(6));}while(isset($d['tags'][$id])||isset($tags[$id]));
      $old=null;
    }else throw new InvalidArgumentException('Unknown tag.');
    $ids[$key]=$id;
    $tags[$id]=['id'=>$id,'name'=>$name,'choice'=>$choice];
    if($old&&!isset($removed[$id])&&$old['choice']==='auto'&&$choice==='auto')
      $tags[$id]['autoColor']=$old['autoColor'];
  }
  if($remaining)throw new InvalidArgumentException('The tag list is incomplete.');
  $pins=[];
  foreach($p['pins'] as $key){
    if(!is_string($key)||!isset($ids[$key])||isset($pins[$key]))throw new InvalidArgumentException('Invalid pinned tag.');
    $pins[$key]=$ids[$key];
  }
  foreach($d['assignments'] as $key=>&$assignment){
    foreach($assignment['tags'] as $id)if(isset($removed[$id]))$d['rejected'][$key][]=$removed[$id];
    $assignment['tags']=array_values(array_diff($assignment['tags'],$p['deleted']));
  }
  $d['tags']=$tags;
  $d['settings']['autoColor']=$p['autoColor'];
  // A tag rename or colour change must never re-enable hidden buttons.
  $unchanged=array_values($pins)===array_values(array_intersect($d['settings']['pins']??[],array_keys($tags)));
  if(!$unchanged)$d['settings']['showPins']=!empty($pins);
  $d['settings']['pins']=array_values($pins);
}
