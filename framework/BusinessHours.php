<?php
declare(strict_types=1);

namespace Mini;

/**
 * 营业时间（标准 GEO 字段）。
 *
 * 数据落在 storage/config/site.json 的 business_hours：
 *   {
 *     "mode": "weekly",                       // ''=未启用 | daily=每天同一时段 | weekly=周一至周五/周六/周日
 *     "weekdays": ["09:00-18:00", …, ""],    // 7 项，索引 0=周一 … 6=周日；空串=休息
 *     "holiday_note": "春节假期暂停营业",      // 特殊节假日说明（可空）
 *     "holiday_date": ["2026-01-01", "2026-02-17"]  // 生效日期区间 [起, 止]（可空）
 *   }
 *
 * 四处输出（全部空值静默跳过，未配置时一个字节都不多出）：
 *   ① JSON-LD  openingHoursSpecification   → Router::orgNode()
 *   ② llms.txt「### 营业时间」              → Router::llmsTxt()
 *   ③ 联系页完整版                          → render_business_hours()
 *   ④ 页脚迷你版（主题可选）                → render_business_hours_mini()
 *
 * 时段格式：单个时段 "HH:MM-HH:MM"；一天多个时段用逗号分隔 "08:00-12:00,14:00-18:00"。
 * 非法格式一律丢弃，不报错、不阻断保存。
 */
final class BusinessHours
{
    /** 中文星期名（索引 0=周一 … 6=周日） */
    public const DAYS = ['周一', '周二', '周三', '周四', '周五', '周六', '周日'];

    /** schema.org 英文星期名 */
    public const DAY_EN = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    /** 支持的模式 */
    public const MODES = ['daily', 'weekly'];

    /**
     * 解析站点配置 → 规范化结构。
     * 未启用（mode 非 daily/weekly）或全部为空时返回 null（调用方静默跳过）。
     */
    public static function parse(array $site): ?array
    {
        $raw = $site['business_hours'] ?? [];
        if (!is_array($raw)) {
            return null;
        }
        $mode = (string) ($raw['mode'] ?? '');
        if (!in_array($mode, self::MODES, true)) {
            return null;
        }

        $weekdays = $raw['weekdays'] ?? [];
        if (!is_array($weekdays)) {
            $weekdays = [];
        }
        $days = [];
        $hasAny = false;
        for ($i = 0; $i < 7; $i++) {
            $segs = self::parseDay((string) ($weekdays[$i] ?? ''));
            $days[] = $segs;
            if ($segs) {
                $hasAny = true;
            }
        }

        $note = trim((string) ($raw['holiday_note'] ?? ''));
        $range = $raw['holiday_date'] ?? [];
        if (!is_array($range)) {
            $range = [];
        }
        $from = self::validDate((string) ($range[0] ?? ''));
        $to = self::validDate((string) ($range[1] ?? ''));

        // 全部为空 → 无任何可输出内容，静默跳过
        if (!$hasAny && $note === '' && $from === '' && $to === '') {
            return null;
        }

        return [
            'mode'         => $mode,
            'days'         => $days,
            'holiday_note' => $note,
            'holiday_from' => $from,
            'holiday_to'   => $to,
        ];
    }

