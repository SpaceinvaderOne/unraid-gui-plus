/* GUI Plus: Docker row tags. Filter state belongs to listfilter.js. GPL-3.0. */
(function(){
  'use strict';
  const position=window.gpRowTagPosition;
  if(!['application','version','normal','compact'].includes(position))return;
  const normal=position==='normal';
  let assignments=new Map(),selected=[],locked=false,popup=null,anchor=null;
  const lines=new Map(), widths=new Map();
  function close(focus=false){
    if(!popup)return;
    popup.remove();popup=null;anchor.setAttribute('aria-expanded','false');if(focus)anchor.focus();anchor=null;
  }
  function button(text,run){
    const node=document.createElement('button');node.type='button';node.className='gp-row-pill';node.textContent=text;
    node.onclick=e=>{e.preventDefault();e.stopPropagation();run(e);};return node;
  }
  function pill(tag){
    const b=button(tag.name,e=>{if(locked)return;close();api.pick(tag.id,e.ctrlKey||e.metaKey);});
    b.dataset.tag=tag.id;b.title='Filter by '+tag.name;b.setAttribute('aria-label',b.title);
    b.dataset.color=tag.color||'neutral';
    b.setAttribute('aria-pressed',String(selected.includes(tag.id)));b.disabled=locked;return b;
  }
  function more(line,b){
    if(anchor===b){close();return;}
    close();anchor=b;b.setAttribute('aria-expanded','true');
    const pop=document.createElement('div');popup=pop;pop.className='gp-row-popover';pop.setAttribute('role','group');pop.setAttribute('aria-label',line.name+' tags');
    const heading=document.createElement('strong');heading.textContent=line.name;pop.append(heading);
    for(const tag of line.tags)pop.append(pill(tag));
    const edit=button('Edit tags…',()=>{close(true);document.dispatchEvent(new CustomEvent('gp-edit-row-tags',{detail:line.name}));});edit.className='gp-row-edit';pop.append(edit);
    document.body.append(pop);const rect=b.getBoundingClientRect();
    pop.style.left=Math.max(8,Math.min(rect.left,innerWidth-pop.offsetWidth-8))+'px';
    pop.style.top=Math.max(8,Math.min(rect.bottom+5+pop.offsetHeight<=innerHeight?rect.bottom+5:rect.top-pop.offsetHeight-5,innerHeight-pop.offsetHeight-8))+'px';
    pop.querySelector('button').focus({preventScroll:true});
  }
  document.addEventListener('pointerdown',e=>{if(popup&&!popup.contains(e.target)&&!anchor.contains(e.target))close();},true);
  document.addEventListener('keydown',e=>{if(popup&&e.key==='Escape'){e.preventDefault();close(true);}});
  document.addEventListener('focusin',e=>{if(popup&&e.target!==anchor&&!popup.contains(e.target))close();});
  document.addEventListener('scroll',e=>{if(popup&&!popup.contains(e.target))close();},true);
  window.addEventListener('resize',()=>close());
  function measure(line,text){
    if(!widths.has(text)){
      const sample=button(text,()=>{});sample.style.cssText='position:absolute;visibility:hidden;max-width:none;flex:none;width:max-content';
      line.append(sample);widths.set(text,Math.ceil(sample.getBoundingClientRect().width));sample.remove();
    }
    return widths.get(text);
  }
  function fit(line,available){
    const {node,tags}=line;
    if(!available||available===line.width)return;
    line.width=available;if(node.contains(anchor))close();
    const gap=4;let used=0,count=0;
    for(const tag of tags){
      const size=measure(node,tag.name),remaining=tags.length-count-1;
      const next=used+(count?gap:0)+size;
      if(next+(remaining?gap+measure(node,'+'+remaining):0)>available)break;
      count++;used=next;
    }
    if(!count&&(tags.length===1||available>=36+gap+measure(node,'+'+(tags.length-1))))count=1;
    const chips=tags.slice(0,count).map(pill);
    if(count<tags.length){
      const hidden=tags.length-count,b=button('+'+hidden,()=>more(line,b));b.classList.add('gp-row-more');
      b.setAttribute('aria-expanded','false');b.setAttribute('aria-label','Show all tags for '+line.name+' ('+hidden+' more)');b.disabled=locked;
      b.setAttribute('aria-pressed',String(tags.slice(count).some(t=>selected.includes(t.id))));chips.push(b);
    }
    node.replaceChildren(...chips);
  }
  // Follow the first status line, not the outer span (which can include a
  // Compose stack). Only borrow space in Version if that line is clear.
  const owners=new WeakMap();
  function layout(line){
    const {cell,version,node}=line;
    if(!cell.offsetWidth)return;
    const status=cell.querySelector('.state');
    if(!status){node.style.width='0px';return;}
    const range=document.createRange();range.selectNodeContents(status);
    const text=Array.from(range.getClientRects()).find(r=>r.width&&r.height);
    if(!text){node.style.width='0px';return;}
    const bounds=cell.getBoundingClientRect(),other=version?.getBoundingClientRect();
    const badge=cell.querySelector('.gp-chain-button')?.getBoundingClientRect();
    const edge=badge?.width&&badge.top<text.bottom&&badge.bottom>text.top?badge.right:text.right;
    const start=normal?text.left:Math.ceil(Math.max(edge,text.left+(line.statusWidth||0))+10);
    const top=normal?node.getBoundingClientRect().top:Math.round(text.top+(text.height-node.offsetHeight)/2);
    let end=bounds.right;
    if(other?.width&&Math.abs(other.left-bounds.right)<8){
      end=other.right;
      for(const child of version.childNodes){
        if(child.nodeType===3&&!child.textContent.trim())continue;
        range.selectNode(child);
        if(Array.from(range.getClientRects()).some(r=>r.width&&r.height&&r.bottom>top-1&&r.top<top+node.offsetHeight+1)){
          end=bounds.right;break;
        }
      }
    }
    const origin=normal?node.parentElement.getBoundingClientRect().left:bounds.left+cell.clientLeft;
    const width=Math.max(0,Math.floor(end-start-8)),y=top-bounds.top-cell.clientTop;
    return ()=>{
      if(!normal)node.style.top=y+'px';
      node.style.left=(start-origin)+'px';node.style.width=width+'px';fit(line,width);
    };
  }
  function alignStatus(){
    let width=0;
    if(!normal)for(const {cell} of lines.values()){
      const status=cell.querySelector('.state');if(!status)continue;
      const range=document.createRange();range.selectNodeContents(status);
      const text=range.getClientRects()[0];if(text)width=Math.max(width,Math.min(85,text.width));
    }
    for(const line of lines.values())line.statusWidth=width;
  }
  function relayout(){alignStatus();const writes=Array.from(lines.values(),layout);for(const write of writes)write?.();}
  document.fonts?.ready.then(()=>{widths.clear();for(const line of lines.values())line.width=0;relayout();});
  document.addEventListener('change',e=>{if(e.target.matches('.advancedview,.ToggleViewMode input'))setTimeout(relayout,0);});
  const observer=new ResizeObserver(entries=>{
    const changed=new Set(entries.map(e=>owners.get(e.target)));
    const writes=Array.from(changed,line=>line&&layout(line));for(const write of writes)write?.();
  });
  function remove(node){
    if(node.contains(anchor))close();
    const line=lines.get(node);
    if(line)for(const target of line.targets){observer.unobserve(target);owners.delete(target);}
    lines.delete(node);if(node.parentElement?.classList.contains('gp-row-slot'))node.parentElement.remove();else node.remove();
  }
  const api=window.gpRowTags={
    setData(data){
      const tags=new Map(data.tags.map(tag=>[tag.id,tag])),pins=data.settings?.pins||[];
      assignments=new Map();widths.clear();
      for(const c of data.containers){
        if(c.missing||!c.tags.length)continue;
        const ids=[...pins.filter(id=>c.tags.includes(id)),...c.tags.filter(id=>!pins.includes(id))];
        assignments.set(c.name,ids.map(id=>tags.get(id)).filter(Boolean));
      }
      for(const node of lines.keys())remove(node);
    },
    update(rows,active,paused,chainLayout){
      selected=active;locked=!!paused;
      for(const node of lines.keys())if(!node.isConnected)remove(node);
      const added=[];
      for(const row of rows){
        const name=row.querySelector('td.ct-name .appname')?.textContent.trim(),tags=assignments.get(name);
        const cell=row.querySelector('td.ct-name');if(!cell)continue;
        let node=cell.querySelector('.gp-row-tags');
        if(node&&lines.get(node)?.name!==name){remove(node);node=null;}
        if(!tags?.length)continue;
        if(!node){
          node=document.createElement('div');node.className='gp-row-tags';
          const version=row.querySelector('td.updatecolumn');
          if(normal){
            const slot=document.createElement('div');slot.className='gp-row-slot';slot.append(node);
            const outer=cell.querySelector('.outer');if(outer)outer.after(slot);else cell.append(slot);
          }else cell.append(node);
          const targets=[cell,version,cell.querySelector('.inner'),...cell.querySelectorAll('.advanced'),...version?.querySelectorAll('.advanced')||[]].filter(Boolean);
          const line={node,name,tags,width:0,cell,version,targets};
          lines.set(node,line);added.push(line);
          for(const target of targets){owners.set(target,line);observer.observe(target);}
        }else{
          for(const b of node.children){
            b.disabled=locked;
            const on=b.dataset.tag?active.includes(b.dataset.tag):tags.slice(node.children.length-1).some(t=>active.includes(t.id));
            b.setAttribute('aria-pressed',String(on));
          }
        }
      }
      if(added.length||chainLayout)relayout();
    }
  };
})();
