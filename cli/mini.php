<?php

/**
 * SumlyCMS Mini 命令行工具集。
 *
 * 用法：
 *   php cli/mini.php <命令> [参数...]
 *
 * 命令：
 *   serve [host:port]     启动内置服务器（零依赖预览，无需 nginx/apache）
 *   build                  重建内容索引 + 生成静态包到 storage/output/
 *   index                  仅重建内容索引
 *   export <目标目录>      导出全站静态文件到指定目录（可部署到任意静态托管）
 *                          可加 --base https://example.com 指定 canonical 目标域名
 *   scan <URL>             抓取旧站内容（sitemap 或 crawl 模式）
 *   doctor                 环境体检：PHP 版本/扩展/目录权限/base_url 推导
 *   routes                 列出全部可访问路由
 *
 * 所有命令均不依赖任何操作系统特性或外部二进制，仅需 PHP 5.6+。
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("cli/mini.php 仅允许命令行执行\n");
}
require __DIR__ . '/../framework/Loader.php';
\Mini\Loader::register();
use Mini\Cache;
use Mini\Config;
use Mini\Env;
use Mini\FileWriter;
use Mini\MarkdownFrontmatter;
use Mini\Router;
use Mini\WebFetcher;
// ------------------------------------------------------------------
// 输出助手
// ------------------------------------------------------------------
function out($s = '')
{
    fwrite(STDOUT, $s . "\n");
}
function ok($s)
{
    fwrite(STDOUT, "\x1b[32m✓\x1b[0m " . $s . "\n");
}
function warn($s)
{
    fwrite(STDOUT, "\x1b[33m!\x1b[0m " . $s . "\n");
}
function err($s)
{
    fwrite(STDERR, "\x1b[31m✗\x1b[0m " . $s . "\n");
}
function head($s)
{
    out();
    out("\x1b[1m" . $s . "\x1b[0m");
    out(str_repeat('─', 60));
}
/** 站点根目录 */
function root()
{
    return str_replace('\\', '/', \Mini\Loader::root());
}
/**
 * 读取包的运行环境要求（构建时按包类型写入 storage/config/requirements.json）。
 * 主力包与 5.6 兼容包的门槛不一样，这个文件是唯一真源。
 * @return array{min_php:string,label:string,note:string}
 */
function readRequirements()
{
    $out = ['min_php' => '5.6', 'label' => '', 'note' => ''];
    $file = root() . '/storage/config/requirements.json';
    if (!is_file($file)) {
        return $out;
    }
    $raw = json_decode((string) @file_get_contents($file), true);
    if (!is_array($raw)) {
        return $out;
    }
    foreach (['min_php', 'label', 'note'] as $k) {
        if (isset($raw[$k]) && $raw[$k] !== '') {
            $out[$k] = (string) $raw[$k];
        }
    }
    return $out;
}
// ------------------------------------------------------------------
// 命令实现
// ------------------------------------------------------------------
/** serve：启动 PHP 内置服务器 */
function cmdServe($args)
{
    $addr = isset($args[0]) ? $args[0] : '127.0.0.1:8000';
    if (!str_contains($addr, ':')) {
        $addr = '127.0.0.1:' . $addr;
    }
    list($host, $port) = explode(':', $addr, 2);
    $router = root() . '/router.php';
    if (!is_file($router)) {
        err('未找到 router.php，无法启动内置服务器');
        return 1;
    }
    head('启动内置服务器');
    out('  地址：http://' . $host . ':' . $port);
    out('  入口：' . $router);
    out('  后台：http://' . $host . ':' . $port . '/admin/');
    out('  停止：Ctrl+C');
    out();
    $cmd = escapeshellarg(PHP_BINARY) . ' -S ' . escapeshellarg($host . ':' . $port) . ' ' . escapeshellarg($router);
    passthru($cmd, $code);
    return (int) $code;
}
/** index：重建内容索引 */
function cmdIndex()
{
    $items = Cache::clear();
    ok('内容索引已重建：' . count($items) . ' 个页面');
    return 0;
}
/**
 * build：重建索引 + 生成静态包
 *
 * 渲染方式：**走真实渲染管线**（Router::handle()），
 * 与线上 PHP 前台输出逐字节一致 —— 含 JSON-LD、面包屑、CSS/JS 引用、
 * canonical、营业时间等全部增强项。
 *
 * 产物布局（与真实 URL 严格对应）：
 *   /                      → index.html
 *   /page/about            → page/about.html   （+ page/about/index.html 兜底无重写规则场景）
 *   /product/324           → product/324.html
 *   /llms.txt              → llms.txt
 *   assets/                → 原样拷贝（CSS/JS/图片）
 *
 * @param string $base 目标站点来源（如 https://example.com）；空 = 用相对路径 canonical
 */
