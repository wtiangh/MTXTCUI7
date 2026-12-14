/* PicNest UI3 共享脚本：主题切换 / 轻提示 / 复制 / 图标 */
(function(){
  'use strict';
  var P = {
    image:'<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.6"/><path d="m5 17 4.5-4.5 3 3L16 12l3 3"/>',
    upload:'<path d="M12 16V4m0 0 4 4m-4-4L8 8"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
    cloud:'<path d="M7 18a4.5 4.5 0 1 1 .6-8.96A5.5 5.5 0 0 1 18.3 11 3.8 3.8 0 0 1 17.5 18Z"/>',
    link:'<path d="M10 14a4 4 0 0 0 6 .4l3-3a4 4 0 1 0-5.6-5.6L12 7"/><path d="M14 10a4 4 0 0 0-6-.4l-3 3a4 4 0 1 0 5.6 5.6L12 17"/>',
    copy:'<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/>',
    check:'<path d="M4.8 12.6 9.6 17.4 19.2 6.8"/>',
    checkCircle:'<circle cx="12" cy="12" r="9"/><path d="m8.2 12.4 2.6 2.6 5-5.4"/>',
    star:'<path d="m12 3.6 2.5 5.2 5.7.7-4.2 4 1.1 5.6L12 16.4l-5.1 2.7L8 13.5l-4.2-4 5.7-.7Z"/>',
    plus:'<path d="M12 5v14M5 12h14"/>',
    arrowRight:'<path d="M4 12h15m0 0-6-6m6 6-6 6"/>',
    alert:'<path d="M12 3.8 2.8 19.5h18.4Z"/><path d="M12 9.5v4.6"/><circle cx="12" cy="16.9" r=".4" fill="currentColor"/>',
    info:'<circle cx="12" cy="12" r="9"/><path d="M12 11v5.2"/><circle cx="12" cy="7.8" r=".4" fill="currentColor"/>',
    grid:'<rect x="4" y="4" width="7" height="7" rx="1.5"/><rect x="13" y="4" width="7" height="7" rx="1.5"/><rect x="4" y="13" width="7" height="7" rx="1.5"/><rect x="13" y="13" width="7" height="7" rx="1.5"/>',
    folder:'<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/>',
    key:'<circle cx="8" cy="15" r="4.5"/><path d="m11.2 11.8 8.3-8.3M16 7l3 3M13.5 9.5l2.5 2.5"/>',
    user:'<circle cx="12" cy="8" r="4"/><path d="M4.5 20.5a7.5 7.5 0 0 1 15 0"/>',
    users:'<circle cx="9" cy="8.5" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 5.5a3.5 3.5 0 0 1 0 6.4M17.8 14.2A6.5 6.5 0 0 1 21.5 20"/>',
    shield:'<path d="M12 3 5 5.8v5.4c0 4.6 3 7.7 7 9.3 4-1.6 7-4.7 7-9.3V5.8Z"/><path d="m9.2 11.9 2 2 3.8-4.3"/>',
    chart:'<path d="M4 20V10M10 20V4M16 20v-8M21 20H3"/>',
    gear:'<circle cx="12" cy="12" r="3.2"/><path d="M12 2.8v3M12 18.2v3M2.8 12h3M18.2 12h3M5.5 5.5l2.1 2.1M16.4 16.4l2.1 2.1M18.5 5.5l-2.1 2.1M7.6 16.4l-2.1 2.1"/>',
    bell:'<path d="M6 16v-5a6 6 0 1 1 12 0v5l1.5 3h-15Z"/><path d="M10 21a2.2 2.2 0 0 0 4 0"/>',
    zap:'<path d="M13 2 4.5 13.5H11L9.5 22 19 10h-6.5Z"/>',
    globe:'<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.7 2.6 4 5.7 4 9s-1.3 6.4-4 9c-2.7-2.6-4-5.7-4-9s1.3-6.4 4-9Z"/>',
    db:'<ellipse cx="12" cy="5.5" rx="7.5" ry="2.8"/><path d="M4.5 5.5v13c0 1.5 3.4 2.8 7.5 2.8s7.5-1.3 7.5-2.8v-13M4.5 12c0 1.5 3.4 2.8 7.5 2.8s7.5-1.3 7.5-2.8"/>',
    trash:'<path d="M4 7h16M9 7V4h6v3M6.5 7l1 13h9l1-13M10 11v6M14 11v6"/>',
    search:'<circle cx="11" cy="11" r="7"/><path d="m20.5 20.5-4.8-4.8"/>',
    eye:'<path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12Z"/><circle cx="12" cy="12" r="3"/>',
    crown:'<path d="m3 18 1.5-9L9 13l3-7 3 7 4.5-4L21 18Z"/><path d="M4 21h16"/>',
    ticket:'<path d="M3 9V7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2a2.5 2.5 0 0 0 0 5v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-2a2.5 2.5 0 0 0 0-5Z"/><path d="M13 5v2M13 11v2M13 17v2"/>',
    code:'<path d="m8 7-5 5 5 5M16 7l5 5-5 5"/>',
    logout:'<path d="M14 4h-7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h7M10 12h11m0 0-3.5-3.5M21 12l-3.5 3.5"/>',
    moon:'<path d="M20 14.5A8.5 8.5 0 1 1 9.5 4a7 7 0 0 0 10.5 10.5Z"/>',
    sun:'<circle cx="12" cy="12" r="4"/><path d="M12 2.5v2.5M12 19v2.5M2.5 12H5M19 12h2.5M5 5l1.8 1.8M17.2 17.2 19 19M19 5l-1.8 1.8M6.8 17.2 5 19"/>',
    home:'<path d="m3.5 11 8.5-7.5L20.5 11M6 9.5V20h12V9.5"/>',
    x:'<path d="M6 6l12 12M18 6 6 18"/>',
    lock:'<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
    mail:'<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3.5 7 8.5 6 8.5-6"/>',
    refresh:'<path d="M20 12a8 8 0 1 1-2.3-5.7M20 3v5h-5"/>',
    download:'<path d="M12 4v12m0 0 4-4m-4 4-4-4"/><path d="M4 17v2a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-2"/>',
    ext:'<path d="M14 4h6v6M20 4 11 13M19 13.5V19a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h5.5"/>',
    menu:'<path d="M4 7h16M4 12h16M4 17h16"/>',
    book:'<path d="M5 4h13a1 1 0 0 1 1 1v15H6a2 2 0 0 1-2-2Z"/><path d="M5 16a2 2 0 0 1 2-2h12"/>'
  };
  function icon(name, size){
    var p = P[name] || P.info;
    return '<svg class="ic"' + (size ? ' style="width:' + size + 'px;height:' + size + 'px"' : '') +
      ' viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p + '</svg>';
  }
  function toast(msg){
    var t = document.getElementById('toast');
    if(!t){ t = document.createElement('div'); t.id = 'toast'; document.body.appendChild(t); }
    t.textContent = msg; t.classList.add('show');
    clearTimeout(t._h); t._h = setTimeout(function(){ t.classList.remove('show'); }, 2800);
  }
  function copy(text, msg){
    function done(){ toast(msg || '已复制到剪贴板'); }
    if(navigator.clipboard && navigator.clipboard.writeText){
      navigator.clipboard.writeText(text).then(done, fallback);
    } else { fallback(); }
    function fallback(){
      var ta = document.createElement('textarea');
      ta.value = text; document.body.appendChild(ta); ta.select();
      try { document.execCommand('copy'); } catch(e) {}
      ta.remove(); done();
    }
  }
  function applyTheme(t){
    document.documentElement.setAttribute('data-theme', t);
    try { localStorage.setItem('theme', t); } catch(e) {}
    document.querySelectorAll('[data-theme-toggle]').forEach(function(b){
      b.innerHTML = t === 'dark' ? icon('sun', 16) : icon('moon', 16);
    });
  }
  function initTheme(){
    var t = 'light';
    try { t = localStorage.getItem('theme') || 'light'; } catch(e) {}
    applyTheme(t);
  }
  function toggleTheme(){
    applyTheme(document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark');
  }
  document.addEventListener('click', function(e){
    var b = e.target.closest ? e.target.closest('[data-theme-toggle]') : null;
    if(b){ e.preventDefault(); toggleTheme(); }
  });
  document.addEventListener('DOMContentLoaded', initTheme);
  if(document.readyState !== 'loading') initTheme();
  window.UI3 = { icon: icon, toast: toast, copy: copy, initTheme: initTheme, toggleTheme: toggleTheme };
})();
