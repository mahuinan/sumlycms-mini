<?php
declare(strict_types=1);

namespace Mini;

/**
 * 行业 GEO 问答库：模板库读取 + {{变量}} 渲染 + 问答存储管理。
 *
 * 数据真源：
 *   - 模板库  storage/config/geo-faq-templates.json（纯文本配置，可扩展行业与问题）
 *   - 站点配置 site.json  → industry_type / industry_custom_vars / geo_faq{enabled,items}
 *
 * 设计原则：
 *   - 变量只从「全局变量 + 行业配置」读取，不硬编码站点特定值
 *   - 缺失变量保留 {{占位符}} 原样，静默不报错；渲染后检测残留用于预览提示
 *   - 合规：所有生成问答经 Rules::complianceViolations 扫描（仅通用绝对化词）
 *   - 单一真源：前台 4 处输出（faq 页 / JSON-LD / llms.txt / keywords）统一由本类取数
 */
final class GeoFaq
{
    private const TPL_FILE = 'geo-faq-templates.json';
    private const AI_INDUSTRIES_FILE = 'ai_industries.json';
    private const GENERIC_KEY = 'generic';

    /** 全局变量白名单（site.json 的 company / site 顶层字段） */
    private const GLOBAL_KEYS = [
        'company', 'city', 'service_area', 'address', 'phone',
        'business_hours', 'years', 'website_url', 'site_name', 'industry',
    ];

    // ------------------------------------------------------------------ 模板库

    /** 读取模板库；缺失/损坏时返回空数组（静默降级，不影响前台） */
    public static function templates(): array
    {
        $raw = FileWriter::read('config', self::TPL_FILE);
        if ($raw === '') { return []; }
        $doc = json_decode($raw, true);
        if (!is_array($doc)) { return []; }
        return is_array($doc['templates'] ?? null) ? $doc['templates'] : [];
    }

    /**
     * 行业下拉选项：[key => name]。
     * 真源 = ai_industries.json（系统 28 个标准行业画像），与 AI 内容偏好、GEO 归属共用同一套分类；
     * 再并入「只在问答模板库里出现」的专属行业，保证历史选项不丢失。
     */
    public static function industryOptions(): array
    {
        $out = [];
        // 1) 系统标准行业画像（下拉主体）
        $raw = FileWriter::read('config', self::AI_INDUSTRIES_FILE);
        if ($raw !== '') {
            $doc = json_decode($raw, true);
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($items as $key => $item) {
                if (is_array($item) && isset($item['label'])) { $out[(string) $key] = (string) $item['label']; }
            }
        }
        // 2) 问答模板库中的专属行业（如 trade/manufacturing 与画像 key 对齐则自然去重）
        foreach (self::templates() as $key => $t) {
            if ($key === self::GENERIC_KEY) { continue; } // 通用兜底模板不进下拉
            if (is_array($t) && isset($t['name']) && !isset($out[$key])) {
                $out[(string) $key] = (string) $t['name'];
            }
        }
        return $out;
    }

    /** 行业显示名（优先标准画像 label，其次专属模板 name） */
    public static function industryLabel(string $key): string
    {
        $opts = self::industryOptions();
        return isset($opts[$key]) ? (string) $opts[$key] : '';
    }

    /**
     * 某行业模板实际引用的自定义变量 key 列表。
     * 后台据此联动：只显示当前行业用得到的字段；通用模板返回空数组（提示用户无需填写）。
     */
    public static function usedCustomVars(string $key): array
    {
        $questions = json_encode(self::template($key)['questions'] ?? [], JSON_UNESCAPED_UNICODE);
        if (!is_string($questions)) { return []; }
        $used = [];
        foreach (self::customFieldKeys() as $vk) {
            if (strpos($questions, '{{' . $vk . '}}') !== false || strpos($questions, '{{ ' . $vk . ' }}') !== false) {
                $used[] = $vk;
            }
        }
        return $used;
    }

