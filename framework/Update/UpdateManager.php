<?php
declare(strict_types=1);

namespace Mini\Update;

use Mini\Backup;
use Mini\Cache;
use Mini\Env;
use Mini\License\DomainNormalizer;
use Mini\License\Ed25519;
use Mini\License\LicenseStorage;
use Mini\License\LicenseVerifier;
use Mini\Loader;

/**
 * SumlyCMS Mini 独立在线更新器（与完整版的 Update 体系完全无关）。
 *
 * 安全模型（四道闸）：
 *   1. 清单签名：manifest.json 原文用 Ed25519 离线私钥签名，本机内置公钥验签；
 *      签名不通过直接拒绝，不降级、不「仅 HTTPS 信任」。
 *   2. 包完整性：ZIP 按清单的 size + SHA256 逐字节校验。
 *   3. 路径白名单：只覆盖 framework/ admin/ templates/ assets/ cli/ 与 4 个根文件，
 *      严禁 storage/（内容、配置、授权）、.well-known/、.htaccess 等被写入；
 *      拒绝 .. / 绝对路径 / 反斜杠 / 隐藏文件 / 符号链接。
 *   4. 可回滚：覆盖前把每个目标文件整包备份；写入或完整性复核失败自动回滚。
 *
 * 另外：所有 PHP 文件在落地前用 TOKEN_PARSE 做语法检查，避免把站点写崩。
 * 更新源只接受 HTTPS，且禁止 IP 字面量 / localhost / 解析到内网的地址。
 */
final class UpdateManager
{
    private const DEFAULT_SOURCE   = 'https://cms.wang/public/download/mini/manifest.json';

    /**
     * 授权通道：带本机安装身份向授权中心换取该许可证可获取的更新范围。
     * 拿不到就回落到公开清单，只拿安全补丁。
     */
    private const AUTH_ENDPOINT    = 'https://cms.wang/api/mini/update/manifest';

    private const CHECK_TTL        = 86400;          // 自动检查：每日最多一次
    private const HTTP_TIMEOUT     = 8;
    private const AUTO_TIMEOUT     = 4;              // 后台静默检查的超时（不拖慢页面）
    private const DOWNLOAD_TIMEOUT = 180;
    private const MAX_MANIFEST     = 65536;
    private const MAX_SIG          = 4096;
    private const MAX_PACKAGE      = 67108864;       // 64 MB
    private const MAX_ENTRIES      = 3000;
    private const MAX_FILE_BYTES   = 8388608;        // 单文件 8 MB

    /** 允许被更新的路径前缀 —— storage/ 永不在此列 */
    private const ALLOW_PREFIX = ['framework/', 'admin/', 'templates/', 'assets/', 'cli/'];
    private const ALLOW_ROOT   = ['index.php', 'router.php', 'README.md', 'LICENSE.txt'];
    private const CRITICAL     = [
        'framework/Loader.php',
        'framework/Update/Version.php',
        'admin/index.php',
        'index.php',
    ];

    private string $root;

    public function __construct()
    {
        $this->root = rtrim(Loader::root(), '/\\');
    }

    // ==================== 基础 ====================

    public static function version(): string
    {
        return Version::CURRENT;
    }

    public static function defaultSource(): string
    {
        return self::DEFAULT_SOURCE;
    }

    private function storage(string $rel): string
    {
        return $this->root . '/storage/' . ltrim($rel, '/');
    }

