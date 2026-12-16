<?php
declare(strict_types=1);

namespace Mini;

/**
 * 前台唯一路由：path → Markdown 内容映射 + GEO 端点动态输出 + 模板渲染。
 * 无固定文件、无数据库；llms.txt / ai.txt / ai-context.json 由 config+content 实时生成。
 */
final class Router
{
    private Config $config;
    private array $site;
    private string $base;
    private array $index;
    private ?array $faqCache = null;
    private ?array $geoFaqCache = null;
    private ?AiIndex $aiIndex = null;

    public function __construct(Config $config)
    {
        $this->config = $config;
        $this->site = $config->get('site');
        $this->base = rtrim((string) ($this->site['base_url'] ?? ''), '/');
        $this->index = Cache::index();
    }

    public function dispatch(): void
    {
        $response = $this->handle(Env::requestPath(), Env::requestMethod());
        // B1：Env::send() 逐个发送响应头，但既有 Env::header() 在第一个头之后置
        // headersSent=true，导致后续头被静默跳过。为保证 Content-Type 不被覆盖且
        // Link 一定发出，此处在 send() 之前单独发 Link；CLI 静态导出不走 dispatch()，不受影响。
        if ($response->status === 200 && PHP_SAPI !== 'cli' && !headers_sent()) {
            $link = (string) ($response->headers['Link'] ?? '');
            if ($link !== '') { header('Link: ' . $link, true); }
        }
        $response->send();
    }

    /**
     * 路由处理：纯逻辑入口，返回 Response 对象而不直接输出。
     * 同一份路由逻辑可服务于 Web、CLI（静态导出）与内置服务器。
     */
    public function handle(string $path, string $method = 'GET'): Response
    {
        // 安全守卫：敏感路径 → 404（不依赖 web 服务器规则）
        if (Guard::isBlocked($path)) {
            return Response::html(
                '<!doctype html><meta charset="utf-8"><title>404</title><h1>404 Not Found</h1>',
                404
            );
        }

        // 301 重定向：旧站 URL → 新站 URL
        $redirect = Guard::redirectFor($path);
        if ($redirect !== null) {
            return Response::redirect($redirect, 301);
        }

        $path = $this->normalizePath($path);

        switch ($path) {
            case 'llms.txt':        return Response::text($this->llmsTxt(), 'text/plain');
            case 'ai.txt':          return Response::text($this->aiTxt(), 'text/plain');
            case 'ai-context.json': return Response::json($this->aiContext());
            case 'sitemap.xml':     return Response::text($this->sitemapXml(), 'application/xml');
            case 'sitemap-index.xml': return Response::text($this->sitemapIndexXml(), 'application/xml');
            case 'robots.txt':      return Response::text($this->robotsTxt(), 'text/plain');
            case 'rss.xml':         return Response::text($this->rssXml(), 'application/rss+xml');
        }

        $view = $this->resolve($path);
        $resp = $this->renderResponse($view);
        // B1：正常 200 HTML 页面追加机器可读资源发现头；404 / 302 / 端点自身不追加
        if ($resp->status === 200 && (bool) Rules::get('ai_index.link_headers', true)) {
            $link = $this->ai()->linkHeader();
            if ($link !== '') { $resp = $resp->withHeader('Link', $link); }
        }
        return $resp;
    }

    /**
     * 路径归一化：去掉 base_url 前缀与首尾斜杠；/index.php 视为首页。
     */
    private function normalizePath(string $path): string
    {
        $path = rawurldecode($path);
        if ($this->base !== '' && strpos($path, $this->base) === 0) {
            $path = substr($path, strlen($this->base));
        }
        $path = trim($path, '/');
        if ($path === 'index.php') {
            $path = '';
        }
        return $path;
    }

    // ---------- 路由解析 ----------
    private function resolve(string $path): array
    {
        if ($path === '') {
            return $this->homeView();
        }
        if ($path === 'contact') {
            $doc = $this->byFile('contact.md');
            return $this->docView($doc ?? $this->notFound(), 'contact', 'contact');
        }
        // FAQ 独立路由：带锚点的问答页（结构化数据见 jsonLd / llmsTxt / aiContext）
        if ($path === 'faq') {
            $doc = $this->byFile('faq.md');
            if ($doc) { return $this->docView($doc, 'page', 'faq'); }
        }

        $listMap = ['products' => 'product', 'services' => 'service', 'cases' => 'case', 'articles' => 'article'];
        if (isset($listMap[$path])) {
            return $this->listView($listMap[$path], $path);
        }

        if (preg_match('#^(page|product|service|case|article)/([^/]+)$#', $path, $m)) {
            $doc = $this->bySlug($m[2], $m[1]);
            if ($doc) {
                return $this->docView($doc, ($m[1] === 'page' ? 'page' : 'page'), $path);
            }
        }

        return $this->notFound();
    }

