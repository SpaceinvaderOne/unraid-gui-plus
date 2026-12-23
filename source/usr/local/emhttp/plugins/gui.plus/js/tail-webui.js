/* Server-verified, browser-local Docker destinations. No global window.open interception. */
(function(){
  'use strict';
  if(window.gpWebUI)return;
  const host=location.hostname.toLowerCase().replace(/\.$/,'');
  if(!/^100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.\d+\.\d+$/.test(host)&&!host.endsWith('.ts.net'))return;
  let rules=null,seq=0;
  const original=new WeakMap();
  function destination(name,url,id){
    if(!rules||typeof url!=='string')return url;
    const entry=rules.entries.get(name);
    if(!entry||(id!==undefined&&entry.id!==id))return url;
    const match=/^(https?):\/\/(\d+\.\d+\.\d+\.\d+):(\d{1,5})(?=[/?#]|$)/i.exec(url);
    if(!match||match[2]!==rules.lan||match[1].toLowerCase()!==entry.scheme||!entry.ports.includes(Number(match[3])))return url;
    return url.replace(match[2],rules.host);
  }
  function install(){
    const native=window.addDockerContainerContext;
    if(typeof native!=='function'||native.gpTail)return;
    function context(...args){
      if(args[3]&&!args[4]&&(!args[8]||args[8]==='#')&&typeof args[10]==='string')args[7]=destination(args[0],args[7],args[10]);
      return native.apply(this,args);
    }
    context.gpTail=true;window.addDockerContainerContext=context;
  }
  function updateLink(a){
    const url=original.get(a)||a.getAttribute('href');
    original.set(a,url);a.setAttribute('href',destination(a.dataset.gpWebui,url));
  }
  async function refresh(){
    const ticket=++seq;
    try{
      const res=await fetch('/plugins/gui.plus/include/action.php?action=tailWebUI',{cache:'no-store'});
      const data=res.ok?await res.json():null;
      if(ticket!==seq)return;
      rules=data?.entries&&data?.host&&data?.lan?{...data,entries:new Map(data.entries.map(e=>[e.name,e]))}:null;
    }catch(_){if(ticket===seq)rules=null;}
    if(ticket===seq){install();document.querySelectorAll('a[data-gp-webui]').forEach(updateLink);}
  }
  window.gpWebUI={destination,updateLink};
  document.addEventListener('DOMContentLoaded',install);
  document.addEventListener('click',install,true);
  document.addEventListener('gp-docker-redraw',e=>{if(!e.detail?.initial)refresh();});
  window.addEventListener('pageshow',e=>{if(e.persisted)refresh();});
  refresh();
})();
