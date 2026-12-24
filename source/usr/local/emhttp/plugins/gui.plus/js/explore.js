/* GUI Plus Explore: browse the local catalogue. GPL-3.0. */
(function () {
  'use strict';
  const types = {
    docker: ['Docker', 'cubes'], vms: ['VMs', 'desktop'], shares: ['Shares', 'folder-open-o'],
    plugins: ['Plugins', 'puzzle-piece'], storage: ['Storage', 'hdd-o'], disks: ['Disks','hdd-o'], networks: ['Networks', 'sitemap'],
    settings: ['Settings', 'cog'], tools: ['Tools', 'wrench'], hardware: ['Hardware', 'microchip'],
    servers: ['Servers', 'server'], tabs: ['Custom tabs', 'bookmark-o']
  };
  const palette = ['#ed8939', '#4095c9', '#42aa92', '#a68ad9', '#d56a77', '#bd9c47', '#609ab1', '#83ad5b'];
  const storageKey = 'gui.plus.explore.';
  const narrow = window.matchMedia('(max-width: 800px)');
  let root, search, filters, content, report, clear, results, pane, list;
  let items = [], index = new Map(), trail = [], position = -1, scope = '', tag = '', chartMode = 'shares';
  let favourites = [], recent = [], remember = false, ready = false;
  const el = (name, cls, text) => {
    const node = document.createElement(name);
    if (cls) node.className = 'gpe-' + cls;
    if (text != null) node.textContent = text;
    return node;
  };
  function icon(name) {
    const i = el('i'); i.className = 'fa fa-' + name; i.setAttribute('aria-hidden', 'true'); return i;
  }
  function button(text, action, cls = 'button', symbol) {
    const b = el('button', cls); b.type = 'button';
    if (symbol) b.append(icon(symbol));
    b.append(document.createTextNode(text)); b.addEventListener('click', action); return b;
  }
  function link(label, url, folder) {
    if(label==='Open WebUI' && /^https?:\/\/[^\/?#@]+\/?$/i.test(url)){
      const a=el('a','button',label);a.href=url;a.target='_blank';a.rel='noopener noreferrer';return a;
    }
    if (typeof url !== 'string' || !url.startsWith('/')) return null;
    let target;
    try { target = new URL(url, location.href); } catch (_) { return null; }
    if (target.origin !== location.origin || !/^https?:$/.test(target.protocol)) return null;
    const a = el('a', 'button'); a.classList.add('localURL'); a.href = target.href;
    if (folder) { a.target = '_blank'; a.rel = 'noopener noreferrer'; a.append(icon('folder-open-o')); }
    a.append(document.createTextNode(label)); return a;
  }
  function read(key, fallback) {
    try { return JSON.parse(localStorage.getItem(storageKey + key)) ?? fallback; } catch (_) { return fallback; }
  }
  function save(key, value) {
    try {
      if (value === null) localStorage.removeItem(storageKey + key);
      else localStorage.setItem(storageKey + key, JSON.stringify(value));
    } catch (_) { report.textContent = 'Browser storage is unavailable. Changes will only last on this page.'; }
  }
  function ids(key) {
    const values = read(key, []);
    return Array.isArray(values) ? values.filter(id => typeof id === 'string') : [];
  }
  function rememberItem(id) {
    if (!remember) return;
    recent = [id, ...recent.filter(other => other !== id)].slice(0, 12); save('recent', recent);
  }
  function bytes(value) {
    const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB'];
    let unit = 0;
    while (value >= 1000 && unit < units.length - 1) { value /= 1000; unit++; }
    return value.toLocaleString(undefined, {maximumFractionDigits: 1}) + ' ' + units[unit];
  }
  function card(title) {
    const box = el('div', 'card'); box.append(el('h3', '', title)); return box;
  }
  function heading(item) { return types[item.type]?.[0] || item.type; }
  const names = new Intl.Collator(undefined,{numeric:true,sensitivity:'base'});
  const chainCounts = new Map();
  let chainRequest=0;
  function itemIcon(item){
    const fallback=icon(types[item.type]?.[1]||'circle-o');
    if(item.type!=='docker'||!/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/.test(item.name)||
      item.icon!=='/state/plugins/dynamix.docker.manager/images/'+item.name+'-icon.png')return fallback;
    const img=el('img','docker-icon');img.alt='';img.loading='lazy';img.onerror=()=>img.replaceWith(fallback);img.src=item.icon;
    return img;
  }
  function networkKind(item){
    const kind=item.fields?.Kind,driver=item.fields?.Driver;
    if(kind!=='Docker network')return kind||'Network';
    if(driver==='null')return 'No network';
    if(driver==='host')return 'Host network';
    return driver?'Docker '+driver:kind;
  }
  function itemButton(item, reason) {
    const b = button('', () => open(item.id), 'item');
    b.append(itemIcon(item));
    const copy = el('span', 'copy'); copy.append(el('strong', '', item.name));
    if (reason) copy.append(el('small', '', reason));
    b.append(copy);
    if(item.type==='networks')b.append(el('small','network-kind',networkKind(item)));
    if (item.status) {
      const docker=item.type==='docker';
      const status=el('small','status',docker&&item.status==='Exited'?'Stopped':item.status);
      if(docker){status.dataset.state=item.status;status.title='Docker state: '+item.status;}
      b.append(status);
    }
    b.append(icon('angle-right')); return b;
  }
  // The left pane owns its filters. Keep the detail DOM, selection and history
  // intact even when the selected item no longer matches the local search.
  function categoryList(target,type,rows){
    const heading=type==='docker'?'Docker containers':types[type][0];
    const label='Search '+({docker:'containers',vms:'virtual machines'}[type]||heading.toLowerCase());
    const head=el('div','local-head'),title=el('h3','',heading),counter=el('small','local-count');
    counter.setAttribute('role','status');title.append(counter);
    const line=el('div','local-line'),field=el('div','local-field'),query=el('input','local-search');
    query.type='search';query.autocomplete='off';query.placeholder=label+'…';query.setAttribute('aria-label',label);
    const reset=button('',()=>{query.value='';apply();query.focus();},'local-clear','times');reset.setAttribute('aria-label','Clear list search');
    field.append(icon('search'),query,reset);line.append(field);head.append(title,line);
    const output=el('div','local-rows');target.classList.add('gpe-scoped');target.append(head,output);
    const related=button('Related',()=>{only=!only;apply();},'related-filter','link');
    let only=false;
    const state=el('select','local-state');
    if(type==='docker'||type==='vms'){
      const options=el('div','local-options');
      const values=[...new Set(rows.map(r=>r.status).filter(Boolean))].sort(names.compare);
      if(values.length){
        state.setAttribute('aria-label',type==='docker'?'Container state':'VM state');
        state.append(new Option('All states',''));
        for(const value of values)state.append(new Option(type==='docker'&&value==='Exited'?'Stopped':value,value));
        state.onchange=()=>apply();options.append(state);
      }
      if(type==='docker'&&window.gpDockerLinks){options.append(related);related.disabled=true;related.title='Show only containers with saved relationships';}
      if(options.childElementCount)head.append(options);
    }
    const buttons=rows.map(item=>{
      const row=itemButton(item);row.dataset.gpeId=item.id;output.append(row);
      return {item,row,caption:row.querySelector('strong')};
    });
    const empty=el('p','sub');output.append(empty);
    function apply(scroll=true){
      const text=query.value.trim(),needle=text.toLowerCase();let count=0;
      reset.hidden=!query.value;field.classList.toggle('gpe-filtering',!!text);
      related.setAttribute('aria-pressed',String(only));
      for(const {item,row,caption} of buttons){
        const name=item.name,start=name.toLowerCase().indexOf(needle);
        row.hidden=start<0||(only&&!chainCounts.has(name))||!!(state.value&&state.value!==item.status);if(row.hidden)continue;
        count++;
        if(text)caption.replaceChildren(name.slice(0,start),el('mark','',name.slice(start,start+text.length)),name.slice(start+text.length));
        else caption.textContent=name;
      }
      empty.hidden=!!count;
      empty.textContent=only&&!text&&!state.value?'No saved relationships in this list.':!rows.length?'No matches. Try another search or category.':'No matches. Try clearing a filter.';
      counter.textContent=text||only||state.value?count+' of '+rows.length:String(count);
      if(scroll)output.scrollTop=0;
    }
    query.oninput=()=>apply();query.onkeydown=e=>{
      if(e.key==='Escape'&&query.value){e.preventDefault();reset.click();}
      if(e.key==='Enter'){e.preventDefault();output.querySelector('[data-gpe-id]:not([hidden])')?.click();}
    };
    target.addEventListener('gpe-links',e=>{
      related.disabled=!e.detail;related.title=e.detail?'Show only containers with saved relationships':'Saved relationships unavailable';
      if(!e.detail)only=false;
      apply(false);
    });
    apply();
  }
  async function updateChains(target){
    if(!window.gpDockerLinks||!target?.isConnected||![...target.querySelectorAll('[data-gpe-id]')].some(row=>index.get(row.dataset.gpeId)?.type==='docker'))return;
    const request=++chainRequest;
    let links;
    try{links=await window.gpDockerLinks.load();}catch(_){links=null;}
    if(request!==chainRequest||!target.isConnected)return;
    chainCounts.clear();
    const add=(name,other,key)=>{
      if(!chainCounts.has(name))chainCounts.set(name,{depends:new Set(),usedBy:new Set()});
      chainCounts.get(name)[key].add(other);
    };
    if(Array.isArray(links))for(const {from,to} of links){
      if(!from||!to||from===to)continue;
      add(from,to,'depends');add(to,from,'usedBy');
    }
    for(const row of target.querySelectorAll('[data-gpe-id]')){
      const item=index.get(row.dataset.gpeId);if(item?.type!=='docker')continue;
      row.querySelector('.gpe-chain')?.remove();
      const link=chainCounts.get(item.name);if(!link)continue;
      const badge=el('span','chain'),peers=new Set([...link.depends,...link.usedBy]);
      badge.title=[link.depends.size?'Depends on: '+[...link.depends].join(', '):'',link.usedBy.size?'Used by: '+[...link.usedBy].join(', '):''].filter(Boolean).join(' · ');
      badge.setAttribute('role','img');badge.setAttribute('aria-label',badge.title);badge.append(icon('link'),String(peers.size));
      row.insertBefore(badge,row.querySelector('.gpe-status')||row.lastChild);
    }
    target.dispatchEvent(new CustomEvent('gpe-links',{detail:Array.isArray(links)}));
  }
  document.addEventListener('gp-app-changed',()=>{if(!scope||scope==='docker')updateChains(list);});
  const known = n => Number.isFinite(n) && n >= 0;
  const amount = n => known(n) ? bytes(n) : 'Not calculated';
  const when = t => t > 0 ? new Date(t * 1000).toLocaleString() : 'Unknown';
  const metrics = {space:'Space used', size:'File size'};
  let metric = read('measurement','space') === 'size' ? 'size' : 'space';
  let job = {running:false}, requesting = false, poll, jobError = '', deferredUsage=false, usageRevision=0;
  function usageOf(item) {
    return item.usage ?? {size:item.size,sizeAt:item.calculated};
  }
  const partialFor=(u,k)=>u[k+'Partial']??u.partial;
  const staleFor=(loc,k)=>loc[k+'Stale']??loc.stale;
  function range(first,last){
    if(!last)return '';
    return first&&first!==last?'Oldest measurement: '+when(first)+' · Latest: '+when(last):'Calculated: '+when(last);
  }
  function elapsed(seconds){
    const n=Math.max(0,Math.floor(seconds)),hours=Math.floor(n/3600),minutes=Math.floor(n/60)%60;
    return [hours?hours+'h':'',minutes?minutes+'m':'',n%60+'s'].filter(Boolean).join(' ');
  }
  function updateAccounting(box){
    const a=job.accounting||{},summary=box.querySelector('.gpe-accounting'),details=box.querySelector('.gpe-calculation');
    const portions=[box.dataset.coverage];
    if(a.lastFull)portions.push('Last full calculation: '+when(a.lastFull));
    if(a.auto)portions.push(a.lastTick?'Automatic updates on · Last checked: '+when(a.lastTick):'Automatic updates on');
    summary.textContent=portions.filter(Boolean).join(' · ');
    summary.hidden=!summary.textContent;
    const rows=[];
    if(box.dataset.range)rows.push([metrics[metric],box.dataset.range]);
    if(a.lastFull&&known(a.lastDuration))rows.push(['Full calculation time',elapsed(a.lastDuration)]);
    if(a.lastAttempt&&a.lastAttempt>a.lastFull&&a.lastAttempt!==a.lastTick&&!job.running)rows.push(['Last attempt',when(a.lastAttempt)]);
    if(a.next)rows.push(['Next scheduled calculation',a.next]);
    if(a.storage)rows.push(['Measurement storage',a.storage]);
    if(known(a.sleeping))rows.push(['Sleeping disks',a.sleeping]);
    if(known(a.failed))rows.push(['Failed checks',a.failed]);
    if(a.auto&&a.waiting>0)rows.push(['Shares waiting for an update',a.waiting]);
    if(a.refresh>0&&(!a.auto||a.waiting!==a.refresh))rows.push(['Shares to recheck',a.refresh]);
    const fields=details.querySelector('dl');fields.replaceChildren();
    for(const [label,value] of rows)fields.append(el('dt','',label),el('dd','',value));
    details.hidden=!rows.length;
  }
  // The poll replaces cards when any share changes. Retain open explanations,
  // additional shares, calculation details and scroll positions in the tables.
  function replaceUsage(old,next){
    for(const selector of ['.gpe-why','.gpe-calculation','.gpe-group:not(.gpe-calculation)']){
      const sections=next.querySelectorAll(selector);
      old.querySelectorAll(selector).forEach((n,i)=>{if(n.open&&sections[i])sections[i].open=true;});
    }
    const expanded=old.querySelector('.gpe-graph + .gpe-legend:not([hidden]),.gpe-disk-extra:not([hidden])');
    if(expanded){
      const extra=next.querySelector('.gpe-graph + .gpe-legend,.gpe-disk-extra');
      if(extra){extra.hidden=false;next.querySelector('.gpe-key[aria-expanded]')?.setAttribute('aria-expanded','true');}
    }
    const scroll=old.querySelector('.gpe-disk-scroll,.gpe-distribution');
    const left=scroll?.scrollLeft,top=scroll?.scrollTop,focused=old.contains(document.activeElement)?document.activeElement:null;
    const focusables='button,summary,select,a';
    const index=focused?[...old.querySelectorAll(focusables)].indexOf(focused):-1;
    old.replaceWith(next);
    const table=next.querySelector('.gpe-disk-scroll,.gpe-distribution');if(table&&scroll){table.scrollLeft=left;table.scrollTop=top;}
    const target=next.querySelectorAll(focusables)[index];
    if(target&&target.textContent===focused.textContent)target.focus({preventScroll:true});
  }
  function shareColour(name) {
    // Key colours by share, not current rank, so the two charts correspond.
    let hash=2166136261;
    for(const c of name) hash=Math.imul(hash ^ c.codePointAt(0),16777619);
    return `hsl(${(hash>>>0)%360} 66% ${52+((hash>>>10)%3)*6}%)`;
  }
  function refreshViews(changed) {
    if(changed&&root.querySelector('.gpe-confirm:not([hidden])')&&!job.running){
      deferredUsage=true;changed=false;
    }else if(changed)deferredUsage=false;
    const box=root.querySelector('.gpe-storage');
    if(changed && box && chartMode!=='pools')replaceUsage(box,storageCard());
    const detail=root.querySelector('.gpe-share-usage'),item=index.get(trail[position]);
    if(changed && detail && item?.type==='shares'){
      replaceUsage(detail,shareUsage(item));
      if(item.storageRoles)root.querySelector('.gpe-storage-config')?.replaceWith(shareStorage(item));
    }
    if(changed){
      root.querySelector('.gpr')?.dispatchEvent(new Event('gp-usage-updated'));
      if(item?.type==='storage'&&item.members){
        const group=root.querySelector('.gpe-measured-shares');
        if(group)group.replaceWith(measuredShares(item,group.open));
      }
    }
    root.querySelectorAll('.gpe-job').forEach(updateJob);
  }
  async function usageRequest(action,fields={}) {
    if(requesting || !window.gpUsage || (action==='status'&&document.hidden))return;
    clearTimeout(poll);requesting=true;jobError='';
    if(action!=='status')refreshViews(false);
    let changed=false;
    try {
      const data=await window.gpUsage(action,fields);
      if(!data||data.error)throw Error(data?.error||'Could not read calculation status.');
      job={...data,accounting:data.accounting??job.accounting};
      if(data.usage)for(const i of items){
        if(i.type!=='shares')continue;
        const next=Object.hasOwn(data.usage,i.name)?data.usage[i.name]:{};
        if(JSON.stringify(i.usage)!==JSON.stringify(next)){i.usage=next;changed=true;}
      }
    } catch(e) { jobError=e.message||'Could not reach the server.'; }
    finally {
      if(changed)usageRevision++;
      requesting=false;refreshViews(changed||deferredUsage);
      if(!document.hidden)poll=setTimeout(()=>usageRequest('status'),job.running&&!jobError?2200:60000);
    }
  }
  function startUsage(mode,share) {
    const target=share?'“'+share+'”':'all shares';
    const text=mode==='zfs'?'Refresh ZFS space figures for '+target+'? This can wake disks. File sizes and other filesystems keep their previous figures.':'Calculate both measurements for '+target+'? This reads directory information, may spin up disks and can take a while.';
    const box=root.querySelector('.gpe-job');
    if(!box)return;
    const prompt=box.querySelector('.gpe-confirm');
    const start=button(mode==='zfs'?'Start ZFS refresh':'Start calculation',()=>{
      if(requesting)return;
      prompt.hidden=true;usageRequest('start',share?{mode,share}:{mode});
    });
    prompt.replaceChildren(el('p','',text),start,button('Cancel',()=>{prompt.hidden=true;refreshViews(deferredUsage);}));
    prompt.hidden=false;updateJob(box);start.focus();
  }
  function updateJob(box) {
    const active=job.running;
    const status=box.querySelector('[role=status]');
    const prompt=box.querySelector('.gpe-confirm');
    if(!prompt)return;
    if(active)prompt.hidden=true;
    const confirming=!prompt.hidden;
    updateAccounting(box);
    const notice=job.accounting?.reason||job.message||'';
    const success=/^(Calculation complete\.|ZFS space updated\. Other figures retained\.|No changes to measure\.)$/.test(notice);
    status.textContent=jobError||(requesting?'Contacting server…':confirming?'':active?job.message||'Calculating share sizes…':success?'':notice);
    const counters=[];
    if(active&&!jobError){
      if(known(job.files))counters.push(job.files.toLocaleString()+' files');
      if(known(job.directories))counters.push(job.directories.toLocaleString()+' folders');
      if(known(job.elapsed)||job.started>0)counters.push('Elapsed '+elapsed(known(job.elapsed)?job.elapsed:Date.now()/1000-job.started));
    }
    box.querySelector('.gpe-counters').textContent=counters.join(' · ');
    const progress=box.querySelector('progress');progress.hidden=!active;
    progress.max=Math.max(1,job.total||0);
    if(job.total>0)progress.value=job.done||0;else progress.removeAttribute('value');
    if(active&&job.total&&!jobError)status.textContent+=' · '+(job.done||0)+' of '+job.total+(job.mode==='both'?' locations checked':' checks complete');
    const intro=box.closest('.gpe-share-intro');
    if(intro)updateIntro(intro,active,confirming);
    for(const b of box.querySelectorAll('.gpe-line button')){
      b.disabled=requesting||(b.dataset.op==='cancel'&&!job.jobId);
      b.hidden=confirming|| (b.dataset.op==='check'?!jobError:b.dataset.op==='cancel'?!active:!!active);
    }
  }
  function jobControls(share,first,coverage,dates) {
    const box=el('div','job'),line=el('div','line'),status=el('small'),progress=el('progress');
    status.setAttribute('role','status');progress.setAttribute('aria-label','Calculation progress');
    if(!window.gpUsage){box.append(el('small','','Calculation service unavailable.'));return box;}
    const both=button(share?'Refresh this share':first?'Calculate share sizes':'Refresh all shares',()=>startUsage('both',share),'button','refresh');
    const zfs=button('Refresh ZFS space only',()=>startUsage('zfs',share));
    zfs.title='Updates space used on ZFS datasets only, not file sizes.';
    const cancel=button('Cancel calculation',()=>{if(job.jobId)usageRequest('cancel',{jobId:job.jobId});});cancel.dataset.op='cancel';
    const check=button('Check status',()=>usageRequest('status'));check.dataset.op='check';
    const prompt=el('div','confirm');prompt.hidden=true;line.append(both,zfs,cancel,check);
    const settings=el('a','button','Calculation settings');settings.href='/Settings/GUIPlus#explore';settings.classList.add('localURL');line.append(settings);
    if(coverage)box.dataset.coverage=coverage;
    if(dates)box.dataset.range=dates;
    const details=el('details','group');details.classList.add('gpe-calculation');
    details.append(el('summary','','Calculation details'),el('dl','fields'));
    box.append(el('small','accounting'),line,prompt,progress,status,el('small','counters'),details);updateJob(box);return box;
  }
  function explanation(){
    const why=el('details','why');why.append(el('summary','','Why are these different?'),
      el('p','','A 100 GB virtual disk may only have 25 GB written to it. Its file size is 100 GB, but it may only use 25 GB of space.'),
      el('p','','Compression can save space. ZFS snapshots can keep old data. Shared files and filesystem accounting mean share totals may differ from pool usage. Percentages compare measured shares, not drive capacity.'));
    return why;
  }
  function displayName(item){return item.type==='storage'?item.name.charAt(0).toUpperCase()+item.name.slice(1):item.name;}
  function badges(item){
    const row=el('span','badges');
    for(const value of [item.media,item.filesystem])if(value){const badge=el('span','badge',value);badge.dataset.kind=value;row.append(badge);}
    if(item.encrypted){const lock=icon('lock');lock.title='Encrypted';lock.setAttribute('aria-label','Encrypted');lock.removeAttribute('aria-hidden');row.append(lock);}
    return row;
  }
  function stats(values){
    const grid=el('div','stats');
    for(const [key,value] of values){const cell=el('div');cell.append(el('small','',key),el('strong','',value));grid.append(cell);}
    return grid;
  }
  function utilisation(item){
    const line=el('div','util');if(item.utilisation==null)return line;
    const bar=el('span','bar'),fill=el('span');fill.style.width=Math.min(100,item.utilisation)+'%';bar.append(fill);
    line.append(bar,el('small','',item.utilisation+'% used'));return line;
  }
  function measuredOn(item,share){
    const locations=usageOf(share).locations||[];
    const matching=locations.filter(l=>item.name==='Array'?/^disk[0-9]+$/.test(l.name):l.name===item.name);
    return matching.length&&matching.every(l=>known(l.space))?matching.reduce((sum,l)=>sum+l.space,0):null;
  }
  function shareStorage(item){
    const box=el('div','storage-config');box.append(el('h3','','Storage configuration'));
    for(const key of ['Primary storage','Secondary storage']){
      const pool=items.find(i=>i.type==='storage'&&i.name===item.storageRoles[key]);
      const row=el('div','line');row.append(el('strong','',key.split(' ')[0]));
      if(!pool){row.append(el('span','',item.fields[key]||'None'));box.append(row);continue;}
      row.append(button(displayName(pool),()=>open(pool.id),'crumb','angle-right'),badges(pool));box.append(row);
      if(pool.capacity>0){
        box.append(utilisation(pool),el('p','sub',bytes(pool.used)+' used · '+bytes(pool.free)+' free on '+displayName(pool)));
        const used=measuredOn(pool,item);
        if(used>0&&pool.used>=used&&pool.status==='Mounted'&&!partialFor(usageOf(item),'space')){
          box.append(el('p','sub','This share’s cached measurement accounts for about '+(100*used/pool.used).toFixed(1)+'% of used space on '+displayName(pool)+', not of its total capacity.'));
        }
      }
    }
    return box;
  }
  function measuredShares(pool,expanded=false){
    const rows=items.filter(i=>i.type==='shares').map(i=>[i,measuredOn(pool,i)]).filter(([,n])=>n>0).sort((a,b)=>b[1]-a[1]);
    const group=el('details','group');group.classList.add('gpe-measured-shares');group.open=expanded;group.hidden=!rows.length;
    group.append(el('summary','','Shares with measured data ('+rows.length+')'),el('p','sub','Cached measurements by location. The configured destination may differ.'));
    for(const [share,n] of rows)group.append(itemButton(share,bytes(n)+' measured on '+displayName(pool)+(partialFor(usageOf(share),'space')?' · Partial or earlier figures':'')));
    return group;
  }
  function shareUsage(item){
    const u=usageOf(item),box=el('div','share-usage');
    box.append(el('h3','','Share size'),stats(Object.entries(metrics).map(([key,label])=>[label,amount(u[key])+(known(u[key])&&partialFor(u,key)?' (partial)':'')])));
    for(const [key,label] of Object.entries(metrics)){
      if(!known(u[key]))continue;
      const dates=range(u[key+'Oldest'],u[key+'At']);
      if(dates)box.append(el('p','sub',label+' · '+dates));
      if(partialFor(u,key)){
        const fresh=u[key+'Fresh'];
        box.append(el('p','sub',label+': some locations couldn’t be measured.'+(known(fresh)&&fresh!==u[key]&&!(key==='size'&&u.native)?' Verified subtotal: '+bytes(fresh)+'.':'')));
      }else if(u[key+'Refresh']){
        box.append(el('small','sub','The '+label.toLowerCase()+' may have changed since the last calculation.'));
      }
    }
    if(u.native)box.append(el('p','sub','The file size comes from Unraid Compute. The breakdown below uses the last GUI Plus measurements.'));
    box.append(explanation());
    if(u.missing?.length)box.append(el('p','sub','Waiting for measurements: '+u.missing.join(', ')));
    if(u.staleAbsent?.length)box.append(el('p','sub','Previously absent, not rechecked: '+u.staleAbsent.join(', ')));
    if(u.locations?.length){
      const wrap=el('div','distribution'),table=el('table'),tr=table.createTHead().insertRow();
      for(const text of ['Location','Space used','File size','Snapshots'])tr.append(el('th','',text));
      const body=table.createTBody();
      for(const loc of u.locations){
        const row=body.insertRow(),name=row.insertCell();
        if(highlight?.id===item.id&&highlight.location===loc.name)row.classList.add('gpe-highlight-location');
        const folder=typeof loc.url==='string'&&/^\/(?:Shares\/)?Browse\?dir=/.test(loc.url)?link(loc.name,loc.url,true):null;
        name.append(folder||el('strong','',loc.name));if(loc.method)name.append(el('small','',loc.method));
        if(loc.mounted===false)name.append(el('small','','Not mounted'));
        for(const key of ['space','size','snapshots']){
          const cell=row.insertCell();cell.textContent=key==='snapshots'&&!known(loc[key])?'—':amount(loc[key]);
          const field=key==='snapshots'?'space':key;
          if(known(loc[key])&&loc[field+'At'])cell.append(el('small','',when(loc[field+'At'])));
          if(known(loc[key])&&staleFor(loc,field))cell.append(el('small','',loc.historical?'Historical':key==='size'&&loc.hidden?'Incomplete: a child dataset can’t be read':'Previous measurement'));
          else if(known(loc[key])&&loc[field+'Refresh']&&key!=='snapshots')cell.title='This location may have changed since it was measured.';
        }
      }
      wrap.append(table);box.append(el('h3','','Storage by location'),wrap);
    }
    box.append(jobControls(item.name,false));return box;
  }
  function overviewCapacity(){
    // One catalogue record per array or pool, never individual members. File
    // systems can reserve space: don't derive free from capacity minus used.
    const scopes=items.filter(i=>i.type==='storage');
    const valid=scopes.filter(i=>i.status!=='Unavailable'&&known(i.capacity)&&i.capacity>0&&known(i.used)&&i.used<=i.capacity);
    if(!valid.length)return null;
    const partial=valid.length!==scopes.length||valid.some(i=>i.status==='Partial');
    const sum=field=>valid.reduce((n,s)=>n+s[field],0);
    const capacity=sum('capacity'),used=sum('used');
    const free=valid.every(i=>known(i.free)&&i.free<=i.capacity)?bytes(sum('free')):'Unknown';
    const box=el('div','capacity'),totals=stats([['Capacity',bytes(capacity)],['Used',bytes(used)],['Free',free]]);
    const array=valid.some(s=>s.name==='Array'),pools=valid.length>Number(array);
    const scope=array?(pools?'Array and pools':'Array'):(valid.length===1?'Pool':'Pools');
    const pct=used/capacity*100,bar=el('div','capacity-track'),fill=el('span');
    fill.style.width=pct+'%';bar.append(fill);
    const label=el('div','capacity-label');
    label.append(el('strong','',scope+(partial?' · Partial figures':'')),el('small','',Number(pct.toFixed(1))+'% used'));
    box.append(label,totals,bar);
    if(partial)box.append(el('small','','Only mounted storage with available figures is included.'));
    return box;
  }
  function updateIntro(intro,active,confirming){
    const track=intro.querySelector('.gpe-intro-progress'),number=intro.querySelector('.gpe-caption strong'),label=intro.querySelector('.gpe-caption small');
    const centre=intro.querySelector('.gpe-intro-action');
    const determinate=active&&!jobError&&known(job.total)&&job.total>0&&known(job.done);
    const pct=determinate?Math.min(100,100*job.done/job.total):0;
    track.setAttribute('stroke-dasharray',pct+' 100');
    track.style.visibility=pct?'visible':'hidden';
    number.textContent=determinate?Math.floor(pct)+'%':intro.dataset.count;
    label.textContent=!active?'Not calculated':jobError?'Status unavailable':!determinate?'Checking…':job.mode==='both'?'Locations checked':'Checks complete';
    if(centre)centre.disabled=!!active||requesting||confirming;
    intro.querySelector('.gpe-intro-copy').hidden=!!active||confirming;
  }
  function shareIntro(graph,ring,svg,count){
    graph.classList.add('gpe-share-intro');graph.dataset.count=count.toLocaleString()+(count===1?' share':' shares');
    for(const cls of ['track','progress']){
      const arc=document.createElementNS(svg.namespaceURI,'circle');
      for(const [attr,value] of Object.entries({cx:60,cy:60,r:49,fill:'none','stroke-width':15,pathLength:100,transform:'rotate(-90 60 60)'}))arc.setAttribute(attr,value);
      arc.classList.add('gpe-intro-'+cls);svg.append(arc);
    }
    if(window.gpUsage){
      const centre=button('',()=>startUsage('both',null),'intro-action');
      centre.title='Calculate share sizes';centre.setAttribute('aria-label',centre.title);ring.append(centre);
    }
    const panel=el('div','intro-panel'),copy=el('div','intro-copy');
    copy.append(el('strong','',metric==='space'?'See how much space each share uses':'Compare file sizes across shares'),el('p','sub','Calculate your share sizes to compare them in this chart. This may spin up disks.'));
    const jobBox=jobControls(null,true);
    panel.append(copy,jobBox);graph.replaceChildren(ring,panel);
    updateIntro(graph,job.running,false);
    return graph;
  }
  function storageCard(){
    const box=card('Storage'),controls=el('div','line');box.classList.add('gpe-storage');
    function switcher(parent,label,selected,action){
      const b=button(label,action);b.setAttribute('aria-pressed',String(selected));parent.append(b);
    }
    for(const [key,label] of [['shares','Shares'],['pools','Pools'],['disks','Disks']])switcher(controls,label,chartMode===key,()=>{chartMode=key;box.replaceWith(storageCard());});
    box.append(controls);
    if(chartMode==='disks'){
      const host=el('div','disk-host');box.append(host);
      window.gpDiskView.mount(host,{items,metric,bytes,colour:shareColour,diskName,
        selectDisk:name=>{diskName=name;},setMetric:key=>{metric=key;save('measurement',metric);},
        open:(id,location)=>fromTool(id,location,'Disks')});
      return box;
    }
    const pools=chartMode==='pools',all=items.filter(i=>i.type===(pools?'storage':'shares'));
    if(!pools){const capacity=overviewCapacity();if(capacity)box.append(capacity);}
    if(!all.length){box.append(el('p','sub',pools?'Storage figures aren’t available.':'No shares found.'));return box;}
    if(!pools&&all.some(item=>known(usageOf(item).space)||known(usageOf(item).size))){
      const choices=el('div','line');
      for(const [key,label] of Object.entries(metrics))switcher(choices,label,key===metric,()=>{metric=key;save('measurement',key);replaceUsage(box,storageCard());});
      box.append(choices,el('p','sub',metric==='space'?'How much space your data takes up on your drives.':'The combined size of your files, like Compute on the Shares page.'),explanation());
    }
    const rows=all.map((item,ix)=>{
      const u=usageOf(item);
      return {label:displayName(item),item,amount:pools?item.used:u[metric],capacity:item.capacity,partial:pools?item.status==='Partial':partialFor(u,metric),oldest:u[metric+'Oldest'],at:u[metric+'At'],native:metric==='size'&&u.native,colour:pools?palette[ix%palette.length]:shareColour(item.name),action:()=>open(item.id)};
    });
    const measured=rows.filter(s=>known(s.amount)&&(!pools||(s.item.status!=='Unavailable'&&known(s.capacity)&&s.capacity>0&&s.capacity>=s.amount)));
    const incomplete=measured.filter(s=>s.partial).length;
    const total=measured.reduce((n,s)=>n+s.amount,0),partial=measured.some(s=>s.partial);
    const slices=pools?measured:measured.sort((a,b)=>b.amount-a.amount||a.label.localeCompare(b.label)).slice(0,6);
    const extra=el('div','legend');extra.hidden=true;
    if(!pools&&measured.length>6){
      const others=measured.slice(6);
      slices.push({label:'Other shares ('+others.length+')',colour:'#8994a3',partial:others.some(s=>s.partial),amount:others.reduce((n,s)=>n+s.amount,0),action:()=>{extra.hidden=!extra.hidden;}});
    }
    const graph=el('div','graph'),ring=el('div','ring'),legend=el('div','legend');graph.append(ring,legend);
    const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');svg.setAttribute('viewBox','0 0 120 120');svg.setAttribute('aria-hidden','true');
    const caption=el('div','caption'),number=el('strong','',bytes(total)),captionText=pools?'Used':partial||measured.length!==all.length?'Partial total':metrics[metric],unit=el('small','',captionText);
    caption.append(number,unit);ring.append(svg,caption);
    const capacitySum=pools?measured.reduce((sum,r)=>sum+r.capacity,0):0;
    function poolCaption(used,capacity,label){number.textContent=(100*used/capacity).toFixed(1)+'%';unit.textContent=label+' · '+bytes(used)+' / '+bytes(capacity);}
    if(pools&&capacitySum)poolCaption(total,capacitySum,'Used');
    if(pools){
      graph.classList.add('gpe-pools');const headers=el('div','pool-head');
      ['','Storage','Media / FS','Used','Free','Full'].forEach(t=>headers.append(el('small','',t)));legend.append(headers);
    }
    let offset=0;
    function entry(slice,expanded){
      const fraction=total?slice.amount/total*100:0,row=button('',slice.action,'key');row.style.setProperty('--gpe-tone',slice.colour);
      row.append(el('span','dot'),el('strong','',slice.label+(slice.partial?' (partial)':'')),el('span','',bytes(slice.amount)));
      if(pools){
        row.classList.add('gpe-pool-row');const pct=slice.amount/slice.capacity*100;
        const bar=el('span','bar'),fill=el('span');fill.style.width=pct+'%';bar.append(fill);
        row.children[1].after(badges(slice.item));row.append(el('span','',amount(slice.item.free)),el('small','',Math.round(pct)+'%'),bar);
        row.title=bytes(slice.amount)+' used of '+bytes(slice.capacity);
      }else{
        row.classList.add('gpe-size-key');row.append(el('small','',!total?'—':fraction>0&&fraction<.1?'<0.1%':Number(fraction.toFixed(1))+'%'));
        if(slice.at)row.title=(slice.native?'Unraid Compute · ':'')+range(slice.oldest,slice.at);
      }
      if(expanded){extra.append(row);return;}
      legend.append(row);
      const arc=document.createElementNS(svg.namespaceURI,'circle');
      for(const [attr,value] of Object.entries({cx:60,cy:60,r:49,fill:'none',stroke:slice.colour,'stroke-width':15,pathLength:100,'stroke-dasharray':fraction+' '+(100-fraction),'stroke-dashoffset':-offset,transform:'rotate(-90 60 60)'}))arc.setAttribute(attr,value);
      offset+=fraction;if(fraction>0)svg.append(arc);arc.addEventListener('click',slice.action);
      function highlight(on){arc.setAttribute('stroke-width',on?18:15);row.classList.toggle('gpe-hover',on);number.textContent=bytes(on?slice.amount:total);unit.textContent=on?slice.label:captionText;if(pools)poolCaption(on?slice.amount:total,on?slice.capacity:capacitySum,on?slice.label:'Used');}
      for(const n of [row,arc]){n.addEventListener('mouseenter',()=>highlight(true));n.addEventListener('mouseleave',()=>highlight(false));n.addEventListener('focus',()=>highlight(true));n.addEventListener('blur',()=>highlight(false));}
    }
    if(measured.length){
      slices.forEach(s=>entry(s,false));if(!pools)measured.slice(6).forEach(s=>entry(s,true));
      if(!total)ring.classList.add('gpe-empty-ring');box.append(graph,extra);
    }else if(pools)box.append(el('p','empty-usage','Storage figures aren’t available.'));
    else box.append(shareIntro(graph,ring,svg,all.length));
    if(pools){
      const capacity=measured.reduce((n,s)=>n+s.capacity,0);
      const free=measured.every(r=>known(r.item.free))?measured.reduce((n,r)=>n+r.item.free,0):null;
      if(measured.length)box.append(el('p','sub',bytes(capacity)+' total · '+(free===null?'Free space unknown':bytes(free)+' free')+(partial||measured.length!==all.length?' · Only storage with known figures is included.':'')));
      if(measured.length!==all.length)box.append(button('Browse storage',()=>browse('storage')));
    }else{
      const times=measured.flatMap(s=>[s.at,s.oldest]).filter(t=>t>0);
      const dates=times.length?range(Math.min(...times),Math.max(...times)):'';
      if(measured.some(s=>s.native))box.append(el('p','sub','Includes file sizes calculated by Unraid.'));
      const missing=rows.filter(s=>!known(s.amount));
      const coverage=measured.length?(incomplete||missing.length?
        [measured.length-incomplete+' complete',incomplete?incomplete+' partial':''].filter(Boolean).join(' · '):
        measured.length+(measured.length===1?' share measured':' shares measured')):'';
      if(missing.length){const list=el('details','group');list.append(el('summary','',missing.length+' not calculated'));missing.forEach(s=>list.append(button(s.label,s.action,'item')));box.append(list);}
      if(measured.length)box.append(jobControls(null,false,coverage,dates));
    }
    return box;
  }
  function discoveryContext(){return {items,index,el,button,open,tool,browse,icon,card,types,link,heading,itemIcon};}
  function tagCard() {
    const box = card('Tags'), tags = new Map();
    items.forEach(item => {
      const seen = new Set();
      for (const name of item.tags || []) {
        const key = name.toLowerCase(); if (seen.has(key)) continue; seen.add(key);
        if (!tags.has(key)) tags.set(key,{name,count:0,colours:new Set()}); tags.get(key).count++;tags.get(key).colours.add(item.tagColours?.[name]||'neutral');
      }
    });
    const rows = [...tags.values()].sort((a,b)=>b.count-a.count || a.name.localeCompare(b.name));
    if(!rows.length){
      if(window.gpDiscover)window.gpDiscover.emptyTags(box,discoveryContext());
      else box.append(el('p','sub','Your tags will appear here once you’ve assigned them.'));
    }
    rows.forEach((entry,i) => {
      const b = button('',()=>browse('',entry.name),'tagbar'); b.hidden = i>=10;
      if(entry.colours.size===1){
        b.dataset.color=[...entry.colours][0];
        b.style.setProperty('--gpe-tone','var(--gp-tag-color,var(--accent))');
      }
      const bar = el('span','bar'), fill = el('span'); fill.style.width = entry.count / rows[0].count * 100 + '%';
      bar.append(fill); b.append(el('span','',entry.name),bar,el('strong','',entry.count)); box.append(b);
    });
    if (rows.length>10) box.append(button('Show all '+rows.length, e=>{box.querySelectorAll('[hidden]').forEach(b=>b.hidden=false);e.currentTarget.remove();}));
    return box;
  }
  function savedCard(historyList) {
    const box = card(historyList?'Recently explored':'Favourites');
    if (historyList) {
      const controls = el('div','line'), l=el('label'), check=el('input');check.type='checkbox';check.checked=remember;
      check.onchange=()=>{remember=check.checked;save('remember',remember);if(!remember){recent=[];save('recent',null);}box.replaceWith(savedCard(true));};
      l.append(check,document.createTextNode(' Remember on this browser')); controls.append(l);
      if (remember && recent.length) controls.append(button('Clear',()=>{recent=[];save('recent',null);box.replaceWith(savedCard(true));}));
      box.append(controls);if(!remember){box.classList.add('gpe-saved-empty');return box;}
    }
    const saved=(historyList?recent:favourites).map(id=>index.get(id)).filter(Boolean);
    if(!saved.length)box.classList.add('gpe-saved-empty');
    if (!saved.length) box.append(el('p','sub',historyList?'No recent items yet.':'Open an item and select the star to save it here.'));
    saved.forEach(item=>box.append(itemButton(item,heading(item))));return box;
  }
  function overview() {
    const opts=window.gpExploreOptions||{}, cards = el('div','cards'), grid = el('div','grid');
    content.replaceChildren();
    if(!items.length){content.append(el('p','sub','No items are available to explore.'));return;}
    for(const type of ['docker','vms','shares','plugins']) {
      const b = button('',()=>browse(type),'tile');
      b.append(icon(types[type][1]),el('span','',types[type][0]),el('strong','',items.filter(i=>i.type===type).length),icon('angle-right'));window.gpDiscover?.tile(b,type,discoveryContext());cards.append(b);
    }
    if(opts.cards!==false)content.append(cards);
    if(opts.storage!==false)grid.append(storageCard());
    const side=el('div','discovery-stack');
    if(window.gpDiscover&&opts.cards!==false)side.append(window.gpDiscover.relationships(discoveryContext()));
    if(opts.tags!==false)side.append(tagCard());
    if(side.children.length)grid.append(side);
    if(grid.children.length){grid.classList.add('gpe-overview');content.append(grid);}
    const tools=el('div','tools');tools.append(el('strong','','Explore tools'),relationshipsButton,applicationsButton,mappingsButton);content.append(tools);
    if(opts.saved!==false){const saved=el('div','grid');saved.classList.add('gpe-saved-grid');saved.append(savedCard(false),savedCard(true));content.append(saved);}
  }
  function paths(item, target) {
    if (!item.paths?.length) return;
    target.append(el('h3','','Storage paths'));
    const more=el('details','group');
    more.append(el('summary','','More paths ('+Math.max(0,item.paths.length-3)+')'));
    const ordered=item.paths.slice().sort((a,b)=>Number(b.label==='Appdata')-Number(a.label==='Appdata'));
    for (const [n,p] of ordered.entries()) {
      const row = el('div','path');row.append(el('strong','',p.label||'Path'),el('code','',p.path));
      if(p.guest||p.access)row.append(el('small','sub',[p.guest?(item.type==='docker'?'Container: ':'Guest: ')+p.guest:'',p.access].filter(Boolean).join(' · ')));
      const actions=el('div','line'),folder=link('Open folder',p.url,true);
      const share=(p.path||'').split('/')[3];
      const relatedShare=(item.related||[]).find(edge=>edge.group==='Referenced shares'&&index.get(edge.id)?.name===share);
      if(relatedShare)actions.append(button('Explore '+share,()=>open(relatedShare.id),'button','angle-right'));
      if(folder){folder.title=p.folder||p.path;actions.append(folder);}
      const copy=button('Copy path',async()=>{
        try {
          if(navigator.clipboard?.writeText)await navigator.clipboard.writeText(p.path);
          else {
            const area=el('textarea');area.value=p.path;row.append(area);area.select();
            try{if(!document.execCommand('copy'))throw Error();}finally{area.remove();}
          }
          copy.textContent='Copied';setTimeout(()=>copy.textContent='Copy path',1600);
        }catch(_){const range=document.createRange();range.selectNodeContents(row.querySelector('code'));window.getSelection().removeAllRanges();window.getSelection().addRange(range);copy.textContent='Path selected. Copy manually.';}
      },'button','copy');actions.append(copy);row.append(actions);(n<3?target:more).append(row);
    }
    if(ordered.length>3)target.append(more);
  }
  function related(item, target) {
    const groups = new Map();
    for(const edge of item.related||[]){
      if(!index.has(edge.id))continue;const name=edge.group||'Other';
      if(!groups.has(name))groups.set(name,[]);groups.get(name).push(edge);
    }
    if(!groups.size)return;target.append(el('h3','','Related'));
    const priority=['Referenced shares','Container mappings','VM references','Configured shares','Configured storage','Same path','Overlapping paths'];
    const rank=k=>priority.includes(k)?priority.indexOf(k):99;
    const extra=el('details','group');extra.append(el('summary','','Additional information'));
    [...groups].sort(([a],[b])=>rank(a)-rank(b)).forEach(([name,edges])=>{
      const group=el('details','group');group.append(el('summary','',name+' ('+edges.length+')'));
      function add(edge){group.append(itemButton(index.get(edge.id),edge.reason||heading(index.get(edge.id))));}
      edges.slice(0,5).forEach(add);
      if(edges.length>5)group.append(button('Show all '+edges.length,e=>{e.currentTarget.remove();edges.slice(5).forEach(add);}));
      if(name==='Same share, separate paths'||name==='Same share name, different roots')extra.append(group);
      else target.append(group);
    });
    if(extra.childElementCount>1)target.append(extra);
  }
  let keyboardNavigation=false;
  document.addEventListener('keydown',()=>{keyboardNavigation=true;});
  document.addEventListener('pointerdown',()=>{keyboardNavigation=false;});
  function details() {
    const item=index.get(trail[position]);pane.replaceChildren();
    clear.disabled=!item&&!scope&&!tag&&!search.value.trim();
    content.classList.toggle('gpe-detail-open',!!item);
    list.querySelectorAll('[data-gpe-id]').forEach(b=>b.setAttribute('aria-current',String(b.dataset.gpeId===item?.id)));
    if(!item){pane.append(el('p','sub','Choose a result to see its details and connections.'));return;}
    const nav=el('div','line');
    const back=button('Back',()=>step(position-1),'button','angle-left'),next=button('Forward',()=>step(position+1),'button','angle-right');
    back.disabled=position===0;next.disabled=position===trail.length-1;
    if(historyViews.length)nav.append(button('Return to '+historyViews.at(-1).label,returnView,'button','arrow-left'));
    nav.append(back,next,button('Back to results',()=>{trail=[];position=-1;setHash();details();list.focus();}));pane.append(nav);
    const crumbs=el('nav','crumbs');crumbs.setAttribute('aria-label','Exploration path');
    trail.slice(0,position+1).forEach((id,i)=>{
      if(i>0&&i<position-2){if(i===1)crumbs.append(el('span','','…'));return;}
      if(i)crumbs.append(icon('angle-right'));
      crumbs.append(i===position?el('span','',item.name):button(index.get(id).name,()=>step(i),'crumb'));
    });if(position>0)pane.append(crumbs);
    const title=el('div','line'),name=el('h2','',displayName(item));
    const star=button('',()=>{const on=favourites.includes(item.id);favourites=on?favourites.filter(id=>id!==item.id):[...favourites,item.id];save('favourites',favourites);setStar();},'button');
    function setStar(){const on=favourites.includes(item.id);star.replaceChildren(icon(on?'star':'star-o'));star.setAttribute('aria-pressed',String(on));star.title=on?'Remove from favourites':'Add to favourites';star.setAttribute('aria-label',star.title);}
    if(item.type==='docker')title.append(itemIcon(item));
    const kind=item.type==='networks'?item.fields?.Kind:'';
    const networkDetails=kind==='Docker network'&&window.gpNetCheck;
    setStar();title.append(name,star);pane.append(title,el('p','sub',[kind||heading(item),item.status].filter(Boolean).join(' · ')));
    if(item.description)pane.append(el('p','',item.description));
    const links=el('div','line');for(const l of item.links||[]){const a=link(l.label,l.url);
        if(a&&item.type==='docker'&&l.label==='Open WebUI'&&window.gpWebUI){a.dataset.gpWebui=item.name;window.gpWebUI.updateLink(a);}
        if(a)links.append(a);}if(links.children.length)pane.append(links);
    if(item.type==='disks')links.append(button('Show share breakdown',()=>showDisk(item.diskName)));
    if(item.type==='docker')links.append(button('Path mappings',()=>tool('mappings',{containerId:item.id})),button('Compare mappings',()=>tool('mappings',{containerId:item.id,ids:[item.id],compare:true})));
    if(item.type==='storage'&&item.disks?.length)links.append(button('Explore disks',()=>showDisk(item.disks[0].name)));
    const tags=el('div','line');for(const t of item.tags||[])tags.append(button('#'+t,()=>browse('',t),'chip'));if(tags.children.length)pane.append(tags);
    if(item.type==='docker'&&window.gpAppLinks){
      const box=el('div','applications');pane.append(box);window.gpAppLinks.render(box,item,items,open);
    }
    const fields=el('dl','fields');
    function field(k,v){if(v!=null&&v!=='')fields.append(el('dt','',k),el('dd','',v));}
    const folder=item.paths?.find(p=>p.url);
    if(folder&&['shares','storage'].includes(item.type)){const a=link('Open folder',folder.url,true);if(a)links.append(a);}
    if(item.storageRoles)pane.append(shareStorage(item));
    Object.entries(item.fields||{}).forEach(([k,v])=>{
      if(item.storageRoles&&['Primary storage','Secondary storage','SMB export','NFS export'].includes(k))return;
      if(item.members&&['Type','Storage media','Filesystem','Encryption','Devices'].includes(k))return;
      if(kind&&k==='Kind'||networkDetails&&k==='Driver')return;
      if(kind==='Docker network'&&k==='Parent interface'){
        const parent=(item.related||[]).map(e=>index.get(e.id)).find(o=>o?.type==='networks'&&o.fields?.Kind==='Host bridge'&&o.name===v);
        if(parent){const dd=el('dd');dd.append(button(v+' · Host bridge',()=>open(parent.id),'network-link'));fields.append(el('dt','',k),dd);return;}
      }
      if(item.type==='docker'&&k==='Network mode'){
        const net=items.find(r=>r.type==='networks'&&r.fields?.Kind==='Docker network'&&r.name===v);
        if(net){const dd=el('dd');dd.append(button(v+' · View network',()=>open(net.id)));fields.append(el('dt','',k),dd);return;}
      }
      field(k,v);
    });
    if(!item.members&&Number.isFinite(item.used)&&Number.isFinite(item.capacity)&&item.capacity>0)field('Storage',bytes(item.used)+' used of '+bytes(item.capacity));

    if(item.ports?.length&&!item.fields?.['Published ports'])field('Published ports',item.ports.map(([a,b])=>a===b?String(a):a+'–'+b).join(', '));
    if(fields.children.length)pane.append(fields);
    if(networkDetails||(window.gpNetCheck&&item.type==='docker')){
      const check=el('div','network-check');pane.append(check);window.gpNetCheck.render(check,item);
    }
    if(item.type==='storage'&&item.members){
      const summary=el('div','line');summary.append(badges(item),el('span','',item.fields.Type));
      if(item.fields.Encryption!=='Yes')summary.append(el('small','','Encryption: '+item.fields.Encryption));
      pane.append(summary);
      if(item.capacity>0)pane.append(stats([['Total',bytes(item.capacity)],['Used',bytes(item.used)],['Free',bytes(item.free)]]),utilisation(item));
      pane.append(measuredShares(item));
      const group=el('details','group');group.append(el('summary','','Physical devices ('+item.members.length+')'));
      for(const m of item.members){const row=el('div','path');row.append(el('strong','',m.name+' · '+(m.device||'Unavailable')),el('small','sub',[m.media,m.filesystem,m.capacity?bytes(m.capacity):'',m.pct!=null?m.pct+'% used':'',m.state].filter(Boolean).join(' · ')));group.append(row);}
      pane.append(group);
    }
    if(item.type==='shares')pane.append(shareUsage(item));
    if(item.storageRoles){
      pane.append(el('h3','','Network sharing'),stats(['SMB','NFS'].map(k=>[k,item.fields[k+' export']||'Unknown'])));
    }
    paths(item,pane);
    if(item.observations?.length){const notes=el('ul');item.observations.forEach(t=>notes.append(el('li','',t)));pane.append(el('h3','','Configuration notes'),notes);}
    related(item,pane);pane.scrollTop=0;
    if(narrow.matches)pane.scrollIntoView({block:'nearest'});
    name.tabIndex=-1;if(keyboardNavigation)name.focus({preventScroll:true});
  }
  function setHash(){
    const id=trail[position];const hash=id?'#item='+encodeURIComponent(id):'';
    try{history.replaceState(history.state,'',location.pathname+location.search+hash);}catch(_){}
  }
  function step(i){if(i<0||i>=trail.length)return;position=i;setHash();details();}
  function open(id){
    if(!index.has(id))return;
    if(!list?.isConnected){scope='';tag='';search.value='';render(true);}
    if(trail[position]!==id){trail=trail.slice(0,position+1);trail.push(id);if(trail.length>60)trail.shift();position=trail.length-1;}
    rememberItem(id);setHash();details();
  }
  let overviewButton,browseButton,relationshipsButton,applicationsButton,mappingsButton,diskName='',highlight=null;
  const historyViews=[];
  function rememberView(label){
    const nodes=Array.from(content.childNodes),scroll=[content,...content.querySelectorAll('*')].filter(n=>n.scrollTop||n.scrollLeft).map(n=>[n,n.scrollLeft,n.scrollTop]);
    historyViews.push({label,nodes,scroll,scope,tag,trail,position,list,pane,highlight,usageRevision,query:search.value,top:scrollY,
      classes:content.className,controls:[overviewButton,browseButton,relationshipsButton,applicationsButton,mappingsButton,filters,clear].map(n=>[n,n.hidden,n.disabled])});
    if(historyViews.length>6)historyViews.shift();
  }
  function returnView(){
    const v=historyViews.pop();if(!v){overviewButton.click();return;}
    ({scope,tag,trail,position,list,pane,highlight}=v);search.value=v.query;content.className=v.classes;
    content.replaceChildren(...v.nodes);scheduleFit();v.controls.forEach(([n,hidden,disabled])=>{n.hidden=hidden;n.disabled=disabled;});
    v.scroll.forEach(([n,x,y])=>{n.scrollLeft=x;n.scrollTop=y;});setHash();window.scrollTo(0,v.top);
    if(!filters.hidden)updateCounts();
    refreshViews(v.usageRevision!==usageRevision);
    if(!scope||scope==='docker')updateChains(list);
    content.querySelectorAll('.gpa,.gpr').forEach(box=>box.dispatchEvent(new Event('gp-app-refresh')));
  }
  function fromTool(id,location,label){
    if(!index.has(id))return;rememberView(label);highlight={id,location};
    trail=[];position=-1;scope=index.get(id).type;tag='';search.value='';render(true);open(id);
    if(location)pane.querySelector('.gpe-highlight-location')?.scrollIntoView({block:'nearest'});
  }
  function showDisk(name){
    window.gpDiskView.chart();diskName=name;chartMode='disks';
    tool('disks');
  }
  function tool(kind,options={}){
    const label={relationships:'Relationships',mappings:'Path mappings',disks:'Disks'}[kind];
    if(list?.isConnected||content.querySelector('.gpe-tool'))rememberView(content.querySelector('.gpe-tool')?.dataset.title||'results');
    scope='';tag='';trail=[];position=-1;search.value='';setHash();
    overviewButton.hidden=false;browseButton.hidden=relationshipsButton.hidden=applicationsButton.hidden=mappingsButton.hidden=filters.hidden=clear.hidden=true;
    content.classList.remove('gpe-detail-open');const host=el('div','tool');host.dataset.title=label;content.replaceChildren(host);
    const context={items,open:id=>fromTool(id,null,label),back:returnView,disk:showDisk,...options};
    if(kind==='relationships')context.compare=ids=>tool('mappings',{ids,compare:true});
    if(kind==='disks'){host.append(button('Back',returnView,'button','arrow-left'),storageCard());}
    else if(kind==='mappings')window.gpMappings.mount(host,context);
    else window.gpRelationships.mount(host,context);
    root.scrollIntoView({block:'start'});
  }
  function updateCounts(){
    const q=search.value.trim();

    const candidates=items.filter(i=>(!tag||(i.tags||[]).some(t=>t.toLowerCase()===tag.toLowerCase()))&&(!q||window.gpExploreMatch(i,q)));
    const counts=new Map();
    for(const item of candidates)counts.set(item.type,(counts.get(item.type)||0)+1);
    filters.querySelectorAll('button').forEach(b=>{
      const type=b.dataset.type, count=type?(counts.get(type)||0):candidates.length;
      b.setAttribute('aria-pressed',String(type===scope));
      b.querySelector('small').textContent=count;
      b.hidden=!!type&&!count&&scope!==type;
    });
    return {candidates,counts};
  }
  // Measure on layout changes, not on every scroll. Changing a pane’s height
  // while scrolling the page would move the boundary under the pointer.
  let resizeFrame=0;
  function fitPanes(){
    const split=content?.querySelector('.gpe-split');if(!split)return;
    const viewport=window.visualViewport;
    let bottom=viewport?viewport.offsetTop+viewport.height:innerHeight;
    const footer=document.getElementById('footer');
    if(footer&&getComputedStyle(footer).position==='fixed'&&footer.offsetHeight)bottom=Math.min(bottom,footer.getBoundingClientRect().top);
    const top=Math.max(0,split.getBoundingClientRect().top+window.scrollY);
    const room=Math.max(260,Math.floor(bottom-top-40));
    split.style.setProperty('--gpe-pane-height',room+'px');
  }
  function scheduleFit(){
    if(!resizeFrame)resizeFrame=requestAnimationFrame(()=>{resizeFrame=0;fitPanes();});
  }
  function watchLayout(bar){
    window.addEventListener('resize',scheduleFit);
    window.visualViewport?.addEventListener('resize',scheduleFit);
    if(!window.ResizeObserver)return;
    const observer=new ResizeObserver(scheduleFit);
    for(const node of [bar,filters,report,...document.querySelectorAll('#header,#menu,#footer,#gp-explore>.gpe-sub')])if(node)observer.observe(node);
  }
  function render(force=false){
    const q=search.value.trim(), browsing=!!(force||scope||tag||q);
    overviewButton.hidden=!browsing;
    browseButton.hidden=relationshipsButton.hidden=applicationsButton.hidden=mappingsButton.hidden=browsing;
    clear.hidden=!browsing;
    clear.disabled=!q&&!scope&&!tag&&!trail.length;
    filters.hidden=!browsing;
    content.classList.remove('gpe-detail-open');
    if(!browsing){overview();return;}
    const {candidates,counts}=updateCounts();
    const matches=scope?candidates.filter(i=>i.type===scope):candidates;
    const split=el('div','split');list=el('div','results');list.tabIndex=-1;pane=el('div','pane');pane.id='gp-explore-details';list.id='gp-explore-results';
    const summary=el('div','line');
    if(!scope&&counts.size>1)summary.append(el('strong','',matches.length+' results'));
    if(tag)summary.append(button('#'+tag+' ×',()=>browse(scope),'chip'));
    if(tag&&matches.some(i=>i.type==='docker'))summary.append(button('Compare containers',()=>tool('mappings',{tag,compare:true})));
    if(summary.children.length)list.append(summary);
    if(!scope&&!matches.length)list.append(el('p','sub','No matches. Try another search or category.'));
    const alphabetical=(a,b)=>names.compare(a.name,b.name);
    if(scope)categoryList(list,scope,matches.sort(alphabetical));
    else for(const type of Object.keys(types)){
      const rows=matches.filter(i=>i.type===type).sort(alphabetical);if(!rows.length)continue;
      list.append(el('h3','',(type==='docker'?'Docker containers':types[type][0])+' ('+rows.length+')'));
      for(const item of rows){const b=itemButton(item);b.dataset.gpeId=item.id;list.append(b);}
    }
    split.append(list,pane);content.replaceChildren(split);fitPanes();details();
    if(matches.some(i=>i.type==='docker'))updateChains(list);
  }
  function reset(browsing=true){historyViews.length=0;highlight=null;trail=[];position=-1;report.textContent='';setHash();render(browsing);}
  function browse(type,exactTag=''){scope=type;tag=exactTag;search.value='';reset();}
  function route(){
    if(!ready)return;
    historyViews.length=0;highlight=null;
    report.textContent='';
    const params=new URLSearchParams(location.hash.slice(1)),id=params.get('item');
    trail=[];position=-1;scope='';tag='';search.value=params.get('q')||'';
    const action=params.get('tool');
    if(action==='applications'){tool('relationships',{applications:true,container:params.get('container')||''});return;}
    if(action==='mappings'||action==='compare'){
      let ids=[];
      try{
        const filtered=params.get('filtered')==='1';
        const raw=filtered?sessionStorage.getItem('gp-compare-ids'):params.get('ids');
        if(filtered)sessionStorage.removeItem('gp-compare-ids');
        const requested=JSON.parse(raw||'[]');
        if(Array.isArray(requested))ids=requested.filter(i=>index.get(i)?.type==='docker');
      }catch(_){}
      if(action==='mappings'&&!ids.length){render(false);report.textContent='That container is no longer available.';return;}
      tool('mappings',action==='compare'?{ids,compare:true}:{containerId:ids[0]});return;
    }
    if(action==='disks'&&items.some(i=>i.diskName===params.get('disk'))){showDisk(params.get('disk'));return;}
    const target=id&&index.get(id);
    // Direct links start in the item's own category. In-page selections keep the current search.
    if(target&&!search.value&&Object.hasOwn(types,target.type))scope=target.type;
    render(!!id||params.has('q'));
    if(!id)return;
    if(!target){report.textContent='This item is no longer in the catalogue.';return;}
    open(id);
    const row=list.querySelector('[aria-current="true"][data-gpe-id]');
    const scroller=row?.closest('.gpe-local-rows');
    if(scroller&&scroller.clientHeight){
      const bounds=row.getBoundingClientRect(),view=scroller.getBoundingClientRect();
      if(bounds.bottom>view.bottom||bounds.top<view.top)scroller.scrollTop+=bounds.top-view.top-(view.height-bounds.height)/2;
    }
  }
  async function load(){
    root.replaceChildren(el('p','sub','Loading the local catalogue…'));
    try{
      const data=await window.gpExploreLoad();items=data.items;index=new Map(items.map(i=>[i.id,i]));
      const bar=el('div','search');search=el('input');search.id='gp-explore-search';search.type='search';search.placeholder='Search containers, VMs, shares, networks and more…';search.autocomplete='off';search.setAttribute('aria-label','Search your server');
      overviewButton=button('Overview',()=>{scope='';tag='';search.value='';reset(false);search.focus();},'button','arrow-left');
      browseButton=button('Browse all',()=>{browse('');search.focus();},'button','angle-right');
      clear=button('Clear',()=>{browse('');search.focus();},'button','undo');
      const field=el('div','search-field');field.append(icon('search'),search);
      relationshipsButton=button('Relationships',()=>tool('relationships'),'button','sitemap');
      applicationsButton=button('Application relationships',()=>tool('relationships',{applications:true}),'button','link');
      mappingsButton=button('Path mappings',()=>tool('mappings'),'button','exchange');
      bar.append(overviewButton,field,browseButton,clear);
      if(root.dataset.offerMenu==='1'){
        const add=button('Add to menu bar',async()=>{
          if(add.disabled)return;
          add.disabled=true;report.textContent='Adding Explore to the menu bar…';
          try{
            const response=await fetch('/plugins/gui.plus/include/action.php',{method:'POST',credentials:'same-origin',cache:'no-store',body:new URLSearchParams({action:'exploreMenu',csrf_token:window.csrf_token||''})});
            const result=await response.json();if(!response.ok||result.added!==true)throw Error();
            add.remove();report.textContent='Explore added to the menu bar.';location.reload();
          }catch(_){add.disabled=false;report.textContent='Couldn’t add Explore to the menu bar. Check your settings and try again.';}
        },'button','plus');
        add.classList.add('gpe-add-menu');add.title='Show Explore on this server’s menu bar';bar.append(add);
      }
      filters=el('div','line');filters.setAttribute('role','group');filters.setAttribute('aria-label','Filter results by type');
      filters.classList.add('gpe-type-filters');filters.append(el('span','sub','Filter by type'));
      for(const type of ['',...Object.keys(types)]){
        if(type&&!items.some(i=>i.type===type))continue;
        const b=button(type?types[type][0]:'All',()=>{scope=type;reset();},'chip');b.dataset.type=type;b.append(el('small','','0'));filters.append(b);
      }
      search.oninput=()=>{tag='';reset();};
      search.onkeydown=e=>{if(e.key==='Escape'&&!filters.hidden){e.preventDefault();if(clear.disabled)overviewButton.click();else clear.click();}if(e.key==='Enter'&&list?.isConnected)list.querySelector('[data-gpe-id]:not([hidden])')?.click();};
      report=el('div','sub');report.setAttribute('role','status');root.replaceChildren(bar,filters,report);
      for(const notice of data.notices||[])root.append(el('p','sub',notice));
      content=el('div','content');root.append(content);
      favourites=ids('favourites');remember=read('remember',false)===true;recent=remember?ids('recent'):[];
      watchLayout(bar);ready=true;route();if(window.gpUsage)usageRequest('status');
    }catch(_){ready=false;root.replaceChildren(el('p','','Could not load Explore. Check the server connection and try again.'),button('Retry',load));}
  }
  document.addEventListener('visibilitychange',()=>{
    clearTimeout(poll);
    if(ready&&!document.hidden)usageRequest('status');
  });
  function init(){root=document.getElementById('gp-explore');if(!root)return;window.addEventListener('hashchange',route);load();}
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
