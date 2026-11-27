<?php

if (!defined('MINI_ADMIN_VIEW_ENTRY')) {
    http_response_code(403);
    exit;
}
/**
 * 内容资产（总站持续下发的规则库 / 问答库 / 素材库）
 * 变量由 admin/index.php 的 case 'content_sync' 注入：
 *   $__csync / $__csState / $__csRows / $__csPend / $__csLic
 */
$rows = is_array(isset($__csRows) ? $__csRows : null) ? $__csRows : [];
$pend = is_array(isset($__csPend) ? $__csPend : null) ? $__csPend : [];
$state = is_array(isset($__csState) ? $__csState : null) ? $__csState : [];
$lic = !empty($__csLic);
$buy = \Mini\License\FeatureGate::BUY_URL;
$checkedAt = (string) (isset($state['last_check_at']) ? $state['last_check_at'] : '');
$lastResult = (string) (isset($state['last_check_result']) ? $state['last_check_result'] : '');
$remoteMeta = isset($state['remote_manifest']) && is_array($state['remote_manifest']) ? $state['remote_manifest'] : [];
$updateCount = 0;
$conflictCount = 0;
foreach ($rows as $r) {
    if ((isset($r['status']) ? $r['status'] : '') === 'update') {
        $updateCount++;
    }
    if ((isset($r['status']) ? $r['status'] : '') === 'conflict') {
        $conflictCount++;
    }
}
$btn = 'inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg text-sm font-semibold transition-colors disabled:opacity-45 disabled:cursor-not-allowed';
$btnBlue = $btn . ' bg-blue-600 text-white hover:bg-blue-700';
$btnGray = $btn . ' bg-white border border-slate-300 text-slate-700 hover:bg-slate-50';
$btnAmber = $btn . ' bg-amber-500 text-white hover:bg-amber-600';
$card = 'bg-white rounded-xl border border-slate-200 shadow-sm p-5';
$statusMap = ['latest' => ['bg-emerald-50 text-emerald-700 border-emerald-200', '已是最新'], 'update' => ['bg-blue-50 text-blue-700 border-blue-200', '有更新'], 'conflict' => ['bg-amber-50 text-amber-700 border-amber-200', '待人工合入'], 'unknown' => ['bg-slate-100 text-slate-600 border-slate-200', '未获取']];
headerHtml('content_sync');
?>
<div class="space-y-5">

  <div class="flex flex-wrap items-start justify-between gap-3">
    <div>
      <h1 class="text-xl font-bold text-slate-900">内容资产</h1>
      <p class="text-xs text-slate-500 mt-1">规则库、问答库、素材库由总站持续维护，本站只按授权增量拉取。<strong class="text-slate-700">用户在后台改过的规则不会被覆盖</strong>，会进入待合入队列。</p>
    </div>
    <div class="flex items-center gap-2">
      <form method="post" class="inline">
        <input type="hidden" name="do" value="content_check">
        <button type="submit" class="<?php 
echo $btnGray;
?>">⟳ 检查更新</button>
      </form>
      <form method="post" class="inline">
        <input type="hidden" name="do" value="content_apply">
        <button type="submit" class="<?php 
echo $btnBlue;
?>" <?php 
echo !$lic || $updateCount === 0 ? 'disabled' : '';
?>>⬆ 下载并应用</button>
      </form>
    </div>
  </div>

  <?php 
if (!$lic) {
    ?>
  <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
    <div class="font-semibold mb-1">🔐 内容资产需商业授权</div>
    <div class="text-xs leading-relaxed mb-2.5">未激活授权时不会向总站请求内容资产，本站继续使用安装包内置的那份规则库。想让规则、问答库、素材库跟着总站持续更新，请先激活授权码。</div>
    <a href="<?php 
    echo e($buy);
    ?>" target="_blank" rel="noopener"><button type="button" class="<?php 
    echo $btnBlue;
    ?>">前往 cms.wang 购买授权码 ↗</button></a>
  </div>
  <?php 
}
?>

  <?php 
if ($lastResult !== '' && strpos($lastResult, 'fail:') === 0) {
    ?>
  <div class="rounded-lg bg-rose-50 border border-rose-200 px-3.5 py-2.5 text-xs text-rose-800">
    <strong><?php 
    echo e(substr($lastResult, 5));
    ?></strong> · 上次检查没有拿到清单。本站继续使用本地资产，不影响运行。
  </div>
  <?php 
}
?>

  <!-- 资产清单 -->
  <div class="<?php 
echo $card;
?>">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
      <h2 class="text-sm font-bold text-slate-800">资产清单</h2>
      <div class="flex flex-wrap gap-x-5 gap-y-1 text-[11px] text-slate-500">
        <span>总站清单版本：<code class="text-slate-700"><?php 
