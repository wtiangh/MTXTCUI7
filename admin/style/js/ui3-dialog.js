/* ============================================================
   UI3 原生对话框 v6 —— 照搬 deepseek 新示例
   成功/失败卡片(透明遮罩+SVG描边动画) + 二次确认弹窗(暗色遮罩+emoji)
   拦截 Swal.fire，API 兼容，无需改业务代码
   ============================================================ */
(function () {
  'use strict';

  /* ---------- 状态图标 SVG（描边动画，照搬示例） ---------- */
  function statusSvg(color, glow, pathD, sparkD) {
    return '<svg viewBox="0 0 400 400"><circle class="ui-circle-bg" cx="200" cy="200" r="160"/>' +
      '<circle class="ui-glow-circle" cx="200" cy="200" r="160"/>' +
      '<path class="ui-status-path" d="' + pathD + '"/>' +
      '<circle class="ui-sparkle s1" cx="310" cy="80" r="5"/>' +
      '<circle class="ui-sparkle s2" cx="70" cy="300" r="4"/>' +
      '<circle class="ui-sparkle s3" cx="80" cy="90" r="4"/>' +
      '<style>.ui-circle-bg{stroke:' + color + ';fill:none;stroke-width:10;stroke-linecap:round;transform-origin:center;transform:scale(0);transition:transform .5s cubic-bezier(.34,1.56,.64,1)}' +
      '.ui-active .ui-circle-bg{transform:scale(1);transition-delay:.1s}' +
      '.ui-glow-circle{stroke:' + glow + ';fill:none;stroke-width:5;opacity:0;transform-origin:center;transform:scale(.8);transition:opacity .6s ease,transform .6s ease}' +
      '.ui-active .ui-glow-circle{opacity:.5;transform:scale(1.1);transition-delay:.6s}' +
      '.ui-status-path{stroke:' + color + ';fill:none;stroke-width:14;stroke-linecap:round;stroke-linejoin:round;stroke-dasharray:360;stroke-dashoffset:360;transition:stroke-dashoffset .7s cubic-bezier(.34,1.56,.64,1);filter:drop-shadow(0 0 8px rgba(0,0,0,.08))}' +
      '.ui-active .ui-status-path{stroke-dashoffset:0;transition-delay:.35s}' +
      '.ui-sparkle{fill:' + (sparkD || '#94a3b8') + ';opacity:0;transform:scale(0);transition:opacity .4s ease,transform .4s cubic-bezier(.34,1.56,.64,1)}' +
      '.ui-active .s1{opacity:1;transform:scale(1);transition-delay:.9s}' +
      '.ui-active .s2{opacity:1;transform:scale(1);transition-delay:1s}' +
      '.ui-active .s3{opacity:1;transform:scale(1);transition-delay:1.1s}</style></svg>';
  }

  var STATUS_ICONS = {
    success: statusSvg('#10b981', '#34d399', 'M 120 230 L 180 290 L 300 160'),
    error:   statusSvg('#dc2626', '#f87171', 'M 135 135 L 265 265 M 265 135 L 135 265'),
    warning: statusSvg('#f59e0b', '#fbbf24', 'M 200 130 L 200 240 M 200 285 L 200 290'),
    info:    statusSvg('#0ea5e9', '#38bdf8', 'M 200 190 L 200 280 M 200 120 L 200 130')
  };

  /* ---------- 确认弹窗图标（描边 SVG，对齐设计稿 confirm-ic） ---------- */
  var CONFIRM_ICONS = {
    info: '<circle cx="12" cy="12" r="9"/><path d="M12 11v5.2"/><circle cx="12" cy="7.8" r=".6" fill="currentColor"/>',
    alert: '<path d="M12 3.8 2.8 19.5h18.4Z"/><path d="M12 9.5v4.6"/><circle cx="12" cy="16.9" r=".6" fill="currentColor"/>'
  };
  function confirmIcon(danger) {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
      (danger ? CONFIRM_ICONS.alert : CONFIRM_ICONS.info) + '</svg>';
  }

  /* ---------- 样式 ---------- */
  var CSS =
    '.ui-overlay{position:fixed;top:0;left:0;width:100%;height:100%;z-index:99999;display:flex;justify-content:center;align-items:center;pointer-events:none}' +
    /* 状态卡片层（透明遮罩） */
    '.ui-status{position:absolute;top:0;left:0;width:100%;height:100%;display:flex;justify-content:center;align-items:center;background:transparent;pointer-events:none;opacity:0;visibility:hidden;transition:opacity .4s ease,visibility .4s ease}' +
    '.ui-status.ui-active{opacity:1;visibility:visible;pointer-events:auto}' +
    '.ui-status-card{background:var(--surface,#fff);border-radius:32px;padding:40px 50px 44px;box-shadow:0 30px 60px rgba(0,0,0,.2),0 10px 30px rgba(0,0,0,.08);transform:scale(.6) translateY(30px);transition:transform .5s cubic-bezier(.34,1.56,.64,1),opacity .4s ease;opacity:0;display:flex;flex-direction:column;align-items:center;max-width:420px;width:90%;pointer-events:auto;border:1px solid var(--border,#e2e8f0)}' +
    '.ui-status.ui-active .ui-status-card{transform:scale(1) translateY(0);opacity:1}' +
    '.ui-status-icon{width:130px;height:130px;margin-bottom:24px}' +
    '.ui-status-icon svg{width:100%;height:100%;display:block;overflow:visible}' +
    '.ui-status-title{color:var(--text,#1e293b);font-size:24px;font-weight:700;letter-spacing:1px;margin-bottom:4px;opacity:0;transform:translateY(12px);transition:opacity .5s ease,transform .5s ease}' +
    '.ui-status.ui-active .ui-status-title{opacity:1;transform:translateY(0);transition-delay:.45s}' +
    '.ui-status-sub{color:var(--text-2,#64748b);font-size:15px;letter-spacing:.5px;opacity:0;transform:translateY(8px);transition:opacity .5s ease,transform .5s ease}' +
    '.ui-status.ui-active .ui-status-sub{opacity:1;transform:translateY(0);transition-delay:.6s}' +
    '.ui-status-actions{margin-top:24px;opacity:0;transform:translateY(10px);transition:opacity .4s ease,transform .4s ease}' +
    '.ui-status.ui-active .ui-status-actions{opacity:1;transform:translateY(0);transition-delay:.75s}' +
    '.ui-close-btn{padding:10px 40px;font-size:15px;font-weight:600;background:var(--surface-2,#f1f5f9);border:none;border-radius:40px;cursor:pointer;letter-spacing:.5px;color:var(--text,#334155);box-shadow:0 4px 12px rgba(0,0,0,.04);transition:all .2s ease}' +
    '.ui-close-btn:hover{background:var(--border,#e2e8f0);box-shadow:0 6px 20px rgba(0,0,0,.08);transform:translateY(-2px) scale(1.02)}' +
    '.ui-close-btn.danger{color:#dc2626;background:#fef2f2}' +
    '.ui-close-btn.danger:hover{background:#fee2e2}' +
    /* 确认弹窗层（暗色模糊遮罩，对齐设计稿 .confirm-bg） */
    '.ui-confirm{position:absolute;top:0;left:0;width:100%;height:100%;display:flex;justify-content:center;align-items:center;background:rgba(4,6,9,.62);backdrop-filter:blur(2px);-webkit-backdrop-filter:blur(2px);opacity:0;visibility:hidden;transition:opacity .25s ease,visibility .25s ease;padding:16px}' +
    '.ui-confirm.ui-active{opacity:1;visibility:visible;pointer-events:auto}' +
    '.ui-confirm-card{background:var(--surface,#fff);border:1px solid var(--line,#d8dfe6);border-radius:12px;max-width:448px;width:100%;padding:24px;box-shadow:var(--shadow,0 24px 60px rgba(0,0,0,.18));transform:scale(.94) translateY(12px);transition:transform .25s cubic-bezier(.34,1.4,.64,1),opacity .25s ease;opacity:0;position:relative}' +
    '.ui-confirm.ui-active .ui-confirm-card{transform:scale(1) translateY(0);opacity:1}' +
    '.ui-confirm-close{position:absolute;top:14px;right:16px;width:30px;height:30px;display:inline-flex;align-items:center;justify-content:center;font-size:20px;line-height:1;color:#94a3b8;cursor:pointer;background:none;border:0;border-radius:6px;transition:color .2s,background-color .2s}' +
    '.ui-confirm-close:hover{color:#475569;background:var(--surface2,#f1f5f9)}' +
    '.ui-confirm-emoji{display:inline-flex;align-items:center;justify-content:center;width:42px;height:42px;border-radius:50%;flex:none;color:var(--brand,#f0a202);background:color-mix(in srgb,var(--brand,#f0a202) 12%,transparent);border:1px solid color-mix(in srgb,var(--brand,#f0a202) 45%,transparent)}' +
    '.ui-confirm-emoji svg{width:22px;height:22px;display:block}' +
    '.ui-confirm-emoji.danger{color:var(--bad,#d92d20);background:color-mix(in srgb,var(--bad,#d92d20) 9%,transparent);border-color:color-mix(in srgb,var(--bad,#d92d20) 55%,transparent)}' +
    '.ui-confirm-head{display:flex;gap:14px;align-items:flex-start;padding-right:30px}' +
    '.ui-confirm-title{font-size:18px;font-weight:800;color:var(--ink,#151a20);margin:9px 0 0;line-height:1.3}' +
    '.ui-confirm-text{font-size:14px;color:var(--muted,#57636f);line-height:1.72;margin:12px 0 0 56px;word-break:break-word}' +
    '.ui-confirm-text b{color:var(--ink,#151a20)}' +
    '.ui-confirm-text:empty{display:none}' +
    '.ui-confirm-input{display:block;width:calc(100% - 56px);margin:12px 0 6px 56px;box-sizing:border-box;padding:10px 14px;border:1px solid var(--line,#d8dfe6);border-radius:8px;font-size:14px;font-family:inherit;background:var(--surface,#fff);color:var(--ink,#151a20);outline:none}' +
    '.ui-confirm-input:focus{border-color:var(--brand,#f0a202);box-shadow:0 0 0 3px color-mix(in srgb,var(--brand,#f0a202) 22%,transparent)}' +
    '.ui-confirm-error{min-height:16px;margin:2px 0 10px 56px;color:#dc2626;font-size:12.5px;text-align:left}' +
    '.ui-confirm-actions{display:flex;gap:10px;justify-content:flex-end;margin-top:24px;flex-wrap:wrap}' +
    '.ui-btn{padding:0 18px;min-height:40px;font-size:14px;font-weight:600;border-radius:7px;cursor:pointer;border:1px solid var(--line,#d8dfe6);background:var(--surface,#fff);color:var(--ink,#151a20);transition:border-color .15s,filter .15s,background-color .15s;outline:none;display:inline-flex;align-items:center;justify-content:center}' +
    '.ui-btn:active{transform:scale(.98)}' +
    '.ui-btn-primary{background:var(--brand,#f0a202);border-color:var(--brand,#f0a202);color:var(--brand-ink,#1c1300);font-weight:700;box-shadow:0 1px 0 rgba(0,0,0,.18),inset 0 1px 0 rgba(255,255,255,.22)}' +
    '.ui-btn-primary:hover{filter:brightness(1.07)}' +
    '.ui-btn-primary.danger{background:var(--bad,#d92d20);border-color:var(--bad,#d92d20);color:#fff}' +
    '.ui-btn-primary.danger:hover{filter:brightness(1.08)}' +
    '.ui-btn-primary.success{background:#10b981;border-color:#10b981;color:#fff}' +
    '.ui-btn-cancel{background:var(--surface,#fff);color:var(--ink,#151a20)}' +
    '.ui-btn-cancel:hover{border-color:var(--brand,#f0a202);color:var(--brand-text,#a35c00)}' +
    '@media(max-width:560px){.ui-confirm-card{padding:20px}.ui-confirm-text,.ui-confirm-input,.ui-confirm-error{margin-left:0}.ui-confirm-actions .ui-btn{flex:1}}' +
    /* 轻量通知：底部居中胶囊，成功用品牌色，错误/警告/信息按语义换色（对齐设计稿 #toast） */
    '.ui-toast{position:fixed;left:50%;bottom:calc(26px + max(env(safe-area-inset-bottom,0px),0px));transform:translate(-50%,20px);background:var(--brand);color:var(--brand-ink);padding:11px 22px;border-radius:8px;font-weight:800;font-size:15px;letter-spacing:.2px;z-index:100000;opacity:0;pointer-events:none;transition:opacity .25s ease,transform .25s ease;max-width:92vw;text-align:center;box-shadow:var(--shadow)}' +
    '.ui-toast.ui-show{opacity:1;transform:translate(-50%,0)}' +
    '.ui-toast.ui-toast-error{background:var(--bad);color:#fff}' +
    '.ui-toast.ui-toast-warning{background:var(--warn);color:#fff}' +
    '.ui-toast.ui-toast-info{background:var(--info);color:#fff}';

  /* ---------- 注入 ---------- */
  var styleEl = document.createElement('style');
  styleEl.textContent = CSS;
  document.head.appendChild(styleEl);

  var overlayEl = null;
  var statusEl = null, confirmEl = null;
  var currentResolve = null, autoTimer = null, toastTimer = null;
  var currentOpts = null; // 当前弹窗参数（用于 allowOutsideClick/allowEscapeKey 判断）

  function init() {
    if (overlayEl) return;
    var d = document.createElement('div');
    d.innerHTML =
      '<div class="ui-overlay" id="uiOverlay">' +
        '<div class="ui-status" id="uiStatus">' +
          '<div class="ui-status-card">' +
            '<div class="ui-status-icon" id="uiStatusIcon"></div>' +
            '<div class="ui-status-title" id="uiStatusTitle"></div>' +
            '<div class="ui-status-sub" id="uiStatusSub"></div>' +
            '<div class="ui-status-actions" id="uiStatusActions"></div>' +
          '</div>' +
        '</div>' +
        '<div class="ui-confirm" id="uiConfirm">' +
          '<div class="ui-confirm-card">' +
            '<button type="button" class="ui-confirm-close" id="uiConfirmClose" aria-label="关闭">✕</button>' +
            '<div class="ui-confirm-head">' +
              '<span class="ui-confirm-emoji" id="uiConfirmEmoji"></span>' +
              '<h3 class="ui-confirm-title" id="uiConfirmTitle"></h3>' +
            '</div>' +
            '<p class="ui-confirm-text" id="uiConfirmText"></p>' +
            '<div id="uiConfirmInputWrap"></div>' +
            '<div class="ui-confirm-actions" id="uiConfirmActions"></div>' +
          '</div>' +
        '</div>' +
        '<div class="ui-toast" id="uiToast"></div>' +
      '</div>';
    overlayEl = d.firstElementChild;
    statusEl = overlayEl.querySelector('#uiStatus');
    confirmEl = overlayEl.querySelector('#uiConfirm');
    document.body.appendChild(overlayEl);

    // 状态卡片：点击遮罩空白关闭（allowOutsideClick:false 时禁止）
    statusEl.addEventListener('click', function (e) {
      if (e.target !== statusEl) return;
      if (currentOpts && currentOpts.allowOutsideClick === false) return;
      hideStatus('backdrop');
    });
    // 确认弹窗：点击遮罩关闭（取消）（allowOutsideClick:false 时禁止）
    confirmEl.addEventListener('click', function (e) {
      if (e.target !== confirmEl) return;
      if (currentOpts && currentOpts.allowOutsideClick === false) return;
      dismissConfirm('backdrop');
    });
    confirmEl.querySelector('#uiConfirmClose').addEventListener('click', function () { dismissConfirm('close'); });
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      // allowEscapeKey:false 时禁止 Esc 关闭
      if (currentOpts && currentOpts.allowEscapeKey === false) return;
      if (confirmEl.classList.contains('ui-active')) dismissConfirm('esc');
      else if (statusEl.classList.contains('ui-active')) hideStatus('esc');
    });
  }

  function clearTimer() { clearTimeout(autoTimer); autoTimer = null; }

  /* ---------- 轻量通知：底部居中胶囊（对齐设计稿 #toast） ---------- */
  function showToast(msg, timer, type) {
    return new Promise(function (resolve) {
      init();
      var el = document.getElementById('uiToast');
      el.className = 'ui-toast' + (type ? ' ui-toast-' + type : '');
      el.textContent = String(msg == null ? '' : msg);
      el.classList.add('ui-show');
      clearTimeout(toastTimer);
      toastTimer = setTimeout(function () {
        el.classList.remove('ui-show');
        resolve({ isConfirmed: true, isDismissed: false });
      }, Math.max(Number(timer) || 0, 2000));
    });
  }

  /* ---------- 状态卡片（成功无按钮自动关 / 失败带按钮） ---------- */
  function showStatus(opts) {
    return new Promise(function (resolve) {
      init();
      clearTimer();
      confirmEl.classList.remove('ui-active');
      currentResolve = resolve;
      currentOpts = opts;

      statusEl.classList.remove('ui-active');

      // 图标
      var icon = STATUS_ICONS[opts.icon] || STATUS_ICONS.info;
      document.getElementById('uiStatusIcon').innerHTML = icon;

      // 标题 / 副标题
      document.getElementById('uiStatusTitle').textContent = opts.title || '';
      var sub = document.getElementById('uiStatusSub');
      if (opts.text) { sub.textContent = opts.text; sub.style.display = ''; }
      else if (opts.html) { sub.innerHTML = opts.html; sub.style.display = ''; }
      else { sub.textContent = ''; sub.style.display = 'none'; }

      // 按钮（error/warning/info 带"知道了"，success 无按钮）
      var actions = document.getElementById('uiStatusActions');
      actions.innerHTML = '';
      var withBtn = !(opts.showConfirmButton === false);
      if (withBtn) {
        var btn = document.createElement('button');
        btn.className = 'ui-close-btn' + (opts.icon === 'error' ? ' danger' : '');
        btn.textContent = opts.confirmButtonText || '知道了';
        btn.addEventListener('click', function () {
          statusEl.classList.remove('ui-active');
          clearTimer();
          resolve({ isConfirmed: true, isDismissed: false });
          currentResolve = null;
        });
        actions.appendChild(btn);
      }

      void statusEl.offsetWidth;
      statusEl.classList.add('ui-active');

      // 带 timer 的提示（无论是否有按钮）到时自动关闭，与 SweetAlert2 行为一致
      if (opts.timer) {
        autoTimer = setTimeout(function () {
          statusEl.classList.remove('ui-active');
          if (currentResolve) { currentResolve({ isConfirmed: true, isDismissed: false }); currentResolve = null; }
        }, opts.timer);
      }
    });
  }

  function hideStatus(reason) {
    clearTimer();
    statusEl.classList.remove('ui-active');
    if (currentResolve) { currentResolve({ isConfirmed: false, isDismissed: true, dismiss: reason }); currentResolve = null; }
  }

  /* ---------- 二次确认弹窗 ---------- */
  function showConfirm(opts) {
    return new Promise(function (resolve) {
      init();
      clearTimer();
      statusEl.classList.remove('ui-active');
      currentResolve = resolve;
      currentOpts = opts;

      confirmEl.classList.remove('ui-active');

      // 危险操作判定：显式 danger 或 confirmButtonColor 为红 / 图标为 error/warning
      var isDanger = opts.danger === true || opts.icon === 'error' || opts.confirmButtonColor === '#ef4444';

      // 图标（描边 SVG，danger 时变红）
      var emojiEl = document.getElementById('uiConfirmEmoji');
      emojiEl.className = 'ui-confirm-emoji' + (isDanger ? ' danger' : '');
      emojiEl.innerHTML = confirmIcon(isDanger);

      // 标题
      document.getElementById('uiConfirmTitle').textContent = opts.title || '确认操作';

      // 正文
      var text = document.getElementById('uiConfirmText');
      if (opts.html) { text.innerHTML = opts.html; text.style.display = ''; }
      else { text.textContent = opts.text || ''; text.style.display = opts.text ? '' : 'none'; }

      // 输入框（兼容 SweetAlert2 的 input / inputValidator，用于“输入指定内容确认”类操作）
      var inputWrap = document.getElementById('uiConfirmInputWrap');
      inputWrap.innerHTML = '';
      var inputEl = null;
      if (opts.input) {
        inputEl = document.createElement('input');
        inputEl.className = 'ui-confirm-input';
        inputEl.type = (opts.input === 'password') ? 'password' : (opts.input === 'number' ? 'number' : 'text');
        inputEl.value = (opts.inputValue !== undefined && opts.inputValue !== null) ? String(opts.inputValue) : '';
        inputEl.placeholder = opts.inputPlaceholder || '';
        if (opts.inputAttributes && typeof opts.inputAttributes === 'object') {
          for (var attr in opts.inputAttributes) {
            if (Object.prototype.hasOwnProperty.call(opts.inputAttributes, attr)) {
              inputEl.setAttribute(attr, String(opts.inputAttributes[attr]));
            }
          }
        }
        inputWrap.appendChild(inputEl);
        var errEl = document.createElement('div');
        errEl.className = 'ui-confirm-error';
        errEl.id = 'uiConfirmError';
        inputWrap.appendChild(errEl);
      }

      // 按钮
      var actions = document.getElementById('uiConfirmActions');
      actions.innerHTML = '';

      if (opts.showCancelButton) {
        var cb = document.createElement('button');
        cb.className = 'ui-btn ui-btn-cancel';
        cb.textContent = opts.cancelButtonText || '取消';
        cb.addEventListener('click', function () { dismissConfirm('cancel'); });
        actions.appendChild(cb);
      }

      var kb = document.createElement('button');
      kb.className = 'ui-btn ui-btn-primary';
      if (isDanger) kb.classList.add('danger');
      else if (opts.confirmButtonColor === '#10b981') kb.classList.add('success');
      kb.textContent = opts.confirmButtonText || '确认';
      kb.addEventListener('click', function () {
        // 输入校验：返回字符串视为错误，保持弹窗打开并聚焦输入框
        if (inputEl && typeof opts.inputValidator === 'function') {
          var msg = opts.inputValidator(inputEl.value);
          if (msg) {
            var e = document.getElementById('uiConfirmError');
            if (e) e.textContent = String(msg);
            inputEl.focus();
            return;
          }
        }
        confirmEl.classList.remove('ui-active');
        clearTimer();
        resolve({ isConfirmed: true, isDismissed: false, value: inputEl ? inputEl.value : undefined });
        currentResolve = null;
      });
      actions.appendChild(kb);

      void confirmEl.offsetWidth;
      confirmEl.classList.add('ui-active');
      if (inputEl) {
        setTimeout(function () { try { inputEl.focus(); } catch (e) {} }, 120);
      }
    });
  }

  function dismissConfirm(reason) {
    clearTimer();
    confirmEl.classList.remove('ui-active');
    if (currentResolve) { currentResolve({ isConfirmed: false, isDismissed: true, dismiss: reason }); currentResolve = null; }
  }

  /* ---------- 拦截 Swal.fire ---------- */
  if (typeof Swal !== 'undefined' && Swal.fire) {
    var _origSwal = Swal.fire.bind(Swal);
    Swal.fire = function () {
      var args = Array.prototype.slice.call(arguments);
      var o = {};

      if (args.length === 1 && typeof args[0] === 'object' && args[0] !== null) {
        o = args[0];
      } else if (args.length >= 2 && typeof args[0] === 'string') {
        o.title = args[0];
        if (typeof args[1] === 'string') { o.text = args[1]; o.icon = args[2]; }
        else { o.icon = args[1]; }
      }

      // 二次确认（有取消按钮）→ 确认弹窗
      if (o.showCancelButton) return showConfirm(o);
      // 统一走底部胶囊提示：短消息一条不打断操作，多行/富文本详情才用状态卡片承载
      var body = o.html || o.text || '';
      var isMultiline = /<(div|ul|ol|p|br|table|pre|span style)/i.test(body) || String(body).indexOf('\n') >= 0;
      if (!isMultiline) {
        var tone = (o.icon === 'error' || o.icon === 'success' || o.icon === 'warning' || o.icon === 'info') ? o.icon : '';
        // 标题只是「错误/提示/警告」这类类型标签时，正文才是用户要看的信息
        var genericTitle = /^(错误|提示|警告|成功|信息|注意)$/.test(String(o.title || '').trim());
        var msg = (genericTitle ? (o.text || o.title) : (o.title || o.text)) || '';
        return showToast(msg, o.timer || (o.icon === 'error' ? 4000 : 3000), tone);
      }
      return showStatus(o);
    };
    Swal.mixin = function () { return Swal; };
  }
})();
