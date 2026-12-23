<?php
/* GUI Plus: on-demand template suggestions, never a live dependency check. GPL-3.0. */
if (PHP_SAPI!=='cli' && realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}
require_once __DIR__.'/quick.php';
require_once __DIR__.'/explore_sources.php';


// Exact client settings only. Never guess from arbitrary *_PORT, bind, listen,
// server name, passwords or public application URLs.
const GP_APP_PAIRS = [
    'PAPERLESS_DBHOST' => ['database', 'PAPERLESS_DBPORT'],
    'DB_HOST'         => ['database', 'DB_PORT'],
    'DBHOST'          => ['database', 'DBPORT'],
    'DATABASE_HOST'   => ['database', 'DATABASE_PORT'],
    'PGHOST'          => ['postgres', 'PGPORT'],
    'POSTGRES_HOST'   => ['postgres', 'POSTGRES_PORT'],
    'MYSQL_HOST'      => ['mysql', 'MYSQL_PORT'],
    'MARIADB_HOST'    => ['mysql', 'MARIADB_PORT'],
    'REDIS_HOST'      => ['redis', 'REDIS_PORT', 'REDIS_HOST_PORT'],
];
const GP_APP_URL_KEYS = ['DATABASE_URL'=>'database', 'DB_URL'=>'database', 'REDIS_URL'=>'redis', 'PAPERLESS_REDIS'=>'redis'];
const GP_APP_SCHEMES = [
    'postgres'=>['postgres',5432], 'postgresql'=>['postgres',5432],
    'mysql'=>['mysql',3306], 'mariadb'=>['mysql',3306],
    'redis'=>['redis',6379], 'rediss'=>['redis',6379],
];

function gp_app_keys(): array {
    $names = array_keys(GP_APP_URL_KEYS);
    foreach (GP_APP_PAIRS as $host=>$fields) {
        $names[] = $host;
        array_push($names, ...array_slice($fields, 1));
    }
    return $names;
}

// One canonical host and one unambiguous decimal port. No name resolution.
function gp_app_endpoint(string $key, string $kind, string $authority, array $ports, ?int $default = null): ?array {
    if (!preg_match('/^([a-zA-Z0-9_.-]{1,253}|\[[0-9a-fA-F:]{2,39}\])(?::([1-9][0-9]{0,4}))?$/D', $authority, $m)) return null;
    $host = strtolower($m[1]);
    if ($host[0] === '[') {
        $ip = substr($host, 1, -1);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) return null;
        $host = inet_ntop(inet_pton($ip));
        if ($host === '::' || $host === '::1' || str_contains($host, '.')) return null;
    } elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        if (str_starts_with($host, '127.') || str_starts_with($host, '0.')) return null;
    } else {
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*$/D', $host)) return null;
        foreach (explode('.', $host) as $label) {
            if (!preg_match('/^[a-z0-9](?:[a-z0-9_-]{0,61}[a-z0-9])?$/D', $label)) return null;
        }
    }
    if (isset($m[2])) $ports[] = $m[2];
    $port = null;
    foreach ($ports as $raw) {
        if (!is_string($raw) || !preg_match('/^[1-9][0-9]{0,4}$/D', $raw) || (int)$raw > 65535) return null;
        if ($port !== null && $port !== (int)$raw) return null;
        $port = (int)$raw;
    }
    $port ??= $default;
    return $port === null ? null : compact('key','kind','host','port');
}

function gp_app_uri(string $key, string $family, string $value): ?array {
    // Reject multi-host strings and query overrides such as host, hostaddr,
    // service, port, socket or routing instructions. Never decode userinfo.
    if (strlen($value) > 4096 || preg_match('/[^\x21-\x7e]|%(?![a-fA-F0-9]{2})/', $value)) return null;
    if (!preg_match('~^([a-z]+)://([^/?#]+)(?:/([a-zA-Z0-9_.-]*))?(?:\?([^#]+))?$~iD', $value, $m)) return null;
    $scheme = strtolower($m[1]);
    if (!isset(GP_APP_SCHEMES[$scheme])) return null;
    [$kind,$default] = GP_APP_SCHEMES[$scheme];
    if (($kind === 'redis') !== ($family === 'redis')) return null;
    if ($kind === 'redis' && ($m[3] ?? '') !== '' && !ctype_digit($m[3])) return null;
    if (isset($m[4])) {
        foreach (explode('&', $m[4]) as $option) {
            if (!preg_match('/^(?:sslmode|ssl|schema|charset|connect_timeout)=[a-zA-Z0-9_.-]+$/D', $option)) return null;
        }
    }
    $authority = $m[2];
    if (str_contains($authority, '@')) {
        [$user,$authority] = explode('@', $authority, 2);
        if (!preg_match('/^[a-zA-Z0-9_.~%+!$&()*=-]+(?::[a-zA-Z0-9_.~%+!$&()*=:-]*)?$|^:[a-zA-Z0-9_.~%+!$&()*=:-]+$/D', $user)) return null;
    }
    return gp_app_endpoint($key, $kind, $authority, [], $default);
}

