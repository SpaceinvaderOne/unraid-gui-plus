/* GUI Plus contextual links. Native menus retain their own actions. GPL-3.0. */
(function(){
  'use strict';
  const prefs=window.gpShortcuts,base=new URL('../',document.currentScript.src).href,version=new URL(document.currentScript.src).search;
  const key=(type,name)=>type+':'+encodeURIComponent(name).replace(/[!'()*]/g,c=>'%'+c.charCodeAt(0).toString(16).toUpperCase());
  const explore=id=>'/GPExplore#item='+encodeURIComponent(id);
  const paths=(ids,compare=false)=>'/GPExplore#'+new URLSearchParams({tool:compare?'compare':'mappings',ids:JSON.stringify(ids)});
  function node(tag,text,cls){const n=document.createElement(tag);if(text)n.textContent=text;if(cls)n.className=cls;return n;}
  function button(title,fn){const b=node('button',title);b.type='button';b.onclick=fn;return b;}
  function shortcut(title,url,icon='compass'){
    const a=node('a','','gp-shortcut localURL');a.title=title;a.setAttribute('aria-label',title);a.href=url;
    a.append(node('i','','fa fa-'+icon));return a;
  }
  function dialog(title){
    const d=node('dialog','','gp-shortcut-dialog'),bar=node('div','','gp-dialog-bar');
    bar.append(node('strong',title),button('Close',()=>d.close()));d.append(bar);d.onclose=()=>d.remove();document.body.append(d);d.showModal();return d;
  }
  let mappingScript;
  function loadMappings(){
    if(mappingScript)return mappingScript;
    for(const file of ['explore','mappings']){const link=node('link');link.rel='stylesheet';link.href=base+'css/'+file+'.css'+version;document.head.append(link);}
    mappingScript=new Promise((resolve,reject)=>{const script=node('script');script.src=base+'js/mappings.js'+version;script.onload=resolve;script.onerror=()=>{mappingScript=null;reject(Error('Cannot load path mappings.'));};document.head.append(script);});return mappingScript;
  }
  async function api(action,scope,operation,payload){
    const params=new URLSearchParams({action,scope});if(action==='explore')params.set('view','mappings');const options={cache:'no-store'};
    if(operation){params.set('csrf_token',window.csrf_token||'');params.set('operation',operation);params.set('payload',JSON.stringify(payload));options.method='POST';options.body=params;}
    const res=await fetch(base+'include/action.php'+(operation?'':'?'+params),options);const data=await res.json();
    if(!res.ok||data.error)throw Error(data.error||'Could not load information.');return data;
  }
  async function mappings(ids,compare=false){
    const d=dialog('Path mappings'),host=node('div','Loading mappings…');
    host.id='gp-explore';d.classList.add('gp-mapping-dialog');d.append(host);
    const full=node('a','Open in Explore ↗','localURL');full.hidden=true;d.firstChild.firstChild.after(full);
    try{
      const [data]=await Promise.all([api('explore','docker'),loadMappings()]);if(!d.open)return;
      const available=new Set(data.items.filter(i=>i.type==='docker').map(i=>i.id));
      const valid=ids.filter(id=>available.has(id));
      if(ids.length&&!valid.length)throw Error('Selected containers are no longer available.');
      window.gpMappings.mount(host,{items:data.items,containerId:valid[0],ids:compare?valid:[],compare,quick:true,
        onView:(comparing,selection,name)=>{
          full.href=paths(selection,comparing);full.hidden=false;
          d.firstChild.firstChild.textContent=comparing?'Compare mappings · '+selection.length+' selected':'Path mappings · '+name;
        }});
    }catch(e){host.textContent=e.message;}
  }
  window.gpOpenDockerMappings=name=>mappings([key('docker',name)]);
  async function tags(scope,id,name){
    const d=dialog('Edit tags · '+name),status=node('p','Loading tags…');status.setAttribute('role','status');d.append(status);
    try{
      let data=await api('dockertags',scope);if(!d.open)return;
      const row=data.containers.find(c=>c.key===id&&!c.missing);if(!row)throw Error('This item is no longer available.');
      const list=node('div','','gp-tag-choices');d.append(list);status.textContent='Changes save immediately on this server.';
      async function save(operation,payload){
        d.querySelectorAll('input,button').forEach(e=>e.disabled=true);status.textContent='Saving…';
        try{data=await api('dockertagschange',scope,operation,payload);paint();status.textContent='Tags saved';document.dispatchEvent(new Event('gp-tags-updated'));}
        catch(e){paint();status.textContent=e.message;}
        finally{d.querySelectorAll('input,button').forEach(e=>e.disabled=false);}
      }
      function paint(){
        const current=data.containers.find(c=>c.key===id);list.replaceChildren();
        for(const tag of data.tags){const label=node('label'),box=node('input');box.type='checkbox';box.checked=!!current?.tags.includes(tag.id);box.onchange=()=>save('assign',{names:[id],tags:[tag.id],mode:box.checked?'add':'remove'});const dot=node('i','','gp-tag-swatch');dot.dataset.color=tag.color||'neutral';dot.setAttribute('aria-hidden','true');label.append(box,dot,document.createTextNode(tag.name));list.append(label);}
      }
      paint();const create=node('input');create.type='text';create.maxLength=40;create.placeholder='New tag';create.setAttribute('aria-label','New tag');
      const add=()=>{if(create.value.trim())save('create',{name:create.value.trim(),nameFor:id}).then(()=>{create.value='';});};create.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();add();}};
      d.append(create,button('Create and add',add));
    }catch(e){status.textContent=e.message;}
  }
  function menu(e){
    const trigger=e.target.closest('span.hand[id]');if(!trigger)return;
    const docker=prefs.dockerMenu&&trigger.closest('#docker_list td.ct-name');
    const vm=prefs.vmMenu&&trigger.closest('#kvm_list td.vm-name');if(!docker&&!vm)return;
    const ul=document.getElementById('dropdown-'+trigger.id);if(!ul?.matches('ul.dropdown-context')||ul.querySelector('.gp-menu-entry'))return;
    const name=(docker||vm).querySelector(docker?'.appname':'.inner > a')?.textContent.trim();if(!name)return;
    const scope=docker?'docker':'vms',id=docker?name:trigger.id.replace(/^vm-/,'');
    if(vm&&!/^vm-[a-f0-9-]{36}$/i.test(trigger.id))return;
    const item=key(scope,id),entries=document.createDocumentFragment();entries.append(node('li','','divider'));
    function add(label,icon,action){
      const li=node('li','','gp-menu-entry'),a=node('a','','localURL');a.href=typeof action==='string'?action:'#';a.tabIndex=0;
      a.append(node('i','','fa fa-fw fa-lg fa-'+icon),document.createTextNode('\u00a0\u00a0'+label));
      if(typeof action==='function')a.onclick=event=>{event.preventDefault();action();};li.append(a);entries.append(li);
    }
    add('Explore','compass',explore(item));
    if(docker){add('Path mappings','exchange',()=>mappings([item]));add('Compare mappings','columns',()=>mappings([item],true));}
    add('Edit tags','tags',()=>tags(scope,id,name));ul.insertBefore(entries,ul.querySelector('.docker-dropdown-spacer'));
    ul.classList.add('gp-menu-extended');
    requestAnimationFrame(()=>{
      if(!ul.isConnected)return;
      const rect=ul.getBoundingClientRect(), bottom=innerHeight-36;
      if(rect.bottom>bottom){
        const top=Math.max(6,bottom-rect.height);
        ul.style.top=(ul.offsetTop+top-rect.top)+'px';
      }
    });
  }
  function compareControl(){
    const table=document.getElementById('docker_containers');if(!table)return;
    const line=document.querySelector('.cts-docker-heading')||table.closest('.content')?.querySelector('.title');
    if(!line||line.querySelector('.gp-compare'))return;
    const b=button('Compare mappings',()=>{
      const matches=window.gpDockerMatches;
      const ids=matches?.active?matches.names.map(n=>key('docker',n)):[];
      mappings(ids,true);
    });b.className='gp-compare';const title=line.querySelector('.left');if(title)title.after(b);else line.append(b);
    function sync(){const m=window.gpDockerMatches;b.disabled=!!m?.active&&!m.names.length;b.textContent=m?.active?'Compare filtered ('+m.names.length+')':'Compare mappings';}
    sync();document.addEventListener('gp-docker-filtered',sync);
  }
  function decorate(){
    if(prefs.shareLinks){
      for(const a of document.querySelectorAll('#shareslist a[href*="/Share?name="]')){
        const name=new URL(a.href).searchParams.get('name');if(name&&!a.parentElement.querySelector('.gp-shortcut'))a.after(shortcut('Explore '+name,explore(key('shares',name))));
      }
      const name=new URL(location.href).searchParams.get('name'),target=document.querySelector('select#primary[name=shareCachePool]')?.closest('.content')?.querySelector('.title .left');
      if(target&&name&&!target.querySelector('.gp-shortcut')){const a=shortcut('Explore share',explore(key('shares',name)));a.append(document.createTextNode(' Explore share'));target.append(a);}
    }
    if(prefs.storageLinks){
      for(const a of document.querySelectorAll('#array_devices a[href*="Device?name="],tbody[id^=pool_device] a[href*="Device?name="]')){
        const name=new URL(a.href).searchParams.get('name'),disk=a.closest('#array_devices');
        if(!name||a.classList.contains('pool-info')||a.parentElement.querySelector('.gp-shortcut'))continue;
        if(disk&&!/^disk\d+$/.test(name))continue;
        if(!disk&&(/\d$/.test(name)||name.includes('~')))continue;
        a.after(shortcut('Explore '+name,disk?'/GPExplore#tool=disks&disk='+name:explore(key('storage',name))));
      }
      for(const badge of document.querySelectorAll('#shareslist .gp-medium[data-location]:not([role])')){
        badge.setAttribute('role','link');badge.tabIndex=0;badge.title+=' · Explore storage';badge.onclick=()=>location.assign(explore(key('storage',badge.dataset.location)));badge.onkeydown=e=>{if(e.key==='Enter')badge.click();};
      }
    }
    if(prefs.pluginLinks){
      for(const row of document.querySelectorAll('#plugin_list>tr[id]')){
        const input=row.querySelector('input.remove'),name=input?.getAttribute('data');
        if(!name?.endsWith('.plg')||!row.cells[1]||row.querySelector('.gp-shortcut'))continue;
        const edit=button('',()=>tags('plugins',name,name.slice(0,-4)));edit.className='gp-shortcut fa fa-tags';edit.setAttribute('aria-label','Edit tags for '+name);edit.title='Edit tags';
        row.cells[1].append(shortcut('Explore '+name,explore(key('plugins',name))),edit);
      }
    }
  }
  function init(){
    if(window.gpRowTagPosition)document.addEventListener('gp-edit-row-tags',e=>tags('docker',e.detail,e.detail));
    if(prefs.dockerMenu||prefs.vmMenu)document.body.addEventListener('click',menu);
    if(prefs.dockerCompare)compareControl();
    if(prefs.shareLinks||prefs.storageLinks||prefs.pluginLinks){
      decorate();let pending=false;
      new MutationObserver(changes=>{if(pending||!changes.some(c=>[...c.addedNodes].some(n=>n.nodeType===1&&!n.classList.contains('gp-shortcut'))))return;
        pending=true;requestAnimationFrame(()=>{pending=false;decorate();});
      }).observe(document.getElementById('displaybox')||document.body,{childList:true,subtree:true});
    }
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
