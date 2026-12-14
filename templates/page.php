<?php

/** 通用内容页：标题 / 日期 / 封面 / 正文 */
/** @var array $page @var callable $e */
?>
<article class="md-body" style="margin-top:34px">
  <div class="page-head">
    <h1><?php 
echo $e($page['meta']['title']);
?></h1>
    <?php 
if ($page['meta']['date'] !== '') {
    ?>
      <div class="meta">发布于 <time datetime="<?php 
    echo $e($page['meta']['date']);
    ?>"><?php 
    echo $e($page['meta']['date']);
    ?></time></div>
    <?php 
}
?>
  </div>
  <?php 
if ($page['meta']['image'] !== '') {
    ?>
    <?php 
    // 封面图 Alt：优先用手动填写的 image_alt，留空则回退页面标题（可在后台手动覆盖）
    $__coverAlt = trim((string) (isset($page['meta']['image_alt']) ? $page['meta']['image_alt'] : ''));
    if ($__coverAlt === '') {
        $__coverAlt = (string) (isset($page['meta']['title']) ? $page['meta']['title'] : '');
    }
    // media_picture()：已生成 WebP 副本时输出 <picture>（WebP 优先、原图兜底）
    ?>
    <?php 
    echo media_picture($page['meta']['image'], $__coverAlt, 'cover', ['fetchpriority' => 'high', 'decoding' => 'async']);
    ?>
  <?php 
}
?>
  <?php 
// 价格套餐区：产品页且有价格字段才输出，无字段时不产生任何字节
$__price = trim((string) (isset($page['meta']['price']) ? $page['meta']['price'] : ''));
if ($__price !== '') {
    $__term = trim((string) (isset($page['meta']['price_term']) ? $page['meta']['price_term'] : ''));
    $__options = trim((string) (isset($page['meta']['price_options']) ? $page['meta']['price_options'] : ''));
    $__specs = trim((string) (isset($page['meta']['specs']) ? $page['meta']['specs'] : ''));
    ?>
  <section class="product-price" aria-label="产品价格" style="margin-top:20px;padding:16px 18px;border-radius:10px;background:var(--soft,#f8fafc);border:1px solid var(--line,#e2e8f0)">
    <div style="display:flex;align-items:baseline;gap:10px;flex-wrap:wrap">
      <span style="font-size:.82rem;color:var(--muted,#475569)">价格</span>
      <strong style="font-size:1.5rem;color:#dc2626"><?php 
    echo $e($__price);
    ?></strong>
      <?php 
    if ($__term !== '') {
        ?><span style="font-size:.85rem;color:var(--muted,#475569)">/ <?php 
        echo $e($__term);
        ?></span><?php 
    }
    ?>
    </div>
    <?php 
    if ($__options !== '') {
        ?>
      <div style="margin-top:10px;font-size:.86rem;color:var(--muted,#475569)">档位：<?php 
        echo $e($__options);
        ?></div>
    <?php 
    }
    ?>
    <?php 
    if ($__specs !== '') {
        ?>
      <div style="margin-top:8px;font-size:.86rem;color:var(--muted,#475569)">配置：<?php 
        echo $e($__specs);
        ?></div>
    <?php 
    }
    ?>
  </section>
  <?php 
}
?>
  <?php 
// B2 正文要点块：仅规则从原文派生、有至少 2 条才输出；极简样式，不破坏原有视觉结构
$__points = isset($key_points) && is_array($key_points) ? $key_points : [];
if ($__points) {
    ?>
  <section class="ai-key-points" aria-label="内容要点" style="margin-top:22px;padding:14px 18px;border-radius:10px;background:var(--soft,#f8fafc);border:1px solid var(--line,#e2e8f0)">
    <div style="font-size:.9rem;font-weight:700;margin-bottom:10px;color:var(--text,#0f172a)">要点速览</div>
    <ul style="margin:0;padding-left:18px;line-height:1.85;font-size:.88rem;color:var(--muted,#475569)">
      <?php 
    foreach ($__points as $__pt) {
        ?><li><?php 
        echo $e($__pt);
        ?></li><?php 
    }
    ?>
    </ul>
  </section>
  <?php 
}
?>
  <div class="md-body rich-body" style="margin-top:24px">
    <?php 
