/* Interactive Docker details. Use only the values already rendered by DockerMan. GPL-3.0. */
(function(){
  'use strict';
  const raw=value=>encodeURIComponent(value).replace(/[!'()*]/g,c=>'%'+c.charCodeAt(0).toString(16).toUpperCase());
  function folder(path){
    // Mirror gp_folder_url. No filesystem probes when rendering a row.
    if(!path.startsWith('/mnt/')||new TextEncoder().encode(path).length>2048||/[\x00-\x1f\x7f\\]|%[a-f\d]{2}/i.test(path))return '';
    if(path.slice(1).replace(/\/$/,'').split('/').some(p=>!p||p==='.'||p==='..'))return '';
    return '/Shares/Browse?dir=/'+raw(path.slice(1));
  }
  function address(value,lan){
    const v4=s=>/^\d{1,3}(?:\.\d{1,3}){3}$/.test(s)&&s.split('.').every(n=>+n<256);
    const v6=s=>{if(!s.includes(':')||!/^[\da-f:.]+$/i.test(s))return false;try{return !!new URL('http://['+s+']/').hostname;}catch(_){return false;}};
    if(v4(value)||v6(value))return true;
    const m=lan&&value.match(/^(?:([\d.]+)|\[([\da-f:.]+)\]):(\d{1,5})$/i);
    return m&&+m[3]>0&&+m[3]<=65535&&(v4(m[1])||v6(m[2]||''));
  }
  function control(node,title,href,action){
    const text=node.data,value=text.trim();
    const n=document.createElement(href?'a':'span');
    n.className='gp-detail-link';n.textContent=value;n.title=title;n.setAttribute('aria-label',title);
    if(href)n.href=href;
    else{n.tabIndex=0;n.setAttribute('role','button');}
    if(action)n.dataset.gpDetail=action;
    node.replaceWith(text.slice(0,text.indexOf(value)),n,text.slice(text.indexOf(value)+value.length));
  }
  function decorate(row){
    if(!row.matches('tr.sortable')||!(row.parentElement.id==='docker_list'||row.parentElement.classList.contains('folder-storage')))return;
    const name=row.cells[0]?.querySelector('.appname')?.textContent.trim();
    if(!name||!row.cells[0].matches('.ct-name')||!/^[a-z0-9][a-z0-9_.-]*$/i.test(name))return;
    for(const index of [2,3,5,6]){
      const cell=row.cells[index];if(!cell)continue;
      for(const slot of cell.querySelectorAll('.docker_readmore')){
        if(slot.closest('a,button,[onclick],[role=button],.TS_tooltip'))continue;
        for(const node of [...slot.childNodes]){
          if(node.nodeType!==Node.TEXT_NODE)continue;
          const text=node.data.trim();if(!text)continue;
          if(index===2&&/^[a-z0-9][a-z0-9_.-]*$/i.test(text)){
            const id='networks:'+raw('docker:'+text);
            control(node,'View '+text+' in Explore','/GPExplore#item='+encodeURIComponent(id));
          }else if(index===6){
            const arrow='i.fa-arrows-h,i.fa-long-arrow-left';
            if(node.nextSibling?.matches?.(arrow)&&text.startsWith('/')){
              const href='/GPExplore#'+new URLSearchParams({tool:'mappings',ids:JSON.stringify(['docker:'+raw(name)])});
              control(node,'View path mappings for '+name,href,'mappings');
            }else if(node.previousSibling?.matches?.(arrow)&&node.data===text&&folder(text)){
              control(node,'Browse '+text,folder(text));
            }
          }else if((index===3||index===5)&&address(text,index===5)){
            control(node,(index===3?'Copy container IP ':'Copy LAN address ')+text,null,'copy');
          }
        }
      }
    }
  }
  let feedback,timer;
  async function copy(n){
    const value=n.textContent;let message='Copied';
    try{
      if(navigator.clipboard?.writeText)await navigator.clipboard.writeText(value);
      else{
        const area=document.createElement('textarea');area.value=value;area.readOnly=true;
        area.style.cssText='position:fixed;top:0;left:-9999px';document.body.append(area);
        try{area.select();if(!document.execCommand('copy'))throw Error();}
        finally{area.remove();n.focus({preventScroll:true});}
      }
    }catch(_){message='Couldn’t copy the address.';}
    if(!feedback){feedback=document.createElement('div');feedback.id='gp-detail-feedback';feedback.setAttribute('role','status');document.body.append(feedback);}
    feedback.textContent=message;feedback.hidden=false;clearTimeout(timer);timer=setTimeout(()=>{feedback.hidden=true;},1800);
  }
  function init(){
    const list=document.getElementById('docker_list');if(!list||list.dataset.gpDetails)return;
    list.dataset.gpDetails='1';
    list.addEventListener('click',e=>{
      const n=e.target.closest('[data-gp-detail]');if(!n||e.defaultPrevented||e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey)return;
      if(n.dataset.gpDetail==='copy'){e.preventDefault();copy(n);}
      if(n.dataset.gpDetail==='mappings'&&window.gpOpenDockerMappings){
        const name=n.closest('tr')?.cells[0]?.querySelector('.appname')?.textContent.trim();
        if(name){e.preventDefault();window.gpOpenDockerMappings(name);}
      }
    });
    list.addEventListener('keydown',e=>{
      if(e.target.matches('[data-gp-detail="copy"]')&&(e.key==='Enter'||e.key===' ')){
        e.preventDefault();if(!e.repeat)e.target.click();
      }
    });
    const render=()=>list.querySelectorAll('tr.sortable').forEach(decorate);
    render();document.addEventListener('gp-docker-redraw',render);
    new MutationObserver(changes=>{
      const rows=new Set();
      for(const c of changes)for(const n of c.addedNodes){
        if(n.nodeType!==Node.ELEMENT_NODE||n.matches('.gp-detail-link'))continue;
        if(n.matches('tr.sortable'))rows.add(n);
        else if(n.matches('.docker_readmore,td')&&n.closest('tr.sortable'))rows.add(n.closest('tr.sortable'));
        else n.querySelectorAll('tr.sortable').forEach(row=>rows.add(row));
      }
      for(const row of rows)if(list.contains(row))decorate(row);
    }).observe(list,{childList:true,subtree:true});
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
