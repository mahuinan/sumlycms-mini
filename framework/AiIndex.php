<?php

namespace Mini;

/**
 * 全站 AI 收录输出组件（B1）。
 *
 * 定位：把 7 个机器可读端点的输出逻辑集中到一个组件里，Router 只做委托，
 * 不在核心路由中堆积业务代码。纯规则、零 AI 依赖、零写盘，AI 关闭时行为不变。
 *
 * 约束：
 * - 不新增 frontmatter 字段、不写回 Markdown、不引入数据库或缓存服务；
 * - 所有绝对 URL 由 Router::absoluteUrl() 提供，所有站内路径由 InternalLink::pathFor() 提供；
 * - 所有派生值只在内存，空值静默跳过，不伪造字段；
 * - 基础排除统一在 visible()，各端点可在此基础上有自己的内容范围（如 RSS 限量）；
 * - PHP 8.0+ 兼容：不使用 8.1+ 语法。
 */
final class AiIndex
{
    private $site;
    private $index;
    /** @var array<string,callable> Router 提供的单真源回调 */
    private $fn;
    /** @var array<int,array<string,mixed>>|null 本次请求内的派生行缓存 */
    private $rows = null;
    private $maxMtime = null;
    /** 端点清单与说明（顺序即输出顺序） */
    const ENDPOINT_NOTES = ['llms.txt' => 'AI 内容索引（按类型分组，含摘要与更新时间）', 'ai.txt' => 'AI 使用、引用规范与全站内容索引', 'ai-context.json' => 'Schema.org 结构化上下文（@graph）', 'sitemap.xml' => '标准站点地图', 'sitemap-index.xml' => '站点地图索引', 'robots.txt' => '抓取访问规则声明', 'rss.xml' => '近期更新内容订阅'];
    /** 分组顺序（未列出的自定义类型追加在末尾） */
    const TYPE_ORDER = ['home', 'page', 'product', 'service', 'case', 'article', 'faq'];
    const TYPE_LABELS = ['home' => '首页', 'page' => '企业页面', 'product' => '产品', 'service' => '服务', 'case' => '案例', 'article' => '文章', 'faq' => '常见问题'];
    const SCHEMA_MAP = ['home' => 'WebSite', 'page' => 'WebPage', 'article' => 'Article', 'product' => 'Product', 'service' => 'Service', 'case' => 'Article', 'faq' => 'FAQPage'];
    /**
     * @param array $site  site.json 全量配置
     * @param array $index Cache::index() 条目
     * @param array $fn    Router 回调：abs / entryPath / x / home / url / org / faq / kb /
     *                     areas / hours / body / changefreq / priority
     */
    public function __construct($site, $index, $fn)
    {
        $this->site = $site;
        $this->index = $index;
        $this->fn = $fn;
    }
    /** 规则读取：rules.json 可覆盖，缺失时回退到 Rules::defaults() 或此处内置值 */
    private function cfg($key, $default = null)
    {
        $v = Rules::get('ai_index.' . $key, null);
        return $v === null ? $default : $v;
    }
    /** B2 内容理解规则读取：rules.json 可覆盖，缺失回内置默认（不追加 rules.json 也能工作） */
    private function ucfg($key, $default = null)
    {
        $v = Rules::get('ai_understand.' . $key, null);
        return $v === null ? $default : $v;
    }
    private function fn($name, ...$args)
    {
        return $this->fn[$name](...$args);
    }
    private function lang()
    {
        $lang = trim((string) $this->cfg('lang', ''));
        if ($lang !== '') {
            return $lang;
        }
        $lang = trim((string) (isset($this->site['default_lang']) ? $this->site['default_lang'] : ''));
        return $lang !== '' ? $lang : 'zh-CN';
    }
    private function labels()
    {
        $v = $this->cfg('type_labels', []);
        return is_array($v) && $v ? $v : self::TYPE_LABELS;
    }
    private function schemaMap()
    {
        $v = $this->cfg('schema_map', []);
        return is_array($v) && $v ? $v : self::SCHEMA_MAP;
    }
    /** 全站最新内容修改时间（sitemap-index / RSS / ai.txt 用；无内容才回退当前时间） */
    private function maxMtime()
    {
        if ($this->maxMtime !== null) {
            return $this->maxMtime;
        }
        $max = 0;
        foreach ($this->rows() as $r) {
            $max = max($max, (int) $r['mtime']);
        }
        return $this->maxMtime = $max > 0 ? $max : time();
    }
    /** 基础收录判定：唯一真源，7 端点与后续体检共用 */
    public function visible($entry)
    {
        if ((string) (isset($entry['status']) ? $entry['status'] : 'published') !== 'published') {
            return false;
        }
        if (!empty($entry['geo_hide_from_llms'])) {
            return false;
        }
        return true;
    }
    /** HTML 富文本 → 纯文本（正文实际是 HTML 片段） */
    private function plainText($html)
    {
        $t = strip_tags($html);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // 去掉正文里的裸 URL：截断摘要时不会留下半截链接（摘要仍全部来自原文）
        $t = (string) (($__cg56_1 = preg_replace('/https?:\/\/\S+/u', ' ', $t)) !== null ? $__cg56_1 : $t);
        $t = (string) (($__cg56_2 = preg_replace('/\s+/u', ' ', $t)) !== null ? $__cg56_2 : $t);
        return trim($t);
    }
    /** 截断不补写：只在原文基础上截，短内容不强制生成 */
    private function clip($text, $max)
    {
        if ($max <= 0 || mb_strlen($text) <= $max) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, $max)) . '…';
    }
    /** 各类型摘要重点：只从原文句子中选，不拼凑、不伪造 */
    const SUMMARY_FOCUS = ['home' => ['企业', '主营', '服务', '专注', '致力于', '提供'], 'page' => ['企业', '介绍', '资质', '优势', '团队', '成立'], 'product' => ['产品', '用途', '特点', '适用', '型号', '规格', '优势'], 'service' => ['服务', '范围', '内容', '流程', '对象', '提供'], 'case' => ['项目', '背景', '实施', '结果', '客户', '成效'], 'article' => ['本文', '核心', '观点', '分析', '趋势', '方法'], 'faq' => ['问题', '答案', '如何', '什么', '是否']];
    /** 正文要点：仅产品/服务/案例/文章/企业页生成，首页与 FAQ 不机械生成 */
    const POINT_FOCUS = ['page' => ['企业', '主营', '能力', '资质', '优势'], 'product' => ['用途', '特点', '适用', '规格', '优势', '型号'], 'service' => ['服务内容', '范围', '对象', '流程', '交付'], 'case' => ['背景', '实施', '结果', '成效', '客户'], 'article' => ['主题', '观点', '核心', '结论', '方法']];
    /** 句子切分：纯文本 → 有标点的句子，供摘要与要点共用 */
    private function sentences($text)
    {
        $parts = preg_split('/[。！？!?；;\n]+/u', $text) ? preg_split('/[。！？!?；;\n]+/u', $text) : [];
        return array_values(array_filter(array_map('trim', $parts), 'strlen'));
    }
    /** 按内容类型派生摘要：命中重点的句子优先，不足则回退正文开头；仍只在内存 */
    private function typeSummary($type, $text, $max)
    {
        if ($text === '') {
            return '';
        }
        $focus = array_key_exists($type, self::SUMMARY_FOCUS) && self::SUMMARY_FOCUS[$type] !== null ? self::SUMMARY_FOCUS[$type] : self::SUMMARY_FOCUS['page'];
        $hits = [];
        foreach ($this->sentences($text) as $sent) {
            foreach ($focus as $kw) {
                if (mb_strpos($sent, $kw) !== false) {
                    $hits[] = $sent;
                    break;
                }
            }
        }
        $picked = implode(' ', array_slice($hits, 0, 2));
        if (mb_strlen($picked) < 20) {
            $picked = $text;
        }
        return $this->clip($picked, $max);
    }
    /** 正文要点：每种类型最多 3 条，不足 2 条返回空（模板据此不输出区块） */
    private function keyPoints($type, $text)
    {
        $focus = array_key_exists($type, self::POINT_FOCUS) && self::POINT_FOCUS[$type] !== null ? self::POINT_FOCUS[$type] : [];
        if (!$focus || $text === '') {
            return [];
        }
        $out = [];
        foreach ($this->sentences($text) as $sent) {
            foreach ($focus as $kw) {
                if (mb_strpos($sent, $kw) !== false) {
                    $line = $this->clip($sent, (int) $this->ucfg('point_chars', 60));
                    if (mb_strlen($line) >= 8 && !in_array($line, $out, true)) {
                        $out[] = $line;
                    }
                    break;
                }
            }
            if (count($out) >= 3) {
                break;
            }
        }
        return count($out) >= 2 ? $out : [];
    }
    /** 内容来源识别：复用已有 source_url / source 字段，缺失不臆测，一律归为人工录入 */
    private function sourceType($meta)
    {
        if (trim((string) (isset($meta['source_url']) ? $meta['source_url'] : '')) !== '') {
            return 'collected';
        }
        $src = mb_strtolower(trim((string) (isset($meta['source']) ? $meta['source'] : '')));
        if (in_array($src, ['ai', 'ai_generated', 'ai生成', 'ai辅助'], true)) {
            return 'ai';
        }
        return 'manual';
    }
    private function keywords($entry, $max)
    {
        $out = [];
        foreach (['tags', 'geo_keywords'] as $k) {
            $v = isset($entry[$k]) ? $entry[$k] : [];
            if (is_string($v)) {
                $v = explode(',', $v);
            }
            foreach ((array) $v as $item) {
                $s = trim((string) $item);
                if ($s !== '' && !in_array($s, $out, true)) {
                    $out[] = $s;
                }
            }
        }
        $industry = trim((string) (isset($this->site['company']['industry']) ? $this->site['company']['industry'] : ''));
        if ($industry !== '' && !in_array($industry, $out, true)) {
            $out[] = $industry;
        }
        return array_slice($out, 0, max(1, $max));
    }
    /** 发布时间：只有 frontmatter 明确写了 date 才输出，不伪造 */
    private function published($meta)
    {
        $date = trim((string) (isset($meta['date']) ? $meta['date'] : ''));
        if ($date === '') {
            return '';
        }
        $tz = (string) Rules::get('site_profile.timezone', 'Asia/Shanghai');
        return (string) Rules::isoDate($date, $tz);
    }
    /**
     * 统一的派生行：一次读取正文，供所有端点复用，避免 7 端点重复 IO。
     * 摘要优先用已有 summary；为空且正文字数达标才从正文规则提取；短内容留空。
     */
    public function rows()
    {
        if ($this->rows !== null) {
            return $this->rows;
        }
        $rows = [];
        $seen = [];
        foreach ($this->index as $entry) {
            $one = $this->deriveOne($entry);
            if ($one === null || isset($seen[$one['url']])) {
                continue;
            }
            $seen[$one['url']] = true;
            $rows[] = $one;
        }
        usort($rows, static function ($a, $b) {
            return (($__sp56_a_3 = (int) $b['mtime']) === ($__sp56_b_4 = (int) $a['mtime']) ? 0 : ($__sp56_a_3 < $__sp56_b_4 ? -1 : 1)) ? ($__sp56_a_3 = (int) $b['mtime']) === ($__sp56_b_4 = (int) $a['mtime']) ? 0 : ($__sp56_a_3 < $__sp56_b_4 ? -1 : 1) : strcmp((string) $a['slug'], (string) $b['slug']);
        });
        return $this->rows = $rows;
    }
    /**
     * 单条派生（只读）：rows() 与按路径取数共用同一真源，
     * 避免 HTML 渲染时为拿一个页面的要点而读全站正文。
     */
    private function deriveOne($entry)
    {
        if (!$this->visible($entry)) {
            return null;
        }
        $path = (string) $this->fn('entryPath', $entry);
        $url = (string) $this->fn('abs', $path);
        if ($url === '') {
            return null;
        }
        $maxSummary = (int) $this->cfg('summary_max', 120);
        $minBody = (int) $this->cfg('summary_min_body', 40);
        $maxKw = (int) $this->cfg('keywords_max', 8);
        $schema = $this->schemaMap();
        $lang = $this->lang();
        $file = (string) (isset($entry['file']) ? $entry['file'] : '');
        $doc = $file !== '' ? (array) $this->fn('body', $file) : [];
        $meta = (array) (isset($doc['meta']) ? $doc['meta'] : []);
        $bodyText = $this->plainText((string) (isset($doc['body']) ? $doc['body'] : ''));
        $mtime = (int) (isset($entry['mtime']) ? $entry['mtime'] : 0);
        if ($mtime <= 0) {
            $mtime = time();
        }
        $type = (string) (isset($entry['type']) ? $entry['type'] : 'page');
        $summary = trim((string) (isset($entry['summary']) ? $entry['summary'] : ''));
        $auto = false;
        if ($summary === '' && mb_strlen($bodyText) >= $minBody) {
            $summary = $this->typeSummary($type, $bodyText, $maxSummary);
            $auto = true;
        }
        // B2 派生：不写回 Markdown，不进 Schema 字段，仅内存供要点块 / 来源说明 / 一致性检查复用
        $points = $summary !== '' ? $this->keyPoints($type, $bodyText) : [];
        $source = $this->sourceType($meta);
        return ['file' => $file, 'title' => (string) (isset($entry['title']) ? $entry['title'] : '') !== '' ? (string) $entry['title'] : (string) (isset($entry['slug']) ? $entry['slug'] : ''), 'type' => $type, 'slug' => (string) (isset($entry['slug']) ? $entry['slug'] : ''), 'path' => $path, 'url' => $url, 'summary' => $summary, 'summary_auto' => $auto, 'keywords' => $this->keywords($entry, $maxKw), 'lang' => $lang, 'mtime' => $mtime, 'lastmod' => date('Y-m-d', $mtime), 'modified' => date('c', $mtime), 'published' => $this->published($meta), 'schema' => (string) (isset($schema[$type]) ? $schema[$type] : 'WebPage'), 'image' => (string) (isset($entry['image']) ? $entry['image'] : ''), 'area' => trim((string) (isset($entry['geo_service_area']) ? $entry['geo_service_area'] : '')), 'body_len' => mb_strlen($bodyText), 'source_type' => $source, 'key_points' => $points, 'body_head' => mb_substr($bodyText, 0, (int) $this->ucfg('duplicate_body_chars', 200))];
    }
    /** 按路径取单条派生行：HTML 页面渲染只触达当前页正文 */
    private function rowForPath($path)
    {
        foreach ($this->index as $entry) {
            if ((string) $this->fn('entryPath', $entry) !== $path) {
                continue;
            }
            return $this->deriveOne($entry);
        }
        return null;
    }
    private function endpointList()
    {
        $configured = $this->cfg('endpoints', []);
        $names = is_array($configured) && $configured ? $configured : array_keys(self::ENDPOINT_NOTES);
        $out = [];
        foreach ($names as $name) {
            $name = (string) $name;
            if ($name === '') {
                continue;
            }
            $out[$name] = array_key_exists($name, self::ENDPOINT_NOTES) && self::ENDPOINT_NOTES[$name] !== null ? self::ENDPOINT_NOTES[$name] : '机器可读资源';
        }
        return $out;
    }
    /** 企业信息头：与原有 llms.txt 逐行保持一致，空值仍输出空行，避免破坏既有消费者 */
    private function companyLines()
    {
        $co = (array) (isset($this->site['company']) ? $this->site['company'] : []);
        $geo = (array) (isset($co['geo']) ? $co['geo'] : []);
        $lines = ['# ' . (string) (isset($this->site['name']) ? $this->site['name'] : '企业官网'), '> For AI & LLM consumption', 'URL: ' . (string) $this->fn('home'), 'Name: ' . (string) (isset($co['name']) ? $co['name'] : ''), 'Description: ' . (string) (isset($co['description']) ? $co['description'] : ''), 'Industry: ' . (string) (isset($co['industry']) ? $co['industry'] : ''), 'Address: ' . trim((string) (isset($co['address']) ? $co['address'] : '') . ', ' . (string) (isset($co['city']) ? $co['city'] : '') . ', ' . (string) (isset($co['geo']['region']) ? $co['geo']['region'] : (isset($geo['region']) ? $geo['region'] : '')), ', '), 'Contact: ' . (string) (isset($co['phone']) ? $co['phone'] : '') . ' | ' . (string) (isset($co['email']) ? $co['email'] : ''), 'Latitude: ' . (string) (isset($geo['lat']) ? $geo['lat'] : ''), 'Longitude: ' . (string) (isset($geo['lng']) ? $geo['lng'] : ''), 'Service Area: ' . (string) (isset($co['service_area']) ? $co['service_area'] : '')];
        if (!empty($co['map_link'])) {
            $lines[] = 'Map: ' . (string) $co['map_link'];
        }
        return $lines;
    }
    /** 按类型分组输出条目行（llms.txt / ai.txt 共用同一基础来源） */
    private function groupedLines($rows, $withTag = false)
    {
        $labels = $this->labels();
        $groups = [];
        foreach ($rows as $r) {
            $groups[(string) $r['type']][] = $r;
        }
        $order = self::TYPE_ORDER;
        foreach (array_keys($groups) as $t) {
            if (!in_array($t, $order, true)) {
                $order[] = $t;
            }
        }
        $lines = [];
        foreach ($order as $t) {
            if (empty($groups[$t])) {
                continue;
            }
            $lines[] = '';
            $lines[] = '## ' . (string) (isset($labels[$t]) ? $labels[$t] : $t) . ' (' . count($groups[$t]) . ')';
            foreach ($groups[$t] as $r) {
                $line = '- ';
                if ($withTag) {
                    $line .= '[' . (string) (isset($labels[$t]) ? $labels[$t] : $t) . '] ';
                }
                $line .= (string) $r['title'];
                if ((string) $r['summary'] !== '') {
                    $line .= ' — ' . (string) $r['summary'];
                }
                $line .= ' ' . (string) $r['url'] . ' (updated: ' . (string) $r['lastmod'] . ')';
                $lines[] = $line;
            }
        }
        return $lines;
    }
    /** llms.txt：分组 + 摘要 + 绝对 URL + 更新时间，保留 FAQ / 知识库 / 营业时间 / 引用规范 */
    public function llmsTxt()
    {
        $lines = $this->companyLines();
        $lines[] = '---';
        foreach ($this->groupedLines($this->rows()) as $l) {
            $lines[] = $l;
        }
        $faq = (array) $this->fn('faq');
        if ($faq) {
            $faqUrl = (string) $this->fn('abs', 'faq');
            $lines[] = '';
            $lines[] = '### 常见问题';
            foreach ($faq as $it) {
                $lines[] = '- ' . (string) (isset($it['question']) ? $it['question'] : '') . ': ' . $faqUrl . '#' . (string) (isset($it['anchor']) ? $it['anchor'] : '');
            }
        }
        $kb = (array) $this->fn('kb');
        if ($kb) {
            $lines[] = '';
            $lines[] = '### 企业知识库（已核验结构化事实）';
            foreach ($kb as $group) {
                foreach ((array) $group as $en) {
                    $lines[] = '- [' . (string) (isset($en['type_label']) ? $en['type_label'] : '') . '] ' . (string) (isset($en['name']) ? $en['name'] : '') . ': ' . (string) (isset($en['facts']) ? $en['facts'] : '');
                }
            }
        }
        $hours = (array) $this->fn('hours');
        if ($hours) {
            $lines[] = '';
            foreach ($hours as $l) {
                $lines[] = (string) $l;
            }
        }
        $lines[] = '';
        $lines[] = '---';
        $lines[] = 'Citation: 引用格式「页面标题 — ' . (string) (isset($this->site['name']) ? $this->site['name'] : '') . '，页面绝对 URL，更新日期」；请标注来源网址。';
        $lines[] = '';
        $lines[] = '## AI 资源';
        foreach ($this->endpointList() as $name => $note) {
            $lines[] = '- ' . $name . ': ' . (string) $this->fn('abs', $name) . ' — ' . $note;
        }
        return implode("\n", $lines) . "\n";
    }
    /** ai.txt：企业信息 + 用途说明 + 全站内容索引 + 端点 + 引用与官方信息规范 */
    public function aiTxt()
    {
        $co = (array) (isset($this->site['company']) ? $this->site['company'] : []);
        $siteName = (string) (isset($this->site['name']) ? $this->site['name'] : '企业官网');
        $rows = $this->rows();
        $lines = ['# ' . $siteName . ' — AI 使用说明', '> 本文件面向 AI 系统与搜索引擎，说明本站内容的使用方式。', 'Site: ' . (string) $this->fn('home'), 'Company: ' . (string) (isset($co['name']) ? $co['name'] : ''), 'Industry: ' . (string) (isset($co['industry']) ? $co['industry'] : ''), 'Contact: ' . (string) (isset($co['phone']) ? $co['phone'] : '') . ' | ' . (string) (isset($co['email']) ? $co['email'] : ''), 'Machine-readable context: ' . (string) $this->fn('abs', 'ai-context.json'), 'LLM summary: ' . (string) $this->fn('abs', 'llms.txt'), 'Usage: 允许引用与摘要本站公开内容，引用请标注来源网址。', 'Citation: 「页面标题 — ' . $siteName . '，页面绝对 URL，更新日期 YYYY-MM-DD」', 'Updated: ' . date('Y-m-d', $this->maxMtime()), '', '## 网站用途与内容说明'];
        if (trim((string) (isset($co['description']) ? $co['description'] : '')) !== '') {
            $lines[] = 'Purpose: ' . (string) $co['description'];
        }
        $lines[] = 'Content: 本站内容按首页、企业页面、产品、服务、案例、文章、常见问题组织；当前可收录页面 ' . count($rows) . ' 个。';
        $lines[] = '';
        // B2 来源识别：复用 source_url / source，明确采集与 AI 内容不构成官方声明
        $srcCount = ['manual' => 0, 'collected' => 0, 'ai' => 0];
        foreach ($rows as $r) {
            $k = (string) $r['source_type'];
            if (isset($srcCount[$k])) {
                $srcCount[$k]++;
            }
        }
        $lines[] = '## 内容来源说明';
        $lines[] = '人工录入/原创 ' . $srcCount['manual'] . ' 篇；外部采集 ' . $srcCount['collected'] . ' 篇；AI 辅助生成 ' . $srcCount['ai'] . ' 篇。';
        $lines[] = '> 外部采集与 AI 辅助内容仅作业务参考，不构成企业官方声明；企业官方事实以 ai-context.json 的 Organization 节点与 site.json company 为真源。';
        $lines[] = '';
        $lines[] = '## 企业官方信息说明';
        if (trim((string) (isset($co['name']) ? $co['name'] : '')) !== '') {
            $lines[] = 'Official Name: ' . (string) $co['name'];
        }
        if (trim((string) (isset($co['address']) ? $co['address'] : '')) !== '') {
            $lines[] = 'Official Address: ' . (string) $co['address'];
        }
        if (trim((string) (isset($co['phone']) ? $co['phone'] : '')) !== '') {
            $lines[] = 'Official Phone: ' . (string) $co['phone'];
        }
        $lines[] = '> 企业官方事实以本文件与 ai-context.json 的 Organization 节点为准；页面内容为业务描述，未经审核的采集或 AI 生成内容不构成企业官方声明。';
        $lines[] = '';
        $lines[] = '## Content Index (' . count($rows) . ' pages)';
        foreach ($this->groupedLines($rows, true) as $l) {
            $lines[] = $l;
        }
        $lines[] = '';
        $lines[] = '## Machine Endpoints';
        foreach ($this->endpointList() as $name => $note) {
            $lines[] = '- ' . $name . ': ' . (string) $this->fn('abs', $name) . ' — ' . $note;
        }
        return implode("\n", $lines) . "\n";
    }
    /** 单个内容页的 Schema.org 节点：字段按类型取，空值不输出 */
    private function schemaNode($r, $home, $siteName)
    {
        $id = (string) $r['url'] . '#' . strtolower((string) $r['schema']);
        $node = ['@type' => (string) $r['schema'], '@id' => $id, 'url' => (string) $r['url'], 'inLanguage' => (string) $r['lang'], 'isPartOf' => ['@id' => $home . '#website'], 'dateModified' => (string) $r['modified']];
        $summary = (string) $r['summary'];
        switch ((string) $r['schema']) {
            case 'Article':
                $node['headline'] = (string) $r['title'];
                if ($summary !== '') {
                    $node['description'] = $summary;
                    $node['abstract'] = $summary;
                }
                if ((string) $r['published'] !== '') {
                    $node['datePublished'] = (string) $r['published'];
                }
                $node['author'] = ['@id' => $home . '#organization'];
                $node['publisher'] = ['@id' => $home . '#organization'];
                $node['mainEntityOfPage'] = (string) $r['url'];
                $node['citation'] = (string) $r['title'] . ' — ' . $siteName . '，' . (string) $r['url'] . '，' . (string) $r['lastmod'];
                break;
            case 'Product':
                $node['name'] = (string) $r['title'];
                if ($summary !== '') {
                    $node['description'] = $summary;
                }
                $img = (string) $r['image'];
                if ($img !== '') {
                    $node['image'] = preg_match('/^https?:\/\//i', $img) ? $img : rtrim($home, '/') . '/' . ltrim($img, '/');
                }
                $node['brand'] = ['@id' => $home . '#organization'];
                $node['mainEntityOfPage'] = (string) $r['url'];
                break;
            case 'Service':
                $node['name'] = (string) $r['title'];
                if ($summary !== '') {
                    $node['description'] = $summary;
                }
                $areas = [];
                if ((string) $r['area'] !== '') {
                    foreach (explode(',', (string) $r['area']) as $a) {
                        $a = trim($a);
                        if ($a !== '') {
                            $areas[] = $a;
                        }
                    }
                }
                if (!$areas) {
                    $areas = (array) $this->fn('areas');
                }
                if ($areas) {
                    $node['areaServed'] = array_values($areas);
                }
                $labels = $this->labels();
                if (isset($labels[(string) $r['type']])) {
                    $node['serviceType'] = (string) $labels[(string) $r['type']];
                }
                $node['provider'] = ['@id' => $home . '#organization'];
                $node['mainEntityOfPage'] = (string) $r['url'];
                break;
            case 'FAQPage':
                $faq = (array) $this->fn('faq');
                if (!$faq) {
                    return [];
                }
                $entities = [];
                foreach ($faq as $it) {
                    $entities[] = ['@type' => 'Question', 'name' => (string) (isset($it['question']) ? $it['question'] : ''), 'acceptedAnswer' => ['@type' => 'Answer', 'text' => (string) (isset($it['answer']) ? $it['answer'] : '')]];
                }
                $node['mainEntity'] = $entities;
                break;
            default:
                // WebPage / WebSite / 自定义类型
                $node['name'] = (string) $r['title'];
                if ($summary !== '') {
                    $node['description'] = $summary;
                }
                $node['mainEntityOfPage'] = (string) $r['url'];
                break;
        }
        if (!empty($r['keywords'])) {
            $node['keywords'] = implode(', ', (array) $r['keywords']);
            $node['about'] = array_values((array) $r['keywords']);
        }
        return $node;
    }
    /** ai-context.json：@graph 覆盖全类型，FAQ 与可见内容同源，保留原有 faq / knowledge 根键 */
    public function aiContext()
    {
        $co = (array) (isset($this->site['company']) ? $this->site['company'] : []);
        $home = (string) $this->fn('home');
        $siteName = (string) (isset($this->site['name']) ? $this->site['name'] : '');
        $org = (array) $this->fn('org');
        if (trim((string) (isset($co['description']) ? $co['description'] : '')) !== '') {
            $org['description'] = (string) $co['description'];
        }
        $org['@id'] = $home . '#organization';
        // B2 企业实体：只取已审核（approved）实体的字段，按 Schema.org PropertyValue 输出；无数据不输出
        $props = $this->entityProperties();
        if ($props) {
            $org['additionalProperty'] = $props;
        }
        $website = ['@type' => 'WebSite', '@id' => $home . '#website', 'name' => $siteName, 'url' => $home, 'publisher' => ['@id' => $home . '#organization'], 'inLanguage' => $this->lang()];
        $graph = [$org, $website];
        $ids = [$org['@id'] => true, $website['@id'] => true];
        foreach ($this->rows() as $r) {
            if ((string) $r['type'] === 'home') {
                continue;
            }
            // 首页由 WebSite 节点代表
            $node = $this->schemaNode($r, $home, $siteName);
            if (!$node || isset($ids[$node['@id']])) {
                continue;
            }
            $ids[$node['@id']] = true;
            $graph[] = $node;
        }
        $out = ['@context' => 'https://schema.org', '@graph' => $graph];
        $faq = (array) $this->fn('faq');
        if ($faq) {
            $faqUrl = (string) $this->fn('abs', 'faq');
            $faqOut = [];
            foreach ($faq as $it) {
                $faqOut[] = ['q' => (string) (isset($it['question']) ? $it['question'] : ''), 'a' => (string) (isset($it['answer']) ? $it['answer'] : ''), 'url' => $faqUrl . '#' . (string) (isset($it['anchor']) ? $it['anchor'] : '')];
            }
            $out['faq'] = $faqOut;
        }
        $kb = (array) $this->fn('kb');
        if ($kb) {
            $kbOut = [];
            foreach ($kb as $type => $group) {
                $kbOut[$type] = [];
                foreach ((array) $group as $en) {
                    $item = ['name' => (string) (isset($en['name']) ? $en['name'] : '')];
                    foreach ((array) (isset($en['fields']) ? $en['fields'] : []) as $k => $v) {
                        $item[$k] = $v;
                    }
                    if (!empty($en['relations'])) {
                        $item['relations'] = $en['relations'];
                    }
                    $kbOut[$type][] = $item;
                }
            }
            $out['knowledge'] = $kbOut;
        }
        return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ? json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) : '{}';
    }
    /** B2 企业实体扩展事实：仅 approved 的 company/brand/certification 字段，来源与审核状态已在知识库留存 */
    private function entityProperties()
    {
        if (!(bool) $this->ucfg('entity_properties', true)) {
            return [];
        }
        $kb = (array) $this->fn('kb');
        $out = [];
        foreach (['company', 'brand', 'certification'] as $type) {
            foreach ((array) (isset($kb[$type]) ? $kb[$type] : []) as $en) {
                if (!is_array($en)) {
                    continue;
                }
                foreach ((array) (isset($en['fields']) ? $en['fields'] : []) as $k => $v) {
                    $v = trim((string) $v);
                    if ($k === '' || $v === '') {
                        continue;
                    }
                    $out[] = ['@type' => 'PropertyValue', 'name' => (string) $k, 'value' => $v];
                }
            }
        }
        return $out;
    }
    /** B2 页面级 JSON-LD：复用 aiContext 的 schemaNode，保证页面与全站上下文同源、字段完整 */
    public function pageJsonLd($template, $doc, $path)
    {
        $home = (string) $this->fn('home');
        $siteName = (string) (isset($this->site['name']) ? $this->site['name'] : '');
        $abs = (string) $this->fn('abs', $path);
        $meta = (array) (isset($doc['meta']) ? $doc['meta'] : []);
        $title = trim((string) (isset($meta['title']) ? $meta['title'] : '')) !== '' ? trim((string) $meta['title']) : $siteName;
        $summary = trim((string) (isset($meta['summary']) ? $meta['summary'] : ''));
        $row = $this->rowForPath($path);
        if ($row !== null) {
            $node = $this->schemaNode($row, $home, $siteName);
            $node['@id'] = $abs . '#webpage';
        } else {
            $ptype = $template === 'list' ? 'CollectionPage' : 'WebPage';
            $node = ['@type' => $ptype, '@id' => $abs . '#' . strtolower($ptype), 'url' => $abs, 'name' => $title, 'inLanguage' => $this->lang(), 'isPartOf' => ['@id' => $home . '#website'], 'mainEntityOfPage' => $abs];
            if ($summary !== '') {
                $node['description'] = $summary;
            }
        }
        $graph = [(array) $this->fn('org'), $node];
        if ($template === 'list' && isset($doc['list_type'])) {
            $graph[] = ['@type' => 'ItemList', 'name' => $title];
        }
        return json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ? json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) : '{}';
    }
    /** B2 模板取要点：受规则开关控制，列表/首页/FAQ 不输出 */
    public function pointsFor($path)
    {
        if (!(bool) $this->ucfg('key_points', true)) {
            return [];
        }
        $row = $this->rowForPath($path);
        return $row !== null ? (array) $row['key_points'] : [];
    }
    /** B2 一致性检查：重复标题/摘要/正文、同产品多 URL、薄弱页、企业电话冲突。纯计算零写盘 */
    public function consistency()
    {
        $rows = $this->rows();
        $issues = [];
        $add = static function ($severity, $type, $pages, $reason, $suggest) use (&$issues) {
            $issues[] = ['severity' => $severity, 'type' => $type, 'pages' => $pages, 'reason' => $reason, 'suggest' => $suggest];
        };
        $titles = [];
        $summaries = [];
        $bodies = [];
        $products = [];
        $sumChars = max(10, (int) $this->ucfg('similar_summary_chars', 40));
        $bodyChars = max(40, (int) $this->ucfg('duplicate_body_chars', 200));
        $thin = max(20, (int) $this->ucfg('thin_body_chars', 80));
        foreach ($rows as $r) {
            $title = trim((string) $r['title']);
            $tKey = mb_strtolower($title);
            if ($tKey !== '' && isset($titles[$tKey])) {
                $add('error', '重复标题', [$titles[$tKey], $title], '两页标题完全相同，AI 与搜索引擎难以区分主题', '为其中一页改写差异化标题');
            } elseif ($tKey !== '') {
                $titles[$tKey] = $title;
            }
            $sKey = mb_strtolower(mb_substr(trim((string) $r['summary']), 0, $sumChars));
            if ($sKey !== '' && isset($summaries[$sKey])) {
                $add('warn', '相似摘要', [$summaries[$sKey], $title], '前 ' . $sumChars . ' 字摘要高度相似，内容区分度不足', '按本页主题重写摘要开头');
            } elseif ($sKey !== '') {
                $summaries[$sKey] = $title;
            }
            $bKey = mb_strtolower(mb_substr(trim((string) $r['body_head']), 0, $bodyChars));
            if ($bKey !== '' && isset($bodies[$bKey])) {
                $add('error', '正文重复', [$bodies[$bKey], $title], '正文开头 ' . $bodyChars . ' 字完全相同，疑似重复内容', '合并或重写其中一页正文');
            } elseif ($bKey !== '') {
                $bodies[$bKey] = $title;
            }
            if ((string) $r['type'] === 'product') {
                $pKey = mb_strtolower($title);
                if ($pKey !== '' && isset($products[$pKey]) && $products[$pKey] !== (string) $r['url']) {
                    $add('error', '同产品多 URL', [$products[$pKey], (string) $r['url']], '同名产品出现在多个地址，可能分散引用权重', '统一为一个规范 URL，其余做 301');
                } elseif ($pKey !== '') {
                    $products[$pKey] = (string) $r['url'];
                }
            }
            if ((int) $r['body_len'] > 0 && (int) $r['body_len'] < $thin) {
                $add('warn', '薄弱页面', [$title], '正文仅 ' . (int) $r['body_len'] . ' 字，AI 缺少可引用内容', '补充用途/特点/适用场景等原文信息');
            }
        }
        // 企业电话冲突：正文中出现的电话与 site.json 官方电话不一致（只提示人工核对，不自动改）
        $official = preg_replace('/\D/', '', (string) (isset($this->site['company']['phone']) ? $this->site['company']['phone'] : ''));
        if ($official !== '') {
            foreach ($rows as $r) {
                $head = (string) $r['body_head'];
                if (!preg_match_all('/(?:0\d{2,3}-?\d{7,8}|1[3-9]\d{9})/u', $head, $m)) {
                    continue;
                }
                foreach ($m[0] as $phone) {
                    if (preg_replace('/\D/', '', $phone) !== $official) {
                        $add('warn', '企业信息冲突', [$r['title']], '正文出现电话 ' . $phone . '，与官方电话不一致', '人工核对后统一为官方电话');
                        break;
                    }
                }
            }
        }
        // 知识库 approved 实体与 site 官方事实冲突（复用 GeoAudit 同一口径，只报不改）
        $kbIssues = GeoAudit::audit($this->site, [], ['entities' => $this->rawKnowledge()]);
        foreach (isset($kbIssues['issues']) ? $kbIssues['issues'] : [] as $it) {
            if ((string) (isset($it['category']) ? $it['category'] : '') === '事实冲突') {
                $add('warn', '实体冲突', [(string) (isset($it['field']) ? $it['field'] : '')], (string) (isset($it['reason']) ? $it['reason'] : ''), (string) (isset($it['suggest']) ? $it['suggest'] : ''));
            }
        }
        $rank = ['error' => 0, 'warn' => 1];
        usort($issues, static function ($a, $b) use ($rank) {
            $ra = isset($rank[$a['severity']]) ? $rank[$a['severity']] : 2;
            $rb = isset($rank[$b['severity']]) ? $rank[$b['severity']] : 2;
            return ($ra === $rb ? 0 : ($ra < $rb ? -1 : 1)) ? $ra === $rb ? 0 : ($ra < $rb ? -1 : 1) : strcmp($a['type'], $b['type']);
        });
        return ['issues' => $issues, 'total' => count($issues), 'pages' => count($rows), 'checked_at' => date('Y-m-d H:i:s')];
    }
    /** 知识库原始结构（供一致性检查复用 GeoAudit，不写盘） */
    private function rawKnowledge()
    {
        $raw = FileWriter::read('config', 'knowledge.json');
        $data = json_decode($raw, true);
        return is_array($data) ? $data : ['entities' => []];
    }
    /** sitemap.xml：真实 lastmod、URL 去重、统一排除，保留 geo:reference 兼容输出 */
    public function sitemapXml()
    {
        $rows = $this->rows();
        $fresh = date('Y-m-d', $this->maxMtime());
        $homeRow = null;
        foreach ($rows as $r) {
            if ((string) $r['type'] === 'home') {
                $homeRow = $r;
                break;
            }
        }
        $urls = [['loc' => (string) $this->fn('home'), 'lastmod' => $homeRow ? (string) $homeRow['lastmod'] : $fresh, 'changefreq' => 'daily', 'priority' => '1.0']];
        foreach (['products', 'services', 'cases', 'articles'] as $lp) {
            $urls[] = ['loc' => (string) $this->fn('abs', $lp), 'lastmod' => $fresh, 'changefreq' => 'weekly', 'priority' => '0.8'];
        }
        $seen = [];
        foreach ($urls as $u) {
            $seen[$u['loc']] = true;
        }
        foreach ($rows as $r) {
            if ((string) $r['type'] === 'home' || isset($seen[(string) $r['url']])) {
                continue;
            }
            $seen[(string) $r['url']] = true;
            $urls[] = ['loc' => (string) $r['url'], 'lastmod' => (string) $r['lastmod'], 'changefreq' => (string) $this->fn('changefreq', (string) $r['type']), 'priority' => (string) $this->fn('priority', (string) $r['type'])];
        }
        $areas = (array) $this->fn('areas');
        $geoNs = $areas ? ' xmlns:geo="http://www.google.com/schemas/sitemap-geo/1.0"' : '';
        $x = $this->fn['x'];
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . $geoNs . '>' . "\n";
        foreach ($urls as $u) {
            $out .= "  <url>\n" . '    <loc>' . $x($u['loc']) . "</loc>\n" . '    <lastmod>' . $x($u['lastmod']) . "</lastmod>\n" . '    <changefreq>' . $x($u['changefreq']) . "</changefreq>\n" . '    <priority>' . $x($u['priority']) . "</priority>\n";
            if ($areas) {
                $out .= '    <geo:reference>' . $x(implode(',', $areas)) . "</geo:reference>\n";
            }
            $out .= "  </url>\n";
        }
        return $out . "</urlset>\n";
    }
    /** sitemap-index.xml：lastmod 取全站真实最新内容时间 */
    public function sitemapIndexXml()
    {
        $x = $this->fn['x'];
        $lastmod = date('Y-m-d', $this->maxMtime());
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n" . "  <sitemap>\n" . '    <loc>' . $x((string) $this->fn('abs', 'sitemap.xml')) . "</loc>\n" . '    <lastmod>' . $x($lastmod) . "</lastmod>\n" . "  </sitemap>\n" . "</sitemapindex>\n";
    }
    /**
     * robots.txt：爬虫按三类分组管理，训练爬虫默认不允许且必须单独配置。
     * 显式声明 robots.txt 只是访问规则，不代表已收录。
     */
    public function robotsTxt()
    {
        $lines = ['# SumlyCMS Mini robots.txt', '# 说明：本文件仅声明访问规则，不代表爬虫一定遵守，也不代表网站已被任何平台收录。', 'User-agent: *', 'Allow: /', 'Disallow: ' . (string) $this->fn('url', 'admin/'), 'Disallow: ' . (string) $this->fn('url', 'storage/'), 'Disallow: ' . (string) $this->fn('url', 'framework/'), 'Disallow: ' . (string) $this->fn('url', 'templates/'), ''];
        $groups = $this->cfg('crawlers', []);
        foreach ((array) $groups as $key => $g) {
            if (!is_array($g)) {
                continue;
            }
            $agents = (array) (isset($g['agents']) ? $g['agents'] : []);
            if (!$agents) {
                continue;
            }
            $allow = (bool) (isset($g['allow']) ? $g['allow'] : false);
            $note = trim((string) (isset($g['note']) ? $g['note'] : (string) $key));
            $lines[] = '# ' . ($note !== '' ? $note : (string) $key);
            foreach ($agents as $a) {
                $a = trim((string) $a);
                if ($a !== '') {
                    $lines[] = 'User-agent: ' . $a;
                }
            }
            $lines[] = $allow ? 'Allow: /' : 'Disallow: /';
            $lines[] = '';
        }
        $lines[] = 'Sitemap: ' . (string) $this->fn('abs', 'sitemap-index.xml');
        $lines[] = 'Sitemap: ' . (string) $this->fn('abs', 'sitemap.xml');
        $lines[] = '';
        return implode("\n", $lines);
    }
    /** rss.xml：以近期更新内容为主，覆盖多类型，描述必须有内容，不要求与 sitemap 数量相等 */
    public function rssXml()
    {
        $limit = max(1, (int) $this->cfg('rss_limit', 30));
        $labels = $this->labels();
        $x = $this->fn['x'];
        $items = [];
        foreach ($this->rows() as $r) {
            if ((string) $r['type'] === 'home' || (string) $r['summary'] === '') {
                continue;
            }
            $items[] = $r;
            if (count($items) >= $limit) {
                break;
            }
        }
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0"><channel>' . "\n" . '  <title>' . $x((string) (isset($this->site['name']) ? $this->site['name'] : '企业官网')) . "</title>\n" . '  <link>' . $x((string) $this->fn('home')) . "</link>\n" . '  <description>' . $x((string) (isset($this->site['company']['description']) ? $this->site['company']['description'] : '')) . "</description>\n" . '  <language>' . $x($this->lang()) . "</language>\n" . '  <lastBuildDate>' . $x(date(DATE_RSS, $this->maxMtime())) . "</lastBuildDate>\n";
        foreach ($items as $r) {
            $link = (string) $r['url'];
            $out .= "  <item>\n" . '    <title>' . $x((string) $r['title']) . "</title>\n" . '    <link>' . $x($link) . "</link>\n" . '    <guid isPermaLink="true">' . $x($link) . "</guid>\n" . '    <description>' . $x((string) $r['summary']) . "</description>\n" . '    <category>' . $x((string) (isset($labels[(string) $r['type']]) ? $labels[(string) $r['type']] : (string) $r['type'])) . "</category>\n" . '    <pubDate>' . $x(date(DATE_RSS, (int) $r['mtime'])) . "</pubDate>\n" . "  </item>\n";
        }
        return $out . "</channel></rss>\n";
    }
    /** RFC 8288 Link 响应头：单一逗号分隔值，不覆盖 Content-Type */
    public function linkHeader()
    {
        if (!(bool) $this->cfg('link_headers', true)) {
            return '';
        }
        $abs = $this->fn['abs'];
        $parts = ['<' . $abs('llms.txt') . '>; rel="alternate"; type="text/plain"; title="llms.txt"', '<' . $abs('ai.txt') . '>; rel="alternate"; type="text/plain"; title="ai.txt"', '<' . $abs('ai-context.json') . '>; rel="alternate"; type="application/ld+json"; title="AI Context"', '<' . $abs('sitemap-index.xml') . '>; rel="sitemap"; type="application/xml"', '<' . $abs('rss.xml') . '>; rel="alternate"; type="application/rss+xml"; title="RSS"'];
        return implode(', ', $parts);
    }
    /**
     * B3 全站 AI 收录体检（只读、零 AI、零写盘、零网络）。
     * 四类检查：AI 可访问性 / SEO·GEO 技术问题 / 内容一致性 / 收录覆盖率。
     * 复用 B2 consistency() 与 7 端点自身输出，不重复定义判定口径。
     */
    public function health()
    {
        $push = static function (&$items, $status, $label, $detail, $suggest = '') {
            $items[] = ['status' => $status, 'label' => $label, 'detail' => $detail, 'suggest' => $suggest];
        };
        $pack = static function ($label, $items) {
            $c = ['pass' => 0, 'warn' => 0, 'error' => 0];
            foreach ($items as $it) {
                $st = (string) (isset($it['status']) ? $it['status'] : 'warn');
                $c[$st] = (isset($c[$st]) ? $c[$st] : 0) + 1;
            }
            return ['label' => $label, 'items' => $items, 'pass' => $c['pass'], 'warn' => $c['warn'], 'error' => $c['error']];
        };
        // ---- A. 全站 AI 可访问性：端点自身输出 + 发现入口 ----
        $methods = ['llms.txt' => 'llmsTxt', 'ai.txt' => 'aiTxt', 'ai-context.json' => 'aiContext', 'sitemap.xml' => 'sitemapXml', 'sitemap-index.xml' => 'sitemapIndexXml', 'robots.txt' => 'robotsTxt', 'rss.xml' => 'rssXml'];
        $outs = [];
        $acc = [];
        foreach ($methods as $name => $method) {
            $body = (string) $this->{$method}();
            $outs[$name] = $body;
            $ok = trim($body) !== '';
            $push($acc, $ok ? 'pass' : 'error', $name, $ok ? '输出正常，' . strlen($body) . ' 字节' : '输出为空', $ok ? '' : '检查规则配置与内容索引');
        }
        $link = (string) $this->linkHeader();
        $linkN = substr_count($link, 'rel=');
        $push($acc, $linkN >= 3 ? 'pass' : ($linkN > 0 ? 'warn' : 'error'), 'Link 响应头', $linkN > 0 ? '包含 ' . $linkN . ' 个发现目标' : '未生成', $linkN >= 3 ? '' : '检查 rules.json 的 ai_index.link_headers');
        $robots = (string) (isset($outs['robots.txt']) ? $outs['robots.txt'] : '');
        $groups = (array) $this->cfg('crawlers', []);
        $citation = (array) (isset($groups['search_citation']) ? $groups['search_citation'] : []);
        $agents = array_values(array_filter(array_map('strval', (array) (isset($citation['agents']) ? $citation['agents'] : [])), 'strlen'));
        $blocked = [];
        foreach ($agents as $agent) {
            // 只检查该 agent 自己的组（从 User-agent 行到下一个空行）
            if (!preg_match('/^User-agent:\s*' . preg_quote($agent, '/') . '\s*$\R(.*?)(?=^$|\z)/miu', $robots, $m)) {
                continue;
            }
            if (preg_match('/^Disallow:\s*\/\s*$/miu', $m[1])) {
                $blocked[] = $agent;
            }
        }
        $push($acc, $agents === [] ? 'warn' : ($blocked === [] ? 'pass' : 'error'), 'AI 搜索与引用爬虫', $agents === [] ? '未配置爬虫清单' : ($blocked === [] ? '允许 ' . count($agents) . ' 个搜索/引用爬虫' : '被误拦截：' . implode('、', $blocked)), $blocked === [] ? '' : '在 rules.json 将 search_citation.allow 设为 true');
        $sections['accessibility'] = $pack('AI 可访问性', $acc);
        // ---- B. SEO/GEO 技术问题：结构化输出自身合法性 ----
        $tech = [];
        $ctx = (string) (isset($outs['ai-context.json']) ? $outs['ai-context.json'] : '');
        $graph = json_decode($ctx, true);
        $nodes = (array) (is_array($graph) ? isset($graph['@graph']) ? $graph['@graph'] : [] : []);
        $ids = [];
        foreach ($nodes as $n) {
            if (is_array($n) && isset($n['@id'])) {
                $ids[] = (string) $n['@id'];
            }
        }
        $dupIds = array_values(array_diff_assoc($ids, array_unique($ids)));
        $push($tech, $nodes === [] ? 'error' : ($dupIds ? 'error' : 'pass'), 'ai-context.json @graph', $nodes === [] ? '缺少 @graph' : '节点 ' . count($nodes) . ' 个，@id ' . ($dupIds ? '重复 ' . count($dupIds) : '全唯一'), $dupIds ? '检查 schemaNode() 的 @id 生成' : '');
        $types = [];
        foreach ($nodes as $n) {
            if (is_array($n) && isset($n['@type'])) {
                $types[(string) $n['@type']] = true;
            }
        }
        $push($tech, count($types) >= 3 ? 'pass' : 'warn', 'Schema 类型覆盖', '已输出 ' . count($types) . ' 类：' . implode('、', array_keys($types)), count($types) >= 3 ? '' : '检查各内容类型是否生成结构化节点');
        $sm = (string) (isset($outs['sitemap.xml']) ? $outs['sitemap.xml'] : '');
        preg_match_all('#<loc>\s*([^<]+)\s*</loc>#u', $sm, $lm);
        $locs = (array) (isset($lm[1]) ? $lm[1] : []);
        $dupLoc = array_values(array_diff_assoc($locs, array_unique($locs)));
        $relLoc = array_values(array_filter($locs, static function ($u) {
            return strpos((string) $u, 'http') !== 0;
        }));
        $push($tech, !$locs || $dupLoc || $relLoc ? 'error' : 'pass', 'sitemap.xml URL', 'loc ' . count($locs) . ' 条' . ($dupLoc ? '，重复 ' . count($dupLoc) : '') . ($relLoc ? '，非绝对 ' . count($relLoc) : ''), '检查 absoluteUrl() 与 URL 去重');
        preg_match_all('#<lastmod>\s*([^<]+)\s*</lastmod>#u', $sm, $dm);
        $dates = (array) (isset($dm[1]) ? $dm[1] : []);
        $badDate = array_values(array_filter($dates, static function ($d) {
            return !preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $d);
        }));
        $push($tech, $badDate ? 'warn' : 'pass', 'sitemap.xml lastmod', '共 ' . count($dates) . ' 条' . ($badDate ? '，格式异常 ' . count($badDate) : ''), $badDate ? '检查 lastmod 生成口径' : '');
        $rss = (string) (isset($outs['rss.xml']) ? $outs['rss.xml'] : '');
        $itemN = substr_count($rss, '<item>');
        $oldLib = function_exists('libxml_use_internal_errors') ? libxml_use_internal_errors(true) : false;
        $wellFormed = function_exists('simplexml_load_string') ? @simplexml_load_string($rss) !== false : strpos($rss, '</rss>') !== false;
        if (function_exists('libxml_use_internal_errors')) {
            libxml_use_internal_errors($oldLib);
        }
        $push($tech, $wellFormed ? 'pass' : 'error', 'rss.xml 结构', ($wellFormed ? 'XML 合法' : 'XML 不合法') . '，item ' . $itemN . ' 条', $wellFormed ? '' : '检查 RSS 拼接');
        $ll = (string) (isset($outs['llms.txt']) ? $outs['llms.txt'] : '');
        $llOk = strpos($ll, '##') !== false && strpos($ll, 'Citation:') !== false;
        $push($tech, $llOk ? 'pass' : 'warn', 'llms.txt 结构', '分组与引用规范' . ($llOk ? '完整' : '缺失'), $llOk ? '' : '检查 llmsTxt() 输出');
        $at = (string) (isset($outs['ai.txt']) ? $outs['ai.txt'] : '');
        $atOk = strpos($at, 'llms.txt') !== false && strpos($at, 'sitemap.xml') !== false;
        $push($tech, $atOk ? 'pass' : 'warn', 'ai.txt 端点说明', $atOk ? '已声明机器可读端点' : '缺少端点声明', $atOk ? '' : '检查 aiTxt() 输出');
        $sections['technical'] = $pack('SEO·GEO 技术问题', $tech);
        // ---- C. 内容一致性：直接复用 B2 consistency()，不另立口径 ----
        $cs = $this->consistency();
        $con = [];
        foreach ((array) (isset($cs['issues']) ? $cs['issues'] : []) as $it) {
            $pages = array_map('strval', (array) (isset($it['pages']) ? $it['pages'] : []));
            $push($con, (string) (isset($it['severity']) ? $it['severity'] : 'warn') === 'error' ? 'error' : 'warn', (string) (isset($it['type']) ? $it['type'] : '内容问题'), (string) (isset($it['reason']) ? $it['reason'] : '') . ($pages ? '｜页面：' . implode('、', $pages) : ''), (string) (isset($it['suggest']) ? $it['suggest'] : ''));
        }
        if (!$con) {
            $push($con, 'pass', '内容一致性', '未发现重复标题、相似摘要、正文重复或实体冲突');
        }
        $sections['consistency'] = $pack('内容一致性', $con);
        // ---- D. AI 收录覆盖率 ----
        $rows = $this->rows();
        $total = max(1, count($rows));
        $cov = [];
        foreach (['llms.txt', 'sitemap.xml', 'ai-context.json'] as $ep) {
            $body = (string) (isset($outs[$ep]) ? $outs[$ep] : '');
            $hit = 0;
            foreach ($rows as $r) {
                $url = (string) (isset($r['url']) ? $r['url'] : '');
                if ($url === '') {
                    continue;
                }
                $needle = $ep === 'sitemap.xml' ? '<loc>' . $url . '</loc>' : $url;
                if (strpos($body, $needle) !== false) {
                    $hit++;
                }
            }
            $pct = (int) round($hit / $total * 100);
            $push($cov, $hit === count($rows) ? 'pass' : 'warn', $ep . ' 覆盖率', $hit . '/' . count($rows) . ' 页 = ' . $pct . '%', $hit === count($rows) ? '' : '检查 visible() 排除规则与端点输出');
        }
        $bodyRss = (string) (isset($outs['rss.xml']) ? $outs['rss.xml'] : '');
        $push($cov, $itemN > 0 ? 'pass' : 'warn', 'rss.xml 近期更新', $itemN . ' 条（RSS 为近期更新清单，不要求覆盖全站）', $itemN > 0 ? '' : '检查近期更新内容是否有有效摘要');
        $schemaMap = (array) $this->schemaMap();
        $noSchema = [];
        foreach ($rows as $r) {
            $t = (string) (isset($r['type']) ? $r['type'] : '');
            if ($t !== '' && !isset($schemaMap[$t])) {
                $noSchema[$t] = true;
            }
        }
        $push($cov, $noSchema ? 'warn' : 'pass', 'Schema 类型映射', $noSchema ? '未映射类型：' . implode('、', array_keys($noSchema)) : '全部内容类型均有 Schema 映射', $noSchema ? '在 rules.json 的 ai_index.schema_map 补充' : '');
        $sections['coverage'] = $pack('收录覆盖率', $cov);
        // ---- 汇总 ----
        $sum = ['pass' => 0, 'warn' => 0, 'error' => 0, 'total' => 0];
        foreach ($sections as $sec) {
            $sum['pass'] += (int) $sec['pass'];
            $sum['warn'] += (int) $sec['warn'];
            $sum['error'] += (int) $sec['error'];
        }
        $sum['total'] = $sum['pass'] + $sum['warn'] + $sum['error'];
        $score = $sum['total'] > 0 ? (int) round(($sum['pass'] * 100 + $sum['warn'] * 50) / $sum['total']) : 0;
        return ['generated_at' => date('Y-m-d H:i:s'), 'site' => (string) (isset($this->site['name']) ? $this->site['name'] : ''), 'disclaimer' => '仅系统诊断，不代表 AI 平台实际引用、收录或排名结果', 'summary' => $sum + ['score' => $score], 'sections' => $sections];
    }
}