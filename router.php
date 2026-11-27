<?php

/**
 * 版本守卫要抢在解析请求路径之前：低版本上要先说清楚该换哪个包。
 */
require __DIR__ . '/framework/VersionGuard.php';
mini_version_guard(__DIR__ . '/storage/config/requirements.json');
/**
 * 通用前端控制器（Front Controller）—— 适用于**任何**能运行 PHP 的环境。
 *
 * 用法：
 *   php -S 0.0.0.0:8000 router.php          （PHP 内置服务器）
 *   Apache  → .htaccess 指向本文件
 *   IIS     → web.config 指向本文件
 *   CGI     → 把本文件设为路由脚本
 *
 * 职责：
 *   1. 静态资源直通（CSS/JS/图片/媒体）——不经 PHP，交给 web server 直接输出
 *   2. 敏感路径拦截 → 404（PHP 层兜底，不依赖 web 服务器规则）
 *   3. 301 重定向（读 storage/config/redirects.json）
 *   4. 其余请求交由前台 index.php 处理
 *
 * 说明：目录结构与既有部署完全一致，无需迁移任何文件。
 */
// ---- 站点根目录 ----
$root = __DIR__;
// ---- 解析请求路径 ----
$uri = (string) parse_url((string) (isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/'), PHP_URL_PATH);
$uri = rawurldecode($uri);
if ($uri === '') {
    $uri = '/';
}
// ---- 自我保护：禁止直接访问本文件 ----
// 本文件只能作为 web server 的路由脚本被加载。
// 若被当作普通脚本直接访问（REQUEST_URI 指向自身），下面的静态文件分支
// 会 `require` 自己 → 无限递归 → 内存耗尽。此处直接 404 终止。
if (strcasecmp(basename($uri), 'router.php') === 0) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>404</title><h1>404 Not Found</h1>';
    return true;
}
// ---- 安全守卫：敏感目录/文件直接 404（与 nginx 规则等价） ----
$blockedDirs = ['/framework/', '/templates/', '/storage/', '/cli/', '/.git/', '/.svn/', '/.hg/'];
$allowedDirs = ['/storage/media/', '/storage/output/'];
$blockedFile = '#(\.user\.ini|\.htaccess|\.htpasswd|\.env.*|composer\.(json|lock)|\.sql(\.gz)?|README\.md|LICENSE\.txt|router\.php|\.bak|\.old|\.log|\.tmp|\.swp)$#i';
// 备份目录段（_bak*）：含旧版入口源码，任何层级命中即拦截
$blockedSegment = '#(^|/)(_bak[^/]*)(/|$)#i';
// 根目录一层的 Markdown 内部文档（README.md / DELIVERY.md / CHANGELOG.md …）
$blockedRootMd = '#^/[^/]+\.md$#i';
$isBlocked = false;
if ($uri !== '/') {
    $allowed = false;
    foreach ($allowedDirs as $d) {
        if (stripos($uri, $d) === 0) {
            $allowed = true;
            break;
        }
    }
    if (!$allowed) {
        foreach ($blockedDirs as $d) {
            if (stripos($uri, $d) === 0) {
                $isBlocked = true;
                break;
            }
        }
        if (!$isBlocked && preg_match($blockedSegment, $uri)) {
            $isBlocked = true;
        }
        if (!$isBlocked && preg_match($blockedRootMd, $uri)) {
            $isBlocked = true;
        }
        if (!$isBlocked && preg_match($blockedFile, $uri)) {
            $isBlocked = true;
        }
    }
}
if ($isBlocked) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>404</title><h1>404 Not Found</h1>';
    return true;
}
// ---- 静态资源直通：交回 web server 直接输出（不进入 PHP） ----
$candidate = $root . $uri;
if ($uri !== '/' && is_file($candidate)) {
    // PHP 源文件：交由对应脚本自身处理（保留脚本级鉴权与路由）
    if (preg_match('#\.php$#i', $candidate)) {
        $_SERVER['SCRIPT_NAME'] = '/' . ltrim(substr($candidate, strlen($root)), '/');
        $_SERVER['SCRIPT_FILENAME'] = $candidate;
        require $candidate;
        return true;
    }
    // 其余静态文件：返回 false 由 web server 直接输出
    return false;
}
// ---- 目录请求 → 尝试 index.php / index.html ----
if ($uri !== '/' && is_dir($candidate)) {
    foreach (['index.php', 'index.html'] as $idx) {
        if (is_file($candidate . '/' . $idx)) {
            $target = rtrim($candidate . '/' . $idx, '/');
            $_SERVER['SCRIPT_NAME'] = '/' . ltrim(substr($target, strlen($root)), '/');
            $_SERVER['SCRIPT_FILENAME'] = $target;
            require $target;
            return true;
        }
    }
}
// ---- 动态请求：交由前台入口处理 ----
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
require $root . '/index.php';
return true;