<?php

if (!defined('MINI_ADMIN_VIEW_ENTRY')) {
    http_response_code(403);
    exit;
}
use Mini\AIClient;
use Mini\Config;
use Mini\Ai\AiQuota;
use Mini\License\LicenseManager;
/** @var array<string,mixed> $tokenBuyQuota */
headerHtml('token_buy');
$lic = (new LicenseManager())->status();
$licId = (string) (isset($lic['license_id']) ? $lic['license_id'] : '');
$quotaOk = !empty($tokenBuyQuota['ok']);
$remain = (int) (isset($tokenBuyQuota['remaining']) ? $tokenBuyQuota['remaining'] : 0);
$exhausted = AiQuota::exhausted($tokenBuyQuota);
$packs = [['key' => '100k', 'label' => '10 万 token', 'price' => '3', 'desc' => '轻量补充'], ['key' => '500k', 'label' => '50 万 token', 'price' => '12', 'desc' => '常用档'], ['key' => '1m', 'label' => '100 万 token', 'price' => '20', 'desc' => '最划算'], ['key' => '5m', 'label' => '500 万 token', 'price' => '90', 'desc' => '批量生成'], ['key' => '10m', 'label' => '1000 万 token', 'price' => '160', 'desc' => '大用量']];
?>
<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">
    <div class="text-sm text-slate-500 mb-2">AI token 余额</div>
    <?php 
if ($quotaOk) {
    ?>
        <div class="flex flex-wrap items-center gap-3">
            <span id="quotaRemain" class="text-2xl font-bold <?php 
    echo $exhausted ? 'text-red-600' : 'text-blue-600';
    ?>"><?php 
    echo e(number_format($remain));
    ?></span>
            <span id="quotaPeriod" class="text-sm text-slate-500">token · <?php 
    echo e((string) (isset($tokenBuyQuota['period']) ? $tokenBuyQuota['period'] : ''));
    ?> 本期剩余</span>
            <span id="quotaNote" class="text-xs <?php 
    echo $exhausted ? 'text-red-600' : 'hidden';
    ?> font-medium">已用完，加购到账后会自动解锁</span>
        </div>
    <?php 
} else {
    ?>
        <p class="text-sm text-slate-400">暂无额度数据，可先刷新额度。</p>
    <?php 
}
?>
    <?php 
if ($licId !== '') {
    ?>
        <p class="mt-2 text-xs text-slate-400">加到授权 <span class="font-mono"><?php 
    echo e($licId);
    ?></span></p>
    <?php 
}
?>
</div>

<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">
    <h2 class="text-base font-semibold text-slate-800 m-0 mb-1">加购 AI token</h2>
    <p class="text-xs text-slate-400 mb-5">选套餐后弹出二维码，用手机扫码付款，钱到账后这里自动解锁。token 当月有效，月底清零。</p>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <?php 
foreach ($packs as $p) {
    ?>
            <div class="rounded-lg border border-slate-200 p-4 flex flex-col">
                <div class="flex items-baseline justify-between gap-2">
                    <span class="font-semibold text-slate-800"><?php 
    echo e($p['label']);
    ?></span>
                    <span class="text-lg font-bold text-slate-900">&yen;<?php 
    echo e($p['price']);
    ?></span>
                </div>
                <div class="text-xs text-slate-400 mt-1 flex-1"><?php 
    echo e($p['desc']);
    ?></div>
                <button type="button" class="w-full mt-3 <?php 
    echo bc('primary');
    ?> js-token-buy" data-pack="<?php 
    echo e($p['key']);
    ?>" data-label="<?php 
    echo e($p['label']);
    ?>">购买</button>
            </div>
        <?php 
}
?>
    </div>
</div>

<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">
    <div class="flex flex-wrap items-center gap-3">
        <button type="button" id="quotaRefresh" class="<?php 
echo bc('ghost');
?>">刷新额度</button>
        <span id="quotaRefreshMsg" class="text-xs text-slate-400"></span>
        <a href="https://cms.wang/member/tokens" target="_blank" rel="noopener noreferrer">
            <button type="button" class="<?php 
echo bc('ghost');
?>">查看加购记录 ↗</button>
        </a>
        <a href="https://cms.wang/member/invoice" target="_blank" rel="noopener noreferrer">
            <button type="button" class="<?php 
echo bc('ghost');
?>">申请发票 ↗</button>
        </a>
        <a href="https://cms.wang/pricing" target="_blank" rel="noopener noreferrer">
            <button type="button" class="<?php 
echo bc('ghost');
?>">cms.wang 价格页 ↗</button>
        </a>
    </div>
    <p class="text-xs text-slate-400 mt-3">扫码付款在手机上完成。到账后本页会自动刷新额度，不用手动操作。</p>