    /**
     * 某行业的模板定义。
     * 有专属模板 → 用专属；否则回退 generic 通用模板，并把 {{industry}} 注入为该行业的标准名称，
     * 保证 28 个行业任选其一都能生成合规问答（无需为每个行业单独写模板）。
     */
    public static function template(string $key): array
    {
        $tpls = self::templates();
        $t = $tpls[$key] ?? null;
        if (is_array($t) && !empty($t['questions'])) { return $t; }

        $g = $tpls[self::GENERIC_KEY] ?? null;
        if (!is_array($g)) { return is_array($t) ? $t : []; }
        $label = self::industryLabel($key);
        if ($label !== '') {
            $vars = is_array($g['variables'] ?? null) ? $g['variables'] : [];
            $vars['industry'] = $label;
            $g['variables'] = $vars;
        }
        return $g;
    }

    /** 可填自定义字段定义（唯一说明源来自配置 custom_fields）：[key => {label,desc,example}] */
    public static function customFields(): array
    {
        $raw = FileWriter::read('config', self::TPL_FILE);
        if ($raw === '') { return []; }
        $doc = json_decode($raw, true);
        $fields = is_array($doc['custom_fields'] ?? null) ? $doc['custom_fields'] : [];
        $out = [];
        foreach ($fields as $key => $f) {
            if (!is_array($f) || !isset($f['label'])) { continue; }
            $out[(string) $key] = [
                'label'   => (string) $f['label'],
                'desc'    => (string) ($f['desc'] ?? ''),
                'example' => (string) ($f['example'] ?? ''),
            ];
        }
        return $out;
    }

    /** 自定义字段 key 全集（后台表单生成 + 保存白名单共用） */
    public static function customFieldKeys(): array
    {
        return array_keys(self::customFields());
    }

    /** 行业模板内置变量（可被站点 industry_custom_vars 覆盖） */
    public static function templateVars(string $key): array
    {
        $v = self::template($key)['variables'] ?? null;
        return is_array($v) ? $v : [];
    }

    // ------------------------------------------------------------------ 变量引擎

    /**
     * 构建变量表：全局 site 变量 + 模板默认变量 + 站点自定义变量（后者优先级最高）。
     * service_area 数组转中文顿号；business_hours 用 BusinessHours 展示串。
     */
    public static function variables(array $site, string $industryKey, array $customVars = []): array
    {
        $co = $site['company'] ?? [];
        $areas = $co['service_area'] ?? '';
        $areaText = is_array($areas)
            ? implode('、', array_values(array_filter(array_map('trim', $areas), 'strlen')))
            : trim((string) $areas);

        $founded = trim((string) ($customVars['founded_year'] ?? ''));
        if ($founded === '' || !preg_match('/^(19|20)\d{2}$/', $founded)) { $founded = ''; }
        $years = $founded !== '' ? max(0, (int) date('Y') - (int) $founded) : '';

        $bhText = '';
        try { $bhText = implode('；', BusinessHours::displayLines($site)); } catch (\Throwable $e) { $bhText = ''; }

        $global = [
            'company'        => trim((string) ($co['name'] ?? '')) !== '' ? (string) $co['name'] : (string) ($site['name'] ?? ''),
            'site_name'      => (string) ($site['name'] ?? ''),
            'city'           => trim((string) ($co['city'] ?? '')) !== '' ? (string) $co['city'] : (string) ($co['geo']['city'] ?? ''),
            'service_area'   => $areaText,
            'address'        => (string) ($co['address'] ?? ''),
            'phone'          => (string) ($co['phone'] ?? ''),
            'business_hours' => $bhText,
            'years'          => $years === '' ? '' : (string) $years,
            'website_url'    => (string) ($site['base_url'] ?? ''),
            'industry'       => (string) ($co['industry'] ?? ''),
        ];

        // 优先级：全局 < 模板默认 < 站点自定义
        $vars = array_merge($global, self::templateVars($industryKey), $customVars);
        // founded_year 需保留给 years 计算后的展示，但不允许覆盖上面已算好的 years
        $vars['years'] = $global['years'];
        return $vars;
    }

