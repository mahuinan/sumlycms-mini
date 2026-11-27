<?php
declare(strict_types=1);

namespace Mini;

/**
 * 页面 SEO 健康度检测引擎（纯计算，零 IO、零外部依赖）。
 *
 * 6 项检测（每项满分 20，总分按比例归一化到 100）：
 *   1. 标题      20-60 字符 · 含核心关键词 · 不堆砌
 *   2. Meta描述  50-160 字符 · 含价值主张 + 召唤行动
 *   3. H1 唯一性 页面正文不得再出现 <h1>（模板已输出唯一 H1）
 *   4. 图片 Alt  正文内 img 空 alt 比例
 *   5. 关键词密度 正文自然出现目标关键词 2-3 次
 *   6. GEO 完整度 页面级服务地区/地区关键词已标注，或全局已配置服务地区
 *
 * 状态：pass ✓通过 / warn ⚠️建议 / error ❌需完善
 * 空字段不报错、不阻断保存：所有检测对空输入返回 error 而非抛异常。
 */
final class SeoAudit
{
    public const STATUS_PASS  = 'pass';
    public const STATUS_WARN  = 'warn';
    public const STATUS_ERROR = 'error';

    /** 召唤行动词表：Meta 描述需至少含其一 */
    private const CTA_WORDS = [
        '咨询', '报价', '联系', '获取', '了解更多', '预约', '试用', '下载',
        '方案', '留言', '索取', '免费', '服务', '支持', '合作', '对比',
    ];

    /** 各检测项满分 */
    private const ITEM_MAX = 20;
    private const SCORE_WARN = 12;
    private const SCORE_ERROR = 4;

    /**
     * 体检入口
     *
     * @param array  $meta  页面 frontmatter（title/summary/tags/geo_keywords）
     * @param string $bodyHtml 正文（HTML 或 Markdown 均可）
     * @param array  $site  站点配置（取 company.name / company.industry 兜底关键词）
     */
    public static function audit(array $meta, string $bodyHtml, array $site = []): array
    {
        $keywords = self::keywords($meta, $site);
        $text = self::plainText($bodyHtml);

        $items = [
            self::checkTitle($meta, $keywords),
            self::checkDescription($meta),
            self::checkH1($bodyHtml),
            self::checkAlt($bodyHtml),
            self::checkDensity($text, $keywords),
            self::checkGeo($meta, $site),
        ];

        $score = 0; $max = 0;
        foreach ($items as $it) {
            $score += (int) $it['score'];
            $max += self::ITEM_MAX;
        }
        // 归一化到 100 分制（6 项 ×20 = 120 → 缩放）
        $normalized = $max > 0 ? (int) round($score / $max * 100) : 0;

        return [
            'score'    => max(0, min(100, $normalized)),
            'items'    => $items,
            'keywords' => $keywords,
        ];
    }

    /**
     * 目标关键词推导：页面 geo_keywords > 页面 tags > 站点行业/名称
     * 返回最多 4 个，顺序即优先级。
     */
    public static function keywords(array $meta, array $site = []): array
    {
        $out = [];
        $gk = trim((string) ($meta['geo_keywords'] ?? ''));
        if ($gk !== '') {
            foreach (explode(',', $gk) as $k) {
                $k = trim($k);
                if ($k !== '') { $out[] = $k; }
            }
        }
        foreach ((array) ($meta['tags'] ?? []) as $t) {
            $t = trim((string) $t);
            if ($t !== '') { $out[] = $t; }
        }
        $co = $site['company'] ?? [];
        foreach (['industry', 'name'] as $k) {
            $v = trim((string) ($co[$k] ?? ''));
            if ($v !== '') { $out[] = $v; }
        }
        $out = array_values(array_unique($out));
        return array_slice($out, 0, 4);
    }

    // ---------------- 各项检测 ----------------

