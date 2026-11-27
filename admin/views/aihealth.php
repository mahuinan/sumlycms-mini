<?php
if (!defined('MINI_ADMIN_VIEW_ENTRY')) { http_response_code(403); exit; }
        headerHtml('aihealth');
        if (!$__ahAiOn) {
            echo '<div class="flex items-center justify-between gap-3 mb-5 px-4 py-3 rounded-lg text-sm bg-amber-50 border border-amber-200 text-amber-800">'
                . '<span>AI 还没配，自动修复用不了。体检和规则建议照常。</span>'
                . '<a href="index.php?a=settings&amp;tab=ai" class="shrink-0"><button type="button" class="bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold rounded-lg px-3 py-1.5">去配置 AI →</button></a>'
                . '</div>';
        }
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">'
            . '<div class="flex items-center justify-between mb-2">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 pl-3 border-l-4 border-blue-600">🧭 AI 收录体检报告</h2>'
            . '<div class="flex gap-2 flex-wrap">'
            . ($__ahAiOn ? '<button type="button" id="btnAhFixAll" class="' . bc('sm') . '" title="为内容一致性里可修复的问题生成 AI 建议">✍ AI 自动修复</button>' : '')
            . '<a href="index.php?aihealth_export=1"><button class="' . bc('sm-ghost') . '">导出 JSON</button></a></div></div>'
            . ($__ahOk === 'fix_adopted' ? '<div class="bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-2 rounded-lg mb-3 text-xs">✓ 已采纳修复建议并写回内容，索引与评分已更新</div>' : '')
            . ($__ahOk === 'fix_bad' ? '<div class="bg-red-50 border border-red-200 text-red-700 px-4 py-2 rounded-lg mb-3 text-xs">✗ 采纳失败：草稿无效或文件不存在，请重新生成建议</div>' : '')
            . '<div class="text-xs text-slate-500 mb-3">生成时间：' . e($__ahReport['generated_at'] ?? '') . ' · 站点：' . e($__ahReport['site'] ?? '') . '</div>'
            . '<div class="flex flex-wrap gap-3 mb-3 text-xs">'
            . '<span class="px-3 py-1.5 rounded-lg bg-blue-50 text-blue-700 font-bold">综合 ' . (int) ($__ahSum['score'] ?? 0) . '/100</span>'
            . '<span class="px-3 py-1.5 rounded-lg bg-emerald-50 text-emerald-700">✓ 正常 ' . (int) ($__ahSum['pass'] ?? 0) . '</span>'
            . '<span class="px-3 py-1.5 rounded-lg bg-amber-50 text-amber-700">⚠ 建议 ' . (int) ($__ahSum['warn'] ?? 0) . '</span>'
            . '<span class="px-3 py-1.5 rounded-lg bg-red-50 text-red-700">✗ 异常 ' . (int) ($__ahSum['error'] ?? 0) . '</span>'
            . '<span class="px-3 py-1.5 rounded-lg bg-slate-50 text-slate-600">共 ' . (int) ($__ahSum['total'] ?? 0) . ' 项检查</span></div>'
            . '<div class="text-[11px] text-slate-400 mb-5">' . e($__ahReport['disclaimer'] ?? '') . '</div>';
        // 草稿按 category+file 建索引，行内就地展示
        $__ahDraftByKey = [];
        if ($__ahFix && !empty($__ahFix['items'])) {
            foreach ($__ahFix['items'] as $__di => $__dit) {
                $__k = (string) ($__dit['category'] ?? '') . '|' . (string) ($__dit['file'] ?? '');
                if ($__k !== '') { $__ahDraftByKey[$__k] = ['idx' => $__di] + $__dit; }
            }
        }
        $__ahFixable = ['薄弱页面' => 1, '重复标题' => 1, '相似摘要' => 1];
        $__ahDiffText = static function (string $t): string {
            $t = preg_replace('/<\s*\/?\s*(p|div|h[1-6]|li|ul|ol|br|tr|section|article|blockquote)\b[^>]*>/i', "\n", $t) ?? $t;
            $t = strip_tags($t);
            $t = html_entity_decode($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $t = preg_replace('/\n{3,}/', "\n\n", $t) ?? $t;
            return trim($t);
        };
        foreach (($__ahReport['sections'] ?? []) as $__sec) {
            $__isCons = (($__sec['label'] ?? '') === '内容一致性');
            echo '<div class="mb-6">'
                . '<h3 class="text-sm font-semibold text-slate-800 mb-2">' . e($__sec['label'] ?? '') . '</h3>'
                . ($__isCons ? '<p class="text-[11px] text-slate-400 mb-2">仅内容类文案问题可用 AI 生成修复建议；采纳后才写入内容文件。技术/覆盖类问题需人工检查代码与配置。</p>' : '')
                . '<div class="overflow-x-auto"><table class="w-full text-xs">'
                . '<thead><tr class="text-left text-slate-400 border-b border-slate-200">'
                . '<th class="py-1.5 pr-2">状态</th><th class="py-1.5 pr-2">检查项</th>'
                . '<th class="py-1.5 pr-2">结果</th><th class="py-1.5 pr-2">建议</th>'
                . ($__isCons ? '<th class="py-1.5">操作</th>' : '') . '</tr></thead><tbody>';
            foreach (($__sec['items'] ?? []) as $__it) {
                $__st = (string) ($__it['status'] ?? 'warn');
                $__ico = $__st === 'pass' ? '✓' : ($__st === 'warn' ? '⚠' : '✗');
                $__cls = $__st === 'pass' ? 'text-emerald-600' : ($__st === 'warn' ? 'text-amber-600' : 'text-red-500');
                $__lab = (string) ($__it['label'] ?? '');
                $__canFix = $__isCons && $__st !== 'pass' && isset($__ahFixable[$__lab]);
                // 从 detail 的「页面：」里取目标标题，找对应草稿
                $__dr = null;
                if ($__canFix) {
                    $__pages = [];
                    if (preg_match('/页面：(.+)$/u', (string) ($__it['detail'] ?? ''), $__pm)) {
                        $__pages = array_map('trim', explode('、', $__pm[1]));
                    }
                    foreach ($__pages as $__pn) {
                        foreach ($__ahDraftByKey as $__k => $__cand) {
                            if (strpos((string) $__k, $__lab . '|') === 0 && isset($__cand['file'])
                                && strpos((string) ($__cand['file'] ?? ''), $__pn) !== false) { $__dr = $__cand; break 2; }
                        }
                    }
                    if ($__dr === null && count($__ahDraftByKey) === 1) {
                        $__only = reset($__ahDraftByKey);
                        if (($__only['category'] ?? '') === $__lab) { $__dr = $__only; }
                    }
                }
                echo '<tr class="border-b border-slate-100">'
                    . '<td class="py-1.5 pr-2 ' . $__cls . ' font-bold">' . $__ico . '</td>'
                    . '<td class="py-1.5 pr-2 font-medium">' . e($__lab) . '</td>'
                    . '<td class="py-1.5 pr-2 text-slate-600">' . e($__it['detail'] ?? '') . '</td>'
                    . '<td class="py-1.5 pr-2 text-slate-500">' . e($__it['suggest'] ?? '') . '</td>';
                if ($__isCons) {
                    echo '<td class="py-1.5 whitespace-nowrap">'
                        . ($__canFix ? '<button type="button" class="ah-fix-btn ' . bc('sm-ghost') . '" data-label="' . e($__lab) . '" title="为此内容问题生成 AI 修复建议">✍ 修复</button>' : '<span class="text-slate-300" title="该类问题无文案修复入口">—</span>')
                        . ($__dr && ($__dr['status'] ?? '') === 'adopted' ? '<div class="text-[10px] text-emerald-600 mt-1">✓ 已修复</div>' : '')
                        . ($__dr && ($__dr['status'] ?? '') === 'discarded' ? '<div class="text-[10px] text-slate-400 mt-1">— 已忽略</div>' : '')
                        . '</td>';
                }
                echo '</tr>';
                if ($__dr && ($__dr['status'] ?? '') === 'pending') {
                    $__colN = $__isCons ? 5 : 4;
                    echo '<tr class="bg-emerald-50/40 border-b border-slate-100"><td colspan="' . $__colN . '" class="py-2 px-2">'
                        . '<div class="flex items-center justify-between mb-2 flex-wrap gap-2">'
                        . '<div class="text-[11px] text-emerald-700"><b>✍ AI 修复建议</b> · ' . e((string) ($__dr['file'] ?? '')) . ' · ' . e((string) ($__dr['category'] ?? '')) . ' · 采纳后才写入内容</div>'
                        . '<div class="flex gap-2">'
                        . '<form method="post" class="m-0" onsubmit="return confirm(\'确认采纳并写回内容？\');">'
                        . '<input type="hidden" name="do" value="aihealth_fix_adopt"><input type="hidden" name="idx" value="' . (int) $__dr['idx'] . '">'
                        . '<button type="submit" class="' . bc('sm') . '">✓ 采纳</button></form>'
                        . '<form method="post" class="m-0"><input type="hidden" name="do" value="aihealth_fix_discard"><input type="hidden" name="idx" value="' . (int) $__dr['idx'] . '">'
                        . '<button type="submit" class="' . bc('sm-ghost') . '">忽略</button></form>'
                        . '</div></div>'
                        . '<div class="grid grid-cols-1 md:grid-cols-2 gap-3">'
                        . '<div><div class="text-[10px] text-slate-400 mb-1">原文</div>'
                        . '<div class="text-[11px] text-slate-500 bg-white rounded p-2 whitespace-pre-wrap break-words max-h-32 overflow-auto">' . e($__ahDiffText((string) ($__dr['old'] ?? ''))) . '</div></div>'
                        . '<div><div class="text-[10px] text-emerald-600 mb-1">AI 建议</div>'
                        . '<div class="text-[11px] text-slate-700 bg-white rounded p-2 whitespace-pre-wrap break-words max-h-32 overflow-auto">' . e($__ahDiffText((string) ($__dr['new'] ?? ''))) . '</div></div>'
                        . '</div></td></tr>';
                }
            }
            echo '</tbody></table></div></div>';
        }
        // AI 自动修复交互：单条按检查项 / 全部内容类
        echo '<script>'
            . 'var AH_AI_ON=' . ($__ahAiOn ? 'true' : 'false') . ';'
            . 'document.addEventListener("DOMContentLoaded",function(){'
            . 'function ahFix(btn,label){'
            . 'if(!AH_AI_ON){alert("AI 助手未启用，请到「设置 → AI 配置」启用后再使用 AI 修复。");return;}'
            . 'var old=btn.textContent;btn.disabled=true;btn.textContent="生成中…";'
            . 'fetch("index.php?aihealth_fix=1",{method:"POST",credentials:"same-origin"})'
            . '.then(function(r){return r.json();}).then(function(j){'
            . 'if(j.ok){location.reload();}else{alert("生成失败："+(j.error||"未知错误"));btn.disabled=false;btn.textContent=old;}'
            . '}).catch(function(e){alert("请求失败："+e);btn.disabled=false;btn.textContent=old;});'
            . '}'
            . 'document.addEventListener("click",function(ev){'
            . 'var b=ev.target.closest?ev.target.closest(".ah-fix-btn"):null;if(!b)return;'
            . 'ahFix(b,b.getAttribute("data-label"));'
            . '});'
            . 'var ab=document.getElementById("btnAhFixAll");'
            . 'if(ab)ab.addEventListener("click",function(){ahFix(ab,"all");});'
            . '});'
            . '</script>';
        echo '</div>';
        footerHtml();
