<?php
declare(strict_types=1);

namespace Mini;

/**
 * SEO AI 优化建议：固定 Prompt → 3 组备选方案（标题 / 描述）。
 *
 * 约束：
 *   - Prompt 后台不可编辑，固定输出格式；
 *   - 仅生成建议，绝不写盘——必须由用户在前台点击「选用」后才回填输入框；
 *   - AI 未启用时静默返回空建议，不阻断编辑流程。
 */
final class SeoAdvisor
{
    /** 固定 Prompt（后台不可编辑） */
    public static function prompt(string $title, string $description): string
    {
        return "基于以下页面信息，优化为SEO友好版本：\n"
            . "标题：20–60字符，包含核心业务词，简洁吸引点击\n"
            . "描述：50–160字符，说明价值+召唤行动，自然不夸大\n"
            . "现有标题：{$title}\n"
            . "现有描述：{$description}\n"
            . '输出JSON：{"title":["方案1","方案2","方案3"],"description":["方案1","方案2","方案3"]}' . "\n"
            . '仅建议，不自动保存，用户确认后才写入';
    }

    /**
     * 调用 AI 并解析为 ['title'=>[3], 'description'=>[3]]
     * 返回 ['ok'=>bool, 'data'=>array, 'error'=>string]
     */
    public static function suggest(AIClient $client, string $title, string $description): array
    {
        if (!$client->enabled()) {
            return ['ok' => false, 'data' => [], 'error' => 'AI 未启用或未配置密钥，请到「设置」页填写后再试'];
        }
        try {
            $raw = $client->generate(self::prompt($title, $description));
        } catch (\Throwable $ex) {
            return ['ok' => false, 'data' => [], 'error' => $ex->getMessage()];
        }

        $parsed = self::extractJson($raw);
        if ($parsed === null) {
            return ['ok' => false, 'data' => [], 'error' => 'AI 返回格式无法解析，请重试'];
        }

        $data = [
            'title'       => self::toList($parsed['title'] ?? []),
            'description' => self::toList($parsed['description'] ?? []),
        ];
        if ($data['title'] === [] && $data['description'] === []) {
            return ['ok' => false, 'data' => [], 'error' => 'AI 未返回可用方案，请重试'];
        }
        return ['ok' => true, 'data' => $data, 'error' => ''];
    }

    /** 从 AI 文本中提取第一个 JSON 对象（容错：去 ``` 包裹） */
    private static function extractJson(string $text): ?array
    {
        $text = preg_replace('/```(?:json)?/i', '', $text) ?? $text;
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $d = json_decode($m[0], true);
            return is_array($d) ? $d : null;
        }
        return null;
    }

    /** 统一成字符串数组，最多保留 3 条 */
    private static function toList($v): array
    {
        if (is_string($v)) {
            $v = [$v];
        }
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            if (!is_string($item)) { continue; }
            $item = trim($item);
            if ($item === '') { continue; }
            $out[] = $item;
            if (count($out) >= 3) { break; }
        }
        return $out;
    }
}
