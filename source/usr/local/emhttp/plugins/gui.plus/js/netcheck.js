/* GUI Plus: network checks run only after explicit confirmation. GPL-3.0. */
(() => {
  'use strict';
  const views=new WeakMap();
  function el(tag,text,cls){
    const n=document.createElement(tag);
    if(text!=null)n.textContent=text;
    if(cls)n.className=cls;
    return n;
  }
  function button(text,onClick,key){
    const b=el('button',text);b.type='button';b.onclick=onClick;b.dataset.nc=key;return b;
  }
  function field(list,name,value){
    if(value==null||value==='')return;
    const row=el('div');row.append(el('dt',name),el('dd',value));list.append(row);
  }
  function amount(n){
    if(!Number.isFinite(n)||n<0)return '';
    const units=['B','KB','MB','GB','TB','PB'];let i=0;
    while(n>=1000&&i<units.length-1){n/=1000;i++;}
    return n.toLocaleString(undefined,{maximumFractionDigits:1})+' '+units[i];
  }
  function age(n){
    if(!Number.isFinite(n)||n<0)return 'No handshake recorded';
    if(n<60)return 'Less than a minute ago';
    const unit=n<3600?'minute':n<86400?'hour':'day';
    const count=Math.floor(n/({minute:60,hour:3600,day:86400})[unit]);
    return count+' '+unit+(count===1?'':'s')+' ago';
  }
  const tunnelLabels={missing:'Not configured',inactive:'Inactive',routing:'Check routing',ready:'Routing checks passed',unknown:'Status unavailable'};
  const failures=new Map(Object.entries({
    tcpTimeout:'Connection timed out',tcp:'Couldn’t connect',refused:'Connection refused',unreachable:'Network unreachable',
    tls:'Couldn’t establish a secure connection',response:'Connection interrupted',responseTimeout:'Timed out waiting for a reply',
    http:'The service returned an HTTP error',limited:'Too many requests. Try again later.',forbidden:'The service refused the request',
    invalid:'Unexpected response',dns:'DNS lookup failed on your server',notTested:'Not tested'
  }));
  function render(box,item){
    const mode=item.type==='docker'?'container':'network';
    const subject=item.name;
    const current=()=>views.get(box)===session&&box.isConnected;
    const session={};views.get(box)?.clear();views.set(box,session);
    box.classList.add('gpn-check');
    let info,results,revealed=false,busy=false,revision=0;
    const header=el('div',null,'gpn-head'),heading=el('h3','Public IP address');
    const local=el('div'),disclosure=el('div'),actions=el('div',null,'gpn-actions'),status=el('p',null,'gpe-sub'),content=el('div');
    const external=el('div',null,'gpn-public');
    status.setAttribute('role','status');header.append(heading,actions);external.append(header,disclosure,status,content);box.replaceChildren(local,external);
    const testLabel='Check public IP';
    function clear(){
      results=null;revealed=false;content.replaceChildren();
      document.removeEventListener('visibilitychange',hide);window.removeEventListener('pagehide',hide);observer.disconnect();
    }
    // Explore retains detached views for Back. Forget addresses and pending
    // replies even if the same box returns to the document later.
    const observer=new MutationObserver(()=>{
      if(current())return;
      revision++;busy=false;clear();
      if(views.get(box)===session){info=null;drawInfo();status.textContent='Check the local network settings again.';}
    });
    function hide(){if(document.hidden||revealed){revealed=false;if(results)drawResults();}}
    session.clear=clear;
    function ready(){
      return info?.available===true&&info.mode===mode&&(!info.tunnel||info.tunnel.state==='ready');
    }
    function drawInfo(){
      local.replaceChildren();actions.replaceChildren();disclosure.replaceChildren();
      const tun=info?.tunnel;
      if(mode==='network'){
        const fields=el('dl',null,'gpn-stats');
        field(fields,'Driver',info?.driver||item.fields?.Driver);field(fields,'Subnet',info?.subnet);
        field(fields,'Gateway',info?.gateway);field(fields,'MTU',info?.mtu);
        if(fields.childNodes.length){
          const section=el('div',null,'gpn-local');
          section.append(el('h3','Network details'),fields);local.append(section);
        }
      }
      if(tun){
        const section=el('div',null,'gpn-vpn'),head=el('div',null,'gpn-head'),controls=el('div',null,'gpn-actions');
        const link=el('a','VPN Manager','gpe-button localURL');link.href='/Settings/VPNmanager';
        controls.append(link,button(ready()?'Refresh tunnel status':'Check again',()=>load('info'),'info'));
        head.append(el('h3','WireGuard VPN'),controls);
        const fields=el('dl',null,'gpn-stats');
        field(fields,'Status',tunnelLabels[tun.state]||tunnelLabels.unknown);
        if(tun.state==='ready'||tun.state==='routing'){
          field(fields,'Last handshake',age(tun.handshake));field(fields,'Received',amount(tun.rx));field(fields,'Sent',amount(tun.tx));
        }
        section.append(head,fields);local.append(section);
      }
      if(ready()){
        const service=results?.service||'ipinfo',host=service==='ipify'?'api.ipify.org':'ipinfo.io';
        const test=button(testLabel,()=>{if(actions.contains(test))load('test',service);},'test');
        const note=el('p','Compare the public IP of '+item.name+' with your server’s. '+host+' sees both addresses.'+
          (mode==='network'?' This runs a temporary container.':'')+(tun||service==='ipify'?' IPv4 only.':''),'gpe-sub');
        const help=el('details',null,'gpn-help');
        help.append(el('summary','How this test works'),el('p','Your server handles DNS. GUI Plus contacts '+host+' over HTTPS from your server and the selected '+mode+'. '+
          (mode==='network'?'The temporary container uses a local image. GUI Plus removes both after the test.':'An app with its own proxy settings may use a different address.')));
        disclosure.append(note,help);actions.append(test);
      }else if(!tun)actions.append(button('Check again',()=>load('info'),'info'));
      if(results)return;
      const guidance={inactive:'Activate '+(info?.network||'the tunnel')+' in VPN Manager, then check again.',missing:'Set up the tunnel in VPN Manager, then check again.',routing:'Check the tunnel’s routing in VPN Manager, then check again.',unknown:'Check the tunnel status in VPN Manager.'};
      status.textContent=ready()?'':(info?.reason||guidance[tun?.state]||'The connection test is unavailable.');
    }
    function country(code){
      if(!/^[A-Z]{2}$/.test(code||''))return code;
      try{return new Intl.DisplayNames(['en-GB'],{type:'region'}).of(code)||code;}catch(_){return code;}
    }
    function drawResults(){
      const {target,server,service}=results;
      content.replaceChildren();
      const summary=el('div',null,'gpn-summary');
      const families=info.tunnel||service==='ipify'?['v4']:['v4','v6'];
      for(const key of families){
        const protocol=key==='v4'?'IPv4':'IPv6';
        const caption=target[key]&&server[key]?(target[key]===server[key]?'Same public address as the server':'Different public address from the server'):
          (!target[key]&&!server[key]?'No results':!target[key]?'No result for the '+mode:'No result for the server');
        const line=el('p');line.append(el('strong',protocol+' '),caption);summary.append(line);
      }
      if(families.length===1)summary.append(el('small','IPv6 wasn’t tested.'));
      const row=el('div',null,'gpn-columns');
      for(const [title,data] of [[subject,target],['Unraid server',server]]){
        const col=el('div'),list=el('dl',null,'gpn-values');
        col.append(el('strong',title));
        for(const key of families)field(list,key==='v4'?'IPv4':'IPv6',!data[key]?(failures.get(data[key+'Error'])||'No result'):revealed?data[key]:'Hidden');
        if(revealed&&service!=='ipify'&&(data.v4||(!info.tunnel&&data.v6))){
          const suffix=data.v4&&data.v6&&!info.tunnel?' (IPv4)':'';
          field(list,'Country'+suffix,country(data.country));field(list,'Provider'+suffix,data.provider);
        }
        if(Number.isFinite(data.ms)&&data.ms>=0)field(list,'Lookup time',Math.round(data.ms)+' ms');
        col.append(list);row.append(col);
      }
      const buttons=el('div',null,'gpn-actions');
      const toggle=button(revealed?'Hide IP details':'Show IP details',()=>{revealed=!revealed;drawResults();content.querySelector('[data-nc=reveal]').focus({preventScroll:true});},'reveal');
      toggle.setAttribute('aria-pressed',String(revealed));if(families.some(k=>target[k]||server[k]))buttons.append(toggle);
      if(!target.v4||!server.v4){
        const other=service==='ipify'?'ipinfo':'ipify';
        const retry=button(other==='ipify'?'Check IPv4 with api.ipify.org':'Check public IP with ipinfo.io',()=>{if(content.contains(retry))load('test',other);},'alternate');
        buttons.append(el('small','A retry shares both addresses with the other service.'),retry);
      }
      buttons.append(button('Clear results',()=>{clear();drawInfo();actions.querySelector('button')?.focus({preventScroll:true});},'clear'));
      const note=target.v4&&server.v4?'This compares public addresses at the time of the check. It can’t tell you whether traffic would stop if a VPN went down.':
        target.v4Error==='dns'?'Check your server’s DNS settings or try another service.':'Check the connection or try another service for IPv4.';
      content.append(summary,row,el('p',note,'gpe-sub'),buttons);
    }
    async function load(action,service){
      if(busy||!current()||(action==='test'&&!ready()))return;
      const turn=++revision;busy=true;clear();observer.observe(document.body,{childList:true,subtree:true});
      actions.replaceChildren();local.querySelectorAll('button').forEach(b=>b.disabled=true);status.textContent=action==='test'?'Checking public addresses…':'Checking local network settings…';
      try{
        const data=await window.gpNetRequest(item,action,info?.revision,service);
        if(!current()||turn!==revision)return;
        if(!data||data.mode!==mode)throw Error();
        const {target,server,...local}=data;
        info=local;
        if(action==='test'&&ready()){
          if(!target||!server||data.service!==service)throw Error();
          results={target,server,service};revealed=!document.hidden;
          document.addEventListener('visibilitychange',hide);window.addEventListener('pagehide',hide);
          drawResults();status.textContent=(service==='ipify'?'ipify':'IPinfo')+' · Checked at '+new Date().toLocaleTimeString();
        }
        drawInfo();
      }catch(error){
        if(!current()||turn!==revision)return;
        info=null;drawInfo();
        if(error?.cleanup===true){status.textContent='Couldn’t verify removal of the temporary test. Check Docker before trying again.';return;}
        status.textContent=action==='test'?'Couldn’t complete the public IP check. Check the local network settings again before retrying.':'Couldn’t read the local network settings. Try again.';
      }finally{if(turn===revision){busy=false;if(!results)observer.disconnect();}}
    }
    // Explore builds its pane before attaching it. Only load local metadata on open.
    queueMicrotask(()=>{if(current())load('info');});
  }
  window.gpNetCheck={render};
})();