</div>

<div id="tokModal" class="fixed inset-0 z-50 hidden items-center justify-center p-4" style="background:rgba(15,23,42,.55)">
  <div class="bg-white rounded-2xl shadow-xl w-full max-w-md p-6 relative">
    <button type="button" id="tokClose" class="absolute top-3 right-3 text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
    <h3 class="text-lg font-semibold text-slate-800 m-0 mb-1">扫码付款</h3>
    <p class="text-xs text-slate-400 mb-4"><span id="tokLabel"></span> · 用手机支付宝扫码，在手机上确认付款</p>
    <div id="tokBody" class="text-center">
      <div id="tokLoading" class="text-sm text-slate-500 py-10">正在生成二维码…</div>
      <div id="tokQrWrap" class="hidden">
        <div class="relative inline-block">
          <div id="tokQr" class="inline-block p-3 border border-slate-200 rounded-lg"></div>
          <div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);background:#fff;border-radius:10px;padding:5px;box-shadow:0 1px 6px rgba(16,24,40,.18);line-height:0;pointer-events:none"><svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:34px;height:34px;display:block;fill:#1677ff"><path d="M19.695 15.07c3.426 1.158 4.203 1.22 4.203 1.22V3.846c0-2.124-1.705-3.845-3.81-3.845H3.914C1.808.001.102 1.722.102 3.846v16.31c0 2.123 1.706 3.845 3.813 3.845h16.173c2.105 0 3.81-1.722 3.81-3.845v-.157s-6.19-2.602-9.315-4.119c-2.096 2.602-4.8 4.181-7.607 4.181-4.75 0-6.361-4.19-4.112-6.949.49-.602 1.324-1.175 2.617-1.497 2.025-.502 5.247.313 8.266 1.317a16.796 16.796 0 0 0 1.341-3.302H5.781v-.952h4.799V6.975H4.77v-.953h5.81V3.591s0-.409.411-.409h2.347v2.84h5.744v.951h-5.744v1.704h4.69a19.453 19.453 0 0 1-1.986 5.06c1.424.52 2.702 1.011 3.654 1.333m-13.81-2.032c-.596.06-1.71.325-2.321.869-1.83 1.608-.735 4.55 2.968 4.55 2.151 0 4.301-1.388 5.99-3.61-2.403-1.182-4.438-2.028-6.637-1.809"/></svg></div>
        </div>
        <div class="mt-3 text-xs text-slate-500">订单 <span id="tokNo" class="font-mono"></span></div>
        <div id="tokState" class="mt-2 text-sm text-slate-600">等待付款…</div>
      </div>
      <div id="tokDone" class="hidden py-8">
        <div class="text-green-600 text-3xl mb-2">✓</div>
        <div class="text-base font-semibold text-slate-800">到账成功</div>
        <div id="tokDoneText" class="text-sm text-slate-500 mt-1"></div>
      </div>
      <div id="tokErr" class="hidden py-8">
        <div class="text-red-600 text-2xl mb-2">!</div>
        <div id="tokErrText" class="text-sm text-red-600"></div>
        <button type="button" id="tokRetry" class="mt-3 <?php 
echo bc('ghost');
?>">重试</button>
      </div>
    </div>
  </div>
</div>

