<?php
if (!defined('MINI_ADMIN_VIEW_ENTRY')) { http_response_code(403); exit; }
use Mini\AIClient;
use Mini\InternalLink;
        headerHtml('content');
        if (isset($_GET['err'])) {
            echo '<div class="flex items-start gap-2 mb-5 px-4 py-3 rounded-lg text-sm bg-red-50 border border-red-200 text-red-700"><span class="font-bold">✕</span><span>slug 与其他内容重复，请更换。</span></div>';
        }
        $aiAssistOn = AIClient::fromConfig($config)->available();
        if (!$aiAssistOn) {
            echo '<div class="flex items-center justify-between gap-3 mb-5 px-4 py-3 rounded-lg text-sm bg-amber-50 border border-amber-200 text-amber-800">'
                . '<span>AI 还没配，智能补全暂时用不了。手动编辑和保存照常。</span>'
                . '<a href="index.php?a=settings&amp;tab=ai" class="shrink-0"><button type="button" class="bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold rounded-lg px-3 py-1.5">去配置 AI →</button></a>'
                . '</div>';
        }
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">'
            . '<div class="flex flex-wrap items-center justify-between gap-3 mb-5">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 pl-3 border-l-4 border-blue-600">编辑：' . e($file) . '</h2>'
            . '<div class="flex flex-wrap items-center gap-2">'
            . ($aiAssistOn ? '<button type="button" id="ai-toggle" class="' . bc('sm') . '">🤖 AI助手 ▼</button>' : '')
            . '<select id="tpl-select" class="' . ic() . ' text-sm" style="width:auto;min-width:158px;padding-top:.4rem;padding-bottom:.4rem">'
            . '<option value="">📑 内容模板 ▼</option>'
            . '<optgroup label="内置模板">'
            . '<option value="product">产品介绍</option>'
            . '<option value="news">新闻资讯</option>'
            . '<option value="case">客户案例</option>'
            . '<option value="faq">常见问答(FAQ)</option>'
            . '</optgroup>'
            . '<optgroup label="自定义模板" id="tpl-custom-group"></optgroup>'
            . '<option value="__save__">💾 保存当前为自定义模板</option>'
            . '<option value="__manage__">🗑 管理自定义模板</option>'
            . '</select>'
            . '</div></div>'
            . '<form method="post" id="edit-form" data-global-area="' . e((string) ($site['company']['service_area'] ?? '')) . '" data-ai-on="' . ($aiAssistOn ? '1' : '0') . '">'
            . '<input type="hidden" name="do" value="save_content"><input type="hidden" name="file" value="' . e($file) . '">'
            // ===== v2.1 P1 · AI 一键完善面板（默认收起；AI 关闭时完全不渲染）=====
            . ($aiAssistOn
                ? '<div id="ai-panel" style="display:none" class="mb-5 border border-blue-200 bg-blue-50/40 rounded-lg p-4">'
                    . '<div class="text-sm font-semibold text-slate-800 mb-1">🤖 AI 一键完善</div>'
                    . '<p class="text-xs text-slate-500 mb-3 mt-0">勾选需要的内容 → 一键生成 → 逐项预览 / 编辑 → 确认采纳后才写入。已手动编辑过的字段会被跳过，AI 不会覆盖。</p>'
                    . '<div class="text-xs text-slate-500 mb-3">建议状态：🟡 待确认　·　✅ 已采纳　·　⊘ 已忽略　·　✏️ 已手动编辑</div>'
                    . '<div class="grid grid-cols-1 md:grid-cols-2 gap-2">'
                    . '<label class="flex items-center gap-2 text-xs text-slate-700"><input type="checkbox" id="ai-opt-title" checked class="w-4 h-4 accent-blue-600"> 页面标题优化 · 20–50字含核心词+地区</label>'
                    . '<label class="flex items-center gap-2 text-xs text-slate-700"><input type="checkbox" id="ai-opt-description" checked class="w-4 h-4 accent-blue-600"> Meta描述生成 · 80–150字</label>'
                    . '<label class="flex items-center gap-2 text-xs text-slate-700"><input type="checkbox" id="ai-opt-keywords" checked class="w-4 h-4 accent-blue-600"> 关键词提取 · 3–5个</label>'
                    . '<label class="flex items-center gap-2 text-xs text-slate-700"><input type="checkbox" id="ai-opt-region_tag" checked class="w-4 h-4 accent-blue-600"> 地区标签建议 · 一句话本地定位</label>'
                    . '<label class="flex items-center gap-2 text-xs text-slate-700"><input type="checkbox" id="ai-opt-alt_suggestions" checked class="w-4 h-4 accent-blue-600"> 图片Alt补全 · 基于页面上下文</label>'
                    . '</div>'
                    . '<div class="flex flex-wrap items-center gap-2 mt-3">'
                    . '<button type="button" id="ai-gen" class="' . bc('sm') . '">🤖 生成已勾选内容</button>'
                    . '<button type="button" id="ai-close" class="' . bc('sm-ghost') . '">关闭</button>'
                    . '<span id="ai-status" class="text-xs text-slate-500"></span>'
                    . '</div>'
                    . '<div id="ai-result" class="mt-3"></div>'
                    . '<div id="ai-actions" style="display:none" class="mt-3 border-t border-blue-200 pt-3">'
                    . '<div class="flex flex-wrap items-center gap-2">'
                    . '<button type="button" id="ai-confirm" class="' . bc('sm-ok') . '">✅ 全部确认采纳（写入并保存）</button>'
                    . '<button type="button" id="ai-reset" class="' . bc('sm-ghost') . '">↩️ 重置AI建议</button>'
                    . '</div>'
                    . '<p class="text-xs text-slate-500 mt-2 mb-0">每条建议可单独「✅ 确认」（只回填该条）或「忽略」（不写入）；「全部确认采纳」会把剩余 🟡待确认 项一次性回填并保存，已忽略项不会被写入。重置会恢复所有字段到打开编辑页时的初始内容并清空建议区。未确认、未保存前任何内容都不会写入文件。</p>'
                    . '</div>'
                    . '</div>'
                : '')
            // ===== P1：编辑页三标签（基本内容 / SEO与GEO / 高级设置）=====
            . '<div class="mini-etabs flex flex-wrap items-center gap-2 mb-5 border-b border-slate-200 pb-3">'
            . '<button type="button" data-etab-btn="basic" class="' . bc() . '">📄 基本内容</button>'
            . '<button type="button" data-etab-btn="seo" class="' . bc('ghost') . '">🔍 SEO与GEO</button>'
            . '<button type="button" data-etab-btn="advanced" class="' . bc('ghost') . '">⚙️ 高级设置</button>'
            . '</div>'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-4" data-etab="basic">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">标题 <span class="text-slate-400">（失焦自动生成 slug）</span></label><input name="title" id="et-title" class="' . ic() . '" value="' . e($doc['meta']['title']) . '"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">链接标识 slug</label><div class="flex gap-2"><input name="slug" id="et-slug" class="' . ic() . ' flex-1" value="' . e($doc['meta']['slug']) . '"><button type="button" id="et-slug-reset" class="' . bc('sm-ghost') . '" title="按标题重新生成">🔄</button></div><p id="et-slug-msg" class="text-xs text-slate-400 mt-1 mb-0"></p></div>'
            . '<input type="hidden" name="type" value="' . e($doc['meta']['type']) . '">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">发布时间</label><input type="date" name="date" class="' . ic() . '" value="' . e($editDate) . '"></div>'
            . '</div>'
            . '<div class="mt-4" data-etab="seo"><label class="block text-xs text-slate-500 mb-1.5">页面描述（SEO description · 建议 80–160 字）</label><input name="summary" id="et-summary" class="' . ic() . '" value="' . e($doc['meta']['summary']) . '"></div>'
            . '<div class="mt-4" data-etab="basic"><label class="block text-xs text-slate-500 mb-1.5">封面图（可上传 / 可填 URL，留空用默认 · 建议 1200×630px）</label>' . imageFieldHtml('image', $doc['meta']['image'], 'image_alt', (string) ($doc['meta']['image_alt'] ?? '')) . '</div>'
            // ===== 文章内容增强：本文图库 + Unsplash 检索（折叠，默认收起） =====
            . '<input type="hidden" name="gallery_json" id="gallery-json" value="' . e($galleryJson) . '">'
            . '<details class="mt-4 border border-slate-200 rounded-lg p-3" open data-etab="basic">'
            . '<summary class="cursor-pointer font-medium text-sm text-slate-700">▾ 📷 本文图库（点击插入正文 / 移除）</summary>'
            . '<div id="gallery-grid" class="grid grid-cols-2 md:grid-cols-4 gap-3 mt-3"></div>'
            . '<div class="flex flex-wrap items-center gap-2 mt-3">'
            . '<button type="button" id="gallery-set-cover" class="' . bc('sm-ghost') . '">使用第一张为封面</button>'
            . '<span class="text-xs text-slate-400">点击缩略图插入正文；移除只影响本文图库，不删除已下载文件。</span></div>'
            . '</details>'
            . ($uOn
                ? '<details class="mt-4 border border-slate-200 rounded-lg p-3" id="unsplash-panel" data-etab="basic">'
                    . '<summary class="cursor-pointer font-medium text-sm text-slate-700">▾ 🖼️ 免费图库搜索（Unsplash）</summary>'
                    . '<div class="flex flex-wrap gap-2 mt-3">'
                    . '<input id="unsplash-kw" class="' . ic() . ' flex-1 min-w-48" placeholder="关键词，如：工业设备 清洁" value="">'
                    . '<button type="button" id="unsplash-search" class="' . bc() . '">搜索图片</button></div>'
                    . '<div id="unsplash-results" class="grid grid-cols-2 md:grid-cols-3 gap-3 mt-3"></div>'
                    . '<p id="unsplash-msg" class="text-xs text-slate-400 mt-3 mb-0"></p>'
                    . '<p class="text-xs text-slate-400 mt-2 mb-0">📷 图片由 Unsplash (unsplash.com) 提供，遵循 Unsplash 许可协议可免费商用；下载后自动重命名、压缩并保存到本地 storage/media/，保留作者与来源标注。</p>'
                    . '</details>'
                : '')
            . '<div class="mt-4" data-etab="basic"><label class="block text-xs text-slate-500 mb-1.5">标签（输入后回车添加，或从已有标签中选择；空 = 不显示相关内容区块）</label>'
            . '<input name="tags" id="et-tags" class="' . ic() . '" value="' . e(implode(',', $doc['meta']['tags'])) . '">'
            . '<p class="text-xs text-slate-400 mt-1">支持自由创建新标签；已有标签自动提示，回车确认，点 × 移除。提交格式仍为逗号分隔，不影响保存与前台读取。</p></div>'
            // GEO v1.1 区（归入 SEO与GEO 标签）
            . '<details open class="mt-4 border border-slate-200 rounded-lg p-3" data-etab="seo">'
            . '<summary class="cursor-pointer font-medium text-sm text-slate-700">🗺️ 本地优化 GEO（服务地区 / 地区关键词 / 后缀）</summary>'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-3 mt-3">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">页面服务地区</label><input name="geo_service_area" class="' . ic() . '" value="' . e($doc['meta']['geo_service_area'] ?? '') . '" placeholder="如：上海,江苏,浙江"><p class="text-xs text-slate-400 mt-1">留空继承全局设置，逗号分隔多地区</p></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">地区关键词</label><input name="geo_keywords" class="' . ic() . '" value="' . e($doc['meta']['geo_keywords'] ?? '') . '" placeholder="如：上海设备,本地安装"><p class="text-xs text-slate-400 mt-1">用于页面 SEO 与结构化标签</p></div>'
            . '</div>'
            . '<div class="mt-3"><label class="block text-xs text-slate-500 mb-1.5">页面地区标签</label><input name="geo_region_tag" class="' . ic() . '" value="' . e($doc['meta']['geo_region_tag'] ?? '') . '" placeholder="如：上海本地服务 · 次日到达"><p class="text-xs text-slate-400 mt-1">显示在页面底部，空则不显示</p></div>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600 mt-3"><input type="checkbox" name="geo_hide_from_llms" value="1"' . (!empty($doc['meta']['geo_hide_from_llms']) ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 隐藏此页面，不加入 llms.txt 索引</label>'
            . '</details>'
            . '<div class="mt-4" data-etab="basic"><label class="block text-xs text-slate-500 mb-2">正文（富文本 · UEditorPlus 全功能编辑器，支持图片/视频/附件/表格/公式）</label>'
            . '<script id="ue-editor" type="text/plain">' . $ueInitial . '</script>'
            . '<textarea name="body" id="ue-body" class="hidden">' . e($doc['body']) . '</textarea>'
            . '<p class="text-xs text-slate-400 mt-2">图片/附件通过编辑器工具栏上传，自动存入 storage/media/；保存后前台即时更新，GEO 端点同步。</p></div>'
            // ===== P1 任务1：SEO 检测面板（归入 SEO与GEO 标签，实时计算，保存不阻断）=====
            . '<details open class="mt-4 border border-slate-200 rounded-lg p-3" id="seo-panel" data-etab="seo">'
            . '<summary class="cursor-pointer font-medium text-sm text-slate-700 flex items-center gap-2">'
            . '<span>▾ SEO 检测</span>'
            . '<span id="seo-score-badge" class="inline-block px-2 py-0.5 rounded-full text-xs bg-slate-100 text-slate-500">检测中…</span>'
            . '</summary>'
            . '<div class="mt-3" id="seo-panel-body">'
            . '<p class="text-xs text-slate-400 mb-3">随标题 / 描述 / 正文实时计算，仅作提示，不影响保存。所有新字段非必填，留空不报错。</p>'
            // 实时预览
            . '<div id="seo-preview" class="mb-4 rounded-lg border border-slate-200 bg-slate-50/70 p-3">'
            . '<div class="text-xs font-semibold text-slate-600 mb-2">📊 实时预览 · 搜索结果 / llms.txt / AI 读取</div>'
            . '<div class="text-blue-700 text-sm truncate" data-pv-title>页面标题</div>'
            . '<div class="text-emerald-700 text-xs" data-pv-url>/page</div>'
            . '<div class="text-slate-500 text-xs mt-1 leading-relaxed" data-pv-desc>（页面描述留空时自动继承站点描述）</div>'
            . '</div>'
            . '<div id="seo-items" class="space-y-2"></div>'
            . '<div id="seo-ai-box" class="mt-3 hidden"></div>'
            . '</div></details>'
            // ===== P1：高级设置标签 =====
            . '<div data-etab="advanced" class="mt-4">'
            . '<div class="border border-slate-200 rounded-lg p-4">'
            . '<h3 class="text-sm font-semibold text-slate-700 mb-3">⚙️ 高级设置</h3>'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">排序权重</label><input name="sort_weight" type="number" class="' . ic() . '" value="' . (int) ($doc['meta']['sort_weight'] ?? 0) . '"><p class="text-xs text-slate-400 mt-1">数字越大越靠前；影响首页/列表页展示顺序</p></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">状态</label><select name="status" class="' . ic() . '">'
            . '<option value="published"' . (($doc['meta']['status'] ?? 'published') === 'published' ? ' selected' : '') . '>已发布</option>'
            . '<option value="draft"' . (($doc['meta']['status'] ?? '') === 'draft' ? ' selected' : '') . '>草稿</option>'
            . '<option value="hidden"' . (($doc['meta']['status'] ?? '') === 'hidden' ? ' selected' : '') . '>隐藏（仅直接链接可访问）</option>'
            . '</select><p class="text-xs text-slate-400 mt-1">隐藏：不输出到 sitemap/列表/AI 索引，直接 URL 可访问</p></div>'
            . '</div>'
            . '<div class="mt-4 space-y-2">'
            . '<label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" name="hide_breadcrumb" value="1"' . (!empty($doc['meta']['hide_breadcrumb']) ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 不输出面包屑导航</label>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" name="hide_related" value="1"' . (!empty($doc['meta']['hide_related']) ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 不显示相关推荐</label>'
            . '</div>'
            . '<p class="text-xs text-slate-400 mt-3 mb-0">自定义模板选项仅在主题目录存在对应模板文件时提供；当前站点使用统一模板，暂不显示该项。</p>'
            . '</div>'
            // ===== P1 任务5：内链建议 + 反向内链（归入高级设置）=====
            . '<div class="mt-4">' . ilPanelHtml($ilSug, $ilIn, $file, InternalLink::relationsFor($file)) . '</div>'
            . '</div>'
            // 保存按钮：三标签共用，始终可见
            . '<div class="flex flex-wrap items-center gap-3 mt-5 border-t border-slate-100 pt-5"><button class="' . bc('ok') . '">💾 保存</button>'
            . '<a href="../index.php" target="_blank"><button type="button" class="' . bc('ghost') . '">预览前台</button></a>'
            . '<span class="text-xs text-slate-400">无论当前在哪个标签，保存都会提交全部字段。</span></div>'
            . '</form></div>';
        // 图库交互：搜索 / 下载 / 插入正文 / 移除 / 设封面（失败只提示，不阻断保存）
        echo '<script>(function(){'
            . 'var inp=document.getElementById("gallery-json");if(!inp){return;}'
            . 'var items=[];try{items=JSON.parse(inp.value||"[]");if(!Array.isArray(items)){items=[];}}catch(e){items=[];}'
            . 'function esc(s){var d=document.createElement("div");d.textContent=(s==null?"":String(s));return d.innerHTML;}'
            . 'function sync(){inp.value=JSON.stringify(items);}'
            . 'function render(){var box=document.getElementById("gallery-grid");if(!box){return;}'
            . 'if(!items.length){box.innerHTML=`<p class="text-xs text-slate-400">暂无图片。展开下方 Unsplash 搜索下载，或用编辑器上传后加入图库。</p>`;return;}'
            . 'box.innerHTML="";items.forEach(function(it,i){var d=document.createElement("div");d.className="border border-slate-200 rounded-lg p-2";'
            . 'd.innerHTML=`<img src="${esc(it.url)}" alt="${esc(it.alt||"")}" style="width:100%;height:88px;object-fit:cover;border-radius:6px">`
              + `<span class="photo-attribution" style="display:block;font-size:.7rem;color:#64748b;margin:4px 0">${it.source&&String(it.source).toLowerCase().indexOf("unsplash")>=0?"Photo via Unsplash"+(it.author?" · "+esc(it.author):""):esc("本地上传"+(it.author?" · "+it.author:""))}</span>`
              + `<div class="text-xs truncate" style="color:${it.alt?"#475569":"#dc2626"}" title="${esc(it.alt||"")}">Alt: ${esc(it.alt||"未填写")}${it.alt_manual?" · 手动":""}</div>`
              + `<button type="button" data-act="insert" data-i="${i}" class="bg-blue-600 text-white text-xs px-2 py-1 rounded mr-1 mt-1">插入正文</button>`
              + `<button type="button" data-act="remove" data-i="${i}" class="bg-slate-100 text-slate-700 text-xs px-2 py-1 rounded mt-1">移除</button>`
              + `<div class="flex flex-wrap gap-1 mt-1"><button type="button" data-act="alt-edit" data-i="${i}" class="bg-slate-100 text-slate-700 text-xs px-2 py-1 rounded">编辑Alt</button>`
              + `<button type="button" data-act="alt-regen" data-i="${i}" class="bg-blue-50 text-blue-700 text-xs px-2 py-1 rounded">🤖 重新生成</button></div>`;'
            . 'box.appendChild(d);});}'
            . 'var grid=document.getElementById("gallery-grid");if(grid){grid.addEventListener("click",function(ev){'
            . 'var b=ev.target.closest("button[data-act]");if(!b){return;}var i=parseInt(b.getAttribute("data-i"),10);'
            . 'if(isNaN(i)||!items[i]){return;}var act=b.getAttribute("data-act");'
            . 'if(act==="remove"){items.splice(i,1);sync();render();return;}'
            . 'if(act==="alt-edit"){var v=window.prompt("图片 Alt 文本（留空 = 自动使用页面标题）",items[i].alt||"");'
            . 'if(v!==null){items[i].alt=v.trim().slice(0,200);items[i].alt_manual=items[i].alt!=="";sync();render();}return;}'
            . 'if(act==="alt-regen"){if(window.__miniAltRegen){window.__miniAltRegen(i);}return;}'
            . 'var it=items[i];var html=`<figure><img src="${esc(it.url)}" alt="${esc(it.alt||"")}" style="max-width:100%">`
              + `<figcaption>${esc(it.alt||"")}${it.source?" · Photo via Unsplash"+(it.author?" · "+esc(it.author):""):""}</figcaption></figure>`;'
            . 'if(window.__miniUE){window.__miniUE.execCommand("insertHtml",html);}else{var ta=document.getElementById("ue-body");if(ta){ta.value+=html;}}});}'
            . 'var cover=document.getElementById("gallery-set-cover");if(cover){cover.addEventListener("click",function(){'
            . 'if(!items.length){return;}var f=document.querySelector("input[name=image]");if(f){f.value=items[0].url;f.dispatchEvent(new Event("input",{bubbles:true}));}'
            . 'var ai=document.querySelector("input[name=image_alt]");if(ai){ai.value=String(items[0].alt||"");}});}'
            . 'function post(obj){var fd=new FormData();Object.keys(obj).forEach(function(k){fd.append(k,obj[k]||"");});'
            . 'return fetch("index.php",{method:"POST",body:fd}).then(function(r){return r.json();});}'
            . 'var sb=document.getElementById("unsplash-search");if(sb){sb.addEventListener("click",function(){'
            . 'var kw=document.getElementById("unsplash-kw").value.trim();var msg=document.getElementById("unsplash-msg");'
            . 'if(!kw){msg.textContent="请输入关键词";return;}msg.textContent="正在搜索…";'
            . 'post({do:"unsplash_search",keyword:kw}).then(function(r){'
            . 'if(!r.ok){msg.textContent="搜索失败："+(r.error||"未知错误");return;}'
            . 'var box=document.getElementById("unsplash-results");box.innerHTML="";'
            . 'if(!r.items.length){msg.textContent="没有找到图片，换个关键词试试";return;}'
            . 'msg.textContent="共 "+r.total+" 张，显示 "+r.items.length+" 张";'
            . 'r.items.forEach(function(p){var d=document.createElement("div");d.className="border border-slate-200 rounded-lg p-2";'
            . 'd.innerHTML=`<img src="${esc(p.thumb)}" alt="${esc(p.alt||"")}" style="width:100%;height:110px;object-fit:cover;border-radius:6px">`
              + `<span class="photo-attribution" style="display:block;font-size:.7rem;color:#64748b;margin:4px 0;height:2.2em;overflow:hidden">Photo via Unsplash${p.author?" · "+esc(p.author):""}</span>`
              + `<button type="button" class="bg-emerald-600 text-white text-xs px-2 py-1 rounded">↓ 下载到图库</button>`;'
            . 'd.querySelector("button").addEventListener("click",function(){var btn=this;btn.disabled=true;btn.textContent="下载中…";'
            . 'post({do:"unsplash_download",id:p.id,raw:p.raw,alt:p.alt,author:p.author,author_url:p.author_url,keyword:kw})'
            . '.then(function(dr){btn.disabled=false;btn.textContent="↓ 下载到图库";'
            . 'if(!dr.ok){msg.textContent="下载失败："+(dr.error||"未知错误");return;}'
            . 'items.push(dr.item);sync();render();msg.textContent="已加入本文图库，记得点击保存";})'
            . '.catch(function(){btn.disabled=false;btn.textContent="↓ 下载到图库";msg.textContent="下载失败，请稍后重试";});});'
            . 'box.appendChild(d);});}).catch(function(){msg.textContent="搜索失败，请稍后重试";});});}'
            . 'window.__miniGallery={get:function(){return items;},set:function(a){items=a;sync();render();}};'
            . 'render();'
            . '})();</script>';
        // ===== P1：三标签切换 + slug 自动生成 + 实时预览 =====
        echo '<script>(function(){'
            . 'var btns=document.querySelectorAll("[data-etab-btn]"),panes=document.querySelectorAll("[data-etab]");'
            . 'if(!btns.length)return;'
            . 'function activate(name){'
            . '  btns.forEach(function(b){var on=b.getAttribute("data-etab-btn")===name;'
            . '    b.className=on?b.className.replace(/bg-slate-100 text-slate-700 hover:bg-slate-200/,"bg-blue-600 text-white hover:bg-blue-700"):b.className.replace(/bg-blue-600 text-white hover:bg-blue-700/,"bg-slate-100 text-slate-700 hover:bg-slate-200");});'
            . '  panes.forEach(function(p){p.style.display=p.getAttribute("data-etab")===name?"":"none";});'
            . '  if(window.__miniUE&&window.__miniUE.resize){try{window.__miniUE.resize();}catch(e){}}'
            . '}'
            . 'btns.forEach(function(b){b.addEventListener("click",function(){activate(b.getAttribute("data-etab-btn"));});});'
            . 'activate("basic");'
            // slug 按标题重新生成：ASCII 标题走规则（离线），中文标题走 AI 端点（提示词来自 slug_rules.json）
            . 'var title=document.getElementById("et-title"),slug=document.getElementById("et-slug"),sr=document.getElementById("et-slug-reset"),sm=document.getElementById("et-slug-msg"),ty=document.getElementsByName("type")[0];'
            . 'function asciiSlug(t){var s=(t||"").toLowerCase().trim().replace(/[^a-z0-9]+/g,"-").replace(/^-+|-+$/g,"");if(s.length>60)s=s.slice(0,60).replace(/-+$/g,"");return s;}'
            . 'function setSlug(v){if(!slug)return;slug.value=v;slug.dispatchEvent(new Event("input",{bubbles:true}));}'
            . 'function slugMsg(t,c){if(!sm)return;sm.textContent=t;sm.style.color=c||"#64748b";}'
            . 'if(title)title.addEventListener("blur",function(){if(slug&&!slug.value){var s=asciiSlug(title.value);if(s)setSlug(s);}});'
            . 'if(sr)sr.addEventListener("click",function(){'
            . '  if(!title||!slug)return;slugMsg("");'
            . '  var s=asciiSlug(title.value);'
            . '  if(s){setSlug(s);slugMsg("✓ 已按标题生成（规则）","#16a34a");return;}'
            . '  var t=(title.value||"").trim();'
            . '  if(!t){slugMsg("请先填写标题","#dc2626");return;}'
            . '  sr.disabled=true;sr.textContent="⏳";slugMsg("正在按标题生成英文 slug…");'
            . '  var fd=new FormData();fd.append("title",t);fd.append("slug",slug.value||"");fd.append("type",(ty&&ty.value)||"");'
            . '  fetch("index.php?ai_slug=1",{method:"POST",body:fd,credentials:"same-origin"})'
            . '    .then(function(r){return r.json();})'
            . '    .then(function(j){sr.disabled=false;sr.textContent="🔄";'
            . '      if(j&&j.ok&&j.data&&j.data.slug){setSlug(j.data.slug);slugMsg("✓ 已按标题生成（"+(j.via==="ai"?"AI":"规则")+"）","#16a34a");}'
            . '      else{slugMsg((j&&j.error)||"生成失败，请手动填写","#dc2626");}})'
            . '    .catch(function(){sr.disabled=false;sr.textContent="🔄";slugMsg("请求失败，请手动填写","#dc2626");});'
            . '});'
            // 实时预览（搜索结果 / llms.txt / AI 读取）
            . 'var pv=document.getElementById("seo-preview");'
            . 'function refreshPreview(){if(!pv)return;'
            . '  var t=(title&&title.value)||"页面标题",d=(document.getElementById("et-summary")||{}).value||"";'
            . '  pv.querySelector("[data-pv-title]").textContent=t.length>60?t.slice(0,60)+"…":t;'
            . '  pv.querySelector("[data-pv-desc]").textContent=d?d:"（页面描述留空时自动继承站点描述）";'
            . '  pv.querySelector("[data-pv-url]").textContent="/"+(slug&&slug.value?slug.value:"page")+"";}'
            . '["et-title","et-summary","et-slug"].forEach(function(id){var el=document.getElementById(id);if(el)el.addEventListener("input",refreshPreview);});'
            . 'refreshPreview();'
            . '})();</script>';
        // ===== 发布前检查 · 规则下发（检测正则与正文规范全部来自 rules.json，前端只消费）=====
        echo '<script>window.__miniBodyRules=' . json_encode([
            'format'   => (string) \Mini\Rules::get('content.body_format', 'html'),
            'patterns' => array_values(array_filter((array) \Mini\Rules::get('content.forbidden_patterns', []))),
            'rules'    => array_values(array_filter((array) \Mini\Rules::get('content.rules', []))),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
        // 广告法合规规则下发：词表/正则/细则来自 rules.json 的 compliance 段
        echo '<script>window.__miniAdRules=' . json_encode([
            'enabled'  => (bool) \Mini\Rules::get('compliance.enabled', true),
            'law'      => (string) \Mini\Rules::get('compliance.law', '中华人民共和国广告法'),
            'words'    => array_values(array_filter((array) \Mini\Rules::get('compliance.forbidden_words', []))),
            'patterns' => array_values(array_filter((array) \Mini\Rules::get('compliance.forbidden_patterns', []))),
            'allowed'  => array_values(array_filter((array) \Mini\Rules::get('compliance.allowed_contexts', []))),
            'rules'    => \Mini\Rules::complianceRules(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
        // ===== v2.1 P1 · AI 助手 / 图片Alt / 内容模板 / 发布前检查 =====
        // nowdoc 原样输出 JS，避免转义
        echo <<<'P1JS'
<script>
(function(){
"use strict";
var form=document.getElementById("edit-form");
if(!form){return;}
function $(s,r){return (r||document).querySelector(s);}
function esc(s){var d=document.createElement("div");d.textContent=(s==null?"":String(s));return d.innerHTML;}
function field(n){return form.querySelector('[name="'+n+'"]');}
function val(n){var f=field(n);return f?String(f.value||"").trim():"";}
function post(url,obj){var fd=new FormData();Object.keys(obj||{}).forEach(function(k){fd.append(k,obj[k]==null?"":obj[k]);});return fetch(url,{method:"POST",body:fd,credentials:"same-origin"}).then(function(r){return r.json();});}
function bodyHtml(){try{return (window.__miniUE&&window.__miniUE.getContent)?window.__miniUE.getContent():"";}catch(e){return "";}}
function insertHtml(html){if(window.__miniUE&&window.__miniUE.execCommand){window.__miniUE.execCommand("insertHtml",html);}else{var ta=document.getElementById("ue-body");if(ta){ta.value+=html;}}}
function galleryItems(){return (window.__miniGallery&&window.__miniGallery.get)?window.__miniGallery.get():[];}
function setGallery(a){if(window.__miniGallery&&window.__miniGallery.set){window.__miniGallery.set(a);}}
var globalArea=form.getAttribute("data-global-area")||"";
var aiOn=form.getAttribute("data-ai-on")==="1";
var bypassCheck=false,toastTimer=null;
function notify(msg,kind){
  var t=document.getElementById("mini-toast");
  if(!t){t=document.createElement("div");t.id="mini-toast";document.body.appendChild(t);}
  var bg=kind==="err"?"#fef2f2":(kind==="warn"?"#fffbeb":"#f0fdf4");
  var fg=kind==="err"?"#b91c1c":(kind==="warn"?"#92400e":"#166534");
  var bd=kind==="err"?"#fecaca":(kind==="warn"?"#fde68a":"#bbf7d0");
  t.style.cssText="position:fixed;right:20px;top:20px;z-index:10000;padding:10px 14px;border-radius:8px;font-size:12px;box-shadow:0 6px 20px rgba(0,0,0,.15);background:"+bg+";color:"+fg+";border:1px solid "+bd;
  t.textContent=msg;t.style.display="block";
  clearTimeout(toastTimer);toastTimer=setTimeout(function(){t.style.display="none";},4000);
}

/* ---------- 模块一：AI 一键完善（预览 → 确认才写入） ---------- */
var panel=$("#ai-panel"),toggle=$("#ai-toggle"),genBtn=$("#ai-gen"),closeBtn=$("#ai-close"),
    status=$("#ai-status"),result=$("#ai-result"),actions=$("#ai-actions"),confirmBtn=$("#ai-confirm"),resetBtn=$("#ai-reset");
var aiData=null,skipped={},aiState={};
var initial={title:val("title"),description:val("summary"),keywords:val("tags"),region_tag:val("geo_region_tag")};
/* rev1 任务1 · 四态：🟡 待确认 / ✅ 已采纳 / ✏️ 已手动编辑 / ⊘ 已忽略 */
function stateBadge(st){
  if(st==="adopted")return '<span class="ai-badge" style="font-size:11px;padding:1px 6px;border-radius:9px;background:#dcfce7;color:#166534;white-space:nowrap">✅ 已采纳</span>';
  if(st==="manual")return '<span class="ai-badge" style="font-size:11px;padding:1px 6px;border-radius:9px;background:#fef3c7;color:#92400e;white-space:nowrap">✏️ 已手动编辑</span>';
  if(st==="ignored")return '<span class="ai-badge" style="font-size:11px;padding:1px 6px;border-radius:9px;background:#f1f5f9;color:#64748b;white-space:nowrap">⊘ 已忽略</span>';
  return '<span class="ai-badge" style="font-size:11px;padding:1px 6px;border-radius:9px;background:#dbeafe;color:#1d4ed8;white-space:nowrap">🟡 待确认</span>';
}
function aiActionsHtml(k,st){
  if(st==="pending"){
    return '<div class="ai-item-actions" style="display:flex;gap:6px;align-items:center;margin-top:8px;padding-top:8px;border-top:1px dashed #e2e8f0">'
      +'<button type="button" data-ai-act="adopt" data-ai-item="'+k+'" style="'+btnStyle(true)+'" title="只把这一条回填到表单，保存后写入文件">✅ 确认</button>'
      +'<button type="button" data-ai-act="ignore" data-ai-item="'+k+'" style="'+btnStyle(false)+'" title="不采纳这一条，「全部确认采纳」也不会写入">忽略</button>'
      +'</div>';
  }
  var txt=st==="adopted"?"✅ 已确认，保存后写入；如要放弃请点下方「重置AI建议」":"⊘ 已忽略；如要重新采纳请点下方「重置AI建议」后重新生成";
  return '<div class="ai-item-actions" style="margin-top:8px;padding-top:8px;border-top:1px dashed #e2e8f0;font-size:11px;color:#64748b">'+txt+'</div>';
}
function renderAiActions(box,k,st){
  var old=box.querySelector(".ai-item-actions");
  if(old){old.outerHTML=aiActionsHtml(k,st);}
}
function setAiState(k,st){
  aiState[k]=st;
  var box=result.querySelector('.ai-item[data-ai-key="'+k+'"]');
  if(!box)return;
  box.setAttribute("data-ai-state",st);
  var b=box.querySelector(".ai-badge");if(b){b.outerHTML=stateBadge(st);}
  box.style.opacity=st==="ignored"?".55":"";
  if(st==="adopted"){box.style.background="transparent";box.style.borderColor="transparent";}
  else{box.style.background="";box.style.borderColor="";}
  renderAiActions(box,k,st);
}
/* 逐项回填：只写表单字段，不自动保存；图片 Alt 项复用已有批量补全函数 */
function applyAiItem(k){
  if(skipped[k])return false;
  if(k==="title"){
    var pick=result.querySelector('input[name="ai-title-pick"]:checked');
    if(!pick)return false;
    var f=field("title");if(f){f.value=pick.value;}
    return true;
  }
  if(k==="alt_suggestions"){
    if(aiData&&Array.isArray(aiData.alt_suggestions)&&aiData.alt_suggestions.length&&window.__miniApplyAlts){window.__miniApplyAlts(aiData.alt_suggestions);}
    return true;
  }
  var ta=result.querySelector('textarea[data-ai-field="'+k+'"]');
  var fm=fieldMap[k];
  if(!ta||!fm)return false;
  var t=field(fm.name);if(t){t.value=ta.value.trim();}
  if(fm.name==="tags"&&window.__miniTagsSync){window.__miniTagsSync();}
  return true;
}
/* 卡片内「✅ 确认 / 忽略」事件委托：状态与按钮区由 setAiState 统一驱动 */
if(result){
  result.addEventListener("click",function(ev){
    var b=ev.target.closest?ev.target.closest("button[data-ai-act]"):null;
    if(!b)return;
    var k=b.getAttribute("data-ai-item"),act=b.getAttribute("data-ai-act");
    var box=b.closest?b.closest(".ai-item"):null;
    if(!box||box.getAttribute("data-ai-state")!=="pending")return;
    if(act==="adopt"){if(applyAiItem(k)){setAiState(k,"adopted");}}
    else if(act==="ignore"){setAiState(k,"ignored");}
  });
}
var fieldMap={
  title:{name:"title",label:"页面标题"},
  description:{name:"summary",label:"Meta 描述"},
  keywords:{name:"tags",label:"关键词"},
  region_tag:{name:"geo_region_tag",label:"地区标签"}
};
if(toggle&&panel){toggle.addEventListener("click",function(){var open=panel.style.display!=="none";panel.style.display=open?"none":"";toggle.textContent=open?"🤖 AI助手 ▼":"🤖 AI助手 ▲";});}
if(closeBtn&&panel){closeBtn.addEventListener("click",function(){panel.style.display="none";if(toggle){toggle.textContent="🤖 AI助手 ▼";}});}
function renderResult(opts){
  var h="",any=false,idx=0;skipped={};aiState={};
  Object.keys(fieldMap).forEach(function(k){
    if(!opts["opt_"+k]){return;}
    idx++;
    var fm=fieldMap[k];
    if(val(fm.name)!==initial[k]){
      skipped[k]=true;aiState[k]="manual";
      h+='<div class="ai-item border border-amber-200 bg-amber-50 rounded p-2 mb-2" data-ai-key="'+k+'" data-ai-state="manual" style="display:flex;align-items:center;gap:8px">'
        +stateBadge("manual")
        +'<span class="text-xs text-amber-700">✏️ 第'+idx+'项「'+esc(fm.label)+'」已手动编辑，AI建议已跳过</span></div>';
      return;
    }
    var v=aiData[k];
    if(k==="title"){
      var arr=Array.isArray(v)?v:[];
      if(!arr.length){return;}
      any=true;aiState[k]="pending";
      h+='<div class="ai-item border border-blue-200 bg-white rounded p-2 mb-2" data-ai-key="'+k+'" data-ai-state="pending">'
        +'<div class="text-xs font-medium text-slate-700 mb-1" style="display:flex;align-items:center;gap:6px">'+stateBadge("pending")+' 🤖 AI建议 · '+esc(fm.label)+'（选用其一）</div>';
      arr.forEach(function(t,i){h+='<label class="flex items-start gap-2 py-1 text-xs text-slate-700"><input type="radio" name="ai-title-pick" value="'+esc(t)+'"'+(i===0?" checked":"")+' class="mt-0.5 accent-blue-600"><span>'+esc(t)+'</span></label>';});
      h+=aiActionsHtml(k,"pending")+'</div>';
    }else{
      var text=Array.isArray(v)?v.join("，"):String(v||"");
      if(!text){return;}
      any=true;aiState[k]="pending";
      h+='<div class="ai-item border border-blue-200 bg-white rounded p-2 mb-2" data-ai-key="'+k+'" data-ai-state="pending">'
        +'<div class="text-xs font-medium text-slate-700 mb-1" style="display:flex;align-items:center;gap:6px">'+stateBadge("pending")+' 🤖 AI建议 · '+esc(fm.label)+'</div>'
        +'<textarea data-ai-field="'+k+'" rows="2" style="width:100%;font-size:12px;border:1px solid #e2e8f0;border-radius:6px;padding:6px">'+esc(text)+'</textarea>'+aiActionsHtml(k,"pending")+'</div>';
    }
  });
  if(opts["opt_alt_suggestions"]){
    var alts=Array.isArray(aiData.alt_suggestions)?aiData.alt_suggestions:[];
    if(alts.length){any=true;aiState.alt_suggestions="pending";
      h+='<div class="ai-item border border-blue-200 bg-white rounded p-2 mb-2" data-ai-key="alt_suggestions" data-ai-state="pending">'
        +'<div class="text-xs font-medium text-slate-700 mb-1" style="display:flex;align-items:center;gap:6px">'+stateBadge("pending")+' 🤖 AI建议 · 图片 Alt</div>'
        +'<div class="text-xs text-slate-600">生成 '+alts.length+' 条描述，确认后按顺序填入 Alt 为空的图片（不覆盖已填写项）。</div>'+aiActionsHtml("alt_suggestions","pending")+'</div>';}
  }
  result.innerHTML=h;
  if(actions){actions.style.display=any?"block":"none";}
}
if(genBtn){
  genBtn.addEventListener("click",function(){
    var opts={},n=0;
    ["title","description","keywords","region_tag","alt_suggestions"].forEach(function(k){var c=$("#ai-opt-"+k);if(c&&c.checked){opts["opt_"+k]="1";n++;}});
    if(!n){notify("请至少勾选一项需要完善的内容","warn");return;}
    var payload={title:val("title"),summary:val("summary"),page_type:val("type")||"page",excerpt:bodyHtml().replace(/<[^>]*>/g," ").slice(0,600)};
    Object.keys(opts).forEach(function(k){payload[k]=opts[k];});
    genBtn.disabled=true;if(status){status.textContent="⏳ AI 正在生成建议…";}
    result.innerHTML="";if(actions){actions.style.display="none";}
    post("index.php?ai_assist=1",payload).then(function(r){
      genBtn.disabled=false;
      if(!r.ok){if(status){status.textContent="";}notify(r.error||"生成失败","err");return;}
      if(status){status.textContent="✅ 已生成，请逐项预览 / 编辑后确认";}
      aiData=r.data||{};renderResult(opts);
    }).catch(function(){genBtn.disabled=false;if(status){status.textContent="";}notify("请求失败，请重试","err");});
  });
}
if(confirmBtn){
  confirmBtn.addEventListener("click",function(){
    /* 只处理仍是 🟡待确认 的卡片：逐项已确认/已忽略/已手动编辑的都不再覆盖 */
    var n=0;
    Array.prototype.forEach.call(result.querySelectorAll(".ai-item[data-ai-key]"),function(box){
      if(box.getAttribute("data-ai-state")!=="pending"){return;}
      var k=box.getAttribute("data-ai-key");
      if(applyAiItem(k)){setAiState(k,"adopted");n++;}
    });
    if(status){status.textContent="✅ 已采纳 "+n+" 项，正在保存…";}
    bypassCheck=true;
    if(form.requestSubmit){form.requestSubmit();}else{notify("请点击「💾 保存」完成写入","warn");}
  });
}
/* rev1 任务1 · 重置：恢复所有字段到初始快照并清空建议区（用户显式点击，属主动操作） */
if(resetBtn){
  resetBtn.addEventListener("click",function(){
    Object.keys(fieldMap).forEach(function(k){var f=field(fieldMap[k].name);if(f){f.value=initial[k]}});
    if(window.__miniTagsSync){window.__miniTagsSync();}
    result.innerHTML="";if(actions){actions.style.display="none";}
    aiData=null;aiState={};skipped={};
    if(status){status.textContent="↩️ 已恢复初始内容并清空 AI 建议";}
    notify("已重置 AI 建议，字段恢复为打开编辑页时的内容","ok");
  });
}

/* ---------- 模块二：图片智能 Alt（规则兜底 + AI 增强） ---------- */
window.__miniApplyAlts=function(list){
  var items=galleryItems().slice(),k=0,n=0;
  for(var i=0;i<items.length&&k<list.length;i++){
    if(!items[i].alt||!String(items[i].alt).trim()){items[i].alt=String(list[k++]).slice(0,200);items[i].alt_manual=false;n++;}
  }
  if(n){setGallery(items);}return n;
};
function countEmptyBodyImgs(html){var n=0;html.replace(/<img\b[^>]*>/gi,function(t){if(!/\balt\s*=\s*["'][^"']+["']/i.test(t)){n++;}return t;});return n;}
function fixBodyImgAlts(list){
  var ue=window.__miniUE;
  if(!ue||!ue.getContent||!ue.setContent){return 0;}
  var wrap=document.createElement("div");
  wrap.innerHTML=ue.getContent();
  var imgs=wrap.getElementsByTagName("img"),k=0;
  for(var i=0;i<imgs.length;i++){
    var cur=imgs[i].getAttribute("alt")||"";
    if(cur.replace(/^\s+|\s+$/g,"")!==""){continue;}
    if(k>=list.length){break;}
    imgs[i].setAttribute("alt",String(list[k++]).slice(0,200));
  }
  if(k){ue.setContent(wrap.innerHTML);}
  return k;
}
/* rev1 任务2 · 批量补全：先出预览清单 → 用户点「确认写入」才落值；已有 Alt 一律跳过 */
function fileName(u){var s=String(u||"").split("?")[0].split("/").pop();return s||"(正文内嵌图片)";}
function bodyImgRows(){
  var rows=[],wrap=document.createElement("div");wrap.innerHTML=bodyHtml();
  var imgs=wrap.getElementsByTagName("img");
  for(var i=0;i<imgs.length;i++){
    rows.push({name:fileName(imgs[i].getAttribute("src")),old:String(imgs[i].getAttribute("alt")||"").trim()});
  }
  return rows;
}
function showAltPreview(rows,via,list,emptiesLen,done){
  var box=document.createElement("div");box.id="mini-alt-preview";
  box.style.cssText="position:fixed;inset:0;z-index:9999;background:rgba(15,23,42,.45);display:flex;align-items:center;justify-content:center;padding:20px";
  var ok=0,skip=0;rows.forEach(function(r){if(r.skip){skip++;}else{ok++;}});
  var h='<div style="background:#fff;border-radius:14px;max-width:680px;width:100%;padding:20px;box-shadow:0 20px 60px rgba(0,0,0,.25)">'
    +'<div style="font-size:15px;font-weight:600;color:#1e293b;margin-bottom:4px">🖼️ 图片 Alt 批量补全 — 预览确认</div>'
    +'<div style="font-size:12px;color:#64748b;margin-bottom:12px">来源：'+(via==="ai"?"🤖 AI 生成":"📐 规则生成")+'　·　仅写入「✓ 待补全」行，已有 Alt 自动跳过。确认前不会改动任何内容。</div>'
    +'<div style="max-height:320px;overflow:auto;border:1px solid #e2e8f0;border-radius:8px">'
    +'<table style="width:100%;border-collapse:collapse;font-size:12px"><thead><tr style="background:#f8fafc;color:#475569">'
    +'<th style="text-align:left;padding:8px;border-bottom:1px solid #e2e8f0">文件名</th>'
    +'<th style="text-align:left;padding:8px;border-bottom:1px solid #e2e8f0">原 Alt</th>'
    +'<th style="text-align:left;padding:8px;border-bottom:1px solid #e2e8f0">建议 Alt</th>'
    +'<th style="text-align:center;padding:8px;border-bottom:1px solid #e2e8f0">状态</th></tr></thead><tbody>';
  rows.forEach(function(r){
    h+='<tr style="border-bottom:1px solid #f1f5f9"><td style="padding:7px 8px;color:#334155;word-break:break-all">'+esc(r.name)+'</td>'
      +'<td style="padding:7px 8px;color:#94a3b8">'+esc(r.old||"(空)")+'</td>'
      +'<td style="padding:7px 8px;color:#334155">'+esc(r.suggest||"—")+'</td>'
      +'<td style="padding:7px 8px;text-align:center;color:'+(r.skip?"#94a3b8":"#15803d")+'">'+(r.skip?"⤻ 跳过":"✓")+'</td></tr>';
  });
  h+='</tbody></table></div>'
    +'<div style="font-size:12px;color:#475569;margin-top:10px">可写入：<b>'+ok+'</b> 项　·　跳过：<b>'+skip+'</b> 项（已有 Alt）</div>'
    +'<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:16px;border-top:1px solid #e2e8f0;padding-top:14px">'
    +'<button type="button" data-a="cancel" style="'+btnStyle(false)+'">取消</button>'
    +'<button type="button" data-a="apply" style="'+btnStyle(true)+'"'+(ok?"":" disabled")+'>确认写入 '+ok+' 项</button></div></div>';
  box.innerHTML=h;
  box.addEventListener("click",function(ev){
    if(ev.target===box){box.remove();if(done){done();}return;}
    var b=ev.target.closest?ev.target.closest("button[data-a]"):null;if(!b||b.disabled){return;}
    if(b.getAttribute("data-a")==="cancel"){box.remove();if(done){done();}return;}
    var a=window.__miniApplyAlts(list.slice(0,emptiesLen));
    var c=fixBodyImgAlts(list.slice(emptiesLen));
    box.remove();
    notify("✅ 成功："+(a+c)+"项 · 跳过："+skip+"项（已有Alt）","ok");
    if(done){done();}
  });
  document.body.appendChild(box);
}
window.__miniBatchAlt=function(done){
  var items=galleryItems(),empties=[],rows=[],bodyRows=bodyImgRows();
  items.forEach(function(it){if(!it.alt||!String(it.alt).trim()){empties.push({url:it.url||"",alt:""});}});
  var need=empties.length;bodyRows.forEach(function(r){if(!r.old){need++;}});
  if(!need){notify("没有缺少 Alt 的图片","ok");if(done){done();}return;}
  var req=[];for(var i=0;i<need;i++){req.push(empties[i]||{url:"",alt:""});}
  notify("正在生成 Alt 建议…","ok");
  post("index.php?ai_alt=1",{title:val("title")||"页面配图",area:val("geo_service_area")||globalArea,items:JSON.stringify(req)}).then(function(r){
    if(!r.ok){notify(r.error||"补全失败","err");if(done){done();}return;}
    var list=(r.data&&r.data.alts)||[],k=0;
    items.forEach(function(it){
      var old=String(it.alt||"").trim(),has=!!old;
      rows.push({name:fileName(it.url),old:old,suggest:has?"":String(list[k]||""),skip:has});
      if(!has){k++;}
    });
    var off=empties.length;
    bodyRows.forEach(function(r){
      var has=!!r.old;
      rows.push({name:r.name,old:r.old,suggest:has?"":String(list[off]||""),skip:has});
      if(!has){off++;}
    });
    showAltPreview(rows,r.via,list,empties.length,done);
  }).catch(function(){notify("请求失败","err");if(done){done();}});
};
window.__miniAltRegen=function(i){
  var items=galleryItems().slice();if(!items[i]){return;}
  var it=items[i];
  post("index.php?ai_alt=1",{title:val("title")||"页面配图",area:val("geo_service_area")||globalArea,items:JSON.stringify([{url:it.url||"",alt:it.alt||""}])}).then(function(r){
    if(!r.ok){notify(r.error||"生成失败","err");return;}
    var a=(r.data&&r.data.alts&&r.data.alts[0])||"";
    if(a){items[i].alt=a;items[i].alt_manual=false;setGallery(items);notify(r.via==="ai"?"已重新生成 Alt":"已按页面标题生成 Alt","ok");}
  }).catch(function(){notify("请求失败","err");});
};
function showAltTip(){
  if(!aiOn){return;} /* rev1：AI 总开关关闭时，不展示 AI 补全入口 */
  var items=galleryItems(),n=0;
  items.forEach(function(it){if(!it.alt||!String(it.alt).trim()){n++;}});
  n+=countEmptyBodyImgs(bodyHtml());
  if(!n||document.getElementById("mini-alt-tip")){return;}
  var tip=document.createElement("div");tip.id="mini-alt-tip";
  tip.style.cssText="position:fixed;right:20px;bottom:20px;z-index:9998;background:#fff;border:1px solid #bfdbfe;border-radius:10px;padding:12px 14px;box-shadow:0 8px 24px rgba(0,0,0,.12);font-size:12px;color:#334155;max-width:300px";
  tip.innerHTML='<div style="margin-bottom:8px">📷 '+n+' 张图片缺少 Alt</div><button type="button" data-a="go" style="background:#2563eb;color:#fff;border:0;border-radius:6px;padding:5px 10px;font-size:12px;cursor:pointer;margin-right:6px">🤖 AI补全</button><button type="button" data-a="no" style="background:#f1f5f9;color:#475569;border:0;border-radius:6px;padding:5px 10px;font-size:12px;cursor:pointer">忽略</button>';
  tip.addEventListener("click",function(ev){
    var b=ev.target.closest?ev.target.closest("button[data-a]"):null;if(!b){return;}
    if(b.getAttribute("data-a")==="no"){tip.remove();return;}
    b.disabled=true;b.textContent="生成中…";window.__miniBatchAlt(function(){tip.remove();});
  });
  document.body.appendChild(tip);
}
setTimeout(showAltTip,1200);

/* ---------- 模块三：内容模板库 ---------- */
var BUILTIN={
 product:'<h2>{{产品名称}} — {{地区}}专业供应</h2><h3>产品概述</h3><p>{{简短介绍，核心价值}}</p><h3>主要特点</h3><ul><li>特点1：________________</li><li>特点2：________________</li><li>特点3：________________</li></ul><h3>技术参数</h3><table border="1" cellpadding="6" cellspacing="0"><tr><th>参数项</th><th>规格值</th></tr><tr><td>型号</td><td>________</td></tr><tr><td>尺寸</td><td>________</td></tr><tr><td>适用范围</td><td>________</td></tr></table><h3>应用场景</h3><p>适用于________等行业，{{服务区域}}可上门安装调试。</p><h3>联系我们</h3><p>📞 {{电话}} ｜ 📍 {{地址}}</p>',
 news:'<h2>{{新闻标题}}</h2><p>发布时间：{{日期}} · 来源：{{公司名}}</p><h3>摘要</h3><p>________________________</p><h3>正文</h3><p>正文内容……</p><h3>相关推荐</h3><ul><li><a href="/products">产品中心</a></li><li><a href="/contact">联系我们</a></li></ul>',
 case:'<h2>{{客户名称}} 项目案例</h2><p><strong>客户行业：</strong>________　<strong>服务日期：</strong>________　<strong>服务地区：</strong>________</p><h3>项目背景</h3><p>________________________</p><h3>解决方案</h3><ol><li>____________________</li><li>____________________</li></ol><h3>实施效果</h3><p>✅ 成果1 · ✅ 成果2 · ✅ 成果3</p><blockquote>客户评价：“________________”</blockquote>',
 faq:'<h2>常见问题</h2><h3>Q：问题一？</h3><p>A：回答内容……</p><h3>Q：问题二？</h3><p>A：回答内容……</p><p style="color:#64748b;font-size:12px">（前台 /faq 会自动输出 FAQPage 结构化数据，无需手动操作）</p>'
};
/* rev1 任务3 · 插入模板后自动选中首个 {{占位符}}，直接输入即可替换；找不到则光标留在插入末尾 */
function focusFirstPlaceholder(){
  setTimeout(function(){
    try{
      var ue=window.__miniUE;
      if(ue&&ue.body&&ue.selection){
        var doc=ue.body.ownerDocument||document;
        var tw=doc.createTreeWalker(ue.body,NodeFilter.SHOW_TEXT,null,false),node,s,i,j;
        while((node=tw.nextNode())){
          s=String(node.nodeValue||"");i=s.indexOf("{{");
          if(i<0){continue;}
          j=s.indexOf("}}",i+2);if(j<0){continue;}
          var ur=ue.selection.getRange();
          if(ur&&ur.setStart){
            ur.setStart(node,i);ur.setEnd(node,j+2);
            if(ur.select){ur.select();}
            if(ue.focus){ue.focus();}
            return;
          }
        }
      }
    }catch(e){}
    var ta=document.getElementById("ue-body");
    if(ta&&ta.setSelectionRange){
      var v=ta.value,p=v.indexOf("{{"),q=v.indexOf("}}",p+2);
      if(p>=0&&q>=0){ta.focus();ta.setSelectionRange(p,q+2);return;}
    }
    try{if(window.__miniUE&&window.__miniUE.focus){window.__miniUE.focus();}}catch(e2){}
  },80);
}
var tplSel=$("#tpl-select"),customTpls=[];
function loadTemplates(){
  post("index.php?tpl=1",{mode:"list"}).then(function(r){
    customTpls=(r&&r.ok&&Array.isArray(r.templates))?r.templates:[];
    var grp=$("#tpl-custom-group");if(!grp){return;}
    grp.innerHTML="";
    customTpls.forEach(function(t){var o=document.createElement("option");o.value="c:"+t.name;o.textContent="📄 "+t.name;grp.appendChild(o);});
    grp.style.display=customTpls.length?"":"none";
  }).catch(function(){});
}
loadTemplates();
function saveCurrentTemplate(){
  var html="";try{html=bodyHtml();}catch(e){}
  if(!html||!html.trim()){notify("正文为空，无法保存为模板","warn");return;}
  var name=window.prompt("模板名称（仅保存结构，请勿包含敏感信息）","");
  if(name===null){return;}name=String(name).trim().slice(0,40);
  if(!name){notify("请填写模板名称","warn");return;}
  post("index.php?tpl=1",{mode:"save",name:name,html:html}).then(function(r){
    if(!r.ok){notify(r.error||"保存失败","err");return;}
    notify("已保存为自定义模板「"+name+"」","ok");loadTemplates();
  }).catch(function(){notify("请求失败","err");});
}
function manageTemplates(){
  if(!customTpls.length){notify("暂无自定义模板","warn");return;}
  var names=customTpls.map(function(t,i){return (i+1)+". "+t.name;}).join("\n");
  var pick=window.prompt("输入要删除的模板名称（留空取消）：\n"+names,"");
  if(!pick){return;}
  if(!window.confirm("确认删除自定义模板「"+pick+"」？")){return;}
  post("index.php?tpl=1",{mode:"delete",name:pick}).then(function(r){
    if(!r.ok){notify(r.error||"删除失败","err");return;}
    notify("已删除自定义模板","ok");loadTemplates();
  }).catch(function(){notify("请求失败","err");});
}
if(tplSel){
  tplSel.addEventListener("change",function(){
    var v=tplSel.value;tplSel.value="";if(!v){return;}
    if(BUILTIN[v]){insertHtml(BUILTIN[v]);focusFirstPlaceholder();notify("已插入模板，首个 {{占位符}} 已选中，直接输入即可替换","ok");return;}
    if(v.indexOf("c:")===0){
      var name=v.slice(2),hit=null;
      customTpls.forEach(function(t){if(t.name===name){hit=t;}});
      if(hit){insertHtml(hit.html);focusFirstPlaceholder();notify("已插入自定义模板「"+name+"」，首个占位符已选中","ok");}return;
    }
    if(v==="__save__"){saveCurrentTemplate();return;}
    if(v==="__manage__"){manageTemplates();return;}
  });
}

/* ---------- 模块四：发布前智能检查（仅提醒，不阻断） ---------- */
/* 正文格式检测：正则与规范均由后台从 rules.json 下发，不在 JS 里写死任何站点规则 */
function bodyRuleCheck(){
  var R=window.__miniBodyRules||{},html=bodyHtml()||"",matched=[];
  if(!html||!R.patterns||!R.patterns.length){return {hits:0,format:R.format||"html"};}
  R.patterns.forEach(function(p){
    try{
      var m=/^\/([\s\S]*)\/([a-z]*)$/.exec(String(p));
      /* PHP 正则带 /u，JS 的 u 模式对部分转义更严格，去掉后语义不变 */
      var re=m?new RegExp(m[1],String(m[2]).replace(/u/g,"")):new RegExp(String(p));
      if(re.test(html)){matched.push(String(p));}
    }catch(e){}
  });
  return {hits:matched.length,format:R.format||"html",rules:R.rules||[]};
}
/* 广告法合规检测：词表与正则由后台从 rules.json 下发，前端不写死任何禁词 */
function adLawCheck(){
  var R=window.__miniAdRules||{};
  if(!R.enabled){return {hits:0,words:[],law:R.law||"广告法"};}
  var txt=[val("title"),val("summary"),String(bodyHtml()||"").replace(/<[^>]*>/g," ")].join("\n");
  /* 语境白名单由规则下发：技术性表述（如「唯一性」）不参与禁词检测 */
  (R.allowed||[]).forEach(function(c){if(c){txt=txt.split(String(c)).join("");}});
  var found=[];
  (R.words||[]).forEach(function(w){if(w&&txt.indexOf(String(w))>=0){found.push(String(w));}});
  (R.patterns||[]).forEach(function(p){
    try{
      var m=/^\/([\s\S]*)\/([a-z]*)$/.exec(String(p));
      var re=m?new RegExp(m[1],String(m[2]).replace(/u/g,"")):new RegExp(String(p));
      var mm=txt.match(re);if(mm&&mm[0]){found.push(mm[0]);}
    }catch(e){}
  });
  return {hits:found.length,words:found,law:R.law||"广告法"};
}
function localCheck(){
  var title=val("title"),desc=val("summary"),html=bodyHtml(),h1=0,noAlt=0;
  html.replace(/<h1\b[^>]*>/gi,function(){h1++;return "";});
  html.replace(/<img\b[^>]*>/gi,function(t){if(!/\balt\s*=\s*["'][^"']+["']/i.test(t)){noAlt++;}return t;});
  galleryItems().forEach(function(it){if(!it.alt||!String(it.alt).trim()){noAlt++;}});
  var items=[];
  if(!title){items.push({icon:"❌",text:"标题未填写",level:"block"});}
  else if(title.length<20||title.length>60){items.push({icon:"⚠️",text:"标题 "+title.length+" 字符，建议 20–60 字符",level:"warn",fix:"ai"});}
  else{items.push({icon:"✓",text:"标题已填写（"+title.length+" 字符）",level:"ok"});}
  if(!desc){items.push({icon:"⚠️",text:"Meta 描述未填写（留空将继承站点描述）",level:"warn",fix:"ai"});}
  else if(desc.length<80||desc.length>160){items.push({icon:"⚠️",text:"Meta 描述 "+desc.length+" 字符，建议 80–160 字符",level:"warn",fix:"ai"});}
  else{items.push({icon:"✓",text:"Meta 描述已填写（"+desc.length+" 字符）",level:"ok"});}
  /* 前台 page/contact/list 模板已输出 <h1>页面标题</h1>：正文不该再有 H1，否则双 H1 伤 SEO */
  if(h1===0){items.push({icon:"✓",text:"页面标题由模板输出 H1，正文无需重复",level:"ok"});}
  else{items.push({icon:"⚠️",text:"正文出现 "+h1+" 个 H1，与模板输出的 H1 重复，建议改为 H2",level:"warn"});}
  if(noAlt>0){items.push({icon:"⚠️",text:noAlt+" 张图片缺少 Alt",level:"warn",fix:"alt"});}
  else{items.push({icon:"✓",text:"图片 Alt 完整",level:"ok"});}
  if(val("geo_service_area")||globalArea){items.push({icon:"✓",text:"GEO 服务地区已设置"+(val("geo_service_area")?"":"（继承全局）"),level:"ok"});}
  else{items.push({icon:"⚠️",text:"GEO 服务地区未设置",level:"warn",fix:"geo"});}
  var br=bodyRuleCheck();
  if(br.hits>0){items.push({icon:"⚠️",text:"正文含 "+br.hits+" 类 Markdown 残留，不符合系统「"+br.format+"」正文规范，建议一键规范化",level:"warn",fix:"body"});}
  else{items.push({icon:"✓",text:"正文符合系统「"+br.format+"」格式规范",level:"ok"});}
  var ad=adLawCheck();
  if(ad.hits>0){items.push({icon:"⚠️",text:"检测到 "+ad.hits+" 处"+ad.law+"高风险用语："+ad.words.slice(0,3).join("、")+(ad.hits>3?" 等":"")+"，建议一键合规改写",level:"warn",fix:"adlaw"});}
  else{items.push({icon:"✓",text:"未发现"+ad.law+"高风险用语",level:"ok"});}
  var warns=0,blocks=0;
  items.forEach(function(x){if(x.level==="block"){blocks++;}else if(x.level!=="ok"){warns++;}});
  return {items:items,warns:warns,blocks:blocks};
}
function btnStyle(primary){
  return "font-size:12px;padding:5px 10px;border-radius:6px;cursor:pointer;border:1px solid "+(primary?"#2563eb":"#e2e8f0")+";background:"+(primary?"#2563eb":"#f8fafc")+";color:"+(primary?"#fff":"#475569");
}
function showCheckModal(rep){
  var box=document.createElement("div");box.id="mini-check-modal";
  box.style.cssText="position:fixed;inset:0;z-index:100001;background:rgba(15,23,42,.45);display:flex;align-items:center;justify-content:center;padding:20px";
  var blocks=[],warns=[],oks=[];
  rep.items.forEach(function(x){if(x.level==="block"){blocks.push(x);}else if(x.level==="warn"){warns.push(x);}else{oks.push(x);}});
  var blocked=blocks.length>0;
  var h='<div style="background:#fff;border-radius:14px;max-width:580px;width:100%;padding:20px;box-shadow:0 20px 60px rgba(0,0,0,.25)">'
    +'<div style="font-size:15px;font-weight:600;color:#1e293b;margin-bottom:4px">⚠️ 发布前检查 — '+esc(val("title")||"未命名页面")+'</div>'
    +'<div style="font-size:12px;color:#64748b;margin-bottom:14px">唯一阻断项：标题为空。其余为建议，可忽略后直接保存。</div>';
  if(blocked){
    h+='<div style="border:1px solid #fecaca;background:#fef2f2;border-radius:8px;padding:10px;margin-bottom:10px">'
      +'<div style="font-size:12px;font-weight:600;color:#b91c1c;margin-bottom:6px">❌ 阻断项（'+blocks.length+'）· 处理后才能保存</div>';
    blocks.forEach(function(it){
      h+='<div style="display:flex;align-items:center;gap:8px;padding:4px 0;font-size:12px;color:#991b1b"><span>'+it.icon+'</span><span style="flex:1">'+esc(it.text)+'</span></div>';
    });
    h+='<div style="font-size:11px;color:#b91c1c;margin-top:4px">请填写页面标题后保存</div></div>';
  }
  if(warns.length){
    h+='<div style="border:1px solid #fde68a;background:#fffbeb;border-radius:8px;padding:10px;margin-bottom:10px">'
      +'<div style="font-size:12px;font-weight:600;color:#92400e;margin-bottom:6px">⚠️ 建议项（'+warns.length+'）· 不阻断保存</div>';
    warns.forEach(function(it){
      h+='<div style="display:flex;align-items:flex-start;gap:8px;padding:6px 0;font-size:12px;color:#334155;border-bottom:1px solid #fef3c7">'
        +'<span style="width:18px">'+it.icon+'</span><span style="flex:1;line-height:1.6">'+esc(it.text)+'</span>';
      if(it.fix==="ai"&&aiOn){h+='<button type="button" data-fix="ai" style="'+btnStyle(false)+'">🤖 AI补全</button>';}
      if(it.fix==="alt"&&aiOn){h+='<button type="button" data-fix="alt" style="'+btnStyle(false)+'">🤖 批量补全</button>';}
      if(it.fix==="geo"&&aiOn){h+='<button type="button" data-fix="geo" style="'+btnStyle(false)+'">🤖 补全地区</button>';}
      if(it.fix==="body"){h+='<button type="button" data-fix="body" style="'+btnStyle(false)+'">'+(aiOn?"🤖 AI 规范化":"⚙ 按规则规范化")+'</button>';}
      if(it.fix==="adlaw"){h+='<button type="button" data-fix="adlaw" style="'+btnStyle(false)+'">'+(aiOn?"🤖 合规改写":"⚙ 按规则改写")+'</button>';}
      h+='<button type="button" data-fix="ignore" style="'+btnStyle(false)+'">忽略此项</button></div>';
    });
    h+='</div>';
  }
  if(oks.length){
    h+='<div style="font-size:11px;color:#15803d;margin-bottom:8px">✓ 已通过 '+oks.length+' 项：'+oks.map(function(x){return esc(x.text);}).join('；')+'</div>';
  }
  h+='<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:16px;border-top:1px solid #e2e8f0;padding-top:14px">'
    +'<button type="button" data-act="later" style="'+btnStyle(false)+'">完善后再发</button>'
    +'<button type="button" data-act="go" style="'+btnStyle(true)+';'+(blocked?"opacity:.45;cursor:not-allowed;background:#94a3b8;border-color:#94a3b8":"")+'"'+(blocked?" disabled":"")+'>继续保存</button></div>'
    +'<div style="font-size:11px;color:#94a3b8;margin-top:10px">💡 '+(blocked?"存在阻断项，「继续保存」已置灰；请填写页面标题后保存。":"")+'检查在本地浏览器完成；点击「🤖 AI补全」才会把标题与摘要发送给 AI，回填后仍需你确认保存。</div></div>';
  box.innerHTML=h;
  box.addEventListener("click",function(ev){
    if(ev.target===box){box.remove();return;}
    var b=ev.target.closest?ev.target.closest("button"):null;if(!b||b.disabled){return;}
    var act=b.getAttribute("data-act"),fix=b.getAttribute("data-fix");
    if(act==="later"){box.remove();return;}
    if(act==="go"){box.remove();bypassCheck=true;if(form.requestSubmit){form.requestSubmit();}return;}
    if(fix==="ignore"){b.parentNode.style.opacity=".45";b.textContent="已忽略此项";return;}
    if(fix==="ai"){
      if(panel){panel.style.display="";if(toggle){toggle.textContent="🤖 AI助手 ▲";}}
      if(genBtn){genBtn.click();}
      box.remove();return;
    }
    if(fix==="geo"){
      b.disabled=true;b.textContent="生成中…";
      post("index.php?ai_area=1",{title:val("title"),summary:val("summary"),excerpt:(bodyHtml()||"").slice(0,400)})
        .then(function(r){
          if(!r||!r.ok){throw new Error(r&&r.error?r.error:"AI 未返回建议");}
          var f=field("geo_service_area");
          if(!f){throw new Error("未找到服务地区输入框");}
          f.value=String((r.data&&r.data.area)||"");
          if(f.dispatchEvent){f.dispatchEvent(new Event("input",{bubbles:true}));}
          b.textContent="✓ 已回填，请保存";
        })
        .catch(function(err){
          b.disabled=false;b.textContent="🤖 补全地区";
          notify("补全失败："+(err&&err.message?err.message:err),"warn");
        });
      return;
    }
    if(fix==="body"){
      b.disabled=true;b.textContent="处理中…";
      post("index.php?ai_fixbody=1",{body:bodyHtml()||""})
        .then(function(r){
          if(!r||!r.ok){throw new Error(r&&r.error?r.error:"规范化失败");}
          var h=String((r.data&&r.data.html)||"");
          if(!h){throw new Error("返回内容为空");}
          var ue=window.__miniUE,done=false;
          if(ue&&typeof ue.setContent==="function"){
            try{
              if(!ue.isReady&&typeof ue.ready==="function"){ue.ready(function(){ue.setContent(h);});}
              else{ue.setContent(h);}
              done=true;
            }catch(e){}
          }
          if(!done){var ta=document.getElementById("ue-body");if(ta){ta.value=h;}}
          box.remove();
          notify("正文已按"+(r.data.mode==="ai"?"AI":"系统规则")+"规范化，请重新点击「保存」","ok");
        })
        .catch(function(err){
          b.disabled=false;b.textContent="↻ 重试规范化";
          notify("规范化失败："+(err&&err.message?err.message:err),"warn");
        });
      return;
    }
    if(fix==="adlaw"){
      b.disabled=true;b.textContent="处理中…";
      post("index.php?ai_adlaw=1",{title:val("title"),summary:val("summary"),body:bodyHtml()||""})
        .then(function(r){
          if(!r||!r.ok){throw new Error(r&&r.error?r.error:"合规改写失败");}
          var d=r.data||{},nh=String(d.html||"");
          if(!nh){throw new Error("返回正文为空");}
          var tf=field("title"),sf=field("summary");
          if(tf){tf.value=String(d.title||"");if(tf.dispatchEvent){tf.dispatchEvent(new Event("input",{bubbles:true}));}}
          if(sf){sf.value=String(d.summary||"");if(sf.dispatchEvent){sf.dispatchEvent(new Event("input",{bubbles:true}));}}
          var ue=window.__miniUE,done=false;
          if(ue&&typeof ue.setContent==="function"){
            try{
              if(!ue.isReady&&typeof ue.ready==="function"){ue.ready(function(){ue.setContent(nh);});}
              else{ue.setContent(nh);}
              done=true;
            }catch(e){}
          }
          if(!done){var ta=document.getElementById("ue-body");if(ta){ta.value=nh;}}
          box.remove();
          notify("已按"+(d.mode==="ai"?"AI":"系统规则")+"完成合规改写，请重新点击「保存」","ok");
        })
        .catch(function(err){
          b.disabled=false;b.textContent="↻ 重试合规改写";
          notify("合规改写失败："+(err&&err.message?err.message:err),"warn");
        });
      return;
    }
    if(fix==="alt"){box.remove();window.__miniBatchAlt();return;}
  });
  document.body.appendChild(box);
}
form.addEventListener("submit",function(ev){
  if(bypassCheck){bypassCheck=false;return;}
  var rep=localCheck();
  if(rep.blocks===0&&rep.warns===0){return;} /* rev1 任务4：5 项全 ✓ 时静默保存，不打扰 */
  ev.preventDefault();
  /* 清掉旧版 admin.js 可能残留的遮罩 */
  if(window.miniHideProgress){window.miniHideProgress();}
  else{var __pm=document.getElementById("mini-progress-mask"),__pb=document.getElementById("mini-progress-bar");if(__pm){__pm.remove();}if(__pb){__pb.remove();}}
  showCheckModal(rep);
});
})();
</script>
P1JS;
        // ===== 标签字段 Tom Select：本地 vendor，提交值仍为逗号串，保存逻辑零改动 =====
        echo '<script src="assets/vendor/tom-select/tom-select.complete.min.js?v=2.3.1"></script>';
        echo '<script>window.__miniTagOptions=' . json_encode($tagSuggestions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
        echo <<<'TAGSJS'
<script>
(function(){
  var el=document.getElementById("et-tags");
  if(!el||!window.TomSelect){return;}
  var form=document.getElementById("edit-form");
  function norm(v){return String(v==null?"":v).replace(/[，、；;]+/g,",");}
  function uniq(a){var seen={},out=[];a.forEach(function(v){v=String(v==null?"":v).trim();if(v&&!seen[v]){seen[v]=1;out.push(v);}});return out;}
  var initial=uniq(norm(el.value).split(","));
  el.value=initial.join(",");
  /* 当前文档的标签必须并入 options：Tom Select 会丢弃不在选项列表里的初始值 */
  var seen={},opts=[];
  (window.__miniTagOptions||[]).concat(initial).forEach(function(t){
    t=String(t==null?"":t).trim();if(t&&!seen[t]){seen[t]=1;opts.push({value:t,text:t});}
  });
  var ts=new TomSelect(el,{
    delimiter:",",persist:false,create:true,createOnBlur:true,maxItems:null,
    plugins:["remove_button"],options:opts,items:initial,valueField:"value",labelField:"text",searchField:["text"],
    placeholder:"输入标签后回车添加，或选择已有标签",
    onChange:function(){syncFromTs();}
  });
  function addOptions(arr){arr.forEach(function(v){if(!ts.options[v]){ts.addOption({value:v,text:v});}});}
  function syncFromTs(){
    var raw=ts.getValue(),arr=uniq(norm(raw).split(","));
    if(norm(raw)!==String(raw==null?"":raw)){addOptions(arr);ts.setValue(arr,true);}
    el.value=arr.join(",");
    try{el.dispatchEvent(new Event("input",{bubbles:true}));}catch(e){}
  }
  /* 外部（AI 建议回填 / 重置）改了原 input 时，把值同步回标签视图 */
  window.__miniTagsSync=function(){
    var arr=uniq(norm(el.value).split(","));
    addOptions(arr);ts.setValue(arr,true);el.value=arr.join(",");
    try{el.dispatchEvent(new Event("input",{bubbles:true}));}catch(e){}
  };
  if(form){form.addEventListener("submit",function(){syncFromTs();});}
})();
</script>
TAGSJS;
        footerHtml();
