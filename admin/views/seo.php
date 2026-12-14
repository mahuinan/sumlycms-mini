<?php
if (!defined('MINI_ADMIN_VIEW_ENTRY')) { http_response_code(403); exit; }
use Mini\AIClient;
use Mini\Cache;
use Mini\Config;
use Mini\FileWriter;
use Mini\GeoAudit;
use Mini\InternalLink;
        headerHtml('seo');
        $__seoIssues = seoLoadIssues();
        $__seoScores = seoLoadScores();
        $__seoTotal = count($__seoScores);
        $__seoAvg = 0;
        if ($__seoTotal > 0) {
            $__sum = 0;
            foreach ($__seoScores as $__sc) { $__sum += (int) ($__sc['score'] ?? 0); }
            $__seoAvg = (int) round($__sum / $__seoTotal);
        }
        $__kbDiag = json_decode(FileWriter::read('temp', 'geo_knowledge_report.json'), true);
        $__kbDiag = is_array($__kbDiag) ? $__kbDiag : null;
        $__aiFix = json_decode(FileWriter::read('temp', 'seo_ai_fix.json'), true);
        $__aiFix = is_array($__aiFix) ? $__aiFix : null;
        $__aiOn = AIClient::fromConfig($config)->available();
        if (!$__aiOn) {
            echo '<div class="flex items-center justify-between gap-3 mb-5 px-4 py-3 rounded-lg text-sm bg-amber-50 border border-amber-200 text-amber-800">'
                . '<span>AI 还没配，修复建议用不了。体检和规则修复照常。</span>'
                . '<a href="index.php?a=settings&amp;tab=ai" class="shrink-0"><button type="button" class="bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold rounded-lg px-3 py-1.5">去配置 AI →</button></a>'
                . '</div>';
        }
        $__seoOk = (string) ($_GET['ok'] ?? '');
        if ($__seoOk === 'scanned') {
            echo '<div class="bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 rounded-lg mb-5 text-sm">✓ 全站 SEO 体检完成</div>';
        } elseif ($__seoOk === 'diagnosed') {
            echo '<div class="bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 rounded-lg mb-5 text-sm">✓ 知识诊断完成</div>';
        } elseif ($__seoOk === 'fix_adopted') {
            echo '<div class="bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 rounded-lg mb-5 text-sm">✓ 已采纳修复建议并写回内容，评分已更新</div>';
        } elseif ($__seoOk === 'fix_bad') {
            echo '<div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg mb-5 text-sm">✗ 采纳失败：草稿无效或内容文件不存在，请重新生成修复建议</div>';
        } elseif ($__seoOk === 'fix_adopt_all') {
            $__an = (int) ($_GET['n'] ?? 0); $__af = (int) ($_GET['f'] ?? 0);
            echo '<div class="' . ($__an > 0 ? 'bg-emerald-50 border border-emerald-200 text-emerald-800' : 'bg-red-50 border border-red-200 text-red-700') . ' px-4 py-3 rounded-lg mb-5 text-sm">'
                . ($__an > 0 ? '✓ 已一键采纳 ' . $__an . ' 条修复建议并写回内容' : '✗ 没有可采纳的建议，请先点「一键优化」生成')
                . ($__af > 0 ? '，' . $__af . ' 条无效被跳过' : '') . '</div>';
        }

        echo '<div class="flex items-center justify-between mb-5 flex-wrap gap-3">'
            . '<div><h2 class="text-base font-semibold text-slate-800 m-0">🩺 SEO · GEO 诊断中心</h2>'
            . '<p class="text-xs text-slate-500 mt-1 mb-0">全站问题清单 + 知识缺口诊断 · 所有结论均为系统规则计算，不代表 AI 平台的实际引用</p></div>'
            . '<div class="flex gap-2 flex-wrap">'
            . '<form method="post" class="m-0"><input type="hidden" name="scan_back" value="seo"><button name="do" value="seo_scan_all" class="' . bc('sm') . '">🔍 一键全站体检</button></form>'
            . '<form method="post" class="m-0"><button name="do" value="kb_diagnose" class="' . bc('sm-ghost') . '">🧠 知识诊断</button></form>'
            . (($__seoIssues['total'] ?? 0) > 0 ? '<form method="post" class="m-0"><button name="do" value="seo_export" class="' . bc('sm-ghost') . '">📥 导出报告</button></form>' : '')
            . '</div></div>';
        // 就地修复交互：单条修复 / 全选 / 批量修复（草稿只写 temp，采纳才写内容）
        echo '<script>'
            . 'var AI_ON=' . ($__aiOn ? 'true' : 'false') . ';'
            . 'document.addEventListener("DOMContentLoaded",function(){'
            . 'var all=document.getElementById("chkAll");'
            . 'if(all)all.addEventListener("change",function(){'
            . 'document.querySelectorAll(".issue-chk").forEach(function(c){c.checked=all.checked;});'
            . '});'
            . 'function doFix(btn,idxs){'
            . 'if(!AI_ON){alert("AI 助手未启用，请到「设置 → AI 配置」启用并填写密钥后再使用 AI 修复。");return;}'
            . 'var old=btn.textContent;btn.disabled=true;btn.textContent="生成中…";'
            . 'fetch("index.php?ai_seo_fix=1&idxs="+encodeURIComponent(idxs),{method:"POST",credentials:"same-origin"})'
            . '.then(function(r){return r.json();}).then(function(j){'
            . 'if(j.ok){location.reload();}else{alert("生成失败："+(j.error||"未知错误"));btn.disabled=false;btn.textContent=old;}'
            . '}).catch(function(e){alert("请求失败："+e);btn.disabled=false;btn.textContent=old;});'
            . '}'
            . 'document.addEventListener("click",function(ev){'
            . 'var b=ev.target.closest?ev.target.closest(".issue-fix-btn"):null;if(!b)return;'
            . 'doFix(b,b.getAttribute("data-idx"));'
            . '});'
            . 'var bb=document.getElementById("btnBatchFix");'
            . 'if(bb)bb.addEventListener("click",function(){'
            . 'var sel=[];document.querySelectorAll(".issue-chk:checked").forEach(function(c){sel.push(c.value);});'
            . 'if(!sel.length){alert("请先勾选要修复的问题（仅内容类可修复）。");return;}'
            . 'doFix(bb,sel.join(","));'
            . '});'
            . 'var ob=document.getElementById("btnOneClickFix");'
            . 'if(ob)ob.addEventListener("click",function(){doFix(ob,"");});'
            . '});'
            . '</script>';

        // 概览三卡
        echo '<div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-5">'
            . '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm"><div class="text-xs text-slate-400 mb-1">全站平均评分</div>'
            . '<div class="text-2xl font-bold ' . ($__seoAvg >= 80 ? 'text-emerald-600' : ($__seoAvg >= 60 ? 'text-amber-600' : 'text-red-600')) . '">' . $__seoAvg . '<span class="text-sm font-normal text-slate-400"> /100</span></div>'
            . '<div class="text-xs text-slate-400 mt-1">已体检 ' . $__seoTotal . ' 页</div></div>'
            . '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm"><div class="text-xs text-slate-400 mb-1">SEO 问题</div>'
            . '<div class="text-2xl font-bold text-slate-800"><span class="text-red-500">❌ ' . (int) ($__seoIssues['errors'] ?? 0) . '</span> <span class="text-amber-600">⚠️ ' . (int) ($__seoIssues['warns'] ?? 0) . '</span></div>'
            . '<div class="text-xs text-slate-400 mt-1">共 ' . (int) ($__seoIssues['total'] ?? 0) . ' 项</div></div>'
            . '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm"><div class="text-xs text-slate-400 mb-1">知识库诊断</div>'
            . '<div class="text-2xl font-bold text-violet-600">' . ($__kbDiag ? (int) ($__kbDiag['score'] ?? 0) : '—') . '<span class="text-sm font-normal text-slate-400"> /100</span></div>'
            . '<div class="text-xs text-slate-400 mt-1">' . ($__kbDiag ? '缺口 ' . (int) ($__kbDiag['total'] ?? 0) . ' 项' : '尚未诊断') . '</div></div>'
            . '</div>';

        // SEO 全站问题清单（每行就地 AI 修复）
        $__fixableMap = ['标题'=>1, '重复标题'=>1, 'Meta描述'=>1, '重复描述'=>1, '关键词密度'=>1, '正文过短'=>1];
        // 前台链接映射：单一真源 Cache::index() + InternalLink::pathFor()（前台 sitemap/内链共用）。
        // base_url 为空=根部署(/path)；子目录部署(/sumly)自动前缀化。draft/hidden 与 sitemap 一致不外链。
        $__siteCfg    = (new Config())->get('site');
        $__frontBase  = rtrim((string) ($__siteCfg['base_url'] ?? ''), '/');
        $__frontMap   = [];
        foreach (Cache::index() as $__ent) {
            $__f = (string) ($__ent['file'] ?? '');
            if ($__f === '') { continue; }
            $__st = (string) ($__ent['status'] ?? 'published');
            $__frontMap[$__f] = ($__st === 'draft' || $__st === 'hidden')
                ? '' : ($__frontBase . '/' . ltrim(InternalLink::pathFor($__ent), '/'));
        }
        $__draftByKey = [];
        $__pendingFix = 0;
        if ($__aiFix && !empty($__aiFix['items'])) {
            foreach ($__aiFix['items'] as $__di => $__dit) {
                if (($__dit['status'] ?? '') === 'pending') { $__pendingFix++; }
                $__k = (string) ($__dit['issue_key'] ?? '');
                if ($__k !== '') { $__draftByKey[$__k] = ['idx' => $__di] + $__dit; }
            }
        }
        // diff 展示用：正文为 HTML 富文本存储，对照区转可读纯文本（保留段落换行），不写入内容
        $__diffText = static function (string $s): string {
            $s = preg_replace('/<\s*\/?\s*(p|div|h[1-6]|li|ul|ol|br|tr|section|article|blockquote)\b[^>]*>/i', "\n", $s) ?? $s;
            $s = strip_tags($s);
            $s = html_entity_decode($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $s = preg_replace('/\*\*([^*]+)\*\*/', '$1', $s) ?? $s;
            $s = preg_replace('/\n{3,}/', "\n\n", $s) ?? $s;
            return trim($s);
        };
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<div class="flex items-center justify-between flex-wrap gap-2 mb-1">'
            . '<h3 class="text-sm font-semibold text-slate-800 m-0 pl-3 border-l-4 border-blue-600">🩺 全站问题清单</h3>'
            . (($__seoIssues['total'] ?? 0) > 0 ? '<button type="button" id="btnOneClickFix" class="' . bc('sm') . '" title="为全部内容类问题生成 AI 修复建议，确认后才写入">⚡ 一键优化</button>' : '')
            . (($__seoIssues['total'] ?? 0) > 0 ? '<button type="button" id="btnBatchFix" class="' . bc('sm-ghost') . '" title="为勾选的内容类问题生成 AI 修复建议">✍ 批量 AI 修复</button>' : '')
            . ($__pendingFix > 0 ? '<form method="post" class="m-0" onsubmit="return confirm(\'采纳全部 ' . $__pendingFix . ' 条建议并写回内容？\');"><input type="hidden" name="do" value="seo_fix_adopt_all"><button type="submit" class="' . bc('sm') . '">✓ 一键采纳（' . $__pendingFix . '）</button></form>' : '')
            . '</div>'
            . '<p class="text-[11px] text-slate-400 mb-3 pl-3">「一键优化」处理全部内容类问题；也可勾选后批量修复，或逐行点「修复」。AI 建议就地展开，采纳后才写入内容；已采纳的建议可用「一键采纳」批量写回。</p>';
        if (!empty($__seoIssues['total'])) {
            echo '<div class="overflow-x-auto"><table class="w-full text-xs"><thead><tr class="text-left text-slate-400 border-b border-slate-100">'
                . '<th class="py-1.5 pr-2"><input type="checkbox" id="chkAll" title="全选/取消可修复项"></th>'
                . '<th class="py-1.5 pr-2">级别</th><th class="py-1.5 pr-2">页面</th><th class="py-1.5 pr-2">前台</th><th class="py-1.5 pr-2">问题</th>'
                . '<th class="py-1.5 pr-2">建议</th><th class="py-1.5">操作</th></tr></thead><tbody>';
            foreach (array_slice($__seoIssues['issues'], 0, 50, true) as $__ix => $__is) {
                $__file = (string) ($__is['file'] ?? '');
                $__cat  = (string) ($__is['category'] ?? '');
                $__key  = $__file . '|' . $__cat;
                $__canFix = isset($__fixableMap[$__cat]);
                $__dr = $__draftByKey[$__key] ?? null;
                $__dst = $__dr ? (string) ($__dr['status'] ?? 'pending') : '';
                // 前台链接（新窗口）：索引命中且已发布才给，未发布/未命中给明确状态而非死链
                $__frontCell = '<span class="text-slate-300" title="该页不在内容索引中">—</span>';
                if (array_key_exists($__file, $__frontMap)) {
                    $__fu = $__frontMap[$__file];
                    $__frontCell = $__fu !== ''
                        ? '<a class="text-blue-600 hover:underline" href="' . e($__fu) . '" target="_blank" rel="noopener noreferrer" title="在新窗口打开前台页面，查看实际效果">↗ 查看</a>'
                        : '<span class="text-slate-300" title="草稿 / 隐藏页未对前台发布">未发布</span>';
                }
                echo '<tr class="border-b border-slate-50 align-top">'
                    . '<td class="py-1.5 pr-2">' . ($__canFix ? '<input type="checkbox" class="issue-chk" value="' . $__ix . '">' : '<span class="text-slate-300">—</span>') . '</td>'
                    . '<td class="py-1.5 pr-2">' . ((($__is['severity'] ?? '') === 'error') ? '❌' : '⚠️') . '</td>'
                    . '<td class="py-1.5 pr-2"><a class="text-blue-600 hover:underline" href="index.php?a=edit&file=' . urlencode($__file) . '">' . e((string) ($__is['title'] ?? $__file)) . '</a>'
                    . '<div class="text-slate-300">' . e($__cat) . '</div></td>'
                    . '<td class="py-1.5 pr-2 whitespace-nowrap">' . $__frontCell . '</td>'
                    . '<td class="py-1.5 pr-2 text-slate-600">' . issueTextWithLinks((string) ($__is['reason'] ?? '')) . '</td>'
                    . '<td class="py-1.5 pr-2 text-slate-500">' . issueTextWithLinks((string) ($__is['suggest'] ?? '')) . '</td>'
                    . '<td class="py-1.5 whitespace-nowrap">'
                    . ($__canFix ? '<button type="button" class="issue-fix-btn ' . bc('sm-ghost') . '" data-idx="' . $__ix . '" title="为此问题生成 AI 修复建议">✍ 修复</button>' : '<span class="text-slate-300" title="结构类问题无需 AI 文案修复">—</span>')
                    . ($__dst === 'adopted' ? '<div class="text-[10px] text-emerald-600 mt-1">✓ 已修复</div>' : '')
                    . ($__dst === 'discarded' ? '<div class="text-[10px] text-slate-400 mt-1">— 已忽略</div>' : '')
                    . '</td></tr>';
                if ($__dr && $__dst === 'pending') {
                    echo '<tr class="bg-emerald-50/40 border-b border-slate-100"><td colspan="7" class="py-2 px-2">'
                        . '<div class="flex items-center justify-between mb-2 flex-wrap gap-2">'
                        . '<div class="text-[11px] text-emerald-700"><b>✍ AI 修复建议</b> · ' . e((string) ($__dr['file'] ?? '')) . ' · ' . e((string) ($__dr['category'] ?? '')) . ' · 采纳后才写入内容</div>'
                        . '<div class="flex gap-2">'
                        . '<form method="post" class="m-0" onsubmit="return confirm(\'确认采纳并写回内容？\');">'
                        . '<input type="hidden" name="do" value="seo_fix_adopt"><input type="hidden" name="idx" value="' . (int) $__dr['idx'] . '">'
                        . '<button type="submit" class="' . bc('sm') . '">✓ 采纳</button></form>'
                        . '<form method="post" class="m-0"><input type="hidden" name="do" value="seo_fix_discard"><input type="hidden" name="idx" value="' . (int) $__dr['idx'] . '">'
                        . '<button type="submit" class="' . bc('sm-ghost') . '">忽略</button></form>'
                        . '</div></div>'
                        . '<div class="grid grid-cols-1 md:grid-cols-2 gap-3">'
                        . '<div><div class="text-[10px] text-slate-400 mb-1">原文</div>'
                        . '<div class="text-[11px] text-slate-500 bg-white rounded p-2 whitespace-pre-wrap break-words max-h-32 overflow-auto">' . e($__diffText((string) ($__dr['old'] ?? ''))) . '</div></div>'
                        . '<div><div class="text-[10px] text-emerald-600 mb-1">AI 建议</div>'
                        . '<div class="text-[11px] text-slate-700 bg-white rounded p-2 whitespace-pre-wrap break-words max-h-32 overflow-auto">' . e($__diffText((string) ($__dr['new'] ?? ''))) . '</div></div>'
                        . '</div></td></tr>';
                }
            }
            echo '</tbody></table></div>';
            if ((int) $__seoIssues['total'] > 50) {
                echo '<div class="text-xs text-slate-400 mt-2">仅显示前 50 条，完整清单请导出报告。</div>';
            }
        } else {
            echo '<div class="text-xs text-emerald-600">✓ 暂无问题，或尚未体检。点击「一键全站体检」开始。</div>';
        }
        echo '</div>';

        // GEO 知识缺口
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h3 class="text-sm font-semibold text-slate-800 m-0 mb-3 pl-3 border-l-4 border-violet-600">🧠 知识缺口</h3>';
        if ($__kbDiag && !empty($__kbDiag['issues'])) {
            echo '<div class="text-xs text-amber-700 bg-amber-50 rounded-lg px-3 py-2 mb-3">' . e((string) ($__kbDiag['disclaimer'] ?? GeoAudit::DISCLAIMER)) . '</div>'
                . '<div class="overflow-x-auto"><table class="w-full text-xs"><thead><tr class="text-left text-slate-400 border-b border-slate-100">'
                . '<th class="py-1.5 pr-2">级别</th><th class="py-1.5 pr-2">类别</th><th class="py-1.5 pr-2">字段</th><th class="py-1.5 pr-2">原因</th><th class="py-1.5">建议</th></tr></thead><tbody>';
            foreach (array_slice($__kbDiag['issues'], 0, 30) as $__is) {
                $__sev = (string) ($__is['severity'] ?? 'info');
                echo '<tr class="border-b border-slate-50 align-top">'
                    . '<td class="py-1.5 pr-2">' . ($__sev === 'error' ? '❌' : ($__sev === 'warn' ? '⚠️' : 'ℹ️')) . '</td>'
                    . '<td class="py-1.5 pr-2 text-slate-500">' . e((string) ($__is['category'] ?? '')) . '</td>'
                    . '<td class="py-1.5 pr-2 text-slate-600">' . e((string) ($__is['field'] ?? '')) . '</td>'
                    . '<td class="py-1.5 pr-2 text-slate-600">' . e((string) ($__is['reason'] ?? '')) . '</td>'
                    . '<td class="py-1.5 text-slate-500">' . e((string) ($__is['suggest'] ?? '')) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        } else {
            echo '<div class="text-xs text-slate-400">' . ($__kbDiag ? '✓ 未发现缺口' : '尚未诊断。点击「知识诊断」开始，或前往知识库管理。') . '</div>';
        }
        echo '<div class="flex flex-wrap gap-2 mt-4">'
            . '<a href="index.php?a=knowledge"><button class="' . bc('sm-ghost') . '">🧠 管理知识库</button></a>'
            . '<a href="index.php?a=geofaq"><button class="' . bc('sm-ghost') . '">📍 行业 GEO 问答</button></a>'
            . '</div></div>';
        footerHtml();
