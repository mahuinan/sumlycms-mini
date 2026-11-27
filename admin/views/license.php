<?php

if (!defined('MINI_ADMIN_VIEW_ENTRY')) {
    http_response_code(403);
    exit;
}
use Mini\License\FeatureGate;
use Mini\License\LicenseManager;
/** @var LicenseManager $licenseManager */
/** @var array<string,mixed> $licenseStatus */
/** @var array<string,mixed> $licenseNotice */
/** @var array<string,mixed> $licenseData */
$st = $licenseStatus;
$lic = isset($licenseData['license']) ? $licenseData['license'] : null;
$act = isset($licenseData['activation']) ? $licenseData['activation'] : [];
$rt = isset($licenseData['runtime']) ? $licenseData['runtime'] : [];
// installation_id / 密钥对是 license.json 的顶层字段（见 LicenseStorage::installation()），
// 不存在 installation 子数组；旧写法取 `$licenseData['installation']` 永远为空 → 页面「安装 ID」显示 —。
$inst = ['installation_id' => (string) (isset($licenseData['installation_id']) ? $licenseData['installation_id'] : ''), 'install_public_key' => (string) (isset($licenseData['install_public_key']) ? $licenseData['install_public_key'] : '')];
$psl = $licenseManager->pslInfo();
$badge = $st['valid'] ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : ((isset($st['state']) ? $st['state'] : '') === 'grace' ? 'bg-amber-50 text-amber-700 border-amber-200' : 'bg-red-50 text-red-700 border-red-200');
headerHtml('license');
// 购买授权码引导：统一放在「当前授权状态」板块上方
// 未授权（免费版）时常驻显示；授权相关错误（CHALLENGE_INVALID 等）时额外强调验证未通过
$__buyUrl = FeatureGate::BUY_URL;
$__licenseErr = (string) (isset($_GET['err']) ? $_GET['err'] : '');
$__licenseErrSet = ['CHALLENGE_INVALID', 'VERIFICATION_FAILED', 'BAD_LICENSE_SIGNATURE', 'DOMAIN_NOT_COVERED', 'MISSING_LICENSE_KEY', 'NO_PENDING_ACTIVATION', 'BAD_RESPONSE_SIGNATURE', 'NETWORK_ERROR', 'license_bad'];
$__errHit = in_array($__licenseErr, $__licenseErrSet, true);
$__isFree = empty($st['valid']);
if (!empty($licenseNotice['message'])) {
    $cls = !empty($licenseNotice['ok']) ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-red-50 border-red-200 text-red-700';
    echo '<div class="flex items-start gap-2 mb-5 px-4 py-3 rounded-lg text-sm border ' . $cls . '">' . '<span class="font-bold">' . (!empty($licenseNotice['ok']) ? '✓' : '✕') . '</span><span>' . e($licenseNotice['message']) . '</span></div>';
}
if ($__isFree || $__errHit) {
    $__buyIntro = $__errHit ? '当前授权验证未通过。请先前往 <strong>cms.wang</strong> 注册会员并购买授权码，再回到本页面重新激活。' : '当前站点为免费版。如需解锁 AI 生成、内容智能采集、AI 自动修复等商业功能，请先前往 <strong>cms.wang</strong> 注册会员并购买授权码，再回到本页激活。';
    echo '<div class="bg-amber-50 border border-amber-200 rounded-xl p-5 mb-5 shadow-sm">' . '<div class="flex items-start gap-3">' . '<span class="text-xl leading-none">🛒</span>' . '<div class="flex-1">' . '<div class="font-semibold text-amber-900 mb-1">还没有可用的授权码？</div>' . '<div class="text-xs text-amber-800 mb-3 leading-relaxed">' . $__buyIntro . '一个注册主域名一份授权，该主域名下所有子域、WWW、多套安装共享，不额外收费。</div>' . '<a href="' . $__buyUrl . '" target="_blank" rel="noopener"><button type="button" class="' . bc('sm') . '">前往 cms.wang 注册会员并购买授权码 ↗</button></a>' . '</div></div></div>';
}
echo '<div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-5">';
echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm lg:col-span-2">' . '<div class="flex items-center justify-between mb-3">' . '<span class="font-semibold text-slate-800">当前授权状态</span>' . '<span class="px-2.5 py-1 rounded-lg border text-xs font-bold ' . $badge . '">' . e(isset($st['label']) ? $st['label'] : '') . '</span>' . '</div>' . '<div class="text-sm text-slate-600 mb-3">' . e(isset($st['reason']) ? $st['reason'] : '') . '</div>' . '<div class="grid grid-cols-2 md:grid-cols-4 gap-3 text-xs">';
$rows = [['注册主域名', $st['domain'] ? $st['domain'] : '—'], ['当前访问域名', $st['host'] ? $st['host'] : '—'], ['授权类型', $st['license_type'] ? $st['license_type'] : '—'], ['到期时间', $st['expires_at'] ? $st['expires_at'] : ($st['license_type'] === 'perpetual' ? '永久' : '—')]];
foreach ($rows as $r) {
    echo '<div class="bg-slate-50 rounded-lg p-3"><div class="text-slate-400 mb-1">' . e($r[0]) . '</div>' . '<div class="font-semibold text-slate-700 break-all">' . e($r[1]) . '</div></div>';
}
echo '</div></div>';
echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">' . '<div class="font-semibold text-slate-800 mb-3">安装与同步</div>' . '<div class="space-y-2 text-xs text-slate-600">' . '<div>安装 ID：<span class="font-mono break-all">' . e(isset($inst['installation_id']) ? $inst['installation_id'] : '—') . '</span></div>' . '<div>最近同步：<span>' . e(isset($rt['last_sync_at']) ? $rt['last_sync_at'] : '从未同步') . '</span></div>' . '<div>同步结果：<span>' . e(isset($rt['last_sync_result']) ? $rt['last_sync_result'] : '—') . '</span></div>' . '<div>PSL 快照：<span>' . ($psl['exists'] ? e($psl['updated_at']) . ' · ' . (int) ($psl['size'] / 1024) . 'KB' : '缺失') . '</span></div>' . '</div>' . '<div class="flex flex-wrap gap-2 mt-4">' . '<form method="post" class="m-0"><button name="do" value="license_sync" class="' . bc('sm') . '">立即同步</button></form>' . '<form method="post" class="m-0"><button name="do" value="license_status" class="' . bc('sm-ghost') . '">在线验证</button></form>' . '</div></div></div>';
if (!empty($act['challenge_id'])) {
    $__autoPlaced = !empty($act['auto_placed']);
    echo '<div class="bg-white rounded-xl border border-blue-200 p-5 mb-5 shadow-sm">' . '<h2 class="text-sm font-semibold text-slate-800 mb-3">待完成的域名所有权验证</h2>';
    if ($__autoPlaced) {
        echo '<div class="bg-green-50 text-green-700 border border-green-200 rounded-lg px-4 py-3 text-xs mb-4">' . '✓ 系统已自动把验证文件部署到注册主站（' . e((string) (isset($act['licensed_domain_hint']) ? $act['licensed_domain_hint'] : '')) . '），无需手动放置。' . '请直接点击下方「我已完成验证，签发许可证」完成激活。</div>';
    } else {
        echo '<div class="bg-amber-50 text-amber-700 border border-amber-200 rounded-lg px-4 py-3 text-xs mb-4">' . '自动部署未能完成（' . e((string) (isset($act['auto_place_note']) ? $act['auto_place_note'] : '主站不在本机')) . '）。' . '请按下方说明在注册主站根目录手动放置验证文件后，再点签发。</div>';
    }
    echo '<div class="bg-slate-50 rounded-lg p-4 text-xs space-y-2 mb-4">' . '<div class="text-slate-500 mb-2">授权中心只校验<b>注册主域名</b>（' . e((string) (isset($act['licensed_domain_hint']) ? $act['licensed_domain_hint'] : '主域')) . '）根目录下的验证文件，放本站或子域无效。</div>' . '<div><span class="text-slate-400">文件路径：</span><code class="break-all">' . e($act['well_known_path']) . '</code></div>' . '<div><span class="text-slate-400">文件内容：</span><code class="break-all">' . e($act['record_value']) . '</code></div>' . '<div><span class="text-slate-400">挑战有效期：</span>' . e(isset($act['expires_at']) ? $act['expires_at'] : '—') . '</div>' . ($__autoPlaced ? '<div><span class="text-slate-400">自动部署到：</span><code class="break-all">' . e((string) (isset($act['auto_place_path']) ? $act['auto_place_path'] : '')) . '</code></div>' : '') . '</div>' . '<div class="flex flex-wrap gap-2">' . '<form method="post" class="m-0"><button name="do" value="license_confirm" class="' . bc('sm-ok') . '">我已完成验证，签发许可证</button></form>' . '<form method="post" class="m-0" onsubmit="return confirm(\'放弃当前验证挑战？\')">' . '<button name="do" value="license_clear_activation" class="' . bc('sm-ghost') . '">放弃挑战</button></form>' . '</div></div>';
}
if (!is_array($lic) || $lic === []) {
    echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">' . '<h2 class="text-sm font-semibold text-slate-800 mb-4">激活授权</h2>' . '<form method="post" class="grid grid-cols-1 gap-3">' . '<div><label class="block text-xs text-slate-500 mb-1">授权码</label>' . '<input name="license_key" class="' . ic() . '" placeholder="请输入在 cms.wang 购买的 64 位授权码" autocomplete="off"></div>' . '<div><button name="do" value="license_request" class="' . bc() . '">申请激活</button></div>' . '</form>' . '<div class="text-xs text-slate-400 mt-3">激活后按提示在网站放置随机验证文件，由授权中心总站自动校验。一个注册主域名一份授权；该主域名下所有子域、WWW、多套安装共享，不额外收费。还没有授权码？请点击本页上方的「前往 cms.wang 注册会员并购买授权码」。</div>' . '</div>';
} else {
    echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">' . '<h2 class="text-sm font-semibold text-slate-800 mb-3">许可证详情</h2>' . '<div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">' . '<div class="bg-slate-50 rounded-lg p-3"><div class="text-slate-400 mb-1">许可证 ID</div><div class="font-mono break-all">' . e(isset($lic['license_id']) ? $lic['license_id'] : '—') . '</div></div>' . '<div class="bg-slate-50 rounded-lg p-3"><div class="text-slate-400 mb-1">签名密钥</div><div class="font-mono">' . e(isset($lic['key_id']) ? $lic['key_id'] : '—') . '</div></div>' . '<div class="bg-slate-50 rounded-lg p-3"><div class="text-slate-400 mb-1">子域 / 安装限制</div><div>' . e($lic['include_subdomains'] ? '包含子域' : '不含子域') . ' · ' . ((int) (isset($lic['max_installations']) ? $lic['max_installations'] : 0) === 0 ? '不限安装数' : (int) $lic['max_installations']) . '</div></div>' . '<div class="bg-slate-50 rounded-lg p-3"><div class="text-slate-400 mb-1">宽限期</div><div>' . (int) (isset($lic['grace_days']) ? $lic['grace_days'] : 7) . ' 天</div></div>' . '</div>';
    // 统一走 LicenseManager::features()，兼容历史 list 与新 map，避免显示为 0/1/2 索引
    $features = $licenseManager->features();
    echo '<div class="mt-4 text-xs text-slate-500 mb-2">授权功能</div><div class="flex flex-wrap gap-2">';
    if ($features === []) {
        echo '<span class="px-2 py-1 rounded bg-slate-100 text-slate-500">无附加功能</span>';
    } else {
        foreach ($features as $k => $v) {
            echo '<span class="px-2 py-1 rounded ' . (!empty($v) ? 'bg-blue-50 text-blue-700' : 'bg-slate-100 text-slate-400') . '">' . e((string) $k) . '</span>';
        }
    }
    echo '</div></div>';
    echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">' . '<h2 class="text-sm font-semibold text-slate-800 mb-3">解绑说明</h2>' . '<div class="text-xs text-slate-600 mb-3">清除后本机将变为未授权状态；保留安装身份，重新输入同一授权码可再次激活。</div>' . '<form method="post" class="m-0" onsubmit="return confirm(\'确定清除本机授权吗？\')">' . '<label class="flex items-center gap-2 text-xs text-slate-600 mb-3"><input type="checkbox" name="confirm" value="1" required> 我已了解清除后站点将失去授权</label>' . '<div><button name="do" value="license_clear" class="' . bc('sm-danger') . '">清除本机授权</button></div>' . '</form></div>';
}
// ===== P2：版本功能对照（免费/授权能力可视化，只展示不拦截）=====
// $__isFree 已在页首购买引导处统一计算，此处直接复用
$__unlocked = $licenseManager->features();
echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm mt-5">' . '<div class="flex items-center justify-between mb-3">' . '<h2 class="text-sm font-semibold text-slate-800 m-0">版本功能对照</h2>' . '<span class="px-2.5 py-1 rounded-lg border text-xs font-bold ' . $badge . '">' . ($__isFree ? '当前：免费版' : '当前：商业授权版') . '</span></div>' . '<div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">' . '<div class="bg-slate-50 rounded-lg p-3"><div class="font-semibold text-slate-700 mb-2">✅ 免费版 · 永久可用</div><ul class="list-disc pl-4 space-y-1 text-slate-600">';
foreach (FeatureGate::FREE_HIGHLIGHTS as $__p) {
    echo '<li>' . e($__p) . '</li>';
}
echo '</ul><div class="text-slate-400 mt-2">另有：备份恢复、旧站迁移、静态导出、多管理员</div></div>' . '<div class="bg-blue-50 rounded-lg p-3"><div class="font-semibold text-blue-900 mb-2">🚀 商业授权版</div><ul class="list-none space-y-1">';
foreach (FeatureGate::FEATURE_LABELS as $__k => $__name) {
    $__on = !empty($__unlocked[$__k]);
    echo '<li class="' . ($__on ? 'text-blue-800' : 'text-slate-400') . '">' . ($__on ? '✅ ' : '🔒 ') . e($__name) . '</li>';
}
echo '</ul></div></div>';
if ($__isFree) {
    echo '<div class="mt-3 text-xs text-slate-500">激活后本页会即时显示已解锁项；一个注册主域名一份授权，子域 / WWW / 多套安装共享。</div>' . '<div class="mt-3"><a href="' . $__buyUrl . '" target="_blank" rel="noopener"><button type="button" class="' . bc('sm') . '">前往 cms.wang 注册会员并购买授权码 ↗</button></a></div>';
}
echo '</div>';
footerHtml();