function cmdBuild($base = '')
{
    cmdIndex();
    // 指定目标来源时覆盖 canonical / og:url / JSON-LD @id 的域名
    if (trim($base) !== '') {
        \Mini\Env::forceOrigin($base);
    }
    $index = Cache::index();
    $dir = root() . '/storage/output';
    // 先清空旧产物：否则上一版布局（如 about.html）会残留成孤儿文件
    if (is_dir($dir)) {
        $old = glob($dir . '/*') ? glob($dir . '/*') : [];
        foreach ($old as $p) {
            if (is_dir($p)) {
                staticRemoveTree($p);
            } else {
                @unlink($p);
            }
        }
    }
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        err('无法创建输出目录：' . $dir);
        return 1;
    }
    $router = new Router(new Config());
    // 1) 页面：枚举真实 URL，逐个走 Router::handle() 渲染
    $paths = [];
    $paths[] = '';
    // 首页
    foreach (['products', 'services', 'cases', 'articles'] as $p) {
        $paths[] = $p;
        // 频道列表页
    }
    $paths[] = 'contact';
    $paths[] = 'faq';
    foreach ($index as $en) {
        $type = (string) (isset($en['type']) ? $en['type'] : 'page');
        if ($type === 'home' || $type === 'faq' || $type === 'contact') {
            continue;
        }
        $slug = (string) (isset($en['slug']) ? $en['slug'] : '');
        if ($slug === '') {
            continue;
        }
        $prefix = $type === 'product' ? 'product' : ($type === 'service' ? 'service' : ($type === 'case' ? 'case' : ($type === 'article' ? 'article' : 'page')));
        $paths[] = $prefix . '/' . $slug;
    }
    $count = 0;
    $skipped = [];
    foreach (array_values(array_unique($paths)) as $p) {
        $resp = $router->handle($p === '' ? '/' : '/' . $p);
        if ($resp->status !== 200) {
            $skipped[] = '/' . $p . ' (' . $resp->status . ')';
            continue;
        }
        // 首页 → index.html；其余 → <path>.html（并额外产出 <path>/index.html）
        if ($p === '') {
            FileWriter::write('output', 'index.html', $resp->body);
        } else {
            FileWriter::write('output', $p . '.html', $resp->body);
            FileWriter::write('output', $p . '/index.html', $resp->body);
        }
        $count++;
    }
    // 2) GEO 端点（走同一 Router 实例，输出与线上一致）
    foreach (['llms.txt', 'ai.txt', 'ai-context.json', 'sitemap.xml', 'sitemap-index.xml', 'robots.txt', 'rss.xml'] as $g) {
        $resp = $router->handle('/' . $g);
        FileWriter::write('output', $g, $resp->body);
    }
    // 3) 静态资源：assets/ 原样拷贝（没有它，导出的页面全是「无样式」）
    $assetsSrc = root() . '/assets';
    $assetsOut = $dir . '/assets';
    if (is_dir($assetsSrc)) {
        staticCopyTree($assetsSrc, $assetsOut);
    }
    ok('静态包已生成：' . $count . ' 个页面 + 7 个 GEO 端点 + assets/');
    out('  输出目录：' . $dir);
    if ($skipped) {
        warn('跳过 ' . count($skipped) . ' 个非 200 路径：' . implode(', ', array_slice($skipped, 0, 5)));
    }
    return 0;
}
/**
 * 递归拷贝目录（静态资源导出用；失败不抛异常，只记警告）。
 */