    private function homeView(): array
    {
        $home = $this->byFile('home.md') ?? $this->docFromArray([], '');
        $about = $this->byFile('about.md');
        $faqDoc = $this->byFile('faq.md');
        $agg = [
            'hero_title'    => $home['meta']['title'] ?: ($this->site['name'] ?? '企业官网'),
            'hero_subtitle' => $home['meta']['summary'] ?? '',
            'hero_html'     => $home['html'] ?? '',
            'about'         => $about,
            'products'      => $this->byType('product', 6),
            'services'      => $this->byType('service', 6),
            'cases'         => $this->byType('case', 3),
            'faq'           => $this->parseFaq($faqDoc['body'] ?? ''),
        ];
        $view = $this->docView($home, 'home', '');
        $view['agg'] = $agg;
        return $view;
    }

    private function listView(string $type, string $path): array
    {
        $titles = Breadcrumb::TITLES;
        $doc = $this->docFromArray([
            'title' => $titles[$type] ?? '列表',
            'type'  => $type,
        ], $path);
        $view = $this->docView($doc, 'list', $path);
        $view['items'] = $this->byType($type, 100);
        $view['list_type'] = $type;
        return $view;
    }

    private function docView(array $doc, string $template, string $path): array
    {
        $meta = $doc['meta'];
        $co = $this->site['company'] ?? [];
        $geo = $co['geo'] ?? [];
        // SEO：采集来的标题常以域名开头（如「sumly.net 互联网解决方案服务商」），
        // <title> 与关键词中都不应出现域名，统一剔除后再拼接。
        $rawTitle = $meta['title'] !== '' ? $meta['title'] : ($this->site['name'] ?? '首页');
        $pageTitle = Keywords::removeDomains((string) $rawTitle);
        if ($pageTitle === '') { $pageTitle = site_display_name($this->site, '首页'); }
        $desc = $meta['summary'] !== '' ? $meta['summary'] : (string) ($co['description'] ?? '');
        $siteName = site_display_name($this->site, '');

        // --- SEO 自动兜底：存量页面 tags/summary 为空时从正文提取，无需重新采集 ---
        $autoExcerpt = (bool) Rules::get('seo.auto_excerpt', true);
        $bodyText = (string) ($doc['body'] ?? '');
        if ($autoExcerpt && trim($desc) === '' && $bodyText !== '') {
            try { $desc = Keywords::summary($bodyText); } catch (\Throwable $e) { /* 静默 */ }
        }
        $kwList = array_values(array_filter(array_map('trim', (array) ($meta['tags'] ?? [])), 'strlen'));
        // 关键词里也不允许出现域名（存量 tags 可能带域名）
        $kwList = array_values(array_filter(array_map(static function ($w) {
            $c = Keywords::removeDomains((string) $w);
            return $c === '' ? null : $c;
        }, $kwList)));
        if ($autoExcerpt && !$kwList) {
            try {
                // 标题切分词优先（先剔除域名，避免把 sumly.net 当关键词），正文词频补充
                $kwList = Keywords::fromTitle((string) ($pageTitle !== '' ? $pageTitle : ($meta['title'] ?? '')), 5);
                $kwList = array_values(array_filter(array_map(static function ($w) {
                    $c = Keywords::removeDomains((string) $w);
                    return $c === '' ? null : $c;
                }, $kwList)));
                if (count($kwList) < 3 && $bodyText !== '') {
                    $more = Keywords::extract($bodyText, (int) Rules::get('seo.title_keywords_max', 3));
                    foreach ($more as $w) {
                        if (count($kwList) >= 3) { break; }
                        if (!in_array($w, $kwList, true)) { $kwList[] = $w; }
                    }
                }
            } catch (\Throwable $e) { /* 静默 */ }
        }

        // --- 标题：<title> = 页面标题 - 热门关键词 - 站点名（关键词可关闭或调数量）---
        $titleParts = [$pageTitle];
        if ((bool) Rules::get('seo.title_keywords', true) && $kwList) {
            $kMax = max(1, min(5, (int) Rules::get('seo.title_keywords_max', 3)));
            $titleParts[] = implode(',', array_slice($kwList, 0, $kMax));
        }
        if ($siteName !== '') { $titleParts[] = $siteName; }
        $pageTitleFull = implode(' - ', array_filter($titleParts, static fn($p) => trim((string) $p) !== ''));

        // 面包屑：路径拆分 → 逐层真实标题；首页与 404 不输出结构化数据
        $trail = Breadcrumb::build($path, $doc, $this->index);
        Breadcrumb::setCurrent($trail);
        $isNotFound = $path === '404' || !empty($doc['_is_404']);
        $breadcrumbJsonLd = ($path === '' || $isNotFound)
            ? ''
            : Breadcrumb::jsonLd($trail, fn(string $p): string => $this->absoluteUrl($p));

        return [
            'template'        => $template,
            'current'         => $path,
            'page'            => $doc,
            'page_title'      => $pageTitle,
            'page_title_full' => $pageTitleFull,
            'page_description'=> $desc,
            'page_keywords'   => $this->keywords($doc, $meta, $kwList),
            'canonical_url'   => $this->absoluteUrl($path),
            'og_url'          => $this->absoluteUrl($path),
            'json_ld'         => $this->jsonLd($template, $doc, $path),
            'geo_region_tag'  => (string) ($meta['geo_region_tag'] ?? ''),
            'show_llms_footer'=> (bool) ($this->site['flags']['show_llms_footer'] ?? true),
            'geo_region'      => (string) ($geo['region'] ?? ''),
            'geo_city'        => (string) ($geo['city'] ?? ''),
            'geo_lat'         => (string) ($geo['lat'] ?? ''),
            'geo_lng'         => (string) ($geo['lng'] ?? ''),
            'base_url'        => $this->base,
            'site_name'       => (string) ($this->site['name'] ?? '企业官网'),
            'site_url'        => $this->siteOrigin(),
            'geo_stats'       => $this->geoStats(),
            // FAQ 结构化数据：仅 faq 页注入解析项；head.php 全站可输出 FAQPage JSON-LD
            'faq_items'       => $path === 'faq' ? $this->faqItems() : [],
            'faq_json_ld'     => $this->faqJsonLd(),
            // 行业 GEO 问答库：独立区块，追加到 faq 页（不覆盖 faq.md 原有问答）
            'geo_faq_items'   => $path === 'faq' ? $this->geoFaqItems() : [],
            'geo_faq_enabled' => (bool) (GeoFaq::config($this->site)['enabled'] ?? true),
            // 面包屑结构化数据：BreadcrumbList JSON-LD + 层级数组（供模板渲染可见面包屑）
            'breadcrumb'         => $trail,
            'breadcrumb_json_ld' => $breadcrumbJsonLd,
            // 内链相关推荐：按 tags 匹配同标签页面（最多 5 条）；无标签/无匹配时为空数组，
            // 模板据此静默跳过，不输出空区块
            'related'            => InternalLink::relatedByTags($meta, $this->index),
            // B2 正文要点：从原文规则派生，不写回 Markdown；无依据时空数组，模板静默跳过
            'key_points'         => $this->ai()->pointsFor($path),
        ];
    }

