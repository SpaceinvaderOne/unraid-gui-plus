/* Local Explore search and keyboard navigation. GPL-3.0. */
(function(){
  'use strict';
  const prefs=window.gpExploreOptions||{};
  let pending,loadedAt=0;
  async function pages(){
    let data=document.getElementById('gp-destinations');
    if(!data){
      const response=await fetch('/GPExplore',{credentials:'same-origin',cache:'no-store'});
      if(!response.ok)throw Error('Page catalogue unavailable');
      const html=await response.text();
      const match=html.match(/<script type="application\/json" id="gp-destinations">([\s\S]*?)<\/script>/);
      if(!match)throw Error('Page catalogue unavailable');
      return JSON.parse(match[1]);
    }
    return JSON.parse(data.textContent);
  }
  // Expand path explanations only when an item is opened. Store each pair once.
  function installPairs(data){
    if(!data.pairs)return;
    const groups=['','Same share name, different roots','Same share, separate paths','Overlapping paths','Same path'];
    const byItem=new Map(),paths=data.pairPaths;
    for(const edge of data.pairs)for(const id of edge.slice(0,2)){
      if(!byItem.has(id))byItem.set(id,[]);byItem.get(id).push(edge);
    }
    for(const [id,edges] of byItem){
      const item=data.items[id],base=item.related||[];
      Object.defineProperty(item,'related',{configurable:true,enumerable:true,get(){
        const combined=new Map();
        for(const [a,b,rank,i,j] of edges){
          const other=data.items[a===id?b:a].id,pa=paths[i],pb=paths[j],group=groups[rank];
          const prefix=rank===1?'Matching share name, different path roots':rank===2?'Separate paths under '+pa.split('/')[3]:rank===3?'Overlapping configured paths':'Same configured path';
          const reason=prefix+': '+pa+(rank===4?'':' and '+pb),key=rank+':'+other;
          if(combined.has(key))combined.get(key).reason+='; '+reason;else combined.set(key,{id:other,group,reason});
        }
        const value=base.concat([...combined.values()]);Object.defineProperty(item,'related',{value,enumerable:true});return value;
      }});
    }
    delete data.pairs;delete data.pairPaths;
  }
  let searchPending,searchAt=0;
  window.gpExploreLoad=function(search=false){
    const now=Date.now();
    if(pending&&now-loadedAt<60000)return pending;
    if(search&&searchPending&&now-searchAt<60000)return searchPending;
    const job=Promise.all([fetch('/plugins/gui.plus/include/action.php?action=explore&view='+(search?'search':'compact'),{cache:'no-store'}).then(async r=>{
      if(!r.ok)throw Error('Could not read the server configuration.');return r.json();
    }),pages().catch(()=>null)]).then(([catalogue,links])=>{
      installPairs(catalogue);
      if(links)catalogue.items.push(...links);else catalogue.notices.push('Settings and Tools are unavailable.');
      return catalogue;
    }).catch(e=>{if(search)searchPending=null;else pending=null;throw e;});
    if(search){searchPending=job;searchAt=now;}else{pending=job;loadedAt=now;}
    return job;
  };
  const types={docker:'docker',vm:'vms',vms:'vms',share:'shares',shares:'shares',plugin:'plugins',plugins:'plugins',pool:'storage',disk:'disks',network:'networks',settings:'settings',tools:'tools'};
  const text=new WeakMap();
  window.gpExploreMatch=function(item,query){
    let q=query.toLowerCase().trim();
    const prefix=q.match(/^([a-z]+):\s*(.*)$/);
    if(prefix&&Object.hasOwn(types,prefix[1])){if(types[prefix[1]]!==item.type)return false;q=prefix[2];}
    else if(prefix&&prefix[1]==='author')return item.type==='plugins'&&String(item.fields?.Author||'').toLowerCase().includes(prefix[2]);
    if(q.startsWith('#'))return (item.tags||[]).some(t=>t.toLowerCase().includes(q.slice(1)));
    const port=q.match(/^(?:port:)?(\d{1,5})$/);
    if(port&&+port[1]>0&&+port[1]<=65535&&(item.ports||[]).some(([a,b])=>+port[1]>=a&&+port[1]<=b))return true;
    if(q.startsWith('port:'))return false;
    if(!text.has(item))text.set(item,[item.name,item.type,item.description,item.status,...(item.tags||[]),...Object.values(item.fields||{}),...(item.paths||[]).flatMap(p=>[p.path,p.guest,p.label])].join(' ').toLowerCase());
    return q.split(/\s+/).every(word=>text.get(item).includes(word));
  };
  if(!prefs.icon&&!prefs.shortcut)return;
  let modal,query,results,info,items=[],active=0;
  function show(){
    const q=query.value.trim();results.replaceChildren();active=0;
    const hits=items.filter(i=>window.gpExploreMatch(i,q));
    if(q)hits.sort((a,b)=>Number(b.name.toLowerCase().startsWith(q.toLowerCase()))-Number(a.name.toLowerCase().startsWith(q.toLowerCase())));
    function option(label,href){const a=document.createElement('a');a.href=href;a.className='localURL';a.textContent=label;a.onclick=()=>modal.close();results.append(a);}
    if(q)hits.slice(0,9).forEach(i=>option(i.name+' · '+({vms:'VMs',docker:'Docker'}[i.type]||i.type),'/GPExplore#item='+encodeURIComponent(i.id)));
    option(q?'View all matches in Explore':'Browse Explore','/GPExplore#q='+encodeURIComponent(q));
    info.textContent=q?hits.length+(hits.length===1?' match':' matches')+' · ↑ ↓ to choose, Enter to explore':'Search by name, #tag or port:8080';
    results.firstChild.classList.add('chosen');
  }
  function open(){
    if(document.querySelector('dialog[open]'))return;
    if(!modal){
      modal=document.createElement('dialog');modal.id='gp-quick-search';modal.setAttribute('aria-label','Explore this server');
      query=document.createElement('input');query.type='search';query.placeholder='Search this server…';query.setAttribute('aria-label','Search this server');
      const close=document.createElement('button');close.type='button';close.textContent='Close';close.onclick=()=>modal.close();
      results=document.createElement('div');info=document.createElement('small');info.setAttribute('role','status');modal.append(query,close,results,info);document.body.append(modal);
      query.oninput=show;query.onkeydown=e=>{
        const links=results.children;if(!links.length)return;
        if(e.key==='Enter'){e.preventDefault();links[active].click();}
        if(['ArrowDown','ArrowUp'].includes(e.key)){
          e.preventDefault();links[active].classList.remove('chosen');active=(active+(e.key==='ArrowDown'?1:-1)+links.length)%links.length;
          links[active].classList.add('chosen');links[active].scrollIntoView({block:'nearest'});
        }
      };
    }
    modal.showModal();query.value='';query.focus();results.replaceChildren();info.textContent='Loading…';
    window.gpExploreLoad(true).then(data=>{items=data.items;show();}).catch(()=>{info.textContent='Could not load Explore. Close and try again.';});
  }
  if(prefs.shortcut)document.addEventListener('keydown',e=>{
    if((e.ctrlKey||e.metaKey)&&!e.altKey&&!e.shiftKey&&e.key.toLowerCase()==='k'&&!e.isComposing&&!e.target.closest('input,textarea,select,[contenteditable=true],dialog')){e.preventDefault();open();}
  });
  if(prefs.icon){
    const attach=()=>{
      const actions=document.querySelector('#header .uh-actions');if(!actions||actions.querySelector('#gp-open-search'))return;
      const b=document.createElement('button');b.type='button';b.id='gp-open-search';b.className='fa fa-search';b.title='Search this server';b.setAttribute('aria-label',b.title);b.onclick=open;actions.prepend(b);
    };
    function start(){attach();const header=document.querySelector('#header');if(header)new MutationObserver(attach).observe(header,{childList:true,subtree:true});}
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start);else start();
  }
})();
