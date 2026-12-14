<?php

/** 列表页：产品 / 服务 / 案例 / 文章 通用卡片网格 */
/** @var array $items @var string $list_type @var callable $e $path */
$typeLabels = ['product' => 'Product 产品', 'service' => 'Service 服务', 'case' => 'CreativeWork 案例', 'article' => 'Article 文章'];
?>
<div style="margin-top:34px">
  <h1><?php 
echo $e($page['meta']['title']);
?></h1>
  <?php 
if (isset($typeLabels[$list_type])) {
    ?>
    <span class="schema-tag st-blue" style="margin-top:8px"><?php 
    echo $e($typeLabels[$list_type]);
    ?></span>
  <?php 
}
?>
  <?php 
if ($page['meta']['summary'] !== '') {
    ?>
    <p class="lead" style="font-size:.95rem"><?php 
    echo $e($page['meta']['summary']);
    ?></p>
  <?php 
}
?>

  <?php 
if (!$items) {
    ?>
    <p style="margin-top:48px;color:var(--muted)">暂无内容。</p>
  <?php 
} else {
    ?>
  <div class="grid">
    <?php 
    foreach ($items as $item) {
        ?>
    <article>
      <a class="card" href="<?php 
        echo $e($path($list_type . '/' . $item['meta']['slug']));
        ?>" aria-label="<?php 
        echo $e($item['meta']['title']);
        ?>" style="display:block;transition:transform .18s,border-color .18s;">
        <h3><?php 
        echo $e($item['meta']['title']);
        ?></h3>
        <?php 
        if (trim((string) (isset($item['meta']['price']) ? $item['meta']['price'] : '')) !== '') {
            ?>
          <div style="margin-top:6px;color:#dc2626;font-weight:700;font-size:.95rem"><?php 
            echo $e($item['meta']['price']);
            if (trim((string) (isset($item['meta']['price_term']) ? $item['meta']['price_term'] : '')) !== '') {
                ?> <span style="font-weight:400;color:#94a3b8;font-size:.78rem">/ <?php 
                echo $e($item['meta']['price_term']);
                ?></span><?php 
            }
            ?></div>
        <?php 
        }
        ?>
        <p><?php 
        echo $e(mb_substr($item['meta']['summary'], 0, 90));
        echo mb_strlen($item['meta']['summary']) > 90 ? '…' : '';
        ?></p>
        <?php 
        if ($item['meta']['date'] !== '') {
            ?>
          <div style="margin-top:12px;font-size:.76rem;color:#94a3b8"><time datetime="<?php 
            echo $e($item['meta']['date']);
            ?>"><?php 
            echo $e($item['meta']['date']);
            ?></time></div>
        <?php 
        }
        ?>
      </a>
    </article>
    <?php 
    }
    ?>
  </div>
  <?php 
}
?>
</div>