    /**
     * GEO 知识库统计：从内容索引实时计算，供首页数据卡片展示。
     * 全部来自本地 Markdown 索引，零数据库、零外部依赖。
     */
    private function geoStats(): array
    {
        $counts = ['page'=>0,'product'=>0,'service'=>0,'case'=>0,'article'=>0,'faq'=>0,'home'=>0];
        $latest = 0;
        foreach ($this->index as $e) {
            $t = (string) ($e['type'] ?? 'page');
            if (isset($counts[$t])) { $counts[$t]++; }
            if (($e['mtime'] ?? 0) > $latest) { $latest = (int) $e['mtime']; }
        }
        // 知识页面 = 全部内容文件；核心实体 = 产品+服务+案例
        $knowledgePages = count($this->index);
        $entities = $counts['product'] + $counts['service'] + $counts['case'];
        return [
            'pages'    => $knowledgePages,
            'entities' => $entities,
            'articles' => $counts['article'],
            'products' => $counts['product'],
            'services' => $counts['service'],
            'cases'    => $counts['case'],
            'faqs'     => $counts['faq'],
            'updated'  => $latest > 0 ? date('Y-m-d', $latest) : date('Y-m-d'),
        ];
    }

    /** 站点来源（协议+主机），用于 canonical/og:absolute URL，随独立域名自适应 */
    private function siteOrigin(): string
    {
        return Env::origin();
    }

