<?php

/**
 * GEO 知识库首页（固定区块顺序）：
 * Hero 状态徽章 → 数据 pill → 企业简介 → 最新动态 → 知识入口(Schema) → 核心实体 → AI 可消费资源 → 联系引导
 * 全部数据来自 $geo_stats / $site / $agg，零数据库。
 */
/** @var array $agg $site $geo_stats @var callable $e $path */
$st = isset($geo_stats) ? $geo_stats : [];
$co = isset($site['company']) ? $site['company'] : [];
?>
<section class="hero" aria-label="站点概览">
  <span class="status-badge"><span class="dot"></span> SumlyCMS Mini · AI 知识库在线</span>
  <h1><?php 
echo $e($agg['hero_title']);
?></h1>
  <?php 
if ((isset($agg['hero_subtitle']) ? $agg['hero_subtitle'] : '') !== '') {
    ?>
    <p class="lead"><?php 
    echo $e($agg['hero_subtitle']);
    ?></p>
  <?php 
}
?>
  <?php 
if ((isset($agg['hero_html']) ? $agg['hero_html'] : '') !== '') {
    ?>
    <div class="lead rich-body"><?php 
    echo $agg['hero_html'];
    ?></div>
  <?php 
}
?>

  <div class="contact-badges">
    <?php 
if (!empty($co['description'])) {
    ?>
    <span class="pill"><svg viewBox="0 0 24 24"><path d="M4 4h16v12H4z"/><path d="M8 20h8"/></svg><span class="k">知识页面</span><b><?php 
    echo (int) (isset($st['pages']) ? $st['pages'] : 0);
    ?></b></span>
    <?php 
}
?>
    <span class="pill"><svg viewBox="0 0 24 24"><path d="M21 16V8l-9-5-9 5v8l9 5 9-5z"/><path d="M3.3 7 12 12l8.7-5M12 22V12"/></svg><span class="k">核心实体</span><b><?php 
echo (int) (isset($st['entities']) ? $st['entities'] : 0);
?></b></span>
    <span class="pill"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><span class="k">更新于</span><b><?php 
echo $e(isset($st['updated']) ? $st['updated'] : date('Y-m-d'));
?></b></span>
    <?php 
if (!empty(isset($co['website']) ? $co['website'] : (isset($site['site_url']) ? $site['site_url'] : ''))) {
    ?>
      <?php 
    $siteLink = isset($co['website']) ? $co['website'] : $site['site_url'];
    ?>
    <span class="pill"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.7 2.5 15.3 0 18M12 3c-2.5 2.7-2.5 15.3 0 18"/></svg><a href="<?php 
    echo $e($siteLink);
    ?>" target="_blank" rel="noopener nofollow"><?php 
    echo $e(preg_replace('#^https?://#', '', (string) $siteLink));
    ?></a></span>
    <?php 
}
?>
  </div>
</section>

<h2>企业简介</h2>
<?php 
if ($agg['about']) {
    ?>
  <div class="md-body" style="margin-left:0">
    <p class="company-intro"><?php 
    echo $e(mb_substr(strip_tags((string) (isset($co['description']) ? $co['description'] : '')), 0, 220));
    echo mb_strlen(strip_tags((string) (isset($co['description']) ? $co['description'] : ''))) > 220 ? '…' : '';
    ?></p>
    <a class="intro-more" href="<?php 
    echo $e($path('page/about'));
    ?>">查看详情 →</a>
  </div>
<?php 
} else {
    ?>
  <p class="company-intro"><?php 
    echo $e(isset($co['description']) ? $co['description'] : '');
    ?></p>
<?php 
}
?>