    private static function checkTitle(array $meta, array $keywords): array
    {
        $title = trim((string) ($meta['title'] ?? ''));
        $len = mb_strlen($title);

        if ($title === '') {
            return self::item('标题', self::STATUS_ERROR, self::SCORE_ERROR,
                '页面标题为空，搜索引擎无法识别页面主题');
        }

        // 长度
        if ($len < 20) {
            return self::item('标题', self::STATUS_WARN, self::SCORE_WARN,
                '标题仅 ' . $len . ' 字符，建议 20-60 字符（当前偏短，可能无法完整展示）');
        }
        if ($len > 60) {
            return self::item('标题', self::STATUS_WARN, self::SCORE_WARN,
                '标题 ' . $len . ' 字符，建议 20-60 字符（当前偏长，搜索结果会被截断）');
        }

        // 核心关键词覆盖
        $hit = self::firstHit($title, $keywords);
        if ($keywords !== [] && $hit === null) {
            return self::item('标题', self::STATUS_WARN, self::SCORE_WARN,
                '标题未包含核心关键词（' . implode(' / ', $keywords) . '）');
        }

        // 堆砌检测：同一关键词出现 4 次以上视为堆砌
        if ($hit !== null) {
            $n = self::countIn($title, $hit);
            if ($n >= 4) {
                return self::item('标题', self::STATUS_WARN, self::SCORE_WARN,
                    '关键词「' . $hit . '」重复 ' . $n . ' 次，存在堆砌嫌疑');
            }
        }
        return self::item('标题', self::STATUS_PASS, self::ITEM_MAX,
            '标题长度 ' . $len . ' 字符' . ($hit !== null ? '，已包含核心关键词「' . $hit . '」' : '，符合 20-60 字符规范'));
    }

    private static function checkDescription(array $meta): array
    {
        $desc = trim((string) ($meta['summary'] ?? ''));
        $len = mb_strlen($desc);

        if ($desc === '') {
            return self::item('Meta描述', self::STATUS_ERROR, self::SCORE_ERROR,
                '未填写摘要，搜索引擎将自行抓取正文首句作为描述');
        }
        if ($len < 50) {
            return self::item('Meta描述', self::STATUS_WARN, self::SCORE_WARN,
                '描述仅 ' . $len . ' 字符，建议 50-160 字符');
        }
        if ($len > 160) {
            return self::item('Meta描述', self::STATUS_WARN, self::SCORE_WARN,
                '描述 ' . $len . ' 字符，建议 50-160 字符（当前偏长）');
        }

        $cta = self::ctaHit($desc);
        if ($cta === null) {
            return self::item('Meta描述', self::STATUS_WARN, self::SCORE_WARN,
                '描述缺少召唤行动词（如 咨询/报价/联系/了解更多），点击率会偏低');
        }
        return self::item('Meta描述', self::STATUS_PASS, self::ITEM_MAX,
            '描述长度 ' . $len . ' 字符，已包含召唤行动词「' . $cta . '」');
    }

    private static function checkH1(string $body): array
    {
        $n = self::countH1($body);
        if ($n === 0) {
            return self::item('H1唯一性', self::STATUS_PASS, self::ITEM_MAX,
                '正文无额外 H1，页面唯一 H1 由模板输出');
        }
        if ($n === 1) {
            return self::item('H1唯一性', self::STATUS_WARN, self::SCORE_WARN,
                '正文出现 1 个 H1，与模板标题重复，建议改为 H2');
        }
        return self::item('H1唯一性', self::STATUS_ERROR, self::SCORE_ERROR,
            '正文出现 ' . $n . ' 个 H1，一页多个 H1 不利于 SEO 权重集中');
    }

    private static function checkAlt(string $body): array
    {
        $total = 0;
        $empty = 0;
        // HTML 图片：<img src="..." alt="...">
        if (preg_match_all('/<img\b[^>]*>/i', $body, $m)) {
            foreach ($m[0] as $tag) {
                $total++;
                if (preg_match('/\balt\s*=\s*"([^"]*)"/i', $tag, $am)) {
                    if (trim($am[1]) === '') { $empty++; }
                } else {
                    $empty++;
                }
            }
        }
        // Markdown 图片：![alt](url) —— 旧内容为 Markdown 正文时同样需纳入统计
        if (preg_match_all('/!\[([^\]]*)\]\(([^)]+)\)/', $body, $mm)) {
            foreach ($mm[1] as $alt) {
                $total++;
                if (trim($alt) === '') { $empty++; }
            }
        }
        if ($total === 0) {
            return self::item('图片Alt', self::STATUS_PASS, self::ITEM_MAX,
                '正文无图片，无需处理 Alt');
        }
        if ($empty === 0) {
            return self::item('图片Alt', self::STATUS_PASS, self::ITEM_MAX,
                $total . ' 张图片全部含 Alt 文本');
        }
        $ratio = $empty / $total;
        $pct = (int) round($ratio * 100);
        if ($ratio > 0.3) {
            return self::item('图片Alt', self::STATUS_ERROR, self::SCORE_ERROR,
                $total . ' 张图片中 ' . $empty . ' 张缺少 Alt（' . $pct . '%），图片搜索几乎无法命中');
        }
        return self::item('图片Alt', self::STATUS_WARN, self::SCORE_WARN,
            $total . ' 张图片中 ' . $empty . ' 张缺少 Alt（' . $pct . '%），建议全部补全');
    }