    /** 绝对 URL：站点来源 + base + path；无 host（CLI）时退化为相对路径 */
    private function absoluteUrl(string $path): string
    {
        $origin = $this->siteOrigin();
        return $origin !== '' ? rtrim($origin . $this->base, '/') . '/' . ltrim($path, '/') : $this->url($path);
    }

    /** 关键词：显式/自动提取 tags + 地区词 + 站点名 + 行业，供 meta keywords */
    private function keywords(array $doc, array $meta, array $fallbackTags = []): string
    {
        $parts = [];
        $tags = ($meta['tags'] ?? []) ?: $fallbackTags;
        foreach ((array) $tags as $t) {
            $t = Keywords::removeDomains(trim((string) $t));
            if ($t !== '') { $parts[] = $t; }
        }
        // GEO v1.1：页面级地区关键词并入 meta keywords
        if (!empty($meta['geo_keywords'])) {
            foreach (explode(',', (string) $meta['geo_keywords']) as $k) {
                if (trim($k) !== '') { $parts[] = trim($k); }
            }
        }
        $co = $this->site['company'] ?? [];
        $siteName = site_display_name($this->site, '');
        if ($siteName !== '') { $parts[] = $siteName; }
        if (!empty($co['industry'])) { $parts[] = (string) $co['industry']; }
        // 行业 GEO 问答：启用时把问答关键词并入 meta keywords（单一真源 site.json）
        foreach (explode(',', GeoFaq::keywords($this->site)) as $k) {
            if (trim($k) !== '') { $parts[] = trim($k); }
        }
        return implode(',', array_unique($parts));
    }

    private function notFound(): array
    {
        $doc = $this->docFromArray(['title' => '页面未找到', 'type' => 'page'], '404');
        $doc['html'] = '<p>您访问的页面不存在，请返回首页。</p>';
        // 标记 404 文档：被其他路由复用时（如 contact.md 缺失）同样不输出面包屑结构化数据
        $doc['_is_404'] = true;
        $view = $this->docView($doc, 'page', '404');
        // 状态码随 view 传递，最终由 Response 统一发出（CLI 下自动忽略）
        $view['_status'] = 404;
        return $view;
    }

    // ---------- 内容读取 ----------
    private function byFile(string $file): ?array
    {
        foreach ($this->index as $entry) {
            if ($entry['file'] === $file) {
                return $this->load($entry);
            }
        }
        return null;
    }

    private function bySlug(string $slug, string $type): ?array
    {
        foreach ($this->index as $entry) {
            if ($entry['slug'] === $slug && $entry['type'] === $type) {
                return $this->load($entry);
            }
        }
        return null;
    }

