<?php

namespace Mini;

/**
 * 内链自动关联与建议。
 *
 * 四大能力（全部纯计算 + 纯文件读取，零数据库、零外部依赖）：
 *   1. suggestions()    扫描正文关键词 → 匹配站内其它页面 → 生成「可一键插入」的链接建议
 *   2. inbound()        扫描站内其它页面 → 找出已指向当前页的反向内链
 *   3. insert()/unwrap() 在正文中定位关键词并包裹链接，**不破坏原文格式、不破坏段落、可撤销**
 *   4. relatedByTags()  按 tags 匹配同标签页面 → 前台「相关推荐」（最多 N 条）
 *
 * 关键设计（与既有约束一致）：
 *   - 纯文件存储：只读 storage/content/*.md 与 storage/config/site.json，绝不写盘；
 *   - 空值静默：无匹配时一律返回空数组，由调用方决定是否输出（不产生空标签/空区块）；
 *   - 插入安全：只在「文本节点」内包裹链接，绝不拆分块级标签；已有链接处不重复插入；
 *     HTML 正文插 <a href>，Markdown 正文插 [词](链接)，两种形态都保持原文其余字节不变；
 *   - 路径单一真源：pathFor() 与 Router::entryPath() 同源，避免两处字面量漂移。
 */
final class InternalLink
{
    /** 前台「相关推荐」最多条数 */
    const RELATED_LIMIT = 5;
    /** 后台「相关页面建议」最多条数 */
    const SUGGEST_LIMIT = 8;
    /** 人工确认关联持久化文件（B10）；仅用户确认后写入，关键词建议不自动落库 */
    const RELATIONS_FILE = 'relations.json';
    /** 关键词最小长度（中文按字，拉丁按字符） */
    const MIN_TERM_LEN = 2;
    /** 关键词前缀收窄的最小长度 */
    const MIN_PREFIX_LEN = 4;
    // ==================== 路径 ====================
    /**
     * 页面路径（与 Router::entryPath 同源；Router 已改为委托本方法）。
     * 与原实现逐分支一致：home→''、contact→'contact'、faq→'faq'、product/service/case/article→类型前缀，
     * page→'page/{slug}'（slug=contact 时规范化为 'contact'）。
     */
    public static function pathFor($entry)
    {
        $slug = (string) (isset($entry['slug']) ? $entry['slug'] : '');
        switch ((string) (isset($entry['type']) ? $entry['type'] : '')) {
            case 'home':
                return '';
            case 'contact':
                return 'contact';
            case 'faq':
                return 'faq';
            case 'product':
                return 'product/' . $slug;
            case 'service':
                return 'service/' . $slug;
            case 'case':
                return 'case/' . $slug;
            case 'article':
                return 'article/' . $slug;
            // 单页 contact 规范路由是 /contact（resolve 特判），而非 /page/contact
            case 'page':
                return $slug === 'contact' ? 'contact' : 'page/' . $slug;
            default:
                return 'page/' . $slug;
        }
    }
    /**
     * 页面路径别名集合（内链匹配用）。
     * /about 与 /page/about 视为同一页；首页额外接受 /index.php 与 /。
     */
    public static function pathAliases($entry)
    {
        $path = self::pathFor($entry);
        $slug = (string) (isset($entry['slug']) ? $entry['slug'] : '');
        $type = (string) (isset($entry['type']) ? $entry['type'] : '');
        $set = [$path];
        if ($slug !== '' && !in_array($slug, $set, true)) {
            $set[] = $slug;
        }
        if ($type === 'page' && $slug !== '' && $slug !== 'contact') {
            $set[] = 'page/' . $slug;
        }
        if ($path === 'contact') {
            $set[] = 'page/contact';
        }
        if ($path === '') {
            $set[] = 'index';
            $set[] = 'index.php';
        }
        return array_values(array_unique($set));
    }
    /**
     * 归一化链接地址 → 站内路径（用于内链匹配）。
     * 去查询串/锚点、去站点子目录前缀、去 .html 后缀、去首尾斜杠；外链返回空串。
     */
    public static function normalizeHref($href, $base = '')
    {
        $h = trim($href);
        if ($h === '') {
            return '';
        }
        $h = (string) (($__cg56_1 = preg_replace('/[?#].*$/', '', $h)) !== null ? $__cg56_1 : $h);
        if ($h === '') {
            return '';
        }
        // 外链 / 协议相对 → 不参与站内匹配
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $h) || str_starts_with($h, '//')) {
            return '';
        }
        $base = trim((string) $base, '/');
        if ($base !== '') {
            $b = '/' . $base;
            if (str_starts_with($h, $b)) {
                $h = substr($h, strlen($b));
            }
        }
        $h = ltrim($h, '/');
        $h = (string) (($__cg56_2 = preg_replace('#\.html?$#i', '', $h)) !== null ? $__cg56_2 : $h);
        return rtrim($h, '/');
    }
    // ==================== 关键词建议 ====================
    /**
     * 扫描正文关键词 → 匹配站内其它页面 → 返回可一键插入的链接建议。
     *
     * @param string $body        当前页面正文（HTML 或 Markdown 均可）
     * @param array  $index       内容索引 Cache::index()
     * @param string $currentFile 当前编辑中的内容文件（相对 storage/content），用于排除自身
     *
     * @return array 每项：file/title/type/path/keyword/count/score/linked
     */
    public static function suggestions($body, $index, $currentFile = '')
    {
        if (trim($body) === '' || !$index) {
            return [];
        }
        $isHtml = MarkdownFrontmatter::looksLikeHtml($body);
        $linked = self::linkedPaths($body);
        $stop = self::stopWords();
        $out = [];
        foreach ($index as $en) {
            $file = (string) (isset($en['file']) ? $en['file'] : '');
            if ($file === '' || $currentFile !== '' && $file === $currentFile) {
                continue;
            }
            $type = (string) (isset($en['type']) ? $en['type'] : '');
            // 首页与 FAQ 不作为内链目标（无独立商业价值 / 避免噪声）
            if ($type === 'home' || $type === 'faq') {
                continue;
            }
            $bestKw = '';
            $bestTotal = 0;
            $bestInsert = 0;
            $bestScore = 0;
            foreach (self::termsOf($en, $stop) as $t) {
                $hit = self::bestKeyword($body, (string) $t['term'], $isHtml);
                if ($hit['total'] === 0) {
                    continue;
                }
                $score = (int) $t['weight'] * (int) $hit['total'] * min(mb_strlen((string) $hit['keyword']), 8);
                if ($bestKw === '' || $score > $bestScore) {
                    $bestKw = (string) $hit['keyword'];
                    $bestTotal = (int) $hit['total'];
                    $bestInsert = (int) $hit['insertable'];
                    $bestScore = $score;
                }
            }
            if ($bestKw === '') {
                continue;
            }
            $path = self::pathFor($en);
            $slug = (string) (isset($en['slug']) ? $en['slug'] : '');
            $isLinked = in_array($path, $linked, true) || $slug !== '' && in_array($slug, $linked, true);
            // 关键词只出现在「指向其它页面的链接」内部 → 无处可插（避免嵌套 a 标签），跳过
            if ($bestInsert === 0 && !$isLinked) {
                continue;
            }
            $out[] = ['file' => $file, 'title' => (string) (isset($en['title']) ? $en['title'] : ''), 'type' => $type, 'path' => $path, 'keyword' => $bestKw, 'count' => $bestInsert, 'total' => $bestTotal, 'score' => $bestScore, 'linked' => $isLinked];
        }
        usort($out, static function ($a, $b) {
            return (($b['score'] === $a['score'] ? 0 : ($b['score'] < $a['score'] ? -1 : 1)) ? $b['score'] === $a['score'] ? 0 : ($b['score'] < $a['score'] ? -1 : 1) : ($b['count'] === $a['count'] ? 0 : ($b['count'] < $a['count'] ? -1 : 1))) ? ($b['score'] === $a['score'] ? 0 : ($b['score'] < $a['score'] ? -1 : 1)) ? $b['score'] === $a['score'] ? 0 : ($b['score'] < $a['score'] ? -1 : 1) : ($b['count'] === $a['count'] ? 0 : ($b['count'] < $a['count'] ? -1 : 1)) : strcmp((string) $a['file'], (string) $b['file']);
        });
        return array_slice($out, 0, self::SUGGEST_LIMIT);
    }
    /**
     * 反向内链：扫描站内其它页面，找出已指向当前页的链接。
     *
     * @return array 每项：file/title/path/count
     */
    public static function inbound($file, $index)
    {
        if ($file === '' || !$index) {
            return [];
        }
        $self = null;
        foreach ($index as $en) {
            if ((string) (isset($en['file']) ? $en['file'] : '') === $file) {
                $self = $en;
                break;
            }
        }
        if ($self === null) {
            return [];
        }
        $aliases = self::pathAliases($self);
        $out = [];
        foreach ($index as $en) {
            $f = (string) (isset($en['file']) ? $en['file'] : '');
            if ($f === '' || $f === $file) {
                continue;
            }
            $body = FileWriter::read('content', $f);
            if ($body === '') {
                continue;
            }
            $count = 0;
            foreach (self::hrefsIn($body) as $h) {
                $n = self::normalizeHref($h);
                if ($n !== '' && in_array($n, $aliases, true)) {
                    $count++;
                }
            }
            if ($count > 0) {
                $out[] = ['file' => $f, 'title' => (string) (isset($en['title']) ? $en['title'] : ''), 'path' => self::pathFor($en), 'count' => $count];
            }
        }
        usort($out, static function ($a, $b) {
            return $b['count'] === $a['count'] ? 0 : ($b['count'] < $a['count'] ? -1 : 1);
        });
        return $out;
    }
    /**
     * 前台「相关推荐」：按 tags 匹配同标签页面，最多 $limit 条。
     * 无标签 / 无匹配时返回空数组（调用方据此不输出任何区块）。
     */
    public static function relatedByTags($meta, $index, $limit = self::RELATED_LIMIT)
    {
        $tags = [];
        foreach ((array) (isset($meta['tags']) ? $meta['tags'] : []) as $t) {
            $t = trim((string) $t);
            if ($t !== '') {
                $tags[] = $t;
            }
        }
        if (!$tags || !$index) {
            return [];
        }
        $slug = (string) (isset($meta['slug']) ? $meta['slug'] : '');
        $type = (string) (isset($meta['type']) ? $meta['type'] : '');
        $out = [];
        foreach ($index as $en) {
            $eType = (string) (isset($en['type']) ? $en['type'] : '');
            $eSlug = (string) (isset($en['slug']) ? $en['slug'] : '');
            if ($eType === 'home') {
                continue;
            }
            // 排除自身
            if ($slug !== '' && $eSlug === $slug && $eType === $type) {
                continue;
            }
            $eTags = array_map('strval', (array) (isset($en['tags']) ? $en['tags'] : []));
            $shared = array_values(array_intersect($tags, $eTags));
            if (!$shared) {
                continue;
            }
            $out[] = ['title' => (string) (isset($en['title']) ? $en['title'] : ''), 'summary' => (string) (isset($en['summary']) ? $en['summary'] : ''), 'path' => self::pathFor($en), 'type' => $eType, 'tags' => $eTags, 'shared' => $shared, '_mtime' => (int) (isset($en['mtime']) ? $en['mtime'] : 0)];
        }
        usort($out, static function ($a, $b) {
            return (($__sp56_a_3 = count($b['shared'])) === ($__sp56_b_4 = count($a['shared'])) ? 0 : ($__sp56_a_3 < $__sp56_b_4 ? -1 : 1)) ? ($__sp56_a_3 = count($b['shared'])) === ($__sp56_b_4 = count($a['shared'])) ? 0 : ($__sp56_a_3 < $__sp56_b_4 ? -1 : 1) : ($b['_mtime'] === $a['_mtime'] ? 0 : ($b['_mtime'] < $a['_mtime'] ? -1 : 1));
        });
        $out = array_slice($out, 0, max(0, $limit));
        foreach ($out as &$it) {
            unset($it['_mtime']);
        }
        unset($it);
        return $out;
    }
    // ==================== 插入 / 撤销 ====================
    /**
     * 在正文中定位关键词并包裹链接。
     *
     * - HTML 正文 → <a href="...">关键词</a>
     * - Markdown 正文 → [关键词](链接)
     * - 只在文本节点内包裹：不拆分块级标签、不破坏段落、原文其余字节完全不变；
     * - 已存在于 <a> 内部或 Markdown 链接内部的关键词不重复插入。
     *
     * @param int  $max 最多插入几处；0 = 全部可插入位置（默认一次性包裹全文同词）
     *
     * @return array body/count/mode/href
     */
    public static function insert($body, $keyword, $href, $max = 0)
    {
        $isHtml = MarkdownFrontmatter::looksLikeHtml($body);
        $mode = $isHtml ? 'html' : 'markdown';
        $href = self::safeHref($href);
        $keyword = trim($keyword);
        if ($href === '' || $keyword === '') {
            return ['body' => $body, 'count' => 0, 'mode' => $mode, 'href' => $href];
        }
        $occ = self::findOccurrences($body, $keyword, $isHtml);
        if (!$occ) {
            return ['body' => $body, 'count' => 0, 'mode' => $mode, 'href' => $href];
        }
        if ($max > 0) {
            $occ = array_slice($occ, 0, $max);
        }
        $new = $body;
        foreach (array_reverse($occ) as $o) {
            $s = (int) $o[0];
            $l = (int) $o[1];
            $text = substr($body, $s, $l);
            $rep = $isHtml ? '<a href="' . self::esc($href) . '">' . $text . '</a>' : '[' . $text . '](' . str_replace(')', '%29', $href) . ')';
            $new = substr($new, 0, $s) . $rep . substr($new, $s + $l);
        }
        return ['body' => $new, 'count' => count($occ), 'mode' => $mode, 'href' => $href];
    }
    /**
     * 撤销：把指向指定地址的链接还原为纯文本（HTML 正文）。
     *
     * @return array body/count
     */
    public static function unwrap($body, $href)
    {
        $target = self::safeHref($href);
        if ($target === '' || $body === '') {
            return ['body' => $body, 'count' => 0];
        }
        $count = 0;
        $out = preg_replace_callback('#<a\b([^>]*)>(.*?)</a>#is', static function ($m) use ($target, &$count) {
            if (preg_match('#href\s*=\s*("|\')(.*?)\1#is', $m[1], $h)) {
                $cur = trim(html_entity_decode((string) $h[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                if ($cur === $target) {
                    $count++;
                    return $m[2];
                }
            }
            return $m[0];
        }, $body);
        return ['body' => is_string($out) ? $out : $body, 'count' => $count];
    }
    // ==================== 内部工具 ====================
    /**
     * 在正文中查找关键词出现位置（字节偏移 + 长度）。
     *
     * @param bool $respectProtected true=跳过受保护区域（标签内 / 已有链接内），只返回「可插入」的位置；
     *                              false=返回全部出现位置（用于判断「是否提到过」）
     *
     * @return array [[start, len], ...]
     */
    private static function findOccurrences($body, $keyword, $isHtml, $respectProtected = true)
    {
        if ($body === '' || $keyword === '') {
            return [];
        }
        $ranges = $respectProtected ? self::protectedRanges($body, $isHtml) : [];
        $re = '/' . preg_quote($keyword, '/') . '/iu';
        if (!preg_match_all($re, $body, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $out = [];
        foreach ($m[0] as $hit) {
            $start = (int) $hit[1];
            $len = strlen((string) $hit[0]);
            if (self::overlaps($ranges, $start, $start + $len)) {
                continue;
            }
            $out[] = [$start, $len];
        }
        return $out;
    }
    /**
     * 受保护区域（不可插入链接的字节区间）：
     * - HTML：所有标签本身 + 已有 <a>…</a> 的整段；
     * - Markdown：代码块 + 已有链接/图片语法。
     */
    private static function protectedRanges($body, $isHtml)
    {
        $ranges = [];
        $add = static function ($m) use (&$ranges) {
            foreach ($m[0] as $x) {
                $ranges[] = [(int) $x[1], (int) $x[1] + strlen((string) $x[0])];
            }
        };
        if ($isHtml) {
            if (preg_match_all('#<a\b[^>]*>.*?</a>#is', $body, $m, PREG_OFFSET_CAPTURE)) {
                $add($m);
            }
            if (preg_match_all('#<[^>]*>#s', $body, $m, PREG_OFFSET_CAPTURE)) {
                $add($m);
            }
        } else {
            if (preg_match_all('#```.*?```#s', $body, $m, PREG_OFFSET_CAPTURE)) {
                $add($m);
            }
            if (preg_match_all('#!?\[[^\]]*\]\([^)]*\)#', $body, $m, PREG_OFFSET_CAPTURE)) {
                $add($m);
            }
        }
        return $ranges;
    }
    /** 区间是否与受保护区域相交 */
    private static function overlaps($ranges, $start, $end)
    {
        foreach ($ranges as $r) {
            if ($start < $r[1] && $end > $r[0]) {
                return true;
            }
        }
        return false;
    }
    /**
     * 关键词最佳匹配：整词优先；整词未命中时按前缀收窄（仍保留语义核心）。
     *
     * @return array keyword/total（正文出现总次数）/insertable（可插入链接的次数）
     */
    private static function bestKeyword($body, $term, $isHtml)
    {
        $term = trim($term);
        $none = ['keyword' => '', 'total' => 0, 'insertable' => 0];
        if ($term === '') {
            return $none;
        }
        $all = self::findOccurrences($body, $term, $isHtml, false);
        if ($all) {
            $ins = self::findOccurrences($body, $term, $isHtml, true);
            return ['keyword' => $term, 'total' => count($all), 'insertable' => count($ins)];
        }
        $len = mb_strlen($term);
        if ($len <= self::MIN_PREFIX_LEN) {
            return $none;
        }
        $tries = 0;
        for ($n = $len - 1; $n >= self::MIN_PREFIX_LEN && $tries < 6; $n--, $tries++) {
            $pre = mb_substr($term, 0, $n);
            $a = self::findOccurrences($body, $pre, $isHtml, false);
            if ($a) {
                $i = self::findOccurrences($body, $pre, $isHtml, true);
                return ['keyword' => $pre, 'total' => count($a), 'insertable' => count($i)];
            }
        }
        return $none;
    }
    /**
     * 目标页的可匹配词表：标题切分词（权重 3）+ 标签（权重 4）+ 摘要片段（权重 1）。
     */
    private static function termsOf($en, $stop)
    {
        $out = [];
        $title = trim((string) (isset($en['title']) ? $en['title'] : ''));
        foreach (self::splitTerms($title) as $t) {
            if (self::isUsableTerm($t) && !in_array($t, $stop, true)) {
                $out[] = ['term' => $t, 'weight' => 3];
            }
        }
        foreach ((array) (isset($en['tags']) ? $en['tags'] : []) as $tg) {
            $t = trim((string) $tg);
            if ($t !== '' && !in_array($t, $stop, true)) {
                $out[] = ['term' => $t, 'weight' => 4];
            }
        }
        $summary = trim((string) (isset($en['summary']) ? $en['summary'] : ''));
        if ($summary !== '') {
            $segs = preg_split('/[，。；、,;:\n\r]+/u', $summary) ? preg_split('/[，。；、,;:\n\r]+/u', $summary) : [];
            $i = 0;
            foreach ($segs as $s) {
                if ($i++ >= 5) {
                    break;
                }
                $s = trim($s);
                $n = mb_strlen($s);
                if ($n >= 4 && $n <= 24 && !in_array($s, $stop, true)) {
                    $out[] = ['term' => $s, 'weight' => 1];
                }
            }
        }
        return $out;
    }
    /** 标题切词：按常见分隔符拆分 */
    private static function splitTerms($s)
    {
        if (trim($s) === '') {
            return [];
        }
        $parts = preg_split('/[_|、,，;；\/\\\\+·\-–—]+/u', $s) ? preg_split('/[_|、,，;；\/\\\\+·\-–—]+/u', $s) : [];
        $out = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p !== '') {
                $out[] = $p;
            }
        }
        return $out;
    }
    /** 词是否可用（中文 ≥2 字；含拉丁字符 ≥3 字符） */
    private static function isUsableTerm($t)
    {
        $n = mb_strlen($t);
        if ($n < self::MIN_TERM_LEN) {
            return false;
        }
        if (preg_match('/^\p{Han}+$/u', $t)) {
            return $n >= 2;
        }
        return $n >= 3;
    }
    /** 停用词：站点名 / 公司名 / 行业 / 通用导航词 */
    private static function stopWords()
    {
        $stop = ['首页', '关于我们', '联系我们', '常见问题', '更多', '详情', '产品中心', '服务介绍', '客户案例', '资讯动态'];
        try {
            $site = (new Config())->get('site');
            $candidates = [(string) (isset($site['name']) ? $site['name'] : ''), (string) (isset($site['company']['name']) ? $site['company']['name'] : ''), (string) (isset($site['company']['industry']) ? $site['company']['industry'] : '')];
            foreach ($candidates as $w) {
                $w = trim($w);
                if ($w !== '') {
                    $stop[] = $w;
                    // 公司名常见后缀（如「…有限公司」）单独剔除，避免污染匹配
                    foreach (['有限公司', '股份有限公司', '有限责任公司'] as $suf) {
                        if (str_ends_with($w, $suf) && mb_strlen($w) > mb_strlen($suf) + 2) {
                            $stop[] = mb_substr($w, 0, mb_strlen($w) - mb_strlen($suf));
                        }
                    }
                }
            }
        } catch (\Throwable $ex) {
            // 配置不可读时用默认停用词，不影响主流程
        }
        return array_values(array_unique($stop));
    }
    /** 提取正文中的所有链接地址（HTML href + Markdown 链接） */
    private static function hrefsIn($body)
    {
        $out = [];
        if (preg_match_all('#<a\b[^>]*?href\s*=\s*("|\')(.*?)\1#is', $body, $m)) {
            foreach ($m[2] as $h) {
                $out[] = html_entity_decode((string) $h, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        if (preg_match_all('#(?<!!)\[[^\]]*\]\(([^)\s]+)#', $body, $m2)) {
            foreach ($m2[1] as $h) {
                $out[] = (string) $h;
            }
        }
        return $out;
    }
    /** 正文中已链接到的站内路径集合 */
    private static function linkedPaths($body)
    {
        $out = [];
        foreach (self::hrefsIn($body) as $h) {
            $n = self::normalizeHref($h);
            if ($n !== '') {
                $out[] = $n;
            }
        }
        return array_values(array_unique($out));
    }
    /** 链接地址安全校验：仅允许站内相对路径与 http/https */
    private static function safeHref($href)
    {
        $h = trim($href);
        if ($h === '') {
            return '';
        }
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $h)) {
            return preg_match('#^https?://#i', $h) ? $h : '';
        }
        if (str_starts_with($h, '//')) {
            return '';
        }
        return $h;
    }
    private static function esc($s)
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    // ==================== B10 人工确认关联（持久化，纯文件） ====================
    /**
     * 读取已确认关联列表。
     * 每项：{source, target, keyword, cross_type, confirmed_at}
     * source/target 均为内容文件相对路径（与 index[].file 同源）；cross_type 标记是否跨类型（product↔article 等）。
     */
    public static function relations()
    {
        $raw = FileWriter::read('config', self::RELATIONS_FILE);
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['relations']) || !is_array($data['relations'])) {
            return [];
        }
        $out = [];
        foreach ($data['relations'] as $r) {
            if (!is_array($r)) {
                continue;
            }
            $src = trim((string) (isset($r['source']) ? $r['source'] : ''));
            $tgt = trim((string) (isset($r['target']) ? $r['target'] : ''));
            if ($src === '' || $tgt === '') {
                continue;
            }
            $out[] = ['source' => $src, 'target' => $tgt, 'keyword' => trim((string) (isset($r['keyword']) ? $r['keyword'] : '')), 'cross_type' => !empty($r['cross_type']), 'confirmed_at' => trim((string) (isset($r['confirmed_at']) ? $r['confirmed_at'] : ''))];
        }
        return $out;
    }
    /** 某内容文件相关的已确认关联（作为 source 或 target），供编辑页展示 */
    public static function relationsFor($file)
    {
        $file = trim($file);
        if ($file === '') {
            return [];
        }
        $out = [];
        foreach (self::relations() as $r) {
            if ($r['source'] === $file || $r['target'] === $file) {
                $out[] = $r;
            }
        }
        return $out;
    }
    /** 判断是否已确认 source→target 关联（幂等去重） */
    public static function isConfirmed($source, $target)
    {
        $source = trim($source);
        $target = trim($target);
        foreach (self::relations() as $r) {
            if ($r['source'] === $source && $r['target'] === $target) {
                return true;
            }
        }
        return false;
    }
    /**
     * 确认一条关联（幂等；写 storage/config/relations.json）。
     * $index 用于判定 cross_type（source/target 两页 type 不同即为跨类型）。
     * 返回 true=已存在或新写入成功；source/target 为空或相同返回 false。
     */
    public static function confirmRelation($source, $target, $keyword, $index = [])
    {
        $source = trim($source);
        $target = trim($target);
        if ($source === '' || $target === '' || $source === $target) {
            return false;
        }
        if (self::isConfirmed($source, $target)) {
            return true;
        }
        $typeOf = static function ($file) use ($index) {
            foreach ($index as $en) {
                if ((string) (isset($en['file']) ? $en['file'] : '') === $file) {
                    return (string) (isset($en['type']) ? $en['type'] : '');
                }
            }
            return '';
        };
        $srcType = $typeOf($source);
        $tgtType = $typeOf($target);
        $data = json_decode(FileWriter::read('config', self::RELATIONS_FILE), true);
        if (!is_array($data) || !isset($data['relations']) || !is_array($data['relations'])) {
            $data = ['version' => '1.0', '_note' => '人工确认的内链关联（B10）。仅用户点击确认后写入；关键词自动建议不落库。', 'relations' => []];
        }
        $data['relations'][] = ['source' => $source, 'target' => $target, 'keyword' => mb_substr(trim($keyword), 0, 60), 'cross_type' => $srcType !== '' && $tgtType !== '' && $srcType !== $tgtType, 'confirmed_at' => date('Y-m-d H:i:s')];
        FileWriter::writeJson('config', self::RELATIONS_FILE, $data);
        return true;
    }
    /** 撤销一条确认关联（按 source + target 精确匹配）；返回是否确实删除 */
    public static function removeRelation($source, $target)
    {
        $source = trim($source);
        $target = trim($target);
        $data = json_decode(FileWriter::read('config', self::RELATIONS_FILE), true);
        if (!is_array($data) || !isset($data['relations']) || !is_array($data['relations'])) {
            return false;
        }
        $before = count($data['relations']);
        $kept = [];
        foreach ($data['relations'] as $r) {
            if (is_array($r) && (string) (isset($r['source']) ? $r['source'] : '') === $source && (string) (isset($r['target']) ? $r['target'] : '') === $target) {
                continue;
            }
            $kept[] = $r;
        }
        if (count($kept) === $before) {
            return false;
        }
        $data['relations'] = array_values($kept);
        FileWriter::writeJson('config', self::RELATIONS_FILE, $data);
        return true;
    }
}