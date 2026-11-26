<?php
declare(strict_types=1);

namespace Mini;

/**
 * 运行环境适配层（SAPI 解耦）。
 *
 * 框架中**唯一**允许直接触碰 $_SERVER / getenv / header() 的地方。
 * 其余代码一律通过 Env 访问运行环境，从而解除对
 * nginx+PHP-FPM+Linux 的绑定：
 *
 *   - nginx + PHP-FPM / Apache + mod_php / IIS + FastCGI
 *   - PHP 内置服务器（php -S ... router.php）
 *   - CGI / FastCGI 裸跑 / CLI（php cli/mini.php ...）
 *
 * 设计原则：
 *   1. 任何 SAPI 缺失的信息一律返回安全默认值，绝不抛异常；
 *   2. CLI 下 header()/http_response_code() 全部静默跳过（避免 "headers already sent" 之外的噪声）；
 *   3. base_url 推导优先级：显式覆盖 > 环境变量 > SCRIPT_NAME > SCRIPT_FILENAME > 存储配置。
 */
final class Env
{
    /** 显式强制 base_url（CLI / 特殊部署用），null = 未设置 */
    private static ?string $forcedBaseUrl = null;

    /** 显式强制站点来源（协议+主机），CLI 静态导出用；null = 未设置 */
    private static ?string $forcedOrigin = null;

    /** 推导结果缓存（key: base|env|script） */
    private static ?string $detectedBaseUrl = null;
    private static bool $baseDetected = false;

    /** 是否已发送过响应头 */
    private static bool $headersSent = false;

    // ------------------------------------------------------------------
    // 基础环境判定
    // ------------------------------------------------------------------

    /** 是否为命令行环境 */
    public static function isCli(): bool
    {
        return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
    }

    /** 是否为 Web 请求环境 */
    public static function isWeb(): bool
    {
        return !self::isCli();
    }

    /** 站点物理根目录（统一为正斜杠，跨平台） */
    public static function root(): string
    {
        return str_replace('\\', '/', Loader::root());
    }

    /** 安全读取 $_SERVER */
    public static function server(string $key, string $default = ''): string
    {
        $v = $_SERVER[$key] ?? null;
        if (is_string($v)) {
            return $v;
        }
        if (is_scalar($v)) {
            return (string) $v;
        }
        return $default;
    }

    // ------------------------------------------------------------------
    // 请求信息
    // ------------------------------------------------------------------

    /** 当前请求方法（大写） */
    public static function requestMethod(): string
    {
        $m = strtoupper(self::server('REQUEST_METHOD', 'GET'));
        return $m !== '' ? $m : 'GET';
    }

    /** 完整请求 URI（含 query） */
    public static function requestUri(): string
    {
        $uri = self::server('REQUEST_URI');
        if ($uri === '') {
            return '/';
        }
        return $uri;
    }

    /** 请求 URI 的路径部分（去 query，未 urldecode） */
    public static function requestPath(): string
    {
        $path = parse_url(self::requestUri(), PHP_URL_PATH);
        return is_string($path) && $path !== '' ? $path : '/';
    }

    /** 请求 query 字符串（不含 ?） */
    public static function queryString(): string
    {
        $qs = parse_url(self::requestUri(), PHP_URL_QUERY);
        return is_string($qs) ? $qs : '';
    }

    /** 主机名（含端口） */
    public static function host(): string
    {
        $host = self::server('HTTP_HOST');
        if ($host !== '') {
            return $host;
        }
        $name = self::server('SERVER_NAME');
        if ($name !== '') {
            $port = self::server('SERVER_PORT');
            $defaultPort = self::server('HTTPS') !== '' && self::server('HTTPS') !== 'off' ? '443' : '80';
            return ($port !== '' && $port !== $defaultPort) ? $name . ':' . $port : $name;
        }
        return '';
    }

    /** 是否 HTTPS（含反代 X-Forwarded-Proto） */
    public static function isHttps(): bool
    {
        $https = self::server('HTTPS');
        if ($https !== '' && strtolower($https) !== 'off') {
            return true;
        }
        $proto = strtolower(self::server('HTTP_X_FORWARDED_PROTO'));
        if ($proto !== '') {
            // 可能形如 "https,http"
            $first = trim(explode(',', $proto)[0]);
            return $first === 'https';
        }
        return false;
    }

    /** 当前协议：http / https */
    public static function scheme(): string
    {
        return self::isHttps() ? 'https' : 'http';
    }

    /** 站点来源（协议+主机），无 host 时返回空串 */
    public static function origin(): string
    {
        if (self::$forcedOrigin !== null) {
            return self::$forcedOrigin;
        }
        $host = self::host();
        return $host !== '' ? self::scheme() . '://' . $host : '';
    }

    /**
     * 强制站点来源（CLI 静态导出用）。
     *
     * CLI 下没有 HTTP_HOST，canonical / og:url / JSON-LD @id 会退化成相对路径，
     * 导致导出的静态包部署到别的域名时，搜索引擎抓到的 canonical 指向错误地址。
     * 导出时用本方法显式指定目标来源（如 https://example.com）。
     *
     * @param string|null $origin 形如 https://example.com；传 null / '' 取消覆盖
     */
    public static function forceOrigin(?string $origin): void
    {
        $origin = trim((string) $origin);
        self::$forcedOrigin = ($origin === '') ? null : rtrim($origin, '/');
    }

