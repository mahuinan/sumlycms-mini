<?php
if (!defined('MINI_ADMIN_VIEW_ENTRY')) { http_response_code(403); exit; }
use Mini\FileWriter;
use Mini\AIClient;
        headerHtml('migrate');
        if (($_GET['err'] ?? '') === 'stale_page') {
            echo '<div class="flex items-center gap-2 mb-5 px-4 py-3 rounded-lg text-sm bg-amber-50 border border-amber-300 text-amber-900">'
                . '<span class="font-bold">⚠️</span><span>检测到旧版页面提交，已拦截。请按 <strong>Ctrl + F5</strong> 强制刷新本页，再点击「开始扫描」。</span></div>';
        }
        $__migAiOn = AIClient::fromConfig($config)->available();
        if (!$__migAiOn) {
            echo '<div class="flex items-center justify-between gap-3 mb-5 px-4 py-3 rounded-lg text-sm bg-amber-50 border border-amber-200 text-amber-800">'
                . '<span>AI 还没配，分析和补生成用不了。抓取和规则映射照常。</span>'
                . '<a href="index.php?a=settings&amp;tab=ai" class="shrink-0"><button type="button" class="bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold rounded-lg px-3 py-1.5">去配置 AI →</button></a>'
                . '</div>';
        }
        // 按数据状态生成步骤标签
        $hasReport = FileWriter::exists('scan', 'report.json');
        $hasExtracted = FileWriter::exists('scan', 'extracted.json');
        // 统计当前正式内容篇数，用于覆盖风险提示（只读取，不写任何文件）
        $__contentCount = 0;
        try {
            $__ri = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
                dirname(dirname(__DIR__)) . '/storage/content', \FilesystemIterator::SKIP_DOTS));
            foreach ($__ri as $__fp) {
                if ($__fp->isFile() && strtolower($__fp->getExtension()) === 'md') { $__contentCount++; }
            }
        } catch (\Throwable $__e3) { $__contentCount = 0; }
        echo '<div class="flex items-start gap-2 mb-3 px-4 py-3 rounded-lg text-sm bg-orange-50 border-2 border-orange-300 text-orange-900"><span class="font-bold text-base">⚠️</span><span>'
            . '<strong>整站搬家工具 · 低频使用，不是日常内容运营入口。</strong><br>'
            . '本页用于换站 / 老域名并站：重建栏目结构、生成旧 URL → 新 URL 的 301 重定向、导出完整静态包。'
            . '<strong>日常补充内容请走左侧「🔍 内容智能采集」</strong>（只读公开内容、AI 增强、只增不覆盖，不动现有内容）。'
            . '</span></div>';
        echo '<div class="flex items-start gap-2 mb-5 px-4 py-3 rounded-lg text-sm bg-red-50 border-2 border-red-300 text-red-800"><span class="font-bold text-base">⛔</span><span>'
            . '<strong>危险操作提醒</strong>：下方「导入到当前站点并发布」会覆盖现有正式内容（当前 ' . (int) $__contentCount . ' 篇）；'
            . '若取消勾选「保留未被覆盖的旧页面」，将<strong>清空整个内容库</strong>并按旧站结构重建。'
            . '系统覆盖前会自动备份到 <code>storage/_bak_content_*/</code>，但已做的 SEO/GEO 与 AI 优化结果需人工恢复。'
            . '该按钮现已要求「勾选确认 + 二次弹窗 + 服务端校验」三重护栏。'
            . '<br><span class="text-xs">仅抓取公开 HTML，不修改原站、不提交表单、不执行 JS；请确保拥有迁移授权。</span>'
            . '</span></div>';
        // 导入前的前端校验：必须勾选风险确认，再弹一次二次确认（清空内容库时文案更重）
        echo '<script>function miniConfirmImport(f){'
           . 'var c=f.querySelector("#confirm_overwrite")||document.getElementById("confirm_overwrite");'
           . 'if(!c||!c.checked){alert("请先勾选「我已了解覆盖风险，确认执行」再导入。");return false;}'
           . 'var keep=f.querySelector("input[name=keep_existing][value=1]");'
           . 'var wipe=keep&&!keep.checked;'
           . 'var msg=wipe?"最后确认：已取消勾选「保留未被覆盖的旧页面」，将清空整个内容库后按旧站结构重建！确定继续？":"最后确认：将覆盖同名内容并重建索引，前台立即生效。确定继续？";'
           . 'return confirm(msg);'
           . '}</script>';
        $miniMigrateTabs = ['scan' => '🔍 扫描旧站'];
        if ($hasReport)    { $miniMigrateTabs['report'] = '📊 扫描报告'; }
        if ($hasExtracted) { $miniMigrateTabs['map'] = '🧠 智能填充'; }
        echo '<div class="bg-white rounded-xl border border-slate-200 p-2 mb-5 shadow-sm"><div id="miniMigrateTabs" class="flex flex-wrap gap-1">';
        foreach ($miniMigrateTabs as $miniMigrateKey => $miniMigrateLabel) {
            echo '<button type="button" data-tab="' . $miniMigrateKey . '" class="mini-migrate-tab-btn px-3 py-2 rounded-lg text-sm text-slate-500 hover:bg-slate-50">' . $miniMigrateLabel . '</button>';
        }
        echo '</div></div>';
        echo '<div class="mini-migrate-panel" data-panel="scan">';
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-4 pl-3 border-l-4 border-blue-600">扫描旧站</h2>'
            . '<form method="post" id="miniScanForm" onsubmit="return miniStartScan(this);"><input type="hidden" name="do" value="scan">'
            . '<div class="mb-4"><label class="block text-xs text-slate-500 mb-1.5">采集方式</label><select name="scan_mode" id="scan_mode" class="' . ic() . '">'
            . '<option value="crawl">普通链接发现（沿页面链接逐层抓取）</option>'
            . '<option value="sitemap">从 sitemap.xml 采集（按站点地图清单抓取）</option>'
            . '</select><p class="text-xs text-slate-400 mt-1" id="scan_mode_hint">自动发现同域链接，适合结构清晰的网站。</p></div>'
            . '<div class="mb-4"><label class="block text-xs text-slate-500 mb-1.5" id="scan_url_label">起始 URL</label><input name="url" id="scan_url" class="' . ic() . '" placeholder="https://www.example.com/" required></div>'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">访问速度</label><select name="speed" class="' . ic() . '">'
            . '<option value="normal">正常 · 1-2秒/页</option>'
            . '<option value="slow">慢速 · 2.5-4秒/页（遇403用此项）</option>'
            . '<option value="slower">极慢 · 4-6秒/页</option>'
            . '</select><p class="text-xs text-slate-400 mt-1">遇到 403/429 拦截请切换更慢档位重试。</p></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">遵守 robots.txt 规则</label>'
            . '<label class="flex items-center gap-2 mt-2 text-sm text-slate-700"><input type="checkbox" name="respect_robots" value="1" checked class="rounded border-slate-300"> 遵守（推荐）</label>'
            . '<p class="text-xs text-slate-400 mt-1">自动跳过 robots.txt 声明禁止的路径。</p></div></div>'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-4">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">最大抓取页数（默认30）</label><input name="max_pages" type="number" value="30" class="' . ic() . '"></div>'
            . '<div id="scan_depth_field"><label class="block text-xs text-slate-500 mb-1.5">链接深入层级（默认3）</label><input name="depth" type="number" value="3" class="' . ic() . '"></div></div>'
            . '<p class="text-xs text-slate-400 mt-3 mb-0" id="scan_mode_note">自动排除后台/登录/购物车路径与图片、PDF 等静态文件；仅限同域名；UA 随机轮换、失败自动退避重试。</p>'
            . '<div class="mt-5"><button class="' . bc() . '" id="miniScanBtn">⇩ 开始扫描</button></div>'
            . '<div id="miniScanProgress" class="mt-4 hidden">'
            . '<div class="flex justify-between text-xs text-slate-500 mb-1"><span id="miniScanText">正在分批扫描…</span><span id="miniScanNum"></span></div>'
            . '<div class="w-full h-2 rounded-full bg-slate-100 overflow-hidden"><div id="miniScanBar" class="h-2 bg-blue-600 rounded-full" style="width:0%"></div></div>'
            . '<p class="text-xs text-slate-400 mt-1.5 mb-0">分小批抓取，每批几秒，过程中请勿关闭页面。</p></div>'
            . '</form></div>';
        echo '</div>'; // panel scan 结束
        // sitemap 模式联动：切换提示文案并隐藏「链接深入层级」
        echo '<script>(function(){var s=document.getElementById("scan_mode");if(!s){return;}'
            . 'function sync(){var sm=(s.value==="sitemap");'
            . 'var l=document.getElementById("scan_url_label");if(l){l.textContent=sm?"站点首页 URL（自动探测 sitemap）":"起始 URL";}'
            . 'var d=document.getElementById("scan_depth_field");if(d){d.style.display=sm?"none":"";}'
            . 'var h=document.getElementById("scan_mode_hint");if(h){h.textContent=sm?"读取 robots.txt 声明或常见 sitemap 路径，按清单逐条抓取，不再沿链接扩散。":"自动发现同域链接，适合结构清晰的网站。";}'
            . 'var n=document.getElementById("scan_mode_note");if(n){n.textContent=sm?"按 sitemap 清单抓取，自动排除静态资源；仅同域；UA 随机轮换、失败退避重试。":"自动排除后台/登录/购物车路径与图片、PDF 等静态文件；仅限同域名；UA 随机轮换、失败自动退避重试。";}'
            . '}s.addEventListener("change",sync);sync();})();</script>';
        if ($hasReport) {
            $report = json_decode(FileWriter::read('scan', 'report.json'), true) ?: [];
            $ext = json_decode(FileWriter::read('scan', 'extracted.json'), true) ?: [];
            echo '<div class="mini-migrate-panel" data-panel="report" style="display:none">';
            echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">'
                . '<h2 class="text-sm font-semibold text-slate-800 mb-4 pl-3 border-l-4 border-blue-600">扫描报告</h2>'
                . '<p class="text-xs text-slate-400 mb-4 pl-3">来源：' . e($report['source_url'] ?? '—') . (($report['base_host'] ?? '') ? ' · 主机 ' . e($report['base_host']) : '') . ' · ' . e($report['scan_time'] ?? '') . (($report['speed_mode'] ?? '') ? ' · ' . e(['normal'=>'正常','slow'=>'慢速','slower'=>'极慢'][$report['speed_mode']] ?? $report['speed_mode']) . '速度' : '') . (($report['scan_mode'] ?? '') ? ' · 方式 ' . e($report['scan_mode'] === 'sitemap' ? 'sitemap 清单' : '链接发现') : '') . (($report['sitemap_url'] ?? '') ? ' · sitemap ' . e($report['sitemap_url']) : '') . '</p>'
                . '<div class="grid grid-cols-2 md:grid-cols-3 gap-4">'
                . '<div class="bg-slate-50 rounded-lg p-4"><div class="text-xs text-slate-500">成功抓取</div><div class="text-2xl font-extrabold mt-1 text-emerald-600">' . e($report['success'] ?? $report['pages_extracted'] ?? 0) . '</div></div>'
                . '<div class="bg-slate-50 rounded-lg p-4"><div class="text-xs text-slate-500">失败</div><div class="text-2xl font-extrabold mt-1 ' . ((int)($report['failed'] ?? 0) > 0 ? 'text-red-600' : 'text-slate-900') . '">' . e($report['failed'] ?? 0) . '</div></div>'
                . '<div class="bg-slate-50 rounded-lg p-4"><div class="text-xs text-slate-500">跳过</div><div class="text-2xl font-extrabold mt-1 text-amber-600">' . e($report['skipped'] ?? 0) . '</div></div>'
                . '<div class="bg-slate-50 rounded-lg p-4"><div class="text-xs text-slate-500">发现页面</div><div class="text-2xl font-extrabold mt-1 text-slate-900">' . e($report['pages_found'] ?? 0) . '</div></div>'
                . (($report['scan_mode'] ?? '') === 'sitemap' ? '<div class="bg-slate-50 rounded-lg p-4"><div class="text-xs text-slate-500">sitemap URL</div><div class="text-2xl font-extrabold mt-1 text-slate-900">' . e($report['sitemap_urls_found'] ?? 0) . '</div></div>' : '')
                . '<div class="bg-slate-50 rounded-lg p-4"><div class="text-xs text-slate-500">成功提取</div><div class="text-2xl font-extrabold mt-1 text-slate-900">' . e($report['pages_extracted'] ?? 0) . '</div></div>'
                . '<div class="bg-slate-50 rounded-lg p-4"><div class="text-xs text-slate-500">GEO 完整度</div><div class="text-xl font-extrabold mt-2 ' . (!empty($report['geo_complete']) ? 'text-emerald-600' : 'text-amber-600') . '">' . (!empty($report['geo_complete']) ? '完整' : '待补全') . '</div></div>'
                . '</div>';
            if (!empty($report['missing_fields'])) {
                echo '<p class="text-sm mt-4 mb-1">缺失项：</p><ul class="list-disc list-inside text-sm text-slate-600">';
                foreach ($report['missing_fields'] as $mf) { echo '<li>' . e($mf) . '</li>'; }
                echo '</ul>';
            }
            $contacts = $ext['contacts'] ?? [];
            echo '<p class="text-xs text-slate-400 mt-3">联系方式：电话 ' . e($contacts['phone'] ?: '—') . ' · 邮箱 ' . e($contacts['email'] ?: '—') . ' · 地址 ' . e($contacts['address'] ?: '—') . '</p>';
            // 失败 / 跳过明细（带兜底建议）
            if (!empty($report['failed_list']) || !empty($report['skipped_list'])) {
                echo '<div class="mt-4 rounded-lg border border-slate-200 overflow-hidden">'
                    . '<div class="bg-slate-50 px-4 py-2 text-xs font-semibold text-slate-600">抓取异常明细</div>'
                    . '<ul class="divide-y divide-slate-100 text-sm">';
                foreach (($report['failed_list'] ?? []) as $f) {
                    echo '<li class="px-4 py-2.5"><span class="text-red-600 font-semibold">✗ 失败</span> <code class="text-xs break-all">' . e($f['url'] ?? '') . '</code>'
                        . '<div class="text-xs text-slate-500 mt-0.5">' . e($f['error'] ?? '') . (($f['fallback'] ?? '') ? ' → ' . e($f['fallback']) : '') . '</div></li>';
                }
                foreach (($report['skipped_list'] ?? []) as $s) {
                    $why = ($s['skipped'] ?? '') === 'robots' ? 'robots.txt 禁止' : '命中排除路径';
                    echo '<li class="px-4 py-2.5"><span class="text-amber-600 font-semibold">⏸ 跳过</span> <code class="text-xs break-all">' . e($s['url'] ?? '') . '</code>'
                        . '<span class="text-xs text-slate-500"> · ' . e($why) . '</span></li>';
                }
                echo '</ul></div>'
                    . '<p class="text-xs text-slate-400 mt-2 mb-0">💡 失败或跳过的页面：可切「慢速/极慢」重试，或直接在浏览器打开该页，复制内容到「企业内容」手动录入。</p>';
            }
            if (isset($ext['pages']) && $ext['pages']) {
                echo '<h2 class="text-sm font-semibold text-slate-800 mt-5 mb-3">提取页面（前 10）</h2>'
                    . '<div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="bg-slate-50 text-slate-500">'
                    . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">标题</th>'
                    . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">URL</th>'
                    . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">摘要</th></tr></thead><tbody>';
                foreach (array_slice($ext['pages'], 0, 10) as $pg) {
                    echo '<tr class="hover:bg-slate-50"><td class="px-4 py-2.5 border-b border-slate-100">' . e($pg['title']) . '</td>'
                        . '<td class="px-4 py-2.5 border-b border-slate-100"><code class="text-xs bg-slate-100 px-1.5 py-0.5 rounded break-all">' . e($pg['url']) . '</code></td>'
                        . '<td class="px-4 py-2.5 border-b border-slate-100">' . e($pg['summary']) . '</td></tr>';
                }
                echo '</tbody></table></div>';
            }
            if (FileWriter::exists('scan', 'redirects.json')) {
                $redirs = json_decode(FileWriter::read('scan', 'redirects.json'), true) ?: [];
                if (!empty($redirs)) {
                    echo '<h2 class="text-sm font-semibold text-slate-800 mt-5 mb-3">旧 URL → 新 URL 301 重定向（' . count($redirs) . ' 条）</h2>'
                        . '<p class="text-xs text-slate-400 mb-2">导入后旧站地址自动 301 跳转到新地址，保住 SEO 权重与外链。规则已写入 storage/config/redirects.conf，由 nginx 自动 include。</p>'
                        . '<div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="bg-slate-50 text-slate-500">'
                        . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">旧站地址</th>'
                        . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">新站地址</th></tr></thead><tbody>';
                    foreach ($redirs as $rsrc => $rdst) {
                        echo '<tr class="hover:bg-slate-50"><td class="px-4 py-2.5 border-b border-slate-100"><code class="text-xs bg-slate-100 px-1.5 py-0.5 rounded break-all">' . e((string) $rsrc) . '</code></td>'
                            . '<td class="px-4 py-2.5 border-b border-slate-100"><code class="text-xs bg-blue-50 text-blue-700 px-1.5 py-0.5 rounded break-all">' . e((string) $rdst) . '</code></td></tr>';
                    }
                    echo '</tbody></table></div>';
                }
            }
            echo '<div class="flex flex-wrap items-center gap-3 mt-5">'
                . '<form method="post" class="m-0" id="migrateImportForm" onsubmit="return miniConfirmImport(this);">'
                . '<input type="hidden" name="do" value="migrate_import">'
                . '<input type="hidden" name="keep_existing" value="0">'
                . '<label class="flex items-center gap-2 text-sm text-slate-600 mr-1"><input type="checkbox" name="keep_existing" value="1" checked class="rounded border-slate-300"> 保留未被覆盖的旧页面</label>'
                . '<label class="flex items-center gap-2 text-sm text-red-700 mr-1"><input type="checkbox" name="confirm_overwrite" id="confirm_overwrite" value="1" class="rounded border-red-400"> 我已了解覆盖风险，确认执行</label>'
                . '<button class="' . bc('primary') . '">导入到当前站点并发布</button></form>'
                . '<form method="post" class="m-0"><input type="hidden" name="do" value="migrate_build"><button class="' . bc('ok') . '">生成完整新站包</button></form>';
            if (FileWriter::exists('output', 'index.html')) {
                echo '<a href="../storage/output/"><button class="' . bc('ghost') . '">查看输出目录</button></a>';
            }
            echo '</div>'
                . '<p class="text-xs text-slate-400 mt-2 mb-0">「导入到当前站点并发布」：按 URL 映射把扫描结果写入内容库（首页/关于/联系/FAQ + 产品/服务/案例/文章），覆盖前自动备份原内容并重建索引，前台立即生效，同时同步重生成静态包。默认勾选「保留未被覆盖的旧页面」——旧站没有的页面（如 FAQ、关于）会原样保留，不至于前台 404；取消勾选则清空内容库，站点结构与旧站完全一致。「生成完整新站包」则只导出独立静态包到 storage/output/，不影响前台。</p>'
                . '</div>';
            // P3：静态包为纯 HTML，去版权状态在导出那一刻固化，重新导出即刷新
            echo '<div class="flex items-start gap-2 mt-3 px-3 py-2 rounded-lg text-xs bg-slate-50 border border-slate-200 text-slate-600">'
                . '<span>ℹ️</span><span>静态包按<strong>导出当下的授权状态</strong>生成：'
                . (\Mini\License\Branding::removed()
                    ? '当前已获商业授权，产物页脚不含系统署名。'
                    : '当前为免费版，产物页脚保留系统署名；激活商业授权后重新导出即可去除。')
                . '静态包是纯 HTML、无法运行时验签，授权状态变化后请重新导出。</span></div>';
            echo '</div>'; // panel report 结束
        }
        // ===== 步骤3：内容映射与填充（AI 分析 → 预览 → 草稿 → 人工发布）=====
        if ($hasExtracted) {
            $mapping = json_decode(FileWriter::read('temp', 'mapping.json'), true) ?: [];
            $mappedCount = is_array($mapping) ? count($mapping) : 0;
            echo '<div class="mini-migrate-panel" data-panel="map" style="display:none">';
            echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mt-5 shadow-sm">'
                . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-2 pl-3 border-l-4 border-blue-600">步骤3 · 智能填充新站栏目</h2>'
                . '<p class="text-xs text-slate-400 mb-4 pl-3">AI 分析旧站内容 → 预览映射建议 → 勾选采纳 → 仅写入草稿区 storage/temp/drafts/，不会覆盖现有内容。发布需到「企业内容 → 待审核」逐条人工确认。</p>'
                . '<form method="post" class="m-0"><input type="hidden" name="do" value="map_analyze">'
                . '<button class="' . bc('ghost') . '">🔍 ' . ($mappedCount ? '重新 AI 分析' : '开始 AI 分析并生成映射建议') . '</button></form>'
                // AI 补生成：旧站往往缺少案例/动态，可按站点信息生成草稿补齐
                . '<div class="mt-4 pt-4 border-t border-slate-100">'
                . '<p class="text-xs text-slate-500 mb-2">旧站通常缺少客户案例与行业动态。可按当前站点信息 AI 补生成，写入草稿区待审核：</p>'
                . '<form method="post" class="flex flex-wrap items-end gap-3" onsubmit="return confirm(\'确认 AI 补生成到草稿库吗？不会直接上线。\');">'
                . '<input type="hidden" name="do" value="ai_gen_draft">'
                . '<div><label class="block text-xs text-slate-500 mb-1.5">类型</label><select name="kind" class="' . ic() . '"><option value="case">客户案例</option><option value="article">行业动态</option></select></div>'
                . '<div><label class="block text-xs text-slate-500 mb-1.5">篇数</label><select name="count" class="' . ic() . '"><option value="1">1 篇</option><option value="3" selected>3 篇</option><option value="5">5 篇</option><option value="10">10 篇</option></select></div>'
                . '<button class="' . bc('ok') . '">✨ AI 补生成到草稿库</button></form></div>';
            if ($mappedCount) {
                echo '<form method="post" class="mt-4" onsubmit="return confirm(\'确认把选中项写入草稿库吗？不会覆盖正式内容。\');">'
                    . '<input type="hidden" name="do" value="map_write_draft">'
                    . '<div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="bg-slate-50 text-slate-500">'
                    . '<th class="text-left font-semibold px-3 py-2.5 border-b border-slate-200">采纳</th>'
                    . '<th class="text-left font-semibold px-3 py-2.5 border-b border-slate-200">旧站内容源</th>'
                    . '<th class="text-left font-semibold px-3 py-2.5 border-b border-slate-200">新站目标栏目</th>'
                    . '<th class="text-left font-semibold px-3 py-2.5 border-b border-slate-200">置信度</th>'
                    . '<th class="text-left font-semibold px-3 py-2.5 border-b border-slate-200">预览 / 状态</th></tr></thead><tbody>';
                foreach ($mapping as $i => $m) {
                    if (!is_array($m)) { continue; }
                    $skip = (($m['target_type'] ?? '') === 'skip');
                    echo '<tr class="hover:bg-slate-50">'
                        . '<td class="px-3 py-2.5 border-b border-slate-100">'
                        . ($skip ? '<span class="text-xs text-slate-400">跳过</span>'
                                : '<input type="checkbox" name="selected[]" value="' . e((string) $i) . '" class="map-pick w-4 h-4 accent-blue-600">')
                        . '</td>'
                        . '<td class="px-3 py-2.5 border-b border-slate-100">' . e($m['source_title'] ?? '') . '<div class="text-xs text-slate-400 break-all">' . e($m['source_url'] ?? '') . '</div></td>'
                        . '<td class="px-3 py-2.5 border-b border-slate-100"><code class="text-xs bg-slate-100 px-1.5 py-0.5 rounded">' . e($m['target_path'] ?: '不导入') . '</code>'
                        . '<div class="text-xs text-slate-400 mt-0.5">' . e($m['reason'] ?? '') . '</div></td>'
                        . '<td class="px-3 py-2.5 border-b border-slate-100">' . e((int) ($m['confidence'] ?? 0)) . '%'
                        . (!empty($m['ai_enhanced']) ? ' <span class="text-xs text-blue-600">AI</span>' : '') . '</td>'
                        . '<td class="px-3 py-2.5 border-b border-slate-100">'
                        . (!empty($m['exists']) ? '<span class="text-xs text-amber-600">目标已存在 · 需预览差异</span>' : '<span class="text-xs text-emerald-600">新建草稿</span>')
                        . '<details class="mt-1"><summary class="cursor-pointer text-xs text-blue-600">预览</summary>'
                        . '<pre class="text-xs text-slate-500 whitespace-pre-wrap mt-1">' . e((string) ($m['preview'] ?? '')) . '</pre></details>'
                        . '</td></tr>';
                }
                echo '</tbody></table></div>'
                    . '<div class="flex flex-wrap items-center gap-3 mt-4">'
                    . '<button type="button" class="' . bc('ghost') . '" onclick="document.querySelectorAll(\'.map-pick\').forEach(function(c){c.checked=true;});">全选采纳</button>'
                    . '<button type="button" class="' . bc('ghost') . '" onclick="document.querySelectorAll(\'.map-pick\').forEach(function(c){c.checked=false;});">全跳过</button>'
                    . '<button class="' . bc('ok') . '">📥 写入草稿库</button></div>'
                    . '</form>';
            }
            echo '</div>';
            echo '</div>'; // panel map 结束
        }
        echo '<script>'
            . 'function miniScanPost(body){return fetch("index.php",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded;charset=UTF-8","X-Requested-With":"XMLHttpRequest"},body:body}).then(function(r){return r.json();});}'
            . 'function miniStartScan(f){'
            . 'var btn=document.getElementById("miniScanBtn"),box=document.getElementById("miniScanProgress");'
            . 'var bar=document.getElementById("miniScanBar"),txt=document.getElementById("miniScanText"),num=document.getElementById("miniScanNum");'
            . 'if(!btn||!box)return true;'
            . 'btn.disabled=true;box.classList.remove("hidden");bar.style.width="2%";txt.textContent="正在启动扫描…";num.textContent="";'
            . 'var p=new URLSearchParams();new FormData(f).forEach(function(v,k){p.append(k,v);});'
            . 'miniScanPost(p.toString()).then(function(d){'
            . 'if(!d||!d.ok)throw new Error((d&&d.error)||"启动失败");'
            . 'miniScanStep(d,bar,txt,num,btn);'
            . '}).catch(function(err){btn.disabled=false;txt.textContent="扫描失败："+err.message;});'
            . 'return false;}'
            . 'function miniScanStep(d,bar,txt,num,btn){'
            . 'var pct=Math.min(100,Math.round((d.fetched||0)*100/Math.max(1,d.total||1)));'
            . 'bar.style.width=Math.max(pct,3)+"%";txt.textContent=d.done?"扫描完成，正在生成报告…":"正在分批扫描…";'
            . 'num.textContent=(d.fetched||0)+" / "+(d.total||0);'
            . 'if(d.done){if(d.redirect){location.href=d.redirect;}else{btn.disabled=false;txt.textContent="完成";}return;}'
            . 'setTimeout(function(){miniScanPost("do=scan_step").then(function(r){'
            . 'if(!r||!r.ok)throw new Error((r&&r.error)||"扫描中断");'
            . 'miniScanStep(r,bar,txt,num,btn);'
            . '}).catch(function(err){btn.disabled=false;txt.textContent="扫描失败："+err.message;});},250);}'
            . '</script>';
        echo '<script>(function(){'
            . 'var nav=document.getElementById("miniMigrateTabs");'
            . 'var btns=nav?nav.querySelectorAll("button[data-tab]"):[];'
            . 'var panels=document.querySelectorAll(".mini-migrate-panel");'
            . 'if(!nav||!btns.length||!panels.length)return;'
            . 'function show(name){'
            . 'panels.forEach(function(p){p.style.display=(p.getAttribute("data-panel")===name)?"":"none";});'
            . 'btns.forEach(function(b){var on=b.getAttribute("data-tab")===name;'
            . 'b.className=on?"px-3 py-2 rounded-lg text-sm bg-blue-600 text-white shadow-sm":"px-3 py-2 rounded-lg text-sm text-slate-500 hover:bg-slate-50";});'
            . 'try{sessionStorage.setItem("miniMigrateTab",name);}catch(e){}'
            . '}'
            . 'btns.forEach(function(b){b.addEventListener("click",function(){show(b.getAttribute("data-tab"));});});'
            . 'var last="scan";try{last=sessionStorage.getItem("miniMigrateTab")||"scan";}catch(e){}'
            . 'var ok=false;btns.forEach(function(b){if(b.getAttribute("data-tab")===last)ok=true;});if(!ok)last="scan";'
            . 'show(last);'
            . '})();</script>';
        footerHtml();
