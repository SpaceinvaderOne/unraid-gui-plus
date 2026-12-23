/* GUI Plus independent header text and fades. GPL-3.0. */
(function(){
  'use strict';
  var css=document.getElementById('gui-header-fade-style')||document.createElement('style');css.id='gui-header-fade-style';if(!css.parentNode)document.head.append(css);
  function colour(v){return v==='white'?'#ffffff':v==='black'?'#111111':/^#[0-9a-f]{6}$/i.test(v||'')?v:'';}
  function bright(c){var m=(c||'').match(/[\d.]+/g)||[];if(c&&c.charAt(0)==='#')m=[parseInt(c.slice(1,3),16),parseInt(c.slice(3,5),16),parseInt(c.slice(5,7),16)];return m.length>=3&&Number(m[0])*.2126+Number(m[1])*.7152+Number(m[2])*.0722>140;}
  function apply(h){
    h=h||{};var mode=h.fade||'default',html=document.documentElement;
    ['gp-brand-compact','gp-brand-hidden','gp-header-swapped','gp-identity-name','gp-identity-description','gp-identity-hidden','gp-header-text-white','gp-header-text-black','gp-header-shadow'].forEach(function(c){html.classList.remove(c);});
    if(['compact','hidden'].indexOf(h.branding)>=0)html.classList.add('gp-brand-'+h.branding);
    if(h.position==='swapped')html.classList.add('gp-header-swapped');if(['name','description','hidden'].indexOf(h.identity)>=0)html.classList.add('gp-identity-'+h.identity);if(h.shadow)html.classList.add('gp-header-shadow');
    var left=colour(h.textLeft||h.text),right=colour(h.textRight||h.text);
    ['left','right'].forEach(function(side){html.style.removeProperty('--gp-header-'+side+'-color');});
    if(left)html.style.setProperty('--gp-header-left-color',left);if(right)html.style.setProperty('--gp-header-right-color',right);
    html.classList.toggle('gp-sided-text',!!left||!!right);
    var swapped=h.position==='swapped'&&innerWidth>=900;
    var name=document.querySelector('#header .uh-name'),version=document.querySelector('#header .header-version-trigger');
    function resolved(side){return (side==='left'?left:right)||((side==='left')===swapped?(name?getComputedStyle(name).color:''):(version?getComputedStyle(version).color:''))||'#ffffff';}
    ['left','right'].forEach(function(side){html.style.setProperty('--gp-shadow-'+side,bright(resolved(side))?'rgba(0,0,0,.9)':'rgba(255,255,255,.95)');});
    html.classList.toggle('gp-custom-fade',mode!=='default');if(mode==='default'){css.textContent='';return;}
    function gradient(side){var f=h[side==='left'?'fadeLeft':'fadeRight']||{},c=f.color||h.fadeColor||'auto';if(c==='auto')c=bright(resolved(side))?'dark':'light';var rgb=c==='light'?'255,255,255':'0,0,0';var strength=Math.max(0,Math.min(100,Number(f.strength??h.fadeStrength??80)))/100,width=Math.max(10,Math.min(50,Number(f.width??h.fadeWidth??30)));return 'linear-gradient(to '+(side==='left'?'right':'left')+',rgba('+rgb+','+strength+') 0%,rgba('+rgb+','+strength+') '+(width*.25)+'%,rgba('+rgb+',0) '+width+'%)';}
    var layers=mode==='both'?gradient('left')+','+gradient('right'):mode==='left'?gradient('left'):mode==='right'?gradient('right'):'none';
    css.textContent='html.gp-custom-fade #header .unraid-banner-gradient-layer{display:none!important}html.gp-custom-fade #header #UnraidHeader:before{content:"";position:absolute;inset:0;pointer-events:none;z-index:0;background-image:'+layers+';}';
  }
  window.guiHeaderFade={apply:apply};
  if(window.GUI_HEADER_FADE){apply(window.GUI_HEADER_FADE);if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',function(){apply(window.GUI_HEADER_FADE);});}
})();
