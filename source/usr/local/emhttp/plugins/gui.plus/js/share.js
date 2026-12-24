/* GUI Plus: Share settings and activate saved GUI Plus tabs. GPL-3.0. */
(function () {
  'use strict';
  var S = function () { return window.ctsSettings; };
  var esc = function (s) { return S().esc(s); };
  var importFile = null, generation=0, syncGeneration=0, importGeneration=0;
  function pending(){return S().pending();}
  function hasSelection(pick){return pick.servers.length||pick.tabs.length||pick.bar;}
  function guard(){
    if(!pending()&&!window.guiBannersSettings?.dirty?.())return true;
    S().msg('Save or discard your changes first.', 'warn');return false;
  }

  function commandInfo(t){
    const seconds=Math.min(60,Math.max(0,Math.trunc(Number(t.countdown)||0)));
    return (seconds?`Countdown: ${seconds}s`:'No countdown. Runs immediately on click.')+
      '\nOpen afterwards: '+(t.then||'Nothing')+'\nCommand:\n'+String(t.command||'').replace(/\r/g,'');
  }
  function reviewText(cfg,pick,sync){
    const commands=cfg.tabs.filter(t=>t.type==='command'&&pick.tabs.includes(t.id));
    if(!commands.length)return '';
    const rule=sync?'Selected command tabs will be hidden on the receiving server, unless it already shows an identical one.':'New or modified command tabs will be hidden.';
    return '\n\nCommands run as root. '+rule+' Review them in Custom tabs before showing them in Menu bar.'+
      commands.map(t=>'\n\n'+t.label+'\n'+commandInfo(t)).join('');
  }
  function tree(cfg) {
    var h = '<div class="cts-tree">';
    h += '<div class="cts-group">Servers</div>';
    if (!cfg.servers.length) h += '<p class="cts-help">None</p>';
    cfg.servers.forEach(function (s) {
      const info=[s.url,s.mac&&'MAC: '+s.mac,s.wakeVia&&'Wake via: '+s.wakeVia,s.wakeFirst&&'Wake first',s.sshHost&&'SSH host: '+s.sshHost].filter(Boolean);
      h += '<label><input type="checkbox" data-pick="servers" value="' + esc(s.id) + '" checked> ' + esc(s.name) +
        ' <small>'+info.map(esc).join(' · ')+'</small><small data-required hidden> Required by a selected shortcut.</small></label>';
    });
    h += '<div class="cts-group">Tabs</div>';
    if (!cfg.tabs.length) h += '<p class="cts-help">None</p>';
    cfg.tabs.forEach(function (t) {
      const cmd=t.type==='command',server=t.type==='server'?cfg.servers.find(s=>s.id===t.server):null;
      const target=server?server.name+' · '+server.url:t.type==='page'?t.pageId:t.url;
      h += '<label><input type="checkbox" data-pick="tabs" value="' + esc(t.id) + '"' + (cmd ? '' : ' checked') +
           (server?' data-server="'+esc(server.id)+'"':'')+'> ' + esc(t.label) + ' <small>(' + esc(t.type) + ')</small>' +
           (cmd ? ' <span class="cts-warn">Runs as root. Only select trusted commands.</span><small data-command hidden style="white-space:pre-wrap;overflow-wrap:anywhere">\n'+esc(commandInfo(t))+'</small>' : ' <small>'+esc(target||'')+'</small>') + '</label>';
    });
    if (cfg.bar && (cfg.bar.order.length || cfg.bar.hidden.length)) {
      h += '<div class="cts-group">Menu bar</div>';
      h += '<label><input type="checkbox" data-pick-bar checked> Menu layout and page options</label>';
    }
    return h + '</div>';
  }
  function dependencies(box){
    const required=new Set($(box).find('[data-server]:checked').map(function(){return this.dataset.server;}).get());
    $(box).find('[data-pick=servers]').each(function(){
      const linked=required.has(this.value);
      if(linked&&!this.disabled){this.dataset.beforeLink=String(this.checked);this.checked=true;}
      if(!linked&&this.disabled&&this.dataset.beforeLink)this.checked=this.dataset.beforeLink==='true';
      this.disabled=linked;$(this).siblings('[data-required]').prop('hidden',!linked);
    });
    $(box).find('[data-pick=tabs]').each(function(){$(this).siblings('[data-command]').prop('hidden',!this.checked);});
  }
  function picked(box) {
    var p = {servers: [], tabs: [], bar: $(box).find('[data-pick-bar]').prop('checked') ? 1 : 0};
    $(box).find('[data-pick]:checked').each(function () { p[$(this).data('pick')].push(this.value); });
    return p;
  }

  function destination(s){
    try{return s.sshHost||new URL(s.url).hostname;}catch(_){return s.sshHost||'Invalid address';}
  }
  function render() {
    generation++;importFile=null;
    var saved = S().saved(), changed = pending();
    var self = S().selfIds();
    var h = '';
    h += '<p id="gp-copy-pending" class="cts-warn"'+(changed?'':' hidden')+'>Save or discard changes before copying settings.</p>';

    h += '<div class="gui-card"><h3>Export or sync</h3><p class="cts-help">Server shortcuts include the server’s connection details. New or changed commands stay hidden until you enable them on the receiving server.</p>' + '<div id="cts-pick">' + tree(JSON.parse(saved || '{"servers":[],"tabs":[]}')) + '</div>';

    h += '<input type="button" id="cts-export" value="Download export"' + (changed ? ' disabled' : '') + '></div>';
    h += '<div class="gui-card"><h3>Sync to other servers</h3>';
    h += '<p class="cts-help">Choose destinations for the selection above. Each needs GUI Plus, a verified SSH host key and root SSH key access.</p>';
    var others = JSON.parse(saved || '{"servers":[]}').servers.filter(function (s) { return self.indexOf(s.id) < 0; });
    if (!others.length) {
      h += '<p class="cts-help">Add a destination under Other servers first.</p>';
    } else {
      h += '<table class="cts-sync"><tbody>';
      others.forEach(function (s) {
        h += '<tr data-sid="' + esc(s.id) + '"><td><label><input type="checkbox" class="cts-sync-to"> ' + esc(s.name) + ' · '+esc(destination(s))+'</label></td><td class="cts-sync-state"></td></tr>';
      });
      h += '</tbody></table>';
      h += '<p><label><input type="radio" name="cts-mode" value="merge" checked> Merge — keep other tabs and servers</label><br>' +
           '<label><input type="radio" name="cts-mode" value="replace"> Replace — remove other tabs and servers</label></p>';
      h += '<p><input type="button" id="cts-sync" value="Sync"' + (changed ? ' disabled' : '') + '></p>';
    }

    h += '</div><div class="gui-card"><h3>Import from a file</h3><p class="cts-help">Choose a GUI Plus export, then review the items before importing.</p>';
    h += '<input type="file" aria-label="GUI Plus export" id="cts-import-file" accept=".json,application/json"'+(changed?' disabled':'')+'><div id="cts-import-box"></div></div>';
    $('#cts-share').html(h);dependencies('#cts-pick');
  }

  function mode() { return $('input[name="cts-mode"]:checked').val() || 'merge'; }

  function selectedRows(){return $('.cts-sync tr').filter(function(){return $(this).find('.cts-sync-to').prop('checked');});}
  function selection(){return JSON.stringify([picked('#cts-pick'),mode(),selectedRows().map(function(){return this.dataset.sid;}).get()]);}
  function invalidate(){
    syncGeneration++;
    $('.cts-sync-state [data-wake-sync]').remove();
    $('.cts-sync-state[data-waking]').removeAttr('data-waking').text('Selection changed. Review and sync again.');
  }
  function valid(job){
    return job.generation===generation&&job.sync===syncGeneration&&job.revision===S().revision()&&
      job.selection===selection()&&!pending()&&!window.guiBannersSettings?.dirty?.();
  }
  function approval(job,targets,wake){
    const replace=job.mode==='replace';
    const choice=replace?'Replace tabs and servers on '+targets+'? Unselected entries will be removed.':'Merge the selected settings into '+targets+'?';
    return window.gpConfirm({title:wake?'Wake and sync?':'Sync settings?',confirmLabel:wake?(replace?'Wake and replace':'Wake and merge'):(replace?'Replace':'Merge'),
      message:(wake?'Wake '+targets+' and wait for it to come online.\n':'')+choice+reviewText(JSON.parse(S().saved()),job.pick,true)});
  }
  function syncOne(row,job) {
    const sid=row.attr('data-sid'),cell=row.find('.cts-sync-state');
    if(!valid(job)||!row[0].isConnected||!row.find('.cts-sync-to').prop('checked'))return null;
    cell.removeAttr('data-waking').html('<i class="fa fa-spinner fa-spin"></i> Syncing…');
    return S().post({action:'sync',revision:job.revision,server:sid,pick:JSON.stringify(job.pick),mode:job.mode}).done(r=>{
      const icon=r.state==='synced'?'fa-check green-text':'fa-exclamation-triangle orange-text';
      cell.html('<i class="fa '+icon+'"></i> '+esc(r.message));
      if(r.canWake&&valid(job)){
        const b=$('<input type="button" data-wake-sync value="Wake and sync">').on('click',async()=>{
          if(!valid(job)||!b[0].isConnected)return;
          b.prop('disabled',true);
          if(!await approval(job,row.find('label').text().trim(),true)){b.prop('disabled',false);return;}
          if(valid(job)&&b[0].isConnected)wakeThenSync(row,job);
        });
        cell.append(' ').append(b);
      }
    }).fail(x=>cell.text(x.responseJSON?.error||'Sync failed.'));
  }
  function wakeThenSync(row,job) {
    const sid=row.attr('data-sid'),cell=row.find('.cts-sync-state'),started=Date.now();
    const active=()=>{
      if(cell.attr('data-waking')!==String(job.sync))return false;
      if(valid(job)&&row[0].isConnected&&row.find('.cts-sync-to').prop('checked'))return true;
      cell.removeAttr('data-waking').text('Sync cancelled. Review the selection again.');return false;
    };
    const stop=message=>{if(active())cell.removeAttr('data-waking').text(message);};
    cell.attr('data-waking',job.sync).html('<i class="fa fa-spinner fa-spin"></i> Waking…');
    S().post({action:'wakeserver',revision:job.revision,server:sid}).done(r=>{
      if(!r.ok){stop(r.message);return;}
      (function poll(){
        if(!active())return;
        S().post({action:'serverup',revision:job.revision,server:sid}).done(u=>{
          if(!active())return;
          if(u.up){setTimeout(()=>{if(active())syncOne(row,job);},5000);return;}
          if(Date.now()-started>180000){stop('It hasn’t woken after 3 minutes.');return;}
          cell.text('Waking… '+Math.round((Date.now()-started)/1000)+' s');setTimeout(poll,3000);
        }).fail(()=>stop('Sync cancelled. Reload and review the destination.'));
      })();
    }).fail(()=>stop('Wake cancelled. Reload and review the destination.'));
  }
  function bind() {
    $('#cts-share').on('change','#cts-pick input,.cts-sync-to,[name=cts-mode]',()=>{dependencies('#cts-pick');invalidate();});
    $('#cts-share').on('change','#cts-import-pick input,[name=cts-imode]',()=>{dependencies('#cts-import-pick');importGeneration++;});
    $('#cts-share').on('click', '#cts-sync', async function () {
      if(!guard())return;
      const pick=picked('#cts-pick'),m=mode(),rows=selectedRows();
      if(!hasSelection(pick)){S().msg('Select items to sync.', 'err');return;}
      if(m==='replace'&&!pick.servers.length&&!pick.tabs.length){S().msg('Use Merge to copy only the menu layout.', 'err');return;}
      if(!rows.length){S().msg('Select a destination server.', 'err');return;}
      invalidate();
      const targets=rows.map(function(){return $(this).find('label').text().trim();}).get().join(', ');
      const job={pick,mode:m,selection:selection(),generation,sync:syncGeneration,revision:S().revision()};
      if(!await approval(job,targets,false)||!valid(job))return;
      let i=0;
      (function next(){if(i<rows.length)syncOne($(rows[i++]),job)?.always(next);})();
    });

    $('#cts-share').on('click', '#cts-export', function () {
      if(!guard())return;
      var pick = picked('#cts-pick');
      if(!hasSelection(pick)){S().msg('Select items to export.', 'err');return;}
      S().post({action: 'export', revision:S().revision(), pick: JSON.stringify(pick)}).done(function (r) {
        var a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([r.file], {type: 'application/json'}));
        a.download = 'gui-plus-' + new Date().toISOString().slice(0, 10) + '.json';
        document.body.appendChild(a); a.click(); a.remove();setTimeout(()=>URL.revokeObjectURL(a.href),1000);
      }).fail(()=>S().msg('Export failed. Reload and review your selection.', 'err'));
    });

    $('#cts-share').on('change', '#cts-import-file', function () {
      invalidate();importFile=null;$('#cts-import-box').empty();const readId=++generation;
      var f = this.files && this.files[0];
      if (!f) return;
      if (f.size > 1048576) { S().msg('That file is too large to be an export.', 'err'); return; }
      var rd = new FileReader();
      rd.onload = function () {
        if(readId!==generation)return;
        var data;
        try { data = JSON.parse(rd.result); } catch (e) { S().msg('Choose a settings file exported from GUI Plus.', 'err'); return; }
        if (!data || !Array.isArray(data.tabs) || !Array.isArray(data.servers)) { S().msg('Choose a settings file exported from GUI Plus.', 'err'); return; }
        if(data.format!==1){S().msg('Unsupported export version. No changes made.', 'err');return;}
        if(data.bar&&(!Array.isArray(data.bar.order)||!Array.isArray(data.bar.hidden))){S().msg('Invalid menu layout.', 'err');return;}
        if([...data.tabs,...data.servers].some(item=>!item||typeof item.id!=='string'||!(/^[st][a-f0-9]{10}$/).test(item.id))){S().msg('Invalid tab or server in this file.', 'err');return;}
        if(data.tabs.some(t=>t.type==='command'&&(typeof t.command!=='string'||(t.countdown!=null&&!Number.isInteger(t.countdown))||(t.then!=null&&typeof t.then!=='string')))){
          S().msg('Check the command settings in this file.', 'err');return;
        }
        importFile = rd.result;
        var h = '<p>Select items to import. Server shortcuts include the server’s connection details.</p><div id="cts-import-pick">' + tree(data) + '</div>' +
          '<p><label><input type="radio" name="cts-imode" value="merge" checked> Merge</label> ' +
          '<label><input type="radio" name="cts-imode" value="replace"> Replace all my tabs and servers</label></p>' +
          '<p><input type="button" id="cts-import-go" value="Import"></p>';
        $('#cts-import-box').html(h);dependencies('#cts-import-pick');

      };
      rd.readAsText(f);
    });

    $('#cts-share').on('click', '#cts-import-go', async function () {
      if(!guard()||!importFile)return;
      if(!hasSelection(picked('#cts-import-pick'))){S().msg('Select items to import.', 'err');return;}
      var m = $('input[name="cts-imode"]:checked').val();
      const incoming=picked('#cts-import-pick');
      if(m==='replace'&&!incoming.servers.length&&!incoming.tabs.length){S().msg('Use Merge to import only the menu layout.', 'err');return;}
      const reviewed=generation, revision=S().revision(),version=importGeneration;
      if(!await window.gpConfirm({title:'Import settings?',confirmLabel:m==='replace'?'Replace':'Merge',
        message:(m==='replace'?'Replace all tabs and servers with the selected items?':'Merge the selected items into this server?')+reviewText(JSON.parse(importFile),incoming,false)}))return;
      if(reviewed!==generation||version!==importGeneration||revision!==S().revision()||!guard()||
         JSON.stringify(incoming)!==JSON.stringify(picked('#cts-import-pick'))||m!==$('input[name="cts-imode"]:checked').val())return;
      invalidate();importGeneration++;
      S().post({action: 'import', revision, file: importFile, pick: JSON.stringify(incoming), mode: m}).done(function (r) {
        S().msg('Imported.' + (r.errors.length ? '<br>' + r.errors.map(esc).join('<br>') : ' Reloading\u2026'), r.errors.length ? 'err' : 'ok');
        if (!r.errors.length) setTimeout(function () { location.hash = 'share'; location.reload(); }, 600);
        else S().reload();
      }).fail(function (x) { S().msg(esc((x.responseJSON && x.responseJSON.error) || 'Import failed.'), 'err'); });
    });
  }

  /* ---------- Saved GUI Plus tabs ---------- */

  function bindActivation() {
    $('#gp-activate-tabs').on('click',function(){
      if(!guard())return;
      S().post({action:'activateTabs',revision:S().revision()}).done(()=>location.reload())
        .fail(()=>S().msg('Could not activate tabs. Refresh and try again.', 'err'));
    });
  }

  window.ctsShareRender = render;
  $(function () { bind(); bindActivation(); });
})();
