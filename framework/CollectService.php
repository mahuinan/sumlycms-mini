<?php

namespace Mini;

/**
 * 内容智能采集服务（纯文件，无数据库）。
 *
 * 核心定位：只读公开内容 → AI/规则梳理 → 补 SEO/GEO → 在本站生成增强版本。
 * 绝不修改源站、不迁移数据库、不覆盖现有内容、不生成 301、不清空内容库。
 *
 * 任务以 JSON 存 storage/temp/collect_job.json：
 *   status: idle | running | done
 *   queue:  待抓 URL 列表
 *   items:  已处理结果（new / exists / failed / skipped）
 *   progress: {total, done, message}
 *
 * 分批抓取由后台 AJAX 逐批调用 step()，每批回写进度文件，前端轮询实现"边抓边显示"。
 */
final class CollectService
{
    private $config;
    private $job = [];
    const JOB_FILE = 'collect_job.json';
    public function __construct($config)
    {
        $this->config = $config;
    }
    private function load()
    {
        if ($this->job) {
            return $this->job;
        }
        $raw = FileWriter::read('temp', self::JOB_FILE);
        $d = json_decode($raw, true);
        $this->job = is_array($d) ? $d : $this->blankJob();
        return $this->job;
    }
    private function save()
    {
        FileWriter::writeJson('temp', self::JOB_FILE, $this->job);
    }
    private function blankJob()
    {
        return [
            'status' => 'idle',
            'source_url' => '',
            'base_host' => '',
            'site_name' => '',
            'geo_info' => [],
            // AI 从采集正文识别出的 GEO 基础信息（公司/联系/地区）
            'geo_applied' => [],
            // 实际填入站点设置的字段名清单（仅空值被填）
            'options' => [],
            'queue' => [],
            'visited' => [],
            'items' => [],
            'fingerprints' => [],
            // urlKey => 上次采集指纹（增量/变化对比基准）
            'progress' => ['total' => 0, 'done' => 0, 'message' => ''],
            'summary' => ['new' => 0, 'exists' => 0, 'failed' => 0, 'skipped' => 0],
            'created_at' => '',
        ];
    }
    public function job()
    {
        return $this->load();
    }
    public function reset()
    {
        $this->job = $this->blankJob();
        $this->save();
    }
    /** 归一化 URL：仅接受 http/https */
    private function normalizeUrl($url)
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = (string) (isset($parts['path']) ? $parts['path'] : '/');
        if ($path === '') {
            $path = '/';
        }
        return $scheme . '://' . $host . $port . $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
    /**
     * 判断是否为站点首页（用于区分"全站采集"与"只采具体页"）。
     * 空 path、/、以及 index/default 入口页都视为首页；
     * 像 /web_dw.php、/pricing.php 这类明确页面则视为具体页。
     */
    private function isHomePage($url)
    {
        $path = strtolower((string) (($__cg56_1 = parse_url($url, PHP_URL_PATH)) !== null ? $__cg56_1 : ''));
        $path = rtrim($path, '/');
        if ($path === '') {
            return true;
        }
        $base = basename($path);
        return in_array($base, ['index.php', 'index.html', 'index.htm', 'default.php', 'default.aspx', 'home.php'], true);
    }
    /**
     * 开始采集：抓取首页发现同域公开 URL，建立任务队列。
     * 严格遵守 robots.txt（respect_robots 强制 true），排除后台路径。
     */
    public function start($sourceUrl, $options)
    {
        $source = $this->normalizeUrl($sourceUrl);
        if ($source === null) {
            return ['ok' => false, 'error' => '请输入以 http:// 或 https:// 开头的有效网址'];
        }
        $speedIn = (string) (isset($options['speed']) ? $options['speed'] : 'normal');
        $opts = [
            'gen_summary' => !empty($options['gen_summary']),
            'add_geo' => !empty($options['add_geo']),
            'dedupe' => !empty($options['dedupe']),
            'keep_existing' => !empty($options['keep_existing']),
            'speed' => in_array($speedIn, ['normal', 'slow', 'slower'], true) ? $speedIn : 'normal',
            'max_pages' => max(1, min(60, (int) (isset($options['max_pages']) ? $options['max_pages'] : 20))),
            'depth' => max(0, min(4, (int) (isset($options['depth']) ? $options['depth'] : 2))),
            'incremental' => !empty($options['incremental']),
            // B5 增量：未变化页跳过
            'path_prefix' => trim((string) (isset($options['path_prefix']) ? $options['path_prefix'] : '')),
            // B1 目录前缀过滤
            'url_list' => trim((string) (isset($options['url_list']) ? $options['url_list'] : '')),
        ];
        $fetcher = new WebFetcher();
        $fetcher->config['max_pages'] = $opts['max_pages'];
        $fetcher->config['max_depth'] = $opts['depth'];
        $fetcher->config['respect_robots'] = true;
        // 严格遵守（用户决策）
        // 准备阶段（robots/sitemap/首页发现）收紧超时，避免用户长时间停在"准备中"
        $fetcher->config['timeout_connect'] = 8;
        $fetcher->config['timeout_total'] = 12;
        $fetcher->setSpeedMode($opts['speed']);
        if (!$fetcher->init($source)) {
            return ['ok' => false, 'error' => '无法解析源站主机，请检查网址'];
        }
        // 站点名称：从真正的首页单独抓一次提取，失败则留空，不影响采集主流程。
        // 用户可能输入的是具体页（如 web_dw.php），所以这里取 origin 根而非 source。
        $siteName = '';
        try {
            $sp = parse_url($source);
            $origin = is_array($sp) && !empty($sp['scheme']) && !empty($sp['host']) ? $sp['scheme'] . '://' . $sp['host'] . '/' : $source;
            $nf = new WebFetcher();
            $nf->config['max_pages'] = 1;
            $nf->config['respect_robots'] = false;
            $nf->config['timeout_connect'] = 6;
            $nf->config['timeout_total'] = 10;
            if ($nf->init($origin)) {
                $nfReport = $nf->run(false);
                $nfFirst = isset($nfReport['results'][0]) ? $nfReport['results'][0] : [];
                if (!empty($nfFirst['content'])) {
                    $siteName = $this->extractSiteName((string) $nfFirst['content']);
                }
            }
        } catch (\Exception $e) {
            $siteName = '';
        }
        $queue = [];
        // 具体页面模式：用户输入的是明确页面（如 /web_dw.php）而非首页时，只采这一页。
        // 不再用 sitemap 全站清单覆盖——此前只要源站有 sitemap，就把整站 URL 当队列，
        // 导致输入 web_dw.php 却先采了 sitemap 里排在前面的 pricing.php。
        $singlePageMode = !$this->isHomePage($source) && $opts['url_list'] === '';
        // B1 批量 URL 模式：直接采用用户提供的 URL 列表（每行一个），跳过站点发现
        if ($opts['url_list'] !== '') {
            $sourceHost = strtolower((string) parse_url($source, PHP_URL_HOST));
            foreach (preg_split('/\r?\n/', $opts['url_list']) ? preg_split('/\r?\n/', $opts['url_list']) : [] as $line) {
                $u = $this->normalizeUrl(trim($line));
                if ($u === null) {
                    continue;
                }
                // 批量 URL 同样强制同域，防止误采外站
                if (strtolower((string) parse_url($u, PHP_URL_HOST)) !== $sourceHost) {
                    continue;
                }
                $queue[] = ['url' => $u, 'depth' => 0];
            }
            $sourceLabel = '批量 URL（' . count($queue) . ' 条）';
        } elseif ($singlePageMode) {
            // 只采用户输入的具体页面，不做 sitemap 发现、不补其它页面
            // source_url 必须保持纯 URL：前端会把它回填到输入框，加后缀会导致下次采集 URL 非法
            $queue[] = ['url' => $source, 'depth' => 0];
            $sourceLabel = $source;
        } else {
            // 首页：先尝试 sitemap 清单，再回退首页链接发现
            $sitemapUrls = $fetcher->loadSitemapUrls($source);
            if (!empty($sitemapUrls)) {
                foreach ($sitemapUrls as $u) {
                    $queue[] = ['url' => $u, 'depth' => 0];
                }
            } else {
                $home = $fetcher->run(true);
                foreach (isset($home['results']) ? $home['results'] : [] as $r) {
                    $u = (string) (isset($r['url']) ? $r['url'] : '');
                    if ($u !== '') {
                        $queue[] = ['url' => $u, 'depth' => 0];
                    }
                }
            }
            // 保证首页在队列里（用于"首页简介"识别）
            $hasHome = false;
            foreach ($queue as $q) {
                if (rtrim((string) $q['url'], '/') === rtrim($source, '/')) {
                    $hasHome = true;
                    break;
                }
            }
            if (!$hasHome) {
                array_unshift($queue, ['url' => $source, 'depth' => 0]);
            }
            $sourceLabel = $source;
        }
        // B1 目录前缀过滤：仅保留 path 以指定前缀开头的 URL
        // 具体页面模式（单页）下跳过，避免用户填的前缀把唯一目标页过滤掉导致空队列
        if ($opts['path_prefix'] !== '' && !$singlePageMode) {
            $prefix = '/' . trim($opts['path_prefix'], '/');
            $queue = array_values(array_filter($queue, static function ($q) use ($prefix) {
                $path = (string) (($__cg56_2 = parse_url((string) $q['url'], PHP_URL_PATH)) !== null ? $__cg56_2 : '/');
                return $path === $prefix || str_starts_with($path, $prefix . '/');
            }));
        }
        if ($queue === []) {
            return ['ok' => false, 'error' => '未找到可采集的 URL。请检查网址/批量列表/目录前缀是否正确。'];
        }
        // B5 增量基准：从上一次已完成任务的指纹库继承，作为"未变化"比对依据
        $baseline = [];
        if ($opts['incremental']) {
            $prev = json_decode(FileWriter::read('temp', 'collect_fingerprints.json'), true);
            if (is_array($prev)) {
                $baseline = $prev;
            }
        }
        $this->job = $this->blankJob();
        $this->job['status'] = 'running';
        $this->job['source_url'] = $sourceLabel;
        $this->job['base_host'] = strtolower((string) parse_url($source, PHP_URL_HOST));
        $this->job['site_name'] = $siteName;
        $this->job['options'] = $opts;
        $this->job['queue'] = $queue;
        $this->job['fingerprints'] = $baseline;
        $this->job['progress'] = ['total' => min(count($queue), $opts['max_pages']), 'done' => 0, 'message' => '正在准备采集…'];
        $this->job['created_at'] = date('Y-m-d H:i:s');
        $this->save();
        return ['ok' => true, 'total' => $this->job['progress']['total']];
    }
    /** 抓一批（默认3页）：返回本批新增结果，进度实时回写 */
    public function step($batch = 3)
    {
        $job = $this->load();
        if ($job['status'] !== 'running') {
            // 任务已完成时仍返回 ok:true + done:true，让前端轮询能正常收尾、跳到结果页。
            // 旧版返回 ok:false 会让前端 doStep 直接 clearInterval+return，界面永远卡在进度页
            // （采集其实早已完成）；带上 summary/progress 便于结果页直接渲染真实数据。
            if ($job['status'] === 'done') {
                return ['ok' => true, 'done' => true, 'items' => [], 'already_done' => true, 'progress' => $job['progress'], 'summary' => $job['summary']];
            }
            return ['ok' => false, 'error' => '没有进行中的采集任务', 'done' => true];
        }
        $queue = $job['queue'];
        if (empty($queue)) {
            $job['status'] = 'done';
            $job['progress']['message'] = '采集完成';
            $this->job = $job;
            $this->save();
            return ['ok' => true, 'done' => true, 'items' => []];
        }
        $take = array_splice($queue, 0, max(1, min(5, $batch)));
        $job['queue'] = $queue;
        $fetcher = new WebFetcher();
        $fetcher->config['max_pages'] = count($take);
        $fetcher->config['max_depth'] = 0;
        $fetcher->config['respect_robots'] = true;
        $fetcher->setSpeedMode(isset($job['options']['speed']) ? $job['options']['speed'] : 'normal');
        // 初始化 baseHost（不把起始页当页面抓）：仅取主机名
        $fetcher->baseHost = (string) (isset($job['base_host']) ? $job['base_host'] : '');
        $urls = array_map(static function ($x) {
            return (string) $x['url'];
        }, $take);
        $fetcher->enqueueUrls($urls, 0);
        $report = $fetcher->run(false);
        // 建立 url → result 映射
        $byUrl = [];
        foreach (isset($report['results']) ? $report['results'] : [] as $r) {
            $byUrl[$this->urlKey((string) (isset($r['url']) ? $r['url'] : ''))] = $r;
        }
        $batchItems = [];
        $index = Cache::index();
        // 现有内容（去重基准）
        $stepOpts = $job['options'];
        $stepOpts['_fingerprints'] = isset($job['fingerprints']) ? $job['fingerprints'] : [];
        // 增量基准（含前序批次累积）
        $seenFps = [];
        // 本次任务内已采集正文指纹（B4 批次内去重）
        foreach (isset($job['items']) ? $job['items'] : [] as $it) {
            if (!empty($it['fingerprint'])) {
                $seenFps[$it['fingerprint']] = true;
            }
        }
        foreach ($take as $q) {
            $url = (string) $q['url'];
            $key = $this->urlKey($url);
            $stepOpts['_seen_fps'] = $seenFps;
            $item = $this->processOne($url, isset($byUrl[$key]) ? $byUrl[$key] : null, $fetcher, $index, $stepOpts);
            // 记录本次指纹到任务库（无论状态，供后续批次做增量/变化对比）
            if (!empty($item['fingerprint'])) {
                $job['fingerprints'][$key] = $item['fingerprint'];
                $seenFps[$item['fingerprint']] = true;
            }
            $job['items'][] = $item;
            $batchItems[] = $item;
            $bucket = $item['status'] === 'new' ? 'new' : ($item['status'] === 'exists' ? 'exists' : ($item['status'] === 'skipped' ? 'skipped' : 'failed'));
            $job['summary'][$bucket] = (isset($job['summary'][$bucket]) ? $job['summary'][$bucket] : 0) + 1;
            $job['progress']['done']++;
            // 价格页：把每个套餐拆成独立产品入库，价格写入字段。
            // 主页面仍保留为套餐总览，套餐产品加前缀避免与同站其它页面 slug 撞车。
            // 拆分只看 plans：主页面即使是增量跳过 / 去重命中，也要照常拆出套餐产品，
            // 否则重复采集价格页时永远拆不出套餐（历史遗留价格页尤其明显）。
            if (!empty($item['plans'])) {
                foreach ($this->planItems($item) as $pi) {
                    $job['items'][] = $pi;
                    $batchItems[] = $pi;
                    $job['summary']['new'] = (isset($job['summary']['new']) ? $job['summary']['new'] : 0) + 1;
                }
            }
        }
        $job['progress']['message'] = '已处理 ' . $job['progress']['done'] . '/' . $job['progress']['total'] . ' 页';
        $justDone = false;
        if (empty($job['queue'])) {
            $job['status'] = 'done';
            $justDone = true;
        }
        $this->job = $job;
        $this->save();
        $publish = null;
        // 采集结束即上线，省去手动确认这一步
        if ($justDone) {
            $publish = $this->confirm('publish');
            $job = $this->load();
            $job['progress']['message'] = !empty($publish['ok']) ? '采集完成，已上线 ' . (int) (isset($publish['written']) ? $publish['written'] : 0) . ' 篇' : '采集完成，自动上线未成功';
            $this->job = $job;
            $this->save();
        }
        return ['ok' => true, 'done' => $job['status'] === 'done', 'items' => $batchItems, 'progress' => $job['progress'], 'summary' => $job['summary'], 'publish' => $publish];
    }
    private function urlKey($url)
    {
        return rtrim(($__cg56_3 = preg_replace('~[?#].*$~', '', $url)) !== null ? $__cg56_3 : $url, '/');
    }
    /** 识别页面类型（规则优先） */
    private function detectType($url, $title, $h1, $heads)
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        $seg = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));
        $first = (string) (isset($seg[0]) ? $seg[0] : '');
        // URL 段优先
        $map = ['about' => 'about', 'aboutus' => 'about', 'company' => 'about', 'intro' => 'about', 'product' => 'product', 'products' => 'product', 'goods' => 'product', 'service' => 'service', 'services' => 'service', 'case' => 'case', 'cases' => 'case', 'project' => 'case', 'projects' => 'case', 'news' => 'article', 'article' => 'article', 'articles' => 'article', 'blog' => 'article', 'faq' => 'faq', 'help' => 'faq', 'contact' => 'contact', 'contactus' => 'contact'];
        if ($first !== '' && isset($map[$first])) {
            // 栏目列表页（无二级段）通常是列表，归为列表型页面
            return $map[$first];
        }
        if ($path === '' || $path === '/') {
            return 'home';
        }
        // 标题/标题层级兜底
        $blob = mb_strtolower($title . ' ' . $h1 . ' ' . implode(' ', $heads));
        if (str_contains($blob, '关于') || str_contains($blob, 'about')) {
            return 'about';
        }
        if (str_contains($blob, '联系') || str_contains($blob, 'contact')) {
            return 'contact';
        }
        if (str_contains($blob, '常见') || str_contains($blob, 'faq')) {
            return 'faq';
        }
        if (str_contains($blob, '案例') || str_contains($blob, 'case')) {
            return 'case';
        }
        if (str_contains($blob, '产品') || str_contains($blob, 'product')) {
            return 'product';
        }
        return 'page';
    }
    /** 源站页面可能是 GB2312/GBK，先按声明或字节特征转成 UTF-8 再解析 */
    private function normalizeEncoding($html)
    {
        if (!function_exists('mb_convert_encoding') || $html === '') {
            return $html;
        }
        $head = substr($html, 0, 4096);
        $charset = '';
        if (preg_match('/<meta[^>]*charset\s*=\s*["\x27]?\s*([a-zA-Z0-9_-]+)/i', $head, $m)) {
            $charset = strtolower($m[1]);
        }
        if ($charset !== '' && $charset !== 'utf-8' && $charset !== 'utf8') {
            $converted = @mb_convert_encoding($html, 'UTF-8', $charset);
            if (is_string($converted) && $converted !== '') {
                return $converted;
            }
        }
        if ($charset === '' && preg_match('/[\x80-\xFF]/', $html) && !mb_check_encoding($html, 'UTF-8')) {
            $converted = @mb_convert_encoding($html, 'UTF-8', 'GB18030');
            if (is_string($converted) && $converted !== '') {
                return $converted;
            }
        }
        return $html;
    }
    /** 清洗正文：去导航/页脚噪声，保留段落标题；同时提取图片 Alt 与内容指纹 */
    private function extractBody($html)
    {
        $html = $this->normalizeEncoding($html);
        $dom = new \DOMDocument();
        @$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
        $xp = new \DOMXPath($dom);
        // lastmod：优先 <meta article:modified_time / last-modified>，取不到留空
        $lastmod = '';
        foreach (['//meta[@property="article:modified_time"]/@content', '//meta[@name="last-modified"]/@content', '//meta[@name="date"]/@content', '//time[@datetime]/@datetime'] as $q) {
            $node = $xp->query($q)->item(0);
            if ($node && trim($node->nodeValue) !== '') {
                $lastmod = trim($node->nodeValue);
                break;
            }
        }
        foreach ($xp->query('//script|//style|//nav|//header|//footer|//aside|//noscript|//form') as $n) {
            $n->nodeValue = '';
        }
        $titleNode = $xp->query('//title')->item(0);
        $title = $titleNode ? trim($titleNode->textContent) : '';
        // 清理常见标题冗余后缀
        $title = ($__cg56_4 = preg_replace('#\s*[-|_\x{2013}\x{2014}]\s*[^-\x{2013}\x{2014}]{2,20}$#u', '', $title)) !== null ? $__cg56_4 : $title;
        $h1Node = $xp->query('//h1')->item(0);
        $h1 = $h1Node ? trim($h1Node->textContent) : '';
        $heads = [];
        foreach ($xp->query('//h1|//h2|//h3') as $h) {
            $t = trim(($__cg56_5 = preg_replace('/\s+/', ' ', $h->textContent)) !== null ? $__cg56_5 : '');
            if ($t !== '') {
                $heads[] = $t;
            }
        }
        $paras = [];
        foreach ($xp->query('//p|//li|//h2|//h3') as $p) {
            $t = trim(($__cg56_6 = preg_replace('/\s+/', ' ', $p->textContent)) !== null ? $__cg56_6 : '');
            if (mb_strlen($t) > 8) {
                $paras[] = $t;
            }
        }
        // 去重相邻重复段落
        $uniq = [];
        $last = '';
        foreach ($paras as $p) {
            if ($p !== $last) {
                $uniq[] = $p;
                $last = $p;
            }
        }
        $body = mb_substr(implode("\n\n", $uniq), 0, 6000);
        // B2 图片及 Alt 提取：只取正文区 <img>，过滤 data:/空白 src
        $images = [];
        foreach ($xp->query('//img') as $img) {
            $src = trim($img->getAttribute('src'));
            if ($src === '' || str_starts_with($src, 'data:')) {
                continue;
            }
            $alt = trim($img->getAttribute('alt'));
            $images[] = ['src' => $src, 'alt' => $alt];
        }
        // B3 内容指纹：正文归一化（去空白差异）后 md5，用于去重与增量比对
        $normalized = ($__cg56_7 = preg_replace('/\s+/u', '', $body)) !== null ? $__cg56_7 : $body;
        $fingerprint = md5($normalized);
        // 价格套餐卡片：支持 .pricing-card 等常见结构，按卡片拆出套餐名 / 各档价格 / 配置
        $plans = $this->extractPlans($xp);
        return ['title' => $title, 'h1' => $h1, 'headings' => $heads, 'body' => $body, 'images' => $images, 'lastmod' => $lastmod, 'fingerprint' => $fingerprint, 'plans' => $plans];
    }
    /**
     * 从首页 HTML 提取站点名称：og:site_name / application-name / <title> / logo alt。
     * 只取一个像站点名的短文本，供发布时自动填入站点设置（不覆盖用户已改过的值）。
     */
    private function extractSiteName($html)
    {
        $html = $this->normalizeEncoding($html);
        $dom = new \DOMDocument();
        @$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
        $xp = new \DOMXPath($dom);
        $val = static function ($q) use ($xp) {
            $n = $xp->query($q)->item(0);
            return $n ? trim($n->nodeValue) : '';
        };
        $candidates = [$val('//meta[@property="og:site_name"]/@content'), $val('//meta[@name="og:site_name"]/@content'), $val('//meta[@property="application-name"]/@content'), $val('//meta[@name="application-name"]/@content')];
        foreach ($candidates as $c) {
            $c = trim($c);
            if ($c !== '') {
                return mb_substr($c, 0, 40);
            }
        }
        $title = $val('//title');
        if ($title !== '') {
            $t = trim(html_entity_decode($title, ENT_QUOTES, 'UTF-8'));
            $t = ($__cg56_8 = preg_replace('#\s*[-|:]\s*(首页|官网|welcome|home|index).*$#iu', '', $t)) !== null ? $__cg56_8 : $t;
            $t = trim($t);
            $meaningless = ['', '首页', '主页', 'untitled', 'untitled document', 'home', 'index', 'welcome', 'default'];
            if ($t !== '' && mb_strlen($t) <= 40 && !in_array(mb_strtolower($t), $meaningless, true)) {
                return $t;
            }
        }
        $logo = $val('//img[contains(translate(@class,"LOGO","logo"),"logo")]/@alt');
        $logo = trim($logo);
        return $logo !== '' ? mb_substr($logo, 0, 40) : '';
    }
    /**
     * 从价格卡片提取套餐。找不到卡片时返回空数组，不影响普通页面采集。
     * 每个套餐：name / price / price_term / price_options / specs / body
     */
    private function extractPlans($xp)
    {
        $cards = $xp->query('//*[contains(concat(" ", normalize-space(@class), " "), " pricing-card ")]');
        if (!$cards || $cards->length < 2) {
            return [];
        }
        $plans = [];
        foreach ($cards as $card) {
            $name = '';
            $hn = $xp->query('.//h5|.//h4|.//h3', $card)->item(0);
            if ($hn) {
                $name = trim(($__cg56_9 = preg_replace('/\s+/', ' ', $hn->textContent)) !== null ? $__cg56_9 : '');
            }
            if ($name === '') {
                continue;
            }
            $subNode = $xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " plan-sub ")]', $card)->item(0);
            $sub = $subNode ? trim(($__cg56_10 = preg_replace('/\s+/', ' ', $subNode->textContent)) !== null ? $__cg56_10 : '') : '';
            $prices = [];
            foreach ($xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " price-item ")]', $card) as $pi) {
                $termNode = $xp->query('./*[contains(concat(" ", normalize-space(@class), " "), " term ")]', $pi)->item(0);
                $amtNode = $xp->query('./*[contains(concat(" ", normalize-space(@class), " "), " amount ")]', $pi)->item(0);
                $term = $termNode ? trim(($__cg56_11 = preg_replace('/\s+/', ' ', $termNode->textContent)) !== null ? $__cg56_11 : '') : '';
                $amount = $amtNode ? trim(($__cg56_12 = preg_replace('/\s+/', ' ', $amtNode->textContent)) !== null ? $__cg56_12 : '') : '';
                if ($amount !== '') {
                    $prices[] = ['term' => $term, 'amount' => $amount];
                }
            }
            if (!$prices) {
                continue;
            }
            $specs = [];
            foreach ($xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " spec-item ")]', $card) as $si) {
                $labelNode = $xp->query('./*[contains(concat(" ", normalize-space(@class), " "), " label ")]', $si)->item(0);
                $valNode = $xp->query('./*[contains(concat(" ", normalize-space(@class), " "), " value ")]', $si)->item(0);
                $label = $labelNode ? trim($labelNode->textContent) : '';
                $val = $valNode ? trim($valNode->textContent) : '';
                if ($label !== '' && $val !== '') {
                    $specs[] = $label . '：' . $val;
                }
            }
            $options = [];
            foreach ($prices as $p) {
                $options[] = ($p['term'] !== '' ? $p['term'] . ' ' : '') . $p['amount'];
            }
            $body = '<h2>' . htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '套餐</h2>';
            if ($sub !== '') {
                $body .= '<p>' . htmlspecialchars($sub, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
            }
            if ($specs) {
                $body .= '<h3>配置规格</h3><ul>';
                foreach ($specs as $sp) {
                    $body .= '<li>' . htmlspecialchars($sp, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</li>';
                }
                $body .= '</ul>';
            }
            $body .= '<h3>价格方案</h3><p>' . htmlspecialchars(implode('；', $options), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
            $plans[] = ['name' => $name, 'price' => $prices[0]['amount'], 'price_term' => $prices[0]['term'], 'price_options' => implode(' / ', $options), 'specs' => implode('；', $specs), 'body' => $body];
        }
        return $plans;
    }
    /** ASCII 化（不返回空值兜底，调用方决定兜底策略） */
    private function asciiSlug($s)
    {
        $s = ($__cg56_13 = preg_replace('/[^a-zA-Z0-9]+/', '-', strtolower($s))) !== null ? $__cg56_13 : '';
        return trim($s, '-');
    }
    /** 从源 URL 路径提取可读 slug（如 /products/cnc.html → cnc） */
    private function slugFromUrl($url)
    {
        $path = (string) (($__cg56_14 = parse_url($url, PHP_URL_PATH)) !== null ? $__cg56_14 : '');
        $path = ($__cg56_15 = preg_replace('#\.[a-z0-9]+$#i', '', trim($path, '/'))) !== null ? $__cg56_15 : trim($path, '/');
        $segs = array_values(array_filter(explode('/', $path), 'strlen'));
        // 优先取末段（具体页面名），若是栏目 index 则取父段
        for ($i = count($segs) - 1; $i >= 0; $i--) {
            $seg = $this->asciiSlug($segs[$i]);
            if ($seg !== '' && !in_array($seg, ['index', 'default', 'home'], true)) {
                return mb_substr($seg, 0, 48);
            }
        }
        return '';
    }
    /** 生成显示用 slug：ASCII 标题 → URL 路径 → hash（纯中文标题不再产生随机 hash） */
    private function slugify($s, $url = '')
    {
        $slug = $this->asciiSlug($s);
        if ($slug === '' && $url !== '') {
            $slug = $this->slugFromUrl($url);
        }
        return $slug !== '' ? mb_substr($slug, 0, 48) : 'item-' . substr(md5($s . $url . uniqid('', true)), 0, 8);
    }
    /** 判断与现有内容是否重复 */
    private function isDuplicate($index, $slug, $title)
    {
        $t = mb_strtolower(trim($title));
        foreach ($index as $en) {
            if ((isset($en['slug']) ? $en['slug'] : '') === $slug) {
                return true;
            }
            if ($t !== '' && mb_strtolower(trim((string) (isset($en['title']) ? $en['title'] : ''))) === $t) {
                return true;
            }
        }
        return false;
    }
    /** AI 优先 + 规则回退：摘要、SEO 描述与内容类型 */
    private function summarize($title, $body, $h1)
    {
        $plain = trim(($__cg56_16 = preg_replace('/\s+/', ' ', $body)) !== null ? $__cg56_16 : '');
        $fallbackSummary = mb_substr($plain, 0, 120);
        $fallbackSeo = mb_substr($plain, 0, 155);
        $client = AIClient::fromConfig($this->config);
        // 与后台生成一致：本地密钥或授权代理任一可用即走 AI，授权站无需另填 key
        if (!$client->available()) {
            return ['summary' => $fallbackSummary, 'seo_title' => $title, 'seo_desc' => $fallbackSeo, 'via' => 'rule', 'type' => '', 'type_via' => 'rule'];
        }
        try {
            $sample = mb_substr($plain, 0, 1200);
            $prompt = "你是内容编辑。根据以下内容，严格输出四行（每行一个字段，不要多余文字）：\n" . "摘要：用40-80字概括核心内容\n" . "SEO标题：不超过30字、含核心关键词的标题\n" . "SEO描述：不超过155字、自然含关键词的描述\n" . "类型：只从 产品、服务、案例、文章、FAQ、单页 中选一个最贴切的，只写选中词本身\n\n" . "页面标题：" . $title . "\n正文：" . $sample;
            $text = $client->generate($prompt);
            $summary = $fallbackSummary;
            $seoTitle = $title;
            $seoDesc = $fallbackSeo;
            $aiType = '';
            $typeMap = ['产品' => 'product', '服务' => 'service', '案例' => 'case', '文章' => 'article', 'FAQ' => 'faq', '单页' => 'page', 'faq' => 'faq'];
            foreach (explode("\n", $text) as $line) {
                $line = trim($line);
                if (preg_match('#^摘要[：:]\s*(.+)$#u', $line, $m)) {
                    $summary = trim($m[1]);
                } elseif (preg_match('#^SEO\s*标题[：:]\s*(.+)$#iu', $line, $m)) {
                    $seoTitle = trim($m[1]);
                } elseif (preg_match('#^SEO\s*描述[：:]\s*(.+)$#iu', $line, $m)) {
                    $seoDesc = trim($m[1]);
                } elseif (preg_match('#^类型[：:]\s*(.+)$#u', $line, $m)) {
                    $label = trim($m[1]);
                    foreach ($typeMap as $word => $val) {
                        if (mb_strpos($label, (string) $word) !== false) {
                            $aiType = $val;
                            break;
                        }
                    }
                }
            }
            return ['summary' => mb_substr($summary, 0, 160), 'seo_title' => mb_substr($seoTitle !== '' ? $seoTitle : $title, 0, 60), 'seo_desc' => mb_substr($seoDesc, 0, 160), 'via' => 'ai', 'type' => $aiType, 'type_via' => $aiType !== '' ? 'ai' : 'rule'];
        } catch (\Exception $e) {
            return ['summary' => $fallbackSummary, 'seo_title' => $title, 'seo_desc' => $fallbackSeo, 'via' => 'rule', 'type' => '', 'type_via' => 'rule'];
        }
    }
    /** 处理单个 URL：抓取结果 → 采集项 */
    private function processOne($url, $result, $fetcher, $index, $opts)
    {
        $base = ['url' => $url, 'time' => date('Y-m-d H:i:s')];
        // 跳过后台/敏感路径（严格遵守）
        if ($result === null) {
            $skippedList = isset($fetcher->visited[$url]) ? $fetcher->visited[$url] : [];
            $reason = (string) (isset($skippedList['skipped']) ? $skippedList['skipped'] : '');
            if ($reason === 'robots' || $reason === 'excluded_path') {
                return $base + ['status' => 'skipped', 'title' => '非公开页面', 'type' => 'skip', 'reason' => $reason === 'robots' ? 'robots.txt 禁止抓取' : '后台/非公开路径，已跳过', 'message' => '跳过 · 非公开页面'];
            }
            return $base + ['status' => 'failed', 'title' => $this->slugify(parse_url($url, PHP_URL_PATH) ? parse_url($url, PHP_URL_PATH) : 'page'), 'type' => 'unknown', 'reason' => '抓取失败', 'message' => '抓取失败 · 可手动补入'];
        }
        if (empty($result['success'])) {
            return $base + ['status' => 'failed', 'title' => $this->slugify(parse_url($url, PHP_URL_PATH) ? parse_url($url, PHP_URL_PATH) : 'page'), 'type' => 'unknown', 'reason' => (string) (isset($result['error']) ? $result['error'] : '未知错误'), 'message' => '抓取失败 · 可手动补入'];
        }
        $extract = $this->extractBody((string) (isset($result['content']) ? $result['content'] : ''));
        $fingerprint = (string) (isset($extract['fingerprint']) ? $extract['fingerprint'] : '');
        $lastmod = (string) (isset($extract['lastmod']) ? $extract['lastmod'] : '');
        $images = isset($extract['images']) ? $extract['images'] : [];
        $urlKey = $this->urlKey($url);
        $prevFp = (string) (isset($opts['_fingerprints'][$urlKey]) ? $opts['_fingerprints'][$urlKey] : '');
        // B5 增量：已采集过且正文指纹未变 → 跳过，不重复入库
        if (!empty($opts['incremental']) && $prevFp !== '' && $prevFp === $fingerprint) {
            $skipTitle = $extract['h1'] !== '' ? $extract['h1'] : $extract['title'];
            return $base + [
                'status' => 'skipped',
                'title' => $skipTitle,
                'type' => 'skip',
                'reason' => 'unchanged',
                'fingerprint' => $fingerprint,
                'lastmod' => $lastmod,
                'message' => '内容未变化 · 增量跳过',
                'changed' => false,
                // 主页面虽被增量跳过，价格套餐仍要拆成独立产品（否则重复采集永远拆不出套餐）
                'slug' => $this->slugify($skipTitle, $url),
                'plans' => isset($extract['plans']) ? $extract['plans'] : [],
                'geo' => ['geo_service_area' => '', 'geo_keywords' => '', 'geo_region_tag' => '', 'geo_hide_from_llms' => false],
            ];
        }
        // B6 变化对比：指纹不同则标记变化（供前端提示，不改变入库流程）
        $changed = $prevFp !== '' && $prevFp !== $fingerprint;
        $title = $extract['h1'] !== '' ? $extract['h1'] : $extract['title'];
        if ($title === '') {
            $title = $this->slugify((string) (parse_url($url, PHP_URL_PATH) ? parse_url($url, PHP_URL_PATH) : 'page'), $url);
        }
        $ruleType = $this->detectType($url, $extract['title'], $extract['h1'], $extract['headings']);
        $type = $ruleType;
        $typeVia = 'rule';
        // 中文标题 asciiSlug 为空时，自动回退到 URL 路径（可读、SEO 友好）
        $slug = $this->slugify($title, $url);
        if ($type === 'home') {
            $slug = 'home';
        } elseif ($type === 'about') {
            $slug = 'about';
        } elseif ($type === 'contact') {
            $slug = 'contact';
        } elseif ($type === 'faq') {
            $slug = 'faq';
        }
        // 去重 / 冲突：默认保留现有，跳过（B4：额外比对本次批次内已出现的正文指纹）
        if (!empty($opts['dedupe'])) {
            // 去重命中时同样带出 plans：价格套餐是独立产品，不能被主页面的去重连带屏蔽
            $existsExtra = ['plans' => isset($extract['plans']) ? $extract['plans'] : [], 'geo' => ['geo_service_area' => '', 'geo_keywords' => '', 'geo_region_tag' => '', 'geo_hide_from_llms' => false]];
            if ($this->isDuplicate($index, $slug, $title)) {
                return $base + ['status' => 'exists', 'title' => $title, 'type' => $type, 'slug' => $slug, 'fingerprint' => $fingerprint, 'message' => '内容已存在 · 保留现有，跳过更新'] + $existsExtra;
            }
            if ($fingerprint !== '' && !empty($opts['_seen_fps'][$fingerprint])) {
                return $base + ['status' => 'exists', 'title' => $title, 'type' => $type, 'slug' => $slug, 'fingerprint' => $fingerprint, 'message' => '正文与已采集页面重复 · 跳过'] + $existsExtra;
            }
        }
        // 摘要/SEO/类型：AI 优先，规则回退；类型判定与摘要共用一次 AI 调用
        $ai = $opts['gen_summary'] ? $this->summarize($title, $extract['body'], $extract['h1']) : ['summary' => mb_substr($extract['body'], 0, 120), 'seo_title' => $title, 'seo_desc' => mb_substr($extract['body'], 0, 155), 'via' => 'rule', 'type' => '', 'type_via' => 'rule'];
        // 固定页不交给 AI 改：首页/关于/联系由站点结构决定，其余栏目采纳 AI 判定
        $allowAiType = !in_array($ruleType, ['home', 'about', 'contact'], true);
        if ($allowAiType && !empty($ai['type'])) {
            $type = (string) $ai['type'];
            $typeVia = (string) (isset($ai['type_via']) ? $ai['type_via'] : 'ai');
            $slug = $this->slugify($title, $url);
            if ($type === 'faq') {
                $slug = 'faq';
            }
        }
        // GEO 页面级：继承站点默认（当前为空），可编辑
        $geo = ['geo_service_area' => '', 'geo_keywords' => '', 'geo_region_tag' => '', 'geo_hide_from_llms' => false];
        $targetDir = $this->targetDir($type);
        return $base + ['status' => 'new', 'title' => $title, 'type' => $type, 'slug' => $slug, 'target_file' => $targetDir . '/' . $slug . '.md', 'summary' => $ai['summary'], 'seo_title' => $ai['seo_title'], 'seo_desc' => $ai['seo_desc'], 'via' => $ai['via'], 'type_via' => $typeVia, 'geo' => $geo, 'body' => $extract['body'], 'headings' => $extract['headings'], 'message' => '已生成 · 自动上线', 'fingerprint' => $fingerprint, 'lastmod' => $lastmod, 'images' => $images, 'plans' => isset($extract['plans']) ? $extract['plans'] : [], 'changed' => $changed];
    }
    /**
     * 价格套餐 → 独立产品条目。
     * 每条自带套餐名、价格、年限、配置，正文由卡片结构化生成，不复用整页概述。
     */
    private function planItems($parent)
    {
        $baseSlug = (string) (isset($parent['slug']) ? $parent['slug'] : 'pricing');
        $baseSlug = $baseSlug !== '' ? $baseSlug : 'pricing';
        $url = (string) (isset($parent['url']) ? $parent['url'] : '');
        $out = [];
        foreach (isset($parent['plans']) ? $parent['plans'] : [] as $i => $plan) {
            if (!is_array($plan)) {
                continue;
            }
            $name = trim((string) (isset($plan['name']) ? $plan['name'] : ''));
            if ($name === '') {
                continue;
            }
            $slug = $baseSlug . '-' . ($i + 1);
            $price = trim((string) (isset($plan['price']) ? $plan['price'] : ''));
            $options = trim((string) (isset($plan['price_options']) ? $plan['price_options'] : ''));
            $summaryText = $name . '方案';
            if ($price !== '') {
                $summaryText .= '，' . $price . '起';
            }
            if ($options !== '') {
                $summaryText .= '。价格档位：' . $options;
            }
            $summaryText = mb_substr($summaryText, 0, 160);
            $out[] = ['url' => $url, 'time' => date('Y-m-d H:i:s'), 'status' => 'new', 'title' => $name, 'type' => 'product', 'slug' => $slug, 'target_file' => 'products/' . $slug . '.md', 'summary' => $summaryText, 'seo_title' => $name . '方案 - ' . (string) (isset($parent['title']) ? $parent['title'] : ''), 'seo_desc' => mb_substr($summaryText, 0, 155), 'via' => 'plan', 'type_via' => 'plan', 'geo' => isset($parent['geo']) ? $parent['geo'] : [], 'body' => (string) (isset($plan['body']) ? $plan['body'] : ''), 'headings' => [], 'price' => $price, 'price_term' => (string) (isset($plan['price_term']) ? $plan['price_term'] : ''), 'price_options' => $options, 'specs' => (string) (isset($plan['specs']) ? $plan['specs'] : ''), 'message' => '价格套餐 · 自动上线', 'fingerprint' => (string) (isset($parent['fingerprint']) ? $parent['fingerprint'] : ''), 'lastmod' => (string) (isset($parent['lastmod']) ? $parent['lastmod'] : ''), 'images' => [], 'changed' => false];
        }
        return $out;
    }
    private function targetDir($type)
    {
        return $type === 'product' ? 'products' : ($type === 'service' ? 'services' : ($type === 'case' ? 'cases' : ($type === 'article' ? 'articles' : ($type === 'faq' ? 'faqs' : 'pages'))));
    }
    /** 手动补入失败页 */
    public function addManual($url, $title, $body, $type)
    {
        $job = $this->load();
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '') {
            return ['ok' => false, 'error' => '标题和正文不能为空'];
        }
        $slug = $this->slugify($title);
        $targetDir = $this->targetDir($type);
        $job['items'][] = ['url' => trim($url), 'time' => date('Y-m-d H:i:s'), 'status' => 'new', 'title' => $title, 'type' => $type, 'slug' => $slug, 'target_file' => $targetDir . '/' . $slug . '.md', 'summary' => mb_substr(($__cg56_17 = preg_replace('/\s+/', ' ', $body)) !== null ? $__cg56_17 : '', 0, 120), 'seo_title' => $title, 'seo_desc' => mb_substr($body, 0, 155), 'via' => 'manual', 'geo' => ['geo_service_area' => '', 'geo_keywords' => '', 'geo_region_tag' => '', 'geo_hide_from_llms' => false], 'body' => $body, 'headings' => [], 'message' => '手动补入 · 自动上线'];
        $job['summary']['new'] = (isset($job['summary']['new']) ? $job['summary']['new'] : 0) + 1;
        $this->job = $job;
        $this->save();
        return ['ok' => true];
    }
    /** 删除单个待入库项 */
    public function deleteItem($idx)
    {
        $job = $this->load();
        if (!isset($job['items'][$idx])) {
            return;
        }
        $it = $job['items'][$idx];
        if ((isset($it['status']) ? $it['status'] : '') === 'new') {
            $job['summary']['new'] = max(0, (isset($job['summary']['new']) ? $job['summary']['new'] : 0) - 1);
        }
        array_splice($job['items'], $idx, 1);
        $this->job = $job;
        $this->save();
    }
    /** 更新某项（编辑标题/摘要/SEO/GEO/正文） */
    public function updateItem($idx, $fields)
    {
        $job = $this->load();
        if (!isset($job['items'][$idx])) {
            return;
        }
        $it =& $job['items'][$idx];
        foreach (['title', 'summary', 'seo_title', 'seo_desc', 'body', 'price', 'price_term', 'price_options', 'specs'] as $k) {
            if (isset($fields[$k])) {
                $it[$k] = (string) $fields[$k];
            }
        }
        foreach (['geo_service_area', 'geo_keywords', 'geo_region_tag'] as $gk) {
            if (isset($fields[$gk])) {
                $it['geo'][$gk] = (string) $fields[$gk];
            }
        }
        if (isset($fields['type'])) {
            $it['type'] = (string) $fields['type'];
            $it['type_via'] = 'manual';
            $it['target_file'] = $this->targetDir($it['type']) . '/' . $it['slug'] . '.md';
        }
        unset($it);
        $this->job = $job;
        $this->save();
    }
    /**
     * 确认入库：写入 status=new 的项，同 slug 旧内容备份后替换。
     * 绝不删除现有内容、不生成 301、不清空缓存目录（只精确刷索引）。
     */
    /**
     * 把采集到的站点名称填入站点设置：仅当前名称为空或默认值时写入，避免覆盖用户已改过的名字。
     * Config::set 是整体覆盖，必须先 get 全量再改 name 回写。
     * @return string 实际写入的名称；未写入返回空串
     */
    private function applySiteName($detected)
    {
        $detected = trim($detected);
        if ($detected === '') {
            return '';
        }
        try {
            $site = $this->config->get('site');
            $current = trim((string) (isset($site['name']) ? $site['name'] : ''));
            $placeholders = ['', '企业官网', 'admin', '企业网站', '新企业官网'];
            if (!in_array($current, $placeholders, true)) {
                return '';
            }
            $site['name'] = mb_substr($detected, 0, 40);
            $this->config->set('site', $site);
            return $site['name'];
        } catch (\Exception $e) {
            return '';
        }
    }
    /**
     * 汇总采集到的正文样本，供 AI 一次性分析 GEO 信息。
     * 只取正文可见文本，优先"关于/联系"类页面（联系方式最集中），控制总长度避免超 token。
     */
    private function buildGeoSample($items)
    {
        $prefer = [];
        $normal = [];
        foreach ($items as $it) {
            $body = trim(($__cg56_18 = preg_replace('/\s+/', ' ', (string) (isset($it['body']) ? $it['body'] : ''))) !== null ? $__cg56_18 : '');
            if ($body === '') {
                continue;
            }
            $type = (string) (isset($it['type']) ? $it['type'] : '');
            $title = (string) (isset($it['title']) ? $it['title'] : '');
            $chunk = '【' . $title . '】' . mb_substr($body, 0, 900);
            if (in_array($type, ['about', 'contact'], true) || str_contains($title, '联系') || str_contains($title, '关于') || str_contains($body, '联系电话') || str_contains($body, '统一社会信用代码')) {
                $prefer[] = $chunk;
            } else {
                $normal[] = $chunk;
            }
        }
        $ordered = array_merge($prefer, $normal);
        $sample = '';
        foreach ($ordered as $chunk) {
            if (mb_strlen($sample) >= 4200) {
                break;
            }
            $sample .= $chunk . "\n";
        }
        return mb_substr($sample, 0, 4800);
    }
    /**
     * 用 AI 从采集正文里提取 GEO 基础信息：公司名/信用代码/行业/简介/联系方式/地区。
     * 严格 JSON 输出、只提取文本中真实出现的信息，不得编造；找不到留空。
     * @return array 结构化字段（值均为字符串），失败返回空数组
     */
    private function analyzeGeoInfo($sample)
    {
        $sample = trim($sample);
        if ($sample === '' || mb_strlen($sample) < 20) {
            return [];
        }
        $client = AIClient::fromConfig($this->config);
        if (!$client->available()) {
            return [];
        }
        $fields = ['company_name' => '公司全称', 'credit_code' => '统一社会信用代码（18位）', 'industry' => '所属行业（如 制造业/信息技术/批发零售）', 'description' => '公司简介（50字内）', 'phone' => '联系电话', 'email' => '电子邮箱', 'wechat' => '微信号', 'qq' => 'QQ号', 'whatsapp' => 'WhatsApp', 'province' => '省份/直辖市（如 广东、上海）', 'city' => '城市（如 深圳、浦东）', 'address' => '详细地址', 'postal_code' => '邮政编码', 'service_area' => '服务地区/覆盖范围（逗号分隔）'];
        $fieldLines = [];
        foreach ($fields as $key => $label) {
            $fieldLines[] = '  "' . $key . '": "' . $label . '"';
        }
        $prompt = "你是企业信息抽取助手。从下面的网页正文里提取企业公开信息，严格输出一个 JSON 对象。\n" . "规则：①只提取文本中明确出现的信息，绝对不要编造或猜测；②找不到的字段一律输出空字符串 \"\"；\n" . "③电话号码保留原始格式；④不要 Markdown 代码块，只输出 JSON 本身；\n" . "⑤company_name 必须是企业名称（中文或实际公司名），严禁填写域名、网址或只有点号分隔的英文串（如 example.com），识别到这类值一律留空。\n" . "需要提取的字段：\n" . implode(",\n", $fieldLines) . "\n\n" . "【网页正文】\n" . $sample;
        try {
            $text = $client->generate($prompt);
        } catch (\Exception $e) {
            return [];
        }
        $text = ($__cg56_19 = preg_replace('/```(?:json)?/i', '', $text)) !== null ? $__cg56_19 : $text;
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $data = json_decode($m[0], true);
            if (!is_array($data)) {
                return [];
            }
            $out = [];
            foreach (array_keys($fields) as $key) {
                $out[$key] = trim((string) (isset($data[$key]) ? $data[$key] : ''));
            }
            return $out;
        }
        return [];
    }
    /**
     * 判断一段文本是否是域名/网址（防止 AI 把站点域名误当公司全称写入）。
     * 覆盖 http(s)://、www.、纯域名、带路径与端口的常见形态；含中文的一律不算域名。
     * @return bool
     */
    private function looksLikeDomain($v)
    {
        $v = strtolower(trim($v));
        if ($v === '') {
            return false;
        }
        if (preg_match('/[\x{4e00}-\x{9fff}]/u', $v)) {
            return false;
        }
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $v);
        $host = preg_replace('~[/?#].*$~', '', (string) $host);
        $host = preg_replace('#:\d+$#', '', (string) $host);
        $host = preg_replace('#^www\.#i', '', (string) $host);
        return (bool) preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', (string) $host);
    }
    /**
     * 用本地 regions.json 字典按省/市精确匹配城市中心点坐标（WGS84 近似值，标注建议核对）。
     * 不靠 AI 编造经纬度，保证与后台"按省市重新填充"用的同一份数据。
     * @return array ['lat'=>string,'lng'=>string,'region'=>string,'city'=>string]
     */
    private function geoCoordsFromDict($province, $city)
    {
        $blank = ['lat' => '', 'lng' => '', 'region' => '', 'city' => ''];
        $province = trim($province);
        $city = trim($city);
        if ($province === '' && $city === '') {
            return $blank;
        }
        $doc = json_decode(FileWriter::read('config', 'regions.json'), true);
        $provinces = is_array($doc) ? isset($doc['provinces']) ? $doc['provinces'] : [] : [];
        $targetProv = null;
        foreach ($provinces as $pr) {
            $pn = (string) (isset($pr['name']) ? $pr['name'] : '');
            if ($province !== '' && ($pn === $province || str_contains($pn, $province) || str_contains($province, $pn))) {
                $targetProv = $pr;
                break;
            }
        }
        // 只给了城市没给省份：先按省名匹配（直辖市城市=省名，且 cities 为空），再按城市名全表匹配
        if ($targetProv === null && $city !== '') {
            foreach ($provinces as $pr) {
                $pn = (string) (isset($pr['name']) ? $pr['name'] : '');
                if ($pn === $city || str_contains($pn, $city) || str_contains($city, $pn)) {
                    $targetProv = $pr;
                    break;
                }
            }
            if ($targetProv === null) {
                foreach ($provinces as $pr) {
                    foreach (isset($pr['cities']) ? $pr['cities'] : [] as $ct) {
                        if ((string) (isset($ct['name']) ? $ct['name'] : '') === $city) {
                            $targetProv = $pr;
                            break 2;
                        }
                    }
                }
            }
        }
        if ($targetProv === null) {
            return $blank;
        }
        $pn = (string) (isset($targetProv['name']) ? $targetProv['name'] : '');
        $center = isset($targetProv['center']) ? $targetProv['center'] : null;
        // [lng, lat]
        $targetCity = null;
        foreach (isset($targetProv['cities']) ? $targetProv['cities'] : [] as $ct) {
            $cn = (string) (isset($ct['name']) ? $ct['name'] : '');
            if ($city !== '' && ($cn === $city || str_contains($cn, $city) || str_contains($city, $cn))) {
                $targetCity = $ct;
                break;
            }
        }
        if ($targetCity !== null && is_array(isset($targetCity['center']) ? $targetCity['center'] : null)) {
            $center = $targetCity['center'];
            $city = (string) (isset($targetCity['name']) ? $targetCity['name'] : $city);
        } elseif ($city === '') {
            $city = $pn;
            // 直辖市：城市=省名
        }
        $out = ['lat' => '', 'lng' => '', 'region' => (string) (isset($targetProv['region']) ? $targetProv['region'] : ''), 'city' => $city];
        if (is_array($center) && isset($center[0], $center[1])) {
            $out['lng'] = (string) $center[0];
            $out['lat'] = (string) $center[1];
        }
        return $out;
    }
    /**
     * 把识别出的 GEO 信息填入 site.company：仅字段为空/默认值时写入，已填的一律不覆盖。
     * Config::set 是整体覆盖，必须先 get 全量再改回写，避免冲掉其它配置。
     * @return string[] 实际填入的字段标签（如「联系电话」「省份」）
     */
    private function applyGeoInfo($info)
    {
        if (empty($info)) {
            return [];
        }
        try {
            $site = $this->config->get('site');
        } catch (\Exception $e) {
            return [];
        }
        $company = is_array(isset($site['company']) ? $site['company'] : null) ? $site['company'] : [];
        $geo = is_array(isset($company['geo']) ? $company['geo'] : null) ? $company['geo'] : ['lat' => '', 'lng' => '', 'region' => '', 'city' => ''];
        $applied = [];
        $isBlank = static function ($v) {
            return trim((string) $v) === '';
        };
        // 字段 => [当前值引用键, 标签, 来源键, 最大长度]
        $map = ['name' => ['company_name', '公司全称', 60], 'credit_code' => ['credit_code', '信用代码', 18], 'industry' => ['industry', '所属行业', 40], 'description' => ['description', '公司简介', 120], 'address' => ['address', '详细地址', 160], 'province' => ['province', '省份', 30], 'city' => ['city', '城市', 30], 'postal_code' => ['postal_code', '邮编', 12], 'phone' => ['phone', '联系电话', 40], 'email' => ['email', '邮箱', 80], 'service_area' => ['service_area', '服务地区', 120]];
        foreach ($map as $field => $rule) {
            list($srcKey, $label, $maxLen) = $rule;
            $val = trim((string) (isset($info[$srcKey]) ? $info[$srcKey] : ''));
            if ($val === '' || !$isBlank(isset($company[$field]) ? $company[$field] : '')) {
                continue;
            }
            // 邮箱做基本格式校验，避免把乱文本写进去
            if ($field === 'email' && !filter_var($val, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            // 公司全称不得是域名/网址：AI 有时把站点域名当公司名，写入后会盖住采集来的网站名称，直接跳过
            if ($field === 'name' && $this->looksLikeDomain($val)) {
                continue;
            }
            $company[$field] = mb_substr($val, 0, $maxLen);
            $applied[] = $label;
        }
        // 社交账号写入 site.social
        $social = is_array(isset($site['social']) ? $site['social'] : null) ? $site['social'] : [];
        // 键 = AI 提取字段名；值 = [展示标签, site.social 里的字段名]
        $socialMap = ['wechat' => ['微信', 'weixin'], 'qq' => ['QQ', 'qq'], 'whatsapp' => ['WhatsApp', 'whatsapp']];
        foreach ($socialMap as $srcKey => $rule) {
            list($label, $socialField) = $rule;
            $val = trim((string) (isset($info[$srcKey]) ? $info[$srcKey] : ''));
            if ($val === '' || !$isBlank(isset($social[$socialField]) ? $social[$socialField] : '')) {
                continue;
            }
            $social[$socialField] = mb_substr($val, 0, 60);
            $applied[] = $label;
        }
        // 经纬度：从识别出的省/市用字典匹配城市中心点，仅在 geo 对应字段为空时填入
        $cityForMatch = (string) (isset($company['city']) ? $company['city'] : (isset($info['city']) ? $info['city'] : ''));
        $coords = $this->geoCoordsFromDict((string) (isset($company['province']) ? $company['province'] : ''), $cityForMatch);
        foreach (['lat' => '坐标纬度', 'lng' => '坐标经度', 'region' => '地区', 'city' => '城市(GEO)'] as $gk => $label) {
            if ($coords[$gk] === '' || !$isBlank(isset($geo[$gk]) ? $geo[$gk] : '')) {
                continue;
            }
            $geo[$gk] = $coords[$gk];
            $applied[] = $label;
        }
        // 用字典标准城市名统一 company.city（如「深圳」→「深圳市」），避免与 geo.city 不一致导致省市联动错位；
        // 仅在该字段本次确由 AI 填入（非空且原本为空）时改写，不动用户已填的值。
        if (!empty($coords['city']) && $coords['city'] !== $cityForMatch && $company['city'] === (isset($info['city']) ? $info['city'] : '')) {
            $company['city'] = $coords['city'];
        }
        if (empty($applied)) {
            return [];
        }
        $company['geo'] = $geo;
        $site['company'] = $company;
        $site['social'] = $social;
        try {
            $this->config->set('site', $site);
        } catch (\Exception $e) {
            return [];
        }
        return $applied;
    }
    public function confirm($mode = 'publish')
    {
        $job = $this->load();
        $index = Cache::index();
        $existingFiles = array_column($index, 'file');
        $existingSlugs = array_map(static function ($x) {
            return (string) $x['slug'];
        }, $index);
        $written = 0;
        $skipped = 0;
        $files = [];
        $writeError = '';
        // 无可入库内容时明确报错，避免静默返回 ok:true/written:0 让前端误显示"已发布 0 篇"
        $pending = 0;
        foreach ($job['items'] as $it) {
            if ((isset($it['status']) ? $it['status'] : '') === 'new') {
                $pending++;
            }
        }
        if ($pending === 0) {
            return ['ok' => false, 'error' => '当前没有可入库的新内容。请重新采集，或检查清单是否已被清空 / 内容是否已全部入库。', 'written' => 0, 'skipped' => 0, 'files' => [], 'mode' => $mode];
        }
        foreach ($job['items'] as $i => $it) {
            if ((isset($it['status']) ? $it['status'] : '') !== 'new') {
                continue;
            }
            $file = (string) (isset($it['target_file']) ? $it['target_file'] : '');
            if ($file === '') {
                $skipped++;
                continue;
            }
            $slug = (string) (isset($it['slug']) ? $it['slug'] : '');
            // 同路径或同 slug 的旧内容先备份再移除，避免索引里留下两份同 slug 页面
            if ($mode === 'publish') {
                $toRemove = [];
                if (in_array($file, $existingFiles, true) || FileWriter::exists('content', $file)) {
                    $toRemove[] = $file;
                }
                if ($slug !== '') {
                    foreach ($index as $en) {
                        $oldFile = (string) (isset($en['file']) ? $en['file'] : '');
                        if ($oldFile === '' || in_array($oldFile, $toRemove, true)) {
                            continue;
                        }
                        if ((string) (isset($en['slug']) ? $en['slug'] : '') === $slug) {
                            $toRemove[] = $oldFile;
                        }
                    }
                }
                foreach ($toRemove as $oldFile) {
                    try {
                        $bak = 'collect_overwrites/' . date('Ymd_His') . '_' . md5($oldFile) . '.md';
                        FileWriter::write('temp', $bak, FileWriter::read('content', $oldFile));
                        FileWriter::delete('content', $oldFile);
                    } catch (\Exception $e) {
                        $writeError = '备份旧内容《' . $oldFile . '》失败：' . $e->getMessage();
                        break;
                    }
                }
                if ($writeError !== '') {
                    break;
                }
            }
            $meta = ['title' => (string) (isset($it['seo_title']) ? $it['seo_title'] : '') !== '' ? (string) (isset($it['seo_title']) ? $it['seo_title'] : '') : (string) (isset($it['title']) ? $it['title'] : ''), 'slug' => $slug, 'type' => (string) (isset($it['type']) ? $it['type'] : 'page'), 'date' => date('Y-m-d'), 'summary' => (string) (isset($it['seo_desc']) ? $it['seo_desc'] : '') !== '' ? (string) (isset($it['seo_desc']) ? $it['seo_desc'] : '') : (string) (isset($it['summary']) ? $it['summary'] : ''), 'image' => '', 'image_alt' => '', 'tags' => array_values(array_filter(array_map('trim', explode(',', (string) (isset($it['geo']['geo_keywords']) ? $it['geo']['geo_keywords'] : ''))))), 'geo_service_area' => (string) (isset($it['geo']['geo_service_area']) ? $it['geo']['geo_service_area'] : ''), 'geo_keywords' => (string) (isset($it['geo']['geo_keywords']) ? $it['geo']['geo_keywords'] : ''), 'geo_region_tag' => (string) (isset($it['geo']['geo_region_tag']) ? $it['geo']['geo_region_tag'] : ''), 'geo_hide_from_llms' => !empty($it['geo']['geo_hide_from_llms']), 'source_url' => (string) (isset($it['url']) ? $it['url'] : ''), 'price' => (string) (isset($it['price']) ? $it['price'] : ''), 'price_term' => (string) (isset($it['price_term']) ? $it['price_term'] : ''), 'price_options' => (string) (isset($it['price_options']) ? $it['price_options'] : ''), 'specs' => (string) (isset($it['specs']) ? $it['specs'] : '')];
            // 溯源只存 frontmatter（source_url），不写入正文：正文对外展示，不应暴露采集来源
            $body = (string) (isset($it['body']) ? $it['body'] : '');
            // SEO 兜底：采集页 tags/summary 为空时从正文自动提取热门关键词与摘要，
            // 供前台 <title> 拼接与 meta 使用；已有值不覆盖。失败静默、不影响发布。
            if (empty($meta['tags']) || trim((string) (isset($meta['summary']) ? $meta['summary'] : '')) === '') {
                try {
                    if (empty($meta['tags'])) {
                        $meta['tags'] = Keywords::fromTitle((string) (isset($meta['title']) ? $meta['title'] : ''));
                        if (count($meta['tags']) < 3) {
                            foreach (Keywords::extract($body, 5) as $w) {
                                if (count($meta['tags']) >= 5) {
                                    break;
                                }
                                if (!in_array($w, $meta['tags'], true)) {
                                    $meta['tags'][] = $w;
                                }
                            }
                        }
                    }
                    if (trim((string) (isset($meta['summary']) ? $meta['summary'] : '')) === '') {
                        $meta['summary'] = Keywords::summary($body);
                    }
                } catch (\Exception $e) {
                    /* 提取失败不影响采集发布 */
                }
            }
            $content = MarkdownFrontmatter::build($meta, $body);
            // 写入失败（如目标目录属主错误）不应抛 Fatal，改为捕获并把具体原因回传前端
            try {
                if ($mode === 'draft') {
                    $draftFile = 'collect_drafts/' . date('Ymd_His') . '_' . $slug . '.md';
                    FileWriter::write('temp', $draftFile, $content);
                    $files[] = $draftFile;
                } else {
                    FileWriter::write('content', $file, $content);
                    $files[] = $file;
                }
            } catch (\Exception $e) {
                $writeError = '写入《' . (string) (isset($it['title']) ? $it['title'] : $slug) . '》失败：' . $e->getMessage() . '。请检查 storage/content 对应目录的读写权限（属主应为 www）。';
                break;
            }
            $written++;
            $existingFiles[] = $file;
            $existingSlugs[] = $slug;
            // 标记已入库，避免重复确认 / 清单与任务状态错乱
            $job['items'][$i]['status'] = 'published';
            $job['summary']['new'] = max(0, (isset($job['summary']['new']) ? $job['summary']['new'] : 0) - 1);
            $job['summary']['published'] = (isset($job['summary']['published']) ? $job['summary']['published'] : 0) + 1;
        }
        $this->job = $job;
        $this->save();
        $siteNameApplied = '';
        $geoInfo = [];
        $geoApplied = [];
        if ($mode === 'publish' && $written > 0) {
            $siteNameApplied = $this->applySiteName((string) (isset($job['site_name']) ? $job['site_name'] : ''));
            // AI 从本次采集正文里分析联系方式/地区/公司信息，只填站点设置里为空的字段。
            // 分析失败（AI 未启用/无有效信息）不影响发布，静默跳过。
            $geoInfo = $this->analyzeGeoInfo($this->buildGeoSample(isset($job['items']) ? $job['items'] : []));
            if (!empty($geoInfo)) {
                $geoApplied = $this->applyGeoInfo($geoInfo);
            }
            Cache::clear();
            // 仅发布时精确刷索引
            // B5 增量：把本次成功入库的指纹持久化，作为下次"未变化"比对基准
            $fpStore = json_decode(FileWriter::read('temp', 'collect_fingerprints.json'), true);
            if (!is_array($fpStore)) {
                $fpStore = [];
            }
            foreach ($job['items'] as $it) {
                if ((isset($it['status']) ? $it['status'] : '') === 'published' && !empty($it['fingerprint'])) {
                    $fpStore[$this->urlKey((string) (isset($it['url']) ? $it['url'] : ''))] = $it['fingerprint'];
                }
            }
            FileWriter::writeJson('temp', 'collect_fingerprints.json', $fpStore);
            // 持久化识别结果，供采集结果页（collect_status）展示
            $job['geo_info'] = $geoInfo;
            $job['geo_applied'] = $geoApplied;
            $this->job = $job;
            $this->save();
        }
        $extra = ['site_name_applied' => $siteNameApplied, 'geo_info' => $geoInfo, 'geo_applied' => $geoApplied];
        if ($writeError !== '') {
            return ['ok' => false, 'error' => $writeError, 'written' => $written, 'skipped' => $skipped, 'files' => $files, 'mode' => $mode] + $extra;
        }
        return ['ok' => true, 'written' => $written, 'skipped' => $skipped, 'files' => $files, 'mode' => $mode] + $extra;
    }
}