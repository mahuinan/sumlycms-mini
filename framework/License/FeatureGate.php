<?php
declare(strict_types=1);

namespace Mini\License;

use Mini\Env;

/**
 * 功能门禁：未授权版 / 授权版的能力边界（L2 动作层硬拦）。
 *
 * 设计铁律：
 *  1) 白名单式映射：只有 ACTION_FEATURE_MAP 列出的 action 受限，其余一律免费；
 *  2) 永不设门禁：前台渲染、7 个 AI/GEO 端点、只读体检/扫描/导出、内容管理、
 *     旧站迁移、系统能力（登录/设置/备份恢复/静态导出）、授权管理本身；
 *  3) 授权状态由 LicenseManager::hasFeature() 判定（未激活/过期/吊销/域名不符一律 false，
 *     宽限期内 valid=true 功能全开），不在本类重复实现状态逻辑；
 *  4) 只改 POST 分发入口，不改任何业务处理函数内部。
 *
 * feature key 与 cms.wang 控制台签发的 features map 一致：
 *   ai_builder / ai_collect / ai_fix / ai_geofaq / ai_assets / remove_branding / commercial
 */
final class FeatureGate
{
    /** feature key => 中文名（错误提示与后台展示共用） */
    public const FEATURE_LABELS = [
        'ai_builder'       => 'AI 内容生成',
        'ai_collect'       => '内容智能采集',
        'ai_fix'           => 'AI 自动修复采纳',
        'ai_geofaq'        => 'AI 批量问答生成',
        'ai_assets'        => '第三方素材与地图增强',
        'remove_branding'  => '移除站点署名',
        'commercial'       => '商业授权权益',
    ];

    /**
     * action => 需要的 feature。未出现在此表中的 action 全部免费。
     * 只锁「AI 产出与采纳」类动作；丢弃草稿、删除数据、状态轮询、只读查询不锁。
     */
    public const ACTION_FEATURE_MAP = [
        // AI 内容生成（含 AI 从零生成草稿、发布 AI 草稿、AI GEO 优化建议）
        'ai_generate'        => 'ai_builder',
        'ai_accept'          => 'ai_builder',
        'ai_gen_draft'       => 'ai_builder',
        'draft_publish'      => 'ai_builder',
        'ai_geo_suggest'     => 'ai_builder',
        // 内容智能采集
        'collect_start'      => 'ai_collect',
        'collect_step'       => 'ai_collect',
        'collect_confirm'    => 'ai_collect',
        'collect_manual'     => 'ai_collect',
        // AI 自动修复 / 建议采纳
        'aihealth_fix_adopt' => 'ai_fix',
        'seo_fix_adopt'      => 'ai_fix',
        'ai_geo_accept'      => 'ai_fix',
        'kb_adopt'           => 'ai_fix',
        // AI 批量问答生成
        'geofaq_generate'    => 'ai_geofaq',
        'geofaq_confirm'     => 'ai_geofaq',
        // 第三方素材与地图增强
        'unsplash_search'    => 'ai_assets',
        'unsplash_download'  => 'ai_assets',
        'map_analyze'        => 'ai_assets',
        'map_write_draft'    => 'ai_assets',
    ];

    /** action => 被拦后回跳的后台页面（$a） */
    private const ACTION_PAGE_MAP = [
        'ai_generate'        => 'ai',
        'ai_accept'          => 'ai',
        'ai_geo_suggest'     => 'ai',
        'ai_geo_accept'      => 'ai',
        'ai_gen_draft'       => 'content',
        'draft_publish'      => 'content',
        'collect_start'      => 'collect',
        'collect_step'       => 'collect',
        'collect_confirm'    => 'collect',
        'collect_manual'     => 'collect',
        'aihealth_fix_adopt' => 'aihealth',
        'seo_fix_adopt'      => 'seo',
        'kb_adopt'           => 'knowledge',
        'geofaq_generate'    => 'geofaq',
        'geofaq_confirm'     => 'geofaq',
        'unsplash_search'    => 'content',
        'unsplash_download'  => 'content',
        'map_analyze'        => 'migrate',
        'map_write_draft'    => 'migrate',
    ];

    /** AJAX 动作：返回结构化 JSON 而非 302，避免前端 r.json() 解析 HTML 报错 */
    private const AJAX_ACTIONS = [
        'collect_start', 'collect_step', 'collect_confirm', 'collect_manual',
        'unsplash_search', 'unsplash_download',
    ];

    public const BUY_URL = 'https://cms.wang/pricing';

