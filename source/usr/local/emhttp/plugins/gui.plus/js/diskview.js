/* GUI Plus array disk breakdown and cached share distribution. GPL-3.0. */
(function () {
  'use strict';
  const known = n => Number.isFinite(n) && n >= 0;
  const title = name => /^disk\d+$/.test(name) ? 'Disk ' + name.slice(4) : name.charAt(0).toUpperCase() + name.slice(1);
  const date = t => new Date(t * 1000).toLocaleString();
  const element = (tag, cls, text) => {
    const n = document.createElement(tag);
    if (cls) n.className = 'gpe-' + cls;
    if (text != null) n.textContent = text;
    return n;
  };
  function button(text, action, cls = 'button') {
    const b = element('button', cls, text);
    b.type = 'button'; b.addEventListener('click', action);
    return b;
  }
  function folder(loc, share) {
    if (!loc?.url || !/^\/(?:Shares\/)?Browse\?dir=/.test(loc.url)) return null;
    let url;
    try { url = new URL(loc.url, location.href); } catch (_) { return null; }
    if (url.origin !== location.origin || !/^https?:$/.test(url.protocol)) return null;
    const path = url.searchParams.get('dir');
    if (path !== '/mnt/' + loc.name + '/' + share.name || /(?:^|\/)\.\.?(?:\/|$)|[\\\x00-\x1f]|%[\da-f]{2}/i.test(path)) return null;
    const a = element('a', 'disk-link');
    a.href = url.href; a.target = '_blank'; a.rel = 'noopener noreferrer'; a.classList.add('localURL');
    a.title = 'Open ' + path + ' in File Manager'; a.setAttribute('aria-label', a.title);
    const icon = element('i'); icon.className = 'fa fa-folder-open-o'; icon.setAttribute('aria-hidden','true'); a.append(icon);
    return a;
  }
  function measurement(share, name, metric) {
    const usage = share.usage;
    const loc = usage?.locations?.find(r => r.name === name);
    if (known(loc?.[metric])) return {value:loc[metric], time:loc[metric+'At'], stale:loc[metric+'Stale']??loc.stale, loc, share};
    const time=usage?.absentAt?.[name]?.[metric+'At'];
    if (!loc && (time||usage?.absent?.includes(name))) return {value:0, absent:true, share, time};
    return {value:null, share, loc};
  }
  let view = 'chart';
  function mount(host, ctx) {
    host.classList.add('gpe-disk-host'); host.replaceChildren();
    const {items, open, bytes, colour} = ctx;
    const disks = (items.find(i => i.type === 'storage' && i.name === 'Array')?.disks || [])
      .filter(d => /^disk\d+$/.test(d.name)).sort((a,b) => +a.name.slice(4)- +b.name.slice(4));
    const pools = items.filter(i => i.type === 'storage' && i.name !== 'Array');
    const shares = items.filter(i => i.type === 'shares').sort((a,b) => a.name.localeCompare(b.name));
    const metric = ctx.metric === 'size' ? 'size' : 'space';
    const disk = disks.find(d => d.name === ctx.diskName) || disks[0];
    const controls = element('div','disk-controls');host.append(controls);
    function repaint(changes) { if (host.isConnected) mount(host, {...ctx,...changes}); }
    function buttons(label, options, active, fn) {
      const group = element('div','disk-toggle'); group.setAttribute('role','group');group.setAttribute('aria-label',label);
      for (const [key,text] of options) {
        const b=button(text,()=>{if (key!==active) fn(key);});b.setAttribute('aria-pressed',String(key===active));group.append(b);
      }
      controls.append(group);
    }
    buttons('Measurement',[['space','Space used'],['size','File size']],metric,key=>{ctx.setMetric(key);repaint({metric:key});});
    buttons('Disk view',[['chart','Chart'],['table','Table']],view,key=>{view=key;repaint({});});
    if (view === 'table') {
      distribution(host, shares, [...disks,...pools], metric, bytes, open);
      return;
    }
    if (!disk) {host.append(element('p','empty-usage','No array data disks are available. Use Pools to explore pool storage.'));return;}
    const line=element('div','disk-info'),select=element('select');select.setAttribute('aria-label','Array data disk');
    disks.forEach(d=>select.add(new Option(title(d.name),d.name)));select.value=disk.name;
    select.onchange=()=>{ctx.selectDisk(select.value);repaint({diskName:select.value});};line.append(select);
    for (const value of [disk.media,disk.filesystem,disk.encryption==='Yes'?'Encrypted':'']) if(value){
      const b=element('span','badge',value);b.dataset.kind=value;line.append(b);
    }
    const pct=known(disk.pct)?disk.pct:known(disk.used)&&disk.capacity>0?100*disk.used/disk.capacity:null;
    const info=[];
    if (known(pct))info.push(Math.round(pct)+'% full');
    if (known(disk.free))info.push(bytes(disk.free)+' free');
    if (known(disk.capacity))info.push(bytes(disk.capacity)+' capacity');
    line.append(element('span','sub',info.join(' · ')||'Disk capacity unavailable'));host.append(line);
    const measurements=shares.map(s=>measurement(s,disk.name,metric));
    const missing=measurements.filter(r=>!known(r.value)),present=measurements.filter(r=>r.loc&&known(r.value));
    const rows=present.filter(r=>r.value>0).sort((a,b)=>b.value-a.value);
    const total=rows.reduce((sum,r)=>sum+r.value,0), times=measurements.map(r=>r.time).filter(t=>t>0);
    const stale=present.some(r=>r.stale);
    if(stale)host.append(element('p','sub','Some figures are incomplete or from an earlier calculation.'));
    if (!total) {
      const empty=missing.length?'Calculate share sizes on the Shares page to check how much space these shares use.':'No space recorded for these shares on this disk.';
      host.append(element('p','empty-usage',empty));
    } else {
      const graph=element('div','graph'),ring=element('div','ring'),legend=element('div','legend');
      const centre=element('div','caption'),number=element('strong','',bytes(total));
      const baseLabel=missing.length||stale?'Partial total':metric==='size'?'File size':'Space used';
      const label=element('small','',baseLabel);centre.append(number,label);
      const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');svg.setAttribute('viewBox','0 0 120 120');svg.setAttribute('aria-hidden','true');
      ring.append(svg,centre);graph.append(ring,legend);host.append(graph);
      const extra=element('div','disk-extra');extra.hidden=true;host.append(extra);
      let offset=0;
      function entry(row, expanded=false) {
        const other=!row.share, name=other?'Other shares ('+(rows.length-6)+')':row.share.name;
        const tone=other?'#8994a3':colour(name), fraction=row.value/total*100;
        const wrap=element('div','disk-row'),key=button('',activate,'key');
        function activate(){
          if(!other){open(row.share.id,disk.name);return;}
          extra.hidden=!extra.hidden;key.setAttribute('aria-expanded',String(!extra.hidden));
        }
        if(other)key.setAttribute('aria-expanded','false');
        key.style.setProperty('--gpe-tone',tone);key.classList.add('gpe-size-key');
        key.append(element('span','dot'),element('strong','',name+(row.stale?(metric==='size'&&row.loc?.hidden?' (incomplete)':' (earlier)'):'')),element('span','',bytes(row.value)),element('small','',fraction<.1?'<0.1%':Number(fraction.toFixed(1))+'%'));
        if(row.time)key.title='Calculated '+date(row.time);
        wrap.append(key);const a=folder(row.loc,row.share);if(a)wrap.append(a);
        (expanded?extra:legend).append(wrap);
        if(expanded)return;
        const arc=document.createElementNS(svg.namespaceURI,'circle');
        const attrs={cx:60,cy:60,r:49,fill:'none',stroke:tone,'stroke-width':15,pathLength:100,'stroke-dasharray':fraction+' '+(100-fraction),'stroke-dashoffset':-offset,transform:'rotate(-90 60 60)'};
        for(const [k,v] of Object.entries(attrs))arc.setAttribute(k,v);
        offset+=fraction;svg.append(arc);arc.addEventListener('click',activate);
        function highlight(on){key.classList.toggle('gpe-hover',on);arc.setAttribute('stroke-width',on?18:15);number.textContent=bytes(on?row.value:total);label.textContent=on?name:baseLabel;}
        for(const n of [key,arc]){
          n.addEventListener('mouseenter',()=>highlight(true));n.addEventListener('mouseleave',()=>highlight(false));
          n.addEventListener('focus',()=>highlight(true));n.addEventListener('blur',()=>highlight(false));
        }
      }
      rows.slice(0,6).forEach(r=>entry(r));
      if(rows.length>6){entry({stale:rows.slice(6).some(r=>r.stale),value:rows.slice(6).reduce((sum,r)=>sum+r.value,0)});rows.slice(6).forEach(r=>entry(r,true));}
      host.append(element('p','sub','Percentages compare measured shares on this disk, not its capacity.'));
    }
    if(times.length){const first=Math.min(...times),last=Math.max(...times);host.append(element('p','sub',first===last?'Calculated: '+date(last):'Measurements: '+date(first)+' – '+date(last)));}
    if(missing.length){
      const list=element('details','group');list.append(element('summary','',missing.length+' shares not calculated on this disk'));
      missing.forEach(r=>list.append(button(r.share.name,()=>open(r.share.id,disk.name),'item')));host.append(list);
    }
  }
  function distribution(host,shares,locations,metric,bytes,open){
    if(!locations.length||!shares.length){host.append(element('p','sub','No share distribution available.'));return;}
    host.append(element('p','sub','Cached figures across array disks and whole pools. Select a size to explore that share, or the folder to open File Manager. A dash means no directory was found. ? means not measured.'));
    const wrap=element('div','disk-scroll'),table=element('table'),head=table.createTHead().insertRow();
    wrap.tabIndex=0;wrap.setAttribute('role','region');wrap.setAttribute('aria-label','Share distribution by disk and pool');
    for(const text of ['Share',...locations.map(l=>title(l.name)),'Total']){const th=element('th','',text);th.scope='col';head.append(th);}
    const body=table.createTBody(),columns=locations.map(()=>({sum:0,partial:false,known:false}));
    function aggregate(cell,values){
      cell.textContent=values.known?bytes(values.sum)+(values.partial?' *':''):'?';
      if(values.partial)cell.title=values.known?'Partial total of measured locations':'Not measured';
    }
    for(const share of shares){
      const row=body.insertRow(),name=element('th');name.scope='row';name.append(button(share.name,()=>open(share.id),'crumb'));row.append(name);
      const total={sum:0,partial:false,known:false};
      locations.forEach((l,i)=>{
        const r=measurement(share,l.name,metric),cell=row.insertCell();
        if(!known(r.value)){total.partial=columns[i].partial=true;cell.textContent='?';cell.title='Not measured';return;}
        if(r.stale)total.partial=columns[i].partial=true;
        total.sum+=r.value;columns[i].sum+=r.value;
        if(r.absent){cell.textContent='—';cell.title='No directory when measured';return;}
        total.known=columns[i].known=true;
        const b=button(bytes(r.value)+(r.stale?' *':''),()=>open(share.id,l.name),'crumb');b.title=share.name+' · '+title(l.name)+(r.time?' · '+date(r.time):'');cell.append(b);
        const a=folder(r.loc,share);if(a)cell.append(a);
      });
      if(!total.partial)total.known=true;aggregate(row.insertCell(),total);
    }
    const foot=table.createTFoot().insertRow();foot.append(element('th','','Total'));
    const grand={sum:0,partial:false,known:false};
    columns.forEach(c=>{if(!c.partial)c.known=true;grand.sum+=c.sum;grand.partial||=c.partial;grand.known||=c.known;aggregate(foot.insertCell(),c);});
    aggregate(foot.insertCell(),grand);wrap.append(table);host.append(wrap);
    if(grand.partial)host.append(element('p','sub','* Partial total. Earlier measurements are marked with an asterisk. Unknown locations are excluded, not counted as zero.'));
  }
  window.gpDiskView={mount,chart(){view='chart';}};
})();