    private function byType(string $type, int $limit): array
    {
        $out = [];
        foreach ($this->index as $entry) {
            if ($entry['type'] !== $type) {
                continue;
            }
            $out[] = $this->load($entry);
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    private function load(array $entry): array
    {
        $raw = FileWriter::read('content', $entry['file']);
        $doc = MarkdownFrontmatter::parse($raw);
        $doc['meta']['slug'] = $entry['slug'];
        $doc['html'] = MarkdownFrontmatter::render($doc['body']);
        // 图片 SEO 增强：正文 <img> 自动补 Alt + <picture>（WebP 优先、原图兜底）
        // 只在渲染期增强，原始 Markdown 与原始图片文件均不受影响
        $doc['html'] = MediaOptimizer::enhanceHtml(
            $doc['html'],
            (string) ($doc['meta']['title'] ?? ''),
            $this->site
        );
        return $doc;
    }

    private function docFromArray(array $meta, string $path): array
    {
        $parsed = MarkdownFrontmatter::parse('');
        $parsed['meta'] = array_merge($parsed['meta'], $meta);
        if ($parsed['meta']['slug'] === '') {
            $parsed['meta']['slug'] = $path;
        }
        $parsed['html'] = '';
        return $parsed;
    }

    /**
     * FAQ 解析：同时兼容两种正文格式（统一输出 question/answer + q/a 双键）
     *   新格式：### 问题  紧跟正文（到下一个 ### 或文末）= 答案
     *   旧格式：Q: 问题 / A: 答案（历史 faq.md，向后兼容）
     */
    private function parseFaq(string $body): array
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $body));
        $faq = [];
        $q = null;
        $answerLines = [];
        $flush = function () use (&$faq, &$q, &$answerLines): void {
            if ($q === null) { return; }
            $a = trim(implode("\n", $answerLines));
            $faq[] = ['question' => $q, 'answer' => $a, 'q' => $q, 'a' => $a];
            $q = null;
            $answerLines = [];
        };
        foreach ($lines as $line) {
            $t = trim($line);
            if (preg_match('/^###\s+(.+)$/', $t, $m)) {          // 新格式：### 问题
                $flush();
                $q = trim($m[1]);
            } elseif (preg_match('/^Q[:：]\s*(.+)$/', $t, $m)) {  // 旧格式：Q: 问题
                $flush();
                $q = trim($m[1]);
            } elseif (preg_match('/^A[:：]\s*(.+)$/', $t, $m)) {  // 旧格式：A: 答案
                if ($q !== null) { $answerLines[] = trim($m[1]); }
            } elseif ($q !== null && $t !== '') {                 // 答案正文（可能多行）
                $answerLines[] = $t;
            }
        }
        $flush();
        return $faq;
    }

    /** 统一的 FAQ 取数（带实例缓存），供页面渲染 / llms.txt / ai-context.json 共用 */
    private function faqItems(): array
    {
        if ($this->faqCache !== null) { return $this->faqCache; }
        $doc = $this->byFile('faq.md');
        return $this->faqCache = $doc ? $this->parseFaq($doc['body'] ?? '') : [];
    }

    /** 行业 GEO 问答库取数（带实例缓存），真源 site.json geo_faq.items */
    private function geoFaqItems(): array
    {
        if ($this->geoFaqCache !== null) { return $this->geoFaqCache; }
        return $this->geoFaqCache = GeoFaq::visibleItems($this->site);
    }

    /**
     * 合并两类问答：faq.md 原有问答（qN 锚点）+ 行业问答库（geo-qN 锚点）。
     * 两者并存不覆盖；_anchor 供 llms.txt / ai-context 生成锚点链接。
     */
    private function mergedFaq(): array
    {
        $out = [];
        foreach ($this->faqItems() as $i => $it) {
            $out[] = [
                'question' => $it['question'], 'answer' => $it['answer'],
                'anchor'   => 'q' . ($i + 1),
            ];
        }
        foreach ($this->geoFaqItems() as $i => $it) {
            $out[] = [
                'question' => $it['q'], 'answer' => $it['a'],
                'anchor'   => 'geo-q' . ($i + 1),
            ];
        }
        return $out;
    }

    /** FAQPage JSON-LD（有问答才返回），由 head.php 原样输出，模板零业务逻辑 */
    private function faqJsonLd(): string
    {
        $items = $this->mergedFaq();
        if (!$items) { return ''; }
        $entity = [];
        foreach ($items as $it) {
            $entity[] = [
                '@type' => 'Question',
                'name'  => $it['question'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $it['answer']],
            ];
        }
        return json_encode(['@context' => 'https://schema.org', '@type' => 'FAQPage',
            'mainEntity' => $entity], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '';
    }

    /** B1：AI 收录输出组件工厂。回调委托 Router 现有单真源方法，不复制 URL 逻辑。 */
    private function ai(): AiIndex
    {
        if ($this->aiIndex !== null) { return $this->aiIndex; }
        return $this->aiIndex = new AiIndex($this->site, $this->index, [
            'abs'        => function (string $p): string { return $this->absoluteUrl($p); },
            'entryPath'  => function (array $e): string { return $this->entryPath($e); },
            'x'          => function (string $v): string { return $this->x($v); },
            'home'       => function (): string { return $this->homeUrl(); },
            'url'        => function (string $p): string { return $this->url($p); },
            'org'        => function (): array { return $this->orgNode(); },
            'faq'        => function (): array { return $this->mergedFaq(); },
            'kb'         => function (): array { return $this->knowledgeForOutput(); },
            'areas'      => function (): array { return $this->serviceAreas($this->site['company'] ?? []); },
            'hours'      => function (): array { return BusinessHours::textLines($this->site); },
            'body'       => function (string $f): array { return MarkdownFrontmatter::parse(FileWriter::read('content', $f)); },
            'changefreq' => function (string $t): string { return $this->changefreq($t); },
            'priority'   => function (string $t): string { return $this->priority($t); },
        ]);
    }

    // ---------- GEO 输出（public 供后台预览复用，单一真源）----------
    public function llmsTxt(): string
    {
        return $this->ai()->llmsTxt();
    }

    public function aiTxt(): string
    {
        return $this->ai()->aiTxt();
    }

    public function aiContext(): string
    {
        return $this->ai()->aiContext();
    }

    /**
     * 企业知识库输出取数（带实例缓存）：只返回 approved 实体，按 Knowledge 类型顺序分组。
     * 每条含 type_label / name / fields / relations / facts（llms.txt 用），无数据返回空数组。
     * 单一真源复用 Knowledge::approvedAll()，前台输出与后台审核状态严格一致。
     */
    private array $kbCache = [];
    private bool $kbLoaded = false;

    private function knowledgeForOutput(): array
    {
        if ($this->kbLoaded) { return $this->kbCache; }
        $this->kbLoaded = true;
        $grouped = Knowledge::approvedAll();
        $out = [];
        foreach ($grouped as $type => $list) {
            if (!$list) { continue; }
            $label = Knowledge::typeMeta($type)['label'] ?? $type;
            $group = [];
            foreach ($list as $en) {
                if (!is_array($en)) { continue; }
                $fields = (isset($en['fields']) && is_array($en['fields'])) ? $en['fields'] : [];
                $facts = [];
                foreach ($fields as $k => $v) { $facts[] = $k . '=' . $v; }
                $group[] = [
                    'type_label' => $label,
                    'name' => (string) ($en['name'] ?? ''),
                    'fields' => $fields,
                    'relations' => (isset($en['relations']) && is_array($en['relations'])) ? $en['relations'] : [],
                    'facts' => implode('; ', $facts),
                ];
            }
            if ($group) { $out[$type] = $group; }
        }
        return $this->kbCache = $out;
    }

    // ---------- SEO 输出：sitemap / robots / RSS（全部基于内容索引实时生成）----------

    /** XML 文本转义（供 sitemap/RSS 复用） */
    private function x(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_XML1, 'UTF-8');
    }

    /** 站点地图：首页 + 列表页 + 全部可独立访问的内容页，lastmod 取文件修改时间 */
    public function sitemapXml(): string
    {
        return $this->ai()->sitemapXml();
    }

    /**
     * B7 Sitemap Index：站点地图索引，指向主 sitemap.xml。
     * 协议完整且面向未来分卷（页面增多时可拆为多个 sitemap-*.xml）；当前 Mini 规模单文件足够，
     * 索引仅作发现入口，不重复列出 URL，避免维护两份清单。
     */
    public function sitemapIndexXml(): string
    {
        return $this->ai()->sitemapIndexXml();
    }

    /** robots.txt：放行抓取、屏蔽后台与内部目录、声明 sitemap */
    public function robotsTxt(): string
    {
        return $this->ai()->robotsTxt();
    }

    /** RSS 2.0：全部文章（无文章时退化为全部内容页），供订阅与内容发现 */
    public function rssXml(): string
    {
        return $this->ai()->rssXml();
    }

    /** B2：全站内容重复与实体冲突检查（只读、零 AI 依赖，B3 后台诊断卡片复用） */
    public function consistency(): array
    {
        return $this->ai()->consistency();
    }

    /** B3：全站 AI 收录体检（只读、零 AI、零写盘、零网络） */
    public function aiHealth(): array
    {
        return $this->ai()->health();
    }

    /** 内容文件修改时间 → W3C 日期 */
    private function lastmod(string $file): string
    {
        $mtime = 0;
        foreach ($this->index as $entry) {
            if (($entry['file'] ?? '') === $file) { $mtime = (int) ($entry['mtime'] ?? 0); break; }
        }
        return $mtime > 0 ? date('Y-m-d', $mtime) : date('Y-m-d');
    }

    private function changefreq(string $type): string
    {
        return ['article' => 'weekly', 'case' => 'monthly', 'product' => 'monthly',
                'service' => 'monthly', 'faq' => 'monthly'][$type] ?? 'monthly';
    }

    private function priority(string $type): string
    {
        return ['page' => '0.8', 'product' => '0.8', 'service' => '0.8',
                'case' => '0.6', 'article' => '0.6', 'faq' => '0.5'][$type] ?? '0.5';
    }

    /** 服务地区归一化为数组：兼容旧版逗号字符串与新版数组 */
    private function serviceAreas(array $co): array
    {
        $raw = $co['service_area'] ?? [];
        if (is_array($raw)) { $areas = $raw; }
        else { $areas = explode(',', (string) $raw); }
        return array_values(array_filter(array_map('trim', $areas), 'strlen'));
    }

    /** 完整 Organization 节点（GEO v1.1）：地址扩展 / areaServed / hasOfferCatalog / geo，空值自动跳过 */
    private function orgNode(): array
    {
        $co = $this->site['company'] ?? [];
        $geo = $co['geo'] ?? [];
        $home = $this->homeUrl();
        $org = [
            '@type' => 'Organization',
            '@id'   => $home . '#organization',
            // 统一显示名：站点名优先，公司名是域名（AI 误填）时不作为组织名输出
            'name'  => site_display_name($this->site, ''),
        ];
        // 地址：仅在有实质内容时输出
        $addr = [];
        if (($co['address'] ?? '') !== '')      { $addr['streetAddress']   = $co['address']; }
        if (($co['city'] ?? '') !== '')         { $addr['addressLocality'] = $co['city']; }
        if (($co['province'] ?? '') !== '')     { $addr['addressRegion']   = $co['province']; }
        if (($co['postal_code'] ?? '') !== '')  { $addr['postalCode']      = $co['postal_code']; }
        if (($co['country'] ?? '') !== '')      { $addr['addressCountry']  = $co['country']; }
        if ($addr) { $org['address'] = ['@type' => 'PostalAddress'] + $addr; }
        if (($co['phone'] ?? '') !== '') { $org['telephone'] = $co['phone']; }
        if (($co['email'] ?? '') !== '') { $org['email'] = $co['email']; }
        if (($co['credit_code'] ?? '') !== '') { $org['identifier'] = $co['credit_code']; }
        $areas = $this->serviceAreas($co);
        if ($areas) { $org['areaServed'] = $areas; }
        if (($co['industry'] ?? '') !== '') {
            $org['hasOfferCatalog'] = ['@type' => 'OfferCatalog', 'name' => $co['industry']];
        }
        if (($geo['lat'] ?? '') !== '' && ($geo['lng'] ?? '') !== '') {
            $org['geo'] = ['@type' => 'GeoCoordinates',
                'latitude' => $geo['lat'], 'longitude' => $geo['lng']];
        }
        // 营业时间：未配置时静默跳过（不输出 openingHoursSpecification 键）
        $opening = BusinessHours::jsonLd($this->site);
        if ($opening) {
            $org['openingHoursSpecification'] = $opening;
        }
        return $org;
    }

    /** B2：页面级 JSON-LD 委托 AiIndex，与 ai-context.json 共用 schemaNode 单一真源 */
    private function jsonLd(string $template, array $doc, string $path): string
    {
        return $this->ai()->pageJsonLd($template, $doc, $path);
    }

    // ---------- 助手 ----------
    private function url(string $path): string
    {
        return $this->base . '/' . ltrim($path, '/');
    }

    private function homeUrl(): string
    {
        $origin = $this->siteOrigin();
        if ($origin !== '') {
            return rtrim($origin . $this->base, '/') . '/';
        }
        $b = $this->base;
        return $b === '' ? (($this->site['site_url'] ?? '') ?: '/') : ($b . '/');
    }

    /** 内容索引条目 → 站内路径（单一真源：InternalLink::pathFor，后台内链建议复用同一份） */
    private function entryPath(array $entry): string
    {
        return InternalLink::pathFor($entry);
    }

    /**
     * 模板渲染：输出缓冲捕获模板产物，包装成 Response 返回。
     * 不直接 echo，使同一份渲染逻辑可被 CLI 静态导出复用。
     */
    private function renderResponse(array $view): Response
    {
        $status = (int) ($view['_status'] ?? 200);
        unset($view['_status']);

        $tplDir = Loader::root() . '/templates/';
        $view['site'] = $this->site;
        $view['e'] = static function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
        $router = $this;
        $view['path'] = static function (string $p) use ($router): string { return $router->url($p); };
        extract($view, EXTR_SKIP);
        $body = $tplDir . ($view['template'] ?? 'page') . '.php';
        if (!is_file($body)) {
            $body = $tplDir . 'page.php';
        }

        ob_start();
        try {
            include $tplDir . 'layout.php';
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        $html = (string) ob_get_clean();

        return Response::html($html, $status);
    }
}
