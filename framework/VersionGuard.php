<?php

/**
 * PHP 版本守卫。
 *
 * 主力包要求 PHP 8.0 以上；PHP 5.6 兼容包要求 5.6 以上。
 * 若包被放到版本不够的服务器上，页面先弹出这段提示，
 * 而不是让人对着白屏猜原因。
 *
 * 这段代码刻意写成 PHP 5.6 也能解析的样子：不带命名空间、不带类型声明、
 * 不依赖框架，能在 Loader 加载之前独立工作。各入口文件在 require 框架
 * 之前先调用一次 mini_version_guard()。
 */
if (!function_exists('mini_version_guard')) {
    /**
     * @param string $requirementsFile requirements.json 路径
     */
    function mini_version_guard($requirementsFile)
    {
        $min = '5.6';
        $pkg = 'SumlyCMS Mini';
        $note = '';

        if (is_file($requirementsFile)) {
            $req = json_decode((string) @file_get_contents($requirementsFile), true);
            if (is_array($req)) {
                if (isset($req['min_php']) && $req['min_php'] !== '') {
                    $min = (string) $req['min_php'];
                }
                if (isset($req['label']) && $req['label'] !== '') {
                    $pkg = (string) $req['label'];
                }
                if (isset($req['note']) && $req['note'] !== '') {
                    $note = (string) $req['note'];
                }
            }
        }

        if (version_compare(PHP_VERSION, $min, '<')) {
            if (!headers_sent()) {
                http_response_code(403);
                header('Content-Type: text/html; charset=utf-8');
            }
            $ver = htmlspecialchars(PHP_VERSION, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $mn  = htmlspecialchars($min, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $pk  = htmlspecialchars($pkg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $nt  = htmlspecialchars($note, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
                . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<title>PHP 版本过低</title></head>'
                . '<body style="font-family:system-ui,sans-serif;background:#f1f5f9;color:#0f172a;padding:40px">'
                . '<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:12px;padding:28px;'
                . 'box-shadow:0 1px 3px rgba(0,0,0,.1)">'
                . '<h1 style="font-size:20px;margin:0 0 12px">当前 PHP 版本跑不了这个包</h1>'
                . '<p style="line-height:1.8;color:#334155">服务器是 PHP ' . $ver . '，'
                . $pk . ' 需要 PHP ' . $mn . ' 以上。</p>';
            if ($nt !== '') {
                echo '<p style="line-height:1.8;color:#334155">' . $nt . '</p>';
            }
            echo '<p style="line-height:1.8;color:#334155">换用兼容包，或让主机商把 PHP 版本升上去，'
                . '站点就能正常装。</p></div></body></html>';
            exit;
        }
    }
}