// The caller rejects duplicate template targets before constructing this map.
function gp_app_extract(array $env): array {
    $out = [];
    foreach (GP_APP_PAIRS as $key=>$fields) {
        if (!is_string($env[$key] ?? null)) continue;
        $ports = [];
        foreach (array_slice($fields, 1) as $portKey) {
            if (array_key_exists($portKey, $env)) $ports[] = $env[$portKey];
        }
        $endpoint = gp_app_endpoint($key,$fields[0],$env[$key],$ports);
        if ($endpoint) $out[] = $endpoint;
    }
    foreach (GP_APP_URL_KEYS as $key=>$family) {
        if (!is_string($env[$key] ?? null)) continue;
        $endpoint = gp_app_uri($key,$family,$env[$key]);
        if ($endpoint) $out[] = $endpoint;
    }
    return $out;
}

function gp_app_match(string $source,array $endpoint,array $nodes,array $local): ?array {
    $host=$endpoint['host']??null;
    $port=$endpoint['port']??null;
    $kind=$endpoint['kind']??null;
    if(!is_string($host)||!is_int($port)||$port<1||$port>65535||
       !in_array($kind,['postgres','mysql','redis','database'],true))return null;
    $eligible=static function($node): bool {
        $mode=$node['mode']??null;
        return is_string($mode)&&$mode!==''&&$mode!=='none'&&!str_starts_with($mode,'container:')&&!str_starts_with($mode,'service:');
    };
    $src=$nodes[$source]??null;
    if(!$eligible($src))return null;
    $host=strtolower($host);
    $ip=filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)!==false;
    if($ip){
        $first=(int)explode('.',$host,2)[0];
        if(!$first||$first===127||$first>=224||str_starts_with($host,'169.254.'))return null;
    }elseif(!preg_match('/^[a-z0-9_][a-z0-9_.-]{0,252}$/D',$host)||preg_match('/^[0-9.]+$/D',$host)||
        preg_match('/(^|\.)localhost\.?$/D',$host)||str_contains($host,'..'))return null;

    $published=$ip&&in_array($host,$local,true);
    $via=$published?'published':($ip?'address':'alias');
    $target=null;
    $mappedPort=null;
    foreach($nodes as $name=>$node){
        $name=(string)$name;
        $match=false;
        if($published){
            // A host address must have an explicit matching TCP publication.
            // Never infer the owning container from its internal port or image.
            foreach($node['ports']??[] as $binding){
                if(($binding['type']??null)!=='tcp'||($binding['public']??null)!==$port||
                   !in_array($binding['ip']??null,[$host,'0.0.0.0'],true))continue;
                $private=$binding['private']??null;
                if(!is_int($private)||$private<1||$private>65535||($mappedPort!==null&&$mappedPort!==$private))return null;
                $mappedPort=$private;
                $match=true;
            }
        }
        foreach($node['networks']??[] as $network=>$link){
            $driver=$link['driver']??'';
            $dedicated=in_array($driver,['macvlan','ipvlan'],true);
            if(!$dedicated&&$driver!=='bridge')continue;
            $shared=isset($src['networks'][$network])&&($src['networks'][$network]['driver']??null)===$driver;
            if($ip){
                if(($link['ip']??null)!==$host)continue;
                // A duplicate address or a server/container collision is ambiguous.
                if($published||(!$shared&&!$dedicated))return null;
                $match=true;
            }elseif($shared&&!in_array($network,['bridge','host','none'],true)){
                if(strtolower($name)===$host)$match=true;
                foreach($link['aliases']??[] as $alias)if(is_string($alias)&&strtolower($alias)===$host)$match=true;
            }
        }
        if(!$match)continue;
        if(!$eligible($node)||$name===$source||($target!==null&&$target!==$name))return null;
        $target=$name;
    }
    return $target===null?null:['target'=>$target,'via'=>$via];
}