function staticCopyTree($src, $dst)
{
    if (!is_dir($src)) {
        return 0;
    }
    if (!is_dir($dst) && !mkdir($dst, 0775, true) && !is_dir($dst)) {
        return 0;
    }
    $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        /** @var SplFileInfo $f */
        $rel = ltrim(str_replace('\\', '/', substr(str_replace('\\', '/', $f->getPathname()), strlen($src))), '/');
        $to = $dst . '/' . $rel;
        if ($f->isDir()) {
            if (!is_dir($to)) {
                @mkdir($to, 0775, true);
            }
            continue;
        }
        $parent = dirname($to);
        if (!is_dir($parent) && !mkdir($parent, 0775, true) && !is_dir($parent)) {
            continue;
        }
        if (copy($f->getPathname(), $to)) {
            $n++;
        }
    }
    return $n;
}
/**
 * 递归删除目录（仅用于清空 storage/output 旧产物，不触碰 web root）。
 */
function staticRemoveTree($dir)
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        /** @var SplFileInfo $f */
        if ($f->isDir()) {
            @rmdir($f->getPathname());
        } else {
            @unlink($f->getPathname());
        }
    }
    @rmdir($dir);
}
/**
 * export：导出全站静态文件到指定目录
 *
 * 用法：
 *   php cli/mini.php export <目标目录>              # canonical 用相对路径
 *   php cli/mini.php export <目标目录> --base https://example.com
 *                                                # canonical / og:url / JSON-LD @id 指向目标域名
 */
