<?php

/** 全站统一 head：SEO + GEO 元信息自动注入，模板不含业务逻辑。 */
/** @var string $page_title $page_title_full $page_description $page_keywords $canonical_url $og_url $json_ld */
/** @var string $geo_region $geo_city $geo_lat $geo_lng $base_url $site_name $site_url */
/** @var string $breadcrumb_json_ld */
/** @var callable $e $path */
/** @var array $page @var string $template $current $site_url */
/* head/meta 输出：全部取值来自系统规则（storage/config/rules.json），模板不含站点特定值 */
$__rProf = \Mini\Rules::siteProfile((array) (isset($site) ? $site : []));
$__rCur = (string) (isset($current) ? $current : '');
$__rPage = isset($page) && is_array($page) ? $page : [];
$__rMeta = isset($__rPage['meta']) && is_array($__rPage['meta']) ? $__rPage['meta'] : [];
$__r404 = \Mini\Rules::isNotFound($__rCur, $__rPage);
$__rWeb = \Mini\Rules::isWebsite((string) (isset($template) ? $template : ''), $__rCur, $__rMeta);
$__rIsArt = !$__rWeb;
$__rOgType = \Mini\Rules::ogType($__rWeb);
$__rIso = (bool) \Mini\Rules::get('seo.article_time', true) ? \Mini\Rules::isoDate((string) (isset($__rMeta['date']) ? $__rMeta['date'] : ''), $__rProf['timezone']) : '';
$__rImg = \Mini\Rules::absoluteImage((string) (isset($__rMeta['image']) ? $__rMeta['image'] : ''), (string) (isset($site_url) ? $site_url : ''));
if ($__rImg === '' && $__rProf['og_default_image'] !== '') {
    $__rImg = \Mini\Rules::absoluteImage($__rProf['og_default_image'], (string) (isset($site_url) ? $site_url : ''));
}
?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php 
echo $e(isset($page_title_full) ? $page_title_full : $page_title . ' - ' . $site_name);
?></title>
<meta name="description" content="<?php 
echo $e($page_description);
?>">
<meta name="keywords" content="<?php 
echo $e(isset($page_keywords) ? $page_keywords : '');
?>">
<meta name="robots" content="<?php 
echo $e(\Mini\Rules::robots($__r404));
?>">
<meta name="theme-color" content="<?php 
echo $e($__rProf['theme_color']);
?>">
<meta name="applicable-device" content="pc,mobile">
<link rel="canonical" href="<?php 
echo $e($canonical_url);
?>">
<meta property="og:type" content="<?php 
echo $e($__rOgType);
?>">
<meta property="og:locale" content="<?php 
echo $e($__rProf['locale']);
?>">
<meta property="og:site_name" content="<?php 
echo $e($site_name);
?>">
<meta property="og:title" content="<?php 
echo $e(isset($page_title_full) ? $page_title_full : $page_title);
?>">
<meta property="og:description" content="<?php 
echo $e($page_description);
?>">
<meta property="og:url" content="<?php 
echo $e(isset($og_url) ? $og_url : $canonical_url);
?>">
<?php 
if ($__rImg !== '') {
    ?>
<meta property="og:image" content="<?php 
    echo $e($__rImg);
    ?>">
<meta property="og:image:alt" content="<?php 
    echo $e(isset($page_title_full) ? $page_title_full : $page_title);
    ?>">
<?php 
}
if ($__rIsArt && $__rIso !== '') {
    ?>
<meta property="article:published_time" content="<?php 
    echo $e($__rIso);
    ?>">
<meta property="article:modified_time" content="<?php 
    echo $e($__rIso);
    ?>">
<?php 
}
?>
<meta name="twitter:card" content="<?php 
echo $__rImg !== '' ? 'summary_large_image' : 'summary';
?>">
<meta name="twitter:title" content="<?php 
echo $e(isset($page_title_full) ? $page_title_full : $page_title);
?>">
<meta name="twitter:description" content="<?php 
echo $e($page_description);
?>">
<?php 
if ($__rImg !== '') {
    ?>
<meta name="twitter:image" content="<?php 
    echo $e($__rImg);
    ?>">
<?php 
}
?>
<script type="application/ld+json">
<?php 
echo $json_ld;
?>
</script>
<?php 
/* 与 @graph 中 #webpage 同 @id，按 JSON-LD 节点合并规则补齐时间/图片；不改 framework 的 jsonLd() */
if ((bool) \Mini\Rules::get('seo.webpage_extra_jsonld', true) && ($__rIso !== '' || $__rImg !== '')) {
    $__rExtra = ['@context' => 'https://schema.org', '@type' => 'WebPage', '@id' => (string) (isset($canonical_url) ? $canonical_url : '') . '#webpage'];
    if ($__rIso !== '') {
        $__rExtra['datePublished'] = $__rIso;
        $__rExtra['dateModified'] = $__rIso;
    }
    if ($__rImg !== '') {
        $__rExtra['image'] = $__rImg;
    }
    ?>
<script type="application/ld+json">
<?php 
    echo json_encode($__rExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    ?>
</script>
<?php 
}
if (!empty($faq_json_ld)) {
    ?>
<script type="application/ld+json">
<?php 
    echo $faq_json_ld;
    ?>
</script>
<?php 
}
if (!empty($breadcrumb_json_ld)) {
    ?>
<script type="application/ld+json">
<?php 
    echo $breadcrumb_json_ld;
    ?>
</script>
<?php 
}
if (!empty($geo_region)) {
    ?>
<meta name="geo.region" content="<?php 
    echo $e($geo_region);
    ?>">
<?php 
}
if (!empty($geo_city)) {
    ?>
<meta name="geo.placename" content="<?php 
    echo $e($geo_city);
    ?>">
<?php 
}
if (!empty($geo_lat) && !empty($geo_lng)) {
    ?>
<meta name="geo.position" content="<?php 
    echo $e($geo_lat);
    ?>;<?php 
    echo $e($geo_lng);
    ?>">
<meta name="ICBM" content="<?php 
    echo $e($geo_lat);
    ?>, <?php 
    echo $e($geo_lng);
    ?>">
<?php 
}
?>
<link rel="sitemap" type="application/xml" href="<?php 
echo $e($path('sitemap.xml'));
?>" title="站点地图">
<link rel="alternate" type="application/rss+xml" href="<?php 
echo $e($path('rss.xml'));
?>" title="RSS 订阅">
<link rel="llms" href="<?php 
echo $e($path('llms.txt'));
?>" title="LLM 结构化索引">
<link rel="alternate" type="text/plain" href="<?php 
echo $e($path('llms.txt'));
?>" title="llms.txt">
<link rel="alternate" type="text/plain" href="<?php 
echo $e($path('ai.txt'));
?>" title="ai.txt">
<link rel="alternate" type="application/json" href="<?php 
echo $e($path('ai-context.json'));
?>" title="AI Context">
<link rel="stylesheet" href="<?php 
echo $e($path('assets/css/main.css?v=20261126'));
?>">
