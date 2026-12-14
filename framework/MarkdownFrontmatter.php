<?php

namespace Mini;

/**
 * Markdown Frontmatter 解析 / 生成 + 有限 Markdown 渲染。
 * 正文仅支持：## ### / - / 1. / **粗体** / [链接]() / ![图片]() / 段落。
 * 所有输出均做 HTML 转义，杜绝正文注入。
 */
final class MarkdownFrontmatter
{
    public static function blankMeta()
    {
        return [
            'title' => '',
            'slug' => '',
            'type' => 'page',
            'date' => '',
            'summary' => '',
            'image' => '',
            'image_alt' => '',
            // 封面图 Alt（留空 = 前台自动用页面标题）
            'gallery' => [],
            // 图文相册（每项 url/alt/source/source_id/author/author_url）
            'tags' => [],
            // GEO 页面级增强字段（v1.1，均可留空）
            'geo_service_area' => '',
            'geo_keywords' => '',
            'geo_region_tag' => '',
            'geo_hide_from_llms' => false,
            // 高级设置（P1 扩展，均可留空；旧内容缺字段时自动取此处默认值）
            'sort_weight' => 0,
            'status' => 'published',
            // published/draft/hidden
            'hide_breadcrumb' => false,
            'hide_related' => false,
            // 内容溯源：采集/迁移来源 URL。仅存元数据，不写入正文、不在前台展示
            'source_url' => '',
            // 价格套餐：采集价格卡片时写入，留空则前台不显示价格区
            'price' => '',
            'price_term' => '',
            'price_options' => '',
            'specs' => '',
        ];
    }
    public static function parse($raw)
    {
        // 去 UTF-8 BOM
        if (strncmp($raw, "﻿", 3) === 0) {
            $raw = substr($raw, 3);
        }
        $raw = ltrim($raw);
        $meta = self::blankMeta();
        $body = $raw;
        if (preg_match('/^---\r?\n(.*?)\r?\n---\r?\n?(.*)$/s', $raw, $m)) {
            $lines = explode("\n", $m[1]);
            $count = count($lines);
            for ($i = 0; $i < $count; $i++) {
                $line = trim($lines[$i]);
                if ($line === '' || !str_contains($line, ':')) {
                    continue;
                }
                list($key, $val) = explode(':', $line, 2);
                $key = trim($key);
                $val = trim($val);
                if (strlen($val) >= 2 && in_array($val[0], ['"', "'"], true) && substr($val, -1) === $val[0]) {
                    $val = substr($val, 1, -1);
                }
                if ($key === 'gallery') {
                    $meta['gallery'] = self::parseGalleryLines($lines, $i);
                    continue;
                }
                if ($key === 'tags') {
                    $val = array_values(array_filter(array_map('trim', explode(',', $val)), 'strlen'));
                }
                if ($key === 'geo_hide_from_llms' || $key === 'hide_breadcrumb' || $key === 'hide_related') {
                    $val = in_array(strtolower($val), ['true', '1', 'yes'], true);
                }
                if ($key === 'sort_weight') {
                    $val = is_numeric($val) ? (int) $val : 0;
                }
                if ($key === 'status' && !in_array($val, ['published', 'draft', 'hidden'], true)) {
                    $val = 'published';
                }
                if (array_key_exists($key, $meta)) {
                    $meta[$key] = $val;
                }
            }
            $body = $m[2];
        }
        return ['meta' => $meta, 'body' => trim($body)];
    }
    /**
     * 解析 gallery 缩进块：
     *   gallery:
     *     - url: /storage/media/2026-11/x.jpg
     *       alt: 图片描述
     *       source: unsplash
     *       source_id: abc123
     * 不引入 YAML 依赖；只认识上述扁平键值，未知字段忽略。
     */
    private static function parseGalleryLines($lines, &$i)
    {
        $items = [];
        $cur = null;
        $n = count($lines);
        while ($i + 1 < $n) {
            $next = $lines[$i + 1];
            if (trim($next) === '') {
                $i++;
                continue;
            }
            if (!preg_match('/^\s+/', $next)) {
                break;
            }
            $i++;
            $t = ltrim($next);
            if (preg_match('/^-\s+(.+)$/', $t, $m)) {
                if ($cur !== null && $cur !== []) {
                    $items[] = $cur;
                }
                $cur = [];
                $t = $m[1];
            }
            if ($cur === null) {
                $cur = [];
            }
            if (preg_match('/^([\w_]+)\s*:\s*(.*)$/', $t, $km)) {
                $cur[$km[1]] = trim($km[2]);
            }
        }
        if ($cur !== null && $cur !== []) {
            $items[] = $cur;
        }
        $out = [];
        foreach ($items as $it) {
            $url = trim((string) (isset($it['url']) ? $it['url'] : ''));
            if ($url === '') {
                continue;
            }
            $out[] = ['url' => $url, 'alt' => (string) (isset($it['alt']) ? $it['alt'] : ''), 'source' => (string) (isset($it['source']) ? $it['source'] : ''), 'source_id' => (string) (isset($it['source_id']) ? $it['source_id'] : ''), 'author' => (string) (isset($it['author']) ? $it['author'] : ''), 'author_url' => (string) (isset($it['author_url']) ? $it['author_url'] : '')];
        }
        return $out;
    }
    public static function build($meta, $body)
    {
        $base = self::blankMeta();
        $meta = array_merge($base, $meta);
        $order = ['title', 'slug', 'type', 'date', 'summary', 'image', 'image_alt', 'gallery', 'tags', 'geo_service_area', 'geo_keywords', 'geo_region_tag', 'geo_hide_from_llms', 'sort_weight', 'status', 'hide_breadcrumb', 'hide_related', 'source_url', 'price', 'price_term', 'price_options', 'specs'];
        $lines = ['---'];
        foreach ($order as $key) {
            $val = isset($meta[$key]) ? $meta[$key] : '';
            if ($key === 'gallery') {
                $items = is_array($val) ? $val : [];
                if ($items) {
                    $lines[] = 'gallery:';
                    foreach ($items as $img) {
                        if (!is_array($img) || trim((string) (isset($img['url']) ? $img['url'] : '')) === '') {
                            continue;
                        }
                        $lines[] = '  - url: ' . str_replace("\n", ' ', (string) $img['url']);
                        foreach (['alt', 'source', 'source_id', 'author', 'author_url'] as $fk) {
                            $fv = trim(str_replace("\n", ' ', (string) (isset($img[$fk]) ? $img[$fk] : '')));
                            if ($fv !== '') {
                                $lines[] = '    ' . $fk . ': ' . $fv;
                            }
                        }
                    }
                }
                continue;
            }
            if ($key === 'tags') {
                $val = is_array($val) ? implode(',', $val) : (string) $val;
            }
            if ($key === 'geo_hide_from_llms' || $key === 'hide_breadcrumb' || $key === 'hide_related') {
                $val = !empty($val) ? 'true' : 'false';
            }
            $lines[] = $key . ': ' . str_replace("\n", ' ', (string) $val);
        }
        $lines[] = '---';
        $lines[] = '';
        return implode("\n", $lines) . trim($body) . "\n";
    }
    /** 正文 → HTML：富文本 HTML 经白名单净化后直通；否则按有限 Markdown 渲染 */
    public static function render($md)
    {
        // UEditorPlus 等富文本编辑器保存的是 HTML，检测到块级标签走安全净化直通
        if (self::looksLikeHtml($md)) {
            return self::sanitizeHtml($md);
        }
        $lines = explode("\n", str_replace("\r\n", "\n", $md));
        $html = [];
        $para = [];
        $ul = false;
        $ol = false;
        $flushPara = static function () use (&$html, &$para) {
            if ($para) {
                $html[] = '<p>' . self::inline(implode(' ', $para)) . '</p>';
                $para = [];
            }
        };
        $flushLists = static function () use (&$html, &$ul, &$ol) {
            if ($ul) {
                $html[] = '</ul>';
                $ul = false;
            }
            if ($ol) {
                $html[] = '</ol>';
                $ol = false;
            }
        };
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t === '') {
                $flushPara();
                $flushLists();
                continue;
            }
            if (preg_match('/^(#{2,3})\s+(.*)$/', $t, $m)) {
                $flushPara();
                $flushLists();
                $level = strlen($m[1]);
                $html[] = "<h{$level}>" . self::inline($m[2]) . "</h{$level}>";
                continue;
            }
            if (preg_match('/^[-*]\s+(.*)$/', $t, $m)) {
                $flushPara();
                if ($ol) {
                    $html[] = '</ol>';
                    $ol = false;
                }
                if (!$ul) {
                    $html[] = '<ul>';
                    $ul = true;
                }
                $html[] = '<li>' . self::inline($m[1]) . '</li>';
                continue;
            }
            if (preg_match('/^\d+\.\s+(.*)$/', $t, $m)) {
                $flushPara();
                if ($ul) {
                    $html[] = '</ul>';
                    $ul = false;
                }
                if (!$ol) {
                    $html[] = '<ol>';
                    $ol = true;
                }
                $html[] = '<li>' . self::inline($m[1]) . '</li>';
                continue;
            }
            if (preg_match('/^!\[([^\]]*)\]\(([^)]+)\)$/', $t, $m)) {
                $flushPara();
                $flushLists();
                $html[] = '<figure><img src="' . self::esc(self::safeUrl($m[2])) . '" alt="' . self::esc($m[1]) . '" loading="lazy"></figure>';
                continue;
            }
            $para[] = $t;
        }
        $flushPara();
        $flushLists();
        return implode("\n", $html);
    }
    private static function inline($s)
    {
        $s = self::esc($s);
        $s = ($__cg56_1 = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $s)) !== null ? $__cg56_1 : $s;
        $s = ($__cg56_2 = preg_replace_callback('/\[([^\]]+)\]\(([^)]+)\)/', static function ($m) {
            $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
            return '<a href="' . self::esc(self::safeUrl($url)) . '" target="_blank" rel="noopener">' . $m[1] . '</a>';
        }, $s)) !== null ? $__cg56_2 : $s;
        return $s;
    }
    private static function safeUrl($url)
    {
        $url = trim($url);
        if ($url === '' || preg_match('#^(javascript|data):#i', $url)) {
            return '#';
        }
        if (preg_match('#^(https?://|/|\./|\.\./)#i', $url)) {
            return $url;
        }
        // 相对路径图片/链接（不含协议）
        if (preg_match('#^[A-Za-z0-9_\-./]+\.[A-Za-z0-9]+$#', $url)) {
            return $url;
        }
        return '#';
    }
    private static function esc($s)
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    /**
     * 是否富文本 HTML：出现常见块级/内联 HTML 标签即判定。纯 Markdown 正文不含 < 标签
     *
     * public：内链自动关联（InternalLink）需与渲染路径共用同一套判定，
     * 否则可能出现「按 Markdown 插入链接、却按 HTML 渲染」的不一致。
     */
    public static function looksLikeHtml($s)
    {
        return (bool) preg_match('/<\s*\/?\s*(p|div|h[1-6]|table|tbody|thead|tr|td|th|ul|ol|li|blockquote|pre|section|article|figure|figcaption|hr|br|span|strong|b|em|i|u|s|del|sub|sup|a|img)\b[^>]*>/i', $s);
    }
    /**
     * HTML 白名单净化：保留富文本排版与 UEditor 内联样式，剔除脚本/事件/危险协议。
     * 仅使用 PHP 内置 DOM 扩展（与旧站扫描器同依赖，不新增 Composer/扩展）。
     */
    private static function sanitizeHtml($html)
    {
        $allow = ['p', 'br', 'div', 'span', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'code', 'strong', 'b', 'em', 'i', 'u', 's', 'del', 'ins', 'sub', 'sup', 'mark', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'colgroup', 'col', 'a', 'img', 'hr', 'figure', 'figcaption', 'section', 'article', 'header', 'footer', 'center', 'small', 'big', 'font', 'sup', 'sub', 'span'];
        $drop = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'option', 'link', 'meta', 'base', 'noscript', 'template', 'svg', 'math', 'video', 'audio', 'source', 'canvas', 'applet', 'frame', 'frameset', 'style'];
        $attrAllow = ['href', 'src', 'alt', 'title', 'class', 'style', 'width', 'height', 'align', 'colspan', 'rowspan', 'border', 'cellpadding', 'cellspacing', 'target', 'data-src'];
        // 包一层 root，保证 loadHTML 有单一根；用 LIBXML 选项避免自动加 html/body 影响
        $wrapped = '<div id="__mini_ue_root">' . $html . '</div>';
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $ok = $dom->loadHTML('<?xml encoding="utf-8" ?>' . $wrapped, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return self::esc(strip_tags($html));
        }
        $root = null;
        foreach ($dom->getElementsByTagName('div') as $d) {
            if ($d->getAttribute('id') === '__mini_ue_root') {
                $root = $d;
                break;
            }
        }
        if ($root === null) {
            return self::esc(strip_tags($html));
        }
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= self::cleanHtmlNode($child, $allow, $drop, $attrAllow);
        }
        return trim($out);
    }
    private static function cleanHtmlNode($node, $allow, $drop, $attrAllow)
    {
        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            return htmlspecialchars(isset($node->nodeValue) ? $node->nodeValue : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if ($node->nodeType !== XML_ELEMENT_NODE) {
            return '';
        }
        $tag = strtolower($node->nodeName);
        if (in_array($tag, $drop, true)) {
            return '';
        }
        $inner = '';
        foreach ($node->childNodes as $c) {
            $inner .= self::cleanHtmlNode($c, $allow, $drop, $attrAllow);
        }
        if (!in_array($tag, $allow, true)) {
            return $inner;
        }
        // 未知标签解包保留文本
        $attrs = '';
        foreach ($node->attributes as $attr) {
            $name = strtolower($attr->name);
            if (!in_array($name, $attrAllow, true)) {
                continue;
            }
            $val = (string) $attr->value;
            if ($name === 'style') {
                $val = self::safeStyle($val);
                if ($val === '') {
                    continue;
                }
            }
            if (in_array($name, ['href', 'src', 'data-src'], true)) {
                $val = self::safeUrl(html_entity_decode($val, ENT_QUOTES, 'UTF-8'));
                if ($val === '#') {
                    continue;
                }
            }
            if (in_array($name, ['width', 'height', 'colspan', 'rowspan', 'border', 'cellpadding', 'cellspacing'], true)) {
                if (!preg_match('/^\d{1,5}%?$/', $val)) {
                    continue;
                }
            }
            $attrs .= ' ' . $name . '="' . self::esc($val) . '"';
        }
        if ($tag === 'a') {
            $attrs .= ' target="_blank" rel="noopener noreferrer"';
        }
        if (in_array($tag, ['img'], true)) {
            if (!str_contains($attrs, ' loading=')) {
                $attrs .= ' loading="lazy"';
            }
            return '<img' . $attrs . '>';
        }
        if (in_array($tag, ['br', 'hr', 'col'], true)) {
            return '<' . $tag . $attrs . '>';
        }
        return '<' . $tag . $attrs . '>' . $inner . '</' . $tag . '>';
    }
    /** 过滤内联样式中的注入向量（expression / url(javascript:) / behavior） */
    private static function safeStyle($style)
    {
        if ($style === '') {
            return '';
        }
        $style = ($__cg56_3 = preg_replace('#/\*.*?\*/#s', '', $style)) !== null ? $__cg56_3 : $style;
        if (preg_match('#expression\s*\(|behavior\s*:|-moz-binding|javascript\s*:|@import|vbscript\s*:#i', $style)) {
            return '';
        }
        $style = ($__cg56_4 = preg_replace_callback('#url\s*\(\s*([\'\"]?)([^\)\'\"]+)\1\s*\)#i', static function ($m) {
            $u = trim($m[2]);
            return preg_match('#^(https?://|/|\./|\.\./|data:image/)#i', $u) ? 'url(' . $u . ')' : '';
        }, $style)) !== null ? $__cg56_4 : $style;
        return trim($style);
    }
}