<?php
if (!defined('MINI_ADMIN_VIEW_ENTRY')) { http_response_code(403); exit; }
use Mini\AIClient;
use Mini\Ai\AiQuota;
use Mini\FileWriter;
use Mini\GeoAudit;
use Mini\Knowledge;
use Mini\Router;
use Mini\SeoAudit;
        headerHtml('dashboard');
        // 新装引导
        $aiClient = AIClient::fromConfig($config);
        $aiReady  = $aiClient->available();
        $aiQuota  = $aiClient->quota();
        $aiState  = $aiClient->enabled() ? '已启用' : ($aiClient->usingProxy() ? '平台额度' : '离线');
        if (!$aiReady) {
            echo '<div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-xl px-5 py-4 mb-5 flex flex-wrap items-center gap-3">'
                . '<div class="flex-1" style="min-width:260px">'
                . '<div class="text-sm font-semibold">系统已安装，建议先配置 AI</div>'
                . '<div class="text-xs mt-1">到「设置 → AI 配置」选服务商（默认 DeepSeek）、填 API Key 打开开关，就能用内容生成和 GEO 优化。不配也能纯手动建站。</div>'
                . '</div>'
                . '<a href="index.php?a=settings&amp;tab=ai"><button class="bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold rounded-lg px-4 py-2">去配置 AI →</button></a>'
                . '</div>';
        }
        $hasCompany = trim((string)($site['company']['name'] ?? '')) !== '';
        $contentTotal = max(1, count($index));
        $filled = 0;
        foreach ($index as $en) { if (mb_strlen($en['summary'] ?? '') > 0) { $filled++; } }
        $contentPct = (int) round($filled / $contentTotal * 100);
        $geoReport = geoHealth($site);
        $geoPct = $geoReport['score'];
        // P1 任务1：全站页面 SEO 评分汇总（存储于 storage/temp/seo_scores.json）
        $seoSum = seoScoreSummary(seoLoadScores());
        $seoIssues = seoLoadIssues(); // B9 全站问题清单
        $stats = [
            ['公司信息', $hasCompany ? '已设置' : '待完善', 'bg-blue-50 text-blue-600'],
            ['内容完整度', $contentPct . '%', 'bg-emerald-50 text-emerald-600'],
            ['GEO 信息完整度', $geoPct . '%', 'bg-violet-50 text-violet-600'],
            ['AI 配置', $aiState, 'bg-amber-50 text-amber-600'],
            ['AI 额度', AiQuota::usedOfLimit($aiQuota), 'bg-slate-50 text-slate-600'],
            // P1 任务1：页面 SEO 健康度评分（与编辑页检测同源）
            ['页面 SEO 评分', $seoSum['total'] > 0 ? $seoSum['avg'] . '/100' : '未体检', $seoSum['total'] > 0 ? SeoAudit::scoreColor($seoSum['avg'])[0] . ' ' . SeoAudit::scoreColor($seoSum['avg'])[1] : 'bg-slate-50 text-slate-400'],
        ];
        echo '<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-5">';
        foreach ($stats as $s) {
            echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">'
               . '<div class="text-xs text-slate-500">' . $s[0] . '</div>'
               . '<div class="mt-2 inline-block rounded-lg px-2 py-1 ' . $s[2] . '"><span class="text-xl font-extrabold">' . e($s[1]) . '</span></div>'
               . '</div>';
        }
        echo '</div>';
        // GEO 健康度增强卡（v1.1）
        $hr = FileWriter::read('temp', 'geo_health.json');
        $health = json_decode($hr, true);
        $health = is_array($health) ? $health : $geoReport;
        $statusBits = [];
        foreach ($health['items'] ?? [] as $it) {
            $ico = $it['status'] === 'ok' ? '✓' : ($it['status'] === 'warning' ? '⚠' : '✗');
            $cls = $it['status'] === 'ok' ? 'text-emerald-600' : ($it['status'] === 'warning' ? 'text-amber-600' : 'text-red-500');
            $statusBits[] = '<span class="' . $cls . '">' . $ico . e($it['label']) . '</span>';
        }
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<div class="flex items-center justify-between mb-2">'
            . '<span class="font-semibold text-slate-800 text-sm">🗺️ GEO 信息完整度</span>'
            . '<span class="text-xl font-extrabold text-blue-600">' . (int)($health['score'] ?? 0) . '%</span></div>'
            . '<div class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-slate-500 mb-3">' . implode('', $statusBits) . '</div>'
            . '<div class="flex flex-wrap items-center gap-2">'
            . '<form method="post" class="m-0"><button name="do" value="geo_health_check" class="' . bc('sm') . '">🔍 一键体检与优化</button></form>'
            . '<a href="index.php?a=geo"><button class="' . bc('sm-ghost') . '">查看端点预览</button></a>'
            . '</div></div>';
        // 体检报告明细（体检后展示）
        if (isset($_GET['ok']) && $_GET['ok'] === 'geo_checked') {
            echo '<div class="bg-white rounded-xl border border-violet-200 p-5 mb-5 shadow-sm">'
                . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-3">体检报告 · ' . e($health['generated_at'] ?? '') . '</h2>';
            if (!empty($health['issues'])) {
                echo '<div class="text-xs text-slate-600 mb-3"><b>待完善项：</b>' . e(implode('；', $health['issues'])) . '</div>';
            } else {
                echo '<div class="text-xs text-emerald-600 mb-3">✓ 全部信息已完整</div>';
            }
            if (!empty($health['suggestions'])) {
                echo '<ul class="text-xs text-slate-500 space-y-1 mb-3">';
                foreach ($health['suggestions'] as $k => $sg) {
                    echo '<li>• <b>' . e((string) $k) . '</b>：' . e((string) $sg) . '</li>';
                }
                echo '</ul>';
            }
            echo '<a href="index.php?a=settings"><button class="' . bc('sm-ghost') . '">前往设置补全 →</button></a></div>';
        }
        // ===== P1 任务1：全站页面 SEO 评分卡 =====
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<div class="flex items-center justify-between mb-2">'
            . '<span class="font-semibold text-slate-800 text-sm">🔍 页面 SEO 健康度</span>'
            . '<span class="text-xl font-extrabold ' . ($seoSum['total'] > 0 ? SeoAudit::scoreColor($seoSum['avg'])[1] : 'text-slate-400') . '">'
            . ($seoSum['total'] > 0 ? (int) $seoSum['avg'] . '/100' : '未体检') . '</span></div>';
        if ($seoSum['total'] > 0) {
            echo '<div class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-slate-500 mb-3">'
                . '<span class="text-emerald-600">✓ ' . (int) $seoSum['good'] . ' 页达标</span>'
                . '<span class="text-amber-600">⚠ ' . (int) $seoSum['warn'] . ' 页待优化</span>'
                . '<span class="text-red-500">✗ ' . (int) $seoSum['bad'] . ' 页需完善</span></div>';
            // 待优化页面（分数低的排前面，最多 8 条）
            $lowRows = array_slice($seoSum['rows'], 0, 8, true);
            $needFix = [];
            foreach ($lowRows as $f => $r) {
                if ((int) ($r['score'] ?? 0) < 80) { $needFix[$f] = $r; }
            }
            if ($needFix) {
                echo '<div class="text-xs text-slate-500 mb-2">待优化页面（点击进入编辑页可直接调整）：</div><ul class="space-y-1 mb-3">';
                foreach ($needFix as $f => $r) {
                    $sc = (int) ($r['score'] ?? 0);
                    echo '<li class="flex items-center gap-2">'
                        . '<span class="inline-block min-w-[46px] text-center px-1.5 py-0.5 rounded text-xs font-semibold ' . SeoAudit::scoreColor($sc)[0] . ' ' . SeoAudit::scoreColor($sc)[1] . '">' . $sc . '</span>'
                        . '<a class="text-blue-600 hover:underline" href="index.php?a=edit&file=' . urlencode((string) $f) . '">' . e((string) ($r['title'] ?? $f)) . '</a>'
                        . '<span class="text-slate-400">' . e((string) $f) . '</span></li>';
                }
                echo '</ul>';
            }
        } else {
            echo '<div class="text-xs text-slate-500 mb-3">尚未体检。点击下方按钮扫描全部页面，评分将同步到控制台概览卡片。</div>';
        }
        // ===== B3：AI 收录体检概览卡（只读，实时生成，零写盘）=====
        $__ahReport = (new Router($config))->aiHealth();
        $__ahSum = $__ahReport['summary'] ?? [];
        $__ahScore = (int) ($__ahSum['score'] ?? 0);
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<div class="flex items-center justify-between mb-2">'
            . '<span class="font-semibold text-slate-800 text-sm">🧭 AI 收录体检</span>'
            . '<span class="text-xl font-extrabold ' . ($__ahScore >= 80 ? 'text-emerald-600' : 'text-amber-600') . '">' . $__ahScore . '/100</span></div>'
            . '<div class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-slate-500 mb-3">';
        foreach (($__ahReport['sections'] ?? []) as $__sec) {
            echo '<span>' . e($__sec['label']) . '：'
                . '<span class="text-emerald-600">✓' . (int) ($__sec['pass'] ?? 0) . '</span> / '
                . '<span class="text-amber-600">⚠' . (int) ($__sec['warn'] ?? 0) . '</span> / '
                . '<span class="text-red-500">✗' . (int) ($__sec['error'] ?? 0) . '</span></span>';
        }
        echo '</div><div class="flex flex-wrap items-center gap-2">'
            . '<a href="index.php?a=aihealth"><button class="' . bc('sm') . '">查看完整报告</button></a>'
            . '<a href="index.php?aihealth_export=1"><button class="' . bc('sm-ghost') . '">导出 JSON</button></a>'
            . '</div></div>';
        // B9 全站 SEO 问题清单（页面 + 原因 + 建议 + 直达编辑）
        if (!empty($seoIssues['total'])) {
            echo '<div class="mt-3 pt-3 border-t border-slate-100">'
                . '<div class="flex items-center justify-between mb-2">'
                . '<span class="text-sm font-semibold text-slate-800">🩺 全站问题清单</span>'
                . '<span class="text-xs text-slate-500">'
                . '<span class="text-red-500">❌ ' . (int) $seoIssues['errors'] . '</span> · '
                . '<span class="text-amber-600">⚠️ ' . (int) $seoIssues['warns'] . '</span> · '
                . '共 ' . (int) $seoIssues['pages'] . ' 页</span></div>';
            echo '<div class="overflow-x-auto"><table class="w-full text-xs">'
                . '<thead><tr class="text-left text-slate-400 border-b border-slate-100">'
                . '<th class="py-1.5 pr-2">级别</th><th class="py-1.5 pr-2">页面</th>'
                . '<th class="py-1.5 pr-2">问题</th><th class="py-1.5">建议</th></tr></thead><tbody>';
            $showIssues = array_slice($seoIssues['issues'], 0, 20);
            foreach ($showIssues as $is) {
                $isErr = ($is['severity'] ?? '') === 'error';
                echo '<tr class="border-b border-slate-50 align-top">'
                    . '<td class="py-1.5 pr-2">' . ($isErr ? '❌' : '⚠️') . '</td>'
                    . '<td class="py-1.5 pr-2"><a class="text-blue-600 hover:underline" href="index.php?a=edit&file=' . urlencode((string) ($is['file'] ?? '')) . '">' . e((string) ($is['title'] ?? $is['file'] ?? '')) . '</a>'
                    . '<div class="text-slate-300">' . e((string) ($is['category'] ?? '')) . '</div></td>'
                    . '<td class="py-1.5 pr-2 text-slate-600">' . issueTextWithLinks((string) ($is['reason'] ?? '')) . '</td>'
                    . '<td class="py-1.5 text-slate-500">' . issueTextWithLinks((string) ($is['suggest'] ?? '')) . '</td></tr>';
            }
            echo '</tbody></table></div>';
            if ((int) $seoIssues['total'] > 20) {
                echo '<div class="text-xs text-slate-400 mt-2">仅显示前 20 条，完整清单可用「导出报告」查看。</div>';
            }
            echo '</div>';
        }
        echo '<div class="flex flex-wrap items-center gap-2 mt-3">'
            . '<form method="post" class="m-0"><input type="hidden" name="scan_back" value="dashboard"><button name="do" value="seo_scan_all" class="' . bc('sm') . '">🔍 一键全站体检</button></form>'
            . ($seoIssues['total'] > 0 ? '<form method="post" class="m-0"><button name="do" value="seo_export" class="' . bc('sm-ghost') . '">📥 导出报告</button></form>' : '')
            . ($seoIssues['total'] > 0 ? '<button type="button" id="btnOneClickFix" class="' . bc('sm') . '" title="为全部内容类问题生成 AI 修复建议，确认后才写入">⚡ 一键优化</button>' : '')
            . '<a href="index.php?a=content"><button class="' . bc('sm-ghost') . '">前往内容管理</button></a>'
            . '</div></div>';
        if (!empty($seoIssues['total'])) {
            $aiGate = $aiReady ? '' : 'alert("AI 助手未启用，请到「设置 → AI 配置」启用后再使用一键优化。");return;';
            echo '<script>document.addEventListener("DOMContentLoaded",function(){'
                . 'var b=document.getElementById("btnOneClickFix");if(!b)return;'
                . 'b.addEventListener("click",function(){' . $aiGate
                . 'var old=b.textContent;b.disabled=true;b.textContent="生成中…";'
                . 'fetch("index.php?ai_seo_fix=1",{method:"POST",credentials:"same-origin"})'
                . '.then(function(r){return r.json();}).then(function(j){'
                . 'if(j.ok){location.href="index.php?a=seo";}else{alert("生成失败："+(j.error||"未知错误"));b.disabled=false;b.textContent=old;}}'
                . '.catch(function(e){alert("请求失败："+e);b.disabled=false;b.textContent=old;});'
                . '});});</script>';
        }
        // GEO 企业知识库诊断卡
        $__kbStat = Knowledge::stats();
        $__kbTotal = 0; $__kbApproved = 0;
        foreach ($__kbStat as $__s) { $__kbTotal += $__s['total']; $__kbApproved += $__s['approved']; }
        $__kbDiag = json_decode(FileWriter::read('temp', 'geo_knowledge_report.json'), true);
        $__kbDiag = is_array($__kbDiag) ? $__kbDiag : null;
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-3 pl-3 border-l-4 border-violet-600">🧠 GEO 企业知识库</h2>'
            . '<div class="flex flex-wrap gap-x-5 gap-y-1 text-xs text-slate-500 mb-3">'
            . '<span>实体 <b class="text-slate-700">' . $__kbTotal . '</b> 条</span>'
            . '<span>已通过 <b class="text-emerald-600">' . $__kbApproved . '</b> 条</span>'
            . ($__kbDiag ? '<span>诊断评分 <b class="text-violet-600">' . (int) ($__kbDiag['score'] ?? 0) . '/100</b></span>'
                . '<span>缺口 <b class="text-amber-600">' . (int) ($__kbDiag['total'] ?? 0) . '</b> 项</span>' : '<span>尚未诊断</span>')
            . '</div>';
        if ($__kbDiag && !empty($__kbDiag['issues'])) {
            echo '<div class="bg-slate-50 rounded-lg p-3 mb-3 text-xs text-slate-600">'
                . e((string) ($__kbDiag['disclaimer'] ?? GeoAudit::DISCLAIMER)) . '</div>';
        }
        echo '<div class="flex flex-wrap items-center gap-2">'
            . '<a href="index.php?a=knowledge"><button class="' . bc('sm') . '">🧠 管理知识库</button></a>'
            . '<form method="post" class="m-0"><button name="do" value="kb_diagnose" class="' . bc('sm-ghost') . '">🔍 一键知识诊断</button></form>'
            . '<a href="index.php?knowledge_export=1"><button class="' . bc('sm-ghost') . '">⬇ 导出JSON</button></a>'
            . '</div></div>';
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-4 pl-3 border-l-4 border-blue-600">快捷操作</h2>'
            . '<div class="flex flex-wrap items-center gap-3">'
            . '<a href="index.php?a=ai"><button class="' . bc() . '">✦ 一键生成全站</button></a>'
            . '<a href="index.php?a=content"><button class="' . bc('ghost') . '">▤ 管理内容</button></a>'
            . '<a href="index.php?a=migrate"><button class="' . bc('ghost') . '">⇩ 旧站迁移</button></a>'
            . '</div></div>';
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-4 pl-3 border-l-4 border-blue-600">GEO 实时预览</h2>'
            . '<div class="flex flex-wrap items-center gap-3">'
            . '<a href="index.php?a=geo&f=llms"><button class="' . bc('sm-ghost') . '">llms.txt</button></a>'
            . '<a href="index.php?a=geo&f=ai"><button class="' . bc('sm-ghost') . '">ai.txt</button></a>'
            . '<a href="index.php?a=geo&f=ctx"><button class="' . bc('sm-ghost') . '">ai-context.json</button></a>'
            . '<a href="index.php?a=geo&f=map"><button class="' . bc('sm-ghost') . '">sitemap.xml</button></a>'
            . '<a href="index.php?a=geo&f=rss"><button class="' . bc('sm-ghost') . '">rss.xml</button></a>'
            . '<a href="index.php?a=geo&f=robots"><button class="' . bc('sm-ghost') . '">robots.txt</button></a>'
            . '</div></div>';
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm overflow-x-auto">'
            . '<h2 class="text-sm font-semibold text-slate-800 mb-4 pl-3 border-l-4 border-blue-600">最近更新</h2>'
            . '<table class="w-full text-sm"><thead><tr class="bg-slate-50 text-slate-500">'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">标题</th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">类型</th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">文件</th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">更新时间</th></tr></thead><tbody>';
        foreach (array_slice($index, 0, 8) as $en) {
            echo '<tr class="hover:bg-slate-50"><td class="px-4 py-2.5 border-b border-slate-100">' . e($en['title']) . '</td>'
                . '<td class="px-4 py-2.5 border-b border-slate-100">' . e(typeName($en['type'])) . '</td>'
                . '<td class="px-4 py-2.5 border-b border-slate-100"><code class="text-xs bg-slate-100 px-1.5 py-0.5 rounded">' . e($en['file']) . '</code></td>'
                . '<td class="px-4 py-2.5 border-b border-slate-100 text-slate-500">' . date('Y-m-d H:i', $en['mtime']) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        footerHtml();
