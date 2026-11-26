<?php
declare(strict_types=1);

namespace Mini;

/**
 * 面包屑层级：路径拆分 → 逐层解析真实页面标题 → 输出 BreadcrumbList JSON-LD 与 HTML。
 *
 * 设计要点：
 *   1. 纯计算，不写盘、不依赖数据库；标题优先取当前文档 frontmatter，回退到内容索引，
 *      再回退到路径名，保证任何情况下都能输出一条完整层级。
 *   2. 频道层映射单一真源：类型前缀（product/service/case/article）→ 列表页路径
 *      （products/services/cases/articles）+ 展示名（产品中心/服务介绍/客户案例/资讯动态），
 *      与 Router::listView 复用同一份常量，杜绝两处字面量漂移。
 *   3. 空值静默：层级少于 2 层（如首页）时不输出任何 JSON-LD / HTML，不产生空标签。
 */
final class Breadcrumb
{
    /** 类型 → 频道展示名（Router::listView 复用，保持单一真源） */
    public const TITLES = [
        'product' => '产品中心',
        'service' => '服务介绍',
        'case'    => '客户案例',
        'article' => '资讯动态',
    ];

    /** 类型前缀（URL 单数段）→ 频道列表页路径（URL 复数段） */
    public const CHANNEL_PATHS = [
        'product' => 'products',
        'service' => 'services',
        'case'    => 'cases',
        'article' => 'articles',
    ];

    /** 当前请求的层级（Router 渲染时写入），供 render_breadcrumb() 无参调用 */
    private static array $current = [];

    /** 写入当前层级 */
    public static function setCurrent(array $trail): void
    {
        self::$current = $trail;
    }

    /** 读取当前层级 */
    public static function current(): array
    {
        return self::$current;
    }

    /**
     * 构建层级：路径逐层拆分 → 逐层查真实标题；查不到用路径名兜底。
     *
     * @param string $path  归一化后的请求路径（无首尾斜杠）
     * @param array  $doc   当前页面文档（含 meta）
     * @param array  $index 内容索引（Cache::index() 结果，含 title/slug/type）
     */
    public static function build(string $path, array $doc, array $index): array
    {
        $path = trim($path, '/');
        $trail = [['name' => '首页', 'path' => '']];
        if ($path === '') {
            return $trail;
        }

        $segments = array_values(array_filter(explode('/', $path), static fn($s) => $s !== ''));
        $last = count($segments) - 1;
        $acc = '';
        foreach ($segments as $i => $seg) {
            $acc = $acc === '' ? $seg : $acc . '/' . $seg;

            if ($i < $last) {
                // 中间层：类型前缀（product/service/case/article）→ 对应频道列表页
                $channel = self::CHANNEL_PATHS[$seg] ?? null;
                if ($channel !== null) {
                    $trail[] = [
                        'name' => self::TITLES[$seg] ?? $channel,
                        'path' => $channel,
                    ];
                }
                // page 等无对应频道的前缀：跳过中间层，直接落到末层
                continue;
            }

            // 末层：当前页标题（文档标题 → 内容索引 → 路径名兜底）
            $name = trim((string) ($doc['meta']['title'] ?? ''));
            if ($name === '') {
                $name = self::lookupTitle($seg, (string) ($doc['meta']['type'] ?? ''), $index);
            }
            if ($name === '') {
                $name = $seg;
            }
            $trail[] = ['name' => $name, 'path' => $acc];
        }

        return $trail;
    }

    /**
     * BreadcrumbList JSON-LD；层级少于 2 层时静默跳过（首页不声明层级）。
     *
     * @param callable $absUrl  path → 绝对 URL
     */
    public static function jsonLd(array $trail, callable $absUrl): string
    {
        if (count($trail) < 2) {
            return '';
        }
        $items = [];
        $pos = 1;
        foreach ($trail as $t) {
            $items[] = [
                '@type'    => 'ListItem',
                'position' => $pos++,
                'name'     => (string) $t['name'],
                'item'     => $absUrl((string) $t['path']),
            ];
        }
        $json = json_encode([
            '@context'        => 'https://schema.org',
            '@type'           => 'BreadcrumbList',
            'itemListElement' => $items,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        return $json === false ? '' : $json;
    }

    /**
     * 面包屑 HTML：沿用既有 .breadcrumb 样式与 / 分隔符，末项 aria-current。
     *
     * @param callable $e   HTML 转义
     * @param callable $url path → 站内链接
     */
    public static function html(array $trail, callable $e, callable $url): string
    {
        if (count($trail) < 2) {
            return '';
        }
        $n = count($trail);
        $out = '<nav class="breadcrumb" aria-label="面包屑导航">';
        foreach ($trail as $i => $t) {
            if ($i > 0) {
                $out .= '<span style="margin:0 8px" aria-hidden="true">/</span>';
            }
            if ($i === $n - 1) {
                $out .= '<span aria-current="page">' . $e((string) $t['name']) . '</span>';
            } else {
                $out .= '<a href="' . $e((string) $url((string) $t['path'])) . '">' . $e((string) $t['name']) . '</a>';
            }
        }
        return $out . '</nav>';
    }

    /**
     * 从内容索引回查标题：按 slug + type 匹配，命中即用其 title。
     */
    private static function lookupTitle(string $slug, string $type, array $index): string
    {
        foreach ($index as $e) {
            if ((string) ($e['slug'] ?? '') !== $slug) {
                continue;
            }
            if ($type !== '' && (string) ($e['type'] ?? '') !== $type) {
                continue;
            }
            $t = trim((string) ($e['title'] ?? ''));
            if ($t !== '') {
                return $t;
            }
        }
        return '';
    }
}
