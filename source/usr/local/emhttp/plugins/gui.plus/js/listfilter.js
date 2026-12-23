/* GUI Plus: filters for Docker, VMs, Shares and Plugins. GPL-3.0.
 *
 * Loaded only on those pages, and only when the option is on. Unraid redraws
 * the whole table after every start, stop or update, so the filter watches
 * for redraws and applies itself again each time.
 *
 * Relies on Unraid 7.4's markup:
 *   Docker  tbody#docker_list, one <tr class="sortable"> per container, name
 *           in td.ct-name .appname (inside a.exec when it has a template).
 *   VMs     tbody#kvm_list, a <tr parent-id="N" class="sortable"> per VM with
 *           the name in td.vm-name .inner > a, followed by its details row
 *           <tr child-id="N">.
 */
(function () {
  'use strict';
  var PAGES = {
    docker: {list: '#docker_list', table: '#docker_containers', name: 'td.ct-name .appname', link: 'a.exec',
             what: 'containers', placeholder: 'Filter by name  ( / )'},
    vms:    {list: '#kvm_list', table: '#kvm_table', name: 'td.vm-name .inner > a', link: null,
             what: 'VMs', placeholder: 'Filter by name  ( / )'}
  };
  PAGES.shares = {list: '#shareslist', table: 'table.share_status', name: 'a[href*="/Share?name="]', link: null, what: 'shares', placeholder: 'Filter by name  ( / )'};
  PAGES.plugins = {list: '#plugin_list', table: '#plugin_table', name: '.desc_readmore strong:first', link: null, what: 'plugins', placeholder: 'Filter by name  ( / )'};
  var cfg = PAGES[window.CTS_FILTER_PAGE] || null;
  var rowTags = window.CTS_FILTER_PAGE==='docker'&&window.gpRowTags;
  var features = window.CTS_FILTER_FEATURES || {};
  const chains = window.CTS_FILTER_PAGE==='docker' && window.gpDockerLinks;
  function enabled(key) { return (!chains || window.CTS_FILTER_ON) && features[key] !== false; }
  const linkURL='/GPExplore#tool=applications';
  let chainLayout=false,chainIndex=new Map(),chainFocus='',previousTerm='',chainSeq=0,chainPopup,chainAnchor,chainTimer;
  function setChain(name){
    if(!chainFocus&&name){previousTerm=input.val();input.val('');}
    if(chainFocus&&!name)input.val(previousTerm);
    chainFocus=name;
  }
  function manageLink(name){
    return $('<a class="localURL">').attr('href',linkURL+'&container='+encodeURIComponent(name)).text('Manage relationships');
  }
  function hideChain(){
    clearTimeout(chainTimer);
    if(chainAnchor)chainAnchor.setAttribute('aria-expanded','false');
    chainPopup?.remove();chainPopup=chainAnchor=null;
  }
  function leaveChain(){
    clearTimeout(chainTimer);chainTimer=setTimeout(()=>{
      if(!chainPopup?.matches(':hover,:focus-within')&&!chainAnchor?.matches(':hover,:focus'))hideChain();
    },180);
  }
  function showChain(anchor){
    clearTimeout(chainTimer);
    if(chainAnchor===anchor)return;
    hideChain();const name=anchor.dataset.container,entry=chainIndex.get(name);if(!entry)return;
    const pop=$('<div class="gp-chain-pop" role="group">').attr('aria-label','Relationships for '+name);
    pop.append($('<strong>').text(name));
    for(const [label,peers] of [['Depends on',entry.depends],['Used by',entry.usedBy]]){
      if(!peers.size)continue;
      pop.append($('<b>').text(label));
      [...peers].sort().forEach(n=>pop.append($('<span>').text(n)));
    }
    const manage=manageLink(name).prepend('<i class="fa fa-link" aria-hidden="true"></i>');
    pop.append(manage).on('mouseleave focusout',leaveChain).on('mouseenter focusin',()=>clearTimeout(chainTimer));
    pop.on('keydown',e=>{
      if(e.key==='Tab'){
        const back=e.shiftKey;anchor.focus({preventScroll:true});hideChain();if(back)e.preventDefault();
      }
    });
    chainAnchor=anchor;chainPopup=pop[0];anchor.setAttribute('aria-expanded','true');
    document.body.append(chainPopup);
    const rect=anchor.getBoundingClientRect();
    chainPopup.style.left=Math.max(8,Math.min(rect.left,innerWidth-chainPopup.offsetWidth-8))+'px';
    chainPopup.style.top=Math.max(8,rect.bottom+chainPopup.offsetHeight+12<=innerHeight?rect.bottom+3:rect.top-chainPopup.offsetHeight-3)+'px';
  }
  function chainBadge(row,name,paused){
    const cell=row.querySelector('td.ct-name');if(!cell)return;
    const status=cell.querySelector('.state'),entry=chainIndex.get(name);
    let btn=cell.querySelector('.gp-chain-button');
    if(btn&&(!entry||btn.dataset.container!==name||btn.dataset.version!==String(chainSeq))){btn.remove();btn=null;chainLayout=true;}
    if(!entry)return;
    if(!btn){
      chainLayout=true;btn=document.createElement('button');btn.type='button';btn.className='gp-chain-button';
      btn.dataset.container=name;btn.dataset.version=String(chainSeq);btn.setAttribute('aria-expanded','false');
      btn.innerHTML='<i class="fa fa-link" aria-hidden="true"></i>';btn.append(String(entry.peers.size));
      const desc=['Show containers related to '+name];
      if(entry.depends.size)desc.push('Depends on '+[...entry.depends].join(', '));
      if(entry.usedBy.size)desc.push('Used by '+[...entry.usedBy].join(', '));
      btn.setAttribute('aria-label',desc.join('. '));
      btn.onclick=e=>{
        e.stopPropagation();e.preventDefault();hideChain();
        setChain(chainFocus===name?'':name);apply();
      };
      btn.onfocus=btn.onmouseenter=()=>showChain(btn);
      btn.onblur=btn.onmouseleave=leaveChain;
      btn.onkeydown=e=>{
        if(e.key==='ArrowDown'||(e.key==='Tab'&&!e.shiftKey&&chainAnchor===btn)){
          e.preventDefault();showChain(btn);chainPopup?.querySelector('a').focus({preventScroll:true});
        }
      };
      // Keep application name and state text intact for native actions.
      const br=status?.querySelector('br');
      if(br)br.before(btn);else if(status)status.after(btn);else cell.append(btn);
    }
    btn.disabled=!!paused;btn.setAttribute('aria-pressed',String(chainFocus===name));
  }
  async function loadChains(){
    const seq=++chainSeq, next=new Map();
    function entry(key){if(!next.has(key))next.set(key,{peers:new Set(),depends:new Set(),usedBy:new Set()});return next.get(key);}
    try{
      for(const {from,to} of await chains.load()){
        if(![from,to].every(n=>typeof n==='string'&&/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/.test(n))||from===to)continue;
        entry(from).depends.add(to);entry(from).peers.add(to);entry(to).usedBy.add(from);entry(to).peers.add(from);
      }
    }catch(_){next.clear();}
    if(seq!==chainSeq)return;
    hideChain();chainIndex=next;if(!next.has(chainFocus))setChain('');apply();
  }
  var input, note, list, shareMeta = null, dockerMeta = null, vmMeta = null, tagMeta = Object.create(null), pluginKeys = Object.create(null), tagSelected = [];

  // Container names can't contain "/", so leading slashes (from typing "/"
  // to jump here, then the name) are ignored.
  function term() { return (input.val() || '').toLowerCase().trim().replace(/^\/+/, '').trim(); }

  // The element whose text is the name: Docker's edit link when there is one,
  // otherwise the name element itself.
  function nameHost(el) {
    var a = cfg.link ? el.find(cfg.link).first() : $();
    return a.length ? a[0] : el[0];
  }
  function nameNode(el) {
    var host = nameHost(el);
    var walker = document.createTreeWalker(host, NodeFilter.SHOW_TEXT);
    for (var n = walker.nextNode(); n; n = walker.nextNode()) if (n.nodeValue.trim()) return n;
    return null;
  }

  // Wrap the matching part of the name in <mark>, or put the plain name back.
  function highlight(el, t) {
    el.find('mark.cts-hit').each(function () { this.replaceWith(document.createTextNode(this.textContent)); });
    nameHost(el).normalize();
    if (!t) return;
    var node = nameNode(el); if (!node) return;
    var text = node.nodeValue, at = text.toLowerCase().indexOf(t);
    if (at < 0) return;
    var mark = document.createElement('mark');
    mark.className = 'cts-hit';
    mark.textContent = text.substr(at, t.length);
    var after = node.splitText(at);
    after.nodeValue = after.nodeValue.substr(t.length);
    node.parentNode.insertBefore(mark, after);
  }

  var filterObserver, expandedForSearch = new Set();

  function folderMembers(folder) {
    var id = (folder.attr('class') || '').split(/\s+/).filter(function (c) { return c.indexOf('folder-id-') === 0; })[0];
    if (!id) return $();
    var memberClass = id.slice('folder-id-'.length);
    return list.find('tr.folder-element').filter(function () { return this.classList.contains('folder-' + memberClass + '-element'); });
  }

  function restoreFolders() {
    expandedForSearch.forEach(function (row) {
      if (!row.isConnected) return;
      var button = $(row).find('.folder-dropdown').first();
      if (button.attr('active') === 'true') button.trigger('click');
    });
    expandedForSearch.clear();
  }

  function watchRows() {
    if (filterObserver) filterObserver.observe(list[0], {childList: true, subtree: true});
  }

  // Count the real rows on every redraw, before applying any filters. Details,
  // FolderView previews and saved assignments for absent items don't count.
  var tagCounts, countLabels = [];
  function matchesTags(key, byTag) {
    var assigned=tagMeta[key]||[];
    if (countLabels.length) {
      tagCounts['']++;
      if (!assigned.length) tagCounts.__untagged++;
      assigned.forEach(function(id){tagCounts[id]=(tagCounts[id]||0)+1;});
    }
    if (!byTag) return true;
    var matches=function(id){return id==='__untagged'?assigned.length===0:assigned.indexOf(id)>=0;};
    return $('#cts-tag-match').val()==='all'?tagSelected.every(matches):tagSelected.some(matches);
  }
  function apply() {
    if (!list || !input) return;
    // Highlighting and FolderView expansion both change descendants. Ignore
    // our own mutations, but watch subsequent table/group rebuilds.
    if (filterObserver) filterObserver.disconnect();
    try {
      var paused = $.cookie && $.cookie('lockbutton') != null;
      input.prop('disabled', !!paused);
      if(chains&&chainAnchor&&(!chainAnchor.isConnected||paused))hideChain();
      const related=!paused&&chainIndex.get(chainFocus);
      var t = paused || related ? '' : term(), shown = 0, total = 0;
      var dockerExtra = !paused && !related && window.CTS_FILTER_PAGE === 'docker' && ($('#cts-state').val() || $('#cts-network').val() || $('#cts-autostart').val() || $('#cts-update').val() || ($('#cts-port').val() || '').trim());
      var vmExtra = !paused && window.CTS_FILTER_PAGE === 'vms' && ($('#cts-vm-state').val() || $('#cts-vm-auto').val() || $('#cts-vm-hardware').val() || $('#cts-vm-graphics').val());
      var byTag = !paused && !related && tagSelected.length>0;
      tagCounts = Object.create(null); tagCounts[''] = tagCounts.__untagged = 0;
      var active = !!related || !!t || !!dockerExtra || !!vmExtra || byTag;
      if (!active) restoreFolders();
      if (window.CTS_FILTER_PAGE === 'shares' || window.CTS_FILTER_PAGE === 'plugins') {
        var lastHit = true;
        list.children('tr').each(function () {
          var row = $(this), name = row.find(cfg.name).first();
          if (window.CTS_FILTER_PAGE === 'plugins' && !name.length) name = row.find('.desc_readmore').first().find('h1,h2,h3,h4,h5,h6,b').first();
          if (window.CTS_FILTER_PAGE === 'plugins' && !name.length && row.children('td').length >= 6) name = row.children('td').eq(1).find('.desc_readmore').first();
          if (!name.length) { row.toggleClass('cts-filtered', !lastHit); return; }
          total++;
          lastHit = !t || name.text().toLowerCase().indexOf(t) >= 0;
          if (window.CTS_FILTER_PAGE === 'shares') {
            var shareName = new URL(name[0].href, location.href).searchParams.get('name');
            var meta = shareMeta && shareMeta[shareName];
            var storage = $('#cts-storage').val() || '', exported = $('#cts-export').val() || '';
            if (meta) lastHit = lastHit && (!storage || meta.storage.indexOf(storage) >= 0) && (!exported || (exported === 'smb' ? meta.smb : exported === 'nfs' ? meta.nfs : !meta.smb && !meta.nfs));
          }

          if (window.CTS_FILTER_PAGE === 'plugins') {
            var author = row.children('td').eq(2).text().trim().toLowerCase(), wantedAuthor = $('#cts-author').val() || '';
            var status = row.children('td').eq(4), rank = status.attr('data');
            var update = (rank === '0' || rank === '1') && !status.find('.fa-exclamation-triangle').length ? 'available' : status.find('.fa-check').length ? 'current' : 'unknown';
            var wantedUpdate = $('#cts-plugin-update').val() || '';
            lastHit = lastHit && (!wantedAuthor || author === wantedAuthor) && (!wantedUpdate || update === wantedUpdate);
          }
          if(byTag || countLabels.length) {
            var key = window.CTS_FILTER_PAGE==='shares'?shareName:(pluginKeys[row.attr('id')]||name.text().trim());
            lastHit = matchesTags(key, byTag) && lastHit;
          }
          row.toggleClass('cts-filtered', !lastHit); highlight(name, lastHit ? t : '');
          if (lastHit) shown++;
        });
        $('#cts-filter-clear').toggle((input.val() || '') !== '');
        var hasExtra = window.CTS_FILTER_PAGE === 'shares' ? ($('#cts-storage').val() || $('#cts-export').val()) : ($('#cts-author').val() || $('#cts-plugin-update').val());
        if (!t && !hasExtra && !byTag) note.hide();
        else note.html('<span class="cts-filter-count">' + (shown ? shown + ' of ' + total : 'No ' + cfg.what + ' match.') + '</span><span class="cts-filter-warn">Filtering only changes what is shown; bulk actions keep their usual scope.</span>').show();
        if (window.CTS_FILTER_PAGE === 'plugins') {
          var hiddenSelected = list.children('tr.cts-filtered').find('input.remove:checked').length;
          $('#cts-hidden-selected').text(hiddenSelected ? hiddenSelected + ' selected plugin' + (hiddenSelected === 1 ? ' is' : 's are') + ' hidden by these filters.' : '').toggle(!!hiddenSelected);
        }
        return;
      }
      var folders = list.find('tr.folder'), matchingNames=[];
      var rows = list.find('tr').filter(function () {
        return this.parentElement === list[0] || $(this.parentElement).hasClass('folder-storage');
      });
      rows.not('.folder,[child-id]').each(function () {
        var row = $(this), name = row.children('td').find(cfg.name.replace(/^td\.[^ ]+ /, '')).first();
        if (!name.length) {
          row.toggleClass('cts-filtered', active && row.hasClass('advanced'));
          return;
        }
        total++;
        const key=name.text().trim();
        if(chains)chainBadge(this,key,paused);
        var hit = related ? key===chainFocus||related.peers.has(key) : !t || name.text().toLowerCase().indexOf(t) >= 0;
        if(byTag || countLabels.length)hit=matchesTags(name.text().trim(), byTag)&&hit;
        if (dockerExtra) {
          var meta = dockerMeta && dockerMeta[name.text()];
          var state = $('#cts-state').val(), network = $('#cts-network').val(), auto = $('#cts-autostart').val(), update = $('#cts-update').val(), port = ($('#cts-port').val() || '').trim();
          hit = hit && !!meta && (!state || meta.state === state) && (!network || meta.networks.indexOf(network) >= 0) && (!auto || meta.autostart === (auto === 'on')) && (!update || meta.update === update) && (!port || (/^\d{1,5}$/.test(port) && +port >= 1 && +port <= 65535 && (meta.ports || []).some(function(r){return +port >= r[0] && +port <= r[1];})));
        }

        if (vmExtra) {
          var vm = vmMeta && vmMeta[name.text()];
          var vs = $('#cts-vm-state').val(), va = $('#cts-vm-auto').val(), vh = $('#cts-vm-hardware').val(), vg = $('#cts-vm-graphics').val();
          hit = hit && !!vm && (!vs || vm.state === vs) && (!va || vm.autostart === (va === 'on')) && (!vh || vm.passthrough === (vh === 'yes')) && (!vg || (vm.graphics || []).indexOf(vg) >= 0);
        }
        row.toggleClass('cts-filtered', !hit);
        highlight(name, hit ? t : '');
        if (hit) {shown++;matchingNames.push(name.text().trim());}
      });
      if(window.CTS_FILTER_PAGE==='docker'){
        if(rowTags)rowTags.update(rows.not('.folder,[child-id]').get(),related?[]:tagSelected,paused,chainLayout);
        chainLayout=false;
        window.gpDockerMatches={active:active,names:[...new Set(matchingNames)]};
        document.dispatchEvent(new Event('gp-docker-filtered'));
      }
      rows.filter('[child-id]').each(function () {
        var row = $(this), id = row.attr('child-id');
        var parent = rows.filter('[parent-id]').not('.folder').filter(function () { return $(this).attr('parent-id') === id; });
        row.toggleClass('cts-filtered', active && parent.hasClass('cts-filtered'));
      });
      folders.each(function () {
        var folder = $(this), members = folderMembers(folder).not('[child-id]');
        var hit = !active || members.not('.cts-filtered').length > 0;
        folder.toggleClass('cts-filtered', !hit);
        // Show the real rows and their controls, not preview clones. Expansion
        // uses FolderView's own button, preserving handlers and VM detail rows.
        folder.toggleClass('cts-search-folder', active);
        var button = folder.find('.folder-dropdown').first();
        if (active && hit && button.length && button.attr('active') !== 'true') {
          expandedForSearch.add(this);
          button.trigger('click');
        }
      });
      $('#cts-filter-clear').toggle((input.val() || '') !== '');
      if(chains&&expandedForSearch.size){
        // A relationship can expand a folder that the previous search hid.
        for(const row of expandedForSearch){
          if(!row.isConnected){expandedForSearch.delete(row);continue;}
          if(!row.classList.contains('cts-filtered'))continue;
          const toggle=$(row).find('.folder-dropdown').first();
          if(toggle.attr('active')==='true')toggle.trigger('click');
          expandedForSearch.delete(row);
        }
      }
      if (paused) { note.text('Filter paused while reordering.').show(); return; }
      if (!active) { note.hide(); return; }
      note.html('<span class="cts-filter-count">' + (shown === 0 ? 'No ' + cfg.what + ' match.' : shown + ' of ' + total) + '</span>' +
        '<span class="cts-filter-warn">The buttons below still act on every ' + (cfg.what === 'VMs' ? 'VM' : 'container') + '.</span>').show();
    } finally {
      countLabels.forEach(function(label){
        var count = String(tagCounts[label.id] || 0);
        if (label.node.textContent !== count) label.node.textContent = count;
      });
      syncToolbar();
      watchRows();
    }
  }

  var syncToolbar = function () {};
  function lockedChanged() { apply(); }

  /* ---------- Docker storage bar ---------- */

  function usageBar(row) {
    var wrap = $('<span class="cts-usage"><span class="cts-usage-label"></span>' +
      '<span class="usage-bar cts-usage-bar"><span></span></span><span class="cts-usage-text"></span>' +
      '<a href="#" class="cts-usage-sizes" title="Show how much space each container uses">Container sizes</a></span>');
    row.append(wrap);
    wrap.find('.cts-usage-sizes').on('click', function (e) {
      e.preventDefault();
      // Exactly what Unraid's own Container Size button does.
      if (typeof contSizes === 'function') contSizes();
      else if (typeof openPlugin === 'function') openPlugin('container_size', 'Container Size');
    });
    var usagePending=false;
    function load() {
      if(document.hidden||usagePending)return;
      usagePending=true;
      $.ajax({url: '/plugins/gui.plus/include/action.php', data: {action: 'dockerusage'}, dataType: 'json', cache: false, timeout: 8000})
        .done(function (r) {
          var u = r && r.usage;
          if (!u) { wrap.hide(); return; }
          var label = u.kind === 'directory' ? 'Docker directory' : 'Docker vDisk (' + u.fs + ')';
          wrap.find('.cts-usage-label').text(label);
          wrap.find('.cts-usage-bar > span').attr('class', u.color || '').css('width', Math.max(0, Math.min(100, u.pct)) + '%').text(u.pct + '%');
          wrap.find('.cts-usage-text').text(u.kind === 'directory'
            ? u.freeText + ' free' + (u.where ? ' on ' + u.where : '')
            : u.usedText + ' of ' + u.totalText);
          var tip = (u.kind === 'directory'
              ? 'Free space on the disk holding the Docker directory, shared with other data on it.'
              : 'Space used inside the Docker vDisk image.') +
            '\nUsed ' + u.usedText + ', free ' + u.freeText + ', total ' + u.totalText + (u.path ? '\n' + u.path : '');
          wrap.find('.cts-usage-label, .cts-usage-bar, .cts-usage-text').attr('title', tip);
          wrap.show();
        }).always(function(){usagePending=false;});
    }
    load();
    return load;
  }

  $(function () {
    if (!cfg) return;
    list = $(cfg.list);
    if (!list.length || !$(cfg.table).length) return;   // not the page we expect
    if ($(cfg.table).data('cts-filter')) return;
    $(cfg.table).data('cts-filter', true);

    var box = $('<div class="cts-filter">' +
      '<span class="cts-filter-field"><i class="fa fa-search"></i>' +
      '<input type="search" id="cts-filter-input" placeholder="' + cfg.placeholder + '" autocomplete="off" spellcheck="false" aria-label="Filter ' + cfg.what + ' by name">' +
      '<a href="#" id="cts-filter-clear" title="Clear" style="display:none"><i class="fa fa-times"></i></a></span>' +
      '<span class="cts-filter-note" style="display:none"></span></div>');
    // Unraid's View switch sits in a right-aligned row; the box goes at the
    // left of the same row.
    // Docker has a View switch row above its table; the box joins it. The
    // VMs page has none, so the box gets its own row above the table.
    var toggle = $(cfg.table).closest('.TableContainer').prevAll('.ToggleViewMode').first();
    if (window.CTS_FILTER_ON || chains) {
      if (toggle.length) toggle.addClass('cts-has-filter').prepend(box);
      else { box.addClass('cts-filter-alone'); $(cfg.table).closest('.TableContainer').before(box); }
    }
    var refreshUsage = null;
    if (window.CTS_FILTER_PAGE === 'docker' && window.CTS_DOCKER_USAGE) {
      // Keep storage information with the page heading, away from filter
      // actions. Use the table's own content heading, not translated text.
      var heading = $(cfg.table).closest('.content').children('.title').first();
      if (heading.length) {
        heading.addClass('cts-docker-heading');
        refreshUsage = usageBar(heading);
        // Unraid reserves a right-aligned span in the heading. Keep our
        // information next to the title, before that expanding spacer.
        heading.children('.cts-usage').insertAfter(heading.children('.left').first());
      } else {
        var storageRow = $('<div class="cts-storage-row"></div>').insertBefore(toggle.length ? toggle : $(cfg.table).closest('.TableContainer'));
        refreshUsage = usageBar(storageRow);
      }
      // Again after each table redraw (a start, stop or update) and once a minute.
      document.addEventListener('gp-docker-redraw',e=>{if(!e.detail.initial)refreshUsage();});
      setInterval(refreshUsage, 60000);
      document.addEventListener('visibilitychange',function(){if(!document.hidden)refreshUsage();});
    }
    if(window.CTS_FILTER_PAGE==='docker'){
      window.gpDockerRedraw=true;
      let timer,initial=!list.children('tr').length;
      new MutationObserver(changes=>{
        if(!changes.some(c=>Array.from(c.addedNodes).some(n=>n.nodeName==='TR')))return;
        clearTimeout(timer);timer=setTimeout(()=>{
          document.dispatchEvent(new CustomEvent('gp-docker-redraw',{detail:{initial}}));initial=false;
        },500);
      }).observe(list[0],{childList:true});
    }
    if (!window.CTS_FILTER_ON && !chains) { box.remove(); return; }
    input = $('#cts-filter-input'); note = box.find('.cts-filter-note');
    if (window.CTS_FILTER_PAGE === 'shares') {
      var controls = $('<span class="cts-share-filters"><label>Storage <select id="cts-storage" disabled><option value="">All storage</option></select></label> <label>Export <select id="cts-export"><option value="">All</option><option value="smb">SMB</option><option value="nfs">NFS</option><option value="none">None</option></select></label> <button type="button" id="cts-clear-filters">Clear filters</button></span>');
      box.find('.cts-filter-note').before(controls);
      controls.on('change', 'select', function(){apply();$(document).trigger('cts-storage-scope',[$('#cts-storage').val()||'']);});
      $('#cts-clear-filters').on('click', function () { input.val(''); controls.find('select').val(''); apply();$(document).trigger('cts-storage-scope',['']); });
      if(enabled('storage')||enabled('export'))$.ajax({url:'/plugins/gui.plus/include/action.php',data:{action:'sharefilters'},dataType:'json',cache:false}).done(function(r){
        shareMeta=r.shares||{};
        var places=[];Object.keys(shareMeta).forEach(function(n){shareMeta[n].storage.forEach(function(p){if(places.indexOf(p)<0)places.push(p);});});
        places.sort().forEach(function(p){$('#cts-storage').append($('<option>').val(p).text(p));});
        $('#cts-storage').prop('disabled',false);apply();
      });
    }

    if (!input.length) return;
    if (window.CTS_FILTER_PAGE === 'plugins') {
      var pc = $('<span class="cts-share-filters"><label>Author <select id="cts-author"><option value="">All authors</option></select></label><label>Updates <select id="cts-plugin-update"><option value="">All</option><option value="available">Available</option><option value="current">Up to date</option><option value="unknown">Unknown</option></select></label><button type="button" id="cts-plugin-clear">Clear filters</button></span>');
      box.find('.cts-filter-note').before(pc);
      box.append('<span id="cts-hidden-selected" class="cts-filter-warn" style="display:none"></span>');
      function refreshAuthors(){
        var authors={};list.children('tr').each(function(){var v=$(this).children('td').eq(2).text().trim();if(v)authors[v.toLowerCase()]=authors[v.toLowerCase()]||v;});
        var select=$('#cts-author'),prev=select.val();select.find('option:not(:first)').remove();
        Object.keys(authors).sort().forEach(function(k){select.append($('<option>').val(k).text(authors[k]));});select.val(prev||'');
      }
      pc.on('change','select',apply);
      $('#cts-plugin-clear').on('click',function(){input.val('');pc.find('select').val('');apply();});
      list.on('change','input.remove',apply);
      var pluginTimer;
      new MutationObserver(function(changes){
        if(changes.some(function(c){return (c.type==='attributes'&&c.attributeName==='data') || Array.from(c.addedNodes).some(function(n){return n.nodeType===1&&(n.tagName==='TR'||$(n).closest('td[id^="sid-"]').length);});})){
          clearTimeout(pluginTimer);pluginTimer=setTimeout(function(){refreshAuthors();apply();},80);
        }
      }).observe(list[0],{childList:true,subtree:true,attributes:true,attributeFilter:['data']});
      refreshAuthors();
    }
    if (window.CTS_FILTER_PAGE === 'docker') {
      var dc = $('<span class="cts-compact-fields">');
      function menu(id, title, options) {
        var select=$('<select disabled>').attr({id:'cts-'+id,'aria-label':title});
        select.append(new Option(title,''));
        options.forEach(function(pair){select.append(new Option(pair[1],pair[0]));});
        dc.append($('<label class="cts-compact-choice">').append(select));
      }
      menu('state','State',[['running','Running'],['stopped','Stopped'],['paused','Paused']]);
      menu('network','Network',[]);
      menu('autostart','Autostart',[['on','Autostart on'],['off','Autostart off']]);
      menu('update','Updates',[['available','Available'],['current','Up to date'],['unknown','Unknown']]);
      var portBox=$('<input type="search" id="cts-port" placeholder="LAN port" aria-label="Filter by LAN port" title="Enter the exact port Docker publishes on your server. Containers using host networking are excluded." inputmode="numeric" autocomplete="off">');
      dc.prepend(portBox);portBox.on('input',apply);
      var clear=$('<button type="button" id="cts-docker-clear" title="Clear filters"><i class="fa fa-undo"></i> Clear</button>');
      box.find('.cts-filter-note').before(dc,$('<span class="cts-reset-space">').append(clear));
      if(chains){
        const link=$('<a class="gp-chain-hub localURL"><i class="fa fa-link" aria-hidden="true"></i>Relationships</a>').attr('href',linkURL);
        const indicator=$('<span class="gp-chain-active" role="status" hidden>');
        dc.after(link,indicator);
        document.addEventListener('gp-app-changed',loadChains);
        document.addEventListener('keydown',e=>{if(e.key==='Escape'&&chainAnchor){chainAnchor.focus({preventScroll:true});hideChain();}});
        document.addEventListener('scroll',e=>{if(chainPopup&&!chainPopup.contains(e.target))hideChain();},true);
        window.addEventListener('resize',hideChain);
        loadChains();
      }
      dc.on('change','select',apply);
      clear.on('click',function(){if(chainFocus){setChain('');apply();return;}input.val('');portBox.val('');dc.find('select').val('');tagList.find('input').prop('checked',false);tagBox.find('select').val('any');tagSearch.val('').trigger('input');tagSelected=[];box.find('details').prop('open',false);apply();});
      var dockerSeq=0;
      function refreshDockerMeta(){
        const seq=++dockerSeq;
        $.ajax({url:'/plugins/gui.plus/include/action.php',data:{action:'dockerfilters',port:enabled('port')?'1':'0'},dataType:'json',timeout:10000,cache:false}).done(function(r){
          if(seq!==dockerSeq)return;
          dockerMeta=r.containers||{};
          var nets=[];Object.keys(dockerMeta).forEach(function(n){dockerMeta[n].networks.forEach(function(net){if(nets.indexOf(net)<0)nets.push(net);});});
          var prev=$('#cts-network').val();$('#cts-network').find('option:not(:first)').remove();nets.sort().forEach(function(n){$('#cts-network').append($('<option>').val(n).text(n));});$('#cts-network').val(prev||'');
          dc.find('select').prop('disabled',false);apply();
        });
      }
      if(['port','network','state','updates','autostart'].some(enabled)){
      if(list.children('tr').length)refreshDockerMeta();
      document.addEventListener('gp-docker-redraw',refreshDockerMeta);
      }
    }


    if (window.CTS_FILTER_PAGE === 'vms') {
      var vc = $('<span class="cts-share-filters cts-vm-filters"><label>State <select id="cts-vm-state" disabled><option value="">All</option><option value="running">Running</option><option value="stopped">Stopped</option><option value="paused">Paused</option></select></label><label>Autostart <select id="cts-vm-auto" disabled><option value="">All</option><option value="on">On</option><option value="off">Off</option></select></label><label>Hardware <select id="cts-vm-hardware" disabled title="Assigned PCI or USB hardware, detected from the VM definition. No sleep plugin required."><option value="">All</option><option value="yes">With passthrough</option><option value="no">Without passthrough</option></select></label><label>Graphics <select id="cts-vm-graphics" disabled><option value="">All graphics</option></select></label><button type="button" id="cts-vm-clear">Clear filters</button></span>');
      box.find('.cts-filter-note').before(vc);
      vc.on('change', 'select', apply);
      $('#cts-vm-clear').on('click', function(){input.val('');vc.find('select').val('');apply();});
      var vmSeq=0;
      function refreshVmMeta(){
        const seq=++vmSeq;
        $.ajax({url:'/plugins/gui.plus/include/action.php',data:{action:'vmfilters',graphics:enabled('graphics')?'1':'0',hardware:enabled('hardware')?'1':'0'},dataType:'json',timeout:10000,cache:false}).done(function(r){
          if(seq!==vmSeq)return;
          vmMeta=r.vms||{};
          var choices=[];Object.keys(vmMeta).forEach(function(n){(vmMeta[n].graphics||[]).forEach(function(g){if(choices.indexOf(g)<0)choices.push(g);});});
          var gs=$('#cts-vm-graphics'),prev=gs.val();gs.find('option:not(:first)').remove();choices.sort().forEach(function(g){gs.append($('<option>').val(g).text(g));});gs.val(prev||'');
          vc.find('select').prop('disabled',false);apply();
        });
      }
      if(['state','autostart','hardware','graphics'].some(enabled)){
      if(list.children('tr').length)refreshVmMeta();
      var vmTimer;
      new MutationObserver(function(changes){if(changes.some(function(c){return Array.from(c.addedNodes).some(function(n){return n.nodeType===1&&n.tagName==='TR';});})){
        clearTimeout(vmTimer);vmTimer=setTimeout(refreshVmMeta,500);
      }}).observe(list[0],{childList:true});
      }
    }

    var controlKeys = {
      'cts-port':'port','cts-state':'state','cts-network':'network','cts-autostart':'autostart','cts-update':'updates',
      'cts-vm-state':'state','cts-vm-auto':'autostart','cts-vm-hardware':'hardware','cts-vm-graphics':'graphics',
      'cts-storage':'storage','cts-export':'export','cts-author':'author','cts-plugin-update':'updates'
    };
    Object.keys(controlKeys).forEach(function(id){
      if(enabled(controlKeys[id]))return;
      var control=box.find('#'+id), label=control.closest('label');
      if(label.length)label.remove();else control.remove();
    });
      var tagBox=$('<details class="cts-tags-filter"><summary>Tags</summary><div class="cts-tags-options"><input type="search" aria-label="Search tags" placeholder="Search tags"><label>Match <select id="cts-tag-match"><option value="any">Any</option><option value="all">All</option></select></label><div class="cts-tag-list"></div><div class="cts-tag-settings"></div></div></details>');
      var tagSearch=tagBox.find('input[type=search]'),tagList=tagBox.find('.cts-tag-list');
      if(features.tags===true)box.find('.cts-filter-field').after(tagBox);
      var pins=$('<div class="cts-pinbar" role="group" aria-label="Quick filters">');
      function filterSettings(cogOnly,text='Configure quick filters'){
        const link=$('<a class="localURL cts-pin-settings">').attr({href:'/Settings/GUIPlus?view=filters#'+window.CTS_FILTER_PAGE,'aria-label':text,title:text});
        link.append('<i class="fa fa-cog" aria-hidden="true"></i>');
        if(!cogOnly)link.append(document.createTextNode(' '+text));
        return link;
      }
      tagBox.find('.cts-tag-settings').append(
        $('<a class="localURL">Manage tags</a>').attr('href','/Settings/GUIPlus?view=tags#'+window.CTS_FILTER_PAGE),
        filterSettings(false)
      );
      tagSearch.on('input',function(){var q=this.value.trim().toLowerCase();tagList.children().each(function(){$(this).prop('hidden',!this.dataset.name.toLowerCase().includes(q));});});
      tagBox.on('change','input:checkbox,select',function(){
        var checked=tagBox.find('input:checked');
        if(this.type==='checkbox'&&this.checked){
          if(this.value==='__untagged')checked.not(this).prop('checked',false);
          else tagList.find('[value="__untagged"]').prop('checked',false);
        }
        tagSelected=tagBox.find('input:checked').map(function(){return this.value;}).get();apply();
      });
      function pickTag(id,add){
        if(chainFocus)setChain('');
        const remove=tagSelected.includes(id)&&(add||tagSelected.length===1);
        tagSelected=add?tagSelected.filter(other=>other!==id&&other!=='__untagged'):[];
        if(id&&!remove)tagSelected.push(id);
        tagList.find('input').each(function(){this.checked=tagSelected.includes(this.value);});
        apply();
      }
      if(rowTags)rowTags.pick=pickTag;
      var tagSeq=0;
      function refreshTags(){
        if(!features.pins && features.tags!==true && !rowTags)return;
        var seq=++tagSeq;
        $.getJSON('/plugins/gui.plus/include/action.php',{action:'dockertags',display:'1',scope:window.CTS_FILTER_PAGE})
          .done(function(r){if(seq===tagSeq)renderTags(r);})
          .fail(function(){if(seq===tagSeq)tagBox.attr('data-failed','true').find('summary').text('Unavailable');});
      }
      function renderTags(r){
        if(rowTags)rowTags.setData(r);
        tagBox.removeAttr('data-failed');
        var tags=new Map((r.tags||[]).map(t=>[t.id,t]));
        var ordered=r.settings?.showPins && Array.isArray(r.settings.pins) ? r.settings.pins.map(id=>tags.get(id)).filter(Boolean) : [];
        tagSelected=tagSelected.filter(id=>id==='__untagged'||tags.has(id));
        if(!rowTags && !features.tags)tagSelected=tagSelected.filter(id=>ordered.length && (id==='__untagged'||ordered.some(t=>t.id===id)));
        if(reset.parent().is(pins))note.before(reset);
        tagList.empty();pins.detach().empty();tagMeta=Object.create(null);pluginKeys=Object.create(null);
        countLabels=[];
        (r.containers||[]).forEach(function(c){
          if(c.missing)return;
          tagMeta[c.name]=c.tags;
          if(window.CTS_FILTER_PAGE==='plugins'&&c.key){pluginKeys[c.key.replace(/\.plg$/,'').replace(/[. _]/g,'')]=c.key;tagMeta[c.key]=c.tags;}
        });
        function labelContents(label,t){
          if(t.id)label.append($('<i class="gp-tag-swatch" aria-hidden="true">').attr('data-color',t.color||'neutral'));
          var count=document.createElement('small');
          label.append($('<span>').text(t.name),count);
          countLabels.push({id:t.id,node:count});
        }
        function option(t){
          var label=$('<label>').attr('data-name',t.name);
          label.append($('<input type="checkbox">').val(t.id));labelContents(label,t);tagList.append(label);
        }
        var untagged={name:'Untagged',id:'__untagged'};
        if(features.tags===true){
          Array.from(tags.values()).sort(function(a,b){return a.name.localeCompare(b.name);}).forEach(option);
          option(untagged);
          tagList.find('input').each(function(){this.checked=tagSelected.includes(this.value);});tagSearch.trigger('input');
        }
        if(ordered.length){
          function pin(t){
            var id=t.id;
            var button=$('<button type="button">').attr('data-pin',id).on('click',function(){
              pickTag(id,false);
            }).appendTo(pins);
            labelContents(button,t);
          }
          pin({id:'',name:'All'});ordered.forEach(pin);pin(untagged);
        }
        if(r.settings?.showPins===true){
          pins.append(ordered.length?filterSettings(true):filterSettings(false,'Choose quick filters'));
          if(!chains&&!box.find('.cts-filter-field,.cts-tags-filter,.cts-compact-choice,#cts-port').length)pins.append(reset);
          note.before(pins);
        }
        apply();
      }
    if(!enabled('name')) { box.find('.cts-filter-field').remove(); input=$('<input>'); }
    box.addClass('cts-compact-bar');toggle.addClass('cts-compact-view');
    input.attr('placeholder','Search '+cfg.what+'  ( / )');
    if(window.CTS_FILTER_PAGE!=='docker'){
      dc=box.find('.cts-share-filters').removeClass('cts-share-filters cts-vm-filters').addClass('cts-compact-fields');
      dc.find('label').each(function(){
        var label=$(this),select=label.find('select'),title=label.contents().filter(function(){return this.nodeType===3;}).text().trim();
        label.addClass('cts-compact-choice').contents().filter(function(){return this.nodeType===3;}).remove();
        select.attr('aria-label',title).find('option:first').text(title);
        if(select.is('#cts-vm-auto')){select.find('[value=on]').text('Autostart on');select.find('[value=off]').text('Autostart off');}
      });
      clear=dc.find('button').attr('title','Clear filters').html('<i class="fa fa-undo"></i> Clear').detach();
      dc.after($('<span class="cts-reset-space">').append(clear));
      clear.on('click',function(){tagList.find('input').prop('checked',false);tagBox.find('select').val('any');tagSearch.val('').trigger('input');tagSelected=[];box.find('details').prop('open',false);apply();});
    }
    function setupToolbar(){
      var more=$('<details class="cts-more"><summary>More filters</summary><div class="cts-extra"></div></details>'), extra=more.find('div');
      dc.children('label').each(function(){
        var id=$(this).find('select').attr('id');
        var width={'cts-author':180,'cts-storage':155,'cts-vm-hardware':166,'cts-vm-graphics':175,'cts-vm-auto':125}[id];
        if(width){this.dataset.width=width+8;this.style.width=width+'px';}
      });
      var fields=dc.children().toArray();dc.append(more);
      function arrange(){
        var available=box[0].clientWidth;
        var min=(enabled('name')?165:0)+(tagBox.length&&features.tags===true?120:0)+65+(chains?Math.ceil(box.find('.gp-chain-hub').outerWidth()||125)+8:0);
        var limit=fields.length;
        while(limit>0 && min+fields.slice(0,limit).reduce(function(sum,n){return sum+(Number(n.dataset.width)||120);},0)+(limit<fields.length?130:0)>available)limit--;
        fields.forEach(function(control,i){
          if(i>=limit){if(control.parentNode!==extra[0])extra.append(control);}
          else if(control.parentNode!==dc[0])more.before(control);
        });
        fields.slice(limit).forEach(function(control,i){if(extra.children()[i]!==control)extra.append(control);});
        more.prop('hidden',limit===fields.length);more.find('summary').text(available<480?'Filters':'More filters');
        if(limit===fields.length)more.prop('open',false);
        syncToolbar();
      }
      syncToolbar=function(){
        var active=!!term()||tagSelected.length>0;
        input.toggleClass('cts-picked',!!term());
        dc.find('select,input').each(function(){var picked=!!this.value;$(this).toggleClass('cts-picked',picked);active=active||picked;});
        var names=tagList.find('input:checked').map(function(){return this.parentNode.dataset.name;}).get();
        pins.find('[data-pin]').each(function(){this.setAttribute('aria-pressed',String(this.dataset.pin?tagSelected.includes(this.dataset.pin):!tagSelected.length));});
        if(!tagBox.attr('data-failed'))tagBox.find('summary').toggleClass('cts-picked',!!names.length).text(names.length?names[0]+(names.length>1?' +'+(names.length-1):''):'Tags').attr('title',names.join(', ')||'Tags');
        more.find('summary').toggleClass('cts-picked',!!extra.find('.cts-picked').length);
        if(chains){
          const mode=!!chainFocus&&!input.prop('disabled');
          const indicator=box.find('.gp-chain-active').prop('hidden',!mode);
          if(mode&&indicator.attr('data-name')!==chainFocus){
            indicator.attr('data-name',chainFocus).empty().append($('<span>').text('Related to '+chainFocus),manageLink(chainFocus));
            box.find('details').prop('open',false);
          }
          box.toggleClass('gp-chain-mode',mode);active=active||mode;
          clear.attr('title',mode?'Restore previous filters':'Clear filters');
        }
        clear.toggle(active);box.toggleClass('cts-active',active);
      };
      box.find('details').on('toggle',function(){if(this.open)box.find('details').not(this).prop('open',false);});
      $(document).on('click.ctsToolbar',function(e){box.find('details[open]').each(function(){if(!this.contains(e.target))this.open=false;});});
      box.on('keydown',function(e){if(e.key==='Escape')box.find('details[open]').prop('open',false).find('summary').focus();});
      arrange();if(window.ResizeObserver)new ResizeObserver(arrange).observe(box[0]);else $(window).on('resize',arrange);
    }
    setupToolbar();
    var reset=box.find('.cts-reset-space');
    refreshTags();document.addEventListener('gp-tags-updated',refreshTags);
    box.on('change input',syncToolbar);
    syncToolbar();

    // Starts empty on every page load; nothing is remembered.
    input.on('input', function(){
      if(chainFocus){
        // Typing starts a fresh search, even when the saved selection had tags.
        const query=input.val();chainFocus='';clear.trigger('click');input.val(query);
      }
      apply();
    });
    // Themes style the box differently (dark themes draw it light), so the
    // icons take the box's own text colour rather than the page's.
    var fg = input[0].isConnected ? window.getComputedStyle(input[0]).color : '';
    if (fg) box.find('.cts-filter-field > i.fa-search, #cts-filter-clear').css('color', fg);
    input.on('keydown', function (e) { if (e.key === 'Escape') { input.val('').trigger('input'); } });
    $('#cts-filter-clear').on('click', function (e) { e.preventDefault(); input.val('').trigger('input').focus(); });
    // "/" jumps to the filter, unless the user is already typing somewhere.
    $(document).on('keydown', function (e) {
      if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
      var t = e.target, tag = (t.tagName || '').toLowerCase();
      if (tag === 'input' || tag === 'textarea' || tag === 'select' || t.isContentEditable) return;
      if (!enabled('name') || input.prop('disabled') || $('.sweet-alert:visible').length) return;
      e.preventDefault(); input.focus().select();
    });

    // Reapply whenever Unraid replaces the table rows.
    filterObserver = new MutationObserver(function (changes) {
      // Ignore CPU/memory text updates; react only to structural row changes.
      if (changes.some(function (change) {
        return Array.from(change.addedNodes).concat(Array.from(change.removedNodes)).some(function (n) {
          return n.nodeType === 1 && (n.tagName === 'TR' || (n.querySelector && n.querySelector('tr')));
        });
      })) apply();
    });
    watchRows();
    // The padlock is a button in the menu bar; check after it is clicked.
    $(document).on('click', '.nav-item.LockButton a', function () { setTimeout(lockedChanged, 50); });
    apply();
  });
})();
