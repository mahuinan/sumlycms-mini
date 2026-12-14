<?php

if (!defined('MINI_ADMIN_VIEW_ENTRY')) {
    http_response_code(403);
    exit;
}
/**
 * 在线更新（SumlyCMS Mini 独立更新器）
 * 变量由 admin/index.php 的 case 'update' 注入：
 *   $updCheck / $updEnv / $updHistory / $updLast / $updSource / $updLicensed
 */
$c = is_array(isset($updCheck) ? $updCheck : null) ? $updCheck : [];
$env = is_array(isset($updEnv) ? $updEnv : null) ? $updEnv : ['ok' => false, 'items' => []];
$hist = is_array(isset($updHistory) ? $updHistory : null) ? $updHistory : [];
$last = is_array(isset($updLast) ? $updLast : null) ? $updLast : [];
$source = (string) (isset($updSource) ? $updSource : '');
$licensed = !empty($updLicensed);
$has = !empty($c['has_update']);
$latest = (string) (isset($c['latest']) ? $c['latest'] : '');
$checked = (int) (isset($c['checked_at']) ? $c['checked_at'] : 0);
$pkgSize = (int) (isset($c['package']['size']) ? $c['package']['size'] : 0);
$buy = \Mini\License\FeatureGate::BUY_URL;
$scope = (string) (isset($c['scope']) ? $c['scope'] : '');
$scopeNote = (string) (isset($c['scope_note']) ? $c['scope_note'] : '');
$scopeMap = ['licensed' => '授权通道', 'security' => '安全补丁通道', 'public' => '公开安全通道'];
$scopeTxt = $scope !== '' ? isset($scopeMap[$scope]) ? $scopeMap[$scope] : $scope : '—';
$btn = 'inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg text-sm font-semibold transition-colors disabled:opacity-45 disabled:cursor-not-allowed';
$btnBlue = $btn . ' bg-blue-600 text-white hover:bg-blue-700';
$btnGray = $btn . ' bg-white border border-slate-300 text-slate-700 hover:bg-slate-50';
$btnRed = $btn . ' bg-rose-600 text-white hover:bg-rose-700';
$card = 'bg-white rounded-xl border border-slate-200 shadow-sm p-5';
// 后台统一外壳：每个视图自行调用，漏掉会整页无 CSS（admin.css + Tailwind CDN 都在这里）
headerHtml('update');
?>
<div class="space-y-5">

  <div class="flex flex-wrap items-start justify-between gap-3">
    <div>
      <h1 class="text-xl font-bold text-slate-900">在线更新</h1>
      <p class="text-xs text-slate-500 mt-1">Mini 独立更新通道 · 只升级程序文件，<strong class="text-slate-700">storage/ 里的全部内容、配置与授权永不覆盖</strong></p>
    </div>
    <form method="post" class="inline">
      <input type="hidden" name="do" value="update_check">
      <button type="submit" class="<?php 
echo $btnGray;
?>">⟳ 立即检查更新</button>
    </form>
  </div>

  <?php 
if (!$licensed) {
    ?>
  <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
    <div class="font-semibold mb-1">🔐 检查免费 · 安装与回滚需商业授权</div>
    <div class="text-xs leading-relaxed mb-2.5">当前站点未激活授权。你可以查看新版本、更新说明与运行环境；点「立即更新」或「回滚」前需先激活授权码。这也对应 <a class="underline font-semibold" href="<?php 
    echo e($buy);
    ?>" target="_blank" rel="noopener">授权版的版本更新权益</a>。</div>
    <a href="<?php 
    echo e($buy);
    ?>" target="_blank" rel="noopener"><button type="button" class="<?php 
    echo $btnBlue;
    ?>">前往 cms.wang 购买授权码 ↗</button></a>
  </div>
  <?php 
}
?>

  <!-- 版本状态 -->
  <div class="<?php 