function gp_app_image_repo(string $image): string {
    $repo=strtolower(explode('@',$image,2)[0]);
    if (preg_match('/^sha256:[0-9a-f]{64}$/D',$repo)) return $repo;
    $repo=preg_replace('~:[^/:]+$~D','',$repo);
    if (strlen($repo)>255 || !preg_match('~^(?:[a-z0-9.-]+:[0-9]{1,5}/)?[a-z0-9][a-z0-9._-]*(?:/[a-z0-9][a-z0-9._-]*)*$~D',$repo)) return '';
    return $repo;
}
function gp_app_template(string $xml,array $keys,?string &$candidate=null): ?array {
    $candidate=null;
    if (strlen($xml)>1048576 || str_contains($xml,"\0") || stripos($xml,'<!DOCTYPE')!==false || stripos($xml,'<!ENTITY')!==false) return null;
    $doc=@simplexml_load_string($xml,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOCDATA);
    if (!$doc || $doc->getName()!=='Container' || count($doc->Name)!==1) return null;
    $name=(string)$doc->Name;
    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,254}$/D',$name)) return null;
    $candidate=$name;
    if(count($doc->Repository)>1)return null;
    $env=[];
    foreach ($doc->Config as $entry) {
        $key=(string)$entry['Target'];
        if ((string)$entry['Type']!=='Variable' || !in_array($key,$keys,true)) continue;
        if (array_key_exists($key,$env) || strlen((string)$entry)>4096 || $entry->count()) return null;
        $env[$key]=(string)$entry;
    }
    return [$name,$env,gp_app_image_repo((string)$doc->Repository)];
}
function gp_app_templates(): array {
    $templates=[];$keys=gp_app_keys();$remaining=16777216;
    $dir='/boot/config/plugins/dockerMan/templates-user';
    if (realpath($dir)!==$dir) return [];
    $paths=glob($dir.'/*.xml',GLOB_NOSORT);
    if (!$paths || count($paths)>2048) return [];
    foreach ($paths as $path) {
        if (is_link($path)||!is_file($path)) continue;
        $xml=@file_get_contents($path,false,null,0,1048577);
        if ($xml===false || ($remaining-=strlen($xml))<0) return [];
        $item=gp_app_template($xml,$keys,$candidate);
        if (!$item){if($candidate!==null)$templates[$candidate]=null;continue;}
        [$name,$env,$repo]=$item;
        $templates[$name]=array_key_exists($name,$templates)?null:compact('repo','env');
    }
    return array_filter($templates,'is_array');
}

// The only outward-facing data is the node identity and the sanitised edge.
// Compare the template to the container's configured endpoint, ignoring passwords.
function gp_app_detect(array $rows,array $templates,array $local): array {
    $nodes=[];$suggestions=[];
    foreach ($rows as $name=>$r) $nodes[$name]=['id'=>$r['id'],'repo'=>$r['repo']];
    ksort($nodes,SORT_STRING);
    foreach (array_intersect_key($templates,$nodes) as $source=>$template) {
        $from=(string)$source;
        if (empty($template['repo']) || $template['repo']!==$nodes[$from]['repo']) continue;
        $actual=gp_app_extract($rows[$source]['env']??[]);
        foreach (gp_app_extract($template['env']) as $ep) {
            if (!in_array($ep,$actual,true)) continue;
            $result=gp_app_match($from,$ep,$rows,$local);
            if (!$result) continue;
            $to=$result['target'];$via=$result['via'];$kind=$ep['kind'];$port=$ep['port'];
            if ($via==='published' && ($rows[$to]['mode']==='host'||!in_array('bridge',array_column($rows[$to]['networks'],'driver'),true))) continue;
            $fingerprint=hash('sha256',json_encode([$from,$nodes[$from]['repo'],$to,$nodes[$to]['repo'],$kind,$via,$ep['host'],$port],JSON_THROW_ON_ERROR));
            $suggestions[$fingerprint]=compact('from','to','kind','via','port','fingerprint');
        }
    }
    ksort($suggestions,SORT_STRING);
    return ['nodes'=>$nodes,'suggestions'=>array_values($suggestions)];
}

function gp_app_command(array $args): string {
    $proc=@proc_open(['/usr/bin/timeout','-k','1','5',...$args],[['file','/dev/null','r'],['pipe','w'],['file','/dev/null','w']],$pipes,'/',['PATH'=>'/usr/bin:/bin:/usr/sbin:/sbin','LC_ALL'=>'C']);
    if (!$proc) throw new RuntimeException();
    $out=stream_get_contents($pipes[1],8388609);fclose($pipes[1]);$code=proc_close($proc);
    if ($code || $out===false || strlen($out)>8388608) throw new RuntimeException();
    return $out;
}

