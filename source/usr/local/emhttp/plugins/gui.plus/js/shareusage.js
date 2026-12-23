/* Manual storage accounting, with no scans on page load. */
window.gpUsage=async function(action,fields={}){
  const opts={cache:'no-store',credentials:'same-origin'};
  if(action!=='status'){
    opts.method='POST';opts.body=new URLSearchParams({...fields,action,csrf_token:window.csrf_token||''});
  }
  const abort=new AbortController(),timer=setTimeout(()=>abort.abort(),20000);opts.signal=abort.signal;
  try{
  const response=await fetch('/plugins/gui.plus/include/usageapi.php',opts);
  const state=await response.json();
  if(!response.ok||state.error)throw Error(state.error||'Storage information unavailable.');
  return state;
  }catch(e){if(abort.signal.aborted)throw Error('The server took too long to respond. Check the calculation status before trying again.');throw e;}finally{clearTimeout(timer);}
};
