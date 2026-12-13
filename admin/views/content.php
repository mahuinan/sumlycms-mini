<?php
if (!defined('MINI_ADMIN_VIEW_ENTRY')) { http_response_code(403); exit; }
        headerHtml('content');
        $cTab = (($_GET['tab'] ?? '') === 'drafts') ? 'drafts' : 'live';
        // 内容类型筛选：按 type 分门别类（白名单，避免注入）
        $cType = (string) ($_GET['type'] ?? '');
        $knownTypes = ['article', 'product', 'service', 'case', 'page', 'faq', 'home'];
        if (!in_array($cType, $knownTypes, true)) { $cType = ''; }
        $typeCounts = [];
        foreach ($index as $en) {
            $tt = (string) ($en['type'] ?? 'page');
            $typeCounts[$tt] = ($typeCounts[$tt] ?? 0) + 1;
        }
        $draftMapper = \Mini\ContentMapper::fromConfig($config);
        $draftRows = $draftMapper->draftList();
        // 一级标签：正式内容 / 待审核草稿
        echo '<div class="flex items-center gap-2 mb-5">'
            . '<a href="index.php?a=content"><button class="' . ($cTab === 'live' ? bc() : bc('ghost')) . '">正式内容</button></a>'
            . '<a href="index.php?a=content&tab=drafts"><button class="' . ($cTab === 'drafts' ? bc() : bc('ghost')) . '">待审核草稿'
            . ($draftRows ? '（' . count($draftRows) . '）' : '') . '</button></a></div>';
        // 二级标签：仅正式内容下显示的类型筛选（带数量，只列有内容的类型）
        if ($cTab === 'live') {
            echo '<div class="flex items-center gap-2 mb-5 flex-wrap">'
                . '<span class="text-xs text-slate-400 mr-1">按类型查看：</span>'
                . '<a href="index.php?a=content"><button class="' . ($cType === '' ? bc('sm') : bc('sm-ghost')) . '">全部（' . count($index) . '）</button></a>';
            foreach ($knownTypes as $tt) {
                if (empty($typeCounts[$tt])) { continue; }
                echo '<a href="index.php?a=content&type=' . $tt . '"><button class="'
                    . ($cType === $tt ? bc('sm') : bc('sm-ghost')) . '">' . e(typeName($tt)) . '（' . $typeCounts[$tt] . '）</button></a>';
            }
            echo '</div>';
        }
        if (isset($_GET['ok'])) {
            $okMsg = ['saved'=>'内容已保存','deleted'=>'已删除','uploaded'=>'图片已上传','published'=>'草稿已发布到正式内容','draftsaved'=>'草稿修改已保存','draftdeleted'=>'草稿已删除','aigen'=>'AI 生成成功，已写入草稿库（待审核）','approved'=>'已通过审核，前台继续显示','reverted'=>'已驳回，内容还原为生成前版本'];
            $okExtra = isset($_GET['n']) ? ' 共 ' . (int) $_GET['n'] . ' 篇' : '';
            $okExtra .= isset($_GET['f']) ? '（' . (int) $_GET['f'] . ' 篇失败）' : '';
            echo '<div class="flex items-start gap-2 mb-5 px-4 py-3 rounded-lg text-sm bg-emerald-50 border border-emerald-200 text-emerald-700"><span>✓</span><span>' . e($okMsg[$_GET['ok']] ?? '操作成功') . e($okExtra) . '</span></div>';
        }
        if (isset($_GET['err'])) {
            $errMsg = ['review'=>'目标已存在，请展开差异预览并勾选确认覆盖','publish'=>'发布失败，请重试','draftsave'=>'草稿保存失败','slug'=>'slug 与其他内容重复','protected'=>'首页等固定内容不可删除','upload'=>'上传失败','bad'=>'参数错误','exists'=>'目标已存在','aigen'=>'AI 生成失败','review_revert'=>'驳回失败，找不到原文备份或内容文件'];
            $errExtra = isset($_GET['m']) ? '：' . e(substr((string) $_GET['m'], 0, 120)) : '';
            echo '<div class="flex items-start gap-2 mb-5 px-4 py-3 rounded-lg text-sm bg-red-50 border border-red-200 text-red-700"><span>✕</span><span>' . e($errMsg[$_GET['err']] ?? '操作失败') . e($errExtra) . '</span></div>';
        }
        if ($cTab === 'drafts') {
            echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">'
                . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-3 pl-3 border-l-4 border-blue-600">待审核草稿（' . count($draftRows) . '）</h2>'
                . '<p class="text-xs text-slate-400 mb-4 pl-3">这里的内容来自旧站迁移映射或 AI 生成，尚未进入正式内容区。可查看差异、调整正文、删除或确认发布；确认发布才会写入 storage/content/。</p>';
            // ===== AI 从零生成案例/动态（写入本草稿区，需人工审核）=====
            $aiReady = \Mini\AIClient::fromConfig($config)->available();
            if (!$aiReady) {
                echo '<div class="flex items-center justify-between gap-3 mb-5 px-4 py-3 rounded-lg text-sm bg-amber-50 border border-amber-200 text-amber-800">'
                    . '<span>AI 还没配，案例和动态生成用不了。手动写、手动发都不影响。</span>'
                    . '<a href="index.php?a=settings&amp;tab=ai" class="shrink-0"><button type="button" class="bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold rounded-lg px-3 py-1.5">去配置 AI →</button></a>'
                    . '</div>';
            }
            echo '<div class="border border-blue-200 bg-blue-50/60 rounded-lg p-4 mb-5">'
                . '<h3 class="text-sm font-semibold text-slate-800 m-0 mb-2">🤖 AI 生成案例 / 动态</h3>'
                . '<p class="text-xs text-slate-500 mb-3">按站点公司信息自动生成内容，仅写入草稿区，不会直接上线；生成后可在下方逐条审核、编辑、发布。</p>'
                . '<form method="post" class="flex flex-wrap items-end gap-3" onsubmit="return confirm(\'确认用 AI 生成内容到草稿库吗？不会直接上线。\');">'
                . '<input type="hidden" name="do" value="ai_gen_draft">'
                . '<div><label class="block text-xs text-slate-500 mb-1.5">内容类型</label>'
                . '<select name="kind" class="' . ic() . '"><option value="case">客户案例</option><option value="article">行业动态</option></select></div>'
                . '<div><label class="block text-xs text-slate-500 mb-1.5">生成篇数</label>'
                . '<select name="count" class="' . ic() . '"><option value="1">1 篇</option><option value="3" selected>3 篇</option><option value="5">5 篇</option><option value="10">10 篇</option></select></div>'
                . '<button ' . ($aiReady ? '' : 'disabled ') . 'class="' . bc() . '">✨ 生成到草稿库</button>'
                . '</form></div>';
            if (!$draftRows) {
                echo '<p class="text-sm text-slate-500 py-8 text-center">暂无待审核草稿。可用上方 AI 生成，或到「旧站迁移 → 步骤3」生成映射建议并写入草稿库。</p>';
            }
            foreach ($draftRows as $d) {
                $body = $draftMapper->draftBody((string) $d['name']);
                echo '<div class="border border-slate-200 rounded-lg p-4 mb-3">'
                    . '<div class="flex flex-wrap items-center gap-2 mb-2">'
                    . '<span class="font-medium text-sm text-slate-800">' . e($d['source_title'] ?? '') . '</span>'
                    . '<span class="text-xs text-slate-400">→</span>'
                    . '<code class="text-xs bg-slate-100 px-1.5 py-0.5 rounded">' . e($d['target_path'] ?? '') . '</code>'
                    . (!empty($d['needs_review']) ? '<span class="text-xs text-amber-600">目标已存在 · 需确认覆盖</span>' : '<span class="text-xs text-emerald-600">新建</span>')
                    . '<span class="text-xs text-slate-400">置信度 ' . e((int) ($d['confidence'] ?? 0)) . '%</span></div>'
                    . '<details class="mt-2"><summary class="cursor-pointer text-xs text-blue-600">查看 / 编辑草稿正文</summary>'
                    . '<form method="post" class="mt-2"><input type="hidden" name="do" value="draft_save"><input type="hidden" name="name" value="' . e((string) $d['name']) . '">'
                    . '<textarea name="body" rows="10" class="w-full border border-slate-300 rounded-lg p-3 text-xs font-mono">' . e($body) . '</textarea>'
                    . '<button class="' . bc('sm-ghost') . ' mt-2">保存草稿修改</button></form></details>';
                if (!empty($d['diff'])) {
                    echo '<details class="mt-2"><summary class="cursor-pointer text-xs text-amber-600">预览差异（现有 vs 建议）</summary>'
                        . '<pre class="text-xs text-slate-500 whitespace-pre-wrap bg-slate-50 rounded-lg p-3 mt-2">' . e((string) $d['diff']) . '</pre></details>';
                }
                echo '<div class="flex flex-wrap items-center gap-2 mt-3">'
                    . '<form method="post" class="m-0" onsubmit="return confirm(\'' . (!empty($d['needs_review']) ? '目标内容已存在，确认用草稿覆盖吗？此操作不可自动撤销（原内容可从备份恢复）。' : '确认发布此草稿到正式内容吗？') . '\');">'
                    . '<input type="hidden" name="do" value="draft_publish"><input type="hidden" name="name" value="' . e((string) $d['name']) . '">'
                    . (!empty($d['needs_review']) ? '<input type="hidden" name="confirm_overwrite" value="1">' : '')
                    . '<button class="' . bc('sm-ok') . '">确认发布</button></form>'
                    . '<form method="post" class="m-0" onsubmit="return confirm(\'确认删除此草稿？\');">'
                    . '<input type="hidden" name="do" value="draft_delete"><input type="hidden" name="name" value="' . e((string) $d['name']) . '">'
                    . '<button class="' . bc('sm-danger') . '">删除草稿</button></form>'
                    . '</div></div>';
            }
            echo '</div>';
        } else {
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-4 pl-3 border-l-4 border-blue-600">新增内容</h2>'
            . '<form method="post" class="flex flex-wrap items-center gap-3">'
            . '<input type="hidden" name="do" value="new_content">'
            . '<select name="type" id="ncType" class="border border-slate-300 rounded-lg bg-white px-3 py-2.5 text-sm focus:outline-none focus:border-blue-500">'
            . '<option value="article"' . ($cType === 'article' ? ' selected' : '') . '>文章</option>'
            . '<option value="product"' . ($cType === 'product' ? ' selected' : '') . '>产品</option>'
            . '<option value="service"' . ($cType === 'service' ? ' selected' : '') . '>服务</option>'
            . '<option value="case"' . ($cType === 'case' ? ' selected' : '') . '>案例</option>'
            . '<option value="page"' . ($cType === 'page' ? ' selected' : '') . '>单页</option>'
            . '<option value="faq"' . ($cType === 'faq' ? ' selected' : '') . '>FAQ</option></select>'
            . '<input name="title" id="ncTitle" placeholder="标题" class="border border-slate-300 rounded-lg px-3.5 py-2.5 text-sm focus:outline-none focus:border-blue-500 w-52" required>'
            . '<span id="ncSlugWrap"><input name="slug" id="ncSlug" placeholder="slug（留空自动生成）" class="border border-slate-300 rounded-lg px-3.5 py-2.5 text-sm focus:outline-none focus:border-blue-500 w-44"></span>'
            . '<button class="' . bc() . '">新增</button></form>'
            . '<div class="text-xs text-slate-400 mt-2 w-full">💡 FAQ 为单页聚合：新增将打开「常见问题」编辑页，可在此添加多条问答（每条格式：<code>### 问题</code> + 下一行答案），前台 /faq 与结构化数据会同步更新。</div>'
            . '<script>(function(){var t=document.getElementById("ncType"),ti=document.getElementById("ncTitle"),sw=document.getElementById("ncSlugWrap"),s=document.getElementById("ncSlug");if(!t)return;function f(){var faq=t.value==="faq";if(sw)sw.style.display=faq?"none":"";if(ti){ti.required=!faq;ti.placeholder=faq?"问题标题（可选）":"标题";}}t.addEventListener("change",f);f();})();</script></div>';
        $listTitle = $cType === '' ? '全部内容' : typeName($cType) . '列表';
        $reviewRows = reviewState();
        $pendingCount = 0;
        foreach ($reviewRows as $rv) { if (($rv['status'] ?? '') === 'pending') { $pendingCount++; } }
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm overflow-x-auto">'
            . '<h2 class="text-sm font-semibold text-slate-800 mb-2 pl-3 border-l-4 border-blue-600">' . e($listTitle) . '（' . ($cType === '' ? count($index) : ($typeCounts[$cType] ?? 0)) . '）</h2>'
            . ($pendingCount ? '<p class="text-xs text-amber-600 mb-3 pl-3">有 ' . $pendingCount . ' 条 AI 生成内容已在前台显示，等你审核。审核不通过会还原成生成前的版本。</p>' : '')
            . '<table class="w-full text-sm"><thead><tr class="bg-slate-50 text-slate-500">'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">标题</th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">类型</th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">slug</th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">文件</th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">审核</th>'
            . '<th class="text-left font-semibold px-4 py-2.5 border-b border-slate-200">操作</th></tr></thead><tbody>';
        foreach ($index as $en) {
            if ($cType !== '' && (string) ($en['type'] ?? 'page') !== $cType) { continue; }
            $rv = $reviewRows[$en['file']] ?? null;
            $rvStatus = $rv['status'] ?? '';
            echo '<tr class="hover:bg-slate-50"><td class="px-4 py-2.5 border-b border-slate-100">' . e($en['title']) . '</td>'
                . '<td class="px-4 py-2.5 border-b border-slate-100">' . e(typeName($en['type'])) . '</td>'
                . '<td class="px-4 py-2.5 border-b border-slate-100">' . e($en['slug']) . '</td>'
                . '<td class="px-4 py-2.5 border-b border-slate-100"><code class="text-xs bg-slate-100 px-1.5 py-0.5 rounded">' . e($en['file']) . '</code></td>'
                . '<td class="px-4 py-2.5 border-b border-slate-100">';
            if ($rvStatus === 'pending') {
                echo '<div class="flex flex-wrap items-center gap-2"><span class="inline-block px-2 py-0.5 rounded-full text-xs bg-amber-100 text-amber-700">待审核</span>'
                    . '<form method="post" class="m-0"><input type="hidden" name="do" value="review_approve"><input type="hidden" name="file" value="' . e($en['file']) . '"><button class="' . bc('sm-ok') . '">通过</button></form>'
                    . '<form method="post" class="m-0" onsubmit="return miniConfirm(\'驳回后前台会还原成生成前的内容，确认？\')"><input type="hidden" name="do" value="review_reject"><input type="hidden" name="file" value="' . e($en['file']) . '"><button class="' . bc('sm-danger') . '">驳回</button></form></div>';
            } elseif ($rvStatus === 'approved') {
                echo '<span class="inline-block px-2 py-0.5 rounded-full text-xs bg-emerald-100 text-emerald-700">已审核</span>';
            } else {
                echo '<span class="text-xs text-slate-300">—</span>';
            }
            echo '</td><td class="px-4 py-2.5 border-b border-slate-100"><div class="flex items-center gap-2">'
                . '<a href="index.php?a=edit&file=' . urlencode($en['file']) . '"><button class="' . bc('sm') . '">编辑</button></a>';
            if (str_contains($en['file'], '/')) {
                echo '<form method="post" onsubmit="return miniConfirm(\'确认删除？\')" class="m-0"><input type="hidden" name="do" value="delete_content">'
                    . '<input type="hidden" name="file" value="' . e($en['file']) . '"><button class="' . bc('sm-danger') . '">删除</button></form>';
            }
            echo '</div></td></tr>';
        }
        echo '</tbody></table></div>';
        } // end else：正式内容标签
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-4 pl-3 border-l-4 border-blue-600">媒体库上传</h2>'
            . '<form method="post" enctype="multipart/form-data" class="flex flex-wrap items-center gap-3">'
            . '<input type="hidden" name="do" value="upload">'
            . '<input type="file" name="image" accept=".jpg,.jpeg,.png,.webp,.gif,.bmp" required class="text-sm">'
            . '<button class="' . bc() . '">上传</button></form>'
            . '<p class="text-xs text-slate-400 mt-3">上传后可直接复制图片地址使用。编辑内容时，封面图字段与正文编辑器均已内置上传按钮，无需在此单独上传。</p></div>';
        footerHtml();