// Use a constant Go template without user input. Only the exact recognised
// keys reach PHP. Docker metadata and temporary values stay in process memory.
function gp_app_projection(): string {
    $checks=[];
    foreach(gp_app_keys() as $key)$checks[]='"'.$key.'"';
    $filter='{{range $entry := .Config.Env}}{{if eq (index (split $entry "=") 0) '.implode(' ',$checks).'}}{{json $entry}}{{"\\t"}}{{end}}{{end}}';
    return implode("\t",['{{json .Id}}','{{json .Name}}','{{json .Config.Image}}','{{json .Image}}','{{json .State.Running}}','{{json .HostConfig.NetworkMode}}','{{json .NetworkSettings.Networks}}','{{json .HostConfig.PortBindings}}','{{json .NetworkSettings.Ports}}',$filter.'null']);
}
function gp_app_projected_row(string $line,array $networks): array {
    $parts=explode("\t",$line);
    if(count($parts)<10||array_pop($parts)!=='null')throw new RuntimeException();
    [$id,$rawName,$image,$digest,$active,$mode,$nets,$configured,$live]=array_map(static fn($s)=>json_decode($s,true,32,JSON_THROW_ON_ERROR),array_splice($parts,0,9));
    $name=ltrim($rawName,'/');$repo=gp_app_image_repo($image)?:gp_app_image_repo($digest);
    if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,254}$/D',$name)||!preg_match('/^[a-f0-9]{64}$/D',$id)||!$repo||!is_bool($active)||!is_string($mode))throw new RuntimeException();
    $allowed=gp_app_keys();$env=[];
    foreach($parts as $entry){
        $v=json_decode($entry,true,2,JSON_THROW_ON_ERROR);
        if(!is_string($v)||!str_contains($v,'=')){$env=[];break;}
        [$k,$value]=explode('=',$v,2);
        if(!in_array($k,$allowed,true)||isset($env[$k])||strlen($value)>4096){$env=[];break;}
        $env[$k]=$value;
    }
    $links=[];$ports=[];
    foreach($nets??[] as $key=>$net){
        $links[$key]=['ip'=>($net['IPAddress']??'')?:($net['IPAMConfig']['IPv4Address']??''),'aliases'=>$net['Aliases']??[],'driver'=>$networks[$net['NetworkID']??'']??''];
    }
    foreach(($active?$live:$configured)??[] as $to=>$bindings){
        if(!preg_match('~^(\d+)/tcp$~D',$to,$m))continue;
        foreach($bindings??[] as $binding){
            $port=$binding['HostPort']??'';if(!ctype_digit($port)||(int)$port<1||(int)$port>65535)continue;
            $ports[]=['ip'=>($binding['HostIp']??'')?:'0.0.0.0','public'=>(int)$port,'private'=>(int)$m[1],'type'=>'tcp'];
        }
    }
    return [$name,compact('id','repo','mode','env','ports')+['networks'=>$links]];
}
function gp_app_inventory(): array {
    $empty=['nodes'=>[],'suggestions'=>[]];
    if (!cts_service_running('/var/run/dockerd.pid')) return $empty;
    try {
        $ips=json_decode(gp_app_command(['/sbin/ip','-j','-4','addr','show']),true,24,JSON_THROW_ON_ERROR);
        $local=[];
        foreach ($ips as $if)foreach($if['addr_info']??[] as $a)if(($a['scope']??'')==='global')$local[]=$a['local'];
        $networks=array_column(cts_explore_engine('networks'),'Driver','Id');
        $ids=[];
        foreach(cts_explore_engine('containers/json?all=1') as $c){
            if(!preg_match('/^[a-f0-9]{64}$/D',$c['Id']))return $empty;
            $ids[]=$c['Id'];
        }
        if(!$ids||count($ids)>1024)return $empty;
        $rows=[];$remaining=16777216;
        foreach (array_chunk($ids,128) as $chunk){
            $text=gp_app_command(['/usr/bin/docker','--host','unix:///var/run/docker.sock','inspect','--type','container','--format',gp_app_projection(),...$chunk]);
            if(($remaining-=strlen($text))<0)return $empty;
            $expected=array_fill_keys($chunk,true);
            foreach(explode("\n",rtrim($text,"\n")) as $line){
                [$name,$node]=gp_app_projected_row($line,$networks);
                if(!isset($expected[$node['id']])||isset($rows[$name]))return $empty;
                unset($expected[$node['id']]);$rows[$name]=$node;
            }
            if($expected)return $empty;
        }
        return gp_app_detect($rows,gp_app_templates(),$local);
    } catch(Throwable $e){return $empty;}
}
