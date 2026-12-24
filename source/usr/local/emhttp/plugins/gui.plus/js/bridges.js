/* GUI Plus network review. Only a confirmed selection can change Docker. GPL-3.0. */
(function(){
  'use strict';
  const prefs=window.gpNetworkTools||{},endpoint='/plugins/gui.plus/include/action.php';
  const el=(tag,text,cls)=>{const n=document.createElement(tag);if(text)n.textContent=text;if(cls)n.className=cls;return n;};
  function button(text,fn,cls){const n=el('button',text,cls);n.type='button';n.onclick=fn;return n;}
  async function request(action,fields){
    const options={cache:'no-store',credentials:'same-origin'};
    if(fields){options.method='POST';options.body=new URLSearchParams({action,...fields,csrf_token:window.csrf_token||''});}
    const res=await fetch(endpoint+(fields?'':'?action='+action),options);
    const data=await res.json();if(!res.ok||data.error)throw Error(data.error||'Docker didn’t confirm the operation.');return data;
  }
  function dialog(title){
    const d=el('dialog',null,'gp-network-dialog'),head=el('div',null,'gp-net-line');
    // A stale dark class on the page needn't match the active Unraid theme.
    const theme=document.querySelector('link[href*="/webGui/styles/themes/"]')?.href.match(/\/(white|azure|gray|black)\.css(?:[?#]|$)/)?.[1];
    if(theme)d.dataset.theme=theme;
    d.setAttribute('aria-label',title);head.append(el('strong',title),button('Close',()=>d.close()));d.append(head);
    d.onclose=()=>d.remove();d.oncancel=e=>{if(d.hasAttribute('aria-busy'))e.preventDefault();};document.body.append(d);d.showModal();return d;
  }
  function busy(d,on){d.toggleAttribute('aria-busy',on);d.querySelectorAll('input,button').forEach(n=>n.disabled=on);}
  function editor(primary,extra){
    const action=new Option('＋ Create bridge network…',':gui-plus:create:');
    let previous=primary.selectedOptions[0], pending=false;
    primary.add(action);
    function remember(){if(!action.selected)previous=primary.selectedOptions[0];}
    function create(){
      const d=dialog('Create custom bridge network'),name=el('input'),msg=el('p');
      name.type='text';name.placeholder='e.g. proxynet';name.maxLength=63;name.setAttribute('aria-label','Network name');msg.setAttribute('role','status');
      const choice=el('label'),additionalBox=el('input');additionalBox.type='checkbox';
      choice.append(additionalBox,document.createTextNode(' Add as an additional network instead'));
      choice.hidden=!extra||extra.disabled||['host','none','container'].includes(primary.value);
      const apply=button('Create network',async()=>{
        const additional=!choice.hidden&&additionalBox.checked;
        if(!name.value.trim()){msg.textContent='Enter a network name.';return;}
        busy(d,true);msg.textContent='Creating network…';let result;
        try{result=await request('bridgecreate',{name:name.value.trim(),confirm:'bridge'});}
        catch(e){msg.textContent=e.message;busy(d,false);return;}
        try{
          const n=result.name;
          if(window.drivers)window.drivers[n]='bridge';if(window.subnet)window.subnet[n]=result.subnet||'';
          primary.add(new Option('Custom : '+n,n),action);
          if(extra){
            const widget=window.jQuery?.fn.dropdownchecklist;
            if(widget)jQuery(extra).dropdownchecklist('destroy');
            extra.add(new Option(n,n,false,additional));
            if(widget)jQuery(extra).dropdownchecklist({emptyText:'None',maxDropHeight:200,width:300,explicitClose:'...close'});
          }
          if(!additional)primary.value=n;
          (additional?extra:primary).dispatchEvent(new Event('change',{bubbles:true}));
          d.close();
          const status=el('span',n+' created. Apply the template to save this selection.','gp-net-success');status.setAttribute('role','status');
          (additional?extra:primary).parentElement.append(status);
        }catch(_){busy(d,false);apply.disabled=true;msg.textContent='The bridge was created, but the editor couldn’t refresh. Review your unsaved changes before reloading.';}
      },'gp-net-primary');
      name.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();apply.click();}};
      d.append(el('p','Docker assigns the subnet automatically. Containers on this bridge can use each other’s names.'),name,
        el('p','The network is created immediately, even if you cancel the template. It becomes the primary selection by default. Check any fixed IP before applying.'),choice,msg,apply);name.focus();
    }
    // Intercept the action before Unraid’s inline change handler can treat it
    // as a network. The real option is restored even on cancellation or error.
    function intercept(e){
      if(!action.selected&&!pending){remember();return;}
      e.stopImmediatePropagation();e.preventDefault();
      if(action.selected)primary.selectedIndex=previous?.index??0;
      if(pending)return;
      pending=true;
      setTimeout(()=>{pending=false;create();},0);
    }
    for(const type of ['focus','pointerdown','keydown'])primary.addEventListener(type,remember);
    for(const type of ['input','change'])primary.addEventListener(type,intercept,true);
    primary.form?.addEventListener('reset',()=>setTimeout(remember,0));
  }
  let latest=null,loading=null,dismissed='';
  function vpnAdvice(group){
    const name=group.name;
    switch(group.vpnStatus){
      case 'inactive':return name+' is inactive. Open VPN Manager, activate '+name+' and return here to select Check again.';
      case 'missing':return 'The WireGuard configuration for '+name+' is missing. Restore the tunnel in VPN Manager, then select Check again.';
      case 'routing':return 'Check the Docker network and routing for '+name+' in VPN Manager, then select Check again.';
      case 'ready':return group.exists?'Check your VPN connection before starting these containers.':'The tunnel is active. After restoring the network, check your VPN connection before starting these containers.';
      default:return 'GUI Plus couldn’t check '+name+'. Review the tunnel in VPN Manager, then select Check again.';
    }
  }
  function networkSummary(groups,found){
    const absent=groups.filter(g=>!g.exists&&!g.conflict).map(g=>g.name);
    const conflicts=groups.filter(g=>g.conflict&&!g.unverified).map(g=>g.name);
    const unverified=groups.filter(g=>g.unverified).map(g=>g.name);
    const detached=groups.filter(g=>g.exists&&!g.conflict);
    const count=found.size===1?'1 container':found.size+' containers';
    const missing=absent.length===1?'1 Docker network is missing':absent.length+' Docker networks are missing';
    const text=absent.length?missing+' ('+absent.join(', ')+'). ':'';
    if(conflicts.length)return text+'Network conflict ('+conflicts.join(', ')+'). '+count+(found.size===1?' is':' are')+' affected.';
    if(unverified.length)return text+'Couldn’t check '+unverified.join(', ')+'. '+count+(found.size===1?' is':' are')+' affected.';
    return text+count+(detached.length?(found.size===1?' needs':' need')+' to reconnect.':(found.size===1?' is':' are')+' affected.');
  }
  function rows(){return [...document.querySelectorAll('#docker_list tr.sortable')].filter(r=>r.parentElement.id==='docker_list'||r.parentElement.classList.contains('folder-storage'));}
  function rowName(row){return row.querySelector('td.ct-name .appname')?.textContent.trim();}
  function decorate(){
    if(!latest)return;
    const found=new Map();
    for(const group of latest.groups)for(const ref of group.references){
      if(!ref.warn)continue;
      if(!found.has(ref.name))found.set(ref.name,[]);found.get(ref.name).push(group);
    }
    for(const row of rows()){
      const groups=found.get(rowName(row)),cell=row.cells[2];if(!cell)continue;
      const prev=cell.querySelector('.gp-net-alert');if(!groups){prev?.remove();continue;}
      const first=groups.find(g=>g.conflict)||groups[0];
      const label=(first.unverified?'Check network: ':first.conflict?'Network conflict: ':first.exists?'Reconnect to ':'Missing: ')+first.name+(groups.length>1?' +'+(groups.length-1):'');
      if(prev?.textContent===label){prev.onclick=()=>review(latest,groups);continue;}prev?.remove();
      const b=button(label,()=>review(latest,groups),'gp-net-alert');b.title='Review network '+first.name;b.prepend(el('i',null,'fa fa-exclamation-triangle'));cell.append(b);
    }
    document.getElementById('gp-net-summary')?.remove();
    if(latest.review){
      const notice=el('p',latest.review);notice.id='gp-net-summary';notice.setAttribute('role','alert');notice.style.overflowWrap='anywhere';
      const table=document.getElementById('docker_containers');(table?.closest('.TableContainer')||table||document.getElementById('docker_list'))?.before(notice);
    }else if(prefs.detect&&found.size){
      const groups=latest.groups.filter(g=>g.references.some(r=>r.warn));
      const key=JSON.stringify(groups.map(g=>[g.name,g.exists,g.conflict,g.vpnStatus,g.references.filter(r=>r.warn).map(r=>[r.name,r.running])]));
      if(dismissed===key)return;
      const line=el('div',null,'gp-net-line');line.id='gp-net-summary';line.append(el('span',networkSummary(groups,found)),button('Review networks',()=>review(latest,groups)),button('Dismiss',()=>{dismissed=key;line.remove();}));
      const table=document.getElementById('docker_containers');const target=document.querySelector('.cts-docker-view')||table?.closest('.TableContainer')||table;target?.before(line);
    }else dismissed='';
  }
  async function scan(){
    if(!loading)loading=request('bridgescan').then(s=>{latest=s;decorate();return s;}).finally(()=>loading=null);
    return loading;
  }
  async function postRecoveryScan(){
    // A redraw already in flight could predate the last repair.
    if(loading)await loading.catch(()=>{});
    return scan();
  }
  function review(data,groups=data.groups){
    const d=dialog('Docker network recovery'),msg=el('p'),jobs=[],networks=[],footer=el('div',null,'gp-net-footer');
    let loading=true,working=false,rechecking=false;
    msg.setAttribute('role','status');msg.tabIndex=-1;d.append(msg);
    const recheck=button('Check again',async()=>{
      rechecking=true;busy(d,true);
      try{const fresh=await scan();d.close();review(fresh);}catch(e){
        // A failed check invalidates the entire review. Only Close and Check
        // again remain available until we have a fresh set of checks.
        d.removeAttribute('aria-busy');d.querySelector('button').disabled=recheck.disabled=false;msg.textContent=e.message;
      }
    });
    async function stopApp(ref,group){
      if(working||loading||rechecking)return;
      const confirm=dialog('Stop '+ref.name+'?');
      const cancel=button('Cancel',()=>confirm.close());
      const ok=button('Stop container',async()=>{
        if(working||!d.open||!confirm.open)return;
        working=true;confirm.close();busy(d,true);msg.textContent='Stopping '+ref.name+'…';
        try{
          const result=await request('bridgestop',{container:ref.name,network:group.name,id:ref.stopId,confirm:'stop-disconnected'});
          if(result.stopped!==ref.name)throw Error('Couldn’t confirm the container stopped.');
          const fresh=await postRecoveryScan();d.close();review(fresh);
        }catch(e){
          working=false;d.removeAttribute('aria-busy');d.querySelector('button').disabled=recheck.disabled=false;
          msg.textContent=e.message+' Select Check again before continuing.';
        }
      },'gp-net-primary');
      const buttons=el('div',null,'gp-net-footer');buttons.append(cancel,ok);
      confirm.append(el('p','You may lose unsaved work. '+(group.conflict?'Stopping '+ref.name+(group.unverified?' won’t fix the network check.':' won’t resolve the network conflict.'):'You can then reconnect '+ref.name+' to '+group.name+'.')),buttons);cancel.focus();
    }
    function startTunnel(group){
      if(working||loading||rechecking)return;
      const confirm=dialog('Start '+group.name+'?'),cancel=button('Cancel',()=>confirm.close());
      const ok=button('Start tunnel',async()=>{
        if(working||!d.open||!confirm.open)return;
        working=true;confirm.close();busy(d,true);msg.textContent='Starting '+group.name+'…';
        try{
          const result=await request('wgstart',{name:group.name,revision:group.startRevision,confirm:'start-docker-vpn'});
          if(result.started!==group.name)throw Error('Check the tunnel in VPN Manager.');
          msg.textContent='Checking the tunnel and Docker network…';
          const fresh=await postRecoveryScan();d.close();review(fresh);
        }catch(e){
          d.removeAttribute('aria-busy');d.querySelector('button').disabled=recheck.disabled=false;
          msg.textContent=e.message;msg.focus();
        }
      },'gp-net-primary');
      const buttons=el('div',null,'gp-net-footer');buttons.append(cancel,ok);
      confirm.append(el('p','Start '+group.name+' using the settings saved in VPN Manager? This won’t change autostart, restore networks or start any containers.'),buttons);cancel.focus();
    }
    const submit=button('Reconnect',run,'gp-net-primary');
    const downloads=el('p',null,'gp-net-download');
    const warning=el('p','GUI Plus will recreate the selected containers and leave them stopped. You’ll lose changes in their writable layers. Mapped storage and volumes are kept.','gp-net-warning');
    const eligible=g=>!data.review&&!g.conflict&&!g.reason&&(!g.wireguard||g.vpnStatus==='ready');
    const single=groups.filter(eligible).length===1;
    const resumed=plan=>!!(plan.resume||plan.stageId);
    const defaultChoice=j=>!j.plan.download&&(j.network?j.network.box.checked:single);
    const progress=el('div',null,'gp-net-progress');progress.setAttribute('role','status');
    const details=el('details');details.append(el('summary','Details'));
    function sync(){
      if(working||rechecking)return;
      for(const j of jobs){
        j.box.disabled=!j.plan||!!(j.network&&!j.network.box.checked);
        if(j.box.disabled)j.box.checked=false;
        if(j.plan)j.state.textContent=j.box.disabled?'Tick '+j.group.name+' to reconnect.':j.plan.download?'Download required':resumed(j.plan)?'Ready to resume the previous recovery.':'Ready';
        if(j.detail)j.detail.hidden=!j.box.checked;
      }
      const selected=jobs.filter(j=>j.plan&&j.box.checked&&!j.box.disabled),count=selected.length;
      const missing=networks.filter(n=>n.box.checked&&!n.group.exists).length;
      const pulls=new Set(jobs.filter(j=>j.plan?.download&&j.box.checked&&!j.box.disabled).map(j=>j.plan.repository));
      downloads.textContent=pulls.size?(pulls.size===1?'1 image':pulls.size+' images')+' will be downloaded. If the image has changed since the container was created, nothing is replaced.':'';
      warning.hidden=!count;details.hidden=!count;
      submit.hidden=!networks.length&&!jobs.some(j=>j.plan)&&!loading;submit.disabled=loading||(!count&&!missing)||missing>25;
      if(!data.review&&groups.length)msg.textContent=missing>25?'Choose up to 25 networks at a time.':'';
      submit.textContent=loading?'Checking…':missing?(count?'Restore and reconnect ('+count+')':(missing===1?'Restore network':'Restore networks ('+missing+')')):
        count&&selected.every(j=>resumed(j.plan))?'Resume recovery':'Reconnect'+(count?' ('+count+')':'');
    }
    for(const group of groups){
      const card=el('div',null,'gp-net-group'),heading=el('div',null,'gp-net-line');
      let network=null;
      const blocked=!eligible(group);
      if(!blocked&&!group.exists){
        const box=el('input');box.type='checkbox';if(group.wireguard)box.setAttribute('aria-label','Select '+group.name);box.checked=!!group.wireguard&&groups.length===1;
        network={box,group};networks.push(network);heading.append(box);
        box.onchange=()=>{for(const j of jobs)if(j.group===group&&j.plan)j.box.checked=box.checked&&!j.plan.download;sync();};
      }
      if(network){
        network.box.id='gp-net-pick-'+networks.length;
        const label=el('label',group.wireguard?group.name:'Create '+group.name+' as a standard Docker bridge');label.htmlFor=network.box.id;heading.append(label);
      }else heading.append(el('strong',group.name));
      heading.append(el('span',group.unverified?'Not verified':group.conflict?'Network conflict':group.exists?'Available':'Missing'));card.append(heading);
      if(group.conflict){card.classList.add('gp-net-blocked');card.append(el('p',group.conflict));}
      if(group.reason)card.append(el('p',group.reason));
      if(group.wireguard&&!group.conflict){
        const vpn=el('a','Open VPN Manager','localURL');vpn.href='/Settings/VPNmanager';vpn.target='_blank';vpn.rel='noopener noreferrer';
        const canStart=group.vpnStatus==='inactive'&&group.startRevision&&!data.review;
        const help=el('p',canStart?'Start '+group.name+' to check the VPN route before reconnecting containers.':vpnAdvice(group));
        const controls=el('div',null,'gp-net-line');
        if(canStart){const start=button('Start '+group.name,()=>startTunnel(group),'gp-net-start');start.disabled=true;controls.append(start);}
        controls.append(vpn);card.append(help,controls);
      }else if(network){
        const notice=el('p','The template only tells us the network name. Docker assigns the addresses automatically.');
        notice.id='gp-net-default-'+networks.length;
        const limits=el('p','A standard bridge can give containers internet access and publish ports on all interfaces. Used an internal network, another driver, custom routes or a specific subnet or host IP? Recreate it manually, then select Check again.');
        limits.id='gp-net-limits-'+networks.length;
        network.box.setAttribute('aria-describedby',notice.id+' '+limits.id);
        card.append(notice,limits);
      }
      for(const ref of group.references){
        const line=el(ref.running?'div':'label',null,'gp-net-item'),box=el('input'),name=el('strong',ref.name),state=el('span');
        box.type='checkbox';box.disabled=true;box.setAttribute('aria-label','Reconnect '+ref.name);box.onchange=sync;
        line.append(box,name,state);card.append(line);
        if(!ref.installed){state.textContent='Not installed';continue;}
        if(ref.running){
          if(!data.review&&ref.warn&&ref.current==='none'&&/^[a-f0-9]{64}$/.test(ref.stopId||'')){
            state.textContent=group.conflict?(group.unverified?'Running. The network couldn’t be checked. ':'Running. The network conflict also needs resolving. '):'Stop before reconnecting. ';
            const stop=button('Stop '+ref.name,()=>stopApp(ref,group),'gp-net-stop');stop.disabled=true;state.append(stop);
          }else state.textContent='Stop this container on the Docker page first, then select Check again.';
          continue;
        }
        if(blocked){state.textContent=group.conflict?(group.unverified?'Network couldn’t be checked':'Blocked by network conflict'):group.vpnStatus==='inactive'?'Tunnel inactive':'Check the network settings above.';continue;}
        if(!ref.editable||ref.role!=='Primary'||(!ref.stale&&ref.current!=='none'&&group.exists)){
          state.textContent=ref.role!=='Primary'?'Check Additional Networks in the Docker template.':'Check Network Type in the Docker template.';continue;
        }
        state.textContent='Checking…';jobs.push({group,network,ref,box,state});
      }
      d.append(card);
    }
    if(!groups.length||data.review)msg.textContent=data.review||'No missing network references.';
    msg.style.overflowWrap='anywhere';
    if(data.skipped)d.append(el('small',data.skipped+' unreadable templates skipped.'));
    footer.append(recheck,submit);d.append(warning,downloads,details,progress,footer);sync();
    async function check(){
      for(const j of jobs){
        if(!d.open)return;
        try{
          const plan=await request('bridgeplan',{container:j.ref.name});
          if(rechecking||!d.open)return;
          if(plan.network!==j.group.name||plan.name!==j.ref.name||plan.missing!==!j.group.exists||!plan.token||!Array.isArray(plan.ports))throw Error('Network changed. Select Check again.');
          j.plan=plan;j.box.disabled=!!j.network&&!j.network.box.checked;j.box.checked=defaultChoice(j);
          j.detail=el('p',plan.name+(plan.download?' · download '+plan.repository:' · local image '+plan.image)+' · ports on all interfaces: '+(plan.ports.join(', ')||'None'));details.append(j.detail);sync();
        }catch(e){
          j.plan=null;j.state.textContent=e.message||'Couldn’t check this container. Select Check again.';
        }
      }
      loading=false;if(!working&&!rechecking)d.querySelectorAll('.gp-net-stop,.gp-net-start').forEach(b=>b.disabled=false);sync();
    }
    check();
    async function run(){
      if(working||loading||rechecking)return;
      const chosen=jobs.filter(j=>j.plan&&j.box.checked&&!j.box.disabled&&(!j.network||j.network.box.checked)),missing=networks.filter(n=>n.box.checked&&!n.group.exists);
      if(!chosen.length&&!missing.length)return;
      working=true;busy(d,true);const errors=[],created=new Map(),done=[];
      const say=text=>{progress.textContent=text;progress.scrollIntoView({block:'nearest'});};
      for(const {group:g} of missing){
        say('Restoring '+g.name+'…');
        try{
          let id;
          if(g.wireguard){
            const r=await request('wgrestore',{name:g.name,confirm:'wireguard'});
            if(r.created===g.name)id=r.networkId;
          }
          else{
            const r=await request('bridgerestore',{names:JSON.stringify([g.name]),confirm:'standard-bridge'});
            id=r.created.find(n=>n.name===g.name)?.networkId;
            if(!id)throw Error(r.errors.join(' ')||'Could not verify network.');
          }
          if(typeof id!=='string'||!/^[a-f0-9]{64}$/.test(id))throw Error('Could not verify network ID.');
          created.set(g.name,id);
        }catch(e){errors.push(g.name+': '+e.message);}
      }
      const pulled=new Map();
      for(const j of chosen){
        if(!j.group.exists&&!created.has(j.group.name)){j.state.textContent='Skipped';continue;}
        say('Reconnecting '+j.ref.name+' to '+j.group.name+'…');j.state.textContent='Reconnecting…';
        try{
          let plan=j.plan;
          const shared=plan.download&&pulled.has(plan.repository);
          if(!j.group.exists||shared){
            const fresh=await request('bridgeplan',{container:j.ref.name});
            const sameImage=shared?!fresh.download&&fresh.imageId===pulled.get(plan.repository):
              !!fresh.download===!!plan.download&&fresh.imageId===plan.imageId;
            const expectedId=plan.missing?created.get(j.group.name):plan.networkId;
            if(!sameImage||fresh.stageId!==plan.stageId||fresh.networkId!==expectedId||fresh.repository!==plan.repository||fresh.missing||fresh.name!==plan.name||fresh.network!==plan.network||!plan.fingerprint||fresh.fingerprint!==plan.fingerprint)throw Error('Configuration changed. Review again.');
            plan=fresh;
          }
          if(plan.download)j.state.textContent='Downloading…';
          const result=await request('bridgerepair',{container:j.ref.name,token:plan.token,confirm:'replace-and-retire',download:j.plan.download?'approved':'no'});
          if(!result.retired)throw Error('Check the replacement in Docker.');
          if(plan.download&&result.imageId)pulled.set(plan.repository,result.imageId);
          j.state.textContent='Reconnected';done.push(j);
        }catch(e){j.state.textContent='Not verified';errors.push(j.ref.name+': '+e.message);}
      }
      say('Checking the new connections…');

      let fresh=null;
      try{fresh=await postRecoveryScan();}catch(_){errors.push('Couldn’t check the result. Reload Docker to verify the connections.');}
      if(fresh?.review)errors.push(fresh.review);
      const results=el('div',null,'gp-net-results');
      for(const name of created.keys()){
        const checked=fresh?.groups.find(g=>g.name===name);
        if(checked&&(!checked.exists||checked.conflict))errors.push(name+' still needs attention. Select Check again.');
        else if(fresh?.unverified?.includes(name))errors.push(name+' was restored but couldn’t be checked. Select Check again.');
        else results.append(el('p',name+' restored.'));
      }
      for(const j of done){
        const stillFlagged=fresh?.groups.some(g=>g.name===j.group.name&&(g.conflict||g.references.some(r=>r.name===j.ref.name&&r.warn)));
        if(stillFlagged)errors.push(j.ref.name+' still needs attention. Check the network before starting it.');
        else if(fresh?.unverified?.includes(j.group.name))errors.push(j.ref.name+' was reconnected, but '+j.group.name+' couldn’t be checked. Check it before starting the container.');
        else results.append(el('p',j.ref.name+' reconnected to '+j.group.name+' and left stopped.'));
      }
      if(fresh&&!fresh.review)for(const group of groups){
        if(!group.wireguard||(!created.has(group.name)&&!done.some(j=>j.group===group)))continue;
        const current=fresh.groups.find(g=>g.name===group.name);
        if(current&&(!current.exists||current.conflict||current.vpnStatus!=='ready'))continue;
        const area=el('div');results.append(el('p','Check '+group.name+' before starting your containers.'),area);
        if(window.gpNetCheck){
          window.gpNetCheck.render(area,{name:group.name,type:'networks'});
        }else area.append(el('p','Use Test connection in Explore.'));
      }
      const remaining=fresh?.groups.filter(g=>g.references.some(r=>r.warn))||[];
      for(const group of remaining){
        const names=group.references.filter(r=>r.warn).map(r=>r.name).join(', ');
        results.append(el('p',group.name+(group.unverified?' couldn’t be checked. ':group.conflict?' has a network conflict. ':group.exists?' still needs attention. ':' is missing. ')+'Affected: '+names+'.'));
      }
      for(const text of errors)results.append(el('p',text,'gp-net-warning'));
      const title=errors.length?'Check the recovery result':done.length?'Recovery complete':created.size===1?'Network restored':'Networks restored';
      msg.textContent=title;msg.className='gp-net-outcome';
      d.removeAttribute('aria-busy');const head=d.firstElementChild;head.querySelector('button').disabled=false;
      d.replaceChildren(head,msg,results,footer);footer.replaceChildren();
      if(errors.length||remaining.length){recheck.disabled=false;footer.append(recheck);}
      if(document.getElementById('docker_list'))footer.append(button('Reload Docker page',()=>location.assign('/Docker'),'gp-reload-docker'));
      else footer.append(button('Done',()=>d.close()));
      msg.focus();
    }
    return msg;
  }
  function init(){
    const primary=document.querySelector('select[name=contNetwork]');if(primary&&prefs.create)editor(primary,document.getElementById('contExtraNetworks'));
    const check=document.getElementById('gp-check-networks');
    if(check)check.onclick=async()=>{const s=document.getElementById('gp-network-status');s.textContent='Checking…';try{review(await scan());s.textContent='';}catch(e){s.textContent=e.message;}};
    const list=document.getElementById('docker_list');if(!list||!prefs.detect)return;
    function refresh(){scan().catch(()=>{const table=document.getElementById('docker_containers');if(table&&!document.getElementById('gp-net-failed')){const n=el('p','Network check unavailable. Check Docker and reload.');n.id='gp-net-failed';table.before(n);}});}
    refresh();
    let timer;
    document.addEventListener('gp-docker-redraw',refresh);
    new MutationObserver(changes=>{if(!window.gpDockerRedraw&&changes.some(c=>[...c.addedNodes].some(n=>n.nodeName==='TR'))){clearTimeout(timer);timer=setTimeout(refresh,500);}}).observe(list,{childList:true});
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