    /** 客户端 IP */
    public static function remoteAddr(): string
    {
        $ip = self::server('REMOTE_ADDR');
        if ($ip !== '') {
            return $ip;
        }
        $xf = self::server('HTTP_X_FORWARDED_FOR');
        if ($xf !== '') {
            $parts = explode(',', $xf);
            return trim($parts[0]);
        }
        return '';
    }

    /** 当前执行的脚本 URL 路径 */
    public static function scriptName(): string
    {
        return self::server('SCRIPT_NAME');
    }

    /** 当前执行的脚本物理路径 */
    public static function scriptFilename(): string
    {
        return self::server('SCRIPT_FILENAME');
    }

    // ------------------------------------------------------------------
    // base_url 推导
    // ------------------------------------------------------------------

    /** 显式指定 base_url（CLI / 子路径部署用；传 null 恢复自动推导） */
    public static function forceBaseUrl(?string $url): void
    {
        self::$forcedBaseUrl = $url;
        self::$baseDetected = false;
        self::$detectedBaseUrl = null;
    }

    /**
     * 推导站点根路径（base_url）。
     * 返回值不带尾斜杠；站点部署在域名根时返回空串 ''。
     * 无法推导时返回 null（CLI 默认）。
     */
    public static function detectBaseUrl(): ?string
    {
        if (self::$baseDetected) {
            return self::$detectedBaseUrl;
        }
        self::$baseDetected = true;
        self::$detectedBaseUrl = self::computeBaseUrl();
        return self::$detectedBaseUrl;
    }

    private static function computeBaseUrl(): ?string
    {
        // 1) 显式强制
        if (self::$forcedBaseUrl !== null) {
            return self::normalizeBase(self::$forcedBaseUrl);
        }

        // 2) 环境变量（容器 / 反代子路径 / php -S 显式声明）
        $env = getenv('MINI_BASE_URL');
        if (is_string($env) && trim($env) !== '') {
            return self::normalizeBase(trim($env));
        }

        // 3) SCRIPT_NAME 指向真实入口脚本（nginx / Apache / IIS 标准行为）
        $script = str_replace('\\', '/', self::scriptName());
        if ($script !== '' && self::isEntrypointName(basename($script))) {
            return self::baseFromDir(dirname($script));
        }

        // 4) SCRIPT_FILENAME 相对物理根目录（php -S router 模式 / CGI 裸跑）
        $filename = str_replace('\\', '/', self::scriptFilename());
        if ($filename !== '' && self::isEntrypointName(basename($filename))) {
            $root = self::root();
            if ($root !== '' && strpos($filename, $root) === 0) {
                $rel = trim(substr($filename, strlen($root)), '/');
                if ($rel !== '' && !str_contains($rel, '..')) {
                    return self::baseFromDir(dirname('/' . $rel));
                }
            }
        }

        // 5) 无法推导
        return null;
    }

    /** 入口脚本文件名白名单 */
    private static function isEntrypointName(string $name): bool
    {
        $name = strtolower($name);
        return $name === 'index.php' || $name === 'router.php';
    }

    /** 由目录生成 base_url（自动剥离末尾 /admin） */
    private static function baseFromDir(string $dir): string
    {
        $dir = trim(str_replace('\\', '/', $dir), '/');
        if ($dir === '.' ) {
            $dir = '';
        }
        if ($dir === 'admin' || substr($dir, -6) === '/admin') {
            $dir = trim(substr($dir, 0, -6), '/');
        }
        return $dir === '' ? '' : '/' . $dir;
    }

    /** 归一化显式 base_url */
    private static function normalizeBase(string $url): string
    {
        $url = trim(str_replace('\\', '/', $url));
        if ($url === '' || $url === '/') {
            return '';
        }
        return '/' . trim($url, '/');
    }

    // ------------------------------------------------------------------
    // 响应输出
    // ------------------------------------------------------------------

    /** 发送响应头（CLI 下静默跳过） */
    public static function header(string $name, string $value): void
    {
        if (self::isCli()) {
            return;
        }
        if (self::$headersSent || headers_sent()) {
            return;
        }
        header($name . ': ' . $value);
        self::$headersSent = true;
    }

    /** 设置 HTTP 状态码（CLI 下静默跳过） */
    public static function status(int $code): void
    {
        if (self::isCli()) {
            return;
        }
        if (headers_sent()) {
            return;
        }
        http_response_code($code);
    }

    /** 发送响应 */
    public static function send(Response $response): void
    {
        foreach ($response->headers as $name => $value) {
            self::header((string) $name, (string) $value);
        }
        self::status($response->status);
        echo $response->body;
    }

    /** 发送重定向（Location） */
    public static function redirect(string $location, int $code = 302): void
    {
        self::header('Location', $location);
        self::status($code);
        self::header('Content-Type', 'text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><title>Redirecting</title>'
            . '<p>Redirecting to <a href="' . htmlspecialchars($location, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars($location, ENT_QUOTES, 'UTF-8') . '</a></p>';
    }
}
