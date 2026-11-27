<?php
declare(strict_types=1);

// 版本守卫要抢在框架加载之前：框架里有 PHP 7+ 语法，低版本上会直接解析失败。
require __DIR__ . '/framework/VersionGuard.php';
mini_version_guard(__DIR__ . '/storage/config/requirements.json');

require __DIR__ . '/framework/Loader.php';
\Mini\Loader::register();

use Mini\Config;
use Mini\Env;
use Mini\Guard;
use Mini\Router;

/**
 * 前台唯一入口：安全守卫 + 301 重定向 + 内容路由。
 *
 * 设计要点（跨环境可移植）：
 *   - 所有 SAPI 差异统一由 Env 封装，本文件不直接读 $_SERVER
 *   - 敏感路径与 301 规则由 Guard 在 PHP 层兜底（不依赖 nginx 规则）
 *   - 路由输出由 Router 返回 Response，Web / CLI 共用同一套逻辑
 */
$path = Env::requestPath();

// ---- 安全守卫：敏感目录/文件 → 404（PHP 层兜底，不依赖 web 服务器规则） ----
if (Guard::isBlocked($path)) {
    Env::status(404);
    Env::header('Content-Type', 'text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>404</title><h1>404 Not Found</h1>';
    exit;
}

// ---- 301 重定向：旧站 URL → 新站 URL（PHP 层兜底） ----
$redirect = Guard::redirectFor($path);
if ($redirect !== null) {
    Env::redirect($redirect, 301);
    exit;
}

// ---- 内容路由 ----
$config = new Config();
(new Router($config))->dispatch();