    private static function checkDensity(string $text, array $keywords): array
    {
        if ($keywords === []) {
            return self::item('关键词密度', self::STATUS_PASS, self::ITEM_MAX,
                '未设置目标关键词（可在 GEO 优化中填写 geo_keywords），本项不扣分');
        }
        $kw = $keywords[0];
        $len = mb_strlen($text);
        if ($len < 100) {
            return self::item('关键词密度', self::STATUS_WARN, self::SCORE_WARN,
                '正文过短（' . $len . ' 字），无法评估关键词密度，建议正文不少于 300 字');
        }
        $n = self::countIn($text, $kw);
        $density = $len > 0 ? round($n / $len * 100, 2) : 0.0;
        if ($n === 0) {
            return self::item('关键词密度', self::STATUS_ERROR, self::SCORE_ERROR,
                '正文未出现目标关键词「' . $kw . '」');
        }
        if ($n === 1) {
            return self::item('关键词密度', self::STATUS_WARN, self::SCORE_WARN,
                '关键词「' . $kw . '」仅出现 1 次，建议自然出现 2-3 次');
        }
        // 出现 4 次以上：仅当密度 > 1.5% 才判堆砌（长正文里多次出现属自然分布）
        if ($n >= 4 && $density > 1.5) {
            return self::item('关键词密度', self::STATUS_WARN, self::SCORE_WARN,
                '关键词「' . $kw . '」出现 ' . $n . ' 次（密度 ' . $density . '%），偏高且有堆砌风险');
        }
        if ($n >= 4) {
            return self::item('关键词密度', self::STATUS_PASS, self::ITEM_MAX,
                '关键词「' . $kw . '」出现 ' . $n . ' 次，密度 ' . $density . '%，分布自然');
        }
        return self::item('关键词密度', self::STATUS_PASS, self::ITEM_MAX,
            '关键词「' . $kw . '」出现 ' . $n . ' 次，密度合理');
    }

    /** GEO 完整度：页面级服务地区/地区关键词，或全局服务地区配置 */
    private static function checkGeo(array $meta, array $site): array
    {
        $pageArea = trim((string) ($meta['geo_service_area'] ?? ''));
        $pageKw = trim((string) ($meta['geo_keywords'] ?? ''));
        $globalArea = trim((string) ($site['company']['service_area'] ?? ''));
        $hasPageArea = $pageArea !== '';
        $hasPageKw = $pageKw !== '';
        $hasGlobal = $globalArea !== '';

        if ($hasPageArea && $hasPageKw) {
            return self::item('GEO完整度', self::STATUS_PASS, self::ITEM_MAX,
                '已标注服务地区「' . $pageArea . '」与地区关键词，本地信号完整');
        }
        if ($hasPageArea || ($hasPageKw && $hasGlobal)) {
            return self::item('GEO完整度', self::STATUS_WARN, self::SCORE_WARN,
                $hasPageArea ? '已有服务地区，建议补充地区关键词' : '已有地区关键词与全局服务区，建议页面也标注服务地区');
        }
        if ($hasGlobal) {
            return self::item('GEO完整度', self::STATUS_WARN, self::SCORE_WARN,
                '当前继承全局服务地区「' . $globalArea . '」，页面可单独标注以强化本地信号');
        }
        return self::item('GEO完整度', self::STATUS_ERROR, self::SCORE_ERROR,
            '未配置服务地区（本站点的 GEO 基础信息未填写），建议到「设置 → GEO 基础信息」补全');
    }

    // ---------------- 工具 ----------------

    private static function item(string $label, string $status, int $score, string $message): array
    {
        return [
            'label'   => $label,
            'status'  => $status,
            'score'   => max(0, min(self::ITEM_MAX, $score)),
            'message' => $message,
        ];
    }

