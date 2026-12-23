/* GUI Plus: explain configured Docker paths without inspecting files. GPL-3.0. */
(function () {
  'use strict';
  function normal(path) {
    if (typeof path !== 'string' || !path.startsWith('/') || /[\0\r\n]/.test(path)) return null;
    const parts = path.split('/');
    if (parts.includes('..')) return null;
    return '/' + parts.filter(s => s && s !== '.').join('/');
  }
  const under = (path, root) => path === root || path.startsWith(root === '/' ? '/' : root + '/');
  function replaceRoot(path, root, target) {
    const suffix = path.slice(root.length).replace(/^\//, '');
    return suffix ? (target === '/' ? '' : target) + '/' + suffix : target;
  }
  function inventory(item) {
    const rows = item.mounts || (item.paths || []).map(p => ({...p, kind:'bind', host:p.path}));
    return rows.map(m => ({...m, guest:normal(m.guest), host:m.kind === 'bind' ? normal(m.host) : null}))
      .filter(m => m.guest).sort((a,b) => b.guest.length - a.guest.length);
  }
  // Only the most specific destination controls a path inside a container.
  // A more specific volume or tmpfs can also obscure part of a bind mount.
  function fromGuest(mounts, path) {
    const m = mounts.find(m => under(path, m.guest));
    return m ? {mount:m, value:m.host && replaceRoot(path,m.guest,m.host), parent:path!==m.guest} : null;
  }
  function fromHost(mounts, path) {
    const mappings=[];
    for (const m of mounts) {
      if (!m.host || !under(path,m.host)) continue;
      const value=replaceRoot(path,m.host,m.guest);
      if (fromGuest(mounts,value)?.mount === m) mappings.push({mount:m,value,parent:path!==m.host});
    }
    return mappings.sort((a,b) => b.mount.host.length-a.mount.host.length);
  }
  const kind = m => ({volume:'Docker volume',tmpfs:'Temporary storage',bind:'Bind mount'})[m.kind] || 'Other mount';
  const access = m => m.access==='Read only'?'RO':m.access==='Read/write'?'RW':'Unknown';
  function node(tag,text,cls) {
    const e=document.createElement(tag);
    if (text!==undefined) e.textContent=text;
    if (cls) e.className='gpm-'+cls;
    return e;
  }
  function button(text,fn,cls='button') {
    const b=node('button',text,cls); b.type='button'; b.addEventListener('click',fn); return b;
  }
  function line(...children) {const e=node('div',undefined,'line');e.append(...children);return e;}
  function help(s) {return node('p',s,'help');}
  function details(title) {const d=node('details');d.append(node('summary',title));return d;}
  function selector(title,options,current,change) {
    const e=node('select');e.setAttribute('aria-label',title);
    options.forEach(([v,t])=>e.add(new Option(t,v)));e.value=current;
    e.onchange=()=>change(e.value);return e;
  }
  function check(label,checked,fn) {
    const e=node('label'),input=node('input');input.type='checkbox';input.checked=checked;
    input.onchange=()=>fn(input.checked);e.append(input,document.createTextNode(' '+label));return e;
  }
  function copy(path,label='Copy') {
    const b=button(label,async()=>{
      try {
        if(navigator.clipboard?.writeText) await navigator.clipboard.writeText(path);
        else {
          const area=node('textarea');area.value=path;b.after(area);area.select();
          try { if(!document.execCommand('copy'))throw Error(); } finally {area.remove();}
        }
        b.textContent='Copied';
      } catch (_) {b.textContent='Select the path to copy it';}
      setTimeout(()=>b.textContent=label,1800);
    });return b;
  }
  function mount(host,ctx) {
    const containers=ctx.items.filter(i=>i.type==='docker').map(i=>({...i,rows:inventory(i)})).sort((a,b)=>a.name.localeCompare(b.name));
    const byId=new Map(containers.map(c=>[c.id,c]));
    const tags=new Map();
    for(const c of containers) for(const t of c.tags||[])tags.set(t.toLowerCase(),t);
    const selected=new Set([ctx.containerId,...(ctx.ids||[])].filter(id=>byId.has(id)));
    function addTag(tag){
      for(const c of containers)if(c.tags?.some(t=>t.toLowerCase()===tag.toLowerCase()))selected.add(c.id);
    }
    if(ctx.tag)addTag(ctx.tag);
    let single=byId.get(ctx.containerId)||byId.get([...selected][0])||containers[0];
    let compare=!!(ctx.compare===true||ctx.tag||ctx.ids?.length), view='shared', reverse=false, appdata=false, parents=true, showAccess=true;
    const root=node('div',undefined,'root');host.replaceChildren(root);
    function mappingExplanation(c,m){
      const panel=node('div',undefined,'explanation');
      if (m.host){
        const desc=node('p');desc.append('In '+c.name+', use ',node('code',m.guest),' for ',node('code',m.host),' on Unraid. Both paths point to the same data.');panel.append(desc);
        const actions=line(copy(m.guest,'Copy container path'),copy(m.host,'Copy server path'));
        if(/^\/(?:Shares\/)?Browse\?dir=/.test(m.url||'')){
          const a=node('a','Open server folder','button');a.classList.add('localURL');a.href=m.url;a.rel='noopener noreferrer';a.target='_blank';actions.append(a);
        }
        const share=ctx.items.find(i=>i.type==='shares'&&i.name===m.host.split('/')[3]&&c.related?.some(r=>r.id===i.id&&r.group==='Referenced shares'));
        if(share&&!ctx.quick)actions.append(button('Explore '+share.name,()=>ctx.open(share.id)));
        panel.append(actions);
        const example=details('Explain with an example');
        example.append(help('If this mapping is a folder, only the start of the path changes. The example is fictional. A nested mount can override part of a folder.'));
        for(const [label,path] of [['Unraid',m.host],[c.name,m.guest]]){
          const p=node('code');p.append(node('strong',path),document.createTextNode((path==='/'?'':'/')+'Example/Photo.jpg'));example.append(line(node('span',label),p));
        }
        panel.append(example);
      }else{
        const msg=m.kind==='volume'?'Docker manages this volume. There is no direct bind path to translate.':m.kind==='tmpfs'?'Temporary storage normally disappears when the container stops.':'No direct server mapping is available for this mount.';
        panel.append(help(msg),copy(m.guest,'Copy container path'));
      }
      panel.append(help(m.access==='Read only'?'Read only: Docker blocks changes through this mount.':m.access==='Read/write'?'Read/write: Docker allows changes and deletion through this mount. File permissions still apply.':'Mount access is unknown. File permissions still apply.'));
      return panel;
    }
    function identity(c) {
      const id=node('span',undefined,'identity');
      if(/^\/state\/plugins\/dynamix\.docker\.manager\/images\/[\w.%-]+\.png$/.test(c.icon||'')){
        const img=node('img');img.alt='';img.onerror=()=>img.remove();img.src=c.icon;id.append(img);
      }
      id.append(document.createTextNode(c.name));return id;
    }
    function translator(group){
      const panel=node('div',undefined,'card'),out=node('div',undefined,'translations');
      panel.append(node('h3','Translate a path'),help('Choose where you saw the path. Translation happens in this browser and doesn’t check files, permissions or symbolic links.'));
      const input=node('input');input.type='text';input.placeholder='Paste an absolute path, starting with /';input.autocomplete='off';input.spellcheck=false;input.setAttribute('aria-label','Path to translate');
      const source=selector('Path comes from',[['','Unraid'],...group.map(c=>[c.id,c.name])],'',draw);
      function output(label,value,m){
        const row=node('div',undefined,'translated');row.append(node('strong',label),node('code',value));
        if(m)row.append(node('small',m.access||'Unknown'));row.append(copy(value));out.append(row);
      }
      function draw(){
        out.replaceChildren();if(!input.value)return;
        const path=normal(input.value);
        if(!path){out.append(help('Use an absolute path without .. or line breaks.'));return;}
        let server=path;
        if(source.value){
          const origin=byId.get(source.value), hit=fromGuest(origin.rows,path);
          if(!hit){out.append(help('No configured mount covers this path in '+origin.name+'. It may be inside the container. Data in its writable layer can be lost when it’s recreated.'));return;}
          if(!hit.value){out.append(help(kind(hit.mount)+' at '+hit.mount.guest+' takes precedence. There’s no direct server path to translate.'));return;}
          server=hit.value;
        }
        output('Unraid',server);
        for(const c of group){
          const matches=fromHost(c.rows,server);
          if(!matches.length)out.append(line(node('strong',c.name),node('span','No matching bind mount')));
          for(const h of matches)output(c.name,h.value,h.mount);
        }
      }
      input.oninput=draw;panel.append(line(node('span','Path from'),source,input),out);root.append(panel);
      return (origin,path)=>{source.value=origin;input.value=path;draw();input.focus();input.scrollIntoView({block:'nearest'});};
    }
    function paths(){
      const chooser=selector('Container',containers.map(c=>[c.id,c.name]),single.id,id=>{single=byId.get(id);render();});
      const selection=line(node('strong','Container'),chooser);
      if(!ctx.quick)selection.append(button('Explore '+single.name,()=>ctx.open(single.id)),button('Compare mappings',()=>{selected.add(single.id);compare=true;render();}));
      root.append(selection);
      const panel=node('div',undefined,'card');root.append(panel);
      panel.append(help('When an app asks for a folder, use the path inside the container. Click a mapping to see why.'));
      const header=node('div',undefined,'pair');header.append(node('strong','On Unraid'),node('span',''),node('strong','Inside '+single.name),node('strong','Access'));panel.append(header);
      if(!single.rows.length)panel.append(help('No mounts reported for this container.'));
      const translate=translator([single]);
      single.rows.slice().sort((a,b)=>(a.host||'').localeCompare(b.host||'')).forEach((m,i)=>{
        const pair=details('');const summary=pair.firstChild;summary.className='gpm-pair';
        summary.style.setProperty('--gpm-tone',`hsl(${(i*137+28)%360} 63% 54%)`);
        summary.append(node('code',m.host||kind(m)),node('span','→'),node('code',m.guest),node('small',m.access||'Unknown'));
        pair.append(mappingExplanation(single,m));if(m.host)pair.append(button('Try in translator',()=>translate('',m.host)));panel.append(pair);
      });
    }
    function related(group){
      const panel=details('Add related containers');
      const broad=['/','/mnt','/mnt/user','/mnt/user0',...ctx.items.filter(i=>i.type==='storage'&&i.name!=='Array').map(i=>'/mnt/'+i.name)];
      const isBroad=path=>broad.includes(path)||/^\/mnt\/disk[0-9]+$/.test(path);
      const choices=new Set();let count=0;
      for(const c of containers){
        if(selected.has(c.id))continue;
        let best=null;
        for(const source of group)for(const a of source.rows)for(const b of c.rows){
          if(!a.host||!b.host||(!under(a.host,b.host)&&!under(b.host,a.host)))continue;
          const target=a.host.length>=b.host.length?a.host:b.host;
          if(!fromHost(source.rows,target).length||!fromHost(c.rows,target).length)continue;
          const rank=isBroad(a.host)||isBroad(b.host)?1:a.host===b.host?3:2;
          if(!best||best.rank<rank)best={rank,reason:['','Broad parent','Overlapping paths','Same path'][rank]+' · '+source.name+' · '+a.host+(a.host===b.host?'':' ↔ '+b.host)};
        }
        if(!best)continue;count++;
        if(best.rank>1)choices.add(c.id);
        const row=check(c.name,choices.has(c.id),on=>on?choices.add(c.id):choices.delete(c.id));row.append(node('small',best.reason));panel.append(row);
      }
      if(!count)panel.append(help('No other containers have matching or overlapping bind paths.'));
      else panel.append(button('Add checked containers',()=>{for(const id of choices)selected.add(id);render();}));
      return panel;
    }
    function comparison(){
      const group=[...selected].map(id=>byId.get(id));
      const choose=node('div',undefined,'card'),q=node('input');q.type='search';q.placeholder='Find containers';q.setAttribute('aria-label','Find containers');
      const add=selector('Add container',[],'',id=>{if(id){selected.add(id);render();}});
      function filter(){
        add.replaceChildren(new Option('Add container…',''));
        for(const c of containers)if(!selected.has(c.id)&&c.name.toLowerCase().includes(q.value.toLowerCase()))add.append(new Option(c.name,c.id));
        add.disabled=add.options.length===1;if(add.disabled)add.options[0].text=q.value?'No matches':'All containers selected';
      }
      q.oninput=filter;filter();
      const byTag=selector('Add from tag',[['','Add from tag…'],...[...tags].map(([key,name])=>[key,name])],'',t=>{if(t){addTag(t);render();}});byTag.disabled=!tags.size;
      choose.append(line(q,add,byTag,button('Clear selection',()=>{selected.clear();render();})));
      const chips=line(node('strong',group.length+' selected'));
      for(const c of group){const chip=button(c.name+' ×',()=>{selected.delete(c.id);render();},'chip');chip.setAttribute('aria-label','Remove '+c.name+' from comparison');chips.append(chip);}
      choose.append(chips);if(group.length)choose.append(related(group));root.append(choose);
      if(group.length<2){root.append(help('Choose at least two containers. Adding a tag selects its containers without changing any tags.'));return;}
      const panel=node('div',undefined,'card'),matrix=node('div',undefined,'matrix'),detail=node('div',undefined,'detail');root.append(panel);
      const translate=translator(group);
      const orientation=selector('Compare by',[['host','By server path'],['guest','By container path']],reverse?'guest':'host',v=>{reverse=v==='guest';draw();});
      const show=selector('Show mappings',[['shared','Shared locations'],['all','All mappings'],['diff','Differences']],view,v=>{view=v;draw();});
      panel.append(line(orientation,show,check('Include appdata',appdata,on=>{appdata=on;draw();}),check('Show access',showAccess,on=>{showAccess=on;draw();}),check('Include parent mappings',parents,on=>{parents=on;draw();})),help('Select a path for an explanation. RO = read only, RW = read/write. A dash means no matching bind mount.'),matrix,detail);
      function draw(){
        matrix.replaceChildren();detail.replaceChildren();
        const roots=new Set(),table=node('table');const heading=table.createTHead().insertRow();
        heading.append(node('th',reverse?'Inside container':'On Unraid'));
        for(const c of group){
          const th=node('th');th.append(identity(c));heading.append(th);
          for(const m of c.rows)if(m.host&&(appdata||m.label!=='Appdata'))roots.add(reverse?m.guest:m.host);
        }
        const body=table.createTBody();
        for(const path of [...roots].sort()){
          const cells=group.map(c=>{
            const hits=reverse?[fromGuest(c.rows,path)]:fromHost(c.rows,path);
            return hits.filter(h=>h?.value&&(parents||!h.parent)&&(appdata||h.mount.label!=='Appdata'));
          });
          const occupied=cells.filter(a=>a.length);
          if(!occupied.length||view==='shared'&&occupied.length<2)continue;
          const signature=(a,rights)=>JSON.stringify(a.map(h=>[h.value,rights?access(h.mount):'']).sort());
          const different=new Set(occupied.map(a=>signature(a,false))).size>1;
          const rightsDiffer=!different&&new Set(occupied.map(a=>signature(a,true))).size>1;
          if(view==='diff'&&!different&&!rightsDiffer&&occupied.length===group.length)continue;
          const tr=body.insertRow(),key=node('th');key.scope='row';key.append(node('code',path));tr.append(key);
          cells.forEach((hits,i)=>{
            const cell=tr.insertCell();cell.dataset.container=group[i].name;
            if(!hits.length){cell.textContent='—';return;}
            for(const h of hits){
              const b=button('',()=>{
                detail.replaceChildren(node('h3',group[i].name));
                if(different)detail.append(help(reverse?'The same internal path maps to different server locations.':'These containers use different internal paths for this location. Check the paths apps report to each other.'));
                if(rightsDiffer)detail.append(help('The path matches but configured access differs.'));
                if(h.parent)detail.append(help('This path is inside a mapped parent directory.'));
                detail.append(line(node('code',reverse?h.value:path),node('span','→'),node('code',reverse?path:h.value)),mappingExplanation(group[i],h.mount),button('Translate across selection',()=>translate(reverse?group[i].id:'',path)));
                detail.scrollIntoView({block:'nearest'});
              },'cell');
              const status=h.parent?'Parent':different?'Different paths':rightsDiffer?'Different access':occupied.length>1?'Same path':'Direct';
              b.dataset.tone=h.parent?'parent':different||rightsDiffer?'different':occupied.length>1?'same':'single';
              b.append(node('code',h.value),node('small',status+(showAccess?' · '+access(h.mount):'')));cell.append(b);
            }
          });
        }
        if(!body.rows.length)matrix.append(help('No matching paths. Try All mappings or include appdata.'));
        else {matrix.append(table);matrix.tabIndex=0;matrix.setAttribute('aria-label','Configured bind mounts');}
      }
      draw();
    }
    function render(){
      root.replaceChildren();const controls=line(button('Back',ctx.back),node('h2','Path mappings'));
      if(!ctx.quick)root.append(controls);if(!containers.length){root.append(help('No Docker containers available.'));return;}
      ctx.onView?.(compare,compare?[...selected]:[single.id],single.name);
      const one=button(ctx.quick?'Path mappings':'Container paths',()=>{
        if(!compare)return;
        if(selected.size&&!selected.has(single.id))single=byId.get([...selected][0]);
        compare=false;render();
      }),many=button(ctx.quick?'Compare mappings':'Compare containers',()=>{
        if(compare)return;
        if(ctx.quick)selected.add(single.id);
        compare=true;render();
      });
      one.setAttribute('aria-pressed',String(!compare));many.setAttribute('aria-pressed',String(compare));root.append(line(one,many));
      if(compare)comparison();else paths();
      const why=details('About bind mounts and access');
      why.append(help('A bind mount lets a container use a file or folder on your server. Changes made through a writable mount affect the original files. Each container can use a different path, and a mount inside another folder can hide the files underneath it.'),help('Docker manages its own volumes. Temporary storage (tmpfs) normally clears when the container stops. Even with a read/write mapping, file permissions still apply. Check access and hardlink support inside the container.'));
      root.append(why);
    }
    render();
  }
  window.gpMappings={mount};
})();
