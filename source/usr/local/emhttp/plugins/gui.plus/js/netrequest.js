window.gpNetRequest=async function(item,action,revision,service='ipinfo'){
  const body=new URLSearchParams({action,type:item.type,name:item.name,csrf_token:window.csrf_token||''});
  if(action==='test'){
    if(!['ipinfo','ipify'].includes(service))throw Error('Unknown service');
    body.set('revision',revision);body.set('service',service);
    body.set('confirm',service==='ipify'?'compare-public-addresses-ipify':'compare-public-addresses');
  }
  const abort=new AbortController(),timer=setTimeout(()=>abort.abort(),90000);
  try{
    const response=await fetch('/plugins/gui.plus/include/netapi.php',{method:'POST',redirect:'error',credentials:'same-origin',cache:'no-store',body,signal:abort.signal});
    const data=await response.json();
    if(!response.ok||data.error)throw Object.assign(Error('Connection check unavailable.'),{cleanup:data.cleanup===true});
    return data;
  }finally{clearTimeout(timer);}
};
