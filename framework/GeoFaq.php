<?php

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
    const TPL_FILE = 'geo-faq-templates.json';
    const AI_INDUSTRIES_FILE = 'ai_industries.json';
    const GENERIC_KEY = 'generic';
    /** 全局变量白名单（site.json 的 company / site 顶层字段） */
    const GLOBAL_KEYS = ['company', 'city', 'service_area', 'address', 'phone', 'business_hours', 'years', 'website_url', 'site_name', 'industry'];
    // ------------------------------------------------------------------ 模板库
    /** 读取模板库；缺失/损坏时返回空数组（静默降级，不影响前台） */
    public static function templates()
    {
        $raw = FileWriter::read('config', self::TPL_FILE);
        if ($raw === '') {
            return [];
        }
        $doc = json_decode($raw, true);
        if (!is_array($doc)) {
            return [];
        }
        return is_array(isset($doc['templates']) ? $doc['templates'] : null) ? $doc['templates'] : [];
    }
    /**
     * 行业下拉选项：[key => name]。
     * 真源 = ai_industries.json（系统 28 个标准行业画像），与 AI 内容偏好、GEO 归属共用同一套分类；
     * 再并入「只在问答模板库里出现」的专属行业，保证历史选项不丢失。
     */
    public static function industryOptions()
    {
        $out = [];
        // 1) 系统标准行业画像（下拉主体）
        $raw = FileWriter::read('config', self::AI_INDUSTRIES_FILE);
        if ($raw !== '') {
            $doc = json_decode($raw, true);
            $items = is_array(isset($doc['items']) ? $doc['items'] : null) ? $doc['items'] : [];
            foreach ($items as $key => $item) {
                if (is_array($item) && isset($item['label'])) {
                    $out[(string) $key] = (string) $item['label'];
                }
            }
        }
        // 2) 问答模板库中的专属行业（如 trade/manufacturing 与画像 key 对齐则自然去重）
        foreach (self::templates() as $key => $t) {
            if ($key === self::GENERIC_KEY) {
                continue;
            }
            // 通用兜底模板不进下拉
            if (is_array($t) && isset($t['name']) && !isset($out[$key])) {
                $out[(string) $key] = (string) $t['name'];
            }
        }
        return $out;
    }
    /** 行业显示名（优先标准画像 label，其次专属模板 name） */
    public static function industryLabel($key)
    {
        $opts = self::industryOptions();
        return isset($opts[$key]) ? (string) $opts[$key] : '';
    }
    /**
     * 某行业模板实际引用的自定义变量 key 列表。
     * 后台据此联动：只显示当前行业用得到的字段；通用模板返回空数组（提示用户无需填写）。
     */
    public static function usedCustomVars($key)
    {
        $questions = json_encode(($__cg56_1 = self::template($key)) !== null && isset($__cg56_1['questions']) ? $__cg56_1['questions'] : [], JSON_UNESCAPED_UNICODE);
        if (!is_string($questions)) {
            return [];
        }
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
    public static function template($key)
    {
        $tpls = self::templates();
        $t = isset($tpls[$key]) ? $tpls[$key] : null;
        if (is_array($t) && !empty($t['questions'])) {
            return $t;
        }
        $g = isset($tpls[self::GENERIC_KEY]) ? $tpls[self::GENERIC_KEY] : null;
        if (!is_array($g)) {
            return is_array($t) ? $t : [];
        }
        $label = self::industryLabel($key);
        if ($label !== '') {
            $vars = is_array(isset($g['variables']) ? $g['variables'] : null) ? $g['variables'] : [];
            $vars['industry'] = $label;
            $g['variables'] = $vars;
        }
        return $g;
    }
    /** 可填自定义字段定义（唯一说明源来自配置 custom_fields）：[key => {label,desc,example}] */
    public static function customFields()
    {
        $raw = FileWriter::read('config', self::TPL_FILE);
        if ($raw === '') {
            return [];
        }
        $doc = json_decode($raw, true);
        $fields = is_array(isset($doc['custom_fields']) ? $doc['custom_fields'] : null) ? $doc['custom_fields'] : [];
        $out = [];
        foreach ($fields as $key => $f) {
            if (!is_array($f) || !isset($f['label'])) {
                continue;
            }
            $out[(string) $key] = ['label' => (string) $f['label'], 'desc' => (string) (isset($f['desc']) ? $f['desc'] : ''), 'example' => (string) (isset($f['example']) ? $f['example'] : '')];
        }
        return $out;
    }
    /** 自定义字段 key 全集（后台表单生成 + 保存白名单共用） */
    public static function customFieldKeys()
    {
        return array_keys(self::customFields());
    }
    /** 行业模板内置变量（可被站点 industry_custom_vars 覆盖） */
    public static function templateVars($key)
    {
        $v = ($__cg56_2 = self::template($key)) !== null && isset($__cg56_2['variables']) ? $__cg56_2['variables'] : null;
        return is_array($v) ? $v : [];
    }
    // ------------------------------------------------------------------ 变量引擎
    /**
     * 构建变量表：全局 site 变量 + 模板默认变量 + 站点自定义变量（后者优先级最高）。
     * service_area 数组转中文顿号；business_hours 用 BusinessHours 展示串。
     */
    public static function variables($site, $industryKey, $customVars = [])
    {
        $co = isset($site['company']) ? $site['company'] : [];
        $areas = isset($co['service_area']) ? $co['service_area'] : '';
        $areaText = is_array($areas) ? implode('、', array_values(array_filter(array_map('trim', $areas), 'strlen'))) : trim((string) $areas);
        $founded = trim((string) (isset($customVars['founded_year']) ? $customVars['founded_year'] : ''));
        if ($founded === '' || !preg_match('/^(19|20)\d{2}$/', $founded)) {
            $founded = '';
        }
        $years = $founded !== '' ? max(0, (int) date('Y') - (int) $founded) : '';
        $bhText = '';
        try {
            $bhText = implode('；', BusinessHours::displayLines($site));
        } catch (\Exception $e) {
            $bhText = '';
        }
        $global = ['company' => trim((string) (isset($co['name']) ? $co['name'] : '')) !== '' ? (string) $co['name'] : (string) (isset($site['name']) ? $site['name'] : ''), 'site_name' => (string) (isset($site['name']) ? $site['name'] : ''), 'city' => trim((string) (isset($co['city']) ? $co['city'] : '')) !== '' ? (string) $co['city'] : (string) (isset($co['geo']['city']) ? $co['geo']['city'] : ''), 'service_area' => $areaText, 'address' => (string) (isset($co['address']) ? $co['address'] : ''), 'phone' => (string) (isset($co['phone']) ? $co['phone'] : ''), 'business_hours' => $bhText, 'years' => $years === '' ? '' : (string) $years, 'website_url' => (string) (isset($site['base_url']) ? $site['base_url'] : ''), 'industry' => (string) (isset($co['industry']) ? $co['industry'] : '')];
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
    public static function render($text, $vars)
    {
        return ($__cg56_3 = preg_replace_callback('/\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/', function ($m) use ($vars) {
            $key = $m[1];
            return array_key_exists($key, $vars) ? (string) $vars[$key] : $m[0];
        }, $text)) !== null ? $__cg56_3 : $text;
    }
    /** 检测未替换的 {{占位符}}（用于预览提示） */
    public static function unresolved($text)
    {
        if (!preg_match_all('/\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/', $text, $m)) {
            return [];
        }
        return array_values(array_unique($m[1]));
    }
    /**
     * 用模板渲染出预览问答（不写盘）。
     * 返回：['industry'=>key, 'name'=>..., 'questions'=>[ {id,q,a,unresolved:[...],violations:[...]} ]]
     */
    public static function preview($industryKey, $site, $customVars = [])
    {
        $tpl = self::template($industryKey);
        if (!$tpl) {
            return ['industry' => $industryKey, 'name' => '', 'questions' => []];
        }
        $vars = self::variables($site, $industryKey, $customVars);
        $questions = [];
        foreach (isset($tpl['questions']) ? $tpl['questions'] : [] as $q) {
            if (!is_array($q)) {
                continue;
            }
            $qa = self::render((string) (isset($q['q']) ? $q['q'] : ''), $vars);
            $aa = self::render((string) (isset($q['a']) ? $q['a'] : ''), $vars);
            $unresolved = array_values(array_unique(array_merge(self::unresolved($qa), self::unresolved($aa))));
            $violations = self::compliance([$qa, $aa]);
            $questions[] = ['id' => (string) (isset($q['id']) ? $q['id'] : ''), 'q' => $qa, 'a' => $aa, 'unresolved' => $unresolved, 'violations' => $violations];
        }
        return ['industry' => $industryKey, 'name' => (string) (isset($tpl['name']) ? $tpl['name'] : ''), 'questions' => $questions];
    }
    /** 广告法合规扫描：仅通用绝对化词，复用 Rules 单一真源 */
    public static function compliance($texts)
    {
        $hits = [];
        foreach ($texts as $t) {
            foreach (Rules::complianceViolations((string) $t) as $v) {
                $label = is_array($v) ? (string) (isset($v['word']) ? $v['word'] : (isset($v['label']) ? $v['label'] : '')) : (string) $v;
                if ($label !== '' && !in_array($label, $hits, true)) {
                    $hits[] = $label;
                }
            }
        }
        return $hits;
    }
    // ------------------------------------------------------------------ 存储管理
    /** 读取 geo_faq 配置（带默认骨架，向后兼容旧 site.json） */
    public static function config($site)
    {
        $g = isset($site['geo_faq']) ? $site['geo_faq'] : [];
        if (!is_array($g)) {
            $g = [];
        }
        return ['enabled' => (bool) (isset($g['enabled']) ? $g['enabled'] : true), 'auto_generate' => (bool) (isset($g['auto_generate']) ? $g['auto_generate'] : false), 'items' => is_array(isset($g['items']) ? $g['items'] : null) ? array_values($g['items']) : []];
    }
    /** 前台可见问答（enabled 且 q/a 非空），附稳定锚点 id */
    public static function visibleItems($site)
    {
        $cfg = self::config($site);
        if (!$cfg['enabled']) {
            return [];
        }
        $out = [];
        foreach ($cfg['items'] as $it) {
            if (!is_array($it) || empty($it['enabled'])) {
                continue;
            }
            $q = trim((string) (isset($it['q']) ? $it['q'] : ''));
            $a = trim((string) (isset($it['a']) ? $it['a'] : ''));
            if ($q === '' || $a === '') {
                continue;
            }
            $out[] = ['id' => (string) (isset($it['id']) ? $it['id'] : ''), 'q' => $q, 'a' => $a, 'question' => $q, 'answer' => $a, 'source' => (string) (isset($it['source']) ? $it['source'] : 'template')];
        }
        return $out;
    }
    /** 关键词串（供 meta keywords 追加）：从启用问答的问题里提取，去重，最多 8 条 */
    public static function keywords($site)
    {
        $parts = [];
        foreach (self::visibleItems($site) as $it) {
            $q = $it['q'];
            if (mb_strlen($q) >= 4 && mb_strlen($q) <= 40 && !in_array($q, $parts, true)) {
                $parts[] = $q;
                if (count($parts) >= 8) {
                    break;
                }
            }
        }
        return implode(',', $parts);
    }
}