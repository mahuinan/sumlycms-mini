<?php
declare(strict_types=1);

namespace Mini;

use Mini\Ai\AiProxy;
use Mini\Ai\AiQuota;
use Mini\License\LicenseManager;

/**
 * AI 统一接口：百炼 / 通义 / OpenAI 兼容端点（api_url 可配），cURL 实现，
 * 失败自动重试 2 次。密钥为空或未启用时 enabled()=false，前台/手动编辑不受影响。
 *
 * 站主没配自己的模型 key，但授权里含 AI 代理额度时，调用转到平台通道，
 * 额度扣在授权上。两条通路的对外接口一致，调用方不用改。
 */
final class AIClient
{
    /** 平台代理用的系统提示词，与本地通道保持一致 */
    private const DEFAULT_SYSTEM = '你是严谨的企业网站文案助手，输出简洁、专业、不夸大。';

    private array $cfg;
    private ?AiProxy $proxy;

    public function __construct(array $config, ?AiProxy $proxy = null)
    {
        $this->cfg = $config;
        $this->proxy = $proxy;
    }

    public static function fromConfig(Config $config, ?LicenseManager $lm = null): self
    {
        return new self($config->get('ai'), new AiProxy($lm));
    }

    /** 本地模型通道是否可用：站主自己配了 key 才算，语义不变 */
    public function enabled(): bool
    {
        return !empty($this->cfg['enabled'])
            && trim((string) ($this->cfg['api_key'] ?? '')) !== ''
            && trim((string) ($this->cfg['api_url'] ?? '')) !== '';
    }

    /** AI 是否可用：本地通道或平台代理任一可用 */
    public function available(): bool
    {
        return $this->enabled() || $this->proxyAvailable();
    }

    /** 当前走的是不是平台代理 */
    public function usingProxy(): bool
    {
        return !$this->enabled() && $this->proxyAvailable();
    }

    /** 平台代理是否可用 */
    public function proxyAvailable(): bool
    {
        return $this->proxy !== null && $this->proxy->available();
    }

    /** 最近一次的额度快照（后台展示用） */
    public function quota(): array
    {
        return AiQuota::load();
    }

    /** 购买 token 后主动刷新额度，解除本地熔断 */
    public function refreshQuota(): array
    {
        if ($this->proxy === null) {
            return ['ok' => false, 'code' => 'PROXY_UNAVAILABLE', 'message' => '当前没有平台代理通道'];
        }
        return $this->proxy->refreshQuota();
    }

    /**
     * 调用聊天补全，返回文本内容；失败抛异常
     */
    public function generate(string $prompt, string $purpose = ''): string
    {
        if ($this->enabled()) {
            return $this->generateLocal($prompt);
        }
        if ($this->proxyAvailable()) {
            return $this->generateProxy($prompt, $purpose);
        }
        throw new \RuntimeException('AI 未启用或未配置密钥');
    }

    /**
     * 走平台代理通道。
     */
    private function generateProxy(string $prompt, string $purpose): string
    {
        $res = $this->proxy->chat($prompt, self::DEFAULT_SYSTEM, 0, $purpose !== '' ? $purpose : 'site_content');
        if (!empty($res['quota']['ok'])) {
            AiQuota::save($res['quota']);
        }
        if (empty($res['ok'])) {
            throw new \RuntimeException((string) ($res['message'] ?? 'AI 调用失败'));
        }
        return (string) $res['text'];
    }

    /**
     * 走站主自己的模型通道。
     */
    private function generateLocal(string $prompt): string
    {
        $endpoint = rtrim((string) $this->cfg['api_url']);
        $payload = [
            'model'    => (string) ($this->cfg['model'] ?? ''),
            'messages' => [
                ['role' => 'system', 'content' => self::DEFAULT_SYSTEM],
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
