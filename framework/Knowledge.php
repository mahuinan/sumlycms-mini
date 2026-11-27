<?php

namespace Mini;

/**
 * GEO 企业知识库（增量结构化事实层，纯文件存储，零数据库）。
 *
 * 定位：企业基础信息真源仍是 site.json.company，本库只补充 site.json 装不下的
 * 结构化实体（品牌/产品/服务/资质/案例/地区/FAQ）。绝不反向改写 site.json 或内容 Markdown，
 * 遵守「CMS 内容资产 → GEO 输出」单向链路。
 *
 * 存储：storage/config/knowledge.json
 *   entities.{type}[] = { id, name, fields{}, source, status(pending|approved), relations[], updated_at }
 *   - source: manual(手工) / ai(AI草稿,须人工审核) / import(迁移)
 *   - status: pending(待审核,不输出) / approved(已通过,进 GEO 输出)
 *   - relations: [{"type":"related_to","target":"<entity-id>"}] 简单关系数组
 *
 * 全部配置驱动：类型白名单取自骨架 entities 键；新增类型只需改 knowledge.json 骨架。
 */
final class Knowledge
{
    const FILE = 'knowledge.json';
    const STATUS_PENDING = 'pending';
    const STATUS_APPROVED = 'approved';
    /** 实体类型骨架（键即类型白名单；值预留字段说明，供后台表单参考） */
    public static function skeleton()
    {
        return ['version' => '1.0', '_note' => 'GEO 增量结构化知识层。企业基础信息真源为 site.json company；本库只补充结构化实体与扩展事实。status=approved 才纳入 GEO 输出与诊断；所有新增须人工核对后审核，不自动采信 AI。', 'entities' => ['company' => ['label' => '企业档案', 'fields' => ['founded_year', 'employees', 'business_license', 'qualification']], 'brand' => ['label' => '品牌', 'fields' => ['slogan', 'founded_year', 'description']], 'product' => ['label' => '产品', 'fields' => ['category', 'model', 'spec', 'advantage']], 'service' => ['label' => '服务', 'fields' => ['scope', 'process', 'deliverable']], 'certification' => ['label' => '资质证书', 'fields' => ['issuer', 'cert_no', 'valid_until']], 'case' => ['label' => '案例', 'fields' => ['client', 'industry', 'result']], 'region' => ['label' => '服务地区', 'fields' => ['coverage', 'highlight']], 'faq' => ['label' => '常见问题', 'fields' => ['question', 'answer']]]];
    }
    /** 类型白名单（取自骨架 entities 键） */
    public static function types()
    {
        return array_keys(self::skeleton()['entities']);
    }
    public static function typeMeta($type)
    {
        $sk = self::skeleton()['entities'];
        return isset($sk[$type]) && is_array($sk[$type]) ? $sk[$type] : ['label' => $type, 'fields' => []];
    }
    public static function statusOptions()
    {
        return [self::STATUS_PENDING => '待审核', self::STATUS_APPROVED => '已通过'];
    }
    /** 读全库；文件缺失或损坏时回骨架（不写盘，保持读操作零副作用） */
    public static function all()
    {
        $sk = self::skeleton();
        $raw = FileWriter::read('config', self::FILE);
        if (trim($raw) === '') {
            return $sk;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['entities']) || !is_array($data['entities'])) {
            return $sk;
        }
        // 用骨架补齐缺失类型，保证结构稳定（新增类型自动获得空数组）
        foreach ($sk['entities'] as $t => $_) {
            if (!isset($data['entities'][$t]) || !is_array($data['entities'][$t])) {
                $data['entities'][$t] = [];
            }
        }
        $data['version'] = (string) (isset($data['version']) ? $data['version'] : $sk['version']);
        $data['_note'] = (string) (isset($data['_note']) ? $data['_note'] : $sk['_note']);
        return $data;
    }
    /** 某类型实体列表 */
    public static function entities($type)
    {
        if (!in_array($type, self::types(), true)) {
            return [];
        }
        $all = self::all();
        $list = isset($all['entities'][$type]) ? $all['entities'][$type] : [];
        return is_array($list) ? array_values($list) : [];
    }
    /** 仅已审核通过的实体（GEO 输出只认这一档） */
    public static function approved($type)
    {
        return array_values(array_filter(self::entities($type), static function ($e) {
            return is_array($e) && (string) (isset($e['status']) ? $e['status'] : '') === self::STATUS_APPROVED;
        }));
    }
    /** 全库已通过实体（按类型分组） */
    public static function approvedAll()
    {
        $out = [];
        foreach (self::types() as $t) {
            $out[$t] = self::approved($t);
        }
        return $out;
    }
    public static function get($type, $id)
    {
        foreach (self::entities($type) as $e) {
            if ((string) (isset($e['id']) ? $e['id'] : '') === $id) {
                return $e;
            }
        }
        return null;
    }
    /** 整库原子写回（清洗：只保留白名单类型 + 规整字段） */
    public static function save($kb)
    {
        $sk = self::skeleton();
        $clean = ['version' => (string) (isset($kb['version']) ? $kb['version'] : $sk['version']), '_note' => (string) (isset($kb['_note']) ? $kb['_note'] : $sk['_note']), 'entities' => []];
        foreach ($sk['entities'] as $t => $_) {
            $list = isset($kb['entities'][$t]) ? $kb['entities'][$t] : [];
            $clean['entities'][$t] = is_array($list) ? array_values($list) : [];
        }
        FileWriter::writeJson('config', self::FILE, $clean);
        return true;
    }
    /** 新增或更新实体；返回实体 id（name 为空返回 null） */
    public static function upsert($type, $entity)
    {
        if (!in_array($type, self::types(), true)) {
            return null;
        }
        $name = trim((string) (isset($entity['name']) ? $entity['name'] : ''));
        if ($name === '') {
            return null;
        }
        $kb = self::all();
        $list = $kb['entities'][$type];
        $id = trim((string) (isset($entity['id']) ? $entity['id'] : ''));
        // 逐字段 trim，空值剔除（规避 ?? 不跳过空串的坑）
        $cleanFields = [];
        foreach ((array) (isset($entity['fields']) ? $entity['fields'] : []) as $k => $v) {
            $kk = trim((string) $k);
            $vv = is_scalar($v) ? trim((string) $v) : '';
            if ($kk !== '' && $vv !== '') {
                $cleanFields[$kk] = $vv;
            }
        }
        $status = (string) (isset($entity['status']) ? $entity['status'] : self::STATUS_PENDING);
        if (!(array_key_exists($status, self::statusOptions()) && self::statusOptions()[$status] !== null)) {
            $status = self::STATUS_PENDING;
        }
        $source = (string) (isset($entity['source']) ? $entity['source'] : 'manual');
        // 关系白名单清洗：只留 type/target 字符串
        $rels = [];
        foreach ((array) (isset($entity['relations']) ? $entity['relations'] : []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $rt = trim((string) (isset($r['type']) ? $r['type'] : ''));
            $rg = trim((string) (isset($r['target']) ? $r['target'] : ''));
            if ($rt !== '' && $rg !== '') {
                $rels[] = ['type' => $rt, 'target' => $rg];
            }
        }
        $record = ['id' => $id !== '' ? $id : self::newId($type), 'name' => $name, 'fields' => $cleanFields, 'source' => $source, 'status' => $status, 'relations' => $rels, 'updated_at' => date('Y-m-d H:i:s')];
        $found = false;
        foreach ($list as $i => $old) {
            if ((string) (isset($old['id']) ? $old['id'] : '') === $record['id']) {
                $list[$i] = $record;
                $found = true;
                break;
            }
        }
        if (!$found) {
            $list[] = $record;
        }
        $kb['entities'][$type] = $list;
        self::save($kb);
        return $record['id'];
    }
    public static function remove($type, $id)
    {
        if (!in_array($type, self::types(), true)) {
            return false;
        }
        $kb = self::all();
        $out = [];
        foreach ($kb['entities'][$type] as $e) {
            if ((string) (isset($e['id']) ? $e['id'] : '') !== $id) {
                $out[] = $e;
            }
        }
        $kb['entities'][$type] = $out;
        self::save($kb);
        return true;
    }
    public static function setStatus($type, $id, $status)
    {
        if (!in_array($type, self::types(), true) || !(array_key_exists($status, self::statusOptions()) && self::statusOptions()[$status] !== null)) {
            return false;
        }
        $kb = self::all();
        $done = false;
        foreach ($kb['entities'][$type] as $i => $e) {
            if ((string) (isset($e['id']) ? $e['id'] : '') === $id) {
                $kb['entities'][$type][$i]['status'] = $status;
                $kb['entities'][$type][$i]['updated_at'] = date('Y-m-d H:i:s');
                $done = true;
                break;
            }
        }
        if ($done) {
            self::save($kb);
        }
        return $done;
    }
    /** 统计：每个类型 total/approved/pending */
    public static function stats()
    {
        $out = [];
        foreach (self::types() as $t) {
            $list = self::entities($t);
            $approved = 0;
            foreach ($list as $e) {
                if (is_array($e) && (string) (isset($e['status']) ? $e['status'] : '') === self::STATUS_APPROVED) {
                    $approved++;
                }
            }
            $out[$t] = ['total' => count($list), 'approved' => $approved, 'pending' => count($list) - $approved];
        }
        return $out;
    }
    private static function newId($type)
    {
        return $type . '_' . date('ymdHis') . '_' . substr(bin2hex(random_bytes(3)), 0, 4);
    }
}