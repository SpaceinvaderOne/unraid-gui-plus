/* Share one saved-link lookup across the visible list, including native redraws. */
(() => {
  if(window.gpDockerLinks)return;
  let pending, expires=0;
  const key='gui.plus.relationships.changed';
  function load(){
    if(pending&&Date.now()<expires)return pending;
    expires=Date.now()+60000;
    const abort=new AbortController(), timer=setTimeout(()=>abort.abort(),10000);
    const request=fetch('/plugins/gui.plus/include/appsavedapi.php',{cache:'no-store',credentials:'same-origin',signal:abort.signal})
      .then(async r=>{if(!r.ok)throw Error();const rows=await r.json();if(!Array.isArray(rows))throw Error();return rows;})
      .catch(()=>{if(pending===request)expires=Date.now()+5000;return [];}).finally(()=>clearTimeout(timer));
    pending=request;return pending;
  }
  function invalidate(){expires=0;document.dispatchEvent(new Event('gp-app-changed'));}
  window.gpDockerLinks={load,changed(){try{localStorage.setItem(key,String(Date.now()));}catch(_){}invalidate();}};
  window.addEventListener('storage',e=>{if(e.key===key)invalidate();});
  window.addEventListener('pageshow',e=>{if(e.persisted)invalidate();});
  window.addEventListener('focus',()=>{if(pending&&Date.now()>=expires)invalidate();});
})();