<?php 
if (!empty($agg['articles'])) {
    ?>
<h2>最新动态 <span style="font-size:.8rem;color:var(--muted);font-weight:400;margin-left:6px">(<?php 
    echo count($agg['articles']);
    ?>)</span></h2>
<div class="pages-frame">
  <div class="pages-grid">
    <?php 
    foreach (array_slice($agg['articles'], 0, 6) as $a) {
        ?>
    <a class="page-card" href="<?php 
        echo $e($path('article/' . $a['meta']['slug']));
        ?>" aria-label="<?php 
        echo $e($a['meta']['title']);
        ?>">
      <div class="pc-inner">
        <div class="pc-title"><?php 
        echo $e($a['meta']['title']);
        ?></div>
        <div class="pc-desc"><?php 
        echo $e($a['meta']['date']);
        ?> · <?php 
        echo $e(mb_substr($a['meta']['summary'], 0, 70));
        ?></div>
      </div>
      <span class="pc-arrow">→</span>
    </a>
    <?php 
    }
    ?>
  </div>
</div>
<?php 
}
?>

<h2>知识入口</h2>
<div class="hub">
  <a class="hub-card" href="<?php 
echo $e($path('page/about'));
?>" aria-label="<?php 
echo $e(\Mini\Rules::hubLabel('about'));
?>">
    <span class="hub-icon"><svg viewBox="0 0 24 24"><path d="M14 3v4a1 1 0 0 0 1 1h4"/><path d="M5 3h9l5 5v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/></svg></span>
    <span class="hub-title">关于企业 <span class="schema-tag st-blue">Organization</span></span>
    <span class="hub-sub">企业身份与 Organization Schema</span>
  </a>
  <a class="hub-card" href="<?php 
echo $e($path('products'));
?>" aria-label="<?php 
echo $e(\Mini\Rules::hubLabel('product'));
?>">
    <span class="hub-icon"><svg viewBox="0 0 24 24"><path d="M21 16V8l-9-5-9 5v8l9 5 9-5z"/><path d="M3.3 7 12 12l8.7-5M12 22V12"/></svg></span>
    <span class="hub-title">产品 <span class="count-badge"><?php 
echo (int) (isset($st['products']) ? $st['products'] : 0);
?></span> <span class="schema-tag st-orange">Product</span></span>
    <span class="hub-sub">Product Schema 结构化产品目录</span>
  </a>
  <a class="hub-card" href="<?php 
echo $e($path('services'));
?>" aria-label="<?php 
echo $e(\Mini\Rules::hubLabel('service'));
?>">
    <span class="hub-icon"><svg viewBox="0 0 24 24"><path d="M13 2 3 14h9l-1 8 10-12h-9z"/></svg></span>
    <span class="hub-title">服务 <span class="count-badge"><?php 
echo (int) (isset($st['services']) ? $st['services'] : 0);
?></span> <span class="schema-tag st-purple">Service</span></span>
    <span class="hub-sub">Service Schema 能力与解决方案</span>
  </a>
  <a class="hub-card" href="<?php 
echo $e($path('cases'));
?>" aria-label="<?php 
echo $e(\Mini\Rules::hubLabel('case'));
?>">
    <span class="hub-icon"><svg viewBox="0 0 24 24"><rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg></span>
    <span class="hub-title">客户案例 <span class="count-badge"><?php 
echo (int) (isset($st['cases']) ? $st['cases'] : 0);
?></span> <span class="schema-tag st-green">CreativeWork</span></span>
    <span class="hub-sub">案例集合与 ItemList 结构化</span>
  </a>
  <a class="hub-card" href="<?php 
echo $e($path('articles'));
?>" aria-label="<?php 
echo $e(\Mini\Rules::hubLabel('article'));
?>">
    <span class="hub-icon"><svg viewBox="0 0 24 24"><path d="M4 4h16v16H4z"/><path d="M8 9h8M8 13h8M8 17h5"/></svg></span>
    <span class="hub-title">资讯动态 <span class="count-badge"><?php 
echo (int) (isset($st['articles']) ? $st['articles'] : 0);
?></span> <span class="schema-tag st-blue">Article</span></span>
    <span class="hub-sub">文章与 BlogPosting 结构化</span>
  </a>
  <a class="hub-card" href="<?php 
