// 基础交互：按钮状态提示、确认、进度轮询由各页内联处理
(function () {
  window.miniBusy = function (btn, text) {
    if (!btn) return;
    var old = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '⏳ ' + (text || '处理中…');
    return function () { btn.disabled = false; btn.innerHTML = old; };
  };
  window.miniConfirm = function (msg) { return window.confirm(msg); };

  // 通用图片字段：缩略预览 + 直接上传 + URL 兜底（复用 UEditor uploadimage 端点）
  function initImageFields() {
    var fields = document.querySelectorAll('[data-image-field]');
    if (!fields.length) return;
    fields.forEach(function (wrap) {
      var input = wrap.querySelector('.img-url');
      var altInput = wrap.querySelector('.img-alt');
      var file = wrap.querySelector('.img-file');
      var preview = wrap.querySelector('.img-preview');
      var upBtn = wrap.querySelector('.img-upload-btn');
      var clearBtn = wrap.querySelector('.img-clear-btn');
      if (!input || !file || !preview) return;

      function render() {
        var v = (input.value || '').trim();
        preview.innerHTML = v
          ? '<img src="' + v + '" alt="预览" onerror="this.style.display=\'none\'">'
          : '<span class="img-ph">无图</span>';
      }
      upBtn && upBtn.addEventListener('click', function () { file.click(); });
      // 清除封面图时同步清除 Alt 文本与文件选择：否则 image_alt 会随表单提交继续写盘，
      // 造成「图已清除但 Alt 还在」的脏数据（服务端 save_content 另有二次兜底）。
      function clearImage() {
        input.value = '';
        if (altInput) { altInput.value = ''; }
        if (file) { file.value = ''; }
        render();
        try {
          input.dispatchEvent(new Event('input', { bubbles: true }));
          if (altInput) { altInput.dispatchEvent(new Event('input', { bubbles: true })); }
        } catch (e) {}
      }
      clearBtn && clearBtn.addEventListener('click', clearImage);
      // 手动把图片 URL 删空时也按同一语义处理（有值 -> 空才触发，避免初始空值时误清历史值）
      var hadUrl = (input.value || '').trim() !== '';
      input.addEventListener('input', function () {
        var now = (input.value || '').trim() !== '';
        if (hadUrl && !now && altInput && altInput.value) { altInput.value = ''; }
        hadUrl = now;
        render();
      });

      file.addEventListener('change', function () {
        if (!file.files || !file.files[0]) return;
        var fd = new FormData();
        fd.append('upfile', file.files[0]);
        // 图片 SEO：把当前页面标题一并提交，服务端据此自动填充 Alt 文本
        if (altInput) {
          var titleEl = document.querySelector('input[name="title"]');
          if (titleEl && titleEl.value.trim()) { fd.append('page_title', titleEl.value.trim()); }
        }
        var old = upBtn ? upBtn.textContent : '';
        if (upBtn) { upBtn.disabled = true; upBtn.textContent = '上传中…'; }
        fetch('index.php?ue=1&action=uploadimage', { method: 'POST', body: fd })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (d && d.state === 'SUCCESS' && d.url) {
              input.value = d.url;
              // Alt 自动填充：仅在输入框为空时写入，用户可随时手动覆盖
              if (altInput && !altInput.value.trim() && d.alt) { altInput.value = d.alt; }
              render();
            } else {
              window.alert('上传失败：' + ((d && d.state) || '未知错误'));
            }
          })
          .catch(function () { window.alert('上传失败：网络错误'); })
          .finally(function () {
            if (upBtn) { upBtn.disabled = false; upBtn.textContent = old; }
            file.value = '';
          });
      });
      render();
    });
  }

  // 可复制地址输入框：点击全选，方便粘贴到封面图/正文
  document.addEventListener('click', function (ev) {
    if (ev.target && ev.target.classList && ev.target.classList.contains('img-copy-url')) {
      ev.target.select();
    }
  });

  // 提交进度条：任何 POST 表单提交时，顶部显示进度条 + 遮罩提示，页面跳转后自然消失。
  // 同步表单拿不到真实服务端进度，用确定性分段动画提供"正在处理"反馈；文案可按动作定制。
  var PROGRESS_LABELS = {
    ai_generate: 'AI 正在生成内容，请稍候…',
    ai_geo_suggest: 'AI 正在分析 GEO 优化建议，请稍候…',
    geo_health_check: '正在进行 GEO 体检，请稍候…',
    migrate_build: '正在生成完整新站包，请稍候…',
    backup: '正在打包备份，请稍候…',
    restore: '正在恢复数据，请稍候…',
    scan: '正在扫描旧站，请稍候…',
    save_content: '正在保存内容…',
    save_settings: '正在保存设置…',
    upload: '正在上传…'
  };
  // 遮罩状态以 DOM 是否存在为准：被「发布前检查」等逻辑拦截时可移除，之后仍可再次显示
  function showProgress(form) {
    if (document.getElementById('mini-progress-mask')) return;
    var doVal = '';
    var doInput = form.querySelector('[name="do"]');
    if (doInput) doVal = doInput.value;
    else {
      var btn = form.querySelector('button[name="do"]:focus') || form.querySelector('button[type="submit"]');
      if (btn) doVal = btn.value || btn.getAttribute('value') || '';
    }
    var label = PROGRESS_LABELS[doVal] || '正在处理，请稍候…';

    var bar = document.createElement('div');
    bar.id = 'mini-progress-bar';
    bar.innerHTML = '<div class="mini-progress-fill"></div>';
    var mask = document.createElement('div');
    mask.id = 'mini-progress-mask';
    mask.innerHTML = '<div class="mini-progress-box"><div class="mini-progress-spin"></div><div class="mini-progress-text">' + label + '</div><div class="mini-progress-sub">请勿关闭页面或重复提交</div></div>';
    document.body.appendChild(bar);
    document.body.appendChild(mask);
    // 确定性分段推进：0→35→70→90，提交完成后由页面跳转终止；卡住时给用户明确提示
    var fill = bar.querySelector('.mini-progress-fill');
    var pct = 0;
    var timer = setInterval(function () {
      pct = pct < 35 ? 35 : (pct < 70 ? 70 : (pct < 90 ? 90 : 90));
      if (fill) fill.style.width = pct + '%';
    }, 450);
    setTimeout(function () { if (fill) fill.style.width = '35%'; }, 60);
    // 兜底：30 秒还没跳转，提示可能耗时较久（不自动关，避免误 judging 成功）
    setTimeout(function () {
      var sub = mask.querySelector('.mini-progress-sub');
      if (sub) sub.textContent = '处理时间较长，请耐心等待，不要重复提交';
    }, 30000);
  }
  // 必须在冒泡阶段：先让表单自身的校验 /「发布前检查」跑完，再决定是否显示进度。
  // 捕获阶段会在提交被 preventDefault 之前就弹出遮罩，遮罩层级(99999)高于检查弹窗，
  // 会盖住「继续保存」按钮，形成无法退出的死锁。
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form || form.tagName !== 'FORM') return;
    if ((form.method || 'get').toLowerCase() !== 'post') return;
    if (ev.defaultPrevented) return; // 已被拦截（发布前检查、confirm 取消等），不显示进度
    showProgress(form);
  });
  // 供页面内联逻辑在取消提交时清理遮罩（兼容浏览器仍缓存旧版脚本的情况）
  window.miniHideProgress = function () {
    var m = document.getElementById('mini-progress-mask');
    var b = document.getElementById('mini-progress-bar');
    if (m && m.remove) m.remove();
    if (b && b.remove) b.remove();
  };

  // 密码/密钥输入框：右侧眼睛图标，点击切换明文/密文（自动扫描全页，无需逐个改 HTML）
  function initPasswordToggle() {
    var inputs = document.querySelectorAll('input[type="password"]:not([data-no-toggle])');
    inputs.forEach(function (input) {
      if (input.parentNode && input.parentNode.classList && input.parentNode.classList.contains('pwd-wrap')) return;
      var wrap = document.createElement('span');
      wrap.className = 'pwd-wrap';
      // w-full 输入框让容器占满；固定宽度(如 w-48)则容器贴合输入框，图标才紧贴右侧
      var isFull = (input.className || '').indexOf('w-full') !== -1;
      wrap.style.cssText = 'position:relative;display:' + (isFull ? 'block;width:100%' : 'inline-block') + ';';
      input.parentNode.insertBefore(wrap, input);
      wrap.appendChild(input);
      // 给输入框右侧留出图标空间（不覆盖原文）
      var prevPad = input.style.paddingRight || '';
      input.style.paddingRight = '2.6rem';
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'pwd-eye';
      btn.setAttribute('aria-label', '显示密码');
      btn.title = '显示/隐藏';
      btn.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>';
      btn.style.cssText = 'position:absolute;right:8px;top:50%;transform:translateY(-50%);border:0;background:transparent;color:#94a3b8;cursor:pointer;padding:4px;line-height:0;display:flex;align-items:center;';
      btn.addEventListener('mouseenter', function () { btn.style.color = '#2563eb'; });
      btn.addEventListener('mouseleave', function () { btn.style.color = '#94a3b8'; });
      btn.addEventListener('click', function () {
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.setAttribute('aria-label', show ? '隐藏密码' : '显示密码');
        btn.title = show ? '隐藏' : '显示';
        btn.style.color = show ? '#2563eb' : '#94a3b8';
        // 明文态用删除线眼睛图标
        btn.innerHTML = show
          ? '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19M1 1l22 22"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/></svg>'
          : '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>';
        input.focus();
      });
      wrap.appendChild(btn);
    });
  }

  // ===== 内链自动关联：扫描 / 一键插入 / 撤销 =====
  // 仅编辑页存在 #il-panel 时生效；所有交互走 index.php?internal_link=1 端点，服务端只读文件不写盘。
  function initInternalLink() {
    var panel = document.getElementById('il-panel');
    if (!panel) return;
    var file = panel.getAttribute('data-file') || '';
    var listBox = document.getElementById('il-list');
    var inBox = document.getElementById('il-inbound');
    var relBox = document.getElementById('il-rel-list');
    var msgBox = document.getElementById('il-msg');
    var undoStack = [];
    var confirmedTargets = {}; // B10：当前文件已确认关联的目标文件集合
    var BTN = 'inline-flex items-center justify-center gap-1.5 rounded-lg font-medium transition-colors cursor-pointer border-0 px-2.5 py-1 text-xs';
    var BTN_PRIMARY = BTN + ' bg-blue-600 text-white hover:bg-blue-700';
    var BTN_GHOST = BTN + ' bg-slate-100 text-slate-700 hover:bg-slate-200';

    function esc(s) { var d = document.createElement('div'); d.textContent = (s == null ? '' : String(s)); return d.innerHTML; }

    function bodyHtml() {
      try {
        var ue = window.__miniUE;
        if (ue && typeof ue.getContent === 'function') { return ue.getContent(); }
      } catch (e) {}
      var t = document.getElementById('ue-body');
      return t ? t.value : '';
    }
    function setBody(html) {
      try {
        var ue = window.__miniUE;
        if (ue && typeof ue.setContent === 'function') { ue.setContent(html); return true; }
      } catch (e) {}
      var t = document.getElementById('ue-body');
      if (t) { t.value = html; return true; }
      return false;
    }
    function post(params, cb) {
      var fd = new FormData();
      fd.append('file', file);
      fd.append('body', bodyHtml());
      for (var k in params) {
        if (Object.prototype.hasOwnProperty.call(params, k)) { fd.append(k, params[k]); }
      }
      fetch('index.php?internal_link=1', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d || !d.ok) { throw new Error((d && d.message) || '请求失败'); }
          cb(d);
        })
        .catch(function (err) {
          if (msgBox) { msgBox.innerHTML = '<span class="text-red-500">内链操作失败：' + esc(err && err.message ? err.message : err) + '</span>'; }
        });
    }
    function renderSuggestions(list) {
      if (!listBox) return;
      var s = list || [], h = '';
      if (!s.length) {
        h = '<p class="text-xs text-slate-400 m-0">暂无可匹配的相关页面（正文未出现其它页面的标题关键词，或站内暂无其它内容）。</p>';
      } else {
        for (var i = 0; i < s.length; i++) {
          var it = s[i];
          var done = !!confirmedTargets[it.file];
          h += '<div class="flex items-start justify-between gap-3 rounded-lg border border-slate-200 px-3 py-2">'
            + '<div class="min-w-0">'
            + '<div class="text-sm text-slate-800 truncate">' + esc(it.title) + '</div>'
            + '<div class="text-xs text-slate-500">关键词「' + esc(it.keyword) + '」· 正文出现 ' + esc(it.count) + ' 次 · 路径 /' + esc(it.path)
            + (it.linked ? ' · <span class="text-emerald-600">已建立链接</span>' : '')
            + (done ? ' · <span class="text-violet-600">已确认关联</span>' : '') + '</div></div>'
            + '<div class="flex items-center gap-2 shrink-0">'
            + (done
                ? '<button type="button" data-il-unconfirm data-target="' + esc(it.file) + '" class="' + BTN_GHOST + '">撤销确认</button>'
                : '<button type="button" data-il-confirm data-target="' + esc(it.file) + '" data-kw="' + esc(it.keyword) + '" class="' + BTN_GHOST + '">确认关联</button>')
            + '<button type="button" data-il-insert data-target="' + esc(it.file) + '" data-kw="' + esc(it.keyword) + '" class="' + BTN_PRIMARY + '">插入链接</button>'
            + '</div></div>';
        }
      }
      listBox.innerHTML = h;
    }
    function syncConfirmed(rel) {
      confirmedTargets = {};
      var r = rel || [];
      for (var i = 0; i < r.length; i++) {
        if (r[i].target) { confirmedTargets[r[i].target] = true; }
      }
    }
    function renderRelations(list) {
      if (!relBox) return;
      syncConfirmed(list);
      var r = list || [], h = '';
      if (!r.length) {
        h = '<p class="text-xs text-slate-400 m-0">尚未确认任何关联。点击上方「确认关联」可持久化记录页面间关系。</p>';
      } else {
        h = '<ul class="space-y-1">';
        for (var i = 0; i < r.length; i++) {
          var it = r[i];
          var isOut = it.source === file;
          var peer = isOut ? it.target : it.source;
          h += '<li class="flex items-center justify-between gap-2 text-xs text-slate-600">'
            + '<span>' + (isOut ? '→' : '←') + ' <a href="index.php?a=edit&file=' + encodeURIComponent(peer) + '" class="text-blue-600 hover:underline">' + esc(peer) + '</a>'
            + (it.cross_type ? ' <span class="text-violet-500">[跨类型]</span>' : '')
            + '<span class="text-slate-400"> · ' + esc(it.keyword || '') + '</span></span>'
            + '<button type="button" data-il-unconfirm data-target="' + esc(peer) + '" class="' + BTN_GHOST + '">撤销</button>'
            + '</li>';
        }
        h += '</ul>';
      }
      relBox.innerHTML = h;
    }
    function renderInbound(list) {
      if (!inBox) return;
      var r = list || [], h = '';
      if (!r.length) {
        h = '<p class="text-xs text-slate-400 m-0">暂无其它页面链接到本页。</p>';
      } else {
        h = '<ul class="space-y-1">';
        for (var i = 0; i < r.length; i++) {
          h += '<li class="text-xs text-slate-600">· <a href="index.php?a=edit&file=' + encodeURIComponent(r[i].file) + '" class="text-blue-600 hover:underline">' + esc(r[i].title) + '</a>'
            + '<span class="text-slate-400"> · ' + esc(r[i].count) + ' 处</span></li>';
        }
        h += '</ul>';
      }
      inBox.innerHTML = h;
    }
    function rescan() {
      post({ mode: 'scan' }, function (d) {
        syncConfirmed(d.relations || []);
        renderSuggestions(d.suggestions || []);
        renderInbound(d.inbound || []);
        renderRelations(d.relations || []);
      });
    }

    panel.addEventListener('click', function (ev) {
      var btn = ev.target;
      if (!btn || !btn.getAttribute) return;

      if (btn.hasAttribute('data-il-scan')) {
        rescan();
        if (msgBox) { msgBox.innerHTML = '<span class="text-emerald-600">已按当前正文重新扫描</span>'; }
        return;
      }

      if (btn.hasAttribute('data-il-confirm')) {
        var ct = btn.getAttribute('data-target') || '';
        var ckw = btn.getAttribute('data-kw') || '';
        post({ mode: 'confirm', target: ct, keyword: ckw }, function (d) {
          if (msgBox) { msgBox.innerHTML = '<span class="text-emerald-600">已确认关联并持久化</span>'; }
          rescan();
        });
        return;
      }

      if (btn.hasAttribute('data-il-unconfirm')) {
        var ut = btn.getAttribute('data-target') || '';
        post({ mode: 'unconfirm', target: ut }, function (d) {
          if (msgBox) { msgBox.innerHTML = '<span class="text-emerald-600">已撤销关联确认</span>'; }
          rescan();
        });
        return;
      }

      if (btn.hasAttribute('data-il-insert')) {
        var target = btn.getAttribute('data-target') || '';
        var kw = btn.getAttribute('data-kw') || '';
        var prev = bodyHtml();
        post({ mode: 'insert', target: target, keyword: kw }, function (d) {
          if (!d.count) {
            if (msgBox) { msgBox.innerHTML = '<span class="text-amber-600">正文中未找到该关键词（可能已插入过，或关键词已被链接包裹）</span>'; }
            return;
          }
          undoStack.push(prev);
          setBody(d.body);
          if (msgBox) {
            msgBox.innerHTML = '<span class="text-emerald-600">已插入 ' + esc(d.count) + ' 处链接</span>'
              + ' <button type="button" data-il-undo class="' + BTN_GHOST + ' ml-2">撤销</button>';
          }
          rescan();
        });
        return;
      }

      if (btn.hasAttribute('data-il-undo')) {
        if (!undoStack.length) {
          if (msgBox) { msgBox.innerHTML = '<span class="text-slate-400">没有可撤销的操作</span>'; }
          return;
        }
        setBody(undoStack.pop());
        if (msgBox) { msgBox.innerHTML = '<span class="text-emerald-600">已撤销上一次插入（正文已恢复）</span>'; }
        rescan();
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { initImageFields(); initPasswordToggle(); initInternalLink(); });
  } else {
    initImageFields();
    initPasswordToggle();
    initInternalLink();
  }
  // 正文编辑已改用 UEditorPlus 全功能富文本编辑器，原 Markdown 工具栏逻辑已移除
})();
