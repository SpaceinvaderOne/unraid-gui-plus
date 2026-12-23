/* Explore overview. Use the catalogue already on the page. GPL-3.0. */
(function(){
  'use strict';
  const scopeNames={docker:'Docker',vms:'VMs',shares:'Shares',plugins:'Plugins'};
  const hints={docker:'Check networks and path mappings',vms:'View disks, networks and devices',shares:'See which apps use your shares',plugins:'View versions and settings'};
  function summary(type,rows){
    if(!rows.length)return 'None listed';
    if(type==='shares'){
      const exports=['SMB','NFS'].flatMap(protocol=>{
        const states=rows.map(r=>r.fields?.[protocol+' export']);
        if(!states.every(s=>s==='Yes'||s==='No'))return [];
        const total=states.filter(s=>s==='Yes').length;
        return [total+' '+protocol+' '+(total===1?'export':'exports')];
      });
      return exports.join(' · ')||'Share settings and storage';
    }
    if(type==='plugins'){
      const linked=rows.filter(r=>r.links?.some(l=>l.label==='Plugin settings')).length;
      return linked?linked+' with settings links':'Installed on your server';
    }
    const counts=new Map();
    for(const row of rows){
      const state=String(row.status||'').toLowerCase();
      const key=['running','paused','created'].includes(state)?state:['exited','shut off','shutoff','stopped'].includes(state)?'stopped':'other';
      counts.set(key,(counts.get(key)||0)+1);
    }
    if(counts.get('other')===rows.length)return 'Status unavailable';
    return ['running','paused','stopped','created','other'].filter(k=>counts.has(k)).map(k=>counts.get(k)+' '+k).join(' · ');
  }
  function tile(b,type,{items,el}){
    const rows=items.filter(i=>i.type===type);
    b.classList.add('gpe-discover-tile');
    const line=el('span','discover-title');line.append(...b.childNodes);
    b.append(line,el('span','discover-stat',summary(type,rows)),el('small','discover-hint',hints[type]));
  }
  // Only direct catalogue relationships. Configured storage does not imply
  // that any files were measured there. Never infer a VPN from a network name.
  function connections(items,index){
    const groups=new Map();
    for(const item of items){
      if(!['docker','vms','shares'].includes(item.type))continue;
      for(const edge of item.related||[]){
        const dest=index.get(edge.id);if(!dest||dest.id===item.id)continue;
        let label,priority;
        if(item.type==='docker'&&dest.type==='networks'&&edge.group==='Docker networks'&&dest.name!=='none'){
          label='Docker network';priority=['host','bridge'].includes(dest.name)?5:0;
        }else if(edge.group==='Referenced shares'&&dest.type==='shares'){
          label='Share';priority=item.type==='docker'?1:2;
        }else if(item.type==='vms'&&edge.group==='VM networks'&&dest.type==='networks'){
          label='VM network';priority=3;
        }else if(item.type==='shares'&&edge.group==='Configured storage'&&dest.type==='storage'){
          label='Configured storage';priority=4;
        }else continue;
        if(!groups.has(priority))groups.set(priority,{item,dest,label});
      }
    }
    const picked=[];
    for(const [,row] of [...groups].sort(([a],[b])=>a-b)){
      if(picked.some(r=>r.item.id===row.item.id&&r.label===row.label))continue;
      picked.push(row);if(picked.length===3)break;
    }
    return picked;
  }
  function relationships({items,index,card,el,button,itemIcon,icon,types,open,tool}){
    const box=card('Discover relationships'),rows=connections(items,index);
    box.classList.add('gpe-discover-links');
    for(const {item,dest,label} of rows){
      const go=button('',()=>open(dest.id),'discovery-row');
      go.append(itemIcon?itemIcon(item):icon(types[item.type][1]),el('strong','',item.name),icon('long-arrow-right'),el('span','',dest.name),el('small','',label),icon('angle-right'));
      go.title='Open '+dest.name+' in Explore';
      go.setAttribute('aria-label',item.name+' · '+label+' · '+go.title);box.append(go);
    }
    if(!rows.length)box.append(el('p','sub','Find out which containers can access a share or where a VM’s disks are stored.'));
    box.append(button('Explore relationships',()=>tool('relationships'),'button','sitemap'));
    return box;
  }
  function emptyTags(box,{el,link}){
    box.classList.add('gpe-discover-tags');
    box.append(el('p','','Group items with tags, then select a tag to see them together.'));
    const examples=el('div','tag-examples');examples.append(el('small','','Examples'));
    for(const [name,tone] of [['Media','purple'],['Backup','blue'],['Monitoring','orange']]){
      const sample=el('span','tag-example',name);sample.dataset.color=tone;examples.append(sample);
    }
    const choose=el('details','tag-choice'),links=el('div','line');
    choose.append(el('summary','','Set up tags'));
    for(const [scope,name] of Object.entries(scopeNames)){
      const a=link(name,'/Settings/GUIPlus?view=tags#'+scope);
      if(a)links.append(a);
    }
    choose.append(el('p','sub','Choose where to create or assign tags.'),links);box.append(examples,choose);
  }
  window.gpDiscover={tile,relationships,emptyTags};
})();