    /**
     * 解析单日时段串 → [['open'=>'HH:MM','close'=>'HH:MM'], …]。
     * 支持逗号分隔多时段；非法项直接丢弃。
     */
    private static function parseDay(string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            return [];
        }
        $segs = [];
        foreach (explode(',', $value) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (!preg_match('/^(\d{1,2}):(\d{2})\s*[-–—~至]\s*(\d{1,2}):(\d{2})$/u', $part, $m)) {
                continue;
            }
            $oh = (int) $m[1];
            $om = (int) $m[2];
            $ch = (int) $m[3];
            $cm = (int) $m[4];
            if ($om > 59 || $cm > 59 || $oh > 24 || $ch > 24) {
                continue;
            }
            $open  = sprintf('%02d:%02d', $oh, $om);
            $close = sprintf('%02d:%02d', $ch, $cm);
            // 起止相同视为休息（如 00:00-00:00）
            if ($open === $close) {
                continue;
            }
            $segs[] = ['open' => $open, 'close' => $close];
        }
        return $segs;
    }

    /** 日期校验：仅接受 YYYY-MM-DD */
    private static function validDate(string $d): string
    {
        $d = trim($d);
        if ($d === '') {
            return '';
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
            return '';
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return '';
        }
        return $d;
    }

    /**
     * 展示用行（人类可读），供 llms.txt / 联系页 / 页脚复用。
     * @return string[] 形如 ['周一至周五：09:00-18:00', '周六：09:00-13:00', '周日：休息']
     */
    public static function displayLines(array $site): array
    {
        $b = self::parse($site);
        if ($b === null) {
            return [];
        }
        $lines = [];
        // 周一至周五时段完全一致 → 合并成一行
        $mon = $b['days'][0];
        $same = true;
        for ($i = 1; $i <= 4; $i++) {
            if ($b['days'][$i] !== $mon) {
                $same = false;
                break;
            }
        }
        if ($same) {
            $lines[] = '周一至周五：' . self::fmtSegments($mon);
        } else {
            for ($i = 0; $i <= 4; $i++) {
                $lines[] = self::DAYS[$i] . '：' . self::fmtSegments($b['days'][$i]);
            }
        }
        $lines[] = '周六：' . self::fmtSegments($b['days'][5]);
        $lines[] = '周日：' . self::fmtSegments($b['days'][6]);

        $holiday = self::holidayText($b);
        if ($holiday !== '') {
            $lines[] = '特殊安排：' . $holiday;
        }
        return $lines;
    }

    /** 时段数组 → 文本；空数组 = 休息 */
    private static function fmtSegments(array $segs): string
    {
        if (!$segs) {
            return '休息';
        }
        $parts = [];
        foreach ($segs as $s) {
            $parts[] = $s['open'] . '-' . $s['close'];
        }
        return implode('、', $parts);
    }

    /** 特殊节假日说明 + 日期区间 → 文本 */
    private static function holidayText(array $b): string
    {
        $note = (string) $b['holiday_note'];
        $from = (string) $b['holiday_from'];
        $to   = (string) $b['holiday_to'];
        $range = '';
        if ($from !== '' && $to !== '') {
            $range = $from . ' 至 ' . $to;
        } elseif ($from !== '') {
            $range = $from . ' 起';
        } elseif ($to !== '') {
            $range = '截至 ' . $to;
        }
        if ($note !== '' && $range !== '') {
            return $note . '（' . $range . '）';
        }
        if ($note !== '') {
            return $note;
        }
        return $range !== '' ? $range . ' 特殊营业安排' : '';
    }

    // ---------- 输出 ①：JSON-LD openingHoursSpecification ----------

    /**
     * JSON-LD 结构化数据。空配置返回空数组（调用方不输出该键）。
     */
    public static function jsonLd(array $site): array
    {
        $b = self::parse($site);
        if ($b === null) {
            return [];
        }

        // 按「时段签名」把时段相同的日期归为一组
        $groups = [];
        foreach ($b['days'] as $i => $segs) {
            if (!$segs) {
                continue;
            }
            $sig = implode('|', array_map(static fn(array $s): string => $s['open'] . '-' . $s['close'], $segs));
            $groups[$sig]['days'][] = $i;
            $groups[$sig]['segments'] = $segs;
        }

        $specs = [];
        foreach ($groups as $g) {
            $dayNames = array_map(static fn(int $i): string => self::DAY_EN[$i], $g['days']);
            foreach ($g['segments'] as $seg) {
                $specs[] = [
                    '@type'    => 'OpeningHoursSpecification',
                    'dayOfWeek' => $dayNames,
                    'opens'    => $seg['open'],
                    'closes'   => $seg['close'],
                ];
            }
        }
        // 全部休息 → 显式声明全周 00:00-00:00
        if (!$specs) {
            $specs[] = [
                '@type'    => 'OpeningHoursSpecification',
                'dayOfWeek' => self::DAY_EN,
                'opens'    => '00:00',
                'closes'   => '00:00',
            ];
        }

        // 特殊节假日：带 validFrom / validThrough 的独立时段说明
        $holiday = self::holidayText($b);
        if ($holiday !== '') {
            $spec = [
                '@type'    => 'OpeningHoursSpecification',
                'dayOfWeek' => self::DAY_EN,
                'opens'    => '00:00',
                'closes'   => '00:00',
            ];
            if ($b['holiday_from'] !== '') { $spec['validFrom'] = $b['holiday_from']; }
            if ($b['holiday_to'] !== '')   { $spec['validThrough'] = $b['holiday_to']; }
            if ($b['holiday_note'] !== '') { $spec['description'] = $b['holiday_note']; }
            $specs[] = $spec;
        }

        return $specs;
    }

    // ---------- 输出 ②：llms.txt ----------

    /** llms.txt 文本行（含「### 营业时间」标题行）；无内容返回空数组 */
    public static function textLines(array $site): array
    {
        $lines = self::displayLines($site);
        if (!$lines) {
            return [];
        }
        return array_merge(['### 营业时间'], array_map(static fn(string $l): string => '- ' . $l, $lines));
    }

    // ---------- 输出 ③：联系页完整版 ----------

    /** 联系页 HTML 区块；无内容返回空串 */
    public static function html(array $site, ?callable $e = null): string
    {
        $e = $e ?: static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lines = self::displayLines($site);
        if (!$lines) {
            return '';
        }
        $html = '<li><b>营业时间</b><span>';
        $html .= implode('<br>', array_map(static fn(string $l): string => $e($l), $lines));
        $html .= '</span></li>';
        return $html;
    }

    // ---------- 输出 ④：页脚迷你版 ----------

    /** 页脚迷你版（单行紧凑）；无内容返回空串 */
    public static function htmlMini(array $site, ?callable $e = null): string
    {
        $e = $e ?: static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lines = self::displayLines($site);
        if (!$lines) {
            return '';
        }
        $parts = [];
        foreach ($lines as $l) {
            // '周一至周五：09:00-18:00' → '周一至周五 09:00-18:00'
            $parts[] = str_replace('：', ' ', $l);
        }
        return '<span style="display:block;margin-top:6px">营业时间：' . $e(implode(' · ', $parts)) . '</span>';
    }
}
