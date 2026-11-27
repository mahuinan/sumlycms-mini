<?php

namespace Mini;

/**
 * GEO 知识诊断引擎（纯计算，零 IO 副作用、零外部依赖）。
 *
 * 三类诊断，全部只读输入数组、返回结构化结果，不依赖任何后台全局函数：
 *   1. 知识库完整性：逐实体检查其类型关键字段（取自 Knowledge::skeleton）是否填写；
 *      覆盖度提示：某类型零实体 = 待补充（非错误，站点可不覆盖全部类型）。
 *   2. 事实冲突（C4 轻量）：比对 site.json.company 与 knowledge.json 企业实体的同名字段；
 *      页面 frontmatter 的服务地区属页面级差异标注，不计入冲突（避免误报）。
 *   3. 企业基础字段：沿用现有 geoHealth 口径内联实现（8 项），补全缺口清单。
 *
 * 所有缺口项含「字段/级别/原因/建议/直达编辑链接」，前台明确标注：
 *   「仅系统诊断，不代表 AI 平台引用」——避免过度承诺。
 *
 * 约定：本类不判断工商信息真伪，只做结构完整性与跨源一致性核对；
 *       空字段不阻断、不臆造值；不改写任何真源数据。
 */
final class GeoAudit
{
    const DISCLAIMER = '仅系统诊断，不代表 AI 平台引用';
    /** 企业基础字段（与现有 geoHealth 8 项口径一致，内联避免跨层依赖） */
    const BASE_FIELDS = ['name' => '公司名称', 'credit_code' => '统一社会信用代码', 'address' => '详细地址', 'city' => '所在城市', 'postal_code' => '邮编', 'phone' => '联系电话', 'geo_coords' => '经纬度', 'service_area' => '服务区域'];
    /** 跨源冲突核对：site.json.company 键 => knowledge 企业实体字段别名（含实体 name 特例键 __name__） */
    const CONCEPTS = ['name' => ['公司名称', ['__name__', 'name', 'company_name']], 'phone' => ['联系电话', ['phone', 'tel', 'telephone']], 'email' => ['联系邮箱', ['email', 'mail']], 'city' => ['所在城市', ['city', '所在城市']], 'service_area' => ['服务区域', ['service_area', '服务地区', 'coverage']]];
    /**
     * 主诊断：返回完整报告。
     *
     * @param array $site  Config::get('site')
     * @param array $pages Cache::index() 的内容页（含 meta；保留参数供后续扩展）
     * @param array $kb    Knowledge::all()
     */
    public static function audit($site, $pages, $kb)
    {
        $issues = [];
        $add = static function ($severity, $category, $field, $reason, $suggest, $edit = '') use (&$issues) {
            $issues[] = ['severity' => $severity, 'category' => $category, 'field' => $field, 'reason' => $reason, 'suggest' => $suggest, 'edit' => $edit];
        };
        $entities = isset($kb['entities']) && is_array($kb['entities']) ? $kb['entities'] : [];
        // —— 1) 知识库完整性 ——
        foreach (Knowledge::types() as $type) {
            $meta = Knowledge::typeMeta($type);
            $list = isset($entities[$type]) && is_array($entities[$type]) ? $entities[$type] : [];
            $keyFields = isset($meta['fields']) ? $meta['fields'] : [];
            if (!$list) {
                $add('info', '覆盖度', $meta['label'], '知识库暂无「' . $meta['label'] . '」实体，GEO 输出中该维度为空', '如企业确有此类信息可在「GEO 知识库」补充；无则不填', 'index.php?a=knowledge&type=' . $type);
                continue;
            }
            foreach ($list as $e) {
                if (!is_array($e)) {
                    continue;
                }
                $id = (string) (isset($e['id']) ? $e['id'] : '');
                $name = trim((string) (isset($e['name']) ? $e['name'] : ''));
                $label = $name !== '' ? $name : $meta['label'] . '·' . $id;
                $edit = 'index.php?a=knowledge&type=' . $type . '&edit=' . urlencode($id);
                $fields = isset($e['fields']) && is_array($e['fields']) ? $e['fields'] : [];
                if ($name === '') {
                    $add('warn', '完整性', $meta['label'] . '·名称', '实体缺少名称，AI 无法识别主体', '补填实体名称', $edit);
                }
                foreach ($keyFields as $kf) {
                    if (trim((string) (isset($fields[$kf]) ? $fields[$kf] : '')) === '') {
                        $add('info', '完整性', $meta['label'] . '·' . $kf, '实体「' . $label . '」未填写关键字段 ' . $kf, '如掌握该信息请补充，建议附来源便于核对', $edit);
                    }
                }
                $status = (string) (isset($e['status']) ? $e['status'] : Knowledge::STATUS_PENDING);
                if ($status !== Knowledge::STATUS_APPROVED) {
                    $add('warn', '待审核', $meta['label'] . '·' . $label, '该实体状态为待审核，不会进入 llms.txt / ai-context.json 输出', '人工核对内容真实性后，在知识库点击「通过」', 'index.php?a=knowledge&type=' . $type);
                } elseif ((string) (isset($e['source']) ? $e['source'] : '') === 'ai') {
                    $add('warn', '来源', $meta['label'] . '·' . $label, '该实体来自 AI 草稿且已通过，请确认已人工核对事实', '复核来源与措辞，避免臆造信息被 AI 引用', $edit);
                }
            }
        }
        // —— 2) 事实冲突（C4 轻量）：site.json.company ↔ knowledge 企业实体 ——
        $company = isset($entities['company']) && is_array($entities['company']) ? $entities['company'] : [];
        foreach (self::CONCEPTS as $siteKey => list($label, $aliases)) {
            $siteVal = trim((string) (isset($site['company'][$siteKey]) ? $site['company'][$siteKey] : ''));
            if ($siteVal === '') {
                continue;
            }
            foreach ($company as $e) {
                if (!is_array($e)) {
                    continue;
                }
                $fields = isset($e['fields']) && is_array($e['fields']) ? $e['fields'] : [];
                $kbVal = '';
                foreach ($aliases as $al) {
                    if ($al === '__name__') {
                        $cand = trim((string) (isset($e['name']) ? $e['name'] : ''));
                    } else {
                        $cand = trim((string) (isset($fields[$al]) ? $fields[$al] : ''));
                    }
                    if ($cand !== '') {
                        $kbVal = $cand;
                        break;
                    }
                }
                if ($kbVal === '') {
                    continue;
                }
                if (self::normalize($siteVal) === self::normalize($kbVal)) {
                    continue;
                }
                $add('warn', '事实冲突', $label, '站点信息为「' . $siteVal . '」，知识库企业档案为「' . $kbVal . '」，两处不一致', '以 site.json 为真源核对并统一；知识库条目同步修改', 'index.php?a=knowledge&type=company&edit=' . urlencode((string) (isset($e['id']) ? $e['id'] : '')));
            }
        }
        // —— 3) 企业基础字段（内联，沿用 geoHealth 8 项口径）——
        $co = isset($site['company']) ? $site['company'] : [];
        $geo = isset($co['geo']) && is_array($co['geo']) ? $co['geo'] : [];
        foreach (self::BASE_FIELDS as $key => $label) {
            $val = $key === 'geo_coords' ? trim((string) (isset($geo['lat']) ? $geo['lat'] : '')) !== '' && trim((string) (isset($geo['lng']) ? $geo['lng'] : '')) !== '' ? 'set' : '' : trim((string) (isset($co[$key]) ? $co[$key] : ''));
            if ($val === '') {
                $add('warn', '企业基础', $label, '企业基础字段「' . $label . '」缺失', self::baseSuggest($key, $site), 'index.php?a=settings&tab=site');
            } elseif ($key === 'geo_coords') {
                $lat = (string) (isset($geo['lat']) ? $geo['lat'] : '');
                $lng = (string) (isset($geo['lng']) ? $geo['lng'] : '');
                if (!preg_match('/^-?\d{1,3}\.\d{1,8}$/', $lat) || !preg_match('/^-?\d{1,3}\.\d{1,8}$/', $lng)) {
                    $add('warn', '企业基础', $label, '经纬度格式可疑（' . $lat . ', ' . $lng . '），需人工核对', '在地图查询 WGS84 坐标后填写', 'index.php?a=settings&tab=site');
                }
            }
        }
        // 汇总 + 排序：error > warn > info，同类按字段
        $errors = 0;
        $warns = 0;
        $infos = 0;
        foreach ($issues as $i) {
            if ($i['severity'] === 'error') {
                $errors++;
            } elseif ($i['severity'] === 'warn') {
                $warns++;
            } else {
                $infos++;
            }
        }
        $rank = ['error' => 0, 'warn' => 1, 'info' => 2];
        usort($issues, static function ($a, $b) use ($rank) {
            $ra = isset($rank[$a['severity']]) ? $rank[$a['severity']] : 3;
            $rb = isset($rank[$b['severity']]) ? $rank[$b['severity']] : 3;
            if ($ra !== $rb) {
                return $ra === $rb ? 0 : ($ra < $rb ? -1 : 1);
            }
            if ($a['category'] !== $b['category']) {
                return strcmp($a['category'], $b['category']);
            }
            return strcmp($a['field'], $b['field']);
        });
        $entityTotal = 0;
        $approvedTotal = 0;
        foreach ($entities as $list) {
            if (!is_array($list)) {
                continue;
            }
            $entityTotal += count($list);
            foreach ($list as $e) {
                if (is_array($e) && (string) (isset($e['status']) ? $e['status'] : '') === Knowledge::STATUS_APPROVED) {
                    $approvedTotal++;
                }
            }
        }
        $covered = 0;
        foreach (Knowledge::types() as $t) {
            if (!empty($entities[$t])) {
                $covered++;
            }
        }
        $typesTotal = count(Knowledge::types());
        return ['generated_at' => date('Y-m-d H:i:s'), 'disclaimer' => self::DISCLAIMER, 'issues' => $issues, 'total' => count($issues), 'errors' => $errors, 'warns' => $warns, 'infos' => $infos, 'entities_total' => $entityTotal, 'entities_approved' => $approvedTotal, 'types_covered' => $covered, 'types_total' => $typesTotal, 'score' => self::score($issues)];
    }
    private static function baseSuggest($key, $site)
    {
        $co = isset($site['company']) ? $site['company'] : [];
        switch ($key) {
            case 'credit_code':
                return '如有营业执照，填写 18 位统一社会信用代码（可选）';
            case 'postal_code':
                return '填写 6 位邮政编码';
            case 'geo_coords':
                return '在地图查询 ' . ((isset($co['city']) ? $co['city'] : '') ? isset($co['city']) ? $co['city'] : '' : '公司所在城市') . ' 的 WGS84 坐标后填写';
            case 'address':
                return '按「省-市-区-街道门牌」补全详细地址';
            case 'service_area':
                return '按实际业务覆盖填写，如「华东,华南,全国」';
            default:
                return '在「设置 → 网站信息」补全该字段';
        }
    }
    /** 归一：去所有空白 + 全角括号统一 + 小写，避免格式差异误报冲突 */
    private static function normalize($s)
    {
        $s = ($__cg56_1 = preg_replace('/\s+/u', '', $s)) !== null ? $__cg56_1 : $s;
        $s = str_replace(['（', '）', '，'], ['(', ')', ','], $s);
        return mb_strtolower($s);
    }
    /** 简单评分：100 起扣，error -15 / warn -6 / info -1，封顶 0~100 */
    private static function score($issues)
    {
        $score = 100;
        foreach ($issues as $i) {
            $score -= $i['severity'] === 'error' ? 15 : ($i['severity'] === 'warn' ? 6 : 1);
        }
        return max(0, min(100, $score));
    }
}