echo $e($path('llms.txt'));
?>" aria-label="llms.txt">
    <span class="hub-icon"><svg viewBox="0 0 24 24"><path d="M16 18l6-6-6-6M8 6l-6 6 6 6"/></svg></span>
    <span class="hub-title">llms.txt <span class="schema-tag st-green">AI Index</span></span>
    <span class="hub-sub">AI 结构化索引文件</span>
  </a>
</div>

<?php 
if (!empty($agg['products'])) {
    ?>
<h2>核心实体 <span style="font-size:.8rem;color:var(--muted);font-weight:400;margin-left:6px">(<?php 
    echo (int) (isset($st['entities']) ? $st['entities'] : 0);
    ?>)</span></h2>
<div class="entity-cloud">
  <?php 
    foreach ($agg['products'] as $i => $p) {
        ?>
  <a class="entity-tag <?php 
        echo ['et-tech', 'et-location', 'et-concept', 'et-other'][$i % 4];
        ?>" href="<?php 
        echo $e($path('product/' . $p['meta']['slug']));
        ?>"><?php 
        echo $e($p['meta']['title']);
        ?></a>
  <?php 
    }
    ?>
  <?php 
    foreach ($agg['services'] as $i => $s) {
        ?>
  <a class="entity-tag et-concept" href="<?php 
        echo $e($path('service/' . $s['meta']['slug']));
        ?>"><?php 
        echo $e($s['meta']['title']);
        ?></a>
  <?php 
    }
    ?>
</div>
<?php 
}
?>

<h2>AI 可消费资源</h2>
<div class="ai-assets">
  <a class="asset-card" href="<?php 
echo $e($path('llms.txt'));
?>" aria-label="llms.txt">
    <span class="asset-ico">📄</span><b>llms.txt</b>
    <span>AI 结构化索引文件 · 随发布动态更新</span>
  </a>
  <a class="asset-card" href="<?php 
echo $e($path('ai.txt'));
?>" aria-label="ai.txt">
    <span class="asset-ico">🤖</span><b>ai.txt</b>
    <span>AI 使用说明与引用规范 · 动态输出</span>
  </a>
  <a class="asset-card" href="<?php 
echo $e($path('ai-context.json'));
?>" aria-label="ai-context.json">
    <span class="asset-ico">🧠</span><b>ai-context.json</b>
    <span>Organization / WebSite / Product 组合 JSON-LD</span>
  </a>
  <a class="asset-card" href="<?php 
echo $e($path('sitemap.xml'));
?>" aria-label="sitemap.xml">
    <span class="asset-ico">🗺️</span><b>sitemap.xml</b>
    <span>全站页面地图 · 随发布动态更新</span>
  </a>
  <a class="asset-card" href="<?php 
echo $e($path('robots.txt'));
?>" aria-label="robots.txt">
    <span class="asset-ico">🤖</span><b>robots.txt</b>
    <span>抓取规则与 sitemap 声明</span>
  </a>
  <a class="asset-card" href="<?php 
echo $e($path('rss.xml'));
?>" aria-label="rss.xml">
    <span class="asset-ico">📡</span><b>rss.xml</b>
    <span>内容订阅源 · 便于收录与发现</span>
  </a>
</div>

<section aria-label="联系引导" style="margin-top:44px;background:var(--blue-bg);border:1px solid #dbeafe;border-radius:12px;padding:28px;display:flex;flex-wrap:wrap;gap:16px;align-items:center;justify-content:space-between;">
  <div>
    <h2 style="margin:0">需要了解更多？</h2>
    <p style="margin-top:4px">通过电话、邮箱或在线表单与我们联系，获取专业咨询与方案。</p>
  </div>
  <a href="<?php 
echo $e($path('contact'));
?>"><button class="btn btn-primary btn-lg">立即咨询 →</button></a>
</section>