    /**
     * 递归替换 {{key}} → 值。无匹配的占位符保留原样（不删除）。
     * 空值同样替换为 ''（视为已提供但为空），由 unresolved() 提示完善。
     */
    public static function render(string $text, array $vars): string
    {
        return preg_replace_callback('/\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/', function ($m) use ($vars) {
            $key = $m[1];
            return array_key_exists($key, $vars) ? (string) $vars[$key] : $m[0];
        }, $text) ?? $text;
    }

    /** 检测未替换的 {{占位符}}（用于预览提示） */
    public static function unresolved(string $text): array
    {
        if (!preg_match_all('/\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/', $text, $m)) { return []; }
        return array_values(array_unique($m[1]));
    }

    /**
     * 用模板渲染出预览问答（不写盘）。
     * 返回：['industry'=>key, 'name'=>..., 'questions'=>[ {id,q,a,unresolved:[...],violations:[...]} ]]
     */
    public static function preview(string $industryKey, array $site, array $customVars = []): array
    {
        $tpl = self::template($industryKey);
        if (!$tpl) { return ['industry' => $industryKey, 'name' => '', 'questions' => []]; }
        $vars = self::variables($site, $industryKey, $customVars);
        $questions = [];
        foreach (($tpl['questions'] ?? []) as $q) {
            if (!is_array($q)) { continue; }
            $qa = self::render((string) ($q['q'] ?? ''), $vars);
            $aa = self::render((string) ($q['a'] ?? ''), $vars);
            $unresolved = array_values(array_unique(array_merge(self::unresolved($qa), self::unresolved($aa))));
            $violations = self::compliance([$qa, $aa]);
            $questions[] = [
                'id'         => (string) ($q['id'] ?? ''),
                'q'          => $qa,
                'a'          => $aa,
                'unresolved' => $unresolved,
                'violations' => $violations,
            ];
        }
        return ['industry' => $industryKey, 'name' => (string) ($tpl['name'] ?? ''), 'questions' => $questions];
    }

    /** 广告法合规扫描：仅通用绝对化词，复用 Rules 单一真源 */
    public static function compliance(array $texts): array
    {
        $hits = [];
        foreach ($texts as $t) {
            foreach (Rules::complianceViolations((string) $t) as $v) {
                $label = is_array($v) ? (string) ($v['word'] ?? $v['label'] ?? '') : (string) $v;
                if ($label !== '' && !in_array($label, $hits, true)) { $hits[] = $label; }
            }
        }
        return $hits;
    }

    // ------------------------------------------------------------------ 存储管理

    /** 读取 geo_faq 配置（带默认骨架，向后兼容旧 site.json） */
    public static function config(array $site): array
    {
        $g = $site['geo_faq'] ?? [];
        if (!is_array($g)) { $g = []; }
        return [
            'enabled'      => (bool) ($g['enabled'] ?? true),
            'auto_generate'=> (bool) ($g['auto_generate'] ?? false),
            'items'        => is_array($g['items'] ?? null) ? array_values($g['items']) : [],
        ];
    }

    /** 前台可见问答（enabled 且 q/a 非空），附稳定锚点 id */
    public static function visibleItems(array $site): array
    {
        $cfg = self::config($site);
        if (!$cfg['enabled']) { return []; }
        $out = [];
        foreach ($cfg['items'] as $it) {
            if (!is_array($it) || empty($it['enabled'])) { continue; }
            $q = trim((string) ($it['q'] ?? ''));
            $a = trim((string) ($it['a'] ?? ''));
            if ($q === '' || $a === '') { continue; }
            $out[] = [
                'id'       => (string) ($it['id'] ?? ''),
                'q'        => $q,
                'a'        => $a,
                'question' => $q,
                'answer'   => $a,
                'source'   => (string) ($it['source'] ?? 'template'),
            ];
        }
        return $out;
    }

    /** 关键词串（供 meta keywords 追加）：从启用问答的问题里提取，去重，最多 8 条 */
    public static function keywords(array $site): string
    {
        $parts = [];
        foreach (self::visibleItems($site) as $it) {
            $q = $it['q'];
            if (mb_strlen($q) >= 4 && mb_strlen($q) <= 40 && !in_array($q, $parts, true)) {
                $parts[] = $q;
                if (count($parts) >= 8) { break; }
            }
        }
        return implode(',', $parts);
    }
}