<script src="assets/vendor/qrcode.min.js"></script>
<script>
(function(){
  var modal = document.getElementById('tokModal');
  var body = document.getElementById('tokBody');
  var labelEl = document.getElementById('tokLabel');
  var loading = document.getElementById('tokLoading');
  var qrWrap = document.getElementById('tokQrWrap');
  var qrBox = document.getElementById('tokQr');
  var noEl = document.getElementById('tokNo');
  var stateEl = document.getElementById('tokState');
  var doneEl = document.getElementById('tokDone');
  var doneText = document.getElementById('tokDoneText');
  var errEl = document.getElementById('tokErr');
  var errText = document.getElementById('tokErrText');
  var pollTimer = null, orderNo = '', attempts = 0;

  function show(which){
    [loading, qrWrap, doneEl, errEl].forEach(function(el){ el.classList.add('hidden'); });
    if (which) which.classList.remove('hidden');
  }
  function openModal(label){
    labelEl.textContent = label || '';
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    orderNo = ''; attempts = 0;
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
  }
  function closeModal(){
    modal.classList.add('hidden');
    modal.classList.remove('flex');
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
  }
  function post(data, cb){
    var fd = new FormData();
    fd.append('do', data.do);
    Object.keys(data).forEach(function(k){ if (k !== 'do') fd.append(k, data[k]); });
    fetch('index.php', {method:'POST', body:fd, credentials:'same-origin', cache:'no-store'})
      .then(function(r){ return r.json(); })
      .then(cb)
      .catch(function(){ showError('网络连接失败，请检查服务器后重试'); });
  }
  var remainEl = document.getElementById('quotaRemain');
  var periodEl = document.getElementById('quotaPeriod');
  var noteEl = document.getElementById('quotaNote');
  var refreshBtn = document.getElementById('quotaRefresh');
  var refreshMsg = document.getElementById('quotaRefreshMsg');
  function applyQuota(d){
    if (!d.ok || !remainEl) return;
    remainEl.textContent = Number(d.remaining || 0).toLocaleString();
    remainEl.className = 'text-2xl font-bold ' + (d.exhausted ? 'text-red-600' : 'text-blue-600');
    if (periodEl) periodEl.textContent = 'token · ' + (d.period || '') + ' 本期剩余';
    if (noteEl) noteEl.className = 'text-xs font-medium ' + (d.exhausted ? 'text-red-600' : 'hidden');
  }
  function refreshQuota(){
    if (!refreshBtn) return;
    refreshBtn.disabled = true;
    refreshMsg.textContent = '刷新中…';
    refreshMsg.className = 'text-xs text-slate-400';
    var fd = new FormData();
    fd.append('do', 'ai_quota_refresh');
    fd.append('format', 'json');
    fetch('index.php', {method:'POST', body:fd, credentials:'same-origin', cache:'no-store'})
      .then(function(r){ return r.json(); })
      .then(function(d){
        if (!d.ok) {
          refreshMsg.textContent = d.message || '刷新失败，请稍后再试';
          refreshMsg.className = 'text-xs text-red-600';
          return;
        }
        applyQuota(d);
        refreshMsg.textContent = '已更新';
        refreshMsg.className = 'text-xs text-emerald-600';
      })
      .catch(function(){
        refreshMsg.textContent = '网络连接失败，请稍后再试';
        refreshMsg.className = 'text-xs text-red-600';
      })
      .finally(function(){
        refreshBtn.disabled = false;
      });
  }
  if (refreshBtn) refreshBtn.addEventListener('click', refreshQuota);
  function showError(msg){
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
    errText.textContent = msg || '出错了，请重试';
    show(errEl);
  }
  function drawQr(text){
    new QRCode(qrBox, {text:text, width:200, height:200, colorDark:'#000000', colorLight:'#ffffff', correctLevel:QRCode.CorrectLevel.H});
  }
  function renderQr(text){
    if (window.QRCode) { drawQr(text); return; }
    var s = document.createElement('script');
    s.src = 'https://cms.wang/assets/vendor/qrcode.min.js';
    s.onload = function(){ drawQr(text); };
    s.onerror = function(){ showError('二维码组件加载失败，请检查网络后重试'); };
    document.head.appendChild(s);
  }
  function startPoll(){
    attempts = 0;
    stateEl.textContent = '等待付款…';
    pollTimer = setInterval(function(){
      if (!orderNo || attempts > 120) {
        if (pollTimer) clearInterval(pollTimer);
        if (attempts > 120) stateEl.textContent = '二维码可能已过期，请关闭后重新购买';
        return;
      }
      attempts++;
      post({do:'token_status', order_no:orderNo}, function(d){
        if (!d.ok) { showError(d.message || '查询失败'); return; }
        if (d.status === 'paid') {
          if (pollTimer) clearInterval(pollTimer);
          doneText.textContent = '已到账 ' + Number(d.tokens || 0).toLocaleString() + ' token，额度已刷新';
          show(doneEl);
          // 到账后原地刷新额度快照，解锁熔断
          refreshQuota();
          return;
        }
        if (d.status === 'closed') { showError('订单已关闭，请重新购买'); return; }
        stateEl.textContent = '等待付款…（' + attempts + '）';
      });
    }, 3000);
  }

  document.querySelectorAll('.js-token-buy').forEach(function(btn){
    btn.addEventListener('click', function(){
      var pack = btn.getAttribute('data-pack');
      openModal(btn.getAttribute('data-label'));
      show(loading);
      post({do:'token_order', pack:pack}, function(d){
        if (!d.ok) { showError(d.message || '下单失败'); return; }
        if (!d.qr_url) { showError('二维码生成失败'); return; }
        orderNo = d.order_no || '';
        noEl.textContent = orderNo;
        qrBox.innerHTML = '';
        renderQr(d.qr_url);
        show(qrWrap);
        startPoll();
      });
    });
  });

  document.getElementById('tokClose').addEventListener('click', closeModal);
  document.getElementById('tokRetry').addEventListener('click', function(){ show(loading); location.reload(); });
  modal.addEventListener('click', function(e){ if (e.target === modal) closeModal(); });
})();
</script>
<?php 
footerHtml();