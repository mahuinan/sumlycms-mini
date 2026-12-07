<?php

namespace Mini\Ai;

use Mini\FileWriter;
/**
 * 代理额度快照。
 *
 * 服务端每次调用都把最新额度带回来（成功时带月额度，超额时额外带日额度），
 * 这里只做归一化，后台展示不用关心响应里有没有 quota 字段。
 */
final class AiQuota
{
    /** 快照落盘位置，让后台页面在没调用过 AI 时也能看到上次额度 */
    const FILE = 'ai_quota.json';
    /**
     * @param array<string,mixed> $res
     * @return array<string,mixed>
     */
    public static function fromResponse($res)
    {
        $q = is_array(isset($res['quota']) ? $res['quota'] : null) ? $res['quota'] : [];
        $limit = (int) (isset($q['limit']) ? $q['limit'] : 0);
        $used = (int) (isset($q['used']) ? $q['used'] : 0);
        $remaining = (int) (isset($q['remaining']) ? $q['remaining'] : max(0, $limit - $used));
        return ['ok' => $limit > 0, 'period' => (string) (isset($q['period']) ? $q['period'] : ''), 'limit' => $limit, 'used' => $used, 'remaining' => max(0, $remaining), 'daily_limit' => (int) (isset($q['daily_limit']) ? $q['daily_limit'] : 0), 'daily_used' => (int) (isset($q['daily_used']) ? $q['daily_used'] : 0), 'daily_remaining' => max(0, (int) (isset($q['daily_remaining']) ? $q['daily_remaining'] : 0))];
    }
    /** @return array<string,mixed> */
    public static function blank()
    {
        return ['ok' => false, 'period' => '', 'limit' => 0, 'used' => 0, 'remaining' => 0, 'daily_limit' => 0, 'daily_used' => 0, 'daily_remaining' => 0];
    }
    /**
     * 读上次落盘的快照。
     *
     * @return array<string,mixed>
     */
    public static function load()
    {
        $raw = FileWriter::read('config', self::FILE);
        if ($raw === '') {
            return self::blank();
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return self::blank();
        }
        return array_merge(self::blank(), $data);
    }
    /**
     * @param array<string,mixed> $q
     */
    public static function save($q)
    {
        $q['updated_at'] = date('c');
        FileWriter::writeJson('config', self::FILE, $q);
    }
    /**
     * 本地熔断：额度快照属于当前周期且已经用完。
     *
     * 命中后客户端暂停调用模型，必须显式刷新额度才会重新开放。
     */
    public static function exhausted($q)
    {
        if (empty($q['ok'])) {
            return false;
        }
        $period = (string) (isset($q['period']) ? $q['period'] : '');
        if ($period === '' || $period !== date('Y-m')) {
            return false;
        }
        return (int) (isset($q['remaining']) ? $q['remaining'] : 0) <= 0;
    }
    /**
     * 给后台看的一行摘要。
     *
     * @param array<string,mixed> $q
     */
    public static function summary($q)
    {
        if (empty($q['ok'])) {
            return '暂无额度数据';
        }
        return sprintf('本期（%s）已用 %s / %s token，剩余 %s', (string) (isset($q['period']) ? $q['period'] : '—'), self::num((int) (isset($q['used']) ? $q['used'] : 0)), self::num((int) (isset($q['limit']) ? $q['limit'] : 0)), self::num((int) (isset($q['remaining']) ? $q['remaining'] : 0)));
    }
    /**
     * 短格式的「已用 / 总额度」，给统计卡片用。
     *
     * @param array<string,mixed> $q
     */
    public static function usedOfLimit($q)
    {
        if (empty($q['ok'])) {
            return '未使用';
        }
        return self::num((int) (isset($q['used']) ? $q['used'] : 0)) . ' / ' . self::num((int) (isset($q['limit']) ? $q['limit'] : 0));
    }
    private static function num($n)
    {
        if ($n >= 1000000) {
            return round($n / 1000000, 1) . 'M';
        }
        if ($n >= 1000) {
            return round($n / 1000, 1) . 'K';
        }
        return (string) $n;
    }
}