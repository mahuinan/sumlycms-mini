<?php

if (!defined('MINI_ADMIN_VIEW_ENTRY')) {
    http_response_code(403);
    exit;
}

headerHtml('promo');

$__s = is_array(isset($__promoSettings) ? $__promoSettings : null) ? $__promoSettings : [];
$__ok = (string) (isset($_GET['ok']) ? $_GET['ok'] : '');
$__err = (string) (isset($_GET['err']) ? $_GET['err'] : '');
$__msgs = ['promo_on' => '同步已开启，下次推送会把本站数据发到推广平台', 'promo_off' => '同步已关闭，不再向平台发送数据', 'promo_pushed' => '已推送到推广平台', 'promo_report' => '报告已更新'];
if ($__ok !== '' && isset($__msgs[$__ok])) {
    $__extra = '';
    if ($__ok === 'promo_pushed') {
        $__extra = '，收录页面 ' . (int) (isset($_GET['n']) ? $_GET['n'] : 0) . ' 页';
    }
    echo '<div class="bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 rounded-lg mb-5 text-sm">✓ ' . e($__msgs[$__ok] . $__extra) . '</div>';
}
if ($__err === 'promo_failed') {
    echo '<div class="bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-lg mb-5 text-sm">✗ 同步失败（' . e((string) (isset($_GET['m']) ? $_GET['m'] : 'unknown')) . '）。请稍后再试，原来的站点内容没有变动。</div>';
}
if ($__err === 'promo_disabled') {
    echo '<div class="bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-lg mb-5 text-sm">✗ 请先开启同步开关。</div>';
}

echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5">'
    . '<h2 class="text-base font-semibold text-slate-800 m-0">同步到推广平台</h2>'
    . '<p class="text-xs text-slate-500 mt-2 mb-0 leading-6">把本站的公司档案、页面和已启用的 GEO 问答发到 sumly.cn，集中展示，也方便 AI 找到你。只发数据，平台不会改动本站任何内容。</p>'
    . '</div>';

if (empty($__promoEligible)) {
    echo '<div class="bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 rounded-lg mb-5 text-sm">当前站点没有有效的商业授权，不能同步。 <a class="underline font-semibold" href="index.php?a=license">查看授权状态</a></div>';
}

echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5">'
    . '<form method="post" class="flex items-center justify-between gap-4 flex-wrap">'
    . '<input type="hidden" name="do" value="promo_toggle">'
    . '<div><div class="text-sm font-semibold text-slate-800">允许同步</div><div class="text-xs text-slate-500 mt-1 mb-0">默认关闭。开启前请确认公司信息可以放到推广平台展示。</div></div>'
    . '<label class="inline-flex items-center gap-2 cursor-pointer text-sm text-slate-700">'
    . '<input type="checkbox" name="enabled" value="1"' . (!empty($__s['enabled']) ? ' checked' : '') . '> 已开启'
    . '</label>'
    . '<button type="submit" class="' . bc('sm') . '">保存设置</button>'
    . '</form>'
    . '</div>';

echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5">'
    . '<div class="flex items-center justify-between gap-3 flex-wrap mb-4">'
    . '<div><div class="text-sm font-semibold text-slate-800">手动同步</div><div class="text-xs text-slate-500 mt-1 mb-0">改完公司资料或问答后，点一下就会重新推送。</div></div>'
    . '<div class="flex gap-2">'
    . '<form method="post" class="m-0"><input type="hidden" name="do" value="promo_push"><button type="submit" class="' . bc('sm') . '">立即同步</button></form>'
    . '<form method="post" class="m-0"><input type="hidden" name="do" value="promo_report"><button type="submit" class="' . bc('sm-ghost') . '">刷新报告</button></form>'
    . '</div></div>'
    . '<div class="grid grid-cols-2 md:grid-cols-4 gap-4 text-xs">'
    . '<div><div class="text-slate-400 mb-1">上次同步</div><div class="text-slate-700">' . e($__s['last_push_at'] !== '' ? $__s['last_push_at'] : '还没同步过') . '</div></div>'
    . '<div><div class="text-slate-400 mb-1">同步结果</div><div class="text-slate-700">' . e($__s['last_result'] !== '' ? $__s['last_result'] : '—') . '</div></div>'
    . '<div><div class="text-slate-400 mb-1">平台站点</div><div class="text-slate-700">' . e(isset($__promoReport['site_id']) ? '#' . (int) $__promoReport['site_id'] : '—') . '</div></div>'
    . '<div><div class="text-slate-400 mb-1">GEO 评分</div><div class="text-slate-700">' . e(isset($__promoReport['ai_score']) ? (string) $__promoReport['ai_score'] : '—') . '</div></div>'
    . '</div>'
    . '</div>';

if (is_array(isset($__promoReport) ? $__promoReport : null)) {
    echo '<div class="bg-white rounded-xl border border-slate-200 p-5">'
        . '<h3 class="text-sm font-semibold text-slate-800 m-0 mb-3">平台报告</h3>'
        . '<div class="text-xs text-slate-600 leading-7">'
        . '收录页面：' . (int) (isset($__promoReport['pages']) ? $__promoReport['pages'] : 0) . ' · '
        . '问答：' . (int) (isset($__promoReport['faqs']) ? $__promoReport['faqs'] : 0) . ' · '
        . '引用评分：' . e(isset($__promoReport['citation_score']) ? (string) $__promoReport['citation_score'] : '0') . ' · '
        . '可见度：' . e(isset($__promoReport['ai_visibility_score']) ? (string) $__promoReport['ai_visibility_score'] : '0')
        . '</div></div>';
}