echo $card;
?>">
    <div class="flex flex-wrap items-center justify-between gap-4">
      <div class="flex items-center gap-6">
        <div>
          <div class="text-[11px] text-slate-500 mb-1">当前版本</div>
          <div class="text-2xl font-extrabold text-slate-900">v<?php 
echo e(\Mini\Update\UpdateManager::version());
?></div>
        </div>
        <div class="text-slate-300 text-xl">→</div>
        <div>
          <div class="text-[11px] text-slate-500 mb-1">最新版本</div>
          <div class="text-2xl font-extrabold <?php 
echo $has ? 'text-blue-600' : 'text-slate-900';
?>"><?php 
echo $latest !== '' ? 'v' . e($latest) : '—';
?></div>
        </div>
      </div>
      <div>
        <?php 
if (!(isset($c['ok']) ? $c['ok'] : false)) {
    ?>
          <span class="inline-block px-2.5 py-1 rounded-full text-xs font-semibold bg-rose-50 text-rose-700 border border-rose-200">检查失败</span>
        <?php 
} elseif ($has) {
    ?>
          <span class="inline-block px-2.5 py-1 rounded-full text-xs font-semibold bg-blue-50 text-blue-700 border border-blue-200">有新版本</span>
        <?php 
} else {
    ?>
          <span class="inline-block px-2.5 py-1 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">已是最新</span>
        <?php 
}
?>
      </div>
    </div>

    <?php 
if (!(isset($c['ok']) ? $c['ok'] : false)) {
    ?>
      <div class="mt-4 rounded-lg bg-rose-50 border border-rose-200 px-3.5 py-2.5 text-xs text-rose-800">
        <strong><?php 
    echo e((string) (isset($c['code']) ? $c['code'] : 'CHECK_FAILED'));
    ?></strong> · <?php 
    echo e((string) (isset($c['error']) ? $c['error'] : '无法连接更新源'));
    ?>
        <div class="mt-1 text-rose-600">验签失败时更新会被强制拒绝，不会安装任何文件。可检查网络、更新源设置或稍后重试。</div>
      </div>
    <?php 
}
?>

    <div class="mt-4 text-[11px] text-slate-500 border-t border-slate-100 pt-3 flex flex-wrap gap-x-5 gap-y-1">
      <span>更新通道：<code class="text-slate-700"><?php 
echo e($scopeTxt);
?></code></span>
      <span>更新源：<code class="text-slate-700"><?php 
echo e($source);
?></code></span>
      <span>检查时间：<?php 
echo $checked > 0 ? e(date('Y-m-d H:i:s', $checked)) : '—';
echo !empty($c['cached']) ? '（缓存）' : '（联网）';
?></span>
      <?php 
if ($pkgSize > 0) {
    ?><span>包大小：<?php 
    echo e(round($pkgSize / 1024, 1));
    ?> KB</span><?php 
}
?>
      <?php 
if (!empty($c['released_at'])) {
    ?><span>发布日期：<?php 
    echo e((string) $c['released_at']);
    ?></span><?php 
}
?>
    </div>
    <?php 
if ($scopeNote !== '') {
    ?>
    <div class="mt-2 text-[11px] text-slate-500"><?php 
    echo e($scopeNote);
    ?></div>
    <?php 
}
?>

    <?php 
if (!empty($c['changelog'])) {
    ?>
    <div class="mt-4">
      <div class="text-xs font-bold text-slate-700 mb-2">v<?php 
    echo e($latest);
    ?> 更新说明</div>
      <ul class="space-y-1.5 text-xs text-slate-600">
        <?php 
    foreach ($c['changelog'] as $line) {
        ?>
          <li class="flex gap-2"><span class="text-blue-500">•</span><span><?php 
        echo e((string) $line);
        ?></span></li>
        <?php 
    }
    ?>
      </ul>
      <?php 
    if (!empty($c['notes'])) {
        ?><div class="mt-2 text-[11px] text-slate-500"><?php 
        echo e((string) $c['notes']);
        ?></div><?php 
    }
    ?>
    </div>
    <?php 
}
?>

    <form method="post" class="mt-5 flex flex-wrap items-center gap-3" onsubmit="return confirm('升级会覆盖程序文件（不会动内容与配置），升级前会自动整包备份。确认继续？');">
      <input type="hidden" name="do" value="update_apply">
      <input type="hidden" name="confirm" value="1">
      <button type="submit" class="<?php 
