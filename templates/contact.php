<?php

/** 联系页：联系方式（纯文本）+ 微信二维码
 *  无地图——电话/地址/营业时间以纯文本输出，便于搜索引擎与 AI（GEO）直接抓取引用；二维码为本地图片，保留。 */
/** @var array $site $page @var callable $e */
$co = isset($site['company']) ? $site['company'] : [];
$social = isset($site['social']) ? $site['social'] : [];
?>
<div style="margin-top:34px">
  <h1><?php 
echo $e($page['meta']['title']);
?></h1>
  <div class="md-body" style="margin:16px 0 0"><?php 
echo $page['html'];
?></div>

  <div class="contact-card" style="margin-top:24px">
    <ul class="info-list">
      <?php 
if (!empty($co['phone'])) {
    ?><li><b>电话</b><?php 
    echo $e($co['phone']);
    ?></li><?php 
}
?>
      <?php 
if (!empty($co['email'])) {
    ?><li><b>邮箱</b><?php 
    echo $e($co['email']);
    ?></li><?php 
}
?>
      <?php 
if (!empty($co['address'])) {
    ?><li><b>地址</b><?php 
    echo $e($co['address']);
    ?></li><?php 
}
?>
      <?php 
if (!empty($co['service_area'])) {
    ?><li><b>服务地区</b><?php 
    echo $e($co['service_area']);
    ?></li><?php 
}
?>
      <?php 
if (!empty($social['qq'])) {
    ?><li><b>QQ</b><?php 
    echo $e($social['qq']);
    ?></li><?php 
}
?>
      <?php 
if (!empty($social['whatsapp'])) {
    ?><li><b>WhatsApp</b><?php 
    echo $e($social['whatsapp']);
    ?></li><?php 
}
?>
      <?php 
if (!empty($social['weixin'])) {
    ?><li><b>微信号</b><?php 
    echo $e($social['weixin']);
    ?></li><?php 
}
// 营业时间区块：未配置时**一个字节都不输出**（避免空行/多余缩进污染页面）
$__bh = render_business_hours($site, $e);
if ($__bh !== '') {
    echo "\n        " . $__bh;
}
?>
      <?php 
if (!empty($social['wechat_qr'])) {
    ?>
      <li style="border-bottom:none">
        <b>微信扫码</b>
        <img src="<?php 
    echo $e($social['wechat_qr']);
    ?>" alt="微信二维码" loading="lazy" decoding="async" style="display:block;width:132px;height:132px;object-fit:contain;margin-top:8px;border:1px solid var(--line);border-radius:8px;padding:4px;background:#fff">
      </li>
      <?php 
}
?>
    </ul>
  </div>
</div>
