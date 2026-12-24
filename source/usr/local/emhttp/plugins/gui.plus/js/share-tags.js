/* GUI Plus share tags. Tag controls never submit fields to Unraid. */
(function(){
  'use strict';
  const key='gui.plus.newShareTags',api='/plugins/gui.plus/include/action.php';
  const fold=s=>s.trim().toLowerCase();
  function el(tag,text,cls){const n=document.createElement(tag);if(text)n.textContent=text;if(cls)n.className=cls;return n;}
  function button(text,fn){const b=el('button',text);b.type='button';b.onclick=fn;return b;}
  function take(){
    try{
      const raw=sessionStorage.getItem(key);sessionStorage.removeItem(key);const p=JSON.parse(raw);
      if(p&&p.time<=Date.now()&&Date.now()-p.time<90000&&/^[a-z][a-z\d._-]{0,39}$/i.test(p.name)&&Array.isArray(p.tags)&&Array.isArray(p.create)&&typeof p.revision==='string')return p;
    }catch(_){}return null;
  }
  async function request(payload){
    const opts={credentials:'same-origin',cache:'no-store'};
    if(payload){opts.method='POST';opts.body=new URLSearchParams({action:'dockertagschange',scope:'shares',operation:'addTags',payload:JSON.stringify(payload),csrf_token:window.csrf_token||''});}
    const r=await fetch(api+(payload?'':'?action=dockertags&scope=shares'),opts);const d=await r.json();
    if(!r.ok||d.error||!Array.isArray(d.tags)||!Array.isArray(d.containers)||!d.revision)throw Error(d.error||'Couldn’t check share tags.');return d;
  }
  async function init(){
    const form=document.querySelector('form[name=share_edit]'),comment=form?.querySelector('[name=shareComment]'),field=form?.querySelector('[name=shareName]'),original=form?.querySelector('[name=shareNameOrig]');
    const pending=take(),list=document.getElementById('shareslist');
    const editor=!!(comment&&field&&original),name=original?.value||'';
    if(!editor&&!(pending&&list))return;
    if(document.getElementById('gp-share-tags'))return;
    const box=el('div',null,'gp-share-tags');box.id='gp-share-tags';
    if(editor){
      const dd=comment.closest('dd'),tr=comment.closest('tr');
      if(dd){const title=el('dt','Tags:'),value=el('dd');value.append(box);dd.after(title,value);}
      else if(tr){const row=el('tr');row.append(el('td','Tags:'));row.insertCell().append(box);tr.after(row);}
      else{box.append(el('strong','Tags:'));comment.after(box);}
    }else list.closest('table').before(box);
    const chips=el('div',null,'gp-st-chips'),line=el('div',null,'gp-st-line'),note=el('small','Loading tags…'),choices=el('div',null,'gp-st-choices');
    note.setAttribute('role','status');box.append(chips,line,choices,note);
    const input=el('input');input.type='text';input.autocomplete='off';input.maxLength=40;input.placeholder='Search or create a tag';input.setAttribute('aria-label','Search or create a share tag');
    const ids=new Set(),create=new Set();let state,busy=false;
    const find=n=>state.containers.find(c=>!c.missing&&c.key===n);
    const tags=()=>state.tags.filter(t=>ids.has(t.id));
    const exact=()=>state.tags.find(t=>fold(t.name)===fold(input.value));
    const add=button('Add tag',()=>choose(exact()));
    const edited=()=>!!name&&field.value!==name;
    function draw(){
      chips.replaceChildren();const locked=busy||edited();input.disabled=locked;
      for(const t of [...tags(),...[...create].map(name=>({name}))]){
        const b=button(t.name+' ×',()=>change(t,true));b.setAttribute('aria-label','Remove '+t.name+' from this share');b.disabled=locked;b.dataset.color=t.color||'neutral';chips.append(b);
      }
      choices.replaceChildren();const q=fold(input.value);
      const available=state.tags.filter(t=>!ids.has(t.id)&&fold(t.name).includes(q));
      if(!locked&&(document.activeElement===input||q||choices.contains(document.activeElement)))for(const t of available){
        const b=button(t.name,()=>choose(t));b.dataset.color=t.color||'neutral';choices.append(b);
      }
      const match=exact(),already=match?ids.has(match.id):[...create].some(n=>fold(n)===q);
      add.disabled=locked||!q||already;add.textContent=already?'Already added':q&&!match?'Create and add':'Add tag';
      note.textContent=busy?'Saving tags…':edited()?'Finish renaming the share before changing its tags.':name?'Tags save immediately.':ids.size||create.size?'Tags will be saved once Unraid creates the share.':'';
    }
    async function change(t,remove){
      if(busy||edited())return;
      if(!name){const set=t.id?ids:create;set[remove?'delete':'add'](t.id||t.name);input.value='';draw();input.focus();return;}
      await save(name,{tags:t.id&&!remove?[t.id]:[],create:t.id?[]:[t.name],remove:remove?[t.id]:[],revision:state.revision});
    }
    function choose(t){if(!t&&add.disabled)return;change(t||{name:input.value.trim()},false);}
    async function save(target,patch){
      if(busy||!find(target))return;
      busy=true;draw();
      try{
        const data=await request({names:[target],tags:patch.tags,remove:patch.remove||[],create:patch.create,revision:patch.revision});
        state=data;ids.clear();for(const id of find(target)?.tags||[])ids.add(id);input.value='';busy=false;
        if(editor)draw();else box.replaceChildren(note);
        note.textContent='Tags saved for '+target+'.';document.dispatchEvent(new Event('gp-tags-updated'));
      }catch(e){busy=false;draw();note.textContent='Couldn’t save the tags. Refresh the page and check the share.';}
    }
    try{state=await request();}catch(_){note.textContent='Couldn’t load tags. Refresh to try again.';return;}
    if(editor){
      if(name&&!find(name)){note.textContent='Share not found. Refresh to check the name.';return;}
      for(const id of find(name)?.tags||[])ids.add(id);line.append(input,add);
      box.addEventListener('change',e=>e.stopPropagation());
      input.onfocus=input.oninput=draw;
      input.onkeydown=e=>{if(e.isComposing)return;if(e.key==='Enter'){e.preventDefault();e.stopPropagation();if(!add.disabled)choose(exact());}if(e.key==='Escape'){e.preventDefault();input.value='';draw();choices.replaceChildren();}};
      box.addEventListener('focusout',()=>setTimeout(()=>{if(!box.contains(document.activeElement))choices.replaceChildren();},0));
      field.addEventListener('input',draw);draw();
      if(!name){
        let submitting=null;
        form.addEventListener('submit',e=>{
          submitting=null;try{sessionStorage.removeItem(key);}catch(_){}
          if(e.defaultPrevented||e.submitter?.name!=='cmdEditShare'||original.value||form.querySelector('#cmdEditShare'))return;
          submitting=e;setTimeout(()=>{if(submitting===e)submitting=null;},0);
        });
        form.addEventListener('formdata',e=>{
          if(!submitting||submitting.defaultPrevented||original.value||!e.formData.has('cmdEditShare'))return;
          submitting=null;const n=String(e.formData.get('shareName')||'').trim();
          if(!/^[a-z][a-z\d._-]{0,39}$/i.test(n)||n.endsWith('.')||(!ids.size&&!create.size)||state.containers.some(c=>fold(c.name)===fold(n)))return;
          try{sessionStorage.setItem(key,JSON.stringify({time:Date.now(),name:n,revision:state.revision,tags:[...ids],create:[...create]}));}
          catch(_){note.textContent='Browser storage is unavailable. Add tags after creating the share.';}
        });
      }
    }
    if(!pending||!find(pending.name)||pending.revision!==state.revision||find(pending.name).tags.length||state.containers.filter(c=>fold(c.name)===fold(pending.name)).length!==1){
      if(!editor)box.remove();else if(pending&&pending.name===name)note.textContent='Check the share’s tags. Its settings changed during creation.';
      return;
    }
    if(editor&&name===pending.name&&new URLSearchParams(location.search).get('name')===name&&!edited())await save(name,pending);
    else if(!editor){
      const apply=button('Apply selected tags to '+pending.name,()=>save(pending.name,pending));
      box.replaceChildren(apply,button('Dismiss',()=>box.remove()),note);note.textContent='';
    }
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