function cmdExport($args)
{
    $target = '';
    foreach ($args as $a) {
        $a = (string) $a;
        if (str_starts_with($a, '--')) {
            continue;
        }
        if ($target === '') {
            $target = $a;
        }
    }
    $base = staticBaseArg($args);
    if ($target === '') {
        err('用法：php cli/mini.php export <目标目录> [--base https://example.com]');
        return 1;
    }
    $target = rtrim(str_replace('\\', '/', $target), '/');
    if (!is_dir($target) && !mkdir($target, 0775, true) && !is_dir($target)) {
        err('无法创建目标目录：' . $target);
        return 1;
    }
    // 目标目录若是上一次导出的残留，先清空（旧布局的文件会变成孤儿）。
    // 安全约束：**仅清理带导出标记的目录** —— 否则误传一个含重要文件的目录会被清空。
    $marker = $target . '/.mini-export';
    if (is_file($marker)) {
        foreach (glob($target . '/*') ? glob($target . '/*') : [] as $p) {
            if (is_dir($p)) {
                staticRemoveTree($p);
            } else {
                @unlink($p);
            }
        }
    } else {
        $existing = array_values(array_filter(glob($target . '/*') ? glob($target . '/*') : [], static function ($p) {
            return basename((string) $p) !== '.mini-export';
        }));
        if ($existing) {
            err('目标目录非空且不是导出目录，已中止（避免误删）。');
            err('  目标：' . $target);
            err('  请先清空该目录，或换一个空目录。');
            return 1;
        }
    }
    // 先生成到 storage/output，再复制到目标目录
    cmdBuild($base);
    $src = root() . '/storage/output';
    $copied = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        /** @var SplFileInfo $f */
        $rel = ltrim(str_replace('\\', '/', substr(str_replace('\\', '/', $f->getPathname()), strlen($src))), '/');
        $dest = $target . '/' . $rel;
        if ($f->isDir()) {
            if (!is_dir($dest)) {
                @mkdir($dest, 0775, true);
            }
            continue;
        }
        $destDir = dirname($dest);
        if (!is_dir($destDir) && !mkdir($destDir, 0775, true) && !is_dir($destDir)) {
            warn('跳过（无法创建目录）：' . $rel);
            continue;
        }
        if (copy($f->getPathname(), $dest)) {
            $copied++;
        } else {
            warn('复制失败：' . $rel);
        }
    }
    // 写导出标记（下次导出到同一目录时据此安全清理旧产物）
    @file_put_contents($marker, "SumlyCMS Mini static export\n" . date('c') . "\n");
    // 附带一份静态托管配置说明（重写规则 + 目录结构），省去用户自行摸索
    $readme = "# 静态部署说明\n\n" . "本目录是 SumlyCMS Mini 导出的**完整静态包**，无需 PHP 即可运行。\n\n" . "## 目录结构\n\n" . "```\n" . "index.html            首页（对应 /）\n" . "page/about.html       普通页（对应 /page/about）\n" . "page/about/index.html 同上，兼容无重写规则的静态托管\n" . "product/<slug>.html   产品详情（对应 /product/<slug>）\n" . "llms.txt ai.txt ai-context.json sitemap.xml sitemap-index.xml robots.txt rss.xml   GEO 端点\n" . "assets/               CSS / JS / 图片（必须与 HTML 一起部署）\n" . "```\n\n" . "## Nginx 配置（推荐）\n\n" . "```nginx\n" . "server {\n" . "    root /path/to/this/dir;\n" . "    index index.html;\n" . "    # 静态包 URL 与线上完全一致（/page/about → page/about.html）\n" . "    # 注意：不要加 `/index.html` 兜底 —— 否则不存在的路径会返回首页（200），\n" . "    #       搜索引擎会把任意错误 URL 当成有效页面收录。必须让未知路径真 404。\n" . "    location / {\n" . "        try_files \$uri \$uri.html \$uri/index.html =404;\n" . "    }\n" . "    # GEO 端点给正确的 Content-Type\n" . "    location ~* \\.(txt|xml|json)\$ { default_type application/octet-stream; }\n" . "}\n" . "```\n\n" . "## Apache / 虚拟主机\n\n" . "启用 `mod_rewrite`，规则同上（`try_files` 对应 `FallbackResource` 或 rewrite），\n" . "同样**不要**配置首页兜底，未知路径必须 404。\n\n" . "## 注意事项\n\n" . "- `assets/` 必须一起部署，否则页面无样式；\n" . "- 未知路径必须返回 404，不要兜底到首页（否则错误 URL 会被搜索引擎收录）；\n" . "- 页面内 canonical / JSON-LD 指向导出时的站点地址（可用 `--base` 指定），换域名需重新导出；\n" . "- GEO 三件套（llms.txt / ai.txt / ai-context.json）供 AI 抓取，勿删。\n";
    @file_put_contents($target . '/README-部署说明.md', $readme);
    ok('导出完成：' . $copied . ' 个文件 → ' . $target);
    out('  该目录可直接部署到任意静态托管（Nginx / Apache / OSS / CDN / 对象存储）');
    out('  附 README-部署说明.md（含重写规则）');
    return 0;
}
/** scan：抓取旧站内容 */
function cmdScan($args)
{
    $url = isset($args[0]) ? $args[0] : '';
    if ($url === '') {
        err('用法：php cli/mini.php scan <URL> [sitemap|crawl] [最大页数]');
        return 1;
    }
    $mode = (isset($args[1]) ? $args[1] : 'crawl') === 'sitemap' ? 'sitemap' : 'crawl';
    $maxPages = (int) (isset($args[2]) ? $args[2] : 30);
    if (!preg_match('#^https?://#i', $url)) {
        err('URL 必须以 http/https 开头');
        return 1;
    }
    $fetcher = new WebFetcher();
    $fetcher->config['max_pages'] = $maxPages;
    $fetcher->config['max_depth'] = 2;
    $fetcher->scanMode = $mode;
    if (!$fetcher->init($url)) {
        err('URL 格式无效，无法解析主机');
        return 1;
    }
    if ($mode === 'sitemap') {
        $sitemapUrls = $fetcher->loadSitemapUrls($url);
        if ($sitemapUrls === []) {
            err('未找到可用 sitemap（已尝试 robots.txt 声明与 /sitemap.xml 等常见路径）');
            return 1;
        }
        $fetcher->enqueueUrls($sitemapUrls);
        ok('发现 ' . count($sitemapUrls) . ' 个 sitemap URL');
    }
    $report = $fetcher->run($mode !== 'sitemap');
    // 保存原始页面与报告（供后台「旧站迁移」继续使用）
    $rawDir = root() . '/storage/scan/raw';
    if (!is_dir($rawDir)) {
        mkdir($rawDir, 0775, true);
    }
    foreach ($report['results'] as $r) {
        $u = (string) (isset($r['url']) ? $r['url'] : '');
        $h = (string) (isset($r['content']) ? $r['content'] : '');
        if ($u !== '' && $h !== '') {
            FileWriter::write('scan', 'raw/' . md5($u) . '.html', $h);
        }
    }
    FileWriter::writeJson('scan', 'report.json', $report);
    ok('抓取完成：成功 ' . (int) (isset($report['success']) ? $report['success'] : 0) . ' / 失败 ' . (int) (isset($report['failed']) ? $report['failed'] : 0) . ' / 跳过 ' . (int) (isset($report['skipped']) ? $report['skipped'] : 0));
    out('  原始页面：storage/scan/raw/');
    out('  报告：storage/scan/report.json');
    out('  下一步：登录后台 → 旧站迁移 → 导入到当前站点并发布');
    return 0;
}
/** doctor：环境体检 */
function cmdDoctor()
{
    head('环境体检 · SumlyCMS Mini');
    out('  站点根目录：' . root());
    // PHP 版本
    $req = readRequirements();
    $minPhp = $req['min_php'];
    $phpOk = version_compare(PHP_VERSION, $minPhp, '>=');
    $mark = $phpOk ? 'ok' : 'err';
    $mark('PHP ' . PHP_VERSION . ($phpOk ? '' : '（需 ' . $minPhp . '+）'));
    if ($req['label'] !== '') {
        out('  包类型：' . $req['label']);
    }
    out('  SAPI：' . PHP_SAPI);
    // 授权验签能力
    $sigOk = \Mini\License\Ed25519::available();
    $mark = $sigOk ? 'ok' : 'err';
    $mark('授权验签（Ed25519）' . ($sigOk ? '' : ' 不可用'));
    out('  sodium 扩展：' . (function_exists('sodium_crypto_sign_detached') ? '已装（验签走加速路径）' : '未装（走纯 PHP 实现，功能不受影响）'));
    // 必需扩展
    foreach (['mbstring', 'json', 'dom', 'libxml', 'curl'] as $ext) {
        $loaded = extension_loaded($ext);
        $mark = $loaded ? 'ok' : 'warn';
        $mark('扩展 ' . $ext . ($loaded ? '' : '（缺失，建议安装）'));
    }
    // 目录权限
    head('目录权限');
    foreach (['storage/content', 'storage/config', 'storage/cache', 'storage/media', 'storage/output', 'storage/temp', 'storage/scan'] as $d) {
        $p = root() . '/' . $d;
        if (!is_dir($p)) {
            warn($d . ' 不存在');
            continue;
        }
        $writable = is_writable($p);
        $mark = $writable ? 'ok' : 'err';
        $mark($d . ($writable ? ' 可写' : ' 不可写（需修权限）'));
    }
    // base_url 推导
    head('base_url 推导');
    $auto = Env::detectBaseUrl();
    out('  自动推导：' . ($auto === null ? '(无法推导，使用存储值)' : ($auto === '' ? '(站点根目录)' : $auto)));
    $site = (new Config())->get('site');
    out('  存储值  ：' . (isset($site['base_url']) ? $site['base_url'] : '(空)'));
    out('  环境变量 MINI_BASE_URL：' . (getenv('MINI_BASE_URL') ? getenv('MINI_BASE_URL') : '(未设置)'));
    // 内容统计
    head('内容统计');
    $index = Cache::index();
    $byType = [];
    foreach ($index as $e) {
        $t = (string) (isset($e['type']) ? $e['type'] : 'page');
        $byType[$t] = (isset($byType[$t]) ? $byType[$t] : 0) + 1;
    }
    out('  总页面数：' . count($index));
    foreach ($byType as $t => $n) {
        out('    ' . str_pad($t, 10) . $n);
    }
    // 安全
    head('安全');
    $conf = root() . '/storage/config/auth.json';
    $auth = is_file($conf) ? json_decode((string) file_get_contents($conf), true) : [];
    $hasPassword = (isset($auth['password_hash']) ? $auth['password_hash'] : '') !== '';
    $mark = $hasPassword ? 'ok' : 'err';
    $mark('管理员密码已设置');
    $raw = json_decode((string) file_get_contents(root() . '/storage/config/site.json'), true);
    $aiKey = (string) (($__cg56_1 = json_decode((string) file_get_contents(root() . '/storage/config/ai.json'), true)) !== null && isset($__cg56_1['api_key']) ? $__cg56_1['api_key'] : '');
    $mark = $aiKey === '' ? 'ok' : 'warn';
    $mark('AI 密钥' . ($aiKey === '' ? '未配置（不影响站点运行）' : '已配置（请勿提交到公开仓库）'));
    out();
    return 0;
}
/** routes：列出全部路由 */
function cmdRoutes()
{
    $router = new Router(new Config());
    $index = Cache::index();
    head('可访问路由');
    $rows = [['首页', '/']];
    foreach (['products' => '产品中心', 'services' => '服务介绍', 'cases' => '客户案例', 'articles' => '资讯动态'] as $p => $label) {
        $rows[] = [$label, '/' . $p];
    }
    $rows[] = ['联系', '/contact'];
    $rows[] = ['常见问题', '/faq'];
    foreach ($index as $e) {
        $type = (string) (isset($e['type']) ? $e['type'] : 'page');
        if ($type === 'home' || $type === 'faq' || $type === 'contact') {
            continue;
        }
        $slug = (string) $e['slug'];
        $prefix = $type === 'product' ? 'product' : ($type === 'service' ? 'service' : ($type === 'case' ? 'case' : ($type === 'article' ? 'article' : 'page')));
        $rows[] = [$e['title'] ? $e['title'] : $slug, '/' . $prefix . '/' . $slug];
    }
    foreach (['llms.txt', 'ai.txt', 'ai-context.json', 'sitemap.xml', 'sitemap-index.xml', 'robots.txt', 'rss.xml'] as $g) {
        $rows[] = ['GEO 端点', '/' . $g];
    }
    foreach ($rows as $r) {
        out('  ' . str_pad($r[0], 28) . $r[1]);
    }
    out();
    out('  共 ' . count($rows) . ' 条路由');
    return 0;
}
/**
 * 从参数中解析 --base 的值（供 build / export 共用）。
 */
