/* Server-wide GUI Plus pause. The master switch always takes precedence. */
(function(){
  'use strict';
  let pending=false;
  const edited=new Set();
  for(const event of ['input','change'])document.addEventListener(event,e=>{
    if(e.isTrusted&&e.target.form)edited.add(e.target);
  },true);
  function unsaved(){
    const editor=window.ctsSettings;
    if(editor&&(editor.pending?.()||JSON.stringify(editor.get())!==editor.saved()))return true;
    if(window.guiBannersSettings?.dirty?.())return true;
    return [...edited].some(field=>{
      if(field.disabled||!field.getClientRects().length||!field.name)return false;
      if(['checkbox','radio'].includes(field.type))return field.checked!==field.defaultChecked;
      if(field.tagName==='SELECT'){
        const opts=[...field.options],hasDefault=opts.some(o=>o.defaultSelected);
        return opts.some((o,i)=>o.selected!==(o.defaultSelected||(!field.multiple&&!hasDefault&&i===0)));
      }
      return ['text','password','url','number','email','textarea','file'].includes(field.type)&&field.value!==field.defaultValue;
    });
  }
  window.GPToggle=async function(){
    const link=document.querySelector('.nav-item.GPToggle a');
    if(!link||pending)return;
    if(unsaved())return window.gpAlert({title:'Unsaved changes',message:'Save or discard your changes before switching GUI Plus.'});
    pending=true;link.setAttribute('aria-busy','true');
    const enable=!!link.querySelector('.fa-toggle-off');
    try{
      const response=await fetch('/plugins/gui.plus/include/action.php',{method:'POST',credentials:'same-origin',body:new URLSearchParams({action:'toolbarstate',enabled:enable?'1':'0',csrf_token:window.csrf_token||''})});
      const result=await response.json();
      if(!response.ok&&typeof result.enabled==='boolean'){await window.gpAlert({title:'Check the share schedule',message:result.error});location.reload();return;}
      if(!response.ok||result.enabled!==enable)throw Error(result.error||'Could not change GUI Plus.');
      location.reload();
    }catch(e){await window.gpAlert({title:'Could not switch GUI Plus',message:e.message});}
    finally{pending=false;link.removeAttribute('aria-busy');}
  };
  document.addEventListener('DOMContentLoaded',()=>{
    document.querySelectorAll('.nav-item.GPToggle a').forEach(link=>{
      link.setAttribute('role','switch');link.setAttribute('aria-label','GUI Plus on this server');
      link.setAttribute('aria-checked',String(!!link.querySelector('.fa-toggle-on')));
      link.addEventListener('keydown',e=>{if(e.key===' '){e.preventDefault();link.click();}});
    });
  });
})();
