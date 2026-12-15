<?php

namespace Mini;

/**
 * 系统规则与 AI 提示词单一真源（组件扩展，不修改任何既有 framework 文件）。
 *
 * - 规则落在 storage/config/rules.json，可后台编辑、可被 AI 读取；
 * - 配置缺失时用内置默认值，保证「上传即用」；
 * - 所有判定基于「内容索引 + 内容类型 + 路径规则」，不含任何具体站点内容、
 *   栏目文案、公司信息或硬编码语言 / 时区 / 品牌色；
 * - 模板与 AI 端点只消费本类输出，规则变更无需改代码。
 */
final class Rules
{
    const CONFIG_FILE = 'rules.json';
    const INDUSTRY_FILE = 'ai_industries.json';
    const STANDARD_INDUSTRY_FILE = 'industries.json';
    const SLUG_FILE = 'slug_rules.json';
    private static $cache = null;
    /** 内置默认规则，与 rules.json 同构 */
    private static function defaults()
    {
        return [
            'site_profile' => ['locale' => '', 'timezone' => 'Asia/Shanghai', 'theme_color' => '#2563eb', 'og_default_image' => ''],
            'seo' => [
                'robots_index' => 'index,follow,max-image-preview:large,max-snippet:-1,max-video-preview:-1',
                'robots_not_found' => 'noindex,follow',
                'website_value' => 'website',
                'article_value' => 'article',
                'website_templates' => ['home', 'list', '404'],
                'website_slugs' => ['home', 'contact', 'faq'],
                'article_time' => true,
                'webpage_extra_jsonld' => true,
                'absolute_image' => true,
                // SEO：标题自动拼接热门关键词（页面标题 - 关键词 - 站点名）；关键词数上限
                'title_keywords' => true,
                'title_keywords_max' => 3,
                // 摘要/关键词缺失时，是否在渲染期从正文自动兜底提取（存量页面无需重采也有 SEO 元信息）
                'auto_excerpt' => true,
            ],
            'content' => ['body_format' => 'html', 'forbidden_patterns' => ['/[-*+]\s+\*\*[^*\n]{1,40}\*\*/u', '/\*\*[^*\n]{1,40}\*\*/u', '/(?:^|\n)#{1,6}\s/u', '/#{1,6}\s+[^\n<]{1,40}/u'], 'rules' => ['正文必须是规范 HTML 片段，不使用任何 Markdown 语法', '并列信息用 ul/li 表达，标签用 strong，不用 - **标签** 这类 Markdown 写法', '章节标题用 h2/h3，不用 ## 井号写法', '正文不出现 h1（页面 H1 由模板统一输出）', '只输出可嵌入正文的 HTML 片段，不输出 html/head/body 外壳与 Markdown 代码围栏']],
            'ai_prompts' => ['global_rules' => ['凡输出正文内容，一律为规范 HTML 片段，严格禁止 Markdown 语法', '不臆造公司名、电话、地址、资质等事实；信息缺失的字段整段省略，不写「待补充」「建议核对」「待填写」等占位文字', '遵守《中华人民共和国广告法》：不使用绝对化用语、无法证实的排名与保证性承诺'], 'body_prefix' => '当输出内容为页面正文时，输出格式（系统规则，必须遵守）：', 'body_suffix' => '只输出 HTML 片段本身，不要解释文字、不要 Markdown 代码围栏。'],
            'compliance' => ['enabled' => true, 'law' => '中华人民共和国广告法', 'scope_note' => '仅检测通用绝对化用语，不区分行业、不设行业专属规则。', 'forbidden_words' => ['最大', '最好', '最佳', '国家级', '最高级', '顶级', '行业第一', '唯一', '首选', '100%'], 'forbidden_patterns' => ['/(?:全国|全球|全网|世界|中国)\s*第一/u'], 'pattern_replacement' => '（相关表述需核实）', 'allowed_contexts' => ['唯一性', '唯一标识', '唯一编号', '唯一的联系方式', '最大化', '最大程度', '最大的区别'], 'replacements' => ['最大' => '主要', '最好' => '较为出色', '最佳' => '适宜', '国家级' => '规范化', '最高级' => '高标准', '顶级' => '优质', '行业第一' => '有较多应用案例', '唯一' => '少数', '首选' => '可优先考虑', '100%' => '较高比例'], 'rules' => ['不使用「最大、最好、最佳、国家级、最高级」等绝对化用语', '不宣称「第一、唯一、首选、100%」等无法证实的排名或保证', '强调优势时改用可验证的事实描述']],
            'nav' => ['auto_from_index' => true, 'home_label' => '首页', 'items' => [['type' => 'page', 'require_slug' => 'about', 'path' => 'page/about', 'label' => '关于企业', 'key' => 'about'], ['type' => 'product', 'path' => 'products', 'label' => '产品', 'key' => 'products'], ['type' => 'service', 'path' => 'services', 'label' => '服务', 'key' => 'services'], ['type' => 'case', 'path' => 'cases', 'label' => '案例', 'key' => 'cases'], ['type' => 'article', 'path' => 'articles', 'label' => '动态', 'key' => 'articles'], ['type' => 'page', 'require_slug' => 'contact', 'path' => 'contact', 'label' => '联系', 'key' => 'contact']]],
            'hub_labels' => ['about' => '关于企业', 'product' => '产品', 'service' => '服务', 'case' => '客户案例', 'article' => '资讯动态'],
            // B1 全站 AI 收录规则：rules.json 可覆盖，配置缺失时使用本内置段。
            // 爬虫按用途分三类，模型训练爬虫默认不允许、必须单独配置才放行。
            'ai_index' => [
                'lang' => '',
                // 空 = 继承 site.json 的 default_lang
                'link_headers' => true,
                'summary_max' => 120,
                'summary_min_body' => 40,
                'keywords_max' => 8,
                'rss_limit' => 30,
                'type_labels' => ['home' => '首页', 'page' => '企业页面', 'product' => '产品', 'service' => '服务', 'case' => '案例', 'article' => '文章', 'faq' => '常见问题'],
                'schema_map' => ['home' => 'WebSite', 'page' => 'WebPage', 'article' => 'Article', 'product' => 'Product', 'service' => 'Service', 'case' => 'Article', 'faq' => 'FAQPage'],
                'crawlers' => ['search_citation' => ['note' => 'AI 搜索与引用爬虫（默认允许，用于 AI 搜索引用）', 'allow' => true, 'agents' => ['OAI-SearchBot', 'ChatGPT-User', 'PerplexityBot']], 'search_engine' => ['note' => '普通搜索引擎爬虫（默认允许）', 'allow' => true, 'agents' => ['Googlebot', 'Bingbot', 'Baiduspider']], 'model_training' => ['note' => 'AI 模型训练爬虫（默认不允许；需单独配置才放行，不影响 AI 搜索引用）', 'allow' => false, 'agents' => ['GPTBot', 'CCBot', 'anthropic-ai', 'Google-Extended', 'Bytespider', 'ClaudeBot']]],
                'endpoints' => ['llms.txt', 'ai.txt', 'ai-context.json', 'sitemap.xml', 'sitemap-index.xml', 'robots.txt', 'rss.xml'],
            ],
            // B2 全站 AI 内容理解规则：只放内置默认，不追加 rules.json。
            // 需要调整时在 rules.json 里覆盖 ai_understand 对应键即可，缺失自动降级到此段。
            'ai_understand' => [
                'key_points' => true,
                // 正文要点块（有原文依据才输出，不写回 Markdown）
                'point_chars' => 60,
                // 单条要点最大字数
                'entity_properties' => true,
                // Organization 合入 approved 实体扩展字段
                'similar_summary_chars' => 40,
                // 相似摘要判定前缀长度
                'duplicate_body_chars' => 200,
                // 正文重复判定前缀长度
                'thin_body_chars' => 80,
            ],
        ];
    }
    public static function all()
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $file = Loader::root() . '/storage/config/' . self::CONFIG_FILE;
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        return self::$cache = array_replace_recursive(self::defaults(), $data);
    }
    /** 点号路径读取，如 Rules::get('seo.robots_index') */
    public static function get($dot, $default = null)
    {
        $cur = self::all();
        foreach (explode('.', $dot) as $k) {
            if (!is_array($cur) || !array_key_exists($k, $cur)) {
                return $default;
            }
            $cur = $cur[$k];
        }
        return $cur;
    }
    /** 站点画像：语言优先取配置，其次 site.json 的 default_lang */
    public static function siteProfile($site)
    {
        $p = (array) self::get('site_profile', []);
        $locale = trim((string) (isset($p['locale']) ? $p['locale'] : ''));
        if ($locale === '') {
            $locale = (string) (isset($site['default_lang']) ? $site['default_lang'] : 'zh-CN');
        }
        return ['locale' => str_replace('-', '_', $locale), 'timezone' => (string) (isset($p['timezone']) ? $p['timezone'] : 'Asia/Shanghai'), 'theme_color' => (string) (isset($p['theme_color']) ? $p['theme_color'] : '#2563eb'), 'og_default_image' => (string) (isset($p['og_default_image']) ? $p['og_default_image'] : '')];
    }
    /** 导航：由 rules.json 的栏目规则 + 内容索引自动生成，无内容的栏目自动隐藏 */
    public static function nav($index)
    {
        $cfg = (array) self::get('nav', []);
        $auto = (bool) (isset($cfg['auto_from_index']) ? $cfg['auto_from_index'] : true);
        $types = [];
        $slugs = [];
        foreach ($index as $e) {
            $t = (string) (isset($e['type']) ? $e['type'] : '');
            $types[$t] = (isset($types[$t]) ? $types[$t] : 0) + 1;
            $slugs[$t . ':' . (string) (isset($e['slug']) ? $e['slug'] : '')] = true;
        }
        $out = [['path' => '', 'label' => (string) (isset($cfg['home_label']) ? $cfg['home_label'] : '首页'), 'key' => 'home', 'prefixes' => []]];
        foreach ((array) (isset($cfg['items']) ? $cfg['items'] : []) as $it) {
            $type = (string) (isset($it['type']) ? $it['type'] : '');
            $slug = (string) (isset($it['require_slug']) ? $it['require_slug'] : '');
            if ($auto) {
                if ($slug !== '' && !isset($slugs[$type . ':' . $slug])) {
                    continue;
                }
                if ($slug === '' && empty($types[$type])) {
                    continue;
                }
            }
            $path = (string) (isset($it['path']) ? $it['path'] : '');
            $prefixes = [$path];
            if ($type !== '' && $type !== 'page') {
                $prefixes[] = $type . '/';
            }
            $out[] = ['path' => $path, 'label' => (string) (isset($it['label']) ? $it['label'] : $path), 'key' => (string) (isset($it['key']) ? $it['key'] : $path), 'prefixes' => array_values(array_unique($prefixes))];
        }
        return $out;
    }
    /** 当前栏目：最长前缀匹配，详情页自动归入所属栏目 */
    public static function activeKey($current, $nav)
    {
        if ($current === '') {
            return 'home';
        }
        $best = '';
        $len = -1;
        foreach ($nav as $n) {
            foreach ((array) (isset($n['prefixes']) ? $n['prefixes'] : []) as $p) {
                if ($p === '') {
                    continue;
                }
                if ($current === $p || strpos($current, $p) === 0) {
                    if (strlen($p) > $len) {
                        $len = strlen($p);
                        $best = (string) $n['key'];
                    }
                }
            }
        }
        return $best;
    }
    /** 站点页判定：模板类型 + 系统内置单页类型，均由规则配置，无站点路径硬编码 */
    public static function isWebsite($template, $current, $meta)
    {
        if ($current === '404') {
            return true;
        }
        if (in_array($template, (array) self::get('seo.website_templates', ['home', 'list', '404']), true)) {
            return true;
        }
        return in_array((string) (isset($meta['slug']) ? $meta['slug'] : ''), (array) self::get('seo.website_slugs', ['home', 'contact', 'faq']), true);
    }
    public static function ogType($isWebsite)
    {
        return (string) self::get($isWebsite ? 'seo.website_value' : 'seo.article_value', $isWebsite ? 'website' : 'article');
    }
    public static function isNotFound($current, $page)
    {
        return $current === '404' || !empty($page['_is_404']);
    }
    public static function robots($notFound)
    {
        return (string) self::get($notFound ? 'seo.robots_not_found' : 'seo.robots_index', 'index,follow');
    }
    /** YYYY-MM-DD → ISO 8601，时区来自规则，不硬编码偏移量 */
    public static function isoDate($date, $timezone)
    {
        $date = trim($date);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return '';
        }
        try {
            return (new \DateTimeImmutable($date . ' 00:00:00', new \DateTimeZone($timezone)))->format(DATE_ATOM);
        } catch (\Exception $e) {
            return $date . 'T00:00:00+00:00';
        }
    }
    public static function absoluteImage($raw, $origin)
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $raw)) {
            return $raw;
        }
        if (!(bool) self::get('seo.absolute_image', true)) {
            return '/' . ltrim($raw, '/');
        }
        return rtrim($origin, '/') . '/' . ltrim($raw, '/');
    }
    /** 注入所有 AI 端点的全局输出规则（含正文格式细则） */
    public static function globalPrompt()
    {
        $list = array_filter((array) self::get('ai_prompts.global_rules', []));
        $body = array_filter((array) self::get('content.rules', []));
        if (!$list && !$body) {
            return '';
        }
        $s = "\n\n【全局输出规则（系统规则，必须遵守）】\n";
        foreach ($list as $r) {
            $s .= '- ' . $r . "\n";
        }
        if ($body) {
            $s .= "\n" . (string) self::get('ai_prompts.body_prefix', '当输出内容为页面正文时，输出格式：') . "\n";
            foreach ($body as $r) {
                $s .= '- ' . $r . "\n";
            }
            $s .= (string) self::get('ai_prompts.body_suffix', '') . "\n";
        }
        // 广告法合规细则同样来自规则配置，改规则即改 AI 提示词
        if ((bool) self::get('compliance.enabled', true)) {
            $cr = array_filter((array) self::get('compliance.rules', []));
            if ($cr) {
                $s .= "\n【广告法合规规则（系统规则，必须遵守）】\n";
                $s .= '依据：' . (string) self::get('compliance.law', '中华人民共和国广告法') . "\n";
                foreach ($cr as $r) {
                    $s .= '- ' . $r . "\n";
                }
            }
        }
        return $s;
    }
    /** 正文格式规则，用于取代 AI 提示词里旧的「输出 Markdown」指令 */
    public static function bodyFormatPrompt()
    {
        $s = (string) self::get('ai_prompts.body_prefix', '正文输出格式：') . "\n";
        foreach ((array) self::get('content.rules', []) as $r) {
            $s .= '- ' . $r . "\n";
        }
        return $s . (string) self::get('ai_prompts.body_suffix', '');
    }
    /** 通用正文违规检测（供发布前检查 / 内容体检复用） */
    public static function bodyViolations($html)
    {
        $hits = [];
        foreach ((array) self::get('content.forbidden_patterns', []) as $p) {
            if (@preg_match((string) $p, $html) === 1) {
                $hits[] = (string) $p;
            }
        }
        return $hits;
    }
    /**
     * 规则兜底：把正文里的 Markdown 残留规范化为 HTML 片段。
     * 纯格式转换，不含任何站点内容；仅在 AI 未启用 / 调用失败时由「规范化正文」使用。
     * 代码块（pre/code）原样保留；井号标题转 h2/h3（正文不产生 h1）；
     * 「- **标签**：值」转 ul/li/strong；剩余 **文字** 转 strong。
     */
    public static function normalizeBody($html)
    {
        if ($html === '') {
            return '';
        }
        $lines = preg_split('/\R/u', $html);
        if (!is_array($lines)) {
            return $html;
        }
        $out = [];
        $lis = [];
        $flush = static function () use (&$out, &$lis) {
            if ($lis) {
                $out[] = '<ul>' . implode('', $lis) . '</ul>';
                $lis = [];
            }
        };
        $inCode = false;
        foreach ($lines as $line) {
            if ($inCode) {
                $out[] = $line;
                if (stripos($line, '</pre>') !== false || stripos($line, '</code>') !== false) {
                    $inCode = false;
                }
                continue;
            }
            if (stripos($line, '<pre') !== false || stripos($line, '<code') !== false) {
                $flush();
                $inCode = true;
                $out[] = $line;
                continue;
            }
            $core = preg_replace('/^\s*<p\b[^>]*>([\s\S]*?)<\/p>\s*$/iu', '$1', $line);
            $wrapped = $core !== null && $core !== $line;
            if ($core === null) {
                $core = $line;
            }
            if (preg_match('/^\s*#{1,2}\s+(.+?)\s*$/u', $core, $m)) {
                $flush();
                $out[] = '<h2>' . $m[1] . '</h2>';
                continue;
            }
            if (preg_match('/^\s*#{3,6}\s+(.+?)\s*$/u', $core, $m)) {
                $flush();
                $out[] = '<h3>' . $m[1] . '</h3>';
                continue;
            }
            if (preg_match('/^\s*[-*+]\s+\*\*([^*\n]{1,60})\*\*\s*([:：]?)\s*(.*?)\s*$/u', $core, $m)) {
                $lis[] = '<li><strong>' . $m[1] . '</strong>' . ($m[2] !== '' ? $m[2] : '：') . $m[3] . '</li>';
                continue;
            }
            if (preg_match('/^\s*[-*+]\s+(.+?)\s*$/u', $core, $m)) {
                $lis[] = '<li>' . $m[1] . '</li>';
                continue;
            }
            $flush();
            $core = ($__cg56_1 = preg_replace('/\*\*([^*\n]{1,80})\*\*/u', '<strong>$1</strong>', $core)) !== null ? $__cg56_1 : $core;
            $out[] = $wrapped ? '<p>' . $core . '</p>' : $core;
        }
        $flush();
        return implode("\n", $out);
    }
    /** 广告法合规细则（规则文本来自配置，供 AI 提示词与前端展示复用） */
    public static function complianceRules()
    {
        return array_values(array_filter((array) self::get('compliance.rules', [])));
    }
    /**
     * 通用广告法高风险词检测：词表 + 正则均来自规则配置，不含任何站点内容。
     * 返回去重后的命中项，供发布前检查 / 内容体检 / AI 改写复用。
     */
    /**
     * 语境白名单：把「唯一性」「唯一标识」等非广告宣传语境临时占位，
     * 避免把技术性表述误判成广告法禁词；白名单词来自规则配置。
     * 返回 [占位后的文本, 占位符 => 原文] 供检测与改写共用。
     */
    private static function complianceMask($text)
    {
        $masked = $text;
        $tokens = [];
        $i = 0;
        foreach ((array) self::get('compliance.allowed_contexts', []) as $ctx) {
            $ctx = (string) $ctx;
            if ($ctx === '' || strpos($masked, $ctx) === false) {
                continue;
            }
            $token = '__ADLAW_CTX_' . $i . '__';
            $tokens[$token] = $ctx;
            $masked = str_replace($ctx, $token, $masked);
            $i++;
        }
        return [$masked, $tokens];
    }
    public static function complianceViolations($text)
    {
        if (!(bool) self::get('compliance.enabled', true)) {
            return [];
        }
        list($masked) = self::complianceMask($text);
        $hits = [];
        foreach ((array) self::get('compliance.forbidden_words', []) as $w) {
            $w = (string) $w;
            if ($w !== '' && mb_strpos($masked, $w) !== false) {
                $hits[] = $w;
            }
        }
        foreach ((array) self::get('compliance.forbidden_patterns', []) as $p) {
            if (@preg_match((string) $p, $masked) === 1) {
                $hits[] = (string) $p;
            }
        }
        return array_values(array_unique($hits));
    }
    /** 规则兜底：按配置的替换词表改写（AI 未启用或返回仍违规时使用） */
    public static function complianceFix($html)
    {
        list($html, $tokens) = self::complianceMask($html);
        foreach ((array) self::get('compliance.replacements', []) as $from => $to) {
            $from = (string) $from;
            if ($from === '') {
                continue;
            }
            $html = str_replace($from, (string) $to, $html);
        }
        // 仅被正则命中、词表未覆盖的表述，用规则配置的中性占位替换
        $fallback = (string) self::get('compliance.pattern_replacement', '（相关表述需核实）');
        foreach ((array) self::get('compliance.forbidden_patterns', []) as $p) {
            $out = @preg_replace((string) $p, $fallback, $html);
            if (is_string($out)) {
                $html = $out;
            }
        }
        return $tokens ? strtr($html, $tokens) : $html;
    }
    /** 合规改写提示词（广告法细则来自配置） */
    public static function compliancePrompt()
    {
        $s = "\n【广告法合规规则（系统规则，必须遵守）】\n";
        $s .= '依据：' . (string) self::get('compliance.law', '中华人民共和国广告法') . "\n";
        foreach (self::complianceRules() as $r) {
            $s .= '- ' . $r . "\n";
        }
        $s .= "- 检测到的高风险词必须替换或删除，不得原样保留；其余信息保持原样\n";
        return $s;
    }
    /**
     * AI 内容优化偏好 · 行业画像表（label 用于后台下拉，hint 注入 AI 提示词）。
     * 数据来自 storage/config/ai_industries.json：新增行业只改配置，下拉、保存白名单、
     * AI 提示词三处自动同步；配置缺失或为空时回退内置最小集，保证上传即用。
     * 与 rules.json 分开存放，避免把大量行业项渲染进后台「系统规则」编辑页。
     */
    public static function aiIndustries()
    {
        static $industryCache = null;
        if ($industryCache !== null) {
            return $industryCache;
        }
        $file = Loader::root() . '/storage/config/' . self::INDUSTRY_FILE;
        $doc = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $items = is_array($doc) && is_array(isset($doc['items']) ? $doc['items'] : null) ? $doc['items'] : [];
        if ($items === []) {
            return $industryCache = self::industryDefaults();
        }
        $out = [];
        foreach ($items as $k => $v) {
            $k = (string) $k;
            $hint = is_array($v) ? trim((string) (isset($v['hint']) ? $v['hint'] : '')) : '';
            if ($k === '' || $hint === '') {
                continue;
            }
            $out[$k] = ['label' => (string) (isset($v['label']) ? $v['label'] : $k), 'hint' => $hint];
        }
        return $industryCache = $out === [] ? self::industryDefaults() : $out;
    }
    /** 配置缺失时的内置最小行业集（与旧版硬编码一致，保证平滑降级） */
    private static function industryDefaults()
    {
        return ['general' => ['label' => '通用企业站（默认）', 'hint' => '通用企业站：语气平实克制，突出服务范围、可信度与联系转化，避免夸张营销与堆砌术语。'], 'manufacturing' => ['label' => '机械制造 / 工业设备', 'hint' => '机械制造与工业设备：侧重设备型号、工艺参数、产能与交付周期、质控认证、售后备件；用词工程化、可核验。'], 'construction' => ['label' => '工程施工 / 建筑', 'hint' => '工程施工与建筑：侧重资质等级、施工案例、工期与安全规范、项目所在区域、验收标准；强调现场履约能力。'], 'trade' => ['label' => '商贸批发 / 零售', 'hint' => '商贸批发与零售：侧重品类规格、现货与库存、批发阶梯、发货时效与退换政策；突出采购决策所需信息。'], 'consulting' => ['label' => '咨询 / 专业服务', 'hint' => '咨询与专业服务：侧重方法论、行业经验、交付物与实施流程、团队资质、可量化成果；语气克制专业。']];
    }
    /** 保存时的行业白名单校验：非法值 / 空值回退配置里的默认行业 */
    public static function validIndustry($key)
    {
        $all = self::aiIndustries();
        $key = trim($key);
        if ($key !== '' && isset($all[$key])) {
            return $key;
        }
        return isset($all['general']) ? 'general' : (string) array_key_first($all);
    }
    public static function industryLabel($key)
    {
        $all = self::aiIndustries();
        return (string) (isset($all[$key]['label']) ? $all[$key]['label'] : $key);
    }
    public static function industryHint($key)
    {
        $all = self::aiIndustries();
        $k = self::validIndustry($key);
        return (string) (isset($all[$k]['hint']) ? $all[$k]['hint'] : '');
    }
    /* ===== GEO 基础信息 · 行业归一（GB/T 4754 标准门类 + 可配置别名） =====
     * 单一真源：storage/config/industries.json。AI / 迁移写入的自由文本行业名在此归一，
     * 无法归类时原样返回（绝不丢数据）；后台下拉与 AI 提示词都从本组方法消费。
     * 与 ai_prompts / 广告法合规完全无关，不做任何行业内容限制。
     */
    /** 读取标准门类数据与归一规则（配置缺失时降级为空配置，不白屏） */
    public static function industryStandardConfig()
    {
        static $stdCache = null;
        if ($stdCache !== null) {
            return $stdCache;
        }
        $file = Loader::root() . '/storage/config/' . self::STANDARD_INDUSTRY_FILE;
        $doc = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        if (!is_array($doc)) {
            $doc = [];
        }
        $items = [];
        foreach ((array) (isset($doc['items']) ? $doc['items'] : []) as $it) {
            if (!is_array($it)) {
                continue;
            }
            $code = trim((string) (isset($it['code']) ? $it['code'] : ''));
            $name = trim((string) (isset($it['name']) ? $it['name'] : ''));
            if ($code !== '' && $name !== '') {
                $items[] = ['code' => $code, 'name' => $name];
            }
        }
        $norm = is_array(isset($doc['normalize']) ? $doc['normalize'] : null) ? $doc['normalize'] : [];
        return $stdCache = ['version' => (string) (isset($doc['version']) ? $doc['version'] : ''), 'items' => $items, 'normalize' => $norm];
    }
    /** 标准门类列表：[['code'=>'C','name'=>'制造业'], ...] */
    public static function industryStandards()
    {
        return self::industryStandardConfig()['items'];
    }
    public static function industryAllowCustom()
    {
        return (bool) (($__cg56_2 = self::industryStandardConfig()['normalize']) !== null && isset($__cg56_2['allow_custom']) ? $__cg56_2['allow_custom'] : true);
    }
    public static function industryCustomLabel()
    {
        return (string) (($__cg56_3 = self::industryStandardConfig()['normalize']) !== null && isset($__cg56_3['custom_label']) ? $__cg56_3['custom_label'] : '自定义 / 手动填写');
    }
    public static function industryCustomHint()
    {
        return (string) (($__cg56_4 = self::industryStandardConfig()['normalize']) !== null && isset($__cg56_4['custom_hint']) ? $__cg56_4['custom_hint'] : '');
    }
    /** 去掉 "C · 制造业" 这类历史代码前缀 */
    private static function industryBareName($value)
    {
        return (string) preg_replace('/^[A-Ta-t]\s*[·\-—:：]?\s*/u', '', trim($value));
    }
    /** 是否已是标准门类（名称或代码） */
    public static function isStandardIndustry($value)
    {
        $bare = self::industryBareName($value);
        if ($bare === '') {
            return false;
        }
        foreach (self::industryStandards() as $it) {
            if ($bare === $it['name'] || strtoupper($bare) === strtoupper($it['code'])) {
                return true;
            }
        }
        return false;
    }
    /** 自由文本行业 → 标准门类名称；无法归类原样返回，绝不丢数据 */
    public static function normalizeIndustry($value)
    {
        $v = trim($value);
        if ($v === '') {
            return '';
        }
        $cfg = self::industryStandardConfig();
        $items = $cfg['items'];
        $bare = self::industryBareName($v);
        foreach ($items as $it) {
            if ($bare === $it['name'] || strtoupper($bare) === strtoupper($it['code'])) {
                return $it['name'];
            }
        }
        $norm = $cfg['normalize'];
        if (empty($norm['enabled'])) {
            return $v;
        }
        $aliases = (array) (isset($norm['aliases']) ? $norm['aliases'] : []);
        $keys = array_map('strval', array_keys($aliases));
        // 长关键词优先，避免「机械」抢在「食品机械」之前命中
        usort($keys, static function ($a, $b) {
            return ($__sp56_a_5 = mb_strlen($b)) === ($__sp56_b_6 = mb_strlen($a)) ? 0 : ($__sp56_a_5 < $__sp56_b_6 ? -1 : 1);
        });
        foreach ($keys as $alias) {
            if ($alias === '' || mb_strpos($v, $alias) === false) {
                continue;
            }
            $target = (string) $aliases[$alias];
            foreach ($items as $it) {
                if ($target === $it['code'] || $target === $it['name']) {
                    return $it['name'];
                }
            }
        }
        return $v;
    }
    /** 非标准值的建议门类（已是标准或无法归类时返回空串，供后台一键采用） */
    public static function industrySuggestion($value)
    {
        $v = trim($value);
        if ($v === '' || self::isStandardIndustry($v)) {
            return '';
        }
        $std = self::normalizeIndustry($v);
        return $std !== $v && self::isStandardIndustry($std) ? $std : '';
    }
    /** AI 输出 site.industry 时的约束提示词：门类清单由分类数据自动生成，无硬编码站点内容 */
    public static function industryPrompt()
    {
        $cfg = self::industryStandardConfig();
        $norm = $cfg['normalize'];
        if (empty($norm['enabled']) || $cfg['items'] === []) {
            return '';
        }
        $names = [];
        foreach ($cfg['items'] as $it) {
            $names[] = $it['code'] . ' ' . $it['name'];
        }
        return "【行业字段规则（系统自动生成）】\n" . (string) (isset($norm['ai_output_rule']) ? $norm['ai_output_rule'] : 'site.industry 只能输出标准门类名称。') . "\n" . "可选门类：" . implode('；', $names) . "。\n";
    }
    /* ===== 按标题生成 slug（规则 / AI 提示词单一真源） =====
     * 配置：storage/config/slug_rules.json。ASCII 标题直接按规则规范化（离线可用）；
     * 中文标题由 AI 依据配置里的提示词生成英文 slug；配置缺失时用内置最小规则，不白屏。
     * 与广告法合规、行业归一同属「通用能力」，不含任何具体站点内容。
     */
    public static function slugConfig()
    {
        static $slugCache = null;
        if ($slugCache !== null) {
            return $slugCache;
        }
        $file = Loader::root() . '/storage/config/' . self::SLUG_FILE;
        $doc = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        if (!is_array($doc)) {
            $doc = [];
        }
        $rules = array_values(array_filter(array_map('strval', (array) (isset($doc['rules']) ? $doc['rules'] : [])), 'strlen'));
        if ($rules === []) {
            $rules = ['把页面标题转换为简短、可读、SEO 友好的英文链接标识 slug', '只用小写英文字母、数字和连字符，长度 3–60 字符', '只输出 slug 本身，不要解释文字或代码块'];
        }
        $len = (int) (isset($doc['max_length']) ? $doc['max_length'] : 60);
        if ($len < 10 || $len > 120) {
            $len = 60;
        }
        return $slugCache = ['rules' => $rules, 'max' => $len, 'fallback' => (string) (isset($doc['fallback_message']) ? $doc['fallback_message'] : '中文标题需先配置 AI，或手动填写 slug')];
    }
    /** 标题 / AI 返回文本 → 安全 slug（纯 ASCII 规则，前后端同构） */
    public static function slugFromTitle($text)
    {
        $max = (int) self::slugConfig()['max'];
        $s = strtolower(trim($text));
        $s = (string) preg_replace('/[^a-z0-9]+/', '-', $s);
        $s = trim($s, '-');
        if (strlen($s) > $max) {
            $s = rtrim(substr($s, 0, $max), '-');
        }
        return $s;
    }
    /** 中文标题走 AI 时的提示词（规则条目由配置生成） */
    public static function slugPrompt($title, $type = '')
    {
        $cfg = self::slugConfig();
        $s = "任务：为企业官网页面生成链接标识 slug。\n【输出要求】\n";
        foreach ($cfg['rules'] as $r) {
            $s .= '- ' . $r . "\n";
        }
        $s .= "\n【页面类型】" . ($type !== '' ? $type : 'page') . "\n【页面标题】" . mb_substr($title, 0, 200) . "\n";
        return $s;
    }
    public static function slugFallbackMessage()
    {
        return (string) self::slugConfig()['fallback'];
    }
    public static function hubLabel($key, $fallback = '')
    {
        $v = self::get('hub_labels.' . $key, '');
        return $v !== '' ? (string) $v : $fallback;
    }
}