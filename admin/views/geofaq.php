<?php
if (!defined('MINI_ADMIN_VIEW_ENTRY')) { http_response_code(403); exit; }
use Mini\FileWriter;
use Mini\GeoFaq;
        headerHtml('geofaq');
        $__cfg = GeoFaq::config($site);
        $__items = $__cfg['items'];
        $__opts = GeoFaq::industryOptions();
        $__curInd = (string) ($site['industry_type'] ?? '');
        $__cv = is_array($site['industry_custom_vars'] ?? null) ? $site['industry_custom_vars'] : [];
        $__draft = json_decode(FileWriter::read('temp', 'geo_faq_draft.json'), true);
        $__hasDraft = is_array($__draft) && !empty($__draft['questions']);

        // 操作反馈
        $__ok = (string) ($_GET['ok'] ?? '');
        $__err = (string) ($_GET['err'] ?? '');
        $__msgs = [
            'generated'=>'已从模板生成预览，请在下方确认后入库', 'confirmed'=>'已入库',
            'draftcleared'=>'已清除预览草稿', 'itemsaved'=>'问答已保存', 'toggled'=>'启停状态已更新',
            'deleted'=>'问答已删除', 'cleared'=>'已清空全部问答', 'toggledall'=>'已批量更新启停状态',
            'settings'=>'设置已保存',
        ];
        if ($__ok !== '' && isset($__msgs[$__ok])) {
            $__detail = '';
            if ($__ok === 'confirmed') {
                $__detail = '（新增 ' . (int) ($_GET['add'] ?? 0) . ' · 更新 ' . (int) ($_GET['upd'] ?? 0) . ' · 跳过 ' . (int) ($_GET['skip'] ?? 0) . '）';
            }
            echo '<div class="bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 rounded-lg mb-5 text-sm">✓ ' . e($__msgs[$__ok]) . e($__detail) . '</div>';
        }
        $__errs = ['bad_ind'=>'行业类型无效', 'nodraft'=>'没有待确认的预览，请先生成', 'empty'=>'问题和答案不能为空'];
        if ($__err !== '' && isset($__errs[$__err])) {
            echo '<div class="bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-lg mb-5 text-sm">✗ ' . e($__errs[$__err]) . '</div>';
        }

        // 统计
        $__enabledCount = count(array_filter($__items, function ($it) { return !empty($it['enabled']); }));
        echo '<div class="flex items-center justify-between mb-5 flex-wrap gap-3">'
            . '<div><h2 class="text-base font-semibold text-slate-800 m-0">📍 行业 GEO 问答库</h2>'
            . '<p class="text-xs text-slate-500 mt-1 mb-0">共 ' . count($__items) . ' 条 · 已启用 ' . $__enabledCount . ' 条 · 当前行业：' . e($__opts[$__curInd] ?? '未选择') . '</p></div>'
            . '<div class="flex gap-2 flex-wrap">'
            . '<button type="button" onclick="document.getElementById(\'gfGenPanel\').scrollIntoView({behavior:\'smooth\'});" class="' . bc('ok') . '">🤖 从模板生成</button>'
            . '<button type="button" onclick="gfOpenEdit(\'\')" class="' . bc('') . '">➕ 手动添加</button>'
            . '<a href="index.php?geofaq_export=1" class="' . bc('sm-ghost') . '">⬇ 导出JSON</a>'
            . '</div></div>';

        // 设置卡片（启用开关）
        echo '<form method="post" class="bg-white rounded-xl border border-slate-200 p-4 mb-5 shadow-sm flex items-center gap-6 flex-wrap">'
            . '<input type="hidden" name="do" value="geofaq_settings">'
            . '<span class="text-sm font-medium text-slate-700">输出设置</span>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" name="gf_enabled" value="1"' . ($__cfg['enabled'] ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 启用（前台输出 + JSON-LD + llms.txt）</label>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" name="gf_auto" value="1"' . ($__cfg['auto_generate'] ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 自动生成提示词注入</label>'
            . '<button class="' . bc('sm') . '" type="submit">保存设置</button>'
            . '</form>';

        // 预览草稿确认区
        if ($__hasDraft) {
            echo '<div class="bg-amber-50 border border-amber-300 rounded-xl p-5 mb-5">'
                . '<div class="flex items-center justify-between mb-3"><h3 class="text-sm font-semibold text-amber-900 m-0">🤖 从模板生成 · 预览确认</h3>'
                . '<span class="text-xs text-amber-700">' . e($__draft['name'] ?? '') . ' · ' . count($__draft['questions']) . ' 条</span></div>'
                . '<p class="text-xs text-amber-800 mb-3">变量已替换。确认后才写入问答库；已有 ID 按「保留手动编辑项」策略合并。</p>'
                . '<div class="space-y-2 mb-4">';
            foreach ($__draft['questions'] as $dq) {
                $__unres = !empty($dq['unresolved']) ? ' <span class="text-red-600">⚠ 未替换：' . e(implode(',', $dq['unresolved'])) . '</span>' : '';
                $__viol = !empty($dq['violations']) ? ' <span class="text-red-600">⚠ 合规：' . e(implode(',', $dq['violations'])) . '</span>' : '';
                echo '<div class="bg-white rounded-lg p-3 text-sm"><div class="font-medium text-slate-800">Q：' . e($dq['q']) . $__unres . $__viol . '</div>'
                    . '<div class="text-slate-600 mt-1">A：' . e($dq['a']) . '</div></div>';
            }
            echo '</div><div class="flex gap-2">'
                . '<form method="post"><input type="hidden" name="do" value="geofaq_confirm"><input type="hidden" name="mode" value="merge">'
                . '<button class="' . bc('ok') . '" type="submit">✅ 确认生成并入库</button></form>'
                . '<form method="post"><input type="hidden" name="do" value="geofaq_draft_clear"><button class="' . bc('sm-ghost') . '" type="submit">取消</button></form>'
                . '</div></div>';
        }

        // 生成面板（行业 + 变量）
        // 字段说明与示例全部来自模板库配置 custom_fields（单一说明源），后台不写死任何变量
        $__cvDefs = GeoFaq::customFields();
        $__cvMeta = [];
        foreach ($__cvDefs as $__cvKey => $__cvDef) {
            $__cvMeta[$__cvKey] = [$__cvDef['label'], $__cvDef['desc'], $__cvDef['example']];
        }
        // 行业 → 该模板实际用到的变量，下发前端做联动（只显示用得到的字段）
        $__cvUsed = [];
        foreach ($__opts as $ik => $_iname) { $__cvUsed[$ik] = GeoFaq::usedCustomVars($ik); }
        echo '<div id="gfGenPanel" class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h3 class="text-sm font-semibold text-slate-800 mb-2 pl-3 border-l-4 border-blue-600">从行业模板生成问答</h3>'
            . '<div class="bg-slate-50 border border-slate-200 rounded-lg px-4 py-3 mb-4 text-xs text-slate-600 leading-relaxed">'
            . '<b class="text-slate-700">怎么填：</b>先选行业，下方只显示该行业模板真正用到的变量，按示例填写即可，留空则按模板默认或跳过。'
            . '「公司名 / 城市 / 电话 / 服务地区 / 营业时间 / 经营年限」等会自动取自站点资料，无需手动填写。'
            . '生成后需点「确认生成并入库」才会写入问答库。</div>'
            . '<form method="post"><input type="hidden" name="do" value="geofaq_generate">'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">'
            . '<div class="md:col-span-2"><label class="block text-xs text-slate-500 mb-1.5">行业类型</label>'
            . '<select name="industry_type" id="gfIndustry" class="' . ic() . '"><option value="">请选择行业</option>';
        foreach ($__opts as $ik => $iname) {
            echo '<option value="' . e($ik) . '"' . ($__curInd === $ik ? ' selected' : '') . '>' . e($iname) . '</option>';
        }
        echo '</select></div>';
        echo '<div id="gfNoCvTip" class="md:col-span-2 text-xs text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-lg px-3 py-2" style="display:none">'
            . '✓ 当前行业使用通用问答模板，无需填写任何专属变量，直接点下方「生成预览」即可。</div>';
        foreach ($__cvMeta as $ck => $cm) {
            echo '<div data-cv="' . $ck . '">'
                . '<label class="block text-xs text-slate-600 mb-1.5 font-medium">' . e($cm[0]) . ' <span class="font-normal text-slate-400">（{{' . $ck . '}}）</span></label>'
                . '<input name="cv_' . $ck . '" class="' . ic() . '" value="' . e((string) ($__cv[$ck] ?? '')) . '" placeholder="例：' . e($cm[2]) . '">'
                . '<p class="text-[11px] text-slate-400 mt-1 mb-0 leading-relaxed">' . e($cm[1]) . ' 例：' . e($cm[2]) . '。</p>'
                . '</div>';
        }
        echo '</div><div class="flex items-center gap-3 mt-4 flex-wrap">'
            . '<button class="' . bc('ok') . '" type="submit">🤖 生成预览</button>'
            . '</div></form>'
            . '<script>(function(){'
            . 'var used=' . json_encode($__cvUsed, JSON_UNESCAPED_UNICODE) . ';'
            . 'var sel=document.getElementById("gfIndustry"),tip=document.getElementById("gfNoCvTip");'
            . 'function sync(){var k=sel.value;if(!k){'
            . 'document.querySelectorAll("#gfGenPanel [data-cv]").forEach(function(el){el.style.display="";});'
            . 'tip.style.display="none";return;}'
            . 'var need=used[k]||[];document.querySelectorAll("#gfGenPanel [data-cv]").forEach(function(el){'
            . 'el.style.display=need.indexOf(el.getAttribute("data-cv"))>=0?"":"none";});'
            . 'tip.style.display=need.length===0?"block":"none";}'
            . 'sel.addEventListener("change",sync);sync();})();</script></div>';

        // 问答列表
        echo '<div class="bg-white rounded-xl border border-slate-200 shadow-sm">'
            . '<div class="px-5 py-3 border-b border-slate-100 flex items-center justify-between flex-wrap gap-2">'
            . '<span class="text-sm font-semibold text-slate-800">问答列表</span>'
            . '<div class="flex gap-2">'
            . '<form method="post" class="m-0"><input type="hidden" name="do" value="geofaq_toggle_all"><input type="hidden" name="state" value="1"><button class="' . bc('sm-ghost') . '">全部启用</button></form>'
            . '<form method="post" class="m-0"><input type="hidden" name="do" value="geofaq_toggle_all"><input type="hidden" name="state" value="0"><button class="' . bc('sm-ghost') . '">全部禁用</button></form>'
            . '<form method="post" class="m-0" onsubmit="return confirm(\'确定清空全部问答？此操作不可撤销。\')"><input type="hidden" name="do" value="geofaq_clear"><button class="' . bc('danger') . '">清空</button></form>'
            . '</div></div>';
        if (!$__items) {
            echo '<div class="p-8 text-center text-slate-400 text-sm">暂无问答。选择行业「生成预览」或手动添加。</div>';
        } else {
            foreach ($__items as $idx => $it) {
                $__src = (string) ($it['source'] ?? 'template');
                $__on = !empty($it['enabled']);
                echo '<div class="px-5 py-4 border-b border-slate-100">'
                    . '<div class="flex items-start justify-between gap-3">'
                    . '<div class="flex-1 min-w-0">'
                    . '<div class="flex items-center gap-2 flex-wrap"><span class="text-xs text-blue-600 font-medium">#' . ($idx + 1) . '</span>'
                    . '<span class="text-sm font-medium text-slate-800">' . e((string) ($it['q'] ?? '')) . '</span>'
                    . '<span class="text-[11px] px-1.5 py-0.5 rounded ' . ($__src === 'manual' ? 'bg-purple-50 text-purple-700' : 'bg-slate-100 text-slate-600') . '">来源：' . ($__src === 'manual' ? '手动' : '模板') . '</span>'
                    . '<span class="text-[11px] px-1.5 py-0.5 rounded ' . ($__on ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500') . '">' . ($__on ? '已启用' : '已禁用') . '</span>'
                    . '</div>'
                    . '<div class="text-sm text-slate-600 mt-1.5 leading-relaxed">' . nl2br(e((string) ($it['a'] ?? ''))) . '</div>'
                    . '</div>'
                    . '<div class="flex gap-1 shrink-0">'
                    . '<button type="button" onclick=\'gfOpenEdit(' . json_encode((string) ($it['id'] ?? '')) . ',' . json_encode((string) ($it['q'] ?? '')) . ',' . json_encode((string) ($it['a'] ?? '')) . ')\' class="' . bc('sm-ghost') . '">编辑</button>'
                    . '<form method="post" class="m-0"><input type="hidden" name="do" value="geofaq_toggle"><input type="hidden" name="id" value="' . e((string) ($it['id'] ?? '')) . '"><button class="' . bc('sm-ghost') . '">' . ($__on ? '禁用' : '启用') . '</button></form>'
                    . '<form method="post" class="m-0" onsubmit="return confirm(\'确定删除这条问答？\')"><input type="hidden" name="do" value="geofaq_delete"><input type="hidden" name="id" value="' . e((string) ($it['id'] ?? '')) . '"><button class="' . bc('danger') . '">删除</button></form>'
                    . '</div></div></div>';
            }
        }
        echo '</div>';

        // 手动添加 / 编辑弹窗
        echo '<div id="gfEditModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.5);z-index:100001;align-items:center;justify-content:center;padding:20px">'
            . '<div class="bg-white rounded-xl p-6 w-full max-w-lg" style="max-height:90vh;overflow:auto">'
            . '<h3 class="text-base font-semibold text-slate-800 mb-4" id="gfEditTitle">➕ 手动添加问答</h3>'
            . '<form method="post"><input type="hidden" name="do" value="geofaq_save_item"><input type="hidden" name="id" id="gfEditId" value="">'
            . '<label class="block text-xs text-slate-500 mb-1.5">问题</label><input name="q" id="gfEditQ" class="' . ic() . ' mb-3" required>'
            . '<label class="block text-xs text-slate-500 mb-1.5">答案</label><textarea name="a" id="gfEditA" rows="5" class="' . ic() . '" required></textarea>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600 mt-3"><input type="checkbox" name="enabled" id="gfEditOn" value="1" checked class="w-4 h-4 accent-blue-600"> 显示在页面</label>'
            . '<div class="flex gap-2 justify-end mt-5">'
            . '<button type="button" onclick="document.getElementById(\'gfEditModal\').style.display=\'none\'" class="' . bc('sm-ghost') . '">取消</button>'
            . '<button type="submit" class="' . bc('ok') . '">✅ 保存</button>'
            . '</div></form></div></div>';

        echo <<<'GFJS'
<script>
(function(){
  window.gfOpenEdit=function(id,q,a){
    var m=document.getElementById('gfEditModal');
    document.getElementById('gfEditTitle').textContent=id?'✏️ 编辑问答':'➕ 手动添加问答';
    document.getElementById('gfEditId').value=id||'';
    document.getElementById('gfEditQ').value=q||'';
    document.getElementById('gfEditA').value=a||'';
    m.style.display='flex';
  };
  document.getElementById('gfEditModal').addEventListener('click',function(ev){
    if(ev.target===this)this.style.display='none';
  });
})();
</script>
GFJS;
        footerHtml();