echo $btnBlue;
?>" <?php 
echo $has && $licensed && $env['ok'] && (isset($c['can_upgrade']) ? $c['can_upgrade'] : false) && (isset($c['php_ok']) ? $c['php_ok'] : true) ? '' : 'disabled';
?>>
        ⬆ 立即更新<?php 
echo $latest !== '' ? '到 v' . e($latest) : '';
?>
      </button>
      <?php 
if (!$has) {
    ?><span class="text-[11px] text-slate-500">当前已是最新版本，无需更新</span><?php 
}
?>
      <?php 
if ($has && empty($c['package'])) {
    ?><span class="text-[11px] text-amber-700">该版本暂未向本站开放更新包</span><?php 
}
?>
      <?php 
if ($has && !$licensed) {
    ?><span class="text-[11px] text-amber-700">需先激活商业授权</span><?php 
}
?>
      <?php 
if ($has && !$env['ok']) {
    ?><span class="text-[11px] text-rose-700">环境自检未通过，请处理下方未通过项</span><?php 
}
?>
    </form>
  </div>

  <!-- 环境自检 -->
  <div class="<?php 
echo $card;
?>">
    <div class="flex items-center justify-between mb-3">
      <h2 class="text-sm font-bold text-slate-800">运行环境自检</h2>
      <span class="text-[11px] font-semibold <?php 
echo $env['ok'] ? 'text-emerald-600' : 'text-rose-600';
?>"><?php 
echo $env['ok'] ? '✓ 全部通过' : '✕ 存在未通过项';
?></span>
    </div>
    <div class="grid md:grid-cols-2 gap-x-6 gap-y-1.5">
      <?php 
foreach (isset($env['items']) ? $env['items'] : [] as $it) {
    ?>
      <div class="flex items-start justify-between gap-3 py-1.5 border-b border-slate-100 text-xs">
        <span class="text-slate-700 shrink-0"><?php 
    echo e((string) (isset($it['label']) ? $it['label'] : ''));
    ?></span>
        <span class="text-right">
          <span class="font-semibold <?php 
    echo !empty($it['ok']) ? 'text-emerald-600' : 'text-rose-600';
    ?>"><?php 
    echo !empty($it['ok']) ? '✓' : '✕';
    ?></span>
          <span class="text-[11px] text-slate-400 ml-1 break-all"><?php 
    echo e((string) (isset($it['detail']) ? $it['detail'] : ''));
    ?></span>
        </span>
      </div>
      <?php 
}
?>
    </div>
  </div>

  <!-- 回滚 -->
  <div class="<?php 
echo $card;
?>">
    <h2 class="text-sm font-bold text-slate-800 mb-1">升级备份与回滚</h2>
    <p class="text-[11px] text-slate-500 mb-3">每次升级前自动整包备份被覆盖的程序文件；写入失败会自动回滚。手动回滚只恢复被覆盖过的文件，不删除新增文件。</p>
    <?php 
