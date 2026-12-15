<?php

if (!defined('MINI_ADMIN_VIEW_ENTRY')) {
    http_response_code(403);
    exit;
}
use Mini\AIClient;
use Mini\CollectService;
headerHtml('collect');
$cs = new CollectService($config);
$cj = $cs->job();
$aiOn = AIClient::fromConfig($config)->available();
?>
        <style>
        /* 采集进度条 */
        .mini-track{position:relative;overflow:hidden;}
        .mini-track.mini-indet .mini-bar{width:34%!important;background:linear-gradient(90deg,#2563eb 0%,#7dd3fc 50%,#2563eb 100%);background-size:200% 100%;animation:mini-indet 1.05s linear infinite;}
        @keyframes mini-indet{0%{background-position:200% 0}100%{background-position:-200% 0}}
        </style>
        <!-- 定位提示（固定顶部） -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">
          <h2 class="text-lg font-bold text-slate-800 mb-3">🔍 内容智能采集</h2>
          <p class="text-sm text-slate-600 leading-relaxed mb-3">从现有网站获取公开内容，AI自动梳理结构、提取正文、补全SEO与GEO信息，生成新的内容版本。</p>
          <div class="rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm text-emerald-800 leading-relaxed mb-2">
            ✅ 仅读取不修改原站 · 内容保存在本站 · 随时可删除
          </div>
          <div class="rounded-lg bg-blue-50 border border-blue-200 px-4 py-2.5 text-sm text-blue-800">
            ℹ️ 原站正常运行不受任何影响 — 本功能只读取公开页面内容，不登录、不写入、不迁移数据库。
          </div>
        </div>

        <!-- 步骤指示器 -->
        <div class="flex items-center gap-2 mb-5 text-sm" id="collectSteps">
          <span class="px-3 py-1.5 rounded-full bg-blue-600 text-white font-medium">① 输入源站网址</span>
          <span class="text-slate-300">→</span>
          <span class="px-3 py-1.5 rounded-full bg-slate-100 text-slate-400" id="step2Chip">② 采集进度</span>
          <span class="text-slate-300">→</span>
          <span class="px-3 py-1.5 rounded-full bg-slate-100 text-slate-400" id="step3Chip">③ 自动上线</span>
        </div>

        <!-- 上次任务提示：done 状态不再隐藏输入表单，历史结果仍可按需查看 -->
        <?php 
if ((isset($cj['status']) ? $cj['status'] : '') === 'done') {
    ?>
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 mb-5 flex items-center justify-between gap-3 flex-wrap">
          <div class="text-sm text-amber-800 leading-relaxed">
            📌 上次采集已完成：<strong><?php 
    echo e(isset($cj['source_url']) ? $cj['source_url'] : '');
    ?></strong> · 共 <?php 
    echo count(isset($cj['items']) ? $cj['items'] : []);
    ?> 条记录、<?php 
    echo (int) (isset($cj['summary']['published']) ? $cj['summary']['published'] : 0);
    ?> 篇已入库。<br>
            <span class="text-amber-700">可直接在下方修改或输入新的源站网址开始下一次采集，无需清空历史；采集次数不限。</span>
          </div>
          <div class="flex gap-2 whitespace-nowrap">
            <button type="button" id="collectNewBtn" class="<?php 
    echo bc('sm-ghost');
    ?>">🆕 采集新网站</button>
            <button type="button" id="collectViewLastBtn" class="<?php 
    echo bc('sm-ghost');
    ?>">📋 查看上次结果</button>
          </div>
        </div>
        <?php 
}
?>

        <!-- 步骤1：输入 -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm" id="collectStep1">
          <label class="block text-sm font-semibold text-slate-700 mb-2">源站网址</label>
          <div class="flex gap-2 max-w-2xl">
            <input id="collectUrl" type="url" placeholder="https://www.example.com" class="form-input flex-1" value="<?php 
echo e(isset($cj['source_url']) ? $cj['source_url'] : '');
?>">
            <button id="collectStartBtn" type="button" class="<?php 
echo bc('');
?> whitespace-nowrap">🚀 开始智能采集</button>
          </div>
          <p class="text-xs text-slate-400 mt-2">仅抓取同域名公开页面，自动排除 /admin/ /login/ /wp-admin/ 等后台路径，严格遵守 robots.txt。</p>

          <details class="mt-4 max-w-2xl">
            <summary class="cursor-pointer text-sm text-slate-600 font-medium select-none">⚙️ 选项（默认收起，可展开调整）</summary>
            <div class="mt-3 pl-3 border-l-2 border-slate-100 space-y-2 text-sm">
              <label class="flex items-center gap-2"><input type="checkbox" id="optGenSummary" checked class="rounded"> 自动生成摘要与SEO描述</label>
              <label class="flex items-center gap-2"><input type="checkbox" id="optAddGeo" checked class="rounded"> 补充页面GEO基础信息</label>
              <label class="flex items-center gap-2"><input type="checkbox" id="optDedupe" checked class="rounded"> 自动去重，已存在内容跳过（含正文指纹比对）</label>
              <label class="flex items-center gap-2"><input type="checkbox" id="optKeepExisting" checked class="rounded"> 仅新增不覆盖现有内容（推荐）</label>
              <label class="flex items-center gap-2"><input type="checkbox" id="optIncremental" class="rounded"> 增量采集（正文未变化的页面自动跳过，仅处理新增/变化页）</label>
              <div class="pt-1">
                <label class="block text-xs text-slate-500 mb-1">批量 URL（可选，每行一个；填写后按此列表采集，需与源站同域）</label>
                <textarea id="optUrlList" rows="3" placeholder="https://www.example.com/products/a.html&#10;https://www.example.com/products/b.html" class="form-input w-full text-xs"></textarea>
              </div>
              <div class="flex items-center gap-2">
                <label class="text-xs text-slate-500">目录前缀（可选）：</label>
                <input id="optPathPrefix" type="text" placeholder="如 /products 只采该目录" class="form-input flex-1 text-xs py-1.5">
              </div>
              <div class="flex items-center gap-2 pt-1">
                <span>采集速度：</span>
                <select id="optSpeed" class="form-input w-28 py-1.5">
                  <option value="normal">正常</option><option value="slow">慢速</option><option value="slower">极慢</option>
                </select>
              </div>
              <div class="flex items-center gap-2">
                <span>最多采集页数：</span>
                <input id="optMaxPages" type="number" value="20" min="1" max="60" class="form-input w-24 py-1.5">
              </div>
              <p class="text-xs text-slate-400 pt-1">AI 摘要：<?php 
echo $aiOn ? '已启用（将优先使用 AI 提炼，失败自动回退规则）' : '未配置（将使用本地规则提炼，不影响采集）';
?>
                <?php 
if (!$aiOn) {
    ?><a href="index.php?a=settings&amp;tab=ai" class="ml-2 inline-block"><button type="button" class="bg-amber-600 hover:bg-amber-700 text-white text-[11px] font-semibold rounded px-2 py-0.5">去配置 AI →</button></a><?php 
}
?>
              </p>
            </div>
          </details>
          <div id="collectStartMsg" class="mt-3 text-sm text-red-600"></div>
        </div>

        <!-- 步骤2：进度 -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm hidden" id="collectStep2">
          <h3 class="text-base font-semibold text-slate-800 mb-3">📊 采集进度</h3>
          <div class="text-sm font-medium text-slate-700 mb-2" id="progressText">正在连接源站、读取公开内容结构…</div>
          <div class="w-full bg-slate-100 rounded-full h-2.5 mb-2 mini-track mini-indet" id="progressTrack"><div id="progressBar" class="mini-bar bg-blue-600 h-2.5 rounded-full" style="width:34%"></div></div>
          <div class="flex items-center justify-between text-xs text-slate-400 mb-4"><span id="progressPct">准备阶段</span><span id="progressElapsed">已用时 0s</span></div>
          <div class="border-t border-slate-100 pt-3 space-y-1.5 text-sm max-h-96 overflow-auto" id="progressList"><div class="text-slate-400">正在建立任务，请稍候…</div></div>
          <div class="mt-4 text-xs text-slate-400">💡 提示：失败页面不影响整体，可在下一步手动补充。</div>
        </div>

        <!-- 步骤3：结果确认 -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm hidden" id="collectStep3">
          <h3 class="text-base font-bold text-emerald-700 mb-3">✅ 采集完成！</h3>
          <div id="collectSummary" class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-5"></div>
          <div id="collectSiteName" class="hidden mb-4 rounded-lg border border-blue-200 bg-blue-50 px-4 py-2.5 text-sm text-blue-800"></div>
          <div id="collectGeoInfo" class="hidden mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-900"></div>
          <div class="flex items-center justify-between mb-3 flex-wrap gap-2">
            <h4 class="text-sm font-semibold text-slate-700">📋 内容清单（可逐条预览 / 编辑 / 删除）</h4>
            <div class="flex gap-2">
              <button id="collectManualBtn" type="button" class="<?php 
echo bc('sm-ghost');
?>">＋ 失败页手动补入</button>
              <button id="collectBackBtn" type="button" class="<?php 
echo bc('sm-ghost');
?>">↩️ 返回输入网址</button>
              <button id="collectResetBtn" type="button" class="<?php 
echo bc('sm-ghost');
?>">🗑 清空任务重新开始</button>
            </div>
          </div>
          <div id="collectItems" class="space-y-2 mb-5"></div>
          <div class="border-t border-slate-100 pt-4">
            <div class="text-xs text-slate-400">采集完成即自动写入本站，无需确认。同 slug 的旧内容会先备份到 temp/collect_overwrites/ 再替换，原站始终未被触碰。</div>
            <div id="collectConfirmMsg" class="mt-3 text-sm"></div>
          </div>
        </div>

        <!-- 手动补入弹窗 -->
        <div id="manualModal" class="hidden fixed inset-0 bg-black/40 z-50 items-center justify-center p-4">
          <div class="bg-white rounded-xl p-6 w-full max-w-lg shadow-xl">
            <h3 class="text-base font-bold text-slate-800 mb-4">失败页手动补入</h3>
            <div class="space-y-3 text-sm">
              <div><label class="block text-slate-600 mb-1">来源网址（选填）</label><input id="mfUrl" class="form-input" placeholder="https://..."></div>
              <div><label class="block text-slate-600 mb-1">内容类型</label>
                <select id="mfType" class="form-input"><option value="page">页面</option><option value="article">新闻文章</option><option value="product">产品</option><option value="service">服务</option><option value="case">案例</option><option value="faq">FAQ</option></select>
              </div>
              <div><label class="block text-slate-600 mb-1">标题</label><input id="mfTitle" class="form-input"></div>
              <div><label class="block text-slate-600 mb-1">正文</label><textarea id="mfBody" rows="7" class="form-textarea"></textarea></div>
            </div>
            <div id="mfMsg" class="text-sm text-red-600 mt-2"></div>
            <div class="flex justify-end gap-2 mt-5">
              <button type="button" id="mfCancel" class="<?php 
echo bc('sm-ghost');
?>">取消</button>
              <button type="button" id="mfSave" class="<?php 
echo bc('sm');
?>">保存到清单</button>
            </div>
          </div>
        </div>

        <script>
        (function(){
          var $ = function(id){return document.getElementById(id);};
          var esc = function(s){var d=document.createElement('div');d.textContent=(s==null?'':String(s));return d.innerHTML;};
          var timer = null, editing = {}, prepTimer = null, prepStart = 0, stepping = false, appliedSiteName = '';

          // 准备阶段进度条与计时
          function prepStartClock(){
            prepStart = Date.now();
            $('progressElapsed').textContent = '已用时 0s';
            $('progressPct').textContent = '准备阶段（连接源站 / 读取内容结构）';
            $('progressTrack').classList.add('mini-indet');
            $('progressBar').style.width = '34%';
            if(prepTimer) clearInterval(prepTimer);
            prepTimer = setInterval(function(){
              var s = Math.floor((Date.now()-prepStart)/1000);
              $('progressElapsed').textContent = '已用时 ' + s + 's';
              if(s>=20) $('progressText').textContent = '源站响应较慢，仍在读取公开页面结构，请稍候…';
            }, 1000);
          }
          function prepStopClock(){ if(prepTimer){ clearInterval(prepTimer); prepTimer=null; } }
          function prepEndIndet(){
            $('progressTrack').classList.remove('mini-indet');
            $('progressBar').style.width = '0%';
          }

          function post(obj, cb){
            var fd = new FormData();
            Object.keys(obj).forEach(function(k){ fd.append(k, obj[k]===undefined?'':obj[k]); });
            fetch('index.php', {method:'POST', body:fd, credentials:'same-origin'})
              .then(function(r){return r.json();}).then(cb)
              .catch(function(){ cb({ok:false, error:'请求失败，请重试'}); });
          }
          function chip(id, on){
            var el=$(id);
            el.className = on ? 'px-3 py-1.5 rounded-full bg-blue-600 text-white font-medium'
                              : 'px-3 py-1.5 rounded-full bg-slate-100 text-slate-400';
          }
          function showStep(n){
            $('collectStep1').classList.toggle('hidden', n!==1);
            $('collectStep2').classList.toggle('hidden', n!==2);
            $('collectStep3').classList.toggle('hidden', n!==3);
            chip('step2Chip', n>=2); chip('step3Chip', n>=3);
          }
          function statusLine(it){
            var map = {new:'✅', published:'📥', exists:'⚠️', failed:'❌', skipped:'⏭️'};
            var icon = map[it.status] || '•';
            if(it.status==='new' && it.changed) icon='🔄'; // 变化页：区别于全新页
            var name = esc(it.title || it.url || '未命名');
            return '<div>'+icon+' '+name+' → '+esc(it.message||'')+'</div>';
          }
          function renderList(items){
            var box=$('progressList');
            box.innerHTML = items.length ? items.map(statusLine).join('') : '<div class="text-slate-400">暂无记录</div>';
            box.scrollTop = box.scrollHeight;
          }
          function poll(){
            post({do:'collect_status'}, function(r){
              if(!r.ok) return;
              var p=r.progress||{};
              var pct = p.total? Math.round(p.done/p.total*100):0;
              $('progressText').textContent = '📊 正在抓取并整理内容…';
              $('progressBar').style.width = pct+'%';
              $('progressPct').textContent = (p.done||0)+' / '+(p.total||0)+' 页 · '+pct+'%';
              renderList(r.items||[]);
              if(r.status==='done'){
                clearInterval(timer); timer=null;
                setTimeout(renderResult, 400);
              }
            });
          }
          function doStep(){
            // 防并发：上一次 step 还没回来就不再发下一个，避免并发请求用旧快照覆盖任务状态
            // （会导致文件已写入但状态退回 new、进度消息变成「自动上线未成功」）
            if(stepping) return;
            stepping = true;
            post({do:'collect_step', batch:3}, function(r){
              stepping = false;
              // 任务已完成（含服务端已收尾）时无条件进结果页，避免卡在进度视图
              if(r.ok && (r.done || r.already_done)){
                if(r.publish && r.publish.site_name_applied){ appliedSiteName=r.publish.site_name_applied; }
                clearInterval(timer); timer=null;
                setTimeout(renderResult, 400);
                return;
              }
              if(!r.ok){ clearInterval(timer); timer=null; setTimeout(renderResult, 400); return; }
            });
          }
          $('collectStartBtn').addEventListener('click', function(){
            var url=$('collectUrl').value.trim();
            if(!url){ $('collectStartMsg').textContent='请输入源站网址'; return; }
            $('collectStartMsg').textContent='';
            var btn=this; btn.disabled=true; btn.textContent='🔄 准备中…';
            // 立即切到进度视图，先显示流动进度条 + 秒表，避免"点击后一直准备中"的错觉
            showStep(2);
            prepStartClock();
            post({
              do:'collect_start', url:url,
              gen_summary: $('optGenSummary').checked?1:0,
              add_geo: $('optAddGeo').checked?1:0,
              dedupe: $('optDedupe').checked?1:0,
              keep_existing: $('optKeepExisting').checked?1:0,
              incremental: $('optIncremental').checked?1:0,
              url_list: $('optUrlList').value.trim(),
              path_prefix: $('optPathPrefix').value.trim(),
              speed: $('optSpeed').value,
              max_pages: $('optMaxPages').value
            }, function(r){
              btn.disabled=false; btn.textContent='🚀 开始智能采集';
              prepStopClock();
              if(!r.ok){
                showStep(1);
                $('collectStartMsg').textContent=r.error||'启动失败';
                return;
              }
              prepEndIndet();
              $('progressPct').textContent = '共 '+(r.total||0)+' 页 · 0%';
              renderList([]);
              timer=setInterval(doStep, 900);
              doStep();
            });
          });

          function renderResult(){
            post({do:'collect_status'}, function(r){
              if(!r.ok) return;
              showStep(3);
              var s=r.summary||{};
              $('collectSummary').innerHTML =
                '<div class="bg-emerald-50 rounded-lg p-3 text-center"><div class="text-2xl font-bold text-emerald-700">'+(s.new||0)+'</div><div class="text-xs text-emerald-700">新生成页面</div></div>'+
                '<div class="bg-slate-50 rounded-lg p-3 text-center"><div class="text-2xl font-bold text-slate-700">'+(s.exists||0)+'</div><div class="text-xs text-slate-500">已存在并跳过</div></div>'+
                '<div class="bg-amber-50 rounded-lg p-3 text-center"><div class="text-2xl font-bold text-amber-700">'+(s.failed||0)+'</div><div class="text-xs text-amber-700">抓取失败</div></div>'+
                '<div class="bg-blue-50 rounded-lg p-3 text-center"><div class="text-2xl font-bold text-blue-700">'+(s.skipped||0)+'</div><div class="text-xs text-blue-700">非公开页跳过</div></div>';
              var sn=$('collectSiteName');
              if(sn){
                if(appliedSiteName){
                  sn.classList.remove('hidden');
                  sn.innerHTML='🔤 已自动填入站点名称：<strong>'+esc(appliedSiteName)+'</strong>。可到「设置」中修改。';
                }else if(r.site_name){
                  sn.classList.remove('hidden');
                  sn.innerHTML='🔤 识别到网站名称：<strong>'+esc(r.site_name)+'</strong> · 若本站已自定义站点名称，则保留你的设置不覆盖。';
                }else{ sn.classList.add('hidden'); }
              }
              // AI 识别的 GEO 基础信息（联系方式/地区/公司）
              var gi=$('collectGeoInfo');
              if(gi){
                var applied=r.geo_applied||[], info=r.geo_info||{};
                var detected=[];
                var labelMap={company_name:'公司全称',credit_code:'信用代码',industry:'行业',description:'简介',
                  phone:'电话',email:'邮箱',wechat:'微信',qq:'QQ',whatsapp:'WhatsApp',
                  province:'省份',city:'城市',address:'地址',postal_code:'邮编',service_area:'服务地区'};
                for(var k in labelMap){ if(info[k]){ detected.push(labelMap[k]+'：'+esc(info[k])); } }
                if(applied.length||detected.length){
                  gi.classList.remove('hidden');
                  var html='<div class="font-semibold mb-1">🗺️ AI 已分析采集内容中的企业信息</div>';
                  if(applied.length){
                    html+='<div class="mb-1">✅ 已自动填入 '+applied.length+' 项（仅填空白字段，已填的不覆盖）：<strong>'+esc(applied.join('、'))+'</strong></div>';
                  }else if(detected.length){
                    html+='<div class="mb-1">ℹ️ 识别到信息，但对应字段已有内容，未做覆盖。</div>';
                  }
                  if(detected.length){
                    html+='<div class="text-xs opacity-80 leading-relaxed">识别到：'+detected.join(' · ')+'</div>';
                  }
                  html+='<div class="text-xs mt-1.5">⚠️ 经纬度为城市中心点建议值，请到「设置 → GEO 基础信息」核对后保存。</div>';
                  gi.innerHTML=html;
                }else{ gi.classList.add('hidden'); }
              }
              var items=(r.items||[]).filter(function(it){return it.status==='new';});
              var box=$('collectItems');
              if(!items.length){
                var pubCount=(r.items||[]).filter(function(it){return it.status==='published';}).length;
                box.innerHTML='<div class="text-emerald-600 text-sm">'+(pubCount?'✅ 本批 '+pubCount+' 篇已自动上线，前台已更新，可点「重新开始」采集下一个网站。':'没有可入库的新内容。')+'</div>';
                return;
              }
              box.innerHTML = items.map(function(it,i){
                var idx=(r.items||[]).indexOf(it);
                var geoTxt = esc((it.geo&&it.geo.geo_keywords)||'');
                return '<div class="border border-slate-200 rounded-lg p-3" data-idx="'+idx+'">'+
                  '<div class="flex items-center justify-between gap-2 flex-wrap">'+
                    '<div class="font-medium text-slate-800">☑ '+esc(it.title)+' <span class="text-xs text-slate-400">('+esc(it.type||'page')+')</span></div>'+
                    '<div class="flex gap-1">'+
                      '<button type="button" class="mini-item-edit '+ '<?php 
echo bc('sm-ghost');
?>'+'" data-idx="'+idx+'">编辑</button>'+
                      '<button type="button" class="mini-item-del '+ '<?php 
echo bc('sm-danger');
?>'+'" data-idx="'+idx+'">删除</button>'+
                    '</div>'+
                  '</div>'+
                  '<div class="text-xs text-slate-500 mt-1">摘要：'+esc(it.summary||'')+'</div>'+
                  (it.via==='plan' ? '<div class="text-xs text-emerald-600 mt-1">价格套餐：'+esc(it.price||'')+(it.price_term?' / '+esc(it.price_term):'')+'</div>' : '')+
                  '<div class="text-xs text-slate-400 mt-1">来源：'+esc(it.url||'')+' · SEO提炼：'+esc(it.via==='ai'?'AI':(it.via==='plan'?'价格卡片':'规则'))+' · 类型判定：'+esc(it.type_via==='ai'?'AI':(it.type_via==='manual'?'手动':(it.type_via==='plan'?'价格卡片':'规则')))+' · GEO关键词：'+(geoTxt||'—')+'</div>'+
                  '<div class="mini-item-form hidden mt-3 space-y-2 text-sm">'+
                    '<input class="form-input f-title" value="'+esc(it.title)+'" placeholder="标题">'+
                    '<input class="form-input f-summary" value="'+esc(it.summary||'')+'" placeholder="摘要/SEO描述">'+
                    '<input class="form-input f-price" value="'+esc(it.price||'')+'" placeholder="价格（如 ￥200）">'+
                    '<input class="form-input f-price-term" value="'+esc(it.price_term||'')+'" placeholder="价格周期（如 1年）">'+
                    '<input class="form-input f-geo" value="'+geoTxt+'" placeholder="GEO关键词（逗号分隔）">'+
                    '<textarea class="form-textarea f-body" rows="4" placeholder="正文">'+esc(it.body||'')+'</textarea>'+
                    '<button type="button" class="mini-item-save '+ '<?php 
echo bc('sm-ok');
?>'+'" data-idx="'+idx+'">保存修改</button>'+
                  '</div>'+
                '</div>';
              }).join('');
              bindItemBtns(r.items||[]);
            });
          }
          function bindItemBtns(all){
            document.querySelectorAll('.mini-item-edit').forEach(function(b){
              b.addEventListener('click', function(){
                var form=b.closest('[data-idx]').querySelector('.mini-item-form');
                form.classList.toggle('hidden');
              });
            });
            document.querySelectorAll('.mini-item-del').forEach(function(b){
              b.addEventListener('click', function(){
                var idx=parseInt(b.getAttribute('data-idx'),10);
                if(!confirm('确认从清单中删除这条待入库内容？')) return;
                post({do:'collect_item_delete', idx:idx}, function(){ renderResult(); });
              });
            });
            document.querySelectorAll('.mini-item-save').forEach(function(b){
              b.addEventListener('click', function(){
                var row=b.closest('[data-idx]'), idx=parseInt(b.getAttribute('data-idx'),10);
                post({
                  do:'collect_item_update', idx:idx,
                  title: row.querySelector('.f-title').value,
                  summary: row.querySelector('.f-summary').value,
                  price: row.querySelector('.f-price')?row.querySelector('.f-price').value:'',
                  price_term: row.querySelector('.f-price-term')?row.querySelector('.f-price-term').value:'',
                  geo_keywords: row.querySelector('.f-geo').value,
                  body: row.querySelector('.f-body').value
                }, function(r){ if(r.ok){ renderResult(); } });
              });
            });
          }

          // 返回输入网址：只切视图，不清理任务历史
          $('collectBackBtn').addEventListener('click', function(){
            showStep(1);
            var u=$('collectUrl'); if(u){ u.focus(); u.select(); }
          });
          // 清空任务重新开始（会丢弃未入库内容）
          $('collectResetBtn').addEventListener('click', function(){
            if(!confirm('确认清空当前采集任务并重新开始？已采集但未入库的内容将丢失。')) return;
            post({do:'collect_reset'}, function(){ location.reload(); });
          });
          // 顶部提示条：采集新网站 / 查看上次结果
          var newBtn=$('collectNewBtn'), viewBtn=$('collectViewLastBtn');
          if(newBtn){ newBtn.addEventListener('click', function(){
            showStep(1);
            var u=$('collectUrl'); if(u){ u.value=''; u.focus(); }
          }); }
          if(viewBtn){ viewBtn.addEventListener('click', function(){ renderResult(); }); }

          // 手动补入弹窗
          var modal=$('manualModal');
          function closeModal(){ modal.classList.add('hidden'); modal.classList.remove('flex'); }
          function openModal(){ modal.classList.remove('hidden'); modal.classList.add('flex'); $('mfMsg').textContent=''; }
          $('collectManualBtn').addEventListener('click', openModal);
          $('mfCancel').addEventListener('click', closeModal);
          modal.addEventListener('click', function(e){ if(e.target===modal) closeModal(); });
          $('mfSave').addEventListener('click', function(){
            var title=$('mfTitle').value.trim(), body=$('mfBody').value.trim();
            if(!title || !body){ $('mfMsg').textContent='标题和正文不能为空'; return; }
            post({
              do:'collect_manual', url:$('mfUrl').value.trim(), title:title, body:body, type:$('mfType').value
            }, function(r){
              if(!r.ok){ $('mfMsg').textContent=r.error||'保存失败'; return; }
              closeModal(); $('mfTitle').value=''; $('mfBody').value=''; $('mfUrl').value='';
              renderResult();
            });
          });

          // 页面加载时仅「进行中」任务恢复到进度视图。
          // done（已完成/已入库）不再自动跳到结果页，保持步骤1 输入网址表单常驻可见；
          // 历史结果改由顶部「📋 查看上次结果」按需打开，避免误以为「只能采集一次」。
          <?php 
if ((isset($cj['status']) ? $cj['status'] : '') === 'running') {
    ?>
          (function(){
              showStep(2);
              prepStartClock(); // 刷新回来后恢复计时，进度由首次 doStep 结果接管
              timer=setInterval(doStep,900); doStep();
          })();
          <?php 
}
?>
        })();
        </script>
        <?php 
footerHtml();