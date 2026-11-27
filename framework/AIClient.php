<?php
declare(strict_types=1);

namespace Mini;

/**
 * AI 统一接口：百炼 / 通义 / OpenAI 兼容端点（api_url 可配），cURL 实现，
 * 失败自动重试 2 次。密钥为空或未启用时 enabled()=false，前台/手动编辑不受影响。
 */
final class AIClient
{
    private array $cfg;

    public function __construct(array $config)
    {
        $this->cfg = $config;
    }

    public static function fromConfig(Config $config): self
    {
        return new self($config->get('ai'));
    }

    public function enabled(): bool
    {
        return !empty($this->cfg['enabled'])
            && trim((string) ($this->cfg['api_key'] ?? '')) !== ''
            && trim((string) ($this->cfg['api_url'] ?? '')) !== '';
    }

    /** 调用聊天补全，返回文本内容；失败抛异常 */
    public function generate(string $prompt): string
    {
        if (!$this->enabled()) {
            throw new \RuntimeException('AI 未启用或未配置密钥');
        }
        $endpoint = rtrim((string) $this->cfg['api_url']);
        $payload = [
            'model'    => (string) ($this->cfg['model'] ?? ''),
            'messages' => [
                ['role' => 'system', 'content' => '你是严谨的企业网站文案助手，输出简洁、专业、不夸大。'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => 0.7,
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new \RuntimeException('AI 请求编码失败');
        }

        $lastError = '未知错误';
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 60,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . (string) $this->cfg['api_key'],
                ],
            ]);
            $resp = curl_exec($ch);
            $err = curl_error($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            // PHP 8.5 起 curl_close() 已废弃且无实际作用（句柄随 GC 释放），此处不再调用
            unset($ch);

            if ($resp !== false && $code >= 200 && $code < 300) {
                $json = json_decode((string) $resp, true);
                $text = $json['choices'][0]['message']['content'] ?? null;
                if (is_string($text) && trim($text) !== '') {
                    return trim($text);
                }
                $lastError = '响应格式异常';
            } else {
                $lastError = $err !== '' ? $err : ('HTTP ' . $code);
            }
        }
        throw new \RuntimeException('AI 调用失败（已重试 2 次）：' . $lastError);
    }
}
