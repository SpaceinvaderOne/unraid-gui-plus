/* GUI Plus banner library, collection browser and crop controls. GPL-3.0. */
(function () {
  'use strict';
  var API = '/plugins/gui.plus/include/banners.php';
  var DEFAULT_SOURCE = {repo:'SpaceinvaderOne/unraid-gui-plus',branch:'main',catalogue:'banners/banners.json'};
  var root, state, draft, view='local', pages={local:1,collection:1}, sizes={local:12,collection:24};
  var filters={local:{q:'',category:'',motion:'',favourites:false},collection:{q:'',category:'',motion:''}};
  var preview=null,crop=null,busy=false,initialized=false,message='',messageError=false,disabledStates=new WeakMap();
  var PREFS=['rotation','interval','shuffle','reducedMotion','header'];
  function el(tag,cls,text){var n=document.createElement(tag);if(cls)n.className=cls;if(text!==undefined)n.textContent=text;return n;}
  function button(text,action,cls){var b=el('button',cls||'gb-button',text);b.type='button';b.addEventListener('click',action);return b;}
  function input(type,value){var n=el('input');n.type=type;if(type==='checkbox')n.checked=!!value;else n.value=value===undefined?'':value;return n;}
  function field(label,control,help){
    const toggle=control.type==='checkbox',l=el('label',toggle?'gb-field gb-toggle':'gb-field');
    if(toggle){
      const copy=el('span','gui-feature-copy'),sw=el('span','gui-switch'),track=el('span');
      copy.append(el('strong','gb-label',label));if(help)copy.append(el('span','gb-help',help));
      track.setAttribute('aria-hidden','true');sw.append(control,track);l.append(copy,sw);
    }else{
      l.append(el('span','gb-label',label),control);if(help)l.append(el('small','gb-help',help));
    }
    return l;
  }
  function asset(url){if(typeof url!=='string'||!url.trim())return '';try{var u=new URL(url,location.href);return u.origin===location.origin&&/^https?:$/.test(u.protocol)?u.href:'';}catch(e){return '';}}
  function bytes(n){return ((Number(n)||0)/1048576).toFixed(1)+' MiB';}
  function copy(v){return JSON.parse(JSON.stringify(v));}
  function prefs(s){var p={};PREFS.forEach(function(k){p[k]=s[k];});return p;}
  function dirty(){return !!state&&JSON.stringify(prefs(draft))!==JSON.stringify(prefs(state.settings));}
  function announce(text,error){message=text||'';messageError=!!error;root.querySelectorAll('.gb-message').forEach(function(n){n.textContent=message;n.hidden=!message;n.classList.toggle('gb-error',messageError);n.classList.toggle('gb-success',!messageError);});}
  function updateSavebar(){
    if(!state)return;
    document.dispatchEvent(new CustomEvent('gp-banner-dirty'));
    const changed=dirty();
    root.querySelectorAll('.gb-unsaved,.gb-savebar-bottom,.gb-savebar button').forEach(n=>{n.hidden=!changed;});
    root.querySelectorAll('.gb-savebar button').forEach(b=>{b.disabled=busy||!changed;});
  }
  function request(action,data,file){
    var options={credentials:'same-origin',cache:'no-store'},url=API;
    if(!data&&!file)url+='?action='+encodeURIComponent(action);
    else{options.method='POST';if(file){url+='?action=upload';options.headers={'X-CSRF-Token':window.csrf_token||'','Content-Type':'application/octet-stream'};options.body=file;}
      else{var body=new URLSearchParams();body.append('action',action);body.append('csrf_token',window.csrf_token||'');Object.keys(data||{}).forEach(function(k){body.append(k,typeof data[k]==='object'?JSON.stringify(data[k]):data[k]);});options.body=body;}}
    var controller=new AbortController();options.signal=controller.signal;var timeout=setTimeout(function(){controller.abort();},['process','collectionpreview','cache'].includes(action)?180000:60000);
    return fetch(url,options).then(function(r){return r.json().catch(function(){throw new Error('The server returned an unreadable reply. Reload the library and try again.');}).then(function(d){if(!r.ok||d.error||d.ok===false)throw new Error(d.error||d.message||'The banner operation did not complete.');return d;});})
      .catch(function(e){if(e.name==='AbortError')throw new Error('The request timed out. Refresh the library before retrying.');throw e;}).finally(function(){clearTimeout(timeout);});
  }
  function setBusy(on){busy=on;root.setAttribute('aria-busy',String(on));root.querySelectorAll('button,input,select').forEach(function(n){if(on){if(!disabledStates.has(n))disabledStates.set(n,n.disabled);n.disabled=true;}else if(disabledStates.has(n)){n.disabled=disabledStates.get(n);disabledStates.delete(n);}});updateSavebar();}
  function work(fn,label){if(busy){announce('Another banner operation is running. Please wait.',true);return Promise.resolve();}setBusy(true);announce(label||'Working…');return Promise.resolve().then(fn).catch(function(e){announce(e.message||'That operation did not complete.',true);}).finally(function(){setBusy(false);});}
  const approved=new Set();
  function approvalKey(item){
    return item.id && /^[a-f0-9]{64}$/.test(item.sha256) ? 'gui-plus-animation:'+item.id+':'+item.sha256 : '';
  }
  function rememberAnimation(item){
    const key=approvalKey(item);if(!key)return;
    approved.add(key);
    try{localStorage.setItem(key,'yes');}catch(e){} // Private browsing may block storage.
  }
  async function allowAnimation(item){
    if(!item.animated)return true;
    const key=approvalKey(item);
    if(key&&approved.has(key))return true;
    try{if(key&&localStorage.getItem(key)==='yes')return true;}catch(e){}
    const ok=await window.gpConfirm({title:'Animated banner: '+item.title,
      message:'Animated banners can use more memory and processing power. Only use images from sources you trust.',
      confirmLabel:'Use animation',cancelLabel:'Cancel'});
    if(ok)rememberAnimation(item);else announce('');
    return ok;
  }
  async function allowPlayback(settings){
    if(!settings.enabled)return true;
    for(const id of settings.rotation==='off'?[settings.selected]:settings.favourites){
      const item=itemById(id);
      if(item&&item.cached&&!await allowAnimation(item))return false;
    }
    return true;
  }
  function receive(s,preserve){var old={};if(preserve&&draft&&state)PREFS.forEach(function(k){if(JSON.stringify(draft[k])!==JSON.stringify(state.settings[k]))old[k]=draft[k];});state=s;state.items=Array.isArray(s.items)?s.items:[];state.settings=Object.assign({enabled:false,selected:'',favourites:[],rotation:'off',interval:300,shuffle:false,reducedMotion:true},s.settings||{});state.settings.header=Object.assign({branding:'standard',position:'standard',identity:'full',text:'theme',shadow:false,fade:'default',fadeColor:'auto',fadeStrength:80,fadeWidth:30},state.settings.header||{});const h=state.settings.header;
    for(const side of ['Left','Right']){
      h['text'+side]??=h.text;
      h['fade'+side]??={color:h.fadeColor,strength:h.fadeStrength,width:h.fadeWidth};
    }
    draft=copy(state.settings);draft.source=Object.assign({},DEFAULT_SOURCE,draft.source||{});if(preserve&&old)Object.assign(draft,old);render();}
  function reload(preserve){return request('state').then(function(s){receive(s,preserve);});}
  function notifyRuntime(){if(window.gpMasterEnabled===false)return;if(!window.guiBannersRuntime){var s=document.createElement('script');s.src='/plugins/gui.plus/js/banners-runtime.js';document.head.append(s);}else document.dispatchEvent(new CustomEvent('gui-plus-banners-saved',{detail:state}));}
  function itemById(id){return state.items.find(function(i){return i.id===id;});}
  function localItems(){return state.items.filter(function(i){return !!i.cached;});}
  async function libraryPatch(patch){
    const saved=await request('librarysettings',{settings:patch});
    if('selected' in patch)draft.rotation='off';
    receive(saved,true);notifyRuntime();
  }
  async function setEnabled(on){
    if(!await allowPlayback({...state.settings,enabled:on}))return;
    cancelPreview();await libraryPatch({enabled:on});announce('');
  }
  async function useDefault(){
    cancelPreview();await libraryPatch({selected:''});announce('');
  }
  async function favourite(item){if(!item.cached)throw new Error('Download this banner to My banners first.');var list=state.settings.favourites.slice(),at=list.indexOf(item.id);if(at<0){if(list.length>=50)throw Error('You can have up to 50 favourites. Remove one before adding another.');if(!await allowAnimation(item))return;list.push(item.id);}else list.splice(at,1);return libraryPatch({favourites:list}).then(function(){announce(at<0?'Added to favourites.':'Removed from favourites.');});}
  function moveFavourite(id,direction){var list=state.settings.favourites.slice(),at=list.indexOf(id),next=at+direction;if(at<0||next<0||next>=list.length)return Promise.resolve();var tmp=list[at];list[at]=list[next];list[next]=tmp;return libraryPatch({favourites:list}).then(function(){announce('Favourite order saved.');});}
  function cancelPreview(){if(!preview)return;document.documentElement.classList.remove('gp-banner-preview');document.documentElement.style.removeProperty('--gp-banner-preview');preview.bar.remove();preview=null;document.dispatchEvent(new CustomEvent('gui-plus-banner-preview',{detail:{active:false}}));}
  async function previewItem(item,animated){if(window.gpMasterEnabled===false)throw Error('Enable GUI Plus on Overview to preview the header.');if(!item.cached)return Promise.reject(new Error('Download this banner to My banners first.'));if(animated&&!await allowAnimation(item))return;var url=asset(animated?item.image:item.still||item.image);if(!url)return Promise.reject(new Error('The local preview is unavailable.'));
    return new Promise(function(resolve,reject){var image=new Image(),deadline=setTimeout(function(){reject(new Error('The preview image timed out.'));},10000);image.onload=function(){clearTimeout(deadline);resolve();};image.onerror=function(){clearTimeout(deadline);reject(new Error('The preview image could not be loaded.'));};image.src=url;}).then(function(){cancelPreview();var bar=el('div','gb-preview-bar');bar.setAttribute('role','status');bar.append(el('span','','Previewing '+item.title),button('Use this banner',function(){work(function(){return useItem(item);},'Selecting banner…');}),button('Cancel preview',cancelPreview));document.body.append(bar);preview={bar:bar};document.dispatchEvent(new CustomEvent('gui-plus-banner-preview',{detail:{active:true}}));document.documentElement.style.setProperty('--gp-banner-preview','url('+JSON.stringify(url)+')');document.documentElement.classList.add('gp-banner-preview');window.scrollTo({top:0,behavior:'smooth'});});}
  async function useItem(item){
    if(!item.cached)throw new Error('Download this banner first.');
    if(!await allowAnimation(item))return;
    cancelPreview();await libraryPatch({selected:item.id,enabled:true});announce('');
  }
  async function applySettings(){
    draft.interval=Math.max(30,Math.min(86400,Number(draft.interval)||300));
    if(draft.rotation!=='off'&&state.settings.favourites.length<2)throw new Error('Choose at least two local favourites before enabling rotation.');
    if(draft.rotation!==state.settings.rotation&&!await allowPlayback(draft))return;
    receive(await request('save',{settings:prefs(draft)}),false);
    notifyRuntime();announce('Settings saved');
  }
  function download(item){return request('cache',{id:item.id,sha256:item.sha256}).then(function(){return reload(true);}).then(function(){announce(item.title+' downloaded to My banners.');});}
  async function deleteItem(item){var current=state.settings.selected===item.id, fav=state.settings.favourites.indexOf(item.id)>=0;var text='Delete '+item.title+' from this server?';if(current)text+=' Your original Unraid banner will return.';if(fav)text+=' This also removes it from your favourites and banner rotation.';if(item.differentRevision)text+=' The collection has a different version. Back up your library first if you want to keep this one.';else if(item.origin!=='upload')text+=' You can download it again from the collection.';if(!await window.gpConfirm({title:'Delete banner?',message:text,confirmLabel:'Delete',cancelLabel:'Cancel'})){announce('');return;}
    cancelPreview();const saved=await request('delete',{id:item.id});
    if(current)draft.rotation='off';
    receive(saved,true);notifyRuntime();announce('Local banner deleted.');
  }
  function chooseView(next){view=next;render();}
  function categoryOptions(){var cats=new Set();state.items.filter(function(i){return view==='local'?i.cached:i.origin!=='upload';}).forEach(function(i){(i.categories||[]).forEach(function(c){cats.add(c);});});return Array.from(cats).sort();}
  function filteredItems(){var f=filters[view];return state.items.filter(function(i){return (view==='local'?i.cached:i.origin!=='upload')&&(!f.q||((i.title||'')+' '+(i.author||'')).toLowerCase().indexOf(f.q)>=0)&&(!f.category||(i.categories||[]).indexOf(f.category)>=0)&&(!f.motion||!!i.animated===(f.motion==='animated'))&&(!f.favourites||state.settings.favourites.indexOf(i.id)>=0);});}
  function pagination(total,top){var count=Math.max(1,Math.ceil(total/sizes[view]));pages[view]=Math.max(1,Math.min(count,pages[view]));var row=el('div','gb-pagination');row.setAttribute('aria-label',top?'Banner pages, top':'Banner pages, bottom');var previous=button('Previous',function(){pages[view]--;renderGallery();});previous.disabled=pages[view]<=1;var next=button('Next',function(){pages[view]++;renderGallery();});next.disabled=pages[view]>=count;row.append(previous,el('span','gb-page-position','Page '+pages[view]+' of '+count),next);var size=el('select');[12,24,48].forEach(function(n){size.append(new Option(String(n),String(n)));});size.value=String(sizes[view]);size.addEventListener('change',function(){sizes[view]=Number(size.value);pages[view]=1;renderGallery();});row.append(field('Show',size));return row;}
  // Only cache the re-encoded still thumbnail in this page's memory. Never
  // pass an external URL to an image, even for an explicitly loaded preview.
  const thumbs=new Map();
  async function fetchPreview(item){
    const reply=await request('collectionpreview',{id:item.id,sha256:item.sha256});
    if(reply.id!==item.id||reply.sha256!==item.sha256||typeof reply.preview!=='string'||reply.preview.length>700000||!/^iVBORw0KGgo[A-Za-z0-9+/]+=*$/.test(reply.preview))throw Error('Preview unavailable. Refresh the collection and try again.');
    if(thumbs.size>=48)thumbs.delete(thumbs.keys().next().value);
    thumbs.set(item.sha256,'data:image/png;base64,'+reply.preview);
  }
  function renderGallery(){var area=root.querySelector('.gb-gallery-area');if(!area)return;var matches=filteredItems(),size=sizes[view];pages[view]=Math.max(1,Math.min(pages[view],Math.max(1,Math.ceil(matches.length/size))));area.replaceChildren(pagination(matches.length,true));var count=el('p','gb-count',matches.length+' '+(matches.length===1?'banner':'banners')+(filters[view].q||filters[view].category||filters[view].motion||filters[view].favourites?' match':''));area.append(count);var gallery=el('div','gb-gallery');area.append(gallery);
    if(!matches.length){var empty=el('div','gb-empty');empty.append(el('p','',view==='local'&&localItems().length===0?'No local banners yet. Upload your own image or download one from the collection.':'No banners match. Try clearing the filters.'));gallery.append(empty);}
    const visible=matches.slice((pages[view]-1)*size,pages[view]*size);
    const pending=visible.filter(item=>!item.cached&&!thumbs.has(item.sha256));
    if(view==='collection'&&pending.length){
      const actions=el('div','gb-actions gb-page-previews');
      const load=button('Load previews on this page',()=>work(async()=>{
        for(const [i,item] of pending.entries()){
          announce('Loading preview '+(i+1)+' of '+pending.length+'…');
          await fetchPreview(item);
          renderGallery();setBusy(true);
        }
        announce('Previews loaded.');
      },'Loading previews…'));
      load.disabled=!state.processingAvailable;
      actions.append(load,el('small','gb-help',pending.length+' from GitHub · '+bytes(pending.reduce((sum,b)=>sum+(b.bytes||0),0))));
      gallery.before(actions);
    }
    visible.forEach(function(item){
      const card=el('article','gb-banner-card'),thumb=el('div','gb-thumbnail');
      const url=item.cached?asset(item.thumbnail||item.still):thumbs.get(item.sha256);
      if(url){
        const image=el('img');image.src=url;image.alt=item.title||'Banner';image.loading='lazy';
        image.onerror=function(){image.remove();thumb.textContent='Preview unavailable';};thumb.append(image);
      }else if(view==='collection'&&state.processingAvailable&&!item.cached){
        thumb.append(button('Load preview',()=>work(async()=>{await fetchPreview(item);renderGallery();announce('');},'Loading preview…')));
      }else thumb.textContent='Preview unavailable';
      card.append(thumb);var heading=el('div','gb-card-heading');heading.append(el('strong','',item.title||'Untitled banner'));if(view==='local'){var star=button(state.settings.favourites.indexOf(item.id)>=0?'★':'☆',function(){work(function(){return favourite(item);},'Saving favourite…');},'gb-star');star.setAttribute('aria-label','Favourite '+item.title);star.setAttribute('aria-pressed',String(state.settings.favourites.indexOf(item.id)>=0));heading.append(star);}card.append(heading,el('small','gb-help',item.author||(item.origin==='upload'?'Your upload':'Community banner')));var badges=el('div','gb-badges');if(item.origin!=='upload'&&item.checked!==true)badges.append(el('span','gb-badge','Not reviewed'));if(item.differentRevision)badges.append(el('span','gb-badge','Different version in collection'));if(item.animated)badges.append(el('span','gb-badge','Animated'));if(view==='local'&&state.settings.enabled&&state.settings.rotation==='off'&&state.settings.selected===item.id)badges.append(el('span','gb-badge gb-current','Current'));if(view==='collection'&&item.cached)badges.append(el('span','gb-badge','Downloaded'));card.append(badges);var actions=el('div','gb-card-actions');if(view==='collection'){var dl=button(item.cached?'Downloaded':'Download',function(){work(function(){return download(item);},'Downloading and processing '+item.title+'…');});dl.disabled=!!item.cached||!state.processingAvailable;actions.append(dl);}else{actions.append(button('Preview',function(){work(function(){return previewItem(item,false);},'Loading preview…');}),button('Use banner',function(){work(function(){return useItem(item);},'Selecting banner…');}));if(item.animated)actions.append(button('Play preview',function(){work(function(){return previewItem(item,true);},'Loading animated preview…');}));actions.append(button('Delete',function(){work(function(){return deleteItem(item);},'Deleting local banner…');},'gb-button gb-danger'));}card.append(actions);gallery.append(card);});area.append(pagination(matches.length,false));if(busy)setBusy(true);}
  function filtersRow(){var f=filters[view],row=el('div','gb-filters'),search=input('search',f.q);search.id='gb-search';search.placeholder='Search title or creator';search.setAttribute('aria-label','Search all '+(view==='local'?'local banners':'collection banners'));var cat=el('select');cat.append(new Option('All categories',''));categoryOptions().forEach(function(c){cat.append(new Option(c,c));});cat.value=f.category;var motion=el('select');[['','All motion'],['still','Still'],['animated','Animated']].forEach(function(p){motion.append(new Option(p[1],p[0]));});motion.value=f.motion;row.append(search,field('Category',cat),field('Motion',motion));function update(){f.q=search.value.toLowerCase().trim();f.category=cat.value;f.motion=motion.value;pages[view]=1;renderGallery();}search.addEventListener('input',update);cat.addEventListener('change',update);motion.addEventListener('change',update);if(view==='local'){var fav=input('checkbox',f.favourites);fav.addEventListener('change',function(){f.favourites=fav.checked;pages.local=1;renderGallery();});row.append(field('Favourites only',fav));}row.append(button('Clear filters',function(){filters[view]={q:'',category:'',motion:'',favourites:false};pages[view]=1;render();}));return row;}
  function sourceCard(){var details=el('details','gb-panel'),summary=el('summary','','Collection source');details.append(summary,el('p','gb-help','GUI Plus can’t verify custom collections, so only add a source you trust.'));var source=Object.assign({},DEFAULT_SOURCE,state.settings.source||{}),repo=input('text',source.repo),branch=input('text',source.branch),catalogue=input('text',source.catalogue),fields=el('div','gb-source-fields');fields.append(field('GitHub repository',repo,'owner/repository'),field('Branch',branch),field('Catalogue path',catalogue));details.append(fields);function selected(){return {repo:repo.value.trim(),branch:branch.value.trim(),catalogue:catalogue.value.trim()};}var actions=el('div','gb-actions');actions.append(button('Test / refresh source',function(){work(async function(){
      const source=selected();
      if(JSON.stringify(source)!==JSON.stringify(DEFAULT_SOURCE)&&!await window.gpConfirm({title:'Load custom collection?',message:'Only use a source you trust.',confirmLabel:'Load collection',cancelLabel:'Cancel'})){announce('');return;}
      return request('refresh',{source:source}).then(function(){pages.collection=1;return reload(true);}).then(function(){announce('Collection refreshed.');});},'Refreshing collection…');}),button('Restore official source',function(){repo.value=DEFAULT_SOURCE.repo;branch.value=DEFAULT_SOURCE.branch;catalogue.value=DEFAULT_SOURCE.catalogue;announce('Official source selected. Refresh the collection to load it.');}));details.append(actions);return details;}
  function uploadControl(){var panel=el('div','gb-library-actions'),upload=input('file');upload.accept='.png,.apng,.jpg,.jpeg,image/png,image/apng,image/jpeg';upload.id='gb-upload';upload.className='gb-file-input';upload.setAttribute('aria-label','Upload PNG, APNG or JPEG');upload.disabled=!state.processingAvailable;upload.addEventListener('change',function(){var f=upload.files[0];if(!f)return;work(function(){return uploadImage(f);},'Validating and processing upload…');upload.value='';});var trigger=button('Upload image',function(){upload.click();},'gb-button gb-primary');trigger.disabled=!state.processingAvailable;panel.append(trigger,upload,el('span','gb-help',localItems().length+' local banners · '+bytes(state.libraryBytes)+' of '+bytes(state.limitBytes)));if(!state.processingAvailable)panel.append(el('p','gb-error','Image processing is unavailable on this server.'));return panel;}
  function rotationPanel(){var panel=el('div','gb-panel');panel.append(el('h3','','Rotate your favourites'),el('p','gb-help','Star banners in My banners. Their order saves immediately.'));var mode=el('select');[['off','Off'],['click','On click'],['page','On page changes'],['timed','Timed']].forEach(function(p){mode.append(new Option(p[1],p[0]));});mode.value=draft.rotation;
    const help=el('p','gb-help'),hint=el('p','gb-help');
    function explain(){
      help.textContent={off:'Keep the selected banner.',click:'Click the artwork to show another favourite.',page:'Show another favourite when you open an Unraid page.',timed:'Change the banner at your chosen interval.'}[mode.value];
      hint.hidden=mode.value==='off';
      hint.textContent=(mode.value==='click'?'':'Click the artwork to skip ahead. ')+'Hover for two seconds to show '+(mode.value==='click'?'the arrows.':'the arrows and pause button. Pause applies only to this browser tab.');
    }
    explain();var interval=input('number',draft.interval);interval.min='30';interval.max='86400';var intervalField=field('Seconds between banners',interval);intervalField.hidden=mode.value!=='timed';var shuffle=input('checkbox',draft.shuffle),reduced=input('checkbox',draft.reducedMotion!==false);mode.addEventListener('change',function(){draft.rotation=mode.value;explain();intervalField.hidden=mode.value!=='timed';updateSavebar();});interval.addEventListener('input',function(){draft.interval=Math.max(30,Math.min(86400,Number(interval.value)||300));updateSavebar();});shuffle.addEventListener('change',function(){draft.shuffle=shuffle.checked;updateSavebar();});reduced.addEventListener('change',function(){draft.reducedMotion=reduced.checked;updateSavebar();});panel.append(field('Change banner',mode),help,intervalField,field('Shuffle favourites',shuffle,'Show every favourite once before repeating.'),field('Respect reduced motion',reduced,'Show still images when reduced motion is on.'),hint);root.append(panel);var ordered=el('div','gb-panel');ordered.append(el('h3','','Favourite order'));var favs=state.settings.favourites;if(favs.length<2)ordered.append(el('p','gb-help','Rotation needs at least two favourites.'),button('Choose favourites',function(){chooseView('local');}));favs.forEach(function(id,index){var item=itemById(id);if(!item)return;var row=el('div','gb-favourite-row');row.append(el('span','',item.title));[-1,1].forEach(function(direction){var b=button(direction<0?'Move up':'Move down',function(){work(function(){return moveFavourite(id,direction);},'Saving favourite order…');});b.disabled=index+direction<0||index+direction>=favs.length;row.append(b);});ordered.append(row);});ordered.append(button('Next banner',function(){if(window.guiBannersRuntime)work(function(){return window.guiBannersRuntime.next().then(function(ok){announce(ok?'Next banner displayed.':'Enable banners and apply at least two local favourites first.');});},'Loading next banner…');else announce('Enable banner management and apply your settings first.');}));root.append(ordered);}
  function headerPanel(){
    var p=el('div','gb-panel');p.append(el('h3','','Logo and server name'),el('p','gb-help','Changes preview immediately. Apply to keep them.'));
    function choice(key,label,values){var select=el('select');values.forEach(function(v){select.append(new Option(v[1],v[0]));});select.value=draft.header[key];select.addEventListener('change',function(){draft.header[key]=select.value;previewFade();updateSavebar();});p.append(field(label,select));}
    choice('branding','Unraid logo and version',[['standard','Standard'],['compact','Compact — vertical version'],['hidden','Hidden']]);
    choice('position','Position',[['standard','Logo left, server right'],['swapped','Server left, logo right']]);
    choice('identity','Server identity',[['full','Description and server name'],['name','Server name only'],['description','Description only'],['hidden','Hide all']]);
    function textChoice(key,label){
      var select=el('select'),custom=el('span','gb-custom-colour'),picker=input('color',/^#/.test(draft.header[key])?draft.header[key]:'#ffffff'),hex=input('text',picker.value);
      hex.maxLength=7;hex.placeholder='#FF9900';hex.style.width='100px';custom.append(picker,hex);
      [['theme','Theme default'],['white','White'],['black','Black'],['custom','Custom…']].forEach(function(v){select.append(new Option(v[1],v[0]));});
      select.value=/^#/.test(draft.header[key])?'custom':draft.header[key];custom.hidden=select.value!=='custom';
      select.addEventListener('change',function(){custom.hidden=select.value!=='custom';draft.header[key]=select.value==='custom'?picker.value:select.value;previewFade();updateSavebar();});
      picker.addEventListener('input',function(){hex.value=picker.value;draft.header[key]=picker.value;previewFade();updateSavebar();});
      hex.addEventListener('input',function(){var valid=/^#[0-9a-f]{6}$/i.test(hex.value);hex.setCustomValidity(valid?'':'Enter # followed by six hexadecimal digits.');if(valid){picker.value=hex.value;draft.header[key]=hex.value.toLowerCase();previewFade();updateSavebar();}});
      p.append(field(label,select),custom);
    }
    textChoice('textLeft','Left text colour');textChoice('textRight','Right text colour');
    var shadow=input('checkbox',draft.header.shadow);shadow.addEventListener('change',function(){draft.header.shadow=shadow.checked;previewFade();updateSavebar();});p.append(field('Contrast shadow',shadow,'Add a shadow to make text easier to read.'));
    var fade=el('div','gb-fade-controls');fade.append(el('h3','','Banner fade'));
    function previewFade(){if(window.gpMasterEnabled!==false&&window.guiHeaderFade)window.guiHeaderFade.apply(draft.header);}
    function fadeChoice(key,label,values){var select=el('select');select.id='gb-'+key;values.forEach(function(v){select.append(new Option(v[1],v[0]));});select.value=draft.header[key];select.addEventListener('change',function(){draft.header[key]=select.value;previewFade();updateSavebar();});fade.append(field(label,select));}
    fadeChoice('fade','Position',[['default','Unraid default'],['none','None'],['left','Left'],['right','Right'],['both','Both sides']]);
    var note=el('p','gb-help'),panels={};
    ['Left','Right'].forEach(function(side){
      var key='fade'+side;draft.header[key]=Object.assign({color:draft.header.fadeColor||'auto',strength:draft.header.fadeStrength??80,width:draft.header.fadeWidth??30},draft.header[key]||{});
      var panel=el('div','gb-panel gb-side-fade');panel.append(el('h3','',side+' fade'));panels[side.toLowerCase()]=panel;
      var c=el('select');[['auto','Automatic'],['dark','Dark'],['light','Light']].forEach(function(v){c.append(new Option(v[1],v[0]));});c.value=draft.header[key].color;c.addEventListener('change',function(){draft.header[key].color=c.value;previewFade();updateSavebar();});panel.append(field('Colour',c));
      [['strength','Strength',0,100],['width','Width',10,50]].forEach(function(a){var range=input('range',draft.header[key][a[0]]);range.min=a[2];range.max=a[3];var label=field(a[1],range),value=el('small','gb-help',range.value+'%');label.append(value);range.addEventListener('input',function(){draft.header[key][a[0]]=Number(range.value);value.textContent=range.value+'%';previewFade();updateSavebar();});panel.append(label);});fade.append(panel);
    });
    function showSides(){var mode=draft.header.fade;panels.left.hidden=mode!=='left'&&mode!=='both';panels.right.hidden=mode!=='right'&&mode!=='both';note.textContent=mode==='default'?'Use Unraid’s fade or choose a side.':mode==='none'?'No fade is added.':'Width sets how far the fade reaches.';}
    fade.querySelector('#gb-fade').addEventListener('change',showSides);fade.append(note);showSides();p.append(fade);
    p.append(el('p','gb-help','Narrow screens keep Unraid’s layout.'));return p;
  }
  function currentStatus(){
    const s=state.settings,selected=itemById(s.selected);
    if(!s.enabled)return 'Off · Unraid default';
    if(s.rotation==='click')return 'On click · '+s.favourites.length+' favourites';
    if(s.rotation!=='off')return 'Rotating '+s.favourites.length+' favourites'+(s.rotation==='page'?' on page changes':' every '+s.interval+' seconds');
    return 'Current: '+(selected?.cached?selected.title:'Unraid default');
  }
  function defaultChoice(){
    const row=el('div','gb-default-choice');
    row.append(el('strong','','Unraid default'),button('Use Unraid default',()=>work(useDefault,'Restoring Unraid default…')));
    return row;
  }
  function savebar(bottom){
    const toolbar=el('div',bottom?'gb-savebar gb-savebar-bottom':'gb-savebar'),suffix=bottom?'-bottom':'';
    if(!bottom){
      const enabled=input('checkbox',draft.enabled);enabled.id='gb-enabled';
      enabled.addEventListener('change',function(){
        const on=enabled.checked;
        work(()=>setEnabled(on),'Saving…').finally(()=>{
          enabled.checked=state.settings.enabled;
          root.querySelector('#gb-enabled').focus({preventScroll:true});
        });
      });
      toolbar.append(field('Enable GUI Plus banners',enabled),el('span','gb-current-status',currentStatus()));
    }
    const apply=button('Apply changes',function(){work(applySettings,'Saving settings…');},'gb-button gb-primary');
    apply.id='gb-apply'+suffix;
    const revert=button('Revert',function(){
      cancelPreview();draft=copy(state.settings);
      if(window.gpMasterEnabled!==false&&window.guiHeaderFade)window.guiHeaderFade.apply(draft.header);
      render();announce('Banner changes reverted.');
    });
    revert.id='gb-revert'+suffix;
    const messageNode=el('div','gb-message');
    if(!bottom)messageNode.setAttribute('role','status');
    toolbar.append(el('span','gb-unsaved','Unsaved banner settings'),revert,apply,messageNode);
    return toolbar;
  }
  function render(){
    root.replaceChildren(savebar(false));
    if(state.warning){const warning=el('p','gb-error',state.warning);warning.setAttribute('role','alert');root.append(warning);}
    var nav=el('div','gb-segmented');[['local','My banners'],['collection','Browse collection'],['rotation','Rotation'],['header','Header layout']].forEach(function(p){var b=button(p[1],function(){chooseView(p[0]);});b.dataset.gallery=p[0];b.setAttribute('aria-pressed',String(view===p[0]));nav.append(b);});root.append(nav);if(view==='header'){root.append(headerPanel());}else if(view==='rotation')rotationPanel();else{if(view==='local')root.append(uploadControl(),defaultChoice());else{root.append(el('p','gb-help','Your server contacts GitHub when you load previews, refresh the collection or download a banner. Previews use the original files to make still images and don’t add them to My banners. Download a banner to keep it.'),sourceCard());}root.append(filtersRow(),el('div','gb-gallery-area'));renderGallery();}var footer=el('div','gb-library-note');footer.append(el('p','gb-help','Uninstalling GUI Plus removes your banner library.'));var backup=el('a','gb-button localURL','Download banner backup');backup.href=API+'?action=backup';footer.append(backup);root.append(footer,savebar(true));announce(message,messageError);updateSavebar();if(busy)setBusy(true);}
  async function uploadImage(file) {
    if (file.size > 8 * 1048576) throw new Error('The upload is larger than 8 MiB. Choose a smaller image.');
    if (!/\.(png|apng|jpe?g)$/i.test(file.name)) throw new Error('Choose a PNG, animated PNG or JPEG image.');
    const upload=await request('upload',{},file);
    try{
      // Inspection returns the actual file digest, including on HTTP without Web Crypto.
      if(!await allowAnimation({...upload,id:'upload',title:file.name}))return;
      openCrop(upload,file.name);
    }finally{
      if(!crop&&upload.token)await request('cancelupload',{token:upload.token}).catch(()=>{});
      announce('');
    }
  }
  function openCrop(upload, filename) {
    if (!upload.token || !asset(upload.preview)) throw new Error('The server did not provide a usable crop preview.');
    const width=Number(upload.width),height=Number(upload.height);
    if(!(width>0&&height>0))throw new Error('The uploaded dimensions are invalid.');
    const dialog=el('dialog','gb-crop-dialog');
    dialog.setAttribute('aria-label','Crop banner');
    dialog.setAttribute('aria-describedby','gb-crop-help');
    var x = 0, y = 0, cw = width, ch = height, mode = 'fill', zoom = input('range', 1); zoom.min = '1'; zoom.max = '8'; zoom.step = '.01'; var name = input('text', filename.replace(/\.[^.]+$/, '')), background = input('color', '#000000');
    var frame = el('div', 'gb-crop-frame'), image = el('img'); image.src = asset(upload.preview); image.alt = 'Banner crop preview'; image.draggable = false; frame.append(image);
    var cropInfo = el('p', 'gb-help'), fill = button('Fill banner', function () { mode = 'fill'; reset(); }), fit = button('Fit whole image', function () { mode = 'fit'; reset(); });
    function reset() { zoom.value = '1'; var ratio = 64 / 3; cw = Math.min(width, height * ratio); ch = cw / ratio; x = (width-cw)/2; y = (height-ch)/2; draw(); }
    function draw() {
      var fw = frame.clientWidth || 800, fh = fw * 3 / 64;
      frame.tabIndex=mode==='fit'?-1:0;
      fill.setAttribute('aria-pressed', String(mode === 'fill')); fit.setAttribute('aria-pressed', String(mode === 'fit')); zoom.disabled = mode === 'fit'; frame.style.background = background.value;
      if (mode === 'fit') { image.style.cssText = 'width:100%;height:100%;object-fit:contain;left:0;top:0'; }
      else { var ratio=64/3, base=Math.min(width,height*ratio); cw=base/Number(zoom.value);ch=cw/ratio;x=Math.max(0,Math.min(width-cw,x));y=Math.max(0,Math.min(height-ch,y)); image.style.width=(width/cw*fw)+'px';image.style.height=(height/ch*fh)+'px';image.style.left=(-x/cw*fw)+'px';image.style.top=(-y/ch*fh)+'px'; }
      cropInfo.textContent = mode === 'fit' ? 'The entire image is kept. Empty space uses the chosen background.' : Math.round(cw)+' × '+Math.round(ch)+' source pixels. '+(cw<1920?'This crop will be enlarged and may look blurred.':'Drag the image to position the crop.');
    }
    zoom.addEventListener('input', function () { var cx=x+cw/2,cy=y+ch/2;var base=Math.min(width,height*64/3);cw=base/Number(zoom.value);ch=cw*3/64;x=cx-cw/2;y=cy-ch/2;draw(); }); background.addEventListener('input', draw);
    var drag=null;frame.addEventListener('pointerdown',function(e){if(mode!=='fill')return;drag={px:e.clientX,py:e.clientY,x:x,y:y};frame.setPointerCapture(e.pointerId);});frame.addEventListener('pointermove',function(e){if(!drag)return;x=drag.x-(e.clientX-drag.px)*cw/frame.clientWidth;y=drag.y-(e.clientY-drag.py)*cw/frame.clientWidth;draw();});frame.addEventListener('pointerup',function(){drag=null;});frame.addEventListener('pointercancel',function(){drag=null;});
    frame.setAttribute('role','group');frame.setAttribute('aria-label','Position crop with arrow keys');
    frame.addEventListener('keydown',function(e){
      const delta={ArrowLeft:[1,0],ArrowRight:[-1,0],ArrowUp:[0,1],ArrowDown:[0,-1]}[e.key];
      if(!delta||mode!=='fill')return;
      e.preventDefault();const step=e.shiftKey?10:1;
      x+=step*delta[0];y+=step*delta[1];draw();
    });
    function close(saved){
      if(!saved)request('cancelupload',{token:upload.token}).catch(()=>{});
      dialog.close();dialog.remove();crop=null;window.removeEventListener('resize',draw);
      root.querySelector('.gb-library-actions button')?.focus({preventScroll:true});
    }
    const error=el('p','gb-error'),help=el('p','gb-help','Drag the image or use the arrow keys to position it. Banners are saved at 1920 × 90.');
    error.setAttribute('role','status');help.id='gb-crop-help';
    dialog.append(el('h3','','Crop banner'),help,frame,el('p','gb-help','Keep a copy of your original image. Uninstalling GUI Plus removes uploaded banners.'),el('div','gb-actions'));
    dialog.querySelector('.gb-actions').append(fill,fit,button('Reset position',reset));
    dialog.append(field('Zoom',zoom),field('Background',background),cropInfo,field('Banner name',name),error);
    const actions=el('div','gb-actions'),cancel=button('Cancel',()=>close(false));
    const saveCrop=button('Process and save',async function(){
      if(!name.value.trim()){error.textContent='Give the banner a name.';name.focus();return;}
      saveCrop.disabled=cancel.disabled=true;error.textContent='Processing…';
      const area=mode==='fit'?{x:0,y:0,width,height}:{x,y,width:cw,height:ch};
      try{
        const result=await request('process',{token:upload.token,crop:{mode,...area,background:background.value},title:name.value.trim()});
        if(upload.animated&&result.item?.animated)rememberAnimation(result.item);
      }catch(e){error.textContent=e.message;saveCrop.disabled=cancel.disabled=false;return;}
      close(true);view='local';pages.local=1;
      await work(async()=>{
        await reload(true);announce('Banner added to My banners. Preview it before selecting Use.');
      },'Refreshing banners…');
      root.querySelector('.gb-library-actions button')?.focus({preventScroll:true});
    });
    dialog.addEventListener('cancel',e=>{e.preventDefault();if(!saveCrop.disabled)close(false);});
    actions.append(saveCrop,cancel);dialog.append(actions);document.body.append(dialog);
    dialog.showModal();crop=dialog;window.addEventListener('resize',draw);reset();name.focus();
  }
  function init(){root=document.getElementById('gui-banners');if(!root||initialized)return;initialized=true;root.append(el('p','gb-help','Loading banners…'));request('state').then(function(s){receive(s,false);try{if(sessionStorage.getItem('gui-plus-banner-saved')){sessionStorage.removeItem('gui-plus-banner-saved');announce('Settings saved');}}catch(e){}}).catch(function(e){root.replaceChildren(el('p','gb-error',e.message),button('Retry',function(){work(function(){return reload(false);},'Loading library…');}));});window.addEventListener('beforeunload',function(e){if(dirty()){e.preventDefault();e.returnValue='';}});}
  window.guiBannersSettings={init:init,cancelPreview:cancelPreview,dirty:dirty};
})();