    /** 正文转纯文本：去标签 + 反转实体 + 压缩空白（兼容 Markdown 语法残留） */
    public static function plainText(string $body): string
    {
        $s = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $body) ?? $body;
        $s = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $s) ?? $s;
        $s = strip_tags($s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // Markdown 图片/链接语法：只保留可见文本
        $s = preg_replace('/!\[([^\]]*)\]\([^)]*\)/', '$1', $s) ?? $s;
        $s = preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $s) ?? $s;
        // Markdown 标题/列表/加粗标记
        $s = preg_replace('/^\s{0,3}#{1,6}\s+/m', '', $s) ?? $s;
        $s = preg_replace('/^\s{0,3}[-*+]\s+/m', '', $s) ?? $s;
        $s = preg_replace('/\*\*([^*]+)\*\*/', '$1', $s) ?? $s;
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        return trim($s);
    }

    /** 统计 HTML 内 <h1> 数量，同时兼容 Markdown 一级标题 */
    private static function countH1(string $body): int
    {
        $n = 0;
        if (preg_match_all('/<h1\b/i', $body, $m)) {
            $n += count($m[0]);
        }
        if (preg_match_all('/^\s{0,3}#\s+\S/m', $body, $mm)) {
            $n += count($mm[0]);
        }
        return $n;
    }

    /** 文本中命中第一个关键词则返回该关键词，否则 null */
    private static function firstHit(string $text, array $keywords): ?string
    {
        foreach ($keywords as $kw) {
            if ($kw !== '' && self::countIn($text, $kw) > 0) {
                return $kw;
            }
        }
        return null;
    }

    /** 关键词出现次数（不区分大小写） */
    private static function countIn(string $text, string $kw): int
    {
        if ($kw === '') { return 0; }
        $n = @preg_match_all('/' . preg_quote($kw, '/') . '/iu', $text);
        return is_int($n) ? $n : 0;
    }

    /** 命中的召唤行动词 */
    private static function ctaHit(string $text): ?string
    {
        foreach (self::CTA_WORDS as $w) {
            if (mb_strpos($text, $w) !== false) {
                return $w;
            }
        }
        return null;
    }

    /** 状态 → 后台展示用的中文与颜色类 */
    public static function statusMeta(string $status): array
    {
        switch ($status) {
            case self::STATUS_PASS:
                return ['icon' => '✓', 'text' => '通过', 'cls' => 'text-emerald-600', 'bg' => 'bg-emerald-50', 'border' => 'border-emerald-200'];
            case self::STATUS_WARN:
                return ['icon' => '⚠', 'text' => '建议', 'cls' => 'text-amber-600', 'bg' => 'bg-amber-50', 'border' => 'border-amber-200'];
            default:
                return ['icon' => '✗', 'text' => '需完善', 'cls' => 'text-red-500', 'bg' => 'bg-red-50', 'border' => 'border-red-200'];
        }
    }

    /** 总分 → 评分色（控制台概览卡片用） */
    public static function scoreColor(int $score): array
    {
        if ($score >= 80) { return ['bg-emerald-50', 'text-emerald-600']; }
        if ($score >= 60) { return ['bg-amber-50', 'text-amber-600']; }
        return ['bg-red-50', 'text-red-500'];
    }

    /**
     * 全站 SEO 问题清单（B9）：纯计算，零 IO。
     *
     * 与单页 audit() 的区别：audit 产出每页 6 项评分；本方法站在全站视角做 13 类检查，
     * 产出可直接执行的「页面 + 原因 + 建议 + 直达编辑」问题列表。
     *
     * @param array $pages 已解析的页面列表：[['file'=>..., 'meta'=>[...], 'body'=>...], ...]
     * @param array $site  站点配置（keywords 兜底）
     * @return array{issues:array, total:int, errors:int, warns:int, pages:int}
     */
    public static function siteIssues(array $pages, array $site = []): array
    {
        $issues = [];
        $add = static function (string $severity, string $file, string $title, string $category,
                                string $reason, string $suggest) use (&$issues): void {
            $issues[] = [
                'severity' => $severity, 'file' => $file, 'title' => $title,
                'category' => $category, 'reason' => $reason, 'suggest' => $suggest,
            ];
        };

        $titleMap = []; $descMap = []; $slugMap = [];
        $total = count($pages);
        foreach ($pages as $p) {
            $file  = (string) ($p['file'] ?? '');
            $meta  = (array) ($p['meta'] ?? []);
            $body  = (string) ($p['body'] ?? '');
            $title = trim((string) ($meta['title'] ?? ''));
            $desc  = trim((string) ($meta['summary'] ?? ''));
            $slug  = trim((string) ($meta['slug'] ?? ''));
            $text  = self::plainText($body);

            // —— 单页 6 项的 error/warn 直接进清单（每页问题点）——
            $report = self::audit($meta, $body, $site);
            foreach (($report['items'] ?? []) as $it) {
                $st = (string) ($it['status'] ?? '');
                if ($st === self::STATUS_ERROR || $st === self::STATUS_WARN) {
                    $add($st === self::STATUS_ERROR ? 'error' : 'warn', $file,
                        $title !== '' ? $title : $file,
                        (string) ($it['label'] ?? 'SEO'),
                        (string) ($it['message'] ?? ''),
                        self::suggestFor((string) ($it['label'] ?? '')));
                }
            }

            // —— 全站维度：重复标题 / 重复描述 / 重复 slug ——
            $tKey = mb_strtolower($title);
            if ($tKey !== '') {
                if (isset($titleMap[$tKey])) {
                    $add('error', $file, $title, '重复标题',
                        '标题与《' . $titleMap[$tKey] . '》完全相同，搜索引擎难以区分两页主题',
                        '为当前页面改写唯一标题，突出本页面差异化关键词');
                } else { $titleMap[$tKey] = $title !== '' ? $title : $file; }
            }
            $dKey = mb_strtolower($desc);
            if ($dKey !== '') {
                if (isset($descMap[$dKey])) {
                    $add('warn', $file, $title !== '' ? $title : $file, '重复描述',
                        'Meta 描述与《' . $descMap[$dKey] . '》完全相同，搜索摘要缺乏区分度',
                        '为当前页面撰写独立描述，包含本页核心关键词');
                } else { $descMap[$dKey] = $title !== '' ? $title : $file; }
            }
            if ($slug !== '') {
                if (isset($slugMap[$slug])) {
                    $add('error', $file, $title !== '' ? $title : $file, '重复 Slug',
                        'URL 标识「' . $slug . '」与《' . $slugMap[$slug] . '》重复，可能导致页面互相覆盖',
                        '修改当前页面 slug，保证全站唯一');
                } else { $slugMap[$slug] = $title !== '' ? $title : $file; }
            }

            // —— 正文过短（低于 300 字，搜索引擎难以充分理解主题）——
            $len = mb_strlen($text);
            if ($len > 0 && $len < 300) {
                $add('warn', $file, $title !== '' ? $title : $file, '正文过短',
                    '正文仅 ' . $len . ' 字，内容单薄，收录与排名竞争力弱',
                    '补充产品细节/应用场景/常见问题，建议正文不少于 300 字');
            }
        }

        $errors = 0; $warns = 0;
        foreach ($issues as $i) { ($i['severity'] === 'error') ? $errors++ : $warns++; }
        // 严重问题优先（error 在前），同类按文件排序，保证输出稳定
        usort($issues, static function (array $a, array $b): int {
            if ($a['severity'] !== $b['severity']) { return $a['severity'] === 'error' ? -1 : 1; }
            return strcmp($a['file'], $b['file']);
        });
        return [
            'issues' => $issues, 'total' => count($issues),
            'errors' => $errors, 'warns' => $warns, 'pages' => $total,
        ];
    }

    /** 检查项 → 具体建议文案 */
    private static function suggestFor(string $label): string
    {
        return match ($label) {
            '标题'       => '到编辑页「SEO与GEO」标签调整标题（20-60 字，含核心关键词且不堆砌）',
            'Meta描述'   => '到编辑页补全 50-160 字摘要，并包含咨询/报价/联系等行动词',
            'H1唯一性'   => '把正文里多余的 H1 改成 H2，保留模板输出的唯一 H1',
            '图片Alt'    => '到编辑页为图片补充 Alt 文本（描述图片内容，非空）',
            '关键词密度' => '在正文自然融入核心关键词 2-3 次，或在 GEO 设置中填写 geo_keywords',
            'GEO完整度'  => '到「设置 → GEO 基础信息」补全服务地区，并在页面 GEO 字段标注地区关键词',
            default      => '到编辑页检查并完善该项',
        };
    }
}
