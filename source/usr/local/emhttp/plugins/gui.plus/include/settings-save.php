<?php
/* Scoped settings writes. Never accept server or command drafts in an autosave. */
require_once __DIR__.'/config-write.php';
function gp_section_save(array $req): array {
  $scope=$req['scope']??'';
  $fields=[
    'preferences'=>['pinVisibility','dockerTagPosition','toolbar','storageInfo','explore','networkTools','bar.features','bar.quick','bar.markSelf','bar.status','bar.downStyle','bar.dockerUsage','bar.sharesStorage','bar.serverStorage'],
    'layout'=>['bar.order','bar.hidden','bar.spacing','bar.management','bar.icons','tabVisibility'],
    'entries'=>['servers','tabs']
  ];
  $patch=json_decode((string)($req['patch']??''),true);
  if(!is_string($scope)||!isset($fields[$scope])||!is_array($patch)||!$patch||array_diff(array_keys($patch),$fields[$scope]))return [400,['error'=>'Invalid settings selection.']];
  try{
    $lock=gp_config_lock();$cfg=gp_read_for_write();
    if(($req['revision']??'')!==hash('sha256',serialize($cfg)))return [409,['error'=>'Settings changed elsewhere. Copy any unfinished edits and reload.']];
    // Check every selected library before writing. Never copy pins or assignments
    // from the browser, and lock libraries in a stable order.
    $pins=[];$locks=[];$backups=[];$summaries=[];
    if(array_key_exists('pinVisibility',$patch)){
      require_once __DIR__.'/dockertags.php';
      $pins=$patch['pinVisibility'];unset($patch['pinVisibility']);
      $scopes=['docker','vms','shares','plugins'];
      if(!is_array($pins)||!$pins||array_diff(array_keys($pins),$scopes))return [400,['error'=>'Invalid quick filter selection.']];
      $previousScope=cts_tags_scope();
      foreach($scopes as $page){
        if(!array_key_exists($page,$pins))continue;
        $change=$pins[$page];
        if(!is_bool($change['enabled']??null)||!is_string($change['revision']??null))return [400,['error'=>'Invalid quick filter setting.']];
        cts_tags_select($page);$file=cts_tags_path();$dir=dirname($file);
        if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException();
        $handle=@fopen($file.'.lock','c');if(!$handle||!flock($handle,LOCK_EX))throw new RuntimeException();
        $locks[]=$handle;$raw=is_file($file)?file_get_contents($file):null;
        if($raw===false)throw new RuntimeException();
        $data=cts_tags_load();
        if(!hash_equals(cts_tags_revision($data),$change['revision']))return [409,['error'=>'Quick filters changed elsewhere. Reload before applying recommendations.']];
        $data['settings']['showPins']=$change['enabled'];
        $updates[$file]=[json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n",$raw];
        $summaries[$page]=gp_pin_summary($data);
      }
    }
    $pages=$scope==='entries';
    foreach($patch as $path=>$value){
      if($path==='tabVisibility'){
        // Only change visibility on saved entries, never copy drafts from the editor.
        if(!is_array($value))throw new InvalidArgumentException('Invalid tab visibility.');
        $index=array_flip(array_column($cfg['tabs'],'id'));
        foreach($value as $id=>$show){
          if(!isset($index[$id])||!is_bool($show))throw new InvalidArgumentException('Invalid tab visibility.');
          $i=$index[$id];
          if($cfg['tabs'][$i]['show']!==$show)$pages=true;
          $cfg['tabs'][$i]['show']=$show;
        }
      }elseif(str_starts_with($path,'bar.'))$cfg['bar'][substr($path,4)]=$value;
      else $cfg[$path]=$value;
    }
    $clean=gp_checked_config($cfg);
    if(isset($patch['bar.quick'])&&$clean['bar']['quick']!=$patch['bar.quick'])return [400,['error'=>'Check favourite names. Choose up to 30 per menu.']];
    try{
      foreach($updates??[] as $file=>[$json,$raw]){
        if(!cts_write_file($file,$json))throw new RuntimeException();
        $backups[$file]=$raw;
      }
      if($patch)gp_commit_config($clean,$pages);else $clean=$cfg;
    }catch(Throwable $e){
      foreach($backups as $file=>$raw){
        if($raw!==null)cts_write_file($file,$raw);
        elseif(file_get_contents($file)===$updates[$file][0])@unlink($file);
      }
      throw $e;
    }
    return [200,['config'=>$clean,'pinStates'=>$summaries,'revision'=>hash('sha256',serialize($clean)),
      'self'=>array_values(array_map(fn($s)=>$s['id'],array_filter($clean['servers'],fn($s)=>cts_is_self($s))))]];
  }catch(InvalidArgumentException $e){return [400,['error'=>$e->getMessage()]];}
  catch(Throwable $e){return [500,['error'=>'Could not complete the save. Reload to verify settings.']];}
  finally{if(isset($previousScope))cts_tags_select($previousScope);foreach($locks??[] as $handle)fclose($handle);if(isset($lock))fclose($lock);}
}
