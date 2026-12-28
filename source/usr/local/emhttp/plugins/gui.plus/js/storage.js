/* GUI Plus: native storage totals on Main and Shares. GPL-3.0. */
(function(){
  $(function(){
    var shares=!!window.CTS_STORAGE_SHARES,content=$('#displaybox .content').first(),scope='',sequence=0;
    if(!content.length)return;
    var strip=$('<div class="title cts-server-storage" title="Usable filesystem capacity, counted once per array disk or pool. Share restrictions and quotas still apply."><strong class="cts-storage-title">Server storage</strong><span>Total: <b data-total></b></span><span>Used: <b data-used></b></span><span>Free: <b data-free></b></span><span class="usage-bar"><span></span></span><small data-partial></small></div>');
    $('<style>.cts-server-storage{display:flex!important;justify-content:flex-start!important;align-items:center;gap:24px;flex-wrap:wrap;margin-bottom:18px}.cts-server-storage>span,.cts-server-storage>small{font-size:1.3rem;letter-spacing:normal;text-transform:none}.cts-server-storage .usage-bar{float:none;margin:0}.cts-server-storage .cts-storage-title{margin-right:0}.cts-server-storage>.cts-storage-heading{display:inline-flex;align-items:center;gap:10px;font-size:inherit;letter-spacing:inherit}.cts-server-storage>.cts-storage-figures{display:inline-flex;align-items:center;justify-content:flex-end;gap:24px;flex-wrap:wrap;margin-left:auto}.cts-storage-figures small:empty{display:none}.cts-shares-capacity{display:flex!important;align-items:center;justify-content:flex-start!important;gap:24px;flex-wrap:wrap}.cts-shares-capacity>.cts-storage-summary{display:inline-flex;align-items:center;gap:14px;flex-wrap:wrap;margin-left:auto;font-size:1.3rem;letter-spacing:normal;font-weight:normal;text-transform:none}.cts-storage-summary .usage-bar{float:none;margin:0}</style>').appendTo('head');
    if(shares){
      var table=$('#shareslist').closest('table'),heading=table.closest('.content').children('.title').first();
      if(!heading.length)return;
      strip.removeClass('title cts-server-storage').addClass('cts-storage-summary');
      heading.addClass('cts-shares-capacity').append(strip);
      // The native heading's empty right spacer must not separate our figures.
      heading.children('.right:empty').css('flex','0 0 auto');
    }else {
      var label=strip.children('.cts-storage-title');
      var title=$('<span class="cts-storage-heading"><i class="fa fa-server" aria-hidden="true"></i></span>');
      label.before(title);title.append(label);
      var figures=$('<span class="cts-storage-figures"></span>');
      strip.children('span').not(title).appendTo(figures);
      strip.children('small').appendTo(figures);
      strip.append(figures);content.prepend(strip);
    }
    var running=false,queued=false;
    function refresh(){
      if(document.hidden)return;
      if(running){queued=true;return;}
      running=true;
      var request=++sequence;
      $.ajax({url:'/plugins/gui.plus/include/action.php',data:{action:'serverstorage',storage:scope},dataType:'json',timeout:8000}).done(function(r){
        if(request!==sequence||queued)return;
        var u=r.storage;if(!u)return;
        if(u.dedicated){
          strip.find('.cts-storage-title').text(scope);
          strip.find('[data-total],[data-used],[data-free]').text('N/A');
          strip.find('.usage-bar>span').removeAttr('class').css('width','0%').text('');
          strip.find('[data-partial]').text('Dedicated boot pool. No data storage.');return;
        }
        strip.find('[data-total]').text(u.totalText);strip.find('[data-used]').text(u.usedText);strip.find('[data-free]').text(u.freeText);
        strip.find('.usage-bar>span').attr('class',u.color||'').css('width',Math.max(0,Math.min(100,u.pct))+'%').text(u.pct+'%');
        const kind=u.hasArray?(u.hasPools?'array and pools':'array'):u.hasPools?'pools':'';
        strip.find('.cts-storage-title').text(scope||('Server storage'+(kind?' ('+kind+')':'')));
        strip.find('[data-partial]').text(u.partial?'Partial total — some storage is not mounted':u.count===0?'No mounted storage':'');
      }).always(function(){running=false;if(queued){queued=false;refresh();}});
    }
    document.addEventListener('visibilitychange',function(){if(!document.hidden)refresh();});
    if(shares)$(document).on('cts-storage-scope',function(e,value){scope=value||'';refresh();});
    refresh();setInterval(refresh,15000);
  });
})();
