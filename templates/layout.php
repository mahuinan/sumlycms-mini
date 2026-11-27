<?php

/** 全站外壳：head + header + 面包屑 + 内容 + footer。唯一固定外观。 */
/** @var string $template $current $page_title @var array $site @var callable $e $path */
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<?php 
include __DIR__ . '/head.php';
?>
</head>
<body>
<header class="site-header">
  <div class="nav-inner">
    <a href="<?php 
echo $e($path(''));
?>" class="nav-brand">
      <?php 
$__logoFile = trim((string) (isset($site['logo']) ? $site['logo'] : ''));
?>
      <?php 
if ($__logoFile !== '') {
    ?>
      <img class="logo" src="<?php 
    echo $e($path($__logoFile));
    ?>" alt="<?php 
    echo $e(isset($site['company']['name']) ? $site['company']['name'] : (isset($site['name']) ? $site['name'] : 'logo'));
    ?>">
      <?php 
} else {
    ?>
      <span class="logo"><?php 
    echo $e(mb_substr((string) (isset($site['company']['name']) ? $site['company']['name'] : (isset($site['name']) ? $site['name'] : '企')), 0, 1));
    ?></span>
      <?php 
}
?>
      <?php 
echo $e(isset($site['company']['name']) ? $site['company']['name'] : (isset($site['name']) ? $site['name'] : '企业官网'));
?>
    </a>
    <?php 
// 导航与当前态完全由系统规则（rules.json + 内容索引）生成，模板不含站点栏目文案
$__navItems = \Mini\Rules::nav(\Mini\Cache::index());
$__active = \Mini\Rules::activeKey((string) $current, $__navItems);
?>
    <nav class="nav-links" id="main-nav" aria-label="主导航">
      <?php 
foreach ($__navItems as $__n) {
    $__on = $__active === $__n['key'];
    ?>
      <a href="<?php 
    echo $e($path($__n['path']));
    ?>"<?php 
    echo $__on && $__n['key'] === 'home' ? ' class="active"' : '';
    echo $__on ? ' aria-current="page"' : '';
    ?>><?php 
    echo $e($__n['label']);
    ?></a>
      <?php 
}
?>
      <?php 
if (!empty($show_llms_footer)) {
    ?><a href="<?php 
    echo $e($path('llms.txt'));
    ?>" class="geo-link" title="AI 结构化索引">llms.txt</a><?php 
}
?>
    </nav>
  </div>
</header>

<?php 
$__bc = render_breadcrumb($page, $e, $path);
if ($__bc !== '') {
    ?>
<div style="max-width:1080px;margin-left:auto;margin-right:auto;">
<?php 
    echo $__bc;
    ?>
</div>
<?php 
}
?>

<main>
<?php 
include $body;
?>
</main>

<?php 
if (!empty($geo_region_tag)) {
    ?>
<div class="geo-region-tag" style="max-width:1080px;margin:0 auto 28px;padding:12px 0;border-top:1px solid #e2e8f0;color:#64748b;font-size:.875rem">📍 服务范围：<?php 
    echo $e($geo_region_tag);
    ?></div>
<?php 
}
?>

<?php 
include __DIR__ . '/footer.php';
?>
<script src="<?php 
echo $e($path('assets/js/main.js'));
?>"></script>
</body>
</html>