if ((isset($page['meta']['slug']) ? $page['meta']['slug'] : '') === 'faq' && (!empty($faq_items) || !empty($geo_faq_items))) {
    ?>
      <?php 
    foreach (isset($faq_items) ? $faq_items : [] as $i => $item) {
        ?>
        <h3 id="q<?php 
        echo $i + 1;
        ?>"><?php 
        echo $e($item['question']);
        ?></h3>
        <p><?php 
        echo nl2br($e($item['answer']));
        ?></p>
      <?php 
    }
    ?>
      <?php 
    // 行业 GEO 问答区块：独立渲染，不覆盖 faq.md 原有问答；无数据时整段不输出
    $__geoItems = isset($geo_faq_items) && is_array($geo_faq_items) ? $geo_faq_items : [];
    if (!empty($geo_faq_enabled) && $__geoItems) {
        $__areas = isset($site['company']['service_area']) ? $site['company']['service_area'] : '';
        $__areaText = is_array($__areas) ? implode('、', array_values(array_filter(array_map('trim', $__areas), 'strlen'))) : trim((string) $__areas);
        ?>
      <section class="geo-faq-block" id="local-faq" aria-label="本地常见问题" style="margin-top:36px;padding-top:28px;border-top:1px solid var(--line,#e2e8f0)">
        <h2 style="font-size:1.1rem;font-weight:700;margin:0 0 18px;color:var(--text,#0f172a)">📍 本地常见问题<?php 
        if ($__areaText !== '') {
            ?>（服务范围：<?php 
            echo $e($__areaText);
            ?>）<?php 
        }
        ?></h2>
        <div class="faq-list" style="display:grid;gap:20px">
          <?php 
        foreach ($__geoItems as $gi => $gitem) {
            ?>
            <div class="faq-item" id="geo-q<?php 
            echo $gi + 1;
            ?>">
              <h3 style="font-size:.98rem;font-weight:650;margin:0 0 6px;color:var(--text,#0f172a)"><?php 
            echo $e($gitem['q']);
            ?></h3>
              <div class="faq-a" style="font-size:.9rem;line-height:1.75;color:var(--muted,#475569)"><?php 
            echo nl2br($e($gitem['a']));
            ?></div>
            </div>
          <?php 
        }
        ?>
        </div>
      </section>
      <?php 
    }
    ?>
    <?php 
} else {
    ?>
      <?php 
    echo $page['html'];
    ?>
    <?php 
}
?>
  </div>
  <?php 
// 图文相册：Frontmatter gallery 数组。无图库时不输出任何字节，保持旧页面字节不变。
$__gallery = isset($page['meta']['gallery']) ? $page['meta']['gallery'] : [];
if (is_array($__gallery) && $__gallery) {
    ?>
  <section class="article-gallery" aria-label="图文相册" style="margin-top:32px;padding-top:24px;border-top:1px solid var(--line,#e2e8f0)">
    <h2 style="font-size:1.05rem;font-weight:700;margin:0 0 16px;color:var(--text,#0f172a)">📷 图文相册</h2>
    <div class="grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:14px">
      <?php 
    foreach ($__gallery as $__img) {
        ?>
        <?php 
        if (!is_array($__img) || empty($__img['url'])) {
            continue;
        }
        ?>
        <?php 
        $__imgAlt = trim((string) (isset($__img['alt']) ? $__img['alt'] : ''));
        ?>
        <?php 
        if ($__imgAlt === '') {
            $__imgAlt = (string) (isset($page['meta']['title']) ? $page['meta']['title'] : '');
        }
        ?>
        <figure style="margin:0">
          <?php 
        echo media_picture((string) $__img['url'], $__imgAlt, 'gallery-thumb', ['loading' => 'lazy', 'decoding' => 'async', 'style' => 'width:100%;height:140px;object-fit:cover;border-radius:8px']);
        ?>
          <?php 
        if (!empty($__img['source'])) {
            ?>
            <figcaption style="font-size:.74rem;color:var(--muted,#64748b);margin-top:6px;line-height:1.4">
              Photo via <?php 
            echo $e(ucfirst((string) $__img['source']));
            ?>
              <?php 
            if (!empty($__img['author'])) {
                ?> · <?php 
                echo $e((string) $__img['author']);
            }
            ?>
              <?php 
            if (!empty($__img['source_id'])) {
                ?> · ID <?php 
                echo $e((string) $__img['source_id']);
            }
            ?>
            </figcaption>
          <?php 
        }
        ?>
        </figure>
      <?php 
    }
    ?>
    </div>
    <p style="font-size:.72rem;color:var(--muted,#64748b);margin:14px 0 0">图片由 Unsplash 提供，遵循 Unsplash 许可协议；下载后保存在本站，遵循来源标注要求。</p>
  </section>
  <?php 
}
?>
</article>
<?php 
// 内链相关推荐：按 tags 匹配同标签页面，最多 5 条；无匹配时不输出任何字节（不产生空区块）
$__rel = isset($related) && is_array($related) ? $related : [];
if ($__rel) {
    echo "\n" . '<section aria-label="相关推荐" style="margin-top:44px;padding-top:28px;border-top:1px solid var(--line,#e2e8f0)">' . '<h2 style="font-size:1.05rem;font-weight:700;margin:0 0 16px;color:var(--text,#0f172a)">相关推荐</h2>' . '<ul style="list-style:none;margin:0;padding:0;display:grid;gap:12px">';
    foreach ($__rel as $__r) {
        echo '<li style="padding:12px 14px;border:1px solid var(--line,#e2e8f0);border-radius:10px">' . '<a href="' . $e($path((string) $__r['path'])) . '" style="font-weight:600;color:var(--brand,#2563eb);text-decoration:none">' . $e((string) $__r['title']) . '</a>';
        $__s = trim((string) (isset($__r['summary']) ? $__r['summary'] : ''));
        if ($__s !== '') {
            echo '<div style="font-size:.86rem;color:var(--muted,#64748b);margin-top:4px">' . $e(mb_substr($__s, 0, 60)) . (mb_strlen($__s) > 60 ? '…' : '') . '</div>';
        }
        echo '</li>';
    }
    echo '</ul></section>';
}