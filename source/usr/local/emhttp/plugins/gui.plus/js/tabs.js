/* GUI Plus
 * Copyright 2026, SpaceinvaderOne
 * GPL-3.0
 *
 * Loaded on every webGUI page. Takes over clicks on our own menu tabs so they
 * act directly instead of loading a page first. Touches nothing else. If this
 * file fails to load, each tab's own page does the same job more slowly.
 *
 * window.CTS_TABS is written by the page that includes this file: one entry
 * per tab, with no commands, MACs or relay addresses in it.
 */
(function () {
  'use strict';
  var ENDPOINT = '/plugins/gui.plus/include/action.php';
  var WAKE_LIMIT_MS = 180000;
  var POLL_MS = 2500;

  function csrf() { return window.csrf_token || ''; }

  function post(data) {
    data.csrf_token = csrf();
    // A VM shutdown alone can take 30 seconds, so allow for it.
    return $.ajax({url: ENDPOINT, type: 'POST', data: data, dataType: 'json', timeout: 60000});
  }
  function get(data) {
    return $.ajax({url: ENDPOINT, type: 'GET', data: data, dataType: 'json', timeout: 8000, cache: false});
  }

  function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html().replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }

  function go(url, open) {
    if (open === 'new') {
      const link=document.createElement('a');link.href=url;link.target='_blank';link.rel='noopener';link.click();
      return;
    }
    location.href = url;
  }

  /* ---------- Server tabs ---------- */

  function openServer(tab) {
    if (tab.self) { location.href = tab.url; return; }
    var destination = tab.navigateUrl || tab.url;
    if (!tab.wake) { go(destination, tab.open); return; }

    // A new browser tab must be opened during the click, or the popup blocker
    // stops it. Open it now and point it at the server once it answers.
    var win = null;
    if (tab.open === 'new') {
      win = window.open('', '_blank');
      if (win) { try { win.opener = null; win.document.title = tab.name; win.document.body.textContent = 'Waking ' + tab.name + '\u2026'; } catch (e) {} }
    }
    try{sessionStorage.removeItem('gp.server-status');}catch(_){}
    var cancelled = false, started = Date.now(), woke = false, timer = null, progress = null;
    function finish(url) {
      cancelled = true;
      if (timer) clearTimeout(timer);
      progress?.close();
      if (win) { win.location.href = url; } else { location.href = url; }
    }
    function fail(text) {
      cancelled = true;
      if (timer) clearTimeout(timer);
      if (win) { try { win.close(); } catch (e) {} }
      progress?.close();
      window.gpConfirm({title:tab.name,message:text,confirmLabel:'Open anyway',cancelLabel:'Close'})
        .then(ok=>{if(ok)go(destination,tab.open);});
    }
    function poll() {
      if (cancelled) return;
      get({action: 'status', tab: tab.id}).done(function (r) {
        if (cancelled) return;
        if (r && r.up) { finish(destination); return; }
        if (!woke) {
          woke = true;
          progress=window.gpProgress({title:tab.name,message:'Waking server…',cancelLabel:'Cancel'});
          progress.result.then(()=>{
            if(cancelled)return;
            cancelled=true;clearTimeout(timer);
            if(win)try{win.close();}catch(_){}
          });
          post({action: 'wake', tab: tab.id}).fail(function (x) {
            var m = (x.responseJSON && x.responseJSON.message) || 'The wake packet could not be sent.';
            if(!cancelled)fail(m);
          });
        }
        var secs = Math.round((Date.now() - started) / 1000);
        progress.update('Waking server… '+secs+' s');
        if (Date.now() - started > WAKE_LIMIT_MS) {
          fail(tab.name + " hasn't answered after " + Math.round(WAKE_LIMIT_MS / 60000) + ' minutes. It may be off rather than asleep, or wake-on-LAN may not be enabled on it.');
          return;
        }
        timer = setTimeout(poll, POLL_MS);
      }).fail(function () {
        if (!cancelled) timer = setTimeout(poll, POLL_MS);
      });
    }
    poll();
  }

  /* ---------- Command tabs ---------- */

  const launching=new Set();
  function runCommand(tab) {
    if(launching.has(tab.id))return;
    launching.add(tab.id);
    let sent=false;
    function start() {
      var after = tab.then ? 'ctsAfter_' + tab.id : '';
      if (after) {
        window[after] = function () {
          if (tab.then.charAt(0) === '/') location.href = tab.then; else go(tab.then, 'same');
        };
      }
      if(sent)return;sent=true;
      post({action:'commandLaunch',tab:tab.id,revision:tab.revision}).done(function(r){
        if(!/^[a-f0-9]{48}$/.test(r.token||''))return;
        openPlugin('guiplus-run '+tab.id+' '+r.token,esc(tab.label),'',after,1);
      }).fail(function(){window.gpAlert({title:'Command unavailable',message:'Refresh the page and try again.'});})
        .always(function(){launching.delete(tab.id);});
    }
    if (!tab.countdown) { start(); return; }
    let left=tab.countdown,elapsed=false;
    const progress=window.gpProgress({title:tab.label,message:'Running in '+left+' s',confirmLabel:'Run now',cancelLabel:'Cancel'});
    const timer=setInterval(()=>{
      if(--left>0){progress.update('Running in '+left+' s');return;}
      elapsed=true;progress.close();
    },1000);
    progress.result.then(ok=>{
      clearInterval(timer);
      if(ok||elapsed)start();else launching.delete(tab.id);
    });
  }

  /* ---------- wiring ---------- */

  function act(tab) {
    if (tab.type === 'server') openServer(tab);
    else if (tab.type === 'page' && /^\/[A-Za-z][\w.-]*(?:\/[A-Za-z][\w.-]*)?$/.test(tab.url)) go(tab.url, tab.open);
    else if (tab.type === 'link') go(tab.url, tab.open);
    else if (tab.type === 'command') runCommand(tab);
  }

  // Used by a tab's own page, which passes the tab it describes.
  window.ctsRun = act;

  /* ---------- this server, and status dots ---------- */

  function decorateServers(tabs) {
    var bar = window.CTS_BAR || {};
    var others = [];
    tabs.forEach(function (tab) {
      if (tab.type !== 'server') return;
      var item = $('#menu .nav-item a[href="/' + tab.page + '"]').closest('.nav-item');
      if (!item.length) return;
      if (tab.self) {
        if (bar.markSelf !== false) item.addClass('cts-self');
        item.children('a').first().attr('title',tab.name+' — Open Dashboard');
      } else if (bar.status !== false) {
        item.children('a').first().append('<span class="cts-dot" data-cts-server="' + esc(tab.server) + '"></span>');
        others.push(tab);
      }
    });
    if (!others.length) return;
    // After the page has drawn, so the bar never waits on another server.
    setTimeout(function () {
      function showStatus(r){
        var style = bar.downStyle || 'smart';
        $.each((r && r.up) || {}, function (id, up) {
          var dot = $('#menu .cts-dot[data-cts-server="' + id + '"]');
          var tab = others.filter(function (t) { return t.server === id; })[0] || {};
          // A server set to wake before opening is expected to be asleep at times.
          var red = !up && (style === 'red' || (style === 'smart' && !tab.wake));
          dot.addClass(up ? 'cts-up' : (red ? 'cts-alert' : 'cts-down'));
          dot.closest('.nav-item').attr('title', up ? 'Awake' : (red ? 'Not answering' : 'Asleep or off'));
        });
      }
      var key=JSON.stringify(others.map(function(t){return [t.server,t.url];}));
      try{
        var last=JSON.parse(sessionStorage.getItem('gp.server-status'));
        if(last&&last.key===key&&Date.now()>=last.at&&Date.now()-last.at<20000){showStatus(last.response);return;}
      }catch(_){}
      get({action:'servers'}).done(function(r){
        showStatus(r);
        try{sessionStorage.setItem('gp.server-status',JSON.stringify({key:key,at:Date.now(),response:r}));}catch(_){}
      });
    }, 300);
  }

  /* ---------- quick menus under Docker and VMs ---------- */

  var openMenu = null;

  function closeQuick() {
    if (!openMenu) return;
    openMenu.box.remove();
    openMenu.btn.attr('aria-expanded', 'false');
    openMenu = null;
  }

  function placeQuick(box, btn) {
    var item = btn.closest('.nav-item'), off = item.offset(), w = box.outerWidth();
    var left = Math.min(off.left, $(window).width() - w - 8);
    box.css({left: Math.max(8, left), top: off.top + item.outerHeight()});
  }

  function quickRow(menu, it) {
    var acts = '';
    if (it.state === 'missing') acts = '<span class="cts-quick-note">not found</span>';
    else if (it.state === 'running') {
      if (it.url) acts += '<a data-open="' + esc(it.url) + '">WebUI</a>';
      if (it.console) acts += '<a data-console="' + esc(it.console) + '">Console</a>';
      // A clean stop failed recently: the guest is ignoring it.
      acts += it.stuck ? '<a data-act="kill" title="The last Stop was ignored">Force stop</a>' : '<a data-act="stop">Stop</a>';
    } else if (it.state === 'paused') {
      acts += '<a data-act="stop">Stop</a>';
    } else acts += '<a data-act="start">Start</a>';
    return '<div class="cts-quick-row" data-name="' + esc(it.name) + '" data-key="' + esc(it.key || '') + '">' +
      '<span class="cts-quick-state ' + esc(it.state) + '" title="' + esc(it.state) + '"></span>' +
      '<span class="cts-quick-name">' + esc(it.name) + '</span>' +
      '<span class="cts-quick-acts">' + acts + '</span></div>';
  }

  function renderQuick(box, menu, items) {
    var page = menu === 'VMs' ? '/VMs' : '/Docker';
    var h = items.length ? items.map(function (it) { return quickRow(menu, it); }).join('')
                         : '<div class="cts-quick-empty">No favourites set.</div>';
    h += '<div class="cts-quick-msg" style="display:none"></div>';
    h += '<div class="cts-quick-foot"><a href="' + page + '">Open ' + (menu === 'VMs' ? 'VMs' : 'Docker') + '</a>' +
         ' &middot; <a href="/Settings/GUIPlus#bar">Edit favourites</a></div>';
    box.html(h);
  }

  /*
   * Stopping runs as a job in Unraid's task tray, so it carries on if the
   * page is left and several stops queue up. Containers use the tray's
   * Docker queue and VMs its VM queue, as Unraid's own jobs do.
   */
  function confirmStop(name,act){
    const force=act==='kill',verb=force?'Force stop':'Stop';
    return window.gpConfirm({title:verb+' '+name+'?',confirmLabel:verb,
      message:force?'This cuts power to the VM. Unsaved work will be lost.':'Request a clean shutdown.'});
  }
  function trayStop(menu, row, act) {
    var name = row.attr('data-name'), key = row.attr('data-key');
    if (!key || typeof createTask !== 'function') { quickAct(openMenu ? openMenu.box : $(), menu, row, act); return; }
    closeQuick();
    var title = (act === 'kill' ? 'Force stop ' : 'Stop ') + name;
    createTask(menu === 'VMs' ? 'vmaction' : 'docker', 'guiplus-quick ' + menu + ' ' + act + ' ' + key, title, '', '', 1, 0);
  }

  function quickAct(box, menu, row, act) {
    var name = row.attr('data-name'), links = row.find('.cts-quick-acts a').addClass('cts-busy');
    row.find('.cts-quick-state').attr('class', 'cts-quick-state').html('<i class="fa fa-circle-o-notch fa-spin" style="font-size:9px"></i>');
    post({action: 'quickact', menu: menu, name: name, act: act}).done(function (r) {
      var it = {name: name, state: r.state || 'stopped'};
      var msg = box.find('.cts-quick-msg');
      if (!r.ok) {
        msg.text(r.message).show();
        if (menu === 'VMs' && act === 'stop' && r.state === 'running') {
          var force = $('<a href="#"> Force stop</a>').on('click', function (e) {
            e.preventDefault();
            confirmStop(name,'kill').then(ok=>{
              if(!ok)return;
              msg.hide();trayStop(menu,box.find('.cts-quick-row').filter(function(){return $(this).attr('data-name')===name;}),'kill');
            });
          });
          msg.append(force);
        }
      } else msg.hide();
      // The web address is only known once a container runs; refetch the menu.
      get({action: 'quick', menu: menu}).done(function (q) {
        var fresh = (q.items || []).filter(function (x) { return x.name === name; })[0] || it;
        row.replaceWith(quickRow(menu, fresh));
      });
    }).fail(function () {
      box.find('.cts-quick-msg').text('That did not work. Reload the page and try again.').show();
      links.removeClass('cts-busy');
    });
  }

  function openQuick(btn, menu) {
    if (openMenu && openMenu.btn[0] === btn[0]) { closeQuick(); return; }
    closeQuick();
    var box = $('<div class="cts-quick" role="menu"><div class="cts-quick-empty"><i class="fa fa-circle-o-notch fa-spin"></i> Loading\u2026</div></div>').appendTo('body');
    openMenu = {box: box, btn: btn};
    btn.attr('aria-expanded', 'true');
    placeQuick(box, btn);
    get({action: 'quick', menu: menu}).done(function (r) {
      if (!openMenu || openMenu.box[0] !== box[0]) return;
      renderQuick(box, menu, r.items || []);
      placeQuick(box, btn);
    }).fail(function () { box.html('<div class="cts-quick-empty">Could not load. Reload the page.</div>'); });

    box.on('click', '[data-open]', function (e) { e.preventDefault(); const url=$(this).attr('data-open'),name=$(this).closest('.cts-quick-row').attr('data-name');window.open(window.gpWebUI?.destination(name,url)||url, '_blank', 'noopener'); closeQuick(); });
    box.on('click', '[data-console]', function (e) {
      e.preventDefault();
      // Same window options as Unraid's own VNC Remote.
      window.open($(this).data('console'), '_blank', 'scrollbars=yes,resizable=yes');
      closeQuick();
    });
    box.on('click', '[data-act]', function (e) {
      e.preventDefault();
      var a = $(this).data('act'), row = $(this).closest('.cts-quick-row'), name = row.attr('data-name');
      if (a==='stop'||a==='kill') {
        confirmStop(name,a).then(ok=>{if(ok)trayStop(menu,row,a);});
      } else quickAct(box, menu, row, a);
    });
  }

  function addQuickMenus() {
    var bar = window.CTS_BAR || {};
    (bar.quick || []).forEach(function (menu) {
      var a = $('#menu .nav-item > a[href="/' + menu + '"]');
      if (!a.length) return;
      var item = a.closest('.nav-item').addClass('cts-has-quick');
      var label = menu === 'VMs' ? 'VM favourites' : 'Container favourites';
      var btn = $('<a href="#" class="cts-quick-btn" role="button" aria-haspopup="true" aria-expanded="false" title="' + label + '" aria-label="' + label + '"><i class="fa fa-caret-down"></i></a>');
      btn.on('click', function (e) { e.preventDefault(); e.stopPropagation(); openQuick(btn, menu); });
      item.append(btn);
    });
    $(document).on('click', function (e) {
      if (openMenu && !$(e.target).closest('.cts-quick, .cts-quick-btn, dialog.gp-dialog').length) closeQuick();
    });
    $(document).on('keydown', function (e) { if (e.key === 'Escape') closeQuick(); });
    $(window).on('resize', function () { if (openMenu) placeQuick(openMenu.box, openMenu.btn); });
    $('#menu .nav-tile').on('scroll', closeQuick);
  }

  $(function () {
    decorateServers(window.CTS_TABS || []);
    addQuickMenus();
  });

  $(function () {
    var tabs = window.CTS_TABS || [];
    tabs.forEach(function (tab) {
      // Unraid renders each menu tab as <a href="/<page>" onclick="initab(...)">.
      var a = $('#menu .nav-item > a[href="/' + tab.page + '"]');
      if (!a.length) return;
      if (tab.type === 'page' && !tab.url) { a.closest('.nav-item').hide(); return; }
      a.attr('onclick', null).off('click').on('click', function (e) {
        if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        act(tab);
      });
    });
  });
})();
