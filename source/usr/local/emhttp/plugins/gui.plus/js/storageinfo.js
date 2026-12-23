/* Annotate native choices without changing textContent, order, values or selection. GPL-3.0. */
(function(){
  'use strict';
  const data=window.gpStorageInfo,info=data.locations,opts=data.options;
  const get=name=>Object.hasOwn(info,name)?info[name]:null;
  function node(tag,text,cls){const e=document.createElement(tag);e.textContent=text;e.className=cls;return e;}
  function bytes(n){let i=0;while(n>=1000&&i<5){n/=1000;i++;}return n.toLocaleString(undefined,{maximumFractionDigits:2})+' '+['B','KB','MB','GB','TB','PB'][i];}
  function badge(cell,name,caption){
    const s=get(name);if(!s||!s.label||cell.querySelector('.gp-medium[data-location="'+CSS.escape(name)+'"]'))return;
    const b=node('span',(caption?name+' · ':'')+s.label,'gp-medium');b.dataset.location=name;b.dataset.media=opts.media?s.media:'';
    b.title=name+' · '+(s.pct==null?'Full capacity unavailable':bytes(s.free)+' free of '+bytes(s.total));cell.append(b);
  }
  function enhance(select){
    const secondary=select.id==='secondary';
    const key=o=>secondary?(o.value==='0'?null:o.value==='1'?'Array':o.value):o.value||'Array';
    let bar=select.nextElementSibling?.classList.contains('gp-space-line')?select.nextElementSibling:null;
    if(!bar&&opts.free){bar=node('div','','gp-space-line');select.after(bar);}
    function update(){
      for(const o of select.options){const s=get(key(o));if(s?.label&&!o.id.startsWith('cachePoolOption')){const free=opts.free&&s.pct!=null?' · '+bytes(s.free)+' free':'';const text=o.text+' ('+s.label+free+')';if(o.label!==text)o.label=text;}}
      if(!bar)return;
      const o=select.selectedOptions[0],s=o&&!o.disabled?get(key(o)):null;
      bar.replaceChildren();bar.hidden=!s;if(!s)return;
      if(s.pct==null){bar.textContent='Full storage figures unavailable';return;}
      const meter=node('span','','gp-capacity'),fill=node('span','','');fill.style.width=Math.min(s.pct,100)+'%';meter.append(fill);
      bar.append(meter,node('span',bytes(s.free)+' free of '+bytes(s.total),'gp-free'));
      bar.title='Filesystem totals. Share exclusions, quotas and minimum free space may limit writes.';
    }
    update();document.addEventListener('change',()=>queueMicrotask(update));
    select.form?.addEventListener('reset',()=>setTimeout(update,0));
    new MutationObserver(update).observe(select,{childList:true,subtree:true,attributes:true,attributeFilter:['selected','disabled']});
  }
  function start(){
    if(opts.selectors)document.querySelectorAll('select#primary[name=shareCachePool],#secondaryStorage select#secondary').forEach(enhance);
    function decorate(){
      if(opts.shares){
        document.querySelectorAll('#shareslist a[href*="/Share?name="]').forEach(a=>{
          const name=new URL(a.href).searchParams.get('name'),cell=a.closest('tr')?.cells[4];
          if(!cell||!Object.hasOwn(data.shares,name))return;
          const scopes=data.shares[name];scopes.forEach(s=>badge(cell,s,scopes.length>1));
        });
        const filter=document.getElementById('cts-storage');
        if(filter)for(const o of filter.options){const s=get(o.value);if(s?.label)o.label=o.text+' ('+s.label+')';}
      }
    }
    decorate();let queued=false;
    if(opts.shares)new MutationObserver(changes=>{
      if(queued||!changes.some(c=>[...c.addedNodes].some(n=>n.nodeType===1&&n.matches('tr,tbody,td,option,select,table'))))return;
      queued=true;requestAnimationFrame(()=>{queued=false;decorate();});
    }).observe(document.getElementById('displaybox')||document.body,{childList:true,subtree:true});
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start);else start();
})();