echo e((string) (isset($remoteMeta['version']) ? $remoteMeta['version'] : '—'));
?></code></span>
        <span>总站发布时间：<?php 
echo e((string) (isset($remoteMeta['generated_at']) ? $remoteMeta['generated_at'] : '—'));
?></span>
        <span>上次检查：<?php 
echo $checkedAt !== '' ? e($checkedAt) : '—';
?></span>
      </div>
    </div>

    <div class="overflow-x-auto">
      <table class="w-full text-xs">
        <thead>
          <tr class="text-left text-slate-500 border-b border-slate-200">
            <th class="py-2 pr-3 font-medium">资产</th>
            <th class="py-2 pr-3 font-medium">本地文件</th>
            <th class="py-2 pr-3 font-medium">本地版本</th>
            <th class="py-2 pr-3 font-medium">总站版本</th>
            <th class="py-2 pr-3 font-medium">状态</th>
          </tr>
        </thead>
        <tbody>
          <?php 
foreach ($rows as $r) {
    ?>
            <?php 
    $st = (string) (isset($r['status']) ? $r['status'] : 'unknown');
    $cls = isset($statusMap[$st]) ? $statusMap[$st][0] : $statusMap['unknown'][0];
    $txt = isset($statusMap[$st]) ? $statusMap[$st][1] : '未获取';
    ?>
          <tr class="border-b border-slate-100">
            <td class="py-2.5 pr-3">
              <div class="font-semibold text-slate-800"><?php 
    echo e((string) (isset($r['label']) ? $r['label'] : ''));
    ?></div>
              <div class="text-[11px] text-slate-400"><?php 
    echo e((string) (isset($r['mode']) ? $r['mode'] : '')) === 'merge' ? '本地可改，下发需合入' : '本地只读，下发直接覆盖';
    ?></div>
            </td>
            <td class="py-2.5 pr-3 font-mono text-[11px] text-slate-500">storage/config/<?php 
    echo e((string) (isset($r['target']) ? $r['target'] : ''));
    ?></td>
            <td class="py-2.5 pr-3 font-mono text-[11px] text-slate-600"><?php 
    echo e((string) (isset($r['local_version']) ? $r['local_version'] : '')) ? e((string) (isset($r['local_version']) ? $r['local_version'] : '')) : '—';
    ?></td>
            <td class="py-2.5 pr-3 font-mono text-[11px] text-slate-600"><?php 
    echo e((string) (isset($r['remote_version']) ? $r['remote_version'] : '')) ? e((string) (isset($r['remote_version']) ? $r['remote_version'] : '')) : '—';
    ?></td>
            <td class="py-2.5 pr-3">
              <span class="inline-block px-2 py-0.5 rounded-full text-[11px] font-semibold border <?php 
    echo e($cls);
    ?>"><?php 
    echo e($txt);
    ?></span>
            </td>
          </tr>
          <?php 
}
?>
        </tbody>
      </table>
    </div>

    <div class="mt-4 flex flex-wrap items-center gap-3">
      <form method="post" onsubmit="return confirm('将下载并应用总站的新版本。规则库若被改过，会转入待合入队列，不会直接覆盖。继续？');">
        <input type="hidden" name="do" value="content_apply">
        <button type="submit" class="<?php 
echo $btnBlue;
?>" <?php 
echo !$lic || $updateCount === 0 ? 'disabled' : '';
?>>⬆ 下载并应用<?php 
echo $updateCount > 0 ? '（' . (int) $updateCount . ' 项待更新）' : '';
?></button>
      </form>
      <?php 
if ($updateCount === 0) {
    ?><span class="text-[11px] text-slate-500">当前没有待更新的资产</span><?php 
}
?>
      <?php 
if (!$lic) {
    ?><span class="text-[11px] text-amber-700">需先激活商业授权</span><?php 
}
?>
    </div>
  </div>

  <!-- 待人工合入 -->
  <?php 
