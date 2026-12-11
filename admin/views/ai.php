<?php
if (!defined('MINI_ADMIN_VIEW_ENTRY')) { http_response_code(403); exit; }
use Mini\AIClient;
use Mini\FileWriter;
use Mini\MarkdownFrontmatter;
        headerHtml('ai');
        $client = AIClient::fromConfig($config);
        $d = drafts();
        $draftCount = count($d);
        if ($client->usingProxy()) {
            echo '<div class="flex items-start justify-between gap-3 mb-5 px-4 py-3 rounded-lg text-sm bg-blue-50 border border-blue-200 text-blue-700">'
                . '<div class="flex items-start gap-2"><span>当前用平台 AI 额度。' . e(\Mini\Ai\AiQuota::summary($client->quota())) . '，不够用可以升级套餐。</span></div>'
                . '</div>';
        } elseif (!$client->available()) {
            echo '<div class="flex items-start justify-between gap-3 mb-5 px-4 py-3 rounded-lg text-sm bg-red-50 border border-red-200 text-red-700">'
                . '<div class="flex items-start gap-2"><span class="font-bold">✕</span><span>AI 还没配。到设置里填 api_url、api_key、model，再把开关打开。不配也能手动建站。</span></div>'
                . '<a href="index.php?a=settings&amp;tab=ai" class="shrink-0"><button type="button" class="bg-red-600 hover:bg-red-700 text-white text-xs font-semibold rounded-lg px-3 py-1.5">去配置 AI →</button></a>'
                . '</div>';
        }
        // 生成结果与差异预览分标签展示
        echo '<div class="bg-white rounded-xl border border-slate-200 p-2 mb-5 shadow-sm">'
            . '<div id="miniAiTabs" class="flex flex-wrap gap-1">';
        $aiTabs = [
            'generate' => '📝 批量生成',
            'geo'      => '🗺️ GEO 优化',
            'drafts'   => '🔍 差异预览' . ($draftCount ? ' <span class="inline-block ml-1 px-1.5 py-0.5 rounded-full text-xs bg-amber-100 text-amber-700">' . $draftCount . '</span>' : ''),
        ];
        foreach ($aiTabs as $aiTabKey => $aiTabLabel) {
            echo '<button type="button" data-tab="' . $aiTabKey . '" class="mini-ai-tab-btn px-3 py-2 rounded-lg text-sm text-slate-500 hover:bg-slate-50">' . $aiTabLabel . '</button>';
        }
        echo '</div></div>';
        echo '<div class="mini-ai-panel" data-panel="generate">';
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-3 pl-3 border-l-4 border-blue-600">当前站点信息</h2>'
            . '<p class="text-sm text-slate-600 m-0">公司：' . e($site['company']['name'] ?: '未填写')
            . ' · 行业：' . e($site['company']['industry'] ?: '未填写') . ' · 服务商：' . e($aiCfg['provider'] ?: '未配置') . '</p></div>';
        echo '<form method="post"><input type="hidden" name="do" value="ai_generate">';
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm overflow-x-auto">'
            . '<h2 class="text-sm font-semibold text-slate-800 mb-4 pl-3 border-l-4 border-blue-600">批量生成（人工确认后才会写入）</h2>'
            . '<table class="w-full text-sm"><thead><tr class="bg-slate-50 text-slate-500">'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200"><label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" id="aiCheckAll" class="w-4 h-4 accent-blue-600"> 全选</label></th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">标题</th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">类型</th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">状态</th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">操作</th></tr></thead><tbody>';
        $flags = manualFlags(); $d = drafts();
        foreach ($index as $en) {
            $manual = !empty($flags[$en['file']]);
            $draft = isset($d[$en['file']]) ? (isset($d[$en['file']]['error']) ? '生成失败' : '待确认') : '—';
            echo '<tr class="hover:bg-slate-50"><td class="px-4 py-2.5 border-b border-slate-100"><input type="checkbox" name="targets[]" value="' . e($en['file']) . '" class="w-4 h-4 accent-blue-600"></td>'
                . '<td class="px-4 py-2.5 border-b border-slate-100">' . e($en['title']) . '</td>'
                . '<td class="px-4 py-2.5 border-b border-slate-100">' . e(typeName($en['type'])) . '</td>'
                . '<td class="px-4 py-2.5 border-b border-slate-100">'
                . ($manual
                    ? '<span class="inline-block px-2 py-0.5 rounded-full text-xs bg-amber-100 text-amber-700">已确认/手动编辑</span>'
                    : '<span class="inline-block px-2 py-0.5 rounded-full text-xs bg-blue-100 text-blue-700">可生成</span>')
                . ' <span class="inline-block px-2 py-0.5 rounded-full text-xs bg-emerald-100 text-emerald-700">' . $draft . '</span>'
                . '</td>'
                . '<td class="px-4 py-2.5 border-b border-slate-100"><button type="submit" name="single_target" value="' . e($en['file']) . '"' . (!$client->available() ? ' disabled' : '') . ' class="' . bc('sm') . '" title="仅生成这一条（自动忽略跳过保护），结果仍需人工采纳">✦ 生成</button></td>'
                . '</tr>';
        }
        echo '</tbody></table><div class="flex flex-wrap items-center gap-4 mt-4">'
            . '<button type="button" id="aiBatchRun" class="' . bc() . '">✦ 生成所选</button>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" name="force" value="1" class="w-4 h-4 accent-blue-600"> 强制重新生成（忽略跳过保护）</label>'
            . '<button type="button" data-ai-goto="drafts" class="' . bc('sm-ghost') . '">🔍 查看草稿（' . $draftCount . '）</button>'
            . '</div>'
            . '<div id="aiBatchProgress" class="hidden mt-4 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">'
            . '<div id="aiBatchText">准备生成…</div>'
            . '<div class="mt-2 h-2 w-full rounded bg-blue-100 overflow-hidden"><div id="aiBatchBar" class="h-2 rounded bg-blue-600" style="width:0%"></div></div>'
            . '</div></div></form>'
            . '<p class="text-xs text-slate-400 mt-3 mb-0">💡 生成按小批依次进行，进度会实时显示；AI 草稿不会直接上线，需逐条采纳或放弃。</p>'
            . '</div>'; // panel generate 结束
        echo '<div class="mini-ai-panel" data-panel="geo" style="display:none">';
        // ===== GEO 专项优化区块（v1.1，独立区块）=====
        $gh = geoHealth($site);
        $missingTxt = $gh['issues'] ? implode('、', array_slice($gh['issues'], 0, 3)) : '信息较完整';
        echo '<div class="bg-blue-50/50 rounded-xl border border-blue-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-3">🗺️ GEO 专项优化</h2>'
            . '<p class="text-xs text-slate-500 mb-3">当前状态：' . e($missingTxt) . ' · 建议补全以提升本地可见性</p>'
            . '<form method="post"><input type="hidden" name="do" value="ai_geo_suggest">'
            . '<div class="grid grid-cols-2 md:grid-cols-3 gap-2 mb-4 text-sm">';
        $geoOpts = [
            'contact'=>'补全联系信息', 'service_area'=>'细化服务地区', 'llms'=>'优化 llms.txt 描述',
            'jsonld'=>'增强 JSON-LD 结构', 'keywords'=>'生成地区关键词', 'region_tag'=>'统一页面地区标签',
        ];
        foreach ($geoOpts as $k => $label) {
            echo '<label class="flex items-center gap-2 text-slate-700"><input type="checkbox" name="geo_opts[]" value="' . $k . '" checked class="w-4 h-4 accent-blue-600"> ' . $label . '</label>';
        }
        echo '</div>'
            . '<button class="' . bc() . '">🤖 AI 优化 GEO 信息</button>'
            . '<p class="text-xs text-slate-400 mt-2">预览差异后人工采纳，不会自动覆盖现有信息</p></form>';
        // GEO 建议草稿预览
        $gd = geoDraft();
        if ($gd) {
            echo '<div class="mt-4 pt-4 border-t border-blue-200">'
                . '<div class="flex items-center justify-between mb-2"><b class="text-sm">' . e($gd['time'] ?? '') . ' 的 GEO 建议</b>';
            if (!empty($gd['error'])) {
                echo '<span class="text-xs text-red-600">' . e($gd['error']) . '</span>';
            } else {
                echo '<form method="post" class="m-0"><input type="hidden" name="do" value="ai_geo_accept"><button class="' . bc('sm-ok') . '">✓ 采纳并写入</button></form>';
            }
            echo '</div>';
            if (!empty($gd['data']['llms_updated'])) {
                echo '<div class="text-xs text-slate-600 mb-2"><b>llms.txt 描述建议：</b><div class="bg-white rounded p-2 mt-1">' . e($gd['data']['llms_updated']) . '</div></div>';
            }
            if (!empty($gd['data']['site'])) {
                echo '<div class="text-xs text-slate-600 mb-2"><b>全局字段建议：</b>'
                    . e(json_encode($gd['data']['site'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</div>';
            }
            if (!empty($gd['data']['pages'])) {
                echo '<div class="text-xs text-slate-600 mb-2"><b>页面字段建议（' . count($gd['data']['pages']) . ' 页）：</b><div class="bg-white rounded p-2 mt-1 max-h-48 overflow-auto">';
                foreach ($gd['data']['pages'] as $pu) {
                    echo '<div class="mb-1">· ' . e($pu['slug'] ?? '') . ' → ' . e(json_encode($pu['updates'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</div>';
                }
                echo '</div></div>';
            }
            if (!empty($gd['notes'])) {
                echo '<div class="text-xs text-amber-600">⚠ ' . e(implode('；', (array) $gd['notes'])) . '</div>';
            }
            echo '<form method="post" class="mt-3 m-0"><input type="hidden" name="do" value="geo_draft_clear"><button class="' . bc('sm-ghost') . '">放弃建议</button></form></div>';
        }
        echo '</div>'; // GEO 卡片结束
        echo '</div>'; // panel geo 结束
        echo '<div class="mini-ai-panel" data-panel="drafts" style="display:none">';
        // 差异预览
        if ($d) {
            echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">'
                . '<div class="flex items-center justify-between gap-3 mb-4">'
                . '<h2 class="text-sm font-semibold text-slate-800 pl-3 border-l-4 border-blue-600">差异预览（采纳后写入 .md）</h2>'
                . '<form method="post" class="m-0" onsubmit="return confirm(\'确认一键采纳全部草稿并写入内容文件？\');">'
                . '<input type="hidden" name="do" value="ai_accept_all">'
                . '<button class="' . bc('sm-ok') . '">✓ 一键采纳全部（' . count($d) . '）</button></form>'
                . '</div>';
            foreach ($d as $file=>$dr) {
                echo '<div class="mb-5"><div class="flex items-center justify-between gap-3 mb-2"><strong class="text-sm">' . e($file) . '</strong>';
                if (isset($dr['error'])) {
                    echo '<span class="inline-block px-2 py-0.5 rounded-full text-xs bg-amber-100 text-amber-700">失败：' . e($dr['error']) . '</span>';
                } else {
                    $old = MarkdownFrontmatter::parse(FileWriter::read('content', $file));
                    echo '<span class="flex items-center gap-2">'
                        . '<form method="post" class="m-0"><input type="hidden" name="do" value="ai_accept"><input type="hidden" name="file" value="' . e($file) . '"><button class="' . bc('sm-ok') . '">采纳</button></form>'
                        . '<form method="post" class="m-0"><input type="hidden" name="do" value="ai_reject"><input type="hidden" name="file" value="' . e($file) . '"><button class="' . bc('sm-ghost') . '">放弃</button></form>'
                        . '</span></div>'
                        . '<div class="grid grid-cols-1 md:grid-cols-2 gap-3">'
                        . '<div class="border border-slate-200 rounded-lg p-3 max-h-72 overflow-auto whitespace-pre-wrap text-xs"><b class="text-slate-700">当前内容</b><br>' . e(mb_substr($old['body'],0,800)) . '</div>'
                        . '<div class="border border-blue-200 rounded-lg p-3 max-h-72 overflow-auto whitespace-pre-wrap text-xs bg-blue-50/40"><b class="text-blue-700">AI 草稿</b><br>' . e(mb_substr($dr['body'],0,800)) . '</div></div>';
                }
                echo '</div>';
            }
            echo '</div>';
        } else {
            echo '<div class="bg-white rounded-xl border border-slate-200 p-8 shadow-sm text-center">'
                . '<div class="text-3xl mb-3">🔍</div>'
                . '<p class="text-sm text-slate-600 m-0 mb-2">暂无待确认的 AI 草稿</p>'
                . '<p class="text-xs text-slate-400 mb-4">在「📝 批量生成」勾选页面并点击「✦ 生成所选」，结果会自动切换到本标签，无需向下滚动。</p>'
                . '<button type="button" data-ai-goto="generate" class="' . bc('ghost') . '">← 返回批量生成</button></div>';
        }
        echo '</div>'; // panel drafts 结束
        echo <<<'AITABSJS'
<script>
(function(){
"use strict";
var nav=document.getElementById("miniAiTabs");
var btns=nav?nav.querySelectorAll("button[data-tab]"):[];
var panels=document.querySelectorAll(".mini-ai-panel");
if(!nav||!btns.length||!panels.length){return;}
function show(name,sync){
  panels.forEach(function(p){p.style.display=(p.getAttribute("data-panel")===name)?"":"none";});
  btns.forEach(function(b){
    var on=b.getAttribute("data-tab")===name;
    b.className=on?"mini-ai-tab-btn px-3 py-2 rounded-lg text-sm bg-blue-600 text-white shadow-sm":"mini-ai-tab-btn px-3 py-2 rounded-lg text-sm text-slate-500 hover:bg-slate-50";
  });
  try{sessionStorage.setItem("miniAiTab",name);}catch(e){}
  if(sync){try{
    var u=new URL(location.href);
    u.searchParams.set("tab",name);
    u.searchParams.delete("ok");u.searchParams.delete("err");u.searchParams.delete("n");u.searchParams.delete("s");
    history.replaceState(null,"",u.toString());
  }catch(e){}}
}
btns.forEach(function(b){b.addEventListener("click",function(){show(b.getAttribute("data-tab"),true);});});
var q={ok:"",tab:"",err:""};
try{var s=new URL(location.href).searchParams;q.ok=s.get("ok")||"";q.tab=s.get("tab")||"";q.err=s.get("err")||"";}catch(e){}
var last=q.tab||"";
if(!last&&(q.ok==="gen"||q.ok==="accept"||q.ok==="reject"||q.err==="accept")){last="drafts";}
if(!last&&(q.ok==="geo_suggest"||q.ok==="geo_accept"||q.ok==="geo_reject"||q.err==="geo_accept")){last="geo";}
if(!last){try{last=sessionStorage.getItem("miniAiTab")||"generate";}catch(e){last="generate";}}
var ok=false;btns.forEach(function(b){if(b.getAttribute("data-tab")===last){ok=true;}});
if(!ok){last="generate";}
show(last,false);
document.querySelectorAll("[data-ai-goto]").forEach(function(b){
  b.addEventListener("click",function(){
    show(b.getAttribute("data-ai-goto"),true);
    if(nav.scrollIntoView){nav.scrollIntoView({behavior:"smooth",block:"start"});}
  });
});
var all=document.getElementById("aiCheckAll");
if(all){
  var boxes=document.querySelectorAll('input[name="targets[]"]');
  all.addEventListener("change",function(){boxes.forEach(function(b){b.checked=all.checked;});});
  boxes.forEach(function(b){b.addEventListener("change",function(){
    var on=true;boxes.forEach(function(x){if(!x.checked){on=false;}});all.checked=on;
  });});
}
// 分批生成：每批 2 条，逐批请求，避免单次请求超时
var batchBtn=document.getElementById("aiBatchRun");
if(batchBtn){
  var form=batchBtn.form;
  var progWrap=document.getElementById("aiBatchProgress");
  var progText=document.getElementById("aiBatchText");
  var progBar=document.getElementById("aiBatchBar");
  batchBtn.addEventListener("click",function(){
    var picked=[];
    form.querySelectorAll('input[name="targets[]"]:checked').forEach(function(b){picked.push(b.value);});
    if(!picked.length){alert("请先勾选要生成的页面");return;}
    var forceEl=form.querySelector('input[name="force"]');
    var force=forceEl&&forceEl.checked?"1":"";
    var batchSize=1, i=0, gen=0, skip=0, fail=0;
    batchBtn.disabled=true;
    progWrap.classList.remove("hidden");
    function run(){
      if(i>=picked.length){
        progText.textContent="生成完成：成功 "+gen+" 条，跳过 "+skip+" 条，失败 "+fail+" 条。正在打开草稿…";
        progBar.style.width="100%";
        show("drafts",true);
        location.href="index.php?a=ai&ok=gen&n="+gen+"&s="+skip+"&tab=drafts";
        return;
      }
      var batch=picked.slice(i,i+batchSize);
      progText.textContent="正在生成第 "+(i+1)+"-"+Math.min(i+batch.length,picked.length)+" 条，共 "+picked.length+" 条…";
      progBar.style.width=Math.round(i/picked.length*100)+"%";
      var fd=new FormData();
      fd.append("do","ai_generate");
      fd.append("format","json");
      if(force)fd.append("force","1");
      batch.forEach(function(v){fd.append("targets[]",v);});
      fetch("index.php",{method:"POST",body:fd,credentials:"same-origin",cache:"no-store"})
        .then(function(r){return r.json();})
        .then(function(d){
          if(!d.ok){fail+=batch.length;}
          else{gen+=(d.generated||0);skip+=(d.skipped||0);fail+=(d.errors||0);}
          i+=batch.length;
          run();
        })
        .catch(function(){
          fail+=batch.length;i+=batch.length;run();
        });
    }
    run();
  });
}
})();
</script>
AITABSJS;
        footerHtml();
