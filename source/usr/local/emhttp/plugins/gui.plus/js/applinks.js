/* GUI Plus: direct application relationships. GPL-3.0. */
(() => {
  'use strict';
  const views = new WeakMap();
  const el = (tag,cls,text) => {
    const n = document.createElement(tag);
    if(cls)n.className='gpa-'+cls;
    if(text!==undefined)n.textContent=text;
    return n;
  };
  function button(text,fn,cls){
    const b=el('button',cls,text);b.type='button';b.addEventListener('click',fn);return b;
  }
  function check(checked){const c=el('input');c.type='checkbox';c.checked=checked;return c;}
  function symbol(name){const i=el('i');i.className='fa fa-'+name;i.setAttribute('aria-hidden','true');return i;}
  function identity(entry){
    const wrap=el('span','identity'),badge=el('span','icon');
    badge.append(symbol('cube'));
    if(/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/.test(entry.name)&&entry.icon==='/state/plugins/dynamix.docker.manager/images/'+entry.name+'-icon.png'){
      const img=el('img');img.alt='';img.loading='lazy';img.onerror=()=>img.remove();img.src=entry.icon;badge.append(img);
    }
    const status=el('small','state',entry.status||'Unknown');
    if(entry.status==='Running')status.classList.add('gpa-running');
    const text=el('span','name');text.append(el('strong','',entry.name),status);wrap.append(badge,text);return wrap;
  }
  function reason(link){
    if(link.source==='manual')return 'User added';
    const kind=({postgres:'PostgreSQL',mysql:'MySQL',database:'Database',redis:'Redis'})[link.kind]||'Connection';
    const via=({published:'LAN port',alias:'Shared network alias',address:'Container IP'})[link.via];
    const port=Number.isInteger(link.port)&&link.port>0&&link.port<=65535?' '+link.port:'';
    return [link.source==='confirmed'?'Confirmed':'From template',kind,via==='LAN port'?via+port:via].filter(Boolean).join(' · ');
  }
  function render(box,item,items,open){
    const focus=item.name,containers=new Map(items.filter(x=>x.type==='docker').map(x=>[x.name,x]));
    const names=[...containers.keys()].filter(n=>n!==focus).sort((a,b)=>a.localeCompare(b,undefined,{numeric:true}));
    const previous=views.get(box);
    if(previous)box.removeEventListener('gp-app-refresh',previous.refresh);
    const token={pending:false,refresh(){if(!box.querySelector('dialog'))load();else token.pending=true;}};
    views.set(box,token);box.addEventListener('gp-app-refresh',token.refresh);
    const current=()=>box.isConnected&&views.get(box)===token;
    const order=['depends','usedBy'],title={depends:'Depends on',usedBy:'Used by'};
    const direction=link=>link.from===focus?'depends':'usedBy';
    const other=link=>link.from===focus?link.to:link.from;
    const accepted=link=>link.source==='confirmed'||link.source==='manual';
    let model,links,revision=0;
    box.classList.add('gpa');
    function apply(data){
      if(!data?.revision||!Array.isArray(data.links))throw Error('Reload Explore to check these relationships.');
      model=data;links=data.links.filter(l=>l.from===focus||l.to===focus);
    }
    async function load(){
      const turn=++revision,loading=el('p','hint','Looking for application relationships…');loading.role='status';box.replaceChildren(loading);
      try{
        const data=await window.gpAppRequest({action:'read'});
        if(current()&&turn===revision){apply(data);draw();}
      }catch(e){
        if(!current()||turn!==revision)return;
        loading.role='alert';loading.textContent=e.message||'Couldn’t load application relationships.';
        box.append(button('Try again',load));
      }
    }
    function draw(message,returnFocus){
      const head=el('div','line'),manage=button('Manage',()=>edit(false),'manage');
      const tag=button('Create tag',()=>edit(true),'tag');
      const heading=el('h3');heading.append(symbol('link'),' Application relationships');head.append(heading,manage);
      if(links.some(l=>accepted(l)&&containers.has(other(l)))&&model.tagRevision)head.append(tag);
      box.replaceChildren(head);
      if(message){const msg=el('p','hint',message);msg.role='status';box.append(msg);}
      const groups=el('div','groups');
      for(const key of order){
        const saved=links.filter(l=>accepted(l)&&direction(l)===key&&containers.has(other(l)));
        if(!saved.length)continue;
        const col=el('div','group');col.append(el('strong','caption',title[key]+' ('+saved.length+')'));
        for(const l of saved){
          const peer=containers.get(other(l)),row=button('',()=>open(peer.id),'peer');
          row.append(identity(peer),el('small','why',reason(l)),symbol('angle-right'));col.append(row);
        }
        groups.append(col);
      }
      if(groups.childNodes.length){
        box.append(groups);
        const enabled=document.getElementById('gp-explore')?.dataset.dockerChains==='1';
        const note=el('p','hint',enabled?'Click the chain beside a container on ':'To see saved groups on Docker, turn on ');
        const link=el('a','',enabled?'Docker':'Show relationships on Docker');
        link.className='localURL';link.href=enabled?'/Docker':'/Settings/GUIPlus?view=relationships#docker';
        note.append(link,enabled?' to filter the list.':'.');box.append(note);
      }
      else if(!links.length)box.append(el('p','hint','Choose Manage to add the containers '+focus+' needs or the ones that use it.'));
      const suggestions=links.filter(l=>l.source==='suggested');
      if(suggestions.length){
        const line=el('div','line');line.append(symbol('lightbulb-o'),el('span','',suggestions.length===1?'One suggestion from a Docker template':suggestions.length+' suggestions from Docker templates'),button('Review',()=>edit(false,direction(suggestions[0]))));box.append(line);
      }
      if(links.some(l=>l.source==='missing'))box.append(el('p','hint','A linked container is missing or has changed. Review it under Manage.'));
      if(links.some(l=>l.source!=='missing'&&!containers.has(other(l))))box.append(el('p','hint','The container list has changed. Reload Explore to see the latest list.'));
      if(returnFocus){(returnFocus==='tag'&&tag.isConnected?tag:manage).focus({preventScroll:true});box.scrollIntoView({block:'nearest'});}
    }
    function edit(tagMode,key='depends'){
      if(!current()||box.querySelector('dialog'))return;
      const dlg=el('dialog','dialog'),heading=tagMode?'Create container tag':'Manage application relationships';
      dlg.setAttribute('aria-label',heading+' for '+focus);
      const top=el('div','top'),body=el('div','body'),footer=el('div','footer'),list=el('div','list'),msg=el('div','message');
      msg.role='status';list.tabIndex=0;list.role='group';
      top.append(el('h2','',heading),el('strong','focus',focus));
      const chosen={depends:new Set(),usedBy:new Set()},known={depends:new Map(),usedBy:new Map()};
      const dismiss=new Set(),restore=new Set(),remove=new Set(),missing=links.filter(l=>l.source==='missing');
      for(const l of links){
        if(l.source==='missing')continue;
        known[direction(l)].set(other(l),l);
        if(accepted(l))chosen[direction(l)].add(other(l));
      }
      const peers=[...new Set([...chosen.depends,...chosen.usedBy])].filter(n=>containers.has(n));
      const members=new Set([focus,...peers]);
      let busy=false,asking=false,changed=false;
      const submit=button(tagMode?'Create tag':'Save relationships',save,'submit'),cancel=button('Cancel',close);
      function dirty(){return changed||busy;}
      function leave(e){if(dirty()){e.preventDefault();e.returnValue='';}}
      const observer=new MutationObserver(()=>{if(!current()||!dlg.isConnected)cleanup();});
      function cleanup(){observer.disconnect();window.removeEventListener('beforeunload',leave);dlg.remove();}
      function finish(){
        dlg.close();cleanup();
        if(current()&&token.pending){token.pending=false;load();}
      }
      function close(){
        if(busy)return;
        if(!dirty()){finish();return;}
        asking=true;msg.textContent='Discard your changes?';
        const keep=button('Keep editing',()=>{asking=false;body.inert=false;footer.replaceChildren(cancel,submit);msg.textContent='';cancel.focus();});
        body.inert=true;footer.replaceChildren(keep,button('Discard changes',finish));keep.focus();
      }
      dlg.oncancel=e=>{e.preventDefault();if(asking)footer.firstChild.click();else close();};
      dlg.onclose=cleanup;dlg.onkeydown=e=>e.stopPropagation();
      const search=el('input'),name=el('input'),pin=check(true);
      name.type='text';name.autocomplete='off';name.value=focus;
      search.type='search';search.placeholder='Search containers';search.setAttribute('aria-label',search.placeholder);
      const directions=el('div','line'),tabs={},description=el('p','hint');
      function update(){
        for(const k of Object.keys(tabs)){
          tabs[k].textContent=title[k]+' ('+chosen[k].size+')';tabs[k].setAttribute('aria-pressed',String(k===key));
        }
        submit.disabled=busy||(tagMode?!name.value.trim()||members.size<2:!changed);
      }
      function mark(){changed=true;msg.textContent='';update();}
      if(tagMode){
        const label=el('label','field','Tag name'),quick=el('label','line');label.append(name);quick.append(pin,'Show as a quick filter on Docker');
        name.oninput=pin.onchange=mark;
        body.append(label,el('p','hint','Choose which containers to tag with '+focus+'. You can edit the tag separately later.'),quick);
      }else{
        for(const k of order){tabs[k]=button('',()=>{key=k;search.value='';fill();});directions.append(tabs[k]);}
        body.append(directions,description);
      }
      body.append(search,list);search.oninput=fill;
      function fill(){
        const query=search.value.trim().toLowerCase();const match=n=>n.toLowerCase().includes(query);
        const selected=tagMode?members:chosen[key],rows=tagMode?[focus,...peers]:names;
        const reverse=key==='depends'?'usedBy':'depends';
        description.textContent=key==='depends'?'Tick the containers '+focus+' needs.':'Tick the containers that need '+focus+'.';
        list.setAttribute('aria-label',tagMode?'Containers to tag':title[key]);list.replaceChildren();list.scrollTop=0;
        const buckets=new Map();
        function add(group,row){if(!buckets.has(group))buckets.set(group,[]);buckets.get(group).push(row);}
        for(const n of rows){
          if(!match(n))continue;
          const link=tagMode?null:known[key].get(n),row=el('div','row'),label=el('label','line');
          const rejected=link&&(dismiss.has(link.id)||(link.source==='dismissed'&&!restore.has(link.id)));
          const hidden=!tagMode&&missing.some(l=>direction(l)===key&&other(l)===n);
          if(hidden)continue;
          const picked=check(selected.has(n));
          const blocked=!tagMode&&chosen[reverse].has(n);
          picked.disabled=!!(rejected||blocked||n===focus);
          label.append(picked,identity(containers.get(n)));row.append(label);
          if(blocked)label.append(el('small','why','Selected under '+title[reverse]));
          else if(link)label.append(el('small','why',reason(link)));
          let action;
          if(link&&['suggested','dismissed'].includes(link.source)){
            action=button(rejected?'Restore':'Dismiss',()=>{
              const set=link.source==='suggested'?dismiss:restore;
              if(set.has(link.id))set.delete(link.id);else set.add(link.id);
              mark();fill();search.focus({preventScroll:true});
            });
            action.disabled=picked.checked;action.setAttribute('aria-label',action.textContent+' '+n);row.append(action);
          }
          picked.onchange=()=>{if(picked.checked)selected.add(n);else selected.delete(n);if(action)action.disabled=picked.checked;mark();};
          add(tagMode?'Include':rejected?'Dismissed':link&&!accepted(link)?'Suggestions · Tick to confirm':picked.checked?'Selected':'Other containers',row);
        }
        for(const group of ['Include','Suggestions · Tick to confirm','Selected','Dismissed','Other containers']){
          if(buckets.has(group))list.append(el('strong','caption',group),...buckets.get(group));
        }
        if(!list.childNodes.length)list.append(el('p','hint',query?'No matching containers.':'No other containers found.'));
        update();
      }
      if(!tagMode&&missing.length){
        const group=el('div','missing');group.append(el('strong','caption','Missing or changed containers'));
        for(const l of missing){
          const label=el('label','line'),c=check(false);label.append(c,'Remove the link '+l.from+' → '+l.to);
          c.onchange=()=>{if(c.checked)remove.add(l.id);else remove.delete(l.id);mark();};group.append(label);
        }
        body.insertBefore(group,search);
      }
      async function save(){
        if(!current()||busy||asking||submit.disabled)return;
        if(tagMode&&([...name.value.trim()].length>40||/[\x00-\x1f\x7f]/.test(name.value.trim()))){msg.textContent='Enter a tag name of up to 40 characters.';name.focus();return;}
        const payload=tagMode?{action:'tag',focus,revision:model.revision,tagRevision:model.tagRevision,name:name.value.trim(),members:[...members],pin:pin.checked}:
          {action:'save',focus,revision:model.revision,depends:[...chosen.depends],usedBy:[...chosen.usedBy],dismiss:[...dismiss],restore:[...restore],remove:[...remove]};
        busy=true;body.inert=true;cancel.disabled=submit.disabled=true;msg.textContent='Saving…';
        try{
          const result=await window.gpAppRequest(payload);
          if(!current()||!dlg.isConnected)return;
          apply(result);
          if(tagMode){
            for(const n of members){
              const peer=containers.get(n);peer.tags=[...new Set([...(peer.tags||[]),result.tagName])];
              peer.tagColours={...peer.tagColours,[result.tagName]:result.tagColor};
            }
          }
          changed=busy=token.pending=false;finish();draw(tagMode?'Created tag '+result.tagName+'.':'Relationships saved.',tagMode?'tag':'manage');
          if(!tagMode)window.gpDockerLinks?.changed?.();
          if(tagMode)document.dispatchEvent(new CustomEvent('gp-app-tag',{detail:{name:result.tagName,members:[...members]}}));
        }catch(e){
          if(!current()||!dlg.isConnected)return;
          busy=false;body.inert=false;cancel.disabled=false;update();msg.textContent=e.message||'Couldn’t save your changes.';
          const reload=button('Discard edits and reload',()=>{token.pending=false;finish();load();});msg.append(' ',reload);reload.focus();
        }
      }
      footer.append(cancel,submit);dlg.append(top,body,msg,footer);box.append(dlg);fill();
      observer.observe(document.body,{childList:true,subtree:true});window.addEventListener('beforeunload',leave);
      dlg.showModal();(tagMode?name:search).focus();if(tagMode)name.select();
    }
    load();
  }
  window.gpAppLinks={render};
})();
