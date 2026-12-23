/* GUI Plus appearance follows the browser, not Unraid's saved display settings. GPL-3.0. */
(function(){
  'use strict';
  window.GPSettings=()=>location.assign('/Settings/GUIPlus');
  if(window.gpTheme)return;
  const config=window.gpAppearance||{},html=document.documentElement;
  const themes=['white','black','azure','gray'];
  const native=config.native||themes.find(t=>html.classList.contains('Theme--'+t))||'black';
  const sidebar=t=>t==='azure'||t==='gray';
  const media=matchMedia('(prefers-color-scheme: dark)');
  const key='gui.plus.appearance';
  function read(){
    let prefs={};try{prefs=JSON.parse(localStorage.getItem(key))||{};}catch(_){}
    return {mode:['auto','dark','light'].includes(prefs.mode)?prefs.mode:'native',
      light:['white','azure'].includes(prefs.light)?prefs.light:sidebar(native)?'azure':'white',
      dark:['black','gray'].includes(prefs.dark)?prefs.dark:sidebar(native)?'gray':'black'};
  }
  function selected(p){return p.mode==='native'?native:p[p.mode==='auto'?(media.matches?'dark':'light'):p.mode];}
  function cookie(theme){
    document.cookie='gp_view_theme='+theme+'; Path=/; Max-Age='+(theme?31536000:0)+'; SameSite=Strict'+(location.protocol==='https:'?'; Secure':'');
  }
  let effective=native;
  function apply(){
    if(!config.enabled)return;
    const p=read(),target=selected(p),rendered=config.rendered||native;
    cookie(p.mode==='native'?'':target);
    // A different navigation structure needs a new page. Never reload a form
    // automatically in response to the computer changing its appearance.
    const pending=sidebar(target)!==sidebar(rendered);
    effective=pending?rendered:target;
    const sheet=document.querySelector('link[href*="/webGui/styles/themes/"]');
    if(sheet){const url=new URL(sheet.href);url.pathname='/webGui/styles/themes/'+effective+'.css';if(sheet.href!==url.href)sheet.href=url.href;}
    for(const t of themes)html.classList.toggle('Theme--'+t,t===effective);
    html.classList.toggle('Theme--sidebar',sidebar(effective));html.classList.toggle('Theme--nav-top',!sidebar(effective));
    html.classList.toggle('dark',effective==='gray'||effective==='black');
    const anchor=document.querySelector('#menu .GPTheme a');
    if(anchor){
      const dark=['gray','black'].includes(effective);
      const text=pending?'Reload for the selected theme':(dark?'Switch to light':'Switch to dark')+(p.mode==='auto'?' · Following computer':'');
      anchor.title=text;anchor.setAttribute('aria-label',text);
      const b=anchor.querySelector('b');if(b)b.className='fa system '+(dark?'fa-sun-o':'fa-moon-o');
    }
    const note=document.querySelector('#gp-theme-note');
    if(note)note.textContent=pending?'Reload the page to apply the new menu position.':sidebar(p.light)!==sidebar(p.dark)?'The menu changes position between these themes. A reload is needed when it moves.':'Saved in this browser. Unraid’s Display Settings stay unchanged.';
  }
  function save(p){
    try{localStorage.setItem(key,JSON.stringify(p));}catch(_){return false;}
    apply();return true;
  }
  function canReload(){return !window.ctsSettings?.pending?.()&&!window.guiBannersSettings?.dirty?.();}
  window.GPTheme=function(){
    const p=read();
    if(sidebar(selected(p))!==sidebar(config.rendered)){if(canReload())location.reload();return;}
    p.mode=['gray','black'].includes(effective)?'light':'dark';
    if(!save(p))return;
    if(sidebar(selected(p))!==sidebar(config.rendered)&&canReload())location.reload();
    else sync();
  };
  function sync(){const p=read();document.querySelectorAll('[data-gp-appearance]').forEach(e=>e.value=p[e.dataset.gpAppearance]);}
  function init(){
    sync();apply();
    document.querySelectorAll('[data-gp-appearance]').forEach(e=>e.onchange=()=>{
      const p=read();p[e.dataset.gpAppearance]=e.value;
      if(!save(p)){sync();document.querySelector('#gp-theme-note').textContent='Browser storage is unavailable.';}
    });
  }
  window.gpTheme={read,apply};apply();
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
  media.addEventListener('change',()=>{if(read().mode==='auto')apply();});
  window.addEventListener('storage',e=>{if(e.key===key){sync();apply();}});
})();
