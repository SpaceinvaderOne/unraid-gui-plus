/* GUI Plus Explore: questions about local configuration. GPL-3.0. */
(function () {
  'use strict';
  const sessions = new WeakMap();
  const questions = {
    Storage: [
      ['access','Which containers map a share?'],
      ['shareVM','Which VMs reference a share?'],
      ['onDisk','Which shares have data on a disk?'],
      ['outside','Which shares have data outside their configured storage?'],
      ['common','Which containers map the same or overlapping paths?']
    ],
    Docker: [
      ['applications','Which containers depend on each other?'],
      ['namespace','Which containers share another container’s network?'],
      ['ports','Which containers publish a port?'],
      ['image','Which containers use the same image reference?'],
      ['broad','Which containers map a whole storage tree?']
    ],
    'Virtual machines': [
      ['disks','Where are VM disks configured?'],
      ['pci','Which VMs use a PCI device?'],
      ['iso','Which VMs have optical media attached?']
    ],
    Networks: [
      ['network','Which containers connect to a Docker network?'],
      ['bridge','Which VMs connect to a bridge or virtual network?']
    ]
  };
  function element(type, cls, text) {
    const n=document.createElement(type);
    if(cls)n.className=cls;
    if(text!=null)n.textContent=text;
    return n;
  }
  function button(text,fn,cls='') {
    const b=element('button',cls,text);b.type='button';b.addEventListener('click',fn);return b;
  }
  const bytes = n => {
    const units=['B','KB','MB','GB','TB','PB'];let i=0;
    while(n>=1000&&i<units.length-1){i++;n/=1000;}
    return n.toLocaleString(undefined,{maximumFractionDigits:2})+' '+units[i];
  };
  const reasons=(i,group)=>(i.related||[]).filter(e=>e.group===group);
  const paths=i=>i.paths||[];
  const sortByName=(a,b)=>a.name.localeCompare(b.name,undefined,{numeric:true,sensitivity:'base'});
  const locationLabel=n=>/^disk\d+$/.test(n)?'Disk '+n.slice(4):n;
  function mount(host,ctx) {
    const {items,open,back,compare,disk}=ctx;
    const session=sessions.get(items)||{category:'Storage',question:'access',answers:{}};
    sessions.set(items,session);
    const byId=new Map(items.map(i=>[i.id,i]));
    const ofType=t=>items.filter(i=>i.type===t).sort(sortByName);
    const shares=ofType('shares'),docker=ofType('docker'),vms=ofType('vms'),storage=ofType('storage');
    let initialName='';
    if(ctx.applications===true){
      session.category='Docker';session.question='applications';
      initialName=typeof ctx.container==='string'?ctx.container:'';
      session.answers.applications={item:docker.find(i=>i.name===initialName)?.id||''};
    }
    const array=storage.find(i=>i.name==='Array');
    const disks=(array?.disks||[]).filter(d=>/^disk\d+$/.test(d.name)).sort(sortByName);
    const roots=new Set(['user','user0',...disks.map(d=>d.name),...storage.filter(s=>s!==array).map(s=>s.name)]);
    const wide=p=>p==='/'||p==='/mnt'||(p.startsWith('/mnt/')&&roots.has(p.slice(5)));
    const shell=element('div','gpr'),header=element('div','gpe-line');
    header.append(button('‹ Overview',back),element('h2','','Relationships'));
    const tabs=element('div','gpe-line');tabs.setAttribute('role','group');tabs.setAttribute('aria-label','Question categories');
    const split=element('div','gpr-split'),nav=element('nav','gpe-card gpr-questions'),main=element('div','gpe-card gpr-answer');
    nav.setAttribute('aria-label','Questions');split.append(nav,main);shell.append(header,tabs,split);host.replaceChildren(shell);
    let refreshSummary;
    shell.addEventListener('gp-app-refresh',()=>refreshSummary?.());
    function choose(category,key){
      if(key==='applications')session.answers.applications={};
      session.category=category;session.question=key;draw();
    }
    for(const [category,qs] of Object.entries(questions)){
      const b=button(category,()=>choose(category,qs[0][0]));b.dataset.category=category;tabs.append(b);
    }
    shell.addEventListener('gp-usage-updated',()=>{if(['onDisk','outside'].includes(session.question))draw();});
    function draw(){
      refreshSummary=null;
      const key=session.question,qs=questions[session.category];
      for(const b of tabs.children)b.setAttribute('aria-pressed',String(b.dataset.category===session.category));
      if(nav.dataset.category!==session.category){
        nav.dataset.category=session.category;nav.replaceChildren();
        for(const [id,q] of qs){const b=button(q,()=>choose(session.category,id));b.dataset.question=id;nav.append(b);}
      }
      for(const b of nav.children)b.setAttribute('aria-pressed',String(b.dataset.question===key));
      const title=element('h3','',qs.find(([id])=>id===key)[1]);
      const controls=element('div','gpe-line'),info=element('p','gpe-sub'),output=element('div','gpr-output');
      main.replaceChildren(title,controls,info,output);
      const prefs=session.answers[key]??={};
      let render;
      function pick(key,label,choices){
        const wrap=element('label','',label),select=element('select');select.setAttribute('aria-label',label);
        if(choices.length>=8&&session.question!=='applications'){
          const search=element('input','gpr-find'),all=choices;
          search.type='search';search.placeholder='Find '+label.toLowerCase()+'…';search.setAttribute('aria-label',search.placeholder.slice(0,-1));
          const update=()=>{
            const query=search.value.trim().toLowerCase(),matches=all.filter(([,text])=>text.toLowerCase().includes(query));
            select.replaceChildren(...matches.map(([id,text])=>new Option(text,id)));
            select.disabled=!matches.length;
            if(!matches.length)select.append(new Option('No matches',''));
            if(matches.some(([id])=>id===prefs[key]))select.value=prefs[key];
            if(search.isConnected)render();
          };
          search.oninput=update;
          search.onkeydown=e=>{
            if(e.key==='Escape'){e.preventDefault();search.value='';update();}
            if(e.key==='Enter'&&!select.disabled){e.preventDefault();select.focus();}
          };
          controls.append(search);
        }
        for(const [id,text] of choices)select.append(new Option(text,id));
        if(choices.some(c=>c[0]===prefs[key]))select.value=prefs[key];
        select.disabled=!choices.length;
        if(!choices.length)select.append(new Option('None available',''));
        select.onchange=()=>{prefs[key]=select.value;render();};wrap.append(select);controls.append(wrap);return select;
      }
      function inputs(label,list,display=i=>i.name){return pick('item',label,list.map(i=>[i.id,display(i)]));}
      function explain(message){info.textContent=message;}
      function empty(text='No matching references in this catalogue.'){output.append(element('p','gpr-empty',text));}
      function group(label,rows){
        if(!rows.length)return;
        const box=element('div','gpr-group'),line=element('div','gpe-line');
        const ids=[...new Set(rows.filter(r=>r.item.type==='docker').map(r=>r.item.id))];
        line.append(element('strong','',label+' ('+new Set(rows.map(r=>r.item.id)).size+')'));
        if(key!=='common'&&ids.length>1&&compare)line.append(button('Compare mappings',()=>compare(ids)));
        box.append(line);
        function add({item,why,detail,action}){
          const row=button('',()=>open(item.id),'gpr-row');row.dataset.item=item.id;
          row.append(element('strong','',item.name),element('span','',why),element('small','',detail||item.status||''));
          box.append(row);if(action)box.append(action);
        }
        rows.slice(0,10).forEach(add);
        if(rows.length>10){const more=button('Show all '+rows.length+' references',()=>{more.remove();rows.slice(10).forEach(add);});box.append(more);}
        output.append(box);
      }
      function edgeRows(item,group){return reasons(item,group).filter(e=>byId.has(e.id)).map(e=>({item:byId.get(e.id),why:e.reason}));}
      function locationRow(item,loc){
        const timestamp=loc.spaceAt?new Date(loc.spaceAt*1000).toLocaleString():'';
        const row={item,why:locationLabel(loc.name)+(timestamp?' · '+timestamp:''),detail:bytes(loc.space)+((loc.spaceStale??loc.stale)?' · Earlier measurement':'')};
        if(typeof loc.url==='string'&&/^\/(?:Shares\/)?Browse\?dir=/.test(loc.url)){
          const a=element('a','gpe-button localURL','Open folder on '+locationLabel(loc.name));
          a.href=loc.url;a.target='_blank';a.rel='noopener noreferrer';row.action=a;
        }
        return row;
      }
      if(key==='applications'){
        const byName=new Map(docker.map(i=>[i.name,i]));
        const source=pick('item','Container',[['','All relationships'],...docker.map(i=>[i.id,i.name])]);
        const find=element('input','gpr-find');find.type='search';find.placeholder='Search containers…';find.setAttribute('aria-label','Search containers');
        find.value=prefs.query||'';
        const filters=element('div','gpe-line gpr-link-filters');filters.role='group';filters.setAttribute('aria-label','Relationship filters');
        controls.prepend(find);controls.after(filters);
        const modes=[['all','All'],['saved','Saved'],['suggested','Suggestions'],['missing','Needs attention']];
        let links,turn=0,warning='';
        if(initialName&&!source.value)warning='The requested container isn’t in the current list. Showing all relationships.';
        initialName='';
        const pickContainer=id=>{source.value=id;source.onchange();};
        const searchNames=()=>{
          const query=source.value?'':find.value.trim().toLowerCase();
          source.replaceChildren(new Option('All relationships',''));
          for(const i of docker)if(i.name.toLowerCase().includes(query)||i.id===prefs.item)source.append(new Option(i.name,i.id));
          source.value=prefs.item||'';
        };
        searchNames();
        find.oninput=()=>{prefs.query=find.value;warning='';searchNames();summary();};
        find.onkeydown=e=>{
          if(e.key==='Escape'){e.preventDefault();find.value='';find.oninput();}
          if(e.key==='Enter'&&find.value.trim()&&source.options.length>1){e.preventDefault();pickContainer(source.options[1].value);}
        };
        const all=button('All relationships',()=>{links=null;pickContainer('');});controls.append(all);
        for(const [id,label] of modes){const b=button(label,()=>{prefs.filter=id;summary();});b.dataset.filter=id;filters.append(b);}
        const state=link=>link.source==='missing'||!byName.has(link.from)||!byName.has(link.to)?'missing':link.source==='suggested'?'suggested':'saved';
        const peer=(name,unavailable)=>{
          const item=byName.get(name);
          if(!item||unavailable)return element('strong','',name);
          const b=button('',()=>open(item.id),'gpr-linked');b.title='Explore '+name;
          if(/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/.test(name)&&item.icon==='/state/plugins/dynamix.docker.manager/images/'+name+'-icon.png'){
            const img=element('img');img.src=item.icon;img.alt='';img.loading='lazy';img.onerror=()=>img.remove();b.append(img);
          }
          b.append(element('strong','',name));if(item.status)b.append(element('small','gpe-sub',item.status));return b;
        };
        function summary(){
          if(!links||source.value||!main.contains(output))return;
          const query=find.value.trim().toLowerCase(),mode=prefs.filter||'all';
          const matches=links.filter(l=>[l.from,l.to].some(n=>n.toLowerCase().includes(query)));
          output.replaceChildren();
          for(const [idx,[id,label]] of modes.entries()){
            const b=filters.children[idx];b.textContent=label+' ('+matches.filter(l=>id==='all'||state(l)===id).length+')';b.setAttribute('aria-pressed',String(mode===id));
          }
          const rows=matches.filter(l=>mode==='all'||state(l)===mode);
          if(!rows.length)empty(query?'No matching relationships. Choose a container above to add a link.':mode==='all'?'Choose a container above to add its first relationship.':'No relationships in this group.');
          for(const link of rows){
            const kind=state(link),row=element('div','gpr-app-row');
            const label=kind==='missing'?'Needs attention':kind==='suggested'?'Suggested':link.source==='confirmed'?'Confirmed':'User added';
            const left=element('div','gpr-pair');
            left.append(peer(link.from,kind==='missing'),element('small','gpe-sub',kind==='suggested'?'may depend on':kind==='missing'?'previously linked to':'depends on'),peer(link.to,kind==='missing'));
            const status=element('small','gpr-link-state',label),selected=byName.get(link.from)||byName.get(link.to);
            row.append(left,status);
            if(selected)row.append(button(kind==='saved'?'Manage':'Review',()=>pickContainer(selected.id),'gpr-review'));
            output.append(row);
          }
        }
        async function load(){
          const revision=++turn;links=null;output.replaceChildren(element('p','gpe-sub','Loading relationships…'));
          try{
            const data=await window.gpAppRequest({action:'read'});
            if(revision!==turn||!main.contains(output))return;
            links=data.links.filter(l=>l.source!=='dismissed').sort((a,b)=>a.from.localeCompare(b.from,undefined,{numeric:true})||a.to.localeCompare(b.to,undefined,{numeric:true}));
            summary();
          }catch(_){
            if(revision===turn&&!source.value&&main.contains(output)){output.replaceChildren();empty('Couldn’t load application relationships.');output.append(button('Try again',load));}
          }
        }
        refreshSummary=()=>{if(!source.value)load();};
        render=()=>{
          output.replaceChildren();const selected=byId.get(source.value);
          find.hidden=filters.hidden=!!selected;all.hidden=!selected;
          if(selected){
            turn++;warning='';links=null;searchNames();explain('');
            if(!window.gpAppLinks)return empty('Refresh Explore to load application relationships.');
            const box=element('div');output.append(box);window.gpAppLinks.render(box,selected,items,open);
          }else{
            searchNames();explain(warning||'Choose a container to add or edit its relationships. Suggestions come from Docker templates.');
            if(!docker.length)return empty('No containers available.');
            if(links)summary();else load();
          }
        };
      }else if(key==='access'||key==='shareVM'){
        const isVM=key==='shareVM',source=inputs('Share',shares);
        const access=pick('mode','Mount access',[['','All'],['Read only','Read only'],['Read/write','Read/write']]);
        explain('These containers map the share or a folder inside it. A container with access to the parent folder may also be able to reach the share. Check file permissions separately. The list comes from the mappings, not live file activity.');
        render=()=>{
          output.replaceChildren();const share=byId.get(source.value);if(!share)return empty('No shares available.');
          const direct=[],broader=[];
          for(const item of isVM?vms:docker)for(const p of paths(item)){
            if(access.value&&p.access!==access.value)continue;
            const [,mnt,root,name]=p.path.split('/');
            const isDirect=mnt==='mnt'&&roots.has(root)&&name===share.name;
            const parent=['/','/mnt','/mnt/user'].includes(p.path)&&(!isVM||p.label==='Shared directory');
            if(!isDirect&&!parent)continue;
            let why=(isVM?p.label+': ':'')+p.path+(p.guest?' → '+p.guest:'');
            if(parent)why+=' · Includes the parent of /mnt/user/'+share.name;
            (isDirect?direct:broader).push({item,why,detail:p.access||'Unknown'});
          }
          group(isVM?'Direct VM references':'Direct mappings',direct);group('Broader access',broader);
          if(!output.children.length)empty();
        };
      }else if(key==='onDisk'||key==='outside'){
        const which=key==='onDisk'?pick('disk','Array disk',disks.map(d=>[d.name,locationLabel(d.name)])):null;
        if(which&&disk&&disks.length)controls.append(button('View disk chart',()=>{if(which.value)disk(which.value);}));
        explain(which?'Only positive cached space measurements on this data disk are listed. No scan is started.':'Cached space may predate a storage change. Additional locations can be intentional. This compares storage destinations, not disk allocation rules.');
        render=()=>{
          output.replaceChildren();const rows=[];let unknown=0;
          for(const item of shares){
            const roles=item.configured||[item.fields?.['Primary storage'],item.fields?.['Secondary storage']].filter(Boolean);
            if(!which&&!roles.length){unknown++;continue;}
            const u=item.usage;
            if(!u||(u.spacePartial??u.partial)||u.space==null)unknown++;
            for(const loc of u?.locations||[]){
              if(!Number.isFinite(loc.space)||loc.space<=0)continue;
              if(which?which.value!==loc.name:roles.includes(/^disk\d+$/.test(loc.name)?'Array':loc.name))continue;
              const row=locationRow(item,loc);if(!which)row.why+=' · Configured: '+roles.join(', ');rows.push(row);
            }
          }
          group(which?'Shares with measured space':'Shares with additional locations',rows);
          if(!rows.length)empty(which&&!disks.length?'No array data disks available.':'No matching positive measurements in the cache.');
          if(unknown)output.append(element('p','gpe-sub',unknown+' shares have partial or unavailable information. Refresh share measurements in Storage if needed.'));
        };
      }else if(key==='common'){
        const source=inputs('Container',docker);
        explain('Compares configured host paths within shares. Separate directories and different storage roots are not assumed to contain the same files.');
        render=()=>{
          output.replaceChildren();const item=byId.get(source.value);if(!item)return empty();
          const compared=new Set([item.id]);
          for(const label of ['Same path','Overlapping paths']){
            const rows=edgeRows(item,label).filter(r=>r.item.type==='docker');rows.forEach(r=>compared.add(r.item.id));group(label,rows);
          }
          if(compared.size>1&&compare)output.prepend(button('Compare with '+item.name,()=>compare([...compared])));
          if(!output.children.length)empty();
        };
      }else if(key==='ports'){
        const port=element('input');port.type='search';port.inputMode='numeric';port.placeholder='All published ports';port.setAttribute('aria-label','Published port');port.value=prefs.port||'';controls.append(port);
        port.oninput=()=>{prefs.port=port.value;render();};
        explain('This list covers ports published by Docker. Other services may be using a port even if it’s missing from the list.');
        render=()=>{
          output.replaceChildren();const value=port.value.trim();
          if(value&&(!/^\d{1,5}$/.test(value)||+value<1||+value>65535))return empty('Enter a port from 1 to 65535.');
          const rows=docker.filter(i=>(i.ports||[]).some(([start,end])=>!value||(+value>=start&&+value<=end))).map(item=>({item,why:item.fields?.['Published ports']||item.ports.map(a=>a.join('–')).join(', ')}));
          group('Containers with published ports',rows);if(!rows.length)empty();
        };
      }else if(key==='image'){
        const images=new Map();for(const item of docker){const image=item.fields?.Image;if(!image)continue;if(!images.has(image))images.set(image,[]);images.get(image).push({item,why:image});}
        explain('These containers use the same image name and tag. They could still be running different versions if they were updated at different times.');
        render=()=>{output.replaceChildren();images.forEach((rows,image)=>{if(rows.length>1)group(image,rows);});if(!output.children.length)empty();};
      }else if(key==='broad'||key==='disks'||key==='iso'){
        const broad=key==='broad',label=key==='iso'?'Optical media':'Virtual disk';
        explain(broad?'These bindings reference a whole mount, /mnt or the host root. A broad mapping may be intentional.':'The paths come from VM settings, including stopped VMs. Check that the files still exist before using them.');
        render=()=>{
          output.replaceChildren();const rows=[];
          for(const item of broad?docker:vms)for(const p of paths(item))if(broad?wide(p.path):p.label===label)rows.push({item,why:p.path+(p.guest?' → '+p.guest:''),detail:p.access});
          group(broad?'Containers with broad mappings':'Virtual machines',rows);if(!rows.length)empty();
        };
      }else{
        const pci=key==='pci',ns=key==='namespace',network=key==='network';
        const groupKey=pci?'Configured VMs':ns?'Network namespace users':network?'Containers':'Virtual machines';
        const options=pci?ofType('hardware').filter(i=>reasons(i,groupKey).length):ns?docker.filter(i=>reasons(i,groupKey).length):ofType('networks').filter(i=>(i.fields?.Kind==='Docker network')===network);
        const source=inputs(pci?'PCI device':ns?'Network provider':'Network',options,i=>[i.name,pci?i.fields?.['PCI address']:i.fields?.Kind].filter(Boolean).join(' · '));
        explain(pci?'The same device can be assigned to several VMs. Check which VM is using it before starting another.':ns?'These containers share the selected container’s network connection. Recreating it may interrupt their access.':network?'These containers share a network. Check their routing settings to see where traffic goes.':'These networks come from the VM settings. Docker networks are listed separately, even if the names match.');
        render=()=>{
          output.replaceChildren();const chosen=byId.get(source.value);if(!chosen)return empty();
          const rows=edgeRows(chosen,groupKey);group(groupKey,rows);if(!rows.length)empty();
          output.append(button('Explore '+chosen.name,()=>open(chosen.id)));
        };
      }
      render();
    }
    draw();
  }
  window.gpRelationships={mount};
})();
