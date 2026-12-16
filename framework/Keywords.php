<?php

namespace Mini;

/**
 * 热门关键词自动提取 + 摘要兜底（零第三方分词库，PHP 5.6 / 8.x 通用）。
 *
 * 设计目标：采集或建站后，页面 tags/summary 为空时自动从正文提取，供前台
 * <title> 拼接、meta keywords、og/twitter 复用，让没有人工填标签的站点也有基础 SEO 能力。
 *
 * 算法（中文无需分词词典）：
 *   1. 正文去 HTML/Markdown 标记、去停用词，按汉字/拉丁词边界切块；
 *   2. 汉字块用 2~4 字 n-gram 滑窗统计频次；拉丁词整词统计；
 *   3. 打分 = 出现次数 × 长度权重，压制过短碎片；
 *   4. 过滤：停用词、站点/公司名、纯数字、被更高分长词包含的子串；
 *   5. 取 Top N，保证无关键词的页面也能拿到有区分度的词。
 *
 * 原则：纯计算 + 可选读 site.json，不写盘、不联网；失败静默返回空数组，由调用方兜底。
 */
final class Keywords
{
    /** 默认提取关键词数 */
    const DEFAULT_LIMIT = 5;
    /** 摘要默认长度（字） */
    const SUMMARY_LEN = 120;
    /** 参与统计的最大正文字数（控制性能） */
    const MAX_CHARS = 20000;
    /**
     * 从正文提取热门关键词。
     * @param string $text 正文（HTML 或 Markdown 均可）
     * @param int    $limit 最多返回几个
     * @return array 关键词数组（已按相关度排序）
     */
    public static function extract($text, $limit = self::DEFAULT_LIMIT)
    {
        $clean = self::plainText($text);
        if ($clean === '') {
            return [];
        }
        $limit = max(1, min(20, $limit));
        $stop = self::stopWords();
        $counts = [];
        // 拉丁整词（含数字字母混合，如 AI / ICP / EDI），长度 ≥2
        if (preg_match_all('/[A-Za-z][A-Za-z0-9+#.-]{1,}/u', $clean, $m)) {
            foreach ($m[0] as $w) {
                $w = trim((string) $w, '.-+#');
                if (mb_strlen($w) < 2 || in_array(mb_strtolower($w), $stop, true)) {
                    continue;
                }
                $counts[$w] = (isset($counts[$w]) ? $counts[$w] : 0) + 1;
            }
        }
        // 汉字：只统计 2 字滑窗（中文双字词本身语义完整，且天然无「联网解决」这类滑窗碎片）
        if (preg_match_all('/[\x{4e00}-\x{9fff}]{2,}/u', $clean, $hm)) {
            foreach ($hm[0] as $block) {
                $len = mb_strlen($block);
                for ($i = 0; $i + 2 <= $len; $i++) {
                    $g = mb_substr($block, $i, 2);
                    if (isset($stop[$g])) {
                        continue;
                    }
                    $counts[$g] = (isset($counts[$g]) ? $counts[$g] : 0) + 1;
                }
            }
        }
        // 基于共现合并 2 字词为更完整的词（中文新词发现简化版）：
        // 「互联」+「联网」在原文中相邻共现 → 合并为「互联网」，避免只留单方向碎片。
        // 合并词需在原文中真实连续出现 ≥2 次才保留，不靠臆测。
        if ($counts) {
            $bigrams = [];
            foreach ($counts as $w => $c) {
                if (mb_strlen((string) $w) === 2 && preg_match('/^[\x{4e00}-\x{9fff}]{2}$/u', (string) $w)) {
                    $bigrams[(string) $w] = $c;
                }
            }
            foreach ($bigrams as $w1 => $c1) {
                if ($c1 < 2) {
                    continue;
                }
                foreach ($bigrams as $w2 => $c2) {
                    if ($c2 < 2) {
                        continue;
                    }
                    if (mb_substr($w1, -1) !== mb_substr($w2, 0, 1)) {
                        continue;
                    }
                    $merged = $w1 . mb_substr($w2, 1);
                    // 3 字（如 互联网）
                    if (isset($stop[$merged])) {
                        continue;
                    }
                    $real = self::countOccurrences($clean, $merged);
                    if ($real >= 2) {
                        // 合并词真实出现次数 ≥ 碎片词次数时，直接移除碎片词，保留更完整的词。
                        // 例如「互联网」出现次数不少于「互联」「联网」→ 后者是滑窗碎片，删掉。
                        if ($real >= $c1) {
                            unset($counts[$w1]);
                        }
                        if ($real >= $c2) {
                            unset($counts[$w2]);
                        }
                        $counts[$merged] = $real;
                    }
                }
            }
        }
        if (!$counts) {
            return [];
        }
        // 打分：次数 × 长度权重；至少出现 2 次才入选（单次 n-gram 多为噪声）
        $scored = [];
        foreach ($counts as $word => $cnt) {
            if ($cnt < 2) {
                continue;
            }
            $wlen = mb_strlen((string) $word);
            $score = $cnt * (1 + ($wlen - 2) * 0.35);
            $scored[(string) $word] = $score;
        }
        if (!$scored) {
            // 正文很短（如只出现一次）时，退化为取较长的 2-3 字词，避免关键词为空
            foreach ($counts as $word => $cnt) {
                $wlen = mb_strlen((string) $word);
                if ($wlen >= 2 && $wlen <= 3) {
                    $scored[(string) $word] = (float) $cnt + $wlen * 0.01;
                }
            }
        }
        if (!$scored) {
            return [];
        }
        arsort($scored);
        $out = [];
        foreach ($scored as $word => $score) {
            $word = (string) $word;
            // 与已入选词重叠（子串 / 前缀 / 后缀滑窗碎片）→ 视为同一个词的不同切法，跳过。
            // 保留先出现的（分数最高、通常也最完整），避免「互联网解 / 联网解决 / 网解决方」并存。
            $overlap = false;
            foreach ($out as $keep) {
                if (self::overlaps((string) $keep, $word)) {
                    $overlap = true;
                    break;
                }
            }
            if ($overlap) {
                continue;
            }
            $out[] = $word;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }
    /**
     * 从页面标题切出完整短语作为关键词（采集页标题常含「A_B_C」式核心词，最准确）。
     * 只接受中文/字母数字 2~12 字，去站点名后缀。
     * @return array
     */
    public static function fromTitle($title, $limit = self::DEFAULT_LIMIT)
    {
        $title = trim($title);
        if ($title === '') {
            return [];
        }
        $parts = preg_split('/[_|、,，;；\/\s]| - |[–—]+/u', $title) ? preg_split('/[_|、,，;；\/\s]| - |[–—]+/u', $title) : [];
        // 长短语按「与/和/及」二次切分，避免「主机域名与网站开发首页」整句当一个关键词
        $expanded = [];
        foreach ($parts as $p) {
            if (mb_strlen((string) $p) > 8) {
                $sub = preg_split('/[与和及]/u', (string) $p) ? preg_split('/[与和及]/u', (string) $p) : [];
                foreach ($sub as $s) {
                    if (trim((string) $s) !== '') {
                        $expanded[] = trim((string) $s);
                    }
                }
            } else {
                $expanded[] = (string) $p;
            }
        }
        $out = [];
        foreach ($expanded as $p) {
            $p = trim($p);
            if ($p === '' || !preg_match('/^[\p{Han}A-Za-z0-9]{2,12}$/u', $p)) {
                continue;
            }
            if (preg_match('/^\d+$/', $p)) {
                continue;
            }
            $out[] = $p;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }
    /**
     * 从文本中移除域名/网址（SEO：<title> 与关键词不应出现站点域名）。
     * 覆盖 http(s)://、www.、裸域名、带端口与路径；保留中文与正常词组。
     * 只处理「标签.后缀」形态，避免误伤 v1.0 / 8.1 之类版本号。
     * @return string
     */
    public static function removeDomains($text)
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        // 1) 带协议的完整 URL
        $text = preg_replace('~[a-z][a-z0-9+.-]*://[^\s，,、;；|]+~iu', '', $text);
        // 2) www. 或裸域名（含多级后缀 com.cn、端口、路径）
        $domain = '(?:www\.)?[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\.[a-z]{2,24}';
        $text = preg_replace('~' . $domain . '(?::\d+)?(?:/[^\s，,、;；|]*)?~iu', '', (string) $text);
        // 3) 清理残留分隔符：折叠重复、去首尾
        $text = preg_replace('~([_\-|])\1+~u', '$1', (string) $text);
        $text = preg_replace('~^[\s_\-|、,，]+~u', '', (string) $text);
        $text = preg_replace('~[\s_\-|、,，]+$~u', '', (string) $text);
        return trim((string) $text);
    }
    /**
     * 摘要兜底：正文纯文本前 N 字，按句号/换行收尾，避免截断到半个词。
     * @return string 摘要，无法提取时返回空串
     */
    public static function summary($text, $len = self::SUMMARY_LEN)
    {
        $clean = self::plainText($text);
        if ($clean === '') {
            return '';
        }
        $len = max(40, min(300, $len));
        if (mb_strlen($clean) <= $len) {
            return $clean;
        }
        $cut = mb_substr($clean, 0, $len);
        // 优先在最后一个句读处收尾，保留语义完整
        $pos = -1;
        foreach (['。', '！', '？', '；', "\n", '，'] as $mark) {
            $p = mb_strrpos($cut, $mark);
            if ($p !== false && $p > $pos) {
                $pos = $p;
            }
        }
        if ($pos >= (int) ($len * 0.5)) {
            $cut = mb_substr($cut, 0, $pos + 1);
        }
        return rtrim(trim($cut), '，,、;；');
    }
    /** 统计子串在原文中真实出现次数（mb 安全） */
    private static function countOccurrences($text, $needle)
    {
        if ($needle === '') {
            return 0;
        }
        $n = 0;
        $pos = 0;
        $len = mb_strlen($text);
        while (($p = mb_strpos($text, $needle, $pos)) !== false) {
            $n++;
            $pos = $p + mb_strlen($needle);
            if ($pos >= $len) {
                break;
            }
        }
        return $n;
    }
    /**
     * 判断两个候选词是否互为滑窗碎片（前缀/后缀重叠，如「互联网解」与「联网解决」）。
     * 条件：存在长度 ≥ min(len)-1 的公共前缀或后缀，且长度差 ≤ 2。
     * 这样「网站维护」与「网站托管」（仅共有「网站」前缀）不会被误合并。
     */
    private static function overlaps($a, $b)
    {
        if ($a === $b) {
            return true;
        }
        $la = mb_strlen($a);
        $lb = mb_strlen($b);
        if (abs($la - $lb) > 2) {
            return false;
        }
        $min = min($la, $lb);
        // 子串关系
        if (mb_strpos($a, $b) !== false || mb_strpos($b, $a) !== false) {
            return true;
        }
        // 前缀重叠：前 min-1 字相同（如 互联网解 / 互联网服）
        if (mb_substr($a, 0, $min - 1) === mb_substr($b, 0, $min - 1)) {
            return true;
        }
        // 后缀重叠：后 min-1 字相同（如 联网解决 / 网解决方）
        if (mb_substr($a, -($min - 1)) === mb_substr($b, -($min - 1))) {
            return true;
        }
        return false;
    }
    /** 正文转纯文本：去 script/style、去 Markdown 标记、压空白 */
    private static function plainText($text)
    {
        if (trim($text) === '') {
            return '';
        }
        $s = $text;
        // 去 frontmatter
        if (strncmp(ltrim($s), '---', 3) === 0) {
            $s = (string) (($__cg56_1 = preg_replace('/^---\s*.*?---\s*/su', '', ltrim($s))) !== null ? $__cg56_1 : $s);
        }
        $s = (string) (($__cg56_2 = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', ' ', $s)) !== null ? $__cg56_2 : $s);
        $s = strip_tags($s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // 去 Markdown 语法噪声
        $s = (string) (($__cg56_3 = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $s)) !== null ? $__cg56_3 : $s);
        $s = (string) (($__cg56_4 = preg_replace('/[#>*_`~|]+/u', ' ', $s)) !== null ? $__cg56_4 : $s);
        $s = (string) (($__cg56_5 = preg_replace('/[\x{3000}\s]+/u', ' ', $s)) !== null ? $__cg56_5 : $s);
        if (mb_strlen($s) > self::MAX_CHARS) {
            $s = mb_substr($s, 0, self::MAX_CHARS);
        }
        return trim($s);
    }
    /** 停用词表（关联数组便于 O(1) 判断）：通用虚词 + 站点/公司名 */
    private static function stopWords()
    {
        $common = ['我们', '你们', '他们', '这个', '那个', '可以', '以及', '并且', '但是', '因为', '所以', '如果', '然后', '还有', '就是', '不是', '没有', '一个', '一些', '所有', '各种', '以及', '提供', '服务', '专业', '领先', '优质', '高效', '全面', '最新', '公司', '企业', '客户', '产品', '项目', '业务', '领域', '行业', '市场', '技术', '团队', '经验', '案例', '优势', '首页', '关于', '联系', '更多', '详情', '首页', '欢迎', '了解', '选择', '需要', '主要', '进行', '通过', '使用', '包括', '相关', '目前', '已经', '其中', '对于', '可能', '一般', '首页', '关于我们', '联系我们', '常见问题', '产品中心', '服务介绍', '客户案例', '资讯动态', 'this', 'that', 'with', 'from', 'your', 'our', 'the', 'and', 'for', 'are', 'was', 'has'];
        $stop = [];
        foreach ($common as $w) {
            $stop[$w] = true;
        }
        try {
            $site = (new Config())->get('site');
            $candidates = [(string) (isset($site['name']) ? $site['name'] : ''), (string) (isset($site['company']['name']) ? $site['company']['name'] : '')];
            foreach ($candidates as $w) {
                $w = trim($w);
                if ($w === '') {
                    continue;
                }
                $stop[$w] = true;
                foreach (['有限公司', '股份有限公司', '有限责任公司', '科技', '网络'] as $suf) {
                    if (mb_strlen($w) > mb_strlen($suf) + 1 && mb_substr($w, -mb_strlen($suf)) === $suf) {
                        $stop[mb_substr($w, 0, mb_strlen($w) - mb_strlen($suf))] = true;
                    }
                }
            }
        } catch (\Exception $e) {
            // 配置不可读不影响提取
        }
        return $stop;
    }
}