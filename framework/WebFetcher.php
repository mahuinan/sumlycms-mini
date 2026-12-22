<?php
declare(strict_types=1);

namespace Mini;

/**
 * WebFetcher — 公开网页抓取引擎（旧站迁移专用）
 * 用途：只抓取浏览器可见的公开 HTML；遵守 robots.txt；UA 轮换；退避重试；链接发现。
 * 边界：仅 HTTP/GET、只读、不提交表单、不执行 JS、不同域不越界、排除后台/购物路径。
 *
 * 说明：本类只负责"把页面抓回来 + 发现链接 + 产出统一报告"，不做正文解析。
 * 正文/联系方式的结构化提取由 admin/index.php 的 scanSite() 用 DOMDocument 完成。
 */
final class WebFetcher
{
    /** @var array<string,mixed> 抓取配置 */
    public array $config = [
        'max_pages'        => 30,
        'max_depth'        => 3,
        'min_delay'        => 1.0,
        'max_delay'        => 2.0,
        'max_retries'      => 2,
        'respect_robots'   => true,
        'stay_within_host' => true,
        'timeout_connect'  => 15,
        'timeout_total'    => 30,
        'exclude_paths'    => ['/admin/', '/login/', '/wp-admin/', '/cart/', '/checkout/', '/install/'],
        'exclude_exts'     => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'css', 'js', 'zip', 'rar', 'pdf', 'exe', 'tar.gz', 'xml', 'txt', 'json', 'rss', 'atom', 'ico', 'woff', 'woff2', 'ttf'],
    ];

    /** @var string[] 浏览器 UA 池，每次随机轮换 */
    private array $userAgents = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Safari/605.1.15',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:131.0) Gecko/20100101 Firefox/131.0',
    ];

    /** @var array<int,array{url:string,depth:int}> 待抓队列 */
    public array $queue = [];
    /** @var array<string,array<string,mixed>> URL => 访问结果/跳过原因 */
    public array $visited = [];
    /** @var array<int,array<string,mixed>> 成功结果（含 HTML 原文 content） */
    public array $results = [];
    public int $pageCount = 0;
    public string $baseHost = '';
    /** @var string[] */
    public array $robotsDisallow = [];
    /** @var string[] robots.txt 中声明的 sitemap 地址 */
    public array $robotsSitemaps = [];
    /** @var array<string,bool> 已尝试的 sitemap 地址，防止 index 递归死循环 */
    private array $sitemapFetched = [];
    /** @var string 本次实际采用的 sitemap 地址 */
    public string $sitemapUrl = '';
    /** @var int sitemap 清单中通过过滤的 URL 数 */
    public int $sitemapUrlsFound = 0;
    /** @var string 采集方式：crawl（链接发现）/ sitemap（清单采集） */
    public string $scanMode = 'crawl';

    /** 是否校验 SSL 证书（默认开启；仅抓取失败时可对可信站点显式关闭） */
    public bool $verifySsl = true;
    /** 最近一次请求的 Location 响应头（供逐跳重定向安全校验） */
    private string $lastRedirectLocation = '';

    /**
     * SSRF 防护：判断 URL 的目标主机是否公网安全。
     * 拦截：非 http/https、非标准端口、IP 字面量私网/环回/链路本地/云元数据地址、
     * 以及解析到私网的域名。DNS 解析失败一律拒绝（fail-closed）。
     */
    public function isSafeTargetUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        // 仅允许 80/443（以及显式声明的同值端口）
        if ($port !== 80 && $port !== 443) {
            return false;
        }
        // 裸 IP 字面量：直接判断
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->isPublicIp($host);
        }
        // localhost 及常见内网主机名直接拒绝
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }
        // 域名解析为 IP 后逐个判定（含 DNS rebinding 的基本防护）
        $ips = $this->resolveHostIps($host);
        if ($ips === []) {
            return false;
        }
        foreach ($ips as $ip) {
            if (!$this->isPublicIp($ip)) {
                return false;
            }
        }
        return true;
    }

    /** 解析主机名所有 A/AAAA 记录；失败返回空数组 */
    private function resolveHostIps(string $host): array
    {
        $ips = [];
        // gethostbyname 兼容 IPv4 与无 dns_get_record 环境
        $v4 = gethostbyname($host);
        if (is_string($v4) && $v4 !== $host && filter_var($v4, FILTER_VALIDATE_IP)) {
            $ips[] = $v4;
        }
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $r) {
                    if (isset($r['ip']) && filter_var($r['ip'], FILTER_VALIDATE_IP)) { $ips[] = $r['ip']; }
                    if (isset($r['ipv6']) && filter_var($r['ipv6'], FILTER_VALIDATE_IP)) { $ips[] = $r['ipv6']; }
                }
            }
        }
        return array_values(array_unique($ips));
    }

    /** 判断单个 IP 是否为公网地址（排除私网/环回/链路本地/保留/云元数据） */
    private function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        // FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE 覆盖 10/172.16/192.168/127/169.254/0.0.0.0 等
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        // IPv4 补充：100.64/10(CGNAT)、192.0.0/24、198.18/15、224/4 组播
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $n = ip2long($ip);
            $ranges = [
                ['100.64.0.0', '100.127.255.255'],
                ['192.0.0.0', '192.0.0.255'],
                ['198.18.0.0', '198.19.255.255'],
                ['224.0.0.0', '239.255.255.255'],
            ];
            foreach ($ranges as [$lo, $hi]) {
                if ($n >= ip2long($lo) && $n <= ip2long($hi)) { return false; }
            }
        }
        // IPv6 补充：唯一本地 fc00::/7、链路本地 fe80::/10、IPv4 映射 ::ffff:
        $low = strtolower($ip);
        if (str_starts_with($low, 'fc') || str_starts_with($low, 'fd') || str_starts_with($low, 'fe8')
            || str_starts_with($low, 'fe9') || str_starts_with($low, 'fea') || str_starts_with($low, 'feb')
            || str_starts_with($low, '::ffff:')) {
            return false;
        }
        return true;
    }

    /**
     * 统一的安全 curl GET：设置选项 → 执行 → 返回原始响应。
     * SSL 校验默认开启；调用前由调用方先过 isSafeTargetUrl。
     * @return array{0:string,1:int,2:string} [body, httpCode, error]
     */
    private function safeCurl(string $url, array $opts): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['', 0, '无法初始化请求'];
        }
        $this->lastRedirectLocation = '';
        $base = [
            CURLOPT_RETURNTRANSFER     => true,
            CURLOPT_HEADER             => false,
            CURLOPT_CONNECTTIMEOUT     => (int) $this->config['timeout_connect'],
            CURLOPT_TIMEOUT            => (int) $this->config['timeout_total'],
            CURLOPT_ENCODING           => 'gzip, deflate',
            CURLOPT_SSL_VERIFYPEER     => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST     => $this->verifySsl ? 2 : 0,
            CURLOPT_HEADERFUNCTION     => function ($ch2, string $line): int {
                if (stripos($line, 'Location:') === 0) {
                    $this->lastRedirectLocation = trim(substr($line, 9));
                }
                return strlen($line);
            },
        ];
        curl_setopt_array($ch, $base + $opts);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string) curl_error($ch);
        return [is_string($raw) ? $raw : '', $code, $error];
    }

    /** 速度档位：normal(1-2s) / slow(2.5-4s) / slower(4-6s) */
    public function setSpeedMode(string $mode = 'normal'): void
    {
        $modes = [
            'normal' => ['min' => 1.0, 'max' => 2.0],
            'slow'   => ['min' => 2.5, 'max' => 4.0],
            'slower' => ['min' => 4.0, 'max' => 6.0],
        ];
        $s = $modes[$mode] ?? $modes['normal'];
        $this->config['min_delay'] = $s['min'];
        $this->config['max_delay'] = $s['max'];
    }

    /** 初始化起始 URL；返回 false 表示 URL 非法 */
    public function init(string $startUrl): bool
    {
        $url = $this->normalizeUrl($startUrl);
        if ($url === null) {
            return false;
        }
        $host = parse_url($url, PHP_URL_HOST);
        $this->baseHost = is_string($host) ? $host : '';
        if ($this->baseHost === '') {
            return false;
        }
        // SSRF 拦截：起始 URL 必须指向公网地址
        if (!$this->isSafeTargetUrl($url)) {
            return false;
        }
        $this->queue[] = ['url' => $url, 'depth' => 0];
        if (!empty($this->config['respect_robots'])) {
            $this->loadRobotsTxt($url);
        }
        return true;
    }

    /**
     * 执行完整抓取流程，返回统一报告。
     * $discoverLinks=false 时只抓队列中的 URL（sitemap 清单模式），不再从 HTML 里发现新链接。
     */
    public function run(bool $discoverLinks = true, float $maxSeconds = 0.0, int $maxRequests = 0): array
    {
        $started = microtime(true);
        $requests = 0;
        $completed = true;
        while (!empty($this->queue) && $this->pageCount < (int) $this->config['max_pages']) {
            if ($maxRequests > 0 && $requests >= $maxRequests) { $completed = false; break; }
            if ($maxSeconds > 0 && microtime(true) - $started >= $maxSeconds) { $completed = false; break; }
            $item = array_shift($this->queue);
            $url  = (string) $item['url'];
            $depth = (int) $item['depth'];

            if (isset($this->visited[$url])) {
                continue;
            }
            if ($this->isRobotsDisallowed($url)) {
                $this->visited[$url] = ['url' => $url, 'skipped' => 'robots'];
                continue;
            }
            if ($this->isExcludedPath($url)) {
                $this->visited[$url] = ['url' => $url, 'skipped' => 'excluded_path'];
                continue;
            }

            $result = $this->fetchPage($url);
            $requests++;
            $this->visited[$url] = $result;

            if (!empty($result['success'])) {
                $this->results[] = $result;
                $this->pageCount++;
                if ($discoverLinks && $depth < (int) $this->config['max_depth']) {
                    foreach ($this->extractLinks((string) $result['content'], $url) as $link) {
                        if (!isset($this->visited[$link])) {
                            $this->queue[] = ['url' => $link, 'depth' => $depth + 1];
                        }
                    }
                }
            }

            if ($this->pageCount < (int) $this->config['max_pages'] && !empty($this->queue)) {
                if ($maxSeconds > 0 && microtime(true) - $started + (float) $this->config['max_delay'] >= $maxSeconds) {
                    $completed = false;
                    break;
                }
                $this->randomDelay();
            }
        }
        return $this->generateReport($completed);
    }

    /** 导出/恢复分批执行所需的全部可变状态 */
    public function exportState(): array
    {
        return [
            'config'            => $this->config,
            'queue'             => $this->queue,
            'visited'           => $this->visited,
            'results'           => $this->results,
            'pageCount'         => $this->pageCount,
            'baseHost'          => $this->baseHost,
            'robotsDisallow'    => $this->robotsDisallow,
            'robotsSitemaps'    => $this->robotsSitemaps,
            'sitemapFetched'    => $this->sitemapFetched,
            'sitemapUrl'        => $this->sitemapUrl,
            'sitemapUrlsFound'  => $this->sitemapUrlsFound,
            'scanMode'          => $this->scanMode,
            'verifySsl'         => $this->verifySsl,
            'lastRedirectLocation' => $this->lastRedirectLocation,
        ];
    }

    public function importState(array $s): void
    {
        $this->config              = is_array($s['config'] ?? null) ? $s['config'] : $this->config;
        $this->queue               = is_array($s['queue'] ?? null) ? $s['queue'] : [];
        $this->visited             = is_array($s['visited'] ?? null) ? $s['visited'] : [];
        $this->results             = is_array($s['results'] ?? null) ? $s['results'] : [];
        $this->pageCount           = (int) ($s['pageCount'] ?? 0);
        $this->baseHost            = (string) ($s['baseHost'] ?? '');
        $this->robotsDisallow      = is_array($s['robotsDisallow'] ?? null) ? $s['robotsDisallow'] : [];
        $this->robotsSitemaps      = is_array($s['robotsSitemaps'] ?? null) ? $s['robotsSitemaps'] : [];
        $this->sitemapFetched      = is_array($s['sitemapFetched'] ?? null) ? $s['sitemapFetched'] : [];
        $this->sitemapUrl          = (string) ($s['sitemapUrl'] ?? '');
        $this->sitemapUrlsFound    = (int) ($s['sitemapUrlsFound'] ?? 0);
        $this->scanMode            = (string) ($s['scanMode'] ?? 'crawl');
        $this->verifySsl           = (bool) ($s['verifySsl'] ?? true);
        $this->lastRedirectLocation = (string) ($s['lastRedirectLocation'] ?? '');
    }

    /** 单页抓取：UA 伪装 + 完整请求头 + 退避重试（含 SSRF 校验 + SSL 校验） */
    private function fetchPage(string $url): array
    {
        // SSRF 拦截：禁止抓取内网/本地/非标准端口地址
        if (!$this->isSafeTargetUrl($url)) {
            return ['url' => $url, 'success' => false, 'code' => 0,
                'error' => '安全拦截：目标地址非公网或不受支持', 'fallback' => '出于安全考虑，已阻止抓取内网/本地地址'];
        }
        $ua = $this->userAgents[array_rand($this->userAgents)];
        $baseUrl = $this->getBaseUrl($url);
        $cookieFile = tempnam(sys_get_temp_dir(), 'wfc_');
        // 重定向跟随关闭：由调用方逐跳校验，防止跳转到内网（SSRF 二次绕过）
        $opts = [
            CURLOPT_USERAGENT          => $ua,
            CURLOPT_HTTPHEADER         => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
                'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
                'Accept-Encoding: gzip, deflate',
                'Referer: ' . $baseUrl,
                'DNT: 1',
                'Connection: keep-alive',
                'Upgrade-Insecure-Requests: 1',
                'Sec-Fetch-Dest: document',
                'Sec-Fetch-Mode: navigate',
                'Sec-Fetch-Site: same-origin',
                'Cache-Control: max-age=0',
            ],
            CURLOPT_FOLLOWLOCATION     => false,
            CURLOPT_COOKIEJAR          => $cookieFile,
            CURLOPT_COOKIEFILE         => '',
        ];

        $attempt = 0;
        $response = '';
        $httpCode = 0;
        $errorMsg = '';
        $current = $url;
        $redirects = 0;
        do {
            [$response, $httpCode, $error] = $this->safeCurl($current, $opts);
            if ($error !== '') {
                $errorMsg = $error;
                break;
            }
            // 重定向：逐跳校验目标是否公网安全（最多 5 跳）
            if ($httpCode >= 300 && $httpCode < 400) {
                $location = $this->lastRedirectLocation;
                if ($location === '' || $redirects >= 5) {
                    $errorMsg = '重定向次数过多或缺少目标';
                    break;
                }
                $next = $this->urlResolve($location, $current);
                if ($next === null || !$this->isSafeTargetUrl($next)) {
                    $errorMsg = '安全拦截：重定向目标非公网地址';
                    break;
                }
                $current = $next;
                $redirects++;
                continue;
            }
            if ($httpCode === 200) {
                break;
            }
            if (in_array($httpCode, [429, 502, 503, 504], true) && $attempt < (int) $this->config['max_retries']) {
                sleep(3 + $attempt * 5);
                $attempt++;
                continue;
            }
            if ($httpCode === 403) {
                $errorMsg = '访问被对方服务器拒绝(403)，可能触发安全防护';
                break;
            }
            $errorMsg = 'HTTP ' . $httpCode;
            break;
        } while ($attempt <= (int) $this->config['max_retries']);

        if (is_string($cookieFile)) {
            @unlink($cookieFile);
        }

        if ($errorMsg !== '' || $httpCode !== 200) {
            return [
                'url' => $url, 'success' => false, 'code' => $httpCode,
                'error' => $errorMsg !== '' ? $errorMsg : '未知错误',
                'fallback' => $this->fallbackTip($httpCode),
            ];
        }
        return [
            'url' => $url, 'success' => true, 'code' => 200,
            'title' => $this->extractTitle($response),
            'content' => $response,
            'size' => strlen($response),
            'time' => date('Y-m-d H:i:s'),
        ];
    }

    /** 从 HTML 提取链接：过滤 / 去重 / 转绝对 URL / 同域 + 排除路径 + 排除静态文件 */
    private function extractLinks(string $html, string $sourceUrl): array
    {
        $baseUrl = $this->getBaseUrl($sourceUrl);
        $currentHost = parse_url($sourceUrl, PHP_URL_HOST);
        $links = [];
        preg_match_all('/href\s*=\s*["\']([^"\']+)["\']/i', $html, $matches);
        foreach ($matches[1] as $href) {
            $href = trim((string) $href);
            if ($this->isInvalidLink($href)) {
                continue;
            }
            $absUrl = $this->urlResolve($href, $baseUrl);
            if ($absUrl === null) {
                continue;
            }
            if (!empty($this->config['stay_within_host'])) {
                $host = parse_url($absUrl, PHP_URL_HOST);
                if (!is_string($currentHost) || $host !== $currentHost) {
                    continue;
                }
            }
            if ($this->isExcludedPath($absUrl)) {
                continue;
            }
            $ext = strtolower((string) pathinfo((string) parse_url($absUrl, PHP_URL_PATH), PATHINFO_EXTENSION));
            if (in_array($ext, $this->config['exclude_exts'], true)) {
                continue;
            }
            $links[$absUrl] = $absUrl;
        }
        return array_values($links);
    }

    /** 读取并解析 robots.txt 的 Disallow 规则 */
    private function loadRobotsTxt(string $startUrl): void
    {
        $parts = parse_url($startUrl);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return;
        }
        $robotsUrl = $parts['scheme'] . '://' . $parts['host'] . '/robots.txt';
        if (!$this->isSafeTargetUrl($robotsUrl)) {
            return;
        }
        [$content, $httpCode] = $this->safeCurl($robotsUrl, [CURLOPT_TIMEOUT => 10]);
        if ($httpCode === 200 && is_string($content) && $content !== '') {
            preg_match_all('/^Disallow:\s*(\S*)$/im', $content, $m);
            $this->robotsDisallow = array_values(array_filter($m[1] ?? []));
            preg_match_all('/^Sitemap:\s*(\S+)$/im', $content, $sm);
            $this->robotsSitemaps = array_values(array_filter($sm[1] ?? []));
        }
    }

    /**
     * 从 sitemap 清单采集 URL。
     * 探测顺序：robots.txt 的 Sitemap: 声明 → /sitemap.xml → /sitemap_index.xml → /sitemap-index.xml → /sitemap.xml.gz
     * 支持 sitemap index 递归与 gzip 解压；仅保留同域、非排除路径、非静态资源的页面 URL。
     *
     * @return string[] 通过过滤的页面 URL（已去重、按 max_pages 截断）
     */
    public function loadSitemapUrls(string $startUrl): array
    {
        $parts = parse_url($startUrl);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return [];
        }
        $origin = $parts['scheme'] . '://' . $parts['host'];

        // respect_robots=false 时 init() 未读 robots；这里仅为"发现 sitemap"轻量读取一次，不改动 robotsDisallow
        if (empty($this->robotsSitemaps)) {
            $this->discoverSitemapFromRobots($startUrl);
        }

        $candidates = [];
        foreach ($this->robotsSitemaps as $declared) {
            $abs = $this->urlResolve(trim((string) $declared), $origin . '/');
            if ($abs !== null) {
                $candidates[] = $abs;
            }
        }
        foreach (['/sitemap.xml', '/sitemap_index.xml', '/sitemap-index.xml', '/sitemap.xml.gz'] as $path) {
            $candidates[] = $origin . $path;
        }

        $urls = [];
        foreach ($candidates as $candidate) {
            if ($candidate === '' || isset($this->sitemapFetched[$candidate])) {
                continue;
            }
            $body = $this->fetchSitemapBody($candidate);
            if ($body === '') {
                continue;
            }
            $this->sitemapFetched[$candidate] = true;
            $parsed = $this->parseSitemapBody($body, $candidate, 0);
            if (!empty($parsed)) {
                $this->sitemapUrl = $candidate;
                $urls = $parsed;
                break;
            }
        }

        $urls = array_values(array_unique($urls));
        $limit = max(1, (int) $this->config['max_pages']);
        if (count($urls) > $limit) {
            $urls = array_slice($urls, 0, $limit);
        }
        $this->sitemapUrlsFound = count($urls);
        return $urls;
    }

    /** 把 sitemap URL 批量入队，供 run(false) 逐条抓取 */
    public function enqueueUrls(array $urls, int $depth = 0): void
    {
        foreach ($urls as $url) {
            $url = (string) $url;
            if ($url === '' || isset($this->visited[$url])) {
                continue;
            }
            $this->queue[] = ['url' => $url, 'depth' => $depth];
        }
    }

    /** 仅读取 robots.txt 中的 Sitemap 声明，不触碰 robotsDisallow（respect_robots=false 时用） */
    private function discoverSitemapFromRobots(string $startUrl): void
    {
        $parts = parse_url($startUrl);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return;
        }
        $robotsUrl = $parts['scheme'] . '://' . $parts['host'] . '/robots.txt';
        if (!$this->isSafeTargetUrl($robotsUrl)) {
            return;
        }
        [$content] = $this->safeCurl($robotsUrl, [
            CURLOPT_TIMEOUT   => 10,
            CURLOPT_USERAGENT => $this->userAgents[array_rand($this->userAgents)],
        ]);
        if (is_string($content) && $content !== '') {
            preg_match_all('/^Sitemap:\s*(\S+)$/im', $content, $m);
            $this->robotsSitemaps = array_values(array_filter($m[1] ?? []));
        }
    }

    /** 轻量 GET sitemap 原文（独立路径，不进入页面 results，不受 exclude_exts 限制） */
    private function fetchSitemapBody(string $url): string
    {
        if (!$this->isSafeTargetUrl($url)) {
            return '';
        }
        [$raw, $code] = $this->safeCurl($url, [
            CURLOPT_USERAGENT => $this->userAgents[array_rand($this->userAgents)],
        ]);
        if ($code !== 200 || !is_string($raw) || $raw === '') {
            return '';
        }
        return $this->decodeSitemapBody($raw);
    }

    /** 解压 .xml.gz / 传输层未自动解开的 gzip 内容 */
    private function decodeSitemapBody(string $body): string
    {
        if (strlen($body) >= 2 && ord($body[0]) === 0x1f && ord($body[1]) === 0x8b) {
            $decoded = @gzdecode($body);
            if (is_string($decoded)) {
                return $decoded;
            }
        }
        return $body;
    }

    /** 解析 sitemap / sitemap index；index 递归（最多 2 层、10 个文件，防环） */
    private function parseSitemapBody(string $xml, string $sourceUrl, int $depth): array
    {
        $urls = [];
        $xml = ltrim($xml, "\xEF\xBB\xBF \t\r\n");
        // 纯文本 sitemap：每行一个 URL
        if (!str_contains($xml, '<')) {
            foreach (preg_split('/\r?\n/', $xml) ?: [] as $line) {
                $line = trim($line);
                $abs = $line === '' ? null : $this->urlResolve($line, $sourceUrl);
                if ($abs !== null && $this->isSitemapUrlAllowed($abs)) {
                    $urls[$abs] = $abs;
                }
            }
            return array_values($urls);
        }

        $prev = libxml_use_internal_errors(true);
        $dom  = new \DOMDocument();
        $ok   = $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || !$dom->documentElement) {
            return [];
        }

        $xp = new \DOMXPath($dom);
        foreach ($xp->query('//*[local-name()="loc"]') ?: [] as $node) {
            $loc = trim($node->textContent);
            if ($loc === '') {
                continue;
            }
            $parent = ($node->parentNode && isset($node->parentNode->localName))
                ? strtolower((string) $node->parentNode->localName) : '';
            $abs = $this->urlResolve($loc, $sourceUrl);
            if ($abs === null) {
                continue;
            }
            // sitemap index：子 sitemap 递归展开
            if ($parent === 'sitemap' || preg_match('/\.xml(\.gz)?$/i', (string) parse_url($abs, PHP_URL_PATH))) {
                if ($depth < 2 && count($this->sitemapFetched) < 10 && !isset($this->sitemapFetched[$abs])) {
                    $child = $this->fetchSitemapBody($abs);
                    if ($child !== '') {
                        $this->sitemapFetched[$abs] = true;
                        foreach ($this->parseSitemapBody($child, $abs, $depth + 1) as $childUrl) {
                            $urls[$childUrl] = $childUrl;
                        }
                    }
                }
                continue;
            }
            if ($this->isSitemapUrlAllowed($abs)) {
                $urls[$abs] = $abs;
            }
        }
        return array_values($urls);
    }

    /** sitemap 清单 URL 过滤：同域 + 排除路径 + 静态扩展名（与页面抓取一致） */
    private function isSitemapUrlAllowed(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host !== $this->baseHost) {
            return false;
        }
        if ($this->isExcludedPath($url)) {
            return false;
        }
        $ext = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        return !in_array($ext, $this->config['exclude_exts'], true);
    }

    /** 随机延迟（微秒，避免规格里浮点 mt_rand 的类型缺陷） */
    private function randomDelay(): void
    {
        $min = (int) round((float) $this->config['min_delay'] * 1000000);
        $max = (int) round((float) $this->config['max_delay'] * 1000000);
        if ($max < $min) {
            $max = $min;
        }
        usleep(mt_rand($min, $max));
    }

    private function normalizeUrl(string $url): ?string
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://' . $url;
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        return $url;
    }

    private function getBaseUrl(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return $url;
        }
        return $p['scheme'] . '://' . $p['host'];
    }

    private function urlResolve(string $relative, string $base): ?string
    {
        $rel = parse_url($relative);
        $baseParts = parse_url($base);
        if (!is_array($rel) || !is_array($baseParts)) {
            return null;
        }
        if (isset($rel['scheme'])) {
            return $relative;
        }
        $path = (string) ($rel['path'] ?? '');
        if (str_starts_with($path, '/')) {
            $newPath = $path;
        } else {
            $basePath = dirname((string) ($baseParts['path'] ?? '/'));
            $newPath = $basePath === '/' ? '/' . $path : $basePath . '/' . $path;
        }
        $parts = [];
        foreach (explode('/', $newPath) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
        }
        $host = (string) ($baseParts['host'] ?? '');
        $scheme = (string) ($baseParts['scheme'] ?? 'http');
        if ($host === '') {
            return null;
        }
        return $scheme . '://' . $host . '/' . implode('/', $parts) . (isset($rel['query']) ? '?' . $rel['query'] : '');
    }

    private function isInvalidLink(string $href): bool
    {
        return $href === ''
            || str_starts_with($href, '#')
            || stripos($href, 'javascript:') === 0
            || stripos($href, 'mailto:') === 0
            || stripos($href, 'tel:') === 0;
    }

    private function isExcludedPath(string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        foreach ($this->config['exclude_paths'] as $ex) {
            if (str_contains($path, (string) $ex)) {
                return true;
            }
        }
        return false;
    }

    private function isRobotsDisallowed(string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
        foreach ($this->robotsDisallow as $dis) {
            if ($dis === '') {
                continue;
            }
            if (str_starts_with($path, $dis)) {
                return true;
            }
        }
        return false;
    }

    private function extractTitle(string $html): string
    {
        if (preg_match('/<title>([^<]*)<\/title>/i', $html, $m)) {
            return trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
        }
        return '未命名页面';
    }

    private function fallbackTip(int $code): string
    {
        return match ($code) {
            403 => '被安全防护拦截 → 切换「慢速模式」重试，或直接复制网页内容手动粘贴',
            429 => '请求频率受限 → 等待几分钟后重试，或调慢访问速度',
            404 => '页面不存在或链接错误',
            0   => '无法连接到服务器 → 检查 URL 是否可公网访问',
            default => 'HTTP ' . $code . ' → 可直接复制网页内容手动录入',
        };
    }

    private function generateReport(bool $completed = true): array
    {
        $success = array_filter($this->results, static fn ($r) => !empty($r['success']));
        $failed  = array_filter($this->visited, static fn ($v) => isset($v['error']));
        $skipped = array_filter($this->visited, static fn ($v) => isset($v['skipped']));
        return [
            'base_host'   => $this->baseHost,
            'total_found' => count($this->visited),
            'success'     => count($success),
            'failed'      => count($failed),
            'skipped'     => count($skipped),
            'max_pages'   => (int) $this->config['max_pages'],
            'max_depth'   => (int) $this->config['max_depth'],
            'scan_mode'   => $this->scanMode,
            'sitemap_url' => $this->sitemapUrl,
            'sitemap_urls_found' => $this->sitemapUrlsFound,
            'results'     => array_values($success),
            'failed_list' => array_values($failed),
            'skipped_list' => array_values($skipped),
            'completed'   => $completed,
        ];
    }
}
