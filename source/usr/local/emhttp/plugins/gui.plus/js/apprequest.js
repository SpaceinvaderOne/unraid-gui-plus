/* Only a request in Explore reads local relationships. Never retry a write. */
window.gpAppRequest=async function(payload){
  const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),30000);
  try{
    const response=await fetch('/plugins/gui.plus/include/applinksapi.php',{
      method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,
      body:new URLSearchParams({csrf_token:window.csrf_token||'',payload:JSON.stringify(payload)})
    });
    const result=await response.json();
    if(!response.ok||result.error)throw new Error(result.error||'Couldn’t load application relationships.');
    return result;
  }finally{clearTimeout(timeout);}
};