if (!empty($pend)) {
    ?>
  <div class="<?php 
    echo $card;
    ?>">
    <div class="flex items-center justify-between mb-3">
      <h2 class="text-sm font-bold text-slate-800">待人工合入</h2>
      <span class="text-[11px] font-semibold text-amber-600"><?php 
    echo count($pend);
    ?> 项</span>
    </div>
    <div class="text-xs text-slate-600 mb-4 leading-relaxed">
      这些资产在本站被改过，总站的新版本没有直接覆盖本地。合入时，总站新增或修改、你没动过的条目会写进来；总站删掉的条目会一并去掉；你自己改过和独有的条目保留原值。
    </div>

    <div class="space-y-3">
      <?php 
    foreach ($pend as $key => $info) {
        ?>
        <?php 
        $added = (array) (isset($info['added']) ? $info['added'] : []);
        $updated = (array) (isset($info['updated']) ? $info['updated'] : []);
        $kept = (array) (isset($info['kept']) ? $info['kept'] : []);
        $removed = (array) (isset($info['removed']) ? $info['removed'] : []);
        $localOnly = (array) (isset($info['local_only']) ? $info['local_only'] : []);
        ?>
      <div class="rounded-lg border border-amber-200 bg-amber-50/60 p-4">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
          <div>
            <span class="font-semibold text-slate-800"><?php 
        echo e((string) (isset($info['label']) ? $info['label'] : $key));
        ?></span>
            <span class="ml-2 font-mono text-[11px] text-slate-500"><?php 
        echo e((string) (isset($info['new_version']) ? $info['new_version'] : ''));
        ?></span>
          </div>
          <div class="flex items-center gap-2">
            <form method="post">
              <input type="hidden" name="do" value="content_merge">
              <input type="hidden" name="key" value="<?php 
        echo e((string) $key);
        ?>">
              <button type="submit" class="<?php 
        echo $btnBlue;
        ?>">合入</button>
            </form>
            <form method="post" onsubmit="return confirm('将用总站版本完全覆盖本地该文件，你在本地做过的修改会丢失。确认继续？');">
              <input type="hidden" name="do" value="content_force">
              <input type="hidden" name="key" value="<?php 
        echo e((string) $key);
        ?>">
              <input type="hidden" name="confirm" value="1">
              <button type="submit" class="<?php 
        echo $btnAmber;
        ?>">强制覆盖</button>
            </form>
          </div>
        </div>
        <div class="text-[11px] text-slate-600 flex flex-wrap gap-x-4 gap-y-1">
          <span>新增 <?php 
        echo count($added);
        ?> 项</span>
          <span>更新 <?php 
        echo count($updated);
        ?> 项</span>
          <span>保留本地 <?php 
        echo count($kept);
        ?> 项</span>
          <?php 
        if (!empty($removed)) {
            ?>
          <span>总站已删除 <?php 
            echo count($removed);
            ?> 项</span>
          <?php 
        }
        ?>
          <?php 
        if (!empty($localOnly)) {
            ?>
          <span>你独有的 <?php 
            echo count($localOnly);
            ?> 项</span>
          <?php 
        }
        ?>
        </div>
        <?php 
        if (!empty($added) || !empty($updated) || !empty($kept) || !empty($removed) || !empty($localOnly)) {
            ?>
        <details class="mt-2">
          <summary class="text-[11px] text-slate-500 cursor-pointer select-none">查看条目</summary>
          <div class="mt-2 space-y-1 text-[11px] text-slate-600">
            <?php 
            foreach (array_merge($added, $updated) as $path) {
                ?>
            <div class="font-mono">+ <?php 
                echo e((string) $path);
                ?></div>
            <?php 
            }
            ?>
            <?php 
            foreach ($removed as $path) {
                ?>
            <div class="font-mono text-amber-700">− <?php 
                echo e((string) $path);
                ?>（总站已删除，合入后一并去掉）</div>
            <?php 
            }
            ?>
            <?php 
            foreach ($kept as $path) {
                ?>
            <div class="font-mono text-slate-400">· <?php 
                echo e((string) $path);
                ?>（本地已改，保留）</div>
            <?php 
            }
            ?>
            <?php 
            foreach ($localOnly as $path) {
                ?>
            <div class="font-mono text-slate-400">· <?php 
                echo e((string) $path);
                ?>（你本地独有，合入后保留）</div>
            <?php 
            }
            ?>
          </div>
        </details>
        <?php 
        }
        ?>
      </div>
      <?php 
    }
    ?>
    </div>
  </div>
  <?php 
}
?>

  <div class="<?php 
echo $card;
?>">
    <h2 class="text-sm font-bold text-slate-800 mb-2">这套机制怎么工作</h2>
    <ul class="space-y-1.5 text-xs text-slate-600 leading-relaxed">
      <li>· 总站维护规则库、行业问答库、素材库，本站只保留安装时的那一份作为兜底。</li>
      <li>· 每次检查会带上本机的安装身份向总站换取清单，总站核对授权、域名覆盖与授权状态后才下发。</li>
      <li>· 清单用离线私钥签名，本站用内置公钥验签；验不过就不落地，本地资产原样保留。</li>
      <li>· 资产下载地址带短期票据，票据绑定本机的安装实例，转手即失效。</li>
      <li>· 问答库、行业画像、素材库本地不可编辑，收到新版本直接替换。</li>
      <li>· 规则库你能在「设置」里改，所以下发时会先比对你有没有动过：动过就转人工合入，不动就自动替换。</li>
    </ul>
  </div>

</div>
