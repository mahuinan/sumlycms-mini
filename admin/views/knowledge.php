<?php
if (!defined('MINI_ADMIN_VIEW_ENTRY')) { http_response_code(403); exit; }
use Mini\AIClient;
use Mini\FileWriter;
use Mini\GeoAudit;
use Mini\Knowledge;
        headerHtml('geofaq'); // 复用导航高亮
        $__types = Knowledge::types();
        $__type = (string) ($_GET['type'] ?? 'company');
        if (!in_array($__type, $__types, true)) { $__type = 'company'; }
        $__meta = Knowledge::typeMeta($__type);
        $__list = Knowledge::entities($__type);
        $__editId = (string) ($_GET['edit'] ?? '');
        $__editing = $__editId !== '' ? Knowledge::get($__type, $__editId) : null;
        $__st = Knowledge::stats();

        // 反馈
        $__ok = (string) ($_GET['ok'] ?? '');
        $__err = (string) ($_GET['err'] ?? '');
        $__okMsgs = ['saved'=>'实体已保存（待审核的实体不会进入 GEO 输出）', 'status'=>'审核状态已更新',
                     'deleted'=>'实体已删除', 'diagnosed'=>'知识诊断完成',
                     'adopted'=>'已采纳为草稿实体（状态=待审核，请核对后再通过）'];
        if ($__ok !== '' && isset($__okMsgs[$__ok])) {
            echo '<div class="bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 rounded-lg mb-5 text-sm">✓ ' . e($__okMsgs[$__ok]) . '</div>';
        }
        if ($__err === 'confirm') {
            echo '<div class="bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-lg mb-5 text-sm">✗ 删除需确认，请勾选确认框后重试</div>';
        }

        echo '<div class="flex items-center justify-between mb-5 flex-wrap gap-3">'
            . '<div><h2 class="text-base font-semibold text-slate-800 m-0">🧠 GEO 企业知识库</h2>'
            . '<p class="text-xs text-slate-500 mt-1 mb-0">结构化事实层 · 仅「已通过」实体进入 llms.txt / ai-context.json · 所有新增须人工核对</p></div>'
            . '<div class="flex gap-2 flex-wrap">'
            . '<form method="post" class="m-0"><button name="do" value="kb_diagnose" class="' . bc('sm-ghost') . '">🔍 一键诊断</button></form>'
            . '<a href="index.php?knowledge_export=1"><button class="' . bc('sm-ghost') . '">⬇ 导出JSON</button></a>'
            . '<a href="index.php?a=dashboard"><button class="' . bc('sm-ghost') . '">返回控制台</button></a>'
            . '</div></div>';

        // AI 从内容提取结构化知识草稿
        $__aiOn = AIClient::fromConfig($config)->available();
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<div class="flex items-center justify-between mb-3 flex-wrap gap-2">'
            . '<h3 class="text-sm font-semibold text-slate-800 m-0 pl-3 border-l-4 border-amber-500">✦ AI 知识提取（草稿）</h3>'
            . '<span class="text-xs text-slate-400">从已有内容抽取结构化事实，人工核对后以「待审核」入库</span></div>';
        if (!$__aiOn) {
            echo '<div class="flex items-center justify-between gap-3 mb-3 px-4 py-3 rounded-lg text-sm bg-amber-50 border border-amber-200 text-amber-800">'
                . '<span>AI 还没配，知识提取用不了。手动加实体不受影响。</span>'
                . '<a href="index.php?a=settings&amp;tab=ai" class="shrink-0"><button type="button" class="bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold rounded-lg px-3 py-1.5">去配置 AI →</button></a>'
                . '</div>';
        } else {
            echo '<div class="flex flex-wrap items-center gap-2 mb-3">'
                . '<select id="kbx-file" class="' . ic() . ' text-sm" style="width:auto;min-width:260px">';
            foreach ($index as $en) {
                $__f = (string) ($en['file'] ?? '');
                if ($__f === '') { continue; }
                echo '<option value="' . e($__f) . '">' . e((string) ($en['title'] ?? $__f)) . '</option>';
            }
            echo '</select>'
                . '<button type="button" id="kbx-run" class="' . bc('sm') . '">✦ 提取草稿</button>'
                . '<span id="kbx-msg" class="text-xs text-slate-500"></span>'
                . '</div>'
                . '<div id="kbx-result"></div>'
                . '<script>(function(){'
                . 'var run=document.getElementById("kbx-run"),sel=document.getElementById("kbx-file"),'
                . 'box=document.getElementById("kbx-result"),msg=document.getElementById("kbx-msg");'
                . 'if(!run)return;'
                . 'function esc(s){var d=document.createElement("div");d.textContent=(s==null?"":String(s));return d.innerHTML;}'
                . 'function render(d){var es=(d.draft&&d.draft.entities)||[],h="";'
                . 'if(!es.length){box.innerHTML="<p class=\'text-xs text-slate-400 m-0\'>未从该内容中提取到可核实的结构化事实。</p>";return;}'
                . 'h+="<table class=\'w-full text-xs\'><thead><tr class=\'text-left text-slate-400 border-b border-slate-100\'>'
                . '<th class=\'py-1.5 pr-2\'>类型</th><th class=\'py-1.5 pr-2\'>名称</th><th class=\'py-1.5 pr-2\'>字段</th><th class=\'py-1.5\'></th></tr></thead><tbody>";'
                . 'for(var i=0;i<es.length;i++){var e=es[i],fs=[];for(var k in e.fields){if(Object.prototype.hasOwnProperty.call(e.fields,k))fs.push(k+":"+e.fields[k]);}'
                . 'h+="<tr class=\'border-b border-slate-50 align-top\'><td class=\'py-1.5 pr-2 text-slate-500\'>"+esc(e.type)+"</td>'
                . '<td class=\'py-1.5 pr-2\'>"+esc(e.name)+"</td><td class=\'py-1.5 pr-2 text-slate-500\'>"+esc(fs.join(" · "))+"</td>'
                . '<td class=\'py-1.5\'><form method=\'post\' class=\'m-0\'><input type=\'hidden\' name=\'do\' value=\'kb_adopt\'><input type=\'hidden\' name=\'idx\' value=\'"+i+"\'>'
                . '<button class=\'' . bc('sm-ghost') . '\'>采纳</button></form></td></tr>";}'
                . 'h+="</tbody></table>";box.innerHTML=h;}'
                . 'run.addEventListener("click",function(){var f=sel.value;if(!f){msg.textContent="请先选择内容";return;}'
                . 'run.disabled=true;msg.textContent="AI 正在提取…";box.innerHTML="";'
                . 'var fd=new FormData();fd.append("file",f);'
                . 'fetch("index.php?ai_kb_extract=1",{method:"POST",body:fd,credentials:"same-origin"})'
                . '.then(function(r){return r.json();}).then(function(d){'
                . 'if(!d||!d.ok){throw new Error((d&&d.error)||"提取失败");}'
                . 'render(d);msg.textContent="已提取 "+(d.draft.count||0)+" 条草稿（未入库）";'
                . '}).catch(function(err){msg.innerHTML="<span class=\'text-red-500\'>"+esc(err&&err.message?err.message:err)+"</span>";'
                . '}).then(function(){run.disabled=false;});});})();</script>';
        }
        echo '</div>';

        // 类型 Tab
        echo '<div class="flex flex-wrap gap-2 mb-5">';
        foreach ($__types as $t) {
            $__tm = Knowledge::typeMeta($t);
            $__active = $t === $__type;
            echo '<a href="index.php?a=knowledge&type=' . urlencode($t) . '"><button class="' . ($__active ? bc('sm') : bc('sm-ghost')) . '">'
                . e($__tm['label']) . ' <span class="opacity-60">' . (int) ($__st[$t]['total'] ?? 0) . '</span></button></a>';
        }
        echo '</div>';

        // 诊断报告摘要（若有）
        $__diag = json_decode(FileWriter::read('temp', 'geo_knowledge_report.json'), true);
        if (is_array($__diag)) {
            $__dIssues = $__diag['issues'] ?? [];
            echo '<div class="bg-white rounded-xl border border-violet-200 p-5 mb-5 shadow-sm">'
                . '<div class="flex items-center justify-between mb-2 flex-wrap gap-2">'
                . '<span class="font-semibold text-slate-800 text-sm">🩺 知识诊断报告</span>'
                . '<span class="text-xs text-slate-400">' . e((string) ($__diag['generated_at'] ?? '')) . ' · 评分 <b class="text-violet-600">' . (int) ($__diag['score'] ?? 0) . '/100</b></span></div>'
                . '<div class="text-xs text-amber-700 bg-amber-50 rounded-lg px-3 py-2 mb-3">' . e((string) ($__diag['disclaimer'] ?? GeoAudit::DISCLAIMER)) . '</div>';
            if ($__dIssues) {
                echo '<div class="overflow-x-auto"><table class="w-full text-xs"><thead><tr class="text-left text-slate-400 border-b border-slate-100">'
                    . '<th class="py-1.5 pr-2">级别</th><th class="py-1.5 pr-2">类别</th><th class="py-1.5 pr-2">字段</th>'
                    . '<th class="py-1.5 pr-2">原因</th><th class="py-1.5">建议</th></tr></thead><tbody>';
                foreach (array_slice($__dIssues, 0, 30) as $is) {
                    $__sev = (string) ($is['severity'] ?? 'info');
                    $__ico = $__sev === 'error' ? '❌' : ($__sev === 'warn' ? '⚠️' : 'ℹ️');
                    echo '<tr class="border-b border-slate-50 align-top">'
                        . '<td class="py-1.5 pr-2">' . $__ico . '</td>'
                        . '<td class="py-1.5 pr-2 text-slate-500">' . e((string) ($is['category'] ?? '')) . '</td>'
                        . '<td class="py-1.5 pr-2 text-slate-600">' . e((string) ($is['field'] ?? '')) . '</td>'
                        . '<td class="py-1.5 pr-2 text-slate-600">' . e((string) ($is['reason'] ?? '')) . '</td>'
                        . '<td class="py-1.5 text-slate-500">' . e((string) ($is['suggest'] ?? '')) . '</td></tr>';
                }
                echo '</tbody></table></div>';
                if (count($__dIssues) > 30) {
                    echo '<div class="text-xs text-slate-400 mt-2">仅显示前 30 条，完整清单请导出 JSON。</div>';
                }
            } else {
                echo '<div class="text-xs text-emerald-600">✓ 未发现缺口</div>';
            }
            echo '</div>';
        }

        // 编辑/新增表单
        $__f = is_array($__editing) ? $__editing : ['id'=>'', 'name'=>'', 'status'=>Knowledge::STATUS_PENDING, 'source'=>'manual', 'fields'=>[]];
        $__ff = is_array($__f['fields'] ?? null) ? $__f['fields'] : [];
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h3 class="text-sm font-semibold text-slate-800 m-0 mb-4 pl-3 border-l-4 border-blue-600">'
            . ($__editing ? '编辑实体' : '新增「' . e($__meta['label']) . '」实体') . '</h3>'
            . '<form method="post" class="space-y-3">'
            . '<input type="hidden" name="do" value="kb_save">'
            . '<input type="hidden" name="type" value="' . e($__type) . '">'
            . '<input type="hidden" name="id" value="' . e((string) ($__f['id'] ?? '')) . '">'
            . '<div class="grid grid-cols-1 md:grid-cols-3 gap-3">'
            . '<div><label class="block text-xs text-slate-500 mb-1">名称 *</label>'
            . '<input name="name" value="' . e((string) ($__f['name'] ?? '')) . '" class="' . ic() . '" placeholder="实体名称（必填）"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1">来源</label>'
            . '<select name="source" class="' . ic() . '">'
            . '<option value="manual"' . (($__f['source'] ?? '') === 'manual' ? ' selected' : '') . '>人工录入</option>'
            . '<option value="import"' . (($__f['source'] ?? '') === 'import' ? ' selected' : '') . '>迁移导入</option>'
            . '<option value="ai"' . (($__f['source'] ?? '') === 'ai' ? ' selected' : '') . '>AI 草稿（须复核）</option>'
            . '</select></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1">审核状态</label>'
            . '<select name="status" class="' . ic() . '">'
            . '<option value="pending"' . (($__f['status'] ?? '') === Knowledge::STATUS_PENDING ? ' selected' : '') . '>待审核（不输出）</option>'
            . '<option value="approved"' . (($__f['status'] ?? '') === Knowledge::STATUS_APPROVED ? ' selected' : '') . '>已通过（进 GEO 输出）</option>'
            . '</select></div></div>'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-3">';
        foreach (($__meta['fields'] ?? []) as $kf) {
            echo '<div><label class="block text-xs text-slate-500 mb-1">' . e($kf) . '</label>'
                . '<input name="fields[' . e($kf) . ']" value="' . e((string) ($__ff[$kf] ?? '')) . '" class="' . ic() . '" placeholder="' . e($kf) . '"></div>';
        }
        echo '</div><div class="flex gap-2">'
            . '<button type="submit" class="' . bc('') . '">' . ($__editing ? '💾 保存修改' : '➕ 添加实体') . '</button>'
            . ($__editing ? '<a href="index.php?a=knowledge&type=' . urlencode($__type) . '"><button type="button" class="' . bc('sm-ghost') . '">取消编辑</button></a>' : '')
            . '</div></form></div>';
        // 注：关系 relations 为配置驱动的高级字段，界面不暴露（避免误操作）；如需可被 AI 草稿或迁移写入。

        // 实体列表
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">'
            . '<h3 class="text-sm font-semibold text-slate-800 m-0 mb-4 pl-3 border-l-4 border-blue-600">'
            . e($__meta['label']) . '实体（' . count($__list) . '）</h3>';
        if (!$__list) {
            echo '<div class="text-xs text-slate-400">暂无实体，可在上方表单新增。</div>';
        } else {
            echo '<div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left text-slate-400 text-xs border-b border-slate-100">'
                . '<th class="py-2 pr-3">名称</th><th class="py-2 pr-3">状态</th><th class="py-2 pr-3">来源</th>'
                . '<th class="py-2 pr-3">字段</th><th class="py-2">操作</th></tr></thead><tbody>';
            foreach ($__list as $en) {
                if (!is_array($en)) { continue; }
                $__ei = (string) ($en['id'] ?? '');
                $__appr = ($en['status'] ?? '') === Knowledge::STATUS_APPROVED;
                $__src = (string) ($en['source'] ?? 'manual');
                $__efs = is_array($en['fields'] ?? null) ? $en['fields'] : [];
                $__fieldTxt = [];
                foreach ($__efs as $fk => $fv) { if (trim((string) $fv) !== '') { $__fieldTxt[] = $fk . '=' . $fv; } }
                echo '<tr class="border-b border-slate-50 align-top">'
                    . '<td class="py-2 pr-3 font-medium text-slate-700">' . e((string) ($en['name'] ?? ''))
                    . '<div class="text-slate-300 text-xs">' . e($__ei) . '</div></td>'
                    . '<td class="py-2 pr-3">' . ($__appr
                        ? '<span class="text-emerald-600 text-xs">✓ 已通过</span>'
                        : '<span class="text-amber-600 text-xs">◷ 待审核</span>') . '</td>'
                    . '<td class="py-2 pr-3 text-xs text-slate-500">' . e($__src) . '</td>'
                    . '<td class="py-2 pr-3 text-xs text-slate-500">' . e(implode(' · ', array_slice($__fieldTxt, 0, 4))) . '</td>'
                    . '<td class="py-2 text-xs whitespace-nowrap">'
                    . '<a href="index.php?a=knowledge&type=' . urlencode($__type) . '&edit=' . urlencode($__ei) . '" class="text-blue-600 hover:underline">编辑</a>';
                if ($__appr) {
                    echo ' · <form method="post" class="inline m-0"><input type="hidden" name="do" value="kb_status">'
                        . '<input type="hidden" name="type" value="' . e($__type) . '"><input type="hidden" name="id" value="' . e($__ei) . '">'
                        . '<input type="hidden" name="status" value="pending">'
                        . '<button type="submit" class="text-amber-600 hover:underline bg-transparent border-0 p-0 cursor-pointer text-xs">转待审</button></form>';
                } else {
                    echo ' · <form method="post" class="inline m-0"><input type="hidden" name="do" value="kb_status">'
                        . '<input type="hidden" name="type" value="' . e($__type) . '"><input type="hidden" name="id" value="' . e($__ei) . '">'
                        . '<input type="hidden" name="status" value="approved">'
                        . '<button type="submit" class="text-emerald-600 hover:underline bg-transparent border-0 p-0 cursor-pointer text-xs">通过</button></form>';
                }
                echo ' · <form method="post" class="inline m-0" onsubmit="return confirm(\'确认删除该实体？此操作不可撤销。\');">'
                    . '<input type="hidden" name="do" value="kb_delete">'
                    . '<input type="hidden" name="type" value="' . e($__type) . '">'
                    . '<input type="hidden" name="id" value="' . e($__ei) . '">'
                    . '<input type="hidden" name="confirm" value="' . e($__ei) . '">'
                    . '<button type="submit" class="text-red-500 hover:underline bg-transparent border-0 p-0 cursor-pointer text-xs">删除</button></form>'
                    . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
        footerHtml();
