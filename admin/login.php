<?php
declare(strict_types=1);
require __DIR__ . '/../framework/Loader.php';
\Mini\Loader::register();

use Mini\Auth;
use Mini\Config;
use Mini\Env;
use Mini\Guard;

// ---- 会话：与 admin/index.php 保持一致的 30 天免登录配置 ----
define('SESSION_TTL', 30 * 86400); // 30 天
$__sessDir = dirname(__DIR__) . '/storage/sessions';
if (!is_dir($__sessDir)) { @mkdir($__sessDir, 0775, true); }
if (is_dir($__sessDir) && is_writable($__sessDir)) {
    session_save_path($__sessDir);
}
ini_set('session.gc_maxlifetime', (string) SESSION_TTL);
ini_set('session.cookie_lifetime', (string) SESSION_TTL);

session_name('mini_admin_sid');
if (PHP_VERSION_ID >= 70300) {
    session_set_cookie_params([
        'lifetime' => SESSION_TTL,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
} else {
    session_set_cookie_params(SESSION_TTL, '/', '', false, true);
}
session_start();

// 已登录直接进后台
if (!empty($_SESSION['admin_ok'])) {
    Env::redirect('index.php', 302);
    exit;
}

// 首次访问自动迁移旧单密码为 admin 账号（保留旧字段作回退，不锁死）
Auth::ensureMigrated();

$error = '';
$timeout = !empty($_GET['timeout']);

if (Env::requestMethod() === 'POST') {
    $user = (string) ($_POST['username'] ?? '');
    $pwd  = (string) ($_POST['password'] ?? '');
    $cap  = (string) ($_POST['captcha'] ?? '');
    // 验证码先校验（一次性，用完即清）；错误或过期一律拒绝
    if (!Auth::checkCaptcha($cap)) {
        $error = '验证码错误或已过期，请点击图片刷新后重试';
        usleep(200000);
    } else {
        $r = Auth::verify($user, $pwd);
        if (!$r['ok']) {
            $error = $r['error'];
            usleep(300000); // 简单防爆破
        } else {
            session_regenerate_id(true);
            $_SESSION['admin_ok'] = true;
            $_SESSION['admin_user'] = $r['user'];
            $_SESSION['login_at'] = time();
            unset($_SESSION['captcha'], $_SESSION['captcha_at']);
            // 显式重发持久 cookie（regenerate 后的新 SID 也要 30 天，确保关浏览器不掉线）
            if (!headers_sent()) {
                if (PHP_VERSION_ID >= 70300) {
                    setcookie(session_name(), session_id(), [
                        'expires'  => time() + SESSION_TTL,
                        'path'     => '/',
                        'httponly' => true,
                        'samesite' => 'Lax',
                    ]);
                } else {
                    setcookie(session_name(), session_id(), time() + SESSION_TTL, '/', '', false, true);
                }
            }
            Env::redirect('index.php', 302);
            exit;
        }
    }
}
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>登录 - SumlyCMS Mini</title>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 32 32%27%3E%3Crect width=%2732%27 height=%2732%27 rx=%276%27 fill=%27%232563eb%27/%3E%3Ctext x=%2716%27 y=%2723%27 font-size=%2720%27 text-anchor=%27middle%27 fill=%27white%27%3ES%3C/text%3E%3C/svg%3E">
<link rel="stylesheet" href="../admin/assets/admin.css">
<script src="assets/admin.js"></script>
<script src="assets/vendor/tailwind/tailwind-3.4.17.js"></script>
<script>if(window.tailwind){tailwind.config={theme:{extend:{fontFamily:{sans:["-apple-system","PingFang SC","Microsoft YaHei","sans-serif"]}}}};}</script>
</head>
<body class="min-h-screen flex items-center justify-center bg-gradient-to-br from-slate-900 via-slate-800 to-blue-900 p-4" style="font-family:-apple-system,'PingFang SC','Microsoft YaHei',sans-serif">
  <div class="w-full max-w-sm bg-white rounded-2xl p-8 shadow-2xl shadow-black/40">
    <div class="text-2xl font-extrabold text-slate-900">SumlyCMS <span class="text-blue-600">Mini</span></div>
    <p class="text-slate-500 mt-1.5 mb-6 text-sm">轻量 · 固定模板 · 纯文件存储</p>
    <?php if ($timeout): ?><div class="flex items-start gap-2 mb-4 px-4 py-2.5 rounded-lg text-sm bg-amber-50 border border-amber-200 text-amber-800"><span class="font-bold">!</span><span>会话已超时，请重新登录。</span></div><?php endif; ?>
    <?php if ($error): ?><div class="flex items-start gap-2 mb-4 px-4 py-2.5 rounded-lg text-sm bg-red-50 border border-red-200 text-red-700"><span class="font-bold">✕</span><span><?= e($error) ?></span></div><?php endif; ?>
    <form method="post" autocomplete="off">
      <div class="mb-3">
        <label class="block text-xs text-slate-500 mb-1.5">用户名</label>
        <input type="text" name="username" required placeholder="用户名（默认 admin）" autofocus autocomplete="username"
               class="w-full rounded-lg border border-slate-300 bg-white text-slate-800 px-3.5 py-3 text-sm focus:outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 transition">
      </div>
      <div class="mb-3">
        <label class="block text-xs text-slate-500 mb-1.5">密码</label>
        <input type="password" name="password" required placeholder="密码" autocomplete="current-password"
               class="w-full rounded-lg border border-slate-300 bg-white text-slate-800 px-3.5 py-3 text-sm focus:outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 transition">
      </div>
      <div class="mb-4">
        <label class="block text-xs text-slate-500 mb-1.5">验证码</label>
        <div class="flex gap-2">
          <input type="text" name="captcha" required placeholder="右侧字符" maxlength="6" autocomplete="off"
                 class="flex-1 rounded-lg border border-slate-300 bg-white text-slate-800 px-3.5 py-3 text-sm uppercase tracking-widest focus:outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 transition">
          <img src="captcha.php" alt="验证码" title="点击刷新验证码" onclick="this.src='captcha.php?t='+Date.now()"
               class="h-[46px] w-[132px] rounded-lg border border-slate-300 cursor-pointer select-none" style="image-rendering:auto">
        </div>
        <p class="text-slate-400 text-[10px] mt-1 mb-0">看不清？点击图片刷新。验证码不区分大小写。</p>
      </div>
      <button type="submit" class="w-full border-0 rounded-lg bg-blue-600 hover:bg-blue-700 text-white px-5 py-3 text-sm font-semibold cursor-pointer transition-colors">登录</button>
    </form>
    <p class="text-slate-400 text-[11px] leading-relaxed mt-5">忘记密码？可通过 FTP 删除 storage/config/auth.json 后重新访问 install.php 重置。</p>
  </div>
</body>
</html>