    private function readJson(string $path): array
    {
        if (!is_file($path)) { return []; }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') { return []; }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    /** 本机包类型标识（php8 / php56），构建时写入 requirements.json */
    private function localPackageId(): string
    {
        $req = $this->readJson($this->storage('config/requirements.json'));
        return isset($req['package']) ? (string) $req['package'] : '';
    }

    /** 本机 PHP 版本门槛，构建时写入 requirements.json */
    private function localMinPhp(): string
    {
        $req = $this->readJson($this->storage('config/requirements.json'));
        if (isset($req['min_php']) && (string) $req['min_php'] !== '') {
            return (string) $req['min_php'];
        }
        return '5.6';
    }

    /**
     * 从清单里挑出适合本机的更新包。
     *
     * 清单的 packages 按包类型分列（php8 / php56），本机优先取与自身
     * package id 相同的那份，避免主力包站点被降到兼容包、兼容包站点被升到主力包。
     * 取不到就挑门槛不高于当前 PHP 的、门槛最高的那一份。
     * 老清单只有单个 package 字段，照旧用。
     *
     * @return array{pkg: array|null, id: string}
     */
    private function pickPackage(array $mf): array
    {
        $packages = (isset($mf['packages']) && is_array($mf['packages'])) ? $mf['packages'] : null;
        if ($packages && count($packages) > 0) {
            $localId = $this->localPackageId();
            if ($localId !== '' && isset($packages[$localId]) && is_array($packages[$localId])) {
                return ['pkg' => $packages[$localId], 'id' => $localId];
            }
            $best = null;
            $bestId = '';
            $bestMin = '';
            foreach ($packages as $id => $item) {
                if (!is_array($item)) { continue; }
                $min = isset($item['min_php']) ? (string) $item['min_php'] : '';
                if ($min === '' || version_compare(PHP_VERSION, $min, '<')) { continue; }
                if ($bestMin === '' || version_compare($min, $bestMin, '>')) {
                    $best = $item;
                    $bestId = (string) $id;
                    $bestMin = $min;
                }
            }
            if (is_array($best)) {
                return ['pkg' => $best, 'id' => $bestId];
            }
            return ['pkg' => null, 'id' => ''];
        }
        $pkg = isset($mf['package']) ? $mf['package'] : null;
        return ['pkg' => is_array($pkg) ? $pkg : null, 'id' => ''];
    }

    private function writeJson(string $path, array $data): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) { return false; }
        if (!is_writable($dir)) { return false; }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        return $json !== false && @file_put_contents($path, $json, LOCK_EX) !== false;
    }

    // ==================== 更新源 ====================

    public function source(): string
    {
        $cfg = $this->readJson($this->storage('config/update.json'));
        $url = trim((string) ($cfg['source_url'] ?? ''));
        return $url !== '' && self::safeUrl($url) ? $url : self::DEFAULT_SOURCE;
    }

    public function isCustomSource(): bool
    {
        return $this->source() !== self::DEFAULT_SOURCE;
    }

    /** 保存自定义更新源；空串 = 恢复官方默认 */
    public function setSource(string $url): array
    {
        $url = trim($url);
        if ($url !== '' && !self::safeUrl($url)) {
            return ['ok' => false, 'error' => '更新源必须是 HTTPS 地址，且不能是 IP、本机或内网地址'];
        }
        $ok = $this->writeJson($this->storage('config/update.json'), [
            'source_url' => $url,
            'updated_at' => date('c'),
        ]);
        if (!$ok) { return ['ok' => false, 'error' => '配置写入失败：storage/config 不可写']; }
        @unlink($this->storage('temp/update_check.json'));   // 让下次检查立即生效
        return ['ok' => true, 'source_url' => $url !== '' ? $url : self::DEFAULT_SOURCE];
    }

    /** SSRF 防护：仅 HTTPS 域名，禁止凭据、IP 字面量、localhost、解析到私有网段 */
    private static function safeUrl(string $url): bool
    {
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https') { return false; }
        $host = strtolower((string) ($p['host'] ?? ''));
        if ($host === '' || isset($p['user']) || isset($p['pass'])) { return false; }
        if (filter_var($host, FILTER_VALIDATE_IP)) { return false; }
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) { return false; }
        if (!preg_match('/^[a-z0-9.\-]+$/', $host)) { return false; }
        $ip = @gethostbyname($host);
        if ($ip !== $host && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        return true;
    }

    /** 包地址轻校验：HTTPS + 非空域名 + 非 IP（不做 DNS 解析，避免拖慢检查） */
    private static function safePackageUrl(string $url): bool
    {
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https') { return false; }
        $host = strtolower((string) ($p['host'] ?? ''));
        return $host !== '' && !filter_var($host, FILTER_VALIDATE_IP) && !isset($p['user']) && !isset($p['pass']);
    }

    // ==================== HTTP ====================

    private function httpGet(string $url, int $timeout, int $maxBytes): array
    {
        if (!function_exists('curl_init')) {
            $ctx = stream_context_create([
                'http' => ['timeout' => $timeout, 'follow_location' => 1, 'max_redirects' => 2,
                           'header' => 'User-Agent: SumlyCMS-Mini-Updater/' . Version::CURRENT . "\r\n"],
                'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $body = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
            if ($body === false || strlen($body) > $maxBytes) { return ['ok' => false, 'error' => '网络请求失败或响应过大']; }
            return ['ok' => true, 'body' => $body];
        }
        $buf = '';
        $ch  = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION   => true,
            CURLOPT_MAXREDIRS        => 2,
            CURLOPT_CONNECTTIMEOUT   => min(4, $timeout),
            CURLOPT_TIMEOUT          => $timeout,
            CURLOPT_SSL_VERIFYPEER   => true,
            CURLOPT_SSL_VERIFYHOST   => 2,
            CURLOPT_NOSIGNAL         => true,
            CURLOPT_USERAGENT        => 'SumlyCMS-Mini-Updater/' . Version::CURRENT,
            CURLOPT_HTTPHEADER       => ['Accept: */*', 'Cache-Control: no-cache'],
            CURLOPT_WRITEFUNCTION    => static function ($h, string $chunk) use (&$buf, $maxBytes): int {
                $buf .= $chunk;
                return strlen($buf) > $maxBytes ? 0 : strlen($chunk);
            },
        ]);
        $ok   = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = (string) curl_error($ch);
        /* curl_close() 自 PHP 8.5 起废弃：句柄由 PHP 自动释放 */
        if ($ok === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => 'HTTP ' . $code . ($err !== '' ? ' (' . $err . ')' : '')];
        }
        if (strlen($buf) > $maxBytes) { return ['ok' => false, 'error' => '响应超出大小限制']; }
        return ['ok' => true, 'body' => $buf];
    }

    /** POST JSON，返回原始响应体 */
    private function httpPostJson(string $url, array $payload, int $timeout, int $maxBytes): array
    {
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!function_exists('curl_init')) {
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => "Content-Type: application/json; charset=utf-8\r\n"
                                      . "Accept: application/json\r\n"
                                      . 'User-Agent: SumlyCMS-Mini-Updater/' . Version::CURRENT . "\r\n",
                    'content'       => $json,
                    'timeout'       => $timeout,
                    'ignore_errors' => true,
                ],
                'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $body = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
            if ($body === false) { return ['ok' => false, 'error' => '网络请求失败']; }
            if (strlen($body) > $maxBytes) { return ['ok' => false, 'error' => '响应超出大小限制']; }
            return ['ok' => true, 'body' => $body];
        }
        $buf = '';
        $ch  = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_USERAGENT      => 'SumlyCMS-Mini-Updater/' . Version::CURRENT,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json',
            ],
            CURLOPT_WRITEFUNCTION  => static function ($h, string $chunk) use (&$buf, $maxBytes): int {
                $buf .= $chunk;
                return strlen($buf) > $maxBytes ? 0 : strlen($chunk);
            },
        ]);
        $ok   = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = (string) curl_error($ch);
        /* curl_close() 自 PHP 8.5 起废弃：句柄由 PHP 自动释放 */
        if ($ok === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => 'HTTP ' . $code . ($err !== '' ? ' (' . $err . ')' : '')];
        }
        if (strlen($buf) > $maxBytes) { return ['ok' => false, 'error' => '响应超出大小限制']; }
        return ['ok' => true, 'body' => $buf];
    }

    // ==================== 授权通道 ====================

    /**
     * 读取本机授权身份（许可证 + 安装密钥对）。
     * 只读，不创建任何密钥 —— 未激活或文件缺失时返回空数组。
     *
     * @return array<string,string>
     */
    private function licenseContext(): array
    {
        try {
            $all = (new LicenseStorage())->all();
            $lic = $all['license'] ?? null;
            if (!is_array($lic) || $lic === []) {
                return [];
            }
            $licenseId = trim((string) ($lic['license_id'] ?? ''));
            $instId    = trim((string) ($all['installation_id'] ?? ''));
            $secret    = trim((string) ($all['install_secret_key'] ?? ''));
            if ($licenseId === '' || $instId === '' || $secret === '') {
                return [];
            }
            $host = (new DomainNormalizer())->normalize(Env::host());
            return [
                'license_id'         => $licenseId,
                'installation_id'    => $instId,
                'install_secret_key' => $secret,
                'licensed_domain'    => trim((string) ($lic['licensed_domain'] ?? '')),
                'current_host'       => $host,
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 向授权中心换取本许可证可获取的更新清单。
     *
     * 请求带安装签名（与授权中心 sync 通道同一套规范），
     * 授权中心据此判定安装身份、域名覆盖与授权状态。
     * 返回的清单原文与签名由客户端用内置公钥再验一次。
     *
     * @return array{ok:bool,manifest:string,signature:string,scope:string,code:string,error:string}
     */
    private function licensedManifest(int $timeout): array
    {
        $empty = ['ok' => false, 'manifest' => '', 'signature' => '', 'scope' => '', 'code' => '', 'error' => ''];
        $ctx   = $this->licenseContext();
        if ($ctx === []) {
            return array_merge($empty, ['code' => 'NOT_ACTIVATED', 'error' => '本机未激活授权']);
        }

        $req = [
            'license_id'      => $ctx['license_id'],
            'installation_id' => $ctx['installation_id'],
            'licensed_domain' => $ctx['licensed_domain'],
            'current_host'    => $ctx['current_host'],
            'timestamp'       => date('c'),
            'nonce'           => strtoupper(bin2hex(random_bytes(12))),
            'client_version'  => Version::CURRENT,
        ];
        try {
            $sig = LicenseVerifier::signInstallation($req, $ctx['install_secret_key']);
        } catch (\Throwable $e) {
            return array_merge($empty, ['code' => 'ENV_UNAVAILABLE', 'error' => $e->getMessage()]);
        }
        if ($sig === '') {
            return array_merge($empty, ['code' => 'INSTALL_KEY_INVALID', 'error' => '本机安装密钥无效，无法生成安装签名']);
        }
        $req['installation_signature'] = $sig;

        $res = $this->httpPostJson(self::AUTH_ENDPOINT, $req, $timeout, self::MAX_MANIFEST + 8192);
        if (!$res['ok']) {
            return array_merge($empty, ['code' => 'AUTH_UNREACHABLE', 'error' => (string) $res['error']]);
        }
        $data = json_decode((string) $res['body'], true);
        if (!is_array($data)) {
            return array_merge($empty, ['code' => 'BAD_RESPONSE', 'error' => '授权中心返回格式异常']);
        }
        if (empty($data['ok'])) {
            return array_merge($empty, [
                'code'  => (string) ($data['code'] ?? 'AUTH_DENIED'),
                'error' => (string) ($data['error'] ?? '授权中心拒绝了本次更新请求'),
            ]);
        }
        $manifest  = (string) ($data['manifest'] ?? '');
        $signature = (string) ($data['signature'] ?? '');
        if ($manifest === '' || $signature === '') {
            return array_merge($empty, ['code' => 'BAD_RESPONSE', 'error' => '授权中心未返回清单或签名']);
        }
        return [
            'ok'        => true,
            'manifest'  => $manifest,
            'signature' => $signature,
            'scope'     => (string) ($data['scope'] ?? 'licensed'),
            'code'      => '',
            'error'     => '',
        ];
    }

    /** ZIP 直接落盘，不整包读进内存 */
    private function httpDownload(array $pkg, string $dest): array
    {
        $url     = (string) ($pkg['url'] ?? '');
        $sha     = strtolower((string) ($pkg['sha256'] ?? ''));
        $expect  = (int) ($pkg['size'] ?? 0);
        $max     = self::MAX_PACKAGE;
        if (!self::safePackageUrl($url) || !preg_match('/^[a-f0-9]{64}$/', $sha) || $expect <= 0 || $expect > $max) {
            return ['ok' => false, 'error' => '更新清单里的包信息不合法'];
        }
        if (!function_exists('curl_init')) {
            $r = $this->httpGet($url, self::DOWNLOAD_TIMEOUT, $max);
            if (!$r['ok']) { return ['ok' => false, 'error' => '更新包下载失败：' . $r['error']]; }
            $body = $r['body'];
            if (strlen($body) !== $expect || !hash_equals($sha, hash('sha256', $body))) {
                return ['ok' => false, 'error' => '更新包校验失败（大小或 SHA256 不符）'];
            }
            if (@file_put_contents($dest, $body, LOCK_EX) === false) { return ['ok' => false, 'error' => '临时目录不可写']; }
        } else {
            $fh = @fopen($dest, 'wb');
            if ($fh === false) { return ['ok' => false, 'error' => '临时目录不可写']; }
            $written = 0;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 2,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => self::DOWNLOAD_TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_NOSIGNAL       => true,
                CURLOPT_USERAGENT      => 'SumlyCMS-Mini-Updater/' . Version::CURRENT,
                CURLOPT_WRITEFUNCTION  => static function ($h, string $chunk) use ($fh, &$written, $max): int {
                    $written += strlen($chunk);
                    if ($written > $max) { return 0; }
                    return (int) @fwrite($fh, $chunk);
                },
            ]);
            $ok   = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = (string) curl_error($ch);
            /* curl_close() 自 PHP 8.5 起废弃：句柄由 PHP 自动释放 */
            fclose($fh);
            if ($ok === false || $code < 200 || $code >= 300) {
                @unlink($dest);
                return ['ok' => false, 'error' => '更新包下载失败：HTTP ' . $code . ($err !== '' ? ' (' . $err . ')' : '')];
            }
            if ($written !== $expect || !hash_equals($sha, (string) @hash_file('sha256', $dest))) {
                @unlink($dest);
                return ['ok' => false, 'error' => '更新包校验失败（大小或 SHA256 不符），已拒绝安装'];
            }
        }
        return ['ok' => true, 'path' => $dest, 'size' => $expect];
    }

    // ==================== 验签与检查 ====================

    private function publicKey(): string
    {
        $raw = @file_get_contents(__DIR__ . '/update.pub');
        if ($raw === false) { return ''; }
        $pk = base64_decode(trim($raw), true);
        return ($pk !== false && strlen($pk) === Ed25519::PUBLIC_KEY_BYTES) ? $pk : '';
    }

    public function hasPublicKey(): bool
    {
        return $this->publicKey() !== '';
    }

    /**
     * 检查更新。默认读 24h 缓存（失败也缓存，避免后台每次都等网络）；
     * $force = true 时强制联网（后台「立即检查」按钮 / 安装前复核）。
     */
    public function check(bool $force = false, int $timeout = 0): array
    {
        $cachePath = $this->storage('temp/update_check.json');
        $cache     = $this->readJson($cachePath);
        $age       = time() - (int) ($cache['checked_at'] ?? 0);
        if (!$force && $age >= 0 && $age < self::CHECK_TTL && isset($cache['result']) && is_array($cache['result'])) {
            $r = $cache['result'];
            $r['cached']      = true;
            $r['checked_at']  = (int) $cache['checked_at'];
            return $r;
        }
        $result = $this->remoteCheck($timeout > 0 ? $timeout : self::HTTP_TIMEOUT);
        $this->writeJson($cachePath, ['checked_at' => time(), 'result' => $result]);
        $result['cached']     = false;
        $result['checked_at'] = time();
        return $result;
    }

    /** 后台静默检查：任何异常都吞掉，绝不阻断后台页面 */
    public function autoCheck(): array
    {
        try { return $this->check(false, self::AUTO_TIMEOUT); }
        catch (\Throwable $e) { return $this->fail('AUTOCHECK_EXCEPTION', '自动检查跳过：' . $e->getMessage()); }
    }

    public function clearCheckCache(): void
    {
        @unlink($this->storage('temp/update_check.json'));
    }

    private function remoteCheck(int $timeout): array
    {
        $pk = $this->publicKey();
        if ($pk === '') {
            return $this->fail('MISSING_PUBLIC_KEY', '本机缺少更新验签公钥，已禁止更新');
        }
        $url = $this->source();
        $body   = '';
        $sigB64 = '';
        $scope  = 'public';
        $note   = '';
        $host   = (string) parse_url($url, PHP_URL_HOST);

        // 先走授权通道：带本机安装身份换取该许可证可获取的更新范围。
        // 通道不可用时回落到公开清单，只拿安全补丁。
        $auth = $this->licensedManifest($timeout);
        if (!empty($auth['ok'])) {
            $body   = (string) $auth['manifest'];
            $sigB64 = (string) $auth['signature'];
            $scope  = (string) ($auth['scope'] !== '' ? $auth['scope'] : 'licensed');
            $note   = '已通过授权通道获取更新范围';
            $url    = self::AUTH_ENDPOINT;
            $host   = (string) parse_url(self::AUTH_ENDPOINT, PHP_URL_HOST);
        } else {
            $m = $this->httpGet($url, $timeout, self::MAX_MANIFEST);
            if (!$m['ok']) { return $this->fail('MANIFEST_FETCH', '无法获取更新清单：' . $m['error']); }
            $s = $this->httpGet($url . '.sig', $timeout, self::MAX_SIG);
            if (!$s['ok']) { return $this->fail('SIGNATURE_FETCH', '无法获取更新签名：' . $s['error']); }
            $body   = (string) $m['body'];
            $sigB64 = trim((string) $s['body']);
            $note   = '授权通道不可用（' . (string) $auth['code'] . '），已回落到公开安全通道';
        }
        $sig = base64_decode($sigB64, true);
        if ($sig === false || strlen($sig) !== Ed25519::SIGNATURE_BYTES) {
            return $this->fail('BAD_SIGNATURE_FORMAT', '更新签名格式不合法');
        }
        if (!Ed25519::verify($body, $sig, $pk)) {
            return $this->fail('BAD_SIGNATURE', '更新清单验签失败，已拒绝（源可能被篡改或使用了非官方源）');
        }
        $mf = json_decode($body, true);
        if (!is_array($mf)) { return $this->fail('BAD_MANIFEST', '更新清单不是合法 JSON'); }

        if ((string) ($mf['product'] ?? '') !== Version::PRODUCT) {
            return $this->fail('BAD_PRODUCT', '更新包产品标识不匹配，已拒绝（这不是 Mini 的更新包）');
        }
        if ((string) ($mf['channel'] ?? Version::CHANNEL) !== Version::CHANNEL) {
            return $this->fail('BAD_CHANNEL', '更新通道不匹配');
        }
        $latest = (string) ($mf['version'] ?? '');
        if (!preg_match('/^\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.\-]+)?$/', $latest)) {
            return $this->fail('BAD_VERSION', '更新清单版本号不合法');
        }
        $sel  = $this->pickPackage($mf);
        $pkg  = $sel['pkg'];
        $minVersion = (string) ($mf['min_version'] ?? '0.0.0');
        $changelog  = [];
        foreach ((array) ($mf['changelog'] ?? []) as $line) {
            if (is_string($line) && trim($line) !== '') { $changelog[] = $line; }
        }

        // 清单有版本但没给本机适用的包：版本是真的，只是当前拿不到更新包
        if (!is_array($pkg)) {
            return [
                'ok'           => true,
                'code'         => '',
                'error'        => '',
                'current'      => Version::CURRENT,
                'latest'       => $latest,
                'has_update'   => version_compare($latest, Version::CURRENT, '>'),
                'can_upgrade'  => false,
                'php_ok'       => true,
                'requires_php' => (string) ($mf['requires_php'] ?? '5.6'),
                'package_id'   => $sel['id'],
                'min_version'  => $minVersion,
                'released_at'  => (string) ($mf['released_at'] ?? ''),
                'notes'        => (string) ($mf['notes'] ?? ''),
                'changelog'    => $changelog,
                'source'       => $url,
                'scope'        => $scope,
                'scope_note'   => $note . ($scope === 'licensed' ? '；当前清单未提供适用于本站的更新包' : ''),
                'package'      => [],
            ];
        }

        $zipUrl = (string) ($pkg['url'] ?? '');
        $sha    = strtolower((string) ($pkg['sha256'] ?? ''));
        $size   = (int) ($pkg['size'] ?? 0);
        if (!self::safePackageUrl($zipUrl) || !preg_match('/^[a-f0-9]{64}$/', $sha) || $size <= 0 || $size > self::MAX_PACKAGE) {
            return $this->fail('BAD_PACKAGE', '更新包地址或校验值不合法');
        }
        // 包必须与清单同源，杜绝清单里夹带第三方地址
        if (strtolower((string) parse_url($zipUrl, PHP_URL_HOST)) !== strtolower($host)) {
            return $this->fail('PACKAGE_HOST_MISMATCH', '更新包与清单不在同一域名，已拒绝');
        }
        $reqPhp     = (isset($pkg['min_php']) && (string) $pkg['min_php'] !== '')
            ? (string) $pkg['min_php']
            : (string) ($mf['requires_php'] ?? '5.6');
        return [
            'ok'          => true,
            'code'        => '',
            'error'       => '',
            'current'     => Version::CURRENT,
            'latest'      => $latest,
            'has_update'  => version_compare($latest, Version::CURRENT, '>'),
            'can_upgrade' => version_compare(Version::CURRENT, $minVersion, '>='),
            'php_ok'      => version_compare(PHP_VERSION, $reqPhp, '>='),
            'requires_php'=> $reqPhp,
            'package_id'  => $sel['id'],
            'min_version' => $minVersion,
            'released_at' => (string) ($mf['released_at'] ?? ''),
            'notes'       => (string) ($mf['notes'] ?? ''),
            'changelog'   => $changelog,
            'source'      => $url,
            'scope'       => $scope,
            'scope_note'  => $note,
            'package'     => ['url' => $zipUrl, 'sha256' => $sha, 'size' => $size],
        ];
    }

    private function fail(string $code, string $msg): array
    {
        return [
            'ok' => false, 'code' => $code, 'error' => $msg,
            'current' => Version::CURRENT, 'latest' => '', 'has_update' => false,
            'can_upgrade' => false, 'php_ok' => true, 'changelog' => [], 'package' => [],
            'package_id' => '', 'requires_php' => $this->localMinPhp(),
            'scope' => '', 'scope_note' => '',
        ];
    }

    // ==================== 环境自检 ====================

    public function env(): array
    {
        $items = [];
        $add = static function (string $label, bool $ok, string $detail) use (&$items): void {
            $items[] = ['label' => $label, 'ok' => $ok, 'detail' => $detail];
        };
        $minPhp = $this->localMinPhp();
        $add('PHP 版本', version_compare(PHP_VERSION, $minPhp, '>='), PHP_VERSION . '（要求 ≥ ' . $minPhp . '）');
        $add('ZipArchive 扩展', class_exists('ZipArchive'), class_exists('ZipArchive') ? '已安装' : '未安装，无法解压更新包');
        $add('cURL 扩展', function_exists('curl_init'), function_exists('curl_init') ? '已安装' : '未安装（降级为 stream，功能受限）');
        $add('Ed25519 验签公钥', $this->hasPublicKey(), $this->hasPublicKey() ? '已内置，验签强制开启' : '缺失，更新已被禁止');
        foreach (['' => '站点根目录', 'framework' => 'framework/', 'admin' => 'admin/', 'templates' => 'templates/',
                  'assets' => 'assets/', 'cli' => 'cli/'] as $rel => $label) {
            $p = $rel === '' ? $this->root : $this->root . '/' . $rel;
            $add($label . ' 可写', is_dir($p) && is_writable($p), $p);
        }
        $tmp = $this->storage('temp');
        $add('临时目录可写', is_dir($tmp) && is_writable($tmp), $tmp);
        $base = $this->backupBase();
        $add('升级备份目录', is_dir($base) && is_writable($base), $base
            . (str_starts_with($base, $this->root . '/') ? '（站内，受 _bak 拦截保护）' : '（站点根之外）'));
        $free = @disk_free_space($this->root);
        $add('磁盘可用空间', $free !== false && $free > 104857600,
            $free === false ? '无法读取' : round($free / 1048576) . ' MB（建议 > 100 MB）');
        $ok = true;
        foreach ($items as $i) { if (!$i['ok']) { $ok = false; } }
        return ['ok' => $ok, 'items' => $items, 'backup_dir' => $base];
    }

    /** 优先站点根之外的备份目录；不可写时回退站内 _bak_updates/（Guard 会拦截 _bak 段） */
    private function backupBase(): string
    {
        $outside = rtrim(Backup::root(), '/\\') . '/updates';
        if ((is_dir($outside) && is_writable($outside)) || @mkdir($outside, 0775, true)) {
            if (is_dir($outside) && is_writable($outside)) { return $outside; }
        }
        $fallback = $this->storage('_bak_updates');
        if (!is_dir($fallback)) { @mkdir($fallback, 0775, true); }
        return $fallback;
    }

    private function backupBases(): array
    {
        $out = [];
        foreach ([rtrim(Backup::root(), '/\\') . '/updates', $this->storage('_bak_updates')] as $b) {
            if (is_dir($b)) { $out[] = $b; }
        }
        return array_values(array_unique($out));
    }

    // ==================== ZIP 白名单检查 ====================

    private static function allowedPath(string $name): bool
    {
        foreach (self::ALLOW_PREFIX as $p) { if (str_starts_with($name, $p)) { return true; } }
        return in_array($name, self::ALLOW_ROOT, true);
    }

    private function inspectZip(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) { return ['ok' => false, 'error' => '更新包不是合法 ZIP']; }
        $files = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            if ($st === false) { $zip->close(); return ['ok' => false, 'error' => 'ZIP 索引损坏']; }
            $name = (string) $st['name'];
            if (str_ends_with($name, '/')) { continue; }              // 纯目录项
            if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\') || str_starts_with($name, '/')) {
                $zip->close(); return ['ok' => false, 'error' => '更新包含非法路径：' . $name];
            }
            foreach (explode('/', $name) as $seg) {
                if ($seg === '' || $seg === '.' || $seg === '..' || str_starts_with($seg, '.')) {
                    $zip->close(); return ['ok' => false, 'error' => '更新包含穿越或隐藏路径：' . $name];
                }
            }
            if (!self::allowedPath($name)) {
                $zip->close(); return ['ok' => false, 'error' => '更新包试图写入非授权路径：' . $name];
            }
            $opsys = 0; $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr)
                && $opsys === \ZipArchive::OPSYS_UNIX && ((($attr >> 16) & 0170000) === 0120000)) {
                $zip->close(); return ['ok' => false, 'error' => '更新包含符号链接，已拒绝：' . $name];
            }
            $sz = (int) ($st['size'] ?? 0);
            if ($sz > self::MAX_FILE_BYTES) { $zip->close(); return ['ok' => false, 'error' => '单文件超过 8MB：' . $name]; }
            $total += $sz;
            if ($total > self::MAX_PACKAGE) { $zip->close(); return ['ok' => false, 'error' => '解压后总大小超限']; }
            $files[] = $name;
        }
        if (count($files) > self::MAX_ENTRIES) { $zip->close(); return ['ok' => false, 'error' => '更新包文件数超限']; }
        foreach (self::CRITICAL as $c) {
            if (!in_array($c, $files, true)) { $zip->close(); return ['ok' => false, 'error' => '更新包缺少关键文件：' . $c]; }
        }
        $zip->close();
        return ['ok' => true, 'files' => $files, 'total_bytes' => $total];
    }

    private static function phpSyntax(string $code): ?string
    {
        // PHP 7.0+：TOKEN_PARSE 会在解析失败时抛出 ParseError
        if (defined('TOKEN_PARSE')) {
            try { token_get_all($code, TOKEN_PARSE); return null; }
            catch (\Throwable $e) { return $e->getMessage(); }
        }
        // PHP 5.6：TOKEN_PARSE 不存在，改用 CLI 语法检查（只解析不执行，判断结果一致）
        return self::phpSyntaxByCli($code);
    }

    private static function phpSyntaxByCli(string $code): ?string
    {
        if (!function_exists('shell_exec') && !function_exists('exec')) { return null; }
        $tmp = @tempnam(sys_get_temp_dir(), 'cms_syn');
        if ($tmp === false) { return null; }
        @file_put_contents($tmp, $code);
        $cands = [];
        if (defined('PHP_BINARY') && PHP_BINARY !== '') { $cands[] = PHP_BINARY; }
        $cands[] = 'php';
        $out = null;
        foreach ($cands as $bin) {
            $cmd = escapeshellarg($bin) . ' -l ' . escapeshellarg($tmp) . ' 2>&1';
            if (function_exists('shell_exec')) {
                $o = @shell_exec($cmd);
            } else {
                $lines = [];
                @exec($cmd, $lines);
                $o = implode("\n", $lines);
            }
            if (!is_string($o) || trim($o) === '') { continue; }
            if (stripos($o, 'No syntax errors detected') !== false) { $out = ''; break; }
            if (preg_match('/Parse error:\s*(.+)/i', $o, $m)) { $out = trim($m[1]); break; }
            if (preg_match('/Fatal error:\s*(.+)/i', $o, $m)) { $out = trim($m[1]); break; }
        }
        @unlink($tmp);
        if ($out === null) { return null; }
        return $out === '' ? null : $out;
    }

    private function extractStage(string $zipPath, array $files, string $stage): array
    {
        if (!is_dir($stage) && !@mkdir($stage, 0775, true)) { return ['ok' => false, 'error' => '无法创建临时解压目录']; }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) { return ['ok' => false, 'error' => '无法重新打开更新包']; }
        foreach ($files as $name) {
            $dest = $stage . '/' . $name;
            $dir  = dirname($dest);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
                $zip->close(); return ['ok' => false, 'error' => '无法创建目录：' . $dir];
            }
            $data = $zip->getFromName($name);
            if ($data === false) { $zip->close(); return ['ok' => false, 'error' => '读取更新包成员失败：' . $name]; }
            if (str_ends_with(strtolower($name), '.php')) {
                $err = self::phpSyntax($data);
                if ($err !== null) { $zip->close(); return ['ok' => false, 'error' => '更新包内 PHP 语法错误：' . $name . ' — ' . $err]; }
            }
            if (@file_put_contents($dest, $data) === false) {
                $zip->close(); return ['ok' => false, 'error' => '写入临时目录失败：' . $name];
            }
        }
        $zip->close();
        return ['ok' => true];
    }

    // ==================== 备份 / 覆盖 / 回滚 ====================

    private function backup(array $files): array
    {
        $base = $this->backupBase();
        $name = '_bak_update_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
        $dir  = $base . '/' . $name;
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => '无法创建升级备份目录：' . $dir];
        }
        $records = [];
        $created = [];
        foreach ($files as $rel) {
            $src = $this->root . '/' . $rel;
            if (is_file($src)) {
                $dst = $dir . '/' . $rel;
                $d   = dirname($dst);
                if (!is_dir($d) && !@mkdir($d, 0775, true)) {
                    return ['ok' => false, 'error' => '备份目录创建失败：' . $rel, 'dir' => $dir];
                }
                if (!@copy($src, $dst)) { return ['ok' => false, 'error' => '备份失败：' . $rel, 'dir' => $dir]; }
                $records[] = ['path' => $rel, 'md5' => (string) @md5_file($src), 'size' => (int) @filesize($src)];
            } else {
                $created[] = $rel;
            }
        }
        $outside = !str_starts_with($base, $this->root . '/');
        $this->writeJson($dir . '/manifest.json', [
            'created_at' => date('c'), 'from_version' => Version::CURRENT,
            'files' => count($records), 'created' => count($created),
            'backup_root' => $base, 'outside_webroot' => $outside,
        ]);
        $this->writeJson($dir . '/files.json', ['files' => $records, 'created' => $created]);
        return ['ok' => true, 'dir' => $dir, 'name' => $name, 'base' => $base, 'outside_webroot' => $outside];
    }

    /** 逐文件覆盖；返回 null 表示成功，否则返回错误说明（由调用方触发回滚） */
    private function overlay(string $stage, array $files): ?string
    {
        foreach ($files as $rel) {
            $src = $stage . '/' . $rel;
            $dst = $this->root . '/' . $rel;
            $dir = dirname($dst);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true)) { return '无法创建目录：' . $dir; }
            $perm = is_file($dst) ? (fileperms($dst) & 0777) : 0644;
            if (!@copy($src, $dst)) { return '写入失败：' . $rel; }
            @chmod($dst, $perm ?: 0644);
            @touch($dst);   // 让 opcache 依据 mtime 重新编译
        }
        return null;
    }

    private function restore(string $dir): array
    {
        $meta = $this->readJson($dir . '/files.json');
        $list = (array) ($meta['files'] ?? []);
        if ($list === []) { return ['ok' => false, 'error' => '备份清单缺失或为空']; }
        foreach ($list as $rec) {
            $rel = (string) (is_array($rec) ? ($rec['path'] ?? '') : '');
            if ($rel === '' || !self::allowedPath($rel)) { continue; }
            $src = $dir . '/' . $rel;
            $dst = $this->root . '/' . $rel;
            if (!is_file($src)) { return ['ok' => false, 'error' => '备份文件缺失：' . $rel]; }
            if (!@copy($src, $dst)) { return ['ok' => false, 'error' => '回滚写入失败：' . $rel]; }
            @touch($dst);
        }
        $this->afterWrite();
        return ['ok' => true, 'files' => count($list)];
    }

    private function afterWrite(): void
    {
        try { Cache::clear(); } catch (\Throwable $e) { /* 缓存清理失败不阻断更新 */ }
        if (function_exists('opcache_reset')) { @opcache_reset(); }
    }

    /** 只清理 storage/temp 下本更新器自己创建的工作目录 */
    private function cleanup(string $work): void
    {
        $tmp = realpath($this->storage('temp'));
        $real = realpath($work);
        if ($tmp === false || $real === false || !str_starts_with($real, $tmp . '/')
            || !str_contains(basename($real), '_update_work_')) { return; }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if ($f->isDir()) { @rmdir($f->getPathname()); } else { @unlink($f->getPathname()); }
        }
        @rmdir($real);
    }

    // ==================== 主流程 ====================

    /**
     * 执行更新。调用方（后台）负责在调用前校验商业授权。
     * 任何失败都返回结构化结果；写入失败自动回滚。
     */
    public function apply(): array
    {
        try {
            $env = $this->env();
            if (!$env['ok']) { return ['ok' => false, 'code' => 'ENV_FAILED', 'error' => '环境自检未通过，请先处理下方未通过项']; }

            $chk = $this->check(true);
            if (!$chk['ok'])          { return ['ok' => false, 'code' => $chk['code'] ?? 'CHECK_FAILED', 'error' => '检查更新失败：' . ($chk['error'] ?? '')]; }
            if (!$chk['has_update'])  { return ['ok' => false, 'code' => 'NO_UPDATE', 'error' => '当前已是最新版本']; }
            if (!$chk['can_upgrade']) { return ['ok' => false, 'code' => 'MIN_VERSION', 'error' => '当前版本过低，请先手动升级到 ' . $chk['min_version']]; }
            if (!$chk['php_ok'])      { return ['ok' => false, 'code' => 'PHP_TOO_OLD', 'error' => 'PHP 版本需 ≥ ' . $chk['requires_php']]; }

            $work  = $this->storage('temp/_update_work_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)));
            if (!@mkdir($work, 0775, true)) { return ['ok' => false, 'code' => 'WORKDIR', 'error' => '无法创建临时工作目录']; }
            $zipPath = $work . '/package.zip';
            $stage   = $work . '/stage';

            $dl = $this->httpDownload($chk['package'], $zipPath);
            if (!$dl['ok']) { $this->cleanup($work); return $dl; }
            $ins = $this->inspectZip($zipPath);
            if (!$ins['ok']) { $this->cleanup($work); return $ins; }
            $ex  = $this->extractStage($zipPath, $ins['files'], $stage);
            if (!$ex['ok'])  { $this->cleanup($work); return $ex; }

            $bk = $this->backup($ins['files']);
            if (!$bk['ok'])  { $this->cleanup($work); return $bk; }

            $err = $this->overlay($stage, $ins['files']);
            if ($err !== null) {
                $rb = $this->restore($bk['dir']);
                $this->cleanup($work);
                return ['ok' => false, 'code' => 'OVERLAY_FAILED', 'error' => '写入失败，已自动回滚：' . $err,
                        'rolled_back' => $rb['ok'], 'backup' => $bk['name']];
            }
            foreach (self::CRITICAL as $c) {
                $p = $this->root . '/' . $c;
                if (!is_file($p) || (int) @filesize($p) < 10) {
                    $rb = $this->restore($bk['dir']);
                    $this->cleanup($work);
                    return ['ok' => false, 'code' => 'VERIFY_FAILED', 'error' => '关键文件校验失败，已自动回滚：' . $c,
                            'rolled_back' => $rb['ok'], 'backup' => $bk['name']];
                }
            }

            $this->afterWrite();
            $this->writeJson($this->storage('temp/update_last.json'), [
                'ok' => true, 'at' => date('c'),
                'from' => $chk['current'], 'to' => $chk['latest'],
                'files' => count($ins['files']), 'backup' => $bk['name'],
                'backup_dir' => $bk['base'], 'outside_webroot' => $bk['outside_webroot'],
            ]);
            $this->clearCheckCache();
            $this->cleanup($work);
            return ['ok' => true, 'from' => $chk['current'], 'to' => $chk['latest'],
                    'files' => count($ins['files']), 'backup' => $bk['name'],
                    'backup_dir' => $bk['base'], 'outside_webroot' => $bk['outside_webroot']];
        } catch (\Throwable $e) {
            return ['ok' => false, 'code' => 'EXCEPTION', 'error' => '更新异常：' . $e->getMessage()];
        }
    }

    /** 回滚到某次升级备份（只恢复被覆盖过的文件，不删除后来新增的文件） */
    public function rollback(string $name): array
    {
        $name = basename(trim($name));
        if (!preg_match('/^_bak_update_[A-Za-z0-9_]+$/', $name)) {
            return ['ok' => false, 'error' => '备份标识不合法'];
        }
        foreach ($this->backupBases() as $base) {
            $dir = $base . '/' . $name;
            if (is_dir($dir) && is_file($dir . '/files.json')) {
                $r = $this->restore($dir);
                if ($r['ok']) {
                    $r['name'] = $name;
                    $this->writeJson($this->storage('temp/update_last.json'), [
                        'ok' => false, 'at' => date('c'), 'action' => 'rollback',
                        'backup' => $name, 'files' => $r['files'],
                    ]);
                    $this->clearCheckCache();
                }
                return $r;
            }
        }
        return ['ok' => false, 'error' => '找不到该升级备份'];
    }

    public function history(): array
    {
        $out = [];
        foreach ($this->backupBases() as $base) {
            foreach (glob($base . '/_bak_update_*', GLOB_ONLYDIR) ?: [] as $dir) {
                $m = $this->readJson($dir . '/manifest.json');
                $out[] = [
                    'name' => basename($dir), 'dir' => $dir,
                    'created_at' => (string) ($m['created_at'] ?? ''),
                    'from_version' => (string) ($m['from_version'] ?? ''),
                    'files' => (int) ($m['files'] ?? 0),
                    'outside_webroot' => (bool) ($m['outside_webroot'] ?? false),
                ];
            }
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string) $b['name'], (string) $a['name']));
        return array_slice($out, 0, 20);
    }

    public function lastApply(): array
    {
        return $this->readJson($this->storage('temp/update_last.json'));
    }
}
