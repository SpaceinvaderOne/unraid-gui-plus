/* GUI Plus local tag libraries. GPL-3.0. */
(function () {
  'use strict';
  const api='/plugins/gui.plus/include/action.php';
  const drafts=new Set();
  window.gpPinsDirty=scope=>scope?drafts.has(scope):drafts.size>0;
  window.addEventListener('beforeunload',e=>{if(drafts.size){e.preventDefault();e.returnValue='';}});
  function createManager(library){
  const [item,plural,column,source,iconClass,help]={
    docker:['Container','containers','Repository','CA','cube','Checks local templates and matches missing categories by image repository in the cached CA catalogue.'],
    vms:['VM','VMs','OS template','VM templates','desktop','Suggestions come from the operating system and distribution selected in each VM template.'],
    shares:['Share','shares','Type','configuration','folder-open','Uses only configured Docker and VM storage paths. Share names are never guessed.'],
    plugins:['Plugin','plugins','Filename','CA','puzzle-piece','Matches installed plugin filenames to the local CA catalogue. Ambiguous matches require a matching plugin URL.']
  }[library];
  const useCA=source==='CA';
  const prefix=library==='docker'?'ctt-':'ctt-'+library+'-';
  const titleFor=key=>state.containers.find(c=>c.key===key)?.name||key;
  let root, state, busy=false, stale=false, page=1, size=20, query='', mode='all', filter='', dialog, results, bulk, status;
  const selected=new Set();
  function el(tag,text,cls){const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;return n;}
  function btn(text,fn,cls){const b=el('button',text,cls);b.type='button';b.onclick=fn;return b;}
  function input(type,label){const n=el('input');n.type=type;n.setAttribute('aria-label',label);return n;}
  function check(label,value,fn){const n=input('checkbox',label);n.checked=value;n.onchange=()=>fn(n.checked);return n;}
  function label(control,text){const l=el('label');l.append(control,document.createTextNode(' '+text));return l;}
  function select(title,options,value,fn){const n=el('select');n.setAttribute('aria-label',title);options.forEach(([v,t])=>n.add(new Option(t,v)));n.value=value;n.onchange=()=>fn(n.value);return n;}
  function tag(id){return state.tags.find(t=>t.id===id);}
  function notify(text,error){status.textContent=text;status.classList.toggle('ctt-error',!!error);}
  async function run(op,payload,success,after){
    if(busy)return;busy=true;root.setAttribute('aria-busy','true');pinsPanel.inert=true;
    const box=dialog?.open?dialog.querySelector('[role=status]'):null;
    if(box)box.textContent='Saving…';else if(status)notify(op?'Saving…':'Loading…');
    try{
      const res=await fetch(api+(op?'':'?action=dockertags&manager=1&scope='+library),op?{method:'POST',body:new URLSearchParams({action:'dockertagschange',scope:library,operation:op,payload:JSON.stringify(payload),csrf_token:window.csrf_token||''})}:{cache:'no-store'});
      const data=await res.json();if(!res.ok||data.error)throw Error(data.error||'Could not save tags.');
      // A General switch save can finish while the first manager GET is pending.
      if(recentVisibility&&data.revision===recentVisibility.previousRevision){
        data.settings.showPins=recentVisibility.enabled;data.revision=recentVisibility.revision;
      }
      recentVisibility=null;
      state=data;stale=false;dialog?.close();selected.clear();render();notify(success||'');
      renderPins(op==='pins'?success:'');
      document.dispatchEvent(new CustomEvent('gp-pins-saved',{detail:{scope:library,state}}));
      if(after)after();
    }catch(e){
      if(op==='manage'||op==='pins')stale=true;
      if(op==='pins'){
        const msg=pinsPanel.querySelector('[role=status]');msg.textContent=e.message+' ';
        msg.append(btn('Discard edits and reload',()=>{markPins(false);run();}));
      }else if(box)box.textContent=e.message;
      else if(op&&status)notify(e.message,true);
      else for(const panel of [root,pinsPanel])panel.replaceChildren(el('p',e.message),btn('Retry',()=>run()));
    }
    finally{busy=false;root.removeAttribute('aria-busy');pinsPanel.inert=false;}
  }
  function modal(title){
    dialog?.close();const d=el('dialog',undefined,'ctt-dialog');dialog=d;
    const head=el('div',undefined,'ctt-line');head.append(el('h3',title),btn('Close',()=>d.close()));d.append(head);
    const msg=el('div');msg.setAttribute('role','status');d.append(msg);d.onclose=()=>d.remove();root.append(d);d.showModal();return d;
  }
  function badge(t,container){
    const b=el('span',t.name,'ctt-badge');b.dataset.color=t.color||'neutral';
    if(container){const remove=btn('×',()=>run('assign',{names:[container],tags:[t.id],mode:'remove'},t.name+' removed from '+titleFor(container)+'.'));remove.setAttribute('aria-label','Remove '+t.name+' from '+titleFor(container));b.append(remove);}return b;
  }
  function swatch(color){
    const dot=el('span',undefined,'gp-tag-swatch');dot.dataset.color=color;dot.setAttribute('aria-hidden','true');return dot;
  }
  const colourName=c=>c[0].toUpperCase()+c.slice(1);
  const colourKeys=()=>state.palette?.colors||['blue','purple','green','orange','red','teal','pink'];
  const tagKey=name=>name.trim().replace(/[A-Z]/g,c=>c.toLowerCase()); // PHP strtolower
  // Mirror the server: reserve known and retained colours before distributing new ones.
  function previewColours(tags,automatic){
    const keys=colourKeys(),counts=new Map(keys.map(k=>[k,0])),saved=new Map(state.tags.map(t=>[t.id,t]));
    const least=()=>keys.reduce((a,b)=>counts.get(b)<counts.get(a)?b:a);
    function count(c){if(counts.has(c))counts.set(c,counts.get(c)+1);}
    tags.forEach(t=>{
      const old=saved.get(t.id),key=tagKey(t.name),category=state.palette?.categories?.[key];
      t.autoColor=counts.has(category)?category:t.choice==='auto'&&old?.choice==='auto'&&tagKey(old.name)===key?old.autoColor:null;
      count(t.choice==='auto'?t.autoColor:t.choice);
    });
    tags.forEach(t=>{if(t.choice==='auto'&&!t.autoColor){t.autoColor=least();count(t.autoColor);}});
    tags.forEach(t=>{
      if(!t.autoColor)t.autoColor=least();
      t.color=t.choice==='auto'?(automatic?t.autoColor:'neutral'):t.choice;
    });
  }
  function manage(){
    if(stale)return run(null,null,'',manage);
    const d=modal('Create and manage tags'),msg=d.querySelector('[role=status]');
    d.classList.add('ctt-library');d.setAttribute('aria-label','Create and manage tags');
    const live=state.containers.filter(c=>!c.missing),counts=new Map();
    live.forEach(c=>c.tags.forEach(id=>counts.set(id,(counts.get(id)||0)+1)));
    const count=id=>counts.get(id)||0;
    const body=el('div',undefined,'ctt-library-body'),list=el('div',undefined,'ctt-tag-list');
    const toggle=check('Automatically colour tags',true,refresh),track=el('span',undefined,'gui-switch');
    toggle.setAttribute('role','switch');track.append(toggle,el('span'));
    const auto=el('label');auto.append(track,el('strong','Automatically colour tags'));
    const add=input('text','New tag name'),addLine=el('div',undefined,'ctt-add');
    add.maxLength=40;add.placeholder='New tag name';add.oninput=refresh;
    add.onkeydown=e=>{if(e.key==='Enter'&&!e.isComposing){e.preventDefault();create();}};
    const addButton=btn('Add tag',create);addLine.append(add,addButton);
    const footer=el('div',undefined,'ctt-footer'),save=btn('Save changes',submit,'ctt-primary'),revert=btn('Revert',reset);
    body.append(auto,el('p','Turn off to use neutral colours. Colours you choose yourself are kept.'),addLine,list);
    footer.append(msg,revert,save);d.append(body,footer);
    let tags,pins,deleted,baseline,serial=0;
    const controls=new Map();
    function payload(){
      return {revision:state.revision,autoColor:toggle.checked,tags:tags.map(({id,name,choice})=>({id,name:name.trim(),choice})),pins,showPins:state.settings.showPins===true,deleted};
    }
    function reset(){
      tags=state.tags.map(t=>({...t,choice:t.choice||'auto'}));pins=(state.settings.pins||[]).filter(id=>tag(id));deleted=[];
      toggle.checked=state.settings.autoColor!==false;add.value='';baseline=JSON.stringify(payload());drawTags();body.scrollTop=0;
    }
    function dirty(){return !!add.value.trim()||JSON.stringify(payload())!==baseline;}
    async function close(){
      if(!busy&&(!dirty()||await window.gpConfirm({title:'Discard changes?',message:'You haven’t saved your changes to these tags.',confirmLabel:'Discard changes',cancelLabel:'Keep editing'})))d.close();
    }
    d.querySelector('button').onclick=close;d.oncancel=e=>{e.preventDefault();close();};
    const guard=e=>{if(d.open&&dirty()){e.preventDefault();e.returnValue=true;}};
    window.addEventListener('beforeunload',guard);d.addEventListener('close',()=>window.removeEventListener('beforeunload',guard));
    async function submit(){
      if(busy||!dirty())return;
      if(add.value.trim()&&!create())return;
      const names=new Set();
      for(const t of tags){
        const key=tagKey(t.name);
        if(!key||names.has(key)){msg.textContent=key?'Tag names must be unique.':'Enter a tag name.';controls.get(t.id).name.focus();return;}
        names.add(key);
      }
      d.inert=true;await run('manage',payload(),'Tags saved.');d.inert=false;
    }
    function create(){
      if(!add.value.trim())return;
      if(tags.length>=100){msg.textContent='Maximum of 100 tags reached.';return false;}
      const id='new-'+(++serial);tags.push({id,name:add.value.trim(),choice:'auto'});add.value='';drawTags();controls.get(id).name.focus();
      return true;
    }
    async function remove(t){
      if(!await window.gpConfirm({title:'Delete tag?',message:'Saving will remove “'+(t.name.trim()||tag(t.id)?.name||'New tag')+'” from all assignments, including missing items. No '+plural+' will be deleted.',confirmLabel:'Delete tag'}))return;
      if(tag(t.id))deleted.push(t.id);tags=tags.filter(x=>x!==t);pins=pins.filter(id=>id!==t.id);drawTags();
    }
    function refresh(){
      msg.textContent='';save.disabled=revert.disabled=!dirty();addButton.disabled=!add.value.trim();
      previewColours(tags,toggle.checked);
      tags.forEach(t=>{
        const {colour,picker}=controls.get(t.id),title=t.name.trim()||'New tag';
        const autoName='Automatic ('+colourName(toggle.checked?t.autoColor:'neutral')+')';
        picker.firstChild?.replaceChildren(swatch(toggle.checked?t.autoColor:'neutral'),autoName);
        const text=t.choice==='auto'?autoName:colourName(t.choice);
        colour.replaceChildren(swatch(t.color),text);colour.setAttribute('aria-label','Colour for '+title+': '+text);
      });
    }
    function drawTags(){
      list.replaceChildren();controls.clear();
      const sorted=[...tags].sort((a,b)=>count(b.id)-count(a.id)||a.name.localeCompare(b.name));
      if(!tags.length)list.append(el('p','Add a tag to get started.'));
      sorted.forEach(t=>{
        const row=el('div',undefined,'ctt-tag-row');row.dataset.id=t.id;
        const name=input('text','Tag name');name.maxLength=40;name.value=t.name;name.oninput=()=>{t.name=name.value;refresh();};
        const usage=el('span',count(t.id)+' assigned','ctt-count');
        const picker=el('div',undefined,'ctt-palette');picker.hidden=true;
        const colour=btn('',()=>{
          picker.hidden=!picker.hidden;colour.setAttribute('aria-expanded',String(!picker.hidden));
          picker.replaceChildren();if(picker.hidden)return;
          ['auto','neutral',...colourKeys()].forEach(key=>{
            const choice=btn(colourName(key),()=>{t.choice=key;colour.click();colour.focus();refresh();});
            choice.setAttribute('aria-pressed',String(t.choice===key));choice.prepend(swatch(key));picker.append(choice);
          });
          refresh();picker.scrollIntoView({block:'nearest'});
        },'ctt-colour');colour.setAttribute('aria-expanded','false');
        controls.set(t.id,{name,colour,picker});
        row.append(name,usage,colour,picker,btn('Delete',()=>remove(t),'ctt-delete'));list.append(row);
      });
      refresh();
    }
    reset();add.focus();
  }
  function picker(names,remove){
    const subject=names.length===1?titleFor(names[0]):names.length+' selected '+plural;
    const d=modal((remove?'Remove tags from ':'Add tags to ')+subject);
    d.classList.add('ctt-assign');
    const prompt=remove?'Search tags':'Search or create a tag';
    const q=input('search',prompt);q.placeholder=prompt;q.autocomplete='off';
    const choices=el('div',undefined,'ctt-choices'),ids=new Set(),options=new Map();
    const rows=state.containers.filter(c=>names.includes(c.key));
    const note=el('p'),msg=d.querySelector('[role=status]');note.setAttribute('aria-live','polite');
    const revision=state.revision;
    const byName=value=>state.tags.find(t=>t.name.toLowerCase()===value.toLowerCase());
    for(const t of state.tags){
      if(!rows.some(c=>c.tags.includes(t.id)===remove))continue;
      const checkbox=check(t.name,false,on=>{
        if(on){ids.add(t.id);q.value='';}else ids.delete(t.id);
        drawPicker();
      });
      const l=label(checkbox,t.name);checkbox.after(swatch(t.color));choices.append(l);options.set(t.id,l);
    }
    const create=btn('',()=>submit(true),'ctt-primary ctt-create');
    const save=btn('',()=>submit(false),'ctt-primary');
    const footer=el('div',undefined,'ctt-line');footer.append(save,create);
    d.append(q,note,choices,footer);
    function selection(){
      const value=q.value.trim(),exact=byName(value),picked=new Set(ids);
      if(!remove&&exact&&options.has(exact.id))picked.add(exact.id);
      return {value,exact,picked};
    }
    function drawPicker(){
      const {value,exact,picked}=selection();msg.textContent='';
      let matches=0;
      for(const [id,row] of options){
        const match=tag(id).name.toLowerCase().includes(value.toLowerCase());
        if(match)matches++;
        row.hidden=!match&&!ids.has(id);
      }
      const invalid=[...value].length>40||/[\x00-\x1f]/.test(value);
      const full=state.tags.length>=100;
      create.hidden=remove||!value||!!exact||invalid||full;
      create.textContent=create.hidden?'':'Create “'+value+'” and add'+(ids.size?' with selected tags':'');
      save.textContent=remove?'Remove tags':exact&&options.has(exact.id)&&!ids.has(exact.id)?'Add “'+exact.name+'”'+(ids.size?' with selected tags':''):'Add tags';
      save.disabled=!picked.size;save.hidden=!picked.size&&!create.hidden;
      note.textContent=!remove&&value&&!exact&&invalid?'Use up to 40 characters for a tag name.':
        !remove&&value&&!exact&&full?'You have 100 tags. Remove one before creating another.':
        !remove&&exact&&!options.has(exact.id)?'Already assigned to '+subject+'.':
        !options.size?(remove?'No tags to remove.':value?'':!state.tags.length?'Type a name to create your first tag.':'All existing tags are assigned. Type a new name to create another.'):
        !matches?'No matching tags.':'';
      note.hidden=!note.textContent;
    }
    async function submit(make){
      if(busy||!d.open||(make?create.hidden:save.disabled))return;
      const {value,exact,picked}=selection();
      if(make&&(remove||!value||exact))return;
      if(!picked.size&&!make)return;
      d.inert=true;
      try{
        if(remove)await run('assign',{names,tags:[...picked],mode:'remove'},'Tags removed.');
        else await run('addTags',{names,tags:[...picked],create:make?[value]:[],revision},'Tags saved.');
      }finally{d.inert=false;}
    }
    q.oninput=drawPicker;
    q.onkeydown=e=>{
      if(e.key!=='Enter'||e.isComposing)return;
      e.preventDefault();if(e.repeat)return;
      const {value,exact}=selection();
      if(!remove&&value&&!exact){if(!create.hidden)submit(true);return;}
      if(!save.disabled)submit(false);
    };
    drawPicker();q.focus();
  }
  async function fromCA(review){
    if(busy)return;
    busy=true;notify('Checking local categories…');
    try{
      const res=await fetch(api+'?action=dockertags&manager=1&catalogue=1&scope='+library,{cache:'no-store'});
      const fresh=await res.json();if(!res.ok||fresh.error)throw Error(fresh.error||'Could not read categories.');
      state=fresh;notify('');
    }catch(e){notify(e.message,true);return;}finally{busy=false;}

    const d=modal('Add tags from '+source),installed=state.containers.filter(c=>!c.missing);
    const scopes=[['empty','Only '+plural+' without tags'],['all','All '+plural]];if(selected.size)scopes.unshift(['selected','Selected '+plural]);
    const options=el('div',undefined,'ctt-choices'),counts=el('p'),excluded=new Set();let changes=[];
    const scope=select('Apply to',scopes,selected.size?'selected':review===true?'all':'empty',draw);
    const detail=select('Category detail',[['general','General'],['detailed','Detailed'],['both','Both']],library==='plugins'?'detailed':'general',()=>{excluded.clear();draw();});
    const categoriesOf=c=>c.choices?.[detail.value]||c.categories||[];
    const include=check('Include previously removed tags',false,draw);
    const apply=btn('Add tags',()=>run('accept',{selections:changes,detail:detail.value},'Added '+changes.reduce((n,c)=>n+c.tags.length,0)+' tags across '+changes.length+' '+plural+'.'),'ctt-primary');
    function draw(){
      const target=installed.filter(c=>scope.value==='all'||(scope.value==='selected'?selected.has(c.key):!c.tags.length));
      const candidates=target.map(c=>({name:c.key,tags:categoriesOf(c).filter(v=>!c.tags.some(i=>tag(i)?.name.toLowerCase()===v.toLowerCase())&&(include.checked||!(c.dismissed||[]).includes(v.toLowerCase())))}));
      const categories=[...new Set(candidates.flatMap(c=>c.tags))].sort();options.replaceChildren();
      const dots=new Map();
      function update(){
        changes=candidates.map(c=>({name:c.name,tags:c.tags.filter(v=>!excluded.has(v))})).filter(c=>c.tags.length);
        counts.textContent=changes.reduce((n,c)=>n+c.tags.length,0)+' new assignments across '+changes.length+' of '+target.length+' '+plural+'.';apply.disabled=!changes.length;
        const projected=new Map(state.tags.map(t=>[t.name.toLowerCase(),{...t}]));
        changes.forEach(c=>c.tags.forEach(name=>{if(!projected.has(name.toLowerCase()))projected.set(name.toLowerCase(),{name,choice:'auto'});}));
        previewColours([...projected.values()],state.settings.autoColor!==false);
        dots.forEach((dot,v)=>{dot.hidden=excluded.has(v);dot.dataset.color=projected.get(v.toLowerCase())?.color||'neutral';});
      }
      categories.forEach(v=>{
        const l=label(check(v,!excluded.has(v),on=>{if(on)excluded.delete(v);else excluded.add(v);update();}),v);
        const dot=swatch('neutral');dots.set(v,dot);l.firstChild.after(dot);options.append(l);
      });
      const unavailable=target.filter(c=>!categoriesOf(c).length).length;
      if(!categories.length)options.append(el('p',!target.length?'No items in this selection.':unavailable===target.length?'No matching categories. Use + to assign tags manually.':'No new categories to add. Existing tags are kept.'));
      if(unavailable&&categories.length)options.append(el('small',unavailable+' without a matching category. Use + to tag them manually.'));
      update();
    }
    const line=el('div',undefined,'ctt-line');line.append(scope,btn('Select all',()=>{excluded.clear();draw();}),btn('Select none',()=>{installed.forEach(c=>categoriesOf(c).forEach(t=>excluded.add(t)));draw();}));
    d.append(el('p',help+' Existing tags are kept.'));if(useCA)d.append(label(detail,'Category detail'));d.append(line,options,label(include,'Include previously removed tags'),counts,apply);draw();
  }
  function filtered(){return state.containers.filter(c=>{
    if(c.missing!==(mode==='missing'))return false;
    if(mode==='tagged'&&!c.tags.length||mode==='empty'&&c.tags.length||filter&&!c.tags.includes(filter))return false;
    return [c.name,c.repository,...c.tags.map(i=>tag(i)?.name)].join(' ').toLowerCase().includes(query.trim().toLowerCase());
  });}
  function draw(){
    const rows=filtered(),pages=Math.max(1,Math.ceil(rows.length/size));page=Math.min(page,pages);
    const visible=rows.slice((page-1)*size,page*size),table=el('table'),head=table.createTHead().insertRow();
    const all=check('Select this page',false,on=>{visible.forEach(c=>on?selected.add(c.key):selected.delete(c.key));draw();});
    all.disabled=!visible.length;const first=el('th');first.append(all);head.append(first,el('th',item),el('th',column),el('th','Tags'),el('th',''));
    const body=table.createTBody();
    function selection(){
      const n=visible.filter(c=>selected.has(c.key)).length;all.indeterminate=n>0&&n<visible.length;all.checked=n>0&&n===visible.length;
      bulk.replaceChildren();bulk.hidden=!selected.size;if(!selected.size)return;
      bulk.append(el('strong',selected.size+' selected'));
      if(all.checked&&rows.length>selected.size)bulk.append(btn('Select all '+rows.length+' matches',()=>{rows.forEach(c=>selected.add(c.key));draw();}));
      if(mode==='missing')bulk.append(btn('Remove assignments',async()=>{
        const names=[...selected];
        if(await window.gpConfirm({title:'Remove assignments?',message:'Remove stored assignments for '+names.join(', ')+'?',confirmLabel:'Remove assignments'}))
          run('cleanup',{names},'Missing assignments removed.');
      }));
      else bulk.append(btn('Add tags',()=>picker([...selected],false)),btn('Remove tags',()=>picker([...selected],true)),btn('Add from '+source,fromCA));
      bulk.append(btn('Clear selection',()=>{selected.clear();draw();}));
    }
    visible.forEach(c=>{
      const row=body.insertRow();row.insertCell().append(check('Select '+c.name,selected.has(c.key),on=>{if(on)selected.add(c.key);else selected.delete(c.key);selection();}));
      const name=el('div',undefined,'ctt-name'),icon=el('i',undefined,'fa fa-'+iconClass);name.append(icon);
      if(c.icon){const img=el('img');img.alt='';img.onload=()=>icon.replaceWith(img);img.src=c.icon;}
      const title=el('div');title.append(el('strong',c.name),el('small',c.repository));name.append(title);row.insertCell().append(name);row.insertCell().textContent=c.repository;
      const tags=row.insertCell();c.tags.forEach(i=>{const t=tag(i);if(t)tags.append(badge(t,c.missing?null:c.key));});if(!c.tags.length)tags.append(el('small','Untagged'));
      const action=row.insertCell();if(!c.missing){const plus=btn('+',()=>picker([c.key],false),'ctt-plus');plus.setAttribute('aria-label','Add tags to '+c.name);action.append(plus);}
    });
    const wrap=el('div',undefined,'ctt-scroll');wrap.append(table);results.replaceChildren(wrap);if(!rows.length)results.append(el('p','No matching '+plural+'.'));
    const pager=el('div',undefined,'ctt-line'),prev=btn('Previous',()=>{page--;draw();}),next=btn('Next',()=>{page++;draw();});prev.disabled=page===1;next.disabled=page===pages;
    pager.append(el('span',rows.length?`${(page-1)*size+1}–${(page-1)*size+visible.length} of ${rows.length}`:'0 '+plural),select('Rows per page',[10,20,50].map(n=>[n,n+' per page']),size,v=>{size=Number(v);page=1;draw();}),prev,el('span',`Page ${page} of ${pages}`),next);results.append(pager);selection();
  }
  function render(){
    const line=el('div',undefined,'ctt-line');line.append(el('h3',item+' tags'),btn('Add tags from '+source,fromCA,'ctt-primary'),btn('Create and manage tags',manage));
    status=el('div');status.setAttribute('role','status');root.replaceChildren(line,el('p','Tag assignments save immediately on this server.'),status);
    const missing=state.containers.filter(c=>c.missing).length,views=[['all','All installed'],['tagged','Tagged'],['empty','Untagged']];if(missing)views.push(['missing','Missing ('+missing+')']);else if(mode==='missing')mode='all';
    if(!tag(filter))filter='';const search=input('search','Search '+plural);search.placeholder='Search '+plural+' or tags';search.value=query;
    function reset(){page=1;selected.clear();draw();}search.oninput=()=>{query=search.value;reset();};
    const controls=el('div',undefined,'ctt-line');controls.append(search,select('Filter by tag',[['','All tags'],...state.tags.map(t=>[t.id,t.name])],filter,v=>{filter=v;reset();}),select('Show '+plural,views,mode,v=>{mode=v;reset();}));
    const auto=check('Suggest tags from '+source,state.settings.autoSuggestions,on=>run('settings',{autoSuggestions:on},'Suggestion preference saved.'));
    controls.append(label(auto,'Suggest tags from '+source));root.append(controls);
    if(auto.checked&&state.suggestions.length)controls.append(btn('Review '+state.suggestions.length+' matches',()=>fromCA(true)));
    if(state.restoreSuggestions.length){const review=el('details');review.append(el('summary',state.restoreSuggestions.length+' possible matches for missing containers'));state.restoreSuggestions.forEach(r=>review.append(btn('Move tags from '+r.from+' to '+r.to,()=>run('restore',r,'Tags restored.'))));root.append(review);}
    bulk=el('div',undefined,'ctt-line ctt-bulk');results=el('div');root.append(bulk,results);draw();
  }
  // The picker owns a separate draft. Saving visibility never discards the order.
  let pinsPanel,showPanel,recentVisibility,pinsDirty=false,pinsSaving=false;
  function markPins(dirty){
    if(dirty===pinsDirty)return;
    pinsDirty=dirty;
    if(dirty)drafts.add(library);else drafts.delete(library);
    document.dispatchEvent(new CustomEvent('gp-pins-dirty',{detail:{scope:library,dirty}}));
  }
  function renderPins(message=''){
    const current=state.containers.filter(c=>!c.missing),counts=new Map();
    current.forEach(c=>c.tags.forEach(id=>counts.set(id,(counts.get(id)||0)+1)));
    const count=id=>counts.get(id)||0;
    const tags=[...state.tags].sort((a,b)=>count(b.id)-count(a.id)||a.name.localeCompare(b.name,undefined,{numeric:true}));
    let pins=(state.settings.pins||[]).filter(id=>tag(id)),dragged;
    const enabled=check('Show quick filters',state.settings.showPins===true,update),track=el('span',undefined,'gui-switch');
    enabled.setAttribute('role','switch');track.append(enabled,el('span'));
    const toggle=el('label');toggle.append(track,el('strong','Show quick filters'));
    const heading=el('div',undefined,'ctt-line');heading.append(el('h3','Quick filters'),toggle);
    const preview=el('div',undefined,'ctt-preview');preview.setAttribute('aria-label','Quick filters preview');
    const hint=el('p'),msg=el('div');msg.setAttribute('role','status');msg.textContent=message;
    const tools=el('div',undefined,'ctt-line'),list=el('div',undefined,'ctt-filter-list');
    const search=input('search','Search tags');search.placeholder='Search tags';search.autocomplete='off';
    const save=btn('Save changes',submit,'ctt-primary'),revert=btn('Revert',()=>renderPins());
    const footer=el('div',undefined,'ctt-footer');footer.append(msg,revert,save);
    const selection=()=>JSON.stringify([enabled.checked,pins]);
    const baseline=selection();
    pinsPanel.replaceChildren(heading,hint,preview);
    function selectMany(next){if(next.length&&!pins.length)enabled.checked=true;pins=next;search.value='';drawList();}
    const most=btn('Select most used',()=>selectMany(tags.filter(t=>count(t.id)>0).slice(0,5).map(t=>t.id)));
    most.title='Select up to five tags with the most assignments';most.disabled=!tags.some(t=>count(t.id)>0);
    if(tags.length>=8)tools.append(search);
    if(tags.length){
      tools.append(btn('Select all',()=>selectMany([...new Set([...pins,...tags.map(t=>t.id)])])),most,btn('Clear selection',()=>selectMany([])));
      pinsPanel.append(tools,list);
    }else{
      const empty=el('div',undefined,'ctt-line');
      empty.append(btn('Add tags from '+source,async()=>{if(await showPanel(1))fromCA();}),btn('Create tags',async()=>{if(await showPanel(1))manage();}));
      pinsPanel.append(empty);
    }
    pinsPanel.append(footer);
    function update(){
      markPins(selection()!==baseline);save.disabled=revert.disabled=!pinsDirty;
      if(pinsDirty)msg.textContent='';
      hint.textContent=!tags.length?'Create or import tags first, then choose which ones to show above your '+plural+'.':
        !enabled.checked?'Quick filters are hidden. Turn them on to show your selected tags above your '+plural+'.':
        'Tick the tags you’d like above your '+plural+'. Drag the selected tags or use the arrows to change their order.';
      preview.replaceChildren();
      function chip(name,n,colour){
        const node=el('span',name,'ctt-preview-chip');if(colour)node.prepend(swatch(colour));node.append(el('small',n));preview.append(node);
      }
      if(pins.length){
        chip('All',current.length);
        pins.forEach(id=>chip(tag(id).name,count(id),tag(id).color||'neutral'));
        chip('Untagged',current.filter(c=>!c.tags.length).length,'neutral');
      }else if(tags.length)preview.append(el('small','Select a tag to preview the buttons.'));
    }
    function move(i,j){
      if(i<0||j<0||j>=pins.length||i===j)return;
      const [id]=pins.splice(i,1);pins.splice(j,0,id);drawList(id);
    }
    function drawList(focus){
      const q=search.value.trim().toLowerCase();list.replaceChildren();let active;
      function group(title,entries){
        const matches=entries.filter(t=>t.name.toLowerCase().includes(q));if(!matches.length)return;
        list.append(el('h4',title+' ('+matches.length+')'));
        for(const t of matches){
          const i=pins.indexOf(t.id),selected=i!==-1,row=el('div',undefined,'ctt-filter-row');row.dataset.id=t.id;
          const pin=check('Quick filter for '+t.name,selected,on=>{
            if(on){if(!pins.length)enabled.checked=true;pins.push(t.id);}else pins.splice(i,1);
            drawList(t.id);
          });
          if(focus===t.id)active=pin;
          const choice=el('label');choice.append(pin,swatch(t.color||'neutral'),el('span',t.name));
          row.append(choice,el('small',count(t.id)+' assigned'));
          if(selected){
            const arrows=el('div',undefined,'ctt-arrows'),grip=el('span',undefined,'ctt-grip fa fa-bars');
            grip.draggable=!q;grip.title=q?'Clear the search to reorder':'Drag to reorder';
            grip.ondragstart=e=>{dragged=t.id;e.dataTransfer.setData('text/plain',t.id);e.dataTransfer.effectAllowed='move';};
            grip.ondragend=()=>{dragged=null;};
            row.ondragover=e=>{if(dragged){e.preventDefault();row.classList.add('ctt-over');}};
            row.ondragleave=()=>row.classList.remove('ctt-over');
            row.ondrop=e=>{if(dragged){e.preventDefault();row.classList.remove('ctt-over');move(pins.indexOf(dragged),i);dragged=null;}};
            const up=btn('↑',()=>move(i,i-1)),down=btn('↓',()=>move(i,i+1));
            up.setAttribute('aria-label','Move up '+t.name);down.setAttribute('aria-label','Move down '+t.name);
            up.disabled=!i||!!q;down.disabled=i===pins.length-1||!!q;
            arrows.append(grip,up,down);row.append(arrows);
          }
          list.append(row);
        }
      }
      group('Selected',pins.map(tag));group('Available',tags.filter(t=>!pins.includes(t.id)));
      if(!list.children.length)list.append(el('p','No matching tags.'));
      update();active?.focus({preventScroll:true});
    }
    search.oninput=()=>{drawList();list.scrollTop=0;};
    async function submit(){
      if(!pinsDirty||pinsSaving||busy)return;
      pinsSaving=true;pinsPanel.inert=true;msg.textContent='Saving…';
      try{
        await run('pins',{revision:state.revision,pins,showPins:enabled.checked},'Quick filters saved.');
      }finally{pinsSaving=false;pinsPanel.inert=false;}
    }
    drawList();
  }
  function init(){
    root=document.getElementById('cts-'+library+'-tags');if(!root)return;
    const tabs=document.getElementById(prefix+'tabs');if(!tabs)return;
    pinsPanel=el('div',undefined,'ctt-manager ctt-pin-picker');pinsPanel.id=prefix+'filters';root.after(pinsPanel);
    const panels=[document.getElementById(prefix+'general'),root,pinsPanel,document.getElementById(prefix+'quick')].filter(Boolean);
    tabs.setAttribute('role','group');tabs.setAttribute('aria-label',item+' settings');root.classList.add('ctt-manager');tabs.classList.add('ctt-tabs');
    showPanel=async index=>{
      if(index!==2&&pinsDirty){
        if(pinsSaving||!await window.gpConfirm({title:'Discard changes?',message:'You haven’t saved your quick filters.',confirmLabel:'Discard changes',cancelLabel:'Keep editing'}))return false;
        renderPins();
      }
      panels.forEach((p,i)=>{p.hidden=i!==index;tabs.children[i].setAttribute('aria-pressed',String(i===index));});
      if((index===1||index===2)&&(!state||stale)&&!busy&&!pinsDirty){
        root.textContent='Loading '+plural+'…';pinsPanel.textContent='Loading tags…';await run();
      }
      return true;
    };
    ['General',item+' tags','Quick filters','Favourites'].slice(0,panels.length).forEach((s,i)=>tabs.append(btn(s,()=>showPanel(i))));
    document.addEventListener('gp-pins-open',e=>{if(e.detail?.scope===library)showPanel(2);});
    document.addEventListener('gp-pins-enabled',e=>{
      const detail=e.detail;if(detail?.scope!==library)return;
      if(busy){recentVisibility=detail;return;}
      if(!state||pinsDirty||state.revision!==detail.previousRevision){stale=true;return;}
      state.settings.showPins=detail.enabled;state.revision=detail.revision;renderPins();
    });
    const view=location.hash==='#'+library?new URLSearchParams(location.search).get('view'):null;
    showPanel(view==='tags'?1:view==='filters'?2:0);
  }
  init();
  }
  function init(){['docker','vms','shares','plugins'].forEach(createManager);}
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
