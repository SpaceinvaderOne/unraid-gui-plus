/* GUI Plus banner display and browser-local rotation. GPL-3.0. */
(function () {
  'use strict';
  var ENDPOINT = '/plugins/gui.plus/include/banners.php';
  var KEY = 'gui-plus-banner-position';
  var timer = null, settings = null, items = [], current = '', applying = 0, previewing = false;
  var started = false;
  var motion = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
  function localAsset(url) {
    if (typeof url !== 'string' || !url.trim()) return '';
    try { var u = new URL(url, location.href); return u.origin === location.origin && /^https?:$/.test(u.protocol) ? u.href : ''; } catch (e) { return ''; }
  }
  function remember(id) { try { sessionStorage.setItem(KEY, id); } catch (e) {} }
  function recalled() { try { return sessionStorage.getItem(KEY) || ''; } catch (e) { return ''; } }
  function candidates() {
    var fav = settings.favourites || [];
    var out = fav.map(function (id) { return items.find(function (i) { return i.id === id && i.cached !== false; }); }).filter(Boolean);
    if (!out.length) { var selected = items.find(function (i) { return i.id === settings.selected && i.cached !== false; }); if (selected) out = [selected]; }
    return out;
  }
  function imageFor(item) {
    return localAsset(item.animated && settings.reducedMotion !== false && motion && motion.matches ? item.still : item.image);
  }
  function display(url) {
    document.documentElement.style.setProperty('--gp-banner-image', 'url(' + JSON.stringify(url) + ')');
    document.documentElement.classList.add('gp-banner-active');
  }
  function show(item, initial) {
    if (!item) return Promise.resolve(false);
    var url = imageFor(item); if (!url) return Promise.resolve(false);
    var ticket = ++applying;
    // Set the image before first paint, rather than painting the native banner
    // while waiting for an asynchronous settings request.
    if (initial) display(url);
    return new Promise(function (resolve) {
      var image = new Image(), deadline;
      image.onload = function () {
        clearTimeout(deadline);
        if (ticket !== applying || !settings.enabled) { resolve(false); return; }
        display(url);
        current = item.id; remember(current); resolve(true);
      };
      image.onerror = function () { clearTimeout(deadline); if(initial && ticket===applying)restore(); resolve(false); };
      deadline = setTimeout(function () { image.onload = image.onerror = null; if(initial && ticket===applying)restore(); resolve(false); }, 10000);
      image.src = url;
    });
  }
  // Retain one previous deck and one forward deck so Previous retraces a shuffle.
  const sequenceKey=KEY+'-sequence';
  let rotation=null,paused=false,control=null,loading=false;
  function shuffled(ids,avoid,backwards){
    const deck=ids.slice();
    if(settings.shuffle){
      for(let i=deck.length-1;i>0;i--){
        const j=Math.floor(Math.random()*(i+1));[deck[i],deck[j]]=[deck[j],deck[i]];
      }
      const edge=backwards?deck.length-1:0;
      if(deck[edge]===avoid&&deck.length>1){
        const other=backwards?0:deck.length-1;
        [deck[edge],deck[other]]=[deck[other],deck[edge]];
      }
    }
    return deck;
  }
  function persist(){
    if(!rotation)return;
    try{sessionStorage.setItem(sequenceKey,JSON.stringify({...rotation,paused}));}catch(_){}
  }
  function sequence(list){
    const ids=list.map(i=>i.id),key=JSON.stringify([settings.rotation,!!settings.shuffle,ids]);
    if(rotation?.key===key)return;
    let old;
    try{old=JSON.parse(sessionStorage.getItem(sequenceKey));}catch(_){}
    if(old?.key===key&&Array.isArray(old.order)&&old.order.length>=ids.length&&old.order.length<=3*ids.length&&
       old.order.every(id=>ids.includes(id))&&Number.isInteger(old.index)&&old.index>=0&&old.index<old.order.length){
      rotation=old;paused=old.paused===true&&settings.rotation!=='click';return;
    }
    paused=false;
    const order=shuffled(ids),start=[current,recalled(),settings.selected].find(id=>ids.includes(id));
    let index=Math.max(0,order.indexOf(start));
    if(settings.shuffle&&index){[order[0],order[index]]=[order[index],order[0]];index=0;}
    rotation={key,order,index};
  }
  function move(list,delta){
    const ids=list.map(i=>i.id),n=ids.length;
    let index=rotation.index+delta,order=rotation.order.slice();
    if(index<0){order=shuffled(ids,order[0],true).concat(order).slice(0,3*n);index=n-1;}
    if(index>=order.length){
      order.push(...shuffled(ids,order[order.length-1]));
      if(order.length>3*n){order.splice(0,n);index-=n;}
    }
    const next={key:rotation.key,order,index};
    loading=true;clearTimeout(timer);
    const pending=show(list.find(i=>i.id===order[index]),!current),ticket=applying;
    return pending.then(ok=>{
      if(ticket!==applying)return false;
      loading=false;
      if(ok){rotation=next;persist();}
      controls();schedule();return ok;
    });
  }
  function available(){return settings?.enabled&&!previewing&&settings.rotation!=='off'&&rotation&&candidates().length>1;}
  function advance(delta){
    if(!available()||loading)return Promise.resolve(false);
    return move(candidates(),delta);
  }
  function controls(){
    const header=document.getElementById('header');
    if(!header)return;
    if(!available()||!current){control?.remove();control=null;return;}
    if(control){control.sync();return;}
    const bar=document.createElement('div');bar.className='gp-rotation';bar.setAttribute('role','group');bar.setAttribute('aria-label','Banner controls');
    const events=new AbortController(),options={signal:events.signal};
    let delay=null,point=null;
    function button(label,icon,fn){
      const btn=document.createElement('button');btn.type='button';btn.title=label;btn.setAttribute('aria-label',label);
      const glyph=document.createElement('i');glyph.className='fa fa-'+icon;glyph.setAttribute('aria-hidden','true');btn.append(glyph);
      btn.onclick=e=>{e.stopPropagation();fn();};bar.append(btn);return btn;
    }
    button('Previous banner','chevron-left',()=>advance(-1));
    const pause=button('Pause rotation','pause',()=>{paused=!paused;persist();sync();schedule();});
    button('Next banner','chevron-right',()=>advance(1));
    function sync(){
      pause.hidden=settings.rotation==='click';pause.title=paused?'Resume rotation':'Pause rotation';
      pause.setAttribute('aria-label',pause.title);pause.firstChild.className='fa fa-'+(paused?'play':'pause');
    }
    function hide(){clearTimeout(delay);point=null;bar.classList.remove('gp-visible');header.classList.remove('gp-artwork-hover');}
    function artwork(e){
      if(!available()||e.defaultPrevented||e.ctrlKey||e.altKey||e.metaKey||e.shiftKey)return false;
      // Only blank header surfaces; never intercept native controls, links or text.
      return e.target.matches('#header,unraid-header,#UnraidHeader,.unraid-header-boot,.unraid-banner-gradient-layer')&&
        !e.composedPath().some(n=>n.matches?.('a,button,input,select,textarea,[role=button],[role=link],[contenteditable],.uh-actions,.uh-name,.uh-logo-block,.uh-meta-right'));
    }
    function roomForControls(){
      const rect=bar.getBoundingClientRect();
      return !Array.from(header.querySelectorAll('a,button,.uh-logo-block,.uh-name,.uh-actions,.uh-meta-right')).some(node=>{
        if(bar.contains(node))return false;
        const r=node.getBoundingClientRect();
        return r.width&&r.height&&r.right>rect.left&&r.left<rect.right&&r.bottom>rect.top&&r.top<rect.bottom;
      });
    }
    header.addEventListener('pointermove',e=>{
      if(e.pointerType==='touch'||bar.contains(e.target))return;
      if(!artwork(e)){hide();return;}
      header.classList.add('gp-artwork-hover');
      if(bar.classList.contains('gp-visible')||(point&&Math.hypot(e.clientX-point.x,e.clientY-point.y)<6))return;
      clearTimeout(delay);point={x:e.clientX,y:e.clientY};
      delay=setTimeout(()=>{if(!document.hidden&&available()&&roomForControls())bar.classList.add('gp-visible');},2000);
    },options);
    header.addEventListener('pointerleave',()=>{if(bar.contains(document.activeElement)&&!document.activeElement.matches(':focus-visible'))document.activeElement.blur();hide();},options);
    header.addEventListener('click',e=>{if(e.button===0&&artwork(e)&&!window.getSelection()?.toString())advance(1);},options);
    document.addEventListener('visibilitychange',hide,options);
    window.addEventListener('resize',hide,options);
    bar.addEventListener('keydown',e=>{if(e.key==='Escape'){e.target.blur();hide();}});
    if(getComputedStyle(header).position==='static')header.classList.add('gp-rotation-host');
    header.append(bar);sync();control={sync,remove(){hide();events.abort();bar.remove();header.classList.remove('gp-rotation-host');}};
  }
  function schedule() {
    clearTimeout(timer); timer = null;
    if (paused || loading || !settings || !settings.enabled || previewing || settings.rotation !== 'timed' || document.hidden || candidates().length < 2) return;
    var seconds = Math.max(30, Math.min(86400, Number(settings.interval) || 300));
    timer=setTimeout(()=>advance(1),seconds*1000);
  }
  function restore() {
    ++applying; clearTimeout(timer); current = '';loading=false;rotation=null;paused=false;controls();
    document.documentElement.classList.remove('gp-banner-active');
    document.documentElement.style.removeProperty('--gp-banner-image');
  }
  function accept(state,initial){
    ++applying;clearTimeout(timer);loading=false;
    settings=state.settings||{};items=state.items||[];
    if(!settings.enabled||settings.rotation==='off'){
      rotation=null;paused=false;controls();
      try{sessionStorage.removeItem(sequenceKey);}catch(_){}
      const item=settings.enabled&&items.find(i=>i.id===settings.selected&&i.cached!==false);
      if(!item){restore();return Promise.resolve(false);}
      return show(item,initial);
    }
    const list=candidates();
    if(!list.length){restore();return Promise.resolve(false);}
    const prior=current||recalled();
    sequence(list);
    return move(list,initial&&settings.rotation==='page'&&!paused&&list.some(i=>i.id===prior)?1:0);
  }
  function refresh() {
    return fetch(ENDPOINT + '?action=runtime', {credentials: 'same-origin', cache: 'no-store'})
      .then(function (r) { if (!r.ok) throw new Error('Banner settings unavailable'); return r.json(); })
      .then(function (state) {
        return accept(state,false);
      }).catch(function () { /* Keep the native or last successfully loaded banner. */ });
  }
  function init() {
    if (started) return; started = true;
    document.addEventListener('visibilitychange', schedule);
    document.addEventListener('gui-plus-banner-preview', function (e) { previewing = !!(e.detail && e.detail.active); controls(); if (previewing) clearTimeout(timer); else schedule(); });
    if (motion) { var changed = function () { if (!loading && settings && settings.enabled) show(items.find(function (i) { return i.id === current; })); }; if (motion.addEventListener) motion.addEventListener('change', changed); else motion.addListener(changed); }
    document.addEventListener('gui-plus-banners-saved', function(e){if(e.detail)accept(e.detail,false);else refresh();});
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',controls,{once:true});
    if(window.GUI_BANNER_INITIAL)accept(window.GUI_BANNER_INITIAL,true);else refresh();
  }
  window.guiBannersRuntime={refresh,next:()=>advance(1),previous:()=>advance(-1)};
  init();
})();