function staticBaseArg($args)
{
    foreach ($args as $i => $a) {
        $a = (string) $a;
        if (str_starts_with($a, '--base=')) {
            return substr($a, 7);
        }
        if ($a === '--base' && isset($args[$i + 1])) {
            return (string) $args[$i + 1];
        }
    }
    return '';
}
// ------------------------------------------------------------------
// 分发
// ------------------------------------------------------------------
$cmd = isset($argv[1]) ? $argv[1] : 'help';
$args = array_slice($argv, 2);
switch ($cmd) {
    case 'serve':
        exit(cmdServe($args));
    case 'build':
        exit(cmdBuild(staticBaseArg($args)));
    case 'index':
        exit(cmdIndex());
    case 'export':
        exit(cmdExport($args));
    case 'scan':
        exit(cmdScan($args));
    case 'doctor':
        exit(cmdDoctor());
    case 'routes':
        exit(cmdRoutes());
    default:
        head('SumlyCMS Mini CLI');
        out('  php cli/mini.php serve [host:port]   启动内置服务器（零依赖预览）');
        out('  php cli/mini.php build [--base URL]   重建索引 + 生成静态包');
        out('  php cli/mini.php export <目录> [--base URL]  导出全站静态文件');
        out('  php cli/mini.php index                仅重建内容索引');
        out('  php cli/mini.php export <目录>        导出全站静态文件');
        out('  php cli/mini.php scan <URL> [mode]     抓取旧站内容');
        out('  php cli/mini.php doctor               环境体检');
        out('  php cli/mini.php routes                列出全部路由');
        out();
        exit($cmd === 'help' ? 0 : 1);
}