<?php
declare(strict_types=1);
/**
 * SVG 图形验证码：纯 PHP 生成，零依赖、无需 GD 扩展。
 * 答案存 session（一次性），浏览器点击图片可刷新（带随机 query 绕过缓存）。
 */
require __DIR__ . '/../framework/Loader.php';
\Mini\Loader::register();

use Mini\Auth;
use Mini\Env;

define('SESSION_TTL', 30 * 86400);
$__sessDir = dirname(__DIR__) . '/storage/sessions';
if (!is_dir($__sessDir)) { @mkdir($__sessDir, 0775, true); }
if (is_dir($__sessDir) && is_writable($__sessDir)) { session_save_path($__sessDir); }
ini_set('session.gc_maxlifetime', (string) SESSION_TTL);
ini_set('session.cookie_lifetime', (string) SESSION_TTL);
session_name('mini_admin_sid');
session_set_cookie_params(['lifetime' => SESSION_TTL, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
session_start();

$code = Auth::newCaptchaCode();
$_SESSION['captcha'] = $code;
$_SESSION['captcha_at'] = time();

// SVG 画布：白色底 + 浅灰干扰线 + 4 个彩色旋转字符
$w = 132; $h = 44;
$colors = ['#1d4ed8', '#0f766e', '#b91c1c', '#7c3aed', '#1e293b', '#c2410c'];
$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '">';
$svg .= '<rect width="100%" height="100%" fill="#f8fafc"/>';
// 干扰线
for ($i = 0; $i < 5; $i++) {
    $x1 = random_int(0, $w); $y1 = random_int(0, $h);
    $x2 = random_int(0, $w); $y2 = random_int(0, $h);
    $c = $colors[random_int(0, count($colors) - 1)];
    $svg .= '<line x1="' . $x1 . '" y1="' . $y1 . '" x2="' . $x2 . '" y2="' . $y2
        . '" stroke="' . $c . '" stroke-opacity="0.25" stroke-width="1"/>';
}
// 干扰点
for ($i = 0; $i < 18; $i++) {
    $svg .= '<circle cx="' . random_int(0, $w) . '" cy="' . random_int(0, $h) . '" r="1" fill="#94a3b8" fill-opacity="0.5"/>';
}
// 字符：等间距 + 随机旋转 + 随机颜色 + 轻微缩放
$chars = str_split($code);
$n = count($chars);
$step = ($w - 20) / $n;
foreach ($chars as $i => $ch) {
    $x = 12 + $i * $step + random_int(-2, 2);
    $y = 30 + random_int(-3, 3);
    $rot = random_int(-22, 22);
    $size = random_int(21, 27);
    $c = $colors[random_int(0, count($colors) - 1)];
    $svg .= '<text x="' . $x . '" y="' . $y . '" font-family="Verdana,Arial,sans-serif" font-size="' . $size
        . '" font-weight="bold" fill="' . $c . '" transform="rotate(' . $rot . ' ' . $x . ' ' . $y . ')">'
        . htmlspecialchars($ch, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</text>';
}
$svg .= '</svg>';

if (!headers_sent()) {
    Env::header('Content-Type', 'image/svg+xml; charset=utf-8');
    Env::header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    Env::header('Pragma', 'no-cache');
}
echo $svg;
