<?php

/**
 * 全局辅助函数（非 Mini\ 命名空间，自动加载不覆盖，需由 Loader::register() 显式加载）。
 *
 * 现有 Web / 后台 / CLI 三个入口均调用 Loader::register()，
 * 因此这里的函数在三个场景都可用。
 */
if (!function_exists('render_breadcrumb')) {
    /**
     * 面包屑 HTML（主题可选调用）：<?php render_breadcrumb($page); ?>
     *
     * - 无参时使用 Router 渲染期写入的当前层级；
     * - 传 $page 时在层级缺失场景下用页面标题兜底（仍为两级：首页 / 当前页）。
     * - 层级不足两级（首页）时返回空串，由调用方决定是否输出容器。
     *
     * @param array       $page 当前页面文档（含 meta.title）
     * @param callable|null $e   HTML 转义函数（默认 htmlspecialchars）
     * @param callable|null $url path → 站内链接（默认根相对路径）
     */
    function render_breadcrumb($page = [], $e = null, $url = null)
    {
        $e = $e ? $e : static function ($s) {
            return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        $url = $url ? $url : static function ($p) {
            return '/' . ltrim((string) $p, '/');
        };
        $trail = \Mini\Breadcrumb::current();
        if (!$trail) {
            $meta = is_array($page) ? isset($page['meta']) ? $page['meta'] : [] : [];
            $title = trim((string) (isset($meta['title']) ? $meta['title'] : ''));
            $trail = [['name' => '首页', 'path' => '']];
            if ($title !== '') {
                $trail[] = ['name' => $title, 'path' => ''];
            }
        }
        return \Mini\Breadcrumb::html($trail, $e, $url);
    }
}
if (!function_exists('media_picture')) {
    /**
     * 图片 <picture> 输出（WebP 优先、原图兜底）：<?php media_picture($src, $alt, 'cover'); ?>
     *
     * - 站内已生成 WebP 副本 → <picture><source type="image/webp"><img …></picture>
     * - 未生成 / 非站内图片 / 开关关闭 → 单个 <img>
     * - 所有属性均做 HTML 转义，外部 URL 与空值安全跳过
     *
     * @param string $src   图片地址
     * @param string $alt   Alt 文本（留空则由调用方决定回退值）
     * @param string $class class 属性
     * @param array  $attrs 其他属性（如 loading / width）
     */
    function media_picture($src = '', $alt = '', $class = '', $attrs = [])
    {
        return \Mini\MediaOptimizer::picture((string) $src, (string) $alt, (string) $class, $attrs);
    }
}
if (!function_exists('render_business_hours')) {
    /**
     * 营业时间 HTML 区块（联系页用）：<?php render_business_hours($site, $e); ?>
     *
     * - 未配置营业时间时返回空串，由调用方决定是否输出容器；
     * - $site 省略时自动读取 storage/config/site.json；
     * - $e 为 HTML 转义函数（默认 htmlspecialchars）。
     */
    function render_business_hours($site = [], $e = null)
    {
        if (!is_array($site) || $site === []) {
            try {
                $site = (new \Mini\Config())->get('site');
            } catch (\Exception $ex) {
                return '';
            }
        }
        return \Mini\BusinessHours::html($site, $e);
    }
}
if (!function_exists('render_business_hours_mini')) {
    /**
     * 营业时间迷你版（页脚用，单行紧凑）：<?php render_business_hours_mini($site, $e); ?>
     * 未配置时返回空串。
     */
    function render_business_hours_mini($site = [], $e = null)
    {
        if (!is_array($site) || $site === []) {
            try {
                $site = (new \Mini\Config())->get('site');
            } catch (\Exception $ex) {
                return '';
            }
        }
        return \Mini\BusinessHours::htmlMini($site, $e);
    }
}
if (!function_exists('site_display_name')) {
    /**
     * 站点统一显示名：前台品牌位 / 页脚 / 结构化数据 / GEO 问答共用一个真源。
     * 优先「站点名称」（采集或用户设置，排除占位值）；公司名为空或纯域名（AI 常把域名
     * 误当成公司全称）时忽略；两者都无效才用兜底值。避免域名盖住采集来的网站名称。
     */
    function site_display_name($site = [], $fallback = '企业官网')
    {
        if (!is_array($site)) {
            $site = [];
        }
        $placeholders = ['', '企业官网', 'admin', '企业网站', '新企业官网'];
        $name = trim((string) (isset($site['name']) ? $site['name'] : ''));
        if ($name !== '' && !in_array($name, $placeholders, true)) {
            return $name;
        }
        $co = isset($site['company']) && is_array($site['company']) ? $site['company'] : [];
        $coName = trim((string) (isset($co['name']) ? $co['name'] : ''));
        $isDomain = $coName !== '' && (bool) preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,24}$/i', $coName);
        if ($coName !== '' && !$isDomain) {
            return $coName;
        }
        return (string) $fallback;
    }
}