    /**
     * 后台「主价值即 AI 生产力」的模块：$a => 主 feature。
     * 只用于 L1 展示层（侧栏锁标 + 页顶价值卡），不参与任何拦截判定。
     * aihealth（只读体检）、migrate（数据搬运）、license（转化入口）主价值免费，一律不加锁标。
     */
    public const PAGE_FEATURE_MAP = [
        'ai'      => 'ai_builder',
        'collect' => 'ai_collect',
        'geofaq'  => 'ai_geofaq',
    ];

    /** 页面价值卡：feature => [功能名, 三条能力点] */
    public const PAGE_VALUE = [
        'ai_builder' => ['AI 内容生成', [
            '一键批量生成文章 / 产品 / 案例正文',
            'AI 生成 GEO 优化建议并一键采纳',
            'AI 从零生成草稿，人工审核后发布',
        ]],
        'ai_collect' => ['内容智能采集', [
            '自动抓取目标站点并结构化提取',
            '分批采集、逐条人工确认入库',
            '采集结果批量转草稿或直接发布',
        ]],
        'ai_geofaq' => ['AI 批量问答生成', [
            '按行业批量生成 GEO 问答',
            '问答草稿一键确认写入知识库',
            '让 AI 搜索更易引用你的内容',
        ]],
    ];

    /** 免费版已可用的能力（价值卡/授权页对照，与分级矩阵 3.1 保持一致） */
    public const FREE_HIGHLIGHTS = [
        '建站 / 内容 / 页面 · 完整可用',
        '全站 SEO·GEO 与 AI 收录 · 完整输出',
        '体检 / 扫描 / 报告 · 免费查看',
    ];

    /** 该后台页面是否需要展示价值卡；返回主 feature 或 null */
    public static function pageFeature(string $page): ?string
    {
        return self::PAGE_FEATURE_MAP[$page] ?? null;
    }

    /** 侧栏是否需要小锁标记（纯展示，不影响可点击性） */
    public static function navLocked(string $page): bool
    {
        return self::pageFeature($page) !== null;
    }

    /** 供视图层做按钮视觉标记使用：所有受限 action 名 */
    public static function lockedActions(): array
    {
        return array_keys(self::ACTION_FEATURE_MAP);
    }

    /**
     * 是否需要拦截。
     * @return string|null 需要但缺失的 feature key；null 表示放行。
     */
    public static function blocked(string $action, LicenseManager $lm): ?string
    {
        $feature = self::ACTION_FEATURE_MAP[$action] ?? null;
        if ($feature === null) {
            return null;
        }
        return $lm->hasFeature($feature) ? null : $feature;
    }

    public static function label(string $feature): string
    {
        return self::FEATURE_LABELS[$feature] ?? $feature;
    }

    public static function pageFor(string $action): string
    {
        return self::ACTION_PAGE_MAP[$action] ?? 'dashboard';
    }

    public static function isAjax(string $action): bool
    {
        return in_array($action, self::AJAX_ACTIONS, true);
    }

    /**
     * 纯逻辑判定（可单测）：命中时给出重定向目标与 JSON 载荷，不产生副作用。
     * @return array<string,mixed>
     */
    public static function decide(string $action, LicenseManager $lm): array
    {
        $feature = self::blocked($action, $lm);
        if ($feature === null) {
            return ['allowed' => true];
        }
        $label = self::label($feature);
        $message = $label . '需商业授权，请先前往 cms.wang 注册会员并购买授权码，再回到后台激活。';
        return [
            'allowed'  => false,
            'action'   => $action,
            'feature'  => $feature,
            'label'    => $label,
            'ajax'     => self::isAjax($action),
            'redirect' => 'index.php?a=' . self::pageFor($action)
                . '&err=license_required&f=' . rawurlencode($feature),
            'json'     => [
                'ok'       => false,
                'error'    => 'LICENSE_REQUIRED',
                'code'     => 'LICENSE_REQUIRED',
                'feature'  => $feature,
                'message'  => $message,
                'buy_url'  => self::BUY_URL,
            ],
        ];
    }

    /**
     * POST 分发钩子：放行则直接返回，命中则输出 JSON 或 302 后终止请求。
     * admin/index.php 只需在 switch($do) 前调用一次。
     */
    public static function enforce(string $action, LicenseManager $lm): void
    {
        $d = self::decide($action, $lm);
        if (!empty($d['allowed'])) {
            return;
        }
        if (!empty($d['ajax'])) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode($d['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        Env::redirect((string) $d['redirect'], 302);
        exit;
    }
}
