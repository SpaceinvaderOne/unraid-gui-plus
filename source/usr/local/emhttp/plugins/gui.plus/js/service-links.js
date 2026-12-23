/* GUI Plus: native service navigation only, never service actions. GPL-3.0. */
(function(){
  'use strict';
  function link(path,title,icon){
    const a=document.createElement('a'),i=document.createElement('i');
    a.className='localURL gp-service-link';a.href=path;a.title=title;a.setAttribute('aria-label',title);
    i.className='fa fa-'+icon;i.setAttribute('aria-hidden','true');a.append(i);return a;
  }
  function mount(){
    const page=location.pathname.replace(/\/$/,'');
    if(page==='/Docker'){
      const heading=document.querySelector('#docker_containers')?.closest('.content')?.querySelector(':scope > .title > .left');
      if(!heading||!heading.querySelector('.fa-cubes')||heading.querySelector('a,button'))return;
      const a=link('/Settings/DockerSettings','Docker Settings','cog');
      const icon=heading.querySelector('.fa-cubes');
      a.classList.add('gp-docker-settings');
      a.prepend(...Array.from(heading.childNodes).filter(n=>n===icon||n.nodeType===Node.TEXT_NODE));
      heading.prepend(a);
    }else if(page==='/VMs'){
      const table=document.querySelector('#kvm_list,#kvm_table');if(!table)return;
      const panel=table.closest('[role=tabpanel]');
      const tabs=document.querySelector('#displaybox > nav.tabs');
      const title=table.closest('.content')?.querySelector(':scope > .title');
      const host=tabs||title;
      if(!host||host.querySelector('.gp-vm-settings'))return;
      const group=document.createElement('span');group.className='gp-vm-settings';
      const settings=link('/Settings/VMSettings','VM Manager Settings','cog');settings.append('VM Manager Settings');
      const devices=link('/Tools/SysDevs','System Devices','server');devices.append('System Devices');
      group.append(settings,devices);
      if(tabs){
        // Keep links outside the tablist so the native tab buttons retain their keyboard handling.
        const line=document.createElement('div');line.className='gp-vm-heading';
        tabs.before(line);line.append(tabs,group);
        if(panel){
          const tab=Array.from(tabs.querySelectorAll('[role=tab]')).find(t=>t.getAttribute('aria-controls')===panel.id);
          if(tab){const sync=()=>{group.hidden=tab.getAttribute('aria-selected')==='false';};sync();new MutationObserver(sync).observe(tab,{attributes:true,attributeFilter:['aria-selected']});}
        }
      }else title.append(group);
    }
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',mount);else mount();
})();