if ($hist === []) {
    ?>
      <div class="text-xs text-slate-500">尚无升级备份记录。</div>
    <?php 
} else {
    ?>
      <form method="post" class="flex flex-wrap items-center gap-3" onsubmit="return confirm('确认从该备份回滚程序文件？当前程序版本将被备份中的版本替换。');">
        <input type="hidden" name="do" value="update_rollback">
        <select name="backup" class="text-xs border border-slate-300 rounded-lg px-2.5 py-2 bg-white">
          <?php 
    foreach ($hist as $h) {
        ?>
          <option value="<?php 
        echo e((string) $h['name']);
        ?>"><?php 
        echo e((string) ($h['created_at'] ? $h['created_at'] : $h['name']));
        ?> · 来自 v<?php 
        echo e((string) $h['from_version']);
        ?> · <?php 
        echo (int) $h['files'];
        ?> 文件<?php 
        echo !empty($h['outside_webroot']) ? ' · 站外' : ' · 站内';
        ?></option>
          <?php 
    }
    ?>
        </select>
        <label class="flex items-center gap-1.5 text-xs text-slate-600"><input type="checkbox" name="confirm" value="1" required> 我已确认</label>
        <button type="submit" class="<?php 
    echo $btnRed;
    ?>" <?php 
    echo $licensed ? '' : 'disabled';
    ?>>↩ 从备份回滚</button>
      </form>
    <?php 
}
?>
    <?php 
if (!empty($last)) {
    ?>
    <div class="mt-4 text-[11px] text-slate-500 bg-slate-50 rounded-lg px-3 py-2">
      最近一次操作：<?php 
    echo !empty($last['action']) && $last['action'] === 'rollback' ? '回滚' : '更新';
    ?>
      · <?php 
    echo e((string) (isset($last['at']) ? $last['at'] : ''));
    ?>
      <?php 
    if (!empty($last['from'])) {
        ?> · v<?php 
        echo e((string) $last['from']);
        ?> → v<?php 
        echo e((string) (isset($last['to']) ? $last['to'] : ''));
    }
    ?>
      <?php 
    if (!empty($last['files'])) {
        ?> · <?php 
        echo (int) $last['files'];
        ?> 个文件<?php 
    }
    ?>
      <?php 
    if (!empty($last['backup'])) {
        ?> · 备份 <code><?php 
        echo e((string) $last['backup']);
        ?></code><?php 
    }
    ?>
    </div>
    <?php 
}
?>
  </div>

  <!-- 更新源 -->
  <div class="<?php 
echo $card;
?>">
    <h2 class="text-sm font-bold text-slate-800 mb-1">更新源设置</h2>
    <p class="text-[11px] text-slate-500 mb-3">默认从 cms.wang 的公开目录取安全补丁清单；站点已激活授权时，程序会先带安装身份向 cms.wang 换取完整更新清单，失败才回落公开通道。自定义源必须 HTTPS，且清单需由本产品的离线私钥签名，否则会被拒绝。</p>
    <form method="post" class="flex flex-wrap items-center gap-2">
      <input type="hidden" name="do" value="update_source">
      <input type="url" name="source_url" value="<?php 
echo e($source);
?>" placeholder="https://example.com/path/manifest.json" class="text-xs border border-slate-300 rounded-lg px-3 py-2 w-full md:w-[520px]">
      <button type="submit" class="<?php 
echo $btnGray;
?>">保存</button>
    </form>
    <form method="post" class="mt-2">
      <input type="hidden" name="do" value="update_source">
      <input type="hidden" name="source_url" value="">
      <button type="submit" class="text-[11px] text-slate-500 underline hover:text-slate-800">恢复官方默认源</button>
    </form>
  </div>

  <!-- 安全说明 -->
  <div class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-[11px] leading-relaxed text-slate-600">
    <div class="font-bold text-slate-700 mb-1.5">更新安全机制</div>
    <div>① 清单 Ed25519 离线签名验签，验签失败直接拒绝 · ② ZIP 按清单 size + SHA256 校验 · ③ 路径白名单，只写 <code>framework/ admin/ templates/ assets/ cli/</code> 与 4 个根文件，<strong>storage/ 永不写入</strong> · ④ 全量 PHP 语法预检 + 升级前整包备份 + 失败自动回滚。授权失效不影响站点运行，只影响安装与回滚动作。</div>
    <div class="mt-1.5">环境要求：在线更新需要 ZipArchive 扩展解压更新包、cURL 扩展拉取清单；缺任意一个都会让上方自检不通过，更新按钮不可用。</div>
  </div>
</div>
<?php 
footerHtml();