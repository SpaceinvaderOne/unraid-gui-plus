/* GUI Plus settings page. GPL-3.0.
 *
 * Holds the config in memory, renders the Tabs and Servers lists from it, and
 * saves preferences separately from layout and entry drafts. The server validates everything again; the
 * checks here are only so mistakes show up before saving.
 */
(function () {
  'use strict';
  var ENDPOINT = '/plugins/gui.plus/include/action.php';
  var cfg = {format: 1, servers: [], tabs: []};
  var saved = '';
  var selfIds = [];
  let loadingSelf=false;
  let draft=null,confirming=false,savingEntry=false;
  var menu = [];    // the menu bar as Unraid built it: [{name, label, ours}]
  var always = [];  // tabs that can be moved but never hidden
  var iconsSeen = []; // the icons on the right as Unraid built them
  let pages = new Map(); // installed webGUI destinations, by native page name

  function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html().replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }
  function newId(p) { var h = ''; for (var i = 0; i < 10; i++) h += '0123456789abcdef'[Math.floor(Math.random() * 16)]; return p + h; }
  function post(data) { data.csrf_token = window.csrf_token || ''; return $.ajax({url: ENDPOINT, type: 'POST', data: data, dataType: 'json', timeout: 30000}); }

  function msg(text, kind) { $('#cts-msg').attr('class', kind || '').html(text || ''); }
  const macScript=document.currentScript?.dataset.macHelper;
  let macLibrary;
  async function macKey(ip){
    if(window.crypto?.subtle){
      const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(ip));
      return Array.from(new Uint8Array(digest),n=>n.toString(16).padStart(2,'0')).join('');
    }
    if(!window.gpMacKey){
      macLibrary??=new Promise((resolve,reject)=>{
        const script=document.createElement('script');script.src=macScript;script.onload=resolve;script.onerror=reject;document.head.append(script);
      });
      await macLibrary;
    }
    return window.gpMacKey(ip);
  }
  const scopes={
    preferences:['dockerTagPosition','toolbar','storageInfo','explore','networkTools','bar.features','bar.quick','bar.markSelf','bar.status','bar.downStyle','bar.dockerUsage','bar.sharesStorage','bar.serverStorage'],
    layout:['tabVisibility','bar.order','bar.hidden','bar.spacing','bar.management','bar.icons'],entries:['servers','tabs']
  };
  let revision='',activePane='overview',timer=null,scheduledPatch=null,inFlight=false,clearStatus=null,saveError=false;
  const clone=v=>v===undefined?undefined:JSON.parse(JSON.stringify(v));
  const equal=(a,b)=>JSON.stringify(a)===JSON.stringify(b);
  const readPath=(obj,path)=>path.startsWith('bar.')?obj.bar[path.slice(4)]:obj[path];
  function writePath(obj,path,value){
    const dest=path.startsWith('bar.')?obj.bar:obj,key=path.split('.').pop();
    if(value===undefined)delete dest[key];else dest[key]=clone(value);
  }
  function normalise(c){
    c.tabVisibility=Object.fromEntries(c.tabs.map(t=>[t.id,t.show!==false]));
    c.bar=c.bar||{};c.bar.icons=c.bar.icons||{order:[],hidden:[]};
    if(!c.bar.quick||Array.isArray(c.bar.quick))c.bar.quick={};
    c.bar.features=c.bar.features||{};
    Object.keys(featureKeys).forEach(p=>{c.bar.features[p]=c.bar.features[p]||{};});
    c.dockerTagPosition=c.dockerTagPosition||'off';
    c.toolbar=Object.assign({settings:false,theme:false,toggle:true,keepArrayMeter:false},c.toolbar);
    c.networkTools=Object.assign({create:false,detect:false,summary:false,tailWebUI:false,relationships:false,interactive:false},c.networkTools);
    c.networkTools.summary=c.networkTools.detect;
    c.storageInfo=Object.assign({explore:true,media:true,filesystem:true,percentage:true,free:true,selectors:false,shares:false},c.storageInfo);
    c.explore=Object.assign({tab:false,icon:false,shortcut:false,cards:true,storage:true,tags:true,saved:true},c.explore);
    return c;
  }
  function diff(scope,base){
    const patch={};
    for(const key of scopes[scope])if(!equal(readPath(cfg,key),readPath(base,key)))patch[key]=clone(readPath(cfg,key));
    return patch;
  }
  function rollbackValue(current,sent,base){
    if(equal(current,sent))return clone(base);
    if(!current||!sent||typeof current!=='object'||Array.isArray(current))return current;
    const result=clone(current);
    for(const key of new Set([...Object.keys(sent),...Object.keys(base||{})])){
      if(equal(sent[key],base?.[key]))continue;
      const value=rollbackValue(current[key],sent[key],base?.[key]);
      if(value===undefined)delete result[key];else result[key]=value;
    }
    return result;
  }
  function changed(entry){return !!entry&&(!equal(entry.item,entry.original)||entry.shortcut===false||entry.open==='new');}
  function unfinished(entry){return !!entry&&(entry.fresh||changed(entry));}
  function pending(){return !!window.gpPinsDirty?.()||pinSaving>0||!!window.gpUsageControls?.dirty?.()||!!saved&&(inFlight||unfinished(draft)||Object.keys(scopes).some(scope=>Object.keys(diff(scope,JSON.parse(saved))).length));}
  function feedback(text,error=false){
    clearTimeout(clearStatus);saveError=error;
    $('#gp-save-status').text(text).toggleClass('gp-save-error',error).prop('hidden',!text);
    if(!error&&text.startsWith('Saved'))clearStatus=setTimeout(()=>feedback(''),3000);
  }
  function dirty(){
    if(!saved)return;
    const base=JSON.parse(saved),d=pending();
    const layout=Object.keys(diff('layout',base)).length>0;
    const tabs=unfinished(draft?.parent)||(draft?.list==='tabs'&&unfinished(draft));
    const servers=draft?.list==='servers'&&unfinished(draft);
    const manual=activePane==='bar'&&layout;
    $('.gui-savebar').prop('hidden',!manual);
    $('.gui-save-hint').text('Menu layout');
    updateActions();recActions();
    $('#cts-apply,#cts-revert,#gp-bottom-apply,#gp-bottom-revert').prop('disabled',!manual||inFlight);
    $('#cts-dirty').toggle(!!manual);
    for(const [pane,changed] of Object.entries({docker:!!window.gpPinsDirty?.('docker'),vms:!!window.gpPinsDirty?.('vms'),shares:!!window.gpPinsDirty?.('shares'),plugins:!!window.gpPinsDirty?.('plugins'),bar:layout,tabs,servers,banners:!!window.guiBannersSettings?.dirty?.()})){
      $('.cts-tabs-nav a[data-pane="'+pane+'"]').toggleClass('gp-pending',changed);
    }
    $('#cts-sync,#cts-export,#cts-import-file,#cts-import-go').prop('disabled',d);
    $('#gp-copy-pending').prop('hidden',!d);
    if(inFlight)return;
    const changes=diff('preferences',base);
    if(timer&&equal(changes,scheduledPatch))return;
    clearTimeout(timer);timer=null;scheduledPatch=changes;
    if(Object.keys(changes).length){
      if(!saveError)feedback('Saving…');
      timer=setTimeout(()=>saveScope('preferences'),750);
    }else if($('#gp-save-status').text()==='Saving…')feedback('');
  }
  let menuRefreshDue=false;
  function refreshMenu(){
    if(!menuRefreshDue||inFlight||saveError)return;
    if(pending()||window.guiBannersSettings?.dirty?.()||document.querySelector('.gb-modal-overlay,dialog[open]')){
      feedback('Saved. Finish your other edits before refreshing the menu.');return;
    }
    menuRefreshDue=false;
    try{sessionStorage.setItem('gp-menu-scroll',JSON.stringify({pane:activePane,y:window.scrollY,at:Date.now()}));}catch(_){}
    location.reload();
  }
  // Recommendations are additive. Each group names individual switches, not
  // whole preference objects. Never replace local selections or start jobs.
  const recommendations=[
    ['Explore and menu bar',{'explore.tab':'Explore tab','toolbar.settings':'GUI Plus settings shortcut','toolbar.theme':'Theme switcher'}],
    ['Main',{'bar.serverStorage':'Storage summary (hides Unraid’s array indicator unless you choose to show both)','explore.storageLinks':'Disk and pool links'}],
    ['Docker',{'pins.docker':'Quick filters','bar.features.docker.name':'Name search','bar.features.docker.state':'State filter','bar.features.docker.network':'Network filter','bar.features.docker.port':'LAN port filter','bar.features.docker.updates':'Update filter','bar.features.docker.tags':'Tags dropdown','bar.dockerUsage':'Docker storage usage','networkTools.interactive':'Interactive Docker details','networkTools.relationships':'Application relationships','explore.dockerMenu':'Explore in the container menu','explore.dockerCompare':'Compare mappings'}],
    ['VMs',{'pins.vms':'Quick filters','bar.features.vms.name':'Name search','bar.features.vms.state':'State filter','bar.features.vms.tags':'Tags dropdown','explore.vmMenu':'Explore in the VM menu'}],
    ['Shares',{'pins.shares':'Quick filters','bar.features.shares.name':'Name search','bar.features.shares.storage':'Storage filter','bar.features.shares.export':'Export filter','bar.features.shares.tags':'Tags dropdown','bar.sharesStorage':'Capacity above User Shares','storageInfo.selectors':'Storage details in share selectors','explore.shareLinks':'Explore links'}],
    ['Plugins',{'pins.plugins':'Quick filters','bar.features.plugins.name':'Name search','bar.features.plugins.updates':'Update filter','bar.features.plugins.author':'Author filter','bar.features.plugins.tags':'Tags dropdown','explore.pluginLinks':'Explore links'}]
  ];
  const recKeys=new Set(recommendations.flatMap(([,entries])=>Object.keys(entries)));
  const recStorage='gp-recommended-undo-v1';
  const recSkip=new Set();let recUndo=null,recSave=null;
  const recPins=new Map();
  const recValue=(obj,key)=>key.startsWith('pins.')?recPins.get(key.slice(5))?.enabled===true:key.split('.').reduce((a,k)=>a?.[k],obj)===true;
  function recSet(key,value){const path=key.split('.'),leaf=path.pop();path.reduce((a,k)=>a[k],cfg)[leaf]=value;}
  function pinsCurrent(record){
    return record?.keys?.every(k=>!k.startsWith('pins.')||record.pins?.[k.slice(5)]===recPins.get(k.slice(5))?.revision);
  }
  function readUndo(){
    try{
      const record=JSON.parse(sessionStorage.getItem(recStorage));
      if(record?.revision===revision&&Array.isArray(record.keys)&&record.keys.length&&pinsCurrent(record)&&record.keys.every(k=>recKeys.has(k)&&recValue(cfg,k)))recUndo=record;
    }catch(_){}
  }
  function recChanges(){return recommendations.flatMap(([name,entries])=>recSkip.has(name)?[]:Object.keys(entries).filter(k=>!recValue(cfg,k)));}
  function recActions(){
    if(!saved||!document.getElementById('gp-rec-apply'))return;
    const busy=inFlight||pending()||window.guiBannersSettings?.dirty?.()||saveError||$('#gp-master').prop('disabled');
    const off=window.gpMasterEnabled===false,changes=recChanges();
    const all=[...recKeys].every(k=>recValue(cfg,k));
    $('#gp-rec-apply').prop('disabled',busy||off||!changes.length).text(all?'Recommended settings enabled':recSkip.size?'Enable selected settings':'Enable recommended settings');
    const undo=recUndo&&recUndo.revision===revision&&pinsCurrent(recUndo);
    $('#gp-rec-undo').prop('hidden',!undo).prop('disabled',busy||off);
    $('#gp-rec-status').text(off?'Turn on GUI Plus to use these settings.':recSave?'Saving…':saveError?'Check the save message before continuing.':busy?'Finish your other edits first.':undo?'Settings saved. You can undo this selection until you make another change.':all?'All the recommended options are on.':changes.length?changes.length+' more '+(changes.length===1?'option':'options')+' to enable. Review the settings below.':'Choose a section below.');
  }
  function recRender(){
    const list=document.getElementById('gp-rec-list');if(!list||!saved)return;
    list.replaceChildren();
    for(const [name,entries] of recommendations){
      const missing=Object.keys(entries).filter(key=>!recValue(cfg,key));
      const label=document.createElement('label'),input=document.createElement('input'),body=document.createElement('span'),title=document.createElement('strong'),details=document.createElement('small');
      input.type='checkbox';input.checked=!missing.length||!recSkip.has(name);input.disabled=!missing.length||inFlight;
      input.onchange=()=>{if(input.checked)recSkip.delete(name);else recSkip.add(name);recActions();};
      title.textContent=name+(missing.length?'':' · Already enabled');details.textContent=(missing.length?missing.map(k=>entries[k]):Object.values(entries)).join(', ');
      body.append(title,details);label.append(input,body);list.append(label);
    }
    recActions();
  }
  function useRecommended(undo){
    if(!saved||window.gpMasterEnabled===false||pending()||saveError||inFlight||window.guiBannersSettings?.dirty?.()||$('#gp-master').prop('disabled'))return;
    if(undo&&(!recUndo||recUndo.revision!==revision||!pinsCurrent(recUndo)))return;
    const keys=undo?recUndo.keys:recChanges();if(!keys.length)return;
    const pins={};
    for(const key of keys.filter(k=>k.startsWith('pins.'))){
      const page=key.slice(5),data=recPins.get(page);
      if(!data?.revision){$('#gp-rec-status').text('Couldn’t read quick filters. Reload or deselect that section.');return;}
      pins[page]={enabled:!undo,revision:data.revision};
    }
    recSave={undo,keys,pins};for(const k of keys)if(!k.startsWith('pins.'))recSet(k,!undo);
    renderPreferences();saveScope('preferences');
  }
  function saveScope(scope,entryPatch){
    if(inFlight||!saved)return;
    const sent=clone(cfg),patch=entryPatch||diff(scope,JSON.parse(saved));
    if(recSave&&Object.keys(recSave.pins).length)patch.pinVisibility=recSave.pins;
    if(!Object.keys(patch).length)return;
    savingEntry=scope==='entries';
    clearTimeout(timer);timer=null;inFlight=true;feedback('Saving…');dirty();
    const failed=message=>{
      // Roll back only the failed preference values, never later edits or manual drafts.
      if(scope==='preferences'){
        const base=JSON.parse(saved);
        for(const key of Object.keys(patch))if(key!=='pinVisibility')writePath(cfg,key,rollbackValue(readPath(cfg,key),patch[key],readPath(base,key)));
        renderPreferences();renderBar();
      }
      feedback(message,true);
    };
    post({action:'sectionSave',scope,revision,patch:JSON.stringify(patch)}).done(r=>{
      if(!r.config||!r.revision){failed('Save not confirmed. Reload to check your settings.');return;}
      const base=JSON.parse(saved),next=normalise(r.config);
      for(const key of Object.values(scopes).flat()){
        if(equal(readPath(cfg,key),readPath(sent,key))&&(scopes[scope].includes(key)||equal(readPath(sent,key),readPath(base,key))))writePath(cfg,key,readPath(next,key));
      }
      // Keep outstanding layout choices across independent entry saves. Never
      // let an editor opened before a layout save undo the new visibility.
      if(scope==='entries')cfg.tabVisibility=Object.fromEntries(next.tabs.map(t=>[t.id,cfg.tabVisibility[t.id]??(t.show!==false)]));
      revision=r.revision;saved=JSON.stringify(next);selfIds=r.self||selfIds;
      for(const [scope,state] of Object.entries(r.pinStates||{})){
        const previousRevision=recPins.get(scope)?.revision;
        document.dispatchEvent(new CustomEvent('gp-rec-pins',{detail:{scope,state}}));
        document.dispatchEvent(new CustomEvent('gp-pins-enabled',{detail:{scope,enabled:state.enabled,revision:state.revision,previousRevision}}));
      }
      recUndo=null;
      if(recSave&&!recSave.undo&&recSave.keys.every(k=>recValue(next,k)))recUndo={revision,keys:recSave.keys,pins:Object.fromEntries(Object.entries(r.pinStates||{}).map(([k,v])=>[k,v.revision]))};
      try{if(recUndo)sessionStorage.setItem(recStorage,JSON.stringify(recUndo));else sessionStorage.removeItem(recStorage);}catch(_){}
      if(recSave){recSkip.clear();menuRefreshDue=true;}
      if(scope==='entries'){
        savingEntry=false;
        finishEntry(true);
      }
      if(scope==='layout'&&Object.keys(diff('layout',next)).length===0)renderBar();
      networkControls();
      if(window.ctsShareRender&&scope!=='preferences')window.ctsShareRender();
      const menu=scope!=='preferences'||['toolbar','bar.quick','bar.markSelf','bar.status','bar.downStyle'].some(k=>k in patch)||base.explore.tab!==next.explore.tab||base.explore.icon!==next.explore.icon||['docker','vms'].some(p=>base.bar.features[p].quick!==next.bar.features[p].quick);
      if(scope==='layout'||scope==='entries'||'bar.serverStorage' in patch||'toolbar' in patch||base.networkTools.tailWebUI!==next.networkTools.tailWebUI||base.networkTools.relationships!==next.networkTools.relationships)menuRefreshDue=true;
      feedback(menuRefreshDue?'Saved. Updating menu…':menu?'Saved. Menu changes appear on the next page.':'Saved');
    }).fail(x=>failed(x.responseJSON?.error||'Could not save changes. Check your connection and try again.')).always(()=>{
      inFlight=false;savingEntry=false;recSave=null;recRender();dirty();refreshMenu();
    });
  }
  /* ---------- checking before saving ---------- */

  // Add http:// when someone types just an address, such as 192.0.2.10:8080.
  function withScheme(v) {
    v = $.trim(v || '');
    if (!v || /^[a-z][a-z0-9+.-]*:\/\//i.test(v) || v.charAt(0) === '/') return v;
    return /^[a-z0-9.-]+(:\d+)?(\/.*)?$/i.test(v) ? 'http://' + v : v;
  }
  function isUrl(v) { return /^https?:\/\/[^\s"'<>`\\@]+$/i.test(v || ''); }
  function isMac(v) { return (v || '').replace(/[^0-9a-f]/gi, '').length === 12; }
  function isHost(v, port) { return new RegExp('^[a-z0-9]([a-z0-9.-]*[a-z0-9])?' + (port ? '(:\\d{1,5})?' : '') + '$', 'i').test(v || ''); }

  function problems({item,list}) {
    const out=[],p=(key,text)=>out.push({key,text});
    if(list==='servers'){
      const s=item;
      if (!$.trim(s.name)) p('name', 'Give this server a name.');
      if(draft?.local&&addressHost(s.url)!==addressHost(draft.original.url)&&!draft.localHosts.includes(addressHost(s.url)))p('url','Use an address for this server, or choose Add another server.');
      if (!isUrl(withScheme(s.url))) p('url', s.url ? 'Use a full address, such as http://192.0.2.10' : 'Enter the address you use to open this server.');
      if (s.wakeFirst && !s.mac) p('mac','Enter a MAC address or turn off Wake server if asleep.');
      if (s.wakeFirst && s.mac && !isMac(s.mac)) p('mac', 'A MAC address has 12 hex digits, such as aa:bb:cc:dd:ee:ff');
      if (s.wakeVia && !isHost(s.wakeVia, true)) p('wakeVia', 'An IP address or host name, with an optional :port');
      if (s.sshHost && !isHost(s.sshHost, false)) p('sshHost', 'An IP address or host name');
    }else{
      const t=item;
      if (t.type === 'page' && !t.pageId) p('pageId', 'Choose a webGUI page.');
      if (!$.trim(t.label)) p('label', 'Give this tab a name.');
      if (t.type === 'server' && !t.server) p('server', 'Choose a server.');
      if (t.type === 'link' && !isUrl(withScheme(t.url))) p('url', t.url ? 'Use a full address, such as https://example.com' : 'Enter the address this tab opens.');
      if (t.type === 'command' && !$.trim(t.command)) p('command', 'Enter the command to run.');
      if (t.type === 'command' && t.then && t.then.charAt(0) !== '/' && !isUrl(withScheme(t.then))) p('then', 'A page such as /VMs, or a full address');
      if(t.type==='command'&&(!Number.isInteger(t.countdown)||t.countdown<0||t.countdown>60))p('countdown','Enter a whole number from 0 to 60.');
    }
    return out;
  }

  function updateActions(){
    $('[data-add],#cts-add-server,#gp-add-self').prop('disabled',savingEntry||confirming||loadingSelf).attr('aria-pressed','false');
    $('#gp-add-self').prop('disabled',!saved||inFlight||confirming||loadingSelf);
    if(!draft)return;
    if(draft.fresh)$(draft.list==='servers'?(draft.local?'#gp-add-self':'#cts-add-server'):'[data-add="'+draft.item.type+'"]').attr('aria-pressed','true');
    const editor=$('.gp-entry[open]'),bad=problems(draft),edited=changed(draft);
    editor.toggleClass('gp-pending',edited);
    editor.find('[data-k],[data-page-search],[data-entry-cancel],[data-shortcut],[data-server-open]').prop('disabled',savingEntry||confirming);
    editor.find('[data-detect-mac]').prop('disabled',savingEntry||confirming||!!draft.detecting||!draft.item.url);
    editor.find('[data-del]').prop('disabled',inFlight||confirming);
    editor.find('[data-entry-save]').prop('disabled',inFlight||confirming||bad.length>0||(!draft.fresh&&!edited));
    editor.find('[data-entry-revert]').prop('disabled',savingEntry||confirming||!edited);
    editor.find('.cts-bad').removeClass('cts-bad').removeAttr('aria-invalid');
    editor.find('.cts-hint').remove();
    if(!edited)return;
    for(const {key,text} of bad){
      const field=editor.find(key==='pageId'?'[data-page-search]':'[data-k="'+key+'"]');
      field.addClass('cts-bad').attr('aria-invalid','true').closest('label').append($('<small class="cts-hint">').text(text));
      field.parents('.gp-extra-options').prop('open',true);
    }
  }

  function serverName(id) { for (var i = 0; i < cfg.servers.length; i++) if (cfg.servers[i].id === id) return cfg.servers[i].name; return ''; }

  /* ---------- Tabs ---------- */

  function field(label, html, cls) { return '<label' + (cls ? ' class="' + cls + '"' : '') + '><span>' + label + '</span>' + html + '</label>'; }
  function input(key, val, attrs) { return '<input type="text" data-k="' + key + '" value="' + esc(val) + '"' + (attrs || '') + '>'; }
  function openSelect(val) {
    return '<select data-k="open"><option value="same"' + (val !== 'new' ? ' selected' : '') + '>Same browser tab</option>' +
           '<option value="new"' + (val === 'new' ? ' selected' : '') + '>New browser tab</option></select>';
  }

  function pageLabel(page){return Array.from(page?.title||'').slice(0,24).join('');}
  function switchField(label,key,value) {
    return '<label class="gp-row-switch"><span>'+label+'</span><span class="gui-switch"><input type="checkbox" data-k="'+key+'"'+(value?' checked':'')+'><span aria-hidden="true"></span></span></label>';
  }
  function rowSummary(item,server) {
    const title=server?item.name:item.label;
    const kind=server?'Server':({server:'Server',link:'Link',page:'Page',command:'Command'}[item.type]);
    const icon=server?'server':({server:'server',link:'external-link',page:'file-text-o',command:'terminal'}[item.type]);
    const detail=server?item.url:item.type==='link'?item.url:item.type==='server'?serverName(item.server):item.type==='page'?pages.get(item.pageId)?.path||item.pageId:'Runs as root';
    return '<i class="fa fa-'+icon+'" aria-hidden="true"></i><strong>'+esc(title||'New '+kind.toLowerCase()+(server?'':' tab'))+'</strong>'+
      (server?'':'<span class="cts-badge">'+kind+'</span>')+
      (server&&selfIds.includes(item.id)?'<span class="cts-badge">This server</span>':'')+
      (item.type==='server'&&selfIds.includes(item.server)?'<span class="cts-badge">Opens Dashboard</span>':'')+
      (!server&&item.show===false?'<span class="cts-badge">Hidden</span>':'')+
      (item.type==='page'&&item.pageId&&!pages.has(item.pageId)?'<span class="cts-badge">Unavailable here</span>':'')+
      (server&&cfg.tabs.some(t=>t.type==='server'&&t.server===item.id&&t.show!==false)?'<span class="cts-badge">Menu shortcut</span>':'')+
      (server&&item.wakeFirst?'<span class="cts-badge">Wake on open</span>':'')+
      '<span class="gp-row-detail">'+esc(detail||'')+'</span><i class="fa fa-chevron-down" aria-hidden="true"></i>';
  }
  function editorRow(item,i,server,fields) {
    const active=draft?.item.id===item.id,kind=server?'server':'tab';
    const actions=draft?.fresh?
      '<button type="button" data-entry-cancel>Cancel</button><button type="button" data-entry-save>'+(server?'Add server':'Create tab')+'</button>':
      '<button type="button" data-del="'+kind+'">Delete '+kind+'</button><button type="button" data-entry-revert>Revert</button><button type="button" data-entry-save>Save changes</button>';
    return '<div class="cts-row gp-editor cts-row-plain" data-i="'+i+'">'+
      '<details class="gp-entry" data-editor="'+esc(item.id)+'"'+(active?' open':'')+'><summary>'+rowSummary(item,server)+'</summary>'+
      (active?'<div class="cts-fields">'+fields+'</div><div class="gp-entry-actions">'+actions+'</div>':'')+'</details></div>';
  }
  function rows(list,renderRow){
    const active=draft?.list===list?draft:null;
    const first=active?.fresh?renderRow(active.item,-1):'';
    return first+cfg[list].map((item,i)=>item.id===active?.item.id?
      renderRow(active.item,i):editorRow(item,i,list==='servers','')).join('');
  }
  function tabRow(t,i){
    let f='';
    if(t.type==='server'){
      const opts=cfg.servers.map(s=>'<option value="'+esc(s.id)+'"'+(s.id===t.server?' selected':'')+'>'+esc(s.name)+'</option>').join('');
      f=field('Server','<select data-k="server">'+(t.server?'':'<option value="" selected disabled>Choose a server…</option>')+opts+'<option value="add">+ Add a new server</option></select>');
    }else if(t.type==='link'){
      f=field('Web address',input('url',t.url,' placeholder="https://example.com"'));
    }else if(t.type==='page'){
      f='<div class="gp-destination"><span>Unraid page</span><div data-page-picker></div></div>';
    }
    f+=field('Tab name',input('label',t.label,' maxlength="24"'));
    if(t.type!=='command')f+=field('Open in',openSelect(t.open));
    else{
      f+=field('Command','<textarea data-k="command" spellcheck="false" placeholder="virsh start &quot;Windows 11&quot;">'+esc(t.command)+'</textarea><small>Commands run as root. Only use commands you trust.</small>','cts-wide');
      f+='<details class="cts-wide gp-extra-options"><summary>Additional options</summary><div class="cts-fields">';
      f+=field('Countdown (seconds)','<input type="number" min="0" max="60" data-k="countdown" value="'+(t.countdown??5)+'"><small>Time to cancel before running. Set to 0 to run immediately.</small>');
      f+=field('Open afterwards (optional)',input('then',t.then,' placeholder="/VMs or https://example.com"'))+'</div></details>';
    }
    return editorRow(t,i,false,f);
  }
  function renderTabs(){
    $('#cts-tab-list').html(rows('tabs',tabRow)||'<p class="cts-help">Choose a shortcut above to get started.</p>');
    const picker=document.querySelector('[data-page-picker]');
    if(picker){
      const current=draft;
      window.gpPagePicker(picker,[...pages.values()],current.item.pageId,id=>{
        if(current!==draft||savingEntry||confirming||!pages.has(id))return;
        const t=current.item,before=pages.get(t.pageId),page=pages.get(id);
        if(!t.label||t.label===pageLabel(before))t.label=pageLabel(page);
        if(!t.icon||t.icon===before?.icon)t.icon=page.icon;
        t.pageId=id;
        const row=$(picker).closest('.cts-row');row.find('[data-k=label]').val(t.label);
        row.find('.gp-entry > summary').html(rowSummary(t,false));dirty();
      });
    }
    renderBar();
  }

  /* ---------- the whole menu bar ---------- */

  // The bar as it will look: every tab Unraid shows, plus ours, in the saved
  // order; tabs not in the saved order keep Unraid's place.
  function barList() {
    var ours = cfg.tabs.filter(function (t) { return t.type!=='page'||pages.has(t.pageId); }).map(function (t) { return {name: 'CTS_' + t.id, label: t.label, ours: true, id:t.id, dashboard:t.type==='server'&&selfIds.includes(t.server)}; });
    var known = {}, list = [];
    menu.forEach(function (m) { if (!m.ours) { known[m.name] = m; list.push(m); } });
    // Ours sit at the end of Unraid's order unless placed.
    list = list.concat(ours);
    ours.forEach(function (o) { known[o.name] = o; });
    cfg.bar.order.forEach(function (n) { if (isDivider(n)) known[n] = {name: n, label: '', divider: true}; });
    var order = cfg.bar.order.filter(function (n) { return known[n]; });
    var placed = {}; order.forEach(function (n) { placed[n] = true; });
    var result = order.map(function (n) { return known[n]; });
    // Same rule as cts_apply_bar(): an unplaced tab follows the tab before it
    // in Unraid's order.
    var last = null;
    list.forEach(function (m) {
      if (!placed[m.name]) {
        var at = last === null ? 0 : result.findIndex(function (r) { return r.name === last; }) + 1;
        result.splice(at, 0, m);
      }
      last = m.name;
    });
    return result;
  }

  function isDivider(n) { return /^CTS_div\d{1,2}$/.test(n); }

  /* ---------- icons on the right ---------- */

  // Same placing rule as cts_apply_icons(): saved order first, any icon not
  // in it follows the icon before it in Unraid's order.
  function iconList() {
    var known = {}, ord = cfg.bar.icons.order;
    iconsSeen.forEach(function (m) { known[m.name] = m; });
    ord.forEach(function (n) { if (isDivider(n)) known[n] = {name: n, label: '', divider: true}; });
    var result = ord.filter(function (n) { return known[n]; }).map(function (n) { return known[n]; });
    var placed = {}; result.forEach(function (m) { placed[m.name] = true; });
    var last = null;
    iconsSeen.forEach(function (m) {
      if (!placed[m.name]) {
        var at = last === null ? 0 : result.findIndex(function (r) { return r.name === last; }) + 1;
        result.splice(at, 0, m);
      }
      last = m.name;
    });
    return result;
  }

  function iconGlyph(icon) {
    if (!icon) return '';
    if (/^icon-/.test(icon)) return '<i class="' + esc(icon) + '"></i>';
    return '<i class="fa ' + esc(/^fa-/.test(icon) ? icon : 'fa-' + icon) + '"></i>';
  }

  function renderIcons() {
    if (!iconsSeen.length) { $('#cts-icon-list').html('<p class="cts-help">Open any other page once, then come back.</p>'); return; }
    var list = iconList(), hidden = cfg.bar.icons.hidden;
    $('#cts-icon-list').html(list.map(function (m, i) {
      var off = !m.divider && hidden.indexOf(m.name) >= 0;
      var show = m.divider ? '<a href="#" class="cts-bar-del" data-icon-del="' + esc(m.name) + '">Remove</a>'
        : '<label class="cts-bar-show"><input type="checkbox" data-icon-show="' + esc(m.name) + '"' + (off ? '' : ' checked') + '> Show</label>';
      var label = m.divider ? '<span class="cts-bar-divider"></span>' : '<span class="cts-icon-glyph">' + iconGlyph(m.icon) + '</span> ' + esc(m.label);
      return '<div class="cts-bar-row' + (off ? ' cts-off' : '') + (m.divider ? ' cts-bar-div' : '') + '" data-name="' + esc(m.name) + '">' +
        '<span class="cts-grip"><i class="fa fa-bars"></i></span><span class="cts-bar-label cts-icon-label">' + label + '</span>' + show +
        '<span class="cts-move"><button type="button" data-icon-move="-1" title="Move left"' + (i === 0 ? ' disabled' : '') + '><i class="fa fa-arrow-up"></i></button>' +
        '<button type="button" data-icon-move="1" title="Move right"' + (i === list.length - 1 ? ' disabled' : '') + '><i class="fa fa-arrow-down"></i></button></span></div>';
    }).join(''));
  }

  function bindIcons() {
    var sel = '#cts-icon-list';
    function setOrder(names) { cfg.bar.icons.order = names; renderIcons(); dirty(); }
    function names() { return iconList().map(function (m) { return m.name; }); }
    $(sel).on('click', '[data-icon-move]', function () {
      var n = names(), name = $(this).closest('.cts-bar-row').data('name'), dir = +$(this).data('icon-move');
      var i = n.indexOf(name), j = i + dir;
      if (j < 0 || j >= n.length) return;
      n[i] = n[j]; n[j] = name; setOrder(n);
      $(sel).children().eq(j).find('[data-icon-move="' + dir + '"]:not(:disabled)').focus();
    });
    $(sel).on('change', '[data-icon-show]', function () {
      var nm = $(this).data('icon-show'), h = cfg.bar.icons.hidden.filter(function (x) { return x !== nm; });
      if (!this.checked) h.push(nm);
      cfg.bar.icons.hidden = h;
      $(this).closest('.cts-bar-row').toggleClass('cts-off', !this.checked);
      dirty();
    });
    $(sel).on('click', '[data-icon-del]', function (e) {
      e.preventDefault(); var nm = $(this).data('icon-del');
      setOrder(names().filter(function (x) { return x !== nm; }));
    });
    $(sel).sortable({handle: '.cts-grip', items: '> .cts-bar-row', placeholder: 'cts-placeholder cts-placeholder-small', tolerance: 'pointer',
      update: function () { setOrder($(sel).children('.cts-bar-row').map(function () { return $(this).data('name'); }).get()); }});
    $('#cts-icon-divider').on('click', function () {
      var n = names(), used = n.filter(isDivider), k = 1;
      while (used.indexOf('CTS_div' + k) >= 0) k++;
      if (used.length >= 5) { msg('Five dividers is the most the icons can hold.', 'warn'); return; }
      // Start it in the middle; Logout and Terminal are usually there.
      n.splice(Math.ceil(n.length / 2), 0, 'CTS_div' + k);
      setOrder(n);
    });
    $('#cts-icon-reset').on('click', function () { cfg.bar.icons = {order: [], hidden: []}; renderIcons(); dirty(); });
    $('input[name="cts-spacing"]').on('change', function () { cfg.bar.spacing = this.value; dirty(); });
    $('#cts-docker-filter').on('change', function () { cfg.bar.dockerFilter = this.checked; dirty(); });
    $('#cts-vm-filter').on('change', function () { cfg.bar.vmFilter = this.checked; dirty(); });
    $('#cts-shares-filter').on('change', function () { cfg.bar.sharesFilter = this.checked; dirty(); });
    $('#cts-plugins-filter').on('change', function () { cfg.bar.pluginsFilter = this.checked; dirty(); });
    $('#cts-shares-storage').on('change',function(){cfg.bar.sharesStorage=this.checked;dirty();});
    $('#cts-server-storage').on('change',function(){cfg.bar.serverStorage=this.checked;dirty();});
    $('#cts-management-enabled').on('change', function () { cfg.bar.management = this.checked; renderBar(); dirty(); });
    $('#cts-docker-usage').on('change', function () { cfg.bar.dockerUsage = this.checked; dirty(); });
  }

  function addDivider() {
    var names = barList().map(function (m) { return m.name; });
    var used = names.filter(isDivider), k = 1;
    while (used.indexOf('CTS_div' + k) >= 0) k++;
    if (k > 10) { msg('Ten dividers is the most the bar can hold.', 'warn'); return; }
    // Start it after the last of your own tabs, which is usually where a
    // divider is wanted; it can be moved from there.
    var at = names.length;
    for (var i = names.length - 1; i >= 0; i--) if (/^CTS_t/.test(names[i])) { at = i + 1; break; }
    names.splice(at, 0, 'CTS_div' + k);
    cfg.bar.order = names;
    renderBar(); dirty();
    var row = $('#cts-bar-list').children().eq(at);
    row.addClass('cts-moved'); setTimeout(function () { row.removeClass('cts-moved'); }, 900);
  }

  function combined(name){return cfg.bar.management&&['Settings','Tools'].includes(name);}
  function adjacent(list,i,dir){
    let j=i+dir;
    while(j>=0&&j<list.length&&combined(list[j].name))j+=dir;
    return j;
  }
  function renderBar() {
    if (!menu.length&&!cfg.tabs.length) {
      $('#cts-bar-list').html('<p class="cts-help">Open any other page once, then come back: the menu bar is read from the last page you loaded.</p>');
      return;
    }
    var list = barList(), hidden = cfg.bar.hidden;
    var h = list.map(function (m, i) {
      var merged = combined(m.name);
      var off = m.ours?cfg.tabVisibility[m.id]===false:!merged&&!m.divider&&hidden.includes(m.name);
      var locked = always.indexOf(m.name) >= 0 || m.name === 'CTSManagement';
      var show = m.divider ? '<a href="#" class="cts-bar-del" data-bar-del="' + esc(m.name) + '">Remove</a>'
        : merged ? '<span class="cts-bar-note">In Management</span>'
        : locked ? '<span class="cts-bar-note">Required</span>'
        : '<label class="cts-bar-show"><input type="checkbox" data-bar-show="' + esc(m.name) + '"' + (off ? '' : ' checked') + '> Show</label>';
      var label = m.divider ? '<span class="cts-bar-divider"></span>' : esc(m.label)+(m.ours?' <small class="cts-badge">'+(m.dashboard?'Custom · Dashboard':'Custom')+'</small>':'');
      return '<div class="cts-bar-row' + (off ? ' cts-off' : '') + (merged ? ' cts-merged' : '') + (m.ours ? ' cts-bar-ours' : '') + (m.divider ? ' cts-bar-div' : '') + '" data-name="' + esc(m.name) + '">' +
        (merged?'<span aria-hidden="true"></span>':'<span class="cts-grip"><i class="fa fa-bars"></i></span>') +
        '<span class="cts-bar-label">' + label + '</span>' + show +
        '<span class="cts-move">' +
        '<button type="button" data-bar-move="-1" title="Move left"' + (merged || adjacent(list,i,-1)<0 ? ' disabled' : '') + '><i class="fa fa-arrow-up"></i></button>' +
        '<button type="button" data-bar-move="1" title="Move right"' + (merged || adjacent(list,i,1)>=list.length ? ' disabled' : '') + '><i class="fa fa-arrow-down"></i></button></span></div>';
    }).join('');
    $('#cts-bar-list').html(h);
    $('input[name="cts-spacing"][value="' + (cfg.bar.spacing || 'normal') + '"]').prop('checked', true);
    $('#cts-docker-filter').prop('checked', !!cfg.bar.dockerFilter);
    $('#cts-vm-filter').prop('checked', !!cfg.bar.vmFilter);
    $('#cts-shares-filter').prop('checked', !!cfg.bar.sharesFilter);
    $('#cts-plugins-filter').prop('checked', !!cfg.bar.pluginsFilter);
    $('#cts-management-enabled').prop('checked', !!cfg.bar.management);
    renderIcons();
    renderQuickPick();
  }

  function bindBar() {
    var sel = '#cts-bar-list';
    function setOrder(names) { cfg.bar.order = names; renderBar(); dirty(); }
    $(sel).on('click', '[data-bar-move]', function () {
      const list=barList(), names=list.map(m=>m.name);
      const name=$(this).closest('.cts-bar-row').attr('data-name'),dir=+$(this).data('bar-move');
      const i=names.indexOf(name),j=adjacent(list,i,dir);
      if(combined(name)||i<0||j<0||j>=names.length)return;
      names[i] = names[j]; names[j] = name;
      setOrder(names);
      $(sel).children().eq(j).find('[data-bar-move="' + dir + '"]:not(:disabled)').focus();
    });
    $(sel).on('change', '[data-bar-show]', function () {
      var n = $(this).data('bar-show'), h = cfg.bar.hidden.filter(function (x) { return x !== n; });
      const tab=cfg.tabs.find(t=>'CTS_'+t.id===n);
      if(tab)cfg.tabVisibility[tab.id]=this.checked;
      else{if(!this.checked)h.push(n);cfg.bar.hidden=h;}
      $(this).closest('.cts-bar-row').toggleClass('cts-off', !this.checked);
      dirty();
    });
    $(sel).sortable({handle: '.cts-grip', items: '> .cts-bar-row:not(.cts-merged)', placeholder: 'cts-placeholder cts-placeholder-small', tolerance: 'pointer',
      update: function () {
        const movable=$(sel).children('.cts-bar-row:not(.cts-merged)').map(function(){return this.dataset.name;}).get();
        let index=0;
        setOrder(barList().map(m=>combined(m.name)?m.name:movable[index++]));
      }});
    $(sel).on('click', '[data-bar-del]', function (e) {
      e.preventDefault();
      var n = $(this).data('bar-del');
      setOrder(barList().map(function (m) { return m.name; }).filter(function (x) { return x !== n; }));
    });
    $('#cts-bar-divider').on('click', addDivider);
    $('#cts-bar-reset').on('click', function () { cfg.bar.order = []; cfg.bar.hidden = []; renderBar(); dirty(); });
    $('#cts-mark-self').on('change', function () { cfg.bar.markSelf = this.checked; dirty(); });
    $('#cts-status').on('change', function () { cfg.bar.status = this.checked; $('#cts-down-opts').toggle(this.checked); dirty(); });
    $('input[name="cts-down"]').on('change', function () { cfg.bar.downStyle = this.value; dirty(); });
    $('#cts').on('change', '[data-quick]', function () {
      var menu = $(this).data('quick'), n = this.value, list = (cfg.bar.quick[menu] || []).filter(function (x) { return x !== n; });
      if (this.checked) list.push(n);
      if (list.length) cfg.bar.quick[menu] = list; else delete cfg.bar.quick[menu];
      updateFavouriteCount(menu);
      dirty();
    });
  }

  // Favourite pickers, filled once from what this server has.
  var quickAll = null,quickLoading=false;
  function updateFavouriteCount(menu){
    const count=(cfg.bar.quick[menu]||[]).length;
    $('#cts-quick-'+menu).closest('details').children('summary').text('Choose favourite '+(menu==='Docker'?'containers':'VMs')+' ('+count+' selected)');
  }
  // Keep the search outside the scrolling list. Filtering never changes the
  // chosen names, including favourites no longer in the current inventory.
  function quickSearch(box,menu,query){
    const grid=box.querySelector('.cts-quick-group'),rows=[...grid.children];
    grid.id='gp-favourite-list-'+menu;
    const bar=document.createElement('div'),search=document.createElement('input'),count=document.createElement('span');
    bar.className='gp-favourite-search';
    search.type='search';search.autocomplete='off';search.value=query;
    search.placeholder=menu==='Docker'?'Search containers':'Search VMs';
    search.setAttribute('aria-label',search.placeholder);search.setAttribute('aria-controls',grid.id);
    count.setAttribute('role','status');
    function filter(){
      const term=search.value.trim().toLowerCase();let shown=0;
      for(const row of rows){
        row.hidden=!row.querySelector('input').value.toLowerCase().includes(term);
        if(!row.hidden)shown++;
      }
      count.textContent=shown+' of '+rows.length;
      grid.scrollTop=0;
    }
    search.oninput=filter;
    search.onkeydown=e=>{
      if(e.key==='Escape'&&search.value){e.preventDefault();search.value='';filter();}
      if(e.key==='Enter')e.preventDefault();
    };
    const icon=document.createElement('i');icon.className='fa fa-search';icon.setAttribute('aria-hidden','true');
    bar.append(icon,search,count);box.prepend(bar);filter();
  }
  function renderQuickPick() {
    $('#cts-mark-self').prop('checked', cfg.bar.markSelf !== false);
    $('#cts-status').prop('checked', cfg.bar.status !== false);
    $('#cts-down-opts').toggle(cfg.bar.status !== false);
    $('input[name="cts-down"][value="' + (cfg.bar.downStyle || 'smart') + '"]').prop('checked', true);
    if (!quickAll) {
      ['Docker','VMs'].forEach(updateFavouriteCount);
      if(quickLoading||!$('.gui-favourites[open]').length)return;
      quickLoading=true;
      $('#cts-quick-Docker, #cts-quick-VMs').html('<p class="cts-help"><i class="fa fa-circle-o-notch fa-spin"></i> Loading containers and VMs\u2026</p>');
      post({action: 'quickall'}).done(function (r) { quickLoading=false;quickAll = r; renderQuickPick(); })
        .fail(function () { quickLoading=false;$('#cts-quick-Docker, #cts-quick-VMs').html('<p class="cts-help">Couldn\u2019t list containers and VMs.</p>'); });
      return;
    }
    var h = '';
    [['Docker', 'Containers'], ['VMs', 'VMs']].forEach(function (pair) {
      var h = '';
      var menu = pair[0], have = quickAll[menu] || [], picked = cfg.bar.quick[menu] || [];
      // Favourites that no longer exist stay listed so they can be unticked.
      var names = have.slice(); picked.forEach(function (n) { if (names.indexOf(n) < 0) names.push(n); });
      h += '<div class="cts-quick-group">';
      if (!names.length) h += '<p class="cts-help">' + (menu === 'VMs' ? 'No VMs, or the VM service is off.' : 'No containers, or Docker is off.') + '</p>';
      names.forEach(function (n) {
        h += '<label><input type="checkbox" data-quick="' + menu + '" value="' + esc(n) + '"' + (picked.indexOf(n) >= 0 ? ' checked' : '') + '> ' + esc(n) +
             (have.indexOf(n) < 0 ? ' <small>(not found)</small>' : '') + '</label>';
      });
      h += '</div>';
      const box=document.getElementById('cts-quick-'+menu);
      if(box){
        const query=box.querySelector('.gp-favourite-search input')?.value||'';
        $(box).html(h);
        if(names.length>=8)quickSearch(box,menu,query);
      }
      updateFavouriteCount(menu);
    });
  }

  /* ---------- Servers ---------- */

  function addressHost(value){
    try{return new URL(withScheme(value)).hostname;}catch(_){return '';}
  }
  function serverRow(s,i){
    let f=field('Server address',input('url',s.url,' placeholder="IP address, hostname or web address"'));
    f+=field('Server name',input('name',s.name,' maxlength="40"'));
    if(draft.fresh&&!draft.parent){
      f+=switchField('Add a menu shortcut','shortcut',draft.shortcut!==false).replace('data-k="shortcut"','data-shortcut');
      f+=field('Open in',openSelect(draft.open||'same').replace('data-k="open"','data-server-open'),'gp-shortcut-mode');
    }
    const local=draft.local||selfIds.includes(s.id);
    f+=switchField(local?'Wake from other servers':'Wake server if asleep','wakeFirst',s.wakeFirst);
    if(local)f+='<small class="cts-wide">On this server the shortcut opens Dashboard. Check the address before sharing it. Wake applies only when connecting from another server.</small>';
    f+='<div class="gp-wake-help"'+(s.wakeFirst?'':' hidden')+'>'+field('MAC address',input('mac',s.mac,' placeholder="aa:bb:cc:dd:ee:ff"'))+
      '<button type="button" data-detect-mac>Detect MAC address</button><small role="status">Use the other server’s local IPv4 address. If detection fails, enter the MAC address manually.</small></div>';
    if(draft.local)f+='<small class="cts-wide">'+(draft.adapter?'MAC address filled from '+esc(draft.adapter)+'. Check Wake-on-LAN support before enabling wake.':'No single physical adapter identified. Enter the MAC manually if you enable wake.')+'</small>';
    if(s.wakeVia||s.sshHost){
      f+='<details class="cts-wide gp-extra-options"><summary>Existing connection overrides</summary><div class="cts-fields">';
      if(s.wakeVia)f+=field('Wake-on-LAN relay',input('wakeVia',s.wakeVia));
      if(s.sshHost)f+=field('SSH host for sync',input('sshHost',s.sshHost));
      f+='</div></details>';
    }
    return editorRow(s,i,true,f);
  }
  function renderServers(){
    $('#cts-server-list').html(rows('servers',serverRow));
    const own=cfg.tabs.filter(t=>t.type==='server'&&selfIds.includes(t.server));
    $('#gp-add-self').prop('hidden',!!own.length).text(selfIds.length?'+ Add Dashboard shortcut':'+ Add this server');
    $('#gp-self-tip').text(own.length?(own.some(t=>t.show!==false)?'Click this server’s name to open Dashboard. You can hide the standard Dashboard tab under Menu bar.':'Your Dashboard shortcut is hidden. Show it under Menu bar.'):'Add this server to use its name as a Dashboard shortcut. You can then hide the standard Dashboard tab under Menu bar.');
    $('#gp-server-intro').prop('hidden',!!cfg.servers.length||draft?.list==='servers');
    $('#gp-server-appearance').prop('hidden',!cfg.servers.length);
    $('.gp-shortcut-mode').prop('hidden',draft?.shortcut===false);
  }
  async function detectMac(button){
    if(!draft||draft.list!=='servers'||draft.detecting||savingEntry)return;
    const current=draft,url=current.item.url,previous=current.item.mac,ip=addressHost(url);
    const note=button.parentNode.querySelector('small[role=status]');
    if(!/^(?:10\.|192\.168\.|172\.(?:1[6-9]|2[0-9]|3[01])\.)/.test(ip)||!/^\d+\.\d+\.\d+\.\d+$/.test(ip)){
      note.textContent='Enter the server’s local IPv4 address to detect its MAC address or type the MAC address yourself.';return;
    }
    current.detecting=true;updateActions();note.textContent='Checking local network information…';
    const valid=()=>current===draft&&button.isConnected&&current.item.url===url&&current.item.mac===previous&&current.item.wakeFirst&&!savingEntry;
    try{
      const r=await post({action:'detectMac',key:await macKey(ip)});
      if(!valid())return;
      if(!r.mac){note.textContent='No recent match. Check the server is on the same network, or enter its MAC address manually.';return;}
      if(previous&&previous!==r.mac&&!await window.gpConfirm({title:'Replace MAC address?',message:'Use '+r.mac+' instead of '+previous+'?',confirmLabel:'Replace address'})){
        note.textContent='Original MAC address kept.';return;
      }
      if(!valid())return;
      current.item.mac=r.mac;$(button).closest('.gp-entry').find('[data-k=mac]').val(r.mac);dirty();
      note.textContent='Detected. Check this is the adapter configured for Wake-on-LAN.';
    }catch(_){if(valid())note.textContent='Could not detect a MAC address. Enter it manually.';}
    finally{current.detecting=false;if(current===draft)updateActions();}
  }

  function storagePrefs(){return Object.assign({explore:true,media:true,filesystem:true,percentage:true,free:true,selectors:false,shares:false},cfg.storageInfo||{});}
  function storageControls(){
    const opts=storagePrefs();
    $('[data-storage-info="free"]').prop('disabled',!opts.selectors);
    const parts=[opts.media&&'NVMe',opts.filesystem&&'ZFS',opts.percentage&&'42% used'].filter(Boolean);
    $('.gp-storage-card').each(function(){
      const explore=this.dataset.storageView==='explore';
      const enabled=explore?opts.explore:opts.selectors||opts.shares;
      const sample=parts.slice();
      if(!explore&&opts.selectors&&opts.free)sample.push('580 GB free');
      if(explore)sample.push('2 devices');
      this.querySelector('fieldset').disabled=!enabled;
      this.querySelector('.gp-storage-example').textContent=!enabled?
        (explore?'Turn on disk and pool details to see them in Explore.':'Turn on the Shares table or storage menus to show details.'):
        (sample.length?'Example · Cache — '+sample.join(' · '):'Choose a detail below to show storage labels.');
    });
  }
  function networkControls(){
    const detect=!!cfg.networkTools?.detect;
    $('#gp-check-networks').prop('disabled',!detect||!saved||!JSON.parse(saved).networkTools?.detect||window.gpMasterEnabled===false);
  }
  function explorePrefs(){return Object.assign({tab:false,icon:false,shortcut:false,cards:true,storage:true,tags:true,saved:true},cfg.explore||{});}
  function renderTagLayout(){
    const on=cfg.dockerTagPosition!=='off';
    $('#gp-tag-position').prop('checked',on);
    $('#gp-tag-layout').prop('hidden',!on);
    const mode=on&&cfg.dockerTagPosition!=='normal'?'compact':'normal';
    $('input[name=gp-tag-layout][value='+mode+']').prop('checked',true);
  }
  function renderPreferences() {
    renderTagLayout();
    $('[data-gp-network]').each(function(){this.checked=!!cfg.networkTools?.[this.dataset.gpNetwork];});
    networkControls();
    $('[data-gp-toolbar]').each(function(){this.checked=cfg.toolbar?.[this.dataset.gpToolbar]??(this.dataset.gpToolbar==='toggle');});
    $('#gp-theme-options').prop('hidden',!cfg.toolbar?.theme);
    var storage=storagePrefs();
    $('[data-storage-info]').each(function(){this.checked=storage[this.dataset.storageInfo];});
    storageControls();
    var prefs=explorePrefs();
    $('[data-explore]').each(function(){this.checked=prefs[this.dataset.explore];});
    $('#gp-explore-hidden').prop('hidden',!cfg.bar.hidden?.includes('GPExplore'));
    renderFeatures();
  }
  function render(){renderPreferences();renderTabs();renderServers();dirty();if(window.ctsShareRender)window.ctsShareRender();}

  let pinSaving=0;
  function bindPinCards(){
    document.querySelectorAll('[data-pin-card]').forEach(card=>{
      const scope=card.dataset.pinCard,toggle=card.querySelector('[data-pin-enabled]'),choose=card.querySelector('[data-pin-choose]');
      const preview=card.querySelector('.gp-pin-preview'),note=card.querySelector('[role=status]');
      let data=JSON.parse(card.dataset.pinState),saving=false;
      function open(){document.dispatchEvent(new CustomEvent('gp-pins-open',{detail:{scope}}));}
      function paint(){
        recPins.set(scope,data);preview.replaceChildren();toggle.disabled=!data||saving;choose.disabled=saving;
        if(!data){note.textContent='Couldn’t read tags. Open Quick filters to retry.';return;}
        toggle.checked=data.enabled;
        const examples={docker:['Media','Backup'],vms:['Work','Testing'],shares:['Photos','Backup'],plugins:['Storage','Monitoring']};
        const sample=!data.selected.length;
        const tags=sample?examples[scope].map((name,i)=>({name,color:i?'orange':'purple'})):data.selected;
        const caption=document.createElement('small');caption.textContent=sample?'Example':data.enabled?'Preview':'Saved selection';preview.append(caption);
        function chip(name,color){
          const span=document.createElement('span');span.textContent=name;
          if(color){const dot=document.createElement('i');dot.className='gp-tag-swatch';dot.dataset.color=color;span.prepend(dot);}
          preview.append(span);
        }
        chip('All');for(const tag of tags.slice(0,6))chip(tag.name,tag.color);
        if(tags.length>6)chip('+'+(tags.length-6));chip('Untagged','neutral');
        if(!saving)note.textContent=sample?(data.count?'Choose the tags you’d like to use.':'Create or import tags to get started.'):'';
      }
      function setEnabled(enabled,bulk){
        if(!data||saving||window.gpPinsDirty?.(scope)){
          paint();if(window.gpPinsDirty?.(scope))note.textContent='Save or revert your changes in Quick filters first.';return;
        }
        if(enabled===data.enabled)return;
        const previousRevision=data.revision;
        const tabs=card.closest('section').querySelector('.ctt-tabs');if(tabs)tabs.inert=true;
        saving=true;pinSaving++;choose.disabled=toggle.disabled=true;toggle.checked=enabled;note.textContent='Saving…';renderFeatures();
        post({action:'dockertagschange',scope,operation:'pinVisibility',payload:JSON.stringify({revision:previousRevision,enabled})})
          .done(result=>{
            data=result;saving=false;paint();renderFeatures();
            document.dispatchEvent(new CustomEvent('gp-pins-enabled',{detail:{scope,enabled,revision:data.revision,previousRevision}}));
            if(!bulk&&enabled&&!data.selected.length&&activePane===scope)open();
          }).fail(x=>{saving=false;paint();renderFeatures();note.textContent=x.responseJSON?.error||'Couldn’t save quick filters. Reload and try again.';})
          .always(()=>{if(tabs)tabs.inert=false;pinSaving--;recRender();dirty();refreshMenu();});
      }
      document.addEventListener('gp-rec-pins',e=>{if(e.detail.scope===scope){data=e.detail.state;paint();renderFeatures();}});
      document.addEventListener('gp-pins-saved',e=>{
        if(e.detail.scope!==scope)return;
        const state=e.detail.state,byId=new Map(state.tags.map(t=>[t.id,t]));
        data={revision:state.revision,enabled:!!state.settings.showPins,count:state.tags.length,selected:(state.settings.pins||[]).map(id=>byId.get(id)).filter(Boolean)};
        paint();renderFeatures();recRender();
      });
      toggle.onchange=()=>setEnabled(toggle.checked,false);choose.onclick=open;
      card.addEventListener('gp-pin-bulk',e=>setEnabled(e.detail,true));paint();
    });
  }
  var featureKeys={docker:['name','tags','port','state','network','autostart','updates','quick'],vms:['name','tags','state','autostart','hardware','graphics','quick'],shares:['name','tags','storage','export'],plugins:['name','tags','author','updates']};
  // Count only the switches in this group. Favourites, tags and independently
  // applied calculation policies are outside the General panel's scope.
  function bulkSwitches(page){
    const pane=page==='main'?'section[data-pane="main"]':page==='docker'?'#ctt-general':'#ctt-'+page+'-general';
    return $(pane).find('.gui-switch input[type=checkbox]').filter('[data-feature],[data-storage-info]:not([data-shared-detail]),[data-explore],[data-gp-network],[data-pin-enabled],#gp-tag-position,#cts-docker-usage,#cts-shares-storage,#cts-server-storage');
  }
  function renderFeatures(){
    if(!cfg.bar)return;
    $('#cts-docker-usage').prop('checked',!!cfg.bar.dockerUsage);
    $('#cts-server-storage').prop('checked',!!cfg.bar.serverStorage);
    $('#gp-array-meter-option').prop('hidden',!cfg.bar.serverStorage);
    $('#cts-shares-storage').prop('checked',!!cfg.bar.sharesStorage);
    $('[data-feature]').each(function(){var p=$(this).data('feature-page'),k=$(this).data('feature-key');this.checked=!!(cfg.bar.features&&cfg.bar.features[p]&&cfg.bar.features[p][k]);});
    $('[data-feature-count]').each(function(){
      const page=this.dataset.featureCount,controls=bulkSwitches(page);
      this.textContent=controls.filter(':checked').length+' of '+controls.length+(page==='main'?' options enabled':' General options enabled');
      $(this).siblings('[data-enable-page]').prop('disabled',!saved||controls.filter('[data-pin-enabled]:disabled').length>0);
    });
    ['Docker','VMs'].forEach(function(m){var p=m==='Docker'?'docker':'vms';$('#cts-quick-'+m).closest('details').toggle(!!(cfg.bar.features&&cfg.bar.features[p].quick));});
    var n=0;Object.keys(cfg.bar.features||{}).forEach(function(p){Object.values(cfg.bar.features[p]).forEach(function(v){if(v)n++;});});
    $('#cts-overview-enabled').text(n+' page features enabled');
  }
  function bindFeatures(){
    $('#cts').on('change','[data-feature]',function(){var p=$(this).data('feature-page'),k=$(this).data('feature-key');cfg.bar.features[p][k]=this.checked;renderFeatures();dirty();});
    $('#cts').on('click','[data-enable-page]',function(){var p=$(this).data('enable-page'),value=['true','1'].indexOf(String($(this).data('enable-value')))>=0;
      bulkSwitches(p).each(function(){
        if(this.checked===value)return;
        if(this.dataset.pinEnabled)this.closest('[data-pin-card]').dispatchEvent(new CustomEvent('gp-pin-bulk',{detail:value}));
        else $(this).prop('checked',value).trigger('change');
      });
      renderFeatures();
    });
    $('#cts-server-storage,#cts-shares-storage,#cts-docker-usage').on('change',renderFeatures);
    $('#cts-section-select').on('change',function(){showPane(this.value);});
  }

  /* ---------- editing ---------- */

  /* Entries are detached from cfg until the server accepts their patch. A server
     created from a tab temporarily parks that tab, including its unsaved name. */
  function entry(list,item,fresh=false){return {list,item:clone(item),original:clone(item),fresh};}
  function focusEntry(){
    const editor=$('.gp-entry[open]');
    editor.find(draft.list==='servers'||draft.item.type==='link'?'[data-k=url]':draft.item.type==='page'?'[data-page-search]':'[data-k=label]').focus();
  }
  function edit(next){
    draft=next;
    renderTabs();renderServers();dirty();
    if(draft){
      if(activePane!==draft.list)showPane(draft.list);
      focusEntry();
    }
  }
  function chooseServer(tab,id){
    if(!tab.label||tab.label===serverName(tab.server).slice(0,24))tab.label=serverName(id).slice(0,24);
    tab.server=id;
  }
  function finishEntry(success){
    const parent=draft.parent;
    if(success&&parent)chooseServer(parent.item,draft.item.id);
    edit(parent||null);
    if(!success)refreshMenu();
  }
  async function ask(options){
    confirming=true;updateActions();
    try{return await window.gpConfirm(options);}
    finally{confirming=false;updateActions();}
  }
  async function switchEntry(next){
    if(!saved||savingEntry||confirming)return;
    if(next?.fresh&&draft?.fresh&&next.list===draft.list&&next.item.type===draft.item.type&&!!next.local===!!draft.local){
      if(activePane!==draft.list)showPane(draft.list);
      focusEntry();return;
    }
    const loseParent=next&&changed(draft?.parent);
    if((changed(draft)||loseParent)&&!await ask({title:'Discard changes?',
      message:loseParent?'Discard the unfinished server and your changes to the tab?':'Your changes to this '+(draft.list==='tabs'?'tab':'server')+' will be lost.',
      confirmLabel:'Discard changes',cancelLabel:'Keep editing'}))return;
    if(!next){finishEntry(false);return;}
    if(next.fresh&&next.item.type==='server'&&!cfg.servers.length)addServer(next);
    else edit(next);
  }
  function addServer(parent){
    const next=entry('servers',{id:newId('s'),name:'',url:'',mac:'',wakeVia:'',wakeFirst:false,sshHost:''},true);
    if(parent){next.parent=parent;edit(next);}
    else switchEntry(next);
  }
  async function addSelf(){
    if(loadingSelf||!saved||inFlight||confirming)return;
    if(selfIds.length){
      const item={id:newId('t'),type:'server',label:'',icon:'server',show:true,open:'same'};
      chooseServer(item,selfIds[0]);const next=entry('tabs',item,true);next.local=true;
      return switchEntry(next);
    }
    if(draft?.local&&draft.list==='servers'){focusEntry();return;}
    const previous=draft;loadingSelf=true;updateActions();
    try{
      const info=await post({action:'localServer'});
      if(draft!==previous||activePane!=='servers'||savingEntry||!info.url)return;
      const next=entry('servers',{id:newId('s'),name:info.name,url:info.url,mac:info.mac||'',wakeVia:'',wakeFirst:false,sshHost:''},true);
      next.local=true;next.localHosts=info.hosts||[];next.adapter=info.adapter;await switchEntry(next);
    }catch(_){msg('Could not read the local address. Enter the server details manually.', 'err');}
    finally{loadingSelf=false;updateActions();}
  }
  function addTab(type){
    const t={id:newId('t'),type,label:'',icon:'',show:true};
    if(type!=='command')t.open='same';
    if(type==='server'){
      const used=new Set(cfg.tabs.filter(x=>x.type==='server').map(x=>x.server));
      const free=cfg.servers.find(s=>!used.has(s.id))||cfg.servers[0];
      chooseServer(t,free?.id||'');
    }
    if(type==='link')t.url='';
    if(type==='page')t.pageId='';
    if(type==='command')Object.assign(t,{command:'',countdown:5,then:''});
    switchEntry(entry('tabs',t,true));
  }
  async function saveEntry(remove){
    if(!draft||inFlight||confirming)return;
    const {list,item,original,fresh}=draft;
    const server=list==='servers',kind=server?'server':'tab';
    const linked=t=>server&&t.type==='server'&&t.server===item.id;
    const affected=cfg.tabs.filter(linked);
    if(remove){
      const title='Delete '+kind+' “'+(server?original.name:original.label)+'”?';
      const message=affected.length?'The following tabs will also be deleted:\n'+affected.map(t=>'• '+t.label).join('\n'):'This cannot be undone.';
      if(!await ask({title,message,confirmLabel:'Delete '+kind,cancelLabel:'Cancel'}))return;
      if(inFlight){feedback('Another save is in progress. Try deleting again when it finishes.',true);return;}
    }else if(problems(draft).length||(!fresh&&!changed(draft)))return;
    const patch={[list]:clone(cfg[list])};
    if(list==='tabs'&&!fresh)item.show=cfg.tabs.find(t=>t.id===item.id)?.show!==false;
    if(fresh)patch[list].push(item);
    else{
      const index=patch[list].findIndex(x=>x.id===item.id);
      if(index<0)return;
      if(remove)patch[list].splice(index,1);
      else patch[list][index]=item;
    }
    if(server&&fresh&&!draft.parent&&draft.shortcut!==false){
      patch.tabs=[...cfg.tabs,{id:newId('t'),type:'server',server:item.id,label:Array.from(item.name.trim()).slice(0,24).join(''),open:draft.open||'same',show:true,icon:'server'}];
    }
    if(affected.length){
      if(remove)patch.tabs=cfg.tabs.filter(t=>!linked(t));
      else if(item.name!==original.name){
        const tabs=cfg.tabs.map(t=>linked(t)&&t.label===original.name.slice(0,24)?{...t,label:item.name.slice(0,24)}:t);
        if(!equal(tabs,cfg.tabs))patch.tabs=tabs;
      }
    }
    saveScope('entries',patch);
  }
  function bindList(sel,list){
    $(sel).on('click','.gp-entry > summary',function(e){
      e.preventDefault();
      const index=+$(this).closest('.cts-row').data('i');
      switchEntry(this.parentNode.open?null:entry(list,cfg[list][index]));
    }).on('click','[data-entry-save]',()=>saveEntry(false))
      .on('click','[data-del]',()=>saveEntry(true))
      .on('click','[data-entry-cancel]',()=>switchEntry(null))
      .on('click','[data-entry-revert]',()=>switchEntry(entry(list,draft.original)));
    $(sel).on('click','[data-detect-mac]',function(){detectMac(this);})
      .on('change','[data-shortcut]',function(){draft.shortcut=this.checked;$('.gp-shortcut-mode').prop('hidden',!this.checked);dirty();})
      .on('change','[data-server-open]',function(){draft.open=this.value;dirty();});
    $(sel).on('input change','[data-k]',function(e){
      if(!draft||savingEntry||confirming)return;
      const k=this.dataset.k,item=draft.item,row=$(this).closest('.cts-row');
      if(k==='server'){
        if(this.value==='add'){addServer(draft);return;}
        chooseServer(item,this.value);
        row.find('[data-k="label"]').val(item.label);
      }else{
        if(e.type==='change'&&(k==='url'||k==='then'))this.value=withScheme(this.value);
        item[k]=this.type==='checkbox'?this.checked:this.type==='number'?this.valueAsNumber:this.value;
        if(k==='url'){
          const key=list==='servers'?'name':'label';
          if(e.type==='change'&&(!item[key]||draft.suggested===item[key])){
            const host=addressHost(item.url);
            draft.suggested=host.replace(/^www\./,'').slice(0,list==='servers'?40:24);
            item[key]=draft.suggested;row.find('[data-k='+key+']').val(item[key]);
          }
          if(list==='servers')row.find('.gp-wake-help small[role=status]').text(item.mac?'Address changed. Check the MAC address before saving.':'Use a local IPv4 address or enter the MAC address manually.');
        }
      }
      row.find('.gp-entry > summary').html(rowSummary(item,list==='servers'));
      if(k==='wakeFirst'){row.find('.gp-wake-help').prop('hidden',!item.wakeFirst);if(!item.wakeFirst&&!isMac(item.mac)){item.mac=draft.original.mac||'';row.find('[data-k=mac]').val(item.mac);}}
      dirty();
    });
  }

  /* ---------- load and save ---------- */

  function load() {
    return post({action: 'config'}).done(function (r) {
      pages=new Map(Object.values(r.pages||{}).map(page=>[page.id,page]));
      $('#gp-master').prop('disabled',false);
      cfg = r.config; selfIds = r.self || []; menu = r.menu || []; always = r.always || []; iconsSeen = (r.icons || []).filter(function(icon){return icon.name!=='GPToggle';});
      revision=r.revision||'';normalise(cfg);saved=JSON.stringify(cfg);readUndo();recRender();
      render();
      try{
        const state=JSON.parse(sessionStorage.getItem('gp-menu-scroll'));
        sessionStorage.removeItem('gp-menu-scroll');
        if(state?.pane===activePane&&Date.now()-state.at<15000)requestAnimationFrame(()=>window.scrollTo(0,state.y));
      }catch(_){}
    }).fail(function () { msg('The settings could not be loaded. Reload the page.', 'err'); });
  }

  function apply(){
    if(activePane==='bar')saveScope('layout');
  }
  function revert(){
    if(activePane!=='bar'||inFlight||!saved)return;
    const base=JSON.parse(saved);
    for(const key of scopes.layout)writePath(cfg,key,readPath(base,key));
    renderPreferences();renderBar();dirty();msg('');
    if(!Object.keys(diff('preferences',base)).length)feedback('');
    refreshMenu();
  }

  /* ---------- page ---------- */

  const sections=['explore','banners','overview','main','docker','vms','shares','plugins','about','bar','tabs','servers','share'];
  let currentGuide='';
  function showPane(route,fromHistory=false,focus=false) {
    const previous=currentGuide;
    const guide=route.startsWith('overview/')?route.slice(9):'';
    const article=guide&&Array.from(document.querySelectorAll('#cts [data-guide]')).find(n=>n.dataset.guide===guide);
    currentGuide=article?guide:'';
    const p=route==='storage'?'shares':sections.includes(route)?route:'overview';
    const hash='#'+(currentGuide?'overview/'+currentGuide:p);
    if(location.hash!==hash){
      if(fromHistory)history.replaceState(history.state,'',hash);
      else location.hash=hash;
    }
    $('#gp-guide-index').prop('hidden',!!article);
    $('#cts [data-guide]').each(function(){this.hidden=this!==article;});
    $('#gp-off-note').prop('hidden',window.gpMasterEnabled!==false||p==='overview');
    if(p==='banners')window.guiBannersSettings?.init();
    activePane=p;$('.gui-savebar').prop('hidden',true);dirty();
    $('#cts-section-select').val(p);
    $('.cts-tabs-nav a').removeClass('active').removeAttr('aria-current').filter('[data-pane="' + p + '"]').addClass('active').attr('aria-current','page');
    const pane=$('#cts section[data-pane]').hide().filter('[data-pane="' + p + '"]').show();
    if(focus){
      const target=article?article.querySelector('h2'):p==='overview'&&previous?
        document.querySelector('#gp-guide-index [data-guide-link="'+previous+'"]'):pane.find('h2')[0];
      if(target){
        if(target.tagName==='H2')target.tabIndex=-1;
        target.focus({preventScroll:true});
        (article||target).scrollIntoView({block:article?'start':'nearest'});
      }
    }
  }

  window.ctsSettings = {
    get: function () { return cfg; },
    set: function (c) { cfg = c; render(); },
    pending, revision:()=>revision, saved: function () { return saved; },
    post: post, esc: esc, msg: msg, reload: load, selfIds: function () { return selfIds; }
  };

  $(function () {
    $('#gp-guide-index [data-guide-link]').each(function(){
      const key=this.dataset.guideLink;
      const title=$('#cts section[data-pane="'+key+'"] > .gui-section-header h2');
      $('<a class="gp-about-feature localURL">').attr({'href':'#overview/'+key,'data-guide-link':key})
        .text('About these features').insertAfter(title.closest('div').find('p').first());
    });
    $('#cts').on('click','.cts-tabs-nav a,[data-overview-link],[data-guide-link]',function(e){
      if(e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||e.button>0)return;
      e.preventDefault();e.stopPropagation();
      const guide=this.dataset.guideLink;
      showPane(guide?'overview/'+guide:this.dataset.overviewLink||this.dataset.pane,false,!!guide||!!currentGuide);
    });
    window.addEventListener('hashchange',()=>{
      const route=location.hash.slice(1);
      if(route!==(currentGuide?'overview/'+currentGuide:activePane))showPane(route,true,true);
    });
    $('[data-gp-network]').on('change',function(){
      if(!saved){this.checked=false;return;}
      cfg.networkTools[this.dataset.gpNetwork]=this.checked;
      cfg.networkTools.summary=cfg.networkTools.detect;
      networkControls();renderFeatures();dirty();
    });
    $('[data-gp-toolbar]').on('change',function(){
      cfg.toolbar=Object.assign({settings:false,theme:false,toggle:true,keepArrayMeter:false},cfg.toolbar||{});
      cfg.toolbar[this.dataset.gpToolbar]=this.checked;
      $('#gp-theme-options').prop('hidden',!cfg.toolbar.theme);dirty();
    });
    $('#gp-master').on('change',function(){
      const next=this.checked,box=this,notice=$('#gp-master-message');
      if(pending()||window.guiBannersSettings?.dirty?.()){
        box.checked=!next;notice.text('Finish saving or revert pending changes first.');return;
      }
      box.disabled=true;notice.text('Saving…');
      post({action:'master',enabled:next?'1':'0'}).done(function(){
        notice.text(next?'Enabled. Reloading…':'Disabled. Restoring the native interface…');location.reload();
      }).fail(function(x){
        const actual=x.responseJSON?.enabled;
        if(typeof actual==='boolean'){
          window.gpMasterEnabled=box.checked=actual;$('#gp-master-label').text(actual?'Enabled':'Disabled');
          notice.text(x.responseJSON.error);box.disabled=false;recActions();
        }else{
          notice.text('Couldn’t confirm the saved setting. Refresh this page to check.');
          $('#gp-master-label').text('Check status');box.disabled=true;
        }
      });
    });
    bindList('#cts-tab-list', 'tabs');
    bindList('#cts-server-list', 'servers');
    $('.gui-favourites').on('toggle',function(){if(this.open&&saved)renderQuickPick();});
    bindBar();
    bindIcons();
    bindFeatures();bindPinCards();
    $('#gp-rec-apply').on('click',()=>useRecommended(false));
    $('#gp-rec-undo').on('click',()=>useRecommended(true));
    document.addEventListener('gp-pins-dirty',()=>{dirty();refreshMenu();});
    $('#gp-tag-position').on('change',function(){if(!this.checked)cfg.dockerTagPosition='off';else if(cfg.dockerTagPosition==='off')cfg.dockerTagPosition='normal';renderTagLayout();renderFeatures();dirty();});
    $('input[name=gp-tag-layout]').on('change',function(){if(this.checked){cfg.dockerTagPosition=this.value;dirty();}});
    $('[data-storage-info]').on('change',function(){cfg.storageInfo=storagePrefs();cfg.storageInfo[this.dataset.storageInfo]=this.checked;
      $('[data-storage-info="'+this.dataset.storageInfo+'"]').prop('checked',this.checked);storageControls();renderFeatures();dirty();});
    // Mirror the central controls; one preference is shared by both views.
    const shortcuts={docker:['dockerMenu','dockerCompare'],vms:['vmMenu'],shares:['shareLinks','storageLinks'],main:['storageLinks'],plugins:['pluginLinks']};
    Object.entries(shortcuts).forEach(function([page,keys]){
      const section=$('section[data-pane="'+page+'"]'),general=section.find(page==='docker'?'#ctt-general':'#ctt-'+page+'-general');
      const panel=$('<div class="gui-card"><h3>Explore shortcuts</h3><div class="gui-feature-grid"></div></div>');
      keys.forEach(function(key){
        const control=$('section[data-pane="explore"] [data-explore="'+key+'"]').closest('label').clone();
        (page==='main'?$('#gp-main-controls'):panel.find('.gui-feature-grid')).append(control);
      });
      if(page!=='main')(general.length?general:section).append(panel);
    });
    $('[data-explore]').on('change',function(){
      cfg.explore=explorePrefs();cfg.explore[this.dataset.explore]=this.checked;
      $('[data-explore="'+this.dataset.explore+'"]').prop('checked',this.checked);renderFeatures();dirty();
    });
    $('[data-add]').on('click', function () { addTab($(this).data('add')); });
    $('#cts-add-server').on('click',()=>addServer());
    $('#gp-add-self').on('click',addSelf);
    $('#cts-apply,#gp-bottom-apply').on('click', apply);
    $('#cts-revert,#gp-bottom-revert').on('click',revert);
    document.addEventListener('gp-banner-dirty',dirty);
    document.addEventListener('gp-usage-dirty',()=>{dirty();refreshMenu();});
    $(window).on('beforeunload', function () { if(pending())return 'Unsaved changes'; });
    showPane(location.hash.slice(1),true);
    if(activePane==='docker'&&new URLSearchParams(location.search).get('view')==='relationships'){
      requestAnimationFrame(()=>document.querySelector('[data-gp-network=relationships]')?.scrollIntoView({block:'center'}));
    }
    load();
  });
})();
